<?php
// Временная проверка хостинга: может ли PHP ответить сразу и продолжить работу. Закрыт ключом настройки.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

$hash = require dirname(__DIR__) . '/src/setup_key_hash.php';
if (!hash_equals($hash, hash('sha256', (string) ($_GET['key'] ?? '')))) {
    http_response_code(404);
    exit;
}

$mode = (string) ($_GET['mode'] ?? '');
$sec = min(110, max(1, (int) ($_GET['sec'] ?? 30)));
$tag = preg_replace('/\W/', '', (string) ($_GET['tag'] ?? 'x'));
$mark = fn(string $s) => file_put_contents(DATA_DIR . "/probe-$tag.txt", date('H:i:s') . " $s\n", FILE_APPEND);

if ($mode === 'flush') {
    $mark('start flush');
    respond_now();
    sleep($sec);
    $mark("done flush after $sec");
    exit;
}

if ($mode === 'work') {
    ignore_user_abort(true);
    set_time_limit(300);
    $mark('start work');
    sleep($sec);
    $mark("done work after $sec");
    exit;
}

if ($mode === 'kick') {
    // Пинаем сами себя и не ждём ответа.
    $url = base_url() . '/probe.php?' . http_build_query(['key' => $_GET['key'], 'mode' => 'work', 'sec' => $sec, 'tag' => $tag]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1500, CURLOPT_NOSIGNAL => true]);
    curl_exec($ch);
    $mark('kicked, curl errno ' . curl_errno($ch));
    echo 'kicked';
    exit;
}

if ($mode === 'show') {
    header('Content-Type: text/plain');
    foreach (glob(DATA_DIR . '/probe-*.txt') as $f) {
        echo basename($f), ":\n", file_get_contents($f), "\n";
    }
    echo 'fastcgi_finish_request: ', function_exists('fastcgi_finish_request') ? 'yes' : 'no', "\n";
    echo 'SAPI: ', PHP_SAPI, "\n";
    exit;
}

if ($mode === 'clean') {
    array_map('unlink', glob(DATA_DIR . '/probe-*.txt'));
    echo 'cleaned';
}
