<?php
declare(strict_types=1);

// Move finished staging files that the hook did not finish moving, and delete
// abandoned partial uploads. Safe to run from cron. Does not encode anything.

require dirname(__DIR__) . '/src/bootstrap.php';

if (!tus_enabled()) {
    fwrite(STDERR, "Browser upload is disabled.\n");
    exit(0);
}

try {
    $result = tus_recover();
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

echo 'Published: ' . $result['published'] . "\n";
echo 'Removed: ' . $result['removed'] . "\n";
