<?php
/**
 * Shared helpers, data loaders, and UI components for modul Penjualan (Lokal & Export).
 * Sumber barang "hasil_produksi" sengaja dinonaktifkan sementara menunggu pembaruan menu Produksi.
 */

function pj_norm_str($val): ?string
{
    $s = trim((string)($val ?? ''));
    return $s === '' ? null : $s;
}

function pj_norm_num($val): ?float
{
    if ($val === null) return null;
    if (is_int($val) || is_float($val)) return (float)$val;
    $raw = trim((string)$val);
    if ($raw === '') return null;
    // Format angka Indonesia: '.' sebagai pemisah ribuan tiap 3 digit, ',' sebagai desimal
    $clean = str_replace('.', '', $raw);
    $clean = str_replace(',', '.', $clean);
    $clean = preg_replace('/[^\d.\-]/', '', $clean);
    return ($clean !== '' && is_numeric($clean)) ? (float)$clean : null;
}

function pj_format_input_num($val, int $maxDecimals = 3): string
{
    if ($val === null || $val === '') return '';
    $num = (float)$val;
    if (abs($num - round($num)) < 0.0001) {
        return number_format($num, 0, ',', '.');
    }
    $fmt = number_format($num, $maxDecimals, ',', '.');
    return rtrim(rtrim($fmt, '0'), ',');
}

function pj_norm_int($val): ?int
{
    $raw = trim((string)($val ?? ''));
    if ($raw === '') return null;
    $clean = preg_replace('/[^\d\-]/', '', $raw);
    return ($clean !== '' && is_numeric($clean)) ? (int)$clean : null;
}

function pj_format_money(?float $amount, string $currency = 'IDR'): string
{
    $val = (float)($amount ?? 0);
    $cur = strtoupper(trim($currency ?: 'IDR'));
    if ($cur === 'USD') {
        $dec = (abs($val - round($val)) > 0.001) ? 2 : 0;
        return '$ ' . number_format($val, $dec, '.', ',');
    }
    if ($cur === 'IDR') {
        return 'Rp ' . number_format($val, 0, ',', '.');
    }
    return $cur . ' ' . number_format($val, 2, '.', ',');
}

/**
 * Ambil daftar Stok Bahan aktif beserta HPP rata-rata per Kg.
 */
function pj_get_stok_bahan_list(mysqli $conn): array
{
    $sql = "
        SELECT
            v.id_bahan,
            v.nama_bahan,
            v.satuan,
            v.stok_tersedia,
            COALESCE((
                SELECT SUM(pa.total_modal) / NULLIF(SUM(COALESCE(bpt.berat_sampai, bkt.berat_sampai, pa.berat_nota, pa.berat_awal)), 0)
                FROM bb_pembelian_awal pa
                LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
                LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = pa.id_kontainer
                WHERE pa.id_bahan = v.id_bahan
            ), 0) AS hpp_per_unit
        FROM bb_v_stok_bahan v
        ORDER BY v.nama_bahan ASC
    ";
    $rows = [];
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'id_bahan' => (int)$r['id_bahan'],
                'nama_bahan' => (string)$r['nama_bahan'],
                'satuan' => (string)($r['satuan'] ?? 'Kg'),
                'stok_tersedia' => (float)($r['stok_tersedia'] ?? 0),
                'hpp_per_unit' => round((float)($r['hpp_per_unit'] ?? 0), 2),
            ];
        }
    }
    return $rows;
}

/**
 * Ambil detail sumber stok bahan per id_bahan: Kontainer, Gabungan Bahan (Penampungan), Truk, dan Supplier,
 * lengkap dengan sisa stok akurat (dikurangi produksi, penampungan, & penjualan) dan HPP per Kg masing-masing.
 *
 * @return array<int, array<int, array<string, mixed>>>
 */
function pj_get_stok_sumber_by_bahan(mysqli $conn, int $excludeSaleId = 0): array
{
    $byBahan = [];

    // 1. Batch pembelian awal: Kontainer, Truk, Supplier
    $sqlPa = "
        SELECT
            pa.id AS id_pembelian,
            pa.id_bahan,
            bm.nama_bahan,
            COALESCE(bm.satuan, 'Kg') AS satuan,
            pa.kode_batch,
            pa.sumber_bahan,
            pa.tanggal_pembelian,
            pa.id_kontainer,
            c.container_number,
            pa.id_truk,
            pa.truk_no_plat,
            pa.truk_nama_supir,
            pa.truk_wilayah,
            pa.id_supplier,
            COALESCE(bs.nama_supplier, s2.name) AS nama_supplier,
            COALESCE(bpt.berat_sampai, bkt.berat_sampai, pa.berat_nota, pa.berat_awal) AS berat_masuk_gudang,
            pa.total_modal,
            pa.harga_per_kg,
            COALESCE((
                SELECT SUM(pd.berat_masuk)
                FROM bb_proses_detail pd
                WHERE pd.id_pembelian = pa.id AND pd.tahap_ke = 0 AND pd.status <> 'batal'
            ), 0) AS used_produksi,
            COALESCE((
                SELECT SUM(pnd.berat_masuk)
                FROM bb_penampungan_detail pnd
                WHERE pnd.id_pembelian = pa.id
            ), 0) AS used_penampungan,
            COALESCE((
                SELECT SUM(CASE WHEN pj.jenis_transaksi = 'export' THEN COALESCE(pj.qty, pj.berat_jual, 0) ELSE COALESCE(pj.jumlah_dikirim, pj.berat_jual, 0) END)
                FROM bb_penjualan pj
                WHERE pj.sumber_barang = 'stok_bahan'
                  AND pj.sumber_detail_id_pembelian = pa.id
                  AND pj.id <> ?
            ), 0) AS used_penjualan
        FROM bb_pembelian_awal pa
        JOIN bb_bahan_master bm ON bm.id = pa.id_bahan AND bm.deleted_at IS NULL
        LEFT JOIN containers c ON c.id = pa.id_kontainer
        LEFT JOIN bb_supplier bs ON bs.id = pa.id_supplier
        LEFT JOIN suppliers s2 ON s2.id = pa.id_supplier
        LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
        LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = pa.id_kontainer
        ORDER BY pa.tanggal_pembelian DESC, pa.id DESC
    ";
    $stPa = $conn->prepare($sqlPa);
    if ($stPa) {
        $stPa->bind_param("i", $excludeSaleId);
        $stPa->execute();
        $resPa = $stPa->get_result();
        while ($r = $resPa->fetch_assoc()) {
            $idBahan = (int)$r['id_bahan'];
            $berat = (float)($r['berat_masuk_gudang'] ?? 0);
            $sisa = max(0.0, round($berat - (float)$r['used_produksi'] - (float)$r['used_penampungan'] - (float)$r['used_penjualan'], 2));
            if ($sisa <= 0) continue;

            $totalModal = (float)($r['total_modal'] ?? 0);
            $hpp = ($berat > 0 && $totalModal > 0) ? round($totalModal / $berat, 2) : (float)($r['harga_per_kg'] ?? 0);
            $sumber = strtolower(trim((string)($r['sumber_bahan'] ?? 'supplier')));
            $tglFmt = !empty($r['tanggal_pembelian']) ? date('d/m/Y', strtotime($r['tanggal_pembelian'])) : '-';

            if ($sumber === 'kontainer') {
                $tipe = 'kontainer';
                $tipeLabel = 'Kontainer';
                $desc = 'Kontainer ' . ($r['container_number'] ?: $r['kode_batch']) . ' (' . $r['kode_batch'] . ')';
            } elseif ($sumber === 'truk') {
                $tipe = 'truk';
                $tipeLabel = 'Truk';
                $plat = $r['truk_no_plat'] ?: 'Truk';
                $supir = $r['truk_nama_supir'] ?: '-';
                $wil = $r['truk_wilayah'] ?: '-';
                $desc = "Truk {$plat} - {$supir} ({$wil}) • {$r['kode_batch']}";
            } else {
                $tipe = 'supplier';
                $tipeLabel = 'Supplier';
                $sup = $r['nama_supplier'] ?: 'Supplier Mandiri';
                $desc = "Supplier {$sup} • {$r['kode_batch']}";
            }

            $byBahan[$idBahan][] = [
                'key' => 'pembelian:' . (int)$r['id_pembelian'],
                'tipe' => $tipe,
                'tipe_label' => $tipeLabel,
                'id_pembelian' => (int)$r['id_pembelian'],
                'id_kontainer' => !empty($r['id_kontainer']) ? (int)$r['id_kontainer'] : null,
                'id_penampungan' => null,
                'id_truk' => !empty($r['id_truk']) ? (int)$r['id_truk'] : null,
                'label' => $desc,
                'tanggal_fmt' => $tglFmt,
                'sisa_stok' => $sisa,
                'satuan' => (string)$r['satuan'],
                'hpp_per_unit' => $hpp,
                'option_text' => "[{$tipeLabel}] {$desc} | Tgl: {$tglFmt} | Sisa: " . number_format($sisa, 0, ',', '.') . " {$r['satuan']} | HPP: Rp " . number_format($hpp, 0, ',', '.') . "/{$r['satuan']}",
            ];
        }
        $stPa->close();
    }

    // 2. Stok Gabungan Bahan (bb_penampungan)
    $sqlPn = "
        SELECT
            pn.id AS id_penampungan,
            pn.id_bahan,
            COALESCE(bm.satuan, 'Kg') AS satuan,
            pn.nama_penampungan,
            pn.created_at,
            COALESCE(pnd_agg.total_masuk, 0) AS total_masuk,
            COALESCE(pnd_agg.total_modal, 0) AS total_modal,
            COALESCE((
                SELECT SUM(pd.berat_masuk)
                FROM bb_proses_detail pd
                WHERE pd.id_penampungan = pn.id AND pd.tahap_ke = 0 AND pd.status <> 'batal'
            ), 0) AS used_produksi,
            COALESCE((
                SELECT SUM(CASE WHEN pj.jenis_transaksi = 'export' THEN COALESCE(pj.qty, pj.berat_jual, 0) ELSE COALESCE(pj.jumlah_dikirim, pj.berat_jual, 0) END)
                FROM bb_penjualan pj
                WHERE pj.sumber_barang = 'stok_bahan'
                  AND pj.sumber_detail_id_penampungan = pn.id
                  AND pj.id <> ?
            ), 0) AS used_penjualan
        FROM bb_penampungan pn
        JOIN bb_bahan_master bm ON bm.id = pn.id_bahan AND bm.deleted_at IS NULL
        LEFT JOIN (
            SELECT
                pnd.id_penampungan,
                SUM(pnd.berat_masuk) AS total_masuk,
                SUM(pnd.berat_masuk * COALESCE(
                    NULLIF(pa.total_modal / NULLIF(COALESCE(bpt.berat_sampai, bkt.berat_sampai, pa.berat_nota, pa.berat_awal), 0), 0),
                    pa.harga_per_kg,
                    pa.harga_beli_awal,
                    0
                )) AS total_modal
            FROM bb_penampungan_detail pnd
            LEFT JOIN bb_pembelian_awal pa ON pa.id = pnd.id_pembelian
            LEFT JOIN bb_pembelian_timbang bpt ON bpt.id_pembelian = pa.id
            LEFT JOIN bb_kontainer_timbang bkt ON bkt.id_kontainer = pa.id_kontainer
            GROUP BY pnd.id_penampungan
        ) pnd_agg ON pnd_agg.id_penampungan = pn.id
        ORDER BY pn.created_at DESC, pn.id DESC
    ";
    $stPn = $conn->prepare($sqlPn);
    if ($stPn) {
        $stPn->bind_param("i", $excludeSaleId);
        $stPn->execute();
        $resPn = $stPn->get_result();
        while ($r = $resPn->fetch_assoc()) {
            $idBahan = (int)$r['id_bahan'];
            $totalMasuk = (float)($r['total_masuk'] ?? 0);
            $sisa = max(0.0, round($totalMasuk - (float)$r['used_produksi'] - (float)$r['used_penjualan'], 2));
            if ($sisa <= 0) continue;

            $totalModal = (float)($r['total_modal'] ?? 0);
            $hpp = ($totalMasuk > 0) ? round($totalModal / $totalMasuk, 2) : 0.0;
            $tglFmt = !empty($r['created_at']) ? date('d/m/Y', strtotime($r['created_at'])) : '-';
            $desc = $r['nama_penampungan'];

            $byBahan[$idBahan][] = [
                'key' => 'penampungan:' . (int)$r['id_penampungan'],
                'tipe' => 'penampungan',
                'tipe_label' => 'Gabungan Bahan',
                'id_pembelian' => null,
                'id_kontainer' => null,
                'id_penampungan' => (int)$r['id_penampungan'],
                'id_truk' => null,
                'label' => 'Gabungan Bahan: ' . $desc,
                'tanggal_fmt' => $tglFmt,
                'sisa_stok' => $sisa,
                'satuan' => (string)$r['satuan'],
                'hpp_per_unit' => $hpp,
                'option_text' => "[Gabungan Bahan] {$desc} | Sisa: " . number_format($sisa, 0, ',', '.') . " {$r['satuan']} | HPP WAC: Rp " . number_format($hpp, 0, ',', '.') . "/{$r['satuan']}",
            ];
        }
        $stPn->close();
    }

    return $byBahan;
}

/**
 * Resolve pilihan sumber detail stok bahan dari form POST beserta HPP & batas stoknya.
 */
function pj_resolve_sumber_detail(array $post, array $bahanMap, array $sumberByBahan, ?int $idBahan): array
{
    $key = trim((string)($post['sumber_detail_key'] ?? ''));
    $out = [
        'key' => $key,
        'tipe' => null,
        'id_pembelian' => null,
        'id_kontainer' => null,
        'id_penampungan' => null,
        'id_truk' => null,
        'label' => null,
        'sisa_stok' => null,
        'hpp_per_satuan' => ($idBahan && isset($bahanMap[$idBahan])) ? (float)$bahanMap[$idBahan]['hpp_per_unit'] : null,
    ];

    if ($idBahan && !empty($sumberByBahan[$idBahan]) && $key !== '' && $key !== 'umum') {
        foreach ($sumberByBahan[$idBahan] as $item) {
            if ($item['key'] === $key) {
                $out['tipe'] = $item['tipe'];
                $out['id_pembelian'] = $item['id_pembelian'];
                $out['id_kontainer'] = $item['id_kontainer'];
                $out['id_penampungan'] = $item['id_penampungan'];
                $out['id_truk'] = $item['id_truk'];
                $out['label'] = $item['label'];
                $out['sisa_stok'] = (float)$item['sisa_stok'];
                $out['hpp_per_satuan'] = (float)$item['hpp_per_unit'];
                return $out;
            }
        }
    }

    if ($idBahan && isset($bahanMap[$idBahan])) {
        $out['tipe'] = 'umum';
        $out['sisa_stok'] = (float)$bahanMap[$idBahan]['stok_tersedia'];
        $out['label'] = 'Stok Umum (' . $bahanMap[$idBahan]['nama_bahan'] . ')';
    }
    return $out;
}

function pj_existing_sumber_key(array $sale): string
{
    if (!empty($sale['sumber_detail_id_penampungan'])) {
        return 'penampungan:' . (int)$sale['sumber_detail_id_penampungan'];
    }
    if (!empty($sale['sumber_detail_id_pembelian'])) {
        return 'pembelian:' . (int)$sale['sumber_detail_id_pembelian'];
    }
    if (!empty($sale['sumber_detail_id_kontainer'])) {
        return 'kontainer:' . (int)$sale['sumber_detail_id_kontainer'];
    }
    return 'umum';
}

function pj_render_num_formatter_js(): void
{
    ?>
    <script>
      function pjParseNum(str) {
        if (str === null || str === undefined) return 0;
        if (typeof str === 'number') return isNaN(str) ? 0 : str;
        const raw = String(str).trim();
        if (!raw) return 0;
        const cleaned = raw.replace(/\./g, '').replace(',', '.').replace(/[^\d.\-]/g, '');
        const n = parseFloat(cleaned);
        return isNaN(n) ? 0 : n;
      }

      function pjFormatNum(num, maxDec = 3) {
        if (num === null || num === undefined || num === '' || isNaN(num)) return '';
        const n = Number(num);
        const factor = Math.pow(10, maxDec);
        const rounded = Math.round(n * factor) / factor;
        const parts = String(rounded).split('.');
        const intFormatted = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        if (parts.length > 1 && parseInt(parts[1], 10) !== 0) {
            return intFormatted + ',' + parts[1].replace(/0+$/, '');
        }
        return intFormatted;
      }

      function pjFormatInputElement(el) {
        if (!el) return;
        let v = String(el.value || '');
        if (v === '') return;
        // Izinkan angka, pemisah ribuan '.', dan 1 desimal ','
        v = v.replace(/[^\d,]/g, '');
        const commaIdx = v.indexOf(',');
        let intPart = commaIdx >= 0 ? v.slice(0, commaIdx) : v;
        let decPart = commaIdx >= 0 ? v.slice(commaIdx + 1).replace(/,/g, '').slice(0, 4) : '';
        intPart = intPart.replace(/^0+(?=\d)/, '');
        const formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        el.value = commaIdx >= 0 ? (formattedInt + ',' + decPart) : formattedInt;
      }

      document.addEventListener('input', function(e) {
        if (e.target && e.target.classList && e.target.classList.contains('pj-num-input')) {
          pjFormatInputElement(e.target);
        }
      });

      document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.pj-num-input').forEach(pjFormatInputElement);
      });
    </script>
    <?php
}

function pj_get_buyers(mysqli $conn): array
{
    $rows = [];
    $res = $conn->query("
        SELECT id, jenis_buyer, nama_buyer, pic_name, kontak, email, alamat,
               kota_provinsi, negara, pelabuhan_tujuan, notifier, tax_id, mata_uang, incoterm
        FROM bb_buyer
        ORDER BY nama_buyer ASC
    ");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}

function pj_get_banks(mysqli $conn): array
{
    $rows = [];
    $res = $conn->query("SELECT * FROM bb_data_bank ORDER BY id ASC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}

function pj_get_ports(mysqli $conn, ?string $jenis = null): array
{
    $rows = [];
    if ($jenis !== null) {
        $st = $conn->prepare("SELECT id, jenis, nama_pelabuhan FROM bb_pelabuhan WHERE jenis = ? ORDER BY nama_pelabuhan ASC");
        if ($st) {
            $st->bind_param("s", $jenis);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
            $st->close();
        }
    } else {
        $res = $conn->query("SELECT id, jenis, nama_pelabuhan FROM bb_pelabuhan ORDER BY jenis ASC, nama_pelabuhan ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
    }
    return $rows;
}

function pj_get_templates(mysqli $conn): array
{
    $rows = [];
    $res = $conn->query("SELECT * FROM bb_invoice_template ORDER BY id DESC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }
    return $rows;
}

/**
 * Hitung ringkasan pembayaran (DP awal + riwayat bb_penjualan_pembayaran) & sinkronkan status_bayar.
 *
 * @return array{total_tagihan: float, total_bayar: float, sisa_tagihan: float, status_bayar: string}
 */
function pj_sync_status_bayar(mysqli $conn, int $idPenjualan): array
{
    $st = $conn->prepare("SELECT total_penjualan, dp_awal, metode_pembayaran, status_bayar FROM bb_penjualan WHERE id = ? LIMIT 1");
    $st->bind_param("i", $idPenjualan);
    $st->execute();
    $pj = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$pj) {
        return ['total_tagihan' => 0.0, 'total_bayar' => 0.0, 'sisa_tagihan' => 0.0, 'status_bayar' => 'belum_lunas'];
    }

    $totalTagihan = (float)($pj['total_penjualan'] ?? 0);
    $dpAwal = (float)($pj['dp_awal'] ?? 0);

    $payRows = [];
    $stPay = $conn->prepare("SELECT id, jumlah, jenis_bayar FROM bb_penjualan_pembayaran WHERE id_penjualan = ? ORDER BY tanggal_bayar ASC, id ASC");
    $stPay->bind_param("i", $idPenjualan);
    $stPay->execute();
    $resPay = $stPay->get_result();
    $sumCicilan = 0.0;
    while ($pr = $resPay->fetch_assoc()) {
        $payRows[] = $pr;
        $sumCicilan += (float)$pr['jumlah'];
    }
    $stPay->close();

    // Sinkronkan status tiap baris pembayaran (cicilan vs lunas) secara kronologis
    static $hasPayStatusCol = null;
    if ($hasPayStatusCol === null) {
        $chkCol = $conn->query("SHOW COLUMNS FROM bb_penjualan_pembayaran LIKE 'status'");
        $hasPayStatusCol = ($chkCol && $chkCol->num_rows > 0);
    }
    if (!empty($payRows)) {
        $running = $dpAwal;
        $stPayUpd = $hasPayStatusCol
            ? $conn->prepare("UPDATE bb_penjualan_pembayaran SET status = ?, jenis_bayar = ? WHERE id = ?")
            : $conn->prepare("UPDATE bb_penjualan_pembayaran SET jenis_bayar = ? WHERE id = ?");
        if ($stPayUpd) {
            foreach ($payRows as $pr) {
                $running += (float)$pr['jumlah'];
                $isRowLunas = ($totalTagihan > 0 && $running >= ($totalTagihan - 0.01));
                $newSt = $isRowLunas ? 'lunas' : 'cicilan';
                $newJenis = $isRowLunas ? 'pelunasan' : 'cicilan';
                $pid = (int)$pr['id'];
                if ($hasPayStatusCol) {
                    $stPayUpd->bind_param("ssi", $newSt, $newJenis, $pid);
                } else {
                    $stPayUpd->bind_param("si", $newJenis, $pid);
                }
                $stPayUpd->execute();
            }
            $stPayUpd->close();
        }
    }

    if (($pj['metode_pembayaran'] ?? '') === 'lunas' && $totalTagihan > 0 && ($dpAwal + $sumCicilan) <= 0.001) {
        $totalBayar = $totalTagihan;
        $sisa = 0.0;
        $status = 'lunas';
    } else {
        $totalBayar = $dpAwal + $sumCicilan;
        if ($totalTagihan > 0) {
            $sisa = max(0.0, round($totalTagihan - $totalBayar, 2));
            $status = ($totalBayar >= ($totalTagihan - 0.01)) ? 'lunas' : 'belum_lunas';
        } else {
            $sisa = 0.0;
            $status = (($pj['metode_pembayaran'] ?? '') === 'lunas') ? 'lunas' : 'belum_lunas';
        }
    }

    if ($status !== ($pj['status_bayar'] ?? 'belum_lunas')) {
        $stUpd = $conn->prepare("UPDATE bb_penjualan SET status_bayar = ? WHERE id = ?");
        $stUpd->bind_param("si", $status, $idPenjualan);
        $stUpd->execute();
        $stUpd->close();
    }

    return [
        'total_tagihan' => round($totalTagihan, 2),
        'total_bayar' => round($totalBayar, 2),
        'sisa_tagihan' => round($sisa, 2),
        'status_bayar' => $status,
    ];
}

/**
 * Handler AJAX / POST terpusat untuk CRUD Template Invoice PDF & Pelabuhan.
 */
function pj_handle_shared_ajax(mysqli $conn): bool
{
    $ajax = $_REQUEST['pj_ajax'] ?? '';
    if ($ajax === '') return false;

    header('Content-Type: application/json; charset=utf-8');

    // --- CRUD PELABUHAN ---
    if ($ajax === 'add_port') {
        $jenis = ($_POST['jenis'] ?? '') === 'delivery' ? 'delivery' : 'loading';
        $nama = trim((string)($_POST['nama_pelabuhan'] ?? ''));
        if ($nama === '') {
            echo json_encode(['ok' => false, 'msg' => 'Nama pelabuhan tidak boleh kosong.']);
            exit();
        }
        $st = $conn->prepare("INSERT IGNORE INTO bb_pelabuhan (jenis, nama_pelabuhan) VALUES (?, ?)");
        $st->bind_param("ss", $jenis, $nama);
        $st->execute();
        $st->close();
        echo json_encode(['ok' => true, 'ports' => pj_get_ports($conn, $jenis), 'selected' => $nama]);
        exit();
    }

    if ($ajax === 'edit_port') {
        $id = (int)($_POST['id'] ?? 0);
        $jenis = ($_POST['jenis'] ?? '') === 'delivery' ? 'delivery' : 'loading';
        $nama = trim((string)($_POST['nama_pelabuhan'] ?? ''));
        if ($id <= 0 || $nama === '') {
            echo json_encode(['ok' => false, 'msg' => 'Data pelabuhan tidak valid.']);
            exit();
        }
        $st = $conn->prepare("UPDATE bb_pelabuhan SET nama_pelabuhan = ? WHERE id = ? AND jenis = ?");
        $st->bind_param("sis", $nama, $id, $jenis);
        $ok = $st->execute();
        $st->close();
        echo json_encode(['ok' => (bool)$ok, 'ports' => pj_get_ports($conn, $jenis), 'selected' => $nama]);
        exit();
    }

    if ($ajax === 'delete_port') {
        $id = (int)($_POST['id'] ?? 0);
        $jenis = ($_POST['jenis'] ?? '') === 'delivery' ? 'delivery' : 'loading';
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'ID pelabuhan tidak valid.']);
            exit();
        }
        $st = $conn->prepare("DELETE FROM bb_pelabuhan WHERE id = ? AND jenis = ?");
        $st->bind_param("is", $id, $jenis);
        $st->execute();
        $st->close();
        echo json_encode(['ok' => true, 'ports' => pj_get_ports($conn, $jenis)]);
        exit();
    }

    // --- CRUD TEMPLATE INVOICE PDF ---
    if ($ajax === 'list_templates') {
        echo json_encode(['ok' => true, 'templates' => pj_get_templates($conn)]);
        exit();
    }

    if ($ajax === 'save_template') {
        $id = (int)($_POST['id'] ?? 0);
        $nama = trim((string)($_POST['nama_template'] ?? ''));
        if ($nama === '') {
            echo json_encode(['ok' => false, 'msg' => 'Nama template wajib diisi.']);
            exit();
        }

        $uploadDirRel = '../uploads/invoice_templates';
        $uploadDirAbs = __DIR__ . '/' . $uploadDirRel;
        if (!is_dir($uploadDirAbs)) {
            @mkdir($uploadDirAbs, 0775, true);
        }

        $hasFile = !empty($_FILES['file_pdf']['name']) && ($_FILES['file_pdf']['error'] === UPLOAD_ERR_OK);
        $savedRelPath = null;

        if ($hasFile) {
            $ext = strtolower(pathinfo($_FILES['file_pdf']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'pdf') {
                echo json_encode(['ok' => false, 'msg' => 'File template harus berformat PDF (.pdf).']);
                exit();
            }
            $fileName = 'tpl_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
            $destAbs = $uploadDirAbs . '/' . $fileName;
            if (!move_uploaded_file($_FILES['file_pdf']['tmp_name'], $destAbs)) {
                echo json_encode(['ok' => false, 'msg' => 'Gagal mengunggah file PDF template.']);
                exit();
            }
            $savedRelPath = $uploadDirRel . '/' . $fileName;
        }

        if ($id > 0) {
            if ($savedRelPath !== null) {
                $stOld = $conn->prepare("SELECT file_path FROM bb_invoice_template WHERE id = ? LIMIT 1");
                $stOld->bind_param("i", $id);
                $stOld->execute();
                $old = $stOld->get_result()->fetch_assoc();
                $stOld->close();
                if ($old && !empty($old['file_path'])) {
                    $oldAbs = __DIR__ . '/' . $old['file_path'];
                    if (is_file($oldAbs)) @unlink($oldAbs);
                }
                $st = $conn->prepare("UPDATE bb_invoice_template SET nama_template = ?, file_path = ? WHERE id = ?");
                $st->bind_param("ssi", $nama, $savedRelPath, $id);
            } else {
                $st = $conn->prepare("UPDATE bb_invoice_template SET nama_template = ? WHERE id = ?");
                $st->bind_param("si", $nama, $id);
            }
            $st->execute();
            $st->close();
        } else {
            if ($savedRelPath === null) {
                echo json_encode(['ok' => false, 'msg' => 'File PDF template wajib dipilih.']);
                exit();
            }
            $st = $conn->prepare("INSERT INTO bb_invoice_template (nama_template, file_path) VALUES (?, ?)");
            $st->bind_param("ss", $nama, $savedRelPath);
            $st->execute();
            $st->close();
        }

        echo json_encode(['ok' => true, 'templates' => pj_get_templates($conn)]);
        exit();
    }

    if ($ajax === 'delete_template') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stOld = $conn->prepare("SELECT file_path FROM bb_invoice_template WHERE id = ? LIMIT 1");
            $stOld->bind_param("i", $id);
            $stOld->execute();
            $old = $stOld->get_result()->fetch_assoc();
            $stOld->close();
            if ($old && !empty($old['file_path'])) {
                $oldAbs = __DIR__ . '/' . $old['file_path'];
                if (is_file($oldAbs)) @unlink($oldAbs);
            }
            $st = $conn->prepare("DELETE FROM bb_invoice_template WHERE id = ?");
            $st->bind_param("i", $id);
            $st->execute();
            $st->close();
        }
        echo json_encode(['ok' => true, 'templates' => pj_get_templates($conn)]);
        exit();
    }

    echo json_encode(['ok' => false, 'msg' => 'Aksi tidak dikenali.']);
    exit();
}

/**
 * Handler POST untuk menambah / menghapus pembayaran pelunasan di halaman detail penjualan.
 */
function pj_handle_pelunasan_post(mysqli $conn, int $idPenjualan, string $redirectUrl): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    $act = $_POST['pelunasan_action'] ?? '';
    if ($act === '') return;

    $userId = (int)($_SESSION['user_id'] ?? 0);

    if ($act === 'tambah_pembayaran' && $idPenjualan > 0) {
        $tgl = !empty($_POST['tanggal_bayar']) ? $_POST['tanggal_bayar'] : date('Y-m-d');
        $jumlah = (float)(pj_norm_num($_POST['jumlah_bayar'] ?? 0) ?? 0);
        $mataUang = strtoupper(trim((string)($_POST['mata_uang_bayar'] ?? 'IDR')));
        $idTpl = pj_norm_int($_POST['id_template_bayar'] ?? '');
        $ket = pj_norm_str($_POST['keterangan_bayar'] ?? '');

        if ($jumlah > 0) {
            // Jenis & status otomatis ditentukan dari sisa tagihan di pj_sync_status_bayar
            $jenis = 'cicilan';
            $st = $conn->prepare("INSERT INTO bb_penjualan_pembayaran (id_penjualan, tanggal_bayar, jumlah, mata_uang, jenis_bayar, id_template, keterangan, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $st->bind_param("isdssisi", $idPenjualan, $tgl, $jumlah, $mataUang, $jenis, $idTpl, $ket, $userId);
            $st->execute();
            $st->close();
            pj_sync_status_bayar($conn, $idPenjualan);
        }
        header("Location: " . $redirectUrl . (strpos($redirectUrl, '?') !== false ? '&' : '?') . "paid=1");
        exit();
    }

    if ($act === 'hapus_pembayaran' && $idPenjualan > 0) {
        $idBayar = (int)($_POST['id_pembayaran'] ?? 0);
        if ($idBayar > 0) {
            $st = $conn->prepare("DELETE FROM bb_penjualan_pembayaran WHERE id = ? AND id_penjualan = ?");
            $st->bind_param("ii", $idBayar, $idPenjualan);
            $st->execute();
            $st->close();
            pj_sync_status_bayar($conn, $idPenjualan);
        }
        header("Location: " . $redirectUrl . (strpos($redirectUrl, '?') !== false ? '&' : '?') . "paid_deleted=1");
        exit();
    }
}

/**
 * Render Modal Template Invoice (Performa Invoice / Commercial Invoice PDF Templates).
 */
function pj_render_template_modal(array $templates, string $ajaxEndpoint): void
{
    ?>
    <div id="modalTemplateInvoice" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-3xl max-h-[90vh] flex flex-col overflow-hidden">
        <div class="px-6 py-4 bg-gray-900 text-white flex items-center justify-between shrink-0">
          <div>
            <h3 class="text-base font-bold flex items-center gap-2">
              <span class="material-symbols-outlined text-yellow-400">description</span>
              <span>Template Invoice Performa Invoice</span>
            </h3>
            <p class="text-xs text-gray-300 mt-0.5">Kelola &amp; preview file template PDF untuk kebutuhan invoice ekspor maupun lokal.</p>
          </div>
          <button type="button" onclick="closeTemplateInvoiceModal()" class="text-gray-400 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>

        <div class="p-6 overflow-y-auto space-y-5 flex-1 text-sm">
          <!-- Form Upload / Edit Template -->
          <form id="formTemplateInvoice" onsubmit="return handleSaveTemplateInvoice(event)" class="bg-gray-50 border border-gray-200 rounded-xl p-4 space-y-3">
            <input type="hidden" name="pj_ajax" value="save_template">
            <input type="hidden" name="id" id="tplEditId" value="0">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">Nama Template <span class="text-red-500">*</span></label>
                <input type="text" name="nama_template" id="tplNamaInput" required placeholder="Contoh: Template PI Export Arab Saudi"
                  class="w-full px-3 py-2 border border-gray-300 bg-white rounded-lg text-sm focus:ring-2 focus:ring-yellow-400 outline-none">
              </div>
              <div>
                <label class="block text-xs font-semibold text-gray-700 mb-1">File PDF <span id="tplFileReqLabel" class="text-red-500">*</span></label>
                <input type="file" name="file_pdf" id="tplFileInput" accept="application/pdf,.pdf"
                  class="w-full px-3 py-1.5 border border-gray-300 bg-white rounded-lg text-xs">
              </div>
            </div>
            <div class="flex items-center justify-end gap-2">
              <button type="button" id="btnCancelEditTemplate" onclick="resetTemplateForm()" class="hidden px-3 py-1.5 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-xs font-semibold">
                Batal Edit
              </button>
              <button type="submit" id="btnSaveTemplate" class="px-4 py-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-lg text-xs font-bold">
                Simpan Template
              </button>
            </div>
          </form>

          <!-- Tabel CRUD Template -->
          <div class="overflow-x-auto border border-gray-200 rounded-xl">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
              <thead class="bg-gray-100 text-gray-700 uppercase">
                <tr>
                  <th class="px-4 py-2.5 text-left">#</th>
                  <th class="px-4 py-2.5 text-left">Nama Template</th>
                  <th class="px-4 py-2.5 text-left">File PDF</th>
                  <th class="px-4 py-2.5 text-center">Aksi</th>
                </tr>
              </thead>
              <tbody id="templateTableBody" class="divide-y divide-gray-100 bg-white"></tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal Preview PDF -->
    <div id="modalPreviewTemplatePdf" class="hidden fixed inset-0 bg-black/60 z-[60] flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl shadow-2xl w-full max-w-4xl h-[85vh] flex flex-col overflow-hidden">
        <div class="px-5 py-3 bg-gray-900 text-white flex items-center justify-between">
          <span id="previewTplTitle" class="font-semibold text-sm">Preview Template PDF</span>
          <button type="button" onclick="document.getElementById('modalPreviewTemplatePdf').classList.add('hidden')" class="text-gray-300 hover:text-white">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>
        <iframe id="previewTplFrame" src="" class="w-full flex-1 border-0 bg-gray-100"></iframe>
      </div>
    </div>

    <script>
      window.__pjTemplates = <?= json_encode($templates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;

      function pjEscHtml(s) {
        const d = document.createElement('div');
        d.textContent = s ?? '';
        return d.innerHTML;
      }

      function openTemplateInvoiceModal() {
        renderTemplateTable();
        document.getElementById('modalTemplateInvoice').classList.remove('hidden');
      }

      function closeTemplateInvoiceModal() {
        document.getElementById('modalTemplateInvoice').classList.add('hidden');
      }

      function resetTemplateForm() {
        document.getElementById('tplEditId').value = '0';
        document.getElementById('tplNamaInput').value = '';
        document.getElementById('tplFileInput').value = '';
        document.getElementById('tplFileReqLabel').classList.remove('hidden');
        document.getElementById('btnCancelEditTemplate').classList.add('hidden');
        document.getElementById('btnSaveTemplate').textContent = 'Simpan Template';
      }

      function startEditTemplate(id, nama) {
        document.getElementById('tplEditId').value = id;
        document.getElementById('tplNamaInput').value = nama;
        document.getElementById('tplFileInput').value = '';
        document.getElementById('tplFileReqLabel').classList.add('hidden');
        document.getElementById('btnCancelEditTemplate').classList.remove('hidden');
        document.getElementById('btnSaveTemplate').textContent = 'Update Template';
      }

      function previewTemplatePdf(url, nama) {
        document.getElementById('previewTplTitle').textContent = 'Preview: ' + (nama || 'Template Invoice');
        document.getElementById('previewTplFrame').src = url;
        document.getElementById('modalPreviewTemplatePdf').classList.remove('hidden');
      }

      function renderTemplateTable() {
        const tbody = document.getElementById('templateTableBody');
        if (!tbody) return;
        const list = window.__pjTemplates || [];
        if (list.length === 0) {
          tbody.innerHTML = '<tr><td colspan="4" class="px-4 py-6 text-center text-gray-400">Belum ada template invoice PDF.</td></tr>';
          return;
        }
        tbody.innerHTML = list.map((t, idx) => `
          <tr class="hover:bg-gray-50">
            <td class="px-4 py-2.5">${idx + 1}</td>
            <td class="px-4 py-2.5 font-semibold text-gray-900">${pjEscHtml(t.nama_template)}</td>
            <td class="px-4 py-2.5 font-mono text-gray-600">${pjEscHtml((t.file_path || '').split('/').pop())}</td>
            <td class="px-4 py-2.5 text-center space-x-1 whitespace-nowrap">
              <button type="button" onclick="previewTemplatePdf('${pjEscHtml(t.file_path)}', '${pjEscHtml(t.nama_template)}')"
                class="px-2.5 py-1 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 rounded font-semibold">Preview</button>
              <button type="button" onclick="startEditTemplate(${t.id}, '${pjEscHtml(t.nama_template)}')"
                class="px-2.5 py-1 bg-yellow-50 hover:bg-yellow-100 text-yellow-800 border border-yellow-200 rounded font-semibold">Edit</button>
              <button type="button" onclick="deleteTemplateItem(${t.id})"
                class="px-2.5 py-1 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded font-semibold">Hapus</button>
            </td>
          </tr>
        `).join('');
      }

      function syncTemplateDropdowns() {
        document.querySelectorAll('select.pj-template-select').forEach(sel => {
          const cur = sel.value;
          const firstOpt = sel.querySelector('option[value=""]') ? '<option value="">-- Built-in System Template --</option>' : '';
          sel.innerHTML = firstOpt + (window.__pjTemplates || []).map(t =>
            `<option value="${t.id}">${pjEscHtml(t.nama_template)}</option>`
          ).join('');
          if (cur) sel.value = cur;
        });
      }

      function handleSaveTemplateInvoice(e) {
        e.preventDefault();
        const form = document.getElementById('formTemplateInvoice');
        const fd = new FormData(form);
        fetch('<?= htmlspecialchars($ajaxEndpoint) ?>', { method: 'POST', body: fd })
          .then(r => r.json())
          .then(res => {
            if (!res || !res.ok) {
              alert((res && res.msg) ? res.msg : 'Gagal menyimpan template.');
              return;
            }
            window.__pjTemplates = res.templates || [];
            resetTemplateForm();
            renderTemplateTable();
            syncTemplateDropdowns();
          })
          .catch(() => alert('Terjadi kesalahan jaringan saat menyimpan template.'));
        return false;
      }

      function deleteTemplateItem(id) {
        if (!confirm('Hapus template invoice ini?')) return;
        const fd = new FormData();
        fd.append('pj_ajax', 'delete_template');
        fd.append('id', id);
        fetch('<?= htmlspecialchars($ajaxEndpoint) ?>', { method: 'POST', body: fd })
          .then(r => r.json())
          .then(res => {
            if (!res || !res.ok) return;
            window.__pjTemplates = res.templates || [];
            renderTemplateTable();
            syncTemplateDropdowns();
          });
      }
    </script>
    <?php
}

/**
 * Render section Pelunasan (DP & Cicilan) di bagian bawah detail Penjualan Export (EN) maupun Lokal (ID).
 */
function pj_render_pelunasan_section(mysqli $conn, array $penjualan, array $templates, bool $isExport, string $actionUrl): void
{
    $idPenjualan = (int)($penjualan['id'] ?? 0);
    if ($idPenjualan <= 0) {
        ?>
        <div class="mt-8 bg-white rounded-2xl shadow-sm border border-gray-200 p-6">
          <h3 class="text-base font-bold text-gray-800 mb-1">
            <?= $isExport ? 'Payment &amp; Installment History (Settlement Table)' : 'Tabel Pelunasan &amp; Riwayat Pembayaran' ?>
          </h3>
          <p class="text-xs text-gray-500">
            <?= $isExport
              ? 'Save the export sale data first to record DP / installment payments and generate billing invoices.'
              : 'Simpan data penjualan terlebih dahulu untuk mencatat DP / cicilan pelunasan dan mencetak invoice.' ?>
          </p>
        </div>
        <?php
        return;
    }

    $summary = pj_sync_status_bayar($conn, $idPenjualan);
    $currency = (string)($penjualan['mata_uang'] ?? ($isExport ? 'USD' : 'IDR'));
    $payments = [];
    $st = $conn->prepare("
        SELECT p.*, t.nama_template, t.file_path AS template_file
        FROM bb_penjualan_pembayaran p
        LEFT JOIN bb_invoice_template t ON t.id = p.id_template
        WHERE p.id_penjualan = ?
        ORDER BY p.tanggal_bayar ASC, p.id ASC
    ");
    $st->bind_param("i", $idPenjualan);
    $st->execute();
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) {
        $payments[] = $r;
    }
    $st->close();

    $printBase = $isExport
        ? ("cetak-performa-invoice.php?id=" . $idPenjualan . "&mode=billing")
        : ("invoice-pdf.php?id=" . $idPenjualan);
    $buktiBase = "cetak-bukti-pembayaran.php?id=" . $idPenjualan;
    $isLunas = ($summary['status_bayar'] === 'lunas');
    $dpAwalVal = (float)($penjualan['dp_awal'] ?? 0);
    $tglInvRef = $penjualan['invoice_date'] ?: ($penjualan['tanggal_pengiriman'] ?: ($penjualan['tanggal_jual'] ?: date('Y-m-d')));
    ?>
    <section class="mt-8 bg-white rounded-2xl shadow-sm border border-gray-200 p-6 space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b pb-4">
        <div>
          <h3 class="text-lg font-bold text-gray-900">
            <?= $isExport ? 'Payment &amp; Installment Settlement (Export)' : 'Tabel Pelunasan &amp; Pembayaran' ?>
          </h3>
          <p class="text-xs text-gray-500 mt-0.5">
            <?= $isExport
              ? 'Record payments automatically as installment or settled when balance hits zero, and print payment receipts or billing invoices.'
              : 'Setiap nominal pembayaran otomatis tercatat sebagai Cicilan dan menjadi Lunas saat sisa tagihan menjadi Rp 0.' ?>
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <select id="pelunasanTemplateSelect" class="pj-template-select border border-gray-300 rounded-lg px-3 py-2 text-xs bg-white">
            <option value=""><?= $isExport ? '-- Built-in Commercial Invoice --' : '-- Built-in Invoice Lokal --' ?></option>
            <?php foreach ($templates as $tpl): ?>
              <option value="<?= (int)$tpl['id'] ?>" <?= ((int)($penjualan['id_template'] ?? 0) === (int)$tpl['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($tpl['nama_template']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if ($summary['total_bayar'] > 0 || $isLunas): ?>
            <button type="button" onclick="printBuktiPembayaran(0, '')"
              class="inline-flex items-center gap-1.5 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-bold transition">
              <span class="material-symbols-outlined text-sm">receipt_long</span>
              <span><?= $isExport ? 'Print Payment Receipt' : 'Cetak Bukti Pembayaran' ?></span>
            </button>
          <?php endif; ?>
          <?php if (!$isLunas): ?>
            <button type="button" onclick="printPelunasanInvoice()"
              class="inline-flex items-center gap-1.5 px-4 py-2 bg-gray-900 hover:bg-gray-800 text-yellow-400 rounded-lg text-xs font-bold transition">
              <span class="material-symbols-outlined text-sm">print</span>
              <span><?= $isExport ? 'Print Billing Invoice' : 'Cetak Invoice Penagihan' ?></span>
            </button>
          <?php endif; ?>
        </div>
      </div>

      <!-- Ringkasan Tagihan -->
      <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 text-xs">
        <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
          <div class="text-gray-500"><?= $isExport ? 'Total Amount' : 'Total Tagihan' ?></div>
          <div class="text-base font-bold text-gray-900 mt-0.5 font-mono"><?= pj_format_money($summary['total_tagihan'], $currency) ?></div>
        </div>
        <div class="p-3.5 rounded-xl bg-blue-50 border border-blue-200">
          <?php $dpPctCard = ($summary['total_tagihan'] > 0 && $dpAwalVal > 0) ? (' (' . (int)round(($dpAwalVal / $summary['total_tagihan']) * 100) . '%)') : ''; ?>
          <div class="text-blue-700"><?= ($isExport ? 'Initial DP' : 'DP Awal') . $dpPctCard ?></div>
          <div class="text-base font-bold text-blue-900 mt-0.5 font-mono"><?= pj_format_money($dpAwalVal, $currency) ?></div>
        </div>
        <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200">
          <div class="text-emerald-700"><?= $isExport ? 'Total Paid' : 'Total Terbayar' ?></div>
          <div class="text-base font-bold text-emerald-900 mt-0.5 font-mono"><?= pj_format_money($summary['total_bayar'], $currency) ?></div>
        </div>
        <div class="p-3.5 rounded-xl <?= $isLunas ? 'bg-green-100 border-green-300' : 'bg-amber-50 border-amber-200' ?> border">
          <div class="<?= $isLunas ? 'text-green-800' : 'text-amber-800' ?>">
            <?= $isExport ? 'Remaining Balance' : 'Sisa Tagihan' ?>
          </div>
          <div class="text-base font-bold mt-0.5 font-mono <?= $isLunas ? 'text-green-900' : 'text-amber-900' ?>">
            <?= $isLunas
              ? ($isExport ? 'PAID / SETTLED' : 'LUNAS')
              : pj_format_money($summary['sisa_tagihan'], $currency) ?>
          </div>
        </div>
      </div>

      <!-- Form Tambah Pembayaran (Tanpa Jenis Bayar: otomatis Cicilan / Lunas saat sisa = 0) -->
      <form method="POST" action="<?= htmlspecialchars($actionUrl) ?>" class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end bg-gray-50 p-4 rounded-xl border border-gray-200">
        <input type="hidden" name="pelunasan_action" value="tambah_pembayaran">
        <input type="hidden" name="mata_uang_bayar" value="<?= htmlspecialchars($currency) ?>">
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1"><?= $isExport ? 'Payment Date' : 'Tanggal Bayar' ?></label>
          <input type="date" name="tanggal_bayar" value="<?= date('Y-m-d') ?>" required class="w-full px-3 py-2 border border-gray-300 bg-white rounded-lg text-xs">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1"><?= $isExport ? 'Payment Amount (' . htmlspecialchars($currency) . ')' : 'Nominal Bayar (' . htmlspecialchars($currency) . ')' ?></label>
          <input type="text" inputmode="decimal" name="jumlah_bayar" required placeholder="0"
            class="pj-num-input w-full px-3 py-2 border border-gray-300 bg-white rounded-lg text-xs font-mono">
        </div>
        <div>
          <label class="block text-xs font-semibold text-gray-700 mb-1"><?= $isExport ? 'Remarks' : 'Keterangan' ?></label>
          <input type="text" name="keterangan_bayar" placeholder="<?= $isExport ? 'Swift ref / notes' : 'Bukti transfer / catatan' ?>"
            class="w-full px-3 py-2 border border-gray-300 bg-white rounded-lg text-xs">
        </div>
        <div>
          <button type="submit" class="w-full px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition">
            + <?= $isExport ? 'Record Payment' : 'Tambah Pembayaran' ?>
          </button>
        </div>
      </form>

      <!-- Tabel Riwayat Pembayaran -->
      <div class="overflow-x-auto border border-gray-200 rounded-xl">
        <table class="min-w-full divide-y divide-gray-200 text-xs">
          <thead class="bg-gray-100 text-gray-700 uppercase">
            <tr>
              <th class="px-4 py-2.5 text-left">#</th>
              <th class="px-4 py-2.5 text-left"><?= $isExport ? 'Date' : 'Tanggal' ?></th>
              <th class="px-4 py-2.5 text-right"><?= $isExport ? 'Amount' : 'Nominal' ?></th>
              <th class="px-4 py-2.5 text-left"><?= $isExport ? 'Notes' : 'Keterangan' ?></th>
              <th class="px-4 py-2.5 text-center">Status</th>
              <th class="px-4 py-2.5 text-center"><?= $isExport ? 'Action' : 'Aksi' ?></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 bg-white">
            <?php if ($dpAwalVal <= 0 && empty($payments)): ?>
              <tr>
                <td colspan="6" class="px-4 py-5 text-center text-gray-400">
                  <?= $isExport ? 'No payment recorded yet.' : 'Belum ada catatan pembayaran / cicilan.' ?>
                </td>
              </tr>
            <?php else: ?>
              <?php
              $rowNo = 1;
              if ($dpAwalVal > 0):
                $dpIsLunas = ($summary['total_tagihan'] > 0 && $dpAwalVal >= ($summary['total_tagihan'] - 0.01));
              ?>
                <tr class="hover:bg-gray-50 bg-blue-50/30">
                  <td class="px-4 py-2.5"><?= $rowNo++ ?></td>
                  <td class="px-4 py-2.5"><?= date('d/m/Y', strtotime($tglInvRef)) ?></td>
                  <td class="px-4 py-2.5 text-right font-mono font-bold text-blue-700"><?= pj_format_money($dpAwalVal, $currency) ?></td>
                  <td class="px-4 py-2.5 text-gray-700"><?= $isExport ? 'Initial Down Payment (DP)' : 'DP Awal' ?></td>
                  <td class="px-4 py-2.5 text-center">
                    <?php if ($dpIsLunas): ?>
                      <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-green-100 text-green-800">Lunas</span>
                    <?php else: ?>
                      <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">Cicilan</span>
                    <?php endif; ?>
                  </td>
                  <td class="px-4 py-2.5 text-center">
                    <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                      <button type="button" onclick="printBuktiPembayaran(0, 'dp')"
                        class="px-2.5 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded font-semibold">
                        <?= $isExport ? 'Payment Receipt' : 'Bukti Pembayaran' ?>
                      </button>
                      <?php if (!$isLunas): ?>
                        <button type="button" onclick="printPelunasanInvoice()"
                          class="px-2.5 py-1 bg-gray-800 hover:bg-gray-900 text-yellow-400 rounded font-semibold">
                          <?= $isExport ? 'Billing Invoice' : 'Invoice Penagihan' ?>
                        </button>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endif; ?>
              <?php foreach ($payments as $pay):
                $payStatus = (($pay['status'] ?? '') === 'lunas' || ($pay['jenis_bayar'] ?? '') === 'pelunasan') ? 'lunas' : 'cicilan';
              ?>
                <tr class="hover:bg-gray-50">
                  <td class="px-4 py-2.5"><?= $rowNo++ ?></td>
                  <td class="px-4 py-2.5"><?= date('d/m/Y', strtotime($pay['tanggal_bayar'])) ?></td>
                  <td class="px-4 py-2.5 text-right font-mono font-bold text-emerald-700"><?= pj_format_money((float)$pay['jumlah'], $pay['mata_uang'] ?: $currency) ?></td>
                  <td class="px-4 py-2.5 text-gray-600"><?= htmlspecialchars($pay['keterangan'] ?: '-') ?></td>
                  <td class="px-4 py-2.5 text-center">
                    <?php if ($payStatus === 'lunas'): ?>
                      <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-green-100 text-green-800">Lunas</span>
                    <?php else: ?>
                      <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800">Cicilan</span>
                    <?php endif; ?>
                  </td>
                  <td class="px-4 py-2.5 text-center">
                    <div class="inline-flex flex-wrap items-center justify-center gap-1.5">
                      <button type="button" onclick="printBuktiPembayaran(<?= (int)$pay['id'] ?>, '')"
                        class="px-2.5 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 rounded font-semibold">
                        <?= $isExport ? 'Payment Receipt' : 'Bukti Pembayaran' ?>
                      </button>
                      <?php if (!$isLunas): ?>
                        <button type="button" onclick="printPelunasanInvoice()"
                          class="px-2.5 py-1 bg-gray-800 hover:bg-gray-900 text-yellow-400 rounded font-semibold">
                          <?= $isExport ? 'Billing Invoice' : 'Invoice Penagihan' ?>
                        </button>
                      <?php endif; ?>
                      <form method="POST" action="<?= htmlspecialchars($actionUrl) ?>" onsubmit="return confirm('<?= $isExport ? 'Delete this payment record?' : 'Hapus catatan pembayaran ini?' ?>')" class="inline">
                        <input type="hidden" name="pelunasan_action" value="hapus_pembayaran">
                        <input type="hidden" name="id_pembayaran" value="<?= (int)$pay['id'] ?>">
                        <button type="submit" class="px-2.5 py-1 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded font-semibold">
                          <?= $isExport ? 'Delete' : 'Hapus' ?>
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <script>
      function printPelunasanInvoice() {
        const tplId = document.getElementById('pelunasanTemplateSelect')?.value || '';
        window.open('<?= $printBase ?>' + (tplId ? ('&template_id=' + encodeURIComponent(tplId)) : ''), '_blank');
      }

      function printBuktiPembayaran(paymentId, type) {
        const tplId = document.getElementById('pelunasanTemplateSelect')?.value || '';
        let url = '<?= $buktiBase ?>';
        if (paymentId) url += '&payment_id=' + encodeURIComponent(paymentId);
        if (type) url += '&type=' + encodeURIComponent(type);
        if (tplId) url += '&template_id=' + encodeURIComponent(tplId);
        window.open(url, '_blank');
      }
    </script>
    <?php
}

/**
 * Ambil daftar biaya lainnya (bb_pengeluaran) milik satu transaksi penjualan.
 */
function pj_get_pengeluaran_by_penjualan(mysqli $conn, int $idPenjualan): array
{
    if ($idPenjualan <= 0) return [];
    $rows = [];
    $st = $conn->prepare("SELECT id, deskripsi_exp, biaya_exp, tanggal_exp, catatan_exp FROM bb_pengeluaran WHERE id_penjualan = ? ORDER BY id ASC");
    if ($st) {
        $st->bind_param("i", $idPenjualan);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $st->close();
    }
    return $rows;
}

/**
 * Ekstrak & hitung total array input biaya lainnya dari POST.
 *
 * @return array{items: array<int, array{deskripsi: string, biaya: float, tanggal: string, catatan: string}>, total: float}
 */
function pj_extract_pengeluaran_post(array $post): array
{
    $deskList = $post['exp_deskripsi'] ?? [];
    $biayaList = $post['exp_biaya'] ?? [];
    $tglList = $post['exp_tanggal'] ?? [];
    $catList = $post['exp_catatan'] ?? [];

    $items = [];
    $total = 0.0;
    if (!is_array($deskList)) $deskList = [];
    foreach ($deskList as $i => $dRaw) {
        $desk = trim((string)$dRaw);
        $biaya = (float)(pj_norm_num($biayaList[$i] ?? 0) ?? 0);
        $tgl = trim((string)($tglList[$i] ?? ''));
        $tglValid = ($tgl !== '') ? $tgl : date('Y-m-d');
        $cat = trim((string)($catList[$i] ?? ''));

        if ($desk === '' && $biaya <= 0) {
            continue;
        }
        $items[] = [
            'deskripsi' => $desk !== '' ? $desk : 'Biaya Lainnya',
            'biaya' => round(max(0.0, $biaya), 2),
            'tanggal' => $tglValid,
            'catatan' => $cat,
        ];
        $total += max(0.0, $biaya);
    }

    return [
        'items' => $items,
        'total' => round($total, 2),
    ];
}

/**
 * Sinkronkan item biaya lainnya ke bb_pengeluaran untuk id_penjualan terkait.
 */
function pj_save_pengeluaran(mysqli $conn, int $idPenjualan, array $items): void
{
    if ($idPenjualan <= 0) return;
    $stDel = $conn->prepare("DELETE FROM bb_pengeluaran WHERE id_penjualan = ?");
    if ($stDel) {
        $stDel->bind_param("i", $idPenjualan);
        $stDel->execute();
        $stDel->close();
    }

    if (empty($items)) return;
    $stIns = $conn->prepare("INSERT INTO bb_pengeluaran (id_penjualan, deskripsi_exp, biaya_exp, tanggal_exp, catatan_exp) VALUES (?, ?, ?, ?, ?)");
    if ($stIns) {
        foreach ($items as $it) {
            $d = (string)$it['deskripsi'];
            $b = (float)$it['biaya'];
            $t = (string)$it['tanggal'];
            $c = (string)$it['catatan'];
            $stIns->bind_param("isdss", $idPenjualan, $d, $b, $t, $c);
            $stIns->execute();
        }
        $stIns->close();
    }
}

/**
 * Hitung pembebanan biaya lainnya ke HPP (mengacu Jumlah Dikirim, atau Jumlah Tiba jika sudah terisi)
 * dan Profit Bersih penjualan.
 */
function pj_compute_hpp_and_profit(
    ?float $qtyDikirim,
    ?float $qtyTiba,
    ?float $hppAwal,
    float $totalBiayaLainnya,
    ?float $totalPenjualan,
    string $mataUang = 'IDR',
    ?float $kursIdr = null
): array {
    $qKirim = ($qtyDikirim !== null && $qtyDikirim > 0) ? (float)$qtyDikirim : 0.0;
    $qTiba = ($qtyTiba !== null && $qtyTiba > 0) ? (float)$qtyTiba : 0.0;
    $qtyBasis = ($qTiba > 0) ? $qTiba : $qKirim;
    $qtyKeluar = $qtyBasis;
    $basisLabel = ($qTiba > 0) ? 'Jumlah Tiba' : 'Jumlah Dikirim';

    $hppBase = (float)($hppAwal ?? 0.0);
    $modalBahan = round($qtyBasis * $hppBase, 2);
    $totalHppBeban = round($modalBahan + max(0.0, $totalBiayaLainnya), 2);
    $hppEffektif = ($qtyBasis > 0) ? round($totalHppBeban / $qtyBasis, 2) : $hppBase;

    $cur = strtoupper(trim($mataUang ?: 'IDR'));
    $revenueIdr = null;
    if ($totalPenjualan !== null) {
        if ($cur === 'IDR') {
            $revenueIdr = (float)$totalPenjualan;
        } elseif ($kursIdr !== null && $kursIdr > 0) {
            $revenueIdr = round((float)$totalPenjualan * (float)$kursIdr, 2);
        }
    }
    $profitBersih = ($revenueIdr !== null) ? round($revenueIdr - $totalHppBeban, 2) : null;

    return [
        'qty_keluar' => $qtyKeluar,
        'qty_basis' => $qtyBasis,
        'basis_label' => $basisLabel,
        'modal_bahan' => $modalBahan,
        'total_biaya_lainnya' => round(max(0.0, $totalBiayaLainnya), 2),
        'total_hpp_beban' => $totalHppBeban,
        'hpp_effektif' => $hppEffektif,
        'revenue_idr' => $revenueIdr,
        'profit_bersih' => $profitBersih,
    ];
}

/**
 * Render blok input multiple "Biaya Lainnya" beserta keterangan pengeluaran (biaya muat/bongkar, pengiriman, dll).
 */
function pj_render_biaya_lainnya_section(array $items, string $onChangeCallback = 'recalcSaleSummary'): void
{
    if (empty($items)) {
        $items = [['deskripsi_exp' => '', 'biaya_exp' => '', 'tanggal_exp' => date('Y-m-d'), 'catatan_exp' => '']];
    }
    ?>
    <div class="p-4 rounded-xl bg-amber-50/50 border border-amber-200 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h3 class="text-xs font-bold uppercase tracking-wider text-amber-900 flex items-center gap-1.5">
            <span class="material-symbols-outlined text-base text-amber-600">receipt_long</span>
            <span>Biaya Lainnya (Beban HPP Penjualan)</span>
          </h3>
          <p class="text-[11px] text-amber-800/80 mt-0.5">
            Catat biaya tambahan seperti biaya muat/bongkar, biaya pengiriman, buruh, dokumen, dll. Otomatis dibebankan ke HPP (mengacu Jumlah Dikirim atau Jumlah Tiba).
          </p>
        </div>
        <button type="button" onclick="addPjExpenseRow()"
          class="inline-flex items-center gap-1 px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-bold shadow-xs transition">
          <span class="material-symbols-outlined text-sm">add</span>
          <span>Tambah Biaya Lainnya</span>
        </button>
      </div>

      <datalist id="pjExpensePresetList">
        <option value="Biaya Muat / Bongkar"></option>
        <option value="Biaya Pengiriman / Ekspedisi"></option>
        <option value="Biaya Trucking Pelabuhan"></option>
        <option value="Biaya Karantina / Fumigasi"></option>
        <option value="Biaya Dokumen / COO"></option>
        <option value="Biaya Buruh / Tenaga Kerja"></option>
        <option value="Biaya Lain-lain"></option>
      </datalist>

      <div id="pjExpenseRowsContainer" class="space-y-2.5">
        <?php foreach ($items as $it): ?>
          <div class="pj-expense-row grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end bg-white p-3 rounded-xl border border-amber-200/80">
            <div class="md:col-span-4">
              <label class="block text-[11px] font-semibold text-gray-700 mb-1">Keterangan Pengeluaran</label>
              <input type="text" name="exp_deskripsi[]" list="pjExpensePresetList"
                value="<?= htmlspecialchars((string)($it['deskripsi_exp'] ?? '')) ?>"
                placeholder="Misal: Biaya Muat / Bongkar, Pengiriman"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-400 outline-none">
            </div>
            <div class="md:col-span-3">
              <label class="block text-[11px] font-semibold text-gray-700 mb-1">Nominal Biaya (Rp)</label>
              <input type="text" inputmode="decimal" name="exp_biaya[]"
                oninput="pjHandleExpenseChange()"
                value="<?= ($it['biaya_exp'] !== '' && $it['biaya_exp'] !== null && (float)$it['biaya_exp'] > 0) ? htmlspecialchars(pj_format_input_num($it['biaya_exp'], 2)) : '' ?>"
                placeholder="Contoh: 1.500.000"
                class="pj-num-input pj-exp-amount w-full px-3 py-2 border border-gray-300 rounded-lg text-xs font-mono focus:ring-2 focus:ring-amber-400 outline-none">
            </div>
            <div class="md:col-span-2">
              <label class="block text-[11px] font-semibold text-gray-700 mb-1">Tanggal</label>
              <input type="date" name="exp_tanggal[]"
                value="<?= htmlspecialchars((string)(!empty($it['tanggal_exp']) ? $it['tanggal_exp'] : date('Y-m-d'))) ?>"
                class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs">
            </div>
            <div class="md:col-span-2">
              <label class="block text-[11px] font-semibold text-gray-700 mb-1">Catatan</label>
              <input type="text" name="exp_catatan[]"
                value="<?= htmlspecialchars((string)($it['catatan_exp'] ?? '')) ?>"
                placeholder="Opsional"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
            </div>
            <div class="md:col-span-1 flex justify-end">
              <button type="button" onclick="removePjExpenseRow(this)"
                class="px-2.5 py-2 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-bold"
                title="Hapus baris pengeluaran">
                <span class="material-symbols-outlined text-sm leading-none">delete</span>
              </button>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="flex items-center justify-between pt-1 text-xs text-amber-900">
        <span>Total Biaya Lainnya:</span>
        <strong id="pjTotalBiayaLainnyaLabel" class="font-mono text-sm">Rp 0</strong>
      </div>
    </div>

    <script>
      function pjHandleExpenseChange() {
        if (typeof window['<?= htmlspecialchars($onChangeCallback) ?>'] === 'function') {
          window['<?= htmlspecialchars($onChangeCallback) ?>']();
        }
      }

      function addPjExpenseRow() {
        const wrap = document.getElementById('pjExpenseRowsContainer');
        if (!wrap) return;
        const today = new Date().toISOString().slice(0, 10);
        const div = document.createElement('div');
        div.className = 'pj-expense-row grid grid-cols-1 md:grid-cols-12 gap-2.5 items-end bg-white p-3 rounded-xl border border-amber-200/80';
        div.innerHTML = `
          <div class="md:col-span-4">
            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Keterangan Pengeluaran</label>
            <input type="text" name="exp_deskripsi[]" list="pjExpensePresetList" placeholder="Misal: Biaya Muat / Bongkar, Pengiriman"
              class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-amber-400 outline-none">
          </div>
          <div class="md:col-span-3">
            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Nominal Biaya (Rp)</label>
            <input type="text" inputmode="decimal" name="exp_biaya[]" oninput="pjHandleExpenseChange()" placeholder="Contoh: 1.500.000"
              class="pj-num-input pj-exp-amount w-full px-3 py-2 border border-gray-300 rounded-lg text-xs font-mono focus:ring-2 focus:ring-amber-400 outline-none">
          </div>
          <div class="md:col-span-2">
            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Tanggal</label>
            <input type="date" name="exp_tanggal[]" value="${today}" class="w-full px-2.5 py-2 border border-gray-300 rounded-lg text-xs">
          </div>
          <div class="md:col-span-2">
            <label class="block text-[11px] font-semibold text-gray-700 mb-1">Catatan</label>
            <input type="text" name="exp_catatan[]" placeholder="Opsional" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-xs">
          </div>
          <div class="md:col-span-1 flex justify-end">
            <button type="button" onclick="removePjExpenseRow(this)"
              class="px-2.5 py-2 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded-lg text-xs font-bold"
              title="Hapus baris pengeluaran">
              <span class="material-symbols-outlined text-sm leading-none">delete</span>
            </button>
          </div>
        `;
        wrap.appendChild(div);
      }

      function removePjExpenseRow(btn) {
        const wrap = document.getElementById('pjExpenseRowsContainer');
        const row = btn.closest('.pj-expense-row');
        if (!wrap || !row) return;
        if (wrap.querySelectorAll('.pj-expense-row').length <= 1) {
          row.querySelectorAll('input').forEach(inp => {
            if (inp.type !== 'date') inp.value = '';
          });
        } else {
          row.remove();
        }
        pjHandleExpenseChange();
      }

      function pjSumExpenseAmounts() {
        let sum = 0;
        document.querySelectorAll('.pj-exp-amount').forEach(inp => {
          sum += pjParseNum(inp.value || '0');
        });
        const lbl = document.getElementById('pjTotalBiayaLainnyaLabel');
        if (lbl) lbl.textContent = 'Rp ' + pjFormatNum(Math.round(sum), 2);
        return sum;
      }
    </script>
    <?php
}

/**
 * Render kartu Ringkasan HPP Terbeban & Profit Bersih secara live di Detail Penjualan.
 */
function pj_render_profit_summary_section(bool $isExport = false): void
{
    ?>
    <div class="p-4 rounded-xl bg-emerald-50/70 border border-emerald-200 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-emerald-200 pb-2">
        <div class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-emerald-900">
          <span class="material-symbols-outlined text-base text-emerald-700">monitoring</span>
          <span>Ringkasan Pembebanan HPP &amp; Profit Bersih</span>
        </div>
        <span id="pjSummaryBasisBadge" class="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-white border border-emerald-300 text-emerald-800">
          Basis Pembebanan HPP: -
        </span>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 text-xs">
        <div class="bg-white p-3 rounded-xl border border-emerald-100">
          <div class="text-gray-500">Modal Bahan (Qty &times; HPP Awal)</div>
          <div id="pjSumModalBahan" class="text-sm font-bold text-gray-900 font-mono mt-1">Rp 0</div>
          <div id="pjSumHppAwalSub" class="text-[11px] text-gray-400 mt-0.5">HPP awal: -</div>
        </div>

        <div class="bg-white p-3 rounded-xl border border-emerald-100">
          <div class="text-gray-500">Total Biaya Lainnya</div>
          <div id="pjSumBiayaLain" class="text-sm font-bold text-amber-700 font-mono mt-1">+ Rp 0</div>
          <div class="text-[11px] text-gray-400 mt-0.5">Muat, kirim, dll.</div>
        </div>

        <div class="bg-white p-3 rounded-xl border border-emerald-100">
          <div class="text-gray-500">HPP Efektif (Setelah Beban)</div>
          <div id="pjSumHppEffektif" class="text-sm font-bold text-indigo-800 font-mono mt-1">Rp 0 / Kg</div>
          <div id="pjSumTotalBeban" class="text-[11px] text-gray-500 mt-0.5">Total Beban: Rp 0</div>
        </div>

        <div class="bg-white p-3 rounded-xl border border-emerald-100">
          <div class="text-gray-500">Pendapatan Penjualan</div>
          <div id="pjSumPendapatan" class="text-sm font-bold text-gray-900 font-mono mt-1">Rp 0</div>
          <div id="pjSumPendapatanSub" class="text-[11px] text-gray-500 mt-0.5"><?= $isExport ? 'Gunakan kurs IDR di bawah bila valuta asing' : 'Mengacu qty jual aktif' ?></div>
        </div>

        <div id="pjSumProfitCard" class="bg-white p-3 rounded-xl border-2 border-emerald-300">
          <div class="text-gray-600 font-semibold">Profit Bersih</div>
          <div id="pjSumProfitBersih" class="text-base font-extrabold text-emerald-700 font-mono mt-1">Rp 0</div>
          <div id="pjSumProfitNote" class="text-[11px] text-emerald-700 mt-0.5">Margin: 0%</div>
        </div>
      </div>
    </div>

    <script>
      function pjUpdateProfitSummaryUI(cfg) {
        const qKirim = Math.max(0, Number(cfg.qtyDikirim || 0));
        const qTiba = Math.max(0, Number(cfg.qtyTiba || 0));
        const qBasis = qTiba > 0 ? qTiba : qKirim;
        const basisLabel = qTiba > 0
          ? `Basis HPP: Jumlah Tiba (${pjFormatNum(qTiba)} ${cfg.satuan || 'Kg'})`
          : (qKirim > 0 ? `Basis HPP: Jumlah Dikirim (${pjFormatNum(qKirim)} ${cfg.satuan || 'Kg'})` : 'Basis Pembebanan HPP: -');

        const hppAwal = Math.max(0, Number(cfg.hppAwal || 0));
        const biayaLain = Math.max(0, pjSumExpenseAmounts());
        const modalBahan = qBasis * hppAwal;
        const totalBeban = modalBahan + biayaLain;
        const hppEffektif = qBasis > 0 ? (totalBeban / qBasis) : hppAwal;

        const currency = (cfg.currency || 'IDR').toUpperCase();
        const totalJual = Math.max(0, Number(cfg.totalPenjualan || 0));
        const kurs = Math.max(0, Number(cfg.kursIdr || 0));
        let revIdr = null;
        if (currency === 'IDR') {
          revIdr = totalJual;
        } else if (kurs > 0) {
          revIdr = totalJual * kurs;
        }

        const setTxt = (id, t) => { const el = document.getElementById(id); if (el) el.textContent = t; };
        setTxt('pjSummaryBasisBadge', basisLabel);
        setTxt('pjSumModalBahan', 'Rp ' + pjFormatNum(Math.round(modalBahan), 0));
        setTxt('pjSumHppAwalSub', `HPP awal: Rp ${pjFormatNum(hppAwal, 2)} / ${cfg.satuan || 'Kg'}`);
        setTxt('pjSumBiayaLain', '+ Rp ' + pjFormatNum(Math.round(biayaLain), 0));
        setTxt('pjSumHppEffektif', `Rp ${pjFormatNum(hppEffektif, 2)} / ${cfg.satuan || 'Kg'}`);
        setTxt('pjSumTotalBeban', 'Total Beban: Rp ' + pjFormatNum(Math.round(totalBeban), 0));

        if (currency === 'IDR') {
          setTxt('pjSumPendapatan', 'Rp ' + pjFormatNum(Math.round(totalJual), 0));
          setTxt('pjSumPendapatanSub', qTiba > 0 ? 'Acuan: Jumlah Tiba' : 'Acuan: Jumlah Dikirim');
        } else {
          setTxt('pjSumPendapatan', `${currency} ${pjFormatNum(totalJual, 2)}`);
          setTxt('pjSumPendapatanSub', revIdr !== null ? (`≈ Rp ${pjFormatNum(Math.round(revIdr), 0)} (Kurs ${pjFormatNum(kurs, 0)})`) : 'Isi Kurs IDR untuk hitung Profit Bersih');
        }

        const profitEl = document.getElementById('pjSumProfitBersih');
        const noteEl = document.getElementById('pjSumProfitNote');
        const cardEl = document.getElementById('pjSumProfitCard');
        if (revIdr === null) {
          if (profitEl) {
            profitEl.textContent = '-';
            profitEl.className = 'text-base font-extrabold text-gray-500 font-mono mt-1';
          }
          if (noteEl) {
            noteEl.textContent = 'Menunggu Kurs IDR';
            noteEl.className = 'text-[11px] text-gray-500 mt-0.5';
          }
          if (cardEl) {
            cardEl.className = 'bg-white p-3 rounded-xl border-2 border-gray-300';
          }
          return;
        }

        const profit = revIdr - totalBeban;
        const marginPct = revIdr > 0 ? ((profit / revIdr) * 100) : 0;
        const isPos = profit >= 0;
        if (profitEl) {
          profitEl.textContent = (isPos ? '' : '-') + 'Rp ' + pjFormatNum(Math.round(Math.abs(profit)), 0);
          profitEl.className = 'text-base font-extrabold font-mono mt-1 ' + (isPos ? 'text-emerald-700' : 'text-red-700');
        }
        if (noteEl) {
          noteEl.textContent = `Margin: ${marginPct.toFixed(1).replace('.', ',')}% (Pendapatan - Total Beban HPP)`;
          noteEl.className = 'text-[11px] mt-0.5 ' + (isPos ? 'text-emerald-700' : 'text-red-700');
        }
        if (cardEl) {
          cardEl.className = 'bg-white p-3 rounded-xl border-2 ' + (isPos ? 'border-emerald-300' : 'border-red-300');
        }
      }
    </script>
    <?php
}
