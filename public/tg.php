<?php
// Вебхук Telegram: ответы и команды Алана из группы.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
ignore_user_abort(true); // отправитель может не дождаться ответа, событие всё равно должно попасть в очередь

$secret = (string) cfg('tg_secret');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}

$raw = (string) file_get_contents('php://input');
Queue::kick(Queue::push('tg', $raw));
echo 'OK';
