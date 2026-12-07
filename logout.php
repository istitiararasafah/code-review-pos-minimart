<?php
require_once 'config/config.php';

// Hanya izinkan logout melalui metode POST (CSRF sudah diverifikasi global di config.php)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . (isLoggedIn() ? 'dashboard.php' : 'login.php'));
    exit();
}

// Kosongkan seluruh data session
$_SESSION = [];

// Hapus cookie session dengan atribut yang sama persis
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}

// Hancurkan sesi sepenuhnya
session_destroy();

// Redirect ke halaman login
header('Location: login.php');
exit();
?>
