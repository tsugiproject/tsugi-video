<?php
// Ask for a collection name. A superuser approves it before the collection folder exists.

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/dashboard.php';

admin_auth();
$user = current_user();
if ($user === null) {
    header('Location: ' . url_path('/login.php') . '?next=' . rawurlencode('/apply.php'));
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!form_csrf_ok()) {
        $error = 'The form expired. Try again.';
    } elseif (isset($_POST['admin_action'])) {
        try {
            apply_collection_admin_action();
            header('Location: ' . url_path('/apply.php'));
            exit;
        } catch (InvalidArgumentException $failure) {
            $error = $failure->getMessage();
        }
    } else {
        try {
            request_collection((int) $user['id'], (string) ($_POST['slug'] ?? ''), (string) ($_POST['note'] ?? ''));
            header('Location: ' . url_path('/apply.php'));
            exit;
        } catch (InvalidArgumentException $failure) {
            $error = $failure->getMessage();
        }
    }
}
$applications = user_applications((int) $user['id']);
$collections = user_collections((int) $user['id']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Apply for a Collection · Video Server</title>
    <?php favicon_tags(); ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<main>
    <header>
        <h1>Apply for a Collection</h1>
        <span class="muted"><a href="<?= e(url_path('/')) ?>">Dashboard</a> · <?= account_nav() ?></span>
    </header>
    <section>
        <p class="muted">The name becomes the public playlist, as in <code>PY4E</code>. Nothing is created until a superuser approves it. Approval also creates the collection folder on the media volume. You can request another name later. Each one is a separate collection. On a collection you administer, add another person by the email they use to sign in. The owner stays.</p>
        <?php if ($error !== ''): ?><p class="status-failed"><?= e($error) ?></p><?php endif; ?>
        <form method="post" action="<?= e(url_path('/apply.php')) ?>">
            <input type="hidden" name="csrf" value="<?= e(form_csrf()) ?>">
            <label>Collection name <input type="text" name="slug" required placeholder="PY4E" maxlength="64"></label>
            <label>Note <input type="text" name="note" placeholder="What the course is"></label>
            <button type="submit">Request</button>
        </form>
    </section>
    <section>
        <h2>Your collections</h2>
        <?php if ($collections === []): ?>
            <p class="muted">None yet.</p>
        <?php else: ?>
            <ul class="admins">
                <?php foreach ($collections as $collection): ?>
                    <li>
                        <code><?= e((string) $collection['slug']) ?></code>
                        <?php collection_admin_editor((string) $collection['slug'], (int) $collection['owner_id'], collection_admins((string) $collection['slug'])); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section>
        <h2>Your requests</h2>
        <?php if ($applications === []): ?>
            <p class="muted">None yet.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Name</th><th>Status</th><th>Note</th></tr></thead>
                <tbody>
                    <?php foreach ($applications as $application): ?>
                        <tr>
                            <td><code><?= e((string) $application['slug']) ?></code></td>
                            <td><?= e((string) $application['status']) ?></td>
                            <td><?= e((string) ($application['note'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
