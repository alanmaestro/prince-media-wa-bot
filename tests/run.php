<?php
// Локальная проверка бота против поддельных API (tests/mock.php).
// Запуск: php tests/run.php  (сам поднимает два сервера на 8900 и 8901)
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/pmbot-test-' . getmypid();
mkdir($tmp, 0700, true);
$mockLog = "$tmp/mock.log";
touch($mockLog);
$secret = 'appsecret';
$tgSecret = 'tgsecret';

file_put_contents("$tmp/config.json", json_encode([
    'anthropic_key' => 'sk-test', 'anthropic_base' => 'http://127.0.0.1:8901',
    'graph_base' => 'http://127.0.0.1:8901', 'tg_base' => 'http://127.0.0.1:8901',
    'wa_token' => 'watoken', 'wa_phone_id' => 'PHONE1', 'wa_app_secret' => $secret, 'wa_verify_token' => 'verify1',
    'tg_token' => '1:tg', 'tg_secret' => $tgSecret, 'tg_chat_id' => '-100500', 'tg_alan_username' => 'alan',
    'debounce_seconds' => 2, 'pause_hours' => 12,
]));

$env = "PMBOT_DATA_DIR=" . escapeshellarg($tmp) . " MOCK_LOG=" . escapeshellarg($mockLog);
$php = PHP_BINARY;
$p1 = proc_open("$env exec $php -S 127.0.0.1:8901 " . escapeshellarg("$root/tests/mock.php"), [1 => ['file', "$tmp/m.out", 'a'], 2 => ['file', "$tmp/m.out", 'a']], $x);
$p2 = proc_open("$env PHP_CLI_SERVER_WORKERS=4 exec $php -S 127.0.0.1:8900 -t " . escapeshellarg("$root/public"), [1 => ['file', "$tmp/b.out", 'a'], 2 => ['file', "$tmp/b.out", 'a']], $y);
usleep(800_000);

$fails = 0;
// Проверка до запуска: тесты не трогают боевые данные.
if (realpath($tmp) === realpath($root . '/data')) { exit('test dir = data dir'); }
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? "  ✓ " : "  ✗ ") . $name . ($ok || $extra === '' ? '' : "  → $extra") . "\n";
    if (!$ok) {
        $fails++;
    }
}
function post(string $path, string $body, array $headers): array
{
    // Встроенный сервер PHP не умеет отвечать заранее, как хостинг, поэтому не ждём конца обработки.
    $ch = curl_init("http://127.0.0.1:8900/$path");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT_MS => 700]);
    $r = curl_exec($ch);
    $c = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$c, $r];
}
function wa(array $messages, string $from = '77011112233', string $name = 'Айгерим'): array
{
    global $secret;
    $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'PHONE1'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name]]],
        'messages' => array_map(fn($m) => $m + ['from' => $from, 'timestamp' => (string) time()], $messages),
    ]]]]]], JSON_UNESCAPED_UNICODE);
    return post('wa.php', $payload, ['Content-Type: application/json', 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $payload, $secret)]);
}
function tg(string $text, ?int $topic): array
{
    global $tgSecret;
    $msg = ['message_id' => random_int(1, 9999), 'from' => ['id' => 5, 'is_bot' => false, 'username' => 'alan'], 'chat' => ['id' => -100500, 'type' => 'supergroup'], 'text' => $text];
    if ($topic) {
        $msg += ['message_thread_id' => $topic, 'is_topic_message' => true];
    }
    return post('tg.php', json_encode(['update_id' => random_int(1, 1e6), 'message' => $msg], JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: ' . $tgSecret]);
}
function calls(): array
{
    global $mockLog;
    return array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($mockLog))));
}
function reset_calls(): void
{
    global $mockLog;
    file_put_contents($mockLog, '');
}
function waitFor(callable $cond, float $sec = 12): bool
{
    $end = microtime(true) + $sec;
    while (microtime(true) < $end) {
        if ($cond()) {
            return true;
        }
        usleep(200_000);
    }
    return false;
}
$sent = fn() => array_values(array_filter(calls(), fn($c) => preg_match('#/messages$#', $c['uri']) && str_starts_with($c['uri'], '/v') && !str_contains($c['body'] ?? '', '"status"')));
$tgSent = fn(string $needle = '') => array_values(array_filter(calls(), fn($c) => str_contains($c['uri'], '/sendMessage') && ($needle === '' || str_contains($c['body'], $needle))));
$db = fn() => new PDO("sqlite:$tmp/bot.sqlite");

try {
    echo "Проверка вебхуков\n";
    $ch = curl_init('http://127.0.0.1:8900/wa.php?hub.mode=subscribe&hub.verify_token=verify1&hub.challenge=12345');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    check('Meta подтверждение вебхука', curl_exec($ch) === '12345');
    $ch = curl_init('http://127.0.0.1:8900/wa.php?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
    check('Чужой маркер отклонён', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 403);
    [$c] = post('wa.php', '{"entry":[]}', ['X-Hub-Signature-256: sha256=bad']);
    check('Неподписанный вебхук отклонён', $c === 403);
    [$c] = post('tg.php', '{}', ['X-Telegram-Bot-Api-Secret-Token: wrong']);
    check('Чужой Telegram-вебхук отклонён', $c === 403);

    echo "Клиент пишет двумя сообщениями подряд\n";
    reset_calls();
    wa([['id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => 'Здравствуйте']]]);
    usleep(300_000);
    wa([['id' => 'wamid.in2', 'type' => 'text', 'text' => ['body' => 'Сколько стоит реклама?']]]);
    check('Ответ ИИ ушёл в WhatsApp', waitFor(fn() => count($sent()) >= 1));
    usleep(3_500_000);
    $out = $sent();
    check('Один ответ на оба сообщения (разбит на 2 части)', count($out) === 2, count($out) . ' отправок');
    $claude = array_values(array_filter(calls(), fn($c) => $c['uri'] === '/v1/messages'));
    check('Claude вызван один раз', count($claude) === 1, count($claude) . ' вызовов');
    $req = json_decode($claude[0]['body'] ?? '{}', true);
    check('В Claude оба сообщения клиента', str_contains(json_encode($req['messages'] ?? [], JSON_UNESCAPED_UNICODE), "Здравствуйте\\nСколько стоит"));
    check('Есть кэш системной инструкции', ($req['system'][0]['cache_control']['type'] ?? '') === 'ephemeral');
    check('Задан формат ответа (JSON-схема)', isset($req['output_config']['format']['schema']), json_encode($req['output_config'] ?? null, JSON_UNESCAPED_UNICODE));
    check('Задан effort', ($req['output_config']['effort'] ?? '') === 'medium');
    check('Модель claude-opus-5-5', ($req['model'] ?? '') === 'claude-opus-5-5');
    check('Тема в Telegram создана', count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'createForumTopic'))) === 1);
    check('Сообщения клиента и ИИ продублированы в Telegram', count($tgSent('👤')) === 2 && count($tgSent('🤖')) === 2);
    check('Тема переименована по ярлыку', count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'editForumTopic'))) === 1);
    check('Прочитано + «печатает»', count(array_filter(calls(), fn($c) => str_contains($c['body'] ?? '', 'typing_indicator'))) >= 1);

    echo "Повтор того же вебхука от Meta\n";
    reset_calls();
    wa([['id' => 'wamid.in2', 'type' => 'text', 'text' => ['body' => 'Сколько стоит реклама?']]]);
    usleep(3_500_000);
    check('Повтор проигнорирован', count($sent()) === 0 && count($tgSent()) === 0);

    echo "Клиент просит созвон → зовём Алана\n";
    reset_calls();
    wa([['id' => 'wamid.in3', 'type' => 'text', 'text' => ['body' => 'Давайте созвон завтра в 11']]]);
    check('Алан получил вызов с упоминанием', waitFor(fn() => count($tgSent('@alan')) === 1));

    echo "Алан отвечает сам из Telegram\n";
    $topic = (int) $db()->query("SELECT topic_id FROM chats WHERE wa_id='77011112233'")->fetchColumn();
    reset_calls();
    tg('Добрый день! Подтверждаю завтра в 11, ссылку пришлю утром', $topic);
    check('Ответ Алана ушёл клиенту', waitFor(fn() => count($sent()) === 1));
    $mode = $db()->query("SELECT mode FROM chats WHERE wa_id='77011112233'")->fetchColumn();
    check('ИИ в этом чате на паузе', $mode === 'human', (string) $mode);
    reset_calls();
    wa([['id' => 'wamid.in4', 'type' => 'text', 'text' => ['body' => 'Спасибо, жду']]]);
    usleep(3_500_000);
    check('ИИ молчит, сообщение клиента в Telegram', count($sent()) === 0 && count($tgSent('👤')) === 1);
    reset_calls();
    tg('/ai', $topic);
    check('/ai включает ИИ', waitFor(fn() => $db()->query("SELECT mode FROM chats WHERE wa_id='77011112233'")->fetchColumn() === 'ai'));

    echo "Клиент дописывает, пока ИИ думает\n";
    reset_calls();
    wa([['id' => 'wamid.s1', 'type' => 'text', 'text' => ['body' => 'медленно ответьте']]], '77022223344', 'Ерлан');
    usleep(2_800_000); // ИИ уже думает (4 сек)
    wa([['id' => 'wamid.s2', 'type' => 'text', 'text' => ['body' => 'и ещё вопрос']]], '77022223344', 'Ерлан');
    waitFor(fn() => count($sent()) >= 2, 20);
    usleep(1_500_000);
    $claude = array_values(array_filter(calls(), fn($c) => $c['uri'] === '/v1/messages'));
    $lastReq = json_decode(end($claude)['body'] ?? '{}', true);
    check('Ответ учёл дописанное сообщение', str_contains(json_encode($lastReq['messages'] ?? [], JSON_UNESCAPED_UNICODE), 'и ещё вопрос'));
    check('Клиенту ушёл только один ответ (2 части)', count($sent()) === 2, count($sent()) . ' отправок');

    echo "Фото от клиента\n";
    reset_calls();
    wa([['id' => 'wamid.p1', 'type' => 'image', 'image' => ['id' => 'media777', 'caption' => 'вот наша реклама']]], '77033334455', 'Дана');
    check('Фото переслано в Telegram', waitFor(fn() => count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'sendPhoto'))) === 1));

    echo "Прошло 24 часа: WhatsApp не принимает текст\n";
    reset_calls();
    wa([['id' => 'wamid.e1', 'type' => 'text', 'text' => ['body' => 'привет']]], '77000000024', 'Старый');
    check('Ошибка понятно описана в Telegram', waitFor(fn() => count($tgSent('24 часов')) === 1));

    echo "Команды в общем чате\n";
    reset_calls();
    tg('/pause', null);
    check('/pause выключает ИИ везде', waitFor(fn() => json_decode(file_get_contents("$tmp/config.json"), true)['ai_enabled'] === false));
    wa([['id' => 'wamid.x1', 'type' => 'text', 'text' => ['body' => 'алло']]], '77044445566', 'Тест');
    usleep(3_500_000);
    check('При паузе ИИ не отвечает', count($sent()) === 0);
    tg('/resume', null);
    check('/resume включает', waitFor(fn() => json_decode(file_get_contents("$tmp/config.json"), true)['ai_enabled'] === true));
    tg('/status', null);
    check('/status отвечает', waitFor(fn() => count($tgSent('Всего клиентов')) === 1));

    echo "Страница настройки\n";
    $ch = curl_init('http://127.0.0.1:8900/setup.php?key=wrong');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
    check('Без ключа 404', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 404);
    $key = trim((string) @file_get_contents("$root/data/SETUP_KEY.txt"));
    if ($key !== '') { // ключ есть только на компьютере, на хостинге этот шаг пропускается
        $ch = curl_init('http://127.0.0.1:8900/setup.php?key=' . urlencode($key));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $html = (string) curl_exec($ch);
        check('С ключом открывается, проверки зелёные', substr_count($html, 'class="ok">✓') >= 5, strip_tags(substr($html, 0, 3000)));
        check('Ключи на странице не светятся', !str_contains($html, 'watoken') && !str_contains($html, 'sk-test') && !str_contains($html, 'appsecret'));
    }

    $errs = trim((string) shell_exec('grep -iE "error|warning|fatal" ' . escapeshellarg("$tmp/bot.log") . ' ' . escapeshellarg("$tmp/b.out") . ' 2>/dev/null | grep -v "WA send to 77000000024" | head -20'));
    check('Без ошибок в журнале', $errs === '', $errs);
} finally {
    proc_terminate($p1);
    proc_terminate($p2);
    echo $fails ? "\nПРОВАЛЕНО: $fails\n" : "\nВсё прошло\n";
    echo "Папка теста: $tmp\n";
}
exit($fails ? 1 : 0);
