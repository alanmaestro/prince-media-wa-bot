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
        return http_req('GET', self::base() . '/' . cfg('wa_phone_id') . '?fields=display_phone_number,verified_name,quality_rating,name_status,status,platform_type', null, self::auth(), 15);
    }

    /** Сведения о токене: приложение и доступные объекты. */
    private static function tokenInfo(): array
    {
        static $info = null;
        if ($info === null) {
            $t = (string) cfg('wa_token');
            [, $data] = http_req('GET', self::base() . '/debug_token?input_token=' . urlencode($t), null, self::auth(), 15);
            $info = $data['data'] ?? [];
        }
        return $info;
    }

    /** Подписать приложение на вебхук WhatsApp (адрес бота, маркер, поле messages). */
    public static function subscribeAppWebhook(): array
    {
        $appId = (string) (self::tokenInfo()['app_id'] ?? '');
        $secret = (string) cfg('wa_app_secret');
        if ($appId === '' || $secret === '' || !cfg('wa_verify_token')) {
            return [false, 'нет ID приложения, секрета или маркера'];
        }
        [$code, $data] = http_req('POST', self::base() . '/' . $appId . '/subscriptions?access_token=' . urlencode($appId . '|' . $secret), [
            'object' => 'whatsapp_business_account',
            'callback_url' => base_url() . '/wa.php',
            'verify_token' => (string) cfg('wa_verify_token'),
            'fields' => 'messages',
            'include_values' => true,
        ], [], 40);
        $ok = $code === 200 && ($data['success'] ?? false);
        logline("WA app webhook $appId: " . ($ok ? 'ok' : "HTTP $code " . json_encode($data['error'] ?? null, JSON_UNESCAPED_UNICODE)));
        return [$ok, $ok ? '' : ($data['error']['message'] ?? "HTTP $code")];
    }

    /** ID WhatsApp-аккаунтов (WABA), к которым у токена есть доступ. */
    public static function wabaIds(): array
    {
        $data = ['data' => self::tokenInfo()];
        $ids = [];
        foreach (($data['data']['granular_scopes'] ?? []) as $s) {
            if (in_array($s['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
                foreach (($s['target_ids'] ?? []) as $id) {
                    $ids[(string) $id] = true;
                }
            }
        }
        $manual = trim((string) cfg('wa_waba_id', ''));
        if ($manual !== '') {
            $ids[$manual] = true;
        }
        return array_keys($ids);
    }

    /**
     * Включить номер в Cloud API и подписать приложение на сообщения WABA.
     * Возвращает список строк для страницы настройки.
     */
    public static function connect(): array
    {
        $notes = [];
        $pin = (string) cfg('wa_pin');
        if ($pin === '') {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            save_cfg(['wa_pin' => $pin]);
        }
        [$code, $data] = http_req('POST', self::base() . '/' . cfg('wa_phone_id') . '/register', [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ], self::auth(), 30);
        $regOk = $code === 200 && ($data['success'] ?? false);
        $notes[] = $regOk ? 'WhatsApp: номер включён для бота.'
            : 'WhatsApp: номер включить не удалось (' . trim(($data['error']['code'] ?? '') . ' ' . ($data['error']['message'] ?? "HTTP $code") . ' ' . ($data['error']['error_data']['details'] ?? '')) . ').';
        logline('WA register: ' . ($regOk ? 'ok' : "HTTP $code " . json_encode($data['error'] ?? null, JSON_UNESCAPED_UNICODE)));

        [$hookOk, $hookErr] = self::subscribeAppWebhook();
        $notes[] = $hookOk ? 'WhatsApp: адрес бота передан в Meta.' : "WhatsApp: адрес бота в Meta не передан ($hookErr).";

        $wabas = self::wabaIds();
        if (!$wabas) {
            $notes[] = 'WhatsApp: не нашёл аккаунт WhatsApp у токена. Проверь, что системному пользователю выдан доступ к аккаунту WhatsApp.';
            return $notes;
        }
        $subOk = true;
        foreach ($wabas as $waba) {
            [$c, $d] = http_req('POST', self::base() . '/' . $waba . '/subscribed_apps', null, self::auth(), 20);
            $ok = $c === 200 && ($d['success'] ?? false);
            $subOk = $subOk && $ok;
            logline("WA subscribe $waba: " . ($ok ? 'ok' : "HTTP $c " . json_encode($d['error'] ?? null, JSON_UNESCAPED_UNICODE)));
            if (!$ok) {
                $notes[] = "WhatsApp: не удалось подписаться на сообщения аккаунта $waba (" . ($d['error']['message'] ?? "HTTP $c") . ').';
            }
        }
        if ($subOk) {
            $notes[] = 'WhatsApp: сообщения клиентов будут приходить боту.';
        }
        if ($regOk && $subOk && $hookOk) {
            save_cfg(['wa_connected_phone' => (string) cfg('wa_phone_id')]);
        }
        return $notes;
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
