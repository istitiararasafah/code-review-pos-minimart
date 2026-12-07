<?php
require_once 'config/config.php';
requireRole(['admin', 'kasir']);

require_once 'models/Barang.php';
require_once 'models/Penjualan.php';
require_once 'models/Customer.php';
require_once 'models/Pengaturan.php';

$database = new Database();
$db = $database->getConnection();

$barang = new Barang($db);
$penjualan = new Penjualan($db);
$customer = new Customer($db);
$pengaturan = new Pengaturan($db);

// Get PPN and max admin transaction discount settings
$ppn_persen = floatval($pengaturan->get('ppn_persen') ?? 10);
$maks_diskon_persen = min(100.0, max(0.0, floatval($pengaturan->get('maks_diskon_persen') ?? 20)));
$is_admin_pos = (($_SESSION['user_role'] ?? '') === 'admin');

$message = '';
$message_type = '';

// Handle AJAX requests
if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    switch ($_GET['action']) {
        case 'search_barang':
            $keyword = sanitizeInput($_GET['keyword']);
            $stmt = $barang->search($keyword);
            $results = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $results[] = $row;
            }
            echo json_encode($results);
            exit;

        case 'get_barang':
            $barang_id = sanitizeInput($_GET['barang_id']);
            $barang->id = $barang_id;
            if ($barang->readOne()) {
                echo json_encode([
                    'id' => $barang->id,
                    'kode_barang' => $barang->kode_barang,
                    'nama_barang' => $barang->nama_barang,
                    'harga_jual' => $barang->harga_jual,
                    'diskon' => $barang->diskon ?? 0,
                    'stok' => $barang->stok
                ]);
            } else {
                echo json_encode(['error' => 'barang tidak ditemukan']);
            }
            exit;
    }
}

// Handle transaction submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'process_transaction') {
    try {
        $raw_items = json_decode($_POST['items'] ?? '', true);
        if (!is_array($raw_items) || empty($raw_items)) {
            throw new Exception('Keranjang belanja tidak boleh kosong');
        }

        // Only accept barang_id and qty per item; aggregate duplicate barang_id
        $requested_quantities = [];
        foreach ($raw_items as $raw_item) {
            if (
                !is_array($raw_item)
                || !isset($raw_item['barang_id'], $raw_item['qty'])
                || is_bool($raw_item['barang_id'])
                || is_bool($raw_item['qty'])
            ) {
                throw new Exception('Format item tidak valid');
            }
            $barang_id = filter_var($raw_item['barang_id'], FILTER_VALIDATE_INT);
            $qty = filter_var($raw_item['qty'], FILTER_VALIDATE_INT);
            if ($barang_id === false || $barang_id <= 0 || $qty === false || $qty <= 0) {
                throw new Exception('ID barang dan jumlah harus berupa bilangan bulat positif');
            }
            if (!isset($requested_quantities[$barang_id])) {
                $requested_quantities[$barang_id] = 0;
            }
            if ($qty > PHP_INT_MAX - $requested_quantities[$barang_id]) {
                throw new Exception('Jumlah item tidak valid');
            }
            $requested_quantities[$barang_id] += $qty;
        }

        if (!isset($_POST['bayar'])) {
            throw new Exception('Jumlah bayar tidak valid');
        }
        $bayar_raw = parseIdr($_POST['bayar']);
        if ($bayar_raw === null || !is_finite($bayar_raw) || $bayar_raw < 0) {
            throw new Exception('Jumlah bayar tidak valid');
        }
        $bayar = round($bayar_raw, 2);

        $customer_id = null;
        if (isset($_POST['customer_id']) && $_POST['customer_id'] !== '') {
            $parsed_customer_id = filter_var($_POST['customer_id'], FILTER_VALIDATE_INT);
            if ($parsed_customer_id === false || $parsed_customer_id <= 0) {
                throw new Exception('Customer tidak valid');
            }
            $cust_stmt = $db->prepare("SELECT id FROM customer WHERE id = :id LIMIT 1");
            $cust_stmt->bindValue(':id', $parsed_customer_id, PDO::PARAM_INT);
            $cust_stmt->execute();
            if (!$cust_stmt->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception('Customer tidak ditemukan');
            }
            $customer_id = $parsed_customer_id;
        }

        $note = (isset($_POST['note']) && trim((string)$_POST['note']) !== '') ? sanitizeInput($_POST['note']) : null;

        $db->beginTransaction();

        // Fetch authoritative prices, item discounts, and stock from DB
        $barang_stmt = $db->prepare(
            "SELECT id, nama_barang, harga_jual, diskon, stok FROM barang WHERE id = :id FOR UPDATE"
        );
        $computed_items = [];
        $subtotal = 0.0;

        foreach ($requested_quantities as $barang_id => $qty) {
            $barang_stmt->bindValue(':id', $barang_id, PDO::PARAM_INT);
            $barang_stmt->execute();
            $barang_row = $barang_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$barang_row) {
                throw new Exception('Barang tidak ditemukan');
            }

            $stok = intval($barang_row['stok']);
            if ($stok < $qty) {
                throw new Exception('Stok barang ' . $barang_row['nama_barang'] . ' tidak mencukupi');
            }

            $harga_satuan = round(max(0.0, floatval($barang_row['harga_jual'])), 2);
            $line_gross = round($harga_satuan * $qty, 2);
            $raw_item_diskon = floatval($barang_row['diskon'] ?? 0);
            $item_diskon = round(min(max(0.0, $raw_item_diskon), $line_gross), 2);
            $item_subtotal = round($line_gross - $item_diskon, 2);

            $subtotal = round($subtotal + $item_subtotal, 2);

            $computed_items[] = [
                'barang_id' => $barang_id,
                'jumlah' => $qty,
                'harga_satuan' => $harga_satuan,
                'diskon' => $item_diskon,
                'subtotal' => $item_subtotal,
            ];
        }

        // Recompute all transaction totals on the server
        // Kasir cannot give any discount outside master item discount; admin can give transaction discount up to max %
        $diskon_transaksi = 0.0;
        if ($is_admin_pos && isset($_POST['diskon']) && trim((string)$_POST['diskon']) !== '') {
            $parsed_diskon = parseIdr($_POST['diskon']);
            if ($parsed_diskon === null || !is_finite($parsed_diskon) || $parsed_diskon < 0) {
                throw new Exception('Nominal diskon transaksi tidak valid');
            }
            $maks_diskon_nominal = round($subtotal * ($maks_diskon_persen / 100), 2);
            if (round($parsed_diskon, 2) > $maks_diskon_nominal) {
                throw new Exception(
                    'Diskon transaksi melebihi batas maksimal ' . $maks_diskon_persen . '% dari subtotal (' . formatCurrency($maks_diskon_nominal) . ')'
                );
            }
            $diskon_transaksi = round($parsed_diskon, 2);
        }

        $subtotal_after_diskon = max(0.0, round($subtotal - $diskon_transaksi, 2));
        $ppn_persen_server = max(0.0, floatval($pengaturan->get('ppn_persen') ?? 10));
        $ppn = round($subtotal_after_diskon * ($ppn_persen_server / 100), 2);
        $total_harga = round($subtotal_after_diskon + $ppn, 2);

        if ($bayar < $total_harga) {
            throw new Exception('Jumlah bayar kurang dari total harga');
        }

        $kembalian = round($bayar - $total_harga, 2);

        // Create penjualan record
        $penjualan->no_transaksi = $penjualan->generateNoTransaksi();
        $penjualan->user_id = $_SESSION['user_id'];
        $penjualan->customer_id = $customer_id;
        $penjualan->diskon = $diskon_transaksi;
        $penjualan->ppn = $ppn;
        $penjualan->total_harga = $total_harga;
        $penjualan->total_bayar = $bayar;
        $penjualan->kembalian = $kembalian;
        $penjualan->note = $note;

        if (!$penjualan->create()) {
            throw new Exception('Gagal membuat transaksi');
        }

        $penjualan_id = $db->lastInsertId();

        // Insert detail penjualan and update stock
        $detail_query = "INSERT INTO detail_penjualan (penjualan_id, barang_id, jumlah, harga_satuan, diskon, subtotal)
                         VALUES (:penjualan_id, :barang_id, :jumlah, :harga_satuan, :diskon, :subtotal)";
        $detail_stmt = $db->prepare($detail_query);
        $stok_stmt = $db->prepare("UPDATE barang SET stok = stok - :qty WHERE id = :id AND stok >= :qty_check");

        foreach ($computed_items as $item) {
            $detail_stmt->bindValue(':penjualan_id', $penjualan_id, PDO::PARAM_INT);
            $detail_stmt->bindValue(':barang_id', $item['barang_id'], PDO::PARAM_INT);
            $detail_stmt->bindValue(':jumlah', $item['jumlah'], PDO::PARAM_INT);
            $detail_stmt->bindValue(':harga_satuan', $item['harga_satuan']);
            $detail_stmt->bindValue(':diskon', $item['diskon']);
            $detail_stmt->bindValue(':subtotal', $item['subtotal']);

            if (!$detail_stmt->execute()) {
                throw new Exception('Gagal menyimpan detail penjualan');
            }

            $stok_stmt->bindValue(':qty', $item['jumlah'], PDO::PARAM_INT);
            $stok_stmt->bindValue(':qty_check', $item['jumlah'], PDO::PARAM_INT);
            $stok_stmt->bindValue(':id', $item['barang_id'], PDO::PARAM_INT);
            if (!$stok_stmt->execute() || $stok_stmt->rowCount() !== 1) {
                throw new Exception('Gagal memperbarui stok barang');
            }
        }

        $db->commit();

        // Redirect to receipt
        header('Location: struk.php?id=' . $penjualan_id);
        exit();

    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $message = 'Error: ' . $e->getMessage();
        $message_type = 'error';
    }
}

// Get all customer for dropdown
$customer_stmt = $customer->readAll();
$customer_stmt->execute();
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Penjualan - <?php echo APP_NAME; ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/dynamic.php">
    <style>
        .pos-container {
            display: grid;
            grid-template-columns: 1fr 400px;
            gap: 20px;
            height: calc(100vh - 120px);
        }

        .product-section {
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            padding: 20px;
            overflow-y: auto;
        }

        .cart-section {
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            padding: 20px;
            display: flex;
            flex-direction: column;
        }

        .search-box {
            margin-bottom: 20px;
        }

        .search-box input {
            width: 100%;
            padding: 12px;
            border: 2px solid #e1e1e1;
            border-radius: 5px;
            font-size: 16px;
        }

        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
            gap: 15px;
        }

        .product-card {
            border: 1px solid #e1e1e1;
            border-radius: 8px;
            padding: 15px;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .product-card:hover {
            border-color: #3498db;
            box-shadow: 0 2px 8px rgba(52, 152, 219, 0.2);
        }

        .product-card.selected {
            border-color: #27ae60;
            background: #f8fff8;
        }

        .product-name {
            font-weight: 600;
            margin-bottom: 5px;
            color: #2c3e50;
        }

        .product-price {
            color: #27ae60;
            font-weight: bold;
            margin-bottom: 5px;
        }

        .product-stock {
            font-size: 12px;
            color: #7f8c8d;
        }

        .cart-items {
            flex: 1;
            overflow-y: auto;
            margin-bottom: 20px;
            max-height: calc(100vh - 500px);
            padding-right: 5px;
        }

        .cart-items::-webkit-scrollbar {
            width: 6px;
        }

        .cart-items::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 10px;
        }

        .cart-items::-webkit-scrollbar-thumb {
            background: #888;
            border-radius: 10px;
        }

        .cart-items::-webkit-scrollbar-thumb:hover {
            background: #555;
        }

        .cart-item {
            background: #f8f9fa;
            border: 1px solid #e1e1e1;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 12px;
            transition: all 0.3s ease;
        }

        .cart-item:hover {
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            border-color: #3498db;
        }

        .item-header-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 10px;
        }

        .item-info {
            flex: 1;
            min-width: 0;
        }

        .item-name {
            font-weight: 600;
            font-size: 14px;
            color: #2c3e50;
            margin-bottom: 5px;
            word-wrap: break-word;
        }

        .item-details {
            display: flex;
            flex-direction: column;
            gap: 3px;
            font-size: 12px;
            color: #7f8c8d;
        }

        .item-price-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .item-price {
            color: #7f8c8d;
        }

        .item-diskon-badge {
            background: #ffe6e6;
            color: #e74c3c;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
        }

        .item-subtotal {
            font-weight: bold;
            color: #27ae60;
            font-size: 14px;
            margin-top: 5px;
        }

        .item-controls {
            display: flex;
            flex-direction: column;
            gap: 8px;
            align-items: flex-end;
            min-width: 140px;
        }

        .control-group {
            display: flex;
            flex-direction: column;
            gap: 5px;
            width: 100%;
        }

        .control-label {
            font-size: 10px;
            color: #7f8c8d;
            font-weight: 500;
        }

        .quantity-control {
            display: flex;
            align-items: center;
            gap: 5px;
            background: white;
            border: 1px solid #ddd;
            border-radius: 5px;
            padding: 2px;
        }

        .quantity-control button {
            width: 28px;
            height: 28px;
            border: none;
            background: #f8f9fa;
            cursor: pointer;
            border-radius: 4px;
            font-weight: bold;
            color: #2c3e50;
            transition: all 0.2s ease;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .quantity-control button:hover {
            background: #e9ecef;
            transform: scale(1.1);
        }

        .quantity-control button:active {
            transform: scale(0.95);
        }

        .quantity-control input {
            width: 45px;
            text-align: center;
            border: none;
            padding: 4px;
            font-size: 13px;
            font-weight: 600;
            background: transparent;
        }

        .diskon-input-group {
            display: flex;
            align-items: center;
            gap: 5px;
            background: white;
            border: 1px solid #ddd;
            border-radius: 5px;
            padding: 4px 8px;
        }

        .diskon-input-group input {
            width: 70px;
            border: none;
            padding: 4px;
            font-size: 12px;
            text-align: right;
            background: transparent;
        }

        .btn-remove {
            width: 100%;
            padding: 6px 12px;
            background: #e74c3c;
            color: white;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
            transition: all 0.2s ease;
        }

        .btn-remove:hover {
            background: #c0392b;
            transform: translateY(-1px);
        }

        .empty-cart {
            text-align: center;
            padding: 40px 20px;
            color: #7f8c8d;
        }

        .empty-cart-icon {
            font-size: 48px;
            margin-bottom: 10px;
            opacity: 0.5;
        }

        .cart-summary {
            border-top: 2px solid #e1e1e1;
            padding-top: 20px;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 10px;
        }

        .summary-row.total {
            font-weight: bold;
            font-size: 18px;
            color: #2c3e50;
            border-top: 1px solid #e1e1e1;
            padding-top: 10px;
            margin-top: 10px;
        }

        .payment-section {
            margin-top: 20px;
        }

        .payment-section input,
        .payment-section select {
            width: 100%;
            padding: 12px;
            border: 2px solid #e1e1e1;
            border-radius: 5px;
            font-size: 16px;
            margin-bottom: 10px;
        }

        .payment-section .form-group {
            margin-bottom: 15px;
        }

        .payment-section .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 500;
            color: #2c3e50;
        }

        .btn-process {
            width: 100%;
            padding: 15px;
            background: #27ae60;
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            transition: background 0.3s ease;
        }

        .btn-process:hover {
            background: #229954;
        }

        .btn-process:disabled {
            background: #bdc3c7;
            cursor: not-allowed;
        }
    </style>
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
                <h1>Point of Sale (POS)</h1>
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

                <div class="pos-container">
                    <!-- Product Section -->
                    <div class="product-section">
                        <div class="search-box">
                            <input type="text" id="searchInput" placeholder="Cari barang..." onkeyup="searchProducts()">
                        </div>

                        <div id="productGrid" class="product-grid">
                            <!-- Products will be loaded here -->
                        </div>
                    </div>

                    <!-- Cart Section -->
                    <div class="cart-section">
                        <h3>Keranjang Belanja</h3>

                        <div class="cart-items" id="cartItems">
                            <p style="text-align: center; color: #7f8c8d; padding: 20px;">
                                Keranjang kosong
                            </p>
                        </div>

                        <div class="cart-summary">
                            <div class="summary-row">
                                <span>Subtotal:</span>
                                <span id="subtotal">Rp 0</span>
                            </div>
                            <?php if ($is_admin_pos): ?>
                            <div class="summary-row">
                                <span>Diskon Admin:</span>
                                <span id="diskonDisplay">Rp 0</span>
                            </div>
                            <?php endif; ?>
                            <div class="summary-row">
                                <span>PPN (<?php echo $ppn_persen; ?>%):</span>
                                <span id="ppn">Rp 0</span>
                            </div>
                            <div class="summary-row total">
                                <span>Total:</span>
                                <span id="total">Rp 0</span>
                            </div>
                        </div>

                        <div class="payment-section">
                            <div class="form-group">
                                <label for="customer_id">Customer</label>
                                <select id="customer_id" name="customer_id">
                                    <option value="">Pilih customer</option>
                                    <?php
                                    while ($row = $customer_stmt->fetch(PDO::FETCH_ASSOC)): ?>
                                        <option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['nama_customer'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <?php if ($is_admin_pos): ?>
                            <div class="form-group">
                                <label for="diskonInput">Diskon Transaksi (IDR - Maks. <?php echo $maks_diskon_persen; ?>%)</label>
                                <input type="text" inputmode="numeric" id="diskonInput" class="idr-input" placeholder="Rp 0" value="Rp 0">
                            </div>
                            <?php endif; ?>
                            <input type="text" inputmode="numeric" id="paymentInput" class="idr-input" placeholder="Jumlah Bayar (Rp)">
                            <div class="summary-row">
                                <span>Kembalian:</span>
                                <span id="change">Rp 0</span>
                            </div>
                            <input type="text" id="note" placeholder="Catatan">
                            <button class="btn-process" id="processBtn" onclick="processTransaction()" disabled>
                                Proses Transaksi
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script src="assets/js/idr.js"></script>
    <script>
        const IS_ADMIN_POS = <?php echo $is_admin_pos ? 'true' : 'false'; ?>;
        const MAKS_DISKON_PERSEN = <?php echo json_encode($maks_diskon_persen); ?>;
        let cart = [];
        let products = [];

        // Load products on page load
        window.onload = function () {
            searchProducts();
            const paymentEl = document.getElementById('paymentInput');
            if (paymentEl) {
                attachIDRInput(paymentEl, calculateChange);
            }
            const diskonEl = document.getElementById('diskonInput');
            if (diskonEl) {
                attachIDRInput(diskonEl, updateSummary);
            }
        };

        function searchProducts() {
            const keyword = document.getElementById('searchInput').value;

            fetch(`penjualan.php?action=search_barang&keyword=${encodeURIComponent(keyword)}`)
                .then(response => response.json())
                .then(data => {
                    products = data;
                    displayProducts(data);
                })
                .catch(error => console.error('Error:', error));
        }

        function displayProducts(products) {
            const grid = document.getElementById('productGrid');
            grid.innerHTML = '';

            products.forEach(product => {
                const productCard = document.createElement('div');
                productCard.className = 'product-card';
                productCard.onclick = () => addToCart(product);

                productCard.innerHTML = `
                    <div class="product-name">${escapeHtml(product.nama_barang)}</div>
                    <div class="product-price">${formatCurrency(product.harga_jual)}</div>
                    <div class="product-stock">Stok: ${escapeHtml(product.stok)} ${escapeHtml(product.satuan)}</div>
                `;

                grid.appendChild(productCard);
            });
        }

        function addToCart(product) {
            if (product.stok <= 0) {
                alert('Stok barang habis!');
                return;
            }

            const existingItem = cart.find(item => Number(item.id) === Number(product.id));

            if (existingItem) {
                if (existingItem.quantity < product.stok) {
                    existingItem.quantity++;
                } else {
                    alert('Stok tidak mencukupi!');
                    return;
                }
            } else {
                cart.push({
                    id: parseInt(product.id, 10),
                    kode_barang: product.kode_barang,
                    nama_barang: product.nama_barang,
                    price: parseFloat(product.harga_jual),
                    diskon: Math.max(0, parseFloat(product.diskon || 0)),
                    quantity: 1,
                    max_stock: parseInt(product.stok, 10)
                });
            }

            updateCartDisplay();
        }

        function updateCartDisplay() {
            const cartItems = document.getElementById('cartItems');

            if (cart.length === 0) {
                cartItems.innerHTML = `
                    <div class="empty-cart">
                        <div class="empty-cart-icon">🛒</div>
                        <p style="font-size: 14px; margin: 0;">Keranjang kosong</p>
                        <p style="font-size: 12px; margin: 5px 0 0 0; opacity: 0.7;">Pilih barang untuk menambahkannya ke keranjang</p>
                    </div>
                `;
                updateSummary();
                return;
            }

            cartItems.innerHTML = '';

            cart.forEach((item, index) => {
                const cartItem = document.createElement('div');
                cartItem.className = 'cart-item';

                const itemTotalBeforeDiskon = round2(item.price * item.quantity);
                const appliedDiskon = round2(Math.min(Math.max(0, item.diskon || 0), itemTotalBeforeDiskon));
                const itemSubtotal = round2(itemTotalBeforeDiskon - appliedDiskon);

                cartItem.innerHTML = `
                    <div class="item-header-row">
                        <div class="item-info">
                            <div class="item-name">${escapeHtml(item.nama_barang)}</div>
                            <div class="item-details">
                                <div class="item-price-row">
                                    <span class="item-price">${formatCurrency(item.price)} × ${item.quantity}</span>
                                    ${appliedDiskon > 0 ? `<span class="item-diskon-badge">Diskon: ${formatCurrency(appliedDiskon)}</span>` : ''}
                                </div>
                                ${appliedDiskon > 0 ? `
                                    <div style="font-size: 11px; color: #999; text-decoration: line-through;">
                                        ${formatCurrency(itemTotalBeforeDiskon)}
                                    </div>
                                ` : ''}
                                <div class="item-subtotal">
                                    Subtotal: ${formatCurrency(itemSubtotal)}
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="item-controls">
                        <div class="control-group">
                            <label class="control-label">Jumlah</label>
                            <div class="quantity-control">
                                <button onclick="updateQuantity(${index}, -1)" title="Kurangi">−</button>
                                <input type="number" value="${item.quantity}" min="1" max="${item.max_stock}" 
                                       onchange="setQuantity(${index}, this.value)"
                                       onkeyup="setQuantity(${index}, this.value)">
                                <button onclick="updateQuantity(${index}, 1)" title="Tambah">+</button>
                            </div>
                        </div>
                        <button onclick="removeFromCart(${index})" class="btn-remove" title="Hapus dari keranjang">
                            🗑️ Hapus
                        </button>
                    </div>
                `;

                cartItems.appendChild(cartItem);
            });

            updateSummary();
        }

        function updateQuantity(index, change) {
            const item = cart[index];
            const newQuantity = item.quantity + change;

            if (newQuantity >= 1 && newQuantity <= item.max_stock) {
                item.quantity = newQuantity;
                updateCartDisplay();
            }
        }

        function setQuantity(index, value) {
            const item = cart[index];
            const newQuantity = parseInt(value, 10);

            if (newQuantity >= 1 && newQuantity <= item.max_stock) {
                item.quantity = newQuantity;
                updateCartDisplay();
            }
        }

        function removeFromCart(index) {
            cart.splice(index, 1);
            updateCartDisplay();
        }

        function computeTotals() {
            const subtotal = round2(cart.reduce((sum, item) => {
                const gross = round2(item.price * item.quantity);
                const appliedDiskon = round2(Math.min(Math.max(0, item.diskon || 0), gross));
                return sum + round2(gross - appliedDiskon);
            }, 0));

            let diskon = 0;
            if (IS_ADMIN_POS) {
                const diskonEl = document.getElementById('diskonInput');
                const rawDiskon = diskonEl ? Math.max(0, parseIDR(diskonEl.value)) : 0;
                const maxDiskonNominal = round2(subtotal * (MAKS_DISKON_PERSEN / 100));
                diskon = round2(Math.min(rawDiskon, maxDiskonNominal));
            }

            const subtotalAfterDiskon = Math.max(0, round2(subtotal - diskon));
            const ppnPersen = <?php echo max(0, $ppn_persen); ?>;
            const ppn = round2(subtotalAfterDiskon * (ppnPersen / 100));
            const total = round2(subtotalAfterDiskon + ppn);

            return { subtotal, diskon, ppn, total };
        }

        function updateSummary() {
            const { subtotal, diskon, ppn, total } = computeTotals();

            document.getElementById('subtotal').textContent = formatCurrency(subtotal);
            const diskonDisplay = document.getElementById('diskonDisplay');
            if (diskonDisplay) {
                diskonDisplay.textContent = formatCurrency(diskon);
            }
            document.getElementById('ppn').textContent = formatCurrency(ppn);
            document.getElementById('total').textContent = formatCurrency(total);

            calculateChange();
        }

        function calculateChange() {
            const { total } = computeTotals();
            const payment = round2(parseIDR(document.getElementById('paymentInput').value));
            const change = round2(payment - total);

            document.getElementById('change').textContent = formatCurrency(Math.max(0, change));

            const processBtn = document.getElementById('processBtn');
            processBtn.disabled = cart.length === 0 || payment < total;
        }

        function processTransaction() {
            if (cart.length === 0) {
                alert('Keranjang belanja kosong!');
                return;
            }

            const { subtotal, diskon, total } = computeTotals();
            if (IS_ADMIN_POS) {
                const diskonEl = document.getElementById('diskonInput');
                const rawDiskon = diskonEl ? parseIDR(diskonEl.value) : 0;
                const maxDiskonNominal = round2(subtotal * (MAKS_DISKON_PERSEN / 100));
                if (rawDiskon > maxDiskonNominal) {
                    alert('Diskon transaksi melebihi batas maksimal ' + MAKS_DISKON_PERSEN + '% (' + formatCurrency(maxDiskonNominal) + ')');
                    return;
                }
            }

            const paymentRaw = document.getElementById('paymentInput').value;
            const payment = round2(parseIDR(paymentRaw));
            const customerId = document.getElementById('customer_id').value;
            const note = document.getElementById('note').value;

            if (String(paymentRaw || '').trim() === '' || isNaN(payment) || payment < total) {
                alert('Jumlah bayar kurang!');
                return;
            }

            const payloadItems = cart.map(item => ({
                barang_id: item.id,
                qty: item.quantity
            }));

            const form = document.createElement('form');
            form.method = 'POST';

            const fields = {
                csrf_token: <?php echo json_encode(csrf_token()); ?>,
                action: 'process_transaction',
                items: JSON.stringify(payloadItems),
                bayar: String(payment),
                customer_id: customerId,
                note: note
            };
            if (IS_ADMIN_POS && diskon > 0) {
                fields.diskon = String(diskon);
            }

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

        function escapeHtml(value) {
            return String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function formatCurrency(amount) {
            return formatIDR(amount);
        }
    </script>
</body>

</html>