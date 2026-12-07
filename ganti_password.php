<?php
require_once 'config/config.php';
requireLogin();

require_once 'models/User.php';

$database = new Database();
$db = $database->getConnection();
$user = new User($db);

const SELF_PASSWORD_MIN_LENGTH = 8;

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_own_password') {
    try {
        $current_password = (string)($_POST['current_password'] ?? '');
        $new_password = (string)($_POST['new_password'] ?? '');
        $confirm_password = (string)($_POST['confirm_password'] ?? '');

        if ($current_password === '' || $new_password === '' || $confirm_password === '') {
            throw new Exception('Semua kolom password wajib diisi!');
        }
        if (strlen($new_password) < SELF_PASSWORD_MIN_LENGTH) {
            throw new Exception('Password baru minimal harus ' . SELF_PASSWORD_MIN_LENGTH . ' karakter!');
        }
        if ($new_password !== $confirm_password) {
            throw new Exception('Konfirmasi password baru tidak cocok!');
        }
        if ($new_password === $current_password) {
            throw new Exception('Password baru tidak boleh sama dengan password saat ini!');
        }

        $stmt = $db->prepare("SELECT id, password FROM users WHERE id = :id LIMIT 1");
        $stmt->bindValue(':id', intval($_SESSION['user_id']), PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !password_verify($current_password, $row['password'])) {
            throw new Exception('Password saat ini salah!');
        }

        $user->id = intval($_SESSION['user_id']);
        if (!$user->changePassword($new_password)) {
            throw new Exception('Gagal mengubah password!');
        }

        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $message = 'Password Anda berhasil diperbarui!';
        $message_type = 'success';
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'error';
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ganti Password - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/dynamic.php">
</head>
<body>
    <div class="main-container">
        <?php
        $role = $_SESSION['user_role'];
        require_once 'sidebar.php';
        ?>

        <main class="main-content">
            <header class="top-nav">
                <h1>Ganti Password</h1>
                <div class="user-info">
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($_SESSION['nama_lengkap'], 0, 1)); ?>
                    </div>
                    <div class="user-details">
                        <div class="user-name"><?php echo htmlspecialchars($_SESSION['nama_lengkap'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="user-role"><?php echo ucfirst(htmlspecialchars($_SESSION['user_role'], ENT_QUOTES, 'UTF-8')); ?></div>
                    </div>
                </div>
            </header>

            <div class="content">
                <?php if ($message): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($message_type, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <div class="form-container" style="max-width: 550px;">
                    <h2>Ubah Password Akun</h2>
                    <form method="POST">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="change_own_password">

                        <div class="form-group">
                            <label for="current_password">Password Saat Ini</label>
                            <input type="password" id="current_password" name="current_password" required>
                        </div>

                        <div class="form-group">
                            <label for="new_password">Password Baru (minimal <?php echo SELF_PASSWORD_MIN_LENGTH; ?> karakter)</label>
                            <input type="password" id="new_password" name="new_password" minlength="<?php echo SELF_PASSWORD_MIN_LENGTH; ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">Konfirmasi Password Baru</label>
                            <input type="password" id="confirm_password" name="confirm_password" minlength="<?php echo SELF_PASSWORD_MIN_LENGTH; ?>" required>
                        </div>

                        <button type="submit" class="btn btn-primary">Simpan Password Baru</button>
                    </form>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
