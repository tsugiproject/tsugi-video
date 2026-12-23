<?php
// Disposable application config for PHPUnit. Used only when the checkout has no config.php.
return [
    'base_url' => 'https://video.test',
    'manage_url' => 'https://video.test',
    'app_name' => 'Video Server',
    'admin_user' => 'admin',
    'admin_password' => 'test',
    'api_token' => 'test',
    'google_client_id' => '',
    'google_client_secret' => '',
    'dev_password' => 'test',
    'super_users' => [],
    'mysql' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=tsugi_video;charset=utf8mb4',
        'user' => 'tsugi_video',
        'password' => 'test',
    ],
    'paths' => [
        'storage' => sys_get_temp_dir() . '/tsugi-video-test',
        'collections' => '',
        'required_mount' => null,
        'ffmpeg' => 'ffmpeg',
        'ffprobe' => 'ffprobe',
        'whisper' => 'whisper-cli',
        'whisper_model' => '',
        'lock_file' => sys_get_temp_dir() . '/tsugi-video-test-worker.lock',
        'apache_access_log' => '',
    ],
];
