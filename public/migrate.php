<?php
// Superuser page for idempotent database upgrades. GET only reads.
// Opening this page does not create tables or add columns.

$GLOBALS['video_skip_schema'] = true;

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';
require_once dirname(__DIR__) . '/src/migrate.php';

admin_auth();
if (!actor_is_super()) {
    http_response_code(403);
    echo 'You cannot run migrations';
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!form_csrf_ok()) {
        $error = 'The form expired. Try again.';
    } else {
        try {
            $step = (string) ($_POST['step'] ?? '');
            $message = $step === 'owner-resolve'
                ? migrate_assign_owner((string) ($_POST['job'] ?? ''), (string) ($_POST['collection'] ?? ''))
                : migrate_apply($step);
            $_SESSION['migrate_notice'] = $message;
            header('Location: ' . url_path('/migrate.php'));
            exit;
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        }
    }
}

$notice = '';
if (isset($_SESSION['migrate_notice']) && is_string($_SESSION['migrate_notice'])) {
    $notice = $_SESSION['migrate_notice'];
    unset($_SESSION['migrate_notice']);
}

dashboard_begin('migrate');
?>
<p class="muted">Run these in order while uploads, scans, and the worker are stopped. Opening this page does not change the database. A finished step stays finished, and running it again does not redo the work. A new installation already shows these as done.</p>
<?php if ($error !== ''): ?><p class="status-failed"><?= e($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p><?= e($notice) ?></p><?php endif; ?>
<?php $number = 0; ?>
<?php foreach (migrate_catalog() as $step): ?>
    <?php
    $number++;
    $status = migrate_status($step['id']);
    $state = (string) $status['state'];
    ?>
    <h2><?= $number ?>. <?= e($step['title']) ?></h2>
    <p><?= e($step['explain']) ?></p>
    <p<?= $status['warning'] ? ' class="status-failed"' : '' ?>><strong><?= e(migrate_state_label($state)) ?>.</strong> <?= e((string) $status['summary']) ?></p>
    <?php if ($state === 'ready' && $step['id'] === 'owner-assign' && $status['rows'] !== []): ?>
        <table>
            <thead><tr><th>Video</th><th>Source</th><th>Placements</th><th>Result</th></tr></thead>
            <tbody>
                <?php foreach ($status['rows'] as $row): ?>
                    <tr>
                        <td><?= e($row['title']) ?><small class="sha"><?= e($row['id']) ?></small></td>
                        <td><small><?= e($row['source']) ?></small></td>
                        <td><small><?= e($row['placements']) ?></small></td>
                        <td><?= $row['decision'] !== '' ? e('Assign ' . $row['decision']) : e($row['reason']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?php if ($state === 'ready' && $step['id'] === 'owner-resolve'): ?>
        <table>
            <thead><tr><th>Video</th><th>Source</th><th>Placements</th><th>Owner</th></tr></thead>
            <tbody>
                <?php foreach ($status['rows'] as $row): ?>
                    <tr>
                        <td><?= e($row['title']) ?><small class="sha"><?= e($row['id']) ?></small></td>
                        <td><small><?= e($row['source']) ?></small></td>
                        <td><small><?= e($row['placements']) ?></small></td>
                        <td>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= e(form_csrf()) ?>">
                                <input type="hidden" name="step" value="owner-resolve">
                                <input type="hidden" name="job" value="<?= e($row['id']) ?>">
                                <select name="collection" required>
                                    <option value="">Choose</option>
                                    <?php foreach ($status['collections'] as $slug): ?>
                                        <option value="<?= e($slug) ?>"><?= e($slug) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit">Assign</button>
                            </form>
                            <small><?= e($row['reason']) ?></small>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?php if ($state === 'ready' && $step['id'] !== 'owner-resolve'): ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(form_csrf()) ?>">
            <button type="submit" name="step" value="<?= e($step['id']) ?>">
                <?php if ($step['id'] === 'owner-column'): ?>Add column<?php elseif ($step['id'] === 'owner-assign'): ?>Assign clear owners<?php else: ?>Require an owner<?php endif; ?>
            </button>
        </form>
    <?php endif; ?>
<?php endforeach; ?>
<?php $owned = migrate_owned_rows(); ?>
<details>
    <summary>Current owners<?php if ($owned !== []): ?> (<?= count($owned) ?>)<?php endif; ?></summary>
    <?php if (migrate_owner_column() === null): ?>
        <p class="muted">The owner column is not in this database yet.</p>
    <?php elseif ($owned === []): ?>
        <p class="muted">No video has an owner yet.</p>
    <?php else: ?>
        <table>
            <thead><tr><th>Video</th><th>Owner</th><th>Source</th><th>Placements</th></tr></thead>
            <tbody>
                <?php foreach ($owned as $row): ?>
                    <tr>
                        <td><?= e($row['title']) ?><small class="sha"><?= e($row['id']) ?></small></td>
                        <td><?= e($row['owner']) ?></td>
                        <td><small><?= e($row['source']) ?></small></td>
                        <td><small><?= e($row['placements']) ?></small></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</details>
<?php
dashboard_end('migrate');
