<?php
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

require_once "tcpdf/tcpdf.php";
require "config.php";

// Ambil parameter tanggal
if (!isset($_GET["start_date"]) || !isset($_GET["end_date"])) {
  die("Parameter tanggal tidak lengkap.");
}

$start_date = $_GET["start_date"];
$end_date   = $_GET["end_date"];

// Validasi tanggal
if (!strtotime($start_date) || !strtotime($end_date)) {
  die("Format tanggal tidak valid.");
}

// Format datetime range untuk query SQL
$start_datetime = date("Y-m-d 00:00:00", strtotime($start_date));
$end_datetime   = date("Y-m-d 23:59:59", strtotime($end_date));
$start_date_db  = date("Y-m-d", strtotime($start_date));
$end_date_db    = date("Y-m-d", strtotime($end_date));

// Inisialisasi total
$total_pendapatan = 0.0;
$total_bpp        = 0.0;

// 1) Ambil seluruh kontainer lunas dalam rentang tanggal lunas_at
$query_containers = $conn->query("
    SELECT id, selling_price, lunas_at
    FROM containers
    WHERE status = 'lunas'
      AND (
        (DATE(lunas_at) BETWEEN '$start_date_db' AND '$end_date_db')
        OR (lunas_at BETWEEN '$start_datetime' AND '$end_datetime')
      )
");

if ($query_containers && $query_containers->num_rows > 0) {
  while ($container = $query_containers->fetch_assoc()) {
    $container_id  = (int)$container['id'];
    $selling_price = (float)$container['selling_price'];

    // Ambil total berat & total transaksi pembelian
    $q_trans = $conn->query("
        SELECT SUM(t.weight_kg) AS total_weight, SUM(t.grand_total) AS total_price
        FROM transactions t
        JOIN containers c ON t.container_id = c.id
        WHERE t.container_id = $container_id
          AND c.status = 'lunas'
    ");
    $trx = $q_trans ? $q_trans->fetch_assoc() : null;
    $total_weight      = (float)($trx['total_weight'] ?? 0);
    $total_price_trans = (float)($trx['total_price'] ?? 0);

    $pendapatan_container = $total_weight * $selling_price;

    // Ambil pengeluaran per kontainer
    $q_exp = $conn->query("
        SELECT SUM(e.amount) AS total_expense
        FROM expenses e
        JOIN containers c ON e.container_id = c.id
        WHERE e.container_id = $container_id
          AND c.status = 'lunas'
    ");
    $exp = $q_exp ? $q_exp->fetch_assoc() : null;
    $total_expenses = (float)($exp['total_expense'] ?? 0);

    $bpp_container = $total_price_trans + $total_expenses;

    $total_pendapatan += $pendapatan_container;
    $total_bpp        += $bpp_container;
  }
}

// 2) Laba Kotor
$laba_kotor = $total_pendapatan - $total_bpp;

// 3) Beban Operasional Umum (dari operational_costs)
$query_operasional = $conn->query("
    SELECT SUM(jumlah) AS total_operasional
    FROM operational_costs
    WHERE (
        (DATE(created_at) BETWEEN '$start_date_db' AND '$end_date_db')
        OR (created_at BETWEEN '$start_datetime' AND '$end_datetime')
    )
");
$data_operasional  = $query_operasional ? $query_operasional->fetch_assoc() : null;
$total_operasional = (float)($data_operasional['total_operasional'] ?? 0);

// 4) Laba Bersih
$laba_bersih = $laba_kotor - $total_operasional;

// 5) PPh 0,25% dari laba bersih sebelum pph
$pph = $laba_bersih > 0 ? ($laba_bersih * 0.0025) : 0.0;

// 6) Laba Bersih setelah PPh
$laba_bersih_pph = $laba_bersih - $pph;

// Format angka
$pph_fmt              = number_format($pph, 0, ",", ".");
$total_pendapatan_fmt = number_format($total_pendapatan, 0, ",", ".");
$bpp_fmt              = number_format($total_bpp, 0, ",", ".");
$laba_kotor_fmt       = number_format($laba_kotor, 0, ",", ".");
$operasional_fmt      = number_format($total_operasional, 0, ",", ".");
$laba_bersih_fmt      = number_format($laba_bersih, 0, ",", ".");
$laba_bersih_pph_fmt  = number_format($laba_bersih_pph, 0, ",", ".");

// Inisialisasi TCPDF
$pdf = new TCPDF("P", "mm", "A4", true, "UTF-8", false);
$pdf->SetMargins(15, 15, 15);
$pdf->SetAutoPageBreak(true, 15);
$pdf->AddPage();
$pdf->SetFont("helvetica", "", 11);

// Format periode human readable
$periode_print = date("d M Y", strtotime($start_date)) . " - " . date("d M Y", strtotime($end_date));
$tgl_cetak     = date("d/m/Y");

// Konten HTML
$html = <<<EOD
<h2 style="text-align:center;">LAPORAN LABA RUGI<br>FAYYFIR<br>$periode_print</h2>
<hr>
<br>
<table cellspacing="0" cellpadding="4" width="100%">
  <tr>
    <td colspan="2"><strong>PENDAPATAN</strong></td>
  </tr>
  <tr>
    <td>Penjualan</td>
    <td align="right">Rp. $total_pendapatan_fmt</td>
  </tr>
  <tr>
    <td><strong>Jumlah Pendapatan</strong></td>
    <td style="border-top: 1px solid #000;" align="right"><strong>Rp. $total_pendapatan_fmt</strong></td>
  </tr>
  <tr><td colspan="2"><br></td></tr>
  <tr>
    <td colspan="2"><strong>BEBAN POKOK PENJUALAN</strong></td>
  </tr>
  <tr>
    <td>Beban Pokok Penjualan</td>
    <td align="right">Rp. $bpp_fmt</td>
  </tr>
  <tr>
    <td><strong>Jumlah Beban Pokok Penjualan</strong></td>
    <td style="border-top: 1px solid #000;" align="right"><strong>Rp. $bpp_fmt</strong></td>
  </tr>
  <tr>
    <td><strong>LABA KOTOR</strong></td>
    <td style="border-top: 1px solid #000;" align="right"><strong>Rp. $laba_kotor_fmt</strong></td>
  </tr>
  <tr><td colspan="2"><br></td></tr>
  <tr>
    <td colspan="2"><strong>BEBAN OPERASIONAL</strong></td>
  </tr>
  <tr>
    <td>Beban Operasional</td>
    <td align="right">Rp. $operasional_fmt</td>
  </tr>
  <tr>
    <td><strong>Jumlah Beban Operasional</strong></td>
    <td style="border-top: 1px solid #000;" align="right"><strong>Rp. $operasional_fmt</strong></td>
  </tr>
  <tr><td colspan="2"><br></td></tr>
  <tr>
    <td colspan="2"><strong>LABA BERSIH</strong></td>
  </tr>
  <tr>
    <td>Laba Bersih (Sebelum PPh)</td>
    <td align="right">Rp. $laba_bersih_fmt</td>
  </tr>
  <tr>
    <td>PPh (0,25%)</td>
    <td align="right">Rp. $pph_fmt</td>
  </tr>
  <tr>
    <td><strong>Laba Bersih (Setelah PPh)</strong></td>
    <td style="border-top: 1px solid #000;" align="right"><strong>Rp. $laba_bersih_pph_fmt</strong></td>
  </tr>
</table>
<br><br>
<hr>
<table width="100%">
  <tr>
    <td><small>Fayyfir System Report</small></td>
    <td align="right"><small>Dicetak tanggal $tgl_cetak &nbsp; | &nbsp; halaman 1</small></td>
  </tr>
</table>
EOD;

// Tulis ke PDF
$pdf->writeHTML($html, true, false, true, false, "");

// Output PDF
$pdf->Output("Laporan_Laba_Rugi_Custom_$start_date-$end_date.pdf", "I");
