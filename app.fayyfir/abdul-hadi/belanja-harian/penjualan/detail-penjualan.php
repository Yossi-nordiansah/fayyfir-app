<?php
session_start();
require "../../config.php";
$conn = $conn2;
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    header("Location: index.php");
    exit();
}
$st = $conn->prepare("SELECT jenis_transaksi FROM bb_penjualan WHERE id = ? LIMIT 1");
$st->bind_param("i", $id);
$st->execute();
$row = $st->get_result()->fetch_assoc();
$st->close();
if (!$row) {
    header("Location: index.php");
    exit();
}
$target = (($row['jenis_transaksi'] ?? 'lokal') === 'export') ? 'penjualan-export.php?id=' : 'penjualan-lokal.php?id=';
header("Location: " . $target . $id);
exit();
