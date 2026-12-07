<?php
// Konfigurasi umum aplikasi
define('BASE_URL', 'http://localhost/pos_minimart/');
define('APP_NAME', 'Sistem POS Minimart');

// Konfigurasi session yang aman (tolak session ID eksternal & cookie HttpOnly/SameSite)
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Autoload classes
spl_autoload_register(function ($class_name) {
    $directories = [
        'classes/',
        'models/',
        'controllers/'
    ];
    $baseDir = dirname(__DIR__) . '/';

    foreach ($directories as $directory) {
        $file = $baseDir . $directory . $class_name . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

// Include database connection
require_once __DIR__ . '/database.php';

// CSRF Token Helpers
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf_token() {
    $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($submitted) || $submitted === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $submitted);
}

// Ensure CSRF token exists and enforce global CSRF verification on all POST requests
csrf_token();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!verify_csrf_token()) {
        http_response_code(403);
        die('Permintaan tidak valid (CSRF token tidak cocok). Silakan muat ulang halaman dan coba lagi.');
    }
}

// Helper functions
function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['user_role']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: login.php');
        exit();
    }
}

function requireRole($allowedRoles) {
    requireLogin();
    if (!in_array($_SESSION['user_role'], $allowedRoles)) {
        header('Location: unauthorized.php');
        exit();
    }
}

function sanitizeInput($data) {
    $data = trim((string)$data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

function formatCurrency($amount) {
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function parseIdr($value) {
    if (is_int($value) || is_float($value)) {
        return (float)$value;
    }
    if (!is_string($value)) {
        return null;
    }
    $trimmed = trim($value);
    if ($trimmed === '') {
        return null;
    }
    if (is_numeric($trimmed)) {
        return (float)$trimmed;
    }
    $cleaned = preg_replace('/^\s*rp\.?\s*/i', '', $trimmed);
    $cleaned = str_replace(' ', '', $cleaned);
    if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $cleaned)) {
        $cleaned = str_replace('.', '', $cleaned);
        $cleaned = str_replace(',', '.', $cleaned);
    } elseif (preg_match('/^-?\d+(,\d+)?$/', $cleaned)) {
        $cleaned = str_replace(',', '.', $cleaned);
    } elseif (!preg_match('/^-?\d+(\.\d{1,2})?$/', $cleaned)) {
        return null;
    }
    return is_numeric($cleaned) ? (float)$cleaned : null;
}
?>
