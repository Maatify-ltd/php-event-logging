<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

// Mutation testing runs several PHPUnit processes at the same time and numbers them with TEST_TOKEN. Each of them gets
// its own new database, so that neither another process nor a mutant that stopped halfway can change its result.
(static function (): void {
    $token = getenv('TEST_TOKEN');
    $dsn = getenv('EVENT_LOGGING_TEST_MYSQL_DSN');
    if (!is_string($token) || $token === '' || !is_string($dsn) || $dsn === '') {
        return;
    }
    if (!ctype_digit($token)) {
        throw new RuntimeException('TEST_TOKEN must be a number.');
    }

    $ownDsn = str_replace('dbname=event_logging_test;', "dbname=event_logging_test_{$token};", $dsn, $replaced);
    if ($replaced !== 1) {
        throw new RuntimeException('EVENT_LOGGING_TEST_MYSQL_DSN does not name the database event_logging_test.');
    }

    $pdo = new PDO($dsn, (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'));
    $pdo->exec("DROP DATABASE IF EXISTS event_logging_test_{$token}");
    $pdo->exec("CREATE DATABASE event_logging_test_{$token}");
    putenv("EVENT_LOGGING_TEST_MYSQL_DSN={$ownDsn}");
})();
