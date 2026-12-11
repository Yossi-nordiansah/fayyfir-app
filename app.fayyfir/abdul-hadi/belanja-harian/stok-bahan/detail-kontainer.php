<?php
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}
require_once __DIR__ . "/../../config.php";
$conn = get_conn2();
require_once __DIR__ . "/../includes/helpers.php";

if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login.php");
  exit();
}

$id_kontainer = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$id_bahan = isset($_GET['id_bahan']) ? (int)$_GET['id_bahan'] : 0;

if ($id_kontainer <= 0) {
  header("Location: view-detail.php?id=" . ($id_bahan > 0 ? $id_bahan : 1));
  exit();
}

// Deteksi otomatis bahan yang menaungi kontainer ini jika id_bahan belum diberikan
if ($id_bahan <= 0) {
  $stmtBahanKtr = $conn->prepare("SELECT id_bahan FROM bb_pembelian_awal WHERE id_kontainer = ? LIMIT 1");
  $stmtBahanKtr->bind_param("i", $id_kontainer);
  $stmtBahanKtr->execute();
  $rowB = $stmtBahanKtr->get_result()->fetch_assoc();
  $stmtBahanKtr->close();
  $id_bahan = ($rowB && !empty($rowB['id_bahan'])) ? (int)$rowB['id_bahan'] : 1;
}

// 1. Ambil detail kontainer
$qKontainer = "
    SELECT 
        c.*,
        COALESCE(tw.total_weight, 0) AS total_weight,
        COALESCE(tw.grand_total, 0) AS trx_total,
        COALESCE(tw.jml_transaksi, 0) AS jml_transaksi,
        COALESCE(exp.fayyfir_expenses, 0) AS fayyfir_expenses,
        COALESCE(supp.supplier_names, '-') AS supplier_names,
        bkt.id AS timbang_id,
        bkt.tanggal_timbang,
        bkt.berat_sampai,
        bkt.susut_kg,
        bkt.catatan AS catatan_timbang,
        bkt.created_at AS timbang_created_at,
        u_tb.name AS penimbang_name,
        COALESCE(pd_used.terpakai, 0) AS terpakai
    FROM containers c
    LEFT JOIN (
        SELECT 
            container_id, 
            SUM(weight_kg) AS total_weight, 
            SUM(grand_total) AS grand_total,
            COUNT(*) AS jml_transaksi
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
    LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
    LEFT JOIN users u_tb ON u_tb.id = bkt.created_by
    LEFT JOIN (
        SELECT
            COALESCE(pd.id_kontainer, pa.id_kontainer) AS c_id,
            SUM(pd.berat_masuk) AS terpakai
        FROM bb_proses_detail pd
        LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
        WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
        GROUP BY c_id
    ) pd_used ON pd_used.c_id = c.id
    WHERE c.id = ?
";
$stmt = $conn->prepare($qKontainer);
$stmt->bind_param("i", $id_kontainer);
$stmt->execute();
$kontainer = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$kontainer) {
  echo "Data kontainer tidak ditemukan.";
  exit();
}

// 2. Ambil data transaksi asal (Fayyfir 2)
$qTrx = "
    SELECT t.*, s.name AS supplier_name
    FROM transactions t
    LEFT JOIN suppliers s ON s.id = t.supplier_id
    WHERE t.container_id = ?
    ORDER BY t.transaction_date ASC
";
$stmtTrx = $conn->prepare($qTrx);
$stmtTrx->bind_param("i", $id_kontainer);
$stmtTrx->execute();
$transactions = $stmtTrx->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtTrx->close();

// 3. Ambil pengeluaran tambahan kedatangan di gudang (bb_kontainer_pengeluaran)
$qPengeluaran = "
    SELECT p.*, u.name AS creator_name
    FROM bb_kontainer_pengeluaran p
    LEFT JOIN users u ON u.id = p.created_by
    WHERE p.id_kontainer = ?
    ORDER BY p.tanggal DESC, p.id DESC
";
$stmtP = $conn->prepare($qPengeluaran);
$stmtP->bind_param("i", $id_kontainer);
$stmtP->execute();
$pengeluaran_list = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtP->close();

$total_pengeluaran_gudang = 0;
foreach ($pengeluaran_list as $p) {
  $total_pengeluaran_gudang += (float)$p['nominal'];
}

// 4. Ambil riwayat pemakaian ke produksi
$qProd = "
    SELECT 
        pd.id, pd.id_pembelian, pd.tanggal_proses, pd.berat_masuk, pd.tahap_ke, pd.status,
        COALESCE(pd.nama_tahap, pm.nama_proses, CONCAT('Tahap ', pd.tahap_ke)) AS nama_tahap,
        pd.kode_produksi,
        pa.kode_batch,
        COALESCE(pd.metode_produksi, 'tertimbang') AS metode_produksi,
        pd.status_batch,
        pd.catatan
    FROM bb_proses_detail pd
    LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
    LEFT JOIN bb_proses_master pm ON pm.id = pd.id_proses_master
    WHERE (pd.id_kontainer = ? OR pa.id_kontainer = ?) 
      AND pd.tahap_ke = 0 
      AND pd.status != 'batal'
    ORDER BY pd.tanggal_proses DESC, pd.id DESC
";
$stmtProd = $conn->prepare($qProd);
$stmtProd->bind_param("ii", $id_kontainer, $id_kontainer);
$stmtProd->execute();
$riwayat_produksi = $stmtProd->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtProd->close();

// Kalkulasi Metrik & HPP
$weight_kirim = (float)$kontainer['total_weight'];
$sudah_timbang = ($kontainer['berat_sampai'] !== null && (float)$kontainer['berat_sampai'] > 0);
$berat_sampai = $sudah_timbang ? (float)$kontainer['berat_sampai'] : 0;
$effective_weight = $sudah_timbang ? $berat_sampai : $weight_kirim;

$susut_kg = $sudah_timbang ? round($weight_kirim - $berat_sampai, 2) : 0;
$persen_susut = ($weight_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;

$terpakai = (float)$kontainer['terpakai'];
$sisa_stok = max(0, $effective_weight - $terpakai);

$selling_price = (float)$kontainer['selling_price'];
$trx_total = (float)$kontainer['trx_total'];
$fayyfir_exp = (float)$kontainer['fayyfir_expenses'];

$harga_awal_kg = ($selling_price > 0) ? $selling_price : (($weight_kirim > 0) ? ($trx_total + $fayyfir_exp) / $weight_kirim : 0);
$nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : ($trx_total + $fayyfir_exp);
$total_modal = $nilai_awal + $total_pengeluaran_gudang;
$hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;
$kenaikan_hpp = $hpp_efektif - $harga_awal_kg;

$activeMenu = "stok-bahan";
$activeModule = "Detail Kontainer";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <!-- Breadcrumb & Back Button -->
  <div class="mb-6">
    <a href="view-detail.php?id=<?= $id_bahan ?>" class="inline-flex items-center gap-2 text-sm font-semibold text-blue-600 hover:text-blue-800 transition-colors">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
      </svg>
      Kembali ke Stok Bahan (Arang Batok)
    </a>
  </div>

  <!-- Header Banner Kontainer -->
  <div class="bg-gradient-to-r from-slate-900 via-indigo-950 to-slate-900 rounded-3xl shadow-md border border-indigo-900/50 p-6 sm:p-8 text-white mb-8">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-6">
      <div class="flex items-start gap-4">
        <div class="p-4 bg-indigo-500/20 rounded-2xl border border-indigo-400/30 text-indigo-300">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap mb-1.5">
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white"><?= htmlspecialchars($kontainer['container_number']) ?></h1>
            <?php if (!empty($kontainer['number'])): ?>
              <span class="px-2.5 py-0.5 rounded-lg text-xs font-bold bg-white/20 text-white border border-white/20">#<?= htmlspecialchars($kontainer['number']) ?></span>
            <?php endif; ?>
            <span class="px-3 py-0.5 rounded-full text-xs font-bold bg-emerald-500/20 text-emerald-300 border border-emerald-400/30">
              ● Lunas
            </span>
            <?php if ($sudah_timbang): ?>
              <span class="px-3 py-0.5 rounded-full text-xs font-bold bg-blue-500/20 text-blue-300 border border-blue-400/30">
                ✓ Sudah Timbang Kedatangan
              </span>
            <?php else: ?>
              <span class="px-3 py-0.5 rounded-full text-xs font-bold bg-amber-500/20 text-amber-300 border border-amber-400/30">
                ⚠ Belum Timbang Kedatangan
              </span>
            <?php endif; ?>
          </div>
          <p class="text-xs sm:text-sm text-indigo-200">
            Wilayah Asal: <span class="text-white font-medium"><?= htmlspecialchars($kontainer['region_name'] ?: '-') ?></span>
            &bull; Ekspedisi: <span class="text-white font-medium"><?= htmlspecialchars($kontainer['expedition'] ?: '-') ?></span>
            &bull; Pelayaran: <span class="text-white font-medium"><?= htmlspecialchars($kontainer['shipping_line'] ?: '-') ?></span>
            &bull; Tgl Lunas: <span class="text-white font-medium"><?= !empty($kontainer['lunas_at']) ? date('d/m/Y H:i', strtotime($kontainer['lunas_at'])) : '-' ?></span>
          </p>
        </div>
      </div>
    </div>
  </div>

  <!-- KPI Cards Metric Grid -->
  <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-4 gap-4 mb-8">
    <!-- Berat Pengiriman (Asal) -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Berat Kirim (Asal)</div>
      <div class="text-xl sm:text-2xl font-black text-gray-900"><?= number_format($weight_kirim, 0, ',', '.') ?> <span class="text-xs font-normal text-gray-500">kg</span></div>
      <div class="text-[11px] text-gray-400 mt-1">Data pembelian Fayyfir 2</div>
    </div>

    <!-- Berat Sampai (Gudang) -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Berat Setelah Sampai</div>
      <?php if ($sudah_timbang): ?>
        <div class="text-xl sm:text-2xl font-black text-indigo-700"><?= number_format($berat_sampai, 0, ',', '.') ?> <span class="text-xs font-normal text-indigo-500">kg</span></div>
        <div class="text-[11px] text-emerald-600 font-medium mt-1">Ditimbang di gudang</div>
      <?php else: ?>
        <div class="text-lg font-bold text-amber-600">Belum Ditimbang</div>
        <div class="text-[11px] text-gray-400 mt-1">Estimasi pakai berat kirim</div>
      <?php endif; ?>
    </div>

    <!-- Susut Perjalanan -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Penyusutan di Jalan</div>
      <?php if ($sudah_timbang): ?>
        <div class="text-xl sm:text-2xl font-black text-rose-600">-<?= number_format($susut_kg, 0, ',', '.') ?> <span class="text-xs font-normal text-rose-500">kg</span></div>
        <div class="text-[11px] text-rose-500 font-semibold mt-1">Susut <?= number_format($persen_susut, 2, ',', '.') ?>%</div>
      <?php else: ?>
        <div class="text-xl sm:text-2xl font-black text-gray-400">-</div>
        <div class="text-[11px] text-gray-400 mt-1">Menunggu timbang</div>
      <?php endif; ?>
    </div>

    <!-- Sisa Stok Tersedia -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-emerald-100 bg-emerald-50/30">
      <div class="text-xs text-emerald-700 font-medium mb-1">Sisa Stok Bahan</div>
      <div class="text-xl sm:text-2xl font-black text-emerald-800"><?= number_format($sisa_stok, 0, ',', '.') ?> <span class="text-xs font-normal text-emerald-600">kg</span></div>
      <div class="text-[11px] text-emerald-600 mt-1">Terpakai: <?= number_format($terpakai, 0, ',', '.') ?> kg</div>
    </div>

    <!-- Harga Awal / Kg -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Harga Bahan Awal</div>
      <div class="text-xl sm:text-2xl font-black text-gray-800">Rp <?= number_format($harga_awal_kg, 0, ',', '.') ?></div>
      <div class="text-[11px] text-gray-400 mt-1">Nilai: Rp <?= number_format($nilai_awal, 0, ',', '.') ?></div>
    </div>

    <!-- Pengeluaran Tambahan Gudang -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-purple-100 bg-purple-50/20">
      <div class="text-xs text-purple-700 font-medium mb-1">Biaya Tambahan Gudang</div>
      <div class="text-xl sm:text-2xl font-black text-purple-800">Rp <?= number_format($total_pengeluaran_gudang, 0, ',', '.') ?></div>
      <div class="text-[11px] text-purple-600 mt-1"><?= count($pengeluaran_list) ?> transaksi dicatat</div>
    </div>

    <!-- Total Nilai Modal -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Total Modal Kontainer</div>
      <div class="text-xl sm:text-2xl font-black text-gray-900">Rp <?= number_format($total_modal, 0, ',', '.') ?></div>
      <div class="text-[11px] text-gray-400 mt-1">Bahan Awal + Biaya Tambahan</div>
    </div>

    <!-- HPP Efektif / Kg -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-indigo-200 bg-indigo-50/40">
      <div class="text-xs text-indigo-700 font-bold mb-1">HPP Efektif / Kg</div>
      <div class="text-xl sm:text-2xl font-black text-indigo-900">Rp <?= number_format($hpp_efektif, 0, ',', '.') ?></div>
      <div class="text-[11px] font-semibold <?= $kenaikan_hpp > 0 ? 'text-amber-600' : 'text-gray-400' ?> mt-1">
        <?= $kenaikan_hpp > 0 ? '+Rp ' . number_format($kenaikan_hpp, 0, ',', '.') . '/kg (susut & biaya)' : 'Harga bahan tetap' ?>
      </div>
    </div>
  </div>

  <!-- Main Content Grid -->
  <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">

    <!-- Left Column: Informasi Timbang & Analisis Susut (Span 1) -->
    <div class="lg:col-span-1 space-y-8">

      <!-- Card: Penimbangan Kedatangan -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="p-5 bg-gradient-to-r from-amber-500/10 via-amber-500/5 to-transparent border-b border-amber-100 flex items-center justify-between">
          <div class="flex items-center gap-2">
            <div class="p-2 bg-amber-500 text-white rounded-xl">
              <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
              </svg>
            </div>
            <h3 class="font-bold text-gray-800 text-base">Timbang Kedatangan</h3>
          </div>
          <button type="button" onclick="openModalTimbang()" class="text-xs font-bold text-amber-600 hover:text-amber-800 transition">
            <?= $sudah_timbang ? 'Edit' : '+ Catat' ?>
          </button>
        </div>

        <div class="p-5 space-y-4 text-xs">
          <?php if ($sudah_timbang): ?>
            <!-- Visual Flow Comparison -->
            <div class="bg-gray-50 p-4 rounded-xl border border-gray-200">
              <div class="flex items-center justify-between mb-3 text-gray-500 font-semibold text-[11px] uppercase tracking-wider">
                <span>Asal (Berangkat)</span>
                <span>Gudang (Tiba)</span>
              </div>
              <div class="flex items-center justify-between">
                <div>
                  <div class="text-lg font-black text-gray-800"><?= number_format($weight_kirim, 0, ',', '.') ?> kg</div>
                  <div class="text-[10px] text-gray-400">Berat transaksi</div>
                </div>
                <div class="flex flex-col items-center px-2">
                  <span class="text-rose-500 font-bold text-xs">-<?= number_format($susut_kg, 0, ',', '.') ?> kg</span>
                  <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                  </svg>
                  <span class="text-[10px] text-rose-500 font-semibold">(<?= number_format($persen_susut, 2, ',', '.') ?>%)</span>
                </div>
                <div class="text-right">
                  <div class="text-lg font-black text-indigo-700"><?= number_format($berat_sampai, 0, ',', '.') ?> kg</div>
                  <div class="text-[10px] text-indigo-400">Berat tiba gudang</div>
                </div>
              </div>
            </div>

            <!-- Detail Rows -->
            <div class="divide-y divide-gray-100">
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Tanggal Timbang Tiba:</span>
                <span class="font-bold text-gray-800"><?= date('d/m/Y', strtotime($kontainer['tanggal_timbang'])) ?></span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Penyusutan Perjalanan:</span>
                <span class="font-bold text-rose-600">-<?= number_format($susut_kg, 0, ',', '.') ?> kg (<?= number_format($persen_susut, 2, ',', '.') ?>%)</span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Petugas Penimbang:</span>
                <span class="font-bold text-gray-800"><?= htmlspecialchars($kontainer['penimbang_name'] ?: 'Admin') ?></span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Dicatat Pada:</span>
                <span class="text-gray-600"><?= !empty($kontainer['timbang_created_at']) ? date('d/m/Y H:i', strtotime($kontainer['timbang_created_at'])) : '-' ?></span>
              </div>
              <?php if (!empty($kontainer['catatan_timbang'])): ?>
                <div class="py-2.5">
                  <span class="text-gray-500 block mb-1">Catatan Kondisi Barang:</span>
                  <div class="p-3 bg-amber-50/50 rounded-xl text-gray-700 italic border border-amber-100">
                    "<?= htmlspecialchars($kontainer['catatan_timbang']) ?>"
                  </div>
                </div>
              <?php endif; ?>
            </div>

            <!-- Button Update Timbang Sampai -->
            <button type="button" onclick="openModalTimbang()" class="w-full mt-2 py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-bold text-xs shadow-sm transition flex items-center justify-center gap-1.5">
              <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
              </svg>
              <span>Update Timbang Sampai</span>
            </button>
          <?php else: ?>
            <div class="text-center py-6">
              <div class="w-12 h-12 bg-amber-100 rounded-2xl flex items-center justify-center mx-auto mb-3 text-amber-600">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
              </div>
              <h4 class="font-bold text-gray-800 text-sm mb-1">Belum Ditimbang Ulang</h4>
              <p class="text-gray-500 text-xs mb-4">Kontainer ini belum dicatat penimbangan ulangnya saat tiba di gudang pabrik.</p>
              <button type="button" onclick="openModalTimbang()" class="w-full py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-bold text-xs shadow-sm transition">
                + Input Berat Setelah Sampai
              </button>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Card: Ringkasan Transaksi Asal Fayyfir 2 -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 text-xs">
        <h3 class="font-bold text-gray-800 text-sm mb-3">Informasi Pembelian Asal (Fayyfir 2)</h3>
        <div class="space-y-2 text-gray-600">
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span>Supplier Asal:</span>
            <span class="font-bold text-gray-800"><?= htmlspecialchars($kontainer['supplier_names']) ?></span>
          </div>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span>Jumlah Surat Jalan:</span>
            <span class="font-bold text-gray-800"><?= count($transactions) ?> Transaksi</span>
          </div>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span>Biaya Pembelian Asal:</span>
            <span class="font-bold text-gray-800">Rp <?= number_format($trx_total, 0, ',', '.') ?></span>
          </div>
          <?php if ($fayyfir_exp > 0): ?>
            <div class="flex justify-between py-1 border-b border-gray-50">
              <span>Biaya Operasional Asal:</span>
              <span class="font-bold text-gray-800">Rp <?= number_format($fayyfir_exp, 0, ',', '.') ?></span>
            </div>
          <?php endif; ?>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span>Selling Price Fayyfir 2:</span>
            <span class="font-bold text-gray-800"><?= $selling_price > 0 ? 'Rp ' . number_format($selling_price, 0, ',', '.') . '/kg' : '-' ?></span>
          </div>
        </div>
      </div>

    </div>

    <!-- Right Column: Pengeluaran Tambahan & Riwayat Produksi (Span 2) -->
    <div class="lg:col-span-2 space-y-8">

      <!-- Card: Pengeluaran Tambahan Kontainer (Gudang) -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="p-5 bg-gradient-to-r from-purple-900/10 via-indigo-900/5 to-transparent border-b border-purple-100 flex items-center justify-between flex-wrap gap-4">
          <div>
            <h3 class="font-bold text-gray-800 text-base">Rincian Pengeluaran Tambahan Kedatangan</h3>
            <p class="text-xs text-gray-500">Biaya bongkar muat, upah buruh, timbang lokal, dll saat kontainer tiba di gudang.</p>
          </div>
          <button type="button" onclick="openModalPengeluaran()"
            class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold transition shadow-sm flex items-center gap-1.5">
            <span>+ Tambah Biaya</span>
          </button>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-gray-800 text-yellow-400 text-xs">
              <tr>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider">No</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider">Tanggal</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider">Jenis Pengeluaran</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider text-right">Nominal</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider">Catatan</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider">Dicatat Oleh</th>
                <th class="px-5 py-3 font-semibold uppercase tracking-wider text-center">Aksi</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 text-xs">
              <?php if (!empty($pengeluaran_list)): ?>
                <?php foreach ($pengeluaran_list as $idx => $p): ?>
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-5 py-3 text-gray-400 font-medium"><?= $idx + 1 ?></td>
                    <td class="px-5 py-3 text-gray-700 whitespace-nowrap"><?= date('d/m/Y', strtotime($p['tanggal'])) ?></td>
                    <td class="px-5 py-3 font-bold text-gray-900"><?= htmlspecialchars($p['jenis_pengeluaran']) ?></td>
                    <td class="px-5 py-3 text-right font-bold text-purple-700 whitespace-nowrap">
                      Rp <?= number_format($p['nominal'], 0, ',', '.') ?>
                    </td>
                    <td class="px-5 py-3 text-gray-600"><?= htmlspecialchars($p['catatan'] ?: '-') ?></td>
                    <td class="px-5 py-3 text-gray-500"><?= htmlspecialchars($p['creator_name'] ?: '-') ?></td>
                    <td class="px-5 py-3 text-center whitespace-nowrap">
                      <div class="inline-flex items-center gap-1.5">
                        <button type="button" onclick="editPengeluaran(<?= (int)$p['id'] ?>)" class="p-1.5 text-yellow-600 hover:bg-yellow-50 rounded-lg transition" title="Edit">
                          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                          </svg>
                        </button>
                        <button type="button" onclick="deletePengeluaran(<?= (int)$p['id'] ?>, <?= (float)$p['nominal'] ?>, '<?= htmlspecialchars(addslashes($p['jenis_pengeluaran'])) ?>')" class="p-1.5 text-red-600 hover:bg-red-50 rounded-lg transition" title="Hapus">
                          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                          </svg>
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <!-- Total Row -->
                <tr class="bg-purple-50/50 font-bold text-gray-900 border-t-2 border-purple-200">
                  <td colspan="3" class="px-5 py-3.5 text-right uppercase text-[11px] tracking-wider text-purple-900">Total Pengeluaran Tambahan:</td>
                  <td class="px-5 py-3.5 text-right font-black text-purple-800 text-sm">Rp <?= number_format($total_pengeluaran_gudang, 0, ',', '.') ?></td>
                  <td colspan="3"></td>
                </tr>
              <?php else: ?>
                <tr>
                  <td colspan="7" class="px-6 py-8 text-center text-gray-400 italic">
                    Belum ada pengeluaran tambahan yang dicatat untuk kontainer ini.
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Card: Riwayat Pemakaian ke Produksi -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <?php
        $has_unknown_weight = false;
        foreach ($riwayat_produksi as $rp_cek) {
          $is_tambahan_cek = (!empty($rp_cek['catatan']) && stripos($rp_cek['catatan'], 'Penambahan sumber') !== false);
          $is_partial_cek = ((float)$rp_cek['berat_masuk'] > 0 && (float)$rp_cek['berat_masuk'] < (float)$effective_weight);
          $is_terukur_cek = (($rp_cek['metode_produksi'] ?? '') === 'tertimbang') || $is_tambahan_cek || $is_partial_cek;
          if (($rp_cek['metode_produksi'] ?? '') === 'belum_tertimbang' && !$is_terukur_cek) {
            $has_unknown_weight = true;
            break;
          }
        }
        ?>
        <div class="p-5 bg-gray-50 border-b border-gray-100 flex items-center justify-between flex-wrap gap-2">
          <div>
            <h3 class="font-bold text-gray-800 text-base">Riwayat Pemakaian ke Produksi</h3>
            <p class="text-xs text-gray-500">Bahan arang dari kontainer ini yang telah dimasukkan ke tahap produksi batch harian.</p>
          </div>
          <?php if ($has_unknown_weight): ?>
            <span class="text-xs font-bold px-3 py-1 bg-amber-50 text-amber-800 border border-amber-200 rounded-xl" title="Total teralokasi ke produksi (termasuk metode belum tertimbang)">
              Total Alokasi: <?= number_format($terpakai, 0, ',', '.') ?> kg <span class="text-[10px] font-normal italic">(Belum Tertimbang)</span>
            </span>
          <?php else: ?>
            <span class="text-xs font-bold px-3 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-xl">
              Total Terpakai: <?= number_format($terpakai, 0, ',', '.') ?> kg
            </span>
          <?php endif; ?>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-gray-100 text-gray-600 text-xs">
              <tr>
                <th class="px-5 py-3 font-semibold uppercase">No</th>
                <th class="px-5 py-3 font-semibold uppercase">Tanggal Proses</th>
                <th class="px-5 py-3 font-semibold uppercase">Tahap Produksi</th>
                <th class="px-5 py-3 font-semibold uppercase">Kode Produksi</th>
                <th class="px-5 py-3 font-semibold uppercase text-center">Metode</th>
                <th class="px-5 py-3 font-semibold uppercase text-right">Berat Masuk (Kg)</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 text-xs">
              <?php if (!empty($riwayat_produksi)): ?>
                <?php foreach ($riwayat_produksi as $idx => $rp):
                  $is_tambahan = (!empty($rp['catatan']) && stripos($rp['catatan'], 'Penambahan sumber') !== false);
                  $is_partial = ((float)$rp['berat_masuk'] > 0 && (float)$rp['berat_masuk'] < (float)$effective_weight);
                  $is_terukur = (($rp['metode_produksi'] ?? '') === 'tertimbang') || $is_tambahan || $is_partial;
                  $is_belum = (($rp['metode_produksi'] ?? '') === 'belum_tertimbang') && !$is_terukur;
                ?>
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-5 py-3 text-gray-400"><?= $idx + 1 ?></td>
                    <td class="px-5 py-3 text-gray-700 font-medium"><?= date('d/m/Y', strtotime($rp['tanggal_proses'])) ?></td>
                    <td class="px-5 py-3 font-bold text-indigo-700">
                      <?= htmlspecialchars($rp['nama_tahap']) ?>
                      <?php if (!empty($rp['catatan'])): ?>
                        <span class="block text-[11px] font-normal text-gray-500 italic mt-0.5">
                          <?= htmlspecialchars($rp['catatan']) ?>
                        </span>
                      <?php endif; ?>
                    </td>
                    <td class="px-5 py-3 text-gray-800 font-medium">
                      <?php if (!empty($rp['kode_produksi'])): ?>
                        <a href="../proses-produksi/kelola-sub-batch.php?kode_produksi=<?= urlencode($rp['kode_produksi']) ?>"
                          class="font-mono font-bold text-blue-700 hover:text-blue-900 hover:underline inline-flex items-center gap-1"
                          title="Buka proses produksi">
                          <?= htmlspecialchars($rp['kode_produksi']) ?>
                          <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-blue-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                          </svg>
                        </a>
                      <?php else: ?>
                        -
                      <?php endif; ?>
                    </td>
                    <td class="px-5 py-3 text-center">
                      <?php if ($is_belum): ?>
                        <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-300">
                          Belum Tertimbang
                        </span>
                      <?php elseif ($is_partial || $is_tambahan): ?>
                        <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-800 border border-blue-200" title="Bahan masuk sejumlah terukur / sebagian">
                          Tertimbang (Sebagian)
                        </span>
                      <?php else: ?>
                        <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-50 text-blue-800 border border-blue-200">
                          Tertimbang
                        </span>
                      <?php endif; ?>
                    </td>
                    <td class="px-5 py-3 text-right">
                      <?php if ($is_belum): ?>
                        <span class="inline-flex items-center gap-1 text-xs font-semibold text-amber-700 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200 italic" title="Metode belum tertimbang: berat aktual belum diketahui">
                          Belum Diketahui
                        </span>
                      <?php else: ?>
                        <span class="font-bold text-emerald-700 font-mono"><?= number_format($rp['berat_masuk'], 0, ',', '.') ?> kg</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="px-6 py-6 text-center text-gray-400 italic">
                    Bahan dari kontainer ini belum terpakai di proses produksi (Stok masih utuh).
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

    </div>

  </div>
</main>

<!-- Modal Input / Edit Timbang Kedatangan -->
<div id="modalTimbangKontainer" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-amber-50/50">
      <div class="flex items-center gap-3">
        <div class="p-2.5 bg-amber-500 text-white rounded-2xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
          </svg>
        </div>
        <div>
          <h3 class="text-lg font-bold text-gray-800">Timbang Kedatangan Kontainer</h3>
          <p class="text-xs text-gray-500 mt-0.5">Catat berat aktual saat kontainer tiba di gudang</p>
        </div>
      </div>
      <button onclick="closeModalTimbang()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formTimbangKontainer" onsubmit="submitFormTimbang(event)" class="p-6 space-y-4">
      <input type="hidden" name="id_kontainer" value="<?= $id_kontainer ?>">

      <!-- Info Banner Kontainer -->
      <div class="p-3 bg-gray-50 border border-gray-200 rounded-2xl text-xs flex items-center justify-between">
        <div>
          <span class="text-gray-500">Kontainer:</span>
          <span class="font-bold text-gray-900 ml-1"><?= htmlspecialchars($kontainer['container_number']) ?> (#<?= htmlspecialchars($kontainer['number'] ?: '-') ?>)</span>
        </div>
        <div>
          <span class="text-gray-500">Berat Kirim:</span>
          <span id="label_modal_berat_kirim" class="font-bold text-gray-900 ml-1"><?= number_format($weight_kirim, 0, ',', '.') ?> kg</span>
        </div>
      </div>

      <!-- Tanggal Timbang -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Timbang Tiba <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal_timbang" id="timbang_tanggal" required
          value="<?= $kontainer['tanggal_timbang'] ?: date('Y-m-d') ?>"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition">
      </div>

      <!-- Berat Setelah Sampai -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Berat Setelah Sampai (Kg) <span class="text-red-500">*</span></label>
        <div class="relative">
          <input type="text" name="berat_sampai" id="timbang_berat_sampai" required inputmode="numeric"
            value="<?= $berat_sampai > 0 ? number_format($berat_sampai, 0, ',', '.') : '' ?>"
            placeholder="0" oninput="formatNumberInput(this); hitungSusutLive();"
            class="w-full pr-12 pl-4 py-2.5 border border-gray-300 rounded-xl text-base font-bold text-gray-800 focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition text-right">
          <span class="absolute right-3.5 top-2.5 text-gray-400 text-sm font-semibold">kg</span>
        </div>
      </div>

      <!-- Live Shrinkage Card -->
      <div id="liveSusutBox" class="p-3.5 bg-amber-50 border border-amber-200 rounded-2xl text-xs space-y-1">
        <div class="flex justify-between items-center">
          <span class="text-amber-800 font-semibold">Penyusutan Perjalanan:</span>
          <span id="liveSusutKg" class="font-bold text-rose-600 text-sm">-0 kg (0.00%)</span>
        </div>
        <div class="flex justify-between items-center text-[11px] text-amber-700">
          <span>Estimasi HPP Baru:</span>
          <span id="liveHppBaru" class="font-bold text-gray-900">Rp <?= number_format($hpp_efektif, 0, ',', '.') ?> / kg</span>
        </div>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Penimbangan (Opsional)</label>
        <textarea name="catatan" id="timbang_catatan" rows="2"
          placeholder="Misal: Ditimbang di Jembatan Timbang Luar, kondisi arang kering..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition"><?= htmlspecialchars($kontainer['catatan_timbang'] ?: '') ?></textarea>
      </div>

      <!-- Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalTimbang()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">Batal</button>
        <button type="submit" id="btnSubmitTimbang" class="px-6 py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-bold text-xs shadow-md shadow-amber-200 transition flex items-center gap-2">
          <span>Simpan Data Timbang</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Form Input / Edit Pengeluaran Kontainer -->
<div id="modalPengeluaranKontainer" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-indigo-50/50">
      <div>
        <h3 id="modalPengeluaranTitle" class="text-lg font-bold text-gray-800">Tambah Biaya Kedatangan</h3>
        <p id="modalPengeluaranSubtitle" class="text-xs text-gray-500 mt-0.5">Biaya bongkar muat, upah buruh, atau biaya kedatangan lainnya</p>
      </div>
      <button onclick="closeModalPengeluaran()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formPengeluaranKontainer" onsubmit="submitFormPengeluaran(event)" class="p-6 space-y-4">
      <input type="hidden" name="id" id="pengeluaran_id" value="">
      <input type="hidden" name="id_kontainer" value="<?= $id_kontainer ?>">

      <!-- Tanggal Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Pengeluaran <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal" id="pengeluaran_tanggal" required
          value="<?= date('Y-m-d') ?>"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition">
      </div>

      <!-- Jenis Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Jenis Pengeluaran <span class="text-red-500">*</span></label>
        <input type="text" name="jenis_pengeluaran" id="pengeluaran_jenis" list="list_jenis_pengeluaran" required
          placeholder="Misal: Biaya Bongkar Muat, Upah Buruh"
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
            placeholder="0" oninput="formatNumberInput(this)"
            class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl text-sm font-bold text-gray-800 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition text-right">
        </div>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Tambahan (Opsional)</label>
        <textarea name="catatan" id="pengeluaran_catatan" rows="2"
          placeholder="Keterangan rincian nota atau buruh..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition"></textarea>
      </div>

      <!-- Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalPengeluaran()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">Batal</button>
        <button type="submit" id="btnSubmitPengeluaran" class="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold text-xs shadow-md shadow-indigo-200 transition flex items-center gap-2">
          <span>Simpan Biaya</span>
        </button>
      </div>
    </form>
  </div>
</div>

<script>
  const BERAT_KIRIM = <?= $weight_kirim ?>;
  const NILAI_AWAL = <?= $nilai_awal ?>;
  const TOTAL_PENGELUARAN_GUDANG = <?= $total_pengeluaran_gudang ?>;

  function formatNumberInput(input) {
    let raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    if (raw === '') {
      input.value = '';
      return;
    }
    const num = parseInt(raw, 10);
    input.value = num.toLocaleString('id-ID');
  }

  function hitungSusutLive() {
    const input = document.getElementById('timbang_berat_sampai');
    const raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    const beratSampai = parseFloat(raw) || 0;

    const susutKg = BERAT_KIRIM - beratSampai;
    const persen = BERAT_KIRIM > 0 ? (susutKg / BERAT_KIRIM) * 100 : 0;

    const effWeight = beratSampai > 0 ? beratSampai : BERAT_KIRIM;
    const totalModal = NILAI_AWAL + TOTAL_PENGELUARAN_GUDANG;
    const hppBaru = effWeight > 0 ? (totalModal / effWeight) : 0;

    const labelSusut = document.getElementById('liveSusutKg');
    if (beratSampai > 0) {
      labelSusut.textContent = `${susutKg.toLocaleString('id-ID')} kg (${persen.toFixed(2)}%)`;
      if (susutKg > 0) {
        labelSusut.className = 'font-bold text-rose-600 text-sm';
      } else {
        labelSusut.className = 'font-bold text-emerald-600 text-sm';
      }
    } else {
      labelSusut.textContent = '-0 kg (0.00%)';
      labelSusut.className = 'font-bold text-gray-500 text-sm';
    }

    document.getElementById('liveHppBaru').textContent = `Rp ${Math.round(hppBaru).toLocaleString('id-ID')} / kg`;
  }

  // Modal Timbang
  function openModalTimbang() {
    document.getElementById('modalTimbangKontainer').classList.remove('hidden');
    hitungSusutLive();
  }

  function closeModalTimbang() {
    document.getElementById('modalTimbangKontainer').classList.add('hidden');
  }

  function submitFormTimbang(e) {
    e.preventDefault();
    const form = document.getElementById('formTimbangKontainer');
    const btn = document.getElementById('btnSubmitTimbang');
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
          alert(res.message || 'Gagal menyimpan data');
        }
      })
      .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Data Timbang</span>';
        alert('Terjadi kesalahan jaringan.');
      });
  }

  // Modal Pengeluaran
  function openModalPengeluaran() {
    const form = document.getElementById('formPengeluaranKontainer');
    form.reset();
    document.getElementById('pengeluaran_id').value = '';
    document.getElementById('modalPengeluaranTitle').textContent = 'Tambah Biaya Kedatangan';
    document.getElementById('btnSubmitPengeluaran').innerHTML = '<span>Simpan Biaya</span>';
    document.getElementById('pengeluaran_tanggal').value = new Date().toISOString().split('T')[0];
    document.getElementById('modalPengeluaranKontainer').classList.remove('hidden');
  }

  function closeModalPengeluaran() {
    document.getElementById('modalPengeluaranKontainer').classList.add('hidden');
  }

  function editPengeluaran(id) {
    fetch(`api-pengeluaran-kontainer.php?action=get_single&id=${id}`)
      .then(r => r.json())
      .then(res => {
        if (res.success && res.data) {
          document.getElementById('pengeluaran_id').value = res.data.id;
          document.getElementById('pengeluaran_tanggal').value = res.data.tanggal;
          document.getElementById('pengeluaran_jenis').value = res.data.jenis_pengeluaran;
          document.getElementById('pengeluaran_nominal').value = Number(res.data.nominal).toLocaleString('id-ID');
          document.getElementById('pengeluaran_catatan').value = res.data.catatan || '';
          document.getElementById('modalPengeluaranTitle').textContent = 'Edit Biaya Kedatangan';
          document.getElementById('btnSubmitPengeluaran').innerHTML = '<span>Update Biaya</span>';
          document.getElementById('modalPengeluaranKontainer').classList.remove('hidden');
        } else {
          alert(res.message || 'Gagal mengambil data');
        }
      });
  }

  function deletePengeluaran(id, nominal, jenis) {
    if (!confirm(`Hapus pengeluaran "${jenis}" sebesar Rp ${Number(nominal).toLocaleString('id-ID')}?`)) {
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
          location.reload();
        } else {
          alert(res.message || 'Gagal menghapus');
        }
      })
      .catch(err => {
        console.error(err);
        alert('Terjadi kesalahan koneksi.');
      });
  }

  function submitFormPengeluaran(e) {
    e.preventDefault();
    const form = document.getElementById('formPengeluaranKontainer');
    const btn = document.getElementById('btnSubmitPengeluaran');
    const formData = new FormData(form);

    btn.disabled = true;
    btn.innerHTML = '<span>Menyimpan...</span>';

    fetch('api-pengeluaran-kontainer.php?action=save', {
        method: 'POST',
        body: formData
      })
      .then(r => r.json())
      .then(res => {
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Biaya</span>';
        if (res.success) {
          location.reload();
        } else {
          alert(res.message || 'Gagal menyimpan');
        }
      })
      .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Biaya</span>';
        alert('Terjadi kesalahan jaringan.');
      });
  }
</script>

<?php include "../partials/footer.php"; ?>