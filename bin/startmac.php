<?php
declare(strict_types=1);

// Check the Mac, install anything missing, then make sure one tusd is listening.
// A second run does not start a second tusd.

if (PHP_OS_FAMILY !== 'Darwin') {
    fwrite(STDERR, 'bin/startmac.php is for macOS. This machine is ' . PHP_OS_FAMILY . ".\n");
    exit(1);
}

$repo = dirname(__DIR__);
$script = $repo . '/bin/macos.sh';
passthru('bash ' . escapeshellarg($script), $status);
if ($status !== 0) {
    exit($status === null ? 1 : $status);
}

require $repo . '/src/bootstrap.php';

if (!tus_enabled()) {
    fwrite(STDERR, "tusd - set tus.enabled in config.php\n");
    exit(1);
}

try {
    $listen = tus_listen();
} catch (Throwable $error) {
    fwrite(STDERR, 'tusd - ' . $error->getMessage() . "\n");
    exit(1);
}

$host = $listen['host'];
$port = (int) $listen['port'];

$open = static function (string $host, int $port) {
    $socket = @fsockopen($host, $port, $errno, $errstr, 0.3);
    if (!is_resource($socket)) {
        return false;
    }
    fclose($socket);
    return true;
};

if ($open($host, $port)) {
    echo "tusd - check\n";
    exit(0);
}

$logDir = $repo . '/var';
if (!is_dir($logDir) && !mkdir($logDir, 0770, true) && !is_dir($logDir)) {
    fwrite(STDERR, "tusd - could not create var/ for the log\n");
    exit(1);
}
$log = $logDir . '/tusd.log';
$command = 'nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/bin/tusd.php')
    . ' >> ' . escapeshellarg($log) . ' 2>&1 & echo $!';
$pid = (int) trim((string) shell_exec($command));
if ($pid < 1) {
    fwrite(STDERR, "tusd - did not start. See var/tusd.log\n");
    exit(1);
}
file_put_contents($logDir . '/tusd.pid', (string) $pid);

for ($try = 0; $try < 20; $try++) {
    usleep(250000);
    if ($open($host, $port)) {
        echo "tusd - started\n";
        exit(0);
    }
}

fwrite(STDERR, "tusd - did not open {$host}:{$port}. See var/tusd.log\n");
exit(1);
