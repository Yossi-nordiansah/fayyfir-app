<?php
session_start();
require "../../config.php";
require_once __DIR__ . "/_buyer_form_helper.php";
$conn = $conn2; // gunakan DB yossinor_ahadi

if (!isset($_SESSION["user_id"])) {
  header("Location: ../../login.php");
  exit();
}

$values = buyer_default_values();
$errors = [];
$success = "";

// Proses submit form
if ($_SERVER["REQUEST_METHOD"] === "POST") {
  $parsed = buyer_extract_and_validate($_POST);
  $values = $parsed["data"];
  $errors = $parsed["errors"];

  if (empty($errors)) {
    $stmt = $conn->prepare("
      INSERT INTO bb_buyer (
        jenis_buyer, nama_buyer, pic_name, kontak, email, alamat,
        kota_provinsi, negara, pelabuhan_tujuan, notifier, tax_id,
        mata_uang, incoterm, catatan, created_at
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $stmt->bind_param(
      "ssssssssssssss",
      $values["jenis_buyer"],
      $values["nama_buyer"],
      $values["pic_name"],
      $values["kontak"],
      $values["email"],
      $values["alamat"],
      $values["kota_provinsi"],
      $values["negara"],
      $values["pelabuhan_tujuan"],
      $values["notifier"],
      $values["tax_id"],
      $values["mata_uang"],
      $values["incoterm"],
      $values["catatan"]
    );

    if ($stmt->execute()) {
      $success = "Data buyer berhasil disimpan!";
      $values = buyer_default_values();
    } else {
      $errors[] = "Gagal menyimpan data buyer. Coba lagi.";
    }
    $stmt->close();
  }
}

$activeMenu = "buyers";
$activeModule = "Tambah Buyer";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">

  <!-- Header -->
  <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-8">
    <a href="index"
      class="inline-flex items-center gap-2 text-gray-600 hover:text-gray-800 transition text-sm font-medium">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24"
        stroke-width="2" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
      </svg>
      <span>Kembali ke daftar buyer</span>
    </a>

    <h1 class="mt-4 sm:mt-0 text-2xl font-semibold text-gray-900 tracking-tight">Tambah Buyer Baru</h1>
  </div>

  <!-- Notifikasi -->
  <?php if ($success): ?>
    <div
      class="mb-6 flex items-center gap-3 bg-green-50 border border-green-200 text-green-800 rounded-xl p-4 shadow-sm">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-green-500" fill="none" viewBox="0 0 24 24"
        stroke-width="2" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
      </svg>
      <span><?= htmlspecialchars($success); ?></span>
    </div>
  <?php elseif (!empty($errors)): ?>
    <div
      class="mb-6 flex items-start gap-3 bg-red-50 border border-red-200 text-red-800 rounded-xl p-4 shadow-sm">
      <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-red-500 mt-0.5 shrink-0" fill="none" viewBox="0 0 24 24"
        stroke-width="2" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round"
          d="M12 9v2m0 4h.01M4.93 4.93l14.14 14.14M21 12a9 9 0 11-9-9" />
      </svg>
      <ul class="list-disc list-inside text-sm space-y-0.5">
        <?php foreach ($errors as $err): ?>
          <li><?= htmlspecialchars($err); ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <!-- Card Form -->
  <div
    class="max-w-5xl mx-auto bg-white rounded-2xl shadow-md hover:shadow-lg transition-all duration-200 border border-gray-100">
    <form method="POST" onsubmit="return validateBuyerForm()" class="p-6 sm:p-8">
      <div class="mb-6 border-b pb-4">
        <h2 class="text-xl font-semibold text-gray-800 flex items-center gap-2">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6 text-yellow-500" fill="none"
            viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M12 4v16m8-8H4" />
          </svg>
          Form Tambah Buyer
        </h2>
        <p class="text-gray-500 mt-1 text-sm leading-relaxed">
          Pilih jenis buyer (Domestik atau Internasional) lalu lengkapi data yang wajib bertanda <span class="text-red-500 font-semibold">*</span>.
        </p>
      </div>

      <?php buyer_render_form_fields($values); ?>

      <!-- Tombol Aksi -->
      <div class="flex flex-col sm:flex-row justify-between gap-3">
        <button type="submit"
          class="inline-flex justify-center items-center gap-2 px-6 py-2.5 rounded-xl text-white bg-yellow-500 hover:bg-yellow-600 focus:ring-4 focus:ring-yellow-200 font-medium transition">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none"
            viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M5 13l4 4L19 7" />
          </svg>
          Simpan Buyer
        </button>
        <a href="index"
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

<?php include "../partials/footer.php"; ?>