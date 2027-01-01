<?php
// Authenticated job API. Browser writes also pass the same-origin check in check_csrf().

require_once dirname(__DIR__) . '/src/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = preg_replace('~^/api~', '', request_path());

// tusd on this machine, not a browser. The handler rejects every other caller.
if ($method === 'POST' && $path === '/tus/hook') {
    tus_hook();
}

admin_auth();

try {
    if ($method === 'GET' && $path === '/jobs') {
        if (($_GET['queue'] ?? '') === '1') {
            $collection = trim((string) ($_GET['collection'] ?? ''));
            $page = dashboard_jobs($collection);
            $counts = $collection === ''
                ? ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0]
                : job_counts($collection);
        } else {
            $collection = trim((string) ($_GET['collection'] ?? ''));
            if ($collection === '') {
                fail('Choose a collection');
            }
            $sort = (string) ($_GET['sort'] ?? 'created');
            $page = list_jobs([
                'limit' => array_key_exists('limit', $_GET) ? $_GET['limit'] : 200,
                'offset' => $_GET['offset'] ?? 0,
                'q' => $_GET['q'] ?? '',
                'collection' => $collection,
                'sort' => $sort,
                'dir' => array_key_exists('dir', $_GET) ? $_GET['dir'] : ($sort === 'key' ? 'asc' : 'desc'),
            ]);
            $counts = job_counts($collection);
        }
        json_out([
            'jobs' => array_map('public_job', $page['jobs']),
            'total' => $page['total'],
            'limit' => $page['limit'],
            'offset' => $page['offset'],
            'counts' => $counts,
        ]);
    }

    if ($method === 'GET' && $path === '/collections' && !array_key_exists('q', $_GET)) {
        json_out(['collections' => list_collections(), 'mine' => visible_collection_slugs() !== null]);
    }

    if ($method === 'GET' && $path === '/collections') {
        json_out(['collections' => search_collections((string) $_GET['q'])]);
    }

    // Hashes for the small files a folder drop is about to skip on name and length.
    if ($method === 'POST' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/hashes$~', $path, $matches)) {
        check_csrf();
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data) || !isset($data['paths']) || !is_array($data['paths'])) {
            fail('Invalid JSON');
        }
        $requested = [];
        foreach ($data['paths'] as $item) {
            if (is_string($item)) {
                $requested[] = $item;
            }
        }
        json_out(['files' => collection_file_hashes($matches[1], $requested)]);
    }

    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/files$~', $path, $matches)) {
        $catalog = collection_has_catalog($matches[1]);
        json_out([
            'files' => list_collection_files($matches[1]),
            'stored' => collection_stored_files($matches[1]),
            'folder' => collection_folder($matches[1], (string) ($_GET['path'] ?? '')),
            'catalog' => $catalog,
            'census' => $catalog ? collection_catalog_census($matches[1]) : null,
        ]);
    }

    // A text file is shown. A video is downloaded. The path cannot leave the collection.
    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/file$~', $path, $matches)) {
        send_collection_file($matches[1], (string) ($_GET['path'] ?? ''), ($_GET['download'] ?? '') === '1');
    }

    // Remove a file from the collection folder. The published video stays.
    if ($method === 'DELETE' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/files$~', $path, $matches)) {
        check_csrf();
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            fail('Invalid JSON');
        }
        $deleted = !empty($data['folder'])
            ? delete_collection_folder($matches[1], (string) ($data['path'] ?? ''))
            : delete_collection_file($matches[1], (string) ($data['path'] ?? ''));
        json_out(['deleted' => $deleted]);
    }

    // Store a file in the open folder and leave it there. A video shows up as a new
    // file until someone enqueues it.
    if ($method === 'POST' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/files$~', $path, $matches)) {
        check_csrf();
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            fail('Upload failed. Check PHP upload_max_filesize and post_max_size.');
        }
        if ($_FILES['file']['size'] > cfg()['uploads']['max_bytes']) {
            fail('File exceeds configured size limit', 413);
        }
        $file = $_FILES['file'];
        if (!is_uploaded_file($file['tmp_name'])) {
            fail('Upload not valid');
        }
        $slug = require_collection($matches[1]);
        $name = basename(str_replace('\\', '/', (string) $file['name']));
        if ($name === '' || str_starts_with($name, '.') || str_contains($name, "\0")) {
            fail('Invalid file name');
        }
        $folder = trim(str_replace('\\', '/', (string) ($_POST['path'] ?? '')), '/');
        $relative = collections_relative($folder === '' ? $name : $folder . '/' . $name);
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($extension, tus_extensions(), true)) {
            fail('Upload a video, media.yaml, a text sidecar, or a caption file');
        }
        $base = ensure_collection_dir($slug);
        $parent = dirname($base . '/' . $relative);
        if (is_link($parent) || !is_dir($parent)) {
            fail('Open a folder that is still in the collection');
        }
        $target = realpath($base . '/' . $relative);
        if ($target !== false) {
            foreach (collection_handled_paths($base) as $used => $info) {
                if (empty($info['busy'])) {
                    continue;
                }
                $busyReal = realpath((string) $used);
                if ((string) $used === $target || $busyReal === $target) {
                    fail('A job is using this file', 409);
                }
            }
        }
        $stored = place_collection_file($file['tmp_name'], $slug . '/' . $relative);
        json_out([
            'path' => $relative,
            'name' => $name,
            'bytes' => (int) (filesize($stored) ?: 0),
        ], 201);
    }

    // Add a folder under the collection. path is the new folder, relative to the collection.
    if ($method === 'POST' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/folders$~', $path, $matches)) {
        check_csrf();
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            fail('Invalid JSON');
        }
        json_out(['path' => create_collection_folder($matches[1], (string) ($data['path'] ?? ''))], 201);
    }

    // A short-lived token for the collection the signed-in person already picked.
    // The browser never sends a destination directory.
    if ($method === 'POST' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/uploads/session$~', $path, $matches)) {
        check_csrf();
        if (!tus_enabled()) {
            fail('Browser upload is disabled', 404);
        }
        json_out(tus_session($matches[1]));
    }

    // The scan hashes every video that is present. That can take longer than the
    // web server is willing to wait, so it runs in the background and the page polls.
    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/queue$~', $path, $matches)) {
        $slug = require_collection($matches[1]);
        json_out(inbox_scan_status($slug));
    }

    if ($method === 'POST' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/queue$~', $path, $matches)) {
        check_csrf();
        $slug = require_collection($matches[1]);
        $raw = file_get_contents('php://input');
        $data = json_decode($raw === false || trim($raw) === '' ? '{}' : $raw, true);
        if (!is_array($data)) {
            fail('Invalid JSON');
        }
        $yaml = isset($data['path']) && is_string($data['path']) ? trim($data['path']) : '';
        $dir = $yaml === '' ? ensure_collection_dir($slug) : inbox_scan_dir($slug, $yaml);
        json_out(inbox_scan_start($slug, $dir));
    }

    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)$~', $path, $matches)) {
        $collection = list_collection($matches[1]);
        if (!$collection) {
            fail('Not found', 404);
        }
        json_out($collection);
    }

    if ($method === 'GET' && $path === '/keys' && isset($_GET['key'])) {
        $collection = trim((string) ($_GET['collection'] ?? ''));
        $key = trim((string) $_GET['key']);
        $job = ($collection !== '' && $key !== '' && collection_is_visible($collection))
            ? placement_job($collection, $key)
            : null;
        if (!$job || !job_is_visible($job)) {
            json_out(['placement' => null]);
        }
        json_out(['placement' => [
            'id' => $job['id'],
            'logical_key' => $job['logical_key'],
            'title' => $job['title'],
            'display_title' => display_title($job),
            'status' => $job['status'],
        ]]);
    }

    if ($method === 'GET' && $path === '/keys') {
        json_out(['keys' => search_keys((string) ($_GET['collection'] ?? ''), (string) ($_GET['q'] ?? ''))]);
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})$~', $path, $matches)) {
        json_out(public_job(visible_job($matches[1])));
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})/captions$~', $path, $matches)) {
        visible_job($matches[1]);
        $collection = trim((string) ($_GET['collection'] ?? ''));
        $key = $collection === '' ? '' : caption_edit_key($matches[1], $collection, trim((string) ($_GET['key'] ?? '')));
        json_out(['tracks' => playback_captions($matches[1], $collection, $key)['tracks']]);
    }

    if ($method === 'POST' && preg_match('~^/jobs/([a-f0-9]{64})/captions$~', $path, $matches)) {
        check_csrf();
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            fail('Upload failed. Check PHP upload_max_filesize and post_max_size.');
        }
        $file = $_FILES['file'];
        if (!is_uploaded_file($file['tmp_name'])) {
            fail('Upload not valid');
        }
        if ($file['size'] > 2 * 1024 * 1024) {
            fail('Caption file is larger than 2 MB', 413);
        }
        $contents = file_get_contents($file['tmp_name']);
        if (!is_string($contents)) {
            fail('Could not read upload');
        }
        visible_job($matches[1]);
        $language = caption_language((string) ($_POST['language'] ?? 'en'));
        caption_vtt_text($contents);
        $collection = trim((string) ($_POST['collection'] ?? ''));
        $requestedKey = trim((string) ($_POST['key'] ?? ''));
        $saved = with_job_lock(function () use ($matches, $language, $contents, $collection, $requestedKey): array {
            $job = job_by_id($matches[1]);
            if ($job === null || !job_is_visible($job)) {
                throw new InvalidArgumentException('Not found');
            }
            if ($job['status'] !== 'completed') {
                throw new InvalidArgumentException('Captions can be added after the video is published');
            }
            if ($collection !== '') {
                require_collection($collection);
                $key = caption_edit_key($matches[1], $collection, $requestedKey);
                if ($key === '') {
                    throw new InvalidArgumentException('Choose a key');
                }
                $track = save_placement_caption_track($matches[1], $collection, $key, $language, $contents);
                return ['track' => $track, 'tracks' => playback_captions($matches[1], $collection, $key)['tracks']];
            }
            require_job_editor($job, $collection);
            $track = save_caption_track($matches[1], $language, $contents);
            return ['track' => $track, 'tracks' => playback_captions($matches[1])['tracks']];
        });
        json_out($saved);
    }

    if ($method === 'DELETE' && preg_match('~^/jobs/([a-f0-9]{64})/captions/([a-z]{2,3})$~', $path, $matches)) {
        check_csrf();
        visible_job($matches[1]);
        $collection = posted_collection();
        $requestedKey = posted_key();
        $tracks = with_job_lock(function () use ($matches, $collection, $requestedKey): array {
            $job = job_by_id($matches[1]);
            if ($job === null || !job_is_visible($job)) {
                throw new InvalidArgumentException('Not found');
            }
            if ($collection !== '') {
                require_collection($collection);
                $key = caption_edit_key($matches[1], $collection, $requestedKey);
                if ($key === '') {
                    throw new InvalidArgumentException('Choose a key');
                }
                delete_placement_caption_track($matches[1], $collection, $key, $matches[2]);
                return playback_captions($matches[1], $collection, $key)['tracks'];
            }
            require_job_editor($job, $collection);
            caption_track_target($matches[1], $matches[2]);
            delete_caption_track($matches[1], $matches[2]);
            return playback_captions($matches[1])['tracks'];
        });
        json_out(['deleted' => $matches[2], 'tracks' => $tracks]);
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})/log$~', $path, $matches)) {
        visible_job($matches[1]);
        $log = job_log_path($matches[1]);
        if (!is_file($log)) {
            fail('No log yet', 404);
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        readfile($log);
        exit;
    }

    // Queue a video that is already in the collection. The file stays where it is.
    if ($method === 'POST' && $path === '/jobs') {
        check_csrf();
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            fail('Invalid JSON');
        }
        $collection = trim((string) ($data['collection'] ?? ''));
        $key = trim((string) ($data['logical_key'] ?? ''));
        if ($collection === '') {
            fail('Choose a collection');
        }
        $collection = require_collection($collection);
        $relative = collections_relative((string) ($data['source'] ?? ''));
        $file = collection_source_file($collection, $relative);
        if ($key === '') {
            $key = logical_key_for_enqueue($collection, $relative);
        }
        require_placement_pair($collection, $key);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $named = collection_catalog_meta(ensure_collection_dir($collection));
            $title = trim((string) ($named[$relative]['title'] ?? ''));
        }
        if ($title === '') {
            $title = basename($relative);
        }
        json_out(enqueue_file($file, $relative, $title, (bool) ($data['captions'] ?? true), null, $collection, $key), 201);
    }

    if ($method === 'POST' && $path === '/uploads') {
        check_csrf();
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            fail('Upload failed. Check PHP upload_max_filesize and post_max_size.');
        }
        if ($_FILES['file']['size'] > cfg()['uploads']['max_bytes']) {
            fail('File exceeds configured size limit', 413);
        }
        $file = $_FILES['file'];
        if (!is_uploaded_file($file['tmp_name'])) {
            fail('Upload not valid');
        }
        $name = basename((string) $file['name']);
        $title = trim((string) ($_POST['title'] ?? '')) ?: $name;
        $collection = trim((string) ($_POST['collection'] ?? ''));
        $key = trim((string) ($_POST['logical_key'] ?? ''));
        if ($collection === '') {
            fail('Choose a collection');
        }
        $collection = require_collection($collection);
        $storedName = collections_relative($name);
        if ($key === '') {
            $key = logical_key_for_enqueue($collection, $storedName);
        }
        require_placement_pair($collection, $key);
        $stored = place_collection_file($file['tmp_name'], $collection . '/' . $storedName);
        json_out(enqueue_file($stored, $name, $title, isset($_POST['captions']), null, $collection, $key), 201);
    }

    // Drop the files and the queue row. A running worker still owns a processing job.
    if ($method === 'DELETE' && preg_match('~^/jobs/([a-f0-9]{64})$~', $path, $matches)) {
        check_csrf();
        $job = visible_job($matches[1]);
        if ($job['status'] === 'processing') {
            fail('Cannot delete a job while it is processing', 409);
        }
        require_media_mount();
        if (realpath(pathof('storage')) === false) {
            throw new RuntimeException('Storage directory is missing');
        }
        $collection = posted_collection();
        with_job_lock(function () use ($matches, $collection): void {
            $job = job_by_id($matches[1]);
            if ($job === null || !job_is_visible($job)) {
                throw new InvalidArgumentException('Not found');
            }
            if ($job['status'] === 'processing') {
                throw new ConflictException('Cannot delete a job while it is processing');
            }
            try {
                require_job_editor($job, $collection);
            } catch (InvalidArgumentException $error) {
                if (!actor_is_super()) {
                    throw $error;
                }
            }
            delete_job($job);
        });
        json_out(['deleted' => $matches[1]]);
    }

    // Retry reruns the whole job. Jobs left in "processing" are not retried here.
    if ($method === 'POST' && preg_match('~^/jobs/([a-f0-9]{64})/retry$~', $path, $matches)) {
        check_csrf();
        $job = visible_job($matches[1]);
        if ($job['status'] !== 'failed') {
            fail('Only failed jobs can be retried', 409);
        }
        $collection = posted_collection();
        with_job_lock(function () use ($matches, $collection): void {
            db_atomic(function () use ($matches, $collection): void {
                $current = job_by_id($matches[1]);
                if ($current === null) {
                    throw new InvalidArgumentException('Not found');
                }
                if ($current['status'] !== 'failed') {
                    throw new ConflictException('Only failed jobs can be retried');
                }
                if (!job_is_visible($current)) {
                    throw new InvalidArgumentException('Not found');
                }
                require_job_editor($current, $collection);
                $statement = db()->prepare("UPDATE jobs SET status='queued', stage='queued', progress=0, error=NULL, started_at=NULL, finished_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='failed'");
                $statement->execute([$matches[1]]);
                if ($statement->rowCount() !== 1) {
                    throw new ConflictException('Only failed jobs can be retried');
                }
            });
        });
        start_worker();
        json_out(public_job(job_by_id($matches[1])));
    }

    // Start one worker and return. A worker that is already running exits on the lock.
    if ($method === 'POST' && $path === '/worker/poke') {
        check_csrf();
        $queued = (int) db()->query("SELECT COUNT(*) FROM jobs WHERE status='queued'")->fetchColumn();
        start_worker();
        json_out(['poked' => true, 'queued' => $queued]);
    }

    fail('Unknown endpoint', 404);
} catch (ConflictException $error) {
    fail($error->getMessage(), 409);
} catch (InvalidArgumentException $error) {
    fail($error->getMessage(), 400);
} catch (Throwable $error) {
    error_log($error);
    fail($error->getMessage(), 500);
}

/**
 * @return array<mixed>
 */
function posted_json_body(): array
{
    static $data = null;
    if (is_array($data)) {
        return $data;
    }
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        $data = [];
        return $data;
    }
    $decoded = json_decode($raw, true);
    $data = is_array($decoded) ? $decoded : [];
    return $data;
}

function posted_collection(): string
{
    $posted = trim((string) ($_POST['collection'] ?? ''));
    if ($posted !== '') {
        return $posted;
    }
    $query = trim((string) ($_GET['collection'] ?? ''));
    if ($query !== '') {
        return $query;
    }
    return trim((string) (posted_json_body()['collection'] ?? ''));
}

function posted_key(): string
{
    $posted = trim((string) ($_POST['key'] ?? ''));
    if ($posted !== '') {
        return $posted;
    }
    $query = trim((string) ($_GET['key'] ?? ''));
    if ($query !== '') {
        return $query;
    }
    return trim((string) (posted_json_body()['key'] ?? ''));
}

function visible_job(string $id): array
{
    $job = job_by_id($id);
    if (!$job || !job_is_visible($job)) {
        fail('Not found', 404);
    }
    return $job;
}

function inbox_scan_path(string $slug, string $suffix): string
{
    return dirname(pathof('lock_file')) . '/inbox-' . $slug . $suffix;
}

function inbox_scan_running(string $slug): bool
{
    $pidFile = inbox_scan_path($slug, '.pid');
    if (!is_file($pidFile)) {
        return false;
    }
    $pid = (int) trim((string) file_get_contents($pidFile));
    if ($pid < 1) {
        return false;
    }
    $listed = shell_exec('ps -p ' . $pid . ' -o pid=');
    return is_string($listed) && trim($listed) !== '';
}

function inbox_scan_output(string $slug): string
{
    $log = inbox_scan_path($slug, '.log');
    if (!is_file($log)) {
        return '';
    }
    $text = file_get_contents($log);
    return is_string($text) ? trim($text) : '';
}

function inbox_scan_status(string $slug): array
{
    return [
        'collection' => $slug,
        'running' => inbox_scan_running($slug),
        'output' => inbox_scan_output($slug),
    ];
}

// path is a media.yaml inside the collection. The scan folder is the one that holds it.
function inbox_scan_dir(string $slug, string $relativeFile): string
{
    $root = ensure_collection_dir($slug);
    $relative = collections_relative($relativeFile);
    if (basename($relative) !== 'media.yaml') {
        throw new InvalidArgumentException('Process a media.yaml file');
    }
    $file = $root . '/' . $relative;
    if (is_link($file) || !is_file($file)) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $real = realpath($file);
    if ($real === false || !str_starts_with($real, $root . '/')) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $dir = dirname($real);
    if ($dir !== $root && !str_starts_with($dir, $root . '/')) {
        throw new RuntimeException('Refusing to scan outside the collection');
    }
    return $dir;
}

function inbox_scan_start(string $slug, string $dir): array
{
    if (inbox_scan_running($slug)) {
        return inbox_scan_status($slug);
    }
    $log = inbox_scan_path($slug, '.log');
    $pidFile = inbox_scan_path($slug, '.pid');
    inbox_scan_keep_previous(dirname($log), $slug);
    if (file_put_contents($log, '') === false) {
        throw new RuntimeException('Could not start the media.yaml scan');
    }
    $command = 'nohup ' . escapeshellarg(php_cli_binary())
        . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/start-media-scan.php')
        . ' ' . escapeshellarg($dir)
        . ' --enqueue ' . escapeshellarg('--collection=' . $slug)
        . ' > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
    $lines = [];
    exec($command, $lines);
    $pid = (int) trim($lines[0] ?? '');
    if ($pid < 1 || file_put_contents($pidFile, (string) $pid) === false) {
        throw new RuntimeException('Could not start the media.yaml scan');
    }
    return inbox_scan_status($slug);
}
