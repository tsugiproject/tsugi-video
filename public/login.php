<?php
// Dev mode asks for an email and dev_password. A Google client id sends the person to Google.

require_once dirname(__DIR__) . '/src/bootstrap.php';

if (current_user() !== null && !isset($_GET['code']) && !isset($_GET['google'])) {
    header('Location: ' . safe_next((string) ($_GET['next'] ?? '/')));
    exit;
}

$error = '';
$next = (string) ($_GET['next'] ?? '/');

if (isset($_GET['error'])) {
    $error = 'Google sign-in was cancelled';
}

if (isset($_GET['google']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!google_login_enabled()) {
        $error = 'Google login is not configured';
    } else {
        start_session();
        $state = bin2hex(random_bytes(16));
        $_SESSION['google_state'] = $state;
        $_SESSION['login_next'] = $next;
        $params = http_build_query([
            'client_id' => trim((string) cfg()['google_client_id']),
            'redirect_uri' => google_redirect_uri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $params);
        exit;
    }
}

if (isset($_GET['code']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        start_session();
        $expected = $_SESSION['google_state'] ?? '';
        $state = (string) ($_GET['state'] ?? '');
        unset($_SESSION['google_state']);
        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $state)) {
            throw new RuntimeException('Google sign-in expired. Try again.');
        }
        if (!google_login_enabled()) {
            throw new RuntimeException('Google login is not configured');
        }
        $next = (string) ($_SESSION['login_next'] ?? $next);
        $token = google_post('https://oauth2.googleapis.com/token', [
            'code' => (string) $_GET['code'],
            'client_id' => trim((string) cfg()['google_client_id']),
            'client_secret' => trim((string) cfg()['google_client_secret']),
            'redirect_uri' => google_redirect_uri(),
            'grant_type' => 'authorization_code',
        ]);
        $access = (string) ($token['access_token'] ?? '');
        if ($access === '') {
            throw new RuntimeException('Google did not return a sign-in');
        }
        $profile = google_get('https://openidconnect.googleapis.com/v1/userinfo', $access);
        if (empty($profile['email_verified'])) {
            throw new RuntimeException('That Google account has not verified its email');
        }
        login_user((string) ($profile['sub'] ?? ''), (string) ($profile['email'] ?? ''), (string) ($profile['name'] ?? ''));
        header('Location: ' . safe_next($next));
        exit;
    } catch (Throwable $failure) {
        $message = $failure->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!form_csrf_ok()) {
        $error = 'The form expired. Try again.';
    } elseif (!dev_login_enabled()) {
        $error = 'Sign in with Google';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $name = trim((string) ($_POST['name'] ?? ''));
        $expected = (string) (cfg()['dev_password'] ?? '');
        $given = (string) ($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter an email address';
        } elseif ($expected === '' || str_starts_with($expected, 'CHANGE_ME') || !hash_equals($expected, $given)) {
            $error = 'Wrong password';
        } else {
            login_user('dev:' . $email, $email, $name === '' ? $email : $name);
            header('Location: ' . safe_next((string) ($_POST['next'] ?? '/')));
            exit;
        }
    }
}

function google_post(string $url, array $fields): array
{
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Could not contact Google');
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($data)) {
        throw new RuntimeException('Google rejected the sign-in');
    }
    return $data;
}

function google_get(string $url, string $access): array
{
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Could not contact Google');
    }
    curl_setopt_array($handle, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($data)) {
        throw new RuntimeException('Google did not return an account');
    }
    return $data;
}

if (isset($message) && $error === '') {
    $error = $message;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Video Server</title>
    <?php favicon_tags(); ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
</head>
<body>
<main>
    <header>
        <h1>Sign in</h1>
        <span class="muted"><a href="<?= e(url_path('/')) ?>">Dashboard</a></span>
    </header>
    <section>
        <?php if ($error !== ''): ?><p class="status-failed"><?= e($error) ?></p><?php endif; ?>
        <?php if (dev_login_enabled()): ?>
            <p class="muted">No Google client id is set. Sign in with an email and the dev password from config.php. The first success creates the user.</p>
            <form method="post" action="<?= e(url_path('/login.php')) ?>">
                <input type="hidden" name="csrf" value="<?= e(form_csrf()) ?>">
                <input type="hidden" name="next" value="<?= e($next) ?>">
                <label>Email <input type="email" name="email" required autofocus value="<?= e(strtolower(trim((string) ($_POST['email'] ?? '')))) ?>"></label>
                <label>Name <input type="text" name="name" placeholder="Optional" value="<?= e(trim((string) ($_POST['name'] ?? ''))) ?>"></label>
                <label>Password <input type="password" name="password" required></label>
                <button type="submit">Continue</button>
            </form>
        <?php elseif (google_login_enabled()): ?>
            <p><a class="button-link" href="<?= e(url_path('/login.php') . '?google=1&next=' . rawurlencode($next)) ?>">Sign in with Google</a></p>
            <p class="muted">Register this redirect URI with the Google client: <?= e(google_redirect_uri()) ?></p>
        <?php else: ?>
            <p class="status-failed">google_client_id is set and google_client_secret is empty.</p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
