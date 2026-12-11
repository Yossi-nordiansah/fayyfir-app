<?php
session_start();
require "../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda

if (!isset($_SESSION["user_id"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: index.php");
    exit();
}

$id_bahan = (int)$_POST['id_bahan'];
$tanggal_proses = $_POST['tanggal_proses'];
$stok_method = $_POST['stok_method'] ?? 'all';
$catatan = trim($_POST['catatan'] ?? '');
$active_pembelian = [];

$metode_produksi = $_POST['metode_produksi'] ?? 'tertimbang';
if (!in_array($metode_produksi, ['tertimbang', 'belum_tertimbang'])) {
    $metode_produksi = 'tertimbang';
}

$sumber_bahan       = $_POST['sumber_bahan'] ?? '';
$raw_container_ids  = $_POST['container_ids'] ?? [];
$container_qtys     = $_POST['container_qty'] ?? [];
$raw_truck_ids      = $_POST['truck_ids'] ?? [];
$truck_qtys         = $_POST['truck_qty'] ?? [];

$valid_container_ids = array_filter($raw_container_ids, fn($v) => !empty($v) && (int)$v > 0);
$valid_truck_ids     = array_filter($raw_truck_ids, fn($v) => !empty($v) && (int)$v > 0);

// Tentukan Mode Eksekusi secara tegas dan saling eksklusif
$mode = '';
if ($sumber_bahan === 'truk') {
    $mode = 'truk';
} elseif ($sumber_bahan === 'kontainer') {
    $mode = 'kontainer';
} elseif ($sumber_bahan === 'supplier' || $sumber_bahan === 'gabungan' || $sumber_bahan === 'penampungan') {
    $mode = 'supplier';
} else {
    // Fallback jika radio sumber_bahan tidak dikirim
    if (!empty($valid_truck_ids) && empty($valid_container_ids)) {
        $mode = 'truk';
    } elseif (!empty($valid_container_ids)) {
        $mode = 'kontainer';
    } else {
        $mode = 'supplier';
    }
}

// =========================================================================
// MODE 1: SUMBER KONTAINER (KHUSUS ARANG BATOK DARI FAYYFIR 2)
// =========================================================================
if ($mode === 'kontainer') {
    $active_kontainer = [];

    foreach ($raw_container_ids as $index => $cid_raw) {
        $cid = (int)$cid_raw;
        if ($cid <= 0) continue;

        // Ambil data kontainer lunas
        $stmtC = $conn->prepare("
            SELECT 
                c.id, c.container_number, c.number, c.lunas_at, c.selling_price,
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
            WHERE c.id = ? AND c.status = 'lunas'
            LIMIT 1
        ");
        $stmtC->bind_param("i", $cid);
        $stmtC->execute();
        $cRow = $stmtC->get_result()->fetch_assoc();

        if (!$cRow) continue;

        $weight_kirim = (float)$cRow['total_weight'];
        $berat_sampai = (!empty($cRow['berat_sampai']) && (float)$cRow['berat_sampai'] > 0) ? (float)$cRow['berat_sampai'] : 0;
        $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;
        $total_cost   = (float)$cRow['total_cost'];
        $terpakai     = (float)$cRow['terpakai'];
        $available    = max(0, round($effective_weight - $terpakai, 2));

        if ($available <= 0) {
            continue;
        }

        // Khusus arang batok: harga diambil dari HARGA JUAL (selling_price) kontainer + biaya tambahan / berat efektif
        $selling_price = (float)($cRow['selling_price'] ?? 0);
        $nilai_awal    = ($selling_price > 0) ? ($weight_kirim * $selling_price) : $total_cost;
        $total_modal_calc = $nilai_awal + (float)$cRow['total_pengeluaran_lain'];
        $harga_per_kg  = ($effective_weight > 0) ? round($total_modal_calc / $effective_weight, 2) : 0.0;

        $raw_val = $container_qtys[$index] ?? '0';
        $clean_str = str_replace('.', '', $raw_val);
        $clean_str = str_replace(',', '.', $clean_str);
        $qty_num = (float)$clean_str;
        if ($qty_num <= 0) continue;
        $take = min($qty_num, $available);

        if ($take <= 0) continue;

        // Pastikan ada rekaman bb_pembelian_awal yang terikat ke id_kontainer ini
        $stmtPa = $conn->prepare("SELECT id, harga_per_kg FROM bb_pembelian_awal WHERE id_kontainer = ? LIMIT 1");
        $stmtPa->bind_param("i", $cid);
        $stmtPa->execute();
        $resPa = $stmtPa->get_result()->fetch_assoc();

        if ($resPa) {
            $id_pembelian = (int)$resPa['id'];
            if ((float)$resPa['harga_per_kg'] != $harga_per_kg) {
                $conn->query("UPDATE bb_pembelian_awal SET harga_per_kg = $harga_per_kg, total_modal = berat_awal * $harga_per_kg WHERE id = $id_pembelian");
            }
        } else {
            // Generate batch code unik untuk kontainer
            $batch_code = "KTR-" . trim($cRow['container_number']);
            $cekBatch = $conn->query("SELECT id FROM bb_pembelian_awal WHERE kode_batch = '" . $conn->real_escape_string($batch_code) . "' LIMIT 1");
            if ($cekBatch && $cekBatch->num_rows > 0) {
                $batch_code .= "-" . $cid;
            }

            $tgl_beli = !empty($cRow['lunas_at']) ? date('Y-m-d', strtotime($cRow['lunas_at'])) : $tanggal_proses;
            $catatan_pa = "Pembelian Kontainer " . $cRow['container_number'];
            $total_modal_pa = $effective_weight * $harga_per_kg;

            $stmtInsPa = $conn->prepare("
                INSERT INTO bb_pembelian_awal 
                (kode_batch, tanggal_pembelian, id_bahan, id_supplier, id_kontainer, berat_awal, harga_per_kg, total_modal, catatan, status, status_pembayaran, nominal_bayar)
                VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, 'proses', 'lunas', ?)
            ");
            $stmtInsPa->bind_param(
                "ssiidddsd",
                $batch_code,
                $tgl_beli,
                $id_bahan,
                $cid,
                $effective_weight,
                $harga_per_kg,
                $total_modal_pa,
                $catatan_pa,
                $total_modal_pa
            );
            $stmtInsPa->execute();
            $id_pembelian = $stmtInsPa->insert_id;
            $stmtInsPa->close();
        }

        $active_kontainer[] = [
            'id_kontainer'     => $cid,
            'id_pembelian'     => $id_pembelian,
            'container_number' => $cRow['container_number'],
            'qty'              => $take,
            'harga_per_kg'     => $harga_per_kg
        ];
    }

    if (empty($active_kontainer)) {
        $_SESSION['error'] = "Stok kontainer tidak mencukupi atau kontainer belum dipilih.";
        header("Location: index.php");
        exit();
    }

    // Hitung WAC jika gabungan kontainer, atau harga jual langsung jika kontainer tunggal
    $total_qty_batch = 0.0;
    $total_cost_batch = 0.0;
    foreach ($active_kontainer as $ak) {
        $total_qty_batch += $ak['qty'];
        $total_cost_batch += ($ak['qty'] * $ak['harga_per_kg']);
    }
    $wac_harga_batch = ($total_qty_batch > 0) ? round($total_cost_batch / $total_qty_batch, 2) : 0.0;
    $is_gabungan_kontainer = (count($active_kontainer) > 1);
    $batch_hpp_awal = $is_gabungan_kontainer ? $wac_harga_batch : ($active_kontainer[0]['harga_per_kg'] ?? 0.0);

    // Generate kode produksi
    $prefix   = "PRD-" . date('Ymd', strtotime($tanggal_proses)) . "-";
    $resCount = $conn->query("SELECT COUNT(DISTINCT kode_produksi) as total FROM bb_proses_detail WHERE kode_produksi LIKE '$prefix%'");
    $nextNum  = ($resCount->fetch_assoc()['total'] ?? 0) + 1;
    $kode_produksi = $prefix . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

    $conn->begin_transaction();
    try {
        $id_penampungan_gabungan = null;
        if ($is_gabungan_kontainer) {
            // Gabungkan kontainer menjadi 1 entitas penampungan agar tidak terpisah-pisah
            $nama_penampungan = "Gabungan Kontainer: " . implode(" + ", array_column($active_kontainer, 'container_number'));
            $stmtPen = $conn->prepare("INSERT INTO bb_penampungan (id_bahan, nama_penampungan) VALUES (?, ?)");
            $stmtPen->bind_param("is", $id_bahan, $nama_penampungan);
            if (!$stmtPen->execute()) {
                throw new Exception("Gagal membuat penampungan gabungan kontainer: " . $conn->error);
            }
            $id_penampungan_gabungan = $stmtPen->insert_id;

            $stmtPenDet = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_pembelian, berat_masuk) VALUES (?, ?, ?)");
            foreach ($active_kontainer as $data) {
                $stmtPenDet->bind_param("iid", $id_penampungan_gabungan, $data['id_pembelian'], $data['qty']);
                $stmtPenDet->execute();
            }
        }

        foreach ($active_kontainer as $data) {
            $id_pembelian = $data['id_pembelian'];
            $id_kontainer = $data['id_kontainer'];
            $berat_masuk  = $data['qty'];
            $berat_keluar = $berat_masuk;

            $sqlInsert = "INSERT INTO bb_proses_detail 
                            (kode_produksi, id_pembelian, id_penampungan, id_kontainer, id_proses_master, tahap_ke, tanggal_proses, berat_masuk, berat_keluar, catatan, status, metode_produksi, status_batch, hpp_temporary) 
                          VALUES (?, ?, ?, ?, NULL, 0, ?, ?, ?, ?, 'aktif', ?, 'berjalan', ?)";
            $stmtInsert = $conn->prepare($sqlInsert);
            if (!$stmtInsert) {
                throw new Exception("Gagal prepare query insert: " . $conn->error);
            }
            $stmtInsert->bind_param(
                "siiisddssd",
                $kode_produksi,
                $id_pembelian,
                $id_penampungan_gabungan,
                $id_kontainer,
                $tanggal_proses,
                $berat_masuk,
                $berat_keluar,
                $catatan,
                $metode_produksi,
                $batch_hpp_awal
            );
            if (!$stmtInsert->execute()) {
                throw new Exception("Gagal menyimpan detail produksi: " . $stmtInsert->error);
            }

            $conn->query("UPDATE bb_pembelian_awal SET status = 'proses' WHERE id = $id_pembelian AND status IN ('load', 'uang_terbayar')");
        }
        $conn->commit();
        $_SESSION['success'] = "Produksi $kode_produksi dari " . count($active_kontainer) . " Kontainer berhasil didaftarkan. HPP Awal: Rp " . number_format($batch_hpp_awal, 0, ',', '.') . "/kg " . ($is_gabungan_kontainer ? '(WAC Harga Jual)' : '(Harga Jual Kontainer)') . ".";
    } catch (Exception $e) {
        $conn->rollback();
        die("Error saat menyimpan produksi: " . $e->getMessage());
    }

    header("Location: index.php");
    exit();
}

// =========================================================================
// MODE 2: SUMBER TRUK (ARMADA TRUK PENGANGKUT LANGSUNG)
// =========================================================================
if ($mode === 'truk') {
    $active_trucks = [];

    foreach ($raw_truck_ids as $index => $tid_raw) {
        $tid = (int)$tid_raw;
        if ($tid <= 0) continue;

        // 1. Cek apakah tid berasal dari bb_pembelian_awal (sumber_bahan = 'truk')
        $stmtPa = $conn->prepare("
            SELECT 
                pa.id as id_pembelian,
                pa.id_truk,
                pa.truk_no_plat as no_plat,
                pa.truk_nama_supir as nama_supir,
                pa.truk_wilayah as wilayah,
                pa.berat_awal as jumlah_tonase,
                pa.harga_per_kg,
                (COALESCE(pd_used.terpakai, 0) + COALESCE(pnd_used.terpakai_penampungan, 0)) as terpakai
            FROM bb_pembelian_awal pa
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) as terpakai
                FROM bb_proses_detail
                WHERE tahap_ke = 0 AND status != 'batal'
                GROUP BY id_pembelian
            ) pd_used ON pd_used.id_pembelian = pa.id
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
                FROM bb_penampungan_detail
                GROUP BY id_pembelian
            ) pnd_used ON pnd_used.id_pembelian = pa.id
            WHERE pa.id = ? AND pa.sumber_bahan = 'truk'
            LIMIT 1
        ");
        $stmtPa->bind_param("i", $tid);
        $stmtPa->execute();
        $tRow = $stmtPa->get_result()->fetch_assoc();
        $stmtPa->close();

        // 2. Fallback cek ke bb_truk jika bukan dari bb_pembelian_awal
        if (!$tRow) {
            $stmtT = $conn->prepare("
                SELECT t.*, pa.id as id_pembelian, COALESCE(pd_used.terpakai, 0) as terpakai
                FROM bb_truk t
                LEFT JOIN bb_pembelian_awal pa ON pa.id_truk = t.id
                LEFT JOIN (
                    SELECT COALESCE(pd.id_truk, pa2.id_truk) as t_id, SUM(pd.berat_masuk) as terpakai
                    FROM bb_proses_detail pd
                    LEFT JOIN bb_pembelian_awal pa2 ON pa2.id = pd.id_pembelian
                    WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
                    GROUP BY t_id
                ) pd_used ON pd_used.t_id = t.id
                WHERE t.id = ? AND t.status = 'aktif'
                LIMIT 1
            ");
            $stmtT->bind_param("i", $tid);
            $stmtT->execute();
            $tRow = $stmtT->get_result()->fetch_assoc();
            $stmtT->close();
        }
        if (!$tRow) continue;

        $total_tonase = (float)$tRow['jumlah_tonase'];
        $terpakai     = (float)$tRow['terpakai'];
        $available    = max(0, round($total_tonase - $terpakai, 2));

        if ($available <= 0) {
            continue;
        }

        $harga_per_kg = (float)$tRow['harga_per_kg'];

        $raw_val = $truck_qtys[$index] ?? '0';
        $clean_str = str_replace('.', '', $raw_val);
        $clean_str = str_replace(',', '.', $clean_str);
        $qty_num = (float)$clean_str;
        if ($qty_num <= 0) continue;
        $take = min($qty_num, $available);

        if ($take <= 0) continue;

        // Pastikan id_pembelian ada
        $id_pembelian = (int)($tRow['id_pembelian'] ?? 0);
        if ($id_pembelian <= 0) {
            $cleanPlat = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $tRow['no_plat']));
            $batch_code = "TRK-" . $cleanPlat . "-" . $tid;
            $catatan_pa = "Kedatangan Truk " . $tRow['no_plat'] . " (" . $tRow['nama_supir'] . " - " . $tRow['wilayah'] . ")";
            $total_modal_pa = $total_tonase * $harga_per_kg;

            $stmtInsPa = $conn->prepare("
                INSERT INTO bb_pembelian_awal 
                (kode_batch, tanggal_pembelian, id_bahan, id_supplier, id_kontainer, id_truk, berat_awal, harga_per_kg, total_modal, catatan, status, status_pembayaran, nominal_bayar)
                VALUES (?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, 'load', 'lunas', ?)
            ");
            $stmtInsPa->bind_param(
                "ssiidddsd",
                $batch_code,
                $tRow['tanggal_kedatangan'],
                $id_bahan,
                $tid,
                $total_tonase,
                $harga_per_kg,
                $total_modal_pa,
                $catatan_pa,
                $total_modal_pa
            );
            $stmtInsPa->execute();
            $id_pembelian = $stmtInsPa->insert_id;
        }

        $active_trucks[] = [
            'id_truk'      => $tRow['id_truk'] ?? null,
            'id_pembelian' => $id_pembelian,
            'no_plat'      => $tRow['no_plat'],
            'nama_supir'   => $tRow['nama_supir'],
            'qty'          => $take,
            'harga_per_kg' => $harga_per_kg
        ];
    }

    if (empty($active_trucks)) {
        $_SESSION['error'] = "Stok tonase truk tidak mencukupi atau armada truk belum dipilih.";
        header("Location: index.php");
        exit();
    }

    // Hitung WAC jika gabungan truk, atau harga acuan langsung jika 1 truk
    $total_qty_batch = 0.0;
    $total_cost_batch = 0.0;
    foreach ($active_trucks as $at) {
        $total_qty_batch += $at['qty'];
        $total_cost_batch += ($at['qty'] * $at['harga_per_kg']);
    }
    $wac_harga_batch = ($total_qty_batch > 0) ? round($total_cost_batch / $total_qty_batch, 2) : 0.0;
    $is_gabungan_truk = (count($active_trucks) > 1);
    $batch_hpp_awal = $is_gabungan_truk ? $wac_harga_batch : ($active_trucks[0]['harga_per_kg'] ?? 0.0);

    // Generate kode produksi
    $prefix   = "PRD-" . date('Ymd', strtotime($tanggal_proses)) . "-";
    $resCount = $conn->query("SELECT COUNT(DISTINCT kode_produksi) as total FROM bb_proses_detail WHERE kode_produksi LIKE '$prefix%'");
    $nextNum  = ($resCount->fetch_assoc()['total'] ?? 0) + 1;
    $kode_produksi = $prefix . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

    $conn->begin_transaction();
    try {
        $id_penampungan_gabungan = null;
        if ($is_gabungan_truk) {
            $nama_penampungan = "Gabungan Truk: " . implode(" + ", array_column($active_trucks, 'no_plat'));
            $stmtPen = $conn->prepare("INSERT INTO bb_penampungan (id_bahan, nama_penampungan) VALUES (?, ?)");
            $stmtPen->bind_param("is", $id_bahan, $nama_penampungan);
            if (!$stmtPen->execute()) {
                throw new Exception("Gagal membuat penampungan gabungan truk: " . $conn->error);
            }
            $id_penampungan_gabungan = $stmtPen->insert_id;

            $stmtPenDet = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_pembelian, berat_masuk) VALUES (?, ?, ?)");
            foreach ($active_trucks as $data) {
                $stmtPenDet->bind_param("iid", $id_penampungan_gabungan, $data['id_pembelian'], $data['qty']);
                $stmtPenDet->execute();
            }
        }

        foreach ($active_trucks as $data) {
            $id_pembelian = $data['id_pembelian'];
            $id_truk      = $data['id_truk'];
            $berat_masuk  = $data['qty'];
            $berat_keluar = $berat_masuk;

            $sqlInsert = "INSERT INTO bb_proses_detail 
                            (kode_produksi, id_pembelian, id_penampungan, id_kontainer, id_truk, id_proses_master, tahap_ke, tanggal_proses, berat_masuk, berat_keluar, catatan, status, metode_produksi, status_batch, hpp_temporary) 
                          VALUES (?, ?, ?, NULL, ?, NULL, 0, ?, ?, ?, ?, 'aktif', ?, 'berjalan', ?)";
            $stmtInsert = $conn->prepare($sqlInsert);
            if (!$stmtInsert) {
                throw new Exception("Gagal prepare query insert: " . $conn->error);
            }
            $stmtInsert->bind_param(
                "siiisddssd",
                $kode_produksi,
                $id_pembelian,
                $id_penampungan_gabungan,
                $id_truk,
                $tanggal_proses,
                $berat_masuk,
                $berat_keluar,
                $catatan,
                $metode_produksi,
                $batch_hpp_awal
            );
            if (!$stmtInsert->execute()) {
                throw new Exception("Gagal menyimpan detail produksi truk: " . $stmtInsert->error);
            }

            $conn->query("UPDATE bb_pembelian_awal SET status = 'proses' WHERE id = $id_pembelian");
        }
        $conn->commit();
        $_SESSION['success'] = "Produksi $kode_produksi dari " . count($active_trucks) . " Armada Truk berhasil didaftarkan. HPP Awal: Rp " . number_format($batch_hpp_awal, 0, ',', '.') . "/kg " . ($is_gabungan_truk ? '(WAC Gabungan Truk)' : '') . ".";
    } catch (Exception $e) {
        $conn->rollback();
        die("Error saat menyimpan produksi truk: " . $e->getMessage());
    }

    header("Location: index.php");
    exit();
}

// =========================================================================
// MODE 3: SUMBER REGULER (SUPPLIER MANDIRI / PENAMPUNGAN GABUNGAN)
// =========================================================================
$supplier_ids   = $_POST['supplier_ids']  ?? [];
$supplier_qtys  = $_POST['supplier_qty']  ?? [];

foreach ($supplier_ids as $index => $sid) {
    if (empty($sid)) continue;

    $raw_val = $supplier_qtys[$index] ?? '0';
    $needed = 0.0;
    if ($raw_val === '(jumlah tidak diketahui)' || trim($raw_val) === '') {
        $needed = 0.0;
    } else {
        $clean_str = str_replace('.', '', $raw_val);
        $clean_str = str_replace(',', '.', $clean_str);
        $needed    = (float)$clean_str;
    }

    if ($needed <= 0) {
        continue;
    }

    $is_penampungan = (strpos((string)$sid, 'p') === 0);
    $actual_id      = (int)substr((string)$sid, 1);

    if ($is_penampungan) {
        // FIFO dari penampungan gabungan
        $query = "
            SELECT pnd.id_pembelian, pnd.berat_masuk,
                IFNULL(pd_agg.total_terpakai, 0) as terpakai
            FROM bb_penampungan_detail pnd
            JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
            LEFT JOIN (
                SELECT id_pembelian, id_penampungan, SUM(berat_masuk) as total_terpakai
                FROM bb_proses_detail
                WHERE tahap_ke = 0 AND status != 'batal'
                GROUP BY id_pembelian, id_penampungan
            ) pd_agg ON pd_agg.id_pembelian = pnd.id_pembelian AND pd_agg.id_penampungan = pnd.id_penampungan
            WHERE pnd.id_penampungan = ?
            ORDER BY pnd.created_at ASC
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $actual_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $available = max(0, (float)$row['berat_masuk'] - (float)$row['terpakai']);
            if ($available <= 0) continue;

            $take = min($available, $needed);
            if ($take <= 0) continue;

            $active_pembelian[] = [
                'id_pembelian'   => $row['id_pembelian'],
                'id_penampungan' => $actual_id,
                'qty'            => $take
            ];
            $needed -= $take;
            if ($needed <= 0) break;
        }
    } else {
        // FIFO dari supplier mandiri
        $query = "
            SELECT pa.id, pa.berat_awal,
                IFNULL(pd_agg.terpakai_prod, 0) as terpakai_prod,
                IFNULL(pnd_agg.terpakai_penampungan, 0) as terpakai_penampungan
            FROM bb_pembelian_awal pa
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) as terpakai_prod
                FROM bb_proses_detail
                WHERE tahap_ke = 0 AND status != 'batal'
                GROUP BY id_pembelian
            ) pd_agg ON pd_agg.id_pembelian = pa.id
            LEFT JOIN (
                SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
                FROM bb_penampungan_detail
                GROUP BY id_pembelian
            ) pnd_agg ON pnd_agg.id_pembelian = pa.id
            WHERE pa.id_bahan = ? AND pa.id_supplier = ? AND pa.status != 'selesai_siap_jual'
            ORDER BY pa.tanggal_pembelian ASC
        ";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("ii", $id_bahan, $actual_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $available = max(0, (float)$row['berat_awal'] - (float)$row['terpakai_prod'] - (float)$row['terpakai_penampungan']);
            if ($available <= 0) {
                continue;
            }
            $take = min($available, $needed);
            if ($take <= 0) continue;

            $active_pembelian[] = [
                'id_pembelian'   => $row['id'],
                'id_penampungan' => null,
                'qty'            => $take
            ];
            $needed -= $take;
            if ($needed <= 0) break;
        }
    }
}

$catatan       = $_POST['catatan'] ?? '';
$final_catatan = $catatan;

if (empty($active_pembelian)) {
    $_SESSION['error'] = "Stok bahan tidak cukup atau bahan yang dipilih belum tersedia.";
    header("Location: index.php");
    exit();
}

$prefix   = "PRD-" . date('Ymd', strtotime($tanggal_proses)) . "-";
$resCount = $conn->query("SELECT COUNT(DISTINCT kode_produksi) as total FROM bb_proses_detail WHERE kode_produksi LIKE '$prefix%'");
$nextNum  = ($resCount->fetch_assoc()['total'] ?? 0) + 1;
$kode_produksi = $prefix . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

$metode_produksi = $_POST['metode_produksi'] ?? 'tertimbang';
if (!in_array($metode_produksi, ['tertimbang', 'belum_tertimbang'])) {
    $metode_produksi = 'tertimbang';
}

// Hitung harga per item dan hitung WAC jika gabungan pembelian/supplier
$total_qty_batch = 0.0;
$total_cost_batch = 0.0;
foreach ($active_pembelian as &$item) {
    $id_p = (int)$item['id_pembelian'];
    $id_pen = !empty($item['id_penampungan']) ? (int)$item['id_penampungan'] : 0;
    $item_price = 0.0;

    if ($id_pen > 0) {
        $resWac = $conn->query("
                SELECT SUM(pnd.berat_masuk * pa.harga_per_kg) / NULLIF(SUM(pnd.berat_masuk), 0) as wac_harga
                FROM bb_penampungan_detail pnd
                JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
                WHERE pnd.id_penampungan = $id_pen
            ");
        if ($resWac && $rW = $resWac->fetch_assoc()) {
            $item_price = (float)($rW['wac_harga'] ?? 0);
        }
    } else {
        $resPrice = $conn->query("SELECT harga_per_kg FROM bb_pembelian_awal WHERE id = $id_p");
        if ($resPrice && $rP = $resPrice->fetch_assoc()) {
            $item_price = (float)($rP['harga_per_kg'] ?? 0);
        }
    }

    // Fallback ke WAC bahan jika harga_per_kg belum ada / 0
    if ($item_price <= 0 && $id_bahan > 0) {
        $resWacBahan = $conn->query("
                SELECT SUM(berat_awal * harga_per_kg) / NULLIF(SUM(berat_awal), 0) as wac_harga
                FROM bb_pembelian_awal
                WHERE id_bahan = $id_bahan AND harga_per_kg > 0
            ");
        if ($resWacBahan && $rWb = $resWacBahan->fetch_assoc()) {
            $item_price = (float)($rWb['wac_harga'] ?? 0);
        }
    }

    $item['harga_per_kg'] = $item_price;
    $total_qty_batch += $item['qty'];
    $total_cost_batch += ($item['qty'] * $item_price);
}
unset($item);

$batch_wac_harga = ($total_qty_batch > 0) ? round($total_cost_batch / $total_qty_batch, 2) : 0.0;
$is_gabungan_supplier = (count($active_pembelian) > 1);
$batch_hpp_awal = $is_gabungan_supplier ? $batch_wac_harga : ($active_pembelian[0]['harga_per_kg'] ?? 0.0);

$conn->begin_transaction();
try {
    $id_penampungan_gabungan = $active_pembelian[0]['id_penampungan'] ?? null;
    if ($is_gabungan_supplier && empty($id_penampungan_gabungan)) {
        // Gabungkan supplier menjadi 1 penampungan agar terhubung rapi
        $pembelian_ids_str = implode(',', array_map('intval', array_column($active_pembelian, 'id_pembelian')));
        $resSupNames = $conn->query("
                SELECT DISTINCT s.nama_supplier 
                FROM bb_pembelian_awal pa 
                LEFT JOIN bb_supplier s ON s.id = pa.id_supplier 
                WHERE pa.id IN ($pembelian_ids_str)
            ");
        $supNames = [];
        if ($resSupNames) {
            while ($sn = $resSupNames->fetch_assoc()) {
                if (!empty($sn['nama_supplier'])) $supNames[] = $sn['nama_supplier'];
            }
        }
        $nama_penampungan = "Gabungan Supplier: " . (!empty($supNames) ? implode(" + ", $supNames) : "Multi Supplier");
        $stmtPen = $conn->prepare("INSERT INTO bb_penampungan (id_bahan, nama_penampungan) VALUES (?, ?)");
        $stmtPen->bind_param("is", $id_bahan, $nama_penampungan);
        if (!$stmtPen->execute()) {
            throw new Exception("Gagal membuat penampungan gabungan supplier: " . $conn->error);
        }
        $id_penampungan_gabungan = $stmtPen->insert_id;

        $stmtPenDet = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_pembelian, berat_masuk) VALUES (?, ?, ?)");
        foreach ($active_pembelian as $data) {
            $stmtPenDet->bind_param("iid", $id_penampungan_gabungan, $data['id_pembelian'], $data['qty']);
            $stmtPenDet->execute();
        }
    }

    foreach ($active_pembelian as $data) {
        $id_pembelian   = $data['id_pembelian'];
        $id_penampungan = $id_penampungan_gabungan ?: $data['id_penampungan'];
        $berat_masuk    = $data['qty'];
        $berat_keluar   = $berat_masuk;

        $sqlInsert = "INSERT INTO bb_proses_detail 
                            (kode_produksi, id_pembelian, id_penampungan, id_proses_master, tahap_ke, tanggal_proses, berat_masuk, berat_keluar, catatan, status, metode_produksi, status_batch, hpp_temporary) 
                          VALUES (?, ?, ?, NULL, 0, ?, ?, ?, ?, 'aktif', ?, 'berjalan', ?)";
        $stmtInsert = $conn->prepare($sqlInsert);
        if (!$stmtInsert) {
            throw new Exception("Gagal prepare query insert: " . $conn->error);
        }
        $stmtInsert->bind_param(
            "siisddssd",
            $kode_produksi,
            $id_pembelian,
            $id_penampungan,
            $tanggal_proses,
            $berat_masuk,
            $berat_keluar,
            $final_catatan,
            $metode_produksi,
            $batch_hpp_awal
        );
        if (!$stmtInsert->execute()) {
            throw new Exception("Gagal menyimpan detail produksi: " . $stmtInsert->error);
        }

        $conn->query("UPDATE bb_pembelian_awal SET status = 'proses' WHERE id = $id_pembelian AND status IN ('load', 'uang_terbayar')");
    }
    $conn->commit();
    $_SESSION['success'] = "Produksi $kode_produksi dari " . count($active_pembelian) . " Pembelian/Supplier berhasil didaftarkan. HPP Awal: Rp " . number_format($batch_hpp_awal, 0, ',', '.') . "/kg " . ($is_gabungan_supplier ? '(WAC Gabungan Supplier)' : '') . ".";
} catch (Exception $e) {
    $conn->rollback();
    die("Error saat menyimpan produksi: " . $e->getMessage());
}

header("Location: index.php");
exit();
