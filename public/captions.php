<?php
// Upload or replace WebVTT tracks for one published video, or for one key.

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
$requestedKey = trim((string) ($_GET['key'] ?? ''));
$owner = job_owner_collection($job);
$ready = $job['status'] === 'completed';
$editKey = '';
$keyChoices = [];
$keyError = '';
if ($backCollection !== '') {
    try {
        $editKey = caption_edit_key($id, $backCollection, $requestedKey);
    } catch (InvalidArgumentException $error) {
        $keyError = $error->getMessage();
    }
    if ($editKey === '' && $keyError === '') {
        $statement = db()->prepare('SELECT logical_key FROM placements WHERE collection = ? AND job_id = ? ORDER BY logical_key');
        $statement->execute([$backCollection, $id]);
        foreach ($statement->fetchAll() as $row) {
            if (is_array($row) && is_string($row['logical_key'] ?? null) && $row['logical_key'] !== '') {
                $keyChoices[] = $row['logical_key'];
            }
        }
    }
}

$placementEdit = $editKey !== '';
$canChange = false;
if ($keyError === '') {
    if ($placementEdit) {
        $canChange = collection_caption_change_allowed($backCollection);
    } elseif ($backCollection === '') {
        $canChange = job_change_allowed($job, $backCollection);
    }
}
$pointerNote = '';
if ($placementEdit) {
    if ($owner !== null && strcasecmp($owner, $backCollection) !== 0) {
        $pointerNote = 'This key can have its own captions. The video is owned by ' . $owner . '.';
    }
} else {
    $pointerNote = job_pointer_note($backCollection, job_keys_in_collection($id, $backCollection), $owner);
    if ($pointerNote === '' && !$canChange) {
        $pointerNote = $owner === null
            ? 'This video has no owner yet. This page cannot change the captions.'
            : 'Owned by ' . $owner . '. This page cannot change the captions.';
    }
}

$playback = $ready
    ? playback_captions($id, $placementEdit ? $backCollection : '', $editKey)
    : ['tracks' => [], 'updated_at' => null, 'own' => false];
$tracks = $playback['tracks'];
$names = caption_language_names();
$watchHref = $placementEdit
    ? public_url('/watch/' . rawurlencode($backCollection) . '/' . rawurlencode($editKey))
    : public_url('/watch/' . $id);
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
        <span class="muted"><a href="<?= e(dashboard_href('library', $backCollection)) ?>">Library</a><?php if ($ready): ?> · <a href="<?= e($watchHref) ?>" target="_blank" rel="noopener">Watch</a><?php endif; ?></span>
    </header>

    <section>
        <h2><?= e(display_title($job)) ?></h2>
        <p class="muted sha"><?= e($id) ?></p>
        <?php if ($placementEdit): ?>
            <p class="muted"><?= e($backCollection . ' / ' . $editKey) ?></p>
        <?php endif; ?>
        <?php if ($keyError !== ''): ?>
            <p class="owner-note"><?= e($keyError) ?></p>
        <?php endif; ?>
        <?php if ($pointerNote !== ''): ?>
            <p class="owner-note"><?= e($pointerNote) ?></p>
        <?php endif; ?>
        <?php if ($keyChoices !== []): ?>
            <p>This video has more than one key in <?= e($backCollection) ?>. Choose the key whose captions you want to manage.</p>
            <ul>
                <?php foreach ($keyChoices as $choice): ?>
                    <li><a href="<?= e(url_path('/captions.php') . '?' . http_build_query(['id' => $id, 'collection' => $backCollection, 'key' => $choice], '', '&', PHP_QUERY_RFC3986)) ?>"><?= e($choice) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php elseif (!$ready): ?>
            <p>This video is still <?= e($job['status']) ?>. Captions can be added after it is published.</p>
        <?php else: ?>
            <?php if ($placementEdit && !$playback['own']): ?>
            <p class="muted">This key is using the captions stored with the video. Uploading a file gives this key its own captions.</p>
            <?php endif; ?>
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
                            <td class="nowrap"><?= e($track['file']) ?> <a href="<?= e(url_path($track['href'])) ?>" download="<?= e($track['file']) ?>">Download</a></td>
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
<script>window.VIDEO_BASE=<?= json_encode(base_path(), JSON_UNESCAPED_SLASHES) ?>;window.CAPTION_JOB=<?= json_encode($id) ?>;window.CAPTION_COLLECTION=<?= json_encode($backCollection) ?>;window.CAPTION_KEY=<?= json_encode($editKey) ?>;window.CAPTION_NAMES=<?= json_encode($names, JSON_UNESCAPED_UNICODE) ?>;</script>
<?php if ($ready && $canChange): ?>
<script src="<?= e(url_path('/assets/common.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="<?= e(url_path('/assets/captions.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/captions.js') ?>"></script>
<?php endif; ?>
</body>
</html>
