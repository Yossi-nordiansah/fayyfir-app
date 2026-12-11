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
$catatan_closing = trim($_POST['catatan_opname'] ?? '');
$redirect_to = $_POST['redirect_to'] ?? 'index.php';

if (empty($kode_produksi) && $id_pembelian_fallback <= 0) {
    die("Error: Kode produksi tidak ditemukan.");
}

$conn->begin_transaction();
try {
    // Determine target id_pembelian
    $target_id_pembelian = $id_pembelian_fallback;
    if (!empty($kode_produksi) && $target_id_pembelian <= 0) {
        $resPaId = $conn->query("SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "' LIMIT 1");
        if ($resPaId && $r = $resPaId->fetch_assoc()) {
            $target_id_pembelian = (int)$r['id_pembelian'];
        }
    }

    // Check if group level closing or single batch closing
    // Jika ada kode_produksi, closing dilakukan secara spesifik per batch produksi tersebut
    $is_group_closing = false;
    if (empty($kode_produksi) && $target_id_pembelian > 0) {
        $resMethod = $conn->query("SELECT metode_produksi FROM bb_proses_detail WHERE id_pembelian = $target_id_pembelian LIMIT 1");
        if ($resMethod && $rM = $resMethod->fetch_assoc()) {
            if ($rM['metode_produksi'] === 'belum_tertimbang') {
                $is_group_closing = true;
            }
        }
    }

    // ==============================================================
    // AKHIR PRODUKSI & HITUNG HPP BERSIH (GUDANG HABIS)
    // 1. Seluruh sisa bahan di gudang otomatis diserap jadi penyusutan (stok gudang 0 Kg)
    // 2. Residu hanya menanggung modal bahan mentah dasarnya
    // 3. Seluruh beban produksi batch (bahan bersih + upah + overhead) 100% dibebankan ke Produk Utama (Briket)
    // ==============================================================
    $escKp = $conn->real_escape_string($kode_produksi);
    $wherePd = !empty($kode_produksi) ? "pd.kode_produksi = '$escKp'" : "pd.id_pembelian = $target_id_pembelian";
    $whereSimple = !empty($kode_produksi) ? "kode_produksi = '$escKp'" : "id_pembelian = $target_id_pembelian";

    // 1. Ambil Total Bahan Mentah Masuk (Intake) & Total Modal Bahan Baku
    $sqlRaw = "
        SELECT 
            SUM(pd.berat_masuk) as total_raw_intake,
            SUM(pd.berat_masuk * COALESCE(wac.wac_harga, CASE WHEN c.id IS NOT NULL AND c.selling_price > 0 THEN c.selling_price WHEN pd.hpp_temporary > 0 THEN pd.hpp_temporary ELSE pa.harga_per_kg END)) as total_raw_cost
        FROM bb_proses_detail pd
        JOIN bb_pembelian_awal pa ON pd.id_pembelian = pa.id
        LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
        LEFT JOIN (
            SELECT pnd.id_penampungan, SUM(pnd.berat_masuk * pa2.harga_per_kg) / SUM(pnd.berat_masuk) as wac_harga
            FROM bb_penampungan_detail pnd
            JOIN bb_pembelian_awal pa2 ON pa2.id = pnd.id_pembelian
            GROUP BY pnd.id_penampungan
        ) wac ON wac.id_penampungan = pd.id_penampungan
        WHERE $wherePd AND pd.tahap_ke = 0 AND pd.status = 'aktif'
    ";
    $resRaw = $conn->query($sqlRaw);
    $rowRaw = $resRaw ? $resRaw->fetch_assoc() : null;
    $total_raw_intake = (float)($rowRaw['total_raw_intake'] ?? 0);
    $total_raw_cost   = (float)($rowRaw['total_raw_cost'] ?? 0);

    // Fallback jika tahap 0 belum tersimpan atau batch bersumber dari pembelian awal
    if ($total_raw_intake <= 0 && $target_id_pembelian > 0) {
        $resPaFb = $conn->query("
            SELECT pa.berat_awal, COALESCE(c.selling_price, pa.harga_per_kg, 0) as effective_price
            FROM bb_pembelian_awal pa
            LEFT JOIN containers c ON c.id = pa.id_kontainer
            WHERE pa.id = $target_id_pembelian
        ");
        if ($resPaFb && $rFb = $resPaFb->fetch_assoc()) {
            $total_raw_intake = (float)$rFb['berat_awal'];
            $total_raw_cost   = $total_raw_intake * (float)$rFb['effective_price'];
        }
    }

    if ($total_raw_intake <= 0) {
        throw new Exception("Data input mentah awal tidak ditemukan untuk batch ini.");
    }

    $wac_dasar = ($total_raw_intake > 0) ? ($total_raw_cost / $total_raw_intake) : 0.0;

    // 2. Ambil Rekap Output Produk Akhir (Residu vs Produk Utama / Briket)
    $sqlOut = "
        SELECT pf.nama_produk, SUM(pf.jumlah_kg) as total_kg
        FROM bb_produksi_harian_final pf
        WHERE $whereSimple
        GROUP BY pf.nama_produk
    ";
    $resOut = $conn->query($sqlOut);

    $total_residu_kg = 0.0;
    $total_residu_cost = 0.0;
    $total_briket_kg = 0.0;
    $briket_names = [];

    if ($resOut && $resOut->num_rows > 0) {
        while ($rf = $resOut->fetch_assoc()) {
            $pName = trim($rf['nama_produk']);
            $kg = (float)$rf['total_kg'];
            $isRes = (stripos($pName, 'residu') !== false || stripos($pName, 'abu') !== false || stripos($pName, 'sampah') !== false);
            if ($isRes) {
                $total_residu_kg += $kg;
                $total_residu_cost += ($kg * $wac_dasar);
            } else {
                $total_briket_kg += $kg;
                $briket_names[] = $pName;
            }
        }
    }

    // Fallback output jika belum dicatat di tabel final tapi ada di bb_proses_detail tahap akhir
    if ($total_briket_kg <= 0) {
        $sqlMaxStage = "SELECT MAX(tahap_ke) as max_stage FROM bb_proses_detail WHERE $whereSimple AND status = 'aktif'";
        $resMax = $conn->query($sqlMaxStage);
        $max_stage = (int)($resMax ? $resMax->fetch_assoc()['max_stage'] ?? 0 : 0);

        if ($max_stage > 0) {
            $sqlOutPd = "SELECT SUM(berat_keluar) as total_out FROM bb_proses_detail WHERE $whereSimple AND tahap_ke = $max_stage AND status = 'aktif'";
            $resOutPd = $conn->query($sqlOutPd);
            $total_briket_kg = (float)($resOutPd ? $resOutPd->fetch_assoc()['total_out'] ?? 0 : 0);
            $briket_names[] = 'Briket / Produk Utama';
        }
    }

    // 3. Ambil Total Upah Tenaga Kerja Batch Ini
    $sqlUpah = "SELECT COALESCE(SUM(upah_diterima), 0) as total_upah FROM bb_proses_karyawan WHERE $whereSimple";
    $resUpah = $conn->query($sqlUpah);
    $total_upah = (float)($resUpah ? $resUpah->fetch_assoc()['total_upah'] ?? 0 : 0);

    // 4. Ambil Total Pengeluaran Lain / Overhead / Bahan Tambahan Batch Ini
    $sqlOvh = "SELECT COALESCE(SUM(total_biaya), 0) as total_ovh FROM bb_produksi_pengeluaran_lain WHERE $whereSimple";
    $resOvh = $conn->query($sqlOvh);
    $total_overhead = (float)($resOvh ? $resOvh->fetch_assoc()['total_ovh'] ?? 0 : 0);

    // 5. Hitung Beban Produksi Murni Produk Utama (Briket) & HPP Bersih
    // Sisa modal bahan baku setelah dikurangi nilai residu dibebankan 100% ke briket
    $modal_bahan_briket = max(0.0, $total_raw_cost - $total_residu_cost);
    // Seluruh upah dan overhead batch dibebankan hanya pada proses briket
    $total_biaya_briket = $modal_bahan_briket + $total_upah + $total_overhead;
    $hpp_final_briket = ($total_briket_kg > 0) ? round($total_biaya_briket / $total_briket_kg, 2) : 0.0;

    // Hitung total penyusutan aktual (selisih input mentah dengan seluruh hasil fisik yang keluar)
    $penyusutan_final = max(0.0, round($total_raw_intake - $total_briket_kg - $total_residu_kg, 2));

    // 6. Update bb_proses_detail: Tandai status closed, simpan HPP final bersih & susut aktual
    $stmtUpd = $conn->prepare("
        UPDATE bb_proses_detail 
        SET status_batch = 'closed', 
            hpp_final = ?, 
            penyusutan_final = ?, 
            closed_at = NOW()
        WHERE $whereSimple AND status = 'aktif'
    ");
    $stmtUpd->bind_param("dd", $hpp_final_briket, $penyusutan_final);
    $stmtUpd->execute();

    // 7. Update bb_pembelian_awal: Karena gudang habis, status pembelian/sumber bahan terkait diubah jadi selesai_siap_jual (stok 0)
    $conn->query("
        UPDATE bb_pembelian_awal pa
        SET pa.status = 'selesai_siap_jual'
        WHERE pa.id IN (
            SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE $whereSimple
        )
    ");

    $conn->commit();

    $pct_susut = ($total_raw_intake > 0) ? round(($penyusutan_final / $total_raw_intake) * 100, 1) : 0;
    $batch_label = $kode_produksi ?: ("ID #" . $target_id_pembelian);
    $label_produk = !empty($briket_names) ? implode(', ', array_unique($briket_names)) : 'Briket / Produk Utama';

    $_SESSION['success'] = "✅ Akhir Produksi Berhasil! Batch $batch_label telah ditutup & gudang diserap tuntas (Sisa Gudang 0 Kg). HPP Bersih $label_produk: Rp " . number_format($hpp_final_briket, 0, ',', '.') . "/Kg (Total Susut Aktual: " . number_format($penyusutan_final, 0, ',', '.') . " Kg / $pct_susut%).";
    $_SESSION['closing_detail_url'] = "detail-penyusutan.php?id=" . $target_id_pembelian . ($kode_produksi ? "&kode_produksi=" . urlencode($kode_produksi) : "");

} catch (Exception $e) {
    $conn->rollback();
    die("Error saat closing batch: " . $e->getMessage());
}

header("Location: " . $redirect_to);
exit();
