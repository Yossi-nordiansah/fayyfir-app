<?php
// helpers.php

/**
 * Format angka
 */
function format_angka($angka, $decimals = 0) {
    return number_format((float)($angka ?? 0), $decimals, ',', '.');
}

/**
 * Format angka ke Rupiah
 */
function format_rupiah($angka) {
    return 'Rp ' . number_format((float)($angka ?? 0), 0, ',', '.');
}

/**
 * Format angka ke persen
 */
function format_persen($angka) {
    return number_format((float)($angka ?? 0), 2, ',', '.') . '%';
}

/**
 * Format tanggal (YYYY-MM-DD) ke DD/MM/YYYY
 */
function format_tanggal($tanggal) {
    if (!$tanggal) return '-';
    $d = new DateTime($tanggal);
    return $d->format('d/m/Y');
}

/**
 * Format angka bersih (tanpa trailing ,00)
 */
if (!function_exists('format_angka_bersih')) {
    function format_angka_bersih($angka, $maxDecimals = 2) {
        $val = (float)($angka ?? 0);
        if (floor($val) == $val) {
            return number_format($val, 0, ',', '.');
        }
        $formatted = number_format($val, $maxDecimals, ',', '.');
        return rtrim(rtrim($formatted, '0'), ',');
    }
}

/**
 * Unformat string angka berformat Indonesia (titik ribuan, koma desimal) ke float SQL
 */
if (!function_exists('unformat_number_sql')) {
    function unformat_number_sql($val) {
        if (is_int($val) || is_float($val)) {
            return (float)$val;
        }
        $str = trim((string)($val ?? '0'));
        if ($str === '') return 0.0;
        // Hapus pemisah ribuan (titik)
        $str = str_replace('.', '', $str);
        // Ganti koma pemisah desimal dengan titik
        $str = str_replace(',', '.', $str);
        return (float)$str;
    }
}

/**
 * Sinkronisasi HPP Efektif kontainer ke bb_pembelian_awal dan bb_proses_detail (Harga Acuan)
 */
if (!function_exists('syncContainerHPP')) {
    function syncContainerHPP($conn, $container_id) {
        $container_id = (int)$container_id;
        if ($container_id <= 0) return null;

        $q = "
            SELECT 
                c.id, c.container_number, c.number, c.selling_price,
                COALESCE(tw.total_weight, 0) AS total_weight,
                COALESCE(tw.grand_total, 0) AS trx_total,
                COALESCE(exp.fayyfir_expenses, 0) AS fayyfir_expenses,
                COALESCE(bkp.total_pengeluaran_lain, 0) AS total_pengeluaran_lain,
                bkt.berat_sampai,
                bkt.susut_kg,
                bkt.tanggal_timbang
            FROM containers c
            LEFT JOIN (
                SELECT container_id, SUM(weight_kg) AS total_weight, SUM(grand_total) AS grand_total
                FROM transactions
                GROUP BY container_id
            ) tw ON tw.container_id = c.id
            LEFT JOIN (
                SELECT container_id, SUM(amount) AS fayyfir_expenses
                FROM expenses
                GROUP BY container_id
            ) exp ON exp.container_id = c.id
            LEFT JOIN (
                SELECT id_kontainer, SUM(nominal) AS total_pengeluaran_lain
                FROM bb_kontainer_pengeluaran
                GROUP BY id_kontainer
            ) bkp ON bkp.id_kontainer = c.id
            LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
            WHERE c.id = ?
        ";
        $stmt = $conn->prepare($q);
        $stmt->bind_param("i", $container_id);
        $stmt->execute();
        $cData = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$cData) return null;

        $weight_kirim = (float)$cData['total_weight'];
        $berat_sampai = (isset($cData['berat_sampai']) && $cData['berat_sampai'] !== null) ? (float)$cData['berat_sampai'] : 0;
        $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

        $selling_price = (float)$cData['selling_price'];
        $trx_total = (float)$cData['trx_total'];
        $fayyfir_exp = (float)$cData['fayyfir_expenses'];
        $pengeluaran_lain = (float)$cData['total_pengeluaran_lain'];

        $harga_awal_kg = ($selling_price > 0) ? $selling_price : (($weight_kirim > 0) ? ($trx_total + $fayyfir_exp) / $weight_kirim : 0);
        $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : ($trx_total + $fayyfir_exp);
        $total_modal = $nilai_awal + $pengeluaran_lain;
        $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

        // 1. Perbarui bb_pembelian_awal jika sudah ada row untuk kontainer ini
        $upd = $conn->prepare("
            UPDATE bb_pembelian_awal 
            SET berat_awal = ?, harga_per_kg = ?, total_modal = ?, updated_at = NOW()
            WHERE id_kontainer = ?
        ");
        $upd->bind_param("dddi", $effective_weight, $hpp_efektif, $total_modal, $container_id);
        $upd->execute();
        $upd->close();

        // 2. Perbarui seluruh batch produksi berjalan (status_batch = 'berjalan') yang menggunakan kontainer ini
        $resBatches = $conn->query("
            SELECT DISTINCT pd.kode_produksi 
            FROM bb_proses_detail pd 
            LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
            WHERE (pd.id_kontainer = $container_id OR pa.id_kontainer = $container_id)
              AND pd.status_batch = 'berjalan'
              AND pd.kode_produksi IS NOT NULL AND pd.kode_produksi != ''
        ");
        if ($resBatches && $resBatches->num_rows > 0) {
            while ($bRow = $resBatches->fetch_assoc()) {
                $kp = $conn->real_escape_string($bRow['kode_produksi']);
                // Hitung ulang WAC / Harga Acuan batch ini
                $qWac = "
                    SELECT 
                        SUM(pd.berat_masuk) AS total_b,
                        SUM(pd.berat_masuk * COALESCE(NULLIF(pa.harga_per_kg, 0), c.selling_price, 0)) AS total_val
                    FROM bb_proses_detail pd
                    JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                    LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
                    WHERE pd.kode_produksi = '$kp' AND pd.tahap_ke = 0 AND pd.status != 'batal'
                ";
                $resW = $conn->query($qWac);
                if ($resW) {
                    $rW = $resW->fetch_assoc();
                    $tb = (float)($rW['total_b'] ?? 0);
                    $tv = (float)($rW['total_val'] ?? 0);
                    $new_batch_hpp = ($tb > 0) ? round($tv / $tb, 2) : round($hpp_efektif, 2);

                    if ($new_batch_hpp > 0) {
                        $conn->query("
                            UPDATE bb_proses_detail 
                            SET hpp_temporary = $new_batch_hpp 
                            WHERE kode_produksi = '$kp' AND status_batch = 'berjalan'
                        ");
                    }
                }
            }
        }

        return [
            'weight_kirim' => $weight_kirim,
            'berat_sampai' => $berat_sampai,
            'effective_weight' => $effective_weight,
            'susut_kg' => ($berat_sampai > 0) ? round($weight_kirim - $berat_sampai, 2) : 0,
            'persen_susut' => ($weight_kirim > 0 && $berat_sampai > 0) ? round((($weight_kirim - $berat_sampai) / $weight_kirim) * 100, 2) : 0,
            'harga_awal_kg' => round($harga_awal_kg, 2),
            'nilai_awal' => round($nilai_awal, 2),
            'total_pengeluaran_lain' => round($pengeluaran_lain, 2),
            'total_modal' => round($total_modal, 2),
            'hpp_efektif' => round($hpp_efektif, 2)
        ];
    }
}

if (!function_exists('syncPembelianHPP')) {
    /**
     * Hitung ulang HPP Efektif dan Berat Efektif untuk pembelian bahan (Truk / Supplier)
     * berdasarkan data timbang kedatangan (bb_pembelian_timbang) dan pengeluaran kedatangan (bb_pembelian_pengeluaran).
     * Memperbarui bb_pembelian_awal serta menyinkronkan HPP acuan batch produksi berjalan.
     *
     * @param mysqli $conn
     * @param int $id_pembelian
     * @return array|null
     */
    function syncPembelianHPP($conn, $id_pembelian) {
        $id_pembelian = (int)$id_pembelian;
        if ($id_pembelian <= 0) return null;

        // Ambil data pembelian, timbang, dan total pengeluaran
        $q = "
            SELECT 
                pa.*,
                COALESCE(bpp.total_pengeluaran_lain, 0) AS total_pengeluaran_lain,
                COALESCE(bpp.jml_pengeluaran, 0) AS jml_pengeluaran,
                bpt.berat_sampai,
                bpt.susut_kg,
                bpt.tanggal_timbang
            FROM bb_pembelian_awal pa
            LEFT JOIN (
                SELECT id_pembelian, SUM(nominal) AS total_pengeluaran_lain, COUNT(*) AS jml_pengeluaran
                FROM bb_pembelian_pengeluaran
                GROUP BY id_pembelian
            ) bpp ON bpp.id_pembelian = pa.id
            LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
            WHERE pa.id = ?
        ";
        $stmt = $conn->prepare($q);
        $stmt->bind_param("i", $id_pembelian);
        $stmt->execute();
        $pData = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$pData) return null;

        $weight_kirim = (float)($pData['berat_nota'] ?? $pData['berat_awal']);
        $berat_sampai = (isset($pData['berat_sampai']) && $pData['berat_sampai'] !== null) ? (float)$pData['berat_sampai'] : 0;
        $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

        $harga_beli_awal = (float)($pData['harga_beli_awal'] ?? $pData['harga_per_kg']);
        $pengeluaran_lain = (float)$pData['total_pengeluaran_lain'];

        $nilai_awal = $weight_kirim * $harga_beli_awal;
        $total_modal = $nilai_awal + $pengeluaran_lain;
        $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_beli_awal;

        // 1. Perbarui bb_pembelian_awal
        $upd = $conn->prepare("
            UPDATE bb_pembelian_awal 
            SET berat_awal = ?, harga_per_kg = ?, total_modal = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $upd->bind_param("dddi", $effective_weight, $hpp_efektif, $total_modal, $id_pembelian);
        $upd->execute();
        $upd->close();

        // 2. Perbarui seluruh batch produksi berjalan (status_batch = 'berjalan') yang menggunakan pembelian ini
        $resBatches = $conn->query("
            SELECT DISTINCT kode_produksi 
            FROM bb_proses_detail 
            WHERE id_pembelian = $id_pembelian
              AND status_batch = 'berjalan'
              AND kode_produksi IS NOT NULL AND kode_produksi != ''
        ");
        if ($resBatches && $resBatches->num_rows > 0) {
            while ($bRow = $resBatches->fetch_assoc()) {
                $kp = $conn->real_escape_string($bRow['kode_produksi']);
                // Hitung ulang WAC / Harga Acuan batch ini
                $qWac = "
                    SELECT 
                        SUM(pd.berat_masuk) AS total_b,
                        SUM(pd.berat_masuk * COALESCE(NULLIF(pa.harga_per_kg, 0), c.selling_price, 0)) AS total_val
                    FROM bb_proses_detail pd
                    JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                    LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
                    WHERE pd.kode_produksi = '$kp' AND pd.tahap_ke = 0 AND pd.status != 'batal'
                ";
                $resW = $conn->query($qWac);
                if ($resW) {
                    $rW = $resW->fetch_assoc();
                    $tb = (float)($rW['total_b'] ?? 0);
                    $tv = (float)($rW['total_val'] ?? 0);
                    $new_batch_hpp = ($tb > 0) ? round($tv / $tb, 2) : round($hpp_efektif, 2);

                    if ($new_batch_hpp > 0) {
                        $conn->query("
                            UPDATE bb_proses_detail 
                            SET hpp_temporary = $new_batch_hpp 
                            WHERE kode_produksi = '$kp' AND status_batch = 'berjalan'
                        ");
                    }
                }
            }
        }

        return [
            'weight_kirim' => $weight_kirim,
            'berat_sampai' => $berat_sampai,
            'effective_weight' => $effective_weight,
            'susut_kg' => ($berat_sampai > 0) ? round($weight_kirim - $berat_sampai, 2) : 0,
            'persen_susut' => ($weight_kirim > 0 && $berat_sampai > 0) ? round((($weight_kirim - $berat_sampai) / $weight_kirim) * 100, 2) : 0,
            'harga_awal_kg' => round($harga_beli_awal, 2),
            'nilai_awal' => round($nilai_awal, 2),
            'total_pengeluaran_lain' => round($pengeluaran_lain, 2),
            'total_modal' => round($total_modal, 2),
            'hpp_efektif' => round($hpp_efektif, 2)
        ];
    }
}
