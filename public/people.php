<?php
// People tab. Superusers approve and reject collection names here.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();
if (!actor_is_super()) {
    http_response_code(403);
    echo 'You cannot approve collections';
    exit;
}

$peopleError = '';
if (isset($_GET['error']) && is_string($_GET['error']) && $_GET['error'] !== '') {
    $peopleError = $_GET['error'];
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['decision'])) {
    if (!form_csrf_ok()) {
        $peopleError = 'The form expired. Try again.';
    } else {
        try {
            $held = dashboard_return_collection((string) ($_GET['collection'] ?? ''));
            if ($held === '') {
                $held = dashboard_selected_collection(dashboard_collection_choices());
            }
            decide_application((int) ($_POST['id'] ?? 0), (string) $_POST['decision']);
            header('Location: ' . dashboard_href('people', $held));
            exit;
        } catch (Throwable $failure) {
            $peopleError = $failure->getMessage();
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['admin_action'])) {
    if (!form_csrf_ok()) {
        $peopleError = 'The form expired. Try again.';
    } else {
        try {
            $held = dashboard_return_collection((string) ($_GET['collection'] ?? ''));
            if ($held === '') {
                $held = dashboard_selected_collection(dashboard_collection_choices());
            }
            apply_collection_admin_action();
            header('Location: ' . dashboard_href('people', $held));
            exit;
        } catch (Throwable $failure) {
            $peopleError = $failure->getMessage();
        }
    }
}

dashboard_begin('people');
?>
<p class="muted">A person can administer more than one collection, and a collection can have more than one administrator. Approving a name creates that collection and its folder. The applicant is the owner and stays. Anyone else you add has to have signed in once. Rejecting a request leaves collections they already administer.</p>
<?php if ($peopleError !== ''): ?><p class="status-failed"><?= e($peopleError) ?></p><?php endif; ?>
<?php $people = people_directory(); ?>
<?php if ($people === []): ?>
    <p class="muted">Nobody has signed in yet.</p>
<?php else: ?>
    <table>
        <thead><tr><th>Person</th><th>Collections</th><th>Waiting</th></tr></thead>
        <tbody>
            <?php foreach ($people as $person): ?>
                <tr>
                    <td><?= e((string) $person['email']) ?><?php if ((int) $person['is_super'] === 1): ?> <small>superuser</small><?php endif; ?><?php if (trim((string) $person['name']) !== '' && strcasecmp((string) $person['name'], (string) $person['email']) !== 0): ?><small><?= e((string) $person['name']) ?></small><?php endif; ?></td>
                    <td><?php if ($person['collections'] === []): ?><span class="muted">None</span><?php else: ?><?php foreach ($person['collections'] as $slug): ?><code><?= e($slug) ?></code> <?php endforeach; ?><?php endif; ?></td>
                    <td>
                        <?php if ($person['pending'] === []): ?>
                            <span class="muted">—</span>
                        <?php else: ?>
                            <?php foreach ($person['pending'] as $request): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf" value="<?= e(form_csrf()) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $request['id'] ?>">
                                    <code><?= e((string) $request['slug']) ?></code>
                                    <?php if (trim((string) ($request['note'] ?? '')) !== ''): ?><small><?= e((string) $request['note']) ?></small><?php endif; ?>
                                    <button type="submit" name="decision" value="approved">Approve</button>
                                    <button type="submit" class="texty" name="decision" value="rejected">Reject</button>
                                </form>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
<h2>Administrators</h2>
<?php $managed = collections_with_admins(); ?>
<?php if ($managed === []): ?>
    <p class="muted">No collections yet.</p>
<?php else: ?>
    <table>
        <thead><tr><th>Collection</th><th>Administrators</th></tr></thead>
        <tbody>
            <?php foreach ($managed as $collection): ?>
                <tr>
                    <td><code><?= e((string) $collection['slug']) ?></code></td>
                    <td><?php collection_admin_editor((string) $collection['slug'], (int) $collection['owner_id'], $collection['admins']); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
<?php
dashboard_end('people');
