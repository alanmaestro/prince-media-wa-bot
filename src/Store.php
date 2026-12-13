<?php
// Хранилище: чаты и сообщения в SQLite.
declare(strict_types=1);

final class Store
{
    private static ?Store $inst = null;
    public PDO $db;

    public static function get(): Store
    {
        return self::$inst ??= new Store(DATA_DIR . '/bot.sqlite');
    }

    private function __construct(string $path)
    {
        $this->db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec('PRAGMA busy_timeout=10000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS chats (
            wa_id TEXT PRIMARY KEY,
            name TEXT,
            label TEXT,
            topic_id INTEGER,
            mode TEXT NOT NULL DEFAULT "ai",      -- ai | human | off
            paused_until INTEGER NOT NULL DEFAULT 0,
            last_client_at INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            wa_id TEXT NOT NULL,
            role TEXT NOT NULL,                    -- client | ai | alan | note
            text TEXT NOT NULL,
            ext_id TEXT UNIQUE,
            created_at INTEGER NOT NULL
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS messages_wa ON messages(wa_id, id)');
    }

    public function chat(string $waId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM chats WHERE wa_id = ?');
        $st->execute([$waId]);
        return $st->fetch() ?: null;
    }

    public function chatByTopic(int $topicId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM chats WHERE topic_id = ?');
        $st->execute([$topicId]);
        return $st->fetch() ?: null;
    }

    public function ensureChat(string $waId, ?string $name): array
    {
        $chat = $this->chat($waId);
        if (!$chat) {
            $this->db->prepare('INSERT INTO chats (wa_id, name, created_at) VALUES (?, ?, ?)')
                ->execute([$waId, $name, time()]);
            $chat = $this->chat($waId);
        } elseif ($name && $name !== $chat['name']) {
            $this->update($waId, ['name' => $name]);
            $chat['name'] = $name;
        }
        return $chat;
    }

    public function update(string $waId, array $fields): void
    {
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
        $this->db->prepare("UPDATE chats SET $sets WHERE wa_id = ?")
            ->execute([...array_values($fields), $waId]);
    }

    /** Сохранить сообщение. Вернёт id или null, если такое уже было (повтор вебхука). */
    public function addMessage(string $waId, string $role, string $text, ?string $extId = null): ?int
    {
        try {
            $this->db->prepare('INSERT INTO messages (wa_id, role, text, ext_id, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$waId, $role, $text, $extId, time()]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                return null;
            }
            throw $e;
        }
        if ($role === 'client') {
            $this->update($waId, ['last_client_at' => time()]);
        }
        return (int) $this->db->lastInsertId();
    }

    public function lastClientMessageId(string $waId): int
    {
        $st = $this->db->prepare('SELECT MAX(id) FROM messages WHERE wa_id = ? AND role = "client"');
        $st->execute([$waId]);
        return (int) $st->fetchColumn();
    }

    /** Последние N сообщений по порядку. */
    public function history(string $waId, int $limit = 60): array
    {
        $st = $this->db->prepare('SELECT * FROM (SELECT * FROM messages WHERE wa_id = ? ORDER BY id DESC LIMIT ?) ORDER BY id ASC');
        $st->execute([$waId, $limit]);
        return $st->fetchAll();
    }

    public function stats(): array
    {
        $chats = (int) $this->db->query('SELECT COUNT(*) FROM chats')->fetchColumn();
        $today = (int) $this->db->query('SELECT COUNT(DISTINCT wa_id) FROM messages WHERE role = "client" AND created_at > ' . strtotime('today'))->fetchColumn();
        return ['chats' => $chats, 'today' => $today];
    }
}
