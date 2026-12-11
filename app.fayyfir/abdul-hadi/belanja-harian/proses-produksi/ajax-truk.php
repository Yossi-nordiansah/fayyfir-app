<?php
session_start();
require "../../config.php";
$conn = get_conn2();

header('Content-Type: application/json');

if (!isset($_SESSION["user_id"])) {
    echo json_encode(['success' => false, 'message' => 'Sesi login telah berakhir.']);
    exit();
}

// Helper unformat angka
function parse_clean_float($val) {
    if (is_int($val) || is_float($val)) return (float)$val;
    $str = trim((string)($val ?? '0'));
    if ($str === '') return 0.0;
    $str = str_replace('.', '', $str);
    $str = str_replace(',', '.', $str);
    return (float)$str;
}

$action = $_REQUEST['action'] ?? '';

// ==============================================================
// 1. TAMBAH DATA TRUK BARU
// ==============================================================
if ($action === 'tambah_truk') {
    $no_plat            = strtoupper(trim($_POST['no_plat'] ?? ''));
    $nama_supir         = trim($_POST['nama_supir'] ?? '');
    $wilayah            = trim($_POST['wilayah'] ?? '');
    $tanggal_kedatangan = trim($_POST['tanggal_kedatangan'] ?? date('Y-m-d'));
    $id_bahan           = (int)($_POST['id_bahan'] ?? 0);
    $jumlah_tonase      = parse_clean_float($_POST['jumlah_tonase'] ?? 0);
    $harga_per_kg       = parse_clean_float($_POST['harga_per_kg'] ?? 0);
    $catatan            = trim($_POST['catatan'] ?? '');

    // Validasi
    if (empty($no_plat)) {
        echo json_encode(['success' => false, 'message' => 'Nomor plat truk wajib diisi.']);
        exit();
    }
    if (empty($nama_supir)) {
        echo json_encode(['success' => false, 'message' => 'Nama supir wajib diisi.']);
        exit();
    }
    if (empty($wilayah)) {
        echo json_encode(['success' => false, 'message' => 'Wilayah asal truk wajib diisi.']);
        exit();
    }
    if ($id_bahan <= 0) {
        echo json_encode(['success' => false, 'message' => 'Pilih bahan baku terlebih dahulu.']);
        exit();
    }
    if ($jumlah_tonase <= 0) {
        echo json_encode(['success' => false, 'message' => 'Jumlah tonase harus lebih besar dari 0.']);
        exit();
    }

    $total_nilai = $jumlah_tonase * $harga_per_kg;

    $conn->begin_transaction();
    try {
        // 1. Insert ke bb_truk
        $stmtTruk = $conn->prepare("
            INSERT INTO bb_truk 
            (no_plat, nama_supir, wilayah, tanggal_kedatangan, id_bahan, jumlah_tonase, harga_per_kg, total_nilai, catatan, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif')
        ");
        $stmtTruk->bind_param("ssssiddds", 
            $no_plat, $nama_supir, $wilayah, $tanggal_kedatangan, 
            $id_bahan, $jumlah_tonase, $harga_per_kg, $total_nilai, $catatan
        );
        if (!$stmtTruk->execute()) {
            throw new Exception("Gagal menyimpan data truk: " . $stmtTruk->error);
        }
        $id_truk = $stmtTruk->insert_id;
        $stmtTruk->close();

        // 2. Generate kode batch & insert ke bb_pembelian_awal
        $cleanPlat = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $no_plat));
        $batch_code = "TRK-" . $cleanPlat . "-" . $id_truk;
        $catatan_pa = "Kedatangan Truk " . $no_plat . " (" . $nama_supir . " - " . $wilayah . ")";
        if (!empty($catatan)) {
            $catatan_pa .= " | " . $catatan;
        }

        $stmtPa = $conn->prepare("
            INSERT INTO bb_pembelian_awal 
            (kode_batch, tanggal_pembelian, id_bahan, id_supplier, sumber_bahan, truk_no_plat, truk_nama_supir, truk_wilayah, truk_tanggal_kedatangan, id_kontainer, id_truk, berat_awal, berat_nota, harga_per_kg, harga_beli_awal, total_modal, catatan, status, status_pembayaran, nominal_bayar)
            VALUES (?, ?, ?, NULL, 'truk', ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 'load', 'lunas', ?)
        ");
        $stmtPa->bind_param("ssisssidddddsd",
            $batch_code, $tanggal_kedatangan, $id_bahan, $no_plat, $nama_supir, $wilayah, $tanggal_kedatangan, $id_truk,
            $jumlah_tonase, $jumlah_tonase, $harga_per_kg, $harga_per_kg, $total_nilai, $catatan_pa, $total_nilai
        );
        if (!$stmtPa->execute()) {
            throw new Exception("Gagal mencatat data pembelian truk: " . $stmtPa->error);
        }
        $id_pembelian = $stmtPa->insert_id;
        $stmtPa->close();

        $conn->commit();

        $tglFormatted = !empty($tanggal_kedatangan) ? date('d/m/Y', strtotime($tanggal_kedatangan)) : '-';
        $batch_prefix = !empty($id_pembelian) ? ('[ID Batch: #' . $id_pembelian . (!empty($batch_code) ? ' • ' . $batch_code : '') . '] ') : '';
        $label = $batch_prefix . $no_plat . " - " . $nama_supir . " (" . $wilayah . ") | Tgl: " . $tglFormatted . " | Sisa: " . number_format($jumlah_tonase, 0, ',', '.') . " Kg";

        echo json_encode([
            'success' => true,
            'message' => "Data kedatangan truk $no_plat ($nama_supir) berhasil disimpan!",
            'truck'   => [
                'id'                 => $id_truk,
                'id_pembelian'       => $id_pembelian,
                'kode_batch'         => $batch_code,
                'no_plat'            => $no_plat,
                'nama_supir'         => $nama_supir,
                'wilayah'            => $wilayah,
                'tanggal_kedatangan' => $tglFormatted,
                'jumlah_tonase'      => $jumlah_tonase,
                'sisa_tonase'        => $jumlah_tonase,
                'harga_per_kg'       => $harga_per_kg,
                'label'              => $label
            ]
        ]);
        exit();

    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit();
    }
}

// ==============================================================
// 2. AMBIL DAFTAR TRUK DENGAN SISA TONASE UNTUK ID BAHAN
// ==============================================================
if ($action === 'get_truk_list') {
    $id_bahan = (int)($_GET['id_bahan'] ?? 0);
    if ($id_bahan <= 0) {
        echo json_encode(['success' => true, 'trucks' => []]);
        exit();
    }

    $sql = "
        SELECT 
            t.id,
            t.no_plat,
            t.nama_supir,
            t.wilayah,
            t.tanggal_kedatangan,
            t.id_bahan,
            t.jumlah_tonase,
            t.harga_per_kg,
            pa.id as id_pembelian,
            pa.kode_batch,
            COALESCE(pd_used.terpakai, 0) as terpakai
        FROM bb_truk t
        LEFT JOIN bb_pembelian_awal pa ON pa.id_truk = t.id
        LEFT JOIN (
            SELECT 
                COALESCE(pd.id_truk, pa2.id_truk) as t_id,
                SUM(pd.berat_masuk) as terpakai
            FROM bb_proses_detail pd
            LEFT JOIN bb_pembelian_awal pa2 ON pa2.id = pd.id_pembelian
            WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
            GROUP BY t_id
        ) pd_used ON pd_used.t_id = t.id
        WHERE t.id_bahan = ? AND t.status = 'aktif'
        ORDER BY t.tanggal_kedatangan DESC, t.id DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id_bahan);
    $stmt->execute();
    $res = $stmt->get_result();

    $trucks = [];
    while ($r = $res->fetch_assoc()) {
        $sisa = max(0, round((float)$r['jumlah_tonase'] - (float)$r['terpakai'], 2));
        if ($sisa <= 0) continue;

        $tgl = !empty($r['tanggal_kedatangan']) ? date('d/m/Y', strtotime($r['tanggal_kedatangan'])) : '-';
        $batch_prefix = !empty($r['id_pembelian']) ? ('[ID Batch: #' . $r['id_pembelian'] . (!empty($r['kode_batch']) ? ' • ' . trim($r['kode_batch']) : '') . '] ') : '';
        $label = $batch_prefix . trim($r['no_plat']) . ' - ' . trim($r['nama_supir']) . ' (' . trim($r['wilayah']) . ') | Tgl: ' . $tgl . ' | Sisa: ' . number_format($sisa, 0, ',', '.') . ' Kg';

        $trucks[] = [
            'id'                 => (int)$r['id'],
            'id_pembelian'       => (int)($r['id_pembelian'] ?? 0),
            'kode_batch'         => trim($r['kode_batch'] ?? ''),
            'no_plat'            => trim($r['no_plat']),
            'nama_supir'         => trim($r['nama_supir']),
            'wilayah'            => trim($r['wilayah']),
            'tanggal_kedatangan' => $tgl,
            'jumlah_tonase'      => (float)$r['jumlah_tonase'],
            'sisa_tonase'        => $sisa,
            'harga_per_kg'       => (float)$r['harga_per_kg'],
            'label'              => $label
        ];
    }

    echo json_encode(['success' => true, 'trucks' => $trucks]);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Action tidak dikenali.']);
exit();
