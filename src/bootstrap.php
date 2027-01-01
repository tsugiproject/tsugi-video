<?php
declare(strict_types=1);

// Shared helpers for the dashboard, API, player, and CLI worker.

function cfg(): array
{
    static $config = null;
    if ($config === null) {
        $path = dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('Missing config.php; copy config.example.php');
        }
        $config = require $path;
        if (isset($GLOBALS['video_test_paths']) && is_array($GLOBALS['video_test_paths'])) {
            foreach ($GLOBALS['video_test_paths'] as $name => $value) {
                if (is_string($name) && (is_string($value) || $value === null)) {
                    $config['paths'][$name] = $value;
                }
            }
        }
    }
    return $config;
}

function pathof(string $key): string
{
    return (string) (cfg()['paths'][$key] ?? '');
}

// Public playback host, then the optional management host. Both serve this app.
function configured_base_urls(): array
{
    $urls = [];
    foreach (['base_url', 'manage_url'] as $key) {
        $value = cfg()[$key] ?? '';
        if (!is_string($value) || trim($value) === '') {
            continue;
        }
        $urls[] = rtrim($value, '/');
    }
    return array_values(array_unique($urls));
}

function public_base_url(): string
{
    return rtrim((string) cfg()['base_url'], '/');
}

// Host, with a non-default port, for comparing a request to a configured base URL.
function url_host(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['host'])) {
        return '';
    }
    $host = strtolower((string) $parts['host']);
    $port = $parts['port'] ?? null;
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $default = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : null);
    if ($port !== null && $port !== $default) {
        $host .= ':' . $port;
    }
    return $host;
}

function request_host(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return '';
    }
    $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
    if ($scheme === '' && (($_SERVER['HTTPS'] ?? '') === 'on' || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443')) {
        $scheme = 'https';
    }
    $default = $scheme === 'https' ? ':443' : ($scheme === 'http' ? ':80' : '');
    if ($default !== '' && str_ends_with($host, $default)) {
        $host = substr($host, 0, -strlen($default));
    }
    return $host;
}

// The configured base that matches this request, or the public one from CLI.
function request_base_url(): string
{
    $host = request_host();
    if ($host !== '') {
        foreach (configured_base_urls() as $url) {
            if ($host === url_host($url)) {
                return $url;
            }
        }
    }
    return public_base_url();
}

// The management host when it is configured and not the same as the public host.
function separate_manage_url(): ?string
{
    $manage = cfg()['manage_url'] ?? '';
    if (!is_string($manage) || trim($manage) === '') {
        return null;
    }
    $manageUrl = rtrim($manage, '/');
    $publicUrl = public_base_url();
    if (strcasecmp($manageUrl, $publicUrl) === 0 || url_host($manageUrl) === url_host($publicUrl)) {
        return null;
    }
    return $manageUrl;
}

function api_base_url(): string
{
    return separate_manage_url() ?? public_base_url();
}

// True when this request is the cached public host and manage_url is a different host.
function public_host_is_limited(): bool
{
    if (separate_manage_url() === null) {
        return false;
    }
    $host = request_host();
    return $host !== '' && $host === url_host(public_base_url());
}

// URL path of this install, e.g. "/tsugi-video" under MAMP or "" at the vhost root.
function base_path(): string
{
    $path = parse_url(request_base_url(), PHP_URL_PATH);
    return rtrim(is_string($path) ? $path : '', '/');
}

function url_path(string $path): string
{
    return base_path() . '/' . ltrim($path, '/');
}

// Favicon set. Paths go through url_path so a subdirectory install still finds them.
// Manifest icon paths stay relative to site.webmanifest.
// Ubuntu Apache aliases /icons/ to /usr/share/apache2/icons/, so these live under /assets/icons/.
function favicon_tags(): void
{
    $href = static fn (string $path): string => e(url_path($path));
    $lines = [
        '<link rel="icon" href="' . $href('/favicon.ico') . '" sizes="16x16 32x32 48x48 64x64 256x256">',
        '<link rel="icon" type="image/png" sizes="16x16" href="' . $href('/assets/icons/favicon-16.png') . '">',
        '<link rel="icon" type="image/png" sizes="32x32" href="' . $href('/assets/icons/favicon-32.png') . '">',
        '<link rel="icon" type="image/png" sizes="48x48" href="' . $href('/assets/icons/favicon-48.png') . '">',
        '<link rel="icon" type="image/svg+xml" sizes="any" href="' . $href('/assets/icons/favicon.svg') . '">',
        '<link rel="apple-touch-icon" sizes="152x152" href="' . $href('/assets/icons/apple-touch-icon-152.png') . '">',
        '<link rel="apple-touch-icon" sizes="167x167" href="' . $href('/assets/icons/apple-touch-icon-167.png') . '">',
        '<link rel="apple-touch-icon" sizes="180x180" href="' . $href('/apple-touch-icon.png') . '">',
        '<link rel="mask-icon" href="' . $href('/assets/icons/safari-pinned-tab.svg') . '" color="#002e79">',
        '<link rel="manifest" href="' . $href('/site.webmanifest') . '">',
        '<meta name="theme-color" content="#002e79">',
        '<meta name="application-name" content="Tsugi Video">',
        '<meta name="apple-mobile-web-app-title" content="Tsugi Video">',
    ];
    echo "\n    " . implode("\n    ", $lines) . "\n";
}

// A collection named on a link back to the dashboard. Anything else is dropped.
function dashboard_return_collection(string $slug): string
{
    $slug = trim($slug);
    if ($slug === '') {
        return '';
    }
    try {
        $row = collection_by_slug($slug);
    } catch (InvalidArgumentException) {
        return '';
    }
    if (!$row || !collection_is_visible((string) $row['slug'])) {
        return '';
    }
    return (string) $row['slug'];
}

// Each dashboard tab is its own page. An empty tab is Library, the page `/` opens.
function dashboard_href(string $tab, string $collection): string
{
    $pages = [
        '' => 'library.php',
        'library' => 'library.php',
        'upload' => 'upload.php',
        'files' => 'files.php',
        'jobs' => 'jobs.php',
        'logs' => 'logs.php',
        'server' => 'server.php',
        'people' => 'people.php',
        'migrate' => 'migrate.php',
    ];
    $path = '/' . ($pages[$tab] ?? 'library.php');
    if ($collection !== '') {
        $path .= '?' . http_build_query(['collection' => $collection], '', '&', PHP_QUERY_RFC3986);
    }
    return url_path($path);
}

function public_url(string $path): string
{
    return public_base_url() . '/' . ltrim($path, '/');
}

// Request path with the install prefix and an internal /public rewrite removed.
function request_path(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $base = base_path();
    if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
        $path = substr($path, strlen($base)) ?: '/';
    }
    if (str_starts_with($path, '/public/')) {
        $path = substr($path, 7) ?: '/';
    }
    return $path;
}

// Refuse to read or publish media unless storage is on a real mounted volume.
// macOS recreates a missing USB mountpoint as a normal directory on the boot disk.
function require_required_mount(): void
{
    $required = cfg()['paths']['required_mount'] ?? null;
    if ($required === null || $required === '') {
        return;
    }

    $mount = realpath((string) $required);
    if ($mount === false || !is_dir($mount)) {
        throw new RuntimeException('Required media mount is missing: ' . $required);
    }

    $parent = dirname($mount);
    $mountStat = stat($mount);
    $parentStat = stat($parent);
    if (!$mountStat || !$parentStat || $mountStat['dev'] === $parentStat['dev']) {
        throw new RuntimeException('Media mount is not mounted: ' . $required);
    }
}

function require_media_mount(): void
{
    require_required_mount();

    $required = cfg()['paths']['required_mount'] ?? null;
    if ($required === null || $required === '') {
        return;
    }

    $mount = realpath((string) $required);
    if ($mount === false) {
        throw new RuntimeException('Required media mount is missing: ' . $required);
    }

    $storagePath = pathof('storage');
    $storage = $storagePath === '' ? false : realpath($storagePath);
    if ($storage === false) {
        throw new RuntimeException('Storage directory is missing: ' . $storagePath);
    }
    $insideMount = $storage === $mount || str_starts_with($storage, rtrim($mount, '/') . '/');
    if (!$insideMount) {
        throw new RuntimeException('Storage directory must be inside required mount: ' . $required);
    }

    // Uploads may live on another disk. That disk has to be a real mount too,
    // or a missing volume is created on the boot disk and then filled.
    $collections = pathof('collections');
    if ($collections !== '') {
        require_mounted_tree($collections, 'Collection directory');
    }
    $staging = tus_settings()['staging'];
    if ($staging !== '') {
        require_mounted_tree($staging, 'Upload staging');
    }
}

// Refuse a path that sits on the root disk. A subdirectory of a mount is fine.
// A missing leaf is fine when a parent is already a mount.
function require_mounted_tree(string $path, string $label): void
{
    $path = rtrim($path, '/');
    if ($path === '') {
        throw new RuntimeException($label . ' is missing');
    }
    $probe = $path;
    while (!file_exists($probe)) {
        $parent = dirname($probe);
        if ($parent === $probe) {
            throw new RuntimeException($label . ' is missing: ' . $path);
        }
        $probe = $parent;
    }
    $real = realpath($probe);
    if ($real === false || !is_dir($real)) {
        throw new RuntimeException($label . ' is missing: ' . $path);
    }
    $stat = stat($real);
    if (!$stat) {
        throw new RuntimeException($label . ' is missing: ' . $path);
    }
    $current = $real;
    while (dirname($current) !== $current) {
        $parent = dirname($current);
        $parentStat = stat($parent);
        if ($parentStat && $parentStat['dev'] !== $stat['dev']) {
            return;
        }
        $current = $parent;
    }
    throw new RuntimeException($label . ' is not mounted: ' . $path);
}

function mysql_config(): array
{
    // Tests point this at their own database before the first connection.
    $override = $GLOBALS['video_mysql'] ?? null;
    $mysql = is_array($override) ? $override : (cfg()['mysql'] ?? null);
    if (!is_array($mysql) || !is_string($mysql['dsn'] ?? null) || trim($mysql['dsn']) === '' || !isset($mysql['user'], $mysql['password'])) {
        throw new RuntimeException(is_array($override) ? 'Missing mysql config for the test database' : 'Missing mysql config in config.php');
    }
    return $mysql;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (!extension_loaded('pdo_mysql')) {
            throw new RuntimeException('PHP pdo_mysql extension required');
        }
        $mysql = mysql_config();
        $pdo = new PDO((string) $mysql['dsn'], (string) $mysql['user'], (string) $mysql['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    static $schema = false;
    // The Migrate page sets this so looking at an older database does not
    // create tables or add columns. Ordinary requests still apply the schema.
    if (!$schema && empty($GLOBALS['video_skip_schema'])) {
        apply_schema($pdo);
        ensure_job_columns($pdo);
        ensure_placement_columns($pdo);
        ensure_collection_admins($pdo);
        $schema = true;
    }
    return $pdo;
}

function init_db(): void
{
    apply_schema(db());
}

function apply_schema(PDO $pdo): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
    if (!is_string($sql)) {
        throw new RuntimeException('Missing sql/schema.sql');
    }
    $lines = [];
    foreach (explode("\n", $sql) as $line) {
        if (str_starts_with(ltrim($line), '--')) {
            continue;
        }
        $lines[] = $line;
    }
    foreach (preg_split('/;\s*(?:\n|$)/', implode("\n", $lines)) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

// CREATE TABLE IF NOT EXISTS does not add columns to a database that already exists.
function ensure_job_columns(PDO $pdo): void
{
    $names = [];
    foreach ($pdo->query('SHOW COLUMNS FROM jobs') as $row) {
        $names[$row['Field']] = true;
    }
    $add = [
        'caption_prompt' => 'ALTER TABLE jobs ADD COLUMN caption_prompt TEXT NULL',
        'caption_replacements' => 'ALTER TABLE jobs ADD COLUMN caption_replacements TEXT NULL',
        'description' => 'ALTER TABLE jobs ADD COLUMN description TEXT NULL',
        'tags' => 'ALTER TABLE jobs ADD COLUMN tags TEXT NULL',
        'views' => 'ALTER TABLE jobs ADD COLUMN views INT NOT NULL DEFAULT 0',
        'last_viewed_at' => 'ALTER TABLE jobs ADD COLUMN last_viewed_at DATETIME NULL',
        'source_bytes' => 'ALTER TABLE jobs ADD COLUMN source_bytes BIGINT NULL',
        'caption_sha256' => 'ALTER TABLE jobs ADD COLUMN caption_sha256 CHAR(64) NULL',
        'captions_update_at' => 'ALTER TABLE jobs ADD COLUMN captions_update_at DATETIME NULL',
    ];
    // owner_collection is not in this list. A new database gets it from
    // sql/schema.sql. An older database gets it from the Migrate page, which
    // is also the only place that fills in historical owners.
    foreach ($add as $name => $statement) {
        if (!isset($names[$name])) {
            $pdo->exec($statement);
        }
    }
}

// A path used as a logical key is longer than the old short codes.
// next_job_id is empty on a database that predates waiting replacements.
function ensure_placement_columns(PDO $pdo): void
{
    $row = $pdo->query("SHOW COLUMNS FROM placements LIKE 'logical_key'")->fetch();
    if (!is_array($row)) {
        return;
    }
    $type = strtolower((string) ($row['Type'] ?? ''));
    if ($type !== 'varchar(255)') {
        $pdo->exec('ALTER TABLE placements MODIFY logical_key VARCHAR(255) NOT NULL');
    }
    $next = $pdo->query("SHOW COLUMNS FROM placements LIKE 'next_job_id'")->fetch();
    if (!is_array($next)) {
        $pdo->exec('ALTER TABLE placements ADD COLUMN next_job_id CHAR(64) NULL AFTER job_id');
    }
    $index = $pdo->query("SHOW INDEX FROM placements WHERE Key_name = 'placements_next_job'")->fetch();
    if (!is_array($index)) {
        $pdo->exec('ALTER TABLE placements ADD KEY placements_next_job (next_job_id)');
    }
    $foreign = $pdo->prepare(
        "SELECT CONSTRAINT_NAME
         FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'placements'
           AND CONSTRAINT_NAME = 'placements_next_job'
           AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    );
    $foreign->execute();
    if (!$foreign->fetch()) {
        $pdo->exec(
            'ALTER TABLE placements
             ADD CONSTRAINT placements_next_job
             FOREIGN KEY (next_job_id) REFERENCES jobs (id) ON DELETE SET NULL'
        );
    }
    $names = [];
    foreach ($pdo->query('SHOW COLUMNS FROM placements') as $column) {
        $names[$column['Field']] = true;
    }
    if (!isset($names['caption_sha256'])) {
        $pdo->exec('ALTER TABLE placements ADD COLUMN caption_sha256 CHAR(64) NULL AFTER next_job_id');
    }
    if (!isset($names['captions_update_at'])) {
        $pdo->exec('ALTER TABLE placements ADD COLUMN captions_update_at DATETIME NULL AFTER caption_sha256');
    }
}

// The owner row is created with the collection. This fills it for collections that
// existed before more than one person could administer one.
function ensure_collection_admins(PDO $pdo): void
{
    $pdo->exec('INSERT IGNORE INTO collection_admins (slug, user_id) SELECT slug, owner_id FROM collections');
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// One line for the dashboard: CPU, operating system, and RAM. macOS and Linux.
function server_summary(): string
{
    if (PHP_OS_FAMILY === 'Darwin') {
        $parts = array_filter([
            format_cpu(sysctl_value('machdep.cpu.brand_string') ?: sysctl_value('hw.model'), (int) (sysctl_value('hw.cpufrequency_max') ?: sysctl_value('hw.cpufrequency'))),
            trim(shell_value('/usr/bin/sw_vers -productName') . ' ' . shell_value('/usr/bin/sw_vers -productVersion')),
            format_ram((int) sysctl_value('hw.memsize')),
        ]);
    } elseif (PHP_OS_FAMILY === 'Linux') {
        $cpuinfo = readable_text('/proc/cpuinfo');
        $maxKhz = (int) readable_text('/sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_max_freq');
        $parts = array_filter([
            format_cpu(linux_cpu_model($cpuinfo), $maxKhz * 1000),
            linux_os_name(readable_text('/etc/os-release')),
            format_ram(linux_ram_bytes(readable_text('/proc/meminfo'))),
        ]);
    } else {
        $parts = [trim(php_uname('s') . ' ' . php_uname('r')), php_uname('m')];
    }
    return $parts === [] ? php_uname('s') : implode(' · ', $parts);
}

function format_cpu(string $brand, int $hertz = 0): string
{
    $brand = preg_replace('/\((?:R|TM)\)/i', '', $brand) ?? $brand;
    $brand = preg_replace('/\s+CPU\b/i', '', $brand) ?? $brand;
    $brand = trim(preg_replace('/\s+/', ' ', $brand) ?? '');
    if ($brand !== '' && !preg_match('/ghz/i', $brand) && $hertz >= 100_000_000) {
        $ghz = rtrim(rtrim(number_format($hertz / 1_000_000_000, 2, '.', ''), '0'), '.');
        $brand .= ' @ ' . $ghz . ' GHz';
    }
    return $brand;
}

function format_ram(int $bytes): string
{
    if ($bytes < 1) {
        return '';
    }
    $gb = $bytes / 1073741824;
    $text = $gb >= 10 ? (string) (int) round($gb) : rtrim(rtrim(number_format($gb, 1, '.', ''), '0'), '.');
    return $text . ' GB';
}

function linux_cpu_model(string $cpuinfo): string
{
    if (preg_match('/^model name\s*:\s*(.+)$/mi', $cpuinfo, $matches)) {
        return trim($matches[1]);
    }
    if (preg_match('/^Hardware\s*:\s*(.+)$/mi', $cpuinfo, $matches)) {
        return trim($matches[1]);
    }
    return '';
}

function linux_os_name(string $release): string
{
    if (preg_match('/^PRETTY_NAME="(.*)"/m', $release, $matches)) {
        return $matches[1];
    }
    return 'Linux';
}

function linux_ram_bytes(string $meminfo): int
{
    if (!preg_match('/^MemTotal:\s+(\d+)\s+kB/mi', $meminfo, $matches)) {
        return 0;
    }
    return (int) $matches[1] * 1024;
}

function sysctl_value(string $key): string
{
    return shell_value('/usr/sbin/sysctl -n ' . escapeshellarg($key));
}

function shell_value(string $command): string
{
    if (!function_exists('shell_exec')) {
        return '';
    }
    $output = shell_exec($command . ' 2>/dev/null');
    return trim((string) $output);
}

function readable_text(string $path): string
{
    if (!is_readable($path)) {
        return '';
    }
    $text = file_get_contents($path);
    return is_string($text) ? $text : '';
}

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $error, int $code = 400): never
{
    json_out(['error' => $error], $code);
}

function redirect_to_url(): ?string
{
    $value = cfg()['redirect_to'] ?? null;
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if ($value === '' || preg_match('/[\r\n]/', $value) || preg_match('#\Ahttps?://#i', $value) !== 1) {
        return null;
    }
    return $value;
}

// The one write the public host accepts. Crawlers follow GET links, so a play is counted with POST.
function public_request_is_view(): bool
{
    return preg_match('~^/watch/[a-f0-9]{64}/view$~', request_path()) === 1;
}

function public_request_is_playback(): bool
{
    $path = request_path();
    if (preg_match('~^/(?:watch|embed|media|captions)(?:/|$)~', $path) === 1) {
        return true;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    return $script === 'player.php' || str_ends_with($script, '/player.php')
        || $script === 'media.php' || str_ends_with($script, '/media.php')
        || $script === 'placement-captions.php' || str_ends_with($script, '/placement-captions.php')
        || $script === 'playlist.php' || str_ends_with($script, '/playlist.php')
        || $script === 'catalog.php' || str_ends_with($script, '/catalog.php');
}

// A disallowed public-host URL redirects when redirect_to is set. Otherwise it says the server is read-only.
function refuse_public_host(): never
{
    $target = redirect_to_url();
    if ($target !== null) {
        header('Cache-Control: no-store');
        header('Location: ' . $target, true, 302);
        exit;
    }
    fail_page('This is a read-only video server.', 403);
}

function fail_page(string $error, int $code): never
{
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_contains($accept, 'text/html')) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Video Server</title><p>' . e($error) . '</p></html>';
        exit;
    }
    fail($error, $code);
}

// Playback is cached on the public host. The player page and its media stay on that host.
// CLI has no request host, so the worker and the tests do not read config for this.
function redirect_playback_to_public_host(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $manage = separate_manage_url();
    if ($manage === null || request_host() !== url_host($manage)) {
        return;
    }
    $path = request_path();
    if (preg_match('~^/(?:watch|embed)(?:/|$)~', $path) !== 1) {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $isPlayer = $script === 'player.php' || str_ends_with($script, '/player.php');
        $isPlaylist = $script === 'playlist.php' || str_ends_with($script, '/playlist.php');
        $isCatalog = $script === 'catalog.php' || str_ends_with($script, '/catalog.php');
        if (!$isPlayer && !$isPlaylist && !$isCatalog) {
            return;
        }
        $collection = (string) ($_GET['collection'] ?? '');
        if ($isCatalog) {
            if ($collection === '') {
                return;
            }
            $path = '/watch/' . rawurlencode($collection) . '/catalog.json';
        } elseif ($isPlaylist) {
            if ($collection === '') {
                return;
            }
            $suffix = ($_GET['format'] ?? '') === 'json' ? '.json' : '';
            $path = '/watch/' . rawurlencode($collection) . $suffix;
        } else {
            $prefix = ($_GET['embed'] ?? '') === '1' ? '/embed/' : '/watch/';
            $key = (string) ($_GET['key'] ?? '');
            $id = (string) ($_GET['id'] ?? '');
            if ($collection !== '' && $key !== '') {
                $path = $prefix . rawurlencode($collection) . '/' . rawurlencode($key);
            } elseif (is_content_id($id)) {
                $path = $prefix . $id;
            } else {
                return;
            }
        }
    }
    $params = $_GET;
    unset($params['id'], $params['embed'], $params['collection'], $params['key'], $params['format']);
    $query = http_build_query($params);
    header('Cache-Control: no-store');
    header('Location: ' . public_base_url() . $path . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}

// The cached host serves watch and embed pages. Other URLs are refused without naming the management host.
function enforce_public_host_limits(): void
{
    if (PHP_SAPI === 'cli' || separate_manage_url() === null || !public_host_is_limited()) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (public_request_is_view() && $method === 'POST') {
        return;
    }
    if (public_request_is_playback() && in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    refuse_public_host();
}

// MAMP's mod_fastcgi does not fill PHP_AUTH_*. The header survives as
// HTTP_AUTHORIZATION or REDIRECT_HTTP_AUTHORIZATION after an internal rewrite.
function authorization_header(): string
{
    foreach ($_SERVER as $key => $value) {
        if (!is_string($value) || $value === '') {
            continue;
        }
        if ($key === 'Authorization' || preg_match('/^(?:REDIRECT_)*HTTP_AUTHORIZATION$/', $key)) {
            return $value;
        }
    }
    return '';
}

function bearer_token(): string
{
    $header = authorization_header();
    if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches)) {
        return $matches[1];
    }
    return '';
}

function basic_credentials(): array
{
    if (public_host_is_limited()) {
        return [null, null];
    }
    $user = $_SERVER['PHP_AUTH_USER'] ?? null;
    $password = $_SERVER['PHP_AUTH_PW'] ?? null;
    if (($user === null || $password === null) && preg_match('/^Basic\s+(\S+)$/i', authorization_header(), $matches)) {
        $decoded = base64_decode($matches[1], true);
        if ($decoded !== false && str_contains($decoded, ':')) {
            [$user, $password] = explode(':', $decoded, 2);
        }
    }
    return [$user, $password];
}

function request_is_api(): bool
{
    $path = request_path();
    return $path === '/api' || str_starts_with($path, '/api/');
}

// Pages use a session. API routes also accept the bearer token, or Basic auth, as the operator.
function admin_auth(): void
{
    $conf = cfg();
    if (request_is_api()) {
        $bearer = bearer_token();
        $bearerOk = $bearer !== '' && hash_equals((string) $conf['api_token'], $bearer);
        if ($bearerOk) {
            if (str_starts_with((string) $conf['api_token'], 'CHANGE_ME')) {
                fail('Change default credentials in config.php', 503);
            }
            $GLOBALS['video_operator'] = true;
            return;
        }
        [$user, $password] = basic_credentials();
        $basicOk = $user !== null && $password !== null
            && hash_equals((string) $conf['admin_user'], (string) $user)
            && hash_equals((string) $conf['admin_password'], (string) $password);
        if ($basicOk) {
            if (str_starts_with((string) $conf['admin_password'], 'CHANGE_ME')) {
                fail('Change default credentials in config.php', 503);
            }
            $GLOBALS['video_operator'] = true;
            return;
        }
    }

    if (current_user() !== null) {
        return;
    }
    if (request_is_api()) {
        fail('Authentication required', 401);
    }
    $next = request_path();
    header('Location: ' . url_path('/login.php') . '?next=' . rawurlencode($next));
    exit;
}

function actor_is_operator(): bool
{
    return !empty($GLOBALS['video_operator']);
}

// Configured superuser emails, and the API operator, can approve collections.
function actor_is_super(): bool
{
    if (actor_is_operator()) {
        return true;
    }
    $user = current_user();
    return $user !== null && (int) $user['is_super'] === 1;
}

function start_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (($_SERVER['HTTPS'] ?? '') === 'on') || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_name('video_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path() === '' ? '/' : base_path(),
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function form_csrf(): string
{
    start_session();
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function form_csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? '';
    return is_string($sent) && hash_equals(form_csrf(), $sent);
}

function safe_next(string $next): string
{
    if (!preg_match('#\A/[A-Za-z0-9_./?=&%-]*\z#', $next) || str_starts_with($next, '//') || str_starts_with($next, '/login.php')) {
        return url_path('/');
    }
    return url_path($next);
}

function dev_login_enabled(): bool
{
    return trim((string) (cfg()['google_client_id'] ?? '')) === '';
}

function google_login_enabled(): bool
{
    $id = trim((string) (cfg()['google_client_id'] ?? ''));
    $secret = trim((string) (cfg()['google_client_secret'] ?? ''));
    return $id !== '' && $secret !== '';
}

function google_redirect_uri(): string
{
    return request_base_url() . '/login.php';
}

function email_is_super(string $email): bool
{
    $email = strtolower(trim($email));
    foreach (cfg()['super_users'] ?? [] as $allowed) {
        if (is_string($allowed) && strtolower(trim($allowed)) === $email) {
            return true;
        }
    }
    return false;
}

function current_user(): ?array
{
    start_session();
    $id = $_SESSION['user_id'] ?? null;
    if (is_string($id) && ctype_digit($id)) {
        $id = (int) $id;
    }
    if (!is_int($id) || $id < 1) {
        return null;
    }
    static $cachedId = null;
    static $cached = null;
    if ($cachedId === $id) {
        return $cached;
    }
    $statement = db()->prepare('SELECT * FROM users WHERE id=?');
    $statement->execute([$id]);
    $user = $statement->fetch() ?: null;
    $cachedId = $id;
    $cached = $user;
    return $user;
}

// Remember this Google account. is_super follows the config list on every login.
function login_user(string $sub, string $email, string $name): array
{
    $sub = trim($sub);
    $email = strtolower(trim($email));
    $name = trim($name);
    if ($sub === '' || $email === '' || !str_contains($email, '@')) {
        throw new InvalidArgumentException('Google account did not include an email');
    }
    $super = email_is_super($email) ? 1 : 0;
    $statement = db()->prepare('INSERT INTO users (google_sub, email, name, is_super) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE email=VALUES(email), name=VALUES(name), is_super=VALUES(is_super)');
    $statement->execute([$sub, $email, $name, $super]);
    $statement = db()->prepare('SELECT * FROM users WHERE google_sub=?');
    $statement->execute([$sub]);
    $user = $statement->fetch();
    if (!$user) {
        throw new RuntimeException('Could not store the signed-in user');
    }
    if (PHP_SAPI !== 'cli') {
        start_session();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
    }
    return $user;
}

function account_nav(): string
{
    $user = current_user();
    if ($user) {
        $html = e((string) $user['email']);
        $html .= ' · <a href="' . e(url_path('/apply.php')) . '">Apply for a Collection</a>';
        $html .= ' · <a href="' . e(url_path('/logout.php')) . '">Sign out</a>';
        return $html;
    }
    if (actor_is_operator()) {
        return 'Operator · <a href="' . e(url_path('/login.php')) . '">Sign in</a>';
    }
    return '<a href="' . e(url_path('/login.php')) . '">Sign in</a>';
}

function collection_by_slug(string $slug): ?array
{
    $statement = db()->prepare('SELECT * FROM collections WHERE slug=?');
    $statement->execute([placement_token($slug)]);
    $row = $statement->fetch();
    return $row ?: null;
}

function user_collections(int $userId): array
{
    $statement = db()->prepare('SELECT c.* FROM collections c JOIN collection_admins a ON a.slug = c.slug AND a.user_id = ? ORDER BY c.slug');
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function user_administers_collection(int $userId, string $slug): bool
{
    $statement = db()->prepare('SELECT 1 FROM collection_admins WHERE slug=? AND user_id=?');
    $statement->execute([$slug, $userId]);
    return $statement->fetchColumn() !== false;
}

/**
 * @return list<array{user_id: int|string, email: string, name: string}>
 */
function collection_admins(string $slug): array
{
    $statement = db()->prepare('SELECT a.user_id, u.email, u.name FROM collection_admins a JOIN users u ON u.id = a.user_id WHERE a.slug=? ORDER BY u.email');
    $statement->execute([$slug]);
    $admins = [];
    foreach ($statement->fetchAll() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $userId = $row['user_id'] ?? null;
        if (!is_int($userId) && !is_string($userId)) {
            continue;
        }
        $admins[] = [
            'user_id' => $userId,
            'email' => (string) ($row['email'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
        ];
    }
    return $admins;
}

/**
 * @return list<array{slug: string, owner_id: int|string, created_at: string, admins: list<array{user_id: int|string, email: string, name: string}>}>
 */
function collections_with_admins(): array
{
    $collections = [];
    foreach (db()->query('SELECT slug, owner_id, created_at FROM collections ORDER BY slug') as $row) {
        if (!is_array($row)) {
            continue;
        }
        $slug = (string) ($row['slug'] ?? '');
        $ownerId = $row['owner_id'] ?? null;
        if ($slug === '' || (!is_int($ownerId) && !is_string($ownerId))) {
            continue;
        }
        $collections[$slug] = [
            'slug' => $slug,
            'owner_id' => $ownerId,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'admins' => [],
        ];
    }
    if ($collections === []) {
        return [];
    }
    foreach (collection_admins_all() as $admin) {
        $slug = $admin['slug'];
        if (isset($collections[$slug])) {
            $collections[$slug]['admins'][] = [
                'user_id' => $admin['user_id'],
                'email' => $admin['email'],
                'name' => $admin['name'],
            ];
        }
    }
    return array_values($collections);
}

/**
 * @return list<array{slug: string, user_id: int|string, email: string, name: string}>
 */
function collection_admins_all(): array
{
    $statement = db()->query('SELECT a.slug, a.user_id, u.email, u.name FROM collection_admins a JOIN users u ON u.id = a.user_id ORDER BY u.email');
    $admins = [];
    foreach ($statement as $row) {
        if (!is_array($row)) {
            continue;
        }
        $userId = $row['user_id'] ?? null;
        if (!is_string($row['slug'] ?? null) && !is_int($row['slug'] ?? null)) {
            continue;
        }
        if (!is_int($userId) && !is_string($userId)) {
            continue;
        }
        $admins[] = [
            'slug' => (string) $row['slug'],
            'user_id' => $userId,
            'email' => (string) ($row['email'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
        ];
    }
    return $admins;
}

function user_applications(int $userId): array
{
    $statement = db()->prepare('SELECT * FROM applications WHERE user_id=? ORDER BY created_at DESC, id DESC');
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function pending_applications(): array
{
    return db()->query("SELECT a.*, u.email, u.name FROM applications a JOIN users u ON u.id = a.user_id WHERE a.status = 'pending' ORDER BY a.created_at, a.id")->fetchAll();
}

function owned_collections(): array
{
    return db()->query('SELECT c.slug, c.created_at, u.email FROM collections c JOIN users u ON u.id = c.owner_id ORDER BY c.slug')->fetchAll();
}

// Every signed-in person, with every collection they administer and every name still waiting.
// One person can administer more than one collection.
function people_directory(): array
{
    $people = [];
    foreach (db()->query('SELECT id, email, name, is_super FROM users ORDER BY email') as $user) {
        $user['collections'] = [];
        $user['pending'] = [];
        $people[(int) $user['id']] = $user;
    }
    foreach (db()->query('SELECT user_id, slug FROM collection_admins ORDER BY slug') as $row) {
        $id = (int) $row['user_id'];
        if (isset($people[$id])) {
            $people[$id]['collections'][] = (string) $row['slug'];
        }
    }
    $pending = db()->query("SELECT id, user_id, slug, note FROM applications WHERE status = 'pending' ORDER BY created_at, id");
    foreach ($pending as $row) {
        $id = (int) $row['user_id'];
        if (isset($people[$id])) {
            $people[$id]['pending'][] = $row;
        }
    }
    return array_values($people);
}

function request_collection(int $userId, string $slug, string $note): void
{
    $slug = placement_token($slug);
    if (collection_by_slug($slug)) {
        throw new InvalidArgumentException('That collection name is taken');
    }
    $statement = db()->prepare("SELECT id FROM applications WHERE user_id=? AND slug=? AND status='pending'");
    $statement->execute([$userId, $slug]);
    if ($statement->fetch()) {
        throw new InvalidArgumentException('You already asked for that name');
    }
    $note = trim($note);
    $statement = db()->prepare('INSERT INTO applications (user_id, slug, note) VALUES (?,?,?)');
    $statement->execute([$userId, $slug, $note === '' ? null : $note]);
}

// Approve creates the collection and its directory under collections/. Reject only records the decision.
function decide_application(int $id, string $status): void
{
    if (!in_array($status, ['approved', 'rejected'], true)) {
        throw new InvalidArgumentException('Bad decision');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('SELECT * FROM applications WHERE id=? FOR UPDATE');
        $statement->execute([$id]);
        $application = $statement->fetch();
        if (!$application || $application['status'] !== 'pending') {
            throw new InvalidArgumentException('That application is not pending');
        }
        if ($status === 'approved') {
            if (collection_by_slug((string) $application['slug'])) {
                throw new InvalidArgumentException('That collection name is taken');
            }
            try {
                $insert = $pdo->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)');
                $insert->execute([$application['slug'], $application['user_id']]);
                $admin = $pdo->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)');
                $admin->execute([$application['slug'], $application['user_id']]);
            } catch (PDOException $error) {
                if ((string) $error->getCode() === '23000') {
                    throw new InvalidArgumentException('That collection name is taken');
                }
                throw $error;
            }
            ensure_collection_dir((string) $application['slug']);
        }
        $statement = $pdo->prepare('UPDATE applications SET status=?, decided_at=CURRENT_TIMESTAMP WHERE id=?');
        $statement->execute([$status, $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

// Browser and API uploads into a collection have to name one this person administers.
// The operator may use any approved collection.
function require_collection(string $slug): string
{
    $row = collection_by_slug($slug);
    if (!$row) {
        throw new InvalidArgumentException('Unknown collection');
    }
    if (actor_is_super()) {
        return (string) $row['slug'];
    }
    $user = current_user();
    if ($user === null || !user_administers_collection((int) $user['id'], (string) $row['slug'])) {
        throw new InvalidArgumentException('That collection is not yours');
    }
    return (string) $row['slug'];
}

/**
 * @return array{slug: string, owner_id: int|string}
 */
function assert_collection_admin_editor(string $slug): array
{
    $row = collection_by_slug($slug);
    if (!$row) {
        throw new InvalidArgumentException('Unknown collection');
    }
    $ownerId = $row['owner_id'] ?? null;
    $stored = $row['slug'] ?? null;
    if ((!is_int($ownerId) && !is_string($ownerId)) || !is_string($stored)) {
        throw new InvalidArgumentException('Unknown collection');
    }
    if (actor_is_super()) {
        return ['slug' => $stored, 'owner_id' => $ownerId];
    }
    $user = current_user();
    if ($user !== null && user_administers_collection((int) $user['id'], $stored)) {
        return ['slug' => $stored, 'owner_id' => $ownerId];
    }
    throw new InvalidArgumentException('That collection is not yours');
}

// The email has to belong to one account that has signed in.
function add_collection_admin(string $slug, string $email): void
{
    $row = assert_collection_admin_editor($slug);
    $email = strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        throw new InvalidArgumentException('Enter the email they use to sign in');
    }
    $statement = db()->prepare('SELECT id FROM users WHERE email=? ORDER BY id');
    $statement->execute([$email]);
    $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
    if ($ids === []) {
        throw new InvalidArgumentException('That person has not signed in yet');
    }
    if (count($ids) > 1) {
        throw new InvalidArgumentException('More than one account uses that email');
    }
    $userId = (int) $ids[0];
    if (user_administers_collection($userId, (string) $row['slug'])) {
        throw new InvalidArgumentException('They already administer that collection');
    }
    $insert = db()->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)');
    try {
        $insert->execute([$row['slug'], $userId]);
    } catch (PDOException $error) {
        if ((string) $error->getCode() === '23000') {
            throw new InvalidArgumentException('They already administer that collection');
        }
        throw $error;
    }
}

// The approved owner stays. Anyone else can be removed, including by another administrator.
function remove_collection_admin(string $slug, int $userId): void
{
    $row = assert_collection_admin_editor($slug);
    if ($userId < 1) {
        throw new InvalidArgumentException('Unknown person');
    }
    if ((int) $row['owner_id'] === $userId) {
        throw new InvalidArgumentException('The owner stays on the collection');
    }
    if (!user_administers_collection($userId, (string) $row['slug'])) {
        throw new InvalidArgumentException('They do not administer that collection');
    }
    $delete = db()->prepare('DELETE FROM collection_admins WHERE slug=? AND user_id=?');
    $delete->execute([$row['slug'], $userId]);
}

function apply_collection_admin_action(): void
{
    $action = (string) ($_POST['admin_action'] ?? '');
    $slug = (string) ($_POST['slug'] ?? '');
    if ($action === 'add') {
        add_collection_admin($slug, (string) ($_POST['email'] ?? ''));
        return;
    }
    if ($action === 'remove') {
        remove_collection_admin($slug, (int) ($_POST['user_id'] ?? 0));
        return;
    }
    throw new InvalidArgumentException('Bad request');
}

// Null means every collection. A signed-in person gets the slugs they administer.
function visible_collection_slugs(): ?array
{
    if (actor_is_super()) {
        return null;
    }
    $user = current_user();
    if ($user === null) {
        return [];
    }
    $slugs = [];
    foreach (user_collections((int) $user['id']) as $row) {
        $slugs[] = (string) $row['slug'];
    }
    return $slugs;
}

function collection_is_visible(string $slug): bool
{
    $visible = visible_collection_slugs();
    if ($visible === null) {
        return true;
    }
    foreach ($visible as $owned) {
        if (strcasecmp($owned, $slug) === 0) {
            return true;
        }
    }
    return false;
}

// Pre-encoded tenant trees. The worker reads these files. Published HLS is elsewhere.
// paths.collections puts this tree on another disk. Empty keeps it under storage.
function collections_root(): string
{
    $override = pathof('collections');
    if ($override !== '') {
        return rtrim($override, '/');
    }
    return rtrim(pathof('storage'), '/') . '/collections';
}

function path_in_collections(string $path): bool
{
    $real = realpath($path);
    $root = realpath(collections_root());
    if ($real === false || $root === false) {
        return false;
    }
    return $real === $root || str_starts_with($real, $root . '/');
}

// The collection folder that holds this file, when that folder is an approved collection.
function collection_slug_of_path(string $path): ?string
{
    if (!path_in_collections($path)) {
        return null;
    }
    $root = realpath(collections_root());
    $real = realpath($path);
    if ($root === false || $real === false || !str_starts_with($real, $root . '/')) {
        return null;
    }
    $slug = explode('/', substr($real, strlen($root) + 1))[0];
    try {
        $row = collection_by_slug($slug);
    } catch (InvalidArgumentException) {
        return null;
    }
    return $row ? (string) $row['slug'] : null;
}

// week1/intro.mp4 for a file that already lives in that collection. Null when the
// file is still outside the collection and will be copied in.
function collection_relative_of_file(string $path): ?string
{
    $slug = collection_slug_of_path($path);
    if ($slug === null) {
        return null;
    }
    $root = realpath(collections_root());
    $real = realpath($path);
    if ($root === false || $real === false) {
        return null;
    }
    $prefix = $root . '/' . $slug . '/';
    if (!str_starts_with($real, $prefix)) {
        return null;
    }
    return substr($real, strlen($prefix));
}

// Same answer as collection_slug_of_path, read from the stored path. A deleted
// source file still names its collection, so the owner keeps the job page.
function collection_slug_of_stored_path(string $path): ?string
{
    $path = str_replace('\\', '/', $path);
    if ($path === '' || str_contains($path, "\0")) {
        return null;
    }
    $root = realpath(collections_root());
    if ($root === false) {
        return null;
    }
    $root = str_replace('\\', '/', $root);
    if (!str_starts_with($path, $root . '/')) {
        return null;
    }
    $rest = substr($path, strlen($root) + 1);
    if ($rest === '' || str_contains($rest, '/../') || str_starts_with($rest, '../')) {
        return null;
    }
    $slug = explode('/', $rest, 2)[0];
    if ($slug === '' || $slug === '.' || $slug === '..') {
        return null;
    }
    try {
        $row = collection_by_slug($slug);
    } catch (InvalidArgumentException) {
        return null;
    }
    return $row ? (string) $row['slug'] : null;
}

function collections_relative(string $relative): string
{
    $relative = str_replace('\\', '/', trim($relative));
    if (str_starts_with($relative, './')) {
        $relative = substr($relative, 2);
    }
    $relative = ltrim($relative, '/');
    if ($relative === '' || str_contains($relative, "\0")) {
        throw new InvalidArgumentException('Invalid collection path');
    }
    $parts = [];
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.' || $part === '..' || preg_match('/[\x00-\x1f]/', $part)) {
            throw new InvalidArgumentException('Invalid collection path');
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

function ensure_collection_dir(string $slug): string
{
    $slug = placement_token($slug);
    require_media_mount();
    $root = collections_root();
    if (!is_dir($root) && !mkdir($root, 0770, true)) {
        throw new RuntimeException('Could not create collections directory');
    }
    $dir = $root . '/' . $slug;
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
        throw new RuntimeException('Could not create collection directory');
    }
    $real = realpath($dir);
    $base = realpath($root);
    if ($real === false || $base === false || !str_starts_with($real, $base . '/')) {
        throw new RuntimeException('Collection directory is outside storage');
    }
    return $real;
}

// Copy a file into collections/, or return it when it is already the destination.
// A failed write leaves any previous collection file in place.
function place_collection_file(string $source, string $relative): string
{
    require_media_mount();
    $relative = collections_relative($relative);
    $root = collections_root();
    if (!is_dir($root) && !mkdir($root, 0770, true)) {
        throw new RuntimeException('Could not create collections directory');
    }
    $dest = $root . '/' . $relative;
    $parent = dirname($dest);
    if (!is_dir($parent) && !mkdir($parent, 0770, true)) {
        throw new RuntimeException('Could not create collections directory');
    }
    $parentReal = realpath($parent);
    $rootReal = realpath($root);
    if ($parentReal === false || $rootReal === false || ($parentReal !== $rootReal && !str_starts_with($parentReal, $rootReal . '/'))) {
        throw new RuntimeException('Refusing to write outside collections');
    }
    $sourceReal = realpath($source);
    $destReal = realpath($dest);
    if ($sourceReal !== false && $destReal !== false && $sourceReal === $destReal) {
        return $destReal;
    }
    if ($sourceReal === false || !is_file($sourceReal)) {
        throw new RuntimeException('Could not read source file');
    }
    $partial = $dest . '.' . bin2hex(random_bytes(8)) . '.partial';
    if (!copy($sourceReal, $partial)) {
        @unlink($partial);
        throw new RuntimeException('Could not store collection file');
    }
    if (!rename($partial, $dest)) {
        @unlink($partial);
        throw new RuntimeException('Could not store collection file');
    }
    $stored = realpath($dest);
    if ($stored === false || !str_starts_with($stored, $rootReal . '/')) {
        throw new RuntimeException('Refusing to write outside collections');
    }
    return $stored;
}

function same_origin(string $origin, string $expected): bool
{
    $originParts = parse_url($origin);
    $expectedParts = parse_url($expected);
    if (!is_array($originParts) || !is_array($expectedParts)) {
        return false;
    }
    return strcasecmp((string) ($originParts['host'] ?? ''), (string) ($expectedParts['host'] ?? '')) === 0
        && strcasecmp((string) ($originParts['scheme'] ?? ''), (string) ($expectedParts['scheme'] ?? '')) === 0
        && ($originParts['port'] ?? null) === ($expectedParts['port'] ?? null);
}

// Browser Basic credentials are sent automatically, so writes must come from a configured host.
// A missing Origin is allowed so curl and other API clients still work.
function check_csrf(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $allowed = false;
        foreach (configured_base_urls() as $expected) {
            if (same_origin($origin, $expected)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            fail('Cross-origin write blocked', 403);
        }
    }

    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!str_starts_with($type, 'application/json') && !str_starts_with($type, 'multipart/form-data')) {
        fail('JSON or multipart required', 415);
    }
}

function generate_id(): string
{
    return bin2hex(random_bytes(12));
}

function job_by_id(string $id): ?array
{
    $statement = db()->prepare('SELECT * FROM jobs WHERE id=?');
    $statement->execute([$id]);
    return $statement->fetch() ?: null;
}

// Usage statistics only. This client-supplied header conveys no privileges.
function is_media_qa_request(): bool
{
    return ($_SERVER['HTTP_X_TSUGI_MEDIA_QA'] ?? null) === '1';
}

// One play of a finished video. Pausing and resuming on the same page does not count again.
function record_view(string $id): bool
{
    if (!is_content_id($id)) {
        return false;
    }
    if (is_media_qa_request()) {
        // Preserve the view endpoint's 404 for missing or unfinished jobs.
        $statement = db()->prepare("SELECT 1 FROM jobs WHERE id = ? AND status = 'completed'");
        $statement->execute([$id]);
        return $statement->fetchColumn() !== false;
    }
    $statement = db()->prepare("UPDATE jobs SET views = views + 1, last_viewed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'completed'");
    $statement->execute([$id]);
    return $statement->rowCount() === 1;
}

// Fields safe to return from the API. source_path stays private.
function public_job(array $job): array
{
    $url = public_base_url();
    return [
        'id' => $job['id'],
        'title' => $job['title'],
        'description' => job_description($job),
        'tags' => job_tags($job),
        'display_title' => display_title($job),
        'owner_collection' => job_owner_collection($job),
        'original_name' => $job['original_name'],
        'status' => $job['status'],
        'stage' => $job['stage'],
        'progress' => (float) $job['progress'],
        'log_line' => job_log_tail($job['id']),
        'duration' => $job['duration'] === null ? null : (float) $job['duration'],
        'error' => $job['error'],
        'created_at' => $job['created_at'],
        'started_at' => $job['started_at'],
        'finished_at' => $job['finished_at'],
        'views' => (int) ($job['views'] ?? 0),
        'last_viewed_at' => ($job['last_viewed_at'] ?? null) ?: null,
        'embed_url' => $url . '/embed/' . $job['id'],
        'watch_url' => $url . '/watch/' . $job['id'],
        'hls_url' => $job['status'] === 'completed' ? $url . media_public_path($job['id']) . '/index.m3u8' : null,
        'placements' => job_placements($job['id']),
    ];
}

// Collection and key are URL segments: PY4E, 01_02_Intro, or XYZ123_ABC123.
function placement_token(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/', $value)) {
        throw new InvalidArgumentException('Use letters, numbers, dots, underscores, or hyphens');
    }
    return $value;
}

// XYZ123/ABC-123.m4v becomes XYZ123_ABC_123. The suffix is dropped, then every other
// character that is not a letter or number becomes an underscore.
function logical_key_from_path(string $relative): string
{
    $relative = str_replace('\\', '/', trim($relative));
    $relative = trim($relative, '/');
    $slash = strrpos($relative, '/');
    $dir = $slash === false ? '' : substr($relative, 0, $slash);
    $base = $slash === false ? $relative : substr($relative, $slash + 1);
    $dot = strrpos($base, '.');
    if ($dot !== false && $dot > 0) {
        $base = substr($base, 0, $dot);
    }
    $stem = $dir === '' ? $base : $dir . '/' . $base;
    $key = preg_replace('/[^A-Za-z0-9]/', '_', $stem);
    $key = is_string($key) ? trim($key, '_') : '';
    if ($key === '') {
        throw new InvalidArgumentException('That file has no path to use as a logical key');
    }
    try {
        return placement_token($key);
    } catch (InvalidArgumentException) {
        throw new InvalidArgumentException('That path cannot be a logical key. Use letters and numbers.');
    }
}

// A typed key wins. Otherwise the logical_key in media.yaml for this path wins.
// The path is the key only when the catalog does not name one.
function logical_key_for_enqueue(string $collection, string $relative): string
{
    $relative = collections_relative($relative);
    $named = collection_catalog_meta(ensure_collection_dir($collection));
    $catalog = trim((string) ($named[$relative]['logical_key'] ?? ''));
    if ($catalog !== '') {
        return placement_token($catalog);
    }
    return logical_key_from_path($relative);
}

function canonical_collection(string $name): string
{
    $name = placement_token($name);
    $statement = db()->prepare('SELECT collection FROM placements WHERE collection = ? LIMIT 1');
    $statement->execute([$name]);
    $found = $statement->fetchColumn();
    return is_string($found) ? $found : $name;
}

function canonical_key(string $collection, string $key): string
{
    $key = placement_token($key);
    $statement = db()->prepare('SELECT logical_key FROM placements WHERE collection = ? AND logical_key = ? LIMIT 1');
    $statement->execute([$collection, $key]);
    $found = $statement->fetchColumn();
    return is_string($found) ? $found : $key;
}

function require_placement_pair(string $collection, string $key): void
{
    if ($key !== '' && $collection === '') {
        throw new InvalidArgumentException('A logical key needs a collection');
    }
    if ($collection !== '') {
        placement_token($collection);
    }
    if ($key !== '') {
        placement_token($key);
    }
}

// CPU-heavy work yields to Apache. It still uses every core it was given.
// nice -n 19 on Linux and macOS. ionice -c 3 on Linux when that program exists.
/**
 * @param list<string> $args
 * @return list<string>
 */
function polite_argv(array $args): array
{
    $prefix = [];
    if (PHP_OS_FAMILY === 'Linux') {
        $ionice = polite_program('ionice');
        if ($ionice !== null) {
            $prefix[] = $ionice;
            $prefix[] = '-c';
            $prefix[] = '3';
        }
    }
    $nice = polite_program('nice');
    if ($nice !== null) {
        $prefix[] = $nice;
        $prefix[] = '-n';
        $prefix[] = '19';
    }
    return array_merge($prefix, $args);
}

function polite_program(string $name): ?string
{
    /** @var array<string, string|null> $found */
    static $found = [];
    if (array_key_exists($name, $found)) {
        return $found[$name];
    }
    foreach (['/usr/bin/' . $name, '/bin/' . $name] as $path) {
        if (is_executable($path)) {
            return $found[$name] = $path;
        }
    }
    $located = shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null');
    $located = is_string($located) ? trim($located) : '';
    if ($located !== '' && is_executable($located)) {
        return $found[$name] = $located;
    }
    return $found[$name] = null;
}

// A process started from Apache stays in apache2.service. Stopping Apache for an
// upgrade kills that process and its ffmpeg child. Cron is outside that group.
function worker_in_apache_cgroup(): bool
{
    if (!is_readable('/proc/self/cgroup')) {
        return false;
    }
    $text = file_get_contents('/proc/self/cgroup');
    return is_string($text) && str_contains($text, 'apache2.service');
}

// The Docker web container sets this. The worker container does not.
function video_worker_is_external(): bool
{
    foreach ([getenv('VIDEO_WORKER_EXTERNAL'), $_SERVER['VIDEO_WORKER_EXTERNAL'] ?? null] as $flag) {
        if ($flag === '1') {
            return true;
        }
    }
    return false;
}

// Start one worker and return. False when this process is inside Apache, or when
// VIDEO_WORKER_EXTERNAL=1, so cron or a separate container starts the encoder.
// An Apache restart would kill ffmpeg. If a worker holds the lock, the new process exits.
function start_worker(): bool
{
    if (worker_in_apache_cgroup() || video_worker_is_external()) {
        return false;
    }
    $php = php_cli_binary();
    $worker = dirname(__DIR__) . '/bin/worker.php';
    $path = getenv('PATH') ?: '/usr/bin:/bin';
    foreach (['/opt/homebrew/bin', '/usr/local/bin'] as $dir) {
        if (is_dir($dir) && !str_contains($path, $dir . ':') && !str_ends_with($path, $dir)) {
            $path = $dir . ':' . $path;
        }
    }
    $command = 'PATH=' . escapeshellarg($path)
        . ' nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($worker)
        . ' > /dev/null 2>&1 &';
    exec($command);
    return true;
}

function php_cli_binary(): string
{
    if (PHP_SAPI === 'cli' && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    foreach ([dirname(PHP_BINARY) . '/php', PHP_BINDIR . '/php'] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    return 'php';
}

// One lock for queueing a file, deleting a source, retrying a job, and a worker
// claiming a job. These writes are rare. The lock is what keeps a delete from
// removing a file after the busy check and before the job row exists.
function job_write_lock(int $seconds = 30): bool
{
    $statement = db()->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute(['video-job-write', $seconds]);
    return (int) $statement->fetchColumn() === 1;
}

function job_write_unlock(): void
{
    $statement = db()->prepare('SELECT RELEASE_LOCK(?)');
    $statement->execute(['video-job-write']);
}

// Next queued job. Collections take turns: the collection whose last start is
// oldest goes next, and a collection that has never started a job goes first.
// Inside that collection the oldest queued job is chosen. The caller holds the
// job-write lock and a transaction, then marks the row processing.
// Retry, crash recovery, and delete can clear a collection's last started_at.
// That collection may then look never-started and take the next turn.
/**
 * @return array<string, mixed>|null
 */
function next_queued_job(): ?array
{
    $pick = db()->query(
        "SELECT queued.owner_collection
         FROM (
            SELECT owner_collection, MIN(created_at) AS oldest_queued
            FROM jobs
            WHERE status = 'queued'
            GROUP BY owner_collection
         ) queued
         LEFT JOIN (
            SELECT owner_collection, MAX(started_at) AS last_started
            FROM jobs
            GROUP BY owner_collection
         ) started ON started.owner_collection <=> queued.owner_collection
         ORDER BY
            started.last_started ASC,
            queued.oldest_queued ASC,
            queued.owner_collection ASC
         LIMIT 1"
    )->fetch();
    if (!is_array($pick)) {
        return null;
    }
    $owner = $pick['owner_collection'] ?? null;
    $statement = db()->prepare(
        "SELECT * FROM jobs WHERE status = 'queued' AND owner_collection <=> ? ORDER BY created_at, id LIMIT 1 FOR UPDATE"
    );
    $statement->execute([is_string($owner) ? $owner : null]);
    $job = $statement->fetch();
    return is_array($job) ? $job : null;
}

/**
 * @template T
 * @param callable(): T $work
 * @return T
 */
function with_job_lock(callable $work): mixed
{
    if (!job_write_lock(30)) {
        throw new ConflictException('A collection change is in progress. Try again.');
    }
    try {
        return $work();
    } finally {
        job_write_unlock();
    }
}

/**
 * @template T
 * @param callable(): T $work
 * @return T
 */
function db_atomic(callable $work): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $work();
    }
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        try {
            $pdo->rollBack();
        } catch (PDOException) {
            // commit() can fail after the transaction is already closed.
        }
        throw $error;
    }
}

/**
 * @return array{collection:string,logical_key:string,job_id:string,next_job_id:?string,caption_sha256:?string,captions_update_at:?string}|null
 */
function placement_slot(string $collection, string $key): ?array
{
    try {
        $collection = canonical_collection($collection);
        $key = canonical_key($collection, $key);
    } catch (InvalidArgumentException) {
        return null;
    }
    $statement = db()->prepare('SELECT collection, logical_key, job_id, next_job_id, caption_sha256, captions_update_at FROM placements WHERE collection = ? AND logical_key = ?');
    $statement->execute([$collection, $key]);
    $row = $statement->fetch();
    if (!is_array($row) || !is_string($row['job_id'] ?? null)) {
        return null;
    }
    $next = $row['next_job_id'] ?? null;
    $updated = $row['captions_update_at'] ?? null;
    return [
        'collection' => (string) $row['collection'],
        'logical_key' => (string) $row['logical_key'],
        'job_id' => $row['job_id'],
        'next_job_id' => is_string($next) && $next !== '' ? $next : null,
        'caption_sha256' => is_string($row['caption_sha256'] ?? null) ? $row['caption_sha256'] : null,
        'captions_update_at' => is_string($updated) && $updated !== '' ? $updated : null,
    ];
}

/** @param array<string, mixed>|null $job */
function job_is_completed(?array $job): bool
{
    return is_array($job) && ($job['status'] ?? '') === 'completed';
}

// Point collection/key at this job. A finished video stays on the key until the
// replacement is itself finished. next_job_id holds that waiting replacement.
/**
 * @return array{collection:string,logical_key:string,created:bool,replaced:bool,pending:bool}
 */
function assign_placement(string $jobId, string $collection, string $key): array
{
    return db_atomic(function () use ($jobId, $collection, $key): array {
        $collection = canonical_collection($collection);
        $key = canonical_key($collection, $key);
        $incoming = job_by_id($jobId);
        if ($incoming === null) {
            throw new InvalidArgumentException('Not found');
        }
        $existing = db()->prepare('SELECT job_id, next_job_id FROM placements WHERE collection = ? AND logical_key = ?');
        $existing->execute([$collection, $key]);
        $row = $existing->fetch();
        if (!is_array($row)) {
            $statement = db()->prepare('INSERT INTO placements (collection, logical_key, job_id, next_job_id) VALUES (?,?,?,NULL)');
            $statement->execute([$collection, $key, $jobId]);
            return [
                'collection' => $collection,
                'logical_key' => $key,
                'created' => true,
                'replaced' => false,
                'pending' => false,
            ];
        }

        $currentId = (string) $row['job_id'];
        $nextId = is_string($row['next_job_id'] ?? null) ? $row['next_job_id'] : '';
        if ($currentId === $jobId) {
            if ($nextId !== '') {
                $clear = db()->prepare('UPDATE placements SET next_job_id = NULL, updated_at = CURRENT_TIMESTAMP WHERE collection = ? AND logical_key = ?');
                $clear->execute([$collection, $key]);
            }
            return [
                'collection' => $collection,
                'logical_key' => $key,
                'created' => false,
                'replaced' => false,
                'pending' => false,
            ];
        }

        $currentReady = job_is_completed(job_by_id($currentId));
        $incomingReady = job_is_completed($incoming);
        if ($incomingReady || !$currentReady) {
            $statement = db()->prepare('UPDATE placements SET job_id = ?, next_job_id = NULL, updated_at = CURRENT_TIMESTAMP WHERE collection = ? AND logical_key = ?');
            $statement->execute([$jobId, $collection, $key]);
            return [
                'collection' => $collection,
                'logical_key' => $key,
                'created' => false,
                'replaced' => true,
                'pending' => false,
            ];
        }

        $statement = db()->prepare('UPDATE placements SET next_job_id = ?, updated_at = CURRENT_TIMESTAMP WHERE collection = ? AND logical_key = ?');
        $statement->execute([$jobId, $collection, $key]);
        return [
            'collection' => $collection,
            'logical_key' => $key,
            'created' => false,
            'replaced' => true,
            'pending' => true,
        ];
    });
}

// Copy next_job_id onto job_id only when this finished job is still the waiter.
function promote_finished_job(string $jobId): void
{
    $statement = db()->prepare(
        "UPDATE placements p
         JOIN jobs j ON j.id = p.next_job_id
         SET p.job_id = j.id, p.next_job_id = NULL, p.updated_at = CURRENT_TIMESTAMP
         WHERE p.next_job_id = ? AND j.status = 'completed'"
    );
    $statement->execute([$jobId]);
}

// A worker that died after marking a job completed can leave next_job_id set.
function promote_ready_placements(): void
{
    $statement = db()->query(
        "SELECT DISTINCT p.next_job_id
         FROM placements p
         JOIN jobs j ON j.id = p.next_job_id
         WHERE p.next_job_id IS NOT NULL AND j.status = 'completed'"
    );
    foreach ($statement->fetchAll() as $row) {
        $id = is_array($row) ? ($row['next_job_id'] ?? null) : null;
        if (is_string($id) && $id !== '') {
            promote_finished_job($id);
        }
    }
}

// Drop this job from every key. A waiting replacement inherits a key whose
// current video is the job being removed. The published files of other jobs stay.
function release_job_placements(string $jobId): void
{
    $clearNext = db()->prepare('UPDATE placements SET next_job_id = NULL, updated_at = CURRENT_TIMESTAMP WHERE next_job_id = ?');
    $clearNext->execute([$jobId]);
    $handOff = db()->prepare('UPDATE placements SET job_id = next_job_id, next_job_id = NULL, updated_at = CURRENT_TIMESTAMP WHERE job_id = ? AND next_job_id IS NOT NULL');
    $handOff->execute([$jobId]);
    $gone = db()->prepare('SELECT collection, logical_key FROM placements WHERE job_id = ?');
    $gone->execute([$jobId]);
    foreach ($gone->fetchAll() as $row) {
        if (is_array($row) && is_string($row['collection'] ?? null) && is_string($row['logical_key'] ?? null)) {
            remove_placement_caption_dir((string) $row['collection'], (string) $row['logical_key']);
        }
    }
    $drop = db()->prepare('DELETE FROM placements WHERE job_id = ?');
    $drop->execute([$jobId]);
}

function job_placements(string $id): array
{
    $statement = db()->prepare('SELECT collection, logical_key, job_id, next_job_id FROM placements WHERE job_id = ? OR next_job_id = ? ORDER BY collection, logical_key');
    $statement->execute([$id, $id]);
    $url = public_base_url();
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        if (!collection_is_visible((string) $row['collection'])) {
            continue;
        }
        $path = '/watch/' . rawurlencode($row['collection']) . '/' . rawurlencode($row['logical_key']);
        $embed = '/embed/' . rawurlencode($row['collection']) . '/' . rawurlencode($row['logical_key']);
        $pending = (string) ($row['next_job_id'] ?? '') === $id && (string) $row['job_id'] !== $id;
        $rows[] = [
            'collection' => $row['collection'],
            'logical_key' => $row['logical_key'],
            'watch_url' => $url . $path,
            'embed_url' => $url . $embed,
            'pending' => $pending,
        ];
    }
    return $rows;
}

// A job belongs to a collection when a key points at it, or its file sits in that folder.
function jobs_in_collection_clause(string $collection, string $alias = 'jobs'): array
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        throw new InvalidArgumentException('Bad SQL alias');
    }
    $collection = require_collection($collection);
    $folder = collections_root() . '/' . $collection;
    $real = realpath($folder);
    $prefix = ($real !== false ? $real : $folder) . '/';
    $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%';
    $sql = "(EXISTS (SELECT 1 FROM placements p WHERE p.collection = ? AND (p.job_id = {$alias}.id OR p.next_job_id = {$alias}.id)) OR {$alias}.source_path LIKE ? ESCAPE '!')";
    return [$sql, [$collection, $like]];
}

// A superuser, or the API operator, can see every job. Anyone else needs a key
// in a collection they own, or a file sitting in one of those folders.
function job_is_visible(array $job): bool
{
    if (actor_is_super()) {
        return true;
    }
    $statement = db()->prepare('SELECT collection FROM placements WHERE job_id = ? OR next_job_id = ?');
    $statement->execute([(string) $job['id'], (string) $job['id']]);
    foreach ($statement->fetchAll() as $row) {
        if (collection_is_visible((string) $row['collection'])) {
            return true;
        }
    }
    $slug = collection_slug_of_stored_path((string) ($job['source_path'] ?? ''));
    return $slug !== null && collection_is_visible($slug);
}

function job_counts(string $collection = ''): array
{
    $counts = ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
    $collection = trim($collection);
    $clause = '';
    $params = [];
    if ($collection !== '') {
        [$clause, $params] = jobs_in_collection_clause($collection);
        $clause = ' AND ' . $clause;
    }
    foreach ($counts as $name => $_) {
        $statement = db()->prepare('SELECT COUNT(*) FROM jobs WHERE status=?' . $clause);
        $statement->execute(array_merge([$name], $params));
        $counts[$name] = (int) $statement->fetchColumn();
    }
    return $counts;
}

// Title for people. A blank title falls back to the original filename.
function display_title(array $job): string
{
    $title = trim((string) ($job['title'] ?? ''));
    return $title !== '' ? $title : (string) $job['original_name'];
}

// Seconds from when the worker claimed the job until it finished. A running job
// counts through now. Null until the job has started.
function encode_seconds(array $job): ?int
{
    $start = trim((string) ($job['started_at'] ?? ''));
    if ($start === '') {
        return null;
    }
    $startAt = strtotime($start . ' UTC');
    if ($startAt === false) {
        return null;
    }
    $end = trim((string) ($job['finished_at'] ?? ''));
    $endAt = $end === '' ? time() : strtotime($end . ' UTC');
    if ($endAt === false) {
        return null;
    }
    return max(0, $endAt - $startAt);
}

function format_elapsed(?int $seconds): string
{
    if ($seconds === null) {
        return '—';
    }
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $rest = $seconds % 60;
    if ($hours > 0) {
        return sprintf('%d:%02d:%02d', $hours, $minutes, $rest);
    }
    return sprintf('%d:%02d', $minutes, $rest);
}

/**
 * The logical key this video has in the requested collection. A video with
 * no key in that collection sorts last.
 *
 * @return array{string, list<string>}
 */
function job_logical_key_expr(string $collection): array
{
    return [
        '(SELECT MIN(p.logical_key) FROM placements p WHERE p.collection = ? AND (p.job_id = j.id OR p.next_job_id = j.id))',
        [$collection],
    ];
}

// Searchable job page for one collection. Sort is a fixed list and defaults
// to newest. key is that collection's logical key and runs ascending unless
// dir says otherwise. A video with no key sorts last.
function list_jobs(array $options): array
{
    $limit = max(1, min(200, (int) ($options['limit'] ?? 200)));
    $offset = max(0, (int) ($options['offset'] ?? 0));
    $sort = (string) ($options['sort'] ?? 'created');
    $dirGiven = array_key_exists('dir', $options) && $options['dir'] !== null && (string) $options['dir'] !== '';
    $dirValue = $dirGiven ? (string) $options['dir'] : ($sort === 'key' ? 'asc' : 'desc');
    $direction = strtolower($dirValue) === 'asc' ? 'ASC' : 'DESC';
    $orders = [
        'title' => "CASE WHEN TRIM(j.title) = '' THEN j.original_name ELSE j.title END",
        'status' => 'j.status',
        'collection' => "(SELECT MIN(collection) FROM placements WHERE job_id = j.id OR next_job_id = j.id)",
        'created' => 'j.created_at',
        'views' => 'j.views',
    ];

    $visible = visible_collection_slugs();
    $where = [];
    $params = [];
    $query = trim((string) ($options['q'] ?? ''));
    if ($query !== '') {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
        $placement = "EXISTS (SELECT 1 FROM placements s WHERE (s.job_id = j.id OR s.next_job_id = j.id) AND (s.collection LIKE ? ESCAPE '!' OR s.logical_key LIKE ? ESCAPE '!'))";
        $placementParams = [$like, $like];
        if (is_array($visible) && $visible !== []) {
            $marks = implode(',', array_fill(0, count($visible), '?'));
            $placement = "EXISTS (SELECT 1 FROM placements s WHERE (s.job_id = j.id OR s.next_job_id = j.id) AND s.collection IN ($marks) AND (s.collection LIKE ? ESCAPE '!' OR s.logical_key LIKE ? ESCAPE '!'))";
            $placementParams = array_merge($visible, [$like, $like]);
        }
        $where[] = "(j.id LIKE ? ESCAPE '!' OR j.title LIKE ? ESCAPE '!' OR j.original_name LIKE ? ESCAPE '!' OR j.tags LIKE ? ESCAPE '!' OR $placement)";
        array_push($params, $like, $like, $like, $like, ...$placementParams);
    }
    $collection = trim((string) ($options['collection'] ?? ''));
    if ($collection === '') {
        throw new InvalidArgumentException('Choose a collection');
    }
    $empty = [
        'jobs' => [],
        'total' => 0,
        'limit' => $limit,
        'offset' => $offset,
    ];
    if (!collection_is_visible($collection)) {
        return $empty;
    }
    $collection = require_collection($collection);
    [$clause, $extra] = jobs_in_collection_clause($collection, 'j');
    $where[] = $clause;
    foreach ($extra as $param) {
        $params[] = $param;
    }
    $sqlWhere = 'WHERE ' . implode(' AND ', $where);

    $orderParams = [];
    $nullsLast = '';
    if ($sort === 'key') {
        [$order, $once] = job_logical_key_expr($collection);
        $nullsLast = $order . ' IS NULL, ';
        $orderParams = array_merge($once, $once);
    } else {
        $order = $orders[$sort] ?? 'j.created_at';
    }

    $count = db()->prepare("SELECT COUNT(*) FROM jobs j $sqlWhere");
    $count->execute($params);
    $total = (int) $count->fetchColumn();

    $statement = db()->prepare("SELECT j.* FROM jobs j $sqlWhere ORDER BY {$nullsLast}{$order} {$direction}, j.created_at DESC, j.id LIMIT $limit OFFSET $offset");
    $statement->execute(array_merge($params, $orderParams));
    return [
        'jobs' => $statement->fetchAll(),
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
    ];
}

// The dashboard queue for one collection: everything still in progress, oldest
// first, then the video in that collection that finished most recently.
function dashboard_jobs(string $collection = ''): array
{
    $empty = [
        'jobs' => [],
        'total' => 0,
        'limit' => 0,
        'offset' => 0,
    ];
    $collection = trim($collection);
    if ($collection === '') {
        return $empty;
    }
    [$clause, $params] = jobs_in_collection_clause($collection);
    $active = db()->prepare("SELECT * FROM jobs WHERE status != 'completed' AND $clause ORDER BY created_at ASC, id ASC");
    $active->execute($params);
    $jobs = $active->fetchAll();
    $finished = db()->prepare("SELECT * FROM jobs WHERE status = 'completed' AND $clause ORDER BY finished_at DESC, created_at DESC, id DESC LIMIT 1");
    $finished->execute($params);
    $row = $finished->fetch();
    if ($row) {
        $jobs[] = $row;
    }
    return [
        'jobs' => $jobs,
        'total' => count($jobs),
        'limit' => count($jobs),
        'offset' => 0,
    ];
}

function list_collections(): array
{
    $visible = visible_collection_slugs();
    if ($visible !== null) {
        return $visible;
    }
    $statement = db()->query('SELECT slug FROM collections ORDER BY slug');
    return array_column($statement->fetchAll(), 'slug');
}

// Every key in one collection, and the video that key points at now.
function list_collection(string $name): ?array
{
    try {
        $name = placement_token($name);
    } catch (InvalidArgumentException) {
        return null;
    }
    if (!collection_is_visible($name)) {
        return null;
    }
    $statement = db()->prepare('SELECT collection FROM placements WHERE collection = ? LIMIT 1');
    $statement->execute([$name]);
    $collection = $statement->fetchColumn();
    if (!is_string($collection)) {
        return null;
    }
    $statement = db()->prepare('SELECT p.logical_key, p.job_id, p.next_job_id, j.title, j.status FROM placements p JOIN jobs j ON j.id = p.job_id WHERE p.collection = ? ORDER BY p.logical_key');
    $statement->execute([$collection]);
    $url = public_base_url();
    $items = [];
    foreach ($statement->fetchAll() as $row) {
        $path = rawurlencode($collection) . '/' . rawurlencode($row['logical_key']);
        $next = $row['next_job_id'] ?? null;
        $items[] = [
            'logical_key' => $row['logical_key'],
            'job_id' => $row['job_id'],
            'next_job_id' => is_string($next) && $next !== '' ? $next : null,
            'title' => $row['title'],
            'status' => $row['status'],
            'watch_url' => $url . '/watch/' . $path,
            'embed_url' => $url . '/embed/' . $path,
        ];
    }
    return ['collection' => $collection, 'items' => $items];
}

// Finished videos in one collection, in logical-key order. The public playlist
// and its JSON use this. A name that is not a collection is null.
function collection_playlist(string $name): ?array
{
    try {
        $name = placement_token($name);
    } catch (InvalidArgumentException) {
        return null;
    }
    $statement = db()->prepare('SELECT collection FROM placements WHERE collection = ? LIMIT 1');
    $statement->execute([$name]);
    $collection = $statement->fetchColumn();
    if (!is_string($collection)) {
        return null;
    }
    $statement = db()->prepare('SELECT p.logical_key, j.id, j.title, j.description, j.tags, j.original_name, j.status, j.stage, j.progress, j.duration, j.captions, j.error, j.created_at, j.started_at, j.finished_at, j.updated_at, j.views, j.last_viewed_at FROM placements p JOIN jobs j ON j.id = p.job_id WHERE p.collection = ? AND j.status = ? ORDER BY p.logical_key');
    $statement->execute([$collection, 'completed']);
    $url = public_base_url();
    $videos = [];
    foreach ($statement->fetchAll() as $row) {
        $path = rawurlencode($collection) . '/' . rawurlencode($row['logical_key']);
        $seconds = $row['duration'] === null ? null : max(0, (int) round((float) $row['duration']));
        $videos[] = [
            'logical_key' => $row['logical_key'],
            'embed_url' => $url . '/embed/' . $path,
            'embed_path' => url_path('/embed/' . $path),
            'duration_label' => $seconds === null ? '' : format_elapsed($seconds),
            'id' => $row['id'],
            'title' => $row['title'],
            'description' => job_description($row),
            'tags' => job_tags($row),
            'display_title' => display_title($row),
            'original_name' => $row['original_name'],
            'status' => $row['status'],
            'stage' => $row['stage'],
            'progress' => (float) $row['progress'],
            'duration' => $row['duration'] === null ? null : (float) $row['duration'],
            'captions' => (int) $row['captions'],
            'error' => $row['error'],
            'created_at' => $row['created_at'],
            'started_at' => $row['started_at'],
            'finished_at' => $row['finished_at'],
            'updated_at' => $row['updated_at'],
            'views' => (int) ($row['views'] ?? 0),
            'last_viewed_at' => ($row['last_viewed_at'] ?? null) ?: null,
        ];
    }
    return ['collection' => $collection, 'videos' => $videos];
}

// JSON Catalog for one collection: a JSON Feed 1.1 document whose items are the
// finished videos, in the playlist's logical-key order. Null when the name is
// not a collection. An approved collection with nothing ready to play is an
// empty items array. The item URL is the embed link an author copies.
/**
 * @return array{version:string,title:string,home_page_url:string,items:list<array<string,mixed>>}|null
 */
function json_catalog(string $name): ?array
{
    try {
        $name = placement_token($name);
    } catch (InvalidArgumentException) {
        return null;
    }
    $stored = collection_by_slug($name);
    $collection = is_array($stored) ? (string) $stored['slug'] : '';
    if ($collection === '') {
        $statement = db()->prepare('SELECT collection FROM placements WHERE collection = ? LIMIT 1');
        $statement->execute([$name]);
        $found = $statement->fetchColumn();
        if (!is_string($found)) {
            return null;
        }
        $collection = $found;
    }
    $statement = db()->prepare('SELECT p.logical_key, j.title, j.description, j.tags, j.original_name FROM placements p JOIN jobs j ON j.id = p.job_id WHERE p.collection = ? AND j.status = ? ORDER BY p.logical_key');
    $statement->execute([$collection, 'completed']);
    $items = [];
    foreach ($statement->fetchAll() as $video) {
        $url = public_url('/embed/' . rawurlencode($collection) . '/' . rawurlencode((string) $video['logical_key']));
        // These keys are JSON Feed 1.1 fields. A Tsugi-only property goes in
        // `_tsugi` on this item, and that object is omitted while it is empty.
        $item = [
            'id' => $url,
            'url' => $url,
            'title' => display_title($video),
            'content_text' => job_description($video) ?? '',
        ];
        $tags = job_tags($video);
        if ($tags !== []) {
            $item['tags'] = $tags;
        }
        $items[] = $item;
    }
    // Same rule one level up: only JSON Feed fields. A catalog-level
    // Tsugi-only property would be a `_tsugi` object next to `items`.
    return [
        'version' => 'https://jsonfeed.org/version/1.1',
        'title' => $collection,
        'home_page_url' => public_url('/watch/' . rawurlencode($collection)),
        'items' => $items,
    ];
}

/** @param array<string, mixed> $catalog */
function json_catalog_document(array $catalog): string
{
    $json = json_encode(
        $catalog,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($json)) {
        throw new RuntimeException('Could not encode JSON Catalog');
    }
    return $json . "\n";
}

function search_collections(string $query): array
{
    $prefix = placement_prefix($query);
    if ($prefix === null) {
        return [];
    }
    $statement = db()->prepare('SELECT collection FROM placements WHERE collection LIKE ? GROUP BY collection ORDER BY collection LIMIT 8');
    $statement->execute([$prefix . '%']);
    $names = array_column($statement->fetchAll(), 'collection');
    if (visible_collection_slugs() === null) {
        return $names;
    }
    return array_values(array_filter($names, 'collection_is_visible'));
}

function search_keys(string $collection, string $query): array
{
    if (placement_prefix($collection) === null || trim($collection) === '') {
        return [];
    }
    $prefix = placement_prefix($query);
    if ($prefix === null) {
        return [];
    }
    if (!collection_is_visible($collection)) {
        return [];
    }
    try {
        $collection = canonical_collection($collection);
    } catch (InvalidArgumentException) {
        return [];
    }
    $statement = db()->prepare('SELECT logical_key FROM placements WHERE collection = ? AND logical_key LIKE ? ORDER BY logical_key LIMIT 8');
    $statement->execute([$collection, $prefix . '%']);
    return array_column($statement->fetchAll(), 'logical_key');
}

function placement_prefix(string $query): ?string
{
    $query = trim($query);
    if ($query === '') {
        return '';
    }
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $query)) {
        return null;
    }
    return $query;
}

// Resolve a public /watch/{collection}/{key} URL to the video it currently names.
function placement_job(string $collection, string $key): ?array
{
    try {
        $collection = canonical_collection($collection);
        $key = canonical_key($collection, $key);
    } catch (InvalidArgumentException) {
        return null;
    }
    $statement = db()->prepare('SELECT job_id FROM placements WHERE collection = ? AND logical_key = ?');
    $statement->execute([$collection, $key]);
    $jobId = $statement->fetchColumn();
    if (!is_string($jobId)) {
        return null;
    }
    $job = job_by_id($jobId);
    if (!$job) {
        return null;
    }
    $job['collection'] = $collection;
    $job['logical_key'] = $key;
    return $job;
}

class ConflictException extends RuntimeException
{
}

function is_content_id(string $id): bool
{
    return (bool) preg_match('/^[a-f0-9]{64}$/', $id);
}

// Disk layout is ab/cd/<sha256>/, from the SHA-256 of the original file.
function content_rel(string $id): string
{
    return substr($id, 0, 2) . '/' . substr($id, 2, 2) . '/' . $id;
}

function content_dir(string $kind, string $id): string
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    return rtrim(pathof('storage'), '/') . '/' . $kind . '/' . content_rel($id);
}

// Local disk, next to the worker lock. Survives staging cleanup and publication.
function job_log_path(string $id): string
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $dir = dirname(pathof('lock_file')) . '/logs';
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
        throw new RuntimeException('Could not create log directory');
    }
    return $dir . '/' . $id . '.log';
}

// Last non-empty line of the worker log, for the dashboard refresh. Does not create the file.
function job_log_tail(string $id, int $max = 240): ?string
{
    if (!is_content_id($id)) {
        return null;
    }
    $path = dirname(pathof('lock_file')) . '/logs/' . $id . '.log';
    if (!is_file($path)) {
        return null;
    }
    $handle = fopen($path, 'rb');
    if (!$handle) {
        return null;
    }
    $size = filesize($path);
    if ($size === false || $size === 0) {
        fclose($handle);
        return null;
    }
    $read = (int) min($size, 8192);
    fseek($handle, -$read, SEEK_END);
    $chunk = fread($handle, $read);
    fclose($handle);
    if (!is_string($chunk) || $chunk === '') {
        return null;
    }
    $lines = preg_split("/\r\n|\n|\r/", rtrim($chunk, "\r\n"));
    $line = '';
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $candidate = trim($lines[$i]);
        if ($candidate !== '') {
            $line = $candidate;
            break;
        }
    }
    if ($line === '') {
        return null;
    }
    if (strlen($line) > $max) {
        $line = substr($line, 0, $max - 1) . '…';
    }
    return $line;
}

function media_public_path(string $id): string
{
    return '/media/' . content_rel($id);
}

// Heights to encode, tallest first. A source shorter than a rung skips that rung.
// When every configured height is taller than the source, the source height is the only rung.
function video_ladder_heights(array $video, int $sourceHeight): array
{
    if ($sourceHeight < 2) {
        throw new InvalidArgumentException('Video is too small');
    }
    $configured = [];
    if (isset($video['heights']) && is_array($video['heights']) && $video['heights'] !== []) {
        foreach ($video['heights'] as $height) {
            $configured[] = (int) $height;
        }
    } else {
        $max = (int) ($video['height'] ?? 720);
        if ($max < 2) {
            $max = 720;
        }
        if ($max % 2 !== 0) {
            $max--;
        }
        $configured = [$max];
        if (360 < $max) {
            $configured[] = 360;
        }
    }
    $valid = [];
    foreach ($configured as $height) {
        if ($height >= 2 && $height % 2 === 0) {
            $valid[$height] = $height;
        }
    }
    if ($valid === []) {
        throw new InvalidArgumentException('video.heights needs even heights');
    }
    $ceiling = max($valid);
    $evenSource = $sourceHeight - ($sourceHeight % 2);
    $kept = [];
    foreach ($valid as $height) {
        if ($height <= $sourceHeight) {
            $kept[$height] = $height;
        }
    }
    // Keep a source that falls between two rungs, and never above the configured ceiling.
    if ($evenSource >= 2 && $evenSource < $ceiling && ($kept === [] || max($kept) < $evenSource)) {
        $kept[$evenSource] = $evenSource;
    }
    if ($kept === []) {
        throw new InvalidArgumentException('No video sizes fit this source');
    }
    rsort($kept, SORT_NUMERIC);
    return array_values($kept);
}

function published_media_name(string $file): bool
{
    return (bool) preg_match(
        '#^(?:[0-9]{2,4}/)?(?:index\.m3u8|segment[0-9]{5}\.ts)$|^captions\.vtt$|^captions-[a-z]{2,3}\.vtt$#',
        $file
    );
}

// English stays captions.vtt. Another language is captions-es.vtt beside it.
function caption_language(string $code): string
{
    $code = strtolower(trim($code));
    if (!preg_match('/^[a-z]{2,3}$/', $code)) {
        throw new InvalidArgumentException('Use a 2 or 3 letter language code, such as en or es');
    }
    return $code;
}

function caption_language_names(): array
{
    return [
        'en' => 'English',
        'es' => 'Spanish',
        'pt' => 'Portuguese',
        'fr' => 'French',
        'de' => 'German',
        'it' => 'Italian',
        'nl' => 'Dutch',
        'pl' => 'Polish',
        'ru' => 'Russian',
        'uk' => 'Ukrainian',
        'ar' => 'Arabic',
        'hi' => 'Hindi',
        'zh' => 'Chinese',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'vi' => 'Vietnamese',
        'tr' => 'Turkish',
        'id' => 'Indonesian',
        'sv' => 'Swedish',
    ];
}

function caption_language_label(string $code): string
{
    $names = caption_language_names();
    return $names[$code] ?? strtoupper($code);
}

function caption_track_file(string $language): string
{
    $language = caption_language($language);
    return $language === 'en' ? 'captions.vtt' : 'captions-' . $language . '.vtt';
}

// The watch page already has this timestamp. A new value is a new caption URL.
function caption_media_path(string $id, string $file, ?string $updatedAt): string
{
    $path = media_public_path($id) . '/' . $file;
    if ($updatedAt === null || $updatedAt === '') {
        return $path;
    }
    $stamp = preg_replace('/\D+/', '', $updatedAt);
    if (!is_string($stamp) || $stamp === '') {
        return $path;
    }
    return $path . '?v=' . $stamp;
}

function caption_tracks(string $id): array
{
    if (!is_content_id($id)) {
        return [];
    }
    return caption_tracks_from_dir(content_dir('media', $id));
}

/**
 * @return list<array{language:string,label:string,file:string}>
 */
function caption_tracks_from_dir(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $tracks = [];
    if (is_file($dir . '/captions.vtt')) {
        $tracks[] = caption_track_info('en');
    }
    $paths = glob($dir . '/captions-*.vtt') ?: [];
    sort($paths, SORT_STRING);
    foreach ($paths as $path) {
        if (!preg_match('/captions-([a-z]{2,3})\.vtt$/', basename($path), $matches)) {
            continue;
        }
        if ($matches[1] === 'en') {
            continue;
        }
        $tracks[] = caption_track_info($matches[1]);
    }
    return $tracks;
}

function caption_track_info(string $language): array
{
    $language = caption_language($language);
    return [
        'language' => $language,
        'label' => caption_language_label($language),
        'file' => caption_track_file($language),
    ];
}

// lesson/clip.m4v lines up with captions/lesson/clip.vtt beside media.yaml.
// whisper/vtt is the same mirror from course folders that already use that name.
function prepared_caption_stem(string $videoRelative): ?string
{
    $relative = str_replace('\\', '/', trim($videoRelative));
    if (str_starts_with($relative, './')) {
        $relative = substr($relative, 2);
    }
    $relative = ltrim($relative, '/');
    if ($relative === '' || str_contains($relative, "\0")) {
        return null;
    }
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return null;
        }
    }
    $stem = preg_replace('/\.[^\/]+$/', '', $relative);
    if (!is_string($stem) || $stem === '') {
        return null;
    }
    return $stem;
}

function prepared_caption_name(string $videoRelative): ?string
{
    $stem = prepared_caption_stem($videoRelative);
    if ($stem === null) {
        return null;
    }
    return 'captions/' . $stem . '.vtt';
}

// The nearest media.yaml folder wins. A caption has to stay inside that folder.
function find_prepared_caption(string $videoPath, string $root): ?string
{
    $video = realpath($videoPath);
    $base = realpath($root);
    if ($video === false || $base === false || !is_file($video) || !is_dir($base)) {
        return null;
    }
    if ($video !== $base && !str_starts_with($video, $base . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $dir = dirname($video);
    while ($dir === $base || str_starts_with($dir, $base . DIRECTORY_SEPARATOR)) {
        $fromHere = substr($video, strlen($dir) + 1);
        $stem = prepared_caption_stem($fromHere);
        if ($stem !== null) {
            foreach (['captions', 'whisper/vtt'] as $folder) {
                $hit = realpath($dir . '/' . $folder . '/' . $stem . '.vtt');
                $prefix = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folder) . DIRECTORY_SEPARATOR;
                if ($hit !== false && is_file($hit) && is_readable($hit) && str_starts_with($hit, $prefix) && str_starts_with($hit, $base . DIRECTORY_SEPARATOR)) {
                    return $hit;
                }
            }
        }
        if ($dir === $base) {
            break;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            break;
        }
        $dir = $parent;
    }
    return null;
}

function caption_vtt_text(string $contents): string
{
    if (strlen($contents) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Caption file is larger than 2 MB');
    }
    if (str_contains($contents, "\0")) {
        throw new InvalidArgumentException('Caption file must be WebVTT text');
    }
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
    if (!preg_match('/^\s*WEBVTT(\s|$)/', $text)) {
        throw new InvalidArgumentException('Caption file must start with WEBVTT');
    }
    return $text;
}

// Replace one published track. English overwrites captions.vtt from Whisper.
function save_caption_track(string $id, string $language, string $contents): array
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $language = caption_language($language);
    $job = job_by_id($id);
    if (!$job || $job['status'] !== 'completed') {
        throw new InvalidArgumentException('Captions can be added after the video is published');
    }
    require_media_mount();
    $dir = content_dir('media', $id);
    $realDir = realpath($dir);
    if ($realDir === false || !is_dir($realDir)) {
        throw new InvalidArgumentException('Published video is missing');
    }
    $text = caption_vtt_text($contents);
    $file = caption_track_file($language);
    $target = $realDir . '/' . $file;
    // A second publish, from the scan or another upload, must not reuse this name.
    $partial = $target . '.' . bin2hex(random_bytes(8)) . '.partial';
    if (file_put_contents($partial, $text) === false) {
        @unlink($partial);
        throw new RuntimeException('Could not write captions');
    }
    if (!rename($partial, $target)) {
        @unlink($partial);
        throw new RuntimeException('Could not publish captions');
    }
    note_captions_updated($id);
    return caption_track_info($language);
}

// One read, capped at the caption limit. The hash is of these bytes, which are
// the bytes that get published. A longer file is rejected before it is hashed.
/**
 * @return array{raw:string,sha256:string}|null
 */
function caption_file_bytes(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return null;
    }
    $limit = 2 * 1024 * 1024;
    $raw = fread($handle, $limit + 1);
    fclose($handle);
    if (!is_string($raw)) {
        return null;
    }
    if (strlen($raw) > $limit) {
        throw new InvalidArgumentException('Caption file is larger than 2 MB');
    }
    $hash = hash('sha256', $raw);
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
        return null;
    }
    return ['raw' => $raw, 'sha256' => $hash];
}

function caption_file_sha256(string $path): ?string
{
    $file = caption_file_bytes($path);
    return $file === null ? null : $file['sha256'];
}

// The collection that created this job. Null only on a row that predates
// ownership, until the Migrate page assigns one.
/**
 * @param array<string, mixed> $job
 */
function job_owner_collection(array $job): ?string
{
    $owner = $job['owner_collection'] ?? null;
    if (!is_string($owner)) {
        return null;
    }
    $owner = trim($owner);
    return $owner === '' ? null : $owner;
}

// A real collection row, with the spelling stored for that slug.
function known_collection_slug(string $collection): ?string
{
    if ($collection === '') {
        return null;
    }
    try {
        $known = collection_by_slug($collection);
    } catch (InvalidArgumentException) {
        return null;
    }
    if (!$known || !is_string($known['slug'] ?? null)) {
        return null;
    }
    $slug = trim($known['slug']);
    return $slug === '' ? null : $slug;
}

// True only when this collection created the job. A missing owner is not editable.
/**
 * @param array<string, mixed> $job
 */
function job_collection_may_update(array $job, string $collection): bool
{
    if ($collection === '') {
        return false;
    }
    $owner = job_owner_collection($job);
    return $owner !== null && strcasecmp($owner, $collection) === 0;
}

// The collection a browser or API write is acting as. An empty name uses the
// owner when this person already administers that collection.
/**
 * @param array<string, mixed> $job
 */
function resolve_update_collection(array $job, string $collection): string
{
    $collection = trim($collection);
    if ($collection !== '') {
        return require_collection($collection);
    }
    $owner = job_owner_collection($job);
    if ($owner === null) {
        return '';
    }
    if (actor_is_super()) {
        return $owner;
    }
    $user = current_user();
    if ($user !== null && user_administers_collection((int) $user['id'], $owner)) {
        return $owner;
    }
    return '';
}

// Whether the page may offer edits. An empty collection falls back to the owner
// when this person administers that collection.
/**
 * @param array<string, mixed> $job
 */
function job_change_allowed(array $job, string $collection): bool
{
    if ($collection !== '') {
        return job_collection_may_update($job, $collection);
    }
    $owner = job_owner_collection($job);
    if ($owner === null) {
        return false;
    }
    if (actor_is_super()) {
        return true;
    }
    $user = current_user();
    return $user !== null && user_administers_collection((int) $user['id'], $owner);
}

// The collection that may change this job.
/**
 * @param array<string, mixed> $job
 */
function require_job_editor(array $job, string $collection): string
{
    $acting = resolve_update_collection($job, $collection);
    if (!job_collection_may_update($job, $acting)) {
        $owner = job_owner_collection($job);
        throw new InvalidArgumentException($owner === null
            ? 'This video has no owner'
            : 'Owned by ' . $owner);
    }
    return $acting;
}

/**
 * @return list<string>
 */
function job_keys_in_collection(string $jobId, string $collection): array
{
    if (!is_content_id($jobId) || $collection === '') {
        return [];
    }
    $statement = db()->prepare('SELECT logical_key FROM placements WHERE collection = ? AND (job_id = ? OR next_job_id = ?) ORDER BY logical_key');
    $statement->execute([$collection, $jobId, $jobId]);
    $keys = [];
    foreach ($statement->fetchAll() as $row) {
        if (is_array($row) && is_string($row['logical_key'] ?? null) && $row['logical_key'] !== '') {
            $keys[] = $row['logical_key'];
        }
    }
    return $keys;
}

// Shown when this collection has a key for a job it does not own.
/**
 * @param list<string> $keys
 */
function job_pointer_note(string $collection, array $keys, ?string $owner): string
{
    if ($collection === '' || $keys === []) {
        return '';
    }
    if ($owner !== null && strcasecmp($owner, $collection) === 0) {
        return '';
    }
    $shown = implode(', ', $keys);
    $verb = count($keys) === 1 ? 'points' : 'point';
    $label = count($keys) === 1 ? 'key ' . $shown : 'keys ' . $shown;
    if ($owner === null) {
        return 'This collection\'s ' . $label . ' ' . $verb . ' at this video. This collection cannot change it.';
    }
    return 'This collection\'s ' . $label . ' ' . $verb . ' at a video owned by ' . $owner . '. This collection cannot change it.';
}

/**
 * @param array<string, mixed> $job
 */
function job_caption_sha256(array $job): ?string
{
    $hash = $job['caption_sha256'] ?? null;
    if (!is_string($hash)) {
        return null;
    }
    $hash = strtolower(trim($hash));
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
        return null;
    }
    return $hash;
}

function store_caption_sha256(string $id, string $hash): void
{
    if (!is_content_id($id) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
        throw new InvalidArgumentException('Invalid caption hash');
    }
    $statement = db()->prepare('UPDATE jobs SET caption_sha256=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([$hash, $id]);
}

// When the published captions change. Recording an unchanged file does not.
function note_captions_updated(string $id): void
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $statement = db()->prepare('UPDATE jobs SET captions_update_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([$id]);
}

// True when the published English track is already this WebVTT text.
function published_caption_text_matches(string $id, string $text): bool
{
    if (!is_content_id($id)) {
        return false;
    }
    $path = content_dir('media', $id) . '/' . caption_track_file('en');
    if (!is_file($path)) {
        return false;
    }
    $have = file_get_contents($path);
    return is_string($have) && $have === $text;
}

// A finished video stays encoded. A captions file whose hash is not the one
// stored on the job is copied onto the published video. A matching hash still
// republishes when the published track is different text. The first time, a
// file that is already that track is only recorded.
// $apply false reports without writing.
/**
 * @return 'same'|'updated'
 */
function sync_prepared_captions(string $id, string $path, ?string $storedHash, bool $apply): string
{
    $file = caption_file_bytes($path);
    if ($file === null) {
        throw new RuntimeException('Could not read prepared captions');
    }
    $hash = $file['sha256'];
    $raw = $file['raw'];
    $stored = strtolower(trim((string) $storedHash));
    $media = content_dir('media', $id);
    $track = $media . '/' . caption_track_file('en');
    // A dry-run with the media volume unmounted cannot see the track.
    if ($stored === $hash && !$apply && !is_dir($media)) {
        return 'same';
    }
    $text = caption_vtt_text($raw);
    if ($stored === $hash && is_file($track) && published_caption_text_matches($id, $text)) {
        return 'same';
    }
    if ($stored === '' && published_caption_text_matches($id, $text)) {
        if ($apply) {
            store_caption_sha256($id, $hash);
        }
        return 'same';
    }
    if (!$apply) {
        return 'updated';
    }
    save_caption_track($id, 'en', $text);
    store_caption_sha256($id, $hash);
    return 'updated';
}

function caption_track_target(string $id, string $language): string
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $language = caption_language($language);
    $job = job_by_id($id);
    if (!$job) {
        throw new InvalidArgumentException('Not found');
    }
    require_media_mount();
    $dir = content_dir('media', $id);
    $realDir = realpath($dir);
    if ($realDir === false || !is_dir($realDir)) {
        throw new InvalidArgumentException('Published video is missing');
    }
    $path = $realDir . '/' . caption_track_file($language);
    if (!is_file($path)) {
        throw new InvalidArgumentException('That caption track is not on this video');
    }
    $real = realpath($path);
    if ($real === false || !str_starts_with($real, $realDir . '/')) {
        throw new RuntimeException('Refusing to delete outside the published video');
    }
    return $real;
}

function delete_caption_track(string $id, string $language): void
{
    $real = caption_track_target($id, $language);
    if (!unlink($real)) {
        throw new RuntimeException('Could not remove captions');
    }
    note_captions_updated($id);
}

function placement_caption_dir(string $collection, string $key): string
{
    $collection = placement_token($collection);
    $key = placement_token($key);
    return rtrim(pathof('storage'), '/') . '/placement-captions/' . $collection . '/' . $key;
}

function placement_caption_public_path(string $collection, string $key, string $file): string
{
    return '/captions/' . rawurlencode($collection) . '/' . rawurlencode($key) . '/' . $file;
}

function caption_href(string $path, ?string $updatedAt): string
{
    if ($updatedAt === null || $updatedAt === '') {
        return $path;
    }
    $stamp = preg_replace('/\D+/', '', $updatedAt);
    if (!is_string($stamp) || $stamp === '') {
        return $path;
    }
    return $path . '?v=' . $stamp;
}

/**
 * @param array{collection?:mixed,logical_key?:mixed,captions_update_at?:mixed} $slot
 */
function placement_uses_own_captions(array $slot): bool
{
    $updated = $slot['captions_update_at'] ?? null;
    return is_string($updated) && $updated !== '';
}

/**
 * @param list<array{language:string,label:string,file:string}> $tracks
 * @return list<array{language:string,label:string,file:string,href:string}>
 */
function caption_tracks_with_href(array $tracks, string $basePath, ?string $updatedAt): array
{
    $listed = [];
    foreach ($tracks as $track) {
        $track['href'] = caption_href($basePath . '/' . $track['file'], $updatedAt);
        $listed[] = $track;
    }
    return $listed;
}

// A collection watch URL uses this key's captions when the key has published
// its own. Until then it uses the job captions, so a video already in
// production keeps the tracks it has.
/**
 * @return array{tracks:list<array{language:string,label:string,file:string,href:string}>,updated_at:?string,own:bool}
 */
function playback_captions(string $jobId, string $collection = '', string $key = ''): array
{
    $job = is_content_id($jobId) ? job_by_id($jobId) : null;
    $jobUpdated = is_array($job) && is_string($job['captions_update_at'] ?? null) && $job['captions_update_at'] !== ''
        ? $job['captions_update_at']
        : null;
    if ($collection !== '' && $key !== '') {
        $slot = placement_slot($collection, $key);
        if (is_array($slot) && (string) $slot['job_id'] === $jobId && placement_uses_own_captions($slot)) {
            $updated = $slot['captions_update_at'];
            $base = '/captions/' . rawurlencode($slot['collection']) . '/' . rawurlencode($slot['logical_key']);
            return [
                'tracks' => caption_tracks_with_href(
                    caption_tracks_from_dir(placement_caption_dir($slot['collection'], $slot['logical_key'])),
                    $base,
                    $updated
                ),
                'updated_at' => $updated,
                'own' => true,
            ];
        }
    }
    return [
        'tracks' => caption_tracks_with_href(caption_tracks($jobId), media_public_path($jobId), $jobUpdated),
        'updated_at' => $jobUpdated,
        'own' => false,
    ];
}

function write_caption_file(string $dir, string $file, string $text): void
{
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the captions folder');
    }
    $target = $dir . '/' . $file;
    $partial = $target . '.' . bin2hex(random_bytes(8)) . '.partial';
    if (file_put_contents($partial, $text) === false) {
        @unlink($partial);
        throw new RuntimeException('Could not write captions');
    }
    if (!rename($partial, $target)) {
        @unlink($partial);
        throw new RuntimeException('Could not publish captions');
    }
}

function copy_job_captions_to_dir(string $jobId, string $dest): void
{
    $source = content_dir('media', $jobId);
    if (!is_dir($dest) && !mkdir($dest, 0770, true) && !is_dir($dest)) {
        throw new RuntimeException('Could not create the captions folder');
    }
    foreach (caption_tracks($jobId) as $track) {
        $from = $source . '/' . $track['file'];
        if (!is_file($from)) {
            continue;
        }
        $text = file_get_contents($from);
        if (!is_string($text)) {
            throw new RuntimeException('Could not read captions');
        }
        write_caption_file($dest, $track['file'], $text);
    }
}

function remove_caption_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    @rmdir($dir);
}

function note_placement_captions_updated(string $collection, string $key): void
{
    $statement = db()->prepare(
        'UPDATE placements SET captions_update_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE collection=? AND logical_key=?'
    );
    $statement->execute([$collection, $key]);
}

function store_placement_caption_sha256(string $collection, string $key, string $hash): void
{
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
        throw new InvalidArgumentException('Invalid caption hash');
    }
    $statement = db()->prepare(
        'UPDATE placements SET caption_sha256=?, updated_at=CURRENT_TIMESTAMP WHERE collection=? AND logical_key=?'
    );
    $statement->execute([$hash, $collection, $key]);
}

/**
 * @param array<string, mixed> $slot
 */
function placement_caption_sha256(array $slot): ?string
{
    $hash = $slot['caption_sha256'] ?? null;
    if (!is_string($hash)) {
        return null;
    }
    $hash = strtolower(trim($hash));
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
        return null;
    }
    return $hash;
}

function published_placement_caption_matches(string $collection, string $key, string $text): bool
{
    $path = placement_caption_dir($collection, $key) . '/' . caption_track_file('en');
    if (!is_file($path)) {
        return false;
    }
    $have = file_get_contents($path);
    return is_string($have) && $have === $text;
}

// First caption write for a key copies the job tracks, then this key owns them.
// The copy is staged beside the published folder and renamed into place only
// after every inherited track is written, so a failed copy leaves fallback intact.
function claim_placement_captions(string $jobId, string $collection, string $key): void
{
    require_media_mount();
    $slot = placement_slot($collection, $key);
    if ($slot === null || (string) $slot['job_id'] !== $jobId) {
        throw new InvalidArgumentException('Not found');
    }
    if (placement_uses_own_captions($slot)) {
        return;
    }
    $media = realpath(content_dir('media', $jobId));
    if ($media === false || !is_dir($media)) {
        throw new InvalidArgumentException('Published video is missing');
    }
    $dest = placement_caption_dir($slot['collection'], $slot['logical_key']);
    $stage = $dest . '.claiming.' . bin2hex(random_bytes(8));
    try {
        copy_job_captions_to_dir($jobId, $stage);
        if (is_dir($dest)) {
            remove_caption_dir($dest);
        }
        $parent = dirname($dest);
        if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create the captions folder');
        }
        if (!rename($stage, $dest)) {
            throw new RuntimeException('Could not publish captions');
        }
    } catch (Throwable $error) {
        remove_caption_dir($stage);
        throw $error;
    }
    note_placement_captions_updated($slot['collection'], $slot['logical_key']);
}

/**
 * @return array{language:string,label:string,file:string}
 */
function save_placement_caption_track(string $jobId, string $collection, string $key, string $language, string $contents): array
{
    $language = caption_language($language);
    $job = job_by_id($jobId);
    if (!$job || $job['status'] !== 'completed') {
        throw new InvalidArgumentException('Captions can be added after the video is published');
    }
    $slot = placement_slot($collection, $key);
    if ($slot === null || (string) $slot['job_id'] !== $jobId) {
        throw new InvalidArgumentException('Not found');
    }
    require_media_mount();
    claim_placement_captions($jobId, $slot['collection'], $slot['logical_key']);
    $text = caption_vtt_text($contents);
    write_caption_file(placement_caption_dir($slot['collection'], $slot['logical_key']), caption_track_file($language), $text);
    note_placement_captions_updated($slot['collection'], $slot['logical_key']);
    return caption_track_info($language);
}

function delete_placement_caption_track(string $jobId, string $collection, string $key, string $language): void
{
    $language = caption_language($language);
    $slot = placement_slot($collection, $key);
    if ($slot === null || (string) $slot['job_id'] !== $jobId) {
        throw new InvalidArgumentException('Not found');
    }
    $file = caption_track_file($language);
    $visible = placement_uses_own_captions($slot)
        ? placement_caption_dir($slot['collection'], $slot['logical_key'])
        : content_dir('media', $jobId);
    if (!is_file($visible . '/' . $file)) {
        throw new InvalidArgumentException('That caption track is not on this video');
    }
    require_media_mount();
    claim_placement_captions($jobId, $slot['collection'], $slot['logical_key']);
    $dir = realpath(placement_caption_dir($slot['collection'], $slot['logical_key']));
    $path = $dir === false ? false : realpath($dir . '/' . caption_track_file($language));
    if ($dir === false || $path === false || !is_file($path) || !str_starts_with($path, $dir . '/')) {
        throw new InvalidArgumentException('That caption track is not on this video');
    }
    if (!unlink($path)) {
        throw new RuntimeException('Could not remove captions');
    }
    note_placement_captions_updated($slot['collection'], $slot['logical_key']);
}

function remove_placement_caption_dir(string $collection, string $key): void
{
    try {
        $dir = placement_caption_dir($collection, $key);
    } catch (InvalidArgumentException) {
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    @rmdir($dir);
    $parent = dirname($dir);
    if (is_dir($parent) && (glob($parent . '/*') ?: []) === []) {
        @rmdir($parent);
    }
}

function collection_caption_change_allowed(string $collection): bool
{
    if ($collection === '') {
        return false;
    }
    try {
        require_collection($collection);
        return true;
    } catch (InvalidArgumentException) {
        return false;
    }
}

// A prepared caption belongs to the key being scanned. A key that has not
// published its own captions yet keeps using the job tracks when this file
// already matches them.
/**
 * @return 'same'|'updated'
 */
function sync_prepared_placement_captions(string $jobId, string $collection, string $key, string $path, bool $apply): string
{
    $slot = placement_slot($collection, $key);
    if ($slot === null || (string) $slot['job_id'] !== $jobId) {
        throw new InvalidArgumentException('Not found');
    }
    $file = caption_file_bytes($path);
    if ($file === null) {
        throw new RuntimeException('Could not read prepared captions');
    }
    $hash = $file['sha256'];
    $text = caption_vtt_text($file['raw']);
    $stored = placement_caption_sha256($slot) ?? '';
    $own = placement_uses_own_captions($slot);
    $media = content_dir('media', $jobId);
    if ($stored === $hash && !$apply && !is_dir($media) && !$own) {
        return 'same';
    }
    if ($own) {
        if ($stored === $hash && published_placement_caption_matches($slot['collection'], $slot['logical_key'], $text)) {
            return 'same';
        }
        if ($stored === '' && published_placement_caption_matches($slot['collection'], $slot['logical_key'], $text)) {
            if ($apply) {
                store_placement_caption_sha256($slot['collection'], $slot['logical_key'], $hash);
            }
            return 'same';
        }
    } elseif (published_caption_text_matches($jobId, $text)) {
        if ($apply && $stored !== $hash) {
            store_placement_caption_sha256($slot['collection'], $slot['logical_key'], $hash);
        }
        return 'same';
    }
    if (!$apply) {
        return 'updated';
    }
    save_placement_caption_track($jobId, $slot['collection'], $slot['logical_key'], 'en', $file['raw']);
    store_placement_caption_sha256($slot['collection'], $slot['logical_key'], $hash);
    return 'updated';
}

// Dry-run has not created the key yet. A new key inherits the job captions, so
// the preview compares the prepared file with the track that key would play.
/**
 * @return 'same'|'updated'
 */
function preview_prepared_placement_captions(string $jobId, string $collection, string $key, string $path): string
{
    $slot = placement_slot($collection, $key);
    if (is_array($slot) && (string) $slot['job_id'] === $jobId) {
        return sync_prepared_placement_captions($jobId, $collection, $key, $path, false);
    }
    $file = caption_file_bytes($path);
    if ($file === null) {
        throw new RuntimeException('Could not read prepared captions');
    }
    $text = caption_vtt_text($file['raw']);
    if (is_array($slot) && placement_uses_own_captions($slot)) {
        return published_placement_caption_matches($slot['collection'], $slot['logical_key'], $text) ? 'same' : 'updated';
    }
    return published_caption_text_matches($jobId, $text) ? 'same' : 'updated';
}

function caption_edit_key(string $jobId, string $collection, string $requested): string
{
    if ($collection === '') {
        return '';
    }
    $keys = [];
    $statement = db()->prepare('SELECT logical_key FROM placements WHERE collection = ? AND job_id = ? ORDER BY logical_key');
    $statement->execute([$collection, $jobId]);
    foreach ($statement->fetchAll() as $row) {
        if (is_array($row) && is_string($row['logical_key'] ?? null) && $row['logical_key'] !== '') {
            $keys[] = $row['logical_key'];
        }
    }
    if ($requested !== '') {
        $want = canonical_key($collection, $requested);
        foreach ($keys as $key) {
            if (strcasecmp($key, $want) === 0) {
                return $key;
            }
        }
        throw new InvalidArgumentException('That key does not point at this video');
    }
    return count($keys) === 1 ? $keys[0] : '';
}

/**
 * @return array{size:int,mtime:int,inode:int}|null
 */
function collection_file_stamp(string $path): ?array
{
    clearstatcache(true, $path);
    if (!is_file($path)) {
        return null;
    }
    $size = filesize($path);
    $mtime = filemtime($path);
    $inode = fileinode($path);
    if ($size === false || $mtime === false || $inode === false) {
        return null;
    }
    return ['size' => (int) $size, 'mtime' => (int) $mtime, 'inode' => (int) $inode];
}

/**
 * @return array<string, mixed>
 */
function stored_job(string $id): array
{
    $job = job_by_id($id);
    if ($job === null) {
        throw new RuntimeException('Could not read the job');
    }
    return $job;
}

/**
 * Hash and, when needed, copy the source. The job row is written later, under the lock.
 *
 * @return array{destination:string,stamp:array{size:int,mtime:int,inode:int},id:string,original:string,title:string,captions:bool,wroteFile:bool}
 */
function prepare_job_file(string $source, string $original, string $title, bool $captions, ?string $collectionsRel): array
{
    require_media_mount();
    $real = realpath($source);
    if ($real === false || !is_file($real) || !is_readable($real)) {
        throw new RuntimeException('Could not read source file');
    }

    $wroteFile = false;
    if (path_in_collections($real)) {
        if (collection_slug_of_path($real) === null) {
            throw new InvalidArgumentException('Choose a collection');
        }
        $destination = $real;
    } elseif ($collectionsRel !== null && $collectionsRel !== '') {
        $collectionsRel = collections_relative($collectionsRel);
        $parts = explode('/', $collectionsRel, 2);
        $slug = collection_by_slug($parts[0]);
        $rest = $parts[1] ?? '';
        if (!$slug || $rest === '') {
            throw new InvalidArgumentException('Unknown collection');
        }
        $collectionsRel = $slug['slug'] . '/' . $rest;
        $replaced = is_file(collections_root() . '/' . $collectionsRel);
        $destination = place_collection_file($real, $collectionsRel);
        $wroteFile = !$replaced;
    } else {
        throw new InvalidArgumentException('Choose a collection');
    }

    $stamp = collection_file_stamp($destination);
    if ($stamp === null) {
        throw new RuntimeException('Could not read source file');
    }
    $id = hash_file('sha256', $destination);
    if ($id === false) {
        throw new RuntimeException('Could not hash source file');
    }
    return [
        'destination' => $destination,
        'stamp' => $stamp,
        'id' => $id,
        'original' => $original,
        'title' => $title,
        'captions' => $captions,
        'wroteFile' => $wroteFile,
    ];
}

/**
 * The job row and its logical key commit together. A new copy is removed if that commit fails.
 *
 * @param array{destination:string,stamp:array{size:int,mtime:int,inode:int},id:string,original:string,title:string,captions:bool,wroteFile:bool} $prepared
 * @return array{job:array<string,mixed>,placement:?array{collection:string,logical_key:string,created:bool,replaced:bool,pending:bool}}
 */
function commit_job(array $prepared, string $collection, string $key): array
{
    return with_job_lock(function () use ($prepared, $collection, $key): array {
        if (collection_file_stamp($prepared['destination']) !== $prepared['stamp']) {
            throw new ConflictException('That file changed. Try again.');
        }
        try {
            return db_atomic(function () use ($prepared, $collection, $key): array {
                $job = write_job_row($prepared, $collection);
                $placement = null;
                if ($collection !== '' && $key !== '') {
                    $placement = assign_placement($job['id'], $collection, $key);
                }
                return ['job' => $job, 'placement' => $placement];
            });
        } catch (Throwable $error) {
            if ($prepared['wroteFile'] && !$error instanceof ConflictException && is_file($prepared['destination'])) {
                @unlink($prepared['destination']);
            }
            throw $error;
        }
    });
}

/**
 * A file already in a collection folder is the copy the worker reads.
 * The owning collection may update the job. Any other collection gets the
 * row unchanged, and a placement does not change the owner. A finished match
 * keeps its encode. A failed match is queued again by the owner.
 *
 * @param array{destination:string,stamp:array{size:int,mtime:int,inode:int},id:string,original:string,title:string,captions:bool,wroteFile:bool} $prepared
 * @return array<string, mixed>
 */
function write_job_row(array $prepared, string $collection = ''): array
{
    $destination = $prepared['destination'];
    $id = $prepared['id'];
    $bytes = $prepared['stamp']['size'];
    $original = $prepared['original'];
    $title = $prepared['title'];
    $captions = $prepared['captions'];
    $existing = job_by_id($id);
    if ($existing) {
        if ($existing['status'] === 'processing') {
            throw new ConflictException('This file is already being processed');
        }
        if (!job_collection_may_update($existing, $collection)) {
            return $existing;
        }
        $sameCaptions = (int) $existing['captions'] === ($captions ? 1 : 0);
        if ($existing['status'] === 'completed' && $sameCaptions) {
            if (path_in_collections($destination) && (string) $existing['source_path'] !== $destination) {
                $statement = db()->prepare('UPDATE jobs SET source_path=?, source_bytes=?, original_name=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
                $statement->execute([$destination, $bytes, $original, $id]);
                return stored_job($id);
            }
            return stored_job($id);
        }
        $statement = db()->prepare("UPDATE jobs SET title=?, original_name=?, source_path=?, source_bytes=?, captions=?, status='queued', stage='queued', progress=0, error=NULL, started_at=NULL, finished_at=NULL, updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $statement->execute([$title, $original, $destination, $bytes, $captions ? 1 : 0, $id]);
        return stored_job($id);
    }

    $owner = known_collection_slug($collection);
    if ($owner === null) {
        throw new InvalidArgumentException('Choose a collection');
    }
    $statement = db()->prepare('INSERT INTO jobs (id,title,original_name,source_path,source_bytes,captions,owner_collection) VALUES (?,?,?,?,?,?,?)');
    $statement->execute([$id, $title, $original, $destination, $bytes, $captions ? 1 : 0, $owner]);
    return stored_job($id);
}

/**
 * Queue a collection file and point its logical key at the job, in one commit.
 *
 * @return array{job:array<string,mixed>,placement:?array{collection:string,logical_key:string,created:bool,replaced:bool,pending:bool}}
 */
function enqueue_job_row(string $source, string $original, string $title, bool $captions, ?string $collectionsRel, string $collection, string $key): array
{
    return commit_job(prepare_job_file($source, $original, $title, $captions, $collectionsRel), $collection, $key);
}

// Cron remains the backstop. This only helps when nothing is already rendering.
/**
 * @return array<string, mixed>
 */
function enqueue_file(string $source, string $original, string $title, bool $captions, ?string $collectionsRel, string $collection, string $key): array
{
    $result = enqueue_job_row($source, $original, $title, $captions, $collectionsRel, $collection, $key);
    $public = public_job(stored_job((string) $result['job']['id']));
    if ($public['status'] === 'queued') {
        start_worker();
    }
    return $public;
}

// A video already sitting in a collection. The path is relative to that folder.
function collection_source_file(string $slug, string $relative): string
{
    $slug = require_collection($slug);
    $relative = collections_relative($relative);
    $root = ensure_collection_dir($slug);
    $real = realpath($root . '/' . $relative);
    if ($real === false || !is_file($real) || !is_readable($real) || !str_starts_with($real, $root . '/')) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    return $real;
}

// Titles and logical keys from media.yaml in the collection and one folder down.
// A broken catalog is skipped. The videos still list, without those names.
function collection_catalog_meta(string $collectionDir): array
{
    $catalogs = [];
    if (is_file($collectionDir . '/media.yaml')) {
        $catalogs[] = $collectionDir . '/media.yaml';
    }
    $nested = [];
    $handle = opendir($collectionDir);
    if ($handle !== false) {
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $yaml = $collectionDir . '/' . $name . '/media.yaml';
            if (is_file($yaml)) {
                $nested[] = $yaml;
            }
        }
        closedir($handle);
    }
    sort($nested, SORT_STRING);
    $meta = [];
    foreach (array_merge($catalogs, $nested) as $catalog) {
        $text = file_get_contents($catalog);
        if (!is_string($text)) {
            continue;
        }
        try {
            $doc = parse_media_yaml($text);
        } catch (InvalidArgumentException) {
            continue;
        }
        if (!isset($doc['entries']) || !is_array($doc['entries'])) {
            continue;
        }
        $courseDir = dirname($catalog);
        $prefix = $courseDir === $collectionDir ? '' : substr($courseDir, strlen($collectionDir) + 1) . '/';
        foreach ($doc['entries'] as $raw => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $relative = str_replace('\\', '/', trim((string) $raw));
            if (str_starts_with($relative, './')) {
                $relative = substr($relative, 2);
            }
            if ($relative === '' || str_starts_with($relative, '/')) {
                continue;
            }
            try {
                $relative = collections_relative($prefix . $relative);
            } catch (InvalidArgumentException) {
                continue;
            }
            $title = trim(is_scalar($entry['title'] ?? null) ? (string) $entry['title'] : '');
            $key = trim(is_scalar($entry['logical_key'] ?? null) ? (string) $entry['logical_key'] : '');
            $meta[$relative] = ['title' => $title, 'logical_key' => $key];
        }
    }
    return $meta;
}

// A yaml key already placed in this collection. A blank key uses the file path.
function catalog_logical_key(string $relative, string $named): string
{
    $named = trim($named);
    try {
        return $named !== '' ? placement_token($named) : logical_key_from_path($relative);
    } catch (InvalidArgumentException) {
        return '';
    }
}

// utf8mb4_unicode_ci treats Intro and intro as the same key. PHP array lookups do not.
function placement_lookup_key(string $key): string
{
    return strtolower($key);
}

// Queued, processing, or completed, and a recorded length that matches the file.
/**
 * @param array{status?:mixed,source_bytes?:mixed} $job
 */
function catalog_job_covers_file(array $job, int $size): bool
{
    if (!in_array((string) ($job['status'] ?? ''), ['queued', 'processing', 'completed'], true)) {
        return false;
    }
    if (($job['source_bytes'] ?? null) === null) {
        return false;
    }
    return (int) $job['source_bytes'] === $size;
}

// A path job still describes this file when it is live and the length is unknown or the same.
/**
 * @param array{status?:mixed,bytes?:mixed}|null $job
 */
function catalog_path_job_describes_file(?array $job, int $size): bool
{
    if ($job === null) {
        return false;
    }
    if (!in_array((string) ($job['status'] ?? ''), ['queued', 'processing', 'completed'], true)) {
        return false;
    }
    if (($job['bytes'] ?? null) === null) {
        return true;
    }
    return (int) $job['bytes'] === $size;
}

/**
 * Placements in this collection, with the job each key plays and any waiting replacement.
 *
 * @return array<string, array{id:string,status:string,bytes:?int,when:int,next_id:?string,next_status:?string,next_bytes:?int,next_when:int}>
 */
function collection_placement_jobs(string $slug): array
{
    $statement = db()->prepare(
        'SELECT p.logical_key, p.job_id, p.next_job_id,
                j.status, j.source_bytes, UNIX_TIMESTAMP(j.finished_at) AS finished, UNIX_TIMESTAMP(j.updated_at) AS updated,
                n.status AS next_status, n.source_bytes AS next_bytes,
                UNIX_TIMESTAMP(n.finished_at) AS next_finished, UNIX_TIMESTAMP(n.updated_at) AS next_updated
         FROM placements p
         INNER JOIN jobs j ON j.id = p.job_id
         LEFT JOIN jobs n ON n.id = p.next_job_id
         WHERE p.collection = ?'
    );
    $statement->execute([$slug]);
    $placed = [];
    foreach ($statement->fetchAll() as $row) {
        $nextId = is_string($row['next_job_id'] ?? null) && $row['next_job_id'] !== '' ? $row['next_job_id'] : null;
        $placed[placement_lookup_key((string) $row['logical_key'])] = [
            'id' => (string) $row['job_id'],
            'status' => (string) $row['status'],
            'bytes' => $row['source_bytes'] === null ? null : (int) $row['source_bytes'],
            'when' => $row['finished'] !== null ? (int) $row['finished'] : (int) $row['updated'],
            'next_id' => $nextId,
            'next_status' => $nextId === null ? null : (string) ($row['next_status'] ?? ''),
            'next_bytes' => $nextId === null || $row['next_bytes'] === null ? null : (int) $row['next_bytes'],
            'next_when' => $nextId === null ? 0 : ($row['next_finished'] !== null ? (int) $row['next_finished'] : (int) $row['next_updated']),
        ];
    }
    return $placed;
}

/**
 * The placed job that matches this file length, preferring a waiting replacement.
 *
 * @param array{id:string,status:string,bytes:?int,when:int,next_id:?string,next_status:?string,next_bytes:?int,next_when:int}|null $placed
 * @return array{when:int,busy:bool,status:string,bytes:?int,id:string}|null
 */
function catalog_placement_job(?array $placed, int $size): ?array
{
    if ($placed === null) {
        return null;
    }
    if ($placed['next_id'] !== null && catalog_job_covers_file(['status' => $placed['next_status'], 'source_bytes' => $placed['next_bytes']], $size)) {
        $status = (string) $placed['next_status'];
        return [
            'when' => $placed['next_when'],
            'busy' => in_array($status, ['queued', 'processing'], true),
            'status' => $status,
            'bytes' => $placed['next_bytes'],
            'id' => $placed['next_id'],
        ];
    }
    if (!catalog_job_covers_file(['status' => $placed['status'], 'source_bytes' => $placed['bytes']], $size)) {
        return null;
    }
    return [
        'when' => $placed['when'],
        'busy' => in_array($placed['status'], ['queued', 'processing'], true),
        'status' => $placed['status'],
        'bytes' => $placed['bytes'],
        'id' => $placed['id'],
    ];
}

// Name, length, and placement. A file is new when it is in the folder and neither
// a job at that path nor this collection's key covers that byte length. Process still hashes.
function collection_catalog_census(string $slug): array
{
    $slug = require_collection($slug);
    $base = realpath(collections_root() . '/' . $slug);
    $counts = ['new' => 0, 'missing' => 0];
    if ($base === false) {
        return $counts;
    }
    $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base . '/');
    $statement = db()->prepare('SELECT id, source_path, status, source_bytes FROM jobs WHERE source_path LIKE ? ESCAPE \'\\\\\'');
    $statement->execute([$prefix . '%']);
    $jobs = [];
    foreach ($statement->fetchAll() as $row) {
        $jobs[(string) $row['source_path']][] = $row;
    }
    $placed = collection_placement_jobs($slug);
    $named = collection_catalog_meta($base);
    $extensions = video_extensions();
    $stamp = db()->prepare('UPDATE jobs SET source_bytes=? WHERE id=? AND source_bytes IS NULL');
    foreach ($named as $relative => $meta) {
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($extension, $extensions, true)) {
            continue;
        }
        $path = $base . '/' . $relative;
        if (is_link($path) || !is_file($path)) {
            $counts['missing']++;
            continue;
        }
        $real = realpath($path);
        $size = $real === false ? false : filesize($real);
        if ($real === false || $size === false || !str_starts_with($real, $base . '/')) {
            $counts['missing']++;
            continue;
        }
        $known = false;
        foreach ($jobs[$real] ?? [] as $job) {
            if (!in_array((string) $job['status'], ['queued', 'processing', 'completed'], true)) {
                continue;
            }
            if ($job['source_bytes'] === null) {
                $stamp->execute([(int) $size, $job['id']]);
                $known = true;
                break;
            }
            if ((int) $job['source_bytes'] === (int) $size) {
                $known = true;
                break;
            }
        }
        if (!$known) {
            $key = collection_file_logical_key($named, $relative);
            $known = $key !== '' && catalog_placement_job($placed[placement_lookup_key($key)] ?? null, (int) $size) !== null;
        }
        if (!$known) {
            $counts['new']++;
        }
    }
    return $counts;
}

function catalog_census_text(array $census): string
{
    $new = (int) ($census['new'] ?? 0);
    $missing = (int) ($census['missing'] ?? 0);
    $text = $new === 0
        ? 'No videos need processing.'
        : $new . ($new === 1 ? ' video needs processing.' : ' videos need processing.');
    if ($missing > 0) {
        $text .= ' ' . $missing . ' named ' . ($missing === 1 ? 'file is' : 'files are') . ' not in the folder.';
    }
    return $text;
}

// Jobs whose source file is already inside this collection. The menu uses this so an
// encoded video is not offered for encoding again. A newer mtime means the file changed.
// status is the job that matters: one that is running, otherwise the newest.
/**
 * @return array<string, array{when:int,busy:bool,status:string,bytes:?int,id:string}>
 */
function collection_handled_paths(string $base): array
{
    $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base . '/');
    $statement = db()->prepare('SELECT id, source_path, status, source_bytes, UNIX_TIMESTAMP(finished_at) AS finished, UNIX_TIMESTAMP(updated_at) AS updated FROM jobs WHERE source_path LIKE ?');
    $statement->execute([$prefix . '%']);
    $handled = [];
    foreach ($statement->fetchAll() as $row) {
        $path = (string) $row['source_path'];
        $when = $row['finished'] !== null ? (int) $row['finished'] : (int) $row['updated'];
        $busy = in_array((string) $row['status'], ['queued', 'processing'], true);
        $info = [
            'when' => $when,
            'busy' => $busy,
            'status' => (string) $row['status'],
            'bytes' => $row['source_bytes'] === null ? null : (int) $row['source_bytes'],
            'id' => (string) $row['id'],
        ];
        if (!isset($handled[$path])) {
            $handled[$path] = $info;
            continue;
        }
        $handled[$path] = collection_job_prefer($handled[$path], $info);
    }
    return $handled;
}

/**
 * A running job wins. Otherwise the newer one wins. busy stays true if either is running.
 *
 * @param array{when:int,busy:bool,status:string,bytes:?int,id:string} $left
 * @param array{when:int,busy:bool,status:string,bytes:?int,id:string} $right
 * @return array{when:int,busy:bool,status:string,bytes:?int,id:string}
 */
function collection_job_prefer(array $left, array $right): array
{
    $rank = ['processing' => 3, 'queued' => 2];
    $leftRank = $rank[$left['status']] ?? 1;
    $rightRank = $rank[$right['status']] ?? 1;
    $chosen = $rightRank > $leftRank || ($rightRank === $leftRank && $right['when'] >= $left['when']) ? $right : $left;
    return [
        'when' => $chosen['when'],
        'busy' => $left['busy'] || $right['busy'],
        'status' => $chosen['status'],
        'bytes' => $chosen['bytes'],
        'id' => $chosen['id'],
    ];
}

/**
 * What the file list should say about jobs for this path. A video with no job
 * says None. A folder says Queued or Processing when something inside is
 * running, and Has jobs when the jobs are already finished.
 *
 * @param array<string, array{when:int,busy:bool,status:string,bytes:?int,id:string}> $jobs
 * @return array{job:string,job_state:string,job_id:string}
 */
function collection_job_mark(array $jobs, string $real, bool $directory, int $bytes, bool $video): array
{
    $best = null;
    foreach ($jobs as $path => $info) {
        $inside = $directory ? ($path === $real || str_starts_with($path, $real . '/')) : $path === $real;
        if (!$inside) {
            continue;
        }
        $best = $best === null ? $info : collection_job_prefer($best, $info);
    }
    $blank = ['job' => '', 'job_state' => '', 'job_id' => ''];
    if ($best === null) {
        return $video ? ['job' => 'None', 'job_state' => 'none', 'job_id' => ''] : $blank;
    }
    if ($directory) {
        if ($best['status'] === 'processing') {
            return ['job' => 'Processing', 'job_state' => 'processing', 'job_id' => ''];
        }
        if ($best['status'] === 'queued') {
            return ['job' => 'Queued', 'job_state' => 'queued', 'job_id' => ''];
        }
        return ['job' => 'Has jobs', 'job_state' => 'jobs', 'job_id' => ''];
    }
    if (!$best['busy'] && $best['bytes'] !== null && $bytes !== $best['bytes']) {
        return ['job' => 'Changed', 'job_state' => 'changed', 'job_id' => ''];
    }
    $labels = [
        'queued' => 'Queued',
        'processing' => 'Processing',
        'completed' => 'Completed',
        'failed' => 'Failed',
    ];
    $status = $best['status'];
    return [
        'job' => $labels[$status] ?? ucfirst($status),
        'job_state' => isset($labels[$status]) ? $status : 'jobs',
        'job_id' => $status === 'completed' ? $best['id'] : '',
    ];
}

// A media.yaml in the collection, or one folder down, means the yaml drives that collection.
function collection_has_catalog(string $slug): bool
{
    $slug = require_collection($slug);
    $root = collections_root() . '/' . $slug;
    if (!is_dir($root)) {
        return false;
    }
    $base = realpath($root);
    if ($base === false) {
        return false;
    }
    if (is_file($base . '/media.yaml')) {
        return true;
    }
    $handle = opendir($base);
    if ($handle === false) {
        return false;
    }
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        if (is_file($base . '/' . $name . '/media.yaml')) {
            closedir($handle);
            return true;
        }
    }
    closedir($handle);
    return false;
}

// Videos in the collection that do not already have a job. Dropping a file here does not queue it.
function video_extensions(): array
{
    return ['mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mpg', 'mpeg'];
}

function list_collection_files(string $slug): array
{
    $slug = require_collection($slug);
    $root = collections_root() . '/' . $slug;
    if (!is_dir($root)) {
        return [];
    }
    $base = realpath($root);
    if ($base === false) {
        return [];
    }
    $named = collection_catalog_meta($base);
    $handled = collection_handled_paths($base);
    $placed = collection_placement_jobs($slug);
    $extensions = video_extensions();
    $paths = [];
    $stack = [$base];
    while ($stack !== []) {
        $dir = array_pop($stack);
        $handle = opendir($dir);
        if ($handle === false) {
            continue;
        }
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $stack[] = $path;
                continue;
            }
            if (!is_file($path) || str_ends_with($name, '.partial')) {
                continue;
            }
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($extension, $extensions, true)) {
                continue;
            }
            $real = realpath($path);
            if ($real === false || !is_readable($real) || !str_starts_with($real, $base . '/')) {
                continue;
            }
            $paths[] = $real;
        }
        closedir($handle);
    }
    sort($paths, SORT_STRING);
    $files = [];
    foreach ($paths as $real) {
        $known = $handled[$real] ?? null;
        $mtime = (int) (filemtime($real) ?: 0);
        $relative = substr($real, strlen($base) + 1);
        $size = (int) (filesize($real) ?: 0);
        if (catalog_path_job_describes_file($known, $size) && ($known['busy'] || $known['when'] >= $mtime)) {
            continue;
        }
        $key = collection_file_logical_key($named, $relative);
        $pathStillCurrent = catalog_path_job_describes_file($known, $size);
        if (!$pathStillCurrent && $key !== '' && catalog_placement_job($placed[placement_lookup_key($key)] ?? null, $size) !== null) {
            continue;
        }
        $meta = $named[$relative] ?? ['title' => '', 'logical_key' => ''];
        $title = (string) $meta['title'];
        $shown = ($title !== '' ? $title . ' — ' : '') . $relative;
        $files[] = [
            'path' => $relative,
            'bytes' => $size,
            'title' => $title,
            'logical_key' => (string) $meta['logical_key'],
            'label' => $shown . ' (' . format_bytes($size) . ')',
        ];
    }
    return $files;
}

/**
 * Every file in the collection folder. A video that already has a job is still
 * listed. Dotfiles and half-written uploads are not.
 *
 * @return list<array{path:string,bytes:int,busy:bool}>
 */
function collection_stored_files(string $slug): array
{
    $slug = require_collection($slug);
    $root = collections_root() . '/' . $slug;
    if (!is_dir($root)) {
        return [];
    }
    $base = realpath($root);
    if ($base === false) {
        return [];
    }
    $busy = [];
    foreach (collection_handled_paths($base) as $path => $info) {
        if (!$info['busy']) {
            continue;
        }
        $busy[(string) $path] = true;
        $realBusy = realpath((string) $path);
        if ($realBusy !== false) {
            $busy[$realBusy] = true;
        }
    }
    $paths = [];
    $stack = [$base];
    while ($stack !== []) {
        $dir = array_pop($stack);
        $handle = opendir($dir);
        if ($handle === false) {
            continue;
        }
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $stack[] = $path;
                continue;
            }
            if (!is_file($path) || str_ends_with($name, '.partial')) {
                continue;
            }
            $real = realpath($path);
            if ($real === false || !is_readable($real) || !str_starts_with($real, $base . '/')) {
                continue;
            }
            $paths[] = $real;
        }
        closedir($handle);
    }
    sort($paths, SORT_STRING);
    $files = [];
    foreach ($paths as $real) {
        $files[] = [
            'path' => substr($real, strlen($base) + 1),
            'bytes' => (int) (filesize($real) ?: 0),
            'busy' => isset($busy[$real]),
        ];
    }
    return $files;
}

// Name and length still decide a larger file. At or under this size, the upload
// check also compares SHA-256, so a same-length edit is sent.
const COLLECTION_HASH_MAX_BYTES = 2 * 1024 * 1024;

/**
 * SHA-256 for the named files that are stored and within the check threshold.
 * A missing path, a link, or a larger file is left out.
 *
 * @param list<string> $paths
 * @return list<array{path:string,sha256:string}>
 */
function collection_file_hashes(string $slug, array $paths): array
{
    $slug = require_collection($slug);
    $base = realpath(collections_root() . '/' . $slug);
    if ($base === false || !is_dir($base)) {
        return [];
    }
    $seen = [];
    $files = [];
    foreach ($paths as $relative) {
        if (isset($seen[$relative])) {
            continue;
        }
        $seen[$relative] = true;
        try {
            $stored = collections_relative($relative);
        } catch (InvalidArgumentException) {
            continue;
        }
        $path = $base . '/' . $stored;
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $real = realpath($path);
        if ($real === false || !is_readable($real) || !str_starts_with($real, $base . '/')) {
            continue;
        }
        $bytes = filesize($real);
        if ($bytes === false || $bytes > COLLECTION_HASH_MAX_BYTES) {
            continue;
        }
        $hash = hash_file('sha256', $real);
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            continue;
        }
        $files[] = ['path' => $stored, 'sha256' => $hash];
    }
    return $files;
}

// True when a queued or processing job is using this path, or a file inside it.
/** @param list<string> $busy */
function collection_path_busy(array $busy, string $real, bool $directory): bool
{
    foreach ($busy as $path) {
        if ($path === $real || ($directory && str_starts_with($path, $real . '/'))) {
            return true;
        }
    }
    return false;
}

// Key for a collection file: media.yaml when it names one, otherwise the path.
/**
 * @param array<string, array{title?:mixed,logical_key?:mixed}> $named
 */
function collection_file_logical_key(array $named, string $relative): string
{
    return catalog_logical_key($relative, (string) ($named[$relative]['logical_key'] ?? ''));
}

/**
 * Mark videos under this folder whose collection key already points at a matching job.
 * The walk stays inside the folder being listed, including its subfolders, so a parent
 * folder can still say Has jobs.
 *
 * @param array<string, array{title:string,logical_key:string}> $named
 * @param array<string, array{id:string,status:string,bytes:?int,when:int,next_id:?string,next_status:?string,next_bytes:?int,next_when:int}> $placed
 * @param array<string, array{when:int,busy:bool,status:string,bytes:?int,id:string}> $jobs
 */
function collection_overlay_placed_videos(string $base, string $dir, array $named, array $placed, array &$jobs): void
{
    $handle = opendir($dir);
    if ($handle === false) {
        return;
    }
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path)) {
            continue;
        }
        if (is_dir($path)) {
            collection_overlay_placed_videos($base, $path, $named, $placed, $jobs);
            continue;
        }
        if (!is_file($path) || str_ends_with($name, '.partial')) {
            continue;
        }
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), video_extensions(), true)) {
            continue;
        }
        $placedReal = realpath($path);
        $placedSize = $placedReal === false ? false : filesize($placedReal);
        if ($placedReal === false || $placedSize === false || !str_starts_with($placedReal, $base . '/')) {
            continue;
        }
        $existing = $jobs[$placedReal] ?? $jobs[$path] ?? null;
        if (catalog_path_job_describes_file($existing, (int) $placedSize)) {
            continue;
        }
        $relative = substr($placedReal, strlen($base) + 1);
        $key = collection_file_logical_key($named, $relative);
        $info = $key === '' ? null : catalog_placement_job($placed[placement_lookup_key($key)] ?? null, (int) $placedSize);
        if ($info !== null) {
            $jobs[$placedReal] = $info;
        }
    }
    closedir($handle);
}

/**
 * One folder of the collection. path is where the listing landed. A missing
 * folder walks up to a folder that is still there.
 *
 * @return array{path:string,entries:list<array{kind:string,name:string,path:string,bytes:int,busy:bool,open:string,enqueue:bool,job:string,job_state:string,job_id:string}>}
 */
function collection_folder(string $slug, string $relative = ''): array
{
    $slug = require_collection($slug);
    $root = collections_root() . '/' . $slug;
    $empty = ['path' => '', 'entries' => []];
    if (!is_dir($root)) {
        return $empty;
    }
    $base = realpath($root);
    if ($base === false) {
        return $empty;
    }
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative !== '') {
        $relative = collections_relative($relative);
    }
    while ($relative !== '') {
        $candidate = $base . '/' . $relative;
        if (!is_link($candidate) && is_dir($candidate)) {
            break;
        }
        $parent = dirname($relative);
        $relative = $parent === '.' || $parent === '/' ? '' : $parent;
    }
    $dir = $relative === '' ? $base : $base . '/' . $relative;
    $real = realpath($dir);
    if ($real === false || ($real !== $base && !str_starts_with($real, $base . '/'))) {
        return $empty;
    }
    $busy = [];
    $jobs = [];
    foreach (collection_handled_paths($base) as $path => $info) {
        $jobs[(string) $path] = $info;
        $realJob = realpath((string) $path);
        if ($realJob !== false) {
            $jobs[$realJob] = isset($jobs[$realJob]) ? collection_job_prefer($jobs[$realJob], $info) : $info;
        }
        if (!$info['busy']) {
            continue;
        }
        $busy[] = (string) $path;
        if ($realJob !== false) {
            $busy[] = $realJob;
        }
    }
    $named = collection_catalog_meta($base);
    $placed = collection_placement_jobs($slug);
    collection_overlay_placed_videos($base, $real, $named, $placed, $jobs);
    $entries = [];
    $handle = opendir($real);
    if ($handle === false) {
        return ['path' => $relative, 'entries' => []];
    }
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        $path = $real . '/' . $name;
        if (is_link($path)) {
            continue;
        }
        $child = $relative === '' ? $name : $relative . '/' . $name;
        $realChild = realpath($path);
        $located = $realChild !== false ? $realChild : $path;
        if (is_dir($path)) {
            $mark = collection_job_mark($jobs, $located, true, 0, false);
            $entries[] = [
                'kind' => 'dir',
                'name' => $name,
                'path' => $child,
                'bytes' => 0,
                'busy' => collection_path_busy($busy, $path, true),
                'open' => '',
                'enqueue' => false,
                'job' => $mark['job'],
                'job_state' => $mark['job_state'],
                'job_id' => $mark['job_id'],
            ];
            continue;
        }
        if (!is_file($path) || str_ends_with($name, '.partial')) {
            continue;
        }
        $video = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), video_extensions(), true);
        $mark = collection_job_mark($jobs, $located, false, (int) (filesize($path) ?: 0), $video);
        $entries[] = [
            'kind' => 'file',
            'name' => $name,
            'path' => $child,
            'bytes' => (int) (filesize($path) ?: 0),
            'busy' => collection_path_busy($busy, $path, false),
            'open' => collection_file_open($name),
            'enqueue' => $video,
            'job' => $mark['job'],
            'job_state' => $mark['job_state'],
            'job_id' => $mark['job_id'],
        ];
    }
    closedir($handle);
    usort($entries, static function (array $a, array $b): int {
        if ($a['kind'] !== $b['kind']) {
            return $a['kind'] === 'dir' ? -1 : 1;
        }
        return strnatcasecmp($a['name'], $b['name']);
    });
    return ['path' => $relative, 'entries' => $entries];
}

// Remove one file from the collection folder. A published video stays.
// A queued or processing job still needs the file, so that delete is refused.
function delete_collection_file(string $slug, string $relative): string
{
    $slug = require_collection($slug);
    $relative = collections_relative($relative);
    return with_job_lock(function () use ($slug, $relative): string {
        return db_atomic(function () use ($slug, $relative): string {
            return delete_collection_file_locked($slug, $relative);
        });
    });
}

function delete_collection_file_locked(string $slug, string $relative): string
{
    require_media_mount();
    $base = realpath(collections_root() . '/' . $slug);
    if ($base === false || !is_dir($base)) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $dest = $base . '/' . $relative;
    if (is_link($dest) || !is_file($dest)) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $real = realpath($dest);
    if ($real === false || !str_starts_with($real, $base . '/')) {
        throw new RuntimeException('Refusing to delete outside the collection');
    }
    foreach (collection_handled_paths($base) as $path => $info) {
        if (!$info['busy']) {
            continue;
        }
        $busyReal = realpath((string) $path);
        if ((string) $path === $real || $busyReal === $real) {
            throw new ConflictException('A job is using this file');
        }
    }
    if (!unlink($real)) {
        throw new RuntimeException('Could not delete the file');
    }
    $parent = dirname($real);
    while ($parent !== $base && str_starts_with($parent, $base . '/')) {
        if (is_link($parent)) {
            break;
        }
        $scan = scandir($parent);
        if ($scan === false || count($scan) !== 2) {
            break;
        }
        if (!rmdir($parent)) {
            break;
        }
        $parent = dirname($parent);
    }
    return $relative;
}

// view for text such as yaml and srt. download for video and anything else.
function collection_file_open(string $name): string
{
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $text = ['yaml', 'yml', 'txt', 'srt', 'vtt', 'md', 'json', 'csv', 'log'];
    return in_array($extension, $text, true) ? 'view' : 'download';
}

// The real file inside this collection. Hidden names and links are refused.
function collection_owned_file(string $slug, string $relative): string
{
    require_media_mount();
    $slug = require_collection($slug);
    $relative = collections_relative($relative);
    foreach (explode('/', $relative) as $part) {
        if (str_starts_with($part, '.') || str_ends_with($part, '.partial')) {
            throw new InvalidArgumentException('That file is not in the collection');
        }
    }
    $base = realpath(collections_root() . '/' . $slug);
    if ($base === false || !is_dir($base)) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $dest = $base . '/' . $relative;
    if (is_link($dest) || !is_file($dest)) {
        throw new InvalidArgumentException('That file is not in the collection');
    }
    $real = realpath($dest);
    if ($real === false || !str_starts_with($real, $base . '/')) {
        throw new RuntimeException('Refusing to read outside the collection');
    }
    return $real;
}

// Show a text file in the browser, or download a video. Never leaves the collection.
function send_collection_file(string $slug, string $relative, bool $download): never
{
    $real = collection_owned_file($slug, $relative);
    $name = basename($relative);
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $text = collection_file_open($name) === 'view';
    $attachment = $download || !$text;
    $types = [
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo',
        'mpg' => 'video/mpeg',
        'mpeg' => 'video/mpeg',
    ];
    $type = $text ? 'text/plain; charset=utf-8' : ($types[$extension] ?? 'application/octet-stream');
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
    if (!is_string($fallback) || $fallback === '' || $fallback === '_') {
        $fallback = 'file';
    }
    $disposition = ($attachment ? 'attachment' : 'inline')
        . '; filename="' . $fallback . '"'
        . "; filename*=UTF-8''" . rawurlencode($name);
    header('Content-Type: ' . $type);
    header('Content-Length: ' . (string) filesize($real));
    header('Content-Disposition: ' . $disposition);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (function_exists('apache_setenv')) {
        apache_setenv('no-gzip', '1');
    }
    ini_set('zlib.output_compression', '0');
    set_time_limit(0);
    readfile($real);
    exit;
}

// Make one folder inside the collection. The parent has to already be there.
function create_collection_folder(string $slug, string $relative): string
{
    $slug = require_collection($slug);
    $relative = collections_relative($relative);
    require_media_mount();
    $base = ensure_collection_dir($slug);
    foreach (explode('/', $relative) as $part) {
        if (str_starts_with($part, '.')) {
            throw new InvalidArgumentException('Invalid folder name');
        }
    }
    $dest = $base . '/' . $relative;
    if (is_link($dest)) {
        throw new InvalidArgumentException('Invalid folder name');
    }
    if (is_file($dest)) {
        throw new InvalidArgumentException('That name is already a file');
    }
    if (is_dir($dest)) {
        throw new ConflictException('That folder already exists');
    }
    $parent = dirname($dest);
    if (is_link($parent) || !is_dir($parent)) {
        throw new InvalidArgumentException('Open a folder that is still in the collection');
    }
    $parentReal = realpath($parent);
    if ($parentReal === false || ($parentReal !== $base && !str_starts_with($parentReal, $base . '/'))) {
        throw new RuntimeException('Refusing to create a folder outside the collection');
    }
    if (!mkdir($parentReal . '/' . basename($relative), 0770)) {
        throw new RuntimeException('Could not create the folder');
    }
    return $relative;
}

// Remove a folder and everything inside it. A published video stays.
// A queued or processing job anywhere inside the folder blocks the delete.
function delete_collection_folder(string $slug, string $relative): string
{
    $slug = require_collection($slug);
    $relative = collections_relative($relative);
    return with_job_lock(function () use ($slug, $relative): string {
        return db_atomic(function () use ($slug, $relative): string {
            return delete_collection_folder_locked($slug, $relative);
        });
    });
}

function delete_collection_folder_locked(string $slug, string $relative): string
{
    require_media_mount();
    $base = realpath(collections_root() . '/' . $slug);
    if ($base === false || !is_dir($base)) {
        throw new InvalidArgumentException('That folder is not in the collection');
    }
    $dest = $base . '/' . $relative;
    if (is_link($dest) || !is_dir($dest)) {
        throw new InvalidArgumentException('That folder is not in the collection');
    }
    $real = realpath($dest);
    if ($real === false || !str_starts_with($real, $base . '/')) {
        throw new RuntimeException('Refusing to delete outside the collection');
    }
    foreach (collection_handled_paths($base) as $path => $info) {
        if (!$info['busy']) {
            continue;
        }
        $busyReal = realpath((string) $path);
        $check = $busyReal !== false ? $busyReal : (string) $path;
        if ($check === $real || str_starts_with($check, $real . '/')) {
            throw new ConflictException('A job is using a file in this folder');
        }
    }
    $dirs = [$real];
    $files = [];
    $stack = [$real];
    while ($stack !== []) {
        $dir = array_pop($stack);
        $handle = opendir($dir);
        if ($handle === false) {
            throw new RuntimeException('Could not delete the folder');
        }
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                $files[] = $path;
                continue;
            }
            $dirs[] = $path;
            $stack[] = $path;
        }
        closedir($handle);
    }
    foreach ($files as $path) {
        if (!unlink($path)) {
            throw new RuntimeException('Could not delete the folder');
        }
    }
    usort($dirs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    foreach ($dirs as $dir) {
        if (!rmdir($dir)) {
            throw new RuntimeException('Could not delete the folder');
        }
    }
    $parent = dirname($real);
    while ($parent !== $base && str_starts_with($parent, $base . '/')) {
        if (is_link($parent)) {
            break;
        }
        $scan = scandir($parent);
        if ($scan === false || count($scan) !== 2) {
            break;
        }
        if (!rmdir($parent)) {
            break;
        }
        $parent = dirname($parent);
    }
    return $relative;
}

function format_bytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $size = (float) max(0, $bytes);
    $unit = 0;
    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }
    $digits = $unit === 0 || $size >= 10 ? 0 : 1;
    return number_format($size, $digits) . ' ' . $units[$unit];
}

function update_job(string $id, string $status, string $stage, float $percent, ?string $error = null): void
{
    $statement = db()->prepare('UPDATE jobs SET status=?, stage=?, progress=?, error=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([$status, $stage, max(0, min(100, $percent)), $error, $id]);
}

// Remove in-progress work, the published HLS, and the job row.
// Files under collections/ are the tenant's pre-encoded folder and are not removed here.
// A collection file that vanishes does not come through this function, so the
// published video stays until someone deletes the job on purpose.
// The caller must refuse a job that is still processing.
function delete_job(array $job): void
{
    $id = (string) $job['id'];
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid id');
    }
    require_media_mount();
    $storage = realpath(pathof('storage'));
    if ($storage === false) {
        throw new RuntimeException('Storage directory is missing');
    }
    foreach (['work', 'media'] as $kind) {
        remove_job_dir($storage, $kind, $id);
        $previous = dirname(content_dir($kind, $id)) . '/' . $id . '.previous';
        if (is_dir($previous) || is_link($previous)) {
            $real = realpath($previous);
            $prefix = $storage . '/' . $kind . '/';
            if ($real === false || !str_starts_with($real, $prefix)) {
                throw new RuntimeException('Refusing to delete outside storage');
            }
            remove_tree($real);
        }
    }
    release_job_placements($id);
    $statement = db()->prepare('DELETE FROM jobs WHERE id=?');
    $statement->execute([$id]);
    $log = job_log_path($id);
    if (is_file($log)) {
        unlink($log);
    }
}

function remove_job_dir(string $storage, string $kind, string $id): void
{
    $path = $storage . '/' . $kind . '/' . content_rel($id);
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    $real = realpath($path);
    $prefix = $storage . '/' . $kind . '/';
    if ($real === false || !str_starts_with($real, $prefix)) {
        throw new RuntimeException('Refusing to delete outside storage');
    }
    if (path_in_collections($real)) {
        throw new RuntimeException('Refusing to delete a collection file');
    }
    remove_tree($real);
}

// The worker renders into work/. This renames that finished tree onto media/.
// An older render is moved aside first, so a long transcode stays unpublished until it is complete.
function publish_staged(string $work, string $final): void
{
    $parent = dirname($final);
    if (!is_dir($parent) && !mkdir($parent, 0770, true)) {
        throw new RuntimeException('Could not create publish directory');
    }
    if (!is_dir($work)) {
        throw new RuntimeException('Staging directory is missing');
    }
    if (!file_exists($final)) {
        if (!rename($work, $final)) {
            throw new RuntimeException('Atomic publish rename failed (ensure work/media share a filesystem)');
        }
        return;
    }

    $previous = $parent . '/' . basename($final) . '.previous';
    if (file_exists($previous)) {
        $old = realpath($previous);
        if ($old !== false) {
            remove_tree($old);
        }
    }
    if (!rename($final, $previous)) {
        throw new RuntimeException('Could not move the previous render aside');
    }
    if (!rename($work, $final)) {
        @rename($previous, $final);
        throw new RuntimeException('Atomic publish rename failed (ensure work/media share a filesystem)');
    }
    $old = realpath($previous);
    if ($old !== false) {
        remove_tree($old);
    }
}

function remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        if (!unlink($path)) {
            throw new RuntimeException('Could not delete ' . $path);
        }
        return;
    }
    $items = scandir($path);
    if ($items === false) {
        throw new RuntimeException('Could not read ' . $path);
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        remove_tree($path . '/' . $item);
    }
    if (!rmdir($path)) {
        throw new RuntimeException('Could not remove ' . $path);
    }
}

// Save the inbox vocabulary prompt and replacement rules on a job.
// The worker reads these after the Dropbox folder may already have been cleared.
function job_description(array $job): ?string
{
    $description = trim((string) ($job['description'] ?? ''));
    return $description === '' ? null : $description;
}

// The inbox description. A blank value clears one that was stored earlier.
function store_job_description(string $id, string $description): void
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $description = trim($description);
    $statement = db()->prepare('UPDATE jobs SET description=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([$description === '' ? null : $description, $id]);
}

// Comma-separated tags from media.yaml, in the order they were written.
function tag_list(string $tags): array
{
    $list = [];
    foreach (explode(',', $tags) as $tag) {
        $tag = trim($tag);
        if ($tag !== '' && !in_array($tag, $list, true)) {
            $list[] = $tag;
        }
    }
    return $list;
}

function job_tags(array $job): array
{
    return tag_list((string) ($job['tags'] ?? ''));
}

// A blank value clears tags that were stored earlier.
function store_job_tags(string $id, string $tags): void
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $list = tag_list($tags);
    $statement = db()->prepare('UPDATE jobs SET tags=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([$list === [] ? null : implode(', ', $list), $id]);
}

function store_caption_context(string $id, ?string $prompt, ?string $replacements): void
{
    if (!is_content_id($id)) {
        throw new InvalidArgumentException('Invalid content id');
    }
    $prompt = $prompt === null ? '' : trim($prompt);
    $hasRules = $replacements !== null && trim($replacements) !== '';
    $statement = db()->prepare('UPDATE jobs SET caption_prompt=?, caption_replacements=?, updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $statement->execute([
        $prompt === '' ? null : $prompt,
        $hasRules ? $replacements : null,
        $id,
    ]);
}

// media.yaml as written by bootstrap-media-yaml.py: nested maps, scalars, and | blocks.
function parse_media_yaml(string $text): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
    $lines = preg_split("/\r\n|\n|\r/", $text);
    if ($lines === false) {
        throw new InvalidArgumentException('Could not read media.yaml');
    }
    $root = [];
    $stack = [['indent' => -1, 'path' => []]];
    $count = count($lines);
    $index = 0;
    while ($index < $count) {
        $line = $lines[$index];
        $lineNo = $index + 1;
        if (trim($line) === '' || preg_match('/^\s*#/', $line) || trim($line) === '---' || trim($line) === '...') {
            $index++;
            continue;
        }
        if (preg_match('/^\t/', $line) || preg_match('/^ *\t/', $line)) {
            throw new InvalidArgumentException('line ' . $lineNo . ': tabs are not allowed in indentation');
        }
        if (!preg_match('/^( *)(.+?):(.*)$/', $line, $matches)) {
            throw new InvalidArgumentException('line ' . $lineNo . ': expected key: value');
        }
        $indent = strlen($matches[1]);
        $key = rtrim($matches[2]);
        if ($key === '') {
            throw new InvalidArgumentException('line ' . $lineNo . ': empty key');
        }
        while (count($stack) > 1 && $stack[array_key_last($stack)]['indent'] >= $indent) {
            array_pop($stack);
        }
        $parent = $stack[array_key_last($stack)]['path'];
        $rest = trim($matches[3]);
        if (preg_match('/^\|([-+]?)[0-9]?$/', $rest, $block)) {
            $index++;
            $blockLines = [];
            $blockIndent = null;
            while ($index < $count) {
                $candidate = $lines[$index];
                if (trim($candidate) === '') {
                    $blockLines[] = '';
                    $index++;
                    continue;
                }
                if (preg_match('/^\t/', $candidate)) {
                    throw new InvalidArgumentException('line ' . ($index + 1) . ': tabs are not allowed in indentation');
                }
                if (!preg_match('/^( *)(.*)$/', $candidate, $parts)) {
                    break;
                }
                $contentIndent = strlen($parts[1]);
                if ($blockIndent === null) {
                    if ($contentIndent <= $indent) {
                        break;
                    }
                    $blockIndent = $contentIndent;
                }
                if ($contentIndent < $blockIndent) {
                    break;
                }
                $blockLines[] = substr($candidate, $blockIndent);
                $index++;
            }
            $value = implode("\n", $blockLines);
            $chomp = $block[1];
            if ($chomp === '-') {
                $value = rtrim($value, "\n");
            } elseif ($chomp !== '+') {
                $value = rtrim($value, "\n");
                if ($blockLines !== []) {
                    $value .= "\n";
                }
            }
            yaml_assign($root, $parent, $key, $value);
            continue;
        }
        if ($rest === '') {
            $nextIndent = yaml_next_indent($lines, $index + 1);
            if ($nextIndent !== null && $nextIndent > $indent) {
                yaml_assign($root, $parent, $key, []);
                $stack[] = ['indent' => $indent, 'path' => array_merge($parent, [$key])];
            } else {
                yaml_assign($root, $parent, $key, null);
            }
            $index++;
            continue;
        }
        yaml_assign($root, $parent, $key, yaml_scalar($rest, $lineNo));
        $index++;
    }
    return $root;
}

function yaml_next_indent(array $lines, int $start): ?int
{
    $count = count($lines);
    for ($index = $start; $index < $count; $index++) {
        $line = $lines[$index];
        if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
            continue;
        }
        if (!preg_match('/^( *)\S/', $line, $matches)) {
            return 0;
        }
        return strlen($matches[1]);
    }
    return null;
}

function yaml_assign(array &$root, array $parentPath, string $key, mixed $value): void
{
    $node = &$root;
    foreach ($parentPath as $segment) {
        if (!array_key_exists($segment, $node) || !is_array($node[$segment])) {
            $node[$segment] = [];
        }
        $node = &$node[$segment];
    }
    $node[$key] = $value;
}

function yaml_scalar(string $value, int $lineNo): mixed
{
    if (preg_match('/^(?:null|Null|NULL|~)$/', $value)) {
        return null;
    }
    if (preg_match('/^(?:true|True|TRUE)$/', $value)) {
        return true;
    }
    if (preg_match('/^(?:false|False|FALSE)$/', $value)) {
        return false;
    }
    if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
        return yaml_unescape_double(substr($value, 1, -1));
    }
    if ((str_starts_with($value, "'") && !str_ends_with($value, "'")) || (str_starts_with($value, '"') && !str_ends_with($value, '"'))) {
        throw new InvalidArgumentException('line ' . $lineNo . ': unterminated quoted value');
    }
    return $value;
}

function yaml_unescape_double(string $value): string
{
    $replaced = preg_replace_callback('/\\\\(.)/', static function (array $matches): string {
        return match ($matches[1]) {
            'n' => "\n",
            't' => "\t",
            'r' => "\r",
            '"' => '"',
            '\\' => '\\',
            default => $matches[1],
        };
    }, $value);
    return $replaced ?? $value;
}

// One term per line. Blank lines and # comments are ignored.
function caption_vocabulary_terms(string $text): array
{
    $terms = [];
    foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $terms[] = $line;
    }
    return $terms;
}

// whisper-cli --prompt is capped at n_text_ctx/2, typically 224 tokens.
// Byte length / 2 over-counts English so the course hint and early terms fit.
function build_caption_prompt(string $courseHint, array $terms): array
{
    $courseHint = trim($courseHint);
    $clean = [];
    foreach ($terms as $term) {
        $term = trim((string) $term);
        if ($term !== '') {
            $clean[] = $term;
        }
    }
    $limit = 224;
    if ($clean !== [] && caption_prompt_units(caption_prompt_text($courseHint, $clean)) > $limit) {
        $kept = [];
        foreach ($clean as $term) {
            $candidate = $kept;
            $candidate[] = $term;
            if (caption_prompt_units(caption_prompt_text($courseHint, $candidate)) > $limit) {
                break;
            }
            $kept[] = $term;
        }
    } else {
        $kept = $clean;
    }
    $prompt = caption_prompt_text($courseHint, $kept);
    return [
        'prompt' => $prompt === '' ? null : $prompt,
        'kept' => count($kept),
        'total' => count($clean),
        'skipped' => count($clean) - count($kept),
    ];
}

function caption_prompt_text(string $courseHint, array $terms): string
{
    if ($terms === []) {
        return $courseHint;
    }
    return $courseHint . '. Technical vocabulary: ' . implode(', ', $terms);
}

function caption_prompt_units(string $text): int
{
    return intdiv(strlen($text) + 1, 2);
}

// Rules are "incorrect => correct". Longest left-hand side first.
function caption_replacement_rules(string $text): array
{
    $rules = [];
    $lineNo = 0;
    foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
        $lineNo++;
        if (str_contains($line, "\t")) {
            throw new InvalidArgumentException('Replacement line ' . $lineNo . ': tabs are not allowed; use incorrect => correct');
        }
        $stripped = trim($line);
        if ($stripped === '' || str_starts_with($stripped, '#')) {
            continue;
        }
        if (!str_contains($stripped, '=>')) {
            throw new InvalidArgumentException('Replacement line ' . $lineNo . ": expected 'incorrect => correct'");
        }
        [$left, $right] = explode('=>', $stripped, 2);
        $left = trim($left);
        $right = trim($right);
        if ($left === '') {
            throw new InvalidArgumentException('Replacement line ' . $lineNo . ': empty left-hand side');
        }
        if ($left === $right) {
            continue;
        }
        $rules[] = [$left, $right, $lineNo];
    }
    usort($rules, static function (array $a, array $b): int {
        $length = strlen($b[0]) <=> strlen($a[0]);
        return $length !== 0 ? $length : $a[2] <=> $b[2];
    });
    $ordered = [];
    foreach ($rules as $rule) {
        $ordered[] = [$rule[0], $rule[1]];
    }
    return $ordered;
}

function caption_line_is_metadata(string $line): bool
{
    $stripped = trim($line);
    if ($stripped === '' || $stripped === 'WEBVTT') {
        return true;
    }
    if (preg_match('/^(NOTE|STYLE|REGION)(\s|$)/', $stripped)) {
        return true;
    }
    if (preg_match('/^\d+$/', $stripped)) {
        return true;
    }
    return str_contains($stripped, '-->');
}

// Rewrite caption text in a WebVTT file. Timestamps and cue ids are left alone.
function apply_caption_replacements(string $path, string $rulesText): int
{
    $rules = caption_replacement_rules($rulesText);
    if ($rules === []) {
        return 0;
    }
    $text = file_get_contents($path);
    if (!is_string($text)) {
        throw new RuntimeException('Could not read captions');
    }
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    $newline = str_contains($text, "\r\n") ? "\r\n" : "\n";
    $ends = str_ends_with($text, $newline);
    $lines = explode($newline, $text);
    if ($ends) {
        array_pop($lines);
    }
    $count = 0;
    foreach ($lines as $index => $line) {
        if (caption_line_is_metadata($line)) {
            continue;
        }
        $updated = $line;
        foreach ($rules as $rule) {
            $found = substr_count($updated, $rule[0]);
            if ($found === 0) {
                continue;
            }
            $count += $found;
            $updated = str_replace($rule[0], $rule[1], $updated);
        }
        $lines[$index] = $updated;
    }
    if ($count === 0) {
        return 0;
    }
    $rendered = implode($newline, $lines);
    if ($ends) {
        $rendered .= $newline;
    }
    if (file_put_contents($path, $rendered) === false) {
        throw new RuntimeException('Could not write captions');
    }
    return $count;
}

require_once __DIR__ . '/logs.php';
require_once __DIR__ . '/apache.php';
require_once __DIR__ . '/tus.php';

redirect_playback_to_public_host();
enforce_public_host_limits();
