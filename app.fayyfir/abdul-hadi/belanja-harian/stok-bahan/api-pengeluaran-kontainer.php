<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . "/../../config.php";
$conn = get_conn2();
require_once __DIR__ . "/../includes/helpers.php";

header('Content-Type: application/json');

if (!isset($_SESSION["user_id"])) {
    echo json_encode(['success' => false, 'message' => 'Sesi berakhir, silakan login kembali.']);
    exit();
}

$action = $_REQUEST['action'] ?? '';

// Helper syncContainerHPP() sudah dimuat dari ../includes/helpers.php

// 1. ACTION: LIST
if ($action === 'list') {
    $id_kontainer = isset($_GET['id_kontainer']) ? (int)$_GET['id_kontainer'] : 0;
    if ($id_kontainer <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID Kontainer tidak valid.']);
        exit();
    }

    // Ambil info kontainer
    $qKontainer = "
        SELECT 
            c.id, c.container_number, c.number, c.region_name, c.lunas_at, c.selling_price,
            COALESCE(tw.total_weight, 0) AS total_weight,
            COALESCE(tw.grand_total, 0) AS trx_total,
            COALESCE(exp.fayyfir_expenses, 0) AS fayyfir_expenses,
            COALESCE(supp.supplier_names, '-') AS supplier_names,
            bkt.berat_sampai,
            bkt.susut_kg,
            bkt.tanggal_timbang,
            bkt.catatan AS catatan_timbang,
            u_tb.name AS penimbang_name
        FROM containers c
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) AS total_weight, SUM(grand_total) AS grand_total
            FROM transactions
            GROUP BY container_id
        ) tw ON tw.container_id = c.id
        LEFT JOIN (
            SELECT container_id, SUM(amount) AS fayyfir_expenses
            FROM expenses
            GROUP BY container_id
        ) exp ON exp.container_id = c.id
        LEFT JOIN (
            SELECT t.container_id, GROUP_CONCAT(DISTINCT s.name SEPARATOR ', ') AS supplier_names
            FROM transactions t
            LEFT JOIN suppliers s ON s.id = t.supplier_id
            GROUP BY t.container_id
        ) supp ON supp.container_id = c.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
        LEFT JOIN users u_tb ON u_tb.id = bkt.created_by
        WHERE c.id = ?
    ";
    $stmt = $conn->prepare($qKontainer);
    $stmt->bind_param("i", $id_kontainer);
    $stmt->execute();
    $container = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$container) {
        echo json_encode(['success' => false, 'message' => 'Kontainer tidak ditemukan.']);
        exit();
    }

    // Ambil daftar pengeluaran dari bb_kontainer_pengeluaran
    $qList = "
        SELECT 
            p.id, p.id_kontainer, p.tanggal, p.jenis_pengeluaran, p.nominal, p.catatan, p.created_at,
            u.name AS creator_name
        FROM bb_kontainer_pengeluaran p
        LEFT JOIN users u ON u.id = p.created_by
        WHERE p.id_kontainer = ?
        ORDER BY p.tanggal DESC, p.id DESC
    ";
    $stmt = $conn->prepare($qList);
    $stmt->bind_param("i", $id_kontainer);
    $stmt->execute();
    $resList = $stmt->get_result();
    $items = [];
    $total_pengeluaran = 0;
    while ($row = $resList->fetch_assoc()) {
        $row['nominal'] = (float)$row['nominal'];
        $total_pengeluaran += $row['nominal'];
        $items[] = $row;
    }
    $stmt->close();

    // Kalkulasi HPP
    $weight_kirim = (float)$container['total_weight'];
    $berat_sampai = (isset($container['berat_sampai']) && $container['berat_sampai'] !== null) ? (float)$container['berat_sampai'] : 0;
    $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

    $selling_price = (float)$container['selling_price'];
    $trx_total = (float)$container['trx_total'];
    $fayyfir_exp = (float)$container['fayyfir_expenses'];
    $harga_awal_kg = ($selling_price > 0) ? $selling_price : (($weight_kirim > 0) ? ($trx_total + $fayyfir_exp) / $weight_kirim : 0);
    $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : ($trx_total + $fayyfir_exp);
    $total_modal = $nilai_awal + $total_pengeluaran;
    $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

    $susut_kg = ($berat_sampai > 0) ? round($weight_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($weight_kirim > 0 && $berat_sampai > 0) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;

    echo json_encode([
        'success' => true,
        'container' => [
            'id' => (int)$container['id'],
            'container_number' => $container['container_number'],
            'number' => $container['number'],
            'region_name' => $container['region_name'],
            'supplier_names' => $container['supplier_names'],
            'lunas_at' => $container['lunas_at'],
            'total_weight' => $weight_kirim,
            'berat_kirim' => $weight_kirim,
            'berat_sampai' => $berat_sampai,
            'effective_weight' => $effective_weight,
            'sudah_timbang' => ($berat_sampai > 0),
            'susut_kg' => $susut_kg,
            'persen_susut' => $persen_susut,
            'tanggal_timbang' => $container['tanggal_timbang'],
            'catatan_timbang' => $container['catatan_timbang'],
            'penimbang_name' => $container['penimbang_name'],
            'harga_awal_kg' => round($harga_awal_kg, 2),
            'nilai_awal' => round($nilai_awal, 2),
            'total_pengeluaran_lain' => round($total_pengeluaran, 2),
            'total_modal' => round($total_modal, 2),
            'hpp_efektif' => round($hpp_efektif, 2)
        ],
        'data' => $items,
        'total_pengeluaran' => $total_pengeluaran
    ]);
    exit();
}

// 2. ACTION: GET SINGLE (untuk edit)
if ($action === 'get_single') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $stmt = $conn->prepare("SELECT * FROM bb_kontainer_pengeluaran WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($item) {
        $item['nominal'] = (float)$item['nominal'];
        echo json_encode(['success' => true, 'data' => $item]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Data tidak ditemukan.']);
    }
    exit();
}

// 3. ACTION: SAVE (Tambah / Edit)
if ($action === 'save') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $id_kontainer = isset($_POST['id_kontainer']) ? (int)$_POST['id_kontainer'] : 0;
    $tanggal = trim($_POST['tanggal'] ?? '');
    $jenis_pengeluaran = trim($_POST['jenis_pengeluaran'] ?? '');
    
    // Normalisasi nominal: hilangkan separator titik, ubah koma ke titik
    $raw_nominal = $_POST['nominal'] ?? '0';
    $nominal = (float)str_replace(['.', ','], ['', '.'], (string)$raw_nominal);
    if ($nominal <= 0 && is_numeric($raw_nominal)) {
        $nominal = (float)$raw_nominal;
    }

    $catatan = trim($_POST['catatan'] ?? '');
    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($id_kontainer <= 0) {
        echo json_encode(['success' => false, 'message' => 'Kontainer wajib dipilih.']);
        exit();
    }
    if (empty($tanggal)) {
        echo json_encode(['success' => false, 'message' => 'Tanggal pengeluaran wajib diisi.']);
        exit();
    }
    if (empty($jenis_pengeluaran)) {
        echo json_encode(['success' => false, 'message' => 'Jenis pengeluaran wajib diisi.']);
        exit();
    }
    if ($nominal <= 0) {
        echo json_encode(['success' => false, 'message' => 'Nominal pengeluaran harus lebih besar dari 0.']);
        exit();
    }

    if ($id > 0) {
        // Mode UPDATE
        $stmt = $conn->prepare("
            UPDATE bb_kontainer_pengeluaran 
            SET id_kontainer = ?, tanggal = ?, jenis_pengeluaran = ?, nominal = ?, catatan = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->bind_param("issdsi", $id_kontainer, $tanggal, $jenis_pengeluaran, $nominal, $catatan, $id);
        $ok = $stmt->execute();
        $stmt->close();
        $msg = "Pengeluaran kontainer berhasil diperbarui.";
    } else {
        // Mode INSERT
        $stmt = $conn->prepare("
            INSERT INTO bb_kontainer_pengeluaran (id_kontainer, tanggal, jenis_pengeluaran, nominal, catatan, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("issdsi", $id_kontainer, $tanggal, $jenis_pengeluaran, $nominal, $catatan, $user_id);
        $ok = $stmt->execute();
        $id = $stmt->insert_id;
        $stmt->close();
        $msg = "Pengeluaran kontainer berhasil ditambahkan.";
    }

    if ($ok) {
        // Sinkronkan HPP kontainer
        $calc = syncContainerHPP($conn, $id_kontainer);
        echo json_encode([
            'success' => true,
            'message' => $msg,
            'id' => $id,
            'calc' => $calc
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan data: ' . $conn->error]);
    }
    exit();
}

// 4. ACTION: DELETE
if ($action === 'delete') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID data tidak valid.']);
        exit();
    }

    // Cari id_kontainer terlebih dahulu
    $stmtC = $conn->prepare("SELECT id_kontainer FROM bb_kontainer_pengeluaran WHERE id = ?");
    $stmtC->bind_param("i", $id);
    $stmtC->execute();
    $rowC = $stmtC->get_result()->fetch_assoc();
    $stmtC->close();

    if (!$rowC) {
        echo json_encode(['success' => false, 'message' => 'Data pengeluaran tidak ditemukan.']);
        exit();
    }
    $id_kontainer = (int)$rowC['id_kontainer'];

    // Hapus baris
    $stmtDel = $conn->prepare("DELETE FROM bb_kontainer_pengeluaran WHERE id = ?");
    $stmtDel->bind_param("i", $id);
    $ok = $stmtDel->execute();
    $stmtDel->close();

    if ($ok) {
        $calc = syncContainerHPP($conn, $id_kontainer);
        echo json_encode([
            'success' => true,
            'message' => 'Pengeluaran berhasil dihapus.',
            'calc' => $calc
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menghapus: ' . $conn->error]);
    }
    exit();
}

// 5. ACTION: GET TIMBANG (Ambil data timbang kedatangan)
if ($action === 'get_timbang') {
    $id_kontainer = isset($_GET['id_kontainer']) ? (int)$_GET['id_kontainer'] : 0;
    if ($id_kontainer <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID Kontainer tidak valid.']);
        exit();
    }

    $q = "
        SELECT 
            c.id, c.container_number, c.number, c.region_name,
            COALESCE(tw.total_weight, 0) AS total_weight,
            bkt.id AS timbang_id,
            bkt.tanggal_timbang,
            bkt.berat_sampai,
            bkt.susut_kg,
            bkt.catatan,
            u.name AS penimbang_name
        FROM containers c
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) AS total_weight
            FROM transactions
            GROUP BY container_id
        ) tw ON tw.container_id = c.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
        LEFT JOIN users u ON u.id = bkt.created_by
        WHERE c.id = ?
    ";
    $stmt = $conn->prepare($q);
    $stmt->bind_param("i", $id_kontainer);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$data) {
        echo json_encode(['success' => false, 'message' => 'Kontainer tidak ditemukan.']);
        exit();
    }

    $berat_kirim = (float)$data['total_weight'];
    $berat_sampai = ($data['berat_sampai'] !== null) ? (float)$data['berat_sampai'] : null;
    $sudah_timbang = ($berat_sampai !== null && $berat_sampai > 0);
    $susut_kg = $sudah_timbang ? round($berat_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($berat_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $berat_kirim) * 100, 2) : 0;

    echo json_encode([
        'success' => true,
        'data' => [
            'id_kontainer' => (int)$data['id'],
            'container_number' => $data['container_number'],
            'number' => $data['number'],
            'region_name' => $data['region_name'],
            'berat_kirim' => $berat_kirim,
            'berat_sampai' => $berat_sampai,
            'sudah_timbang' => $sudah_timbang,
            'susut_kg' => $susut_kg,
            'persen_susut' => $persen_susut,
            'tanggal_timbang' => $data['tanggal_timbang'] ?: date('Y-m-d'),
            'catatan' => $data['catatan'] ?: '',
            'penimbang_name' => $data['penimbang_name'] ?: ''
        ]
    ]);
    exit();
}

// 6. ACTION: SAVE TIMBANG (Simpan data timbang kedatangan di gudang)
if ($action === 'save_timbang') {
    $id_kontainer = isset($_POST['id_kontainer']) ? (int)$_POST['id_kontainer'] : 0;
    $tanggal_timbang = trim($_POST['tanggal_timbang'] ?? '');
    
    // Normalisasi berat_sampai: hilangkan separator titik, ubah koma ke titik
    $raw_berat = $_POST['berat_sampai'] ?? '0';
    $berat_sampai = (float)str_replace(['.', ','], ['', '.'], (string)$raw_berat);
    if ($berat_sampai <= 0 && is_numeric($raw_berat)) {
        $berat_sampai = (float)$raw_berat;
    }

    $catatan = trim($_POST['catatan'] ?? '');
    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($id_kontainer <= 0) {
        echo json_encode(['success' => false, 'message' => 'Kontainer wajib dipilih.']);
        exit();
    }
    if (empty($tanggal_timbang)) {
        echo json_encode(['success' => false, 'message' => 'Tanggal penimbangan wajib diisi.']);
        exit();
    }
    if ($berat_sampai <= 0) {
        echo json_encode(['success' => false, 'message' => 'Berat setelah sampai harus lebih besar dari 0.']);
        exit();
    }

    // Ambil berat_kirim dari transactions
    $qKirim = "
        SELECT COALESCE(SUM(weight_kg), 0) AS berat_kirim 
        FROM transactions 
        WHERE container_id = ?
    ";
    $stmtK = $conn->prepare($qKirim);
    $stmtK->bind_param("i", $id_kontainer);
    $stmtK->execute();
    $resK = $stmtK->get_result()->fetch_assoc();
    $stmtK->close();

    $berat_kirim = (float)($resK['berat_kirim'] ?? 0);
    $susut_kg = round($berat_kirim - $berat_sampai, 2);

    // Insert or update bb_kontainer_timbang
    $stmtT = $conn->prepare("
        INSERT INTO bb_kontainer_timbang 
        (id_kontainer, tanggal_timbang, berat_kirim, berat_sampai, susut_kg, catatan, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            tanggal_timbang = VALUES(tanggal_timbang),
            berat_kirim = VALUES(berat_kirim),
            berat_sampai = VALUES(berat_sampai),
            susut_kg = VALUES(susut_kg),
            catatan = VALUES(catatan),
            updated_at = NOW()
    ");
    $stmtT->bind_param("isdddsi", $id_kontainer, $tanggal_timbang, $berat_kirim, $berat_sampai, $susut_kg, $catatan, $user_id);
    $ok = $stmtT->execute();
    $stmtT->close();

    if ($ok) {
        // Sinkronisasi HPP dan berat awal ke bb_pembelian_awal
        $calc = syncContainerHPP($conn, $id_kontainer);
        echo json_encode([
            'success' => true,
            'message' => 'Data penimbangan kedatangan kontainer berhasil disimpan.',
            'calc' => $calc
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan penimbangan: ' . $conn->error]);
    }
    exit();
}

echo json_encode(['success' => false, 'message' => 'Action tidak dikenali.']);
exit();
