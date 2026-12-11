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

$id = isset($_REQUEST['id']) ? (int)$_REQUEST['id'] : 0;

if ($id <= 0) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'ID karyawan tidak valid.']);
        exit();
    }
    $_SESSION['error'] = 'ID karyawan tidak valid.';
    header("Location: index.php");
    exit();
}

// Ambil info karyawan
$stmtInfo = $conn->prepare("SELECT nama, foto_ktp FROM bb_karyawan WHERE id = ?");
$stmtInfo->bind_param("i", $id);
$stmtInfo->execute();
$karyawan = $stmtInfo->get_result()->fetch_assoc();
$stmtInfo->close();

if (!$karyawan) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Data karyawan tidak ditemukan.']);
        exit();
    }
    $_SESSION['error'] = 'Data karyawan tidak ditemukan.';
    header("Location: index.php");
    exit();
}

// Lakukan soft-delete
$stmt = $conn->prepare("UPDATE bb_karyawan SET deleted_at = NOW() WHERE id = ?");
$stmt->bind_param("i", $id);
$success = $stmt->execute();
$stmt->close();

if ($success) {
    $msg = "Karyawan '" . htmlspecialchars($karyawan['nama']) . "' berhasil dihapus.";
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => $msg]);
        exit();
    }
    $_SESSION['success'] = $msg;
} else {
    $msg = "Gagal menghapus karyawan: " . $conn->error;
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $msg]);
        exit();
    }
    $_SESSION['error'] = $msg;
}

header("Location: index.php");
exit();
