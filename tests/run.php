<?php
// Проверка бота на компьютере против поддельных API (tests/mock.php).
// Запуск: php tests/run.php  (сам поднимает два сервера на 8900 и 8901). На хостинге то же самое: /selftest.php?key=...
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/pmbot-test-' . getmypid();
mkdir($tmp, 0700, true);
$mockLog = "$tmp/mock.log";
touch($mockLog);
$secret = 'appsecret';
$tgSecret = 'tgsecret';
$D = 2;
$BASE = 'http://127.0.0.1:8900';

file_put_contents("$tmp/config.json", json_encode([
    'anthropic_key' => 'sk-test', 'anthropic_base' => 'http://127.0.0.1:8901',
    'graph_base' => 'http://127.0.0.1:8901', 'tg_base' => 'http://127.0.0.1:8901',
    'wa_token' => 'watoken', 'wa_phone_id' => 'PHONE1', 'wa_app_secret' => $secret, 'wa_verify_token' => 'verify1',
    'tg_token' => '1:tg', 'tg_secret' => $tgSecret, 'tg_chat_id' => '-100500', 'tg_alan_username' => 'alan',
    'debounce_seconds' => $D, 'pause_hours' => 12, 'public_url' => $BASE,
]));

$env = "PMBOT_DATA_DIR=" . escapeshellarg($tmp) . " MOCK_LOG=" . escapeshellarg($mockLog);
$php = PHP_BINARY;
$p1 = proc_open("$env exec $php -S 127.0.0.1:8901 " . escapeshellarg("$root/tests/mock.php"), [1 => ['file', "$tmp/m.out", 'a'], 2 => ['file', "$tmp/m.out", 'a']], $x);
$p2 = proc_open("$env PHP_CLI_SERVER_WORKERS=8 exec $php -S 127.0.0.1:8900 -t " . escapeshellarg("$root/public"), [1 => ['file', "$tmp/b.out", 'a'], 2 => ['file', "$tmp/b.out", 'a']], $y);
usleep(800_000);
if (realpath($tmp) === realpath($root . '/data')) {
    exit('test dir = data dir');
}
$setupKey = trim((string) @file_get_contents("$root/data/SETUP_KEY.txt"));
$extraLogs = ["$tmp/b.out"];

try {
    require __DIR__ . '/scenarios.php';
} finally {
    proc_terminate($p1);
    proc_terminate($p2);
    echo $fails ? "\nПРОВАЛЕНО: $fails\n" : "\nВсё прошло\n";
    echo "Папка теста: $tmp\n";
}
exit($fails ? 1 : 0);
