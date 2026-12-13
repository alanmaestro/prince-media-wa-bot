<?php
// Вебхук Telegram: ответы и команды Алана из группы.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

$secret = (string) cfg('tg_secret');
if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}

$raw = (string) file_get_contents('php://input');
respond_now();

try {
    Bot::onTelegram(json_decode($raw, true) ?: []);
} catch (\Throwable $e) {
    logline('TG handler error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}
