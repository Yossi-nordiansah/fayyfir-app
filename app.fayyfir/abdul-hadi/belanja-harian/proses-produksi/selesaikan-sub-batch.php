<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: index.php");
    exit();
}

$kode_produksi = trim($_POST['kode_produksi'] ?? '');
$id_pembelian_fallback = (int)($_POST['id_pembelian'] ?? 0);
$catatan_selesai = trim($_POST['catatan'] ?? '');
$redirect_to = $_POST['redirect_to'] ?? ('kelola-sub-batch.php?id_pembelian=' . $id_pembelian_fallback);

if (empty($kode_produksi)) {
    die("Error: Kode sub-batch tidak ditemukan.");
}

$conn->begin_transaction();
try {
    // 1. Ambil seluruh log tahapan aktif untuk sub-batch ini
    $sqlSub = "
        SELECT 
            pd.*, 
            pa.id_bahan,
            pa.harga_per_kg as pa_harga_per_kg,
            bm.satuan,
            bm.nama_bahan
        FROM bb_proses_detail pd
        JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
        JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
        WHERE pd.kode_produksi = ? AND pd.status = 'aktif'
        ORDER BY pd.tahap_ke ASC
    ";
    $stmtSub = $conn->prepare($sqlSub);
    $stmtSub->bind_param("s", $kode_produksi);
    $stmtSub->execute();
    $rows = $stmtSub->get_result()->fetch_all(MYSQLI_ASSOC);

    if (empty($rows)) {
        throw new Exception("Data sub-batch '$kode_produksi' tidak ditemukan atau tidak aktif.");
    }

    $id_pembelian   = (int)$rows[0]['id_pembelian'];
    $id_penampungan = $rows[0]['id_penampungan'] ? (int)$rows[0]['id_penampungan'] : null;
    $satuan         = $rows[0]['satuan'] ?? 'Kg';
    $nama_bahan     = $rows[0]['nama_bahan'] ?? '';

    // Cari tahap dengan hasil timbang > 0
    $tahap_timbang_pertama = null;
    $tahap_terakhir = null;

    foreach ($rows as $r) {
        if ((int)$r['tahap_ke'] > 0 && (float)$r['berat_keluar'] > 0) {
            if ($tahap_timbang_pertama === null) {
                $tahap_timbang_pertama = $r;
            }
            $tahap_terakhir = $r;
        }
    }

    if (!$tahap_terakhir) {
        throw new Exception("Sub-batch '$kode_produksi' belum memiliki hasil timbang tahap produksi. Harap input tahap dan hasil timbang terlebih dahulu sebelum menyelesaikan produksi.");
    }

    // 2. Tentukan Berat Bahan Mentah yang Masuk (Raw Intake) dan Hasil Akhir (Final Output)
    // Raw intake diambil dari berat masuk di tahap 1 (atau tahap timbang pertama)
    $raw_intake = (float)($tahap_timbang_pertama['berat_masuk'] > 0 ? $tahap_timbang_pertama['berat_masuk'] : $tahap_timbang_pertama['berat_keluar']);
    $final_output = (float)$tahap_terakhir['berat_keluar'];

    if ($final_output <= 0) {
        throw new Exception("Hasil timbang akhir sub-batch tidak valid ($final_output $satuan).");
    }

    // 3. Tentukan Harga Beli Bahan Baku (Harga / Kg atau WAC dari Penampungan / Kontainer)
    $harga_per_kg = 0.0;
    if (!empty($id_penampungan) && $id_penampungan > 0) {
        $resWac = $conn->query("
            SELECT SUM(pnd.berat_masuk * pa.harga_per_kg) / SUM(pnd.berat_masuk) as wac_harga
            FROM bb_penampungan_detail pnd
            JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
            WHERE pnd.id_penampungan = $id_penampungan
        ");
        if ($resWac && $rW = $resWac->fetch_assoc()) {
            $harga_per_kg = (float)($rW['wac_harga'] ?? 0);
        }
    } else {
        // Cek apakah batch ini bersumber dari kontainer (Arang Batok)
        $stmtCPrice = $conn->prepare("
            SELECT 
                COUNT(DISTINCT COALESCE(pd.id_kontainer, pa.id_kontainer)) as total_kontainer_unik,
                SUM(pd.berat_masuk * COALESCE(c.selling_price, pa.harga_per_kg, 0)) / NULLIF(SUM(pd.berat_masuk), 0) as wac_selling_price,
                MAX(COALESCE(c.selling_price, pa.harga_per_kg, 0)) as single_selling_price
            FROM bb_proses_detail pd
            LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
            LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
            WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0
              AND (pd.id_kontainer IS NOT NULL OR pa.id_kontainer IS NOT NULL)
        ");
        $stmtCPrice->bind_param("s", $kode_sub);
        $stmtCPrice->execute();
        $rCp = $stmtCPrice->get_result()->fetch_assoc();
        if ($rCp && (int)$rCp['total_kontainer_unik'] > 0) {
            $harga_per_kg = ((int)$rCp['total_kontainer_unik'] > 1) 
                ? (float)$rCp['wac_selling_price'] 
                : (float)$rCp['single_selling_price'];
        }

        if ($harga_per_kg <= 0) {
            $harga_per_kg = (float)($rows[0]['pa_harga_per_kg'] ?? 0);
            if ($harga_per_kg <= 0) {
                $harga_per_kg = (float)($rows[0]['hpp_temporary'] ?? 0);
            }
        }
    }

    // 4. Hitung Modal, Penyusutan, dan HPP Final
    $total_raw_cost   = $raw_intake * $harga_per_kg;
    $penyusutan_final = max(0, round($raw_intake - $final_output, 2));
    $hpp_final        = ($final_output > 0) ? round($total_raw_cost / $final_output, 2) : 0;

    // Tambahkan catatan closing pada tahap terakhir jika diinput
    if (!empty($catatan_selesai)) {
        $catatan_gabung = trim(($tahap_terakhir['catatan'] ?? '') . ' [Selesai: ' . $catatan_selesai . ']');
        $stmtCat = $conn->prepare("UPDATE bb_proses_detail SET catatan = ? WHERE id = ?");
        $stmtCat->bind_param("si", $catatan_gabung, $tahap_terakhir['id']);
        $stmtCat->execute();
    }

    // 5. Update seluruh baris sub-batch menjadi closed dan simpan hpp_final
    $stmtClose = $conn->prepare("
        UPDATE bb_proses_detail 
        SET status_batch = 'closed',
            hpp_final = ?,
            penyusutan_final = ?,
            closed_at = NOW()
        WHERE kode_produksi = ? AND status = 'aktif'
    ");
    $stmtClose->bind_param("dds", $hpp_final, $penyusutan_final, $kode_produksi);
    $stmtClose->execute();

    // 6. Cek apakah stok mentah pembelian/penampungan di gudang sudah habis
    // Jika stok mentah sudah habis (berat_awal - total terpakai <= 0), update pa.status = 'selesai_siap_jual'
    if (!empty($id_penampungan) && $id_penampungan > 0) {
        // Cek penampungan
        $conn->query("
            UPDATE bb_pembelian_awal pa
            JOIN bb_penampungan_detail pnd ON pnd.id_pembelian = pa.id
            LEFT JOIN (
                SELECT id_penampungan, SUM(berat_masuk) as terpakai_total
                FROM bb_proses_detail
                WHERE tahap_ke = 0 AND id_penampungan = $id_penampungan AND status != 'batal'
                GROUP BY id_penampungan
            ) pd_agg ON pd_agg.id_penampungan = pnd.id_penampungan
            SET pa.status = 'selesai_siap_jual'
            WHERE pnd.id_penampungan = $id_penampungan
            AND (pnd.berat_masuk - COALESCE(pd_agg.terpakai_total, 0)) <= 0
        ");
    } else {
        $conn->query("
            UPDATE bb_pembelian_awal pa
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) AS terpakai_prod
                FROM bb_proses_detail
                WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
                GROUP BY id_pembelian
            ) pd_agg ON pd_agg.id_pembelian = pa.id
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) AS terpakai_penampungan
                FROM bb_penampungan_detail
                GROUP BY id_pembelian
            ) pnd_agg ON pnd_agg.id_pembelian = pa.id
            SET pa.status = 'selesai_siap_jual'
            WHERE pa.id = $id_pembelian
            AND (pa.berat_awal - COALESCE(pd_agg.terpakai_prod, 0) - COALESCE(pnd_agg.terpakai_penampungan, 0)) <= 0
        ");
    }

    $conn->commit();
    $_SESSION['success'] = "Produksi Sub-Batch <strong>$kode_produksi</strong> berhasil diselesaikan! Hasil Akhir: <strong>" . number_format($final_output, 0, ',', '.') . " $satuan</strong> | HPP Final: <strong>Rp " . number_format($hpp_final, 0, ',', '.') . " / $satuan</strong> | Penyusutan: <strong>" . number_format($penyusutan_final, 0, ',', '.') . " $satuan</strong>.";

} catch (Exception $e) {
    $conn->rollback();
    $_SESSION['error'] = "Gagal menyelesaikan sub-batch: " . $e->getMessage();
}

header("Location: " . $redirect_to);
exit();
