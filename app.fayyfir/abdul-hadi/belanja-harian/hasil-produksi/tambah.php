<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $id_bahan    = (int)($_POST["id_bahan"] ?? 0);
    $nama_produk = trim($_POST["nama_produk"] ?? "");
    $keterangan  = trim($_POST["keterangan"] ?? "");

    if ($id_bahan <= 0 || empty($nama_produk)) {
        $_SESSION["error"] = "Bahan asal dan nama produk wajib diisi!";
    } else {
        // Ambil satuan otomatis dari bahan master
        $stmtBhn = $conn->prepare("SELECT satuan FROM bb_bahan_master WHERE id = ? LIMIT 1");
        $stmtBhn->bind_param("i", $id_bahan);
        $stmtBhn->execute();
        $rBhn = $stmtBhn->get_result()->fetch_assoc();
        $stmtBhn->close();

        $satuan = $rBhn['satuan'] ?? 'Kg';
        $jumlah = 0.00; // Jumlah awal 0, diisi melalui proses produksi

        $stmt = $conn->prepare("INSERT INTO bb_hasil_produksi (id_bahan, nama_produk, jumlah, satuan, keterangan) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("isdss", $id_bahan, $nama_produk, $jumlah, $satuan, $keterangan);
        if ($stmt->execute()) {
            $_SESSION["success"] = "Data hasil produksi \"" . htmlspecialchars($nama_produk) . "\" berhasil ditambahkan.";
            header("Location: index.php");
            exit();
        } else {
            $_SESSION["error"] = "Gagal menambahkan data: " . $conn->error;
        }
        $stmt->close();
    }
}

// Ambil data master bahan untuk dropdown
$resBahan = $conn->query("SELECT id, nama_bahan, satuan FROM bb_bahan_master ORDER BY nama_bahan ASC");
$bahanList = [];
if ($resBahan) {
    while ($bRow = $resBahan->fetch_assoc()) {
        $bahanList[] = $bRow;
    }
}

$pageTitle = "Tambah Hasil Produksi - Fayyfir Belanja Harian";
$activeMenu = "hasil-produksi";
$activeModule = "Hasil Produksi";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <div class="max-w-2xl mx-auto">
    <div class="mb-6 flex items-center justify-between">
      <div>
        <h1 class="text-2xl font-bold text-gray-800">Tambah Hasil Produksi</h1>
        <p class="text-xs text-gray-500 mt-1">Tambahkan data barang jadi / produk akhir</p>
      </div>
      <a href="index.php" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-700 text-xs font-semibold rounded-xl transition inline-flex items-center gap-1.5">
        &larr; Kembali
      </a>
    </div>

    <?php if (isset($_SESSION["error"])): ?>
      <div class="mb-4 p-4 rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm">
        <?= $_SESSION["error"]; unset($_SESSION["error"]); ?>
      </div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl shadow-xs border border-gray-200 p-6">
      <form method="POST" action="tambah.php" class="space-y-4">
        <!-- Pilihan Bahan Baku Asal -->
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Bahan Asal <span class="text-red-500">*</span>
          </label>
          <select name="id_bahan" required
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition bg-white">
            <option value="">-- Pilih Bahan Asal --</option>
            <?php foreach ($bahanList as $b): ?>
              <option value="<?= $b['id'] ?>">
                <?= htmlspecialchars($b['nama_bahan']) ?> (Satuan: <?= htmlspecialchars($b['satuan']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
          <p class="text-[11px] text-gray-400 mt-1">Pilih bahan mentah asal. Satuan produk otomatis mengikuti satuan bahan ini.</p>
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Nama Jenis Produk <span class="text-red-500">*</span>
          </label>
          <input type="text" name="nama_produk" required placeholder="Contoh: Briket Hexagonal Premium, Arang Ayak..."
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
        </div>

        <div class="p-3.5 bg-amber-50/80 rounded-xl border border-amber-200/70 flex items-start gap-2.5 text-xs text-amber-900">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
          <div>
            <span class="font-bold">Info Stok Awal:</span> Jumlah/kuantitas stok awal dimulai dari 0 dan akan terisi secara otomatis melalui pencatatan hasil produksi harian di menu <strong>Proses Produksi</strong>.
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Keterangan
          </label>
          <textarea name="keterangan" rows="3" placeholder="Catatan spesifikasi atau keterangan produk (opsional)..."
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition"></textarea>
        </div>

        <div class="pt-4 border-t border-gray-100 flex justify-end gap-2.5">
          <a href="index.php" class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold text-xs rounded-xl transition">
            Batal
          </a>
          <button type="submit" class="px-6 py-2.5 bg-yellow-500 hover:bg-yellow-600 text-white font-bold text-xs rounded-xl shadow-sm transition">
            Simpan Hasil Produksi
          </button>
        </div>
      </form>
    </div>
  </div>
</main>

<datalist id="satuanList">
  <option value="Kg">
  <option value="Karung">
  <option value="Sak">
  <option value="Box">
  <option value="Pcs">
  <option value="Ton">
  <option value="Gram">
  <option value="Liter">
</datalist>

<?php include "../partials/footer.php"; ?>
