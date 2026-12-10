<?php
/**
 * Приём заявок с сайта частного пансионата «Надежда Есть».
 *
 * Расположение на хостинге:  <папка сайта>/api/lead.php
 * Настройки и токены:        <папка сайта>/api/config.php  (создаётся из config.example.php)
 *
 * Ничего секретного в этом файле нет — токен лежит в config.php,
 * который закрыт от прямого доступа через .htaccess и всё равно исполняется как PHP.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

/* ---------- 1. Конфигурация ---------- */
$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    error_log('lead.php: нет файла config.php');
    http_response_code(500);
    echo json_encode(['error' => 'no_config']);
    exit;
}
$cfg = require $configPath;

$allowedOrigins = (array)($cfg['origins'] ?? []);
$tgToken = (string)($cfg['tg_token'] ?? '');
$tgChat  = (string)($cfg['tg_chat'] ?? '');
$mailTo  = (string)($cfg['email'] ?? '');
$tz      = (string)($cfg['timezone'] ?? 'Asia/Novosibirsk');

/* ---------- 2. Метод и источник запроса ---------- */
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}
if ($origin !== '' && $allowedOrigins && !in_array($origin, $allowedOrigins, true)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden_origin']);
    exit;
}

/* ---------- 3. Разбор и проверка данных ---------- */
$raw  = file_get_contents('php://input') ?: '';
if (strlen($raw) > 8000) {
    http_response_code(413);
    echo json_encode(['error' => 'too_large']);
    exit;
}
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'bad_json']);
    exit;
}

$cut = static function ($v, int $n): string {
    return mb_substr(trim((string)$v), 0, $n);
};

$name  = $cut($data['name'] ?? '', 80);
$phone = $cut($data['phone'] ?? '', 32);
$who   = $cut($data['who'] ?? '', 60);
$msg   = $cut($data['msg'] ?? '', 900);
$page  = $cut($data['page'] ?? '', 120);
$trap  = trim((string)($data['company'] ?? ''));

// Скрытое поле заполнено — это робот. Отвечаем «успешно», но никуда не отправляем.
if ($trap !== '') {
    echo json_encode(['ok' => true]);
    exit;
}

$digits = preg_replace('/\D/', '', $phone) ?? '';
if (strlen($digits) < 11) {
    http_response_code(422);
    echo json_encode(['error' => 'bad_phone']);
    exit;
}

/* ---------- 4. Ограничение частоты: не больше 5 заявок с адреса за 10 минут ---------- */
$ip   = $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$file = sys_get_temp_dir() . '/ne_lead_' . md5((string)$ip);
$now  = time();
$hits = [];
if (is_file($file)) {
    $hits = array_filter(
        (array)json_decode((string)file_get_contents($file), true),
        static function ($t) use ($now) { return is_numeric($t) && $t > $now - 600; }
    );
}
if (count($hits) >= 5) {
    http_response_code(429);
    echo json_encode(['error' => 'rate_limited']);
    exit;
}
$hits[] = $now;
@file_put_contents($file, json_encode(array_values($hits)), LOCK_EX);

/* ---------- 5. Текст уведомления ---------- */
$esc = static function (string $s): string {
    return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$when = (new DateTime('now', new DateTimeZone($tz)))->format('d.m.Y H:i');

$text = "🔔 <b>Новая заявка с сайта пансионата</b>\n\n"
      . ($name !== '' ? "👤 <b>Имя:</b> " . $esc($name) . "\n" : '')
      . "📞 <b>Телефон:</b> " . $esc($phone) . "\n"
      . "🧑‍🦳 <b>Кому нужна помощь:</b> " . $esc($who !== '' ? $who : '—') . "\n"
      . ($msg !== '' ? "💬 <b>Ситуация:</b> " . $esc($msg) . "\n" : '')
      . ($page !== '' ? "🔗 <b>Страница:</b> " . $esc($page) . "\n" : '')
      . "\n🕒 {$when}";

$plain = "Новая заявка с сайта пансионата «Надежда Есть»\n\n"
       . "Имя: {$name}\nТелефон: {$phone}\nКому нужна помощь: {$who}\n"
       . ($msg !== '' ? "Ситуация: {$msg}\n" : '')
       . "Время: {$when}\n";

/* ---------- 6. Отправка ---------- */
$delivered = false;

if ($tgToken !== '' && $tgChat !== '' && function_exists('curl_init')) {

    $payload = json_encode([
        'chat_id'                  => $tgChat,
        'text'                     => $text,
        'parse_mode'               => 'HTML',
        'disable_web_page_preview' => true,
    ], JSON_UNESCAPED_UNICODE);

    /**
     * У многих российских хостингов api.telegram.org не открывается
     * по обычному DNS: часть адресов не отвечает вовсе. Поэтому идём
     * по списку известных адресов и запоминаем рабочий на сутки.
     * Пустая строка в начале списка — попытка обычным способом.
     */
    $candidates = ['', '149.154.167.220', '149.154.167.99', '149.154.175.50', '149.154.166.110'];

    $cacheFile = sys_get_temp_dir() . '/ne_tg_ip';
    if (is_file($cacheFile) && filemtime($cacheFile) > time() - 86400) {
        $cached = trim((string)file_get_contents($cacheFile));
        if ($cached !== '' && in_array($cached, $candidates, true)) {
            $candidates = array_merge([$cached], array_diff($candidates, [$cached]));
        }
    }

    $lastCode = 0;
    $lastErr  = '';

    foreach ($candidates as $ip) {
        $ch = curl_init("https://api.telegram.org/bot{$tgToken}/sendMessage");
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
        ];
        if ($ip !== '') {
            $opts[CURLOPT_RESOLVE] = ["api.telegram.org:443:{$ip}"];
        }
        curl_setopt_array($ch, $opts);

        $resp = curl_exec($ch);
        $lastCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $lastErr  = curl_error($ch);
        curl_close($ch);

        if ($resp !== false && $lastCode === 200) {
            $delivered = true;
            @file_put_contents($cacheFile, $ip, LOCK_EX);
            break;
        }

        // Телеграм ответил, но отказал (неверный токен или чат) —
        // другие адреса не помогут, дальше идти незачем.
        if ($resp !== false && $lastCode >= 400 && $lastCode < 500) {
            error_log('lead.php: телеграм отклонил запрос, code=' . $lastCode . ' resp=' . substr((string)$resp, 0, 200));
            break;
        }
    }

    if (!$delivered) {
        error_log('lead.php: телеграм недоступен, code=' . $lastCode . ' err=' . $lastErr);
    }
}

// Почта — либо основной канал, либо запасной, если мессенджер не ответил.
if ($mailTo !== '' && (!$delivered || !empty($cfg['email_always']))) {
    $headers = "Content-Type: text/plain; charset=utf-8\r\n"
             . 'From: site@' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . "\r\n";
    if (@mail($mailTo, 'Заявка с сайта пансионата «Надежда Есть»', $plain, $headers)) {
        $delivered = true;
    }
}

// Личное сообщение ответственному сотруднику в MAX.
$maxToken = trim((string)(getenv('MAX_BOT_TOKEN') ?: ($cfg['max_token'] ?? '')));
$maxUser = trim((string)(getenv('MAX_USER_ID') ?: ($cfg['max_user_id'] ?? '')));
if ($maxToken !== '' || $maxUser !== '') {
    if ($maxToken === '' || !preg_match('/^[1-9][0-9]*$/D', $maxUser) || !function_exists('curl_init')) {
        error_log('lead.php: проверьте настройки MAX и расширение cURL');
    } else {
        $ch = curl_init('https://platform-api.max.ru/messages?user_id=' . $maxUser);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: ' . $maxToken],
            CURLOPT_POSTFIELDS => json_encode(['text' => $plain], JSON_UNESCAPED_UNICODE),
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response !== false && $status >= 200 && $status < 300) {
            $delivered = true;
        } else {
            error_log('lead.php: MAX не принял сообщение, HTTP ' . $status);
        }
    }
}

// Локальный журнал: заявка не теряется, даже если оба канала отказали.
if (!empty($cfg['log_file'])) {
    @file_put_contents(
        (string)$cfg['log_file'],
        $when . " | " . str_replace("\n", ' ', $plain) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

if (!$delivered) {
    http_response_code(502);
    echo json_encode(['error' => 'not_delivered']);
    exit;
}

echo json_encode(['ok' => true]);
