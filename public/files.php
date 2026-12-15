<?php
// Files tab. Lists one folder of the selected collection.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$state = dashboard_begin('files');
$collection = $state['collection'];
$folder = $collection !== '' ? collection_folder($collection, '') : ['path' => '', 'entries' => []];
?>
<div id="files-mode">
    <p class="muted note">Open a folder to see what is inside. Upload file stores the chosen file in the folder that is open and does not queue it. Create folder adds a folder there. Enqueue turns a video into a job. Process reads a media.yaml and encodes videos that do not already have a job. It can take a while. Once the media.yaml scan process has started, you can close the browser. The Job column is that job: None, Queued, Processing, Completed, or Failed. Completed opens that video. Queued and Processing open Jobs. Changed means the file's length does not match its job. A folder says Has jobs when the jobs inside are already finished. View opens a text file such as yaml or srt. Download saves a video. Deleting a file removes that file. Deleting a folder removes everything in it. A video that was already published stays until you delete its job.</p>
    <p id="files-pick" class="muted"<?= $collection === '' ? '' : ' hidden' ?>>Choose a collection.</p>
    <div id="files-bar" class="files-bar"<?= $collection === '' ? ' hidden' : '' ?>>
        <nav id="files-crumb" class="crumb" aria-label="Folder"><span><?= e($collection) ?></span></nav>
        <form id="store-file">
            <label class="browse">Select file
                <input type="file" name="file" accept="video/mp4,video/quicktime,video/webm,video/x-matroska,.mp4,.m4v,.mov,.webm,.mkv,.avi,.mpg,.mpeg,.yaml,.yml,.txt,.vtt,.srt">
            </label>
            <button type="submit" disabled>Upload file</button>
        </form>
        <form id="new-folder">
            <input name="name" placeholder="Folder name" autocomplete="off" required>
            <button type="submit">Create folder</button>
        </form>
    </div>
    <p id="files-empty" class="muted"<?= $collection !== '' && $folder['entries'] === [] ? '' : ' hidden' ?>>No files in this collection yet.</p>
    <table id="files-table"<?= $folder['entries'] === [] ? ' hidden' : '' ?>>
        <thead><tr><th>Name</th><th>Size</th><th>Job</th><th></th></tr></thead>
        <tbody id="files">
            <?php foreach ($folder['entries'] as $entry): ?>
                <tr>
                    <td><?php if ($entry['kind'] === 'dir'): ?><button type="button" class="folder" data-browse="<?= e($entry['path']) ?>"><?= e($entry['name']) ?></button><?php else: ?><?= e($entry['name']) ?><?php endif; ?></td>
                    <td><?= $entry['kind'] === 'dir' ? 'Folder' : e(format_bytes($entry['bytes'])) ?></td>
                    <td<?= $entry['job'] !== '' ? ' class="job job-' . e($entry['job_state']) . '"' : '' ?>><?php if ($entry['job_state'] === 'completed' && $entry['job_id'] !== ''): ?><a href="<?= e(url_path('/job.php?id=' . rawurlencode($entry['job_id']) . ($collection !== '' ? '&collection=' . rawurlencode($collection) : ''))) ?>"><?= e($entry['job']) ?></a><?php elseif ($entry['job_state'] === 'queued' || $entry['job_state'] === 'processing'): ?><a href="<?= e(dashboard_href('jobs', $collection)) ?>"><?= e($entry['job']) ?></a><?php else: ?><?= e($entry['job']) ?><?php endif; ?></td>
                    <td class="file-actions"><?php if (!empty($entry['enqueue'])): ?><button type="button" class="texty"<?= $entry['busy'] ? ' disabled title="A job is using this file"' : ' data-enqueue="' . e($entry['path']) . '" data-enqueue-name="' . e($entry['name']) . '"' ?>>Enqueue</button> · <?php endif; ?><?php if ($entry['name'] === 'media.yaml'): ?><button type="button" class="texty" data-process="<?= e($entry['path']) ?>">Process</button> · <?php endif; ?><?php if ($entry['kind'] === 'file'): ?><?php $fileUrl = url_path('/api/collections/' . rawurlencode($collection) . '/file?path=' . rawurlencode($entry['path'])); ?><?php if ($entry['open'] === 'view'): ?><a href="<?= e($fileUrl) ?>" target="_blank" rel="noopener">View</a><?php else: ?><a href="<?= e($fileUrl . '&download=1') ?>">Download</a><?php endif; ?> · <?php endif; ?><?php if ($entry['busy']): ?><button type="button" disabled title="<?= $entry['kind'] === 'dir' ? 'A job is using a file in this folder' : 'A job is using this file' ?>">Delete</button><?php elseif ($entry['kind'] === 'dir'): ?><button type="button" data-remove-folder="<?= e($entry['path']) ?>">Delete</button><?php else: ?><button type="button" data-remove-file="<?= e($entry['path']) ?>">Delete</button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p id="files-status" class="muted note"></p>
    <dialog id="enqueue-dialog">
        <form id="enqueue-form">
            <h3>Enqueue</h3>
            <p id="enqueue-file" class="muted"></p>
            <p id="enqueue-key-note" class="muted note"></p>
            <label class="suggest">Logical key
                <input id="enqueue-key" autocomplete="off" placeholder="Optional" aria-autocomplete="list">
                <ul class="suggestions" hidden></ul>
            </label>
            <p id="enqueue-key-replace" class="note key-replace" hidden></p>
            <label class="check"><input type="checkbox" id="enqueue-captions" checked> Generate Whisper captions</label>
            <p id="enqueue-error" class="status-failed" hidden></p>
            <div class="form-row">
                <button type="submit">Enqueue</button>
                <button type="button" class="texty" id="enqueue-cancel">Cancel</button>
            </div>
        </form>
    </dialog>
</div>
<?php
dashboard_end('files');
