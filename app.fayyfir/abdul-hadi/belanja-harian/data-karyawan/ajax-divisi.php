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

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';

if ($action === 'list') {
    $query = "SELECT id, nama_divisi FROM bb_production_division ORDER BY nama_divisi ASC";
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
    $nama = trim($_POST['nama_divisi'] ?? '');
    if ($nama === '') {
        echo json_encode(['success' => false, 'message' => 'Nama divisi tidak boleh kosong']);
        exit();
    }

    // Check if already exists
    $stmt = $conn->prepare("SELECT id, nama_divisi FROM bb_production_division WHERE LOWER(nama_divisi) = LOWER(?) LIMIT 1");
    $stmt->bind_param("s", $nama);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        echo json_encode([
            'success' => true,
            'id' => $row['id'],
            'nama_divisi' => $row['nama_divisi'],
            'already_exists' => true,
            'message' => 'Divisi sudah ada'
        ]);
        exit();
    }
    $stmt->close();

    $stmt = $conn->prepare("INSERT INTO bb_production_division (nama_divisi) VALUES (?)");
    $stmt->bind_param("s", $nama);
    if ($stmt->execute()) {
        $newId = $stmt->insert_id;
        echo json_encode([
            'success' => true,
            'id' => $newId,
            'nama_divisi' => $nama,
            'already_exists' => false,
            'message' => 'Divisi berhasil ditambahkan'
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menambahkan divisi: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

if ($action === 'edit') {
    $id = (int)($_POST['id'] ?? 0);
    $nama = trim($_POST['nama_divisi'] ?? '');
    if ($id <= 0 || $nama === '') {
        echo json_encode(['success' => false, 'message' => 'ID dan nama divisi harus diisi']);
        exit();
    }

    $stmt = $conn->prepare("UPDATE bb_production_division SET nama_divisi = ? WHERE id = ?");
    $stmt->bind_param("si", $nama, $id);
    if ($stmt->execute()) {
        echo json_encode([
            'success' => true,
            'id' => $id,
            'nama_divisi' => $nama,
            'message' => 'Divisi berhasil diperbarui'
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal mengubah divisi: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'ID divisi tidak valid']);
        exit();
    }

    // Check if in use by karyawan
    $check = $conn->prepare("SELECT COUNT(*) FROM bb_karyawan WHERE id_divisi = ? AND deleted_at IS NULL");
    if ($check) {
        $check->bind_param("i", $id);
        $check->execute();
        $inUse = $check->get_result()->fetch_row()[0];
        $check->close();
        if ($inUse > 0) {
            echo json_encode([
                'success' => false,
                'message' => "Divisi tidak dapat dihapus karena digunakan oleh $inUse karyawan."
            ]);
            exit();
        }
    }

    $stmt = $conn->prepare("DELETE FROM bb_production_division WHERE id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'id' => $id, 'message' => 'Divisi berhasil dihapus']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Gagal menghapus divisi: ' . $conn->error]);
    }
    $stmt->close();
    exit();
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali']);
