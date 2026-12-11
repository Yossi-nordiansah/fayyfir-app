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
$selfUrl = $id > 0 ? ("penjualan-export.php?id=" . $id) : "penjualan-export.php";

// Tangani pelunasan (tabel pembayaran di bawah)
if ($id > 0) {
  pj_handle_pelunasan_post($conn, $id, "penjualan-export.php?id=" . $id);
}

$stokBahan = pj_get_stok_bahan_list($conn);
$sumberByBahan = pj_get_stok_sumber_by_bahan($conn, $id);
$buyers = pj_get_buyers($conn);
$banks = pj_get_banks($conn);
$portsLoading = pj_get_ports($conn, 'loading');
$portsDelivery = pj_get_ports($conn, 'delivery');
$templates = pj_get_templates($conn);

// Bangun map HPP & stok per bahan
$bahanMap = [];
foreach ($stokBahan as $sb) {
  $bahanMap[$sb['id_bahan']] = $sb;
}

$errors = [];
$sale = [
  'id' => 0,
  'jenis_transaksi' => 'export',
  'no_invoice' => '',
  'invoice_date' => date('Y-m-d'),
  'id_buyer' => null,
  'sumber_barang' => 'stok_bahan',
  'id_bahan' => null,
  'sumber_detail_tipe' => null,
  'sumber_detail_id_pembelian' => null,
  'sumber_detail_id_kontainer' => null,
  'sumber_detail_id_penampungan' => null,
  'sumber_detail_id_truk' => null,
  'sumber_detail_label' => null,
  'id_bank' => !empty($banks[0]['id']) ? (int)$banks[0]['id'] : null,
  'id_template' => null,
  'qty' => null,
  'mata_uang' => 'USD',
  'kurs_idr' => null,
  'harga_jual_per_kg' => null,
  'hpp_per_satuan' => null,
  'hpp_effektif_per_satuan' => null,
  'total_hpp_beban' => null,
  'total_penjualan' => null,
  'total_biaya_lainnya' => 0.0,
  'laba_bersih' => null,
  'metode_pembayaran' => 'dp_cicilan',
  'dp_awal' => null,
  'status_bayar' => 'belum_lunas',
  'exporter_ref' => '',
  'buyer_order_no' => '',
  'buyer_order_date' => null,
  'hs_code' => '',
  'detail_packaging' => '',
  'jumlah_boxes' => null,
  'dimension_size' => '',
  'net_weight_tons' => null,
  'kontainer_size' => '',
  'notifier_override' => '',
  'pre_carriage_by' => 'SEA',
  'vessel_flight_no' => '',
  'place_of_receipt' => 'Mojokerto',
  'port_of_loading' => 'TANJUNG PERAK ( SURABAYA )',
  'place_of_delivery' => '',
  'country_of_origin' => 'Indonesia',
  'country_final_destination' => '',
  'harga_fob_per_ton' => null,
  'delivery_payment_term' => '',
  'additional_declaration' => 'We Declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.',
  'keterangan' => '',
];

if ($id > 0) {
  $st = $conn->prepare("SELECT * FROM bb_penjualan WHERE id = ? LIMIT 1");
  $st->bind_param("i", $id);
  $st->execute();
  $row = $st->get_result()->fetch_assoc();
  $st->close();
  if (!$row) {
    die("Data penjualan export tidak ditemukan.");
  }
  $sale = array_merge($sale, $row);
}

$selectedSumberKey = pj_existing_sumber_key($sale);
$expenses = ($id > 0) ? pj_get_pengeluaran_by_penjualan($conn, $id) : [];

// Simpan Penjualan Export (Semua input nullable; simpan jika minimal 1 input bermakna terisi)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['save_export_sale'] ?? '') === '1') {
  $noInvoice = pj_norm_str($_POST['no_invoice'] ?? '');
  $invoiceDate = pj_norm_str($_POST['invoice_date'] ?? '');
  $idBuyer = pj_norm_int($_POST['id_buyer'] ?? '');
  $sumberBarang = 'stok_bahan'; // Hasil produksi dinonaktifkan sementara
  $idBahan = pj_norm_int($_POST['id_bahan'] ?? '');
  $idBank = pj_norm_int($_POST['id_bank'] ?? '');
  $idTemplate = pj_norm_int($_POST['id_template'] ?? '');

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

  $buyerOrderNo = pj_norm_str($_POST['buyer_order_no'] ?? '');
  $buyerOrderDate = pj_norm_str($_POST['buyer_order_date'] ?? '');
  $exporterRef = pj_norm_str($_POST['exporter_ref'] ?? '');
  $hsCode = pj_norm_str($_POST['hs_code'] ?? '');
  $detailPackaging = pj_norm_str($_POST['detail_packaging'] ?? '');
  $qty = pj_norm_num($_POST['qty'] ?? '');
  $jumlahBoxes = pj_norm_num($_POST['jumlah_boxes'] ?? '');
  $jumlahBoxesInt = $jumlahBoxes !== null ? (int)round($jumlahBoxes) : null;
  $dimensionSize = pj_norm_str($_POST['dimension_size'] ?? '');
  $netWeightTons = pj_norm_num($_POST['net_weight_tons'] ?? '');
  $kontainerSize = pj_norm_str($_POST['kontainer_size'] ?? '');
  $notifierOverride = pj_norm_str($_POST['notifier_override'] ?? '');
  $preCarriageBy = pj_norm_str($_POST['pre_carriage_by'] ?? '');
  $vesselFlightNo = pj_norm_str($_POST['vessel_flight_no'] ?? '');
  $placeOfReceipt = pj_norm_str($_POST['place_of_receipt'] ?? '');
  $portOfLoading = pj_norm_str($_POST['port_of_loading'] ?? '');
  $placeOfDelivery = pj_norm_str($_POST['place_of_delivery'] ?? '');
  $countryOrigin = pj_norm_str($_POST['country_of_origin'] ?? '');
  $countryDest = pj_norm_str($_POST['country_final_destination'] ?? '');
  $hargaSatuan = pj_norm_num($_POST['harga_jual_per_kg'] ?? '');
  $hargaFobTon = pj_norm_num($_POST['harga_fob_per_ton'] ?? '');
  $deliveryTerm = pj_norm_str($_POST['delivery_payment_term'] ?? '');
  $metodePembayaran = ($_POST['metode_pembayaran'] ?? 'dp_cicilan') === 'lunas' ? 'lunas' : 'dp_cicilan';
  $dpAwal = ($metodePembayaran === 'dp_cicilan') ? (pj_norm_num($_POST['dp_awal'] ?? '') ?? 0.0) : 0.0;
  $declaration = pj_norm_str($_POST['additional_declaration'] ?? '');
  $notes = pj_norm_str($_POST['keterangan'] ?? '');
  $mataUang = strtoupper(trim((string)($_POST['mata_uang'] ?? 'USD'))) ?: 'USD';
  $kursIdr = pj_norm_num($_POST['kurs_idr'] ?? '');

  // Hormati input Total Amount dari form jika diisi/diedit manual; fallback ke hitung otomatis bila dikosongkan
  $hppSatuan = $resolvedSumber['hpp_per_satuan'];
  $totalManual = pj_norm_num($_POST['total_penjualan'] ?? '');
  if ($totalManual !== null && $totalManual > 0) {
    $totalAmount = round($totalManual, 2);
  } elseif ($netWeightTons !== null && $netWeightTons > 0 && $hargaFobTon !== null && $hargaFobTon > 0) {
    $totalAmount = round($netWeightTons * $hargaFobTon, 2);
  } elseif ($qty !== null && $qty > 0 && $hargaSatuan !== null && $hargaSatuan > 0) {
    $totalAmount = round($qty * $hargaSatuan, 2);
  } else {
    $totalAmount = $totalManual;
  }
  if ($hargaSatuan === null && $totalAmount !== null && $totalAmount > 0 && $qty !== null && $qty > 0) {
    $hargaSatuan = round($totalAmount / $qty, 2);
  }

  $calc = pj_compute_hpp_and_profit($qty, null, $hppSatuan, $totalBiayaLainnya, $totalAmount, $mataUang, $kursIdr);
  $hppEffektif = $calc['hpp_effektif'];
  $totalHppBeban = $calc['total_hpp_beban'];
  $labaBersih = $calc['profit_bersih'];

  // Pastikan minimal 1 field terisi
  $userFilledFields = [
    $noInvoice,
    $idBuyer,
    $idBahan,
    $buyerOrderNo,
    $hsCode,
    $detailPackaging,
    $qty,
    $jumlahBoxesInt,
    $dimensionSize,
    $netWeightTons,
    $kontainerSize,
    $notifierOverride,
    $vesselFlightNo,
    $placeOfDelivery,
    $countryDest,
    $hargaSatuan,
    $hargaFobTon,
    $totalAmount,
    $dpAwal,
    $deliveryTerm,
    $notes,
    $exporterRef
  ];
  $hasAnyInput = ($totalBiayaLainnya > 0 || !empty($expParsed['items']));
  if (!$hasAnyInput) {
    foreach ($userFilledFields as $fv) {
      if ($fv !== null && $fv !== '' && $fv !== 0) {
        $hasAnyInput = true;
        break;
      }
    }
  }

  if (!$hasAnyInput && $id === 0) {
    $errors[] = "Belum ada data transaksi yang diisi. Isi minimal satu field untuk menyimpan draft batch penjualan.";
  }

  // Validasi stok sumber detail cukup
  if (empty($errors) && $idBahan && $qty !== null && $qty > 0 && isset($bahanMap[$idBahan])) {
    if ($resolvedSumber['sisa_stok'] !== null && $resolvedSumber['tipe'] !== 'umum') {
      $maxSumber = (float)$resolvedSumber['sisa_stok'];
      if ($qty > ($maxSumber + 0.001)) {
        $errors[] = "Jumlah QTY (" . format_angka_bersih($qty) . ") melebihi sisa stok sumber \"" . $resolvedSumber['label'] . "\" (" . format_angka_bersih($maxSumber) . " " . $bahanMap[$idBahan]['satuan'] . ").";
      }
    } else {
      $stokTersediaSaatIni = (float)$bahanMap[$idBahan]['stok_tersedia'];
      if ($id > 0 && (int)($sale['id_bahan'] ?? 0) === $idBahan) {
        $stokTersediaSaatIni += (float)($sale['qty'] ?? 0);
      }
      if ($qty > ($stokTersediaSaatIni + 0.001)) {
        $errors[] = "Jumlah QTY (" . format_angka_bersih($qty) . ") melebihi stok tersedia (" . format_angka_bersih($stokTersediaSaatIni) . " " . $bahanMap[$idBahan]['satuan'] . ").";
      }
    }
  }

  if (empty($errors)) {
    $beratJualCol = $qty;
    $tglJualCol = $invoiceDate ?: date('Y-m-d');
    $statusBayar = ($metodePembayaran === 'lunas') ? 'lunas' : 'belum_lunas';

    if ($id > 0) {
      $sqlUpd = "
                UPDATE bb_penjualan SET
                    jenis_transaksi = 'export',
                    no_invoice = ?,
                    invoice_date = ?,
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
                    id_bank = ?,
                    id_template = ?,
                    berat_jual = ?,
                    qty = ?,
                    mata_uang = ?,
                    kurs_idr = ?,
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
                    exporter_ref = ?,
                    buyer_order_no = ?,
                    buyer_order_date = ?,
                    hs_code = ?,
                    detail_packaging = ?,
                    jumlah_boxes = ?,
                    dimension_size = ?,
                    net_weight_tons = ?,
                    kontainer_size = ?,
                    notifier_override = ?,
                    pre_carriage_by = ?,
                    vessel_flight_no = ?,
                    place_of_receipt = ?,
                    port_of_loading = ?,
                    place_of_delivery = ?,
                    country_of_origin = ?,
                    country_final_destination = ?,
                    harga_fob_per_ton = ?,
                    delivery_payment_term = ?,
                    additional_declaration = ?,
                    keterangan = ?
                WHERE id = ?
            ";
      $st = $conn->prepare($sqlUpd);
      if ($st) {
        $st->bind_param(
          "sssisisiiiisiiddsddddddddsdssssssisdsssssssssdsssi",
          $noInvoice,
          $invoiceDate,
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
          $idBank,
          $idTemplate,
          $beratJualCol,
          $qty,
          $mataUang,
          $kursIdr,
          $hargaSatuan,
          $hppSatuan,
          $hppEffektif,
          $totalHppBeban,
          $totalAmount,
          $totalBiayaLainnya,
          $labaBersih,
          $metodePembayaran,
          $dpAwal,
          $statusBayar,
          $exporterRef,
          $buyerOrderNo,
          $buyerOrderDate,
          $hsCode,
          $detailPackaging,
          $jumlahBoxesInt,
          $dimensionSize,
          $netWeightTons,
          $kontainerSize,
          $notifierOverride,
          $preCarriageBy,
          $vesselFlightNo,
          $placeOfReceipt,
          $portOfLoading,
          $placeOfDelivery,
          $countryOrigin,
          $countryDest,
          $hargaFobTon,
          $deliveryTerm,
          $declaration,
          $notes,
          $id
        );
      }
      if ($st && $st->execute()) {
        $st->close();
        pj_save_pengeluaran($conn, $id, $expParsed['items']);
        pj_sync_status_bayar($conn, $id);
        header("Location: penjualan-export.php?id=" . $id . "&saved=1");
        exit();
      }
      $errors[] = "Gagal memperbarui data penjualan export: " . ($st ? ($st->error ?: $conn->error) : $conn->error);
      if ($st) $st->close();
    } else {
      $sqlIns = "
                INSERT INTO bb_penjualan (
                    jenis_transaksi, no_invoice, invoice_date, tanggal_jual,
                    id_buyer, sumber_barang, id_bahan,
                    sumber_detail_tipe, sumber_detail_id_pembelian, sumber_detail_id_kontainer,
                    sumber_detail_id_penampungan, sumber_detail_id_truk, sumber_detail_label,
                    id_bank, id_template,
                    berat_jual, qty, mata_uang, kurs_idr,
                    harga_jual_per_kg, hpp_per_satuan, hpp_effektif_per_satuan, total_hpp_beban, total_penjualan, total_biaya_lainnya, laba_bersih,
                    metode_pembayaran, dp_awal, status_bayar,
                    exporter_ref, buyer_order_no, buyer_order_date, hs_code, detail_packaging,
                    jumlah_boxes, dimension_size, net_weight_tons, kontainer_size,
                    notifier_override, pre_carriage_by, vessel_flight_no, place_of_receipt,
                    port_of_loading, place_of_delivery, country_of_origin, country_final_destination,
                    harga_fob_per_ton, delivery_payment_term, additional_declaration, keterangan
                ) VALUES (
                    'export', ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?, ?, ?, ?,
                    ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?, ?
                )
            ";
      $st = $conn->prepare($sqlIns);
      if ($st) {
        $st->bind_param(
          "sssisisiiiisiiddsddddddddsdssssssisdsssssssssdsss",
          $noInvoice,
          $invoiceDate,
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
          $idBank,
          $idTemplate,
          $beratJualCol,
          $qty,
          $mataUang,
          $kursIdr,
          $hargaSatuan,
          $hppSatuan,
          $hppEffektif,
          $totalHppBeban,
          $totalAmount,
          $totalBiayaLainnya,
          $labaBersih,
          $metodePembayaran,
          $dpAwal,
          $statusBayar,
          $exporterRef,
          $buyerOrderNo,
          $buyerOrderDate,
          $hsCode,
          $detailPackaging,
          $jumlahBoxesInt,
          $dimensionSize,
          $netWeightTons,
          $kontainerSize,
          $notifierOverride,
          $preCarriageBy,
          $vesselFlightNo,
          $placeOfReceipt,
          $portOfLoading,
          $placeOfDelivery,
          $countryOrigin,
          $countryDest,
          $hargaFobTon,
          $deliveryTerm,
          $declaration,
          $notes
        );
      }
      if ($st && $st->execute()) {
        $newId = (int)$conn->insert_id;
        $st->close();
        pj_save_pengeluaran($conn, $newId, $expParsed['items']);
        pj_sync_status_bayar($conn, $newId);
        header("Location: penjualan-export.php?id=" . $newId . "&saved=1");
        exit();
      }
      $errors[] = "Gagal menyimpan data penjualan export: " . ($st ? ($st->error ?: $conn->error) : $conn->error);
      if ($st) $st->close();
    }
  }
}

$activeMenu = "sales";
$activeModule = "Detail Penjualan Export";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <div class="max-w-8xl mx-auto">
    <!-- Top Navigation & Action Buttons -->
    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
      <div>
        <a href="index.php" class="inline-flex items-center gap-1.5 text-sm text-gray-600 hover:text-gray-900 mb-1">
          <span class="material-symbols-outlined text-base">chevron_left</span>
          <span>Kembali ke Daftar Penjualan</span>
        </a>
        <h1 class="text-2xl font-semibold text-gray-900 flex items-center gap-2">
          <span>Detail Penjualan Export</span>
          <span class="text-xs px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-800 font-semibold">EXPORT / PROFORMA INVOICE</span>
        </h1>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button type="button" onclick="openTemplateInvoiceModal()"
          class="inline-flex items-center gap-1.5 px-4 py-2 bg-white hover:bg-gray-100 text-gray-800 border border-gray-300 rounded-xl text-xs font-bold transition">
          <span class="material-symbols-outlined text-sm text-purple-600">description</span>
          <span>Template Invoice</span>
        </button>
        <!-- <button type="button" onclick="previewPerformaInvoiceNewTab()"
          class="inline-flex items-center gap-1.5 px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-xs font-bold shadow-sm transition">
          <span class="material-symbols-outlined text-sm">visibility</span>
          <span>Preview Performa Invoice</span>
        </button> -->
        <?php if ($id > 0): ?>
          <a href="cetak-performa-invoice.php?id=<?= $id ?>" target="_blank"
            class="inline-flex items-center gap-1.5 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold shadow-sm transition">
            <span class="material-symbols-outlined text-sm">picture_as_pdf</span>
            <span>Cetak Performa Invoice</span>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <?php if (isset($_GET['saved'])): ?>
      <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm">
        Data penjualan export berhasil disimpan.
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

    <form id="exportSaleForm" method="POST" action="<?= htmlspecialchars($selfUrl) ?>" class="bg-white rounded-2xl shadow-sm border border-gray-200 p-6 space-y-6">
      <input type="hidden" name="save_export_sale" value="1">
      <input type="hidden" name="id" value="<?= $id ?>">

      <!-- Bagian 1: Identitas Invoice & Buyer -->
      <div>
        <h2 class="text-sm font-bold uppercase tracking-wider text-gray-600 border-b pb-2 mb-4">1. Dokumen &amp; Data Buyer</h2>
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Invoice No (PI No)</label>
            <input type="text" name="no_invoice" value="<?= htmlspecialchars((string)($sale['no_invoice'] ?? '')) ?>"
              placeholder="Contoh: AJG/3101/0130"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Invoice Date</label>
            <input type="date" name="invoice_date" value="<?= htmlspecialchars((string)($sale['invoice_date'] ?? '')) ?>"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Exporter's Ref <span class="text-gray-400 font-normal">(Opsional)</span></label>
            <input type="text" name="exporter_ref" value="<?= htmlspecialchars((string)($sale['exporter_ref'] ?? '')) ?>"
              placeholder="Referensi eksportir"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Buyer (Dari Menu Buyer)</label>
            <select name="id_buyer" id="exportBuyerSelect" onchange="onExportBuyerChange()"
              class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
              <option value="">-- Pilih Buyer --</option>
              <?php foreach ($buyers as $b): ?>
                <option value="<?= (int)$b['id'] ?>" <?= ((int)($sale['id_buyer'] ?? 0) === (int)$b['id']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars($b['nama_buyer']) ?><?= !empty($b['negara']) ? ' (' . htmlspecialchars($b['negara']) . ')' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Buyer Order No. (PO)</label>
            <input type="text" name="buyer_order_no" value="<?= htmlspecialchars((string)($sale['buyer_order_no'] ?? '')) ?>"
              placeholder="Nomor PO dari buyer"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Buyer Order Date</label>
            <input type="date" name="buyer_order_date" value="<?= htmlspecialchars((string)($sale['buyer_order_date'] ?? '')) ?>"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>

          <div class="md:col-span-2">
            <label class="block text-xs font-semibold text-gray-700 mb-1">Notifier 2 (Override — otomatis dari Menu Buyer, bisa diedit)</label>
            <textarea name="notifier_override" id="exportNotifierInput" rows="2"
              placeholder="Nama, kontak, atau alamat pihak agen / notifier 2"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none"><?= htmlspecialchars((string)($sale['notifier_override'] ?? '')) ?></textarea>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Rekening Bank (Bank Detail PI)</label>
            <select name="id_bank" class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
              <option value="">-- Pilih Data Bank --</option>
              <?php foreach ($banks as $bk): ?>
                <option value="<?= (int)$bk['id'] ?>" <?= ((int)($sale['id_bank'] ?? 0) === (int)$bk['id']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars(($bk['company_name'] ?: '-') . ' - ' . ($bk['bank_name'] ?: '') . ' (' . ($bk['usd_account_number'] ?: '') . ')') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>

      <!-- Bagian 2: Sumber Barang, Detail Batch HPP, Packaging & Harga -->
      <div>
        <h2 class="text-sm font-bold uppercase tracking-wider text-gray-600 border-b pb-2 mb-4">2. Sumber Barang, Packaging &amp; Harga</h2>

        <!-- Sumber Barang -->
        <div class="mb-4 p-3.5 rounded-xl bg-gray-50 border border-gray-200 space-y-1.5 text-sm">
          <div class="flex flex-wrap items-center gap-6">
            <span class="text-xs font-bold uppercase text-gray-600">Sumber Barang:</span>
            <label class="inline-flex items-center gap-2 font-semibold text-gray-900 cursor-pointer">
              <input type="radio" name="sumber_barang" value="stok_bahan" checked class="accent-indigo-600">
              <span>Stok Bahan (Kontainer / Gabungan Bahan / Truk / Supplier)</span>
            </label>
            <label class="inline-flex items-center gap-2 text-gray-400 cursor-not-allowed" title="Dinonaktifkan sementara menunggu pembaruan sistem/menu produksi">
              <input type="radio" name="sumber_barang" value="hasil_produksi" disabled>
              <span>Hasil Produksi <em class="text-xs text-amber-600">(Sementara dinonaktifkan — menunggu pembaruan menu Produksi)</em></span>
            </label>
          </div>
          <p class="text-[11px] text-gray-500">
            Pilih nama barang lalu pilih <strong>Detail Sumber Bahan</strong> (Kontainer, Gabungan Bahan, atau Truk) untuk melihat &amp; menyimpan HPP batch yang jelas.
          </p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Barang (dari Stok Bahan)</label>
            <select name="id_bahan" id="exportBahanSelect" onchange="onExportBahanChange(true)"
              class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
              <option value="">-- Pilih Barang dari Stok Bahan --</option>
              <?php foreach ($stokBahan as $sb): ?>
                <option value="<?= (int)$sb['id_bahan'] ?>" <?= ((int)($sale['id_bahan'] ?? 0) === (int)$sb['id_bahan']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars($sb['nama_bahan']) ?> (Total Stok: <?= format_angka_bersih($sb['stok_tersedia']) ?> <?= htmlspecialchars($sb['satuan']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">HS Code</label>
            <input type="text" name="hs_code" value="<?= htmlspecialchars((string)($sale['hs_code'] ?? '')) ?>"
              placeholder="Contoh: 380210"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Dimension / Pack Size</label>
            <input type="text" name="dimension_size" value="<?= htmlspecialchars((string)($sale['dimension_size'] ?? '')) ?>"
              placeholder="Contoh: 10 KG"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>

          <!-- Detail Sumber Bahan (Kontainer / Gabungan Bahan / Truk) -->
          <div class="md:col-span-3">
            <label class="block text-xs font-semibold text-gray-700 mb-1">
              Detail Sumber Bahan (Kontainer / Gabungan Bahan / Truk / Supplier) &amp; HPP Batch
            </label>
            <select name="sumber_detail_key" id="exportSumberDetailSelect" onchange="onExportSumberDetailChange()"
              class="w-full px-3.5 py-2 border border-gray-300 bg-indigo-50/40 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none">
              <option value="">-- Pilih Nama Barang terlebih dahulu --</option>
            </select>
            <p class="text-[11px] text-gray-600 mt-1">
              Sumber terpilih: <strong id="exportSumberNamaLabel"><?= htmlspecialchars((string)($sale['sumber_detail_label'] ?: '-')) ?></strong>
              &nbsp;|&nbsp; HPP sumber bahan: <strong id="exportHppLabel" class="text-gray-800">-</strong>
            </p>
          </div>

          <div class="md:col-span-3">
            <label class="block text-xs font-semibold text-gray-700 mb-1">Detail Packaging</label>
            <textarea name="detail_packaging" rows="2"
              placeholder="Contoh: Standard Packing INNER PLASTIC, INNER BOX FULL COLOR, MASTER BOX 10KG BROWN COLOR AND LOGO COLOR"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-400 outline-none"><?= htmlspecialchars((string)($sale['detail_packaging'] ?? '')) ?></textarea>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">
              Jumlah QTY <span id="exportUnitBadge" class="text-indigo-700 font-bold">(Memotong Stok Bahan)</span>
            </label>
            <input type="text" inputmode="decimal" name="qty" id="exportQtyInput" oninput="onExportQtyInput()"
              value="<?= htmlspecialchars(pj_format_input_num($sale['qty'])) ?>"
              placeholder="Contoh: 25.000 (Kg)"
              class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Qty Tons / Total Tons (NW)</label>
            <input type="text" inputmode="decimal" name="net_weight_tons" id="exportNwInput" oninput="recalcExportTotal()"
              value="<?= htmlspecialchars(pj_format_input_num($sale['net_weight_tons'], 3)) ?>"
              placeholder="Contoh: 25"
              class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Boxes / BAG</label>
            <input type="text" inputmode="decimal" name="jumlah_boxes"
              value="<?= htmlspecialchars(pj_format_input_num($sale['jumlah_boxes'], 0)) ?>"
              placeholder="Contoh: 2.500"
              class="pj-num-input w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
          </div>

          <!-- Grup FOB (Price): Unit Tons & Total Amount sesuai Performa Invoice -->
          <div class="md:col-span-3 p-4 rounded-xl bg-indigo-50/40 border border-indigo-200/80 space-y-3">
            <div class="text-xs font-bold uppercase tracking-wider text-indigo-900">
              FOB (Price)
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">Unit Tons</label>
                <input type="text" inputmode="decimal" name="harga_fob_per_ton" id="exportFobInput" oninput="recalcExportTotal()"
                  value="<?= htmlspecialchars(pj_format_input_num($sale['harga_fob_per_ton'])) ?>"
                  placeholder="Contoh: 1.650"
                  class="pj-num-input w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">Total Amount</label>
                <div class="flex gap-2">
                  <select name="mata_uang" id="exportCurrencySelect" onchange="recalcExportSummaryOnly()" class="w-24 px-2.5 py-2 border border-gray-300 bg-white rounded-xl text-sm font-mono">
                    <?php foreach (['USD', 'IDR', 'SAR', 'EUR', 'AED', 'SGD'] as $cur): ?>
                      <option value="<?= $cur ?>" <?= ($sale['mata_uang'] ?? 'USD') === $cur ? 'selected' : '' ?>><?= $cur ?></option>
                    <?php endforeach; ?>
                  </select>
                  <input type="text" inputmode="decimal" name="total_penjualan" id="exportTotalInput" oninput="onExportTotalManualInput()"
                    value="<?= htmlspecialchars(pj_format_input_num($sale['total_penjualan'], 2)) ?>"
                    placeholder="Qty Tons × Unit Tons / edit manual"
                    class="pj-num-input flex-1 px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm font-mono font-bold text-indigo-900 focus:ring-2 focus:ring-indigo-400 outline-none">
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">
                  Estimasi Kurs ke IDR (Rp / Valuta Asing) <span class="text-gray-400 font-normal">(Profit Bersih)</span>
                </label>
                <input type="text" inputmode="decimal" name="kurs_idr" id="exportKursInput" oninput="recalcExportSummaryOnly()"
                  value="<?= htmlspecialchars(pj_format_input_num($sale['kurs_idr'], 2)) ?>"
                  placeholder="Contoh: 16.000"
                  class="pj-num-input w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-400 outline-none">
              </div>
            </div>
          </div>
        </div>

        <div class="mt-5 space-y-4">
          <!-- Biaya Lainnya (Beban HPP) -->
          <?php pj_render_biaya_lainnya_section($expenses, 'recalcExportSummaryOnly'); ?>

          <!-- Ringkasan HPP Terbeban & Profit Bersih -->
          <?php pj_render_profit_summary_section(true); ?>
        </div>
      </div>

      <!-- Bagian 3: Pengiriman & Logistik Ekspor -->
      <div>
        <h2 class="text-sm font-bold uppercase tracking-wider text-gray-600 border-b pb-2 mb-4">3. Pengiriman &amp; Pelabuhan</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Pre-Carriage by</label>
            <select name="pre_carriage_by" class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm">
              <?php foreach (['SEA', 'TRUCK', 'RAIL'] as $pc): ?>
                <option value="<?= $pc ?>" <?= ($sale['pre_carriage_by'] ?? 'SEA') === $pc ? 'selected' : '' ?>><?= $pc ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Vessel / Flight No</label>
            <input type="text" name="vessel_flight_no" value="<?= htmlspecialchars((string)($sale['vessel_flight_no'] ?? '')) ?>"
              placeholder="Nama kapal / nomor penerbangan"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Kontainer Size <span class="text-gray-400 font-normal">(Opsional)</span></label>
            <select name="kontainer_size" class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm">
              <option value="">-- Pilih Ukuran Kontainer --</option>
              <option value="20 Feet" <?= ($sale['kontainer_size'] ?? '') === '20 Feet' ? 'selected' : '' ?>>20 Feet</option>
              <option value="40 Feet" <?= ($sale['kontainer_size'] ?? '') === '40 Feet' ? 'selected' : '' ?>>40 Feet</option>
            </select>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Place of Receipt</label>
            <input type="text" name="place_of_receipt" value="<?= htmlspecialchars((string)($sale['place_of_receipt'] ?? 'Mojokerto')) ?>"
              placeholder="Default: Mojokerto"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
          </div>

          <!-- Custom Dropdown Port of Loading (CRUD Inline) -->
          <div class="relative" id="portLoadingWrap">
            <label class="block text-xs font-semibold text-gray-700 mb-1">Port of Loading</label>
            <input type="hidden" name="port_of_loading" id="portLoadingVal" value="<?= htmlspecialchars((string)($sale['port_of_loading'] ?? '')) ?>">
            <button type="button" onclick="togglePortDropdown('loading')"
              class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm flex items-center justify-between text-left">
              <span id="portLoadingLabel" class="truncate"><?= htmlspecialchars(($sale['port_of_loading'] ?? '') ?: '-- Pilih Port of Loading --') ?></span>
              <span class="material-symbols-outlined text-base text-gray-500">expand_more</span>
            </button>
            <div id="portLoadingMenu" class="hidden absolute left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-lg z-30 max-h-60 overflow-y-auto divide-y divide-gray-100"></div>
          </div>

          <!-- Custom Dropdown Place of Delivery (CRUD Inline) -->
          <div class="relative" id="portDeliveryWrap">
            <label class="block text-xs font-semibold text-gray-700 mb-1">Place of Delivery</label>
            <input type="hidden" name="place_of_delivery" id="portDeliveryVal" value="<?= htmlspecialchars((string)($sale['place_of_delivery'] ?? '')) ?>">
            <button type="button" onclick="togglePortDropdown('delivery')"
              class="w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm flex items-center justify-between text-left">
              <span id="portDeliveryLabel" class="truncate"><?= htmlspecialchars(($sale['place_of_delivery'] ?? '') ?: '-- Pilih Place of Delivery --') ?></span>
              <span class="material-symbols-outlined text-base text-gray-500">expand_more</span>
            </button>
            <div id="portDeliveryMenu" class="hidden absolute left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-lg z-30 max-h-60 overflow-y-auto divide-y divide-gray-100"></div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Country of Origin</label>
            <input type="text" name="country_of_origin" value="<?= htmlspecialchars((string)($sale['country_of_origin'] ?? 'Indonesia')) ?>"
              placeholder="Default: Indonesia"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Country of Final Destination</label>
            <input type="text" name="country_final_destination" id="exportCountryDestInput"
              value="<?= htmlspecialchars((string)($sale['country_final_destination'] ?? '')) ?>"
              placeholder="Otomatis dari negara asal buyer"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm">
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Template Invoice PDF</label>
            <select name="id_template" class="pj-template-select w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm">
              <option value="">-- Background Default (template_performa_invoice.pdf) --</option>
              <?php foreach ($templates as $tpl): ?>
                <option value="<?= (int)$tpl['id'] ?>" <?= ((int)($sale['id_template'] ?? 0) === (int)$tpl['id']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars($tpl['nama_template']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>

      <!-- Bagian 4: Pembayaran, Termin & Catatan -->
      <div>
        <h2 class="text-sm font-bold uppercase tracking-wider text-gray-600 border-b pb-2 mb-4">4. Termin, Pembayaran &amp; Catatan</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Time of Delivery and Payment Term</label>
            <textarea name="delivery_payment_term" rows="3"
              placeholder="BELOW PRICE IS FOR FOB TANJUNG PERAK (SURABAYA) PORT IN INDONESIA, 50% DOWN PAYMENT..."
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm"><?= htmlspecialchars((string)($sale['delivery_payment_term'] ?? '')) ?></textarea>
          </div>
          <div class="p-4 rounded-xl bg-gray-50 border border-gray-200 space-y-3">
            <label class="block text-xs font-bold uppercase text-gray-700">Metode Pembayaran</label>
            <div class="flex items-center gap-6 text-sm">
              <label class="inline-flex items-center gap-2 font-semibold cursor-pointer">
                <input type="radio" name="metode_pembayaran" value="dp_cicilan" <?= ($sale['metode_pembayaran'] ?? 'dp_cicilan') === 'dp_cicilan' ? 'checked' : '' ?> onchange="toggleExportDpInput()">
                <span>DP / Cicilan</span>
              </label>
              <label class="inline-flex items-center gap-2 font-semibold cursor-pointer">
                <input type="radio" name="metode_pembayaran" value="lunas" <?= ($sale['metode_pembayaran'] ?? '') === 'lunas' ? 'checked' : '' ?> onchange="toggleExportDpInput()">
                <span>Lunas</span>
              </label>
            </div>
            <div id="exportDpWrap" class="<?= ($sale['metode_pembayaran'] ?? 'dp_cicilan') === 'lunas' ? 'hidden' : '' ?>">
              <label class="block text-xs font-semibold text-gray-700 mb-1">Nominal DP Awal (Sisanya dicicil di tabel pelunasan)</label>
              <input type="text" inputmode="decimal" name="dp_awal" id="exportDpInput" oninput="updateExportDpPercent()"
                value="<?= ($sale['dp_awal'] !== null && (float)$sale['dp_awal'] > 0) ? htmlspecialchars(pj_format_input_num($sale['dp_awal'], 2)) : '' ?>"
                placeholder="Contoh: 20.625"
                class="pj-num-input w-full px-3.5 py-2 border border-gray-300 bg-white rounded-xl text-sm font-mono">
              <p class="text-[11px] text-indigo-700 mt-1" id="exportDpPercentInfo">Persentase DP: -</p>
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Additional Notes / Declaration</label>
            <textarea name="additional_declaration" rows="2"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm"><?= htmlspecialchars((string)($sale['additional_declaration'] ?? '')) ?></textarea>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Notes</label>
            <textarea name="keterangan" rows="2" placeholder="Catatan internal penjualan export"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm"><?= htmlspecialchars((string)($sale['keterangan'] ?? '')) ?></textarea>
          </div>
        </div>
      </div>

      <!-- Tombol Simpan & Preview -->
      <div class="pt-4 border-t flex flex-wrap items-center justify-between gap-3">
        <a href="index.php" class="px-5 py-2.5 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-xl text-sm font-semibold">Kembali</a>
        <div class="flex flex-wrap items-center gap-2">
          <!-- <button type="button" onclick="previewPerformaInvoiceNewTab()"
            class="px-5 py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-sm font-bold shadow-sm transition inline-flex items-center gap-1.5">
            <span class="material-symbols-outlined text-base">visibility</span>
            <span>Preview Performa Invoice</span>
          </button> -->
          <?php if ($id > 0): ?>
            <a href="cetak-performa-invoice.php?id=<?= $id ?>" target="_blank"
              class="px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-sm font-bold shadow-sm transition">
              Cetak Performa Invoice
            </a>
          <?php endif; ?>
          <button type="submit" class="px-6 py-2.5 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-xl text-sm font-bold shadow-sm transition">
            Save
          </button>
        </div>
      </div>
    </form>

    <!-- Bagian Bawah: Tabel Pelunasan Export (English) -->
    <?php pj_render_pelunasan_section($conn, $sale, $templates, true, $selfUrl); ?>
  </div>
</main>

<?php pj_render_template_modal($templates, $selfUrl); ?>
<?php pj_render_num_formatter_js(); ?>

<script>
  const EXPORT_BUYERS = <?= json_encode($buyers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
  const EXPORT_BAHAN = <?= json_encode($stokBahan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
  const EXPORT_SUMBER_BY_BAHAN = <?= json_encode($sumberByBahan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '{}' ?>;
  const EXPORT_INITIAL_SUMBER_KEY = <?= json_encode($selectedSumberKey) ?>;
  const EXPORT_SAVED_SUMBER = <?= json_encode([
                                'key' => $selectedSumberKey,
                                'id_bahan' => (int)($sale['id_bahan'] ?? 0),
                                'label' => (string)($sale['sumber_detail_label'] ?? ''),
                                'tipe' => (string)($sale['sumber_detail_tipe'] ?? ''),
                                'hpp' => (float)($sale['hpp_per_satuan'] ?? 0),
                              ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  let exportSumberInitialized = false;
  let PORT_DATA = {
    loading: <?= json_encode($portsLoading, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>,
    delivery: <?= json_encode($portsDelivery, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>
  };

  function submitFormToPreviewFrame(frameName) {
    const form = document.getElementById('exportSaleForm');
    if (!form) return;

    const prevAction = form.getAttribute('action') || '';
    const prevTarget = form.getAttribute('target') || '';

    const saveFlag = form.querySelector('input[name="save_export_sale"]');
    if (saveFlag) saveFlag.disabled = true;

    let pvInp = form.querySelector('input[name="preview_post"]');
    if (!pvInp) {
      pvInp = document.createElement('input');
      pvInp.type = 'hidden';
      pvInp.name = 'preview_post';
      form.appendChild(pvInp);
    }
    pvInp.value = '1';
    pvInp.disabled = false;

    form.setAttribute('action', 'cetak-performa-invoice.php');
    form.setAttribute('target', frameName);
    form.submit();

    setTimeout(() => {
      form.setAttribute('action', prevAction);
      if (prevTarget) form.setAttribute('target', prevTarget);
      else form.removeAttribute('target');
      if (saveFlag) saveFlag.disabled = false;
      pvInp.disabled = true;
    }, 150);
  }

  function previewPerformaInvoiceNewTab() {
    submitFormToPreviewFrame('_blank');
  }

  function onExportBuyerChange() {
    const idB = document.getElementById('exportBuyerSelect')?.value || '';
    const b = EXPORT_BUYERS.find(x => String(x.id) === String(idB));
    if (!b) return;
    const countryEl = document.getElementById('exportCountryDestInput');
    const notifEl = document.getElementById('exportNotifierInput');
    const curEl = document.getElementById('exportCurrencySelect');
    if (countryEl && b.negara) countryEl.value = b.negara;
    if (notifEl && b.notifier) notifEl.value = b.notifier;
    if (curEl && b.mata_uang) curEl.value = b.mata_uang;
    if (b.pelabuhan_tujuan) {
      setPortSelection('delivery', b.pelabuhan_tujuan);
    }
  }

  function populateExportSumberSelect(idBahan, resetSelection) {
    const sel = document.getElementById('exportSumberDetailSelect');
    if (!sel) return;
    const item = EXPORT_BAHAN.find(x => String(x.id_bahan) === String(idBahan));
    const list = EXPORT_SUMBER_BY_BAHAN[String(idBahan)] || [];
    const prevVal = resetSelection ? '' : (!exportSumberInitialized ? EXPORT_INITIAL_SUMBER_KEY : (sel.value || EXPORT_INITIAL_SUMBER_KEY));
    exportSumberInitialized = true;

    if (!item) {
      sel.innerHTML = '<option value="">-- Pilih Nama Barang terlebih dahulu --</option>';
      return;
    }

    let opts = `<option value="umum">Rata-rata Umum (${pjEscHtml(item.nama_bahan)} | Stok: ${pjFormatNum(item.stok_tersedia)} ${pjEscHtml(item.satuan)} | Est. HPP: Rp ${pjFormatNum(item.hpp_per_unit, 2)}/${pjEscHtml(item.satuan)})</option>`;
    opts += list.map(src => `<option value="${pjEscHtml(src.key)}">${pjEscHtml(src.option_text)}</option>`).join('');
    if (prevVal && prevVal !== 'umum' && !list.some(s => s.key === prevVal) && EXPORT_SAVED_SUMBER.key === prevVal && String(EXPORT_SAVED_SUMBER.id_bahan) === String(idBahan)) {
      const lblFallback = EXPORT_SAVED_SUMBER.label || prevVal;
      opts += `<option value="${pjEscHtml(prevVal)}">${pjEscHtml(lblFallback)} (Sumber Tersimpan | HPP: Rp ${pjFormatNum(EXPORT_SAVED_SUMBER.hpp, 2)}/${pjEscHtml(item.satuan)})</option>`;
    }
    sel.innerHTML = opts;

    if (prevVal && [...sel.options].some(o => o.value === prevVal)) {
      sel.value = prevVal;
    } else if (list.length > 0 && resetSelection) {
      sel.value = list[0].key;
    }
  }

  let EXPORT_ACTIVE_HPP_AWAL = 0;
  let EXPORT_ACTIVE_SATUAN = 'Kg';

  function onExportSumberDetailChange() {
    const idBh = document.getElementById('exportBahanSelect')?.value || '';
    const item = EXPORT_BAHAN.find(x => String(x.id_bahan) === String(idBh));
    const srcKey = document.getElementById('exportSumberDetailSelect')?.value || 'umum';
    const list = EXPORT_SUMBER_BY_BAHAN[String(idBh)] || [];
    const src = list.find(s => s.key === srcKey);

    const hppEl = document.getElementById('exportHppLabel');
    const unitBadge = document.getElementById('exportUnitBadge');
    const lblEl = document.getElementById('exportSumberNamaLabel');

    if (src) {
      EXPORT_ACTIVE_HPP_AWAL = Number(src.hpp_per_unit || 0);
      EXPORT_ACTIVE_SATUAN = src.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(src.hpp_per_unit, 2)} / ${src.satuan}`;
      if (unitBadge) unitBadge.textContent = `(${src.satuan}, Sisa ${src.tipe_label}: ${pjFormatNum(src.sisa_stok)})`;
      if (lblEl) lblEl.textContent = `[${src.tipe_label}] ${src.label}`;
    } else if (srcKey && srcKey !== 'umum' && EXPORT_SAVED_SUMBER.key === srcKey && item) {
      EXPORT_ACTIVE_HPP_AWAL = Number(EXPORT_SAVED_SUMBER.hpp || item.hpp_per_unit || 0);
      EXPORT_ACTIVE_SATUAN = item.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(EXPORT_ACTIVE_HPP_AWAL, 2)} / ${EXPORT_ACTIVE_SATUAN}`;
      if (unitBadge) unitBadge.textContent = `(${EXPORT_ACTIVE_SATUAN}, Batch Tersimpan)`;
      if (lblEl) lblEl.textContent = EXPORT_SAVED_SUMBER.label || srcKey;
    } else if (item) {
      EXPORT_ACTIVE_HPP_AWAL = Number(item.hpp_per_unit || 0);
      EXPORT_ACTIVE_SATUAN = item.satuan || 'Kg';
      if (hppEl) hppEl.textContent = `Rp ${pjFormatNum(item.hpp_per_unit, 2)} / ${item.satuan}`;
      if (unitBadge) unitBadge.textContent = `(${item.satuan}, Total Stok: ${pjFormatNum(item.stok_tersedia)})`;
      if (lblEl) lblEl.textContent = `Stok Umum (${item.nama_bahan})`;
    } else {
      EXPORT_ACTIVE_HPP_AWAL = 0;
      EXPORT_ACTIVE_SATUAN = 'Kg';
      if (hppEl) hppEl.textContent = '-';
      if (unitBadge) unitBadge.textContent = '(Memotong Stok Bahan)';
      if (lblEl) lblEl.textContent = '-';
    }
    recalcExportSummaryOnly();
  }

  function onExportBahanChange(resetSelection = false) {
    const idBh = document.getElementById('exportBahanSelect')?.value || '';
    populateExportSumberSelect(idBh, resetSelection);
    onExportSumberDetailChange();
  }

  function onExportQtyInput() {
    const qtyVal = pjParseNum(document.getElementById('exportQtyInput')?.value || '0');
    const nwEl = document.getElementById('exportNwInput');
    if (qtyVal > 0 && nwEl && (!nwEl.value || nwEl.dataset.autoNw === '1')) {
      const nwCalc = (qtyVal >= 100) ? (qtyVal / 1000) : qtyVal;
      nwEl.value = pjFormatNum(nwCalc, 3);
      nwEl.dataset.autoNw = '1';
    }
    recalcExportTotal();
  }

  function recalcExportTotal() {
    const nw = pjParseNum(document.getElementById('exportNwInput')?.value || '0');
    const hFob = pjParseNum(document.getElementById('exportFobInput')?.value || '0');
    const totEl = document.getElementById('exportTotalInput');
    if (totEl && nw > 0 && hFob > 0) {
      totEl.value = pjFormatNum(nw * hFob, 2);
    }
    recalcExportSummaryOnly();
  }

  function onExportTotalManualInput() {
    recalcExportSummaryOnly();
  }

  function updateExportDpPercent() {
    const infoEl = document.getElementById('exportDpPercentInfo');
    if (!infoEl) return;
    const total = pjParseNum(document.getElementById('exportTotalInput')?.value || '0');
    const dp = pjParseNum(document.getElementById('exportDpInput')?.value || '0');
    if (total > 0 && dp > 0) {
      const pct = Math.round((dp / total) * 100);
      infoEl.innerHTML = `Persentase DP: <strong>${pct}%</strong> dari Total Amount`;
    } else {
      infoEl.textContent = 'Persentase DP: -';
    }
  }

  function recalcExportSummaryOnly() {
    const qty = pjParseNum(document.getElementById('exportQtyInput')?.value || '0');
    const totalPenjualan = pjParseNum(document.getElementById('exportTotalInput')?.value || '0');
    const currency = document.getElementById('exportCurrencySelect')?.value || 'USD';
    const kursIdr = pjParseNum(document.getElementById('exportKursInput')?.value || '0');
    pjUpdateProfitSummaryUI({
      qtyDikirim: qty,
      qtyTiba: 0,
      hppAwal: EXPORT_ACTIVE_HPP_AWAL,
      totalPenjualan: totalPenjualan,
      currency: currency,
      kursIdr: kursIdr,
      satuan: EXPORT_ACTIVE_SATUAN
    });
    updateExportDpPercent();
  }

  function toggleExportDpInput() {
    const val = document.querySelector('input[name="metode_pembayaran"]:checked')?.value || 'dp_cicilan';
    const wrap = document.getElementById('exportDpWrap');
    if (wrap) wrap.classList.toggle('hidden', val === 'lunas');
    updateExportDpPercent();
  }

  function setPortSelection(jenis, nama) {
    const isLoad = (jenis === 'loading');
    const valEl = document.getElementById(isLoad ? 'portLoadingVal' : 'portDeliveryVal');
    const lblEl = document.getElementById(isLoad ? 'portLoadingLabel' : 'portDeliveryLabel');
    if (valEl) valEl.value = nama || '';
    if (lblEl) lblEl.textContent = nama || (isLoad ? '-- Pilih Port of Loading --' : '-- Pilih Place of Delivery --');
  }

  function renderPortMenu(jenis) {
    const isLoad = (jenis === 'loading');
    const menu = document.getElementById(isLoad ? 'portLoadingMenu' : 'portDeliveryMenu');
    if (!menu) return;
    const rows = PORT_DATA[jenis] || [];
    const itemsHtml = rows.map(p => `
      <div class="flex items-center justify-between px-3 py-2 hover:bg-gray-50 text-xs">
        <button type="button" onclick="selectPortItem('${jenis}', '${pjEscHtml(p.nama_pelabuhan)}')" class="flex-1 text-left font-medium text-gray-800 truncate pr-2">
          ${pjEscHtml(p.nama_pelabuhan)}
        </button>
        <div class="flex items-center gap-1 shrink-0">
          <button type="button" onclick="editPortPrompt('${jenis}', ${p.id}, '${pjEscHtml(p.nama_pelabuhan)}')" class="px-1.5 py-0.5 text-blue-600 hover:bg-blue-50 rounded" title="Edit">Edit</button>
          <button type="button" onclick="deletePortItem('${jenis}', ${p.id}, '${pjEscHtml(p.nama_pelabuhan)}')" class="px-1.5 py-0.5 text-red-600 hover:bg-red-50 rounded" title="Hapus">Hapus</button>
        </div>
      </div>
    `).join('');

    const addFooter = `
      <div class="p-2 bg-gray-50">
        <button type="button" onclick="addPortPrompt('${jenis}')"
          class="w-full py-1.5 px-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-bold flex items-center justify-center gap-1">
          <span>+ Tambah Data Baru</span>
        </button>
      </div>
    `;
    menu.innerHTML = itemsHtml + addFooter;
  }

  function togglePortDropdown(jenis) {
    const menu = document.getElementById(jenis === 'loading' ? 'portLoadingMenu' : 'portDeliveryMenu');
    if (!menu) return;
    renderPortMenu(jenis);
    menu.classList.toggle('hidden');
  }

  function selectPortItem(jenis, nama) {
    setPortSelection(jenis, nama);
    document.getElementById(jenis === 'loading' ? 'portLoadingMenu' : 'portDeliveryMenu')?.classList.add('hidden');
  }

  function addPortPrompt(jenis) {
    const label = jenis === 'loading' ? 'Port of Loading' : 'Place of Delivery';
    const nama = prompt('Tambah ' + label + ' baru:');
    if (!nama || !nama.trim()) return;
    const fd = new FormData();
    fd.append('pj_ajax', 'add_port');
    fd.append('jenis', jenis);
    fd.append('nama_pelabuhan', nama.trim());
    fetch('<?= htmlspecialchars($selfUrl) ?>', {
        method: 'POST',
        body: fd
      })
      .then(r => r.json())
      .then(res => {
        if (!res || !res.ok) return alert(res?.msg || 'Gagal menambah pelabuhan.');
        PORT_DATA[jenis] = res.ports || [];
        setPortSelection(jenis, res.selected);
        renderPortMenu(jenis);
      });
  }

  function editPortPrompt(jenis, id, oldName) {
    const baru = prompt('Ubah nama pelabuhan:', oldName);
    if (!baru || !baru.trim()) return;
    const fd = new FormData();
    fd.append('pj_ajax', 'edit_port');
    fd.append('jenis', jenis);
    fd.append('id', id);
    fd.append('nama_pelabuhan', baru.trim());
    fetch('<?= htmlspecialchars($selfUrl) ?>', {
        method: 'POST',
        body: fd
      })
      .then(r => r.json())
      .then(res => {
        if (!res || !res.ok) return alert(res?.msg || 'Gagal mengubah pelabuhan.');
        PORT_DATA[jenis] = res.ports || [];
        const valEl = document.getElementById(jenis === 'loading' ? 'portLoadingVal' : 'portDeliveryVal');
        if (valEl && valEl.value === oldName) setPortSelection(jenis, res.selected);
        renderPortMenu(jenis);
      });
  }

  function deletePortItem(jenis, id, nama) {
    if (!confirm('Hapus pelabuhan "' + nama + '" dari daftar?')) return;
    const fd = new FormData();
    fd.append('pj_ajax', 'delete_port');
    fd.append('jenis', jenis);
    fd.append('id', id);
    fetch('<?= htmlspecialchars($selfUrl) ?>', {
        method: 'POST',
        body: fd
      })
      .then(r => r.json())
      .then(res => {
        if (!res || !res.ok) return;
        PORT_DATA[jenis] = res.ports || [];
        renderPortMenu(jenis);
      });
  }

  document.addEventListener('click', function(e) {
    const w1 = document.getElementById('portLoadingWrap');
    const w2 = document.getElementById('portDeliveryWrap');
    if (w1 && !w1.contains(e.target)) document.getElementById('portLoadingMenu')?.classList.add('hidden');
    if (w2 && !w2.contains(e.target)) document.getElementById('portDeliveryMenu')?.classList.add('hidden');
  });

  document.addEventListener('DOMContentLoaded', function() {
    onExportBahanChange(false);
    updateExportDpPercent();
  });
</script>

<?php include "../partials/footer.php"; ?>