<?php
// Admin dashboard. The job table is refreshed by assets/dashboard.js.

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();

$viewer = current_user();
$collectionChoices = ($viewer && !actor_is_super())
    ? array_column(user_collections((int) $viewer['id']), 'slug')
    : array_column(db()->query('SELECT slug FROM collections ORDER BY slug')->fetchAll(), 'slug');
$incomingCollection = count($collectionChoices) === 1 ? (string) $collectionChoices[0] : '';
$queue = dashboard_jobs($incomingCollection);
$jobs = $queue['jobs'];
$counts = $incomingCollection === ''
    ? ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0]
    : job_counts($incomingCollection);
$catalog = $incomingCollection !== '' && collection_has_catalog($incomingCollection);
$census = $catalog ? collection_catalog_census($incomingCollection) : null;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Video Server · Dashboard</title>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<main>
    <header>
        <h1>Video Server</h1>
        <span class="muted"><?= e(public_base_url()) ?> · <a href="<?= e(url_path('/library.php')) ?>">Library</a> · <a href="<?= e(url_path('/api-docs.php')) ?>">API</a> · <?= account_nav() ?></span>
        <p class="muted sysinfo"><?= e(server_summary()) ?></p>
    </header>

    <?php if (actor_is_super()): ?>
        <section>
            <h2>People</h2>
            <p class="muted">Each person can own more than one collection. Approve a request on <a href="<?= e(url_path('/approvals.php')) ?>">People</a>.</p>
            <?php $people = people_directory(); ?>
            <?php if ($people === []): ?>
                <p class="muted">Nobody has signed in yet.</p>
            <?php else: ?>
                <table>
                    <thead><tr><th>Person</th><th>Collections</th><th>Waiting</th></tr></thead>
                    <tbody>
                        <?php foreach ($people as $person): ?>
                            <tr>
                                <td><?= e((string) $person['email']) ?><?php if ((int) $person['is_super'] === 1): ?> <small>superuser</small><?php endif; ?></td>
                                <td><?php if ($person['collections'] === []): ?><span class="muted">None</span><?php else: ?><?php foreach ($person['collections'] as $slug): ?><code><?= e($slug) ?></code> <?php endforeach; ?><?php endif; ?></td>
                                <td><?php if ($person['pending'] === []): ?><span class="muted">—</span><?php else: ?><?php foreach ($person['pending'] as $request): ?><code><?= e((string) $request['slug']) ?></code> <?php endforeach; ?><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="stats">
        <?php foreach ($counts as $name => $count): ?>
            <div class="stat">
                <small><?= e(ucfirst($name)) ?></small>
                <strong id="count-<?= e($name) ?>"><?= $count ?></strong>
            </div>
        <?php endforeach; ?>
    </section>

    <section>
        <h2>Collection</h2>
        <form id="upload" enctype="multipart/form-data">
            <div class="form-row">
                <label>Collection
                    <select name="collection" <?= $collectionChoices === [] ? 'disabled' : 'required' ?>>
                        <?php if (count($collectionChoices) !== 1): ?>
                            <option value=""><?= $collectionChoices === [] ? 'No approved collection' : 'Choose a collection' ?></option>
                        <?php endif; ?>
                        <?php foreach ($collectionChoices as $slug): ?>
                            <option value="<?= e($slug) ?>"><?= e($slug) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div id="yaml-mode"<?= $catalog ? '' : ' hidden' ?>>
                <p class="muted note">This collection is driven by media.yaml. Process reads the files and encodes videos that do not already have a job.</p>
                <p id="yaml-census" class="muted note"><?= $census ? e(catalog_census_text($census)) : '' ?></p>
                <div class="form-row">
                    <button type="button" id="queue-yaml">Process media.yaml</button>
                </div>
            </div>
            <div id="file-mode"<?= !$catalog && $incomingCollection !== '' ? '' : ' hidden' ?>>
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
                    <label class="suggest">Logical key
                        <input name="logical_key" autocomplete="off" placeholder="01_02_Intro" aria-autocomplete="list">
                        <ul class="suggestions" hidden></ul>
                    </label>
                    <button type="submit" id="enqueue">Upload and enqueue</button>
                </div>
            </div>
            <p id="pick-collection" class="muted note"<?= $incomingCollection === '' ? '' : ' hidden' ?>>Choose a collection.</p>
            <output id="upload-status"></output>
        </form>
    </section>

    <section>
        <h2>Jobs <small id="jobs-note" class="muted"><?= $incomingCollection === '' ? 'Choose a collection' : e($incomingCollection) . ' · oldest first, plus the latest finished video' ?> · refreshes every 5 seconds</small></h2>
        <p id="jobs-empty" class="muted"<?= $jobs === [] ? '' : ' hidden' ?>><?= $incomingCollection === '' ? 'Choose a collection.' : 'No jobs in this collection yet.' ?></p>
        <table id="jobs-table"<?= $jobs === [] ? ' hidden' : '' ?>>
            <thead>
                <tr><th>Title</th><th>Stage</th><th>Progress</th><th>When</th><th>Actions</th></tr>
            </thead>
            <tbody id="jobs">
                <?php foreach ($jobs as $job): ?>
                    <tr>
                        <td><a href="<?= e(url_path('/job.php') . '?id=' . $job['id']) ?>"><?= e(display_title($job)) ?></a><small><?= e($job['original_name']) ?></small><small class="sha"><?= e($job['id']) ?></small><?php foreach (job_placements($job['id']) as $slot): ?><small class="nowrap"><a href="<?= e(public_url('/watch/' . rawurlencode($slot['collection']) . '/' . rawurlencode($slot['logical_key']))) ?>" target="_blank" rel="noopener"><?= e($slot['collection'] . ' / ' . $slot['logical_key']) ?></a><button type="button" class="copy" data-copy="<?= e($slot['embed_url']) ?>" title="Copy embed link" aria-label="Copy embed link"><svg class="icon-copy" viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M4 1.5A1.5 1.5 0 0 1 5.5 0h6A1.5 1.5 0 0 1 13 1.5v8A1.5 1.5 0 0 1 11.5 11h-6A1.5 1.5 0 0 1 4 9.5v-8zM5.5 1a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5v-8a.5.5 0 0 0-.5-.5h-6z"/><path fill="currentColor" d="M2 4.5A1.5 1.5 0 0 1 3.5 3H4v1h-.5a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5V12h1v.5A1.5 1.5 0 0 1 9.5 14h-6A1.5 1.5 0 0 1 2 12.5v-8z"/></svg><svg class="icon-check" viewBox="0 0 16 16" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 8.5 6.2 11.5 13 4.5"/></svg></button></small><?php endforeach; ?></td>
                        <td<?= $job['status'] === 'failed' ? ' class="status-failed"' : '' ?>><?= e($job['status'] . ' / ' . $job['stage']) ?><?php $line = job_log_tail($job['id']); if ($line): ?><small class="log-line"><?= e($line) ?></small><?php endif; ?></td>
                        <td><?= round((float) $job['progress']) ?>%</td>
                        <td class="dates">
                            <small>Uploaded <time data-utc="<?= e((string) $job['created_at']) ?>"><?= e((string) $job['created_at']) ?></time></small>
                            <small>Started <time data-utc="<?= e((string) ($job['started_at'] ?? '')) ?>"><?= e($job['started_at'] ?: '—') ?></time></small>
                            <small>Ended <time data-utc="<?= e((string) ($job['finished_at'] ?? '')) ?>"><?= e($job['finished_at'] ?: '—') ?></time></small>
                            <small>Encode <?= e(format_elapsed(encode_seconds($job))) ?></small>
                        </td>
                        <td>
                            <?php if ($job['status'] === 'completed'): ?>
                                <a href="<?= e(public_url('/watch/' . $job['id'])) ?>" target="_blank" rel="noopener">Watch</a>
                                ·
                                <span class="nowrap"><a href="<?= e(public_url('/embed/' . $job['id'])) ?>" target="_blank" rel="noopener">Embed</a><button type="button" class="copy" data-copy="<?= e(public_base_url() . '/embed/' . $job['id']) ?>" title="Copy embed link" aria-label="Copy embed link"><svg class="icon-copy" viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M4 1.5A1.5 1.5 0 0 1 5.5 0h6A1.5 1.5 0 0 1 13 1.5v8A1.5 1.5 0 0 1 11.5 11h-6A1.5 1.5 0 0 1 4 9.5v-8zM5.5 1a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5v-8a.5.5 0 0 0-.5-.5h-6z"/><path fill="currentColor" d="M2 4.5A1.5 1.5 0 0 1 3.5 3H4v1h-.5a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5V12h1v.5A1.5 1.5 0 0 1 9.5 14h-6A1.5 1.5 0 0 1 2 12.5v-8z"/></svg><svg class="icon-check" viewBox="0 0 16 16" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 8.5 6.2 11.5 13 4.5"/></svg></button></span>
                                ·
                                <a href="<?= e(url_path('/captions.php') . '?id=' . $job['id']) ?>">Captions</a>
                                ·
                            <?php endif; ?>
                            <a href="<?= e(url_path('/job.php') . '?id=' . $job['id']) ?>">Details</a>
                            ·
                            <a href="<?= e(url_path('/api/jobs/' . $job['id'] . '/log')) ?>" target="_blank" rel="noopener">Log</a>
                            <?php if ($job['status'] !== 'processing'): ?>
                                ·
                                <button type="button" data-delete="<?= e($job['id']) ?>" data-title="<?= e(display_title($job)) ?>">Delete</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
</main>
<script>window.VIDEO_BASE=<?= json_encode(base_path(), JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="<?= e(url_path('/assets/dashboard.js')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/dashboard.js') ?>"></script>
</body>
</html>
