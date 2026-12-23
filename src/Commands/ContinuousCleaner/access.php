<?php

// Shared by dashboard and all API entry points, including standalone dashboard:serve.
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'");
$password = getenv('IMAP_CLEANER_WEB_PASSWORD');
if (!$password) {
    http_response_code(503);
    exit('Set IMAP_CLEANER_WEB_PASSWORD to enable the dashboard.');
}
session_name('cleaner_session');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => 1,
    'cookie_secure' => !empty($_SERVER['HTTPS']) || getenv('IMAP_CLEANER_SECURE_COOKIE') === '1',
    'cookie_samesite' => 'Strict',
    'use_only_cookies' => 1,
]);
$page = realpath($_SERVER['SCRIPT_FILENAME']) === __DIR__.'/web/index.php';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$authenticated = ($_SESSION['expires'] ?? 0) > time()
    && hash_equals(hash('sha256', $password), $_SESSION['credential'] ?? '');

if ($page && $post && isset($_POST['password'])) {
    if (is_string($_POST['password']) && hash_equals($password, $_POST['password'])) {
        session_regenerate_id(true);
        $_SESSION = [
            'credential' => hash('sha256', $password),
            'csrf' => bin2hex(random_bytes(32)),
            'expires' => time() + 28800,
        ];
        header('Location: /', true, 303);
        exit;
    }
    usleep(300000);
    $authenticated = false;
}
unset($password);
if (!$authenticated) {
    http_response_code(401);
    if (!$page) {
        header('Content-Type: application/json');
        exit('{"error":"Sign in required"}');
    }
    require __DIR__.'/login.php';
    exit;
}
$csrf = $_SESSION['csrf'];
$provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
if ($post && (!is_string($provided) || !hash_equals($csrf, $provided))) {
    http_response_code(403);
    exit;
}
if ($page && $post && isset($_POST['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: /', true, 303);
    exit;
}
session_write_close();
return $csrf;
