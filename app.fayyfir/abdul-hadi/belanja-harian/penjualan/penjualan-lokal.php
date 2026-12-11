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

pj_handle_shared_ajax($conn);

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$selfUrl = $id > 0 ? ("penjualan-lokal.php?id=" . $id) : "penjualan-lokal.php";

if ($id > 0) {
  pj_handle_pelunasan_post($conn, $id, "penjualan-lokal.php?id=" . $id);
}

$stokBahan = pj_get_stok_bahan_list($conn);
$sumberByBahan = pj_get_stok_sumber_by_bahan($conn, $id);
$buyers = pj_get_buyers($conn);
$templates = pj_get_templates($conn);

$bahanMap = [];
foreach ($stokBahan as $sb) {
  $bahanMap[$sb['id_bahan']] = $sb;
}

// Generate auto invoice ID untuk penjualan lokal baru
$tglCode = date('Ymd');
$qInv = $conn->query("SELECT no_invoice FROM bb_penjualan WHERE no_invoice LIKE 'INV-$tglCode-%' ORDER BY no_invoice DESC LIMIT 1");
if ($qInv && ($rInv = $qInv->fetch_assoc())) {
  $lastNum = (int)substr((string)$rInv['no_invoice'], -3);
  $autoInv = "INV-" . $tglCode . "-" . str_pad((string)($lastNum + 1), 3, "0", STR_PAD_LEFT);
} else {
  $autoInv = "INV-" . $tglCode . "-001";
}

$errors = [];
$sale = [
  'id' => 0,
  'jenis_transaksi' => 'lokal',
  'no_invoice' => $autoInv,
  'id_buyer' => null,
  'sumber_barang' => 'stok_bahan',
  'id_bahan' => null,
  'sumber_detail_tipe' => null,
  'sumber_detail_id_pembelian' => null,
  'sumber_detail_id_kontainer' => null,
  'sumber_detail_id_penampungan' => null,
  'sumber_detail_id_truk' => null,
  'sumber_detail_label' => null,
  'id_template' => null,
  'jumlah_dikirim' => null,
  'jumlah_tiba' => null,
  'harga_jual_per_kg' => null,
  'hpp_per_satuan' => null,
  'hpp_effektif_per_satuan' => null,
  'total_hpp_beban' => null,
  'total_penjualan' => null,
  'total_biaya_lainnya' => 0.0,
  'laba_bersih' => null,
  'mata_uang' => 'IDR',
  'metode_pembayaran' => 'dp_cicilan',
  'dp_awal' => null,
  'status_bayar' => 'belum_lunas',
  'tanggal_pengiriman' => date('Y-m-d'),
  'tanggal_tiba' => null,
  'keterangan' => '',
];

if ($id > 0) {
  $st = $conn->prepare("SELECT * FROM bb_penjualan WHERE id = ? LIMIT 1");
  $st->bind_param("i", $id);
  $st->execute();
  $row = $st->get_result()->fetch_assoc();
  $st->close();
  if (!$row) {
    die("Data penjualan lokal tidak ditemukan.");
  }
  if ($row['jumlah_dikirim'] === null && $row['berat_jual'] !== null) {
    $row['jumlah_dikirim'] = $row['berat_jual'];
  }
  if ($row['tanggal_pengiriman'] === null && $row['tanggal_jual'] !== null) {
    $row['tanggal_pengiriman'] = $row['tanggal_jual'];
  }
  $sale = array_merge($sale, $row);
}

$selectedSumberKey = pj_existing_sumber_key($sale);
$expenses = ($id > 0) ? pj_get_pengeluaran_by_penjualan($conn, $id) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['save_lokal_sale'] ?? '') === '1') {
  $noInvoice = pj_norm_str($_POST['no_invoice'] ?? '');
  $idBuyer = pj_norm_int($_POST['id_buyer'] ?? '');
  $sumberBarang = 'stok_bahan'; // Hasil produksi dinonaktifkan sementara
  $idBahan = pj_norm_int($_POST['id_bahan'] ?? '');
  $idTemplate = pj_norm_int($_POST['id_template'] ?? '');
  $jumlahDikirim = pj_norm_num($_POST['jumlah_dikirim'] ?? '');
  $jumlahTiba = pj_norm_num($_POST['jumlah_tiba'] ?? '');
  $hargaSatuan = pj_norm_num($_POST['harga_jual_per_kg'] ?? '');
  $tglKirim = pj_norm_str($_POST['tanggal_pengiriman'] ?? '');
  $tglTiba = pj_norm_str($_POST['tanggal_tiba'] ?? '');
  $notes = pj_norm_str($_POST['keterangan'] ?? '');
  $metodePembayaran = ($_POST['metode_pembayaran'] ?? 'dp_cicilan') === 'lunas' ? 'lunas' : 'dp_cicilan';
  $dpAwal = ($metodePembayaran === 'dp_cicilan') ? (pj_norm_num($_POST['dp_awal'] ?? '') ?? 0.0) : 0.0;

  $expParsed = pj_extract_pengeluaran_post($_POST);
  $expenses = array_map(fn($it) => [
    'deskripsi_exp' => $it['deskripsi'],
    'biaya_exp' => $it['biaya'],
    'tanggal_exp' => $it['tanggal'],
    'catatan_exp' => $it['catatan'],
  ], $expParsed['items']);
  $totalBiayaLainnya = $expParsed['total'];

  $resolvedSumber = pj_resolve_sumber_detail($_POST, $bahanMap, $sumberByBahan, $idBahan);
  $selectedSumberKey = $resolvedSumber['key'] ?: 'umum';

  // Qty acuan total: jumlah tiba jika terisi > 0, selain itu jumlah dikirim
  $qtyForTotal = ($jumlahTiba !== null && $jumlahTiba > 0) ? $jumlahTiba : ($jumlahDikirim ?? 0.0);
  $hppSatuan = $resolvedSumber['hpp_per_satuan'];

  if ($qtyForTotal > 0 && $hargaSatuan !== null && $hargaSatuan > 0) {
    $totalPenjualan = round($qtyForTotal * $hargaSatuan, 2);
  } else {
    $totalPenjualan = pj_norm_num($_POST['total_penjualan'] ?? '');
  }

  // Hitung pembebanan biaya lainnya ke HPP (Jumlah Dikirim -> Jumlah Tiba jika sudah terisi) & Profit Bersih
  $calc = pj_compute_hpp_and_profit($jumlahDikirim, $jumlahTiba, $hppSatuan, $totalBiayaLainnya, $totalPenjualan, 'IDR', null);
  $hppEffektif = $calc['hpp_effektif'];
  $totalHppBeban = $calc['total_hpp_beban'];
  $labaBersih = $calc['profit_bersih'];

  // Simpan bertahap jika minimal 1 field bisnis terisi
  $hasAnyInput = ($totalBiayaLainnya > 0 || !empty($expParsed['items']));
  foreach ([$idBuyer, $idBahan, $jumlahDikirim, $jumlahTiba, $hargaSatuan, $tglTiba, $notes, $dpAwal] as $fv) {
    if ($fv !== null && $fv !== '' && $fv !== 0 && $fv !== 0.0) {
      $hasAnyInput = true;
      break;
    }
  }
  if (!$hasAnyInput && $noInvoice !== null && $noInvoice !== $autoInv) {
    $hasAnyInput = true;
  }

  if (!$hasAnyInput && $id === 0) {
    $errors[] = "Belum ada data transaksi lokal yang diisi. Isi minimal buyer, barang, jumlah, atau catatan untuk menyimpan batch.";
  }

  // Validasi stok bahan & sumber detail cukup
  if (empty($errors) && $idBahan && $jumlahDikirim !== null && $jumlahDikirim > 0 && isset($bahanMap[$idBahan])) {
    if ($resolvedSumber['sisa_stok'] !== null && $resolvedSumber['tipe'] !== 'umum') {
      $maxSumber = (float)$resolvedSumber['sisa_stok'];
      if ($jumlahDikirim > ($maxSumber + 0.001)) {
        $errors[] = "Jumlah dikirim (" . format_angka_bersih($jumlahDikirim) . ") melebihi sisa stok sumber \"" . $resolvedSumber['label'] . "\" (" . format_angka_bersih($maxSumber) . " " . $bahanMap[$idBahan]['satuan'] . ").";
      }
    } else {
      $stokTersedia = (float)$bahanMap[$idBahan]['stok_tersedia'];
      if ($id > 0 && (int)($sale['id_bahan'] ?? 0) === $idBahan) {
        $stokTersedia += (float)($sale['jumlah_dikirim'] ?? ($sale['berat_jual'] ?? 0));
      }
      if ($jumlahDikirim > ($stokTersedia + 0.001)) {
        $errors[] = "Jumlah dikirim (" . format_angka_bersih($jumlahDikirim) . ") melebihi stok tersedia (" . format_angka_bersih($stokTersedia) . " " . $bahanMap[$idBahan]['satuan'] . ").";
      }
    }
  }

  if (empty($errors)) {
    $beratJualCol = $qtyForTotal > 0 ? $qtyForTotal : $jumlahDikirim;
    $tglJualCol = $tglKirim ?: date('Y-m-d');
    $statusBayar = ($metodePembayaran === 'lunas') ? 'lunas' : 'belum_lunas';

    if ($id > 0) {
      $sqlUpd = "
                UPDATE bb_penjualan SET
                    jenis_transaksi = 'lokal',
                    no_invoice = ?,
                    tanggal_jual = ?,
                    id_buyer = ?,
                    sumber_barang = ?,
                    id_bahan = ?,
                    sumber_detail_tipe = ?,
                    sumber_detail_id_pembelian = ?,
                    sumber_detail_id_kontainer = ?,
                    sumber_detail_id_penampungan = ?,
                    sumber_detail_id_truk = ?,
                    sumber_detail_label = ?,
                    id_template = ?,
                    berat_jual = ?,
                    jumlah_dikirim = ?,
                    jumlah_tiba = ?,
                    mata_uang = 'IDR',
                    harga_jual_per_kg = ?,
                    hpp_per_satuan = ?,
                    hpp_effektif_per_satuan = ?,
                    total_hpp_beban = ?,
                    total_penjualan = ?,
                    total_biaya_lainnya = ?,
                    laba_bersih = ?,
                    metode_pembayaran = ?,
                    dp_awal = ?,
                    status_bayar = ?,
                    tanggal_pengiriman = ?,
                    tanggal_tiba = ?,
                    keterangan = ?
                WHERE id = ?
            ";
      $st = $conn->prepare($sqlUpd);
      if ($st) {
        $st->bind_param(
          "ssisisiiiisiddddddddddsdssssi",
        $noInvoice,
        $tglJualCol,
        $idBuyer,
        $sumberBarang,
        $idBahan,
        $resolvedSumber['tipe'],
        $resolvedSumber['id_pembelian'],
        $resolvedSumber['id_kontainer'],
        $resolvedSumber['id_penampungan'],
        $resolvedSumber['id_truk'],
        $resolvedSumber['label'],
        $idTemplate,
        $beratJualCol,
        $jumlahDikirim,
        $jumlahTiba,
        $hargaSatuan,
        $hppSatuan,
        $hppEffektif,
        $totalHppBeban,
        $totalPenjualan,
        $totalBiayaLainnya,
        $labaBersih,
        $metodePembayaran,
        $dpAwal,
        $statusBayar,
        $tglKirim,
        $tglTiba,
        $notes,
        $id
      );
      }
      if ($st && $st->execute()) {
        $st->close();
        pj_save_pengeluaran($conn, $id, $expParsed['items']);
        pj_sync_status_bayar($conn, $id);
        header("Location: penjualan-lokal.php?id=" . $id . "&saved=1");
        exit();
      }
      $errors[] = "Gagal memperbarui data penjualan lokal: " . ($st ? ($st->error ?: $conn->error) : $conn->error);
      if ($st) $st->close();
    } else {
      $sqlIns = "
                INSERT INTO bb_penjualan (
                    jenis_transaksi, no_invoice, tanggal_jual,
                    id_buyer, sumber_barang, id_bahan,
                    sumber_detail_tipe, sumber_detail_id_pembelian, sumber_detail_id_kontainer,
                    sumber_detail_id_penampungan, sumber_detail_id_truk, sumber_detail_label,
                    id_template,
                    berat_jual, jumlah_dikirim, jumlah_tiba, mata_uang,
                    harga_jual_per_kg, hpp_per_satuan, hpp_effektif_per_satuan, total_hpp_beban, total_penjualan, total_biaya_lainnya, laba_bersih,
                    metode_pembayaran, dp_awal, status_bayar,
                    tanggal_pengiriman, tanggal_tiba, keterangan
                ) VALUES (
                    'lokal', ?, ?,
                    ?, ?, ?,
                    ?, ?, ?, ?, ?, ?,
                    ?,
                    ?, ?, ?, 'IDR',
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?
                )
            ";
      $st = $conn->prepare($sqlIns);
      if ($st) {
        $st->bind_param(
          "ssisisiiiisiddddddddddsdssss",
        $noInvoice,
        $tglJualCol,
        $idBuyer,
        $sumberBarang,
        $idBahan,
        $resolvedSumber['tipe'],
        $resolvedSumber['id_pembelian'],
        $resolvedSumber['id_kontainer'],
        $resolvedSumber['id_penampungan'],
        $resolvedSumber['id_truk'],
        $resolvedSumber['label'],
        $idTemplate,
        $beratJualCol,
        $jumlahDikirim,
        $jumlahTiba,
        $hargaSatuan,
        $hppSatuan,
        $hppEffektif,
        $totalHppBeban,
        $totalPenjualan,
        $totalBiayaLainnya,
        $labaBersih,
        $metodePembayaran,
        $dpAwal,
        $statusBayar,
        $tglKirim,
        $tglTiba,
        $notes
      );
      }
      if ($st && $st->execute()) {
        $newId = (int)$conn->insert_id;
        $st->close();
        pj_save_pengeluaran($conn, $newId, $expParsed['items']);
        pj_sync_status_bayar($conn, $newId);
        header("Location: penjualan-lokal.php?id=" . $newId . "&saved=1");
        exit();
      }
      $errors[] = "Gagal menyimpan data penjualan lokal: " . ($st ? ($st->error ?: $conn->error) : $conn->error);
      if ($st) $st->close();
    }
  }
}

$activeMenu = "sales";
$activeModule = "Penjualan Lokal";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <div class="max-w-8xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
      <div>
        <a href="index.php" class="inline-flex items-center gap-1.5 text-sm text-gray-600 hover:text-gray-900 mb-1">
          <span class="material-symbols-outlined text-base">chevron_left</span>
          <span>Kembali ke Daftar Penjualan</span>
        </a>
        <h1 class="text-2xl font-semibold text-gray-900 flex items-center gap-2">
          <span>Penjualan Lokal</span>
          <span class="text-xs px-2.5 py-0.5 rounded-full bg-yellow-100 text-yellow-800 font-semibold">DOMESTIK / LOKAL</span>
        </h1>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button type="button" onclick="openTemplateInvoiceModal()"
          class="inline-flex items-center gap-1.5 px-4 py-2 bg-white hover:bg-gray-100 text-gray-800 border border-gray-300 rounded-xl text-xs font-bold transition">
          <span class="material-symbols-outlined text-sm text-purple-600">description</span>
          <span>Template Invoice</span>
        </button>
        <?php if ($id > 0): ?>
          <a href="invoice-pdf.php?id=<?= $id ?>" target="_blank"
            class="inline-flex items-center gap-1.5 px-4 py-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-xl text-xs font-bold shadow-sm transition">
            <span class="material-symbols-outlined text-sm">picture_as_pdf</span>
            <span>Cetak Invoice</span>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <?php if (isset($_GET['saved'])): ?>
      <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm">
        Data penjualan lokal berhasil disimpan.
      </div>
    <?php elseif (isset($_GET['paid'])): ?>
      <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm">
        Catatan pembayaran pelunasan berhasil ditambahkan.
      </div>
    <?php elseif (isset($_GET['paid_deleted'])): ?>
      <div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-xl text-sm">
        Catatan pembayaran pelunasan berhasil dihapus.
      </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
      <div class="mb-4 px-4 py-3 bg-red-50 border border-red-200 text-red-800 rounded-xl text-sm">
        <ul class="list-disc list-inside space-y-0.5">
          <?php foreach ($errors as $err): ?>
            <li><?= htmlspecialchars($err) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form method="POST" action="<?= htmlspecialchars($selfUrl) ?>" class="bg-white rounded-2xl shadow-sm border border-gray-200 p-6 space-y-5">
      <input type="hidden" name="save_lokal_sale" value="1">

      <!-- Sumber Barang -->
      <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200 space-y-1.5 text-sm">
        <div class="flex flex-wrap items-center gap-6">
          <span class="text-xs font-bold uppercase text-gray-600">Sumber Barang:</span>
          <label class="inline-flex items-center gap-2 font-semibold text-gray-900 cursor-pointer">
            <input type="radio" name="sumber_barang" value="stok_bahan" checked class="accent-yellow-600">
            <span>Stok Bahan (Kontainer / Gabungan Bahan / Truk / Supplier)</span>
          </label>
          <label class="inline-flex items-center gap-2 text-gray-400 cursor-not-allowed" title="Dinonaktifkan sementara menunggu pembaruan sistem/menu produksi">
            <input type="radio" name="sumber_barang" value="hasil_produksi" disabled>
            <span>Hasil Produksi <em class="text-xs text-amber-600">(Sementara dinonaktifkan — menunggu pembaruan menu Produksi)</em></span>
          </label>
        </div>
        <p class="text-[11px] text-gray-500">
          Pilih barang lalu tentukan <strong>Detail Sumber Bahan</strong> (Kontainer, Gabungan Bahan, atau Truk) agar sisa stok &amp; nilai HPP batch tercatat secara akurat.
        </p>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">ID Penjualan / No. Invoice (Auto)</label>
          <input type="text" name="no_invoice" value="<?= htmlspecialchars((string)($sale['no_invoice'] ?? '')) ?>"
            class="w-full px-3.5 py-2 border border-gray-300 bg-gray-50 rounded-xl text-sm font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Buyer (Dari Menu Buyer)</label>
          <select name="id_buyer" class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 outline-none">
            <option value="">-- Pilih Buyer --</option>
            <?php foreach ($buyers as $b): ?>
              <option value="<?= (int)$b['id'] ?>" <?= ((int)($sale['id_buyer'] ?? 0) === (int)$b['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($b['nama_buyer']) ?><?= !empty($b['kota_provinsi']) ? ' (' . htmlspecialchars($b['kota_provinsi']) . ')' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Barang (dari Stok Bahan)</label>
          <select name="id_bahan" id="lokalBahanSelect" onchange="onLokalBahanChange(true)"
            class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 outline-none">
            <option value="">-- Pilih Barang dari Stok Bahan --</option>
            <?php foreach ($stokBahan as $sb): ?>
              <option value="<?= (int)$sb['id_bahan'] ?>" <?= ((int)($sale['id_bahan'] ?? 0) === (int)$sb['id_bahan']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($sb['nama_bahan']) ?> (Total Stok: <?= format_angka_bersih($sb['stok_tersedia']) ?> <?= htmlspecialchars($sb['satuan']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Detail Sumber Stok Bahan (Kontainer / Gabungan Bahan / Truk) -->
        <div class="md:col-span-3">
          <label class="block text-xs font-semibold text-gray-700 mb-1">
            Detail Sumber Bahan (Kontainer / Gabungan Bahan / Truk / Supplier) &amp; HPP Batch
          </label>
          <select name="sumber_detail_key" id="lokalSumberDetailSelect" onchange="onLokalSumberDetailChange()"
            class="w-full px-3.5 py-2 border border-gray-300 bg-yellow-50/40 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 outline-none">
            <option value="">-- Pilih Nama Barang terlebih dahulu --</option>
          </select>
          <p class="text-[11px] text-gray-600 mt-1" id="lokalSumberInfoLine">
            Sumber terpilih: <strong id="lokalSumberNamaLabel"><?= htmlspecialchars((string)($sale['sumber_detail_label'] ?: '-')) ?></strong>
          </p>
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Dikirim <span id="lokalUnitBadge" class="text-yellow-700 font-bold">(Mengurangi Stok)</span></label>
          <input type="text" inputmode="decimal" name="jumlah_dikirim" id="lokalKirimInput" oninput="recalcLokalTotal()"
            value="<?= htmlspecialchars(pj_format_input_num($sale['jumlah_dikirim'])) ?>"
            placeholder="Contoh: 5.000"
            class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Tiba <span class="text-gray-400 font-normal">(Opsional saat kirim)</span></label>
          <input type="text" inputmode="decimal" name="jumlah_tiba" id="lokalTibaInput" oninput="recalcLokalTotal()"
            value="<?= htmlspecialchars(pj_format_input_num($sale['jumlah_tiba'])) ?>"
            placeholder="Diisi setelah barang tiba"
            class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Harga Jual per Satuan (Rp)</label>
          <input type="text" inputmode="decimal" name="harga_jual_per_kg" id="lokalHargaInput" oninput="recalcLokalTotal()"
            value="<?= htmlspecialchars(pj_format_input_num($sale['harga_jual_per_kg'])) ?>"
            placeholder="Contoh: 18.500"
            class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
          <p class="text-[11px] text-gray-500 mt-1">HPP sumber bahan: <strong id="lokalHppLabel" class="text-gray-800">-</strong></p>
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Pengiriman</label>
          <input type="date" name="tanggal_pengiriman" value="<?= htmlspecialchars((string)($sale['tanggal_pengiriman'] ?? '')) ?>"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Tiba</label>
          <input type="date" name="tanggal_tiba" value="<?= htmlspecialchars((string)($sale['tanggal_tiba'] ?? '')) ?>"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Total Harga Jual (Rp)</label>
            <input type="text" inputmode="decimal" name="total_penjualan" id="lokalTotalInput" oninput="recalcLokalSummaryOnly()"
            value="<?= htmlspecialchars(pj_format_input_num($sale['total_penjualan'], 2)) ?>"
            placeholder="Otomatis hitung"
            class="pj-num-input w-full px-3.5 py-2 border border-gray-300 bg-yellow-50/40 rounded-xl text-sm font-mono font-bold text-gray-900">
          <p class="text-[11px] text-gray-500 mt-1" id="lokalTotalBasis">Acuan: Jumlah Dikirim</p>
        </div>
      </div>

      <!-- Biaya Lainnya (Beban HPP) -->
      <?php pj_render_biaya_lainnya_section($expenses, 'recalcLokalSummaryOnly'); ?>

      <!-- Ringkasan HPP Terbeban & Profit Bersih -->
      <?php pj_render_profit_summary_section(false); ?>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-2">
          <label class="block text-xs font-bold uppercase text-gray-700">Pembayaran Awal</label>
          <div class="flex items-center gap-4 text-xs">
            <label class="inline-flex items-center gap-1.5 font-semibold cursor-pointer">
              <input type="radio" name="metode_pembayaran" value="dp_cicilan" <?= ($sale['metode_pembayaran'] ?? 'dp_cicilan') === 'dp_cicilan' ? 'checked' : '' ?> onchange="toggleLokalDpInput()">
              <span>DP / Cicilan</span>
            </label>
            <label class="inline-flex items-center gap-1.5 font-semibold cursor-pointer">
              <input type="radio" name="metode_pembayaran" value="lunas" <?= ($sale['metode_pembayaran'] ?? '') === 'lunas' ? 'checked' : '' ?> onchange="toggleLokalDpInput()">
              <span>Lunas</span>
            </label>
          </div>
          <div id="lokalDpWrap" class="<?= ($sale['metode_pembayaran'] ?? 'dp_cicilan') === 'lunas' ? 'hidden' : '' ?>">
            <input type="text" inputmode="decimal" name="dp_awal"
              value="<?= ($sale['dp_awal'] !== null && (float)$sale['dp_awal'] > 0) ? htmlspecialchars(pj_format_input_num($sale['dp_awal'], 2)) : '' ?>"
              placeholder="Nominal DP awal (Rp)"
              class="pj-num-input w-full px-3 py-1.5 border border-gray-300 bg-white rounded-lg text-xs font-mono">
          </div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Template Invoice PDF</label>
          <select name="id_template" class="pj-template-select w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm">
            <option value="">-- Built-in Invoice Lokal --</option>
            <?php foreach ($templates as $tpl): ?>
              <option value="<?= (int)$tpl['id'] ?>" <?= ((int)($sale['id_template'] ?? 0) === (int)$tpl['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($tpl['nama_template']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Notes</label>
          <textarea name="keterangan" rows="2" placeholder="Catatan pengiriman / penjualan lokal"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm"><?= htmlspecialchars((string)($sale['keterangan'] ?? '')) ?></textarea>
        </div>
      </div>

      <div class="pt-4 border-t flex flex-wrap items-center justify-between gap-3">
        <a href="index.php" class="px-5 py-2.5 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-xl text-sm font-semibold">Kembali</a>
        <button type="submit" class="px-6 py-2.5 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-xl text-sm font-bold shadow-sm transition">
          Save
        </button>
      </div>
    </form>

    <!-- Tabel Pelunasan Lokal -->
    <?php pj_render_pelunasan_section($conn, $sale, $templates, false, $selfUrl); ?>
  </div>
</main>

<?php pj_render_template_modal($templates, $selfUrl); ?>
<?php pj_render_num_formatter_js(); ?>

<script>
  const LOKAL_BAHAN = <?= json_encode($stokBahan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
  const LOKAL_SUMBER_BY_BAHAN = <?= json_encode($sumberByBahan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '{}' ?>;
  const LOKAL_INITIAL_SUMBER_KEY = <?= json_encode($selectedSumberKey) ?>;
  const LOKAL_SAVED_SUMBER = <?= json_encode([
    'key' => $selectedSumberKey,
    'id_bahan' => (int)($sale['id_bahan'] ?? 0),
    'label' => (string)($sale['sumber_detail_label'] ?? ''),
    'tipe' => (string)($sale['sumber_detail_tipe'] ?? ''),
    'hpp' => (float)($sale['hpp_per_satuan'] ?? 0),
  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  let lokalSumberInitialized = false;

  function populateLokalSumberSelect(idBahan, resetSelection) {
    const sel = document.getElementById('lokalSumberDetailSelect');
    if (!sel) return;
    const item = LOKAL_BAHAN.find(x => String(x.id_bahan) === String(idBahan));
    const list = LOKAL_SUMBER_BY_BAHAN[String(idBahan)] || [];
    const prevVal = resetSelection ? '' : (!lokalSumberInitialized ? LOKAL_INITIAL_SUMBER_KEY : (sel.value || LOKAL_INITIAL_SUMBER_KEY));
    lokalSumberInitialized = true;

    if (!item) {
      sel.innerHTML = '<option value="">-- Pilih Nama Barang terlebih dahulu --</option>';
      return;
    }

    let opts = `<option value="umum">Rata-rata Umum (${pjEscHtml(item.nama_bahan)} | Stok: ${pjFormatNum(item.stok_tersedia)} ${pjEscHtml(item.satuan)} | Est. HPP: Rp ${pjFormatNum(item.hpp_per_unit, 2)}/${pjEscHtml(item.satuan)})</option>`;
    opts += list.map(src => `<option value="${pjEscHtml(src.key)}">${pjEscHtml(src.option_text)}</option>`).join('');
    if (prevVal && prevVal !== 'umum' && !list.some(s => s.key === prevVal) && LOKAL_SAVED_SUMBER.key === prevVal && String(LOKAL_SAVED_SUMBER.id_bahan) === String(idBahan)) {
      const lblFallback = LOKAL_SAVED_SUMBER.label || prevVal;
      opts += `<option value="${pjEscHtml(prevVal)}">${pjEscHtml(lblFallback)} (Sumber Tersimpan | HPP: Rp ${pjFormatNum(LOKAL_SAVED_SUMBER.hpp, 2)}/${pjEscHtml(item.satuan)})</option>`;
    }
    sel.innerHTML = opts;

    if (prevVal && [...sel.options].some(o => o.value === prevVal)) {
      sel.value = prevVal;
    } else if (list.length > 0 && resetSelection) {
      sel.value = list[0].key;
    }
  }

  let LOKAL_ACTIVE_HPP_AWAL = 0;
  let LOKAL_ACTIVE_SATUAN = 'Kg';

  function onLokalSumberDetailChange() {
    const idBh = document.getElementById('lokalBahanSelect')?.value || '';
    const item = LOKAL_BAHAN.find(x => String(x.id_bahan) === String(idBh));
    const srcKey = document.getElementById('lokalSumberDetailSelect')?.value || 'umum';
    const list = LOKAL_SUMBER_BY_BAHAN[String(idBh)] || [];
    const src = list.find(s => s.key === srcKey);

    const hppEl = document.getElementById('lokalHppLabel');
    const unitBadge = document.getElementById('lokalUnitBadge');
    const lblEl = document.getElementById('lokalSumberNamaLabel');

    if (src) {
      LOKAL_ACTIVE_HPP_AWAL = Number(src.hpp_per_unit || 0);
      LOKAL_ACTIVE_SATUAN = src.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(src.hpp_per_unit, 2)} / ${src.satuan}`;
      if (unitBadge) unitBadge.textContent = `(${src.satuan}, Sisa ${src.tipe_label}: ${pjFormatNum(src.sisa_stok)})`;
      if (lblEl) lblEl.textContent = `[${src.tipe_label}] ${src.label}`;
    } else if (srcKey && srcKey !== 'umum' && LOKAL_SAVED_SUMBER.key === srcKey && item) {
      LOKAL_ACTIVE_HPP_AWAL = Number(LOKAL_SAVED_SUMBER.hpp || item.hpp_per_unit || 0);
      LOKAL_ACTIVE_SATUAN = item.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(LOKAL_ACTIVE_HPP_AWAL, 2)} / ${LOKAL_ACTIVE_SATUAN}`;
      if (unitBadge) unitBadge.textContent = `(${LOKAL_ACTIVE_SATUAN}, Batch Tersimpan)`;
      if (lblEl) lblEl.textContent = LOKAL_SAVED_SUMBER.label || srcKey;
    } else if (item) {
      LOKAL_ACTIVE_HPP_AWAL = Number(item.hpp_per_unit || 0);
      LOKAL_ACTIVE_SATUAN = item.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(item.hpp_per_unit, 2)} / ${item.satuan}`;
      if (unitBadge) unitBadge.textContent = `(${item.satuan}, Total Stok: ${pjFormatNum(item.stok_tersedia)})`;
      if (lblEl) lblEl.textContent = `Stok Umum (${item.nama_bahan})`;
    } else {
      LOKAL_ACTIVE_HPP_AWAL = 0;
      LOKAL_ACTIVE_SATUAN = 'Kg';
      if (hppEl) hppEl.textContent = '-';
      if (unitBadge) unitBadge.textContent = '(Mengurangi Stok)';
      if (lblEl) lblEl.textContent = '-';
    }
    recalcLokalSummaryOnly();
  }

  function onLokalBahanChange(resetSelection = false) {
    const idBh = document.getElementById('lokalBahanSelect')?.value || '';
    populateLokalSumberSelect(idBh, resetSelection);
    onLokalSumberDetailChange();
  }

  function recalcLokalTotal() {
    const kirim = pjParseNum(document.getElementById('lokalKirimInput')?.value || '0');
    const tiba = pjParseNum(document.getElementById('lokalTibaInput')?.value || '0');
    const harga = pjParseNum(document.getElementById('lokalHargaInput')?.value || '0');
    const qty = tiba > 0 ? tiba : kirim;
    const totEl = document.getElementById('lokalTotalInput');
    const basisEl = document.getElementById('lokalTotalBasis');
    if (basisEl) {
      basisEl.textContent = tiba > 0 ? 'Acuan: Jumlah Tiba (' + pjFormatNum(tiba) + ')' : 'Acuan: Jumlah Dikirim (' + pjFormatNum(kirim) + ')';
    }
    if (totEl && qty > 0 && harga > 0) {
      totEl.value = pjFormatNum(Math.round(qty * harga), 2);
    }
    recalcLokalSummaryOnly();
  }

  function recalcLokalSummaryOnly() {
    const kirim = pjParseNum(document.getElementById('lokalKirimInput')?.value || '0');
    const tiba = pjParseNum(document.getElementById('lokalTibaInput')?.value || '0');
    const totalPenjualan = pjParseNum(document.getElementById('lokalTotalInput')?.value || '0');
    pjUpdateProfitSummaryUI({
      qtyDikirim: kirim,
      qtyTiba: tiba,
      hppAwal: LOKAL_ACTIVE_HPP_AWAL,
      totalPenjualan: totalPenjualan,
      currency: 'IDR',
      kursIdr: 1,
      satuan: LOKAL_ACTIVE_SATUAN
    });
  }

  function toggleLokalDpInput() {
    const val = document.querySelector('input[name="metode_pembayaran"]:checked')?.value || 'dp_cicilan';
    const wrap = document.getElementById('lokalDpWrap');
    if (wrap) wrap.classList.toggle('hidden', val === 'lunas');
  }

  document.addEventListener('DOMContentLoaded', function() {
    onLokalBahanChange(false);
    recalcLokalTotal();
  });
</script>

<?php include "../partials/footer.php"; ?>