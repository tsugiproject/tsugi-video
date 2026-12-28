<?php
declare(strict_types=1);

// Path, token, and rename checks. Does not touch a collection or the database.

require dirname(__DIR__) . '/src/bootstrap.php';

$failed = 0;

function expect_throw(string $label, callable $fn): void
{
    global $failed;
    try {
        $fn();
        echo "FAIL $label\n";
        $failed++;
    } catch (InvalidArgumentException | RuntimeException) {
        echo "OK   $label\n";
    }
}

function expect_same(string $label, string $actual, string $expected): void
{
    global $failed;
    if ($actual === $expected) {
        echo "OK   $label\n";
        return;
    }
    echo "FAIL $label\n  got $actual\n";
    $failed++;
}

expect_same('nested path', tus_relative('Chapter-01/clip.mp4'), 'Chapter-01/clip.mp4');
expect_same('media.yaml', tus_relative('media.yaml'), 'media.yaml');
expect_same('caption upload', tus_relative('captions/lesson/clip.vtt'), 'captions/lesson/clip.vtt');
expect_same('caption mirror', (string) prepared_caption_name('lesson-01/clip.m4v'), 'captions/lesson-01/clip.vtt');
if (prepared_caption_name('../clip.m4v') !== null) {
    echo "FAIL caption mirror rejects traversal\n";
    $failed++;
} else {
    echo "OK   caption mirror rejects traversal\n";
}
expect_throw('absolute path', static fn () => tus_relative('/etc/passwd.mp4'));
expect_throw('traversal', static fn () => tus_relative('foo/../../clip.mp4'));
expect_throw('hidden segment', static fn () => tus_relative('.hidden/clip.mp4'));
expect_throw('script', static fn () => tus_relative('notes.php'));
expect_throw('caption-sources folder', static fn () => tus_relative('caption-sources/clip.vtt'));
expect_throw('nested caption-sources folder', static fn () => tus_relative('lesson-01/Caption-Sources/clip.vtt'));
expect_same('captions folder still stores', tus_relative('captions/lesson-01/clip.vtt'), 'captions/lesson-01/clip.vtt');

$issued = tus_issue_token(7, 'PY4E');
$read = tus_read_token($issued['token']);
expect_same('token user', (string) $read['user'], '7');
expect_same('token collection', $read['collection'], 'PY4E');
expect_throw('tampered token', static fn () => tus_read_token($issued['token'] . 'x'));
$other = tus_issue_token(7, 'DJ4E');
if ($other['token'] === $issued['token']) {
    echo "FAIL tokens differ by collection\n";
    $failed++;
} else {
    echo "OK   tokens differ by collection\n";
}

$root = sys_get_temp_dir() . '/tus-self-check-' . bin2hex(random_bytes(4));
$staging = $root . '/staging';
$collection = $root . '/collection';
$outside = $root . '/outside';
mkdir($staging, 0777, true);
mkdir($collection, 0777, true);
mkdir($outside, 0777, true);

file_put_contents($staging . '/one', 'new-bytes');
file_put_contents($collection . '/lecture.mp4', 'old-bytes');
tus_move_into($staging, $collection, 'lecture.mp4', $staging . '/one');
expect_same('replace', (string) file_get_contents($collection . '/lecture.mp4'), 'new-bytes');
if (is_file($staging . '/one')) {
    echo "FAIL staging file removed\n";
    $failed++;
} else {
    echo "OK   staging file removed\n";
}

file_put_contents($staging . '/two', 'chapter');
tus_move_into($staging, $collection, 'Chapter-01/clip.mp4', $staging . '/two');
expect_same('nested file', (string) file_get_contents($collection . '/Chapter-01/clip.mp4'), 'chapter');
if (is_dir($collection . '/lecture.mp4')) {
    echo "FAIL top folder name was not created\n";
    $failed++;
} else {
    echo "OK   top folder name was not stored\n";
}

$again = tus_move_into($staging, $collection, 'lecture.mp4', $staging . '/missing');
expect_same('already stored', $again, 'already');

file_put_contents($outside . '/foreign.mp4', 'nope');
expect_throw('source outside staging', static fn () => tus_move_into($staging, $collection, 'foreign.mp4', $outside . '/foreign.mp4'));

if (symlink($outside, $collection . '/linked')) {
    file_put_contents($staging . '/three', 'escape');
    expect_throw('symlink parent', static fn () => tus_move_into($staging, $collection, 'linked/clip.mp4', $staging . '/three'));
    if (is_file($outside . '/clip.mp4')) {
        echo "FAIL symlink wrote outside\n";
        $failed++;
    } else {
        echo "OK   symlink wrote nothing\n";
    }
} else {
    echo "WARN symlink not available\n";
}

$captionRoot = sys_get_temp_dir() . '/caption-mirror-' . bin2hex(random_bytes(4));
mkdir($captionRoot . '/lesson', 0777, true);
mkdir($captionRoot . '/captions/lesson', 0777, true);
mkdir($captionRoot . '/nested/week', 0777, true);
mkdir($captionRoot . '/nested/captions/week', 0777, true);
mkdir($captionRoot . '/captions/nested/week', 0777, true);
mkdir($captionRoot . '/legacy', 0777, true);
mkdir($captionRoot . '/whisper/vtt/legacy', 0777, true);
file_put_contents($captionRoot . '/lesson/clip.m4v', 'video');
file_put_contents($captionRoot . '/captions/lesson/clip.vtt', "WEBVTT\n");
file_put_contents($captionRoot . '/nested/week/clip.m4v', 'video');
file_put_contents($captionRoot . '/nested/captions/week/clip.vtt', "WEBVTT\nnested\n");
file_put_contents($captionRoot . '/captions/nested/week/clip.vtt', "WEBVTT\nhigher\n");
file_put_contents($captionRoot . '/legacy/clip.m4v', 'video');
file_put_contents($captionRoot . '/whisper/vtt/legacy/clip.vtt', "WEBVTT\n");
$captionHash = caption_file_sha256($captionRoot . '/captions/lesson/clip.vtt');
expect_same('caption sha256', (string) $captionHash, hash('sha256', "WEBVTT\n"));
if (caption_file_sha256($captionRoot . '/captions/lesson/missing.vtt') !== null) {
    echo "FAIL missing caption hash\n";
    $failed++;
} else {
    echo "OK   missing caption hash\n";
}
$bigCaption = $captionRoot . '/captions/lesson/big.vtt';
$bigHandle = fopen($bigCaption, 'wb');
if ($bigHandle === false) {
    echo "FAIL oversized caption setup\n";
    $failed++;
} else {
    fwrite($bigHandle, str_repeat('x', (2 * 1024 * 1024) + 1));
    fclose($bigHandle);
    expect_throw('caption larger than 2 MB', static fn () => caption_file_sha256($bigCaption));
}
$found = find_prepared_caption($captionRoot . '/lesson/clip.m4v', $captionRoot);
expect_same('course caption', (string) $found, (string) realpath($captionRoot . '/captions/lesson/clip.vtt'));
$nested = find_prepared_caption($captionRoot . '/nested/week/clip.m4v', $captionRoot);
expect_same('nearest caption', (string) $nested, (string) realpath($captionRoot . '/nested/captions/week/clip.vtt'));
$legacy = find_prepared_caption($captionRoot . '/legacy/clip.m4v', $captionRoot);
expect_same('whisper vtt caption', (string) $legacy, (string) realpath($captionRoot . '/whisper/vtt/legacy/clip.vtt'));
if (find_prepared_caption($captionRoot . '/lesson/clip.m4v', $captionRoot . '/nested') !== null) {
    echo "FAIL caption outside its folder\n";
    $failed++;
} else {
    echo "OK   caption outside its folder\n";
}
if (find_prepared_caption($captionRoot . '/lesson/missing.m4v', $captionRoot) !== null) {
    echo "FAIL missing video has no caption\n";
    $failed++;
} else {
    echo "OK   missing video has no caption\n";
}

$remove = static function (string $path) use (&$remove): void {
    if (is_link($path)) {
        unlink($path);
        return;
    }
    if (is_dir($path)) {
        $handle = opendir($path);
        if ($handle !== false) {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $remove($path . '/' . $name);
            }
            closedir($handle);
        }
        rmdir($path);
        return;
    }
    if (is_file($path)) {
        unlink($path);
    }
};
$remove($root);
$remove($captionRoot);

require dirname(__DIR__) . '/src/migrate.php';

$known = ['py4e' => 'PY4E', 'other' => 'OTHER'];
$ownerOf = static function (?string $source, array $placements) use ($known): string {
    return (string) (migrate_owner_decision($source, $placements, $known)['owner'] ?? '');
};
expect_same('owner from source', $ownerOf('PY4E', []), 'PY4E');
expect_same('owner from one placement', $ownerOf(null, ['PY4E']), 'PY4E');
expect_same('owner when source and placement agree', $ownerOf('py4e', ['PY4E', 'py4e']), 'PY4E');
expect_same('two collections stay unowned', $ownerOf('PY4E', ['OTHER']), '');
expect_same('unknown source stays unowned', $ownerOf('GONE', ['PY4E']), '');
expect_same('nothing named stays unowned', $ownerOf(null, []), '');

$unowned = ['id' => 'abc', 'owner_collection' => null];
$owned = ['id' => 'abc', 'owner_collection' => 'PY4E'];
expect_same('null owner cannot edit', job_collection_may_update($unowned, 'PY4E') ? 'yes' : 'no', 'no');
expect_same('owner can edit', job_collection_may_update($owned, 'py4e') ? 'yes' : 'no', 'yes');
expect_same('other collection cannot edit', job_collection_may_update($owned, 'OTHER') ? 'yes' : 'no', 'no');
$note = job_pointer_note('OTHER', ['intro'], 'PY4E');
expect_same('pointer names the owner', str_contains($note, 'owned by PY4E') ? 'yes' : 'no', 'yes');
expect_same('pointer does not offer a claim', str_contains(strtolower($note), 'claim') ? 'yes' : 'no', 'no');
$nullNote = job_pointer_note('OTHER', ['intro'], null);
expect_same('unowned pointer does not offer a claim', str_contains(strtolower($nullNote), 'claim') ? 'yes' : 'no', 'no');
$missingFolder = sys_get_temp_dir() . '/video-collections-missing-' . bin2hex(random_bytes(4));
expect_same('missing collections folder blocks assign', migrate_folder_error($missingFolder) === null ? 'open' : 'closed', 'closed');
expect_same('unconfigured collections folder blocks assign', migrate_folder_error('') === null ? 'open' : 'closed', 'closed');
$readableFolder = sys_get_temp_dir() . '/video-collections-' . bin2hex(random_bytes(4));
mkdir($readableFolder);
expect_same('readable collections folder', migrate_folder_error($readableFolder) === null ? 'open' : 'closed', 'open');
rmdir($readableFolder);
expect_same('claim helper is gone', function_exists('claim_job_owner') ? 'yes' : 'no', 'no');
expect_same('release helper is gone', function_exists('release_job_owner') ? 'yes' : 'no', 'no');

exit($failed === 0 ? 0 : 1);
