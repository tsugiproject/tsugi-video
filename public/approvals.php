<?php
// Old address for the People page.

require_once dirname(__DIR__) . '/src/bootstrap.php';

admin_auth();
if (!actor_is_super()) {
    http_response_code(403);
    echo 'You cannot approve collections';
    exit;
}

$collection = dashboard_return_collection((string) ($_GET['collection'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && form_csrf_ok()) {
    try {
        decide_application((int) ($_POST['id'] ?? 0), (string) ($_POST['decision'] ?? ''));
    } catch (Throwable $failure) {
        header('Location: ' . url_path('/people.php?error=' . rawurlencode($failure->getMessage()) . ($collection !== '' ? '&collection=' . rawurlencode($collection) : '')));
        exit;
    }
}

header('Location: ' . dashboard_href('people', $collection));
exit;
