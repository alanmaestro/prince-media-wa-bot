<?php
// Общая загрузка: настройки, журнал, HTTP-запросы.
declare(strict_types=1);

define('BOT_ROOT', dirname(__DIR__));
define('DATA_DIR', getenv('PMBOT_DATA_DIR') ?: BOT_ROOT . '/data');

date_default_timezone_set('Asia/Almaty');

define('HAVE_VENDOR', is_file(BOT_ROOT . '/vendor/autoload.php'));
if (HAVE_VENDOR) {
    require BOT_ROOT . '/vendor/autoload.php';
}
require __DIR__ . '/Store.php';
require __DIR__ . '/WhatsApp.php';
require __DIR__ . '/Telegram.php';
if (HAVE_VENDOR) {
    require __DIR__ . '/Brain.php'; // нужен SDK Claude из vendor/
}
require __DIR__ . '/Bot.php';
require __DIR__ . '/Queue.php';
require __DIR__ . '/Installer.php';

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0700, true);
}

$GLOBALS['PMBOT_CFG'] = null;

/** Значение настройки из data/config.json. */
function cfg(string $key, mixed $default = null): mixed
{
    if ($GLOBALS['PMBOT_CFG'] === null) {
        $f = DATA_DIR . '/config.json';
        $GLOBALS['PMBOT_CFG'] = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
    $v = $GLOBALS['PMBOT_CFG'][$key] ?? null;
    return ($v === null || $v === '') ? $default : $v;
}

/** Дописать/заменить настройки. Пустые значения не затирают старые. */
function save_cfg(array $new): void
{
    $f = DATA_DIR . '/config.json';
    $cur = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    foreach ($new as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $cur[$k] = $v;
    }
    file_put_contents($f, json_encode($cur, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($f, 0600);
    $GLOBALS['PMBOT_CFG'] = null;
}

function logline(string $msg): void
{
    $f = DATA_DIR . '/bot.log';
    if (is_file($f) && filesize($f) > 5_000_000) {
        @rename($f, $f . '.1');
    }
    file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * HTTP-запрос с JSON. Возвращает [код, разобранный ответ или null, сырой ответ].
 * $body: массив → JSON; строка → как есть; null → без тела.
 */
function http_req(string $method, string $url, array|string|null $body = null, array $headers = [], int $timeout = 30): array
{
    $ch = curl_init($url);
    $h = $headers;
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];
    if (is_array($body)) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
    } elseif (is_string($body)) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return [0, null, 'curl: ' . $err];
    }
    curl_close($ch);
    $data = json_decode($raw, true);
    return [$code, is_array($data) ? $data : null, $raw];
}

/** Ответить отправителю вебхука сразу и продолжить работу в фоне. */
function respond_now(int $code = 200, string $text = 'OK'): void
{
    ignore_user_abort(true);
    set_time_limit(300);
    http_response_code($code);
    header('Content-Type: text/plain');
    header('Content-Length: ' . strlen($text));
    header('Connection: close');
    echo $text;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        @ob_end_flush();
        flush();
    }
}

function random_token(int $bytes = 24): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function base_url(): string
{
    $fromCfg = cfg('public_url');
    if ($fromCfg) {
        return rtrim($fromCfg, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}
