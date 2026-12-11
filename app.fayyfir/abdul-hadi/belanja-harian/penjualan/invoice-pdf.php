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

$sql = "
    SELECT
        p.*,
        b.nama_buyer,
        b.alamat AS buyer_alamat,
        b.kontak AS buyer_kontak,
        b.kota_provinsi,
        COALESCE(bm.nama_bahan, (
            SELECT bm2.nama_bahan
            FROM bb_pembelian_awal pa2
            LEFT JOIN bb_bahan_master bm2 ON bm2.id = pa2.id_bahan
            WHERE pa2.status = 'siap_jual'
            LIMIT 1
        )) AS nama_bahan_tampil,
        COALESCE(bm.satuan, 'Kg') AS satuan_bahan
    FROM bb_penjualan p
    LEFT JOIN bb_buyer b ON p.id_buyer = b.id
    LEFT JOIN bb_bahan_master bm ON p.id_bahan = bm.id
    WHERE p.id = ?
    LIMIT 1
";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $id);
$stmt->execute();
$data = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$data) {
    die("Data penjualan tidak ditemukan.");
}

$tplId = isset($_GET['template_id']) ? intval($_GET['template_id']) : (int)($data['id_template'] ?? 0);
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

$paySummary = pj_sync_status_bayar($conn, $id);
$currency = $data['mata_uang'] ?: 'IDR';
$qtyKirim = (float)($data['jumlah_dikirim'] ?? 0);
$qtyTiba = (float)($data['jumlah_tiba'] ?? 0);
$qtyVal = ($qtyTiba > 0) ? $qtyTiba : (float)($data['jumlah_dikirim'] ?? ($data['berat_jual'] ?? 0));
$unitPrice = (float)($data['harga_jual_per_kg'] ?? 0);
$grandTotal = (float)($data['total_penjualan'] ?? 0);
$dpAwal = (float)($data['dp_awal'] ?? 0);
$tglCetak = $data['tanggal_pengiriman'] ?: ($data['tanggal_jual'] ?: date('Y-m-d'));
$noInv = $data['no_invoice'] ?: ('INV-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT));
$statusInvLabel = ($paySummary['status_bayar'] === 'lunas') ? 'LUNAS' : 'BELUM LUNAS';

$payments = [];
$stPay = $conn->prepare("SELECT * FROM bb_penjualan_pembayaran WHERE id_penjualan = ? ORDER BY tanggal_bayar ASC, id ASC");
$stPay->bind_param("i", $id);
$stPay->execute();
$resPay = $stPay->get_result();
while ($pr = $resPay->fetch_assoc()) {
    $payments[] = $pr;
}
$stPay->close();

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
    $bg_image = '../assets/img/background-invoice2.png';
    if (is_file($bg_image)) {
        $pdf->Image($bg_image, 0, 0, 210, 297, '', '', '', false, 300, '', false, false, 0, false, false, -1);
        $pdf->setPageMark();
    }
}

$pdf->SetMargins(15, $usingTemplateBg ? 48 : 15, 15);
$pdf->SetAutoPageBreak(true, $usingTemplateBg ? 38 : 12);
$pdf->SetY($usingTemplateBg ? 48 : 38);
$pdf->SetFont("helvetica", "", 9.5);

$payRowsHtml = '';
if ($dpAwal > 0 || !empty($payments)) {
    $payRowsHtml .= '<br><br><strong>RIWAYAT PEMBAYARAN / PELUNASAN</strong><br>
    <table cellpadding="4" border="1" style="border-collapse:collapse; font-size:9pt;">
      <thead>
        <tr style="background-color:#f3f4f6; font-weight:bold;">
          <th width="20%">Tanggal</th>
          <th width="18%">Status</th>
          <th width="27%" align="right">Nominal</th>
          <th width="35%">Keterangan</th>
        </tr>
      </thead><tbody>';
    if ($dpAwal > 0) {
        $dpStatus = ($grandTotal > 0 && $dpAwal >= ($grandTotal - 0.01)) ? 'LUNAS' : 'CICILAN (DP)';
        $payRowsHtml .= '<tr>
          <td width="20%">' . date('d/m/Y', strtotime($tglCetak)) . '</td>
          <td width="18%">' . $dpStatus . '</td>
          <td width="27%" align="right">' . pj_format_money($dpAwal, $currency) . '</td>
          <td width="35%">DP Awal</td>
        </tr>';
    }
    foreach ($payments as $pay) {
        $stLabel = (($pay['status'] ?? '') === 'lunas' || ($pay['jenis_bayar'] ?? '') === 'pelunasan') ? 'LUNAS' : 'CICILAN';
        $payRowsHtml .= '<tr>
          <td width="20%">' . date('d/m/Y', strtotime($pay['tanggal_bayar'])) . '</td>
          <td width="18%">' . $stLabel . '</td>
          <td width="27%" align="right">' . pj_format_money((float)$pay['jumlah'], $pay['mata_uang'] ?: $currency) . '</td>
          <td width="35%">' . htmlspecialchars($pay['keterangan'] ?: '-') . '</td>
        </tr>';
    }
    $payRowsHtml .= '</tbody></table>';
}

$qtySubNote = ($qtyKirim > 0 && $qtyTiba > 0 && abs($qtyKirim - $qtyTiba) > 0.001)
    ? '<br><span style="font-size:8pt; color:#555;">(Dikirim: ' . number_format($qtyKirim, 0, ',', '.') . ' ' . htmlspecialchars($data['satuan_bahan']) . ')</span>'
    : '';

$headerTitleHtml = $usingTemplateBg
    ? '<table><tr><td></td><td align="right"><span style="color:#000078; font-size:16pt; font-weight:bold;">INVOICE PENAGIHAN</span></td></tr></table><br>'
    : '<table><tr><td><span style="color:#000; font-size:10pt; font-weight:bold;">FROM : Fayyfir</span></td><td align="right"><span style="color:#FFC000; font-size:24pt; font-weight:bold;">INVOICE</span></td></tr></table><br><br>';

$html = '
<style>
  .garis { border: 1px solid #d1d5db; border-collapse: collapse; }
</style>
' . $headerTitleHtml . '
<table cellpadding="4" cellspacing="0" border="1" style="border-collapse:collapse; font-size:9pt;">
  <tr>
    <td width="18%" style="background-color:#f3f4f6;"><strong>BUYER:</strong></td>
    <td width="32%">' . htmlspecialchars($data['nama_buyer'] ?: '-') . (!empty($data['kota_provinsi']) ? '<br>' . htmlspecialchars($data['kota_provinsi']) : '') . (!empty($data['buyer_kontak']) ? '<br>Telp: ' . htmlspecialchars($data['buyer_kontak']) : '') . '</td>
    <td width="20%" style="background-color:#f3f4f6;"><strong>INVOICE NO:</strong></td>
    <td width="30%"><strong>' . htmlspecialchars($noInv) . '</strong></td>
  </tr>
  <tr>
    <td style="background-color:#f3f4f6;"><strong>ALAMAT:</strong></td>
    <td>' . nl2br(htmlspecialchars($data['buyer_alamat'] ?: '-')) . '</td>
    <td style="background-color:#f3f4f6;"><strong>TANGGAL:</strong></td>
    <td>' . date('d/m/Y', strtotime($tglCetak)) . '<br><strong>Status: ' . $statusInvLabel . '</strong></td>
  </tr>
</table>
<br><br>
<table cellpadding="5" border="1" style="border-collapse:collapse; font-size:9pt;">
  <thead>
    <tr style="background-color:#000078; color:#fff;">
      <th width="42%"><strong>DESCRIPTION</strong></th>
      <th width="18%" align="right"><strong>QTY (' . htmlspecialchars($data['satuan_bahan']) . ')</strong></th>
      <th width="20%" align="right"><strong>PRICE/UNIT</strong></th>
      <th width="20%" align="right"><strong>TOTAL</strong></th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td width="42%">' . htmlspecialchars($data['nama_bahan_tampil'] ?: '-') . (!empty($data['sumber_detail_label']) ? '<br><span style="font-size:8pt; color:#555;">' . htmlspecialchars($data['sumber_detail_label']) . '</span>' : '') . '</td>
      <td width="18%" align="right">' . number_format($qtyVal, 2, ',', '.') . $qtySubNote . '</td>
      <td width="20%" align="right">' . pj_format_money($unitPrice, $currency) . '</td>
      <td width="20%" align="right">' . pj_format_money($grandTotal, $currency) . '</td>
    </tr>
    <tr style="background-color:#f9fafb; font-weight:bold;">
      <td colspan="3" align="right">Total Tagihan :</td>
      <td align="right">' . pj_format_money($grandTotal, $currency) . '</td>
    </tr>
    <tr>
      <td colspan="3" align="right">Total Terbayar (DP + Cicilan) :</td>
      <td align="right">' . pj_format_money($paySummary['total_bayar'], $currency) . '</td>
    </tr>
    <tr style="background-color:#eef2ff; font-weight:bold;">
      <td colspan="3" align="right">Sisa Tagihan / Status :</td>
      <td align="right">' . ($paySummary['status_bayar'] === 'lunas' ? 'LUNAS' : pj_format_money($paySummary['sisa_tagihan'], $currency)) . '</td>
    </tr>
  </tbody>
</table>
' . $payRowsHtml . '
<br><br>
<div style="font-size:9pt;">
  ' . (!empty($data['keterangan']) ? '<strong>Catatan:</strong><br>' . nl2br(htmlspecialchars($data['keterangan'])) . '<br><br>' : '') . '
  <strong style="font-style:italic;">Terima kasih atas kepercayaan dan kerja sama Anda.</strong>
</div>
';

if (ob_get_length()) {
    ob_clean();
}
$outputMode = (isset($_GET['download']) && $_GET['download'] == '1') ? 'D' : 'I';
$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Invoice_" . preg_replace('/[^A-Za-z0-9_\-]/', '_', $noInv) . ".pdf", $outputMode);
