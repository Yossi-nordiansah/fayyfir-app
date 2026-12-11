<?php
session_start();
require "../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda

header('Content-Type: application/json');

if (!isset($_SESSION["user_id"])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$id_bahan = (int)($_POST['id_bahan'] ?? 0);
$nama_penampungan = trim($_POST['nama_penampungan'] ?? '');
$items = isset($_POST['items']) ? json_decode($_POST['items'], true) : []; 

if (empty($items) || (empty($nama_penampungan) && empty($_POST['existing_penampungan_id']))) {
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap']);
    exit();
}

$conn->begin_transaction();
try {
    $existing_penampungan_id = !empty($_POST['existing_penampungan_id']) ? (int)$_POST['existing_penampungan_id'] : null;

    // Gunakan penampungan yang sudah ada, atau buat baru
    if ($existing_penampungan_id) {
        $id_penampungan = $existing_penampungan_id;
        $stmtCheckTarget = $conn->prepare("SELECT id, nama_penampungan FROM bb_penampungan WHERE id = ? AND id_bahan = ?");
        $stmtCheckTarget->bind_param("ii", $id_penampungan, $id_bahan);
        $stmtCheckTarget->execute();
        $targetPn = $stmtCheckTarget->get_result()->fetch_assoc();
        $stmtCheckTarget->close();

        if (!$targetPn) {
            throw new Exception("Penampungan tujuan tidak ditemukan atau tidak sesuai jenis bahan.");
        }
        $nama_penampungan = $targetPn['nama_penampungan'];
    } else {
        // 1. Create Penampungan Baru
        $stmt = $conn->prepare("INSERT INTO bb_penampungan (id_bahan, nama_penampungan) VALUES (?, ?)");
        $stmt->bind_param("is", $id_bahan, $nama_penampungan);
        if (!$stmt->execute()) {
            throw new Exception("Gagal membuat penampungan baru: " . $stmt->error);
        }
        $id_penampungan = $stmt->insert_id;
        $stmt->close();
    }

    // Helper statements untuk target penampungan
    $stmtFindInTarget   = $conn->prepare("SELECT id, berat_masuk FROM bb_penampungan_detail WHERE id_penampungan = ? AND id_pembelian = ? LIMIT 1");
    $stmtUpdateInTarget = $conn->prepare("UPDATE bb_penampungan_detail SET berat_masuk = berat_masuk + ? WHERE id = ?");
    $stmtInsertInTarget = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_penampungan_asal, id_pembelian, berat_masuk) VALUES (?, ?, ?, ?)");

    // Query validator stok pembelian (Supplier / Truk / Kontainer)
    $stmtCheckPembelian = $conn->prepare("
        SELECT 
            pa.id,
            pa.kode_batch,
            pa.berat_awal,
            pa.berat_nota,
            pa.sumber_bahan,
            pa.truk_no_plat,
            pa.id_kontainer,
            pa.status,
            c.container_number,
            c.number as container_number_urut,
            s.nama_supplier,
            COALESCE(bpt.berat_sampai, bkt.berat_sampai, 0) as berat_sampai,
            COALESCE(tw_agg.total_weight, pa.berat_nota, pa.berat_awal, 0) as berat_kirim,
            COALESCE((
                SELECT SUM(pd.berat_masuk) 
                FROM bb_proses_detail pd 
                WHERE (pd.id_pembelian = pa.id OR (pa.id_kontainer IS NOT NULL AND pd.id_kontainer = pa.id_kontainer)) 
                  AND pd.tahap_ke = 0 
                  AND pd.id_penampungan IS NULL
                  AND pd.status != 'batal'
            ), 0) as terpakai_produksi,
            COALESCE((
                SELECT SUM(pnd.berat_masuk) 
                FROM bb_penampungan_detail pnd 
                WHERE pnd.id_pembelian = pa.id
            ), 0) as terpakai_penampungan
        FROM bb_pembelian_awal pa
        LEFT JOIN bb_supplier s ON pa.id_supplier = s.id
        LEFT JOIN containers c ON pa.id_kontainer = c.id
        LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = pa.id_kontainer
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) AS total_weight
            FROM transactions
            GROUP BY container_id
        ) tw_agg ON tw_agg.container_id = c.id
        WHERE pa.id = ?
    ");

    // Query ambil isi penampungan sumber beserta sisa per item
    $stmtGetSourcePn = $conn->prepare("
        SELECT 
            pnd.id as detail_id,
            pnd.id_pembelian,
            pnd.berat_masuk,
            COALESCE((
                SELECT SUM(pd.berat_masuk) 
                FROM bb_proses_detail pd 
                WHERE pd.id_pembelian = pnd.id_pembelian 
                  AND pd.id_penampungan = pnd.id_penampungan 
                  AND pd.tahap_ke = 0 
                  AND pd.status != 'batal'
            ), 0) as terpakai
        FROM bb_penampungan_detail pnd
        WHERE pnd.id_penampungan = ?
        ORDER BY pnd.id ASC
    ");

    $stmtUpdateSourcePn = $conn->prepare("UPDATE bb_penampungan_detail SET berat_masuk = ? WHERE id = ?");
    $stmtDeleteSourcePn = $conn->prepare("DELETE FROM bb_penampungan_detail WHERE id = ?");

    foreach ($items as $item) {
        $qty = (float)($item['qty'] ?? 0);
        if ($qty <= 0) continue;

        $key = $item['key'] ?? '';
        $tipe = $item['tipe'] ?? '';

        // Deteksi apakah sumber adalah Stok Gabungan (Penampungan)
        if (strpos((string)$key, 'pn_') === 0 || $tipe === 'penampungan') {
            // ==========================================
            // SUMBER: STOK GABUNGAN (PENAMPUNGAN)
            // ==========================================
            $source_pn_id = (int)(strpos((string)$key, 'pn_') === 0 ? substr((string)$key, 3) : ($item['id'] ?? 0));

            // Validasi: tidak boleh menampung ke dirinya sendiri
            if ($existing_penampungan_id && $source_pn_id === $existing_penampungan_id) {
                throw new Exception("Penampungan tujuan tidak boleh dipilih sebagai sumber bahan.");
            }

            // Ambil info penampungan sumber
            $stmtPnInfo = $conn->prepare("SELECT id, nama_penampungan FROM bb_penampungan WHERE id = ? AND id_bahan = ?");
            $stmtPnInfo->bind_param("ii", $source_pn_id, $id_bahan);
            $stmtPnInfo->execute();
            $sourcePnInfo = $stmtPnInfo->get_result()->fetch_assoc();
            $stmtPnInfo->close();

            if (!$sourcePnInfo) {
                throw new Exception("Data penampungan sumber (ID {$source_pn_id}) tidak ditemukan.");
            }

            // Ambil rincian stok dalam penampungan sumber
            $stmtGetSourcePn->bind_param("i", $source_pn_id);
            $stmtGetSourcePn->execute();
            $resItems = $stmtGetSourcePn->get_result();

            $pnDetails = [];
            $totalSisaPn = 0.0;
            while ($rowD = $resItems->fetch_assoc()) {
                $bm = (float)$rowD['berat_masuk'];
                $tp = (float)$rowD['terpakai'];
                $sisaItem = max(0, $bm - $tp);
                if ($sisaItem > 0) {
                    $pnDetails[] = [
                        'detail_id'    => (int)$rowD['detail_id'],
                        'id_pembelian' => (int)$rowD['id_pembelian'],
                        'berat_masuk'  => $bm,
                        'terpakai'     => $tp,
                        'sisa'         => $sisaItem
                    ];
                    $totalSisaPn += $sisaItem;
                }
            }

            if ($totalSisaPn <= 0) {
                throw new Exception("Stok untuk {$sourcePnInfo['nama_penampungan']} sudah habis.");
            }

            if ($qty > ($totalSisaPn + 0.01)) {
                throw new Exception("Qty untuk {$sourcePnInfo['nama_penampungan']} (" . number_format($qty, 0, ',', '.') . " kg) melebihi sisa stok tersedia (" . number_format($totalSisaPn, 0, ',', '.') . " kg).");
            }

            // Alokasikan qty transfer secara proporsional ke item-item sumber
            $allocatedTotal = 0.0;
            $takes = [];
            $countDetails = count($pnDetails);

            foreach ($pnDetails as $i => $det) {
                if ($i === $countDetails - 1) {
                    // Item terakhir menyerap sisa pembulatan
                    $takeKg = round($qty - $allocatedTotal, 2);
                } else {
                    $ratio = $det['sisa'] / $totalSisaPn;
                    $takeKg = round($qty * $ratio, 2);
                    $allocatedTotal += $takeKg;
                }
                // Pastikan takeKg tidak melebihi sisa item
                $takeKg = min($takeKg, $det['sisa']);
                $takes[] = [
                    'det'     => $det,
                    'take_kg' => $takeKg
                ];
            }

            // Eksekusi transfer per item
            foreach ($takes as $t) {
                $det = $t['det'];
                $takeKg = $t['take_kg'];
                if ($takeKg <= 0) continue;

                // 1. Kurangi berat_masuk di penampungan sumber
                $newBeratMasuk = round($det['berat_masuk'] - $takeKg, 2);
                if ($newBeratMasuk <= 0.001 && $det['terpakai'] <= 0) {
                    // Hapus jika habis dan belum pernah masuk proses produksi
                    $stmtDeleteSourcePn->bind_param("i", $det['detail_id']);
                    $stmtDeleteSourcePn->execute();
                } else {
                    $stmtUpdateSourcePn->bind_param("di", $newBeratMasuk, $det['detail_id']);
                    $stmtUpdateSourcePn->execute();
                }

                // 2. Tambahkan ke target penampungan
                $id_pem = $det['id_pembelian'];
                $stmtFindInTarget->bind_param("ii", $id_penampungan, $id_pem);
                $stmtFindInTarget->execute();
                $existTargetRow = $stmtFindInTarget->get_result()->fetch_assoc();

                if ($existTargetRow) {
                    $targetDetailId = (int)$existTargetRow['id'];
                    $stmtUpdateInTarget->bind_param("di", $takeKg, $targetDetailId);
                    $stmtUpdateInTarget->execute();
                } else {
                    $stmtInsertInTarget->bind_param("iiid", $id_penampungan, $source_pn_id, $id_pem, $takeKg);
                    $stmtInsertInTarget->execute();
                }
            }

        } else {
            // ==========================================
            // SUMBER: PEMBELIAN (SUPPLIER / TRUK / KONTAINER)
            // ==========================================
            $id_pembelian = (int)(strpos((string)$key, 'pa_') === 0 ? substr((string)$key, 3) : ($item['id_pembelian'] ?? $item['id'] ?? 0));

            // Validasi stok tersedia
            $stmtCheckPembelian->bind_param("i", $id_pembelian);
            $stmtCheckPembelian->execute();
            $stock = $stmtCheckPembelian->get_result()->fetch_assoc();

            if (!$stock) {
                throw new Exception("Data pembelian/bahan (ID {$id_pembelian}) tidak ditemukan.");
            }

            // Format nama sumber
            if (!empty($stock['id_kontainer'])) {
                $noUrut = !empty($stock['container_number_urut']) ? " (#{$stock['container_number_urut']})" : "";
                $namaSumber = "Kontainer {$stock['container_number']}{$noUrut}";
            } elseif ($stock['sumber_bahan'] === 'truk') {
                $plat = !empty($stock['truk_no_plat']) ? " ({$stock['truk_no_plat']})" : "";
                $namaSumber = "Truk{$plat}";
            } else {
                $namaSumber = !empty($stock['nama_supplier']) ? $stock['nama_supplier'] : "Supplier";
            }

            // Validasi sisa stok
            $effective_weight = ((float)$stock['berat_sampai'] > 0) ? (float)$stock['berat_sampai'] : (float)$stock['berat_kirim'];
            $terpakai = (float)$stock['terpakai_produksi'] + (float)$stock['terpakai_penampungan'];
            $sisa = max(0, $effective_weight - $terpakai);

            if ($sisa <= 0) {
                throw new Exception("Stok untuk {$namaSumber} ({$stock['kode_batch']}) sudah habis.");
            }

            if ($qty > ($sisa + 0.01)) {
                throw new Exception("Qty untuk {$namaSumber} (" . number_format($qty, 0, ',', '.') . " kg) melebihi sisa stok tersedia (" . number_format($sisa, 0, ',', '.') . " kg).");
            }

            // Tambahkan ke target penampungan
            $stmtFindInTarget->bind_param("ii", $id_penampungan, $id_pembelian);
            $stmtFindInTarget->execute();
            $existTargetRow = $stmtFindInTarget->get_result()->fetch_assoc();

            if ($existTargetRow) {
                $targetDetailId = (int)$existTargetRow['id'];
                $stmtUpdateInTarget->bind_param("di", $qty, $targetDetailId);
                $stmtUpdateInTarget->execute();
            } else {
                $pnAsalNull = null;
                $stmtInsertInTarget->bind_param("iiid", $id_penampungan, $pnAsalNull, $id_pembelian, $qty);
                $stmtInsertInTarget->execute();
            }
        }
    }

    $conn->commit();
    echo json_encode(['success' => true, 'message' => 'Berhasil menggabungkan bahan ke penampungan: ' . $nama_penampungan]);
} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
