<?php
session_start();
require_once "config.php";
require_once "staff-helpers.php";

$idStaff = (int)($_GET['id_staff'] ?? ($_GET['id'] ?? 0));
$bulan = max(1, min(12, (int)($_GET['bulan'] ?? date('n'))));
$tahun = max(2020, min(2099, (int)($_GET['tahun'] ?? date('Y'))));
$isDownloadPdf = (isset($_GET['download']) && $_GET['download'] === 'pdf');
$isViewPdf = (isset($_GET['view']) && $_GET['view'] === 'pdf');
$isPdfOutput = ($isDownloadPdf || $isViewPdf);
$providedToken = trim((string)($_GET['token'] ?? ''));

$isLoggedIn = isset($_SESSION["user_id"]);
$isTokenValid = ($idStaff > 0 && $providedToken !== '' && hash_equals(staff_slip_token($idStaff, $bulan, $tahun), $providedToken));

if (!$isLoggedIn && !$isTokenValid) {
  header("Location: login");
  exit();
}
// Link token (WhatsApp) hanya untuk download PDF langsung, tidak bisa membuka tampilan website
if (!$isLoggedIn && $isTokenValid) {
  $isDownloadPdf = true;
  $isViewPdf = false;
  $isPdfOutput = true;
}

$db = staff_get_db();
if (!$db || $db->connect_error) {
  http_response_code(500);
  die("Gagal terhubung ke database utama.");
}

if ($idStaff <= 0) {
  die("ID staff tidak valid.");
}

// Logo pada Slip Gaji selalu menggunakan logo Fayyfir 1
$sidebarLogoRel = 'assets/logo-fayyfir3.png';
$hasSidebarLogo = file_exists(__DIR__ . '/' . $sidebarLogoRel);
$tokenQueryPart = $providedToken !== '' ? '&token=' . urlencode($providedToken) : '';

staff_auto_process_scheduled_salaries($db, $idStaff);

$stStaff = $db->prepare("SELECT * FROM staff WHERE id = ? LIMIT 1");
$stStaff->bind_param("i", $idStaff);
$stStaff->execute();
$staff = $stStaff->get_result()->fetch_assoc();
$stStaff->close();

if (!$staff) {
  die("Data staff tidak ditemukan.");
}

$stG = $db->prepare("SELECT * FROM staff_gaji WHERE id_staff = ? AND bulan = ? AND tahun = ? LIMIT 1");
$stG->bind_param("iii", $idStaff, $bulan, $tahun);
$stG->execute();
$gRec = $stG->get_result()->fetch_assoc();
$stG->close();

$stTm = $db->prepare("SELECT label, jumlah, keterangan FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ? ORDER BY id ASC");
$stTm->bind_param("iii", $idStaff, $bulan, $tahun);
$stTm->execute();
$resTm = $stTm->get_result();
$tambahanItems = [];
$totalTambahan = 0.0;
while ($r = $resTm->fetch_assoc()) {
  $tambahanItems[] = $r;
  $totalTambahan += (float)$r['jumlah'];
}
$stTm->close();

// Riwayat cicilan kasbon di bulan/tahun slip ini (untuk informasi slip)
$stKb = $db->prepare("
    SELECT tanggal, jenis, jumlah, keterangan
    FROM staff_kasbon_riwayat
    WHERE id_staff = ? AND MONTH(tanggal) = ? AND YEAR(tanggal) = ? AND jenis IN ('cicilan', 'lunas')
    ORDER BY tanggal ASC, id ASC
");
$stKb->bind_param("iii", $idStaff, $bulan, $tahun);
$stKb->execute();
$resKb = $stKb->get_result();
$kasbonBayarBulanIni = [];
$totalBayarKasbonBulanIni = 0.0;
while ($rk = $resKb->fetch_assoc()) {
  $kasbonBayarBulanIni[] = $rk;
  $totalBayarKasbonBulanIni += (float)$rk['jumlah'];
}
$stKb->close();

$statusGaji = $gRec['status'] ?? 'belum';
$gajiPokok = ($gRec && ((int)($gRec['is_gaji_pokok_custom'] ?? 0) === 1 || ($statusGaji === 'terkirim' && (float)$gRec['gaji_pokok'] > 0)))
  ? (float)$gRec['gaji_pokok']
  : (float)$staff['gaji_bulanan'];
$lemburJam = (float)($gRec['lembur_jam'] ?? 0);
$lemburTarif = (float)($gRec['lembur_tarif'] ?? 0);
$lemburTotal = (float)($gRec['lembur_total'] ?? 0);
$kontainerUkuran = (($gRec['kontainer_ukuran'] ?? '20') === '40') ? '40' : '20';
$kontainerJumlah = (int)($gRec['kontainer_jumlah'] ?? 0);
$kontainerTarif = (float)($gRec['kontainer_tarif'] ?? 0);
$kontainerTotal = (float)($gRec['kontainer_total'] ?? 0);
$k20Jumlah = (int)($gRec['kontainer_20_jumlah'] ?? 0);
$k20Tarif = (float)($gRec['kontainer_20_tarif'] ?? 0);
$k20Total = (float)($gRec['kontainer_20_total'] ?? 0);
$k40Jumlah = (int)($gRec['kontainer_40_jumlah'] ?? 0);
$k40Tarif = (float)($gRec['kontainer_40_tarif'] ?? 0);
$k40Total = (float)($gRec['kontainer_40_total'] ?? 0);
$potonganKasbon = (float)($gRec['potongan_kasbon'] ?? 0);
$totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);
$tglGajianFmt = ($statusGaji === 'terkirim' && !empty($gRec['tanggal_gajian']))
  ? date('d/m/Y H:i', strtotime($gRec['tanggal_gajian'])) . ' WIB'
  : 'Belum Dikirim';

$namaBulan = staff_bulan_nama($bulan);
$periodeLabel = $namaBulan . ' ' . $tahun;
$noSlip = sprintf('SLIP/%04d%02d/%04d', $tahun, $bulan, $idStaff);

if (!function_exists('staff_terbilang_id')) {
  function staff_terbilang_id(int $angka): string
  {
    $angka = abs($angka);
    $baca = ["", "Satu", "Dua", "Tiga", "Empat", "Lima", "Enam", "Tujuh", "Delapan", "Sembilan", "Sepuluh", "Sebelas"];
    if ($angka < 12) return $baca[$angka];
    if ($angka < 20) return staff_terbilang_id($angka - 10) . " Belas";
    if ($angka < 100) return trim(staff_terbilang_id(intdiv($angka, 10)) . " Puluh " . staff_terbilang_id($angka % 10));
    if ($angka < 200) return trim("Seratus " . staff_terbilang_id($angka - 100));
    if ($angka < 1000) return trim(staff_terbilang_id(intdiv($angka, 100)) . " Ratus " . staff_terbilang_id($angka % 100));
    if ($angka < 2000) return trim("Seribu " . staff_terbilang_id($angka - 1000));
    if ($angka < 1000000) return trim(staff_terbilang_id(intdiv($angka, 1000)) . " Ribu " . staff_terbilang_id($angka % 1000));
    if ($angka < 1000000000) return trim(staff_terbilang_id(intdiv($angka, 1000000)) . " Juta " . staff_terbilang_id($angka % 1000000));
    return trim(staff_terbilang_id(intdiv($angka, 1000000000)) . " Miliar " . staff_terbilang_id($angka % 1000000000));
  }
}
$terbilangStr = ($totalGaji > 0) ? staff_terbilang_id((int)round($totalGaji)) . ' Rupiah' : 'Nol Rupiah';

// =========================================================
// MODE PDF VIA TCPDF (VIEW INLINE ATAU DOWNLOAD)
// =========================================================
if ($isPdfOutput && file_exists(__DIR__ . '/tcpdf/tcpdf.php')) {
  require_once __DIR__ . '/tcpdf/tcpdf.php';

  $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
  $pdf->SetCreator('Fayyfir System');
  $pdf->SetAuthor('Fayyfir');
  $pdf->SetTitle('Slip Gaji - ' . $staff['nama'] . ' - ' . $periodeLabel);
  $pdf->setPrintHeader(false);
  $pdf->setPrintFooter(false);
  $pdf->SetMargins(15, 15, 15);
  $pdf->AddPage();

  $logoRel = $hasSidebarLogo ? $sidebarLogoRel : '';
  $logoHtml = $logoRel ? '<img src="' . $logoRel . '" height="28" />' : '<strong style="font-size:16px;">FAYYFIR</strong>';

  $rowsTambahanHtml = '';
  if ($lemburTotal > 0) {
    $jamStr = rtrim(rtrim(number_format($lemburJam, 2, ',', '.'), '0'), ',');
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">Lembur (' . htmlspecialchars($jamStr) . ' Jam &times; ' . staff_format_rp($lemburTarif) . ')</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . staff_format_rp($lemburTotal) . '</td>
        </tr>';
  }
  if ($k20Total > 0) {
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">Fee Kontainer 20 Feet (' . $k20Jumlah . ' &times; ' . staff_format_rp($k20Tarif) . ')</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . staff_format_rp($k20Total) . '</td>
        </tr>';
  }
  if ($k40Total > 0) {
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">Fee Kontainer 40 Feet (' . $k40Jumlah . ' &times; ' . staff_format_rp($k40Tarif) . ')</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . staff_format_rp($k40Total) . '</td>
        </tr>';
  }
  if ($k20Total <= 0 && $k40Total <= 0 && $kontainerTotal > 0) {
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">Fee Kontainer (' . $kontainerJumlah . ' &times; ' . htmlspecialchars($kontainerUkuran) . ' Feet @ ' . staff_format_rp($kontainerTarif) . ')</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . staff_format_rp($kontainerTotal) . '</td>
        </tr>';
  }
  foreach ($tambahanItems as $ti) {
    $ketTxt = !empty($ti['keterangan']) ? ' <span style="color:#6b7280;font-size:9px;">(' . htmlspecialchars($ti['keterangan']) . ')</span>' : '';
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . htmlspecialchars($ti['label']) . $ketTxt . '</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;">' . staff_format_rp($ti['jumlah']) . '</td>
        </tr>';
  }
  if ($potonganKasbon > 0) {
    $rowsTambahanHtml .= '<tr>
            <td style="border-bottom:1px solid #e5e7eb;padding:6px 8px;color:#b91c1c;">Potongan Pembayaran Kasbon Periode Ini</td>
            <td align="right" style="border-bottom:1px solid #e5e7eb;padding:6px 8px;color:#b91c1c;font-weight:bold;">-' . staff_format_rp($potonganKasbon) . '</td>
        </tr>';
  }

  $kasbonNoteHtml = '';
  if ((float)$staff['total_kasbon'] > 0 || $totalBayarKasbonBulanIni > 0) {
    $kasbonNoteHtml = '<br><table cellpadding="6" cellspacing="0" border="0" style="width:100%;background-color:#fffbeb;border:1px solid #fde68a;">
            <tr>
                <td colspan="2" style="font-weight:bold;color:#92400e;font-size:10px;">INFORMASI KASBON STAFF</td>
            </tr>
            <tr>
                <td style="font-size:10px;color:#78350f;">Cicilan / Pelunasan Tercatat Bulan Ini</td>
                <td align="right" style="font-size:10px;font-weight:bold;color:#15803d;">' . staff_format_rp($totalBayarKasbonBulanIni) . '</td>
            </tr>
            <tr>
                <td style="font-size:10px;color:#78350f;">Sisa Kasbon Saat Ini</td>
                <td align="right" style="font-size:10px;font-weight:bold;color:#b91c1c;">' . staff_format_rp($staff['total_kasbon']) . '</td>
            </tr>
        </table>';
  }

  $html = '
    <table cellpadding="4" cellspacing="0" border="0" style="width:100%;border-bottom:2px solid #1f2937;">
      <tr>
        <td width="55%">' . $logoHtml . '</td>
        <td width="45%" align="right">
          <div style="font-size:15px;font-weight:bold;color:#111827;">SLIP GAJI KARYAWAN</div>
          <div style="font-size:10px;color:#4b5563;">Periode: <b>' . htmlspecialchars($periodeLabel) . '</b></div>
          <div style="font-size:9px;color:#6b7280;">No: ' . htmlspecialchars($noSlip) . '</div>
        </td>
      </tr>
    </table>
    <br><br>
    <table cellpadding="4" cellspacing="0" border="0" style="width:100%;font-size:10px;">
      <tr>
        <td width="20%" style="color:#6b7280;">Nama Karyawan</td>
        <td width="30%">: <b>' . htmlspecialchars($staff['nama']) . '</b></td>
        <td width="20%" style="color:#6b7280;">Area / Lokasi</td>
        <td width="30%">: ' . htmlspecialchars($staff['area'] ?: '-') . '</td>
      </tr>
      <tr>
        <td style="color:#6b7280;">Divisi</td>
        <td>: ' . htmlspecialchars($staff['divisi'] ?: '-') . '</td>
        <td style="color:#6b7280;">Tanggal Masuk</td>
        <td>: ' . (!empty($staff['tanggal_masuk']) ? date('d/m/Y', strtotime($staff['tanggal_masuk'])) : '-') . '</td>
      </tr>
      <tr>
        <td style="color:#6b7280;">Jabatan</td>
        <td>: ' . htmlspecialchars($staff['jabatan'] ?: '-') . '</td>
        <td style="color:#6b7280;">Tanggal Gajian</td>
        <td>: ' . htmlspecialchars($tglGajianFmt) . '</td>
      </tr>
    </table>
    <br><br>
    <table cellpadding="6" cellspacing="0" border="0" style="width:100%;font-size:10px;border:1px solid #d1d5db;">
      <tr style="background-color:#1f2937;color:#facc15;font-weight:bold;">
        <td width="65%">KOMPONEN PENERIMAAN GAJI</td>
        <td width="35%" align="right">NOMINAL</td>
      </tr>
      <tr>
        <td style="border-bottom:1px solid #e5e7eb;font-weight:bold;">Gaji Utama / Pokok Bulanan</td>
        <td align="right" style="border-bottom:1px solid #e5e7eb;font-weight:bold;">' . staff_format_rp($gajiPokok) . '</td>
      </tr>
      ' . $rowsTambahanHtml . '
      <tr style="background-color:#ecfdf5;font-weight:bold;font-size:11px;">
        <td style="border-top:2px solid #1f2937;color:#065f46;">TOTAL GAJI DITERIMA</td>
        <td align="right" style="border-top:2px solid #1f2937;color:#065f46;">' . staff_format_rp($totalGaji) . '</td>
      </tr>
    </table>
    <div style="margin-top:6px;padding:6px 8px;background-color:#f9fafb;border:1px solid #e5e7eb;font-size:9px;color:#374151;">
      <b>Terbilang:</b> <i>' . htmlspecialchars($terbilangStr) . '</i>
    </div>
    ' . $kasbonNoteHtml . '
    <br><br><br>
    <table cellpadding="4" cellspacing="0" border="0" style="width:100%;font-size:10px;">
      <tr>
        <td width="58%"></td>
        <td width="42%" align="center">
          Disetujui Oleh,<br><br><br><br>
          _______________________<br>
          <b>Keuangan / HRD Fayyfir</b>
        </td>
      </tr>
    </table>';

  $pdf->writeHTML($html, true, false, true, false, '');
  $cleanName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $staff['nama']);
  $pdf->Output("Slip_Gaji_{$cleanName}_{$tahun}_{$bulan}.pdf", $isDownloadPdf ? 'D' : 'I');
  exit();
}
if (!$isLoggedIn) {
  http_response_code(403);
  die("Akses halaman web memerlukan login.");
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Slip Gaji - <?= htmlspecialchars($staff['nama']) ?> (<?= htmlspecialchars($periodeLabel) ?>)</title>
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined" rel="stylesheet" />
  <style>
    @media print {
      .no-print {
        display: none !important;
      }

      body {
        background: #ffffff !important;
      }

      .slip-sheet {
        box-shadow: none !important;
        border: 1px solid #d1d5db !important;
        margin: 0 !important;
        max-width: 100% !important;
      }
    }
  </style>
</head>

<body class="bg-gray-100 text-gray-800 min-h-screen py-6 px-4">
  <!-- Action Toolbar -->
  <div class="no-print max-w-3xl mx-auto mb-4 flex flex-wrap items-center justify-between gap-3">
    <div class="flex items-center gap-2">
      <?php if ($isLoggedIn): ?>
        <a href="data-staff?bulan=<?= $bulan ?>&tahun=<?= $tahun ?>" class="inline-flex items-center gap-1 px-3 py-2 bg-white border border-gray-300 rounded-lg text-xs font-semibold text-gray-700 hover:bg-gray-50 transition">
          <span class="material-symbols-outlined text-sm">chevron_left</span>
          <span>Penggajian</span>
        </a>
        <a href="detail-staff?id=<?= $idStaff ?>" class="inline-flex items-center gap-1 px-3 py-2 bg-white border border-gray-300 rounded-lg text-xs font-semibold text-gray-700 hover:bg-gray-50 transition">
          <span class="material-symbols-outlined text-sm">person</span>
          <span>Detail Staff</span>
        </a>
      <?php endif; ?>
    </div>
    <div class="flex items-center gap-2">
      <a href="slip-gaji?id_staff=<?= $idStaff ?>&bulan=<?= $bulan ?>&tahun=<?= $tahun ?><?= $tokenQueryPart ?>&download=pdf"
        class="inline-flex items-center gap-1.5 px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-bold shadow transition">
        <span class="material-symbols-outlined text-sm">picture_as_pdf</span>
        <span>Download PDF</span>
      </a>
      <button type="button" onclick="window.print()"
        class="inline-flex items-center gap-1.5 px-4 py-2 bg-gray-900 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold shadow transition">
        <span class="material-symbols-outlined text-sm">print</span>
        <span>Cetak Slip Gaji</span>
      </button>
    </div>
  </div>

  <!-- Slip Gaji Printable Sheet -->
  <div class="slip-sheet max-w-3xl mx-auto bg-white rounded-2xl shadow-lg border border-gray-200 p-8 space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-5 border-b-2 border-gray-800">
      <div class="flex flex-col items-start gap-1">
        <?php if ($hasSidebarLogo): ?>
          <img src="<?= htmlspecialchars($sidebarLogoRel) ?>" alt="Logo Fayyfir" class="h-10 object-contain">
        <?php else: ?>
          <h1 class="text-xl font-extrabold text-gray-900 tracking-tight">FAYYFIR</h1>
        <?php endif; ?>
        <p class="text-xs text-gray-500">Dokumen Resmi Penggajian Karyawan</p>
      </div>
      <div class="sm:text-right">
        <div class="text-lg font-extrabold text-gray-900 uppercase tracking-wide">Slip Gaji Bulanan</div>
        <div class="text-sm font-bold text-yellow-700">Periode: <?= htmlspecialchars($periodeLabel) ?></div>
        <div class="text-xs font-mono text-gray-500 mt-0.5"><?= htmlspecialchars($noSlip) ?></div>
      </div>
    </div>

    <!-- Identitas Staff -->
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm bg-gray-50 rounded-xl p-4 border border-gray-200">
      <div class="space-y-1.5">
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Nama Staff</span>
          <span class="font-bold text-gray-900">: <?= htmlspecialchars($staff['nama']) ?></span>
        </div>
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Divisi</span>
          <span class="font-medium text-gray-800">: <?= htmlspecialchars($staff['divisi'] ?: '-') ?></span>
        </div>
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Jabatan</span>
          <span class="font-medium text-gray-800">: <?= htmlspecialchars($staff['jabatan'] ?: '-') ?></span>
        </div>
      </div>
      <div class="space-y-1.5">
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Area Kerja</span>
          <span class="font-medium text-gray-800">: <?= htmlspecialchars($staff['area'] ?: '-') ?></span>
        </div>
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Tanggal Masuk</span>
          <span class="font-medium text-gray-800">: <?= !empty($staff['tanggal_masuk']) ? date('d/m/Y', strtotime($staff['tanggal_masuk'])) : '-' ?></span>
        </div>
        <div class="flex justify-between sm:justify-start sm:gap-2">
          <span class="text-gray-500 w-32 shrink-0">Tanggal Gajian</span>
          <span class="font-semibold <?= $statusGaji === 'terkirim' ? 'text-green-700' : 'text-yellow-700' ?>">
            : <?= htmlspecialchars($tglGajianFmt) ?>
          </span>
        </div>
      </div>
    </div>

    <!-- Tabel Rincian Penerimaan -->
    <div class="border border-gray-300 rounded-xl overflow-hidden">
      <table class="min-w-full text-sm">
        <thead class="bg-gray-800 text-yellow-400 text-xs uppercase tracking-wider">
          <tr>
            <th class="px-4 py-3 text-left">Komponen Pendapatan / Gaji</th>
            <th class="px-4 py-3 text-right">Jumlah (Rp)</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 bg-white">
          <tr>
            <td class="px-4 py-3 font-bold text-gray-900">Gaji Utama / Pokok Bulanan</td>
            <td class="px-4 py-3 text-right font-mono font-bold text-gray-900"><?= staff_format_rp($gajiPokok) ?></td>
          </tr>
          <?php if ($lemburTotal > 0): ?>
            <tr>
              <td class="px-4 py-2.5 text-gray-800">
                <span class="font-medium">Lembur</span>
                <span class="text-xs text-gray-500 ml-1">(<?= rtrim(rtrim(number_format($lemburJam, 2, ',', '.'), '0'), ',') ?> Jam &times; <?= staff_format_rp($lemburTarif) ?>/jam)</span>
              </td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-blue-700">
                +<?= staff_format_rp($lemburTotal) ?>
              </td>
            </tr>
          <?php endif; ?>
          <?php if ($k20Total > 0): ?>
            <tr>
              <td class="px-4 py-2.5 text-gray-800">
                <span class="font-medium">Fee Kontainer 20 Feet</span>
                <span class="text-xs text-gray-500 ml-1">(<?= $k20Jumlah ?> Unit &times; <?= staff_format_rp($k20Tarif) ?>/kontainer)</span>
              </td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-indigo-700">
                +<?= staff_format_rp($k20Total) ?>
              </td>
            </tr>
          <?php endif; ?>
          <?php if ($k40Total > 0): ?>
            <tr>
              <td class="px-4 py-2.5 text-gray-800">
                <span class="font-medium">Fee Kontainer 40 Feet</span>
                <span class="text-xs text-gray-500 ml-1">(<?= $k40Jumlah ?> Unit &times; <?= staff_format_rp($k40Tarif) ?>/kontainer)</span>
              </td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-indigo-700">
                +<?= staff_format_rp($k40Total) ?>
              </td>
            </tr>
          <?php endif; ?>
          <?php if ($k20Total <= 0 && $k40Total <= 0 && $kontainerTotal > 0): ?>
            <tr>
              <td class="px-4 py-2.5 text-gray-800">
                <span class="font-medium">Fee Kontainer</span>
                <span class="text-xs text-gray-500 ml-1">(<?= $kontainerJumlah ?> &times; <?= htmlspecialchars($kontainerUkuran) ?> Feet &times; <?= staff_format_rp($kontainerTarif) ?>/kontainer)</span>
              </td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-indigo-700">
                +<?= staff_format_rp($kontainerTotal) ?>
              </td>
            </tr>
          <?php endif; ?>
          <?php foreach ($tambahanItems as $ti): ?>
            <tr>
              <td class="px-4 py-2.5 text-gray-800">
                <span class="font-medium"><?= htmlspecialchars($ti['label']) ?></span>
                <?php if (!empty($ti['keterangan'])): ?>
                  <span class="text-xs text-gray-500 ml-1">(<?= htmlspecialchars($ti['keterangan']) ?>)</span>
                <?php endif; ?>
              </td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-green-700">
                +<?= staff_format_rp($ti['jumlah']) ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if ($potonganKasbon > 0): ?>
            <tr>
              <td class="px-4 py-2.5 text-red-700 font-medium">Potongan Pembayaran Kasbon Periode Ini</td>
              <td class="px-4 py-2.5 text-right font-mono font-semibold text-red-700">
                -<?= staff_format_rp($potonganKasbon) ?>
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot class="bg-green-50 border-t-2 border-gray-800">
          <tr>
            <td class="px-4 py-3.5 font-extrabold text-green-900 text-base">TOTAL GAJI DITERIMA</td>
            <td class="px-4 py-3.5 text-right font-mono font-extrabold text-green-900 text-lg">
              <?= staff_format_rp($totalGaji) ?>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>

    <!-- Terbilang -->
    <div class="px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-700">
      <strong class="uppercase tracking-wider text-gray-500 mr-1">Terbilang:</strong>
      <span class="italic font-semibold"><?= htmlspecialchars($terbilangStr) ?></span>
    </div>

    <!-- Info Kasbon -->
    <?php if ((float)$staff['total_kasbon'] > 0 || $totalBayarKasbonBulanIni > 0): ?>
      <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4 space-y-2 text-xs">
        <div class="font-bold text-yellow-900 uppercase tracking-wider">Informasi Kasbon Staff</div>
        <div class="flex justify-between">
          <span class="text-yellow-800">Cicilan / Pelunasan Tercatat di Bulan <?= htmlspecialchars($periodeLabel) ?>:</span>
          <span class="font-mono font-bold text-green-700"><?= staff_format_rp($totalBayarKasbonBulanIni) ?></span>
        </div>
        <div class="flex justify-between">
          <span class="text-yellow-800">Sisa Kasbon Saat Ini:</span>
          <span class="font-mono font-bold <?= (float)$staff['total_kasbon'] > 0 ? 'text-red-700' : 'text-green-700' ?>">
            <?= staff_format_rp($staff['total_kasbon']) ?>
          </span>
        </div>
      </div>
    <?php endif; ?>

    <!-- Tanda Tangan (Hanya Disetujui Oleh di sebelah kanan) -->
    <div class="flex justify-end pt-6 text-center text-xs text-gray-700">
      <div class="w-52">
        <p class="mb-16">Disetujui Oleh,</p>
        <div class="border-t border-gray-400 w-48 mx-auto pt-1 font-bold text-gray-900">Keuangan / HRD Fayyfir</div>
      </div>
    </div>

    <div class="text-[10px] text-gray-400 text-center pt-2 border-t border-gray-100">
      Dicetak pada <?= date('d/m/Y H:i') ?> WIB &bull; Sistem Data Staff &amp; Penggajian Fayyfir
    </div>
  </div>
</body>

</html>