<?php
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}
require_once __DIR__ . "/../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda
require_once __DIR__ . "/../includes/helpers.php";


if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login.php");
  exit();
}

$id_bahan = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Ambil info bahan
$stmt = $conn->prepare("SELECT nama_bahan, satuan FROM bb_bahan_master WHERE id = ?");
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$info_bahan = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$info_bahan) {
  echo "Data bahan tidak ditemukan.";
  exit();
}

// =========================================================================
// ACTION POST: AMBIL KONTAINER LUNAS DARI FAYYFIR 2 KE STOK BAHAN
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tarik_kontainer_fayyfir') {
  $id_kontainer_post = isset($_POST['id_kontainer']) ? (int)$_POST['id_kontainer'] : 0;
  if ($id_kontainer_post <= 0) {
    $_SESSION['error'] = "Pilih kontainer yang valid.";
    header("Location: view-detail.php?id=" . $id_bahan);
    exit();
  }

  // 1. Cek apakah kontainer valid dan berstatus lunas
  $stmtC = $conn->prepare("
      SELECT 
          c.id, c.container_number, c.number, c.region_name, c.lunas_at, c.selling_price,
          COALESCE(tw.total_weight, 0) AS total_weight,
          COALESCE(tw.grand_total, 0) AS trx_total,
          COALESCE(exp.fayyfir_expenses, 0) AS fayyfir_expenses,
          COALESCE(bkp_agg.total_pengeluaran_lain, 0) AS total_pengeluaran_lain,
          bkt.berat_sampai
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
      ) bkp_agg ON bkp_agg.id_kontainer = c.id
      LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
      WHERE c.id = ? AND c.status = 'lunas'
      LIMIT 1
  ");
  $stmtC->bind_param("i", $id_kontainer_post);
  $stmtC->execute();
  $cRow = $stmtC->get_result()->fetch_assoc();
  $stmtC->close();

  if (!$cRow) {
    $_SESSION['error'] = "Kontainer tidak ditemukan atau belum berstatus lunas.";
    header("Location: view-detail.php?id=" . $id_bahan);
    exit();
  }

  // 2. Cek apakah kontainer sudah pernah ditarik ke stok bahan manapun
  $stmtCheck = $conn->prepare("SELECT id, id_bahan FROM bb_pembelian_awal WHERE id_kontainer = ? LIMIT 1");
  $stmtCheck->bind_param("i", $id_kontainer_post);
  $stmtCheck->execute();
  $rowCheck = $stmtCheck->get_result()->fetch_assoc();
  $stmtCheck->close();

  if ($rowCheck) {
    $_SESSION['error'] = "Kontainer ini sudah ditarik ke stok bahan sebelumnya.";
    header("Location: view-detail.php?id=" . $id_bahan);
    exit();
  }

  // 3. Kalkulasi metrik kontainer
  $weight_kirim = (float)$cRow['total_weight'];
  $berat_sampai = (!empty($cRow['berat_sampai']) && (float)$cRow['berat_sampai'] > 0) ? (float)$cRow['berat_sampai'] : 0;
  $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

  $selling_price = (float)($cRow['selling_price'] ?? 0);
  $trx_total = (float)$cRow['trx_total'];
  $fayyfir_exp = (float)$cRow['fayyfir_expenses'];
  $total_pengeluaran_lain = (float)$cRow['total_pengeluaran_lain'];

  $harga_awal_kg = ($selling_price > 0) ? $selling_price : (($weight_kirim > 0) ? ($trx_total + $fayyfir_exp) / $weight_kirim : 0);
  $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : ($trx_total + $fayyfir_exp);
  $total_modal = $nilai_awal + $total_pengeluaran_lain;
  $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

  // Batch code (maks 30 karakter sesuai VARCHAR(30))
  $cleanKtr = preg_replace('/\s+/', '-', trim((string)($cRow['container_number'] ?: $id_kontainer_post)));
  $batch_code = substr("KTR-" . $cleanKtr, 0, 30);
  $cekBatch = $conn->query("SELECT id FROM bb_pembelian_awal WHERE kode_batch = '" . $conn->real_escape_string($batch_code) . "' LIMIT 1");
  if ($cekBatch && $cekBatch->num_rows > 0) {
    $suffix = "-" . $id_kontainer_post;
    $batch_code = substr("KTR-" . $cleanKtr, 0, max(1, 30 - strlen($suffix))) . $suffix;
  }

  // Gunakan tanggal masuk stok hari ini saat ditarik ke Stok Bahan; simpan tgl lunas di catatan
  $tgl_beli = date('Y-m-d');
  $lunasInfo = !empty($cRow['lunas_at']) ? " (Lunas Fayyfir 2: " . date('d/m/Y', strtotime($cRow['lunas_at'])) . ")" : "";
  $catatan_pa = "Ambil dari Kontainer Fayyfir 2: " . $cRow['container_number'] . (!empty($cRow['number']) ? " (#" . $cRow['number'] . ")" : "") . $lunasInfo;

  // 4. Masukkan ke bb_pembelian_awal
  $stmtInsPa = $conn->prepare("
      INSERT INTO bb_pembelian_awal 
      (kode_batch, tanggal_pembelian, id_bahan, id_supplier, id_kontainer, berat_awal, berat_nota, harga_per_kg, harga_beli_awal, total_modal, sumber_bahan, catatan, status, status_pembayaran, nominal_bayar, created_at)
      VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, 'kontainer', ?, 'load', 'lunas', ?, NOW())
  ");
  $stmtInsPa->bind_param(
    "ssiidddddsd",
    $batch_code,
    $tgl_beli,
    $id_bahan,
    $id_kontainer_post,
    $effective_weight,
    $weight_kirim,
    $hpp_efektif,
    $harga_awal_kg,
    $total_modal,
    $catatan_pa,
    $total_modal
  );

  if ($stmtInsPa->execute()) {
    $stmtInsPa->close();
    // Sinkronisasi data HPP & timbang jika ada
    syncContainerHPP($conn, $id_kontainer_post);
    $_SESSION['success'] = "Kontainer " . htmlspecialchars($cRow['container_number']) . " berhasil ditarik ke stok " . htmlspecialchars($info_bahan['nama_bahan']) . "!";
  } else {
    $err = $stmtInsPa->error;
    $stmtInsPa->close();
    $_SESSION['error'] = "Gagal menarik kontainer: " . $err;
  }

  header("Location: view-detail.php?id=" . $id_bahan);
  exit();
}

// Query untuk Tabel 1: Stok Mandiri (Per Supplier / Truk)
$query_mandiri = "
    SELECT 
        pa.*, 
        s.nama_supplier,
        bpt.id AS timbang_id,
        bpt.berat_sampai,
        bpt.susut_kg,
        bpt.tanggal_timbang,
        bpt.catatan AS catatan_timbang,
        COALESCE(bpp_agg.total_pengeluaran_lain, 0) AS total_pengeluaran_lain,
        COALESCE(bpp_agg.jml_pengeluaran, 0) AS jml_pengeluaran,
        IFNULL(pd_agg.terpakai_produksi, 0) AS terpakai_produksi,
        IFNULL(pnd_agg.terpakai_penampungan, 0) AS terpakai_penampungan
    FROM bb_pembelian_awal pa
    LEFT JOIN bb_supplier s ON pa.id_supplier = s.id
    LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
    LEFT JOIN (
        SELECT id_pembelian, SUM(nominal) AS total_pengeluaran_lain, COUNT(*) AS jml_pengeluaran
        FROM bb_pembelian_pengeluaran
        GROUP BY id_pembelian
    ) bpp_agg ON bpp_agg.id_pembelian = pa.id
    LEFT JOIN (
        SELECT id_pembelian, SUM(berat_masuk) AS terpakai_produksi
        FROM bb_proses_detail
        WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
        GROUP BY id_pembelian
    ) pd_agg ON pd_agg.id_pembelian = pa.id
    LEFT JOIN (
        SELECT id_pembelian, SUM(berat_masuk) AS terpakai_penampungan
        FROM bb_penampungan_detail
        GROUP BY id_pembelian
    ) pnd_agg ON pnd_agg.id_pembelian = pa.id
    WHERE pa.id_bahan = ? AND (pa.status IS NULL OR pa.status != 'selesai_siap_jual')
    AND (pa.id_kontainer IS NULL OR pa.id_kontainer = 0)
    AND (
        COALESCE(bpt.berat_sampai, pa.berat_nota, pa.berat_awal) 
        - IFNULL(pd_agg.terpakai_produksi, 0) 
        - IFNULL(pnd_agg.terpakai_penampungan, 0)
    ) > 0
    ORDER BY pa.tanggal_pembelian DESC, pa.id DESC
";

$stmt = $conn->prepare($query_mandiri);
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$result_mandiri = $stmt->get_result();
$stmt->close();

$list_stok_mandiri = [];
if ($result_mandiri) {
  while ($row = $result_mandiri->fetch_assoc()) {
    $weight_kirim = (float)($row['berat_nota'] ?? $row['berat_awal']);
    $sudah_timbang = ($row['berat_sampai'] !== null && (float)$row['berat_sampai'] > 0);
    $berat_sampai = $sudah_timbang ? (float)$row['berat_sampai'] : 0;
    $effective_weight = $sudah_timbang ? $berat_sampai : $weight_kirim;

    $susut_kg = $sudah_timbang ? round($weight_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($weight_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;

    $terpakai = (float)$row['terpakai_produksi'] + (float)$row['terpakai_penampungan'];
    $sisa = max(0, $effective_weight - $terpakai);

    $harga_awal_kg = (float)($row['harga_beli_awal'] ?? $row['harga_per_kg']);
    $nilai_awal = $weight_kirim * $harga_awal_kg;
    $pengeluaran_lain = (float)$row['total_pengeluaran_lain'];
    $total_modal = ($weight_kirim * $harga_awal_kg) + $pengeluaran_lain;
    $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

    $row['weight_kirim'] = $weight_kirim;
    $row['sudah_timbang'] = $sudah_timbang;
    $row['berat_sampai'] = $berat_sampai;
    $row['effective_weight'] = $effective_weight;
    $row['susut_kg'] = $susut_kg;
    $row['persen_susut'] = $persen_susut;
    $row['terpakai'] = $terpakai;
    $row['sisa'] = $sisa;
    $row['harga_awal_kg'] = $harga_awal_kg;
    $row['nilai_awal'] = $nilai_awal;
    $row['total_modal'] = $total_modal;
    $row['hpp_efektif'] = $hpp_efektif;

    $list_stok_mandiri[] = $row;
  }
}

// Query untuk Tabel 2: Stok Gabungan (Penampungan)
$query_gabungan = "
    SELECT 
        pn.*,
        IFNULL(pnd_agg.total_masuk, 0) as total_masuk,
        IFNULL(pd_agg.terpakai, 0) as terpakai,
        IFNULL(pnd_agg.total_modal, 0) as total_modal,
        CASE 
            WHEN IFNULL(pnd_agg.total_masuk, 0) > 0 THEN IFNULL(pnd_agg.total_modal, 0) / IFNULL(pnd_agg.total_masuk, 0)
            ELSE 0 
        END as hpp_wac
    FROM bb_penampungan pn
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
        WHERE tahap_ke = 0
        GROUP BY id_penampungan
    ) pd_agg ON pd_agg.id_penampungan = pn.id
    WHERE pn.id_bahan = ?
    AND (IFNULL(pnd_agg.total_masuk, 0) - IFNULL(pd_agg.terpakai, 0)) > 0
    ORDER BY pn.created_at DESC
";
$stmt = $conn->prepare($query_gabungan);
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$result_gabungan = $stmt->get_result();
$stmt->close();

// =========================================================================
// DATA KONTAINER FAYYFIR 2
// =========================================================================

// 1. Ambil daftar kontainer lunas Fayyfir 2 yang belum ditarik ke bahan manapun (untuk Modal Dropdown)
$avail_kontainer_fayyfir = [];
$query_avail_kontainer = "
    SELECT 
        c.id,
        c.container_number,
        c.number,
        c.region_name,
        c.lunas_at,
        c.selling_price,
        COALESCE(tw.total_weight, 0) AS total_weight,
        COALESCE(tw.grand_total, 0) AS trx_total,
        COALESCE(exp.fayyfir_expenses, 0) AS fayyfir_expenses,
        COALESCE(supp.supplier_names, '-') AS supplier_names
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
        SELECT t.container_id, GROUP_CONCAT(DISTINCT s.name SEPARATOR ', ') AS supplier_names
        FROM transactions t
        LEFT JOIN suppliers s ON s.id = t.supplier_id
        GROUP BY t.container_id
    ) supp ON supp.container_id = c.id
    WHERE c.status = 'lunas'
      AND c.id NOT IN (
          SELECT pa.id_kontainer 
          FROM bb_pembelian_awal pa 
          WHERE pa.id_kontainer IS NOT NULL
      )
    ORDER BY c.number ASC, c.id DESC
";
$res_avail_ktr = $conn->query($query_avail_kontainer);
if ($res_avail_ktr) {
  while ($r_avail = $res_avail_ktr->fetch_assoc()) {
    $w_kirim = (float)$r_avail['total_weight'];
    $sp = (float)$r_avail['selling_price'];
    $trx = (float)$r_avail['trx_total'];
    $exp_val = (float)$r_avail['fayyfir_expenses'];
    $harga_awal = ($sp > 0) ? $sp : (($w_kirim > 0) ? ($trx + $exp_val) / $w_kirim : 0);
    $nilai_awal = ($sp > 0) ? ($w_kirim * $sp) : ($trx + $exp_val);

    $r_avail['total_weight'] = $w_kirim;
    $r_avail['harga_awal_kg'] = round($harga_awal, 2);
    $r_avail['nilai_awal'] = round($nilai_awal, 2);
    $avail_kontainer_fayyfir[] = $r_avail;
  }
}

// 2. Ambil daftar kontainer lunas yang sudah ditarik ke bahan ini ($id_bahan) untuk Tabel 3
$list_kontainer_lunas = [];
$total_weight_kontainer_lunas = 0;
$total_sisa_kontainer_lunas = 0;
$total_pengeluaran_semua_kontainer = 0;

$query_kontainer_lunas = "
    SELECT
        c.id,
        c.container_number,
        c.number,
        c.region_name,
        c.lunas_at,
        c.selling_price,
        pa.id AS id_pembelian,
        pa.kode_batch,
        COALESCE(tw_agg.total_weight, 0) AS total_weight,
        COALESCE(tw_agg.grand_total, 0)  AS trx_total,
        COALESCE(exp_f.fayyfir_expenses, 0) AS fayyfir_expenses,
        COALESCE(bkp_agg.total_pengeluaran_lain, 0) AS total_pengeluaran_lain,
        COALESCE(bkp_agg.jml_pengeluaran, 0) AS jml_pengeluaran,
        COALESCE(pd_used.terpakai, 0)   AS terpakai,
        COALESCE(pnd_agg.terpakai_penampungan, 0) AS terpakai_penampungan,
        bkt.berat_sampai,
        bkt.susut_kg,
        bkt.tanggal_timbang,
        bkt.catatan AS catatan_timbang
    FROM bb_pembelian_awal pa
    JOIN containers c ON c.id = pa.id_kontainer
    LEFT JOIN (
        SELECT container_id, SUM(weight_kg) AS total_weight, SUM(grand_total) AS grand_total
        FROM transactions
        GROUP BY container_id
    ) tw_agg ON tw_agg.container_id = c.id
    LEFT JOIN (
        SELECT container_id, SUM(amount) AS fayyfir_expenses
        FROM expenses
        GROUP BY container_id
    ) exp_f ON exp_f.container_id = c.id
    LEFT JOIN (
        SELECT id_kontainer, SUM(nominal) AS total_pengeluaran_lain, COUNT(*) AS jml_pengeluaran
        FROM bb_kontainer_pengeluaran
        GROUP BY id_kontainer
    ) bkp_agg ON bkp_agg.id_kontainer = c.id
    LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
    LEFT JOIN (
        SELECT
            COALESCE(pd.id_kontainer, pa2.id_kontainer) AS c_id,
            SUM(pd.berat_masuk) AS terpakai
        FROM bb_proses_detail pd
        LEFT JOIN bb_pembelian_awal pa2 ON pa2.id = pd.id_pembelian
        WHERE pd.tahap_ke = 0 AND pd.status != 'batal' AND pd.id_penampungan IS NULL
        GROUP BY c_id
    ) pd_used ON pd_used.c_id = c.id
    LEFT JOIN (
        SELECT id_pembelian, SUM(berat_masuk) AS terpakai_penampungan
        FROM bb_penampungan_detail
        GROUP BY id_pembelian
    ) pnd_agg ON pnd_agg.id_pembelian = pa.id
    WHERE pa.id_bahan = ?
    ORDER BY COALESCE(c.lunas_at, pa.tanggal_pembelian) DESC, c.id DESC
";

$stmt_ktr = $conn->prepare($query_kontainer_lunas);
$stmt_ktr->bind_param("i", $id_bahan);
$stmt_ktr->execute();
$result_kontainer_lunas = $stmt_ktr->get_result();
$stmt_ktr->close();

if ($result_kontainer_lunas) {
  while ($row_k = $result_kontainer_lunas->fetch_assoc()) {
    $weight_kirim = (float)$row_k['total_weight'];
    $sudah_timbang = ($row_k['berat_sampai'] !== null && (float)$row_k['berat_sampai'] > 0);
    $berat_sampai = $sudah_timbang ? (float)$row_k['berat_sampai'] : 0;
    $effective_weight = $sudah_timbang ? $berat_sampai : $weight_kirim;

    $terpakai_prod = (float)$row_k['terpakai'];
    $terpakai_penampungan = (float)$row_k['terpakai_penampungan'];
    $terpakai = $terpakai_prod + $terpakai_penampungan;
    $sisa = max(0, $effective_weight - $terpakai);
    $row_k['terpakai_prod'] = $terpakai_prod;
    $row_k['terpakai_penampungan'] = $terpakai_penampungan;
    $row_k['terpakai'] = $terpakai;
    $row_k['sisa'] = $sisa;
    $row_k['berat_kirim'] = $weight_kirim;
    $row_k['berat_sampai'] = $berat_sampai;
    $row_k['sudah_timbang'] = $sudah_timbang;

    $susut_kg = $sudah_timbang ? round($weight_kirim - $berat_sampai, 2) : 0;
    $persen_susut = ($weight_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;
    $row_k['susut_kg'] = $susut_kg;
    $row_k['persen_susut'] = $persen_susut;

    $selling_price = (float)$row_k['selling_price'];
    $trx_total = (float)$row_k['trx_total'];
    $fayyfir_exp = (float)$row_k['fayyfir_expenses'];
    $pengeluaran_lain = (float)$row_k['total_pengeluaran_lain'];

    $harga_awal_kg = ($selling_price > 0) ? $selling_price : (($weight_kirim > 0) ? ($trx_total + $fayyfir_exp) / $weight_kirim : 0);
    $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : ($trx_total + $fayyfir_exp);
    $total_modal = $nilai_awal + $pengeluaran_lain;
    $hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;

    $row_k['harga_awal_kg'] = $harga_awal_kg;
    $row_k['nilai_awal'] = $nilai_awal;
    $row_k['total_modal'] = $total_modal;
    $row_k['hpp_efektif'] = $hpp_efektif;

    $list_kontainer_lunas[] = $row_k;
    $total_weight_kontainer_lunas += $effective_weight;
    $total_sisa_kontainer_lunas += $sisa;
    $total_pengeluaran_semua_kontainer += $pengeluaran_lain;
  }
}

// Ambil summary stok bahan dari view bb_v_stok_bahan
$stmt = $conn->prepare("SELECT total_kirim, total_susut_jalan, total_sampai, total_beli, total_proses, total_terjual, stok_tersedia FROM bb_v_stok_bahan WHERE id_bahan = ?");
$stmt->bind_param("i", $id_bahan);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();
$stmt->close();

// =========================================================================
// LOG IN / OUT GENERAL STOK BAHAN (Semua Sumber: Pembelian, Produksi, Penjualan)
// =========================================================================
$general_logs = [];
$general_total_in = 0.0;
$general_total_out = 0.0;

$sqlGeneralLogs = "
    SELECT
        ev.tgl,
        ev.arah,
        ev.sort_ord,
        ev.ref_id,
        ev.kategori,
        ev.referensi,
        ev.keterangan,
        ev.sub_info,
        ev.berat_kirim_raw,
        ev.susut_raw,
        ev.qty_in,
        ev.qty_out
    FROM (
        SELECT
            COALESCE(pa.tanggal_pembelian, DATE(pa.created_at)) AS tgl,
            'IN' AS arah,
            1 AS sort_ord,
            pa.id AS ref_id,
            CASE
                WHEN pa.id_kontainer IS NOT NULL OR pa.sumber_bahan = 'kontainer' THEN 'Pembelian Kontainer'
                WHEN pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR (pa.truk_no_plat IS NOT NULL AND pa.truk_no_plat <> '') THEN 'Pembelian Truk'
                ELSE 'Pembelian Supplier'
            END AS kategori,
            COALESCE(NULLIF(pa.kode_batch, ''), CONCAT('PA-', pa.id)) AS referensi,
            CASE
                WHEN pa.id_kontainer IS NOT NULL OR pa.sumber_bahan = 'kontainer' THEN CONCAT('Kontainer ', COALESCE(c.container_number, '-'), CASE WHEN c.number IS NOT NULL AND c.number <> '' THEN CONCAT(' (#', c.number, ')') ELSE '' END)
                WHEN pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR (pa.truk_no_plat IS NOT NULL AND pa.truk_no_plat <> '') THEN CONCAT('Truk ', COALESCE(NULLIF(pa.truk_no_plat, ''), bt.no_plat, '-'), CASE WHEN COALESCE(NULLIF(pa.truk_nama_supir, ''), bt.nama_supir) IS NOT NULL THEN CONCAT(' - ', COALESCE(NULLIF(pa.truk_nama_supir, ''), bt.nama_supir)) ELSE '' END)
                ELSE COALESCE(s.nama_supplier, s2.name, 'Supplier Mandiri')
            END AS keterangan,
            COALESCE(NULLIF(pa.catatan, ''), '') AS sub_info,
            COALESCE(NULLIF(bpt.berat_kirim, 0), NULLIF(bkt.berat_kirim, 0), tw_pa.total_weight, NULLIF(pa.berat_nota, 0), pa.berat_awal, 0) AS berat_kirim_raw,
            COALESCE(bpt.susut_kg, bkt.susut_kg, 0) AS susut_raw,
            COALESCE(NULLIF(bpt.berat_sampai, 0), NULLIF(bkt.berat_sampai, 0), NULLIF(pa.berat_nota, 0), NULLIF(pa.berat_awal, 0), tw_pa.total_weight, 0) AS qty_in,
            0 AS qty_out
        FROM bb_pembelian_awal pa
        LEFT JOIN containers c ON c.id = pa.id_kontainer
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) AS total_weight
            FROM transactions
            GROUP BY container_id
        ) tw_pa ON tw_pa.container_id = pa.id_kontainer
        LEFT JOIN bb_truk bt ON bt.id = pa.id_truk
        LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
        LEFT JOIN suppliers s2 ON s2.id = pa.id_supplier
        LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = pa.id_kontainer
        WHERE pa.id_bahan = ?

        UNION ALL

        SELECT
            COALESCE(pd.tanggal_proses, DATE(pd.created_at)) AS tgl,
            'OUT' AS arah,
            2 AS sort_ord,
            pd.id AS ref_id,
            'Masuk Produksi' AS kategori,
            COALESCE(NULLIF(pd.kode_produksi, ''), CONCAT('PRD-', pd.id)) AS referensi,
            COALESCE(pm_p.nama_proses, pd.nama_tahap, 'Proses Produksi') AS keterangan,
            CASE
                WHEN pn_p.nama_penampungan IS NOT NULL THEN CONCAT('Sumber: Gabungan Bahan (', pn_p.nama_penampungan, ')')
                WHEN pa_p.kode_batch IS NOT NULL THEN CONCAT('Sumber: Batch ', pa_p.kode_batch)
                WHEN c_p.container_number IS NOT NULL THEN CONCAT('Sumber: Kontainer ', c_p.container_number)
                WHEN bt_p.no_plat IS NOT NULL THEN CONCAT('Sumber: Truk ', bt_p.no_plat)
                ELSE 'Alokasi Produksi Bahan Baku'
            END AS sub_info,
            0 AS berat_kirim_raw,
            0 AS susut_raw,
            0 AS qty_in,
            COALESCE(pd.berat_masuk, 0) AS qty_out
        FROM bb_proses_detail pd
        LEFT JOIN bb_pembelian_awal pa_p ON pa_p.id = pd.id_pembelian
        LEFT JOIN bb_penampungan pn_p ON pn_p.id = pd.id_penampungan
        LEFT JOIN containers c_p ON c_p.id = pd.id_kontainer
        LEFT JOIN bb_truk bt_p ON bt_p.id = pd.id_truk
        LEFT JOIN bb_proses_master pm_p ON pm_p.id = pd.id_proses_master
        WHERE pd.tahap_ke = 0
          AND pd.status <> 'batal'
          AND (
              pa_p.id_bahan = ?
              OR (pd.id_pembelian IS NULL AND pn_p.id_bahan = ?)
              OR (pd.id_pembelian IS NULL AND pd.id_penampungan IS NULL AND pd.id_kontainer IS NOT NULL
                  AND (SELECT pa_k.id_bahan FROM bb_pembelian_awal pa_k WHERE pa_k.id_kontainer = pd.id_kontainer LIMIT 1) = ?)
              OR (pd.id_pembelian IS NULL AND pd.id_penampungan IS NULL AND pd.id_kontainer IS NULL AND pm_p.id_bahan = ?)
          )

        UNION ALL

        SELECT
            COALESCE(pj.invoice_date, pj.tanggal_pengiriman, pj.tanggal_jual, DATE(pj.created_at)) AS tgl,
            'OUT' AS arah,
            3 AS sort_ord,
            pj.id AS ref_id,
            CASE WHEN pj.jenis_transaksi = 'export' THEN 'Penjualan Export' ELSE 'Penjualan Lokal' END AS kategori,
            COALESCE(NULLIF(pj.no_invoice, ''), CONCAT('PJ-', pj.id)) AS referensi,
            CONCAT('Buyer: ', COALESCE(b.nama_buyer, '-')) AS keterangan,
            CASE
                WHEN pj.sumber_detail_label IS NOT NULL AND pj.sumber_detail_label <> '' THEN CONCAT('Sumber: ', pj.sumber_detail_label)
                ELSE ''
            END AS sub_info,
            0 AS berat_kirim_raw,
            0 AS susut_raw,
            0 AS qty_in,
            CASE
                WHEN pj.jenis_transaksi = 'export' THEN COALESCE(pj.qty, pj.berat_jual, 0)
                ELSE COALESCE(pj.jumlah_dikirim, pj.berat_jual, 0)
            END AS qty_out
        FROM bb_penjualan pj
        LEFT JOIN bb_buyer b ON b.id = pj.id_buyer
        WHERE pj.sumber_barang = 'stok_bahan'
          AND pj.id_bahan = ?
    ) ev
    ORDER BY ev.tgl ASC, ev.sort_ord ASC, ev.ref_id ASC
";

$stmtLog = $conn->prepare($sqlGeneralLogs);
if ($stmtLog) {
  $stmtLog->bind_param("iiiiii", $id_bahan, $id_bahan, $id_bahan, $id_bahan, $id_bahan, $id_bahan);
  $stmtLog->execute();
  $resLog = $stmtLog->get_result();
  $runningSaldo = 0.0;
  $satUnit = $info_bahan['satuan'] ?? 'Kg';
  while ($lg = $resLog->fetch_assoc()) {
    $qIn = (float)$lg['qty_in'];
    $qOut = (float)$lg['qty_out'];
    $susutVal = (float)($lg['susut_raw'] ?? 0);
    $kirimVal = (float)($lg['berat_kirim_raw'] ?? 0);
    if ($lg['arah'] === 'IN' && $susutVal > 0) {
      $lg['sub_info'] = 'Kirim: ' . format_angka_bersih($kirimVal) . ' ' . $satUnit . ' | Susut Jalan: -' . format_angka_bersih($susutVal) . ' ' . $satUnit;
    }
    $general_total_in += $qIn;
    $general_total_out += $qOut;
    $runningSaldo = round($runningSaldo + $qIn - $qOut, 2);
    $lg['qty_in'] = $qIn;
    $lg['qty_out'] = $qOut;
    $lg['saldo_setelah'] = $runningSaldo;
    $general_logs[] = $lg;
  }
  $stmtLog->close();
}
$general_logs_desc = array_reverse($general_logs);

$activeMenu = "stok-bahan";
$activeModule = "Detail Stok Bahan";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <!-- Breadcrumb & Back Button -->
  <div class="mb-6">
    <a href="index.php" class="inline-flex items-center gap-2 text-sm text-blue-600 hover:text-blue-800 transition-colors">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
      </svg>
      Kembali ke Stok Bahan
    </a>
  </div>

  <!-- Flash Messages Feedback -->
  <?php if (!empty($_SESSION['success'])): ?>
    <div class="mb-6 bg-emerald-50 border border-emerald-200 text-emerald-800 p-4 rounded-2xl flex items-center justify-between shadow-xs animate-in fade-in duration-200">
      <div class="flex items-center gap-3">
        <span class="p-2 bg-emerald-100 text-emerald-600 rounded-xl">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
          </svg>
        </span>
        <p class="text-sm font-semibold"><?= htmlspecialchars($_SESSION['success']) ?></p>
      </div>
      <button onclick="this.parentElement.remove()" class="text-emerald-500 hover:text-emerald-700 p-1">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>
    <?php unset($_SESSION['success']); ?>
  <?php endif; ?>

  <?php if (!empty($_SESSION['error'])): ?>
    <div class="mb-6 bg-rose-50 border border-rose-200 text-rose-800 p-4 rounded-2xl flex items-center justify-between shadow-xs animate-in fade-in duration-200">
      <div class="flex items-center gap-3">
        <span class="p-2 bg-rose-100 text-rose-600 rounded-xl">
          <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
        </span>
        <p class="text-sm font-semibold"><?= htmlspecialchars($_SESSION['error']) ?></p>
      </div>
      <button onclick="this.parentElement.remove()" class="text-rose-500 hover:text-rose-700 p-1">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>
    <?php unset($_SESSION['error']); ?>
  <?php endif; ?>

  <!-- Header -->
  <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-6 mb-8">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
      <div class="flex items-center gap-4">
        <div class="p-3 bg-yellow-100 rounded-2xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-8 h-8 text-yellow-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </div>
        <div>
          <h1 class="text-2xl font-bold text-gray-900"><?= htmlspecialchars($info_bahan['nama_bahan']) ?></h1>
          <p class="text-gray-500">Rincian Pembelian dan Sisa Stok Mentah (Satuan: <?= htmlspecialchars($info_bahan['satuan']) ?>)</p>
        </div>
      </div>
    </div>
  </div>

  <!-- Cards Informasi Stok Bahan (Neraca Stok & Susut di Jalan) -->
  <?php if ($summary): ?>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
      <!-- Card 1: Sisa Stok (Belum Masuk Produksi) -->
      <div class="bg-white p-5 rounded-2xl shadow-sm border border-emerald-200 relative overflow-hidden transition hover:shadow-md">
        <div class="flex items-center justify-between mb-3">
          <span class="text-xs font-bold uppercase tracking-wider text-emerald-800 bg-emerald-50 px-2.5 py-1 rounded-lg border border-emerald-200">
            Sisa Stok Belum Produksi
          </span>
          <div class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center font-bold shadow-xs">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
            </svg>
          </div>
        </div>
        <div class="mt-2">
          <div class="text-3xl font-extrabold text-emerald-700">
            <?= format_angka_bersih($summary['stok_tersedia']); ?>
            <span class="text-sm font-semibold text-emerald-600/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span>
          </div>
          <p class="text-xs text-gray-500 mt-2 flex items-center gap-1.5">
            <span class="w-2 h-2 rounded-full bg-emerald-500 inline-block"></span>
            Stok fisik siap pakai saat ini di gudang
          </p>
        </div>
      </div>

      <!-- Card 2: Stok Masuk Produksi -->
      <div class="bg-white p-5 rounded-2xl shadow-sm border border-amber-200 relative overflow-hidden transition hover:shadow-md">
        <div class="flex items-center justify-between mb-3">
          <span class="text-xs font-bold uppercase tracking-wider text-amber-800 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200">
            Stok Masuk Produksi
          </span>
          <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center font-bold shadow-xs">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
            </svg>
          </div>
        </div>
        <div class="mt-2">
          <div class="text-3xl font-extrabold text-amber-700">
            <?= format_angka_bersih($summary['total_proses']); ?>
            <span class="text-sm font-semibold text-amber-600/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span>
          </div>
          <p class="text-xs text-gray-500 mt-2 flex items-center gap-1.5">
            <span class="w-2 h-2 rounded-full bg-amber-500 inline-block"></span>
            Total bahan telah dialokasikan ke proses batch
          </p>
        </div>
      </div>

      <!-- Card 3: Susut di Jalan -->
      <div class="bg-white p-5 rounded-2xl shadow-sm border border-rose-200 relative overflow-hidden transition hover:shadow-md">
        <div class="flex items-center justify-between mb-3">
          <span class="text-xs font-bold uppercase tracking-wider text-rose-800 bg-rose-50 px-2.5 py-1 rounded-lg border border-rose-200">
            Susut di Jalan
          </span>
          <div class="w-10 h-10 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center font-bold shadow-xs">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6" />
            </svg>
          </div>
        </div>
        <div class="mt-2">
          <div class="text-3xl font-extrabold text-rose-600">
            <?= ($summary['total_susut_jalan'] > 0 ? '-' : '') . format_angka_bersih($summary['total_susut_jalan']); ?>
            <span class="text-sm font-semibold text-rose-500/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span>
          </div>
          <p class="text-xs text-gray-500 mt-2 flex items-center gap-1.5">
            <span class="w-2 h-2 rounded-full bg-rose-500 inline-block"></span>
            Penyusutan bobot selama pengiriman ke gudang
          </p>
        </div>
      </div>

      <!-- Card 4: Total Kedatangan Bersih (Netto) -->
      <div class="bg-white p-5 rounded-2xl shadow-sm border border-indigo-200 relative overflow-hidden transition hover:shadow-md">
        <div class="flex items-center justify-between mb-3">
          <span class="text-xs font-bold uppercase tracking-wider text-indigo-800 bg-indigo-50 px-2.5 py-1 rounded-lg border border-indigo-200">
            Netto Masuk Gudang
          </span>
          <div class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center font-bold shadow-xs">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
          </div>
        </div>
        <div class="mt-2">
          <div class="text-3xl font-extrabold text-indigo-800">
            <?= format_angka_bersih($summary['total_sampai']); ?>
            <span class="text-sm font-semibold text-indigo-600/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span>
          </div>
          <p class="text-xs text-gray-500 mt-2 flex items-center gap-1.5">
            <span class="w-2 h-2 rounded-full bg-indigo-400 inline-block"></span>
            Total Beli Awal: <strong><?= format_angka_bersih($summary['total_kirim']); ?> <?= htmlspecialchars($info_bahan['satuan']) ?></strong>
          </p>
        </div>
      </div>
    </div>

    <!-- Banner Penjelas Neraca Stok -->
    <div class="bg-amber-50/70 border border-amber-200 text-amber-900 rounded-xl p-3.5 mb-8 text-xs flex flex-col md:flex-row md:items-center justify-between gap-2 shadow-2xs">
      <div class="flex items-center gap-2">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-amber-700 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <span>
          <strong>Rumus Neraca Bahan:</strong>
          Total Beli (<?= format_angka_bersih($summary['total_kirim']); ?>) - Susut Jalan (<?= format_angka_bersih($summary['total_susut_jalan']); ?>) =
          <strong>Netto Tiba Gudang (<?= format_angka_bersih($summary['total_sampai']); ?> <?= htmlspecialchars($info_bahan['satuan']) ?>)</strong>
        </span>
      </div>
      <div class="text-gray-700">
        Netto Gudang (<?= format_angka_bersih($summary['total_sampai']); ?>) =
        <strong>Produksi (<?= format_angka_bersih($summary['total_proses']); ?>)</strong> +
        <strong>Terjual (<?= format_angka_bersih($summary['total_terjual'] ?? 0); ?>)</strong> +
        <strong>Sisa Stok (<?= format_angka_bersih($summary['stok_tersedia']); ?>)</strong>
      </div>
    </div>
  <?php endif; ?>

  <!-- Section Tables -->
  <div class="grid grid-cols-1 gap-12">

    <!-- Tabel 1: Stok Mandiri (Per Supplier / Truk) -->
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
      <div class="p-5 bg-gray-50 border-b border-gray-100 flex justify-between items-center flex-wrap gap-4">
        <div>
          <h3 class="font-bold text-gray-800 text-lg">1. Stok Mandiri (Per Supplier / Truk)</h3>
          <p class="text-xs text-gray-500">Bahan dari supplier atau truk dengan pencatatan timbang ulang dan biaya kedatangan gudang.</p>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-gray-800 text-yellow-400">
            <tr>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">Sumber / Batch</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">Tgl Beli</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Berat Kirim</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Berat Sampai</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Susut Jalan</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Terpakai</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Sisa Stok</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Harga Awal / Kg</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Pengeluaran Lain</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">HPP Efektif / Kg</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-center">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <?php if (!empty($list_stok_mandiri)): ?>
              <?php foreach ($list_stok_mandiri as $row):
                $weight_kirim = (float)($row['weight_kirim'] ?? ($row['berat_nota'] ?? $row['berat_awal']));
                $sudah_timbang = !empty($row['sudah_timbang']);
                $berat_sampai = (float)($row['berat_sampai'] ?? 0);
                $effective_weight = (float)($row['effective_weight'] ?? ($sudah_timbang ? $berat_sampai : $weight_kirim));

                $susut_kg = (float)($row['susut_kg'] ?? 0);
                $persen_susut = (float)($row['persen_susut'] ?? 0);

                $terpakai = (float)($row['terpakai'] ?? 0);
                $sisa = (float)($row['sisa'] ?? 0);

                $harga_awal_kg = (float)($row['harga_awal_kg'] ?? 0);
                $nilai_awal = (float)($row['nilai_awal'] ?? 0);
                $pengeluaran_lain = (float)($row['total_pengeluaran_lain'] ?? 0);
                $total_modal = (float)($row['total_modal'] ?? 0);
                $hpp_efektif = (float)($row['hpp_efektif'] ?? 0);

                $is_truk = (($row['sumber_bahan'] ?? 'supplier') === 'truk');
                $sumber_nama = $is_truk
                  ? (($row['truk_no_plat'] ?: 'Truk') . (!empty($row['truk_nama_supir']) ? ' (' . $row['truk_nama_supir'] . ')' : ''))
                  : ($row['nama_supplier'] ?: '-');
              ?>
                <tr class="hover:bg-gray-50 transition whitespace-nowrap">
                  <!-- Sumber / Batch -->
                  <td class="px-5 py-4">
                    <div class="font-bold text-gray-900 flex items-center gap-1.5">
                      <?php if ($is_truk): ?>
                        <span class="text-base" role="img" aria-label="Truk">🚛</span>
                        <span><?= htmlspecialchars($row['truk_no_plat'] ?: 'Truk') ?></span>
                        <?php if (!empty($row['truk_nama_supir'])): ?>
                          <span class="text-xs text-gray-500 font-normal">(<?= htmlspecialchars($row['truk_nama_supir']) ?>)</span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span class="text-base" role="img" aria-label="Supplier">🏪</span>
                        <span><?= htmlspecialchars($row['nama_supplier'] ?: '-') ?></span>
                      <?php endif; ?>
                    </div>
                    <div class="text-[10px] text-gray-400 mt-0.5 flex items-center gap-1">
                      <span>Batch: <?= htmlspecialchars($row['kode_batch'] ?: '-') ?></span>
                      <?php if ($is_truk && !empty($row['truk_wilayah'])): ?>
                        <span>&bull; <?= htmlspecialchars($row['truk_wilayah']) ?></span>
                      <?php endif; ?>
                    </div>
                  </td>

                  <!-- Tanggal Beli -->
                  <td class="px-5 py-4 text-gray-600 text-xs">
                    <?= htmlspecialchars(format_tanggal($row['tanggal_pembelian'])) ?>
                  </td>

                  <!-- Berat Kirim (Awal) -->
                  <td class="px-5 py-4 text-right text-gray-700 font-medium">
                    <?= number_format($weight_kirim, 0, ',', '.') ?> kg
                  </td>

                  <!-- Berat Sampai -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($sudah_timbang): ?>
                      <div class="font-bold text-indigo-700"><?= number_format($berat_sampai, 0, ',', '.') ?> kg</div>
                      <div class="text-[10px] text-emerald-600 font-medium">Sudah ditimbang</div>
                    <?php else: ?>
                      <span class="px-2 py-0.5 rounded text-[11px] font-semibold bg-amber-50 text-amber-700 border border-amber-200">
                        Belum Ditimbang
                      </span>
                    <?php endif; ?>
                  </td>

                  <!-- Susut Jalan -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($sudah_timbang): ?>
                      <div class="font-bold text-rose-600">-<?= number_format($susut_kg, 0, ',', '.') ?> kg</div>
                      <div class="text-[10px] text-rose-500 font-semibold">(<?= number_format($persen_susut, 2, ',', '.') ?>%)</div>
                    <?php else: ?>
                      <span class="text-gray-400 text-xs">-</span>
                    <?php endif; ?>
                  </td>

                  <!-- Terpakai -->
                  <td class="px-5 py-4 text-right">
                    <div class="font-medium text-amber-600"><?= number_format($terpakai, 0, ',', '.') ?> kg</div>
                    <div class="text-[10px] text-gray-400">Prod: <?= number_format($row['terpakai_produksi'], 0, ',', '.') ?> | Gab: <?= number_format($row['terpakai_penampungan'], 0, ',', '.') ?></div>
                  </td>

                  <!-- Sisa Stok -->
                  <td class="px-5 py-4 text-right">
                    <span class="px-2.5 py-1 rounded-lg font-bold text-xs <?= $sisa > 0 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-gray-100 text-gray-500' ?>">
                      <?= number_format($sisa, 0, ',', '.') ?> kg
                    </span>
                  </td>

                  <!-- Harga Awal / Kg -->
                  <td class="px-5 py-4 text-right text-gray-600">
                    Rp <?= number_format($harga_awal_kg, 0, ',', '.') ?>
                  </td>

                  <!-- Pengeluaran Lain -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($pengeluaran_lain > 0): ?>
                      <div class="font-bold text-purple-700">Rp <?= number_format($pengeluaran_lain, 0, ',', '.') ?></div>
                      <div class="text-[10px] text-purple-500"><?= (int)$row['jml_pengeluaran'] ?> biaya dicatat</div>
                    <?php else: ?>
                      <span class="text-gray-400 text-xs italic">Rp 0</span>
                    <?php endif; ?>
                  </td>

                  <!-- HPP Efektif / Kg -->
                  <td class="px-5 py-4 text-right">
                    <div class="font-bold text-gray-900">Rp <?= number_format($hpp_efektif, 0, ',', '.') ?></div>
                    <?php if ($hpp_efektif > $harga_awal_kg): ?>
                      <div class="text-[10px] text-emerald-600 font-medium">+Rp <?= number_format($hpp_efektif - $harga_awal_kg, 0, ',', '.') ?>/kg</div>
                    <?php endif; ?>
                  </td>

                  <!-- Aksi -->
                  <td class="px-5 py-4 text-center">
                    <div class="inline-flex items-center gap-1.5">
                      <a href="detail-pembelian.php?id=<?= (int)$row['id'] ?>&id_bahan=<?= $id_bahan ?>"
                        class="px-2.5 py-1.5 bg-indigo-50 text-indigo-700 hover:bg-indigo-100 border border-indigo-200 rounded-lg text-xs font-bold transition flex items-center gap-1 shadow-sm"
                        title="Buka Halaman Detail Rincian Pembelian">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                        </svg>
                        <span>Detail</span>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="11" class="px-6 py-10 text-center text-gray-400 italic">Tidak ada stok mandiri yang tersedia.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tabel 2: Stok Gabungan (Penampungan) -->
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
      <div class="p-5 bg-gray-50 border-b border-gray-100 flex justify-between items-center flex-wrap gap-4">
        <div>
          <h3 class="font-bold text-gray-800 text-lg">2. Stok Gabungan (Penampungan)</h3>
          <p class="text-xs text-gray-500">Bahan yang telah dicampur ke dalam wadah penampungan dengan perhitungan HPP sistem WAC (Weighted Average Cost).</p>
        </div>
        <button onclick="openGabungModal()" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold shadow-sm transition-all flex items-center gap-1.5">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
          </svg>
          GABUNGKAN BAHAN
        </button>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-gray-800 text-yellow-400">
            <tr>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">Nama Penampungan</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">Tgl Dibuat</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Total Masuk</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Terpakai (Prod)</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Sisa Stok</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Total Modal Bahan</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">HPP Acuan (WAC) / Kg</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-center">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <?php if ($result_gabungan && $result_gabungan->num_rows > 0): ?>
              <?php while ($row = $result_gabungan->fetch_assoc()):
                $sisa = max(0, $row['total_masuk'] - $row['terpakai']);
              ?>
                <tr class="hover:bg-gray-50 transition whitespace-nowrap">
                  <td class="px-5 py-4 font-bold text-emerald-700">
                    <div class="flex items-center gap-2">
                      <span class="text-base" role="img" aria-label="Penampungan">🥣</span>
                      <span><?= htmlspecialchars($row['nama_penampungan']) ?></span>
                    </div>
                  </td>
                  <td class="px-5 py-4 text-gray-500 text-xs"><?= date('d/m/Y', strtotime($row['created_at'])) ?></td>
                  <td class="px-5 py-4 text-right text-gray-700 font-medium"><?= number_format($row['total_masuk'], 0, ',', '.') ?> kg</td>
                  <td class="px-5 py-4 text-right text-amber-600 font-medium"><?= number_format($row['terpakai'], 0, ',', '.') ?> kg</td>
                  <td class="px-5 py-4 text-right">
                    <span class="px-2.5 py-1 rounded-lg font-bold text-xs bg-emerald-50 text-emerald-700 border border-emerald-200">
                      <?= number_format($sisa, 0, ',', '.') ?> kg
                    </span>
                  </td>
                  <td class="px-5 py-4 text-right font-medium text-gray-800">
                    Rp <?= number_format($row['total_modal'], 0, ',', '.') ?>
                  </td>
                  <td class="px-5 py-4 text-right">
                    <div class="font-bold text-indigo-700">Rp <?= number_format(round($row['hpp_wac']), 0, ',', '.') ?> <span class="text-xs font-normal text-gray-500">/kg</span></div>
                    <div class="text-[10px] text-emerald-600 font-medium">Metode WAC</div>
                  </td>
                  <td class="px-5 py-4 text-center">
                    <button type="button" onclick="showPenampunganDetail(<?= (int)$row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_penampungan'])) ?>')"
                      class="px-3 py-1.5 bg-indigo-50 text-indigo-700 hover:bg-indigo-100 border border-indigo-200 rounded-lg text-xs font-bold transition inline-flex items-center gap-1 shadow-sm"
                      title="Lihat Rincian Komposisi & Perhitungan WAC">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                      </svg>
                      <span>Detail WAC</span>
                    </button>
                  </td>
                </tr>
              <?php endwhile; ?>
            <?php else: ?>
              <tr>
                <td colspan="8" class="px-6 py-10 text-center text-gray-400 italic">Belum ada bahan yang digabungkan.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tabel 3: Stok Kontainer Lunas Fayyfir 2 (Berlaku untuk Semua Bahan) -->
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
      <div class="p-5 bg-gradient-to-r from-slate-900 via-indigo-950 to-slate-900 text-white flex justify-between items-center flex-wrap gap-4 border-b border-indigo-900/40">
        <div>
          <div class="flex items-center gap-2 mb-1">
            <h3 class="font-bold text-lg text-white">3. Stok dari Kontainer Lunas (Fayyfir 2)</h3>
          </div>
          <p class="text-xs text-indigo-200">Kontainer Fayyfir 2 yang telah ditarik ke dalam stok <?= htmlspecialchars($info_bahan['nama_bahan']) ?>.</p>
        </div>
        <div class="flex items-center gap-3 flex-wrap">
          <span class="text-xs bg-white/10 border border-white/10 px-3 py-2 rounded-xl text-white font-medium">
            Total: <b><?= count($list_kontainer_lunas) ?></b> Kontainer
          </span>
          <button type="button" onclick="openModalAmbilKontainer()" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold shadow-sm transition-all flex items-center gap-2 border border-indigo-400/30">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
            </svg>
            Ambil dari Kontainer Fayyfir 2
          </button>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-sm text-left">
          <thead class="bg-gray-800 text-yellow-400">
            <tr>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">No. Kontainer</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs">Tgl Lunas</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Berat Kirim</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Berat Sampai</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Susut Jalan</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Terpakai</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Sisa Stok</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Harga Awal / Kg</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">Pengeluaran Lain</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-right">HPP Efektif / Kg</th>
              <th class="px-5 py-4 font-semibold uppercase tracking-wider text-xs text-center">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <?php if (!empty($list_kontainer_lunas)): ?>
              <?php foreach ($list_kontainer_lunas as $ktr): ?>
                <tr class="hover:bg-slate-50 transition whitespace-nowrap">
                  <!-- Kontainer -->
                  <td class="px-5 py-4">
                    <div class="font-bold text-gray-900 flex items-center gap-1.5">
                      <span><?= htmlspecialchars($ktr['container_number']) ?></span>
                      <?php if (!empty($ktr['number'])): ?>
                        <span class="px-1.5 py-0.5 rounded text-[11px] font-semibold bg-gray-100 text-gray-700">#<?= htmlspecialchars($ktr['number']) ?></span>
                      <?php endif; ?>
                    </div>
                    <?php if (!empty($ktr['region_name'])): ?>
                      <div class="text-[11px] text-gray-400 mt-0.5"><?= htmlspecialchars($ktr['region_name']) ?></div>
                    <?php endif; ?>
                  </td>

                  <!-- Tgl Lunas -->
                  <td class="px-5 py-4 text-gray-600 text-xs">
                    <?= !empty($ktr['lunas_at']) ? date('d/m/Y', strtotime($ktr['lunas_at'])) : '-' ?>
                  </td>

                  <!-- Berat Kirim -->
                  <td class="px-5 py-4 text-right text-gray-700 font-medium">
                    <?= number_format($ktr['berat_kirim'], 0, ',', '.') ?> kg
                  </td>

                  <!-- Berat Sampai -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($ktr['sudah_timbang']): ?>
                      <div class="font-bold text-indigo-700"><?= number_format($ktr['berat_sampai'], 0, ',', '.') ?> kg</div>
                      <div class="text-[10px] text-emerald-600 font-medium">Sudah ditimbang</div>
                    <?php else: ?>
                      <span class="px-2 py-0.5 rounded text-[11px] font-semibold bg-amber-50 text-amber-700 border border-amber-200">
                        Belum Ditimbang
                      </span>
                    <?php endif; ?>
                  </td>

                  <!-- Susut Jalan -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($ktr['sudah_timbang']): ?>
                      <div class="font-bold text-rose-600">-<?= number_format($ktr['susut_kg'], 0, ',', '.') ?> kg</div>
                      <div class="text-[10px] text-rose-500 font-semibold">(<?= number_format($ktr['persen_susut'], 2, ',', '.') ?>%)</div>
                    <?php else: ?>
                      <span class="text-gray-400 text-xs">-</span>
                    <?php endif; ?>
                  </td>

                  <!-- Terpakai -->
                  <td class="px-5 py-4 text-right text-amber-600 font-medium">
                    <?= number_format($ktr['terpakai'], 0, ',', '.') ?> kg
                  </td>

                  <!-- Sisa Stok -->
                  <td class="px-5 py-4 text-right">
                    <span class="px-2.5 py-1 rounded-lg font-bold text-xs <?= $ktr['sisa'] > 0 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-gray-100 text-gray-500' ?>">
                      <?= number_format($ktr['sisa'], 0, ',', '.') ?> kg
                    </span>
                  </td>

                  <!-- Harga Awal / Kg -->
                  <td class="px-5 py-4 text-right text-gray-600">
                    Rp <?= number_format($ktr['harga_awal_kg'], 0, ',', '.') ?>
                  </td>

                  <!-- Pengeluaran Lain -->
                  <td class="px-5 py-4 text-right">
                    <?php if ($ktr['total_pengeluaran_lain'] > 0): ?>
                      <div class="font-bold text-purple-700">Rp <?= number_format($ktr['total_pengeluaran_lain'], 0, ',', '.') ?></div>
                      <div class="text-[10px] text-purple-500"><?= $ktr['jml_pengeluaran'] ?> biaya dicatat</div>
                    <?php else: ?>
                      <span class="text-gray-400 text-xs italic">Rp 0</span>
                    <?php endif; ?>
                  </td>

                  <!-- HPP Efektif / Kg -->
                  <td class="px-5 py-4 text-right">
                    <div class="font-bold text-gray-900">Rp <?= number_format($ktr['hpp_efektif'], 0, ',', '.') ?></div>
                    <?php if ($ktr['hpp_efektif'] > $ktr['harga_awal_kg']): ?>
                      <div class="text-[10px] text-emerald-600 font-medium">+Rp <?= number_format($ktr['hpp_efektif'] - $ktr['harga_awal_kg'], 0, ',', '.') ?>/kg</div>
                    <?php endif; ?>
                  </td>

                  <!-- Aksi -->
                  <td class="px-5 py-4 text-center">
                    <div class="inline-flex items-center gap-1.5">
                      <a href="detail-kontainer.php?id=<?= (int)$ktr['id'] ?>&id_bahan=<?= $id_bahan ?>"
                        class="px-2.5 py-1.5 bg-indigo-50 text-indigo-700 hover:bg-indigo-100 border border-indigo-200 rounded-lg text-xs font-bold transition flex items-center gap-1 shadow-sm"
                        title="Buka Halaman Detail Rincian Kontainer">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                        </svg>
                        <span>Detail</span>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="11" class="px-6 py-12 text-center">
                  <div class="max-w-md mx-auto text-center">
                    <div class="w-12 h-12 bg-indigo-50 text-indigo-500 rounded-2xl flex items-center justify-center mx-auto mb-3">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                      </svg>
                    </div>
                    <p class="font-bold text-gray-800 text-sm mb-1">Belum Ada Kontainer Fayyfir 2 yang Ditarik</p>
                    <p class="text-xs text-gray-400 mb-4">Kontainer lunas dari Fayyfir 2 tidak masuk secara otomatis. Anda dapat memasukkannya secara manual ke stok <?= htmlspecialchars($info_bahan['nama_bahan']) ?>.</p>
                    <button type="button" onclick="openModalAmbilKontainer()" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold shadow-sm transition inline-flex items-center gap-1.5">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                      </svg>
                      + Ambil dari Kontainer Fayyfir 2
                    </button>
                  </div>
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  </div>

  <!-- 4. Log IN / OUT Stok Bahan (General) -->
  <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden mt-12">
    <div class="p-5 bg-gray-50 border-b border-gray-100 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
      <div>
        <h3 class="font-bold text-gray-800 text-lg">4. Log IN / OUT Stok Bahan (General)</h3>
        <p class="text-xs text-gray-500">Riwayat mutasi masuk &amp; keluar bahan secara menyeluruh (Pembelian Kontainer/Truk/Supplier, Produksi, dan Penjualan Lokal/Export).</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <span class="px-3 py-1 rounded-full text-xs font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
          Total IN: +<?= format_angka_bersih($general_total_in) ?> <?= htmlspecialchars($info_bahan['satuan']) ?>
        </span>
        <span class="px-3 py-1 rounded-full text-xs font-bold bg-rose-100 text-rose-800 border border-rose-200">
          Total OUT: -<?= format_angka_bersih($general_total_out) ?> <?= htmlspecialchars($info_bahan['satuan']) ?>
        </span>
        <span class="px-3 py-1 rounded-full text-xs font-bold bg-indigo-100 text-indigo-800 border border-indigo-200">
          Saldo Akhir: <?= format_angka_bersih(round($general_total_in - $general_total_out, 2)) ?> <?= htmlspecialchars($info_bahan['satuan']) ?>
        </span>
      </div>
    </div>

    <div class="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3 bg-white">
      <div class="flex flex-wrap items-center gap-2.5 flex-1">
        <input type="text" id="generalLogSearch" oninput="filterGeneralStockLog()"
          placeholder="Cari tanggal, kode batch/invoice, buyer, kontainer, keterangan..."
          class="w-full sm:w-72 px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-indigo-400 outline-none">
        <select id="generalLogArahFilter" onchange="filterGeneralStockLog()" class="px-3 py-2 border border-gray-300 rounded-xl text-xs bg-white">
          <option value="">Semua Arah (IN &amp; OUT)</option>
          <option value="IN">Masuk (IN)</option>
          <option value="OUT">Keluar (OUT)</option>
        </select>
        <select id="generalLogKategoriFilter" onchange="filterGeneralStockLog()" class="px-3 py-2 border border-gray-300 rounded-xl text-xs bg-white">
          <option value="">Semua Kategori</option>
          <option value="Pembelian Kontainer">Pembelian Kontainer</option>
          <option value="Pembelian Truk">Pembelian Truk</option>
          <option value="Pembelian Supplier">Pembelian Supplier</option>
          <option value="Masuk Produksi">Masuk Produksi</option>
          <option value="Penjualan Lokal">Penjualan Lokal</option>
          <option value="Penjualan Export">Penjualan Export</option>
        </select>
      </div>
      <span id="generalLogCountInfo" class="text-xs text-gray-500">
        Menampilkan <?= count($general_logs_desc) ?> transaksi
      </span>
    </div>

    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-xs text-gray-700">
        <thead class="bg-gray-100 text-gray-700 uppercase">
          <tr class="whitespace-nowrap">
            <th class="px-4 py-3 text-left">No</th>
            <th class="px-4 py-3 text-left">Tanggal</th>
            <th class="px-4 py-3 text-center">Tipe</th>
            <th class="px-4 py-3 text-left">Kategori</th>
            <th class="px-4 py-3 text-left">Referensi / Kode</th>
            <th class="px-4 py-3 text-left">Keterangan</th>
            <th class="px-4 py-3 text-right">Masuk (+)</th>
            <th class="px-4 py-3 text-right">Keluar (-)</th>
            <th class="px-4 py-3 text-right">Saldo</th>
          </tr>
        </thead>
        <tbody id="generalLogTableBody" class="divide-y divide-gray-100 bg-white">
          <?php if (empty($general_logs_desc)): ?>
            <tr>
              <td colspan="9" class="px-6 py-10 text-center text-gray-400">
                Belum ada log pergerakan masuk atau keluar untuk bahan ini.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($general_logs_desc as $idx => $lg):
              $isIn = ($lg['arah'] === 'IN');
              $tglFmt = !empty($lg['tgl']) ? date('d/m/Y', strtotime($lg['tgl'])) : '-';
              $searchBlob = strtolower(trim($tglFmt . ' ' . $lg['arah'] . ' ' . $lg['kategori'] . ' ' . $lg['referensi'] . ' ' . $lg['keterangan'] . ' ' . $lg['sub_info']));
            ?>
              <tr class="general-log-row hover:bg-gray-50 transition"
                data-arah="<?= htmlspecialchars($lg['arah']) ?>"
                data-kategori="<?= htmlspecialchars($lg['kategori']) ?>"
                data-search="<?= htmlspecialchars($searchBlob) ?>">
                <td class="px-4 py-3 text-gray-500 font-mono"><?= $idx + 1 ?></td>
                <td class="px-4 py-3 whitespace-nowrap font-mono"><?= htmlspecialchars($tglFmt) ?></td>
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <?php if ($isIn): ?>
                    <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">IN</span>
                  <?php else: ?>
                    <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-100 text-rose-800 border border-rose-200">OUT</span>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 whitespace-nowrap font-semibold text-gray-800"><?= htmlspecialchars($lg['kategori']) ?></td>
                <td class="px-4 py-3 whitespace-nowrap font-mono text-indigo-700 font-semibold"><?= htmlspecialchars($lg['referensi']) ?></td>
                <td class="px-4 py-3">
                  <div class="font-medium text-gray-900"><?= htmlspecialchars($lg['keterangan']) ?></div>
                  <?php if (!empty($lg['sub_info'])): ?>
                    <div class="text-[11px] text-gray-500 mt-0.5"><?= htmlspecialchars($lg['sub_info']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 text-right whitespace-nowrap font-mono font-bold text-emerald-700">
                  <?= $lg['qty_in'] > 0 ? ('+' . format_angka_bersih($lg['qty_in']) . ' ' . htmlspecialchars($info_bahan['satuan'])) : '-' ?>
                </td>
                <td class="px-4 py-3 text-right whitespace-nowrap font-mono font-bold text-rose-700">
                  <?= $lg['qty_out'] > 0 ? ('-' . format_angka_bersih($lg['qty_out']) . ' ' . htmlspecialchars($info_bahan['satuan'])) : '-' ?>
                </td>
                <td class="px-4 py-3 text-right whitespace-nowrap font-mono font-extrabold text-gray-900">
                  <?= format_angka_bersih($lg['saldo_setelah']) ?> <?= htmlspecialchars($info_bahan['satuan']) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Summary Ringkasan Penutup -->
  <?php if ($summary): ?>
    <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-200 mt-8">
      <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h4 class="text-base font-bold text-gray-800 flex items-center gap-2">
            <span class="w-3 h-3 rounded-full bg-emerald-500 inline-block"></span>
            Ringkasan Neraca Stok Bahan: <?= htmlspecialchars($info_bahan['nama_bahan']) ?>
          </h4>
          <p class="text-xs text-gray-500 mt-0.5">Sisa stok siap pakai dihitung dari Netto Masuk Gudang (Total Beli dikurangi Susut Jalan) dikurangi Total Masuk Produksi &amp; Penjualan.</p>
        </div>
        <div class="flex items-center gap-5 flex-wrap">
          <div class="text-left md:text-right">
            <p class="text-[11px] text-gray-400 font-semibold uppercase tracking-wider">Total Beli (Kirim)</p>
            <p class="text-lg font-bold text-gray-700"><?= format_angka_bersih($summary['total_kirim']); ?> <span class="text-xs font-normal text-gray-400"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
          <div class="h-8 w-px bg-gray-200 hidden md:block"></div>
          <div class="text-left md:text-right">
            <p class="text-[11px] text-rose-600 font-bold uppercase tracking-wider">Susut Jalan</p>
            <p class="text-lg font-extrabold text-rose-600"><?= ($summary['total_susut_jalan'] > 0 ? '-' : '') . format_angka_bersih($summary['total_susut_jalan']); ?> <span class="text-xs font-normal text-rose-400"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
          <div class="h-8 w-px bg-gray-200 hidden md:block"></div>
          <div class="text-left md:text-right">
            <p class="text-[11px] text-indigo-700 font-bold uppercase tracking-wider">Netto Gudang</p>
            <p class="text-lg font-extrabold text-indigo-800"><?= format_angka_bersih($summary['total_sampai']); ?> <span class="text-xs font-normal text-indigo-500"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
          <div class="h-8 w-px bg-gray-200 hidden md:block"></div>
          <div class="text-left md:text-right">
            <p class="text-[11px] text-amber-700 font-bold uppercase tracking-wider">Masuk Produksi</p>
            <p class="text-xl font-extrabold text-amber-800"><?= format_angka_bersih($summary['total_proses']); ?> <span class="text-xs font-semibold text-amber-700/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
          <div class="h-8 w-px bg-gray-200 hidden md:block"></div>
          <div class="text-left md:text-right">
            <p class="text-[11px] text-sky-700 font-bold uppercase tracking-wider">Terjual</p>
            <p class="text-xl font-extrabold text-sky-800"><?= format_angka_bersih($summary['total_terjual'] ?? 0); ?> <span class="text-xs font-semibold text-sky-700/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
          <div class="h-8 w-px bg-gray-200 hidden md:block"></div>
          <div class="text-left md:text-right">
            <p class="text-[11px] text-emerald-600 font-bold uppercase tracking-wider">Sisa Stok Siap Pakai</p>
            <p class="text-2xl font-extrabold text-emerald-700"><?= format_angka_bersih($summary['stok_tersedia']); ?> <span class="text-sm font-semibold text-emerald-600/70"><?= htmlspecialchars($info_bahan['satuan']) ?></span></p>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>

</main>

<script src="../assets/js/table-pagination.js"></script>
<script>
  document.addEventListener("DOMContentLoaded", function() {
    initTablePagination({
      tableId: "materialTable",
      searchInputId: "searchInput",
      rowsPerPage: 50
    });
  });

  // Data sumber gabungan (Supplier, Truk, Kontainer, & Stok Gabungan) & penampungan untuk modal
  <?php
  // Ambil penampungan yang sudah ada untuk bahan ini beserta data modal & WAC
  $existing_penampungan = [];
  $stmt_pn = $conn->prepare("
      SELECT 
          pn.id, 
          pn.nama_penampungan,
          COALESCE(pnd_agg.total_masuk, 0) as total_masuk,
          COALESCE(pd_agg.terpakai, 0) as terpakai,
          COALESCE(pnd_agg.total_modal, 0) as total_modal,
          CASE 
              WHEN COALESCE(pnd_agg.total_masuk, 0) > 0 THEN COALESCE(pnd_agg.total_modal, 0) / COALESCE(pnd_agg.total_masuk, 0)
              ELSE 0 
          END as hpp_wac
      FROM bb_penampungan pn 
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
          WHERE tahap_ke = 0
          GROUP BY id_penampungan
      ) pd_agg ON pd_agg.id_penampungan = pn.id
      WHERE pn.id_bahan = ? 
      HAVING (total_masuk - terpakai) > 0
      ORDER BY pn.created_at DESC
  ");
  $stmt_pn->bind_param("i", $id_bahan);
  $stmt_pn->execute();
  $res_pn = $stmt_pn->get_result();
  while ($pn = $res_pn->fetch_assoc()) {
    $existing_penampungan[] = $pn;
  }
  $stmt_pn->close();

  $gabung_sources = [];

  // 1. Dari Tabel 1 (Stok Mandiri: Per Supplier / Truk) yang Sisa Stok nya masih ada
  if (!empty($list_stok_mandiri)) {
    foreach ($list_stok_mandiri as $m) {
      $sisa = (float)($m['sisa'] ?? 0);
      if ($sisa <= 0) continue;
      $is_truk = (($m['sumber_bahan'] ?? 'supplier') === 'truk');
      if ($is_truk) {
        $plat = !empty($m['truk_no_plat']) ? " ({$m['truk_no_plat']})" : "";
        $nama_label = "🚛 Truk{$plat}";
        $jenis = "truk";
      } else {
        $nama_label = "🏪 " . (!empty($m['nama_supplier']) ? $m['nama_supplier'] : "Supplier");
        $jenis = "supplier";
      }
      $gabung_sources[] = [
        'key'          => 'pa_' . $m['id'],
        'id'           => (int)$m['id'],
        'tipe'         => 'pembelian',
        'sumber_bahan' => $jenis,
        'nama_label'   => $nama_label,
        'kode_batch'   => $m['kode_batch'] ?: '-',
        'sisa'         => $sisa,
        'hpp'          => (float)($m['hpp_efektif'] ?? $m['harga_awal_kg'] ?? 0),
        'tgl'          => $m['tanggal_pembelian'] ?? ''
      ];
    }
  }

  // 2. Dari Tabel 3 (Stok dari Kontainer Lunas) yang Sisa Stok nya masih ada
  if (!empty($list_kontainer_lunas)) {
    foreach ($list_kontainer_lunas as $ktr) {
      $sisa = (float)($ktr['sisa'] ?? 0);
      if ($sisa <= 0) continue;
      $noUrut = !empty($ktr['number']) ? " (#{$ktr['number']})" : "";
      $nama_label = "🚢 Kontainer {$ktr['container_number']}{$noUrut}";
      $gabung_sources[] = [
        'key'          => 'pa_' . $ktr['id_pembelian'],
        'id'           => (int)$ktr['id_pembelian'],
        'tipe'         => 'pembelian',
        'sumber_bahan' => 'kontainer',
        'nama_label'   => $nama_label,
        'kode_batch'   => $ktr['kode_batch'] ?: '-',
        'sisa'         => $sisa,
        'hpp'          => (float)($ktr['hpp_efektif'] ?? $ktr['harga_awal_kg'] ?? 0),
        'tgl'          => !empty($ktr['lunas_at']) ? substr($ktr['lunas_at'], 0, 10) : date('Y-m-d')
      ];
    }
  }

  // 3. Dari Tabel 2 (Stok Gabungan / Penampungan) yang Sisa Stok nya masih ada
  if (!empty($existing_penampungan)) {
    foreach ($existing_penampungan as $pn) {
      $sisa = (float)($pn['total_masuk'] ?? 0) - (float)($pn['terpakai'] ?? 0);
      if ($sisa <= 0) continue;
      $hpp = (float)($pn['hpp_wac'] ?? 0);
      $gabung_sources[] = [
        'key'          => 'pn_' . $pn['id'],
        'id'           => (int)$pn['id'],
        'tipe'         => 'penampungan',
        'sumber_bahan' => 'penampungan',
        'nama_label'   => "🥣 Stok Gabungan: " . $pn['nama_penampungan'],
        'kode_batch'   => 'WAC',
        'sisa'         => $sisa,
        'hpp'          => $hpp,
        'tgl'          => ''
      ];
    }
  }
  ?>
  const suppliersData = <?= json_encode($gabung_sources) ?>;
  const existingPenampungan = <?= json_encode($existing_penampungan) ?>;

  function openGabungModal() {
    document.getElementById('modalGabung').classList.remove('hidden');
    // Reset form ke mode baru
    setGabungMode('baru');
    document.getElementById('nama_penampungan').value = '';
    document.getElementById('gabungItemsContainer').innerHTML = '';
    addGabungRow();
    hitungLiveWACGabung();

    const infoNoStock = document.getElementById('infoNoEligibleStock');
    const submitBtn = document.getElementById('btnSubmitGabung');
    if (suppliersData.length === 0) {
      if (infoNoStock) infoNoStock.classList.remove('hidden');
      if (submitBtn) submitBtn.disabled = true;
    } else {
      if (infoNoStock) infoNoStock.classList.add('hidden');
      if (submitBtn) submitBtn.disabled = false;
    }
  }

  function closeGabungModal() {
    document.getElementById('modalGabung').classList.add('hidden');
  }

  function setGabungMode(mode) {
    const sectionBaru = document.getElementById('section_nama_baru');
    const sectionExist = document.getElementById('section_nama_exist');
    const btnBaru = document.getElementById('tab_baru');
    const btnExist = document.getElementById('tab_exist');

    if (mode === 'baru') {
      sectionBaru.classList.remove('hidden');
      sectionExist.classList.add('hidden');
      btnBaru.classList.add('bg-emerald-600', 'text-white');
      btnBaru.classList.remove('bg-gray-100', 'text-gray-600');
      btnExist.classList.remove('bg-emerald-600', 'text-white');
      btnExist.classList.add('bg-gray-100', 'text-gray-600');
    } else {
      sectionBaru.classList.add('hidden');
      sectionExist.classList.remove('hidden');
      btnExist.classList.add('bg-emerald-600', 'text-white');
      btnExist.classList.remove('bg-gray-100', 'text-gray-600');
      btnBaru.classList.remove('bg-emerald-600', 'text-white');
      btnBaru.classList.add('bg-gray-100', 'text-gray-600');
    }
    rebuildAllSourceDropdowns();
    hitungLiveWACGabung();
  }

  // Mengambil semua key sumber yang sudah dipilih di baris manapun
  function getSelectedSupplierKeys() {
    return Array.from(document.querySelectorAll('.supplier-select'))
      .map(s => s.value)
      .filter(v => v !== "");
  }

  function formatSupplierOptionLabel(s) {
    const hppFormatted = Number(Math.round(s.hpp || 0)).toLocaleString('id-ID');
    const sisaFormatted = Number(s.sisa || 0).toLocaleString('id-ID');
    if (s.tipe === 'penampungan') {
      return `${s.nama_label} — Sisa: ${sisaFormatted} kg @ Rp ${hppFormatted}/kg`;
    }
    return `${s.nama_label} (${s.kode_batch}) — Sisa: ${sisaFormatted} kg @ Rp ${hppFormatted}/kg`;
  }

  function addGabungRow() {
    const container = document.getElementById('gabungItemsContainer');
    const alreadySelected = getSelectedSupplierKeys();
    const isExistMode = !document.getElementById('section_nama_exist')?.classList.contains('hidden');
    const selectedExistId = document.getElementById('existing_penampungan_id')?.value;

    let options = '<option value="">-- Pilih Sumber (Supplier / Truk / Kontainer / Stok Gabungan) --</option>';
    if (suppliersData.length === 0) {
      options = '<option value="">-- Tidak ada bahan baku yang memenuhi syarat (masih ada sisa) --</option>';
    } else {
      suppliersData.forEach(s => {
        if (isExistMode && s.tipe === 'penampungan' && selectedExistId && s.id.toString() === selectedExistId.toString()) {
          return;
        }
        if (s.sisa > 0 && !alreadySelected.includes(s.key)) {
          options += `<option value="${s.key}" data-max="${s.sisa}" data-hpp="${s.hpp}">${formatSupplierOptionLabel(s)}</option>`;
        }
      });
    }

    const div = document.createElement('div');
    div.className = 'flex items-center gap-2 bg-gray-50 p-3 rounded-xl border border-gray-200 gabung-row';
    div.innerHTML = `
        <div class="flex-1">
            <select name="pembelian_id[]" onchange="handleSupplierChange(this)" required
                class="supplier-select w-full border border-gray-300 rounded-lg px-3 py-2 text-xs outline-none bg-white">
                ${options}
            </select>
        </div>
        <div class="w-36">
            <input type="text" name="qty[]" placeholder="Qty (kg)" required
                inputmode="numeric"
                oninput="formatQtyInput(this); hitungLiveWACGabung();"
                class="qty-input w-full border border-gray-300 rounded-lg px-3 py-2 text-xs outline-none text-right">
        </div>
        <button type="button" onclick="removeGabungRow(this)" class="text-red-500 hover:bg-red-50 p-1.5 rounded-lg flex-shrink-0 transition" title="Hapus Baris">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
        </button>
    `;
    container.appendChild(div);
    rebuildAllSourceDropdowns();
    hitungLiveWACGabung();
  }

  function removeGabungRow(btn) {
    const row = btn.closest('.gabung-row');
    row.remove();
    rebuildAllSourceDropdowns();
    hitungLiveWACGabung();
  }

  function handleSupplierChange(select) {
    updateMaxQty(select);
    rebuildAllSourceDropdowns();
    hitungLiveWACGabung();
  }

  function handleExistingPenampunganChange() {
    const existSel = document.getElementById('existing_penampungan_id');
    const selectedExistId = existSel?.value;
    const targetKey = selectedExistId ? ('pn_' + selectedExistId) : '';

    // Jika ada baris yang memilih penampungan target ini sebagai sumber, reset baris tersebut
    if (targetKey) {
      document.querySelectorAll('.supplier-select').forEach(select => {
        if (select.value === targetKey) {
          select.value = '';
          updateMaxQty(select);
          const row = select.closest('.gabung-row');
          if (row) {
            const qtyInp = row.querySelector('input[name="qty[]"]');
            if (qtyInp) qtyInp.value = '';
          }
          alert('Sumber bahan tidak boleh sama dengan penampungan tujuan.');
        }
      });
    }

    rebuildAllSourceDropdowns();
    hitungLiveWACGabung();
  }

  function rebuildAllSourceDropdowns() {
    const isExistMode = !document.getElementById('section_nama_exist')?.classList.contains('hidden');
    const selectedExistId = document.getElementById('existing_penampungan_id')?.value;
    const allSelects = document.querySelectorAll('.supplier-select');
    const currentValues = Array.from(allSelects).map(s => s.value).filter(v => v !== "");

    allSelects.forEach(select => {
      const myVal = select.value;
      let options = '<option value="">-- Pilih Sumber (Supplier / Truk / Kontainer / Stok Gabungan) --</option>';

      suppliersData.forEach(s => {
        if (isExistMode && s.tipe === 'penampungan' && selectedExistId && s.id.toString() === selectedExistId.toString()) {
          return;
        }
        const isChosenByOther = currentValues.some(v => v === s.key && v !== myVal);
        if (s.sisa > 0 && !isChosenByOther) {
          const selectedAttr = (s.key === myVal) ? ' selected' : '';
          options += `<option value="${s.key}" data-max="${s.sisa}" data-hpp="${s.hpp}"${selectedAttr}>${formatSupplierOptionLabel(s)}</option>`;
        }
      });

      select.innerHTML = options;
      select.value = myVal;
      updateMaxQty(select);
    });
  }

  function updateMaxQty(select) {
    const row = select.closest('.gabung-row');
    if (!row) return;
    const qtyInput = row.querySelector('input[name="qty[]"]');
    const max = parseFloat(select.options[select.selectedIndex]?.dataset.max || 0);
    qtyInput.dataset.max = max;
    qtyInput.placeholder = max > 0 ? `Max: ${Number(max).toLocaleString('id-ID')} kg` : 'Qty';
  }

  // Hitung live simulasi WAC (Weighted Average Cost)
  function hitungLiveWACGabung() {
    const isExistMode = !document.getElementById('section_nama_exist')?.classList.contains('hidden');
    const itemIds = document.querySelectorAll('select[name="pembelian_id[]"]');
    const itemQtys = document.querySelectorAll('input[name="qty[]"]');

    let totalBaruQty = 0;
    let totalBaruModal = 0;

    itemIds.forEach((el, idx) => {
      const key = el.value;
      const qty = unformatQty(itemQtys[idx]?.value || 0);
      if (key && qty > 0) {
        const source = suppliersData.find(s => s.key === key || s.id.toString() === key.toString());
        const hpp = source ? parseFloat(source.hpp || 0) : 0;
        totalBaruQty += qty;
        totalBaruModal += (qty * hpp);
      }
    });

    let existingQty = 0;
    let existingModal = 0;

    if (isExistMode) {
      const existSel = document.getElementById('existing_penampungan_id');
      const existId = existSel?.value;
      if (existId) {
        const existData = existingPenampungan.find(p => p.id.toString() === existId.toString());
        if (existData) {
          const sisaExist = parseFloat(existData.total_masuk || 0) - parseFloat(existData.terpakai || 0);
          const hppExist = parseFloat(existData.hpp_wac || 0);
          existingQty = Math.max(0, sisaExist);
          existingModal = existingQty * hppExist;
        }
      }
    }

    const grandTotalQty = totalBaruQty + existingQty;
    const grandTotalModal = totalBaruModal + existingModal;
    const finalWac = grandTotalQty > 0 ? (grandTotalModal / grandTotalQty) : 0;

    const elBox = document.getElementById('liveWacSummaryBox');
    if (!elBox) return;

    if (totalBaruQty > 0 || existingQty > 0) {
      elBox.classList.remove('hidden');
      document.getElementById('liveWacTotalQty').textContent = Number(grandTotalQty).toLocaleString('id-ID') + ' kg';
      document.getElementById('liveWacTotalModal').textContent = 'Rp ' + Number(Math.round(grandTotalModal)).toLocaleString('id-ID');
      document.getElementById('liveWacHpp').textContent = 'Rp ' + Number(Math.round(finalWac)).toLocaleString('id-ID') + ' /kg';

      const elSubInfo = document.getElementById('liveWacSubInfo');
      if (isExistMode && existingQty > 0) {
        elSubInfo.textContent = `Termasuk stok penampungan awal: ${Number(existingQty).toLocaleString('id-ID')} kg @ Rp ${Number(Math.round(existingModal / existingQty)).toLocaleString('id-ID')}/kg`;
      } else {
        elSubInfo.textContent = `WAC dihitung dari ${totalBaruQty > 0 ? itemIds.length : 0} item bahan baku`;
      }
    } else {
      elBox.classList.add('hidden');
    }
  }

  // Format ribuan saat user mengetik di input qty
  function formatQtyInput(input) {
    let raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    if (raw === '') {
      input.value = '';
      return;
    }
    const num = parseInt(raw, 10);
    input.value = num.toLocaleString('id-ID');
  }

  // Hapus separator sebelum parse (untuk validasi JS)
  function unformatQty(str) {
    return parseFloat(String(str).replace(/\./g, '').replace(',', '.')) || 0;
  }

  function submitGabung() {
    const isExistMode = !document.getElementById('section_nama_exist').classList.contains('hidden');
    let nama = '';
    let existingId = null;

    if (isExistMode) {
      const sel = document.getElementById('existing_penampungan_id');
      existingId = sel.value;
      nama = sel.options[sel.selectedIndex]?.text || '';
      if (!existingId) return alert('Pilih penampungan yang sudah ada.');
    } else {
      nama = document.getElementById('nama_penampungan').value.trim();
      if (!nama) return alert('Harap isi nama penampungan baru.');
    }

    const itemIds = document.querySelectorAll('select[name="pembelian_id[]"]');
    const itemQtys = document.querySelectorAll('input[name="qty[]"]');
    const items = [];
    let validationError = null;

    itemIds.forEach((el, idx) => {
      if (!el.value) return;
      const key = el.value;
      const qty = unformatQty(itemQtys[idx].value); // unformat separator ribuan
      const max = parseFloat(el.options[el.selectedIndex]?.dataset.max || itemQtys[idx].dataset?.max || 0);
      const supplierName = el.options[el.selectedIndex]?.text?.split(' (')[0] || 'Sumber';

      if (!qty || qty <= 0) return;

      if (qty > max) {
        validationError = `Qty untuk ${supplierName} (${qty.toLocaleString('id-ID')}) melebihi stok tersedia (${max.toLocaleString('id-ID')}).`;
      }

      let tipe = 'pembelian';
      let id = key;
      if (key.startsWith('pn_')) {
        tipe = 'penampungan';
        id = parseInt(key.replace('pn_', ''), 10);
      } else if (key.startsWith('pa_')) {
        tipe = 'pembelian';
        id = parseInt(key.replace('pa_', ''), 10);
      } else {
        id = parseInt(key, 10);
      }

      if (isExistMode && tipe === 'penampungan' && id.toString() === existingId.toString()) {
        validationError = 'Penampungan tujuan tidak boleh dipilih sebagai sumber bahan.';
      }

      items.push({
        key: key,
        tipe: tipe,
        id: id,
        id_pembelian: (tipe === 'pembelian') ? id : null,
        qty: qty
      });
    });

    if (validationError) return alert('❌ ' + validationError);
    if (items.length === 0) return alert('Pilih minimal 1 sumber bahan dengan quantity valid.');

    const payload = {
      id_bahan: <?= $id_bahan ?>,
      nama_penampungan: nama,
      items: JSON.stringify(items)
    };
    if (existingId) payload.existing_penampungan_id = existingId;

    const originalText = "Simpan Campuran";

    // Matikan tombol agar tidak double submit
    const submitBtn = document.querySelector('button[onclick="submitGabung()"]');
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = `<svg class="animate-spin h-5 w-5 text-white inline mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Memproses...`;
    }

    fetch('api-gabungkan-bahan.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded'
        },
        body: new URLSearchParams(payload)
      })
      .then(r => r.json())
      .then(data => {
        if (data.success) {
          location.reload();
        } else {
          alert(data.message);
          // Aktifkan kembali jika gagal
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
          }
        }
      })
      .catch(err => {
        console.error(err);
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalText;
        }
      });
  }

  function showPenampunganDetail(id, nama) {
    document.getElementById('modalDetailPenampungan').classList.remove('hidden');
    document.getElementById('detailTitle').innerText = nama;
    const container = document.getElementById('detailContent');
    container.innerHTML = '<div class="p-8 text-center text-gray-400">Memuat rincian penampungan & HPP WAC...</div>';

    fetch(`api-get-penampungan-detail.php?id=${id}`)
      .then(r => r.json())
      .then(res => {
        if (!res.success || !res.data || res.data.length === 0) {
          container.innerHTML = '<div class="p-8 text-center text-gray-400 italic">Tidak ada data rincian untuk penampungan ini.</div>';
          return;
        }

        const pn = res.penampungan || {};
        const items = res.data;
        const totalMasuk = parseFloat(pn.total_masuk || 0);
        const totalModal = parseFloat(pn.total_modal || 0);
        const wacHpp = parseFloat(pn.wac_hpp || 0);
        const sisaTotal = parseFloat(pn.sisa || 0);
        const totalTerpakai = parseFloat(pn.total_terpakai || 0);

        let html = `
          <div class="p-6 space-y-5">
            <!-- WAC Summary Card -->
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
              <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-100">
                <div class="text-[11px] text-gray-400 uppercase font-semibold">Total Masuk</div>
                <div class="text-base font-bold text-gray-800">${Number(totalMasuk).toLocaleString('id-ID')} <span class="text-xs font-normal text-gray-500">kg</span></div>
              </div>
              <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-100">
                <div class="text-[11px] text-gray-400 uppercase font-semibold">Sisa Tersedia</div>
                <div class="text-base font-bold text-emerald-600">${Number(sisaTotal).toLocaleString('id-ID')} <span class="text-xs font-normal text-gray-500">kg</span></div>
                <div class="text-[10px] text-gray-400">Terpakai: ${Number(totalTerpakai).toLocaleString('id-ID')} kg</div>
              </div>
              <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-100">
                <div class="text-[11px] text-gray-400 uppercase font-semibold">Total Modal Bahan</div>
                <div class="text-base font-bold text-gray-800">Rp ${Number(Math.round(totalModal)).toLocaleString('id-ID')}</div>
              </div>
              <div class="bg-indigo-50 p-3.5 rounded-xl border border-indigo-100">
                <div class="text-[11px] text-indigo-700 uppercase font-bold">HPP Acuan (WAC)</div>
                <div class="text-base font-extrabold text-indigo-700">Rp ${Number(Math.round(wacHpp)).toLocaleString('id-ID')} <span class="text-xs font-normal text-indigo-500">/kg</span></div>
                <div class="text-[10px] text-emerald-600 font-semibold">Weighted Average Cost</div>
              </div>
            </div>

            <!-- Table Composition Breakdown -->
            <div class="overflow-x-auto rounded-xl border border-gray-200">
              <table class="w-full text-xs text-left">
                <thead class="bg-gray-800 text-yellow-400 uppercase font-semibold text-[11px]">
                  <tr>
                    <th class="px-4 py-3">Sumber Bahan</th>
                    <th class="px-4 py-3 text-right">Berat Masuk</th>
                    <th class="px-4 py-3 text-right">Porsi (%)</th>
                    <th class="px-4 py-3 text-right">HPP Sumber / Kg</th>
                    <th class="px-4 py-3 text-right">Subtotal Modal</th>
                    <th class="px-4 py-3 text-right">Sisa Stok</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
        `;

        items.forEach(item => {
          const berat = parseFloat(item.berat_masuk || 0);
          const porsi = totalMasuk > 0 ? ((berat / totalMasuk) * 100).toFixed(1) : '0';
          const hpp = parseFloat(item.harga_per_kg || 0);
          const subtotal = parseFloat(item.subtotal_modal || (berat * hpp));
          const sisaItem = parseFloat(item.sisa || 0);

          html += `
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-4 py-3">
                      <div class="font-bold text-gray-800 text-xs">${escapeHtml(item.nama_supplier)}</div>
                      <div class="text-[10px] text-gray-400">Batch: ${escapeHtml(item.kode_batch || '-')}</div>
                    </td>
                    <td class="px-4 py-3 text-right font-semibold text-gray-700">${Number(berat).toLocaleString('id-ID')} kg</td>
                    <td class="px-4 py-3 text-right">
                      <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700">${porsi}%</span>
                    </td>
                    <td class="px-4 py-3 text-right text-gray-600">Rp ${Number(Math.round(hpp)).toLocaleString('id-ID')}</td>
                    <td class="px-4 py-3 text-right font-medium text-gray-800">Rp ${Number(Math.round(subtotal)).toLocaleString('id-ID')}</td>
                    <td class="px-4 py-3 text-right">
                      <span class="font-bold text-emerald-600">${Number(sisaItem).toLocaleString('id-ID')} kg</span>
                    </td>
                  </tr>
          `;
        });

        html += `
                </tbody>
                <tfoot class="bg-gray-50 font-bold border-t border-gray-200">
                  <tr>
                    <td class="px-4 py-3 text-gray-700">Total Komposisi</td>
                    <td class="px-4 py-3 text-right text-gray-900">${Number(totalMasuk).toLocaleString('id-ID')} kg</td>
                    <td class="px-4 py-3 text-right text-gray-900">100%</td>
                    <td class="px-4 py-3 text-right text-indigo-700">WAC: Rp ${Number(Math.round(wacHpp)).toLocaleString('id-ID')}</td>
                    <td class="px-4 py-3 text-right text-gray-900">Rp ${Number(Math.round(totalModal)).toLocaleString('id-ID')}</td>
                    <td class="px-4 py-3 text-right text-emerald-700">${Number(sisaTotal).toLocaleString('id-ID')} kg</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </div>
        `;
        container.innerHTML = html;
      })
      .catch(err => {
        console.error(err);
        container.innerHTML = '<div class="p-8 text-center text-red-500 italic">Gagal memuat detail penampungan.</div>';
      });
  }

  function closeDetailModal() {
    document.getElementById('modalDetailPenampungan').classList.add('hidden');
  }

  // ==========================================
  // TIMBANG KEDATANGAN KONTAINER (GUDANG)
  // ==========================================
  function openModalTimbangKedatangan(idKontainer, containerNumber, numberUrut, beratKirim, beratSampai, tglTimbang, catatan) {
    document.getElementById('timbang_id_kontainer').value = idKontainer;
    document.getElementById('timbang_modal_kontainer_info').textContent = containerNumber + (numberUrut ? ` (#${numberUrut})` : '');
    document.getElementById('timbang_modal_berat_kirim').textContent = Number(beratKirim || 0).toLocaleString('id-ID') + ' kg';
    document.getElementById('timbang_modal_berat_kirim_val').value = beratKirim || 0;

    document.getElementById('timbang_modal_tanggal').value = tglTimbang || new Date().toISOString().split('T')[0];
    document.getElementById('timbang_modal_berat_sampai').value = beratSampai > 0 ? Number(beratSampai).toLocaleString('id-ID') : '';
    document.getElementById('timbang_modal_catatan').value = catatan || '';

    hitungSusutModalKedatangan();
    document.getElementById('modalTimbangKedatanganKontainer').classList.remove('hidden');
  }

  function closeModalTimbangKedatangan() {
    document.getElementById('modalTimbangKedatanganKontainer').classList.add('hidden');
  }

  function hitungSusutModalKedatangan() {
    const beratKirim = parseFloat(document.getElementById('timbang_modal_berat_kirim_val').value) || 0;
    const input = document.getElementById('timbang_modal_berat_sampai');
    const raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    const beratSampai = parseFloat(raw) || 0;

    const susutKg = beratKirim - beratSampai;
    const persen = beratKirim > 0 ? (susutKg / beratKirim) * 100 : 0;

    const elSusut = document.getElementById('timbang_modal_live_susut');
    if (beratSampai > 0) {
      elSusut.textContent = `${susutKg.toLocaleString('id-ID')} kg (${persen.toFixed(2)}%)`;
      elSusut.className = susutKg > 0 ? 'font-bold text-rose-600 text-sm' : 'font-bold text-emerald-600 text-sm';
    } else {
      elSusut.textContent = '-0 kg (0.00%)';
      elSusut.className = 'font-bold text-gray-400 text-sm';
    }
  }

  function submitFormTimbangKedatangan(e) {
    e.preventDefault();
    const form = document.getElementById('formTimbangKedatanganKontainer');
    const btn = document.getElementById('btnSubmitTimbangKedatangan');
    const formData = new FormData(form);

    btn.disabled = true;
    btn.innerHTML = '<span>Menyimpan...</span>';

    fetch('api-pengeluaran-kontainer.php?action=save_timbang', {
        method: 'POST',
        body: formData
      })
      .then(r => r.json())
      .then(res => {
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Data Timbang</span>';
        if (res.success) {
          location.reload();
        } else {
          alert(res.message || 'Gagal menyimpan penimbangan.');
        }
      })
      .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Data Timbang</span>';
        alert('Terjadi kesalahan jaringan.');
      });
  }

  // ==========================================
  // PENGELUARAN LAIN KONTAINER (GUDANG / KEDATANGAN)
  // ==========================================
  let currentDetailContainer = null;

  function formatNominalInput(input) {
    let raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    if (raw === '') {
      input.value = '';
      return;
    }
    const num = parseInt(raw, 10);
    input.value = num.toLocaleString('id-ID');
  }

  function openModalInputPengeluaran(idKontainer, containerNumber, numberUrut, totalWeight, editData = null) {
    const form = document.getElementById('formPengeluaranKontainer');
    form.reset();

    const title = document.getElementById('modalPengeluaranTitle');
    const subtitle = document.getElementById('modalPengeluaranSubtitle');
    const btn = document.getElementById('btnSubmitPengeluaran');

    document.getElementById('pengeluaran_id_kontainer').value = idKontainer;
    document.getElementById('label_kontainer_info').textContent = containerNumber + (numberUrut ? ` (#${numberUrut})` : '');
    document.getElementById('label_kontainer_berat').textContent = Number(totalWeight || 0).toLocaleString('id-ID') + ' kg';

    if (editData) {
      title.textContent = 'Edit Pengeluaran Kontainer';
      subtitle.textContent = 'Perbarui data rincian pengeluaran kontainer';
      btn.innerHTML = '<span>Update Biaya</span>';
      document.getElementById('pengeluaran_id').value = editData.id;
      document.getElementById('pengeluaran_tanggal').value = editData.tanggal;
      document.getElementById('pengeluaran_jenis').value = editData.jenis_pengeluaran;
      document.getElementById('pengeluaran_nominal').value = Number(editData.nominal || 0).toLocaleString('id-ID');
      document.getElementById('pengeluaran_catatan').value = editData.catatan || '';
    } else {
      title.textContent = 'Tambah Pengeluaran Kontainer';
      subtitle.textContent = 'Biaya tambahan kedatangan / bongkar muat kontainer';
      btn.innerHTML = '<span>Simpan Biaya</span>';
      document.getElementById('pengeluaran_id').value = '';
      document.getElementById('pengeluaran_tanggal').value = new Date().toISOString().split('T')[0];
      document.getElementById('pengeluaran_nominal').value = '';
      document.getElementById('pengeluaran_catatan').value = '';
    }

    document.getElementById('modalPengeluaranKontainer').classList.remove('hidden');
  }

  function closeModalInputPengeluaran() {
    document.getElementById('modalPengeluaranKontainer').classList.add('hidden');
  }

  function openModalDetailPengeluaran(idKontainer) {
    document.getElementById('modalDetailPengeluaranKontainer').classList.remove('hidden');
    const summaryBox = document.getElementById('detailPengeluaranSummary');
    const contentBox = document.getElementById('detailPengeluaranContent');

    summaryBox.innerHTML = '<div class="text-xs text-indigo-600 font-semibold animate-pulse">Memuat ringkasan kontainer...</div>';
    contentBox.innerHTML = '<div class="p-8 text-center text-gray-400">Memuat rincian pengeluaran...</div>';

    fetch(`api-pengeluaran-kontainer.php?action=list&id_kontainer=${idKontainer}`)
      .then(r => r.json())
      .then(res => {
        if (!res.success) {
          alert(res.message || 'Gagal memuat data');
          closeModalDetailPengeluaran();
          return;
        }

        currentDetailContainer = res.container;

        // Update header
        document.getElementById('detailPengeluaranTitle').textContent = `Pengeluaran Kontainer: ${res.container.container_number} (#${res.container.number || '-'})`;
        document.getElementById('detailPengeluaranSubtitle').textContent = `Supplier: ${res.container.supplier_names} | Wilayah: ${res.container.region_name || '-'}`;

        // Render Summary Card
        const selisihHpp = res.container.hpp_efektif - res.container.harga_awal_kg;
        summaryBox.innerHTML = `
          <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            <div class="bg-white p-3 rounded-xl border border-indigo-100 shadow-sm">
              <div class="text-gray-500 text-[11px]">Total Berat</div>
              <div class="text-base font-bold text-gray-900">${Number(res.container.total_weight).toLocaleString('id-ID')} <span class="text-xs font-normal">kg</span></div>
              <div class="text-[10px] text-gray-400">Harga Awal: Rp ${Number(res.container.harga_awal_kg).toLocaleString('id-ID')}/kg</div>
            </div>
            <div class="bg-white p-3 rounded-xl border border-indigo-100 shadow-sm">
              <div class="text-gray-500 text-[11px]">Nilai Bahan Awal</div>
              <div class="text-base font-bold text-gray-900">Rp ${Number(res.container.nilai_awal).toLocaleString('id-ID')}</div>
              <div class="text-[10px] text-gray-400">Fayyfir 2</div>
            </div>
            <div class="bg-white p-3 rounded-xl border border-purple-200 shadow-sm bg-purple-50/50">
              <div class="text-purple-600 font-semibold text-[11px]">Total Biaya Lain (Gudang)</div>
              <div class="text-base font-bold text-purple-700">Rp ${Number(res.container.total_pengeluaran_lain).toLocaleString('id-ID')}</div>
              <div class="text-[10px] text-purple-500">${res.data.length} transaksi</div>
            </div>
            <div class="bg-white p-3 rounded-xl border border-emerald-200 shadow-sm bg-emerald-50/50">
              <div class="text-emerald-700 font-semibold text-[11px]">HPP Efektif / Kg</div>
              <div class="text-base font-bold text-emerald-800">Rp ${Number(res.container.hpp_efektif).toLocaleString('id-ID')}</div>
              <div class="text-[10px] text-emerald-600 font-semibold">${selisihHpp > 0 ? `+Rp ${Number(selisihHpp).toLocaleString('id-ID')}/kg` : 'Tetap (Rp 0)'}</div>
            </div>
          </div>
        `;

        // Render Items Table
        if (res.data.length === 0) {
          contentBox.innerHTML = `
            <div class="text-center py-8">
              <div class="w-12 h-12 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-3 text-gray-400">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
              </div>
              <h4 class="font-bold text-gray-700 mb-1">Belum Ada Pengeluaran Tambahan</h4>
              <p class="text-xs text-gray-400 mb-4">Belum ada catatan biaya bongkar atau biaya kedatangan untuk kontainer ini.</p>
              <button type="button" onclick="tambahPengeluaranDariDetail()" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-xs font-bold hover:bg-indigo-700 transition">
                + Catat Pengeluaran Sekarang
              </button>
            </div>
          `;
          return;
        }

        let rows = '';
        res.data.forEach((item, idx) => {
          rows += `
            <tr class="hover:bg-gray-50 border-b border-gray-100">
              <td class="px-4 py-3 text-xs text-gray-500">${idx + 1}</td>
              <td class="px-4 py-3 text-xs font-medium text-gray-700 whitespace-nowrap">${formatDateID(item.tanggal)}</td>
              <td class="px-4 py-3 text-xs font-bold text-gray-900">${escapeHtml(item.jenis_pengeluaran)}</td>
              <td class="px-4 py-3 text-xs font-bold text-purple-700 text-right whitespace-nowrap">Rp ${Number(item.nominal).toLocaleString('id-ID')}</td>
              <td class="px-4 py-3 text-xs text-gray-500">${escapeHtml(item.catatan || '-')}</td>
              <td class="px-4 py-3 text-center whitespace-nowrap">
                <div class="inline-flex items-center gap-1">
                  <button type="button" onclick="editPengeluaranItem(${item.id})" class="p-1.5 text-yellow-600 hover:bg-yellow-50 rounded-lg transition" title="Edit">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                    </svg>
                  </button>
                  <button type="button" onclick="deletePengeluaranItem(${item.id}, ${item.nominal}, '${escapeHtml(item.jenis_pengeluaran)}')" class="p-1.5 text-red-600 hover:bg-red-50 rounded-lg transition" title="Hapus">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                  </button>
                </div>
              </td>
            </tr>
          `;
        });

        contentBox.innerHTML = `
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="bg-gray-50 text-gray-500 text-[10px] uppercase font-bold border-b border-gray-100">
                <tr>
                  <th class="px-4 py-2.5">No</th>
                  <th class="px-4 py-2.5">Tanggal</th>
                  <th class="px-4 py-2.5">Jenis Pengeluaran</th>
                  <th class="px-4 py-2.5 text-right">Nominal</th>
                  <th class="px-4 py-2.5">Catatan</th>
                  <th class="px-4 py-2.5 text-center">Aksi</th>
                </tr>
              </thead>
              <tbody>
                ${rows}
              </tbody>
            </table>
          </div>
        `;
      })
      .catch(err => {
        console.error(err);
        contentBox.innerHTML = '<div class="p-8 text-center text-red-500">Gagal memuat rincian pengeluaran.</div>';
      });
  }

  function closeModalDetailPengeluaran() {
    document.getElementById('modalDetailPengeluaranKontainer').classList.add('hidden');
  }

  function tambahPengeluaranDariDetail() {
    if (!currentDetailContainer) return;
    openModalInputPengeluaran(
      currentDetailContainer.id,
      currentDetailContainer.container_number,
      currentDetailContainer.number,
      currentDetailContainer.total_weight
    );
  }

  function editPengeluaranItem(id) {
    fetch(`api-pengeluaran-kontainer.php?action=get_single&id=${id}`)
      .then(r => r.json())
      .then(res => {
        if (res.success && res.data) {
          if (!currentDetailContainer) return;
          openModalInputPengeluaran(
            currentDetailContainer.id,
            currentDetailContainer.container_number,
            currentDetailContainer.number,
            currentDetailContainer.total_weight,
            res.data
          );
        } else {
          alert(res.message || 'Gagal mengambil data pengeluaran');
        }
      });
  }

  function deletePengeluaranItem(id, nominal, jenis) {
    if (!confirm(`Apakah Anda yakin ingin menghapus pengeluaran "${jenis}" sebesar Rp ${Number(nominal).toLocaleString('id-ID')}?`)) {
      return;
    }

    fetch('api-pengeluaran-kontainer.php?action=delete', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded'
        },
        body: new URLSearchParams({
          id: id
        })
      })
      .then(r => r.json())
      .then(res => {
        if (res.success) {
          if (currentDetailContainer) {
            openModalDetailPengeluaran(currentDetailContainer.id);
          }
          location.reload();
        } else {
          alert(res.message || 'Gagal menghapus');
        }
      })
      .catch(err => {
        console.error(err);
        alert('Terjadi kesalahan jaringan.');
      });
  }

  function submitFormPengeluaran(e) {
    e.preventDefault();
    const form = document.getElementById('formPengeluaranKontainer');
    const btn = document.getElementById('btnSubmitPengeluaran');
    const formData = new FormData(form);

    btn.disabled = true;
    btn.innerHTML = `<span>Menyimpan...</span>`;

    fetch('api-pengeluaran-kontainer.php?action=save', {
        method: 'POST',
        body: formData
      })
      .then(r => r.json())
      .then(res => {
        btn.disabled = false;
        btn.innerHTML = `<span>Simpan Biaya</span>`;

        if (res.success) {
          closeModalInputPengeluaran();
          if (currentDetailContainer && !document.getElementById('modalDetailPengeluaranKontainer').classList.contains('hidden')) {
            openModalDetailPengeluaran(currentDetailContainer.id);
          }
          location.reload();
        } else {
          alert(res.message || 'Gagal menyimpan pengeluaran');
        }
      })
      .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = `<span>Simpan Biaya</span>`;
        alert('Terjadi kesalahan koneksi.');
      });
  }

  function formatDateID(dateStr) {
    if (!dateStr) return '-';
    const parts = dateStr.split('-');
    if (parts.length === 3) {
      return `${parts[2]}/${parts[1]}/${parts[0]}`;
    }
    return dateStr;
  }

  function escapeHtml(text) {
    if (!text) return '';
    return String(text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // ==========================================
  // AMBIL KONTAINER LUNAS DARI FAYYFIR 2
  // ==========================================
  const availContainersData = <?= json_encode($avail_kontainer_fayyfir) ?>;

  function openModalAmbilKontainer() {
    const sel = document.getElementById('select_kontainer_fayyfir');
    if (sel) sel.value = '';
    const card = document.getElementById('card_detail_kontainer_preview');
    if (card) card.classList.add('hidden');
    const btn = document.getElementById('btnSubmitTarikKontainer');
    if (btn) btn.disabled = true;
    document.getElementById('modalAmbilKontainerFayyfir').classList.remove('hidden');
  }

  function closeModalAmbilKontainer() {
    document.getElementById('modalAmbilKontainerFayyfir').classList.add('hidden');
  }

  function onPilihKontainerFayyfir(select) {
    const id = parseInt(select.value, 10);
    const card = document.getElementById('card_detail_kontainer_preview');
    const btn = document.getElementById('btnSubmitTarikKontainer');

    if (!id) {
      if (card) card.classList.add('hidden');
      if (btn) btn.disabled = true;
      return;
    }

    const item = availContainersData.find(c => parseInt(c.id, 10) === id);
    if (!item) {
      if (card) card.classList.add('hidden');
      if (btn) btn.disabled = true;
      return;
    }

    document.getElementById('preview_ktr_nomor').textContent = item.container_number + (item.number ? ` (#${item.number})` : '');
    document.getElementById('preview_ktr_wilayah').textContent = item.region_name || '-';
    document.getElementById('preview_ktr_supplier').textContent = `Supplier: ${item.supplier_names || '-'}`;
    document.getElementById('preview_ktr_tgl_lunas').textContent = item.lunas_at ? formatDateID(item.lunas_at.split(' ')[0]) : '-';
    document.getElementById('preview_ktr_berat').textContent = Number(item.total_weight).toLocaleString('id-ID') + ' kg';
    document.getElementById('preview_ktr_harga').textContent = 'Rp ' + Number(item.harga_awal_kg).toLocaleString('id-ID') + '/kg';
    document.getElementById('preview_ktr_nilai').textContent = 'Total Nilai: Rp ' + Number(item.nilai_awal).toLocaleString('id-ID');

    if (card) card.classList.remove('hidden');
    if (btn) btn.disabled = false;
  }

  function filterGeneralStockLog() {
    const q = (document.getElementById('generalLogSearch')?.value || '').trim().toLowerCase();
    const arah = document.getElementById('generalLogArahFilter')?.value || '';
    const kat = document.getElementById('generalLogKategoriFilter')?.value || '';
    const rows = document.querySelectorAll('#generalLogTableBody tr.general-log-row');
    let visible = 0;

    rows.forEach(tr => {
      const mArah = !arah || tr.dataset.arah === arah;
      const mKat = !kat || tr.dataset.kategori === kat;
      const mSearch = !q || (tr.dataset.search || '').includes(q);
      const show = mArah && mKat && mSearch;
      tr.classList.toggle('hidden', !show);
      if (show) visible++;
    });

    const info = document.getElementById('generalLogCountInfo');
    if (info) {
      info.textContent = `Menampilkan ${visible} dari ${rows.length} transaksi`;
    }
  }
</script>

<!-- Modal Gabungkan Bahan -->
<div id="modalGabung" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-2xl overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/50">
      <div>
        <h3 class="text-xl font-bold text-gray-800">Gabungkan Bahan Baku</h3>
        <p class="text-xs text-gray-500">Campur bahan dari Truk, Kontainer, Supplier, atau Stok Gabungan lain yang <strong>masih ada sisa stok</strong> dengan kalkulasi HPP WAC otomatis.</p>
      </div>
      <button onclick="closeGabungModal()" class="p-2 hover:bg-gray-200 rounded-full transition">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>
    <div class="p-6">

      <!-- Alert jika tidak ada stok eligible -->
      <div id="infoNoEligibleStock" class="hidden mb-4 p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-800 text-xs flex items-center gap-2">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 flex-shrink-0 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
        </svg>
        <span>Saat ini tidak ada bahan baku yang memenuhi kriteria penggabungan (hanya bahan atau stok gabungan yang masih memiliki sisa stok yang dapat digabungkan).</span>
      </div>

      <!-- Tab toggle: Baru / Sudah Ada -->
      <?php if (!empty($existing_penampungan)): ?>
        <div class="flex gap-2 mb-5 p-1 bg-gray-100 rounded-xl">
          <button id="tab_baru" onclick="setGabungMode('baru')" class="flex-1 py-2 rounded-lg text-xs font-bold transition bg-emerald-600 text-white">
            + Buat Penampungan Baru
          </button>
          <button id="tab_exist" onclick="setGabungMode('exist')" class="flex-1 py-2 rounded-lg text-xs font-bold transition bg-gray-100 text-gray-600">
            Tambah ke Penampungan Ada
          </button>
        </div>
      <?php endif; ?>

      <!-- Mode: Buat Baru -->
      <div id="section_nama_baru" class="mb-5">
        <label class="block text-sm font-bold text-gray-700 mb-1">Nama Penampungan / Wadah Baru</label>
        <input type="text" id="nama_penampungan" placeholder="Misal: Wadah Campuran A & B"
          class="w-full border border-gray-300 rounded-xl px-4 py-3 focus:ring-2 focus:ring-emerald-500 outline-none transition shadow-sm text-sm">
      </div>

      <!-- Mode: Pilih yang Sudah Ada -->
      <div id="section_nama_exist" class="mb-5 hidden">
        <label class="block text-sm font-bold text-gray-700 mb-1">Pilih Penampungan yang Sudah Ada</label>
        <select id="existing_penampungan_id" onchange="handleExistingPenampunganChange()"
          class="w-full border border-gray-300 rounded-xl px-4 py-3 focus:ring-2 focus:ring-emerald-500 outline-none transition shadow-sm text-sm bg-white">
          <option value="">-- Pilih Penampungan --</option>
          <?php foreach ($existing_penampungan as $pn):
            $sisa_pn = (float)$pn['total_masuk'] - (float)$pn['terpakai'];
            $hpp_pn = round((float)$pn['hpp_wac']);
          ?>
            <option value="<?= $pn['id'] ?>">
              <?= htmlspecialchars($pn['nama_penampungan']) ?> (Sisa: <?= number_format($sisa_pn, 0, ',', '.') ?> kg @ Rp <?= number_format($hpp_pn, 0, ',', '.') ?>/kg)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mb-4 flex justify-between items-center">
        <h4 class="text-sm font-bold text-gray-700 uppercase tracking-wider">Sumber Bahan yang Digabung</h4>
        <button type="button" onclick="addGabungRow()" class="text-xs font-bold text-emerald-600 hover:text-emerald-700 flex items-center gap-1">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          TAMBAH SUMBER
        </button>
      </div>

      <div id="gabungItemsContainer" class="space-y-3 max-h-[220px] overflow-y-auto pr-2 mb-4">
        <!-- Rows added by JS -->
      </div>

      <!-- Live WAC Calculation Box -->
      <div id="liveWacSummaryBox" class="hidden mb-6 p-4 rounded-2xl bg-gradient-to-br from-indigo-50 to-slate-50 border border-indigo-100 shadow-inner">
        <div class="flex items-center justify-between mb-2">
          <div class="flex items-center gap-1.5">
            <span class="text-xs font-bold text-indigo-900 uppercase tracking-wider">Simulasi HPP Campuran (WAC)</span>
            <span class="text-[10px] bg-indigo-100 text-indigo-700 font-bold px-1.5 py-0.5 rounded">Live</span>
          </div>
          <span id="liveWacSubInfo" class="text-[11px] text-gray-500 italic"></span>
        </div>
        <div class="grid grid-cols-3 gap-3 pt-2 border-t border-indigo-100">
          <div>
            <div class="text-[11px] text-gray-500 font-medium">Total Qty Campuran</div>
            <div id="liveWacTotalQty" class="text-sm font-bold text-gray-800">0 kg</div>
          </div>
          <div>
            <div class="text-[11px] text-gray-500 font-medium">Total Modal Bahan</div>
            <div id="liveWacTotalModal" class="text-sm font-bold text-gray-800">Rp 0</div>
          </div>
          <div class="text-right">
            <div class="text-[11px] text-indigo-700 font-semibold">HPP Acuan (WAC)</div>
            <div id="liveWacHpp" class="text-base font-extrabold text-indigo-700">Rp 0 /kg</div>
          </div>
        </div>
      </div>

      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button onclick="closeGabungModal()" class="px-6 py-3 bg-gray-100 text-gray-700 rounded-xl font-bold hover:bg-gray-200 transition">Batal</button>
        <button id="btnSubmitGabung" onclick="submitGabung()" class="px-8 py-3 bg-emerald-600 text-white rounded-xl font-bold hover:bg-emerald-700 shadow-lg shadow-emerald-200 transition-all disabled:opacity-50 disabled:cursor-not-allowed">Simpan Campuran</button>
      </div>
    </div>
  </div>
</div>

<!-- Modal Detail Penampungan -->
<div id="modalDetailPenampungan" class="hidden fixed inset-0 bg-black/60 z-[60] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-4xl overflow-hidden">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/50">
      <div>
        <h3 id="detailTitle" class="text-xl font-bold text-gray-800">Detail Penampungan</h3>
        <p class="text-xs text-gray-500">Rincian komposisi bahan baku dan simulasi Weighted Average Cost (WAC).</p>
      </div>
      <button onclick="closeDetailModal()" class="p-2 hover:bg-gray-200 rounded-full transition">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>
    <div id="detailContent" class="overflow-x-auto">
      <!-- Content loaded by JS -->
    </div>
    <div class="p-6 border-t border-gray-100 flex justify-end">
      <button onclick="closeDetailModal()" class="px-6 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold hover:bg-gray-200 transition">Tutup</button>
    </div>
  </div>
</div>

<!-- Modal Form Input/Edit Pengeluaran Kontainer -->
<div id="modalPengeluaranKontainer" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/70">
      <div>
        <h3 id="modalPengeluaranTitle" class="text-lg font-bold text-gray-800">Tambah Pengeluaran Kontainer</h3>
        <p id="modalPengeluaranSubtitle" class="text-xs text-gray-500 mt-0.5">Biaya tambahan kedatangan / bongkar muat kontainer</p>
      </div>
      <button onclick="closeModalInputPengeluaran()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formPengeluaranKontainer" onsubmit="submitFormPengeluaran(event)" class="p-6 space-y-4">
      <input type="hidden" name="id" id="pengeluaran_id" value="">
      <input type="hidden" name="id_kontainer" id="pengeluaran_id_kontainer" value="">

      <!-- Info Banner Kontainer -->
      <div class="p-3 bg-indigo-50 border border-indigo-100 rounded-xl text-xs flex items-center justify-between">
        <div>
          <span class="text-indigo-600 font-semibold">Kontainer:</span>
          <span id="label_kontainer_info" class="font-bold text-indigo-900 ml-1">-</span>
        </div>
        <div>
          <span class="text-indigo-600 font-semibold">Total Berat:</span>
          <span id="label_kontainer_berat" class="font-bold text-indigo-900 ml-1">-</span>
        </div>
      </div>

      <!-- Tanggal Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Pengeluaran <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal" id="pengeluaran_tanggal" required
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition">
      </div>

      <!-- Jenis Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Jenis Pengeluaran <span class="text-red-500">*</span></label>
        <input type="text" name="jenis_pengeluaran" id="pengeluaran_jenis" list="list_jenis_pengeluaran" required
          placeholder="Misal: Biaya Bongkar Muat, Upah Buruh, Timbang Lokal"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition">
        <datalist id="list_jenis_pengeluaran">
          <option value="Biaya Bongkar Muat"></option>
          <option value="Upah Buruh Bongkar"></option>
          <option value="Biaya Timbang Lokal / Jembatan Timbang"></option>
          <option value="Biaya Kebersihan & Penitipan"></option>
          <option value="Biaya Sewa Gudang Sementara"></option>
          <option value="Biaya Transportasi Lokal"></option>
          <option value="Biaya Koordinasi Lapangan"></option>
        </datalist>
      </div>

      <!-- Nominal -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Nominal (Rp) <span class="text-red-500">*</span></label>
        <div class="relative">
          <span class="absolute left-3 top-2.5 text-gray-500 text-sm font-semibold">Rp</span>
          <input type="text" name="nominal" id="pengeluaran_nominal" required inputmode="numeric"
            placeholder="0" oninput="formatNominalInput(this)"
            class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl text-sm font-bold text-gray-800 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition text-right">
        </div>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Tambahan (Opsional)</label>
        <textarea name="catatan" id="pengeluaran_catatan" rows="2"
          placeholder="Keterangan tambahan atau rincian nota..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition"></textarea>
      </div>

      <!-- Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalInputPengeluaran()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">Batal</button>
        <button type="submit" id="btnSubmitPengeluaran" class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold text-xs shadow-md shadow-indigo-200 transition flex items-center gap-2">
          <span>Simpan Biaya</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Input / Edit Timbang Kedatangan Kontainer -->
<div id="modalTimbangKedatanganKontainer" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-amber-50/60">
      <div class="flex items-center gap-3">
        <div class="p-2.5 bg-amber-500 text-white rounded-2xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
          </svg>
        </div>
        <div>
          <h3 class="text-lg font-bold text-gray-800">Timbang Kedatangan Kontainer</h3>
          <p class="text-xs text-gray-500 mt-0.5">Catat berat aktual saat tiba di gudang untuk hitung susut</p>
        </div>
      </div>
      <button onclick="closeModalTimbangKedatangan()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formTimbangKedatanganKontainer" onsubmit="submitFormTimbangKedatangan(event)" class="p-6 space-y-4">
      <input type="hidden" name="id_kontainer" id="timbang_id_kontainer" value="">
      <input type="hidden" id="timbang_modal_berat_kirim_val" value="0">

      <!-- Info Banner Kontainer -->
      <div class="p-3 bg-gray-50 border border-gray-200 rounded-2xl text-xs flex items-center justify-between">
        <div>
          <span class="text-gray-500">Kontainer:</span>
          <span id="timbang_modal_kontainer_info" class="font-bold text-gray-900 ml-1">-</span>
        </div>
        <div>
          <span class="text-gray-500">Berat Kirim (Asal):</span>
          <span id="timbang_modal_berat_kirim" class="font-bold text-gray-900 ml-1">-</span>
        </div>
      </div>

      <!-- Tanggal Timbang -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Timbang Tiba <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal_timbang" id="timbang_modal_tanggal" required
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition">
      </div>

      <!-- Berat Setelah Sampai -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Berat Setelah Sampai (Kg) <span class="text-red-500">*</span></label>
        <div class="relative">
          <input type="text" name="berat_sampai" id="timbang_modal_berat_sampai" required inputmode="numeric"
            placeholder="0" oninput="formatNominalInput(this); hitungSusutModalKedatangan();"
            class="w-full pr-12 pl-4 py-2.5 border border-gray-300 rounded-xl text-base font-bold text-gray-800 focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition text-right">
          <span class="absolute right-3.5 top-2.5 text-gray-400 text-sm font-semibold">kg</span>
        </div>
      </div>

      <!-- Live Shrinkage Display -->
      <div class="p-3 bg-amber-50/70 border border-amber-200 rounded-2xl text-xs flex justify-between items-center">
        <span class="text-amber-800 font-semibold">Penyusutan Perjalanan:</span>
        <span id="timbang_modal_live_susut" class="font-bold text-gray-400 text-sm">-0 kg (0.00%)</span>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Penimbangan (Opsional)</label>
        <textarea name="catatan" id="timbang_modal_catatan" rows="2"
          placeholder="Misal: Ditimbang di Jembatan Timbang Luar, kondisi arang kering..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition"></textarea>
      </div>

      <!-- Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalTimbangKedatangan()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">Batal</button>
        <button type="submit" id="btnSubmitTimbangKedatangan" class="px-6 py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-bold text-xs shadow-md shadow-amber-200 transition flex items-center gap-2">
          <span>Simpan Data Timbang</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Ambil dari Kontainer Lunas Fayyfir 2 -->
<div id="modalAmbilKontainerFayyfir" class="hidden fixed inset-0 bg-black/60 z-50 flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-xl overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gradient-to-r from-slate-900 via-indigo-950 to-slate-900 text-white">
      <div class="flex items-center gap-3">
        <div class="p-2.5 bg-indigo-600/60 border border-indigo-400/30 text-white rounded-2xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </div>
        <div>
          <h3 class="text-lg font-bold text-white">Ambil dari Kontainer Fayyfir 2</h3>
          <p class="text-xs text-indigo-200">Tarik kontainer lunas ke stok <strong><?= htmlspecialchars($info_bahan['nama_bahan']) ?></strong></p>
        </div>
      </div>
      <button type="button" onclick="closeModalAmbilKontainer()" class="p-2 hover:bg-white/10 rounded-full transition text-gray-300 hover:text-white">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form method="POST" action="view-detail.php?id=<?= $id_bahan ?>" id="formAmbilKontainer" class="p-6 space-y-5">
      <input type="hidden" name="action" value="tarik_kontainer_fayyfir">
      <input type="hidden" name="id_bahan" value="<?= $id_bahan ?>">

      <!-- Dropdown Pilih No Kontainer -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-2">
          Pilih No. Kontainer Lunas <span class="text-red-500">*</span>
        </label>
        <select name="id_kontainer" id="select_kontainer_fayyfir" onchange="onPilihKontainerFayyfir(this)" required
          class="w-full border border-gray-300 rounded-xl px-4 py-3 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition bg-white shadow-xs">
          <option value="">-- Pilih No Kontainer --</option>
          <?php if (!empty($avail_kontainer_fayyfir)): ?>
            <?php foreach ($avail_kontainer_fayyfir as $ak): ?>
              <option value="<?= $ak['id'] ?>">
                <?= htmlspecialchars($ak['container_number']) ?> <?= !empty($ak['number']) ? "(#" . htmlspecialchars($ak['number']) . ")" : "" ?> &bull; <?= htmlspecialchars($ak['region_name'] ?: 'Tanpa Wilayah') ?> &bull; <?= number_format($ak['total_weight'], 0, ',', '.') ?> kg
              </option>
            <?php endforeach; ?>
          <?php else: ?>
            <option value="" disabled>Tidak ada kontainer lunas baru yang tersedia</option>
          <?php endif; ?>
        </select>
        <p class="text-[11px] text-gray-400 mt-1.5">
          * Hanya menampilkan kontainer di Fayyfir 2 yang berstatus <strong>Lunas</strong> dan belum dimasukkan ke stok bahan manapun.
        </p>
      </div>

      <!-- Preview Detail Kontainer Terpilih -->
      <div id="card_detail_kontainer_preview" class="hidden bg-slate-50 border border-indigo-100 rounded-2xl p-4 space-y-3 transition-all animate-in fade-in duration-200">
        <div class="flex items-center justify-between pb-2 border-b border-gray-200">
          <div>
            <div class="text-xs text-gray-500">Nomor Kontainer</div>
            <div class="text-base font-extrabold text-indigo-900" id="preview_ktr_nomor">-</div>
          </div>
          <div class="text-right">
            <span class="px-2.5 py-1 bg-emerald-100 text-emerald-800 rounded-lg text-xs font-bold" id="preview_ktr_status">LUNAS</span>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3 text-xs">
          <div class="bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
            <div class="text-gray-400 text-[10px] uppercase font-bold tracking-wider">Wilayah Asal</div>
            <div class="font-bold text-gray-800 mt-0.5" id="preview_ktr_wilayah">-</div>
            <div class="text-[10px] text-gray-400 mt-1" id="preview_ktr_supplier">Supplier: -</div>
          </div>
          <div class="bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
            <div class="text-gray-400 text-[10px] uppercase font-bold tracking-wider">Tgl Pelunasan</div>
            <div class="font-bold text-gray-800 mt-0.5" id="preview_ktr_tgl_lunas">-</div>
            <div class="text-[10px] text-emerald-600 font-medium mt-1">Fayyfir 2</div>
          </div>
          <div class="bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
            <div class="text-gray-400 text-[10px] uppercase font-bold tracking-wider">Berat Kirim (Asal)</div>
            <div class="text-base font-extrabold text-indigo-700 mt-0.5" id="preview_ktr_berat">- kg</div>
            <div class="text-[10px] text-gray-400 mt-0.5">Berat awal dari transaksi</div>
          </div>
          <div class="bg-white p-3 rounded-xl border border-gray-100 shadow-2xs">
            <div class="text-gray-400 text-[10px] uppercase font-bold tracking-wider">Harga Awal / Kg</div>
            <div class="text-base font-extrabold text-gray-900 mt-0.5" id="preview_ktr_harga">Rp -</div>
            <div class="text-[10px] text-gray-400 mt-0.5" id="preview_ktr_nilai">Nilai: Rp -</div>
          </div>
        </div>

        <!-- Info Alokasi Bahan -->
        <div class="p-3 bg-indigo-50/80 border border-indigo-200/80 rounded-xl text-xs text-indigo-900 flex items-start gap-2">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
          <div>
            Kontainer ini akan dimasukkan ke stok bahan <strong><?= htmlspecialchars($info_bahan['nama_bahan']) ?></strong>. Setelah ditarik, Anda dapat melakukan penimbangan kedatangan dan pencatatan biaya tambahan di tabel kontainer.
          </div>
        </div>
      </div>

      <!-- Action Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalAmbilKontainer()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">
          Batal
        </button>
        <button type="submit" id="btnSubmitTarikKontainer" disabled class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 disabled:bg-indigo-300 disabled:cursor-not-allowed text-white rounded-xl font-bold text-xs shadow-md shadow-indigo-200 transition flex items-center gap-2">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
          </svg>
          <span>Tarik ke Stok <?= htmlspecialchars($info_bahan['nama_bahan']) ?></span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php include "../partials/footer.php"; ?>