<?php
// Фоновая обработка входящих (см. src/Queue.php). Вызывается самим ботом, снаружи не нужен.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

ignore_user_abort(true);
set_time_limit(300);

if (isset($_GET['sweep'])) {
    // Запуск по расписанию раз в минуту: подбирает задания, которые не стартовали.
    echo 'kicked ' . Queue::sweep();
    exit;
}

$job = (string) ($_POST['job'] ?? '');
if (!Queue::validName($job) || !hash_equals(Queue::token($job), (string) ($_POST['token'] ?? ''))) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}
Queue::run($job);
echo 'done';
