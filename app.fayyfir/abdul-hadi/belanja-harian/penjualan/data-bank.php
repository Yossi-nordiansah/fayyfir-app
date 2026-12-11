<?php
session_start();
require "../../config.php";
$conn = $conn2;
require "../includes/helpers.php";
require_once __DIR__ . "/_penjualan_helper.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}

$flash = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['bank_action'] ?? '';
    if ($act === 'save') {
        $id = (int)($_POST['bank_id'] ?? 0);
        $company = pj_norm_str($_POST['company_name'] ?? '');
        $acc = pj_norm_str($_POST['usd_account_number'] ?? '');
        $swift = pj_norm_str($_POST['swift_code'] ?? '');
        $bank = pj_norm_str($_POST['bank_name'] ?? '');
        $branch = pj_norm_str($_POST['branch_bank'] ?? '');

        if ($id > 0) {
            $st = $conn->prepare("UPDATE bb_data_bank SET company_name = ?, usd_account_number = ?, swift_code = ?, bank_name = ?, branch_bank = ? WHERE id = ?");
            $st->bind_param("sssssi", $company, $acc, $swift, $bank, $branch, $id);
            $st->execute();
            $st->close();
        } else {
            $st = $conn->prepare("INSERT INTO bb_data_bank (company_name, usd_account_number, swift_code, bank_name, branch_bank) VALUES (?, ?, ?, ?, ?)");
            $st->bind_param("sssss", $company, $acc, $swift, $bank, $branch);
            $st->execute();
            $st->close();
        }
        header("Location: data-bank.php?saved=1");
        exit();
    }

    if ($act === 'delete') {
        $id = (int)($_POST['bank_id'] ?? 0);
        if ($id > 0) {
            $st = $conn->prepare("DELETE FROM bb_data_bank WHERE id = ?");
            $st->bind_param("i", $id);
            $st->execute();
            $st->close();
        }
        header("Location: data-bank.php?deleted=1");
        exit();
    }
}

$banks = pj_get_banks($conn);

$activeMenu = "sales";
$activeModule = "Data Bank Penjualan";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen p-4 sm:p-6 lg:p-8">
  <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
    <div>
      <a href="index.php" class="inline-flex items-center gap-1.5 text-sm text-gray-600 hover:text-gray-900 mb-1">
        <span class="material-symbols-outlined text-base">chevron_left</span>
        <span>Kembali ke Daftar Penjualan</span>
      </a>
      <h1 class="text-2xl font-semibold text-gray-900">Data Bank (Performa Invoice &amp; Export)</h1>
    </div>
    <button type="button" onclick="openBankModal()"
      class="inline-flex items-center gap-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 px-4 py-2.5 rounded-xl text-sm font-semibold shadow-sm transition">
      <span class="material-symbols-outlined text-base">add_card</span>
      <span>Tambah Data Bank</span>
    </button>
  </div>

  <?php if (isset($_GET['saved'])): ?>
    <div class="mb-4 px-4 py-3 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm">Data bank berhasil disimpan.</div>
  <?php elseif (isset($_GET['deleted'])): ?>
    <div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-xl text-sm">Data bank berhasil dihapus.</div>
  <?php endif; ?>

  <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
    <div class="overflow-x-auto">
      <table class="min-w-full divide-y divide-gray-200 text-sm">
        <thead class="bg-gray-100 text-gray-700 text-xs uppercase">
          <tr>
            <th class="px-4 py-3 text-left">#</th>
            <th class="px-4 py-3 text-left">Company Name</th>
            <th class="px-4 py-3 text-left">USD Account Number</th>
            <th class="px-4 py-3 text-left">Swift Kode Bank</th>
            <th class="px-4 py-3 text-left">Bank Name</th>
            <th class="px-4 py-3 text-left">Branch Bank</th>
            <th class="px-4 py-3 text-center">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <?php if (empty($banks)): ?>
            <tr>
              <td colspan="7" class="px-4 py-8 text-center text-gray-400">Belum ada data bank. Klik "Tambah Data Bank" untuk menambahkan.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($banks as $i => $b): ?>
              <tr class="hover:bg-gray-50">
                <td class="px-4 py-3"><?= $i + 1 ?></td>
                <td class="px-4 py-3 font-medium text-gray-900"><?= htmlspecialchars($b['company_name'] ?? '-') ?></td>
                <td class="px-4 py-3 font-mono"><?= htmlspecialchars($b['usd_account_number'] ?? '-') ?></td>
                <td class="px-4 py-3 font-mono"><?= htmlspecialchars($b['swift_code'] ?? '-') ?></td>
                <td class="px-4 py-3"><?= htmlspecialchars($b['bank_name'] ?? '-') ?></td>
                <td class="px-4 py-3"><?= htmlspecialchars($b['branch_bank'] ?? '-') ?></td>
                <td class="px-4 py-3 text-center space-x-1 whitespace-nowrap">
                  <button type="button" onclick='openBankModal(<?= json_encode($b, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                    class="px-3 py-1 bg-yellow-50 hover:bg-yellow-100 text-yellow-800 border border-yellow-200 rounded-lg text-xs font-semibold">Edit</button>
                  <form method="POST" class="inline" onsubmit="return confirm('Hapus data bank ini?')">
                    <input type="hidden" name="bank_action" value="delete">
                    <input type="hidden" name="bank_id" value="<?= (int)$b['id'] ?>">
                    <button type="submit" class="px-3 py-1 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-semibold">Hapus</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</main>

<!-- Modal Input Data Bank (Semua Nullable) -->
<div id="modalDataBank" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
  <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden">
    <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between">
      <h3 id="bankModalTitle" class="font-bold text-base">Tambah Data Bank</h3>
      <button type="button" onclick="closeBankModal()" class="text-gray-400 hover:text-white">
        <span class="material-symbols-outlined">close</span>
      </button>
    </div>
    <form method="POST" class="p-6 space-y-4 text-sm">
      <input type="hidden" name="bank_action" value="save">
      <input type="hidden" name="bank_id" id="bankIdInput" value="0">

      <div>
        <label class="block text-xs font-semibold text-gray-700 mb-1">Company Name</label>
        <input type="text" name="company_name" id="bankCompanyInput" placeholder="Contoh: PT. Alsharif Jaya Grup"
          class="w-full px-3.5 py-2 border border-gray-300 rounded-xl focus:ring-2 focus:ring-yellow-400 outline-none">
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">USD Account Number</label>
          <input type="text" name="usd_account_number" id="bankAccInput" placeholder="Contoh: 5730808889"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Swift Kode Bank</label>
          <input type="text" name="swift_code" id="bankSwiftInput" placeholder="Contoh: CENAIDJA"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl font-mono focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Bank Name</label>
          <input type="text" name="bank_name" id="bankNameInput" placeholder="Contoh: PT. Bank Central Asia Tbk"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1">Branch Bank</label>
          <input type="text" name="branch_bank" id="bankBranchInput" placeholder="Contoh: C'one Plaza Jakarta"
            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl focus:ring-2 focus:ring-yellow-400 outline-none">
        </div>
      </div>

      <div class="pt-3 border-t flex justify-end gap-2">
        <button type="button" onclick="closeBankModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 rounded-lg text-xs font-semibold">Batal</button>
        <button type="submit" class="px-5 py-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-lg text-xs font-bold">Simpan Data Bank</button>
      </div>
    </form>
  </div>
</div>

<script>
  function openBankModal(data = null) {
    document.getElementById('bankModalTitle').textContent = data ? 'Edit Data Bank' : 'Tambah Data Bank';
    document.getElementById('bankIdInput').value = data ? (data.id || 0) : 0;
    document.getElementById('bankCompanyInput').value = data ? (data.company_name || '') : '';
    document.getElementById('bankAccInput').value = data ? (data.usd_account_number || '') : '';
    document.getElementById('bankSwiftInput').value = data ? (data.swift_code || '') : '';
    document.getElementById('bankNameInput').value = data ? (data.bank_name || '') : '';
    document.getElementById('bankBranchInput').value = data ? (data.branch_bank || '') : '';
    document.getElementById('modalDataBank').classList.remove('hidden');
  }
  function closeBankModal() {
    document.getElementById('modalDataBank').classList.add('hidden');
  }
</script>

<?php include "../partials/footer.php"; ?>
