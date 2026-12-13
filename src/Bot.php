<?php
// Логика бота: входящие из WhatsApp, ответы ИИ, команды и ответы Алана из Telegram.
declare(strict_types=1);

final class Bot
{
    // ---------- WhatsApp → бот ----------

    public static function onWhatsApp(array $payload): void
    {
        $store = Store::get();
        $toProcess = []; // wa_id => [id последнего сообщения клиента, id сообщения WhatsApp]

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                $names = [];
                foreach ($v['contacts'] ?? [] as $c) {
                    $names[$c['wa_id'] ?? ''] = $c['profile']['name'] ?? null;
                }
                foreach ($v['messages'] ?? [] as $m) {
                    $from = (string) ($m['from'] ?? '');
                    if ($from === '') {
                        continue;
                    }
                    [$text, $mediaId, $mediaLabel] = self::describe($m);
                    $chat = $store->ensureChat($from, $names[$from] ?? null);
                    $id = $store->addMessage($from, 'client', $text, (string) ($m['id'] ?? ''));
                    if ($id === null) {
                        continue; // повтор вебхука
                    }
                    $topic = self::topicFor($chat);
                    if ($mediaId) {
                        $file = WhatsApp::downloadMedia($mediaId);
                        $file ? Telegram::sendFile($file[0], $file[1], '👤 ' . $text, $topic)
                              : Telegram::send('👤 ' . $text . "\n(файл скачать не удалось)", $topic);
                    } else {
                        Telegram::send('👤 ' . $text, $topic);
                    }
                    $toProcess[$from] = [$id, (string) ($m['id'] ?? '')];
                }
                foreach ($v['statuses'] ?? [] as $s) {
                    if (($s['status'] ?? '') === 'failed') {
                        $to = (string) ($s['recipient_id'] ?? '');
                        $err = $s['errors'][0]['title'] ?? ($s['errors'][0]['message'] ?? 'неизвестная ошибка');
                        $chat = $store->chat($to);
                        Telegram::send("⚠️ Сообщение клиенту не доставлено: $err", $chat['topic_id'] ?? null);
                    }
                }
            }
        }

        foreach ($toProcess as $waId => [$msgId, $waMsgId]) {
            self::process((string) $waId, $msgId, $waMsgId);
        }
    }

    /** Текст для истории + id медиа, если есть. */
    private static function describe(array $m): array
    {
        $type = $m['type'] ?? 'unknown';
        $caption = fn(string $k) => trim((string) ($m[$k]['caption'] ?? ''));
        return match ($type) {
            'text' => [(string) ($m['text']['body'] ?? ''), null, null],
            'image' => ['[клиент прислал фото]' . ($caption('image') ? ' ' . $caption('image') : ''), $m['image']['id'] ?? null, 'фото'],
            'audio' => ['[клиент прислал голосовое сообщение, ИИ его не слышит]', $m['audio']['id'] ?? null, 'голосовое'],
            'video' => ['[клиент прислал видео]' . ($caption('video') ? ' ' . $caption('video') : ''), $m['video']['id'] ?? null, 'видео'],
            'document' => ['[клиент прислал файл ' . ($m['document']['filename'] ?? '') . ']' . ($caption('document') ? ' ' . $caption('document') : ''), $m['document']['id'] ?? null, 'файл'],
            'sticker' => ['[стикер]', null, null],
            'location' => ['[клиент прислал геолокацию]', null, null],
            'contacts' => ['[клиент прислал контакт]', null, null],
            'button' => [(string) ($m['button']['text'] ?? '[нажал кнопку]'), null, null],
            'interactive' => [(string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '[ответ на кнопку]'), null, null],
            'reaction' => ['[реакция ' . ($m['reaction']['emoji'] ?? '') . ']', null, null],
            default => ['[сообщение типа ' . $type . ', ИИ его не видит]', null, null],
        };
    }

    /** Тема клиента в Telegram; создаёт при первом сообщении. */
    private static function topicFor(array $chat): ?int
    {
        if (!empty($chat['topic_id'])) {
            return (int) $chat['topic_id'];
        }
        $title = trim(($chat['name'] ?: 'Клиент') . ' +' . $chat['wa_id']);
        $topic = Telegram::createTopic($title);
        if ($topic) {
            Store::get()->update($chat['wa_id'], ['topic_id' => $topic]);
            Telegram::send("Новый клиент в WhatsApp: {$title}\nОтвечает ИИ. Чтобы ответить самому, просто напиши здесь.\n/ai включить ИИ, /stop выключить ИИ в этом чате.", $topic, true);
        }
        return $topic;
    }

    /** Ответ ИИ после паузы: клиент часто пишет несколькими сообщениями подряд. */
    public static function process(string $waId, int $myMsgId, string $waMsgId = ''): void
    {
        $store = Store::get();
        $delay = (int) cfg('debounce_seconds', 6);
        if ($delay > 0) {
            sleep($delay);
        }
        if ($store->lastClientMessageId($waId) !== $myMsgId) {
            return; // пришло ещё сообщение, ответит обработчик того сообщения
        }

        $lock = fopen(DATA_DIR . '/chat-' . preg_replace('/\D/', '', $waId) . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $chat = $store->chat($waId);
                if (!$chat || !self::aiActive($chat)) {
                    return;
                }
                if ($waMsgId !== '') {
                    WhatsApp::readAndTyping($waMsgId);
                }
                $before = $store->lastClientMessageId($waId);
                $res = Brain::answer($store->history($waId), $chat);

                $chat = $store->chat($waId);
                if (!self::aiActive($chat)) {
                    return; // Алан ответил сам, пока ИИ думал
                }
                if ($store->lastClientMessageId($waId) !== $before) {
                    continue; // клиент дописал, пока ИИ думал: ответить с учётом нового
                }
                self::deliver($chat, $res);
                return;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function aiActive(array $chat): bool
    {
        if (!cfg('ai_enabled', true)) {
            return false;
        }
        if ($chat['mode'] === 'off') {
            return false;
        }
        if ($chat['mode'] === 'human') {
            if ((int) $chat['paused_until'] > time()) {
                return false;
            }
            Store::get()->update($chat['wa_id'], ['mode' => 'ai', 'paused_until' => 0]);
        }
        return true;
    }

    private static function deliver(array $chat, array $res): void
    {
        $store = Store::get();
        $topic = $chat['topic_id'] ? (int) $chat['topic_id'] : null;

        $parts = array_values(array_filter(array_map('trim', preg_split("/\n\s*\n/", $res['reply'])), fn($p) => $p !== ''));
        if (count($parts) > 3) {
            $parts = [...array_slice($parts, 0, 2), implode("\n\n", array_slice($parts, 2))];
        }
        foreach ($parts as $i => $part) {
            if ($i > 0) {
                usleep(1_200_000);
            }
            [$ok, $info] = WhatsApp::sendText($chat['wa_id'], $part);
            if ($ok) {
                $store->addMessage($chat['wa_id'], 'ai', $part, $info);
                Telegram::send('🤖 ' . $part, $topic, true);
            } else {
                Telegram::send("⚠️ ИИ не смог отправить ответ: $info\nТекст был такой:\n$part", $topic);
                break;
            }
        }

        if ($res['label'] && $topic && $res['label'] !== ($chat['label'] ?? null)) {
            Telegram::renameTopic($topic, $res['label'] . ' +' . $chat['wa_id']);
            $store->update($chat['wa_id'], ['label' => $res['label']]);
        }
        if ($res['handoff']) {
            $mention = cfg('tg_alan_username') ? '@' . ltrim((string) cfg('tg_alan_username'), '@') . ' ' : '';
            Telegram::send("🔔 {$mention}Нужен ты.\n" . ($res['note'] ?: 'ИИ просит посмотреть этот чат.'), $topic);
        }
    }

    // ---------- Telegram → бот ----------

    public static function onTelegram(array $update): void
    {
        $msg = $update['message'] ?? null;
        if (!$msg || ($msg['from']['is_bot'] ?? false)) {
            return;
        }
        $chatId = (string) ($msg['chat']['id'] ?? '');
        $text = trim((string) ($msg['text'] ?? $msg['caption'] ?? ''));
        $cmd = strtolower(explode('@', explode(' ', $text)[0])[0]);

        // Привязка группы: /bind в нужной группе (пока группа не привязана).
        if ($cmd === '/bind') {
            if (!cfg('tg_chat_id')) {
                save_cfg(['tg_chat_id' => $chatId, 'tg_alan_username' => $msg['from']['username'] ?? '']);
                Telegram::send("Готово, эта группа привязана к WhatsApp Prince Media. Сюда будут приходить все чаты, по теме на клиента.\n/status покажет состояние.");
            } elseif ((string) cfg('tg_chat_id') === $chatId) {
                Telegram::send('Эта группа уже привязана.');
            }
            return;
        }
        if ((string) cfg('tg_chat_id') !== $chatId) {
            return; // чужие чаты игнорируем
        }

        $topicId = isset($msg['message_thread_id']) && ($msg['is_topic_message'] ?? false) ? (int) $msg['message_thread_id'] : null;
        $chat = $topicId ? Store::get()->chatByTopic($topicId) : null;

        if (!$chat) {
            self::generalCommand($cmd, $text);
            return;
        }

        $store = Store::get();
        switch ($cmd) {
            case '/ai':
                $store->update($chat['wa_id'], ['mode' => 'ai', 'paused_until' => 0]);
                Telegram::send('ИИ снова отвечает этому клиенту.', $topicId, true);
                return;
            case '/stop':
                $store->update($chat['wa_id'], ['mode' => 'off', 'paused_until' => 0]);
                Telegram::send('ИИ выключен в этом чате. Включить: /ai', $topicId, true);
                return;
        }
        if ($text === '' || str_starts_with($text, '/')) {
            if (isset($msg['photo']) || isset($msg['document']) || isset($msg['voice'])) {
                Telegram::send('Пока пересылаю клиенту только текст. Файл отправь ему с телефона или напиши текстом.', $topicId, true);
            }
            return;
        }

        // Алан отвечает клиенту сам.
        [$ok, $info] = WhatsApp::sendText($chat['wa_id'], $text);
        if (!$ok) {
            Telegram::send("⚠️ Не отправлено: $info", $topicId);
            return;
        }
        $store->addMessage($chat['wa_id'], 'alan', $text, $info);
        $hours = (int) cfg('pause_hours', 12);
        $wasAi = $chat['mode'] === 'ai' || ($chat['mode'] === 'human' && (int) $chat['paused_until'] <= time());
        if ($chat['mode'] !== 'off') {
            $store->update($chat['wa_id'], ['mode' => 'human', 'paused_until' => time() + $hours * 3600]);
        }
        if ($wasAi) {
            Telegram::send("✓ Отправлено. ИИ молчит в этом чате {$hours} ч после твоего последнего сообщения. Вернуть сразу: /ai", $topicId, true);
        }
    }

    private static function generalCommand(string $cmd, string $text): void
    {
        if ($cmd === '/status') {
            $s = Store::get()->stats();
            $ai = cfg('ai_enabled', true) ? 'включён' : 'ВЫКЛЮЧЕН везде';
            Telegram::send("ИИ: $ai\nВсего клиентов: {$s['chats']}\nПисали сегодня: {$s['today']}\n\nКоманды здесь: /status, /pause (выключить ИИ во всех чатах), /resume (включить обратно).\nВ теме клиента: /ai, /stop, или просто напиши ответ.");
        } elseif ($cmd === '/pause') {
            save_cfg(['ai_enabled' => false]);
            Telegram::send('ИИ выключен во всех чатах. Включить: /resume');
        } elseif ($cmd === '/resume') {
            save_cfg(['ai_enabled' => true]);
            Telegram::send('ИИ снова отвечает клиентам.');
        }
    }
}
