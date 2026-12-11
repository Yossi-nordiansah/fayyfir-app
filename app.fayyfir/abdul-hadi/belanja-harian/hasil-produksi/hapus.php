<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login.php");
    exit();
}

$id = (int)($_GET["id"] ?? $_POST["id"] ?? 0);
if ($id > 0) {
    $stmt = $conn->prepare("DELETE FROM bb_hasil_produksi WHERE id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
        $_SESSION["success"] = "Data hasil produksi berhasil dihapus.";
    } else {
        $_SESSION["error"] = "Gagal menghapus data: " . $conn->error;
    }
    $stmt->close();
}

header("Location: index.php");
exit();
