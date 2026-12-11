<?php
session_start();
require_once("../../tcpdf/tcpdf.php");
if (file_exists("../../tcpdf/fpdi.php")) {
  require_once("../../tcpdf/fpdi.php");
} elseif (file_exists("../../../tcpdf/fpdi.php")) {
  require_once("../../../tcpdf/fpdi.php");
}
require "../../config.php";
$conn = $conn2;
require "../includes/helpers.php";
require_once __DIR__ . "/_penjualan_helper.php";

use setasign\Fpdi\Tcpdf\Fpdi;

if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login");
  exit();
}

$isPostPreview = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['preview_post'] ?? '') === '1');
$id = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;
$mode = (($_REQUEST['mode'] ?? '') === 'billing') ? 'billing' : 'pi';

// Cek template custom pilihan user bila ada (akan dirender sebagai background FPDI di bawah)
$tplId = isset($_REQUEST['id_template']) ? intval($_REQUEST['id_template']) : (isset($_REQUEST['template_id']) ? intval($_REQUEST['template_id']) : 0);

$d = [];
$payments = [];
$summary = ['total_tagihan' => 0.0, 'total_bayar' => 0.0, 'sisa_tagihan' => 0.0, 'status_bayar' => 'belum_lunas'];

if ($isPostPreview) {
  // Bangun data preview langsung dari input form (belum disimpan pun tetap bisa preview)
  $idBuyer = pj_norm_int($_POST['id_buyer'] ?? '');
  $idBahan = pj_norm_int($_POST['id_bahan'] ?? '');
  $idBank = pj_norm_int($_POST['id_bank'] ?? '');

  $buyerRow = [];
  if ($idBuyer) {
    $stB = $conn->prepare("SELECT * FROM bb_buyer WHERE id = ? LIMIT 1");
    $stB->bind_param("i", $idBuyer);
    $stB->execute();
    $buyerRow = $stB->get_result()->fetch_assoc() ?: [];
    $stB->close();
  }
  $bahanRow = [];
  if ($idBahan) {
    $stBh = $conn->prepare("SELECT nama_bahan, satuan FROM bb_bahan_master WHERE id = ? LIMIT 1");
    $stBh->bind_param("i", $idBahan);
    $stBh->execute();
    $bahanRow = $stBh->get_result()->fetch_assoc() ?: [];
    $stBh->close();
  }
  $bankRow = [];
  if ($idBank) {
    $stBk = $conn->prepare("SELECT * FROM bb_data_bank WHERE id = ? LIMIT 1");
    $stBk->bind_param("i", $idBank);
    $stBk->execute();
    $bankRow = $stBk->get_result()->fetch_assoc() ?: [];
    $stBk->close();
  }

  $qtyPost = pj_norm_num($_POST['qty'] ?? '');
  $nwPost = pj_norm_num($_POST['net_weight_tons'] ?? '');
  $fobPost = pj_norm_num($_POST['harga_fob_per_ton'] ?? '');
  $hargaSatuanPost = pj_norm_num($_POST['harga_jual_per_kg'] ?? '');
  $totalPost = pj_norm_num($_POST['total_penjualan'] ?? '');
  if ($totalPost === null || $totalPost <= 0) {
    if ($nwPost !== null && $nwPost > 0 && $fobPost !== null && $fobPost > 0) {
      $totalPost = round($nwPost * $fobPost, 2);
    } elseif ($qtyPost !== null && $qtyPost > 0 && $hargaSatuanPost !== null && $hargaSatuanPost > 0) {
      $totalPost = round($qtyPost * $hargaSatuanPost, 2);
    }
  }
  $dpPost = (($_POST['metode_pembayaran'] ?? 'dp_cicilan') === 'lunas')
    ? (float)($totalPost ?? 0)
    : (float)(pj_norm_num($_POST['dp_awal'] ?? '') ?? 0);

  $d = [
    'id' => $id,
    'no_invoice' => pj_norm_str($_POST['no_invoice'] ?? ''),
    'invoice_date' => pj_norm_str($_POST['invoice_date'] ?? ''),
    'exporter_ref' => pj_norm_str($_POST['exporter_ref'] ?? ''),
    'buyer_order_no' => pj_norm_str($_POST['buyer_order_no'] ?? ''),
    'buyer_order_date' => pj_norm_str($_POST['buyer_order_date'] ?? ''),
    'hs_code' => pj_norm_str($_POST['hs_code'] ?? ''),
    'detail_packaging' => pj_norm_str($_POST['detail_packaging'] ?? ''),
    'qty' => $qtyPost,
    'jumlah_boxes' => pj_norm_int($_POST['jumlah_boxes'] ?? ''),
    'dimension_size' => pj_norm_str($_POST['dimension_size'] ?? ''),
    'net_weight_tons' => $nwPost,
    'kontainer_size' => pj_norm_str($_POST['kontainer_size'] ?? ''),
    'notifier_override' => pj_norm_str($_POST['notifier_override'] ?? ''),
    'pre_carriage_by' => pj_norm_str($_POST['pre_carriage_by'] ?? ''),
    'vessel_flight_no' => pj_norm_str($_POST['vessel_flight_no'] ?? ''),
    'place_of_receipt' => pj_norm_str($_POST['place_of_receipt'] ?? ''),
    'port_of_loading' => pj_norm_str($_POST['port_of_loading'] ?? ''),
    'place_of_delivery' => pj_norm_str($_POST['place_of_delivery'] ?? ''),
    'country_of_origin' => pj_norm_str($_POST['country_of_origin'] ?? ''),
    'country_final_destination' => pj_norm_str($_POST['country_final_destination'] ?? ''),
    'harga_jual_per_kg' => $hargaSatuanPost,
    'harga_fob_per_ton' => $fobPost,
    'total_penjualan' => $totalPost,
    'mata_uang' => strtoupper(trim((string)($_POST['mata_uang'] ?? 'USD'))) ?: 'USD',
    'dp_awal' => $dpPost,
    'delivery_payment_term' => pj_norm_str($_POST['delivery_payment_term'] ?? ''),
    'additional_declaration' => pj_norm_str($_POST['additional_declaration'] ?? ''),
    'keterangan' => pj_norm_str($_POST['keterangan'] ?? ''),
    'nama_buyer' => $buyerRow['nama_buyer'] ?? '-',
    'buyer_email' => $buyerRow['email'] ?? '-',
    'buyer_kontak' => $buyerRow['kontak'] ?? '-',
    'buyer_alamat' => $buyerRow['alamat'] ?? '',
    'buyer_negara' => $buyerRow['negara'] ?? '',
    'buyer_port' => $buyerRow['pelabuhan_tujuan'] ?? '',
    'buyer_notifier' => $buyerRow['notifier'] ?? '',
    'nama_bahan' => $bahanRow['nama_bahan'] ?? '-',
    'satuan_bahan' => $bahanRow['satuan'] ?? 'Kg',
    'bank_company' => $bankRow['company_name'] ?? 'PT. Alsharif Jaya Grup',
    'usd_account_number' => $bankRow['usd_account_number'] ?? '',
    'swift_code' => $bankRow['swift_code'] ?? '',
    'bank_name' => $bankRow['bank_name'] ?? '',
    'branch_bank' => $bankRow['branch_bank'] ?? '',
  ];

  $summary = [
    'total_tagihan' => (float)($totalPost ?? 0),
    'total_bayar' => $dpPost,
    'sisa_tagihan' => max(0.0, (float)($totalPost ?? 0) - $dpPost),
    'status_bayar' => ((float)($totalPost ?? 0) > 0 && $dpPost >= (float)$totalPost) ? 'lunas' : 'belum_lunas',
  ];
} else {
  if ($id <= 0) {
    die("Invalid sale ID.");
  }
  $sql = "
        SELECT
            p.*,
            b.nama_buyer, b.email AS buyer_email, b.kontak AS buyer_kontak, b.alamat AS buyer_alamat,
            b.negara AS buyer_negara, b.pelabuhan_tujuan AS buyer_port, b.notifier AS buyer_notifier,
            bm.nama_bahan, bm.satuan AS satuan_bahan,
            bk.company_name AS bank_company, bk.usd_account_number, bk.swift_code, bk.bank_name, bk.branch_bank
        FROM bb_penjualan p
        LEFT JOIN bb_buyer b ON p.id_buyer = b.id
        LEFT JOIN bb_bahan_master bm ON p.id_bahan = bm.id
        LEFT JOIN bb_data_bank bk ON p.id_bank = bk.id
        WHERE p.id = ?
        LIMIT 1
    ";
  $st = $conn->prepare($sql);
  $st->bind_param("i", $id);
  $st->execute();
  $d = $st->get_result()->fetch_assoc();
  $st->close();

  if (!$d) {
    die("Export sale record not found.");
  }

  $summary = pj_sync_status_bayar($conn, $id);
  $stPay = $conn->prepare("SELECT * FROM bb_penjualan_pembayaran WHERE id_penjualan = ? ORDER BY tanggal_bayar ASC, id ASC");
  $stPay->bind_param("i", $id);
  $stPay->execute();
  $resPay = $stPay->get_result();
  while ($pr = $resPay->fetch_assoc()) {
    $payments[] = $pr;
  }
  $stPay->close();
}

$currency = $d['mata_uang'] ?: 'USD';
$noInv = $d['no_invoice'] ?: ('PI-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT));
$invDate = !empty($d['invoice_date']) ? date('d/m/Y', strtotime($d['invoice_date'])) : date('d/m/Y');
$buyerOrderStr = trim(($d['buyer_order_no'] ?: '') . (!empty($d['buyer_order_date']) ? (' / ' . date('d/m/Y', strtotime($d['buyer_order_date']))) : ''));
$notifierText = $d['notifier_override'] ?: ($d['buyer_notifier'] ?: '');
$destCountry = $d['country_final_destination'] ?: ($d['buyer_negara'] ?: '');
$placeDelivery = $d['place_of_delivery'] ?: ($d['buyer_port'] ?: '');

$qtyTons = $d['net_weight_tons'] !== null ? (float)$d['net_weight_tons'] : ((float)($d['qty'] ?? 0));
$unitPrice = ($d['harga_fob_per_ton'] !== null && (float)$d['harga_fob_per_ton'] > 0)
  ? (float)$d['harga_fob_per_ton']
  : (float)($d['harga_jual_per_kg'] ?? 0);
$totalAmount = (float)($d['total_penjualan'] ?? 0);
$dpAwal = (float)($d['dp_awal'] ?? 0);
$remaining = max(0.0, $summary['sisa_tagihan']);
$bankCompany = $d['bank_company'] ?: 'PT. Alsharif Jaya Grup';

// Cari path template_performa_invoice.pdf atau template custom PDF
$templatePdfPath = null;
if ($tplId > 0) {
  $stTpl = $conn->prepare("SELECT file_path FROM bb_invoice_template WHERE id = ? LIMIT 1");
  $stTpl->bind_param("i", $tplId);
  $stTpl->execute();
  $tplRow = $stTpl->get_result()->fetch_assoc();
  $stTpl->close();
  if ($tplRow && !empty($tplRow['file_path'])) {
    $cand = __DIR__ . '/' . $tplRow['file_path'];
    if (is_file($cand)) $templatePdfPath = $cand;
  }
}
if ($templatePdfPath === null) {
  foreach (
    [
      __DIR__ . '/../assets/template_performa_invoice.pdf',
      __DIR__ . '/../../../../../template_performa_invoice.pdf',
    ] as $candPath
  ) {
    if (is_file($candPath)) {
      $templatePdfPath = $candPath;
      break;
    }
  }
}

$pdf = new Fpdi("P", "mm", "A4", true, "UTF-8", false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(0, 0, 0);
$pdf->SetAutoPageBreak(false, 0);

$usingTemplateBg = false;
if ($templatePdfPath !== null) {
  try {
    $pdf->setSourceFile($templatePdfPath);
    $tplIdx = $pdf->importPage(1);
    $pdf->AddPage();
    $pdf->useTemplate($tplIdx, 0, 0, 210, 297);
    $pdf->setPageMark();
    $usingTemplateBg = true;
  } catch (\Throwable $e) {
    $usingTemplateBg = false;
  }
}

if (!$usingTemplateBg) {
  $pdf->AddPage();
}

// Area aman template_performa_invoice.pdf:
// Top header + "PERFORMA INVOICE" title berada di Y=0..47mm; stempel & footer berada di Y=228..297mm.
$pdf->SetMargins(9, $usingTemplateBg ? 48 : 12, 9);
$pdf->SetAutoPageBreak(true, $usingTemplateBg ? 46 : 12);
$pdf->SetY($usingTemplateBg ? 48 : 12);
$pdf->SetFont("helvetica", "", 7.5);

$headerHtml = '';
if (!$usingTemplateBg) {
  $headerHtml = '
    <table cellpadding="3" style="width:100%;">
      <tr>
        <td align="center" style="border-bottom: 2px solid #b48a1e;">
          <span style="font-size:13pt; font-weight:bold;">' . htmlspecialchars(strtoupper($bankCompany)) . '</span><br>
          <span style="font-size:8pt; color:#555;">TRADING - EXPORT - IMPORT | INDONESIA</span>
        </td>
      </tr>
    </table>
    <div style="text-align:center; font-size:11pt; font-weight:bold; margin:4px 0;">' . ($mode === 'billing' ? 'COMMERCIAL / BILLING INVOICE' : 'PERFORMA INVOICE') . '</div>';
} elseif ($mode === 'billing') {
  $headerHtml = '<div style="text-align:center; font-size:9pt; font-weight:bold; color:#333; margin-bottom:2px;">(BILLING / SETTLEMENT STATEMENT)</div>';
}

$paymentsHtml = '';
if ($mode === 'billing' && !empty($payments)) {
  $paymentsHtml .= '<br><strong>Payment History:</strong>
    <table cellpadding="2" border="1" style="border-collapse:collapse; font-size:7pt;">
      <tr style="background-color:#f3f4f6; font-weight:bold;">
        <th>Date</th><th>Status</th><th align="right">Amount</th><th>Notes</th>
      </tr>';
  foreach ($payments as $p) {
    $stLabel = (($p['status'] ?? '') === 'lunas' || ($p['jenis_bayar'] ?? '') === 'pelunasan') ? 'LUNAS' : 'CICILAN';
    $paymentsHtml .= '<tr>
          <td>' . date('d/m/Y', strtotime($p['tanggal_bayar'])) . '</td>
          <td>' . $stLabel . '</td>
          <td align="right">' . pj_format_money((float)$p['jumlah'], $p['mata_uang'] ?: $currency) . '</td>
          <td>' . htmlspecialchars($p['keterangan'] ?: '-') . '</td>
        </tr>';
  }
  $paymentsHtml .= '</table>';
}

$html = $headerHtml . '
<style>
  .tbl { border-collapse: collapse; width: 100%; }
  .cell { border: 0.7px solid #222; padding: 2.5px 4px; vertical-align: top; }
  .lbl { font-weight: bold; font-size: 7pt; }
</style>
<br><br>
<table class="tbl" cellpadding="2.5" style="font-size:7.3pt;">
  <tr>
    <td class="cell" width="52%" rowspan="2">
      <span class="lbl">Exporter :</span><br>
      <strong>' . htmlspecialchars($bankCompany) . '</strong><br>
      Perkantoran Cempaka Putih, Jl. Let.Jend.Suprapto No.160 Blok A9<br>
      Kel. Cempaka Putih, Kec. Kemayoran, Jakarta Pusat, DKI Jakarta<br>
      <a href="mailto:Alsharif25group@gmail.com">Alsharif25group@gmail.com</a><br>
      081290004460
    </td>
    <td class="cell" width="24%">
      <span class="lbl">Invoice No</span><br>
      <strong>' . htmlspecialchars($noInv) . '</strong>
    </td>
    <td class="cell" width="24%">
      <span class="lbl">Date</span><br>
      <strong>' . htmlspecialchars($invDate) . '</strong>
    </td>
  </tr>
  <tr>
    <td class="cell">
      <span class="lbl">Exporter\'s Ref :</span><br>
      ' . htmlspecialchars($d['exporter_ref'] ?: '-') . '
    </td>
    <td class="cell">
      <span class="lbl">Buyer Order No. &amp; Date</span><br>
      ' . htmlspecialchars($buyerOrderStr ?: '-') . '
    </td>
  </tr>
  <tr>
    <td class="cell">
      <span class="lbl">Buyer / Consignee :</span>
      <strong>' . htmlspecialchars($d['nama_buyer'] ?: '-') . '</strong><br>
      ' . nl2br(htmlspecialchars($d['buyer_alamat'] ?: $destCountry)) . '<br>
      Email : ' . htmlspecialchars($d['buyer_email'] ?: '-') . ' | Mobile : ' . htmlspecialchars($d['buyer_kontak'] ?: '-') . '
    </td>
    <td class="cell" colspan="2">
      <span class="lbl">( NOTIFIER 2 )</span><br>
      ' . nl2br(htmlspecialchars($notifierText ?: '-')) . '
    </td>
  </tr>
</table>

<table class="tbl" cellpadding="2.5" style="font-size:7.3pt;">
  <tr>
    <td class="cell" width="26%"><span class="lbl">Pre-Carriage by</span><br>' . htmlspecialchars($d['pre_carriage_by'] ?: 'SEA') . '</td>
    <td class="cell" width="26%"><span class="lbl">Place of Receipt by pre-Carrier</span><br>' . htmlspecialchars($d['place_of_receipt'] ?: 'Mojokerto') . '</td>
    <td class="cell" width="24%"><span class="lbl">Country of Origin of Goods</span><br>' . htmlspecialchars($d['country_of_origin'] ?: 'INDONESIA') . '</td>
    <td class="cell" width="24%"><span class="lbl">Country of Final Destination</span><br>' . htmlspecialchars($destCountry ?: '-') . '</td>
  </tr>
  <tr>
    <td class="cell"><span class="lbl">Vessel / Flight No</span><br>' . htmlspecialchars($d['vessel_flight_no'] ?: '-') . (!empty($d['kontainer_size']) ? ' (' . htmlspecialchars($d['kontainer_size']) . ')' : '') . '</td>
    <td class="cell"><span class="lbl">Port of Loading</span><br>' . htmlspecialchars($d['port_of_loading'] ?: '-') . '</td>
    <td class="cell" colspan="2" rowspan="2">
      <span class="lbl">Time of Delivery and Payment Term :</span><br>' . nl2br(htmlspecialchars($d['delivery_payment_term'] ?: '-')) . '
    </td>
  </tr>
  <tr>
    <td class="cell" colspan="2"><span class="lbl">Place of Delivery</span><br>' . htmlspecialchars($placeDelivery ?: '-') . '</td>
  </tr>
<tr>
<td class="cell" colspan="4">
<span class="lbl">Detail Packaging :</span><br><span>' . htmlspecialchars($d['nama_bahan'] ?: '-') . '</span><br>
' . nl2br(htmlspecialchars($d['detail_packaging'] ?: '-')) . '
</td>
</tr>
</table>

<table class="tbl" cellpadding="2.5" style="font-size:7.3pt;">
  <tr style="font-weight:bold; text-align:center;">
    <th class="cell" width="5%" rowspan="2">No</th>
    <th class="cell" width="29%" rowspan="2">Buyer Item</th>
    <th class="cell" width="11%" rowspan="2">Dimension</th>
    <th class="cell" width="9%" rowspan="2">Qty Tons</th>
    <th class="cell" width="26%" colspan="2">FOB (Price)</th>
    <th class="cell" width="10%" rowspan="2">Boxes/ BAG</th>
    <th class="cell" width="10%">Total Tons</th>
  </tr>
  <tr style="font-weight:bold; text-align:center;">
    <th class="cell" width="12%">Unit Tons</th>
    <th class="cell" width="14%">Total Amount</th>
    <th class="cell" width="10%">NW</th>
  </tr>
  <tr>
    <td class="cell" width="5%" align="center">1</td>
    <td class="cell" width="29%">' . htmlspecialchars($d['nama_bahan'] ?: '-') . '</td>
    <td class="cell" width="11%" align="center">' . htmlspecialchars($d['dimension_size'] ?: '-') . '</td>
    <td class="cell" width="9%" align="right">' . ($d['net_weight_tons'] !== null ? number_format((float)$d['net_weight_tons'], 2, '.', ',') : '-') . '</td>
    <td class="cell" width="12%" align="right">' . ($unitPrice > 0 ? pj_format_money($unitPrice, $currency) : '-') . '</td>
    <td class="cell" width="14%" align="right"><strong>' . ($totalAmount > 0 ? pj_format_money($totalAmount, $currency) : '-') . '</strong></td>
    <td class="cell" width="10%" align="right">' . ($d['jumlah_boxes'] !== null ? number_format((int)$d['jumlah_boxes'], 0, '.', ',') : '-') . '</td>
    <td class="cell" width="10%" align="right">' . ($qtyTons > 0 ? number_format($qtyTons, 2, '.', ',') : '-') . '</td>
  </tr>
  <tr style="font-weight:bold;">
    <td class="cell" width="5%" align="center">Total</td>
    <td class="cell" width="29%"></td>
    <td class="cell" width="11%" align="center">-</td>
    <td class="cell" width="9%" align="right">' . ($qtyTons > 0 ? number_format($qtyTons, 2, '.', ',') : '-') . '</td>
    <td class="cell" width="12%" align="center">-</td>
    <td class="cell" width="14%" align="right">' . pj_format_money($totalAmount, $currency) . '</td>
    <td class="cell" width="10%" align="center">-</td>
    <td class="cell" width="10%" align="right">' . ($qtyTons > 0 ? number_format($qtyTons, 2, '.', ',') : '-') . '</td>
  </tr>
</table>

<table class="tbl" cellpadding="3" style="font-size:7.3pt;">
  <tr>
    <td class="cell" width="54%">
      <span class="lbl">BANK DETAIL :</span><br>
      Company Name : ' . htmlspecialchars($d['bank_company'] ?: '-') . '<br>
      USD Account Number : ' . htmlspecialchars($d['usd_account_number'] ?: '-') . '<br>
      Swift Code Bank : ' . htmlspecialchars($d['swift_code'] ?: '-') . '<br>
      Bank Name : ' . htmlspecialchars($d['bank_name'] ?: '-') . '<br>
      Branch Bank : ' . htmlspecialchars($d['branch_bank'] ?: '-') . '<br><br>
      <strong>Net Weight :</strong> ' . ($qtyTons > 0 ? number_format($qtyTons, 2, '.', ',') . ' Tons' : '-') . ' &nbsp;&nbsp; <strong>HS Code :</strong> ' . htmlspecialchars($d['hs_code'] ?: '-') . '<br>
      <span class="lbl">DECLARATION :</span><br>
      ' . nl2br(htmlspecialchars($d['additional_declaration'] ?: '-')) . '
    </td>
    <td class="cell" width="46%">
      <span class="lbl">Payment Term :</span><br>
      Total Amount : <strong>' . pj_format_money($totalAmount, $currency) . '</strong><br>
      Down Payment (DP) : ' . (($totalAmount > 0 && $dpAwal > 0) ? ((int)round(($dpAwal / $totalAmount) * 100) . '% ') : '') . pj_format_money($dpAwal, $currency) . '<br>
      Total Paid : <strong>' . pj_format_money($summary['total_bayar'], $currency) . '</strong><br>
      Remaining Payment : <strong>' . ($summary['status_bayar'] === 'lunas' ? 'SETTLED / PAID' : ((($totalAmount > 0 && $remaining > 0) ? ((int)round(($remaining / $totalAmount) * 100) . '% ') : '') . pj_format_money($remaining, $currency))) . '</strong><br>
      ' . $paymentsHtml . '
      ' . (!empty($d['keterangan']) ? '<br><strong>Notes:</strong> ' . nl2br(htmlspecialchars($d['keterangan'])) : '') . '
    </td>
  </tr>
</table>
';

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Performa_Invoice_" . preg_replace('/[^A-Za-z0-9_\-]/', '_', $noInv) . ".pdf", "I");
