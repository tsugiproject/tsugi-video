<?php
// Jobs tab. The queue for the selected collection, refreshed by dashboard.js.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$state = dashboard_begin('jobs');
$collection = $state['collection'];
$queue = dashboard_jobs($collection);
$jobs = $queue['jobs'];
$counts = $collection === ''
    ? ['queued' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0]
    : job_counts($collection);
?>
<div class="stats">
    <?php foreach ($counts as $name => $count): ?>
        <div class="stat">
            <small><?= e(ucfirst($name)) ?></small>
            <strong id="count-<?= e($name) ?>"><?= $count ?></strong>
        </div>
    <?php endforeach; ?>
</div>
<p id="jobs-note" class="muted"><?= $collection === '' ? 'Choose a collection' : e($collection) . ' · oldest first, plus the latest finished video' ?> · refreshes every 5 seconds</p>
<p id="jobs-empty" class="muted"<?= $jobs === [] ? '' : ' hidden' ?>><?= $collection === '' ? 'Choose a collection.' : 'No jobs in this collection yet.' ?></p>
<table id="jobs-table"<?= $jobs === [] ? ' hidden' : '' ?>>
    <thead>
        <tr><th>Title</th><th>Stage</th><th>Progress</th><th>When</th><th>Actions</th></tr>
    </thead>
    <tbody id="jobs">
        <?php foreach ($jobs as $job): ?>
            <tr>
                <td><a href="<?= e(url_path('/job.php') . '?id=' . $job['id'] . ($collection !== '' ? '&collection=' . rawurlencode($collection) : '')) ?>"><?= e(display_title($job)) ?></a><small><?= e($job['original_name']) ?></small><small class="sha"><?= e($job['id']) ?></small><?php foreach (job_placements($job['id']) as $slot): ?><small class="nowrap"><a href="<?= e(public_url('/watch/' . rawurlencode($slot['collection']) . '/' . rawurlencode($slot['logical_key']))) ?>" target="_blank" rel="noopener"><?= e($slot['collection'] . ' / ' . $slot['logical_key'] . (!empty($slot['pending']) ? ' (waiting)' : '')) ?></a><button type="button" class="copy" data-copy="<?= e($slot['embed_url']) ?>" title="Copy embed link" aria-label="Copy embed link"><svg class="icon-copy" viewBox="0 0 16 16" aria-hidden="true"><path fill="currentColor" d="M4 1.5A1.5 1.5 0 0 1 5.5 0h6A1.5 1.5 0 0 1 13 1.5v8A1.5 1.5 0 0 1 11.5 11h-6A1.5 1.5 0 0 1 4 9.5v-8zM5.5 1a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5v-8a.5.5 0 0 0-.5-.5h-6z"/><path fill="currentColor" d="M2 4.5A1.5 1.5 0 0 1 3.5 3H4v1h-.5a.5.5 0 0 0-.5.5v8a.5.5 0 0 0 .5.5h6a.5.5 0 0 0 .5-.5V12h1v.5A1.5 1.5 0 0 1 9.5 14h-6A1.5 1.5 0 0 1 2 12.5v-8z"/></svg><svg class="icon-check" viewBox="0 0 16 16" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M3 8.5 6.2 11.5 13 4.5"/></svg></button></small><?php endforeach; ?></td>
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
                        <?php
                        $captionsHref = ['id' => $job['id']];
                        if ($collection !== '') {
                            $captionsHref['collection'] = $collection;
                            try {
                                $captionKey = caption_edit_key((string) $job['id'], $collection, '');
                                if ($captionKey !== '') {
                                    $captionsHref['key'] = $captionKey;
                                }
                            } catch (InvalidArgumentException) {
                            }
                        }
                        ?>
                        <a href="<?= e(url_path('/captions.php') . '?' . http_build_query($captionsHref, '', '&', PHP_QUERY_RFC3986)) ?>">Captions</a>
                        ·
                    <?php endif; ?>
                    <a href="<?= e(url_path('/job.php') . '?id=' . $job['id'] . ($collection !== '' ? '&collection=' . rawurlencode($collection) : '')) ?>">Details</a>
                    ·
                    <a href="<?= e(url_path('/api/jobs/' . $job['id'] . '/log')) ?>" target="_blank" rel="noopener">Log</a>
                    <?php if ($job['status'] !== 'processing'): ?>
                        ·
                        <button type="button" data-delete="<?= e($job['id']) ?>" data-title="<?= e(display_title($job)) ?>" data-views="<?= (int) ($job['views'] ?? 0) ?>" data-last-viewed="<?= e((string) ($job['last_viewed_at'] ?? '')) ?>">Delete</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php
dashboard_end('jobs');
