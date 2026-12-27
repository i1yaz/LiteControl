<?php
declare(strict_types=1);

/**
 * LiteControl - phpMyAdmin Single Sign-On (signon) Handler
 *
 * Validates a short-lived, single-use SSO token delivered via an HttpOnly
 * cookie by the authenticated LiteControl panel before starting the
 * phpMyAdmin SignonSession.
 */

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

$token = $_COOKIE['lc_pma_sso_token'] ?? '';

// Always clear the one-time SSO cookie immediately.
setcookie('lc_pma_sso_token', '', [
    'expires' => time() - 3600,
    'path' => '/phpmyadmin',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);

if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    header('Location: /');
    exit;
}

$tokenFile = __DIR__ . '/tmp/sso_' . $token;
$claimedFile = $tokenFile . '.claimed.' . bin2hex(random_bytes(8));

// Atomically claim the token file so concurrent requests cannot replay it.
if (!@rename($tokenFile, $claimedFile)) {
    header('Location: /');
    exit;
}

$createdAt = (int) @filemtime($claimedFile);

if (@unlink($claimedFile) !== true) {
    header('Location: /');
    exit;
}

if ($createdAt <= 0 || (time() - $createdAt) > 30) {
    header('Location: /');
    exit;
}

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/phpmyadmin',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);

session_name('SignonSession');
session_start();
session_regenerate_id(true);

$_SESSION['PMA_single_signon_user'] = '__PMA_SIGNON_USER__';
$_SESSION['PMA_single_signon_password'] = '__PMA_SIGNON_PASSWORD__';
$_SESSION['PMA_single_signon_host'] = 'localhost';

session_write_close();

header('Location: /phpmyadmin/');
exit;
