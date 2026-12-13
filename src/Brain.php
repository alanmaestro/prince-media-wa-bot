<?php
// Мозг: Claude пишет ответ клиенту по инструкции из prompt/system.md.
declare(strict_types=1);

use Anthropic\Lib\Attributes\Constrained;
use Anthropic\Lib\Concerns\StructuredOutputModelTrait;
use Anthropic\Lib\Contracts\StructuredOutputModel;

final class BotReply implements StructuredOutputModel
{
    use StructuredOutputModelTrait;

    #[Constrained(description: 'Текст ответа клиенту в WhatsApp. Можно разбить на 1-3 коротких сообщения пустой строкой между ними. Пустая строка, если отвечать не нужно.')]
    public string $reply;

    #[Constrained(description: 'true, если нужно позвать Алана: клиент готов к созвону и назвал удобное время, просит человека, спорная ситуация или вопрос, на который нет ответа в инструкции.')]
    public bool $handoff;

    #[Constrained(description: 'Короткая записка Алану: кто клиент, ниша, бюджет, что хочет, почему зовём. Пусто, если handoff = false и нечего добавить.')]
    public ?string $note_for_alan = null;

    #[Constrained(description: 'Ярлык клиента для названия темы в Telegram, 2-5 слов: имя и ниша, например «Айгерим, онлайн-школа». Пусто, если ниша ещё не известна.')]
    public ?string $label = null;
}

final class Brain
{
    /** @return array{reply:string, handoff:bool, note:?string, label:?string} */
    public static function answer(array $history, array $chat): array
    {
        $messages = self::toMessages($history, $chat);
        if (!$messages) {
            return ['reply' => '', 'handoff' => false, 'note' => null, 'label' => null];
        }

        if (cfg('brain_mock')) {
            $last = end($messages)['content'];
            $lastText = is_array($last) ? $last[0]['text'] : $last;
            return ['reply' => 'Тестовый ответ на: ' . mb_substr($lastText, 0, 60), 'handoff' => str_contains($lastText, 'созвон'), 'note' => 'тест', 'label' => 'Тест, ниша'];
        }

        $system = (string) file_get_contents(BOT_ROOT . '/prompt/system.md');
        $client = self::client();

        try {
            $msg = $client->messages->create(
                model: (string) cfg('model', 'claude-opus-5-5'),
                maxTokens: 8000,
                system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                messages: $messages,
                cacheControl: ['type' => 'ephemeral'],
                outputConfig: ['format' => BotReply::class, 'effort' => (string) cfg('effort', 'medium')],
            );
        } catch (\Throwable $e) {
            logline('Claude error: ' . get_class($e) . ' ' . $e->getMessage());
            return ['reply' => '', 'handoff' => true, 'note' => 'ИИ не смог ответить (ошибка Claude: ' . mb_substr($e->getMessage(), 0, 200) . '). Ответь клиенту сам.', 'label' => null];
        }

        $u = $msg->usage;
        logline(sprintf('Claude ok: in=%d cache_read=%d cache_write=%d out=%d stop=%s',
            $u->inputTokens ?? 0, $u->cacheReadInputTokens ?? 0, $u->cacheCreationInputTokens ?? 0, $u->outputTokens ?? 0, $msg->stopReason ?? '?'));

        if ($msg->stopReason === 'refusal') {
            return ['reply' => '', 'handoff' => true, 'note' => 'ИИ отказался отвечать на это сообщение. Посмотри и ответь сам.', 'label' => null];
        }

        try {
            /** @var BotReply $r */
            $r = $msg->parsedOutput();
        } catch (\Throwable $e) {
            logline('Claude parse error: ' . $e->getMessage());
            return ['reply' => '', 'handoff' => true, 'note' => 'ИИ вернул непонятный ответ. Ответь клиенту сам.', 'label' => null];
        }

        return [
            'reply' => trim($r->reply),
            'handoff' => $r->handoff,
            'note' => $r->note_for_alan ? trim($r->note_for_alan) : null,
            'label' => $r->label ? trim($r->label) : null,
        ];
    }

    public static function client(): \Anthropic\Client
    {
        $opts = ['apiKey' => (string) cfg('anthropic_key')];
        if (cfg('anthropic_base')) {
            $opts['baseUrl'] = (string) cfg('anthropic_base');
        }
        return new \Anthropic\Client(...$opts);
    }

    /** Переписка → сообщения для Claude: клиент = user, ИИ и Алан = assistant. */
    private static function toMessages(array $history, array $chat): array
    {
        $out = [];
        foreach ($history as $m) {
            $role = $m['role'] === 'client' ? 'user' : ($m['role'] === 'note' ? null : 'assistant');
            if ($role === null) {
                continue;
            }
            $text = $m['role'] === 'alan' ? '[написал Алан лично] ' . $m['text'] : $m['text'];
            if ($out && end($out)['role'] === $role) {
                $out[count($out) - 1]['content'] .= "\n" . $text;
            } else {
                $out[] = ['role' => $role, 'content' => $text];
            }
        }
        if (!$out || end($out)['role'] !== 'user') {
            return []; // последнее слово уже за нами, отвечать нечего
        }
        if ($out[0]['role'] !== 'user') {
            array_unshift($out, ['role' => 'user', 'content' => '(начало переписки не сохранилось)']);
        }
        // Служебная пометка в конце: время и данные клиента. В конце, чтобы не ломать кэш.
        $last = array_pop($out);
        $note = sprintf('[служебно, клиент этого не видит: сейчас %s по Астане, %s; имя в профиле WhatsApp: %s; номер: +%s]',
            date('d.m.Y H:i'), self::weekday(), $chat['name'] ?: 'не указано', $chat['wa_id']);
        $last['content'] = [
            ['type' => 'text', 'text' => $last['content']],
            ['type' => 'text', 'text' => $note],
        ];
        $out[] = $last;
        return $out;
    }

    private static function weekday(): string
    {
        return ['воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'][(int) date('w')];
    }
}
