<?php
// Old dashboard address. Each tab is its own page. This keeps the collection.

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();

$tab = trim((string) ($_GET['tab'] ?? ''));
if (in_array($tab, ['people', 'migrate', 'server'], true) && !actor_is_super()) {
    $tab = 'library';
}
$collection = dashboard_return_collection((string) ($_GET['collection'] ?? ''));
$target = dashboard_href($tab, $collection);
$error = trim((string) ($_GET['error'] ?? ''));
if ($error !== '' && ($tab === '' || $tab === 'people')) {
    $target = url_path('/people.php?error=' . rawurlencode($error) . ($collection !== '' ? '&collection=' . rawurlencode($collection) : ''));
}
header('Location: ' . $target);
exit;
