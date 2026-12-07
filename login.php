<?php
require_once 'config/config.php';

// Jika sudah login, redirect ke dashboard
if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit();
}

$error_message = '';

const MAX_LOGIN_ATTEMPTS = 5;
const MAX_IP_LOGIN_ATTEMPTS = 15;
const LOGIN_LOCKOUT_MINUTES = 15;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username !== '' && $password !== '') {
        $database = new Database();
        $db = $database->getConnection();

        // Ensure login_attempts table exists for existing installations
        $db->exec(
            "CREATE TABLE IF NOT EXISTS login_attempts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(50) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_login_attempts_lookup (username, ip_address, attempted_at)
            )"
        );

        $ip_address = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $cutoff = date('Y-m-d H:i:s', time() - (LOGIN_LOCKOUT_MINUTES * 60));

        // Clean up expired records periodically
        $cleanup_stmt = $db->prepare("DELETE FROM login_attempts WHERE attempted_at < :cutoff");
        $cleanup_stmt->bindValue(':cutoff', $cutoff);
        $cleanup_stmt->execute();

        // Count recent failed attempts for this username and IP
        $check_user_stmt = $db->prepare(
            "SELECT COUNT(*) FROM login_attempts WHERE username = :username AND attempted_at >= :cutoff"
        );
        $check_user_stmt->bindValue(':username', $username);
        $check_user_stmt->bindValue(':cutoff', $cutoff);
        $check_user_stmt->execute();
        $user_attempts = (int)$check_user_stmt->fetchColumn();

        $check_ip_stmt = $db->prepare(
            "SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip_address AND attempted_at >= :cutoff"
        );
        $check_ip_stmt->bindValue(':ip_address', $ip_address);
        $check_ip_stmt->bindValue(':cutoff', $cutoff);
        $check_ip_stmt->execute();
        $ip_attempts = (int)$check_ip_stmt->fetchColumn();

        if ($user_attempts >= MAX_LOGIN_ATTEMPTS || $ip_attempts >= MAX_IP_LOGIN_ATTEMPTS) {
            $error_message = 'Terlalu banyak percobaan login gagal. Silakan coba lagi dalam ' . LOGIN_LOCKOUT_MINUTES . ' menit.';
        } else {
            $user = new User($db);

            if ($user->login($username, $password)) {
                // Reset failed attempts for this user/IP on successful login
                $clear_stmt = $db->prepare(
                    "DELETE FROM login_attempts WHERE username = :username AND ip_address = :ip_address"
                );
                $clear_stmt->bindValue(':username', $username);
                $clear_stmt->bindValue(':ip_address', $ip_address);
                $clear_stmt->execute();

                // Prevent session fixation by regenerating session ID & CSRF token
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['user_id'] = $user->id;
                $_SESSION['username'] = $user->username;
                $_SESSION['nama_lengkap'] = $user->nama_lengkap;
                $_SESSION['user_role'] = $user->role;
                $_SESSION['email'] = $user->email;

                header('Location: dashboard.php');
                exit();
            } else {
                // Record failed attempt in database
                $log_stmt = $db->prepare(
                    "INSERT INTO login_attempts (username, ip_address) VALUES (:username, :ip_address)"
                );
                $log_stmt->bindValue(':username', substr($username, 0, 50));
                $log_stmt->bindValue(':ip_address', substr($ip_address, 0, 45));
                $log_stmt->execute();

                $remaining = max(0, MAX_LOGIN_ATTEMPTS - ($user_attempts + 1));
                $error_message = $remaining > 0
                    ? 'Username atau password salah! Sisa percobaan: ' . $remaining . '.'
                    : 'Username atau password salah! Akun dikunci sementara selama ' . LOGIN_LOCKOUT_MINUTES . ' menit.';
            }
        }
    } else {
        $error_message = 'Username dan password harus diisi!';
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/dynamic.php">
</head>
<body class="login-page">
    <div class="login-container">
        <div class="login-box">
            <div class="login-header">
                <h1><?php echo APP_NAME; ?></h1>
                <p>Silakan masuk dengan akun Anda</p>
            </div>

            <?php if ($error_message): ?>
                <div class="alert alert-error">
                    <?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="login-form">
                <?php echo csrf_field(); ?>
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" required 
                           value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>">
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required>
                </div>

                <button type="submit" class="btn btn-primary btn-full">Masuk</button>
            </form>

            <div class="login-footer">
                <p><strong>Demo Account:</strong></p>
                <p>Admin: admin / password</p>
                <p>Kasir: kasir1 / password</p>
                <p>Gudang: gudang1 / password</p>
                <p style="margin-top: 15px;">
                    <a href="index.php" style="color: #007bff; text-decoration: none;">← Kembali ke Beranda</a>
                </p>
            </div>
        </div>
    </div>
</body>
</html>
