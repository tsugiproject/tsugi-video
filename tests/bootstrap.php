<?php

/**
 * Load Composer, then the application, before any test.
 * The database connection waits until a test points it at tsugi_video_test.
 */
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run composer install from the repository root.\n");
    exit(1);
}
require_once $autoload;
require_once dirname(__DIR__) . '/src/bootstrap.php';
