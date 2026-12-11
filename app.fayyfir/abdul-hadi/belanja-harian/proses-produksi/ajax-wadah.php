<?php
header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require "../../config.php";
$conn = get_conn2();

if (!$conn || $conn->connect_error) {
    echo json_encode(['success' => false, 'message' => 'Koneksi database gagal']);
    exit();
}

if (!isset($_SESSION["user_id"])) {
    echo json_encode(['success' => false, 'message' => 'Sesi login telah habis. Silakan login kembali.']);
    exit();
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';

// 1. List Wadah per Kelompok Produksi / Penampungan
if ($action === 'list') {
    $kode_produksi  = trim($_GET['kode_produksi'] ?? '');
    $id_pembelian   = (int)($_GET['id_pembelian'] ?? 0);
    $id_penampungan = (int)($_GET['id_penampungan'] ?? 0);

    if (empty($kode_produksi) && $id_pembelian <= 0 && $id_penampungan <= 0) {
        echo json_encode(['success' => false, 'message' => 'Parameter tidak valid', 'data' => []]);
        exit();
    }

    if (!empty($kode_produksi)) {
        $escKp = $conn->real_escape_string($kode_produksi);
        $conds = ["kode_produksi = '$escKp'"];
        if ($id_penampungan > 0) {
            $conds[] = "(id_penampungan = $id_penampungan AND (kode_produksi IS NULL OR kode_produksi = '' OR kode_produksi = '$escKp'))";
        }
        if ($id_pembelian > 0) {
            $conds[] = "(id_pembelian = $id_pembelian AND (kode_produksi IS NULL OR kode_produksi = '' OR kode_produksi = '$escKp'))";
        }
        $sql = "SELECT * FROM bb_wadah_tahap WHERE (" . implode(" OR ", $conds) . ") ORDER BY id ASC";
        $res = $conn->query($sql);
    } elseif ($id_penampungan > 0) {
        $sql = "SELECT * FROM bb_wadah_tahap WHERE id_penampungan = ? OR id_pembelian IN (SELECT id_pembelian FROM bb_penampungan_detail WHERE id_penampungan = ?) ORDER BY id ASC";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ii", $id_penampungan, $id_penampungan);
        $stmt->execute();
        $res = $stmt->get_result();
    } else {
        $sql = "SELECT * FROM bb_wadah_tahap WHERE id_pembelian = ? ORDER BY id ASC";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $id_pembelian);
        $stmt->execute();
        $res = $stmt->get_result();
    }

    $data = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $data[] = $r;
        }
    }
    echo json_encode(['success' => true, 'data' => $data]);
    exit();
}

// 2. Buat Wadah Baru untuk Tahap Tertentu
if ($action === 'create') {
    $kode_produksi    = trim($_POST['kode_produksi'] ?? '');
    $id_pembelian     = (int)($_POST['id_pembelian'] ?? 0);
    $id_penampungan   = (int)($_POST['id_penampungan'] ?? 0);
    $nama_tahap       = trim($_POST['nama_tahap'] ?? '');
    $nama_wadah       = trim($_POST['nama_wadah'] ?? '');
    $berat_per_karung = (float)($_POST['berat_per_karung'] ?? 1.0);
    $catatan          = trim($_POST['catatan'] ?? '');

    if ($berat_per_karung <= 0) $berat_per_karung = 1.0;

    if (empty($nama_tahap)) {
        echo json_encode(['success' => false, 'message' => 'Nama tahap wajib diisi.']);
        exit();
    }

    if ($id_pembelian <= 0 && empty($kode_produksi) && $id_penampungan <= 0) {
        echo json_encode(['success' => false, 'message' => 'Kelompok produksi tidak valid.']);
        exit();
    }

    // Fallback: jika kode_produksi kosong tapi ada id_pembelian / id_penampungan, coba ambil dari batch aktif
    if (empty($kode_produksi)) {
        if ($id_pembelian > 0) {
            $stmtFnd = $conn->prepare("SELECT kode_produksi FROM bb_proses_detail WHERE id_pembelian = ? AND kode_produksi IS NOT NULL AND kode_produksi != '' ORDER BY id DESC LIMIT 1");
            $stmtFnd->bind_param("i", $id_pembelian);
            $stmtFnd->execute();
            $rFnd = $stmtFnd->get_result()->fetch_assoc();
            if ($rFnd && !empty($rFnd['kode_produksi'])) {
                $kode_produksi = $rFnd['kode_produksi'];
            }
        } elseif ($id_penampungan > 0) {
            $stmtFnd = $conn->prepare("SELECT kode_produksi FROM bb_proses_detail WHERE id_penampungan = ? AND kode_produksi IS NOT NULL AND kode_produksi != '' ORDER BY id DESC LIMIT 1");
            $stmtFnd->bind_param("i", $id_penampungan);
            $stmtFnd->execute();
            $rFnd = $stmtFnd->get_result()->fetch_assoc();
            if ($rFnd && !empty($rFnd['kode_produksi'])) {
                $kode_produksi = $rFnd['kode_produksi'];
            }
        }
    }

    // Default nama wadah jika kosong
    if (empty($nama_wadah)) {
        $nama_wadah = "Wadah " . $nama_tahap;
    }

    // Cek apakah wadah untuk nama_tahap ini sudah ada di kelompok ini
    if (!empty($kode_produksi)) {
        $checkSql = "SELECT id FROM bb_wadah_tahap WHERE (kode_produksi = ? OR (? > 0 AND id_penampungan = ?) OR (? > 0 AND id_pembelian = ?)) AND LOWER(TRIM(nama_tahap)) = LOWER(TRIM(?)) LIMIT 1";
        $stmtChk = $conn->prepare($checkSql);
        $stmtChk->bind_param("siiiis", $kode_produksi, $id_penampungan, $id_penampungan, $id_pembelian, $id_pembelian, $nama_tahap);
    } elseif ($id_penampungan > 0) {
        $checkSql = "SELECT id FROM bb_wadah_tahap WHERE (id_penampungan = ? OR id_pembelian = ?) AND LOWER(TRIM(nama_tahap)) = LOWER(TRIM(?)) LIMIT 1";
        $stmtChk = $conn->prepare($checkSql);
        $stmtChk->bind_param("iis", $id_penampungan, $id_pembelian, $nama_tahap);
    } else {
        $checkSql = "SELECT id FROM bb_wadah_tahap WHERE id_pembelian = ? AND LOWER(TRIM(nama_tahap)) = LOWER(TRIM(?)) LIMIT 1";
        $stmtChk = $conn->prepare($checkSql);
        $stmtChk->bind_param("is", $id_pembelian, $nama_tahap);
    }

    $stmtChk->execute();
    if ($stmtChk->get_result()->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => "Wadah untuk tahap '$nama_tahap' pada kelompok produksi ini sudah ada."]);
        exit();
    }

    $stok_awal_raw = str_replace('.', '', $_POST['stok_awal'] ?? '0');
    $stok_awal     = max(0.0, (float)$stok_awal_raw);
    $total_masuk   = $stok_awal;
    $total_keluar  = 0.0;
    $stok_tersedia = $stok_awal;

    $stmtIns = $conn->prepare("INSERT INTO bb_wadah_tahap (kode_produksi, id_pembelian, id_penampungan, nama_tahap, nama_wadah, berat_per_karung, total_masuk, total_keluar, stok_tersedia, catatan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $id_pen_val = $id_penampungan > 0 ? $id_penampungan : null;
    $stmtIns->bind_param("siissdddds", $kode_produksi, $id_pembelian, $id_pen_val, $nama_tahap, $nama_wadah, $berat_per_karung, $total_masuk, $total_keluar, $stok_tersedia, $catatan);

    if ($stmtIns->execute()) {
        $newWadahId = $stmtIns->insert_id;
        if ($stok_awal > 0) {
            $stmtMut = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'masuk', ?, ?, 'Stok awal wadah baru')");
            $krgAwal = round($stok_awal / $berat_per_karung, 1);
            $stmtMut->bind_param("isdds", $newWadahId, $kode_produksi, $stok_awal, $krgAwal);
            $stmtMut->execute();
        }
        echo json_encode([
            'success' => true,
            'id' => $newWadahId,
            'stok_tersedia' => $stok_tersedia,
            'message' => "Wadah untuk tahap '$nama_tahap' berhasil dibuat."
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal membuat wadah: ' . $conn->error]);
    }
    exit();
}

// 3. Mutasi Riwayat Wadah
if ($action === 'get_mutasi') {
    $id_wadah = (int)($_GET['id_wadah'] ?? 0);
    if ($id_wadah <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID wadah tidak valid', 'data' => []]);
        exit();
    }

    $stmtW = $conn->prepare("SELECT * FROM bb_wadah_tahap WHERE id = ?");
    $stmtW->bind_param("i", $id_wadah);
    $stmtW->execute();
    $wadah = $stmtW->get_result()->fetch_assoc();

    if (!$wadah) {
        echo json_encode(['success' => false, 'message' => 'Wadah tidak ditemukan', 'data' => []]);
        exit();
    }

    $stmtM = $conn->prepare("SELECT * FROM bb_wadah_mutasi WHERE id_wadah = ? ORDER BY id DESC");
    $stmtM->bind_param("i", $id_wadah);
    $stmtM->execute();
    $resM = $stmtM->get_result();
    $mutasi = [];
    while ($rm = $resM->fetch_assoc()) {
        $mutasi[] = $rm;
    }

    echo json_encode([
        'success' => true,
        'wadah'   => $wadah,
        'mutasi'  => $mutasi
    ]);
    exit();
}

// 4. Update / Edit Wadah (Nama, Tahap, Stok, Catatan)
if ($action === 'update') {
    $id_wadah   = (int)($_POST['id_wadah'] ?? 0);
    $nama_tahap = trim($_POST['nama_tahap'] ?? '');
    $nama_wadah = trim($_POST['nama_wadah'] ?? '');
    $catatan    = trim($_POST['catatan'] ?? '');
    $stok_raw   = str_replace('.', '', $_POST['stok_tersedia'] ?? '');

    if ($id_wadah <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID wadah tidak valid']);
        exit();
    }

    if (empty($nama_tahap)) {
        echo json_encode(['success' => false, 'message' => 'Nama tahap wajib diisi']);
        exit();
    }

    if (empty($nama_wadah)) {
        $nama_wadah = "Wadah " . $nama_tahap;
    }

    $stmtCek = $conn->prepare("SELECT * FROM bb_wadah_tahap WHERE id = ?");
    $stmtCek->bind_param("i", $id_wadah);
    $stmtCek->execute();
    $oldWadah = $stmtCek->get_result()->fetch_assoc();

    if (!$oldWadah) {
        echo json_encode(['success' => false, 'message' => 'Wadah tidak ditemukan']);
        exit();
    }

    $kode_produksi_upd = trim($_POST['kode_produksi'] ?? '');
    if (empty($oldWadah['kode_produksi']) && !empty($kode_produksi_upd)) {
        $conn->query("UPDATE bb_wadah_tahap SET kode_produksi = '" . $conn->real_escape_string($kode_produksi_upd) . "' WHERE id = $id_wadah AND (kode_produksi IS NULL OR kode_produksi = '')");
        $oldWadah['kode_produksi'] = $kode_produksi_upd;
    }

    $oldStok = (float)$oldWadah['stok_tersedia'];
    $newStok = ($stok_raw !== '') ? max(0, (float)$stok_raw) : $oldStok;
    $diff = $newStok - $oldStok;

    // Update data wadah
    $stmtUpd = $conn->prepare("UPDATE bb_wadah_tahap SET nama_tahap = ?, nama_wadah = ?, stok_tersedia = ?, total_masuk = GREATEST(0, total_masuk + ?), catatan = ? WHERE id = ?");
    $addMasuk = max(0, $diff);
    $stmtUpd->bind_param("ssddsi", $nama_tahap, $nama_wadah, $newStok, $addMasuk, $catatan, $id_wadah);

    if ($stmtUpd->execute()) {
        if (abs($diff) > 0.001) {
            $selisih = abs($diff);
            $tanda = $diff > 0 ? "+" : "-";
            $ket = "Penyesuaian stok manual (" . $tanda . number_format($selisih, 0, ',', '.') . " Kg, dari " . number_format($oldStok, 0, ',', '.') . " Kg ke " . number_format($newStok, 0, ',', '.') . " Kg)";
            $stmtMut = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'penyesuaian', ?, 0, ?)");
            $stmtMut->bind_param("isds", $id_wadah, $oldWadah['kode_produksi'], $selisih, $ket);
            $stmtMut->execute();
        }

        echo json_encode([
            'success' => true,
            'message' => "Wadah '$nama_wadah' berhasil diperbarui.",
            'stok_tersedia' => $newStok
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal memperbarui wadah: ' . $conn->error]);
    }
    exit();
}

// 5. Hapus Wadah
if ($action === 'delete') {
    $id_wadah = (int)($_POST['id_wadah'] ?? 0);
    if ($id_wadah <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID wadah tidak valid']);
        exit();
    }

    $stmtCheck = $conn->prepare("SELECT * FROM bb_wadah_tahap WHERE id = ?");
    $stmtCheck->bind_param("i", $id_wadah);
    $stmtCheck->execute();
    $w = $stmtCheck->get_result()->fetch_assoc();

    if (!$w) {
        echo json_encode(['success' => false, 'message' => 'Wadah tidak ditemukan']);
        exit();
    }

    // Cek apakah wadah ini sedang digunakan di detail transaksi aktivitas produksi (bb_proses_detail)
    $stmtUsage = $conn->prepare("SELECT COUNT(*) as cnt FROM bb_proses_detail WHERE (id_wadah_asal = ? OR id_wadah_tujuan = ?) AND status = 'aktif'");
    $stmtUsage->bind_param("ii", $id_wadah, $id_wadah);
    $stmtUsage->execute();
    $usage = $stmtUsage->get_result()->fetch_assoc();

    if ($usage && (int)$usage['cnt'] > 0) {
        echo json_encode([
            'success' => false,
            'message' => 'Wadah tidak dapat dihapus karena tercatat dalam ' . $usage['cnt'] . ' transaksi aktivitas produksi aktif. Hapus terlebih dahulu transaksi aktivitas yang menggunakan wadah ini.'
        ]);
        exit();
    }

    $conn->query("DELETE FROM bb_wadah_mutasi WHERE id_wadah = $id_wadah");
    $conn->query("DELETE FROM bb_wadah_tahap WHERE id = $id_wadah");

    echo json_encode(['success' => true, 'message' => "Wadah '" . $w['nama_wadah'] . "' berhasil dihapus"]);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Action tidak dikenali']);
