<?php
session_start();
require "../../config.php";
$conn = $conn2;
require "../includes/helpers.php";
require_once __DIR__ . "/_penjualan_helper.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}

// Handle AJAX modal Template Invoice / Port
pj_handle_shared_ajax($conn);

// Ambil stok bahan aktif (sudah otomatis dikurangi penjualan stok_bahan oleh bb_v_stok_bahan)
$stokBahan = pj_get_stok_bahan_list($conn);
$templates = pj_get_templates($conn);

// Ambil seluruh data penjualan + total pembayaran masuk
$sql = "
    SELECT
        p.*,
        b.nama_buyer,
        bm.nama_bahan AS nama_bahan_master,
        bm.satuan AS satuan_bahan,
        COALESCE((SELECT SUM(pp.jumlah) FROM bb_penjualan_pembayaran pp WHERE pp.id_penjualan = p.id), 0) AS sum_cicilan
    FROM bb_penjualan p
    LEFT JOIN bb_buyer b ON p.id_buyer = b.id
    LEFT JOIN bb_bahan_master bm ON p.id_bahan = bm.id
    ORDER BY COALESCE(p.invoice_date, p.tanggal_jual, DATE(p.created_at)) DESC, p.id DESC
";
$res = $conn->query($sql);
$sales = [];
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $sales[] = $row;
    }
}

$activeMenu = "sales";
$activeModule = "Daftar Penjualan";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <!-- Ringkasan Stok Bahan -->
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <h2 class="text-xl font-semibold text-gray-800 flex items-center gap-2">
      <span class="material-symbols-outlined text-yellow-600">inventory_2</span>
      <span>Stok Bahan Siap Jual</span>
    </h2>
    <span class="text-xs text-gray-500 bg-white border border-gray-200 px-3 py-1 rounded-full">
      Catatan: Penjualan dari <strong>Hasil Produksi</strong> dinonaktifkan sementara menunggu pembaruan menu Produksi.
    </span>
  </div>

  <section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4 mb-8">
    <?php foreach ($stokBahan as $sb): ?>
      <div class="bg-gray-800 rounded-xl shadow p-4 text-white flex justify-between items-center">
        <div class="flex items-center space-x-3.5">
          <span class="material-symbols-outlined text-yellow-400 text-3xl">inventory_2</span>
          <div>
            <h3 class="text-sm text-gray-200"><?= htmlspecialchars($sb["nama_bahan"]) ?></h3>
            <p class="text-lg font-bold"><?= format_angka_bersih($sb["stok_tersedia"]) ?> <?= htmlspecialchars($sb["satuan"]) ?></p>
            <p class="text-[11px] text-gray-400">Est. HPP: <?= format_rupiah($sb["hpp_per_unit"]) ?>/<?= htmlspecialchars($sb["satuan"]) ?></p>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </section>

  <!-- Header & Tombol Aksi Utama -->
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <h1 class="text-2xl font-semibold text-gray-900">Penjualan</h1>

    <div class="flex flex-wrap items-center gap-2.5">
      <a href="data-bank.php"
        class="inline-flex items-center gap-1.5 bg-white hover:bg-gray-100 text-gray-800 border border-gray-300 px-4 py-2.5 rounded-xl font-medium text-sm shadow-sm transition">
        <span class="material-symbols-outlined text-base text-blue-600">account_balance</span>
        <span>Data Bank</span>
      </a>

      <button type="button" onclick="openTemplateInvoiceModal()"
        class="inline-flex items-center gap-1.5 bg-white hover:bg-gray-100 text-gray-800 border border-gray-300 px-4 py-2.5 rounded-xl font-medium text-sm shadow-sm transition">
        <span class="material-symbols-outlined text-base text-purple-600">description</span>
        <span>Template Invoice</span>
      </button>

      <!-- Dropdown Tambah Penjualan -->
      <div class="relative" id="addSaleDropdownWrap">
        <button type="button" onclick="toggleAddSaleDropdown(event)"
          class="inline-flex items-center gap-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 px-4 py-2.5 rounded-xl font-semibold text-sm shadow-sm transition">
          <span class="material-symbols-outlined text-base">add</span>
          <span>Tambah Penjualan</span>
          <span class="material-symbols-outlined text-base">expand_more</span>
        </button>
        <div id="addSaleDropdownMenu" class="hidden absolute right-0 mt-2 w-52 bg-white border border-gray-200 rounded-xl shadow-lg py-1.5 z-30">
          <a href="penjualan-lokal.php" class="flex items-center gap-2.5 px-4 py-2.5 text-sm text-gray-700 hover:bg-yellow-50 hover:text-gray-900">
            <span class="material-symbols-outlined text-base text-yellow-600">local_shipping</span>
            <div>
              <div class="font-semibold">Penjualan Lokal</div>
              <div class="text-[11px] text-gray-500">Pengiriman &amp; transaksi domestik</div>
            </div>
          </a>
          <a href="penjualan-export.php" class="flex items-center gap-2.5 px-4 py-2.5 text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-900 border-t border-gray-100">
            <span class="material-symbols-outlined text-base text-indigo-600">public</span>
            <div>
              <div class="font-semibold">Export (Proforma Invoice)</div>
              <div class="text-[11px] text-gray-500">Offering, PI &amp; pelunasan ekspor</div>
            </div>
          </a>
        </div>
      </div>
    </div>
  </div>

  <?php if (isset($_GET['deleted'])): ?>
    <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm">
      Data penjualan berhasil dihapus dan stok bahan telah dikembalikan otomatis.
    </div>
  <?php endif; ?>

  <!-- Filter & Tabel Penjualan -->
  <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
    <div class="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-3 flex-1 min-w-[260px]">
        <div class="relative flex-1 max-w-sm">
          <span class="material-symbols-outlined text-gray-400 text-base absolute left-3 top-2.5">search</span>
          <input id="salesSearchInput" type="text" placeholder="Cari nama buyer, nama barang, atau kode invoice..."
            class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>

        <select id="filterJenisTransaksi" class="border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
          <option value="">Semua Jenis Transaksi</option>
          <option value="lokal">Lokal</option>
          <option value="export">Export</option>
        </select>

        <select id="filterStatusBayar" class="border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
          <option value="">Semua Status</option>
          <option value="lunas">Lunas</option>
          <option value="belum_lunas">Belum Lunas</option>
        </select>
      </div>

      <div class="text-xs text-gray-500" id="salesCountInfo"></div>
    </div>

    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-sm text-gray-700">
        <thead class="bg-gray-100 text-gray-700 text-xs uppercase">
          <tr class="whitespace-nowrap">
            <th class="px-4 py-3 text-left">Kode / ID Invoice</th>
            <th class="px-4 py-3 text-center">Jenis</th>
            <th class="px-4 py-3 text-left">Nama Barang</th>
            <th class="px-4 py-3 text-left">Buyer</th>
            <th class="px-4 py-3 text-left">Tanggal Penjualan</th>
            <th class="px-4 py-3 text-right">Qty</th>
            <th class="px-4 py-3 text-right">Jumlah Transaksi</th>
            <th class="px-4 py-3 text-left">Status</th>
            <th class="px-4 py-3 text-center">Aksi</th>
          </tr>
        </thead>
        <tbody id="salesTableBody" class="divide-y divide-gray-100 bg-white">
          <?php if (empty($sales)): ?>
            <tr>
              <td colspan="9" class="px-4 py-8 text-center text-gray-400">Belum ada data penjualan.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($sales as $row):
              $isExport = (($row['jenis_transaksi'] ?? 'lokal') === 'export');
              $kode = trim((string)($row['no_invoice'] ?? '')) !== '' ? $row['no_invoice'] : ('DRAFT-' . str_pad((string)$row['id'], 4, '0', STR_PAD_LEFT));
              $namaBarang = $row['nama_bahan_master'] ?? '-';
              $buyerName = $row['nama_buyer'] ?? '-';
              $tglRaw = $row['invoice_date'] ?: ($row['tanggal_jual'] ?: ($row['tanggal_pengiriman'] ?: substr((string)$row['created_at'], 0, 10)));
              $tglFmt = $tglRaw ? date('d/m/Y', strtotime($tglRaw)) : '-';

              if ($isExport) {
                  $qtyDisplay = ($row['qty'] !== null)
                      ? format_angka_bersih($row['qty']) . ' ' . ($row['satuan_bahan'] ?: 'Kg')
                      : (($row['net_weight_tons'] !== null) ? format_angka_bersih($row['net_weight_tons']) . ' Tons' : '-');
              } else {
                  $qtyVal = $row['jumlah_tiba'] ?? ($row['jumlah_dikirim'] ?? $row['berat_jual']);
                  $qtyDisplay = ($qtyVal !== null) ? format_angka_bersih($qtyVal) . ' ' . ($row['satuan_bahan'] ?: 'Kg') : '-';
              }

              $currency = $row['mata_uang'] ?: ($isExport ? 'USD' : 'IDR');
              $totalTrx = (float)($row['total_penjualan'] ?? 0);
              $dpAwal = (float)($row['dp_awal'] ?? 0);
              $sumCicilan = (float)($row['sum_cicilan'] ?? 0);
              $totalBayar = $dpAwal + $sumCicilan;
              if (($row['metode_pembayaran'] ?? '') === 'lunas' && $totalTrx > 0 && $totalBayar <= 0.001) {
                  $totalBayar = $totalTrx;
              }
              $sisa = max(0.0, round($totalTrx - $totalBayar, 2));
              $isLunas = (($row['status_bayar'] ?? 'belum_lunas') === 'lunas') || ($totalTrx > 0 && $sisa <= 0.01);
              $statusKey = $isLunas ? 'lunas' : 'belum_lunas';

              $detailHref = ($isExport ? 'penjualan-export.php?id=' : 'penjualan-lokal.php?id=') . (int)$row['id'];
              $tplParam = !empty($row['id_template']) ? ('&template_id=' . (int)$row['id_template']) : '';
              $invoiceHref = ($isExport ? 'cetak-performa-invoice.php?id=' : 'invoice-pdf.php?id=') . (int)$row['id'] . ($isExport ? '&mode=billing' : '') . $tplParam;
              $buktiHref = 'cetak-bukti-pembayaran.php?id=' . (int)$row['id'] . $tplParam;
              $searchBlob = strtolower($kode . ' ' . $namaBarang . ' ' . $buyerName);
            ?>
              <tr class="sale-row hover:bg-gray-50 transition"
                data-jenis="<?= $isExport ? 'export' : 'lokal' ?>"
                data-status="<?= $statusKey ?>"
                data-search="<?= htmlspecialchars($searchBlob) ?>">
                <td class="px-4 py-3 font-mono font-semibold text-gray-900 whitespace-nowrap">
                  <?= htmlspecialchars($kode) ?>
                </td>
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold <?= $isExport ? 'bg-indigo-100 text-indigo-800' : 'bg-yellow-100 text-yellow-800' ?>">
                    <?= $isExport ? 'Export' : 'Lokal' ?>
                  </span>
                </td>
                <td class="px-4 py-3 font-medium text-gray-900">
                  <div><?= htmlspecialchars($namaBarang) ?></div>
                  <?php if (!empty($row['sumber_detail_label'])): ?>
                    <div class="text-[11px] text-indigo-700 font-normal"><?= htmlspecialchars($row['sumber_detail_label']) ?></div>
                  <?php endif; ?>
                  <?php
                    $hppTampil = ($row['hpp_effektif_per_satuan'] !== null && (float)$row['hpp_effektif_per_satuan'] > 0)
                      ? (float)$row['hpp_effektif_per_satuan']
                      : (float)($row['hpp_per_satuan'] ?? 0);
                  ?>
                  <?php if ($hppTampil > 0): ?>
                    <div class="text-[11px] text-gray-500 font-normal">HPP Terbeban: <?= format_rupiah($hppTampil) ?>/<?= htmlspecialchars($row['satuan_bahan'] ?: 'Kg') ?></div>
                  <?php endif; ?>
                  <?php if (!empty($row['total_biaya_lainnya']) && (float)$row['total_biaya_lainnya'] > 0): ?>
                    <div class="text-[11px] text-amber-700 font-normal">Biaya Lainnya: <?= format_rupiah((float)$row['total_biaya_lainnya']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3"><?= htmlspecialchars($buyerName) ?></td>
                <td class="px-4 py-3 whitespace-nowrap"><?= htmlspecialchars($tglFmt) ?></td>
                <td class="px-4 py-3 text-right whitespace-nowrap font-mono"><?= htmlspecialchars($qtyDisplay) ?></td>
                <td class="px-4 py-3 text-right whitespace-nowrap font-mono font-semibold text-gray-900">
                  <div><?= $totalTrx > 0 ? pj_format_money($totalTrx, $currency) : '-' ?></div>
                  <?php if ($row['laba_bersih'] !== null): ?>
                    <?php $lb = (float)$row['laba_bersih']; ?>
                    <div class="text-[11px] font-normal <?= $lb >= 0 ? 'text-emerald-700' : 'text-red-700' ?>">
                      Profit Bersih: <?= ($lb < 0 ? '-' : '') . format_rupiah(abs($lb)) ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 whitespace-nowrap">
                  <?php if ($isLunas): ?>
                    <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800">Lunas</span>
                  <?php else: ?>
                    <span class="inline-block px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800">Belum Lunas</span>
                    <?php if ($totalTrx > 0): ?>
                      <div class="text-[11px] text-amber-700 font-mono mt-0.5">Sisa: <?= pj_format_money($sisa, $currency) ?></div>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <div class="inline-flex items-center gap-1.5">
                    <a href="<?= $detailHref ?>" class="px-2.5 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold transition">Detail</a>
                    <?php if ($totalBayar > 0 || $isLunas): ?>
                      <a href="<?= $buktiHref ?>" target="_blank" class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold transition">Bukti Pembayaran</a>
                    <?php endif; ?>
                    <?php if (!$isLunas): ?>
                      <a href="<?= $invoiceHref ?>" target="_blank" class="px-2.5 py-1.5 bg-gray-800 hover:bg-gray-900 text-yellow-400 rounded-lg text-xs font-semibold transition">Invoice Penagihan</a>
                    <?php endif; ?>
                    <a href="hapus-penjualan.php?id=<?= (int)$row['id'] ?>" class="px-2.5 py-1.5 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-semibold transition">Hapus</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</main>

<?php pj_render_template_modal($templates, 'index.php'); ?>

<script>
  function toggleAddSaleDropdown(e) {
    e.stopPropagation();
    document.getElementById('addSaleDropdownMenu').classList.toggle('hidden');
  }

  document.addEventListener('click', function(e) {
    const wrap = document.getElementById('addSaleDropdownWrap');
    const menu = document.getElementById('addSaleDropdownMenu');
    if (wrap && menu && !wrap.contains(e.target)) {
      menu.classList.add('hidden');
    }
  });

  function applySalesFilters() {
    const q = (document.getElementById('salesSearchInput')?.value || '').trim().toLowerCase();
    const jenis = document.getElementById('filterJenisTransaksi')?.value || '';
    const status = document.getElementById('filterStatusBayar')?.value || '';
    const rows = document.querySelectorAll('#salesTableBody tr.sale-row');
    let visible = 0;

    rows.forEach(tr => {
      const rJenis = tr.dataset.jenis || '';
      const rStatus = tr.dataset.status || '';
      const rSearch = tr.dataset.search || '';
      const match = (!q || rSearch.includes(q))
        && (!jenis || rJenis === jenis)
        && (!status || rStatus === status);
      tr.classList.toggle('hidden', !match);
      if (match) visible++;
    });

    const info = document.getElementById('salesCountInfo');
    if (info) {
      info.textContent = `Menampilkan ${visible} dari ${rows.length} transaksi`;
    }
  }

  let salesDebounceTimer = null;
  document.getElementById('salesSearchInput')?.addEventListener('input', function() {
    clearTimeout(salesDebounceTimer);
    salesDebounceTimer = setTimeout(applySalesFilters, 280);
  });
  document.getElementById('filterJenisTransaksi')?.addEventListener('change', applySalesFilters);
  document.getElementById('filterStatusBayar')?.addEventListener('change', applySalesFilters);
  document.addEventListener('DOMContentLoaded', applySalesFilters);
</script>

<?php include "../partials/footer.php"; ?>
