<?php
session_start();
require "../../config.php";
$conn = get_conn2(); // Gunakan koneksi DB alsz2632_ahadi

// Pastikan user sudah login
if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login.php");
  exit();
}

// ----------------------------------------------------
// PROSES CRUD (POST ACTION)
// ----------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] === "POST") {
  $action = $_POST["action"] ?? "";

  // 1. TAMBAH HASIL PRODUKSI
  if ($action === "tambah") {
    $id_bahan    = (int)($_POST["id_bahan"] ?? 0);
    $nama_produk = trim($_POST["nama_produk"] ?? "");
    $keterangan  = trim($_POST["keterangan"] ?? "");

    if ($id_bahan <= 0 || empty($nama_produk)) {
      $_SESSION["error"] = "Bahan asal dan nama produk wajib diisi!";
    } else {
      // Ambil satuan otomatis dari data bahan master
      $stmtBhn = $conn->prepare("SELECT satuan FROM bb_bahan_master WHERE id = ? LIMIT 1");
      $stmtBhn->bind_param("i", $id_bahan);
      $stmtBhn->execute();
      $rBhn = $stmtBhn->get_result()->fetch_assoc();
      $stmtBhn->close();

      $satuan = $rBhn['satuan'] ?? 'Kg';
      $jumlah = 0.00; // Jumlah awal 0, diisi melalui menu proses produksi

      $stmt = $conn->prepare("INSERT INTO bb_hasil_produksi (id_bahan, nama_produk, jumlah, satuan, keterangan) VALUES (?, ?, ?, ?, ?)");
      $stmt->bind_param("isdss", $id_bahan, $nama_produk, $jumlah, $satuan, $keterangan);
      if ($stmt->execute()) {
        $_SESSION["success"] = "Data hasil produksi \"" . htmlspecialchars($nama_produk) . "\" berhasil ditambahkan.";
      } else {
        $_SESSION["error"] = "Gagal menambahkan data: " . $conn->error;
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }

  // 2. EDIT HASIL PRODUKSI
  if ($action === "edit") {
    $id          = (int)($_POST["id"] ?? 0);
    $id_bahan    = (int)($_POST["id_bahan"] ?? 0);
    $nama_produk = trim($_POST["nama_produk"] ?? "");
    $keterangan  = trim($_POST["keterangan"] ?? "");

    if ($id <= 0 || $id_bahan <= 0 || empty($nama_produk)) {
      $_SESSION["error"] = "Data tidak lengkap untuk diperbarui!";
    } else {
      // Ambil satuan otomatis dari data bahan master yang dipilih
      $stmtBhn = $conn->prepare("SELECT satuan FROM bb_bahan_master WHERE id = ? LIMIT 1");
      $stmtBhn->bind_param("i", $id_bahan);
      $stmtBhn->execute();
      $rBhn = $stmtBhn->get_result()->fetch_assoc();
      $stmtBhn->close();

      $satuan = $rBhn['satuan'] ?? 'Kg';

      $stmt = $conn->prepare("UPDATE bb_hasil_produksi SET id_bahan = ?, nama_produk = ?, satuan = ?, keterangan = ? WHERE id = ?");
      $stmt->bind_param("isssi", $id_bahan, $nama_produk, $satuan, $keterangan, $id);
      if ($stmt->execute()) {
        $_SESSION["success"] = "Perubahan hasil produksi \"" . htmlspecialchars($nama_produk) . "\" berhasil disimpan.";
      } else {
        $_SESSION["error"] = "Gagal memperbarui data: " . $conn->error;
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }

  // 3. HAPUS HASIL PRODUKSI
  if ($action === "hapus") {
    $id = (int)($_POST["id"] ?? 0);
    if ($id > 0) {
      $stmt = $conn->prepare("DELETE FROM bb_hasil_produksi WHERE id = ?");
      $stmt->bind_param("i", $id);
      if ($stmt->execute()) {
        $_SESSION["success"] = "Data hasil produksi berhasil dihapus.";
      } else {
        $_SESSION["error"] = "Gagal menghapus data: " . $conn->error;
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }
}

// ----------------------------------------------------
// STATISTIK RINGKASAN
// ----------------------------------------------------
$statRes = $conn->query("SELECT COUNT(*) as total_item, COALESCE(SUM(jumlah), 0) as total_qty FROM bb_hasil_produksi");
$stat = $statRes ? $statRes->fetch_assoc() : ['total_item' => 0, 'total_qty' => 0];

$topRes = $conn->query("SELECT nama_produk, jumlah, satuan FROM bb_hasil_produksi ORDER BY jumlah DESC LIMIT 1");
$topItem = $topRes ? $topRes->fetch_assoc() : null;

// ----------------------------------------------------
// AMBIL MASTER BAHAN UNTUK DROPDOWN MODAL
// ----------------------------------------------------
$resBahan = $conn->query("SELECT id, nama_bahan, satuan FROM bb_bahan_master ORDER BY nama_bahan ASC");
$bahanList = [];
if ($resBahan) {
  while ($bRow = $resBahan->fetch_assoc()) {
    $bahanList[] = $bRow;
  }
}

// ----------------------------------------------------
// AMBIL SEMUA DATA HASIL PRODUKSI (JOIN BAHAN MASTER)
// ----------------------------------------------------
$query = "
  SELECT hp.*, bm.nama_bahan 
  FROM bb_hasil_produksi hp 
  LEFT JOIN bb_bahan_master bm ON bm.id = hp.id_bahan 
  ORDER BY hp.id DESC
";
$result = $conn->query($query);

// Layout settings
$pageTitle = "Hasil Produksi - Fayyfir Belanja Harian";
$activeMenu = "hasil-produksi";
$activeModule = "Hasil Produksi";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <!-- Header Page -->
  <div class="flex flex-col sm:flex-row justify-between sm:items-center gap-4 mb-6">
    <div>
      <h1 class="text-2xl font-bold text-gray-800 tracking-tight">Hasil Produksi</h1>
      <p class="text-xs text-gray-500 mt-1">Kelola dan pantau stok barang jadi / produk akhir hasil produksi</p>
    </div>
    <button type="button" onclick="openTambahModal()"
      class="inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-yellow-500 hover:bg-yellow-600 text-white font-semibold text-sm rounded-xl shadow-sm hover:shadow transition">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
      </svg>
      Tambah Hasil Produksi
    </button>
  </div>

  <!-- Alert Notifikasi -->
  <?php if (isset($_SESSION["success"])): ?>
    <div class="mb-6 flex items-center gap-3 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm shadow-xs">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-emerald-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
      </svg>
      <span class="font-medium"><?= $_SESSION["success"];
                                unset($_SESSION["success"]); ?></span>
    </div>
  <?php endif; ?>

  <?php if (isset($_SESSION["error"])): ?>
    <div class="mb-6 flex items-center gap-3 p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm shadow-xs">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-red-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
      </svg>
      <span class="font-medium"><?= $_SESSION["error"];
                                unset($_SESSION["error"]); ?></span>
    </div>
  <?php endif; ?>

  <!-- Summary Cards -->
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
    <div class="bg-white p-5 rounded-2xl shadow-xs border border-gray-100 flex items-center gap-4">
      <div class="w-12 h-12 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
        </svg>
      </div>
      <div>
        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Item Produk</p>
        <h3 class="text-2xl font-bold text-gray-900 mt-0.5"><?= number_format($stat['total_item'] ?? 0, 0, ',', '.') ?></h3>
        <p class="text-[11px] text-gray-400">Jenis produk terdaftar</p>
      </div>
    </div>

    <div class="bg-white p-5 rounded-2xl shadow-xs border border-gray-100 flex items-center gap-4">
      <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
      </div>
      <div>
        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Kuantitas</p>
        <h3 class="text-2xl font-bold text-emerald-700 mt-0.5">
          <?= number_format($stat['total_qty'] ?? 0, 0, ',', '.') ?>
        </h3>
        <p class="text-[11px] text-gray-400">Akumulasi kuantitas produk</p>
      </div>
    </div>

    <div class="bg-white p-5 rounded-2xl shadow-xs border border-gray-100 flex items-center gap-4">
      <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />
        </svg>
      </div>
      <div>
        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Stok Terbanyak</p>
        <h3 class="text-lg font-bold text-gray-800 mt-0.5 truncate max-w-[170px]" title="<?= htmlspecialchars($topItem['nama_produk'] ?? '-') ?>">
          <?= htmlspecialchars($topItem['nama_produk'] ?? '-') ?>
        </h3>
        <p class="text-[11px] text-gray-500">
          <?= $topItem ? number_format($topItem['jumlah'], 0, ',', '.') . ' ' . htmlspecialchars($topItem['satuan']) : 'Belum ada data' ?>
        </p>
      </div>
    </div>
  </div>

  <!-- Container Tabel -->
  <div class="bg-white shadow-xs rounded-2xl overflow-hidden border border-gray-200">
    <!-- Header Tabel & Filter -->
    <div class="p-4 sm:p-5 border-b border-gray-100 flex flex-col sm:flex-row justify-between items-center gap-3">
      <div class="relative w-full sm:w-80">
        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
        </span>
        <input id="searchInput" type="text" placeholder="Cari nama produk, bahan asal, satuan, keterangan..."
          class="w-full pl-9 pr-4 py-2 border border-gray-300 rounded-xl text-xs sm:text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
      </div>

      <div class="flex items-center gap-2 text-xs sm:text-sm text-gray-600 self-end sm:self-auto">
        <span>Tampilkan</span>
        <select id="rowsPerPage" class="border border-gray-300 rounded-lg px-2.5 py-1.5 bg-white text-xs sm:text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none">
          <option value="10" selected>10</option>
          <option value="25">25</option>
          <option value="50">50</option>
          <option value="100">100</option>
        </select>
        <span>baris</span>
      </div>
    </div>

    <!-- Tabel Data -->
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-xs sm:text-sm">
        <thead class="bg-gray-800 text-yellow-400 uppercase text-[11px] font-bold tracking-wider">
          <tr>
            <th class="px-4 py-3.5 text-center w-14">#</th>
            <th class="px-4 py-3.5 text-left">Nama Produk</th>
            <th class="px-4 py-3.5 text-left">Bahan Asal</th>
            <th class="px-4 py-3.5 text-right">Jumlah</th>
            <th class="px-4 py-3.5 text-center">Satuan</th>
            <th class="px-4 py-3.5 text-left">Keterangan</th>
            <th class="px-4 py-3.5 text-center">Terakhir Diperbarui</th>
            <th class="px-4 py-3.5 text-center w-28">Aksi</th>
          </tr>
        </thead>
        <tbody id="materialTable" class="divide-y divide-gray-100">
          <?php if ($result && $result->num_rows > 0): ?>
            <?php $no = 1;
            while ($row = $result->fetch_assoc()): ?>
              <tr class="data-row hover:bg-gray-50/80 transition">
                <td class="px-4 py-3.5 text-center text-gray-500 font-medium"><?= $no++ ?></td>
                <td class="px-4 py-3.5 font-bold text-gray-900">
                  <div class="flex items-center gap-2">
                    <span class="w-7 h-7 rounded-lg bg-yellow-100 text-yellow-800 flex items-center justify-center font-bold text-xs shrink-0">
                      <?= strtoupper(substr($row["nama_produk"], 0, 1)) ?>
                    </span>
                    <span><?= htmlspecialchars($row["nama_produk"]) ?></span>
                  </div>
                </td>
                <td class="px-4 py-3.5 whitespace-nowrap">
                  <?php if (!empty($row["nama_bahan"])): ?>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold bg-blue-50 text-blue-700 border border-blue-200">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-blue-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                      </svg>
                      <?= htmlspecialchars($row["nama_bahan"]) ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400 italic text-xs">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3.5 text-right font-extrabold text-gray-900">
                  <?= number_format($row["jumlah"], ($row["jumlah"] == floor($row["jumlah"])) ? 0 : 2, ',', '.') ?>
                </td>
                <td class="px-4 py-3.5 text-center">
                  <span class="inline-block px-2.5 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-700 border border-gray-200">
                    <?= htmlspecialchars($row["satuan"]) ?>
                  </span>
                </td>
                <td class="px-4 py-3.5 text-gray-600 max-w-xs truncate" title="<?= htmlspecialchars($row["keterangan"] ?? '') ?>">
                  <?= !empty($row["keterangan"]) ? htmlspecialchars($row["keterangan"]) : '<span class="text-gray-300 italic">-</span>' ?>
                </td>
                <td class="px-4 py-3.5 text-center text-gray-500 text-xs">
                  <?= date("d M Y H:i", strtotime($row["updated_at"])) ?>
                </td>
                <td class="px-4 py-3.5 text-center">
                  <div class="flex items-center justify-center gap-1.5">
                    <!-- Tombol Edit -->
                    <button type="button"
                      onclick='openEditModal(<?= (int)$row["id"] ?>, <?= (int)($row["id_bahan"] ?? 0) ?>, <?= json_encode($row["nama_produk"]) ?>, <?= json_encode($row["keterangan"] ?? "") ?>)'
                      class="p-1.5 text-yellow-600 hover:text-yellow-700 hover:bg-yellow-50 rounded-lg transition" title="Edit">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                      </svg>
                    </button>
                    <!-- Tombol Hapus -->
                    <button type="button"
                      onclick='confirmHapus(<?= (int)$row["id"] ?>, <?= json_encode($row["nama_produk"]) ?>)'
                      class="p-1.5 text-red-600 hover:text-red-700 hover:bg-red-50 rounded-lg transition" title="Hapus">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                      </svg>
                    </button>
                  </div>
                </td>
              </tr>
            <?php endwhile; ?>
          <?php else: ?>
            <tr>
              <td colspan="8" class="text-center py-12 text-gray-400 italic">
                <div class="flex flex-col items-center justify-center gap-2">
                  <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                  </svg>
                  <p class="text-sm">Belum ada data hasil produksi yang tersimpan.</p>
                  <button type="button" onclick="openTambahModal()" class="text-xs text-yellow-600 font-bold hover:underline mt-1">+ Tambah Sekarang</button>
                </div>
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Pagination Controls -->
    <div class="p-4 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-gray-500">
      <div id="totalRowsInfo">Menampilkan data hasil produksi</div>
      <div id="paginationControls" class="flex items-center gap-1"></div>
    </div>
  </div>
</main>

<!-- ==================================================== -->
<!-- MODAL 1: TAMBAH HASIL PRODUKSI -->
<!-- ==================================================== -->
<div id="modalTambah" class="fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 hidden">
  <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100">
    <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-gray-50">
      <div class="flex items-center gap-2.5">
        <div class="w-8 h-8 rounded-lg bg-yellow-100 text-yellow-700 flex items-center justify-center">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
        </div>
        <h3 class="text-base font-bold text-gray-800">Tambah Hasil Produksi</h3>
      </div>
      <button type="button" onclick="closeTambahModal()" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-200/50">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form method="POST" action="index.php" class="p-5 space-y-4">
      <input type="hidden" name="action" value="tambah">

      <!-- Pilihan Bahan Baku Asal -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Bahan Asal <span class="text-red-500">*</span>
        </label>
        <select name="id_bahan" id="tambah_id_bahan" required
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition bg-white">
          <option value="">-- Pilih Bahan Asal --</option>
          <?php foreach ($bahanList as $b): ?>
            <option value="<?= $b['id'] ?>">
              <?= htmlspecialchars($b['nama_bahan']) ?> (Satuan: <?= htmlspecialchars($b['satuan']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
        <p class="text-[11px] text-gray-400 mt-1">Pilih jenis bahan mentah asal. Satuan produk otomatis mengikuti satuan dari bahan ini.</p>
      </div>

      <!-- Nama Produk -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Nama Jenis Produk <span class="text-red-500">*</span>
        </label>
        <input type="text" name="nama_produk" id="tambah_nama_produk" required placeholder="Contoh: Briket Hexagonal Premium, Arang Ayak..."
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
      </div>

      <!-- Informasi Pengisian Kuantitas -->
      <div class="p-3.5 bg-amber-50/80 rounded-xl border border-amber-200/70 flex items-start gap-2.5 text-xs text-amber-900">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div>
          <span class="font-bold">Info Stok Awal:</span> Jumlah/kuantitas stok awal dimulai dari 0 dan akan terisi secara otomatis melalui pencatatan hasil produksi harian di menu <strong>Proses Produksi</strong>.
        </div>
      </div>

      <!-- Keterangan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Keterangan
        </label>
        <textarea name="keterangan" id="tambah_keterangan" rows="3" placeholder="Keterangan tambahan atau catatan spesifikasi produk (opsional)..."
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition"></textarea>
      </div>

      <div class="pt-3 border-t border-gray-100 flex justify-end gap-2.5">
        <button type="button" onclick="closeTambahModal()"
          class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold text-xs rounded-xl transition">
          Batal
        </button>
        <button type="submit"
          class="px-5 py-2 bg-yellow-500 hover:bg-yellow-600 text-white font-bold text-xs rounded-xl shadow-sm transition">
          Simpan Produk
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ==================================================== -->
<!-- MODAL 2: EDIT HASIL PRODUKSI -->
<!-- ==================================================== -->
<div id="modalEdit" class="fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 hidden">
  <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100">
    <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-gray-50">
      <div class="flex items-center gap-2.5">
        <div class="w-8 h-8 rounded-lg bg-yellow-100 text-yellow-700 flex items-center justify-center">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
          </svg>
        </div>
        <h3 class="text-base font-bold text-gray-800">Edit Hasil Produksi</h3>
      </div>
      <button type="button" onclick="closeEditModal()" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-200/50">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <form method="POST" action="index.php" class="p-5 space-y-4">
      <input type="hidden" name="action" value="edit">
      <input type="hidden" name="id" id="edit_id">

      <!-- Pilihan Bahan Baku Asal -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Bahan Asal <span class="text-red-500">*</span>
        </label>
        <select name="id_bahan" id="edit_id_bahan" required
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition bg-white">
          <option value="">-- Pilih Bahan Asal --</option>
          <?php foreach ($bahanList as $b): ?>
            <option value="<?= $b['id'] ?>">
              <?= htmlspecialchars($b['nama_bahan']) ?> (Satuan: <?= htmlspecialchars($b['satuan']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
        <p class="text-[11px] text-gray-400 mt-1">Satuan produk otomatis mengikuti satuan dari bahan yang dipilih.</p>
      </div>

      <!-- Nama Produk -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Nama Jenis Produk <span class="text-red-500">*</span>
        </label>
        <input type="text" name="nama_produk" id="edit_nama_produk" required placeholder="Nama produk..."
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
      </div>

      <!-- Keterangan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Keterangan
        </label>
        <textarea name="keterangan" id="edit_keterangan" rows="3" placeholder="Keterangan..."
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition"></textarea>
      </div>

      <div class="pt-3 border-t border-gray-100 flex justify-end gap-2.5">
        <button type="button" onclick="closeEditModal()"
          class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold text-xs rounded-xl transition">
          Batal
        </button>
        <button type="submit"
          class="px-5 py-2 bg-yellow-500 hover:bg-yellow-600 text-white font-bold text-xs rounded-xl shadow-sm transition">
          Simpan Perubahan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Hidden Form untuk Hapus -->
<form id="formHapusHasilProduksi" method="POST" action="index.php" class="hidden">
  <input type="hidden" name="action" value="hapus">
  <input type="hidden" name="id" id="hapus_id">
</form>

<script src="../assets/js/table-pagination.js"></script>
<script>
  // Inisialisasi Pagination Universal
  document.addEventListener("DOMContentLoaded", function() {
    if (typeof initTablePagination === "function") {
      initTablePagination({
        tableId: "materialTable",
        rowsPerPageId: "rowsPerPage",
        searchInputId: "searchInput",
        paginationId: "paginationControls",
        infoId: "totalRowsInfo"
      });
    }
  });

  // Modal Tambah
  function openTambahModal() {
    document.getElementById('modalTambah').classList.remove('hidden');
    document.getElementById('tambah_id_bahan').focus();
  }

  function closeTambahModal() {
    document.getElementById('modalTambah').classList.add('hidden');
  }

  // Modal Edit
  function openEditModal(id, idBahan, nama, keterangan) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_id_bahan').value = idBahan || '';
    document.getElementById('edit_nama_produk').value = nama;
    document.getElementById('edit_keterangan').value = keterangan || '';
    document.getElementById('modalEdit').classList.remove('hidden');
    document.getElementById('edit_nama_produk').focus();
  }

  function closeEditModal() {
    document.getElementById('modalEdit').classList.add('hidden');
  }

  // Konfirmasi Hapus
  function confirmHapus(id, nama) {
    if (confirm('Apakah Anda yakin ingin menghapus hasil produksi "' + nama + '"?')) {
      document.getElementById('hapus_id').value = id;
      document.getElementById('formHapusHasilProduksi').submit();
    }
  }

  // Close modal via ESC key
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
      closeTambahModal();
      closeEditModal();
    }
  });
</script>

<?php include "../partials/footer.php"; ?>