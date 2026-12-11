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

// 1. ACTION: LIST
if ($action === 'list') {
    $id_pembelian = isset($_GET['id_pembelian']) ? (int)$_GET['id_pembelian'] : 0;
    if ($id_pembelian <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID Pembelian tidak valid.']);
        exit();
    }

    // Ambil info pembelian
    $qPembelian = "
        SELECT 
            pa.*,
            bm.nama_bahan,
            bm.satuan,
            s.nama_supplier,
            bpt.id AS timbang_id,
            bpt.berat_sampai,
            bpt.susut_kg,
            bpt.tanggal_timbang,
            bpt.catatan AS catatan_timbang,
            u_tb.name AS penimbang_name,
            COALESCE(pd_agg.terpakai_produksi, 0) AS terpakai_produksi,
            COALESCE(pnd_agg.terpakai_penampungan, 0) AS terpakai_penampungan
        FROM bb_pembelian_awal pa
        LEFT JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
        LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
        LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
        LEFT JOIN users u_tb ON u_tb.id = bpt.created_by
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) AS terpakai_produksi
            FROM bb_proses_detail
            WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
            GROUP BY id_pembelian
        ) pd_agg ON pd_agg.id_pembelian = pa.id
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) AS terpakai_penampungan
            FROM bb_penampungan_detail
            GROUP BY id_pembelian
        ) pnd_agg ON pnd_agg.id_pembelian = pa.id
        WHERE pa.id = ?
    ";
    $stmt = $conn->prepare($qPembelian);
    $stmt->bind_param("i", $id_pembelian);
    $stmt->execute();
    $pembelian = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pembelian) {
        echo json_encode(['success' => false, 'message' => 'Data pembelian tidak ditemukan.']);
        exit();
    }

    // Ambil daftar pengeluaran dari bb_pembelian_pengeluaran
    $qList = "
        SELECT 
            p.id, p.id_pembelian, p.tanggal, p.jenis_pengeluaran, p.nominal, p.catatan, p.created_at,
            u.name AS creator_name
        FROM bb_pembelian_pengeluaran p
        LEFT JOIN users u ON u.id = p.created_by
        WHERE p.id_pembelian = ?
        ORDER BY p.tanggal DESC, p.id DESC
    ";
    $stmt = $conn->prepare($qList);
    $stmt->bind_param("i", $id_pembelian);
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

    // Kalkulasi Metrik & HPP
    $weight_kirim = (float)($pembelian['berat_nota'] ?? $pembelian['berat_awal']);
    $berat_sampai = (isset($pembelian['berat_sampai']) && $pembelian['berat_sampai'] !== null) ? (float)$pembelian['berat_sampai'] : 0;
    $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

    $terpakai = (float)$pembelian['terpakai_produksi'] + (float)$pembelian['terpakai_penampungan'];
    $sisa_stok = max(0, $effective_weight - $terpakai);

    $harga_awal_kg = (float)($pembelian['harga_beli_awal'] ?? $pembelian['harga_per_kg']);
    $nilai_awal = $weight_kirim * $harga_awal_kg;
    $total_modal = $nilai_awal + $total_pengeluaran;
    $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

    $susut_kg = ($berat_sampai > 0) ? round($weight_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($weight_kirim > 0 && $berat_sampai > 0) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;

    // Format identitas sumber
    $sumber_tipe = $pembelian['sumber_bahan'] ?? 'supplier';
    $sumber_label = ($sumber_tipe === 'truk')
        ? ('🚛 Truk: ' . ($pembelian['truk_no_plat'] ?: '-') . (!empty($pembelian['truk_nama_supir']) ? ' (' . $pembelian['truk_nama_supir'] . ')' : ''))
        : ('🏪 Supplier: ' . ($pembelian['nama_supplier'] ?: '-'));

    echo json_encode([
        'success' => true,
        'pembelian' => [
            'id' => (int)$pembelian['id'],
            'kode_batch' => $pembelian['kode_batch'],
            'tanggal_pembelian' => $pembelian['tanggal_pembelian'],
            'nama_bahan' => $pembelian['nama_bahan'],
            'satuan' => $pembelian['satuan'] ?: 'kg',
            'sumber_bahan' => $sumber_tipe,
            'sumber_label' => $sumber_label,
            'nama_supplier' => $pembelian['nama_supplier'],
            'truk_no_plat' => $pembelian['truk_no_plat'],
            'truk_nama_supir' => $pembelian['truk_nama_supir'],
            'truk_wilayah' => $pembelian['truk_wilayah'],
            'berat_kirim' => $weight_kirim,
            'berat_sampai' => $berat_sampai,
            'effective_weight' => $effective_weight,
            'sudah_timbang' => ($berat_sampai > 0),
            'susut_kg' => $susut_kg,
            'persen_susut' => $persen_susut,
            'tanggal_timbang' => $pembelian['tanggal_timbang'],
            'catatan_timbang' => $pembelian['catatan_timbang'],
            'penimbang_name' => $pembelian['penimbang_name'],
            'terpakai' => $terpakai,
            'sisa_stok' => $sisa_stok,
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

// 2. ACTION: GET SINGLE (untuk edit pengeluaran)
if ($action === 'get_single') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    $stmt = $conn->prepare("SELECT * FROM bb_pembelian_pengeluaran WHERE id = ?");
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

// 3. ACTION: SAVE (Tambah / Edit Pengeluaran)
if ($action === 'save') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $id_pembelian = isset($_POST['id_pembelian']) ? (int)$_POST['id_pembelian'] : 0;
    $tanggal = trim($_POST['tanggal'] ?? '');
    $jenis_pengeluaran = trim($_POST['jenis_pengeluaran'] ?? '');

    // Normalisasi nominal
    $raw_nominal = $_POST['nominal'] ?? '0';
    $nominal = (float)str_replace(['.', ','], ['', '.'], (string)$raw_nominal);
    if ($nominal <= 0 && is_numeric($raw_nominal)) {
        $nominal = (float)$raw_nominal;
    }

    $catatan = trim($_POST['catatan'] ?? '');
    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($id_pembelian <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pembelian wajib dipilih.']);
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
            UPDATE bb_pembelian_pengeluaran 
            SET id_pembelian = ?, tanggal = ?, jenis_pengeluaran = ?, nominal = ?, catatan = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->bind_param("issdsi", $id_pembelian, $tanggal, $jenis_pengeluaran, $nominal, $catatan, $id);
        $ok = $stmt->execute();
        $stmt->close();
        $msg = "Pengeluaran pembelian berhasil diperbarui.";
    } else {
        // Mode INSERT
        $stmt = $conn->prepare("
            INSERT INTO bb_pembelian_pengeluaran (id_pembelian, tanggal, jenis_pengeluaran, nominal, catatan, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("issdsi", $id_pembelian, $tanggal, $jenis_pengeluaran, $nominal, $catatan, $user_id);
        $ok = $stmt->execute();
        $id = $stmt->insert_id;
        $stmt->close();
        $msg = "Pengeluaran pembelian berhasil ditambahkan.";
    }

    if ($ok) {
        // Sinkronkan HPP dan update batch berjalan
        $calc = syncPembelianHPP($conn, $id_pembelian);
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

    // Cari id_pembelian terlebih dahulu
    $stmtP = $conn->prepare("SELECT id_pembelian FROM bb_pembelian_pengeluaran WHERE id = ?");
    $stmtP->bind_param("i", $id);
    $stmtP->execute();
    $rowP = $stmtP->get_result()->fetch_assoc();
    $stmtP->close();

    if (!$rowP) {
        echo json_encode(['success' => false, 'message' => 'Data pengeluaran tidak ditemukan.']);
        exit();
    }
    $id_pembelian = (int)$rowP['id_pembelian'];

    // Hapus baris
    $stmtDel = $conn->prepare("DELETE FROM bb_pembelian_pengeluaran WHERE id = ?");
    $stmtDel->bind_param("i", $id);
    $ok = $stmtDel->execute();
    $stmtDel->close();

    if ($ok) {
        $calc = syncPembelianHPP($conn, $id_pembelian);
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

// 5. ACTION: GET TIMBANG
if ($action === 'get_timbang') {
    $id_pembelian = isset($_GET['id_pembelian']) ? (int)$_GET['id_pembelian'] : 0;
    if ($id_pembelian <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID Pembelian tidak valid.']);
        exit();
    }

    $q = "
        SELECT 
            pa.id, pa.kode_batch, pa.tanggal_pembelian, pa.sumber_bahan,
            pa.truk_no_plat, pa.truk_nama_supir, pa.truk_wilayah,
            COALESCE(pa.berat_nota, pa.berat_awal) AS berat_kirim,
            s.nama_supplier,
            bpt.id AS timbang_id,
            bpt.tanggal_timbang,
            bpt.berat_sampai,
            bpt.susut_kg,
            bpt.catatan,
            u.name AS penimbang_name
        FROM bb_pembelian_awal pa
        LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
        LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
        LEFT JOIN users u ON u.id = bpt.created_by
        WHERE pa.id = ?
    ";
    $stmt = $conn->prepare($q);
    $stmt->bind_param("i", $id_pembelian);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$data) {
        echo json_encode(['success' => false, 'message' => 'Data pembelian tidak ditemukan.']);
        exit();
    }

    $berat_kirim = (float)$data['berat_kirim'];
    $berat_sampai = ($data['berat_sampai'] !== null) ? (float)$data['berat_sampai'] : null;
    $sudah_timbang = ($berat_sampai !== null && $berat_sampai > 0);
    $susut_kg = $sudah_timbang ? round($berat_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($berat_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $berat_kirim) * 100, 2) : 0;

    $sumber_tipe = $data['sumber_bahan'] ?? 'supplier';
    $sumber_info = ($sumber_tipe === 'truk')
        ? ('Truk: ' . ($data['truk_no_plat'] ?: '-') . (!empty($data['truk_nama_supir']) ? ' (' . $data['truk_nama_supir'] . ')' : ''))
        : ('Supplier: ' . ($data['nama_supplier'] ?: '-'));

    echo json_encode([
        'success' => true,
        'data' => [
            'id_pembelian' => (int)$data['id'],
            'kode_batch' => $data['kode_batch'],
            'sumber_tipe' => $sumber_tipe,
            'sumber_info' => $sumber_info,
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

// 6. ACTION: SAVE TIMBANG
if ($action === 'save_timbang') {
    $id_pembelian = isset($_POST['id_pembelian']) ? (int)$_POST['id_pembelian'] : 0;
    $tanggal_timbang = trim($_POST['tanggal_timbang'] ?? '');

    // Normalisasi berat_sampai
    $raw_berat = $_POST['berat_sampai'] ?? '0';
    $berat_sampai = (float)str_replace(['.', ','], ['', '.'], (string)$raw_berat);
    if ($berat_sampai <= 0 && is_numeric($raw_berat)) {
        $berat_sampai = (float)$raw_berat;
    }

    $catatan = trim($_POST['catatan'] ?? '');
    $user_id = (int)($_SESSION['user_id'] ?? 0);

    if ($id_pembelian <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pembelian wajib dipilih.']);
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

    // Ambil berat_kirim dari bb_pembelian_awal
    $qKirim = "
        SELECT COALESCE(berat_nota, berat_awal) AS berat_kirim 
        FROM bb_pembelian_awal 
        WHERE id = ?
    ";
    $stmtK = $conn->prepare($qKirim);
    $stmtK->bind_param("i", $id_pembelian);
    $stmtK->execute();
    $resK = $stmtK->get_result()->fetch_assoc();
    $stmtK->close();

    if (!$resK) {
        echo json_encode(['success' => false, 'message' => 'Data pembelian tidak ditemukan.']);
        exit();
    }

    $berat_kirim = (float)($resK['berat_kirim'] ?? 0);
    $susut_kg = round($berat_kirim - $berat_sampai, 2);

    // Insert or update bb_pembelian_timbang
    $stmtT = $conn->prepare("
        INSERT INTO bb_pembelian_timbang 
        (id_pembelian, tanggal_timbang, berat_kirim, berat_sampai, susut_kg, catatan, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            tanggal_timbang = VALUES(tanggal_timbang),
            berat_kirim = VALUES(berat_kirim),
            berat_sampai = VALUES(berat_sampai),
            susut_kg = VALUES(susut_kg),
            catatan = VALUES(catatan),
            updated_at = NOW()
    ");
    $stmtT->bind_param("isdddsi", $id_pembelian, $tanggal_timbang, $berat_kirim, $berat_sampai, $susut_kg, $catatan, $user_id);
    $ok = $stmtT->execute();
    $stmtT->close();

    if ($ok) {
        // Sinkronisasi HPP dan berat awal ke bb_pembelian_awal dan batch produksi
        $calc = syncPembelianHPP($conn, $id_pembelian);
        echo json_encode([
            'success' => true,
            'message' => 'Data penimbangan kedatangan pembelian berhasil disimpan.',
            'calc' => $calc
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan penimbangan: ' . $conn->error]);
    }
    exit();
}

echo json_encode(['success' => false, 'message' => 'Action tidak dikenali.']);
exit();

