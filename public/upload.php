<?php
// Bulk Upload tab. Folder drop when tusd is listening. A collection with media.yaml can be processed from here.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$state = dashboard_begin('upload');
$collection = $state['collection'];
$catalog = $collection !== '' && collection_has_catalog($collection);
$census = $catalog ? collection_catalog_census($collection) : null;
$tus = tus_running();
?>
<form id="upload">
    <?php if ($tus): ?>
        <div id="bulk-mode" hidden>
            <p class="muted note">Drop one folder, or pick files. The folder you drop is this collection, so its name is not stored and the folders inside it are kept. Nothing already here is deleted. A file already here with the same name and length is not sent again. A file of 2MB or smaller is also compared by its contents, and a different file is sent. Upload everything without checking sends those too, and a finished upload replaces the file at that path. Video files, <code>media.yaml</code>, text sidecars, and <code>.vtt</code> or <code>.srt</code> captions are stored. Other files are skipped. The <code>caption-sources</code> folder is skipped, including when that is the folder you drop. Process media.yaml encodes a video that has not yet been encoded. A matching file in <code>captions</code> is published as the captions. When that file changes, Process copies it onto the finished video and does not encode the video again, if this collection owns the video. A video owned by another collection is left unchanged.</p>
            <label class="check"><input type="checkbox" id="upload-all"> Upload everything without checking</label>
            <div id="uppy"></div>
            <div id="bulk-clear" class="form-row" hidden>
                <button type="button" id="clear-completed" class="texty">Clear completed</button>
                <button type="button" id="clear-uploads" class="texty">Clear all</button>
            </div>
            <p id="bulk-status" class="muted note"></p>
        </div>
    <?php endif; ?>
    <div id="yaml-mode"<?= $catalog ? '' : ' hidden' ?>>
        <p class="muted note">This collection is driven by media.yaml. Process reads the videos in that file and encodes any that do not already have a job. It can take a while. Once the media.yaml scan process has started, you can close the browser.</p>
        <p id="yaml-census" class="muted note"><?= $census ? e(catalog_census_text($census)) : '' ?></p>
        <div class="form-row">
            <button type="button" id="queue-yaml">Process media.yaml</button>
        </div>
    </div>
    <p id="upload-elsewhere" class="muted note"<?= $collection !== '' && !$tus ? '' : ' hidden' ?>>Folder upload is not available.</p>
    <p id="pick-collection" class="muted note"<?= $collection === '' ? '' : ' hidden' ?>>Choose a collection.</p>
    <output id="upload-status"></output>
</form>
<?php
dashboard_end('upload');
