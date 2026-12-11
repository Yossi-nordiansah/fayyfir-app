<?php
session_start();
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login.php");
    exit();
}

$id = (int)($_GET["id"] ?? $_POST["id"] ?? 0);
if ($id <= 0) {
    header("Location: index.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $id_bahan    = (int)($_POST["id_bahan"] ?? 0);
    $nama_produk = trim($_POST["nama_produk"] ?? "");
    $keterangan  = trim($_POST["keterangan"] ?? "");

    if (empty($nama_produk) || $id_bahan <= 0) {
        $_SESSION["error"] = "Bahan asal dan nama produk wajib diisi!";
    } else {
        // Ambil satuan otomatis dari bahan master yang dipilih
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
            header("Location: index.php");
            exit();
        } else {
            $_SESSION["error"] = "Gagal memperbarui data: " . $conn->error;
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

// Ambil data yang diedit
$stmt = $conn->prepare("SELECT * FROM bb_hasil_produksi WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$data = $stmt->get_result()->fetch_assoc();
if (!$data) {
    $_SESSION["error"] = "Data tidak ditemukan!";
    header("Location: index.php");
    exit();
}

$pageTitle = "Edit Hasil Produksi - Fayyfir Belanja Harian";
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
        <h1 class="text-2xl font-bold text-gray-800">Edit Hasil Produksi</h1>
        <p class="text-xs text-gray-500 mt-1">Perbarui data produk akhir / hasil produksi</p>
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
      <form method="POST" action="edit.php?id=<?= $id ?>" class="space-y-4">
        <input type="hidden" name="id" value="<?= $id ?>">

        <!-- Pilihan Bahan Baku Asal -->
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Bahan Asal <span class="text-red-500">*</span>
          </label>
          <select name="id_bahan" required
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition bg-white">
            <option value="">-- Pilih Bahan Asal --</option>
            <?php foreach ($bahanList as $b): ?>
              <option value="<?= $b['id'] ?>" <?= ((int)($data['id_bahan'] ?? 0) === (int)$b['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($b['nama_bahan']) ?> (Satuan: <?= htmlspecialchars($b['satuan']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
          <p class="text-[11px] text-gray-400 mt-1">Satuan produk otomatis mengikuti satuan bahan yang dipilih.</p>
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Nama Jenis Produk <span class="text-red-500">*</span>
          </label>
          <input type="text" name="nama_produk" value="<?= htmlspecialchars($data['nama_produk']) ?>" required placeholder="Nama produk..."
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-yellow-400 focus:outline-none transition">
        </div>

        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            Keterangan
          </label>
          <textarea name="keterangan" rows="3" placeholder="Catatan spesifikasi..."
            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-yellow-400 focus:outline-none transition"><?= htmlspecialchars($data['keterangan'] ?? '') ?></textarea>
        </div>

        <div class="pt-4 border-t border-gray-100 flex justify-end gap-2.5">
          <a href="index.php" class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold text-xs rounded-xl transition">
            Batal
          </a>
          <button type="submit" class="px-6 py-2.5 bg-yellow-500 hover:bg-yellow-600 text-white font-bold text-xs rounded-xl shadow-sm transition">
            Simpan Perubahan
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
