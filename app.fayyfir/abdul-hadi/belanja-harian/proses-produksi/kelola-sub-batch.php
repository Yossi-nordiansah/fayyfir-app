<?php
session_start();
require "../../config.php";
$conn = get_conn2(); // Lazy loader — tidak buka koneksi ganda
require "../includes/helpers.php";

// Pastikan user login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}

$id_pembelian = (int)($_GET['id_pembelian'] ?? 0);
$kode_produksi_get = trim($_GET['kode_produksi'] ?? '');

// Jika id_pembelian belum ada tapi kode_produksi ada, cari id_pembelian dari bb_proses_detail
if ($id_pembelian <= 0 && !empty($kode_produksi_get)) {
    $stmtCariId = $conn->prepare("SELECT id_pembelian FROM bb_proses_detail WHERE kode_produksi = ? LIMIT 1");
    $stmtCariId->bind_param("s", $kode_produksi_get);
    $stmtCariId->execute();
    $rCariId = $stmtCariId->get_result()->fetch_assoc();
    if ($rCariId && !empty($rCariId['id_pembelian'])) {
        $id_pembelian = (int)$rCariId['id_pembelian'];
    }
}

if ($id_pembelian <= 0) {
    header("Location: index.php");
    exit();
}

// ==============================================================
// PROSES CRUD PENGELUARAN LAIN (TAMBAH / EDIT / HAPUS)
// ==============================================================
if (($_SERVER["REQUEST_METHOD"] ?? '') === "POST" && isset($_POST["action"])) {
    $action = $_POST["action"];
    $redirect_id_pembelian = (int)($_POST["id_pembelian"] ?? $id_pembelian);
    $redirect_kode_produksi = trim($_POST["kode_produksi"] ?? $kode_produksi_get);
    $redirect_url = "kelola-sub-batch.php?id_pembelian=" . $redirect_id_pembelian . (!empty($redirect_kode_produksi) ? "&kode_produksi=" . urlencode($redirect_kode_produksi) : "");

    // 0. EDIT CATATAN BATCH PRODUKSI
    if ($action === "edit_catatan_batch") {
        $p_kode_produksi = trim($_POST["kode_produksi"] ?? "");
        $p_id_pembelian = (int)($_POST["id_pembelian"] ?? 0);
        $p_catatan_baru = trim($_POST["catatan_batch"] ?? "");

        try {
            if (!empty($p_kode_produksi)) {
                $stmtUpdCat = $conn->prepare("UPDATE bb_proses_detail SET catatan = ? WHERE kode_produksi = ? AND tahap_ke = 0");
                $stmtUpdCat->bind_param("ss", $p_catatan_baru, $p_kode_produksi);
                $stmtUpdCat->execute();
                $stmtUpdCat->close();
            } elseif ($p_id_pembelian > 0) {
                $stmtUpdCat = $conn->prepare("UPDATE bb_proses_detail SET catatan = ? WHERE id_pembelian = ? AND tahap_ke = 0");
                $stmtUpdCat->bind_param("si", $p_catatan_baru, $p_id_pembelian);
                $stmtUpdCat->execute();
                $stmtUpdCat->close();
            }
            $_SESSION["success"] = "Catatan batch berhasil diperbarui.";
        } catch (Throwable $e) {
            $_SESSION["error"] = "Gagal memperbarui catatan: " . $e->getMessage();
        }

        header("Location: " . $redirect_url);
        exit();
    }

    // 1. TAMBAH PENGELUARAN LAIN
    if ($action === "tambah_pengeluaran_lain") {
        $p_id_pembelian = (int)($_POST["id_pembelian"] ?? 0);
        $p_kode_produksi = trim($_POST["kode_produksi"] ?? "");
        $p_id_penampungan = (int)($_POST["id_penampungan"] ?? 0);
        $p_id_penampungan_val = $p_id_penampungan > 0 ? $p_id_penampungan : null;
        $p_tanggal = !empty($_POST["tanggal"]) ? $_POST["tanggal"] : date("Y-m-d");
        $p_jenis = ($_POST["jenis_pengeluaran"] ?? "lainnya") === "bahan_tambahan" ? "bahan_tambahan" : "lainnya";

        if ($p_jenis === "bahan_tambahan") {
            $p_id_bt = (int)($_POST["id_bahan_tambahan"] ?? 0);
            if ($p_id_bt <= 0) $p_id_bt = null;
            $p_nama = trim($_POST["nama_pengeluaran"] ?? "");
            $p_kategori = "Bahan Tambahan";
            $p_satuan = trim($_POST["satuan"] ?? "Kg");
            $p_jumlah = unformat_number_sql($_POST["jumlah"] ?? 1);
            $p_harga = unformat_number_sql($_POST["harga_satuan"] ?? 0);
            $p_total = $p_jumlah * $p_harga;
            $p_catatan = trim($_POST["catatan"] ?? "");
        } else {
            $p_id_bt = null;
            $p_nama = trim($_POST["nama_pengeluaran_lainnya"] ?? $_POST["nama_pengeluaran"] ?? "");
            $p_kategori = "Lainnya";
            $namaLower = strtolower($p_nama);
            if (stripos($namaLower, 'listrik') !== false || stripos($namaLower, 'pln') !== false || stripos($namaLower, 'token') !== false) {
                $p_kategori = "Listrik";
            } elseif (stripos($namaLower, 'air') !== false || stripos($namaLower, 'pdam') !== false || stripos($namaLower, 'tangki') !== false) {
                $p_kategori = "Air";
            } elseif (stripos($namaLower, 'alat') !== false || stripos($namaLower, 'perlengkapan') !== false || stripos($namaLower, 'ember') !== false || stripos($namaLower, 'sekop') !== false) {
                $p_kategori = "Peralatan";
            } elseif (stripos($namaLower, 'mesin') !== false || stripos($namaLower, 'oli') !== false || stripos($namaLower, 'solar') !== false || stripos($namaLower, 'bensin') !== false || stripos($namaLower, 'service') !== false) {
                $p_kategori = "Perawatan Mesin";
            }
            $p_satuan = "-";
            $p_jumlah = 1.0;
            $p_total = unformat_number_sql($_POST["nominal_pengeluaran"] ?? $_POST["total_biaya"] ?? 0);
            $p_harga = $p_total;
            $p_catatan = trim($_POST["catatan_lainnya"] ?? $_POST["catatan"] ?? "");
        }

        $p_tahap = trim($_POST["tahap_produksi"] ?? "");
        if (empty($p_tahap)) $p_tahap = null;

        if (empty($p_nama) || $p_total <= 0) {
            $_SESSION["error"] = "Nama pengeluaran dan jumlah nominal biaya wajib diisi dengan benar.";
        } else {
            $stmtIns = $conn->prepare("INSERT INTO bb_produksi_pengeluaran_lain (id_pembelian, kode_produksi, id_penampungan, tahap_produksi, tanggal, jenis_pengeluaran, kategori, id_bahan_tambahan, nama_pengeluaran, jumlah, satuan, harga_satuan, total_biaya, catatan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtIns->bind_param("issssssisdsdds", $p_id_pembelian, $p_kode_produksi, $p_id_penampungan_val, $p_tahap, $p_tanggal, $p_jenis, $p_kategori, $p_id_bt, $p_nama, $p_jumlah, $p_satuan, $p_harga, $p_total, $p_catatan);
            if ($stmtIns->execute()) {
                // Potong stok di bb_bahan_tambahan jika jenisnya bahan_tambahan
                if ($p_jenis === "bahan_tambahan" && $p_id_bt > 0 && $p_jumlah > 0) {
                    $conn->query("UPDATE bb_bahan_tambahan SET jumlah_berat = GREATEST(0, jumlah_berat - $p_jumlah) WHERE id = $p_id_bt");
                }
                $_SESSION["success"] = "Pengeluaran \"" . htmlspecialchars($p_nama) . "\" berhasil dicatat!";
            } else {
                $_SESSION["error"] = "Gagal menyimpan pengeluaran: " . $conn->error;
            }
            $stmtIns->close();
        }
        header("Location: " . $redirect_url);
        exit();
    }

    // 2. EDIT PENGELUARAN LAIN
    if ($action === "edit_pengeluaran_lain") {
        $p_id = (int)($_POST["id"] ?? 0);
        $p_tanggal = !empty($_POST["tanggal"]) ? $_POST["tanggal"] : date("Y-m-d");
        $p_jenis = ($_POST["jenis_pengeluaran"] ?? "lainnya") === "bahan_tambahan" ? "bahan_tambahan" : "lainnya";

        if ($p_jenis === "bahan_tambahan") {
            $p_id_bt = (int)($_POST["id_bahan_tambahan"] ?? 0);
            if ($p_id_bt <= 0) $p_id_bt = null;
            $p_nama = trim($_POST["nama_pengeluaran"] ?? "");
            $p_kategori = "Bahan Tambahan";
            $p_satuan = trim($_POST["satuan"] ?? "Kg");
            $p_jumlah = unformat_number_sql($_POST["jumlah"] ?? 1);
            $p_harga = unformat_number_sql($_POST["harga_satuan"] ?? 0);
            $p_total = $p_jumlah * $p_harga;
            $p_catatan = trim($_POST["catatan"] ?? "");
        } else {
            $p_id_bt = null;
            $p_nama = trim($_POST["nama_pengeluaran_lainnya"] ?? $_POST["nama_pengeluaran"] ?? "");
            $p_kategori = "Lainnya";
            $namaLower = strtolower($p_nama);
            if (stripos($namaLower, 'listrik') !== false || stripos($namaLower, 'pln') !== false || stripos($namaLower, 'token') !== false) {
                $p_kategori = "Listrik";
            } elseif (stripos($namaLower, 'air') !== false || stripos($namaLower, 'pdam') !== false || stripos($namaLower, 'tangki') !== false) {
                $p_kategori = "Air";
            } elseif (stripos($namaLower, 'alat') !== false || stripos($namaLower, 'perlengkapan') !== false || stripos($namaLower, 'ember') !== false || stripos($namaLower, 'sekop') !== false) {
                $p_kategori = "Peralatan";
            } elseif (stripos($namaLower, 'mesin') !== false || stripos($namaLower, 'oli') !== false || stripos($namaLower, 'solar') !== false || stripos($namaLower, 'bensin') !== false || stripos($namaLower, 'service') !== false) {
                $p_kategori = "Perawatan Mesin";
            }
            $p_satuan = "-";
            $p_jumlah = 1.0;
            $p_total = unformat_number_sql($_POST["nominal_pengeluaran"] ?? $_POST["total_biaya"] ?? 0);
            $p_harga = $p_total;
            $p_catatan = trim($_POST["catatan_lainnya"] ?? $_POST["catatan"] ?? "");
        }

        $p_tahap = trim($_POST["tahap_produksi"] ?? "");
        if (empty($p_tahap)) $p_tahap = null;

        if ($p_id <= 0 || empty($p_nama) || $p_total <= 0) {
            $_SESSION["error"] = "Data pengeluaran tidak valid untuk diperbarui.";
        } else {
            $resOldPl = $conn->query("SELECT jenis_pengeluaran, id_bahan_tambahan, jumlah FROM bb_produksi_pengeluaran_lain WHERE id = $p_id")->fetch_assoc();
            $stmtUpd = $conn->prepare("UPDATE bb_produksi_pengeluaran_lain SET tahap_produksi = ?, tanggal = ?, jenis_pengeluaran = ?, kategori = ?, id_bahan_tambahan = ?, nama_pengeluaran = ?, jumlah = ?, satuan = ?, harga_satuan = ?, total_biaya = ?, catatan = ? WHERE id = ?");
            $stmtUpd->bind_param("ssssisdsddsi", $p_tahap, $p_tanggal, $p_jenis, $p_kategori, $p_id_bt, $p_nama, $p_jumlah, $p_satuan, $p_harga, $p_total, $p_catatan, $p_id);
            if ($stmtUpd->execute()) {
                // Kembalikan stok lama
                if ($resOldPl && $resOldPl['jenis_pengeluaran'] === 'bahan_tambahan' && !empty($resOldPl['id_bahan_tambahan']) && (float)$resOldPl['jumlah'] > 0) {
                    $conn->query("UPDATE bb_bahan_tambahan SET jumlah_berat = jumlah_berat + " . (float)$resOldPl['jumlah'] . " WHERE id = " . (int)$resOldPl['id_bahan_tambahan']);
                }
                // Potong stok baru
                if ($p_jenis === 'bahan_tambahan' && $p_id_bt > 0 && $p_jumlah > 0) {
                    $conn->query("UPDATE bb_bahan_tambahan SET jumlah_berat = GREATEST(0, jumlah_berat - $p_jumlah) WHERE id = $p_id_bt");
                }
                $_SESSION["success"] = "Perubahan pengeluaran \"" . htmlspecialchars($p_nama) . "\" berhasil disimpan!";
            } else {
                $_SESSION["error"] = "Gagal memperbarui pengeluaran: " . $conn->error;
            }
            $stmtUpd->close();
        }
        header("Location: " . $redirect_url);
        exit();
    }

    // 3. HAPUS PENGELUARAN LAIN
    if ($action === "hapus_pengeluaran_lain") {
        $p_id = (int)($_POST["id"] ?? 0);
        if ($p_id > 0) {
            $resOldPl = $conn->query("SELECT jenis_pengeluaran, id_bahan_tambahan, jumlah FROM bb_produksi_pengeluaran_lain WHERE id = $p_id")->fetch_assoc();
            if ($resOldPl && $resOldPl['jenis_pengeluaran'] === 'bahan_tambahan' && !empty($resOldPl['id_bahan_tambahan']) && (float)$resOldPl['jumlah'] > 0) {
                $conn->query("UPDATE bb_bahan_tambahan SET jumlah_berat = jumlah_berat + " . (float)$resOldPl['jumlah'] . " WHERE id = " . (int)$resOldPl['id_bahan_tambahan']);
            }
            $stmtDel = $conn->prepare("DELETE FROM bb_produksi_pengeluaran_lain WHERE id = ?");
            $stmtDel->bind_param("i", $p_id);
            if ($stmtDel->execute()) {
                $_SESSION["success"] = "Data pengeluaran berhasil dihapus dan stok bahan tambahan dikembalikan.";
            } else {
                $_SESSION["error"] = "Gagal menghapus pengeluaran: " . $conn->error;
            }
            $stmtDel->close();
        }
        header("Location: " . $redirect_url);
        exit();
    }

    // ==============================================================
    // 4. TAMBAH SUMBER BAHAN BARU KE DALAM SUB-BATCH PRODUKSI (WAC)
    // ==============================================================
    if ($action === "tambah_sumber_batch") {
        $p_id_pembelian_current = (int)($_POST["id_pembelian"] ?? $id_pembelian);
        $p_kode_produksi = trim($_POST["kode_produksi"] ?? "");
        $p_sumber_type = trim($_POST["sumber_type"] ?? "truk"); // "truk", "kontainer", "supplier"
        $p_berat_tambah = unformat_number_sql($_POST["berat_tambah"] ?? 0);
        $p_tanggal = !empty($_POST["tanggal_proses"]) ? $_POST["tanggal_proses"] : date("Y-m-d");
        $p_catatan = trim($_POST["catatan"] ?? "");

        // Tentukan id_bahan dari batch saat ini
        $stmtBahan = $conn->prepare("
            SELECT pa.id_bahan, bm.nama_bahan 
            FROM bb_pembelian_awal pa 
            JOIN bb_bahan_master bm ON bm.id = pa.id_bahan 
            WHERE pa.id = ? LIMIT 1
        ");
        $stmtBahan->bind_param("i", $p_id_pembelian_current);
        $stmtBahan->execute();
        $rBahan = $stmtBahan->get_result()->fetch_assoc();
        $id_bahan_current = (int)($rBahan['id_bahan'] ?? 0);
        $nama_bahan_current = $rBahan['nama_bahan'] ?? '';
        $stmtBahan->close();

        if ($id_bahan_current <= 0) {
            $_SESSION["error"] = "Data bahan baku sub-batch tidak valid.";
            header("Location: " . $redirect_url);
            exit();
        }

        // Validasi kesesuaian jenis bahan dengan jenis sumber
        $is_arang_current = (stripos($nama_bahan_current, 'arang') !== false || $id_bahan_current === 1);
        if ($is_arang_current && $p_sumber_type === 'supplier') {
            $_SESSION["error"] = "Bahan Arang hanya dapat bersumber dari Kontainer dan Truk.";
            header("Location: " . $redirect_url);
            exit();
        }
        if (!$is_arang_current && $p_sumber_type === 'kontainer') {
            $_SESSION["error"] = "Bahan selain arang tidak dapat bersumber dari Kontainer.";
            header("Location: " . $redirect_url);
            exit();
        }

        $new_id_pembelian = 0;
        $new_id_kontainer = null;
        $new_id_truk = null;
        $harga_per_kg_sumber = 0.0;
        $label_sumber_baru = "";

        $conn->begin_transaction();
        try {
            if ($p_sumber_type === 'kontainer') {
                $cid = (int)($_POST["id_kontainer"] ?? 0);
                if ($cid <= 0) {
                    throw new Exception("Silakan pilih kontainer terlebih dahulu.");
                }

                // Ambil info kontainer
                $stmtC = $conn->prepare("
                    SELECT 
                        c.id, c.container_number, c.lunas_at, c.selling_price,
                        COALESCE(t.total_weight, 0) as total_weight,
                        (COALESCE(t.grand_total, 0) + COALESCE(e.total_expense, 0)) as total_cost,
                        COALESCE(bkp_agg.total_pengeluaran_lain, 0) as total_pengeluaran_lain,
                        bkt.berat_sampai,
                        COALESCE(pd_used.terpakai, 0) as terpakai
                    FROM containers c
                    LEFT JOIN (SELECT container_id, SUM(weight_kg) as total_weight, SUM(grand_total) as grand_total FROM transactions GROUP BY container_id) t ON t.container_id = c.id
                    LEFT JOIN (SELECT container_id, SUM(amount) as total_expense FROM expenses GROUP BY container_id) e ON e.container_id = c.id
                    LEFT JOIN (SELECT id_kontainer, SUM(nominal) as total_pengeluaran_lain FROM bb_kontainer_pengeluaran GROUP BY id_kontainer) bkp_agg ON bkp_agg.id_kontainer = c.id
                    LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
                    LEFT JOIN (
                        SELECT COALESCE(pd.id_kontainer, pa.id_kontainer) as c_id, SUM(pd.berat_masuk) as terpakai
                        FROM bb_proses_detail pd
                        LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                        WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
                        GROUP BY c_id
                    ) pd_used ON pd_used.c_id = c.id
                    WHERE c.id = ? AND c.status = 'lunas'
                    LIMIT 1
                ");
                $stmtC->bind_param("i", $cid);
                $stmtC->execute();
                $cRow = $stmtC->get_result()->fetch_assoc();
                $stmtC->close();

                if (!$cRow) {
                    throw new Exception("Data kontainer tidak ditemukan atau status belum lunas.");
                }

                $weight_kirim = (float)$cRow['total_weight'];
                $berat_sampai = (!empty($cRow['berat_sampai']) && (float)$cRow['berat_sampai'] > 0) ? (float)$cRow['berat_sampai'] : 0;
                $effective_weight = ($berat_sampai > 0) ? $berat_sampai : $weight_kirim;

                $c_sisa = max(0, round($effective_weight - (float)$cRow['terpakai'], 2));
                if ($c_sisa <= 0) {
                    throw new Exception("Sisa stok pada kontainer #" . $cRow['container_number'] . " sudah habis (0 Kg).");
                }
                if ($p_berat_tambah <= 0) {
                    throw new Exception("Jumlah bahan yang dimasukkan harus lebih besar dari 0 Kg.");
                }
                if ($p_berat_tambah > $c_sisa) {
                    throw new Exception("Jumlah bahan yang dimasukkan (" . number_format($p_berat_tambah, 0, ',', '.') . " Kg) melebihi sisa stok kontainer #" . $cRow['container_number'] . " yang tersedia (" . number_format($c_sisa, 0, ',', '.') . " Kg).");
                }

                $selling_price = (float)($cRow['selling_price'] ?? 0);
                $total_cost = (float)$cRow['total_cost'];
                $nilai_awal = ($selling_price > 0) ? ($weight_kirim * $selling_price) : $total_cost;
                $total_modal_calc = $nilai_awal + (float)$cRow['total_pengeluaran_lain'];
                $harga_per_kg_sumber = ($effective_weight > 0) ? round($total_modal_calc / $effective_weight, 2) : 0;
                $new_id_kontainer = $cid;
                $label_sumber_baru = "Kontainer " . $cRow['container_number'];

                // Cari atau buat rekaman bb_pembelian_awal untuk kontainer ini
                $stmtPa = $conn->prepare("SELECT id, harga_per_kg FROM bb_pembelian_awal WHERE id_kontainer = ? LIMIT 1");
                $stmtPa->bind_param("i", $cid);
                $stmtPa->execute();
                $resPa = $stmtPa->get_result()->fetch_assoc();
                $stmtPa->close();

                if ($resPa) {
                    $new_id_pembelian = (int)$resPa['id'];
                    if ((float)$resPa['harga_per_kg'] != $harga_per_kg_sumber && $harga_per_kg_sumber > 0) {
                        $conn->query("UPDATE bb_pembelian_awal SET harga_per_kg = $harga_per_kg_sumber, total_modal = berat_awal * $harga_per_kg_sumber WHERE id = $new_id_pembelian");
                    }
                } else {
                    $batch_code = "KTR-" . trim($cRow['container_number']);
                    $cekBatch = $conn->query("SELECT id FROM bb_pembelian_awal WHERE kode_batch = '" . $conn->real_escape_string($batch_code) . "' LIMIT 1");
                    if ($cekBatch && $cekBatch->num_rows > 0) {
                        $batch_code .= "-" . $cid;
                    }
                    $tgl_beli = !empty($cRow['lunas_at']) ? date('Y-m-d', strtotime($cRow['lunas_at'])) : $p_tanggal;
                    $catatan_pa = "Pembelian Kontainer " . $cRow['container_number'];
                    $total_modal_pa = $effective_weight * $harga_per_kg_sumber;

                    $stmtInsPa = $conn->prepare("
                        INSERT INTO bb_pembelian_awal 
                        (kode_batch, tanggal_pembelian, id_bahan, id_supplier, id_kontainer, berat_awal, harga_per_kg, total_modal, catatan, status, status_pembayaran, nominal_bayar)
                        VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, 'proses', 'lunas', ?)
                    ");
                    $stmtInsPa->bind_param(
                        "ssiidddsd",
                        $batch_code,
                        $tgl_beli,
                        $id_bahan_current,
                        $cid,
                        $effective_weight,
                        $harga_per_kg_sumber,
                        $total_modal_pa,
                        $catatan_pa,
                        $total_modal_pa
                    );
                    $stmtInsPa->execute();
                    $new_id_pembelian = $stmtInsPa->insert_id;
                    $stmtInsPa->close();
                }
            } else {
                // Sumber TRUK atau SUPPLIER dari bb_pembelian_awal
                $target_pa_id = (int)($_POST["id_pembelian_sumber"] ?? ($_POST["id_pembelian_sumber_supplier"] ?? 0));
                if ($target_pa_id <= 0) {
                    throw new Exception("Silakan pilih " . ($p_sumber_type === 'truk' ? "armada truk kedatangan" : "pembelian supplier") . " terlebih dahulu.");
                }

                $stmtPa = $conn->prepare("
                    SELECT 
                        pa.*,
                        s.nama_supplier,
                        COALESCE(pd_used.terpakai_prod, 0) as terpakai_prod,
                        COALESCE(pnd_used.terpakai_penampungan, 0) as terpakai_penampungan
                    FROM bb_pembelian_awal pa
                    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
                    LEFT JOIN (
                        SELECT id_pembelian, SUM(berat_masuk) as terpakai_prod
                        FROM bb_proses_detail
                        WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
                        GROUP BY id_pembelian
                    ) pd_used ON pd_used.id_pembelian = pa.id
                    LEFT JOIN (
                        SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
                        FROM bb_penampungan_detail
                        GROUP BY id_pembelian
                    ) pnd_used ON pnd_used.id_pembelian = pa.id
                    WHERE pa.id = ?
                    LIMIT 1
                ");
                $stmtPa->bind_param("i", $target_pa_id);
                $stmtPa->execute();
                $paRow = $stmtPa->get_result()->fetch_assoc();
                $stmtPa->close();

                if (!$paRow) {
                    throw new Exception("Data pembelian / armada bahan baku tidak ditemukan.");
                }

                $sisa_pa = max(0, round((float)$paRow['berat_awal'] - (float)$paRow['terpakai_prod'] - (float)$paRow['terpakai_penampungan'], 2));
                if ($sisa_pa <= 0) {
                    throw new Exception("Sisa stok pada sumber bahan baku ini sudah habis (0 Kg).");
                }
                if ($p_berat_tambah <= 0) {
                    throw new Exception("Jumlah bahan yang dimasukkan harus lebih besar dari 0 Kg.");
                }
                if ($p_berat_tambah > $sisa_pa) {
                    throw new Exception("Jumlah bahan yang dimasukkan (" . number_format($p_berat_tambah, 0, ',', '.') . " Kg) melebihi sisa stok sumber bahan yang tersedia (" . number_format($sisa_pa, 0, ',', '.') . " Kg).");
                }

                $new_id_pembelian = $target_pa_id;
                $harga_per_kg_sumber = (float)$paRow['harga_per_kg'];
                $new_id_truk = !empty($paRow['id_truk']) ? (int)$paRow['id_truk'] : null;
                $new_id_kontainer = !empty($paRow['id_kontainer']) ? (int)$paRow['id_kontainer'] : null;
                if (!empty($paRow['truk_no_plat'])) {
                    $label_sumber_baru = "Truk " . $paRow['truk_no_plat'];
                } elseif (!empty($paRow['nama_supplier'])) {
                    $label_sumber_baru = "Supplier " . $paRow['nama_supplier'] . " (" . $paRow['kode_batch'] . ")";
                } else {
                    $label_sumber_baru = "Batch " . $paRow['kode_batch'];
                }
            }

            // Dapatkan informasi batch saat ini
            $id_penampungan_aktif = 0;
            $metode_prod = 'tertimbang';
            if (!empty($p_kode_produksi)) {
                $stmtCur = $conn->prepare("SELECT id_penampungan, metode_produksi FROM bb_proses_detail WHERE kode_produksi = ? LIMIT 1");
                $stmtCur->bind_param("s", $p_kode_produksi);
                $stmtCur->execute();
                $rCur = $stmtCur->get_result()->fetch_assoc();
                $stmtCur->close();
                if ($rCur) {
                    $id_penampungan_aktif = (int)($rCur['id_penampungan'] ?? 0);
                    $metode_prod = $rCur['metode_produksi'] ?? 'tertimbang';
                }
            }
            if ($id_penampungan_aktif <= 0 && empty($p_kode_produksi) && $p_id_pembelian_current > 0) {
                $rPenCur = $conn->query("SELECT id_penampungan FROM bb_penampungan_detail WHERE id_pembelian = $p_id_pembelian_current ORDER BY id DESC LIMIT 1")->fetch_assoc();
                if ($rPenCur && !empty($rPenCur['id_penampungan'])) {
                    $id_penampungan_aktif = (int)$rPenCur['id_penampungan'];
                }
            }

            // Jika belum ada penampungan (batch sebelumnya single-source), buat bb_penampungan baru
            if ($id_penampungan_aktif <= 0) {
                // Ambil label sumber batch lama
                $stmtOldPa = $conn->prepare("
                    SELECT pa.kode_batch, pa.truk_no_plat, s.nama_supplier 
                    FROM bb_pembelian_awal pa 
                    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier 
                    WHERE pa.id = ? LIMIT 1
                ");
                $stmtOldPa->bind_param("i", $p_id_pembelian_current);
                $stmtOldPa->execute();
                $rOldPa = $stmtOldPa->get_result()->fetch_assoc();
                $stmtOldPa->close();
                if (!empty($rOldPa['truk_no_plat'])) {
                    $label_lama = "Truk " . $rOldPa['truk_no_plat'];
                } elseif (!empty($rOldPa['nama_supplier'])) {
                    $label_lama = "Supplier " . $rOldPa['nama_supplier'];
                } else {
                    $label_lama = $rOldPa['kode_batch'] ?? "Sumber #{$p_id_pembelian_current}";
                }

                $nama_penampungan_baru = "Gabungan: " . $label_lama . " + " . $label_sumber_baru;
                $stmtNewPen = $conn->prepare("INSERT INTO bb_penampungan (id_bahan, nama_penampungan) VALUES (?, ?)");
                $stmtNewPen->bind_param("is", $id_bahan_current, $nama_penampungan_baru);
                $stmtNewPen->execute();
                $id_penampungan_aktif = $stmtNewPen->insert_id;
                $stmtNewPen->close();

                // Cari total berat intake lama yang sudah ada untuk p_id_pembelian_current
                $stmtOldBerat = $conn->prepare("SELECT SUM(berat_masuk) as b_old FROM bb_proses_detail WHERE kode_produksi = ? AND id_pembelian = ? AND tahap_ke = 0 AND status != 'batal'");
                $stmtOldBerat->bind_param("si", $p_kode_produksi, $p_id_pembelian_current);
                $stmtOldBerat->execute();
                $b_old = (float)($stmtOldBerat->get_result()->fetch_assoc()['b_old'] ?? 0);
                $stmtOldBerat->close();

                if ($b_old <= 0) {
                    $stmtBa = $conn->prepare("SELECT berat_awal FROM bb_pembelian_awal WHERE id = ? LIMIT 1");
                    $stmtBa->bind_param("i", $p_id_pembelian_current);
                    $stmtBa->execute();
                    $b_old = (float)($stmtBa->get_result()->fetch_assoc()['berat_awal'] ?? 0);
                    $stmtBa->close();
                }

                // Masukkan pembelian lama ke bb_penampungan_detail
                $stmtInsPndOld = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_pembelian, berat_masuk) VALUES (?, ?, ?)");
                $stmtInsPndOld->bind_param("iid", $id_penampungan_aktif, $p_id_pembelian_current, $b_old);
                $stmtInsPndOld->execute();
                $stmtInsPndOld->close();

                // Update seluruh proses detail batch saat ini agar terikat ke id_penampungan_aktif
                if (!empty($p_kode_produksi)) {
                    $stmtUpdPdPen = $conn->prepare("UPDATE bb_proses_detail SET id_penampungan = ? WHERE kode_produksi = ?");
                    $stmtUpdPdPen->bind_param("is", $id_penampungan_aktif, $p_kode_produksi);
                    $stmtUpdPdPen->execute();
                    $stmtUpdPdPen->close();
                }
            } else {
                // Update nama penampungan yang sudah ada dengan menambahkan label sumber baru jika belum tercantum
                $stmtCurPn = $conn->prepare("SELECT nama_penampungan FROM bb_penampungan WHERE id = ? LIMIT 1");
                $stmtCurPn->bind_param("i", $id_penampungan_aktif);
                $stmtCurPn->execute();
                $rCurPn = $stmtCurPn->get_result()->fetch_assoc();
                $stmtCurPn->close();
                if ($rCurPn && !empty($rCurPn['nama_penampungan'])) {
                    $cName = $rCurPn['nama_penampungan'];
                    if (stripos($cName, $label_sumber_baru) === false) {
                        $updName = $cName . " + " . $label_sumber_baru;
                        $conn->query("UPDATE bb_penampungan SET nama_penampungan = '" . $conn->real_escape_string($updName) . "' WHERE id = $id_penampungan_aktif");
                    }
                }
            }

            // Masukkan pembelian baru ke bb_penampungan_detail
            $stmtInsPndNew = $conn->prepare("INSERT INTO bb_penampungan_detail (id_penampungan, id_pembelian, berat_masuk) VALUES (?, ?, ?)");
            $stmtInsPndNew->bind_param("iid", $id_penampungan_aktif, $new_id_pembelian, $p_berat_tambah);
            if (!$stmtInsPndNew->execute()) {
                throw new Exception("Gagal menyimpan ke detail penampungan: " . $stmtInsPndNew->error);
            }
            $stmtInsPndNew->close();

            // Insert baris intake baru (tahap_ke = 0) ke bb_proses_detail
            $catatan_intake = "Penambahan sumber bahan: " . $label_sumber_baru . (!empty($p_catatan) ? " (" . $p_catatan . ")" : "");
            $stmtInsPD = $conn->prepare("
                INSERT INTO bb_proses_detail 
                (kode_produksi, id_pembelian, id_penampungan, id_kontainer, id_truk, id_proses_master, tahap_ke, tanggal_proses, berat_masuk, berat_keluar, catatan, status, metode_produksi, status_batch, hpp_temporary)
                VALUES (?, ?, ?, ?, ?, NULL, 0, ?, ?, ?, ?, 'aktif', ?, 'berjalan', 0)
            ");
            $stmtInsPD->bind_param(
                "siiiisddss",
                $p_kode_produksi,
                $new_id_pembelian,
                $id_penampungan_aktif,
                $new_id_kontainer,
                $new_id_truk,
                $p_tanggal,
                $p_berat_tambah,
                $p_berat_tambah,
                $catatan_intake,
                $metode_prod
            );
            if (!$stmtInsPD->execute()) {
                throw new Exception("Gagal menyimpan alokasi intake proses: " . $stmtInsPD->error);
            }
            $stmtInsPD->close();

            // Update status pembelian di bb_pembelian_awal menjadi 'proses'
            $conn->query("UPDATE bb_pembelian_awal SET status = 'proses' WHERE id = $new_id_pembelian AND status IN ('load', 'uang_terbayar')");

            // HITUNG ULANG WAC UNTUK SELURUH INTAKE BATCH INI
            $stmtWacCalc = $conn->prepare("
                SELECT 
                    SUM(pd.berat_masuk) as total_berat_wac,
                    SUM(pd.berat_masuk * COALESCE(NULLIF(pa.harga_per_kg, 0), c.selling_price, 0)) as total_nilai_wac
                FROM bb_proses_detail pd
                JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
                WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
            ");
            $stmtWacCalc->bind_param("s", $p_kode_produksi);
            $stmtWacCalc->execute();
            $rWac = $stmtWacCalc->get_result()->fetch_assoc();
            $stmtWacCalc->close();

            $total_b_wac = (float)($rWac['total_berat_wac'] ?? 0);
            $total_val_wac = (float)($rWac['total_nilai_wac'] ?? 0);
            $new_wac = ($total_b_wac > 0) ? round($total_val_wac / $total_b_wac, 2) : 0;

            // Update hpp_temporary seluruh tahap berjalan di batch ini dengan WAC baru
            if ($new_wac > 0 && !empty($p_kode_produksi)) {
                $stmtUpdHpp = $conn->prepare("
                    UPDATE bb_proses_detail 
                    SET hpp_temporary = ? 
                    WHERE kode_produksi = ? AND status_batch = 'berjalan'
                ");
                $stmtUpdHpp->bind_param("ds", $new_wac, $p_kode_produksi);
                $stmtUpdHpp->execute();
                $stmtUpdHpp->close();
            }

            $conn->commit();
            $_SESSION["success"] = "Sumber bahan baru ($label_sumber_baru - " . number_format($p_berat_tambah, 0, ',', '.') . " Kg) berhasil ditambahkan ke dalam batch $p_kode_produksi! Total bahan dan Harga Acuan (WAC: Rp " . number_format($new_wac, 0, ',', '.') . " / Kg) berhasil diperbarui.";
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION["error"] = "Gagal menambahkan sumber bahan: " . $e->getMessage();
        }

        header("Location: " . $redirect_url);
        exit();
    }

    // ==============================================================
    // 5. HAPUS / KELUARKAN SUMBER BAHAN DARI SUB-BATCH (WAC RECALC)
    // ==============================================================
    if ($action === "hapus_sumber_batch") {
        $p_id_pembelian_hapus = (int)($_POST["id_pembelian_hapus"] ?? 0);
        $p_id_pembelian_current = (int)($_POST["id_pembelian_current"] ?? $id_pembelian);
        $p_kode_produksi = trim($_POST["kode_produksi"] ?? "");
        $p_id_penampungan = (int)($_POST["id_penampungan"] ?? 0);

        if ($p_id_pembelian_hapus <= 0) {
            $_SESSION["error"] = "Data sumber bahan yang akan dihapus tidak valid.";
            header("Location: " . $redirect_url);
            exit();
        }

        $conn->begin_transaction();
        try {
            // 1. Cek info pembelian yang akan dihapus
            $stmtPa = $conn->prepare("
                SELECT pa.kode_batch, pa.truk_no_plat, pa.status_pembayaran, s.nama_supplier, c.container_number, pa.berat_awal, pa.id_kontainer
                FROM bb_pembelian_awal pa
                LEFT JOIN containers c ON c.id = pa.id_kontainer
                LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
                WHERE pa.id = ? LIMIT 1
            ");
            $stmtPa->bind_param("i", $p_id_pembelian_hapus);
            $stmtPa->execute();
            $paRow = $stmtPa->get_result()->fetch_assoc();
            $stmtPa->close();

            if (!$paRow) {
                throw new Exception("Data pembelian bahan baku tidak ditemukan.");
            }

            $label_hapus = !empty($paRow['container_number'])
                ? "Kontainer #" . $paRow['container_number']
                : (!empty($paRow['truk_no_plat'])
                    ? "Truk " . $paRow['truk_no_plat']
                    : (!empty($paRow['nama_supplier']) ? "Supplier " . $paRow['nama_supplier'] : $paRow['kode_batch']));

            // 2. Kumpulkan seluruh sumber saat ini dalam batch
            $all_sources_in_batch = [];
            if ($p_id_penampungan > 0) {
                $rPnd = $conn->query("SELECT id_pembelian FROM bb_penampungan_detail WHERE id_penampungan = $p_id_penampungan");
                if ($rPnd) {
                    while ($r = $rPnd->fetch_assoc()) $all_sources_in_batch[] = (int)$r['id_pembelian'];
                }
            }
            if (!empty($p_kode_produksi)) {
                $rPd = $conn->query("SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE kode_produksi = '" . $conn->real_escape_string($p_kode_produksi) . "' AND tahap_ke = 0 AND status != 'batal'");
                if ($rPd) {
                    while ($r = $rPd->fetch_assoc()) $all_sources_in_batch[] = (int)$r['id_pembelian'];
                }
            }
            $all_sources_in_batch = array_values(array_unique(array_filter($all_sources_in_batch)));

            // Validasi: batch harus memiliki minimal 1 sumber bahan
            if (count($all_sources_in_batch) <= 1) {
                throw new Exception("Sumber bahan tidak dapat dihapus karena batch harus memiliki minimal 1 sumber bahan baku utama.");
            }

            // 3. Validasi apakah bahan mentah yang sudah terpakai di proses melebihi sisa sumber lainnya
            $other_sources = array_values(array_diff($all_sources_in_batch, [$p_id_pembelian_hapus]));
            if (empty($other_sources)) {
                throw new Exception("Tidak dapat menghapus seluruh sumber bahan dari batch.");
            }

            $inOther = implode(',', $other_sources);
            $resOtherB = $conn->query("
                SELECT SUM(COALESCE(pnd.berat_masuk, pa.berat_awal)) as b_other 
                FROM bb_pembelian_awal pa 
                LEFT JOIN bb_penampungan_detail pnd ON pnd.id_pembelian = pa.id " . ($p_id_penampungan > 0 ? "AND pnd.id_penampungan = $p_id_penampungan" : "") . " 
                WHERE pa.id IN ($inOther)
            ");
            $total_berat_sumber_lain = $resOtherB ? (float)$resOtherB->fetch_assoc()['b_other'] : 0.0;

            if (!empty($p_kode_produksi)) {
                $sqlUsed = "
                    SELECT COALESCE(SUM(berat_masuk), 0) as mentah_terpakai 
                    FROM bb_proses_detail 
                    WHERE kode_produksi = '" . $conn->real_escape_string($p_kode_produksi) . "' 
                      AND status = 'aktif' 
                      AND (id_wadah_asal IS NULL OR id_wadah_asal = 0)
                      AND tahap_ke > 0
                ";
                $resUsed = $conn->query($sqlUsed);
                $mentah_terpakai = $resUsed ? (float)$resUsed->fetch_assoc()['mentah_terpakai'] : 0.0;

                if ($mentah_terpakai > 0 && $mentah_terpakai > $total_berat_sumber_lain) {
                    throw new Exception("Tidak dapat menghapus sumber ini. Bahan mentah yang sudah diproses di batch ini (" . number_format($mentah_terpakai, 0, ',', '.') . " Kg) melebihi kapasitas total sumber lainnya (" . number_format($total_berat_sumber_lain, 0, ',', '.') . " Kg).");
                }
            }

            // 4. Hapus baris intake tahap 0 dari bb_proses_detail untuk pembelian ini
            if (!empty($p_kode_produksi)) {
                $stmtDelPd = $conn->prepare("DELETE FROM bb_proses_detail WHERE kode_produksi = ? AND id_pembelian = ? AND tahap_ke = 0");
                $stmtDelPd->bind_param("si", $p_kode_produksi, $p_id_pembelian_hapus);
                $stmtDelPd->execute();
                $stmtDelPd->close();
            }

            // 5. Hapus dari bb_penampungan_detail jika terhubung ke penampungan
            if ($p_id_penampungan > 0) {
                $stmtDelPnd = $conn->prepare("DELETE FROM bb_penampungan_detail WHERE id_penampungan = ? AND id_pembelian = ?");
                $stmtDelPnd->bind_param("ii", $p_id_penampungan, $p_id_pembelian_hapus);
                $stmtDelPnd->execute();
                $stmtDelPnd->close();

                // Perbarui nama penampungan sesuai sumber yang tersisa
                $remLabels = [];
                $resRem = $conn->query("
                    SELECT pa.kode_batch, pa.truk_no_plat, s.nama_supplier, c.container_number 
                    FROM bb_penampungan_detail pnd 
                    JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian 
                    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier 
                    LEFT JOIN containers c ON c.id = pa.id_kontainer 
                    WHERE pnd.id_penampungan = $p_id_penampungan
                ");
                if ($resRem) {
                    while ($r = $resRem->fetch_assoc()) {
                        if (!empty($r['container_number'])) $remLabels[] = "Kontainer " . $r['container_number'];
                        elseif (!empty($r['truk_no_plat'])) $remLabels[] = "Truk " . $r['truk_no_plat'];
                        elseif (!empty($r['nama_supplier'])) $remLabels[] = "Supplier " . $r['nama_supplier'];
                        else $remLabels[] = $r['kode_batch'];
                    }
                }
                if (!empty($remLabels)) {
                    $new_pen_name = (count($remLabels) > 1 ? "Gabungan: " : "Penampungan: ") . implode(' + ', $remLabels);
                    $stmtUpdPen = $conn->prepare("UPDATE bb_penampungan SET nama_penampungan = ? WHERE id = ?");
                    $stmtUpdPen->bind_param("si", $new_pen_name, $p_id_penampungan);
                    $stmtUpdPen->execute();
                    $stmtUpdPen->close();
                }
            }

            // 6. Kembalikan status bb_pembelian_awal ke semula jika tidak digunakan di batch/penampungan lain
            $cekLain = $conn->query("
                SELECT 1 FROM bb_proses_detail WHERE id_pembelian = $p_id_pembelian_hapus AND status != 'batal' LIMIT 1
            ");
            $cekPenLain = $conn->query("
                SELECT 1 FROM bb_penampungan_detail WHERE id_pembelian = $p_id_pembelian_hapus LIMIT 1
            ");
            $masihDipakai = ($cekLain && $cekLain->num_rows > 0) || ($cekPenLain && $cekPenLain->num_rows > 0);
            if (!$masihDipakai) {
                $status_pulih = ($paRow['status_pembayaran'] === 'lunas') ? 'uang_terbayar' : 'load';
                $conn->query("UPDATE bb_pembelian_awal SET status = '$status_pulih' WHERE id = $p_id_pembelian_hapus");
            }

            // 7. Hitung ulang WAC untuk sisa sumber di batch ini
            $new_wac = 0.0;
            if (!empty($p_kode_produksi)) {
                $stmtWacCalc = $conn->prepare("
                    SELECT 
                        SUM(pd.berat_masuk) as total_berat_wac,
                        SUM(pd.berat_masuk * COALESCE(NULLIF(pa.harga_per_kg, 0), c.selling_price, 0)) as total_nilai_wac
                    FROM bb_proses_detail pd
                    JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
                    LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
                    WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
                ");
                $stmtWacCalc->bind_param("s", $p_kode_produksi);
                $stmtWacCalc->execute();
                $rWac = $stmtWacCalc->get_result()->fetch_assoc();
                $stmtWacCalc->close();

                $total_b_wac = (float)($rWac['total_berat_wac'] ?? 0);
                $total_val_wac = (float)($rWac['total_nilai_wac'] ?? 0);
                $new_wac = ($total_b_wac > 0) ? round($total_val_wac / $total_b_wac, 2) : 0;

                // Jika hanya tersisa 1 sumber dan WAC 0, gunakan harga acuan sumber tersebut
                if ($new_wac <= 0 && !empty($other_sources)) {
                    $single_pa_id = reset($other_sources);
                    $rSingle = $conn->query("SELECT COALESCE(NULLIF(pa.harga_per_kg, 0), c.selling_price, 0) as single_price FROM bb_pembelian_awal pa LEFT JOIN containers c ON c.id = pa.id_kontainer WHERE pa.id = $single_pa_id")->fetch_assoc();
                    $new_wac = (float)($rSingle['single_price'] ?? 0);
                }

                // Update hpp_temporary pada seluruh tahap berjalan
                if ($new_wac > 0) {
                    $stmtUpdHpp = $conn->prepare("
                        UPDATE bb_proses_detail 
                        SET hpp_temporary = ? 
                        WHERE kode_produksi = ? AND status_batch = 'berjalan'
                    ");
                    $stmtUpdHpp->bind_param("ds", $new_wac, $p_kode_produksi);
                    $stmtUpdHpp->execute();
                    $stmtUpdHpp->close();
                }
            }

            // Tentukan target redirect: pastikan mengarah ke salah satu id_pembelian yang masih ada di batch
            $target_redirect_pa_id = ($p_id_pembelian_hapus === $p_id_pembelian_current)
                ? (!empty($other_sources) ? reset($other_sources) : $p_id_pembelian_current)
                : $p_id_pembelian_current;

            $redirect_url = "kelola-sub-batch.php?id_pembelian=" . $target_redirect_pa_id . (!empty($p_kode_produksi) ? "&kode_produksi=" . urlencode($p_kode_produksi) : "");

            $conn->commit();
            $_SESSION["success"] = "Sumber bahan ($label_hapus) berhasil dikeluarkan dari batch $p_kode_produksi! Total bahan mentah dan Harga Acuan (WAC: Rp " . number_format($new_wac, 0, ',', '.') . " / Kg) berhasil diperbarui.";
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION["error"] = "Gagal mengeluarkan sumber bahan: " . $e->getMessage();
        }

        header("Location: " . $redirect_url);
        exit();
    }

    // ==============================================================
    // 6. EDIT / SESUAIKAN BERAT TIMBANGAN SUMBER BAHAN (MODE TERTIMBANG)
    // ==============================================================
    if ($action === "edit_berat_sumber_batch") {
        $p_id_pembelian_edit = (int)($_POST["id_pembelian_edit"] ?? 0);
        $p_kode_produksi = trim($_POST["kode_produksi"] ?? "");
        $p_berat_baru = unformat_number_sql($_POST["berat_baru"] ?? 0);

        try {
            if ($p_berat_baru <= 0) {
                throw new Exception("Jumlah berat tertimbang harus lebih dari 0.");
            }
            if (empty($p_kode_produksi) || $p_id_pembelian_edit <= 0) {
                throw new Exception("Parameter data sumber produksi tidak valid.");
            }

            // Validasi ketersediaan stok maksimal dari nota pembelian awal
            $stmtCekPa = $conn->prepare("
                SELECT pa.berat_awal,
                       (SELECT COALESCE(SUM(berat_masuk), 0) FROM bb_proses_detail WHERE id_pembelian = pa.id AND tahap_ke = 0 AND status != 'batal' AND kode_produksi != ?) as terpakai_lain
                FROM bb_pembelian_awal pa 
                WHERE pa.id = ? LIMIT 1
            ");
            $stmtCekPa->bind_param("si", $p_kode_produksi, $p_id_pembelian_edit);
            $stmtCekPa->execute();
            $rCekPa = $stmtCekPa->get_result()->fetch_assoc();
            $stmtCekPa->close();

            if (!$rCekPa) {
                throw new Exception("Data pembelian bahan baku tidak ditemukan.");
            }
            $max_avail = (float)$rCekPa['berat_awal'] - (float)$rCekPa['terpakai_lain'];
            if ($p_berat_baru > $max_avail) {
                throw new Exception("Jumlah berat (" . number_format($p_berat_baru, 0, ',', '.') . " Kg) melebihi sisa stok bahan gudang yang tersedia (" . number_format(max(0, $max_avail), 0, ',', '.') . " Kg).");
            }

            $conn->begin_transaction();

            // Update baris intake tahap 0 di bb_proses_detail
            $stmtUpdPd = $conn->prepare("
                UPDATE bb_proses_detail 
                SET berat_masuk = ?, berat_keluar = ? 
                WHERE kode_produksi = ? AND id_pembelian = ? AND tahap_ke = 0
            ");
            $stmtUpdPd->bind_param("ddsi", $p_berat_baru, $p_berat_baru, $p_kode_produksi, $p_id_pembelian_edit);
            $stmtUpdPd->execute();
            $stmtUpdPd->close();

            // Jika terhubung ke penampungan detail batch, sesuaikan juga berat_masuk
            $stmtCekPen = $conn->prepare("SELECT id_penampungan FROM bb_proses_detail WHERE kode_produksi = ? AND tahap_ke = 0 LIMIT 1");
            $stmtCekPen->bind_param("s", $p_kode_produksi);
            $stmtCekPen->execute();
            $rCekPen = $stmtCekPen->get_result()->fetch_assoc();
            $stmtCekPen->close();
            if ($rCekPen && !empty($rCekPen['id_penampungan'])) {
                $idPen = (int)$rCekPen['id_penampungan'];
                $stmtUpdPnd = $conn->prepare("UPDATE bb_penampungan_detail SET berat_masuk = ? WHERE id_penampungan = ? AND id_pembelian = ?");
                $stmtUpdPnd->bind_param("dii", $p_berat_baru, $idPen, $p_id_pembelian_edit);
                $stmtUpdPnd->execute();
                $stmtUpdPnd->close();
            }

            $conn->commit();
            $_SESSION["success"] = "Jumlah berat tertimbang berhasil disesuaikan menjadi " . number_format($p_berat_baru, 0, ',', '.') . " Kg.";
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION["error"] = "Gagal mengubah berat tertimbang: " . $e->getMessage();
        }

        header("Location: " . $redirect_url);
        exit();
    }
}

// Fetch info sample pembelian bahan baku
$sqlGroup = "
    SELECT 
        pa.id as id_pembelian,
        pa.kode_batch,
        pa.sumber_bahan,
        pa.truk_no_plat,
        pa.tanggal_pembelian,
        pa.berat_awal,
        pa.total_modal,
        pa.id_kontainer,
        pa.id_truk,
        pa.id_supplier,
        pa.harga_per_kg,
        pa.status as status_pembelian,
        bm.id as id_bahan,
        bm.nama_bahan,
        bm.satuan,
        s.nama_supplier,
        c.container_number,
        c.selling_price
    FROM bb_pembelian_awal pa
    JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN containers c ON c.id = pa.id_kontainer
    WHERE pa.id = ?
    LIMIT 1
";
$stmtG = $conn->prepare($sqlGroup);
$stmtG->bind_param("i", $id_pembelian);
$stmtG->execute();
$groupInfo = $stmtG->get_result()->fetch_assoc();

if (!$groupInfo) {
    header("Location: index.php");
    exit();
}

$groupInfo['id_penampungan'] = null;
$groupInfo['nama_penampungan'] = null;

// Sinkronkan HPP Efektif kontainer jika pembelian berasal dari kontainer lunas
if (!empty($groupInfo['id_kontainer']) && function_exists('syncContainerHPP')) {
    syncContainerHPP($conn, (int)$groupInfo['id_kontainer']);
    $rFresh = $conn->query("SELECT harga_per_kg, berat_awal, total_modal FROM bb_pembelian_awal WHERE id = $id_pembelian LIMIT 1");
    if ($rFresh && ($rf = $rFresh->fetch_assoc())) {
        if ((float)($rf['harga_per_kg'] ?? 0) > 0) {
            $groupInfo['harga_per_kg'] = (float)$rf['harga_per_kg'];
        }
    }
}

if (((float)($groupInfo['harga_per_kg'] ?? 0) <= 0) && !empty($groupInfo['selling_price']) && (float)$groupInfo['selling_price'] > 0) {
    $groupInfo['harga_per_kg'] = (float)$groupInfo['selling_price'];
}

$kode_produksi_batch = $kode_produksi_get;
$id_penampungan_group = 0;
$metode_produksi_batch = 'tertimbang';
$status_batch_aktif = 'berjalan';
$catatan_batch_awal = '';

// Cek info batch di bb_proses_detail untuk id_pembelian / kode_produksi ini
if (!empty($kode_produksi_batch)) {
    $stmtPD = $conn->prepare("SELECT kode_produksi, id_penampungan, metode_produksi, status_batch, hpp_temporary, catatan FROM bb_proses_detail WHERE kode_produksi = ? ORDER BY (tahap_ke = 0) DESC, id ASC LIMIT 1");
    $stmtPD->bind_param("s", $kode_produksi_batch);
} else {
    $stmtPD = $conn->prepare("SELECT kode_produksi, id_penampungan, metode_produksi, status_batch, hpp_temporary, catatan FROM bb_proses_detail WHERE id_pembelian = ? ORDER BY (tahap_ke = 0) DESC, id DESC LIMIT 1");
    $stmtPD->bind_param("i", $id_pembelian);
}
$stmtPD->execute();
$rPD = $stmtPD->get_result()->fetch_assoc();
$stmtPD->close();

if ($rPD) {
    if (!empty($rPD['catatan'])) {
        $catatan_batch_awal = trim($rPD['catatan']);
    }
    if (empty($kode_produksi_batch) && !empty($rPD['kode_produksi'])) {
        $kode_produksi_batch = $rPD['kode_produksi'];
    }
    // Jika batch ini berasal dari penampungan, gunakan id_penampungan dari proses_detail sebagai kebenaran utama
    if (!empty($rPD['id_penampungan']) && (int)$rPD['id_penampungan'] > 0) {
        $id_penampungan_group = (int)$rPD['id_penampungan'];
    }
    if (!empty($rPD['metode_produksi'])) {
        $metode_produksi_batch = $rPD['metode_produksi'];
    }
    if (!empty($rPD['status_batch'])) {
        $status_batch_aktif = $rPD['status_batch'];
    }
}

// Pastikan info penampungan di groupInfo sinkron dengan id_penampungan_group yang sebenarnya
if ($id_penampungan_group > 0) {
    $stmtPn = $conn->prepare("SELECT id, nama_penampungan FROM bb_penampungan WHERE id = ?");
    $stmtPn->bind_param("i", $id_penampungan_group);
    $stmtPn->execute();
    $rPn = $stmtPn->get_result()->fetch_assoc();
    if ($rPn) {
        $groupInfo['id_penampungan'] = (int)$rPn['id'];
        $groupInfo['nama_penampungan'] = $rPn['nama_penampungan'];
    }
    $stmtPn->close();
}

// Kumpulkan semua id_pembelian yang tergabung dalam batch ini
$all_id_pembelian = [];
if (!empty($kode_produksi_batch)) {
    // Pada batch dengan kode_produksi yang jelas, id_pembelian HANYA yang ada di bb_proses_detail batch ini
    $stmtAll = $conn->prepare("SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE kode_produksi = ?");
    $stmtAll->bind_param("s", $kode_produksi_batch);
    $stmtAll->execute();
    $resAll = $stmtAll->get_result();
    while ($r = $resAll->fetch_assoc()) {
        $all_id_pembelian[] = (int)$r['id_pembelian'];
    }
    $stmtAll->close();
}

if (empty($all_id_pembelian)) {
    $all_id_pembelian = [$id_pembelian];
    if ($id_penampungan_group > 0) {
        $resPenIds = $conn->query("SELECT id_pembelian FROM bb_penampungan_detail WHERE id_penampungan = $id_penampungan_group");
        if ($resPenIds) {
            while ($r = $resPenIds->fetch_assoc()) {
                $all_id_pembelian[] = (int)$r['id_pembelian'];
            }
        }
    }
}

$all_id_pembelian = array_values(array_unique(array_filter($all_id_pembelian)));
$inClause = implode(',', $all_id_pembelian);

// Sinkronisasi HPP Efektif seluruh kontainer yang terlibat dalam batch ini
if (!empty($inClause)) {
    $resCk = $conn->query("
        SELECT DISTINCT pa.id_kontainer 
        FROM bb_pembelian_awal pa 
        WHERE pa.id IN ($inClause) AND pa.id_kontainer IS NOT NULL AND pa.id_kontainer > 0
    ");
    if ($resCk) {
        while ($ck = $resCk->fetch_assoc()) {
            if (function_exists('syncContainerHPP')) {
                syncContainerHPP($conn, (int)$ck['id_kontainer']);
            }
        }
    }

    // Refresh harga_per_kg groupInfo utama jika bersumber dari kontainer
    if (!empty($groupInfo['id_kontainer'])) {
        $rRefG = $conn->query("SELECT harga_per_kg, berat_awal FROM bb_pembelian_awal WHERE id = $id_pembelian LIMIT 1");
        if ($rRefG && ($rRowG = $rRefG->fetch_assoc())) {
            if ((float)($rRowG['harga_per_kg'] ?? 0) > 0) {
                $groupInfo['harga_per_kg'] = (float)$rRowG['harga_per_kg'];
            }
        }
    }
}

// Query data seluruh pembelian yang tergabung untuk menghitung total bahan awal, WAC, dan daftar sumber
$sqlAllInfo = "
    SELECT 
        pa.id as id_pembelian,
        pa.kode_batch,
        pa.sumber_bahan,
        pa.truk_no_plat,
        pa.tanggal_pembelian,
        COALESCE(pnd.berat_masuk, pa.berat_awal) as berat_awal,
        pa.harga_per_kg,
        pa.harga_beli_awal,
        COALESCE(c.container_number, c_pd.container_number) as container_number,
        COALESCE(c.selling_price, c_pd.selling_price) as selling_price,
        s.nama_supplier,
        pn.nama_penampungan,
        COALESCE(NULLIF(TRIM(pa.truk_no_plat), ''), tr.no_plat) as no_plat,
        COALESCE(NULLIF(TRIM(pa.truk_nama_supir), ''), tr.nama_supir) as nama_supir,
        COALESCE(NULLIF(TRIM(pa.truk_wilayah), ''), tr.wilayah) as wilayah
    FROM bb_pembelian_awal pa
    LEFT JOIN containers c ON c.id = pa.id_kontainer
    LEFT JOIN (
        SELECT DISTINCT pd.id_pembelian, pd.id_kontainer, c2.container_number, c2.selling_price
        FROM bb_proses_detail pd
        JOIN containers c2 ON c2.id = pd.id_kontainer
        WHERE pd.tahap_ke = 0
    ) c_pd ON c_pd.id_pembelian = pa.id
    LEFT JOIN bb_truk tr ON tr.id = pa.id_truk
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN (
        SELECT id_pembelian, id_penampungan, SUM(berat_masuk) as berat_masuk
        FROM bb_penampungan_detail
        WHERE " . ($id_penampungan_group > 0 ? "id_penampungan = $id_penampungan_group" : "1 = 0") . "
        GROUP BY id_pembelian
    ) pnd ON pnd.id_pembelian = pa.id
    LEFT JOIN bb_penampungan pn ON pn.id = pnd.id_penampungan
    WHERE pa.id IN ($inClause)
    ORDER BY pa.id ASC
";
$resAllInfo = $conn->query($sqlAllInfo);

$containers = [];
$trucks = [];
$suppliers = [];
$penampungans = [];
$daftar_sumber_gabungan = [];
$total_berat_mentah_awal = 0.0;
$total_nilai_awal = 0.0;

// Ambil data akumulasi intake tahap 0 khusus sub-batch ini (jika ada) untuk memastikan berat tertimbang digunakan akurat
$batch_intakes_by_pa = [];
if (!empty($kode_produksi_batch)) {
    $stmtBI = $conn->prepare("
        SELECT id_pembelian, SUM(berat_masuk) as total_berat_masuk, MAX(hpp_temporary) as hpp_temporary, MAX(metode_produksi) as metode_produksi, MAX(catatan) as catatan_intake 
        FROM bb_proses_detail 
        WHERE kode_produksi = ? AND tahap_ke = 0 AND status != 'batal'
        GROUP BY id_pembelian
    ");
    $stmtBI->bind_param("s", $kode_produksi_batch);
    $stmtBI->execute();
    $resBI = $stmtBI->get_result();
    while ($rBI = $resBI->fetch_assoc()) {
        $pId = (int)$rBI['id_pembelian'];
        $batch_intakes_by_pa[$pId] = $rBI;
    }
    $stmtBI->close();
}

// Hitung WAC penampungan gabungan jika batch ini bersumber dari penampungan
$penampungan_wac_val = 0.0;
if ($id_penampungan_group > 0) {
    $qWacPn = $conn->query("
        SELECT SUM(pnd.berat_masuk * COALESCE(pa.harga_per_kg, pa.harga_beli_awal, 0)) / NULLIF(SUM(pnd.berat_masuk), 0) as wac
        FROM bb_penampungan_detail pnd
        JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
        WHERE pnd.id_penampungan = $id_penampungan_group
    ");
    if ($qWacPn && ($rWp = $qWacPn->fetch_assoc())) {
        $penampungan_wac_val = (float)($rWp['wac'] ?? 0);
    }
}

if ($resAllInfo) {
    while ($row = $resAllInfo->fetch_assoc()) {
        $kode_batch_pembelian = !empty($row['kode_batch']) ? trim($row['kode_batch']) : '';

        $tipe_sumber_item = 'Pembelian';
        $label_sumber_item = $kode_batch_pembelian;
        $detail_sumber_item = '';

        if (!empty($row['container_number'])) {
            $containers[] = trim($row['container_number']);
            $tipe_sumber_item = 'Kontainer';
            $label_sumber_item = 'Kontainer #' . trim($row['container_number']);
            $detail_sumber_item = $kode_batch_pembelian;
        } elseif (($row['sumber_bahan'] ?? '') === 'truk' || !empty($row['truk_no_plat']) || !empty($row['no_plat'])) {
            $plat = trim($row['truk_no_plat'] ?: ($row['no_plat'] ?: ''));
            $truck_ident = !empty($plat) ? $plat : (!empty($kode_batch_pembelian) ? $kode_batch_pembelian : 'Truk');
            $trucks[] = $truck_ident;
            $tipe_sumber_item = 'Truk';
            $label_sumber_item = 'Truk ' . ($plat ?: 'Armada');
            $supir = trim($row['nama_supir'] ?? '');
            $detail_sumber_item = ($supir ? "Supir: $supir | " : "") . $kode_batch_pembelian;
        } elseif (!empty($row['nama_supplier']) || ($row['sumber_bahan'] ?? '') === 'supplier') {
            $sup_ident = !empty($row['nama_supplier']) ? trim($row['nama_supplier']) : (!empty($kode_batch_pembelian) ? $kode_batch_pembelian : 'Supplier');
            $suppliers[] = $sup_ident;
            $tipe_sumber_item = 'Supplier';
            $label_sumber_item = 'Supplier ' . trim($row['nama_supplier'] ?: 'Supplier');
            $detail_sumber_item = $kode_batch_pembelian;
        } elseif (!empty($kode_batch_pembelian)) {
            $suppliers[] = $kode_batch_pembelian;
            $detail_sumber_item = $kode_batch_pembelian;
        }

        if (!empty($row['nama_penampungan'])) {
            $penampungans[] = trim($row['nama_penampungan']);
        }

        $id_pem_item = (int)$row['id_pembelian'];
        $berat = (float)$row['berat_awal'];
        // Gunakan berat aktual intake spesifik di bb_proses_detail jika ada (misal intake sebagian / tertimbang), bukan seluruh tonase pembelian awal
        if (isset($batch_intakes_by_pa[$id_pem_item]) && (float)$batch_intakes_by_pa[$id_pem_item]['total_berat_masuk'] > 0) {
            $berat = (float)$batch_intakes_by_pa[$id_pem_item]['total_berat_masuk'];
        }

        // Harga acuan item sumber bahan: gunakan HPP spesifik dari masing-masing sumber bahan baku
        $harga = 0.0;
        if ((float)($row['harga_per_kg'] ?? 0) > 0) {
            $harga = (float)$row['harga_per_kg'];
        } elseif ((float)($row['harga_beli_awal'] ?? 0) > 0) {
            $harga = (float)$row['harga_beli_awal'];
        } elseif ((float)($row['selling_price'] ?? 0) > 0) {
            $harga = (float)$row['selling_price'];
        } elseif ($penampungan_wac_val > 0) {
            $harga = $penampungan_wac_val;
        } else {
            $harga = (float)($groupInfo['harga_per_kg'] ?? 0);
        }

        $total_berat_mentah_awal += $berat;
        $total_nilai_awal += ($berat * $harga);

        $catatan_item = $batch_intakes_by_pa[$id_pem_item]['catatan_intake'] ?? '';
        if (empty($catatan_batch_awal) && !empty($catatan_item)) {
            $catatan_batch_awal = $catatan_item;
        }

        $daftar_sumber_gabungan[] = [
            'id_pembelian' => $id_pem_item,
            'kode_batch' => $kode_batch_pembelian,
            'tipe' => $tipe_sumber_item,
            'label' => $label_sumber_item,
            'detail' => $detail_sumber_item,
            'catatan' => $catatan_item,
            'tanggal' => $row['tanggal_pembelian'] ?? '',
            'berat' => $berat,
            'harga' => $harga,
            'total_nilai' => ($berat * $harga)
        ];
    }
}

// Pastikan semua kontainer & truk yang tercatat di bb_proses_detail tahap 0 masuk ke array sumber
if (!empty($kode_produksi_batch)) {
    $stmtAllK = $conn->prepare("
        SELECT DISTINCT c.container_number 
        FROM bb_proses_detail pd 
        LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian 
        JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
        WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
    ");
    $stmtAllK->bind_param("s", $kode_produksi_batch);
    $stmtAllK->execute();
    $resAllK = $stmtAllK->get_result();
    while ($rK = $resAllK->fetch_assoc()) {
        if (!empty($rK['container_number'])) {
            $containers[] = trim($rK['container_number']);
        }
    }
    $stmtAllK->close();

    $stmtAllT = $conn->prepare("
        SELECT DISTINCT COALESCE(NULLIF(TRIM(pa.truk_no_plat), ''), tr.no_plat) as plat_no
        FROM bb_proses_detail pd 
        LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian 
        LEFT JOIN bb_truk tr ON tr.id = COALESCE(pd.id_truk, pa.id_truk)
        WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
          AND (pd.id_truk IS NOT NULL OR pa.sumber_bahan = 'truk' OR pa.truk_no_plat IS NOT NULL)
    ");
    $stmtAllT->bind_param("s", $kode_produksi_batch);
    $stmtAllT->execute();
    $resAllT = $stmtAllT->get_result();
    while ($rT = $resAllT->fetch_assoc()) {
        if (!empty($rT['plat_no'])) {
            $trucks[] = trim($rT['plat_no']);
        }
    }
    $stmtAllT->close();
}

// Jika sub-batch spesifik memiliki alokasi tahap_ke = 0 (misal dari kontainer/truk/supplier tertimbang), hitung total berat dan nilai aktual berdasarkan alokasi pembelian
if (!empty($kode_produksi_batch)) {
    // Sinkronisasi berat awal tahap 0 HANYA untuk kelompok Belum Tertimbang jika ada revisi pembelian di nota gudang
    // Pada mode tertimbang jangan overwrite karena berat awal merupakan input timbangan yang valid
    if ($metode_produksi_batch === 'belum_tertimbang') {
        $conn->query("
            UPDATE bb_proses_detail pd
            JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
            SET pd.berat_masuk = pa.berat_awal, pd.berat_keluar = pa.berat_awal
            WHERE pd.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'
              AND pd.tahap_ke = 0
              AND pd.status_batch = 'berjalan'
              AND pd.berat_masuk != pa.berat_awal
              AND (pd.id_penampungan IS NULL OR pd.id_penampungan = 0)
        ");

        // Sinkronisasi berat awal tahap 0 dari bb_penampungan_detail jika batch bersumber dari penampungan
        $conn->query("
            UPDATE bb_proses_detail pd
            JOIN bb_penampungan_detail pnd ON pnd.id_penampungan = pd.id_penampungan AND pnd.id_pembelian = pd.id_pembelian
            SET pd.berat_masuk = pnd.berat_masuk, pd.berat_keluar = pnd.berat_masuk
            WHERE pd.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'
              AND pd.tahap_ke = 0
              AND pd.status_batch = 'berjalan'
              AND pd.berat_masuk != pnd.berat_masuk
              AND pd.id_penampungan > 0
        ");
    }

    $stmtInitB = $conn->prepare("
        SELECT 
            SUM(pd.berat_masuk) as b_init,
            SUM(pd.berat_masuk * COALESCE(NULLIF(pa.harga_per_kg, 0), pa.harga_beli_awal, c.selling_price, 0)) as val_init,
            MAX(pd.hpp_temporary) as hpp_temp
        FROM bb_proses_detail pd
        JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
        LEFT JOIN containers c ON c.id = COALESCE(pd.id_kontainer, pa.id_kontainer)
        WHERE pd.kode_produksi = ? AND pd.tahap_ke = 0 AND pd.status != 'batal'
    ");
    $stmtInitB->bind_param("s", $kode_produksi_batch);
    $stmtInitB->execute();
    $rInitB = $stmtInitB->get_result()->fetch_assoc();
    $stmtInitB->close();

    if ($rInitB && (float)$rInitB['b_init'] > 0) {
        $b_pd = (float)$rInitB['b_init'];
        $val_pd = (float)($rInitB['val_init'] ?? 0);
        if ($metode_produksi_batch === 'tertimbang') {
            $total_berat_mentah_awal = $b_pd;
            if ($val_pd > 0) {
                $total_nilai_awal = $val_pd;
            } elseif ($penampungan_wac_val > 0) {
                $total_nilai_awal = $total_berat_mentah_awal * $penampungan_wac_val;
            } else {
                $hpp_temp = (float)($rInitB['hpp_temp'] ?? 0);
                $harga_acuan_temp = ($hpp_temp > 0) ? $hpp_temp : (((float)($groupInfo['harga_per_kg'] ?? 0) > 0) ? (float)$groupInfo['harga_per_kg'] : (float)($groupInfo['selling_price'] ?? 0));
                $total_nilai_awal = $total_berat_mentah_awal * $harga_acuan_temp;
            }
        } else {
            $total_berat_mentah_awal = max($total_berat_mentah_awal, $b_pd);
            if ($val_pd > 0) {
                $total_nilai_awal = max($total_nilai_awal, $val_pd);
            } elseif ($penampungan_wac_val > 0) {
                $total_nilai_awal = $total_berat_mentah_awal * $penampungan_wac_val;
            } else {
                $hpp_temp = (float)($rInitB['hpp_temp'] ?? 0);
                $harga_acuan_temp = ($hpp_temp > 0) ? $hpp_temp : (((float)($groupInfo['harga_per_kg'] ?? 0) > 0) ? (float)$groupInfo['harga_per_kg'] : (float)($groupInfo['selling_price'] ?? 0));
                $total_nilai_awal = $total_berat_mentah_awal * $harga_acuan_temp;
            }
        }
    }
}

// Pastikan nama penampungan masuk jika ada id_penampungan_group
if ($id_penampungan_group > 0 && !empty($groupInfo['nama_penampungan']) && !in_array($groupInfo['nama_penampungan'], $penampungans)) {
    $penampungans[] = $groupInfo['nama_penampungan'];
}

$containers = array_values(array_unique(array_filter($containers)));
$trucks = array_values(array_unique(array_filter($trucks)));
$suppliers = array_values(array_unique(array_filter($suppliers)));
$penampungans = array_values(array_unique(array_filter($penampungans)));

$jml_kontainer = count($containers);
$jml_truk = count($trucks);
$jml_supplier = count($suppliers);
$total_sumber_gabungan = count($daftar_sumber_gabungan);
if ($total_sumber_gabungan <= 0) {
    $total_sumber_gabungan = max($jml_kontainer + $jml_truk + $jml_supplier, count($all_id_pembelian));
}

// Tentukan apakah batch gabungan
$is_gabungan = ($total_sumber_gabungan > 1 || count($all_id_pembelian) > 1 || $jml_kontainer > 1 || $jml_truk > 1 || count($penampungans) > 0 || $id_penampungan_group > 0);

// Hitung WAC (Weighted Average Cost)
$wac = ($total_berat_mentah_awal > 0) ? ($total_nilai_awal / $total_berat_mentah_awal) : 0.0;
if ($is_gabungan && $wac > 0) {
    $harga_acuan = $wac;
} elseif ($penampungan_wac_val > 0) {
    $harga_acuan = $penampungan_wac_val;
} else {
    $harga_acuan = (((float)($groupInfo['harga_per_kg'] ?? 0) > 0) ? (float)$groupInfo['harga_per_kg'] : ((float)($groupInfo['selling_price'] ?? 0) > 0 ? (float)$groupInfo['selling_price'] : $wac));
}

// Sinkronkan hpp_temporary di bb_proses_detail jika batch masih berjalan dan Harga Acuan berubah
if (!empty($kode_produksi_batch) && $harga_acuan > 0) {
    $current_acuan_rounded = round($harga_acuan, 2);
    $conn->query("
        UPDATE bb_proses_detail 
        SET hpp_temporary = $current_acuan_rounded 
        WHERE kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "' 
          AND status_batch = 'berjalan'
          AND ABS(COALESCE(hpp_temporary, 0) - $current_acuan_rounded) > 0.01
    ");
}

// Format Nama Sumber Lengkap
$sumber_parts = [];
if (!empty($penampungans)) {
    $sumber_parts[] = 'Penampungan: ' . implode(', ', array_unique($penampungans));
} elseif ($id_penampungan_group > 0 && !empty($groupInfo['nama_penampungan'])) {
    $sumber_parts[] = 'Penampungan: ' . $groupInfo['nama_penampungan'];
} else {
    if (!empty($containers)) {
        $sumber_parts[] = 'Kontainer: ' . implode(', ', array_unique($containers));
    }
    if (!empty($trucks)) {
        $sumber_parts[] = 'Truk: ' . implode(', ', array_unique($trucks));
    }
    if (!empty($suppliers)) {
        $sumber_parts[] = 'Supplier: ' . implode(', ', array_unique($suppliers));
    }
    if (empty($sumber_parts)) {
        $sumber_parts[] = 'Pembelian #' . implode(', #', $all_id_pembelian);
    }
}
$sumber_nama = implode(' | ', $sumber_parts);

// Kondisi WHERE untuk kelompok produksi ini
$whereCondition = !empty($kode_produksi_batch)
    ? "pd.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(pd.id_penampungan = $id_penampungan_group OR pd.id_pembelian IN ($inClause))"
        : "pd.id_pembelian = $id_pembelian");

// Hitung total bahan mentah yang sudah diambil dari gudang (tahap yang tidak mengambil dari wadah)
$sqlMentahTerpakai = "
    SELECT COALESCE(SUM(
        CASE 
            WHEN pd.berat_masuk > 0 THEN pd.berat_masuk 
            ELSE pd.berat_keluar 
        END
    ), 0) as mentah_terpakai 
    FROM bb_proses_detail pd 
    WHERE $whereCondition 
      AND pd.status = 'aktif' 
      AND (pd.id_wadah_asal IS NULL OR pd.id_wadah_asal = 0)
      AND pd.tahap_ke > 0
";
$resMt = $conn->query($sqlMentahTerpakai);
$total_mentah_terpakai = $resMt ? (float)$resMt->fetch_assoc()['mentah_terpakai'] : 0.0;
$sisa_mentah_gudang = 0.0; // Dihitung di bawah setelah akumulasi total hasil akhir

// Ambil daftar wadah penampung tahap (WIP) untuk kelompok ini
if (!empty($kode_produksi_batch)) {
    $escKp = $conn->real_escape_string($kode_produksi_batch);
    $conds = ["kode_produksi = '$escKp'"];
    if ($id_penampungan_group > 0) {
        $conds[] = "(id_penampungan = $id_penampungan_group AND (kode_produksi IS NULL OR kode_produksi = '' OR kode_produksi = '$escKp'))";
    }
    if (!empty($inClause)) {
        $conds[] = "(id_pembelian IN ($inClause) AND (kode_produksi IS NULL OR kode_produksi = '' OR kode_produksi = '$escKp'))";
    }
    $wadahWhere = "(" . implode(" OR ", $conds) . ")";
} elseif ($id_penampungan_group > 0) {
    $wadahWhere = "(id_penampungan = $id_penampungan_group OR id_pembelian IN ($inClause))";
} else {
    $wadahWhere = "id_pembelian = $id_pembelian";
}
$resWadah = $conn->query("SELECT * FROM bb_wadah_tahap WHERE $wadahWhere ORDER BY id ASC");
$wadahList = [];
$total_stok_wip_kg = 0;
while ($w = $resWadah->fetch_assoc()) {
    $wadahList[] = $w;
    $total_stok_wip_kg += (float)$w['stok_tersedia'];
}

// Ambil daftar produk hasil akhir (bb_hasil_produksi) sesuai jenis bahan batch ini
$id_bahan_aktif = (int)($groupInfo['id_bahan'] ?? 1);
$stmtProdukAkhir = $conn->prepare("SELECT id, id_bahan, nama_produk, jumlah, satuan FROM bb_hasil_produksi WHERE id_bahan = ? ORDER BY nama_produk ASC");
$stmtProdukAkhir->bind_param("i", $id_bahan_aktif);
$stmtProdukAkhir->execute();
$resProdukAkhir = $stmtProdukAkhir->get_result();
$produkHasilAkhirList = [];
if ($resProdukAkhir) {
    while ($rPA = $resProdukAkhir->fetch_assoc()) {
        $produkHasilAkhirList[] = $rPA;
    }
}
$stmtProdukAkhir->close();

// Ambil daftar tarif biaya borongan aktif (bb_packing_fee)
$resPackingFee = $conn->query("SELECT * FROM bb_packing_fee ORDER BY biaya_per_kg ASC, id ASC");
$packingFeeList = [];
if ($resPackingFee) {
    while ($rPf = $resPackingFee->fetch_assoc()) {
        $packingFeeList[] = $rPf;
    }
}

// Ambil semua aktivitas produksi harian (tahap_ke > 0)
$queryAktivitas = "
    SELECT 
        pd.id,
        pd.kode_produksi,
        pd.tanggal_proses,
        pd.tahap_ke,
        pd.nama_tahap,
        pd.berat_masuk,
        pd.berat_keluar,
        pd.penyusutan,
        pd.catatan,
        pd.id_wadah_asal,
        pd.id_wadah_tujuan,
        pd.id_hasil_produksi,
        pd.created_at,
        wa.nama_tahap as nama_wadah_asal,
        wa.nama_wadah as label_wadah_asal,
        wt.nama_tahap as nama_wadah_tujuan,
        wt.nama_wadah as label_wadah_tujuan,
        hp.nama_produk as nama_produk_tujuan
    FROM bb_proses_detail pd
    LEFT JOIN bb_wadah_tahap wa ON wa.id = pd.id_wadah_asal
    LEFT JOIN bb_wadah_tahap wt ON wt.id = pd.id_wadah_tujuan
    LEFT JOIN bb_hasil_produksi hp ON hp.id = pd.id_hasil_produksi
    WHERE $whereCondition AND pd.status = 'aktif' AND pd.tahap_ke > 0
    ORDER BY pd.tanggal_proses DESC, pd.id DESC
";
$resultAktivitas = $conn->query($queryAktivitas);

// Grouping aktivitas per tanggal
$aktivitasPerHari = [];
$total_output_keseluruhan = 0;
if ($resultAktivitas && $resultAktivitas->num_rows > 0) {
    while ($row = $resultAktivitas->fetch_assoc()) {
        $tgl = $row['tanggal_proses'];
        if (!isset($aktivitasPerHari[$tgl])) {
            $aktivitasPerHari[$tgl] = [];
        }
        $aktivitasPerHari[$tgl][] = $row;
        $total_output_keseluruhan += (float)$row['berat_keluar'];
    }
}

// Ambil data hasil produksi final per tanggal (bb_produksi_harian_final)
$whereFinalCondition = !empty($kode_produksi_batch)
    ? "kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(id_penampungan = $id_penampungan_group OR id_pembelian IN ($inClause))"
        : "id_pembelian = $id_pembelian");

$sqlFinalPerHari = "
    SELECT tanggal, COALESCE(SUM(jumlah_kg), 0) as total_final_kg
    FROM bb_produksi_harian_final
    WHERE ($whereFinalCondition)
    GROUP BY tanggal
";
$resFinPerHari = $conn->query($sqlFinalPerHari);
$finalPerHari = [];
if ($resFinPerHari) {
    while ($rf = $resFinPerHari->fetch_assoc()) {
        $finalPerHari[$rf['tanggal']] = (float)$rf['total_final_kg'];
    }
}
$total_hasil_akhir_keseluruhan = array_sum($finalPerHari);

// Ambil rekap hasil produksi akhir per produk batch ini (misal: Briket, Residu Arang, dll)
$whereFinalPf = !empty($kode_produksi_batch)
    ? "pf.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(pf.id_penampungan = $id_penampungan_group OR pf.id_pembelian IN ($inClause))"
        : "pf.id_pembelian = $id_pembelian");

$id_bahan_aktif = (int)($groupInfo['id_bahan'] ?? 0);

$sqlHasilAkhirBatch = "
    SELECT 
        pf.nama_produk,
        COALESCE(hp.id, 0) as id_produk,
        COALESCE(hp.satuan, 'Kg') as satuan,
        COALESCE(SUM(pf.jumlah_kg), 0) as total_batch_kg,
        COUNT(pf.id) as total_catatan,
        MIN(pf.tanggal) as tanggal_pertama,
        MAX(pf.tanggal) as tanggal_terakhir,
        COALESCE(hp.jumlah, 0) as stok_gudang_total,
        hp.keterangan,
        GROUP_CONCAT(DISTINCT pd.nama_tahap ORDER BY pd.id ASC SEPARATOR ', ') as list_tahap
    FROM bb_produksi_harian_final pf
    LEFT JOIN bb_hasil_produksi hp ON (LOWER(TRIM(hp.nama_produk)) = LOWER(TRIM(pf.nama_produk))" . ($id_bahan_aktif > 0 ? " AND hp.id_bahan = $id_bahan_aktif" : "") . ")
    LEFT JOIN bb_proses_detail pd ON pd.id = pf.id_proses_detail
    WHERE ($whereFinalPf)
    GROUP BY pf.nama_produk
    HAVING total_batch_kg > 0
    ORDER BY total_batch_kg DESC, pf.nama_produk ASC
";
$resHasilAkhir = $conn->query($sqlHasilAkhirBatch);
$listHasilAkhirBatch = [];
if ($resHasilAkhir) {
    while ($rha = $resHasilAkhir->fetch_assoc()) {
        $listHasilAkhirBatch[] = $rha;
    }
}

// Log rincian per produk untuk modal drill-down
$sqlFinalLogs = "
    SELECT 
        pf.id,
        pf.tanggal,
        pf.nama_produk,
        pf.jumlah_kg,
        pf.catatan,
        COALESCE(pd.nama_tahap, '-') as nama_tahap
    FROM bb_produksi_harian_final pf
    LEFT JOIN bb_proses_detail pd ON pd.id = pf.id_proses_detail
    WHERE ($whereFinalPf)
    ORDER BY pf.tanggal DESC, pf.id DESC
";
$resFinalLogs = $conn->query($sqlFinalLogs);
$finalLogsByProduk = [];
if ($resFinalLogs) {
    while ($rfl = $resFinalLogs->fetch_assoc()) {
        $pName = trim($rfl['nama_produk']);
        if (!isset($finalLogsByProduk[$pName])) {
            $finalLogsByProduk[$pName] = [];
        }
        $finalLogsByProduk[$pName][] = $rfl;
    }
}

// Sisa Bahan Mentah Gudang dihitung di bawah setelah akumulasi total penyusutan & stok WIP

// Ambil data karyawan & upah per tanggal (bb_proses_karyawan)
$whereKaryawan = !empty($kode_produksi_batch)
    ? "kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(id_penampungan = $id_penampungan_group OR id_pembelian IN ($inClause))"
        : "id_pembelian = $id_pembelian");

$sqlKaryawanPerHari = "
    SELECT 
        tanggal, 
        COUNT(id) as total_karyawan,
        COALESCE(SUM(upah_diterima), 0) as total_gaji
    FROM bb_proses_karyawan
    WHERE ($whereKaryawan)
    GROUP BY tanggal
";
$resKaryawanPerHari = $conn->query($sqlKaryawanPerHari);
$karyawanPerHari = [];
if ($resKaryawanPerHari) {
    while ($rk = $resKaryawanPerHari->fetch_assoc()) {
        $karyawanPerHari[$rk['tanggal']] = [
            'total_karyawan' => (int)$rk['total_karyawan'],
            'total_gaji' => (float)$rk['total_gaji']
        ];
    }
}

// Masukkan juga tanggal yang ada data produksi final atau karyawan jika belum ada di aktivitas
foreach (array_keys($finalPerHari) as $tglF) {
    if (!isset($aktivitasPerHari[$tglF])) {
        $aktivitasPerHari[$tglF] = [];
    }
}
foreach (array_keys($karyawanPerHari) as $tglK) {
    if (!isset($aktivitasPerHari[$tglK])) {
        $aktivitasPerHari[$tglK] = [];
    }
}
krsort($aktivitasPerHari);

// ==============================================================
// QUERY REKAPITULASI TABEL PENYUSUTAN PRODUKSI PER PROSES
// Hanya menampilkan proses yang memiliki penyusutan langsung (ada input > 0, output > 0, dan susut > 0)
// ==============================================================
$sqlSusutProses = "
    SELECT 
        pd.nama_tahap,
        pd.tahap_ke,
        pd.tanggal_proses,
        SUM(pd.berat_masuk) as total_input,
        SUM(pd.berat_keluar) as total_output,
        SUM(pd.berat_masuk - pd.berat_keluar) as total_susut,
        ROUND(((SUM(pd.berat_masuk) - SUM(pd.berat_keluar)) / SUM(pd.berat_masuk)) * 100, 2) as persen_susut,
        'terverifikasi' as status_susut,
        COUNT(pd.id) as jumlah_catatan
    FROM bb_proses_detail pd
    WHERE $whereCondition 
      AND pd.status = 'aktif' 
      AND pd.tahap_ke > 0
    GROUP BY pd.tanggal_proses, pd.tahap_ke, pd.nama_tahap
    HAVING total_input > 0 
       AND total_output > 0 
       AND total_susut > 0
    ORDER BY pd.tanggal_proses DESC, pd.tahap_ke ASC
";
$resSusutProses = $conn->query($sqlSusutProses);
$listSusutProses = [];
$total_input_susut_all = 0.0;
$total_output_susut_all = 0.0;
$total_susut_bersih_all = 0.0;
$total_input_terverifikasi = 0.0;
$ada_susut_terverifikasi = false;
$ada_susut_belum_output = false;

if ($resSusutProses) {
    while ($rSp = $resSusutProses->fetch_assoc()) {
        $listSusutProses[] = $rSp;
        $in = (float)$rSp['total_input'];
        $out = (float)$rSp['total_output'];
        $susut = (float)$rSp['total_susut'];
        $total_input_susut_all += $in;
        $total_output_susut_all += $out;
        $total_susut_bersih_all += $susut;
        $total_input_terverifikasi += $in;
        $ada_susut_terverifikasi = true;
    }
}
$grand_persen_susut = ($total_input_terverifikasi > 0 && $ada_susut_terverifikasi)
    ? round(($total_susut_bersih_all / $total_input_terverifikasi) * 100, 2)
    : null;

// ==============================================================
// HITUNG SISA BAHAN MENTAH GUDANG
// Sisa Gudang murni menghitung sisa fisik bahan mentah di gudang:
// Total Bahan Mentah Awal dikurangi bahan mentah yang sudah ditarik dari gudang.
// Pengambilan/pengosongan stok pada wadah penampung tahap (WIP) tidak mempengaruhi sisa gudang.
// ==============================================================
$total_pengurang_gudang = max((float)$total_mentah_terpakai, (float)$total_hasil_akhir_keseluruhan + (float)$total_susut_bersih_all);
$sisa_mentah_gudang = (($status_batch_aktif ?? 'berjalan') === 'closed') ? 0.0 : max(0, (float)$total_berat_mentah_awal - $total_pengurang_gudang);

// Ambil daftar master tahapan proses dari database (bb_proses_master)
$id_bahan_current = (int)($groupInfo['id_bahan'] ?? 1);
$nama_bahan_current = $groupInfo['nama_bahan'] ?? 'Bahan';
$resTahapMaster = $conn->query("SELECT id, nama_proses, urutan_tahap, resep_default FROM bb_proses_master WHERE id_bahan = $id_bahan_current ORDER BY urutan_tahap ASC, id ASC");
$tahapList = [];
$mapTahapResep = [];
if ($resTahapMaster && $resTahapMaster->num_rows > 0) {
    while ($rTm = $resTahapMaster->fetch_assoc()) {
        $tahapList[] = $rTm;
        if (!empty($rTm['resep_default'])) {
            $dec = json_decode($rTm['resep_default'], true);
            if (is_array($dec)) {
                $mapTahapResep[$rTm['nama_proses']] = isset($dec['items']) ? $dec['items'] : $dec;
            }
        }
    }
}
if (empty($tahapList)) {
    // Seed default 7 proses arang HANYA jika bahan memang Arang
    $isArang = (stripos($nama_bahan_current, 'arang') !== false || $id_bahan_current === 1);
    if ($isArang) {
        $defaultStages = ['Ayak', 'Crusher', 'Mixer', 'Blending', 'Cetak', 'Oven', 'Packing'];
        $u = 1;
        $stmtIns = $conn->prepare("INSERT INTO bb_proses_master (id_bahan, nama_proses, urutan_tahap) VALUES (?, ?, ?)");
        foreach ($defaultStages as $ds) {
            $stmtIns->bind_param("isi", $id_bahan_current, $ds, $u);
            $stmtIns->execute();
            $tahapList[] = ['id' => $stmtIns->insert_id, 'nama_proses' => $ds, 'urutan_tahap' => $u];
            $u++;
        }
    }
}

// Preset color map untuk tahapan proses
$tahapColorMap = [
    'Ayak' => 'bg-amber-100 text-amber-800 border-amber-300',
    'Crusher' => 'bg-blue-100 text-blue-800 border-blue-300',
    'Mixer' => 'bg-indigo-100 text-indigo-800 border-indigo-300',
    'Blending' => 'bg-purple-100 text-purple-800 border-purple-300',
    'Cetak' => 'bg-cyan-100 text-cyan-800 border-cyan-300',
    'Oven' => 'bg-orange-100 text-orange-800 border-orange-300',
    'Packing' => 'bg-emerald-100 text-emerald-800 border-emerald-300',
    'Jemur' => 'bg-yellow-100 text-yellow-800 border-yellow-300',
    'Rotary' => 'bg-teal-100 text-teal-800 border-teal-300',
    'Sortir' => 'bg-pink-100 text-pink-800 border-pink-300'
];

$stagePalette = [
    'bg-blue-100 text-blue-800 border-blue-300',
    'bg-indigo-100 text-indigo-800 border-indigo-300',
    'bg-purple-100 text-purple-800 border-purple-300',
    'bg-amber-100 text-amber-800 border-amber-300',
    'bg-emerald-100 text-emerald-800 border-emerald-300',
    'bg-cyan-100 text-cyan-800 border-cyan-300',
    'bg-orange-100 text-orange-800 border-orange-300',
    'bg-teal-100 text-teal-800 border-teal-300',
    'bg-pink-100 text-pink-800 border-pink-300',
    'bg-rose-100 text-rose-800 border-rose-300'
];

// Tahap proses murni tertaut pada jenis bahan ini
$tahapBahanPreset = [];
foreach ($tahapList as $idx => $tRow) {
    $nm = $tRow['nama_proses'];
    $color = $tahapColorMap[$nm] ?? $stagePalette[$idx % count($stagePalette)];
    $tahapBahanPreset[] = [
        'id' => $tRow['id'],
        'nama' => $nm,
        'urutan' => $tRow['urutan_tahap'] ?? ($idx + 1),
        'color' => $color
    ];
}
// Alias kompatibilitas
$tahapArangPreset = $tahapBahanPreset;

// Ambil daftar Bahan Tambahan dari bb_bahan_tambahan (untuk opsi dropdown modal)
$resBahanTambahan = $conn->query("SELECT id, nama_bahan, satuan, jumlah_berat, stok_minimum, harga_per_satuan, tanggal_beli FROM bb_bahan_tambahan ORDER BY nama_bahan ASC, tanggal_beli DESC");
$listBahanTambahan = [];
if ($resBahanTambahan) {
    while ($rBt = $resBahanTambahan->fetch_assoc()) {
        $listBahanTambahan[] = $rBt;
    }
}

// Ambil daftar Karyawan Aktif untuk checklist penugasan di modal produksi
$allKaryawanMaster = [];
$id_bahan_aktif_karyawan = (int)($groupInfo['id_bahan'] ?? 0);
$whereKaryawanMaster = "status = 'aktif'";
if ($id_bahan_aktif_karyawan > 0) {
    $whereKaryawanMaster .= " AND (id_bahan = $id_bahan_aktif_karyawan OR id_bahan IS NULL OR id_bahan = 0)";
}
$resAllK = $conn->query("SELECT id, nama, basic, gaji, id_divisi FROM bb_karyawan WHERE $whereKaryawanMaster ORDER BY nama ASC");
if ($resAllK) {
    while ($rK = $resAllK->fetch_assoc()) {
        $allKaryawanMaster[] = $rK;
    }
}

// Ambil data Pengeluaran Lain untuk batch / kelompok produksi ini
$wherePengeluaranLain = !empty($kode_produksi_batch)
    ? "ppl.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(ppl.id_penampungan = $id_penampungan_group OR ppl.id_pembelian IN ($inClause))"
        : "ppl.id_pembelian = $id_pembelian");

$sqlPengeluaranLain = "
    SELECT 
        ppl.*,
        bt.nama_bahan as ref_nama_bahan,
        bt.satuan as ref_satuan,
        COALESCE(NULLIF(ppl.tahap_produksi, ''), pd.nama_tahap, '') as tahap_produksi
    FROM bb_produksi_pengeluaran_lain ppl
    LEFT JOIN bb_bahan_tambahan bt ON bt.id = ppl.id_bahan_tambahan
    LEFT JOIN bb_proses_detail pd ON pd.id = ppl.id_proses_detail
    WHERE $wherePengeluaranLain
    ORDER BY ppl.tanggal DESC, ppl.id DESC
";
$resPengeluaranLain = $conn->query($sqlPengeluaranLain);
$listPengeluaranLain = [];
$total_biaya_pengeluaran_lain = 0.0;
$total_biaya_bt = 0.0;
$total_biaya_lainnya = 0.0;

if ($resPengeluaranLain) {
    while ($rPl = $resPengeluaranLain->fetch_assoc()) {
        $listPengeluaranLain[] = $rPl;
        $biaya = (float)$rPl['total_biaya'];
        $total_biaya_pengeluaran_lain += $biaya;
        if ($rPl['jenis_pengeluaran'] === 'bahan_tambahan') {
            $total_biaya_bt += $biaya;
        } else {
            $total_biaya_lainnya += $biaya;
        }
    }
}

// ==============================================================
// QUERY SUMBER BAHAN BAKU TERSEDIA (TRUK, KONTAINER, SUPPLIER)
// Sesuai dengan jenis bahan baku batch saat ini
// ==============================================================
$is_arang = (stripos($groupInfo['nama_bahan'], 'arang') !== false || (int)$groupInfo['id_bahan'] === 1);
$is_cengkeh = (stripos($groupInfo['nama_bahan'], 'cengkeh') !== false || (int)$groupInfo['id_bahan'] === 4);

// 1. Armada Truk Kedatangan (Khusus Arang atau bahan selain cengkeh)
$availTrucks = [];
if ($is_arang || !$is_cengkeh) {
    $qAvailTruk = "
        SELECT 
            pa.id as id_pembelian,
            pa.kode_batch,
            COALESCE(NULLIF(TRIM(pa.truk_no_plat), ''), 'Truk') as no_plat,
            COALESCE(NULLIF(TRIM(pa.truk_nama_supir), ''), '-') as nama_supir,
            COALESCE(NULLIF(TRIM(pa.truk_wilayah), ''), '-') as wilayah,
            COALESCE(pa.truk_tanggal_kedatangan, pa.tanggal_pembelian) as tanggal_kedatangan,
            pa.berat_awal,
            pa.harga_per_kg,
            (pa.berat_awal - COALESCE(pd_agg.terpakai_prod, 0) - COALESCE(pnd_agg.terpakai_penampungan, 0)) as sisa_stok
        FROM bb_pembelian_awal pa
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) as terpakai_prod
            FROM bb_proses_detail
            WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
            GROUP BY id_pembelian
        ) pd_agg ON pd_agg.id_pembelian = pa.id
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
            FROM bb_penampungan_detail
            GROUP BY id_pembelian
        ) pnd_agg ON pnd_agg.id_pembelian = pa.id
        WHERE pa.id_bahan = ? 
          AND pa.sumber_bahan = 'truk'
          AND (pa.status IS NULL OR pa.status != 'selesai_siap_jual')
        ORDER BY pa.tanggal_pembelian DESC, pa.id DESC
    ";
    $stmtAvT = $conn->prepare($qAvailTruk);
    if ($stmtAvT) {
        $stmtAvT->bind_param("i", $groupInfo['id_bahan']);
        $stmtAvT->execute();
        $resAvT = $stmtAvT->get_result();
        while ($rowT = $resAvT->fetch_assoc()) {
            $sisa = round((float)$rowT['sisa_stok'], 2);
            if ($sisa > 0) {
                $rowT['sisa_stok'] = $sisa;
                $availTrucks[] = $rowT;
            }
        }
        $stmtAvT->close();
    }
}

// 2. Kontainer Lunas (Khusus Arang)
$availContainers = [];
if ($is_arang) {
    $qAvailC = "
        SELECT 
            c.id as id_kontainer,
            c.container_number,
            c.lunas_at,
            c.selling_price,
            COALESCE(bkt.berat_sampai, t.total_weight, 0) as total_weight,
            t.total_weight as weight_kirim,
            bkt.berat_sampai,
            (COALESCE(t.grand_total, 0) + COALESCE(e.total_expense, 0)) as total_cost,
            COALESCE(bkp.total_pengeluaran_lain, 0) as total_pengeluaran_lain,
            pa.harga_per_kg as pa_harga_per_kg,
            COALESCE(pd_used.terpakai, 0) as terpakai
        FROM containers c
        LEFT JOIN (
            SELECT container_id, SUM(weight_kg) as total_weight, SUM(grand_total) as grand_total
            FROM transactions
            GROUP BY container_id
        ) t ON t.container_id = c.id
        LEFT JOIN (
            SELECT container_id, SUM(amount) as total_expense
            FROM expenses
            GROUP BY container_id
        ) e ON e.container_id = c.id
        LEFT JOIN (
            SELECT id_kontainer, SUM(nominal) as total_pengeluaran_lain
            FROM bb_kontainer_pengeluaran
            GROUP BY id_kontainer
        ) bkp ON bkp.id_kontainer = c.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = c.id
        LEFT JOIN bb_pembelian_awal pa ON pa.id_kontainer = c.id
        LEFT JOIN (
            SELECT COALESCE(pd.id_kontainer, pa.id_kontainer) as c_id, SUM(pd.berat_masuk) as terpakai
            FROM bb_proses_detail pd
            LEFT JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
            WHERE pd.tahap_ke = 0 AND pd.status != 'batal'
            GROUP BY c_id
        ) pd_used ON pd_used.c_id = c.id
        WHERE c.status = 'lunas'
        ORDER BY c.number ASC, c.id DESC
    ";
    $resAvC = $conn->query($qAvailC);
    if ($resAvC) {
        while ($rowC = $resAvC->fetch_assoc()) {
            $sisa = max(0, round((float)$rowC['total_weight'] - (float)$rowC['terpakai'], 2));
            if ($sisa > 0) {
                $pa_hpp = (float)($rowC['pa_harga_per_kg'] ?? 0);
                if ($pa_hpp > 0) {
                    $rowC['harga_per_kg'] = $pa_hpp;
                } else {
                    $sp = (float)($rowC['selling_price'] ?? 0);
                    $tc = (float)$rowC['total_cost'];
                    $tw = (float)$rowC['total_weight'];
                    $w_kirim = (float)($rowC['weight_kirim'] ?? $tw);
                    $pengeluaran_lain = (float)($rowC['total_pengeluaran_lain'] ?? 0);
                    $nilai_awal = ($sp > 0) ? ($w_kirim * $sp) : $tc;
                    $total_modal = $nilai_awal + $pengeluaran_lain;
                    $rowC['harga_per_kg'] = ($tw > 0) ? round($total_modal / $tw, 2) : (($sp > 0) ? $sp : 0);
                }
                $rowC['sisa_stok'] = $sisa;
                $availContainers[] = $rowC;
            }
        }
    }
}

// 3. Pembelian Mandiri Supplier (Khusus Bahan Non-Arang, misal Cengkeh)
// Untuk bahan Arang, sumber HANYA dari Truk dan Kontainer
$availSuppliers = [];
if (!$is_arang) {
    $qAvailSup = "
        SELECT 
            pa.id as id_pembelian,
            pa.kode_batch,
            s.nama_supplier,
            pa.tanggal_pembelian,
            pa.berat_awal,
            pa.harga_per_kg,
            (pa.berat_awal - COALESCE(pd_agg.terpakai_prod, 0) - COALESCE(pnd_agg.terpakai_penampungan, 0)) as sisa_stok
        FROM bb_pembelian_awal pa
        LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) as terpakai_prod
            FROM bb_proses_detail
            WHERE tahap_ke = 0 AND id_penampungan IS NULL AND status != 'batal'
            GROUP BY id_pembelian
        ) pd_agg ON pd_agg.id_pembelian = pa.id
        LEFT JOIN (
            SELECT id_pembelian, SUM(berat_masuk) as terpakai_penampungan
            FROM bb_penampungan_detail
            GROUP BY id_pembelian
        ) pnd_agg ON pnd_agg.id_pembelian = pa.id
        WHERE pa.id_bahan = ? 
          AND (pa.sumber_bahan = 'supplier' OR pa.sumber_bahan IS NULL)
          AND pa.id_kontainer IS NULL
          AND (pa.status IS NULL OR pa.status != 'selesai_siap_jual')
        ORDER BY pa.tanggal_pembelian DESC, pa.id DESC
    ";
    $stmtAvS = $conn->prepare($qAvailSup);
    if ($stmtAvS) {
        $stmtAvS->bind_param("i", $groupInfo['id_bahan']);
        $stmtAvS->execute();
        $resAvS = $stmtAvS->get_result();
        while ($rowS = $resAvS->fetch_assoc()) {
            $sisa = round((float)$rowS['sisa_stok'], 2);
            if ($sisa > 0) {
                $rowS['sisa_stok'] = $sisa;
                $availSuppliers[] = $rowS;
            }
        }
        $stmtAvS->close();
    }
}

// Tentukan default sumber tab berdasarkan jenis bahan:
// - Arang: 'truk' atau 'kontainer'
// - Cengkeh/Non-Arang: 'supplier'
$default_sumber_tab = $is_arang
    ? (!empty($availTrucks) ? 'truk' : (!empty($availContainers) ? 'kontainer' : 'truk'))
    : 'supplier';

// ==============================================================
// KALKULASI TOTAL PENGELUARAN & HPP BATCH / PRODUK JADI
// PROCESS COSTING ENGINE: HPP REALISTIS BERDASARKAN TAHAPAN & KONSUMSI
// ==============================================================
// Ambil seluruh rincian penugasan karyawan pada batch ini beserta tahapan kerjanya
$whereKaryawanAlias = !empty($kode_produksi_batch)
    ? "pk.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "'"
    : (($id_penampungan_group > 0)
        ? "(pk.id_penampungan = $id_penampungan_group OR pk.id_pembelian IN ($inClause))"
        : "pk.id_pembelian = $id_pembelian");

$sqlDetailKaryawanBatch = "
    SELECT 
        pk.id,
        pk.id_karyawan,
        k.nama as nama_karyawan,
        COALESCE(pk.id_proses_detail, 0) as id_proses_detail,
        COALESCE(pk.id_proses_master, pd.id_proses_master, 0) as id_proses_master,
        COALESCE(NULLIF(pk.nama_tahap, ''), pd.nama_tahap, pm.nama_proses, '') as nama_tahap,
        pk.tipe_gaji,
        pk.upah_diterima,
        pk.tanggal
    FROM bb_proses_karyawan pk
    LEFT JOIN bb_karyawan k ON k.id = pk.id_karyawan
    LEFT JOIN bb_proses_detail pd ON pd.id = pk.id_proses_detail
    LEFT JOIN bb_proses_master pm ON pm.id = pk.id_proses_master
    WHERE ($whereKaryawanAlias)
";
$resDkb = $conn->query($sqlDetailKaryawanBatch);
$detailKaryawanBatch = [];
$total_gaji_karyawan_batch = 0.0;
if ($resDkb) {
    while ($rDkb = $resDkb->fetch_assoc()) {
        $detailKaryawanBatch[] = $rDkb;
        $total_gaji_karyawan_batch += (float)$rDkb['upah_diterima'];
    }
}
if ($total_gaji_karyawan_batch <= 0 && !empty($karyawanPerHari)) {
    foreach ($karyawanPerHari as $kpItem) {
        $total_gaji_karyawan_batch += (float)($kpItem['total_gaji'] ?? 0);
    }
}

// Total nilai modal bahan awal & total pengeluaran batch
$total_modal_bahan_batch = (float)$total_nilai_awal;
$total_biaya_operasional_batch = (float)$total_biaya_pengeluaran_lain;
$total_pengeluaran_batch = $total_modal_bahan_batch + $total_biaya_operasional_batch + $total_gaji_karyawan_batch;

$hpp_rata_rata_batch = ($total_hasil_akhir_keseluruhan > 0)
    ? round($total_pengeluaran_batch / $total_hasil_akhir_keseluruhan, 2)
    : 0.0;
// 1. Bangun urutan tahapan master (Stage Order Map)
$stageOrderMap = [];
$stageOrderById = [];
$stageNameList = [];
foreach ($tahapBahanPreset as $idx => $tp) {
    $cleanName = strtolower(trim($tp['nama']));
    $u = (int)($tp['urutan'] ?? ($idx + 1));
    $stageOrderMap[$cleanName] = $u;
    if (!empty($tp['id'])) {
        $stageOrderById[(int)$tp['id']] = $u;
    }
    $stageNameList[$u] = $tp['nama'];
}
$maxPresetStageOrder = !empty($stageOrderMap) ? max(array_values($stageOrderMap)) : 1;

// Siapkan map ringkasan biaya per produk untuk card dan modal
// Helper untuk mencari stage order dari nama tahap atau id
$getStageOrder = function ($namaTahap, $idPm = 0) use ($stageOrderMap, $stageOrderById) {
    if ($idPm > 0 && isset($stageOrderById[$idPm])) {
        return (int)$stageOrderById[$idPm];
    }
    $clean = strtolower(trim((string)$namaTahap));
    if ($clean === '' || $clean === '-') {
        return 0;
    }
    if (isset($stageOrderMap[$clean])) {
        return (int)$stageOrderMap[$clean];
    }
    foreach ($stageOrderMap as $k => $ord) {
        if ($k !== '' && (stripos($clean, $k) !== false || stripos($k, $clean) !== false)) {
            return (int)$ord;
        }
    }
    return 0;
};

// Cek apakah produk utama sudah tercatat di hasil akhir batch
$hasMainProductLogged = false;
$totalResiduBatchKg = 0.0;
foreach ($listHasilAkhirBatch as $habItem) {
    $pName = trim($habItem['nama_produk']);
    $isRes = (stripos($pName, 'residu') !== false || stripos($pName, 'abu') !== false || stripos($pName, 'sampah') !== false);
    if ($isRes) {
        $totalResiduBatchKg += (float)$habItem['total_batch_kg'];
    } else {
        $hasMainProductLogged = true;
    }
}

// Default rendemen acuan untuk estimasi throughput batch
$defaultRendemen = 0.85;
if (stripos($groupInfo['nama_bahan'] ?? '', 'cengkeh') !== false || (int)($groupInfo['id_bahan'] ?? 0) === 4) {
    $defaultRendemen = 0.33;
}

// Jika belum ada produk utama tercatat di final (misal batch masih berjalan & baru ada residu),
// siapkan profil produk utama sebagai acuan stream batch agar pembagi alokasi tahap riil dan akurat
$estMainProductKg = 0.0;
$mainProductName = '';
if (!$hasMainProductLogged) {
    $beratAcuanBatch = max((float)$total_berat_mentah_awal, (float)$total_mentah_terpakai, (float)$total_stok_wip_kg);
    if ($beratAcuanBatch > 0) {
        $estMainProductKg = max(0.0, ($beratAcuanBatch * $defaultRendemen) - $totalResiduBatchKg);
    } else {
        $estMainProductKg = $totalResiduBatchKg > 0 ? ($totalResiduBatchKg * 4) : 0.0;
    }
    $id_bahan_cur = (int)($groupInfo['id_bahan'] ?? 1);
    $resMain = $conn->query("SELECT nama_produk FROM bb_hasil_produksi WHERE id_bahan = $id_bahan_cur AND LOWER(nama_produk) NOT LIKE '%residu%' AND LOWER(nama_produk) NOT LIKE '%abu%' AND LOWER(nama_produk) NOT LIKE '%sampah%' ORDER BY id ASC LIMIT 1");
    if ($resMain && $rM = $resMain->fetch_assoc()) {
        $mainProductName = trim($rM['nama_produk']);
    } else {
        $mainProductName = 'Produk Jadi (WIP)';
    }
}

// 2. Petakan tahapan maksimal yang dilalui oleh setiap produk akhir
$productMaxStage = [];
foreach ($listHasilAkhirBatch as $habItem) {
    $pName = trim($habItem['nama_produk']);
    $isRes = (stripos($pName, 'residu') !== false || stripos($pName, 'abu') !== false || stripos($pName, 'sampah') !== false);

    $maxOrd = 0;
    $maxStageName = '';

    $logs = $finalLogsByProduk[$pName] ?? [];
    foreach ($logs as $lg) {
        $stgName = trim($lg['nama_tahap'] ?? '');
        $ord = $getStageOrder($stgName);
        if ($ord > $maxOrd) {
            $maxOrd = $ord;
            $maxStageName = $stgName;
        }
    }

    if ($maxOrd === 0) {
        $maxOrd = $isRes ? 1 : $maxPresetStageOrder;
        $maxStageName = $isRes ? ($stageNameList[1] ?? 'Tahap Awal') : ($stageNameList[$maxPresetStageOrder] ?? 'Tahap Akhir');
    }

    $productMaxStage[$pName] = [
        'max_order' => $maxOrd,
        'max_stage_name' => $maxStageName ?: ($stageNameList[$maxOrd] ?? 'Tahap ' . $maxOrd),
        'is_residu' => $isRes,
        'is_virtual_wip' => false,
        'output_kg' => (float)$habItem['total_batch_kg']
    ];
}

// Masukkan profil stream produk utama ke kalkulasi jika belum ada produk utama tercatat
if (!$hasMainProductLogged && $estMainProductKg > 0 && !empty($mainProductName)) {
    $productMaxStage[$mainProductName] = [
        'max_order' => $maxPresetStageOrder,
        'max_stage_name' => $stageNameList[$maxPresetStageOrder] ?? 'Tahap Akhir',
        'is_residu' => false,
        'is_virtual_wip' => true,
        'output_kg' => $estMainProductKg
    ];
}

// 3. Hitung bobot kumulatif per tahapan (produk yang melalui tahapan s)
$stageTotalKg = [];
foreach ($productMaxStage as $pName => $pInfo) {
    for ($s = 1; $s <= $pInfo['max_order']; $s++) {
        $stageTotalKg[$s] = ($stageTotalKg[$s] ?? 0.0) + $pInfo['output_kg'];
    }
}

// 4. Alokasikan Tenaga Kerja (Labor) - HANYA KE PRODUK UTAMA (BRIKET)
// Residu adalah hasil sampingan tahap awal sehingga bebas dari beban upah tenaga kerja proses briket
$laborByProduct = [];
$laborWorkersByProduct = [];
$totalKgMainForLabor = 0.0;
foreach ($productMaxStage as $pName => $pInfo) {
    if (!$pInfo['is_residu']) {
        $totalKgMainForLabor += $pInfo['output_kg'];
    }
}

foreach ($detailKaryawanBatch as $kw) {
    $upah = (float)$kw['upah_diterima'];
    $sName = trim($kw['nama_tahap'] ?? '');
    $wName = trim($kw['nama_karyawan'] ?: 'Karyawan #' . $kw['id_karyawan']);

    foreach ($productMaxStage as $pName => $pInfo) {
        if (!$pInfo['is_residu'] && $totalKgMainForLabor > 0) {
            $pShare = ($pInfo['output_kg'] / $totalKgMainForLabor) * $upah;
            $laborByProduct[$pName] = ($laborByProduct[$pName] ?? 0.0) + $pShare;
            $laborWorkersByProduct[$pName][] = [
                'nama' => $wName,
                'tahap' => $sName ?: 'Proses Briket',
                'upah' => $upah,
                'alokasi' => $pShare,
                'tipe' => $kw['tipe_gaji'] ?? 'harian'
            ];
        }
    }
}

// 5. Alokasikan Biaya Operasional & Bahan Tambahan (Overhead) - HANYA KE PRODUK UTAMA (BRIKET)
// Biaya tepung tapioka, pengeringan oven, cetak, listrik, dll. 100% membebani proses briket
$overheadByProduct = [];
$overheadItemsByProduct = [];
$totalKgMainForOverhead = 0.0;
foreach ($productMaxStage as $pName => $pInfo) {
    if (!$pInfo['is_residu']) {
        $totalKgMainForOverhead += $pInfo['output_kg'];
    }
}

foreach ($listPengeluaranLain as $exp) {
    $biaya = (float)$exp['total_biaya'];
    $sName = trim($exp['tahap_produksi'] ?? '');
    $expName = trim($exp['nama_pengeluaran'] ?: ($exp['ref_nama_bahan'] ?: 'Biaya Lain'));

    foreach ($productMaxStage as $pName => $pInfo) {
        if (!$pInfo['is_residu'] && $totalKgMainForOverhead > 0) {
            $pShare = ($pInfo['output_kg'] / $totalKgMainForOverhead) * $biaya;
            $overheadByProduct[$pName] = ($overheadByProduct[$pName] ?? 0.0) + $pShare;
            $overheadItemsByProduct[$pName][] = [
                'nama' => $expName,
                'tahap' => $sName ?: 'Proses Briket',
                'total_biaya' => $biaya,
                'alokasi' => $pShare,
                'jenis' => $exp['jenis_pengeluaran'] ?? 'bahan_tambahan'
            ];
        }
    }
}

// 6. Alokasikan Modal Bahan Baku Awal (Raw Material)
$wac_dasar = ($total_berat_mentah_awal > 0 && $total_nilai_awal > 0)
    ? ($total_nilai_awal / $total_berat_mentah_awal)
    : ((float)($groupInfo['harga_per_satuan'] ?? 0));
if ($wac_dasar <= 0) $wac_dasar = (float)$wac;

$is_batch_closed = (($status_batch_aktif ?? 'berjalan') === 'closed');
$rawMaterialByProduct = [];

$defaultRendemen = 0.85;
if (stripos($groupInfo['nama_bahan'] ?? '', 'cengkeh') !== false || (int)($groupInfo['id_bahan'] ?? 0) === 4) {
    $defaultRendemen = 0.33;
}

if ($is_batch_closed) {
    // BATCH CLOSED: 100% modal bahan baku terserap tuntas
    $totalBahanResidu = 0.0;
    $totalKgProdukUtama = 0.0;
    foreach ($productMaxStage as $pName => $pInfo) {
        if ($pInfo['is_residu']) {
            $costRes = $pInfo['output_kg'] * $wac_dasar;
            $rawMaterialByProduct[$pName] = $costRes;
            $totalBahanResidu += $costRes;
        } else {
            $totalKgProdukUtama += $pInfo['output_kg'];
        }
    }
    $sisaModalBahan = max(0.0, $total_modal_bahan_batch - $totalBahanResidu);
    foreach ($productMaxStage as $pName => $pInfo) {
        if (!$pInfo['is_residu']) {
            if ($totalKgProdukUtama > 0) {
                $rawMaterialByProduct[$pName] = ($pInfo['output_kg'] / $totalKgProdukUtama) * $sisaModalBahan;
            } else {
                $rawMaterialByProduct[$pName] = 0.0;
            }
        }
    }
} else {
    // BATCH BERJALAN: HPP Sementara (Perkiraan) per kg output yang sudah jadi
    foreach ($productMaxStage as $pName => $pInfo) {
        $oKg = $pInfo['output_kg'];
        if ($pInfo['is_residu']) {
            $rawMaterialByProduct[$pName] = $oKg * $wac_dasar;
        } else {
            $rendemenP = $defaultRendemen;
            if (stripos($pName, 'bersih') !== false) {
                $rendemenP = $defaultRendemen * 0.95;
            }
            $costPerKgMat = ($rendemenP > 0) ? ($wac_dasar / $rendemenP) : $wac_dasar;
            $rawMaterialByProduct[$pName] = $oKg * $costPerKgMat;
        }
    }
}

// 7. Rangkum Cost Summary per Produk
$costSummaryByProduk = [];
$jumlah_produk_berjalan = count($listHasilAkhirBatch);

foreach ($listHasilAkhirBatch as $habItem) {
    $pName = trim($habItem['nama_produk']);
    $oKg = (float)$habItem['total_batch_kg'];
    $rasio = ($total_hasil_akhir_keseluruhan > 0) ? ($oKg / $total_hasil_akhir_keseluruhan) : 1.0;
    $biayaAlokasi = $total_pengeluaran_batch * $rasio;
    $hppSatuan = ($oKg > 0) ? round($biayaAlokasi / $oKg, 2) : 0.0;
    $pInfo = $productMaxStage[$pName] ?? [
        'max_order' => 1,
        'max_stage_name' => 'Tahap Akhir',
        'is_residu' => false,
        'output_kg' => (float)$habItem['total_batch_kg']
    ];

    $oKg = $pInfo['output_kg'];
    $isRes = $pInfo['is_residu'];

    $matCost = (float)($rawMaterialByProduct[$pName] ?? 0.0);
    $labCost = (float)($laborByProduct[$pName] ?? 0.0);
    $ovhCost = (float)($overheadByProduct[$pName] ?? 0.0);
    $totalHppProduk = $matCost + $labCost + $ovhCost;

    $hppSatuan = ($oKg > 0) ? round($totalHppProduk / $oKg, 2) : 0.0;
    $hppBahanPerKg = ($oKg > 0) ? round($matCost / $oKg, 2) : 0.0;
    $hppUpahPerKg = ($oKg > 0) ? round($labCost / $oKg, 2) : 0.0;
    $hppOvhPerKg = ($oKg > 0) ? round($ovhCost / $oKg, 2) : 0.0;

    $hppBebanPenuh = ($oKg > 0) ? round($total_pengeluaran_batch / $oKg, 2) : 0.0;

    $rasioOutput = ($total_hasil_akhir_keseluruhan > 0) ? ($oKg / $total_hasil_akhir_keseluruhan) : 1.0;

    $costSummaryByProduk[$pName] = [
        'nama_produk' => $pName,
        'satuan' => $habItem['satuan'] ?? 'Kg',
        'output_kg' => $oKg,
        'rasio_output' => $rasioOutput,
        'alokasi_pengeluaran' => $totalHppProduk,
        'is_residu' => $isRes,
        'status_hpp' => $is_batch_closed ? 'final' : 'sementara',
        'status_label' => $is_batch_closed ? 'HPP Final (Selesai)' : 'HPP Sementara',
        'max_order' => $pInfo['max_order'],
        'max_stage_name' => $pInfo['max_stage_name'],
        'hpp_satuan' => $hppSatuan,
        'hpp_bahan_baku' => $matCost,
        'hpp_bahan_baku_per_kg' => $hppBahanPerKg,
        'hpp_upah' => $labCost,
        'hpp_upah_per_kg' => $hppUpahPerKg,
        'hpp_overhead' => $ovhCost,
        'hpp_overhead_per_kg' => $hppOvhPerKg,
        'hpp_beban_penuh' => $hppBebanPenuh,
        'workers_detail' => $laborWorkersByProduct[$pName] ?? [],
        'overhead_detail' => $overheadItemsByProduct[$pName] ?? [],
        'total_pengeluaran_batch' => $total_pengeluaran_batch,
        'modal_bahan_batch' => $total_modal_bahan_batch,
        'operasional_batch' => $total_biaya_operasional_batch,
        'upah_batch' => $total_gaji_karyawan_batch
    ];
}

$hpp_rata_rata_batch = ($total_hasil_akhir_keseluruhan > 0)
    ? round(array_sum(array_column($costSummaryByProduk, 'alokasi_pengeluaran')) / $total_hasil_akhir_keseluruhan, 2)
    : 0.0;
?>

<?php
$activeMenu = "productions";
$activeModule = "Kelola Produksi Harian";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">
    <!-- Breadcrumb & Top Bar -->
    <div class="mb-6">
        <a href="index.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-gray-800 transition mb-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
            </svg>
            Kembali ke Dashboard Produksi
        </a>
        <div class="flex flex-col md:flex-row justify-between md:items-center gap-4">
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Kelola Produksi Harian</h1>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-blue-100 text-blue-900 border border-blue-300">
                        <?= count($tahapBahanPreset) ?> Proses <?= htmlspecialchars($groupInfo['nama_bahan'] ?? 'Bahan') ?>
                    </span>
                    <?php if (!empty($kode_produksi_batch)): ?>
                        <span class="font-mono font-bold text-xs bg-blue-50 text-blue-700 border border-blue-200 px-2.5 py-0.5 rounded-full">
                            <?= htmlspecialchars($kode_produksi_batch) ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="mt-2 flex items-center gap-2 flex-wrap">
                    <?php if (!empty($catatan_batch_awal)): ?>
                        <div class="inline-flex items-center gap-1.5 px-3 py-1 bg-amber-50 border border-amber-200 text-amber-900 rounded-xl text-xs font-medium shadow-2xs">
                            <span class="material-symbols-outlined text-amber-600 text-sm">notes</span>
                            <span>Catatan: <strong><?= htmlspecialchars($catatan_batch_awal) ?></strong></span>
                        </div>
                    <?php endif; ?>
                    <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                        <button type="button" onclick="openModalEditCatatanBatch()" class="inline-flex items-center gap-1 text-[11px] font-semibold text-gray-500 hover:text-blue-600 hover:underline transition cursor-pointer">
                            <span class="material-symbols-outlined text-xs">edit_note</span>
                            <span><?= !empty($catatan_batch_awal) ? 'Ubah Catatan' : '+ Tambah Catatan' ?></span>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <!-- Tombol Akhir Produksi & + Sumber Bahan (Truk / Kontainer) -->
                <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                    <button type="button" onclick="openTambahSumberModal()"
                        class="inline-flex items-center gap-1.5 bg-emerald-600 hover:bg-emerald-700 text-white px-3.5 py-2.5 rounded-xl font-bold text-xs shadow-2xs transition cursor-pointer">
                        + Sumber Bahan
                    </button>
                <?php else: ?>
                    <span class="inline-flex items-center gap-1.5 bg-emerald-50 border border-emerald-300 text-emerald-800 px-3.5 py-2.5 rounded-xl font-bold text-xs shadow-2xs">
                        <span class="material-symbols-outlined text-sm text-emerald-600">check_circle</span>
                        Batch Selesai (Closed)
                    </span>
                <?php endif; ?>

                <!-- Tombol Manajemen Tahap (Sesuai Bahan Baku) -->
                <button type="button" onclick="openKelolaTahapModal()"
                    class="inline-flex items-center gap-1.5 bg-blue-50 border border-blue-300 hover:bg-blue-100 text-blue-900 px-3.5 py-2.5 rounded-xl font-bold text-xs shadow-2xs transition cursor-pointer">
                    <span class="material-symbols-outlined text-sm text-blue-700">tune</span>
                    ⚙️ Manajemen Tahap (<?= htmlspecialchars($groupInfo['nama_bahan'] ?? 'Bahan') ?>)
                </button>
                <!-- Tombol + Pengeluaran Lain -->
                <button type="button" onclick="openPengeluaranLainModal()"
                    class="inline-flex items-center gap-1.5 bg-white border border-amber-300 hover:bg-amber-50 text-amber-800 px-3.5 py-2.5 rounded-xl font-semibold text-xs shadow-2xs transition cursor-pointer">
                    <span class="material-symbols-outlined text-sm text-amber-600">receipt_long</span>
                    + Pengeluaran Lain
                </button>
                <!-- Tombol Buat Wadah Manual -->
                <button onclick="openBuatWadahModal()"
                    class="inline-flex items-center gap-1.5 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-3.5 py-2.5 rounded-xl font-semibold text-xs shadow-2xs transition">
                    + Wadah Tahap
                </button>
                <!-- Tombol Utama + Produksi -->
                <button onclick="openProduksiModal()"
                    class="inline-flex items-center gap-2 bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-xl font-bold text-xs sm:text-sm shadow-sm transition">
                    + Produksi
                </button>
            </div>
        </div>
    </div>

    <!-- Alert Notifikasi -->
    <?php if (isset($_SESSION['success'])): ?>
        <div class="mb-6 p-4 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm flex items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2.5">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-green-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div class="font-medium"><?= $_SESSION['success']; ?></div>
            </div>
            <button onclick="this.parentElement.remove()" class="text-green-600 hover:text-green-800 text-sm font-bold">&times;</button>
        </div>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
        <div class="mb-6 p-4 bg-red-50 border border-red-200 text-red-800 rounded-xl text-sm flex items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2.5">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-red-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div class="font-medium"><?= $_SESSION['error']; ?></div>
            </div>
            <button onclick="this.parentElement.remove()" class="text-red-600 hover:text-red-800 text-sm font-bold">&times;</button>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <!-- 1. STAT CARDS: Sumber Bahan, Total Bahan Mentah Awal, Sisa Stok Mentah Gudang, Total Hasil Akhir, Biaya Karyawan, & Pengeluaran Lain -->
    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-4 mb-6">
        <!-- Card 1: Sumber Bahan Baku -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Sumber Bahan Baku</p>
                    <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                        <button type="button" onclick="openTambahSumberModal()" class="text-[11px] font-bold text-emerald-600 hover:text-emerald-800 flex items-center gap-0.5 hover:underline" title="Tambahkan sumber bahan <?= $is_arang ? '(Truk / Kontainer)' : '(Supplier)' ?> ke batch ini">
                            <span class="material-symbols-outlined text-xs">add</span> Sumber
                        </button>
                    <?php endif; ?>
                </div>
                <h3 class="text-base font-bold text-gray-900 mt-1 break-words leading-snug" title="<?= htmlspecialchars($sumber_nama) ?>">
                    <?= htmlspecialchars($sumber_nama) ?>
                </h3>
                <?php if (!empty($catatan_batch_awal)): ?>
                    <p class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200/80 rounded-lg px-2 py-0.5 mt-2 inline-flex items-center gap-1 max-w-full">
                        <span class="material-symbols-outlined text-[13px] text-amber-600 shrink-0">notes</span>
                        <span class="truncate">Catatan: <em><?= htmlspecialchars($catatan_batch_awal) ?></em></span>
                    </p>
                <?php endif; ?>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between text-xs text-gray-500 flex-wrap gap-1">
                <span>Bahan: <strong class="text-gray-800"><?= htmlspecialchars($groupInfo['nama_bahan']) ?></strong></span>
                <?php if ($is_gabungan):
                    // Tentukan teks badge yang informatif dan akurat sesuai jenis dan jumlah sumber yang digabung
                    if ($id_penampungan_group > 0 || !empty($penampungans)) {
                        $badge_label_text = 'Stok Gabungan Penampungan';
                    } elseif ($jml_kontainer > 1 && $jml_truk == 0 && $jml_supplier == 0) {
                        $badge_label_text = $jml_kontainer . ' Kontainer Gabungan';
                    } elseif ($jml_truk > 1 && $jml_kontainer == 0 && $jml_supplier == 0) {
                        $badge_label_text = $jml_truk . ' Truk Gabungan';
                    } elseif ($jml_supplier > 1 && $jml_kontainer == 0 && $jml_truk == 0) {
                        $badge_label_text = $jml_supplier . ' Supplier Gabungan';
                    } else {
                        $rincian_parts = [];
                        if ($jml_kontainer > 0) $rincian_parts[] = $jml_kontainer . ' Kontainer';
                        if ($jml_truk > 0) $rincian_parts[] = $jml_truk . ' Truk';
                        if ($jml_supplier > 0) $rincian_parts[] = $jml_supplier . ' Supplier';
                        $rincian_str = !empty($rincian_parts) ? ' (' . implode(', ', $rincian_parts) . ')' : '';
                        $badge_label_text = $total_sumber_gabungan . ' Bahan Gabungan' . $rincian_str;
                    }
                ?>
                    <button type="button" onclick="openDaftarSumberModal()" class="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-purple-100 hover:bg-purple-200 text-purple-800 border border-purple-200 transition flex items-center gap-1 cursor-pointer shadow-2xs group" title="Klik untuk melihat dan mengelola <?= htmlspecialchars($badge_label_text) ?>">
                        <span class="material-symbols-outlined text-[13px] group-hover:scale-110 transition-transform">list_alt</span>
                        <span><?= htmlspecialchars($badge_label_text) ?></span>
                    </button>
                <?php else: ?>
                    <span class="font-mono text-[11px] text-gray-400">ID #<?= $id_pembelian ?></span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Card 2: Total Bahan Mentah Awal & Harga Acuan (WAC jika gabungan) -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Bahan Mentah Awal</p>
                    <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                        <button type="button" onclick="openDaftarSumberModal()" class="text-[11px] font-bold text-blue-600 hover:text-blue-800 flex items-center gap-0.5 hover:underline cursor-pointer" title="Klik untuk melihat atau menyesuaikan rincian berat tertimbang">
                            <span class="material-symbols-outlined text-xs">tune</span> Sesuaikan
                        </button>
                    <?php endif; ?>
                </div>
                <h3 class="text-2xl font-extrabold text-gray-900 mt-1">
                    <?= number_format($total_berat_mentah_awal, 0, ',', '.') ?> <span class="text-sm font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan']) ?></span>
                </h3>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 text-xs text-gray-500 flex justify-between items-center flex-wrap gap-1">
                <span>Harga Acuan:</span>
                <?php if ($is_gabungan): ?>
                    <div class="flex items-center gap-1.5">
                        <strong class="text-gray-800">Rp <?= number_format($wac, 0, ',', '.') ?> / <?= htmlspecialchars($groupInfo['satuan']) ?></strong>
                        <span class="text-[10px] font-bold text-purple-700 bg-purple-50 px-1.5 py-0.5 rounded border border-purple-200" title="Weighted Average Cost (Biaya Rata-Rata Tertimbang)">WAC</span>
                    </div>
                <?php else: ?>
                    <strong class="text-gray-800">Rp <?= number_format((float)$harga_acuan, 0, ',', '.') ?> / <?= htmlspecialchars($groupInfo['satuan']) ?></strong>
                <?php endif; ?>
            </div>
        </div>

        <!-- Card 3: Sisa Bahan Mentah Gudang: Total Bahan Mentah Awal - Total Bahan Ditarik dari Gudang -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between" title="Sisa Gudang = Total Bahan Mentah Awal (<?= number_format($total_berat_mentah_awal, 0, ',', '.') ?>) - Ditarik ke Produksi (<?= number_format($total_pengurang_gudang, 0, ',', '.') ?>)">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Sisa Bahan Mentah Gudang</p>
                    <?php if ($metode_produksi_batch === 'belum_tertimbang'): ?>
                        <span class="px-1.5 py-0.5 rounded text-[9px] font-bold bg-amber-50 text-amber-800 border border-amber-200">
                            Belum Tertimbang
                        </span>
                    <?php endif; ?>
                </div>
                <h3 class="text-2xl font-extrabold text-amber-700 mt-1">
                    <?= number_format($sisa_mentah_gudang, 0, ',', '.') ?> <span class="text-sm font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan']) ?></span>
                </h3>
                <div class="text-[10px] text-gray-400 mt-1" title="Awal: <?= number_format($total_berat_mentah_awal, 0, ',', '.') ?> &minus; Ditarik ke Produksi: <?= number_format($total_pengurang_gudang, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>">
                    Awal &minus; Ditarik ke Produksi (<?= number_format($total_pengurang_gudang, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>)
                </div>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 text-xs text-gray-500 flex justify-between items-center">
                <span>Status Gudang:</span>
                <?php if ($metode_produksi_batch === 'belum_tertimbang'): ?>
                    <strong class="text-amber-700 font-bold" title="Status perkiraan karena metode batch belum tertimbang">
                        Perkiraan
                    </strong>
                <?php else: ?>
                    <strong class="<?= $sisa_mentah_gudang <= 0 ? 'text-red-600 font-bold' : 'text-emerald-700' ?>">
                        <?= $sisa_mentah_gudang <= 0 ? 'Habis (Siap Closing)' : 'Masih Ada Stok' ?>
                    </strong>
                <?php endif; ?>
            </div>
        </div>

        <!-- Card 4: Total Hasil Akhir (Produksi Final) -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Hasil Akhir</p>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-300">
                        Produk Jadi
                    </span>
                </div>
                <h3 class="text-2xl font-extrabold text-emerald-700 mt-1">
                    <?= number_format($total_hasil_akhir_keseluruhan, 0, ',', '.') ?> <span class="text-sm font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                </h3>
                <?php if (!empty($listHasilAkhirBatch)): ?>
                    <div class="mt-2 flex flex-wrap gap-1">
                        <?php foreach ($listHasilAkhirBatch as $hab): ?>
                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[11px] font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                <span><?= htmlspecialchars($hab['nama_produk']) ?>:</span>
                                <strong><?= number_format($hab['total_batch_kg'], 0, ',', '.') ?></strong>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 text-xs text-gray-500 flex justify-between items-center flex-wrap gap-1">
                <span>Rendemen & HPP:</span>
                <?php if ($total_berat_mentah_awal > 0 && $total_hasil_akhir_keseluruhan > 0): ?>
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <strong class="text-emerald-800 font-bold">
                            <?= round(($total_hasil_akhir_keseluruhan / $total_berat_mentah_awal) * 100, 1) ?>% Output
                        </strong>
                        <?php if ($hpp_rata_rata_batch > 0): ?>
                            <span class="text-gray-300">•</span>
                            <span class="text-gray-700 font-semibold" title="Rata-rata HPP seluruh produk terakumulasi">
                                HPP: <strong class="text-emerald-700">Rp <?= number_format($hpp_rata_rata_batch, 0, ',', '.') ?></strong>/<?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                            </span>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <span class="text-gray-400 font-medium">Akumulasi Hasil Final</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Card 5: Total Biaya Karyawan (Tenaga Kerja Batch) -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Biaya Karyawan</p>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-800 border border-blue-200">
                        Tenaga Kerja
                    </span>
                </div>
                <h3 class="text-2xl font-extrabold text-blue-900 mt-1">
                    Rp <?= number_format($total_gaji_karyawan_batch, 0, ',', '.') ?>
                </h3>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 text-xs text-gray-500 flex justify-between items-center flex-wrap gap-1">
                <span>Rincian Pekerja:</span>
                <?php
                $uniqueWorkersCount = count(array_unique(array_filter(array_column($detailKaryawanBatch, 'id_karyawan'))));
                ?>
                <button type="button" onclick="openDaftarKaryawanModal()" class="text-blue-600 hover:text-blue-800 font-bold hover:underline cursor-pointer flex items-center gap-1 text-[11px]" title="Klik untuk melihat rincian upah karyawan batch ini">
                    <strong class="text-blue-900"><?= $uniqueWorkersCount ?: count($detailKaryawanBatch) ?></strong> Orang (<?= count($detailKaryawanBatch) ?> Catatan)
                    <span class="material-symbols-outlined text-[13px]">arrow_forward</span>
                </button>
            </div>
        </div>

        <!-- Card 6: Total Pengeluaran Lain -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Pengeluaran Lain</p>
                </div>
                <h3 class="text-2xl font-extrabold text-amber-700 mt-1">
                    Rp <?= format_angka_bersih($total_biaya_pengeluaran_lain) ?>
                </h3>
            </div>
            <div class="mt-3 pt-3 border-t border-gray-100 text-xs text-gray-500 flex justify-between items-center flex-wrap gap-1">
                <span>Total Item:</span>
                <span class="text-gray-700 font-medium">
                    <strong class="text-amber-700"><?= count($listPengeluaranLain) ?></strong> Catatan Biaya
                </span>
            </div>
        </div>
    </div>

    <!-- 2. SECTION WADAH PENAMPUNG TAHAP & STOK INTERMEDIATE (WIP) -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-6 p-5">
        <div class="flex flex-col sm:flex-row justify-between sm:items-center gap-3 pb-4 border-b border-gray-100 mb-4">
            <div>
                <h3 class="font-bold text-gray-800 text-sm flex items-center gap-2">
                    <span class="material-symbols-outlined text-amber-600 text-lg">inventory_2</span>
                    Stok Bahan Hasil Proses
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">
                    Stok penampungan hasil timbang per tahap dalam satuan Kg (misal hasil Crusher ditampung sebelum disedot ke Mixer).
                </p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <div class="text-xs font-semibold text-gray-600 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-xl self-start sm:self-auto shadow-2xs">
                    Total Stok di Wadah: <strong class="text-amber-800"><?= number_format($total_stok_wip_kg, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?></strong>
                </div>
                <button type="button" onclick="openBuatWadahModal()" class="px-3 py-1.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">add</span>
                    Buat Wadah
                </button>
            </div>
        </div>

        <?php if (!empty($wadahList)): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3.5">
                <?php foreach ($wadahList as $w):
                    $stokKg = (float)$w['stok_tersedia'];
                    $hasStock = $stokKg > 0;
                ?>
                    <div class="rounded-xl border p-4 flex flex-col justify-between transition <?= $hasStock ? 'bg-amber-50/60 border-amber-200 shadow-2xs hover:border-amber-300' : 'bg-gray-50/80 border-gray-200 opacity-90' ?>">
                        <div>
                            <div class="flex items-center justify-between mb-2">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $hasStock ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-gray-200 text-gray-700' ?>">
                                    <?= htmlspecialchars($w['nama_tahap']) ?>
                                </span>
                            </div>
                            <h4 class="font-bold text-gray-900 text-sm truncate" title="<?= htmlspecialchars($w['nama_wadah']) ?>">
                                <?= htmlspecialchars($w['nama_wadah']) ?>
                            </h4>

                            <div class="my-2.5 p-2.5 bg-white rounded-lg border <?= $hasStock ? 'border-amber-200' : 'border-gray-200' ?>">
                                <span class="text-[10px] text-gray-400 block font-medium">Stok Tersedia:</span>
                                <div class="text-xl font-extrabold <?= $hasStock ? 'text-amber-900' : 'text-gray-500' ?> mt-0.5">
                                    <?= number_format($stokKg, 0, ',', '.') ?> <span class="text-xs font-bold text-gray-600"><?= htmlspecialchars($groupInfo['satuan']) ?></span>
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-1 text-[10px] text-gray-500 pt-1 border-t border-gray-100">
                                <div>Masuk: <b class="text-gray-800"><?= number_format($w['total_masuk'], 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?></b></div>
                                <div>Keluar: <b class="text-gray-800"><?= number_format($w['total_keluar'], 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?></b></div>
                            </div>
                        </div>

                        <div class="mt-3 pt-2.5 border-t border-gray-100 flex items-center justify-between gap-1.5">
                            <button type="button" onclick="viewMutasiWadah(<?= $w['id'] ?>)"
                                class="text-xs font-bold text-amber-700 hover:text-amber-900 inline-flex items-center gap-1 transition" title="Lihat Riwayat Mutasi">
                                <span class="material-symbols-outlined text-sm">history</span>
                                Mutasi
                            </button>
                            <div class="flex items-center gap-1">
                                <button type="button" onclick='openEditWadahModal(<?= json_encode($w, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                    class="px-2 py-1 bg-white hover:bg-blue-50 text-blue-700 border border-blue-200 rounded-lg text-xs font-bold inline-flex items-center gap-0.5 transition shadow-2xs" title="Edit Wadah">
                                    <span class="material-symbols-outlined text-xs">edit</span>
                                    Edit
                                </button>
                                <button type="button" onclick="confirmDeleteWadah(<?= $w['id'] ?>, '<?= htmlspecialchars(addslashes($w['nama_wadah'])) ?>', <?= (float)$w['stok_tersedia'] ?>)"
                                    class="px-2 py-1 bg-white hover:bg-red-50 text-red-700 border border-red-200 rounded-lg text-xs font-bold inline-flex items-center gap-0.5 transition shadow-2xs" title="Hapus Wadah">
                                    <span class="material-symbols-outlined text-xs">delete</span>
                                    Hapus
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="p-6 text-center bg-gray-50 rounded-xl border border-dashed border-gray-200">
                <span class="material-symbols-outlined text-gray-400 text-3xl mb-1">inventory_2</span>
                <p class="text-xs font-semibold text-gray-600">Belum ada wadah penampung stok tahap yang dibuat.</p>
                <p class="text-[11px] text-gray-400 mt-0.5 mb-3">Wadah akan otomatis dibuat saat Anda mencatat aktivitas tahap dan mencentang "Simpan ke Wadah", atau buat manual sekarang.</p>
                <button onclick="openBuatWadahModal()" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">add</span>
                    Buat Wadah Tahap
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- 2.5. SECTION HASIL PRODUKSI AKHIR (PRODUK JADI & RESIDU) -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 p-5 mb-8">
        <div class="flex flex-col sm:flex-row justify-between sm:items-center gap-3 mb-4">
            <div>
                <h3 class="font-bold text-gray-800 text-sm flex items-center gap-2">
                    <span class="material-symbols-outlined text-emerald-600 text-lg">verified</span>
                    Hasil Produksi Akhir
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">
                    Daftar produk hasil akhir (seperti produk utama dan residu/sampingan) yang telah dihasilkan dan dicatat dari batch produksi ini.
                </p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <div class="text-xs font-semibold text-gray-700 bg-gray-50 border border-gray-200 px-3 py-1.5 rounded-xl self-start sm:self-auto shadow-2xs">
                    Total Pengeluaran Batch: <strong class="text-gray-900">Rp <?= number_format($total_pengeluaran_batch, 0, ',', '.') ?></strong>
                </div>
                <div class="text-xs font-semibold text-gray-600 bg-emerald-50 border border-emerald-200 px-3 py-1.5 rounded-xl self-start sm:self-auto shadow-2xs">
                    Total Output Batch: <strong class="text-emerald-800"><?= number_format($total_hasil_akhir_keseluruhan, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></strong>
                </div>
            </div>
        </div>

        <?php if (!empty($listHasilAkhirBatch)): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3.5">
                <?php foreach ($listHasilAkhirBatch as $hab):
                    $pName = trim($hab['nama_produk']);
                    $costInfo = $costSummaryByProduk[$pName] ?? null;
                    $outputKg = (float)$hab['total_batch_kg'];
                    $rendemenProduk = ($total_berat_mentah_awal > 0) ? round(($outputKg / $total_berat_mentah_awal) * 100, 1) : 0;
                    $isResidu = (stripos($pName, 'residu') !== false);
                    $alokasiBiaya = $costInfo ? (float)$costInfo['alokasi_pengeluaran'] : 0;
                    $hppSatuan = $costInfo ? (float)$costInfo['hpp_satuan'] : 0;
                    $hppBebanPenuh = $costInfo ? (float)$costInfo['hpp_beban_penuh'] : 0;
                    $rasioOutput = $costInfo ? (float)$costInfo['rasio_output'] : 1.0;
                ?>
                    <div class="rounded-xl border p-2 flex flex-col justify-between transition <?= $isResidu ? 'bg-amber-50/50 border-amber-200 hover:border-amber-300' : 'bg-emerald-50/50 border-emerald-200 hover:border-emerald-300' ?> shadow-2xs">
                        <div>
                            <div class="flex items-center justify-between mb-2">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $isResidu ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-emerald-100 text-emerald-900 border border-emerald-300' ?>">
                                    Tahap: <?= htmlspecialchars($hab['list_tahap'] ?: ($costInfo['max_stage_name'] ?? 'Tahap Akhir')) ?>
                                </span>
                                <div class="flex items-center gap-1">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-white border border-gray-200 text-gray-600">
                                        <?= $hab['total_catatan'] ?>x Catatan
                                    </span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= ($costInfo && ($costInfo['status_hpp'] ?? '') === 'final') ? 'bg-emerald-100 text-emerald-900 border border-emerald-300' : 'bg-blue-100 text-blue-900 border border-blue-300' ?>">
                                        <?= htmlspecialchars($costInfo['status_label'] ?? 'HPP Sementara') ?>
                                    </span>
                                </div>
                            </div>
                            <h4 class="font-bold text-gray-900 text-sm truncate flex items-center gap-1.5" title="<?= htmlspecialchars($hab['nama_produk']) ?>">
                                <span class="material-symbols-outlined text-base <?= $isResidu ? 'text-amber-600' : 'text-emerald-600' ?>">
                                    <?= $isResidu ? 'recycling' : 'inventory_2' ?>
                                </span>
                                <?= htmlspecialchars($hab['nama_produk']) ?>
                            </h4>

                            <!-- Box Jumlah Output & Rendemen -->
                            <div class="my-2 p-2.5 bg-white rounded-lg border <?= $isResidu ? 'border-amber-200' : 'border-emerald-200' ?>">
                                <span class="text-[10px] text-gray-400 block font-medium">Hasil Dari Batch Ini:</span>
                                <div class="text-xl font-extrabold <?= $isResidu ? 'text-amber-900' : 'text-emerald-700' ?> mt-0.5">
                                    <?= number_format($outputKg, 0, ',', '.') ?> <span class="text-xs font-bold text-gray-600"><?= htmlspecialchars($hab['satuan']) ?></span>
                                </div>
                                <?php if ($rendemenProduk > 0): ?>
                                    <div class="mt-1 text-[11px] font-semibold <?= $isResidu ? 'text-amber-800' : 'text-emerald-700' ?>">
                                        Rendemen: <?= $rendemenProduk ?>% dari mentah
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Box Rincian Biaya & HPP Produk -->
                            <div class="mb-2.5 p-2.5 bg-white rounded-lg border <?= $isResidu ? 'border-amber-200' : 'border-emerald-200' ?> space-y-1.5 text-xs">
                                <div class="flex justify-between items-start gap-1">
                                    <div>
                                        <span class="text-[10px] text-gray-500 block font-medium"><?= $isResidu ? 'Biaya Bahan Residu:' : 'Total Beban Proses Briket:' ?></span>
                                        <span class="text-[9px] <?= $isResidu ? 'text-amber-700 font-semibold' : 'text-emerald-700 font-semibold' ?>">
                                            <?= $isResidu ? 'Di luar proses briket' : 'Beban penuh proses briket' ?>
                                        </span>
                                    </div>
                                    <div class="text-right">
                                        <strong class="font-bold text-gray-900 text-xs sm:text-sm">
                                            Rp <?= number_format($alokasiBiaya, 0, ',', '.') ?>
                                        </strong>
                                    </div>
                                </div>

                                <!-- Komponen Pembentuk HPP (Bahan + Upah + Overhead) -->
                                <div class="p-2 bg-gray-50 rounded-lg border border-gray-100 space-y-1 text-[10px] text-gray-600">
                                    <div class="flex justify-between">
                                        <span><?= $isResidu ? 'Bahan Mentah Dasar:' : 'Modal Bahan Bersih:' ?></span>
                                        <strong class="text-gray-900">Rp <?= number_format((float)($costInfo['hpp_bahan_baku_per_kg'] ?? 0), 0, ',', '.') ?>/kg</strong>
                                    </div>
                                    <div class="flex justify-between">
                                        <span>Upah Pekerja:</span>
                                        <strong class="text-gray-900"><?= $isResidu ? '<span class="text-gray-400 font-normal">Rp 0 (Bebas Upah)</span>' : 'Rp ' . number_format((float)($costInfo['hpp_upah_per_kg'] ?? 0), 0, ',', '.') . '/kg' ?></strong>
                                    </div>
                                    <div class="flex justify-between">
                                        <span>Tambahan / Overhead:</span>
                                        <strong class="text-gray-900"><?= $isResidu ? '<span class="text-gray-400 font-normal">Rp 0 (Bebas Overhead)</span>' : 'Rp ' . number_format((float)($costInfo['hpp_overhead_per_kg'] ?? 0), 0, ',', '.') . '/kg' ?></strong>
                                    </div>
                                </div>

                                <div class="pt-1.5 border-t border-gray-100 flex justify-between items-center gap-1">
                                    <span class="font-bold text-xs <?= $isResidu ? 'text-amber-900' : 'text-emerald-900' ?>">
                                        <?= $isResidu ? 'HPP Residu:' : 'HPP Bersih Briket:' ?>
                                    </span>
                                    <div class="text-right">
                                        <strong class="text-sm font-extrabold <?= $isResidu ? 'text-amber-700' : 'text-emerald-700' ?>">
                                            Rp <?= number_format($hppSatuan, 0, ',', '.') ?>
                                        </strong>
                                        <span class="text-[10px] text-gray-500 font-semibold">/ <?= htmlspecialchars($hab['satuan']) ?></span>
                                    </div>
                                </div>
                            </div>

                            <div class="space-y-1 text-[11px] text-gray-500 pt-1 border-t border-gray-100">
                                <div class="flex justify-between items-center">
                                    <span>Tgl Terakhir:</span>
                                    <b class="text-gray-800"><?= date('d/m/Y', strtotime($hab['tanggal_terakhir'])) ?></b>
                                </div>
                                <div class="flex justify-between items-center">
                                    <span>Stok Gudang Total:</span>
                                    <b class="text-gray-800"><?= number_format($hab['stok_gudang_total'], 0, ',', '.') ?> <?= htmlspecialchars($hab['satuan']) ?></b>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 pt-2.5 border-t border-gray-100 flex items-center justify-between gap-1.5">
                            <button type="button" onclick="openModalRincianProduk('<?= htmlspecialchars(addslashes($hab['nama_produk'])) ?>')"
                                class="w-full py-1.5 px-2 bg-white hover:bg-gray-50 <?= $isResidu ? 'text-amber-800 border-amber-200' : 'text-emerald-800 border-emerald-200' ?> border rounded-lg text-xs font-bold inline-flex items-center justify-center gap-1 transition shadow-2xs cursor-pointer" title="Lihat Rincian Catatan & Biaya">
                                <span class="material-symbols-outlined text-sm">list_alt</span>
                                Rincian Log Output & Biaya
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="p-6 text-center bg-gray-50 rounded-xl border border-dashed border-gray-200">
                <span class="material-symbols-outlined text-gray-400 text-3xl mb-1">inventory_2</span>
                <p class="text-xs font-semibold text-gray-600">Belum ada hasil produksi akhir yang tersimpan untuk batch ini.</p>
                <p class="text-[11px] text-gray-400 mt-0.5">
                    Hasil produksi akhir (seperti Produk Jadi maupun Residu) akan otomatis muncul saat Anda mencatat output pada tahapan produksi terkait.
                </p>
            </div>
        <?php endif; ?>
    </div>

    <!-- 3. SECTION AKTIVITAS PRODUKSI HARIAN -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-8">
        <div class="p-5 border-b border-gray-100 bg-gray-50/50 flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div>
                <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                    Aktivitas Produksi Harian (Log per Hari)
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">Daftar tahapan pengerjaan arang yang dijalankan per tanggal.</p>
            </div>
            <div class="flex items-center gap-2">
                <button onclick="openProduksiModal()" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5">
                    + Produksi Hari Ini
                </button>
            </div>
        </div>
        <?php if (!empty($aktivitasPerHari)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3.5">Hari / Tanggal Produksi</th>
                            <th class="px-5 py-3.5">Tahapan Dikerjakan</th>
                            <th class="px-5 py-3.5 text-right">Total Hasil Timbang (Output)</th>
                            <th class="px-5 py-3.5 text-center">Jumlah Karyawan</th>
                            <th class="px-5 py-3.5 text-right">Total Gaji Karyawan</th>
                            <th class="px-5 py-3.5 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $grandTotalFinalKg = 0;
                        $grandTotalGaji = 0;

                        foreach ($aktivitasPerHari as $tanggal => $listAct):
                            $tglObj = new DateTime($tanggal);
                            $tglFormatted = $tglObj->format('d M Y');
                            $namaHari = ['Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'][$tglObj->format('l')] ?? '';
                            $isToday = ($tanggal === date('Y-m-d'));
                            $isYesterday = ($tanggal === date('Y-m-d', strtotime('-1 day')));

                            $tahapListNames = [];
                            foreach ($listAct as $a) {
                                if (!in_array($a['nama_tahap'], $tahapListNames)) {
                                    $tahapListNames[] = $a['nama_tahap'];
                                }
                            }

                            // 1. Total Hasil Produksi Final Hari Ini (dari bb_produksi_harian_final)
                            $totalFinalHari = (float)($finalPerHari[$tanggal] ?? 0);
                            $grandTotalFinalKg += $totalFinalHari;

                            // 2. Karyawan yang bekerja di hari itu (dari bb_proses_karyawan)
                            $totalKaryawanHari = (int)($karyawanPerHari[$tanggal]['total_karyawan'] ?? 0);

                            // 3. Jumlah Gaji Karyawan di hari itu (dari bb_proses_karyawan)
                            $totalGajiHari = (float)($karyawanPerHari[$tanggal]['total_gaji'] ?? 0);
                            $grandTotalGaji += $totalGajiHari;
                        ?>
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-5 py-4 whitespace-nowrap">
                                    <div class="flex items-center gap-2">
                                        <div class="w-8 h-8 rounded-xl bg-blue-100 text-blue-800 flex items-center justify-center font-bold text-xs shrink-0">
                                            <?= $tglObj->format('d') ?>
                                        </div>
                                        <div>
                                            <div class="font-bold text-gray-900 text-xs sm:text-sm flex items-center gap-1.5">
                                                <span><?= $namaHari ?>, <?= $tglFormatted ?></span>
                                                <?php if ($isToday): ?>
                                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-300">
                                                        Hari Ini
                                                    </span>
                                                <?php elseif ($isYesterday): ?>
                                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-100 text-gray-700 border border-gray-300">
                                                        Kemarin
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="text-[11px] text-gray-400 font-medium"><?= count($listAct) ?> tahapan proses</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-5 py-4">
                                    <div class="flex flex-wrap gap-1">
                                        <?php if (!empty($tahapListNames)): ?>
                                            <?php foreach ($tahapListNames as $tName): ?>
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                                                    <?= htmlspecialchars($tName) ?>
                                                </span>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span class="text-[11px] text-gray-400 italic">Belum ada tahapan</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-4 text-right whitespace-nowrap">
                                    <div class="font-extrabold text-emerald-700 text-sm">
                                        <?= number_format($totalFinalHari, 0, ',', '.') ?> <span class="text-xs font-semibold text-emerald-600"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                    </div>
                                    <span class="text-[10px] text-gray-400 font-medium">Hasil Produksi Final</span>
                                </td>
                                <td class="px-5 py-4 text-center whitespace-nowrap">
                                    <?php if ($totalKaryawanHari > 0): ?>
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold bg-blue-50 text-blue-800 border border-blue-200">
                                            <span class="material-symbols-outlined text-sm text-blue-600">group</span>
                                            <?= $totalKaryawanHari ?> Orang
                                        </span>
                                    <?php else: ?>
                                        <span class="text-gray-400 text-xs italic">0 Orang</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-4 text-right whitespace-nowrap">
                                    <div class="font-extrabold text-gray-900 text-sm">
                                        Rp <?= number_format($totalGajiHari, 0, ',', '.') ?>
                                    </div>
                                </td>
                                <td class="px-5 py-4 text-center whitespace-nowrap">
                                    <a href="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>"
                                        class="inline-flex items-center gap-1.5 px-3.5 py-1.5 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-xs font-bold transition shadow-2xs">
                                        <span class="material-symbols-outlined text-sm">visibility</span>
                                        Detail
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200 font-bold text-gray-900 text-xs">
                        <tr>
                            <td colspan="2" class="px-5 py-3.5 text-right uppercase tracking-wider text-[11px] text-gray-500">
                                Total Keseluruhan:
                            </td>
                            <td class="px-5 py-3.5 text-right text-emerald-800 font-extrabold whitespace-nowrap">
                                <?= number_format($grandTotalFinalKg, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                            </td>
                            <td class="px-5 py-3.5 text-center text-gray-500 text-[11px]">
                                <?= count($aktivitasPerHari) ?> Hari
                            </td>
                            <td class="px-5 py-3.5 text-right text-gray-900 font-extrabold whitespace-nowrap">
                                Rp <?= number_format($grandTotalGaji, 0, ',', '.') ?>
                            </td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="px-6 py-12 text-center text-gray-500">
                <span class="material-symbols-outlined text-gray-300 text-4xl mb-2">calendar_month</span>
                <p class="font-medium text-sm text-gray-700">Belum ada aktivitas produksi harian yang dicatat.</p>
                <p class="text-xs text-gray-400 mt-1 mb-4">Klik tombol <strong>+ Produksi Hari Ini</strong> di atas untuk mulai mencatat proses tahap <?= htmlspecialchars($groupInfo['nama_bahan'] ?? 'produksi') ?>.</p>
                <button onclick="openProduksiModal()" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition shadow-sm inline-flex items-center gap-2">
                    + Produksi Hari Ini
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- ============================================================== -->
    <!-- 3.1. SECTION: TABEL PENYUSUTAN PRODUKSI PER PROSES            -->
    <!-- ============================================================== -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-8">
        <div class="p-5 border-b border-gray-100 bg-rose-50/40 flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-rose-100 text-rose-700 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-xl">trending_down</span>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                        Tabel Penyusutan Produksi
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-800 border border-rose-200">
                            Per Proses
                        </span>
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">
                        Rekapitulasi penyusutan bahan baku secara langsung pada tahapan proses yang memiliki timbangan input dan output.
                    </p>
                </div>
            </div>
            <?php if ($ada_susut_terverifikasi && $grand_persen_susut !== null): ?>
                <div class="text-left sm:text-right shrink-0 bg-white/70 px-3 py-1.5 rounded-xl border border-rose-100">
                    <div class="text-[10px] text-gray-500 uppercase font-semibold">Total Penyusutan Terverifikasi</div>
                    <div class="text-base font-black text-rose-700">
                        <?= number_format($total_susut_bersih_all, 0, ',', '.') ?> <span class="text-xs font-semibold text-rose-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                        <span class="text-xs font-bold text-rose-500 ml-1">(<?= number_format($grand_persen_susut, 1, ',', '.') ?>%)</span>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($listSusutProses)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-rose-200 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3.5 w-12 text-center">No</th>
                            <th class="px-5 py-3.5 text-center w-40">Tanggal Proses</th>
                            <th class="px-5 py-3.5">Nama Proses (Yang Menyebabkan Penyusutan)</th>
                            <th class="px-5 py-3.5 text-right w-36">Input</th>
                            <th class="px-5 py-3.5 text-right w-44">Total Penyusutan</th>
                            <th class="px-5 py-3.5 text-right w-36">Output</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $noSusut = 1;
                        foreach ($listSusutProses as $rowSp):
                            $nmTahap = htmlspecialchars($rowSp['nama_tahap']);
                            $tglProses = $rowSp['tanggal_proses'];
                            $tglObj = new DateTime($tglProses);
                            $namaHariIndo = ['Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'][$tglObj->format('l')] ?? '';
                            $tglFmt = $namaHariIndo . ', ' . $tglObj->format('d M Y');
                            $isToday = ($tglProses === date('Y-m-d'));

                            $inVal = (float)$rowSp['total_input'];
                            $outVal = (float)$rowSp['total_output'];
                            $susutVal = (float)$rowSp['total_susut'];
                            $pctVal = $rowSp['persen_susut'];
                            $stSusut = $rowSp['status_susut'];
                            $colorBadge = $tahapColorMap[$rowSp['nama_tahap']] ?? 'bg-indigo-50 text-indigo-700 border-indigo-200';
                        ?>
                            <tr class="hover:bg-rose-50/30 transition">
                                <td class="px-5 py-3.5 text-center font-bold text-gray-500">
                                    <?= $noSusut++ ?>
                                </td>
                                <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                    <div class="font-medium text-gray-800">
                                        <?= $tglFmt ?>
                                    </div>
                                    <?php if ($isToday): ?>
                                        <span class="px-1.5 py-0.2 rounded text-[9px] font-bold bg-blue-100 text-blue-700">Hari Ini</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <div class="flex items-center gap-2">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-bold border <?= $colorBadge ?>">
                                            <?= $nmTahap ?>
                                        </span>
                                        <?php if ((int)$rowSp['jumlah_catatan'] > 1): ?>
                                            <span class="text-[10px] text-gray-400 font-medium">
                                                (<?= (int)$rowSp['jumlah_catatan'] ?>x aktivitas)
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <?php if ($inVal > 0): ?>
                                        <div class="font-bold text-gray-800">
                                            <?= number_format($inVal, 0, ',', '.') ?> <span class="text-[11px] font-normal text-gray-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-gray-400 italic text-[11px]">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <?php if ($stSusut === 'terverifikasi'): ?>
                                        <div class="flex items-center justify-end gap-1.5">
                                            <span class="font-black <?= $susutVal > 0 ? 'text-rose-700' : ($susutVal < 0 ? 'text-emerald-700' : 'text-gray-700') ?>">
                                                <?= $susutVal < 0 ? '+' : '' ?><?= number_format($susutVal, 0, ',', '.') ?> <span class="text-[11px] font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                            </span>
                                            <?php if ($pctVal !== null): ?>
                                                <span class="px-1.5 py-0.5 rounded text-[10px] font-extrabold <?= $susutVal > 0 ? 'bg-rose-100 text-rose-700' : ($susutVal < 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-600') ?>">
                                                    <?= $susutVal > 0 ? '📉 -' . number_format($pctVal, 1, ',', '.') . '%' : ($susutVal < 0 ? '📈 +' . number_format(abs($pctVal), 1, ',', '.') . '%' : '✅ 0%') ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($stSusut === 'belum_output'): ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800 border border-amber-200">
                                            <span class="material-symbols-outlined text-xs">hourglass_empty</span>
                                            Menunggu Output
                                        </span>
                                    <?php else: ?>
                                        <span class="text-gray-400 italic text-[11px]">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <?php if ($outVal > 0): ?>
                                        <div class="font-extrabold text-emerald-700">
                                            <?= number_format($outVal, 0, ',', '.') ?> <span class="text-[11px] font-semibold text-emerald-600"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-amber-600 font-medium text-[11px] italic">Belum ditimbang</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200 font-bold text-gray-900 text-xs">
                        <tr>
                            <td colspan="3" class="px-5 py-3.5 text-right uppercase tracking-wider text-[11px] text-gray-500">
                                Total Akumulasi:
                            </td>
                            <td class="px-5 py-3.5 text-right text-gray-900 font-extrabold whitespace-nowrap">
                                <?= number_format($total_input_susut_all, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                            </td>
                            <td class="px-5 py-3.5 text-right text-rose-700 font-black whitespace-nowrap">
                                <?= number_format($total_susut_bersih_all, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                                <?php if ($grand_persen_susut !== null): ?>
                                    <span class="text-[10px] font-bold text-rose-500 ml-0.5">(<?= number_format($grand_persen_susut, 1, ',', '.') ?>%)</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-3.5 text-right text-emerald-700 font-extrabold whitespace-nowrap">
                                <?= number_format($total_output_susut_all, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="px-6 py-10 text-center text-gray-500">
                <div class="w-12 h-12 mx-auto mb-2 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center font-bold">
                    <span class="material-symbols-outlined text-2xl">trending_down</span>
                </div>
                <p class="font-semibold text-gray-700 text-sm">Belum ada data penyusutan proses produksi.</p>
                <p class="text-xs text-gray-400 mt-1">Penyusutan akan tercatat secara otomatis saat input dan output tahapan proses produksi diisi.</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- ============================================================== -->
    <!-- 3.5. SECTION: PENGELUARAN LAIN PRODUKSI (BAHAN TAMBAHAN, AIR, DLL) -->
    <!-- ============================================================== -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-8">
        <div class="p-5 border-b border-gray-100 bg-linear-to-r from-amber-50/60 to-white flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div>
                <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-amber-500 inline-block"></span>
                    Pengeluaran Lain (Bahan Tambahan, Listrik, Air, Alat, dll)
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">
                    Pencatatan pengeluaran operasional dan bahan penolong (tepung kanji, pemutih, token listrik, air, karung, dll) untuk batch produksi ini.
                </p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <button type="button" onclick="openPengeluaranLainModal()" class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5 cursor-pointer">
                    + Tambah Pengeluaran Lain
                </button>
            </div>
        </div>

        <?php if (!empty($listPengeluaranLain)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-amber-400 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3.5 w-12 text-center">No</th>
                            <th class="px-5 py-3.5 w-28 text-center">Tanggal</th>
                            <th class="px-5 py-3.5 w-36 text-center">Kategori</th>
                            <th class="px-5 py-3.5">Nama Pengeluaran</th>
                            <th class="px-5 py-3.5 text-center">Jumlah / Qty</th>
                            <th class="px-5 py-3.5 text-right">Harga Satuan</th>
                            <th class="px-5 py-3.5 text-right">Total Biaya</th>
                            <th class="px-5 py-3.5">Catatan</th>
                            <th class="px-5 py-3.5 w-24 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $noPl = 1;
                        foreach ($listPengeluaranLain as $pl):
                            $isBt = ($pl['jenis_pengeluaran'] === 'bahan_tambahan');
                        ?>
                            <tr class="hover:bg-amber-50/30 transition">
                                <td class="px-5 py-3 text-center text-gray-500 font-medium"><?= $noPl++ ?></td>
                                <td class="px-5 py-3 text-center text-gray-600 font-mono text-[11px]">
                                    <?= !empty($pl['tanggal']) ? date('d/m/Y', strtotime($pl['tanggal'])) : '-' ?>
                                </td>
                                <td class="px-5 py-3 text-center">
                                    <?php if ($isBt): ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
                                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                            Bahan Tambahan
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200">
                                            <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span>
                                            <?= htmlspecialchars($pl['kategori']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3 font-semibold text-gray-900">
                                    <div><?= htmlspecialchars($pl['nama_pengeluaran']) ?></div>
                                    <?php if (!empty($pl['tahap_produksi'])): ?>
                                        <span class="inline-flex items-center gap-1 text-[10px] text-amber-800 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-md font-semibold mt-0.5">
                                            <span class="material-symbols-outlined text-[12px] text-amber-600">precision_manufacturing</span>
                                            <?= !empty($pl['id_proses_detail']) ? 'Otomatis: ' : '' ?>Tahap <?= htmlspecialchars($pl['tahap_produksi']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3 text-center font-bold text-gray-800">
                                    <?php if ($isBt): ?>
                                        <span class="px-2 py-0.5 bg-gray-100 rounded text-gray-800 font-mono">
                                            <?= format_angka_bersih($pl['jumlah']) ?> <?= htmlspecialchars($pl['satuan']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-gray-400 font-mono">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3 text-right font-mono text-gray-600">
                                    <?php if ($isBt): ?>
                                        Rp <?= format_angka_bersih($pl['harga_satuan']) ?>
                                    <?php else: ?>
                                        <span class="text-gray-400 font-mono">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3 text-right font-mono font-extrabold text-amber-700">
                                    Rp <?= format_angka_bersih($pl['total_biaya']) ?>
                                </td>
                                <td class="px-5 py-3 text-gray-500 text-[11px] max-w-xs truncate" title="<?= htmlspecialchars($pl['catatan'] ?? '') ?>">
                                    <?= !empty($pl['catatan']) ? htmlspecialchars($pl['catatan']) : '<span class="text-gray-300">-</span>' ?>
                                </td>
                                <td class="px-5 py-3 text-center">
                                    <div class="flex justify-center items-center gap-1.5">
                                        <!-- Tombol Edit -->
                                        <button type="button"
                                            onclick='openEditPengeluaranLainModal(<?= json_encode($pl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                            class="inline-flex items-center p-1.5 bg-amber-50 text-amber-600 hover:bg-amber-100 rounded-lg transition cursor-pointer"
                                            title="Edit Pengeluaran">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                                            </svg>
                                        </button>

                                        <!-- Tombol Hapus -->
                                        <button type="button"
                                            onclick="confirmHapusPengeluaranLain(<?= $pl['id'] ?>, '<?= htmlspecialchars(addslashes($pl['nama_pengeluaran'])) ?>')"
                                            class="inline-flex items-center p-1.5 bg-red-50 text-red-600 hover:bg-red-100 rounded-lg transition cursor-pointer"
                                            title="Hapus Pengeluaran">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200 font-bold text-gray-900 text-xs">
                        <tr>
                            <td colspan="6" class="px-5 py-3.5 text-right uppercase tracking-wider text-[11px] text-gray-500">
                                Total Biaya Pengeluaran Lain:
                            </td>
                            <td class="px-5 py-3.5 text-right text-amber-800 font-extrabold font-mono whitespace-nowrap text-sm">
                                Rp <?= format_angka_bersih($total_biaya_pengeluaran_lain) ?>
                            </td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="px-6 py-10 text-center text-gray-500">
                <div class="w-12 h-12 mx-auto mb-2 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center font-bold">
                    <span class="material-symbols-outlined text-2xl">receipt_long</span>
                </div>
                <p class="font-semibold text-gray-700 text-sm">Belum ada catatan pengeluaran lain untuk batch ini.</p>
                <p class="text-xs text-gray-400 mt-1 mb-4">Catat pemakaian bahan tambahan (tepung kanji, pemutih) atau biaya operasional lain (listrik, air, alat).</p>
                <button type="button" onclick="openPengeluaranLainModal()" class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5 cursor-pointer">
                    + Tambah Pengeluaran Lain
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- 4. BOTTOM ACTION: Akhir Produksi & Revaluasi HPP Bersih saat Gudang Habis -->
    <div class="p-5 bg-amber-50/70 border border-amber-200 rounded-2xl flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
        <div>
            <h4 class="font-bold text-amber-900 text-sm flex items-center gap-1.5">
                <span class="material-symbols-outlined text-base text-amber-700">lock</span>
                Akhir Produksi & Hitung HPP Bersih (Gudang Habis)
            </h4>
            <p class="text-xs text-amber-700 mt-0.5">
                Jika seluruh bahan mentah dari batch ini sudah selesai diolah di gudang, kunci batch dan hitung HPP Bersih Produk Utama secara akurat. Seluruh sisa bahan gudang otomatis diserap jadi penyusutan (stok gudang 0 Kg).
            </p>
        </div>
        <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
            <button onclick="openClosingModal('<?= htmlspecialchars(addslashes($kode_produksi_batch)) ?>', <?= $id_pembelian ?>, '<?= htmlspecialchars(addslashes($groupInfo['nama_bahan'])) ?>', <?= $total_output_keseluruhan ?>)"
                class="px-5 py-2.5 bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs rounded-xl transition shadow-2xs shrink-0 inline-flex items-center gap-1.5 cursor-pointer">
                <span class="material-symbols-outlined text-base">task_alt</span>
                Akhir Produksi (Hitung HPP Bersih)
            </button>
        <?php else: ?>
            <span class="px-4 py-2 bg-emerald-100 text-emerald-800 border border-emerald-300 font-bold text-xs rounded-xl inline-flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm text-emerald-600">check_circle</span>
                Batch Ini Sudah Selesai (Closed)
            </span>
        <?php endif; ?>
    </div>
</main>

<!-- Modal Edit Catatan Batch -->
<div id="modalEditCatatanBatch" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-gray-50/70">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-amber-600">notes</span>
                <h3 class="text-base font-bold text-gray-800">Catatan Batch Produksi</h3>
            </div>
            <button onclick="closeModalEditCatatanBatch()" class="text-gray-400 hover:text-gray-600 p-1 rounded-lg hover:bg-gray-100 transition">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>
        <form method="POST" action="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>" class="p-5">
            <input type="hidden" name="action" value="edit_catatan_batch">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <div class="mb-4">
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1.5">Tulis Catatan / Keterangan Batch:</label>
                <textarea name="catatan_batch" rows="3" class="w-full border border-gray-300 rounded-xl px-3.5 py-2.5 text-xs text-gray-800 focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Contoh: Produksi pertama pesanan PT XYZ..."><?= htmlspecialchars($catatan_batch_awal) ?></textarea>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeModalEditCatatanBatch()" class="px-4 py-2 bg-gray-100 text-gray-700 rounded-xl text-xs font-semibold hover:bg-gray-200 transition">Batal</button>
                <button type="submit" class="px-5 py-2 bg-blue-600 text-white rounded-xl text-xs font-bold hover:bg-blue-700 transition shadow-sm">Simpan Catatan</button>
            </div>
        </form>
    </div>
</div>
<script>
    function openModalEditCatatanBatch() {
        const m = document.getElementById('modalEditCatatanBatch');
        if (m) m.classList.remove('hidden');
    }

    function closeModalEditCatatanBatch() {
        const m = document.getElementById('modalEditCatatanBatch');
        if (m) m.classList.add('hidden');
    }
</script>

<!-- Reusable Template Output Row untuk Modal Tambah Produksi -->
<template id="tpl_output_row">
    <div class="output-item-row p-3 bg-white border border-emerald-200 rounded-xl space-y-2.5 shadow-2xs relative">
        <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
            <span class="text-[11px] font-bold text-emerald-900 flex items-center gap-1.5 output-index-label">
                <span class="output-index-badge w-4 h-4 rounded-full bg-emerald-600 text-white text-[10px] flex items-center justify-center font-bold">1</span>
                <span class="output-title-text">Output #1</span>
            </span>
            <button type="button" class="btn-hapus-output text-gray-400 hover:text-rose-600 p-1 rounded-lg hover:bg-rose-50 transition cursor-pointer" title="Hapus Output Ini">
                <span class="material-symbols-outlined text-base">delete</span>
            </button>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <div>
                <label class="block text-[10px] font-bold text-gray-700 mb-1">Berat Hasil (<span class="text-emerald-700 font-bold"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>) <span class="text-red-500">*</span></label>
                <div class="relative">
                    <input type="text" name="output_berat[]" placeholder="0"
                        class="format-number output-berat-input w-full px-3 py-1.5 pr-10 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-950 focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                    <span class="absolute right-2.5 top-1.5 text-[11px] font-bold text-emerald-600"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                </div>
            </div>
            <div>
                <label class="block text-[10px] font-bold text-gray-700 mb-1">Simpan Ke Wadah / Produk Jadi <span class="text-red-500">*</span></label>
                <select name="output_tujuan[]" class="output-tujuan-select w-full px-2.5 py-1.5 border border-emerald-300 rounded-lg text-xs font-semibold bg-white text-gray-800 focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                    <option value="0">❌ Tidak Masuk Wadah / Produk</option>
                    <?php if (!empty($produkHasilAkhirList)): ?>
                        <optgroup label="🏆 Produk Hasil Akhir (Stok Jadi)">
                            <?php foreach ($produkHasilAkhirList as $prod): ?>
                                <option value="produk_<?= $prod['id'] ?>">
                                    <?= htmlspecialchars($prod['nama_produk']) ?> (Stok: <?= number_format((float)$prod['jumlah'], 0, ',', '.') ?> <?= htmlspecialchars($prod['satuan']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($wadahList)): ?>
                        <optgroup label="📦 Wadah Hasil Proses (WIP)">
                            <?php foreach ($wadahList as $w): ?>
                                <option value="wadah_<?= $w['id'] ?>" data-tahap="<?= htmlspecialchars($w['nama_tahap']) ?>">
                                    Wadah <?= htmlspecialchars($w['nama_tahap']) ?> (<?= htmlspecialchars($w['nama_wadah']) ?>) — Sisa: <?= number_format($w['stok_tersedia'], 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                                </option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
            </div>
        </div>
        <div>
            <input type="text" name="output_keterangan[]" placeholder="Keterangan output (opsional, misal: Residu / Debu / Abu / Hasil Bersih)..."
                class="output-keterangan-input w-full px-2.5 py-1 border border-gray-200 rounded-lg text-[11px] bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-emerald-500">
        </div>
    </div>
</template>

<!-- ========================================================== -->
<!-- MODAL + PRODUKSI (CATAT AKTIVITAS HARIAN - 2 KOLOM)        -->
<!-- ========================================================== -->
<div id="modalProduksiHarian" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-2 sm:p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-5xl overflow-hidden border border-gray-100 my-2 sm:my-4 flex flex-col max-h-[96vh]">
        <!-- Header Modal -->
        <div class="p-4 sm:p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50/90 shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-600 text-white flex items-center justify-center shadow-2xs">
                    <span class="material-symbols-outlined text-xl">factory</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-blue-950 flex items-center gap-2">
                        + Catat Aktivitas Produksi
                    </h3>
                    <p class="text-xs text-blue-700"><?= $sumber_nama ?></p>
                </div>
            </div>
            <button type="button" onclick="closeProduksiModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1.5 hover:bg-blue-100/60 transition cursor-pointer">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="proses-batch.php" method="POST" id="formProduksiHarian" onsubmit="return validateProduksiForm(event, this)" class="p-4 sm:p-6 overflow-y-auto flex-1 flex flex-col justify-between">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="metode_produksi" value="<?= htmlspecialchars($metode_produksi_batch) ?>">
            <input type="hidden" name="jenis_pekerjaan" value="harian">
            <input type="hidden" name="redirect_to" value="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 mb-5 items-start">
                <!-- ============================================== -->
                <!-- KOLOM 1: IDENTITAS & SUMBER BAHAN (INPUT)     -->
                <!-- ============================================== -->
                <div class="space-y-4 bg-gray-50/70 p-4.5 rounded-2xl border border-gray-200">
                    <div class="flex items-center gap-2 pb-2.5 border-b border-gray-200">
                        <div class="w-6 h-6 rounded-lg bg-blue-600 text-white flex items-center justify-center font-bold text-xs shrink-0">1</div>
                        <div>
                            <h4 class="text-xs font-bold text-blue-950 uppercase tracking-wider">Identitas & Bahan Masuk</h4>
                            <p class="text-[11px] text-gray-500">Tahap pengerjaan dan sumber bahan mentah</p>
                        </div>
                    </div>

                    <!-- 1. Tanggal Produksi -->
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                            Tanggal Pengerjaan <span class="text-red-500">*</span>
                        </label>
                        <input type="date" name="tanggal_proses" id="mp_tanggal_proses" value="<?= date('Y-m-d') ?>" required
                            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-xs sm:text-sm font-semibold focus:ring-2 focus:ring-blue-500 focus:outline-none transition bg-white">
                    </div>

                    <!-- 2. Tahap Proses -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                                Tahap Proses <span class="text-red-500">*</span>
                            </label>
                            <button type="button" onclick="openKelolaTahapModal()" class="text-blue-600 hover:text-blue-800 text-[11px] font-bold inline-flex items-center gap-1 hover:underline cursor-pointer">
                                <span class="material-symbols-outlined text-sm">edit_note</span>
                                Kelola Tahap
                            </button>
                        </div>
                        <select name="nama_tahap" id="mp_nama_tahap" required onchange="handleSelectTahap(this)"
                            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-xs sm:text-sm font-bold text-gray-900 bg-white focus:ring-2 focus:ring-blue-500 focus:outline-none transition">
                            <option value="">-- Pilih Tahap Proses --</option>
                            <?php foreach ($tahapList as $tp): ?>
                                <option value="<?= htmlspecialchars($tp['nama_proses']) ?>"><?= htmlspecialchars($tp['nama_proses']) ?></option>
                            <?php endforeach; ?>
                            <option value="__tambah_baru__" class="font-bold text-blue-600 bg-blue-50">+ Tambah Tahap Baru...</option>
                        </select>
                        <!-- Quick Stage Chips -->
                        <div class="flex flex-wrap gap-1 mt-2" id="mp_stage_chips_container">
                            <?php if (empty($tahapBahanPreset)): ?>
                                <p class="text-[11px] text-gray-400 italic">Belum ada tahapan. <button type="button" onclick="openKelolaTahapModal()" class="text-blue-600 underline font-semibold">+ Tambah Tahap</button></p>
                            <?php else: ?>
                                <?php foreach ($tahapBahanPreset as $tp): ?>
                                    <button type="button" onclick="setTahapProduksi('<?= htmlspecialchars(addslashes($tp['nama'])) ?>')"
                                        class="px-2 py-0.5 text-[11px] font-semibold rounded-lg border transition <?= $tp['color'] ?> hover:opacity-80">
                                        <?= htmlspecialchars($tp['nama']) ?>
                                    </button>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <!-- Notifikasi Otomatis Ketersediaan Bahan Tambahan & Peringatan Stok Kurang -->
                        <div id="mp_notif_bahan_tambahan" class="mt-2.5 hidden"></div>
                    </div>

                    <!-- 3. SUMBER BAHAN (INPUT) CARD -->
                    <div class="p-3.5 bg-white border border-gray-200 rounded-xl space-y-3">
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                            Sumber Bahan Masuk (Input) <span class="text-red-500">*</span>
                        </label>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label class="flex items-center gap-2 p-2 rounded-lg border cursor-pointer transition bg-gray-50/80 hover:bg-gray-100" id="label_sumber_mentah">
                                <input type="radio" name="sumber_bahan" value="mentah" checked onchange="toggleSumberBahan(this.value)" class="text-blue-600">
                                <span class="text-[11px] font-semibold text-gray-800">1. Gudang Mentah</span>
                            </label>
                            <label class="flex items-center gap-2 p-2 rounded-lg border cursor-pointer transition bg-gray-50/80 hover:bg-gray-100" id="label_sumber_wadah">
                                <input type="radio" name="sumber_bahan" value="wadah" onchange="toggleSumberBahan(this.value)" class="text-blue-600">
                                <span class="text-[11px] font-semibold text-gray-800">2. Dari Wadah WIP</span>
                            </label>
                        </div>

                        <!-- Dropdown Wadah Asal -->
                        <div id="box_wadah_asal" class="hidden pt-1 space-y-1.5">
                            <label class="block text-[11px] font-bold text-amber-900">
                                Pilih Wadah Sumber Bahan: <span class="text-red-500">*</span>
                            </label>
                            <select name="id_wadah_asal" id="mp_id_wadah_asal" onchange="handlePilihWadahAsal(this)"
                                class="w-full px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white font-medium focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <?php if (empty($wadahList)): ?>
                                    <option value="0">-- Belum ada wadah penampung tahap dibuat --</option>
                                <?php else: ?>
                                    <option value="0">-- Pilih Wadah Sumber Bahan (WIP) --</option>
                                    <?php foreach ($wadahList as $w):
                                        $stk = (float)$w['stok_tersedia'];
                                    ?>
                                        <option value="<?= $w['id'] ?>" data-stok="<?= $stk ?>" data-tahap="<?= htmlspecialchars($w['nama_tahap']) ?>" data-nama="<?= htmlspecialchars($w['nama_wadah']) ?>">
                                            Wadah <?= htmlspecialchars($w['nama_tahap']) ?> (<?= htmlspecialchars($w['nama_wadah']) ?>) — Sisa: <?= number_format($stk, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?><?= $stk <= 0 ? ' [Kosong: 0 Kg]' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <div id="mp_info_stok_tersedia" class="text-[11px] p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 hidden leading-relaxed"></div>
                        </div>

                        <!-- Input Berat Masuk -->
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-[11px] font-bold text-gray-700">
                                    Berat Bahan Masuk (<span class="font-bold text-blue-700"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>)
                                </label>
                                <span class="text-[10px] text-gray-400 font-semibold">Timbangan Masuk</span>
                            </div>
                            <div class="relative">
                                <input type="text" name="berat_masuk" id="mp_berat_masuk" placeholder="0 (Opsional - Diisi jika ditimbang)"
                                    class="format-number w-full px-3.5 py-2.5 pr-12 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 focus:outline-none">
                                <span class="absolute right-3.5 top-2.5 text-xs font-bold text-gray-400"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ============================================== -->
                <!-- KOLOM 2: HASIL OUTPUT & WADAH TUJUAN (WIP)     -->
                <!-- ============================================== -->
                <div class="space-y-4 bg-emerald-50/50 p-4.5 rounded-2xl border border-emerald-200 flex flex-col justify-between">
                    <div class="space-y-3.5">
                        <div class="flex items-center gap-2 pb-2.5 border-b border-emerald-200">
                            <div class="w-6 h-6 rounded-lg bg-emerald-600 text-white flex items-center justify-center font-bold text-xs shrink-0">2</div>
                            <div>
                                <h4 class="text-xs font-bold text-emerald-950 uppercase tracking-wider">Hasil Timbang & Wadah</h4>
                                <p class="text-[11px] text-emerald-700">Pencatatan output jadi dan simpan ke WIP</p>
                            </div>
                        </div>

                        <!-- Kartu Hasil Timbang Multi-Output -->
                        <div class="p-3.5 bg-white border border-emerald-200 rounded-xl space-y-3">
                            <div class="flex items-center justify-between">
                                <label class="block text-[11px] font-bold text-emerald-950 uppercase tracking-wider">
                                    Hasil Timbang Jadi (Bisa > 1 Output)
                                </label>
                                <button type="button" onclick="tambahBarisOutput('mp')"
                                    class="inline-flex items-center gap-1 px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] rounded-lg shadow-2xs transition cursor-pointer">
                                    <span class="material-symbols-outlined text-sm">add_circle</span>
                                    Tambah Output
                                </button>
                            </div>

                            <!-- Container Baris Output MP -->
                            <div id="container_output_mp" class="space-y-2.5"></div>

                            <!-- Total Output Live Info -->
                            <div class="p-2.5 bg-emerald-50 border border-emerald-200 rounded-xl flex items-center justify-between text-xs">
                                <span class="font-bold text-emerald-900">Total Output Timbang:</span>
                                <span id="mp_total_output_badge" class="font-black text-sm text-emerald-950">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                <input type="hidden" name="berat_keluar" id="mp_berat_keluar" value="0">
                            </div>

                            <!-- Indikator Live Susut Realtime -->
                            <div id="mp_box_susut" class="hidden mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs">
                                <div class="flex items-center gap-1.5 min-w-0">
                                    <span class="material-symbols-outlined text-base shrink-0" id="mp_susut_icon">trending_down</span>
                                    <div>
                                        <span id="mp_susut_label" class="font-bold block">Susut Tahap Ini:</span>
                                        <span id="mp_susut_subtext" class="text-[10px] text-gray-500 block leading-tight">Selisih bahan masuk vs total hasil output</span>
                                    </div>
                                </div>
                                <div class="text-right shrink-0">
                                    <div class="font-extrabold text-sm" id="mp_susut_val">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></div>
                                    <div class="text-[10px] font-bold" id="mp_susut_pct">(0%)</div>
                                </div>
                            </div>
                        </div>

                        <!-- Catatan -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan Operasional (Opsional)</label>
                            <textarea name="catatan" rows="2" placeholder="Keterangan mesin, operator, kondisi fisik..."
                                class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:outline-none bg-white"></textarea>
                        </div>

                        <!-- 4b. Penugasan Karyawan pada Tahap Ini (Opsi B) -->
                        <div class="p-3 bg-white border border-gray-200 rounded-xl space-y-2">
                            <div class="flex items-center justify-between">
                                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-base text-blue-600">groups</span>
                                    Pekerja pada Tahap Ini (Opsional)
                                </label>
                                <button type="button" onclick="toggleSelectAllKaryawanTahap('mp')" class="text-[11px] font-bold text-blue-600 hover:text-blue-800 hover:underline cursor-pointer">
                                    Pilih Semua
                                </button>
                            </div>
                            <p class="text-[10px] text-gray-500 leading-tight">
                                Pekerja yang dicentang akan dikhususkan pada tahap ini, sehingga upah mereka hanya dibebankan ke produk yang melalui tahap ini.
                            </p>
                            <div class="max-h-36 overflow-y-auto space-y-1 p-2 bg-gray-50/70 rounded-lg border border-gray-200">
                                <?php if (empty($allKaryawanMaster)): ?>
                                    <p class="text-[11px] text-gray-400 italic">Belum ada master data karyawan aktif.</p>
                                <?php else: ?>
                                    <?php foreach ($allKaryawanMaster as $km): ?>
                                        <label class="flex items-center justify-between p-1.5 rounded hover:bg-white cursor-pointer text-xs">
                                            <span class="flex items-center gap-2">
                                                <input type="checkbox" name="karyawan_tahap_ids[]" value="<?= $km['id'] ?>" class="chk-karyawan-tahap-mp rounded text-blue-600 focus:ring-blue-500">
                                                <span class="font-medium text-gray-800"><?= htmlspecialchars($km['nama']) ?></span>
                                            </span>
                                            <span class="text-[10px] text-gray-500 uppercase font-semibold">
                                                <?= htmlspecialchars($km['basic'] ?? 'Harian') ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Live Summary Mini Box -->
                    <div class="p-3 bg-white border border-gray-200 rounded-xl text-xs space-y-1.5 shadow-2xs">
                        <div class="flex justify-between text-gray-600">
                            <span>Bahan Utama Masuk:</span>
                            <span id="summary_bahan_masuk" class="font-bold text-gray-800">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                        </div>
                        <div class="flex justify-between text-emerald-800 border-t border-gray-200 pt-1">
                            <span>Hasil Timbang (Output):</span>
                            <span id="summary_berat_keluar" class="font-bold text-emerald-900">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                        </div>
                        <div id="summary_row_susut" class="hidden flex justify-between border-t border-dashed border-gray-200 pt-1 text-rose-700">
                            <span class="font-bold flex items-center gap-1">
                                <span class="material-symbols-outlined text-sm" id="summary_susut_icon">trending_down</span>
                                <span id="summary_susut_title">Susut (Penyusutan):</span>
                            </span>
                            <span id="summary_susut_val" class="font-black text-right">0 Kg (0%)</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer Buttons -->
            <div class="flex items-center justify-end gap-3 pt-4 border-t border-gray-100 shrink-0">
                <button type="button" onclick="closeProduksiModal()"
                    class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-sm transition cursor-pointer">
                    <span class="material-symbols-outlined text-base">save</span>
                    Simpan Produksi
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL MANAJEMEN TAHAPAN PROSES & RESEP BAHAN TAMBAHAN       -->
<!-- ========================================================== -->
<div id="modalKelolaTahap" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-3 sm:p-5 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-4xl overflow-hidden border border-gray-100 flex flex-col max-h-[92vh]">
        <div class="p-4 sm:p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50/90 shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-600 text-white flex items-center justify-center shadow-2xs">
                    <span class="material-symbols-outlined text-xl">tune</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-blue-950 flex items-center gap-2">
                        Manajemen Tahap & Standar Bahan Tambahan
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-blue-200 text-blue-800 uppercase">
                            <?= htmlspecialchars($groupInfo['nama_bahan'] ?? 'Bahan') ?>
                        </span>
                    </h3>
                    <p class="text-xs text-blue-700">Tahapan proses dan standar bahan tambahan ini otomatis aktif di seluruh batch produksi bahan ini.</p>
                </div>
            </div>
            <button type="button" onclick="closeKelolaTahapModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1.5 hover:bg-blue-100/60 transition">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <div class="p-4 sm:p-6 overflow-y-auto space-y-5">
            <div id="alert_kelola_tahap" class="hidden p-3.5 rounded-xl text-xs font-semibold"></div>

            <!-- Form Tambah Baru -->
            <form id="formTambahTahap" onsubmit="handleTambahTahap(event)" class="p-3.5 bg-gray-50 rounded-xl border border-gray-200">
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
                    + Tambah Tahap Pengerjaan Baru
                </label>
                <div class="flex gap-2">
                    <input type="text" id="input_nama_tahap_baru" placeholder="Contoh: Ayak, Crusher, Mixer, Cetak, Oven, Packing..." required
                        class="flex-1 px-3.5 py-2 border border-gray-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500 focus:outline-none bg-white">
                    <button type="submit" id="btnSubmitTahapBaru"
                        class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs rounded-xl transition inline-flex items-center gap-1 shadow-2xs">
                        <span class="material-symbols-outlined text-base">add</span>
                        Tambah Tahap
                    </button>
                </div>
            </form>

            <!-- List Tahap Existing dengan Manajemen Resep Bahan Tambahan -->
            <div>
                <div class="flex items-center justify-between mb-2">
                    <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                        Daftar Tahapan & Standar Bahan Tambahan
                    </label>
                    <span class="text-[11px] text-gray-500 font-medium">Klik <strong>🧪 Atur Bahan</strong> pada tahap untuk menentukan standar takaran otomatis</span>
                </div>
                <div id="listTahapContainer" class="space-y-3">
                    <!-- Populated via JS -->
                </div>
            </div>
        </div>

        <div class="p-4 border-t border-gray-100 bg-gray-50 flex justify-end shrink-0">
            <button type="button" onclick="closeKelolaTahapModal()"
                class="px-5 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 font-bold text-xs rounded-xl transition">
                Selesai / Tutup
            </button>
        </div>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL INPUT KARYAWAN (PLACEHOLDER)                         -->
<!-- ========================================================== -->
<div id="modalInputKaryawan" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden border border-gray-100">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-indigo-50">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">badge</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-indigo-950">Input Karyawan / Pekerja</h3>
                    <p class="text-xs text-indigo-700">Penugasan tenaga kerja tahap produksi</p>
                </div>
            </div>
            <button type="button" onclick="closeInputKaryawanModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-indigo-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>
        <div class="p-6 text-center space-y-4">
            <div class="w-14 h-14 mx-auto rounded-full bg-indigo-100 text-indigo-600 flex items-center justify-center">
                <span class="material-symbols-outlined text-3xl">engineering</span>
            </div>
            <div>
                <h4 class="text-sm font-bold text-gray-800">Formulir Karyawan Siap Dikonfigurasi</h4>
                <p class="text-xs text-gray-500 mt-1">
                    Fitur penugasan karyawan per proses akan segera dihubungkan dengan master data karyawan dan sistem upah borongan.
                </p>
            </div>
            <div class="p-3 bg-gray-50 rounded-xl text-xs text-gray-600 border border-gray-200 text-left">
                💡 <em>Catatan: Anda dapat melanjutkan pencatatan aktivitas produksi tanpa mengisi data karyawan sekarang.</em>
            </div>
            <div class="pt-2">
                <button type="button" onclick="closeInputKaryawanModal()"
                    class="w-full px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-xl transition">
                    Mengerti & Tutup
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL BUAT WADAH PENAMPUNG TAHAP (MANUAL)                   -->
<!-- ========================================================== -->
<div id="modalBuatWadah" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-amber-50">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">inventory_2</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-amber-900">Buat Wadah Penampung Tahap</h3>
                    <p class="text-xs text-amber-700">Untuk menampung stok hasil tahap dalam satuan Kg</p>
                </div>
            </div>
            <button onclick="closeBuatWadahModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-amber-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form id="formBuatWadah" class="p-6 space-y-4">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">

            <div id="bw_alert" class="hidden p-3 rounded-xl text-xs font-semibold"></div>

            <!-- Input Nama Tahap -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Nama Tahap <span class="text-red-500">*</span>
                </label>
                <input type="text" name="nama_tahap" id="bw_nama_tahap" required
                    placeholder="Contoh: Ayak, Crusher, Mixer, Blending, Cetak, Oven, Packing..."
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition font-semibold text-gray-800">

                <p class="text-[11px] text-gray-400 mt-1">Pilih tahapan proses <?= htmlspecialchars($groupInfo['nama_bahan'] ?? '') ?> di bawah atau ketik nama tahap:</p>
                <div class="flex flex-wrap gap-1.5 mt-2" id="bw_stage_chips_container">
                    <?php if (empty($tahapBahanPreset)): ?>
                        <p class="text-[11px] text-gray-400 italic">Belum ada tahapan. <button type="button" onclick="openKelolaTahapModal()" class="text-blue-600 underline font-semibold">+ Tambah Tahap</button></p>
                    <?php else: ?>
                        <?php foreach ($tahapBahanPreset as $tp): ?>
                            <button type="button" onclick="setWadahTahap('<?= htmlspecialchars(addslashes($tp['nama'])) ?>')"
                                class="px-2.5 py-1 text-xs font-semibold rounded-lg border transition <?= $tp['color'] ?> hover:opacity-80">
                                <?= htmlspecialchars($tp['nama']) ?>
                            </button>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Nama Wadah -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Nama / Label Wadah
                </label>
                <input type="text" name="nama_wadah" id="bw_nama_wadah"
                    placeholder="Misal: Wadah Crusher (Opsional)"
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
                <input type="hidden" name="berat_per_karung" id="bw_berat_per_karung" value="1">
            </div>

            <!-- Stok Awal (Opsional) -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Stok Awal (<span class="text-amber-700"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>) - Opsional
                </label>
                <div class="relative">
                    <input type="text" name="stok_awal" id="bw_stok_awal" value="0" placeholder="0"
                        class="format-number w-full px-3.5 py-2.5 pr-12 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 focus:ring-2 focus:ring-amber-500 focus:outline-none transition">
                    <span class="absolute right-3.5 top-2.5 text-xs font-bold text-gray-400"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                </div>
                <p class="text-[11px] text-gray-400 mt-1">Isi jika wadah ini sudah memiliki persediaan stok awal (Kg).</p>
            </div>

            <!-- Catatan -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan (Opsional)</label>
                <textarea name="catatan" id="bw_catatan" rows="2" placeholder="Catatan wadah atau penempatan..."
                    class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-amber-500 focus:outline-none transition"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100">
                <button type="button" onclick="closeBuatWadahModal()"
                    class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit" id="btnSubmitWadah"
                    class="inline-flex items-center gap-1.5 px-5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-xs shadow-sm transition">
                    <span class="material-symbols-outlined text-base">save</span>
                    Simpan Wadah
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL EDIT WADAH PENAMPUNG TAHAP                           -->
<!-- ========================================================== -->
<div id="modalEditWadah" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">edit</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-blue-900">Edit Wadah Penampung Tahap</h3>
                    <p class="text-xs text-blue-700" id="ew_subtitle">Perbarui nama, tahap, atau sesuaikan stok wadah</p>
                </div>
            </div>
            <button onclick="closeEditWadahModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-blue-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form id="formEditWadah" class="p-6 space-y-4">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id_wadah" id="ew_id_wadah">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">

            <div id="ew_alert" class="hidden p-3 rounded-xl text-xs font-semibold"></div>

            <!-- Nama Tahap -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Nama Tahap <span class="text-red-500">*</span>
                </label>
                <input type="text" name="nama_tahap" id="ew_nama_tahap" required
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:outline-none transition font-semibold text-gray-800">

                <div class="flex flex-wrap gap-1.5 mt-2" id="ew_stage_chips_container">
                    <?php foreach ($tahapBahanPreset as $tp): ?>
                        <button type="button" onclick="setEditWadahTahap('<?= htmlspecialchars(addslashes($tp['nama'])) ?>')"
                            class="px-2.5 py-1 text-xs font-semibold rounded-lg border transition <?= $tp['color'] ?> hover:opacity-80">
                            <?= htmlspecialchars($tp['nama']) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Nama / Label Wadah -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Nama / Label Wadah <span class="text-red-500">*</span>
                </label>
                <input type="text" name="nama_wadah" id="ew_nama_wadah" required
                    placeholder="Misal: Wadah Crusher..."
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 focus:outline-none transition">
            </div>

            <!-- Stok Tersedia Saat Ini (Penyesuaian Stok) -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Stok Tersedia Saat Ini (<span class="text-blue-700"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>)
                </label>
                <div class="relative">
                    <input type="text" name="stok_tersedia" id="ew_stok_tersedia" required
                        class="format-number w-full px-3.5 py-2.5 pr-12 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 focus:outline-none transition">
                    <span class="absolute right-3.5 top-2.5 text-xs font-bold text-gray-400"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                </div>
                <p class="text-[11px] text-gray-500 mt-1">Mengubah angka stok ini akan otomatis dicatat sebagai mutasi penyesuaian stok.</p>
            </div>

            <!-- Catatan -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan (Opsional)</label>
                <textarea name="catatan" id="ew_catatan" rows="2" placeholder="Catatan wadah atau penempatan..."
                    class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:outline-none transition"></textarea>
            </div>

            <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100">
                <button type="button" onclick="closeEditWadahModal()"
                    class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit" id="btnSubmitEditWadah"
                    class="inline-flex items-center gap-1.5 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-sm transition">
                    <span class="material-symbols-outlined text-base">save</span>
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL RIWAYAT MUTASI WADAH                                 -->
<!-- ========================================================== -->
<div id="modalMutasiWadah" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-2xl overflow-hidden border border-gray-100">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-gray-50">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-amber-600">history</span>
                <h3 class="text-sm font-bold text-gray-800" id="mutasiWadahTitle">Riwayat Mutasi Wadah</h3>
            </div>
            <button onclick="closeMutasiModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>
        <div class="max-h-96 overflow-y-auto p-4">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
                <thead class="bg-gray-50 text-gray-600 uppercase font-semibold text-[10px]">
                    <tr>
                        <th class="px-4 py-2.5 text-left">Waktu</th>
                        <th class="px-4 py-2.5 text-center">Tipe</th>
                        <th class="px-4 py-2.5 text-right">Jumlah</th>
                        <th class="px-4 py-2.5 text-left">Keterangan</th>
                    </tr>
                </thead>
                <tbody id="mutasiWadahBody" class="divide-y divide-gray-100 bg-white">
                </tbody>
            </table>
        </div>
        <div class="p-3 border-t border-gray-100 flex justify-end bg-gray-50">
            <button onclick="closeMutasiModal()" class="px-4 py-1.5 rounded-lg bg-gray-800 text-white font-semibold text-xs hover:bg-gray-900 transition">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL CLOSING BATCH (AKHIR PRODUKSI - GUDANG HABIS)        -->
<!-- ========================================================== -->
<div id="modalClosingBatch" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden">
        <div class="p-6 border-b border-gray-100 flex items-start justify-between gap-3 bg-amber-50">
            <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-amber-700 text-xl">lock</span>
                    <h3 class="text-lg font-bold text-amber-900 leading-snug">Akhir Produksi & Hitung HPP Bersih</h3>
                </div>
                <p class="text-xs text-amber-700 mt-1">Kunci batch produksi, serap sisa bahan gudang ke penyusutan, dan hitung HPP Bersih Produk Utama.</p>
            </div>
            <button type="button" onclick="closeClosingModal()" class="shrink-0 p-1.5 text-amber-800 hover:text-amber-950 rounded-xl transition cursor-pointer" title="Tutup">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
        <form action="closing-batch.php" method="POST" class="p-6">
            <input type="hidden" name="kode_produksi" id="closing_kode_produksi">
            <input type="hidden" name="id_pembelian" id="closing_id_pembelian">
            <input type="hidden" name="redirect_to" value="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">

            <div class="mb-4 bg-amber-50/60 p-4 rounded-xl border border-amber-200 space-y-2 text-xs text-gray-700">
                <div class="flex justify-between">
                    <span>Target Batch:</span>
                    <strong class="font-mono text-gray-900">ID #<?= $id_pembelian ?><?= !empty($kode_produksi_batch) ? ' (' . htmlspecialchars($kode_produksi_batch) . ')' : '' ?></strong>
                </div>
                <div class="flex justify-between">
                    <span>Sumber Bahan Baku:</span>
                    <strong id="closingBatchName" class="text-gray-900"><?= $sumber_nama ?></strong>
                </div>
                <div class="flex justify-between">
                    <span>Bahan Baku Terikat:</span>
                    <strong id="closingMaterialName" class="text-gray-900"><?= htmlspecialchars($groupInfo['nama_bahan']) ?></strong>
                </div>
            </div>

            <div class="p-3 mb-4 bg-emerald-50 border border-emerald-200 rounded-xl text-xs space-y-1.5 text-emerald-950">
                <div class="font-bold flex items-center gap-1.5 text-emerald-900">
                    <span class="material-symbols-outlined text-base text-emerald-700">info</span>
                    Konfirmasi Akhir Produksi:
                </div>
                <ul class="list-disc list-inside space-y-1 text-[11px] text-emerald-800">
                    <li>Sisa bahan mentah gudang otomatis dianggap <strong>Penyusutan</strong> (stok gudang diserap jadi <strong>0 Kg</strong>).</li>
                    <li>Seluruh beban produksi (bahan bersih + upah + overhead) <strong>100% dibebankan ke Produk Utama (Briket)</strong>.</li>
                    <li>Residu hanya menanggung modal bahan mentah dasarnya (di luar beban proses briket).</li>
                </ul>
            </div>

            <div class="mb-4">
                <label class="block text-xs font-semibold text-gray-700 mb-1">Catatan Opname / Penutupan (Opsional)</label>
                <textarea name="catatan_opname" class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-xs focus:ring-2 focus:ring-amber-500 outline-none" rows="2" placeholder="Contoh: Produksi selesai target, gudang arang disapu bersih..."></textarea>
            </div>

            <div class="flex justify-end gap-3">
                <button type="button" onclick="closeClosingModal()" class="px-5 py-2 bg-gray-100 text-gray-700 rounded-xl text-xs font-medium hover:bg-gray-200 transition cursor-pointer">Batal</button>
                <button type="submit" onclick="return confirm('Apakah Anda yakin ingin mengakhiri produksi batch ini? Seluruh sisa bahan gudang akan diserap ke penyusutan & HPP Bersih Produk Utama akan dihitung tuntas.')" class="px-5 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-xs font-bold transition cursor-pointer">Selesaikan & Hitung HPP Bersih</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL 1: TAMBAH PENGELUARAN LAIN                           -->
<!-- ========================================================== -->
<div id="modalPengeluaranLain" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100 my-8 animate-in fade-in zoom-in duration-200">
        <!-- Header -->
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-amber-50/80">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-lg">receipt_long</span>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-base">Tambah Pengeluaran Lain</h3>
                    <p class="text-xs text-gray-500">Bahan penolong, listrik, air, atau alat untuk batch produksi ini.</p>
                </div>
            </div>
            <button type="button" onclick="closePengeluaranLainModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-amber-100/50 cursor-pointer">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>

        <!-- Form -->
        <form action="" method="POST" class="p-6 space-y-4">
            <input type="hidden" name="action" value="tambah_pengeluaran_lain">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">

            <!-- Tanggal Pengeluaran -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
                    Tanggal Pengeluaran <span class="text-red-500">*</span>
                </label>
                <input type="date" name="tanggal" value="<?= date('Y-m-d') ?>" required
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-amber-500 outline-none">
            </div>

            <!-- Alokasi Tahap Produksi -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                    <span>Alokasi Tahap Produksi (Opsional)</span>
                    <span class="text-[10px] text-gray-400 font-normal">Pilih jika khusus tahap tertentu</span>
                </label>
                <select name="tahap_produksi" id="tambah_pl_tahap"
                    class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-amber-500 outline-none">
                    <option value="">-- Umum Batch (Dibagi Rata ke Seluruh Produk) --</option>
                    <?php foreach ($tahapBahanPreset as $tp): ?>
                        <option value="<?= htmlspecialchars($tp['nama']) ?>">
                            Tahap <?= htmlspecialchars($tp['nama']) ?> (Urutan <?= $tp['urutan'] ?? '-' ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="text-[10px] text-gray-500 mt-1 leading-tight">
                    Jika dipilih, pengeluaran ini hanya dibebankan ke produk yang melalui tahapan tersebut pada baris <strong>Tambahan / Overhead</strong> di Card Hasil Produksi.
                </p>
            </div>

            <!-- Pilihan Jenis Pengeluaran (Radio Button) -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-2">
                    Jenis Pengeluaran <span class="text-red-500">*</span>
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="relative flex items-center p-3 rounded-xl border border-gray-200 cursor-pointer hover:bg-emerald-50/50 has-checked:border-emerald-500 has-checked:bg-emerald-50/60 transition">
                        <input type="radio" name="jenis_pengeluaran" value="bahan_tambahan" checked onchange="toggleJenisPengeluaran('tambah')" class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 cursor-pointer">
                        <div class="ml-2.5">
                            <span class="block text-xs font-bold text-gray-800">Bahan Tambahan</span>
                            <span class="block text-[10px] text-gray-500 leading-tight">Ambil dari data Stok Bahan Tambahan</span>
                        </div>
                    </label>
                    <label class="relative flex items-center p-3 rounded-xl border border-gray-200 cursor-pointer hover:bg-blue-50/50 has-checked:border-blue-500 has-checked:bg-blue-50/60 transition">
                        <input type="radio" name="jenis_pengeluaran" value="lainnya" onchange="toggleJenisPengeluaran('tambah')" class="w-4 h-4 text-blue-600 focus:ring-blue-500 cursor-pointer">
                        <div class="ml-2.5">
                            <span class="block text-xs font-bold text-gray-800">Lainnya / Umum</span>
                            <span class="block text-[10px] text-gray-500 leading-tight">Air, listrik, beli alat, dll</span>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Group Opsi: Bahan Tambahan (Dropdown) -->
            <div id="tambah_box_bahan_tambahan" class="p-4 bg-emerald-50/50 border border-emerald-200 rounded-xl space-y-3.5">
                <input type="hidden" name="nama_pengeluaran" id="tambah_pl_nama">
                <input type="hidden" name="satuan" id="tambah_pl_satuan" value="Kg">
                <div>
                    <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                        Pilih Bahan Tambahan <span class="text-red-500">*</span>
                    </label>
                    <select name="id_bahan_tambahan" id="tambah_pl_id_bt" onchange="handlePilihBahanTambahan('tambah')"
                        class="w-full px-3.5 py-2.5 bg-white border border-emerald-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-emerald-500 outline-none transition">
                        <option value="">-- Pilih Jenis Bahan Tambahan --</option>
                        <?php foreach ($listBahanTambahan as $bt): ?>
                            <option value="<?= $bt['id'] ?>"
                                data-nama="<?= htmlspecialchars($bt['nama_bahan']) ?>"
                                data-satuan="<?= htmlspecialchars($bt['satuan']) ?>"
                                data-harga="<?= (float)$bt['harga_per_satuan'] ?>"
                                data-stok="<?= (float)$bt['jumlah_berat'] ?>">
                                <?= htmlspecialchars($bt['nama_bahan']) ?> (Stok Beli: <?= format_angka_bersih($bt['jumlah_berat']) ?> <?= htmlspecialchars($bt['satuan']) ?> — Rp <?= format_angka_bersih($bt['harga_per_satuan']) ?>/<?= htmlspecialchars($bt['satuan']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="tambah_pl_bt_info" class="hidden text-xs text-emerald-800 font-medium bg-emerald-100/70 p-2.5 rounded-lg border border-emerald-200"></div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                            Jumlah (<span id="tambah_pl_satuan_label">Satuan</span>) <span class="text-red-500">*</span>
                        </label>
                        <input type="text" inputmode="decimal" name="jumlah" id="tambah_pl_jumlah" value="1" placeholder="0" autocomplete="off"
                            class="w-full px-3 py-2 bg-white border border-emerald-300 rounded-xl text-xs font-bold text-center focus:ring-2 focus:ring-emerald-500 outline-none font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                            Harga / Satuan (Rp) <span class="text-red-500">*</span>
                        </label>
                        <input type="text" inputmode="decimal" name="harga_satuan" id="tambah_pl_harga_satuan" value="0" placeholder="0" autocomplete="off"
                            class="w-full px-3 py-2 bg-white border border-emerald-300 rounded-xl text-xs font-bold text-right focus:ring-2 focus:ring-emerald-500 outline-none font-mono">
                    </div>
                </div>

                <!-- Estimasi Total Biaya Live Preview -->
                <div class="p-3 bg-white border border-emerald-200 rounded-xl flex items-center justify-between text-xs">
                    <span class="text-emerald-900 font-bold">Total Biaya Bahan:</span>
                    <span id="tambah_pl_total_preview" class="font-extrabold text-sm text-emerald-800 font-mono">Rp 0</span>
                </div>

                <div>
                    <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                        Keterangan (Opsional)
                    </label>
                    <textarea name="catatan" rows="2" placeholder="Catatan penggunaan bahan..."
                        class="w-full px-3.5 py-2 bg-white border border-emerald-300 rounded-xl text-xs focus:ring-2 focus:ring-emerald-500 outline-none"></textarea>
                </div>
            </div>

            <!-- Group Opsi: Lainnya / Umum (Nama, Jumlah Pengeluaran, Keterangan) -->
            <div id="tambah_box_lainnya" class="hidden p-4 bg-blue-50/50 border border-blue-200 rounded-xl space-y-3.5">
                <!-- 1. Nama Pengeluaran -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        1. Nama Pengeluaran <span class="text-red-500">*</span>
                    </label>
                    <input type="text" name="nama_pengeluaran_lainnya" id="tambah_pl_nama_lainnya" placeholder="Contoh: Air, Listrik, Beli Alat, dsb..."
                        class="w-full px-3.5 py-2.5 bg-white border border-blue-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <!-- 2. Jumlah Pengeluaran -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        2. Jumlah Pengeluaran (Rp) <span class="text-red-500">*</span>
                    </label>
                    <div class="relative">
                        <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-xs font-bold text-gray-500">Rp</span>
                        <input type="text" inputmode="decimal" name="nominal_pengeluaran" id="tambah_pl_nominal_lainnya" placeholder="0" autocomplete="off"
                            class="w-full pl-10 pr-3.5 py-2.5 bg-white border border-blue-300 rounded-xl text-xs font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 outline-none font-mono">
                    </div>
                </div>

                <!-- 3. Keterangan -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        3. Keterangan (Opsional)
                    </label>
                    <textarea name="catatan_lainnya" id="tambah_pl_catatan_lainnya" rows="2" placeholder="Keterangan pengeluaran..."
                        class="w-full px-3.5 py-2 bg-white border border-blue-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 outline-none"></textarea>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closePengeluaranLainModal()" class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold shadow-xs hover:shadow transition flex items-center gap-1.5 cursor-pointer">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                    Simpan Pengeluaran
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ========================================================== -->
<!-- MODAL 2: EDIT PENGELUARAN LAIN                             -->
<!-- ========================================================== -->
<div id="modalEditPengeluaranLain" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100 my-8 animate-in fade-in zoom-in duration-200">
        <!-- Header -->
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50/80">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-lg">edit_note</span>
                </div>
                <div>
                    <h3 class="font-bold text-gray-900 text-base">Edit Pengeluaran Lain</h3>
                    <p class="text-xs text-gray-500">Perbarui rincian jumlah, harga, atau jenis pengeluaran.</p>
                </div>
            </div>
            <button type="button" onclick="closeEditPengeluaranLainModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-blue-100/50 cursor-pointer">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>
        </div>

        <!-- Form -->
        <form action="" method="POST" class="p-6 space-y-4">
            <input type="hidden" name="action" value="edit_pengeluaran_lain">
            <input type="hidden" name="id" id="edit_pl_id">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">

            <!-- Tanggal Pengeluaran -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
                    Tanggal Pengeluaran <span class="text-red-500">*</span>
                </label>
                <input type="date" name="tanggal" id="edit_pl_tanggal" required
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <!-- Alokasi Tahap Produksi -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                    <span>Alokasi Tahap Produksi (Opsional)</span>
                    <span class="text-[10px] text-gray-400 font-normal">Pilih jika khusus tahap tertentu</span>
                </label>
                <select name="tahap_produksi" id="edit_pl_tahap"
                    class="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="">-- Umum Batch (Dibagi Rata ke Seluruh Produk) --</option>
                    <?php foreach ($tahapBahanPreset as $tp): ?>
                        <option value="<?= htmlspecialchars($tp['nama']) ?>">
                            Tahap <?= htmlspecialchars($tp['nama']) ?> (Urutan <?= $tp['urutan'] ?? '-' ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="text-[10px] text-gray-500 mt-1 leading-tight">
                    Jika dipilih, pengeluaran ini hanya dibebankan ke produk yang melalui tahapan tersebut pada baris <strong>Tambahan / Overhead</strong> di Card Hasil Produksi.
                </p>
            </div>

            <!-- Pilihan Jenis Pengeluaran (Radio Button) -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-2">
                    Jenis Pengeluaran <span class="text-red-500">*</span>
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="relative flex items-center p-3 rounded-xl border border-gray-200 cursor-pointer hover:bg-emerald-50/50 has-checked:border-emerald-500 has-checked:bg-emerald-50/60 transition">
                        <input type="radio" name="jenis_pengeluaran" value="bahan_tambahan" onchange="toggleJenisPengeluaran('edit')" class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 cursor-pointer">
                        <div class="ml-2.5">
                            <span class="block text-xs font-bold text-gray-800">Bahan Tambahan</span>
                            <span class="block text-[10px] text-gray-500 leading-tight">Ambil dari data Stok Bahan Tambahan</span>
                        </div>
                    </label>
                    <label class="relative flex items-center p-3 rounded-xl border border-gray-200 cursor-pointer hover:bg-blue-50/50 has-checked:border-blue-500 has-checked:bg-blue-50/60 transition">
                        <input type="radio" name="jenis_pengeluaran" value="lainnya" onchange="toggleJenisPengeluaran('edit')" class="w-4 h-4 text-blue-600 focus:ring-blue-500 cursor-pointer">
                        <div class="ml-2.5">
                            <span class="block text-xs font-bold text-gray-800">Lainnya / Umum</span>
                            <span class="block text-[10px] text-gray-500 leading-tight">Air, listrik, beli alat, dll</span>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Group Opsi: Bahan Tambahan (Dropdown) -->
            <div id="edit_box_bahan_tambahan" class="p-4 bg-emerald-50/50 border border-emerald-200 rounded-xl space-y-3.5">
                <input type="hidden" name="nama_pengeluaran" id="edit_pl_nama">
                <input type="hidden" name="satuan" id="edit_pl_satuan" value="Kg">
                <div>
                    <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                        Pilih Bahan Tambahan <span class="text-red-500">*</span>
                    </label>
                    <select name="id_bahan_tambahan" id="edit_pl_id_bt" onchange="handlePilihBahanTambahan('edit')"
                        class="w-full px-3.5 py-2.5 bg-white border border-emerald-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-emerald-500 outline-none transition">
                        <option value="">-- Pilih Jenis Bahan Tambahan --</option>
                        <?php foreach ($listBahanTambahan as $bt): ?>
                            <option value="<?= $bt['id'] ?>"
                                data-nama="<?= htmlspecialchars($bt['nama_bahan']) ?>"
                                data-satuan="<?= htmlspecialchars($bt['satuan']) ?>"
                                data-harga="<?= (float)$bt['harga_per_satuan'] ?>"
                                data-stok="<?= (float)$bt['jumlah_berat'] ?>">
                                <?= htmlspecialchars($bt['nama_bahan']) ?> (Stok Beli: <?= format_angka_bersih($bt['jumlah_berat']) ?> <?= htmlspecialchars($bt['satuan']) ?> — Rp <?= format_angka_bersih($bt['harga_per_satuan']) ?>/<?= htmlspecialchars($bt['satuan']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div id="edit_pl_bt_info" class="hidden text-xs text-emerald-800 font-medium bg-emerald-100/70 p-2.5 rounded-lg border border-emerald-200"></div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                            Jumlah (<span id="edit_pl_satuan_label">Satuan</span>) <span class="text-red-500">*</span>
                        </label>
                        <input type="text" inputmode="decimal" name="jumlah" id="edit_pl_jumlah" placeholder="0" autocomplete="off"
                            class="w-full px-3 py-2 bg-white border border-emerald-300 rounded-xl text-xs font-bold text-center focus:ring-2 focus:ring-emerald-500 outline-none font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                            Harga / Satuan (Rp) <span class="text-red-500">*</span>
                        </label>
                        <input type="text" inputmode="decimal" name="harga_satuan" id="edit_pl_harga_satuan" placeholder="0" autocomplete="off"
                            class="w-full px-3 py-2 bg-white border border-emerald-300 rounded-xl text-xs font-bold text-right focus:ring-2 focus:ring-emerald-500 outline-none font-mono">
                    </div>
                </div>

                <!-- Estimasi Total Biaya Live Preview -->
                <div class="p-3 bg-white border border-emerald-200 rounded-xl flex items-center justify-between text-xs">
                    <span class="text-emerald-900 font-bold">Total Biaya Bahan:</span>
                    <span id="edit_pl_total_preview" class="font-extrabold text-sm text-emerald-800 font-mono">Rp 0</span>
                </div>

                <div>
                    <label class="block text-xs font-bold text-emerald-900 uppercase tracking-wider mb-1.5">
                        Keterangan (Opsional)
                    </label>
                    <textarea name="catatan" id="edit_pl_catatan" rows="2" placeholder="Catatan penggunaan bahan..."
                        class="w-full px-3.5 py-2 bg-white border border-emerald-300 rounded-xl text-xs focus:ring-2 focus:ring-emerald-500 outline-none"></textarea>
                </div>
            </div>

            <!-- Group Opsi: Lainnya / Umum (Nama, Jumlah Pengeluaran, Keterangan) -->
            <div id="edit_box_lainnya" class="hidden p-4 bg-blue-50/50 border border-blue-200 rounded-xl space-y-3.5">
                <!-- 1. Nama Pengeluaran -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        1. Nama Pengeluaran <span class="text-red-500">*</span>
                    </label>
                    <input type="text" name="nama_pengeluaran_lainnya" id="edit_pl_nama_lainnya" placeholder="Contoh: Air, Listrik, Beli Alat, dsb..."
                        class="w-full px-3.5 py-2.5 bg-white border border-blue-300 rounded-xl text-xs font-semibold focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <!-- 2. Jumlah Pengeluaran -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        2. Jumlah Pengeluaran (Rp) <span class="text-red-500">*</span>
                    </label>
                    <div class="relative">
                        <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center text-xs font-bold text-gray-500">Rp</span>
                        <input type="text" inputmode="decimal" name="nominal_pengeluaran" id="edit_pl_nominal_lainnya" placeholder="0" autocomplete="off"
                            class="w-full pl-10 pr-3.5 py-2.5 bg-white border border-blue-300 rounded-xl text-xs font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 outline-none font-mono">
                    </div>
                </div>

                <!-- 3. Keterangan -->
                <div>
                    <label class="block text-xs font-bold text-blue-900 uppercase tracking-wider mb-1.5">
                        3. Keterangan (Opsional)
                    </label>
                    <textarea name="catatan_lainnya" id="edit_pl_catatan_lainnya" rows="2" placeholder="Keterangan pengeluaran..."
                        class="w-full px-3.5 py-2 bg-white border border-blue-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 outline-none"></textarea>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeEditPengeluaranLainModal()" class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold shadow-xs hover:shadow transition flex items-center gap-1.5 cursor-pointer">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                    Update Pengeluaran
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL TAMBAH SUMBER BAHAN BARU (TRUK / KONTAINER) KE BATCH    -->
<!-- Disesuaikan dengan jenis bahan & simulasi WAC real-time        -->
<!-- ============================================================== -->
<div id="modalTambahSumberBahan" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-white rounded-2xl max-w-xl w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col max-h-[92vh] animate-in fade-in zoom-in-95 duration-150">
        <!-- Header Modal -->
        <div class="px-6 py-4 bg-linear-to-r from-emerald-600 to-teal-700 text-white flex items-center justify-between shrink-0">
            <div>
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-xl">add_circle</span>
                    <h3 class="text-base font-bold">Tambah Sumber Bahan Baru ke Batch</h3>
                </div>
                <p class="text-xs text-emerald-100 mt-1 flex items-center gap-1.5 flex-wrap">
                    <span class="inline-flex items-center gap-1 bg-emerald-800/80 border border-emerald-500/50 px-2 py-0.5 rounded-md text-white font-mono font-bold text-[11px]">
                        ID Batch: #<?= $id_pembelian ?>
                    </span>
                    <?php if (!empty($kode_produksi_batch)): ?>
                        <span>&bull;</span>
                        <span class="font-mono text-emerald-50 font-semibold"><?= htmlspecialchars($kode_produksi_batch) ?></span>
                    <?php endif; ?>
                    <span>&bull;</span>
                    <span>Bahan: <strong><?= htmlspecialchars($groupInfo['nama_bahan']) ?></strong></span>
                </p>
            </div>
            <button type="button" onclick="closeTambahSumberModal()" class="text-emerald-200 hover:text-white hover:bg-emerald-800/50 rounded-lg p-1 transition cursor-pointer">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Form Tambah Sumber -->
        <form action="" method="POST" id="formTambahSumberBahan" class="flex flex-col overflow-hidden">
            <input type="hidden" name="action" value="tambah_sumber_batch">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="sumber_type" id="tambah_sumber_type_input" value="<?= $default_sumber_tab ?>">

            <div class="p-6 overflow-y-auto space-y-4 text-xs">
                <!-- Info Target Batch Produksi -->
                <div class="p-3 bg-slate-50 border border-slate-200 rounded-xl flex items-center justify-between text-xs">
                    <div class="flex items-center gap-2 text-slate-700">
                        <span class="material-symbols-outlined text-emerald-600 text-lg">layers</span>
                        <div>
                            <span class="text-slate-500 font-medium">Target Batch Tujuan:</span>
                            <span class="font-bold text-slate-800 ml-1"><?= htmlspecialchars($groupInfo['nama_bahan']) ?></span>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="px-2.5 py-1 bg-emerald-700 text-white font-mono font-bold text-xs rounded-lg shadow-2xs">
                            ID Batch: #<?= $id_pembelian ?>
                        </span>
                        <?php if (!empty($kode_produksi_batch)): ?>
                            <span class="px-2 py-1 bg-white text-emerald-800 border border-emerald-300 font-mono font-semibold text-xs rounded-lg">
                                <?= htmlspecialchars($kode_produksi_batch) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <!-- Tab Pilihan Jenis Sumber (Disesuaikan Jenis Bahan: Arang = Truk/Kontainer, Cengkeh/Lainnya = Supplier) -->
                <?php if ($is_arang): ?>
                    <div>
                        <label class="block text-gray-700 font-bold mb-2">
                            Pilih Jenis Sumber Bahan Baru (Arang):
                        </label>
                        <div class="grid grid-cols-2 gap-2">
                            <!-- Tab Truk -->
                            <button type="button" onclick="switchSumberTab('truk')" id="tab_btn_truk"
                                class="flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center <?= $default_sumber_tab === 'truk' ? 'border-emerald-600 bg-emerald-50 text-emerald-900 font-bold shadow-2xs' : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 font-medium' ?>">
                                <span class="material-symbols-outlined text-2xl <?= $default_sumber_tab === 'truk' ? 'text-emerald-600' : 'text-gray-500' ?> mb-1">local_shipping</span>
                                <span class="text-xs">Armada Truk</span>
                                <span class="text-[10px] font-normal <?= $default_sumber_tab === 'truk' ? 'text-emerald-700' : 'text-gray-500' ?>"><?= count($availTrucks) ?> Armada Siap</span>
                            </button>

                            <!-- Tab Kontainer Lunas (Khusus Arang) -->
                            <button type="button" onclick="switchSumberTab('kontainer')" id="tab_btn_kontainer"
                                class="flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center <?= $default_sumber_tab === 'kontainer' ? 'border-emerald-600 bg-emerald-50 text-emerald-900 font-bold shadow-2xs' : 'border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 font-medium' ?>">
                                <span class="material-symbols-outlined text-2xl <?= $default_sumber_tab === 'kontainer' ? 'text-emerald-600' : 'text-gray-500' ?> mb-1">directions_boat</span>
                                <span class="text-xs">Kontainer Lunas</span>
                                <span class="text-[10px] font-normal <?= $default_sumber_tab === 'kontainer' ? 'text-emerald-700' : 'text-gray-500' ?>"><?= count($availContainers) ?> Kontainer</span>
                            </button>
                        </div>
                    </div>
                <?php else: ?>
                    <!-- Keterangan Sumber Khusus Cengkeh / Bahan Non-Arang (Supplier Mandiri) -->
                    <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl flex items-center justify-between">
                        <div class="flex items-center gap-2.5 text-emerald-900 font-bold text-xs">
                            <span class="material-symbols-outlined text-emerald-600 text-xl">storefront</span>
                            <div>
                                <div>Sumber Bahan: <span class="text-emerald-700">Pembelian Supplier</span></div>
                                <p class="text-[11px] font-normal text-emerald-700">Bahan <strong><?= htmlspecialchars($groupInfo['nama_bahan']) ?></strong> bersumber dari pembelian supplier.</p>
                            </div>
                        </div>
                        <span class="px-2.5 py-1 bg-emerald-100 text-emerald-800 font-bold text-[10px] rounded-lg border border-emerald-200">
                            <?= count($availSuppliers) ?> Pembelian Siap
                        </span>
                    </div>
                <?php endif; ?>

                <!-- Bagian 1: Dropdown Pemilihan Sumber -->
                <?php if ($is_arang): ?>
                    <!-- 1a. Pilihan TRUK (Khusus Arang) -->
                    <div id="section_pilih_truk" class="space-y-1 <?= $default_sumber_tab === 'truk' ? '' : 'hidden' ?>">
                        <label class="block text-gray-700 font-bold">
                            Pilih Armada Truk Kedatangan: <span class="text-red-500">*</span>
                        </label>
                        <?php if (!empty($availTrucks)): ?>
                            <select id="select_truk_item" name="id_pembelian_sumber" onchange="onSumberItemChange('truk')" <?= $default_sumber_tab === 'truk' ? '' : 'disabled' ?>
                                class="w-full px-3 py-2.5 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-xs bg-white">
                                <option value="">-- Pilih Armada Truk --</option>
                                <?php foreach ($availTrucks as $t): ?>
                                    <option value="<?= $t['id_pembelian'] ?>"
                                        data-sisa="<?= $t['sisa_stok'] ?>"
                                        data-harga="<?= $t['harga_per_kg'] ?>"
                                        data-label="[ID Batch: #<?= $t['id_pembelian'] ?><?= !empty($t['kode_batch']) ? ' &bull; ' . htmlspecialchars($t['kode_batch']) : '' ?>] Truk <?= htmlspecialchars($t['no_plat']) ?> (<?= htmlspecialchars($t['nama_supir']) ?>)">
                                        [ID Batch: #<?= $t['id_pembelian'] ?><?= !empty($t['kode_batch']) ? ' &bull; ' . htmlspecialchars($t['kode_batch']) : '' ?>] <?= htmlspecialchars($t['no_plat']) ?> &bull; <?= htmlspecialchars($t['nama_supir']) ?> (<?= htmlspecialchars($t['wilayah']) ?>) | Sisa: <?= number_format($t['sisa_stok'], 0, ',', '.') ?> Kg | Rp <?= number_format($t['harga_per_kg'], 0, ',', '.') ?>/Kg
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-900 text-xs flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="material-symbols-outlined text-amber-600 text-base">info</span>
                                    <span>Tidak ada armada truk dengan sisa stok di gudang.</span>
                                </div>
                                <a href="../pembelian-awal/load-bahan.php?id_bahan=<?= (int)$groupInfo['id_bahan'] ?>" target="_blank"
                                    class="inline-flex items-center gap-1 text-[11px] font-bold text-amber-700 hover:text-amber-900 underline shrink-0">
                                    + Beli Baru
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- 1b. Pilihan KONTAINER (Khusus Arang) -->
                    <div id="section_pilih_kontainer" class="space-y-1 <?= $default_sumber_tab === 'kontainer' ? '' : 'hidden' ?>">
                        <label class="block text-gray-700 font-bold">
                            Pilih Kontainer Lunas: <span class="text-red-500">*</span>
                        </label>
                        <?php if (!empty($availContainers)): ?>
                            <select id="select_kontainer_item" name="id_kontainer" onchange="onSumberItemChange('kontainer')" <?= $default_sumber_tab === 'kontainer' ? '' : 'disabled' ?>
                                class="w-full px-3 py-2.5 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-xs bg-white">
                                <option value="">-- Pilih Kontainer Lunas --</option>
                                <?php foreach ($availContainers as $c): ?>
                                    <option value="<?= $c['id_kontainer'] ?>"
                                        data-sisa="<?= $c['sisa_stok'] ?>"
                                        data-harga="<?= $c['harga_per_kg'] ?>"
                                        data-label="[ID Kontainer: #<?= $c['id_kontainer'] ?>] Kontainer <?= htmlspecialchars($c['container_number']) ?>">
                                        [ID Kontainer: #<?= $c['id_kontainer'] ?>] Kontainer #<?= htmlspecialchars($c['container_number']) ?> | Sisa: <?= number_format($c['sisa_stok'], 0, ',', '.') ?> Kg | Rp <?= number_format($c['harga_per_kg'], 0, ',', '.') ?>/Kg
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-900 text-xs flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="material-symbols-outlined text-amber-600 text-base">info</span>
                                    <span>Tidak ada kontainer berstatus lunas yang memiliki sisa stok.</span>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <!-- 1c. Pilihan SUPPLIER (Khusus Cengkeh / Bahan Non-Arang) -->
                    <div id="section_pilih_supplier" class="space-y-1">
                        <label class="block text-gray-700 font-bold">
                            Pilih Pembelian Supplier: <span class="text-red-500">*</span>
                        </label>
                        <?php if (!empty($availSuppliers)): ?>
                            <select id="select_supplier_item" name="id_pembelian_sumber" onchange="onSumberItemChange('supplier')"
                                class="w-full px-3 py-2.5 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-xs bg-white">
                                <option value="">-- Pilih Pembelian Supplier --</option>
                                <?php foreach ($availSuppliers as $s): ?>
                                    <option value="<?= $s['id_pembelian'] ?>"
                                        data-sisa="<?= $s['sisa_stok'] ?>"
                                        data-harga="<?= $s['harga_per_kg'] ?>"
                                        data-label="[ID Batch: #<?= $s['id_pembelian'] ?><?= !empty($s['kode_batch']) ? ' &bull; ' . htmlspecialchars($s['kode_batch']) : '' ?>] <?= htmlspecialchars($s['nama_supplier']) ?>">
                                        [ID Batch: #<?= $s['id_pembelian'] ?><?= !empty($s['kode_batch']) ? ' &bull; ' . htmlspecialchars($s['kode_batch']) : '' ?>] <?= htmlspecialchars($s['nama_supplier']) ?> &bull; Batch <?= htmlspecialchars($s['kode_batch']) ?> | Sisa: <?= number_format($s['sisa_stok'], 0, ',', '.') ?> Kg | Rp <?= number_format($s['harga_per_kg'], 0, ',', '.') ?>/Kg
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-900 text-xs flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="material-symbols-outlined text-amber-600 text-base">info</span>
                                    <span>Tidak ada stok pembelian supplier yang tersedia untuk <?= htmlspecialchars($groupInfo['nama_bahan']) ?>.</span>
                                </div>
                                <a href="../pembelian-awal/load-bahan.php?id_bahan=<?= (int)$groupInfo['id_bahan'] ?>" target="_blank"
                                    class="inline-flex items-center gap-1 text-[11px] font-bold text-amber-700 hover:text-amber-900 underline shrink-0">
                                    + Beli Baru
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- Info Sumber Terpilih (Sisa Stok Tersedia & Harga Acuan Sumber) -->
                <div id="info_sumber_terpilih" class="hidden p-3.5 bg-emerald-50/70 border border-emerald-200 rounded-xl">
                    <div class="flex items-center justify-between text-xs">
                        <div>
                            <span class="text-emerald-800 font-medium">Sisa Stok Tersedia:</span>
                            <strong id="badge_sumber_sisa" class="text-emerald-950 font-bold ml-1 text-sm font-mono">0 Kg</strong>
                        </div>
                        <div>
                            <span class="text-emerald-800 font-medium">Harga Acuan Sumber:</span>
                            <strong id="badge_sumber_harga" class="text-emerald-700 font-bold ml-1 text-sm font-mono">Rp 0 / Kg</strong>
                        </div>
                    </div>
                </div>

                <!-- Input Jumlah Bahan yang Masuk (Kg) -->
                <div id="section_input_berat" class="hidden space-y-1.5">
                    <div class="flex items-center justify-between">
                        <label class="block text-gray-700 font-bold text-xs">
                            Jumlah Bahan yang Masuk (Kg): <span class="text-red-500">*</span>
                        </label>
                        <button type="button" onclick="gunakanSemuaStok()"
                            class="text-[11px] font-semibold text-emerald-700 hover:text-emerald-900 underline hover:no-underline cursor-pointer flex items-center gap-1">
                            <span class="material-symbols-outlined text-[13px]">done_all</span>
                            Gunakan Semua Sisa Stok
                        </button>
                    </div>
                    <div class="relative">
                        <input type="text" inputmode="decimal" name="berat_tambah" id="tambah_sumber_berat" value=""
                            placeholder="0" autocomplete="off"
                            class="w-full pl-3.5 pr-14 py-2 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-sm font-semibold font-mono text-gray-800">
                        <span class="absolute inset-y-0 right-0 flex items-center pr-3.5 text-xs font-bold text-gray-500 pointer-events-none">
                            Kg
                        </span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] text-gray-500">
                        <span>Maksimal: <strong id="hint_maks_berat" class="text-gray-700 font-mono">0 Kg</strong> (bisa dimasukkan sebagian)</span>
                    </div>
                    <div id="warn_over_berat" class="hidden p-2 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs font-medium flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-sm text-red-600 shrink-0">error</span>
                        <span id="warn_over_text">Jumlah melebihi sisa stok yang tersedia!</span>
                    </div>
                </div>

                <!-- Input Tanggal & Catatan Penambahan -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-gray-700 font-bold mb-1">
                            Tanggal Penambahan: <span class="text-red-500">*</span>
                        </label>
                        <input type="date" name="tanggal_proses" value="<?= date('Y-m-d') ?>" required
                            class="w-full px-3 py-2 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-xs">
                    </div>

                    <div>
                        <label class="block text-gray-700 font-bold mb-1">
                            Catatan (Opsional):
                        </label>
                        <input type="text" name="catatan" placeholder="Contoh: Tambahan sumber karena adonan kurang..."
                            class="w-full px-3 py-2 rounded-xl border border-gray-300 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 text-xs">
                    </div>
                </div>

                <!-- ============================================================== -->
                <!-- LIVE SIMULASI WAC (WEIGHTED AVERAGE COST / HARGA ACUAN BARU)   -->
                <!-- ============================================================== -->
                <div class="p-4 bg-linear-to-br from-slate-50 to-emerald-50/40 border border-emerald-200 rounded-2xl shadow-2xs">
                    <div class="flex items-center justify-between mb-2 pb-2 border-b border-emerald-100">
                        <div class="flex items-center gap-1.5 font-bold text-gray-800 text-xs">
                            <span class="material-symbols-outlined text-emerald-600 text-base">calculate</span>
                            Simulasi Harga Acuan (WAC - Weighted Average Cost)
                        </div>
                        <span class="text-[10px] font-bold text-purple-700 bg-purple-50 px-1.5 py-0.5 rounded border border-purple-200">
                            WAC Otomatis
                        </span>
                    </div>

                    <div class="space-y-1.5 text-xs">
                        <div class="flex items-center justify-between text-gray-600">
                            <span>Bahan Baku Saat Ini:</span>
                            <span class="font-mono">
                                <strong><?= number_format($total_berat_mentah_awal, 0, ',', '.') ?> Kg</strong>
                                &times; Rp <?= number_format((float)$harga_acuan, 0, ',', '.') ?> =
                                <strong>Rp <?= number_format((float)$total_nilai_awal, 0, ',', '.') ?></strong>
                            </span>
                        </div>

                        <div class="flex items-center justify-between text-emerald-800" id="sim_row_tambahan">
                            <span>Bahan Tambahan Baru:</span>
                            <span class="font-mono" id="sim_val_tambahan">
                                +0 Kg &times; Rp 0 = Rp 0
                            </span>
                        </div>

                        <div class="pt-2 border-t border-dashed border-emerald-200 flex items-center justify-between font-bold text-gray-900">
                            <span>Total Bahan Akumulasi:</span>
                            <span class="font-mono text-emerald-950" id="sim_total_akumulasi">
                                <?= number_format($total_berat_mentah_awal, 0, ',', '.') ?> Kg (Rp <?= number_format((float)$total_nilai_awal, 0, ',', '.') ?>)
                            </span>
                        </div>

                        <div class="mt-2.5 p-2.5 bg-white border border-emerald-300 rounded-xl flex items-center justify-between">
                            <div>
                                <span class="text-[11px] font-bold text-gray-600 uppercase tracking-wider block">Harga Acuan Baru (WAC):</span>
                                <div class="flex items-baseline gap-2 mt-0.5">
                                    <span class="text-base font-extrabold text-emerald-800 font-mono" id="sim_wac_baru">
                                        Rp <?= number_format((float)$harga_acuan, 0, ',', '.') ?>
                                    </span>
                                    <span class="text-[10px] text-gray-500">/ <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                </div>
                            </div>
                            <div class="text-right">
                                <span class="text-[10px] font-bold block" id="sim_diff_badge">
                                    <span class="text-gray-400">Belum ada perubahan</span>
                                </span>
                                <span class="text-[10px] text-gray-400 block mt-0.5">dari Rp <?= number_format((float)$harga_acuan, 0, ',', '.') ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-2.5 shrink-0">
                <button type="button" onclick="closeTambahSumberModal()" class="px-4 py-2 rounded-xl border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" id="btn_submit_tambah_sumber"
                    class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-xs hover:shadow transition flex items-center gap-1.5 cursor-pointer">
                    <span class="material-symbols-outlined text-sm">add_circle</span>
                    Tambahkan ke Batch & Perbarui WAC
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL DAFTAR SUMBER BAHAN GABUNGAN BATCH (WAC)                 -->
<!-- Hanya aktif / bisa dibuka ketika bahan gabungan (> 1 sumber)   -->
<!-- ============================================================== -->
<div id="modalDaftarSumberBahan" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-white rounded-2xl max-w-6xl w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col max-h-[92vh] animate-in fade-in zoom-in-95 duration-150">
        <!-- Header Modal -->
        <div class="px-6 py-4 bg-linear-to-r from-purple-700 to-indigo-800 text-white flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2.5">
                <span class="material-symbols-outlined text-2xl text-purple-200">inventory_2</span>
                <div>
                    <h3 class="text-base font-bold">Daftar Sumber Bahan Baku Batch</h3>
                    <p class="text-xs text-purple-200 mt-1 flex items-center gap-1.5 flex-wrap">
                        <span class="inline-flex items-center gap-1 bg-purple-900/70 border border-purple-400/40 px-2 py-0.5 rounded text-white font-mono font-bold text-[11px]">
                            ID Batch: #<?= $id_pembelian ?>
                        </span>
                        <?php if (!empty($kode_produksi_batch)): ?>
                            <span>&bull;</span>
                            <span class="font-mono font-semibold text-white"><?= htmlspecialchars($kode_produksi_batch) ?></span>
                        <?php endif; ?>
                        <span>&bull;</span>
                        <span><?= count($daftar_sumber_gabungan) ?> Sumber Tergabung</span>
                    </p>
                </div>
            </div>
            <button type="button" onclick="closeDaftarSumberModal()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition cursor-pointer">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>

        <!-- Body Modal -->
        <div class="p-6 overflow-y-auto space-y-4">
            <!-- Info Box -->
            <div class="p-3.5 bg-purple-50/70 border border-purple-200 rounded-xl text-xs text-purple-900 flex items-start gap-3">
                <span class="material-symbols-outlined text-purple-600 text-lg shrink-0 mt-0.5">info</span>
                <div class="space-y-1">
                    <p class="font-semibold text-purple-950">Pengelolaan Batch Gabungan (WAC)</p>
                    <p class="text-purple-800 leading-relaxed">
                        Batch produksi ini mengombinasikan beberapa sumber bahan baku dengan metode rata-rata tertimbang (WAC). Anda dapat mengeluarkan bahan dari batch ini jika diperlukan (minimal harus menyisakan 1 sumber bahan utama). Total bahan mentah dan Harga Acuan (WAC) akan otomatis diperbarui.
                    </p>
                </div>
            </div>

            <!-- Tabel Daftar Sumber -->
            <div class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs">
                <div class="overflow-x-auto">
                    <table class="w-full text-xs text-left">
                        <thead class="bg-gray-50 border-b border-gray-200 text-gray-500 uppercase tracking-wider font-semibold text-[11px]">
                            <tr>
                                <th class="px-4 py-3 text-center w-10">No</th>
                                <th class="px-4 py-3">Sumber & Identitas</th>
                                <th class="px-4 py-3 text-center">Tgl Masuk</th>
                                <th class="px-4 py-3 text-right">Berat Masuk</th>
                                <th class="px-4 py-3 text-right">Harga Acuan</th>
                                <th class="px-4 py-3 text-right">Total Nilai</th>
                                <th class="px-4 py-3 text-center w-28">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 bg-white">
                            <?php
                            $can_delete_sources = (count($daftar_sumber_gabungan) > 1 && ($status_batch_aktif ?? 'berjalan') !== 'closed');
                            $no_sumber = 1;
                            foreach ($daftar_sumber_gabungan as $sbr):
                                $is_current_url_pa = ((int)$sbr['id_pembelian'] === (int)$id_pembelian);
                            ?>
                                <tr class="hover:bg-purple-50/30 transition-colors <?= $is_current_url_pa ? 'bg-purple-50/15' : '' ?>">
                                    <td class="px-4 py-3.5 text-center font-mono text-gray-400 font-semibold"><?= $no_sumber++ ?></td>
                                    <td class="px-4 py-3.5">
                                        <div class="flex items-center gap-2">
                                            <?php if ($sbr['tipe'] === 'Kontainer'): ?>
                                                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200">Kontainer</span>
                                            <?php elseif ($sbr['tipe'] === 'Truk'): ?>
                                                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800 border border-amber-200">Truk</span>
                                            <?php else: ?>
                                                <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">Supplier</span>
                                            <?php endif; ?>
                                            <span class="font-bold text-gray-900"><?= htmlspecialchars($sbr['label']) ?></span>
                                            <?php if ($is_current_url_pa): ?>
                                                <span class="text-[9px] font-bold text-purple-700 bg-purple-100 px-1.5 py-0.5 rounded" title="Sumber yang sedang dibuka di URL saat ini">Aktif</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($sbr['detail'])): ?>
                                            <p class="text-[11px] text-gray-500 font-mono mt-0.5"><?= htmlspecialchars($sbr['detail']) ?></p>
                                        <?php endif; ?>
                                        <?php if (!empty($sbr['catatan'])): ?>
                                            <p class="text-[11px] text-amber-700 font-medium italic mt-0.5 flex items-center gap-1">
                                                <span class="material-symbols-outlined text-[13px] text-amber-600 shrink-0">notes</span>
                                                <span>Catatan: <?= htmlspecialchars($sbr['catatan']) ?></span>
                                            </p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3.5 text-center text-gray-600 font-mono text-[11px]">
                                        <?= !empty($sbr['tanggal']) ? date('d/m/Y', strtotime($sbr['tanggal'])) : '-' ?>
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-mono font-bold text-gray-900">
                                        <?= number_format($sbr['berat'], 0, ',', '.') ?> <span class="text-[10px] text-gray-500 font-normal"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-mono text-gray-700">
                                        Rp <?= number_format($sbr['harga'], 0, ',', '.') ?>
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-mono font-bold text-purple-900">
                                        Rp <?= number_format($sbr['total_nilai'], 0, ',', '.') ?>
                                    </td>
                                    <td class="px-4 py-3.5 text-center">
                                        <div class="flex items-center justify-center gap-1.5 flex-wrap">
                                            <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                                                <button type="button"
                                                    onclick="openEditBeratSumberModal(<?= (int)$sbr['id_pembelian'] ?>, <?= (float)$sbr['berat'] ?>, '<?= htmlspecialchars(addslashes($sbr['label']), ENT_QUOTES) ?>')"
                                                    class="px-2 py-1 rounded-lg text-xs font-bold text-blue-600 hover:text-blue-800 bg-blue-50 hover:bg-blue-100 border border-blue-200 transition cursor-pointer flex items-center gap-0.5"
                                                    title="Sesuaikan berat tertimbang sumber ini">
                                                    <span class="material-symbols-outlined text-[14px]">edit</span>
                                                    <span>Ubah</span>
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($can_delete_sources): ?>
                                                <button type="button"
                                                    onclick="konfirmasiHapusSumber(<?= (int)$sbr['id_pembelian'] ?>, '<?= htmlspecialchars(addslashes($sbr['label']), ENT_QUOTES) ?>', '<?= number_format($sbr['berat'], 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>')"
                                                    class="px-2 py-1 rounded-lg text-xs font-bold text-red-600 hover:text-red-800 bg-red-50 hover:bg-red-100 border border-red-200 transition cursor-pointer flex items-center gap-0.5"
                                                    title="Keluarkan sumber bahan ini dari batch">
                                                    <span class="material-symbols-outlined text-[14px]">delete</span>
                                                    <span>Hapus</span>
                                                </button>
                                            <?php elseif (($status_batch_aktif ?? 'berjalan') === 'closed'): ?>
                                                <span class="text-[10px] text-gray-400 italic">Terkunci</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="bg-purple-50/60 font-bold border-t border-purple-200 text-xs text-purple-950">
                            <tr>
                                <td colspan="3" class="px-4 py-3 text-right uppercase tracking-wider font-semibold text-[11px]">
                                    Total Akumulasi Bahan Mentah:
                                </td>
                                <td class="px-4 py-3 text-right font-mono font-extrabold text-sm text-gray-900">
                                    <?= number_format($total_berat_mentah_awal, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                                </td>
                                <td class="px-4 py-3 text-right font-mono text-xs text-purple-800">
                                    WAC: Rp <?= number_format($wac, 0, ',', '.') ?>
                                </td>
                                <td class="px-4 py-3 text-right font-mono font-extrabold text-sm text-purple-900">
                                    Rp <?= number_format($total_nilai_awal, 0, ',', '.') ?>
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <!-- Footer Modal -->
        <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between shrink-0">
            <div>
                <?php if (($status_batch_aktif ?? 'berjalan') !== 'closed'): ?>
                    <button type="button" onclick="closeDaftarSumberModal(); openTambahSumberModal();" class="text-xs font-bold text-emerald-700 hover:text-emerald-900 flex items-center gap-1 hover:underline cursor-pointer">
                        <span class="material-symbols-outlined text-sm">add_circle</span>
                        Tambah Sumber Bahan Lain
                    </button>
                <?php endif; ?>
            </div>
            <button type="button" onclick="closeDaftarSumberModal()" class="px-5 py-2 rounded-xl bg-gray-200 hover:bg-gray-300 text-gray-800 text-xs font-bold transition cursor-pointer">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- Modal Edit Berat Tertimbang Sumber Bahan -->
<div id="modalEditBeratSumber" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-[60] flex items-center justify-center p-4 hidden">
    <div class="bg-white rounded-2xl max-w-sm w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col animate-in fade-in zoom-in-95 duration-150">
        <div class="px-5 py-4 bg-blue-600 text-white flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-xl">scale</span>
                <h3 class="text-sm font-bold">Sesuaikan Berat Tertimbang</h3>
            </div>
            <button type="button" onclick="closeEditBeratSumberModal()" class="text-blue-200 hover:text-white transition cursor-pointer">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>
        <form action="" method="POST" class="p-5 space-y-4 text-xs">
            <input type="hidden" name="action" value="edit_berat_sumber_batch">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="id_pembelian_edit" id="edit_berat_id_pembelian" value="0">

            <div>
                <label class="block text-gray-600 font-semibold mb-1">Sumber Bahan:</label>
                <p id="edit_berat_sumber_label" class="font-bold text-gray-900 text-sm bg-gray-50 p-2.5 rounded-xl border border-gray-200">-</p>
            </div>
            <div>
                <label class="block text-gray-700 font-bold mb-1">Jumlah Berat Tertimbang (<?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>): <span class="text-red-500">*</span></label>
                <input type="text" name="berat_baru" id="edit_berat_input" required class="format-number w-full px-3.5 py-2.5 rounded-xl border border-gray-300 focus:ring-2 focus:ring-blue-500 font-bold text-sm text-gray-900">
                <p class="text-[10px] text-gray-400 mt-1">Masukkan berat aktual yang ditimbang untuk sub-batch ini.</p>
            </div>
            <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                <button type="button" onclick="closeEditBeratSumberModal()" class="px-3.5 py-2 rounded-xl border border-gray-200 font-semibold hover:bg-gray-50 text-gray-700 cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold transition shadow-2xs cursor-pointer">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================== -->
<!-- MODAL DAFTAR KARYAWAN & BIAYA TENAGA KERJA BATCH               -->
<!-- ============================================================== -->
<div id="modalDaftarKaryawanBatch" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-white rounded-2xl max-w-4xl w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col max-h-[90vh] animate-in fade-in zoom-in-95 duration-150">
        <!-- Header Modal -->
        <div class="px-6 py-4 bg-linear-to-r from-blue-700 to-indigo-800 text-white flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2.5">
                <span class="material-symbols-outlined text-2xl text-blue-200">badge</span>
                <div>
                    <h3 class="text-base font-bold">Rincian Biaya Tenaga Kerja (Karyawan)</h3>
                    <p class="text-xs text-blue-200 mt-1 flex items-center gap-1.5 flex-wrap">
                        <span class="inline-flex items-center gap-1 bg-blue-900/70 border border-blue-400/40 px-2 py-0.5 rounded text-white font-mono font-bold text-[11px]">
                            ID Batch: #<?= $id_pembelian ?>
                        </span>
                        <?php if (!empty($kode_produksi_batch)): ?>
                            <span>&bull;</span>
                            <span class="font-mono font-semibold text-white"><?= htmlspecialchars($kode_produksi_batch) ?></span>
                        <?php endif; ?>
                        <span>&bull;</span>
                        <span><?= count($detailKaryawanBatch) ?> Catatan Upah</span>
                    </p>
                </div>
            </div>
            <button type="button" onclick="closeDaftarKaryawanModal()" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center transition cursor-pointer">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>

        <!-- Body Modal -->
        <div class="p-6 overflow-y-auto space-y-4">
            <!-- Summary stats inside modal -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="p-3 bg-blue-50/60 rounded-xl border border-blue-100">
                    <p class="text-[11px] text-blue-600 font-semibold uppercase">Total Biaya Upah</p>
                    <p class="text-lg font-extrabold text-blue-900 mt-0.5">Rp <?= number_format($total_gaji_karyawan_batch, 0, ',', '.') ?></p>
                </div>
                <div class="p-3 bg-indigo-50/60 rounded-xl border border-indigo-100">
                    <p class="text-[11px] text-indigo-600 font-semibold uppercase">Jumlah Pekerja</p>
                    <p class="text-lg font-extrabold text-indigo-900 mt-0.5"><?= $uniqueWorkersCount ?: count($detailKaryawanBatch) ?> Orang</p>
                </div>
                <div class="p-3 bg-gray-50 rounded-xl border border-gray-200">
                    <p class="text-[11px] text-gray-500 font-semibold uppercase">Total Penugasan</p>
                    <p class="text-lg font-extrabold text-gray-800 mt-0.5"><?= count($detailKaryawanBatch) ?> Kali</p>
                </div>
            </div>

            <!-- Table of workers -->
            <div class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs">
                <div class="overflow-x-auto max-h-[50vh]">
                    <table class="w-full text-xs text-left">
                        <thead class="bg-gray-50 text-gray-600 uppercase text-[10px] font-bold border-b border-gray-200 sticky top-0 bg-opacity-95 backdrop-blur-xs">
                            <tr>
                                <th class="px-3 py-3 w-10 text-center">No</th>
                                <th class="px-3 py-3">Tanggal</th>
                                <th class="px-3 py-3">Nama Karyawan</th>
                                <th class="px-3 py-3">Tahap Produksi</th>
                                <th class="px-3 py-3">Tipe Upah</th>
                                <th class="px-4 py-3 text-right">Upah Diterima</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 bg-white">
                            <?php if (empty($detailKaryawanBatch)): ?>
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-gray-400 italic">
                                        Belum ada catatan upah karyawan pada batch ini.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php $noK = 1;
                                foreach ($detailKaryawanBatch as $dk): ?>
                                    <tr class="hover:bg-blue-50/40 transition">
                                        <td class="px-3 py-2.5 text-center text-gray-400 font-medium"><?= $noK++ ?></td>
                                        <td class="px-3 py-2.5 text-gray-600 whitespace-nowrap">
                                            <?= !empty($dk['tanggal']) ? date('d/m/Y', strtotime($dk['tanggal'])) : '-' ?>
                                        </td>
                                        <td class="px-3 py-2.5 font-bold text-gray-900 whitespace-nowrap">
                                            <?= htmlspecialchars($dk['nama_karyawan'] ?? 'Karyawan #' . ($dk['id_karyawan'] ?? '')) ?>
                                        </td>
                                        <td class="px-3 py-2.5">
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-gray-100 text-gray-800 border border-gray-200">
                                                <?= htmlspecialchars($dk['nama_tahap'] ?: 'Umum / Batch') ?>
                                            </span>
                                        </td>
                                        <td class="px-3 py-2.5 text-gray-600 capitalize">
                                            <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold <?= ($dk['tipe_gaji'] ?? '') === 'borongan' ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800' ?>">
                                                <?= htmlspecialchars($dk['tipe_gaji'] ?? 'Harian') ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-2.5 text-right font-mono font-bold text-blue-900 whitespace-nowrap">
                                            Rp <?= number_format((float)($dk['upah_diterima'] ?? 0), 0, ',', '.') ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="bg-gray-50 border-t-2 border-gray-200">
                            <tr>
                                <td colspan="5" class="px-4 py-3 text-right font-bold text-gray-700 uppercase tracking-wider text-[11px]">
                                    Total Upah Karyawan Batch:
                                </td>
                                <td class="px-4 py-3 text-right font-mono font-extrabold text-sm text-blue-900">
                                    Rp <?= number_format($total_gaji_karyawan_batch, 0, ',', '.') ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <!-- Footer Modal -->
        <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-end shrink-0">
            <button type="button" onclick="closeDaftarKaryawanModal()" class="px-5 py-2 rounded-xl bg-gray-200 hover:bg-gray-300 text-gray-800 text-xs font-bold transition cursor-pointer">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- Modal Rincian Catatan Produk Final -->
<div id="modalRincianProdukFinal" class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs z-[60] flex items-center justify-center p-4 hidden">
    <div class="bg-white rounded-2xl max-w-2xl w-full shadow-2xl border border-gray-100 overflow-hidden flex flex-col animate-in fade-in zoom-in-95 duration-150 max-h-[85vh]">
        <div class="px-5 py-4 bg-emerald-600 text-white flex items-center justify-between shrink-0">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-xl">list_alt</span>
                <h3 id="modalRincianProdukTitle" class="text-sm font-bold">Rincian Log Hasil Akhir</h3>
            </div>
            <button type="button" onclick="closeModalRincianProduk()" class="text-emerald-200 hover:text-white transition cursor-pointer">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>
        <div class="p-5 overflow-y-auto flex-1">
            <div id="modalRincianProdukContent">
                <!-- Diisi via JavaScript -->
            </div>
        </div>
        <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-100 flex justify-end shrink-0">
            <button type="button" onclick="closeModalRincianProduk()" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-xl text-xs font-bold transition cursor-pointer">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- Form Tersembunyi untuk Hapus Sumber Bahan dari Batch -->
<form id="formHapusSumberBatch" action="" method="POST" class="hidden">
    <input type="hidden" name="action" value="hapus_sumber_batch">
    <input type="hidden" name="id_pembelian_hapus" id="hapus_sumber_pa_id" value="">
    <input type="hidden" name="id_pembelian_current" value="<?= $id_pembelian ?>">
    <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
    <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">
</form>

<!-- Form Tersembunyi untuk Hapus Pengeluaran Lain -->
<form id="formHapusPengeluaranLain" action="" method="POST" class="hidden">
    <input type="hidden" name="action" value="hapus_pengeluaran_lain">
    <input type="hidden" name="id" id="deletePlId">
    <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
    <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
</form>

<!-- SweetAlert2 CDN untuk dialog konfirmasi -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
    function toggleSelectAllKaryawanTahap(prefix) {
        const checkboxes = document.querySelectorAll(`.chk-karyawan-tahap-${prefix}`);
        if (checkboxes.length === 0) return;
        const allChecked = Array.from(checkboxes).every(cb => cb.checked);
        checkboxes.forEach(cb => cb.checked = !allChecked);
    }
    // Format number helper
    function formatNumber(num) {
        if (num === null || num === undefined || num === '') return '0';
        let str = num.toString().trim();
        let parts = str.split('.');
        if (parts.length > 1 && parts[1].length !== 3) {
            let intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ".");
            return intPart + ',' + parts[1];
        }
        let commaParts = str.split(',');
        let intPart = commaParts[0].replace(/\D/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        if (commaParts.length > 1) {
            return intPart + ',' + commaParts[1].replace(/\D/g, '').substring(0, 2);
        }
        return intPart || '0';
    }

    function unformatNumber(str) {
        if (str === null || str === undefined) return '';
        let s = str.toString().trim();
        return s.replace(/\./g, "").replace(',', '.');
    }

    function parseNum(val) {
        if (val === null || val === undefined) return 0;
        let str = val.toString().trim();
        if (str === '') return 0;
        let clean = str.replace(/\./g, '').replace(',', '.');
        let num = parseFloat(clean);
        return isNaN(num) ? 0 : num;
    }

    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('format-number')) {
            let val = e.target.value;
            if (val === '') return;
            let parts = val.split(',');
            let rawInt = parts[0].replace(/\./g, '').replace(/\D/g, '');
            if (rawInt === '' && parts.length > 1) {
                rawInt = '0';
            }
            if (rawInt !== '') {
                let formatted = rawInt.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
                if (parts.length > 1) {
                    let dec = parts[1].replace(/\D/g, '').substring(0, 2);
                    e.target.value = formatted + ',' + dec;
                } else if (val.endsWith(',')) {
                    e.target.value = formatted + ',';
                } else {
                    e.target.value = formatted;
                }
            } else {
                e.target.value = '';
            }
        }
    });

    const currentIdBahan = <?= (int)($groupInfo['id_bahan'] ?? 1) ?>;

    // ----------------------------------------------------
    // Modal + Produksi Handlers
    // ----------------------------------------------------
    function toggleJenisPekerjaanProduksi(val) {
        const box = document.getElementById('box_pilihan_borongan');
        const selPf = document.getElementById('mp_id_packing_fee');
        const lblHarian = document.getElementById('label_radio_harian');
        const lblBorongan = document.getElementById('label_radio_borongan');
        if (!box) return;

        if (val === 'borongan') {
            box.classList.remove('hidden');
            if (selPf) selPf.required = true;
            if (lblBorongan) {
                lblBorongan.classList.add('border-amber-400', 'bg-amber-50/50');
                lblBorongan.classList.remove('border-gray-200', 'bg-white');
            }
            if (lblHarian) {
                lblHarian.classList.remove('border-blue-400', 'bg-blue-50/50');
                lblHarian.classList.add('border-gray-200', 'bg-white');
            }
        } else {
            box.classList.add('hidden');
            if (selPf) {
                selPf.required = false;
                selPf.value = '';
            }
            if (lblHarian) {
                lblHarian.classList.add('border-blue-400', 'bg-blue-50/50');
                lblHarian.classList.remove('border-gray-200', 'bg-white');
            }
            if (lblBorongan) {
                lblBorongan.classList.remove('border-amber-400', 'bg-amber-50/50');
                lblBorongan.classList.add('border-gray-200', 'bg-white');
            }
        }
    }

    // ----------------------------------------------------
    // Output Dinamis Handlers (Bisa > 1 Output)
    // ----------------------------------------------------
    function tambahBarisOutput(prefix, data = null) {
        const container = document.getElementById('container_output_' + prefix);
        const template = document.getElementById('tpl_output_row');
        if (!container || !template) return;

        const clone = template.content.cloneNode(true);
        const row = clone.querySelector('.output-item-row');
        const btnHapus = clone.querySelector('.btn-hapus-output');
        const inputBerat = clone.querySelector('.output-berat-input');
        const selectTujuan = clone.querySelector('.output-tujuan-select');
        const inputKet = clone.querySelector('.output-keterangan-input');

        if (btnHapus) {
            btnHapus.onclick = function() {
                hapusBarisOutput(this, prefix);
            };
        }

        if (inputBerat) {
            inputBerat.oninput = function() {
                hitungTotalOutput(prefix);
            };
        }

        if (data) {
            if (data.berat_keluar) {
                const num = parseFloat(data.berat_keluar);
                inputBerat.value = num > 0 ? formatNumber(Math.round(num)) : '';
            }
            if (data.tipe_tujuan === 'produk' && data.id_hasil_produksi) {
                selectTujuan.value = 'produk_' + data.id_hasil_produksi;
            } else if (data.tipe_tujuan === 'wadah' && data.id_wadah_tujuan) {
                selectTujuan.value = 'wadah_' + data.id_wadah_tujuan;
            } else if (parseInt(data.id_hasil_produksi || 0) > 0) {
                selectTujuan.value = 'produk_' + data.id_hasil_produksi;
            } else if (parseInt(data.id_wadah_tujuan || 0) > 0) {
                if (selectTujuan.querySelector(`option[value="wadah_${data.id_wadah_tujuan}"]`)) {
                    selectTujuan.value = 'wadah_' + data.id_wadah_tujuan;
                } else {
                    selectTujuan.value = data.id_wadah_tujuan;
                }
            } else {
                selectTujuan.value = '0';
            }
            if (data.keterangan) {
                inputKet.value = data.keterangan;
            }
        }

        container.appendChild(row);
        renumberBarisOutput(prefix);
        hitungTotalOutput(prefix);
    }

    function hapusBarisOutput(btn, prefix) {
        const container = document.getElementById('container_output_' + prefix);
        if (!container) return;
        const row = btn.closest('.output-item-row');
        if (row) {
            row.remove();
            renumberBarisOutput(prefix);
            hitungTotalOutput(prefix);
        }
    }

    function renumberBarisOutput(prefix) {
        const container = document.getElementById('container_output_' + prefix);
        if (!container) return;
        const rows = container.querySelectorAll('.output-item-row');
        rows.forEach((r, idx) => {
            const badge = r.querySelector('.output-index-badge');
            const title = r.querySelector('.output-title-text');
            const btnHapus = r.querySelector('.btn-hapus-output');
            if (badge) badge.textContent = (idx + 1);
            if (title) title.textContent = 'Output #' + (idx + 1);
            if (btnHapus) {
                if (rows.length > 1) {
                    btnHapus.classList.remove('hidden');
                } else {
                    btnHapus.classList.add('hidden');
                }
            }
        });
    }

    function hitungTotalOutput(prefix) {
        const container = document.getElementById('container_output_' + prefix);
        if (!container) return;
        const inputs = container.querySelectorAll('.output-berat-input');
        let total = 0;
        inputs.forEach(inp => {
            if (inp.value) total += parseNum(inp.value);
        });

        const badge = document.getElementById(prefix + '_total_output_badge');
        const hiddenBk = document.getElementById(prefix + '_berat_keluar');
        const sat = typeof SATUAN_PRODUKSI !== 'undefined' ? SATUAN_PRODUKSI : 'Kg';

        if (badge) badge.textContent = `${formatNumber(Math.round(total))} ${sat}`;
        if (hiddenBk) hiddenBk.value = total > 0 ? formatNumber(Math.round(total)) : '';

        if (prefix === 'mp') {
            if (typeof updateLiveSummary === 'function') updateLiveSummary();
        } else if (prefix === 'edit') {
            if (typeof updateEditLiveSusut === 'function') updateEditLiveSusut();
        }
    }

    function openProduksiModal() {
        const rHarian = document.getElementById('mp_jp_harian');
        if (rHarian) {
            rHarian.checked = true;
            toggleJenisPekerjaanProduksi('harian');
        }
        const form = document.getElementById('formProduksiHarian');
        if (form) form.dataset.bypassStokWarning = 'false';

        // Pastikan container_output_mp minimal punya 1 baris
        const cMp = document.getElementById('container_output_mp');
        if (cMp && cMp.querySelectorAll('.output-item-row').length === 0) {
            tambahBarisOutput('mp');
        }

        // Reset checkbox karyawan tahap agar modal mulai dalam keadaan bersih
        document.querySelectorAll('.chk-karyawan-tahap-mp').forEach(cb => cb.checked = false);

        document.getElementById('modalProduksiHarian').classList.remove('hidden');
        updateLiveSummary();
        checkTahapBahanTambahanStok();
        setTimeout(() => {
            const el = document.getElementById('mp_nama_tahap');
            if (el) el.focus();
        }, 100);
    }

    function closeProduksiModal() {
        document.getElementById('modalProduksiHarian').classList.add('hidden');
    }

    function setTahapProduksi(nama) {
        const sel = document.getElementById('mp_nama_tahap');
        if (sel) {
            sel.value = nama;
            handleSelectTahap(sel);
        }
    }

    function handleSelectTahap(sel) {
        if (sel.value === '__tambah_baru__') {
            sel.value = '';
            openKelolaTahapModal();
            return;
        }
        loadResepTahap(sel.value);
        checkTahapBahanTambahanStok();
    }

    // ----------------------------------------------------
    // Validasi Realtime Ketersediaan Stok Bahan Tambahan
    // ----------------------------------------------------
    function checkTahapBahanTambahanStok() {
        const notifEl = document.getElementById('mp_notif_bahan_tambahan');
        const form = document.getElementById('formProduksiHarian');
        if (form) form.dataset.hasDeficientBt = 'false';
        if (!notifEl) return;

        const selTahap = document.getElementById('mp_nama_tahap');
        const tahap = selTahap ? selTahap.value.trim() : '';

        if (!tahap || tahap === '__tambah_baru__') {
            notifEl.classList.add('hidden');
            notifEl.innerHTML = '';
            return;
        }

        const resepData = (typeof MAP_TAHAP_RESEP !== 'undefined' && MAP_TAHAP_RESEP) ? MAP_TAHAP_RESEP[tahap] : null;
        let items = [];

        if (resepData) {
            if (Array.isArray(resepData)) {
                items = resepData;
            } else if (typeof resepData === 'object' && Array.isArray(resepData.items)) {
                items = resepData.items;
            }
        }

        if (!items || items.length === 0) {
            notifEl.classList.add('hidden');
            notifEl.innerHTML = '';
            return;
        }

        // Ambil berat masuk untuk simulasi kebutuhan bahan
        const inputBm = document.getElementById('mp_berat_masuk');
        let beratMasuk = 0;
        if (inputBm && inputBm.value) {
            beratMasuk = parseNum(inputBm.value);
        }

        let hasDeficient = false;
        let itemsHtml = '';
        let totalDeficientCount = 0;

        items.forEach(it => {
            const bId = it.id || it.id_bahan_tambahan;
            const bt = (typeof LIST_BAHAN_TAMBAHAN !== 'undefined' && Array.isArray(LIST_BAHAN_TAMBAHAN)) ?
                LIST_BAHAN_TAMBAHAN.find(b => parseInt(b.id) === parseInt(bId)) :
                null;

            const namaBahan = bt ? bt.nama_bahan : `Bahan #${bId}`;
            const satuan = bt ? bt.satuan : 'Kg';
            const stokTersedia = bt ? parseFloat(bt.jumlah_berat || 0) : 0;
            const stokMin = bt ? parseFloat(bt.stok_minimum || 0) : 0;
            const tipe = it.tipe || 'persen';
            const nilai = parseFloat(it.nilai || 0);

            let qtyDibutuhkan = 0;
            let rumusText = `${nilai}%`;
            if (tipe === 'satuan' && it.basis_utama) {
                const itBasis = parseFloat(it.basis_utama) || 1000;
                rumusText = `${nilai.toLocaleString('id-ID')} ${satuan}`;
                if (beratMasuk > 0) {
                    qtyDibutuhkan = (beratMasuk / itBasis) * nilai;
                } else {
                    qtyDibutuhkan = nilai;
                }
            } else {
                rumusText = `${nilai}%`;
                if (beratMasuk > 0) {
                    qtyDibutuhkan = (nilai / 100.0) * beratMasuk;
                }
            }

            const isOutOfStock = (stokTersedia <= 0);
            const isUnderNeeded = (beratMasuk > 0 && stokTersedia < qtyDibutuhkan);
            const isKurang = isOutOfStock || isUnderNeeded;
            const isNearMin = (!isKurang && stokMin > 0 && (stokTersedia - qtyDibutuhkan) <= stokMin);

            if (isKurang) {
                hasDeficient = true;
                totalDeficientCount++;
            }

            const fmtStok = stokTersedia.toLocaleString('id-ID', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            });
            const fmtButuh = qtyDibutuhkan.toLocaleString('id-ID', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            });
            const selisihKurang = (qtyDibutuhkan - stokTersedia).toLocaleString('id-ID', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            });

            let statusBadge = '';
            let itemBg = '';
            if (isOutOfStock) {
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-red-600 text-white font-extrabold text-[10px]">Stok Habis (0 ${satuan})</span>`;
                itemBg = 'bg-red-50/90 border-red-200 text-red-900';
            } else if (isUnderNeeded) {
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-red-600 text-white font-extrabold text-[10px]">Kurang ${selisihKurang} ${satuan}</span>`;
                itemBg = 'bg-red-50/90 border-red-200 text-red-900';
            } else if (isNearMin) {
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-amber-200 text-amber-900 font-bold text-[10px]">Sisa Menipis</span>`;
                itemBg = 'bg-amber-50/80 border-amber-200 text-amber-900';
            } else {
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold text-[10px]">Stok Cukup ✅</span>`;
                itemBg = 'bg-white border-emerald-200 text-gray-800';
            }

            const escNama = typeof escapeHtml === 'function' ? escapeHtml(namaBahan) : namaBahan;

            itemsHtml += `
                <div class="p-2 rounded-xl border flex flex-col sm:flex-row sm:items-center justify-between gap-1.5 ${itemBg} shadow-2xs">
                    <div class="flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full ${isKurang ? 'bg-red-500 animate-ping' : (isNearMin ? 'bg-amber-500' : 'bg-emerald-500')} shrink-0"></span>
                        <div>
                            <span class="font-bold text-xs">${escNama}</span>
                            <span class="text-[10px] text-gray-500 ml-1">(${rumusText})</span>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 text-[11px] self-end sm:self-auto">
                        ${beratMasuk > 0 ? `<span class="font-semibold text-gray-600">Butuh: <strong>${fmtButuh} ${satuan}</strong></span> • ` : ''}
                        <span class="text-gray-600">Stok Gudang: <strong class="${isKurang ? 'text-red-700 underline font-extrabold' : 'text-emerald-700'}">${fmtStok} ${satuan}</strong></span>
                        ${statusBadge}
                    </div>
                </div>
            `;
        });

        if (form) form.dataset.hasDeficientBt = hasDeficient ? 'true' : 'false';

        const escTahap = typeof escapeHtml === 'function' ? escapeHtml(tahap) : tahap;

        if (hasDeficient) {
            notifEl.className = 'mt-3 p-3.5 bg-red-50 border-2 border-red-300 rounded-2xl shadow-xs space-y-2.5 transition';
            notifEl.innerHTML = `
                <div class="flex items-start gap-2.5">
                    <div class="p-1.5 bg-red-600 text-white rounded-lg shrink-0 mt-0.5 shadow-2xs">
                        <span class="material-symbols-outlined text-base">warning</span>
                    </div>
                    <div class="flex-1">
                        <h5 class="text-xs font-bold text-red-950 flex items-center justify-between">
                            <span>Peringatan: Stok Bahan Tambahan Kurang!</span>
                            <span class="text-[10px] bg-red-200 text-red-900 px-2 py-0.5 rounded-full font-bold">${totalDeficientCount} Bahan Kurang</span>
                        </h5>
                        <p class="text-[11px] text-red-700 mt-0.5 leading-snug">
                            Tahap <strong>${escTahap}</strong> membutuhkan bahan tambahan dari Tabel 2 yang saat ini stoknya tidak mencukupi di gudang. Silakan tambah stok terlebih dahulu agar pencatatan tidak terhambat.
                        </p>
                    </div>
                </div>
                <div class="space-y-1.5 pt-1 border-t border-red-200/80">
                    ${itemsHtml}
                </div>
            `;
            notifEl.classList.remove('hidden');
        } else {
            notifEl.className = 'mt-3 p-3 bg-emerald-50/90 border border-emerald-300 rounded-2xl shadow-xs space-y-2 transition';
            notifEl.innerHTML = `
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-emerald-600 text-base">check_circle</span>
                        <span class="text-xs font-bold text-emerald-950">Standar Bahan Tambahan Otomatis (${escTahap})</span>
                    </div>
                    <span class="text-[10px] font-bold text-emerald-800 bg-emerald-200/80 px-2 py-0.5 rounded-full">Semua Stok Tersedia ✅</span>
                </div>
                <div class="space-y-1.5 pt-1 border-t border-emerald-200">
                    ${itemsHtml}
                </div>
            `;
            notifEl.classList.remove('hidden');
        }
    }

    function validateProduksiForm(e, form) {
        if (form.dataset.bypassStokWarning === 'true') {
            return true;
        }
        const hasKurang = form.dataset.hasDeficientBt === 'true';
        if (hasKurang) {
            e.preventDefault();
            const namaTahap = document.getElementById('mp_nama_tahap')?.value || '';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Stok Bahan Tambahan Kurang!',
                    html: `Stok bahan tambahan untuk tahap <strong>${namaTahap}</strong> di Tabel 2 tidak mencukupi atau habis.<br><br><span class="text-xs text-red-600">Catatan: Jika dilanjutkan, server akan membatalkan transaksi agar tidak terjadi stok minus.</span><br><br>Apakah Anda tetap ingin mencoba menyimpan?`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d97706',
                    cancelButtonColor: '#6b7280',
                    confirmButtonText: 'Tetap Coba Simpan',
                    cancelButtonText: 'Batal & Cek Stok'
                }).then(result => {
                    if (result.isConfirmed) {
                        form.dataset.bypassStokWarning = 'true';
                        form.submit();
                    }
                });
                return false;
            } else {
                if (confirm(`Peringatan: Stok bahan tambahan untuk tahap "${namaTahap}" tidak mencukupi di Tabel 2. Tetap lanjutkan?`)) {
                    form.dataset.bypassStokWarning = 'true';
                    form.submit();
                    return true;
                }
                return false;
            }
        }
        return true;
    }

    function toggleSumberBahan(val) {
        const boxWadah = document.getElementById('box_wadah_asal');
        if (val === 'wadah') {
            boxWadah.classList.remove('hidden');
        } else {
            boxWadah.classList.add('hidden');
            document.getElementById('mp_id_wadah_asal').value = '0';
            document.getElementById('mp_info_stok_tersedia').classList.add('hidden');
        }
    }

    function handlePilihWadahAsal(sel) {
        const opt = sel.options[sel.selectedIndex];
        const stokInfo = document.getElementById('mp_info_stok_tersedia');
        const inputMasuk = document.getElementById('mp_berat_masuk');
        if (sel.value > 0 && opt) {
            const stok = parseFloat(opt.dataset.stok || 0);
            const namaWadah = opt.dataset.nama || opt.text;
            if (stok > 0) {
                stokInfo.innerHTML = `💡 Stok tersedia di wadah ini: <strong>${formatNumber(Math.floor(stok))} Kg</strong>.`;
                stokInfo.className = 'text-[11px] p-2.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 leading-relaxed';
                if (!inputMasuk.value) {
                    inputMasuk.value = formatNumber(Math.floor(stok));
                    recalculateAllBahanTambahan();
                }
            } else {
                stokInfo.innerHTML = `⚠️ <strong class="text-amber-900">Stok wadah ini kosong (0 Kg).</strong>`;
                stokInfo.className = 'text-[11px] p-2.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 leading-relaxed';
                inputMasuk.value = '';
                recalculateAllBahanTambahan();
            }
            stokInfo.classList.remove('hidden');
        } else {
            stokInfo.classList.add('hidden');
        }
    }

    // ----------------------------------------------------
    // Simpan Aktivitas & Langsung Buka Karyawan Tahap
    // ----------------------------------------------------
    function simpanDanBukaKaryawan(btn) {
        const form = btn.closest('form');
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }
        let inputFlag = form.querySelector('input[name="redirect_to_karyawan"]');
        if (!inputFlag) {
            inputFlag = document.createElement('input');
            inputFlag.type = 'hidden';
            inputFlag.name = 'redirect_to_karyawan';
            form.appendChild(inputFlag);
        }
        inputFlag.value = '1';

        if (form.dataset.hasDeficientBt === 'true' && form.dataset.bypassStokWarning !== 'true') {
            const namaTahap = document.getElementById('mp_nama_tahap')?.value || '';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Stok Bahan Tambahan Kurang!',
                    html: `Stok bahan tambahan untuk tahap <strong>${namaTahap}</strong> di Tabel 2 tidak mencukupi atau habis.<br><br>Apakah Anda tetap ingin mencoba menyimpan?`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d97706',
                    cancelButtonColor: '#6b7280',
                    confirmButtonText: 'Tetap Coba Simpan',
                    cancelButtonText: 'Batal & Cek Stok'
                }).then(result => {
                    if (result.isConfirmed) {
                        form.dataset.bypassStokWarning = 'true';
                        form.submit();
                    }
                });
                return;
            }
        }
        form.submit();
    }

    // ----------------------------------------------------
    // Modal Kelola Tahapan Proses Handlers (AJAX CRUD)
    // ----------------------------------------------------
    function openKelolaTahapModal() {
        document.getElementById('modalKelolaTahap').classList.remove('hidden');
        document.getElementById('alert_kelola_tahap').classList.add('hidden');
        document.getElementById('input_nama_tahap_baru').value = '';
        fetchTahapList();
        setTimeout(() => document.getElementById('input_nama_tahap_baru').focus(), 100);
    }

    function closeKelolaTahapModal() {
        document.getElementById('modalKelolaTahap').classList.add('hidden');
    }

    function fetchTahapList(selectNewNama = null) {
        const container = document.getElementById('listTahapContainer');
        container.innerHTML = '<div class="p-4 text-center text-xs text-gray-400 italic">Memuat daftar tahap...</div>';

        fetch(`ajax-tahap.php?action=list&id_bahan=${currentIdBahan}`)
            .then(r => r.json())
            .then(res => {
                if (res.success && res.data) {
                    renderTahapList(res.data);
                    updateTahapDropdown(res.data, selectNewNama);
                } else {
                    container.innerHTML = '<div class="p-4 text-center text-xs text-red-500">Gagal memuat tahapan.</div>';
                }
            })
            .catch(() => {
                container.innerHTML = '<div class="p-4 text-center text-xs text-red-500">Kesalahan jaringan.</div>';
            });
    }

    function formatResepBadgesHtml(resepItems) {
        if (!resepItems || !Array.isArray(resepItems) || resepItems.length === 0) {
            return '<span class="text-[10px] text-gray-400 italic bg-gray-100 px-2 py-0.5 rounded-md">Tanpa bahan tambahan</span>';
        }
        return resepItems.map(item => {
            const bId = item.id || item.id_bahan_tambahan;
            const bObj = (typeof LIST_BAHAN_TAMBAHAN !== 'undefined') ? LIST_BAHAN_TAMBAHAN.find(x => x.id == bId) : null;
            const namaBhn = bObj ? bObj.nama_bahan : `Bahan #${bId}`;
            const satuan = bObj ? bObj.satuan : 'satuan';
            const takaranText = (item.tipe === 'satuan') ? `${item.nilai} ${satuan}` : `${item.nilai}%`;
            return `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-300">
                🧪 ${escapeHtml(namaBhn)} (${takaranText})
            </span>`;
        }).join(' ');
    }

    function toggleResepAccordion(idTahap) {
        const panel = document.getElementById(`resep_panel_${idTahap}`);
        const icon = document.getElementById(`icon_accordion_${idTahap}`);
        if (!panel) return;
        if (panel.classList.contains('hidden')) {
            panel.classList.remove('hidden');
            if (icon) icon.textContent = 'expand_less';
        } else {
            panel.classList.add('hidden');
            if (icon) icon.textContent = 'expand_more';
        }
    }

    function initResepRowsForTahap(idTahap, items) {
        const container = document.getElementById(`resep_rows_${idTahap}`);
        const emptyNotice = document.getElementById(`empty_resep_notice_${idTahap}`);
        if (!container) return;
        container.innerHTML = '';

        if (!items || items.length === 0) {
            if (emptyNotice) emptyNotice.classList.remove('hidden');
            return;
        }

        if (emptyNotice) emptyNotice.classList.add('hidden');
        items.forEach(it => {
            tambahRowResepTahap(idTahap, it);
        });
    }

    function tambahRowResepTahap(idTahap, data = null) {
        const container = document.getElementById(`resep_rows_${idTahap}`);
        const emptyNotice = document.getElementById(`empty_resep_notice_${idTahap}`);
        if (!container) return;
        if (emptyNotice) emptyNotice.classList.add('hidden');

        const defaultId = data ? (data.id || data.id_bahan_tambahan) : '';
        const defaultNilai = (data && data.nilai !== undefined) ? data.nilai : '';

        let optHtml = '<option value="">-- Pilih Bahan Tambahan --</option>';
        if (typeof LIST_BAHAN_TAMBAHAN !== 'undefined' && Array.isArray(LIST_BAHAN_TAMBAHAN)) {
            LIST_BAHAN_TAMBAHAN.forEach(b => {
                const isSel = (defaultId == b.id) ? 'selected' : '';
                optHtml += `<option value="${b.id}" data-satuan="${escapeHtml(b.satuan)}" ${isSel}>${escapeHtml(b.nama_bahan)} (${escapeHtml(b.satuan)})</option>`;
            });
        }

        const rowId = `tr_resep_${idTahap}_${Date.now()}_${Math.floor(Math.random() * 1000)}`;
        const rowHtml = `
            <div id="${rowId}" class="tr-resep-item p-2.5 bg-white border border-amber-200 rounded-xl flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 shadow-2xs">
                <input type="hidden" class="tr-resep-tipe" value="persen">
                <!-- Dropdown Bahan -->
                <div class="flex-1 w-full">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-0.5">Bahan Tambahan</label>
                    <select class="tr-resep-id w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs font-semibold text-gray-800 bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none" required>
                        ${optHtml}
                    </select>
                </div>

                <!-- Input Nilai Persentase -->
                <div class="w-full sm:w-36">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-0.5">Persentase (%)</label>
                    <div class="relative">
                        <input type="number" step="any" min="0" value="${defaultNilai}" placeholder="Contoh: 5" required
                            class="tr-resep-nilai w-full px-2.5 py-1.5 pr-8 border border-gray-300 rounded-lg text-xs font-extrabold text-gray-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        <span class="absolute right-2.5 top-1.5 text-xs font-bold text-amber-700">%</span>
                    </div>
                </div>

                <!-- Tombol Hapus Baris -->
                <div class="self-end sm:self-center pt-2 sm:pt-4">
                    <button type="button" onclick="hapusRowResepTahap('${rowId}', ${idTahap})" class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition cursor-pointer" title="Hapus baris">
                        <span class="material-symbols-outlined text-base">delete</span>
                    </button>
                </div>
            </div>
        `;

        container.insertAdjacentHTML('beforeend', rowHtml);
    }

    function hapusRowResepTahap(rowId, idTahap) {
        const el = document.getElementById(rowId);
        if (el) el.remove();
        const container = document.getElementById(`resep_rows_${idTahap}`);
        const emptyNotice = document.getElementById(`empty_resep_notice_${idTahap}`);
        if (container && container.children.length === 0 && emptyNotice) {
            emptyNotice.classList.remove('hidden');
        }
    }

    function saveStandarResepTahap(idTahap, namaTahap) {
        const container = document.getElementById(`resep_rows_${idTahap}`);
        const alertBox = document.getElementById(`alert_resep_${idTahap}`);
        const btn = document.getElementById(`btn_save_resep_${idTahap}`);
        if (!container) return;

        const rows = container.querySelectorAll('.tr-resep-item');
        const resepData = [];
        let isValid = true;

        rows.forEach(r => {
            const bId = parseInt(r.querySelector('.tr-resep-id').value);
            const inputTipe = r.querySelector('.tr-resep-tipe');
            const tipe = inputTipe ? inputTipe.value : 'persen';
            const nilai = parseFloat(r.querySelector('.tr-resep-nilai').value);

            if (!bId) {
                alert('Silakan pilih Bahan Tambahan pada setiap baris yang ditambahkan.');
                isValid = false;
                return;
            }
            if (isNaN(nilai) || nilai <= 0) {
                alert('Nilai persentase bahan tambahan harus lebih besar dari 0.');
                isValid = false;
                return;
            }
            resepData.push({
                id: bId,
                tipe: tipe,
                nilai: nilai
            });
        });

        if (!isValid) return;

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="material-symbols-outlined text-sm animate-spin">sync</span> Menyimpan...';
        }

        const fd = new FormData();
        fd.append('action', 'save_resep');
        fd.append('id_tahap', idTahap);
        fd.append('resep', JSON.stringify(resepData));

        fetch('ajax-tahap.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<span class="material-symbols-outlined text-sm">save</span> 💾 Simpan Standar Bahan Tahap';
                }
                if (res.success) {
                    // Update MAP_TAHAP_RESEP global
                    MAP_TAHAP_RESEP[namaTahap] = resepData;
                    checkTahapBahanTambahanStok();

                    // Update badge tampilan pada kartu tahap
                    const badgeContainer = document.getElementById(`tahap_badges_${idTahap}`);
                    if (badgeContainer) {
                        badgeContainer.innerHTML = formatResepBadgesHtml(resepData);
                    }

                    // Tampilkan notifikasi sukses
                    if (alertBox) {
                        alertBox.className = 'p-2.5 rounded-lg text-xs font-semibold bg-green-50 text-green-700 border border-green-200 block';
                        alertBox.textContent = `Standar bahan tambahan untuk tahap "${namaTahap}" berhasil disimpan! Takaran persentase otomatis terpasang ke seluruh batch produksi.`;
                        setTimeout(() => alertBox.classList.add('hidden'), 4000);
                    }
                } else {
                    if (alertBox) {
                        alertBox.className = 'p-2.5 rounded-lg text-xs font-semibold bg-red-50 text-red-700 border border-red-200 block';
                        alertBox.textContent = res.message || 'Gagal menyimpan standar bahan tambahan.';
                    }
                }
            })
            .catch(() => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<span class="material-symbols-outlined text-sm">save</span> 💾 Simpan Standar Bahan Tahap';
                }
                alert('Terjadi kesalahan jaringan.');
            });
    }

    function renderTahapList(list) {
        const container = document.getElementById('listTahapContainer');
        if (list.length === 0) {
            container.innerHTML = '<div class="p-4 text-center text-xs text-gray-400 italic">Belum ada tahap pengerjaan.</div>';
            return;
        }

        // Simpan resep ke MAP_TAHAP_RESEP agar selalu sinkron lintas sesi
        list.forEach(t => {
            if (t.nama_proses) {
                MAP_TAHAP_RESEP[t.nama_proses] = Array.isArray(t.resep) ? t.resep : [];
            }
        });

        container.innerHTML = list.map((t, idx) => {
            const resepItems = Array.isArray(t.resep) ? t.resep : [];
            const resepBadgesHtml = formatResepBadgesHtml(resepItems);

            return `
            <div class="bg-white border border-gray-200 rounded-xl overflow-hidden shadow-2xs transition hover:border-blue-300" id="tahap_card_${t.id}">
                <!-- Row Baris Utama Tahap -->
                <div class="flex items-center justify-between p-3.5 gap-2 bg-white" id="tahap_row_${t.id}">
                    <div class="flex items-center gap-3 flex-1 min-w-0" id="tahap_view_${t.id}">
                        <span class="w-6 h-6 rounded-full bg-blue-100 text-blue-700 text-xs font-extrabold flex items-center justify-center shrink-0">
                            ${idx + 1}
                        </span>
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-sm font-bold text-gray-900" id="tahap_nama_${t.id}">${escapeHtml(t.nama_proses)}</span>
                                <div id="tahap_badges_${t.id}" class="flex items-center gap-1 flex-wrap">
                                    ${resepBadgesHtml}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Form Edit Inline Nama Tahap -->
                    <div class="hidden flex items-center gap-1.5 flex-1 mr-2" id="tahap_edit_form_${t.id}">
                        <input type="text" id="tahap_input_edit_${t.id}" value="${escapeHtml(t.nama_proses)}"
                            class="w-full px-2.5 py-1.5 text-xs border border-blue-400 rounded-lg font-bold focus:outline-none">
                        <button type="button" onclick="saveEditTahap(${t.id})" class="p-1.5 rounded bg-blue-600 text-white hover:bg-blue-700 text-xs" title="Simpan Nama">
                            <span class="material-symbols-outlined text-sm">check</span>
                        </button>
                        <button type="button" onclick="cancelEditTahap(${t.id})" class="p-1.5 rounded bg-gray-200 text-gray-600 hover:bg-gray-300 text-xs" title="Batal">
                            <span class="material-symbols-outlined text-sm">close</span>
                        </button>
                    </div>

                    <!-- Tombol Aksi Tahap -->
                    <div class="flex items-center gap-1.5 shrink-0">
                        <!-- Tombol Atur Bahan Tambahan (Accordion Toggle) -->
                        <button type="button" onclick="toggleResepAccordion(${t.id})" id="btn_toggle_resep_${t.id}"
                            class="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-bold rounded-lg border border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100 transition shadow-2xs cursor-pointer">
                            <span class="material-symbols-outlined text-sm text-amber-700">science</span>
                            <span>🧪 Atur Bahan Tambahan</span>
                            <span class="material-symbols-outlined text-sm transition-transform" id="icon_accordion_${t.id}">expand_more</span>
                        </button>

                        <button type="button" onclick="startEditTahap(${t.id})" class="p-1.5 text-gray-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg" title="Ubah Nama">
                            <span class="material-symbols-outlined text-base">edit</span>
                        </button>
                        <button type="button" onclick="deleteTahap(${t.id}, '${escapeHtml(t.nama_proses)}')" class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg" title="Hapus Tahap">
                            <span class="material-symbols-outlined text-base">delete</span>
                        </button>
                    </div>
                </div>

                <!-- Panel Accordion Atur Bahan Tambahan (Resep Default) -->
                <div id="resep_panel_${t.id}" class="hidden border-t border-amber-200 bg-amber-50/50 p-4 space-y-3">
                    <div class="flex items-center justify-between pb-2 border-b border-amber-200/80">
                        <div>
                            <h5 class="text-xs font-extrabold text-amber-950 flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-sm text-amber-700">tune</span>
                                Standar Bahan Tambahan untuk Tahap: <span class="text-blue-700 font-bold">${escapeHtml(t.nama_proses)}</span>
                            </h5>
                            <p class="text-[11px] text-amber-800">
                                Takaran persentase (%) bahan tambahan di bawah akan otomatis dikali dengan berat bahan utama dan memotong stok gudang secara proporsional.
                            </p>
                        </div>
                        <button type="button" onclick="tambahRowResepTahap(${t.id})"
                            class="px-2.5 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-bold transition shadow-2xs inline-flex items-center gap-1 shrink-0 cursor-pointer">
                            + Tambah Bahan
                        </button>
                    </div>

                    <div id="alert_resep_${t.id}" class="hidden p-2.5 rounded-lg text-xs font-semibold"></div>

                    <!-- Container Baris Bahan Tambahan Tahap -->
                    <div id="resep_rows_${t.id}" class="space-y-2">
                        <!-- Populated by JS -->
                    </div>

                    <div id="empty_resep_notice_${t.id}" class="${resepItems.length > 0 ? 'hidden' : ''} p-3 text-center text-xs text-amber-800/70 italic bg-white/70 rounded-lg border border-dashed border-amber-300">
                        Belum ada standar bahan tambahan untuk tahap ini. Klik <strong>+ Tambah Bahan</strong> jika tahap ini membutuhkan bahan tambahan (seperti Kanji, Pemutih, dll).
                    </div>

                    <div class="pt-2 flex items-center justify-end gap-2 border-t border-amber-200/80">
                        <button type="button" onclick="toggleResepAccordion(${t.id})"
                            class="px-3 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-lg text-xs font-bold transition">
                            Tutup
                        </button>
                        <button type="button" onclick="saveStandarResepTahap(${t.id}, '${escapeHtml(t.nama_proses)}')" id="btn_save_resep_${t.id}"
                            class="px-4 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5 cursor-pointer">
                            <span class="material-symbols-outlined text-sm">save</span>
                            💾 Simpan Standar Bahan Tahap
                        </button>
                    </div>
                </div>
            </div>
            `;
        }).join('');

        // Inisialisasi baris-baris resep di accordion masing-masing
        list.forEach(t => {
            const resepItems = Array.isArray(t.resep) ? t.resep : [];
            initResepRowsForTahap(t.id, resepItems);
        });
    }

    function updateTahapDropdown(list, selectedValue = null) {
        const select = document.getElementById('mp_nama_tahap');
        if (select) {
            const currentVal = selectedValue || select.value;
            let html = '<option value="">-- Pilih Tahap Proses --</option>';
            list.forEach(t => {
                const isSel = (t.nama_proses === currentVal) ? 'selected' : '';
                html += `<option value="${escapeHtml(t.nama_proses)}" ${isSel}>${escapeHtml(t.nama_proses)}</option>`;
            });
            html += '<option value="__tambah_baru__" class="font-bold text-blue-600 bg-blue-50">+ Tambah Tahap Baru...</option>';
            select.innerHTML = html;
        }

        // Perbarui chips secara reaktif
        updateStageChips(list);
    }

    function updateStageChips(list) {
        const palette = [
            'bg-blue-100 text-blue-800 border-blue-300',
            'bg-indigo-100 text-indigo-800 border-indigo-300',
            'bg-purple-100 text-purple-800 border-purple-300',
            'bg-amber-100 text-amber-800 border-amber-300',
            'bg-emerald-100 text-emerald-800 border-emerald-300',
            'bg-cyan-100 text-cyan-800 border-cyan-300',
            'bg-orange-100 text-orange-800 border-orange-300',
            'bg-teal-100 text-teal-800 border-teal-300',
            'bg-pink-100 text-pink-800 border-pink-300',
            'bg-rose-100 text-rose-800 border-rose-300'
        ];

        const mpContainer = document.getElementById('mp_stage_chips_container');
        if (mpContainer) {
            if (!list || list.length === 0) {
                mpContainer.innerHTML = '<p class="text-[11px] text-gray-400 italic">Belum ada tahapan. <button type="button" onclick="openKelolaTahapModal()" class="text-blue-600 underline font-semibold">+ Tambah Tahap</button></p>';
            } else {
                mpContainer.innerHTML = list.map((t, idx) => {
                    const col = palette[idx % palette.length];
                    return `<button type="button" onclick="setTahapProduksi('${escapeHtml(t.nama_proses)}')" class="px-2 py-0.5 text-[11px] font-semibold rounded-lg border transition ${col} hover:opacity-80">${escapeHtml(t.nama_proses)}</button>`;
                }).join(' ');
            }
        }

        const bwContainer = document.getElementById('bw_stage_chips_container');
        if (bwContainer) {
            if (!list || list.length === 0) {
                bwContainer.innerHTML = '<p class="text-[11px] text-gray-400 italic">Belum ada tahapan. <button type="button" onclick="openKelolaTahapModal()" class="text-blue-600 underline font-semibold">+ Tambah Tahap</button></p>';
            } else {
                bwContainer.innerHTML = list.map((t, idx) => {
                    const col = palette[idx % palette.length];
                    return `<button type="button" onclick="setWadahTahap('${escapeHtml(t.nama_proses)}')" class="px-2.5 py-1 text-xs font-semibold rounded-lg border transition ${col} hover:opacity-80">${escapeHtml(t.nama_proses)}</button>`;
                }).join(' ');
            }
        }

        const ewContainer = document.getElementById('ew_stage_chips_container');
        if (ewContainer && list) {
            ewContainer.innerHTML = list.map((t, idx) => {
                const col = palette[idx % palette.length];
                return `<button type="button" onclick="setEditWadahTahap('${escapeHtml(t.nama_proses)}')" class="px-2.5 py-1 text-xs font-semibold rounded-lg border transition ${col} hover:opacity-80">${escapeHtml(t.nama_proses)}</button>`;
            }).join(' ');
        }
    }

    function handleTambahTahap(e) {
        e.preventDefault();
        const input = document.getElementById('input_nama_tahap_baru');
        const nama = input.value.trim();
        if (!nama) return;

        const btn = document.getElementById('btnSubmitTahapBaru');
        btn.disabled = true;
        btn.innerHTML = 'Menyimpan...';

        const fd = new FormData();
        fd.append('action', 'create');
        fd.append('id_bahan', currentIdBahan);
        fd.append('nama_proses', nama);

        fetch('ajax-tahap.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">add</span> Tambah';
                const alertBox = document.getElementById('alert_kelola_tahap');
                if (res.success) {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-green-50 text-green-700 border border-green-200';
                    alertBox.textContent = res.message;
                    alertBox.classList.remove('hidden');
                    input.value = '';
                    fetchTahapList(nama);
                    setTimeout(() => {
                        alertBox.classList.add('hidden');
                        closeKelolaTahapModal();
                    }, 800);
                } else {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-red-50 text-red-700 border border-red-200';
                    alertBox.textContent = res.message;
                    alertBox.classList.remove('hidden');
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">add</span> Tambah';
                alert('Terjadi kesalahan jaringan.');
            });
    }

    function startEditTahap(id) {
        document.getElementById(`tahap_view_${id}`).classList.add('hidden');
        document.getElementById(`tahap_edit_form_${id}`).classList.remove('hidden');
        document.getElementById(`tahap_input_edit_${id}`).focus();
    }

    function cancelEditTahap(id) {
        document.getElementById(`tahap_view_${id}`).classList.remove('hidden');
        document.getElementById(`tahap_edit_form_${id}`).classList.add('hidden');
    }

    function saveEditTahap(id) {
        const input = document.getElementById(`tahap_input_edit_${id}`);
        const namaBaru = input.value.trim();
        if (!namaBaru) {
            alert('Nama tahap tidak boleh kosong.');
            return;
        }

        const fd = new FormData();
        fd.append('action', 'update');
        fd.append('id', id);
        fd.append('id_bahan', currentIdBahan);
        fd.append('nama_proses', namaBaru);

        fetch('ajax-tahap.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    document.getElementById(`tahap_nama_${id}`).textContent = namaBaru;
                    cancelEditTahap(id);
                    fetchTahapList();
                } else {
                    alert(res.message || 'Gagal mengubah tahap');
                }
            })
            .catch(() => alert('Kesalahan jaringan.'));
    }

    function deleteTahap(id, nama) {
        if (!confirm(`Hapus tahap "${nama}" dari daftar master pilihan?`)) return;

        const fd = new FormData();
        fd.append('action', 'delete');
        fd.append('id', id);

        fetch('ajax-tahap.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    fetchTahapList();
                } else {
                    alert(res.message || 'Gagal menghapus tahap');
                }
            })
            .catch(() => alert('Kesalahan jaringan.'));
    }

    function escapeHtml(text) {
        if (!text) return '';
        return text.toString()
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    // ----------------------------------------------------
    // Modal Buat Wadah Manual Handlers
    // ----------------------------------------------------
    function openBuatWadahModal() {
        document.getElementById('bw_nama_tahap').value = '';
        document.getElementById('bw_nama_wadah').value = '';
        if (document.getElementById('bw_stok_awal')) {
            document.getElementById('bw_stok_awal').value = '0';
        }
        if (document.getElementById('bw_berat_per_karung')) {
            document.getElementById('bw_berat_per_karung').value = '1';
        }
        document.getElementById('bw_catatan').value = '';
        document.getElementById('bw_alert').classList.add('hidden');
        document.getElementById('modalBuatWadah').classList.remove('hidden');
        setTimeout(() => document.getElementById('bw_nama_tahap').focus(), 100);
    }

    function closeBuatWadahModal() {
        document.getElementById('modalBuatWadah').classList.add('hidden');
    }

    function setWadahTahap(namaTahap) {
        document.getElementById('bw_nama_tahap').value = namaTahap;
        document.getElementById('bw_nama_wadah').value = 'Wadah ' + namaTahap;
    }

    document.getElementById('formBuatWadah').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btnSubmitWadah');
        btn.disabled = true;
        btn.innerHTML = 'Menyimpan...';

        const fd = new FormData(this);
        fetch('ajax-wadah.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">save</span> Simpan Wadah';
                const alertBox = document.getElementById('bw_alert');
                if (res.success) {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-green-50 text-green-700 border border-green-200';
                    alertBox.textContent = res.message;
                    alertBox.classList.remove('hidden');
                    setTimeout(() => location.reload(), 800);
                } else {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-red-50 text-red-700 border border-red-200';
                    alertBox.textContent = res.message || 'Gagal menyimpan wadah';
                    alertBox.classList.remove('hidden');
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">save</span> Simpan Wadah';
                alert('Terjadi kesalahan jaringan.');
            });
    });

    // ----------------------------------------------------
    // Modal Edit Wadah Handlers
    // ----------------------------------------------------
    function openEditWadahModal(w) {
        document.getElementById('ew_id_wadah').value = w.id;
        document.getElementById('ew_nama_tahap').value = w.nama_tahap || '';
        document.getElementById('ew_nama_wadah').value = w.nama_wadah || '';
        document.getElementById('ew_stok_tersedia').value = formatNumber(Math.round(parseFloat(w.stok_tersedia || 0)));
        document.getElementById('ew_catatan').value = w.catatan || '';
        document.getElementById('ew_subtitle').textContent = `ID #${w.id} — ${w.nama_wadah || ''}`;
        document.getElementById('ew_alert').classList.add('hidden');
        document.getElementById('modalEditWadah').classList.remove('hidden');
        setTimeout(() => document.getElementById('ew_nama_wadah').focus(), 100);
    }

    function closeEditWadahModal() {
        document.getElementById('modalEditWadah').classList.add('hidden');
    }

    function setEditWadahTahap(nama) {
        document.getElementById('ew_nama_tahap').value = nama;
    }

    document.getElementById('formEditWadah').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btnSubmitEditWadah');
        btn.disabled = true;
        btn.innerHTML = 'Menyimpan...';

        const fd = new FormData(this);
        fetch('ajax-wadah.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">save</span> Simpan Perubahan';
                const alertBox = document.getElementById('ew_alert');
                if (res.success) {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-green-50 text-green-700 border border-green-200';
                    alertBox.textContent = res.message;
                    alertBox.classList.remove('hidden');
                    setTimeout(() => location.reload(), 800);
                } else {
                    alertBox.className = 'mb-3 p-3 rounded-xl text-xs font-semibold bg-red-50 text-red-700 border border-red-200';
                    alertBox.textContent = res.message || 'Gagal mengubah wadah';
                    alertBox.classList.remove('hidden');
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerHTML = '<span class="material-symbols-outlined text-base">save</span> Simpan Perubahan';
                alert('Terjadi kesalahan jaringan.');
            });
    });

    // ----------------------------------------------------
    // Hapus Wadah Handler
    // ----------------------------------------------------
    function confirmDeleteWadah(idWadah, namaWadah, stok) {
        let msg = `Apakah Anda yakin ingin menghapus wadah "${namaWadah}"?`;
        if (stok > 0) {
            msg += `\n\nPERHATIAN: Wadah ini masih memiliki persediaan stok ${formatNumber(Math.round(stok))} Kg!`;
        }
        if (!confirm(msg)) return;

        const fd = new FormData();
        fd.append('action', 'delete');
        fd.append('id_wadah', idWadah);

        fetch('ajax-wadah.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    alert(res.message);
                    location.reload();
                } else {
                    alert('Gagal menghapus: ' + res.message);
                }
            })
            .catch(() => alert('Terjadi kesalahan jaringan saat menghapus wadah.'));
    }

    // ----------------------------------------------------
    // Riwayat Mutasi Wadah
    // ----------------------------------------------------
    function viewMutasiWadah(idWadah) {
        const modal = document.getElementById('modalMutasiWadah');
        const tbody = document.getElementById('mutasiWadahBody');
        const title = document.getElementById('mutasiWadahTitle');
        tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-6 text-center text-gray-400 italic">Memuat mutasi...</td></tr>';
        modal.classList.remove('hidden');

        fetch('ajax-wadah.php?action=get_mutasi&id_wadah=' + idWadah)
            .then(r => r.json())
            .then(res => {
                if (res.success && res.wadah) {
                    title.textContent = `Riwayat Mutasi: ${res.wadah.nama_wadah} (${res.wadah.nama_tahap})`;
                    if (!res.mutasi || res.mutasi.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-6 text-center text-gray-400 italic">Belum ada riwayat mutasi stok pada wadah ini.</td></tr>';
                        return;
                    }
                    tbody.innerHTML = '';
                    res.mutasi.forEach(m => {
                        const isMasuk = m.tipe === 'masuk';
                        const isKeluar = m.tipe === 'keluar';
                        let badge;
                        if (isMasuk) {
                            badge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-green-100 text-green-800 border border-green-200">Masuk</span>';
                        } else if (isKeluar) {
                            badge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-red-100 text-red-800 border border-red-200">Keluar</span>';
                        } else {
                            badge = '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-100 text-amber-800 border border-amber-200">Penyesuaian</span>';
                        }
                        const sign = isMasuk ? '+' : (isKeluar ? '-' : '±');
                        const tr = document.createElement('tr');
                        tr.className = 'hover:bg-gray-50';
                        tr.innerHTML = `
                            <td class="px-4 py-2.5 text-gray-500">${new Date(m.created_at).toLocaleDateString('id-ID', {day:'2-digit', month:'short', year:'numeric', hour:'2-digit', minute:'2-digit'})}</td>
                            <td class="px-4 py-2.5 text-center">${badge}</td>
                            <td class="px-4 py-2.5 text-right font-bold ${isMasuk ? 'text-green-700' : (isKeluar ? 'text-red-700' : 'text-amber-700')}">
                                ${sign}${parseFloat(m.jumlah_kg).toLocaleString('id-ID')} Kg
                            </td>
                            <td class="px-4 py-2.5 text-gray-700 text-xs">${m.keterangan || '-'}</td>
                        `;
                        tbody.appendChild(tr);
                    });
                } else {
                    tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-6 text-center text-red-500">Gagal memuat mutasi.</td></tr>';
                }
            })
            .catch(() => {
                tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-6 text-center text-red-500">Kesalahan jaringan.</td></tr>';
            });
    }

    function closeMutasiModal() {
        document.getElementById('modalMutasiWadah').classList.add('hidden');
    }

    // ----------------------------------------------------
    // Hapus Aktivitas Produksi
    // ----------------------------------------------------
    function confirmHapusAktivitas(idDetail, namaTahap, tgl) {
        if (confirm(`Apakah Anda yakin ingin menghapus catatan aktivitas tahap "${namaTahap}" pada tanggal ${tgl}?\n\nPerhatian: Stok wadah yang pernah dipotong atau ditambah oleh aktivitas ini akan otomatis dikembalikan!`)) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'proses-batch.php';
            form.innerHTML = `
                <input type="hidden" name="action" value="hapus_aktivitas">
                <input type="hidden" name="id_detail" value="${idDetail}">
                <input type="hidden" name="redirect_to" value="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?>">
            `;
            document.body.appendChild(form);
            form.submit();
        }
    }

    // ----------------------------------------------------
    // Modal Closing Gudang Habis
    // ----------------------------------------------------
    function openClosingModal(kodeProduksi, idPembelian, namaBahan, totalOutput) {
        document.getElementById('closing_kode_produksi').value = kodeProduksi;
        document.getElementById('closing_id_pembelian').value = idPembelian;
        document.getElementById('modalClosingBatch').classList.remove('hidden');
    }

    function closeClosingModal() {
        document.getElementById('modalClosingBatch').classList.add('hidden');
    }

    // ----------------------------------------------------
    // PENGELUARAN LAIN (BAHAN TAMBAHAN & LAINNYA) HANDLERS
    // ----------------------------------------------------
    function parseNum(val) {
        if (!val) return 0;
        let str = val.toString().trim();
        let clean = str.replace(/\./g, '').replace(',', '.');
        let num = parseFloat(clean);
        return isNaN(num) ? 0 : num;
    }

    function formatRibuanInput(val) {
        if (val === undefined || val === null) return '';
        let str = val.toString().trim();
        if (str === '') return '';

        let parts = str.split(',');
        let intPart = parts[0].replace(/\D/g, '');

        if (intPart === '' && parts.length > 1) {
            intPart = '0';
        } else if (intPart === '') {
            return '';
        }

        let formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

        if (parts.length > 1) {
            let decPart = parts[1].replace(/\D/g, '').substring(0, 2);
            return formattedInt + ',' + decPart;
        }

        return formattedInt;
    }

    function formatNumberForInput(num) {
        if (num === null || num === undefined || num === '') return '';
        let n = parseFloat(num);
        if (isNaN(n)) return '';
        if (n === 0) return '0';
        if (Math.floor(n) === n) {
            return Math.floor(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        }
        let fixed = n.toFixed(2);
        let parts = fixed.split('.');
        let intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        let decPart = parts[1].replace(/0+$/, '');
        return decPart ? (intPart + ',' + decPart) : intPart;
    }

    function attachThousandMask(inputElement, onUpdateCallback) {
        if (!inputElement) return;
        inputElement.addEventListener('input', function() {
            const origVal = this.value;
            const selEnd = this.selectionEnd;
            const lenBefore = origVal.length;

            const formatted = formatRibuanInput(origVal);
            this.value = formatted;

            const lenAfter = formatted.length;
            const newPos = Math.max(0, selEnd + (lenAfter - lenBefore));
            this.setSelectionRange(newPos, newPos);

            if (typeof onUpdateCallback === 'function') {
                onUpdateCallback();
            }
        });
    }

    function toggleJenisPengeluaran(prefix) {
        const modal = (prefix === 'tambah') ? document.getElementById('modalPengeluaranLain') : document.getElementById('modalEditPengeluaranLain');
        const isBt = modal ? modal.querySelector(`input[name="jenis_pengeluaran"][value="bahan_tambahan"]`).checked : true;

        const boxBt = document.getElementById(`${prefix}_box_bahan_tambahan`);
        const boxLainnya = document.getElementById(`${prefix}_box_lainnya`);
        const selBt = document.getElementById(`${prefix}_pl_id_bt`);
        const inputJumlah = document.getElementById(`${prefix}_pl_jumlah`);
        const inputHarga = document.getElementById(`${prefix}_pl_harga_satuan`);
        const inputNamaLain = document.getElementById(`${prefix}_pl_nama_lainnya`);
        const inputNominalLain = document.getElementById(`${prefix}_pl_nominal_lainnya`);

        if (isBt) {
            if (boxBt) boxBt.classList.remove('hidden');
            if (boxLainnya) boxLainnya.classList.add('hidden');
            if (selBt) selBt.required = true;
            if (inputJumlah) inputJumlah.required = true;
            if (inputHarga) inputHarga.required = true;
            if (inputNamaLain) inputNamaLain.required = false;
            if (inputNominalLain) inputNominalLain.required = false;
            handlePilihBahanTambahan(prefix);
        } else {
            if (boxBt) boxBt.classList.add('hidden');
            if (boxLainnya) boxLainnya.classList.remove('hidden');
            if (selBt) {
                selBt.required = false;
                selBt.value = '';
            }
            if (inputJumlah) inputJumlah.required = false;
            if (inputHarga) inputHarga.required = false;
            if (inputNamaLain) inputNamaLain.required = true;
            if (inputNominalLain) inputNominalLain.required = true;
        }
    }

    function handlePilihBahanTambahan(prefix) {
        const selBt = document.getElementById(`${prefix}_pl_id_bt`);
        if (!selBt) return;
        const opt = selBt.options[selBt.selectedIndex];
        const infoBadge = document.getElementById(`${prefix}_pl_bt_info`);
        const inputNama = document.getElementById(`${prefix}_pl_nama`);
        const inputSatuan = document.getElementById(`${prefix}_pl_satuan`);
        const inputHarga = document.getElementById(`${prefix}_pl_harga_satuan`);
        const satuanLabel = document.getElementById(`${prefix}_pl_satuan_label`);

        if (opt && opt.value) {
            const nama = opt.getAttribute('data-nama') || '';
            const satuan = opt.getAttribute('data-satuan') || 'Kg';
            const harga = parseFloat(opt.getAttribute('data-harga')) || 0;
            const stok = parseFloat(opt.getAttribute('data-stok')) || 0;

            if (inputNama) inputNama.value = nama;
            if (inputSatuan) inputSatuan.value = satuan;
            if (satuanLabel) satuanLabel.textContent = satuan;
            if (inputHarga) inputHarga.value = formatRibuanInput(harga.toString());
            if (infoBadge) {
                infoBadge.innerHTML = `💡 Tersedia Stok Beli: <strong>${formatNumberForInput(stok)} ${satuan}</strong> (Harga Satuan: Rp ${formatNumberForInput(harga)})`;
                infoBadge.classList.remove('hidden');
            }
        } else {
            if (infoBadge) infoBadge.classList.add('hidden');
            if (satuanLabel) satuanLabel.textContent = 'Satuan';
        }
        hitungTotalPengeluaran(prefix);
    }

    function hitungTotalPengeluaran(prefix) {
        const inputJumlah = document.getElementById(`${prefix}_pl_jumlah`);
        const inputHarga = document.getElementById(`${prefix}_pl_harga_satuan`);
        const previewTotal = document.getElementById(`${prefix}_pl_total_preview`);

        const jumlah = parseNum(inputJumlah ? inputJumlah.value : 0);
        const harga = parseNum(inputHarga ? inputHarga.value : 0);
        const total = Math.round(jumlah * harga);

        if (previewTotal) {
            previewTotal.textContent = 'Rp ' + (total > 0 ? total.toLocaleString('id-ID') : '0');
        }
    }

    function openPengeluaranLainModal() {
        const modal = document.getElementById('modalPengeluaranLain');
        const form = modal ? modal.querySelector('form') : null;
        if (form) form.reset();
        const radBt = document.querySelector('#modalPengeluaranLain input[name="jenis_pengeluaran"][value="bahan_tambahan"]');
        if (radBt) radBt.checked = true;
        const selTahap = document.getElementById('tambah_pl_tahap');
        if (selTahap) selTahap.value = '';
        toggleJenisPengeluaran('tambah');
        modal.classList.remove('hidden');
    }

    function closePengeluaranLainModal() {
        document.getElementById('modalPengeluaranLain').classList.add('hidden');
    }

    function openEditPengeluaranLainModal(data) {
        document.getElementById('edit_pl_id').value = data.id || '';
        document.getElementById('edit_pl_tanggal').value = data.tanggal || '';
        const selTahap = document.getElementById('edit_pl_tahap');
        if (selTahap) selTahap.value = data.tahap_produksi || '';

        const isBt = (data.jenis_pengeluaran === 'bahan_tambahan');
        const radBt = document.querySelector('#modalEditPengeluaranLain input[name="jenis_pengeluaran"][value="bahan_tambahan"]');
        const radLain = document.querySelector('#modalEditPengeluaranLain input[name="jenis_pengeluaran"][value="lainnya"]');
        if (isBt && radBt) {
            radBt.checked = true;
        } else if (radLain) {
            radLain.checked = true;
        }

        if (isBt) {
            const selBt = document.getElementById('edit_pl_id_bt');
            if (selBt) selBt.value = data.id_bahan_tambahan || '';
            handlePilihBahanTambahan('edit');
            if (data.nama_pengeluaran) document.getElementById('edit_pl_nama').value = data.nama_pengeluaran;
            if (data.satuan) document.getElementById('edit_pl_satuan').value = data.satuan;
            if (data.harga_satuan) document.getElementById('edit_pl_harga_satuan').value = formatNumberForInput(data.harga_satuan);
            if (data.jumlah) document.getElementById('edit_pl_jumlah').value = formatNumberForInput(data.jumlah);
            document.getElementById('edit_pl_catatan').value = data.catatan || '';
            hitungTotalPengeluaran('edit');
        } else {
            document.getElementById('edit_pl_nama_lainnya').value = data.nama_pengeluaran || '';
            document.getElementById('edit_pl_nominal_lainnya').value = formatNumberForInput(data.total_biaya || 0);
            document.getElementById('edit_pl_catatan_lainnya').value = data.catatan || '';
        }

        toggleJenisPengeluaran('edit');
        document.getElementById('modalEditPengeluaranLain').classList.remove('hidden');
    }

    function closeEditPengeluaranLainModal() {
        document.getElementById('modalEditPengeluaranLain').classList.add('hidden');
    }

    function confirmHapusPengeluaranLain(id, nama) {
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Hapus Pengeluaran?',
                text: `Apakah Anda yakin ingin menghapus "${nama}"? Tindakan ini tidak dapat dibatalkan.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Ya, Hapus!',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    document.getElementById('deletePlId').value = id;
                    document.getElementById('formHapusPengeluaranLain').submit();
                }
            });
        } else {
            if (confirm(`Apakah Anda yakin ingin menghapus "${nama}"?`)) {
                document.getElementById('deletePlId').value = id;
                document.getElementById('formHapusPengeluaranLain').submit();
            }
        }
    }

    // ====================================================
    // MASTER DATA BAHAN TAMBAHAN & RESEP BAWAAN TAHAP
    // ====================================================
    const LIST_BAHAN_TAMBAHAN = <?= json_encode($listBahanTambahan) ?>;
    const MAP_TAHAP_RESEP = <?= json_encode($mapTahapResep) ?>;
    let btRowIndex = 0;

    // Muat resep bawaan tahap otomatis ketika tahap dipilih
    function loadResepTahap(namaTahap) {
        const container = document.getElementById('container_bahan_tambahan_produksi');
        const badgeResep = document.getElementById('resep_loaded_badge');
        const emptyNotice = document.getElementById('empty_bt_notice');
        if (!container) return;

        let items = [];
        if (namaTahap && MAP_TAHAP_RESEP && MAP_TAHAP_RESEP[namaTahap]) {
            const rData = MAP_TAHAP_RESEP[namaTahap];
            if (Array.isArray(rData)) {
                items = rData;
            } else if (typeof rData === 'object' && Array.isArray(rData.items)) {
                items = rData.items;
            }
        }

        if (items.length > 0) {
            container.innerHTML = '';
            items.forEach(item => {
                tambahBarisBahanTambahan(item);
            });
            if (badgeResep) badgeResep.classList.remove('hidden');
            if (emptyNotice) emptyNotice.classList.add('hidden');
            recalculateAllBahanTambahan();
        } else {
            if (badgeResep) badgeResep.classList.add('hidden');
        }
    }

    function tambahBarisBahanTambahan(data = null) {
        const container = document.getElementById('container_bahan_tambahan_produksi');
        const emptyNotice = document.getElementById('empty_bt_notice');
        if (!container) return;

        if (LIST_BAHAN_TAMBAHAN.length === 0) {
            alert('Belum ada master Bahan Tambahan di gudang. Silakan tambahkan bahan tambahan di menu Stok Bahan terlebih dahulu.');
            return;
        }

        if (emptyNotice) emptyNotice.classList.add('hidden');
        btRowIndex++;
        const rowId = `bt_row_${btRowIndex}`;

        const defaultTipe = (data && data.tipe === 'satuan') ? 'satuan' : 'persen';
        const defaultNilai = (data && data.nilai !== undefined && data.nilai !== null) ? data.nilai : '';

        let optionsHtml = '<option value="">-- Pilih Bahan Tambahan --</option>';
        LIST_BAHAN_TAMBAHAN.forEach(b => {
            const isSel = (data && (data.id == b.id || data.id_bahan_tambahan == b.id)) ? 'selected' : '';
            const hargaFmt = Math.round(parseFloat(b.harga_per_satuan || 0)).toLocaleString('id-ID');
            const stokFmt = parseFloat(b.jumlah_berat).toLocaleString('id-ID', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            });
            optionsHtml += `<option value="${b.id}" data-nama="${escapeHtml(b.nama_bahan)}" data-satuan="${escapeHtml(b.satuan)}" data-harga="${b.harga_per_satuan}" data-stok="${b.jumlah_berat}" ${isSel}>
                ${escapeHtml(b.nama_bahan)} (Stok: ${stokFmt} ${escapeHtml(b.satuan)}) - Rp ${hargaFmt}/${escapeHtml(b.satuan)}
            </option>`;
        });

        const rowHtml = `
            <div id="${rowId}" class="bt-item-row p-3 bg-white border border-amber-200/90 rounded-xl shadow-2xs space-y-2 transition hover:border-amber-300">
                <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2">
                    <!-- Dropdown Bahan -->
                    <div class="flex-1 w-full">
                        <label class="block text-[10px] font-bold text-gray-600 uppercase tracking-wider mb-0.5">
                            Bahan Tambahan <span class="text-red-500">*</span>
                        </label>
                        <select name="bt_id[]" required onchange="handleBtChange('${rowId}')"
                            class="bt-select-id w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs font-semibold text-gray-800 bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            ${optionsHtml}
                        </select>
                    </div>

                    <!-- Pilihan Mode: Persen vs Satuan -->
                    <div class="w-full sm:w-36">
                        <label class="block text-[10px] font-bold text-gray-600 uppercase tracking-wider mb-0.5">
                            Mode Ukuran
                        </label>
                        <select name="bt_tipe[]" onchange="handleBtChange('${rowId}')"
                            class="bt-select-tipe w-full px-2 py-1.5 border border-gray-300 rounded-lg text-xs font-bold text-amber-950 bg-amber-50/50 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <option value="persen" ${defaultTipe === 'persen' ? 'selected' : ''}>% Persen</option>
                            <option value="satuan" ${defaultTipe === 'satuan' ? 'selected' : ''}>Per Satuan</option>
                        </select>
                    </div>

                    <!-- Input Nilai -->
                    <div class="w-full sm:w-28">
                        <label class="block text-[10px] font-bold text-gray-600 uppercase tracking-wider mb-0.5">
                            <span class="bt-label-nilai">${defaultTipe === 'persen' ? 'Persentase (%)' : 'Jumlah'}</span> <span class="text-red-500">*</span>
                        </label>
                        <div class="relative">
                            <input type="number" step="any" min="0" name="bt_nilai[]" value="${defaultNilai}" required placeholder="0" oninput="handleBtChange('${rowId}')"
                                class="bt-input-nilai w-full px-2.5 py-1.5 pr-7 border border-gray-300 rounded-lg text-xs font-extrabold text-gray-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            <span class="bt-suffix-nilai absolute right-2 top-1.5 text-xs font-bold text-gray-400">${defaultTipe === 'persen' ? '%' : ''}</span>
                        </div>
                    </div>

                    <!-- Tombol Hapus -->
                    <div class="self-end sm:self-center pt-2 sm:pt-3">
                        <button type="button" onclick="hapusBarisBahanTambahan('${rowId}')"
                            class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition" title="Hapus bahan tambahan">
                            <span class="material-symbols-outlined text-base">delete</span>
                        </button>
                    </div>
                </div>

                <!-- Live Calculated Info & Stok Validation -->
                <div class="bt-info-box hidden flex flex-wrap items-center justify-between gap-1.5 p-2 bg-amber-50/70 border border-amber-200/80 rounded-lg text-[11px]">
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <span class="font-semibold text-gray-600">Pakai:</span>
                        <span class="bt-hasil-qty font-bold text-amber-900 bg-white px-1.5 py-0.5 rounded border border-amber-200 text-xs">0 Kg</span>
                        <span class="text-gray-400">•</span>
                        <span class="bt-hasil-biaya text-emerald-700 font-bold">Biaya: Rp 0</span>
                    </div>
                    <div class="bt-stok-status text-[11px] font-semibold text-gray-600">
                        <!-- Status stok sisa / cukup / kurang -->
                    </div>
                </div>
            </div>
        `;

        container.insertAdjacentHTML('beforeend', rowHtml);
        setTimeout(() => handleBtChange(rowId), 50);
    }

    function hapusBarisBahanTambahan(rowId) {
        const el = document.getElementById(rowId);
        if (el) el.remove();
        const container = document.getElementById('container_bahan_tambahan_produksi');
        const emptyNotice = document.getElementById('empty_bt_notice');
        if (container && container.children.length === 0 && emptyNotice) {
            emptyNotice.classList.remove('hidden');
        }
        updateLiveSummary();
    }

    function handleBtChange(rowId) {
        const row = document.getElementById(rowId);
        if (!row) return;

        const selBahan = row.querySelector('.bt-select-id');
        const selTipe = row.querySelector('.bt-select-tipe');
        const inputNilai = row.querySelector('.bt-input-nilai');
        const labelNilai = row.querySelector('.bt-label-nilai');
        const suffixNilai = row.querySelector('.bt-suffix-nilai');
        const infoBox = row.querySelector('.bt-info-box');
        const hasilQty = row.querySelector('.bt-hasil-qty');
        const hasilBiaya = row.querySelector('.bt-hasil-biaya');
        const stokStatus = row.querySelector('.bt-stok-status');

        const opt = selBahan.options[selBahan.selectedIndex];
        if (!selBahan.value || !opt) {
            infoBox.classList.add('hidden');
            updateLiveSummary();
            return;
        }

        const satuan = opt.dataset.satuan || 'Kg';
        const harga = parseFloat(opt.dataset.harga || 0);
        const stokTersedia = parseFloat(opt.dataset.stok || 0);
        const tipe = selTipe.value;

        // Update label & suffix
        if (tipe === 'persen') {
            labelNilai.textContent = 'Persentase (%)';
            suffixNilai.textContent = '%';
        } else {
            labelNilai.textContent = `Jumlah (${satuan})`;
            suffixNilai.textContent = satuan;
        }

        // Ambil berat masuk dari #mp_berat_masuk
        const inputBeratMasuk = document.getElementById('mp_berat_masuk');
        let beratMasuk = 0;
        if (inputBeratMasuk && inputBeratMasuk.value) {
            beratMasuk = parseNum(inputBeratMasuk.value);
        }
        const valNilai = parseFloat(inputNilai.value || 0);

        let finalQty = 0;
        if (tipe === 'persen') {
            finalQty = (valNilai / 100.0) * beratMasuk;
        } else {
            finalQty = valNilai;
        }

        const totalBiaya = finalQty * harga;

        // Simpan jumlah terhitung pada atribut row untuk summary
        row.dataset.finalQty = finalQty;
        row.dataset.satuan = satuan;

        if (finalQty > 0 || valNilai > 0) {
            infoBox.classList.remove('hidden');
            hasilQty.textContent = `${finalQty.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} ${satuan}`;
            hasilBiaya.textContent = `Biaya: Rp ${Math.round(totalBiaya).toLocaleString('id-ID')}`;

            const sisa = stokTersedia - finalQty;
            if (sisa < 0) {
                stokStatus.innerHTML = `⚠️ <span class="text-red-700 font-bold">Stok kurang!</span> (Tersedia: ${stokTersedia.toLocaleString('id-ID')} ${satuan})`;
                infoBox.className = 'bt-info-box flex flex-wrap items-center justify-between gap-1.5 p-2 bg-red-50 border border-red-200 rounded-lg text-[11px]';
            } else {
                stokStatus.innerHTML = `✅ Stok aman (Sisa: ${sisa.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} ${satuan})`;
                infoBox.className = 'bt-info-box flex flex-wrap items-center justify-between gap-1.5 p-2 bg-amber-50/70 border border-amber-200/80 rounded-lg text-[11px]';
            }
        } else {
            infoBox.classList.add('hidden');
        }

        updateLiveSummary();
    }

    // Hitung ulang semua baris bahan tambahan ketika berat masuk berubah
    function recalculateAllBahanTambahan() {
        const rows = document.querySelectorAll('.bt-item-row');
        rows.forEach(r => handleBtChange(r.id));
        updateLiveSummary();
        checkTahapBahanTambahanStok();
    }

    // Update kotak ringkasan realtime pada Kolom 3
    function updateLiveSummary() {
        const inputBm = document.getElementById('mp_berat_masuk');
        const inputBk = document.getElementById('mp_berat_keluar');
        const sumBm = document.getElementById('summary_bahan_masuk');
        const sumBt = document.getElementById('summary_bahan_tambahan');
        const sumBk = document.getElementById('summary_berat_keluar');

        // Elemen susut
        const boxSusut = document.getElementById('mp_box_susut');
        const susutIcon = document.getElementById('mp_susut_icon');
        const susutLabel = document.getElementById('mp_susut_label');
        const susutSubtext = document.getElementById('mp_susut_subtext');
        const susutVal = document.getElementById('mp_susut_val');
        const susutPct = document.getElementById('mp_susut_pct');
        const rowSusut = document.getElementById('summary_row_susut');
        const rowSusutIcon = document.getElementById('summary_susut_icon');
        const rowSusutTitle = document.getElementById('summary_susut_title');
        const rowSusutVal = document.getElementById('summary_susut_val');

        let bMasuk = 0;
        if (inputBm && inputBm.value) {
            bMasuk = parseNum(inputBm.value);
        }

        let bKeluar = 0;
        const outInputsMp = document.querySelectorAll('#container_output_mp .output-berat-input');
        if (outInputsMp.length > 0) {
            outInputsMp.forEach(inp => {
                if (inp.value) bKeluar += parseNum(inp.value);
            });
            if (inputBk) inputBk.value = bKeluar > 0 ? formatNumber(Math.round(bKeluar)) : '';
            const bBadge = document.getElementById('mp_total_output_badge');
            if (bBadge) bBadge.textContent = `${formatNumber(Math.round(bKeluar))} Kg`;
        } else if (inputBk && inputBk.value) {
            bKeluar = parseNum(inputBk.value);
        }

        let totalBtKg = 0;
        const rows = document.querySelectorAll('.bt-item-row');
        rows.forEach(r => {
            const q = parseFloat(r.dataset.finalQty || 0);
            totalBtKg += q;
        });

        if (sumBm) sumBm.textContent = `${formatNumber(Math.round(bMasuk))} Kg`;
        if (sumBt) sumBt.textContent = `${totalBtKg.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} Kg`;
        if (sumBk) sumBk.textContent = `${formatNumber(Math.round(bKeluar))} Kg`;

        // Kalkulasi dan tampilkan susut hanya jika kedua nilai ada
        if (bMasuk > 0 && bKeluar > 0) {
            const selisih = bMasuk - bKeluar;
            const pct = (selisih / bMasuk) * 100;
            const selisihAbs = Math.abs(selisih);
            const pctAbs = Math.abs(pct);
            const satuan = 'Kg';

            if (boxSusut) boxSusut.classList.remove('hidden');
            if (rowSusut) rowSusut.classList.remove('hidden');

            if (selisih > 0) {
                // SUSUT (berat masuk > berat keluar)
                if (boxSusut) {
                    boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-red-50 border-red-200 text-red-700';
                }
                if (susutIcon) {
                    susutIcon.textContent = 'trending_down';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-red-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Susut Tahap Ini:';
                    susutLabel.className = 'font-bold block text-red-700';
                }
                if (susutSubtext) {
                    susutSubtext.textContent = 'Terdapat penyusutan bahan saat proses berlangsung';
                }
                if (susutVal) susutVal.textContent = `${formatNumber(Math.round(selisihAbs))} ${satuan}`;
                if (susutPct) {
                    susutPct.textContent = `(${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-red-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-red-200 pt-1 text-red-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'trending_down';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Susut (Penyusutan):';
                if (rowSusutVal) rowSusutVal.textContent = `${formatNumber(Math.round(selisihAbs))} ${satuan} (${pctAbs.toFixed(1)}%)`;
            } else if (selisih < 0) {
                // SURPLUS (berat keluar > berat masuk — tidak biasa)
                if (boxSusut) {
                    boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-blue-50 border-blue-200 text-blue-700';
                }
                if (susutIcon) {
                    susutIcon.textContent = 'trending_up';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-blue-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Surplus Output:';
                    susutLabel.className = 'font-bold block text-blue-700';
                }
                if (susutSubtext) {
                    susutSubtext.textContent = 'Berat keluar melebihi berat masuk — mohon periksa kembali';
                }
                if (susutVal) susutVal.textContent = `+${formatNumber(Math.round(selisihAbs))} ${satuan}`;
                if (susutPct) {
                    susutPct.textContent = `(+${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-blue-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-blue-200 pt-1 text-blue-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'trending_up';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Surplus Output:';
                if (rowSusutVal) rowSusutVal.textContent = `+${formatNumber(Math.round(selisihAbs))} ${satuan} (+${pctAbs.toFixed(1)}%)`;
            } else {
                // IMBANG (tidak ada susut)
                if (boxSusut) {
                    boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-emerald-50 border-emerald-200 text-emerald-700';
                }
                if (susutIcon) {
                    susutIcon.textContent = 'balance';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-emerald-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Tidak Ada Susut:';
                    susutLabel.className = 'font-bold block text-emerald-700';
                }
                if (susutSubtext) {
                    susutSubtext.textContent = 'Berat keluar sama dengan berat masuk';
                }
                if (susutVal) susutVal.textContent = `0 ${satuan}`;
                if (susutPct) {
                    susutPct.textContent = '(0%)';
                    susutPct.className = 'text-[10px] font-bold text-emerald-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-emerald-200 pt-1 text-emerald-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'balance';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Tidak Ada Susut:';
                if (rowSusutVal) rowSusutVal.textContent = `0 ${satuan} (0%)`;
            }
        } else {
            // Sembunyikan susut jika salah satu input belum diisi
            if (boxSusut) boxSusut.classList.add('hidden');
            if (rowSusut) rowSusut.classList.add('hidden');
        }
    }

    // Inisialisasi Masking Separator Pengeluaran Lain & listener berat masuk/keluar
    document.addEventListener("DOMContentLoaded", function() {
        attachThousandMask(document.getElementById('tambah_pl_jumlah'), () => hitungTotalPengeluaran('tambah'));
        attachThousandMask(document.getElementById('tambah_pl_harga_satuan'), () => hitungTotalPengeluaran('tambah'));
        attachThousandMask(document.getElementById('tambah_pl_nominal_lainnya'));
        attachThousandMask(document.getElementById('edit_pl_jumlah'), () => hitungTotalPengeluaran('edit'));
        attachThousandMask(document.getElementById('edit_pl_harga_satuan'), () => hitungTotalPengeluaran('edit'));
        attachThousandMask(document.getElementById('edit_pl_nominal_lainnya'));
        attachThousandMask(document.getElementById('tambah_sumber_berat'), () => {
            onBeratTambahInput(document.getElementById('tambah_sumber_berat')?.value);
        });

        // Listener live summary saat berat bahan masuk diketik
        const inputBm = document.getElementById('mp_berat_masuk');
        if (inputBm) {
            inputBm.addEventListener('input', () => {
                updateLiveSummary();
                checkTahapBahanTambahanStok();
            });
            inputBm.addEventListener('keyup', () => {
                updateLiveSummary();
                checkTahapBahanTambahanStok();
            });
            inputBm.addEventListener('change', () => {
                updateLiveSummary();
                checkTahapBahanTambahanStok();
            });
        }

        const inputBk = document.getElementById('mp_berat_keluar');
        if (inputBk) {
            inputBk.addEventListener('input', updateLiveSummary);
            inputBk.addEventListener('keyup', updateLiveSummary);
            inputBk.addEventListener('change', updateLiveSummary);
        }
    });

    // Tutup modal jika klik di luar box modal
    window.addEventListener('click', function(e) {
        const mTambah = document.getElementById('modalPengeluaranLain');
        if (e.target === mTambah) closePengeluaranLainModal();
        const mEdit = document.getElementById('modalEditPengeluaranLain');
        if (e.target === mEdit) closeEditPengeluaranLainModal();
        const mSumber = document.getElementById('modalTambahSumberBahan');
        if (e.target === mSumber) closeTambahSumberModal();
        const mDaftar = document.getElementById('modalDaftarSumberBahan');
        if (e.target === mDaftar) closeDaftarSumberModal();
        const mEditBerat = document.getElementById('modalEditBeratSumber');
        if (e.target === mEditBerat) closeEditBeratSumberModal();
        const mKaryawan = document.getElementById('modalDaftarKaryawanBatch');
        if (e.target === mKaryawan) closeDaftarKaryawanModal();
        const mFinal = document.getElementById('modalRincianProdukFinal');
        if (e.target === mFinal) closeModalRincianProduk();
    });

    // ==============================================================
    // LOGIKA MODAL DAFTAR KARYAWAN & UPAH BATCH
    // ==============================================================
    function openDaftarKaryawanModal() {
        const modal = document.getElementById('modalDaftarKaryawanBatch');
        if (!modal) return;
        modal.classList.remove('hidden');
    }

    function closeDaftarKaryawanModal() {
        const modal = document.getElementById('modalDaftarKaryawanBatch');
        if (!modal) return;
        modal.classList.add('hidden');
    }

    // ==============================================================
    // LOGIKA MODAL DAFTAR SUMBER BAHAN GABUNGAN & HAPUS/EDIT SUMBER
    // ==============================================================
    function openDaftarSumberModal() {
        const modal = document.getElementById('modalDaftarSumberBahan');
        if (!modal) return;
        modal.classList.remove('hidden');
    }

    function closeDaftarSumberModal() {
        const modal = document.getElementById('modalDaftarSumberBahan');
        if (!modal) return;
        modal.classList.add('hidden');
    }

    function openEditBeratSumberModal(idPembelian, currentWeight, label) {
        const modal = document.getElementById('modalEditBeratSumber');
        if (!modal) return;
        document.getElementById('edit_berat_id_pembelian').value = idPembelian;
        document.getElementById('edit_berat_sumber_label').textContent = label;
        const inputWeight = document.getElementById('edit_berat_input');
        if (inputWeight) {
            inputWeight.value = formatNumberForInput(currentWeight);
        }
        modal.classList.remove('hidden');
        if (inputWeight) inputWeight.focus();
    }

    function closeEditBeratSumberModal() {
        const modal = document.getElementById('modalEditBeratSumber');
        if (!modal) return;
        modal.classList.add('hidden');
    }

    function konfirmasiHapusSumber(idPembelian, label, berat) {
        const executeDelete = () => {
            const inputId = document.getElementById('hapus_sumber_pa_id');
            const form = document.getElementById('formHapusSumberBatch');
            if (inputId && form) {
                inputId.value = idPembelian;
                form.submit();
            }
        };

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Keluarkan Sumber Bahan?',
                html: `Apakah Anda yakin ingin mengeluarkan <strong>${label}</strong> (${berat}) dari batch produksi ini?<br><br><span class="text-xs text-gray-500">Total berat bahan mentah dan Harga Acuan (WAC) akan otomatis dihitung ulang.</span>`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Ya, Keluarkan Sumber',
                cancelButtonText: 'Batal',
                reverseButtons: true
            }).then((result) => {
                if (result.isConfirmed) {
                    executeDelete();
                }
            });
        } else {
            if (confirm(`Apakah Anda yakin ingin mengeluarkan ${label} (${berat}) dari batch produksi ini?\n\nTotal berat bahan mentah dan Harga Acuan (WAC) akan otomatis dihitung ulang.`)) {
                executeDelete();
            }
        }
    }

    // ==============================================================
    // LOGIKA MODAL TAMBAH SUMBER BAHAN BARU & SIMULASI WAC
    // ==============================================================
    const BATCH_CURRENT_WEIGHT = <?= (float)$total_berat_mentah_awal ?>;
    const BATCH_CURRENT_VALUE = <?= (float)$total_nilai_awal ?>;
    const BATCH_CURRENT_WAC = <?= (float)$harga_acuan ?>;
    const BATCH_IS_ARANG = <?= $is_arang ? 'true' : 'false' ?>;
    const DEFAULT_SUMBER_TAB = '<?= $default_sumber_tab ?>';
    let selectedSourceAvailableWeight = 0;
    let selectedSourcePrice = 0;
    let currentSumberTab = DEFAULT_SUMBER_TAB;

    function openTambahSumberModal() {
        const modal = document.getElementById('modalTambahSumberBahan');
        if (!modal) return;
        modal.classList.remove('hidden');
        switchSumberTab(DEFAULT_SUMBER_TAB);
        updateWacSimulation();
    }

    function closeTambahSumberModal() {
        const modal = document.getElementById('modalTambahSumberBahan');
        if (!modal) return;
        modal.classList.add('hidden');
    }

    function switchSumberTab(tab) {
        currentSumberTab = tab;
        const typeInput = document.getElementById('tambah_sumber_type_input');
        if (typeInput) typeInput.value = tab;

        const tabTruk = document.getElementById('tab_btn_truk');
        const tabKontainer = document.getElementById('tab_btn_kontainer');
        const tabSupplier = document.getElementById('tab_btn_supplier');

        const secTruk = document.getElementById('section_pilih_truk');
        const secKontainer = document.getElementById('section_pilih_kontainer');
        const secSupplier = document.getElementById('section_pilih_supplier');

        const selTruk = document.getElementById('select_truk_item');
        const selKontainer = document.getElementById('select_kontainer_item');
        const selSupplier = document.getElementById('select_supplier_item');

        // Reset semua style tab
        [tabTruk, tabKontainer, tabSupplier].forEach(btn => {
            if (btn) {
                btn.className = "flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center border-gray-200 bg-gray-50 text-gray-600 hover:bg-gray-100 font-medium";
                const icon = btn.querySelector('.material-symbols-outlined');
                if (icon) icon.className = "material-symbols-outlined text-2xl text-gray-500 mb-1";
                const badge = btn.querySelector('span:last-child');
                if (badge) badge.className = "text-[10px] font-normal text-gray-500";
            }
        });

        // Sembunyikan dan nonaktifkan semua section dropdown
        if (secTruk) secTruk.classList.add('hidden');
        if (secKontainer) secKontainer.classList.add('hidden');
        if (secSupplier) secSupplier.classList.add('hidden');

        if (selTruk) selTruk.disabled = true;
        if (selKontainer) selKontainer.disabled = true;
        if (selSupplier) selSupplier.disabled = true;

        // Aktifkan tab dan section yang dipilih
        if (tab === 'truk') {
            if (tabTruk) {
                tabTruk.className = "flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center border-emerald-600 bg-emerald-50 text-emerald-900 font-bold shadow-2xs";
                const icon = tabTruk.querySelector('.material-symbols-outlined');
                if (icon) icon.className = "material-symbols-outlined text-2xl text-emerald-600 mb-1";
                const badge = tabTruk.querySelector('span:last-child');
                if (badge) badge.className = "text-[10px] font-normal text-emerald-700";
            }
            if (secTruk) secTruk.classList.remove('hidden');
            if (selTruk) selTruk.disabled = false;
            onSumberItemChange('truk');
        } else if (tab === 'kontainer') {
            if (tabKontainer) {
                tabKontainer.className = "flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center border-emerald-600 bg-emerald-50 text-emerald-900 font-bold shadow-2xs";
                const icon = tabKontainer.querySelector('.material-symbols-outlined');
                if (icon) icon.className = "material-symbols-outlined text-2xl text-emerald-600 mb-1";
                const badge = tabKontainer.querySelector('span:last-child');
                if (badge) badge.className = "text-[10px] font-normal text-emerald-700";
            }
            if (secKontainer) secKontainer.classList.remove('hidden');
            if (selKontainer) selKontainer.disabled = false;
            onSumberItemChange('kontainer');
        } else if (tab === 'supplier') {
            if (tabSupplier) {
                tabSupplier.className = "flex flex-col items-center justify-center p-3 rounded-xl border-2 transition cursor-pointer text-center border-emerald-600 bg-emerald-50 text-emerald-900 font-bold shadow-2xs";
                const icon = tabSupplier.querySelector('.material-symbols-outlined');
                if (icon) icon.className = "material-symbols-outlined text-2xl text-emerald-600 mb-1";
                const badge = tabSupplier.querySelector('span:last-child');
                if (badge) badge.className = "text-[10px] font-normal text-emerald-700";
            }
            if (secSupplier) secSupplier.classList.remove('hidden');
            if (selSupplier) selSupplier.disabled = false;
            onSumberItemChange('supplier');
        }
    }

    function onSumberItemChange(type) {
        let selectElem = null;
        if (type === 'truk') {
            selectElem = document.getElementById('select_truk_item');
        } else if (type === 'kontainer') {
            selectElem = document.getElementById('select_kontainer_item');
        } else if (type === 'supplier') {
            selectElem = document.getElementById('select_supplier_item');
        }

        const infoBox = document.getElementById('info_sumber_terpilih');
        const badgeSisa = document.getElementById('badge_sumber_sisa');
        const badgeHarga = document.getElementById('badge_sumber_harga');
        const secInputBerat = document.getElementById('section_input_berat');
        const inputBerat = document.getElementById('tambah_sumber_berat');
        const hintMaksBerat = document.getElementById('hint_maks_berat');
        const warnOver = document.getElementById('warn_over_berat');
        const btnSubmit = document.getElementById('btn_submit_tambah_sumber');

        if (selectElem && selectElem.selectedIndex > 0) {
            const opt = selectElem.options[selectElem.selectedIndex];
            selectedSourceAvailableWeight = parseFloat(opt.dataset.sisa || 0);
            selectedSourcePrice = parseFloat(opt.dataset.harga || 0);

            if (infoBox) infoBox.classList.remove('hidden');
            if (badgeSisa) badgeSisa.textContent = formatNumber(selectedSourceAvailableWeight.toFixed(0)) + ' Kg';
            if (badgeHarga) badgeHarga.textContent = 'Rp ' + formatNumber(selectedSourcePrice.toFixed(0)) + ' / Kg';

            if (secInputBerat) secInputBerat.classList.remove('hidden');
            if (hintMaksBerat) hintMaksBerat.textContent = formatNumber(selectedSourceAvailableWeight.toFixed(0)) + ' Kg';

            if (inputBerat) {
                inputBerat.value = formatNumberForInput(selectedSourceAvailableWeight);
                inputBerat.classList.remove('border-red-500', 'bg-red-50/30');
                inputBerat.classList.add('border-gray-300');
            }
            if (warnOver) warnOver.classList.add('hidden');
            if (btnSubmit) btnSubmit.disabled = false;
        } else {
            selectedSourceAvailableWeight = 0;
            selectedSourcePrice = 0;
            if (inputBerat) {
                inputBerat.value = '';
                inputBerat.classList.remove('border-red-500', 'bg-red-50/30');
                inputBerat.classList.add('border-gray-300');
            }
            if (infoBox) infoBox.classList.add('hidden');
            if (secInputBerat) secInputBerat.classList.add('hidden');
            if (warnOver) warnOver.classList.add('hidden');
            if (btnSubmit) btnSubmit.disabled = false;
        }

        updateWacSimulation();
    }

    function onBeratTambahInput(val) {
        const inputBerat = document.getElementById('tambah_sumber_berat');
        const warnOver = document.getElementById('warn_over_berat');
        const warnText = document.getElementById('warn_over_text');
        const btnSubmit = document.getElementById('btn_submit_tambah_sumber');

        const currentVal = (val !== undefined && val !== null) ? val : (inputBerat ? inputBerat.value : '');
        const numVal = parseNum(currentVal);

        if (numVal > selectedSourceAvailableWeight) {
            if (warnOver) warnOver.classList.remove('hidden');
            if (warnText) warnText.textContent = `Jumlah melebihi sisa stok yang tersedia (${formatNumber(selectedSourceAvailableWeight.toFixed(0))} Kg)!`;
            if (inputBerat) {
                inputBerat.classList.add('border-red-500', 'bg-red-50/30');
                inputBerat.classList.remove('border-gray-300');
            }
            if (btnSubmit) btnSubmit.disabled = true;
        } else if (numVal <= 0) {
            if (warnOver) warnOver.classList.add('hidden');
            if (inputBerat) {
                inputBerat.classList.remove('border-red-500', 'bg-red-50/30');
                inputBerat.classList.add('border-gray-300');
            }
            if (btnSubmit) btnSubmit.disabled = false;
        } else {
            if (warnOver) warnOver.classList.add('hidden');
            if (inputBerat) {
                inputBerat.classList.remove('border-red-500', 'bg-red-50/30');
                inputBerat.classList.add('border-gray-300');
            }
            if (btnSubmit) btnSubmit.disabled = false;
        }

        updateWacSimulation();
    }

    function gunakanSemuaStok() {
        const inputBerat = document.getElementById('tambah_sumber_berat');
        if (inputBerat && selectedSourceAvailableWeight > 0) {
            inputBerat.value = formatNumberForInput(selectedSourceAvailableWeight);
            onBeratTambahInput(inputBerat.value);
        }
    }

    function updateWacSimulation() {
        const simValTambahan = document.getElementById('sim_val_tambahan');
        const simTotalAkumulasi = document.getElementById('sim_total_akumulasi');
        const simWacBaru = document.getElementById('sim_wac_baru');
        const simDiffBadge = document.getElementById('sim_diff_badge');

        const inputBerat = document.getElementById('tambah_sumber_berat');
        let addedWeight = 0;
        if (inputBerat && inputBerat.value !== '') {
            addedWeight = Math.max(0, parseNum(inputBerat.value));
        }
        let addedPrice = selectedSourcePrice || 0;
        let addedValue = addedWeight * addedPrice;

        let newTotalWeight = BATCH_CURRENT_WEIGHT + addedWeight;
        let newTotalValue = BATCH_CURRENT_VALUE + addedValue;
        let newWac = newTotalWeight > 0 ? (newTotalValue / newTotalWeight) : BATCH_CURRENT_WAC;

        if (simValTambahan) {
            if (addedWeight > 0) {
                simValTambahan.innerHTML = `<strong>+${formatNumber(addedWeight.toFixed(0))} Kg</strong> &times; Rp ${formatNumber(addedPrice.toFixed(0))} = <strong>Rp ${formatNumber(addedValue.toFixed(0))}</strong>`;
            } else {
                simValTambahan.textContent = "+0 Kg \u00d7 Rp 0 = Rp 0";
            }
        }

        if (simTotalAkumulasi) {
            simTotalAkumulasi.textContent = `${formatNumber(newTotalWeight.toFixed(0))} Kg (Rp ${formatNumber(newTotalValue.toFixed(0))})`;
        }

        if (simWacBaru) {
            simWacBaru.textContent = "Rp " + formatNumber(Math.round(newWac).toString());
        }

        if (simDiffBadge) {
            let diff = Math.round(newWac - BATCH_CURRENT_WAC);
            if (addedWeight > 0) {
                if (diff < 0) {
                    simDiffBadge.innerHTML = `<span class="text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">\u2193 Turun Rp ${formatNumber(Math.abs(diff).toString())} / Kg</span>`;
                } else if (diff > 0) {
                    simDiffBadge.innerHTML = `<span class="text-amber-800 bg-amber-50 px-1.5 py-0.5 rounded border border-amber-200">\u2191 Naik Rp ${formatNumber(diff.toString())} / Kg</span>`;
                } else {
                    simDiffBadge.innerHTML = `<span class="text-gray-600 bg-gray-100 px-1.5 py-0.5 rounded border border-gray-200">Sama (\u00b1 Rp 0 / Kg)</span>`;
                }
            } else {
                simDiffBadge.innerHTML = `<span class="text-gray-400">Belum ada perubahan</span>`;
            }
        }
    }

    document.getElementById('formTambahSumberBahan')?.addEventListener('submit', function(e) {
        if (selectedSourceAvailableWeight <= 0) {
            e.preventDefault();
            alert('Silakan pilih sumber bahan terlebih dahulu.');
            return false;
        }
        const inputBerat = document.getElementById('tambah_sumber_berat');
        const numVal = parseNum(inputBerat ? inputBerat.value : 0);
        if (numVal <= 0) {
            e.preventDefault();
            alert('Jumlah bahan yang dimasukkan harus lebih besar dari 0 Kg.');
            if (inputBerat) inputBerat.focus();
            return false;
        }
        if (numVal > selectedSourceAvailableWeight) {
            e.preventDefault();
            alert(`Jumlah bahan yang dimasukkan (${formatNumber(numVal.toFixed(0))} Kg) melebihi sisa stok yang tersedia (${formatNumber(selectedSourceAvailableWeight.toFixed(0))} Kg).`);
            if (inputBerat) inputBerat.focus();
            return false;
        }
    });

    // ==============================================================
    // LOGIKA MODAL RINCIAN PRODUK HASIL AKHIR
    // ==============================================================
    const FINAL_LOGS_BY_PRODUK = <?= json_encode($finalLogsByProduk, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const FINAL_COST_BY_PRODUK = <?= json_encode($costSummaryByProduk, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    function openModalRincianProduk(namaProduk) {
        const modal = document.getElementById('modalRincianProdukFinal');
        const titleEl = document.getElementById('modalRincianProdukTitle');
        const contentEl = document.getElementById('modalRincianProdukContent');
        if (!modal || !contentEl) return;

        if (titleEl) {
            titleEl.textContent = `Rincian Log & Biaya: ${namaProduk}`;
        }

        const cost = FINAL_COST_BY_PRODUK[namaProduk] || null;
        let costBannerHtml = '';
        if (cost) {
            const isRes = (namaProduk.toLowerCase().indexOf('residu') !== -1);
            const isFinal = (cost.status_hpp === 'final');

            // Render list detail pekerja jika ada
            let workersHtml = '';
            if (cost.workers_detail && cost.workers_detail.length > 0) {
                workersHtml = `
                    <div class="mt-2 pt-2 border-t border-gray-100">
                        <span class="text-[10px] font-bold text-gray-700 block mb-1">Rincian Tenaga Kerja yang Dibebankan:</span>
                        <div class="space-y-1 max-h-28 overflow-y-auto pr-1">
                            ${cost.workers_detail.map(w => `
                                <div class="flex justify-between text-[11px] text-gray-600 bg-gray-50 px-2 py-1 rounded">
                                    <span><b>${escapeHtml(w.nama)}</b> (${escapeHtml(w.tahap)})</span>
                                    <span class="font-bold text-gray-800">Rp ${formatNumber(Math.round(w.alokasi).toString())}</span>
                                </div>
                            `).join('')}
                        </div>
                    </div>
                `;
            }

            // Render list detail overhead/bahan tambahan jika ada
            let overheadHtml = '';
            if (cost.overhead_detail && cost.overhead_detail.length > 0) {
                overheadHtml = `
                    <div class="mt-2 pt-2 border-t border-gray-100">
                        <span class="text-[10px] font-bold text-gray-700 block mb-1">Rincian Bahan Tambahan / Overhead Tahap Terkait:</span>
                        <div class="space-y-1 max-h-28 overflow-y-auto pr-1">
                            ${cost.overhead_detail.map(ov => `
                                <div class="flex justify-between text-[11px] text-gray-600 bg-gray-50 px-2 py-1 rounded">
                                    <span><b>${escapeHtml(ov.nama)}</b> (${escapeHtml(ov.tahap)})</span>
                                    <span class="font-bold text-gray-800">Rp ${formatNumber(Math.round(ov.alokasi).toString())}</span>
                                </div>
                            `).join('')}
                        </div>
                    </div>
                `;
            }

            costBannerHtml = `
                <div class="mb-4 p-4 bg-gray-50 border border-gray-200 rounded-2xl space-y-3 text-xs">
                    <div class="flex items-center justify-between pb-2.5 border-b border-gray-200 flex-wrap gap-2">
                        <span class="font-bold text-gray-900 text-sm flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-base ${isRes ? 'text-amber-600' : 'text-emerald-600'}">
                                ${isRes ? 'recycling' : 'inventory_2'}
                            </span>
                            Kalkulasi Process Costing HPP: ${escapeHtml(namaProduk)}
                        </span>
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <span class="px-2 py-0.5 rounded text-[10px] font-bold ${isFinal ? 'bg-emerald-100 text-emerald-900 border border-emerald-300' : 'bg-blue-100 text-blue-900 border border-blue-300'}">
                                ${escapeHtml(cost.status_label || (isFinal ? 'HPP Final (Selesai)' : 'HPP Sementara'))}
                            </span>
                            <span class="px-2 py-0.5 rounded text-[10px] font-bold ${isRes ? 'bg-amber-100 text-amber-900 border border-amber-300' : 'bg-emerald-100 text-emerald-900 border border-emerald-300'}">
                                ${isRes ? 'Produk Residu' : 'Produk Jadi'}
                            </span>
                        </div>
                    </div>

                    <!-- 4 Kartu Metrik Utama -->
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                        <div class="bg-white p-3 rounded-xl border border-gray-200 shadow-2xs">
                            <span class="text-[10px] text-gray-500 block">Total Output:</span>
                            <strong class="text-emerald-800 text-sm font-extrabold">${formatNumber(cost.output_kg.toFixed(0))} ${escapeHtml(cost.satuan)}</strong>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-gray-200 shadow-2xs">
                            <span class="text-[10px] text-gray-500 block">Alokasi Biaya Riil:</span>
                            <strong class="text-gray-900 text-sm font-extrabold">Rp ${formatNumber(Math.round(cost.alokasi_pengeluaran).toString())}</strong>
                            <span class="text-[9px] text-gray-400 block">${(cost.rasio_output * 100).toFixed(1)}% dari Total Batch</span>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-emerald-200 shadow-2xs">
                            <span class="text-[10px] text-emerald-800 font-bold block">HPP Satuan (${escapeHtml(cost.satuan)}):</span>
                            <strong class="text-emerald-700 text-base font-extrabold">Rp ${formatNumber(Math.round(cost.hpp_satuan).toString())}</strong>
                        </div>
                        <div class="bg-white p-3 rounded-xl border border-gray-200 shadow-2xs">
                            <span class="text-[10px] text-gray-500 block">Tahap Terakhir:</span>
                            <strong class="text-gray-800 text-xs font-bold truncate block">${escapeHtml(cost.max_stage_name || '-')}</strong>
                        </div>
                    </div>

                    <!-- Rincian 3 Komponen HPP -->
                    <div class="bg-white p-3.5 rounded-xl border border-gray-200 shadow-2xs space-y-2.5">
                        <h5 class="text-xs font-bold text-gray-900 uppercase tracking-wider pb-1.5 border-b border-gray-100 flex items-center justify-between">
                            <span>Komponen Pembentuk HPP</span>
                            <span class="text-[10px] text-gray-500 font-semibold lowercase">per ${escapeHtml(cost.satuan)}</span>
                        </h5>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 text-xs">
                            <div class="p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                                <span class="text-[10px] text-gray-500 block font-medium">1. Bahan Baku Dasar:</span>
                                <div class="text-sm font-extrabold text-gray-900 mt-0.5">
                                    Rp ${formatNumber(Math.round(cost.hpp_bahan_baku_per_kg || 0).toString())} <span class="text-[10px] text-gray-500">/${escapeHtml(cost.satuan)}</span>
                                </div>
                                <span class="text-[10px] text-gray-500 block mt-0.5">Total: Rp ${formatNumber(Math.round(cost.hpp_bahan_baku || 0).toString())}</span>
                            </div>
                            <div class="p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                                <span class="text-[10px] text-gray-500 block font-medium">2. Tenaga Kerja Tahap Terkait:</span>
                                <div class="text-sm font-extrabold text-gray-900 mt-0.5">
                                    Rp ${formatNumber(Math.round(cost.hpp_upah_per_kg || 0).toString())} <span class="text-[10px] text-gray-500">/${escapeHtml(cost.satuan)}</span>
                                </div>
                                <span class="text-[10px] text-gray-500 block mt-0.5">Total: Rp ${formatNumber(Math.round(cost.hpp_upah || 0).toString())}</span>
                            </div>
                            <div class="p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                                <span class="text-[10px] text-gray-500 block font-medium">3. Tambahan &amp; Overhead Tahap:</span>
                                <div class="text-sm font-extrabold text-gray-900 mt-0.5">
                                    Rp ${formatNumber(Math.round(cost.hpp_overhead_per_kg || 0).toString())} <span class="text-[10px] text-gray-500">/${escapeHtml(cost.satuan)}</span>
                                </div>
                                <span class="text-[10px] text-gray-500 block mt-0.5">Total: Rp ${formatNumber(Math.round(cost.hpp_overhead || 0).toString())}</span>
                            </div>
                        </div>

                        ${workersHtml}
                        ${overheadHtml}
                    </div>

                    ${(!isRes && cost.hpp_beban_penuh && Math.abs(cost.hpp_beban_penuh - cost.hpp_satuan) > 1) ? `
                        <div class="pt-1.5 border-t border-dashed border-gray-200 flex justify-between items-center text-[11px] text-gray-600 bg-emerald-50/50 p-2 rounded-lg">
                            <span>HPP Beban Penuh (100% biaya batch ke produk ini):</span>
                            <span>HPP Beban Penuh (Jika seluruh biaya batch diserap tunggal oleh produk ini):</span>
                            <strong class="text-emerald-900 font-bold">Rp ${formatNumber(Math.round(cost.hpp_beban_penuh).toString())} / ${escapeHtml(cost.satuan)}</strong>
                        </div>
                    ` : ''}
                </div>
            `;
        }

        const logs = FINAL_LOGS_BY_PRODUK[namaProduk] || [];
        if (logs.length === 0) {
            contentEl.innerHTML = costBannerHtml + `
                <div class="p-8 text-center bg-gray-50 rounded-xl border border-dashed border-gray-200">
                    <span class="material-symbols-outlined text-gray-400 text-3xl mb-1">inventory_2</span>
                    <p class="text-xs font-semibold text-gray-600">Belum ada catatan log untuk produk ini.</p>
                </div>
            `;
        } else {
            let totalKg = 0;
            let rowsHtml = logs.map((item) => {
                const kg = parseFloat(item.jumlah_kg) || 0;
                totalKg += kg;
                let tglFormatted = item.tanggal;
                try {
                    const parts = item.tanggal.split('-');
                    if (parts.length === 3) {
                        tglFormatted = `${parts[2]}/${parts[1]}/${parts[0]}`;
                    }
                } catch (e) {}
                return `
                    <tr class="hover:bg-gray-50/60 transition">
                        <td class="px-3.5 py-2.5 text-gray-600 font-medium whitespace-nowrap">${escapeHtml(tglFormatted)}</td>
                        <td class="px-3.5 py-2.5 font-bold text-gray-800">${escapeHtml(item.nama_tahap)}</td>
                        <td class="px-3.5 py-2.5 text-right font-extrabold text-emerald-700 whitespace-nowrap">${formatNumber(kg.toFixed(0))} Kg</td>
                        <td class="px-3.5 py-2.5 text-gray-500 text-[11px]">${escapeHtml(item.catatan || '-')}</td>
                    </tr>
                `;
            }).join('');

            contentEl.innerHTML = costBannerHtml + `
                <div class="overflow-x-auto border border-gray-100 rounded-xl">
                    <table class="w-full text-xs text-left">
                        <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase text-[10px]">
                            <tr>
                                <th class="px-3.5 py-2.5">Tanggal</th>
                                <th class="px-3.5 py-2.5">Tahap Asal</th>
                                <th class="px-3.5 py-2.5 text-right">Jumlah Output</th>
                                <th class="px-3.5 py-2.5">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 bg-white">
                            ${rowsHtml}
                        </tbody>
                        <tfoot class="bg-emerald-50/70 font-bold text-gray-900 border-t border-emerald-200">
                            <tr>
                                <td colspan="2" class="px-3.5 py-2.5 text-right uppercase tracking-wider text-[10px] text-gray-600 font-bold">Total Batch Ini:</td>
                                <td class="px-3.5 py-2.5 text-right text-emerald-800 font-extrabold text-xs whitespace-nowrap">${formatNumber(totalKg.toFixed(0))} Kg</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            `;
        }

        modal.classList.remove('hidden');
    }

    function closeModalRincianProduk() {
        const modal = document.getElementById('modalRincianProdukFinal');
        if (modal) modal.classList.add('hidden');
    }
</script>

<?php include "../partials/footer.php"; ?>