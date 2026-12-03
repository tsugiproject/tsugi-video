<?php
// Superusers see every person, the collections they own, and the names still waiting.

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();
if (!actor_is_super()) {
    http_response_code(403);
    echo 'You cannot approve collections';
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!form_csrf_ok()) {
        $error = 'The form expired. Try again.';
    } else {
        $decision = (string) ($_POST['decision'] ?? '');
        try {
            decide_application((int) ($_POST['id'] ?? 0), $decision);
            header('Location: ' . url_path('/approvals.php'));
            exit;
        } catch (InvalidArgumentException $failure) {
            $message = $failure->getMessage();
        } catch (Throwable $failure) {
            $message = $failure->getMessage();
        }
    }
}
if (isset($message) && $error === '') {
    $error = $message;
}
$people = people_directory();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>People · Video Server</title>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<main>
    <header>
        <h1>People</h1>
        <span class="muted"><a href="<?= e(url_path('/')) ?>">Dashboard</a> · <?= account_nav() ?></span>
    </header>
    <section>
        <p class="muted">A person can own more than one collection. Approving a name creates that collection and its folder. Rejecting it leaves any collections they already have.</p>
        <?php if ($error !== ''): ?><p class="status-failed"><?= e($error) ?></p><?php endif; ?>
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
                                        <form method="post" action="<?= e(url_path('/approvals.php')) ?>">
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
    </section>
</main>
</body>
</html>
