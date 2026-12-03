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

// Handle AJAX dropdown master CRUD (gaji_label & divisi)
staff_handle_master_ajax($db);

// Jalankan auto-dispatch gaji terjadwal sebelum memuat data
staff_auto_process_scheduled_salaries($db);

$filterBulan = isset($_GET['bulan']) ? max(1, min(12, (int)$_GET['bulan'])) : (int)date('n');
$filterTahun = isset($_GET['tahun']) ? max(2020, min(2099, (int)$_GET['tahun'])) : (int)date('Y');
$bulanList = staff_bulan_list();
$namaBulanAktif = staff_bulan_nama($filterBulan);
$bulanLabelLengkap = $namaBulanAktif . ' ' . $filterTahun;

$userId = (int)($_SESSION['user_id'] ?? 0);
$pBulanPost = isset($_POST['bulan']) ? max(1, min(12, (int)$_POST['bulan'])) : $filterBulan;
$pTahunPost = isset($_POST['tahun']) ? max(2020, min(2099, (int)$_POST['tahun'])) : $filterTahun;

// Handle semua aksi POST gaji & kasbon melalui helper terpusat
staff_handle_gaji_kasbon_post($db, $userId, "data-staff?bulan={$pBulanPost}&tahun={$pTahunPost}");

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

// =========================================================
// LOAD DATA STAFF YANG BERHAK MENDAPAT GAJI DI PERIODE DIPILIH
// =========================================================
$gajiLabels = staff_get_gaji_labels($db);
$gajiLabelsJs = array_map(fn($x) => ['id' => (int)$x['id'], 'nama' => $x['nama_label']], $gajiLabels);

$selectedYm = ($filterTahun * 100) + $filterBulan;

// Filter staff berdasarkan tanggal_masuk: staff yang baru masuk setelah bulan terpilih tidak dimunculkan
$staffRows = [];
$resStaff = $db->query("
    SELECT s.*, 
           sg.id AS sg_id,
           sg.gaji_pokok AS sg_pokok,
           sg.is_gaji_pokok_custom AS sg_is_custom,
           sg.lembur_jam AS sg_lembur_jam,
           sg.lembur_tarif AS sg_lembur_tarif,
           sg.lembur_total AS sg_lembur_total,
           sg.kontainer_ukuran AS sg_kontainer_ukuran,
           sg.kontainer_jumlah AS sg_kontainer_jumlah,
           sg.kontainer_tarif AS sg_kontainer_tarif,
           sg.kontainer_total AS sg_kontainer_total,
           sg.kontainer_20_jumlah AS sg_k20_jumlah,
           sg.kontainer_20_tarif AS sg_k20_tarif,
           sg.kontainer_20_total AS sg_k20_total,
           sg.kontainer_40_jumlah AS sg_k40_jumlah,
           sg.kontainer_40_tarif AS sg_k40_tarif,
           sg.kontainer_40_total AS sg_k40_total,
           sg.total_tambahan AS sg_tambahan,
           sg.potongan_kasbon AS sg_potongan_kasbon,
           sg.total_gaji AS sg_total,
           sg.tanggal_gajian AS sg_tgl_gajian,
           sg.status AS sg_status,
           sg.is_auto AS sg_is_auto
    FROM staff s
    LEFT JOIN staff_gaji sg ON sg.id_staff = s.id AND sg.bulan = $filterBulan AND sg.tahun = $filterTahun
    WHERE s.status = 'aktif'
      AND (
        s.tanggal_masuk IS NULL
        OR (YEAR(s.tanggal_masuk) * 100 + MONTH(s.tanggal_masuk)) <= $selectedYm
        OR sg.id IS NOT NULL
      )
    ORDER BY s.nama ASC
");
if ($resStaff) {
  while ($r = $resStaff->fetch_assoc()) {
    $staffRows[] = $r;
  }
}

// Ambil seluruh tambahan gaji untuk bulan & tahun aktif, kelompokkan by id_staff
$tambahanByStaff = [];
$stTmb = $db->prepare("SELECT id, id_staff, label, jumlah, keterangan, created_at FROM staff_gaji_tambahan WHERE bulan = ? AND tahun = ? ORDER BY id ASC");
$stTmb->bind_param("ii", $filterBulan, $filterTahun);
$stTmb->execute();
$resTmb = $stTmb->get_result();
while ($rt = $resTmb->fetch_assoc()) {
  $sid = (int)$rt['id_staff'];
  $tambahanByStaff[$sid][] = $rt;
}
$stTmb->close();

// Ambil riwayat kasbon seluruh staff untuk ditampilkan di modal detail
$kasbonHistByStaff = [];
$resKb = $db->query("SELECT id, id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, bulan_gaji, tahun_gaji FROM staff_kasbon_riwayat ORDER BY tanggal DESC, id DESC");
if ($resKb) {
  while ($rk = $resKb->fetch_assoc()) {
    $sid = (int)$rk['id_staff'];
    $kasbonHistByStaff[$sid][] = $rk;
  }
}

// Hitung angka akhir tiap baris dan grand total
$grandGajiBulanan = 0.0;
$grandTotalGaji = 0.0;
$modalDataByStaff = [];

foreach ($staffRows as &$sr) {
  $sid = (int)$sr['id'];
  $tambahanItems = $tambahanByStaff[$sid] ?? [];
  $sumTambahan = 0.0;
  foreach ($tambahanItems as $ti) {
    $sumTambahan += (float)$ti['jumlah'];
  }

  $statusGaji = $sr['sg_status'] ?? 'belum';
  $isCustomPokok = ((int)($sr['sg_is_custom'] ?? 0) === 1);
  $gajiPokok = ($isCustomPokok || ($statusGaji === 'terkirim' && (float)($sr['sg_pokok'] ?? 0) > 0))
    ? (float)$sr['sg_pokok']
    : (float)$sr['gaji_bulanan'];
  $lemburJam = (float)($sr['sg_lembur_jam'] ?? 0);
  $lemburTarif = (float)($sr['sg_lembur_tarif'] ?? 0);
  $lemburTotal = (float)($sr['sg_lembur_total'] ?? 0);
  $kontainerUkuran = (($sr['sg_kontainer_ukuran'] ?? '20') === '40') ? '40' : '20';
  $kontainerJumlah = (int)($sr['sg_kontainer_jumlah'] ?? 0);
  $kontainerTarif = (float)($sr['sg_kontainer_tarif'] ?? 0);
  $kontainerTotal = (float)($sr['sg_kontainer_total'] ?? 0);
  $k20Jumlah = (int)($sr['sg_k20_jumlah'] ?? 0);
  $k20Tarif = (float)($sr['sg_k20_tarif'] ?? 0);
  $k20Total = (float)($sr['sg_k20_total'] ?? 0);
  $k40Jumlah = (int)($sr['sg_k40_jumlah'] ?? 0);
  $k40Tarif = (float)($sr['sg_k40_tarif'] ?? 0);
  $k40Total = (float)($sr['sg_k40_total'] ?? 0);
  $potonganKasbon = (float)($sr['sg_potongan_kasbon'] ?? 0);
  $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $sumTambahan, $potonganKasbon, $kontainerTotal);

  $sr['calc_gaji_pokok'] = $gajiPokok;
  $sr['calc_is_custom_pokok'] = $isCustomPokok;
  $sr['calc_lembur_jam'] = $lemburJam;
  $sr['calc_lembur_total'] = $lemburTotal;
  $sr['calc_kontainer_ukuran'] = $kontainerUkuran;
  $sr['calc_kontainer_jumlah'] = $kontainerJumlah;
  $sr['calc_kontainer_total'] = $kontainerTotal;
  $sr['calc_k20_jumlah'] = $k20Jumlah;
  $sr['calc_k40_jumlah'] = $k40Jumlah;
  $sr['calc_tambahan'] = $sumTambahan;
  $sr['calc_potongan_kasbon'] = $potonganKasbon;
  $sr['calc_total_gaji'] = $totalGaji;
  $sr['calc_status'] = $statusGaji;
  $sr['calc_tgl_gajian'] = $sr['sg_tgl_gajian'] ?? null;

  $grandGajiBulanan += $gajiPokok;
  $grandTotalGaji += $totalGaji;

  $modalDataByStaff[$sid] = [
    'id' => $sid,
    'bulan' => $filterBulan,
    'tahun' => $filterTahun,
    'bulan_label' => $bulanLabelLengkap,
    'nama' => $sr['nama'],
    'divisi' => $sr['divisi'] ?: '-',
    'area' => $sr['area'] ?: '-',
    'jabatan' => $sr['jabatan'] ?: '-',
    'gaji_patokan' => (float)$sr['gaji_bulanan'],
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
    'total_tambahan' => $sumTambahan,
    'potongan_kasbon' => $potonganKasbon,
    'total_gaji' => $totalGaji,
    'status_gaji' => $statusGaji,
    'tanggal_gajian' => $sr['calc_tgl_gajian'] ? date('d/m/Y H:i', strtotime($sr['calc_tgl_gajian'])) : '',
    'tanggal_gajian_iso' => $sr['calc_tgl_gajian'] ? date('Y-m-d\TH:i', strtotime($sr['calc_tgl_gajian'])) : '',
    'is_auto' => (int)($sr['sg_is_auto'] ?? 0),
    'total_kasbon' => (float)$sr['total_kasbon'],
    'tanggal_kasbon' => $sr['tanggal_kasbon'] ? date('d/m/Y', strtotime($sr['tanggal_kasbon'])) : '-',
    'wa_normalized' => staff_normalize_wa($sr['no_whatsapp'] ?? ''),
    'slip_url' => staff_build_slip_url($sid, $filterBulan, $filterTahun),
    'tambahan_items' => array_map(fn($x) => [
      'id' => (int)$x['id'],
      'label' => $x['label'],
      'jumlah' => (float)$x['jumlah'],
      'keterangan' => $x['keterangan'] ?? ''
    ], $tambahanItems),
    'kasbon_history' => array_map(fn($x) => [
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
    ], $kasbonHistByStaff[$sid] ?? [])
  ];
}
unset($sr);

$minYear = 2024;
$maxYear = max((int)date('Y') + 1, $filterTahun);
?>
<!DOCTYPE html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Data Staff &amp; Penggajian - Fayyfir</title>
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined" rel="stylesheet" />
  <?php include __DIR__ . '/staff-ui-shared.php'; ?>
</head>

<body class="bg-gray-100 text-gray-800 min-h-screen">
  <div class="flex min-h-screen">
    <?php staff_render_sidebar('penggajian'); ?>

    <div class="flex-1 flex flex-col min-w-0">
      <!-- Topbar -->
      <header class="bg-gray-900 text-white px-6 py-4 flex items-center justify-between shadow sticky top-0 z-30">
        <div class="flex items-center space-x-3">
          <button onclick="toggleSidebar()" class="lg:hidden text-white focus:outline-none">
            <span class="material-symbols-outlined">menu</span>
          </button>
          <div>
            <h1 class="text-lg font-semibold leading-tight">Sistem Penggajian &amp; Data Staff</h1>
            <p class="text-xs text-gray-400">
              Terintegrasi Fayyfir 1 &amp; Fayyfir 2 (Data Terpusat)
            </p>
          </div>
        </div>
        <div class="flex items-center space-x-4">
          <span class="hidden sm:inline text-xs text-gray-300">
            Halo, <strong><?= htmlspecialchars($_SESSION['user_name'] ?? 'User') ?></strong>
          </span>
          <a href="logout" class="text-sm text-gray-300 hover:text-yellow-400 flex items-center space-x-1 transition">
            <span class="material-symbols-outlined text-sm">logout</span>
            <span>Keluar</span>
          </a>
        </div>
      </header>

      <!-- Main Content -->
      <main class="p-6 space-y-6 flex-1">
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

        <!-- Header & Actions -->
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
          <div>
            <h2 class="text-2xl font-bold text-gray-800">
              Gaji Bulan <?= htmlspecialchars($namaBulanAktif) ?> <?= $filterTahun ?>
            </h2>
            <p class="text-xs text-gray-500 mt-0.5">
              Menampilkan staff aktif sesuai tanggal mulai kerja pada periode terpilih.
            </p>
          </div>
          <div class="flex items-center gap-3">
            <a href="daftar-staff" class="inline-flex items-center gap-2 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 px-4 py-2.5 rounded-lg text-sm font-semibold shadow transition">
              <span class="material-symbols-outlined text-base text-yellow-400">groups</span>
              <span>Data Staff</span>
            </a>
          </div>
        </div>

        <!-- Filter Bulan, Tahun & Search -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
          <!-- Dropdown Filter Bulan & Tahun (Dipisah) -->
          <form method="GET" action="data-staff" class="flex flex-wrap items-center gap-3">
            <div>
              <label for="filterBulan" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-500 mb-1">Bulan</label>
              <select id="filterBulan" name="bulan" onchange="this.form.submit()" class="border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400 font-medium text-gray-800">
                <?php foreach ($bulanList as $numBln => $nmBln): ?>
                  <option value="<?= $numBln ?>" <?= ($numBln === $filterBulan) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($nmBln) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="filterTahun" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-500 mb-1">Tahun</label>
              <select id="filterTahun" name="tahun" onchange="this.form.submit()" class="border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400 font-medium text-gray-800">
                <?php for ($yr = $minYear; $yr <= $maxYear; $yr++): ?>
                  <option value="<?= $yr ?>" <?= ($yr === $filterTahun) ? 'selected' : '' ?>>
                    <?= $yr ?>
                  </option>
                <?php endfor; ?>
              </select>
            </div>
          </form>

          <!-- Search Nama, Divisi, Area -->
          <div class="flex-1 max-w-md">
            <label for="searchGajiInput" class="block text-[11px] font-semibold uppercase tracking-wider text-gray-500 mb-1">Cari Staff</label>
            <div class="relative">
              <span class="material-symbols-outlined absolute left-3 top-2.5 text-gray-400 text-sm">search</span>
              <input type="text" id="searchGajiInput" oninput="filterGajiTable()"
                placeholder="Cari berdasarkan nama, divisi, atau area..."
                class="w-full pl-9 pr-8 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400 bg-gray-50 focus:bg-white transition" />
              <button type="button" id="clearSearchGajiBtn" onclick="clearSearchGaji()" class="hidden absolute right-2.5 top-2 text-gray-400 hover:text-gray-600">
                <span class="material-symbols-outlined text-sm">close</span>
              </button>
            </div>
          </div>
        </div>

        <!-- Tabel Gaji Bulanan -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
          <div class="px-5 py-3.5 bg-gray-50 border-b border-gray-200 flex items-center justify-between flex-wrap gap-2">
            <h3 class="font-bold text-gray-800 text-base flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-600 text-lg">payments</span>
              <span>Gaji Bulan <?= htmlspecialchars($namaBulanAktif) ?> (<?= $filterTahun ?>)</span>
            </h3>
            <span id="gajiCountBadge" class="text-xs font-medium bg-white border border-gray-200 text-gray-600 px-3 py-1 rounded-full">
              Menampilkan <?= count($staffRows) ?> Staff
            </span>
          </div>

          <div class="overflow-x-auto">
            <table class="min-w-full text-sm divide-y divide-gray-200">
              <thead class="bg-gray-800 text-yellow-400 text-xs uppercase tracking-wider">
                <tr>
                  <th class="px-3 py-3 text-center w-10">
                    <input type="checkbox" id="chkSelectAllGaji" onchange="toggleSelectAllGaji(this)" class="w-4 h-4 rounded cursor-pointer" title="Pilih semua yang tampil">
                  </th>
                  <th class="px-4 py-3 text-left">Nama Karyawan</th>
                  <th class="px-4 py-3 text-left">Divisi</th>
                  <th class="px-4 py-3 text-left">Area</th>
                  <th class="px-4 py-3 text-right">Gaji Perbulan</th>
                  <th class="px-4 py-3 text-right">Total Gaji</th>
                  <th class="px-4 py-3 text-center">Tanggal Gajian</th>
                  <th class="px-4 py-3 text-center w-44">Aksi</th>
                </tr>
              </thead>
              <tbody id="gajiTableBody" class="divide-y divide-gray-100 bg-white">
                <?php if (empty($staffRows)): ?>
                  <tr id="emptyGajiRow">
                    <td colspan="8" class="px-4 py-10 text-center text-gray-400">
                      <span class="material-symbols-outlined text-4xl block mb-2 text-gray-300">group_off</span>
                      Tidak ada staff yang menerima gaji pada bulan <strong><?= htmlspecialchars($bulanLabelLengkap) ?></strong>.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($staffRows as $row):
                    $sid = (int)$row['id'];
                    $searchTerms = strtolower(trim($row['nama'] . ' ' . ($row['divisi'] ?? '') . ' ' . ($row['area'] ?? '')));
                  ?>
                    <tr class="gaji-row hover:bg-yellow-50/40 transition"
                      data-search="<?= htmlspecialchars($searchTerms) ?>"
                      data-pokok="<?= (float)$row['calc_gaji_pokok'] ?>"
                      data-total="<?= (float)$row['calc_total_gaji'] ?>">
                      <td class="px-3 py-3 text-center">
                        <input type="checkbox" class="gaji-row-chk w-4 h-4 rounded cursor-pointer" value="<?= $sid ?>" onchange="updateBulkSelectionState()">
                      </td>
                      <td class="px-4 py-3">
                        <div class="font-semibold text-gray-900">
                          <a href="detail-staff?id=<?= $sid ?>" class="hover:text-blue-700 hover:underline">
                            <?= htmlspecialchars($row['nama']) ?>
                          </a>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                          <?php if (!empty($row['jabatan'])): ?>
                            <span class="text-[11px] text-gray-500"><?= htmlspecialchars($row['jabatan']) ?></span>
                          <?php endif; ?>
                          <?php if ((float)$row['total_kasbon'] > 0): ?>
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-red-100 text-red-700">
                              Kasbon: <?= staff_format_rp($row['total_kasbon']) ?>
                            </span>
                          <?php endif; ?>
                        </div>
                      </td>
                      <td class="px-4 py-3 text-gray-700">
                        <?= !empty($row['divisi']) ? '<span class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 text-xs font-medium">' . htmlspecialchars($row['divisi']) . '</span>' : '<span class="text-gray-400">-</span>' ?>
                      </td>
                      <td class="px-4 py-3 text-gray-700">
                        <?= !empty($row['area']) ? htmlspecialchars($row['area']) : '<span class="text-gray-400">-</span>' ?>
                      </td>
                      <td class="px-4 py-3 text-right font-mono text-gray-700 whitespace-nowrap">
                        <div><?= staff_format_rp($row['calc_gaji_pokok']) ?></div>
                        <?php if ($row['calc_is_custom_pokok']): ?>
                          <span class="text-[10px] text-blue-600 font-sans font-semibold">Diedit</span>
                        <?php endif; ?>
                      </td>
                      <td class="px-4 py-3 text-right font-mono whitespace-nowrap">
                        <div class="font-bold text-gray-900"><?= staff_format_rp($row['calc_total_gaji']) ?></div>
                        <?php if ($row['calc_lembur_total'] > 0): ?>
                          <div class="text-[11px] text-blue-600 font-semibold">
                            +<?= staff_format_rp($row['calc_lembur_total']) ?> lembur (<?= rtrim(rtrim(number_format($row['calc_lembur_jam'], 2, ',', '.'), '0'), ',') ?> jam)
                          </div>
                        <?php endif; ?>
                        <?php if ($row['calc_kontainer_total'] > 0): ?>
                          <div class="text-[11px] text-indigo-600 font-semibold">
                            +<?= staff_format_rp($row['calc_kontainer_total']) ?> kontainer (<?= staff_format_kontainer_summary($row['calc_k20_jumlah'], $row['calc_k40_jumlah'], $row['calc_kontainer_jumlah'], $row['calc_kontainer_ukuran']) ?>)
                          </div>
                        <?php endif; ?>
                        <?php if ($row['calc_tambahan'] > 0): ?>
                          <div class="text-[11px] text-green-600 font-semibold">
                            +<?= staff_format_rp($row['calc_tambahan']) ?> tambahan
                          </div>
                        <?php endif; ?>
                        <?php if ($row['calc_potongan_kasbon'] > 0): ?>
                          <div class="text-[11px] text-red-600 font-semibold">
                            -<?= staff_format_rp($row['calc_potongan_kasbon']) ?> kasbon
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="px-4 py-3 text-center whitespace-nowrap">
                        <?php if ($row['calc_status'] === 'terkirim' && !empty($row['calc_tgl_gajian'])): ?>
                          <div class="inline-flex flex-col items-center">
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-700">
                              <span class="material-symbols-outlined text-xs">check_circle</span>
                              <?= date('d/m/Y H:i', strtotime($row['calc_tgl_gajian'])) ?>
                            </span>
                            <?php if ((int)($row['sg_is_auto'] ?? 0) === 1): ?>
                              <span class="text-[10px] text-gray-400 mt-0.5">Otomatis Terjadwal</span>
                            <?php endif; ?>
                          </div>
                        <?php else: ?>
                          <!-- Kosongkan jika belum gajian -->
                        <?php endif; ?>
                      </td>
                      <td class="px-4 py-3 text-center whitespace-nowrap">
                        <div class="inline-flex items-center justify-center gap-1.5">
                          <button type="button" onclick="openDetailGajiModal(<?= $sid ?>)"
                            class="p-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 transition"
                            title="Detail &amp; Edit Gaji / Kasbon">
                            <span class="material-symbols-outlined text-lg leading-none">visibility</span>
                          </button>
                          <!-- <button type="button" onclick="openTambahGajiModal(<?= $sid ?>, <?= htmlspecialchars(json_encode($row['nama']), ENT_QUOTES) ?>, <?= $filterBulan ?>, <?= $filterTahun ?>, <?= htmlspecialchars(json_encode($bulanLabelLengkap), ENT_QUOTES) ?>)"
                            class="p-1.5 rounded-lg bg-green-50 hover:bg-green-100 text-green-700 transition"
                            title="Tambah Jumlah Gaji (Bonus / Lembur / Tunjangan)">
                            <span class="material-symbols-outlined text-lg leading-none">add_circle</span>
                          </button> -->
                          <a href="slip-gaji?id_staff=<?= $sid ?>&bulan=<?= $filterBulan ?>&tahun=<?= $filterTahun ?>" target="_blank"
                            class="p-1.5 rounded-lg bg-purple-50 hover:bg-purple-100 text-purple-700 transition inline-flex items-center justify-center"
                            title="Slip Gaji Bulanan">
                            <span class="material-symbols-outlined text-lg leading-none">description</span>
                          </a>
                          <button type="button" onclick="openSingleWaSlip(MODAL_STAFF_DATA[<?= $sid ?>])"
                            class="p-1.5 rounded-lg bg-green-50 hover:bg-green-100 text-green-700 transition inline-flex items-center justify-center"
                            title="Kirim Slip Gaji ke WhatsApp">
                            <?= staff_wa_icon_svg('w-4 h-4') ?>
                          </button>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <tr id="noSearchResultRow" class="hidden">
                    <td colspan="8" class="px-4 py-8 text-center text-gray-400 text-sm">
                      Tidak ada staff yang cocok dengan kata kunci pencarian.
                    </td>
                  </tr>
                <?php endif; ?>
              </tbody>
              <tfoot class="bg-gray-100 border-t-2 border-gray-300 font-bold text-gray-900">
                <tr>
                  <td colspan="4" class="px-4 py-3.5 text-right uppercase tracking-wider text-xs text-gray-600">
                    Total Gaji Bulan <?= htmlspecialchars($namaBulanAktif) ?> <?= $filterTahun ?>:
                  </td>
                  <td id="footTotalPokok" class="px-4 py-3.5 text-right font-mono text-sm text-gray-700 whitespace-nowrap">
                    <?= staff_format_rp($grandGajiBulanan) ?>
                  </td>
                  <td id="footTotalGaji" class="px-4 py-3.5 text-right font-mono text-base text-green-700 whitespace-nowrap">
                    <?= staff_format_rp($grandTotalGaji) ?>
                  </td>
                  <td colspan="2" class="px-4 py-3.5"></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <!-- Bulk Action Bar di bagian bawah tabel (Icon buttons) -->
          <div id="bulkActionBar" class="hidden px-5 py-3 bg-yellow-50 border-t border-yellow-200 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex items-center gap-2 text-yellow-900 font-semibold">
              <span class="material-symbols-outlined text-base text-yellow-700">checklist</span>
              <span><span id="bulkSelectedCount" class="font-bold">0</span> staff terpilih</span>
            </div>
            <div class="flex items-center gap-2">
              <button type="button" onclick="openBulkKirimGajiModal()"
                class="p-2 rounded-lg bg-green-600 hover:bg-green-700 text-white shadow-sm transition inline-flex items-center justify-center"
                title="Tandai Sudah Gajian (Bulk)">
                <span class="material-symbols-outlined text-lg leading-none">check_circle</span>
              </button>
              <button type="button" onclick="triggerBulkTambahGaji()"
                class="p-2 rounded-lg bg-blue-600 hover:bg-blue-700 text-white shadow-sm transition inline-flex items-center justify-center"
                title="Tambah Jumlah Gaji (Bulk)">
                <span class="material-symbols-outlined text-lg leading-none">add_circle</span>
              </button>
              <button type="button" onclick="triggerBulkWaSlip()"
                class="p-2 rounded-lg bg-green-700 hover:bg-green-800 text-white shadow-sm transition inline-flex items-center justify-center"
                title="Kirim Slip Gaji via WhatsApp (Bulk)">
                <?= staff_wa_icon_svg('w-4 h-4') ?>
              </button>
              <button type="button" onclick="clearAllGajiSelection()"
                class="p-2 rounded-lg bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 shadow-sm transition inline-flex items-center justify-center"
                title="Batal Pilih Semua">
                <span class="material-symbols-outlined text-lg leading-none">close</span>
              </button>
            </div>
          </div>
        </div>
      </main>
    </div>
  </div>

  <!-- MODAL: BULK TANDAI SUDAH GAJIAN -->
  <div id="modalBulkKirimGaji" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
      <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between">
        <h3 class="text-base font-bold flex items-center gap-2">
          <span class="material-symbols-outlined text-green-400">check_circle</span>
          <span>Tandai Sudah Gajian (Bulk)</span>
        </h3>
        <button type="button" onclick="closeBulkKirimGajiModal()" class="text-gray-400 hover:text-white">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>
      <form method="POST" action="data-staff?bulan=<?= $filterBulan ?>&tahun=<?= $filterTahun ?>" class="p-6 space-y-4 text-sm">
        <input type="hidden" name="action" value="bulk_kirim_gaji">
        <input type="hidden" name="bulan" value="<?= $filterBulan ?>">
        <input type="hidden" name="tahun" value="<?= $filterTahun ?>">
        <input type="hidden" name="staff_ids" id="bulkKirimStaffIds" value="">

        <div class="p-3 bg-green-50 border border-green-200 rounded-lg text-xs text-green-900">
          Periode: <strong><?= htmlspecialchars($bulanLabelLengkap) ?></strong> &bull;
          <strong id="bulkKirimCountLabel">0</strong> staff akan ditandai sudah gajian.
        </div>

        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal &amp; Jam Pengiriman Gaji</label>
          <input type="datetime-local" name="tanggal_gajian" value="<?= date('Y-m-d\TH:i') ?>" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <button type="button" onclick="closeBulkKirimGajiModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold">Batal</button>
          <button type="submit" class="px-5 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-xs font-bold">Konfirmasi Kirim Gaji</button>
        </div>
      </form>
    </div>
  </div>

  <?php staff_render_gaji_modals("data-staff?bulan={$filterBulan}&tahun={$filterTahun}", $gajiLabelsJs, true); ?>

  <script>
    const MODAL_STAFF_DATA = <?= staff_json_encode($modalDataByStaff, '{}') ?>;

    function openDetailGajiModal(idStaff) {
      openDetailGajiByObj(MODAL_STAFF_DATA[idStaff]);
    }

    // Checklist Bulk Selection
    function getSelectedGajiIds() {
      const chks = document.querySelectorAll('.gaji-row-chk:checked');
      return Array.from(chks).map(c => parseInt(c.value, 10)).filter(id => id > 0);
    }

    function updateBulkSelectionState() {
      const ids = getSelectedGajiIds();
      const bar = document.getElementById('bulkActionBar');
      const countEl = document.getElementById('bulkSelectedCount');
      if (countEl) countEl.textContent = ids.length;
      if (bar) bar.classList.toggle('hidden', ids.length === 0);

      // Sync master select-all checkbox state terhadap baris yang sedang terlihat
      const visibleChks = Array.from(document.querySelectorAll('.gaji-row:not(.hidden) .gaji-row-chk'));
      const masterChk = document.getElementById('chkSelectAllGaji');
      if (masterChk) {
        masterChk.checked = visibleChks.length > 0 && visibleChks.every(c => c.checked);
      }
    }

    function toggleSelectAllGaji(master) {
      const visibleChks = document.querySelectorAll('.gaji-row:not(.hidden) .gaji-row-chk');
      visibleChks.forEach(c => {
        c.checked = master.checked;
      });
      updateBulkSelectionState();
    }

    function clearAllGajiSelection() {
      document.querySelectorAll('.gaji-row-chk').forEach(c => {
        c.checked = false;
      });
      const masterChk = document.getElementById('chkSelectAllGaji');
      if (masterChk) masterChk.checked = false;
      updateBulkSelectionState();
    }

    function openBulkKirimGajiModal() {
      const ids = getSelectedGajiIds();
      if (ids.length === 0) {
        alert('Pilih minimal 1 staff terlebih dahulu.');
        return;
      }
      document.getElementById('bulkKirimStaffIds').value = ids.join(',');
      document.getElementById('bulkKirimCountLabel').textContent = ids.length;
      document.getElementById('modalBulkKirimGaji').classList.remove('hidden');
    }

    function closeBulkKirimGajiModal() {
      document.getElementById('modalBulkKirimGaji').classList.add('hidden');
    }

    function triggerBulkWaSlip() {
      const ids = getSelectedGajiIds();
      if (ids.length === 0) {
        alert('Pilih minimal 1 staff terlebih dahulu.');
        return;
      }
      const items = ids.map(id => MODAL_STAFF_DATA[id]).filter(Boolean);
      openBulkWaSlipModal(items);
    }

    function triggerBulkTambahGaji() {
      const ids = getSelectedGajiIds();
      if (ids.length === 0) {
        alert('Pilih minimal 1 staff terlebih dahulu.');
        return;
      }
      const names = ids.map(id => MODAL_STAFF_DATA[id]?.nama).filter(Boolean);
      const label = ids.length + ' Staff Terpilih (' + names.slice(0, 3).join(', ') + (names.length > 3 ? ', ...' : '') + ')';
      openBulkTambahGajiModal(ids, label, <?= $filterBulan ?>, <?= $filterTahun ?>, <?= staff_json_encode($bulanLabelLengkap, '""') ?>);
    }

    // Search filter + dynamic total footer
    function filterGajiTable() {
      const input = document.getElementById('searchGajiInput');
      const clearBtn = document.getElementById('clearSearchGajiBtn');
      const q = (input.value || '').trim().toLowerCase();
      if (clearBtn) clearBtn.classList.toggle('hidden', q === '');

      const rows = document.querySelectorAll('.gaji-row');
      let visibleCount = 0;
      let sumPokok = 0;
      let sumTotal = 0;

      rows.forEach(tr => {
        const hay = tr.dataset.search || '';
        const match = (q === '' || hay.includes(q));
        tr.classList.toggle('hidden', !match);
        if (!match) {
          const chk = tr.querySelector('.gaji-row-chk');
          if (chk) chk.checked = false;
        }
        if (match) {
          visibleCount++;
          sumPokok += parseFloat(tr.dataset.pokok || '0');
          sumTotal += parseFloat(tr.dataset.total || '0');
        }
      });

      const noRes = document.getElementById('noSearchResultRow');
      if (noRes) noRes.classList.toggle('hidden', !(rows.length > 0 && visibleCount === 0));

      const badge = document.getElementById('gajiCountBadge');
      if (badge) badge.textContent = 'Menampilkan ' + visibleCount + ' Staff';

      const footPokok = document.getElementById('footTotalPokok');
      const footTotal = document.getElementById('footTotalGaji');
      if (footPokok) footPokok.textContent = staffFormatRp(sumPokok);
      if (footTotal) footTotal.textContent = staffFormatRp(sumTotal);

      updateBulkSelectionState();
    }

    function clearSearchGaji() {
      const input = document.getElementById('searchGajiInput');
      input.value = '';
      filterGajiTable();
      input.focus();
    }
  </script>
</body>

</html>