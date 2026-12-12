<?php
// Write config.php from the container environment. A mounted /config/config.php
// replaces this file. The entrypoint does not call this script in that case.

function env_string(string $key, string $default = ''): string
{
    $value = getenv($key);
    if (!is_string($value) || $value === '') {
        return $default;
    }
    return $value;
}

function env_int(string $key, int $default): int
{
    $value = getenv($key);
    if (!is_string($value) || preg_match('/^[0-9]+$/', $value) !== 1) {
        return $default;
    }
    $number = (int) $value;
    return $number > 0 ? $number : $default;
}

function env_flag(string $key, bool $default = false): bool
{
    $value = getenv($key);
    if (!is_string($value) || $value === '') {
        return $default;
    }
    return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
}

$base = rtrim(env_string('VIDEO_BASE_URL', 'http://localhost:8080'), '/');
$parts = parse_url($base);
if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
    fwrite(STDERR, "VIDEO_BASE_URL must be an origin such as http://localhost:8080\n");
    exit(1);
}
$path = $parts['path'] ?? '';
if ($path !== '' && $path !== '/') {
    fwrite(STDERR, "VIDEO_BASE_URL is the origin only. This container serves the app at /.\n");
    exit(1);
}

$manage = rtrim(env_string('VIDEO_MANAGE_URL', $base), '/');
$serve = env_string('VIDEO_ROLE') === 'serve';
$superUsers = [];
foreach (explode(',', env_string('VIDEO_SUPER_USERS', 'dev@example.com')) as $email) {
    $email = trim($email);
    if ($email !== '') {
        $superUsers[] = $email;
    }
}

$config = [
    'base_url' => $base,
    'manage_url' => $manage,
    'redirect_to' => env_string('VIDEO_REDIRECT_TO'),
    'app_name' => env_string('VIDEO_APP_NAME', 'Video Server'),
    'admin_user' => env_string('VIDEO_ADMIN_USER', 'admin'),
    'admin_password' => env_string('VIDEO_ADMIN_PASSWORD', 'admin'),
    'api_token' => env_string('VIDEO_API_TOKEN', 'local-dev-token'),
    'google_client_id' => env_string('VIDEO_GOOGLE_CLIENT_ID'),
    'google_client_secret' => env_string('VIDEO_GOOGLE_CLIENT_SECRET'),
    'dev_password' => env_string('VIDEO_DEV_PASSWORD', 'dev'),
    'super_users' => $superUsers,
    'mysql' => [
        'dsn' => env_string('VIDEO_MYSQL_DSN', 'mysql:host=mysql;port=3306;dbname=tsugi_video;charset=utf8mb4'),
        'user' => env_string('VIDEO_MYSQL_USER', 'tsugi_video'),
        'password' => env_string('VIDEO_MYSQL_PASSWORD', 'video'),
    ],
    'paths' => [
        // work/ and media/ are created under storage, so publish can rename.
        'storage' => '/data/published',
        // The serving container does not mount the upload disk.
        'collections' => $serve ? '' : '/data/uploads/collections',
        'required_mount' => '/data/published',
        'ffmpeg' => 'ffmpeg',
        'ffprobe' => 'ffprobe',
        'whisper' => 'whisper-cli',
        'whisper_model' => '/var/www/video-server/models/ggml-base.en.bin',
        'lock_file' => '/var/www/video-server/var/worker.lock',
    ],
    'video' => [
        'heights' => [1080, 720, 360],
        'crf' => 24,
        'preset' => 'veryfast',
        'threads' => env_int('VIDEO_THREADS', 2),
        'segment_seconds' => 6,
        'copy_compatible' => true,
    ],
    'captions' => [
        'enabled' => $serve ? false : env_flag('VIDEO_CAPTIONS', true),
        'threads' => env_int('VIDEO_CAPTION_THREADS', 2),
        'language' => env_string('VIDEO_CAPTION_LANGUAGE', 'en'),
    ],
    'uploads' => ['max_bytes' => 5 * 1024 * 1024 * 1024],
    'tus' => [
        'enabled' => $serve ? false : env_flag('VIDEO_TUS'),
        'listen' => '127.0.0.1:1080',
        'binary' => '/usr/local/bin/tusd',
        // Same mount as collections, so a finished upload is a rename.
        // Empty on the serving container, which does not mount the upload disk.
        'staging' => $serve ? '' : '/data/uploads/tus-staging',
        'chunk_bytes' => 32 * 1024 * 1024,
        'concurrent' => 3,
        'max_bytes' => 0,
        'partial_hours' => 168,
        // Apache is on port 80 inside the container, whatever VIDEO_BASE_URL publishes.
        'hook_url' => 'http://127.0.0.1/api/tus/hook',
        'public_path' => '',
    ],
    'analytics' => ['enabled' => false],
];

$target = '/var/www/video-server/config.php';
$php = "<?php\n// Generated from the container environment. Mount /config/config.php to replace this file.\nreturn "
    . var_export($config, true) . ";\n";
if (file_put_contents($target, $php) === false) {
    fwrite(STDERR, "Could not write config.php\n");
    exit(1);
}
chmod($target, 0640);
if (!chown($target, 'www-data') || !chgrp($target, 'www-data')) {
    fwrite(STDERR, "Could not give config.php to www-data\n");
    exit(1);
}
