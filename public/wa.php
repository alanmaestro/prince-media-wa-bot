<?php
// Вебхук WhatsApp (Meta). Адрес указывается в настройках приложения Meta.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
ignore_user_abort(true); // отправитель может не дождаться ответа, событие всё равно должно попасть в очередь

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Подтверждение вебхука в Meta.
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && hash_equals((string) cfg('wa_verify_token', random_token()), (string) ($_GET['hub_verify_token'] ?? ''))) {
        echo (string) ($_GET['hub_challenge'] ?? '');
    } else {
        http_response_code(403);
        echo 'forbidden';
    }
    exit;
}

$raw = (string) file_get_contents('php://input');
if (!WhatsApp::signatureOk($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null)) {
    logline('WA webhook: bad signature');
    http_response_code(403);
    echo 'bad signature';
    exit;
}

// Ответить Meta сразу, а думать в фоне (см. src/Queue.php).
Queue::kick(Queue::push('wa', $raw));
Queue::sweep();
echo 'OK';
