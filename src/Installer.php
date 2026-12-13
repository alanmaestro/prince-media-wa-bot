<?php
// Установка библиотек (Composer) прямо из веба: на хостинге нет доступа к командной строке.
declare(strict_types=1);

final class Installer
{
    public static function composerInstall(): string
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(600);
        $log = 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";

        $phar = DATA_DIR . '/composer.phar';
        if (!is_file($phar) || filesize($phar) < 1_000_000) {
            $ch = curl_init('https://getcomposer.org/download/latest-stable/composer.phar');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120]);
            $bytes = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code !== 200 || !is_string($bytes) || strlen($bytes) < 1_000_000) {
                return $log . "Не удалось скачать Composer (HTTP $code)\n";
            }
            file_put_contents($phar, $bytes);
            $log .= 'Composer скачан (' . round(strlen($bytes) / 1e6, 1) . " МБ)\n";
        }

        putenv('COMPOSER_HOME=' . DATA_DIR . '/.composer');
        putenv('HOME=' . DATA_DIR);
        putenv('COMPOSER_ALLOW_SUPERUSER=1');
        chdir(BOT_ROOT);

        try {
            require_once 'phar://' . $phar . '/src/bootstrap.php';
            $app = new \Composer\Console\Application();
            $app->setAutoExit(false);
            $input = new \Symfony\Component\Console\Input\ArrayInput([
                'command' => 'install',
                '--working-dir' => BOT_ROOT,
                '--no-dev' => true,
                '--no-interaction' => true,
                '--no-progress' => true,
                '--optimize-autoloader' => true,
            ]);
            $output = new \Symfony\Component\Console\Output\BufferedOutput();
            $exit = $app->run($input, $output);
            $log .= $output->fetch() . "\nКод выхода: $exit\n";
        } catch (\Throwable $e) {
            $log .= 'Ошибка: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
        $log .= is_file(BOT_ROOT . '/vendor/autoload.php') ? "Библиотеки установлены.\n" : "Библиотеки НЕ установлены.\n";
        return $log;
    }
}
