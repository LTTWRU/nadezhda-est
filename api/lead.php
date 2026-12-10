<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond($status, $ok) {
    http_response_code($status);
    echo json_encode(['ok' => $ok]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, false);
}

$lead = $_POST;
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0) {
    $lead = json_decode(file_get_contents('php://input', false, null, 0, 8193), true);
}
if (!is_array($lead)) {
    respond(400, false);
}
if (!empty($lead['company'])) {
    respond(200, true);
}
$phone = $lead['phone'] ?? '';
if (!is_string($phone) || !preg_match('/^\+?[78][\d ()-]+$/D', $phone)) {
    respond(422, false);
}
$digits = preg_replace('/\D/', '', $phone);
if (strlen($digits) !== 11) {
    respond(422, false);
}

$token = getenv('MAX_BOT_TOKEN');
$chat = getenv('MAX_CHAT_ID');
if (!$token || !$chat || !preg_match('/^-?\d+$/D', $chat) || !function_exists('curl_init')) {
    respond(503, false);
}
$page = $lead['page'] ?? '';
$source = is_string($page) && strpos($page, '(окно звонка)') !== false
    ? 'Обратный звонок' : 'Заявка с сайта';
$body = ['text' => $source . " — пансионат «Надежда Есть»\nТелефон: +7" . substr($digits, 1)];
$request = curl_init('https://platform-api.max.ru/messages?chat_id=' . rawurlencode($chat));
curl_setopt_array($request, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 10,
]);
$response = curl_exec($request);
$status = curl_getinfo($request, CURLINFO_HTTP_CODE);
curl_close($request);
if ($response === false || $status < 200 || $status >= 300) {
    respond(502, false);
}
respond(200, true);
