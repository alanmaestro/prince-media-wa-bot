<?php
// Сценарии проверки бота. Подключаются из tests/run.php (компьютер) и public/selftest.php (хостинг).
// Ждут переменные: $BASE (адрес бота), $tmp (папка теста), $mockLog, $secret, $tgSecret, $setupKey, $D (пауза перед ответом, сек).
declare(strict_types=1);

$fails = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? "  ✓ " : "  ✗ ") . $name . ($ok || $extra === '' ? '' : "  → $extra") . "\n";
    if (!$ok) {
        $fails++;
    }
    @ob_flush();
    flush();
}
/** Отправить вебхук и не ждать конца обработки (как Meta: ей нужен только быстрый «OK»). */
function post(string $path, string $body, array $headers, int $timeoutMs = 1000): array
{
    global $BASE;
    $ch = curl_init("$BASE/$path");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT_MS => $timeoutMs, CURLOPT_NOSIGNAL => true]);
    $r = curl_exec($ch);
    $c = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$c, $r];
}
function get(string $path): array
{
    global $BASE;
    $ch = curl_init("$BASE/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $r = (string) curl_exec($ch);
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
    return post('tg.php', json_encode(['update_id' => random_int(1, 1000000), 'message' => $msg], JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: ' . $tgSecret]);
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
function waitFor(callable $cond, float $sec = 15): bool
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
/** Подождать, пока бот точно закончит с сообщением (пауза + запас). */
function settle(): void
{
    global $D;
    usleep((int) (($D + 2) * 1_000_000));
}
// Сообщения клиенту: POST /v23.0/<id номера>/messages (не Claude /v1/messages и не отметка «прочитано»).
$sent = fn() => array_values(array_filter(calls(), fn($c) => preg_match('#^/v[\d.]+/\w+/messages$#', $c['uri']) && !str_contains($c['body'] ?? '', '"status"')));
$dump = fn() => implode(' | ', array_map(fn($c) => $c['uri'] . ' ' . mb_substr((string) ($c['body'] ?? ''), 0, 160), $sent()));
$tgSent = fn(string $needle = '') => array_values(array_filter(calls(), fn($c) => str_contains($c['uri'], '/sendMessage') && ($needle === '' || str_contains($c['body'], $needle))));
$db = fn() => new PDO("sqlite:$tmp/bot.sqlite");
$mode = fn(string $wa) => $db()->query("SELECT mode FROM chats WHERE wa_id='$wa'")->fetchColumn();

echo "Проверка вебхуков\n";
check('Meta подтверждение вебхука', get('wa.php?hub.mode=subscribe&hub.verify_token=verify1&hub.challenge=12345')[1] === '12345');
check('Чужой маркер отклонён', get('wa.php?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')[0] === 403);
check('Неподписанный вебхук отклонён', post('wa.php', '{"entry":[]}', ['X-Hub-Signature-256: sha256=bad'], 15000)[0] === 403);
check('Чужой Telegram-вебхук отклонён', post('tg.php', '{}', ['X-Telegram-Bot-Api-Secret-Token: wrong'], 15000)[0] === 403);
$t = microtime(true);
[$c] = post('wa.php', json_encode(['entry' => []]), ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', json_encode(['entry' => []]), $secret)], 15000);
$t = microtime(true) - $t;
check('Вебхук отвечает быстро', $c === 200 && $t < 5, "HTTP $c за " . round($t, 1) . ' с');

echo "Клиент пишет двумя сообщениями подряд\n";
reset_calls();
wa([['id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => 'Здравствуйте']]]);
usleep(300_000);
wa([['id' => 'wamid.in2', 'type' => 'text', 'text' => ['body' => 'Сколько стоит реклама?']]]);
check('Ответ ИИ ушёл в WhatsApp', waitFor(fn() => count($sent()) >= 1));
settle();
$out = $sent();
check('Один ответ на оба сообщения (разбит на 2 части)', count($out) === 2, count($out) . ' отправок: ' . $dump());
$claude = array_values(array_filter(calls(), fn($c) => $c['uri'] === '/v1/messages'));
check('Claude вызван один раз', count($claude) === 1, count($claude) . ' вызовов');
$req = json_decode($claude[0]['body'] ?? '{}', true);
check('В Claude оба сообщения клиента', str_contains(json_encode($req['messages'] ?? [], JSON_UNESCAPED_UNICODE), "Здравствуйте\\nСколько стоит"));
check('Есть кэш системной инструкции', ($req['system'][0]['cache_control']['type'] ?? '') === 'ephemeral');
check('Задан формат ответа (JSON-схема)', isset($req['output_config']['format']['schema']), json_encode($req['output_config'] ?? null, JSON_UNESCAPED_UNICODE));
check('Задан effort', ($req['output_config']['effort'] ?? '') === 'medium');
check('Модель claude-opus-5-5', ($req['model'] ?? '') === 'claude-opus-5-5');
check('Тема в Telegram создана', count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'createForumTopic'))) === 1);
check('Сообщения клиента и ИИ продублированы в Telegram', count($tgSent('👤')) === 2 && count($tgSent('🤖')) === 2, count($tgSent('👤')) . ' 👤, ' . count($tgSent('🤖')) . ' 🤖');
check('Тема переименована по ярлыку', count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'editForumTopic'))) === 1);
check('Прочитано + «печатает»', count(array_filter(calls(), fn($c) => str_contains($c['body'] ?? '', 'typing_indicator'))) >= 1);

echo "Повтор того же вебхука от Meta\n";
reset_calls();
wa([['id' => 'wamid.in2', 'type' => 'text', 'text' => ['body' => 'Сколько стоит реклама?']]]);
settle();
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
check('ИИ в этом чате на паузе', $mode('77011112233') === 'human', (string) $mode('77011112233'));
reset_calls();
wa([['id' => 'wamid.in4', 'type' => 'text', 'text' => ['body' => 'Спасибо, жду']]]);
settle();
check('ИИ молчит, сообщение клиента в Telegram', count($sent()) === 0 && count($tgSent('👤')) === 1);
reset_calls();
tg('/ai', $topic);
check('/ai включает ИИ', waitFor(fn() => $mode('77011112233') === 'ai'));

echo "Клиент дописывает, пока ИИ думает\n";
reset_calls();
$t0 = microtime(true);
wa([['id' => 'wamid.s1', 'type' => 'text', 'text' => ['body' => 'медленно ответьте']]], '77022223344', 'Ерлан');
$until = $t0 + $D + 1.5; // ИИ уже думает (поддельный Claude думает 4 сек)
usleep((int) max(0, ($until - microtime(true)) * 1_000_000));
wa([['id' => 'wamid.s2', 'type' => 'text', 'text' => ['body' => 'и ещё вопрос']]], '77022223344', 'Ерлан');
waitFor(fn() => count($sent()) >= 2, 25);
settle();
$claude = array_values(array_filter(calls(), fn($c) => $c['uri'] === '/v1/messages'));
$lastReq = json_decode(end($claude)['body'] ?? '{}', true);
check('Ответ учёл дописанное сообщение', str_contains(json_encode($lastReq['messages'] ?? [], JSON_UNESCAPED_UNICODE), 'и ещё вопрос'));
check('Клиенту ушёл только один ответ (2 части)', count($sent()) === 2, count($sent()) . ' отправок: ' . $dump());

echo "Фото от клиента\n";
reset_calls();
wa([['id' => 'wamid.p1', 'type' => 'image', 'image' => ['id' => 'media777', 'caption' => 'вот наша реклама']]], '77033334455', 'Дана');
check('Фото переслано в Telegram', waitFor(fn() => count(array_filter(calls(), fn($c) => str_contains($c['uri'], 'sendPhoto'))) === 1));
waitFor(fn() => count($sent()) >= 2); // дождаться ответа ИИ, чтобы он не попал в следующий сценарий

echo "Прошло 24 часа: WhatsApp не принимает текст\n";
reset_calls();
wa([['id' => 'wamid.e1', 'type' => 'text', 'text' => ['body' => 'привет']]], '77000000024', 'Старый');
check('Ошибка понятно описана в Telegram', waitFor(fn() => count($tgSent('24 часов')) === 1));
settle();

echo "Команды в общем чате\n";
$cfgNow = fn() => json_decode((string) file_get_contents("$tmp/config.json"), true);
reset_calls();
tg('/pause', null);
check('/pause выключает ИИ везде', waitFor(fn() => ($cfgNow()['ai_enabled'] ?? null) === false));
wa([['id' => 'wamid.x1', 'type' => 'text', 'text' => ['body' => 'алло']]], '77044445566', 'Тест');
settle();
check('При паузе ИИ не отвечает', count($sent()) === 0, $dump());
tg('/resume', null);
check('/resume включает', waitFor(fn() => ($cfgNow()['ai_enabled'] ?? null) === true));
tg('/status', null);
check('/status отвечает', waitFor(fn() => count($tgSent('Всего клиентов')) === 1));

echo "Страница настройки\n";
check('Без ключа 404', get('setup.php?key=wrong')[0] === 404);
if ($setupKey !== '') {
    [, $html] = get('setup.php?key=' . urlencode($setupKey));
    check('С ключом открывается, проверки зелёные', substr_count($html, 'class="ok">✓') >= 5, mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($html))), 0, 600));
    check('Ключи на странице не светятся', !str_contains($html, 'watoken') && !str_contains($html, 'sk-test') && !str_contains($html, 'appsecret'));
    reset_calls();
    [, $html] = post('setup.php', http_build_query(['key' => $setupKey, 'action' => 'wa_connect']), ['Content-Type: application/x-www-form-urlencoded'], 20000);
    $uris = array_column(calls(), 'uri');
    check('Кнопка «Подключить номер»: номер включён и подписка на сообщения',
        str_contains($html, 'номер включён для бота') && str_contains($html, 'будут приходить боту')
        && str_contains($html, 'адрес бота передан') && in_array('/v23.0/APP1/subscriptions', $uris, true)
        && in_array('/v23.0/PHONE1/register', $uris, true) && in_array('/v23.0/WABA1/subscribed_apps', $uris, true)
        && ($cfgNow()['wa_connected_phone'] ?? '') === 'PHONE1',
        mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($html))), 0, 400) . ' | ' . implode(', ', $uris));
}

echo "Очередь\n";
check('Очередь пуста, всё обработано', waitFor(fn() => count(glob("$tmp/queue/*") ?: []) === 0, 10), implode(', ', array_map('basename', glob("$tmp/queue/*") ?: [])));

$errs = [];
foreach (array_merge(["$tmp/bot.log"], $extraLogs ?? []) as $f) {
    foreach (preg_split('/\n/', (string) @file_get_contents($f)) as $line) {
        if (preg_match('/error|warning|fatal|застрял|не стартовал|с попытки/i', $line) && !str_contains($line, 'WA send to 77000000024')) {
            $errs[] = $line;
        }
    }
}
check('Без ошибок в журнале', !$errs, implode("\n", array_slice($errs, 0, 15)));
