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

/** Helpers copied from pembelian-awal to maintain consistency **/
function get_proses_by_urutan($conn, $id_bahan, $urutan)
{
    $sql = "SELECT id, nama_proses FROM bb_proses_master WHERE id_bahan = ? AND urutan_tahap = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $id_bahan, $urutan);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    return $res;
}

function get_min_urutan($conn, $id_bahan)
{
    $sql = "SELECT MIN(urutan_tahap) as min_u FROM bb_proses_master WHERE id_bahan = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id_bahan);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row['min_u'] !== null ? (int)$row['min_u'] : null;
}

function get_next_urutan($conn, $id_bahan, $urutan)
{
    $sql = "SELECT urutan_tahap FROM bb_proses_master WHERE id_bahan = ? AND urutan_tahap > ? ORDER BY urutan_tahap ASC LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $id_bahan, $urutan);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['urutan_tahap'] : null;
}

function get_prev_urutan($conn, $id_bahan, $urutan)
{
    $sql = "SELECT urutan_tahap FROM bb_proses_master WHERE id_bahan = ? AND urutan_tahap < ? ORDER BY urutan_tahap DESC LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $id_bahan, $urutan);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int)$row['urutan_tahap'] : null;
}

function calc_remaining_for_next_stage($conn, $idPembelian, $nextStage)
{
    $idPembelian = (int)$idPembelian;
    $nextStage = (int)$nextStage;
    if ($nextStage <= 0) return 0;

    // Ambil id_bahan
    $resBahan = $conn->query("SELECT id_bahan, berat_awal FROM bb_pembelian_awal WHERE id = $idPembelian");
    $rowBahan = $resBahan->fetch_assoc();
    $id_bahan = $rowBahan['id_bahan'];
    $berat_awal = (float)$rowBahan['berat_awal'];

    $min_urutan = get_min_urutan($conn, $id_bahan);

    if ($nextStage === $min_urutan) {
        $sql2 = "SELECT COALESCE(SUM(pd.berat_masuk),0) AS processed FROM bb_proses_detail pd
                 JOIN bb_proses_master pm ON pm.id = pd.id_proses_master
                 WHERE pd.id_pembelian = ? AND pm.urutan_tahap = ?";
        $stmt = $conn->prepare($sql2);
        $stmt->bind_param("ii", $idPembelian, $nextStage);
        $stmt->execute();
        $processed = (float)$stmt->get_result()->fetch_assoc()['processed'];
        return max(0, round($berat_awal - $processed, 2));
    } else {
        $prev = get_prev_urutan($conn, $id_bahan, $nextStage);
        if ($prev === null) return 0;

        $sqlPrevOut = "SELECT COALESCE(SUM(pd.berat_keluar),0) AS prev_out FROM bb_proses_detail pd
                       JOIN bb_proses_master pm ON pm.id = pd.id_proses_master
                       WHERE pd.id_pembelian = ? AND pm.urutan_tahap = ?";
        $stmt = $conn->prepare($sqlPrevOut);
        $stmt->bind_param("ii", $idPembelian, $prev);
        $stmt->execute();
        $prev_out = (float)$stmt->get_result()->fetch_assoc()['prev_out'];

        $sqlConsumed = "SELECT COALESCE(SUM(pd.berat_masuk),0) AS consumed FROM bb_proses_detail pd
                         JOIN bb_proses_master pm ON pm.id = pd.id_proses_master
                         WHERE pd.id_pembelian = ? AND pm.urutan_tahap = ?";
        $stmt = $conn->prepare($sqlConsumed);
        $stmt->bind_param("ii", $idPembelian, $nextStage);
        $stmt->execute();
        $consumed = (float)$stmt->get_result()->fetch_assoc()['consumed'];
        return max(0, round($prev_out - $consumed, 2));
    }
}


// Ambil list produksi (aktif, dihentikan, dan dibatalkan — kecuali yang selesai/siap_jual)
$queryProduksi = "
    SELECT 
        CASE 
            WHEN COALESCE(pd.metode_produksi, 'tertimbang') = 'belum_tertimbang' 
            THEN CASE 
                WHEN pd.id_penampungan IS NOT NULL AND pd.id_penampungan > 0 THEN CONCAT('GROUP-BT-PN-', pd.id_penampungan)
                WHEN pd.kode_produksi IS NOT NULL AND pd.kode_produksi != '' THEN CONCAT('GROUP-BT-PRD-', pd.kode_produksi)
                ELSE CONCAT('GROUP-BT-PA-', pd.id_pembelian)
            END
            ELSE COALESCE(pd.kode_produksi, CONCAT('SINGLE-', pd.id_pembelian))
        END as batch_key,
        MAX(pd.kode_produksi) as kode_produksi,
        MIN(pd.id_pembelian) as sample_id_pembelian,
        MAX(pd.id_penampungan) as id_penampungan,
        MAX(pa.kode_batch) as sample_batch_pembelian,
        MAX(bm.id) as id_bahan,
        MAX(bm.nama_bahan) as nama_bahan,
        MAX(bm.satuan) as satuan,
        COALESCE(MAX(pd.metode_produksi), 'tertimbang') as metode_produksi,
        COALESCE(MAX(pd.status_batch), 'berjalan') as status_batch,
        MAX(pd.hpp_temporary) as hpp_temporary,
        MAX(pd.hpp_final) as hpp_final,
        COALESCE(MAX(pm.urutan_tahap), 0) as current_tahap_urutan,
        MAX(CASE WHEN pd.status = 'dihentikan' THEN 1 ELSE 0 END) as is_dihentikan,
        (MIN(CASE WHEN pd.status IN ('aktif','dihentikan') THEN 1 ELSE 0 END) = 0
         AND MAX(CASE WHEN pd.status = 'batal' THEN 1 ELSE 0 END) = 1) as is_dibatalkan,
        SUM(CASE 
            WHEN pd.status = 'batal' THEN 0
            WHEN last_stage.max_urutan = 0 THEN pd.berat_masuk 
            WHEN COALESCE(pm.urutan_tahap, 0) = last_stage.max_urutan THEN pd.berat_keluar 
            ELSE 0 
        END) as total_berat_akhir_tahap_ini,
        COUNT(DISTINCT pd.id_pembelian) as total_suppliers,
        COUNT(DISTINCT pd.kode_produksi) as total_sub_batches,
        GROUP_CONCAT(DISTINCT s.nama_supplier SEPARATOR ', ') as supplier_names,
        GROUP_CONCAT(DISTINCT pn.nama_penampungan SEPARATOR ', ') as penampungan_names,
        GROUP_CONCAT(DISTINCT c.container_number SEPARATOR ', ') as container_numbers,
        GROUP_CONCAT(DISTINCT COALESCE(tr.no_plat, pa.truk_no_plat) SEPARATOR ', ') as truck_plates,
        GROUP_CONCAT(DISTINCT CASE WHEN (c.id IS NOT NULL OR pa.id_kontainer IS NOT NULL) THEN NULL WHEN (pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR tr.id IS NOT NULL OR pa.truk_no_plat IS NOT NULL) THEN pa.kode_batch ELSE NULL END SEPARATOR ', ') as truck_batches,
        GROUP_CONCAT(DISTINCT CASE WHEN (c.id IS NOT NULL OR pa.id_kontainer IS NOT NULL OR pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR tr.id IS NOT NULL OR pa.truk_no_plat IS NOT NULL) THEN NULL ELSE pa.kode_batch END SEPARATOR ', ') as supplier_batches,
        MIN(pd.created_at) as batch_created_at,
        SUM(CASE WHEN pd.berat_masuk > 0 AND pd.berat_keluar > 0 AND pd.status = 'aktif' THEN pd.berat_masuk ELSE 0 END) as total_input_terverifikasi,
        SUM(CASE WHEN pd.berat_masuk > 0 AND pd.berat_keluar > 0 AND pd.status = 'aktif' THEN (pd.berat_masuk - pd.berat_keluar) ELSE 0 END) as total_susut_terverifikasi,
        MAX(CASE WHEN pd.berat_masuk > 0 AND pd.berat_keluar = 0 AND pd.status = 'aktif' AND pd.tahap_ke > 0 THEN 1 ELSE 0 END) as ada_tahap_belum_output,
        MAX(CASE WHEN pd.tahap_ke = 0 AND pd.catatan IS NOT NULL AND TRIM(pd.catatan) != '' THEN pd.catatan END) as catatan_batch
    FROM bb_proses_detail pd
    JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
    JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN bb_penampungan pn ON pn.id = pd.id_penampungan
    LEFT JOIN containers c ON (c.id = pd.id_kontainer OR c.id = pa.id_kontainer)
    LEFT JOIN bb_truk tr ON (tr.id = pd.id_truk OR tr.id = pa.id_truk)
    LEFT JOIN bb_proses_master pm ON pm.id = pd.id_proses_master
    LEFT JOIN (
        SELECT 
            CASE 
                WHEN COALESCE(pd3.metode_produksi, 'tertimbang') = 'belum_tertimbang' 
                THEN CASE 
                    WHEN pd3.id_penampungan IS NOT NULL AND pd3.id_penampungan > 0 THEN CONCAT('GROUP-BT-PN-', pd3.id_penampungan)
                    WHEN pd3.kode_produksi IS NOT NULL AND pd3.kode_produksi != '' THEN CONCAT('GROUP-BT-PRD-', pd3.kode_produksi)
                    ELSE CONCAT('GROUP-BT-PA-', pd3.id_pembelian)
                END
                ELSE COALESCE(pd3.kode_produksi, CONCAT('SINGLE-', pd3.id_pembelian))
            END as bk3, 
            COALESCE(MAX(pm3.urutan_tahap), 0) as max_urutan
        FROM bb_proses_detail pd3
        LEFT JOIN bb_proses_master pm3 ON pm3.id = pd3.id_proses_master
        GROUP BY bk3
    ) last_stage ON (
        CASE 
            WHEN COALESCE(pd.metode_produksi, 'tertimbang') = 'belum_tertimbang' 
            THEN CASE 
                WHEN pd.id_penampungan IS NOT NULL AND pd.id_penampungan > 0 THEN CONCAT('GROUP-BT-PN-', pd.id_penampungan)
                WHEN pd.kode_produksi IS NOT NULL AND pd.kode_produksi != '' THEN CONCAT('GROUP-BT-PRD-', pd.kode_produksi)
                ELSE CONCAT('GROUP-BT-PA-', pd.id_pembelian)
            END
            ELSE COALESCE(pd.kode_produksi, CONCAT('SINGLE-', pd.id_pembelian))
        END
    ) = last_stage.bk3
    WHERE COALESCE(pd.status_batch, 'berjalan') != 'closed'
    GROUP BY batch_key
    ORDER BY MAX(pd.created_at) DESC
";
$resultProduksi = $conn->query($queryProduksi);
$rowsProduksi = [];
$total_tersisa_grand = 0;
$grand_susut_terverifikasi = 0;
$grand_input_terverifikasi = 0;
$ada_susut_terverifikasi_grand = false;
$ada_batch_belum_output_grand = false;

if ($resultProduksi && $resultProduksi->num_rows > 0) {
    while ($r = $resultProduksi->fetch_assoc()) {
        $rowsProduksi[] = $r;
        if (!($r['is_dibatalkan'] ?? false)) {
            $total_tersisa_grand += (float)$r['total_berat_akhir_tahap_ini'];
        }
        $s_in = (float)($r['total_input_terverifikasi'] ?? 0);
        $s_susut = (float)($r['total_susut_terverifikasi'] ?? 0);
        if ($s_in > 0 && $s_susut >= 0) {
            $ada_susut_terverifikasi_grand = true;
            $grand_susut_terverifikasi += $s_susut;
            $grand_input_terverifikasi += $s_in;
        }
        if ((int)($r['ada_tahap_belum_output'] ?? 0) === 1) {
            $ada_batch_belum_output_grand = true;
        }
    }
}
$grand_pct_susut = ($grand_input_terverifikasi > 0 && $ada_susut_terverifikasi_grand)
    ? round(($grand_susut_terverifikasi / $grand_input_terverifikasi) * 100, 1)
    : null;

// Query produksi yang sudah SELESAI / CLOSING BATCH
$querySelesai = "
    SELECT 
        CASE 
            WHEN COALESCE(pd.metode_produksi, 'tertimbang') = 'belum_tertimbang' 
            THEN CASE 
                WHEN pd.id_penampungan IS NOT NULL AND pd.id_penampungan > 0 THEN CONCAT('GROUP-BT-PN-', pd.id_penampungan)
                WHEN pd.kode_produksi IS NOT NULL AND pd.kode_produksi != '' THEN CONCAT('GROUP-BT-PRD-', pd.kode_produksi)
                ELSE CONCAT('GROUP-BT-PA-', pd.id_pembelian)
            END
            ELSE COALESCE(pd.kode_produksi, CONCAT('SINGLE-', pd.id_pembelian))
        END as batch_key,
        MAX(pd.kode_produksi) as kode_produksi,
        MIN(pd.id_pembelian) as sample_id_pembelian,
        MAX(pa.kode_batch) as sample_batch_pembelian,
        MAX(bm.id) as id_bahan,
        MAX(bm.nama_bahan) as nama_bahan,
        MAX(bm.satuan) as satuan,
        COALESCE(MAX(pd.metode_produksi), 'tertimbang') as metode_produksi,
        COALESCE(MAX(pd.status_batch), 'closed') as status_batch,
        MAX(pd.hpp_final) as hpp_final,
        GROUP_CONCAT(DISTINCT s.nama_supplier SEPARATOR ', ') as supplier_names,
        GROUP_CONCAT(DISTINCT pn.nama_penampungan SEPARATOR ', ') as penampungan_names,
        GROUP_CONCAT(DISTINCT c.container_number SEPARATOR ', ') as container_numbers,
        GROUP_CONCAT(DISTINCT COALESCE(tr.no_plat, pa.truk_no_plat) SEPARATOR ', ') as truck_plates,
        GROUP_CONCAT(DISTINCT CASE WHEN (c.id IS NOT NULL OR pa.id_kontainer IS NOT NULL) THEN NULL WHEN (pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR tr.id IS NOT NULL OR pa.truk_no_plat IS NOT NULL) THEN pa.kode_batch ELSE NULL END SEPARATOR ', ') as truck_batches,
        GROUP_CONCAT(DISTINCT CASE WHEN (c.id IS NOT NULL OR pa.id_kontainer IS NOT NULL OR pa.sumber_bahan = 'truk' OR pa.id_truk IS NOT NULL OR tr.id IS NOT NULL OR pa.truk_no_plat IS NOT NULL) THEN NULL ELSE pa.kode_batch END SEPARATOR ', ') as supplier_batches,
        COUNT(DISTINCT pd.kode_produksi) as total_sub_batches,
        MIN(pd.created_at) as batch_created_at,
        MAX(pd.created_at) as closed_at,
        MAX(CASE WHEN pd.tahap_ke = 0 AND pd.catatan IS NOT NULL AND TRIM(pd.catatan) != '' THEN pd.catatan END) as catatan_batch
    FROM bb_proses_detail pd
    JOIN bb_pembelian_awal pa ON pa.id = pd.id_pembelian
    JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN bb_penampungan pn ON pn.id = pd.id_penampungan
    LEFT JOIN containers c ON (c.id = pd.id_kontainer OR c.id = pa.id_kontainer)
    LEFT JOIN bb_truk tr ON (tr.id = pd.id_truk OR tr.id = pa.id_truk)
    WHERE COALESCE(pd.status_batch, 'berjalan') = 'closed'
    GROUP BY batch_key
    ORDER BY MAX(pd.created_at) DESC
";
$resultSelesai = $conn->query($querySelesai);
?>

<?php
/** Helper to get current stage name inside the loop since subqueries in SELECT with GROUP BY can be tricky **/
function get_stage_name($conn, $id_bahan, $urutan, $kode_produksi = '')
{
    if (!empty($kode_produksi)) {
        $stmt2 = $conn->prepare("SELECT nama_tahap FROM bb_proses_detail WHERE kode_produksi = ? AND tahap_ke = ? AND status = 'aktif' AND nama_tahap IS NOT NULL LIMIT 1");
        $stmt2->bind_param("si", $kode_produksi, $urutan);
        $stmt2->execute();
        $r2 = $stmt2->get_result()->fetch_assoc();
        if (!empty($r2['nama_tahap'])) return $r2['nama_tahap'];
    }
    if ($urutan <= 0) return 'Persiapan';
    $stmt = $conn->prepare("SELECT nama_proses FROM bb_proses_master WHERE id_bahan = ? AND urutan_tahap = ? LIMIT 1");
    $stmt->bind_param("ii", $id_bahan, $urutan);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    return $res['nama_proses'] ?? ('Tahap ' . $urutan);
}

/** Helper to format complete source names (containers, trucks, penampungan, suppliers) **/
function get_complete_sumber_info($container_numbers, $penampungan_names, $supplier_names, $total_suppliers = 1, $truck_plates = '', $truck_batches = '', $supplier_batches = '')
{
    $parts = [];
    if (!empty($penampungan_names)) {
        return 'Penampungan: ' . htmlspecialchars($penampungan_names);
    }
    if (!empty($container_numbers)) {
        $parts[] = 'Kontainer: ' . htmlspecialchars($container_numbers);
    }
    if (!empty($truck_batches)) {
        $parts[] = 'Truk: ' . htmlspecialchars($truck_batches);
    } elseif (!empty($truck_plates)) {
        $parts[] = 'Truk: ' . htmlspecialchars($truck_plates);
    }
    if (!empty($supplier_batches)) {
        $parts[] = 'Supplier: ' . htmlspecialchars($supplier_batches);
    } elseif (!empty($supplier_names)) {
        $parts[] = 'Supplier: ' . htmlspecialchars($supplier_names);
    }
    if (empty($parts)) {
        $parts[] = ((int)$total_suppliers > 1 ? $total_suppliers . ' Supplier' : 'Pembelian');
    }
    return implode(' | ', $parts);
}
?>

<?php
$activeMenu = "productions";
$activeModule = "Dashboard Produksi";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">
    <div class="flex flex-col sm:flex-row justify-between sm:items-center mb-8">
        <div>
            <h1 class="text-2xl font-semibold text-gray-900 tracking-tight">Proses Produksi</h1>
            <p class="text-sm text-gray-500">Kelola alur produksi dari bahan mentah hingga siap jual.</p>
        </div>
        <div class="flex gap-2 mt-4 sm:mt-0 flex-wrap">
            <button onclick="openMulaiProduksi()"
                class="inline-flex items-center gap-2 bg-blue-600 hover:bg-blue-700 text-white px-4 py-2.5 rounded-xl font-medium text-sm shadow-sm transition">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                </svg>
                Mulai Produksi
            </button>
        </div>
    </div>

    <?php if (isset($_SESSION['success'])): ?>
        <div class="mb-6 p-4 bg-green-50 border border-green-200 text-green-800 rounded-xl text-sm flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 shadow-sm">
            <div class="flex items-center gap-2.5">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-green-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <div class="font-medium"><?= $_SESSION['success']; ?></div>
            </div>
            <?php if (isset($_SESSION['closing_detail_url'])): ?>
                <a href="<?= $_SESSION['closing_detail_url']; ?>" class="inline-flex items-center gap-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2 rounded-xl text-xs transition shrink-0 shadow-sm">
                    Lihat Detail HPP & Penyusutan
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                    </svg>
                </a>
            <?php endif; ?>
        </div>
        <?php
        unset($_SESSION['success']);
        unset($_SESSION['closing_detail_url']);
        ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
        <div class="mb-6 p-4 bg-rose-50 border border-rose-200 text-rose-800 rounded-xl text-sm flex items-center gap-2.5 shadow-sm">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-rose-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
            </svg>
            <div class="font-medium"><?= $_SESSION['error']; ?></div>
        </div>
        <?php unset($_SESSION['error']); ?>
    <?php endif; ?>

    <!-- SUMMARY KPI CARDS (PRODUKSI BERJALAN & PENYUSUTAN) -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
        <!-- Card 1: Total Batch Berjalan -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex items-center justify-between">
            <div>
                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Produksi Berjalan</p>
                <h3 class="text-2xl font-extrabold text-blue-900 mt-1"><?= count($rowsProduksi) ?> <span class="text-sm font-semibold text-blue-500">Batch</span></h3>
                <p class="text-[11px] text-gray-400 mt-1">Total alur & batch aktif saat ini</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-blue-50 text-blue-600 flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-2xl">precision_manufacturing</span>
            </div>
        </div>

        <!-- Card 2: Total Bahan Tersisa -->
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex items-center justify-between">
            <div>
                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Bahan Tersisa</p>
                <h3 class="text-2xl font-extrabold text-emerald-900 mt-1"><?= number_format($total_tersisa_grand, 0, ',', '.') ?> <span class="text-sm font-semibold text-emerald-500">Kg</span></h3>
                <p class="text-[11px] text-gray-400 mt-1">Stok berjalan pada tahap produksi</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-2xl">inventory</span>
            </div>
        </div>

        <!-- Card 3: Akumulasi Penyusutan Sementara -->
        <?php if ($ada_susut_terverifikasi_grand): ?>
            <div class="bg-rose-50 p-5 rounded-2xl shadow-2xs border border-rose-200 flex items-center justify-between">
                <div>
                    <div class="flex items-center gap-1.5 mb-1">
                        <p class="text-xs font-semibold text-rose-700 uppercase tracking-wider">Akumulasi Penyusutan</p>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-bold bg-rose-200/80 text-rose-800">Sementara</span>
                    </div>
                    <h3 class="text-2xl font-extrabold text-rose-700 mt-0.5">
                        <?= number_format($grand_susut_terverifikasi, 0, ',', '.') ?>
                        <span class="text-sm font-semibold text-rose-500">Kg</span>
                    </h3>
                    <div class="flex items-center gap-2 mt-1">
                        <?php if ($grand_pct_susut !== null): ?>
                            <span class="text-[11px] text-rose-600 font-bold"><?= number_format($grand_pct_susut, 1, ',', '.') ?>% dari input</span>
                        <?php endif; ?>
                        <?php if ($ada_batch_belum_output_grand): ?>
                            <span class="text-[10px] text-amber-700 italic">⚠ Ada tahap belum output</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="w-12 h-12 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-2xl">trending_down</span>
                </div>
            </div>
        <?php elseif ($ada_batch_belum_output_grand): ?>
            <div class="bg-amber-50 p-5 rounded-2xl shadow-2xs border border-amber-200 flex items-center justify-between">
                <div>
                    <div class="flex items-center gap-1.5 mb-1">
                        <p class="text-xs font-semibold text-amber-700 uppercase tracking-wider">Akumulasi Penyusutan</p>
                    </div>
                    <h3 class="text-lg font-extrabold text-amber-800 mt-1">Belum Diketahui</h3>
                    <p class="text-[11px] text-amber-600 mt-1">Isi output/hasil timbang pada tahap yang sudah ada input</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-amber-100 text-amber-600 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-2xl">hourglass_empty</span>
                </div>
            </div>
        <?php else: ?>
            <div class="bg-gray-50 p-5 rounded-2xl shadow-2xs border border-gray-200 flex items-center justify-between">
                <div>
                    <div class="flex items-center gap-1.5 mb-1">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Akumulasi Penyusutan</p>
                    </div>
                    <h3 class="text-lg font-bold text-gray-400 mt-1">Belum Diketahui</h3>
                    <p class="text-[11px] text-gray-400 mt-1">Belum ada data input dan output yang bisa dibandingkan</p>
                </div>
                <div class="w-12 h-12 rounded-xl bg-gray-200/60 text-gray-400 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-2xl">help_outline</span>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Tabs Navigation -->
    <div class="mb-6 border-b border-gray-200">
        <nav class="-mb-px flex gap-6">
            <button id="tabBerjalanBtn" onclick="switchTab('berjalan')" class="py-3 px-1 border-b-2 font-bold text-sm text-blue-600 border-blue-600 flex items-center gap-2 transition">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                </svg>
                Produksi Berjalan (<?= count($rowsProduksi) ?>)
            </button>
            <button id="tabSelesaiBtn" onclick="switchTab('selesai')" class="py-3 px-1 border-b-2 font-medium text-sm text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 flex items-center gap-2 transition">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                Riwayat Produksi Selesai (<?= $resultSelesai ? $resultSelesai->num_rows : 0 ?>)
            </button>
        </nav>
    </div>

    <!-- Active Production Table Container -->
    <div id="sectionBerjalan">
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
            <div class="p-5 border-b border-gray-100 bg-gray-50/50 flex justify-between items-center flex-wrap gap-4">
                <h3 class="font-semibold text-gray-800">Daftar Produksi Berjalan</h3>
                <div class="flex items-center gap-4 flex-1 max-w-2xl justify-end">
                    <input id="searchInput" type="text" placeholder="Cari produksi atau bahan..."
                        class="w-full md:w-64 px-3 py-1.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-blue-500 outline-none transition">
                    <div class="text-xs text-gray-500 whitespace-nowrap">
                        Tampilkan
                        <select id="rowsPerPage" class="border border-gray-300 rounded-lg px-1 py-1 outline-none focus:ring-2 focus:ring-blue-500">
                            <option value="10" selected>10</option>
                            <option value="25">25</option>
                            <option value="50">50</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase tracking-wider">
                        <tr>
                            <th class="px-6 py-3">Produksi / Batch</th>
                            <th class="px-6 py-3">Bahan</th>
                            <th class="px-6 py-3">Tahap Saat Ini</th>
                            <th class="px-6 py-3 text-right">Tersisa</th>
                            <th class="px-6 py-3 text-center">Penyusutan</th>
                            <th class="px-6 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="productionTable" class="divide-y divide-gray-100">
                        <?php if (!empty($rowsProduksi)): ?>
                            <?php foreach ($rowsProduksi as $row):
                                $kode_produksi      = $row['kode_produksi'];
                                $id_pembelian       = $row['sample_id_pembelian'];
                                $id_bahan           = $row['id_bahan'];
                                $metode_produksi    = $row['metode_produksi'];
                                $is_dihentikan      = (bool)$row['is_dihentikan'];
                                $is_dibatalkan      = (bool)$row['is_dibatalkan'];
                                $is_stopped         = $is_dihentikan || $is_dibatalkan;
                                $current_tahap_nama = ($row['current_tahap_urutan'] == 0) ? 'Persiapan' : get_stage_name($conn, $id_bahan, $row['current_tahap_urutan'], $kode_produksi);

                                $next_urutan  = $is_stopped ? null : get_next_urutan($conn, $id_bahan, $row['current_tahap_urutan']);
                                $next_process = $next_urutan ? get_proses_by_urutan($conn, $id_bahan, $next_urutan) : null;

                                $remaining = (float)$row['total_berat_akhir_tahap_ini'];
                                if (!$is_dibatalkan) $total_tersisa_grand += $remaining;

                                $row_class = $is_dibatalkan ? 'bg-gray-100 opacity-75' : ($is_dihentikan ? 'bg-red-50' : 'hover:bg-gray-50');

                                // Penyusutan akumulasi
                                $idx_susut_input = (float)($row['total_input_terverifikasi'] ?? 0);
                                $idx_susut_val   = (float)($row['total_susut_terverifikasi'] ?? 0);
                                $idx_belum_out   = (int)($row['ada_tahap_belum_output'] ?? 0);
                                $idx_pct_susut   = ($idx_susut_input > 0) ? round(($idx_susut_val / $idx_susut_input) * 100, 1) : null;
                                $idx_ada_susut   = ($idx_susut_input > 0 && $idx_susut_val >= 0);
                            ?>
                                <tr class="data-row <?= $row_class ?> transition" data-remaining="<?= $remaining ?>">
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-2 flex-wrap mb-1">
                                            <span class="font-mono font-bold text-blue-700 bg-blue-50 border border-blue-200 px-2.5 py-1 rounded-lg text-xs shadow-sm <?= $is_dibatalkan ? 'line-through text-gray-400' : '' ?>">
                                                <?= htmlspecialchars($kode_produksi ?: ($row['sample_batch_pembelian'] ?? ('PRD-ID #' . $id_pembelian))) ?>
                                            </span>
                                            <?php if (!$is_dibatalkan): ?>
                                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-300">
                                                    Produksi
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <?php
                                        $sumber_info = get_complete_sumber_info($row['container_numbers'] ?? '', $row['penampungan_names'] ?? '', $row['supplier_names'] ?? '', $row['total_suppliers'] ?? 1, $row['truck_plates'] ?? '', $row['truck_batches'] ?? '', $row['supplier_batches'] ?? '');
                                        ?>
                                        <div class="text-[11px] text-gray-600 font-medium">
                                            <?= $sumber_info ?>
                                        </div>
                                        <?php if (!empty($row['catatan_batch'])): ?>
                                            <div class="mt-1.5 flex items-center gap-1 text-[11px] text-amber-800 bg-amber-50 border border-amber-200/80 px-2 py-0.5 rounded-md max-w-full" title="Catatan Batch: <?= htmlspecialchars($row['catatan_batch']) ?>">
                                                <span class="material-symbols-outlined text-[13px] text-amber-600 shrink-0">notes</span>
                                                <span class="truncate"><em><?= htmlspecialchars($row['catatan_batch']) ?></em></span>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($is_dihentikan): ?>
                                            <span class="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded text-[10px] font-bold bg-red-100 text-red-700 border border-red-300">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M4.93 4.93l14.14 14.14M4.93 19.07L19.07 4.93" />
                                                </svg>
                                                Produksi Dihentikan
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($is_dibatalkan): ?>
                                            <span class="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded text-[10px] font-bold bg-gray-200 text-gray-500 border border-gray-300">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                                Dibatalkan
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 <?= $is_dibatalkan ? 'text-gray-400' : 'font-medium text-gray-800' ?>"><?= htmlspecialchars($row['nama_bahan']) ?></td>
                                    <td class="px-6 py-4">
                                        <?php if ($is_dibatalkan): ?>
                                            <span class="px-2.5 py-1 rounded-full bg-gray-100 text-gray-400 text-[10px] font-semibold uppercase">Produksi Dibatalkan</span>
                                        <?php elseif ($is_dihentikan): ?>
                                            <span class="px-2.5 py-1 rounded-full bg-red-50 text-red-600 text-[10px] font-semibold uppercase"><?= htmlspecialchars($current_tahap_nama) ?> (Dihentikan)</span>
                                        <?php else: ?>
                                            <span class="px-2.5 py-1 rounded-full bg-blue-50 text-blue-800 border border-blue-200 text-[10px] font-bold uppercase">
                                                Produksi Harian Berjalan
                                            </span>
                                            <?php if ($row['current_tahap_urutan'] > 0 || ($current_tahap_nama !== 'Persiapan' && !empty($current_tahap_nama))): ?>
                                                <div class="text-[11px] text-gray-500 font-medium mt-1">
                                                    Tahap: <strong class="text-gray-700"><?= htmlspecialchars($current_tahap_nama) ?></strong>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 text-right font-bold <?= $is_dibatalkan ? 'text-gray-400' : ($is_dihentikan ? 'text-red-600' : 'text-blue-900') ?>">
                                        <?= $is_dibatalkan ? '-' : number_format($remaining, 0, ',', '.') . ' ' . htmlspecialchars($row['satuan']) ?>
                                    </td>
                                    <!-- Cell Penyusutan -->
                                    <td class="px-6 py-4 text-center">
                                        <?php if ($is_dibatalkan): ?>
                                            <span class="text-gray-300 text-xs">—</span>
                                        <?php elseif ($idx_ada_susut): ?>
                                            <div class="inline-flex flex-col items-center">
                                                <span class="text-rose-700 font-extrabold text-sm"><?= number_format($idx_susut_val, 0, ',', '.') ?> <span class="text-xs font-semibold"><?= htmlspecialchars($row['satuan']) ?></span></span>
                                                <?php if ($idx_pct_susut !== null): ?>
                                                    <span class="text-[10px] text-rose-500 font-bold"><?= number_format($idx_pct_susut, 1, ',', '.') ?>%</span>
                                                <?php endif; ?>
                                                <?php if ($idx_belum_out): ?>
                                                    <span class="text-[9px] text-amber-500 italic">+ ada tahap belum selesai</span>
                                                <?php endif; ?>
                                            </div>
                                        <?php elseif ($idx_belum_out): ?>
                                            <span class="text-[11px] text-amber-600 font-semibold">⏳ Belum Diketahui</span>
                                        <?php else: ?>
                                            <span class="text-gray-300 text-xs">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 text-center">
                                        <div class="flex justify-center gap-2 flex-wrap">
                                            <?php if (!$is_dibatalkan): ?>
                                                <a href="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?><?= !empty($kode_produksi) ? '&kode_produksi=' . urlencode($kode_produksi) : '' ?>"
                                                    class="px-3.5 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition inline-flex items-center gap-1.5 shadow-sm">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                                    </svg>
                                                    Kelola Produksi Harian
                                                </a>
                                            <?php endif; ?>
                                            <button onclick="confirmHapusProduksi('<?= htmlspecialchars(addslashes($kode_produksi)) ?>', <?= (int)$id_pembelian ?>, '<?= htmlspecialchars(addslashes($kode_produksi ?: ('Batch #' . $id_pembelian))) ?>', <?= (int)($row['id_penampungan'] ?? 0) ?>)"
                                                class="px-2.5 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-xl text-xs font-bold transition inline-flex items-center gap-1 shadow-2xs"
                                                title="Hapus Proses Produksi & Kembalikan Bahan">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                                Hapus
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="px-6 py-10 text-center text-gray-500">Belum ada proses produksi yang berjalan.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot class="bg-gray-800 text-yellow-400 font-bold uppercase">
                        <tr>
                            <td colspan="3" class="px-6 py-4 text-right">Grand Total Tersisa</td>
                            <td id="footerTotalRemaining" class="px-6 py-4 text-right"><?= number_format($total_tersisa_grand, 0, ',', '.') ?></td>
                            <td class="px-6 py-4 text-center font-bold text-xs <?= $ada_susut_terverifikasi_grand ? 'text-rose-400' : 'text-gray-400' ?>">
                                <?= $ada_susut_terverifikasi_grand ? (number_format($grand_susut_terverifikasi, 0, ',', '.') . ' Kg') : '-' ?>
                            </td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div class="p-4 bg-gray-50 border-t border-gray-100 flex justify-between items-center">
                <div id="totalRowsInfo" class="text-xs text-gray-500"></div>
                <div id="paginationControls" class="flex gap-1"></div>
            </div>
        </div>
    </div>
    <!-- End sectionBerjalan -->

    <!-- Section Produksi Selesai (Closed) -->
    <div id="sectionSelesai" class="hidden">
        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
            <div class="p-5 border-b border-gray-100 bg-emerald-50/40 flex justify-between items-center flex-wrap gap-4">
                <div>
                    <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        Riwayat Produksi Selesai (Closing Batch)
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">Daftar batch yang sudah di-opname & direvaluasi HPP Final-nya.</p>
                </div>
                <span class="text-xs text-emerald-700 font-semibold bg-emerald-100 px-3 py-1 rounded-full border border-emerald-200">
                    Total Selesai: <?= $resultSelesai ? $resultSelesai->num_rows : 0 ?> Batch
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase tracking-wider text-xs">
                        <tr>
                            <th class="px-6 py-3">Produksi / Batch</th>
                            <th class="px-6 py-3">Bahan Baku</th>
                            <th class="px-6 py-3">Status</th>
                            <th class="px-6 py-3 text-right">HPP Final Revaluasi</th>
                            <th class="px-6 py-3 text-center">Tanggal Selesai</th>
                            <th class="px-6 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if ($resultSelesai && $resultSelesai->num_rows > 0): ?>
                            <?php while ($sel = $resultSelesai->fetch_assoc()):
                                $kode_sel        = $sel['kode_produksi'];
                                $id_p_sel        = $sel['sample_id_pembelian'];
                                $metode_sel      = $sel['metode_produksi'];
                                $sumber_sel      = get_complete_sumber_info($sel['container_numbers'] ?? '', $sel['penampungan_names'] ?? '', $sel['supplier_names'] ?? '', 1, $sel['truck_plates'] ?? '', $sel['truck_batches'] ?? '', $sel['supplier_batches'] ?? '');
                                // buka detail batch dengan kode_produksi jika tersedia
                                $detail_url_sel  = "detail-penyusutan.php?id=" . $id_p_sel . ($kode_sel ? "&kode_produksi=" . urlencode($kode_sel) : "");
                            ?>
                                <tr class="hover:bg-gray-50 transition">
                                    <td class="px-6 py-4">
                                        <div class="font-bold text-gray-900"><?= htmlspecialchars($kode_sel ?: ('ID #' . $id_p_sel)) ?></div>
                                        <div class="text-xs text-gray-500 font-medium mt-0.5"><?= $sumber_sel ?></div>
                                        <?php if (!empty($sel['catatan_batch'])): ?>
                                            <div class="mt-1.5 flex items-center gap-1 text-[11px] text-amber-800 bg-amber-50 border border-amber-200/80 px-2 py-0.5 rounded-md max-w-full" title="Catatan Batch: <?= htmlspecialchars($sel['catatan_batch']) ?>">
                                                <span class="material-symbols-outlined text-[13px] text-amber-600 shrink-0">notes</span>
                                                <span class="truncate"><em><?= htmlspecialchars($sel['catatan_batch']) ?></em></span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 font-medium text-gray-800"><?= htmlspecialchars($sel['nama_bahan']) ?></td>
                                    <td class="px-6 py-4">
                                        <span class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-300 text-[10px] font-bold uppercase">
                                            Selesai Siap Jual
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 text-right font-bold text-emerald-700">
                                        Rp <?= number_format((float)$sel['hpp_final'], 0, ',', '.') ?> / <?= htmlspecialchars($sel['satuan']) ?>
                                    </td>
                                    <td class="px-6 py-4 text-center text-xs text-gray-500">
                                        <?= date('d M Y, H:i', strtotime($sel['closed_at'])) ?>
                                    </td>
                                    <td class="px-6 py-4 text-center">
                                        <a href="<?= $detail_url_sel ?>"
                                            class="inline-flex items-center gap-1.5 px-3.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold transition shadow-sm">
                                            Lihat Detail HPP & Penyusutan
                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                                            </svg>
                                        </a>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="px-6 py-10 text-center text-gray-500">Belum ada riwayat produksi yang selesai (closing batch).</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <!-- End sectionSelesai -->
</main>

<!-- Modal Mulai Produksi -->
<div id="modalMulaiProduksi" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-3xl overflow-hidden">
        <div class="p-6 border-b border-gray-100 flex justify-between items-center">
            <h3 class="text-xl font-bold text-gray-800">Mulai Produksi Baru</h3>
            <button onclick="closeMulaiProduksi()" class="text-gray-400 hover:text-gray-600">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
        <form action="mulai-produksi.php" method="POST" class="p-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Pilih Bahan Baku</label>
                    <select name="id_bahan" id="selectBahan" onchange="handleBahanChange(this.value)" required class="w-full border border-gray-300 rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">-- Pilih Bahan --</option>
                        <?php
                        $resBahan = $conn->query("SELECT id, nama_bahan FROM bb_bahan_master ORDER BY nama_bahan ASC");
                        while ($b = $resBahan->fetch_assoc()) echo "<option value='{$b['id']}'>{$b['nama_bahan']}</option>";
                        ?>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Tanggal Produksi</label>
                    <input type="date" name="tanggal_proses" value="<?= date('Y-m-d') ?>" required class="w-full border border-gray-300 rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <!-- PILIHAN SUMBER BAHAN BAKU (RADIO BUTTON) -->
            <input type="hidden" name="stok_method" id="inputStokMethod" value="all">
            <div id="sumberSelectionDiv" class="mb-4 hidden">
                <label class="block text-sm font-medium text-gray-700 mb-2">Pilih Sumber Bahan Baku</label>
                <div id="sumberOptionsGrid" class="flex flex-wrap gap-3">
                    <label id="labelSumberKontainer" class="flex-1 min-w-[140px] flex items-center gap-2.5 p-3 border border-gray-200 rounded-xl cursor-pointer hover:bg-gray-50 transition has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/60 has-[:checked]:ring-1 has-[:checked]:ring-blue-500">
                        <input type="radio" name="sumber_bahan" id="rb_sumber_kontainer" value="kontainer" onchange="handleSumberBahanChange(this.value)" class="w-4 h-4 text-blue-600">
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-gray-800">1. Kontainer</div>
                            <div class="text-[10px] text-gray-500 hidden sm:block">Kontainer lunas</div>
                        </div>
                    </label>
                    <label id="labelSumberTruk" class="flex-1 min-w-[140px] flex items-center gap-2.5 p-3 border border-gray-200 rounded-xl cursor-pointer hover:bg-gray-50 transition has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/60 has-[:checked]:ring-1 has-[:checked]:ring-blue-500">
                        <input type="radio" name="sumber_bahan" id="rb_sumber_truk" value="truk" onchange="handleSumberBahanChange(this.value)" class="w-4 h-4 text-blue-600">
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-gray-800">2. Truk</div>
                            <div class="text-[10px] text-gray-500 hidden sm:block">Armada Pengangkut</div>
                        </div>
                    </label>
                    <label id="labelSumberSupplier" class="flex-1 min-w-[140px] flex items-center gap-2.5 p-3 border border-gray-200 rounded-xl cursor-pointer hover:bg-gray-50 transition has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/60 has-[:checked]:ring-1 has-[:checked]:ring-blue-500">
                        <input type="radio" name="sumber_bahan" id="rb_sumber_supplier" value="supplier" onchange="handleSumberBahanChange(this.value)" class="w-4 h-4 text-blue-600">
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-gray-800">3. Supplier</div>
                            <div class="text-[10px] text-gray-500 hidden sm:block">Stok Mandiri</div>
                        </div>
                    </label>
                    <label id="labelSumberGabungan" class="flex-1 min-w-[140px] flex items-center gap-2.5 p-3 border border-gray-200 rounded-xl cursor-pointer hover:bg-emerald-50/60 transition has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/80 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500 hidden">
                        <input type="radio" name="sumber_bahan" id="rb_sumber_gabungan" value="gabungan" onchange="handleSumberBahanChange(this.value)" class="w-4 h-4 text-emerald-600">
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-gray-800 flex items-center gap-1.5">
                                <span class="text-base" role="img" aria-label="Penampungan">🥣</span>
                                <span>Stok Gabungan</span>
                            </div>
                            <div class="text-[10px] text-emerald-700 font-medium" id="badgeStokGabungan">Wadah Penampungan</div>
                        </div>
                    </label>
                </div>
            </div>

            <input type="hidden" name="metode_produksi" id="rb_metode_produksi" value="tertimbang">

            <!-- View: Sumber Stok Gabungan (Wadah Penampungan) -->
            <div id="gabunganStockList" class="mb-6 hidden">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-semibold text-gray-800 flex items-center gap-1.5">
                        <span class="text-base" role="img" aria-label="Penampungan">🥣</span>
                        Pilih Wadah Penampungan (Stok Gabungan)
                    </h4>
                    <span class="text-xs text-emerald-700 font-semibold bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-md" title="Gabungan bahan dihitung dengan metode Weighted Average Cost (WAC)">Metode HPP WAC</span>
                </div>

                <div id="penampunganRowContainer" class="space-y-3 max-h-64 overflow-y-auto pr-2 custom-scrollbar">
                    <!-- Penampungan rows added dynamically by JS -->
                </div>
                <p id="noPenampunganMsg" class="hidden text-xs text-gray-400 italic py-2">Belum ada wadah penampungan yang memiliki sisa stok. Gabungkan bahan dari halaman Detail Stok Bahan terlebih dahulu.</p>
            </div>

            <!-- View: Sumber Bahan Supplier (Mandiri) -->
            <div id="rawStockList" class="mb-6 hidden">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-semibold text-gray-800 flex items-center gap-1.5">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                        </svg>
                        Pilih Sumber Bahan (Supplier)
                    </h4>
                    <span class="text-xs text-purple-700 font-semibold bg-purple-50 border border-purple-200 px-2 py-0.5 rounded-md" title="Gabungan supplier otomatis dihitung dengan metode Weighted Average Cost">Bisa gabung multi-supplier (WAC)</span>
                </div>

                <!-- View: Supplier Tertentu -->
                <div id="viewSpecificSuppliers" class="space-y-3">
                    <div id="supplierRowContainer" class="space-y-3 max-h-64 overflow-y-auto pr-2 custom-scrollbar">
                        <!-- Supplier rows added here -->
                    </div>
                    <button type="button" id="btnAddSupplier" onclick="addSupplierRow()" class="inline-flex items-center gap-1.5 text-blue-600 text-xs font-bold hover:text-blue-800 transition">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        Tambah Supplier
                    </button>
                </div>
            </div>

            <!-- View: Sumber Kontainer Lunas (Khusus Arang Batok) -->
            <div id="containerStockList" class="mb-6 hidden">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-semibold text-gray-800 flex items-center gap-1.5">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                        </svg>
                        Pilih Sumber Bahan (Kontainer Lunas)
                    </h4>
                    <span class="text-xs text-purple-700 font-semibold bg-purple-50 border border-purple-200 px-2 py-0.5 rounded-md" title="Gabungan kontainer otomatis dihitung dengan metode Weighted Average Cost">Bisa gabung multi-kontainer (WAC)</span>
                </div>

                <div id="containerRowContainer" class="space-y-3 max-h-64 overflow-y-auto pr-2 custom-scrollbar">
                    <!-- Container rows added dynamically by JS -->
                </div>

                <button type="button" id="btnAddContainer" onclick="addContainerRow()" class="mt-3 inline-flex items-center gap-1.5 text-blue-600 text-xs font-bold hover:text-blue-800 transition">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                    </svg>
                    Tambah Kontainer
                </button>
            </div>

            <!-- View: Sumber Armada Truk Kedatangan -->
            <div id="trukStockList" class="mb-6 hidden">
                <div class="flex items-center justify-between mb-3">
                    <h4 class="text-sm font-semibold text-gray-800 flex items-center gap-1.5">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                        </svg>
                        Pilih Sumber Bahan (Armada Truk)
                    </h4>
                    <div class="flex items-center gap-2">
                        <span class="text-xs text-purple-700 font-semibold bg-purple-50 border border-purple-200 px-2 py-0.5 rounded-md" title="Gabungan truk otomatis dihitung dengan metode Weighted Average Cost">Bisa gabung multi-truk (WAC)</span>
                    </div>
                </div>

                <div id="trukRowContainer" class="space-y-3 max-h-64 overflow-y-auto pr-2 custom-scrollbar">
                    <!-- Truck rows added dynamically by JS -->
                </div>

                <button type="button" id="btnAddTruck" onclick="addTruckRow()" class="mt-3 inline-flex items-center gap-1.5 text-blue-600 text-xs font-bold hover:text-blue-800 transition">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                    </svg>
                    Tambah Truk Lainnya
                </button>
            </div>

            <div class="grid grid-cols-1 gap-6 mb-6">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Catatan</label>
                    <input type="text" name="catatan" placeholder="Catatan opsional..." class="w-full border border-gray-300 rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <div class="flex justify-end gap-3">
                <button type="button" onclick="closeMulaiProduksi()" class="px-6 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-medium hover:bg-gray-200 transition">Batal</button>
                <button type="button" onclick="submitMulaiProduksi()" class="px-6 py-2.5 bg-blue-600 text-white rounded-xl font-medium hover:bg-blue-700 transition">Simpan Produksi</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Pop-Up Input Data Truk Baru -->
<div id="modalInputTruk" class="hidden fixed inset-0 bg-black/60 z-[60] flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden border border-gray-100 flex flex-col max-h-[90vh]">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50/70">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-600 text-white flex items-center justify-center shadow-xs">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-base font-bold text-gray-800">Catat Kedatangan Truk</h3>
                    <p class="text-xs text-gray-500">Input data armada truk pengangkut bahan baku</p>
                </div>
            </div>
            <button type="button" onclick="closeInputTrukModal()" class="text-gray-400 hover:text-gray-600 p-1.5 rounded-lg hover:bg-gray-100 transition">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <form id="formInputTruk" onsubmit="submitFormTruk(event)" class="p-6 overflow-y-auto space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">No. Plat Truk <span class="text-red-500">*</span></label>
                    <input type="text" name="truk_no_plat" id="truk_no_plat" placeholder="Contoh: B 9123 XYZ" required
                        class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm uppercase font-semibold focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nama Supir <span class="text-red-500">*</span></label>
                    <input type="text" name="truk_nama_supir" id="truk_nama_supir" placeholder="Contoh: Budi Santoso" required
                        class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Wilayah Asal <span class="text-red-500">*</span></label>
                    <input type="text" name="truk_wilayah" id="truk_wilayah" placeholder="Contoh: Lampung / Palembang" required
                        class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Tanggal Kedatangan <span class="text-red-500">*</span></label>
                    <input type="date" name="truk_tanggal_kedatangan" id="truk_tanggal_kedatangan" value="<?= date('Y-m-d') ?>" required
                        class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Jumlah Tonase (<span class="unit-label">Kg</span>) <span class="text-red-500">*</span></label>
                    <input type="text" name="truk_jumlah_tonase" id="truk_jumlah_tonase" placeholder="Contoh: 15.000" required
                        class="format-number w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 outline-none">
                    <p class="text-[10px] text-gray-500 mt-1">Masukkan dalam satuan Kg (misal 15 Ton = 15.000)</p>
                </div>
                <div>
                    <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Harga / Kg (Rp) <span class="text-red-500">*</span></label>
                    <input type="text" name="truk_harga_per_kg" id="truk_harga_per_kg" placeholder="Contoh: 4.500" required
                        class="format-number w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 outline-none">
                    <p class="text-[10px] text-gray-500 mt-1">Harga beli per Kg bahan mentah</p>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Catatan Tambahan (Opsional)</label>
                <input type="text" name="truk_catatan" id="truk_catatan" placeholder="Kondisi muatan, surat jalan, atau keterangan lain..."
                    class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-sm focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div id="trukAlertBox" class="hidden p-3 rounded-xl text-xs font-semibold"></div>

            <div class="flex justify-end gap-2.5 pt-3 border-t border-gray-100">
                <button type="button" onclick="closeInputTrukModal()" class="px-5 py-2 bg-gray-100 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-200 transition">Batal</button>
                <button type="submit" id="btnSubmitTruk" class="px-5 py-2 bg-blue-600 text-white rounded-xl text-xs font-bold hover:bg-blue-700 transition shadow-sm flex items-center gap-1.5">
                    <span>Simpan Data Truk</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Proses (Next Stage) -->
<div id="modalProses" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden">
        <div class="p-6 border-b border-gray-100 flex justify-between items-center">
            <h3 id="prosesTitle" class="text-xl font-bold text-gray-800">Proses Produksi</h3>
            <button onclick="closeProsesModal()" class="text-gray-400 hover:text-gray-600">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
        <form action="proses-batch.php" method="POST" class="p-6">
            <input type="hidden" name="kode_produksi" id="proses_kode_produksi">
            <input type="hidden" name="id_pembelian" id="proses_id_pembelian">
            <input type="hidden" name="next_stage" id="proses_next_stage">

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Tanggal Proses</label>
                <input type="date" name="tanggal_proses" value="<?= date('Y-m-d') ?>" required class="w-full border border-gray-300 rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Berat Masuk (<span class="unit-proses-label">Kg</span>)</label>
                <input type="text" name="berat_masuk" id="proses_berat_masuk" required readonly class="w-full bg-gray-50 border border-gray-200 rounded-xl px-4 py-2.5 outline-none font-medium text-gray-800">
                <p id="proses_berat_masuk_help" class="text-[10px] text-gray-500 mt-1">Total berat akhir dari tahap sebelumnya.</p>
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Berat Keluar (<span class="unit-proses-label">Kg</span>) <span class="text-red-500">*</span></label>
                <input type="text" name="berat_keluar" required placeholder="Masukan hasil proses..." class="format-number w-full border border-gray-300 rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-blue-500 outline-none">
            </div>

            <div class="mb-6">
                <label class="block text-sm font-medium text-gray-700 mb-1">Catatan</label>
                <textarea name="catatan" class="w-full border border-gray-300 rounded-xl px-4 py-2 focus:ring-2 focus:ring-blue-500 outline-none" rows="2"></textarea>
            </div>

            <div class="flex justify-end gap-3">
                <button type="button" onclick="closeProsesModal()" class="px-6 py-2 bg-gray-100 text-gray-700 rounded-xl font-medium hover:bg-gray-200 transition">Batal</button>
                <button type="submit" class="px-6 py-2 bg-green-600 text-white rounded-xl font-medium hover:bg-green-700 transition">Simpan Hasil</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Closing Batch -->
<div id="modalClosingBatch" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-md overflow-hidden">
        <div class="p-6 border-b border-gray-100 flex items-start justify-between gap-3 bg-amber-50">
            <div class="flex-1 min-w-0">
                <h3 class="text-lg sm:text-xl font-bold text-amber-900 leading-snug">Hitung Akurat HPP (Gudang Habis)</h3>
                <p class="text-xs text-amber-700 mt-1">Hitung susut aktual & HPP Final setelah tumpukan di gudang habis total.</p>
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-amber-700 text-xl">lock</span>
                    <h3 class="text-lg font-bold text-amber-900 leading-snug">Akhir Produksi & Hitung HPP Bersih</h3>
                </div>
                <p class="text-xs text-amber-700 mt-1">Kunci batch produksi, serap sisa bahan gudang ke penyusutan, dan hitung HPP Bersih Produk Utama.</p>
            </div>
            <button type="button" onclick="closeClosingModal()" class="shrink-0 p-1.5 text-amber-800 hover:text-amber-950 hover:bg-amber-100/80 rounded-xl transition" title="Tutup">
                <button type="button" onclick="closeClosingModal()" class="shrink-0 p-1.5 text-amber-800 hover:text-amber-950 hover:bg-amber-100/80 rounded-xl transition cursor-pointer" title="Tutup">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
        </div>
        <form action="closing-batch.php" method="POST" class="p-6">
            <input type="hidden" name="kode_produksi" id="closing_kode_produksi">
            <input type="hidden" name="id_pembelian" id="closing_id_pembelian">
            <input type="hidden" name="redirect_to" value="index.php">

            <div class="mb-4 bg-amber-50/50 p-4 rounded-xl border border-amber-100 space-y-2 text-xs text-gray-700">
                <div class="mb-4 bg-amber-50/50 p-4 rounded-xl border border-amber-200 space-y-2 text-xs text-gray-700">
                    <div class="flex justify-between">
                        <span>Batch / Produksi:</span>
                        <strong id="closingBatchName">-</strong>
                        <strong id="closingBatchName" class="font-mono text-gray-900">-</strong>
                    </div>
                    <div class="flex justify-between">
                        <span>Bahan Baku Terikat:</span>
                        <strong id="closingMaterialName">-</strong>
                        <strong id="closingMaterialName" class="text-gray-900">-</strong>
                    </div>
                    <div class="flex justify-between">
                        <span>Total Output Terkumpul:</span>
                        <strong id="closingOutputTotal" class="text-emerald-700 font-bold">0 Kg</strong>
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
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-2">Riwayat Batch & Tahap Dilalui:</label>
                    <div id="closingBatchHistoryContainer" class="space-y-2 max-h-44 overflow-y-auto pr-1">
                        <div id="closingBatchHistoryContainer" class="space-y-2 max-h-36 overflow-y-auto pr-1">
                            <div class="text-xs text-gray-400 italic py-1">Memuat riwayat batch...</div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Catatan Opname (Opsional)</label>
                        <textarea name="catatan_opname" class="w-full border border-gray-300 rounded-xl px-4 py-2 text-sm focus:ring-2 focus:ring-amber-500 outline-none" rows="3" placeholder="Catatan fisik gudang habis & kondisi susut..."></textarea>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Catatan Opname / Penutupan (Opsional)</label>
                        <textarea name="catatan_opname" class="w-full border border-gray-300 rounded-xl px-3.5 py-2 text-xs focus:ring-2 focus:ring-amber-500 outline-none" rows="2" placeholder="Contoh: Produksi selesai target, gudang arang disapu bersih..."></textarea>
                    </div>

                    <div class="flex justify-end gap-3">
                        <button type="button" onclick="closeClosingModal()" class="px-6 py-2.5 bg-gray-100 text-gray-700 rounded-xl font-medium hover:bg-gray-200 transition">Batal</button>
                        <button type="submit" onclick="return confirm('Apakah Anda yakin stok mentah di gudang sudah habis total? HPP Final akan direvaluasi secara akurat.')" class="px-6 py-2.5 bg-amber-600 text-white rounded-xl font-bold hover:bg-amber-700 transition">Hitung HPP Final Akurat</button>
                        <button type="button" onclick="closeClosingModal()" class="px-5 py-2 bg-gray-100 text-gray-700 rounded-xl text-xs font-medium hover:bg-gray-200 transition cursor-pointer">Batal</button>
                        <button type="submit" onclick="return confirm('Apakah Anda yakin ingin mengakhiri produksi batch ini? Seluruh sisa bahan gudang akan diserap ke penyusutan & HPP Bersih Produk Utama akan dihitung tuntas.')" class="px-5 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-xs font-bold transition cursor-pointer">Selesaikan & Hitung HPP Bersih</button>
                    </div>
        </form>
    </div>
</div>
</div>

<script src="../assets/js/table-pagination.js"></script>
<script>
    function switchTab(tab) {
        const secBerjalan = document.getElementById('sectionBerjalan');
        const secSelesai = document.getElementById('sectionSelesai');
        const tabB = document.getElementById('tabBerjalanBtn');
        const tabS = document.getElementById('tabSelesaiBtn');

        if (tab === 'berjalan') {
            secBerjalan.classList.remove('hidden');
            secSelesai.classList.add('hidden');
            tabB.className = 'py-3 px-1 border-b-2 font-bold text-sm text-blue-600 border-blue-600 flex items-center gap-2 transition';
            tabS.className = 'py-3 px-1 border-b-2 font-medium text-sm text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 flex items-center gap-2 transition';
        } else {
            secBerjalan.classList.add('hidden');
            secSelesai.classList.remove('hidden');
            tabS.className = 'py-3 px-1 border-b-2 font-bold text-sm text-emerald-600 border-emerald-600 flex items-center gap-2 transition';
            tabB.className = 'py-3 px-1 border-b-2 font-medium text-sm text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 flex items-center gap-2 transition';
        }
    }

    document.addEventListener("DOMContentLoaded", function() {
        initTablePagination({
            tableId: "productionTable",
            rowsPerPageId: "rowsPerPage",
            searchInputId: "searchInput",
            paginationId: "paginationControls",
            infoId: "totalRowsInfo",
            onUpdate: function(visibleRows) {
                let total = 0;
                visibleRows.forEach(row => {
                    total += parseFloat(row.getAttribute('data-remaining')) || 0;
                });
                const footer = document.getElementById('footerTotalRemaining');
                if (footer) {
                    footer.textContent = new Intl.NumberFormat('id-ID', {
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 0
                    }).format(total);
                }
            }
        });
    });

    // Helper thousand separator
    function formatNumber(num) {
        return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    }

    function unformatNumber(str) {
        return str.toString().replace(/\./g, "");
    }

    // Global listener for thousand separators and validation
    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('format-number')) {
            let rawVal = unformatNumber(e.target.value);

            // Validation check if data-max is present
            if (e.target.dataset.max) {
                let maxVal = parseFloat(e.target.dataset.max);
                if (parseFloat(rawVal) > maxVal) {
                    alert("⚠️ Peringatan: Input (" + formatNumber(rawVal) + ") melebihi stok tersedia (" + formatNumber(Math.floor(maxVal)) + ")!");
                    rawVal = Math.floor(maxVal).toString();
                }
            }

            if (!isNaN(rawVal) && rawVal !== "") {
                e.target.value = formatNumber(rawVal);
            }
        }
    });

    function openMulaiProduksi() {
        document.getElementById('modalMulaiProduksi').classList.remove('hidden');
        const selBahan = document.getElementById('selectBahan');
        if (selBahan && selBahan.value) {
            handleBahanChange(selBahan.value);
        }
    }

    function closeMulaiProduksi() {
        document.getElementById('modalMulaiProduksi').classList.add('hidden');
    }

    let currentStockData = null;

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function handleSumberBahanChange(sumber) {
        const methodDiv = document.getElementById('methodSelection');
        const listDiv = document.getElementById('rawStockList');
        const containerDiv = document.getElementById('containerStockList');
        const trukDiv = document.getElementById('trukStockList');
        const gabunganDiv = document.getElementById('gabunganStockList');
        const inputStokMethod = document.getElementById('inputStokMethod');

        const idBahan = document.getElementById('selectBahan').value;
        if (!idBahan) {
            if (containerDiv) containerDiv.classList.add('hidden');
            if (methodDiv) methodDiv.classList.add('hidden');
            if (listDiv) listDiv.classList.add('hidden');
            if (trukDiv) trukDiv.classList.add('hidden');
            if (gabunganDiv) gabunganDiv.classList.add('hidden');
            return;
        }

        const supplierFilterDiv = document.getElementById('supplierFilterDiv');

        if (sumber === 'kontainer') {
            if (methodDiv) methodDiv.classList.add('hidden');
            if (listDiv) listDiv.classList.add('hidden');
            if (trukDiv) trukDiv.classList.add('hidden');
            if (gabunganDiv) gabunganDiv.classList.add('hidden');
            if (supplierFilterDiv) supplierFilterDiv.classList.add('hidden');

            if (containerDiv) {
                containerDiv.classList.remove('hidden');
                containerDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = false);
                const containerBox = document.getElementById('containerRowContainer');
                if (containerBox && containerBox.children.length === 0) {
                    addContainerRow();
                }
            }
            if (trukDiv) trukDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            if (listDiv) listDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            if (gabunganDiv) gabunganDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            if (methodDiv) methodDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            if (supplierFilterDiv) supplierFilterDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
        } else if (sumber === 'supplier') {
            if (containerDiv) {
                containerDiv.classList.add('hidden');
                containerDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (trukDiv) {
                trukDiv.classList.add('hidden');
                trukDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (gabunganDiv) {
                gabunganDiv.classList.add('hidden');
                gabunganDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (methodDiv) methodDiv.classList.add('hidden');

            if (listDiv) {
                listDiv.classList.remove('hidden');
                listDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = false);
                const supplierBox = document.getElementById('supplierRowContainer');
                if (supplierBox && supplierBox.children.length === 0) {
                    addSupplierRow();
                }
            }
            if (inputStokMethod) inputStokMethod.value = 'specific';
        } else if (sumber === 'truk') {
            if (containerDiv) {
                containerDiv.classList.add('hidden');
                containerDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (methodDiv) {
                methodDiv.classList.add('hidden');
                methodDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (listDiv) {
                listDiv.classList.add('hidden');
                listDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (gabunganDiv) {
                gabunganDiv.classList.add('hidden');
                gabunganDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (trukDiv) {
                trukDiv.classList.remove('hidden');
                trukDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = false);
                const trukBox = document.getElementById('trukRowContainer');
                if (trukBox && trukBox.children.length === 0) {
                    addTruckRow();
                }
            }
        } else if (sumber === 'gabungan') {
            if (containerDiv) {
                containerDiv.classList.add('hidden');
                containerDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (trukDiv) {
                trukDiv.classList.add('hidden');
                trukDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (listDiv) {
                listDiv.classList.add('hidden');
                listDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);
            }
            if (methodDiv) methodDiv.classList.add('hidden');

            if (gabunganDiv) {
                gabunganDiv.classList.remove('hidden');
                gabunganDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = false);
            }
            if (inputStokMethod) inputStokMethod.value = 'all';

            renderPenampunganRows();
        }
    }

    function handleBahanChange(idBahan) {
        const sumberDiv = document.getElementById('sumberSelectionDiv');
        const methodDiv = document.getElementById('methodSelection');
        const listDiv = document.getElementById('rawStockList');
        const containerDiv = document.getElementById('containerStockList');
        const trukDiv = document.getElementById('trukStockList');
        const gabunganDiv = document.getElementById('gabunganStockList');

        if (!idBahan) {
            if (sumberDiv) sumberDiv.classList.add('hidden');
            if (methodDiv) methodDiv.classList.add('hidden');
            if (listDiv) listDiv.classList.add('hidden');
            if (containerDiv) containerDiv.classList.add('hidden');
            if (trukDiv) trukDiv.classList.add('hidden');
            if (gabunganDiv) gabunganDiv.classList.add('hidden');
            currentStockData = null;
            return;
        }

        if (sumberDiv) sumberDiv.classList.remove('hidden');

        fetch('api-get-raw-stock.php?id_bahan=' + idBahan)
            .then(response => response.json())
            .then(data => {
                currentStockData = data;

                // Update unit labels
                document.querySelectorAll('.unit-label').forEach(el => el.textContent = data.satuan);

                const lblKontainer = document.getElementById('labelSumberKontainer');
                const lblTruk = document.getElementById('labelSumberTruk');
                const lblSupplier = document.getElementById('labelSumberSupplier');
                const lblGabungan = document.getElementById('labelSumberGabungan');
                const rbKontainer = document.getElementById('rb_sumber_kontainer');
                const rbTruk = document.getElementById('rb_sumber_truk');
                const rbSupplier = document.getElementById('rb_sumber_supplier');
                const rbGabungan = document.getElementById('rb_sumber_gabungan');

                const penampunganList = (data.penampungan && data.penampungan.length > 0) ?
                    data.penampungan.filter(p => p.total_stok > 0) :
                    (data.suppliers ? data.suppliers.filter(s => s.is_gabungan && s.total_stok > 0) : []);

                const hasPenampungan = penampunganList.length > 0;

                // Tampilkan atau sembunyikan tombol Stok Gabungan
                if (lblGabungan) {
                    if (hasPenampungan) {
                        lblGabungan.classList.remove('hidden');
                        if (rbGabungan) rbGabungan.disabled = false;
                        const badgeGabung = document.getElementById('badgeStokGabungan');
                        if (badgeGabung) {
                            badgeGabung.textContent = penampunganList.length + ' Wadah Tersedia';
                        }
                    } else {
                        lblGabungan.classList.add('hidden');
                        if (rbGabungan) rbGabungan.disabled = true;
                    }
                }

                let targetSumber = '';

                if (data.is_arang) {
                    // 1. Bahan Arang: bersumber dari Truk, Kontainer, atau Stok Gabungan (TIDAK ADA Supplier)
                    if (lblKontainer) lblKontainer.classList.remove('hidden');
                    if (lblTruk) lblTruk.classList.remove('hidden');
                    if (lblSupplier) lblSupplier.classList.add('hidden');

                    if (rbKontainer) rbKontainer.disabled = false;
                    if (rbTruk) rbTruk.disabled = false;
                    if (rbSupplier) rbSupplier.disabled = true;

                    // Prioritas default untuk bahan arang:
                    // Jika memiliki stok gabungan, utamakan munculkan stok gabungan tersebut
                    if (hasPenampungan) {
                        targetSumber = 'gabungan';
                    } else if (data.trucks && data.trucks.length > 0) {
                        targetSumber = 'truk';
                    } else if (data.containers && data.containers.length > 0) {
                        targetSumber = 'kontainer';
                    } else {
                        targetSumber = 'truk';
                    }
                } else {
                    // 2. Bahan Non-Arang (misal Cengkeh): TIDAK PERNAH pakai kontainer, bersumber dari Supplier atau Stok Gabungan
                    if (lblKontainer) lblKontainer.classList.add('hidden');
                    if (lblSupplier) lblSupplier.classList.remove('hidden');

                    if (rbKontainer) rbKontainer.disabled = true;
                    if (rbSupplier) rbSupplier.disabled = false;

                    // Truk untuk non-arang ditampilkan hanya bila ada data truk tercatat
                    if (data.trucks && data.trucks.length > 0) {
                        if (lblTruk) lblTruk.classList.remove('hidden');
                        if (rbTruk) rbTruk.disabled = false;
                    } else {
                        if (lblTruk) lblTruk.classList.add('hidden');
                        if (rbTruk) rbTruk.disabled = true;
                    }

                    if (hasPenampungan) {
                        targetSumber = 'gabungan';
                    } else {
                        targetSumber = 'supplier';
                    }
                }

                // Check radio button yang sesuai
                document.querySelectorAll('input[name="sumber_bahan"]').forEach(r => {
                    r.checked = (r.value === targetSumber);
                });

                // Reset container & truck rows jika ganti bahan
                const containerBox = document.getElementById('containerRowContainer');
                if (containerBox) containerBox.innerHTML = '';
                const trukBox = document.getElementById('trukRowContainer');
                if (trukBox) trukBox.innerHTML = '';

                handleSumberBahanChange(targetSumber);
            });
    }

    function toggleSupplierFilter(show) {
        const viewAll = document.getElementById('viewAllSuppliers');
        const viewSpecific = document.getElementById('viewSpecificSuppliers');
        const container = document.getElementById('supplierRowContainer');
        const btnAdd = document.getElementById('btnAddSupplier');

        if (show) {
            viewAll.classList.add('hidden');
            viewSpecific.classList.remove('hidden');
            if (container.children.length === 0) {
                addSupplierRow();
            }
            if (btnAdd) {
                btnAdd.classList.remove('hidden');
            }
        } else {
            viewAll.classList.remove('hidden');
            viewSpecific.classList.add('hidden');
            container.innerHTML = '';
            renderPenampunganRows();
        }
    }

    function handleMetodeProduksiChange() {
        // Mode disatukan menjadi 1 Alur Produksi Terpadu (Semua input kuantitas fleksibel/riil)
    }

    // Modal Input Truk Baru
    function openInputTrukModal() {
        const idBahan = document.getElementById('selectBahan').value;
        if (!idBahan) {
            alert('⚠️ Silakan pilih Bahan Baku terlebih dahulu sebelum mencatat data truk.');
            document.getElementById('selectBahan').focus();
            return;
        }
        const modal = document.getElementById('modalInputTruk');
        const alertBox = document.getElementById('trukAlertBox');
        if (alertBox) {
            alertBox.classList.add('hidden');
            alertBox.textContent = '';
        }
        document.getElementById('formInputTruk').reset();
        document.getElementById('truk_tanggal_kedatangan').value = new Date().toISOString().split('T')[0];
        modal.classList.remove('hidden');
        setTimeout(() => {
            document.getElementById('truk_no_plat').focus();
        }, 100);
    }

    function closeInputTrukModal() {
        const modal = document.getElementById('modalInputTruk');
        if (modal) modal.classList.add('hidden');
    }

    function submitFormTruk(e) {
        e.preventDefault();
        const idBahan = document.getElementById('selectBahan').value;
        if (!idBahan) {
            alert('⚠️ Pilih Bahan Baku terlebih dahulu.');
            return;
        }

        const noPlat = document.getElementById('truk_no_plat').value.trim();
        const namaSupir = document.getElementById('truk_nama_supir').value.trim();
        const wilayah = document.getElementById('truk_wilayah').value.trim();
        const tanggalKedatangan = document.getElementById('truk_tanggal_kedatangan').value;
        const jumlahTonaseRaw = document.getElementById('truk_jumlah_tonase').value;
        const hargaPerKgRaw = document.getElementById('truk_harga_per_kg').value;
        const catatan = document.getElementById('truk_catatan').value.trim();

        const jumlahTonase = unformatNumber(jumlahTonaseRaw);
        const hargaPerKg = unformatNumber(hargaPerKgRaw);

        if (!noPlat || !namaSupir || !wilayah || !tanggalKedatangan || parseFloat(jumlahTonase) <= 0) {
            alert('⚠️ Lengkapi semua kolom wajib dengan data valid.');
            return;
        }

        const btnSubmit = document.getElementById('btnSubmitTruk');
        btnSubmit.disabled = true;
        btnSubmit.classList.add('opacity-50');

        const fd = new FormData();
        fd.append('action', 'tambah_truk');
        fd.append('id_bahan', idBahan);
        fd.append('no_plat', noPlat);
        fd.append('nama_supir', namaSupir);
        fd.append('wilayah', wilayah);
        fd.append('tanggal_kedatangan', tanggalKedatangan);
        fd.append('jumlah_tonase', jumlahTonase);
        fd.append('harga_per_kg', hargaPerKg);
        fd.append('catatan', catatan);

        fetch('ajax-truk.php', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(res => {
                btnSubmit.disabled = false;
                btnSubmit.classList.remove('opacity-50');

                if (res.success && res.truck) {
                    closeInputTrukModal();
                    if (!currentStockData) currentStockData = {};
                    if (!currentStockData.trucks) currentStockData.trucks = [];
                    currentStockData.trucks.unshift(res.truck);

                    // Tambahkan atau update row truk
                    const truckBox = document.getElementById('trukRowContainer');
                    if (truckBox && truckBox.children.length === 0) {
                        addTruckRow();
                    }
                    refreshTruckOptions();

                    // Pilih truk yang baru disimpan
                    const firstSelect = document.querySelector('.truck-select');
                    if (firstSelect) {
                        firstSelect.value = res.truck.id;
                        updateTruckRowInfo(firstSelect);
                    }
                } else {
                    alert('⚠️ Gagal menyimpan data truk: ' + (res.message || 'Terjadi kesalahan sistem.'));
                }
            })
            .catch(err => {
                btnSubmit.disabled = false;
                btnSubmit.classList.remove('opacity-50');
                alert('⚠️ Terjadi kendala koneksi: ' + err.message);
            });
    }

    function useMaxRowQty(btn, inputName) {
        const row = btn.closest('.bg-white') || btn.closest('.flex') || btn.parentElement.parentElement;
        if (!row) return;
        const input = row.querySelector(`input[name="${inputName}"]`);
        if (!input) return;
        const maxVal = parseFloat(input.dataset.max || 0);
        if (maxVal > 0) {
            input.value = formatNumber(Math.floor(maxVal));
            input.dispatchEvent(new Event('input', {
                bubbles: true
            }));
        }
    }

    function useMaxPenampunganQty(id, maxVal) {
        const input = document.getElementById(`qty_input_${id}`);
        if (input && maxVal > 0) {
            input.value = formatNumber(Math.floor(maxVal));
            input.dispatchEvent(new Event('input', {
                bubbles: true
            }));
        }
    }

    function addTruckRow() {
        if (!currentStockData) {
            const idBahan = document.getElementById('selectBahan').value;
            if (!idBahan) {
                alert('⚠️ Silakan pilih Bahan Baku terlebih dahulu.');
                document.getElementById('selectBahan').focus();
            }
            return;
        }

        const container = document.getElementById('trukRowContainer');
        const div = document.createElement('div');
        div.className = 'bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap sm:flex-nowrap items-center gap-3 shadow-xs';

        div.innerHTML = `
            <div class="flex-1 min-w-[200px]">
                <select name="truck_ids[]" onchange="updateTruckRowInfo(this); refreshTruckOptions();" class="truck-select w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-medium">
                    <!-- Options populated by refreshTruckOptions -->
                </select>
            </div>
            <div class="w-28 text-center truck-stok-col">
                <p class="text-[10px] text-gray-500 uppercase font-semibold">Sisa Tonase (<span class="unit-label">${currentStockData.satuan || 'Kg'}</span>)</p>
                <p class="row-truck-stok text-sm font-bold text-gray-800">0</p>
            </div>
            <div class="flex-1 min-w-[140px] flex flex-col gap-1">
                <input type="text" name="truck_qty[]" placeholder="0" class="format-number w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-bold">
                <button type="button" onclick="useMaxRowQty(this, 'truck_qty[]')" class="btn-use-max self-start text-[10px] font-bold text-blue-600 hover:text-blue-800 bg-blue-50 hover:bg-blue-100 border border-blue-200 rounded px-1.5 py-0.5 transition">
                    ⚡ Gunakan Semua
                </button>
            </div>
            <button type="button" onclick="this.parentElement.remove(); refreshTruckOptions();" class="text-red-500 hover:text-red-700 p-1.5 rounded-lg hover:bg-red-50 transition" title="Hapus Truk">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
                </svg>
            </button>
        `;
        container.appendChild(div);
        refreshTruckOptions();
    }

    function refreshTruckOptions() {
        if (!currentStockData) return;

        const selects = document.querySelectorAll('.truck-select');
        const selectedValues = Array.from(selects).map(s => s.value).filter(v => v !== '');
        const availableTrucks = currentStockData.trucks || [];

        selects.forEach(select => {
            const currentValue = select.value;
            let options = availableTrucks.length > 0 ?
                '<option value="">-- Pilih Armada Truk --</option>' :
                '<option value="">-- Tidak ada truk tersedia (Input di Menu Pembelian) --</option>';

            availableTrucks.forEach(t => {
                if (t.id == currentValue || !selectedValues.includes(String(t.id))) {
                    let labelText = t.label || '';
                    if (t.id_pembelian && !labelText.includes('[ID Batch:')) {
                        const batchPrefix = `[ID Batch: #${t.id_pembelian}${t.kode_batch ? ' • ' + t.kode_batch : ''}] `;
                        labelText = batchPrefix + labelText;
                    }
                    options += `<option value="${t.id}" data-stok="${t.sisa_tonase}" data-harga="${t.harga_per_kg}" ${t.id == currentValue ? 'selected' : ''}>${escapeHtml(labelText)}</option>`;
                }
            });

            select.innerHTML = options;
            updateTruckRowInfo(select);
        });
    }

    function updateTruckRowInfo(select) {
        const row = select.closest('.bg-white') || select.parentElement.parentElement;
        if (!row) return;
        const option = select.options[select.selectedIndex];
        const stok = (option && option.dataset.stok) ? parseFloat(option.dataset.stok) : 0;
        const rowStokElem = row.querySelector('.row-truck-stok');
        if (rowStokElem) {
            rowStokElem.textContent = formatNumber(Math.floor(stok));
        }
        const inputQty = row.querySelector('input[name="truck_qty[]"]');
        if (inputQty) {
            inputQty.dataset.max = stok;
        }
        const maxBtn = row.querySelector('.btn-use-max');
        if (maxBtn) {
            maxBtn.textContent = stok > 0 ? `⚡ Max: ${formatNumber(Math.floor(stok))}` : '⚡ Gunakan Semua';
            maxBtn.disabled = (stok <= 0);
        }
    }

    function renderPenampunganRows() {
        if (!currentStockData) return;
        const container = document.getElementById('penampunganRowContainer');
        const noMsg = document.getElementById('noPenampunganMsg');
        if (!container) return;
        container.innerHTML = '';

        // Filter hanya penampungan gabungan yang masih ada stok
        const penampunganList = (currentStockData.penampungan && currentStockData.penampungan.length > 0) ?
            currentStockData.penampungan.filter(p => p.total_stok > 0) :
            (currentStockData.suppliers ? currentStockData.suppliers.filter(s => s.is_gabungan && s.total_stok > 0) : []);

        if (penampunganList.length === 0) {
            if (noMsg) noMsg.classList.remove('hidden');
            return;
        }
        if (noMsg) noMsg.classList.add('hidden');

        penampunganList.forEach((p, idx) => {
            const radioId = `radio_penampungan_${idx}`;
            const div = document.createElement('div');
            div.className = 'border border-emerald-200 bg-white rounded-xl overflow-hidden transition-all shadow-2xs hover:border-emerald-400';

            const stokFormatted = formatNumber(Math.floor(p.total_stok));
            const satuan = currentStockData.satuan || 'Kg';
            const hppWacText = (p.hpp_wac && p.hpp_wac > 0) ?
                `<span class="text-xs text-indigo-700 font-semibold bg-indigo-50 border border-indigo-200 px-2 py-0.5 rounded-md">HPP WAC: Rp ${formatNumber(Math.round(p.hpp_wac))}/${satuan}</span>` :
                '';

            const namaDisplay = p.nama_murni || p.nama.replace(' [GABUNGAN]', '');

            div.innerHTML = `
            <!-- Radio pilih penampungan -->
            <label for="${radioId}" class="flex items-center gap-3 p-3.5 cursor-pointer hover:bg-emerald-50/70 transition group">
                <input type="radio" id="${radioId}" name="pilih_penampungan" value="${p.id}"
                    class="w-4 h-4 text-emerald-600 accent-emerald-600"
                    onchange="onSelectPenampungan('${p.id}', ${p.total_stok})">
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="text-base" role="img" aria-label="Penampungan">🥣</span>
                        <p class="text-sm font-bold text-emerald-800">${escapeHtml(namaDisplay)}</p>
                        ${hppWacText}
                    </div>
                    <p class="text-[11px] text-gray-500 mt-0.5">Wadah Stok Gabungan Terpusat</p>
                </div>
                <div class="text-right shrink-0">
                    <p class="text-[10px] text-gray-400 uppercase font-bold tracking-wider">Sisa Stok</p>
                    <p class="text-sm font-extrabold text-emerald-700">${stokFormatted} <span class="text-xs font-semibold text-gray-500">${satuan}</span></p>
                </div>
            </label>
            <!-- Input qty — muncul setelah dipilih -->
            <div id="qty_area_${p.id}" class="hidden px-4 pb-4 pt-2 bg-emerald-50/50 border-t border-emerald-100">
                <input type="hidden" name="supplier_ids[]" value="${p.id}" id="hidden_id_${p.id}" disabled>
                <div class="flex items-center justify-between mb-1.5 flex-wrap gap-1">
                    <label class="text-xs text-gray-700 font-bold uppercase tracking-wider">Jumlah yang Digunakan (${satuan}) <span class="text-red-500">*</span></label>
                    <button type="button" onclick="useMaxPenampunganQty('${p.id}', ${p.total_stok})" class="text-[11px] font-bold text-emerald-700 hover:text-emerald-900 bg-emerald-100 hover:bg-emerald-200 border border-emerald-300 rounded px-2 py-0.5 transition">
                        ⚡ Gunakan Semua Sisa Stok (${stokFormatted} ${satuan})
                    </button>
                </div>
                <input type="text" name="supplier_qty[]" id="qty_input_${p.id}" disabled
                    placeholder="Contoh: 5.000 (Bisa sebagian atau seluruhnya)" data-max="${p.total_stok}"
                    class="format-number w-full border border-gray-300 rounded-xl px-3.5 py-2.5 text-sm font-bold text-gray-800 outline-none focus:ring-2 focus:ring-emerald-500 bg-white">
            </div>
            `;
            container.appendChild(div);
        });

        // Auto-select penampungan pertama jika hanya ada 1 penampungan
        if (penampunganList.length === 1) {
            const firstRadio = document.getElementById(`radio_penampungan_0`);
            if (firstRadio) {
                firstRadio.checked = true;
                onSelectPenampungan(penampunganList[0].id, penampunganList[0].total_stok);
            }
        }
    }

    function onSelectPenampungan(selectedId, maxStok) {
        document.querySelectorAll('#penampunganRowContainer [id^="qty_area_"]').forEach(area => {
            area.classList.add('hidden');
        });
        document.querySelectorAll('#penampunganRowContainer [id^="hidden_id_"]').forEach(inp => {
            inp.disabled = true;
        });
        document.querySelectorAll('#penampunganRowContainer [id^="qty_input_"]').forEach(inp => {
            inp.disabled = true;
        });

        const qtyArea = document.getElementById(`qty_area_${selectedId}`);
        const hiddenId = document.getElementById(`hidden_id_${selectedId}`);
        const qtyInput = document.getElementById(`qty_input_${selectedId}`);

        if (qtyArea) qtyArea.classList.remove('hidden');
        if (hiddenId) hiddenId.disabled = false;
        if (qtyInput) {
            qtyInput.disabled = false;
            setTimeout(() => qtyInput.focus(), 100);
        }
    }

    function submitMulaiProduksi() {
        const form = document.querySelector('#modalMulaiProduksi form');
        const sumberBahan = document.querySelector('input[name="sumber_bahan"]:checked')?.value || 'supplier';
        const stokMethod = document.querySelector('input[name="stok_method"]:checked')?.value;

        // Pastikan input dari sumber lain dinonaktifkan agar tidak ikut terkirim di POST
        const containerDiv = document.getElementById('containerStockList');
        const trukDiv = document.getElementById('trukStockList');
        const supplierDiv = document.getElementById('rawStockList');
        const methodDiv = document.getElementById('methodSelection');
        const supplierFilterDiv = document.getElementById('supplierFilterDiv');
        const gabunganDiv = document.getElementById('gabunganStockList');

        if (containerDiv) containerDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = (sumberBahan !== 'kontainer'));
        if (trukDiv) trukDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = (sumberBahan !== 'truk'));
        if (supplierDiv) supplierDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = (sumberBahan !== 'supplier'));
        if (methodDiv) methodDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = (sumberBahan !== 'supplier'));
        if (supplierFilterDiv) supplierFilterDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = (sumberBahan !== 'supplier'));
        if (gabunganDiv && sumberBahan !== 'gabungan') gabunganDiv.querySelectorAll('input, select, textarea').forEach(el => el.disabled = true);

        // Validasi mode Stok Gabungan
        if (sumberBahan === 'gabungan') {
            const penampunganRadio = document.querySelector('input[name="pilih_penampungan"]:checked');
            if (!penampunganRadio) {
                alert('⚠️ Silakan pilih salah satu wadah penampungan gabungan yang akan digunakan.');
                return;
            }
            const selectedId = penampunganRadio.value;
            const qtyInput = document.getElementById(`qty_input_${selectedId}`);
            const rawVal = qtyInput ? unformatNumber(qtyInput.value) : '0';
            if (!qtyInput || !rawVal || parseFloat(rawVal) <= 0) {
                alert('⚠️ Masukkan jumlah berat bahan yang akan digunakan dari wadah penampungan ini.');
                if (qtyInput) qtyInput.focus();
                return;
            }
            const maxStok = parseFloat(qtyInput.dataset.max || 0);
            if (maxStok > 0 && parseFloat(rawVal) > maxStok) {
                alert(`⚠️ Jumlah yang dimasukkan (${formatNumber(rawVal)}) melebihi sisa stok penampungan (${formatNumber(maxStok)}).`);
                if (qtyInput) qtyInput.focus();
                return;
            }
            const inputStokMethod = document.getElementById('inputStokMethod');
            if (inputStokMethod) {
                inputStokMethod.value = 'all';
                inputStokMethod.disabled = false;
            }
            form.submit();
            return;
        }

        // Validasi mode Kontainer
        if (sumberBahan === 'kontainer') {
            const containerSelects = document.querySelectorAll('.container-select');
            const selectedContainers = Array.from(containerSelects).map(s => s.value).filter(v => v !== '');

            if (selectedContainers.length === 0) {
                alert('⚠️ Pilih minimal satu kontainer lunas yang akan digunakan.');
                return;
            }

            let hasInvalidQty = false;
            let overStok = false;
            containerSelects.forEach(select => {
                if (select.value) {
                    const row = select.closest('.bg-white') || select.closest('.flex') || select.parentElement.parentElement;
                    const qtyInput = row ? row.querySelector('input[name="container_qty[]"]') : null;
                    const rawVal = qtyInput ? unformatNumber(qtyInput.value) : '0';
                    const maxVal = qtyInput ? parseFloat(qtyInput.dataset.max || 0) : 0;
                    if (!qtyInput || !rawVal || parseFloat(rawVal) <= 0) {
                        hasInvalidQty = true;
                        if (qtyInput) qtyInput.focus();
                    } else if (maxVal > 0 && parseFloat(rawVal) > maxVal) {
                        overStok = true;
                        if (qtyInput) qtyInput.focus();
                    }
                }
            });
            if (hasInvalidQty) {
                alert('⚠️ Masukkan jumlah berat bahan yang digunakan untuk setiap kontainer yang dipilih.');
                return;
            }
            if (overStok) {
                alert('⚠️ Jumlah yang dimasukkan melebihi sisa stok kontainer.');
                return;
            }

            form.submit();
            return;
        }

        // Validasi mode Truk
        if (sumberBahan === 'truk') {
            const truckSelects = document.querySelectorAll('.truck-select');
            const selectedTrucks = Array.from(truckSelects).map(s => s.value).filter(v => v !== '');

            if (selectedTrucks.length === 0) {
                alert('⚠️ Pilih minimal satu armada truk yang akan digunakan.');
                return;
            }

            let hasInvalidQty = false;
            let overStok = false;
            truckSelects.forEach(select => {
                if (select.value) {
                    const row = select.closest('.bg-white') || select.closest('.flex') || select.parentElement.parentElement;
                    const qtyInput = row ? row.querySelector('input[name="truck_qty[]"]') : null;
                    const rawVal = qtyInput ? unformatNumber(qtyInput.value) : '0';
                    const maxVal = qtyInput ? parseFloat(qtyInput.dataset.max || 0) : 0;
                    if (!qtyInput || !rawVal || parseFloat(rawVal) <= 0) {
                        hasInvalidQty = true;
                        if (qtyInput) qtyInput.focus();
                    } else if (maxVal > 0 && parseFloat(rawVal) > maxVal) {
                        overStok = true;
                        if (qtyInput) qtyInput.focus();
                    }
                }
            });
            if (hasInvalidQty) {
                alert('⚠️ Masukkan jumlah tonase yang digunakan untuk setiap truk yang dipilih.');
                return;
            }
            if (overStok) {
                alert('⚠️ Jumlah yang dimasukkan melebihi sisa tonase truk.');
                return;
            }

            form.submit();
            return;
        }

        // Validasi mode Supplier
        if (sumberBahan === 'supplier') {
            if (stokMethod === 'all') {
                const penampunganRadio = document.querySelector('input[name="pilih_penampungan"]:checked');
                if (!penampunganRadio) {
                    alert('⚠️ Pilih penampungan gabungan yang akan digunakan terlebih dahulu.');
                    return;
                }
                const selectedId = penampunganRadio.value;
                const qtyInput = document.getElementById(`qty_input_${selectedId}`);
                if (!qtyInput || !qtyInput.value.trim() || qtyInput.value.trim() === '0') {
                    alert('⚠️ Masukkan jumlah bahan yang akan digunakan dari penampungan ini.');
                    if (qtyInput) qtyInput.focus();
                    return;
                }
            } else {
                const supplierSelects = document.querySelectorAll('.supplier-select');
                const selectedSuppliers = Array.from(supplierSelects).map(s => s.value).filter(v => v !== '');

                if (selectedSuppliers.length === 0) {
                    alert('⚠️ Pilih minimal satu supplier.');
                    return;
                }

                let hasInvalidQty = false;
                let overStok = false;
                supplierSelects.forEach(select => {
                    if (select.value) {
                        const row = select.closest('.bg-white') || select.parentElement.parentElement;
                        const qtyInput = row ? row.querySelector('input[name="supplier_qty[]"]') : null;
                        const rawVal = qtyInput ? unformatNumber(qtyInput.value) : '0';
                        const maxVal = qtyInput ? parseFloat(qtyInput.dataset.max || 0) : 0;
                        if (!qtyInput || !rawVal || parseFloat(rawVal) <= 0) {
                            hasInvalidQty = true;
                            if (qtyInput) qtyInput.focus();
                        } else if (maxVal > 0 && parseFloat(rawVal) > maxVal) {
                            overStok = true;
                            if (qtyInput) qtyInput.focus();
                        }
                    }
                });
                if (hasInvalidQty) {
                    alert('⚠️ Masukkan jumlah berat bahan yang digunakan untuk setiap supplier yang dipilih.');
                    return;
                }
                if (overStok) {
                    alert('⚠️ Jumlah yang dimasukkan melebihi sisa stok supplier.');
                    return;
                }
            }
        }

        form.submit();
    }

    function addSupplierRow() {
        if (!currentStockData) {
            const idBahan = document.getElementById('selectBahan').value;
            if (!idBahan) {
                alert('⚠️ Silakan pilih Bahan Baku terlebih dahulu.');
                document.getElementById('selectBahan').focus();
            }
            return;
        }

        const container = document.getElementById('supplierRowContainer');
        const div = document.createElement('div');
        div.className = 'bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap sm:flex-nowrap items-center gap-3 shadow-sm';

        div.innerHTML = `
        <div class="flex-1 min-w-[150px]">
            <select name="supplier_ids[]" onchange="updateRowInfo(this); refreshSupplierOptions();" class="supplier-select w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-medium">
                <!-- Options populated by refreshSupplierOptions -->
            </select>
        </div>
        <div class="w-24 text-center stok-col">
            <p class="text-[10px] text-gray-500 uppercase font-semibold">Stok (<span class="unit-label">${currentStockData.satuan}</span>)</p>
            <p class="row-stok text-sm font-bold text-gray-800">0</p>
        </div>
        <div class="flex-1 min-w-[140px] flex flex-col gap-1">
            <input type="text" name="supplier_qty[]" placeholder="0" class="format-number w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-bold">
            <button type="button" onclick="useMaxRowQty(this, 'supplier_qty[]')" class="btn-use-max self-start text-[10px] font-bold text-blue-600 hover:text-blue-800 bg-blue-50 hover:bg-blue-100 border border-blue-200 rounded px-1.5 py-0.5 transition">
                ⚡ Gunakan Semua
            </button>
        </div>
        <button type="button" onclick="this.parentElement.remove(); refreshSupplierOptions();" class="text-red-500 hover:text-red-700 p-1.5 rounded-lg hover:bg-red-50 transition">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
            </svg>
        </button>
    `;
        container.appendChild(div);
        refreshSupplierOptions();
    }

    function refreshSupplierOptions() {
        if (!currentStockData) return;

        const selects = document.querySelectorAll('.supplier-select');
        const selectedValues = Array.from(selects).map(s => s.value).filter(v => v !== '');
        const mandiriSuppliers = currentStockData.suppliers.filter(s => !s.is_gabungan && s.total_stok > 0);

        selects.forEach(select => {
            const currentValue = select.value;
            let options = mandiriSuppliers.length > 0 ?
                '<option value="">-- Pilih Supplier --</option>' :
                '<option value="">-- Tidak ada supplier dengan stok mandiri --</option>';

            mandiriSuppliers.forEach(s => {
                if (s.id == currentValue || !selectedValues.includes(String(s.id))) {
                    options += `<option value="${s.id}" data-stok="${s.total_stok}" ${s.id == currentValue ? 'selected' : ''}>${s.nama}</option>`;
                }
            });

            select.innerHTML = options;
        });
    }

    function updateRowInfo(select) {
        const row = select.parentElement.parentElement;
        const option = select.options[select.selectedIndex];
        const stok = option ? parseFloat(option.dataset.stok || 0) : 0;
        const rowStokElem = row.querySelector('.row-stok');
        if (rowStokElem) {
            rowStokElem.textContent = formatNumber(Math.floor(stok));
        }
        const inputQty = row.querySelector('input[name="supplier_qty[]"]');
        if (inputQty) {
            inputQty.dataset.max = stok;
        }
        const maxBtn = row.querySelector('.btn-use-max');
        if (maxBtn) {
            maxBtn.textContent = stok > 0 ? `⚡ Max: ${formatNumber(Math.floor(stok))}` : '⚡ Gunakan Semua';
            maxBtn.disabled = (stok <= 0);
        }
    }

    function addContainerRow() {
        if (!currentStockData || !currentStockData.containers) return;

        const container = document.getElementById('containerRowContainer');
        const div = document.createElement('div');
        div.className = 'bg-white border border-gray-200 rounded-xl p-3 flex flex-wrap sm:flex-nowrap items-center gap-3 shadow-sm';

        div.innerHTML = `
        <div class="flex-1 min-w-[200px]">
            <select name="container_ids[]" onchange="updateContainerRowInfo(this); refreshContainerOptions();" class="container-select w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-medium">
                <!-- Options populated by refreshContainerOptions -->
            </select>
        </div>
        <div class="w-28 text-center container-stok-col">
            <p class="text-[10px] text-gray-500 uppercase font-semibold">Stok (<span class="unit-label">${currentStockData.satuan || 'Kg'}</span>)</p>
            <p class="row-container-stok text-sm font-bold text-gray-800">0</p>
        </div>
        <div class="flex-1 min-w-[140px] flex flex-col gap-1">
            <input type="text" name="container_qty[]" placeholder="0" class="format-number w-full border border-gray-300 rounded-lg px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-blue-500 font-bold">
            <button type="button" onclick="useMaxRowQty(this, 'container_qty[]')" class="btn-use-max self-start text-[10px] font-bold text-blue-600 hover:text-blue-800 bg-blue-50 hover:bg-blue-100 border border-blue-200 rounded px-1.5 py-0.5 transition">
                ⚡ Gunakan Semua
            </button>
        </div>
        <button type="button" onclick="this.parentElement.remove(); refreshContainerOptions();" class="text-red-500 hover:text-red-700 p-1.5 rounded-lg hover:bg-red-50 transition" title="Hapus Kontainer">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4" />
            </svg>
        </button>
        `;
        container.appendChild(div);
        refreshContainerOptions();
    }

    function refreshContainerOptions() {
        if (!currentStockData || !currentStockData.containers) return;

        const selects = document.querySelectorAll('.container-select');
        const selectedValues = Array.from(selects).map(s => s.value).filter(v => v !== '');
        const availableContainers = currentStockData.containers;

        selects.forEach(select => {
            const currentValue = select.value;
            let options = availableContainers.length > 0 ?
                '<option value="">-- Pilih Kontainer Lunas --</option>' :
                '<option value="">-- Tidak ada kontainer lunas tersedia --</option>';

            availableContainers.forEach(c => {
                if (c.id == currentValue || !selectedValues.includes(String(c.id))) {
                    options += `<option value="${c.id}" data-stok="${c.total_stok}" ${c.id == currentValue ? 'selected' : ''}>${c.label}</option>`;
                }
            });

            select.innerHTML = options;
            updateContainerRowInfo(select);
        });
    }

    function updateContainerRowInfo(select) {
        const row = select.closest('.bg-white') || select.parentElement.parentElement;
        if (!row) return;
        const option = select.options[select.selectedIndex];
        const stok = (option && option.dataset.stok) ? parseFloat(option.dataset.stok) : 0;
        const rowStokElem = row.querySelector('.row-container-stok');
        if (rowStokElem) {
            rowStokElem.textContent = formatNumber(Math.floor(stok));
        }
        const inputQty = row.querySelector('input[name="container_qty[]"]');
        if (inputQty) {
            inputQty.dataset.max = stok;
        }
        const maxBtn = row.querySelector('.btn-use-max');
        if (maxBtn) {
            maxBtn.textContent = stok > 0 ? `⚡ Max: ${formatNumber(Math.floor(stok))}` : '⚡ Gunakan Semua';
            maxBtn.disabled = (stok <= 0);
        }
    }

    function openProsesModal(kodeProduksi, idPembelian, nextStage, nextName, remaining, unit, metodeProduksi) {
        document.getElementById('proses_kode_produksi').value = kodeProduksi;
        document.getElementById('proses_id_pembelian').value = idPembelian;
        document.getElementById('proses_next_stage').value = nextStage;
        document.getElementById('prosesTitle').textContent = "Proses: " + nextName;

        const beratMasukInput = document.getElementById('proses_berat_masuk');
        const beratMasukHelp = document.getElementById('proses_berat_masuk_help');

        beratMasukInput.value = formatNumber(Math.floor(remaining));
        if (beratMasukHelp) {
            beratMasukHelp.textContent = "Total berat akhir dari tahap sebelumnya.";
            beratMasukHelp.className = "text-[10px] text-gray-500 mt-1";
        }

        // Validation for output weight
        const beratKeluarInput = document.querySelector('input[name="berat_keluar"]');
        if (remaining > 0) {
            beratKeluarInput.dataset.max = remaining;
        } else {
            delete beratKeluarInput.dataset.max;
        }
        beratKeluarInput.value = '';

        document.querySelectorAll('.unit-proses-label').forEach(el => el.textContent = unit || 'Kg');

        document.getElementById('modalProses').classList.remove('hidden');
    }

    function closeProsesModal() {
        document.getElementById('modalProses').classList.add('hidden');
    }

    function openClosingModal(kodeProduksi, idPembelian, namaBahan, totalOutput) {
        document.getElementById('closing_kode_produksi').value = kodeProduksi;
        document.getElementById('closing_id_pembelian').value = idPembelian;
        document.getElementById('closingBatchName').textContent = kodeProduksi || ("ID #" + idPembelian);
        document.getElementById('closingMaterialName').textContent = namaBahan;
        document.getElementById('closingOutputTotal').textContent = formatNumber(Math.floor(totalOutput)) + " Kg";

        const container = document.getElementById('closingBatchHistoryContainer');
        container.innerHTML = '<div class="text-xs text-gray-400 italic py-1">Memuat riwayat batch...</div>';

        fetch('api-get-batch-history.php?id_pembelian=' + idPembelian + '&kode_produksi=' + encodeURIComponent(kodeProduksi || ''))
            .then(response => response.json())
            .then(data => {
                container.innerHTML = '';
                if (!data || data.length === 0) {
                    container.innerHTML = '<div class="text-xs text-gray-400 italic py-1">Belum ada riwayat batch.</div>';
                    return;
                }
                data.forEach(batch => {
                    const a = document.createElement('a');
                    a.href = batch.detail_url;
                    a.target = '_blank';
                    a.className = 'block bg-amber-50/70 hover:bg-amber-100/90 border border-amber-200/80 rounded-xl p-2.5 transition group';
                    a.innerHTML = `
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-xs text-amber-900 group-hover:text-amber-950 flex items-center gap-1.5">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                ${batch.kode_produksi || ('ID #' + batch.id_pembelian)}
                            </span>
                            <span class="text-[10px] text-amber-700 group-hover:underline font-semibold flex items-center gap-0.5 shrink-0">
                                Lihat Detail
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                </svg>
                            </span>
                        </div>
                    `;
                    container.appendChild(a);
                });
            })
            .catch(err => {
                container.innerHTML = '<div class="text-xs text-red-500 py-1">Gagal memuat riwayat batch.</div>';
            });

        document.getElementById('modalClosingBatch').classList.remove('hidden');
    }

    function closeClosingModal() {
        document.getElementById('modalClosingBatch').classList.add('hidden');
    }

    function confirmBatal(kodeProduksi, idPembelian) {
        if (confirm('Apakah Anda yakin ingin membatalkan produksi ini? Semua proses untuk batch ini akan dibatalkan dan stok akan dikembalikan.')) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'batal-produksi.php';

            const inputKode = document.createElement('input');
            inputKode.type = 'hidden';
            inputKode.name = 'kode_produksi';
            inputKode.value = kodeProduksi;
            form.appendChild(inputKode);

            const inputId = document.createElement('input');
            inputId.type = 'hidden';
            inputId.name = 'id_pembelian';
            inputId.value = idPembelian;
            form.appendChild(inputId);

            document.body.appendChild(form);
            form.submit();
        }
    }

    function confirmHapusProduksi(kodeProduksi, idPembelian, labelBatch, idPenampungan = 0) {
        const msg = `Apakah Anda yakin ingin MENGHAPUS proses produksi "${labelBatch}"?\n\nPERHATIAN:\n• Seluruh catatan produksi pada batch ini akan dihapus permanen.\n• Bahan baku yang digunakan akan DIKEMBALIKAN sepenuhnya ke stok asal (Gudang/Supplier/Kontainer/Truk/Penampungan).\n• Stok bahan tambahan yang dipakai (jika ada) juga akan dikembalikan ke inventaris.`;
        if (confirm(msg)) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'hapus-produksi.php';

            const inputKode = document.createElement('input');
            inputKode.type = 'hidden';
            inputKode.name = 'kode_produksi';
            inputKode.value = kodeProduksi || '';
            form.appendChild(inputKode);

            const inputId = document.createElement('input');
            inputId.type = 'hidden';
            inputId.name = 'id_pembelian';
            inputId.value = idPembelian || 0;
            form.appendChild(inputId);

            if (idPenampungan > 0) {
                const inputPen = document.createElement('input');
                inputPen.type = 'hidden';
                inputPen.name = 'id_penampungan';
                inputPen.value = idPenampungan;
                form.appendChild(inputPen);
            }

            const inputRef = document.createElement('input');
            inputRef.type = 'hidden';
            inputRef.name = 'redirect_to';
            inputRef.value = window.location.href;
            form.appendChild(inputRef);

            document.body.appendChild(form);
            form.submit();
        }
    }
</script>

<?php include "../partials/footer.php"; ?>