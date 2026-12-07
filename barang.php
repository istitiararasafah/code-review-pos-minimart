<?php
require_once 'config/config.php';
requireRole(['admin', 'gudang']);

require_once 'models/Barang.php';
require_once 'models/KategoriBarang.php';

$database = new Database();
$db = $database->getConnection();

$barang = new Barang($db);
$kategori = new KategoriBarang($db);

$message = '';
$message_type = '';

function kategoriMemerlukanExpired($nama_kategori) {
    $nama = strtolower(trim((string)$nama_kategori));
    $tanpa_expired = [
        'alat kesehatan',
        'alat',
        'peralatan',
        'perlengkapan',
        'elektronik',
        'aksesoris',
        'non-expired',
        'non expired',
        'jasa'
    ];
    foreach ($tanpa_expired as $kata) {
        if ($nama !== '' && strpos($nama, $kata) !== false) {
            return false;
        }
    }
    return true;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'create':
            try {
                $kode_barang = trim((string)($_POST['kode_barang'] ?? ''));
                $nama_barang = trim((string)($_POST['nama_barang'] ?? ''));
                $kategori_id = filter_var($_POST['kategori_id'] ?? '', FILTER_VALIDATE_INT);
                $satuan = trim((string)($_POST['satuan'] ?? ''));
                $harga_beli = parseIdr($_POST['harga_beli'] ?? '');
                $harga_jual = parseIdr($_POST['harga_jual'] ?? '');
                $diskon = isset($_POST['diskon']) && trim((string)$_POST['diskon']) !== '' ? parseIdr($_POST['diskon']) : 0.0;
                $stok = filter_var($_POST['stok'] ?? '', FILTER_VALIDATE_INT);
                $stok_minimum = filter_var($_POST['stok_minimum'] ?? '', FILTER_VALIDATE_INT);
                $tanggal_expired = trim((string)($_POST['tanggal_expired'] ?? ''));
                $deskripsi = trim((string)($_POST['deskripsi'] ?? ''));

                if ($kode_barang === '' || $nama_barang === '' || $kategori_id === false || $kategori_id <= 0 || $satuan === '') {
                    throw new Exception('Form belum lengkap: Kode barang, nama barang, kategori, dan satuan wajib diisi.');
                }
                if ($harga_beli === null || $harga_beli < 0 || $harga_jual === null || $harga_jual < 0) {
                    throw new Exception('Harga beli dan harga jual wajib diisi dengan nominal yang valid.');
                }
                if ($diskon === null || $diskon < 0) {
                    throw new Exception('Diskon tidak boleh bernilai negatif.');
                }
                if ($stok === false || $stok < 0 || $stok_minimum === false || $stok_minimum < 0) {
                    throw new Exception('Stok dan stok minimum wajib diisi dengan bilangan bulat >= 0.');
                }

                $kat_stmt = $db->prepare("SELECT nama_kategori FROM kategori_barang WHERE id = :id LIMIT 1");
                $kat_stmt->bindValue(':id', $kategori_id, PDO::PARAM_INT);
                $kat_stmt->execute();
                $kat_row = $kat_stmt->fetch(PDO::FETCH_ASSOC);
                if (!$kat_row) {
                    throw new Exception('Kategori barang tidak valid.');
                }

                $perlu_expired = kategoriMemerlukanExpired($kat_row['nama_kategori']);
                if ($perlu_expired && $tanggal_expired === '') {
                    throw new Exception('Tanggal expired wajib diisi untuk kategori "' . $kat_row['nama_kategori'] . '".');
                }
                if ($tanggal_expired !== '') {
                    $dt = DateTime::createFromFormat('Y-m-d', $tanggal_expired);
                    if (!$dt || $dt->format('Y-m-d') !== $tanggal_expired) {
                        throw new Exception('Format tanggal expired tidak valid.');
                    }
                } else {
                    $tanggal_expired = null;
                }

                $dup_stmt = $db->prepare("SELECT id FROM barang WHERE kode_barang = :kode LIMIT 1");
                $dup_stmt->bindValue(':kode', $kode_barang);
                $dup_stmt->execute();
                if ($dup_stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception('Kode barang "' . $kode_barang . '" sudah digunakan.');
                }

                $barang->kode_barang = $kode_barang;
                $barang->nama_barang = $nama_barang;
                $barang->kategori_id = $kategori_id;
                $barang->satuan = $satuan;
                $barang->harga_beli = round($harga_beli, 2);
                $barang->harga_jual = round($harga_jual, 2);
                $barang->diskon = round($diskon, 2);
                $barang->stok = $stok;
                $barang->stok_minimum = $stok_minimum;
                $barang->tanggal_expired = $perlu_expired ? $tanggal_expired : null;
                $barang->deskripsi = $deskripsi;

                if (!$barang->create()) {
                    throw new Exception('Gagal menambahkan data barang!');
                }

                $message = 'Data barang berhasil ditambahkan!';
                $message_type = 'success';
            } catch (Exception $e) {
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'update':
            try {
                $barang_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                $kode_barang = trim((string)($_POST['kode_barang'] ?? ''));
                $nama_barang = trim((string)($_POST['nama_barang'] ?? ''));
                $kategori_id = filter_var($_POST['kategori_id'] ?? '', FILTER_VALIDATE_INT);
                $satuan = trim((string)($_POST['satuan'] ?? ''));
                $harga_beli = parseIdr($_POST['harga_beli'] ?? '');
                $harga_jual = parseIdr($_POST['harga_jual'] ?? '');
                $diskon = isset($_POST['diskon']) && trim((string)$_POST['diskon']) !== '' ? parseIdr($_POST['diskon']) : 0.0;
                $stok = filter_var($_POST['stok'] ?? '', FILTER_VALIDATE_INT);
                $stok_minimum = filter_var($_POST['stok_minimum'] ?? '', FILTER_VALIDATE_INT);
                $tanggal_expired = trim((string)($_POST['tanggal_expired'] ?? ''));
                $deskripsi = trim((string)($_POST['deskripsi'] ?? ''));

                if ($barang_id === false || $barang_id <= 0) {
                    throw new Exception('ID barang tidak valid.');
                }
                if ($kode_barang === '' || $nama_barang === '' || $kategori_id === false || $kategori_id <= 0 || $satuan === '') {
                    throw new Exception('Form belum lengkap: Kode barang, nama barang, kategori, dan satuan wajib diisi.');
                }
                if ($harga_beli === null || $harga_beli < 0 || $harga_jual === null || $harga_jual < 0) {
                    throw new Exception('Harga beli dan harga jual wajib diisi dengan nominal yang valid.');
                }
                if ($diskon === null || $diskon < 0) {
                    throw new Exception('Diskon tidak boleh bernilai negatif.');
                }
                if ($stok === false || $stok < 0 || $stok_minimum === false || $stok_minimum < 0) {
                    throw new Exception('Stok dan stok minimum wajib diisi dengan bilangan bulat >= 0.');
                }

                $kat_stmt = $db->prepare("SELECT nama_kategori FROM kategori_barang WHERE id = :id LIMIT 1");
                $kat_stmt->bindValue(':id', $kategori_id, PDO::PARAM_INT);
                $kat_stmt->execute();
                $kat_row = $kat_stmt->fetch(PDO::FETCH_ASSOC);
                if (!$kat_row) {
                    throw new Exception('Kategori barang tidak valid.');
                }

                $perlu_expired = kategoriMemerlukanExpired($kat_row['nama_kategori']);
                if ($perlu_expired && $tanggal_expired === '') {
                    throw new Exception('Tanggal expired wajib diisi untuk kategori "' . $kat_row['nama_kategori'] . '".');
                }
                if ($tanggal_expired !== '') {
                    $dt = DateTime::createFromFormat('Y-m-d', $tanggal_expired);
                    if (!$dt || $dt->format('Y-m-d') !== $tanggal_expired) {
                        throw new Exception('Format tanggal expired tidak valid.');
                    }
                } else {
                    $tanggal_expired = null;
                }

                $dup_stmt = $db->prepare("SELECT id FROM barang WHERE kode_barang = :kode AND id != :id LIMIT 1");
                $dup_stmt->bindValue(':kode', $kode_barang);
                $dup_stmt->bindValue(':id', $barang_id, PDO::PARAM_INT);
                $dup_stmt->execute();
                if ($dup_stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception('Kode barang "' . $kode_barang . '" sudah digunakan oleh barang lain.');
                }

                $barang->id = $barang_id;
                $barang->kode_barang = $kode_barang;
                $barang->nama_barang = $nama_barang;
                $barang->kategori_id = $kategori_id;
                $barang->satuan = $satuan;
                $barang->harga_beli = round($harga_beli, 2);
                $barang->harga_jual = round($harga_jual, 2);
                $barang->diskon = round($diskon, 2);
                $barang->stok = $stok;
                $barang->stok_minimum = $stok_minimum;
                $barang->tanggal_expired = $perlu_expired ? $tanggal_expired : null;
                $barang->deskripsi = $deskripsi;

                if (!$barang->update()) {
                    throw new Exception('Gagal memperbarui data barang!');
                }

                $message = 'Data barang berhasil diperbarui!';
                $message_type = 'success';
            } catch (Exception $e) {
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'delete':
            try {
                $barang_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                if ($barang_id === false || $barang_id <= 0) {
                    throw new Exception('ID barang tidak valid.');
                }
                $barang->id = $barang_id;
                if (!$barang->delete()) {
                    throw new Exception('Gagal menghapus data barang!');
                }
                $message = 'Data barang berhasil dihapus!';
                $message_type = 'success';
            } catch (Exception $e) {
                $message = $e->getMessage();
                $message_type = 'error';
            }
            break;
    }
}

// Get all barang
$stmt = $barang->readAll();

// Get all kategori for dropdown
$kategori_stmt = $kategori->readAll();
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data barang - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/dynamic.php">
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
                <h1>Data barang</h1>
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

                <!-- Add barang Form -->
                <div class="form-container">
                    <h2>Tambah barang Baru</h2>
                    <form method="POST" id="addBarangForm" novalidate>
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="create">
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label for="kode_barang">Kode barang</label>
                                <input type="text" id="kode_barang" name="kode_barang" required>
                            </div>
                            <div class="form-group">
                                <label for="nama_barang">Nama barang</label>
                                <input type="text" id="nama_barang" name="nama_barang" required>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="kategori_id">Kategori</label>
                                <select id="kategori_id" name="kategori_id" required onchange="toggleExpiredField('kategori_id', 'expiredGroup', 'tanggal_expired')">
                                    <option value="" data-requires-expired="1">Pilih Kategori</option>
                                    <?php while ($row = $kategori_stmt->fetch(PDO::FETCH_ASSOC)): ?>
                                        <option value="<?php echo (int)$row['id']; ?>" data-requires-expired="<?php echo kategoriMemerlukanExpired($row['nama_kategori']) ? '1' : '0'; ?>">
                                            <?php echo htmlspecialchars($row['nama_kategori'], ENT_QUOTES, 'UTF-8'); ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="satuan">Satuan</label>
                                <input type="text" id="satuan" name="satuan" required placeholder="cth: tablet, botol, kapsul">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="harga_beli">Harga Beli (IDR)</label>
                                <input type="text" inputmode="numeric" id="harga_beli" name="harga_beli" class="idr-input" placeholder="Rp 0" required>
                            </div>
                            <div class="form-group">
                                <label for="harga_jual">Harga Jual (IDR)</label>
                                <input type="text" inputmode="numeric" id="harga_jual" name="harga_jual" class="idr-input" placeholder="Rp 0" required>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="diskon">Diskon Default (IDR)</label>
                                <input type="text" inputmode="numeric" id="diskon" name="diskon" class="idr-input" placeholder="Rp 0" value="Rp 0">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label for="stok">Stok</label>
                                <input type="number" id="stok" name="stok" required min="0">
                            </div>
                            <div class="form-group">
                                <label for="stok_minimum">Stok Minimum</label>
                                <input type="number" id="stok_minimum" name="stok_minimum" required min="0">
                            </div>
                        </div>

                        <div class="form-row" id="expiredGroup">
                            <div class="form-group">
                                <label for="tanggal_expired">Tanggal Expired</label>
                                <input type="date" id="tanggal_expired" name="tanggal_expired" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="deskripsi">Deskripsi</label>
                            <textarea id="deskripsi" name="deskripsi" rows="3"></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary">Tambah barang</button>
                    </form>
                </div>

                <!-- Data barang Table -->
                <div class="table-container">
                    <div class="table-header">
                        <h3 class="table-title">Daftar barang</h3>
                    </div>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Kode</th>
                                <th>Nama barang</th>
                                <th>Kategori</th>
                                <th>Satuan</th>
                                <th>Harga Beli</th>
                                <th>Harga Jual</th>
                                <th>Diskon</th>
                                <th>Stok</th>
                                <th>Stok Min</th>
                                <th>Expired</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $stmt->fetch(PDO::FETCH_ASSOC)): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['kode_barang'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['nama_barang'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['nama_kategori'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['satuan'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo formatCurrency($row['harga_beli']); ?></td>
                                <td><?php echo formatCurrency($row['harga_jual']); ?></td>
                                <td><?php echo formatCurrency($row['diskon'] ?? 0); ?></td>
                                <td>
                                    <span class="badge <?php echo $row['stok'] <= $row['stok_minimum'] ? 'badge-danger' : 'badge-success'; ?>">
                                        <?php echo (int)$row['stok']; ?>
                                    </span>
                                </td>
                                <td><?php echo (int)$row['stok_minimum']; ?></td>
                                <td>
                                    <?php 
                                    if ($row['tanggal_expired']) {
                                        $expired = strtotime($row['tanggal_expired']);
                                        $now = time();
                                        $days_left = ($expired - $now) / (60 * 60 * 24);
                                        
                                        if ($days_left < 0) {
                                            echo '<span class="badge badge-danger">Expired</span>';
                                        } elseif ($days_left <= 30) {
                                            echo '<span class="badge badge-warning">' . date('d/m/Y', $expired) . '</span>';
                                        } else {
                                            echo date('d/m/Y', $expired);
                                        }
                                    } else {
                                        echo '-';
                                    }
                                    ?>
                                </td>
                                <td>
                                    <button onclick="editbarang(<?php echo htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8'); ?>)" 
                                            class="btn btn-warning btn-sm">Edit</button>
                                    <button onclick="deletebarang(<?php echo (int)$row['id']; ?>)" 
                                            class="btn btn-danger btn-sm">Hapus</button>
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
            <h2>Edit barang</h2>
            <form method="POST" id="editForm" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" id="edit_id">
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_kode_barang">Kode barang</label>
                        <input type="text" id="edit_kode_barang" name="kode_barang" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_nama_barang">Nama barang</label>
                        <input type="text" id="edit_nama_barang" name="nama_barang" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_kategori_id">Kategori</label>
                        <select id="edit_kategori_id" name="kategori_id" required onchange="toggleExpiredField('edit_kategori_id', 'editExpiredGroup', 'edit_tanggal_expired')">
                            <?php 
                            $kategori_stmt = $kategori->readAll();
                            while ($row = $kategori_stmt->fetch(PDO::FETCH_ASSOC)): 
                            ?>
                                <option value="<?php echo (int)$row['id']; ?>" data-requires-expired="<?php echo kategoriMemerlukanExpired($row['nama_kategori']) ? '1' : '0'; ?>">
                                    <?php echo htmlspecialchars($row['nama_kategori'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="edit_satuan">Satuan</label>
                        <input type="text" id="edit_satuan" name="satuan" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_harga_beli">Harga Beli (IDR)</label>
                        <input type="text" inputmode="numeric" id="edit_harga_beli" name="harga_beli" class="idr-input" placeholder="Rp 0" required>
                    </div>
                    <div class="form-group">
                        <label for="edit_harga_jual">Harga Jual (IDR)</label>
                        <input type="text" inputmode="numeric" id="edit_harga_jual" name="harga_jual" class="idr-input" placeholder="Rp 0" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_diskon">Diskon Default (IDR)</label>
                        <input type="text" inputmode="numeric" id="edit_diskon" name="diskon" class="idr-input" placeholder="Rp 0" value="Rp 0">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="edit_stok">Stok</label>
                        <input type="number" id="edit_stok" name="stok" required min="0">
                    </div>
                    <div class="form-group">
                        <label for="edit_stok_minimum">Stok Minimum</label>
                        <input type="number" id="edit_stok_minimum" name="stok_minimum" required min="0">
                    </div>
                </div>

                <div class="form-row" id="editExpiredGroup">
                    <div class="form-group">
                        <label for="edit_tanggal_expired">Tanggal Expired</label>
                        <input type="date" id="edit_tanggal_expired" name="tanggal_expired">
                    </div>
                </div>

                <div class="form-group">
                    <label for="edit_deskripsi">Deskripsi</label>
                    <textarea id="edit_deskripsi" name="deskripsi" rows="3"></textarea>
                </div>

                <div style="display: flex; gap: 10px;">
                    <button type="submit" class="btn btn-primary">Update</button>
                    <button type="button" onclick="closeEditModal()" class="btn btn-secondary">Batal</button>
                </div>
            </form>
        </div>
    </div>

    <script src="assets/js/idr.js"></script>
    <script>
        function toggleExpiredField(selectId, groupId, inputId) {
            const select = document.getElementById(selectId);
            const group = document.getElementById(groupId);
            const input = document.getElementById(inputId);
            const option = select.options[select.selectedIndex];
            const requiresExpired = !option || option.dataset.requiresExpired !== '0';

            if (requiresExpired) {
                group.style.display = '';
                input.required = true;
            } else {
                group.style.display = 'none';
                input.required = false;
                input.value = '';
            }
        }

        function validateBarangForm(form, selectId, expiredInputId, fieldPrefix) {
            const requiredLabels = [
                { id: fieldPrefix + 'kode_barang', label: 'Kode barang' },
                { id: fieldPrefix + 'nama_barang', label: 'Nama barang' },
                { id: fieldPrefix + 'kategori_id', label: 'Kategori' },
                { id: fieldPrefix + 'satuan', label: 'Satuan' },
                { id: fieldPrefix + 'harga_beli', label: 'Harga Beli' },
                { id: fieldPrefix + 'harga_jual', label: 'Harga Jual' },
                { id: fieldPrefix + 'stok', label: 'Stok' },
                { id: fieldPrefix + 'stok_minimum', label: 'Stok Minimum' }
            ];

            const missing = [];
            requiredLabels.forEach(function(item) {
                const el = document.getElementById(item.id);
                if (!el || String(el.value || '').trim() === '') {
                    missing.push(item.label);
                }
            });

            const select = document.getElementById(selectId);
            const option = select.options[select.selectedIndex];
            const requiresExpired = !option || option.dataset.requiresExpired !== '0';
            const expiredEl = document.getElementById(expiredInputId);
            if (requiresExpired && (!expiredEl || String(expiredEl.value || '').trim() === '')) {
                missing.push('Tanggal Expired');
            }

            if (missing.length > 0) {
                alert('Form belum lengkap! Harap isi kolom berikut:\n- ' + missing.join('\n- '));
                return false;
            }
            return true;
        }

        function editbarang(data) {
            document.getElementById('edit_id').value = data.id;
            document.getElementById('edit_kode_barang').value = data.kode_barang;
            document.getElementById('edit_nama_barang').value = data.nama_barang;
            document.getElementById('edit_kategori_id').value = data.kategori_id;
            document.getElementById('edit_satuan').value = data.satuan;
            setIDRInputValue(document.getElementById('edit_harga_beli'), data.harga_beli);
            setIDRInputValue(document.getElementById('edit_harga_jual'), data.harga_jual);
            setIDRInputValue(document.getElementById('edit_diskon'), data.diskon || 0);
            document.getElementById('edit_stok').value = data.stok;
            document.getElementById('edit_stok_minimum').value = data.stok_minimum;
            document.getElementById('edit_tanggal_expired').value = data.tanggal_expired || '';
            document.getElementById('edit_deskripsi').value = data.deskripsi || '';
            toggleExpiredField('edit_kategori_id', 'editExpiredGroup', 'edit_tanggal_expired');
            document.getElementById('editModal').style.display = 'block';
        }

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }

        function deletebarang(id) {
            if (confirm('Apakah Anda yakin ingin menghapus data barang ini?')) {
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

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.idr-input').forEach(function(input) {
                attachIDRInput(input);
            });
            toggleExpiredField('kategori_id', 'expiredGroup', 'tanggal_expired');

            document.getElementById('addBarangForm').addEventListener('submit', function(e) {
                if (!validateBarangForm(this, 'kategori_id', 'tanggal_expired', '')) {
                    e.preventDefault();
                }
            });

            document.getElementById('editForm').addEventListener('submit', function(e) {
                if (!validateBarangForm(this, 'edit_kategori_id', 'edit_tanggal_expired', 'edit_')) {
                    e.preventDefault();
                }
            });
        });

        // Close modal when clicking outside
        document.getElementById('editModal').onclick = function(e) {
            if (e.target === this) {
                closeEditModal();
            }
        }
    </script>
</body>
</html>
