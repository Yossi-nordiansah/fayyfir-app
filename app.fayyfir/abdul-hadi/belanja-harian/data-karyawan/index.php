<?php
session_start();
require "../../config.php";

if (!isset($conn2) || !$conn2) {
  if (function_exists('get_conn2')) {
    $conn = get_conn2();
  } else {
    $conn = $conn_active ?? $conn1;
  }
} else {
  $conn = $conn2;
}

// Cek login
if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login");
  exit();
}

// Ambil semua data karyawan dari tabel bb_karyawan
$sql = "SELECT 
          k.*, 
          d.nama_divisi, 
          b.nama_bahan 
        FROM bb_karyawan k 
        LEFT JOIN bb_production_division d ON k.id_divisi = d.id 
        LEFT JOIN bb_bahan_master b ON k.id_bahan = b.id 
        WHERE k.deleted_at IS NULL 
        ORDER BY k.id DESC";
$result = $conn->query($sql);

// Ambil data divisi untuk dropdown
$divisiQuery = $conn->query("SELECT id, nama_divisi FROM bb_production_division ORDER BY nama_divisi ASC");
$divisiList = [];
if ($divisiQuery) {
  while ($d = $divisiQuery->fetch_assoc()) {
    $divisiList[] = $d;
  }
}

// Ambil data bahan master (produk) untuk dropdown
$bahanQuery = $conn->query("SELECT id, nama_bahan, satuan FROM bb_bahan_master WHERE deleted_at IS NULL ORDER BY nama_bahan ASC");
$bahanList = [];
if ($bahanQuery) {
  while ($b = $bahanQuery->fetch_assoc()) {
    $bahanList[] = $b;
  }
}

// Ambil data tarif biaya packing
$packingFeeQuery = $conn->query("SELECT * FROM bb_packing_fee ORDER BY FIELD(jenis_packing, 'inner', 'master'), biaya_per_kg ASC");
$packingFeeList = [];
if ($packingFeeQuery) {
  while ($pf = $packingFeeQuery->fetch_assoc()) {
    $packingFeeList[] = $pf;
  }
}

// Ambil data tarif lembur terpusat (bb_tarif_lembur)
$resTL = $conn->query("SELECT * FROM bb_tarif_lembur WHERE id = 1 LIMIT 1");
$tarifLemburRow = $resTL ? $resTL->fetch_assoc() : null;
if (!$tarifLemburRow) {
  $conn->query("INSERT INTO bb_tarif_lembur (id, nama_tarif, tarif_per_jam, keterangan) VALUES (1, 'Tarif Lembur Standar', 10000.00, 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi') ON DUPLICATE KEY UPDATE id=id");
  $tarifLemburRow = [
    'id' => 1,
    'nama_tarif' => 'Tarif Lembur Standar',
    'tarif_per_jam' => 10000.00,
    'keterangan' => 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi',
    'updated_at' => date('Y-m-d H:i:s')
  ];
}
$tarifLemburMaster = (float)($tarifLemburRow['tarif_per_jam'] ?? 10000.00);

// Hitung statistik ringkasan
$statTotal = 0;
$statAktif = 0;
$statHarian = 0;
$statBorongan = 0;

$karyawanData = [];
if ($result) {
  while ($row = $result->fetch_assoc()) {
    $karyawanData[] = $row;
    $statTotal++;
    if ($row['status'] === 'aktif') $statAktif++;
    if ($row['basic'] === 'harian') $statHarian++;
    if ($row['basic'] === 'borongan') $statBorongan++;
  }
}

// Variabel layout aktif
$activeMenu = "karyawan";
$activeModule = "Data Karyawan";
$pageTitle = "Belanja Harian - Data Karyawan";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">

  <!-- Header Page -->
  <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-6 gap-3">
    <div>
      <h1 class="text-2xl font-bold text-gray-800">Data Karyawan</h1>
      <p class="text-sm text-gray-500 mt-0.5">Kelola data karyawan produksi, gaji pokok, tarif lembur, divisi, dan bahan penugasan</p>
    </div>
    <div class="flex items-center gap-2.5">
      <!-- Tombol Atur Biaya Borongan -->
      <button type="button" id="btnBukaModalPacking"
        class="inline-flex items-center justify-center font-medium gap-2 px-3.5 py-2.5 bg-white hover:bg-gray-50 text-gray-700 border border-gray-300 rounded-lg shadow-2xs hover:shadow transition-all font-semibold text-sm">
        <span class="material-symbols-outlined text-xl text-yellow-600">payments</span>
        Biaya Borongan
      </button>

      <!-- Tombol Tambah Karyawan -->
      <button type="button" id="btnTambahKaryawan"
        class="inline-flex items-center justify-center font-medium gap-2 px-4 py-2.5 bg-yellow-400 hover:bg-yellow-500 text-gray-900 rounded-lg shadow-sm hover:shadow transition-all font-semibold text-sm">
        <span class="material-symbols-outlined text-xl">person_add</span>
        Tambah Karyawan
      </button>
    </div>
  </div>

  <!-- Statistik Ringkasan -->
  <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm flex items-center gap-3">
      <div class="w-12 h-12 rounded-lg bg-blue-50 text-blue-600 flex items-center justify-center">
        <span class="material-symbols-outlined text-2xl">badge</span>
      </div>
      <div>
        <p class="text-xs text-gray-500 uppercase font-semibold">Total Karyawan</p>
        <p class="text-xl font-bold text-gray-800"><?= $statTotal ?></p>
      </div>
    </div>
    <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm flex items-center gap-3">
      <div class="w-12 h-12 rounded-lg bg-green-50 text-green-600 flex items-center justify-center">
        <span class="material-symbols-outlined text-2xl">check_circle</span>
      </div>
      <div>
        <p class="text-xs text-gray-500 uppercase font-semibold">Status Aktif</p>
        <p class="text-xl font-bold text-green-700"><?= $statAktif ?></p>
      </div>
    </div>
    <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm flex items-center gap-3">
      <div class="w-12 h-12 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center">
        <span class="material-symbols-outlined text-2xl">calendar_today</span>
      </div>
      <div>
        <p class="text-xs text-gray-500 uppercase font-semibold">Basic Harian</p>
        <p class="text-xl font-bold text-indigo-700"><?= $statHarian ?></p>
      </div>
    </div>
    <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm flex items-center gap-3">
      <div class="w-12 h-12 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center">
        <span class="material-symbols-outlined text-2xl">work</span>
      </div>
      <div>
        <p class="text-xs text-gray-500 uppercase font-semibold">Basic Borongan</p>
        <p class="text-xl font-bold text-amber-700"><?= $statBorongan ?></p>
      </div>
    </div>
  </div>

  <!-- Alert Notifikasi Session -->
  <?php if (isset($_SESSION["success"])): ?>
    <div class="mb-6 flex items-center gap-2 p-4 rounded-xl bg-green-50 border border-green-200 text-green-700 text-sm">
      <span class="material-symbols-outlined text-green-600">check_circle</span>
      <span><?= htmlspecialchars($_SESSION["success"]);
            unset($_SESSION["success"]); ?></span>
    </div>
  <?php endif; ?>

  <?php if (isset($_SESSION["error"])): ?>
    <div class="mb-6 flex items-center gap-2 p-4 rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm">
      <span class="material-symbols-outlined text-red-600">error</span>
      <span><?= htmlspecialchars($_SESSION["error"]);
            unset($_SESSION["error"]); ?></span>
    </div>
  <?php endif; ?>

  <!-- Card Tabel Data Karyawan -->
  <div class="bg-white shadow-sm rounded-xl overflow-hidden border border-gray-200">

    <!-- Filter & Toolbar -->
    <div class="p-4 flex flex-col md:flex-row justify-between items-stretch md:items-center gap-3 border-b border-gray-100">
      <div class="flex flex-col sm:flex-row gap-3 flex-1 max-w-2xl">
        <div class="relative flex-1">
          <span class="material-symbols-outlined absolute left-3 top-2.5 text-gray-400 text-lg">search</span>
          <input id="searchInput" type="text" placeholder="Cari nama, no wa, divisi, produk..."
            class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none">
        </div>
        <div class="flex gap-2">
          <select id="filterStatus" class="border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none">
            <option value="">Semua Status</option>
            <option value="aktif">Aktif</option>
            <option value="non_aktif">Non Aktif</option>
          </select>
          <select id="filterBasic" class="border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none">
            <option value="">Semua Basic</option>
            <option value="harian">Harian</option>
            <option value="borongan">Borongan</option>
          </select>
        </div>
      </div>

      <div class="flex items-center gap-2 text-sm text-gray-600 self-end md:self-auto">
        <span>Tampilkan</span>
        <select id="rowsPerPage" class="border border-gray-300 rounded-lg px-2 py-1.5 text-sm bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none">
          <option value="10" selected>10</option>
          <option value="25">25</option>
          <option value="50">50</option>
        </select>
        <span>baris</span>
      </div>
    </div>

    <!-- Tabel Responsif -->
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-sm">
        <thead class="bg-gray-800 text-yellow-400 text-center font-semibold text-xs uppercase tracking-wider">
          <tr>
            <th class="px-4 py-3 w-12 text-center">#</th>
            <th class="px-4 py-3 text-center w-16">KTP</th>
            <th class="px-4 py-3 text-left">Nama Karyawan</th>
            <th class="px-4 py-3 text-left">No. WhatsApp</th>
            <th class="px-4 py-3 text-center">Basic</th>
            <th class="px-4 py-3 text-right">Gaji Pokok</th>
            <th class="px-4 py-3 text-right">Tarif Lembur</th>
            <th class="px-4 py-3 text-left">Divisi</th>
            <th class="px-4 py-3 text-left">Produk (Bahan)</th>
            <th class="px-4 py-3 text-center">Status</th>
            <th class="px-4 py-3 text-center w-32">Aksi</th>
          </tr>
        </thead>
        <tbody id="materialTable" class="divide-y divide-gray-100 bg-white">
          <?php if (count($karyawanData) > 0): ?>
            <?php $no = 1;
            foreach ($karyawanData as $k): ?>
              <tr class="data-row hover:bg-yellow-50/40 transition"
                data-status="<?= htmlspecialchars($k['status']) ?>"
                data-basic="<?= htmlspecialchars($k['basic']) ?>"
                data-divisi="<?= htmlspecialchars($k['id_divisi'] ?? '') ?>">
                <td class="px-4 py-3 text-center text-gray-500 font-medium"><?= $no++ ?></td>

                <!-- Foto KTP Thumbnail -->
                <td class="px-4 py-3 text-center">
                  <?php if (!empty($k['foto_ktp'])): ?>
                    <button type="button"
                      class="btn-preview-ktp group relative inline-block focus:outline-none"
                      data-src="uploads/<?= htmlspecialchars($k['foto_ktp']) ?>"
                      data-nama="<?= htmlspecialchars($k['nama']) ?>"
                      title="Lihat Foto KTP">
                      <img src="uploads/<?= htmlspecialchars($k['foto_ktp']) ?>"
                        alt="KTP <?= htmlspecialchars($k['nama']) ?>"
                        class="w-10 h-7 object-cover rounded border border-gray-300 shadow-2xs group-hover:ring-2 group-hover:ring-yellow-400 transition"
                        onerror="this.onerror=null; this.src='../assets/icons/user-check.svg';">
                      <span class="absolute inset-0 bg-black/20 opacity-0 group-hover:opacity-100 rounded flex items-center justify-center transition">
                        <span class="material-symbols-outlined text-white text-xs">zoom_in</span>
                      </span>
                    </button>
                  <?php else: ?>
                    <span class="inline-flex items-center justify-center w-8 h-8 rounded-full bg-gray-100 text-gray-400" title="Tidak ada foto KTP">
                      <span class="material-symbols-outlined text-sm">badge</span>
                    </span>
                  <?php endif; ?>
                </td>

                <!-- Nama -->
                <td class="px-4 py-3 font-semibold text-gray-800 whitespace-nowrap">
                  <?= htmlspecialchars($k['nama']) ?>
                </td>

                <!-- No WA -->
                <td class="px-4 py-3 text-gray-600 whitespace-nowrap">
                  <?php if (!empty($k['no_wa'])): ?>
                    <?php
                    $cleanWa = preg_replace('/[^0-9]/', '', $k['no_wa']);
                    if (substr($cleanWa, 0, 1) === '0') {
                      $cleanWa = '62' . substr($cleanWa, 1);
                    }
                    ?>
                    <a href="https://wa.me/<?= $cleanWa ?>" target="_blank"
                      class="inline-flex items-center gap-1.5 text-emerald-600 hover:text-emerald-700 hover:underline">
                      <span class="material-symbols-outlined text-base">chat</span>
                      <span><?= htmlspecialchars($k['no_wa']) ?></span>
                    </a>
                  <?php else: ?>
                    <span class="text-gray-400 italic">-</span>
                  <?php endif; ?>
                </td>

                <!-- Basic -->
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <?php if ($k['basic'] === 'harian'): ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-50 text-blue-700 border border-blue-200">
                      <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span>
                      Harian
                    </span>
                  <?php else: ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-700 border border-amber-200">
                      <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                      Borongan
                    </span>
                  <?php endif; ?>
                </td>

                <!-- Gaji Pokok -->
                <td class="px-4 py-3 text-right font-medium text-gray-800 whitespace-nowrap">
                  <?php if ($k['basic'] === 'harian' && (float)$k['gaji'] > 0): ?>
                    <span class="text-gray-900 font-semibold">Rp <?= number_format($k['gaji'], 0, ',', '.') ?></span>
                    <span class="text-xs text-gray-400 block font-normal">/ hari</span>
                  <?php elseif ($k['basic'] === 'borongan'): ?>
                    <span class="text-xs text-amber-700 bg-amber-50 px-2.5 py-0.5 rounded-full border border-amber-200 font-semibold">Borongan</span>
                  <?php else: ?>
                    <span class="text-gray-400 italic">-</span>
                  <?php endif; ?>
                </td>

                <!-- Tarif Lembur -->
                <td class="px-4 py-3 text-right font-medium whitespace-nowrap">
                  <?php if ($k['basic'] === 'borongan'): ?>
                    <span class="text-gray-400 italic text-xs">-</span>
                  <?php elseif ((float)($k['biaya_lembur'] ?? 0) > 0): ?>
                    <span class="text-indigo-700 font-bold">Rp <?= number_format($k['biaya_lembur'], 0, ',', '.') ?></span>
                    <span class="text-xs text-gray-400 block font-normal">/ jam</span>
                  <?php else: ?>
                    <span class="text-gray-400 italic text-xs">Rp 0 / jam</span>
                  <?php endif; ?>
                </td>

                <!-- Divisi -->
                <td class="px-4 py-3 text-gray-700 whitespace-nowrap">
                  <?php if (!empty($k['nama_divisi'])): ?>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800 border border-gray-200">
                      <?= htmlspecialchars($k['nama_divisi']) ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400 italic">Belum diset</span>
                  <?php endif; ?>
                </td>

                <!-- Produk (Bahan) TANPA ICON -->
                <td class="px-4 py-3 text-gray-800 font-medium whitespace-nowrap">
                  <?= !empty($k['nama_bahan']) ? htmlspecialchars($k['nama_bahan']) : '<span class="text-gray-400 italic font-normal">-</span>' ?>
                </td>

                <!-- Status -->
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <?php if ($k['status'] === 'aktif'): ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-green-50 text-green-700 border border-green-200">
                      <span class="w-1.5 h-1.5 rounded-full bg-green-500"></span>
                      Aktif
                    </span>
                  <?php else: ?>
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-gray-100 text-gray-600 border border-gray-200">
                      <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span>
                      Non Aktif
                    </span>
                  <?php endif; ?>
                </td>

                <!-- Aksi: Detail, Edit, Hapus -->
                <td class="px-4 py-3 text-center whitespace-nowrap">
                  <div class="flex items-center justify-center gap-1">
                    <!-- Tombol Detail -->
                    <a href="detail-karyawan.php?id=<?= $k['id'] ?>"
                      class="p-1.5 text-blue-600 hover:text-blue-700 hover:bg-blue-50 rounded-lg transition"
                      title="Lihat Detail Karyawan">
                      <img src="/abdul-hadi/belanja-harian/assets/icons/eye.svg" class="w-5 h-5" alt="Detail">
                    </a>

                    <!-- Tombol Edit -->
                    <button type="button"
                      class="btn-edit-karyawan p-1.5 text-yellow-600 hover:text-yellow-700 hover:bg-yellow-50 rounded-lg transition"
                      data-id="<?= $k['id'] ?>"
                      data-nama="<?= htmlspecialchars($k['nama']) ?>"
                      data-nowa="<?= htmlspecialchars($k['no_wa'] ?? '') ?>"
                      data-basic="<?= htmlspecialchars($k['basic']) ?>"
                      data-gaji="<?= (float)$k['gaji'] ?>"
                      data-biayalembur="<?= (float)($k['biaya_lembur'] ?? 0) ?>"
                      data-divisi="<?= htmlspecialchars($k['id_divisi'] ?? '') ?>"
                      data-divisinama="<?= htmlspecialchars($k['nama_divisi'] ?? '') ?>"
                      data-bahan="<?= htmlspecialchars($k['id_bahan'] ?? '') ?>"
                      data-status="<?= htmlspecialchars($k['status']) ?>"
                      data-fotoktp="<?= htmlspecialchars($k['foto_ktp'] ?? '') ?>"
                      title="Edit Karyawan">
                      <img src="/abdul-hadi/belanja-harian/assets/icons/edit-dark.svg" class="w-5 h-5" alt="Edit">
                    </button>

                    <!-- Tombol Hapus -->
                    <button type="button"
                      class="btn-hapus-karyawan p-1.5 text-red-600 hover:text-red-700 hover:bg-red-50 rounded-lg transition"
                      data-id="<?= $k['id'] ?>"
                      data-nama="<?= htmlspecialchars($k['nama']) ?>"
                      title="Hapus Karyawan">
                      <img src="/abdul-hadi/belanja-harian/assets/icons/trash-dark.svg" class="w-5 h-5" alt="Hapus">
                    </button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr>
              <td colspan="11" class="px-4 py-12 text-center text-gray-500">
                <div class="flex flex-col items-center justify-center">
                  <span class="material-symbols-outlined text-4xl text-gray-300 mb-2">badge</span>
                  <p class="font-medium text-gray-600">Belum ada data karyawan.</p>
                  <p class="text-xs text-gray-400 mt-1">Klik tombol "Tambah Karyawan" di atas untuk menambahkan karyawan baru.</p>
                </div>
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Pagination & Info -->
    <div class="p-4 flex flex-col sm:flex-row justify-between items-center gap-3 border-t border-gray-100 text-sm text-gray-600">
      <div id="totalRowsInfo"></div>
      <div id="paginationControls" class="flex items-center gap-1"></div>
    </div>

  </div>

</main>

<!-- ============================================================== -->
<!-- MODAL FORM TAMBAH / EDIT KARYAWAN (LEBAR 2 KOLOM TANPA SCROLL) -->
<!-- ============================================================== -->
<div id="modalKaryawan" class="fixed inset-0 z-50 hidden overflow-y-auto">
  <!-- Backdrop -->
  <div id="modalBackdrop" class="fixed inset-0 bg-black/50 backdrop-blur-xs transition-opacity duration-200"></div>

  <!-- Modal Dialog: Lebar max-w-4xl (2 Kolom) -->
  <div class="min-h-full flex items-center justify-center p-3 sm:p-5">
    <div class="relative bg-white rounded-2xl shadow-2xl max-w-4xl w-full p-6 sm:p-7 border border-gray-100 transform transition-all my-4">

      <!-- Header Modal -->
      <div class="flex items-center justify-between pb-3 border-b border-gray-100 mb-4">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-yellow-100 text-yellow-700 flex items-center justify-center">
            <span class="material-symbols-outlined text-2xl" id="modalIcon">badge</span>
          </div>
          <div>
            <h3 class="text-lg font-bold text-gray-900" id="modalTitle">Tambah Karyawan Baru</h3>
            <p class="text-xs text-gray-500">Lengkapi formulir informasi karyawan di bawah ini</p>
          </div>
        </div>
        <button type="button" id="btnTutupModal" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-gray-100 transition">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>

      <!-- Feedback Alert Modal -->
      <div id="modalAlert" class="hidden mb-3 p-3 rounded-lg text-sm"></div>

      <!-- Form: Layout 2 Kolom -->
      <form id="formKaryawan" action="simpan-karyawan.php" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="id" id="karyawanId" value="0">
        <input type="hidden" name="is_ajax" value="1">

        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-3.5">

          <!-- ================= KOLOM KIRI ================= -->
          <div class="space-y-3.5">
            <!-- 1. Nama Karyawan -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Nama Karyawan <span class="text-red-500">*</span>
              </label>
              <input type="text" name="nama" id="inputNama" required
                placeholder="Contoh: Budi Santoso"
                class="w-full px-3.5 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
            </div>

            <!-- 2. No. WhatsApp -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">No. WhatsApp</label>
              <div class="relative">
                <span class="material-symbols-outlined absolute left-3 top-2 text-gray-400 text-lg">call</span>
                <input type="text" name="no_wa" id="inputNoWa"
                  placeholder="Contoh: 081234567890"
                  class="w-full pl-9 pr-3.5 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
              </div>
            </div>

            <!-- 3. Basic (Harian / Borongan) -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Basic <span class="text-red-500">*</span>
              </label>
              <div class="grid grid-cols-2 gap-2.5">
                <label class="cursor-pointer border border-gray-200 rounded-xl p-2.5 flex items-center gap-2.5 hover:border-yellow-400 transition" id="cardBasicHarian">
                  <input type="radio" name="basic" value="harian" id="radioHarian" checked class="text-yellow-500 focus:ring-yellow-400">
                  <div>
                    <p class="font-semibold text-xs text-gray-800">Harian</p>
                    <p class="text-[11px] text-gray-500">Gaji pokok harian</p>
                  </div>
                </label>
                <label class="cursor-pointer border border-gray-200 rounded-xl p-2.5 flex items-center gap-2.5 hover:border-yellow-400 transition" id="cardBasicBorongan">
                  <input type="radio" name="basic" value="borongan" id="radioBorongan" class="text-yellow-500 focus:ring-yellow-400">
                  <div>
                    <p class="font-semibold text-xs text-gray-800">Borongan</p>
                    <p class="text-[11px] text-gray-500">Hitung per output</p>
                  </div>
                </label>
              </div>
            </div>

            <!-- 4. Jumlah Gaji (Otomatis Disembunyikan Jika Borongan) -->
            <div id="groupGaji" class="transition-all duration-200">
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Jumlah Gaji Harian (Rp) <span class="text-red-500">*</span>
              </label>
              <div class="relative">
                <span class="absolute left-3 top-2 text-gray-500 font-semibold text-sm">Rp</span>
                <input type="text" name="gaji" id="inputGaji"
                  placeholder="0"
                  class="w-full pl-10 pr-3.5 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition font-semibold text-gray-800">
              </div>
              <p class="text-[11px] text-gray-400 mt-1">Nominal gaji pokok per hari untuk basic harian</p>
            </div>

            <!-- Catatan khusus jika memilih Borongan -->
            <div id="notePackingBorongan" class="hidden p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-900 flex items-start gap-2">
              <span class="material-symbols-outlined text-base text-amber-600 shrink-0 mt-0.5">info</span>
              <div>
                <p class="font-semibold">Info Biaya Borongan:</p>
                <p class="text-[11px] text-amber-800 mt-0.5">Khusus karyawan borongan, tarif upah dihitung per kg melalui menu <b>Biaya Borongan</b>.</p>
              </div>
            </div>

            <!-- 4b. Tarif Lembur Karyawan -->
            <div id="groupBiayaLembur" class="transition-all duration-200">
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Tarif Lembur Per Jam (Rp) <span class="text-red-500">*</span>
              </label>
              <div class="relative">
                <span class="absolute left-3 top-2 text-gray-500 font-semibold text-sm">Rp</span>
                <input type="text" name="biaya_lembur" id="inputBiayaLembur" required
                  placeholder="0"
                  class="w-full pl-10 pr-14 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition font-semibold text-gray-800">
                <span class="absolute right-3 top-2 text-xs font-bold text-gray-400">/ Jam</span>
              </div>
              <p class="text-[11px] text-gray-400 mt-1">Tarif upah lembur per jam khusus karyawan ini (bisa berbeda tiap karyawan)</p>
            </div>
          </div>

          <!-- ================= KOLOM KANAN ================= -->
          <div class="space-y-3.5">
            <!-- 5. Divisi Produksi (Custom Dropdown with Edit, Delete & Tambah Baru) -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Divisi Produksi</label>
              <input type="hidden" name="id_divisi" id="inputDivisiId" value="">

              <div class="relative" id="divisiDropdownWrapper">
                <!-- Trigger Button -->
                <button type="button" id="divisiDropdownBtn"
                  class="w-full flex justify-between items-center border border-gray-300 px-3.5 py-2 rounded-lg bg-white text-left text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
                  <span id="divisiDropdownLabel" class="text-gray-400">-- Pilih Divisi --</span>
                  <span class="material-symbols-outlined text-gray-400 transition-transform duration-200" id="divisiDropdownIcon">expand_more</span>
                </button>

                <!-- Dropdown Panel -->
                <div id="divisiDropdownPanel"
                  class="hidden absolute z-50 w-full bg-white border border-gray-200 rounded-xl shadow-xl mt-1 overflow-hidden transition-all">

                  <div class="p-2 border-b border-gray-100 bg-gray-50">
                    <input type="text" id="divisiSearchInput" placeholder="Cari divisi..."
                      class="w-full px-2.5 py-1.5 text-xs border border-gray-200 rounded bg-white focus:outline-none focus:ring-1 focus:ring-yellow-400">
                  </div>

                  <ul id="divisiList" class="max-h-40 overflow-y-auto divide-y divide-gray-100">
                    <!-- Diisi dinamis oleh JS -->
                  </ul>

                  <!-- Input Tambah Baru di paling bawah dropdown -->
                  <div class="border-t border-gray-200 bg-gray-50/95 p-2">
                    <div class="flex gap-2">
                      <input type="text" id="divisiNewInput"
                        class="flex-1 px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-yellow-400 focus:outline-none bg-white"
                        placeholder="Tambah divisi baru..." />
                      <button type="button" id="btnSimpanDivisi"
                        class="bg-yellow-400 hover:bg-yellow-500 text-gray-900 font-semibold px-3 py-1.5 rounded-lg text-xs transition whitespace-nowrap shadow-2xs">
                        Simpan
                      </button>
                    </div>
                    <p id="divisiFeedback" class="text-[11px] mt-1 hidden"></p>
                  </div>

                </div>
              </div>
            </div>

            <!-- 6. Produk (Terhubung ke Daftar Bahan - TANPA ICON) -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Produk / Bahan Penugasan
              </label>
              <div class="relative">
                <select name="id_bahan" id="inputBahanId"
                  class="w-full px-3.5 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none transition appearance-none">
                  <option value="">-- Pilih Produk (Daftar Bahan) --</option>
                  <?php foreach ($bahanList as $bh): ?>
                    <option value="<?= $bh['id'] ?>">
                      <?= htmlspecialchars($bh['nama_bahan']) ?><?= !empty($bh['satuan']) ? ' (' . htmlspecialchars($bh['satuan']) . ')' : '' ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <span class="material-symbols-outlined absolute right-3 top-2 text-gray-400 pointer-events-none">expand_more</span>
              </div>
            </div>

            <!-- 7. Status Karyawan (Aktif / Non Aktif) -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                Status Karyawan <span class="text-red-500">*</span>
              </label>
              <div class="grid grid-cols-2 gap-2.5">
                <label class="cursor-pointer border border-gray-200 rounded-xl p-2.5 flex items-center gap-2 hover:border-green-400 transition" id="cardStatusAktif">
                  <input type="radio" name="status" value="aktif" id="statusAktif" checked class="text-green-600 focus:ring-green-500">
                  <span class="inline-flex items-center gap-1.5 text-xs font-bold text-green-700">
                    <span class="w-2 h-2 rounded-full bg-green-500"></span> Aktif
                  </span>
                </label>
                <label class="cursor-pointer border border-gray-200 rounded-xl p-2.5 flex items-center gap-2 hover:border-gray-400 transition" id="cardStatusNonAktif">
                  <input type="radio" name="status" value="non_aktif" id="statusNonAktif" class="text-gray-600 focus:ring-gray-500">
                  <span class="inline-flex items-center gap-1.5 text-xs font-bold text-gray-600">
                    <span class="w-2 h-2 rounded-full bg-gray-400"></span> Non Aktif
                  </span>
                </label>
              </div>
            </div>

            <!-- 8. Foto KTP (Compact Box) -->
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Foto KTP</label>

              <div class="border-2 border-dashed border-gray-300 rounded-xl p-2.5 text-center hover:border-yellow-400 transition bg-gray-50/50" id="dropzoneKtp">
                <input type="file" name="foto_ktp" id="inputFotoKtp" accept="image/*,.pdf" class="hidden">

                <div id="ktpPlaceholder" class="flex items-center justify-center gap-2 cursor-pointer py-1">
                  <span class="material-symbols-outlined text-xl text-gray-400">upload_file</span>
                  <div class="text-left">
                    <p class="text-xs font-semibold text-gray-700">Klik untuk upload foto KTP</p>
                    <p class="text-[10px] text-gray-400">JPG, PNG, WEBP (Maks. 5MB)</p>
                  </div>
                </div>

                <!-- Preview Foto KTP -->
                <div id="ktpPreviewContainer" class="hidden items-center justify-between bg-white p-2 rounded-lg border border-gray-200">
                  <div class="flex items-center gap-2.5">
                    <img id="ktpImagePreview" src="" alt="Preview KTP" class="w-12 h-8 object-cover rounded border border-gray-200">
                    <div class="text-left">
                      <p id="ktpFileName" class="text-xs font-semibold text-gray-800 truncate max-w-[150px]"></p>
                      <p id="ktpFileSize" class="text-[10px] text-gray-400"></p>
                    </div>
                  </div>
                  <button type="button" id="btnHapusFotoKtp" class="text-red-500 hover:text-red-700 p-1 rounded-lg hover:bg-red-50 transition" title="Ganti/Hapus Foto">
                    <span class="material-symbols-outlined text-base">close</span>
                  </button>
                </div>
              </div>
            </div>

          </div>

        </div>

        <!-- Modal Footer Actions -->
        <div class="flex items-center justify-end gap-3 pt-4 border-t border-gray-100 mt-4">
          <button type="button" id="btnBatalModal"
            class="px-4 py-2 rounded-lg border border-gray-300 text-gray-700 font-semibold text-sm hover:bg-gray-100 transition">
            Batal
          </button>
          <button type="submit" id="btnSubmitKaryawan"
            class="inline-flex items-center gap-2 px-5 py-2 rounded-lg bg-yellow-400 hover:bg-yellow-500 text-gray-900 font-bold text-sm shadow-sm transition">
            <span class="material-symbols-outlined text-lg" id="submitIcon">check</span>
            <span id="submitLabel">Simpan Karyawan</span>
          </button>
        </div>

      </form>
    </div>
  </div>
</div>

<!-- ============================================================== -->
<!-- MODAL PENGATURAN BIAYA BORONGAN -->
<!-- ============================================================== -->
<div id="modalPackingFee" class="fixed inset-0 z-50 hidden overflow-y-auto">
  <!-- Backdrop -->
  <div id="modalPackingBackdrop" class="fixed inset-0 bg-black/50 backdrop-blur-xs transition-opacity duration-200"></div>

  <!-- Modal Dialog: Sangat lebar (max-w-6xl) agar keterangan leluasa dan terbaca jelas tanpa terpotong -->
  <div class="min-h-full flex items-center justify-center p-3 sm:p-5">
    <div class="relative bg-white rounded-2xl shadow-2xl max-w-6xl w-full p-6 sm:p-8 border border-gray-100 transform transition-all my-4">

      <!-- Header Modal -->
      <div class="flex items-center justify-between pb-4 border-b border-gray-100 mb-5">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center">
            <span class="material-symbols-outlined text-2xl">payments</span>
          </div>
          <div>
            <h3 class="text-lg font-bold text-gray-900">Pengaturan Biaya Borongan</h3>
            <p class="text-xs text-gray-500">Atur tarif terpusat biaya upah borongan per kg</p>
          </div>
        </div>
        <button type="button" id="btnTutupModalPacking" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-gray-100 transition">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>

      <!-- Feedback Alert -->
      <div id="packingAlert" class="hidden mb-3 p-2.5 rounded-lg text-xs"></div>

      <!-- Form Tambah / Edit Tarif Borongan (Tanpa Input Jenis Packing) -->
      <form id="formPackingFee" class="bg-gray-50 p-4 sm:p-5 rounded-xl border border-gray-200 mb-5">
        <input type="hidden" name="id" id="packingFeeId" value="0">
        <input type="hidden" name="action" id="packingFeeAction" value="add">

        <div class="flex items-center justify-between mb-3">
          <h4 class="text-xs font-bold uppercase tracking-wider text-gray-700 flex items-center gap-1.5" id="formPackingTitle">
            <span class="material-symbols-outlined text-sm text-yellow-600">add_circle</span>
            Tambah Tarif Borongan Baru
          </h4>
          <button type="button" id="btnBatalEditPacking" class="hidden text-xs text-red-600 hover:underline font-semibold">
            Batal Ubah
          </button>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-12 gap-3.5 items-end">
          <!-- Nama Tarif / Borongan -->
          <div class="md:col-span-4">
            <label class="block text-[11px] font-bold text-gray-700 uppercase mb-1">
              Nama Tarif / Borongan <span class="text-red-500">*</span>
            </label>
            <input type="text" name="nama_biaya" id="inputNamaPacking" required
              placeholder="Misal: Packing Inner / Packing Master < 20 kg"
              class="w-full px-3.5 py-2 border border-gray-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none">
          </div>

          <!-- Biaya per Kg -->
          <div class="md:col-span-3">
            <label class="block text-[11px] font-bold text-gray-700 uppercase mb-1">
              Biaya Per Kg (Rp) <span class="text-red-500">*</span>
            </label>
            <div class="relative">
              <span class="absolute left-3 top-2 text-gray-500 text-xs font-semibold">Rp</span>
              <input type="text" name="biaya_per_kg" id="inputBiayaPacking" required
                placeholder="0"
                class="w-full pl-9 pr-3.5 py-2 border border-gray-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none font-semibold text-gray-800">
            </div>
          </div>

          <!-- Keterangan & Tombol Simpan -->
          <div class="md:col-span-5 flex gap-2">
            <div class="flex-1">
              <label class="block text-[11px] font-bold text-gray-700 uppercase mb-1">
                Keterangan
              </label>
              <input type="text" name="keterangan" id="inputKetPacking"
                placeholder="Catatan / deskripsi ketentuan borongan..."
                class="w-full px-3.5 py-2 border border-gray-300 rounded-lg text-xs bg-white focus:ring-2 focus:ring-yellow-400 focus:outline-none">
            </div>
            <div>
              <label class="block text-[11px] text-transparent mb-1">Aksi</label>
              <button type="submit" id="btnSubmitPackingFee"
                class="bg-yellow-400 hover:bg-yellow-500 text-gray-900 font-bold px-4 py-2 rounded-lg text-xs transition shadow-2xs whitespace-nowrap">
                <span id="btnSubmitPackingLabel">Simpan</span>
              </button>
            </div>
          </div>
        </div>
      </form>

      <!-- Tabel Daftar Tarif Borongan (Lebar, Keterangan terlihat jelas) -->
      <div class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs">
        <div class="p-3 bg-gray-100/70 border-b border-gray-200 flex items-center justify-between">
          <h4 class="text-xs font-bold uppercase tracking-wider text-gray-700 flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm text-yellow-600">table_rows</span>
            Daftar Tarif Biaya Borongan Aktif
          </h4>
          <span class="text-xs text-gray-500 font-semibold" id="totalPackingCount"><?= count($packingFeeList) ?> Tarif</span>
        </div>

        <div class="max-h-80 overflow-y-auto">
          <table class="min-w-full divide-y divide-gray-200 text-xs">
            <thead class="bg-gray-50 text-gray-600 font-semibold text-[11px] uppercase">
              <tr>
                <th class="px-4 py-3 text-center w-12">#</th>
                <th class="px-4 py-3 text-left w-64 sm:w-72">Nama Tarif / Borongan</th>
                <th class="px-4 py-3 text-right w-44">Biaya / Kg</th>
                <th class="px-4 py-3 text-left">Keterangan</th>
                <th class="px-4 py-3 text-center w-24">Aksi</th>
              </tr>
            </thead>
            <tbody id="packingTableBody" class="divide-y divide-gray-100 bg-white">
              <!-- Rendered via JS -->
            </tbody>
          </table>
        </div>
      </div>

      <!-- Modal Footer -->
      <div class="flex items-center justify-end pt-4 border-t border-gray-100 mt-5">
        <button type="button" id="btnSelesaiModalPacking"
          class="px-5 py-2.5 rounded-lg bg-gray-800 hover:bg-gray-900 text-white font-semibold text-xs transition">
          Selesai / Tutup
        </button>
      </div>

    </div>
  </div>
</div>



<!-- ============================================================== -->
<!-- MODAL LIGHTBOX PREVIEW KTP -->
<!-- ============================================================== -->
<div id="modalLightboxKtp" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-black/80 backdrop-blur-xs">
  <div class="relative max-w-2xl w-full bg-white rounded-2xl overflow-hidden shadow-2xl">
    <div class="flex items-center justify-between p-4 border-b border-gray-100 bg-gray-50">
      <div class="flex items-center gap-2">
        <span class="material-symbols-outlined text-yellow-600">badge</span>
        <h4 class="font-bold text-gray-800 text-sm" id="lightboxTitle">Foto KTP</h4>
      </div>
      <button type="button" id="btnTutupLightbox" class="text-gray-400 hover:text-gray-700 p-1 rounded-lg hover:bg-gray-200 transition">
        <span class="material-symbols-outlined">close</span>
      </button>
    </div>
    <div class="p-4 flex items-center justify-center bg-gray-900 max-h-[75vh] overflow-auto">
      <img id="lightboxImg" src="" alt="KTP Karyawan" class="max-w-full max-h-[70vh] rounded shadow object-contain">
    </div>
  </div>
</div>

<!-- Script Pagination bawaan -->
<script src="../assets/js/table-pagination.js"></script>

<script>
  document.addEventListener("DOMContentLoaded", function() {

    // 1. Inisialisasi Pagination & Pencarian Tabel
    initTablePagination({
      tableId: "materialTable",
      rowsPerPageId: "rowsPerPage",
      searchInputId: "searchInput",
      paginationId: "paginationControls",
      infoId: "totalRowsInfo"
    });

    // Filter Kategori (Status & Basic)
    const filterStatus = document.getElementById("filterStatus");
    const filterBasic = document.getElementById("filterBasic");
    const searchInput = document.getElementById("searchInput");
    const tableRows = document.querySelectorAll("#materialTable .data-row");

    function applyCustomFilters() {
      const valStatus = filterStatus.value.toLowerCase();
      const valBasic = filterBasic.value.toLowerCase();
      const searchVal = searchInput.value.toLowerCase();

      tableRows.forEach(row => {
        const rowStatus = (row.dataset.status || "").toLowerCase();
        const rowBasic = (row.dataset.basic || "").toLowerCase();
        const rowText = row.innerText.toLowerCase();

        const matchStatus = !valStatus || rowStatus === valStatus;
        const matchBasic = !valBasic || rowBasic === valBasic;
        const matchSearch = !searchVal || rowText.includes(searchVal);

        if (matchStatus && matchBasic && matchSearch) {
          row.classList.add("match");
        } else {
          row.classList.remove("match");
          row.style.display = "none";
        }
      });

      document.getElementById("rowsPerPage").dispatchEvent(new Event("change"));
    }

    filterStatus.addEventListener("change", applyCustomFilters);
    filterBasic.addEventListener("change", applyCustomFilters);
    searchInput.addEventListener("input", applyCustomFilters);

    // ==============================================================
    // 2. LOGIKA BASIC (HARIAN / BORONGAN) -> TAMPIL/SEMBUNYIKAN GAJI
    // ==============================================================
    const radioHarian = document.getElementById("radioHarian");
    const radioBorongan = document.getElementById("radioBorongan");
    const groupGaji = document.getElementById("groupGaji");
    const inputGaji = document.getElementById("inputGaji");
    const groupBiayaLembur = document.getElementById("groupBiayaLembur");
    const inputBiayaLembur = document.getElementById("inputBiayaLembur");
    const notePackingBorongan = document.getElementById("notePackingBorongan");

    function toggleGajiField() {
      if (radioBorongan.checked) {
        groupGaji.classList.add("hidden");
        inputGaji.value = "0";
        notePackingBorongan.classList.remove("hidden");
        if (groupBiayaLembur) {
          groupBiayaLembur.classList.add("hidden");
        }
        if (inputBiayaLembur) {
          inputBiayaLembur.value = "0";
          inputBiayaLembur.removeAttribute("required");
        }
      } else {
        groupGaji.classList.remove("hidden");
        notePackingBorongan.classList.add("hidden");
        if (groupBiayaLembur) {
          groupBiayaLembur.classList.remove("hidden");
        }
        if (inputBiayaLembur) {
          inputBiayaLembur.setAttribute("required", "required");
          if (!inputBiayaLembur.value || inputBiayaLembur.value === "0") {
            inputBiayaLembur.value = (<?= (float)$tarifLemburMaster ?> > 0 ? <?= (float)$tarifLemburMaster ?> : 10000).toLocaleString("id-ID");
          }
        }
      }
    }

    radioHarian.addEventListener("change", toggleGajiField);
    radioBorongan.addEventListener("change", toggleGajiField);

    // Format Ribuan pada Input Gaji & Biaya Lembur
    inputGaji.addEventListener("input", function(e) {
      let clean = e.target.value.replace(/\D/g, "");
      e.target.value = clean !== "" ? parseInt(clean).toLocaleString("id-ID") : "";
    });

    if (inputBiayaLembur) {
      inputBiayaLembur.addEventListener("input", function(e) {
        let clean = e.target.value.replace(/\D/g, "");
        e.target.value = clean !== "" ? parseInt(clean).toLocaleString("id-ID") : "";
      });
    }

    // ==============================================================
    // 3. DROPDOWN DIVISI KUSTOM (EDIT, DELETE, TAMBAH BARU)
    // ==============================================================
    const divisiDropdownWrapper = document.getElementById("divisiDropdownWrapper");
    const divisiDropdownBtn = document.getElementById("divisiDropdownBtn");
    const divisiDropdownPanel = document.getElementById("divisiDropdownPanel");
    const divisiDropdownLabel = document.getElementById("divisiDropdownLabel");
    const divisiDropdownIcon = document.getElementById("divisiDropdownIcon");
    const divisiList = document.getElementById("divisiList");
    const divisiNewInput = document.getElementById("divisiNewInput");
    const btnSimpanDivisi = document.getElementById("btnSimpanDivisi");
    const divisiFeedback = document.getElementById("divisiFeedback");
    const divisiSearchInput = document.getElementById("divisiSearchInput");
    const inputDivisiId = document.getElementById("inputDivisiId");

    let currentDivisions = <?= json_encode($divisiList) ?>;

    function renderDivisiList(filter = "") {
      divisiList.innerHTML = "";
      const filtered = currentDivisions.filter(d =>
        d.nama_divisi.toLowerCase().includes(filter.toLowerCase())
      );

      if (filtered.length === 0) {
        const li = document.createElement("li");
        li.className = "px-3 py-2 text-xs text-gray-400 text-center italic";
        li.textContent = "Tidak ada divisi ditemukan";
        divisiList.appendChild(li);
        return;
      }

      filtered.forEach(div => {
        const isSelected = String(inputDivisiId.value) === String(div.id);
        const li = document.createElement("li");
        li.className = `flex items-center justify-between px-3 py-2 text-xs hover:bg-yellow-50 group transition ${isSelected ? 'bg-yellow-50 font-semibold' : ''}`;

        li.innerHTML = `
        <button type="button" class="btn-select-div flex-1 text-left py-0.5 truncate text-gray-800" data-id="${div.id}" data-nama="${div.nama_divisi}">
          ${isSelected ? '<span class="text-yellow-600 mr-1.5 font-bold">✓</span>' : ''}${escapeHtml(div.nama_divisi)}
        </button>
        <div class="flex items-center gap-1 opacity-80 group-hover:opacity-100">
          <button type="button" class="btn-edit-div p-1 text-yellow-600 hover:text-yellow-800 hover:bg-yellow-100 rounded transition" data-id="${div.id}" data-nama="${escapeHtml(div.nama_divisi)}" title="Edit Divisi">
            <span class="material-symbols-outlined text-sm">edit</span>
          </button>
          <button type="button" class="btn-delete-div p-1 text-red-500 hover:text-red-700 hover:bg-red-50 rounded transition" data-id="${div.id}" data-nama="${escapeHtml(div.nama_divisi)}" title="Hapus Divisi">
            <span class="material-symbols-outlined text-sm">delete</span>
          </button>
        </div>
      `;
        divisiList.appendChild(li);
      });
    }

    divisiDropdownBtn.addEventListener("click", function(e) {
      e.stopPropagation();
      const isHidden = divisiDropdownPanel.classList.contains("hidden");
      divisiDropdownPanel.classList.toggle("hidden", !isHidden);
      divisiDropdownIcon.classList.toggle("rotate-180", isHidden);
      if (isHidden) {
        divisiSearchInput.value = "";
        renderDivisiList();
        setTimeout(() => divisiSearchInput.focus(), 50);
      }
    });

    divisiSearchInput.addEventListener("input", function() {
      renderDivisiList(this.value);
    });

    document.addEventListener("click", function(e) {
      if (!divisiDropdownWrapper.contains(e.target)) {
        divisiDropdownPanel.classList.add("hidden");
        divisiDropdownIcon.classList.remove("rotate-180");
      }
    });

    divisiDropdownPanel.addEventListener("click", function(e) {
      e.stopPropagation();
    });

    divisiList.addEventListener("click", function(e) {
      const btnSelect = e.target.closest(".btn-select-div");
      if (btnSelect) {
        selectDivisi(btnSelect.dataset.id, btnSelect.dataset.nama);
        divisiDropdownPanel.classList.add("hidden");
        divisiDropdownIcon.classList.remove("rotate-180");
        return;
      }

      const btnEdit = e.target.closest(".btn-edit-div");
      if (btnEdit) {
        e.stopPropagation();
        const divId = btnEdit.dataset.id;
        const currentName = btnEdit.dataset.nama;
        const newName = prompt("Ubah nama divisi:", currentName);
        if (newName && newName.trim() !== "" && newName.trim() !== currentName) {
          updateDivisi(divId, newName.trim());
        }
        return;
      }

      const btnDel = e.target.closest(".btn-delete-div");
      if (btnDel) {
        e.stopPropagation();
        const divId = btnDel.dataset.id;
        const divName = btnDel.dataset.nama;
        if (confirm(`Apakah Anda yakin ingin menghapus divisi "${divName}"?`)) {
          deleteDivisi(divId);
        }
        return;
      }
    });

    function selectDivisi(id, nama) {
      inputDivisiId.value = id || "";
      if (id && nama) {
        divisiDropdownLabel.textContent = nama;
        divisiDropdownLabel.className = "text-gray-900 font-medium";
      } else {
        divisiDropdownLabel.textContent = "-- Pilih Divisi --";
        divisiDropdownLabel.className = "text-gray-400";
      }
      renderDivisiList();
    }

    btnSimpanDivisi.addEventListener("click", function() {
      const nama = divisiNewInput.value.trim();
      if (!nama) {
        showDivisiFeedback("Nama divisi tidak boleh kosong.", "red");
        return;
      }

      btnSimpanDivisi.disabled = true;
      btnSimpanDivisi.textContent = "...";

      const fd = new FormData();
      fd.append("action", "add");
      fd.append("nama_divisi", nama);

      fetch("ajax-divisi.php", {
          method: "POST",
          body: fd
        })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            if (!res.already_exists) {
              currentDivisions.push({
                id: res.id,
                nama_divisi: res.nama_divisi
              });
              currentDivisions.sort((a, b) => a.nama_divisi.localeCompare(b.nama_divisi));
            }
            selectDivisi(res.id, res.nama_divisi);
            divisiNewInput.value = "";
            showDivisiFeedback(res.already_exists ? "Divisi sudah ada & dipilih." : "Divisi berhasil disimpan!", "green");
            setTimeout(() => {
              divisiFeedback.classList.add("hidden");
              divisiDropdownPanel.classList.add("hidden");
              divisiDropdownIcon.classList.remove("rotate-180");
            }, 1000);
          } else {
            showDivisiFeedback(res.message || "Gagal menyimpan divisi.", "red");
          }
        })
        .catch(() => showDivisiFeedback("Gagal menghubungi server.", "red"))
        .finally(() => {
          btnSimpanDivisi.disabled = false;
          btnSimpanDivisi.textContent = "Simpan";
        });
    });

    divisiNewInput.addEventListener("keydown", function(e) {
      if (e.key === "Enter") {
        e.preventDefault();
        btnSimpanDivisi.click();
      }
    });

    function updateDivisi(id, newName) {
      const fd = new FormData();
      fd.append("action", "edit");
      fd.append("id", id);
      fd.append("nama_divisi", newName);

      fetch("ajax-divisi.php", {
          method: "POST",
          body: fd
        })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            const item = currentDivisions.find(d => String(d.id) === String(id));
            if (item) item.nama_divisi = newName;
            if (String(inputDivisiId.value) === String(id)) {
              divisiDropdownLabel.textContent = newName;
            }
            renderDivisiList(divisiSearchInput.value);
          } else {
            alert(res.message || "Gagal mengubah divisi.");
          }
        })
        .catch(() => alert("Terjadi kesalahan jaringan."));
    }

    function deleteDivisi(id) {
      const fd = new FormData();
      fd.append("action", "delete");
      fd.append("id", id);

      fetch("ajax-divisi.php", {
          method: "POST",
          body: fd
        })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            currentDivisions = currentDivisions.filter(d => String(d.id) !== String(id));
            if (String(inputDivisiId.value) === String(id)) {
              selectDivisi("", "");
            } else {
              renderDivisiList(divisiSearchInput.value);
            }
          } else {
            alert(res.message || "Gagal menghapus divisi.");
          }
        })
        .catch(() => alert("Terjadi kesalahan jaringan."));
    }

    function showDivisiFeedback(msg, color) {
      divisiFeedback.textContent = msg;
      divisiFeedback.className = "text-[11px] mt-1 " + (color === "red" ? "text-red-600" : "text-green-600");
      divisiFeedback.classList.remove("hidden");
    }

    // ==============================================================
    // 4. UPLOAD FOTO KTP PREVIEW & DRAG-AND-DROP
    // ==============================================================
    const dropzoneKtp = document.getElementById("dropzoneKtp");
    const inputFotoKtp = document.getElementById("inputFotoKtp");
    const ktpPlaceholder = document.getElementById("ktpPlaceholder");
    const ktpPreviewContainer = document.getElementById("ktpPreviewContainer");
    const ktpImagePreview = document.getElementById("ktpImagePreview");
    const ktpFileName = document.getElementById("ktpFileName");
    const ktpFileSize = document.getElementById("ktpFileSize");
    const btnHapusFotoKtp = document.getElementById("btnHapusFotoKtp");

    ktpPlaceholder.addEventListener("click", () => inputFotoKtp.click());

    inputFotoKtp.addEventListener("change", function() {
      if (this.files && this.files[0]) {
        const file = this.files[0];
        tampilkanPreviewKtp(file);
      }
    });

    function tampilkanPreviewKtp(fileOrUrl, isExisting = false) {
      ktpPlaceholder.classList.add("hidden");
      ktpPreviewContainer.classList.remove("hidden");
      ktpPreviewContainer.classList.add("flex");

      if (isExisting) {
        ktpImagePreview.src = "uploads/" + fileOrUrl;
        ktpFileName.textContent = fileOrUrl;
        ktpFileSize.textContent = "Foto KTP saat ini";
      } else {
        ktpFileName.textContent = fileOrUrl.name;
        ktpFileSize.textContent = (fileOrUrl.size / 1024).toFixed(1) + " KB";
        const reader = new FileReader();
        reader.onload = e => {
          ktpImagePreview.src = e.target.result;
        };
        reader.readAsDataURL(fileOrUrl);
      }
    }

    btnHapusFotoKtp.addEventListener("click", function(e) {
      e.stopPropagation();
      inputFotoKtp.value = "";
      ktpImagePreview.src = "";
      ktpPlaceholder.classList.remove("hidden");
      ktpPreviewContainer.classList.add("hidden");
      ktpPreviewContainer.classList.remove("flex");
    });

    ['dragenter', 'dragover'].forEach(eventName => {
      dropzoneKtp.addEventListener(eventName, e => {
        e.preventDefault();
        dropzoneKtp.classList.add('border-yellow-500', 'bg-yellow-50/50');
      });
    });
    ['dragleave', 'drop'].forEach(eventName => {
      dropzoneKtp.addEventListener(eventName, e => {
        e.preventDefault();
        dropzoneKtp.classList.remove('border-yellow-500', 'bg-yellow-50/50');
      });
    });
    dropzoneKtp.addEventListener('drop', e => {
      if (e.dataTransfer.files && e.dataTransfer.files[0]) {
        inputFotoKtp.files = e.dataTransfer.files;
        tampilkanPreviewKtp(e.dataTransfer.files[0]);
      }
    });

    // ==============================================================
    // 5. MODAL TAMBAH & EDIT KARYAWAN
    // ==============================================================
    const modalKaryawan = document.getElementById("modalKaryawan");
    const modalTitle = document.getElementById("modalTitle");
    const modalAlert = document.getElementById("modalAlert");
    const formKaryawan = document.getElementById("formKaryawan");
    const karyawanId = document.getElementById("karyawanId");
    const inputNama = document.getElementById("inputNama");
    const inputNoWa = document.getElementById("inputNoWa");
    const inputBahanId = document.getElementById("inputBahanId");
    const statusAktif = document.getElementById("statusAktif");
    const statusNonAktif = document.getElementById("statusNonAktif");
    const btnTambahKaryawan = document.getElementById("btnTambahKaryawan");
    const btnTutupModal = document.getElementById("btnTutupModal");
    const btnBatalModal = document.getElementById("btnBatalModal");
    const btnSubmitKaryawan = document.getElementById("btnSubmitKaryawan");

    function openModal() {
      modalAlert.classList.add("hidden");
      modalKaryawan.classList.remove("hidden");
      document.body.style.overflow = "hidden";
    }

    function closeModal() {
      modalKaryawan.classList.add("hidden");
      document.body.style.overflow = "";
      formKaryawan.reset();
      karyawanId.value = "0";
      selectDivisi("", "");
      btnHapusFotoKtp.click();
      radioHarian.checked = true;
      statusAktif.checked = true;
      toggleGajiField();
    }

    btnTutupModal.addEventListener("click", closeModal);
    btnBatalModal.addEventListener("click", closeModal);
    document.getElementById("modalBackdrop").addEventListener("click", closeModal);

    // Tombol Tambah Karyawan Baru
    btnTambahKaryawan.addEventListener("click", function() {
      modalTitle.textContent = "Tambah Karyawan Baru";
      document.getElementById("submitLabel").textContent = "Simpan Karyawan";
      karyawanId.value = "0";
      formKaryawan.reset();
      radioHarian.checked = true;
      statusAktif.checked = true;
      inputGaji.value = "";
      if (inputBiayaLembur) {
        inputBiayaLembur.value = (<?= (float)$tarifLemburMaster ?> > 0 ? <?= (float)$tarifLemburMaster ?> : 10000).toLocaleString("id-ID");
      }
      selectDivisi("", "");
      btnHapusFotoKtp.click();
      toggleGajiField();
      openModal();
      setTimeout(() => inputNama.focus(), 50);
    });

    // Tombol Edit Karyawan
    document.querySelectorAll(".btn-edit-karyawan").forEach(btn => {
      btn.addEventListener("click", function() {
        const id = this.dataset.id;
        const nama = this.dataset.nama;
        const nowa = this.dataset.nowa;
        const basic = this.dataset.basic;
        const gaji = parseFloat(this.dataset.gaji) || 0;
        const biayaLembur = parseFloat(this.dataset.biayalembur) || 0;
        const divisiId = this.dataset.divisi;
        const divisiNama = this.dataset.divisinama;
        const bahanId = this.dataset.bahan;
        const status = this.dataset.status;
        const fotoKtp = this.dataset.fotoktp;

        modalTitle.textContent = "Edit Data Karyawan";
        document.getElementById("submitLabel").textContent = "Perbarui Karyawan";
        karyawanId.value = id;
        inputNama.value = nama;
        inputNoWa.value = nowa;
        inputBahanId.value = bahanId || "";

        if (basic === "borongan") {
          radioBorongan.checked = true;
        } else {
          radioHarian.checked = true;
        }
        toggleGajiField();

        if (basic === "harian" && gaji > 0) {
          inputGaji.value = gaji.toLocaleString("id-ID");
        } else {
          inputGaji.value = "0";
        }

        if (inputBiayaLembur) {
          if (basic === "borongan") {
            inputBiayaLembur.value = "0";
          } else {
            inputBiayaLembur.value = biayaLembur > 0 ? biayaLembur.toLocaleString("id-ID") : "0";
          }
        }

        if (divisiId) {
          selectDivisi(divisiId, divisiNama);
        } else {
          selectDivisi("", "");
        }

        if (status === "non_aktif") {
          statusNonAktif.checked = true;
        } else {
          statusAktif.checked = true;
        }

        if (fotoKtp) {
          tampilkanPreviewKtp(fotoKtp, true);
        } else {
          btnHapusFotoKtp.click();
        }

        openModal();
      });
    });

    // Submit Form Karyawan (AJAX)
    formKaryawan.addEventListener("submit", function(e) {
      e.preventDefault();

      if (!inputNama.value.trim()) {
        showModalAlert("Nama karyawan wajib diisi.", "red");
        inputNama.focus();
        return;
      }

      btnSubmitKaryawan.disabled = true;
      const origText = document.getElementById("submitLabel").textContent;
      document.getElementById("submitLabel").textContent = "Menyimpan...";

      const fd = new FormData(formKaryawan);

      fetch("simpan-karyawan.php", {
          method: "POST",
          body: fd
        })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            showModalAlert(res.message, "green");
            setTimeout(() => {
              window.location.reload();
            }, 600);
          } else {
            showModalAlert(res.message || "Gagal menyimpan data karyawan.", "red");
            btnSubmitKaryawan.disabled = false;
            document.getElementById("submitLabel").textContent = origText;
          }
        })
        .catch(err => {
          showModalAlert("Terjadi kesalahan sistem.", "red");
          btnSubmitKaryawan.disabled = false;
          document.getElementById("submitLabel").textContent = origText;
        });
    });

    function showModalAlert(msg, color) {
      modalAlert.textContent = msg;
      modalAlert.className = `mb-3 p-3 rounded-lg text-sm ${color === 'red' ? 'bg-red-50 text-red-700 border border-red-200' : 'bg-green-50 text-green-700 border border-green-200'}`;
      modalAlert.classList.remove("hidden");
    }

    // ==============================================================
    // 6. HAPUS KARYAWAN (AJAX)
    // ==============================================================
    document.querySelectorAll(".btn-hapus-karyawan").forEach(btn => {
      btn.addEventListener("click", function() {
        const id = this.dataset.id;
        const nama = this.dataset.nama;

        if (confirm(`Apakah Anda yakin ingin menghapus karyawan "${nama}"?`)) {
          const fd = new FormData();
          fd.append("id", id);
          fd.append("is_ajax", "1");

          fetch("hapus-karyawan.php", {
              method: "POST",
              body: fd
            })
            .then(r => r.json())
            .then(res => {
              if (res.success) {
                alert(res.message);
                window.location.reload();
              } else {
                alert(res.message || "Gagal menghapus karyawan.");
              }
            })
            .catch(() => alert("Terjadi kesalahan koneksi."));
        }
      });
    });

    // ==============================================================
    // 7. LIGHTBOX PREVIEW FOTO KTP
    // ==============================================================
    const modalLightboxKtp = document.getElementById("modalLightboxKtp");
    const lightboxImg = document.getElementById("lightboxImg");
    const lightboxTitle = document.getElementById("lightboxTitle");
    const btnTutupLightbox = document.getElementById("btnTutupLightbox");

    document.querySelectorAll(".btn-preview-ktp").forEach(btn => {
      btn.addEventListener("click", function() {
        const src = this.dataset.src;
        const nama = this.dataset.nama;
        lightboxImg.src = src;
        lightboxTitle.textContent = "Foto KTP: " + nama;
        modalLightboxKtp.classList.remove("hidden");
      });
    });

    btnTutupLightbox.addEventListener("click", () => modalLightboxKtp.classList.add("hidden"));
    modalLightboxKtp.addEventListener("click", (e) => {
      if (e.target === modalLightboxKtp) modalLightboxKtp.classList.add("hidden");
    });

    // ==============================================================
    // 8. LOGIKA MODAL PENGATURAN BIAYA BORONGAN
    // ==============================================================
    const btnBukaModalPacking = document.getElementById("btnBukaModalPacking");
    const modalPackingFee = document.getElementById("modalPackingFee");
    const btnTutupModalPacking = document.getElementById("btnTutupModalPacking");
    const btnSelesaiModalPacking = document.getElementById("btnSelesaiModalPacking");
    const modalPackingBackdrop = document.getElementById("modalPackingBackdrop");
    const packingTableBody = document.getElementById("packingTableBody");
    const totalPackingCount = document.getElementById("totalPackingCount");
    const formPackingFee = document.getElementById("formPackingFee");
    const packingFeeId = document.getElementById("packingFeeId");
    const packingFeeAction = document.getElementById("packingFeeAction");
    const formPackingTitle = document.getElementById("formPackingTitle");
    const btnBatalEditPacking = document.getElementById("btnBatalEditPacking");
    const inputNamaPacking = document.getElementById("inputNamaPacking");
    const inputBiayaPacking = document.getElementById("inputBiayaPacking");
    const inputKetPacking = document.getElementById("inputKetPacking");
    const btnSubmitPackingLabel = document.getElementById("btnSubmitPackingLabel");
    const packingAlert = document.getElementById("packingAlert");

    let currentPackingFees = <?= json_encode($packingFeeList) ?>;

    function openPackingModal() {
      modalPackingFee.classList.remove("hidden");
      document.body.style.overflow = "hidden";
      renderPackingFees();
      resetFormPacking();
    }

    function closePackingModal() {
      modalPackingFee.classList.add("hidden");
      document.body.style.overflow = "";
    }

    btnBukaModalPacking.addEventListener("click", openPackingModal);
    btnTutupModalPacking.addEventListener("click", closePackingModal);
    btnSelesaiModalPacking.addEventListener("click", closePackingModal);
    modalPackingBackdrop.addEventListener("click", closePackingModal);

    function resetFormPacking() {
      formPackingFee.reset();
      packingFeeId.value = "0";
      packingFeeAction.value = "add";
      formPackingTitle.innerHTML = `<span class="material-symbols-outlined text-sm text-yellow-600">add_circle</span> Tambah Tarif Borongan Baru`;
      btnSubmitPackingLabel.textContent = "Simpan";
      btnBatalEditPacking.classList.add("hidden");
      packingAlert.classList.add("hidden");
    }

    btnBatalEditPacking.addEventListener("click", resetFormPacking);

    // Format Ribuan Input Biaya Borongan
    inputBiayaPacking.addEventListener("input", function(e) {
      let clean = e.target.value.replace(/\D/g, "");
      e.target.value = clean !== "" ? parseInt(clean).toLocaleString("id-ID") : "";
    });

    function renderPackingFees() {
      packingTableBody.innerHTML = "";
      totalPackingCount.textContent = `${currentPackingFees.length} Tarif`;

      if (currentPackingFees.length === 0) {
        packingTableBody.innerHTML = `
        <tr>
          <td colspan="5" class="px-4 py-8 text-center text-gray-400 italic">
            Belum ada tarif biaya borongan yang diatur.
          </td>
        </tr>
      `;
        return;
      }

      currentPackingFees.forEach((item, index) => {
        const tr = document.createElement("tr");
        tr.className = "hover:bg-amber-50/40 transition";
        tr.innerHTML = `
        <td class="px-4 py-3 text-center text-gray-500 font-medium">${index + 1}</td>
        <td class="px-4 py-3 font-bold text-gray-900">${escapeHtml(item.nama_biaya)}</td>
        <td class="px-4 py-3 text-right font-bold text-emerald-700 whitespace-nowrap">
          Rp ${parseInt(item.biaya_per_kg).toLocaleString("id-ID")} <span class="text-[10px] text-gray-400 font-normal">/ kg</span>
        </td>
        <td class="px-4 py-3 text-gray-700 whitespace-normal leading-relaxed text-xs">
          ${item.keterangan ? escapeHtml(item.keterangan) : '<span class="text-gray-400 italic">-</span>'}
        </td>
        <td class="px-4 py-3 text-center whitespace-nowrap">
          <div class="flex items-center justify-center gap-1.5">
            <button type="button" class="btn-edit-packing p-1.5 text-yellow-600 hover:text-yellow-800 hover:bg-yellow-100 rounded-lg transition"
              data-id="${item.id}"
              data-nama="${escapeHtml(item.nama_biaya)}"
              data-biaya="${item.biaya_per_kg}"
              data-ket="${escapeHtml(item.keterangan || '')}"
              title="Edit Tarif">
              <span class="material-symbols-outlined text-base">edit</span>
            </button>
            <button type="button" class="btn-delete-packing p-1.5 text-red-500 hover:text-red-700 hover:bg-red-50 rounded-lg transition"
              data-id="${item.id}"
              data-nama="${escapeHtml(item.nama_biaya)}"
              title="Hapus Tarif">
              <span class="material-symbols-outlined text-base">delete</span>
            </button>
          </div>
        </td>
      `;
        packingTableBody.appendChild(tr);
      });
    }

    // Handle Edit & Delete Tarif Borongan dari Tabel
    packingTableBody.addEventListener("click", function(e) {
      const btnEdit = e.target.closest(".btn-edit-packing");
      if (btnEdit) {
        packingFeeId.value = btnEdit.dataset.id;
        packingFeeAction.value = "edit";
        inputNamaPacking.value = btnEdit.dataset.nama;
        inputBiayaPacking.value = parseInt(btnEdit.dataset.biaya).toLocaleString("id-ID");
        inputKetPacking.value = btnEdit.dataset.ket;
        formPackingTitle.innerHTML = `<span class="material-symbols-outlined text-sm text-yellow-600">edit_note</span> Ubah Tarif: ${escapeHtml(btnEdit.dataset.nama)}`;
        btnSubmitPackingLabel.textContent = "Perbarui";
        btnBatalEditPacking.classList.remove("hidden");
        inputNamaPacking.focus();
        return;
      }

      const btnDel = e.target.closest(".btn-delete-packing");
      if (btnDel) {
        const id = btnDel.dataset.id;
        const nama = btnDel.dataset.nama;
        if (confirm(`Apakah Anda yakin ingin menghapus tarif "${nama}"?`)) {
          const fd = new FormData();
          fd.append("action", "delete");
          fd.append("id", id);

          fetch("ajax-packing-fee.php", {
              method: "POST",
              body: fd
            })
            .then(r => r.json())
            .then(res => {
              if (res.success) {
                currentPackingFees = currentPackingFees.filter(x => String(x.id) !== String(id));
                renderPackingFees();
                showPackingAlert(res.message, "green");
              } else {
                showPackingAlert(res.message || "Gagal menghapus tarif.", "red");
              }
            })
            .catch(() => showPackingAlert("Terjadi kesalahan jaringan.", "red"));
        }
        return;
      }
    });

    // Submit Form Tarif Packing (Add & Edit)
    formPackingFee.addEventListener("submit", function(e) {
      e.preventDefault();

      const fd = new FormData(formPackingFee);
      const action = packingFeeAction.value;

      fetch("ajax-packing-fee.php", {
          method: "POST",
          body: fd
        })
        .then(r => r.json())
        .then(res => {
          if (res.success) {
            showPackingAlert(res.message, "green");
            // Refresh list data dari server
            fetch("ajax-packing-fee.php?action=list")
              .then(r => r.json())
              .then(listRes => {
                if (listRes.success) {
                  currentPackingFees = listRes.data;
                  renderPackingFees();
                }
              });
            resetFormPacking();
          } else {
            showPackingAlert(res.message || "Gagal memproses tarif.", "red");
          }
        })
        .catch(() => showPackingAlert("Terjadi kesalahan jaringan.", "red"));
    });

    function showPackingAlert(msg, color) {
      packingAlert.textContent = msg;
      packingAlert.className = `mb-3 p-2.5 rounded-lg text-xs ${color === 'red' ? 'bg-red-50 text-red-700 border border-red-200' : 'bg-green-50 text-green-700 border border-green-200'}`;
      packingAlert.classList.remove("hidden");
      setTimeout(() => packingAlert.classList.add("hidden"), 3500);
    }

    function escapeHtml(str) {
      if (!str) return '';
      return str.replace(/[&<>"']/g, function(m) {
        return {
          '&': '&amp;',
          '<': '&lt;',
          '>': '&gt;',
          '"': '&quot;',
          "'": '&#039;'
        } [m];
      });
    }

    // Render initial divisions
    renderDivisiList();
  });
</script>

<?php include "../partials/footer.php"; ?>