<?php
// Upload or replace WebVTT tracks for one published video.

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();

$id = (string) ($_GET['id'] ?? '');
if (!is_content_id($id)) {
    http_response_code(404);
    exit('Not found');
}
$job = job_by_id($id);
if (!$job || !job_is_visible($job)) {
    http_response_code(404);
    exit('Not found');
}

$backCollection = dashboard_return_collection((string) ($_GET['collection'] ?? ''));
$owner = job_owner_collection($job);
$pointerNote = job_pointer_note($backCollection, job_keys_in_collection($id, $backCollection), $owner);
$canChange = job_change_allowed($job, $backCollection);
if ($pointerNote === '' && !$canChange) {
    $pointerNote = $owner === null
        ? 'This video has no owner yet. This page cannot change the captions.'
        : 'Owned by ' . $owner . '. This page cannot change the captions.';
}
$ready = $job['status'] === 'completed';
$tracks = $ready ? caption_tracks($id) : [];
$names = caption_language_names();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Video Server · Captions</title>
    <?php favicon_tags(); ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<main>
    <header>
        <h1>Captions</h1>
        <span class="muted"><a href="<?= e(dashboard_href('library', $backCollection)) ?>">Library</a><?php if ($ready): ?> · <a href="<?= e(public_url('/watch/' . $id)) ?>" target="_blank" rel="noopener">Watch</a><?php endif; ?></span>
    </header>

    <section>
        <h2><?= e(display_title($job)) ?></h2>
        <p class="muted sha"><?= e($id) ?></p>
        <?php if ($pointerNote !== ''): ?>
            <p class="owner-note"><?= e($pointerNote) ?></p>
        <?php endif; ?>
        <?php if (!$ready): ?>
            <p>This video is still <?= e($job['status']) ?>. Captions can be added after it is published.</p>
        <?php else: ?>
            <?php if ($canChange): ?>
            <p class="muted">Upload a WebVTT file. English replaces the track already on the video. Any other language is added as its own track, and uploading that language again replaces it. Keep the cue times from the original track.</p>
            <?php endif; ?>
            <table>
                <thead>
                    <tr><th>Language</th><th>File</th><th></th></tr>
                </thead>
                <tbody id="tracks">
                    <?php if ($tracks === []): ?>
                        <tr><td class="muted" colspan="3">No captions yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($tracks as $track): ?>
                        <tr>
                            <td><?= e($track['label']) ?> <small><?= e($track['language']) ?></small></td>
                            <td class="nowrap"><?= e($track['file']) ?> <a href="<?= e(url_path(media_public_path($id) . '/' . $track['file'])) ?>" download="<?= e($track['file']) ?>">Download</a></td>
                            <td><?php if ($canChange): ?><button type="button" data-remove="<?= e($track['language']) ?>" data-label="<?= e($track['label']) ?>">Remove</button><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($canChange): ?>
            <form id="caption-upload">
                <label>Language
                    <input name="language" list="languages" value="en" required pattern="[A-Za-z]{2,3}" autocomplete="off">
                </label>
                <datalist id="languages">
                    <?php foreach ($names as $code => $label): ?>
                        <option value="<?= e($code) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </datalist>
                <label class="browse">Browse
                    <input type="file" name="file" accept=".vtt,text/vtt" required>
                </label>
                <span id="caption-file" class="muted">No file chosen</span>
                <button type="submit">Upload captions</button>
                <output id="caption-status"></output>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
<script>window.VIDEO_BASE=<?= json_encode(base_path(), JSON_UNESCAPED_SLASHES) ?>;window.CAPTION_JOB=<?= json_encode($id) ?>;window.CAPTION_COLLECTION=<?= json_encode($backCollection) ?>;window.CAPTION_NAMES=<?= json_encode($names, JSON_UNESCAPED_UNICODE) ?>;</script>
<?php if ($ready && $canChange): ?>
<script src="<?= e(url_path('/assets/common.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="<?= e(url_path('/assets/captions.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/captions.js') ?>"></script>
<?php endif; ?>
</body>
</html>
