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

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) {
    die("ID penjualan tidak valid.");
}

$paymentId = isset($_GET['payment_id']) ? intval($_GET['payment_id']) : 0;
$type = strtolower(trim((string)($_GET['type'] ?? '')));

$sql = "
    SELECT
        p.*,
        b.nama_buyer,
        b.alamat AS buyer_alamat,
        b.kontak AS buyer_kontak,
        b.email AS buyer_email,
        b.kota_provinsi,
        b.negara AS buyer_negara,
        bm.nama_bahan AS nama_bahan_master,
        bm.satuan AS satuan_bahan
    FROM bb_penjualan p
    LEFT JOIN bb_buyer b ON p.id_buyer = b.id
    LEFT JOIN bb_bahan_master bm ON p.id_bahan = bm.id
    WHERE p.id = ?
    LIMIT 1
";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $id);
$stmt->execute();
$sale = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$sale) {
    die("Data penjualan tidak ditemukan.");
}

$isExport = (($sale['jenis_transaksi'] ?? 'lokal') === 'export');
$currency = $sale['mata_uang'] ?: ($isExport ? 'USD' : 'IDR');
$noInv = $sale['no_invoice'] ?: ('INV-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT));
$tglInvRaw = $sale['invoice_date'] ?: ($sale['tanggal_pengiriman'] ?: ($sale['tanggal_jual'] ?: substr((string)$sale['created_at'], 0, 10)));
$totalTagihan = (float)($sale['total_penjualan'] ?? 0);
$dpAwal = (float)($sale['dp_awal'] ?? 0);

// Sync status terbaru sebelum membaca riwayat
pj_sync_status_bayar($conn, $id);

$allPayments = [];
$stPay = $conn->prepare("SELECT * FROM bb_penjualan_pembayaran WHERE id_penjualan = ? ORDER BY tanggal_bayar ASC, id ASC");
$stPay->bind_param("i", $id);
$stPay->execute();
$resPay = $stPay->get_result();
while ($pr = $resPay->fetch_assoc()) {
    $allPayments[] = $pr;
}
$stPay->close();

$stages = [];
$tahapNo = 1;
$cumulativePaid = 0.0;
$targetNomor = 1;

if ($type === 'dp' || ($paymentId === 0 && empty($allPayments) && ($dpAwal > 0 || ($sale['status_bayar'] ?? '') === 'lunas'))) {
    $nominalInit = $dpAwal > 0 ? $dpAwal : $totalTagihan;
    if ($nominalInit <= 0) {
        die($isExport ? "No payment record found." : "Belum ada catatan pembayaran untuk transaksi ini.");
    }
    $cumulativePaid = $nominalInit;
    $isLunasInit = ($totalTagihan > 0 && $cumulativePaid >= ($totalTagihan - 0.01)) || (($sale['metode_pembayaran'] ?? '') === 'lunas');
    $noKuitansi = "BKT-{$noInv}-" . ($isLunasInit && $dpAwal <= 0 ? "LUNAS" : "DP");
    $stages[] = [
        'no' => $tahapNo++,
        'is_target' => true,
        'tanggal' => date('d/m/Y', strtotime($tglInvRaw)),
        'jumlah' => $nominalInit,
        'mata_uang' => $currency,
        'keterangan' => ($isLunasInit && $dpAwal <= 0) ? ($isExport ? 'Full Settlement' : 'Pembayaran Lunas') : ($isExport ? 'Down Payment (DP)' : 'DP (Uang Muka) Awal'),
        'status_label' => $isLunasInit ? 'Paid Off' : 'Installment',
    ];
} else {
    if (empty($allPayments)) {
        die($isExport ? "No payment record found." : "Data pembayaran cicilan/pelunasan tidak ditemukan.");
    }
    if ($dpAwal > 0) {
        $cumulativePaid += $dpAwal;
        $dpLunas = ($totalTagihan > 0 && $cumulativePaid >= ($totalTagihan - 0.01));
        $stages[] = [
            'no' => $tahapNo++,
            'is_target' => false,
            'tanggal' => date('d/m/Y', strtotime($tglInvRaw)),
            'jumlah' => $dpAwal,
            'mata_uang' => $currency,
            'keterangan' => $isExport ? 'Initial DP' : 'DP (Uang Muka) Awal',
            'status_label' => $dpLunas ? 'Lunas' : 'Cicilan',
        ];
    }

    $lastIdx = count($allPayments) - 1;
    $targetIdx = null;
    foreach ($allPayments as $idx => $p) {
        if ($paymentId > 0 && (int)$p['id'] === $paymentId) {
            $targetIdx = $idx;
            break;
        }
    }
    if ($targetIdx === null) {
        $targetIdx = $lastIdx;
    }

    foreach ($allPayments as $idx => $pay) {
        $cumulativePaid += (float)$pay['jumlah'];
        $urutan = $idx + 1;
        $isTarget = ($idx === $targetIdx);
        $ketRaw = trim((string)($pay['keterangan'] ?? ''));
        $ketTampil = ($ketRaw !== '' && $ketRaw !== '-') ? $ketRaw : ($isExport ? "Payment #{$urutan}" : "Pembayaran ke-{$urutan}");
        $rowLunas = ($totalTagihan > 0 && $cumulativePaid >= ($totalTagihan - 0.01)) || (($pay['status'] ?? '') === 'lunas');
        $stages[] = [
            'no' => $tahapNo++,
            'is_target' => $isTarget,
            'tanggal' => date('d/m/Y', strtotime($pay['tanggal_bayar'])),
            'jumlah' => (float)$pay['jumlah'],
            'mata_uang' => $pay['mata_uang'] ?: $currency,
            'keterangan' => $ketTampil,
            'status_label' => $rowLunas ? 'Lunas' : 'Cicilan',
        ];
        if ($isTarget) {
            $targetNomor = $urutan;
            break;
        }
    }
    $noKuitansi = "BKT-{$noInv}-P{$targetNomor}";
}

$sisaTagihan = ($totalTagihan > 0) ? max(0.0, round($totalTagihan - $cumulativePaid, 2)) : 0.0;
$statusPelunasan = ($sisaTagihan <= 0.01 && $cumulativePaid > 0) ? 'PAY OFF' : 'UNPAID';

// Template background PDF (opsional) -> fallback background resmi
$tplId = isset($_GET['template_id']) ? intval($_GET['template_id']) : (int)($sale['id_template'] ?? 0);
$templatePdfPath = null;
if ($tplId > 0) {
    $stTpl = $conn->prepare("SELECT file_path FROM bb_invoice_template WHERE id = ? LIMIT 1");
    $stTpl->bind_param("i", $tplId);
    $stTpl->execute();
    $tplRow = $stTpl->get_result()->fetch_assoc();
    $stTpl->close();
    if ($tplRow && !empty($tplRow['file_path'])) {
        $cand = __DIR__ . '/' . $tplRow['file_path'];
        if (is_file($cand)) {
            $templatePdfPath = $cand;
        }
    }
}
if ($templatePdfPath === null && $isExport) {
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

$useFpdi = ($templatePdfPath !== null && class_exists(Fpdi::class));
$pdf = $useFpdi
    ? new Fpdi("P", "mm", "A4", true, "UTF-8", false)
    : new TCPDF("P", "mm", "A4", true, "UTF-8", false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(0, 0, 0);
$pdf->SetAutoPageBreak(false, 0);

$usingTemplateBg = false;
if ($useFpdi) {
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
    $bgImage = '../assets/img/background-invoice2.png';
    if (is_file($bgImage)) {
        $pdf->Image($bgImage, 0, 0, 210, 297, '', '', '', false, 300, '', false, false, 0, false, false, -1);
        $pdf->setPageMark();
    }
}

$pdf->SetMargins(15, $usingTemplateBg ? 48 : 15, 15);
$pdf->SetAutoPageBreak(true, $usingTemplateBg ? 38 : 12);
$pdf->SetY($usingTemplateBg ? 48 : 38);
$pdf->SetFont("helvetica", "", 8);

if ($isExport) {
    $qtyVal = $sale['net_weight_tons'] !== null && (float)$sale['net_weight_tons'] > 0
        ? (float)$sale['net_weight_tons']
        : (float)($sale['qty'] ?? ($sale['berat_jual'] ?? 0));
    $unitLbl = ($sale['net_weight_tons'] !== null && (float)$sale['net_weight_tons'] > 0) ? 'Tons' : ($sale['satuan_bahan'] ?: 'Kg');
    $unitPrice = ($sale['harga_fob_per_ton'] !== null && (float)$sale['harga_fob_per_ton'] > 0)
        ? (float)$sale['harga_fob_per_ton']
        : (float)($sale['harga_jual_per_kg'] ?? 0);
} else {
    $qtyVal = ($sale['jumlah_tiba'] !== null && (float)$sale['jumlah_tiba'] > 0)
        ? (float)$sale['jumlah_tiba']
        : (float)($sale['jumlah_dikirim'] ?? ($sale['berat_jual'] ?? 0));
    $unitLbl = $sale['satuan_bahan'] ?: 'Kg';
    $unitPrice = (float)($sale['harga_jual_per_kg'] ?? 0);
}

$titleMain = $isExport ? 'PAYMENT RECEIPT' : 'BUKTI PEMBAYARAN';
$titleSub = $isExport ? 'INSTALLMENT VOUCHER' : 'KWITANSI ANGSURAN';
$buyerExtra = !empty($sale['kota_provinsi']) ? $sale['kota_provinsi'] : ($sale['buyer_negara'] ?: '');

$headerBrandHtml = $usingTemplateBg
    ? '<table cellpadding="0" cellspacing="0"><tr><td width="55%"></td><td width="45%" align="right"><span style="font-size:14pt; font-weight:bold; color:#000078;">' . $titleMain . '</span><br><span style="font-size:7.5pt; font-weight:bold; color:#555;">' . $titleSub . '</span></td></tr></table>'
    : '<table cellpadding="0" cellspacing="0"><tr><td width="55%"><span style="font-size:9pt; font-weight:bold; color:#111;">FROM : Fayyfir</span></td><td width="45%" align="right"><span style="font-size:14pt; font-weight:bold; color:#000078;">' . $titleMain . '</span><br><span style="font-size:7.5pt; font-weight:bold; color:#555;">' . $titleSub . '</span></td></tr></table>';

$html = '
<style>
  .garis { border: 1px solid #222; border-collapse: collapse; }
</style>
' . $headerBrandHtml . '
<div style="line-height: 4px;">&nbsp;</div>

<table border="1" cellpadding="3" style="font-size: 8pt; border-collapse:collapse;">
  <tr>
    <td width="18%" class="garis"><strong>' . ($isExport ? 'RECEIVED FROM' : 'DITERIMA DARI') . ':</strong></td>
    <td width="37%" class="garis">' . htmlspecialchars($sale['nama_buyer'] ?: '-') . ($buyerExtra ? '<br>' . htmlspecialchars($buyerExtra) : '') . '</td>
    <td width="18%" class="garis"><strong>' . ($isExport ? 'RECEIPT NO' : 'NO. BUKTI') . ':</strong></td>
    <td width="27%" class="garis"><strong>' . htmlspecialchars($noKuitansi) . '</strong></td>
  </tr>
  <tr>
    <td class="garis" style="background-color:#f5f5f5;"><strong>' . ($isExport ? 'ADDRESS' : 'ALAMAT') . ':</strong></td>
    <td class="garis" style="background-color:#f5f5f5;">' . nl2br(htmlspecialchars($sale['buyer_alamat'] ?: '-')) . '</td>
    <td class="garis" style="background-color:#f5f5f5;"><strong>NO. INVOICE:</strong></td>
    <td class="garis" style="background-color:#f5f5f5;">' . htmlspecialchars($noInv) . '</td>
  </tr>
  <tr>
    <td class="garis"><strong>' . ($isExport ? 'CONTACT' : 'KONTAK') . ':</strong></td>
    <td class="garis">' . htmlspecialchars($sale['buyer_kontak'] ?: ($sale['buyer_email'] ?: '-')) . '</td>
    <td class="garis"><strong>' . ($isExport ? 'INVOICE DATE' : 'TGL INVOICE') . ':</strong></td>
    <td class="garis">' . date('d/m/Y', strtotime($tglInvRaw)) . '</td>
  </tr>
  <tr style="background-color:#000078; color:#fff;">
    <th width="45%" class="garis" align="left"><strong>' . ($isExport ? 'ITEM DESCRIPTION' : 'BARANG / PRODUK') . '</strong></th>
    <th width="18%" class="garis" align="right"><strong>QTY</strong></th>
    <th width="17%" class="garis" align="right"><strong>' . ($isExport ? 'UNIT PRICE' : 'HARGA/UNIT') . '</strong></th>
    <th width="20%" class="garis" align="right"><strong>TOTAL</strong></th>
  </tr>
  <tr>
    <td width="45%" class="garis">' . htmlspecialchars($sale['nama_bahan_master'] ?: '-') . '</td>
    <td width="18%" class="garis" align="right">' . number_format($qtyVal, 2, ',', '.') . ' ' . htmlspecialchars($unitLbl) . '</td>
    <td width="17%" class="garis" align="right">' . pj_format_money($unitPrice, $currency) . '</td>
    <td width="20%" class="garis" align="right">' . pj_format_money($totalTagihan, $currency) . '</td>
  </tr>
</table>

<div style="line-height: 6px;">&nbsp;</div>

<table border="1" cellpadding="3" style="font-size: 8pt; border-collapse:collapse;">
  <thead>
    <tr style="background-color:#000078; color:#fff;">
      <th class="garis" align="center" width="20%"><strong>' . ($isExport ? 'DATE' : 'TANGGAL') . '</strong></th>
      <th class="garis" align="right" width="24%"><strong>' . ($isExport ? 'AMOUNT PAID' : 'NOMINAL BAYAR') . '</strong></th>
      <th class="garis" align="left" width="38%"><strong>' . ($isExport ? 'REMARKS' : 'KETERANGAN') . '</strong></th>
      <th class="garis" align="center" width="18%"><strong>STATUS</strong></th>
    </tr>
  </thead>
  <tbody>';

foreach ($stages as $stg) {
    $bg = $stg['is_target'] ? 'background-color:#eef4ff;' : '';
    $bs = $stg['is_target'] ? '<strong>' : '';
    $be = $stg['is_target'] ? '</strong>' : '';
    $stColor = ($stg['status_label'] === 'Lunas') ? '#047857' : '#b45309';

    $html .= '
    <tr style="' . $bg . '">
      <td class="garis" align="center" width="20%">' . $bs . $stg['tanggal'] . $be . '</td>
      <td class="garis" align="right" width="24%">' . $bs . pj_format_money($stg['jumlah'], $stg['mata_uang']) . $be . '</td>
      <td class="garis" align="left" width="38%">' . $bs . htmlspecialchars($stg['keterangan']) . $be . '</td>
      <td class="garis" align="center" width="18%"><strong style="color:' . $stColor . ';">' . htmlspecialchars($stg['status_label']) . '</strong></td>
    </tr>';
}

$html .= '
  </tbody>
</table>

<div style="line-height: 6px;">&nbsp;</div>

<table border="1" cellpadding="3.5" style="font-size: 8pt; border-collapse:collapse;">
  <thead>
    <tr style="background-color:#000078; color:#fff;">
      <th colspan="2" width="100%" align="left"><strong>' . ($isExport ? 'PAYMENT SUMMARY & REMAINING BALANCE' : 'REKAPITULASI PEMBAYARAN & SISA TAGIHAN') . '</strong></th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td width="68%" class="garis">' . ($isExport ? 'Total Invoice Amount' : 'Total Nilai Tagihan Pesanan (Invoice)') . '</td>
      <td width="32%" class="garis" align="right">' . pj_format_money($totalTagihan, $currency) . '</td>
    </tr>
    <tr>
      <td width="68%" class="garis">' . ($isExport ? 'Total Paid (to Date)' : 'Total Telah Dibayar (s/d Pembayaran Ini)') . '</td>
      <td width="32%" class="garis" align="right" style="color:#000078; font-weight:bold;">' . pj_format_money($cumulativePaid, $currency) . '</td>
    </tr>
    <tr style="background-color:' . ($sisaTagihan <= 0.01 ? '#e6f4ea' : '#fce8e6') . ';">
      <td width="68%" class="garis"><strong style="color:' . ($sisaTagihan <= 0.01 ? '#006600' : '#cc0000') . ';">' . ($isExport ? 'REMAINING BALANCE' : 'SISA TAGIHAN SETELAH PEMBAYARAN INI') . '</strong></td>
      <td width="32%" class="garis" align="right"><strong style="font-size:8.5pt; color:' . ($sisaTagihan <= 0.01 ? '#006600' : '#cc0000') . ';">' . pj_format_money($sisaTagihan, $currency) . '</strong></td>
    </tr>
    <tr>
      <td width="68%" class="garis">' . ($isExport ? 'Current Status' : 'Status Tagihan Saat Ini') . '</td>
      <td width="32%" class="garis" align="right"><strong style="color:' . ($statusPelunasan === 'LUNAS' ? '#006600' : '#d97706') . ';">' . $statusPelunasan . '</strong></td>
    </tr>
  </tbody>
</table>
';

if (ob_get_length()) {
    ob_clean();
}
$outputMode = (isset($_GET['download']) && $_GET['download'] == '1') ? 'D' : 'I';
$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Bukti_Pembayaran_" . preg_replace('/[^A-Za-z0-9_\-]/', '_', $noInv) . ".pdf", $outputMode);
