<?php
declare(strict_types=1);

// Browser folder uploads. tusd stores the bytes outside the collection.
// A finished file is renamed into the collection folder, which is the folder
// Process media.yaml already scans. There is no separate inbox directory.
// The uploader does not queue or encode anything.

/**
 * @return array{
 *   enabled:bool,
 *   listen:string,
 *   binary:string,
 *   staging:string,
 *   chunk_bytes:int,
 *   concurrent:int,
 *   max_bytes:int,
 *   partial_hours:int,
 *   hook_url:string,
 *   public_path:string
 * }
 */
function tus_settings(): array
{
    $tus = cfg()['tus'] ?? [];
    if (!is_array($tus)) {
        $tus = [];
    }
    $max = $tus['max_bytes'] ?? 0;
    $chunk = $tus['chunk_bytes'] ?? (32 * 1024 * 1024);
    $concurrent = $tus['concurrent'] ?? 3;
    $hours = $tus['partial_hours'] ?? 168;
    return [
        'enabled' => !empty($tus['enabled']),
        'listen' => is_string($tus['listen'] ?? null) && trim($tus['listen']) !== '' ? trim($tus['listen']) : '127.0.0.1:1080',
        'binary' => is_string($tus['binary'] ?? null) ? trim($tus['binary']) : '',
        'staging' => is_string($tus['staging'] ?? null) ? trim($tus['staging']) : '',
        'chunk_bytes' => is_int($chunk) ? $chunk : 0,
        'concurrent' => is_int($concurrent) ? $concurrent : 0,
        'max_bytes' => is_int($max) ? $max : 0,
        'partial_hours' => is_int($hours) ? $hours : 0,
        'hook_url' => is_string($tus['hook_url'] ?? null) ? trim($tus['hook_url']) : '',
        'public_path' => is_string($tus['public_path'] ?? null) ? trim($tus['public_path']) : '',
    ];
}

function tus_enabled(): bool
{
    return tus_settings()['enabled'] === true;
}

// True when tus is turned on and something is accepting connections on tus.listen.
function tus_running(): bool
{
    static $running = null;
    if ($running !== null) {
        return $running;
    }
    $running = false;
    if (!tus_enabled()) {
        return false;
    }
    try {
        $listen = tus_listen();
    } catch (Throwable) {
        return false;
    }
    $errno = 0;
    $errstr = '';
    $host = trim($listen['host'], '[]');
    $socket = @fsockopen($host, (int) $listen['port'], $errno, $errstr, 0.2);
    if (!is_resource($socket)) {
        return false;
    }
    fclose($socket);
    $running = true;
    return true;
}

function tus_max_bytes(): int
{
    $max = tus_settings()['max_bytes'];
    if ($max < 1) {
        $configured = cfg()['uploads']['max_bytes'] ?? (5 * 1024 * 1024 * 1024);
        $max = is_int($configured) ? $configured : 0;
    }
    if ($max < 1) {
        throw new RuntimeException('tus max_bytes must be a positive number of bytes');
    }
    return $max;
}

function tus_chunk_bytes(): int
{
    $chunk = tus_settings()['chunk_bytes'];
    if ($chunk < 1024 * 1024 || $chunk > 128 * 1024 * 1024) {
        throw new RuntimeException('tus chunk_bytes must be between 1 MiB and 128 MiB');
    }
    return $chunk;
}

function tus_concurrent(): int
{
    $concurrent = tus_settings()['concurrent'];
    if ($concurrent < 1 || $concurrent > 6) {
        throw new RuntimeException('tus concurrent must be from 1 to 6');
    }
    return $concurrent;
}

function tus_partial_hours(): int
{
    $hours = tus_settings()['partial_hours'];
    if ($hours < 1 || $hours > 24 * 90) {
        throw new RuntimeException('tus partial_hours must be from 1 to 2160');
    }
    return $hours;
}

/** @return list<string> */
function tus_extensions(): array
{
    return array_merge(video_extensions(), ['yaml', 'yml', 'txt', 'vtt', 'srt']);
}

// Folder names a drop leaves behind. The match ignores capitalization.
/** @return list<string> */
function tus_skip_folders(): array
{
    return ['caption-sources'];
}

function tus_skipped_folder(string $name): bool
{
    foreach (tus_skip_folders() as $skip) {
        if (strcasecmp($name, $skip) === 0) {
            return true;
        }
    }
    return false;
}

function tus_secret(): string
{
    $token = (string) (cfg()['api_token'] ?? '');
    if ($token === '' || str_starts_with($token, 'CHANGE_ME')) {
        throw new RuntimeException('Set api_token before enabling browser uploads');
    }
    return hash('sha256', 'tsugi-video-tus-v1:' . $token, true);
}

function tus_hook_key(): string
{
    return hash_hmac('sha256', 'tus-hook', tus_secret());
}

function tus_b64(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function tus_unb64(string $text): string
{
    $pad = strlen($text) % 4;
    if ($pad !== 0) {
        $text .= str_repeat('=', 4 - $pad);
    }
    $raw = base64_decode(strtr($text, '-_', '+/'), true);
    if (!is_string($raw)) {
        throw new InvalidArgumentException('Upload token is not valid');
    }
    return $raw;
}

/** @return array{token:string,expires:int} */
function tus_issue_token(int $userId, string $collection): array
{
    if ($userId < 1) {
        throw new InvalidArgumentException('Sign in to upload');
    }
    $expires = time() + 12 * 3600;
    $payload = json_encode(['u' => $userId, 'c' => $collection, 'e' => $expires], JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
        throw new RuntimeException('Could not issue an upload token');
    }
    $body = tus_b64($payload);
    return [
        'token' => $body . '.' . tus_b64(hash_hmac('sha256', $body, tus_secret(), true)),
        'expires' => $expires,
    ];
}

/** @return array{user:int,collection:string,expires:int} */
function tus_read_token(string $token): array
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        throw new InvalidArgumentException('Upload token is not valid');
    }
    $expected = tus_b64(hash_hmac('sha256', $parts[0], tus_secret(), true));
    if (!hash_equals($expected, $parts[1])) {
        throw new InvalidArgumentException('Upload token is not valid');
    }
    $decoded = json_decode(tus_unb64($parts[0]), true);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Upload token is not valid');
    }
    $user = $decoded['u'] ?? null;
    $collection = $decoded['c'] ?? null;
    $expires = $decoded['e'] ?? null;
    if (!is_int($user) || $user < 1 || !is_string($collection) || $collection === '' || !is_int($expires)) {
        throw new InvalidArgumentException('Upload token is not valid');
    }
    if ($expires < time()) {
        throw new InvalidArgumentException('Upload token expired. Reload the page and try again.');
    }
    return ['user' => $user, 'collection' => $collection, 'expires' => $expires];
}

function tus_relative(string $relative): string
{
    $raw = str_replace('\\', '/', trim($relative));
    if ($raw === '' || str_starts_with($raw, '/') || str_contains($raw, "\0") || preg_match('/^[A-Za-z]:/', $raw) === 1) {
        throw new InvalidArgumentException('Invalid collection path');
    }
    $relative = collections_relative($raw);
    if (strlen($relative) > 500) {
        throw new InvalidArgumentException('That path is too long');
    }
    $parts = explode('/', $relative);
    foreach ($parts as $index => $part) {
        if (strlen($part) > 255 || str_starts_with($part, '.')) {
            throw new InvalidArgumentException('Invalid collection path');
        }
        if ($index < count($parts) - 1 && tus_skipped_folder($part)) {
            throw new InvalidArgumentException('That folder is not uploaded');
        }
    }
    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    if (!in_array($extension, tus_extensions(), true)) {
        throw new InvalidArgumentException('Upload a video, media.yaml, a text sidecar, or a caption file');
    }
    return $relative;
}

function tus_staging_dir(): string
{
    $configured = tus_settings()['staging'];
    if ($configured !== '') {
        return $configured;
    }
    $storage = rtrim(pathof('storage'), '/');
    if ($storage === '') {
        throw new RuntimeException('Storage directory is not configured');
    }
    return $storage . '/tus-staging';
}

function tus_ensure_staging(): string
{
    require_media_mount();
    $dir = tus_staging_dir();
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create upload staging');
    }
    // Apache and tusd may be different users. The directory is not on the web.
    @chmod($dir, 0777);
    $real = realpath($dir);
    if ($real === false) {
        throw new RuntimeException('Upload staging must stay inside storage');
    }
    // An explicit staging path may be on the upload disk, outside storage.
    // The default path stays under storage so a symlink cannot point it elsewhere.
    $configured = tus_settings()['staging'];
    if ($configured !== '') {
        $configuredReal = realpath($configured);
        if ($configuredReal === false || $real !== $configuredReal) {
            throw new RuntimeException('Upload staging is outside its configured directory');
        }
    } else {
        $storage = realpath(pathof('storage'));
        if ($storage === false || ($real !== $storage && !str_starts_with($real, $storage . '/'))) {
            throw new RuntimeException('Upload staging must stay inside storage');
        }
    }
    $collections = realpath(collections_root());
    if ($collections !== false && ($real === $collections || str_starts_with($real, $collections . '/'))) {
        throw new RuntimeException('Upload staging must not be inside a collection');
    }
    return $real;
}

function tus_public_base_path(): string
{
    $path = tus_settings()['public_path'];
    if ($path === '') {
        $configured = separate_manage_url() ?? rtrim((string) cfg()['base_url'], '/');
        $prefix = parse_url($configured, PHP_URL_PATH);
        $path = rtrim(is_string($prefix) ? $prefix : '', '/') . '/tus/';
    }
    if (!str_starts_with($path, '/')) {
        $path = '/' . $path;
    }
    if (!str_ends_with($path, '/')) {
        $path .= '/';
    }
    return $path;
}

function tus_origin(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        throw new RuntimeException('Upload URL is not configured');
    }
    $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (isset($parts['port'])) {
        $origin .= ':' . $parts['port'];
    }
    return $origin;
}

function tus_endpoint(): string
{
    return tus_origin(request_base_url()) . tus_public_base_path();
}

function tus_hook_base(): string
{
    $configured = tus_settings()['hook_url'];
    if ($configured !== '') {
        return $configured;
    }
    $origin = separate_manage_url() ?? rtrim((string) cfg()['base_url'], '/');
    $parts = parse_url($origin);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        throw new RuntimeException('base_url is missing');
    }
    $scheme = strtolower((string) $parts['scheme']);
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    // tusd calls this machine. The browser never sees this URL.
    return $scheme . '://127.0.0.1' . $port . $path . '/api/tus/hook';
}

function tus_hook_url(): string
{
    $base = tus_hook_base();
    $separator = str_contains($base, '?') ? '&' : '?';
    return $base . $separator . 'key=' . rawurlencode(tus_hook_key());
}

/** @return array{host:string,port:string} */
function tus_listen(): array
{
    $listen = tus_settings()['listen'];
    if (preg_match('/^(127\.0\.0\.1|\[::1\]|localhost):(\d+)$/', $listen, $matches) !== 1) {
        throw new RuntimeException('tus.listen must be 127.0.0.1 and a port');
    }
    $port = (int) $matches[2];
    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('tus.listen must be 127.0.0.1 and a port');
    }
    $host = $matches[1] === 'localhost' ? '127.0.0.1' : $matches[1];
    return ['host' => $host, 'port' => (string) $port];
}

function tus_binary(): string
{
    $configured = tus_settings()['binary'];
    $local = dirname(__DIR__) . '/var/tusd/tusd';
    if ($configured === '' || $configured === 'tusd') {
        if (is_file($local)) {
            return $local;
        }
        return 'tusd';
    }
    return $configured;
}

function tus_binary_ready(string $binary): bool
{
    if ($binary === '') {
        return false;
    }
    if (str_contains($binary, '/')) {
        return is_executable($binary);
    }
    if (!function_exists('shell_exec')) {
        return false;
    }
    $found = trim((string) shell_exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null'));
    return $found !== '' && is_executable($found);
}

/** @return list<string> */
function tus_command(): array
{
    if (!tus_enabled()) {
        throw new RuntimeException('Browser upload is disabled');
    }
    $listen = tus_listen();
    $command = [
        tus_binary(),
        '-host', $listen['host'],
        '-port', $listen['port'],
        '-base-path', tus_public_base_path(),
        '-behind-proxy',
        '-upload-dir', tus_ensure_staging(),
        '-max-size', (string) tus_max_bytes(),
        '-disable-download',
        '-disable-concatenation',
        '-disable-cors',
        '-expose-metrics=false',
        '-hooks-http', tus_hook_url(),
        '-hooks-http-forward-headers', 'Cookie,X-Upload-Token',
        '-hooks-http-timeout', '600s',
        '-hooks-http-retry', '5',
        '-hooks-enabled-events', 'pre-create,pre-finish,post-finish,pre-terminate',
        '-network-timeout', '180s',
        '-file-perms', '0666',
        '-dir-perms', '0777',
    ];
    $hook = parse_url(tus_hook_url());
    $hookHost = is_array($hook) ? (string) ($hook['host'] ?? '') : '';
    $hookScheme = is_array($hook) ? (string) ($hook['scheme'] ?? '') : '';
    if ($hookScheme === 'https' && ($hookHost === '127.0.0.1' || $hookHost === 'localhost')) {
        // The certificate is for the public name, and this call stays on the machine.
        $command[] = '-hooks-http-skip-verify';
    }
    return $command;
}

/** @return array<string,mixed> */
function tus_session(string $slug): array
{
    if (!tus_enabled()) {
        throw new InvalidArgumentException('Browser upload is disabled');
    }
    $user = current_user();
    if ($user === null) {
        throw new InvalidArgumentException('Sign in to upload');
    }
    $slug = require_collection($slug);
    $issued = tus_issue_token((int) $user['id'], $slug);
    return [
        'endpoint' => tus_endpoint(),
        'token' => $issued['token'],
        'expires' => $issued['expires'],
        'chunk_bytes' => tus_chunk_bytes(),
        'concurrent' => tus_concurrent(),
        'max_bytes' => tus_max_bytes(),
        'extensions' => tus_extensions(),
        'skip_folders' => tus_skip_folders(),
        'user' => (int) $user['id'],
        'collection' => $slug,
    ];
}

function tus_request_is_loopback(): bool
{
    $addr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $addr === '127.0.0.1' || $addr === '::1';
}

/** @param array<string,mixed> $body */
function tus_hook_send(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function tus_hook(): never
{
    $key = $_GET['key'] ?? '';
    if (!is_string($key) || $key === '' || !hash_equals(tus_hook_key(), $key) || !tus_request_is_loopback()) {
        tus_hook_send(404, ['error' => 'Not found']);
    }
    if (!tus_enabled()) {
        tus_hook_send(404, ['error' => 'Browser upload is disabled']);
    }
    $raw = file_get_contents('php://input');
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        tus_hook_send(400, ['error' => 'Invalid hook']);
    }
    $type = $data['Type'] ?? '';
    $event = $data['Event'] ?? null;
    if (!is_string($type) || !is_array($event)) {
        tus_hook_send(400, ['error' => 'Invalid hook']);
    }
    $upload = $event['Upload'] ?? null;
    if (!is_array($upload)) {
        tus_hook_send(400, ['error' => 'Invalid hook']);
    }
    try {
        if ($type === 'pre-create') {
            tus_pre_create($event, $upload);
        }
        if ($type === 'pre-finish') {
            tus_pre_finish($event, $upload);
        }
        if ($type === 'post-finish') {
            tus_post_finish($upload);
        }
        if ($type === 'pre-terminate') {
            tus_pre_terminate($event, $upload);
        }
    } catch (InvalidArgumentException $error) {
        tus_reject($type, $error);
    } catch (Throwable $error) {
        error_log('tus hook: ' . $error->getMessage());
        tus_hook_send(500, ['error' => 'Could not store the upload']);
    }
    tus_hook_send(200, []);
}

function tus_reject(string $type, InvalidArgumentException $error): never
{
    if ($type === 'pre-terminate') {
        tus_hook_send(200, [
            'RejectTermination' => true,
            'HTTPResponse' => tus_hook_response(403, $error->getMessage()),
        ]);
    }
    if ($type === 'pre-create') {
        $status = str_contains($error->getMessage(), 'size limit') ? 413 : 400;
        tus_hook_send(200, [
            'RejectUpload' => true,
            'HTTPResponse' => tus_hook_response($status, $error->getMessage()),
        ]);
    }
    tus_hook_send(403, ['error' => $error->getMessage()]);
}

/** @return array{StatusCode:int,Body:string,Header:array{Content-Type:string}} */
function tus_hook_response(int $status, string $message): array
{
    return [
        'StatusCode' => $status,
        'Body' => $message,
        'Header' => ['Content-Type' => 'text/plain; charset=utf-8'],
    ];
}

/** @param array<string,mixed> $event */
function tus_header_token(array $event): string
{
    $direct = $_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '';
    if (is_string($direct) && $direct !== '') {
        return $direct;
    }
    $headers = $event['HTTPRequest']['Header'] ?? null;
    if (!is_array($headers)) {
        return '';
    }
    foreach ($headers as $name => $values) {
        if (!is_string($name) || strcasecmp($name, 'X-Upload-Token') !== 0 || !is_array($values)) {
            continue;
        }
        $value = $values[0] ?? '';
        return is_string($value) ? $value : '';
    }
    return '';
}

/**
 * @param array<string,mixed> $upload
 * @return array<string,mixed>
 */
function tus_meta(array $upload): array
{
    $meta = $upload['MetaData'] ?? [];
    return is_array($meta) ? $meta : [];
}

/** @param array<string,mixed> $meta */
function tus_meta_string(array $meta, string $key): string
{
    $value = $meta[$key] ?? '';
    return is_string($value) ? $value : '';
}

/**
 * The token and the signed-in person pick the collection. A path is the only
 * thing the browser is allowed to choose, and it has to stay under that folder.
 *
 * @param array<string,mixed> $event
 * @param array<string,mixed> $upload
 * @return array{collection:string,relative:string,user:int}
 */
function tus_authorize(array $event, array $upload): array
{
    $token = tus_read_token(tus_header_token($event));
    $user = current_user();
    if ($user === null || (int) $user['id'] !== $token['user']) {
        throw new InvalidArgumentException('Sign in to upload');
    }
    $slug = require_collection($token['collection']);
    $meta = tus_meta($upload);
    $sealedUser = tus_meta_string($meta, 'user');
    $sealedCollection = tus_meta_string($meta, 'collection');
    if ($sealedUser !== '') {
        if ($sealedUser !== (string) $user['id'] || $sealedCollection !== $slug) {
            throw new InvalidArgumentException('That upload belongs to another collection');
        }
    } elseif ($sealedCollection !== '' && strcasecmp($sealedCollection, $slug) !== 0) {
        throw new InvalidArgumentException('That upload belongs to another collection');
    }
    $relative = tus_meta_string($meta, 'relativePath');
    if ($relative === '') {
        $relative = tus_meta_string($meta, 'filename');
    }
    if ($relative === '') {
        $relative = tus_meta_string($meta, 'name');
    }
    return [
        'collection' => $slug,
        'relative' => tus_relative($relative),
        'user' => (int) $user['id'],
    ];
}

/** @param array<string,mixed> $upload */
function tus_upload_size(array $upload): int
{
    if (!empty($upload['SizeIsDeferred']) || !empty($upload['IsPartial']) || !empty($upload['IsFinal'])) {
        throw new InvalidArgumentException('That upload is not allowed');
    }
    $size = $upload['Size'] ?? null;
    if (!is_int($size) || $size < 1) {
        throw new InvalidArgumentException('The upload size is required');
    }
    if ($size > tus_max_bytes()) {
        throw new InvalidArgumentException('File exceeds configured size limit');
    }
    return $size;
}

/**
 * @param array<string,mixed> $event
 * @param array<string,mixed> $upload
 */
function tus_pre_create(array $event, array $upload): never
{
    $granted = tus_authorize($event, $upload);
    tus_upload_size($upload);
    tus_hook_send(200, [
        'ChangeFileInfo' => [
            'MetaData' => [
                'collection' => $granted['collection'],
                'relativePath' => $granted['relative'],
                'filename' => basename($granted['relative']),
                'user' => (string) $granted['user'],
            ],
        ],
    ]);
}

/**
 * @param array<string,mixed> $event
 * @param array<string,mixed> $upload
 */
function tus_pre_finish(array $event, array $upload): never
{
    $granted = tus_authorize($event, $upload);
    tus_with_lock(static function () use ($upload, $granted): void {
        $paths = tus_storage_paths($upload);
        tus_write_ready($paths['info'], $granted['collection'], $granted['relative']);
        tus_publish_unlocked($paths['data'], $paths['info']);
    });
    tus_hook_send(200, []);
}

/** @param array<string,mixed> $upload */
function tus_post_finish(array $upload): void
{
    tus_with_lock(static function () use ($upload): void {
        $paths = tus_storage_paths($upload);
        tus_publish_unlocked($paths['data'], $paths['info']);
    });
}

/**
 * @param array<string,mixed> $event
 * @param array<string,mixed> $upload
 */
function tus_pre_terminate(array $event, array $upload): void
{
    tus_authorize($event, $upload);
}

/** @param array<string,mixed> $upload
 *  @return array{data:string,info:string}
 */
function tus_storage_paths(array $upload): array
{
    $storage = $upload['Storage'] ?? null;
    if (!is_array($storage)) {
        throw new RuntimeException('Upload storage is missing');
    }
    $data = $storage['Path'] ?? '';
    $info = $storage['InfoPath'] ?? '';
    if (!is_string($data) || $data === '' || !is_string($info) || $info === '') {
        throw new RuntimeException('Upload storage is missing');
    }
    return ['data' => $data, 'info' => $info];
}

function tus_ready_path(string $infoPath): string
{
    return dirname($infoPath) . '/' . basename($infoPath, '.info') . '.ready';
}

function tus_write_ready(string $infoPath, string $collection, string $relative): void
{
    $staging = tus_ensure_staging();
    $infoReal = realpath($infoPath);
    if ($infoReal === false || is_link($infoPath) || !tus_path_inside($infoReal, $staging) || !str_ends_with($infoReal, '.info')) {
        throw new RuntimeException('Upload info is outside staging');
    }
    $ready = tus_ready_path($infoReal);
    if (!tus_path_inside($ready, $staging) || str_contains(basename($ready), '/')) {
        throw new RuntimeException('Upload info is outside staging');
    }
    $payload = json_encode(['collection' => $collection, 'relative' => $relative], JSON_UNESCAPED_SLASHES);
    if (!is_string($payload) || file_put_contents($ready, $payload, LOCK_EX) === false) {
        throw new RuntimeException('Could not record the finished upload');
    }
    @chmod($ready, 0644);
}

function tus_path_inside(string $path, string $root): bool
{
    return $path === $root || str_starts_with($path, $root . '/');
}

/**
 * @template T
 * @param callable():T $fn
 * @return T
 */
function tus_with_lock(callable $fn): mixed
{
    $dir = dirname(pathof('lock_file'));
    if ($dir === '' || $dir === '.') {
        throw new RuntimeException('Lock file path is missing');
    }
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the lock directory');
    }
    $handle = fopen($dir . '/tus-publish.lock', 'c');
    if ($handle === false) {
        throw new RuntimeException('Could not lock uploads');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Could not lock uploads');
        }
        return $fn();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function tus_publish_unlocked(string $dataPath, string $infoPath): string
{
    $staging = tus_ensure_staging();
    $infoReal = realpath($infoPath);
    if ($infoReal === false || is_link($infoPath) || !tus_path_inside($infoReal, $staging) || !str_ends_with($infoReal, '.info')) {
        throw new RuntimeException('Upload info is outside staging');
    }
    $parsed = json_decode((string) file_get_contents($infoReal), true);
    if (!is_array($parsed)) {
        throw new RuntimeException('Upload info could not be read');
    }
    $meta = tus_meta($parsed);
    $collection = tus_meta_string($meta, 'collection');
    $relative = tus_relative(tus_meta_string($meta, 'relativePath'));
    $row = collection_by_slug($collection);
    if ($row === null) {
        throw new InvalidArgumentException('Unknown collection');
    }
    $ready = tus_ready_path($infoReal);
    $readyReal = realpath($ready);
    $readyOk = $readyReal !== false && !is_link($ready) && $readyReal === $ready && tus_path_inside($readyReal, $staging);
    $sourceReal = realpath($dataPath);
    $dir = ensure_collection_dir((string) $row['slug']);
    $dest = $dir . '/' . $relative;
    if ($sourceReal === false) {
        if (is_file($dest)) {
            if ($readyOk) {
                @unlink($ready);
            }
            return 'already';
        }
        throw new RuntimeException('Upload file is missing');
    }
    if (!$readyOk) {
        throw new RuntimeException('Upload was not authorized');
    }
    $readyText = json_decode((string) file_get_contents($ready), true);
    $readyCollection = is_array($readyText) ? tus_meta_string($readyText, 'collection') : '';
    $readyRelative = is_array($readyText) ? tus_meta_string($readyText, 'relative') : '';
    if ($readyCollection !== (string) $row['slug'] || $readyRelative !== $relative) {
        throw new RuntimeException('Upload was not authorized');
    }
    $result = tus_move_into($staging, $dir, $relative, $sourceReal);
    @unlink($ready);
    return $result;
}

function tus_move_into(string $stagingRoot, string $collectionRoot, string $relative, string $source): string
{
    $relative = tus_relative($relative);
    $staging = realpath($stagingRoot);
    $root = realpath($collectionRoot);
    if ($staging === false || $root === false) {
        throw new RuntimeException('Upload folders are missing');
    }
    if (is_link($source)) {
        throw new RuntimeException('Upload is outside staging');
    }
    $sourceReal = realpath($source);
    if ($sourceReal === false) {
        $dest = $root . '/' . $relative;
        if (is_file($dest) && !is_link($dest)) {
            return 'already';
        }
        throw new RuntimeException('Upload file is missing');
    }
    if (!tus_path_inside($sourceReal, $staging) || $sourceReal === $staging) {
        throw new RuntimeException('Upload is outside staging');
    }
    $dest = $root . '/' . $relative;
    $parent = dirname($dest);
    if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
        throw new RuntimeException('Could not create the collection directory');
    }
    $parentReal = realpath($parent);
    if ($parentReal === false || is_link($parent) || !tus_path_inside($parentReal, $root)) {
        throw new RuntimeException('Refusing to write outside the collection');
    }
    // dirname($root/Chapter/clip.mp4) is the Chapter directory, so the file
    // name is the last segment and the folders above it were created with it.
    $dest = $parentReal . '/' . basename($relative);
    if (is_link($dest)) {
        throw new RuntimeException('Refusing to write outside the collection');
    }
    $sourceStat = stat($sourceReal);
    $parentStat = stat($parentReal);
    if ($sourceStat !== false && $parentStat !== false && $sourceStat['dev'] === $parentStat['dev']) {
        if (!rename($sourceReal, $dest)) {
            throw new RuntimeException('Could not store the collection file');
        }
    } else {
        $partial = $parentReal . '/.' . bin2hex(random_bytes(8)) . '.partial';
        if (!copy($sourceReal, $partial)) {
            @unlink($partial);
            throw new RuntimeException('Could not store the collection file');
        }
        if (!rename($partial, $dest)) {
            @unlink($partial);
            throw new RuntimeException('Could not store the collection file');
        }
        @unlink($sourceReal);
    }
    @chmod($dest, 0644);
    $stored = realpath($dest);
    if ($stored === false || is_link($dest) || !tus_path_inside($stored, $root)) {
        throw new RuntimeException('Refusing to write outside the collection');
    }
    return 'stored';
}

/** @return array{published:int,removed:int} */
function tus_recover(): array
{
    return tus_with_lock(static function (): array {
        $staging = tus_ensure_staging();
        $cutoff = time() - tus_partial_hours() * 3600;
        $published = 0;
        $removed = 0;
        $handle = opendir($staging);
        if ($handle === false) {
            throw new RuntimeException('Could not read upload staging');
        }
        $names = [];
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..' || !str_ends_with($name, '.info')) {
                continue;
            }
            $names[] = $name;
        }
        closedir($handle);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $info = $staging . '/' . $name;
            if (is_link($info) || !is_file($info)) {
                continue;
            }
            try {
                $parsed = json_decode((string) file_get_contents($info), true);
                $complete = is_array($parsed) && tus_info_complete($parsed);
                $ready = tus_ready_path($info);
                $readyOk = is_file($ready) && !is_link($ready);
                $mtime = filemtime($info);
                $old = $mtime !== false && $mtime < $cutoff;
                if ($complete && $readyOk) {
                    $data = tus_info_data_path($parsed, $staging, $info);
                    if ($data === '') {
                        continue;
                    }
                    tus_publish_unlocked($data, $info);
                    $published++;
                    continue;
                }
                if ($old) {
                    tus_remove_staged($info, $staging);
                    $removed++;
                }
            } catch (Throwable $error) {
                error_log('tus recover: ' . $error->getMessage());
            }
        }
        return ['published' => $published, 'removed' => $removed];
    });
}

/** @param array<string,mixed> $info */
function tus_info_complete(array $info): bool
{
    if (!empty($info['SizeIsDeferred'])) {
        return false;
    }
    $size = $info['Size'] ?? null;
    $offset = $info['Offset'] ?? null;
    return is_int($size) && is_int($offset) && $size > 0 && $offset >= $size;
}

/** @param array<string,mixed> $info */
function tus_info_data_path(array $info, string $staging, string $infoPath): string
{
    $storage = $info['Storage'] ?? null;
    $path = is_array($storage) && is_string($storage['Path'] ?? null) ? $storage['Path'] : substr($infoPath, 0, -strlen('.info'));
    if (is_link($path)) {
        return '';
    }
    $real = realpath($path);
    if ($real === false) {
        // The bytes were already moved. Publishing still needs the original path
        // so the missing-source case can see the collection file.
        return $path;
    }
    if (!tus_path_inside($real, $staging)) {
        return '';
    }
    return $real;
}

function tus_remove_staged(string $info, string $staging): void
{
    $parsed = json_decode((string) file_get_contents($info), true);
    if (is_array($parsed)) {
        $data = tus_info_data_path($parsed, $staging, $info);
        if ($data !== '' && is_file($data) && !is_link($data) && tus_path_inside((string) realpath($data), $staging)) {
            @unlink($data);
        }
    }
    $ready = tus_ready_path($info);
    if (is_file($ready) && !is_link($ready)) {
        @unlink($ready);
    }
    if (!is_link($info)) {
        @unlink($info);
    }
}
