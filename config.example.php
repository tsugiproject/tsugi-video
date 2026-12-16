<?php
// Copy to config.php; adjust paths. Never commit config.php or put it under public/.
// The password below has to match this user. The app creates its own tables.
//
// CREATE DATABASE tsugi_video CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
// CREATE USER 'tsugi_video'@'localhost' IDENTIFIED BY 'CHANGE_ME';
// GRANT ALL PRIVILEGES ON tsugi_video.* TO 'tsugi_video'@'localhost';
// FLUSH PRIVILEGES;
//
// On Linux, when MySQL is a separate server, replace 'localhost' with the IP
// address of this application server. hostname -I prints that address.
return [
    'base_url' => 'https://video.tsugi.org', // public playback; this host is the cached one
    'manage_url' => 'https://video-manage.tsugi.org', // same app; leave DNS-only so this host is not cached
    'redirect_to' => "https://www.tsugi.org", // optional; the public host sends any other URL here instead of naming this host
    'app_name' => 'Video Server',
    'admin_user' => 'admin',
    'admin_password' => 'CHANGE_ME_TO_A_LONG_PASSWORD',
    'api_token' => 'CHANGE_ME_TO_A_LONG_RANDOM_BEARER_TOKEN',
    // Empty client id is dev mode: the login page asks for an email and dev_password.
    // Set both Google values to require Google. Register the redirect URI {base_url}/login.php.
    'google_client_id' => '',
    'google_client_secret' => '',
    'dev_password' => 'CHANGE_ME',
    // These emails are superusers on each login. They approve collection names.
    'super_users' => [],
    'mysql' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=tsugi_video;charset=utf8mb4',
        'user' => 'tsugi_video',
        'password' => 'CHANGE_ME',
    ],
    'paths' => [
        // Encode work and published HLS. USB volume on macOS, or one mount in Docker.
        // work/ is renamed onto media/ when a video is published, so those two
        // directories stay on this filesystem. Collection files default to
        // {storage}/collections. Set collections to put uploads on another disk.
        // The worker reads those files in place.
        'storage' => '/efs/video-server',
        'collections' => '',
        'required_mount' => '/efs', // use '/Volumes/VideoDrive' on Mac, or null for local-only testing
        'ffmpeg' => 'ffmpeg',
        'ffprobe' => 'ffprobe',
        'whisper' => 'whisper-cli',
        'whisper_model' => __DIR__ . '/models/ggml-base.en.bin',
        'lock_file' => __DIR__ . '/var/worker.lock',
        // Combined access log, or a directory of them. Empty checks
        // /var/log/apache2, /var/logs/apache2, then MAMP's logs.
        'apache_access_log' => '',
    ],
    'video' => [
        'heights' => [1080, 720, 360], // rungs taller than the source are skipped
        'height' => 720, // used only when heights is omitted
        'crf' => 24,
        'preset' => 'veryfast',
        'threads' => 2,
        'segment_seconds' => 6,
        'copy_compatible' => true,
    ],
    'captions' => ['enabled' => true, 'threads' => 2, 'language' => 'en'],
    'uploads' => ['max_bytes' => 5 * 1024 * 1024 * 1024],
    // Folder uploads from the dashboard. Off until tusd is running behind Apache.
    // Staging stays next to collections, on the same disk, and never inside one.
    'tus' => [
        'enabled' => false,
        'listen' => '127.0.0.1:1080', // tusd binds here; the browser talks to Apache
        'binary' => '', // empty uses var/tusd/tusd from bin/install-tusd.sh, then PATH
        'staging' => '', // empty uses {storage}/tus-staging. Same mount as collections.
        'chunk_bytes' => 32 * 1024 * 1024,
        'concurrent' => 3,
        'max_bytes' => 0, // 0 uses uploads.max_bytes
        'partial_hours' => 168, // unfinished tusd files older than this are deleted
        'hook_url' => '', // empty calls 127.0.0.1 on the port from base_url
        'public_path' => '', // empty is {base_url path}/tus/
    ],
    'analytics' => ['enabled' => false], // reserved; MVP performs no playback tracking
];
