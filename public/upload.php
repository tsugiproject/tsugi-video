<?php
// Upload tab. Stores files. A collection with media.yaml can be processed from here.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$state = dashboard_begin('upload');
$collection = $state['collection'];
$catalog = $collection !== '' && collection_has_catalog($collection);
$census = $catalog ? collection_catalog_census($collection) : null;
?>
<form id="upload" enctype="multipart/form-data">
    <?php if (tus_enabled()): ?>
        <div id="bulk-mode" hidden>
            <p class="muted note">Drop one folder, or pick files. The folder you drop is this collection, so its name is not stored and the folders inside it are kept. Nothing already here is deleted. A finished upload replaces the file at that same path. Video files, <code>media.yaml</code>, text sidecars, and <code>.vtt</code> or <code>.srt</code> captions are stored. Other files are skipped. Process media.yaml encodes a video that does not already have a job. A matching file in <code>captions</code> is published as the captions.</p>
            <div id="uppy"></div>
            <div id="bulk-clear" class="form-row" hidden>
                <button type="button" id="clear-completed" class="texty">Clear completed</button>
                <button type="button" id="clear-uploads" class="texty">Clear all</button>
            </div>
            <p id="bulk-status" class="muted note"></p>
        </div>
    <?php endif; ?>
    <div id="yaml-mode"<?= $catalog ? '' : ' hidden' ?>>
        <p class="muted note">This collection is driven by media.yaml. Process reads the files and encodes videos that do not already have a job.</p>
        <p id="yaml-census" class="muted note"><?= $census ? e(catalog_census_text($census)) : '' ?></p>
        <div class="form-row">
            <button type="button" id="queue-yaml">Process media.yaml</button>
        </div>
    </div>
    <div id="file-mode"<?= !$catalog && $collection !== '' ? '' : ' hidden' ?>>
        <p class="muted note">Upload a video into this collection and enqueue it.</p>
        <div class="form-row">
            <label class="browse">Browse
                <input type="file" name="file" accept="video/mp4,video/quicktime,video/webm,video/x-matroska,.mp4,.m4v,.mov,.webm,.mkv,.avi,.mpg,.mpeg">
            </label>
            <span id="file-name" class="muted">No file chosen</span>
            <label class="check"><input type="checkbox" name="captions" value="1" checked> Generate Whisper captions</label>
        </div>
        <div class="form-row">
            <label>Optional title <input name="title" placeholder="Optional title"></label>
            <p id="logical-key-note" class="muted note">Choose a file. If you leave the logical key blank, we'll make one from its name.</p>
            <label class="suggest">Logical key
                <input name="logical_key" autocomplete="off" placeholder="Optional" aria-autocomplete="list">
                <ul class="suggestions" hidden></ul>
            </label>
            <p id="logical-key-replace" class="note key-replace" hidden></p>
            <button type="submit" id="enqueue">Upload and enqueue</button>
        </div>
    </div>
    <p id="pick-collection" class="muted note"<?= $collection === '' ? '' : ' hidden' ?>>Choose a collection.</p>
    <output id="upload-status"></output>
</form>
<?php
dashboard_end('upload');
