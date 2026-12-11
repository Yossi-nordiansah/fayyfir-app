<?php
header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once "../../config.php";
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
$id_bahan = (int)($_POST['id_bahan'] ?? $_GET['id_bahan'] ?? 1);
if ($id_bahan <= 0) $id_bahan = 1;

// 1. LIST TAHAP
if ($action === 'list') {
    $stmt = $conn->prepare("SELECT id, nama_proses, urutan_tahap, resep_default FROM bb_proses_master WHERE id_bahan = ? ORDER BY urutan_tahap ASC, id ASC");
    $stmt->bind_param("i", $id_bahan);
    $stmt->execute();
    $res = $stmt->get_result();
    $list = [];
    while ($r = $res->fetch_assoc()) {
        $decoded = !empty($r['resep_default']) ? json_decode($r['resep_default'], true) : [];
        if (is_array($decoded) && isset($decoded['basis_utama'])) {
            $r['basis_utama'] = (float)$decoded['basis_utama'];
            $r['resep'] = is_array($decoded['items']) ? $decoded['items'] : [];
        } else {
            $r['basis_utama'] = 1000.0;
            $r['resep'] = is_array($decoded) ? $decoded : [];
        }
        $list[] = $r;
    }

    // Jika belum ada tahap di database untuk bahan ini, seed preset HANYA jika bahan memang Arang
    if (empty($list)) {
        $stmtBhn = $conn->prepare("SELECT nama_bahan FROM bb_bahan_master WHERE id = ? LIMIT 1");
        $stmtBhn->bind_param("i", $id_bahan);
        $stmtBhn->execute();
        $rowBhn = $stmtBhn->get_result()->fetch_assoc();
        $namaBhn = strtolower($rowBhn['nama_bahan'] ?? '');

        if (strpos($namaBhn, 'arang') !== false || $id_bahan === 1) {
            $defaultStages = ['Ayak', 'Crusher', 'Mixer', 'Blending', 'Cetak', 'Oven', 'Packing'];
            $u = 1;
            $stmtIns = $conn->prepare("INSERT INTO bb_proses_master (id_bahan, nama_proses, urutan_tahap) VALUES (?, ?, ?)");
            foreach ($defaultStages as $ds) {
                $stmtIns->bind_param("isi", $id_bahan, $ds, $u);
                $stmtIns->execute();
                $list[] = ['id' => $stmtIns->insert_id, 'nama_proses' => $ds, 'urutan_tahap' => $u];
                $u++;
            }
        }
    }

    echo json_encode(['success' => true, 'data' => $list]);
    exit();
}

// 2. CREATE TAHAP
if ($action === 'create') {
    $nama_proses = trim($_POST['nama_proses'] ?? '');
    if (empty($nama_proses)) {
        echo json_encode(['success' => false, 'message' => 'Nama tahap wajib diisi.']);
        exit();
    }

    // Cek duplikasi
    $stmtCek = $conn->prepare("SELECT id FROM bb_proses_master WHERE id_bahan = ? AND LOWER(TRIM(nama_proses)) = LOWER(TRIM(?)) LIMIT 1");
    $stmtCek->bind_param("is", $id_bahan, $nama_proses);
    $stmtCek->execute();
    if ($stmtCek->get_result()->fetch_assoc()) {
        echo json_encode(['success' => false, 'message' => 'Tahap dengan nama tersebut sudah ada.']);
        exit();
    }

    // Ambil next urutan
    $resMax = $conn->query("SELECT COALESCE(MAX(urutan_tahap), 0) + 1 as next_u FROM bb_proses_master WHERE id_bahan = $id_bahan");
    $next_u = $resMax ? (int)$resMax->fetch_assoc()['next_u'] : 1;

    $stmtIns = $conn->prepare("INSERT INTO bb_proses_master (id_bahan, nama_proses, urutan_tahap) VALUES (?, ?, ?)");
    $stmtIns->bind_param("isi", $id_bahan, $nama_proses, $next_u);
    if ($stmtIns->execute()) {
        echo json_encode([
            'success' => true,
            'message' => 'Tahap berhasil ditambahkan.',
            'data' => [
                'id' => $stmtIns->insert_id,
                'nama_proses' => $nama_proses,
                'urutan_tahap' => $next_u
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan tahap: ' . $stmtIns->error]);
    }
    exit();
}

// 3. UPDATE TAHAP
if ($action === 'update') {
    $id = (int)($_POST['id'] ?? 0);
    $nama_proses = trim($_POST['nama_proses'] ?? '');

    if ($id <= 0 || empty($nama_proses)) {
        echo json_encode(['success' => false, 'message' => 'Parameter tidak valid.']);
        exit();
    }

    // Cek duplikasi dengan ID lain
    $stmtCek = $conn->prepare("SELECT id FROM bb_proses_master WHERE id_bahan = ? AND LOWER(TRIM(nama_proses)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
    $stmtCek->bind_param("isi", $id_bahan, $nama_proses, $id);
    $stmtCek->execute();
    if ($stmtCek->get_result()->fetch_assoc()) {
        echo json_encode(['success' => false, 'message' => 'Nama tahap sudah digunakan pada tahap lain.']);
        exit();
    }

    $stmtUpd = $conn->prepare("UPDATE bb_proses_master SET nama_proses = ? WHERE id = ?");
    $stmtUpd->bind_param("si", $nama_proses, $id);
    if ($stmtUpd->execute()) {
        echo json_encode(['success' => true, 'message' => 'Nama tahap berhasil diubah.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal mengubah tahap: ' . $stmtUpd->error]);
    }
    exit();
}

// 4. DELETE TAHAP
if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID tahap tidak valid.']);
        exit();
    }

    // Cek apakah tahap sudah digunakan di aktivitas proses detail
    $stmtCekPd = $conn->prepare("SELECT COUNT(*) as cnt FROM bb_proses_detail WHERE id_proses_master = ?");
    $stmtCekPd->bind_param("i", $id);
    $stmtCekPd->execute();
    $cnt = (int)$stmtCekPd->get_result()->fetch_assoc()['cnt'];
    if ($cnt > 0) {
        echo json_encode(['success' => false, 'message' => "Tahap ini tidak dapat dihapus karena sudah memiliki $cnt catatan aktivitas produksi."]);
        exit();
    }

    $stmtDel = $conn->prepare("DELETE FROM bb_proses_master WHERE id = ?");
    $stmtDel->bind_param("i", $id);
    if ($stmtDel->execute()) {
        echo json_encode(['success' => true, 'message' => 'Tahap berhasil dihapus.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menghapus tahap: ' . $stmtDel->error]);
    }
    exit();
}

// 5. SAVE RESEP BAHAN TAMBAHAN TAHAP
if ($action === 'save_resep') {
    $id_tahap = (int)($_POST['id_tahap'] ?? 0);
    $rawResep = $_POST['resep'] ?? '[]';

    if ($id_tahap <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID tahap tidak valid.']);
        exit();
    }

    $resepArr = is_array($rawResep) ? $rawResep : json_decode($rawResep, true);
    if (!is_array($resepArr)) {
        $resepArr = [];
    }

    $cleanArr = [];
    foreach ($resepArr as $item) {
        $bId = (int)($item['id'] ?? $item['id_bahan_tambahan'] ?? 0);
        $tipe = ($item['tipe'] ?? 'persen') === 'satuan' ? 'satuan' : 'persen';
        $nilai = (float)($item['nilai'] ?? 0);
        if ($bId > 0 && $nilai > 0) {
            $cleanArr[] = [
                'id' => $bId,
                'tipe' => $tipe,
                'nilai' => $nilai
            ];
        }
    }

    $jsonVal = !empty($cleanArr) ? json_encode($cleanArr) : null;
    $stmtUpd = $conn->prepare("UPDATE bb_proses_master SET resep_default = ? WHERE id = ?");
    $stmtUpd->bind_param("si", $jsonVal, $id_tahap);
    if ($stmtUpd->execute()) {
        echo json_encode([
            'success' => true,
            'message' => 'Standar bahan tambahan tahap berhasil disimpan!',
            'data' => [
                'id_tahap' => $id_tahap,
                'resep' => $cleanArr
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan resep: ' . $stmtUpd->error]);
    }
    exit();
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali.']);
