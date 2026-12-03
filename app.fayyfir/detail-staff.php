<?php
session_start();
if (!isset($_SESSION["user_id"])) {
  header("Location: login");
  exit();
}

require_once "config.php";
require_once "staff-helpers.php";

$db = staff_get_db();
if (!$db || $db->connect_error) {
  http_response_code(500);
  die("Gagal terhubung ke database utama.");
}

// Handle AJAX dropdown master CRUD
staff_handle_master_ajax($db);

$idStaff = (int)($_GET['id'] ?? 0);
if ($idStaff <= 0) {
  header("Location: daftar-staff");
  exit();
}

// Auto-process jadwal gaji untuk staff ini sebelum tampil
staff_auto_process_scheduled_salaries($db, $idStaff);

$userId = (int)($_SESSION['user_id'] ?? 0);
$redirectSelf = "detail-staff?id=" . $idStaff;

// Inject id_staff jika form berasal dari detail-staff
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['id_staff'])) {
  $_POST['id_staff'] = $idStaff;
}

// Handle aksi terpadu gaji & kasbon (edit gaji utama per bulan, tambah/hapus tambahan, status gaji, kasbon)
staff_handle_gaji_kasbon_post($db, $userId, $redirectSelf);

// =========================================================
// HANDLE POST ACTIONS KHUSUS DETAIL STAFF
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
  $action = $_POST['action'];

  // 1. Update Profil Staff + Tambah Berkas Baru
  if ($action === 'update_profil_staff') {
    $nama = trim((string)($_POST['nama'] ?? ''));
    $noWa = trim((string)($_POST['no_whatsapp'] ?? ''));
    $alamat = trim((string)($_POST['alamat'] ?? ''));
    $tglMasuk = trim((string)($_POST['tanggal_masuk'] ?? ''));
    $tglMasukDb = ($tglMasuk !== '') ? $tglMasuk : null;
    $area = trim((string)($_POST['area'] ?? ''));
    if ($area === '__custom__') {
      $area = trim((string)($_POST['area_custom'] ?? ''));
    }
    $divisi = trim((string)($_POST['divisi'] ?? ''));
    $jabatan = trim((string)($_POST['jabatan'] ?? ''));
    $jabatanDb = ($jabatan !== '') ? $jabatan : null;
    $gajiBulanan = staff_unformat_num($_POST['gaji_bulanan'] ?? '0');

    if ($nama === '') {
      $_SESSION['flash_error'] = "Nama staff wajib diisi.";
      header("Location: " . $redirectSelf);
      exit();
    }
    if ($area !== '') {
      $area = staff_ensure_area($db, $area);
    }
    if ($divisi !== '') {
      staff_ensure_divisi($db, $divisi);
    }

    $stUpd = $db->prepare("UPDATE staff SET nama = ?, no_whatsapp = ?, alamat = ?, tanggal_masuk = ?, area = ?, divisi = ?, jabatan = ?, gaji_bulanan = ? WHERE id = ?");
    $stUpd->bind_param("sssssssdi", $nama, $noWa, $alamat, $tglMasukDb, $area, $divisi, $jabatanDb, $gajiBulanan, $idStaff);
    $stUpd->execute();
    $stUpd->close();

    // Sync bulan berjalan yang belum terkirim
    staff_sync_gaji_record($db, $idStaff, (int)date('n'), (int)date('Y'));

    if (!empty($_FILES['berkas'])) {
      staff_handle_file_uploads($db, $idStaff, $_FILES['berkas']);
    }
    $_SESSION['flash_success'] = "Data profil staff berhasil diperbarui.";
    header("Location: " . $redirectSelf);
    exit();
  }

  // 2. Hapus Salah Satu Berkas
  if ($action === 'hapus_berkas') {
    $idBerkas = (int)($_POST['id_berkas'] ?? 0);
    if ($idBerkas > 0) {
      $stF = $db->prepare("SELECT file_path FROM staff_berkas WHERE id = ? AND id_staff = ? LIMIT 1");
      $stF->bind_param("ii", $idBerkas, $idStaff);
      $stF->execute();
      $rF = $stF->get_result()->fetch_assoc();
      $stF->close();
      if ($rF) {
        $abs = __DIR__ . '/' . $rF['file_path'];
        if (!empty($rF['file_path']) && file_exists($abs)) {
          @unlink($abs);
        }
        $stD = $db->prepare("DELETE FROM staff_berkas WHERE id = ? AND id_staff = ?");
        $stD->bind_param("ii", $idBerkas, $idStaff);
        $stD->execute();
        $stD->close();
        $_SESSION['flash_success'] = "Berkas berhasil dihapus.";
      }
    }
    header("Location: " . $redirectSelf);
    exit();
  }

  // 3. Tambah Kasbon Baru
  if ($action === 'tambah_kasbon') {
    $jumlah = staff_unformat_num($_POST['jumlah_kasbon'] ?? '0');
    $tanggal = !empty($_POST['tanggal_kasbon']) ? $_POST['tanggal_kasbon'] : date('Y-m-d');
    $ket = trim((string)($_POST['keterangan'] ?? ''));
    if ($ket === '') $ket = 'Penambahan Kasbon';

    if ($jumlah <= 0) {
      $_SESSION['flash_error'] = "Jumlah kasbon harus lebih dari 0.";
      header("Location: " . $redirectSelf);
      exit();
    }

    $stIns = $db->prepare("INSERT INTO staff_kasbon_riwayat (id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, created_by) VALUES (?, 'tambah', ?, ?, 0, 'belum_lunas', ?, ?)");
    $stIns->bind_param("isdsi", $idStaff, $tanggal, $jumlah, $ket, $userId);
    $stIns->execute();
    $stIns->close();

    staff_recalculate_kasbon($db, $idStaff);
    $_SESSION['flash_success'] = "Kasbon sebesar " . staff_format_rp($jumlah) . " berhasil ditambahkan.";
    header("Location: " . $redirectSelf);
    exit();
  }

  // 4. Simpan / Reset Jadwal Gaji Otomatis (Hanya Tanggal tiap bulan & Waktu)
  if ($action === 'simpan_jadwal_gaji') {
    $isReset = isset($_POST['reset_jadwal']) && $_POST['reset_jadwal'] === '1';
    $tglInput = (int)($_POST['jadwal_tanggal'] ?? 0);
    $jamRaw = trim((string)($_POST['jadwal_jam'] ?? ''));

    if ($isReset || $tglInput <= 0) {
      $stUpd = $db->prepare("UPDATE staff SET jadwal_gaji = NULL, jadwal_tanggal = NULL, jadwal_jam = NULL WHERE id = ?");
      $stUpd->bind_param("i", $idStaff);
      $stUpd->execute();
      $stUpd->close();
      $_SESSION['flash_success'] = "Jadwal pengiriman gaji otomatis dinonaktifkan.";
    } else {
      $tglVal = max(1, min(31, $tglInput));
      $jamTime = ($jamRaw !== '' && strtotime($jamRaw) !== false) ? date('H:i:s', strtotime($jamRaw)) : '09:00:00';

      // Pertahankan bulan mulai dari jadwal_gaji sebelumnya jika sudah ada, atau gunakan bulan berjalan
      $stCurJ = $db->prepare("SELECT jadwal_gaji FROM staff WHERE id = ? LIMIT 1");
      $stCurJ->bind_param("i", $idStaff);
      $stCurJ->execute();
      $prevJ = $stCurJ->get_result()->fetch_assoc()['jadwal_gaji'] ?? null;
      $stCurJ->close();

      $anchorYear = !empty($prevJ) ? (int)date('Y', strtotime($prevJ)) : (int)date('Y');
      $anchorMonth = !empty($prevJ) ? (int)date('n', strtotime($prevJ)) : (int)date('n');
      $daysInAnchor = (int)date('t', strtotime(sprintf('%04d-%02d-01', $anchorYear, $anchorMonth)));
      $anchorDay = min($tglVal, $daysInAnchor);
      $dtAnchor = sprintf('%04d-%02d-%02d %s', $anchorYear, $anchorMonth, $anchorDay, $jamTime);

      $stUpd = $db->prepare("UPDATE staff SET jadwal_gaji = ?, jadwal_tanggal = ?, jadwal_jam = ? WHERE id = ?");
      $stUpd->bind_param("sisi", $dtAnchor, $tglVal, $jamTime, $idStaff);
      $stUpd->execute();
      $stUpd->close();

      // Langsung proses apabila jadwal bulan berjalan sudah jatuh tempo
      staff_auto_process_scheduled_salaries($db, $idStaff);
      $_SESSION['flash_success'] = "Jadwal gaji otomatis disimpan: tiap tanggal $tglVal pukul " . substr($jamTime, 0, 5) . " WIB.";
    }
    header("Location: " . $redirectSelf);
    exit();
  }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

// =========================================================
// LOAD DATA STAFF & RELASI
// =========================================================
$stStaff = $db->prepare("SELECT * FROM staff WHERE id = ? LIMIT 1");
$stStaff->bind_param("i", $idStaff);
$stStaff->execute();
$staff = $stStaff->get_result()->fetch_assoc();
$stStaff->close();

if (!$staff) {
  $_SESSION['flash_error'] = "Data staff tidak ditemukan.";
  header("Location: daftar-staff");
  exit();
}

$areas = staff_get_areas($db);
$divisiList = staff_get_divisi_list($db);
$divisiJs = array_map(fn($x) => ['id' => (int)$x['id'], 'nama' => $x['nama_divisi']], $divisiList);
$gajiLabels = staff_get_gaji_labels($db);
$gajiLabelsJs = array_map(fn($x) => ['id' => (int)$x['id'], 'nama' => $x['nama_label']], $gajiLabels);

// Berkas staff
$berkasList = [];
$stBerkas = $db->prepare("SELECT * FROM staff_berkas WHERE id_staff = ? ORDER BY id DESC");
$stBerkas->bind_param("i", $idStaff);
$stBerkas->execute();
$resBerkas = $stBerkas->get_result();
while ($rb = $resBerkas->fetch_assoc()) {
  $berkasList[] = $rb;
}
$stBerkas->close();

// Riwayat kasbon & pelunasan
$kasbonRows = [];
$stKb = $db->prepare("SELECT * FROM staff_kasbon_riwayat WHERE id_staff = ? ORDER BY tanggal DESC, id DESC");
$stKb->bind_param("i", $idStaff);
$stKb->execute();
$resKb = $stKb->get_result();
while ($rk = $resKb->fetch_assoc()) {
  $kasbonRows[] = $rk;
}
$stKb->close();

// Riwayat gaji per bulan: gabungkan bulan tercatat di staff_gaji/tambahan + rentang tanggal masuk s/d bulan ini
$gajiMap = [];
$stG = $db->prepare("SELECT * FROM staff_gaji WHERE id_staff = ?");
$stG->bind_param("i", $idStaff);
$stG->execute();
$resG = $stG->get_result();
$earliestKey = null;
while ($rg = $resG->fetch_assoc()) {
  $key = sprintf('%04d-%02d', (int)$rg['tahun'], (int)$rg['bulan']);
  $gajiMap[$key] = $rg;
  if ($earliestKey === null || $key < $earliestKey) $earliestKey = $key;
}
$stG->close();

$tambahanMap = [];
$stTm = $db->prepare("SELECT * FROM staff_gaji_tambahan WHERE id_staff = ? ORDER BY id ASC");
$stTm->bind_param("i", $idStaff);
$stTm->execute();
$resTm = $stTm->get_result();
while ($rtm = $resTm->fetch_assoc()) {
  $key = sprintf('%04d-%02d', (int)$rtm['tahun'], (int)$rtm['bulan']);
  $tambahanMap[$key][] = $rtm;
  if ($earliestKey === null || $key < $earliestKey) $earliestKey = $key;
}
$stTm->close();

$curYear = (int)date('Y');
$curMonth = (int)date('n');
$curKey = sprintf('%04d-%02d', $curYear, $curMonth);

// Tentukan titik awal rentang bulan riwayat gaji
$startKey = sprintf('%04d-01', $curYear);
if (!empty($staff['tanggal_masuk'])) {
  $tmTs = strtotime($staff['tanggal_masuk']);
  if ($tmTs) {
    $tmKey = date('Y-m', $tmTs);
    // Jangan mundur lebih dari 24 bulan agar tabel rapi jika staff lama
    $limitKey = date('Y-m', strtotime('-24 months'));
    $startKey = max($tmKey, $limitKey);
  }
}
if ($earliestKey !== null && $earliestKey < $startKey) {
  $startKey = $earliestKey;
}
if ($startKey > $curKey) {
  $startKey = $curKey;
}

// Bangun list bulan dari curKey mundur sampai startKey (plus key ekstra di atas curKey jika ada)
$periodKeys = array_unique(array_merge(array_keys($gajiMap), array_keys($tambahanMap)));
[$sY, $sM] = array_map('intval', explode('-', $startKey));
$iy = $sY;
$im = $sM;
while ($iy < $curYear || ($iy === $curYear && $im <= $curMonth)) {
  $k = sprintf('%04d-%02d', $iy, $im);
  if (!in_array($k, $periodKeys, true)) {
    $periodKeys[] = $k;
  }
  $im++;
  if ($im > 12) {
    $im = 1;
    $iy++;
  }
}
rsort($periodKeys);

$riwayatGajiList = [];
$rincianGajiJs = [];
$grandTotalRiwayatGaji = 0.0;

$kasbonHistJs = array_map(fn($x) => [
  'id' => (int)$x['id'],
  'jenis' => $x['jenis'],
  'tanggal' => $x['tanggal'],
  'tanggal_fmt' => date('d/m/Y', strtotime($x['tanggal'])),
  'jumlah' => (float)$x['jumlah'],
  'sisa_setelah' => (float)$x['sisa_setelah'],
  'status' => $x['status'],
  'keterangan' => $x['keterangan'] ?? '',
  'bulan_gaji' => $x['bulan_gaji'] !== null ? (int)$x['bulan_gaji'] : null,
  'tahun_gaji' => $x['tahun_gaji'] !== null ? (int)$x['tahun_gaji'] : null
], $kasbonRows);

foreach ($periodKeys as $pKey) {
  [$py, $pm] = array_map('intval', explode('-', $pKey));
  $gRec = $gajiMap[$pKey] ?? null;
  $tItems = $tambahanMap[$pKey] ?? [];

  $sumTmb = 0.0;
  foreach ($tItems as $ti) {
    $sumTmb += (float)$ti['jumlah'];
  }
  $statusRec = $gRec['status'] ?? 'belum';
  $isCustomPokok = ($gRec && (int)($gRec['is_gaji_pokok_custom'] ?? 0) === 1);
  $gajiPokok = ($isCustomPokok || ($statusRec === 'terkirim' && (float)($gRec['gaji_pokok'] ?? 0) > 0))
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
  $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $sumTmb, $potonganKasbon, $kontainerTotal);
  $grandTotalRiwayatGaji += $totalGaji;
  $tglGajian = ($statusRec === 'terkirim' && !empty($gRec['tanggal_gajian'])) ? $gRec['tanggal_gajian'] : null;

  $bulanLabel = staff_bulan_nama($pm) . ' ' . $py;

  $riwayatGajiList[] = [
    'key' => $pKey,
    'bulan' => $pm,
    'tahun' => $py,
    'bulan_label' => $bulanLabel,
    'gaji_pokok' => $gajiPokok,
    'is_custom_pokok' => $isCustomPokok,
    'lembur_jam' => $lemburJam,
    'lembur_total' => $lemburTotal,
    'kontainer_ukuran' => $kontainerUkuran,
    'kontainer_jumlah' => $kontainerJumlah,
    'kontainer_total' => $kontainerTotal,
    'kontainer_20_jumlah' => $k20Jumlah,
    'kontainer_40_jumlah' => $k40Jumlah,
    'total_tambahan' => $sumTmb,
    'potongan_kasbon' => $potonganKasbon,
    'total_gaji' => $totalGaji,
    'status' => $statusRec,
    'tanggal_gajian' => $tglGajian,
    'is_auto' => (int)($gRec['is_auto'] ?? 0),
  ];

  $rincianGajiJs[$pKey] = [
    'id' => $idStaff,
    'bulan' => $pm,
    'tahun' => $py,
    'bulan_label' => $bulanLabel,
    'nama' => $staff['nama'],
    'divisi' => $staff['divisi'] ?: '-',
    'area' => $staff['area'] ?: '-',
    'jabatan' => $staff['jabatan'] ?: '-',
    'gaji_patokan' => (float)$staff['gaji_bulanan'],
    'gaji_pokok' => $gajiPokok,
    'is_custom_pokok' => $isCustomPokok,
    'lembur_jam' => $lemburJam,
    'lembur_tarif' => $lemburTarif,
    'lembur_total' => $lemburTotal,
    'kontainer_ukuran' => $kontainerUkuran,
    'kontainer_jumlah' => $kontainerJumlah,
    'kontainer_tarif' => $kontainerTarif,
    'kontainer_total' => $kontainerTotal,
    'kontainer_20_jumlah' => $k20Jumlah,
    'kontainer_20_tarif' => $k20Tarif,
    'kontainer_20_total' => $k20Total,
    'kontainer_40_jumlah' => $k40Jumlah,
    'kontainer_40_tarif' => $k40Tarif,
    'kontainer_40_total' => $k40Total,
    'total_tambahan' => $sumTmb,
    'potongan_kasbon' => $potonganKasbon,
    'total_gaji' => $totalGaji,
    'status_gaji' => $statusRec,
    'tanggal_gajian' => $tglGajian ? date('d/m/Y H:i', strtotime($tglGajian)) : '',
    'tanggal_gajian_iso' => $tglGajian ? date('Y-m-d\TH:i', strtotime($tglGajian)) : '',
    'is_auto' => (int)($gRec['is_auto'] ?? 0),
    'total_kasbon' => (float)$staff['total_kasbon'],
    'tanggal_kasbon' => !empty($staff['tanggal_kasbon']) ? date('d/m/Y', strtotime($staff['tanggal_kasbon'])) : '-',
    'wa_normalized' => staff_normalize_wa($staff['no_whatsapp'] ?? ''),
    'slip_url' => staff_build_slip_url($idStaff, $pm, $py),
    'tambahan_items' => array_map(fn($x) => [
      'id' => (int)$x['id'],
      'label' => $x['label'],
      'jumlah' => (float)$x['jumlah'],
      'keterangan' => $x['keterangan'] ?? ''
    ], $tItems),
    'kasbon_history' => $kasbonHistJs
  ];
}

$areaInList = in_array($staff['area'], $areas, true);
?>
<!DOCTYPE html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Detail Staff: <?= htmlspecialchars($staff['nama']) ?> - Fayyfir</title>
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined" rel="stylesheet" />
  <?php include __DIR__ . '/staff-ui-shared.php'; ?>
</head>

<body class="bg-gray-100 text-gray-800 min-h-screen">
  <div class="flex min-h-screen">
    <?php staff_render_sidebar('detail'); ?>

    <div class="flex-1 flex flex-col min-w-0">
      <!-- Topbar -->
      <header class="bg-gray-900 text-white px-6 py-4 flex items-center justify-between shadow sticky top-0 z-30">
        <div class="flex items-center space-x-3">
          <button onclick="toggleSidebar()" class="lg:hidden text-white focus:outline-none">
            <span class="material-symbols-outlined">menu</span>
          </button>
          <div>
            <h1 class="text-lg font-semibold leading-tight">Detail Staff &mdash; <?= htmlspecialchars($staff['nama']) ?></h1>
            <p class="text-xs text-gray-400">
              <?= htmlspecialchars($staff['divisi'] ?: '-') ?> &bull; Area: <?= htmlspecialchars($staff['area'] ?: '-') ?>
            </p>
          </div>
        </div>
        <div class="flex items-center space-x-3">
          <a href="daftar-staff" class="inline-flex items-center gap-1 text-xs font-semibold text-yellow-400 hover:underline">
            <span class="material-symbols-outlined text-sm">chevron_left</span>
            <span>Daftar Staff</span>
          </a>
        </div>
      </header>

      <main class="p-6 space-y-6 flex-1 max-w-8xl w-full mx-auto">
        <?php if ($success): ?>
          <div class="bg-green-100 border border-green-400 text-green-800 px-4 py-3 rounded-lg flex items-center space-x-2 text-sm shadow-sm">
            <span class="material-symbols-outlined text-green-600">check_circle</span>
            <span><?= htmlspecialchars($success) ?></span>
          </div>
        <?php endif; ?>
        <?php if ($error): ?>
          <div class="bg-red-100 border border-red-400 text-red-800 px-4 py-3 rounded-lg flex items-center space-x-2 text-sm shadow-sm">
            <span class="material-symbols-outlined text-red-600">error</span>
            <span><?= htmlspecialchars($error) ?></span>
          </div>
        <?php endif; ?>

        <!-- BAGIAN 1: PROFIL STAFF & BERKAS (Langsung di halaman tanpa card) -->
        <div class="pb-6 border-b border-gray-300">
          <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-bold text-gray-800 flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-600">badge</span>
              <span>Profil &amp; Data Staff</span>
            </h2>
            <span class="text-xs font-mono text-gray-500">ID Staff #<?= $idStaff ?></span>
          </div>

          <form method="POST" action="detail-staff?id=<?= $idStaff ?>" enctype="multipart/form-data" onsubmit="return validateDetailProfilForm()" class="space-y-4 text-sm">
            <input type="hidden" name="action" value="update_profil_staff">

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Nama Lengkap <span class="text-red-500">*</span></label>
                <input type="text" name="nama" required value="<?= htmlspecialchars($staff['nama']) ?>"
                  class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">No WhatsApp</label>
                <input type="text" name="no_whatsapp" value="<?= htmlspecialchars($staff['no_whatsapp'] ?? '') ?>"
                  class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Tanggal Masuk</label>
                <input type="date" name="tanggal_masuk" value="<?= htmlspecialchars($staff['tanggal_masuk'] ?? '') ?>"
                  class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Area</label>
                <select name="area" id="detAreaSelect" onchange="toggleDetailCustomArea(this.value)"
                  class="w-full px-3 py-2 border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                  <option value="">-- Pilih Area --</option>
                  <?php foreach ($areas as $ar): ?>
                    <option value="<?= htmlspecialchars($ar) ?>" <?= ($staff['area'] === $ar) ? 'selected' : '' ?>>
                      <?= htmlspecialchars($ar) ?>
                    </option>
                  <?php endforeach; ?>
                  <option value="__custom__" <?= (!$areaInList && !empty($staff['area'])) ? 'selected' : '' ?>>+ Ketik Area Lainnya...</option>
                </select>
                <div id="detAreaCustomWrap" class="<?= (!$areaInList && !empty($staff['area'])) ? '' : 'hidden ' ?>mt-2 flex items-center gap-2">
                  <input type="text" name="area_custom" id="detAreaCustom"
                    value="<?= (!$areaInList && !empty($staff['area'])) ? htmlspecialchars($staff['area']) : '' ?>"
                    placeholder="Ketik nama area baru..."
                    class="flex-1 min-w-0 px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
                  <button type="button" onclick="saveNewAreaAjax('detAreaSelect', 'detAreaCustom', 'detAreaCustomWrap', this)"
                    class="px-3 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-xs font-bold shrink-0 transition">Simpan</button>
                </div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Divisi <span class="text-red-500">*</span></label>
                <div id="mountDetailDivisi"></div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Jabatan <span class="text-gray-400 font-normal">(Opsional)</span></label>
                <input type="text" name="jabatan" value="<?= htmlspecialchars($staff['jabatan'] ?? '') ?>" placeholder="-"
                  class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
              </div>

              <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Gaji / Bulan (Rp)</label>
                <input type="text" inputmode="numeric" name="gaji_bulanan" required
                  value="<?= staff_format_num($staff['gaji_bulanan']) ?>"
                  class="format-number w-full px-3 py-2 border border-gray-300 rounded-lg font-mono font-bold text-gray-900 focus:outline-none focus:ring-2 focus:ring-yellow-400">
              </div>

              <div class="md:col-span-2">
                <label class="block text-xs font-semibold text-gray-600 mb-1">Alamat</label>
                <textarea name="alamat" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400"><?= htmlspecialchars($staff['alamat'] ?? '') ?></textarea>
              </div>
            </div>

            <!-- Berkas Identitas -->
            <div class="pt-3 border-t border-gray-200 space-y-3">
              <div class="flex items-center justify-between flex-wrap gap-2">
                <label class="text-xs font-bold uppercase tracking-wider text-gray-600 flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-base text-blue-600">folder_shared</span>
                  <span>Berkas Identitas &amp; Dokumen (<?= count($berkasList) ?> file tersimpan)</span>
                </label>
                <label class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded-lg text-xs font-semibold cursor-pointer transition">
                  <span class="material-symbols-outlined text-sm">upload</span>
                  <span>Upload Berkas Tambahan</span>
                  <input type="file" id="detInputBerkas" name="berkas[]" multiple accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" class="hidden" onchange="handleDetailBerkasPreview(this)">
                </label>
              </div>

              <!-- Preview berkas baru yang akan diupload -->
              <div id="detBerkasQueueGrid" class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 hidden"></div>

              <!-- Berkas tersimpan di DB -->
              <?php if (empty($berkasList)): ?>
                <p class="text-xs text-gray-400 italic">Belum ada berkas yang diunggah untuk staff ini.</p>
              <?php else: ?>
                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3">
                  <?php foreach ($berkasList as $b):
                    $ext = strtolower(pathinfo($b['nama_file_asli'], PATHINFO_EXTENSION));
                    $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
                  ?>
                    <div class="relative border border-gray-200 rounded-xl p-2.5 bg-gray-50 flex items-center gap-2.5 group">
                      <a href="<?= htmlspecialchars($b['file_path']) ?>" target="_blank" class="shrink-0">
                        <?php if ($isImg): ?>
                          <img src="<?= htmlspecialchars($b['file_path']) ?>" alt="<?= htmlspecialchars($b['nama_file_asli']) ?>"
                            class="w-12 h-12 object-cover rounded-lg border border-gray-300 hover:opacity-80 transition">
                        <?php else: ?>
                          <div class="w-12 h-12 rounded-lg bg-blue-100 text-blue-700 flex items-center justify-center border border-blue-200">
                            <span class="material-symbols-outlined text-2xl">description</span>
                          </div>
                        <?php endif; ?>
                      </a>
                      <div class="min-w-0 flex-1">
                        <a href="<?= htmlspecialchars($b['file_path']) ?>" target="_blank"
                          class="block text-xs font-semibold text-gray-800 hover:text-blue-700 truncate"
                          title="<?= htmlspecialchars($b['nama_file_asli']) ?>">
                          <?= htmlspecialchars($b['nama_file_asli']) ?>
                        </a>
                        <span class="text-[10px] text-gray-400">
                          <?= max(1, (int)round(($b['file_size'] ?? 0) / 1024)) ?> KB
                        </span>
                      </div>
                      <button type="button" onclick="confirmHapusBerkas(<?= (int)$b['id'] ?>, <?= htmlspecialchars(json_encode($b['nama_file_asli']), ENT_QUOTES) ?>)"
                        class="p-1 text-red-500 hover:bg-red-100 rounded transition shrink-0" title="Hapus berkas">
                        <span class="material-symbols-outlined text-sm leading-none">delete</span>
                      </button>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="pt-3 flex justify-end">
              <button type="submit" class="px-5 py-2.5 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold transition flex items-center gap-1.5 shadow">
                <span class="material-symbols-outlined text-sm">save</span>
                <span>Simpan Perubahan Data Staff</span>
              </button>
            </div>
          </form>
        </div>

        <!-- BAGIAN 2: KASBON & JADWALKAN GAJI -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <!-- KASBON & RINCIAN PELUNASAN (2 kolom) -->
          <section class="lg:col-span-2 bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden flex flex-col">
            <div class="px-6 py-4 bg-yellow-50 border-b border-yellow-200 flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 class="text-base font-bold text-yellow-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-yellow-700">account_balance_wallet</span>
                  <span>Tracking Kasbon Staff</span>
                </h2>
                <p class="text-xs text-yellow-800 mt-0.5">
                  Tanggal Kasbon Terbaru: <strong><?= !empty($staff['tanggal_kasbon']) ? date('d/m/Y', strtotime($staff['tanggal_kasbon'])) : '-' ?></strong>
                </p>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="openAturKasbonModal()"
                  class="px-3 py-1.5 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold flex items-center gap-1 transition shadow-sm">
                  <span class="material-symbols-outlined text-sm">tune</span>
                  <span>Atur Kasbon</span>
                </button>
              </div>
            </div>

            <div class="p-6 space-y-5 flex-1">
              <!-- Total Kasbon Card -->
              <div class="flex flex-wrap items-center justify-between gap-4 p-4 rounded-xl border <?= (float)$staff['total_kasbon'] > 0 ? 'bg-red-50/70 border-red-200' : 'bg-green-50/70 border-green-200' ?>">
                <div>
                  <span class="text-xs font-semibold uppercase tracking-wider text-gray-600 block">Total Kasbon Aktif</span>
                  <span class="font-mono text-2xl font-extrabold <?= (float)$staff['total_kasbon'] > 0 ? 'text-red-700' : 'text-green-700' ?>">
                    <?= staff_format_rp($staff['total_kasbon']) ?>
                  </span>
                </div>
              </div>

              <!-- Tabel Rincian Pelunasan Kasbon -->
              <div>
                <h3 class="text-xs font-bold uppercase tracking-wider text-gray-600 mb-2">Rincian Pelunasan &amp; Riwayat Kasbon</h3>
                <div class="border border-gray-200 rounded-xl overflow-x-auto">
                  <table class="min-w-full text-xs divide-y divide-gray-200">
                    <thead class="bg-gray-800 text-yellow-400 uppercase">
                      <tr>
                        <th class="px-3.5 py-2.5 text-left">Tanggal</th>
                        <th class="px-3.5 py-2.5 text-left">Keterangan</th>
                        <th class="px-3.5 py-2.5 text-right">Jumlah</th>
                        <th class="px-3.5 py-2.5 text-center">Status</th>
                        <th class="px-3.5 py-2.5 text-center w-20">Aksi</th>
                      </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                      <?php if (empty($kasbonRows)): ?>
                        <tr>
                          <td colspan="5" class="px-4 py-6 text-center text-gray-400 italic">Belum ada catatan kasbon maupun cicilan.</td>
                        </tr>
                      <?php else: ?>
                        <?php
                        $totalKbRows = count($kasbonRows);
                        foreach ($kasbonRows as $krIdx => $kr):
                          $prevSisa = ($krIdx + 1 < $totalKbRows) ? (float)$kasbonRows[$krIdx + 1]['sisa_setelah'] : 0.0;
                          if ($kr['jenis'] === 'tambah') {
                            $isPay = false;
                            $jenisLabel = 'Penambahan Kasbon';
                          } elseif ($kr['jenis'] === 'cicilan' || $kr['jenis'] === 'lunas') {
                            $isPay = true;
                            $jenisLabel = 'Pelunasan';
                          } else {
                            // Data historis koreksi: jika sisa akhir >= sisa sebelumnya dikategorikan penambahan kasbon, selainnya pelunasan
                            $isPay = ((float)$kr['sisa_setelah'] < $prevSisa);
                            $jenisLabel = $isPay ? 'Pelunasan' : 'Penambahan Kasbon';
                          }
                          $ketSub = trim((string)($kr['keterangan'] ?? ''));
                          $showKetSub = ($ketSub !== '' && strcasecmp($ketSub, $jenisLabel) !== 0);
                        ?>
                          <tr class="hover:bg-gray-50">
                            <td class="px-3.5 py-2.5 font-mono text-gray-600 whitespace-nowrap">
                              <?= date('d/m/Y', strtotime($kr['tanggal'])) ?>
                            </td>
                            <td class="px-3.5 py-2.5">
                              <span class="font-bold <?= $isPay ? 'text-green-800' : 'text-red-800' ?>"><?= $jenisLabel ?></span>
                              <?php if ($showKetSub): ?>
                                <div class="text-[11px] text-gray-500"><?= htmlspecialchars($ketSub) ?></div>
                              <?php endif; ?>
                            </td>
                            <td class="px-3.5 py-2.5 text-right font-mono font-bold whitespace-nowrap <?= $isPay ? 'text-green-700' : 'text-red-700' ?>">
                              <?= $isPay ? '-' : ($kr['jenis'] === 'tambah' ? '+' : '') ?><?= staff_format_rp($kr['jumlah']) ?>
                              <div class="text-[10px] font-normal text-gray-400">Sisa: <?= staff_format_rp($kr['sisa_setelah']) ?></div>
                            </td>
                            <td class="px-3.5 py-2.5 text-center whitespace-nowrap">
                              <?php if ($kr['status'] === 'lunas'): ?>
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-green-100 text-green-700">Lunas</span>
                              <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-yellow-100 text-yellow-800">Belum Lunas</span>
                              <?php endif; ?>
                            </td>
                            <td class="px-3.5 py-2.5 text-center whitespace-nowrap">
                              <div class="inline-flex items-center gap-1">
                                <button type="button" onclick="openEditRiwayatKasbon(<?= (int)$kr['id'] ?>, <?= (float)$kr['jumlah'] ?>, '<?= htmlspecialchars($kr['tanggal']) ?>')"
                                  class="p-1 text-blue-600 hover:bg-blue-50 rounded" title="Edit">
                                  <span class="material-symbols-outlined text-sm leading-none">edit</span>
                                </button>
                                <button type="button" onclick="hapusRiwayatKasbon(<?= (int)$kr['id'] ?>)"
                                  class="p-1 text-red-600 hover:bg-red-50 rounded" title="Hapus">
                                  <span class="material-symbols-outlined text-sm leading-none">delete</span>
                                </button>
                              </div>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </section>

          <!-- JADWALKAN GAJI OTOMATIS (1 kolom) -->
          <section class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden flex flex-col">
            <div class="px-6 py-4 bg-blue-50 border-b border-blue-200">
              <h2 class="text-base font-bold text-blue-950 flex items-center gap-2">
                <span class="material-symbols-outlined text-blue-700">schedule_send</span>
                <span>Jadwalkan Gaji</span>
              </h2>
              <p class="text-xs text-blue-800 mt-0.5">Otomatisasi pengiriman gaji bulanan</p>
            </div>

            <form method="POST" action="detail-staff?id=<?= $idStaff ?>" class="p-6 space-y-4 text-sm flex-1 flex flex-col justify-between">
              <div class="space-y-4">
                <input type="hidden" name="action" value="simpan_jadwal_gaji">
                <?php
                $curJadwalTgl = !empty($staff['jadwal_tanggal'])
                  ? (int)$staff['jadwal_tanggal']
                  : (!empty($staff['jadwal_gaji']) ? (int)date('j', strtotime($staff['jadwal_gaji'])) : 0);
                $curJadwalJam = !empty($staff['jadwal_jam'])
                  ? substr((string)$staff['jadwal_jam'], 0, 5)
                  : (!empty($staff['jadwal_gaji']) ? date('H:i', strtotime($staff['jadwal_gaji'])) : '09:00');
                $hasActiveJadwal = ($curJadwalTgl > 0);
                ?>
                <div class="grid grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1.5">Tanggal (Tiap Bulan)</label>
                    <select name="jadwal_tanggal" class="w-full px-3 py-2 border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                      <option value="0">-- Pilih Tanggal --</option>
                      <?php for ($d = 1; $d <= 31; $d++): ?>
                        <option value="<?= $d ?>" <?= ($curJadwalTgl === $d) ? 'selected' : '' ?>>
                          Tanggal <?= $d ?>
                        </option>
                      <?php endfor; ?>
                    </select>
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1.5">Jam / Waktu (WIB)</label>
                    <input type="time" name="jadwal_jam" value="<?= htmlspecialchars($curJadwalJam) ?>"
                      class="w-full px-3 py-2 border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                  </div>
                </div>

                <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-600 space-y-1">
                  <p>Jika diisi, maka setiap bulan pada tanggal &amp; waktu tersebut gaji otomatis terkirim sebesar <strong><?= staff_format_rp($staff['gaji_bulanan']) ?></strong> (+ tambahan bulan aktif).</p>
                  <?php if ($hasActiveJadwal): ?>
                    <p class="text-green-700 font-semibold pt-1">
                      Aktif: setiap tanggal <?= $curJadwalTgl ?> pukul <?= htmlspecialchars($curJadwalJam) ?> WIB.
                    </p>
                  <?php endif; ?>
                </div>
              </div>

              <div class="space-y-2 pt-2">
                <button type="submit" class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-bold transition flex items-center justify-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">event_available</span>
                  <span>Simpan Jadwal Gaji</span>
                </button>
                <?php if ($hasActiveJadwal): ?>
                  <button type="submit" name="reset_jadwal" value="1" class="w-full py-2 bg-gray-100 hover:bg-red-50 text-gray-600 hover:text-red-700 border border-gray-200 rounded-lg text-xs font-semibold transition">
                    Nonaktifkan Jadwal
                  </button>
                <?php endif; ?>
              </div>
            </form>
          </section>
        </div>

        <!-- BAGIAN 3: RIWAYAT GAJI STAFF -->
        <section class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
          <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex items-center justify-between flex-wrap gap-2">
            <h2 class="text-base font-bold text-gray-800 flex items-center gap-2">
              <span class="material-symbols-outlined text-green-600">history</span>
              <span>Riwayat Gaji <?= htmlspecialchars($staff['nama']) ?></span>
            </h2>
            <a href="data-staff" class="text-xs font-semibold text-blue-700 hover:underline">
              Kelola Penggajian Bulanan &rarr;
            </a>
          </div>

          <div class="overflow-x-auto">
            <table class="min-w-full text-sm divide-y divide-gray-200">
              <thead class="bg-gray-800 text-yellow-400 text-xs uppercase tracking-wider">
                <tr>
                  <th class="px-4 py-3 text-left">Bulan Gajian</th>
                  <th class="px-4 py-3 text-center">Tanggal Gajian</th>
                  <th class="px-4 py-3 text-center">Status</th>
                  <th class="px-4 py-3 text-right">Total Jumlah Gaji</th>
                  <th class="px-4 py-3 text-center w-36">Aksi</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 bg-white">
                <?php foreach ($riwayatGajiList as $rg): ?>
                  <tr class="hover:bg-yellow-50/40 transition">
                    <td class="px-4 py-3 font-semibold text-gray-900">
                      <?= htmlspecialchars($rg['bulan_label']) ?>
                    </td>
                    <td class="px-4 py-3 text-center font-mono text-gray-700">
                      <?= !empty($rg['tanggal_gajian']) ? date('d/m/Y H:i', strtotime($rg['tanggal_gajian'])) : '' ?>
                    </td>
                    <td class="px-4 py-3 text-center">
                      <?php if ($rg['status'] === 'terkirim'): ?>
                        <span class="inline-flex items-center justify-center text-green-600" title="Gaji Sudah Terkirim">
                          <span class="material-symbols-outlined text-xl">check_circle</span>
                        </span>
                      <?php else: ?>
                        <!-- Kosongkan jika belum gajian -->
                      <?php endif; ?>
                    </td>
                    <td class="px-4 py-3 text-right font-mono font-bold text-gray-900">
                      <?= staff_format_rp($rg['total_gaji']) ?>
                      <?php if ($rg['is_custom_pokok']): ?>
                        <div class="text-[10px] font-sans font-semibold text-blue-600">Gaji utama diedit: <?= staff_format_rp($rg['gaji_pokok']) ?></div>
                      <?php endif; ?>
                      <?php if (($rg['lembur_total'] ?? 0) > 0): ?>
                        <div class="text-[11px] font-normal text-blue-600">
                          (Termasuk +<?= staff_format_rp($rg['lembur_total']) ?> lembur <?= rtrim(rtrim(number_format($rg['lembur_jam'], 2, ',', '.'), '0'), ',') ?> jam)
                        </div>
                      <?php endif; ?>
                      <?php if (($rg['kontainer_total'] ?? 0) > 0): ?>
                        <div class="text-[11px] font-normal text-indigo-600">
                          (Termasuk +<?= staff_format_rp($rg['kontainer_total']) ?> kontainer <?= staff_format_kontainer_summary((int)($rg['kontainer_20_jumlah'] ?? 0), (int)($rg['kontainer_40_jumlah'] ?? 0), (int)$rg['kontainer_jumlah'], (string)$rg['kontainer_ukuran']) ?>)
                        </div>
                      <?php endif; ?>
                      <?php if ($rg['total_tambahan'] > 0): ?>
                        <div class="text-[11px] font-normal text-green-600">
                          (Termasuk +<?= staff_format_rp($rg['total_tambahan']) ?> tambahan)
                        </div>
                      <?php endif; ?>
                      <?php if (($rg['potongan_kasbon'] ?? 0) > 0): ?>
                        <div class="text-[11px] font-normal text-red-600">
                          (Potongan kasbon -<?= staff_format_rp($rg['potongan_kasbon']) ?>)
                        </div>
                      <?php endif; ?>
                    </td>
                    <td class="px-4 py-3 text-center whitespace-nowrap">
                      <div class="inline-flex items-center justify-center gap-1.5">
                        <button type="button" onclick="openRincianGajiModal('<?= htmlspecialchars($rg['key']) ?>')"
                          class="p-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 transition inline-flex items-center justify-center"
                          title="Detail &amp; Edit Gaji">
                          <span class="material-symbols-outlined text-lg leading-none">visibility</span>
                        </button>
                        <a href="slip-gaji?id_staff=<?= $idStaff ?>&bulan=<?= (int)$rg['bulan'] ?>&tahun=<?= (int)$rg['tahun'] ?>" target="_blank"
                          class="p-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 transition inline-flex items-center justify-center"
                          title="Slip Gaji Bulanan">
                          <span class="material-symbols-outlined text-lg leading-none">description</span>
                        </a>
                        <button type="button" onclick="openSingleWaSlip(RINCIAN_GAJI_DATA['<?= htmlspecialchars($rg['key']) ?>'])"
                          class="p-1.5 rounded-lg bg-green-50 hover:bg-green-100 text-green-700 transition inline-flex items-center justify-center"
                          title="Kirim Slip Gaji via WhatsApp">
                          <?= staff_wa_icon_svg('w-4 h-4') ?>
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot class="bg-gray-100 border-t-2 border-gray-300 font-bold text-gray-900">
                <tr>
                  <td colspan="3" class="px-4 py-3.5 text-right uppercase tracking-wider text-xs text-gray-600">
                    Total Riwayat Gaji:
                  </td>
                  <td class="px-4 py-3.5 text-right font-mono text-base text-green-700 whitespace-nowrap">
                    <?= staff_format_rp($grandTotalRiwayatGaji) ?>
                  </td>
                  <td class="px-4 py-3.5"></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>
      </main>
    </div>
  </div>

  <!-- MODAL: TAMBAH KASBON -->
  <div id="modalTambahKasbon" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
      <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between">
        <h3 class="text-base font-bold flex items-center gap-2">
          <span class="material-symbols-outlined text-yellow-400">add_card</span>
          <span>Tambah Kasbon Staff</span>
        </h3>
        <button type="button" onclick="closeModal('modalTambahKasbon')" class="text-gray-400 hover:text-white">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>
      <form method="POST" action="detail-staff?id=<?= $idStaff ?>" class="p-6 space-y-4 text-sm">
        <input type="hidden" name="action" value="tambah_kasbon">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Kasbon (Rp)</label>
          <input type="text" inputmode="numeric" name="jumlah_kasbon" required placeholder="Contoh: 1.000.000"
            class="format-number w-full px-3 py-2 border border-gray-300 rounded-lg font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Kasbon</label>
          <input type="date" name="tanggal_kasbon" value="<?= date('Y-m-d') ?>" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Keterangan (Opsional)</label>
          <input type="text" name="keterangan" placeholder="Keperluan kasbon..."
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" onclick="closeModal('modalTambahKasbon')" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold">Batal</button>
          <button type="submit" class="px-5 py-2 bg-yellow-600 hover:bg-yellow-700 text-white rounded-lg text-xs font-bold">Simpan Kasbon</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: ATUR KASBON (PELUNASAN & TAMBAH KASBON BARU) -->
  <div id="modalAturKasbon" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg max-h-[90vh] flex flex-col overflow-hidden">
      <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between shrink-0">
        <div>
          <h3 class="text-base font-bold flex items-center gap-2">
            <span class="material-symbols-outlined text-yellow-400">tune</span>
            <span>Atur Pelunasan Kasbon</span>
          </h3>
          <p class="text-xs text-gray-300">Sisa Kasbon Saat Ini: <strong class="text-yellow-300"><?= staff_format_rp($staff['total_kasbon']) ?></strong></p>
        </div>
        <button type="button" onclick="closeModal('modalAturKasbon')" class="text-gray-400 hover:text-white">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>

      <div class="p-6 overflow-y-auto space-y-5 text-sm">
        <!-- Form Pelunasan / Cicilan -->
        <form id="formAturPelunasanKasbon" method="POST" action="detail-staff?id=<?= $idStaff ?>" class="space-y-4">
          <input type="hidden" name="action" value="atur_kasbon">

          <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-6">
              <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-gray-800">
                <input type="radio" name="metode_kasbon" value="lunas" onchange="toggleAturCicilan()" class="w-4 h-4 text-green-600">
                <span>Lunas (Otomatis 0)</span>
              </label>
              <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-gray-800">
                <input type="radio" name="metode_kasbon" value="dicicil" onchange="toggleAturCicilan()" class="w-4 h-4 text-yellow-600" checked>
                <span>Dicicil</span>
              </label>
            </div>
            <button type="button" id="btnToggleAturTambahKasbon" onclick="toggleAturTambahKasbonPanel(true)"
              class="px-3 py-1.5 bg-yellow-600 hover:bg-yellow-700 text-white rounded-lg text-xs font-bold flex items-center gap-1 transition shadow-sm">
              <span class="material-symbols-outlined text-sm">add</span>
              <span>Tambah Kasbon Baru</span>
            </button>
          </div>

          <div id="aturCicilanFields" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Cicilan (Rp)</label>
              <input type="text" inputmode="numeric" name="jumlah_cicilan" id="aturJumlahCicilan" required placeholder="Contoh: 500.000"
                class="format-number w-full px-3 py-2 border border-gray-300 rounded-lg font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Bayar</label>
              <input type="date" name="tanggal_pelunasan" value="<?= date('Y-m-d') ?>" required
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>
          </div>

          <div class="flex justify-end gap-2">
            <button type="button" onclick="closeModal('modalAturKasbon')" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold">Tutup</button>
            <button type="submit" class="px-5 py-2 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold transition">Simpan Pelunasan</button>
          </div>
        </form>

        <!-- Form Inline Tambah Kasbon Baru -->
        <form id="formAturTambahKasbon" method="POST" action="detail-staff?id=<?= $idStaff ?>" class="hidden bg-yellow-50 border border-yellow-200 rounded-xl p-4 space-y-3">
          <input type="hidden" name="action" value="tambah_kasbon">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase tracking-wider text-yellow-900 flex items-center gap-1.5">
              <span class="material-symbols-outlined text-base text-yellow-700">add_card</span>
              <span>Penambahan Kasbon Baru</span>
            </h4>
            <button type="button" onclick="toggleAturTambahKasbonPanel(false)" class="text-xs text-gray-600 hover:text-gray-900 font-semibold">
              &larr; Kembali ke Pelunasan
            </button>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Kasbon (Rp)</label>
              <input type="text" inputmode="numeric" name="jumlah_kasbon" required placeholder="Contoh: 500.000"
                class="format-number w-full px-3 py-2 bg-white border border-gray-300 rounded-lg font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Kasbon</label>
              <input type="date" name="tanggal_kasbon" value="<?= date('Y-m-d') ?>" required
                class="w-full px-3 py-2 bg-white border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>
          </div>
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Catatan (Opsional)</label>
            <input type="text" name="keterangan" placeholder="Keperluan penambahan kasbon..."
              class="w-full px-3 py-2 bg-white border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <button type="button" onclick="toggleAturTambahKasbonPanel(false)" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold">Batal</button>
            <button type="submit" class="px-5 py-2 bg-yellow-600 hover:bg-yellow-700 text-white rounded-lg text-xs font-bold transition">Simpan Penambahan Kasbon</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- MODAL: EDIT RIWAYAT KASBON / CICILAN -->
  <div id="modalEditRiwayatKasbon" class="hidden fixed inset-0 bg-black/60 z-[60] flex items-center justify-center p-4">
    <div class="bg-white rounded-xl shadow-2xl w-full max-w-sm overflow-hidden">
      <div class="px-5 py-3.5 bg-gray-900 text-white flex items-center justify-between">
        <h4 class="text-sm font-bold">Edit Nominal Kasbon / Cicilan</h4>
        <button type="button" onclick="closeModal('modalEditRiwayatKasbon')" class="text-gray-400 hover:text-white">
          <span class="material-symbols-outlined text-base">close</span>
        </button>
      </div>
      <form method="POST" action="detail-staff?id=<?= $idStaff ?>" class="p-5 space-y-4 text-sm">
        <input type="hidden" name="action" value="edit_cicilan_kasbon">
        <input type="hidden" name="id_riwayat" id="detEditRiwId">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah (Rp)</label>
          <input type="text" inputmode="numeric" name="jumlah_cicilan_edit" id="detEditRiwJumlah" required
            class="format-number w-full px-3 py-2 border border-gray-300 rounded-lg font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal</label>
          <input type="date" name="tanggal_cicilan_edit" id="detEditRiwTanggal" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>
        <div class="flex justify-end gap-2">
          <button type="button" onclick="closeModal('modalEditRiwayatKasbon')" class="px-3.5 py-2 bg-gray-200 text-gray-800 rounded-lg text-xs font-bold">Batal</button>
          <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-xs font-bold">Simpan</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Forms Hidden -->
  <form id="formHapusBerkas" method="POST" action="detail-staff?id=<?= $idStaff ?>" class="hidden">
    <input type="hidden" name="action" value="hapus_berkas">
    <input type="hidden" name="id_berkas" id="delIdBerkas">
  </form>

  <form id="formHapusRiwKasbon" method="POST" action="detail-staff?id=<?= $idStaff ?>" class="hidden">
    <input type="hidden" name="action" value="hapus_cicilan_kasbon">
    <input type="hidden" name="id_riwayat" id="delIdRiwKasbon">
  </form>

  <?php staff_render_gaji_modals("detail-staff?id={$idStaff}", $gajiLabelsJs, false); ?>

  <script>
    const RINCIAN_GAJI_DATA = <?= staff_json_encode($rincianGajiJs, '{}') ?>;
    registerStaffDropdownStore('divisi', <?= staff_json_encode($divisiJs, '[]') ?>);

    const detailDivisiDropdown = new StaffCustomDropdown({
      container: '#mountDetailDivisi',
      storeKey: 'divisi',
      ajaxPrefix: 'divisi',
      inputName: 'divisi',
      placeholder: '-- Pilih Divisi --',
      addNewTitle: 'Add Divisi',
      addNewPlaceholder: 'Ketik nama divisi baru...',
      initialValue: <?= staff_json_encode($staff['divisi'] ?? '', '""') ?>,
      required: true
    });

    function escHtml(str) {
      const d = document.createElement('div');
      d.textContent = str ?? '';
      return d.innerHTML;
    }

    function openModal(id) {
      const m = document.getElementById(id);
      if (m) m.classList.remove('hidden');
    }

    function closeModal(id) {
      const m = document.getElementById(id);
      if (m) m.classList.add('hidden');
    }

    function openTambahKasbonModal() {
      openModal('modalTambahKasbon');
    }

    function openAturKasbonModal() {
      toggleAturTambahKasbonPanel(false);
      toggleAturCicilan();
      openModal('modalAturKasbon');
    }

    function toggleAturTambahKasbonPanel(forceShow) {
      const formPelunasan = document.getElementById('formAturPelunasanKasbon');
      const formTambah = document.getElementById('formAturTambahKasbon');
      const btnToggle = document.getElementById('btnToggleAturTambahKasbon');
      if (!formPelunasan || !formTambah) return;
      const showTambah = (typeof forceShow === 'boolean') ? forceShow : formTambah.classList.contains('hidden');
      if (showTambah) {
        formPelunasan.classList.add('hidden');
        formTambah.classList.remove('hidden');
        if (btnToggle) btnToggle.classList.add('opacity-60');
      } else {
        formTambah.classList.add('hidden');
        formPelunasan.classList.remove('hidden');
        if (btnToggle) btnToggle.classList.remove('opacity-60');
      }
    }

    function toggleAturCicilan() {
      const mode = document.querySelector('#modalAturKasbon input[name="metode_kasbon"]:checked')?.value || 'dicicil';
      const wrap = document.getElementById('aturCicilanFields');
      const inp = document.getElementById('aturJumlahCicilan');
      if (mode === 'lunas') {
        wrap.classList.add('hidden');
        if (inp) inp.required = false;
      } else {
        wrap.classList.remove('hidden');
        if (inp) inp.required = true;
      }
    }

    function openEditRiwayatKasbon(idRiw, jumlah, tgl) {
      document.getElementById('detEditRiwId').value = idRiw;
      document.getElementById('detEditRiwJumlah').value = staffFormatNumber(Math.round(jumlah));
      document.getElementById('detEditRiwTanggal').value = tgl || '';
      openModal('modalEditRiwayatKasbon');
    }

    function hapusRiwayatKasbon(idRiw) {
      if (!confirm('Hapus baris kasbon/cicilan ini? Total kasbon akan dihitung ulang.')) return;
      document.getElementById('delIdRiwKasbon').value = idRiw;
      document.getElementById('formHapusRiwKasbon').submit();
    }

    function confirmHapusBerkas(idBerkas, namaFile) {
      if (!confirm('Hapus berkas "' + namaFile + '"?')) return;
      document.getElementById('delIdBerkas').value = idBerkas;
      document.getElementById('formHapusBerkas').submit();
    }

    function toggleDetailCustomArea(val) {
      const wrap = document.getElementById('detAreaCustomWrap');
      const el = document.getElementById('detAreaCustom');
      if (val === '__custom__') {
        wrap.classList.remove('hidden');
        el.focus();
      } else {
        wrap.classList.add('hidden');
      }
    }

    function validateDetailProfilForm() {
      const divInput = document.querySelector('#mountDetailDivisi input[type="hidden"][name="divisi"]');
      if (!divInput || !divInput.value.trim()) {
        alert('Silakan pilih Divisi staff.');
        return false;
      }
      return true;
    }

    // Preview berkas baru di halaman detail
    let detBerkasDT = new DataTransfer();

    function handleDetailBerkasPreview(inputEl) {
      if (inputEl.files && inputEl.files.length > 0) {
        Array.from(inputEl.files).forEach(f => detBerkasDT.items.add(f));
        inputEl.files = detBerkasDT.files;
      }
      renderDetBerkasPreviews();
    }

    function removeDetQueuedBerkas(idx) {
      const ndt = new DataTransfer();
      Array.from(detBerkasDT.files).forEach((f, i) => {
        if (i !== idx) ndt.items.add(f);
      });
      detBerkasDT = ndt;
      document.getElementById('detInputBerkas').files = detBerkasDT.files;
      renderDetBerkasPreviews();
    }

    function renderDetBerkasPreviews() {
      const grid = document.getElementById('detBerkasQueueGrid');
      grid.innerHTML = '';
      const files = Array.from(detBerkasDT.files);
      if (files.length === 0) {
        grid.classList.add('hidden');
        return;
      }
      grid.classList.remove('hidden');
      files.forEach((file, idx) => {
        const card = document.createElement('div');
        card.className = 'relative border border-blue-200 bg-blue-50/40 rounded-lg p-2 flex items-center gap-2';
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'absolute -top-2 -right-2 w-5 h-5 rounded-full bg-red-600 text-white text-xs flex items-center justify-center';
        btn.innerHTML = '&times;';
        btn.onclick = () => removeDetQueuedBerkas(idx);

        if (file.type && file.type.startsWith('image/')) {
          const img = document.createElement('img');
          img.className = 'w-10 h-10 object-cover rounded border';
          const reader = new FileReader();
          reader.onload = (ev) => {
            img.src = ev.target.result;
          };
          reader.readAsDataURL(file);
          card.appendChild(img);
        } else {
          const ic = document.createElement('div');
          ic.className = 'w-10 h-10 rounded bg-blue-100 text-blue-700 flex items-center justify-center';
          ic.innerHTML = '<span class="material-symbols-outlined text-lg">description</span>';
          card.appendChild(ic);
        }
        const meta = document.createElement('div');
        meta.className = 'min-w-0 flex-1 text-xs';
        meta.innerHTML = `<div class="font-semibold text-gray-800 truncate">${escHtml(file.name)}</div><div class="text-[10px] text-blue-600">Siap diupload (klik Simpan)</div>`;
        card.appendChild(meta);
        card.appendChild(btn);
        grid.appendChild(card);
      });
    }

    // Modal Detail & Edit Gaji (disamakan dengan Modal Detail Gajian pada halaman Sistem Penggajian)
    function openRincianGajiModal(pKey) {
      openDetailGajiByObj(RINCIAN_GAJI_DATA[pKey]);
    }
  </script>
</body>

</html>