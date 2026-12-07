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

// 1. Ambil data user sumber dari DB1 (prioritas berdasarkan session user_id jika sedang di db1)
$sourceUser = null;
if (!empty($_SESSION["user_id"]) && (($_SESSION["db"] ?? "db1") === "db1")) {
    $uid1 = (int)$_SESSION["user_id"];
    $stSrc = $conn1->prepare("SELECT id, name, email, region_name, phone, password, role_id FROM users WHERE id = ? LIMIT 1");
    if ($stSrc) {
        $stSrc->bind_param("i", $uid1);
        $stSrc->execute();
        $sourceUser = $stSrc->get_result()->fetch_assoc();
        $stSrc->close();
    }
}
if (!$sourceUser && $email) {
    $stSrc = $conn1->prepare("SELECT id, name, email, region_name, phone, password, role_id FROM users WHERE email = ? OR (phone != '' AND phone = ?) LIMIT 1");
    if ($stSrc) {
        $stSrc->bind_param("ss", $email, $email);
        $stSrc->execute();
        $sourceUser = $stSrc->get_result()->fetch_assoc();
        $stSrc->close();
    }
}

$lookupEmail = !empty($sourceUser["email"]) ? trim((string)$sourceUser["email"]) : ($email ?? "");
$lookupPhone = !empty($sourceUser["phone"]) ? trim((string)$sourceUser["phone"]) : ($email ?? "");

// 2. Cari user yang cocok di DB2 (hindari pencocokan phone kosong)
$user2 = null;
if ($lookupEmail !== "") {
    $st2 = $conn2->prepare("SELECT id, name, email, phone, region_name, role_id FROM users WHERE email = ? LIMIT 1");
    if ($st2) {
        $st2->bind_param("s", $lookupEmail);
        $st2->execute();
        $user2 = $st2->get_result()->fetch_assoc();
        $st2->close();
    }
}
if (!$user2 && $lookupPhone !== "") {
    $st2 = $conn2->prepare("SELECT id, name, email, phone, region_name, role_id FROM users WHERE phone != '' AND phone = ? LIMIT 1");
    if ($st2) {
        $st2->bind_param("s", $lookupPhone);
        $st2->execute();
        $user2 = $st2->get_result()->fetch_assoc();
        $st2->close();
    }
}

// 3. Auto-sinkronkan user role admin/spv/owner dari DB1 ke DB2 jika belum terdaftar di DB2
if (!$user2 && $sourceUser && in_array((int)$sourceUser["role_id"], [1, 2, 3], true)) {
    $insName = (string)$sourceUser["name"];
    $insEmail = !empty($sourceUser["email"]) ? (string)$sourceUser["email"] : ("user_" . (int)$sourceUser["id"] . "@fayyfir.local");
    $insRegion = $sourceUser["region_name"];
    $insPhone = $sourceUser["phone"];
    $insPass = (string)$sourceUser["password"];
    $insRole = (int)$sourceUser["role_id"];

    $stIns = $conn2->prepare("INSERT INTO users (name, email, region_name, phone, password, role_id) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stIns) {
        $stIns->bind_param("sssssi", $insName, $insEmail, $insRegion, $insPhone, $insPass, $insRole);
        if ($stIns->execute()) {
            $user2 = [
                "id" => (int)$conn2->insert_id,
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

if ($user2) {
    // 4. Matikan session token lama di DB1
    if ($sourceUser) {
        $srcId = (int)$sourceUser["id"];
        $stmtOff = $conn1->prepare("UPDATE users SET is_online = 0, session_token = NULL, token_expiry = NULL WHERE id = ?");
        if ($stmtOff) {
            $stmtOff->bind_param("i", $srcId);
            $stmtOff->execute();
            $stmtOff->close();
        }
    } elseif ($email) {
        $stmtOff = $conn1->prepare("UPDATE users SET is_online = 0, session_token = NULL, token_expiry = NULL WHERE email = ? OR (phone != '' AND phone = ?)");
        if ($stmtOff) {
            $stmtOff->bind_param("ss", $email, $email);
            $stmtOff->execute();
            $stmtOff->close();
        }
    }

    // 5. Buat token baru di DB2
    $token = bin2hex(random_bytes(16));
    $token_expiry = date("Y-m-d H:i:s", time() + (60 * 60));

    $u2Id = (int)$user2["id"];
    $update_stmt = $conn2->prepare("UPDATE users SET session_token = ?, token_expiry = ?, is_online = 1 WHERE id = ?");
    $update_stmt->bind_param("ssi", $token, $token_expiry, $u2Id);
    $update_stmt->execute();
    $update_stmt->close();

    // 6. Reset session lama, isi ulang untuk DB2
    session_unset();

    $_SESSION["db"] = "db2";
    $_SESSION["user_id"] = $u2Id;
    $_SESSION["user_name"] = $user2["name"];
    $_SESSION["email"] = !empty($user2["email"]) ? $user2["email"] : ($user2["phone"] ?? $email);
    $_SESSION["role_id"] = $user2["role_id"];
    $_SESSION["region"] = $user2["region_name"];
    $_SESSION["session_token"] = $token;
    $_SESSION["last_validation"] = time();

    header("Location: abdul-hadi/index");
    exit();
}

// Jika gagal (tidak ada user yang valid)
session_unset();
session_destroy();
header("Location: login.php?message=logout_success");
exit();
?>