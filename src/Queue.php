<?php
// Очередь входящих. Хостинг (PHP через FastCGI) не умеет ответить Meta/Telegram сразу и продолжить работу,
// поэтому вебхук кладёт событие в файл, пинает worker.php отдельным запросом и сразу отвечает «OK».
// worker.php работает в фоне. Если пинок потерялся, событие подберёт sweep (каждую минуту по расписанию).
declare(strict_types=1);

final class Queue
{
    private const NAME = '/^\d{14}-[0-9a-f]{12}\.(wa|tg)$/';

    private static function dir(): string
    {
        $d = DATA_DIR . '/queue';
        if (!is_dir($d)) {
            mkdir($d, 0700, true);
        }
        return $d;
    }

    /** Положить событие в очередь. Возвращает имя задания. */
    public static function push(string $kind, string $raw): string
    {
        $job = date('YmdHis') . '-' . bin2hex(random_bytes(6)) . '.' . $kind;
        file_put_contents(self::dir() . "/$job.json", $raw, LOCK_EX);
        return $job;
    }

    public static function token(string $job): string
    {
        static $secret = null;
        if ($secret === null) {
            $f = DATA_DIR . '/worker.key';
            $h = fopen($f, 'c+');
            flock($h, LOCK_EX);
            $secret = trim((string) stream_get_contents($h));
            if ($secret === '') {
                $secret = random_token();
                fwrite($h, $secret);
                fflush($h);
                @chmod($f, 0600);
            }
            flock($h, LOCK_UN);
            fclose($h);
        }
        return hash_hmac('sha256', $job, $secret);
    }

    public static function validName(string $job): bool
    {
        return (bool) preg_match(self::NAME, $job);
    }

    /**
     * Запустить обработку задания отдельным запросом и не ждать её конца.
     * Проверяет, что обработчик взял задание; если нет (хостинг занят), пинает ещё раз.
     */
    public static function kick(string $job): void
    {
        $src = self::dir() . "/$job.json";
        for ($try = 1; $try <= 3; $try++) {
            self::kickOnce($job);
            for ($i = 0; $i < 5; $i++) {
                clearstatcache(true, $src);
                if (!is_file($src)) {
                    if ($try > 1) {
                        logline("Queue: $job взят с попытки $try");
                    }
                    return; // взял
                }
                usleep(200_000);
            }
        }
        logline("Queue: обработчик для $job не стартовал, задание подберёт расписание");
    }

    private static function kickOnce(string $job): void
    {
        $ch = curl_init(base_url() . '/worker.php');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['job' => $job, 'token' => self::token($job)]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => 1500,
            CURLOPT_NOSIGNAL => true,
        ]);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($errno !== 0 && $errno !== CURLE_OPERATION_TIMEDOUT) {
            logline("Queue kick $job: curl error $errno");
        } elseif ($errno === 0 && $code !== 200) {
            logline("Queue kick $job: HTTP $code");
        }
    }

    /** Обработать задание. Берёт его атомарно, поэтому двойной запуск не страшен. */
    public static function run(string $job): bool
    {
        if (!self::validName($job)) {
            return false;
        }
        $src = self::dir() . "/$job.json";
        $taken = self::dir() . "/$job.taken";
        if (!@rename($src, $taken)) {
            return false; // уже взял другой обработчик
        }
        try {
            $data = json_decode((string) file_get_contents($taken), true) ?: [];
            str_ends_with($job, '.wa') ? Bot::onWhatsApp($data) : Bot::onTelegram($data);
        } catch (\Throwable $e) {
            logline("Queue $job error: " . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        } finally {
            @unlink($taken);
        }
        return true;
    }

    /** Подобрать застрявшие задания: пнуть каждое заново. Возвращает, сколько пнули. */
    public static function sweep(int $olderThanSec = 20): int
    {
        $n = 0;
        foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
            if (filemtime($f) < time() - $olderThanSec) {
                $job = basename($f, '.json');
                logline("Queue: задание $job застряло, запускаю заново");
                self::kick($job);
                $n++;
            }
        }
        foreach (glob(self::dir() . '/*.taken') ?: [] as $f) {
            if (filemtime($f) < time() - 3600) {
                logline('Queue: брошенное задание ' . basename($f) . ' удалено');
                @unlink($f);
            }
        }
        return $n;
    }

    public static function pending(): int
    {
        return count(glob(self::dir() . '/*.json') ?: []);
    }
}
