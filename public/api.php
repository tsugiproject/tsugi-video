<?php
// Authenticated job API. Browser writes also pass the same-origin check in check_csrf().

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();

$method = $_SERVER['REQUEST_METHOD'];
$path = preg_replace('~^/api~', '', request_path());

try {
    if ($method === 'GET' && $path === '/jobs') {
        if (($_GET['queue'] ?? '') === '1') {
            $collection = trim((string) ($_GET['collection'] ?? ''));
            $page = dashboard_jobs($collection);
            $counts = $collection === ''
                ? ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0]
                : job_counts($collection);
        } else {
            $page = list_jobs([
                'limit' => array_key_exists('limit', $_GET) ? $_GET['limit'] : 200,
                'offset' => $_GET['offset'] ?? 0,
                'q' => $_GET['q'] ?? '',
                'collection' => $_GET['collection'] ?? '',
                'sort' => $_GET['sort'] ?? 'created',
                'dir' => $_GET['dir'] ?? 'desc',
            ]);
        }
        json_out([
            'jobs' => array_map('public_job', $page['jobs']),
            'total' => $page['total'],
            'limit' => $page['limit'],
            'offset' => $page['offset'],
            'counts' => $counts ?? job_counts(),
        ]);
    }

    if ($method === 'GET' && $path === '/collections' && !array_key_exists('q', $_GET)) {
        json_out(['collections' => list_collections(), 'mine' => visible_collection_slugs() !== null]);
    }

    if ($method === 'GET' && $path === '/collections') {
        json_out(['collections' => search_collections((string) $_GET['q'])]);
    }

    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)/files$~', $path, $matches)) {
        $catalog = collection_has_catalog($matches[1]);
        json_out([
            'files' => list_collection_files($matches[1]),
            'catalog' => $catalog,
            'census' => $catalog ? collection_catalog_census($matches[1]) : null,
        ]);
    }

    // Store a video in the collection and leave it there. It shows up as a new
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
        $name = basename((string) $file['name']);
        $relative = collections_relative($name);
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($extension, video_extensions(), true)) {
            fail('Upload a video file');
        }
        $stored = place_collection_file($file['tmp_name'], $slug . '/' . $relative);
        json_out([
            'path' => $relative,
            'name' => $name,
            'bytes' => (int) (filesize($stored) ?: 0),
        ], 201);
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
        $dir = ensure_collection_dir($slug);
        json_out(inbox_scan_start($slug, $dir));
    }

    if ($method === 'GET' && preg_match('~^/collections/([A-Za-z0-9][A-Za-z0-9._-]*)$~', $path, $matches)) {
        $collection = list_collection($matches[1]);
        if (!$collection) {
            fail('Not found', 404);
        }
        json_out($collection);
    }

    if ($method === 'GET' && $path === '/keys') {
        json_out(['keys' => search_keys((string) ($_GET['collection'] ?? ''), (string) ($_GET['q'] ?? ''))]);
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})$~', $path, $matches)) {
        $job = job_by_id($matches[1]);
        if (!$job) {
            fail('Not found', 404);
        }
        json_out(public_job($job));
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})/captions$~', $path, $matches)) {
        if (!job_by_id($matches[1])) {
            fail('Not found', 404);
        }
        json_out(['tracks' => caption_tracks($matches[1])]);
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
        $language = (string) ($_POST['language'] ?? 'en');
        $track = save_caption_track($matches[1], $language, $contents);
        json_out(['track' => $track, 'tracks' => caption_tracks($matches[1])]);
    }

    if ($method === 'DELETE' && preg_match('~^/jobs/([a-f0-9]{64})/captions/([a-z]{2,3})$~', $path, $matches)) {
        check_csrf();
        delete_caption_track($matches[1], $matches[2]);
        json_out(['deleted' => $matches[2], 'tracks' => caption_tracks($matches[1])]);
    }

    if ($method === 'GET' && preg_match('~^/jobs/([a-f0-9]{64})/log$~', $path, $matches)) {
        if (!job_by_id($matches[1])) {
            fail('Not found', 404);
        }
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
        require_placement_pair($collection, $key);
        if ($collection === '') {
            fail('Choose a collection');
        }
        $collection = require_collection($collection);
        $relative = collections_relative((string) ($data['source'] ?? ''));
        $file = collection_source_file($collection, $relative);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $named = collection_catalog_meta(ensure_collection_dir($collection));
            $title = trim((string) ($named[$relative]['title'] ?? ''));
        }
        if ($title === '') {
            $title = basename($relative);
        }
        $job = create_job($file, $relative, $title, (bool) ($data['captions'] ?? true));
        json_out(placed_job($job, $collection, $key), 201);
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
        require_placement_pair($collection, $key);
        if ($collection === '') {
            fail('Choose a collection');
        }
        $collection = require_collection($collection);
        $stored = place_collection_file($file['tmp_name'], $collection . '/' . collections_relative($name));
        $job = create_job($stored, $name, $title, isset($_POST['captions']));
        json_out(placed_job($job, $collection, $key), 201);
    }

    // Drop the files and the queue row. A running worker still owns a processing job.
    if ($method === 'DELETE' && preg_match('~^/jobs/([a-f0-9]{64})$~', $path, $matches)) {
        check_csrf();
        $job = job_by_id($matches[1]);
        if (!$job) {
            fail('Not found', 404);
        }
        if ($job['status'] === 'processing') {
            fail('Cannot delete a job while it is processing', 409);
        }
        delete_job($job);
        json_out(['deleted' => $matches[1]]);
    }

    // Retry reruns the whole job. Jobs left in "processing" are not retried here.
    if ($method === 'POST' && preg_match('~^/jobs/([a-f0-9]{64})/retry$~', $path, $matches)) {
        check_csrf();
        $job = job_by_id($matches[1]);
        if (!$job) {
            fail('Not found', 404);
        }
        if ($job['status'] !== 'failed') {
            fail('Only failed jobs can be retried', 409);
        }
        $statement = db()->prepare("UPDATE jobs SET status='queued', stage='queued', progress=0, error=NULL, started_at=NULL, finished_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $statement->execute([$matches[1]]);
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

function inbox_scan_start(string $slug, string $dir): array
{
    if (inbox_scan_running($slug)) {
        return inbox_scan_status($slug);
    }
    $log = inbox_scan_path($slug, '.log');
    $pidFile = inbox_scan_path($slug, '.pid');
    if (file_put_contents($log, '') === false) {
        throw new RuntimeException('Could not start the media.yaml scan');
    }
    $command = 'nohup ' . escapeshellarg(php_cli_binary())
        . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/start-inbox.php')
        . ' ' . escapeshellarg($dir)
        . ' --enqueue > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
    $lines = [];
    exec($command, $lines);
    $pid = (int) trim($lines[0] ?? '');
    if ($pid < 1 || file_put_contents($pidFile, (string) $pid) === false) {
        throw new RuntimeException('Could not start the media.yaml scan');
    }
    return inbox_scan_status($slug);
}
