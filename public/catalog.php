<?php
// Public JSON Catalog for one collection. /watch/{collection}/catalog.json
// is a JSON Feed 1.1 document. Playback is not authenticated.

require_once dirname(__DIR__) . '/src/bootstrap.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    header('Access-Control-Max-Age: 86400');
    header('Cache-Control: no-store');
    http_response_code(204);
    exit;
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD, OPTIONS');
    header('Cache-Control: no-store');
    exit('Method not allowed');
}

$name = (string) ($_GET['collection'] ?? '');
if (preg_match('~^/watch/([A-Za-z0-9][A-Za-z0-9._-]*)/catalog\.json$~', request_path(), $matches) === 1) {
    $name = $matches[1];
}

$catalog = json_catalog($name);
if ($catalog === null) {
    header('Access-Control-Allow-Origin: *');
    fail('Not found', 404);
}

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/feed+json; charset=utf-8');
header('Cache-Control: no-store');
echo json_catalog_document($catalog);
