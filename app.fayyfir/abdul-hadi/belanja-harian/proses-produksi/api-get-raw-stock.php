<?php
session_start();
require "../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda

header('Content-Type: application/json');

if (!isset($_SESSION["user_id"]) || !isset($_GET['id_bahan'])) {
    echo json_encode([]);
    exit();
}

$id_bahan = (int)$_GET['id_bahan'];

$satuan     = 'Kg';
$containers = [];
$sources    = [];
$trucks     = [];
$total_stok = 0;

// Ambil info master bahan
$stmtBahan = $conn->prepare("SELECT id, nama_bahan, satuan FROM bb_bahan_master WHERE id = ?");
$stmtBahan->bind_param("i", $id_bahan);
$stmtBahan->execute();
$bahan = $stmtBahan->get_result()->fetch_assoc();

if (!$bahan) {
    echo json_encode([
        'satuan'       => 'Kg',
        'total_stok'   => 0,
        'suppliers'    => [],
        'containers'   => [],
        'trucks'       => [],
        'is_kontainer' => false
    ]);
    exit();
}

$satuan = $bahan['satuan'] ?: 'Kg';
$is_arang = (stripos($bahan['nama_bahan'], 'arang') !== false);
$is_arang_batok = $is_arang;

// ==============================================================
// 1. DATA KONTAINER LUNAS DI FAYYFIR 2 (Jika ada / Bahan Arang)
// ==============================================================
if ($is_arang) {
    $query_kontainer = "
        SELECT 
            c.id, 
            c.container_number, 
            c.number, 
            c.lunas_at,
            c.selling_price,
            COALESCE(t.total_weight, 0) as total_weight,
            COALESCE(t.grand_total, 0) as trx_total,
            COALESCE(e.total_expense, 0) as exp_total,
            (COALESCE(t.grand_total, 0) + COALESCE(e.total_expense, 0)) as total_cost,
            COALESCE(bkp_agg.total_pengeluaran_lain, 0) as total_pengeluaran_lain,
            bkt.berat_sampai,
            COALESCE(pd_used.terpakai, 0) as terpakai
        FROM containers c
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) as total_weight, SUM(grand_total) as grand_total
            FROM transactions
            GROUP BY container_id
        ) t ON t.container_id = c.id
        LEFT JOIN (
            SELECT container_id, SUM(amount) as total_expense
            FROM expenses
            GROUP BY container_id
        ) e ON e.container_id = c.id
        LEFT JOIN (
            SELECT id_kontainer, SUM(nominal) as total_pengeluaran_lain
            FROM bb_kontainer_pengeluaran
            GROUP BY id_kontainer
        ) bkp_agg ON bkp_agg.id_kontainer = c.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
        LEFT JOIN (
            SELECT 
                COALESCE(pd.id_kontainer, pa.id_kontainer) as c_id, 
                SUM(pd.berat_masuk) as terpakai
            FROM bb_proses_detail pd
            LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
            WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
            GROUP BY c_id
        ) pd_used ON pd_used.c_id = c.id
        WHERE c.status = 'lunas'
        ORDER BY c.number ASC
    ";

    $resC = $conn->query($query_kontainer);
    if ($resC) {
        while ($row = $resC->fetch_assoc()) {
            $weight_kirim = (float)$row['total_weight'];
            $berat_sampai = (!empty($row['berat_sampai']) && (float)$row['berat_sampai'] > 0) ? (float)$row['berat_sampai'] : 0;
            $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;
            $sisa = max(0, round($effective_weight - $row['terpakai'], 2));
            if ($sisa <= 0) continue;

            $tgl_lunas = !empty($row['lunas_at']) ? date('d/m/Y', strtotime($row['lunas_at'])) : '-';
            $label = trim($row['container_number']) . ' - ' . $tgl_lunas;

            $selling_price = (float)($row['selling_price'] ?? 0);
            $total_cost = (float)$row['total_cost'];
            $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : $total_cost;
            $total_modal = $nilai_awal + (float)$row['total_pengeluaran_lain'];
            $harga_per_kg = ($effective_weight > 0) ? round($total_modal / $effective_weight, 2) : 0;

            $containers[] = [
                'id'           => (int)$row['id'],
                'kode'         => trim($row['container_number']),
                'number'       => $row['number'],
                'tgl_lunas'    => $tgl_lunas,
                'label'        => $label,
                'total_stok'   => $sisa,
                'selling_price'=> $selling_price,
                'harga_per_kg' => $harga_per_kg
            ];
        }
    }
}

// ==============================================================
// 2. DATA SUPPLIER MANDIRI & PENAMPUNGAN GABUNGAN
// ==============================================================
// 2a. Stok Mandiri (Per Supplier)
$query_mandiri = "
    SELECT 
        pa.id as id_pembelian,
        pa.kode_batch,
        s.id as id_supplier,
        s.nama_supplier,
        pa.berat_awal,
        bm.satuan,
        IFNULL(pd_agg.terpakai_produksi, 0) as terpakai_produksi,
        IFNULL(pnd_agg.terpakai_penampungan, 0) as terpakai_penampungan
    FROM bb_pembelian_awal pa
    JOIN bb_supplier s ON s.id = pa.id_supplier
    JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN (
        SELECT id_pembelian, SUM(berat_masuk) as terpakai_produksi
        FROM bb_proses_detail
        WHERE tahap_ke = 0 AND status != 'batal'
        GROUP BY id_pembelian
    ) pd_agg ON pd_agg.id_pembelian = pa.id
    LEFT JOIN (
        SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
        FROM bb_penampungan_detail
        GROUP BY id_pembelian
    ) pnd_agg ON pnd_agg.id_pembelian = pa.id
    WHERE pa.id_bahan = ? AND (pa.status IS NULL OR pa.status != 'selesai_siap_jual')
    ORDER BY pa.tanggal_pembelian ASC
";

$stmt = $conn->prepare($query_mandiri);
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $stok = max(0, round($row['berat_awal'] - $row['terpakai_produksi'] - $row['terpakai_penampungan'], 2));
    $total_stok += $stok;

    $key = 's' . $row['id_supplier'];
    if (!isset($sources[$key])) {
        $sources[$key] = [
            'id'          => $key,
            'nama'        => $row['nama_supplier'],
            'total_stok'  => 0,
            'is_gabungan' => false
        ];
    }
    $sources[$key]['total_stok'] += $stok;
}

// 2b. Stok Gabungan (Penampungan)
$query_gabungan = "
    SELECT 
        pn.id,
        pn.nama_penampungan,
        bm.satuan,
        IFNULL(pnd_agg.total_masuk, 0) as total_masuk,
        IFNULL(pd_agg.terpakai, 0) as terpakai,
        IFNULL(pnd_agg.total_modal, 0) as total_modal,
        CASE 
            WHEN IFNULL(pnd_agg.total_masuk, 0) > 0 THEN IFNULL(pnd_agg.total_modal, 0) / IFNULL(pnd_agg.total_masuk, 0)
            ELSE 0 
        END as hpp_wac
    FROM bb_penampungan pn
    JOIN bb_bahan_master bm ON bm.id = pn.id_bahan
    LEFT JOIN (
        SELECT 
            pnd.id_penampungan, 
            SUM(pnd.berat_masuk) as total_masuk,
            SUM(pnd.berat_masuk * IFNULL(pa.harga_per_kg, pa.harga_beli_awal)) as total_modal
        FROM bb_penampungan_detail pnd
        LEFT JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
        GROUP BY pnd.id_penampungan
    ) pnd_agg ON pnd_agg.id_penampungan = pn.id
    LEFT JOIN (
        SELECT id_penampungan, SUM(berat_masuk) as terpakai
        FROM bb_proses_detail
        WHERE tahap_ke = 0 AND status != 'batal'
        GROUP BY id_penampungan
    ) pd_agg ON pd_agg.id_penampungan = pn.id
    WHERE pn.id_bahan = ?
    ORDER BY pn.created_at ASC
";
$stmt = $conn->prepare($query_gabungan);
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$res = $stmt->get_result();
$penampungan_list = [];
while ($row = $res->fetch_assoc()) {
    $stok = max(0, round($row['total_masuk'] - $row['terpakai'], 2));
    if ($stok <= 0) continue;
    $total_stok += $stok;

    $key = 'p' . $row['id'];
    $item_pn = [
        'id'          => $key,
        'id_raw'      => (int)$row['id'],
        'nama'        => $row['nama_penampungan'] . ' [GABUNGAN]',
        'nama_murni'  => $row['nama_penampungan'],
        'total_stok'  => $stok,
        'hpp_wac'     => round((float)$row['hpp_wac'], 2),
        'is_gabungan' => true
    ];
    $sources[$key] = $item_pn;
    $penampungan_list[] = $item_pn;
}

$filtered_sources = array_filter(array_values($sources), function($s) {
    return $s['total_stok'] > 0;
});

// ==============================================================
// 3. DATA ARMADA TRUK KEDATANGAN
// ==============================================================
// 3a. Ambil armada truk langsung dari bb_pembelian_awal (sumber_bahan = 'truk')
$query_pa_truk = "
    SELECT 
        pa.id,
        pa.id as id_pembelian,
        COALESCE(NULLIF(TRIM(pa.truk_no_plat), ''), 'Truk') as no_plat,
        COALESCE(NULLIF(TRIM(pa.truk_nama_supir), ''), '-') as nama_supir,
        COALESCE(NULLIF(TRIM(pa.truk_wilayah), ''), '-') as wilayah,
        COALESCE(pa.truk_tanggal_kedatangan, pa.tanggal_pembelian) as tanggal_kedatangan,
        pa.berat_awal as jumlah_tonase,
        pa.harga_per_kg,
        pa.kode_batch,
        (COALESCE(pd_used.terpakai, 0) + COALESCE(pnd_used.terpakai_penampungan, 0)) as terpakai
    FROM bb_pembelian_awal pa
    LEFT JOIN (
        SELECT 
            id_pembelian,
            SUM(berat_masuk) as terpakai
        FROM bb_proses_detail
        WHERE tahap_ke = 0 AND status != 'batal'
        GROUP BY id_pembelian
    ) pd_used ON pd_used.id_pembelian = pa.id
    LEFT JOIN (
        SELECT 
            id_pembelian,
            SUM(berat_masuk) as terpakai_penampungan
        FROM bb_penampungan_detail
        GROUP BY id_pembelian
    ) pnd_used ON pnd_used.id_pembelian = pa.id
    WHERE pa.id_bahan = ? 
      AND pa.sumber_bahan = 'truk'
      AND (pa.status IS NULL OR pa.status != 'selesai_siap_jual')
    ORDER BY pa.tanggal_pembelian DESC, pa.id DESC
";
$stmtT = $conn->prepare($query_pa_truk);
if ($stmtT) {
    $stmtT->bind_param("i", $id_bahan);
    $stmtT->execute();
    $resT = $stmtT->get_result();
    if ($resT) {
        while ($rT = $resT->fetch_assoc()) {
            $sisa = max(0, round((float)$rT['jumlah_tonase'] - (float)$rT['terpakai'], 2));
            if ($sisa <= 0) continue;

            $tgl = !empty($rT['tanggal_kedatangan']) ? date('d/m/Y', strtotime($rT['tanggal_kedatangan'])) : '-';
            $batch_prefix = !empty($rT['id_pembelian']) ? ('[ID Batch: #' . $rT['id_pembelian'] . (!empty($rT['kode_batch']) ? ' • ' . trim($rT['kode_batch']) : '') . '] ') : '';
            $label = $batch_prefix . trim($rT['no_plat']) . ' - ' . trim($rT['nama_supir']) . ' (' . trim($rT['wilayah']) . ') | Tgl: ' . $tgl . ' | Sisa: ' . number_format($sisa, 0, ',', '.') . ' ' . $satuan;

            $trucks[] = [
                'id'                 => (int)$rT['id'],
                'id_pembelian'       => (int)$rT['id_pembelian'],
                'kode_batch'         => trim($rT['kode_batch'] ?? ''),
                'no_plat'            => trim($rT['no_plat']),
                'nama_supir'         => trim($rT['nama_supir']),
                'wilayah'            => trim($rT['wilayah']),
                'tanggal_kedatangan' => $tgl,
                'jumlah_tonase'      => (float)$rT['jumlah_tonase'],
                'sisa_tonase'        => $sisa,
                'harga_per_kg'       => (float)$rT['harga_per_kg'],
                'label'              => $label,
                'is_from_pa'         => true
            ];
            $total_stok += $sisa;
        }
    }
    $stmtT->close();
}

// 3b. Fallback legacy jika ada data di bb_truk
$query_legacy_truk = "
    SELECT 
        t.id,
        t.no_plat,
        t.nama_supir,
        t.wilayah,
        t.tanggal_kedatangan,
        t.jumlah_tonase,
        t.harga_per_kg,
        pa.id as id_pembelian,
        pa.kode_batch,
        COALESCE(pd_used.terpakai, 0) as terpakai
    FROM bb_truk t
    LEFT JOIN bb_pembelian_awal pa ON pa.id_truk = t.id
    LEFT JOIN (
        SELECT 
            COALESCE(pd.id_truk, pa2.id_truk) as t_id,
            SUM(pd.berat_masuk) as terpakai
        FROM bb_proses_detail pd
        LEFT JOIN bb_pembelian_awal pa2 ON pa2.id = pd.id_pembelian
        WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
        GROUP BY t_id
    ) pd_used ON pd_used.t_id = t.id
    WHERE t.id_bahan = ? AND t.status = 'aktif'
    ORDER BY t.tanggal_kedatangan DESC, t.id DESC
";
$stmtLegacyT = $conn->prepare($query_legacy_truk);
if ($stmtLegacyT) {
    $stmtLegacyT->bind_param("i", $id_bahan);
    $stmtLegacyT->execute();
    $resLT = $stmtLegacyT->get_result();
    if ($resLT) {
        while ($rLT = $resLT->fetch_assoc()) {
            $sisa = max(0, round((float)$rLT['jumlah_tonase'] - (float)$rLT['terpakai'], 2));
            if ($sisa <= 0) continue;

            $tgl = !empty($rLT['tanggal_kedatangan']) ? date('d/m/Y', strtotime($rLT['tanggal_kedatangan'])) : '-';
            $batch_prefix = !empty($rLT['id_pembelian']) ? ('[ID Batch: #' . $rLT['id_pembelian'] . (!empty($rLT['kode_batch']) ? ' • ' . trim($rLT['kode_batch']) : '') . '] ') : '';
            $label = $batch_prefix . trim($rLT['no_plat']) . ' - ' . trim($rLT['nama_supir']) . ' (' . trim($rLT['wilayah']) . ') | Tgl: ' . $tgl . ' | Sisa: ' . number_format($sisa, 0, ',', '.') . ' ' . $satuan;

            $trucks[] = [
                'id'                 => (int)$rLT['id'],
                'id_pembelian'       => (int)($rLT['id_pembelian'] ?? 0),
                'kode_batch'         => trim($rLT['kode_batch'] ?? ''),
                'no_plat'            => trim($rLT['no_plat']),
                'nama_supir'         => trim($rLT['nama_supir']),
                'wilayah'            => trim($rLT['wilayah']),
                'tanggal_kedatangan' => $tgl,
                'jumlah_tonase'      => (float)$rLT['jumlah_tonase'],
                'sisa_tonase'        => $sisa,
                'harga_per_kg'       => (float)$rLT['harga_per_kg'],
                'label'              => $label,
                'is_from_pa'         => false
            ];
            $total_stok += $sisa;
        }
    }
    $stmtLegacyT->close();
}

echo json_encode([
    'satuan'         => $satuan,
    'nama_bahan'     => $bahan['nama_bahan'],
    'is_arang'       => $is_arang,
    'is_arang_batok' => $is_arang_batok,
    'is_kontainer'   => (count($containers) > 0),
    'total_stok'     => round($total_stok, 2),
    'containers'     => $containers,
    'suppliers'      => array_values($filtered_sources),
    'penampungan'    => $penampungan_list,
    'trucks'         => $trucks
]);
