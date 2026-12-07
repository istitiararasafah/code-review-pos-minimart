<?php
require_once 'config/config.php';
requireRole(['admin']);

require_once 'models/User.php';

$database = new Database();
$db = $database->getConnection();

$user = new User($db);

$message = '';
$message_type = '';

const PASSWORD_MIN_LENGTH = 8;
$allowed_roles = ['admin', 'kasir', 'gudang'];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'create':
            try {
                $username = trim((string)($_POST['username'] ?? ''));
                $raw_password = (string)($_POST['password'] ?? '');
                $nama_lengkap = trim((string)($_POST['nama_lengkap'] ?? ''));
                $email = trim((string)($_POST['email'] ?? ''));
                $new_role = trim((string)($_POST['role'] ?? ''));

                if ($username === '' || $nama_lengkap === '' || $new_role === '') {
                    throw new Exception('Username, nama lengkap, dan role wajib diisi!');
                }
                if (!in_array($new_role, $allowed_roles, true)) {
                    throw new Exception('Role tidak valid!');
                }
                if (strlen($raw_password) < PASSWORD_MIN_LENGTH) {
                    throw new Exception('Password minimal harus ' . PASSWORD_MIN_LENGTH . ' karakter!');
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Format email tidak valid!');
                }

                $dup_stmt = $db->prepare("SELECT id FROM users WHERE username = :username LIMIT 1");
                $dup_stmt->bindValue(':username', $username);
                $dup_stmt->execute();
                if ($dup_stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception('Username "' . $username . '" sudah digunakan! Silakan pilih username lain.');
                }

                $user->username = $username;
                $user->password = $raw_password;
                $user->nama_lengkap = $nama_lengkap;
                $user->email = $email;
                $user->role = $new_role;

                if (!$user->create()) {
                    throw new Exception('Gagal menambahkan user!');
                }

                $message = 'User dengan role ' . ucfirst($new_role) . ' berhasil ditambahkan!';
                $message_type = 'success';
            } catch (Exception $e) {
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'update':
            try {
                $target_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                $username = trim((string)($_POST['username'] ?? ''));
                $nama_lengkap = trim((string)($_POST['nama_lengkap'] ?? ''));
                $email = trim((string)($_POST['email'] ?? ''));
                $new_role = trim((string)($_POST['role'] ?? ''));

                if ($target_id === false || $target_id <= 0) {
                    throw new Exception('ID user tidak valid!');
                }
                if ($username === '' || $nama_lengkap === '' || $new_role === '') {
                    throw new Exception('Username, nama lengkap, dan role wajib diisi!');
                }
                if (!in_array($new_role, $allowed_roles, true)) {
                    throw new Exception('Role tidak valid!');
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Format email tidak valid!');
                }
                if ($target_id === intval($_SESSION['user_id']) && $new_role !== 'admin') {
                    throw new Exception('Anda tidak dapat menurunkan role akun Anda sendiri!');
                }

                $db->beginTransaction();

                $target_stmt = $db->prepare("SELECT id, role FROM users WHERE id = :id FOR UPDATE");
                $target_stmt->bindValue(':id', $target_id, PDO::PARAM_INT);
                $target_stmt->execute();
                $target_row = $target_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$target_row) {
                    throw new Exception('User tidak ditemukan!');
                }

                if ($target_row['role'] === 'admin' && $new_role !== 'admin') {
                    $admin_stmt = $db->prepare("SELECT id FROM users WHERE role = 'admin' FOR UPDATE");
                    $admin_stmt->execute();
                    $admin_rows = $admin_stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (count($admin_rows) <= 1) {
                        throw new Exception('Tidak dapat menurunkan role admin terakhir! Minimal harus ada satu akun admin.');
                    }
                }

                $dup_stmt = $db->prepare("SELECT id FROM users WHERE username = :username AND id != :id LIMIT 1");
                $dup_stmt->bindValue(':username', $username);
                $dup_stmt->bindValue(':id', $target_id, PDO::PARAM_INT);
                $dup_stmt->execute();
                if ($dup_stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception('Username "' . $username . '" sudah digunakan oleh user lain!');
                }

                $user->id = $target_id;
                $user->username = $username;
                $user->nama_lengkap = $nama_lengkap;
                $user->email = $email;
                $user->role = $new_role;

                if (!$user->update()) {
                    throw new Exception('Gagal memperbarui user!');
                }

                $db->commit();
                $message = 'User berhasil diperbarui!';
                $message_type = 'success';
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'delete':
            try {
                $target_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                if ($target_id === false || $target_id <= 0) {
                    throw new Exception('ID user tidak valid!');
                }
                if ($target_id === intval($_SESSION['user_id'])) {
                    throw new Exception('Anda tidak dapat menghapus akun Anda sendiri!');
                }

                $db->beginTransaction();

                $target_stmt = $db->prepare("SELECT id, role FROM users WHERE id = :id FOR UPDATE");
                $target_stmt->bindValue(':id', $target_id, PDO::PARAM_INT);
                $target_stmt->execute();
                $target_row = $target_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$target_row) {
                    throw new Exception('User tidak ditemukan!');
                }

                if ($target_row['role'] === 'admin') {
                    $admin_stmt = $db->prepare("SELECT id FROM users WHERE role = 'admin' FOR UPDATE");
                    $admin_stmt->execute();
                    $admin_rows = $admin_stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (count($admin_rows) <= 1) {
                        throw new Exception('Tidak dapat menghapus admin terakhir! Minimal harus ada satu akun admin.');
                    }
                }

                $user->id = $target_id;
                if (!$user->delete()) {
                    throw new Exception('Gagal menghapus user!');
                }

                $db->commit();
                $message = 'User berhasil dihapus!';
                $message_type = 'success';
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'change_password':
            try {
                $target_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                $new_password = (string)($_POST['new_password'] ?? '');

                if ($target_id === false || $target_id <= 0) {
                    throw new Exception('ID user tidak valid!');
                }
                if (strlen($new_password) < PASSWORD_MIN_LENGTH) {
                    throw new Exception('Password baru minimal harus ' . PASSWORD_MIN_LENGTH . ' karakter!');
                }

                $user->id = $target_id;
                if (!$user->readOne()) {
                    throw new Exception('User tidak ditemukan!');
                }
                if (!$user->changePassword($new_password)) {
                    throw new Exception('Gagal mengubah password!');
                }

                $message = 'Password berhasil diubah!';
                $message_type = 'success';
            } catch (Exception $e) {
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;
    }
}

// Get all users
$stmt = $user->readAll();
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen User - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <div class="main-container">
        <!-- Sidebar -->
        <?php 
        $role = $_SESSION['user_role'];
        require_once 'sidebar.php'; ?>

        <!-- Main Content -->
        <main class="main-content">
            <!-- Top Navigation -->
            <header class="top-nav">
                <h1>Manajemen User</h1>
                <div class="user-info">
                    <div class="user-avatar">
                        <?php echo strtoupper(substr($_SESSION['nama_lengkap'], 0, 1)); ?>
                    </div>
                    <div class="user-details">
                        <div class="user-name"><?php echo $_SESSION['nama_lengkap']; ?></div>
                        <div class="user-role"><?php echo ucfirst($_SESSION['user_role']); ?></div>
                    </div>
                </div>
            </header>

            <!-- Content -->
            <div class="content">
                <?php if ($message): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($message_type, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <!-- Add User Form -->
                <div class="form-container">
                    <h2>Tambah User Baru</h2>
                    <form method="POST">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="create">
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label for="username">Username</label>
                                <input type="text" id="username" name="username" required>
                            </div>
                            <div class="form-group">
                                <label for="password">Password (minimal <?php echo PASSWORD_MIN_LENGTH; ?> karakter)</label>
                                <input type="password" id="password" name="password" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" required>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="nama_lengkap">Nama Lengkap</label>
                                <input type="text" id="nama_lengkap" name="nama_lengkap" required>
                            </div>
                            <div class="form-group">
                                <label for="email">Email</label>
                                <input type="email" id="email" name="email">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="role">Role</label>
                                <select id="role" name="role" required>
                                    <option value="">Pilih Role</option>
                                    <option value="admin">Admin</option>
                                    <option value="kasir">Kasir</option>
                                    <option value="gudang">Gudang</option>
                                </select>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary">Tambah User</button>
                    </form>
                </div>

                <!-- Data User Table -->
                <div class="table-container">
                    <div class="table-header">
                        <h3 class="table-title">Daftar User</h3>
                    </div>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Username</th>
                                <th>Nama Lengkap</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Tanggal Dibuat</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $stmt->fetch(PDO::FETCH_ASSOC)): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['nama_lengkap'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo $row['email'] ? htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8') : '-'; ?></td>
                                <td>
                                    <span class="badge <?php 
                                        echo $row['role'] === 'admin' ? 'badge-danger' : 
                                            ($row['role'] === 'kasir' ? 'badge-success' : 'badge-warning'); 
                                    ?>">
                                        <?php echo ucfirst(htmlspecialchars($row['role'], ENT_QUOTES, 'UTF-8')); ?>
                                    </span>
                                </td>
                                <td><?php echo date('d/m/Y', strtotime($row['created_at'])); ?></td>
                                <td>
                                    <button onclick="editUser(<?php echo htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8'); ?>)" 
                                            class="btn btn-warning btn-sm">Edit</button>
                                    <button onclick="changePassword(<?php echo (int)$row['id']; ?>, <?php echo htmlspecialchars(json_encode($row['username']), ENT_QUOTES, 'UTF-8'); ?>)" 
                                            class="btn btn-info btn-sm">Password</button>
                                    <?php if ($row['id'] != $_SESSION['user_id']): ?>
                                    <button onclick="deleteUser(<?php echo (int)$row['id']; ?>)" 
                                            class="btn btn-danger btn-sm">Hapus</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <!-- Edit Modal -->
    <div id="editModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000;">
        <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: white; padding: 30px; border-radius: 10px; width: 90%; max-width: 600px; max-height: 90%; overflow-y: auto;">
            <h2>Edit User</h2>
            <form method="POST" id="editForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" id="edit_id">
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_username">Username</label>
                        <input type="text" id="edit_username" name="username" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_nama_lengkap">Nama Lengkap</label>
                        <input type="text" id="edit_nama_lengkap" name="nama_lengkap" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_email">Email</label>
                        <input type="email" id="edit_email" name="email">
                    </div>
                    <div class="form-group">
                        <label for="edit_role">Role</label>
                        <select id="edit_role" name="role" required>
                            <option value="admin">Admin</option>
                            <option value="kasir">Kasir</option>
                            <option value="gudang">Gudang</option>
                        </select>
                    </div>
                </div>

                <div style="display: flex; gap: 10px;">
                    <button type="submit" class="btn btn-primary">Update</button>
                    <button type="button" onclick="closeEditModal()" class="btn btn-secondary">Batal</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Change Password Modal -->
    <div id="passwordModal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000;">
        <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: white; padding: 30px; border-radius: 10px; width: 90%; max-width: 400px;">
            <h2>Ubah Password</h2>
            <form method="POST" id="passwordForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="change_password">
                <input type="hidden" name="id" id="password_user_id">
                
                <div class="form-group">
                    <label>Username:</label>
                    <input type="text" id="password_username" readonly style="background: #f8f9fa;">
                </div>
                
                <div class="form-group">
                    <label for="new_password">Password Baru (minimal <?php echo PASSWORD_MIN_LENGTH; ?> karakter)</label>
                    <input type="password" id="new_password" name="new_password" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" required>
                </div>

                <div style="display: flex; gap: 10px;">
                    <button type="submit" class="btn btn-primary">Ubah Password</button>
                    <button type="button" onclick="closePasswordModal()" class="btn btn-secondary">Batal</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function editUser(data) {
            document.getElementById('edit_id').value = data.id;
            document.getElementById('edit_username').value = data.username;
            document.getElementById('edit_nama_lengkap').value = data.nama_lengkap;
            document.getElementById('edit_email').value = data.email;
            document.getElementById('edit_role').value = data.role;
            document.getElementById('editModal').style.display = 'block';
        }

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }

        function changePassword(id, username) {
            document.getElementById('password_user_id').value = id;
            document.getElementById('password_username').value = username;
            document.getElementById('new_password').value = '';
            document.getElementById('passwordModal').style.display = 'block';
        }

        function closePasswordModal() {
            document.getElementById('passwordModal').style.display = 'none';
        }

        function deleteUser(id) {
            if (confirm('Apakah Anda yakin ingin menghapus user ini?')) {
                const form = document.createElement('form');
                form.method = 'POST';

                const fields = {
                    csrf_token: <?php echo json_encode(csrf_token()); ?>,
                    action: 'delete',
                    id: String(id)
                };

                Object.entries(fields).forEach(([name, value]) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                });

                document.body.appendChild(form);
                form.submit();
            }
        }

        // Close modal when clicking outside
        document.getElementById('editModal').onclick = function(e) {
            if (e.target === this) {
                closeEditModal();
            }
        }

        document.getElementById('passwordModal').onclick = function(e) {
            if (e.target === this) {
                closePasswordModal();
            }
        }
    </script>
</body>
</html>
