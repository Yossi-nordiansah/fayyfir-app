<?php
/**
 * Shared form, validation, and schema helpers for bb_buyer (Domestik & Internasional).
 */

function buyer_default_values(): array
{
    return [
        'jenis_buyer' => 'domestik',
        'nama_buyer' => '',
        'pic_name' => '',
        'kontak' => '',
        'email' => '',
        'alamat' => '',
        'kota_provinsi' => '',
        'negara' => '',
        'pelabuhan_tujuan' => '',
        'notifier' => '',
        'tax_id' => '',
        'mata_uang' => 'IDR',
        'incoterm' => 'FOB',
        'catatan' => '',
    ];
}

function buyer_normalize_nullable(string $val): ?string
{
    $trimmed = trim($val);
    return $trimmed === '' ? null : $trimmed;
}

/**
 * Extract, normalize (NULL vs NOT NULL), and validate buyer POST input.
 *
 * @return array{data: array<string, ?string>, errors: array<int, string>}
 */
function buyer_extract_and_validate(array $post): array
{
    $jenisRaw = strtolower(trim((string)($post['jenis_buyer'] ?? 'domestik')));
    $jenis = in_array($jenisRaw, ['domestik', 'internasional'], true) ? $jenisRaw : '';

    $nama = trim((string)($post['nama_buyer'] ?? ''));
    $picName = buyer_normalize_nullable((string)($post['pic_name'] ?? ''));
    $kontak = buyer_normalize_nullable((string)($post['kontak'] ?? ''));
    $email = buyer_normalize_nullable((string)($post['email'] ?? ''));
    $alamat = buyer_normalize_nullable((string)($post['alamat'] ?? ''));
    $kotaProvinsi = buyer_normalize_nullable((string)($post['kota_provinsi'] ?? ''));
    $negara = buyer_normalize_nullable((string)($post['negara'] ?? ''));
    $pelabuhanTujuan = buyer_normalize_nullable((string)($post['pelabuhan_tujuan'] ?? ''));
    $notifier = buyer_normalize_nullable((string)($post['notifier'] ?? ''));
    $taxId = buyer_normalize_nullable((string)($post['tax_id'] ?? ''));
    $mataUang = strtoupper(trim((string)($post['mata_uang'] ?? '')));
    $incotermRaw = strtoupper(trim((string)($post['incoterm'] ?? '')));
    $incoterm = $incotermRaw === '' ? null : $incotermRaw;
    $catatan = buyer_normalize_nullable((string)($post['catatan'] ?? ''));

    if ($mataUang === '') {
        $mataUang = ($jenis === 'internasional') ? 'USD' : 'IDR';
    }

    $errors = [];

    // Validasi field NOT NULL (wajib untuk semua buyer)
    if ($jenis === '') {
        $errors[] = 'Jenis buyer wajib dipilih (Domestik atau Internasional).';
    }
    if ($nama === '') {
        $errors[] = 'Nama buyer / consignee wajib diisi.';
    }
    if (!in_array($mataUang, ['IDR', 'USD', 'SAR', 'EUR', 'AED', 'SGD', 'CNY'], true)) {
        $errors[] = 'Mata uang tidak valid.';
    }

    // Validasi format email hanya jika diisi (opsional)
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Format email tidak valid.';
    }

    // Aturan kondisional Domestik vs Internasional agar kolom yang tidak relevan tersimpan NULL
    if ($jenis === 'internasional') {
        if ($negara === null) {
            $errors[] = 'Negara tujuan wajib diisi untuk buyer Internasional.';
        }
        if ($pelabuhanTujuan === null) {
            $errors[] = 'Pelabuhan / tempat tujuan wajib diisi untuk buyer Internasional.';
        }
        $kotaProvinsi = null;
    } elseif ($jenis === 'domestik') {
        $negara = null;
        $pelabuhanTujuan = null;
        $notifier = null;
        $incoterm = null;
    }

    return [
        'data' => [
            'jenis_buyer' => $jenis !== '' ? $jenis : 'domestik',
            'nama_buyer' => $nama,
            'pic_name' => $picName,
            'kontak' => $kontak,
            'email' => $email,
            'alamat' => $alamat,
            'kota_provinsi' => $kotaProvinsi,
            'negara' => $negara,
            'pelabuhan_tujuan' => $pelabuhanTujuan,
            'notifier' => $notifier,
            'tax_id' => $taxId,
            'mata_uang' => $mataUang,
            'incoterm' => $incoterm,
            'catatan' => $catatan,
        ],
        'errors' => $errors,
    ];
}

function buyer_render_form_fields(array $v): void
{
    $jenis = (($v['jenis_buyer'] ?? 'domestik') === 'internasional') ? 'internasional' : 'domestik';
    $curCurrency = strtoupper((string)($v['mata_uang'] ?? ($jenis === 'internasional' ? 'USD' : 'IDR')));
    $curIncoterm = strtoupper((string)($v['incoterm'] ?? 'FOB'));
    $currencies = ['IDR', 'USD', 'SAR', 'EUR', 'AED', 'SGD', 'CNY'];
    $incoterms = ['FOB', 'CIF', 'CNF', 'CFR', 'EXW', 'DDP'];
    ?>
      <!-- Pilih Jenis Buyer -->
      <div class="mb-5">
        <label class="block text-sm font-medium text-gray-700 mb-2">
          Jenis Buyer <span class="text-red-500">*</span>
        </label>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <label class="buyer-type-card flex items-start gap-3 p-3 rounded-xl border cursor-pointer transition <?= $jenis === 'domestik' ? 'border-yellow-500 bg-yellow-50/70 ring-2 ring-yellow-200' : 'border-gray-200 bg-white hover:bg-gray-50' ?>">
            <input type="radio" name="jenis_buyer" value="domestik" class="mt-1 accent-yellow-500"
              <?= $jenis === 'domestik' ? 'checked' : '' ?> onchange="toggleBuyerTypeFields(true)">
            <div>
              <div class="font-semibold text-sm text-gray-900">Buyer Domestik</div>
              <div class="text-xs text-gray-500">Pembeli lokal Indonesia (IDR, Kota/Provinsi, opsional NPWP/NIK)</div>
            </div>
          </label>
          <label class="buyer-type-card flex items-start gap-3 p-3 rounded-xl border cursor-pointer transition <?= $jenis === 'internasional' ? 'border-indigo-500 bg-indigo-50/70 ring-2 ring-indigo-200' : 'border-gray-200 bg-white hover:bg-gray-50' ?>">
            <input type="radio" name="jenis_buyer" value="internasional" class="mt-1 accent-indigo-600"
              <?= $jenis === 'internasional' ? 'checked' : '' ?> onchange="toggleBuyerTypeFields(true)">
            <div>
              <div class="font-semibold text-sm text-gray-900">Buyer Internasional (Ekspor)</div>
              <div class="text-xs text-gray-500">Mengacu Proforma Invoice (Email, Negara, Pelabuhan Tujuan, Notifier)</div>
            </div>
          </label>
        </div>
      </div>

      <!-- Informasi Utama (3 Kolom) -->
      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-5">
        <!-- Nama Buyer / Consignee -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Nama Buyer / Consignee <span class="text-red-500">*</span>
          </label>
          <input type="text" id="nama_buyer" name="nama_buyer" required
            value="<?= htmlspecialchars((string)($v['nama_buyer'] ?? '')) ?>"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Contoh: SAHM MASDAR / PT ...">
        </div>

        <!-- PIC / Contact Person (Nullable) -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Nama PIC <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <input type="text" id="pic_name" name="pic_name"
            value="<?= htmlspecialchars((string)($v['pic_name'] ?? '')) ?>"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Nama penanggung jawab">
        </div>

        <!-- Nomor Kontak (Nullable / Opsional) -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Nomor Kontak / WA <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <input type="text" name="kontak" id="kontak"
            value="<?= htmlspecialchars((string)($v['kontak'] ?? '')) ?>"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Contoh: +966 5xx / 0812xxx">
        </div>

        <!-- Email (Nullable / Opsional) -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Email <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <input type="email" name="email" id="email"
            value="<?= htmlspecialchars((string)($v['email'] ?? '')) ?>"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="buyer@company.com">
        </div>

        <!-- Mata Uang Default (NOT NULL) -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Mata Uang Default <span class="text-red-500">*</span>
          </label>
          <select name="mata_uang" id="mata_uang" required onchange="window.__buyerCurrencyUserEdited = true"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm bg-white focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition">
            <?php foreach ($currencies as $cur): ?>
              <option value="<?= $cur ?>" <?= $curCurrency === $cur ? 'selected' : '' ?>><?= $cur ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- NPWP / Tax ID / CR Number (Nullable) -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            <span id="taxIdLabelText"><?= $jenis === 'internasional' ? 'Tax ID / CR Number' : 'NPWP / NIK' ?></span>
            <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <input type="text" name="tax_id" id="tax_id"
            value="<?= htmlspecialchars((string)($v['tax_id'] ?? '')) ?>"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="<?= $jenis === 'internasional' ? 'Nomor CR / Tax ID perusahaan' : 'Nomor NPWP / NIK' ?>">
        </div>
      </div>

      <!-- Bagian Khusus Buyer Internasional (3 Kolom) -->
      <div id="internasionalFieldsSection" class="<?= $jenis === 'internasional' ? '' : 'hidden' ?> mb-5 p-4 rounded-xl bg-indigo-50/60 border border-indigo-200">
        <div class="text-xs font-semibold uppercase tracking-wider text-indigo-800 mb-3">Detail Ekspor &amp; Proforma Invoice</div>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
          <!-- Country of Final Destination -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1.5">
              Negara Tujuan <span class="text-red-500">*</span>
            </label>
            <input type="text" name="negara" id="negara"
              value="<?= htmlspecialchars((string)($v['negara'] ?? '')) ?>"
              class="w-full border border-gray-300 bg-white rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-400 focus:border-indigo-400 outline-none transition"
              placeholder="Contoh: Kingdom of Saudi Arabia">
          </div>

          <!-- Place of Delivery / Port of Destination -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1.5">
              Pelabuhan Tujuan <span class="text-red-500">*</span>
            </label>
            <input type="text" name="pelabuhan_tujuan" id="pelabuhan_tujuan"
              value="<?= htmlspecialchars((string)($v['pelabuhan_tujuan'] ?? '')) ?>"
              class="w-full border border-gray-300 bg-white rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-400 focus:border-indigo-400 outline-none transition"
              placeholder="Contoh: Dammam Port">
          </div>

          <!-- Default Incoterm -->
          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1.5">
              Incoterm Default <span class="text-gray-400 font-normal">(Opsional)</span>
            </label>
            <select name="incoterm" id="incoterm"
              class="w-full border border-gray-300 bg-white rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-400 focus:border-indigo-400 outline-none transition">
              <option value="">-- Pilih Incoterm --</option>
              <?php foreach ($incoterms as $inc): ?>
                <option value="<?= $inc ?>" <?= $curIncoterm === $inc ? 'selected' : '' ?>><?= $inc ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>

      <!-- Baris Bawah 3 Kolom: Wilayah Domestik / Notifier 2 + Alamat + Catatan -->
      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
        <!-- Kolom 1: Kota/Provinsi (Domestik) ATAU Notifier 2 (Internasional) -->
        <div id="domestikFieldsSection" class="<?= $jenis === 'domestik' ? '' : 'hidden' ?>">
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Kota / Provinsi Tujuan <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <textarea name="kota_provinsi" id="kota_provinsi" rows="2"
            class="w-full border border-gray-300 bg-yellow-50/30 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Contoh: Surabaya, Jawa Timur"><?= htmlspecialchars((string)($v['kota_provinsi'] ?? '')) ?></textarea>
        </div>

        <div id="notifierColWrap" class="<?= $jenis === 'internasional' ? '' : 'hidden' ?>">
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Notifier / Notify Party (Notifier 2) <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <textarea name="notifier" id="notifier" rows="2"
            class="w-full border border-gray-300 bg-indigo-50/30 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-indigo-400 focus:border-indigo-400 outline-none transition"
            placeholder="Nama, kontak, atau alamat pihak agen tujuan"><?= htmlspecialchars((string)($v['notifier'] ?? '')) ?></textarea>
        </div>

        <!-- Kolom 2: Alamat Lengkap -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Alamat Lengkap <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <textarea name="alamat" id="alamat" rows="2"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Alamat lengkap kantor / gudang penerima"><?= htmlspecialchars((string)($v['alamat'] ?? '')) ?></textarea>
        </div>

        <!-- Kolom 3: Keterangan / Catatan -->
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1.5">
            Keterangan / Catatan <span class="text-gray-400 font-normal">(Opsional)</span>
          </label>
          <textarea name="catatan" id="catatan" rows="2"
            class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-yellow-400 focus:border-yellow-400 outline-none transition"
            placeholder="Catatan tambahan / payment term standar"><?= htmlspecialchars((string)($v['catatan'] ?? '')) ?></textarea>
        </div>
      </div>

      <script>
        window.__buyerCurrencyUserEdited = false;

        function toggleBuyerTypeFields(autoUpdateCurrency = false) {
          const selected = document.querySelector('input[name="jenis_buyer"]:checked')?.value || 'domestik';
          const isIntl = (selected === 'internasional');

          const domSec = document.getElementById('domestikFieldsSection');
          const intlSec = document.getElementById('internasionalFieldsSection');
          const notifierWrap = document.getElementById('notifierColWrap');
          const negaraEl = document.getElementById('negara');
          const portEl = document.getElementById('pelabuhan_tujuan');
          const taxLabel = document.getElementById('taxIdLabelText');
          const taxInput = document.getElementById('tax_id');
          const currEl = document.getElementById('mata_uang');

          if (domSec) domSec.classList.toggle('hidden', isIntl);
          if (intlSec) intlSec.classList.toggle('hidden', !isIntl);
          if (notifierWrap) notifierWrap.classList.toggle('hidden', !isIntl);

          if (negaraEl) negaraEl.required = isIntl;
          if (portEl) portEl.required = isIntl;

          if (taxLabel) {
            taxLabel.textContent = isIntl ? 'Tax ID / CR Number' : 'NPWP / NIK';
          }
          if (taxInput) {
            taxInput.placeholder = isIntl
              ? 'Nomor CR / Tax ID perusahaan'
              : 'Nomor NPWP / NIK';
          }

          if (autoUpdateCurrency && currEl && !window.__buyerCurrencyUserEdited) {
            currEl.value = isIntl ? 'USD' : 'IDR';
          }

          document.querySelectorAll('.buyer-type-card').forEach(card => {
            const radio = card.querySelector('input[name="jenis_buyer"]');
            const active = radio && radio.checked;
            const intlCard = radio && radio.value === 'internasional';
            card.classList.remove('border-yellow-500', 'bg-yellow-50/70', 'ring-2', 'ring-yellow-200', 'border-indigo-500', 'bg-indigo-50/70', 'ring-indigo-200', 'border-gray-200', 'bg-white');
            if (active && intlCard) {
              card.classList.add('border-indigo-500', 'bg-indigo-50/70', 'ring-2', 'ring-indigo-200');
            } else if (active) {
              card.classList.add('border-yellow-500', 'bg-yellow-50/70', 'ring-2', 'ring-yellow-200');
            } else {
              card.classList.add('border-gray-200', 'bg-white');
            }
          });
        }

        function validateBuyerForm() {
          const selected = document.querySelector('input[name="jenis_buyer"]:checked')?.value || 'domestik';
          const isIntl = (selected === 'internasional');
          const nama = document.getElementById('nama_buyer').value.trim();
          const email = document.getElementById('email').value.trim();
          const negara = document.getElementById('negara').value.trim();
          const port = document.getElementById('pelabuhan_tujuan').value.trim();

          if (!nama) {
            alert('Nama buyer / consignee wajib diisi.');
            return false;
          }

          const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
          if (email !== '' && !emailPattern.test(email)) {
            alert('Format email tidak valid.');
            return false;
          }

          if (isIntl && (!negara || !port)) {
            alert('Negara tujuan dan pelabuhan tujuan wajib diisi untuk buyer Internasional.');
            return false;
          }

          return true;
        }

        document.addEventListener('DOMContentLoaded', function() {
          toggleBuyerTypeFields(false);
        });
      </script>
    <?php
}
