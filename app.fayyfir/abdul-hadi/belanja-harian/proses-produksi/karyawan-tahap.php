<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}

$id_detail = (int)($_GET['id_detail'] ?? $_POST['id_detail'] ?? 0);
$redirect_back = $_GET['redirect_to'] ?? $_POST['redirect_to'] ?? "";

// Manajemen Karyawan sekarang bersatu pada halaman Detail Produksi Harian (detail-harian.php)
if (!empty($redirect_back) && strpos($redirect_back, 'detail-harian.php') !== false) {
    header("Location: " . $redirect_back);
    exit();
}

if ($id_detail > 0) {
    $stmtD = $conn->prepare("SELECT id_pembelian, tanggal_proses, kode_produksi FROM bb_proses_detail WHERE id = ? LIMIT 1");
    $stmtD->bind_param("i", $id_detail);
    $stmtD->execute();
    $stage = $stmtD->get_result()->fetch_assoc();
    if ($stage) {
        $id_pembelian = (int)$stage['id_pembelian'];
        $tanggal = $stage['tanggal_proses'];
        $kode_produksi = $stage['kode_produksi'];
        header("Location: detail-harian.php?id_pembelian=$id_pembelian&tanggal=" . urlencode($tanggal) . (!empty($kode_produksi) ? '&kode_produksi=' . urlencode($kode_produksi) : ''));
        exit();
    }
}

header("Location: index.php");
exit();