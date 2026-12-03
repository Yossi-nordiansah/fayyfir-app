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

// Handle AJAX dropdown master CRUD
staff_handle_master_ajax($db);

$userId = (int)($_SESSION['user_id'] ?? 0);

// =========================================================
// HANDLE POST ACTIONS
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
  $action = $_POST['action'];

  // 1. Tambah Staff Baru
  if ($action === 'tambah_staff') {
    $nama = trim((string)($_POST['nama'] ?? ''));
    $noWa = trim((string)($_POST['no_whatsapp'] ?? ''));
    $alamat = trim((string)($_POST['alamat'] ?? ''));
    $tglMasuk = trim((string)($_POST['tanggal_masuk'] ?? ''));
    $tglMasukDb = ($tglMasuk !== '') ? $tglMasuk : null;
    $area = trim((string)($_POST['area'] ?? ''));
    if ($area === '__custom__') {
      $area = trim((string)($_POST['area_custom'] ?? ''));
    }
    $divisi = trim((string)($_POST['divisi'] ?? ''));
    $jabatan = trim((string)($_POST['jabatan'] ?? ''));
    $jabatanDb = ($jabatan !== '') ? $jabatan : null;
    $gajiBulanan = staff_unformat_num($_POST['gaji_bulanan'] ?? '0');

    if ($nama === '') {
      $_SESSION['flash_error'] = "Nama staff wajib diisi.";
      header("Location: daftar-staff");
      exit();
    }

    if ($area !== '') {
      $area = staff_ensure_area($db, $area);
    }
    if ($divisi !== '') {
      staff_ensure_divisi($db, $divisi);
    }

    $st = $db->prepare("INSERT INTO staff (nama, no_whatsapp, alamat, tanggal_masuk, area, divisi, jabatan, gaji_bulanan, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'aktif', ?)");
    $st->bind_param("sssssssdi", $nama, $noWa, $alamat, $tglMasukDb, $area, $divisi, $jabatanDb, $gajiBulanan, $userId);
    if ($st->execute()) {
      $newStaffId = $st->insert_id;
      $st->close();

      // Upload multiple berkas jika ada
      if (!empty($_FILES['berkas'])) {
        staff_handle_file_uploads($db, $newStaffId, $_FILES['berkas']);
      }
      $_SESSION['flash_success'] = "Data staff \"$nama\" berhasil ditambahkan.";
    } else {
      $_SESSION['flash_error'] = "Gagal menambahkan staff: " . $st->error;
      $st->close();
    }
    header("Location: daftar-staff");
    exit();
  }

  // 2. Hapus Staff (beserta berkas fisik jika ada)
  if ($action === 'hapus_staff') {
    $idStaff = (int)($_POST['id_staff'] ?? 0);
    if ($idStaff > 0) {
      // Hapus file fisik berkas
      $stFiles = $db->prepare("SELECT file_path FROM staff_berkas WHERE id_staff = ?");
      $stFiles->bind_param("i", $idStaff);
      $stFiles->execute();
      $resFiles = $stFiles->get_result();
      while ($rf = $resFiles->fetch_assoc()) {
        $abs = __DIR__ . '/' . $rf['file_path'];
        if (!empty($rf['file_path']) && file_exists($abs)) {
          @unlink($abs);
        }
      }
      $stFiles->close();

      $stDel = $db->prepare("DELETE FROM staff WHERE id = ?");
      $stDel->bind_param("i", $idStaff);
      $stDel->execute();
      $stDel->close();
      $_SESSION['flash_success'] = "Data staff berhasil dihapus.";
    }
    header("Location: daftar-staff");
    exit();
  }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

$areas = staff_get_areas($db);
$divisiList = staff_get_divisi_list($db);
$divisiJs = array_map(fn($x) => ['id' => (int)$x['id'], 'nama' => $x['nama_divisi']], $divisiList);

$staffList = [];
$res = $db->query("SELECT id, nama, area, divisi, jabatan, total_kasbon FROM staff WHERE status = 'aktif' ORDER BY nama ASC");
if ($res) {
  while ($r = $res->fetch_assoc()) {
    $staffList[] = $r;
  }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Daftar Staff - Fayyfir</title>
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined" rel="stylesheet" />
  <?php include __DIR__ . '/staff-ui-shared.php'; ?>
</head>

<body class="bg-gray-100 text-gray-800 min-h-screen">
  <div class="flex min-h-screen">
    <?php staff_render_sidebar('daftar'); ?>

    <div class="flex-1 flex flex-col min-w-0">
      <!-- Topbar -->
      <header class="bg-gray-900 text-white px-6 py-4 flex items-center justify-between shadow sticky top-0 z-30">
        <div class="flex items-center space-x-3">
          <button onclick="toggleSidebar()" class="lg:hidden text-white focus:outline-none">
            <span class="material-symbols-outlined">menu</span>
          </button>
          <div>
            <h1 class="text-lg font-semibold leading-tight">Daftar Data Staff</h1>
            <p class="text-xs text-gray-400">Kelola profil staff, berkas identitas, divisi, gaji pokok &amp; kasbon</p>
          </div>
        </div>
        <div class="flex items-center space-x-3">
          <a href="data-staff" class="inline-flex items-center gap-1 text-xs font-semibold text-yellow-400 hover:underline">
            <span class="material-symbols-outlined text-sm">chevron_left</span>
            <span>Kembali ke Penggajian</span>
          </a>
        </div>
      </header>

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

        <!-- Header & Tambah Staff Button -->
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div>
            <h2 class="text-2xl font-bold text-gray-800">Daftar Staff</h2>
            <p class="text-xs text-gray-500 mt-0.5">Total <?= count($staffList) ?> staff aktif terdaftar di sistem terpusat.</p>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" onclick="openTambahStaffModal()"
              class="inline-flex items-center gap-2 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 px-4 py-2.5 rounded-lg text-sm font-semibold shadow transition">
              <span class="material-symbols-outlined text-base">person_add</span>
              <span>Tambah Staff Baru</span>
            </button>
          </div>
        </div>

        <!-- Search Bar -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div class="relative flex-1 max-w-md">
            <span class="material-symbols-outlined absolute left-3 top-2.5 text-gray-400 text-sm">search</span>
            <input type="text" id="searchStaffInput" oninput="filterStaffTable()"
              placeholder="Cari berdasarkan nama, divisi, atau area..."
              class="w-full pl-9 pr-8 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400 bg-gray-50 focus:bg-white transition" />
            <button type="button" id="clearSearchStaffBtn" onclick="clearSearchStaff()" class="hidden absolute right-2.5 top-2 text-gray-400 hover:text-gray-600">
              <span class="material-symbols-outlined text-sm">close</span>
            </button>
          </div>
          <span id="staffCountBadge" class="text-xs font-medium bg-gray-100 border border-gray-200 text-gray-600 px-3 py-1.5 rounded-full">
            Menampilkan <?= count($staffList) ?> Staff
          </span>
        </div>

        <!-- Tabel Daftar Staff -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
          <div class="overflow-x-auto">
            <table class="min-w-full text-sm divide-y divide-gray-200">
              <thead class="bg-gray-800 text-yellow-400 text-xs uppercase tracking-wider">
                <tr>
                  <th class="px-4 py-3 text-left">Nama</th>
                  <th class="px-4 py-3 text-left">Area</th>
                  <th class="px-4 py-3 text-left">Divisi</th>
                  <th class="px-4 py-3 text-left">Jabatan</th>
                  <th class="px-4 py-3 text-right">Total Kasbon</th>
                  <th class="px-4 py-3 text-center w-28">Aksi</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 bg-white">
                <?php if (empty($staffList)): ?>
                  <tr>
                    <td colspan="6" class="px-4 py-10 text-center text-gray-400">
                      <span class="material-symbols-outlined text-4xl block mb-2 text-gray-300">person_off</span>
                      Belum ada data staff. Klik <strong>"Tambah Staff Baru"</strong> untuk mulai menambahkan.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($staffList as $stItem):
                    $sid = (int)$stItem['id'];
                    $searchTerms = strtolower(trim($stItem['nama'] . ' ' . ($stItem['divisi'] ?? '') . ' ' . ($stItem['area'] ?? '')));
                  ?>
                    <tr class="staff-row hover:bg-yellow-50/40 transition" data-search="<?= htmlspecialchars($searchTerms) ?>">
                      <td class="px-4 py-3 font-semibold text-gray-900">
                        <?= htmlspecialchars($stItem['nama']) ?>
                      </td>
                      <td class="px-4 py-3 text-gray-700">
                        <?= !empty($stItem['area']) ? htmlspecialchars($stItem['area']) : '<span class="text-gray-400">-</span>' ?>
                      </td>
                      <td class="px-4 py-3 text-gray-700">
                        <?= !empty($stItem['divisi']) ? '<span class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 text-xs font-medium">' . htmlspecialchars($stItem['divisi']) . '</span>' : '<span class="text-gray-400">-</span>' ?>
                      </td>
                      <td class="px-4 py-3 text-gray-600">
                        <?= !empty($stItem['jabatan']) ? htmlspecialchars($stItem['jabatan']) : '<span class="text-gray-400">-</span>' ?>
                      </td>
                      <td class="px-4 py-3 text-right font-mono whitespace-nowrap <?= (float)$stItem['total_kasbon'] > 0 ? 'font-bold text-red-700' : 'text-gray-500' ?>">
                        <?= staff_format_rp($stItem['total_kasbon']) ?>
                      </td>
                      <td class="px-4 py-3 text-center whitespace-nowrap">
                        <div class="inline-flex items-center justify-center gap-1.5">
                          <a href="detail-staff?id=<?= $sid ?>"
                            class="p-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 transition inline-flex items-center justify-center"
                            title="Detail Staff">
                            <span class="material-symbols-outlined text-lg leading-none">visibility</span>
                          </a>
                          <button type="button" onclick="confirmDeleteStaff(<?= $sid ?>, <?= htmlspecialchars(json_encode($stItem['nama']), ENT_QUOTES) ?>)"
                            class="p-1.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 transition inline-flex items-center justify-center"
                            title="Hapus Staff">
                            <span class="material-symbols-outlined text-lg leading-none">delete</span>
                          </button>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <tr id="noSearchStaffRow" class="hidden">
                    <td colspan="6" class="px-4 py-8 text-center text-gray-400 text-sm">
                      Tidak ada staff yang cocok dengan pencarian Anda.
                    </td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </main>
    </div>
  </div>

  <!-- =========================================================
       MODAL: TAMBAH STAFF BARU
       ========================================================= -->
  <div id="modalTambahStaff" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl max-h-[92vh] flex flex-col overflow-hidden">
      <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between shrink-0">
        <h3 class="text-base font-bold flex items-center gap-2">
          <span class="material-symbols-outlined text-yellow-400">person_add</span>
          <span>Tambah Staff Baru</span>
        </h3>
        <button type="button" onclick="closeTambahStaffModal()" class="text-gray-400 hover:text-white">
          <span class="material-symbols-outlined">close</span>
        </button>
      </div>

      <form method="POST" action="daftar-staff" enctype="multipart/form-data" onsubmit="return validateTambahStaffForm()" class="flex flex-col flex-1 overflow-hidden">
        <input type="hidden" name="action" value="tambah_staff">

        <div class="p-6 overflow-y-auto space-y-4 flex-1 text-sm">
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <!-- Nama -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Lengkap <span class="text-red-500">*</span></label>
              <input type="text" name="nama" required placeholder="Nama lengkap staff"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>

            <!-- No WhatsApp -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">No WhatsApp</label>
              <input type="text" name="no_whatsapp" placeholder="0812xxxxxxxx"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>

            <!-- Tanggal Masuk -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Masuk</label>
              <input type="date" name="tanggal_masuk" value="<?= date('Y-m-d') ?>"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>

            <!-- Area -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Area</label>
              <select name="area" id="inputAreaSelect" onchange="toggleCustomArea(this.value)"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                <option value="">-- Pilih Area --</option>
                <?php foreach ($areas as $ar): ?>
                  <option value="<?= htmlspecialchars($ar) ?>"><?= htmlspecialchars($ar) ?></option>
                <?php endforeach; ?>
                <option value="__custom__">+ Ketik Area Lainnya...</option>
              </select>
              <div id="inputAreaCustomWrap" class="hidden mt-2 flex items-center gap-2">
                <input type="text" name="area_custom" id="inputAreaCustom" placeholder="Ketik nama area baru..."
                  class="flex-1 min-w-0 px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
                <button type="button" onclick="saveNewAreaAjax('inputAreaSelect', 'inputAreaCustom', 'inputAreaCustomWrap', this)"
                  class="px-3 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-xs font-bold shrink-0 transition">Simpan</button>
              </div>
            </div>

            <!-- Divisi (Custom Dropdown) -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Divisi <span class="text-red-500">*</span></label>
              <div id="mountTambahStaffDivisi"></div>
            </div>

            <!-- Jabatan (Nullable) -->
            <div>
              <label class="block text-xs font-semibold text-gray-700 mb-1">Jabatan <span class="text-gray-400 font-normal">(Opsional)</span></label>
              <input type="text" name="jabatan" placeholder="Contoh: Kepala Gudang / Operator"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400">
            </div>
          </div>

          <!-- Gaji/bulan -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Gaji / Bulan (Rp) <span class="text-red-500">*</span></label>
            <input type="text" inputmode="numeric" name="gaji_bulanan" required placeholder="Contoh: 3.500.000"
              class="format-number w-full px-3 py-2 border border-gray-300 rounded-lg font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
          </div>

          <!-- Alamat -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Alamat</label>
            <textarea name="alamat" rows="2" placeholder="Alamat lengkap domisili..."
              class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400"></textarea>
          </div>

          <!-- Berkas Multiple Upload + Preview Kecil -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Berkas (KTP, KK, Identitas, dll — Bisa Lebih dari 1 File)</label>
            <label class="flex flex-col items-center justify-center w-full p-4 border-2 border-dashed border-gray-300 rounded-xl cursor-pointer bg-gray-50 hover:bg-yellow-50/40 hover:border-yellow-400 transition">
              <div class="flex items-center gap-2 text-gray-600 text-xs font-semibold">
                <span class="material-symbols-outlined text-yellow-600">upload_file</span>
                <span>Klik untuk memilih / menambah berkas (Gambar, PDF, Word, Excel)</span>
              </div>
              <input type="file" id="inputBerkasFiles" name="berkas[]" multiple accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" class="hidden" onchange="handleBerkasPreview(this)">
            </label>
            <div id="berkasPreviewGrid" class="mt-3 grid grid-cols-2 sm:grid-cols-3 gap-2.5 hidden"></div>
          </div>
        </div>

        <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-200 flex items-center justify-end gap-2 shrink-0">
          <button type="button" onclick="closeTambahStaffModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold transition">
            Batal
          </button>
          <button type="submit" class="px-5 py-2 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold transition">
            Simpan Staff Baru
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- Form Hidden Hapus Staff -->
  <form id="formHapusStaff" method="POST" action="daftar-staff" class="hidden">
    <input type="hidden" name="action" value="hapus_staff">
    <input type="hidden" name="id_staff" id="delIdStaffInput">
  </form>

  <script>
    registerStaffDropdownStore('divisi', <?= staff_json_encode($divisiJs, '[]') ?>);

    const divisiDropdownInstance = new StaffCustomDropdown({
      container: '#mountTambahStaffDivisi',
      storeKey: 'divisi',
      ajaxPrefix: 'divisi',
      inputName: 'divisi',
      placeholder: '-- Pilih Divisi --',
      addNewTitle: 'Add Divisi',
      addNewPlaceholder: 'Ketik nama divisi baru...',
      required: true
    });

    function openTambahStaffModal() {
      document.getElementById('modalTambahStaff').classList.remove('hidden');
    }

    function closeTambahStaffModal() {
      document.getElementById('modalTambahStaff').classList.add('hidden');
    }

    function toggleCustomArea(val) {
      const wrap = document.getElementById('inputAreaCustomWrap');
      const customInp = document.getElementById('inputAreaCustom');
      if (val === '__custom__') {
        wrap.classList.remove('hidden');
        customInp.focus();
      } else {
        wrap.classList.add('hidden');
        customInp.value = '';
      }
    }

    function validateTambahStaffForm() {
      const divInput = document.querySelector('#mountTambahStaffDivisi input[type="hidden"][name="divisi"]');
      if (!divInput || !divInput.value.trim()) {
        alert('Silakan pilih Divisi staff terlebih dahulu.');
        return false;
      }
      return true;
    }

    function confirmDeleteStaff(idStaff, nama) {
      if (!confirm('Hapus data staff "' + nama + '" beserta seluruh riwayat gaji, kasbon, dan berkasnya?')) return;
      document.getElementById('delIdStaffInput').value = idStaff;
      document.getElementById('formHapusStaff').submit();
    }

    // Search filter
    function filterStaffTable() {
      const inp = document.getElementById('searchStaffInput');
      const clearBtn = document.getElementById('clearSearchStaffBtn');
      const q = (inp.value || '').trim().toLowerCase();
      if (clearBtn) clearBtn.classList.toggle('hidden', q === '');

      const rows = document.querySelectorAll('.staff-row');
      let count = 0;
      rows.forEach(tr => {
        const hay = tr.dataset.search || '';
        const match = (q === '' || hay.includes(q));
        tr.classList.toggle('hidden', !match);
        if (match) count++;
      });

      const noRes = document.getElementById('noSearchStaffRow');
      if (noRes) noRes.classList.toggle('hidden', !(rows.length > 0 && count === 0));

      const badge = document.getElementById('staffCountBadge');
      if (badge) badge.textContent = 'Menampilkan ' + count + ' Staff';
    }

    function clearSearchStaff() {
      const inp = document.getElementById('searchStaffInput');
      inp.value = '';
      filterStaffTable();
      inp.focus();
    }

    // Multi-file queue & live small thumbnail previews
    let queuedFilesDT = new DataTransfer();

    function handleBerkasPreview(inputEl) {
      if (inputEl.files && inputEl.files.length > 0) {
        Array.from(inputEl.files).forEach(file => {
          queuedFilesDT.items.add(file);
        });
        inputEl.files = queuedFilesDT.files;
      }
      renderBerkasPreviews();
    }

    function removeQueuedBerkas(idx) {
      const newDT = new DataTransfer();
      Array.from(queuedFilesDT.files).forEach((f, i) => {
        if (i !== idx) newDT.items.add(f);
      });
      queuedFilesDT = newDT;
      document.getElementById('inputBerkasFiles').files = queuedFilesDT.files;
      renderBerkasPreviews();
    }

    function renderBerkasPreviews() {
      const grid = document.getElementById('berkasPreviewGrid');
      grid.innerHTML = '';
      const files = Array.from(queuedFilesDT.files);
      if (files.length === 0) {
        grid.classList.add('hidden');
        return;
      }
      grid.classList.remove('hidden');

      files.forEach((file, idx) => {
        const card = document.createElement('div');
        card.className = 'relative border border-gray-200 rounded-lg p-2 bg-white flex items-center gap-2.5 shadow-sm';

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'absolute -top-2 -right-2 w-5 h-5 rounded-full bg-red-600 text-white flex items-center justify-center text-xs shadow hover:bg-red-700';
        removeBtn.innerHTML = '&times;';
        removeBtn.title = 'Hapus berkas ini';
        removeBtn.onclick = () => removeQueuedBerkas(idx);

        if (file.type && file.type.startsWith('image/')) {
          const img = document.createElement('img');
          img.className = 'w-12 h-12 object-cover rounded border border-gray-200 shrink-0';
          const reader = new FileReader();
          reader.onload = (ev) => {
            img.src = ev.target.result;
          };
          reader.readAsDataURL(file);
          card.appendChild(img);
        } else {
          const iconBox = document.createElement('div');
          iconBox.className = 'w-12 h-12 rounded bg-blue-50 border border-blue-200 flex items-center justify-center text-blue-700 shrink-0';
          iconBox.innerHTML = '<span class="material-symbols-outlined text-2xl">description</span>';
          card.appendChild(iconBox);
        }

        const meta = document.createElement('div');
        meta.className = 'min-w-0 flex-1';
        const kb = Math.max(1, Math.round(file.size / 1024));
        meta.innerHTML = `
          <div class="text-xs font-semibold text-gray-800 truncate" title="${file.name}">${file.name}</div>
          <div class="text-[10px] text-gray-400">${kb} KB</div>
        `;
        card.appendChild(meta);
        card.appendChild(removeBtn);
        grid.appendChild(card);
      });
    }
  </script>
</body>

</html>