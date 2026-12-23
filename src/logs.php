<?php
declare(strict_types=1);

// Logs the app writes beside the worker lock.
// Job logs are logs/<sha256>.log. Process logs are the other *.log files
// in that directory: media scans, tusd, and the worker cron.
// The live scan is inbox-{collection}.log. A previous run is
// inbox-{collection}~YYYYMMDD-HHMMSS.log. A few of those are kept.

/**
 * @return list<array{group:string,kind:string,name:string,bytes:int,mtime:int}>
 */
function server_logs(): array
{
    return server_logs_in(server_log_dir());
}

function server_log_dir(): string
{
    $dir = dirname(pathof('lock_file'));
    if ($dir === '' || $dir === '.' || $dir === '/') {
        throw new RuntimeException('Lock file path is missing');
    }
    return $dir;
}

/**
 * @return list<array{group:string,kind:string,name:string,bytes:int,mtime:int}>
 */
function server_logs_in(string $root): array
{
    $root = rtrim($root, '/');
    if ($root === '' || !is_dir($root)) {
        return [];
    }
    $found = [];
    $jobDir = $root . '/logs';
    if (is_dir($jobDir)) {
        foreach (scandir($jobDir) ?: [] as $name) {
            if (server_log_name_ok('job', $name) !== true) {
                continue;
            }
            $stat = server_log_stat($jobDir . '/' . $name);
            if ($stat === null) {
                continue;
            }
            $found[] = [
                'group' => 'job',
                'kind' => 'job',
                'name' => $name,
                'bytes' => $stat['bytes'],
                'mtime' => $stat['mtime'],
            ];
        }
    }
    foreach (scandir($root) ?: [] as $name) {
        if (server_log_name_ok('process', $name) !== true) {
            continue;
        }
        $stat = server_log_stat($root . '/' . $name);
        if ($stat === null) {
            continue;
        }
        $found[] = [
            'group' => 'process',
            'kind' => server_log_process_kind($name),
            'name' => $name,
            'bytes' => $stat['bytes'],
            'mtime' => $stat['mtime'],
        ];
    }
    usort($found, static function (array $a, array $b): int {
        if ($a['mtime'] !== $b['mtime']) {
            return $b['mtime'] <=> $a['mtime'];
        }
        return strcmp($a['name'], $b['name']);
    });
    return $found;
}

function server_log_name_ok(string $group, string $name): bool
{
    if ($group === 'job') {
        return preg_match('/^[a-f0-9]{64}\.log$/', $name) === 1;
    }
    if ($group === 'process') {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._~-]*\.log$/', $name) === 1;
    }
    return false;
}

function server_log_process_kind(string $name): string
{
    if ($name === 'tusd.log') {
        return 'tusd';
    }
    if ($name === 'cron.log') {
        return 'cron';
    }
    if (preg_match('/^inbox-.+\.log$/', $name) === 1) {
        return 'scan';
    }
    return 'process';
}

/**
 * @return array{bytes:int,mtime:int}|null
 */
function server_log_stat(string $path): ?array
{
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $mtime = filemtime($path);
    $bytes = filesize($path);
    if ($mtime === false || $bytes === false) {
        return null;
    }
    return ['bytes' => $bytes, 'mtime' => $mtime];
}

// A log the inventory would list, and only that file. Symlinks stay out.
function server_log_path(string $group, string $name, ?string $root = null): ?string
{
    if (!server_log_name_ok($group, $name)) {
        return null;
    }
    $base = $root ?? server_log_dir();
    $rootReal = realpath($base);
    if ($rootReal === false) {
        return null;
    }
    $dir = $group === 'job' ? $rootReal . '/logs' : $rootReal;
    $path = $dir . '/' . $name;
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $real = realpath($path);
    $dirReal = realpath($dir);
    if ($real === false || $dirReal === false || dirname($real) !== $dirReal) {
        return null;
    }
    return $real;
}

/**
 * The tail when the file is larger than the preview. The cut starts on a line.
 *
 * @return array{text:string,bytes:int,truncated:bool}
 */
function server_log_excerpt(string $path, int $maxBytes = 1048576): array
{
    if ($maxBytes < 1) {
        throw new InvalidArgumentException('Log preview is empty');
    }
    $bytes = filesize($path);
    if ($bytes === false) {
        throw new RuntimeException('Could not read the log');
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Could not read the log');
    }
    try {
        $truncated = $bytes > $maxBytes;
        if ($truncated && fseek($handle, -$maxBytes, SEEK_END) !== 0) {
            throw new RuntimeException('Could not read the log');
        }
        $text = stream_get_contents($handle);
        if (!is_string($text)) {
            throw new RuntimeException('Could not read the log');
        }
        if ($truncated) {
            $cut = strpos($text, "\n");
            if ($cut !== false) {
                $text = substr($text, $cut + 1);
            }
        }
        return ['text' => $text, 'bytes' => $bytes, 'truncated' => $truncated];
    } finally {
        fclose($handle);
    }
}

/**
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 */
function server_log_job_id(array $log): ?string
{
    if ($log['group'] !== 'job') {
        return null;
    }
    $id = substr($log['name'], 0, 64);
    return is_content_id($id) ? $id : null;
}

/**
 * A job log belongs to every collection that places it or holds its file.
 * That is the same rule as the jobs tab. A media scan belongs to the
 * collection named in inbox-{collection}.log, including a kept earlier run.
 * tusd, the worker cron, and a job log with no row are not a collection's.
 *
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 * @param array{collections:list<string>}|null $job
 * @return list<string>
 */
function server_log_collections(array $log, ?array $job): array
{
    if ($log['kind'] === 'scan') {
        $slug = server_log_scan_slug($log['name']);
        return $slug !== null ? [$slug] : [];
    }
    if ($log['group'] !== 'job' || $job === null) {
        return [];
    }
    return $job['collections'];
}

/**
 * $allowed null is a superuser. A collection filter limits the list to that
 * collection. Server logs and orphan job logs are the unfiltered superuser
 * view only.
 *
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 * @param list<string> $collections
 * @param list<string>|null $allowed
 */
function server_log_readable(array $log, array $collections, ?array $allowed, string $selected): bool
{
    $serverWide = $collections === [] || ($log['group'] === 'process' && $log['kind'] !== 'scan');
    if ($serverWide) {
        return $allowed === null && $selected === '';
    }
    if ($selected !== '') {
        return server_log_slug_in($selected, $collections)
            && ($allowed === null || server_log_slug_in($selected, $allowed));
    }
    if ($allowed === null) {
        return true;
    }
    foreach ($collections as $slug) {
        if (server_log_slug_in($slug, $allowed)) {
            return true;
        }
    }
    return false;
}

/**
 * Collection names to print. A superuser sees every collection on the log.
 * Anyone else sees the ones they administer.
 *
 * @param list<string> $collections
 * @param list<string>|null $allowed
 * @return list<string>
 */
function server_log_shown_slugs(array $collections, ?array $allowed): array
{
    if ($allowed === null) {
        return $collections;
    }
    $shown = [];
    foreach ($collections as $slug) {
        if (server_log_slug_in($slug, $allowed)) {
            $shown[] = $slug;
        }
    }
    return $shown;
}

/**
 * @param list<string> $slugs
 */
function server_log_slug_in(string $slug, array $slugs): bool
{
    foreach ($slugs as $candidate) {
        if (strcasecmp($candidate, $slug) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * @param list<string> $slugs
 * @return list<string>
 */
function server_log_unique_slugs(array $slugs): array
{
    $found = [];
    $seen = [];
    foreach ($slugs as $slug) {
        if ($slug === '') {
            continue;
        }
        $key = strtolower($slug);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $found[] = $slug;
    }
    return $found;
}

/**
 * @param list<array{group:string,kind:string,name:string,bytes:int,mtime:int}> $logs
 * @return array<string, array{id:string,title:string,original_name:string,status:string,owner_collection:?string,collections:list<string>}>
 */
function server_log_jobs(array $logs): array
{
    $ids = [];
    foreach ($logs as $log) {
        $id = server_log_job_id($log);
        if ($id !== null) {
            $ids[] = $id;
        }
    }
    $jobs = [];
    $placed = [];
    $sources = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $statement = db()->prepare(
            'SELECT id, title, original_name, status, owner_collection, source_path FROM jobs WHERE id IN (' . $marks . ')'
        );
        $statement->execute($chunk);
        foreach ($statement as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                continue;
            }
            $owner = $row['owner_collection'] ?? null;
            $jobs[$row['id']] = [
                'id' => $row['id'],
                'title' => is_string($row['title'] ?? null) ? $row['title'] : '',
                'original_name' => is_string($row['original_name'] ?? null) ? $row['original_name'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : '',
                'owner_collection' => is_string($owner) ? $owner : null,
                'collections' => [],
            ];
            $sources[$row['id']] = is_string($row['source_path'] ?? null) ? $row['source_path'] : '';
        }
        $places = db()->prepare('SELECT job_id, next_job_id, collection FROM placements WHERE job_id IN (' . $marks . ') OR next_job_id IN (' . $marks . ')');
        $places->execute(array_merge($chunk, $chunk));
        foreach ($places as $row) {
            if (!is_array($row) || !is_string($row['collection'] ?? null)) {
                continue;
            }
            foreach (['job_id', 'next_job_id'] as $field) {
                if (is_string($row[$field] ?? null) && $row[$field] !== '') {
                    $placed[$row[$field]][] = $row['collection'];
                }
            }
        }
    }
    foreach ($jobs as $id => $job) {
        $slugs = $placed[$id] ?? [];
        $fromFile = collection_slug_of_stored_path($sources[$id] ?? '');
        if ($fromFile !== null) {
            $slugs[] = $fromFile;
        }
        $job['collections'] = server_log_unique_slugs($slugs);
        $jobs[$id] = $job;
    }
    return $jobs;
}

/**
 * @param list<array{group:string,kind:string,name:string,bytes:int,mtime:int}> $logs
 * @return array{group:string,kind:string,name:string,bytes:int,mtime:int}|null
 */
function server_log_pick(array $logs, string $group, string $name): ?array
{
    if ($group === '' || $name === '') {
        return null;
    }
    foreach ($logs as $log) {
        if ($log['group'] === $group && $log['name'] === $name) {
            return $log;
        }
    }
    return null;
}

/**
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 */
function server_log_kind_label(array $log): string
{
    return match ($log['kind']) {
        'job' => 'Job',
        'tusd' => 'tusd',
        'cron' => 'Worker cron',
        'scan' => 'Media scan',
        default => 'Process',
    };
}

function server_log_scan_slug(string $name): ?string
{
    if (preg_match('/^inbox-([^~]+?)(?:~\d{8}-\d{6}(?:-\d+)?)?\.log$/', $name, $matches) !== 1) {
        return null;
    }
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $matches[1]) !== 1) {
        return null;
    }
    return $matches[1];
}

// The clock time baked into a kept scan log, in UTC. The live file has none.
function server_log_scan_when(string $name): ?string
{
    if (preg_match('/^inbox-[^~]+~(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})(?:-\d+)?\.log$/', $name, $matches) !== 1) {
        return null;
    }
    return $matches[1] . '-' . $matches[2] . '-' . $matches[3] . ' ' . $matches[4] . ':' . $matches[5] . ':' . $matches[6] . ' UTC';
}

// The live inbox-{collection}.log is what Process polls. A file that already
// has a run in it is renamed aside. Empty files are not kept. $keep is how
// many earlier runs stay. The live file is not one of them.
function inbox_scan_keep_previous(string $dir, string $slug, int $keep = 5, ?string $stamp = null): void
{
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $slug) !== 1) {
        throw new InvalidArgumentException('Invalid collection');
    }
    if ($keep < 1) {
        throw new InvalidArgumentException('Keep at least one earlier scan log');
    }
    $stamp ??= gmdate('Ymd-His');
    if (preg_match('/^\d{8}-\d{6}$/', $stamp) !== 1) {
        throw new InvalidArgumentException('Invalid scan log time');
    }
    $dir = rtrim($dir, '/');
    if ($dir === '' || !is_dir($dir)) {
        throw new RuntimeException('Could not keep the previous media scan log');
    }
    $live = $dir . '/inbox-' . $slug . '.log';
    if (!is_link($live) && is_file($live)) {
        $bytes = filesize($live);
        if ($bytes === false) {
            throw new RuntimeException('Could not read the previous media scan log');
        }
        if ($bytes > 0) {
            $archive = $dir . '/inbox-' . $slug . '~' . $stamp . '.log';
            $extra = 2;
            while (is_file($archive) || is_link($archive)) {
                $archive = $dir . '/inbox-' . $slug . '~' . $stamp . '-' . $extra . '.log';
                $extra++;
                if ($extra > 50) {
                    throw new RuntimeException('Could not keep the previous media scan log');
                }
            }
            if (!rename($live, $archive)) {
                throw new RuntimeException('Could not keep the previous media scan log');
            }
        }
    }
    inbox_scan_trim_archives($dir, $slug, $keep);
}

function inbox_scan_trim_archives(string $dir, string $slug, int $keep): void
{
    $pattern = '/^inbox-' . preg_quote($slug, '/') . '~\d{8}-\d{6}(?:-\d+)?\.log$/';
    $found = [];
    foreach (scandir($dir) ?: [] as $name) {
        if (preg_match($pattern, $name) !== 1) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $mtime = filemtime($path);
        $found[] = ['name' => $name, 'mtime' => $mtime === false ? 0 : $mtime];
    }
    usort($found, static function (array $a, array $b): int {
        if ($a['mtime'] !== $b['mtime']) {
            return $b['mtime'] <=> $a['mtime'];
        }
        return strcmp($b['name'], $a['name']);
    });
    foreach (array_slice($found, $keep) as $old) {
        $path = $dir . '/' . $old['name'];
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        if (!unlink($path)) {
            throw new RuntimeException('Could not remove an old media scan log');
        }
    }
}

/**
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 * @param array{id:string,title:string,original_name:string,status:string,owner_collection:?string,collections?:list<string>}|null $job
 */
function server_log_heading(array $log, ?array $job): string
{
    if ($log['group'] === 'job') {
        return $job !== null ? display_title($job) : 'Job log';
    }
    if ($log['kind'] === 'scan') {
        $slug = server_log_scan_slug($log['name']);
        if ($slug === null) {
            return $log['name'];
        }
        $when = server_log_scan_when($log['name']);
        return $when === null ? $slug : $slug . ' ' . $when;
    }
    if ($log['kind'] === 'tusd') {
        return 'tusd';
    }
    if ($log['kind'] === 'cron') {
        return 'Worker cron';
    }
    return $log['name'];
}

/**
 * @param array{group:string,kind:string,name:string,bytes:int,mtime:int} $log
 */
function server_log_relative(array $log): string
{
    return $log['group'] === 'job' ? 'logs/' . $log['name'] : $log['name'];
}

/**
 * @param array<string, string> $extra
 */
function server_log_href(string $collection, string $kind, array $extra = []): string
{
    $query = [];
    if ($collection !== '') {
        $query['collection'] = $collection;
    }
    if ($kind !== '' && $kind !== 'all') {
        $query['kind'] = $kind;
    }
    foreach ($extra as $key => $value) {
        if ($value !== '') {
            $query[$key] = $value;
        }
    }
    $path = '/logs.php';
    if ($query !== []) {
        $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    return url_path($path);
}
