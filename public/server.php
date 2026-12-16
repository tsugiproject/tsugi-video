<?php
// Server tab. Superusers scan the Apache access log for 404s and 500s.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();
if (!actor_is_super()) {
    http_response_code(403);
    echo 'You cannot read the server log';
    exit;
}

$scan = isset($_GET['scan']);
$files = $scan ? apache_access_log_files() : [];
$result = null;
$error = '';
if ($scan && $files === []) {
    $error = 'No Apache access log was found in /var/log/apache2, /var/logs/apache2, or the MAMP logs. Set paths.apache_access_log if it lives somewhere else.';
} elseif ($scan) {
    try {
        $result = apache_scan_files($files);
    } catch (RuntimeException $failure) {
        $error = $failure->getMessage();
    }
}
$shown = $result === null ? [] : array_slice($result['groups'], 0, 100);

$state = dashboard_begin('server');
$collection = $state['collection'];
$again = ['scan' => '1'];
if ($collection !== '') {
    $again['collection'] = $collection;
}
$scanHref = url_path('/server.php?' . http_build_query($again, '', '&', PHP_QUERY_RFC3986));
$closeHref = dashboard_href('server', $collection);
?>
<p class="muted">Reads the current Apache access log when you ask. 404s and status 500 or higher. The whole file is read each time.</p>
<?php if (!$scan): ?>
    <p><a class="button-link" href="<?= e($scanHref) ?>">Scan access log</a></p>
<?php else: ?>
    <p class="actions"><a href="<?= e($closeHref) ?>">Close</a></p>
    <?php if ($error !== ''): ?>
        <p class="status-failed"><?= e($error) ?></p>
    <?php elseif ($result !== null): ?>
        <p class="muted"><?php
            $names = array_map(static fn (string $file): string => basename($file), $result['files']);
            echo e(implode(', ', $names));
            echo ' · ' . e(format_bytes($result['bytes']));
            echo ' · ' . (int) $result['lines'] . ' lines';
            echo ' · ' . e(number_format($result['seconds'], 2)) . 's';
        ?></p>
        <?php if ($result['by_status'] === []): ?>
            <p class="muted">No 404s or 500s.</p>
        <?php else: ?>
            <p><?php
                $bits = [];
                foreach ($result['by_status'] as $status => $count) {
                    $bits[] = (int) $status . ' × ' . (int) $count;
                }
                echo e(implode(', ', $bits));
                if ($result['omitted'] > 0) {
                    echo '. ' . (int) $result['omitted'] . ' more did not fit in the summary.';
                }
            ?></p>
            <?php if (count($result['groups']) > count($shown)): ?>
                <p class="muted">Showing <?= count($shown) ?> of <?= count($result['groups']) ?> paths.</p>
            <?php endif; ?>
            <table>
                <thead><tr><th>Status</th><th>Count</th><th>Method</th><th>Path</th><th>Last</th></tr></thead>
                <tbody>
                    <?php foreach ($shown as $hit): ?>
                        <tr>
                            <td<?= $hit['status'] >= 500 ? ' class="status-failed"' : '' ?>><?= (int) $hit['status'] ?></td>
                            <td><?= (int) $hit['count'] ?></td>
                            <td><?= e($hit['method']) ?></td>
                            <td class="sha"><?= e($hit['path']) ?></td>
                            <td class="dates"><?= e($hit['last']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
<?php
dashboard_end('server');
