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
expect_throw('absolute path', static fn () => tus_relative('/etc/passwd.mp4'));
expect_throw('traversal', static fn () => tus_relative('foo/../../clip.mp4'));
expect_throw('hidden segment', static fn () => tus_relative('.hidden/clip.mp4'));
expect_throw('script', static fn () => tus_relative('notes.php'));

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

exit($failed === 0 ? 0 : 1);
