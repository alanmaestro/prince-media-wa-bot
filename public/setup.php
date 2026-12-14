<?php
// Страница настройки: сюда Алан вставляет ключи. Открывается только по секретной ссылке ?key=...
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
$hash = require dirname(__DIR__) . '/src/setup_key_hash.php';
$key = (string) ($_GET['key'] ?? $_POST['key'] ?? '');
if ($key === '' || !hash_equals($hash, hash('sha256', $key))) {
    http_response_code(404);
    echo 'Not found';
    exit;
}

$fields = [
    'anthropic_key' => ['Ключ Claude API', 'console.anthropic.com → API keys. Начинается с sk-ant-'],
    'tg_token' => ['Токен Telegram-бота', 'Из @BotFather, вида 123456:ABC...'],
    'wa_token' => ['Постоянный токен WhatsApp', 'Meta Business → Системные пользователи → Сгенерировать токен'],
    'wa_phone_id' => ['ID номера WhatsApp', 'developers.facebook.com → приложение → WhatsApp → Настройка API → Phone number ID'],
    'wa_waba_id' => ['ID аккаунта WhatsApp (WABA)', 'Необязательно. Meta Business → WhatsApp Manager → ID аккаунта. Нужен, если бот сам не нашёл аккаунт'],
    'wa_app_secret' => ['Секрет приложения Meta', 'developers.facebook.com → приложение → Настройки → Основное → Секрет приложения'],
];

$notes = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'install') {
    $out = Installer::composerInstall();
    file_put_contents(DATA_DIR . '/deploy.log', '=== установка библиотек ' . date('Y-m-d H:i:s') . "\n" . $out);
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?key=' . urlencode($key));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($_POST['action'] ?? '', ['install', 'wa_connect'], true)) {
    $new = [];
    foreach (array_keys($fields) as $f) {
        $new[$f] = trim((string) ($_POST[$f] ?? ''));
    }
    $new['public_url'] = base_url();
    if (!cfg('wa_verify_token')) {
        $new['wa_verify_token'] = random_token(18);
    }
    if (!cfg('tg_secret')) {
        $new['tg_secret'] = random_token(24);
    }
    save_cfg($new);
    if (cfg('tg_token')) {
        $r = Telegram::api('setWebhook', [
            'url' => base_url() . '/tg.php',
            'secret_token' => cfg('tg_secret'),
            'allowed_updates' => ['message'],
            'drop_pending_updates' => true,
        ]);
        $notes[] = ($r['ok'] ?? false) ? 'Telegram: вебхук подключён.' : 'Telegram: не получилось подключить вебхук (' . ($r['description'] ?? '?') . ').';
    }
    // Номер WhatsApp включается один раз, сразу после того как вставлены токен и ID номера.
    if (cfg('wa_token') && cfg('wa_phone_id') && cfg('wa_connected_phone') !== cfg('wa_phone_id')) {
        $notes = array_merge($notes, WhatsApp::connect());
    }
    $notes[] = 'Сохранено.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'wa_connect' && cfg('wa_token') && cfg('wa_phone_id')) {
    $notes = WhatsApp::connect();
}

// Проверки
$checks = [];
$checks[] = ['Библиотеки', HAVE_VENDOR, (HAVE_VENDOR ? 'установлены' : 'не установлены, нажми «Установить библиотеки» внизу') . ', PHP ' . PHP_VERSION];
if (cfg('tg_token')) {
    $me = Telegram::api('getMe');
    $checks[] = ['Telegram-бот', ($me['ok'] ?? false), ($me['ok'] ?? false) ? '@' . $me['result']['username'] : ($me['description'] ?? 'ошибка')];
    $wh = Telegram::api('getWebhookInfo')['result'] ?? [];
    $whOk = ($wh['url'] ?? '') === base_url() . '/tg.php' && empty($wh['last_error_message']);
    $checks[] = ['Связь с Telegram', $whOk, ($wh['url'] ?? '') === '' ? 'вебхук не подключён, нажми «Сохранить и проверить»'
        : (($wh['url'] ?? '') . (empty($wh['last_error_message']) ? '' : ', ошибка: ' . $wh['last_error_message'] . ' (' . date('H:i', (int) ($wh['last_error_date'] ?? 0)) . ')')
        . ', в очереди у Telegram: ' . (int) ($wh['pending_update_count'] ?? 0))];
    $checks[] = ['Группа в Telegram', (bool) cfg('tg_chat_id'), cfg('tg_chat_id') ? 'привязана' : 'добавь бота в группу админом и напиши там /bind'];
} else {
    $checks[] = ['Telegram-бот', false, 'нет токена'];
}
if (cfg('wa_token') && cfg('wa_phone_id')) {
    [$code, $data] = WhatsApp::phoneInfo();
    $checks[] = ['WhatsApp', $code === 200, $code === 200 ? (($data['display_phone_number'] ?? '') . ', ' . ($data['verified_name'] ?? '') . ', статус имени: ' . ($data['name_status'] ?? '?') . ', подключение: ' . ($data['status'] ?? '?') . ' / ' . ($data['platform_type'] ?? '?')) : ($data['error']['message'] ?? "HTTP $code")];
} else {
    $checks[] = ['WhatsApp', false, 'нет токена или ID номера'];
}
$checks[] = ['Подпись вебхуков Meta', (bool) cfg('wa_app_secret'), cfg('wa_app_secret') ? 'секрет есть' : 'нет секрета приложения'];
if (cfg('anthropic_key') && HAVE_VENDOR) {
    try {
        $m = Brain::client()->models->retrieve((string) cfg('model', 'claude-opus-5-5'));
        $checks[] = ['Claude', true, 'ключ работает, модель ' . $m->id];
    } catch (\Throwable $e) {
        $checks[] = ['Claude', false, mb_substr($e->getMessage(), 0, 200)];
    }
} else {
    $checks[] = ['Claude', false, 'нет ключа'];
}

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Настройка WhatsApp-бота</title>
<style>
body{font:16px/1.45 system-ui,sans-serif;max-width:680px;margin:32px auto;padding:0 16px;color:#111}
h1{font-size:24px}label{display:block;font-weight:600;margin-top:18px}
small{display:block;color:#666;font-weight:400}input[type=password]{width:100%;padding:10px;font-size:15px;box-sizing:border-box;margin-top:6px}
button{margin-top:22px;padding:12px 22px;font-size:16px;background:#111;color:#fff;border:0;border-radius:8px;cursor:pointer}
.ok{color:#0a7a2f}.bad{color:#b3261e}table{border-collapse:collapse;width:100%;margin-top:10px}td{padding:6px 4px;border-bottom:1px solid #eee;vertical-align:top}
code{background:#f3f3f3;padding:2px 6px;border-radius:4px;word-break:break-all}.box{background:#f7f7f7;padding:14px;border-radius:8px;margin-top:20px}
</style></head><body>
<h1>WhatsApp-бот Prince Media</h1>
<?php foreach ($notes as $n): ?><p><b><?= $h($n) ?></b></p><?php endforeach; ?>

<h2>Состояние</h2>
<table><?php foreach ($checks as [$name, $ok, $info]): ?>
<tr><td><?= $ok ? '<span class="ok">✓</span>' : '<span class="bad">✗</span>' ?> <?= $h($name) ?></td><td><?= $h($info) ?></td></tr>
<?php endforeach; ?></table>

<?php if (cfg('wa_verify_token')): ?>
<div class="box"><b>Для Meta (WhatsApp → Конфигурация → Вебхук):</b><br>
URL обратного вызова: <code><?= $h(base_url() . '/wa.php') ?></code><br>
Маркер подтверждения: <code><?= $h(cfg('wa_verify_token')) ?></code><br>
Подписка: поле <code>messages</code></div>
<?php endif; ?>

<h2>Ключи</h2>
<p>Пустое поле = оставить как есть. Сохранённые ключи на странице не показываются.</p>
<form method="post">
<input type="hidden" name="key" value="<?= $h($key) ?>">
<?php foreach ($fields as $f => [$label, $hint]): ?>
<label><?= $h($label) ?> <?= cfg($f) ? '<span class="ok">(сохранён)</span>' : '' ?><small><?= $h($hint) ?></small>
<input type="password" name="<?= $h($f) ?>" autocomplete="off"></label>
<?php endforeach; ?>
<button type="submit">Сохранить и проверить</button>
</form>

<h2>Обслуживание</h2>
<form method="post"><input type="hidden" name="key" value="<?= $h($key) ?>"><input type="hidden" name="action" value="install">
<button type="submit"><?= HAVE_VENDOR ? 'Переустановить библиотеки' : 'Установить библиотеки' ?></button> <small>занимает до минуты</small></form>
<?php if (cfg('wa_token') && cfg('wa_phone_id')): ?>
<form method="post"><input type="hidden" name="key" value="<?= $h($key) ?>"><input type="hidden" name="action" value="wa_connect">
<button type="submit">Подключить номер WhatsApp заново</button> <small>включить номер для бота и подписаться на сообщения</small></form>
<?php endif; ?>

<?php if (is_file(DATA_DIR . '/bot.log')): ?>
<h2>Журнал бота (последние строки)</h2>
<pre style="white-space:pre-wrap;background:#f7f7f7;padding:12px;border-radius:8px;font-size:13px"><?= $h(implode("\n", array_slice(file(DATA_DIR . '/bot.log', FILE_IGNORE_NEW_LINES) ?: [], -25))) ?></pre>
<?php endif; ?>

<?php if (is_file(DATA_DIR . '/deploy.log')): ?>
<h2>Последняя заливка</h2>
<pre style="white-space:pre-wrap;background:#f7f7f7;padding:12px;border-radius:8px;font-size:13px"><?= $h(file_get_contents(DATA_DIR . '/deploy.log')) ?></pre>
<?php endif; ?>
</body></html>
