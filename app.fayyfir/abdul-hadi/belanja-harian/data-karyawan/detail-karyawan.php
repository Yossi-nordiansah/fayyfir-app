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

$id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;
if ($id <= 0) {
  header("Location: index.php");
  exit();
}

// Ambil data karyawan dengan join divisi dan bahan master
$sql = "SELECT 
            k.*, 
            d.nama_divisi, 
            b.nama_bahan, 
            b.satuan 
        FROM bb_karyawan k 
        LEFT JOIN bb_production_division d ON k.id_divisi = d.id 
        LEFT JOIN bb_bahan_master b ON k.id_bahan = b.id 
        WHERE k.id = ? AND k.deleted_at IS NULL 
        LIMIT 1";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();
$karyawan = $result->fetch_assoc();
$stmt->close();

if (!$karyawan) {
  $_SESSION['error'] = "Data karyawan tidak ditemukan.";
  header("Location: index.php");
  exit();
}

// Format nomor WhatsApp untuk URL
$cleanWa = preg_replace('/[^0-9]/', '', $karyawan['no_wa'] ?? '');
if (substr($cleanWa, 0, 1) === '0') {
  $cleanWa = '62' . substr($cleanWa, 1);
}

$activeMenu = "karyawan";
$activeModule = "Detail Karyawan";
$pageTitle = "Detail Karyawan - " . htmlspecialchars($karyawan['nama']);
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">

  <!-- Header Navigasi -->
  <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-6 gap-3 max-w-8xl mx-auto">
    <a href="index.php"
      class="inline-flex items-center gap-2 text-gray-600 hover:text-gray-900 transition text-sm font-semibold">
      <span class="material-symbols-outlined text-lg">arrow_back</span>
      <span>Kembali ke Data Karyawan</span>
    </a>

    <h1 class="text-2xl font-bold text-gray-900 tracking-tight">
      Detail Karyawan
    </h1>
  </div>

  <!-- Kartu Detail Utama -->
  <div class="max-w-8xl mx-auto bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">

    <!-- Header Banner Profil Karyawan -->
    <div class="p-6 sm:p-8 bg-gradient-to-r from-gray-900 via-gray-800 to-gray-900 text-white flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
      <div class="flex items-center gap-4">
        <!-- Foto / Avatar Inisial -->
        <div class="w-16 h-16 rounded-2xl bg-yellow-400 text-gray-900 flex items-center justify-center font-bold text-2xl shadow-md shrink-0">
          <?= strtoupper(substr($karyawan['nama'], 0, 1)) ?>
        </div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h2 class="text-2xl font-bold text-white"><?= htmlspecialchars($karyawan['nama']) ?></h2>
            <?php if ($karyawan['status'] === 'aktif'): ?>
              <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-green-500/20 text-green-300 border border-green-500/30">
                <span class="w-1.5 h-1.5 rounded-full bg-green-400"></span> Aktif
              </span>
            <?php else: ?>
              <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-gray-600 text-gray-300 border border-gray-500">
                <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span> Non Aktif
              </span>
            <?php endif; ?>
          </div>
          <p class="text-sm text-gray-300 mt-1 flex items-center gap-2">
            <span>Divisi: <b class="text-yellow-400"><?= htmlspecialchars($karyawan['nama_divisi'] ?? 'Belum ditentukan') ?></b></span>
            <span>•</span>
            <span>Basic: <b class="capitalize text-white"><?= htmlspecialchars($karyawan['basic']) ?></b></span>
          </p>
        </div>
      </div>

      <?php if (!empty($cleanWa)): ?>
        <a href="https://wa.me/<?= $cleanWa ?>" target="_blank"
          class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-sm font-semibold transition shadow-sm">
          <span class="material-symbols-outlined text-base">chat</span>
          Hubungi WhatsApp
        </a>
      <?php endif; ?>
    </div>

    <!-- Konten Informasi Lengkap -->
    <div class="p-6 sm:p-8 space-y-8">

      <!-- Grid Data Karyawan -->
      <div>
        <h3 class="text-sm font-bold uppercase tracking-wider text-gray-400 mb-4 flex items-center gap-2">
          <span class="material-symbols-outlined text-base text-yellow-600">badge</span>
          Informasi Karyawan
        </h3>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-y-5 gap-x-8 text-sm">
          <!-- Nama -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Nama Lengkap</dt>
            <dd class="text-base font-semibold text-gray-900 mt-0.5"><?= htmlspecialchars($karyawan['nama']) ?></dd>
          </div>

          <!-- No WA -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Nomor WhatsApp</dt>
            <dd class="text-base font-semibold text-gray-900 mt-0.5">
              <?php if (!empty($karyawan['no_wa'])): ?>
                <?= htmlspecialchars($karyawan['no_wa']) ?>
              <?php else: ?>
                <span class="text-gray-400 italic font-normal">Tidak ada nomor</span>
              <?php endif; ?>
            </dd>
          </div>

          <!-- Basic -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Sistem Basic</dt>
            <dd class="mt-1">
              <?php if ($karyawan['basic'] === 'harian'): ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-blue-100 text-blue-800">
                  <span class="w-2 h-2 rounded-full bg-blue-600"></span> Harian
                </span>
              <?php else: ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-amber-100 text-amber-800">
                  <span class="w-2 h-2 rounded-full bg-amber-600"></span> Borongan
                </span>
              <?php endif; ?>
            </dd>
          </div>

          <!-- Gaji -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Jumlah Gaji Pokok</dt>
            <dd class="text-base font-bold text-gray-900 mt-0.5">
              <?php if ($karyawan['basic'] === 'harian' && (float)$karyawan['gaji'] > 0): ?>
                <span class="text-emerald-700">Rp <?= number_format($karyawan['gaji'], 0, ',', '.') ?></span>
                <span class="text-xs font-normal text-gray-400">/ hari</span>
              <?php else: ?>
                <span class="text-gray-400 italic font-normal">Tidak ada (Borongan)</span>
              <?php endif; ?>
            </dd>
          </div>

          <!-- Biaya Lembur -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Biaya Lembur Per Jam</dt>
            <dd class="text-base font-bold text-gray-900 mt-0.5">
              <?php if ($karyawan['basic'] === 'borongan'): ?>
                <span class="text-gray-400 italic font-normal">Tidak ada (Khusus Harian)</span>
              <?php elseif ((float)($karyawan['biaya_lembur'] ?? 0) > 0): ?>
                <span class="text-indigo-700">Rp <?= number_format($karyawan['biaya_lembur'], 0, ',', '.') ?></span>
                <span class="text-xs font-normal text-gray-400">/ jam</span>
              <?php else: ?>
                <span class="text-gray-400 italic font-normal">Rp 0 / jam (Belum diset)</span>
              <?php endif; ?>
            </dd>
          </div>

          <!-- Divisi -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Divisi Produksi</dt>
            <dd class="text-base font-semibold text-gray-900 mt-0.5">
              <?= htmlspecialchars($karyawan['nama_divisi'] ?? '-') ?>
            </dd>
          </div>

          <!-- Produk / Bahan -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Produk (Bahan Penugasan)</dt>
            <dd class="text-base font-semibold text-gray-900 mt-0.5">
              <?php if (!empty($karyawan['nama_bahan'])): ?>
                <?= htmlspecialchars($karyawan['nama_bahan']) ?><?= !empty($karyawan['satuan']) ? ' (' . htmlspecialchars($karyawan['satuan']) . ')' : '' ?>
              <?php else: ?>
                <span class="text-gray-400 italic font-normal">-</span>
              <?php endif; ?>
            </dd>
          </div>

          <!-- Tanggal Dibuat -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Tanggal Terdaftar</dt>
            <dd class="text-sm font-semibold text-gray-800 mt-0.5">
              <?= date("d F Y, H:i", strtotime($karyawan['created_at'])) ?> WIB
            </dd>
          </div>

          <!-- Terakhir Diperbarui -->
          <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-100">
            <dt class="text-xs font-medium text-gray-500">Terakhir Diperbarui</dt>
            <dd class="text-sm font-semibold text-gray-800 mt-0.5">
              <?= !empty($karyawan['updated_at']) ? date("d F Y, H:i", strtotime($karyawan['updated_at'])) . ' WIB' : '-' ?>
            </dd>
          </div>
        </div>
      </div>

      <!-- Bagian Foto KTP -->
      <div class="pt-4 border-t border-gray-100">
        <h3 class="text-sm font-bold uppercase tracking-wider text-gray-400 mb-3 flex items-center gap-2">
          <span class="material-symbols-outlined text-base text-yellow-600">contact_emergency</span>
          Foto Dokumen KTP
        </h3>

        <?php if (!empty($karyawan['foto_ktp']) && file_exists(__DIR__ . '/uploads/' . $karyawan['foto_ktp'])): ?>
          <div class="bg-gray-50 rounded-2xl p-4 border border-gray-200 flex flex-col sm:flex-row items-center gap-6">
            <div class="relative group cursor-pointer max-w-sm rounded-xl overflow-hidden border border-gray-300 shadow-sm">
              <img src="uploads/<?= htmlspecialchars($karyawan['foto_ktp']) ?>"
                alt="KTP <?= htmlspecialchars($karyawan['nama']) ?>"
                class="w-full max-h-56 object-cover group-hover:scale-105 transition duration-300">
            </div>
            <div class="space-y-2 text-center sm:text-left">
              <p class="font-semibold text-gray-800 text-sm">File: <?= htmlspecialchars($karyawan['foto_ktp']) ?></p>
              <p class="text-xs text-gray-500">Tersimpan di direktori uploads data karyawan.</p>
              <div class="pt-2">
                <a href="uploads/<?= htmlspecialchars($karyawan['foto_ktp']) ?>" target="_blank"
                  class="inline-flex items-center gap-1.5 px-4 py-2 bg-gray-800 hover:bg-gray-900 text-white rounded-lg text-xs font-semibold transition">
                  <span class="material-symbols-outlined text-sm">open_in_new</span>
                  Buka Ukuran Asli
                </a>
              </div>
            </div>
          </div>
        <?php else: ?>
          <div class="bg-gray-50 rounded-xl p-8 border border-dashed border-gray-300 text-center">
            <span class="material-symbols-outlined text-4xl text-gray-300 mb-2">no_photography</span>
            <p class="text-sm font-medium text-gray-500">Belum ada foto KTP yang diunggah untuk karyawan ini.</p>
          </div>
        <?php endif; ?>
      </div>

      <!-- Tombol Aksi di Bawah -->
      <div class="pt-6 border-t border-gray-100 flex flex-col sm:flex-row justify-between items-center gap-3">
        <a href="index.php"
          class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-100 font-semibold text-sm transition">
          <span class="material-symbols-outlined text-base">arrow_back</span>
          Kembali
        </a>

        <div class="flex items-center gap-3 w-full sm:w-auto justify-end">
          <button type="button" id="btnHapusDetail"
            class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold text-sm transition shadow-sm">
            <span class="material-symbols-outlined text-base">delete</span>
            Hapus Karyawan
          </button>
        </div>
      </div>

    </div>
  </div>

</main>

<script>
  document.addEventListener("DOMContentLoaded", function() {
    const btnHapus = document.getElementById("btnHapusDetail");
    if (btnHapus) {
      btnHapus.addEventListener("click", function() {
        if (confirm("Apakah Anda yakin ingin menghapus data karyawan <?= addslashes($karyawan['nama']) ?>?")) {
          const fd = new FormData();
          fd.append("id", "<?= $karyawan['id'] ?>");
          fd.append("is_ajax", "1");

          fetch("hapus-karyawan.php", {
              method: "POST",
              body: fd
            })
            .then(r => r.json())
            .then(res => {
              if (res.success) {
                alert(res.message);
                window.location.href = "index.php";
              } else {
                alert(res.message || "Gagal menghapus karyawan.");
              }
            })
            .catch(() => alert("Terjadi kesalahan koneksi."));
        }
      });
    }
  });
</script>

<?php include "../partials/footer.php"; ?>