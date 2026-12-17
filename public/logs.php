<?php
// Logs tab. Newest first, for the collection selected above.
// A person sees logs for collections they administer. Server logs stay with superusers.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();

$kind = (string) ($_GET['kind'] ?? 'all');
if (!in_array($kind, ['all', 'jobs', 'processes'], true)) {
    $kind = 'all';
}
$view = (string) ($_GET['view'] ?? '');
$name = (string) ($_GET['name'] ?? '');
$collection = dashboard_selected_collection(dashboard_collection_choices());

$logs = server_logs();
$jobs = server_log_jobs($logs);
$allowed = visible_collection_slugs();
$readable = [];
foreach ($logs as $log) {
    $id = server_log_job_id($log);
    $job = $id !== null ? ($jobs[$id] ?? null) : null;
    if (!server_log_readable($log, server_log_collections($log, $job), $allowed, $collection)) {
        continue;
    }
    $readable[] = $log;
}

if (isset($_GET['download'])) {
    $download = server_log_pick($readable, $view, $name);
    $path = $download !== null ? server_log_path($download['group'], $download['name']) : null;
    if ($path === null) {
        http_response_code(404);
        echo 'Not found';
        exit;
    }
    $bytes = filesize($path);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    if ($bytes !== false) {
        header('Content-Length: ' . (string) $bytes);
    }
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

$counts = ['all' => count($readable), 'jobs' => 0, 'processes' => 0];
$shown = [];
foreach ($readable as $log) {
    $counts[$log['group'] === 'job' ? 'jobs' : 'processes']++;
    if ($kind === 'jobs' && $log['group'] !== 'job') {
        continue;
    }
    if ($kind === 'processes' && $log['group'] !== 'process') {
        continue;
    }
    $shown[] = $log;
}

$asked = $view !== '' || $name !== '';
$open = $asked ? server_log_pick($readable, $view, $name) : null;
$excerpt = null;
$readError = '';
$path = $open !== null ? server_log_path($open['group'], $open['name']) : null;
if ($path === null) {
    $open = null;
} else {
    try {
        $excerpt = server_log_excerpt($path);
    } catch (RuntimeException $failure) {
        $readError = $failure->getMessage();
    }
}

$state = dashboard_begin('logs');
$collection = $state['collection'];
$filters = [
    'all' => 'All',
    'jobs' => 'Jobs',
    'processes' => 'Processes',
];
$openId = $open !== null ? server_log_job_id($open) : null;
$openJob = $openId !== null ? ($jobs[$openId] ?? null) : null;
$showCollection = $collection === '';
?>
<p class="muted"><?php if ($collection !== ''): ?>Newest first for <?= e($collection) ?>. Job logs are videos in this collection. Media scan logs are this collection's process logs, and a few earlier runs stay in the list.<?php elseif (actor_is_super()): ?>Newest first across every collection. Choose a collection to narrow the list. Server logs, such as tusd and the worker cron, stay in this view.<?php else: ?>Newest first for the collections you administer. Choose a collection to narrow the list.<?php endif; ?> Open a log to read it. Download saves that one file.</p>
<div class="tablist" role="tablist" aria-label="Logs">
    <?php foreach ($filters as $filter => $label): ?>
        <a role="tab" href="<?= e(server_log_href($collection, $filter)) ?>" aria-selected="<?= $filter === $kind ? 'true' : 'false' ?>"><?= e($label) ?> (<?= (int) $counts[$filter] ?>)</a>
    <?php endforeach; ?>
</div>
<?php if ($kind === 'processes'): ?>
    <p class="muted">A media scan log does not appear until that Process run is done.</p>
<?php endif; ?>
<?php if ($asked && $open === null): ?>
    <p class="status-failed">That log is not on disk.</p>
<?php elseif ($open !== null): ?>
    <div class="log-view" id="log-view">
        <h2><?= e(server_log_heading($open, $openJob)) ?></h2>
        <p class="muted"><?= e(server_log_kind_label($open)) ?> · <?= e(server_log_relative($open)) ?> · <?= e(format_bytes($open['bytes'])) ?> · <time data-utc="<?= e(gmdate('Y-m-d H:i:s', $open['mtime'])) ?>"><?= e(gmdate('Y-m-d H:i:s', $open['mtime'])) ?></time><?php if ($openJob !== null): ?> · <a href="<?= e(url_path('/job.php?id=' . $openJob['id'])) ?>">Job</a><?php endif; ?></p>
        <p class="actions"><a href="<?= e(server_log_href($collection, $kind, ['view' => $open['group'], 'name' => $open['name'], 'download' => '1'])) ?>">Download</a> · <a href="<?= e(server_log_href($collection, $kind)) ?>">Close</a></p>
        <?php if ($readError !== ''): ?>
            <p class="status-failed"><?= e($readError) ?></p>
        <?php elseif ($excerpt !== null && $excerpt['truncated']): ?>
            <p class="muted">Showing the last <?= e(format_bytes(strlen($excerpt['text']))) ?> of <?= e(format_bytes($excerpt['bytes'])) ?>. Download the file for the rest.</p>
        <?php endif; ?>
        <?php if ($excerpt !== null && $excerpt['text'] !== ''): ?>
            <pre class="logbox tall"><?= e($excerpt['text']) ?></pre>
        <?php elseif ($excerpt !== null): ?>
            <p class="muted">This log is empty.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($shown === []): ?>
    <p class="muted"><?php if ($kind === 'jobs'): ?><?= $collection === '' ? 'No job logs yet.' : 'No job logs for this collection yet.' ?><?php elseif ($kind === 'processes'): ?><?= $collection === '' ? 'No process logs yet.' : 'No process log for this collection yet.' ?><?php elseif ($collection !== ''): ?>No logs for this collection yet.<?php else: ?>No logs yet.<?php endif; ?></p>
<?php else: ?>
    <table>
        <thead>
            <tr><th>Modified</th><th>Kind</th><?php if ($showCollection): ?><th>Collection</th><?php endif; ?><th>Log</th><th>Size</th><th></th></tr>
        </thead>
        <tbody>
            <?php foreach ($shown as $log): ?>
                <?php
                $id = server_log_job_id($log);
                $job = $id !== null ? ($jobs[$id] ?? null) : null;
                $viewing = $open !== null && $open['group'] === $log['group'] && $open['name'] === $log['name'];
                $collections = server_log_shown_slugs(server_log_collections($log, $job), $allowed);
                ?>
                <tr<?= $viewing ? ' class="log-open"' : '' ?>>
                    <td class="dates"><time data-utc="<?= e(gmdate('Y-m-d H:i:s', $log['mtime'])) ?>"><?= e(gmdate('Y-m-d H:i:s', $log['mtime'])) ?></time></td>
                    <td><?= e(server_log_kind_label($log)) ?></td>
                    <?php if ($showCollection): ?>
                        <td><?= $collections === [] ? 'Server' : e(implode(', ', $collections)) ?></td>
                    <?php endif; ?>
                    <td>
                        <?= e(server_log_heading($log, $job)) ?>
                        <small><?= e(server_log_relative($log)) ?></small>
                        <?php if ($job !== null): ?>
                            <small><?php if ($job['status'] === 'failed'): ?><span class="status-failed"><?= e($job['status']) ?></span><?php else: ?><?= e($job['status']) ?><?php endif; ?><?php if ($job['owner_collection'] !== null && $job['owner_collection'] !== ''): ?> · <?= e($job['owner_collection']) ?><?php endif; ?> · <a href="<?= e(url_path('/job.php?id=' . $job['id'])) ?>">Job</a></small>
                        <?php elseif ($log['group'] === 'job'): ?>
                            <small>No job row</small>
                        <?php endif; ?>
                    </td>
                    <td><?= e(format_bytes($log['bytes'])) ?></td>
                    <td class="nowrap">
                        <?php if ($viewing): ?>
                            Viewing
                        <?php else: ?>
                            <a href="<?= e(server_log_href($collection, $kind, ['view' => $log['group'], 'name' => $log['name']])) ?>#log-view">View</a>
                        <?php endif; ?>
                        ·
                        <a href="<?= e(server_log_href($collection, $kind, ['view' => $log['group'], 'name' => $log['name'], 'download' => '1'])) ?>">Download</a>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
<?php
dashboard_end('logs');
