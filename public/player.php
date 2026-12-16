<?php
// Public watch page and iframe embed. Playback is not authenticated.

require_once dirname(__DIR__) . '/src/bootstrap.php';

$id = (string) ($_GET['id'] ?? '');
$keyedCollection = '';
$keyedKey = '';
if ($id === '' && isset($_GET['collection'], $_GET['key'])) {
    $job = placement_job((string) $_GET['collection'], (string) $_GET['key']);
    if (!$job) {
        http_response_code(404);
        exit('Not found');
    }
    $id = $job['id'];
    $keyedCollection = $job['collection'];
    $keyedKey = $job['logical_key'];
} else {
    $job = null;
}
if (!is_content_id($id)) {
    http_response_code(404);
    exit('Not found');
}

$job = $job ?? job_by_id($id);
if (!$job || $job['status'] !== 'completed') {
    http_response_code(404);
    exit('Video not ready');
}

$sharePath = $keyedCollection !== ''
    ? '/embed/' . rawurlencode($keyedCollection) . '/' . rawurlencode($keyedKey)
    : '/embed/' . $id;

$embed = ($_GET['embed'] ?? '') === '1';
// A window navigation sends Sec-Fetch-Dest: document. An iframe sends iframe.
// The player script fixes the class when a browser omits the header.
$embedStandalone = $embed && strcasecmp((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''), 'document') === 0;
$hls = url_path(media_public_path($id) . '/index.m3u8');
$tracks = caption_tracks($id);
$captionUpdated = $job['captions_update_at'] ?? null;
$captionUpdated = is_string($captionUpdated) && $captionUpdated !== '' ? $captionUpdated : null;
$defaultLanguage = null;
foreach ($tracks as $track) {
    if ($track['language'] === 'en') {
        $defaultLanguage = 'en';
        break;
    }
}
if ($defaultLanguage === null && $tracks !== []) {
    $defaultLanguage = $tracks[0]['language'];
}

// Titles are stored as "Name (16:16)". The suffix is a label, not the measured length.
$videoName = trim((string) $job['title']);
if (preg_match('/\s*\((?:\d+:)?\d+:\d{2}\)\s*$/', $videoName, $match) === 1) {
    $videoName = trim(substr($videoName, 0, -strlen($match[0])));
}
if ($videoName === '') {
    $videoName = trim((string) $job['original_name']);
}
$durationSeconds = $job['duration'] === null ? null : max(0, (int) round((float) $job['duration']));

$pagePath = ($embed ? '/embed/' : '/watch/') . (
    $keyedCollection !== ''
        ? rawurlencode($keyedCollection) . '/' . rawurlencode($keyedKey)
        : $id
);

$videoObject = [
    '@context' => 'https://schema.org',
    '@type' => 'VideoObject',
    'name' => $videoName,
];
$description = job_description($job);
if ($description !== null) {
    $videoObject['description'] = $description;
}
if ($durationSeconds !== null) {
    $hours = intdiv($durationSeconds, 3600);
    $minutes = intdiv($durationSeconds % 3600, 60);
    $seconds = $durationSeconds % 60;
    $duration = 'PT';
    if ($hours > 0) {
        $duration .= $hours . 'H';
    }
    if ($minutes > 0 || $hours > 0) {
        $duration .= $minutes . 'M';
    }
    $duration .= $seconds . 'S';
    $videoObject['duration'] = $duration;
}
if ($defaultLanguage !== null) {
    $videoObject['inLanguage'] = $defaultLanguage;
}
$videoObject['embedUrl'] = public_url($pagePath);
$videoObject['contentUrl'] = public_url(media_public_path($id) . '/index.m3u8');
// Job id is the SHA-256 of the original file. schema.org calls that sha256.
$videoObject['sha256'] = $id;
$captionObjects = [];
foreach ($tracks as $track) {
    $captionObjects[] = [
        '@type' => 'MediaObject',
        'name' => $track['label'],
        'encodingFormat' => 'text/vtt',
        'inLanguage' => $track['language'],
        'contentUrl' => public_url(caption_media_path($id, $track['file'], $captionUpdated)),
    ];
}
if (count($captionObjects) === 1) {
    $videoObject['caption'] = $captionObjects[0];
} elseif ($captionObjects !== []) {
    $videoObject['caption'] = $captionObjects;
}

$jsonLd = json_encode(
    $videoObject,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
);
// Hash of this one block. script-src stays closed to other inline scripts.
$jsonLdHash = is_string($jsonLd) ? base64_encode(hash('sha256', $jsonLd, true)) : '';

// The browser may omit the page's QA header on the asynchronous view POST.
header('Vary: X-Tsugi-Media-QA', false);
header('Referrer-Policy: no-referrer');
// frame-ancestors * lets other sites embed /embed/{id}. Scripts and media stay on this host.
// worker-src blob: is the hls.js demuxer worker. Inline handlers are not allowed.
$scriptSrc = "'self'" . ($jsonLdHash !== '' ? " 'sha256-$jsonLdHash'" : '');
header("Content-Security-Policy: default-src 'self'; script-src $scriptSrc; worker-src 'self' blob:; style-src 'self'; media-src 'self' blob:; connect-src 'self'; img-src 'self' data:; frame-ancestors *;");
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($job['title']) ?></title>
    <?php favicon_tags(); ?>
    <?php if (is_string($jsonLd)): ?>
        <script type="application/ld+json"><?= $jsonLd ?></script>
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css') . '?v=' . (int) filemtime(__DIR__ . '/assets/style.css')) ?>">
</head>
<body class="player-page<?= $embed ? ' embed-page' : '' ?><?= $embedStandalone ? ' embed-standalone' : '' ?>">
<div class="player-wrap">
    <div class="video-stage">
    <video id="video" controls playsinline preload="metadata" data-hls="<?= e($hls) ?>"<?php if (!is_media_qa_request()): ?> data-view="<?= e(url_path('/watch/' . $id . '/view')) ?>"<?php endif; ?> crossorigin="anonymous">
        <?php foreach ($tracks as $track): ?>
            <track kind="captions" src="<?= e(url_path(caption_media_path($id, $track['file'], $captionUpdated))) ?>" srclang="<?= e($track['language']) ?>" label="<?= e($track['label']) ?>"<?= $track['language'] === $defaultLanguage ? ' default' : '' ?>>
        <?php endforeach; ?>
    </video>
    </div>
    <div class="player-info">
        <h1><?= e(display_title($job)) ?></h1>
        <?php if ($description !== null): ?>
            <p class="player-description"><?= e($description) ?></p>
        <?php endif; ?>
        <?php if (!$embed): ?>
            <?php if ($tracks !== []): ?>
                <p class="player-captions">Captions:
                    <?php foreach ($tracks as $track): ?>
                        <a href="<?= e(url_path(caption_media_path($id, $track['file'], $captionUpdated))) ?>" download="<?= e($track['file']) ?>"><?= e($track['label']) ?></a>
                    <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <details class="embed-reveal">
                <summary>Embed this video</summary>
                <textarea id="embed-code" readonly rows="3">&lt;iframe src="<?= e(public_base_url() . $sharePath) ?>" width="800" height="450" allow="fullscreen" allowfullscreen&gt;&lt;/iframe&gt;</textarea>
            </details>
        <?php endif; ?>
    </div>
    <div id="play-error" class="muted"></div>
</div>
<script src="<?= e(url_path('/assets/hls.min.js')) ?>"></script>
<script src="<?= e(url_path('/assets/player.js') . '?v=' . filemtime(__DIR__ . '/assets/player.js')) ?>"></script>
</body>
</html>
