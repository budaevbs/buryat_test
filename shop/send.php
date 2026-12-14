<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ============================================================
// 1. КЛЮЧИ
// ============================================================
$configPaths = [
    __DIR__ . '/../keys/config.php',
    __DIR__ . '/keys/config.php',
    __DIR__ . '/config.php',
];

$cfg = null;
foreach ($configPaths as $path) {
    if (is_file($path)) { $cfg = require $path; break; }
}

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!is_array($cfg)) {
    respond(500, ['ok' => false, 'error' => 'config_missing']);
}

if (!empty($cfg['timezone'])) {
    date_default_timezone_set($cfg['timezone']);
}

// Проверка живости: откройте send.php?ping=1 в браузере
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['ping'])) {
    respond(200, [
        'ok'     => true,
        'config' => true,
        'max'    => !empty($cfg['max_token']) && !empty($cfg['max_user_id']),
        'email'  => !empty($cfg['email_enabled']),
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

// ============================================================
// 2. ЧТЕНИЕ И ПРОВЕРКА ЗАПРОСА
// ============================================================
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 30000) {
    respond(413, ['ok' => false, 'error' => 'too_large']);
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    respond(400, ['ok' => false, 'error' => 'bad_json']);
}

// Ловушка для ботов: поле скрыто в форме, человек его не заполнит
if (!empty($data['website'])) {
    respond(200, ['ok' => true, 'id' => 'OK']); // отвечаем «успехом», но ничего не шлём
}

function clean($value, int $max = 300): string
{
    $value = is_scalar($value) ? (string)$value : '';
    $value = str_replace(["\r", "\n", "\0"], ' ', $value); // защита от инъекций в заголовки
    $value = strip_tags($value);
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return mb_substr($value, 0, $max);
}

$name    = clean($data['name']    ?? '', 100);
$contact = clean($data['contact'] ?? '', 120);
$comment = is_scalar($data['comment'] ?? '') ? trim((string)$data['comment']) : '';
$comment = mb_substr(str_replace("\0", '', strip_tags($comment)), 0, 1000);

if ($name === '' || $contact === '') {
    respond(422, ['ok' => false, 'error' => 'name_contact_required']);
}
if (!preg_match('/[@+\d][\w@+.\-() ]{3,}/u', $contact)) {
    respond(422, ['ok' => false, 'error' => 'bad_contact']);
}

// --- Состав заказа собираем заново, суммы не берём с клиента на веру ---
$items = $data['items'] ?? null;
if (!is_array($items) || count($items) === 0 || count($items) > 50) {
    respond(422, ['ok' => false, 'error' => 'empty_cart']);
}

$lines = [];
$total = 0;
foreach ($items as $item) {
    if (!is_array($item)) { continue; }
    $title = clean($item['name'] ?? '', 150);
    $price = max(0, (int)($item['price'] ?? 0));
    $qty   = min(99, max(1, (int)($item['qty'] ?? 1)));
    if ($title === '' || $price === 0) { continue; }
    $sum    = $price * $qty;
    $total += $sum;
    $lines[] = "• {$title} — {$qty} шт. × {$price} ₽ = {$sum} ₽";
}
if (!$lines) {
    respond(422, ['ok' => false, 'error' => 'invalid_items']);
}

// ============================================================
// 3. АНТИФЛУД: не чаще одной заявки в 20 секунд с одного IP
// ============================================================
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$bucket = sys_get_temp_dir() . '/mzorder_' . md5($ip);
$last = is_file($bucket) ? (int)file_get_contents($bucket) : 0;
if (time() - $last < 20) {
    respond(429, ['ok' => false, 'error' => 'too_frequent']);
}
@file_put_contents($bucket, (string)time());

// ============================================================
// 4. ТЕКСТ ЗАЯВКИ
// ============================================================
$orderId  = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
$dateStr  = date('d.m.Y H:i');

$text = "🛒 НОВЫЙ ЗАКАЗ №{$orderId}\n"
      . "{$dateStr}\n\n"
      . "👤 Имя: {$name}\n"
      . "📞 Контакт: {$contact}\n"
      . (!empty($comment) ? "💬 Комментарий: {$comment}\n" : '')
      . "\n📦 Состав заказа:\n" . implode("\n", $lines)
      . "\n\n💰 Итого: {$total} ₽";

// ============================================================
// 5. ОТПРАВКА В MAX
// ============================================================
function sendMax(array $cfg, string $text): array
{
    $url = 'https://platform-api2.max.ru/messages?user_id=' . (int)$cfg['max_user_id'];

    $payload = json_encode([
        'text'   => mb_substr($text, 0, 4000),
        'notify' => true,
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    $options = [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . $cfg['max_token'],
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
    ];
    if (!empty($cfg['ca_bundle'])) {
        $options[CURLOPT_CAINFO] = $cfg['ca_bundle'];
    }
    curl_setopt_array($ch, $options);

    $response = curl_exec($ch);
    $code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    return [
        'ok'    => $code >= 200 && $code < 300,
        'code'  => $code,
        'error' => $curlErr ?: ($response ?: null),
    ];
}

$maxResult = ['ok' => false, 'code' => 0, 'error' => 'disabled'];
if (!empty($cfg['max_token']) && !empty($cfg['max_user_id'])) {
    $maxResult = sendMax($cfg, $text);
}

// ============================================================
// 6. ОТПРАВКА НА ПОЧТУ
// ============================================================
function sendMail(array $cfg, string $subject, string $body, string $replyTo): array
{
    $from = $cfg['email_from'] ?? '';
    if (empty($cfg['email_to']) || $from === '') {
        return ['ok' => false, 'error' => 'disabled'];
    }

    $headers = [
        'From: Магазин толи.рф <' . $from . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    if (filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $replyTo;
    }

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $ok = @mail(
        $cfg['email_to'],
        $encodedSubject,
        $body,
        implode("\r\n", $headers),
        '-f' . $from
    );

    return ['ok' => (bool)$ok, 'error' => $ok ? null : 'mail_failed'];
}

$mailResult = ['ok' => false, 'error' => 'disabled'];
if (!empty($cfg['email_enabled'])) {
    $mailResult = sendMail(
        $cfg,
        "Заказ №{$orderId} на {$total} ₽ — толи.рф",
        $text,
        $contact
    );
}

// ============================================================
// 7. ЖУРНАЛ (чтобы заявка не потерялась никогда)
// ============================================================
if (!empty($cfg['log_file'])) {
    @file_put_contents(
        $cfg['log_file'],
        json_encode([
            'id'     => $orderId,
            'date'   => date('c'),
            'name'   => $name,
            'contact'=> $contact,
            'comment'=> $comment,
            'items'  => $lines,
            'total'  => $total,
            'max'    => $maxResult['ok'],
            'email'  => $mailResult['ok'],
            'ip'     => $ip,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

// ============================================================
// 8. ОТВЕТ
// ============================================================
if ($maxResult['ok'] || $mailResult['ok']) {
    respond(200, ['ok' => true, 'id' => $orderId]);
}

respond(502, [
    'ok'    => false,
    'error' => 'delivery_failed',
    'debug' => [
        'max'   => $maxResult['code'] ?: $maxResult['error'],
        'email' => $mailResult['error'],
    ],
]);