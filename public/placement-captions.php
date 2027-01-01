<?php
// Serve one caption track that belongs to a collection key.

require_once dirname(__DIR__) . '/src/bootstrap.php';

$collection = (string) ($_GET['collection'] ?? '');
$key = (string) ($_GET['key'] ?? '');
$file = str_replace('\\', '/', (string) ($_GET['file'] ?? ''));
if (!preg_match('/^captions\.vtt$|^captions-[a-z]{2,3}\.vtt$/', $file)) {
    http_response_code(404);
    exit('Not found');
}

$slot = placement_slot($collection, $key);
if ($slot === null || !placement_uses_own_captions($slot)) {
    http_response_code(404);
    exit('Not found');
}

$root = realpath(placement_caption_dir($slot['collection'], $slot['logical_key']));
$path = $root === false ? false : realpath($root . '/' . $file);
if ($root === false || $path === false || !is_file($path) || !str_starts_with($path, $root . '/')) {
    http_response_code(404);
    exit('Not found');
}

header('Content-Type: text/vtt');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;
