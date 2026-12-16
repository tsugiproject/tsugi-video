<?php
declare(strict_types=1);

// On-demand read of the Apache access log. 404 and 500-and-up only.
// One pass over the current files. A cron can replace this later.

/**
 * @return list<string>
 */
function apache_access_log_directories(): array
{
    return [
        '/var/log/apache2',
        '/var/logs/apache2',
        '/Applications/MAMP/logs',
    ];
}

/**
 * The access logs to read. A configured file or directory wins. Otherwise
 * the first standard directory that actually holds an access log.
 *
 * @return list<string>
 */
function apache_access_log_files(): array
{
    $configured = trim(pathof('apache_access_log'));
    if ($configured !== '') {
        return apache_access_log_resolve($configured);
    }
    foreach (apache_access_log_directories() as $dir) {
        $files = apache_access_logs_in($dir);
        if ($files !== []) {
            return $files;
        }
    }
    return [];
}

/**
 * @return list<string>
 */
function apache_access_log_resolve(string $path): array
{
    if (is_dir($path)) {
        return apache_access_logs_in($path);
    }
    if (is_file($path) && is_readable($path)) {
        return [$path];
    }
    return [];
}

/**
 * Current access logs in one directory. Rotated copies and error logs stay out.
 *
 * @return list<string>
 */
function apache_access_logs_in(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $found = [];
    foreach (scandir($dir) ?: [] as $name) {
        if (!apache_access_log_name($name)) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $found[] = $path;
    }
    sort($found);
    return $found;
}

function apache_access_log_name(string $name): bool
{
    if (preg_match('/\.(?:\d+|gz|bz2|xz|zip)$/i', $name) === 1) {
        return false;
    }
    return preg_match('/access.*\.log$/i', $name) === 1 || strcasecmp($name, 'access_log') === 0;
}

/**
 * @param list<string> $files
 * @return array{
 *   files:list<string>,
 *   bytes:int,
 *   lines:int,
 *   unparsed:int,
 *   by_status:array<int,int>,
 *   groups:list<array{status:int,method:string,path:string,count:int,last:string}>,
 *   omitted:int,
 *   seconds:float
 * }
 */
function apache_scan_files(array $files): array
{
    set_time_limit(120);
    $started = microtime(true);
    $lines = 0;
    $unparsed = 0;
    $bytes = 0;
    $omitted = 0;
    $byStatus = [];
    $groups = [];
    foreach ($files as $file) {
        $size = filesize($file);
        if ($size !== false) {
            $bytes += $size;
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not read the Apache access log');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                $lines++;
                $hit = apache_parse_access_line($line);
                if ($hit === null) {
                    if (trim($line) !== '') {
                        $unparsed++;
                    }
                    continue;
                }
                if (!apache_anomaly_status($hit['status'])) {
                    continue;
                }
                $byStatus[$hit['status']] = ($byStatus[$hit['status']] ?? 0) + 1;
                $key = $hit['status'] . "\n" . $hit['method'] . "\n" . $hit['path'];
                if (isset($groups[$key])) {
                    $groups[$key]['count']++;
                    $groups[$key]['last'] = $hit['time'];
                    continue;
                }
                if (count($groups) >= 4000) {
                    $omitted++;
                    continue;
                }
                $groups[$key] = [
                    'status' => $hit['status'],
                    'method' => $hit['method'],
                    'path' => $hit['path'],
                    'count' => 1,
                    'last' => $hit['time'],
                ];
            }
        } finally {
            fclose($handle);
        }
    }
    $listed = array_values($groups);
    usort($listed, static function (array $a, array $b): int {
        $aRank = $a['status'] >= 500 ? 0 : 1;
        $bRank = $b['status'] >= 500 ? 0 : 1;
        if ($aRank !== $bRank) {
            return $aRank <=> $bRank;
        }
        if ($a['count'] !== $b['count']) {
            return $b['count'] <=> $a['count'];
        }
        return strcmp($b['last'], $a['last']);
    });
    ksort($byStatus);
    return [
        'files' => $files,
        'bytes' => $bytes,
        'lines' => $lines,
        'unparsed' => $unparsed,
        'by_status' => $byStatus,
        'groups' => $listed,
        'omitted' => $omitted,
        'seconds' => microtime(true) - $started,
    ];
}

function apache_anomaly_status(int $status): bool
{
    return $status === 404 || $status >= 500;
}

/**
 * Combined or common access-log line. The query string is not part of the path.
 *
 * @return array{time:string,method:string,path:string,status:int}|null
 */
function apache_parse_access_line(string $line): ?array
{
    if (preg_match('/^\S+ \S+ \S+ \[([^\]]+)\] "([^"]*)" (\d{3})\b/', $line, $matches) !== 1) {
        return null;
    }
    [$method, $path] = apache_request_path($matches[2]);
    return [
        'time' => $matches[1],
        'method' => $method,
        'path' => $path,
        'status' => (int) $matches[3],
    ];
}

/**
 * @return array{0:string,1:string}
 */
function apache_request_path(string $request): array
{
    if ($request === '' || $request === '-') {
        return ['', '/'];
    }
    if (preg_match('/^([A-Z]+)\s+(\S+)/', $request, $matches) !== 1) {
        return ['', $request];
    }
    $target = $matches[2];
    $query = strpos($target, '?');
    $path = $query === false ? $target : substr($target, 0, $query);
    if ($path === '') {
        $path = '/';
    }
    if (strlen($path) > 180) {
        $path = substr($path, 0, 179) . '…';
    }
    return [$matches[1], $path];
}
