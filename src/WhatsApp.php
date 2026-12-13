<?php
// WhatsApp Cloud API (Meta напрямую).
declare(strict_types=1);

final class WhatsApp
{
    private static function base(): string
    {
        return rtrim((string) cfg('graph_base', 'https://graph.facebook.com'), '/') . '/' . cfg('graph_version', 'v23.0');
    }

    private static function auth(): array
    {
        return ['Authorization: Bearer ' . cfg('wa_token')];
    }

    /** Проверка подписи вебхука (X-Hub-Signature-256). */
    public static function signatureOk(string $raw, ?string $header): bool
    {
        $secret = (string) cfg('wa_app_secret');
        if ($secret === '' || !$header) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $raw, $secret);
        return hash_equals($expected, $header);
    }

    /** Отправить текст. Возвращает [ok, текст ошибки или id сообщения]. */
    public static function sendText(string $to, string $text): array
    {
        [$code, $data, $raw] = http_req('POST', self::base() . '/' . cfg('wa_phone_id') . '/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => mb_substr($text, 0, 4000)],
        ], self::auth());
        if ($code >= 200 && $code < 300 && isset($data['messages'][0]['id'])) {
            return [true, $data['messages'][0]['id']];
        }
        $err = $data['error'] ?? null;
        $msg = $err ? (($err['code'] ?? '') . ' ' . ($err['message'] ?? '') . ' ' . ($err['error_data']['details'] ?? '')) : "HTTP $code $raw";
        logline("WA send to $to failed: $msg");
        return [false, self::humanError($err, $msg)];
    }

    /** Отметить прочитанным и показать «печатает…» (до 25 сек или до ответа). */
    public static function readAndTyping(string $messageId): void
    {
        http_req('POST', self::base() . '/' . cfg('wa_phone_id') . '/messages', [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
            'typing_indicator' => ['type' => 'text'],
        ], self::auth(), 10);
    }

    /** Скачать медиа по id. Возвращает [байты, mime] или null. */
    public static function downloadMedia(string $mediaId): ?array
    {
        [$code, $data] = http_req('GET', self::base() . '/' . $mediaId, null, self::auth(), 20);
        if ($code !== 200 || empty($data['url'])) {
            return null;
        }
        $ch = curl_init($data['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => self::auth(),
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $bytes = curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        return ($ok && is_string($bytes)) ? [$bytes, (string) ($data['mime_type'] ?? 'application/octet-stream')] : null;
    }

    /** Проверка доступа: номер и название. */
    public static function phoneInfo(): array
    {
        return http_req('GET', self::base() . '/' . cfg('wa_phone_id') . '?fields=display_phone_number,verified_name,quality_rating,name_status', null, self::auth(), 15);
    }

    private static function humanError(?array $err, string $fallback): string
    {
        $code = (int) ($err['code'] ?? 0);
        return match ($code) {
            131047 => 'прошло больше 24 часов с последнего сообщения клиента, обычным текстом писать уже нельзя (только шаблоном)',
            131026 => 'сообщение не доставлено: у клиента нет WhatsApp или старая версия',
            190 => 'токен WhatsApp недействителен, нужно обновить его в настройках бота',
            131056 => 'слишком много сообщений этому клиенту подряд, подожди минуту',
            default => trim($fallback),
        };
    }
}
