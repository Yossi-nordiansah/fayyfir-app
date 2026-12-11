<?php
session_start();
require "../../config.php";
$conn = get_conn2();
require "../includes/helpers.php";

// Pastikan user login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../login");
    exit();
}

$id_pembelian = (int)($_GET['id_pembelian'] ?? 0);
$tanggal = trim($_GET['tanggal'] ?? '');

if ($id_pembelian <= 0 || empty($tanggal)) {
    header("Location: index.php");
    exit();
}

// Format tanggal
$tglObj = DateTime::createFromFormat('Y-m-d', $tanggal);
if (!$tglObj) {
    $tglObj = new DateTime();
    $tanggal = $tglObj->format('Y-m-d');
}
$tglFormatted = $tglObj->format('d M Y');
$namaHari = ['Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu'][$tglObj->format('l')] ?? '';

// Fetch info kelompok pembelian bahan baku
$sqlGroup = "
    SELECT 
        pa.id as id_pembelian,
        pa.kode_batch,
        pa.sumber_bahan,
        pa.truk_no_plat,
        pa.tanggal_pembelian,
        pa.berat_awal,
        pa.harga_per_kg,
        pa.status as status_pembelian,
        bm.id as id_bahan,
        bm.nama_bahan,
        bm.satuan,
        s.nama_supplier,
        pn.nama_penampungan,
        pnd.id_penampungan,
        c.container_number,
        c.selling_price
    FROM bb_pembelian_awal pa
    JOIN bb_bahan_master bm ON bm.id = pa.id_bahan
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN containers c ON c.id = pa.id_kontainer
    LEFT JOIN bb_penampungan_detail pnd ON pnd.id_pembelian = pa.id
    LEFT JOIN bb_penampungan pn ON pn.id = pnd.id_penampungan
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

if (!empty($groupInfo['selling_price']) && (float)$groupInfo['selling_price'] > 0) {
    $groupInfo['harga_per_kg'] = (float)$groupInfo['selling_price'];
}

$id_penampungan_group = (int)($groupInfo['id_penampungan'] ?? 0);
$kode_produksi_batch = trim($_GET['kode_produksi'] ?? '');

if (!empty($kode_produksi_batch)) {
    $stmtPD = $conn->prepare("SELECT kode_produksi, id_penampungan, metode_produksi FROM bb_proses_detail WHERE kode_produksi = ? LIMIT 1");
    $stmtPD->bind_param("s", $kode_produksi_batch);
} else {
    $stmtPD = $conn->prepare("SELECT kode_produksi, id_penampungan, metode_produksi FROM bb_proses_detail WHERE id_pembelian = ? ORDER BY id DESC LIMIT 1");
    $stmtPD->bind_param("i", $id_pembelian);
}
$stmtPD->execute();
$rPD = $stmtPD->get_result()->fetch_assoc();

if ($rPD) {
    if (empty($kode_produksi_batch) && !empty($rPD['kode_produksi'])) {
        $kode_produksi_batch = $rPD['kode_produksi'];
    }
    if ($id_penampungan_group <= 0 && !empty($rPD['id_penampungan'])) {
        $id_penampungan_group = (int)$rPD['id_penampungan'];
    }
}

$all_id_pembelian = [$id_pembelian];
if ($id_penampungan_group > 0) {
    $resPenIds = $conn->query("SELECT id_pembelian FROM bb_penampungan_detail WHERE id_penampungan = $id_penampungan_group");
    if ($resPenIds) {
        while ($r = $resPenIds->fetch_assoc()) {
            $all_id_pembelian[] = (int)$r['id_pembelian'];
        }
    }
    $resPDI = $conn->query("SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE id_penampungan = $id_penampungan_group");
    if ($resPDI) {
        while ($r = $resPDI->fetch_assoc()) {
            $all_id_pembelian[] = (int)$r['id_pembelian'];
        }
    }
} elseif (!empty($kode_produksi_batch)) {
    $stmtAll = $conn->prepare("SELECT DISTINCT id_pembelian FROM bb_proses_detail WHERE kode_produksi = ?");
    $stmtAll->bind_param("s", $kode_produksi_batch);
    $stmtAll->execute();
    $resAll = $stmtAll->get_result();
    while ($r = $resAll->fetch_assoc()) {
        $all_id_pembelian[] = (int)$r['id_pembelian'];
    }
}

$all_id_pembelian = array_values(array_unique(array_filter($all_id_pembelian)));
$inClause = implode(',', $all_id_pembelian);

$sqlAllInfo = "
    SELECT 
        pa.id as id_pembelian,
        pa.kode_batch,
        pa.sumber_bahan,
        pa.truk_no_plat,
        c.container_number,
        s.nama_supplier,
        pn.nama_penampungan,
        tr.no_plat,
        tr.nama_supir
    FROM bb_pembelian_awal pa
    LEFT JOIN containers c ON c.id = pa.id_kontainer
    LEFT JOIN bb_truk tr ON tr.id = pa.id_truk
    LEFT JOIN bb_supplier s ON s.id = pa.id_supplier
    LEFT JOIN bb_penampungan_detail pnd ON pnd.id_pembelian = pa.id
    LEFT JOIN bb_penampungan pn ON pn.id = pnd.id_penampungan
    WHERE pa.id IN ($inClause)
";
$resAllInfo = $conn->query($sqlAllInfo);

$containers = [];
$trucks = [];
$suppliers = [];
$penampungans = [];

if ($resAllInfo) {
    while ($row = $resAllInfo->fetch_assoc()) {
        $kode_batch_pembelian = !empty($row['kode_batch']) ? trim($row['kode_batch']) : '';

        if (!empty($row['container_number'])) {
            $containers[] = trim($row['container_number']);
        } elseif (($row['sumber_bahan'] ?? '') === 'truk' || !empty($row['truk_no_plat']) || !empty($row['no_plat'])) {
            $trucks[] = !empty($kode_batch_pembelian) ? $kode_batch_pembelian : trim($row['truk_no_plat'] ?: ($row['no_plat'] ?: 'Truk'));
        } elseif (!empty($row['nama_supplier']) || ($row['sumber_bahan'] ?? '') === 'supplier') {
            $suppliers[] = !empty($kode_batch_pembelian) ? $kode_batch_pembelian : trim($row['nama_supplier'] ?: 'Supplier');
        } elseif (!empty($kode_batch_pembelian)) {
            $suppliers[] = $kode_batch_pembelian;
        }

        if (!empty($row['nama_penampungan'])) {
            $penampungans[] = trim($row['nama_penampungan']);
        }
    }
}

$containers = array_values(array_unique(array_filter($containers)));
$trucks = array_values(array_unique(array_filter($trucks)));
$suppliers = array_values(array_unique(array_filter($suppliers)));
$penampungans = array_values(array_unique(array_filter($penampungans)));

$sumber_parts = [];
if (!empty($penampungans)) {
    $sumber_parts[] = 'Penampungan: ' . implode(', ', $penampungans);
}
if (!empty($containers)) {
    $sumber_parts[] = 'Kontainer: ' . implode(', ', $containers);
}
if (!empty($trucks)) {
    $sumber_parts[] = 'Truk: ' . implode(', ', $trucks);
}
if (!empty($suppliers)) {
    $sumber_parts[] = 'Supplier: ' . implode(', ', $suppliers);
}
if (empty($sumber_parts)) {
    $sumber_parts[] = 'Pembelian #' . implode(', #', $all_id_pembelian);
}
$sumber_nama = implode(' | ', $sumber_parts);

$whereCondition = !empty($kode_produksi_batch)
    ? "(pd.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "' OR pd.id_pembelian IN ($inClause))"
    : (($id_penampungan_group > 0)
        ? "(pd.id_penampungan = $id_penampungan_group OR pd.id_pembelian IN ($inClause))"
        : "pd.id_pembelian = $id_pembelian");

// Ambil semua aktivitas produksi pada tanggal ini beserta agregasi tenaga kerja
$sqlActivities = "
    SELECT 
        pd.id,
        pd.kode_produksi,
        pd.tanggal_proses,
        pd.tahap_ke,
        pd.nama_tahap,
        pd.jenis_pekerjaan,
        pd.id_packing_fee,
        pd.berat_masuk,
        pd.berat_keluar,
        pd.penyusutan,
        pd.catatan,
        pd.id_wadah_asal,
        pd.id_wadah_tujuan,
        pd.id_hasil_produksi,
        pd.created_at,
        pf.nama_biaya as nama_packing_fee,
        pf.biaya_per_kg as tarif_packing_fee,
        wa.nama_tahap as nama_wadah_asal,
        wa.nama_wadah as label_wadah_asal,
        wt.nama_tahap as nama_wadah_tujuan,
        wt.nama_wadah as label_wadah_tujuan,
        hp.nama_produk as nama_produk_tujuan
    FROM bb_proses_detail pd
    LEFT JOIN bb_packing_fee pf ON pf.id = pd.id_packing_fee
    LEFT JOIN bb_wadah_tahap wa ON wa.id = pd.id_wadah_asal
    LEFT JOIN bb_wadah_tahap wt ON wt.id = pd.id_wadah_tujuan
    LEFT JOIN bb_hasil_produksi hp ON hp.id = pd.id_hasil_produksi
    WHERE $whereCondition 
      AND pd.status = 'aktif' 
      AND pd.tahap_ke > 0 
      AND pd.tanggal_proses = ?
    ORDER BY pd.id ASC
";
$stmtAct = $conn->prepare($sqlActivities);
$stmtAct->bind_param("s", $tanggal);
$stmtAct->execute();
$resAct = $stmtAct->get_result();

$activities = [];
$total_input_hari = 0;
$total_output_hari = 0;
$total_susut_hari = 0;

while ($row = $resAct->fetch_assoc()) {
    $activities[] = $row;
    $total_input_hari += (float)$row['berat_masuk'];
    $total_output_hari += (float)$row['berat_keluar'];
    $total_susut_hari += (float)$row['penyusutan'];
}

// Ambil rincian multi-output dari bb_proses_detail_output
if (!empty($activities)) {
    $actIds = array_column($activities, 'id');
    $inActIds = implode(',', array_map('intval', $actIds));
    $sqlOutputs = "SELECT pdo.*, 
                   wt.nama_tahap as nama_wadah_tujuan, wt.nama_wadah as label_wadah_tujuan,
                   hp.nama_produk as nama_produk_tujuan, hp.satuan as satuan_produk
                   FROM bb_proses_detail_output pdo
                   LEFT JOIN bb_wadah_tahap wt ON wt.id = pdo.id_wadah_tujuan
                   LEFT JOIN bb_hasil_produksi hp ON hp.id = pdo.id_hasil_produksi
                   WHERE pdo.id_proses_detail IN ($inActIds)
                   ORDER BY pdo.id ASC";
    $resOutputs = $conn->query($sqlOutputs);
    $outputsByDetail = [];
    if ($resOutputs) {
        while ($outRow = $resOutputs->fetch_assoc()) {
            $outputsByDetail[$outRow['id_proses_detail']][] = $outRow;
        }
    }
    foreach ($activities as &$act) {
        $act['output_items'] = $outputsByDetail[$act['id']] ?? [];
    }
    unset($act);
}

// =============================================================
// QUERY PENYUSUTAN PER-TAHAP (LINTAS SEMUA TANGGAL - BUKAN HANYA HARI INI)
// Menghitung penyusutan berdasarkan total input vs output per tahap
// meskipun input dan output dimasukkan di hari yang berbeda
// =============================================================
$sqlPenyusutanPerTahap = "
    SELECT
        pd.nama_tahap,
        pd.tahap_ke,
        SUM(pd.berat_masuk) as total_input,
        SUM(pd.berat_keluar) as total_output,
        SUM(pd.berat_masuk) - SUM(pd.berat_keluar) as selisih_susut,
        CASE
            WHEN SUM(pd.berat_masuk) > 0 AND SUM(pd.berat_keluar) > 0
                THEN ROUND(((SUM(pd.berat_masuk) - SUM(pd.berat_keluar)) / SUM(pd.berat_masuk)) * 100, 2)
            ELSE NULL
        END as persen_susut,
        CASE
            WHEN SUM(pd.berat_masuk) > 0 AND SUM(pd.berat_keluar) > 0 THEN 'terverifikasi'
            WHEN SUM(pd.berat_masuk) > 0 AND SUM(pd.berat_keluar) = 0 THEN 'belum_output'
            ELSE 'belum_data'
        END as status_susut
    FROM bb_proses_detail pd
    WHERE $whereCondition
      AND pd.status = 'aktif'
      AND pd.tahap_ke > 0
    GROUP BY pd.nama_tahap, pd.tahap_ke
    ORDER BY pd.tahap_ke ASC
";
$resSusutTahap = $conn->query($sqlPenyusutanPerTahap);

$penyusutanPerTahap = [];
$tahapAdaSusut = [];
$total_susut_all_tahap = 0;       // Total penyusutan yang terverifikasi (ada input+output)
$total_input_all_tahap = 0;       // Total input semua tahap terverifikasi
$ada_penyusutan_terverifikasi = false; // Flag: apakah ada tahap yang sudah terverifikasi
$ada_tahap_belum_output = false;  // Flag: ada tahap input sudah tapi output belum

if ($resSusutTahap) {
    while ($rowSusut = $resSusutTahap->fetch_assoc()) {
        $penyusutanPerTahap[] = $rowSusut;
        if ($rowSusut['status_susut'] === 'terverifikasi') {
            $ada_penyusutan_terverifikasi = true;
            $tahapAdaSusut[] = $rowSusut;
            $total_susut_all_tahap += (float)$rowSusut['selisih_susut'];
            $total_input_all_tahap += (float)$rowSusut['total_input'];
        }
        if ($rowSusut['status_susut'] === 'belum_output') {
            $ada_tahap_belum_output = true;
        }
    }
}

$persen_susut_total = ($total_input_all_tahap > 0 && $ada_penyusutan_terverifikasi)
    ? round(($total_susut_all_tahap / $total_input_all_tahap) * 100, 2)
    : null;

// =============================================================
// QUERY DATA TENAGA KERJA / KARYAWAN HARIAN (bb_proses_karyawan)
// =============================================================
$whereKaryawan = !empty($kode_produksi_batch)
    ? "(pk.kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "' OR pk.id_pembelian IN ($inClause))"
    : (($id_penampungan_group > 0)
        ? "(pk.id_penampungan = $id_penampungan_group OR pk.id_pembelian IN ($inClause))"
        : "pk.id_pembelian = $id_pembelian");

$sqlAssigned = "
    SELECT 
        pk.*,
        k.nama as nama_karyawan,
        k.no_wa,
        k.basic as basic_master,
        k.gaji as gaji_master,
        k.biaya_lembur as biaya_lembur_master,
        k.id_divisi as master_id_divisi,
        COALESCE(pk.nama_divisi, pm.nama_proses, d.nama_divisi, dm.nama_divisi, 'Umum') as nama_divisi
    FROM bb_proses_karyawan pk
    JOIN bb_karyawan k ON k.id = pk.id_karyawan
    LEFT JOIN bb_proses_master pm ON pm.id = pk.id_divisi
    LEFT JOIN bb_production_division d ON d.id = pk.id_divisi
    LEFT JOIN bb_production_division dm ON dm.id = k.id_divisi
    WHERE ($whereKaryawan) AND pk.tanggal = ?
    ORDER BY pk.id ASC
";
$stmtAssigned = $conn->prepare($sqlAssigned);
$stmtAssigned->bind_param("s", $tanggal);
$stmtAssigned->execute();
$resAssigned = $stmtAssigned->get_result();

$assignedList = [];
$total_upah_hari = 0;
$total_upah_harian = 0;
$total_upah_borongan = 0;
$total_upah_lembur = 0;
$count_harian = 0;
$count_borongan = 0;
$count_lembur = 0;

while ($row = $resAssigned->fetch_assoc()) {
    $assignedList[] = $row;
    $upah = (float)$row['upah_diterima'];
    $total_upah_hari += $upah;
    $total_upah_harian += (float)$row['upah_harian'];
    $total_upah_borongan += (float)$row['upah_borongan'];
    $total_upah_lembur += (float)$row['upah_lembur'];
    if ($row['tipe_gaji'] === 'borongan' || (int)($row['is_borongan'] ?? 0) === 1 || (float)$row['upah_borongan'] > 0) {
        $count_borongan++;
    }
    if ($row['tipe_gaji'] === 'harian' || (float)$row['upah_harian'] > 0) {
        $count_harian++;
    }
    if ((float)$row['jam_lembur'] > 0) {
        $count_lembur++;
    }
}
$total_karyawan_hari = count($assignedList);
$assignedIds = array_map('intval', array_column($assignedList, 'id_karyawan'));

// Ambil detail multi-borongan dari bb_proses_karyawan_borongan
$boronganByPk = [];
$pkIds = array_column($assignedList, 'id');
if (!empty($pkIds)) {
    $inPkStr = implode(',', array_map('intval', $pkIds));
    $qBorongan = $conn->query("SELECT * FROM bb_proses_karyawan_borongan WHERE id_proses_karyawan IN ($inPkStr) ORDER BY id ASC");
    if ($qBorongan) {
        while ($rb = $qBorongan->fetch_assoc()) {
            $boronganByPk[$rb['id_proses_karyawan']][] = $rb;
        }
    }
}

foreach ($assignedList as &$itemRef) {
    if (isset($boronganByPk[$itemRef['id']]) && !empty($boronganByPk[$itemRef['id']])) {
        $itemRef['borongan_items'] = $boronganByPk[$itemRef['id']];
    } elseif (!empty($itemRef['id_packing_fee']) || !empty($itemRef['jenis_borongan']) || (float)$itemRef['tarif_borongan'] > 0 || (float)$itemRef['hasil_kerja_kg'] > 0) {
        $itemRef['borongan_items'] = [[
            'id'                 => 0,
            'id_proses_karyawan' => $itemRef['id'],
            'id_packing_fee'     => $itemRef['id_packing_fee'],
            'jenis_borongan'     => $itemRef['jenis_borongan'],
            'tarif_borongan'     => $itemRef['tarif_borongan'],
            'hasil_kerja_kg'     => $itemRef['hasil_kerja_kg'],
            'upah_borongan'      => $itemRef['upah_borongan']
        ]];
    } else {
        $itemRef['borongan_items'] = [];
    }
}
unset($itemRef);

// Ambil seluruh master karyawan aktif
$sqlKaryawan = "
    SELECT k.*, d.nama_divisi 
    FROM bb_karyawan k
    LEFT JOIN bb_production_division d ON d.id = k.id_divisi
    WHERE (k.status = 'aktif' OR k.status = 'active') AND k.deleted_at IS NULL
    ORDER BY k.nama ASC
";
$resKaryawan = $conn->query($sqlKaryawan);
$karyawanHarian = [];
$karyawanBorongan = [];
if ($resKaryawan) {
    while ($k = $resKaryawan->fetch_assoc()) {
        if (($k['basic'] ?? 'harian') === 'borongan') {
            $karyawanBorongan[] = $k;
        } else {
            $karyawanHarian[] = $k;
        }
    }
}

// Ambil daftar divisi produksi untuk opsi bagian
$resDivisi = $conn->query("SELECT * FROM bb_production_division ORDER BY nama_divisi ASC");
$divisiList = [];
if ($resDivisi) {
    while ($dv = $resDivisi->fetch_assoc()) {
        $divisiList[] = $dv;
    }
}

// Ambil master tarif lembur global (bb_tarif_lembur id = 1)
$resTarifLemburGlobal = $conn->query("SELECT tarif_per_jam FROM bb_tarif_lembur WHERE id = 1 LIMIT 1");
$masterTarifLemburGlobal = 10000.00;
if ($resTarifLemburGlobal && $rowTLG = $resTarifLemburGlobal->fetch_assoc()) {
    $masterTarifLemburGlobal = (float)$rowTLG['tarif_per_jam'];
}

$allKaryawanMaster = array_merge($karyawanHarian, $karyawanBorongan);

// Ambil penugasan karyawan per proses detail (untuk pre-check di modal edit aktivitas)
$resPkPd = $conn->query("SELECT pk.id_proses_detail, pk.id_karyawan FROM bb_proses_karyawan pk WHERE pk.id_proses_detail IS NOT NULL AND ($whereKaryawan) AND pk.tanggal = '$tanggal'");
$karyawanAssignedByPd = [];
if ($resPkPd) {
    while ($rPkp = $resPkPd->fetch_assoc()) {
        $pdId = (int)$rPkp['id_proses_detail'];
        $kId = (int)$rPkp['id_karyawan'];
        if (!isset($karyawanAssignedByPd[$pdId])) {
            $karyawanAssignedByPd[$pdId] = [];
        }
        $karyawanAssignedByPd[$pdId][] = $kId;
    }
}

// Ambil data hasil produksi final hari ini (bb_produksi_harian_final)
$whereFinalCondition = !empty($kode_produksi_batch)
    ? "(kode_produksi = '" . $conn->real_escape_string($kode_produksi_batch) . "' OR id_pembelian IN ($inClause))"
    : (($id_penampungan_group > 0)
        ? "(id_penampungan = $id_penampungan_group OR id_pembelian IN ($inClause))"
        : "id_pembelian = $id_pembelian");

$sqlFinal = "SELECT * FROM bb_produksi_harian_final WHERE ($whereFinalCondition) AND tanggal = ? ORDER BY id ASC";
$stmtFin = $conn->prepare($sqlFinal);
$stmtFin->bind_param("s", $tanggal);
$stmtFin->execute();
$resFin = $stmtFin->get_result();

$hasilFinalList = [];
$total_hasil_final_hari = 0;
while ($rf = $resFin->fetch_assoc()) {
    $hasilFinalList[] = $rf;
    $total_hasil_final_hari += (float)$rf['jumlah_kg'];
}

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
while ($w = $resWadah->fetch_assoc()) {
    $wadahList[] = $w;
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
?>

<?php
$activeMenu = "productions";
$activeModule = "Detail Produksi Harian";
include "../partials/header.php";
include "../partials/sidebar.php";
include "../partials/navbar.php";
?>

<main class="lg:ml-64 bg-gray-50 min-h-screen px-4 py-6 sm:px-6 lg:px-8">
    <!-- Breadcrumb & Top Bar -->
    <div class="mb-6">
        <a href="kelola-sub-batch.php?id_pembelian=<?= $id_pembelian ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-gray-800 transition mb-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
            </svg>
            Kembali ke Tabel Harian
        </a>
        <div class="flex flex-col md:flex-row justify-between md:items-center gap-4">
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Detail Produksi: <?= $namaHari ?>, <?= $tglFormatted ?></h1>
                    <?php if ($tanggal === date('Y-m-d')): ?>
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-blue-100 text-blue-800 border border-blue-300">
                            Hari Ini
                        </span>
                    <?php endif; ?>
                </div>
                <p class="text-xs text-gray-500 mt-1">
                    Sumber Bahan: <strong><?= $sumber_nama ?></strong> (<?= htmlspecialchars($groupInfo['nama_bahan']) ?>)
                </p>
            </div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <button type="button" onclick="openKelolaTahapModal()"
                    class="inline-flex items-center gap-1.5 bg-white border border-blue-300 hover:bg-blue-50 text-blue-800 px-3.5 py-2.5 rounded-xl font-semibold text-xs shadow-2xs transition cursor-pointer">
                    <span class="material-symbols-outlined text-sm text-blue-600">tune</span>
                    Atur Tahap <?= htmlspecialchars($groupInfo['nama_bahan'] ?? '') ?>
                </button>
                <button onclick="openProduksiModal()"
                    class="inline-flex items-center gap-2 bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-xl font-bold text-xs sm:text-sm shadow-sm transition">
                    + Tambah Tahap di Hari Ini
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

    <!-- STAT CARDS HARI INI -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 mb-6">
        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100">
            <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Tahap Dikerjakan</p>
            <h3 class="text-2xl font-extrabold text-gray-900 mt-1"><?= count($activities) ?> Tahap</h3>
            <p class="text-[11px] text-gray-400 mt-1">Pada <?= $tglFormatted ?></p>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Hasil Produksi Final</p>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        Produk Jadi
                    </span>
                </div>
                <h3 class="text-2xl font-extrabold text-emerald-700 mt-1">
                    <?= number_format($total_hasil_final_hari, 0, ',', '.') ?> <span class="text-sm font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                </h3>
                <p class="text-[11px] text-gray-400 mt-1">
                    <?= !empty($hasilFinalList) ? count($hasilFinalList) . ' catatan produk akhir hari ini' : 'Belum ada produk akhir dicatat' ?>
                </p>
            </div>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Tenaga Kerja</p>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-blue-700 border border-blue-200">
                        Hari Ini
                    </span>
                </div>
                <h3 class="text-2xl font-extrabold text-blue-700 mt-1">
                    <?= $total_karyawan_hari ?> <span class="text-sm font-semibold text-gray-500">Orang</span>
                </h3>
                <p class="text-[11px] text-gray-400 mt-1">
                    <?= $count_harian ?> Harian<?= $count_borongan > 0 ? ', ' . $count_borongan . ' Borongan' : '' ?><?= $count_lembur > 0 ? ' (' . $count_lembur . ' Lembur)' : '' ?>
                </p>
            </div>
        </div>

        <div class="bg-white p-5 rounded-2xl shadow-2xs border border-gray-100 flex flex-col justify-between">
            <div>
                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Total Upah Pekerja</p>
                <h3 class="text-2xl font-extrabold text-indigo-700 mt-1">
                    Rp <?= number_format($total_upah_hari, 0, ',', '.') ?>
                </h3>
                <p class="text-[11px] text-gray-400 mt-1">
                    Akumulasi biaya upah hari ini
                </p>
            </div>
        </div>

        <!-- CARD PENYUSUTAN PRODUKSI -->
        <?php if ($ada_penyusutan_terverifikasi): ?>
            <div class="bg-rose-50 p-5 rounded-2xl shadow-2xs border border-rose-200 flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <p class="text-xs font-semibold text-rose-700 uppercase tracking-wider">Penyusutan Sementara</p>
                        <span class="material-symbols-outlined text-sm text-rose-500">trending_down</span>
                    </div>
                    <h3 class="text-xl font-extrabold text-rose-700 mt-1">
                        <?= number_format($total_susut_all_tahap, 0, ',', '.') ?>
                        <span class="text-sm font-semibold text-rose-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                    </h3>
                    <?php if ($persen_susut_total !== null): ?>
                        <p class="text-[11px] text-rose-600 font-bold mt-0.5">
                            <?= number_format($persen_susut_total, 1, ',', '.') ?>% dari input terverifikasi
                        </p>
                    <?php endif; ?>
                    <?php if ($ada_tahap_belum_output): ?>
                        <p class="text-[10px] text-amber-600 italic mt-1">⚠ Ada tahap belum diisi output</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php elseif ($ada_tahap_belum_output): ?>
            <div class="bg-amber-50 p-5 rounded-2xl shadow-2xs border border-amber-200 flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <p class="text-xs font-semibold text-amber-700 uppercase tracking-wider">Penyusutan</p>
                        <span class="material-symbols-outlined text-sm text-amber-500">hourglass_empty</span>
                    </div>
                    <h3 class="text-base font-extrabold text-amber-700 mt-1">Belum Diketahui</h3>
                    <p class="text-[11px] text-amber-600 mt-1">Isi output/hasil timbang pada tahap yang sudah ada input untuk menghitung penyusutan</p>
                </div>
            </div>
        <?php else: ?>
            <div class="bg-gray-50 p-5 rounded-2xl shadow-2xs border border-gray-200 flex flex-col justify-between">
                <div>
                    <div class="flex items-center justify-between mb-1">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">Penyusutan</p>
                        <span class="material-symbols-outlined text-sm text-gray-400">help_outline</span>
                    </div>
                    <h3 class="text-base font-bold text-gray-400 mt-1">Belum Diketahui</h3>
                    <p class="text-[11px] text-gray-400 mt-1">Belum ada data input dan output yang bisa dibandingkan</p>
                </div>
            </div>
        <?php endif; ?>
    </div>



    <!-- SECTION HASIL PRODUKSI FINAL HARI INI -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-6">
        <div class="p-5 border-b border-gray-100 bg-emerald-50/40 flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-800 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-2xl">verified</span>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h3 class="font-bold text-gray-900 text-sm">Hasil Produksi Final Hari Ini</h3>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800 border border-emerald-200">
                            Produk Jadi (Misal Briket)
                        </span>
                    </div>
                    <p class="text-xs text-gray-500 mt-0.5">Catatan hasil akhir produk siap jual / kemas pada <?= $tglFormatted ?>.</p>
                </div>
            </div>
        </div>

        <?php if (!empty($hasilFinalList)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3">No</th>
                            <th class="px-5 py-3">Waktu Input</th>
                            <th class="px-5 py-3">Nama Produk Akhir</th>
                            <th class="px-5 py-3 text-right">Hasil Timbang (Kg)</th>
                            <th class="px-5 py-3">Catatan / Keterangan</th>
                            <th class="px-5 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $noF = 1;
                        foreach ($hasilFinalList as $hf):
                            $waktuF = date('H:i', strtotime($hf['created_at']));
                        ?>
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-5 py-3.5 font-bold text-gray-400"><?= $noF++ ?></td>
                                <td class="px-5 py-3.5 font-mono text-gray-500 whitespace-nowrap"><?= $waktuF ?> WIB</td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                        <span class="material-symbols-outlined text-sm text-emerald-600">inventory_2</span>
                                        <?= htmlspecialchars($hf['nama_produk']) ?>
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-right font-extrabold text-emerald-700 text-sm whitespace-nowrap">
                                    <?= number_format((float)$hf['jumlah_kg'], 0, ',', '.') ?> <span class="text-xs font-semibold text-gray-500"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                                </td>
                                <td class="px-5 py-3.5 text-gray-600 text-xs">
                                    <?= !empty($hf['catatan']) ? htmlspecialchars($hf['catatan']) : '<span class="text-gray-300 italic">-</span>' ?>
                                </td>
                                <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <?php if (!empty($hf['id_proses_detail']) && (int)$hf['id_proses_detail'] > 0): ?>
                                            <span class="inline-flex items-center gap-1 px-2 py-1 rounded-md text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200" title="Dihasilkan otomatis dari aktivitas tahap produksi. Edit melalui tabel aktivitas tahap.">
                                                <span class="material-symbols-outlined text-[13px]">link</span> Dari Aktivitas
                                            </span>
                                        <?php else: ?>
                                            <button type="button"
                                                onclick='openEditHasilFinalModal(<?= json_encode($hf, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                                class="p-1.5 text-blue-600 hover:text-blue-800 hover:bg-blue-50 rounded-lg transition"
                                                title="Edit hasil produksi final">
                                                <span class="material-symbols-outlined text-base">edit</span>
                                            </button>
                                            <button type="button"
                                                onclick="confirmHapusHasilFinal(<?= $hf['id'] ?>, '<?= htmlspecialchars(addslashes($hf['nama_produk'])) ?>', '<?= number_format((float)$hf['jumlah_kg'], 0, ',', '.') ?>')"
                                                class="p-1.5 text-red-600 hover:text-red-800 hover:bg-red-50 rounded-lg transition"
                                                title="Hapus catatan hasil produksi final">
                                                <span class="material-symbols-outlined text-base">delete</span>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-gray-50/80 border-t border-gray-200">
                        <tr>
                            <td colspan="3" class="px-5 py-3 font-bold text-gray-800 text-right uppercase text-[11px]">Total Hasil Akhir Hari Ini:</td>
                            <td class="px-5 py-3 font-extrabold text-emerald-700 text-sm text-right whitespace-nowrap">
                                <?= number_format($total_hasil_final_hari, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                            </td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="p-6 text-center text-gray-500 bg-gray-50/30">
                <div class="w-12 h-12 mx-auto rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mb-2">
                    <span class="material-symbols-outlined text-2xl">inventory_2</span>
                </div>
                <p class="font-bold text-xs text-gray-700">Belum ada hasil produksi final (misal briket) dicatat pada hari ini.</p>
                <p class="text-[11px] text-gray-400 mt-0.5 mb-3">Jika pada hari ini ada produk akhir yang telah selesai dibuat/dikemas, catat jumlahnya di sini.</p>
                <button type="button" onclick="openModalHasilFinal()" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">add_circle</span>
                    + Catat Hasil Produksi Final
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- TABEL RINCIAN TAHAPAN HARI INI -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-8">
        <div class="p-5 border-b border-gray-100 bg-gray-50/50 flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div>
                <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                    </svg>
                    Daftar Tahapan Pengerjaan pada <?= $tglFormatted ?>
                </h3>
                <p class="text-xs text-gray-500 mt-0.5">Alur input, timbang hasil, dan perpindahan stok pada hari ini.</p>
            </div>
            <button onclick="openProduksiModal()" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5">
                + Tambah Tahap
            </button>
        </div>

        <?php if (!empty($activities)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3">No</th>
                            <th class="px-5 py-3">Waktu</th>
                            <th class="px-5 py-3">Tahap Proses</th>
                            <th class="px-5 py-3">Bahan Masuk (Input)</th>
                            <th class="px-5 py-3">Hasil Timbang (Output)</th>
                            <th class="px-5 py-3">Catatan</th>
                            <th class="px-5 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $no = 1;
                        foreach ($activities as $act):
                            $bMasuk = (float)$act['berat_masuk'];
                            $bKeluar = (float)$act['berat_keluar'];
                            $selisih = $bMasuk - $bKeluar;
                            $jam = date('H:i', strtotime($act['created_at']));
                            $wadahAsal = !empty($act['nama_wadah_asal']) ? $act['nama_wadah_asal'] : (!empty($act['label_wadah_asal']) ? $act['label_wadah_asal'] : '');
                            $wadahTujuan = !empty($act['nama_wadah_tujuan']) ? $act['nama_wadah_tujuan'] : (!empty($act['label_wadah_tujuan']) ? $act['label_wadah_tujuan'] : '');
                        ?>
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-5 py-3.5 font-bold text-gray-400"><?= $no++ ?></td>
                                <td class="px-5 py-3.5 font-mono text-gray-500 whitespace-nowrap">
                                    <?= $jam ?> WIB
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-bold bg-indigo-50 text-indigo-800 border border-indigo-200">
                                            <?= htmlspecialchars($act['nama_tahap']) ?>
                                        </span>
                                        <?php if (($act['jenis_pekerjaan'] ?? 'harian') === 'borongan'): ?>
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200" title="Borongan: <?= htmlspecialchars($act['nama_packing_fee'] ?? '-') ?> (Rp <?= number_format($act['tarif_packing_fee'] ?? 0, 0, ',', '.') ?>/kg)">
                                                <span class="material-symbols-outlined text-[13px] text-amber-600">inventory_2</span>
                                                <span>Borongan</span>
                                                <?php if (!empty($act['nama_packing_fee'])): ?>
                                                    <span class="text-amber-900 font-extrabold">(<?= htmlspecialchars($act['nama_packing_fee']) ?>)</span>
                                                <?php endif; ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-50 text-blue-700 border border-blue-200" title="Skema Harian">
                                                <span class="material-symbols-outlined text-[13px] text-blue-600">schedule</span>
                                                <span>Harian</span>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-gray-900 text-xs">
                                        <?= number_format($bMasuk, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?>
                                    </div>
                                    <div class="text-[11px] text-gray-500 mt-0.5">
                                        <?php if ($act['id_wadah_asal'] > 0): ?>
                                            <span class="text-amber-700 font-medium">📦 Dari Wadah <?= htmlspecialchars($wadahAsal) ?></span>
                                        <?php else: ?>
                                            <span class="text-gray-500">🌾 Dari Bahan Mentah Gudang</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-emerald-700 text-xs">
                                        <?= number_format($bKeluar, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?>
                                        <span class="text-[10px] text-gray-400 font-normal">(<?= round($bKeluar / 25, 1) ?> krg @ 25kg)</span>
                                    </div>
                                    <div class="text-[11px] mt-1 space-y-1">
                                        <?php if (!empty($act['output_items']) && count($act['output_items']) > 1): ?>
                                            <?php foreach ($act['output_items'] as $out):
                                                $outBk = (float)$out['berat_keluar'];
                                            ?>
                                                <div class="flex items-center justify-between gap-1.5 bg-emerald-50/60 px-2 py-0.5 rounded border border-emerald-100 text-[10px]">
                                                    <span class="font-bold text-emerald-900"><?= number_format($outBk, 0, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan']) ?></span>
                                                    <span>
                                                        <?php if ($out['tipe_tujuan'] === 'produk'): ?>
                                                            <span class="text-emerald-800 font-bold">🏆 <?= htmlspecialchars($out['nama_produk_tujuan'] ?? 'Produk Jadi') ?></span>
                                                        <?php elseif ($out['tipe_tujuan'] === 'wadah'): ?>
                                                            <span class="text-amber-800 font-medium">📦 <?= htmlspecialchars($out['nama_wadah_tujuan'] ?? $out['label_wadah_tujuan'] ?? 'Wadah') ?></span>
                                                        <?php else: ?>
                                                            <span class="text-gray-400 italic">Tanpa wadah</span>
                                                        <?php endif; ?>
                                                        <?php if (!empty($out['keterangan'])): ?>
                                                            <span class="text-gray-500 italic">(<?= htmlspecialchars($out['keterangan']) ?>)</span>
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <?php if (!empty($act['id_hasil_produksi']) && (int)$act['id_hasil_produksi'] > 0): ?>
                                                <span class="text-emerald-800 font-bold flex items-center gap-1">
                                                    <span class="material-symbols-outlined text-[13px] text-emerald-600">inventory_2</span>
                                                    🏆 Masuk Produk Jadi: <?= htmlspecialchars($act['nama_produk_tujuan'] ?? 'Produk Hasil Akhir') ?>
                                                </span>
                                            <?php elseif ($act['id_wadah_tujuan'] > 0): ?>
                                                <span class="text-amber-800 font-medium">📥 Masuk ke Wadah <?= htmlspecialchars($wadahTujuan) ?></span>
                                            <?php else: ?>
                                                <span class="text-gray-400 italic">Tidak masuk wadah / produk</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5 text-gray-500 text-xs">
                                    <?= !empty($act['catatan']) ? htmlspecialchars($act['catatan']) : '<span class="text-gray-300">-</span>' ?>
                                </td>
                                <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <button type="button"
                                            onclick='openEditAktivitasModal(<?= json_encode($act, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                            class="p-1.5 text-blue-600 hover:text-blue-800 hover:bg-blue-50 rounded-lg transition inline-flex items-center"
                                            title="Edit rincian aktivitas produksi ini">
                                            <span class="material-symbols-outlined text-base">edit</span>
                                        </button>
                                        <button type="button" onclick="confirmHapusAktivitas(<?= $act['id'] ?>, '<?= htmlspecialchars(addslashes($act['nama_tahap'])) ?>', '<?= date('d/m/Y', strtotime($act['tanggal_proses'])) ?>')"
                                            class="p-1.5 text-red-600 hover:text-red-800 hover:bg-red-50 rounded-lg transition inline-flex items-center"
                                            title="Hapus catatan aktivitas ini & kembalikan stok">
                                            <span class="material-symbols-outlined text-base">delete</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="px-6 py-12 text-center text-gray-500">
                <span class="material-symbols-outlined text-gray-300 text-4xl mb-2">event_busy</span>
                <p class="font-medium text-sm text-gray-700">Belum ada tahapan pengerjaan pada tanggal ini.</p>
                <p class="text-xs text-gray-400 mt-1 mb-4">Klik tombol <strong>+ Tambah Tahap di Hari Ini</strong> untuk mencatat proses.</p>
                <button onclick="openProduksiModal()" class="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-bold transition shadow-sm inline-flex items-center gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                    </svg>
                    + Tambah Tahap di Hari Ini
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- ========================================================== -->
    <!-- TABEL DAFTAR TENAGA KERJA HARI INI                         -->
    <!-- ========================================================== -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 overflow-hidden mb-8">

        <div class="p-5 border-b border-gray-100 bg-gray-50/50 flex flex-col sm:flex-row justify-between sm:items-center gap-3">
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h3 class="font-bold text-gray-900 text-sm flex items-center gap-2">
                        <span class="material-symbols-outlined text-indigo-600 text-lg">badge</span>
                        Daftar Tenaga Kerja Hari Ini
                    </h3>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-indigo-50 text-indigo-800 border border-indigo-200">
                        <?= $tglFormatted ?>
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-xs font-bold bg-gray-100 text-gray-700 border border-gray-200">
                        <?= count($assignedList) ?> Pekerja
                    </span>
                </div>
                <p class="text-xs text-gray-500 mt-1">
                    Kelola penugasan tenaga kerja, pembagian bagian/divisi kerja, absensi jam kerja, dan rincian upah harian/borongan pada tanggal ini.
                </p>
            </div>
            <button type="button" onclick="openModalTambahKaryawan()"
                class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold transition shadow-2xs inline-flex items-center gap-1.5 self-start sm:self-auto">
                <span class="material-symbols-outlined text-base">person_add</span>
                + Tambah Tenaga Kerja
            </button>
        </div>

        <?php if (!empty($assignedList)): ?>
            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left text-gray-700">
                    <thead class="bg-gray-800 text-yellow-400 font-semibold uppercase text-[10px]">
                        <tr>
                            <th class="px-5 py-3">No</th>
                            <th class="px-5 py-3">Nama Karyawan</th>
                            <th class="px-5 py-3">Bagian / Divisi</th>
                            <th class="px-5 py-3">Skema Kerja</th>
                            <th class="px-5 py-3">Rincian Kerja</th>
                            <th class="px-5 py-3 text-right">Tarif Satuan</th>
                            <th class="px-5 py-3 text-right">Upah Diterima</th>
                            <th class="px-5 py-3">Catatan</th>
                            <th class="px-5 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 bg-white">
                        <?php
                        $noK = 1;
                        foreach ($assignedList as $item):
                            $isPureBorongan = ($item['tipe_gaji'] === 'borongan');
                            $hasBorongan = ($isPureBorongan || (int)($item['is_borongan'] ?? 0) === 1 || ((float)($item['upah_borongan'] ?? 0) > 0));
                            $hasHarian = (!$isPureBorongan && ((float)($item['upah_harian'] ?? 0) > 0 || (float)($item['jam_kerja'] ?? 0) > 0 || $item['tipe_gaji'] === 'harian'));
                            $hasLembur = ((float)($item['jam_lembur'] ?? 0) > 0);
                            $upah = (float)$item['upah_diterima'];
                        ?>
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-5 py-3.5 font-bold text-gray-400"><?= $noK++ ?></td>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-gray-900 text-xs">
                                        <?= htmlspecialchars($item['nama_karyawan']) ?>
                                    </div>
                                    <div class="text-[11px] text-gray-400 mt-0.5 flex items-center gap-1.5">
                                        <?php if (!empty($item['no_wa'])): ?>
                                            <span>📱 <?= htmlspecialchars($item['no_wa']) ?></span>
                                        <?php else: ?>
                                            <span class="text-gray-300">-</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-bold bg-indigo-50 text-indigo-800 border border-indigo-200">
                                        <span class="material-symbols-outlined text-[13px] text-indigo-600">work</span>
                                        <?= htmlspecialchars($item['nama_divisi'] ?: 'Umum') ?>
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <?php if ($hasHarian && $hasBorongan): ?>
                                        <div class="flex flex-col gap-1 items-start">
                                            <span class="px-2.5 py-0.5 rounded-lg text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200 inline-flex items-center gap-1">
                                                <span class="material-symbols-outlined text-xs">swap_horiz</span>
                                                Harian + Borongan
                                            </span>
                                            <?php if ($hasLembur): ?>
                                                <span class="px-2 py-0.2 rounded text-[9px] font-bold bg-amber-50 text-amber-700 border border-amber-200 inline-flex items-center gap-0.5">
                                                    <span class="material-symbols-outlined text-[11px]">more_time</span>
                                                    + Lembur <?= (float)$item['jam_lembur'] ?> Jam
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($isPureBorongan): ?>
                                        <div class="flex flex-col gap-1 items-start">
                                            <span class="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-purple-100 text-purple-800 border border-purple-200 inline-flex items-center gap-1">
                                                <span class="material-symbols-outlined text-xs">inventory</span>
                                                Borongan
                                            </span>
                                            <?php if ($hasLembur): ?>
                                                <span class="px-2 py-0.2 rounded text-[9px] font-bold bg-amber-50 text-amber-700 border border-amber-200 inline-flex items-center gap-0.5">
                                                    <span class="material-symbols-outlined text-[11px]">more_time</span>
                                                    + Lembur <?= (float)$item['jam_lembur'] ?> Jam
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="flex flex-col gap-1 items-start">
                                            <span class="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-blue-100 text-blue-800 border border-blue-200 inline-flex items-center gap-1">
                                                <span class="material-symbols-outlined text-xs">schedule</span>
                                                Harian
                                            </span>
                                            <?php if ($hasLembur): ?>
                                                <span class="px-2 py-0.2 rounded text-[9px] font-bold bg-amber-50 text-amber-700 border border-amber-200 inline-flex items-center gap-0.5">
                                                    <span class="material-symbols-outlined text-[11px]">more_time</span>
                                                    + Lembur <?= (float)$item['jam_lembur'] ?> Jam
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 space-y-1">
                                    <?php if ($hasHarian): ?>
                                        <div class="text-xs text-gray-800">
                                            <?php if ($item['tipe_jam_kerja'] === 'full_day'): ?>
                                                <span class="font-bold text-blue-800">Harian:</span> Full Sehari (8 Jam Kerja)
                                            <?php else: ?>
                                                <span class="font-bold text-blue-800">Harian:</span> <?= (float)$item['jam_kerja'] ?> Jam Kerja
                                            <?php endif; ?>
                                            <span class="text-gray-500 font-semibold">(Rp <?= number_format((float)$item['upah_harian'], 0, ',', '.') ?>)</span>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($hasBorongan): ?>
                                        <div class="space-y-1">
                                            <?php if (!empty($item['borongan_items'])): ?>
                                                <?php foreach ($item['borongan_items'] as $bi): ?>
                                                    <div class="text-xs text-purple-900 flex items-center gap-1.5 flex-wrap">
                                                        <span class="font-bold text-purple-800">Borongan:</span>
                                                        <span><?= htmlspecialchars($bi['jenis_borongan'] ?: 'Packing') ?></span>
                                                        <?php if ((float)$bi['hasil_kerja_kg'] > 0): ?>
                                                            <strong><?= number_format((float)$bi['hasil_kerja_kg'], 1, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></strong>
                                                            <span class="text-purple-600 font-semibold">(Rp <?= number_format((float)$bi['upah_borongan'], 0, ',', '.') ?>)</span>
                                                        <?php else: ?>
                                                            <span class="inline-flex items-center px-1.5 py-0.2 rounded text-[10px] font-semibold bg-amber-50 text-amber-700 border border-amber-200">
                                                                Belum Selesai (0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>)
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <div class="text-xs text-purple-900">
                                                    <span class="font-bold text-purple-800">Borongan:</span> <?= htmlspecialchars($item['jenis_borongan'] ?: 'Packing') ?>
                                                    <?php if ((float)$item['hasil_kerja_kg'] > 0): ?>
                                                        <strong><?= number_format((float)$item['hasil_kerja_kg'], 1, ',', '.') ?> <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></strong>
                                                        <span class="text-purple-600 font-semibold">(Rp <?= number_format((float)$item['upah_borongan'], 0, ',', '.') ?>)</span>
                                                    <?php else: ?>
                                                        <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-50 text-amber-700 border border-amber-200">
                                                            Belum Selesai (0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>)
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($hasLembur): ?>
                                        <div class="text-xs text-amber-900">
                                            <span class="font-bold text-amber-800">Lembur:</span> <?= (float)$item['jam_lembur'] ?> Jam
                                            <span class="text-amber-600 font-semibold">(Rp <?= number_format((float)$item['upah_lembur'], 0, ',', '.') ?>)</span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap text-xs text-gray-600 space-y-1">
                                    <?php if ($hasHarian): ?>
                                        <div>
                                            <span class="text-[10px] text-gray-400">Gaji:</span> Rp <?= number_format((float)$item['gaji_pokok_harian'], 0, ',', '.') ?>/hr
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($hasBorongan): ?>
                                        <?php if (!empty($item['borongan_items'])): ?>
                                            <?php foreach ($item['borongan_items'] as $bi): ?>
                                                <div>
                                                    <span class="text-[10px] text-purple-500"><?= htmlspecialchars($bi['jenis_borongan'] ?: 'Borongan') ?>:</span> Rp <?= number_format((float)$bi['tarif_borongan'], 0, ',', '.') ?>/kg
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div>
                                                <span class="text-[10px] text-purple-500">Borongan:</span> Rp <?= number_format((float)$item['tarif_borongan'], 0, ',', '.') ?>/kg
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($hasLembur): ?>
                                        <div>
                                            <span class="text-[10px] text-amber-500">Lembur:</span> Rp <?= number_format((float)$item['tarif_lembur'], 0, ',', '.') ?>/jam
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <span class="text-sm font-extrabold text-emerald-700">
                                        Rp <?= number_format($upah, 0, ',', '.') ?>
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-gray-500 text-xs">
                                    <?= !empty($item['catatan']) ? htmlspecialchars($item['catatan']) : '<span class="text-gray-300">-</span>' ?>
                                </td>
                                <td class="px-5 py-3.5 text-center whitespace-nowrap">
                                    <div class="flex items-center justify-center gap-1">
                                        <button type="button" onclick='openModalEditKaryawan(<?= json_encode($item, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                            class="p-1.5 text-blue-600 hover:text-blue-800 hover:bg-blue-50 rounded-lg transition" title="Edit Penugasan Karyawan">
                                            <span class="material-symbols-outlined text-base">edit</span>
                                        </button>
                                        <button type="button" onclick="confirmHapusKaryawan(<?= $item['id'] ?>, '<?= htmlspecialchars(addslashes($item['nama_karyawan'])) ?>')"
                                            class="p-1.5 text-red-600 hover:text-red-800 hover:bg-red-50 rounded-lg transition" title="Hapus dari Hari Ini">
                                            <span class="material-symbols-outlined text-base">delete</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200">
                        <tr>
                            <td colspan="6" class="px-5 py-3.5 text-right font-bold text-gray-700 uppercase tracking-wider text-xs">
                                Total Biaya Tenaga Kerja Hari Ini:
                            </td>
                            <td class="px-5 py-3.5 text-right font-black text-emerald-800 text-sm whitespace-nowrap">
                                Rp <?= number_format($total_upah_hari, 0, ',', '.') ?>
                            </td>
                            <td colspan="2" class="px-5 py-3.5 text-xs text-gray-500 font-semibold">
                                (<?= count($assignedList) ?> pekerja: <?= $count_harian ?> Harian, <?= $count_borongan ?> Borongan<?= $count_lembur > 0 ? ', ' . $count_lembur . ' Lembur' : '' ?>)
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="px-6 py-12 text-center text-gray-500">
                <span class="material-symbols-outlined text-gray-300 text-4xl mb-2">group_off</span>
                <p class="text-sm font-semibold text-gray-700">Belum Ada Tenaga Kerja Ditugaskan pada Hari Ini</p>
                <p class="text-xs text-gray-400 mt-1 max-w-sm mx-auto">
                    Klik tombol di bawah untuk memasukkan pekerja harian atau regu borongan beserta pilihan bagian/divisinya.
                </p>
                <div class="mt-4">
                    <button type="button" onclick="openModalTambahKaryawan()"
                        class="px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs rounded-xl shadow-2xs transition inline-flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-base">person_add</span>
                        + Tambah Tenaga Kerja Sekarang
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- STOK WADAH ANTAR-TAHAP (WIP) OVERVIEW -->
    <div class="bg-white rounded-2xl shadow-2xs border border-gray-100 p-5 mb-8">
        <h4 class="font-bold text-gray-800 text-sm mb-3 flex items-center gap-2">
            <span class="material-symbols-outlined text-amber-600 text-base">inventory_2</span>
            Sisa Stok Bahan
        </h4>
        <?php if (!empty($wadahList)): ?>
            <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-3">
                <?php foreach ($wadahList as $w):
                    $stk = (float)$w['stok_tersedia'];
                ?>
                    <div onclick="viewMutasiWadah(<?= $w['id'] ?>)"
                        class="p-3 rounded-xl border cursor-pointer hover:shadow-md hover:border-amber-400 transition group <?= $stk > 0 ? 'bg-amber-50/70 border-amber-200' : 'bg-gray-50 border-gray-200 opacity-60 hover:opacity-100' ?>"
                        title="Klik untuk melihat riwayat mutasi wadah ini">
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-gray-500 block truncate"><?= htmlspecialchars($w['nama_tahap']) ?></span>
                            <span class="material-symbols-outlined text-xs text-gray-400 group-hover:text-amber-600 transition">history</span>
                        </div>
                        <div class="text-base font-extrabold <?= $stk > 0 ? 'text-amber-900' : 'text-gray-400' ?> mt-1">
                            <?= number_format($stk, 0, ',', '.') ?> <span class="text-[10px] font-normal"><?= htmlspecialchars($groupInfo['satuan']) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="text-xs text-gray-400 italic">Belum ada wadah penampung stok tahap.</p>
        <?php endif; ?>
    </div>
</main>

<!-- Reusable Template Output Row untuk Modal Tambah & Edit Produksi -->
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
<!-- MODAL + PRODUKSI (PRE-SET TANGGAL HARI INI - 2 KOLOM)       -->
<!-- ========================================================== -->
<div id="modalProduksiHarian" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-2 sm:p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-5xl overflow-hidden border border-gray-100 my-2 sm:my-4 flex flex-col max-h-[96vh]">
        <div class="p-4 sm:p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50/90 shrink-0">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-600 text-white flex items-center justify-center shadow-2xs">
                    <span class="material-symbols-outlined text-xl">factory</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-blue-950 flex items-center gap-2">
                        + Catat Aktivitas Produksi
                    </h3>
                    <p class="text-xs text-blue-700">Tanggal: <?= $tglFormatted ?> &bull; Sumber: <?= $sumber_nama ?></p>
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
            <input type="hidden" name="metode_produksi" value="<?= htmlspecialchars($rPD['metode_produksi'] ?? 'harian') ?>">
            <input type="hidden" name="jenis_pekerjaan" value="harian">
            <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">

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
                        <input type="date" name="tanggal_proses" id="mp_tanggal_proses" value="<?= htmlspecialchars($tanggal) ?>" required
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

                    <!-- 4. TENAGA KERJA KHUSUS TAHAP INI -->
                    <div class="p-3.5 bg-white border border-gray-200 rounded-xl space-y-2">
                        <div class="flex items-center justify-between">
                            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-base text-blue-600">badge</span>
                                Tenaga Kerja Tahap Ini <span class="text-gray-400 font-normal lowercase">(opsional)</span>
                            </label>
                            <button type="button" onclick="toggleSelectAllKaryawanTahap('mp')" class="text-[11px] font-bold text-blue-600 hover:text-blue-800 hover:underline cursor-pointer">
                                Pilih Semua
                            </button>
                        </div>
                        <p class="text-[11px] text-gray-500 leading-tight">
                            Pekerja yang dicentang akan dikhususkan untuk tahap ini dan tidak membebani tahap lainnya.
                        </p>
                        <div class="space-y-1.5 max-h-36 overflow-y-auto pr-1 border border-gray-100 rounded-lg p-2 bg-gray-50/50">
                            <?php if (empty($allKaryawanMaster)): ?>
                                <p class="text-[11px] text-gray-400 italic text-center py-2">Belum ada data master karyawan aktif.</p>
                            <?php else: ?>
                                <?php foreach ($allKaryawanMaster as $mk): ?>
                                    <label class="flex items-center justify-between p-2 rounded-lg border border-gray-200 bg-white hover:border-blue-300 hover:bg-blue-50/20 cursor-pointer transition shadow-2xs">
                                        <div class="flex items-center gap-2.5">
                                            <input type="checkbox" name="karyawan_tahap_ids[]" value="<?= $mk['id'] ?>" class="chk-karyawan-tahap-mp w-4 h-4 text-blue-600 rounded border-gray-300 focus:ring-blue-500">
                                            <div>
                                                <span class="text-xs font-bold text-gray-800"><?= htmlspecialchars($mk['nama']) ?></span>
                                                <span class="text-[10px] text-gray-400 ml-1">(<?= ucfirst($mk['basic'] ?? $mk['tipe_gaji'] ?? 'harian') ?>)</span>
                                            </div>
                                        </div>
                                        <span class="text-[11px] font-semibold text-gray-600">Rp <?= number_format((float)($mk['gaji'] ?? 0), 0, ',', '.') ?></span>
                                    </label>
                                <?php endforeach; ?>
                            <?php endif; ?>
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
            <button type="button" onclick="closeKelolaTahapModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1.5 hover:bg-blue-100/60 transition cursor-pointer">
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
                        class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs rounded-xl transition inline-flex items-center gap-1 shadow-2xs cursor-pointer">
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
                    <span class="text-[11px] text-gray-500 font-medium">Klik <strong>🧪 Atur Bahan Tambahan</strong> untuk mengatur takaran otomatis</span>
                </div>
                <div id="listTahapContainer" class="space-y-3">
                    <!-- Populated via JS -->
                </div>
            </div>
        </div>

        <div class="p-4 border-t border-gray-100 bg-gray-50 flex justify-end shrink-0">
            <button type="button" onclick="closeKelolaTahapModal()"
                class="px-5 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 font-bold text-xs rounded-xl transition cursor-pointer">
                Selesai / Tutup
            </button>
        </div>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL EDIT AKTIVITAS PRODUKSI                              -->
<!-- ========================================================== -->
<div id="modalEditAktivitas" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-4xl overflow-hidden border border-gray-100 flex flex-col max-h-[90vh]">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-blue-50">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">edit</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-blue-950">Edit Aktivitas Produksi</h3>
                    <p class="text-xs text-blue-700">Perbarui rincian tahapan, timbangan, atau perpindahan wadah</p>
                </div>
            </div>
            <button type="button" onclick="closeEditAktivitasModal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-blue-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="proses-batch.php" method="POST" class="p-6 overflow-y-auto">
            <input type="hidden" name="action" value="edit_aktivitas">
            <input type="hidden" name="id_detail" id="edit_id_detail" value="">
            <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 mb-5">
                <!-- KOLOM 1: TAHAP & SUMBER BAHAN -->
                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                            Tahap Proses <span class="text-red-500">*</span>
                        </label>
                        <select name="nama_tahap" id="edit_nama_tahap" required
                            class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 bg-white focus:ring-2 focus:ring-blue-500 focus:outline-none transition">
                            <option value="">-- Pilih Tahap Proses --</option>
                            <?php foreach ($tahapList as $tp): ?>
                                <option value="<?= htmlspecialchars($tp['nama_proses']) ?>"><?= htmlspecialchars($tp['nama_proses']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Jenis Pekerjaan Edit (Harian / Borongan) -->
                    <div class="p-4 bg-gray-50 border border-gray-200 rounded-xl space-y-3">
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                            Jenis Pekerjaan <span class="text-red-500">*</span>
                        </label>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="flex items-center gap-2 p-2.5 rounded-lg border border-gray-200 bg-white cursor-pointer transition" id="label_edit_radio_harian">
                                <input type="radio" name="jenis_pekerjaan" id="edit_jp_harian" value="harian" checked onchange="toggleJenisPekerjaanEdit(this.value)" class="text-blue-600 focus:ring-blue-500">
                                <span class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-sm text-blue-600">schedule</span>
                                    Harian
                                </span>
                            </label>
                            <label class="flex items-center gap-2 p-2.5 rounded-lg border border-gray-200 bg-white cursor-pointer transition" id="label_edit_radio_borongan">
                                <input type="radio" name="jenis_pekerjaan" id="edit_jp_borongan" value="borongan" onchange="toggleJenisPekerjaanEdit(this.value)" class="text-amber-600 focus:ring-amber-500">
                                <span class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-sm text-amber-600">inventory_2</span>
                                    Borongan
                                </span>
                            </label>
                        </div>

                        <!-- Dropdown Biaya Borongan Edit -->
                        <div id="box_pilihan_borongan_edit" class="hidden pt-1 space-y-1.5">
                            <label class="block text-[11px] font-bold text-amber-900">
                                Pilih Tarif Biaya Borongan: <span class="text-red-500">*</span>
                            </label>
                            <select name="id_packing_fee" id="edit_id_packing_fee"
                                class="w-full px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white font-semibold text-gray-800 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <option value="">-- Pilih Jenis & Tarif Borongan --</option>
                                <?php foreach ($packingFeeList as $pf): ?>
                                    <option value="<?= $pf['id'] ?>" data-tarif="<?= (float)$pf['biaya_per_kg'] ?>" data-nama="<?= htmlspecialchars($pf['nama_biaya']) ?>">
                                        <?= htmlspecialchars($pf['nama_biaya']) ?> — Rp <?= number_format($pf['biaya_per_kg'], 0, ',', '.') ?> / <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?><?= !empty($pf['keterangan']) ? ' (' . htmlspecialchars($pf['keterangan']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="p-4 bg-gray-50 border border-gray-200 rounded-xl space-y-3">
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider">
                            Sumber Bahan Masuk (Input) <span class="text-red-500">*</span>
                        </label>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label class="flex items-center gap-2 p-2 rounded-lg border cursor-pointer transition bg-white">
                                <input type="radio" name="sumber_bahan" id="edit_sumber_mentah" value="mentah" checked onchange="toggleSumberBahanEdit(this.value)" class="text-blue-600">
                                <span class="text-xs font-semibold text-gray-800">1. Bahan Gudang</span>
                            </label>
                            <label class="flex items-center gap-2 p-2 rounded-lg border cursor-pointer transition bg-white">
                                <input type="radio" name="sumber_bahan" id="edit_sumber_wadah" value="wadah" onchange="toggleSumberBahanEdit(this.value)" class="text-blue-600">
                                <span class="text-xs font-semibold text-gray-800">2. Dari Wadah WIP</span>
                            </label>
                        </div>

                        <div id="box_wadah_asal_edit" class="hidden pt-1 space-y-1.5">
                            <label class="block text-[11px] font-bold text-amber-900">
                                Wadah Asal:
                            </label>
                            <select name="id_wadah_asal" id="edit_id_wadah_asal"
                                class="w-full px-3 py-2 border border-amber-300 rounded-lg text-xs bg-white font-medium focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <option value="0">-- Pilih Wadah Sumber Bahan --</option>
                                <?php foreach ($wadahList as $w): ?>
                                    <option value="<?= $w['id'] ?>">
                                        Wadah <?= htmlspecialchars($w['nama_tahap']) ?> (<?= htmlspecialchars($w['nama_wadah']) ?>) — Sisa: <?= number_format($w['stok_tersedia'], 0, ',', '.') ?> Kg
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label class="block text-[11px] font-bold text-gray-700 mb-1">
                                Berat Bahan Masuk (<span class="font-bold text-blue-700"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>)
                            </label>
                            <div class="relative">
                                <input type="text" name="berat_masuk" id="edit_berat_masuk" placeholder="0"
                                    class="format-number w-full px-3.5 py-2 pr-12 border border-gray-300 rounded-xl text-sm font-bold text-gray-900 focus:ring-2 focus:ring-blue-500 focus:outline-none">
                                <span class="absolute right-3.5 top-2 text-xs font-bold text-gray-400"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                            </div>
                        </div>

                        <!-- Notifikasi Live Resep Standar Bahan Tambahan pada Modal Edit -->
                        <div id="edit_notif_bahan_tambahan" class="mt-2.5 hidden"></div>
                    </div>

                    <!-- 4. TENAGA KERJA KHUSUS TAHAP INI (EDIT) -->
                    <div class="p-3.5 bg-white border border-gray-200 rounded-xl space-y-2">
                        <div class="flex items-center justify-between">
                            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-base text-blue-600">badge</span>
                                Tenaga Kerja Tahap Ini <span class="text-gray-400 font-normal lowercase">(opsional)</span>
                            </label>
                            <button type="button" onclick="toggleSelectAllKaryawanTahap('edit')" class="text-[11px] font-bold text-blue-600 hover:text-blue-800 hover:underline cursor-pointer">
                                Pilih Semua
                            </button>
                        </div>
                        <p class="text-[11px] text-gray-500 leading-tight">
                            Centang pekerja yang bertugas pada aktivitas tahap ini.
                        </p>
                        <div class="space-y-1.5 max-h-36 overflow-y-auto pr-1 border border-gray-100 rounded-lg p-2 bg-gray-50/50">
                            <?php if (empty($allKaryawanMaster)): ?>
                                <p class="text-[11px] text-gray-400 italic text-center py-2">Belum ada data master karyawan aktif.</p>
                            <?php else: ?>
                                <?php foreach ($allKaryawanMaster as $mk): ?>
                                    <label class="flex items-center justify-between p-2 rounded-lg border border-gray-200 bg-white hover:border-blue-300 hover:bg-blue-50/20 cursor-pointer transition shadow-2xs">
                                        <div class="flex items-center gap-2.5">
                                            <input type="checkbox" name="karyawan_tahap_ids[]" value="<?= $mk['id'] ?>" class="chk-karyawan-tahap-edit w-4 h-4 text-blue-600 rounded border-gray-300 focus:ring-blue-500">
                                            <div>
                                                <span class="text-xs font-bold text-gray-800"><?= htmlspecialchars($mk['nama']) ?></span>
                                                <span class="text-[10px] text-gray-400 ml-1">(<?= ucfirst($mk['basic'] ?? $mk['tipe_gaji'] ?? 'harian') ?>)</span>
                                            </div>
                                        </div>
                                        <span class="text-[11px] font-semibold text-gray-600">Rp <?= number_format((float)($mk['gaji'] ?? 0), 0, ',', '.') ?></span>
                                    </label>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- KOLOM 2: HASIL OUTPUT & WADAH TUJUAN -->
                <div class="space-y-4">
                    <div class="p-4 bg-emerald-50/60 border border-emerald-200 rounded-xl space-y-3">
                        <div class="flex items-center justify-between">
                            <label class="block text-xs font-bold text-emerald-950 uppercase tracking-wider">
                                Hasil Timbang Jadi (Bisa > 1 Output)
                            </label>
                            <button type="button" onclick="tambahBarisOutput('edit')"
                                class="inline-flex items-center gap-1 px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] rounded-lg shadow-2xs transition cursor-pointer">
                                <span class="material-symbols-outlined text-sm">add_circle</span>
                                Tambah Output
                            </button>
                        </div>

                        <!-- Container Baris Output Edit -->
                        <div id="container_output_edit" class="space-y-2.5"></div>

                        <!-- Total Output Live Info Edit -->
                        <div class="p-2.5 bg-emerald-100/70 border border-emerald-200 rounded-xl flex items-center justify-between text-xs">
                            <span class="font-bold text-emerald-900">Total Output Timbang:</span>
                            <span id="edit_total_output_badge" class="font-black text-sm text-emerald-950">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                            <input type="hidden" name="berat_keluar" id="edit_berat_keluar" value="0">
                        </div>

                        <!-- Indikator Live Susut Realtime Modal Edit -->
                        <div id="edit_box_susut" class="hidden mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="material-symbols-outlined text-base shrink-0" id="edit_susut_icon">trending_down</span>
                                <div>
                                    <span id="edit_susut_label" class="font-bold block">Susut Tahap Ini:</span>
                                    <span id="edit_susut_subtext" class="text-[10px] text-gray-500 block leading-tight">Selisih bahan masuk vs total hasil output</span>
                                </div>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="font-extrabold text-sm" id="edit_susut_val">0 <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></div>
                                <div class="text-[10px] font-bold" id="edit_susut_pct">(0%)</div>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">Catatan</label>
                        <textarea name="catatan" id="edit_catatan" rows="2" placeholder="Catatan aktivitas..."
                            class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:outline-none"></textarea>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-gray-100">
                <button type="button" onclick="closeEditAktivitasModal()"
                    class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-sm transition">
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
<!-- MODAL TAMBAH TENAGA KERJA HARIAN (DENGAN PILIHAN BAGIAN)   -->
<!-- ========================================================== -->
<div id="modalTambahKaryawan" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-2xl overflow-hidden border border-gray-100 my-8">
        <!-- Header -->
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-indigo-50/70">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">group_add</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-indigo-950">Tambah Tenaga Kerja Hari Ini</h3>
                    <p class="text-xs text-indigo-700">Tanggal Produksi: <strong><?= $tglFormatted ?></strong></p>
                </div>
            </div>
            <button type="button" onclick="closeModalTambahKaryawan()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-indigo-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form method="POST" action="proses-batch.php" class="p-6 space-y-4">
            <input type="hidden" name="action" value="tambah_karyawan_harian">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="tanggal" value="<?= htmlspecialchars($tanggal) ?>">
            <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">
            <input type="hidden" name="tipe_gaji" id="tambah_tipe_gaji" value="harian">

            <!-- PILIHAN BAGIAN / DIVISI KERJA DARI TAHAP PROSES -->
            <div class="p-3.5 bg-indigo-50/60 border border-indigo-200 rounded-2xl space-y-1.5">
                <label class="block text-xs font-bold text-indigo-950 uppercase tracking-wider flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base text-indigo-600">work</span>
                    Bagian / Divisi Kerja Hari Ini
                </label>
                <select name="id_divisi" id="add_id_divisi" onchange="syncNamaDivisi('add')"
                    class="w-full px-3.5 py-2.5 border border-indigo-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                    <option value="0" data-nama="">-- Gunakan Bagian Bawaan Karyawan / Tanpa Divisi --</option>
                    <?php foreach ($tahapList as $tp): ?>
                        <option value="<?= $tp['id'] ?>" data-nama="<?= htmlspecialchars($tp['nama_proses']) ?>">
                            Tahap <?= htmlspecialchars($tp['nama_proses']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="nama_divisi" id="add_nama_divisi" value="">
                <input type="hidden" name="id_proses_master" id="add_id_proses_master" value="0">
                <input type="hidden" name="nama_tahap" id="add_nama_tahap" value="">
                <p class="text-[11px] text-indigo-700 leading-tight">
                    Pekerja yang ditambahkan akan dimasukkan ke bagian/tahap proses kerja yang dipilih.
                </p>
            </div>

            <!-- 1. FILTER TABS DI ATAS (HARIAN / BORONGAN) -->
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-2">
                    Pilih Skema Tenaga Kerja
                </label>
                <div class="p-1.5 bg-gray-100/90 rounded-2xl flex items-center gap-1.5 border border-gray-200">
                    <button type="button" onclick="setSkemaTambah('harian')" id="btnTabHarian"
                        class="flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 bg-white text-blue-700 shadow-sm border border-blue-200">
                        <span class="material-symbols-outlined text-base">badge</span>
                        <span>1. Karyawan Harian</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] bg-blue-100 text-blue-800 font-extrabold"><?= count($karyawanHarian) ?></span>
                    </button>
                    <button type="button" onclick="setSkemaTambah('borongan')" id="btnTabBorongan"
                        class="flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 text-gray-600 hover:text-gray-900">
                        <span class="material-symbols-outlined text-base">inventory_2</span>
                        <span>2. Karyawan Borongan</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] bg-gray-200 text-gray-700 font-extrabold"><?= count($karyawanBorongan) ?></span>
                    </button>
                </div>
            </div>

            <!-- ============================================== -->
            <!-- PANEL 1: KARYAWAN HARIAN                       -->
            <!-- ============================================== -->
            <div id="panel_tambah_harian" class="space-y-4">
                <input type="hidden" name="tipe_jam_kerja" value="full_day">

                <!-- Daftar Karyawan Harian (Checkbox List) -->
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <div class="flex items-center gap-2">
                            <label class="text-xs font-bold text-gray-700 uppercase tracking-wider">
                                Daftar Karyawan Harian
                            </label>
                            <span id="badge_count_harian_checked" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-700">0 dipilih</span>
                        </div>
                        <button type="button" onclick="toggleSelectAllHarian()" id="btnSelectAllHarian"
                            class="text-xs font-bold text-blue-600 hover:text-blue-800 hover:underline">
                            Pilih Semua
                        </button>
                    </div>

                    <?php if (empty($karyawanHarian)): ?>
                        <div class="p-4 bg-gray-50 border border-gray-200 rounded-xl text-center text-xs text-gray-500">
                            Belum ada karyawan dengan status basic Harian di master data.
                        </div>
                    <?php else: ?>
                        <div class="space-y-2 max-h-64 overflow-y-auto pr-1">
                            <?php foreach ($karyawanHarian as $kh):
                                $isAssigned = in_array((int)$kh['id'], $assignedIds);
                                $gajiHarian = (float)$kh['gaji'];
                            ?>
                                <label class="flex items-center justify-between p-3 rounded-xl border <?= $isAssigned ? 'border-gray-200 bg-gray-50 opacity-60 cursor-not-allowed' : 'border-gray-200 bg-white hover:border-blue-300 hover:bg-blue-50/20 cursor-pointer' ?> transition shadow-2xs">
                                    <div class="flex items-center gap-3">
                                        <input type="checkbox" name="id_karyawan[]" value="<?= $kh['id'] ?>"
                                            data-gaji="<?= $gajiHarian ?>"
                                            <?= $isAssigned ? 'disabled' : '' ?>
                                            onchange="updateLiveCalculationsHarian()"
                                            class="chk-karyawan-harian w-4 h-4 text-blue-600 rounded border-gray-300 focus:ring-blue-500">
                                        <div>
                                            <div class="font-bold text-xs text-gray-900 flex items-center gap-1.5 flex-wrap">
                                                <span><?= htmlspecialchars($kh['nama']) ?></span>
                                                <?php if (!empty($kh['nama_divisi'])): ?>
                                                    <span class="text-[10px] font-normal text-gray-500 px-1.5 py-0.2 rounded bg-gray-100">
                                                        <?= htmlspecialchars($kh['nama_divisi']) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php if ($isAssigned): ?>
                                                    <span class="text-[10px] font-bold text-emerald-700 px-1.5 py-0.2 rounded bg-emerald-100">
                                                        ✓ Sudah Ada Hari Ini
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-[11px] text-gray-500 mt-0.5">
                                                Gaji Pokok: <strong class="text-gray-800">Rp <?= number_format($gajiHarian, 0, ',', '.') ?></strong> /hari
                                                <span class="text-gray-400 font-mono">(Rp <?= number_format(round($gajiHarian / 8), 0, ',', '.') ?>/jam)</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-xs font-extrabold text-blue-700 preview-upah-harian" data-gaji="<?= $gajiHarian ?>">
                                            Rp <?= number_format($gajiHarian, 0, ',', '.') ?>
                                        </span>
                                        <span class="block text-[10px] text-gray-400 preview-label-harian">/hari</span>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============================================== -->
            <!-- PANEL 2: KARYAWAN BORONGAN                     -->
            <!-- ============================================== -->
            <div id="panel_tambah_borongan" class="hidden space-y-4">
                <!-- Setting Pekerjaan Borongan -->
                <div class="p-3.5 bg-purple-50/70 border border-purple-200 rounded-2xl space-y-3">
                    <div class="flex items-center justify-between">
                        <label class="block text-xs font-bold text-purple-950 uppercase tracking-wider">
                            Pekerjaan & Tarif Borongan
                        </label>
                        <span class="text-[10px] font-semibold text-purple-700 bg-purple-100 px-2 py-0.5 rounded-full">Tarif Otomatis</span>
                    </div>

                    <!-- Dropdown Biaya Borongan -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-[11px] font-bold text-gray-700">
                                Jenis Pekerjaan Borongan <span class="text-red-500">*</span>
                            </label>
                            <span id="add_display_tarif_borongan" class="text-[11px] font-extrabold text-purple-700 bg-purple-100/90 px-2.5 py-0.5 rounded-lg border border-purple-200">
                                Rp 0 / kg
                            </span>
                        </div>
                        <select name="id_packing_fee" id="add_id_packing_fee_batch" onchange="handlePilihPackingFeeBatch(this)"
                            class="w-full px-3.5 py-2.5 border border-purple-300 rounded-xl text-xs font-semibold bg-white text-gray-900 focus:ring-2 focus:ring-purple-500 focus:outline-none">
                            <option value="0" data-tarif="0">-- Pilih Pekerjaan Borongan --</option>
                            <?php foreach ($packingFeeList as $pf): ?>
                                <option value="<?= $pf['id'] ?>" data-tarif="<?= (float)$pf['biaya_per_kg'] ?>" data-nama="<?= htmlspecialchars($pf['nama_biaya']) ?>">
                                    <?= htmlspecialchars($pf['nama_biaya']) ?> — Rp <?= number_format($pf['biaya_per_kg'], 0, ',', '.') ?> /kg
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="jenis_borongan" id="add_jenis_borongan_batch" value="">
                        <input type="hidden" name="tarif_borongan" id="add_tarif_borongan_batch" value="0">
                    </div>

                    <!-- Hasil Kerja (Kg) -->
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block text-[11px] font-bold text-gray-700">
                                Hasil Kerja (<?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>)
                            </label>
                            <span class="text-[10px] font-semibold text-purple-700 bg-purple-100/80 px-2 py-0.5 rounded-md border border-purple-200">
                                Opsional / Bisa diisi saat selesai kerja
                            </span>
                        </div>
                        <div class="relative">
                            <input type="text" name="hasil_kerja_kg" id="add_hasil_kerja_kg_batch" value="" placeholder="0 (Bisa dikosongkan)" oninput="updateLiveCalculationsBorongan()"
                                class="format-number w-full px-3.5 py-2.5 pr-14 border border-purple-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-purple-500 focus:outline-none">
                            <span class="absolute right-3.5 top-2.5 text-xs font-bold text-gray-400"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>
                        </div>
                        <p class="text-[10px] text-purple-700 mt-1">
                            Dapat dikosongkan terlebih dahulu jika pekerjaan baru dimulai, lalu diinput kemudian saat pekerjaan selesai melalui menu <strong>Edit Penugasan</strong>.
                        </p>
                    </div>
                </div>

                <!-- Daftar Karyawan Borongan (Checkbox List) -->
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <div class="flex items-center gap-2">
                            <label class="text-xs font-bold text-gray-700 uppercase tracking-wider">
                                Daftar Karyawan Borongan
                            </label>
                            <span id="badge_count_borongan_checked" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 text-purple-700">0 dipilih</span>
                        </div>
                        <button type="button" onclick="toggleSelectAllBorongan()" id="btnSelectAllBorongan"
                            class="text-xs font-bold text-purple-600 hover:text-purple-800 hover:underline">
                            Pilih Semua
                        </button>
                    </div>

                    <?php if (empty($karyawanBorongan)): ?>
                        <div class="p-4 bg-gray-50 border border-gray-200 rounded-xl text-center text-xs text-gray-500">
                            Belum ada karyawan dengan status basic Borongan di master data.
                        </div>
                    <?php else: ?>
                        <div class="space-y-2 max-h-64 overflow-y-auto pr-1">
                            <?php foreach ($karyawanBorongan as $kb):
                                $isAssigned = in_array((int)$kb['id'], $assignedIds);
                            ?>
                                <label class="flex items-center justify-between p-3 rounded-xl border <?= $isAssigned ? 'border-gray-200 bg-gray-50 opacity-60 cursor-not-allowed' : 'border-gray-200 bg-white hover:border-purple-300 hover:bg-purple-50/20 cursor-pointer' ?> transition shadow-2xs">
                                    <div class="flex items-center gap-3">
                                        <input type="checkbox" name="id_karyawan[]" value="<?= $kb['id'] ?>"
                                            <?= $isAssigned ? 'disabled' : '' ?>
                                            onchange="updateLiveCalculationsBorongan()"
                                            class="chk-karyawan-borongan w-4 h-4 text-purple-600 rounded border-gray-300 focus:ring-purple-500">
                                        <div>
                                            <div class="font-bold text-xs text-gray-900 flex items-center gap-1.5 flex-wrap">
                                                <span><?= htmlspecialchars($kb['nama']) ?></span>
                                                <?php if (!empty($kb['nama_divisi'])): ?>
                                                    <span class="text-[10px] font-normal text-gray-500 px-1.5 py-0.2 rounded bg-gray-100">
                                                        <?= htmlspecialchars($kb['nama_divisi']) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php if ($isAssigned): ?>
                                                    <span class="text-[10px] font-bold text-emerald-700 px-1.5 py-0.2 rounded bg-emerald-100">
                                                        ✓ Sudah Ada Hari Ini
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="text-[11px] text-gray-500 mt-0.5">
                                                Basic: <span class="font-semibold text-purple-700 uppercase">Borongan</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-xs font-extrabold text-purple-700 preview-upah-borongan">
                                            Rp 0
                                        </span>
                                        <span class="block text-[10px] text-gray-400">per orang</span>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Footer Buttons -->
            <div class="flex items-center justify-end gap-3 pt-3 border-t border-gray-100">
                <button type="button" onclick="closeModalTambahKaryawan()"
                    class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit" id="btnSubmitTambahBatch"
                    class="inline-flex items-center gap-1.5 px-6 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-sm transition">
                    <span class="material-symbols-outlined text-base">check_circle</span>
                    <span id="btnSubmitTambahText">Simpan Penugasan (0 Karyawan)</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL EDIT PENUGASAN KARYAWAN (2 KOLOM + UBAH BAGIAN)       -->
<!-- ========================================================== -->
<div id="modalEditKaryawan" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-4xl max-h-[92vh] flex flex-col overflow-hidden border border-gray-100 my-auto">
        <!-- Modal Header -->
        <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gradient-to-r from-blue-50 to-indigo-50/40 shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-blue-600 text-white flex items-center justify-center shadow-sm">
                    <span class="material-symbols-outlined text-xl">edit</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-gray-900">Edit Penugasan Karyawan</h3>
                    <p class="text-xs text-blue-700 font-semibold" id="edit_karyawan_nama_title">-</p>
                </div>
            </div>
            <button type="button" onclick="closeModalEditKaryawan()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1.5 hover:bg-white/80 transition">
                <span class="material-symbols-outlined text-xl">close</span>
            </button>
        </div>

        <form method="POST" action="proses-batch.php" class="flex flex-col flex-1 overflow-hidden">
            <input type="hidden" name="action" value="edit_karyawan_harian">
            <input type="hidden" name="id_pk" id="edit_id_pk" value="">
            <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">

            <!-- Modal Body 2 Kolom -->
            <div class="p-5 sm:p-6 overflow-y-auto space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5 items-start">

                    <!-- ======================================= -->
                    <!-- KOLOM KIRI: BAGIAN/DIVISI & SKEMA GAJI  -->
                    <!-- ======================================= -->
                    <div class="space-y-4">
                        <!-- UBAH BAGIAN / DIVISI KERJA DARI TAHAP PROSES -->
                        <div class="p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-xl space-y-1.5">
                            <label class="block text-xs font-bold text-indigo-950 uppercase tracking-wider flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-base text-indigo-600">work</span>
                                Bagian / Divisi Karyawan (Hari Ini)
                            </label>
                            <select name="id_divisi" id="edit_id_divisi" onchange="syncNamaDivisi('edit')"
                                class="w-full px-3.5 py-2.5 border border-indigo-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                                <option value="0" data-nama="">-- Tanpa Bagian Khusus / Ikuti Master --</option>
                                <?php foreach ($tahapList as $tp): ?>
                                    <option value="<?= $tp['id'] ?>" data-nama="<?= htmlspecialchars($tp['nama_proses']) ?>">
                                        Tahap <?= htmlspecialchars($tp['nama_proses']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="nama_divisi" id="edit_nama_divisi" value="">
                            <input type="hidden" name="id_proses_master" id="edit_id_proses_master" value="0">
                            <input type="hidden" name="nama_tahap" id="edit_nama_tahap" value="">
                            <p class="text-[10px] text-indigo-700">
                                Anda dapat memindahkan atau mengubah bagian/tahap kerja karyawan untuk tanggal ini.
                            </p>
                        </div>

                        <!-- Tipe Skema Gaji Utama -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">Skema Upah Utama</label>
                            <div class="grid grid-cols-2 gap-2.5">
                                <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 cursor-pointer bg-white transition hover:border-blue-300" id="label_edit_tipe_harian">
                                    <input type="radio" name="tipe_gaji" id="edit_tipe_harian" value="harian" onchange="toggleTipeGaji('harian', 'edit')" class="text-blue-600">
                                    <div>
                                        <span class="block text-xs font-bold text-gray-900">Harian</span>
                                        <span class="block text-[10px] text-gray-400">Prorata jam pokok</span>
                                    </div>
                                </label>
                                <label class="flex items-center gap-2 p-2.5 rounded-xl border border-gray-200 cursor-pointer bg-white transition hover:border-purple-300" id="label_edit_tipe_borongan">
                                    <input type="radio" name="tipe_gaji" id="edit_tipe_borongan" value="borongan" onchange="toggleTipeGaji('borongan', 'edit')" class="text-purple-600">
                                    <div>
                                        <span class="block text-xs font-bold text-gray-900">Borongan Penuh</span>
                                        <span class="block text-[10px] text-gray-400">Output murni (Rp/Kg)</span>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <!-- SECTION HARIAN EDIT -->
                        <div id="edit_section_harian" class="p-4 bg-blue-50/60 border border-blue-200 rounded-xl space-y-3">
                            <div class="flex items-center justify-between pb-1.5 border-b border-blue-200/60">
                                <span class="text-xs font-bold text-blue-900 flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-base text-blue-600">schedule</span>
                                    Upah Harian & Jam Kerja
                                </span>
                                <span id="badge_edit_harian_calc" class="text-xs font-extrabold text-blue-700">Rp 0</span>
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-gray-700 mb-1">Gaji Pokok Per Hari (Rp)</label>
                                <input type="text" name="gaji_pokok_harian" id="edit_gaji_pokok_harian" value="0" oninput="calculateWage('edit')"
                                    class="format-number w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-blue-500 focus:outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-gray-700 mb-1">Jam Kerja Pokok</label>
                                <div class="grid grid-cols-2 gap-2 mb-2">
                                    <label class="flex items-center gap-2 p-2 rounded-lg border border-blue-200 bg-white cursor-pointer text-xs font-semibold">
                                        <input type="radio" name="tipe_jam_kerja" id="edit_tjk_full" value="full_day" onchange="toggleJamKerja('full_day', 'edit')" class="text-blue-600">
                                        <span>Full (8 Jam)</span>
                                    </label>
                                    <label class="flex items-center gap-2 p-2 rounded-lg border border-blue-200 bg-white cursor-pointer text-xs font-semibold">
                                        <input type="radio" name="tipe_jam_kerja" id="edit_tjk_per_jam" value="per_jam" onchange="toggleJamKerja('per_jam', 'edit')" class="text-blue-600">
                                        <span>Input Jam</span>
                                    </label>
                                </div>
                                <div id="edit_box_per_jam" class="hidden">
                                    <div class="relative">
                                        <input type="number" step="0.5" min="0" max="24" name="jam_kerja" id="edit_input_jam_kerja" value="8" oninput="calculateWage('edit')"
                                            class="w-full px-3.5 py-2 pr-14 border border-blue-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-blue-500 focus:outline-none">
                                        <span class="absolute right-3.5 top-2 text-xs font-bold text-gray-400">Jam</span>
                                    </div>
                                    <p class="text-[10px] text-gray-400 mt-1">Misal: selesai jam 12:00 = 4.5 jam kerja</p>
                                </div>
                            </div>
                        </div>

                        <!-- CHECKBOX & SECTION BORONGAN TEMPORER / SWITCH -->
                        <div id="wrapper_edit_borongan_checkbox" class="p-4 rounded-xl border border-purple-200 bg-purple-50/50 space-y-3">
                            <div id="wrapper_edit_borongan_chk_label" class="flex items-center justify-between">
                                <label class="flex items-center gap-2.5 cursor-pointer select-none">
                                    <input type="checkbox" name="is_borongan" id="edit_is_borongan" value="1" onchange="togglePekerjaanBoronganCheckbox()"
                                        class="w-4 h-4 text-purple-600 rounded border-gray-300 focus:ring-purple-500">
                                    <div>
                                        <span class="block text-xs font-bold text-purple-950">Pekerjaan Borongan</span>
                                        <span class="block text-[10px] text-purple-700">Centang jika karyawan juga mengerjakan borongan</span>
                                    </div>
                                </label>
                                <span id="badge_edit_borongan_calc" class="text-xs font-extrabold text-purple-700">Rp 0</span>
                            </div>

                            <!-- Input Dropdown Jenis Borongan & Hasil Borongan (Multi-Item) -->
                            <div id="box_input_borongan_edit" class="hidden pt-3 border-t border-purple-200/80 space-y-3">
                                <div class="flex items-center justify-between">
                                    <label class="block text-xs font-bold text-purple-950 uppercase tracking-wider">
                                        Rincian Jenis Pekerjaan Borongan
                                    </label>
                                    <span class="text-[10px] font-semibold text-purple-700 bg-purple-100 px-2 py-0.5 rounded-full">
                                        Multi-Jenis Borongan
                                    </span>
                                </div>

                                <!-- Container dinamis untuk setiap baris jenis borongan -->
                                <div id="edit_borongan_items_container" class="space-y-3">
                                    <!-- Diisi via JavaScript render/tambahBarisBoronganEdit -->
                                </div>

                                <!-- Tombol Tambah Jenis Borongan Berbeda -->
                                <button type="button" onclick="tambahBarisBoronganEdit()"
                                    class="w-full py-2.5 px-3 rounded-xl border-2 border-dashed border-purple-300 hover:border-purple-500 bg-white hover:bg-purple-50 text-purple-800 text-xs font-bold transition flex items-center justify-center gap-1.5 shadow-2xs">
                                    <span class="material-symbols-outlined text-base text-purple-600">add_circle</span>
                                    <span>+ Tambah Jenis Borongan Berbeda</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- ======================================= -->
                    <!-- KOLOM KANAN: LEMBURAN, CATATAN, KALKULASI -->
                    <!-- ======================================= -->
                    <div class="space-y-4">
                        <!-- SECTION LEMBURAN -->
                        <div id="edit_section_lembur" class="p-4 rounded-xl border border-amber-200 bg-amber-50/50 space-y-3">
                            <div class="flex items-center justify-between pb-1.5 border-b border-amber-200/60">
                                <span class="text-xs font-bold text-amber-950 flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-base text-amber-600">more_time</span>
                                    Lemburan Karyawan
                                </span>
                                <span id="badge_edit_lembur_calc" class="text-xs font-extrabold text-amber-800">Rp 0</span>
                            </div>
                            <div class="space-y-2">
                                <div class="flex items-center justify-between mb-1">
                                    <label class="block text-[11px] font-bold text-gray-700">
                                        Lembur (Jam)
                                        <span class="text-[10px] text-gray-400 font-normal block sm:inline">(kosongkan jika tidak lembur)</span>
                                    </label>
                                    <span class="text-[11px] text-amber-800 font-bold bg-amber-100/80 px-2.5 py-0.5 rounded-lg border border-amber-200 shrink-0">
                                        Tarif: <span id="edit_display_tarif_lembur">Rp <?= number_format($masterTarifLemburGlobal, 0, ',', '.') ?></span> / jam
                                    </span>
                                </div>
                                <div class="relative">
                                    <input type="number" step="0.5" min="0" max="24" name="jam_lembur" id="edit_jam_lembur" value="" placeholder="0" oninput="calculateWage('edit')"
                                        class="w-full px-3.5 py-2.5 pr-14 border border-amber-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                    <span class="absolute right-3.5 top-2.5 text-xs font-bold text-gray-400">Jam</span>
                                </div>
                                <input type="hidden" name="tarif_lembur" id="edit_tarif_lembur" value="<?= $masterTarifLemburGlobal ?>">
                                <p class="text-[10px] text-gray-500 italic">
                                    Tarif lembur otomatis mengikuti tarif masing-masing karyawan yang diatur di menu Data Karyawan.
                                </p>
                            </div>
                        </div>

                        <!-- Catatan -->
                        <div>
                            <label class="block text-[11px] font-bold text-gray-700 mb-1">Catatan Tambahan (Opsional)</label>
                            <input type="text" name="catatan" id="edit_catatan" placeholder="Contoh: Switch packing jam 12:00, lembur bongkar..."
                                class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-blue-500 focus:outline-none">
                        </div>

                        <!-- Live Kalkulasi Display Box Edit -->
                        <div class="p-4 rounded-xl bg-gradient-to-br from-emerald-50 to-teal-50/40 border border-emerald-200 space-y-3">
                            <div class="flex items-center justify-between pb-2 border-b border-emerald-200">
                                <div>
                                    <span class="text-[10px] text-emerald-700 uppercase font-bold tracking-wider block">Total Upah Diterima</span>
                                    <span class="text-[11px] text-gray-500 font-medium">Harian + Borongan + Lembur</span>
                                </div>
                                <span id="edit_wage_result" class="text-xl font-black text-emerald-800">Rp 0</span>
                            </div>
                            <div class="grid grid-cols-3 gap-2 text-center text-xs">
                                <div class="p-2 rounded-lg bg-white shadow-xs border border-emerald-100">
                                    <span class="block text-[10px] text-gray-500 font-semibold mb-0.5">Upah Harian</span>
                                    <span id="calc_edit_harian_val" class="font-bold text-blue-700 text-xs">Rp 0</span>
                                </div>
                                <div class="p-2 rounded-lg bg-white shadow-xs border border-emerald-100">
                                    <span class="block text-[10px] text-gray-500 font-semibold mb-0.5">Upah Borongan</span>
                                    <span id="calc_edit_borongan_val" class="font-bold text-purple-700 text-xs">Rp 0</span>
                                </div>
                                <div class="p-2 rounded-lg bg-white shadow-xs border border-emerald-100">
                                    <span class="block text-[10px] text-gray-500 font-semibold mb-0.5">Upah Lembur</span>
                                    <span id="calc_edit_lembur_val" class="font-bold text-amber-700 text-xs">Rp 0</span>
                                </div>
                            </div>
                            <div class="text-[11px] text-gray-600 font-mono pt-1 leading-relaxed border-t border-emerald-100" id="edit_wage_formula">-</div>
                        </div>
                    </div>

                </div>
            </div>

            <!-- Modal Footer -->
            <div class="px-6 py-3.5 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-3 shrink-0">
                <button type="button" onclick="closeModalEditKaryawan()"
                    class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-700 font-semibold text-xs hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-6 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs shadow-sm transition">
                    <span class="material-symbols-outlined text-base">save</span>
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================== -->
<!-- MODAL CATAT / EDIT HASIL PRODUKSI FINAL                     -->
<!-- ========================================================== -->
<div id="modalHasilFinal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden border border-gray-100 my-8">
        <div class="p-5 border-b border-gray-100 flex justify-between items-center bg-emerald-50/80">
            <div class="flex items-center gap-2.5">
                <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-800 flex items-center justify-center">
                    <span class="material-symbols-outlined text-xl">inventory_2</span>
                </div>
                <div>
                    <h3 class="text-base font-bold text-emerald-950" id="modalHasilFinalTitle">+ Catat Hasil Produksi Final</h3>
                    <p class="text-xs text-emerald-700">Tanggal: <?= $tglFormatted ?></p>
                </div>
            </div>
            <button type="button" onclick="closeModalHasilFinal()" class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-emerald-100/50">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="proses-batch.php" method="POST" class="p-6 space-y-4">
            <input type="hidden" name="action" value="simpan_hasil_final">
            <input type="hidden" name="id_final" id="hf_id_final" value="0">
            <input type="hidden" name="id_pembelian" value="<?= $id_pembelian ?>">
            <input type="hidden" name="id_penampungan" value="<?= $id_penampungan_group ?>">
            <input type="hidden" name="kode_produksi" value="<?= htmlspecialchars($kode_produksi_batch) ?>">
            <input type="hidden" name="tanggal" value="<?= htmlspecialchars($tanggal) ?>">
            <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">

            <div class="p-3 bg-emerald-50/50 border border-emerald-200 rounded-xl text-xs text-emerald-900 leading-relaxed">
                Catat total kuantitas produk akhir yang berhasil diproduksi (misal briket siap jual/kemas) pada hari ini.
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Nama / Jenis Produk Akhir <span class="text-red-500">*</span>
                </label>
                <input type="text" name="nama_produk" id="hf_nama_produk" value="Briket" required placeholder="Contoh: Briket, Briket Hexagonal, Briket Shisha"
                    class="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Hasil Produksi Final (<span class="text-emerald-700 font-bold"><?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?></span>) <span class="text-red-500">*</span>
                </label>
                <div class="relative">
                    <input type="number" step="0.01" min="0.01" name="jumlah_kg" id="hf_jumlah_kg" required placeholder="0.00"
                        class="w-full pl-3.5 pr-14 py-2.5 border border-gray-300 rounded-xl text-base font-extrabold text-emerald-700 focus:ring-2 focus:ring-emerald-500 focus:outline-none transition">
                    <div class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none text-xs font-bold text-gray-500">
                        <?= htmlspecialchars($groupInfo['satuan'] ?? 'Kg') ?>
                    </div>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    Catatan / Keterangan <span class="text-gray-400 font-normal lowercase">(opsional)</span>
                </label>
                <textarea name="catatan" id="hf_catatan" rows="2" placeholder="Contoh: 50 karton @ 25kg, Grade A ekspor..."
                    class="w-full px-3.5 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-emerald-500 focus:outline-none transition"></textarea>
            </div>

            <div class="pt-3 border-t border-gray-100 flex items-center justify-end gap-2.5">
                <button type="button" onclick="closeModalHasilFinal()" class="px-4 py-2 border border-gray-300 text-gray-700 font-semibold rounded-xl text-xs hover:bg-gray-50 transition">
                    Batal
                </button>
                <button type="submit" id="btnSubmitHasilFinal" class="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-xl text-xs transition shadow-2xs inline-flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">save</span>
                    Simpan Hasil Final
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    const karyawanAssignedByPd = <?= json_encode($karyawanAssignedByPd ?? []) ?>;

    function toggleSelectAllKaryawanTahap(prefix) {
        const checkboxes = document.querySelectorAll(`.chk-karyawan-tahap-${prefix}`);
        if (checkboxes.length === 0) return;
        const allChecked = Array.from(checkboxes).every(cb => cb.checked);
        checkboxes.forEach(cb => cb.checked = !allChecked);
    }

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

    const MASTER_PACKING_FEES = <?= json_encode($packingFeeList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const SATUAN_PRODUKSI = <?= json_encode($groupInfo['satuan'] ?? 'Kg') ?>;

    function escapeHtml(text) {
        if (!text) return '';
        return String(text)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    const currentIdBahan = <?= (int)($groupInfo['id_bahan'] ?? 1) ?>;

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

    function toggleJenisPekerjaanEdit(val) {
        const box = document.getElementById('box_pilihan_borongan_edit');
        const selPf = document.getElementById('edit_id_packing_fee');
        const lblHarian = document.getElementById('label_edit_radio_harian');
        const lblBorongan = document.getElementById('label_edit_radio_borongan');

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
        } else {
            loadResepTahap(sel.value);
            checkTahapBahanTambahanStok();
        }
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

                        <button type="button" onclick="startEditTahap(${t.id})" class="p-1.5 text-gray-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg cursor-pointer" title="Ubah Nama">
                            <span class="material-symbols-outlined text-base">edit</span>
                        </button>
                        <button type="button" onclick="deleteTahap(${t.id}, '${escapeHtml(t.nama_proses)}')" class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg cursor-pointer" title="Hapus Tahap">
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
                            class="px-3 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-lg text-xs font-bold transition cursor-pointer">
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
    // Modal Edit Aktivitas Produksi Handlers
    // ----------------------------------------------------
    function openEditAktivitasModal(act) {
        document.getElementById('edit_id_detail').value = act.id;
        document.getElementById('edit_nama_tahap').value = act.nama_tahap;
        document.getElementById('edit_catatan').value = act.catatan || '';

        const jp = act.jenis_pekerjaan || 'harian';
        if (jp === 'borongan') {
            document.getElementById('edit_jp_borongan').checked = true;
            toggleJenisPekerjaanEdit('borongan');
            document.getElementById('edit_id_packing_fee').value = act.id_packing_fee || '';
        } else {
            document.getElementById('edit_jp_harian').checked = true;
            toggleJenisPekerjaanEdit('harian');
            document.getElementById('edit_id_packing_fee').value = '';
        }

        const bMasuk = parseFloat(act.berat_masuk || 0);
        document.getElementById('edit_berat_masuk').value = bMasuk > 0 ? formatNumber(Math.round(bMasuk)) : '';

        // Populate multi-output ke container_output_edit
        const cEdit = document.getElementById('container_output_edit');
        if (cEdit) {
            cEdit.innerHTML = '';
            if (act.output_items && act.output_items.length > 0) {
                act.output_items.forEach(it => {
                    tambahBarisOutput('edit', it);
                });
            } else if (parseFloat(act.berat_keluar || 0) > 0) {
                tambahBarisOutput('edit', {
                    berat_keluar: act.berat_keluar,
                    tipe_tujuan: (parseInt(act.id_hasil_produksi || 0) > 0 ? 'produk' : (parseInt(act.id_wadah_tujuan || 0) > 0 ? 'wadah' : 'none')),
                    id_hasil_produksi: act.id_hasil_produksi,
                    id_wadah_tujuan: act.id_wadah_tujuan,
                    keterangan: ''
                });
            } else {
                tambahBarisOutput('edit');
            }
        }

        // Pre-check karyawan yang ditugaskan ke aktivitas ini
        const assignedIds = (karyawanAssignedByPd && karyawanAssignedByPd[act.id]) ? karyawanAssignedByPd[act.id] : [];
        const editWorkerCheckboxes = document.querySelectorAll('.chk-karyawan-tahap-edit');
        editWorkerCheckboxes.forEach(cb => {
            cb.checked = assignedIds.includes(parseInt(cb.value));
        });

        document.getElementById('modalEditAktivitas').classList.remove('hidden');
        checkEditTahapBahanTambahanStok();
        updateEditLiveSusut();
    }

    function closeEditAktivitasModal() {
        document.getElementById('modalEditAktivitas').classList.add('hidden');
    }

    // ----------------------------------------------------
    // Validasi Realtime Bahan Tambahan pada Modal Edit
    // ----------------------------------------------------
    function checkEditTahapBahanTambahanStok() {
        const notifEl = document.getElementById('edit_notif_bahan_tambahan');
        if (!notifEl) return;

        const selTahap = document.getElementById('edit_nama_tahap');
        const tahap = selTahap ? selTahap.value.trim() : '';

        if (!tahap) {
            notifEl.classList.add('hidden');
            notifEl.innerHTML = '';
            return;
        }

        const resepData = (typeof MAP_TAHAP_RESEP !== 'undefined' && MAP_TAHAP_RESEP) ? MAP_TAHAP_RESEP[tahap] : null;
        let basisUtama = 1000;
        let items = [];

        if (resepData) {
            if (Array.isArray(resepData)) {
                items = resepData;
            } else if (typeof resepData === 'object') {
                basisUtama = parseFloat(resepData.basis_utama) || 1000;
                items = Array.isArray(resepData.items) ? resepData.items : [];
            }
        }

        if (!items || items.length === 0) {
            notifEl.classList.add('hidden');
            notifEl.innerHTML = '';
            return;
        }

        const inputBm = document.getElementById('edit_berat_masuk');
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
            const itBasis = parseFloat(it.basis_utama) || basisUtama;

            let qtyDibutuhkan = 0;
            let rumusText = '';
            if (tipe === 'persen') {
                rumusText = `${nilai}%`;
                if (beratMasuk > 0) {
                    qtyDibutuhkan = (nilai / 100.0) * beratMasuk;
                }
            } else {
                rumusText = `${nilai.toLocaleString('id-ID')} ${satuan} / ${itBasis.toLocaleString('id-ID')} Kg`;
                if (beratMasuk > 0) {
                    qtyDibutuhkan = (beratMasuk / itBasis) * nilai;
                } else {
                    qtyDibutuhkan = nilai;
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
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-amber-600 text-white font-extrabold text-[10px]">Mendekati Min.</span>`;
                itemBg = 'bg-amber-50/90 border-amber-200 text-amber-900';
            } else {
                statusBadge = `<span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-extrabold text-[10px] flex items-center gap-0.5">Stok Cukup <span class="material-symbols-outlined text-xs">check</span></span>`;
                itemBg = 'bg-white border-emerald-100 text-gray-800';
            }

            itemsHtml += `
                <div class="flex items-center justify-between p-2 rounded-lg border text-xs ${itemBg}">
                    <div class="flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full ${isKurang ? 'bg-red-500' : 'bg-emerald-500'}"></span>
                        <span class="font-bold">${escapeHtml(namaBahan)}</span>
                        <span class="text-[10px] text-gray-500">(${rumusText})</span>
                    </div>
                    <div class="flex items-center gap-2 text-right">
                        <span class="text-[11px]">Butuh: <strong>${fmtButuh} ${satuan}</strong></span>
                        <span class="text-gray-300">•</span>
                        <span class="text-[11px] text-gray-500">Stok: <strong>${fmtStok} ${satuan}</strong></span>
                        ${statusBadge}
                    </div>
                </div>
            `;
        });

        const headerTitle = hasDeficient ?
            `<div class="flex items-center justify-between pb-1 text-xs font-bold text-red-900">
                   <span class="flex items-center gap-1.5"><span class="material-symbols-outlined text-red-600 text-base">warning</span> Standar Bahan Tambahan (${escapeHtml(tahap)})</span>
                   <span class="text-[10px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full">${totalDeficientCount} Kurang</span>
               </div>` :
            `<div class="flex items-center justify-between pb-1 text-xs font-bold text-emerald-950">
                   <span class="flex items-center gap-1.5"><span class="material-symbols-outlined text-emerald-600 text-base">check_circle</span> Standar Bahan Tambahan Otomatis (${escapeHtml(tahap)})</span>
                   <span class="text-[10px] font-bold text-emerald-700 bg-emerald-100 px-2 py-0.5 rounded-full">Stok Aman ✅</span>
               </div>`;

        notifEl.className = `p-3 rounded-xl border text-xs space-y-2 mt-2 ${hasDeficient ? 'bg-red-50/80 border-red-200' : 'bg-emerald-50/70 border-emerald-200'}`;
        notifEl.innerHTML = `
            ${headerTitle}
            <div class="space-y-1.5">
                ${itemsHtml}
            </div>
            <p class="text-[10px] ${hasDeficient ? 'text-red-700' : 'text-emerald-700'} italic">💡 Pemakaian bahan tambahan akan otomatis dihitung ulang & disinkronkan ke stok gudang sesuai Berat Masuk baru.</p>
        `;
        notifEl.classList.remove('hidden');
    }

    // ----------------------------------------------------
    // Modal Riwayat Mutasi Wadah Handlers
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

    function toggleSumberBahanEdit(val) {
        const box = document.getElementById('box_wadah_asal_edit');
        if (val === 'wadah') {
            box.classList.remove('hidden');
        } else {
            box.classList.add('hidden');
            document.getElementById('edit_id_wadah_asal').value = '0';
        }
    }

    function confirmHapusAktivitas(idDetail, namaTahap, tgl) {
        if (confirm(`Apakah Anda yakin ingin menghapus catatan aktivitas tahap "${namaTahap}" pada tanggal ${tgl}?\n\nPerhatian: Stok wadah yang pernah dipotong atau ditambah oleh aktivitas ini akan otomatis dikembalikan!`)) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'proses-batch.php';
            form.innerHTML = `
                <input type="hidden" name="action" value="hapus_aktivitas">
                <input type="hidden" name="id_detail" value="${idDetail}">
                <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">
            `;
            document.body.appendChild(form);
            form.submit();
        }
    }

    // ----------------------------------------------------
    // Modal Hasil Produksi Final Handlers
    // ----------------------------------------------------
    function openModalHasilFinal() {
        document.getElementById('hf_id_final').value = '0';
        document.getElementById('hf_nama_produk').value = 'Briket';
        document.getElementById('hf_jumlah_kg').value = '';
        document.getElementById('hf_catatan').value = '';
        document.getElementById('modalHasilFinalTitle').innerText = '+ Catat Hasil Produksi Final';
        document.getElementById('btnSubmitHasilFinal').innerHTML = '<span class="material-symbols-outlined text-sm">save</span> Simpan Hasil Final';
        document.getElementById('modalHasilFinal').classList.remove('hidden');
        setTimeout(() => document.getElementById('hf_jumlah_kg').focus(), 100);
    }

    function openEditHasilFinalModal(item) {
        document.getElementById('hf_id_final').value = item.id;
        document.getElementById('hf_nama_produk').value = item.nama_produk || 'Briket';
        document.getElementById('hf_jumlah_kg').value = parseFloat(item.jumlah_kg || 0);
        document.getElementById('hf_catatan').value = item.catatan || '';
        document.getElementById('modalHasilFinalTitle').innerText = 'Edit Hasil Produksi Final';
        document.getElementById('btnSubmitHasilFinal').innerHTML = '<span class="material-symbols-outlined text-sm">check</span> Perbarui Hasil Final';
        document.getElementById('modalHasilFinal').classList.remove('hidden');
        setTimeout(() => document.getElementById('hf_jumlah_kg').focus(), 100);
    }

    function closeModalHasilFinal() {
        document.getElementById('modalHasilFinal').classList.add('hidden');
    }

    function confirmHapusHasilFinal(idFinal, namaProduk, jumlahKg) {
        if (confirm(`Apakah Anda yakin ingin menghapus catatan hasil produksi final "${namaProduk}" (${jumlahKg} Kg)?`)) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'proses-batch.php';
            form.innerHTML = `
                <input type="hidden" name="action" value="hapus_hasil_final">
                <input type="hidden" name="id_final" value="${idFinal}">
                <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">
            `;
            document.body.appendChild(form);
            form.submit();
        }
    }

    // ----------------------------------------------------
    // Modal Tambah Karyawan (Batch Multi-Select) Handlers
    // ----------------------------------------------------
    function syncNamaDivisi(mode) {
        const sel = document.getElementById(mode === 'add' ? 'add_id_divisi' : 'edit_id_divisi');
        const hiddenInput = document.getElementById(mode === 'add' ? 'add_nama_divisi' : 'edit_nama_divisi');
        const hiddenIdPm = document.getElementById(mode === 'add' ? 'add_id_proses_master' : 'edit_id_proses_master');
        const hiddenNamaTahap = document.getElementById(mode === 'add' ? 'add_nama_tahap' : 'edit_nama_tahap');
        if (sel) {
            const opt = sel.options[sel.selectedIndex];
            const val = (opt && opt.value !== '0') ? opt.value : '0';
            const nama = (opt && opt.value !== '0') ? (opt.dataset.nama || '') : '';
            if (hiddenInput) hiddenInput.value = nama;
            if (hiddenIdPm) hiddenIdPm.value = val;
            if (hiddenNamaTahap) hiddenNamaTahap.value = nama;
        }
    }

    function openModalTambahKaryawan() {
        setSkemaTambah('harian');
        const selDiv = document.getElementById('add_id_divisi');
        if (selDiv) selDiv.value = '0';
        const hiddenNamaDiv = document.getElementById('add_nama_divisi');
        if (hiddenNamaDiv) hiddenNamaDiv.value = '';
        const hiddenIdPm = document.getElementById('add_id_proses_master');
        if (hiddenIdPm) hiddenIdPm.value = '0';
        const hiddenNamaTahap = document.getElementById('add_nama_tahap');
        if (hiddenNamaTahap) hiddenNamaTahap.value = '';

        // Reset input borongan
        const selPf = document.getElementById('add_id_packing_fee_batch');
        if (selPf) selPf.value = '0';
        const displayTarif = document.getElementById('add_display_tarif_borongan');
        if (displayTarif) displayTarif.textContent = 'Rp 0 / kg';
        const tarifInput = document.getElementById('add_tarif_borongan_batch');
        if (tarifInput) tarifInput.value = '0';
        const jenisInput = document.getElementById('add_jenis_borongan_batch');
        if (jenisInput) jenisInput.value = '';
        const hasilInput = document.getElementById('add_hasil_kerja_kg_batch');
        if (hasilInput) hasilInput.value = '';

        document.getElementById('modalTambahKaryawan').classList.remove('hidden');
    }

    function closeModalTambahKaryawan() {
        document.getElementById('modalTambahKaryawan').classList.add('hidden');
    }

    function setSkemaTambah(skema) {
        document.getElementById('tambah_tipe_gaji').value = skema;
        const panelHarian = document.getElementById('panel_tambah_harian');
        const panelBorongan = document.getElementById('panel_tambah_borongan');
        const btnHarian = document.getElementById('btnTabHarian');
        const btnBorongan = document.getElementById('btnTabBorongan');

        if (skema === 'borongan') {
            panelHarian.classList.add('hidden');
            panelBorongan.classList.remove('hidden');

            btnBorongan.className = "flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 bg-white text-purple-700 shadow-sm border border-purple-200";
            btnHarian.className = "flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 text-gray-600 hover:text-gray-900";

            // Uncheck harian checkboxes so only borongan gets submitted
            document.querySelectorAll('.chk-karyawan-harian').forEach(chk => chk.checked = false);
            updateLiveCalculationsBorongan();
        } else {
            panelHarian.classList.remove('hidden');
            panelBorongan.classList.add('hidden');

            btnHarian.className = "flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 bg-white text-blue-700 shadow-sm border border-blue-200";
            btnBorongan.className = "flex-1 py-2.5 px-4 rounded-xl text-xs font-bold transition flex items-center justify-center gap-2 text-gray-600 hover:text-gray-900";

            // Uncheck borongan checkboxes so only harian gets submitted
            document.querySelectorAll('.chk-karyawan-borongan').forEach(chk => chk.checked = false);
            updateLiveCalculationsHarian();
        }
    }

    function toggleSelectAllHarian() {
        const checkboxes = Array.from(document.querySelectorAll('.chk-karyawan-harian:not([disabled])'));
        if (checkboxes.length === 0) return;
        const allChecked = checkboxes.every(c => c.checked);
        checkboxes.forEach(c => c.checked = !allChecked);
        const btn = document.getElementById('btnSelectAllHarian');
        if (btn) btn.textContent = allChecked ? 'Pilih Semua' : 'Batal Pilih Semua';
        updateLiveCalculationsHarian();
    }

    function toggleSelectAllBorongan() {
        const checkboxes = Array.from(document.querySelectorAll('.chk-karyawan-borongan:not([disabled])'));
        if (checkboxes.length === 0) return;
        const allChecked = checkboxes.every(c => c.checked);
        checkboxes.forEach(c => c.checked = !allChecked);
        const btn = document.getElementById('btnSelectAllBorongan');
        if (btn) btn.textContent = allChecked ? 'Pilih Semua' : 'Batal Pilih Semua';
        updateLiveCalculationsBorongan();
    }

    function updateLiveCalculationsHarian() {
        const checkedList = Array.from(document.querySelectorAll('.chk-karyawan-harian:checked'));
        const count = checkedList.length;

        const badge = document.getElementById('badge_count_harian_checked');
        if (badge) badge.textContent = count + ' dipilih';
        const btnText = document.getElementById('btnSubmitTambahText');
        if (btnText) btnText.textContent = 'Simpan Penugasan (' + count + ' Karyawan)';

        const btnSubmit = document.getElementById('btnSubmitTambahBatch');
        if (btnSubmit) btnSubmit.disabled = (count === 0);
    }

    function handlePilihPackingFeeBatch(sel) {
        const opt = sel.options[sel.selectedIndex];
        const tarifInput = document.getElementById('add_tarif_borongan_batch');
        const jenisInput = document.getElementById('add_jenis_borongan_batch');
        const displayTarif = document.getElementById('add_display_tarif_borongan');

        if (opt && sel.value !== '0') {
            const tarif = parseFloat(opt.dataset.tarif || 0);
            const nama = opt.dataset.nama || '';
            if (tarifInput) tarifInput.value = Math.round(tarif);
            if (jenisInput) jenisInput.value = nama;
            if (displayTarif) {
                displayTarif.textContent = 'Rp ' + formatNumber(Math.round(tarif)) + ' / kg';
            }
        } else {
            if (tarifInput) tarifInput.value = '0';
            if (jenisInput) jenisInput.value = '';
            if (displayTarif) {
                displayTarif.textContent = 'Rp 0 / kg';
            }
        }
        updateLiveCalculationsBorongan();
    }

    function updateLiveCalculationsBorongan() {
        const tarifVal = document.getElementById('add_tarif_borongan_batch') ? document.getElementById('add_tarif_borongan_batch').value : '0';
        const hasilVal = document.getElementById('add_hasil_kerja_kg_batch') ? document.getElementById('add_hasil_kerja_kg_batch').value : '0';
        const tarif = parseFloat(unformatNumber(tarifVal)) || 0;
        const hasilKg = parseFloat(unformatNumber(hasilVal)) || 0;
        const upahPerOrang = Math.round(tarif * hasilKg);

        document.querySelectorAll('.preview-upah-borongan').forEach(elem => {
            elem.textContent = 'Rp ' + formatNumber(upahPerOrang);
        });

        const checkedList = Array.from(document.querySelectorAll('.chk-karyawan-borongan:checked'));
        const count = checkedList.length;

        const badge = document.getElementById('badge_count_borongan_checked');
        if (badge) badge.textContent = count + ' dipilih';
        const btnText = document.getElementById('btnSubmitTambahText');
        if (btnText) btnText.textContent = 'Simpan Penugasan (' + count + ' Karyawan)';

        const btnSubmit = document.getElementById('btnSubmitTambahBatch');
        if (btnSubmit) btnSubmit.disabled = (count === 0 || tarif <= 0);
    }

    // ----------------------------------------------------
    // Modal Edit Penugasan Karyawan Handlers
    // ----------------------------------------------------
    function openModalEditKaryawan(item) {
        document.getElementById('edit_id_pk').value = item.id;
        document.getElementById('edit_karyawan_nama_title').textContent = item.nama_karyawan;
        document.getElementById('edit_catatan').value = item.catatan || '';

        // Bagian / Divisi (Dari Tahap Proses)
        const selDivisi = document.getElementById('edit_id_divisi');
        const hiddenNamaDiv = document.getElementById('edit_nama_divisi');
        if (selDivisi) {
            let found = false;
            let targetDiv = item.id_divisi;
            if (targetDiv && targetDiv !== '0' && parseInt(targetDiv) > 0) {
                selDivisi.value = targetDiv;
                if (selDivisi.selectedIndex > 0) found = true;
            }
            if (!found && item.nama_divisi) {
                const targetNama = (item.nama_divisi || '').toLowerCase().trim();
                for (let i = 0; i < selDivisi.options.length; i++) {
                    const optNama = (selDivisi.options[i].dataset.nama || selDivisi.options[i].text || '').toLowerCase().trim();
                    if (optNama && (optNama === targetNama || optNama.includes(targetNama) || targetNama.includes(optNama))) {
                        selDivisi.selectedIndex = i;
                        found = true;
                        break;
                    }
                }
            }
            if (!found) {
                selDivisi.value = '0';
            }
            if (hiddenNamaDiv) {
                const curOpt = selDivisi.options[selDivisi.selectedIndex];
                hiddenNamaDiv.value = curOpt ? (curOpt.dataset.nama || '') : '';
            }
            const hiddenEditIdPm = document.getElementById('edit_id_proses_master');
            const hiddenEditNamaTahap = document.getElementById('edit_nama_tahap');
            if (hiddenEditIdPm) {
                const curOpt = selDivisi.options[selDivisi.selectedIndex];
                hiddenEditIdPm.value = (curOpt && curOpt.value !== '0') ? curOpt.value : (item.id_proses_master || '0');
            }
            if (hiddenEditNamaTahap) {
                const curOpt = selDivisi.options[selDivisi.selectedIndex];
                hiddenEditNamaTahap.value = (curOpt && curOpt.value !== '0') ? (curOpt.dataset.nama || '') : (item.nama_tahap || '');
            }
        }

        // Tarif Lembur (Terpusat)
        let tarifLembur = parseFloat(item.tarif_lembur || 0);
        if (tarifLembur <= 0) {
            tarifLembur = parseFloat(item.biaya_lembur_master || <?= $masterTarifLemburGlobal ?>);
        }
        if (tarifLembur <= 0) tarifLembur = <?= $masterTarifLemburGlobal ?>;

        document.getElementById('edit_tarif_lembur').value = tarifLembur;
        const elDisplayLembur = document.getElementById('edit_display_tarif_lembur');
        if (elDisplayLembur) elDisplayLembur.textContent = 'Rp ' + formatNumber(Math.round(tarifLembur));

        const jamLembur = parseFloat(item.jam_lembur || 0);
        document.getElementById('edit_jam_lembur').value = (jamLembur > 0) ? jamLembur : '';

        // Tipe Gaji Utama
        const isPureBorongan = item.tipe_gaji === 'borongan';

        // Render Baris Multi-Borongan
        const boronganContainer = document.getElementById('edit_borongan_items_container');
        if (boronganContainer) boronganContainer.innerHTML = '';

        let boronganItems = [];
        if (Array.isArray(item.borongan_items) && item.borongan_items.length > 0) {
            boronganItems = item.borongan_items;
        } else if (item.id_packing_fee || item.jenis_borongan || parseFloat(item.tarif_borongan || 0) > 0 || parseFloat(item.hasil_kerja_kg || 0) > 0) {
            boronganItems = [{
                id_packing_fee: item.id_packing_fee || 0,
                jenis_borongan: item.jenis_borongan || '',
                tarif_borongan: item.tarif_borongan || 0,
                hasil_kerja_kg: item.hasil_kerja_kg || 0
            }];
        }

        if (boronganItems.length === 0) {
            boronganItems.push({
                id_packing_fee: 0,
                jenis_borongan: '',
                tarif_borongan: 0,
                hasil_kerja_kg: 0
            });
        }

        boronganItems.forEach(bData => {
            tambahBarisBoronganEdit(bData);
        });

        if (isPureBorongan) {
            document.getElementById('edit_tipe_borongan').checked = true;
            toggleTipeGaji('borongan', 'edit');
            document.getElementById('edit_is_borongan').checked = true;
            const boxBorongan = document.getElementById('box_input_borongan_edit');
            if (boxBorongan) boxBorongan.classList.remove('hidden');
        } else {
            document.getElementById('edit_tipe_harian').checked = true;
            toggleTipeGaji('harian', 'edit');

            document.getElementById('edit_gaji_pokok_harian').value = formatNumber(Math.round(parseFloat(item.gaji_pokok_harian || item.gaji_master || 0)));
            if (item.tipe_jam_kerja === 'per_jam') {
                document.getElementById('edit_tjk_per_jam').checked = true;
                toggleJamKerja('per_jam', 'edit');
                document.getElementById('edit_input_jam_kerja').value = parseFloat(item.jam_kerja || 8);
            } else {
                document.getElementById('edit_tjk_full').checked = true;
                toggleJamKerja('full_day', 'edit');
                document.getElementById('edit_input_jam_kerja').value = 8;
            }

            // Pekerjaan Borongan Checkbox
            const hasBorongan = (parseInt(item.is_borongan) === 1) ||
                (parseFloat(item.upah_borongan || 0) > 0) ||
                (parseFloat(item.hasil_kerja_kg || 0) > 0) ||
                (Array.isArray(item.borongan_items) && item.borongan_items.some(bi => parseFloat(bi.tarif_borongan || 0) > 0 || parseFloat(bi.hasil_kerja_kg || 0) > 0));
            const chkBorongan = document.getElementById('edit_is_borongan');
            if (chkBorongan) chkBorongan.checked = hasBorongan;
            togglePekerjaanBoronganCheckbox();
        }

        calculateWage('edit');
        document.getElementById('modalEditKaryawan').classList.remove('hidden');
    }

    function closeModalEditKaryawan() {
        document.getElementById('modalEditKaryawan').classList.add('hidden');
    }

    function togglePekerjaanBoronganCheckbox() {
        const chk = document.getElementById('edit_is_borongan');
        const box = document.getElementById('box_input_borongan_edit');
        if (box && chk) {
            if (chk.checked) {
                box.classList.remove('hidden');
            } else {
                box.classList.add('hidden');
            }
        }
        calculateWage('edit');
    }

    // ----------------------------------------------------
    // Multi-Item Borongan Dynamic Handlers
    // ----------------------------------------------------
    function tambahBarisBoronganEdit(data = {}) {
        const container = document.getElementById('edit_borongan_items_container');
        if (!container) return;

        const currentRows = container.querySelectorAll('.borongan-item-row');
        const rowIndex = currentRows.length + 1;

        const selPfId = parseInt(data.id_packing_fee || 0);
        const namaJenis = data.jenis_borongan || '';
        const tarif = parseFloat(data.tarif_borongan || 0);
        const hasilKg = parseFloat(data.hasil_kerja_kg || 0);
        const subtotal = Math.round(tarif * hasilKg);

        let optionsHtml = '<option value="0" data-tarif="0" data-nama="">-- Pilih Jenis Borongan --</option>';
        if (Array.isArray(MASTER_PACKING_FEES)) {
            MASTER_PACKING_FEES.forEach(pf => {
                const pfId = parseInt(pf.id);
                const pfTarif = parseFloat(pf.biaya_per_kg || 0);
                const pfNama = pf.nama_biaya || '';
                const pfJenis = (pf.jenis_packing || '').toUpperCase();
                const isSelected = (selPfId > 0 && selPfId === pfId) || (selPfId === 0 && namaJenis && namaJenis === pfNama);

                optionsHtml += `<option value="${pfId}" data-tarif="${pfTarif}" data-nama="${escapeHtml(pfNama)}" ${isSelected ? 'selected' : ''}>
                    [${pfJenis}] ${escapeHtml(pfNama)} — Rp ${formatNumber(Math.round(pfTarif))} /kg
                </option>`;
            });
        }

        const div = document.createElement('div');
        div.className = 'borongan-item-row p-3.5 bg-white rounded-xl border border-purple-200 shadow-2xs space-y-2.5 transition';
        div.innerHTML = `
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-purple-950 flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base text-purple-600">inventory_2</span>
                    <span class="borongan-item-title">Jenis Borongan #${rowIndex}</span>
                </span>
                <div class="flex items-center gap-2">
                    <span class="borongan-item-subtotal text-[11px] font-extrabold text-purple-700 bg-purple-50 px-2 py-0.5 rounded-md border border-purple-200">
                        Rp ${formatNumber(subtotal)}
                    </span>
                    <button type="button" onclick="hapusBarisBoronganEdit(this)"
                        class="btn-hapus-borongan p-1 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition" title="Hapus Jenis Borongan Ini">
                        <span class="material-symbols-outlined text-base">delete</span>
                    </button>
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="block text-[11px] font-bold text-gray-700">
                        Jenis Borongan (Pengaturan Biaya Borongan)
                    </label>
                    <span class="borongan-display-tarif text-[11px] font-extrabold text-purple-700 bg-purple-100/90 px-2 py-0.5 rounded-md border border-purple-200">
                        Rp ${formatNumber(Math.round(tarif))} / kg
                    </span>
                </div>
                <select name="borongan_id_packing_fee[]" onchange="handlePilihPackingFeeRow(this)"
                    class="borongan-select-pf w-full px-3 py-2 border border-purple-300 rounded-xl text-xs font-semibold bg-white text-gray-900 focus:ring-2 focus:ring-purple-500 focus:outline-none">
                    ${optionsHtml}
                </select>
                <input type="hidden" name="borongan_jenis[]" class="borongan-input-jenis" value="${escapeHtml(namaJenis)}">
                <input type="hidden" name="borongan_tarif[]" class="borongan-input-tarif" value="${tarif}">
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label class="block text-[11px] font-bold text-gray-700">
                        Hasil Borongan (${escapeHtml(SATUAN_PRODUKSI)})
                    </label>
                    <span class="text-[10px] text-gray-400">Bisa diisi 0 jika belum ditimbang</span>
                </div>
                <div class="relative">
                    <input type="text" name="borongan_hasil_kg[]" value="${(hasilKg > 0) ? formatNumber(Math.round(hasilKg)) : '0'}" placeholder="0" oninput="calculateWage('edit')"
                        class="format-number borongan-input-hasil w-full px-3.5 py-2 pr-14 border border-purple-300 rounded-xl text-xs font-bold text-gray-900 bg-white focus:ring-2 focus:ring-purple-500 focus:outline-none">
                    <span class="absolute right-3.5 top-2 text-xs font-bold text-gray-400">${escapeHtml(SATUAN_PRODUKSI)}</span>
                </div>
            </div>
        `;

        container.appendChild(div);
        updateBoronganRowTitles();
        calculateWage('edit');
    }

    function hapusBarisBoronganEdit(btn) {
        const row = btn.closest('.borongan-item-row');
        const container = document.getElementById('edit_borongan_items_container');
        if (row && container) {
            row.remove();
            if (container.querySelectorAll('.borongan-item-row').length === 0) {
                tambahBarisBoronganEdit({
                    id_packing_fee: 0,
                    jenis_borongan: '',
                    tarif_borongan: 0,
                    hasil_kerja_kg: 0
                });
            } else {
                updateBoronganRowTitles();
            }
            calculateWage('edit');
        }
    }

    function handlePilihPackingFeeRow(sel) {
        const row = sel.closest('.borongan-item-row');
        if (!row) return;

        const opt = sel.options[sel.selectedIndex];
        const tarifInput = row.querySelector('.borongan-input-tarif');
        const jenisInput = row.querySelector('.borongan-input-jenis');
        const displayTarif = row.querySelector('.borongan-display-tarif');

        if (opt && sel.value !== '0') {
            const tarif = parseFloat(opt.dataset.tarif || 0);
            const nama = opt.dataset.nama || '';
            if (tarifInput) tarifInput.value = tarif;
            if (jenisInput) jenisInput.value = nama;
            if (displayTarif) displayTarif.textContent = 'Rp ' + formatNumber(Math.round(tarif)) + ' / kg';
        } else {
            if (tarifInput) tarifInput.value = '0';
            if (jenisInput) jenisInput.value = '';
            if (displayTarif) displayTarif.textContent = 'Rp 0 / kg';
        }
        calculateWage('edit');
    }

    function updateBoronganRowTitles() {
        const rows = document.querySelectorAll('#edit_borongan_items_container .borongan-item-row');
        rows.forEach((r, i) => {
            const title = r.querySelector('.borongan-item-title');
            if (title) title.textContent = `Jenis Borongan #${i + 1}`;
        });
    }

    function toggleTipeGaji(tipe, prefix) {
        if (prefix === 'edit') {
            const secHarian = document.getElementById('edit_section_harian');
            const lblHarian = document.getElementById('label_edit_tipe_harian');
            const lblBorongan = document.getElementById('label_edit_tipe_borongan');
            const chkWrapper = document.getElementById('wrapper_edit_borongan_chk_label');
            const boxBorongan = document.getElementById('box_input_borongan_edit');

            const secLembur = document.getElementById('edit_section_lembur');
            if (tipe === 'borongan') {
                if (secHarian) secHarian.classList.add('hidden');
                if (chkWrapper) chkWrapper.classList.add('hidden');
                if (boxBorongan) boxBorongan.classList.remove('hidden');
                if (secLembur) secLembur.classList.add('hidden');
                const jamLemburInput = document.getElementById('edit_jam_lembur');
                if (jamLemburInput) jamLemburInput.value = '';
                document.getElementById('edit_is_borongan').checked = true;

                if (lblBorongan) lblBorongan.classList.add('border-purple-400', 'bg-purple-50/50');
                if (lblHarian) lblHarian.classList.remove('border-blue-400', 'bg-blue-50/50');
            } else {
                if (secHarian) secHarian.classList.remove('hidden');
                if (chkWrapper) chkWrapper.classList.remove('hidden');
                if (secLembur) secLembur.classList.remove('hidden');
                togglePekerjaanBoronganCheckbox();

                if (lblHarian) lblHarian.classList.add('border-blue-400', 'bg-blue-50/50');
                if (lblBorongan) lblBorongan.classList.remove('border-purple-400', 'bg-purple-50/50');
            }
            calculateWage('edit');
        }
    }

    function toggleJamKerja(tipe, prefix) {
        const boxPerJam = document.getElementById(`${prefix}_box_per_jam`);
        if (boxPerJam) {
            if (tipe === 'per_jam') {
                boxPerJam.classList.remove('hidden');
            } else {
                boxPerJam.classList.add('hidden');
            }
        }
        calculateWage(prefix);
    }

    function handlePilihPackingFee(sel, prefix) {
        const opt = sel.options[sel.selectedIndex];
        const tarifInput = document.getElementById(`${prefix}_tarif_borongan`);
        const jenisInput = document.getElementById(`${prefix}_jenis_borongan`);
        const displayBadge = document.getElementById(`${prefix}_display_tarif_borongan`);

        if (opt && sel.value !== '0' && sel.value !== 'custom') {
            const tarif = parseFloat(opt.dataset.tarif || 0);
            const nama = opt.dataset.nama || '';
            if (tarifInput) tarifInput.value = tarif;
            if (jenisInput) jenisInput.value = nama;
            if (displayBadge) displayBadge.textContent = 'Rp ' + formatNumber(Math.round(tarif)) + ' / kg';
        } else if (sel.value === 'custom') {
            if (jenisInput) jenisInput.value = 'Borongan Khusus';
            if (tarifInput) {
                tarifInput.value = '';
                tarifInput.focus();
            }
            if (displayBadge) displayBadge.textContent = 'Rp 0 / kg';
        } else {
            if (jenisInput) jenisInput.value = '';
            if (tarifInput) tarifInput.value = '0';
            if (displayBadge) displayBadge.textContent = 'Rp 0 / kg';
        }

        calculateWage(prefix);
    }

    function calculateWage(prefix) {
        if (prefix === 'edit') {
            const isPureBorongan = document.getElementById('edit_tipe_borongan').checked;
            let upahHarian = 0;
            let formulaHarian = '';

            if (isPureBorongan) {
                upahHarian = 0;
                formulaHarian = 'Upah Harian: Rp 0 (Borongan Penuh)';
            } else {
                const gaji = parseFloat(unformatNumber(document.getElementById('edit_gaji_pokok_harian').value)) || 0;
                const perJamChecked = document.getElementById('edit_tjk_per_jam') && document.getElementById('edit_tjk_per_jam').checked;
                if (perJamChecked) {
                    const jam = parseFloat(document.getElementById('edit_input_jam_kerja').value) || 0;
                    upahHarian = (gaji / 8.0) * jam;
                    formulaHarian = `Upah Harian: (Rp ${formatNumber(Math.round(gaji))} / 8 jam) × ${jam} jam = Rp ${formatNumber(Math.round(upahHarian))}`;
                } else {
                    upahHarian = gaji;
                    formulaHarian = `Upah Harian: Full Day (8 jam) = Rp ${formatNumber(Math.round(gaji))}`;
                }
            }

            // Upah Borongan (Bisa dari Multiple Jenis Borongan)
            let upahBorongan = 0;
            let formulaBorongan = '';
            let formulaBoronganParts = [];
            const chkBorongan = document.getElementById('edit_is_borongan');
            const isBoronganActive = isPureBorongan || (chkBorongan && chkBorongan.checked);

            if (isBoronganActive) {
                const rows = document.querySelectorAll('#edit_borongan_items_container .borongan-item-row');
                rows.forEach((row, idx) => {
                    const tarif = parseFloat(unformatNumber(row.querySelector('.borongan-input-tarif')?.value || '0')) || 0;
                    const hasilKg = parseFloat(unformatNumber(row.querySelector('.borongan-input-hasil')?.value || '0')) || 0;
                    const subtotal = Math.round(tarif * hasilKg);
                    upahBorongan += subtotal;

                    const subtotalBadge = row.querySelector('.borongan-item-subtotal');
                    if (subtotalBadge) {
                        subtotalBadge.textContent = 'Rp ' + formatNumber(subtotal);
                    }

                    const nama = row.querySelector('.borongan-input-jenis')?.value || `Borongan #${idx + 1}`;
                    if (tarif > 0 || hasilKg > 0) {
                        formulaBoronganParts.push(`${nama} (${formatNumber(Math.round(hasilKg))} kg × Rp ${formatNumber(Math.round(tarif))}/kg = Rp ${formatNumber(subtotal)})`);
                    }
                });
            }

            if (formulaBoronganParts.length > 0) {
                formulaBorongan = `Upah Borongan: ` + formulaBoronganParts.join(' + ') + ` = Rp ${formatNumber(upahBorongan)}`;
            } else {
                formulaBorongan = `Upah Borongan: Rp ${formatNumber(upahBorongan)}`;
            }

            // Upah Lembur (hanya jika bukan pure borongan)
            const jamLembur = isPureBorongan ? 0 : (parseFloat(document.getElementById('edit_jam_lembur').value) || 0);
            const tarifLembur = isPureBorongan ? 0 : (parseFloat(unformatNumber(document.getElementById('edit_tarif_lembur').value)) || <?= $masterTarifLemburGlobal ?>);
            const upahLembur = (jamLembur > 0) ? (jamLembur * tarifLembur) : 0;
            const formulaLembur = isPureBorongan ?
                `Upah Lembur: Rp 0 (Borongan tidak berlaku lembur)` :
                ((jamLembur > 0) ?
                    `Upah Lembur: ${jamLembur} jam × Rp ${formatNumber(Math.round(tarifLembur))}/jam = Rp ${formatNumber(Math.round(upahLembur))}` :
                    `Upah Lembur: Rp 0 (Tidak Lembur)`);

            const totalUpah = upahHarian + upahBorongan + upahLembur;

            const bHarian = document.getElementById('badge_edit_harian_calc');
            if (bHarian) bHarian.textContent = 'Rp ' + formatNumber(Math.round(upahHarian));
            const bBorongan = document.getElementById('badge_edit_borongan_calc');
            if (bBorongan) bBorongan.textContent = 'Rp ' + formatNumber(Math.round(upahBorongan));
            const bLembur = document.getElementById('badge_edit_lembur_calc');
            if (bLembur) bLembur.textContent = 'Rp ' + formatNumber(Math.round(upahLembur));

            const cValHarian = document.getElementById('calc_edit_harian_val');
            if (cValHarian) cValHarian.textContent = 'Rp ' + formatNumber(Math.round(upahHarian));
            const cValBorongan = document.getElementById('calc_edit_borongan_val');
            if (cValBorongan) cValBorongan.textContent = 'Rp ' + formatNumber(Math.round(upahBorongan));
            const cValLembur = document.getElementById('calc_edit_lembur_val');
            if (cValLembur) cValLembur.textContent = 'Rp ' + formatNumber(Math.round(upahLembur));

            const resElem = document.getElementById('edit_wage_result');
            if (resElem) resElem.textContent = 'Rp ' + formatNumber(Math.round(totalUpah));
            const fElem = document.getElementById('edit_wage_formula');
            if (fElem) {
                fElem.innerHTML = `
                    <div class="space-y-0.5 text-[10px]">
                        <div>• ${formulaHarian}</div>
                        <div>• ${formulaBorongan}</div>
                        <div>• ${formulaLembur}</div>
                    </div>
                `;
            }
        }
    }

    function confirmHapusKaryawan(idPk, namaKaryawan) {
        if (confirm(`Apakah Anda yakin ingin menghapus "${namaKaryawan}" dari daftar tenaga kerja hari ini?`)) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'proses-batch.php';
            form.innerHTML = `
                <input type="hidden" name="action" value="hapus_karyawan_harian">
                <input type="hidden" name="id_pk" value="${idPk}">
                <input type="hidden" name="redirect_to" value="detail-harian.php?id_pembelian=<?= $id_pembelian ?>&tanggal=<?= urlencode($tanggal) ?><?= !empty($kode_produksi_batch) ? '&kode_produksi=' . urlencode($kode_produksi_batch) : '' ?>">
            `;
            document.body.appendChild(form);
            form.submit();
        }
    }

    // ====================================================
    // MASTER DATA BAHAN TAMBAHAN UNTUK MODAL PRODUKSI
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
        updateLiveSummary();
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
                            class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition cursor-pointer" title="Hapus bahan tambahan">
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

        if (finalQty > 0 || valNilai > 0) {
            infoBox.classList.remove('hidden');
            hasilQty.textContent = `${finalQty.toLocaleString('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} ${satuan}`;
            hasilBiaya.textContent = `Biaya: Rp ${Math.round(totalBiaya).toLocaleString('id-ID')}`;

            const sisa = stokTersedia - finalQty;
            if (sisa < 0) {
                stokStatus.innerHTML = `⚠️ <span class="text-red-700 font-bold">Stok kurang!</span> (Sisa gudang: ${stokTersedia.toLocaleString('id-ID')} ${satuan})`;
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

    function updateLiveSummary() {
        const inputMasuk = document.getElementById('mp_berat_masuk');
        const inputKeluar = document.getElementById('mp_berat_keluar');
        const sumMasuk = document.getElementById('summary_bahan_masuk');
        const sumTambahan = document.getElementById('summary_bahan_tambahan');
        const sumKeluar = document.getElementById('summary_berat_keluar');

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

        const SAT = typeof SATUAN_PRODUKSI !== 'undefined' ? SATUAN_PRODUKSI : 'Kg';

        let bMasuk = 0;
        if (inputMasuk && inputMasuk.value) {
            bMasuk = parseNum(inputMasuk.value);
        }
        let bKeluar = 0;
        const outInputsMp = document.querySelectorAll('#container_output_mp .output-berat-input');
        if (outInputsMp.length > 0) {
            outInputsMp.forEach(inp => {
                if (inp.value) bKeluar += parseNum(inp.value);
            });
            if (inputKeluar) inputKeluar.value = bKeluar > 0 ? formatNumber(Math.round(bKeluar)) : '';
            const bBadge = document.getElementById('mp_total_output_badge');
            if (bBadge) bBadge.textContent = `${formatNumber(Math.round(bKeluar))} ${SAT}`;
        } else if (inputKeluar && inputKeluar.value) {
            bKeluar = parseNum(inputKeluar.value);
        }

        let totBt = 0;
        const rows = document.querySelectorAll('#container_bahan_tambahan_produksi .bt-item-row');
        rows.forEach(r => {
            const tipe = r.querySelector('.bt-select-tipe')?.value;
            const nilai = parseFloat(r.querySelector('.bt-input-nilai')?.value || 0);
            if (tipe === 'persen') {
                totBt += (nilai / 100.0) * bMasuk;
            } else {
                totBt += nilai;
            }
        });

        if (sumMasuk) sumMasuk.textContent = formatNumber(Math.round(bMasuk)) + ' ' + SAT;
        if (sumTambahan) sumTambahan.textContent = totBt.toLocaleString('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2
        }) + ' ' + SAT;
        if (sumKeluar) sumKeluar.textContent = formatNumber(Math.round(bKeluar)) + ' ' + SAT;

        // Kalkulasi susut realtime
        if (bMasuk > 0 && bKeluar > 0) {
            const selisih = bMasuk - bKeluar;
            const pct = (selisih / bMasuk) * 100;
            const selisihAbs = Math.abs(selisih);
            const pctAbs = Math.abs(pct);

            if (boxSusut) boxSusut.classList.remove('hidden');
            if (rowSusut) rowSusut.classList.remove('hidden');

            if (selisih > 0) {
                // SUSUT
                if (boxSusut) boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-red-50 border-red-200 text-red-700';
                if (susutIcon) {
                    susutIcon.textContent = 'trending_down';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-red-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Susut Tahap Ini:';
                    susutLabel.className = 'font-bold block text-red-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Terdapat penyusutan bahan saat proses berlangsung';
                if (susutVal) susutVal.textContent = `${formatNumber(Math.round(selisihAbs))} ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = `(${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-red-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-red-200 pt-1 text-red-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'trending_down';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Susut (Penyusutan):';
                if (rowSusutVal) rowSusutVal.textContent = `${formatNumber(Math.round(selisihAbs))} ${SAT} (${pctAbs.toFixed(1)}%)`;
            } else if (selisih < 0) {
                // SURPLUS
                if (boxSusut) boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-blue-50 border-blue-200 text-blue-700';
                if (susutIcon) {
                    susutIcon.textContent = 'trending_up';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-blue-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Surplus Output:';
                    susutLabel.className = 'font-bold block text-blue-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Berat keluar melebihi berat masuk — mohon periksa kembali';
                if (susutVal) susutVal.textContent = `+${formatNumber(Math.round(selisihAbs))} ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = `(+${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-blue-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-blue-200 pt-1 text-blue-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'trending_up';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Surplus Output:';
                if (rowSusutVal) rowSusutVal.textContent = `+${formatNumber(Math.round(selisihAbs))} ${SAT} (+${pctAbs.toFixed(1)}%)`;
            } else {
                // IMBANG
                if (boxSusut) boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-emerald-50 border-emerald-200 text-emerald-700';
                if (susutIcon) {
                    susutIcon.textContent = 'balance';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-emerald-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Tidak Ada Susut:';
                    susutLabel.className = 'font-bold block text-emerald-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Berat keluar sama dengan berat masuk';
                if (susutVal) susutVal.textContent = `0 ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = '(0%)';
                    susutPct.className = 'text-[10px] font-bold text-emerald-500';
                }
                if (rowSusut) rowSusut.className = 'flex justify-between border-t border-dashed border-emerald-200 pt-1 text-emerald-700';
                if (rowSusutIcon) rowSusutIcon.textContent = 'balance';
                if (rowSusutTitle) rowSusutTitle.textContent = 'Tidak Ada Susut:';
                if (rowSusutVal) rowSusutVal.textContent = `0 ${SAT} (0%)`;
            }
        } else {
            if (boxSusut) boxSusut.classList.add('hidden');
            if (rowSusut) rowSusut.classList.add('hidden');
        }
    }

    // Kalkulasi susut realtime pada Modal Edit Aktivitas Produksi
    function updateEditLiveSusut() {
        const editMasuk = document.getElementById('edit_berat_masuk');
        const editKeluar = document.getElementById('edit_berat_keluar');
        const boxSusut = document.getElementById('edit_box_susut');
        const susutIcon = document.getElementById('edit_susut_icon');
        const susutLabel = document.getElementById('edit_susut_label');
        const susutSubtext = document.getElementById('edit_susut_subtext');
        const susutVal = document.getElementById('edit_susut_val');
        const susutPct = document.getElementById('edit_susut_pct');

        if (!boxSusut) return;

        const SAT = typeof SATUAN_PRODUKSI !== 'undefined' ? SATUAN_PRODUKSI : 'Kg';
        let bMasuk = 0;
        if (editMasuk && editMasuk.value) {
            bMasuk = parseNum(editMasuk.value);
        }
        let bKeluar = 0;
        const outInputsEdit = document.querySelectorAll('#container_output_edit .output-berat-input');
        if (outInputsEdit.length > 0) {
            outInputsEdit.forEach(inp => {
                if (inp.value) bKeluar += parseNum(inp.value);
            });
            if (editKeluar) editKeluar.value = bKeluar > 0 ? formatNumber(Math.round(bKeluar)) : '';
            const bBadgeEdit = document.getElementById('edit_total_output_badge');
            if (bBadgeEdit) bBadgeEdit.textContent = `${formatNumber(Math.round(bKeluar))} ${SAT}`;
        } else if (editKeluar && editKeluar.value) {
            bKeluar = parseNum(editKeluar.value);
        }

        if (bMasuk > 0 && bKeluar > 0) {
            const selisih = bMasuk - bKeluar;
            const pct = (selisih / bMasuk) * 100;
            const selisihAbs = Math.abs(selisih);
            const pctAbs = Math.abs(pct);

            boxSusut.classList.remove('hidden');

            if (selisih > 0) {
                // SUSUT
                boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-red-50 border-red-200 text-red-700';
                if (susutIcon) {
                    susutIcon.textContent = 'trending_down';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-red-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Susut Tahap Ini:';
                    susutLabel.className = 'font-bold block text-red-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Terdapat penyusutan bahan saat proses berlangsung';
                if (susutVal) susutVal.textContent = `${formatNumber(Math.round(selisihAbs))} ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = `(${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-red-500';
                }
            } else if (selisih < 0) {
                // SURPLUS
                boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-blue-50 border-blue-200 text-blue-700';
                if (susutIcon) {
                    susutIcon.textContent = 'trending_up';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-blue-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Surplus Output:';
                    susutLabel.className = 'font-bold block text-blue-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Berat keluar melebihi berat masuk — mohon periksa kembali';
                if (susutVal) susutVal.textContent = `+${formatNumber(Math.round(selisihAbs))} ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = `(+${pctAbs.toFixed(1)}%)`;
                    susutPct.className = 'text-[10px] font-bold text-blue-500';
                }
            } else {
                // IMBANG
                boxSusut.className = 'mt-2 p-2.5 rounded-xl text-xs transition border flex items-center justify-between gap-2 shadow-2xs bg-emerald-50 border-emerald-200 text-emerald-700';
                if (susutIcon) {
                    susutIcon.textContent = 'balance';
                    susutIcon.className = 'material-symbols-outlined text-base shrink-0 text-emerald-500';
                }
                if (susutLabel) {
                    susutLabel.textContent = 'Tidak Ada Susut:';
                    susutLabel.className = 'font-bold block text-emerald-700';
                }
                if (susutSubtext) susutSubtext.textContent = 'Berat keluar sama dengan berat masuk';
                if (susutVal) susutVal.textContent = `0 ${SAT}`;
                if (susutPct) {
                    susutPct.textContent = '(0%)';
                    susutPct.className = 'text-[10px] font-bold text-emerald-500';
                }
            }
        } else {
            boxSusut.classList.add('hidden');
        }
    }

    // Hitung ulang semua baris bahan tambahan ketika berat masuk berubah
    function recalculateAllBahanTambahan() {
        const rows = document.querySelectorAll('.bt-item-row');
        rows.forEach(r => handleBtChange(r.id));
        updateLiveSummary();
        checkTahapBahanTambahanStok();
    }

    document.addEventListener("DOMContentLoaded", function() {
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

        // Listener modal edit aktivitas produksi
        const editBm = document.getElementById('edit_berat_masuk');
        if (editBm) {
            editBm.addEventListener('input', () => {
                checkEditTahapBahanTambahanStok();
                updateEditLiveSusut();
            });
            editBm.addEventListener('keyup', () => {
                checkEditTahapBahanTambahanStok();
                updateEditLiveSusut();
            });
            editBm.addEventListener('change', () => {
                checkEditTahapBahanTambahanStok();
                updateEditLiveSusut();
            });
        }
        const editBk = document.getElementById('edit_berat_keluar');
        if (editBk) {
            editBk.addEventListener('input', updateEditLiveSusut);
            editBk.addEventListener('keyup', updateEditLiveSusut);
            editBk.addEventListener('change', updateEditLiveSusut);
        }
        const editNt = document.getElementById('edit_nama_tahap');
        if (editNt) {
            editNt.addEventListener('change', checkEditTahapBahanTambahanStok);
        }
    });
</script>

<?php include "../partials/footer.php"; ?>