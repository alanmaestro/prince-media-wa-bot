<?php
// Проверка бота на хостинге против поддельных Meta, Telegram и Claude. Закрыта ключом настройки.
// Боевые настройки и чаты не трогает: всё идёт в отдельную папку data/selftest.
//   /selftest.php?key=КЛЮЧ               запустить все сценарии и показать отчёт
//   /selftest.php/КЛЮЧ/app/wa.php ...    бот с тестовыми настройками
//   /selftest.php/КЛЮЧ/mock/...          поддельные API
declare(strict_types=1);

$root = dirname(__DIR__);
$hash = require $root . '/src/setup_key_hash.php';
$path = (string) ($_SERVER['PATH_INFO'] ?? '');
if (preg_match('#^/([\w-]+)(/.*)$#', $path, $m)) {
    [$key, $rest] = [$m[1], $m[2]];
} else {
    [$key, $rest] = [(string) ($_GET['key'] ?? ''), ''];
}
if (!hash_equals($hash, hash('sha256', $key))) {
    http_response_code(404);
    exit;
}

$tmp = $root . '/data/selftest';
$mockLog = "$tmp/mock.log";
putenv("PMBOT_DATA_DIR=$tmp");
putenv("MOCK_LOG=$mockLog");
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$self = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/selftest.php/' . $key;

if (preg_match('#^/app/(wa|tg|worker|setup)\.php$#', $rest, $m)) {
    require $root . '/public/' . $m[1] . '.php';
    exit;
}
if (str_starts_with($rest, '/mock/')) {
    $GLOBALS['MOCK_URI'] = substr($rest, 5);
    $GLOBALS['MOCK_BASE'] = "$self/mock";
    require $root . '/tests/mock.php';
    exit;
}
if ($rest !== '') {
    http_response_code(404);
    exit;
}

// Запуск сценариев.
set_time_limit(600);
ignore_user_abort(true);
header('Content-Type: text/plain; charset=utf-8');
header('X-Accel-Buffering: no');

$rm = function (string $d) use (&$rm): void {
    foreach (glob("$d/{,.}[!.]*", GLOB_BRACE) ?: [] as $f) {
        is_dir($f) ? $rm($f) : unlink($f);
    }
    @rmdir($d);
};
$rm($tmp);
mkdir($tmp, 0700, true);
touch($mockLog);

$secret = 'appsecret';
$tgSecret = 'tgsecret';
$D = 3;
$BASE = "$self/app";
$setupKey = $key;
$extraLogs = [];
file_put_contents("$tmp/config.json", json_encode([
    'anthropic_key' => 'sk-test', 'anthropic_base' => "$self/mock",
    'graph_base' => "$self/mock", 'tg_base' => "$self/mock",
    'wa_token' => 'watoken', 'wa_phone_id' => 'PHONE1', 'wa_app_secret' => $secret, 'wa_verify_token' => 'verify1',
    'tg_token' => '1:tg', 'tg_secret' => $tgSecret, 'tg_chat_id' => '-100500', 'tg_alan_username' => 'alan',
    'debounce_seconds' => $D, 'pause_hours' => 12, 'public_url' => $BASE,
]));

$started = microtime(true);
echo "Проверка бота на хостинге, PHP " . PHP_VERSION . "\n";
require $root . '/tests/scenarios.php';
echo $fails ? "\nПРОВАЛЕНО: $fails\n" : "\nВсё прошло\n";
echo 'Заняло ' . round(microtime(true) - $started) . " с\n";
