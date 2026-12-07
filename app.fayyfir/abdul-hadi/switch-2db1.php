<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require "config.php";

$conn1 = get_conn1();
$conn2 = get_conn2();

$email = null;
if (!empty($_SESSION["email"])) {
    $email = trim((string)$_SESSION["email"]);
} elseif (!empty($_GET["email"])) {
    $email = trim((string)$_GET["email"]);
}

// 1. Ambil data user sumber dari DB2
$sourceUser = null;
if (!empty($_SESSION["user_id"]) && (($_SESSION["db"] ?? "db1") === "db2")) {
    $uid2 = (int)$_SESSION["user_id"];
    $stSrc = $conn2->prepare("SELECT id, name, email, region_name, phone, password, role_id FROM users WHERE id = ? LIMIT 1");
    if ($stSrc) {
        $stSrc->bind_param("i", $uid2);
        $stSrc->execute();
        $sourceUser = $stSrc->get_result()->fetch_assoc();
        $stSrc->close();
    }
}
if (!$sourceUser && $email) {
    $stSrc = $conn2->prepare("SELECT id, name, email, region_name, phone, password, role_id FROM users WHERE email = ? OR (phone != '' AND phone = ?) LIMIT 1");
    if ($stSrc) {
        $stSrc->bind_param("ss", $email, $email);
        $stSrc->execute();
        $sourceUser = $stSrc->get_result()->fetch_assoc();
        $stSrc->close();
    }
}

$lookupEmail = !empty($sourceUser["email"]) ? trim((string)$sourceUser["email"]) : ($email ?? "");
$lookupPhone = !empty($sourceUser["phone"]) ? trim((string)$sourceUser["phone"]) : ($email ?? "");

// 2. Cari user di DB1
$user1 = null;
if ($lookupEmail !== "") {
    $st1 = $conn1->prepare("SELECT id, name, email, phone, region_name, role_id FROM users WHERE email = ? LIMIT 1");
    if ($st1) {
        $st1->bind_param("s", $lookupEmail);
        $st1->execute();
        $user1 = $st1->get_result()->fetch_assoc();
        $st1->close();
    }
}
if (!$user1 && $lookupPhone !== "") {
    $st1 = $conn1->prepare("SELECT id, name, email, phone, region_name, role_id FROM users WHERE phone != '' AND phone = ? LIMIT 1");
    if ($st1) {
        $st1->bind_param("s", $lookupPhone);
        $st1->execute();
        $user1 = $st1->get_result()->fetch_assoc();
        $st1->close();
    }
}

// 3. Auto-sinkronkan user role admin/spv/owner dari DB2 ke DB1 jika belum terdaftar di DB1
if (!$user1 && $sourceUser && in_array((int)$sourceUser["role_id"], [1, 2, 3], true)) {
    $insName = (string)$sourceUser["name"];
    $insEmail = !empty($sourceUser["email"]) ? (string)$sourceUser["email"] : ("user_" . (int)$sourceUser["id"] . "@fayyfir.local");
    $insRegion = $sourceUser["region_name"];
    $insPhone = $sourceUser["phone"];
    $insPass = (string)$sourceUser["password"];
    $insRole = (int)$sourceUser["role_id"];

    $stIns = $conn1->prepare("INSERT INTO users (name, email, region_name, phone, password, role_id) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stIns) {
        $stIns->bind_param("sssssi", $insName, $insEmail, $insRegion, $insPhone, $insPass, $insRole);
        if ($stIns->execute()) {
            $user1 = [
                "id" => (int)$conn1->insert_id,
                "name" => $insName,
                "email" => $insEmail,
                "phone" => $insPhone,
                "region_name" => $insRegion,
                "role_id" => $insRole,
            ];
        }
        $stIns->close();
    }
}

if ($user1) {
    // 4. Matikan session token lama di DB2
    if ($sourceUser) {
        $srcId = (int)$sourceUser["id"];
        $stmtOff = $conn2->prepare("UPDATE users SET is_online = 0, session_token = NULL, token_expiry = NULL WHERE id = ?");
        if ($stmtOff) {
            $stmtOff->bind_param("i", $srcId);
            $stmtOff->execute();
            $stmtOff->close();
        }
    } elseif ($email) {
        $stmtOff = $conn2->prepare("UPDATE users SET is_online = 0, session_token = NULL, token_expiry = NULL WHERE email = ? OR (phone != '' AND phone = ?)");
        if ($stmtOff) {
            $stmtOff->bind_param("ss", $email, $email);
            $stmtOff->execute();
            $stmtOff->close();
        }
    }

    // 5. Buat token baru di DB1
    $token = bin2hex(random_bytes(16));
    $token_expiry = date("Y-m-d H:i:s", time() + (60 * 60));

    $u1Id = (int)$user1["id"];
    $update_stmt = $conn1->prepare("UPDATE users SET session_token = ?, token_expiry = ?, is_online = 1 WHERE id = ?");
    $update_stmt->bind_param("ssi", $token, $token_expiry, $u1Id);
    $update_stmt->execute();
    $update_stmt->close();

    // 6. Reset session lama, isi ulang untuk DB1
    session_unset();

    $_SESSION["db"] = "db1";
    $_SESSION["user_id"] = $u1Id;
    $_SESSION["user_name"] = $user1["name"];
    $_SESSION["email"] = !empty($user1["email"]) ? $user1["email"] : ($user1["phone"] ?? $email);
    $_SESSION["role_id"] = $user1["role_id"];
    $_SESSION["region"] = $user1["region_name"];
    $_SESSION["session_token"] = $token;
    $_SESSION["last_validation"] = time();

    header("Location: ../index");
    exit();
}

// Jika gagal (tidak ada user yang valid)
session_unset();
session_destroy();
header("Location: ../login.php?message=logout_success");
exit();
?>