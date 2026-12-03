<?php
declare(strict_types=1);

// Run tusd in the foreground. Apache proxies the public /tus/ path to it.
// Leave this process running while trying an upload.

require dirname(__DIR__) . '/src/bootstrap.php';

if (!tus_enabled()) {
    fwrite(STDERR, "Set tus.enabled in config.php\n");
    exit(1);
}

try {
    $command = tus_command();
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

$binary = $command[0];
if (!tus_binary_ready($binary)) {
    fwrite(STDERR, "tusd binary is missing: $binary\nInstall it with bash bin/install-tusd.sh\n");
    exit(1);
}

fwrite(STDERR, 'Browser uploads: ' . tus_endpoint() . "\n");
fwrite(STDERR, 'Staging: ' . tus_staging_dir() . "\n");
fwrite(STDERR, "Apache must proxy that path to 127.0.0.1. The browser does not open this port.\n");
passthru(implode(' ', array_map('escapeshellarg', $command)), $exitCode);
exit($exitCode);
