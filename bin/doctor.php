<?php
// Print whether this machine can process a video. Warnings still exit non-zero.

require dirname(__DIR__) . '/src/bootstrap.php';

$errors = 0;

foreach (['pdo_mysql', 'fileinfo'] as $extension) {
    $ok = extension_loaded($extension);
    echo ($ok ? 'OK' : 'FAIL') . " PHP $extension\n";
    if (!$ok) {
        $errors++;
    }
}

$mysql = mysql_config();
echo 'mysql: ' . $mysql['dsn'] . "\n";

$storage = rtrim(pathof('storage'), '/');
echo 'storage: ' . $storage . "\n";
echo 'lock_file: ' . pathof('lock_file') . "\n";
echo 'collections: ' . collections_root() . "\n";
echo 'work: ' . ($storage === '' ? '' : $storage . '/work') . "\n";
echo 'media: ' . ($storage === '' ? '' : $storage . '/media') . "\n";

foreach (['ffmpeg', 'ffprobe', 'whisper'] as $key) {
    $binary = pathof($key);
    $command = 'command -v ' . escapeshellarg($binary) . ' 2>/dev/null';
    $ok = is_executable($binary) || (bool) trim((string) shell_exec($command));
    echo ($ok ? 'OK' : 'WARN') . " $key: $binary\n";
    if (!$ok) {
        $errors++;
    }
}

$model = pathof('whisper_model');
$ok = is_file($model);
echo ($ok ? 'OK' : 'WARN') . " model: $model\n";

$requiredMount = cfg()['paths']['required_mount'] ?? null;
$mountPath = is_string($requiredMount) && $requiredMount !== '' ? ': ' . $requiredMount : '';
try {
    require_media_mount();
    echo 'OK required media mount' . $mountPath . "\n";
} catch (Throwable $error) {
    echo 'WARN ' . $error->getMessage() . "\n";
    $errors++;
}

$storage = pathof('storage');
$writable = is_dir($storage) && is_writable($storage);
echo ($writable ? 'OK' : 'WARN') . " storage writable\n";

try {
    db()->query('SELECT 1');
    echo "OK mysql\n";
} catch (Throwable $error) {
    echo 'FAIL mysql: ' . $error->getMessage() . "\n";
    $errors++;
}

if (tus_enabled()) {
    $binary = tus_binary();
    $ready = tus_binary_ready($binary);
    echo ($ready ? 'OK' : 'WARN') . " tusd: $binary\n";
    if (!$ready) {
        $errors++;
    }
    $listening = tus_running();
    echo ($listening ? 'OK' : 'WARN') . " tusd listening\n";
    if (!$listening) {
        $errors++;
    }
    try {
        echo 'tus staging: ' . tus_staging_dir() . "\n";
        echo 'tus url path: ' . tus_public_base_path() . "\n";
        $public = realpath(dirname(__DIR__) . '/public');
        if (is_string($public) && !doctor_apache_site($public, tus_public_base_path(), tus_listen())) {
            $errors++;
        }
    } catch (Throwable $error) {
        echo 'WARN tus: ' . $error->getMessage() . "\n";
        $errors++;
    }
} else {
    echo "tus: disabled\n";
}

exit($errors ? 1 : 0);

// Ubuntu keeps the live vhost in sites-available. The app's root .htaccess
// proxy is never read when DocumentRoot is public/, so /tus/ 404s until this
// vhost proxies it. Macs have no such directory and skip the check.
/** @param array{host: string, port: string} $listen */
function doctor_apache_site(string $public, string $urlPath, array $listen): bool
{
    $available = '/etc/apache2/sites-available';
    if (!is_dir($available)) {
        return true;
    }
    if (!is_readable($available)) {
        echo "WARN apache site: cannot read $available\n";
        return false;
    }

    $enabled = [];
    foreach (doctor_apache_files('/etc/apache2/sites-enabled') as $file) {
        $real = realpath($file);
        if (is_string($real)) {
            $enabled[$real] = true;
        }
    }

    /** @var list<array{https: bool, body: string, file: string}> $appBlocks */
    $appBlocks = [];
    $disabled = null;
    foreach (doctor_apache_files($available) as $file) {
        $real = realpath($file);
        $text = doctor_apache_included(doctor_apache_uncommented($file));
        $blocks = doctor_vhost_blocks($text);
        if ($blocks === []) {
            $blocks = [['https' => false, 'body' => $text]];
        }
        $isEnabled = is_string($real) && isset($enabled[$real]);
        foreach ($blocks as $block) {
            if (!doctor_block_has_public($block['body'], $public)) {
                continue;
            }
            if (!$isEnabled) {
                $disabled = basename($file);
                continue;
            }
            $appBlocks[] = [
                'https' => $block['https'],
                'body' => $block['body'],
                'file' => basename($file),
            ];
        }
    }

    $target = 'http://' . $listen['host'] . ':' . $listen['port'] . $urlPath;
    $httpsBlocks = array_values(array_filter(
        $appBlocks,
        /** @param array{https: bool, body: string, file: string} $block */
        static function (array $block): bool {
            return $block['https'];
        }
    ));
    $checking = $httpsBlocks !== [] ? $httpsBlocks : $appBlocks;
    foreach ($checking as $block) {
        $proxied = doctor_block_proxies($block['body'], $urlPath, $target);
        $proto = doctor_block_sets_https($block['body']);
        if ($proxied && (!$block['https'] || $proto)) {
            echo "OK apache site\n";
            return true;
        }
    }

    if ($appBlocks === [] && $disabled !== null) {
        echo "WARN apache site: $available/$disabled points at this app but is not enabled. Run a2ensite " . basename($disabled, '.conf') . "\n";
    } elseif ($checking === []) {
        echo "WARN apache site: no enabled vhost in $available has DocumentRoot $public\n";
    } else {
        $block = $checking[0];
        $why = doctor_block_proxies($block['body'], $urlPath, $target)
            ? 'does not set X-Forwarded-Proto to https'
            : 'does not proxy ' . $urlPath;
        echo 'WARN apache site: ' . $available . '/' . $block['file'] . ' ' . $why . "\n";
    }
    echo "Add this inside the *:443 VirtualHost for this app, then apachectl configtest && apachectl graceful:\n";
    echo "    DocumentRoot $public\n";
    echo "    ProxyPreserveHost On\n";
    echo "    ProxyPass $urlPath $target\n";
    echo "    ProxyPassReverse $urlPath $target\n";
    echo "    RequestHeader set X-Forwarded-Proto \"https\"\n";
    echo "    RequestHeader unset X-Forwarded-Host\n";
    echo "    LimitRequestBody 0\n";
    echo "    ProxyTimeout 600\n";
    echo "    Timeout 600\n";
    echo "The root .htaccess proxy is not used while DocumentRoot is public/.\n";
    return false;
}

function doctor_apache_uncommented(string $path): string
{
    $raw = file_get_contents($path);
    if (!is_string($raw)) {
        return '';
    }
    $kept = [];
    foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        $stripped = preg_replace('/(^|\s)#.*$/', '$1', $line);
        $kept[] = is_string($stripped) ? $stripped : $line;
    }
    return implode("\n", $kept);
}

function doctor_apache_included(string $text): string
{
    $found = [];
    preg_match_all('/^\s*Include(?:Optional)?\s+"?([^"\s]+)"?/m', $text, $found);
    if ($found[1] === []) {
        return $text;
    }
    $extra = '';
    foreach ($found[1] as $path) {
        foreach (glob($path) ?: [] as $file) {
            if (is_file($file)) {
                $extra .= "\n" . doctor_apache_uncommented($file);
            }
        }
    }
    return $text . $extra;
}

/** @return list<string> */
function doctor_apache_files(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file) || is_link($file)) {
            $out[] = $file;
        }
    }
    return $out;
}

/** @return list<array{https: bool, body: string}> */
function doctor_vhost_blocks(string $text): array
{
    $matches = [];
    preg_match_all('/<VirtualHost\b([^>]*)>(.*?)<\/VirtualHost>/is', $text, $matches, PREG_SET_ORDER);
    if ($matches === []) {
        return [];
    }
    $blocks = [];
    foreach ($matches as $match) {
        $blocks[] = ['https' => str_contains($match[1], ':443'), 'body' => $match[2]];
    }
    return $blocks;
}

function doctor_block_has_public(string $body, string $public): bool
{
    $found = [];
    preg_match_all('/^\s*DocumentRoot\s+"?([^"\s]+)"?/m', $body, $found);
    if ($found[1] === []) {
        return false;
    }
    foreach ($found[1] as $root) {
        $real = realpath($root);
        if ($real === $public || rtrim($root, '/') === rtrim($public, '/')) {
            return true;
        }
    }
    return false;
}

function doctor_block_proxies(string $body, string $urlPath, string $target): bool
{
    $path = preg_quote(rtrim($urlPath, '/') . '/', '/');
    $dest = preg_quote($target, '/');
    $proxy = '/^\s*ProxyPass\s+"?' . $path . '"?\s+"?' . $dest . '"?/m';
    $reverse = '/^\s*ProxyPassReverse\s+"?' . $path . '"?\s+"?' . $dest . '"?/m';
    return preg_match($proxy, $body) === 1 && preg_match($reverse, $body) === 1;
}

function doctor_block_sets_https(string $body): bool
{
    return preg_match('/^\s*RequestHeader\s+set\s+X-Forwarded-Proto\s+"?https"?\s*$/m', $body) === 1;
}
