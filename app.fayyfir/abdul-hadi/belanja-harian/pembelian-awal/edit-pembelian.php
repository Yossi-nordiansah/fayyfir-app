<?php
require "../../config.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login");
  exit();
}

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// Ambil data pembelian lama
$stmt = $conn->prepare("SELECT * FROM bb_pembelian_awal WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$data_lama = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$data_lama) {
    die("Error: Data pembelian tidak ditemukan.");
}

// Ambil daftar bahan & supplier
$bahan_result = $conn->query("SELECT id, nama_bahan, satuan FROM bb_bahan_master WHERE deleted_at IS NULL ORDER BY nama_bahan ASC");
$supplier_result = $conn->query("SELECT id, nama_supplier FROM bb_supplier ORDER BY nama_supplier ASC");

$sumber_awal = $data_lama['sumber_bahan'] ?? 'supplier';

// --- Proses simpan data pembelian ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["id"])) {
  $id_post = intval($_POST["id"]);
  $tanggal_pembelian = $_POST["tanggal_pembelian"];
  $bahan_id = intval($_POST["bahan_id"]);
  $sumber_bahan = $_POST["sumber_bahan"] ?? 'supplier';

  $berat_raw = str_replace('.', '', $_POST["berat"] ?? '0');
  $berat_raw = str_replace(',', '.', $berat_raw);
  $berat = floatval($berat_raw);

  $harga_raw = str_replace('.', '', $_POST["harga_per_kg"] ?? '0');
  $harga_raw = str_replace(',', '.', $harga_raw);
  $harga_per_kg = floatval($harga_raw);

  $catatan = isset($_POST["catatan"]) ? trim($_POST["catatan"]) : '';

  $valid = $id_post && $bahan_id && $berat > 0 && $harga_per_kg > 0 && !empty($tanggal_pembelian);

  if ($sumber_bahan === 'supplier') {
    $supplier_id = intval($_POST["supplier_id"] ?? 0);
    $truk_no_plat = null;
    $truk_nama_supir = null;
    $truk_wilayah = null;
    $truk_tgl_datang = null;
    $valid = $valid && $supplier_id;
  } else {
    $supplier_id = null;
    $truk_no_plat = trim(strtoupper($_POST["truk_no_plat"] ?? ''));
    $truk_nama_supir = trim($_POST["truk_nama_supir"] ?? '');
    $truk_wilayah = trim($_POST["truk_wilayah"] ?? '');
    $truk_tgl_datang = !empty($_POST["truk_tanggal_kedatangan"]) ? $_POST["truk_tanggal_kedatangan"] : null;
    $valid = $valid && !empty($truk_no_plat) && !empty($truk_nama_supir) && !empty($truk_wilayah);
  }

  if ($valid) {
    $total_modal = $berat * $harga_per_kg;
    $status_pembayaran_baru = $data_lama['status_pembayaran'] ?? 'belum_dibayar';
    $nominal_bayar = (float)($data_lama['nominal_bayar'] ?? 0);

    // Jika total meningkat dan sebelumnya lunas, turunkan status ke belum_lunas
    if ($total_modal > $nominal_bayar && $status_pembayaran_baru === 'lunas') {
        $status_pembayaran_baru = 'belum_lunas';
    }

    $stmt = $conn->prepare("
      UPDATE bb_pembelian_awal 
      SET tanggal_pembelian = ?, id_bahan = ?, id_supplier = ?, sumber_bahan = ?,
          truk_no_plat = ?, truk_nama_supir = ?, truk_wilayah = ?, truk_tanggal_kedatangan = ?,
          berat_awal = ?, harga_per_kg = ?, total_modal = ?, catatan = ?, status_pembayaran = ?
      WHERE id = ?
    ");
    $stmt->bind_param(
      "siisssssdddssi",
      $tanggal_pembelian, $bahan_id, $supplier_id, $sumber_bahan,
      $truk_no_plat, $truk_nama_supir, $truk_wilayah, $truk_tgl_datang,
      $berat, $harga_per_kg, $total_modal, $catatan, $status_pembayaran_baru,
      $id_post
    );
    if ($stmt->execute()) {
      // 1. Sinkronkan berat masuk & keluar pada intake awal (tahap_ke = 0) di bb_proses_detail untuk batch produksi berjalan
      $stmtUpdPd = $conn->prepare("
          UPDATE bb_proses_detail 
          SET berat_masuk = ?, berat_keluar = ? 
          WHERE id_pembelian = ? AND tahap_ke = 0 AND status_batch = 'berjalan'
      ");
      if ($stmtUpdPd) {
          $stmtUpdPd->bind_param("ddi", $berat, $berat, $id_post);
          $stmtUpdPd->execute();
          $stmtUpdPd->close();
      }

      // 2. Sinkronkan berat masuk pada bb_penampungan_detail jika pembelian terdaftar dalam wadah penampungan
      $stmtUpdPnd = $conn->prepare("
          UPDATE bb_penampungan_detail 
          SET berat_masuk = ? 
          WHERE id_pembelian = ?
      ");
      if ($stmtUpdPnd) {
          $stmtUpdPnd->bind_param("di", $berat, $id_post);
          $stmtUpdPnd->execute();
          $stmtUpdPnd->close();
      }

      // 3. Sinkronkan ulang WAC & hpp_temporary (Harga Acuan di Kelola Produksi Harian) untuk batch produksi berjalan yang terikat dengan pembelian ini
      $resBatches = $conn->query("
          SELECT DISTINCT pd.kode_produksi
          FROM bb_proses_detail pd
          WHERE (pd.id_pembelian = $id_post 
                 OR pd.id_penampungan IN (SELECT id_penampungan FROM bb_penampungan_detail WHERE id_pembelian = $id_post))
            AND pd.status_batch = 'berjalan'
      ");
      if ($resBatches) {
          while ($rB = $resBatches->fetch_assoc()) {
              $kp = $rB['kode_produksi'];
              if (!empty($kp)) {
                  $stmtReWac = $conn->prepare("
                      SELECT 
                          SUM(pd.berat_masuk * COALESCE(c.selling_price, pa.harga_per_kg, 0)) / NULLIF(SUM(pd.berat_masuk), 0) as new_wac
                      FROM bb_proses_detail pd
                      JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                      LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
                      WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
                  ");
                  $stmtReWac->bind_param("s", $kp);
                  $stmtReWac->execute();
                  $rW = $stmtReWac->get_result()->fetch_assoc();
                  $stmtReWac->close();
                  if ($rW && (float)$rW['new_wac'] > 0) {
                      $newWac = round((float)$rW['new_wac'], 2);
                      $stmtUpdHpp = $conn->prepare("UPDATE bb_proses_detail SET hpp_temporary = ? WHERE kode_produksi = ? AND status_batch = 'berjalan'");
                      $stmtUpdHpp->bind_param("ds", $newWac, $kp);
                      $stmtUpdHpp->execute();
                      $stmtUpdHpp->close();
                  }
              }
          }
      }

      echo "<script>
        alert('✅ Data berhasil diperbarui!');
        window.location.href='index.php';
      </script>";
      exit();
    } else {
      $error = 'Gagal memperbarui data: ' . $conn->error;
    }
    $stmt->close();
  } else {
    $error = "Pastikan semua data terisi dengan benar!";
  }
}

$activeMenu = "purchases";
$activeModule = "Edit Load Bahan";

include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">
  
  <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-4 px-6 sm:px-8">
    <button onclick="window.history.back()" class="inline-flex items-center text-gray-600 hover:text-gray-800 text-sm transition">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
      </svg>
      Kembali
    </button>
    <h2 class="text-2xl font-semibold text-gray-800 mt-4 sm:mt-0">Edit Pembelian Bahan</h2>
  </div>
    
  <div class="max-w-4xl mx-auto bg-white rounded-2xl shadow-md border border-gray-100 p-6 sm:p-8">

    <?php if (!empty($error)): ?>
      <div class="mb-6 p-4 rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm">
        <strong>❌ <?= htmlspecialchars($error) ?></strong>
      </div>
    <?php endif; ?>

    <form method="POST" id="formPembelian" class="space-y-6">
      <input type="hidden" name="id" value="<?= $id ?>">

      <!-- Row 1: Kode Batch & Tanggal -->
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Kode Batch</label>
          <input type="text" readonly value="<?= htmlspecialchars($data_lama['kode_batch']) ?>"
            class="w-full border border-gray-300 rounded-xl px-4 py-2.5 bg-gray-50 text-gray-700 font-mono">
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Tanggal Pembelian</label>
          <input type="date" name="tanggal_pembelian" required
            value="<?= htmlspecialchars($data_lama['tanggal_pembelian']) ?>"
            class="w-full border border-gray-300 rounded-xl px-4 py-2.5">
        </div>
      </div>

      <!-- Row 2: Bahan, Berat & Harga -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-6">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Pilih Bahan</label>
          <select name="bahan_id" id="bahan_id" required
            class="w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm">
            <option value="">--Pilih Bahan--</option>
            <?php 
            mysqli_data_seek($bahan_result, 0);
            while ($row = $bahan_result->fetch_assoc()): 
            ?>
              <option value="<?= $row['id'] ?>" data-satuan="<?= htmlspecialchars($row['satuan']) ?>" <?= $row['id'] == $data_lama['id_bahan'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($row['nama_bahan']) ?>
              </option>
            <?php endwhile; ?>
          </select>
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Berat (<span class="unit-label">Kg</span>)</label>
          <input type="text" name="berat" id="berat" required
            value="<?= number_format((float)$data_lama['berat_awal'], 0, ',', '.') ?>"
            class="format-number w-full border border-gray-300 rounded-xl px-4 py-2.5" placeholder="0">
        </div>

        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">Harga Beli (Rp/<span class="unit-label">Kg</span>)</label>
          <input type="text" name="harga_per_kg" id="harga_per_kg" required
            value="<?= number_format((float)$data_lama['harga_per_kg'], 0, ',', '.') ?>"
            class="format-number w-full border border-gray-300 rounded-xl px-4 py-2.5" placeholder="0">
        </div>
      </div>

      <!-- Total Harga -->
      <div class="max-w-xs">
        <label class="block text-sm font-medium text-gray-700 mb-1">Total Harga (Rp)</label>
        <input type="text" id="total_harga_display" readonly
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5 bg-gray-50 font-bold text-gray-800" placeholder="0">
      </div>

      <!-- ===== SUMBER BAHAN (Radio Button) ===== -->
      <div class="p-5 bg-indigo-50 rounded-2xl border border-indigo-100 space-y-4">
        <label class="block text-sm font-bold text-indigo-800 uppercase tracking-wider">Sumber Bahan</label>
        <div class="flex flex-wrap gap-6">
          <label class="flex items-center gap-2 cursor-pointer group">
            <input type="radio" name="sumber_bahan" value="supplier" id="rb_supplier" <?= $sumber_awal !== 'truk' ? 'checked' : '' ?>
              class="w-4 h-4 text-indigo-600 border-gray-300 focus:ring-indigo-500">
            <span class="text-sm font-medium text-gray-700 group-hover:text-indigo-600 transition">🏪 Supplier</span>
          </label>
          <label class="flex items-center gap-2 cursor-pointer group">
            <input type="radio" name="sumber_bahan" value="truk" id="rb_truk" <?= $sumber_awal === 'truk' ? 'checked' : '' ?>
              class="w-4 h-4 text-indigo-600 border-gray-300 focus:ring-indigo-500">
            <span class="text-sm font-medium text-gray-700 group-hover:text-indigo-600 transition">🚛 Truk</span>
          </label>
        </div>

        <!-- Panel Supplier -->
        <div id="panel_supplier" class="<?= $sumber_awal === 'truk' ? 'hidden' : '' ?> transition-all duration-300">
          <label class="block text-sm font-medium text-gray-700 mb-1">Pilih Supplier <span class="text-red-500">*</span></label>
          <select name="supplier_id" id="supplier_id"
            class="w-full border border-gray-300 rounded-xl px-3 py-2.5 text-sm max-w-sm">
            <option value="">--Pilih Supplier--</option>
            <?php 
            mysqli_data_seek($supplier_result, 0);
            while ($row = $supplier_result->fetch_assoc()): 
            ?>  
              <option value="<?= $row['id'] ?>" <?= $row['id'] == $data_lama['id_supplier'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($row['nama_supplier']); ?>
              </option>
            <?php endwhile; ?>
          </select>
        </div>

        <!-- Panel Truk -->
        <div id="panel_truk" class="<?= $sumber_awal !== 'truk' ? 'hidden' : '' ?> space-y-4">
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase mb-1">No. Plat Truk <span class="text-red-500">*</span></label>
              <input type="text" name="truk_no_plat" id="truk_no_plat" placeholder="Contoh: B 9123 XYZ"
                value="<?= htmlspecialchars($data_lama['truk_no_plat'] ?? '') ?>"
                class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm uppercase font-semibold focus:ring-2 focus:ring-indigo-500 outline-none">
            </div>
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nama Supir <span class="text-red-500">*</span></label>
              <input type="text" name="truk_nama_supir" id="truk_nama_supir" placeholder="Contoh: Budi Santoso"
                value="<?= htmlspecialchars($data_lama['truk_nama_supir'] ?? '') ?>"
                class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
            </div>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Wilayah Asal <span class="text-red-500">*</span></label>
              <input type="text" name="truk_wilayah" id="truk_wilayah" placeholder="Contoh: Lampung / Palembang"
                value="<?= htmlspecialchars($data_lama['truk_wilayah'] ?? '') ?>"
                class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
            </div>
            <div>
              <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Tanggal Kedatangan</label>
              <input type="date" name="truk_tanggal_kedatangan" id="truk_tanggal_kedatangan"
                value="<?= htmlspecialchars($data_lama['truk_tanggal_kedatangan'] ?? date('Y-m-d')) ?>"
                class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
            </div>
          </div>
        </div>
      </div>

      <!-- Catatan -->
      <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Catatan (Opsional)</label>
        <textarea name="catatan" rows="3"
          class="w-full border border-gray-300 rounded-xl px-4 py-2.5"><?= htmlspecialchars($data_lama['catatan'] ?? '') ?></textarea>
      </div>

      <!-- Tombol Aksi -->  
      <div class="flex flex-col sm:flex-row justify-between gap-3">  
        <button type="submit"  
          class="inline-flex justify-center items-center gap-2 px-6 py-2.5 rounded-xl text-white bg-emerald-600 hover:bg-emerald-700 focus:ring-4 focus:ring-emerald-200 font-medium transition">  
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none"  
            viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">  
            <path stroke-linecap="round" stroke-linejoin="round"  
              d="M5 13l4 4L19 7" />  
          </svg>  
          Perbarui Data  
        </button>  
          
        <a href="index.php"
          class="inline-flex justify-center items-center gap-2 px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 bg-white hover:bg-gray-100 font-medium transition">  
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24"  
            stroke-width="2" stroke="currentColor">  
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />  
          </svg>  
          Batal  
        </a>  
      </div>
    </form>
  </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const bahanSelect    = document.getElementById('bahan_id');
  const beratInput     = document.getElementById('berat');
  const hargaInput     = document.getElementById('harga_per_kg');
  const totalDisplay   = document.getElementById('total_harga_display');
  const sumberRadios   = document.querySelectorAll('input[name="sumber_bahan"]');
  const panelSupplier  = document.getElementById('panel_supplier');
  const panelTruk      = document.getElementById('panel_truk');
  const supplierSelect = document.getElementById('supplier_id');
  const trukNoPlat     = document.getElementById('truk_no_plat');
  const trukNamaSupir  = document.getElementById('truk_nama_supir');
  const trukWilayah    = document.getElementById('truk_wilayah');

  // ---- Toggle Sumber Bahan ----
  function toggleSumberBahan() {
    const activeRadio = document.querySelector('input[name="sumber_bahan"]:checked');
    const val = activeRadio ? activeRadio.value : 'supplier';
    if (val === 'supplier') {
      panelSupplier.classList.remove('hidden');
      panelTruk.classList.add('hidden');
      supplierSelect.required = true;
      trukNoPlat.required     = false;
      trukNamaSupir.required  = false;
      trukWilayah.required    = false;
    } else {
      panelSupplier.classList.add('hidden');
      panelTruk.classList.remove('hidden');
      supplierSelect.required = false;
      trukNoPlat.required     = true;
      trukNamaSupir.required  = true;
      trukWilayah.required    = true;
    }
  }

  sumberRadios.forEach(r => r.addEventListener('change', toggleSumberBahan));
  toggleSumberBahan();

  // ---- Format Angka ----
  function formatNumber(num) {
    return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
  }

  function unformatNumber(str) {
    return str.toString().replace(/\./g, "").replace(/,/g, ".");
  }

  function calculateTotal() {
    const berat = parseFloat(unformatNumber(beratInput.value)) || 0;
    const harga = parseFloat(unformatNumber(hargaInput.value)) || 0;
    const total = berat * harga;
    totalDisplay.value = formatNumber(Math.floor(total));
    return total;
  }

  document.addEventListener('input', function(e) {
    if (e.target.classList.contains('format-number')) {
      let val = unformatNumber(e.target.value);
      if (!isNaN(val) && val !== "") {
        e.target.value = formatNumber(val);
      }
      if (e.target === beratInput || e.target === hargaInput) {
        calculateTotal();
      }
    }
  });

  // ---- Unit Label ----
  function updateUnit() {
    const selectedOption = bahanSelect.options[bahanSelect.selectedIndex];
    const unit = selectedOption ? (selectedOption.getAttribute('data-satuan') || 'Kg') : 'Kg';
    document.querySelectorAll('.unit-label').forEach(el => {
      el.textContent = unit;
    });
  }

  bahanSelect.addEventListener('change', updateUnit);

  // Initialize
  updateUnit();
  calculateTotal();
});
</script>

<?php include "../partials/footer.php"; ?>
