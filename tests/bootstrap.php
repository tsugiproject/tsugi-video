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

// Tests write published media and placement captions. Keep those files off the
// application storage named in config.php.
$testStorage = sys_get_temp_dir() . '/tsugi-video-phpunit';
if (!is_dir($testStorage) && !mkdir($testStorage, 0770, true) && !is_dir($testStorage)) {
    fwrite(STDERR, "Could not create temporary test storage.\n");
    exit(1);
}
$GLOBALS['video_test_paths'] = [
    'storage' => $testStorage,
    'collections' => '',
    'required_mount' => null,
    'lock_file' => $testStorage . '/worker.lock',
];

// CI has no config.php. Playlist helpers read base_url from it, so the suite
// installs a disposable file and removes it when the process ends.
$config = dirname(__DIR__) . '/config.php';
if (!is_file($config)) {
    if (!copy(__DIR__ . '/config.php', $config)) {
        fwrite(STDERR, "Could not write a disposable config.php for tests.\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($config): void {
        if (is_file($config)) {
            unlink($config);
        }
    });
}

require_once dirname(__DIR__) . '/src/bootstrap.php';
