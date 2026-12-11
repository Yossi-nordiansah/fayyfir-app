<?php
header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require "../../config.php";

if (!isset($conn2) || !$conn2) {
    if (function_exists('get_conn2')) {
        $conn = get_conn2();
    } else {
        $conn = $conn_active ?? $conn1;
    }
} else {
    $conn = $conn2;
}

if (!$conn || $conn->connect_error) {
    echo json_encode(['success' => false, 'message' => 'Koneksi database gagal']);
    exit();
}

// Cek login
if (!isset($_SESSION["user_id"])) {
    echo json_encode(['success' => false, 'message' => 'Sesi login telah habis. Silakan login kembali.']);
    exit();
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';

if ($action === 'list') {
    $query = "SELECT * FROM bb_packing_fee ORDER BY biaya_per_kg ASC, id ASC";
    $result = $conn->query($query);
    $data = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $data[] = $row;
        }
    }
    echo json_encode(['success' => true, 'data' => $data]);
    exit();
}

if ($action === 'add') {
    $jenis = trim($_POST['jenis_packing'] ?? 'borongan');
    if ($jenis === '') $jenis = 'borongan';
    $nama = trim($_POST['nama_biaya'] ?? '');
    $biaya_raw = $_POST['biaya_per_kg'] ?? '0';
    $clean_biaya = preg_replace('/[^0-9.]/', '', str_replace(',', '.', $biaya_raw));
    $biaya = (float)$clean_biaya;
    $keterangan = trim($_POST['keterangan'] ?? '');

    if ($nama === '') {
        echo json_encode(['success' => false, 'message' => 'Nama biaya borongan tidak boleh kosong']);
        exit();
    }

    if ($biaya < 0) {
        echo json_encode(['success' => false, 'message' => 'Biaya per kg tidak boleh bernilai negatif']);
        exit();
    }

    $stmt = $conn->prepare("INSERT INTO bb_packing_fee (jenis_packing, nama_biaya, biaya_per_kg, keterangan) VALUES (?, ?, ?, ?)");
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Gagal menyiapkan query: ' . $conn->error]);
        exit();
    }
    $stmt->bind_param("ssds", $jenis, $nama, $biaya, $keterangan);
    if ($stmt->execute()) {
        echo json_encode([
            'success' => true,
            'id' => $stmt->insert_id,
            'message' => 'Tarif biaya borongan berhasil ditambahkan'
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan tarif: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

if ($action === 'edit') {
    $id = (int)($_POST['id'] ?? 0);
    $jenis = trim($_POST['jenis_packing'] ?? 'borongan');
    if ($jenis === '') $jenis = 'borongan';
    $nama = trim($_POST['nama_biaya'] ?? '');
    $biaya_raw = $_POST['biaya_per_kg'] ?? '0';
    $clean_biaya = preg_replace('/[^0-9.]/', '', str_replace(',', '.', $biaya_raw));
    $biaya = (float)$clean_biaya;
    $keterangan = trim($_POST['keterangan'] ?? '');

    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID tarif tidak valid']);
        exit();
    }

    if ($nama === '') {
        echo json_encode(['success' => false, 'message' => 'Nama biaya borongan tidak boleh kosong']);
        exit();
    }

    $stmt = $conn->prepare("UPDATE bb_packing_fee SET jenis_packing = ?, nama_biaya = ?, biaya_per_kg = ?, keterangan = ?, updated_at = NOW() WHERE id = ?");
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Gagal menyiapkan query: ' . $conn->error]);
        exit();
    }
    $stmt->bind_param("ssdsi", $jenis, $nama, $biaya, $keterangan, $id);
    if ($stmt->execute()) {
        echo json_encode([
            'success' => true,
            'id' => $id,
            'message' => 'Tarif biaya borongan berhasil diperbarui'
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal mengubah tarif: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID tarif tidak valid']);
        exit();
    }

    $stmt = $conn->prepare("DELETE FROM bb_packing_fee WHERE id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'id' => $id, 'message' => 'Tarif biaya borongan berhasil dihapus']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menghapus tarif: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali']);
