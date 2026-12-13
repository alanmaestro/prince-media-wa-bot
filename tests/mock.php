<?php
// Поддельные Meta Graph API, Telegram и Claude для проверки бота.
// На компьютере: php -S 127.0.0.1:8901 tests/mock.php. На хостинге подключается из public/selftest.php.
$log = getenv('MOCK_LOG') ?: sys_get_temp_dir() . '/pmbot-mock.log';
$uri = $GLOBALS['MOCK_URI'] ?? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$mockBase = $GLOBALS['MOCK_BASE'] ?? 'http://127.0.0.1:8901';
$body = file_get_contents('php://input');
file_put_contents($log, json_encode(['m' => $_SERVER['REQUEST_METHOD'], 'uri' => $uri, 'body' => $body ?: ($_POST ? array_map(fn($v) => is_string($v) ? $v : '[file]', $_POST) + ['files' => array_keys($_FILES)] : null)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');

// Claude
if ($uri === '/v1/messages') {
    $req = json_decode($body, true);
    $last = end($req['messages']);
    $lastText = is_array($last['content']) ? $last['content'][0]['text'] : $last['content'];
    $reply = ['reply' => "Здравствуйте! Это тест.\n\nВы написали: " . mb_substr($lastText, 0, 50), 'handoff' => str_contains($lastText, 'созвон'), 'note_for_alan' => str_contains($lastText, 'созвон') ? 'Клиент хочет созвон' : null, 'label' => 'Айгерим, онлайн-школа'];
    if (str_contains($lastText, 'медленно')) {
        sleep(4);
    }
    echo json_encode(['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $req['model'],
        'content' => [['type' => 'text', 'text' => json_encode($reply, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]);
    return;
}
if (str_starts_with($uri, '/v1/models/')) {
    echo json_encode(['id' => basename($uri), 'type' => 'model', 'display_name' => 'Test', 'created_at' => '2026-01-01T00:00:00Z']);
    return;
}

// Telegram
if (preg_match('#^/bot[^/]+/(\w+)$#', $uri, $mm)) {
    $method = $mm[1];
    $res = match ($method) {
        'createForumTopic' => ['message_thread_id' => random_int(100, 999), 'name' => 'x'],
        'getMe' => ['id' => 1, 'is_bot' => true, 'username' => 'pm_test_bot'],
        default => true,
    };
    echo json_encode(['ok' => true, 'result' => $res]);
    return;
}

// Meta Graph
if (preg_match('#^/v[\d.]+/(\w+)/messages$#', $uri)) {
    $req = json_decode($body, true);
    if (isset($req['status'])) {
        echo json_encode(['success' => true]);
        return;
    }
    if (($req['to'] ?? '') === '77000000024') {
        http_response_code(400);
        echo json_encode(['error' => ['code' => 131047, 'message' => 'Re-engagement message']]);
        return;
    }
    echo json_encode(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.out' . random_int(1, 1e9)]]]);
    return;
}
if (preg_match('#^/v[\d.]+/media(\w+)$#', $uri)) {
    echo json_encode(['url' => $mockBase . '/file.jpg', 'mime_type' => 'image/jpeg']);
    return;
}
if ($uri === '/file.jpg') {
    header('Content-Type: image/jpeg');
    echo 'JPEGDATA';
    return;
}
if (preg_match('#^/v[\d.]+/debug_token$#', $uri)) {
    echo json_encode(['data' => ['is_valid' => true, 'app_id' => 'APP1', 'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['WABA1']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['WABA1']]]]]);
    return;
}
if (preg_match('#^/v[\d.]+/\w+/(register|subscribed_apps|subscriptions)$#', $uri)) {
    echo json_encode(['success' => true]);
    return;
}
if (preg_match('#^/v[\d.]+/\w+$#', $uri)) {
    echo json_encode(['display_phone_number' => '+7 700 000 00 00', 'verified_name' => 'Prince Media', 'name_status' => 'APPROVED']);
    return;
}
http_response_code(404);
echo '{}';
