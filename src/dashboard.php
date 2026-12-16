<?php
// Chrome shared by the dashboard pages. The tab strip is links. Each page
// renders only its own panel.

/**
 * @return list<string>
 */
function dashboard_collection_choices(): array
{
    $viewer = current_user();
    if ($viewer && !actor_is_super()) {
        $slugs = [];
        foreach (user_collections((int) $viewer['id']) as $row) {
            $slugs[] = (string) $row['slug'];
        }
        return $slugs;
    }
    $slugs = [];
    foreach (db()->query('SELECT slug FROM collections ORDER BY slug')->fetchAll() as $row) {
        $slugs[] = (string) $row['slug'];
    }
    return $slugs;
}

/**
 * @param list<string> $choices
 */
function dashboard_selected_collection(array $choices): string
{
    $requested = trim((string) ($_GET['collection'] ?? ''));
    if (in_array($requested, $choices, true)) {
        return $requested;
    }
    return count($choices) === 1 ? (string) $choices[0] : '';
}

/**
 * @return array{collection:string,choices:list<string>}
 */
function dashboard_begin(string $tab): array
{
    $choices = dashboard_collection_choices();
    $collection = dashboard_selected_collection($choices);
    $titles = [
        'upload' => 'Bulk Upload',
        'files' => 'Files',
        'jobs' => 'Jobs',
        'library' => 'Library',
        'people' => 'People',
        'migrate' => 'Migrate',
        'logs' => 'Logs',
        'server' => 'Server',
    ];
    $title = $titles[$tab] ?? 'Dashboard';
    $tabs = [
        'library' => 'Library',
        'files' => 'Files',
        'upload' => 'Bulk Upload',
        'jobs' => 'Jobs',
        'logs' => 'Logs',
    ];
    if (actor_is_super()) {
        $tabs['server'] = 'Server';
        $tabs['people'] = 'People';
        $tabs['migrate'] = 'Migrate';
    }
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Video Server · <?= e($title) ?></title>
    <?php favicon_tags(); ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../public/assets/style.css') ?>">
    <?php if ($tab === 'upload' && tus_running()): ?>
        <link rel="stylesheet" href="<?= e(url_path('/assets/uppy.min.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/../public/assets/uppy.min.css') ?>">
    <?php endif; ?>
</head>
<body>
<main>
    <header>
        <h1>Video Server</h1>
        <span class="muted"><?= e(public_base_url()) ?> · <a href="<?= e(url_path('/api-docs.php')) ?>">API</a> · <?= account_nav() ?></span>
        <p class="muted sysinfo"><?= e(server_summary()) ?></p>
    </header>
    <section class="workspace">
        <div class="tablist" role="tablist" aria-label="Dashboard">
            <?php foreach ($tabs as $name => $label): ?>
                <a role="tab" id="tab-<?= e($name) ?>" href="<?= e(dashboard_href($name, $collection)) ?>" aria-selected="<?= $name === $tab ? 'true' : 'false' ?>"<?= $name === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <?php if (!in_array($tab, ['people', 'migrate', 'server'], true)): ?>
        <div class="collection-bar">
            <label>Collection
                <select name="collection" form="upload" <?= $choices === [] ? 'disabled' : 'required' ?>>
                    <?php if (count($choices) !== 1): ?>
                        <option value=""<?= $collection === '' ? ' selected' : '' ?>><?= $choices === [] ? 'No approved collection' : 'Choose a collection' ?></option>
                    <?php endif; ?>
                    <?php foreach ($choices as $slug): ?>
                        <option value="<?= e($slug) ?>"<?= $slug === $collection ? ' selected' : '' ?>><?= e($slug) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <?php endif; ?>
        <div id="panel-<?= e($tab) ?>" class="tabpanel" role="tabpanel" aria-labelledby="tab-<?= e($tab) ?>">
    <?php
    return ['collection' => $collection, 'choices' => $choices];
}

function dashboard_end(string $tab): void
{
    $asset = dirname(__DIR__) . '/public/assets';
    ?>
        </div>
    </section>
</main>
<script>window.VIDEO_BASE=<?= json_encode(base_path(), JSON_UNESCAPED_SLASHES) ?>;window.VIDEO_TUS=<?= ($tab === 'upload' && tus_running()) ? 'true' : 'false' ?>;window.VIDEO_SUPER=<?= actor_is_super() ? 'true' : 'false' ?>;</script>
<script src="<?= e(url_path('/assets/common.js')) ?>?v=<?= (int) filemtime($asset . '/common.js') ?>"></script>
<script src="<?= e(url_path('/assets/dashboard.js')) ?>?v=<?= (int) filemtime($asset . '/dashboard.js') ?>"></script>
    <?php if ($tab === 'library'): ?>
<script src="<?= e(url_path('/assets/library.js')) ?>?v=<?= (int) filemtime($asset . '/library.js') ?>"></script>
    <?php endif; ?>
    <?php if ($tab === 'upload' && tus_running()): ?>
<script type="module" src="<?= e(url_path('/assets/upload.js')) ?>?v=<?= (int) filemtime($asset . '/upload.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
    <?php
}

/**
 * The owner is marked and cannot be removed. Everyone else has a remove button,
 * and a box to add someone by the email they use to sign in.
 *
 * @param list<array{user_id: int|string, email: string, name: string}> $admins
 */
function collection_admin_editor(string $slug, int $ownerId, array $admins): void
{
    echo '<div class="admins">';
    foreach ($admins as $admin) {
        $id = (int) $admin['user_id'];
        $email = (string) $admin['email'];
        if ($id === $ownerId) {
            echo '<div>' . e($email) . ' <small>owner</small></div>';
            continue;
        }
        echo '<form method="post">';
        echo '<input type="hidden" name="csrf" value="' . e(form_csrf()) . '">';
        echo '<input type="hidden" name="slug" value="' . e($slug) . '">';
        echo '<input type="hidden" name="user_id" value="' . $id . '">';
        echo e($email) . ' ';
        echo '<button type="submit" class="texty" name="admin_action" value="remove">Remove</button>';
        echo '</form>';
    }
    echo '<form method="post">';
    echo '<input type="hidden" name="csrf" value="' . e(form_csrf()) . '">';
    echo '<input type="hidden" name="slug" value="' . e($slug) . '">';
    echo '<input type="email" name="email" required placeholder="person@school.edu" maxlength="255" autocomplete="off">';
    echo '<button type="submit" name="admin_action" value="add">Add</button>';
    echo '</form>';
    echo '</div>';
}
