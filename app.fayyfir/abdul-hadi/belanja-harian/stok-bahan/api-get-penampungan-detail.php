<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . "/../../config.php";
$conn = get_conn2();

header('Content-Type: application/json');

if (!isset($_SESSION["user_id"]) || !isset($_GET['id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$id_penampungan = (int)$_GET['id'];

// Ambil info master penampungan
$stmtPn = $conn->prepare("SELECT id, id_bahan, nama_penampungan, created_at FROM bb_penampungan WHERE id = ?");
$stmtPn->bind_param("i", $id_penampungan);
$stmtPn->execute();
$pnInfo = $stmtPn->get_result()->fetch_assoc();
$stmtPn->close();

if (!$pnInfo) {
    echo json_encode(['success' => false, 'message' => 'Penampungan tidak ditemukan', 'data' => []]);
    exit();
}

$query = "
    SELECT 
        pnd.id as detail_id,
        pnd.id_penampungan,
        pnd.id_penampungan_asal,
        pnd.id_pembelian,
        pnd.berat_masuk,
        pa.sumber_bahan,
        pa.truk_no_plat,
        pa.truk_nama_supir,
        pa.id_kontainer,
        c.container_number,
        c.number as container_number_urut,
        s.nama_supplier,
        pa.kode_batch,
        COALESCE(pa.harga_per_kg, pa.harga_beli_awal, 0) as harga_per_kg,
        (SELECT COALESCE(SUM(pd.berat_masuk), 0) FROM bb_proses_detail pd 
         WHERE pd.id_pembelian = pnd.id_pembelian AND pd.id_penampungan = pnd.id_penampungan 
         AND pd.tahap_ke = 0 AND pd.status != 'batal') as terpakai,
        pn_asal.nama_penampungan as nama_penampungan_asal
    FROM bb_penampungan_detail pnd
    JOIN bb_pembelian_awal pa ON pnd.id_pembelian = pa.id
    LEFT JOIN bb_penampungan pn_asal ON pnd.id_penampungan_asal = pn_asal.id
    LEFT JOIN bb_supplier s ON pa.id_supplier = s.id
    LEFT JOIN containers c ON pa.id_kontainer = c.id
    WHERE pnd.id_penampungan = ?
    ORDER BY pnd.id ASC
";

$stmt = $conn->prepare($query);
$stmt->bind_param("i", $id_penampungan);
$stmt->execute();
$result = $stmt->get_result();

$items = [];
$total_berat = 0;
$total_modal = 0;
$total_terpakai = 0;

while ($row = $result->fetch_assoc()) {
    $berat = (float)$row['berat_masuk'];
    $harga = (float)$row['harga_per_kg'];
    $subtotal = $berat * $harga;
    $total_berat += $berat;
    $total_modal += $subtotal;
    $terpakai = (float)$row['terpakai'];
    $total_terpakai += $terpakai;
    $sisa = max(0, $berat - $terpakai);

    // Format nama sumber in PHP to avoid collation mismatches
    if (!empty($row['id_kontainer'])) {
        $noUrut = !empty($row['container_number_urut']) ? " (#{$row['container_number_urut']})" : "";
        $nama_sumber = "🚢 Kontainer {$row['container_number']}{$noUrut}";
        $kategori = "kontainer";
    } elseif ($row['sumber_bahan'] === 'truk') {
        $plat = !empty($row['truk_no_plat']) ? " ({$row['truk_no_plat']})" : "";
        $nama_sumber = "🚛 Truk{$plat}";
        $kategori = "truk";
    } else {
        $nama_sumber = "🏪 " . (!empty($row['nama_supplier']) ? $row['nama_supplier'] : "Supplier");
        $kategori = "supplier";
    }

    if (!empty($row['nama_penampungan_asal'])) {
        $nama_sumber .= " (dari " . $row['nama_penampungan_asal'] . ")";
    }

    $items[] = [
        'id'             => (int)$row['detail_id'],
        'id_pembelian'   => (int)$row['id_pembelian'],
        'nama_supplier'  => $nama_sumber,
        'kategori'       => $kategori,
        'kode_batch'     => $row['kode_batch'],
        'berat_masuk'    => $berat,
        'harga_per_kg'   => $harga,
        'subtotal_modal' => $subtotal,
        'terpakai'       => $terpakai,
        'sisa'           => $sisa
    ];
}
$stmt->close();

$wac_hpp = ($total_berat > 0) ? round($total_modal / $total_berat, 2) : 0;
$total_sisa = max(0, $total_berat - $total_terpakai);

echo json_encode([
    'success' => true,
    'penampungan' => [
        'id'               => (int)$pnInfo['id'],
        'nama_penampungan' => $pnInfo['nama_penampungan'],
        'created_at'       => $pnInfo['created_at'],
        'total_masuk'      => $total_berat,
        'total_terpakai'   => $total_terpakai,
        'sisa'             => $total_sisa,
        'total_modal'      => $total_modal,
        'wac_hpp'          => $wac_hpp
    ],
    'data' => $items
]);
