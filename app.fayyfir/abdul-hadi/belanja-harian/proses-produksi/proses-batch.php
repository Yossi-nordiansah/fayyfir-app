<?php
session_start();
require_once "../../config.php";
require_once "../includes/helpers.php";
$conn = get_conn2();

if (!isset($_SESSION["user_id"])) {
    header("Location: index.php");
    exit();
}

// -------------------------------------------------------------
// ACTION: Hapus Aktivitas Produksi Harian (Rollback Stok Otomatis)
// -------------------------------------------------------------
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// -------------------------------------------------------------
// ACTION: Simpan / Edit Catatan Hasil Produksi Final
// -------------------------------------------------------------
if ($action === 'simpan_hasil_final') {
    $id_final       = (int)($_POST['id_final'] ?? 0);
    $id_pembelian   = (int)($_POST['id_pembelian'] ?? 0);
    $id_penampungan = (int)($_POST['id_penampungan'] ?? 0);
    $kode_produksi  = trim($_POST['kode_produksi'] ?? '');
    $tanggal        = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $nama_produk    = trim($_POST['nama_produk'] ?? 'Briket');
    $catatan        = trim($_POST['catatan'] ?? '');
    $redirect_to    = $_POST['redirect_to'] ?? 'index.php';

    // Parse jumlah_kg
    $raw_jumlah = trim($_POST['jumlah_kg'] ?? '0');
    if (strpos($raw_jumlah, ',') !== false && strpos($raw_jumlah, '.') !== false) {
        $raw_jumlah = str_replace('.', '', $raw_jumlah);
        $raw_jumlah = str_replace(',', '.', $raw_jumlah);
    } elseif (strpos($raw_jumlah, ',') !== false) {
        $raw_jumlah = str_replace(',', '.', $raw_jumlah);
    }
    $jumlah_kg = (float)$raw_jumlah;

    if ($id_pembelian <= 0 || empty($tanggal)) {
        $_SESSION['error'] = "Data pembelian atau tanggal tidak valid.";
        header("Location: " . $redirect_to);
        exit();
    }

    if ($jumlah_kg <= 0) {
        $_SESSION['error'] = "Jumlah hasil produksi final harus lebih besar dari 0 Kg.";
        header("Location: " . $redirect_to);
        exit();
    }

    if (empty($nama_produk)) {
        $nama_produk = 'Briket';
    }

    try {
        if ($id_final > 0) {
            $stmtUpd = $conn->prepare("UPDATE bb_produksi_harian_final SET nama_produk = ?, jumlah_kg = ?, catatan = ? WHERE id = ?");
            $stmtUpd->bind_param("sdsi", $nama_produk, $jumlah_kg, $catatan, $id_final);
            $stmtUpd->execute();
            $_SESSION['success'] = "Hasil produksi final <strong>" . htmlspecialchars($nama_produk) . " (" . number_format($jumlah_kg, 0, ',', '.') . " Kg)</strong> berhasil diperbarui.";
        } else {
            $stmtIns = $conn->prepare("INSERT INTO bb_produksi_harian_final (id_pembelian, kode_produksi, id_penampungan, tanggal, nama_produk, jumlah_kg, catatan) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $id_pen_val = $id_penampungan > 0 ? $id_penampungan : null;
            $kode_val   = !empty($kode_produksi) ? $kode_produksi : null;
            $stmtIns->bind_param("isissds", $id_pembelian, $kode_val, $id_pen_val, $tanggal, $nama_produk, $jumlah_kg, $catatan);
            $stmtIns->execute();
            $_SESSION['success'] = "Hasil produksi final <strong>" . htmlspecialchars($nama_produk) . " (" . number_format($jumlah_kg, 0, ',', '.') . " Kg)</strong> berhasil dicatat.";
        }
    } catch (Exception $e) {
        $_SESSION['error'] = "Gagal menyimpan hasil produksi final: " . $e->getMessage();
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// ACTION: Hapus Catatan Hasil Produksi Final
// -------------------------------------------------------------
if ($action === 'hapus_hasil_final') {
    $id_final    = (int)($_POST['id_final'] ?? $_GET['id_final'] ?? 0);
    $redirect_to = $_POST['redirect_to'] ?? $_GET['redirect_to'] ?? 'index.php';

    if ($id_final <= 0) {
        $_SESSION['error'] = "ID hasil produksi final tidak valid.";
        header("Location: " . $redirect_to);
        exit();
    }

    try {
        $stmtDel = $conn->prepare("DELETE FROM bb_produksi_harian_final WHERE id = ?");
        $stmtDel->bind_param("i", $id_final);
        $stmtDel->execute();
        $_SESSION['success'] = "Catatan hasil produksi final berhasil dihapus.";
    } catch (Exception $e) {
        $_SESSION['error'] = "Gagal menghapus hasil produksi final: " . $e->getMessage();
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// ACTION: Tambah Karyawan Harian Produksi (Batch Checkbox)
// -------------------------------------------------------------
if ($action === 'tambah_karyawan_harian') {
    $id_pembelian   = (int)($_POST['id_pembelian'] ?? 0);
    $id_penampungan = (int)($_POST['id_penampungan'] ?? 0);
    $kode_produksi  = trim($_POST['kode_produksi'] ?? '');
    $tanggal        = trim($_POST['tanggal'] ?? date('Y-m-d'));
    $redirect_to    = $_POST['redirect_to'] ?? 'index.php';
    $tipe_gaji      = $_POST['tipe_gaji'] ?? 'harian';
    $catatan        = trim($_POST['catatan'] ?? '');
    $id_divisi_opt  = (int)($_POST['id_divisi'] ?? 0);
    $nama_divisi_opt = trim($_POST['nama_divisi'] ?? '');
    $id_pm_opt      = (int)($_POST['id_proses_master'] ?? 0);
    $nama_tahap_opt = trim($_POST['nama_tahap'] ?? '');
    $id_pd_opt      = (int)($_POST['id_proses_detail'] ?? 0);

    if ($id_pm_opt <= 0 && $id_divisi_opt > 0) {
        $id_pm_opt = $id_divisi_opt;
    }
    if (empty($nama_tahap_opt) && !empty($nama_divisi_opt)) {
        $nama_tahap_opt = $nama_divisi_opt;
    }

    if ($id_divisi_opt > 0 && empty($nama_divisi_opt)) {
        // Ambil nama dari bb_proses_master (tahap proses)
        $stmtPm = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id = ? LIMIT 1");
        $stmtPm->bind_param("i", $id_divisi_opt);
        $stmtPm->execute();
        $rPm = $stmtPm->get_result()->fetch_assoc();
        if ($rPm) {
            $nama_divisi_opt = $rPm['nama_proses'];
            if (empty($nama_tahap_opt)) $nama_tahap_opt = $rPm['nama_proses'];
        } else {
            $stmtDiv = $conn->prepare("SELECT nama_divisi FROM bb_production_division WHERE id = ? LIMIT 1");
            $stmtDiv->bind_param("i", $id_divisi_opt);
            $stmtDiv->execute();
            $rDiv = $stmtDiv->get_result()->fetch_assoc();
            if ($rDiv) {
                $nama_divisi_opt = $rDiv['nama_divisi'];
            }
        }
    }

    if ($id_pm_opt > 0 && empty($nama_tahap_opt)) {
        $stmtLookupTahap = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id = ? LIMIT 1");
        $stmtLookupTahap->bind_param("i", $id_pm_opt);
        $stmtLookupTahap->execute();
        $rLt = $stmtLookupTahap->get_result()->fetch_assoc();
        if ($rLt) {
            $nama_tahap_opt = $rLt['nama_proses'];
        }
    }

    $id_karyawan_raw = $_POST['id_karyawan'] ?? [];
    if (!is_array($id_karyawan_raw)) {
        $id_karyawan_raw = [$id_karyawan_raw];
    }
    $id_karyawan_list = array_values(array_filter(array_map('intval', $id_karyawan_raw)));

    if (empty($id_karyawan_list)) {
        $_SESSION['error'] = "Silakan centang minimal satu karyawan terlebih dahulu.";
        header("Location: " . $redirect_to);
        exit();
    }

    if ($tipe_gaji === 'borongan') {
        $id_packing_fee = (int)($_POST['id_packing_fee'] ?? 0);
        $tarif_borongan = (float)str_replace('.', '', str_replace(',', '.', $_POST['tarif_borongan'] ?? '0'));
        $raw_hasil_kerja = trim($_POST['hasil_kerja_kg'] ?? '');
        $hasil_kerja_kg = ($raw_hasil_kerja === '') ? 0.00 : (float)str_replace('.', '', str_replace(',', '.', $raw_hasil_kerja));
        if ($hasil_kerja_kg < 0) {
            $hasil_kerja_kg = 0.00;
        }
        $jenis_borongan = trim($_POST['jenis_borongan'] ?? '');

        if ($id_packing_fee > 0) {
            $resPf = $conn->query("SELECT nama_biaya, biaya_per_kg FROM bb_packing_fee WHERE id = $id_packing_fee LIMIT 1");
            if ($resPf && $rPf = $resPf->fetch_assoc()) {
                if (empty($jenis_borongan)) {
                    $jenis_borongan = $rPf['nama_biaya'];
                }
                if ($tarif_borongan <= 0) {
                    $tarif_borongan = (float)$rPf['biaya_per_kg'];
                }
            }
        }

        if ($tarif_borongan <= 0) {
            $_SESSION['error'] = "Silakan pilih jenis pekerjaan borongan yang valid.";
            header("Location: " . $redirect_to);
            exit();
        }

        $upah_borongan = round($tarif_borongan * $hasil_kerja_kg, 2);
        $tipe_jam_kerja = 'full_day';
        $jam_kerja = 8.00;
        $gaji_pokok_harian = 0.00;
    } else {
        $tipe_jam_kerja = 'full_day';
        $jam_kerja = 8.00;
        $id_packing_fee = null;
        $jenis_borongan = null;
        $tarif_borongan = 0.00;
        $hasil_kerja_kg = 0.00;
    }

    $stmtIns = $conn->prepare("INSERT INTO bb_proses_karyawan 
        (id_pembelian, tanggal, kode_produksi, id_penampungan, id_proses_detail, id_proses_master, nama_tahap, id_karyawan, id_divisi, nama_divisi, tipe_gaji, tipe_jam_kerja, jam_kerja, gaji_pokok_harian, id_packing_fee, jenis_borongan, tarif_borongan, hasil_kerja_kg, is_borongan, upah_harian, upah_borongan, jam_lembur, tarif_lembur, upah_lembur, upah_diterima, catatan) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $successCount = 0;
    $totalUpahAdded = 0;

    foreach ($id_karyawan_list as $id_k) {
        // Cek duplikasi pada tanggal dan pembelian yang sama
        $whereCheck = !empty($kode_produksi)
            ? "(kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "' OR id_pembelian = $id_pembelian)"
            : "id_pembelian = $id_pembelian";
        $chk = $conn->query("SELECT id FROM bb_proses_karyawan WHERE $whereCheck AND tanggal = '$tanggal' AND id_karyawan = $id_k LIMIT 1");
        if ($chk && $chk->num_rows > 0) {
            continue;
        }

        $stmtK = $conn->prepare("SELECT * FROM bb_karyawan WHERE id = ? LIMIT 1");
        $stmtK->bind_param("i", $id_k);
        $stmtK->execute();
        $karyawan = $stmtK->get_result()->fetch_assoc();
        if (!$karyawan) continue;

        $target_divisi = ($id_divisi_opt > 0) ? $id_divisi_opt : (!empty($karyawan['id_divisi']) ? (int)$karyawan['id_divisi'] : null);
        $target_nama_divisi = ($id_divisi_opt > 0 && !empty($nama_divisi_opt)) ? $nama_divisi_opt : null;

        if ($target_divisi > 0 && empty($target_nama_divisi)) {
            $stmtLookup = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id = ? LIMIT 1");
            $stmtLookup->bind_param("i", $target_divisi);
            $stmtLookup->execute();
            $rLk = $stmtLookup->get_result()->fetch_assoc();
            if ($rLk) {
                $target_nama_divisi = $rLk['nama_proses'];
            } else {
                $stmtDiv2 = $conn->prepare("SELECT nama_divisi FROM bb_production_division WHERE id = ? LIMIT 1");
                $stmtDiv2->bind_param("i", $target_divisi);
                $stmtDiv2->execute();
                $rDiv2 = $stmtDiv2->get_result()->fetch_assoc();
                if ($rDiv2) {
                    $target_nama_divisi = $rDiv2['nama_divisi'];
                }
            }
        }

        $jam_lembur = 0.00;
        $tarif_lembur = (float)($karyawan['biaya_lembur'] ?? 0);
        $upah_lembur = 0.00;

        if ($tipe_gaji === 'borongan') {
            $is_borongan = 1;
            $upah_harian = 0.00;
            $gaji_pokok_harian = 0.00;
            $tarif_lembur = 0.00;
            $upah_lembur = 0.00;
            $upah_diterima = $upah_borongan;
        } else {
            $is_borongan = 0;
            $upah_borongan = 0.00;
            $gaji_pokok_harian = (float)$karyawan['gaji'];
            $upah_harian = $gaji_pokok_harian;
            $upah_diterima = $upah_harian;
        }

        $id_pen_val = $id_penampungan > 0 ? $id_penampungan : null;
        $kode_val   = !empty($kode_produksi) ? $kode_produksi : null;
        $id_pd_param = $id_pd_opt > 0 ? $id_pd_opt : null;
        $id_pm_param = $id_pm_opt > 0 ? $id_pm_opt : null;
        $nama_tahap_param = !empty($nama_tahap_opt) ? $nama_tahap_opt : null;

        $stmtIns->bind_param(
            "issiiisisssddisddidddddds",
            $id_pembelian,
            $tanggal,
            $kode_val,
            $id_pen_val,
            $id_pd_param,
            $id_pm_param,
            $nama_tahap_param,
            $id_k,
            $target_divisi,
            $target_nama_divisi,
            $tipe_gaji,
            $tipe_jam_kerja,
            $jam_kerja,
            $gaji_pokok_harian,
            $id_packing_fee,
            $jenis_borongan,
            $tarif_borongan,
            $hasil_kerja_kg,
            $is_borongan,
            $upah_harian,
            $upah_borongan,
            $jam_lembur,
            $tarif_lembur,
            $upah_lembur,
            $upah_diterima,
            $catatan
        );

        if ($stmtIns->execute()) {
            $new_pk_id = $conn->insert_id;
            $successCount++;
            $totalUpahAdded += $upah_diterima;

            if ($tipe_gaji === 'borongan' && $new_pk_id > 0) {
                $stmtBIns = $conn->prepare("INSERT INTO bb_proses_karyawan_borongan (id_proses_karyawan, id_packing_fee, jenis_borongan, tarif_borongan, hasil_kerja_kg, upah_borongan) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtBIns->bind_param("iisddd", $new_pk_id, $id_packing_fee, $jenis_borongan, $tarif_borongan, $hasil_kerja_kg, $upah_borongan);
                $stmtBIns->execute();
            }
        }
    }

    if ($successCount > 0) {
        $_SESSION['success'] = "Berhasil menambahkan <strong>$successCount karyawan</strong> untuk hari ini. Total upah: <strong>Rp " . number_format($totalUpahAdded, 0, ',', '.') . "</strong>.";
    } else {
        $_SESSION['error'] = "Tidak ada karyawan yang ditambahkan (karyawan yang dipilih mungkin sudah ditugaskan pada hari ini).";
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// ACTION: Edit Penugasan Karyawan Harian
// -------------------------------------------------------------
if ($action === 'edit_karyawan_harian') {
    $id_pk       = (int)($_POST['id_pk'] ?? 0);
    $redirect_to = $_POST['redirect_to'] ?? 'index.php';
    $tipe_gaji   = $_POST['tipe_gaji'] ?? 'harian';
    $id_divisi   = (int)($_POST['id_divisi'] ?? 0);
    $nama_divisi = trim($_POST['nama_divisi'] ?? '');
    $catatan     = trim($_POST['catatan'] ?? '');

    if ($id_pk <= 0) {
        $_SESSION['error'] = "ID penugasan tidak valid.";
        header("Location: " . $redirect_to);
        exit();
    }

    $stmtChk = $conn->prepare("SELECT pk.*, k.biaya_lembur FROM bb_proses_karyawan pk JOIN bb_karyawan k ON k.id = pk.id_karyawan WHERE pk.id = ? LIMIT 1");
    $stmtChk->bind_param("i", $id_pk);
    $stmtChk->execute();
    $currAssignment = $stmtChk->get_result()->fetch_assoc();
    if (!$currAssignment) {
        $_SESSION['error'] = "Data penugasan tidak ditemukan.";
        header("Location: " . $redirect_to);
        exit();
    }

    if ($id_divisi > 0 && empty($nama_divisi)) {
        $stmtPm = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id = ? LIMIT 1");
        $stmtPm->bind_param("i", $id_divisi);
        $stmtPm->execute();
        $rPm = $stmtPm->get_result()->fetch_assoc();
        if ($rPm) {
            $nama_divisi = $rPm['nama_proses'];
        } else {
            $stmtDiv = $conn->prepare("SELECT nama_divisi FROM bb_production_division WHERE id = ? LIMIT 1");
            $stmtDiv->bind_param("i", $id_divisi);
            $stmtDiv->execute();
            $rDiv = $stmtDiv->get_result()->fetch_assoc();
            if ($rDiv) {
                $nama_divisi = $rDiv['nama_divisi'];
            }
        }
    }

    $id_pm_edit = (int)($_POST['id_proses_master'] ?? 0);
    $nama_tahap_edit = trim($_POST['nama_tahap'] ?? '');
    $id_pd_edit = (int)($_POST['id_proses_detail'] ?? 0);
    if ($id_pm_edit <= 0 && $id_divisi > 0) {
        $id_pm_edit = $id_divisi;
    }
    if (empty($nama_tahap_edit) && !empty($nama_divisi)) {
        $nama_tahap_edit = $nama_divisi;
    }
    if ($id_pm_edit > 0 && empty($nama_tahap_edit)) {
        $stmtLookupTahap = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id = ? LIMIT 1");
        $stmtLookupTahap->bind_param("i", $id_pm_edit);
        $stmtLookupTahap->execute();
        $rLt = $stmtLookupTahap->get_result()->fetch_assoc();
        if ($rLt) {
            $nama_tahap_edit = $rLt['nama_proses'];
        }
    }

    $target_divisi = $id_divisi > 0 ? $id_divisi : null;
    $target_nama_divisi = ($id_divisi > 0 && !empty($nama_divisi)) ? $nama_divisi : null;

    // Proses Multi-Item Borongan
    $is_borongan_active = ($tipe_gaji === 'borongan') || (!empty($_POST['is_borongan']));
    $borongan_items_to_save = [];
    $total_upah_borongan = 0.00;
    $total_hasil_borongan = 0.00;
    $list_jenis_borongan = [];

    if ($is_borongan_active) {
        $pf_ids   = $_POST['borongan_id_packing_fee'] ?? [];
        $pf_names = $_POST['borongan_jenis'] ?? [];
        $pf_rates = $_POST['borongan_tarif'] ?? [];
        $pf_kgs   = $_POST['borongan_hasil_kg'] ?? [];

        // Fallback jika dikirim single input
        if (!is_array($pf_ids)) {
            $pf_ids   = [$pf_ids];
            $pf_names = [$_POST['jenis_borongan'] ?? ''];
            $pf_rates = [$_POST['tarif_borongan'] ?? 0];
            $pf_kgs   = [$_POST['hasil_kerja_kg'] ?? 0];
        }

        for ($i = 0; $i < count($pf_ids); $i++) {
            $p_id = (int)($pf_ids[$i] ?? 0);
            $p_nama = trim($pf_names[$i] ?? '');
            $p_rate = (float)str_replace('.', '', str_replace(',', '.', $pf_rates[$i] ?? '0'));
            $p_kg_raw = trim($pf_kgs[$i] ?? '');
            $p_kg = ($p_kg_raw === '') ? 0.00 : (float)str_replace('.', '', str_replace(',', '.', $p_kg_raw));
            if ($p_kg < 0) $p_kg = 0.00;

            if ($p_id > 0) {
                $resPf = $conn->query("SELECT nama_biaya, biaya_per_kg FROM bb_packing_fee WHERE id = $p_id LIMIT 1");
                if ($resPf && $rPf = $resPf->fetch_assoc()) {
                    if (empty($p_nama)) $p_nama = $rPf['nama_biaya'];
                    if ($p_rate <= 0) $p_rate = (float)$rPf['biaya_per_kg'];
                }
            }

            if ($p_id > 0 || !empty($p_nama) || $p_rate > 0) {
                $item_upah = round($p_rate * $p_kg, 2);
                $total_upah_borongan += $item_upah;
                $total_hasil_borongan += $p_kg;
                if (!empty($p_nama) && !in_array($p_nama, $list_jenis_borongan)) {
                    $list_jenis_borongan[] = $p_nama;
                }

                $borongan_items_to_save[] = [
                    'id_packing_fee' => $p_id > 0 ? $p_id : null,
                    'jenis_borongan' => !empty($p_nama) ? $p_nama : null,
                    'tarif_borongan' => $p_rate,
                    'hasil_kerja_kg' => $p_kg,
                    'upah_borongan'  => $item_upah
                ];
            }
        }
    }

    // Sinkronisasi tabel child bb_proses_karyawan_borongan
    $conn->query("DELETE FROM bb_proses_karyawan_borongan WHERE id_proses_karyawan = $id_pk");
    if (!empty($borongan_items_to_save)) {
        $stmtInsB = $conn->prepare("INSERT INTO bb_proses_karyawan_borongan (id_proses_karyawan, id_packing_fee, jenis_borongan, tarif_borongan, hasil_kerja_kg, upah_borongan) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($borongan_items_to_save as $bItem) {
            $stmtInsB->bind_param("iisddd", 
                $id_pk, 
                $bItem['id_packing_fee'], 
                $bItem['jenis_borongan'], 
                $bItem['tarif_borongan'], 
                $bItem['hasil_kerja_kg'], 
                $bItem['upah_borongan']
            );
            $stmtInsB->execute();
        }
    }

    if ($tipe_gaji === 'borongan') {
        $is_borongan = 1;
        $id_packing_fee = !empty($borongan_items_to_save) ? $borongan_items_to_save[0]['id_packing_fee'] : null;
        $jenis_borongan = !empty($list_jenis_borongan) ? implode(', ', $list_jenis_borongan) : null;
        $tarif_borongan = !empty($borongan_items_to_save) ? $borongan_items_to_save[0]['tarif_borongan'] : 0.00;
        $hasil_kerja_kg = $total_hasil_borongan;
        $upah_borongan = round($total_upah_borongan, 2);

        $tipe_jam_kerja = 'full_day';
        $jam_kerja = 0.00;
        $gaji_pokok_harian = 0.00;
        $upah_harian = 0.00;
    } else {
        $tipe_jam_kerja = $_POST['tipe_jam_kerja'] ?? 'full_day';
        $gaji_pokok_raw = str_replace('.', '', str_replace(',', '.', $_POST['gaji_pokok_harian'] ?? '0'));
        $gaji_pokok_harian = (float)$gaji_pokok_raw;

        if ($tipe_jam_kerja === 'full_day') {
            $jam_kerja = 8.00;
            $upah_harian = $gaji_pokok_harian;
        } else {
            $jam_kerja = (float)str_replace(',', '.', $_POST['jam_kerja'] ?? '8');
            if ($jam_kerja < 0) $jam_kerja = 0.00;
            $upah_harian = round(($gaji_pokok_harian / 8.00) * $jam_kerja, 2);
        }

        $is_borongan = !empty($_POST['is_borongan']) ? 1 : 0;
        if ($is_borongan) {
            $id_packing_fee = !empty($borongan_items_to_save) ? $borongan_items_to_save[0]['id_packing_fee'] : null;
            $jenis_borongan = !empty($list_jenis_borongan) ? implode(', ', $list_jenis_borongan) : null;
            $tarif_borongan = !empty($borongan_items_to_save) ? $borongan_items_to_save[0]['tarif_borongan'] : 0.00;
            $hasil_kerja_kg = $total_hasil_borongan;
            $upah_borongan = round($total_upah_borongan, 2);
        } else {
            $id_packing_fee = null;
            $jenis_borongan = null;
            $tarif_borongan = 0.00;
            $hasil_kerja_kg = 0.00;
            $upah_borongan = 0.00;
        }
    }

    if ($tipe_gaji === 'borongan') {
        $jam_lembur = 0.00;
        $tarif_lembur = 0.00;
        $upah_lembur = 0.00;
    } else {
        $jam_lembur = (float)str_replace(',', '.', $_POST['jam_lembur'] ?? '0');
        if ($jam_lembur > 0) {
            $tarif_lembur = (float)str_replace('.', '', str_replace(',', '.', $_POST['tarif_lembur'] ?? '0'));
            if ($tarif_lembur <= 0) {
                $tarif_lembur = (float)($currAssignment['biaya_lembur'] ?? 0);
            }
            if ($tarif_lembur <= 0) {
                $resTL = $conn->query("SELECT tarif_per_jam FROM bb_tarif_lembur WHERE id = 1 LIMIT 1");
                if ($resTL && $rTL = $resTL->fetch_assoc()) {
                    $tarif_lembur = (float)$rTL['tarif_per_jam'];
                }
            }
            $upah_lembur = round($jam_lembur * $tarif_lembur, 2);
        } else {
            $jam_lembur = 0.00;
            $tarif_lembur = 0.00;
            $upah_lembur = 0.00;
        }
    }

    $upah_diterima = round($upah_harian + $upah_borongan + $upah_lembur, 2);

    $id_pm_param = $id_pm_edit > 0 ? $id_pm_edit : null;
    $nama_tahap_param = !empty($nama_tahap_edit) ? $nama_tahap_edit : null;
    $id_pd_param = $id_pd_edit > 0 ? $id_pd_edit : null;

    $stmtUpd = $conn->prepare("UPDATE bb_proses_karyawan SET 
        id_proses_master = ?, nama_tahap = ?, id_proses_detail = ?,
        id_divisi = ?, nama_divisi = ?, tipe_gaji = ?, tipe_jam_kerja = ?, jam_kerja = ?, gaji_pokok_harian = ?, 
        id_packing_fee = ?, jenis_borongan = ?, tarif_borongan = ?, hasil_kerja_kg = ?, 
        is_borongan = ?, upah_harian = ?, upah_borongan = ?, jam_lembur = ?, 
        tarif_lembur = ?, upah_lembur = ?, upah_diterima = ?, catatan = ? 
        WHERE id = ?");
    $stmtUpd->bind_param(
        "isisssddisddiddddddsi",
        $id_pm_param,
        $nama_tahap_param,
        $id_pd_param,
        $target_divisi,
        $target_nama_divisi,
        $tipe_gaji,
        $tipe_jam_kerja,
        $jam_kerja,
        $gaji_pokok_harian,
        $id_packing_fee,
        $jenis_borongan,
        $tarif_borongan,
        $hasil_kerja_kg,
        $is_borongan,
        $upah_harian,
        $upah_borongan,
        $jam_lembur,
        $tarif_lembur,
        $upah_lembur,
        $upah_diterima,
        $catatan,
        $id_pk
    );

    if ($stmtUpd->execute()) {
        $_SESSION['success'] = "Penugasan karyawan berhasil diperbarui.";
    } else {
        $_SESSION['error'] = "Gagal memperbarui data penugasan: " . $stmtUpd->error;
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// ACTION: Hapus Penugasan Karyawan Harian
// -------------------------------------------------------------
if ($action === 'hapus_karyawan_harian') {
    $id_pk       = (int)($_POST['id_pk'] ?? $_GET['id_pk'] ?? 0);
    $redirect_to = $_POST['redirect_to'] ?? $_GET['redirect_to'] ?? 'index.php';

    if ($id_pk > 0) {
        $conn->query("DELETE FROM bb_proses_karyawan_borongan WHERE id_proses_karyawan = $id_pk");
        $stmtDel = $conn->prepare("DELETE FROM bb_proses_karyawan WHERE id = ?");
        $stmtDel->bind_param("i", $id_pk);
        if ($stmtDel->execute()) {
            $_SESSION['success'] = "Karyawan berhasil dihapus dari daftar penugasan hari ini.";
        } else {
            $_SESSION['error'] = "Gagal menghapus penugasan: " . $stmtDel->error;
        }
    }
    header("Location: " . $redirect_to);
    exit();
}

if ($action === 'hapus_aktivitas') {
    $id_detail = (int)($_POST['id_detail'] ?? $_GET['id_detail'] ?? 0);
    $redirect_to = $_POST['redirect_to'] ?? $_GET['redirect_to'] ?? 'index.php';

    if ($id_detail <= 0) {
        $_SESSION['error'] = "ID aktivitas tidak valid.";
        header("Location: " . $redirect_to);
        exit();
    }

    $conn->begin_transaction();
    try {
        $stmtRow = $conn->prepare("SELECT * FROM bb_proses_detail WHERE id = ? FOR UPDATE");
        $stmtRow->bind_param("i", $id_detail);
        $stmtRow->execute();
        $row = $stmtRow->get_result()->fetch_assoc();

        if (!$row) {
            throw new Exception("Data aktivitas produksi tidak ditemukan.");
        }

        $id_wadah_asal   = (int)($row['id_wadah_asal'] ?? 0);
        $id_wadah_tujuan = (int)($row['id_wadah_tujuan'] ?? 0);
        $berat_masuk     = (float)$row['berat_masuk'];
        $berat_keluar    = (float)$row['berat_keluar'];
        $nama_tahap      = $row['nama_tahap'] ?: 'Tahap';

        // 1. Rollback wadah asal (kembalikan stok yang pernah dipotong)
        if ($id_wadah_asal > 0 && $berat_masuk > 0) {
            $stmtUpdAsal = $conn->prepare("UPDATE bb_wadah_tahap SET stok_tersedia = stok_tersedia + ?, total_keluar = total_keluar - ? WHERE id = ?");
            $stmtUpdAsal->bind_param("ddi", $berat_masuk, $berat_masuk, $id_wadah_asal);
            $stmtUpdAsal->execute();

            // Log mutasi penyesuaian/pembatalan
            $stmtKarung = $conn->query("SELECT berat_per_karung FROM bb_wadah_tahap WHERE id = $id_wadah_asal")->fetch_assoc();
            $bk = (float)($stmtKarung['berat_per_karung'] ?? 25.0);
            $krg = round($berat_masuk / $bk, 1);
            $ketKmb = "Pengembalian stok karena aktivitas tahap $nama_tahap (ID #$id_detail) dibatalkan";
            $stmtMutKmb = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'penyesuaian', ?, ?, ?)");
            $stmtMutKmb->bind_param("isdds", $id_wadah_asal, $row['kode_produksi'], $berat_masuk, $krg, $ketKmb);
            $stmtMutKmb->execute();
        }

        // 2. Rollback output (wadah tujuan & produk hasil akhir)
        $resOutputsDel = $conn->query("SELECT * FROM bb_proses_detail_output WHERE id_proses_detail = $id_detail");
        $hasOutputDetail = ($resOutputsDel && $resOutputsDel->num_rows > 0);
        if ($hasOutputDetail) {
            while ($outRow = $resOutputsDel->fetch_assoc()) {
                $obk = (float)$outRow['berat_keluar'];
                if ($obk <= 0) continue;
                if ($outRow['tipe_tujuan'] === 'wadah' && !empty($outRow['id_wadah_tujuan'])) {
                    $owId = (int)$outRow['id_wadah_tujuan'];
                    $conn->query("UPDATE bb_wadah_tahap SET stok_tersedia = GREATEST(0, stok_tersedia - $obk), total_masuk = GREATEST(0, total_masuk - $obk) WHERE id = $owId");

                    $stmtKarungT = $conn->query("SELECT berat_per_karung FROM bb_wadah_tahap WHERE id = $owId")->fetch_assoc();
                    $bkT = (float)($stmtKarungT['berat_per_karung'] ?? 25.0);
                    $krgT = $bkT > 0 ? round($obk / $bkT, 1) : 0;
                    $ketTrk = "Pengurangan stok karena hasil timbang tahap $nama_tahap (ID #$id_detail) dibatalkan";
                    $stmtMutTrk = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'penyesuaian', ?, ?, ?)");
                    $stmtMutTrk->bind_param("isdds", $owId, $row['kode_produksi'], $obk, $krgT, $ketTrk);
                    $stmtMutTrk->execute();
                } elseif ($outRow['tipe_tujuan'] === 'produk' && !empty($outRow['id_hasil_produksi'])) {
                    $ohpId = (int)$outRow['id_hasil_produksi'];
                    $conn->query("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - $obk) WHERE id = $ohpId");
                }
            }
            $conn->query("DELETE FROM bb_proses_detail_output WHERE id_proses_detail = $id_detail");
            $conn->query("DELETE FROM bb_produksi_harian_final WHERE id_proses_detail = $id_detail");
        } else {
            // Fallback legacy rollback
            if ($id_wadah_tujuan > 0 && $berat_keluar > 0) {
                $stmtUpdTujuan = $conn->prepare("UPDATE bb_wadah_tahap SET stok_tersedia = GREATEST(0, stok_tersedia - ?), total_masuk = GREATEST(0, total_masuk - ?) WHERE id = ?");
                $stmtUpdTujuan->bind_param("ddi", $berat_keluar, $berat_keluar, $id_wadah_tujuan);
                $stmtUpdTujuan->execute();

                $stmtKarungT = $conn->query("SELECT berat_per_karung FROM bb_wadah_tahap WHERE id = $id_wadah_tujuan")->fetch_assoc();
                $bkT = (float)($stmtKarungT['berat_per_karung'] ?? 25.0);
                $krgT = round($berat_keluar / $bkT, 1);
                $ketTrk = "Pengurangan stok karena hasil timbang tahap $nama_tahap (ID #$id_detail) dibatalkan";
                $stmtMutTrk = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'penyesuaian', ?, ?, ?)");
                $stmtMutTrk->bind_param("isdds", $id_wadah_tujuan, $row['kode_produksi'], $berat_keluar, $krgT, $ketTrk);
                $stmtMutTrk->execute();
            }

            // 2b. Rollback produk hasil akhir jika hasil tahap masuk ke produk jadi
            $id_hasil_produksi = (int)($row['id_hasil_produksi'] ?? 0);
            if ($id_hasil_produksi > 0 && $berat_keluar > 0) {
                $stmtUpdHp = $conn->prepare("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - ?) WHERE id = ?");
                if ($stmtUpdHp) {
                    $stmtUpdHp->bind_param("di", $berat_keluar, $id_hasil_produksi);
                    $stmtUpdHp->execute();
                    $stmtUpdHp->close();
                }
                $stmtDelFin = $conn->prepare("DELETE FROM bb_produksi_harian_final WHERE id_proses_detail = ?");
                if ($stmtDelFin) {
                    $stmtDelFin->bind_param("i", $id_detail);
                    $stmtDelFin->execute();
                    $stmtDelFin->close();
                }
            }
        }

        // 3. Hapus mutasi yang terkait langsung dengan proses detail ini
        $conn->query("DELETE FROM bb_wadah_mutasi WHERE id_proses_detail = $id_detail");

        // 3.5. Kembalikan stok bahan tambahan yang pernah dipotong oleh proses detail ini
        $resPplBt = $conn->query("SELECT id, id_bahan_tambahan, jumlah FROM bb_produksi_pengeluaran_lain WHERE id_proses_detail = $id_detail AND jenis_pengeluaran = 'bahan_tambahan'");
        if ($resPplBt && $resPplBt->num_rows > 0) {
            $stmtKembalikanBt = $conn->prepare("UPDATE bb_bahan_tambahan SET jumlah_berat = jumlah_berat + ? WHERE id = ?");
            while ($rPpl = $resPplBt->fetch_assoc()) {
                $jmlKmb = (float)$rPpl['jumlah'];
                $btIdKmb = (int)$rPpl['id_bahan_tambahan'];
                if ($btIdKmb > 0 && $jmlKmb > 0) {
                    $stmtKembalikanBt->bind_param("di", $jmlKmb, $btIdKmb);
                    $stmtKembalikanBt->execute();
                }
            }
        }
        // Hapus baris pengeluaran lain yang terhubung dengan id_proses_detail ini
        $conn->query("DELETE FROM bb_produksi_pengeluaran_lain WHERE id_proses_detail = $id_detail");

        // 4. Hapus baris proses detail
        $conn->query("DELETE FROM bb_proses_detail WHERE id = $id_detail");

        $conn->commit();
        $_SESSION['success'] = "Aktivitas tahap <strong>" . htmlspecialchars($nama_tahap) . "</strong> berhasil dihapus dan stok wadah telah dikembalikan.";
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['error'] = "Gagal membatalkan aktivitas: " . $e->getMessage();
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// ACTION: Edit Aktivitas Produksi Harian
// -------------------------------------------------------------
if ($action === 'edit_aktivitas') {
    $id_detail = (int)($_POST['id_detail'] ?? 0);
    $redirect_to = $_POST['redirect_to'] ?? 'index.php';
    $nama_tahap = trim($_POST['nama_tahap'] ?? '');
    $catatan = trim($_POST['catatan'] ?? '');
    $sumber_bahan = $_POST['sumber_bahan'] ?? 'mentah';
    $id_wadah_asal = $sumber_bahan === 'wadah' ? (int)($_POST['id_wadah_asal'] ?? 0) : 0;
    $berat_masuk = unformat_number_sql($_POST['berat_masuk'] ?? '0');

    // Parse output items dinamis (bisa > 1 output)
    $output_items = [];
    if (isset($_POST['output_berat']) && is_array($_POST['output_berat'])) {
        $raw_berats = $_POST['output_berat'];
        $raw_tujuans = $_POST['output_tujuan'] ?? [];
        $raw_kets = $_POST['output_keterangan'] ?? [];

        foreach ($raw_berats as $idx => $rawB) {
            $bVal = (float)unformat_number_sql($rawB ?? '0');
            if ($bVal <= 0) continue;
            $tujuanVal = trim($raw_tujuans[$idx] ?? '0');
            $ketVal = trim($raw_kets[$idx] ?? '');

            $tipe_tujuan = 'none';
            $id_wt = null;
            $id_hp = null;

            if (strpos($tujuanVal, 'produk_') === 0) {
                $tipe_tujuan = 'produk';
                $id_hp = (int)substr($tujuanVal, 7);
            } elseif (strpos($tujuanVal, 'wadah_') === 0) {
                $tipe_tujuan = 'wadah';
                $id_wt = (int)substr($tujuanVal, 6);
            } elseif (is_numeric($tujuanVal) && (int)$tujuanVal > 0) {
                $tipe_tujuan = 'wadah';
                $id_wt = (int)$tujuanVal;
            }

            $output_items[] = [
                'berat_keluar' => $bVal,
                'tipe_tujuan' => $tipe_tujuan,
                'id_wadah_tujuan' => $id_wt,
                'id_hasil_produksi' => $id_hp,
                'keterangan' => $ketVal
            ];
        }
    }

    // Fallback legacy jika form lama
    if (empty($output_items) && !empty($_POST['berat_keluar'])) {
        $legacy_bk = (float)unformat_number_sql($_POST['berat_keluar'] ?? '0');
        if ($legacy_bk > 0) {
            $id_wadah_tujuan_raw = trim($_POST['id_wadah_tujuan'] ?? '0');
            $tipe_tujuan = 'none';
            $id_wt = null;
            $id_hp = null;
            if (strpos($id_wadah_tujuan_raw, 'produk_') === 0) {
                $tipe_tujuan = 'produk';
                $id_hp = (int)substr($id_wadah_tujuan_raw, 7);
            } elseif (strpos($id_wadah_tujuan_raw, 'wadah_') === 0) {
                $tipe_tujuan = 'wadah';
                $id_wt = (int)substr($id_wadah_tujuan_raw, 6);
            } elseif (is_numeric($id_wadah_tujuan_raw) && (int)$id_wadah_tujuan_raw > 0) {
                $tipe_tujuan = 'wadah';
                $id_wt = (int)$id_wadah_tujuan_raw;
            }
            $output_items[] = [
                'berat_keluar' => $legacy_bk,
                'tipe_tujuan' => $tipe_tujuan,
                'id_wadah_tujuan' => $id_wt,
                'id_hasil_produksi' => $id_hp,
                'keterangan' => ''
            ];
        }
    }

    $berat_keluar = 0.0;
    $primary_wadah_tujuan = null;
    $primary_hasil_produksi = null;
    foreach ($output_items as $item) {
        $berat_keluar += $item['berat_keluar'];
        if (!$primary_wadah_tujuan && !empty($item['id_wadah_tujuan'])) {
            $primary_wadah_tujuan = (int)$item['id_wadah_tujuan'];
        }
        if (!$primary_hasil_produksi && !empty($item['id_hasil_produksi'])) {
            $primary_hasil_produksi = (int)$item['id_hasil_produksi'];
        }
    }

    if ($id_detail <= 0 || empty($nama_tahap)) {
        $_SESSION['error'] = "Data aktivitas tidak valid.";
        header("Location: " . $redirect_to);
        exit();
    }

    $conn->begin_transaction();
    try {
        $stmtOld = $conn->prepare("SELECT * FROM bb_proses_detail WHERE id = ? FOR UPDATE");
        $stmtOld->bind_param("i", $id_detail);
        $stmtOld->execute();
        $old = $stmtOld->get_result()->fetch_assoc();
        if (!$old) {
            throw new Exception("Catatan aktivitas tidak ditemukan.");
        }

        $old_berat_masuk = (float)$old['berat_masuk'];
        $old_berat_keluar = (float)$old['berat_keluar'];
        $old_wadah_asal = (int)($old['id_wadah_asal'] ?? 0);
        $old_wadah_tujuan = (int)($old['id_wadah_tujuan'] ?? 0);
        $old_hasil_produksi = (int)($old['id_hasil_produksi'] ?? 0);

        // 1. Penyesuaian Wadah Asal
        if ($old_wadah_asal > 0) {
            $conn->query("UPDATE bb_wadah_tahap SET total_keluar = GREATEST(0, total_keluar - $old_berat_masuk), stok_tersedia = stok_tersedia + $old_berat_masuk WHERE id = $old_wadah_asal");
        }
        if ($id_wadah_asal > 0 && $berat_masuk > 0) {
            $resStk = $conn->query("SELECT stok_tersedia, nama_wadah FROM bb_wadah_tahap WHERE id = $id_wadah_asal")->fetch_assoc();
            if ($resStk && (float)$resStk['stok_tersedia'] < $berat_masuk) {
                throw new Exception("Stok wadah '" . $resStk['nama_wadah'] . "' tidak mencukupi (Tersedia: " . number_format($resStk['stok_tersedia'], 0, ',', '.') . " Kg, diminta: " . number_format($berat_masuk, 0, ',', '.') . " Kg).");
            }
            $conn->query("UPDATE bb_wadah_tahap SET total_keluar = total_keluar + $berat_masuk, stok_tersedia = GREATEST(0, stok_tersedia - $berat_masuk) WHERE id = $id_wadah_asal");
        }

        // 2. Rollback output lama dari bb_proses_detail_output
        $resOldOutputs = $conn->query("SELECT * FROM bb_proses_detail_output WHERE id_proses_detail = $id_detail");
        if ($resOldOutputs && $resOldOutputs->num_rows > 0) {
            while ($oRow = $resOldOutputs->fetch_assoc()) {
                $obk = (float)$oRow['berat_keluar'];
                if ($obk <= 0) continue;
                if ($oRow['tipe_tujuan'] === 'wadah' && !empty($oRow['id_wadah_tujuan'])) {
                    $owId = (int)$oRow['id_wadah_tujuan'];
                    $conn->query("UPDATE bb_wadah_tahap SET total_masuk = GREATEST(0, total_masuk - $obk), stok_tersedia = GREATEST(0, stok_tersedia - $obk) WHERE id = $owId");
                } elseif ($oRow['tipe_tujuan'] === 'produk' && !empty($oRow['id_hasil_produksi'])) {
                    $ohpId = (int)$oRow['id_hasil_produksi'];
                    $conn->query("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - $obk) WHERE id = $ohpId");
                }
            }
            $conn->query("DELETE FROM bb_proses_detail_output WHERE id_proses_detail = $id_detail");
            $conn->query("DELETE FROM bb_produksi_harian_final WHERE id_proses_detail = $id_detail");
            $conn->query("DELETE FROM bb_wadah_mutasi WHERE id_proses_detail = $id_detail AND tipe IN ('masuk', 'penyesuaian')");
        } else {
            // Fallback: Penyesuaian Wadah Tujuan Lama
            if ($old_wadah_tujuan > 0) {
                $conn->query("UPDATE bb_wadah_tahap SET total_masuk = GREATEST(0, total_masuk - $old_berat_keluar), stok_tersedia = GREATEST(0, stok_tersedia - $old_berat_keluar) WHERE id = $old_wadah_tujuan");
            }
            // Fallback: Penyesuaian Produk Hasil Akhir Lama
            if ($old_hasil_produksi > 0 && $old_berat_keluar > 0) {
                $conn->query("UPDATE bb_hasil_produksi SET jumlah = GREATEST(0, jumlah - $old_berat_keluar) WHERE id = $old_hasil_produksi");
                $conn->query("DELETE FROM bb_produksi_harian_final WHERE id_proses_detail = $id_detail");
            }
            $conn->query("DELETE FROM bb_wadah_mutasi WHERE id_proses_detail = $id_detail AND tipe IN ('masuk', 'penyesuaian')");
        }

        // 3. Lookup atau daftarkan id_proses_master untuk bahan ini
        $id_pm_val = null;
        $id_pem_cur = (int)$old['id_pembelian'];
        $resBhn = $conn->query("SELECT id_bahan FROM bb_pembelian_awal WHERE id = $id_pem_cur LIMIT 1");
        $id_bhn_cur = ($resBhn && $rB = $resBhn->fetch_assoc()) ? (int)$rB['id_bahan'] : 1;
        $stmtPM = $conn->prepare("SELECT id FROM bb_proses_master WHERE id_bahan = ? AND LOWER(TRIM(nama_proses)) = LOWER(TRIM(?)) LIMIT 1");
        if ($stmtPM) {
            $stmtPM->bind_param("is", $id_bhn_cur, $nama_tahap);
            $stmtPM->execute();
            $rPM = $stmtPM->get_result()->fetch_assoc();
            if ($rPM) {
                $id_pm_val = (int)$rPM['id'];
            } elseif (!empty($nama_tahap)) {
                $resMax = $conn->query("SELECT COALESCE(MAX(urutan_tahap), 0) + 1 as next_u FROM bb_proses_master WHERE id_bahan = $id_bhn_cur");
                $next_u = $resMax ? (int)$resMax->fetch_assoc()['next_u'] : 1;
                $stmtInsPm = $conn->prepare("INSERT INTO bb_proses_master (id_bahan, nama_proses, urutan_tahap) VALUES (?, ?, ?)");
                if ($stmtInsPm) {
                    $stmtInsPm->bind_param("isi", $id_bhn_cur, $nama_tahap, $next_u);
                    if ($stmtInsPm->execute()) {
                        $id_pm_val = (int)$stmtInsPm->insert_id;
                    }
                }
            }
        }

        $id_w_asal_val   = ($id_wadah_asal > 0 && $berat_masuk > 0) ? $id_wadah_asal : null;
        $id_w_tujuan_val = ($primary_wadah_tujuan > 0 && $berat_keluar > 0) ? $primary_wadah_tujuan : null;
        $id_hp_val       = ($primary_hasil_produksi > 0 && $berat_keluar > 0) ? $primary_hasil_produksi : null;

        $jenis_pekerjaan = ($_POST['jenis_pekerjaan'] ?? 'harian') === 'borongan' ? 'borongan' : 'harian';
        $id_packing_fee = null;
        if ($jenis_pekerjaan === 'borongan') {
            $id_pf = (int)($_POST['id_packing_fee'] ?? 0);
            if ($id_pf > 0) $id_packing_fee = $id_pf;
        }

        // 4. Update bb_proses_detail
        $stmtUpd = $conn->prepare("UPDATE bb_proses_detail SET nama_tahap = ?, jenis_pekerjaan = ?, id_packing_fee = ?, id_proses_master = ?, berat_masuk = ?, berat_keluar = ?, id_wadah_asal = ?, id_wadah_tujuan = ?, id_hasil_produksi = ?, catatan = ? WHERE id = ?");
        $stmtUpd->bind_param("ssiiddiiisi", $nama_tahap, $jenis_pekerjaan, $id_packing_fee, $id_pm_val, $berat_masuk, $berat_keluar, $id_w_asal_val, $id_w_tujuan_val, $id_hp_val, $catatan, $id_detail);
        $stmtUpd->execute();

        // 4c. SINKRONISASI PENUGASAN KARYAWAN PADA EDIT AKTIVITAS (OPSI B)
        if (isset($_POST['karyawan_tahap_ids'])) {
            $kIds = is_array($_POST['karyawan_tahap_ids']) ? array_values(array_filter(array_map('intval', $_POST['karyawan_tahap_ids']))) : [];
            // Lepaskan penugasan khusus sebelumnya pada aktivitas ini
            $conn->query("UPDATE bb_proses_karyawan SET id_proses_detail = NULL WHERE id_proses_detail = $id_detail");

            if (!empty($kIds)) {
                foreach ($kIds as $kId) {
                    $stmtCekPk = $conn->prepare("SELECT id FROM bb_proses_karyawan WHERE (kode_produksi = ? OR id_pembelian = ?) AND tanggal = ? AND id_karyawan = ? LIMIT 1");
                    $stmtCekPk->bind_param("sisi", $old['kode_produksi'], $old['id_pembelian'], $old['tanggal_proses'], $kId);
                    $stmtCekPk->execute();
                    $rCekPk = $stmtCekPk->get_result()->fetch_assoc();
                    $stmtCekPk->close();

                    if ($rCekPk) {
                        $pkId = (int)$rCekPk['id'];
                        $stmtUpdPk = $conn->prepare("UPDATE bb_proses_karyawan SET id_proses_detail = ?, id_proses_master = ?, nama_tahap = ? WHERE id = ?");
                        $stmtUpdPk->bind_param("iisi", $id_detail, $id_pm_val, $nama_tahap, $pkId);
                        $stmtUpdPk->execute();
                        $stmtUpdPk->close();
                    } else {
                        $stmtKInfo = $conn->prepare("SELECT id, nama, gaji FROM bb_karyawan WHERE id = ? LIMIT 1");
                        $stmtKInfo->bind_param("i", $kId);
                        $stmtKInfo->execute();
                        $kInfo = $stmtKInfo->get_result()->fetch_assoc();
                        $stmtKInfo->close();

                        if ($kInfo) {
                            $gajiK = (float)$kInfo['gaji'];
                            $stmtInsPkAuto = $conn->prepare("INSERT INTO bb_proses_karyawan 
                                (id_pembelian, tanggal, kode_produksi, id_penampungan, id_proses_detail, id_proses_master, nama_tahap, id_karyawan, id_divisi, nama_divisi, tipe_gaji, tipe_jam_kerja, jam_kerja, gaji_pokok_harian, upah_harian, upah_diterima) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'harian', 'full_day', 8.00, ?, ?, ?)");
                            $stmtInsPkAuto->bind_param("issiiisissddd",
                                $old['id_pembelian'],
                                $old['tanggal_proses'],
                                $old['kode_produksi'],
                                $old['id_penampungan'],
                                $id_detail,
                                $id_pm_val,
                                $nama_tahap,
                                $kId,
                                $id_pm_val,
                                $nama_tahap,
                                $gajiK,
                                $gajiK,
                                $gajiK
                            );
                            $stmtInsPkAuto->execute();
                            $stmtInsPkAuto->close();
                        }
                    }
                }
            }
        }

        // 4b. Terapkan Output Baru ke bb_proses_detail_output, wadah, dan produk hasil akhir
        $infoTujuanItems = [];
        if (!empty($output_items)) {
            $stmtInsPdo = $conn->prepare("INSERT INTO bb_proses_detail_output (id_proses_detail, kode_produksi, id_pembelian, id_penampungan, tanggal_proses, tipe_tujuan, id_wadah_tujuan, id_hasil_produksi, berat_keluar, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

            foreach ($output_items as $outItem) {
                $itemBk = (float)$outItem['berat_keluar'];
                if ($itemBk <= 0) continue;
                $tipeTujuan = $outItem['tipe_tujuan'];
                $idWtItem = !empty($outItem['id_wadah_tujuan']) ? (int)$outItem['id_wadah_tujuan'] : null;
                $idHpItem = !empty($outItem['id_hasil_produksi']) ? (int)$outItem['id_hasil_produksi'] : null;
                $itemKet = trim($outItem['keterangan'] ?? '');

                $stmtInsPdo->bind_param("isisssiids",
                    $id_detail,
                    $old['kode_produksi'],
                    $old['id_pembelian'],
                    $old['id_penampungan'],
                    $old['tanggal_proses'],
                    $tipeTujuan,
                    $idWtItem,
                    $idHpItem,
                    $itemBk,
                    $itemKet
                );
                $stmtInsPdo->execute();

                if ($tipeTujuan === 'wadah' && $idWtItem > 0) {
                    $conn->query("UPDATE bb_wadah_tahap SET total_masuk = total_masuk + $itemBk, stok_tersedia = stok_tersedia + $itemBk WHERE id = $idWtItem");
                    $stmtKarungNew = $conn->query("SELECT nama_wadah, berat_per_karung FROM bb_wadah_tahap WHERE id = $idWtItem");
                    $bkNew = 25.0;
                    $nWadah = 'Wadah';
                    if ($stmtKarungNew && $rKN = $stmtKarungNew->fetch_assoc()) {
                        $bkNew = (float)($rKN['berat_per_karung'] ?? 25.0);
                        $nWadah = $rKN['nama_wadah'];
                    }
                    $krgNew = $bkNew > 0 ? round($itemBk / $bkNew, 1) : 0;
                    $ketMutMasuk = "Hasil timbang tahap " . $nama_tahap . " (" . number_format($itemBk, 0, ',', '.') . " Kg" . (!empty($itemKet) ? " - " . $itemKet : "") . ")";

                    $stmtInsMut = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, id_proses_detail, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, ?, 'masuk', ?, ?, ?)");
                    $stmtInsMut->bind_param("isidds", $idWtItem, $old['kode_produksi'], $id_detail, $itemBk, $krgNew, $ketMutMasuk);
                    $stmtInsMut->execute();

                    $infoTujuanItems[] = htmlspecialchars($nWadah) . " (" . number_format($itemBk, 0, ',', '.') . " Kg)";
                } elseif ($tipeTujuan === 'produk' && $idHpItem > 0) {
                    $conn->query("UPDATE bb_hasil_produksi SET jumlah = jumlah + $itemBk WHERE id = $idHpItem");
                    $resHP = $conn->query("SELECT nama_produk FROM bb_hasil_produksi WHERE id = $idHpItem LIMIT 1");
                    $namaProduk = ($resHP && $rHP = $resHP->fetch_assoc()) ? $rHP['nama_produk'] : 'Produk Jadi';

                    $catatanFinal = "Otomatis dari hasil pengerjaan tahap " . $nama_tahap . (!empty($itemKet) ? " (" . $itemKet . ")" : "");
                    $id_pen_val_act = !empty($old['id_penampungan']) ? (int)$old['id_penampungan'] : null;
                    $kode_act = !empty($old['kode_produksi']) ? $old['kode_produksi'] : null;
                    $stmtInsFin = $conn->prepare("INSERT INTO bb_produksi_harian_final (id_pembelian, kode_produksi, id_penampungan, id_proses_detail, tanggal, nama_produk, jumlah_kg, catatan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtInsFin->bind_param("isisssds", $old['id_pembelian'], $kode_act, $id_pen_val_act, $id_detail, $old['tanggal_proses'], $namaProduk, $itemBk, $catatanFinal);
                    $stmtInsFin->execute();
                    $stmtInsFin->close();

                    $infoTujuanItems[] = "🏆 " . htmlspecialchars($namaProduk) . " (" . number_format($itemBk, 0, ',', '.') . " Kg)";
                } else {
                    $infoTujuanItems[] = "Tanpa Wadah (" . number_format($itemBk, 0, ',', '.') . " Kg)";
                }
            }
            $stmtInsPdo->close();
        }

        // 5. Penyesuaian Bahan Tambahan (bb_produksi_pengeluaran_lain & stok bb_bahan_tambahan)
        // Ambil data bahan tambahan lama yang terhubung dengan proses detail ini
        $resOldBt = $conn->query("SELECT id, id_bahan_tambahan, jumlah FROM bb_produksi_pengeluaran_lain WHERE id_proses_detail = $id_detail AND jenis_pengeluaran = 'bahan_tambahan'");
        $oldBtList = [];
        if ($resOldBt) {
            while ($rOldBt = $resOldBt->fetch_assoc()) {
                $oldBtList[] = $rOldBt;
            }
        }

        // Kembalikan alokasi stok bahan tambahan lama ke gudang terlebih dahulu
        if (!empty($oldBtList)) {
            $stmtKmbBt = $conn->prepare("UPDATE bb_bahan_tambahan SET jumlah_berat = jumlah_berat + ? WHERE id = ?");
            foreach ($oldBtList as $obt) {
                $jmlOld = (float)$obt['jumlah'];
                $btIdOld = (int)$obt['id_bahan_tambahan'];
                if ($btIdOld > 0 && $jmlOld > 0) {
                    $stmtKmbBt->bind_param("di", $jmlOld, $btIdOld);
                    $stmtKmbBt->execute();
                }
            }
            // Hapus pengeluaran bahan tambahan lama untuk proses detail ini
            $conn->query("DELETE FROM bb_produksi_pengeluaran_lain WHERE id_proses_detail = $id_detail AND jenis_pengeluaran = 'bahan_tambahan'");
        }

        // Hitung ulang dan catat bahan tambahan baru berdasarkan berat masuk & resep tahap baru
        if ($berat_masuk > 0 && !empty($id_pm_val)) {
            $stmtMasterResep = $conn->prepare("SELECT resep_default FROM bb_proses_master WHERE id = ? LIMIT 1");
            $stmtMasterResep->bind_param("i", $id_pm_val);
            $stmtMasterResep->execute();
            $resMaster = $stmtMasterResep->get_result()->fetch_assoc();

            if ($resMaster && !empty($resMaster['resep_default'])) {
                $decodedResep = json_decode($resMaster['resep_default'], true);
                $basisUtama = 1000.0;
                $decodedItems = [];

                if (is_array($decodedResep) && isset($decodedResep['basis_utama'])) {
                    $basisUtama = (float)$decodedResep['basis_utama'];
                    if ($basisUtama <= 0) $basisUtama = 1000.0;
                    $decodedItems = is_array($decodedResep['items']) ? $decodedResep['items'] : [];
                } elseif (is_array($decodedResep)) {
                    $decodedItems = $decodedResep;
                }

                $itemsToProcess = [];
                foreach ($decodedItems as $dItem) {
                    $bId = (int)($dItem['id'] ?? $dItem['id_bahan_tambahan'] ?? 0);
                    $tipe = ($dItem['tipe'] ?? 'persen') === 'satuan' ? 'satuan' : 'persen';
                    $nilai = (float)($dItem['nilai'] ?? 0);
                    $itemBasis = (float)($dItem['basis_utama'] ?? $basisUtama);
                    if ($itemBasis <= 0) $itemBasis = 1000.0;

                    if ($bId > 0 && $nilai > 0) {
                        $itemsToProcess[] = [
                            'id' => $bId,
                            'tipe' => $tipe,
                            'nilai' => $nilai,
                            'basis_utama' => $itemBasis
                        ];
                    }
                }

                if (!empty($itemsToProcess)) {
                    $stmtBtInfo = $conn->prepare("SELECT id, nama_bahan, satuan, harga_per_satuan, jumlah_berat, stok_minimum FROM bb_bahan_tambahan WHERE id = ? FOR UPDATE");
                    $stmtUpdStokBt = $conn->prepare("UPDATE bb_bahan_tambahan SET jumlah_berat = GREATEST(0, jumlah_berat - ?) WHERE id = ?");
                    $stmtInsPpl = $conn->prepare("INSERT INTO bb_produksi_pengeluaran_lain 
                        (id_pembelian, kode_produksi, id_penampungan, id_proses_detail, tahap_produksi, tanggal, jenis_pengeluaran, kategori, id_bahan_tambahan, nama_pengeluaran, jumlah, satuan, harga_satuan, total_biaya, catatan) 
                        VALUES (?, ?, ?, ?, ?, ?, 'bahan_tambahan', 'Bahan Tambahan', ?, ?, ?, ?, ?, ?, ?)");

                    $id_pem_act = (int)$old['id_pembelian'];
                    $kode_prod_act = $old['kode_produksi'];
                    $id_pen_act = (int)($old['id_penampungan'] ?? 0);
                    $tgl_act = $old['tanggal_proses'];

                    foreach ($itemsToProcess as $pItem) {
                        $btId = $pItem['id'];
                        $stmtBtInfo->bind_param("i", $btId);
                        $stmtBtInfo->execute();
                        $btRow = $stmtBtInfo->get_result()->fetch_assoc();
                        if (!$btRow) continue;

                        $tipeUkuran = $pItem['tipe'];
                        $nilaiUkuran = $pItem['nilai'];
                        $basisUtamaItem = (float)$pItem['basis_utama'];
                        $jumlahPakai = 0.0;

                        if ($tipeUkuran === 'persen') {
                            $jumlahPakai = round(($nilaiUkuran / 100.0) * (float)$berat_masuk, 2);
                            $catatanBt = "Standar Bahan Tahap " . $nama_tahap . " (" . $nilaiUkuran . "% = " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . " untuk " . number_format($berat_masuk, 0, ',', '.') . " Kg)";
                        } else {
                            $rasio = (float)$berat_masuk > 0 ? ((float)$berat_masuk / $basisUtamaItem) : 1.0;
                            $jumlahPakai = round($rasio * $nilaiUkuran, 2);
                            $catatanBt = "Standar Bahan Tahap " . $nama_tahap . " (" . number_format($nilaiUkuran, 2, ',', '.') . " " . $btRow['satuan'] . " per " . number_format($basisUtamaItem, 0, ',', '.') . " Kg bahan utama = " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . " untuk " . number_format($berat_masuk, 0, ',', '.') . " Kg)";
                        }

                        if ($jumlahPakai <= 0) continue;

                        // Cek ketersediaan stok di bb_bahan_tambahan
                        $stokTersedia = (float)$btRow['jumlah_berat'];
                        if ($stokTersedia < $jumlahPakai) {
                            throw new Exception("Stok bahan tambahan '" . $btRow['nama_bahan'] . "' tidak mencukupi untuk penyesuaian tahap " . $nama_tahap . "! Dibutuhkan: " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . ", namun stok tersedia hanya: " . number_format($stokTersedia, 2, ',', '.') . " " . $btRow['satuan'] . ".");
                        }

                        $satuanBt = $btRow['satuan'];
                        $hargaSatuanBt = (float)$btRow['harga_per_satuan'];
                        $totalBiayaBt = round($jumlahPakai * $hargaSatuanBt, 2);
                        $namaPengeluaran = $btRow['nama_bahan'] . " (" . $nama_tahap . ")";

                        $stmtInsPpl->bind_param("isissisisdsdds", 
                            $id_pem_act, $kode_prod_act, $id_pen_act, $id_detail, $nama_tahap,
                            $tgl_act, $btId, $namaPengeluaran, $jumlahPakai, 
                            $satuanBt, $hargaSatuanBt, $totalBiayaBt, $catatanBt
                        );
                        $stmtInsPpl->execute();

                        $stmtUpdStokBt->bind_param("di", $jumlahPakai, $btId);
                        $stmtUpdStokBt->execute();
                    }
                }
            }
        }

        $conn->commit();
        // Hitung info susut untuk flash message edit
        $infoSusutEdit = '';
        if ($berat_masuk > 0 && $berat_keluar > 0) {
            $selisihEdit = $berat_masuk - $berat_keluar;
            $pctEdit = ($selisihEdit / $berat_masuk) * 100;
            $satuanEdit = 'Kg'; // bb_proses_detail tidak punya kolom satuan
            if ($selisihEdit > 0) {
                $infoSusutEdit = " 📉 Susut: <strong>" . number_format($selisihEdit, 0, ',', '.') . " $satuanEdit (" . number_format($pctEdit, 1, ',', '.') . "%)</strong>.";
            } elseif ($selisihEdit < 0) {
                $infoSusutEdit = " 📈 Surplus: <strong>+" . number_format(abs($selisihEdit), 0, ',', '.') . " $satuanEdit (+" . number_format(abs($pctEdit), 1, ',', '.') . "%)</strong>.";
            }
        }
        $infoTujuanEdit = !empty($infoTujuanItems) ? " Output: <strong>" . implode(', ', $infoTujuanItems) . "</strong>." : "";
        $_SESSION['success'] = "Data aktivitas tahap <strong>" . htmlspecialchars($nama_tahap) . "</strong> berhasil diperbarui." . $infoSusutEdit . $infoTujuanEdit;
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['error'] = "Gagal memperbarui aktivitas: " . $e->getMessage();
    }

    header("Location: " . $redirect_to);
    exit();
}

// -------------------------------------------------------------
// POST: Tambah Aktivitas Produksi Harian / Proses Tahap
// -------------------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: index.php");
    exit();
}

$id_pembelian = (int)($_POST['id_pembelian'] ?? 0);
$id_penampungan = (int)($_POST['id_penampungan'] ?? 0);
$id_kontainer = (int)($_POST['id_kontainer'] ?? 0);
$kode_produksi = trim($_POST['kode_produksi'] ?? '');
$redirect_to = $_POST['redirect_to'] ?? 'index.php';

$nama_tahap = trim($_POST['nama_tahap'] ?? '');
$jenis_pekerjaan = ($_POST['jenis_pekerjaan'] ?? 'harian') === 'borongan' ? 'borongan' : 'harian';
$id_packing_fee = null;
if ($jenis_pekerjaan === 'borongan') {
    $id_pf = (int)($_POST['id_packing_fee'] ?? 0);
    if ($id_pf > 0) $id_packing_fee = $id_pf;
}
$tanggal_proses = !empty($_POST['tanggal_proses']) ? $_POST['tanggal_proses'] : date('Y-m-d');
$catatan = trim($_POST['catatan'] ?? '');

// Format angka berat masuk dan keluar
$sumber_bahan = $_POST['sumber_bahan'] ?? 'mentah';
$id_wadah_asal = (int)($_POST['id_wadah_asal'] ?? 0);
$berat_masuk = unformat_number_sql($_POST['berat_masuk'] ?? '0');

// Parse output dinamis (bisa > 1 output)
$output_items = [];
if (isset($_POST['output_berat']) && is_array($_POST['output_berat'])) {
    $raw_berats = $_POST['output_berat'];
    $raw_tujuans = $_POST['output_tujuan'] ?? [];
    $raw_kets = $_POST['output_keterangan'] ?? [];

    foreach ($raw_berats as $idx => $rawB) {
        $bVal = (float)unformat_number_sql($rawB ?? '0');
        if ($bVal <= 0) continue;
        $tujuanVal = trim($raw_tujuans[$idx] ?? '0');
        $ketVal = trim($raw_kets[$idx] ?? '');

        $tipe_tujuan = 'none';
        $id_wt = null;
        $id_hp = null;

        if (strpos($tujuanVal, 'produk_') === 0) {
            $tipe_tujuan = 'produk';
            $id_hp = (int)substr($tujuanVal, 7);
        } elseif (strpos($tujuanVal, 'wadah_') === 0) {
            $tipe_tujuan = 'wadah';
            $id_wt = (int)substr($tujuanVal, 6);
        } elseif (is_numeric($tujuanVal) && (int)$tujuanVal > 0) {
            $tipe_tujuan = 'wadah';
            $id_wt = (int)$tujuanVal;
        }

        $output_items[] = [
            'berat_keluar' => $bVal,
            'tipe_tujuan' => $tipe_tujuan,
            'id_wadah_tujuan' => $id_wt,
            'id_hasil_produksi' => $id_hp,
            'keterangan' => $ketVal
        ];
    }
}

// Fallback legacy jika form lama
if (empty($output_items) && !empty($_POST['berat_keluar'])) {
    $legacy_bk = (float)unformat_number_sql($_POST['berat_keluar'] ?? '0');
    if ($legacy_bk > 0) {
        $id_wadah_tujuan_raw = isset($_POST['id_wadah_tujuan']) ? trim($_POST['id_wadah_tujuan']) : (!empty($_POST['simpan_ke_wadah']) ? 'auto' : '0');
        $tipe_tujuan = 'none';
        $id_wt = null;
        $id_hp = null;
        if (strpos($id_wadah_tujuan_raw, 'produk_') === 0) {
            $tipe_tujuan = 'produk';
            $id_hp = (int)substr($id_wadah_tujuan_raw, 7);
        } elseif (strpos($id_wadah_tujuan_raw, 'wadah_') === 0) {
            $tipe_tujuan = 'wadah';
            $id_wt = (int)substr($id_wadah_tujuan_raw, 6);
        } elseif (is_numeric($id_wadah_tujuan_raw) && (int)$id_wadah_tujuan_raw > 0) {
            $tipe_tujuan = 'wadah';
            $id_wt = (int)$id_wadah_tujuan_raw;
        }
        $output_items[] = [
            'berat_keluar' => $legacy_bk,
            'tipe_tujuan' => $tipe_tujuan,
            'id_wadah_tujuan' => $id_wt,
            'id_hasil_produksi' => $id_hp,
            'keterangan' => ''
        ];
    }
}

$berat_keluar = 0.0;
$primary_wadah_tujuan = null;
$primary_hasil_produksi = null;
foreach ($output_items as $item) {
    $berat_keluar += $item['berat_keluar'];
    if (!$primary_wadah_tujuan && !empty($item['id_wadah_tujuan'])) {
        $primary_wadah_tujuan = (int)$item['id_wadah_tujuan'];
    }
    if (!$primary_hasil_produksi && !empty($item['id_hasil_produksi'])) {
        $primary_hasil_produksi = (int)$item['id_hasil_produksi'];
    }
}

if ($id_pembelian <= 0 && empty($kode_produksi) && $id_penampungan <= 0) {
    die("Error: Parameter pembelian/kelompok produksi tidak valid.");
}

if (empty($nama_tahap)) {
    $_SESSION['error'] = "Nama tahap wajib diisi.";
    header("Location: " . $redirect_to);
    exit();
}

$conn->begin_transaction();

try {
    // 1. Ambil info kelompok pembelian bahan baku
    if ($id_pembelian > 0) {
        $sqlPA = "SELECT pa.*, bm.satuan, bm.nama_bahan FROM bb_pembelian_awal pa JOIN bb_bahan_master bm ON bm.id = pa.id_bahan WHERE pa.id = ?";
        $stmtPA = $conn->prepare($sqlPA);
        $stmtPA->bind_param("i", $id_pembelian);
        $stmtPA->execute();
        $groupInfo = $stmtPA->get_result()->fetch_assoc();
    } else {
        $sqlPA = "SELECT pd.*, bm.satuan, bm.nama_bahan FROM bb_proses_detail pd JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian JOIN bb_bahan_master bm ON bm.id = pa.id_bahan WHERE pd.kode_produksi = ? LIMIT 1";
        $stmtPA = $conn->prepare($sqlPA);
        $stmtPA->bind_param("s", $kode_produksi);
        $stmtPA->execute();
        $groupInfo = $stmtPA->get_result()->fetch_assoc();
        $id_pembelian = (int)($groupInfo['id_pembelian'] ?? 0);
    }

    if (!$groupInfo) {
        throw new Exception("Informasi bahan baku tidak ditemukan.");
    }

    $satuan = $groupInfo['satuan'] ?? 'Kg';

    // Jika kode_produksi kosong, generate kode produksi harian atau master
    if (empty($kode_produksi)) {
        // Cek apakah sudah ada kode produksi untuk kelompok ini
        $stmtChkKode = $conn->query("SELECT kode_produksi FROM bb_proses_detail WHERE id_pembelian = $id_pembelian AND kode_produksi IS NOT NULL AND kode_produksi != '' LIMIT 1");
        if ($stmtChkKode && $rKod = $stmtChkKode->fetch_assoc()) {
            $kode_produksi = $rKod['kode_produksi'];
        } else {
            $kode_produksi = 'PRD-' . date('Ymd', strtotime($tanggal_proses)) . '-' . sprintf('%03d', $id_pembelian);
        }
    }

    // Jika id_penampungan belum ada dan kode_produksi ada, cek apakah batch ini terikat ke penampungan di bb_proses_detail
    if ($id_penampungan <= 0 && !empty($kode_produksi)) {
        $resPn = $conn->query("SELECT id_penampungan FROM bb_proses_detail WHERE kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "' AND id_penampungan IS NOT NULL AND id_penampungan > 0 LIMIT 1");
        if ($resPn && $rPn = $resPn->fetch_assoc()) {
            $id_penampungan = (int)$rPn['id_penampungan'];
        }
    }
    if ($id_kontainer <= 0 && !empty($groupInfo['id_kontainer'])) {
        $id_kontainer = (int)$groupInfo['id_kontainer'];
    }

    // Tentukan tahap_ke
    if (!empty($kode_produksi)) {
        $resNextT = $conn->query("SELECT COALESCE(MAX(tahap_ke), 0) + 1 as next_t FROM bb_proses_detail WHERE kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "' AND status = 'aktif'");
    } else {
        $resNextT = $conn->query("SELECT COALESCE(MAX(tahap_ke), 0) + 1 as next_t FROM bb_proses_detail WHERE id_pembelian = $id_pembelian AND status = 'aktif'");
    }
    $next_stage = (int)($resNextT->fetch_assoc()['next_t'] ?? 1);

    // 2. LOGIKA SUMBER BAHAN: POTONG STOK DARI WADAH ASAL JIKA DIAMBIL DARI WADAH
    $wadahAsalInfo = null;
    if ($sumber_bahan === 'wadah') {
        if ($id_wadah_asal <= 0) {
            throw new Exception("Silakan pilih Wadah Sumber Bahan terlebih dahulu.");
        }
        $stmtWA = $conn->prepare("SELECT * FROM bb_wadah_tahap WHERE id = ? FOR UPDATE");
        $stmtWA->bind_param("i", $id_wadah_asal);
        $stmtWA->execute();
        $wadahAsalInfo = $stmtWA->get_result()->fetch_assoc();

        if (!$wadahAsalInfo) {
            throw new Exception("Wadah sumber bahan tidak ditemukan.");
        }

        if ($berat_masuk <= 0) {
            throw new Exception("Jumlah bahan yang diambil dari wadah " . $wadahAsalInfo['nama_wadah'] . " harus lebih dari 0.");
        }

        if ($berat_masuk > (float)$wadahAsalInfo['stok_tersedia']) {
            throw new Exception("Stok wadah '" . $wadahAsalInfo['nama_wadah'] . "' tidak mencukupi (Tersedia: " . number_format($wadahAsalInfo['stok_tersedia'], 0, ',', '.') . " Kg, diminta: " . number_format($berat_masuk, 0, ',', '.') . " Kg).");
        }

        // Potong stok wadah asal
        $stmtUpdWA = $conn->prepare("UPDATE bb_wadah_tahap SET total_keluar = total_keluar + ?, stok_tersedia = stok_tersedia - ? WHERE id = ?");
        $stmtUpdWA->bind_param("ddi", $berat_masuk, $berat_masuk, $id_wadah_asal);
        $stmtUpdWA->execute();

        // Catat mutasi keluar wadah asal
        $karungKeluar = round($berat_masuk / (float)$wadahAsalInfo['berat_per_karung'], 1);
        $ketMutKeluar = "Diambil untuk pengerjaan tahap " . $nama_tahap . " (Tgl: " . date('d/m/Y', strtotime($tanggal_proses)) . ")";
        $stmtMutKeluar = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, 'keluar', ?, ?, ?)");
        $stmtMutKeluar->bind_param("isdds", $id_wadah_asal, $kode_produksi, $berat_masuk, $karungKeluar, $ketMutKeluar);
        $stmtMutKeluar->execute();
    } else {
        $id_wadah_asal = 0; // dari bahan mentah
    }

    // 3. LOGIKA OUTPUT: HITUNG DAN TENTUKAN PRIMARY OUTPUT
    $id_w_asal_val   = $id_wadah_asal > 0 ? $id_wadah_asal : null;
    $id_w_tujuan_val = ($primary_wadah_tujuan > 0 && $berat_keluar > 0) ? $primary_wadah_tujuan : null;
    $id_hp_val       = ($primary_hasil_produksi > 0 && $berat_keluar > 0) ? $primary_hasil_produksi : null;
    $id_pen_val      = $id_penampungan > 0 ? $id_penampungan : null;
    $id_kont_val     = $id_kontainer > 0 ? $id_kontainer : null;

    // Cari atau daftarkan id_proses_master untuk bahan ini
    $id_pm_val = null;
    $id_bahan_cur = (int)($groupInfo['id_bahan'] ?? 1);
    $stmtPM = $conn->prepare("SELECT id FROM bb_proses_master WHERE id_bahan = ? AND LOWER(TRIM(nama_proses)) = LOWER(TRIM(?)) LIMIT 1");
    if ($stmtPM) {
        $stmtPM->bind_param("is", $id_bahan_cur, $nama_tahap);
        $stmtPM->execute();
        $rPM = $stmtPM->get_result()->fetch_assoc();
        if ($rPM) {
            $id_pm_val = (int)$rPM['id'];
        } elseif (!empty($nama_tahap)) {
            $resMax = $conn->query("SELECT COALESCE(MAX(urutan_tahap), 0) + 1 as next_u FROM bb_proses_master WHERE id_bahan = $id_bahan_cur");
            $next_u = $resMax ? (int)$resMax->fetch_assoc()['next_u'] : 1;
            $stmtInsPm = $conn->prepare("INSERT INTO bb_proses_master (id_bahan, nama_proses, urutan_tahap) VALUES (?, ?, ?)");
            if ($stmtInsPm) {
                $stmtInsPm->bind_param("isi", $id_bahan_cur, $nama_tahap, $next_u);
                if ($stmtInsPm->execute()) {
                    $id_pm_val = (int)$stmtInsPm->insert_id;
                }
            }
        }
    }

    // Deteksi metode_produksi (tertimbang atau belum_tertimbang)
    $metode_produksi_val = 'tertimbang';
    if (!empty($_POST['metode_produksi']) && in_array($_POST['metode_produksi'], ['tertimbang', 'belum_tertimbang'])) {
        $metode_produksi_val = $_POST['metode_produksi'];
    } else {
        $stmtCekMet = $conn->prepare("SELECT metode_produksi FROM bb_proses_detail WHERE (kode_produksi = ? OR id_pembelian = ?) AND metode_produksi IS NOT NULL LIMIT 1");
        $stmtCekMet->bind_param("si", $kode_produksi, $id_pembelian);
        $stmtCekMet->execute();
        $rMet = $stmtCekMet->get_result()->fetch_assoc();
        if ($rMet && !empty($rMet['metode_produksi'])) {
            $metode_produksi_val = $rMet['metode_produksi'];
        }
    }

    // 4. INSERT KE BB_PROSES_DETAIL
    // Catatan: Kolom 'penyusutan' adalah GENERATED ALWAYS STORED column di MySQL (otomatis dihitung berat_masuk - berat_keluar)
    $sqlInsert = "INSERT INTO bb_proses_detail 
        (kode_produksi, id_pembelian, id_penampungan, id_kontainer, id_proses_master, id_wadah_asal, id_wadah_tujuan, id_hasil_produksi, tahap_ke, nama_tahap, jenis_pekerjaan, id_packing_fee, tanggal_proses, berat_masuk, berat_keluar, catatan, status, metode_produksi, status_batch) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif', ?, 'berjalan')";
    $stmtInsert = $conn->prepare($sqlInsert);
    if (!$stmtInsert) {
        throw new Exception("Gagal prepare insert proses detail: " . $conn->error);
    }
    $stmtInsert->bind_param("siiiiiiiissisddss",
        $kode_produksi, $id_pembelian, $id_pen_val, $id_kont_val, $id_pm_val,
        $id_w_asal_val, $id_w_tujuan_val, $id_hp_val,
        $next_stage, $nama_tahap, $jenis_pekerjaan, $id_packing_fee, $tanggal_proses,
        $berat_masuk, $berat_keluar, $catatan, $metode_produksi_val
    );
    if (!$stmtInsert->execute()) {
        throw new Exception("Gagal menyimpan aktivitas produksi: " . $stmtInsert->error);
    }
    $last_inserted_pd_id = $stmtInsert->insert_id;

    // 4b. SINKRONISASI PENUGASAN KARYAWAN TAHAP INI (OPSI B)
    if (!empty($_POST['karyawan_tahap_ids']) && is_array($_POST['karyawan_tahap_ids'])) {
        $kIds = array_values(array_filter(array_map('intval', $_POST['karyawan_tahap_ids'])));
        if (!empty($kIds)) {
            foreach ($kIds as $kId) {
                $stmtCekPk = $conn->prepare("SELECT id FROM bb_proses_karyawan WHERE (kode_produksi = ? OR id_pembelian = ?) AND tanggal = ? AND id_karyawan = ? LIMIT 1");
                $stmtCekPk->bind_param("sisi", $kode_produksi, $id_pembelian, $tanggal_proses, $kId);
                $stmtCekPk->execute();
                $rCekPk = $stmtCekPk->get_result()->fetch_assoc();
                $stmtCekPk->close();

                if ($rCekPk) {
                    $pkId = (int)$rCekPk['id'];
                    $stmtUpdPk = $conn->prepare("UPDATE bb_proses_karyawan SET id_proses_detail = ?, id_proses_master = ?, nama_tahap = ? WHERE id = ?");
                    $stmtUpdPk->bind_param("iisi", $last_inserted_pd_id, $id_pm_val, $nama_tahap, $pkId);
                    $stmtUpdPk->execute();
                    $stmtUpdPk->close();
                } else {
                    $stmtKInfo = $conn->prepare("SELECT id, nama, gaji FROM bb_karyawan WHERE id = ? LIMIT 1");
                    $stmtKInfo->bind_param("i", $kId);
                    $stmtKInfo->execute();
                    $kInfo = $stmtKInfo->get_result()->fetch_assoc();
                    $stmtKInfo->close();

                    if ($kInfo) {
                        $gajiK = (float)$kInfo['gaji'];
                        $stmtInsPkAuto = $conn->prepare("INSERT INTO bb_proses_karyawan 
                            (id_pembelian, tanggal, kode_produksi, id_penampungan, id_proses_detail, id_proses_master, nama_tahap, id_karyawan, id_divisi, nama_divisi, tipe_gaji, tipe_jam_kerja, jam_kerja, gaji_pokok_harian, upah_harian, upah_diterima) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'harian', 'full_day', 8.00, ?, ?, ?)");
                        $stmtInsPkAuto->bind_param("issiiisissddd",
                            $id_pembelian,
                            $tanggal_proses,
                            $kode_produksi,
                            $id_pen_val,
                            $last_inserted_pd_id,
                            $id_pm_val,
                            $nama_tahap,
                            $kId,
                            $id_pm_val,
                            $nama_tahap,
                            $gajiK,
                            $gajiK,
                            $gajiK
                        );
                        $stmtInsPkAuto->execute();
                        $stmtInsPkAuto->close();
                    }
                }
            }
        }
    }

    // 5. DISTRIBUSI OUTPUT KE BB_PROSES_DETAIL_OUTPUT, WADAH TUJUAN, DAN/ATAU PRODUK JADI
    $infoTujuanItems = [];
    if (!empty($output_items)) {
        $stmtInsPdo = $conn->prepare("INSERT INTO bb_proses_detail_output (id_proses_detail, kode_produksi, id_pembelian, id_penampungan, tanggal_proses, tipe_tujuan, id_wadah_tujuan, id_hasil_produksi, berat_keluar, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($output_items as $outItem) {
            $itemBk = (float)$outItem['berat_keluar'];
            if ($itemBk <= 0) continue;
            $tipeTujuan = $outItem['tipe_tujuan'];
            $idWtItem = !empty($outItem['id_wadah_tujuan']) ? (int)$outItem['id_wadah_tujuan'] : null;
            $idHpItem = !empty($outItem['id_hasil_produksi']) ? (int)$outItem['id_hasil_produksi'] : null;
            $itemKet = trim($outItem['keterangan'] ?? '');

            $stmtInsPdo->bind_param("isisssiids",
                $last_inserted_pd_id,
                $kode_produksi,
                $id_pembelian,
                $id_pen_val,
                $tanggal_proses,
                $tipeTujuan,
                $idWtItem,
                $idHpItem,
                $itemBk,
                $itemKet
            );
            $stmtInsPdo->execute();

            if ($tipeTujuan === 'wadah' && $idWtItem > 0) {
                // Pastikan kode produksi terisi di wadah jika belum
                $conn->query("UPDATE bb_wadah_tahap SET kode_produksi = '" . $conn->real_escape_string($kode_produksi) . "' WHERE id = $idWtItem AND (kode_produksi IS NULL OR kode_produksi = '')");
                $conn->query("UPDATE bb_wadah_tahap SET total_masuk = total_masuk + $itemBk, stok_tersedia = stok_tersedia + $itemBk WHERE id = $idWtItem");

                $stmtKarungNew = $conn->query("SELECT nama_wadah, berat_per_karung FROM bb_wadah_tahap WHERE id = $idWtItem");
                $bkNew = 25.0;
                $nWadah = 'Wadah';
                if ($stmtKarungNew && $rKN = $stmtKarungNew->fetch_assoc()) {
                    $bkNew = (float)($rKN['berat_per_karung'] ?? 25.0);
                    $nWadah = $rKN['nama_wadah'];
                }
                $krgNew = $bkNew > 0 ? round($itemBk / $bkNew, 1) : 0;
                $ketMutMasuk = "Hasil timbang tahap " . $nama_tahap . " (" . number_format($itemBk, 0, ',', '.') . " Kg" . (!empty($itemKet) ? " - " . $itemKet : "") . ", Tgl: " . date('d/m/Y', strtotime($tanggal_proses)) . ")";

                $stmtInsMut = $conn->prepare("INSERT INTO bb_wadah_mutasi (id_wadah, kode_produksi, id_proses_detail, tipe, jumlah_kg, jumlah_karung, keterangan) VALUES (?, ?, ?, 'masuk', ?, ?, ?)");
                $stmtInsMut->bind_param("isidds", $idWtItem, $kode_produksi, $last_inserted_pd_id, $itemBk, $krgNew, $ketMutMasuk);
                $stmtInsMut->execute();

                $infoTujuanItems[] = htmlspecialchars($nWadah) . " (" . number_format($itemBk, 0, ',', '.') . " Kg)";
            } elseif ($tipeTujuan === 'produk' && $idHpItem > 0) {
                $conn->query("UPDATE bb_hasil_produksi SET jumlah = jumlah + $itemBk WHERE id = $idHpItem");
                $resHP = $conn->query("SELECT nama_produk FROM bb_hasil_produksi WHERE id = $idHpItem LIMIT 1");
                $namaProduk = ($resHP && $rHP = $resHP->fetch_assoc()) ? $rHP['nama_produk'] : 'Produk Jadi';

                $catatanFinal = "Otomatis dari hasil pengerjaan tahap " . $nama_tahap . (!empty($itemKet) ? " (" . $itemKet . ")" : "");
                $stmtInsFin = $conn->prepare("INSERT INTO bb_produksi_harian_final (id_pembelian, kode_produksi, id_penampungan, id_proses_detail, tanggal, nama_produk, jumlah_kg, catatan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtInsFin->bind_param("isisssds", $id_pembelian, $kode_produksi, $id_pen_val, $last_inserted_pd_id, $tanggal_proses, $namaProduk, $itemBk, $catatanFinal);
                $stmtInsFin->execute();
                $stmtInsFin->close();

                $infoTujuanItems[] = "🏆 " . htmlspecialchars($namaProduk) . " (" . number_format($itemBk, 0, ',', '.') . " Kg)";
            } else {
                $infoTujuanItems[] = "Tanpa Wadah (" . number_format($itemBk, 0, ',', '.') . " Kg)";
            }
        }
        $stmtInsPdo->close();
    }

    // 6. PROSES BAHAN TAMBAHAN YANG DIGUNAKAN (OTOMATIS CATAT PENGELUARAN LAIN & POTONG STOK)
    $listBtDipakai = [];

    // Kumpulkan item bahan tambahan yang akan diproses (bisa dari input form atau dari formula master tahap)
    $itemsToProcess = [];
    if (!empty($_POST['bt_id']) && is_array($_POST['bt_id'])) {
        foreach ($_POST['bt_id'] as $idx => $rawBtId) {
            $btId = (int)$rawBtId;
            if ($btId <= 0) continue;
            $itemsToProcess[] = [
                'id' => $btId,
                'tipe' => ($_POST['bt_tipe'][$idx] ?? 'satuan') === 'persen' ? 'persen' : 'satuan',
                'nilai' => (float)unformat_number_sql($_POST['bt_nilai'][$idx] ?? 0),
                'jumlah' => !empty($_POST['bt_jumlah'][$idx]) ? (float)unformat_number_sql($_POST['bt_jumlah'][$idx]) : null,
                'source' => 'manual'
            ];
        }
    } else {
        // Otomatis dari master tahap (bb_proses_master.resep_default)
        if (!empty($id_pm_val)) {
            $stmtMasterResep = $conn->prepare("SELECT resep_default FROM bb_proses_master WHERE id = ? LIMIT 1");
            $stmtMasterResep->bind_param("i", $id_pm_val);
            $stmtMasterResep->execute();
            $resMaster = $stmtMasterResep->get_result()->fetch_assoc();
            if ($resMaster && !empty($resMaster['resep_default'])) {
                $decodedResep = json_decode($resMaster['resep_default'], true);
                $basisUtama = 1000.0;
                $decodedItems = [];

                if (is_array($decodedResep) && isset($decodedResep['basis_utama'])) {
                    $basisUtama = (float)$decodedResep['basis_utama'];
                    if ($basisUtama <= 0) $basisUtama = 1000.0;
                    $decodedItems = is_array($decodedResep['items']) ? $decodedResep['items'] : [];
                } elseif (is_array($decodedResep)) {
                    $decodedItems = $decodedResep;
                }

                foreach ($decodedItems as $dItem) {
                    $bId = (int)($dItem['id'] ?? $dItem['id_bahan_tambahan'] ?? 0);
                    $tipe = ($dItem['tipe'] ?? 'persen') === 'satuan' ? 'satuan' : 'persen';
                    $nilai = (float)($dItem['nilai'] ?? 0);
                    $itemBasis = (float)($dItem['basis_utama'] ?? $basisUtama);
                    if ($itemBasis <= 0) $itemBasis = 1000.0;

                    if ($bId > 0 && $nilai > 0) {
                        $itemsToProcess[] = [
                            'id' => $bId,
                            'tipe' => $tipe,
                            'nilai' => $nilai,
                            'basis_utama' => $itemBasis,
                            'jumlah' => null,
                            'source' => 'auto'
                        ];
                    }
                }
            }
        }
    }

    if (!empty($itemsToProcess)) {
        $stmtBtInfo = $conn->prepare("SELECT id, nama_bahan, satuan, harga_per_satuan, jumlah_berat, stok_minimum FROM bb_bahan_tambahan WHERE id = ? FOR UPDATE");
        $stmtUpdStokBt = $conn->prepare("UPDATE bb_bahan_tambahan SET jumlah_berat = GREATEST(0, jumlah_berat - ?) WHERE id = ?");
        $stmtInsPpl = $conn->prepare("INSERT INTO bb_produksi_pengeluaran_lain 
            (id_pembelian, kode_produksi, id_penampungan, id_proses_detail, tahap_produksi, tanggal, jenis_pengeluaran, kategori, id_bahan_tambahan, nama_pengeluaran, jumlah, satuan, harga_satuan, total_biaya, catatan) 
            VALUES (?, ?, ?, ?, ?, ?, 'bahan_tambahan', 'Bahan Tambahan', ?, ?, ?, ?, ?, ?, ?)");

        foreach ($itemsToProcess as $pItem) {
            $btId = $pItem['id'];
            $stmtBtInfo->bind_param("i", $btId);
            $stmtBtInfo->execute();
            $btRow = $stmtBtInfo->get_result()->fetch_assoc();
            if (!$btRow) continue;

            $tipeUkuran = $pItem['tipe'];
            $nilaiUkuran = $pItem['nilai'];
            $basisUtama = (float)($pItem['basis_utama'] ?? 1000.0);
            if ($basisUtama <= 0) $basisUtama = 1000.0;
            $jumlahPakai = 0.0;

            if ($tipeUkuran === 'persen') {
                $jumlahPakai = round(($nilaiUkuran / 100.0) * (float)$berat_masuk, 2);
                $catatanBt = "Standar Bahan Tahap " . $nama_tahap . " (" . $nilaiUkuran . "% = " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . " untuk " . number_format($berat_masuk, 0, ',', '.') . " Kg)";
            } else {
                // Mode satuan: misal 50 Kg per 1.000 Kg bahan utama.
                // Jika berat masuk 2.000 Kg, maka jumlah pakai = (2.000 / 1.000) * 50 Kg = 100 Kg.
                if ($pItem['jumlah'] !== null) {
                    $jumlahPakai = (float)$pItem['jumlah'];
                } else {
                    $rasio = (float)$berat_masuk > 0 ? ((float)$berat_masuk / $basisUtama) : 1.0;
                    $jumlahPakai = round($rasio * $nilaiUkuran, 2);
                }
                $catatanBt = "Standar Bahan Tahap " . $nama_tahap . " (" . number_format($nilaiUkuran, 2, ',', '.') . " " . $btRow['satuan'] . " per " . number_format($basisUtama, 0, ',', '.') . " Kg bahan utama = " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . " untuk " . number_format($berat_masuk, 0, ',', '.') . " Kg)";
            }

            if ($jumlahPakai <= 0) continue;

            // Validasi ketersediaan stok di Tabel 2 Bahan Tambahan
            $stokTersedia = (float)$btRow['jumlah_berat'];
            if ($stokTersedia < $jumlahPakai) {
                throw new Exception("Stok bahan tambahan '" . $btRow['nama_bahan'] . "' tidak mencukupi untuk tahap " . $nama_tahap . "! Dibutuhkan: " . number_format($jumlahPakai, 2, ',', '.') . " " . $btRow['satuan'] . ", namun stok tersedia hanya: " . number_format($stokTersedia, 2, ',', '.') . " " . $btRow['satuan'] . ". Silakan tambah stok di menu Stok Bahan terlebih dahulu.");
            }

            $satuanBt = $btRow['satuan'];
            $hargaSatuanBt = (float)$btRow['harga_per_satuan'];
            $totalBiayaBt = round($jumlahPakai * $hargaSatuanBt, 2);
            $namaPengeluaran = $btRow['nama_bahan'] . " (" . $nama_tahap . ")";

            // 1. Catat ke bb_produksi_pengeluaran_lain
            $stmtInsPpl->bind_param("isissisisdsdds", 
                $id_pembelian, $kode_produksi, $id_pen_val, $last_inserted_pd_id, $nama_tahap,
                $tanggal_proses, $btId, $namaPengeluaran, $jumlahPakai, 
                $satuanBt, $hargaSatuanBt, $totalBiayaBt, $catatanBt
            );
            $stmtInsPpl->execute();

            // 2. Kurangi stok di bb_bahan_tambahan
            $stmtUpdStokBt->bind_param("di", $jumlahPakai, $btId);
            $stmtUpdStokBt->execute();

            $stokSisa = $stokTersedia - $jumlahPakai;
            $warningMin = "";
            $stokMin = (float)($btRow['stok_minimum'] ?? 0);
            if ($stokMin > 0 && $stokSisa <= $stokMin) {
                $warningMin = " <span class='text-amber-800'>(⚠️ sisa: " . number_format($stokSisa, 2, ',', '.') . " " . $satuanBt . " - menyentuh batas bawah)</span>";
            }

            $listBtDipakai[] = htmlspecialchars($btRow['nama_bahan']) . " (" . number_format($jumlahPakai, 2, ',', '.') . " " . $satuanBt . ")" . $warningMin;
        }

        // 7. SIMPAN FORMULA INI SEBAGAI RESEP BAWAAN TAHAP JIKA DICENTANG
        if (!empty($_POST['simpan_resep_default']) && !empty($nama_tahap) && !empty($id_pembelian)) {
            $qBahan = $conn->query("SELECT id_bahan FROM bb_pembelian_awal WHERE id = $id_pembelian LIMIT 1");
            $idBahanBatch = ($qBahan && $rB = $qBahan->fetch_assoc()) ? (int)$rB['id_bahan'] : 1;

            $resepArr = [];
            if (!empty($_POST['bt_id']) && is_array($_POST['bt_id'])) {
                foreach ($_POST['bt_id'] as $idx => $rawBid) {
                    $bid = (int)$rawBid;
                    if ($bid > 0) {
                        $resepArr[] = [
                            'id' => $bid,
                            'tipe' => ($_POST['bt_tipe'][$idx] ?? 'satuan') === 'persen' ? 'persen' : 'satuan',
                            'nilai' => (float)unformat_number_sql($_POST['bt_nilai'][$idx] ?? 0)
                        ];
                    }
                }
            }

            $resepJson = !empty($resepArr) ? json_encode($resepArr) : null;
            $stmtUpdResep = $conn->prepare("UPDATE bb_proses_master SET resep_default = ? WHERE id_bahan = ? AND nama_proses = ?");
            if ($stmtUpdResep) {
                $stmtUpdResep->bind_param("sis", $resepJson, $idBahanBatch, $nama_tahap);
                $stmtUpdResep->execute();
                $stmtUpdResep->close();
            }
        }
    }

    $conn->commit();

    $infoTujuan = !empty($infoTujuanItems) ? " Output: <strong>" . implode(', ', $infoTujuanItems) . "</strong>." : "";
    $infoPotong = $id_wadah_asal > 0 ? " (Mengambil " . number_format($berat_masuk, 0, ',', '.') . " Kg dari " . htmlspecialchars($wadahAsalInfo['nama_wadah']) . ")" : "";
    $infoBt = !empty($listBtDipakai) ? " 🧪 Bahan Tambahan: <strong>" . implode(', ', $listBtDipakai) . "</strong>." : "";
    // Info susut: hanya tampil jika kedua nilai ada
    $infoSusut = '';
    if ($berat_masuk > 0 && $berat_keluar > 0) {
        $selisihSusut = $berat_masuk - $berat_keluar;
        $pctSusut = ($selisihSusut / $berat_masuk) * 100;
        if ($selisihSusut > 0) {
            $infoSusut = " 📉 Susut: <strong>" . number_format($selisihSusut, 0, ',', '.') . " $satuan (" . number_format($pctSusut, 1, ',', '.') . "%)</strong>.";
        } elseif ($selisihSusut < 0) {
            $infoSusut = " 📈 Surplus: <strong>+" . number_format(abs($selisihSusut), 0, ',', '.') . " $satuan (+" . number_format(abs($pctSusut), 1, ',', '.') . "%)</strong>.";
        }
    }
    $_SESSION['success'] = "Aktivitas tahap <strong>" . htmlspecialchars($nama_tahap) . "</strong> pada tanggal <strong>" . date('d M Y', strtotime($tanggal_proses)) . "</strong> berhasil dicatat. Input: <strong>" . number_format($berat_masuk, 0, ',', '.') . " $satuan</strong>, Hasil: <strong>" . number_format($berat_keluar, 0, ',', '.') . " $satuan</strong>." . $infoSusut . $infoPotong . $infoTujuan . $infoBt;

} catch (Exception $e) {
    $conn->rollback();
    $_SESSION['error'] = "Gagal memproses produksi: " . $e->getMessage();
}

$redirect_target = $redirect_to;
header("Location: " . $redirect_target);
exit();
