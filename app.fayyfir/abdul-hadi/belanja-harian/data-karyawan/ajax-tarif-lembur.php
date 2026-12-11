<?php
header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../../config.php";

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

$action = $_POST['action'] ?? $_GET['action'] ?? 'get';

if ($action === 'get') {
    $res = $conn->query("SELECT * FROM bb_tarif_lembur WHERE id = 1 LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $row['tarif_formatted'] = number_format((float)$row['tarif_per_jam'], 0, ',', '.');
        $row['updated_at_formatted'] = date('d M Y H:i', strtotime($row['updated_at']));
        echo json_encode(['success' => true, 'data' => $row]);
    } else {
        // Fallback row jika belum ada
        $conn->query("INSERT INTO bb_tarif_lembur (id, nama_tarif, tarif_per_jam, keterangan) VALUES (1, 'Tarif Lembur Standar', 10000.00, 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi') ON DUPLICATE KEY UPDATE id=id");
        echo json_encode([
            'success' => true,
            'data' => [
                'id' => 1,
                'nama_tarif' => 'Tarif Lembur Standar',
                'tarif_per_jam' => 10000.00,
                'tarif_formatted' => '10.000',
                'keterangan' => 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi',
                'updated_at_formatted' => date('d M Y H:i')
            ]
        ]);
    }
    exit();
}

if ($action === 'save' || $action === 'edit') {
    $tarif_raw = $_POST['tarif_per_jam'] ?? '0';
    $clean_tarif = preg_replace('/[^0-9.]/', '', str_replace(',', '.', str_replace('.', '', $tarif_raw)));
    $tarif = (float)$clean_tarif;
    $keterangan = trim($_POST['keterangan'] ?? 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi');

    if ($tarif < 0) {
        echo json_encode(['success' => false, 'message' => 'Tarif lembur per jam tidak boleh bernilai negatif']);
        exit();
    }

    $stmt = $conn->prepare("UPDATE bb_tarif_lembur SET tarif_per_jam = ?, keterangan = ?, updated_at = NOW() WHERE id = 1");
    $stmt->bind_param("ds", $tarif, $keterangan);

    if ($stmt->execute()) {
        // Catatan: Biaya lembur tidak lagi disinkronkan secara massal ke seluruh karyawan,
        // karena masing-masing karyawan memiliki tarif lembur tersendiri.
        if (isset($conn1) && $conn1 && $conn1 !== $conn) {
            $conn1->query("UPDATE bb_tarif_lembur SET tarif_per_jam = $tarif, keterangan = '" . $conn1->real_escape_string($keterangan) . "' WHERE id = 1");
        }

        echo json_encode([
            'success' => true,
            'message' => 'Tarif lembur berhasil diperbarui menjadi Rp ' . number_format($tarif, 0, ',', '.') . ' / jam',
            'tarif' => $tarif,
            'tarif_formatted' => number_format($tarif, 0, ',', '.'),
            'updated_at_formatted' => date('d M Y H:i')
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal memperbarui tarif lembur: ' . $conn->error]);
    }
    exit();
}

// Tolak aksi hapus secara tegas sesuai instruksi
if ($action === 'delete') {
    echo json_encode(['success' => false, 'message' => 'Tarif lembur terpusat tidak dapat dihapus, hanya dapat diedit']);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenal']);
exit();
