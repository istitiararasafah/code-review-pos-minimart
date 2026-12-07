<?php
require_once 'config/config.php';
requireRole(['admin', 'gudang']);

require_once 'models/Pembelian.php';
require_once 'models/Vendor.php';
require_once 'models/Barang.php';

$database = new Database();
$db = $database->getConnection();

$pembelian = new Pembelian($db);
$vendor = new Vendor($db);
$barang = new Barang($db);

$message = '';
$message_type = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'create':
            try {
                $vendor_id = filter_var($_POST['vendor_id'] ?? '', FILTER_VALIDATE_INT);
                $tanggal_pembelian = trim((string)($_POST['tanggal_pembelian'] ?? ''));
                $raw_items = json_decode($_POST['items'] ?? '', true);

                if ($vendor_id === false || $vendor_id <= 0) {
                    throw new Exception('Vendor wajib dipilih.');
                }
                $vendor_check = $db->prepare("SELECT id FROM vendor WHERE id = :id LIMIT 1");
                $vendor_check->bindValue(':id', $vendor_id, PDO::PARAM_INT);
                $vendor_check->execute();
                if (!$vendor_check->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception('Vendor tidak ditemukan.');
                }

                $dt = DateTime::createFromFormat('Y-m-d', $tanggal_pembelian);
                if (!$dt || $dt->format('Y-m-d') !== $tanggal_pembelian) {
                    throw new Exception('Tanggal pembelian tidak valid.');
                }

                if (!is_array($raw_items) || empty($raw_items)) {
                    throw new Exception('Minimal harus ada 1 item pembelian yang valid.');
                }

                $db->beginTransaction();

                $barang_check = $db->prepare("SELECT id FROM barang WHERE id = :id LIMIT 1");
                $computed_items = [];
                $server_total = 0.0;

                foreach ($raw_items as $item) {
                    if (!is_array($item) || !isset($item['id'], $item['quantity'], $item['price'])) {
                        throw new Exception('Format item pembelian tidak valid.');
                    }
                    $barang_id = filter_var($item['id'], FILTER_VALIDATE_INT);
                    $qty = filter_var($item['quantity'], FILTER_VALIDATE_INT);
                    $price_parsed = parseIdr($item['price']);

                    if ($barang_id === false || $barang_id <= 0 || $qty === false || $qty <= 0) {
                        throw new Exception('Barang dan jumlah item harus valid (> 0).');
                    }
                    if ($price_parsed === null || !is_finite($price_parsed) || $price_parsed < 0) {
                        throw new Exception('Harga satuan item tidak valid.');
                    }

                    $barang_check->bindValue(':id', $barang_id, PDO::PARAM_INT);
                    $barang_check->execute();
                    if (!$barang_check->fetch(PDO::FETCH_ASSOC)) {
                        throw new Exception('Barang tidak ditemukan.');
                    }

                    $price = round($price_parsed, 2);
                    $subtotal = round($price * $qty, 2);
                    $server_total = round($server_total + $subtotal, 2);

                    $computed_items[] = [
                        'barang_id' => $barang_id,
                        'jumlah' => $qty,
                        'harga_satuan' => $price,
                        'subtotal' => $subtotal,
                    ];
                }

                $pembelian->no_faktur = $pembelian->generateNoFaktur();
                $pembelian->vendor_id = $vendor_id;
                $pembelian->user_id = $_SESSION['user_id'];
                $pembelian->total_harga = $server_total;
                $pembelian->tanggal_pembelian = $tanggal_pembelian;
                $pembelian->status = 'pending';

                $pembelian_id = $pembelian->create();
                if (!$pembelian_id) {
                    throw new Exception('Gagal membuat pembelian');
                }

                $detail_query = "INSERT INTO detail_pembelian (pembelian_id, barang_id, jumlah, harga_satuan, subtotal)
                                 VALUES (:pembelian_id, :barang_id, :jumlah, :harga_satuan, :subtotal)";
                $detail_stmt = $db->prepare($detail_query);

                foreach ($computed_items as $c_item) {
                    $detail_stmt->bindValue(':pembelian_id', $pembelian_id, PDO::PARAM_INT);
                    $detail_stmt->bindValue(':barang_id', $c_item['barang_id'], PDO::PARAM_INT);
                    $detail_stmt->bindValue(':jumlah', $c_item['jumlah'], PDO::PARAM_INT);
                    $detail_stmt->bindValue(':harga_satuan', $c_item['harga_satuan']);
                    $detail_stmt->bindValue(':subtotal', $c_item['subtotal']);

                    if (!$detail_stmt->execute()) {
                        throw new Exception('Gagal menyimpan detail pembelian');
                    }
                }

                $db->commit();
                $message = 'Pembelian berhasil ditambahkan!';
                $message_type = 'success';
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $message = 'Error: ' . $e->getMessage();
                $message_type = 'error';
            }
            break;

        case 'complete':
            try {
                $pembelian_id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
                if ($pembelian_id === false || $pembelian_id <= 0) {
                    throw new Exception('ID pembelian tidak valid.');
                }

                $db->beginTransaction();

                $lock_stmt = $db->prepare("SELECT id, status FROM pembelian WHERE id = :id FOR UPDATE");
                $lock_stmt->bindValue(':id', $pembelian_id, PDO::PARAM_INT);
                $lock_stmt->execute();
                $pembelian_row = $lock_stmt->fetch(PDO::FETCH_ASSOC);

                if (!$pembelian_row) {
                    throw new Exception('Data pembelian tidak ditemukan.');
                }
                if ($pembelian_row['status'] !== 'pending') {
                    throw new Exception('Pembelian ini sudah diselesaikan sebelumnya.');
                }

                if (!$pembelian->updateStatus($pembelian_id, 'completed')) {
                    throw new Exception('Gagal memperbarui status pembelian.');
                }

                $detail_stmt = $pembelian->getDetailPembelian($pembelian_id);
                while ($row = $detail_stmt->fetch(PDO::FETCH_ASSOC)) {
                    if (!$barang->updateStok($row['barang_id'], intval($row['jumlah']))) {
                        throw new Exception('Gagal memperbarui stok barang.');
                    }
                }

                $db->commit();
                $message = 'Pembelian berhasil diselesaikan!';
                $message_type = 'success';
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $message = 'Error: ' . $e->getMessage();
                $message_type = 'error';
            }
            break;
    }
}

// Get all pembelian
$stmt = $pembelian->readAll();

// Get all vendor for dropdown
$vendor_stmt = $vendor->readAll();
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembelian - <?php echo APP_NAME; ?></title>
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
                <h1>Pembelian barang</h1>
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

                <!-- Add Pembelian Form -->
                <div class="form-container">
                    <h2>Tambah Pembelian Baru</h2>
                    <form method="POST" id="pembelianForm">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="items" id="itemsInput">
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label for="vendor_id">vendor</label>
                                <select id="vendor_id" name="vendor_id" required>
                                    <option value="">Pilih vendor</option>
                                    <?php while ($row = $vendor_stmt->fetch(PDO::FETCH_ASSOC)): ?>
                                        <option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['nama_vendor'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="tanggal_pembelian">Tanggal Pembelian</label>
                                <input type="date" id="tanggal_pembelian" name="tanggal_pembelian" 
                                       value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                        </div>

                        <!-- Items Section -->
                        <div class="form-group">
                            <label>Items Pembelian</label>
                            <div id="itemsContainer">
                                <div class="item-row" style="display: grid; grid-template-columns: 2fr 1fr 1fr 1fr 1fr; gap: 10px; margin-bottom: 10px; padding: 10px; border: 1px solid #ddd; border-radius: 5px;">
                                    <select class="barang-select" onchange="loadbarangInfo(this)">
                                        <option value="">Pilih barang</option>
                                        <?php 
                                        $barang_stmt = $barang->readAll();
                                        while ($row = $barang_stmt->fetch(PDO::FETCH_ASSOC)): 
                                        ?>
                                            <option value="<?php echo (int)$row['id']; ?>" 
                                                    data-harga="<?php echo htmlspecialchars($row['harga_beli'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-nama="<?php echo htmlspecialchars($row['nama_barang'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php echo htmlspecialchars($row['nama_barang'], ENT_QUOTES, 'UTF-8'); ?>
                                            </option>
                                        <?php endwhile; ?>
                                    </select>
                                    <input type="number" class="quantity-input" placeholder="Jumlah" min="1" onchange="calculateSubtotal(this)" onkeyup="calculateSubtotal(this)">
                                    <input type="text" inputmode="numeric" class="price-input idr-input" placeholder="Rp 0">
                                    <input type="text" class="subtotal-input" placeholder="Rp 0" value="Rp 0" readonly>
                                    <button type="button" onclick="removeItem(this)" class="btn btn-danger btn-sm">Hapus</button>
                                </div>
                            </div>
                            <button type="button" onclick="addItem()" class="btn btn-success">Tambah Item</button>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Total Harga:</label>
                                <input type="text" id="totalDisplay" value="Rp 0" readonly style="font-weight: bold; font-size: 16px;">
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary">Simpan Pembelian</button>
                    </form>
                </div>

                <!-- Data Pembelian Table -->
                <div class="table-container">
                    <div class="table-header">
                        <h3 class="table-title">Daftar Pembelian</h3>
                    </div>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>No. Faktur</th>
                                <th>vendor</th>
                                <th>Total Harga</th>
                                <th>Tanggal</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $stmt->fetch(PDO::FETCH_ASSOC)): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['no_faktur'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($row['nama_vendor'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo formatCurrency($row['total_harga']); ?></td>
                                <td><?php echo date('d/m/Y', strtotime($row['tanggal_pembelian'])); ?></td>
                                <td>
                                    <span class="badge <?php echo $row['status'] === 'completed' ? 'badge-success' : 'badge-warning'; ?>">
                                        <?php echo ucfirst(htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8')); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($row['status'] === 'pending'): ?>
                                        <form method="POST" style="display: inline;">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="complete">
                                            <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                            <button type="submit" class="btn btn-success btn-sm" 
                                                    onclick="return confirm('Konfirmasi penerimaan barang?')">
                                                Terima
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <button onclick="viewDetail(<?php echo (int)$row['id']; ?>)" 
                                            class="btn btn-info btn-sm">Detail</button>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <script src="assets/js/idr.js"></script>
    <script>
        function addItem() {
            const container = document.getElementById('itemsContainer');
            const templateSelect = document.querySelector('.barang-select');
            const newItem = document.createElement('div');
            newItem.className = 'item-row';
            newItem.style.cssText = 'display: grid; grid-template-columns: 2fr 1fr 1fr 1fr 1fr; gap: 10px; margin-bottom: 10px; padding: 10px; border: 1px solid #ddd; border-radius: 5px;';

            const select = templateSelect.cloneNode(true);
            select.selectedIndex = 0;

            const qtyInput = document.createElement('input');
            qtyInput.type = 'number';
            qtyInput.className = 'quantity-input';
            qtyInput.placeholder = 'Jumlah';
            qtyInput.min = '1';
            qtyInput.onchange = function() { calculateSubtotal(this); };
            qtyInput.onkeyup = function() { calculateSubtotal(this); };

            const priceInput = document.createElement('input');
            priceInput.type = 'text';
            priceInput.inputMode = 'numeric';
            priceInput.className = 'price-input idr-input';
            priceInput.placeholder = 'Rp 0';

            const subtotalInput = document.createElement('input');
            subtotalInput.type = 'text';
            subtotalInput.className = 'subtotal-input';
            subtotalInput.placeholder = 'Rp 0';
            subtotalInput.value = 'Rp 0';
            subtotalInput.readOnly = true;

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn-danger btn-sm';
            removeBtn.textContent = 'Hapus';
            removeBtn.onclick = function() { removeItem(this); };

            newItem.appendChild(select);
            newItem.appendChild(qtyInput);
            newItem.appendChild(priceInput);
            newItem.appendChild(subtotalInput);
            newItem.appendChild(removeBtn);

            container.appendChild(newItem);
            attachIDRInput(priceInput, function(el) { calculateSubtotal(el); });
        }

        function removeItem(button) {
            if (document.querySelectorAll('.item-row').length > 1) {
                button.parentElement.remove();
                calculateTotal();
            } else {
                alert('Minimal harus ada 1 item');
            }
        }

        function loadbarangInfo(select) {
            const option = select.options[select.selectedIndex];
            if (option && option.value) {
                const priceInput = select.parentElement.querySelector('.price-input');
                setIDRInputValue(priceInput, option.dataset.harga || 0);
                calculateSubtotal(select);
            }
        }

        function calculateSubtotal(element) {
            const row = element.parentElement;
            const quantity = parseInt(row.querySelector('.quantity-input').value, 10) || 0;
            const price = parseIDR(row.querySelector('.price-input').value);
            const subtotal = round2(Math.max(0, quantity) * Math.max(0, price));
            
            row.querySelector('.subtotal-input').value = formatIDR(subtotal);
            calculateTotal();
        }

        function calculateTotal() {
            let total = 0;
            const items = [];
            
            document.querySelectorAll('.item-row').forEach(row => {
                const select = row.querySelector('.barang-select');
                const quantity = parseInt(row.querySelector('.quantity-input').value, 10) || 0;
                const price = parseIDR(row.querySelector('.price-input').value);
                const subtotal = round2(quantity * price);
                
                if (select.value && quantity > 0 && price >= 0) {
                    total = round2(total + subtotal);
                    items.push({
                        id: parseInt(select.value, 10),
                        quantity: quantity,
                        price: price
                    });
                }
            });
            
            document.getElementById('totalDisplay').value = formatIDR(total);
            document.getElementById('itemsInput').value = JSON.stringify(items);
        }

        function viewDetail(id) {
            alert('Detail pembelian ID: ' + id);
        }

        // Initialize
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('.price-input').forEach(function(input) {
                attachIDRInput(input, function(el) { calculateSubtotal(el); });
            });
            document.getElementById('pembelianForm').addEventListener('submit', function(e) {
                calculateTotal();
                const items = JSON.parse(document.getElementById('itemsInput').value || '[]');
                if (items.length === 0) {
                    e.preventDefault();
                    alert('Tambahkan minimal 1 item pembelian yang valid!');
                }
            });
            calculateTotal();
        });
    </script>
</body>
</html>
