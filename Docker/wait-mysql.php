<?php
// Block until the database named in config.php accepts a connection.

$config = require '/var/www/video-server/config.php';
$mysql = $config['mysql'] ?? null;
if (!is_array($mysql) || !is_string($mysql['dsn'] ?? null) || !isset($mysql['user'], $mysql['password'])) {
    fwrite(STDERR, "config.php has no mysql settings\n");
    exit(1);
}

$last = 'mysql did not answer';
for ($attempt = 1; $attempt <= 60; $attempt++) {
    try {
        new PDO((string) $mysql['dsn'], (string) $mysql['user'], (string) $mysql['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        exit(0);
    } catch (Throwable $error) {
        $last = $error->getMessage();
        fwrite(STDERR, "waiting for mysql ($attempt)\n");
        sleep(2);
    }
}

fwrite(STDERR, $last . "\n");
exit(1);
