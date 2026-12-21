<?php
// Create storage directories and the MySQL tables. Run this once per machine.
// Create the database itself before this. The tables live in mysql.dsn.

require dirname(__DIR__) . '/src/bootstrap.php';

foreach (['storage', 'lock_file'] as $key) {
    if (pathof($key) === '') {
        throw new RuntimeException('Missing path ' . $key);
    }
}
mysql_config();

// The mount has to be real before mkdir, or a missing USB disk becomes a
// folder on the boot disk. The storage tree itself may still be missing.
require_required_mount();

$paths = [
    pathof('storage'),
    collections_root(),
    rtrim(pathof('storage'), '/') . '/work',
    rtrim(pathof('storage'), '/') . '/media',
];
$staging = tus_settings()['staging'];
if ($staging !== '') {
    $paths[] = $staging;
}
foreach ($paths as $path) {
    if (!is_dir($path) && !mkdir($path, 0770, true)) {
        throw new RuntimeException('Cannot create ' . $path);
    }
}

// var/ lives next to the app so the worker lock stays on local disk.
$dir = dirname(pathof('lock_file'));
if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
    throw new RuntimeException('Cannot create ' . $dir);
}

require_media_mount();

init_db();
echo "Database and directories initialized.\n";
