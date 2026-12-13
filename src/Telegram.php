<?php
// Telegram Bot API: группа с темами, по теме на каждого клиента.
declare(strict_types=1);

final class Telegram
{
    public static function api(string $method, array $params = [], int $timeout = 20): array
    {
        $url = rtrim((string) cfg('tg_base', 'https://api.telegram.org'), '/') . '/bot' . cfg('tg_token') . '/' . $method;
        [$code, $data, $raw] = http_req('POST', $url, $params, [], $timeout);
        if (!($data['ok'] ?? false)) {
            logline("TG $method failed: HTTP $code " . mb_substr((string) $raw, 0, 300));
        }
        return $data ?? ['ok' => false, 'description' => "HTTP $code"];
    }

    /** Отправить текст в группу (в тему, если указана). Длинное режется на части. */
    public static function send(string $text, ?int $topicId = null, bool $silent = false): void
    {
        $chatId = cfg('tg_chat_id');
        if (!$chatId) {
            return;
        }
        foreach (self::chunks($text, 4000) as $part) {
            $p = ['chat_id' => $chatId, 'text' => $part, 'disable_web_page_preview' => true, 'disable_notification' => $silent];
            if ($topicId) {
                $p['message_thread_id'] = $topicId;
            }
            $r = self::api('sendMessage', $p);
            // Тему удалили вручную: пишем в общий чат, чтобы не потерять.
            if (!($r['ok'] ?? false) && $topicId && str_contains((string) ($r['description'] ?? ''), 'thread')) {
                unset($p['message_thread_id']);
                self::api('sendMessage', $p);
            }
        }
    }

    /** Отправить файл (фото, голосовое, документ клиента) в тему. */
    public static function sendFile(string $bytes, string $mime, string $caption, ?int $topicId): void
    {
        $chatId = cfg('tg_chat_id');
        if (!$chatId) {
            return;
        }
        [$method, $field] = match (true) {
            str_starts_with($mime, 'image/') => ['sendPhoto', 'photo'],
            $mime === 'audio/ogg' || str_contains($mime, 'opus') => ['sendVoice', 'voice'],
            str_starts_with($mime, 'audio/') => ['sendAudio', 'audio'],
            str_starts_with($mime, 'video/') => ['sendVideo', 'video'],
            default => ['sendDocument', 'document'],
        };
        $ext = explode(';', explode('/', $mime)[1] ?? 'bin')[0];
        $tmp = tempnam(sys_get_temp_dir(), 'wa') . '.' . $ext;
        file_put_contents($tmp, $bytes);
        $post = ['chat_id' => $chatId, 'caption' => mb_substr($caption, 0, 1000), $field => new CURLFile($tmp, $mime, 'file.' . $ext)];
        if ($topicId) {
            $post['message_thread_id'] = $topicId;
        }
        $ch = curl_init(rtrim((string) cfg('tg_base', 'https://api.telegram.org'), '/') . '/bot' . cfg('tg_token') . '/' . $method);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
        $raw = curl_exec($ch);
        curl_close($ch);
        @unlink($tmp);
        if (!(json_decode((string) $raw, true)['ok'] ?? false)) {
            logline("TG $method failed: " . mb_substr((string) $raw, 0, 300));
            self::send($caption . "\n(файл не удалось переслать)", $topicId);
        }
    }

    /** Создать тему для клиента. Возвращает id темы или null. */
    public static function createTopic(string $title): ?int
    {
        $r = self::api('createForumTopic', ['chat_id' => cfg('tg_chat_id'), 'name' => mb_substr($title, 0, 120)]);
        return isset($r['result']['message_thread_id']) ? (int) $r['result']['message_thread_id'] : null;
    }

    public static function renameTopic(int $topicId, string $title): void
    {
        self::api('editForumTopic', ['chat_id' => cfg('tg_chat_id'), 'message_thread_id' => $topicId, 'name' => mb_substr($title, 0, 120)]);
    }

    private static function chunks(string $text, int $size): array
    {
        $out = [];
        while (mb_strlen($text) > $size) {
            $cut = mb_strrpos(mb_substr($text, 0, $size), "\n") ?: $size;
            $out[] = mb_substr($text, 0, $cut);
            $text = ltrim(mb_substr($text, $cut));
        }
        $out[] = $text;
        return $out;
    }
}
