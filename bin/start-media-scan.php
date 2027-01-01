<?php
declare(strict_types=1);

// Hash the videos named by a folder's media.yaml and queue any SHA-256 this
// server has not already queued or finished. A changed captions file is copied
// onto a finished video and that video is not encoded again. Pass the folder.
// There is no default.

require dirname(__DIR__) . '/src/bootstrap.php';

set_time_limit(0);

const INBOX_VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mpg', 'mpeg'];

function out(string $line): void
{
    echo $line, "\n";
    flush();
}

// A second collection's key is the line that matters. The owner already knows
// its own key, so an unchanged key on the owning collection stays quiet.
function key_owner_suffix(?string $owner, bool $mayUpdate): string
{
    if ($mayUpdate) {
        return '';
    }
    if ($owner === null || $owner === '') {
        return '  no owner';
    }
    return '  owned by ' . $owner;
}

/**
 * @param array{collection:string,logical_key:string,created?:bool,replaced:bool,pending?:bool} $moved
 */
function out_key_result(array $moved, ?string $owner, bool $mayUpdate): bool
{
    $label = $moved['collection'] . '/' . $moved['logical_key'];
    $suffix = key_owner_suffix($owner, $mayUpdate);
    if (!empty($moved['created'])) {
        out('key  added ' . $label . '  points at this video' . $suffix);
        return true;
    }
    if (!empty($moved['pending'])) {
        out('key  ' . $label . '  stays on the current video until this one finishes' . $suffix);
        return true;
    }
    if ($moved['replaced']) {
        out('key  ' . $label . '  now points at this video' . $suffix);
        return true;
    }
    if (!$mayUpdate) {
        out('key  ' . $label . '  already points at this video' . $suffix);
        return true;
    }
    return false;
}

function out_existing_key(bool $dry, bool $assign, string $collection, string $key, string $hash, ?string $owner, bool $mayUpdate): bool
{
    if (!$assign || $collection === '' || $key === '') {
        return false;
    }
    if (!$dry) {
        return out_key_result(assign_placement($hash, $collection, $key), $owner, $mayUpdate);
    }
    $slot = placement_slot($collection, $key);
    $placedId = is_array($slot) ? $slot['job_id'] : '';
    $nextId = is_array($slot) ? (string) ($slot['next_job_id'] ?? '') : '';
    $label = $collection . '/' . $key;
    $suffix = key_owner_suffix($owner, $mayUpdate);
    if ($placedId === '') {
        out('key  would add ' . $label . '  points at this video' . $suffix);
        return true;
    }
    if ($nextId === $hash) {
        out('key  ' . $label . '  stays on the current video until this one finishes' . $suffix);
        return true;
    }
    if ($placedId !== $hash) {
        $current = job_by_id($placedId);
        $incoming = job_by_id($hash);
        if (job_is_completed($current) && !job_is_completed($incoming)) {
            out('key  would keep ' . $label . '  on the current video until this one finishes' . $suffix);
            return true;
        }
        out('key  would move ' . $label . '  to this video' . $suffix);
        return true;
    }
    if (!$mayUpdate) {
        out('key  ' . $label . '  already points at this video' . $suffix);
        return true;
    }
    return false;
}

function usage(): void
{
    echo <<<TXT
Usage: php bin/start-media-scan.php PATH [--enqueue] [--limit N]

Hash the videos named by each media.yaml in PATH and queue any SHA-256
that is not already queued, processing, or completed.

PATH holds media.yaml, the videos that file names (paths are relative to the
media.yaml folder, including subfolders), a whisper vocabulary file, and a
whisper replacements file. A media.yaml one folder down is a separate course.
A matching WebVTT at captions/{same folders}/{same name}.vtt is the captions
for that video. whisper/vtt is also read. Whisper is not run for it. The
dashboard passes the selected collection folder.

A completed video is not encoded again. The scan keeps the SHA-256 of that
captions file on the key being scanned. When the file changes, those captions
are copied onto that key and the video is not encoded again. A key that has
not published its own captions still plays the captions stored with the video.
Another collection can add its own key and cannot change the video itself.
The collection that created the job keeps it.

A run only reports what it would queue or which captions it would copy.
Pass --enqueue to queue videos and to copy changed captions.
A file already under {storage}/collections is encoded from that path. A file
outside collections, with a collection name, is copied to
collections/{collection}/{relative path} and encoded from there.

  PATH           Folder to scan. Required
  --enqueue      Store new videos in collections and queue them
  --dry-run      Report only. This is already the default
  --limit N      Queue at most N new videos (0 means no limit)
  --collection=NAME
                 Only place keys in this collection. --collection NAME is the
                 same. A named collection that is not this one stops the scan
                 before any video is queued. The dashboard passes this. A
                 hand-run scan does not, and may place keys where the yaml says.
                 A collection at the top of media.yaml is used when an entry
                 does not name one.

TXT;
}

// The folder may come before or after the flags. It is required.
function parse_inbox_args(array $argv): array
{
    $path = null;
    $flagPath = null;
    $sawDry = false;
    $sawApply = false;
    $limit = 0;
    $help = false;
    $onlyCollection = null;
    $args = array_slice($argv, 1);
    $count = count($args);
    for ($index = 0; $index < $count; $index++) {
        $arg = $args[$index];
        if ($arg === '--') {
            for ($rest = $index + 1; $rest < $count; $rest++) {
                if ($path !== null) {
                    throw new InvalidArgumentException('Pass one folder to scan');
                }
                $path = $args[$rest];
            }
            break;
        }
        if ($arg === '--help' || $arg === '-h') {
            $help = true;
            continue;
        }
        if ($arg === '--dry-run') {
            $sawDry = true;
            continue;
        }
        if ($arg === '--enqueue') {
            $sawApply = true;
            continue;
        }
        if ($arg === '--collection') {
            $value = $args[$index + 1] ?? null;
            if (!is_string($value) || $value === '' || str_starts_with($value, '-')) {
                throw new InvalidArgumentException('--collection needs a value');
            }
            $index++;
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $value)) {
                throw new InvalidArgumentException('--collection must be a collection name');
            }
            $onlyCollection = $value;
            continue;
        }
        if ($arg === '--limit' || $arg === '--inbox') {
            $value = $args[$index + 1] ?? null;
            if (!is_string($value) || $value === '' || str_starts_with($value, '-')) {
                throw new InvalidArgumentException($arg . ' needs a value');
            }
            $index++;
            if ($arg === '--limit') {
                if (!preg_match('/^\d+$/', $value)) {
                    throw new InvalidArgumentException('--limit must be a whole number');
                }
                $limit = (int) $value;
            } else {
                $flagPath = $value;
            }
            continue;
        }
        if (str_starts_with($arg, '--limit=')) {
            $value = substr($arg, strlen('--limit='));
            if (!preg_match('/^\d+$/', $value)) {
                throw new InvalidArgumentException('--limit must be a whole number');
            }
            $limit = (int) $value;
            continue;
        }
        if (str_starts_with($arg, '--inbox=')) {
            $value = substr($arg, strlen('--inbox='));
            if ($value === '') {
                throw new InvalidArgumentException('--inbox needs a value');
            }
            $flagPath = $value;
            continue;
        }
        if (str_starts_with($arg, '--collection=')) {
            $value = substr($arg, strlen('--collection='));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $value)) {
                throw new InvalidArgumentException('--collection must be a collection name');
            }
            $onlyCollection = $value;
            continue;
        }
        if (str_starts_with($arg, '-')) {
            throw new InvalidArgumentException('Unknown option: ' . $arg);
        }
        if ($path !== null) {
            throw new InvalidArgumentException('Pass one folder to scan');
        }
        $path = $arg;
    }
    if ($path !== null && $flagPath !== null && $path !== $flagPath) {
        throw new InvalidArgumentException('Pass the drop folder once');
    }
    if ($sawDry && $sawApply) {
        throw new InvalidArgumentException('Pass either --enqueue or --dry-run');
    }
    return [
        'path' => $path ?? $flagPath ?? '',
        'dry' => !$sawApply,
        'limit' => $limit,
        'help' => $help,
        'collection' => $onlyCollection,
    ];
}

function inbox_directory(string $given): string
{
    if ($given === '') {
        throw new InvalidArgumentException('Pass the folder to scan');
    }
    $real = realpath($given);
    if ($real === false || !is_dir($real)) {
        throw new InvalidArgumentException('Scan folder is missing: ' . $given);
    }
    return $real;
}

function prepare_database_dir(): void
{
    $dir = dirname(pathof('lock_file'));
    if ($dir === '' || $dir === '.') {
        throw new RuntimeException('Lock file path is missing');
    }
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create ' . $dir);
    }
}

// True when another start-media-scan.php process is alive. A worker and ffmpeg
// do not count. They can inherit the lock file from the scan that started them.
function another_media_scan_running(): bool
{
    $listed = shell_exec('ps ax -o pid=,command=');
    if (!is_string($listed)) {
        return false;
    }
    $me = (int) getmypid();
    foreach (explode("\n", $listed) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, 'start-media-scan.php')) {
            continue;
        }
        $pid = (int) $line;
        if ($pid > 0 && $pid !== $me) {
            return true;
        }
    }
    return false;
}

/** @return resource */
function hold_inbox_lock()
{
    if (another_media_scan_running()) {
        throw new RuntimeException('Another media scan is already running.');
    }
    $handle = fopen(dirname(pathof('lock_file')) . '/inbox.lock', 'c');
    if ($handle === false) {
        throw new RuntimeException('Could not lock the media scan');
    }
    // The encoder from an earlier scan can still hold this file. That is not
    // another scan, so continue without the lock instead of stopping.
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        $unused = fopen('php://memory', 'r');
        if ($unused === false) {
            throw new RuntimeException('Could not lock the media scan');
        }
        return $unused;
    }
    return $handle;
}

function release_inbox_lock(mixed $handle): void
{
    if (!is_resource($handle)) {
        return;
    }
    @flock($handle, LOCK_UN);
    fclose($handle);
}

function find_inbox_catalogs(string $inbox): array
{
    $found = [];
    if (is_file($inbox . '/media.yaml')) {
        $found[] = $inbox . '/media.yaml';
    }
    $nested = [];
    $handle = opendir($inbox);
    if ($handle === false) {
        throw new RuntimeException('Could not read ' . $inbox);
    }
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        $dir = $inbox . '/' . $name;
        if (is_dir($dir) && is_file($dir . '/media.yaml')) {
            $nested[] = $dir . '/media.yaml';
        }
    }
    closedir($handle);
    sort($nested, SORT_STRING);
    return array_merge($found, $nested);
}

function inbox_file_inside(string $inbox, string $path, bool $limitSize): ?string
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $real = realpath($path);
    if ($real === false || !is_file($real) || !is_readable($real) || !str_starts_with($real, $inbox . '/')) {
        return null;
    }
    if ($limitSize && filesize($real) !== false && filesize($real) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Whisper sidecar is unexpectedly large: ' . $real);
    }
    return $real;
}

function find_inbox_sidecar(string $inbox, string $courseDir, ?string $named, string $needle): ?string
{
    // Named files may sit next to media.yaml or, when the yaml says so, at the
    // inbox root. A course that does not name a file only sees its own folder,
    // so one drop does not inherit another course's rules.
    $courseDirs = [$courseDir];
    if (is_dir($courseDir . '/whisper')) {
        $courseDirs[] = $courseDir . '/whisper';
    }
    $namedDirs = $courseDirs;
    if ($courseDir !== $inbox) {
        $namedDirs[] = $inbox;
        if (is_dir($inbox . '/whisper')) {
            $namedDirs[] = $inbox . '/whisper';
        }
    }
    $relativeName = null;
    if ($named !== null) {
        $named = str_replace('\\', '/', trim($named));
        if ($named !== '' && !str_contains($named, '..') && !str_starts_with($named, '/')) {
            $relativeName = $named;
        } elseif ($named !== '' && !str_contains(basename($named), '..')) {
            $relativeName = basename($named);
        }
    }
    if ($relativeName !== null) {
        foreach ($namedDirs as $dir) {
            $hit = inbox_file_inside($inbox, $dir . '/' . $relativeName, true);
            if ($hit !== null) {
                return $hit;
            }
        }
    }
    foreach ($courseDirs as $dir) {
        $names = [];
        $scan = opendir($dir);
        if ($scan === false) {
            continue;
        }
        while (($name = readdir($scan)) !== false) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            if (stripos($name, $needle) === false || !is_file($dir . '/' . $name)) {
                continue;
            }
            $names[] = $name;
        }
        closedir($scan);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $hit = inbox_file_inside($inbox, $dir . '/' . $name, true);
            if ($hit !== null) {
                return $hit;
            }
        }
    }
    return null;
}

function read_sidecar(string $path): string
{
    $text = file_get_contents($path);
    if (!is_string($text)) {
        throw new InvalidArgumentException('Could not read ' . $path);
    }
    return preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
}

function scalar_text(mixed $value): string
{
    if (is_string($value)) {
        return trim($value);
    }
    if (is_int($value) || is_float($value)) {
        return trim((string) $value);
    }
    return '';
}

function entry_path_is_unsafe(string $relative): bool
{
    $relative = str_replace('\\', '/', trim($relative));
    if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, "\0")) {
        return true;
    }
    if (str_starts_with($relative, './')) {
        $relative = substr($relative, 2);
    }
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return true;
        }
    }
    return false;
}

function resolve_inbox_video(string $inbox, string $courseDir, string $relative): ?string
{
    $relative = str_replace('\\', '/', trim($relative));
    if (str_starts_with($relative, './')) {
        $relative = substr($relative, 2);
    }
    if (entry_path_is_unsafe($relative)) {
        return null;
    }
    return inbox_file_inside($inbox, $courseDir . '/' . $relative, false);
}

// A name that is not the collection being processed stops the scan. Blank still
// means the folder the file already sits in. No queue report is printed.
function refuse_mismatched_collection(string $catalog, ?string $onlyCollection): void
{
    if ($onlyCollection === null) {
        return;
    }
    $text = file_get_contents($catalog);
    if (!is_string($text)) {
        throw new InvalidArgumentException('Could not read ' . $catalog);
    }
    try {
        $doc = parse_media_yaml($text);
    } catch (InvalidArgumentException $error) {
        throw new InvalidArgumentException($catalog . ': ' . $error->getMessage(), 0, $error);
    }
    if (!isset($doc['entries']) || !is_array($doc['entries'])) {
        return;
    }
    $docCollection = scalar_text($doc['collection'] ?? '');
    foreach ($doc['entries'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $collection = scalar_text($entry['collection'] ?? '');
        if ($collection === '') {
            $collection = $docCollection;
        }
        if ($collection === '') {
            continue;
        }
        try {
            placement_token($collection);
            $known = collection_by_slug($collection);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Collection does not match');
        }
        if (!$known || strcasecmp((string) $known['slug'], $onlyCollection) !== 0) {
            throw new InvalidArgumentException('Collection does not match');
        }
    }
}

function catalog_entry_count(string $catalog): int
{
    $text = file_get_contents($catalog);
    if (!is_string($text)) {
        return 0;
    }
    try {
        $doc = parse_media_yaml($text);
    } catch (InvalidArgumentException) {
        return 0;
    }
    if (!isset($doc['entries']) || !is_array($doc['entries'])) {
        return 0;
    }
    return count($doc['entries']);
}

/**
 * @param array{queued:int,queued_status:int,processing:int,completed:int,failed:int,missing:int,mismatch:int,unsafe:int,skipped:int,captions_copied:int,captions_same:int,captions_left:int} $totals
 */
function ingest_catalog(string $inbox, string $catalog, bool $dry, int $limit, array &$totals, int &$queuedNow, ?string $onlyCollection, int &$seen, int $videoTotal): bool
{
    if ($limit > 0 && $totals['queued'] >= $limit) {
        return true;
    }
    out('');
    out('media.yaml: ' . $catalog);
    $text = file_get_contents($catalog);
    if (!is_string($text)) {
        throw new InvalidArgumentException('Could not read ' . $catalog);
    }
    try {
        $doc = parse_media_yaml($text);
    } catch (InvalidArgumentException $error) {
        throw new InvalidArgumentException($catalog . ': ' . $error->getMessage(), 0, $error);
    }
    if (!isset($doc['entries']) || !is_array($doc['entries'])) {
        throw new InvalidArgumentException($catalog . ': entries must be a mapping');
    }

    $courseDir = dirname($catalog);
    $courseHint = scalar_text($doc['course_hint'] ?? '');
    $docCollection = scalar_text($doc['collection'] ?? '');
    if ($docCollection !== '') {
        out('collection: ' . $docCollection);
    }
    $vocabName = array_key_exists('whisper_vocabulary', $doc) ? scalar_text($doc['whisper_vocabulary']) : null;
    $replaceName = array_key_exists('whisper_replacements', $doc) ? scalar_text($doc['whisper_replacements']) : null;
    $vocabPath = find_inbox_sidecar($inbox, $courseDir, $vocabName !== '' ? $vocabName : null, 'whisper-vocabulary');
    $replacePath = find_inbox_sidecar($inbox, $courseDir, $replaceName !== '' ? $replaceName : null, 'whisper-replacements');

    $terms = [];
    if ($vocabPath === null) {
        out('vocabulary: not found');
    } else {
        $terms = caption_vocabulary_terms(read_sidecar($vocabPath));
    }
    $built = build_caption_prompt($courseHint, $terms);
    if ($vocabPath !== null) {
        $note = $built['kept'] . '/' . $built['total'] . ' terms in the Whisper prompt';
        if ($built['skipped'] > 0) {
            $note .= ', ' . $built['skipped'] . ' skipped for length';
        }
        out('vocabulary: ' . $vocabPath . ' (' . $note . ')');
    }
    if ($courseHint !== '') {
        out('course hint: ' . $courseHint);
    }

    $rulesText = null;
    if ($replacePath === null) {
        out('replacements: not found');
    } else {
        $rulesText = read_sidecar($replacePath);
        $ruleCount = count(caption_replacement_rules($rulesText));
        out('replacements: ' . $replacePath . ' (' . $ruleCount . ' rules)');
    }
    $prompt = $built['prompt'];

    foreach ($doc['entries'] as $rawRelative => $entry) {
        $seen++;
        if ($videoTotal > 0) {
            out('progress ' . $seen . '/' . $videoTotal);
        }
        $relative = trim((string) $rawRelative);
        if (!is_array($entry)) {
            out('skip  not an entry  ' . $relative);
            $totals['skipped']++;
            continue;
        }
        if (entry_path_is_unsafe($relative)) {
            out('skip  unsafe path  ' . $relative);
            $totals['unsafe']++;
            continue;
        }
        $path = resolve_inbox_video($inbox, $courseDir, $relative);
        if ($path === null) {
            $outside = realpath($courseDir . '/' . $relative);
            if ($outside !== false && !str_starts_with($outside, $inbox . '/')) {
                out('skip  outside folder  ' . $relative);
                $totals['unsafe']++;
                continue;
            }
            out('missing media file  ' . $relative);
            $totals['missing']++;
            continue;
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, INBOX_VIDEO_EXTENSIONS, true)) {
            out('skip  not a video  ' . $relative);
            $totals['skipped']++;
            continue;
        }
        $collection = scalar_text($entry['collection'] ?? '');
        if ($collection === '') {
            $collection = $docCollection;
        }
        if ($collection !== '') {
            try {
                placement_token($collection);
                $known = collection_by_slug($collection);
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException('Collection does not match');
            }
            if (!$known || ($onlyCollection !== null && strcasecmp((string) $known['slug'], $onlyCollection) !== 0)) {
                throw new InvalidArgumentException('Collection does not match');
            }
            $collection = (string) $known['slug'];
        }
        if ($limit > 0 && $totals['queued'] >= $limit) {
            return true;
        }

        out('hash  ' . $relative);
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            out('skip  could not hash  ' . $relative);
            $totals['skipped']++;
            continue;
        }
        out('      ' . $hash);

        $mismatched = false;
        $expected = strtolower(scalar_text($entry['sha256'] ?? ''));
        if ($expected !== '' && $expected !== $hash) {
            out('WARN  sha256 in media.yaml does not match the file');
            out('      yaml ' . $expected);
            out('      file ' . $hash);
            $mismatched = true;
        }
        $yamlSize = $entry['size'] ?? null;
        $actualSize = filesize($path);
        if ((is_int($yamlSize) || (is_string($yamlSize) && is_numeric($yamlSize))) && $actualSize !== false && (int) $yamlSize !== (int) $actualSize) {
            out('WARN  size in media.yaml is ' . (int) $yamlSize . ' bytes; file is ' . (int) $actualSize);
            $mismatched = true;
        }
        if ($mismatched) {
            $totals['mismatch']++;
        }

        $title = scalar_text($entry['title'] ?? '');
        if ($title === '') {
            $title = basename($relative);
        }
        $description = scalar_text($entry['description'] ?? '');
        if ($description !== '') {
            out('      description ' . strlen($description) . ' characters');
        }
        $tags = scalar_text($entry['tags'] ?? '');
        $tagList = tag_list($tags);
        if ($tagList !== []) {
            out('      tags ' . implode(', ', $tagList));
        }
        $key = scalar_text($entry['logical_key'] ?? '');
        // A key in media.yaml wins. A blank key uses the path under the collection,
        // so week1/intro.mp4 becomes week1_intro. The yaml-relative name is only
        // used when the file is still outside the collection and will be copied in.
        if ($key === '' && ($collection !== '' || collection_slug_of_path($path) !== null)) {
            $stored = collection_relative_of_file($path);
            try {
                $key = logical_key_from_path($stored ?? $relative);
            } catch (InvalidArgumentException $error) {
                out('WARN  ' . $relative . ' logical key skipped: ' . $error->getMessage());
            }
        }
        // A media.yaml inside a collection folder does not have to repeat the collection name.
        // The folder is also the owner when this file creates the job.
        if ($collection === '') {
            $inside = collection_slug_of_path($path);
            if ($inside !== null) {
                $collection = $inside;
            }
        }
        $place = false;
        if ($collection !== '' || $key !== '') {
            try {
                require_placement_pair($collection, $key);
                $place = true;
            } catch (InvalidArgumentException $error) {
                out('WARN  ' . $relative . ' placement skipped: ' . $error->getMessage());
            }
        }
        if ($onlyCollection !== null && $collection !== '' && strcasecmp($collection, $onlyCollection) !== 0) {
            throw new InvalidArgumentException('Collection does not match');
        }
        $caption = find_prepared_caption($path, $courseDir);
        $captionName = prepared_caption_name($relative);
        $captionHash = null;
        if ($caption !== null && $captionName !== null) {
            $courseReal = realpath($courseDir);
            $shown = $captionName;
            if ($courseReal !== false && str_starts_with($caption, $courseReal . '/')) {
                $shown = substr($caption, strlen($courseReal) + 1);
            }
            out('      captions ' . $shown);
            $captionRejected = false;
            try {
                $captionHash = caption_file_sha256($caption);
            } catch (InvalidArgumentException $error) {
                $captionRejected = true;
                out('WARN  captions ' . $relative . ' ' . $error->getMessage());
            }
            if ($captionHash === null && !$captionRejected) {
                out('WARN  could not hash captions  ' . $relative);
            } elseif ($captionHash !== null) {
                out('      caption ' . $captionHash);
            }
            // A folder upload already stored this file beside the video. A scan of
            // a folder outside collections has to copy it in, or the worker cannot see it.
            // A file the size check rejected stays out, so it cannot replace a good sidecar.
            if (!$dry && $captionHash !== null && $collection !== '' && !path_in_collections($caption)) {
                place_collection_file($caption, $collection . '/' . $captionName);
            }
        } else {
            out('      captions generate');
        }
        // A key from media.yaml wins. A blank key was already filled from the file path.
        $assign = $place && $key !== '';

        $existing = job_by_id($hash);
        if ($existing) {
            // Same lock as a delete or a caption publish, so those writes and this
            // scan are not in the middle of the same job at once.
            $keepExisting = function () use (
                $hash,
                $dry,
                $collection,
                $path,
                $title,
                $relative,
                $description,
                $tags,
                $prompt,
                $rulesText,
                $assign,
                $key,
                $caption,
                $captionHash,
                &$totals
            ): void {
                $existing = job_by_id($hash);
                if ($existing === null) {
                    out('WARN  job gone  ' . $relative);
                    return;
                }
                $status = (string) $existing['status'];
                $owner = job_owner_collection($existing);
                $mayUpdate = job_collection_may_update($existing, $collection);
                $noteOwner = function () use ($owner, $mayUpdate, $relative): void {
                    if ($owner === null) {
                        out('WARN  no owner  ' . $relative);
                    } elseif (!$mayUpdate) {
                        out('owned by ' . $owner . '  ' . $relative);
                    }
                };
                if ($status === 'failed') {
                    // A free key can point at this video. A key that already names another video stays there.
                    $saidKey = false;
                    if ($assign) {
                        $placed = placement_job($collection, $key);
                        $placedId = is_array($placed) ? (string) ($placed['id'] ?? '') : '';
                        if ($placedId !== '' && $placedId !== $hash) {
                            $placedCollection = (string) ($placed['collection'] ?? $collection);
                            $placedKey = (string) ($placed['logical_key'] ?? $key);
                            out('WARN  left ' . $placedCollection . '/' . $placedKey . ' pointing at the existing video  ' . $relative);
                        } elseif ($placedId === $hash) {
                            $saidKey = out_key_result([
                                'collection' => (string) ($placed['collection'] ?? $collection),
                                'logical_key' => (string) ($placed['logical_key'] ?? $key),
                                'created' => false,
                                'replaced' => false,
                            ], $owner, $mayUpdate);
                        } elseif ($dry) {
                            out('key  would add ' . $collection . '/' . $key . '  points at this video' . key_owner_suffix($owner, $mayUpdate));
                            $saidKey = true;
                        } else {
                            $saidKey = out_key_result(assign_placement($hash, $collection, $key), $owner, $mayUpdate);
                        }
                    }
                    $totals['failed']++;
                    out('skip  failed  ' . $hash . '  ' . $relative);
                    if (!$saidKey) {
                        $noteOwner();
                    }
                    return;
                }
                if ($status !== 'queued' && $status !== 'processing' && $status !== 'completed') {
                    return;
                }
                if ($status === 'completed' && $caption !== null && $captionHash !== null && ($mayUpdate || $assign)) {
                    try {
                        $prepared = caption_file_bytes($caption);
                        if ($prepared === null) {
                            throw new RuntimeException('Could not read prepared captions');
                        }
                        caption_vtt_text($prepared['raw']);
                    } catch (InvalidArgumentException | RuntimeException $error) {
                        out('WARN  captions ' . $relative . ' ' . $error->getMessage());
                        $captionHash = null;
                    }
                }
                if ($mayUpdate && !$dry) {
                    if ($status === 'queued') {
                        $statement = db()->prepare('UPDATE jobs SET title=?, original_name=? WHERE id=? AND status=\'queued\'');
                        $statement->execute([$title, $relative, $hash]);
                        // The worker reads this path. Move it only while the job is still
                        // queued, and only onto this collection's copy of the same bytes.
                        $sourceSlug = collection_slug_of_path($path);
                        if ($sourceSlug !== null && strcasecmp($sourceSlug, $collection) === 0 && (string) $existing['source_path'] !== $path) {
                            $again = hash_file('sha256', $path);
                            if (!is_string($again) || $again !== $hash) {
                                out('WARN  source left alone  ' . $relative . '  file changed');
                            } else {
                                $size = filesize($path);
                                $statement = db()->prepare('UPDATE jobs SET source_path=?, source_bytes=? WHERE id=? AND status=\'queued\'');
                                $statement->execute([$path, $size === false ? null : $size, $hash]);
                                if ($statement->rowCount() === 1) {
                                    out('source  ' . $collection . '  ' . $relative);
                                } else {
                                    out('WARN  source left alone  ' . $relative . '  job is no longer queued');
                                }
                            }
                        }
                        store_caption_context($hash, $prompt, $rulesText);
                    }
                    store_job_description($hash, $description);
                    store_job_tags($hash, $tags);
                }
                $totals[$status === 'queued' ? 'queued_status' : $status]++;
                out(($dry ? 'would keep' : 'keep') . '  ' . $status . '  ' . $hash . '  ' . $relative);
                $saidKey = out_existing_key($dry, $assign, $collection, $key, $hash, $owner, $mayUpdate);
                if (!$saidKey) {
                    $noteOwner();
                }
                if ($status === 'completed' && $caption !== null && $captionHash !== null) {
                    $captionAction = '';
                    try {
                        if ($assign) {
                            $slot = placement_slot($collection, $key);
                            if (is_array($slot) && (string) $slot['job_id'] === $hash) {
                                $captionAction = sync_prepared_placement_captions($hash, $collection, $key, $caption, !$dry);
                            }
                        }
                        if ($mayUpdate) {
                            $jobAction = sync_prepared_captions($hash, $caption, job_caption_sha256($existing), !$dry);
                            if ($jobAction === 'updated') {
                                $captionAction = 'updated';
                            } elseif ($captionAction === '') {
                                $captionAction = $jobAction;
                            }
                        } elseif ($captionAction === '' && !$assign) {
                            $totals['captions_left']++;
                            $who = ($owner === null || $owner === '') ? 'no owner' : 'owned by ' . $owner;
                            $storedCaption = job_caption_sha256($existing);
                            if ($storedCaption !== null && $storedCaption !== $captionHash) {
                                out('captions left alone  hash differs  ' . $who . '  ' . $relative);
                            } else {
                                out('captions left alone  ' . $who . '  ' . $relative);
                            }
                        }
                    } catch (InvalidArgumentException | RuntimeException $error) {
                        out('WARN  captions ' . $relative . ' ' . $error->getMessage());
                    }
                    if ($captionAction === 'updated') {
                        $totals['captions_copied']++;
                        out(($dry ? 'would copy captions' : 'copy captions') . '  ' . $relative);
                    } elseif ($captionAction === 'same') {
                        $totals['captions_same']++;
                    }
                }
            };
            if ($dry) {
                $keepExisting();
            } else {
                try {
                    with_job_lock($keepExisting);
                } catch (ConflictException $error) {
                    out('WARN  job busy  ' . $relative . '  ' . $error->getMessage());
                }
            }
            continue;
        }

        if ($collection === '' || (!$place && collection_slug_of_path($path) === null)) {
            out('skip  no collection  ' . $relative);
            $totals['skipped']++;
            continue;
        }

        $slot = $place ? $collection . '/' . $key . '  ' : '';
        if ($dry) {
            $totals['queued']++;
            out('would queue  ' . $slot . $hash . '  ' . $relative);
            out('            ' . $title);
            continue;
        }

        $collectionsRel = $place ? $collection . '/' . $relative : null;
        $queuedJob = enqueue_job_row($path, $relative, $title, true, $collectionsRel, $collection, $assign ? $key : '');
        $job = $queuedJob['job'];
        if (job_collection_may_update($job, $collection)) {
            store_job_description((string) $job['id'], $description);
            store_job_tags((string) $job['id'], $tags);
        }
        $moved = $queuedJob['placement'];
        if ((string) $job['status'] === 'queued' && job_collection_may_update($job, $collection)) {
            if ($moved !== null && $moved['replaced']) {
                out_key_result($moved, job_owner_collection($job), true);
            }
            store_caption_context((string) $job['id'], $prompt, $rulesText);
            $queuedNow++;
            $totals['queued']++;
            out('queue ' . $slot . $job['id'] . '  ' . $relative);
            out('      ' . $title);
            continue;
        }
        $totals[(string) $job['status'] === 'completed' ? 'completed' : 'queued_status']++;
        out('keep  ' . $job['status'] . '  ' . $job['id'] . '  ' . $relative);
        $keptOwner = job_owner_collection($job);
        $keptMayUpdate = job_collection_may_update($job, $collection);
        $saidKey = false;
        if ($moved !== null) {
            $saidKey = out_key_result($moved, $keptOwner, $keptMayUpdate);
        }
        if (!$saidKey && $keptOwner !== null && !$keptMayUpdate) {
            out('owned by ' . $keptOwner . '  ' . $relative);
        }
        if ((string) $job['status'] === 'completed' && $caption !== null && $captionHash !== null) {
            $captionAction = '';
            try {
                if ($moved !== null) {
                    $captionAction = sync_prepared_placement_captions(
                        (string) $job['id'],
                        (string) $moved['collection'],
                        (string) $moved['logical_key'],
                        $caption,
                        true
                    );
                }
                if ($keptMayUpdate) {
                    $jobAction = sync_prepared_captions((string) $job['id'], $caption, job_caption_sha256($job), true);
                    if ($jobAction === 'updated') {
                        $captionAction = 'updated';
                    } elseif ($captionAction === '') {
                        $captionAction = $jobAction;
                    }
                } elseif ($captionAction === '') {
                    $totals['captions_left']++;
                    $who = ($keptOwner === null || $keptOwner === '') ? 'no owner' : 'owned by ' . $keptOwner;
                    $storedCaption = job_caption_sha256($job);
                    if ($storedCaption !== null && $storedCaption !== $captionHash) {
                        out('captions left alone  hash differs  ' . $who . '  ' . $relative);
                    } else {
                        out('captions left alone  ' . $who . '  ' . $relative);
                    }
                }
            } catch (InvalidArgumentException | RuntimeException $error) {
                out('WARN  captions ' . $relative . ' ' . $error->getMessage());
            }
            if ($captionAction === 'updated') {
                $totals['captions_copied']++;
                out('copy captions  ' . $relative);
            } elseif ($captionAction === 'same') {
                $totals['captions_same']++;
            }
        }
    }
    return false;
}

try {
    $cliArgs = $_SERVER['argv'] ?? [];
    $parsed = parse_inbox_args(is_array($cliArgs) ? $cliArgs : []);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
if ($parsed['help']) {
    usage();
    exit(0);
}

$dry = $parsed['dry'];
$limit = $parsed['limit'];

$queuedNow = 0;
$exit = 0;
$inboxLock = null;

try {
    $inbox = inbox_directory($parsed['path']);
    prepare_database_dir();
    init_db();
    if (!$dry) {
        require_media_mount();
        if (!is_dir(pathof('storage'))) {
            throw new RuntimeException('Storage directory is missing. Run php bin/install.php');
        }
        $inboxLock = hold_inbox_lock();
    }
    $catalogs = find_inbox_catalogs($inbox);
    if ($catalogs === []) {
        throw new InvalidArgumentException('No media.yaml in ' . $inbox . ' or its first-level folders');
    }
    foreach ($catalogs as $catalog) {
        refuse_mismatched_collection($catalog, $parsed['collection']);
    }

    out('folder: ' . $inbox);
    if ($dry) {
        out('dry-run');
    }
    $totals = [
        'queued' => 0,
        'queued_status' => 0,
        'processing' => 0,
        'completed' => 0,
        'failed' => 0,
        'missing' => 0,
        'mismatch' => 0,
        'unsafe' => 0,
        'skipped' => 0,
        'captions_copied' => 0,
        'captions_same' => 0,
        'captions_left' => 0,
    ];
    $videoTotal = 0;
    foreach ($catalogs as $catalog) {
        $videoTotal += catalog_entry_count($catalog);
    }
    out('videos: ' . $videoTotal);
    $seen = 0;
    $stopped = false;
    foreach ($catalogs as $catalog) {
        if ($stopped) {
            break;
        }
        $stopped = ingest_catalog($inbox, $catalog, $dry, $limit, $totals, $queuedNow, $parsed['collection'], $seen, $videoTotal);
    }

    out('');
    out(($dry ? 'Would queue: ' : 'Queued: ') . $totals['queued']);
    out('Already queued: ' . $totals['queued_status']);
    out('Already processing: ' . $totals['processing']);
    out('Already completed: ' . $totals['completed']);
    out('Failed, left alone: ' . $totals['failed']);
    out('Missing files: ' . $totals['missing']);
    out('SHA-256 mismatches: ' . $totals['mismatch']);
    out(($dry ? 'Would copy captions: ' : 'Captions copied: ') . $totals['captions_copied']);
    out('Captions unchanged: ' . $totals['captions_same']);
    out('Captions left alone: ' . $totals['captions_left']);
    if ($totals['unsafe'] > 0) {
        out('Unsafe paths: ' . $totals['unsafe']);
    }
    if ($totals['skipped'] > 0) {
        out('Skipped: ' . $totals['skipped']);
    }
    if ($stopped) {
        out('Stopped after --limit ' . $limit . '.');
    }
    if ($dry && $totals['queued'] > 0) {
        out('Dry-run only. Re-run with --enqueue to queue.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'ERROR: ' . $error->getMessage() . "\n");
    $exit = 1;
}

// Close the lock before the worker starts. exec() would otherwise leave the
// worker and ffmpeg holding it, and the next scan would refuse to run.
release_inbox_lock($inboxLock);
$inboxLock = null;

if (!$dry && $queuedNow > 0) {
    if (start_worker()) {
        out('Started one worker. Cron keeps going until the queue is empty.');
    } else {
        out('Queued. Cron starts the worker. A worker started here would be killed with Apache.');
    }
}

exit($exit);
