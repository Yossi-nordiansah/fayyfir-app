<?php

/**
 * Shared UI styles, formatters, dan komponen Custom Dropdown (Edit/Delete di kiri, Label di kanan, Tambah Baru di bawah)
 * untuk modul Data Staff.
 */
?>
<style>
  .material-symbols-outlined {
    font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
  }

  .staff-dd-list::-webkit-scrollbar {
    width: 6px;
  }

  .staff-dd-list::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 9999px;
  }

  /* Tailwind v2 compatibility helpers for backdrop & modal height */
  .bg-black\/50 {
    background-color: rgba(0, 0, 0, 0.5) !important;
  }

  .bg-black\/60 {
    background-color: rgba(0, 0, 0, 0.6) !important;
  }

  .max-h-\[90vh\] {
    max-height: 90vh !important;
  }

  .max-h-\[92vh\] {
    max-height: 92vh !important;
  }

  .z-\[60\] {
    z-index: 60 !important;
  }
</style>

<script>
  // Sidebar & menu toggles
  function toggleSidebar() {
    const sb = document.getElementById('sidebar');
    if (sb) sb.classList.toggle('-translate-x-full');
  }

  function toggleDropdownMenu(id) {
    const el = document.getElementById(id);
    if (el) el.classList.toggle('hidden');
  }

  // Format angka separator titik "." tiap 3 digit
  function staffFormatNumber(num) {
    const clean = (num === null || num === undefined) ? '' : num.toString().replace(/\D/g, '');
    if (clean === '') return '';
    return clean.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function staffUnformatNumber(str) {
    if (str === null || str === undefined) return '';
    return str.toString().replace(/\./g, '').replace(/[^\d]/g, '');
  }

  function staffFormatRp(num) {
    const val = Math.round(parseFloat(num) || 0);
    return 'Rp ' + val.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  document.addEventListener('input', function(e) {
    if (e.target && e.target.classList.contains('format-number')) {
      const raw = staffUnformatNumber(e.target.value);
      e.target.value = raw !== '' ? staffFormatNumber(raw) : '';
    }
  });

  // Global stores untuk dropdown options agar reaktif di semua dropdown instance
  window.STAFF_DD_STORES = window.STAFF_DD_STORES || {};
  window.STAFF_DD_INSTANCES = window.STAFF_DD_INSTANCES || [];

  function registerStaffDropdownStore(key, items) {
    window.STAFF_DD_STORES[key] = Array.isArray(items) ? items : [];
  }

  function refreshAllStaffDropdowns(storeKey) {
    window.STAFF_DD_INSTANCES.forEach(inst => {
      if (inst.storeKey === storeKey) {
        inst.renderOptions();
      }
    });
  }

  // Tutup dropdown saat klik di luar
  document.addEventListener('click', function(e) {
    window.STAFF_DD_INSTANCES.forEach(inst => {
      if (inst.rootEl && !inst.rootEl.contains(e.target)) {
        inst.closeMenu();
      }
    });
  });

  /**
   * Komponen Dropdown Custom:
   * - Sebelah kiri option: icon edit dan delete
   * - Sebelah kanan option: keterangan option (label)
   * - Option paling bawah: input tipe text ("Tambahan Baru" / "Add Divisi") untuk menambah & menyimpan ke DB
   */
  class StaffCustomDropdown {
    constructor(opts) {
      this.container = (typeof opts.container === 'string') ? document.querySelector(opts.container) : opts.container;
      this.storeKey = opts.storeKey; // 'divisi' | 'gaji_label'
      this.ajaxPrefix = opts.ajaxPrefix; // 'divisi' | 'gaji_label'
      this.inputName = opts.inputName; // misal 'divisi' atau 'label[]'
      this.placeholder = opts.placeholder || '-- Pilih --';
      this.addNewTitle = opts.addNewTitle || 'Tambahan Baru';
      this.addNewPlaceholder = opts.addNewPlaceholder || 'Ketik label baru...';
      this.required = !!opts.required;
      this.value = opts.initialValue || '';
      this.editingId = null;

      this.buildDOM();
      window.STAFF_DD_INSTANCES.push(this);
      this.renderOptions();
    }

    buildDOM() {
      this.container.innerHTML = '';
      this.rootEl = document.createElement('div');
      this.rootEl.className = 'relative w-full';

      this.hiddenInput = document.createElement('input');
      this.hiddenInput.type = 'hidden';
      this.hiddenInput.name = this.inputName;
      this.hiddenInput.value = this.value;
      if (this.required) this.hiddenInput.dataset.staffRequired = '1';

      this.triggerBtn = document.createElement('button');
      this.triggerBtn.type = 'button';
      this.triggerBtn.className = 'w-full flex items-center justify-between px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white hover:border-gray-400 focus:outline-none focus:ring-2 focus:ring-yellow-400 transition text-left';

      this.labelSpan = document.createElement('span');
      this.labelSpan.className = 'truncate';
      this.updateTriggerLabel();

      const chev = document.createElement('span');
      chev.className = 'material-symbols-outlined text-gray-500 text-lg shrink-0 ml-2';
      chev.textContent = 'expand_more';

      this.triggerBtn.appendChild(this.labelSpan);
      this.triggerBtn.appendChild(chev);

      this.triggerBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        const isHidden = this.menuEl.classList.contains('hidden');
        // Tutup instance lain terlebih dahulu
        window.STAFF_DD_INSTANCES.forEach(inst => {
          if (inst !== this) inst.closeMenu();
        });
        if (isHidden) {
          this.menuEl.classList.remove('hidden');
        } else {
          this.menuEl.classList.add('hidden');
        }
      });

      this.menuEl = document.createElement('div');
      this.menuEl.className = 'hidden absolute left-0 right-0 mt-1 bg-white border border-gray-300 rounded-xl shadow-xl z-50 overflow-hidden';

      this.listEl = document.createElement('div');
      this.listEl.className = 'staff-dd-list max-h-52 overflow-y-auto divide-y divide-gray-100';

      // Footer "Add New" option paling bawah
      this.footerEl = document.createElement('div');
      this.footerEl.className = 'p-2.5 bg-gray-50 border-t border-gray-200';
      this.footerEl.addEventListener('click', (e) => e.stopPropagation());

      const footerTitle = document.createElement('div');
      footerTitle.className = 'text-[11px] font-bold uppercase tracking-wider text-gray-600 mb-1.5 flex items-center gap-1';
      footerTitle.innerHTML = `<span class="material-symbols-outlined text-sm text-yellow-600">add_circle</span><span>${this.escapeHtml(this.addNewTitle)}</span>`;

      const footerRow = document.createElement('div');
      footerRow.className = 'flex items-center gap-1.5';

      this.addNewInput = document.createElement('input');
      this.addNewInput.type = 'text';
      this.addNewInput.placeholder = this.addNewPlaceholder;
      this.addNewInput.className = 'flex-1 px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400 bg-white text-gray-800';
      this.addNewInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          this.handleAddNew();
        }
      });

      this.addNewBtn = document.createElement('button');
      this.addNewBtn.type = 'button';
      this.addNewBtn.className = 'px-2.5 py-1.5 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-semibold transition shrink-0';
      this.addNewBtn.textContent = 'Simpan';
      this.addNewBtn.addEventListener('click', () => this.handleAddNew());

      footerRow.appendChild(this.addNewInput);
      footerRow.appendChild(this.addNewBtn);
      this.footerEl.appendChild(footerTitle);
      this.footerEl.appendChild(footerRow);

      this.menuEl.appendChild(this.listEl);
      this.menuEl.appendChild(this.footerEl);

      this.rootEl.appendChild(this.hiddenInput);
      this.rootEl.appendChild(this.triggerBtn);
      this.rootEl.appendChild(this.menuEl);
      this.container.appendChild(this.rootEl);
    }

    escapeHtml(str) {
      const div = document.createElement('div');
      div.textContent = str ?? '';
      return div.innerHTML;
    }

    updateTriggerLabel() {
      if (this.value && this.value.trim() !== '') {
        this.labelSpan.textContent = this.value;
        this.labelSpan.className = 'truncate font-medium text-gray-800';
      } else {
        this.labelSpan.textContent = this.placeholder;
        this.labelSpan.className = 'truncate text-gray-400';
      }
    }

    setValue(val) {
      this.value = val || '';
      this.hiddenInput.value = this.value;
      this.updateTriggerLabel();
      this.renderOptions();
    }

    closeMenu() {
      if (this.menuEl) this.menuEl.classList.add('hidden');
      this.editingId = null;
    }

    renderOptions() {
      const items = window.STAFF_DD_STORES[this.storeKey] || [];
      this.listEl.innerHTML = '';

      if (items.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'px-3 py-3 text-xs text-gray-400 text-center italic';
        empty.textContent = 'Belum ada pilihan. Tambahkan di bawah.';
        this.listEl.appendChild(empty);
        return;
      }

      items.forEach(item => {
        const row = document.createElement('div');
        const isSelected = (this.value === item.nama);
        row.className = 'flex items-center justify-between gap-2 px-3 py-2 text-xs transition ' + (isSelected ? 'bg-yellow-50' : 'hover:bg-gray-50');

        if (this.editingId === item.id) {
          // Mode edit inline option
          const editWrap = document.createElement('div');
          editWrap.className = 'flex items-center gap-1.5 w-full';
          editWrap.addEventListener('click', (e) => e.stopPropagation());

          const inp = document.createElement('input');
          inp.type = 'text';
          inp.value = item.nama;
          inp.className = 'flex-1 px-2 py-1 text-xs border border-blue-400 rounded focus:outline-none focus:ring-1 focus:ring-blue-500 text-gray-800';
          inp.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
              e.preventDefault();
              this.handleUpdateOption(item.id, item.nama, inp.value);
            } else if (e.key === 'Escape') {
              this.editingId = null;
              this.renderOptions();
            }
          });

          const btnSave = document.createElement('button');
          btnSave.type = 'button';
          btnSave.className = 'p-1 rounded bg-blue-600 hover:bg-blue-700 text-white';
          btnSave.title = 'Simpan perubahan';
          btnSave.innerHTML = '<span class="material-symbols-outlined text-xs leading-none">check</span>';
          btnSave.addEventListener('click', () => this.handleUpdateOption(item.id, item.nama, inp.value));

          const btnCancel = document.createElement('button');
          btnCancel.type = 'button';
          btnCancel.className = 'p-1 rounded bg-gray-200 hover:bg-gray-300 text-gray-700';
          btnCancel.title = 'Batal';
          btnCancel.innerHTML = '<span class="material-symbols-outlined text-xs leading-none">close</span>';
          btnCancel.addEventListener('click', () => {
            this.editingId = null;
            this.renderOptions();
          });

          editWrap.appendChild(inp);
          editWrap.appendChild(btnSave);
          editWrap.appendChild(btnCancel);
          row.appendChild(editWrap);
          setTimeout(() => inp.focus(), 10);
        } else {
          // KIRI: Keterangan option (label)
          const leftLabel = document.createElement('div');
          leftLabel.className = 'flex-1 text-left cursor-pointer py-0.5 font-medium truncate ' + (isSelected ? 'text-yellow-700 font-bold' : 'text-gray-800');
          leftLabel.textContent = item.nama;
          leftLabel.addEventListener('click', (e) => {
            e.stopPropagation();
            this.setValue(item.nama);
            this.closeMenu();
          });

          // KANAN: Icon delete & edit
          const rightActions = document.createElement('div');
          rightActions.className = 'flex items-center gap-1 shrink-0';

          const btnDel = document.createElement('button');
          btnDel.type = 'button';
          btnDel.className = 'p-1 rounded hover:bg-red-100 text-red-600 transition';
          btnDel.title = 'Hapus option';
          btnDel.innerHTML = '<span class="material-symbols-outlined text-[15px] leading-none">delete</span>';
          btnDel.addEventListener('click', (e) => {
            e.stopPropagation();
            this.handleDeleteOption(item.id, item.nama);
          });

          const btnEdit = document.createElement('button');
          btnEdit.type = 'button';
          btnEdit.className = 'p-1 rounded hover:bg-blue-100 text-blue-600 transition';
          btnEdit.title = 'Edit option';
          btnEdit.innerHTML = '<span class="material-symbols-outlined text-[15px] leading-none">edit</span>';
          btnEdit.addEventListener('click', (e) => {
            e.stopPropagation();
            this.editingId = item.id;
            this.renderOptions();
          });

          rightActions.appendChild(btnDel);
          rightActions.appendChild(btnEdit);

          row.appendChild(leftLabel);
          row.appendChild(rightActions);
        }

        this.listEl.appendChild(row);
      });
    }

    async handleAddNew() {
      const nama = (this.addNewInput.value || '').trim();
      if (!nama) {
        this.addNewInput.focus();
        return;
      }
      this.addNewBtn.disabled = true;
      try {
        const fd = new FormData();
        fd.append('nama', nama);
        const res = await fetch('?ajax=add_' + this.ajaxPrefix, {
          method: 'POST',
          body: fd
        });
        const data = await res.json();
        if (!data.ok) {
          alert(data.msg || 'Gagal menambahkan data baru.');
          return;
        }
        const store = window.STAFF_DD_STORES[this.storeKey] || [];
        if (!store.some(x => x.id === data.id || x.nama.toLowerCase() === data.nama.toLowerCase())) {
          store.push({
            id: data.id,
            nama: data.nama
          });
          store.sort((a, b) => a.nama.localeCompare(b.nama));
        }
        this.addNewInput.value = '';
        this.setValue(data.nama);
        this.closeMenu();
        refreshAllStaffDropdowns(this.storeKey);
      } catch (err) {
        alert('Terjadi kesalahan jaringan saat menyimpan.');
      } finally {
        this.addNewBtn.disabled = false;
      }
    }

    async handleUpdateOption(id, oldNama, newNama) {
      newNama = (newNama || '').trim();
      if (!newNama) {
        alert('Nama pilihan tidak boleh kosong.');
        return;
      }
      try {
        const fd = new FormData();
        fd.append('id', id);
        fd.append('nama', newNama);
        const res = await fetch('?ajax=update_' + this.ajaxPrefix, {
          method: 'POST',
          body: fd
        });
        const data = await res.json();
        if (!data.ok) {
          alert(data.msg || 'Gagal mengubah pilihan.');
          return;
        }
        const store = window.STAFF_DD_STORES[this.storeKey] || [];
        store.forEach(x => {
          if (x.id === id) x.nama = data.nama;
        });
        store.sort((a, b) => a.nama.localeCompare(b.nama));
        // Update semua instance yang sedang memilih nama lama
        window.STAFF_DD_INSTANCES.forEach(inst => {
          if (inst.storeKey === this.storeKey && inst.value === oldNama) {
            inst.value = data.nama;
            inst.hiddenInput.value = data.nama;
            inst.updateTriggerLabel();
          }
        });
        this.editingId = null;
        refreshAllStaffDropdowns(this.storeKey);
      } catch (err) {
        alert('Terjadi kesalahan saat mengubah pilihan.');
      }
    }

    async handleDeleteOption(id, nama) {
      if (!confirm('Hapus pilihan "' + nama + '" dari daftar?')) return;
      try {
        const fd = new FormData();
        fd.append('id', id);
        const res = await fetch('?ajax=delete_' + this.ajaxPrefix, {
          method: 'POST',
          body: fd
        });
        const data = await res.json();
        if (!data.ok) {
          alert(data.msg || 'Gagal menghapus pilihan.');
          return;
        }
        window.STAFF_DD_STORES[this.storeKey] = (window.STAFF_DD_STORES[this.storeKey] || []).filter(x => x.id !== id);
        window.STAFF_DD_INSTANCES.forEach(inst => {
          if (inst.storeKey === this.storeKey && inst.value === nama) {
            inst.value = '';
            inst.hiddenInput.value = '';
            inst.updateTriggerLabel();
          }
        });
        refreshAllStaffDropdowns(this.storeKey);
      } catch (err) {
        alert('Terjadi kesalahan saat menghapus pilihan.');
      }
    }
  }

  async function saveNewAreaAjax(selectId, inputId, wrapId, btnEl) {
    const sel = document.getElementById(selectId);
    const inp = document.getElementById(inputId);
    const wrap = document.getElementById(wrapId);
    if (!sel || !inp) return;
    const nama = (inp.value || '').trim();
    if (!nama) {
      inp.focus();
      return;
    }
    if (btnEl) btnEl.disabled = true;
    try {
      const fd = new FormData();
      fd.append('nama', nama);
      const res = await fetch('?ajax=add_area', { method: 'POST', body: fd });
      const data = await res.json();
      if (!data.ok) {
        alert(data.msg || 'Gagal menyimpan area baru.');
        return;
      }
      const areaName = data.nama || nama;
      let existingOpt = Array.from(sel.options).find(o => o.value.toLowerCase() === areaName.toLowerCase());
      if (!existingOpt) {
        existingOpt = document.createElement('option');
        existingOpt.value = areaName;
        existingOpt.textContent = areaName;
        const customOpt = Array.from(sel.options).find(o => o.value === '__custom__');
        if (customOpt) {
          sel.insertBefore(existingOpt, customOpt);
        } else {
          sel.appendChild(existingOpt);
        }
      }
      sel.value = existingOpt.value;
      inp.value = '';
      if (wrap) wrap.classList.add('hidden');
    } catch (err) {
      alert('Terjadi kesalahan jaringan saat menyimpan area.');
    } finally {
      if (btnEl) btnEl.disabled = false;
    }
  }
</script>
<?php
if (!function_exists('staff_wa_icon_svg')) {
  function staff_wa_icon_svg(string $classes = 'w-4 h-4'): string
  {
    return '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" class="' . htmlspecialchars($classes, ENT_QUOTES) . '"><path d="M12.031 2c-5.516 0-9.969 4.453-9.969 9.969 0 1.766.453 3.484 1.328 5l-1.406 5.141 5.266-1.375c1.469.797 3.125 1.219 4.781 1.219h.016c5.516 0 9.969-4.453 9.969-9.969S17.547 2 12.031 2zm5.813 14.141c-.25.703-1.438 1.344-2 1.422-.516.078-1.172.109-1.891-.125-.438-.141-1-.328-1.719-.641-3.031-1.313-5-4.375-5.156-4.578-.141-.203-1.234-1.641-1.234-3.125s.781-2.219 1.063-2.516c.281-.297.609-.375.813-.375s.406 0 .578.016c.188.016.438-.078.688.531.25.609.859 2.094.938 2.25.078.156.125.328.031.531-.094.203-.141.328-.297.5-.156.172-.328.391-.469.516-.156.156-.313.328-.141.641.172.313.781 1.297 1.672 2.094 1.156 1.031 2.125 1.359 2.438 1.516.313.156.5.125.688-.078.188-.203.781-.906.984-1.219.203-.313.406-.266.688-.156.281.109 1.797.844 2.109 1s.516.234.594.359c.078.125.078.734-.172 1.438z"/></svg>';
  }
}

/**
 * Render Modal Detail & Edit Gaji + Modal Tambah Tambahan Gaji + Modal Edit Cicilan + Modal Bulk WA
 * (Dipakai bersama oleh data-staff.php dan detail-staff.php)
 */
if (!function_exists('staff_render_gaji_modals')) {
  function staff_render_gaji_modals(string $postUrl, array $gajiLabelsJs, bool $showProfileLink = true): void
  {
    $escUrl = htmlspecialchars($postUrl, ENT_QUOTES);
    $defaultLemburTarif = staff_get_default_lembur_tarif(staff_get_db());
?>
    <!-- MODAL: DETAIL & EDIT GAJI + KASBON -->
    <div id="modalDetailGaji" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-4xl w-full max-w-4xl max-h-[92vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between shrink-0">
          <div>
            <h3 class="text-base font-bold flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-400">receipt_long</span>
              <span>Detail &amp; Edit Gajian &mdash; <span id="detNamaStaff"></span></span>
            </h3>
            <p class="text-xs text-gray-300 mt-0.5" id="detMetaInfo"></p>
          </div>
          <button type="button" onclick="closeDetailGajiModal()" class="text-gray-400 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>

        <form id="detFormDetailGaji" method="POST" action="<?= $escUrl ?>" class="flex flex-col flex-1 min-h-0 overflow-hidden">
          <input type="hidden" name="action" value="update_gaji_periode">
          <input type="hidden" name="id_staff" id="detEditIdStaff" value="0">
          <input type="hidden" name="bulan" id="detEditBulan" value="1">
          <input type="hidden" name="tahun" id="detEditTahun" value="2026">

          <div class="p-6 overflow-y-auto space-y-5 flex-1 min-h-0 text-sm">
            <!-- Ringkasan & Form Edit Gaji Utama + Status Gajian -->
            <div class="bg-gray-50 border border-gray-200 rounded-xl p-4 space-y-4">
              <div class="flex items-center justify-between flex-wrap gap-2">
                <span class="text-xs font-bold uppercase tracking-wider text-gray-600" id="detPeriodeLabel">
                  Rincian &amp; Edit Gaji
                </span>
                <span id="detStatusGajiBadge"></span>
              </div>

              <!-- Input Edit Gaji Utama, Status, Tanggal & Lembur -->
              <div class="bg-white border border-gray-200 rounded-lg p-3.5 space-y-3">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                      Gaji Utama / Pokok (Rp)
                    </label>
                    <input type="text" inputmode="numeric" name="gaji_pokok" id="detEditGajiPokok" required
                      class="format-number w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg font-mono font-bold text-gray-900 focus:outline-none focus:ring-2 focus:ring-yellow-400"
                      oninput="recalcDetLiveTotal()">
                    <span class="text-[10px] text-gray-400 block mt-0.5" id="detPatokanLabel">Patokan: Rp 0</span>
                  </div>

                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Status Gajian</label>
                    <select name="status_gaji" id="detEditStatusGaji" onchange="toggleDetStatusTanggal()"
                      class="w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                      <option value="belum">Belum Gajian</option>
                      <option value="terkirim">Sudah Terkirim</option>
                    </select>
                  </div>

                  <div id="detEditTglWrap">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Gajian</label>
                    <input type="datetime-local" name="tanggal_gajian" id="detEditTanggalGajian"
                      class="w-full px-2.5 py-1.5 text-xs border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                  </div>
                </div>

                <!-- Tombol Toggle Fee Lembur & Fee Kontainer -->
                <div class="pt-3 border-t border-gray-100 flex flex-wrap items-center gap-2">
                  <button type="button" id="btnToggleDetLembur" onclick="toggleDetFeePanel('lembur')"
                    class="px-3 py-1.5 bg-gray-100 hover:bg-blue-50 text-gray-800 border border-gray-300 rounded-lg text-xs font-bold flex items-center gap-1.5 transition">
                    <span class="material-symbols-outlined text-sm text-blue-600">schedule</span>
                    <span>Fee Lembur</span>
                    <span id="detBtnLemburBadge" class="hidden px-1.5 py-0.5 rounded bg-blue-100 text-blue-800 font-mono text-[10px]"></span>
                  </button>
                  <button type="button" id="btnToggleDetKontainer" onclick="toggleDetFeePanel('kontainer')"
                    class="px-3 py-1.5 bg-gray-100 hover:bg-indigo-50 text-gray-800 border border-gray-300 rounded-lg text-xs font-bold flex items-center gap-1.5 transition">
                    <span class="material-symbols-outlined text-sm text-indigo-600">local_shipping</span>
                    <span>Fee Kontainer</span>
                    <span id="detBtnKontainerBadge" class="hidden px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-800 font-mono text-[10px]"></span>
                  </button>
                </div>

                <!-- Panel Input Lembur (Tersembunyi default, tampil saat klik Fee Lembur) -->
                <div id="detLemburPanel" class="hidden pt-3 border-t border-gray-100 grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Lembur (Per Jam)</label>
                    <div class="flex items-center border border-gray-300 rounded-lg overflow-hidden bg-white">
                      <button type="button" onclick="adjustDetLemburJam(-1)"
                        class="px-3 py-1.5 bg-gray-100 hover:bg-red-100 text-gray-800 hover:text-red-700 font-extrabold text-base border-r border-gray-300 transition select-none"
                        title="Kurangi 1 Jam">-</button>
                      <div class="flex-1 flex items-center justify-center px-2 gap-1 bg-white">
                        <input type="number" step="0.5" min="0" name="lembur_jam" id="detEditLemburJam" value="0"
                          oninput="recalcDetLiveTotal()"
                          class="w-14 text-center font-mono font-bold text-sm text-gray-900 focus:outline-none py-1">
                        <span class="text-xs font-semibold text-gray-500">Jam</span>
                      </div>
                      <button type="button" onclick="adjustDetLemburJam(1)"
                        class="px-3 py-1.5 bg-gray-100 hover:bg-green-100 text-gray-800 hover:text-green-700 font-extrabold text-base border-l border-gray-300 transition select-none"
                        title="Tambah 1 Jam">+</button>
                    </div>
                  </div>

                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Tarif Lembur / Jam (Rp)</label>
                    <input type="text" inputmode="numeric" name="lembur_tarif" id="detEditLemburTarif"
                      value="<?= staff_format_num($defaultLemburTarif) ?>"
                      oninput="recalcDetLiveTotal()"
                      class="format-number w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg font-mono text-gray-900 focus:outline-none focus:ring-2 focus:ring-yellow-400">
                  </div>

                  <div class="bg-blue-50 border border-blue-200 rounded-lg px-3 py-1.5 flex flex-col justify-center">
                    <span class="text-[10px] font-semibold uppercase tracking-wider text-blue-700">Total Lembur</span>
                    <span id="detLemburSubtotalText" class="font-mono font-bold text-sm text-blue-900">Rp 0</span>
                  </div>
                </div>

                <!-- Panel Input Fee Kontainer (Tersembunyi default, tampil saat klik Fee Kontainer) -->
                <div id="detKontainerPanel" class="hidden pt-3 border-t border-gray-100 space-y-3">
                  <div id="detKontainerBlocksContainer" class="space-y-3"></div>

                  <div id="detAddKontainerBtnWrap">
                    <button type="button" onclick="addDetKontainerBlock()"
                      class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border-2 border-dashed border-indigo-300 hover:border-indigo-500 text-indigo-700 hover:bg-indigo-50 text-xs font-bold transition w-full justify-center bg-white">
                      <span class="material-symbols-outlined text-sm">add</span>
                      <span>Tambah Fee Kontainer</span>
                    </button>
                  </div>

                  <div class="bg-indigo-50 border border-indigo-200 rounded-lg px-3 py-2 flex items-center justify-between">
                    <span class="text-[11px] font-semibold uppercase tracking-wider text-indigo-700">Total Fee Kontainer</span>
                    <span id="detKontainerSubtotalText" class="font-mono font-bold text-sm text-indigo-900">Rp 0</span>
                  </div>
                </div>
              </div>

              <!-- Rincian Tambahan -->
              <div>
                <div class="flex items-center justify-between mb-1.5">
                  <span class="text-xs font-semibold text-gray-600">Tambahan Gaji (Lembur, Bonus, Tunjangan, dll):</span>
                  <button type="button" id="detBtnTambahDariModal" class="text-xs font-bold text-green-700 hover:underline flex items-center gap-0.5">
                    <span class="material-symbols-outlined text-sm">add_circle</span> Tambah Rincian
                  </button>
                </div>
                <div id="detTambahanList" class="space-y-1.5"></div>
              </div>
            </div>

            <!-- Bagian Kasbon -->
            <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4 space-y-4">
              <div class="flex items-center justify-between flex-wrap gap-2">
                <div>
                  <h4 class="text-xs font-bold uppercase tracking-wider text-yellow-900 flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base text-yellow-700">account_balance_wallet</span>
                    <span>Kasbon Staff</span>
                  </h4>
                  <p class="text-[11px] text-yellow-800 mt-0.5">Terakhir tercatat: <span id="detTanggalKasbon">-</span></p>
                </div>
                <div class="text-right">
                  <span class="text-[11px] text-yellow-800 block">Sisa Kasbon Saat Ini:</span>
                  <span id="detTotalKasbon" class="font-mono text-lg font-extrabold text-red-700"></span>
                </div>
              </div>

              <!-- Input Pembayaran Kasbon: Radio Lunas / Dicicil (otomatis tercatat saat Simpan Perubahan) -->
              <div id="detKasbonActionBox" class="bg-white border border-yellow-200 rounded-lg p-3.5 space-y-3">
                <div class="flex flex-wrap items-center gap-6">
                  <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-gray-800">
                    <input type="radio" name="metode_kasbon" value="lunas" onchange="toggleDetCicilanInput()" class="w-4 h-4 text-green-600">
                    <span>Lunas (Otomatis Rp 0)</span>
                  </label>
                  <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-gray-800">
                    <input type="radio" name="metode_kasbon" value="dicicil" onchange="toggleDetCicilanInput()" class="w-4 h-4 text-yellow-600" checked>
                    <span>Dicicil</span>
                  </label>
                </div>

                <div id="detCicilanInputWrap" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Cicilan (Rp)</label>
                    <input type="text" inputmode="numeric" name="jumlah_cicilan" id="detInputJumlahCicilan"
                      placeholder="Kosongkan jika belum bayar" oninput="recalcDetLiveTotal()"
                      class="format-number w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400 font-mono" />
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Bayar</label>
                    <input type="date" name="tanggal_pelunasan" value="<?= date('Y-m-d') ?>"
                      class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400" />
                  </div>
                </div>
                <p class="text-[11px] text-yellow-700 italic">Pembayaran cicilan atau pelunasan akan memotong Total Gaji periode ini &amp; otomatis tercatat saat menekan <strong>Simpan Perubahan</strong>.</p>
              </div>

              <!-- Rincian pelunasan/cicilan kasbon yang sudah tercatat di periode ini (hanya tampil jika ada) -->
              <div id="detKasbonPeriodNote" class="hidden bg-green-50 border border-green-200 rounded-xl p-3 space-y-2">
                <div class="flex items-center justify-between gap-2 text-xs text-green-900">
                  <div class="flex items-center gap-1.5 font-bold">
                    <span class="material-symbols-outlined text-base text-green-700 leading-none">receipt_long</span>
                    <span>Pelunasan / Cicilan Kasbon Periode Ini</span>
                  </div>
                  <span class="text-[11px] text-green-700">Total Potongan: <strong id="detKasbonPeriodSummaryTotal" class="font-mono">Rp 0</strong></span>
                </div>
                <div id="detKasbonPeriodList" class="space-y-1.5"></div>
              </div>
            </div>

            <!-- Ringkasan Akhir Paling Bawah: Total Gaji Periode Ini (Setelah Tambahan & Potongan Kasbon) -->
            <div class="bg-green-50 border-2 border-green-300 rounded-xl p-4 space-y-2">
              <div class="flex justify-between items-center text-xs text-gray-700">
                <span>Total Pendapatan (Gaji Utama + Lembur + Kontainer + Tambahan)</span>
                <span id="detRingkasanBruto" class="font-mono font-semibold text-gray-900">Rp 0</span>
              </div>
              <div class="flex justify-between items-center text-xs text-red-700">
                <span>Potongan Pembayaran Kasbon Periode Ini</span>
                <span id="detRingkasanPotonganKasbon" class="font-mono font-semibold">Rp 0</span>
              </div>
              <div class="flex justify-between items-center pt-2 border-t-2 border-green-300">
                <span class="font-bold text-gray-900 text-sm">Total Gaji Periode Ini</span>
                <span id="detTotalGaji" class="font-mono text-xl font-extrabold text-green-700">Rp 0</span>
              </div>
            </div>
          </div>

          <div class="px-6 py-3 bg-gray-50 border-t border-gray-200 flex flex-wrap items-center justify-between gap-2 shrink-0">
            <div class="flex items-center gap-3">
              <?php if ($showProfileLink): ?>
                <a id="detLinkFullProfile" href="#" class="text-xs font-semibold text-blue-700 hover:underline flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">open_in_new</span>
                  <span>Profil Staff</span>
                </a>
              <?php endif; ?>
              <a id="detLinkSlipGaji" href="#" target="_blank" class="inline-flex items-center gap-1 px-3 py-1.5 bg-purple-600 hover:bg-purple-700 text-white rounded-lg text-xs font-bold transition">
                <span class="material-symbols-outlined text-sm">description</span>
                <span>Slip Gaji</span>
              </a>
              <button type="button" id="detBtnKirimWa" class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-green-600 hover:bg-green-700 text-white rounded-lg text-xs font-bold transition" title="Kirim Slip Gaji ke WhatsApp">
                <?= staff_wa_icon_svg('w-3.5 h-3.5') ?>
                <span>Kirim WA</span>
              </button>
            </div>
            <div class="flex items-center gap-2">
              <button type="button" onclick="closeDetailGajiModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold transition">
                Tutup
              </button>
              <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-bold flex items-center gap-1.5 transition">
                <span class="material-symbols-outlined text-sm">save</span>
                <span>Simpan Perubahan</span>
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- MODAL: TAMBAH JUMLAH GAJI -->
    <div id="modalTambahGaji" class="hidden fixed inset-0 bg-black/60 z-[60] flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between shrink-0">
          <div>
            <h3 class="text-base font-bold flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-400">add_circle</span>
              <span>Tambah Jumlah Gaji</span>
            </h3>
            <p class="text-xs text-gray-300 mt-0.5">
              Staff: <strong id="tmbNamaStaff"></strong> &bull; Periode <span id="tmbPeriodeText"></span>
            </p>
          </div>
          <button type="button" onclick="closeTambahGajiModal()" class="text-gray-400 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>

        <form method="POST" action="<?= $escUrl ?>" id="formTambahGaji" onsubmit="return handleTambahGajiSubmit(event)" class="flex flex-col flex-1 overflow-hidden">
          <input type="hidden" name="action" value="tambah_tambahan_gaji">
          <input type="hidden" name="bulan" id="tmbBulanInput" value="1">
          <input type="hidden" name="tahun" id="tmbTahunInput" value="2026">
          <input type="hidden" name="id_staff" id="tmbIdStaff" value="0">
          <input type="hidden" name="staff_ids" id="tmbStaffIds" value="">

          <div class="p-6 overflow-y-auto space-y-4 flex-1 text-sm">
            <div id="tambahanBlocksContainer" class="space-y-4"></div>

            <div class="pt-1">
              <button type="button" onclick="addTambahanBlock()" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg border-2 border-dashed border-gray-300 hover:border-yellow-500 text-gray-700 hover:text-gray-900 text-xs font-bold transition w-full justify-center bg-gray-50 hover:bg-yellow-50">
                <span class="material-symbols-outlined text-sm text-green-600">add</span>
                <span>+ tambahan lain</span>
              </button>
            </div>
          </div>

          <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-200 flex items-center justify-end gap-2 shrink-0">
            <button type="button" onclick="closeTambahGajiModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold transition">
              Batal
            </button>
            <button type="submit" id="btnSubmitTambahGaji" class="px-5 py-2 bg-gray-800 hover:bg-yellow-400 text-white hover:text-gray-900 rounded-lg text-xs font-bold transition">
              Simpan Tambahan Gaji
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Hidden Forms -->
    <form id="formHiddenHapusTambahan" method="POST" action="<?= $escUrl ?>" class="hidden">
      <input type="hidden" name="action" value="hapus_tambahan_gaji">
      <input type="hidden" name="bulan" id="delTmbBulan">
      <input type="hidden" name="tahun" id="delTmbTahun">
      <input type="hidden" name="id_staff" id="delTmbIdStaff">
      <input type="hidden" name="id_tambahan" id="delTmbId">
    </form>

    <form id="formHiddenHapusCicilan" method="POST" action="<?= $escUrl ?>" class="hidden">
      <input type="hidden" name="action" value="hapus_cicilan_kasbon">
      <input type="hidden" name="bulan" id="delCclBulan">
      <input type="hidden" name="tahun" id="delCclTahun">
      <input type="hidden" name="id_staff" id="delCclIdStaff">
      <input type="hidden" name="id_riwayat" id="delCclIdRiwayat">
    </form>

    <!-- MODAL: EDIT PELUNASAN / CICILAN KASBON -->
    <div id="modalEditCicilan" style="z-index: 70;" class="hidden fixed inset-0 bg-black bg-opacity-60 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
        <div class="px-5 py-3.5 bg-gray-900 text-white flex items-center justify-between">
          <div>
            <h3 class="text-sm font-bold flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-400 text-base">edit</span>
              <span>Edit Pelunasan / Cicilan Kasbon</span>
            </h3>
            <p class="text-[11px] text-gray-300 mt-0.5">
              Staff: <strong id="editCicilanNamaStaff">-</strong>
            </p>
          </div>
          <button type="button" onclick="closeEditCicilanModal()" class="text-gray-400 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>

        <form method="POST" action="<?= $escUrl ?>" id="formEditCicilan" onsubmit="return handleEditCicilanSubmit(event)" class="p-5 space-y-4 text-sm">
          <input type="hidden" name="action" value="edit_cicilan_kasbon">
          <input type="hidden" name="bulan" id="editCicilanBulan" value="1">
          <input type="hidden" name="tahun" id="editCicilanTahun" value="2026">
          <input type="hidden" name="id_staff" id="editCicilanIdStaff" value="0">
          <input type="hidden" name="id_riwayat" id="editCicilanIdRiwayat" value="0">

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Nominal Pelunasan / Cicilan (Rp)</label>
            <input type="text" inputmode="numeric" name="jumlah_cicilan_edit" id="editCicilanJumlah" required
              class="format-number w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400 font-mono" />
          </div>

          <div>
            <label class="block text-xs font-semibold text-gray-700 mb-1">Tanggal Bayar</label>
            <input type="date" name="tanggal_cicilan_edit" id="editCicilanTanggal" required
              class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-yellow-400" />
          </div>

          <div class="pt-2 border-t border-gray-100 flex items-center justify-end gap-2">
            <button type="button" onclick="closeEditCicilanModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold transition">
              Batal
            </button>
            <button type="submit" id="btnSubmitEditCicilan" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-bold flex items-center gap-1 transition">
              <span class="material-symbols-outlined text-sm">save</span>
              <span>Simpan</span>
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- MODAL BULK KIRIM SLIP GAJI VIA WHATSAPP -->
    <div id="modalBulkWaSlip" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 bg-green-700 text-white flex items-center justify-between shrink-0">
          <div>
            <h3 class="text-base font-bold flex items-center gap-2">
              <?= staff_wa_icon_svg('w-5 h-5') ?>
              <span>Kirim Slip Gaji via WhatsApp (Bulk)</span>
            </h3>
            <p class="text-xs text-green-100 mt-0.5" id="bulkWaSummaryText">0 staff dipilih</p>
          </div>
          <button type="button" onclick="closeBulkWaSlipModal()" class="text-green-100 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>

        <div class="p-5 overflow-y-auto space-y-4 flex-1 text-sm">
          <div class="bg-green-50 border border-green-200 rounded-xl p-3 flex flex-wrap items-center justify-between gap-3 text-xs text-green-900">
            <span>Klik tombol <strong>Kirim</strong> per staff atau gunakan tombol <strong>Kirim Berikutnya</strong> untuk membuka chat WhatsApp secara berurutan tanpa diblokir browser.</span>
            <button type="button" id="btnSendNextWa" onclick="sendNextUnsentWa()"
              class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg font-bold shadow-sm transition shrink-0">
              <?= staff_wa_icon_svg('w-3.5 h-3.5') ?>
              <span>Kirim Berikutnya</span>
            </button>
          </div>

          <div id="bulkWaListContainer" class="divide-y divide-gray-200 border border-gray-200 rounded-xl overflow-hidden bg-white"></div>
        </div>

        <div class="px-6 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between shrink-0">
          <span class="text-xs text-gray-500" id="bulkWaProgressText">0 / 0 dibuka</span>
          <button type="button" onclick="closeBulkWaSlipModal()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-bold">
            Tutup
          </button>
        </div>
      </div>
    </div>

    <script>
      registerStaffDropdownStore('gaji_label', <?= staff_json_encode($gajiLabelsJs, '[]') ?>);
      const DEFAULT_LEMBUR_TARIF = <?= (float)$defaultLemburTarif ?>;
      const DEFAULT_KONTAINER_TARIF_20 = 250000;
      const DEFAULT_KONTAINER_TARIF_40 = 500000;
      let activeModalTotalTambahan = 0;
      let activeModalPotonganKasbon = 0;
      let activeModalTotalKasbon = 0;
      let activeModalBulan = 1;
      let activeModalTahun = 2026;
      let activeDetailDataObj = null;
      let tmbKeepDetailOpen = false;
      let detailNeedsBgReload = false;

      function staffEscHtml(str) {
        const div = document.createElement('div');
        div.textContent = str ?? '';
        return div.innerHTML;
      }

      function toggleDetFeePanel(which, forceOpen) {
        const lemburPanel = document.getElementById('detLemburPanel');
        const kontainerPanel = document.getElementById('detKontainerPanel');
        const btnLembur = document.getElementById('btnToggleDetLembur');
        const btnKontainer = document.getElementById('btnToggleDetKontainer');
        if (which === 'lembur' && lemburPanel) {
          const willShow = (typeof forceOpen === 'boolean') ? forceOpen : lemburPanel.classList.contains('hidden');
          lemburPanel.classList.toggle('hidden', !willShow);
          if (btnLembur) {
            btnLembur.classList.toggle('bg-blue-50', willShow);
            btnLembur.classList.toggle('border-blue-400', willShow);
            btnLembur.classList.toggle('bg-gray-100', !willShow);
            btnLembur.classList.toggle('border-gray-300', !willShow);
          }
        } else if (which === 'kontainer' && kontainerPanel) {
          const willShow = (typeof forceOpen === 'boolean') ? forceOpen : kontainerPanel.classList.contains('hidden');
          kontainerPanel.classList.toggle('hidden', !willShow);
          if (btnKontainer) {
            btnKontainer.classList.toggle('bg-indigo-50', willShow);
            btnKontainer.classList.toggle('border-indigo-400', willShow);
            btnKontainer.classList.toggle('bg-gray-100', !willShow);
            btnKontainer.classList.toggle('border-gray-300', !willShow);
          }
        }
      }

      function resetDetFeePanels() {
        const lemburPanel = document.getElementById('detLemburPanel');
        const kontainerPanel = document.getElementById('detKontainerPanel');
        const btnLembur = document.getElementById('btnToggleDetLembur');
        const btnKontainer = document.getElementById('btnToggleDetKontainer');
        if (lemburPanel) lemburPanel.classList.add('hidden');
        if (kontainerPanel) kontainerPanel.classList.add('hidden');
        if (btnLembur) {
          btnLembur.classList.remove('bg-blue-50', 'border-blue-400');
          btnLembur.classList.add('bg-gray-100', 'border-gray-300');
        }
        if (btnKontainer) {
          btnKontainer.classList.remove('bg-indigo-50', 'border-indigo-400');
          btnKontainer.classList.add('bg-gray-100', 'border-gray-300');
        }
      }

      let detKontainerBlocks = [{ ukuran: '20', tarif: DEFAULT_KONTAINER_TARIF_20, jumlah: 0 }];

      function defaultTarifForFeet(uk) {
        return String(uk) === '40' ? DEFAULT_KONTAINER_TARIF_40 : DEFAULT_KONTAINER_TARIF_20;
      }

      function renderDetKontainerBlocks() {
        const wrap = document.getElementById('detKontainerBlocksContainer');
        const addBtnWrap = document.getElementById('detAddKontainerBtnWrap');
        if (!wrap) return;

        wrap.innerHTML = detKontainerBlocks.map((blk, idx) => {
          const radioName = `det_kontainer_radio_${idx}`;
          const isSecond = (idx > 0);
          const subAmt = Math.round((parseInt(blk.jumlah || 0, 10) || 0) * (parseFloat(blk.tarif || 0) || 0));

          let radiosHtml = '';
          if (!isSecond) {
            radiosHtml = `
              <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-gray-800 text-xs">
                <input type="radio" name="${radioName}" value="20" ${blk.ukuran === '20' ? 'checked' : ''} onchange="selectDetKontainerBlockFeet(${idx}, '20')" class="w-4 h-4 text-indigo-600">
                <span>20 Feet</span>
              </label>
              <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-gray-800 text-xs">
                <input type="radio" name="${radioName}" value="40" ${blk.ukuran === '40' ? 'checked' : ''} onchange="selectDetKontainerBlockFeet(${idx}, '40')" class="w-4 h-4 text-indigo-600">
                <span>40 Feet</span>
              </label>
            `;
          } else {
            // Blok kedua hanya menampilkan ukuran kontainer yang belum dipilih pada blok pertama
            radiosHtml = `
              <label class="inline-flex items-center gap-1.5 cursor-pointer font-semibold text-indigo-800 text-xs">
                <input type="radio" name="${radioName}" value="${blk.ukuran}" checked class="w-4 h-4 text-indigo-600">
                <span>${blk.ukuran} Feet</span>
              </label>
            `;
          }

          return `
            <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg space-y-2.5">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-4">
                  <span class="text-xs font-semibold text-gray-700">Ukuran Kontainer:</span>
                  ${radiosHtml}
                  <input type="hidden" name="kontainer_ukuran_items[]" value="${blk.ukuran}">
                </div>
                ${isSecond ? `
                  <button type="button" onclick="removeDetKontainerBlock(${idx})" class="text-xs text-red-600 hover:underline font-semibold inline-flex items-center gap-0.5">
                    <span class="material-symbols-outlined text-sm">close</span> Hapus
                  </button>
                ` : ''}
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div>
                  <label class="block text-xs font-semibold text-gray-700 mb-1">Fee per Kontainer (Rp)</label>
                  <input type="text" inputmode="numeric" name="kontainer_tarif_items[]" id="detKontainerTarif_${idx}"
                    value="${staffFormatNumber(Math.round(blk.tarif || defaultTarifForFeet(blk.ukuran)))}"
                    oninput="onDetKontainerTarifInput(${idx}, this)"
                    class="format-number w-full px-3 py-1.5 text-sm border border-gray-300 rounded-lg bg-white font-mono text-gray-900 focus:outline-none focus:ring-2 focus:ring-yellow-400">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah Kontainer</label>
                  <div class="flex items-center border border-gray-300 rounded-lg overflow-hidden bg-white">
                    <button type="button" onclick="adjustDetKontainerBlockJumlah(${idx}, -1)"
                      class="px-3 py-1.5 bg-gray-100 hover:bg-red-100 text-gray-800 hover:text-red-700 font-extrabold text-base border-r border-gray-300 transition select-none"
                      title="Kurangi 1 Kontainer">-</button>
                    <div class="flex-1 flex items-center justify-center px-2 gap-1 bg-white">
                      <input type="number" step="1" min="0" name="kontainer_jumlah_items[]" id="detKontainerJumlah_${idx}" value="${parseInt(blk.jumlah || 0, 10) || 0}"
                        oninput="onDetKontainerJumlahInput(${idx}, this)"
                        class="w-12 text-center font-mono font-bold text-sm text-gray-900 focus:outline-none py-1">
                      <span class="text-[11px] font-semibold text-gray-500">Unit</span>
                    </div>
                    <button type="button" onclick="adjustDetKontainerBlockJumlah(${idx}, 1)"
                      class="px-3 py-1.5 bg-gray-100 hover:bg-green-100 text-gray-800 hover:text-green-700 font-extrabold text-base border-l border-gray-300 transition select-none"
                      title="Tambah 1 Kontainer">+</button>
                  </div>
                </div>
                <div class="bg-white border border-indigo-200 rounded-lg px-3 py-1.5 flex flex-col justify-center">
                  <span class="text-[10px] font-semibold uppercase tracking-wider text-indigo-700">Subtotal ${blk.ukuran} Feet</span>
                  <span id="detKontainerBlkSub_${idx}" class="font-mono font-bold text-sm text-indigo-900">${staffFormatRp(subAmt)}</span>
                </div>
              </div>
            </div>
          `;
        }).join('');

        if (addBtnWrap) {
          addBtnWrap.classList.toggle('hidden', detKontainerBlocks.length >= 2);
        }
      }

      function selectDetKontainerBlockFeet(idx, newSize) {
        if (!detKontainerBlocks[idx]) return;
        detKontainerBlocks[idx].ukuran = (newSize === '40') ? '40' : '20';
        detKontainerBlocks[idx].tarif = defaultTarifForFeet(detKontainerBlocks[idx].ukuran);
        if (detKontainerBlocks.length === 2 && idx === 0) {
          const otherSize = (detKontainerBlocks[0].ukuran === '40') ? '20' : '40';
          if (detKontainerBlocks[1].ukuran !== otherSize) {
            detKontainerBlocks[1].ukuran = otherSize;
            detKontainerBlocks[1].tarif = defaultTarifForFeet(otherSize);
          }
        }
        renderDetKontainerBlocks();
        recalcDetLiveTotal();
      }

      function addDetKontainerBlock() {
        if (detKontainerBlocks.length >= 2) return;
        const firstSize = detKontainerBlocks[0]?.ukuran || '20';
        const remainingSize = (firstSize === '20') ? '40' : '20';
        detKontainerBlocks.push({
          ukuran: remainingSize,
          tarif: defaultTarifForFeet(remainingSize),
          jumlah: 0
        });
        renderDetKontainerBlocks();
        recalcDetLiveTotal();
      }

      function removeDetKontainerBlock(idx) {
        if (detKontainerBlocks.length <= 1) return;
        detKontainerBlocks.splice(idx, 1);
        renderDetKontainerBlocks();
        recalcDetLiveTotal();
      }

      function onDetKontainerTarifInput(idx, el) {
        if (!detKontainerBlocks[idx]) return;
        detKontainerBlocks[idx].tarif = parseFloat(staffUnformatNumber(el.value) || '0');
        recalcDetLiveTotal();
      }

      function onDetKontainerJumlahInput(idx, el) {
        if (!detKontainerBlocks[idx]) return;
        detKontainerBlocks[idx].jumlah = Math.max(0, parseInt(el.value || '0', 10) || 0);
        recalcDetLiveTotal();
      }

      function adjustDetKontainerBlockJumlah(idx, delta) {
        if (!detKontainerBlocks[idx]) return;
        const inp = document.getElementById(`detKontainerJumlah_${idx}`);
        const cur = inp ? (parseInt(inp.value || '0', 10) || 0) : (parseInt(detKontainerBlocks[idx].jumlah || 0, 10) || 0);
        const next = Math.max(0, cur + delta);
        detKontainerBlocks[idx].jumlah = next;
        if (inp) inp.value = next;
        recalcDetLiveTotal();
      }

      function adjustDetLemburJam(delta) {
        const inp = document.getElementById('detEditLemburJam');
        if (!inp) return;
        const cur = parseFloat(inp.value || '0') || 0;
        const next = Math.max(0, Math.round((cur + delta) * 100) / 100);
        inp.value = next;
        recalcDetLiveTotal();
      }

      function recalcDetLiveTotal() {
        const valPokok = parseFloat(staffUnformatNumber(document.getElementById('detEditGajiPokok').value) || '0');
        const jam = Math.max(0, parseFloat(document.getElementById('detEditLemburJam')?.value || '0') || 0);
        const tarif = parseFloat(staffUnformatNumber(document.getElementById('detEditLemburTarif')?.value || '0') || '0');
        const lemburSub = Math.round(jam * tarif);
        const lemburEl = document.getElementById('detLemburSubtotalText');
        if (lemburEl) lemburEl.textContent = staffFormatRp(lemburSub);

        let kontainerSub = 0;
        detKontainerBlocks.forEach((blk, idx) => {
          const blkJml = Math.max(0, parseInt(blk.jumlah || 0, 10) || 0);
          const blkTrf = Math.max(0, parseFloat(blk.tarif || 0) || 0);
          const blkSub = Math.round(blkJml * blkTrf);
          kontainerSub += blkSub;
          const blkEl = document.getElementById(`detKontainerBlkSub_${idx}`);
          if (blkEl) blkEl.textContent = staffFormatRp(blkSub);
        });
        const kontainerEl = document.getElementById('detKontainerSubtotalText');
        if (kontainerEl) kontainerEl.textContent = staffFormatRp(kontainerSub);

        const lemburBadge = document.getElementById('detBtnLemburBadge');
        if (lemburBadge) {
          if (lemburSub > 0) {
            lemburBadge.textContent = '+' + staffFormatRp(lemburSub);
            lemburBadge.classList.remove('hidden');
          } else {
            lemburBadge.classList.add('hidden');
          }
        }
        const kontainerBadge = document.getElementById('detBtnKontainerBadge');
        if (kontainerBadge) {
          if (kontainerSub > 0) {
            kontainerBadge.textContent = '+' + staffFormatRp(kontainerSub);
            kontainerBadge.classList.remove('hidden');
          } else {
            kontainerBadge.classList.add('hidden');
          }
        }

        const bruto = valPokok + lemburSub + kontainerSub + activeModalTotalTambahan;
        let newKasbonPay = 0;
        const kbBox = document.getElementById('detKasbonActionBox');
        if (kbBox && !kbBox.classList.contains('hidden') && activeModalTotalKasbon > 0) {
          const metode = kbBox.querySelector('input[name="metode_kasbon"]:checked')?.value || 'dicicil';
          if (metode === 'lunas') {
            newKasbonPay = activeModalTotalKasbon;
          } else {
            const rawCicil = parseFloat(staffUnformatNumber(document.getElementById('detInputJumlahCicilan')?.value || '0') || '0');
            newKasbonPay = Math.min(Math.max(0, rawCicil), activeModalTotalKasbon);
          }
        }
        const totalPotongan = activeModalPotonganKasbon + newKasbonPay;
        const netTotal = Math.max(0, bruto - totalPotongan);

        const brutoEl = document.getElementById('detRingkasanBruto');
        if (brutoEl) brutoEl.textContent = staffFormatRp(bruto);
        const potEl = document.getElementById('detRingkasanPotonganKasbon');
        if (potEl) potEl.textContent = totalPotongan > 0 ? '-' + staffFormatRp(totalPotongan) : 'Rp 0';
        document.getElementById('detTotalGaji').textContent = staffFormatRp(netTotal);
      }

      function toggleDetStatusTanggal() {
        const st = document.getElementById('detEditStatusGaji').value;
        const wrap = document.getElementById('detEditTglWrap');
        const inp = document.getElementById('detEditTanggalGajian');
        if (st === 'terkirim') {
          wrap.classList.remove('opacity-40', 'pointer-events-none');
          if (!inp.value) {
            const now = new Date();
            const pad = n => String(n).padStart(2, '0');
            inp.value = `${now.getFullYear()}-${pad(now.getMonth()+1)}-${pad(now.getDate())}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
          }
        } else {
          wrap.classList.add('opacity-40', 'pointer-events-none');
        }
      }

      function renderDetTambahanList(data) {
        const tmbWrap = document.getElementById('detTambahanList');
        if (!tmbWrap || !data) return;
        if (!data.tambahan_items || data.tambahan_items.length === 0) {
          tmbWrap.innerHTML = `<div class="text-xs text-gray-400 italic py-1">Tidak ada tambahan gaji periode ini.</div>`;
        } else {
          tmbWrap.innerHTML = data.tambahan_items.map(item => `
                <div class="flex items-center justify-between bg-white px-3 py-1.5 rounded-lg border border-gray-200 text-xs">
                  <div>
                    <span class="font-semibold text-gray-800">${staffEscHtml(item.label)}</span>
                    ${item.keterangan ? `<span class="text-gray-400 ml-1">(${staffEscHtml(item.keterangan)})</span>` : ''}
                  </div>
                  <div class="flex items-center gap-2">
                    <span class="font-mono font-bold text-green-700">+${staffFormatRp(item.jumlah)}</span>
                    <button type="button" onclick="hapusTambahanItem(${data.id}, ${item.id}, ${data.bulan}, ${data.tahun}, '${staffEscHtml(item.label)}')" class="text-red-500 hover:text-red-700" title="Hapus tambahan ini">
                      <span class="material-symbols-outlined text-sm leading-none">delete</span>
                    </button>
                  </div>
                </div>
              `).join('');
        }
      }

      function openDetailGajiByObj(data) {
        if (!data) return;
        activeDetailDataObj = data;
        activeModalTotalTambahan = parseFloat(data.total_tambahan || 0);
        activeModalPotonganKasbon = parseFloat(data.potongan_kasbon || 0);
        activeModalTotalKasbon = parseFloat(data.total_kasbon || 0);
        activeModalBulan = data.bulan;
        activeModalTahun = data.tahun;

        document.getElementById('detNamaStaff').textContent = data.nama;
        document.getElementById('detMetaInfo').textContent = `Divisi: ${data.divisi} | Area: ${data.area}` + (data.jabatan && data.jabatan !== '-' ? ` | Jabatan: ${data.jabatan}` : '');
        document.getElementById('detPeriodeLabel').textContent = `Rincian & Edit Gaji (${data.bulan_label})`;

        document.getElementById('detEditIdStaff').value = data.id;
        document.getElementById('detEditBulan').value = data.bulan;
        document.getElementById('detEditTahun').value = data.tahun;
        document.getElementById('detEditGajiPokok').value = staffFormatNumber(Math.round(data.gaji_pokok));
        document.getElementById('detPatokanLabel').textContent = 'Patokan Profil: ' + staffFormatRp(data.gaji_patokan || data.gaji_pokok) + (data.is_custom_pokok ? ' (Diedit)' : '');

        const lemburJamInp = document.getElementById('detEditLemburJam');
        const lemburTarifInp = document.getElementById('detEditLemburTarif');
        if (lemburJamInp) {
          const jVal = parseFloat(data.lembur_jam || 0);
          lemburJamInp.value = Number.isInteger(jVal) ? jVal : jVal;
        }
        if (lemburTarifInp) {
          const tVal = parseFloat(data.lembur_tarif || 0);
          lemburTarifInp.value = staffFormatNumber(Math.round(tVal > 0 ? tVal : DEFAULT_LEMBUR_TARIF));
        }

        // Set Fee Kontainer values (panel tetap tersembunyi sampai tombol Fee Kontainer diklik)
        let k20J = parseInt(data.kontainer_20_jumlah || 0, 10) || 0;
        let k20T = parseFloat(data.kontainer_20_tarif || 0) || 0;
        let k40J = parseInt(data.kontainer_40_jumlah || 0, 10) || 0;
        let k40T = parseFloat(data.kontainer_40_tarif || 0) || 0;
        if (k20J === 0 && k40J === 0 && parseInt(data.kontainer_jumlah || 0, 10) > 0) {
          if (String(data.kontainer_ukuran || '20') === '40') {
            k40J = parseInt(data.kontainer_jumlah || 0, 10) || 0;
            k40T = parseFloat(data.kontainer_tarif || 0) || DEFAULT_KONTAINER_TARIF_40;
          } else {
            k20J = parseInt(data.kontainer_jumlah || 0, 10) || 0;
            k20T = parseFloat(data.kontainer_tarif || 0) || DEFAULT_KONTAINER_TARIF_20;
          }
        }
        if (k20J > 0 && k40J > 0) {
          detKontainerBlocks = [
            { ukuran: '20', tarif: k20T > 0 ? k20T : DEFAULT_KONTAINER_TARIF_20, jumlah: k20J },
            { ukuran: '40', tarif: k40T > 0 ? k40T : DEFAULT_KONTAINER_TARIF_40, jumlah: k40J }
          ];
        } else if (k40J > 0) {
          detKontainerBlocks = [
            { ukuran: '40', tarif: k40T > 0 ? k40T : DEFAULT_KONTAINER_TARIF_40, jumlah: k40J }
          ];
        } else {
          detKontainerBlocks = [
            { ukuran: '20', tarif: k20T > 0 ? k20T : DEFAULT_KONTAINER_TARIF_20, jumlah: k20J }
          ];
        }
        renderDetKontainerBlocks();
        resetDetFeePanels();
        if (parseFloat(data.lembur_jam || 0) > 0 || parseFloat(data.lembur_total || 0) > 0) {
          toggleDetFeePanel('lembur', true);
        }
        if (k20J > 0 || k40J > 0 || parseInt(data.kontainer_jumlah || 0, 10) > 0 || parseFloat(data.kontainer_total || 0) > 0) {
          toggleDetFeePanel('kontainer', true);
        }
        recalcDetLiveTotal();

        document.getElementById('detEditStatusGaji').value = data.status_gaji === 'terkirim' ? 'terkirim' : 'belum';
        document.getElementById('detEditTanggalGajian').value = data.tanggal_gajian_iso || '';
        toggleDetStatusTanggal();

        const profLink = document.getElementById('detLinkFullProfile');
        if (profLink) profLink.href = 'detail-staff?id=' + data.id;

        const slipLink = document.getElementById('detLinkSlipGaji');
        if (slipLink) slipLink.href = `slip-gaji?id_staff=${data.id}&bulan=${data.bulan}&tahun=${data.tahun}`;

        const waBtn = document.getElementById('detBtnKirimWa');
        if (waBtn) {
          waBtn.onclick = function() {
            openSingleWaSlip(data);
          };
        }

        document.getElementById('detBtnTambahDariModal').onclick = function() {
          openTambahGajiModal(data.id, data.nama, data.bulan, data.tahun, data.bulan_label, true);
        };

        const statusBadge = document.getElementById('detStatusGajiBadge');
        if (data.status_gaji === 'terkirim') {
          statusBadge.innerHTML = `<span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-bold bg-green-100 text-green-700"><span class="material-symbols-outlined text-xs">check_circle</span> Terkirim (${staffEscHtml(data.tanggal_gajian)})</span>`;
        } else {
          statusBadge.innerHTML = `<span class="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-gray-200 text-gray-700">Belum Gajian</span>`;
        }

        // Tambahan items
        renderDetTambahanList(data);

        // Kasbon
        document.getElementById('detTanggalKasbon').textContent = data.tanggal_kasbon || '-';
        const kbEl = document.getElementById('detTotalKasbon');
        kbEl.textContent = staffFormatRp(data.total_kasbon);
        kbEl.className = 'font-mono text-lg font-extrabold ' + (data.total_kasbon > 0 ? 'text-red-700' : 'text-green-700');

        const kbBox = document.getElementById('detKasbonActionBox');
        const kbInputs = kbBox ? kbBox.querySelectorAll('input') : [];
        if (data.total_kasbon > 0) {
          kbBox.classList.remove('hidden');
          kbInputs.forEach(el => {
            el.disabled = false;
          });
          document.getElementById('detInputJumlahCicilan').value = '';
          const radioDicicil = kbBox.querySelector('input[name="metode_kasbon"][value="dicicil"]');
          if (radioDicicil) radioDicicil.checked = true;
          toggleDetCicilanInput();
        } else {
          kbBox.classList.add('hidden');
          kbInputs.forEach(el => {
            el.disabled = true;
          });
          recalcDetLiveTotal();
        }

        renderDetKasbonNote(data);

        document.getElementById('modalDetailGaji').classList.remove('hidden');
      }

      function renderDetKasbonNote(data) {
        const noteBox = document.getElementById('detKasbonPeriodNote');
        const listEl = document.getElementById('detKasbonPeriodList');
        const totalEl = document.getElementById('detKasbonPeriodSummaryTotal');
        if (!noteBox || !listEl) return;

        const periodPayItems = (data.kasbon_history || []).filter(h => {
          if (h.jenis !== 'cicilan' && h.jenis !== 'lunas') return false;
          const matchExplicit = (h.bulan_gaji !== null && h.bulan_gaji !== undefined && parseInt(h.bulan_gaji, 10) === parseInt(data.bulan, 10) && parseInt(h.tahun_gaji, 10) === parseInt(data.tahun, 10));
          const matchLegacyLabel = ((h.bulan_gaji === null || h.bulan_gaji === undefined) && data.bulan_label && String(h.keterangan || '').includes(data.bulan_label));
          return matchExplicit || matchLegacyLabel;
        });

        if (periodPayItems.length === 0) {
          noteBox.classList.add('hidden');
          listEl.innerHTML = '';
          if (totalEl) totalEl.textContent = 'Rp 0';
          return;
        }

        const total = periodPayItems.reduce((s, h) => s + parseFloat(h.jumlah || 0), 0);
        if (totalEl) totalEl.textContent = '-' + staffFormatRp(total);

        listEl.innerHTML = periodPayItems.map(h => {
          const isLunas = h.jenis === 'lunas';
          const badge = isLunas
            ? `<span class="inline-block px-1.5 py-0.5 rounded bg-green-200 text-green-900 font-bold text-[10px] uppercase">Lunas</span>`
            : `<span class="inline-block px-1.5 py-0.5 rounded bg-yellow-200 text-yellow-900 font-bold text-[10px] uppercase">Cicilan</span>`;
          const ketPart = h.keterangan ? `<span class="text-gray-500 text-[11px] truncate">${staffEscHtml(h.keterangan)}</span>` : '';
          return `
            <div class="flex flex-wrap items-center justify-between gap-2 bg-white px-3 py-2 rounded-lg border border-green-200 text-xs">
              <div class="flex items-center gap-2 min-w-0 flex-1">
                ${badge}
                <span class="text-gray-600 font-medium shrink-0">${staffEscHtml(h.tanggal_fmt || '-')}</span>
                ${ketPart}
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <span class="font-mono font-bold text-red-700">-${staffFormatRp(h.jumlah)}</span>
                <button type="button" onclick="openEditCicilanModal(${h.id}, ${parseFloat(h.jumlah || 0)}, '${staffEscHtml(h.tanggal || '')}')"
                  class="inline-flex items-center gap-0.5 px-2 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded text-[11px] font-semibold transition"
                  title="Edit pelunasan/cicilan ini">
                  <span class="material-symbols-outlined text-xs leading-none">edit</span>
                  <span>Edit</span>
                </button>
                <button type="button" onclick="hapusCicilanItem(${data.id}, ${h.id}, ${parseFloat(h.jumlah || 0)}, '${staffEscHtml(h.tanggal_fmt || '')}', ${data.bulan}, ${data.tahun})"
                  class="inline-flex items-center gap-0.5 px-2 py-1 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded text-[11px] font-semibold transition"
                  title="Hapus pelunasan/cicilan ini">
                  <span class="material-symbols-outlined text-xs leading-none">delete</span>
                  <span>Hapus</span>
                </button>
              </div>
            </div>
          `;
        }).join('');

        noteBox.classList.remove('hidden');
      }

      function refreshKasbonStateInDetailModal(res) {
        if (!res || !activeDetailDataObj) return;
        activeDetailDataObj.total_kasbon = parseFloat(res.total_kasbon || 0);
        activeDetailDataObj.tanggal_kasbon = res.tanggal_kasbon || '-';
        activeDetailDataObj.potongan_kasbon = parseFloat(res.potongan_kasbon || 0);
        activeDetailDataObj.kasbon_history = res.kasbon_history || [];

        activeModalTotalKasbon = activeDetailDataObj.total_kasbon;
        activeModalPotonganKasbon = activeDetailDataObj.potongan_kasbon;

        document.getElementById('detTanggalKasbon').textContent = activeDetailDataObj.tanggal_kasbon || '-';
        const kbEl = document.getElementById('detTotalKasbon');
        if (kbEl) {
          kbEl.textContent = staffFormatRp(activeDetailDataObj.total_kasbon);
          kbEl.className = 'font-mono text-lg font-extrabold ' + (activeDetailDataObj.total_kasbon > 0 ? 'text-red-700' : 'text-green-700');
        }

        const kbBox = document.getElementById('detKasbonActionBox');
        const kbInputs = kbBox ? kbBox.querySelectorAll('input') : [];
        if (kbBox) {
          if (activeDetailDataObj.total_kasbon > 0) {
            kbBox.classList.remove('hidden');
            kbInputs.forEach(el => {
              el.disabled = false;
            });
            document.getElementById('detInputJumlahCicilan').value = '';
            toggleDetCicilanInput();
          } else {
            kbBox.classList.add('hidden');
            kbInputs.forEach(el => {
              el.disabled = true;
            });
          }
        }

        renderDetKasbonNote(activeDetailDataObj);
        recalcDetLiveTotal();
        detailNeedsBgReload = true;
      }

      function openEditCicilanModal(idRiwayat, jumlah, tanggal) {
        if (!activeDetailDataObj) return;
        document.getElementById('editCicilanNamaStaff').textContent = activeDetailDataObj.nama || '-';
        document.getElementById('editCicilanBulan').value = activeDetailDataObj.bulan || activeModalBulan;
        document.getElementById('editCicilanTahun').value = activeDetailDataObj.tahun || activeModalTahun;
        document.getElementById('editCicilanIdStaff').value = activeDetailDataObj.id || 0;
        document.getElementById('editCicilanIdRiwayat').value = idRiwayat;
        document.getElementById('editCicilanJumlah').value = staffFormatNumber(Math.round(parseFloat(jumlah || 0)));
        document.getElementById('editCicilanTanggal').value = tanggal || new Date().toISOString().slice(0, 10);
        document.getElementById('modalEditCicilan').classList.remove('hidden');
      }

      function closeEditCicilanModal() {
        document.getElementById('modalEditCicilan').classList.add('hidden');
      }

      function handleEditCicilanSubmit(e) {
        if (e) e.preventDefault();
        const form = document.getElementById('formEditCicilan');
        const btn = document.getElementById('btnSubmitEditCicilan');
        if (!form) return false;

        const fd = new FormData(form);
        if (btn) {
          btn.disabled = true;
          btn.classList.add('opacity-60');
        }
        postDetailAjax(fd)
          .then(res => {
            if (!res || !res.ok) {
              alert((res && res.msg) ? res.msg : 'Gagal memperbarui data pelunasan kasbon.');
              return;
            }
            refreshKasbonStateInDetailModal(res);
            closeEditCicilanModal();
          })
          .catch(() => alert('Terjadi kesalahan jaringan saat menyimpan perubahan kasbon.'))
          .finally(() => {
            if (btn) {
              btn.disabled = false;
              btn.classList.remove('opacity-60');
            }
          });
        return false;
      }

      function hapusCicilanItem(idStaff, idRiwayat, jumlah, tglFmt, bulan, tahun) {
        if (!confirm(`Hapus pelunasan/cicilan kasbon sebesar ${staffFormatRp(jumlah)} (${tglFmt})?\nSaldo kasbon staff & total gaji periode ini akan disesuaikan otomatis.`)) return;
        const detailOpen = !document.getElementById('modalDetailGaji').classList.contains('hidden');
        if (!detailOpen) {
          document.getElementById('delCclIdStaff').value = idStaff;
          document.getElementById('delCclIdRiwayat').value = idRiwayat;
          document.getElementById('delCclBulan').value = bulan;
          document.getElementById('delCclTahun').value = tahun;
          document.getElementById('formHiddenHapusCicilan').submit();
          return;
        }
        const fd = new FormData();
        fd.append('action', 'hapus_cicilan_kasbon');
        fd.append('id_staff', idStaff);
        fd.append('id_riwayat', idRiwayat);
        fd.append('bulan', bulan);
        fd.append('tahun', tahun);
        postDetailAjax(fd)
          .then(res => {
            if (!res || !res.ok) {
              alert((res && res.msg) ? res.msg : 'Gagal menghapus pelunasan/cicilan kasbon.');
              return;
            }
            refreshKasbonStateInDetailModal(res);
          })
          .catch(() => alert('Terjadi kesalahan jaringan saat menghapus pelunasan kasbon.'));
      }

      function closeDetailGajiModal() {
        document.getElementById('modalDetailGaji').classList.add('hidden');
        if (detailNeedsBgReload) {
          detailNeedsBgReload = false;
          window.location.reload();
        }
      }

      function toggleDetCicilanInput() {
        const checked = document.querySelector('#detKasbonActionBox input[name="metode_kasbon"]:checked')?.value || 'dicicil';
        const wrap = document.getElementById('detCicilanInputWrap');
        const inp = document.getElementById('detInputJumlahCicilan');
        if (inp) inp.required = false;
        if (checked === 'lunas') {
          wrap.classList.add('hidden');
        } else {
          wrap.classList.remove('hidden');
        }
        recalcDetLiveTotal();
      }

      function postDetailAjax(formData) {
        formData.append('ajax_mode', '1');
        return fetch(<?= staff_json_encode($postUrl, '""') ?>, {
          method: 'POST',
          body: formData,
          headers: {
            'X-Requested-With': 'XMLHttpRequest'
          }
        }).then(r => r.json());
      }

      function hapusTambahanItem(idStaff, idTambahan, bulan, tahun, label) {
        if (!confirm('Hapus tambahan gaji "' + label + '"?')) return;
        const detailOpen = !document.getElementById('modalDetailGaji').classList.contains('hidden');
        if (!detailOpen) {
          document.getElementById('delTmbIdStaff').value = idStaff;
          document.getElementById('delTmbId').value = idTambahan;
          document.getElementById('delTmbBulan').value = bulan;
          document.getElementById('delTmbTahun').value = tahun;
          document.getElementById('formHiddenHapusTambahan').submit();
          return;
        }
        const fd = new FormData();
        fd.append('action', 'hapus_tambahan_gaji');
        fd.append('id_staff', idStaff);
        fd.append('id_tambahan', idTambahan);
        fd.append('bulan', bulan);
        fd.append('tahun', tahun);
        postDetailAjax(fd)
          .then(res => {
            if (!res || !res.ok) {
              alert('Gagal menghapus rincian tambahan gaji.');
              return;
            }
            if (activeDetailDataObj) {
              activeDetailDataObj.tambahan_items = res.tambahan_items || [];
              activeDetailDataObj.total_tambahan = parseFloat(res.total_tambahan || 0);
              activeModalTotalTambahan = activeDetailDataObj.total_tambahan;
              renderDetTambahanList(activeDetailDataObj);
              recalcDetLiveTotal();
            }
            detailNeedsBgReload = true;
          })
          .catch(() => alert('Terjadi kesalahan jaringan saat menghapus rincian.'));
      }

      let tambahanCounter = 0;

      function openTambahGajiModal(idStaff, namaStaff, bulan, tahun, bulanLabel, keepDetailOpen = false) {
        tmbKeepDetailOpen = !!keepDetailOpen;
        document.getElementById('tmbIdStaff').value = idStaff;
        document.getElementById('tmbStaffIds').value = '';
        document.getElementById('tmbBulanInput').value = bulan;
        document.getElementById('tmbTahunInput').value = tahun;
        document.getElementById('tmbNamaStaff').textContent = namaStaff;
        document.getElementById('tmbPeriodeText').textContent = bulanLabel;
        const container = document.getElementById('tambahanBlocksContainer');
        container.innerHTML = '';
        tambahanCounter = 0;
        addTambahanBlock(true);
        document.getElementById('modalTambahGaji').classList.remove('hidden');
      }

      function openBulkTambahGajiModal(ids, namesLabel, bulan, tahun, bulanLabel) {
        tmbKeepDetailOpen = false;
        document.getElementById('tmbIdStaff').value = 0;
        document.getElementById('tmbStaffIds').value = ids.join(',');
        document.getElementById('tmbBulanInput').value = bulan;
        document.getElementById('tmbTahunInput').value = tahun;
        document.getElementById('tmbNamaStaff').textContent = namesLabel;
        document.getElementById('tmbPeriodeText').textContent = bulanLabel;
        const container = document.getElementById('tambahanBlocksContainer');
        container.innerHTML = '';
        tambahanCounter = 0;
        addTambahanBlock(true);
        document.getElementById('modalTambahGaji').classList.remove('hidden');
      }

      function closeTambahGajiModal() {
        document.getElementById('modalTambahGaji').classList.add('hidden');
        tmbKeepDetailOpen = false;
      }

      function addTambahanBlock(isFirst = false) {
        tambahanCounter++;
        const idx = tambahanCounter;
        const container = document.getElementById('tambahanBlocksContainer');

        const card = document.createElement('div');
        card.className = 'p-4 bg-gray-50 border border-gray-200 rounded-xl space-y-3 relative';
        card.innerHTML = `
              <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-gray-600 uppercase tracking-wider">Item Tambahan #${idx}</span>
                ${!isFirst ? `<button type="button" onclick="this.closest('.p-4').remove()" class="text-xs text-red-600 hover:underline font-semibold flex items-center gap-0.5"><span class="material-symbols-outlined text-sm">close</span> Hapus Blok</button>` : ''}
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">Label Tambahan</label>
                <div id="tmbDropdownMount_${idx}"></div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-gray-700 mb-1">Jumlah (Rp)</label>
                  <input type="text" inputmode="numeric" name="jumlah[]" required placeholder="Contoh: 250.000"
                    class="format-number w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white font-mono focus:outline-none focus:ring-2 focus:ring-yellow-400">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-gray-700 mb-1">Catatan (Opsional)</label>
                  <input type="text" name="keterangan[]" placeholder="Keterangan singkat..."
                    class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-yellow-400">
                </div>
              </div>
            `;
        container.appendChild(card);

        new StaffCustomDropdown({
          container: '#tmbDropdownMount_' + idx,
          storeKey: 'gaji_label',
          ajaxPrefix: 'gaji_label',
          inputName: 'label[]',
          placeholder: '-- Pilih Label (Bonus, Tunjangan, Lembur...) --',
          addNewTitle: 'Tambahan Baru',
          addNewPlaceholder: 'Ketik nama label baru...',
          required: true
        });
      }

      function handleTambahGajiSubmit(ev) {
        if (!validateTambahGajiForm()) {
          ev.preventDefault();
          return false;
        }
        if (!tmbKeepDetailOpen) {
          return true;
        }
        ev.preventDefault();
        const form = document.getElementById('formTambahGaji');
        const btn = document.getElementById('btnSubmitTambahGaji');
        const fd = new FormData(form);
        fd.append('ajax_mode', '1');
        if (btn) btn.disabled = true;

        fetch(form.getAttribute('action'), {
            method: 'POST',
            body: fd,
            headers: {
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
          .then(r => r.json())
          .then(res => {
            if (!res || !res.ok) {
              alert((res && res.msg) ? res.msg : 'Gagal menyimpan tambahan gaji.');
              return;
            }
            if (activeDetailDataObj) {
              activeDetailDataObj.tambahan_items = res.tambahan_items || [];
              activeDetailDataObj.total_tambahan = parseFloat(res.total_tambahan || 0);
              activeModalTotalTambahan = activeDetailDataObj.total_tambahan;
              renderDetTambahanList(activeDetailDataObj);
              recalcDetLiveTotal();
            }
            detailNeedsBgReload = true;
            closeTambahGajiModal();
          })
          .catch(() => {
            alert('Terjadi kesalahan jaringan saat menyimpan tambahan gaji.');
          })
          .finally(() => {
            if (btn) btn.disabled = false;
          });
        return false;
      }

      function validateTambahGajiForm() {
        const hiddenLabels = document.querySelectorAll('#tambahanBlocksContainer input[type="hidden"][name="label[]"]');
        for (const h of hiddenLabels) {
          if (!h.value || h.value.trim() === '') {
            alert('Silakan pilih Label Tambahan Gaji pada setiap blok.');
            return false;
          }
        }
        return true;
      }

      // =========================================================
      // WHATSAPP SLIP GAJI (SINGLE & BULK)
      // Link PDF Slip Gaji ditempatkan di bagian atas, lalu keterangannya di bawah link.
      // =========================================================
      function buildStaffWaSlipMessage(data) {
        let lines = [];
        if (data.slip_url) {
          lines.push(`*DOWNLOAD SLIP GAJI PDF (${data.bulan_label}) - ${data.nama}*`);
          lines.push(data.slip_url);
          lines.push(``);
        } else {
          lines.push(`*SLIP GAJI KARYAWAN - FAYYFIR*`);
          lines.push(`Periode: *${data.bulan_label}*`);
          lines.push(``);
        }
        lines.push(`Nama: *${data.nama}*`);
        lines.push(`Periode: *${data.bulan_label}*`);
        lines.push(`Divisi: ${data.divisi || '-'} | Area: ${data.area || '-'}`);
        if (data.status_gaji === 'terkirim' && data.tanggal_gajian) {
          lines.push(`Tanggal Gajian: ${data.tanggal_gajian} WIB`);
        } else {
          lines.push(`Status Gaji: Belum Dikirim`);
        }
        lines.push(``);
        lines.push(`*Rincian Penerimaan:*`);
        lines.push(`- Gaji Utama: ${staffFormatRp(data.gaji_pokok)}`);
        if (parseFloat(data.lembur_total || 0) > 0) {
          lines.push(`- Lembur (${data.lembur_jam} Jam): +${staffFormatRp(data.lembur_total)}`);
        }
        if (parseFloat(data.kontainer_20_total || 0) > 0) {
          lines.push(`- Fee Kontainer 20 Feet (${data.kontainer_20_jumlah} Unit): +${staffFormatRp(data.kontainer_20_total)}`);
        }
        if (parseFloat(data.kontainer_40_total || 0) > 0) {
          lines.push(`- Fee Kontainer 40 Feet (${data.kontainer_40_jumlah} Unit): +${staffFormatRp(data.kontainer_40_total)}`);
        }
        if (parseFloat(data.kontainer_20_total || 0) <= 0 && parseFloat(data.kontainer_40_total || 0) <= 0 && parseFloat(data.kontainer_total || 0) > 0) {
          lines.push(`- Fee Kontainer (${data.kontainer_jumlah}x ${data.kontainer_ukuran} Feet): +${staffFormatRp(data.kontainer_total)}`);
        }
        if (data.tambahan_items && data.tambahan_items.length > 0) {
          data.tambahan_items.forEach(it => {
            const ket = it.keterangan ? ` (${it.keterangan})` : '';
            lines.push(`- ${it.label}${ket}: +${staffFormatRp(it.jumlah)}`);
          });
        }
        if (parseFloat(data.potongan_kasbon || 0) > 0) {
          lines.push(`- Potongan Kasbon: -${staffFormatRp(data.potongan_kasbon)}`);
        }
        lines.push(`*Total Gaji Diterima: ${staffFormatRp(data.total_gaji)}*`);
        if (parseFloat(data.total_kasbon || 0) > 0) {
          lines.push(``);
          lines.push(`Info Sisa Kasbon Aktif: ${staffFormatRp(data.total_kasbon)}`);
        }
        lines.push(``);
        lines.push(`Terima kasih atas kerja keras dan dedikasinya.`);
        return lines.join('\n');
      }

      function buildWaUrlForStaff(data) {
        const phone = (data.wa_normalized || '').trim();
        if (!phone) return '';
        const msg = buildStaffWaSlipMessage(data);
        return `https://wa.me/${phone}?text=${encodeURIComponent(msg)}`;
      }

      function openSingleWaSlip(data) {
        if (!data) return;
        const url = buildWaUrlForStaff(data);
        if (!url) {
          alert(`Nomor WhatsApp untuk "${data.nama}" belum diisi di profil staff.`);
          return;
        }
        window.open(url, '_blank');
      }

      let bulkWaQueueItems = [];

      function openBulkWaSlipModal(items) {
        if (!items || items.length === 0) {
          alert('Pilih minimal 1 staff terlebih dahulu.');
          return;
        }
        bulkWaQueueItems = items.map(it => ({
          data: it,
          wa: (it.wa_normalized || '').trim(),
          url: buildWaUrlForStaff(it),
          sent: false
        }));
        renderBulkWaQueue();
        document.getElementById('modalBulkWaSlip').classList.remove('hidden');
      }

      function closeBulkWaSlipModal() {
        document.getElementById('modalBulkWaSlip').classList.add('hidden');
      }

      function renderBulkWaQueue() {
        const container = document.getElementById('bulkWaListContainer');
        const total = bulkWaQueueItems.length;
        const validCount = bulkWaQueueItems.filter(x => x.wa !== '').length;
        const sentCount = bulkWaQueueItems.filter(x => x.sent).length;

        document.getElementById('bulkWaSummaryText').textContent = `${total} staff dipilih (${validCount} memiliki No. WhatsApp)`;
        document.getElementById('bulkWaProgressText').textContent = `${sentCount} / ${validCount} chat WhatsApp dibuka`;

        const nextBtn = document.getElementById('btnSendNextWa');
        if (nextBtn) {
          const hasNext = bulkWaQueueItems.some(x => x.wa !== '' && !x.sent);
          nextBtn.disabled = !hasNext;
          nextBtn.classList.toggle('opacity-50', !hasNext);
          nextBtn.classList.toggle('cursor-not-allowed', !hasNext);
        }

        container.innerHTML = bulkWaQueueItems.map((entry, idx) => {
          const d = entry.data;
          const hasWa = entry.wa !== '';
          const statusHtml = !hasWa ?
            `<span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-red-100 text-red-700">No. WA Kosong</span>` :
            (entry.sent ?
              `<span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-green-100 text-green-700">Dibuka &check;</span>` :
              `<span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 text-gray-600">Siap Dikirim</span>`);

          return `
                <div class="p-3.5 flex items-center justify-between gap-3 ${entry.sent ? 'bg-green-50/40' : ''}">
                  <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2 flex-wrap">
                      <span class="font-bold text-gray-900">${staffEscHtml(d.nama)}</span>
                      ${statusHtml}
                    </div>
                    <div class="text-xs text-gray-500 mt-0.5">
                      WA: <span class="font-mono">${hasWa ? '+' + staffEscHtml(entry.wa) : '-'}</span>
                      &bull; Total: <strong class="text-gray-800">${staffFormatRp(d.total_gaji)}</strong>
                    </div>
                  </div>
                  <div class="shrink-0">
                    ${hasWa ? `
                      <button type="button" onclick="sendWaQueueItem(${idx})"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold transition ${entry.sent ? 'bg-gray-200 hover:bg-green-600 text-gray-700 hover:text-white' : 'bg-green-600 hover:bg-green-700 text-white'}">
                        <?= staff_wa_icon_svg('w-3.5 h-3.5') ?>
                        <span>${entry.sent ? 'Kirim Ulang' : 'Kirim WA'}</span>
                      </button>
                    ` : `
                      <a href="detail-staff?id=${d.id}" target="_blank" class="text-xs font-semibold text-blue-600 hover:underline">Isi No. WA</a>
                    `}
                  </div>
                </div>
              `;
        }).join('');
      }

      function sendWaQueueItem(idx) {
        const entry = bulkWaQueueItems[idx];
        if (!entry || !entry.url) return;
        window.open(entry.url, '_blank');
        entry.sent = true;
        renderBulkWaQueue();
      }

      function sendNextUnsentWa() {
        const idx = bulkWaQueueItems.findIndex(x => x.wa !== '' && !x.sent);
        if (idx === -1) {
          alert('Semua chat WhatsApp yang valid sudah dibuka.');
          return;
        }
        sendWaQueueItem(idx);
      }
    </script>
<?php
  }
}
?>