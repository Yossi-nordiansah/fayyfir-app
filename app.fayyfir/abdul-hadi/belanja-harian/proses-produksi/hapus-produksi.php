<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: index.php");
    exit();
}

$kode_produksi = trim($_POST['kode_produksi'] ?? '');
$id_pembelian  = (int)($_POST['id_pembelian'] ?? 0);
$id_penampungan = (int)($_POST['id_penampungan'] ?? 0);
$redirect_to   = $_POST['redirect_to'] ?? 'index.php';

if (empty($kode_produksi) && $id_pembelian <= 0 && $id_penampungan <= 0) {
    $_SESSION['error'] = "Parameter proses produksi tidak valid.";
    header("Location: " . $redirect_to);
    exit();
}

$conn->begin_transaction();

try {
    // 1. Kumpulkan semua proses detail yang terkait dengan batch ini
    $whereParts = [];
    if (!empty($kode_produksi)) {
        $whereParts[] = "pd.kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "'";
    }
    if ($id_pembelian > 0 && empty($kode_produksi)) {
        $whereParts[] = "pd.id_pembelian = $id_pembelian";
    }
    if ($id_penampungan > 0 && empty($kode_produksi)) {
        $whereParts[] = "pd.id_penampungan = $id_penampungan";
    }
    $whereSql = implode(' OR ', $whereParts);

    $sqlFind = "SELECT pd.* FROM bb_proses_detail pd WHERE $whereSql";
    $resFind = $conn->query($sqlFind);

    $details = [];
    $detailIds = [];
    $pembelianIds = [];
    $penampunganIds = [];
    $kodeProduksiList = [];

    if ($resFind) {
        while ($r = $resFind->fetch_assoc()) {
            $details[] = $r;
            $detailIds[] = (int)$r['id'];
            if (!empty($r['id_pembelian'])) $pembelianIds[(int)$r['id_pembelian']] = true;
            if (!empty($r['id_penampungan'])) $penampunganIds[(int)$r['id_penampungan']] = true;
            if (!empty($r['kode_produksi'])) $kodeProduksiList[$r['kode_produksi']] = true;
        }
    }

    if (empty($details)) {
        throw new Exception("Data proses produksi tidak ditemukan.");
    }

    // 2. Rollback WIP Wadah (bb_wadah_tahap & bb_wadah_mutasi) serta Produk Jadi
    foreach ($details as $d) {
        $id_w_asal   = (int)($d['id_wadah_asal'] ?? 0);
        $b_masuk     = (float)($d['berat_masuk'] ?? 0);

        // Jika pernah mengambil dari wadah asal, kembalikan stok wadah asal
        if ($id_w_asal > 0 && $b_masuk > 0) {
            $conn->query("
                UPDATE bb_wadah_tahap 
                SET stok_tersedia = stok_tersedia + $b_masuk, 
                    total_keluar = GREATEST(0, total_keluar - $b_masuk) 
                WHERE id = $id_w_asal
            ");
        }
    }

    // Rollback output wadah tujuan dan produk hasil akhir dari bb_proses_detail_output (atau fallback legacy)
    if (!empty($detailIds)) {
        $inDetailIds = implode(',', $detailIds);
        $resPdoAll = $conn->query("SELECT * FROM bb_proses_detail_output WHERE id_proses_detail IN ($inDetailIds)");
        if ($resPdoAll && $resPdoAll->num_rows > 0) {
            while ($pdo = $resPdoAll->fetch_assoc()) {
                $obk = (float)$pdo['berat_keluar'];
                if ($obk <= 0) continue;
                if ($pdo['tipe_tujuan'] === 'wadah' && !empty($pdo['id_wadah_tujuan'])) {
                    $owId = (int)$pdo['id_wadah_tujuan'];
                    $conn->query("UPDATE bb_wadah_tahap SET stok_tersedia = GREATEST(0, stok_tersedia - $obk), total_masuk = GREATEST(0, total_masuk - $obk) WHERE id = $owId");
                } elseif ($pdo['tipe_tujuan'] === 'produk' && !empty($pdo['id_hasil_produksi'])) {
                    $ohpId = (int)$pdo['id_hasil_produksi'];
                    $conn->query("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - $obk) WHERE id = $ohpId");
                }
            }
        } else {
            // Fallback legacy
            foreach ($details as $d) {
                $id_w_tujuan = (int)($d['id_wadah_tujuan'] ?? 0);
                $b_keluar    = (float)($d['berat_keluar'] ?? 0);
                $id_hp       = (int)($d['id_hasil_produksi'] ?? 0);

                if ($id_w_tujuan > 0 && $b_keluar > 0) {
                    $conn->query("UPDATE bb_wadah_tahap SET stok_tersedia = GREATEST(0, stok_tersedia - $b_keluar), total_masuk = GREATEST(0, total_masuk - $b_keluar) WHERE id = $id_w_tujuan");
                }
                if ($id_hp > 0 && $b_keluar > 0) {
                    $conn->query("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - $b_keluar) WHERE id = $id_hp");
                }
            }
        }
        $conn->query("DELETE FROM bb_proses_detail_output WHERE id_proses_detail IN ($inDetailIds)");
    }

    // Hapus mutasi wadah dan hasil final yang terikat dengan aktivitas ini
    if (!empty($detailIds)) {
        $inDetailIds = implode(',', $detailIds);
        $conn->query("DELETE FROM bb_wadah_mutasi WHERE id_proses_detail IN ($inDetailIds)");
        $conn->query("DELETE FROM bb_produksi_harian_final WHERE id_proses_detail IN ($inDetailIds)");
    }
    foreach (array_keys($kodeProduksiList) as $kp) {
        $escKp = $conn->real_escape_string($kp);
        $conn->query("DELETE FROM bb_wadah_mutasi WHERE kode_produksi = '$escKp'");
        $conn->query("DELETE FROM bb_wadah_tahap WHERE kode_produksi = '$escKp' AND stok_tersedia <= 0");
    }

    // 3. Rollback Bahan Tambahan (bb_bahan_tambahan & bb_produksi_pengeluaran_lain)
    $pplWhere = [];
    if (!empty($detailIds)) {
        $pplWhere[] = "id_proses_detail IN (" . implode(',', $detailIds) . ")";
    }
    foreach (array_keys($kodeProduksiList) as $kp) {
        $pplWhere[] = "kode_produksi = '" . $conn->real_escape_string($kp) . "'";
    }
    if (!empty($pplWhere)) {
        $sqlPplWhere = implode(' OR ', $pplWhere);
        $resBt = $conn->query("
            SELECT id_bahan_tambahan, jumlah 
            FROM bb_produksi_pengeluaran_lain 
            WHERE ($sqlPplWhere) AND jenis_pengeluaran = 'bahan_tambahan'
        ");
        if ($resBt) {
            while ($rBt = $resBt->fetch_assoc()) {
                $btId = (int)$rBt['id_bahan_tambahan'];
                $jml  = (float)$rBt['jumlah'];
                if ($btId > 0 && $jml > 0) {
                    $conn->query("UPDATE bb_bahan_tambahan SET jumlah_berat = jumlah_berat + $jml WHERE id = $btId");
                }
            }
        }
        $conn->query("DELETE FROM bb_produksi_pengeluaran_lain WHERE ($sqlPplWhere)");
    }

    // 4. Hapus data penugasan tenaga kerja / karyawan (bb_proses_karyawan)
    if (!empty($detailIds)) {
        $conn->query("DELETE FROM bb_proses_karyawan WHERE id_proses_detail IN (" . implode(',', $detailIds) . ")");
    }
    foreach (array_keys($kodeProduksiList) as $kp) {
        $escKp = $conn->real_escape_string($kp);
        $conn->query("DELETE FROM bb_proses_karyawan WHERE kode_produksi = '$escKp'");
    }

    // 5. HAPUS seluruh catatan produksi (bb_proses_detail)
    // Menghapus baris ini secara otomatis mengembalikan stok terpakai (terpakai_produksi)
    // pada gudang/supplier, kontainer, truk, dan penampungan ke 0 (stok kembali penuh).
    if (!empty($detailIds)) {
        $conn->query("DELETE FROM bb_proses_detail WHERE id IN (" . implode(',', $detailIds) . ")");
    } else {
        $conn->query("DELETE FROM bb_proses_detail WHERE $whereSql");
    }

    // 6. Kembalikan status bb_pembelian_awal ke status awal (bukan 'proses')
    foreach (array_keys($pembelianIds) as $idP) {
        $resCekPa = $conn->query("SELECT COUNT(*) as cnt FROM bb_proses_detail WHERE id_pembelian = $idP");
        $cntPa = $resCekPa ? (int)$resCekPa->fetch_assoc()['cnt'] : 0;
        if ($cntPa === 0) {
            $resPa = $conn->query("SELECT id_truk, id_kontainer FROM bb_pembelian_awal WHERE id = $idP LIMIT 1");
            $rPa = $resPa ? $resPa->fetch_assoc() : null;
            if ($rPa && !empty($rPa['id_truk'])) {
                $conn->query("UPDATE bb_pembelian_awal SET status = 'load' WHERE id = $idP AND status = 'proses'");
            } else {
                $conn->query("UPDATE bb_pembelian_awal SET status = 'uang_terbayar' WHERE id = $idP AND status = 'proses'");
            }
        }
    }

    // 7. Bersihkan penampungan gabungan temporary jika sudah tidak ada detail proses yang memakainya
    foreach (array_keys($penampunganIds) as $idPen) {
        $resCekPn = $conn->query("SELECT COUNT(*) as cnt FROM bb_proses_detail WHERE id_penampungan = $idPen");
        $cntPn = $resCekPn ? (int)$resCekPn->fetch_assoc()['cnt'] : 0;
        if ($cntPn === 0) {
            $resPn = $conn->query("SELECT nama_penampungan FROM bb_penampungan WHERE id = $idPen LIMIT 1");
            if ($resPn && $rPn = $resPn->fetch_assoc()) {
                if (strpos($rPn['nama_penampungan'], 'Gabungan') === 0) {
                    $conn->query("DELETE FROM bb_penampungan_detail WHERE id_penampungan = $idPen");
                    $conn->query("DELETE FROM bb_penampungan WHERE id = $idPen");
                }
            }
        }
    }

    $conn->commit();
    $batchLabel = !empty($kode_produksi) ? $kode_produksi : ('Batch #' . $id_pembelian);
    $_SESSION['success'] = "Proses produksi <strong>" . htmlspecialchars($batchLabel) . "</strong> berhasil dihapus dan seluruh stok bahan baku telah dikembalikan.";
} catch (Exception $e) {
    $conn->rollback();
    $_SESSION['error'] = "Gagal menghapus proses produksi: " . $e->getMessage();
}

header("Location: " . $redirect_to);
exit();
