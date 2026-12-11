<?php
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

// Cek login
if (!isset($_SESSION["user_id"])) {
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Sesi login telah habis. Silakan login kembali.']);
        exit();
    }
    header("Location: ../../login.php");
    exit();
}

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['is_ajax']);

function respond($success, $message, $data = []) {
    global $isAjax;
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(array_merge(['success' => $success, 'message' => $message], $data));
        exit();
    }
    if ($success) {
        $_SESSION['success'] = $message;
    } else {
        $_SESSION['error'] = $message;
    }
    header("Location: index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Metode request tidak valid.');
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
$nama = trim($_POST['nama'] ?? '');
$no_wa = trim($_POST['no_wa'] ?? '');
$basic = trim($_POST['basic'] ?? 'harian');
if (!in_array($basic, ['harian', 'borongan'])) {
    $basic = 'harian';
}

// Gaji: jika borongan, gaji otomatis 0
$gaji = 0;
if ($basic === 'harian') {
    $gaji_raw = $_POST['gaji'] ?? '0';
    // Hapus titik/koma format ribuan
    $clean_gaji = preg_replace('/[^0-9]/', '', $gaji_raw);
    $gaji = (float)$clean_gaji;
}

// Biaya Lembur per jam: jika basic borongan, lembur otomatis 0
$biaya_lembur = 0;
if ($basic === 'harian') {
    $biaya_lembur_raw = $_POST['biaya_lembur'] ?? '0';
    $clean_lembur = preg_replace('/[^0-9]/', '', $biaya_lembur_raw);
    $biaya_lembur = (float)$clean_lembur;
}

$id_divisi = !empty($_POST['id_divisi']) ? (int)$_POST['id_divisi'] : null;
$status = trim($_POST['status'] ?? 'aktif');
if (!in_array($status, ['aktif', 'non_aktif'])) {
    $status = 'aktif';
}
$id_bahan = !empty($_POST['id_bahan']) ? (int)$_POST['id_bahan'] : null;

if ($nama === '') {
    respond(false, 'Nama karyawan wajib diisi.');
}

// Handle Upload Foto KTP
$foto_ktp_name = null;
$upload_dir = __DIR__ . '/uploads/';

if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

// Ambil foto KTP eksisting jika mode edit
$existing_foto = null;
if ($id > 0) {
    $stmtOld = $conn->prepare("SELECT foto_ktp FROM bb_karyawan WHERE id = ?");
    if ($stmtOld) {
        $stmtOld->bind_param("i", $id);
        $stmtOld->execute();
        $rowOld = $stmtOld->get_result()->fetch_assoc();
        $existing_foto = $rowOld['foto_ktp'] ?? null;
        $foto_ktp_name = $existing_foto;
        $stmtOld->close();
    }
}

if (isset($_FILES['foto_ktp']) && $_FILES['foto_ktp']['error'] === UPLOAD_ERR_OK) {
    $fileTmp = $_FILES['foto_ktp']['tmp_name'];
    $fileName = $_FILES['foto_ktp']['name'];
    $fileSize = $_FILES['foto_ktp']['size'];
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
    if (!in_array($ext, $allowedExts)) {
        respond(false, 'Format file KTP harus berupa JPG, PNG, WEBP, atau PDF.');
    }

    if ($fileSize > 5 * 1024 * 1024) { // 5MB
        respond(false, 'Ukuran foto KTP maksimal 5MB.');
    }

    $newFileName = 'ktp_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $targetPath = $upload_dir . $newFileName;

    if (move_uploaded_file($fileTmp, $targetPath)) {
        // Hapus file lama jika ada
        if (!empty($existing_foto) && file_exists($upload_dir . $existing_foto)) {
            @unlink($upload_dir . $existing_foto);
        }
        $foto_ktp_name = $newFileName;
    } else {
        respond(false, 'Gagal mengunggah foto KTP.');
    }
}

// Simpan ke Database
if ($id > 0) {
    // Mode EDIT
    $sql = "UPDATE bb_karyawan SET 
                nama = ?, 
                no_wa = ?, 
                basic = ?, 
                gaji = ?, 
                biaya_lembur = ?,
                id_divisi = ?, 
                foto_ktp = ?, 
                status = ?, 
                id_bahan = ?, 
                updated_at = NOW() 
            WHERE id = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        respond(false, 'Gagal menyiapkan query: ' . $conn->error);
    }
    $stmt->bind_param("sssddissii", $nama, $no_wa, $basic, $gaji, $biaya_lembur, $id_divisi, $foto_ktp_name, $status, $id_bahan, $id);
    if ($stmt->execute()) {
        respond(true, "Data karyawan '$nama' berhasil diperbarui.", ['id' => $id]);
    } else {
        respond(false, 'Gagal memperbarui data: ' . $conn->error);
    }
    $stmt->close();
} else {
    // Mode TAMBAH BARU
    $sql = "INSERT INTO bb_karyawan 
                (nama, no_wa, basic, gaji, biaya_lembur, id_divisi, foto_ktp, status, id_bahan, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        respond(false, 'Gagal menyiapkan query: ' . $conn->error);
    }
    $stmt->bind_param("sssddissi", $nama, $no_wa, $basic, $gaji, $biaya_lembur, $id_divisi, $foto_ktp_name, $status, $id_bahan);
    if ($stmt->execute()) {
        respond(true, "Karyawan baru '$nama' berhasil ditambahkan.", ['id' => $stmt->insert_id]);
    } else {
        respond(false, 'Gagal menyimpan data karyawan: ' . $conn->error);
    }
    $stmt->close();
}
