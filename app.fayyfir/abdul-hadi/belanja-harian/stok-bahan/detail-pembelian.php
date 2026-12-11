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

$id_pembelian = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$id_bahan = isset($_GET['id_bahan']) ? (int)$_GET['id_bahan'] : 0;

if ($id_pembelian <= 0) {
  header("Location: view-detail.php" . ($id_bahan > 0 ? "?id=" . $id_bahan : ""));
  exit();
}

// 1. Ambil detail pembelian
$qPembelian = "
    SELECT 
        pa.*,
        bm.nama_bahan,
        bm.satuan,
        s.nama_supplier,
        s.kontak AS supplier_kontak,
        s.alamat AS supplier_alamat,
        bpt.id AS timbang_id,
        bpt.tanggal_timbang,
        bpt.berat_sampai,
        bpt.susut_kg,
        bpt.catatan AS catatan_timbang,
        bpt.created_at AS timbang_created_at,
        u_tb.name AS penimbang_name,
        COALESCE(pd_agg.terpakai_produksi, 0) AS terpakai_produksi,
        COALESCE(pnd_agg.terpakai_penampungan, 0) AS terpakai_penampungan
    FROM bb_pembelian_awal pa
    LEFT JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
    LEFT JOIN users u_tb ON u_tb.id = bpt.created_by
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
    WHERE pa.id = ?
";
$stmt = $conn->prepare($qPembelian);
$stmt->bind_param("i", $id_pembelian);
$stmt->execute();
$pembelian = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pembelian) {
  echo "Data pembelian tidak ditemukan.";
  exit();
}

if ($id_bahan <= 0) {
  $id_bahan = (int)$pembelian['id_bahan'];
}

// 2. Ambil pengeluaran tambahan kedatangan di gudang (bb_pembelian_pengeluaran)
$qPengeluaran = "
    SELECT p.*, u.name AS creator_name
    FROM bb_pembelian_pengeluaran p
    LEFT JOIN users u ON u.id = p.created_by
    WHERE p.id_pembelian = ?
    ORDER BY p.tanggal DESC, p.id DESC
";
$stmtP = $conn->prepare($qPengeluaran);
$stmtP->bind_param("i", $id_pembelian);
$stmtP->execute();
$pengeluaran_list = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtP->close();

$total_pengeluaran_gudang = 0;
foreach ($pengeluaran_list as $p) {
  $total_pengeluaran_gudang += (float)$p['nominal'];
}

// 3. Ambil riwayat pemakaian ke produksi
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
    WHERE pd.id_pembelian = ?
      AND pd.tahap_ke = 0 
      AND pd.status != 'batal'
    ORDER BY pd.tanggal_proses DESC, pd.id DESC
";
$stmtProd = $conn->prepare($qProd);
$stmtProd->bind_param("i", $id_pembelian);
$stmtProd->execute();
$riwayat_produksi = $stmtProd->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtProd->close();

// 4. Ambil riwayat pemindahan ke stok gabungan (penampungan)
$qGabung = "
    SELECT 
        pnd.id, pnd.berat_masuk, pnd.created_at,
        pn.nama_penampungan
    FROM bb_penampungan_detail pnd
    JOIN bb_penampungan pn ON pn.id = pnd.id_penampungan
    WHERE pnd.id_pembelian = ?
    ORDER BY pnd.created_at DESC
";
$stmtGabung = $conn->prepare($qGabung);
$stmtGabung->bind_param("i", $id_pembelian);
$stmtGabung->execute();
$riwayat_gabung = $stmtGabung->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtGabung->close();

// Kalkulasi Metrik & HPP
$weight_kirim = (float)($pembelian['berat_nota'] ?? $pembelian['berat_awal']);
$sudah_timbang = ($pembelian['berat_sampai'] !== null && (float)$pembelian['berat_sampai'] > 0);
$berat_sampai = $sudah_timbang ? (float)$pembelian['berat_sampai'] : 0;
$effective_weight = $sudah_timbang ? $berat_sampai : $weight_kirim;

$susut_kg = $sudah_timbang ? round($weight_kirim - $berat_sampai, 2) : 0;
$persen_susut = ($weight_kirim > 0 && $sudah_timbang) ? round(($susut_kg / $weight_kirim) * 100, 2) : 0;

$terpakai = (float)$pembelian['terpakai_produksi'] + (float)$pembelian['terpakai_penampungan'];
$sisa_stok = max(0, $effective_weight - $terpakai);

$harga_awal_kg = (float)($pembelian['harga_beli_awal'] ?? $pembelian['harga_per_kg']);
$nilai_awal = $weight_kirim * $harga_awal_kg;
$total_modal = $nilai_awal + $total_pengeluaran_gudang;
$hpp_efektif = ($effective_weight > 0) ? ($total_modal / $effective_weight) : $harga_awal_kg;
$kenaikan_hpp = $hpp_efektif - $harga_awal_kg;

$sumber_tipe = $pembelian['sumber_bahan'] ?? 'supplier';

$activeMenu = "stok-bahan";
$activeModule = "Detail Pembelian Bahan";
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
      Kembali ke Stok Bahan (<?= htmlspecialchars($pembelian['nama_bahan'] ?: 'Bahan') ?>)
    </a>
  </div>

  <!-- Header Banner Pembelian -->
  <div class="bg-gradient-to-r from-slate-900 via-slate-800 to-indigo-950 rounded-3xl shadow-md border border-slate-700/50 p-6 sm:p-8 text-white mb-8">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-6">
      <div class="flex items-start gap-4">
        <div class="p-4 bg-emerald-500/20 rounded-2xl border border-emerald-400/30 text-emerald-300">
          <?php if ($sumber_tipe === 'truk'): ?>
            <span class="text-4xl" role="img" aria-label="Truk">🚛</span>
          <?php else: ?>
            <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
            </svg>
          <?php endif; ?>
        </div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap mb-1.5">
            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white"><?= htmlspecialchars($pembelian['kode_batch']) ?></h1>
            <span class="px-2.5 py-0.5 rounded-lg text-xs font-bold bg-white/20 text-white border border-white/20">
              <?= htmlspecialchars($pembelian['nama_bahan']) ?>
            </span>
            <span class="px-3 py-0.5 rounded-full text-xs font-bold <?= $sumber_tipe === 'truk' ? 'bg-indigo-500/20 text-indigo-300 border border-indigo-400/30' : 'bg-emerald-500/20 text-emerald-300 border border-emerald-400/30' ?>">
              <?= $sumber_tipe === 'truk' ? '🚛 Armada Truk' : '🏪 Supplier' ?>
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
          <p class="text-xs sm:text-sm text-gray-300">
            <?php if ($sumber_tipe === 'truk'): ?>
              No. Plat: <span class="text-white font-medium"><?= htmlspecialchars($pembelian['truk_no_plat'] ?: '-') ?></span>
              &bull; Supir: <span class="text-white font-medium"><?= htmlspecialchars($pembelian['truk_nama_supir'] ?: '-') ?></span>
              &bull; Wilayah: <span class="text-white font-medium"><?= htmlspecialchars($pembelian['truk_wilayah'] ?: '-') ?></span>
              &bull; Tgl Datang: <span class="text-white font-medium"><?= !empty($pembelian['truk_tanggal_kedatangan']) ? date('d/m/Y', strtotime($pembelian['truk_tanggal_kedatangan'])) : '-' ?></span>
            <?php else: ?>
              Supplier: <span class="text-white font-medium"><?= htmlspecialchars($pembelian['nama_supplier'] ?: '-') ?></span>
              &bull; Tgl Beli: <span class="text-white font-medium"><?= !empty($pembelian['tanggal_pembelian']) ? date('d/m/Y', strtotime($pembelian['tanggal_pembelian'])) : '-' ?></span>
            <?php endif; ?>
          </p>
        </div>
      </div>
    </div>
  </div>

  <!-- KPI Cards Metric Grid -->
  <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-4 gap-4 mb-8">
    <!-- Berat Kirim (Asal) -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Berat Kirim (Awal)</div>
      <div class="text-xl sm:text-2xl font-black text-gray-900"><?= number_format($weight_kirim, 0, ',', '.') ?> <span class="text-xs font-normal text-gray-500">kg</span></div>
      <div class="text-[11px] text-gray-400 mt-1">Sesuai nota pembelian</div>
    </div>

    <!-- Berat Sampai (Gudang) -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Berat Setelah Sampai</div>
      <?php if ($sudah_timbang): ?>
        <div class="text-xl sm:text-2xl font-black text-indigo-700"><?= number_format($berat_sampai, 0, ',', '.') ?> <span class="text-xs font-normal text-indigo-500">kg</span></div>
        <div class="text-[11px] text-emerald-600 font-medium mt-1">Ditimbang di gudang</div>
      <?php else: ?>
        <div class="text-lg font-bold text-amber-600">Belum Ditimbang</div>
        <div class="text-[11px] text-gray-400 mt-1">Estimasi pakai berat awal</div>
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
      <div class="text-xs text-gray-500 font-medium mb-1">Harga Beli Awal</div>
      <div class="text-xl sm:text-2xl font-black text-gray-800">Rp <?= number_format($harga_awal_kg, 0, ',', '.') ?></div>
      <div class="text-[11px] text-gray-400 mt-1">Nilai Nota: Rp <?= number_format($nilai_awal, 0, ',', '.') ?></div>
    </div>

    <!-- Pengeluaran Tambahan Gudang -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-purple-100 bg-purple-50/20">
      <div class="text-xs text-purple-700 font-medium mb-1">Biaya Tambahan Gudang</div>
      <div class="text-xl sm:text-2xl font-black text-purple-800">Rp <?= number_format($total_pengeluaran_gudang, 0, ',', '.') ?></div>
      <div class="text-[11px] text-purple-600 mt-1"><?= count($pengeluaran_list) ?> transaksi dicatat</div>
    </div>

    <!-- Total Nilai Modal -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100">
      <div class="text-xs text-gray-500 font-medium mb-1">Total Modal Efektif</div>
      <div class="text-xl sm:text-2xl font-black text-gray-900">Rp <?= number_format($total_modal, 0, ',', '.') ?></div>
      <div class="text-[11px] text-gray-400 mt-1">Nilai Nota + Biaya Tambahan</div>
    </div>

    <!-- HPP Efektif / Kg -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-indigo-200 bg-indigo-50/40">
      <div class="text-xs text-indigo-700 font-bold mb-1">HPP Efektif / Kg</div>
      <div class="text-xl sm:text-2xl font-black text-indigo-900">Rp <?= number_format($hpp_efektif, 0, ',', '.') ?></div>
      <div class="text-[11px] font-semibold <?= $kenaikan_hpp > 0 ? 'text-amber-600' : 'text-gray-400' ?> mt-1">
        <?= $kenaikan_hpp > 0 ? '+Rp ' . number_format($kenaikan_hpp, 0, ',', '.') . '/kg (susut & biaya)' : 'Harga beli tetap' ?>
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
          <?php if ($sudah_timbang): ?>
            <button type="button" onclick="openModalTimbang()" class="text-xs font-bold text-amber-600 hover:text-amber-800 transition">
              Edit
            </button>
          <?php endif; ?>
        </div>

        <div class="p-5 space-y-4 text-xs">
          <?php if ($sudah_timbang): ?>
            <!-- Visual Flow Comparison -->
            <div class="bg-gray-50 p-4 rounded-xl border border-gray-200">
              <div class="flex items-center justify-between mb-3 text-gray-500 font-semibold text-[11px] uppercase tracking-wider">
                <span>Nota (Asal)</span>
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
                <span class="font-bold text-gray-800"><?= !empty($pembelian['tanggal_timbang']) ? date('d/m/Y', strtotime($pembelian['tanggal_timbang'])) : '-' ?></span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Penyusutan Perjalanan:</span>
                <span class="font-bold text-rose-600">-<?= number_format($susut_kg, 0, ',', '.') ?> kg (<?= number_format($persen_susut, 2, ',', '.') ?>%)</span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Petugas Penimbang:</span>
                <span class="font-bold text-gray-800"><?= htmlspecialchars($pembelian['penimbang_name'] ?: 'Admin') ?></span>
              </div>
              <div class="py-2.5 flex justify-between">
                <span class="text-gray-500">Dicatat Pada:</span>
                <span class="text-gray-600"><?= !empty($pembelian['timbang_created_at']) ? date('d/m/Y H:i', strtotime($pembelian['timbang_created_at'])) : '-' ?></span>
              </div>
              <?php if (!empty($pembelian['catatan_timbang'])): ?>
                <div class="py-2.5">
                  <span class="text-gray-500 block mb-1">Catatan Kondisi Barang:</span>
                  <div class="p-3 bg-amber-50/50 rounded-xl text-gray-700 italic border border-amber-100">
                    "<?= htmlspecialchars($pembelian['catatan_timbang']) ?>"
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
              <p class="text-gray-500 text-xs mb-4">Pembelian ini belum dicatat penimbangan ulangnya saat tiba di gudang pabrik.</p>
              <button type="button" onclick="openModalTimbang()" class="w-full py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl font-bold text-xs shadow-sm transition">
                + Input Berat Setelah Sampai
              </button>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Card: Informasi Asal Pembelian -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 space-y-3 text-xs">
        <h4 class="font-bold text-gray-900 border-b border-gray-100 pb-2">Informasi Asal & Transaksi</h4>
        <div class="flex justify-between py-1 border-b border-gray-50">
          <span class="text-gray-500">Sumber</span>
          <span class="font-bold text-gray-900"><?= $sumber_tipe === 'truk' ? 'Armada Truk' : 'Supplier' ?></span>
        </div>
        <?php if ($sumber_tipe === 'truk'): ?>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span class="text-gray-500">No. Plat Polisi</span>
            <span class="font-bold text-indigo-700"><?= htmlspecialchars($pembelian['truk_no_plat'] ?: '-') ?></span>
          </div>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span class="text-gray-500">Nama Supir</span>
            <span class="font-medium text-gray-900"><?= htmlspecialchars($pembelian['truk_nama_supir'] ?: '-') ?></span>
          </div>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span class="text-gray-500">Wilayah Asal</span>
            <span class="font-medium text-gray-900"><?= htmlspecialchars($pembelian['truk_wilayah'] ?: '-') ?></span>
          </div>
        <?php else: ?>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span class="text-gray-500">Nama Supplier</span>
            <span class="font-bold text-emerald-700"><?= htmlspecialchars($pembelian['nama_supplier'] ?: '-') ?></span>
          </div>
          <div class="flex justify-between py-1 border-b border-gray-50">
            <span class="text-gray-500">Kontak</span>
            <span class="font-medium text-gray-900"><?= htmlspecialchars($pembelian['supplier_kontak'] ?: '-') ?></span>
          </div>
        <?php endif; ?>
        <div class="flex justify-between py-1 border-b border-gray-50">
          <span class="text-gray-500">Status Pembayaran</span>
          <span class="font-bold text-emerald-700 uppercase"><?= htmlspecialchars($pembelian['status_pembayaran'] ?: 'lunas') ?></span>
        </div>
      </div>

    </div>

    <!-- Right Column: Pengeluaran Lain & Riwayat Pemakaian (Span 2) -->
    <div class="lg:col-span-2 space-y-8">

      <!-- Card: Rincian Pengeluaran Tambahan Kedatangan -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="p-5 bg-gradient-to-r from-purple-500/10 via-purple-500/5 to-transparent border-b border-purple-100 flex items-center justify-between flex-wrap gap-3">
          <div class="flex items-center gap-2">
            <div class="p-2 bg-purple-600 text-white rounded-xl">
              <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
              </svg>
            </div>
            <div>
              <h3 class="font-bold text-gray-900 text-sm">Rincian Pengeluaran Tambahan Kedatangan</h3>
              <p class="text-[11px] text-gray-500">Biaya bongkar muat, kuli, timbang, atau pengeluaran gudang lainnya</p>
            </div>
          </div>
          <button type="button" onclick="openModalPengeluaran()"
            class="px-3.5 py-1.5 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-xs font-bold transition shadow-sm flex items-center gap-1.5">
            <span>+ Tambah Biaya</span>
          </button>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-xs text-left">
            <thead class="bg-gray-50 text-gray-600 font-semibold border-b border-gray-100">
              <tr>
                <th class="px-5 py-3">Tanggal</th>
                <th class="px-5 py-3">Jenis Pengeluaran</th>
                <th class="px-5 py-3 text-right">Nominal</th>
                <th class="px-5 py-3">Dicatat Oleh</th>
                <th class="px-5 py-3">Catatan</th>
                <th class="px-5 py-3 text-center">Aksi</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <?php if (!empty($pengeluaran_list)): ?>
                <?php foreach ($pengeluaran_list as $rowP): ?>
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-5 py-3 text-gray-600 whitespace-nowrap"><?= date('d/m/Y', strtotime($rowP['tanggal'])) ?></td>
                    <td class="px-5 py-3 font-bold text-gray-900"><?= htmlspecialchars($rowP['jenis_pengeluaran']) ?></td>
                    <td class="px-5 py-3 text-right font-black text-purple-700 whitespace-nowrap">Rp <?= number_format($rowP['nominal'], 0, ',', '.') ?></td>
                    <td class="px-5 py-3 text-gray-500"><?= htmlspecialchars($rowP['creator_name'] ?: '-') ?></td>
                    <td class="px-5 py-3 text-gray-500 max-w-xs truncate" title="<?= htmlspecialchars($rowP['catatan'] ?: '') ?>"><?= htmlspecialchars($rowP['catatan'] ?: '-') ?></td>
                    <td class="px-5 py-3 text-center whitespace-nowrap">
                      <div class="inline-flex items-center gap-1">
                        <button type="button" onclick="editPengeluaran(<?= (int)$rowP['id'] ?>)" class="p-1 text-yellow-600 hover:text-yellow-800" title="Edit Biaya">
                          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                          </svg>
                        </button>
                        <button type="button" onclick="deletePengeluaran(<?= (int)$rowP['id'] ?>)" class="p-1 text-red-500 hover:text-red-700" title="Hapus Biaya">
                          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                          </svg>
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <tr class="bg-purple-50/50 font-bold">
                  <td colspan="2" class="px-5 py-3 text-purple-900 text-right">TOTAL BIAYA TAMBAHAN:</td>
                  <td class="px-5 py-3 text-right text-purple-900 font-black">Rp <?= number_format($total_pengeluaran_gudang, 0, ',', '.') ?></td>
                  <td colspan="3"></td>
                </tr>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="px-5 py-8 text-center text-gray-400 italic">Belum ada pengeluaran tambahan kedatangan yang dicatat.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Card: Riwayat Pemakaian ke Produksi -->
      <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="p-5 bg-gradient-to-r from-emerald-500/10 via-emerald-500/5 to-transparent border-b border-emerald-100 flex items-center justify-between">
          <div class="flex items-center gap-2">
            <div class="p-2 bg-emerald-600 text-white rounded-xl">
              <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z" />
              </svg>
            </div>
            <div>
              <h3 class="font-bold text-gray-900 text-sm">Riwayat Pemakaian ke Produksi</h3>
              <p class="text-[11px] text-gray-500">Daftar batch produksi harian yang menggunakan bahan ini</p>
            </div>
          </div>
          <span class="text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-3 py-1 rounded-xl">
            Total Terpakai: <?= number_format($pembelian['terpakai_produksi'], 0, ',', '.') ?> kg
          </span>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-xs text-left">
            <thead class="bg-gray-50 text-gray-600 font-semibold border-b border-gray-100">
              <tr>
                <th class="px-5 py-3">Tanggal</th>
                <th class="px-5 py-3">Kode Produksi</th>
                <th class="px-5 py-3">Tahap Proses</th>
                <th class="px-5 py-3 text-right">Berat Masuk</th>
                <th class="px-5 py-3">Metode</th>
                <th class="px-5 py-3">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <?php if (!empty($riwayat_produksi)): ?>
                <?php foreach ($riwayat_produksi as $rp): ?>
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-5 py-3 text-gray-600 whitespace-nowrap"><?= date('d/m/Y', strtotime($rp['tanggal_proses'])) ?></td>
                    <td class="px-5 py-3 font-bold text-indigo-700">
                      <a href="../proses-produksi/kelola-sub-batch.php?kode=<?= urlencode($rp['kode_produksi']) ?>" class="hover:underline flex items-center gap-1">
                        <span><?= htmlspecialchars($rp['kode_produksi']) ?></span>
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3 text-indigo-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                        </svg>
                      </a>
                    </td>
                    <td class="px-5 py-3 font-semibold text-gray-800"><?= htmlspecialchars($rp['nama_tahap']) ?></td>
                    <td class="px-5 py-3 text-right font-black text-amber-600 whitespace-nowrap">
                      <?php if (($rp['metode_produksi'] ?? '') === 'belum_tertimbang' && empty($rp['berat_masuk'])): ?>
                        <span class="text-gray-400 italic font-medium">Belum Ditimbang</span>
                      <?php else: ?>
                        <?= number_format($rp['berat_masuk'], 0, ',', '.') ?> kg
                      <?php endif; ?>
                    </td>
                    <td class="px-5 py-3 text-gray-500">
                      <span class="px-2 py-0.5 rounded text-[10px] font-semibold <?= ($rp['metode_produksi'] ?? '') === 'belum_tertimbang' ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700' ?>">
                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $rp['metode_produksi'] ?? 'tertimbang'))) ?>
                      </span>
                    </td>
                    <td class="px-5 py-3">
                      <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= ($rp['status_batch'] ?? '') === 'berjalan' ? 'bg-indigo-50 text-indigo-700' : 'bg-gray-100 text-gray-600' ?>">
                        <?= htmlspecialchars(strtoupper($rp['status_batch'] ?? $rp['status'])) ?>
                      </span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr>
                  <td colspan="6" class="px-5 py-8 text-center text-gray-400 italic">Belum ada bahan dari pembelian ini yang digunakan dalam proses produksi.</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Card: Riwayat Pemindahan ke Penampungan (Stok Gabungan) -->
      <?php if (!empty($riwayat_gabung)): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
          <div class="p-5 bg-gradient-to-r from-teal-500/10 via-teal-500/5 to-transparent border-b border-teal-100 flex items-center justify-between">
            <div class="flex items-center gap-2">
              <div class="p-2 bg-teal-600 text-white rounded-xl">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                </svg>
              </div>
              <div>
                <h3 class="font-bold text-gray-900 text-sm">Riwayat Pemindahan ke Stok Gabungan</h3>
                <p class="text-[11px] text-gray-500">Dipindahkan ke penampungan campuran</p>
              </div>
            </div>
            <span class="text-xs font-bold text-teal-700 bg-teal-50 border border-teal-200 px-3 py-1 rounded-xl">
              Total Dipindah: <?= number_format($pembelian['terpakai_penampungan'], 0, ',', '.') ?> kg
            </span>
          </div>

          <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
              <thead class="bg-gray-50 text-gray-600 font-semibold border-b border-gray-100">
                <tr>
                  <th class="px-5 py-3">Tanggal</th>
                  <th class="px-5 py-3">Nama Penampungan</th>
                  <th class="px-5 py-3 text-right">Berat Dipindahkan</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <?php foreach ($riwayat_gabung as $rg): ?>
                  <tr class="hover:bg-gray-50 transition">
                    <td class="px-5 py-3 text-gray-600"><?= date('d/m/Y H:i', strtotime($rg['created_at'])) ?></td>
                    <td class="px-5 py-3 font-bold text-teal-800"><?= htmlspecialchars($rg['nama_penampungan']) ?></td>
                    <td class="px-5 py-3 text-right font-black text-teal-700"><?= number_format($rg['berat_masuk'], 0, ',', '.') ?> kg</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

    </div>
  </div>
</main>

<!-- Modal Input / Edit Timbang Kedatangan -->
<div id="modalTimbangKedatangan" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-amber-50/60">
      <div class="flex items-center gap-3">
        <div class="p-2.5 bg-amber-500 text-white rounded-2xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
          </svg>
        </div>
        <div>
          <h3 class="text-lg font-bold text-gray-800">Timbang Kedatangan Pembelian</h3>
          <p class="text-xs text-gray-500 mt-0.5">Catat berat aktual muatan saat tiba di gudang</p>
        </div>
      </div>
      <button onclick="closeModalTimbang()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formTimbangKedatangan" onsubmit="submitFormTimbang(event)" class="p-6 space-y-4">
      <input type="hidden" name="id_pembelian" id="timbang_id_pembelian" value="<?= $id_pembelian ?>">
      <input type="hidden" id="timbang_berat_kirim_val" value="<?= $weight_kirim ?>">

      <!-- Info Banner -->
      <div class="p-3 bg-gray-50 border border-gray-200 rounded-2xl text-xs flex items-center justify-between">
        <div>
          <span class="text-gray-500">Kode Batch:</span>
          <span class="font-bold text-gray-900 ml-1"><?= htmlspecialchars($pembelian['kode_batch']) ?></span>
        </div>
        <div>
          <span class="text-gray-500">Berat Kirim:</span>
          <span class="font-bold text-gray-900 ml-1"><?= number_format($weight_kirim, 0, ',', '.') ?> kg</span>
        </div>
      </div>

      <!-- Tanggal Timbang -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Timbang Tiba <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal_timbang" id="timbang_tanggal" required
          value="<?= !empty($pembelian['tanggal_timbang']) ? $pembelian['tanggal_timbang'] : date('Y-m-d') ?>"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition">
      </div>

      <!-- Berat Setelah Sampai -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Berat Setelah Sampai (Kg) <span class="text-red-500">*</span></label>
        <div class="relative">
          <input type="text" name="berat_sampai" id="timbang_berat_sampai" required inputmode="numeric"
            value="<?= $sudah_timbang ? number_format($berat_sampai, 0, ',', '.') : '' ?>"
            placeholder="0" oninput="formatNominalInput(this); hitungSusutLive();"
            class="w-full pr-12 pl-4 py-2.5 border border-gray-300 rounded-xl text-base font-bold text-gray-800 focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition text-right">
          <span class="absolute right-3.5 top-2.5 text-gray-400 text-sm font-semibold">kg</span>
        </div>
      </div>

      <!-- Live Shrinkage Display -->
      <div class="p-3 bg-amber-50/70 border border-amber-200 rounded-2xl text-xs flex justify-between items-center">
        <span class="text-amber-800 font-semibold">Penyusutan Perjalanan:</span>
        <span id="timbang_live_susut" class="font-bold text-gray-400 text-sm">-0 kg (0.00%)</span>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Penimbangan (Opsional)</label>
        <textarea name="catatan" id="timbang_catatan" rows="2"
          placeholder="Keterangan penimbangan jembatan timbang, kondisi muatan, dll..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-amber-500 focus:border-amber-500 outline-none transition"><?= htmlspecialchars($pembelian['catatan_timbang'] ?? '') ?></textarea>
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

<!-- Modal Form Input/Edit Pengeluaran Pembelian -->
<div id="modalPengeluaranPembelian" class="hidden fixed inset-0 bg-black/60 z-[70] flex items-center justify-center p-4">
  <div class="bg-white rounded-3xl shadow-2xl w-full max-w-lg overflow-hidden animate-in fade-in zoom-in duration-200">
    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-gray-50/70">
      <div>
        <h3 id="modalPengeluaranTitle" class="text-lg font-bold text-gray-800">Tambah Biaya Tambahan</h3>
        <p id="modalPengeluaranSubtitle" class="text-xs text-gray-500 mt-0.5">Biaya tambahan kedatangan / bongkar muat pembelian</p>
      </div>
      <button onclick="closeModalPengeluaran()" class="p-2 hover:bg-gray-200 rounded-full transition text-gray-500">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form id="formPengeluaranPembelian" onsubmit="submitFormPengeluaran(event)" class="p-6 space-y-4">
      <input type="hidden" name="id" id="pengeluaran_id" value="">
      <input type="hidden" name="id_pembelian" id="pengeluaran_id_pembelian" value="<?= $id_pembelian ?>">

      <!-- Tanggal Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Tanggal Pengeluaran <span class="text-red-500">*</span></label>
        <input type="date" name="tanggal" id="pengeluaran_tanggal" required
          value="<?= date('Y-m-d') ?>"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition">
      </div>

      <!-- Jenis Pengeluaran -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Jenis Pengeluaran <span class="text-red-500">*</span></label>
        <input type="text" name="jenis_pengeluaran" id="pengeluaran_jenis" list="list_jenis_pengeluaran" required
          placeholder="Misal: Biaya Bongkar Muat, Upah Kuli, Biaya Timbang Lokal"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition">
        <datalist id="list_jenis_pengeluaran">
          <option value="Biaya Bongkar Muat"></option>
          <option value="Upah Buruh / Kuli Bongkar"></option>
          <option value="Biaya Timbang Lokal / Jembatan Timbang"></option>
          <option value="Biaya Kebersihan & Penitipan"></option>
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
            class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl text-sm font-bold text-gray-800 focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition text-right">
        </div>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Tambahan (Opsional)</label>
        <textarea name="catatan" id="pengeluaran_catatan" rows="2"
          placeholder="Keterangan rincian nota atau nama penerima..."
          class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-purple-500 focus:border-purple-500 outline-none transition"></textarea>
      </div>

      <!-- Buttons -->
      <div class="flex justify-end gap-3 pt-4 border-t border-gray-100">
        <button type="button" onclick="closeModalPengeluaran()" class="px-5 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-bold text-xs hover:bg-gray-200 transition">Batal</button>
        <button type="submit" id="btnSubmitPengeluaran" class="px-6 py-2.5 bg-purple-600 hover:bg-purple-700 text-white rounded-xl font-bold text-xs shadow-md shadow-purple-200 transition flex items-center gap-2">
          <span>Simpan Biaya</span>
        </button>
      </div>
    </form>
  </div>
</div>

<script>
  function formatNominalInput(input) {
    let raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    if (raw === '') {
      input.value = '';
      return;
    }
    const num = parseInt(raw, 10);
    input.value = num.toLocaleString('id-ID');
  }

  function openModalTimbang() {
    hitungSusutLive();
    document.getElementById('modalTimbangKedatangan').classList.remove('hidden');
  }

  function closeModalTimbang() {
    document.getElementById('modalTimbangKedatangan').classList.add('hidden');
  }

  function hitungSusutLive() {
    const beratKirim = parseFloat(document.getElementById('timbang_berat_kirim_val').value) || 0;
    const input = document.getElementById('timbang_berat_sampai');
    const raw = input.value.replace(/\./g, '').replace(/[^0-9]/g, '');
    const beratSampai = parseFloat(raw) || 0;

    const susutKg = beratKirim - beratSampai;
    const persen = beratKirim > 0 ? (susutKg / beratKirim) * 100 : 0;

    const elSusut = document.getElementById('timbang_live_susut');
    if (beratSampai > 0) {
      elSusut.textContent = `${susutKg.toLocaleString('id-ID')} kg (${persen.toFixed(2)}%)`;
      elSusut.className = susutKg > 0 ? 'font-bold text-rose-600 text-sm' : 'font-bold text-emerald-600 text-sm';
    } else {
      elSusut.textContent = '-0 kg (0.00%)';
      elSusut.className = 'font-bold text-gray-400 text-sm';
    }
  }

  function submitFormTimbang(e) {
    e.preventDefault();
    const form = document.getElementById('formTimbangKedatangan');
    const btn = document.getElementById('btnSubmitTimbang');
    const formData = new FormData(form);

    btn.disabled = true;
    btn.innerHTML = '<span>Menyimpan...</span>';

    fetch('api-pengeluaran-pembelian.php?action=save_timbang', {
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

  function openModalPengeluaran() {
    const form = document.getElementById('formPengeluaranPembelian');
    form.reset();
    document.getElementById('pengeluaran_id').value = '';
    document.getElementById('pengeluaran_tanggal').value = new Date().toISOString().split('T')[0];
    document.getElementById('modalPengeluaranTitle').textContent = 'Tambah Biaya Tambahan';
    document.getElementById('modalPengeluaranSubtitle').textContent = 'Biaya tambahan kedatangan / bongkar muat pembelian';
    document.getElementById('btnSubmitPengeluaran').innerHTML = '<span>Simpan Biaya</span>';
    document.getElementById('modalPengeluaranPembelian').classList.remove('hidden');
  }

  function closeModalPengeluaran() {
    document.getElementById('modalPengeluaranPembelian').classList.add('hidden');
  }

  function editPengeluaran(id) {
    fetch(`api-pengeluaran-pembelian.php?action=get_single&id=${id}`)
      .then(r => r.json())
      .then(res => {
        if (res.success && res.data) {
          document.getElementById('pengeluaran_id').value = res.data.id;
          document.getElementById('pengeluaran_tanggal').value = res.data.tanggal;
          document.getElementById('pengeluaran_jenis').value = res.data.jenis_pengeluaran;
          document.getElementById('pengeluaran_nominal').value = Number(res.data.nominal || 0).toLocaleString('id-ID');
          document.getElementById('pengeluaran_catatan').value = res.data.catatan || '';

          document.getElementById('modalPengeluaranTitle').textContent = 'Edit Biaya Tambahan';
          document.getElementById('modalPengeluaranSubtitle').textContent = 'Perbarui data rincian pengeluaran kedatangan';
          document.getElementById('btnSubmitPengeluaran').innerHTML = '<span>Update Biaya</span>';
          document.getElementById('modalPengeluaranPembelian').classList.remove('hidden');
        } else {
          alert(res.message || 'Gagal mengambil data');
        }
      });
  }

  function deletePengeluaran(id) {
    if (!confirm('Apakah Anda yakin ingin menghapus biaya pengeluaran ini?')) return;

    const fd = new FormData();
    fd.append('id', id);

    fetch('api-pengeluaran-pembelian.php?action=delete', {
        method: 'POST',
        body: fd
      })
      .then(r => r.json())
      .then(res => {
        if (res.success) {
          location.reload();
        } else {
          alert(res.message || 'Gagal menghapus pengeluaran.');
        }
      })
      .catch(err => {
        console.error(err);
        alert('Terjadi kesalahan jaringan.');
      });
  }

  function submitFormPengeluaran(e) {
    e.preventDefault();
    const form = document.getElementById('formPengeluaranPembelian');
    const btn = document.getElementById('btnSubmitPengeluaran');
    const formData = new FormData(form);

    btn.disabled = true;
    btn.innerHTML = '<span>Menyimpan...</span>';

    fetch('api-pengeluaran-pembelian.php?action=save', {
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
          alert(res.message || 'Gagal menyimpan biaya.');
        }
      })
      .catch(err => {
        console.error(err);
        btn.disabled = false;
        btn.innerHTML = '<span>Simpan Biaya</span>';
        alert('Terjadi kesalahan jaringan.');
      });
  }

  document.addEventListener("DOMContentLoaded", function() {
    hitungSusutLive();
  });
</script>

<?php include "../partials/footer.php"; ?>