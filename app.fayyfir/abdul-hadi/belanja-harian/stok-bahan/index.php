<?php
session_start();
require_once __DIR__ . "/../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda

// Pastikan user sudah login
if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login.php");
  exit();
}

// Helper pembersih format angka: hilangkan trailing ,00 (misal 50,00 jadi 50)
if (!function_exists('format_angka_bersih')) {
  function format_angka_bersih($angka, $maxDecimals = 2)
  {
    $val = (float)($angka ?? 0);
    if (floor($val) == $val) {
      return number_format($val, 0, ',', '.');
    }
    $formatted = number_format($val, $maxDecimals, ',', '.');
    return rtrim(rtrim($formatted, '0'), ',');
  }
}

// Helper unformat input angka Indonesia (titik ribuan, koma desimal) ke float SQL
if (!function_exists('unformat_number_sql')) {
  function unformat_number_sql($val)
  {
    if (is_int($val) || is_float($val)) {
      return (float)$val;
    }
    $str = trim((string)($val ?? '0'));
    if ($str === '') return 0.0;
    $str = str_replace('.', '', $str);
    $str = str_replace(',', '.', $str);
    return (float)$str;
  }
}

// ==============================================================
// 1. PROSES CRUD BAHAN TAMBAHAN (POST / GET)
// ==============================================================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["action"])) {
  $action = $_POST["action"];

  // TAMBAH BAHAN TAMBAHAN
  if ($action === "tambah_bahan_tambahan") {
    $nama_bahan       = trim($_POST["nama_bahan"] ?? "");
    $satuan           = trim($_POST["satuan"] ?? "Kg");
    $jumlah_berat     = unformat_number_sql($_POST["jumlah_berat"] ?? 0);
    $stok_minimum     = unformat_number_sql($_POST["stok_minimum"] ?? 0);
    $harga_per_satuan = unformat_number_sql($_POST["harga_per_satuan"] ?? 0);
    $total_harga      = $jumlah_berat * $harga_per_satuan;
    $tanggal_beli     = !empty($_POST["tanggal_beli"]) ? $_POST["tanggal_beli"] : date("Y-m-d");
    $catatan          = trim($_POST["catatan"] ?? "");

    if ($nama_bahan === "" || $jumlah_berat <= 0) {
      $_SESSION["flash_msg"] = [
        "type" => "error",
        "text" => "Nama bahan dan jumlah berat yang dibeli wajib diisi dengan angka valid."
      ];
    } else {
      $stmt = $conn->prepare("INSERT INTO bb_bahan_tambahan (nama_bahan, satuan, jumlah_berat, stok_minimum, harga_per_satuan, total_harga, tanggal_beli, catatan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
      $stmt->bind_param("ssddddss", $nama_bahan, $satuan, $jumlah_berat, $stok_minimum, $harga_per_satuan, $total_harga, $tanggal_beli, $catatan);
      if ($stmt->execute()) {
        $_SESSION["flash_msg"] = [
          "type" => "success",
          "text" => "Data bahan tambahan \"" . htmlspecialchars($nama_bahan) . "\" berhasil disimpan!"
        ];
      } else {
        $_SESSION["flash_msg"] = [
          "type" => "error",
          "text" => "Gagal menyimpan bahan tambahan: " . $conn->error
        ];
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }

  // EDIT BAHAN TAMBAHAN
  if ($action === "edit_bahan_tambahan") {
    $id               = (int)($_POST["id"] ?? 0);
    $nama_bahan       = trim($_POST["nama_bahan"] ?? "");
    $satuan           = trim($_POST["satuan"] ?? "Kg");
    $jumlah_berat     = unformat_number_sql($_POST["jumlah_berat"] ?? 0);
    $stok_minimum     = unformat_number_sql($_POST["stok_minimum"] ?? 0);
    $harga_per_satuan = unformat_number_sql($_POST["harga_per_satuan"] ?? 0);
    $total_harga      = $jumlah_berat * $harga_per_satuan;
    $tanggal_beli     = !empty($_POST["tanggal_beli"]) ? $_POST["tanggal_beli"] : date("Y-m-d");
    $catatan          = trim($_POST["catatan"] ?? "");

    if ($id <= 0 || $nama_bahan === "" || $jumlah_berat <= 0) {
      $_SESSION["flash_msg"] = [
        "type" => "error",
        "text" => "Data bahan tambahan tidak valid untuk diperbarui."
      ];
    } else {
      $stmt = $conn->prepare("UPDATE bb_bahan_tambahan SET nama_bahan = ?, satuan = ?, jumlah_berat = ?, stok_minimum = ?, harga_per_satuan = ?, total_harga = ?, tanggal_beli = ?, catatan = ? WHERE id = ?");
      $stmt->bind_param("ssddddssi", $nama_bahan, $satuan, $jumlah_berat, $stok_minimum, $harga_per_satuan, $total_harga, $tanggal_beli, $catatan, $id);
      if ($stmt->execute()) {
        $_SESSION["flash_msg"] = [
          "type" => "success",
          "text" => "Perubahan bahan tambahan \"" . htmlspecialchars($nama_bahan) . "\" berhasil disimpan!"
        ];
      } else {
        $_SESSION["flash_msg"] = [
          "type" => "error",
          "text" => "Gagal memperbarui bahan tambahan: " . $conn->error
        ];
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }

  // HAPUS BAHAN TAMBAHAN (VIA POST)
  if ($action === "hapus_bahan_tambahan") {
    $id = (int)($_POST["id"] ?? 0);
    if ($id > 0) {
      $stmt = $conn->prepare("DELETE FROM bb_bahan_tambahan WHERE id = ?");
      $stmt->bind_param("i", $id);
      if ($stmt->execute()) {
        $_SESSION["flash_msg"] = [
          "type" => "success",
          "text" => "Data bahan tambahan berhasil dihapus dari sistem."
        ];
      } else {
        $_SESSION["flash_msg"] = [
          "type" => "error",
          "text" => "Gagal menghapus bahan tambahan: " . $conn->error
        ];
      }
      $stmt->close();
    }
    header("Location: index.php");
    exit();
  }
}

// HAPUS BAHAN TAMBAHAN (VIA GET FALLBACK)
if (isset($_GET["action"]) && $_GET["action"] === "hapus_bt" && isset($_GET["id"])) {
  $id = (int)$_GET["id"];
  if ($id > 0) {
    $stmt = $conn->prepare("DELETE FROM bb_bahan_tambahan WHERE id = ?");
    $stmt->bind_param("i", $id);
    if ($stmt->execute()) {
      $_SESSION["flash_msg"] = [
        "type" => "success",
        "text" => "Data bahan tambahan berhasil dihapus dari sistem."
      ];
    } else {
      $_SESSION["flash_msg"] = [
        "type" => "error",
        "text" => "Gagal menghapus bahan tambahan: " . $conn->error
      ];
    }
    $stmt->close();
  }
  header("Location: index.php");
  exit();
}


// ==============================================================
// 2. QUERY DATA BAHAN UTAMA & DATA BAHAN TAMBAHAN
// ==============================================================

// Query 1: Ambil data stok Bahan Utama dari View bb_v_stok_bahan
$query_utama = "SELECT * FROM bb_v_stok_bahan ORDER BY nama_bahan ASC";
$result_utama = $conn->query($query_utama);

$total_jenis_utama = 0;
$total_stok_utama = 0;
$total_proses_utama = 0;
$total_susut_utama = 0;
$total_kirim_utama = 0;
$list_utama = [];
if ($result_utama) {
  while ($row = $result_utama->fetch_assoc()) {
    $list_utama[] = $row;
    $total_jenis_utama++;
    $total_stok_utama += (float)($row['stok_tersedia'] ?? 0);
    $total_proses_utama += (float)($row['total_proses'] ?? 0);
    $total_susut_utama += (float)($row['total_susut_jalan'] ?? 0);
    $total_kirim_utama += (float)($row['total_kirim'] ?? 0);
  }
}

// Query 1b: Hitung kontainer lunas Fayyfir 2 yang belum terdaftar di bb_pembelian_awal
// (Khusus Arang Batok — untuk badge informatif di tabel bahan utama)
$res_k_lunas = $conn->query("
    SELECT COUNT(*) AS jumlah, COALESCE(SUM(COALESCE(tw.total_weight,0)),0) AS total_kg
    FROM containers c
    LEFT JOIN (
        SELECT container_id, SUM(weight_kg) AS total_weight
        FROM transactions GROUP BY container_id
    ) tw ON tw.container_id = c.id
    WHERE c.status = 'lunas'
      AND c.id NOT IN (
          SELECT pa2.id_kontainer FROM bb_pembelian_awal pa2
          WHERE pa2.id_kontainer IS NOT NULL
      )
");
$info_kontainer_lunas = $res_k_lunas ? $res_k_lunas->fetch_assoc() : ['jumlah' => 0, 'total_kg' => 0];

// Query 2: Ambil data Bahan Tambahan
$query_tambahan = "SELECT * FROM bb_bahan_tambahan ORDER BY tanggal_beli DESC, id DESC";
$result_tambahan = $conn->query($query_tambahan);

$total_item_tambahan = 0;
$total_berat_tambahan = 0;
$total_biaya_tambahan = 0;
$list_tambahan = [];
$low_stock_tambahan = [];
if ($result_tambahan) {
  while ($row = $result_tambahan->fetch_assoc()) {
    $list_tambahan[] = $row;
    $total_item_tambahan++;
    $total_berat_tambahan += (float)($row['jumlah_berat'] ?? 0);
    $total_biaya_tambahan += (float)($row['total_harga'] ?? 0);

    $sMin = (float)($row['stok_minimum'] ?? 0);
    $sCur = (float)($row['jumlah_berat'] ?? 0);
    if (($sMin > 0 && $sCur <= $sMin) || $sCur <= 0) {
      $low_stock_tambahan[] = $row;
    }
  }
}

// Variabel layout aktif
$activeMenu = "stok-bahan";
$activeModule = "Stok Bahan";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<!-- SweetAlert2 CDN untuk dialog konfirmasi & notifikasi modern -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<!-- Konten Utama -->
<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">

  <!-- Header Page -->
  <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-6 gap-3">
    <div>
      <h2 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
        <span class="p-2 bg-amber-100 text-amber-700 rounded-xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </span>
        Stok & Manajemen Bahan
      </h2>
      <p class="text-sm text-gray-500 mt-1">Pencatatan dan pemantauan stok bahan baku utama serta bahan tambahan / penolong produksi.</p>
    </div>
  </div>

  <!-- Notifikasi Peringatan Batas Bawah Stok Bahan Tambahan -->
  <?php if (!empty($low_stock_tambahan)): ?>
    <div class="mb-6 p-4.5 rounded-2xl bg-amber-50 border-2 border-amber-300 text-amber-950 shadow-sm flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
      <div class="flex items-start gap-3">
        <div class="p-2.5 bg-amber-500 text-white rounded-xl shrink-0 mt-0.5 shadow-xs">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
          </svg>
        </div>
        <div>
          <h4 class="font-bold text-sm text-amber-900 flex items-center gap-2">
            <span>Peringatan Stok Bahan Tambahan Menipis</span>
            <span class="px-2 py-0.5 rounded-full text-[11px] font-extrabold bg-amber-200 text-amber-800">
              <?= count($low_stock_tambahan); ?> Bahan Perlu Perhatian
            </span>
          </h4>
          <div class="text-xs text-amber-800/90 mt-1.5 space-y-1">
            <?php foreach ($low_stock_tambahan as $lst):
              $isZero = ((float)$lst['jumlah_berat'] <= 0);
            ?>
              <div class="flex items-center gap-2 flex-wrap">
                <span class="w-1.5 h-1.5 rounded-full <?= $isZero ? 'bg-red-500' : 'bg-amber-500'; ?>"></span>
                <strong><?= htmlspecialchars($lst['nama_bahan']); ?></strong>:
                Sisa <strong><?= format_angka_bersih($lst['jumlah_berat']); ?> <?= htmlspecialchars($lst['satuan']); ?></strong>
                <?php if ((float)$lst['stok_minimum'] > 0): ?>
                  <span class="text-gray-600">(Batas Bawah: <?= format_angka_bersih($lst['stok_minimum']); ?> <?= htmlspecialchars($lst['satuan']); ?>)</span>
                <?php endif; ?>
                <?= $isZero ? '<span class="px-1.5 py-0.2 rounded bg-red-100 text-red-700 font-extrabold text-[10px]">STOK HABIS (0)</span>' : '<span class="px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 font-bold text-[10px]">MENYENTUH BATAS BAWAH</span>'; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <button type="button" onclick="openModalTambahBahanTambahan()" class="shrink-0 px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold rounded-xl shadow-xs transition cursor-pointer">
        + Restock / Tambah Stok
      </button>
    </div>
  <?php endif; ?>

  <!-- Flash Notification Session -->
  <?php if (isset($_SESSION['flash_msg'])): ?>
    <?php
    $flash = $_SESSION['flash_msg'];
    unset($_SESSION['flash_msg']);
    $isSuccess = ($flash['type'] === 'success');
    ?>
    <div class="mb-6 p-4 rounded-xl text-sm flex items-center justify-between <?= $isSuccess ? 'bg-emerald-50 border border-emerald-200 text-emerald-800' : 'bg-red-50 border border-red-200 text-red-800'; ?> shadow-xs transition">
      <div class="flex items-center gap-3">
        <?php if ($isSuccess): ?>
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-emerald-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
        <?php else: ?>
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-red-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
        <?php endif; ?>
        <span class="font-medium"><?= htmlspecialchars($flash['text']); ?></span>
      </div>
      <button onclick="this.parentElement.remove()" class="text-gray-400 hover:text-gray-600 font-bold">&times;</button>
    </div>
  <?php endif; ?>

  <!-- Flash Notification Query Params (Lama) -->
  <?php if (isset($_GET['delete']) && $_GET['delete'] === 'success'): ?>
    <div class="mb-6 p-4 bg-green-50 border border-green-200 text-green-700 rounded-xl text-sm flex items-center gap-2">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
      </svg>
      Data bahan utama berhasil dihapus dari sistem.
    </div>
  <?php elseif (isset($_GET['delete']) && $_GET['delete'] === 'error'): ?>
    <div class="mb-6 p-4 bg-red-50 border border-red-200 text-red-700 rounded-xl text-sm flex items-center gap-2">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
      </svg>
      Gagal menghapus data bahan utama.
    </div>
  <?php endif; ?>

  <!-- Stat Cards Summary -->
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
    <!-- Card 1: Sisa Stok Siap Pakai -->
    <div class="bg-white p-5 rounded-2xl border border-gray-200 shadow-2xs hover:shadow-xs transition">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold uppercase tracking-wider text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-lg">Sisa Stok Siap Pakai</span>
        <div class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center font-bold">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
          </svg>
        </div>
      </div>
      <div class="mt-4">
        <div class="text-2xl font-extrabold text-emerald-700"><?= format_angka_bersih($total_stok_utama); ?> <span class="text-sm font-semibold text-emerald-600/70">Kg</span></div>
        <p class="text-xs text-gray-500 mt-1">Stok belum masuk produksi dari <strong class="text-gray-800"><?= $total_jenis_utama; ?></strong> jenis bahan</p>
      </div>
    </div>

    <!-- Card 2: Stok Masuk Produksi -->
    <div class="bg-white p-5 rounded-2xl border border-gray-200 shadow-2xs hover:shadow-xs transition">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold uppercase tracking-wider text-amber-700 bg-amber-50 px-2.5 py-1 rounded-lg">Stok Masuk Produksi</span>
        <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center font-bold">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
          </svg>
        </div>
      </div>
      <div class="mt-4">
        <div class="text-2xl font-extrabold text-amber-700"><?= format_angka_bersih($total_proses_utama); ?> <span class="text-sm font-semibold text-amber-600/70">Kg</span></div>
        <p class="text-xs text-gray-500 mt-1">Total bahan utama yang telah diproses di lantai produksi</p>
      </div>
    </div>

    <!-- Card 3: Susut di Jalan -->
    <div class="bg-white p-5 rounded-2xl border border-gray-200 shadow-2xs hover:shadow-xs transition">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold uppercase tracking-wider text-rose-700 bg-rose-50 px-2.5 py-1 rounded-lg">Susut di Jalan</span>
        <div class="w-10 h-10 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center font-bold">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6" />
          </svg>
        </div>
      </div>
      <div class="mt-4">
        <div class="text-2xl font-extrabold text-rose-600"><?= ($total_susut_utama > 0 ? '-' : '') . format_angka_bersih($total_susut_utama); ?> <span class="text-sm font-semibold text-rose-500/70">Kg</span></div>
        <p class="text-xs text-gray-500 mt-1">Akumulasi penyusutan bobot selama perjalanan kirim</p>
      </div>
    </div>

    <!-- Card 4: Total Pembelian Awal -->
    <div class="bg-white p-5 rounded-2xl border border-gray-200 shadow-2xs hover:shadow-xs transition">
      <div class="flex items-center justify-between">
        <span class="text-xs font-bold uppercase tracking-wider text-indigo-700 bg-indigo-50 px-2.5 py-1 rounded-lg">Total Pembelian (Nota)</span>
        <div class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center font-bold">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
        </div>
      </div>
      <div class="mt-4">
        <div class="text-2xl font-extrabold text-indigo-800"><?= format_angka_bersih($total_kirim_utama); ?> <span class="text-sm font-semibold text-indigo-600/70">Kg</span></div>
        <p class="text-xs text-gray-500 mt-1">Akumulasi seluruh nota kirim (Supplier & Kontainer)</p>
      </div>
    </div>
  </div>


  <!-- ============================================================== -->
  <!-- BAGIAN 1: TABEL BAHAN BAKU UTAMA (ARANG BATOK, DLL)           -->
  <!-- ============================================================== -->
  <div class="bg-white shadow-sm rounded-2xl overflow-hidden border border-gray-200 mb-10">

    <div class="p-5 border-b border-gray-200 bg-linear-to-r from-gray-50 to-white flex flex-col md:flex-row md:items-center justify-between gap-3">
      <div>
        <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
          <span class="w-2.5 h-2.5 rounded-full bg-amber-500 inline-block"></span>
          Tabel 1: Bahan Baku Utama (Arang Batok, dsb)
        </h3>
        <p class="text-xs text-gray-500 mt-0.5">Stok bahan baku mentah dari pembelian supplier yang siap masuk tahap penampungan & produksi.</p>
      </div>
      <a href="../data-bahan/tambah-bahan.php" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-amber-500 hover:bg-amber-600 text-white text-xs font-semibold rounded-xl shadow-2xs transition self-start md:self-auto">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
        </svg>
        Master Bahan Utama
      </a>
    </div>

    <!-- Filter & Search Bahan Utama -->
    <div class="p-4 flex justify-between items-center flex-wrap gap-3 bg-white">
      <div class="relative w-full md:w-80">
        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
          </svg>
        </span>
        <input id="searchInput" type="text" placeholder="Cari bahan utama..." class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-400 focus:outline-none transition">
      </div>
      <div class="text-sm text-gray-600 flex items-center gap-2">
        <span>Tampilkan</span>
        <select id="rowsPerPage" class="border border-gray-300 rounded-lg px-2.5 py-1 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-amber-400">
          <option value="10" selected>10</option>
          <option value="25">25</option>
          <option value="50">50</option>
        </select>
        <span>baris</span>
      </div>
    </div>

    <!-- Table Bahan Utama -->
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-sm">
        <thead class="bg-gray-800 text-amber-400 font-semibold text-center">
          <tr>
            <th class="px-4 py-3.5 w-16">No</th>
            <th class="px-4 py-3.5 text-left">Nama Bahan Baku</th>
            <th class="px-4 py-3.5 text-right">Total Kirim (Nota)</th>
            <th class="px-4 py-3.5 text-right">Susut Jalan</th>
            <th class="px-4 py-3.5 text-center">Stok Masuk Produksi</th>
            <th class="px-4 py-3.5 text-center">Sisa Stok</th>
            <th class="px-4 py-3.5 text-center">Satuan</th>
            <th class="px-4 py-3.5 w-36 text-center">Aksi</th>
          </tr>
        </thead>
        <tbody id="materialTable" class="divide-y divide-gray-100 bg-white">
          <?php if (!empty($list_utama)): ?>
            <?php $no = 1;
            foreach ($list_utama as $row): ?>
              <tr class="data-row hover:bg-amber-50/40 transition">
                <td class="px-4 py-3 text-center text-gray-500 font-medium"><?= $no++; ?></td>
                <td class="px-4 py-3 font-semibold text-gray-800">
                  <div class="flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-amber-400 shrink-0"></span>
                    <div>
                      <?= htmlspecialchars($row["nama_bahan"]); ?>
                      <?php if (stripos($row['nama_bahan'], 'arang batok') !== false && (int)($info_kontainer_lunas['jumlah'] ?? 0) > 0): ?>
                        <div class="mt-0.5">
                          <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-yellow-700 bg-yellow-100 border border-yellow-300 px-2 py-0.5 rounded-full">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                            <?= (int)$info_kontainer_lunas['jumlah'] ?> Kontainer Lunas (+<?= format_angka_bersih($info_kontainer_lunas['total_kg']) ?> Kg)
                          </span>
                        </div>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
                <td class="px-4 py-3 text-right font-medium text-gray-700">
                  <?= format_angka_bersih($row["total_kirim"]); ?>
                </td>
                <td class="px-4 py-3 text-right">
                  <?php if ((float)$row['total_susut_jalan'] > 0): ?>
                    <span class="inline-block px-2.5 py-0.5 rounded-lg text-xs font-bold bg-rose-50 text-rose-600 border border-rose-200">
                      -<?= format_angka_bersih($row["total_susut_jalan"]); ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-400 text-xs">0</span>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 text-center font-bold text-gray-900">
                  <span class="inline-block px-3 py-1 rounded-lg font-bold <?= ($row['total_proses'] > 0) ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-gray-50 text-gray-500 border border-gray-200'; ?>">
                    <?= format_angka_bersih($row["total_proses"]); ?>
                  </span>
                </td>
                <td class="px-4 py-3 text-center font-bold text-gray-900">
                  <span class="inline-block px-3 py-1 rounded-lg <?= ($row['stok_tersedia'] > 0) ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-600 border border-red-200'; ?>">
                    <?= format_angka_bersih($row["stok_tersedia"]); ?>
                  </span>
                </td>
                <td class="px-4 py-3 text-gray-600 text-center font-medium"><?= htmlspecialchars($row["satuan"]); ?></td>
                <td class="px-4 py-3 text-center">
                  <div class="flex justify-center items-center gap-2">
                    <!-- Tombol Detail -->
                    <a href="view-detail.php?id=<?= $row['id_bahan']; ?>"
                      class="inline-flex items-center gap-1 px-2.5 py-1.5 bg-blue-50 text-blue-700 hover:bg-blue-100 rounded-lg text-xs font-semibold transition"
                      title="Lihat Rincian Pembelian">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                      </svg>
                      Detail
                    </a>

                    <!-- Tombol Hapus -->
                    <a href="hapus-bahan?id=<?= $row['id_bahan']; ?>"
                      onclick="return confirm('Apakah Anda yakin ingin menghapus data bahan ini?')"
                      class="inline-flex items-center p-1.5 bg-red-50 text-red-600 hover:bg-red-100 rounded-lg transition"
                      title="Hapus">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                      </svg>
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr>
              <td colspan="5" class="px-4 py-12 text-center text-gray-500">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-12 h-12 mx-auto mb-3 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
                </svg>
                Belum ada data stok bahan utama.
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="p-4 flex justify-between items-center text-sm text-gray-600 border-t border-gray-100 bg-gray-50/50">
      <div id="totalRowsInfo"></div>
      <div id="paginationControls" class="flex gap-1"></div>
    </div>

  </div>


  <!-- ============================================================== -->
  <!-- BAGIAN 2: TABEL BAHAN TAMBAHAN (PEMUTIH, TEPUNG KANJI, DLL)   -->
  <!-- ============================================================== -->
  <div class="bg-white shadow-sm rounded-2xl overflow-hidden border border-gray-200">

    <div class="p-5 border-b border-gray-200 bg-linear-to-r from-emerald-50/60 to-white flex flex-col md:flex-row md:items-center justify-between gap-3">
      <div>
        <h3 class="text-lg font-bold text-gray-800 flex items-center gap-2">
          <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 inline-block"></span>
          Tabel 2: Bahan Tambahan / Penolong (Pemutih, Tepung Kanji, dsb)
        </h3>
        <p class="text-xs text-gray-500 mt-0.5">Pencatatan pembelian bahan penolong untuk proses briket (pemutih, tepung kanji, perekat, dsb).</p>
      </div>
      <button type="button" onclick="openModalTambahBahanTambahan()" class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold rounded-xl shadow-sm hover:shadow transition self-start md:self-auto cursor-pointer">
        + Tambah Bahan Tambahan
      </button>
    </div>

    <!-- Filter & Search Bahan Tambahan -->
    <div class="p-4 flex justify-between items-center flex-wrap gap-3 bg-white">
      <div class="relative w-full md:w-80">
        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-gray-400">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
          </svg>
        </span>
        <input id="searchInputTambahan" type="text" placeholder="Cari bahan tambahan..." class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-400 focus:outline-none transition">
      </div>
      <div class="text-sm text-gray-600 flex items-center gap-2">
        <span>Tampilkan</span>
        <select id="rowsPerPageTambahan" class="border border-gray-300 rounded-lg px-2.5 py-1 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-400">
          <option value="10" selected>10</option>
          <option value="25">25</option>
          <option value="50">50</option>
        </select>
        <span>baris</span>
      </div>
    </div>

    <!-- Table Bahan Tambahan -->
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-sm">
        <thead class="bg-gray-800 text-emerald-400 font-semibold text-center">
          <tr>
            <th class="px-4 py-3.5 w-14">No</th>
            <th class="px-4 py-3.5 text-center w-28">Tgl Beli</th>
            <th class="px-4 py-3.5 text-left">Nama Bahan Tambahan</th>
            <th class="px-4 py-3.5 text-center">Stok Saat Ini</th>
            <th class="px-4 py-3.5 text-center">Batas Bawah</th>
            <th class="px-4 py-3.5 text-center">Satuan</th>
            <th class="px-4 py-3.5 text-right">Harga per Satuan</th>
            <th class="px-4 py-3.5 text-right">Total Biaya</th>
            <th class="px-4 py-3.5 text-left">Catatan</th>
            <th class="px-4 py-3.5 w-28 text-center">Aksi</th>
          </tr>
        </thead>
        <tbody id="bahanTambahanTable" class="divide-y divide-gray-100 bg-white">
          <?php if (!empty($list_tambahan)): ?>
            <?php $no = 1;
            foreach ($list_tambahan as $bt):
              $sCur = (float)($bt["jumlah_berat"] ?? 0);
              $sMin = (float)($bt["stok_minimum"] ?? 0);
              $isUnderLimit = ($sMin > 0 && $sCur <= $sMin);
              $isOutOfStock = ($sCur <= 0);
              $rowBg = $isOutOfStock ? 'bg-red-50/60 hover:bg-red-100/50' : ($isUnderLimit ? 'bg-amber-50/60 hover:bg-amber-100/50' : 'hover:bg-emerald-50/40');
            ?>
              <tr class="data-row <?= $rowBg; ?> transition">
                <td class="px-4 py-3 text-center text-gray-500 font-medium"><?= $no++; ?></td>
                <td class="px-4 py-3 text-center text-gray-600 text-xs font-mono">
                  <?= !empty($bt['tanggal_beli']) ? date('d/m/Y', strtotime($bt['tanggal_beli'])) : '-'; ?>
                </td>
                <td class="px-4 py-3 font-semibold text-gray-800">
                  <div class="flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full <?= $isOutOfStock ? 'bg-red-500' : ($isUnderLimit ? 'bg-amber-500' : 'bg-emerald-500'); ?> shrink-0"></span>
                    <span><?= htmlspecialchars($bt["nama_bahan"]); ?></span>
                    <?php if ($isOutOfStock): ?>
                      <span class="px-1.5 py-0.5 rounded text-[10px] font-extrabold bg-red-100 text-red-700 border border-red-200">Habis</span>
                    <?php elseif ($isUnderLimit): ?>
                      <span class="px-1.5 py-0.5 rounded text-[10px] font-extrabold bg-amber-100 text-amber-800 border border-amber-200">Menipis</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td class="px-4 py-3 text-center font-bold">
                  <span class="px-2 py-0.5 rounded <?= $isOutOfStock ? 'bg-red-100 text-red-700 font-extrabold' : ($isUnderLimit ? 'bg-amber-100 text-amber-800 font-bold' : 'bg-gray-100 text-gray-800'); ?>">
                    <?= format_angka_bersih($bt["jumlah_berat"]); ?>
                  </span>
                </td>
                <td class="px-4 py-3 text-center font-medium">
                  <?php if ($sMin > 0): ?>
                    <span class="px-2 py-0.5 rounded bg-gray-100 text-gray-700 text-xs font-mono font-semibold">
                      <?= format_angka_bersih($bt["stok_minimum"]); ?>
                    </span>
                  <?php else: ?>
                    <span class="text-gray-300 text-xs">-</span>
                  <?php endif; ?>
                </td>
                <td class="px-4 py-3 text-center font-medium text-emerald-700 bg-emerald-50/50">
                  <?= htmlspecialchars($bt["satuan"]); ?>
                </td>
                <td class="px-4 py-3 text-right font-mono text-gray-700">
                  Rp <?= format_angka_bersih($bt["harga_per_satuan"]); ?>
                </td>
                <td class="px-4 py-3 text-right font-mono font-bold text-emerald-700">
                  Rp <?= format_angka_bersih($bt["total_harga"]); ?>
                </td>
                <td class="px-4 py-3 text-gray-500 text-xs max-w-xs truncate" title="<?= htmlspecialchars($bt["catatan"] ?? ''); ?>">
                  <?= !empty($bt["catatan"]) ? htmlspecialchars($bt["catatan"]) : '<span class="text-gray-300">-</span>'; ?>
                </td>
                <td class="px-4 py-3 text-center">
                  <div class="flex justify-center items-center gap-1.5">
                    <!-- Tombol Edit -->
                    <button type="button"
                      onclick='openModalEditBahanTambahan(<?= json_encode($bt, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'
                      class="inline-flex items-center p-1.5 bg-amber-50 text-amber-600 hover:bg-amber-100 rounded-lg transition cursor-pointer"
                      title="Edit Data Bahan Tambahan">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                      </svg>
                    </button>

                    <!-- Tombol Hapus -->
                    <button type="button"
                      onclick="confirmHapusBahanTambahan(<?= $bt['id']; ?>, '<?= htmlspecialchars(addslashes($bt['nama_bahan'])); ?>')"
                      class="inline-flex items-center p-1.5 bg-red-50 text-red-600 hover:bg-red-100 rounded-lg transition cursor-pointer"
                      title="Hapus Data">
                      <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                      </svg>
                    </button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr>
              <td colspan="10" class="px-4 py-12 text-center text-gray-500">
                <div class="w-12 h-12 mx-auto mb-3 rounded-full bg-emerald-50 text-emerald-500 flex items-center justify-center">
                  <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                  </svg>
                </div>
                <p class="font-semibold text-gray-700">Belum ada data bahan tambahan.</p>
                <p class="text-xs text-gray-400 mt-1">Klik tombol <strong>+ Tambah Bahan Tambahan</strong> di atas untuk mencatat pemutih, tepung kanji, dsb.</p>
              </td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="p-4 flex justify-between items-center text-sm text-gray-600 border-t border-gray-100 bg-gray-50/50">
      <div id="totalRowsInfoTambahan"></div>
      <div id="paginationControlsTambahan" class="flex gap-1"></div>
    </div>

  </div>

</main>


<!-- ============================================================== -->
<!-- MODAL 1: TAMBAH BAHAN TAMBAHAN                                 -->
<!-- ============================================================== -->
<div id="modalTambahBahanTambahan" class="hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
  <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl border border-gray-100 overflow-hidden my-8 animate-in fade-in zoom-in duration-200">

    <!-- Modal Header -->
    <div class="px-6 py-4 bg-emerald-600 text-white flex items-center justify-between">
      <div class="flex items-center gap-2.5">
        <span class="p-2 bg-white/20 rounded-xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
          </svg>
        </span>
        <div>
          <h3 class="font-bold text-base">Tambah Bahan Tambahan</h3>
          <p class="text-xs text-emerald-100">Catat pembelian pemutih, tepung kanji, perekat, dll.</p>
        </div>
      </div>
      <button type="button" onclick="closeModalTambahBahanTambahan()" class="text-white/70 hover:text-white p-1 hover:bg-white/10 rounded-lg transition cursor-pointer">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
        </svg>
      </button>
    </div>

    <!-- Modal Form -->
    <form action="index.php" method="POST" class="p-6 space-y-4">
      <input type="hidden" name="action" value="tambah_bahan_tambahan">

      <!-- Nama Bahan Tambahan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Nama Bahan <span class="text-red-500">*</span>
        </label>
        <input type="text" name="nama_bahan" list="listRekomendasiBahan" required placeholder="Contoh: Pemutih, Tepung Kanji..."
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
        <datalist id="listRekomendasiBahan">
          <option value="Pemutih (Bleaching)"></option>
          <option value="Tepung Kanji / Tapioka"></option>
          <option value="Perekat (Binder)"></option>
          <option value="Tepung Jagung"></option>
          <option value="Kapur / Whitener"></option>
          <option value="Pewarna Arang"></option>
        </datalist>
      </div>

      <!-- Satuan & Tanggal Beli -->
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Satuan <span class="text-red-500">*</span>
          </label>
          <input type="text" name="satuan" list="listOpsiSatuan" required value="Kg" placeholder="Kg, Gram, Liter, Sak..."
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
          <datalist id="listOpsiSatuan">
            <option value="Kg"></option>
            <option value="Gram"></option>
            <option value="Liter"></option>
            <option value="Sak"></option>
            <option value="Karung"></option>
            <option value="Pcs"></option>
            <option value="Pail"></option>
          </datalist>
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Tanggal Pembelian <span class="text-red-500">*</span>
          </label>
          <input type="date" name="tanggal_beli" value="<?= date('Y-m-d'); ?>" required
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
        </div>
      </div>

      <!-- Jumlah Berat, Batas Bawah & Harga Satuan -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Jumlah Qty <span class="text-red-500">*</span>
          </label>
          <input type="text" inputmode="decimal" name="jumlah_berat" id="tambah_jumlah_berat" required placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5" title="Notifikasi peringatan akan muncul jika stok di bawah batas ini">
            Batas Bawah (Min)
          </label>
          <input type="text" inputmode="decimal" name="stok_minimum" id="tambah_stok_minimum" placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Harga Satuan (Rp) <span class="text-red-500">*</span>
          </label>
          <input type="text" inputmode="decimal" name="harga_per_satuan" id="tambah_harga_satuan" required placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
        </div>
      </div>

      <!-- Total Biaya Live Preview -->
      <div class="p-3.5 bg-emerald-50 border border-emerald-200 rounded-xl flex items-center justify-between text-sm">
        <span class="text-emerald-800 font-medium">Estimasi Total Biaya Pembelian:</span>
        <span id="tambah_preview_total" class="font-extrabold text-base text-emerald-700 font-mono">Rp 0</span>
      </div>

      <!-- Catatan Keterangan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Catatan / Keterangan (Opsional)
        </label>
        <textarea name="catatan" rows="2" placeholder="Nama toko, merk, atau instruksi penggunaan..."
          class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none transition"></textarea>
      </div>

      <!-- Modal Footer Action -->
      <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2">
        <button type="button" onclick="closeModalTambahBahanTambahan()" class="px-4 py-2.5 rounded-xl border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-100 transition cursor-pointer">
          Batal
        </button>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-xs hover:shadow transition flex items-center gap-1.5 cursor-pointer">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
          </svg>
          Simpan Bahan Tambahan
        </button>
      </div>
    </form>

  </div>
</div>


<!-- ============================================================== -->
<!-- MODAL 2: EDIT BAHAN TAMBAHAN                                   -->
<!-- ============================================================== -->
<div id="modalEditBahanTambahan" class="hidden fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
  <div class="bg-white rounded-2xl max-w-lg w-full shadow-2xl border border-gray-100 overflow-hidden my-8 animate-in fade-in zoom-in duration-200">

    <!-- Modal Header -->
    <div class="px-6 py-4 bg-amber-600 text-white flex items-center justify-between">
      <div class="flex items-center gap-2.5">
        <span class="p-2 bg-white/20 rounded-xl">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
          </svg>
        </span>
        <div>
          <h3 class="font-bold text-base">Edit Bahan Tambahan</h3>
          <p class="text-xs text-amber-100">Perbarui rincian harga, jumlah, atau nama bahan.</p>
        </div>
      </div>
      <button type="button" onclick="closeModalEditBahanTambahan()" class="text-white/70 hover:text-white p-1 hover:bg-white/10 rounded-lg transition cursor-pointer">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
        </svg>
      </button>
    </div>

    <!-- Modal Form -->
    <form action="index.php" method="POST" class="p-6 space-y-4">
      <input type="hidden" name="action" value="edit_bahan_tambahan">
      <input type="hidden" name="id" id="edit_id">

      <!-- Nama Bahan Tambahan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Nama Bahan <span class="text-red-500">*</span>
        </label>
        <input type="text" name="nama_bahan" id="edit_nama_bahan" list="listRekomendasiBahan" required
          class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
      </div>

      <!-- Satuan & Tanggal Beli -->
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Satuan <span class="text-red-500">*</span>
          </label>
          <input type="text" name="satuan" id="edit_satuan" list="listOpsiSatuan" required
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Tanggal Pembelian <span class="text-red-500">*</span>
          </label>
          <input type="date" name="tanggal_beli" id="edit_tanggal_beli" required
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
        </div>
      </div>

      <!-- Jumlah Berat, Batas Bawah & Harga Satuan -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Jumlah Qty <span class="text-red-500">*</span>
          </label>
          <input type="text" inputmode="decimal" name="jumlah_berat" id="edit_jumlah_berat" required placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5" title="Notifikasi peringatan akan muncul jika stok di bawah batas ini">
            Batas Bawah (Min)
          </label>
          <input type="text" inputmode="decimal" name="stok_minimum" id="edit_stok_minimum" placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Harga Satuan (Rp) <span class="text-red-500">*</span>
          </label>
          <input type="text" inputmode="decimal" name="harga_per_satuan" id="edit_harga_satuan" required placeholder="0" autocomplete="off"
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
        </div>
      </div>

      <!-- Total Biaya Live Preview -->
      <div class="p-3.5 bg-amber-50 border border-amber-200 rounded-xl flex items-center justify-between text-sm">
        <span class="text-amber-800 font-medium">Total Biaya Pembelian:</span>
        <span id="edit_preview_total" class="font-extrabold text-base text-amber-800 font-mono">Rp 0</span>
      </div>

      <!-- Catatan Keterangan -->
      <div>
        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
          Catatan / Keterangan (Opsional)
        </label>
        <textarea name="catatan" id="edit_catatan" rows="2"
          class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition"></textarea>
      </div>

      <!-- Modal Footer Action -->
      <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2">
        <button type="button" onclick="closeModalEditBahanTambahan()" class="px-4 py-2.5 rounded-xl border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-100 transition cursor-pointer">
          Batal
        </button>
        <button type="submit" class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold shadow-xs hover:shadow transition flex items-center gap-1.5 cursor-pointer">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
          </svg>
          Update Bahan Tambahan
        </button>
      </div>
    </form>

  </div>
</div>


<!-- Form Tersembunyi untuk Hapus Bahan Tambahan via POST -->
<form id="formHapusBahanTambahan" action="index.php" method="POST" class="hidden">
  <input type="hidden" name="action" value="hapus_bahan_tambahan">
  <input type="hidden" name="id" id="deleteBtId">
</form>


<script src="../assets/js/table-pagination.js"></script>

<script>
  // Inisialisasi Pagination & Masking Separator
  document.addEventListener("DOMContentLoaded", function() {
    // 1. Pagination Tabel Bahan Baku Utama
    initTablePagination({
      tableId: "materialTable",
      rowsPerPageId: "rowsPerPage",
      searchInputId: "searchInput",
      paginationId: "paginationControls",
      infoId: "totalRowsInfo"
    });

    // 2. Pagination Tabel Bahan Tambahan
    initTablePagination({
      tableId: "bahanTambahanTable",
      rowsPerPageId: "rowsPerPageTambahan",
      searchInputId: "searchInputTambahan",
      paginationId: "paginationControlsTambahan",
      infoId: "totalRowsInfoTambahan"
    });

    // 3. Pasang auto mask separator 3 digit pada input modal
    applyMaskToInput(document.getElementById('tambah_jumlah_berat'), hitungTotalTambah);
    applyMaskToInput(document.getElementById('tambah_stok_minimum'));
    applyMaskToInput(document.getElementById('tambah_harga_satuan'), hitungTotalTambah);
    applyMaskToInput(document.getElementById('edit_jumlah_berat'), hitungTotalEdit);
    applyMaskToInput(document.getElementById('edit_stok_minimum'));
    applyMaskToInput(document.getElementById('edit_harga_satuan'), hitungTotalEdit);
  });

  // Parse string angka berformat Indonesia (titik ribuan, koma desimal)
  function parseNum(val) {
    if (!val) return 0;
    let str = val.toString().trim();
    let clean = str.replace(/\./g, '').replace(',', '.');
    let num = parseFloat(clean);
    return isNaN(num) ? 0 : num;
  }

  // Format string input menjadi titik per 3 digit dengan koma pecahan
  function formatRibuanInput(val) {
    if (val === undefined || val === null) return '';
    let str = val.toString().trim();
    if (str === '') return '';

    let parts = str.split(',');
    let intPart = parts[0].replace(/\D/g, '');

    if (intPart === '' && parts.length > 1) {
      intPart = '0';
    } else if (intPart === '') {
      return '';
    }

    let formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    if (parts.length > 1) {
      let decPart = parts[1].replace(/\D/g, '').substring(0, 2);
      return formattedInt + ',' + decPart;
    }

    return formattedInt;
  }

  // Format angka mentah DB/JSON ke format input dengan separator 3 digit (tanpa ,00)
  function formatNumberForInput(num) {
    if (num === null || num === undefined || num === '') return '';
    let n = parseFloat(num);
    if (isNaN(n)) return '';
    if (n === 0) return '0';
    if (Math.floor(n) === n) {
      return Math.floor(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    }
    let fixed = n.toFixed(2);
    let parts = fixed.split('.');
    let intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    let decPart = parts[1].replace(/0+$/, '');
    return decPart ? (intPart + ',' + decPart) : intPart;
  }

  // Listener input masking dengan penyesuaian posisi kursor
  function applyMaskToInput(inputElement, onUpdateCallback) {
    if (!inputElement) return;

    inputElement.addEventListener('input', function() {
      const origVal = this.value;
      const selEnd = this.selectionEnd;
      const lenBefore = origVal.length;

      const formatted = formatRibuanInput(origVal);
      this.value = formatted;

      const lenAfter = formatted.length;
      const newPos = Math.max(0, selEnd + (lenAfter - lenBefore));
      this.setSelectionRange(newPos, newPos);

      if (typeof onUpdateCallback === 'function') {
        onUpdateCallback();
      }
    });
  }

  // Format ke Rupiah (tanpa ,00)
  function formatRupiah(num) {
    const val = Number(num || 0);
    if (Math.floor(val) === val) {
      return 'Rp ' + val.toLocaleString('id-ID', {
        maximumFractionDigits: 0
      });
    }
    return 'Rp ' + val.toLocaleString('id-ID', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2
    });
  }

  // Hitung Total Tambah
  function hitungTotalTambah() {
    const qty = parseNum(document.getElementById('tambah_jumlah_berat')?.value);
    const harga = parseNum(document.getElementById('tambah_harga_satuan')?.value);
    const total = qty * harga;
    const previewEl = document.getElementById('tambah_preview_total');
    if (previewEl) previewEl.innerText = formatRupiah(total);
  }

  // Hitung Total Edit
  function hitungTotalEdit() {
    const qty = parseNum(document.getElementById('edit_jumlah_berat')?.value);
    const harga = parseNum(document.getElementById('edit_harga_satuan')?.value);
    const total = qty * harga;
    const previewEl = document.getElementById('edit_preview_total');
    if (previewEl) previewEl.innerText = formatRupiah(total);
  }

  // Modal Tambah
  function openModalTambahBahanTambahan() {
    const qtyInput = document.getElementById('tambah_jumlah_berat');
    const minInput = document.getElementById('tambah_stok_minimum');
    const hargaInput = document.getElementById('tambah_harga_satuan');
    if (qtyInput) qtyInput.value = '';
    if (minInput) minInput.value = '';
    if (hargaInput) hargaInput.value = '';
    hitungTotalTambah();
    document.getElementById('modalTambahBahanTambahan').classList.remove('hidden');
  }

  function closeModalTambahBahanTambahan() {
    document.getElementById('modalTambahBahanTambahan').classList.add('hidden');
  }

  // Modal Edit
  function openModalEditBahanTambahan(data) {
    document.getElementById('edit_id').value = data.id || '';
    document.getElementById('edit_nama_bahan').value = data.nama_bahan || '';
    document.getElementById('edit_satuan').value = data.satuan || 'Kg';
    document.getElementById('edit_tanggal_beli').value = data.tanggal_beli || '';
    document.getElementById('edit_jumlah_berat').value = formatNumberForInput(data.jumlah_berat);
    document.getElementById('edit_stok_minimum').value = formatNumberForInput(data.stok_minimum || 0);
    document.getElementById('edit_harga_satuan').value = formatNumberForInput(data.harga_per_satuan);
    document.getElementById('edit_catatan').value = data.catatan || '';

    hitungTotalEdit();
    document.getElementById('modalEditBahanTambahan').classList.remove('hidden');
  }

  function closeModalEditBahanTambahan() {
    document.getElementById('modalEditBahanTambahan').classList.add('hidden');
  }

  // Konfirmasi Hapus Bahan Tambahan
  function confirmHapusBahanTambahan(id, nama) {
    if (typeof Swal !== 'undefined') {
      Swal.fire({
        title: 'Hapus Bahan Tambahan?',
        text: `Apakah Anda yakin ingin menghapus "${nama}"? Tindakan ini tidak dapat dibatalkan.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#6b7280',
        confirmButtonText: 'Ya, Hapus!',
        cancelButtonText: 'Batal'
      }).then((result) => {
        if (result.isConfirmed) {
          document.getElementById('deleteBtId').value = id;
          document.getElementById('formHapusBahanTambahan').submit();
        }
      });
    } else {
      if (confirm(`Apakah Anda yakin ingin menghapus "${nama}"?`)) {
        document.getElementById('deleteBtId').value = id;
        document.getElementById('formHapusBahanTambahan').submit();
      }
    }
  }

  // Tutup modal jika klik di luar box
  window.addEventListener('click', function(e) {
    const modalTambah = document.getElementById('modalTambahBahanTambahan');
    if (e.target === modalTambah) {
      closeModalTambahBahanTambahan();
    }
    const modalEdit = document.getElementById('modalEditBahanTambahan');
    if (e.target === modalEdit) {
      closeModalEditBahanTambahan();
    }
  });
</script>

<?php include "../partials/footer.php"; ?>