<?php
/**
 * Shared helpers for Sistem Data Staff, Penggajian & Tracking Kasbon.
 * Selalu menggunakan get_conn1() (yossinor_db) agar data sinkron antara Fayyfir 1 dan Fayyfir 2.
 */

if (!function_exists('staff_ensure_schema_columns')) {
    /**
     * Pastikan kolom-kolom baru (lembur, kontainer, potongan kasbon, jadwal gaji) tersedia di database hosting.
     * Dijalankan sekali per session dan aman terhadap keterbatasan privilege.
     */
    function staff_ensure_schema_columns(mysqli $db): void
    {
        static $checkedThisReq = false;
        if ($checkedThisReq) return;
        $checkedThisReq = true;

        $hasSession = (session_status() === PHP_SESSION_ACTIVE);
        if ($hasSession && !empty($_SESSION['staff_schema_v5_ok'])) {
            return;
        }

        try {
            $ensureCols = function (string $table, array $colDefs) use ($db): void {
                $existing = [];
                $res = $db->query("SHOW COLUMNS FROM `{$table}`");
                if (!$res) return;
                while ($r = $res->fetch_assoc()) {
                    $existing[strtolower((string)$r['Field'])] = true;
                }
                foreach ($colDefs as $col => $ddl) {
                    if (!isset($existing[strtolower($col)])) {
                        $db->query("ALTER TABLE `{$table}` ADD COLUMN {$ddl}");
                    }
                }
            };

            $ensureCols('staff', [
                'jadwal_tanggal' => "`jadwal_tanggal` TINYINT DEFAULT NULL AFTER `jadwal_gaji`",
                'jadwal_jam' => "`jadwal_jam` TIME DEFAULT NULL AFTER `jadwal_tanggal`",
            ]);

            $ensureCols('staff_gaji', [
                'is_gaji_pokok_custom' => "`is_gaji_pokok_custom` TINYINT(1) NOT NULL DEFAULT 0 AFTER `gaji_pokok`",
                'lembur_jam' => "`lembur_jam` DECIMAL(8,2) NOT NULL DEFAULT 0.00 AFTER `is_gaji_pokok_custom`",
                'lembur_tarif' => "`lembur_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `lembur_jam`",
                'lembur_total' => "`lembur_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `lembur_tarif`",
                'kontainer_ukuran' => "`kontainer_ukuran` ENUM('20','40') NOT NULL DEFAULT '20' AFTER `lembur_total`",
                'kontainer_jumlah' => "`kontainer_jumlah` INT NOT NULL DEFAULT 0 AFTER `kontainer_ukuran`",
                'kontainer_tarif' => "`kontainer_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_jumlah`",
                'kontainer_total' => "`kontainer_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_tarif`",
                'kontainer_20_jumlah' => "`kontainer_20_jumlah` INT NOT NULL DEFAULT 0 AFTER `kontainer_total`",
                'kontainer_20_tarif' => "`kontainer_20_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_20_jumlah`",
                'kontainer_20_total' => "`kontainer_20_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_20_tarif`",
                'kontainer_40_jumlah' => "`kontainer_40_jumlah` INT NOT NULL DEFAULT 0 AFTER `kontainer_20_total`",
                'kontainer_40_tarif' => "`kontainer_40_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_40_jumlah`",
                'kontainer_40_total' => "`kontainer_40_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `kontainer_40_tarif`",
                'potongan_kasbon' => "`potongan_kasbon` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `total_tambahan`",
            ]);

            $ensureCols('staff_kasbon_riwayat', [
                'bulan_gaji' => "`bulan_gaji` TINYINT DEFAULT NULL AFTER `keterangan`",
                'tahun_gaji' => "`tahun_gaji` SMALLINT DEFAULT NULL AFTER `bulan_gaji`",
            ]);

            if ($hasSession) {
                $_SESSION['staff_schema_v5_ok'] = true;
            }
        } catch (\Throwable $e) {
            // Abaikan bila gagal agar halaman tetap tampil
        }
    }
}

if (!function_exists('staff_json_encode')) {
    /**
     * Encode JSON aman untuk disematkan ke tag <script>.
     */
    function staff_json_encode($val, string $fallback = '{}'): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $json = @json_encode($val, $flags);
        return ($json === false || $json === null) ? $fallback : $json;
    }
}

if (!function_exists('staff_get_db')) {
    function staff_get_db(): mysqli
    {
        static $charsetInit = false;
        if (function_exists('get_conn1')) {
            $db = get_conn1();
        } else {
            global $conn;
            $db = $conn;
        }
        if ($db instanceof mysqli && !$db->connect_error) {
            if (!$charsetInit) {
                $charsetInit = true;
                try {
                    @$db->set_charset('utf8mb4');
                } catch (\Throwable $e) {
                }
            }
            staff_ensure_schema_columns($db);
        }
        return $db;
    }
}

if (!function_exists('staff_unformat_num')) {
    function staff_unformat_num($val): float
    {
        $str = trim((string)($val ?? '0'));
        if ($str === '') return 0.0;
        // Hapus pemisah ribuan titik dan spasi, normalisasi koma ke titik desimal
        $str = str_replace(['Rp', 'rp', ' ', '.'], '', $str);
        $str = str_replace(',', '.', $str);
        return max(0.0, (float)$str);
    }
}

if (!function_exists('staff_format_num')) {
    function staff_format_num($val): string
    {
        return number_format((float)$val, 0, ',', '.');
    }
}

if (!function_exists('staff_format_rp')) {
    function staff_format_rp($val): string
    {
        return 'Rp ' . number_format((float)$val, 0, ',', '.');
    }
}

if (!function_exists('staff_bulan_list')) {
    function staff_bulan_list(): array
    {
        return [
            1  => 'Januari',
            2  => 'Februari',
            3  => 'Maret',
            4  => 'April',
            5  => 'Mei',
            6  => 'Juni',
            7  => 'Juli',
            8  => 'Agustus',
            9  => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];
    }
}

if (!function_exists('staff_bulan_nama')) {
    function staff_bulan_nama(int $bulan): string
    {
        $list = staff_bulan_list();
        return $list[$bulan] ?? '-';
    }
}

if (!function_exists('staff_normalize_wa')) {
    function staff_normalize_wa(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string)($phone ?? ''));
        if ($digits === '') return '';
        if (strpos($digits, '0') === 0) {
            $digits = '62' . substr($digits, 1);
        } elseif (strpos($digits, '62') !== 0 && strpos($digits, '8') === 0) {
            $digits = '62' . $digits;
        }
        return $digits;
    }
}

if (!function_exists('staff_slip_token')) {
    function staff_slip_token(int $id_staff, int $bulan, int $tahun): string
    {
        return substr(hash_hmac('sha256', $id_staff . '|' . $bulan . '|' . $tahun, 'fayyfir_staff_slip_v1_secret'), 0, 20);
    }
}

if (!function_exists('staff_build_slip_url')) {
    function staff_build_slip_url(int $id_staff, int $bulan, int $tahun): string
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $scheme = $isHttps ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $tok = staff_slip_token($id_staff, $bulan, $tahun);
        return "{$scheme}://{$host}{$dir}/slip-gaji?id_staff={$id_staff}&bulan={$bulan}&tahun={$tahun}&token={$tok}&download=pdf";
    }
}

if (!function_exists('staff_get_areas')) {
    function staff_get_areas(mysqli $db): array
    {
        $areas = [];
        $res = $db->query("SELECT region_name FROM areas ORDER BY region_name ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $name = trim((string)($r['region_name'] ?? ''));
                if ($name !== '') {
                    $areas[] = $name;
                }
            }
        }
        if (empty($areas)) {
            $areas = ['Bitung', 'Gorontalo', 'Luwuk', 'NTT', 'Palu', 'Tobelo'];
        }
        return $areas;
    }
}

if (!function_exists('staff_get_divisi_list')) {
    function staff_get_divisi_list(mysqli $db): array
    {
        $rows = [];
        $res = $db->query("SELECT id, nama_divisi FROM staff_divisi_master ORDER BY nama_divisi ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
        return $rows;
    }
}

if (!function_exists('staff_get_gaji_labels')) {
    function staff_get_gaji_labels(mysqli $db): array
    {
        $rows = [];
        $res = $db->query("SELECT id, nama_label FROM staff_gaji_label_master ORDER BY nama_label ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
        return $rows;
    }
}

if (!function_exists('staff_ensure_divisi')) {
    function staff_ensure_divisi(mysqli $db, string $nama): void
    {
        $nama = trim($nama);
        if ($nama === '') return;
        $st = $db->prepare("INSERT IGNORE INTO staff_divisi_master (nama_divisi) VALUES (?)");
        if ($st) {
            $st->bind_param("s", $nama);
            $st->execute();
            $st->close();
        }
    }
}

if (!function_exists('staff_ensure_area')) {
    /**
     * Pastikan nama area tersimpan di tabel master areas (case-insensitive check) dan kembalikan nama kanonisnya.
     */
    function staff_ensure_area(mysqli $db, string $area): string
    {
        $area = trim($area);
        if ($area === '') return '';
        $stChk = $db->prepare("SELECT region_name FROM areas WHERE LOWER(region_name) = LOWER(?) LIMIT 1");
        if ($stChk) {
            $stChk->bind_param("s", $area);
            $stChk->execute();
            $existing = $stChk->get_result()->fetch_assoc();
            $stChk->close();
            if ($existing && !empty($existing['region_name'])) {
                return (string)$existing['region_name'];
            }
        }
        $stIns = $db->prepare("INSERT IGNORE INTO areas (region_name) VALUES (?)");
        if ($stIns) {
            $stIns->bind_param("s", $area);
            $stIns->execute();
            $stIns->close();
        }
        return $area;
    }
}

if (!function_exists('staff_ensure_gaji_label')) {
    function staff_ensure_gaji_label(mysqli $db, string $nama): void
    {
        $nama = trim($nama);
        if ($nama === '') return;
        $st = $db->prepare("INSERT IGNORE INTO staff_gaji_label_master (nama_label) VALUES (?)");
        if ($st) {
            $st->bind_param("s", $nama);
            $st->execute();
            $st->close();
        }
    }
}

if (!function_exists('staff_get_default_lembur_tarif')) {
    function staff_get_default_lembur_tarif(mysqli $db): float
    {
        try {
            $res = $db->query("SELECT tarif_per_jam FROM tarif_lembur ORDER BY id ASC LIMIT 1");
            if ($res && ($r = $res->fetch_assoc())) {
                $t = (float)($r['tarif_per_jam'] ?? 0);
                if ($t > 0) return $t;
            }
        } catch (\Throwable $e) {
            // Fallback aman bila tabel tarif_lembur belum tersedia di hosting
        }
        return 10000.0;
    }
}

if (!function_exists('staff_is_ajax_request')) {
    /**
     * Deteksi request AJAX (fetch dengan X-Requested-With atau field ajax_mode=1).
     */
    function staff_is_ajax_request(): bool
    {
        return (($_POST['ajax_mode'] ?? '') === '1')
            || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');
    }
}

if (!function_exists('staff_get_periode_kasbon_potongan')) {
    /**
     * Hitung total potongan pembayaran kasbon (cicilan/lunas) yang tercatat untuk periode gaji tertentu.
     */
    function staff_get_periode_kasbon_potongan(mysqli $db, int $id_staff, int $bulan, int $tahun): float
    {
        try {
            $st = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_kb FROM staff_kasbon_riwayat WHERE id_staff = ? AND bulan_gaji = ? AND tahun_gaji = ? AND jenis IN ('cicilan', 'lunas')");
            if (!$st) return 0.0;
            $st->bind_param("iii", $id_staff, $bulan, $tahun);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            return round((float)($row['total_kb'] ?? 0), 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }
}

if (!function_exists('staff_build_kasbon_ajax_payload')) {
    /**
     * Bangun payload JSON kasbon dan potongan periode untuk pembaruan modal via AJAX.
     */
    function staff_build_kasbon_ajax_payload(mysqli $db, int $idStaff, int $bulan, int $tahun): array
    {
        $stSt = $db->prepare("SELECT total_kasbon, tanggal_kasbon FROM staff WHERE id = ? LIMIT 1");
        $stSt->bind_param("i", $idStaff);
        $stSt->execute();
        $stRow = $stSt->get_result()->fetch_assoc();
        $stSt->close();

        $hist = [];
        $stH = $db->prepare("SELECT id, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, bulan_gaji, tahun_gaji FROM staff_kasbon_riwayat WHERE id_staff = ? ORDER BY tanggal DESC, id DESC");
        $stH->bind_param("i", $idStaff);
        $stH->execute();
        $resH = $stH->get_result();
        while ($h = $resH->fetch_assoc()) {
            $hist[] = [
                'id' => (int)$h['id'],
                'jenis' => $h['jenis'],
                'tanggal' => $h['tanggal'],
                'tanggal_fmt' => date('d/m/Y', strtotime($h['tanggal'])),
                'jumlah' => (float)$h['jumlah'],
                'sisa_setelah' => (float)$h['sisa_setelah'],
                'status' => $h['status'],
                'keterangan' => $h['keterangan'] ?? '',
                'bulan_gaji' => $h['bulan_gaji'] !== null ? (int)$h['bulan_gaji'] : null,
                'tahun_gaji' => $h['tahun_gaji'] !== null ? (int)$h['tahun_gaji'] : null,
            ];
        }
        $stH->close();

        return [
            'ok' => true,
            'total_kasbon' => (float)($stRow['total_kasbon'] ?? 0),
            'tanggal_kasbon' => !empty($stRow['tanggal_kasbon']) ? date('d/m/Y', strtotime($stRow['tanggal_kasbon'])) : '-',
            'potongan_kasbon' => staff_get_periode_kasbon_potongan($db, $idStaff, $bulan, $tahun),
            'kasbon_history' => $hist,
        ];
    }
}

if (!function_exists('staff_format_kontainer_summary')) {
    /**
     * Format ringkasan unit kontainer yang ditangani pada suatu periode (mis. "2x20ft, 1x40ft").
     */
    function staff_format_kontainer_summary(int $k20Jumlah, int $k40Jumlah, int $legacyJumlah = 0, string $legacyUkuran = '20'): string
    {
        $parts = [];
        if ($k20Jumlah > 0) $parts[] = $k20Jumlah . '&times;20ft';
        if ($k40Jumlah > 0) $parts[] = $k40Jumlah . '&times;40ft';
        if (empty($parts) && $legacyJumlah > 0) {
            $parts[] = $legacyJumlah . '&times;' . ($legacyUkuran === '40' ? '40ft' : '20ft');
        }
        return implode(', ', $parts);
    }
}

if (!function_exists('staff_compute_net_gaji')) {
    /**
     * Hitung total gaji bersih periode: (gaji_pokok + lembur_total + kontainer_total + total_tambahan) - potongan_kasbon.
     */
    function staff_compute_net_gaji(float $gajiPokok, float $lemburTotal, float $totalTambahan, float $potonganKasbon = 0.0, float $kontainerTotal = 0.0): float
    {
        return round(max(0.0, ($gajiPokok + $lemburTotal + $kontainerTotal + $totalTambahan) - $potonganKasbon), 2);
    }
}

/**
 * Sinkronisasi total_tambahan, potongan_kasbon & total_gaji pada tabel staff_gaji untuk periode (bulan, tahun).
 */
if (!function_exists('staff_sync_gaji_record')) {
    function staff_sync_gaji_record(mysqli $db, int $id_staff, int $bulan, int $tahun): void
    {
        $stStaff = $db->prepare("SELECT gaji_bulanan FROM staff WHERE id = ? LIMIT 1");
        $stStaff->bind_param("i", $id_staff);
        $stStaff->execute();
        $rStaff = $stStaff->get_result()->fetch_assoc();
        $stStaff->close();
        if (!$rStaff) return;

        $gajiBulanan = (float)$rStaff['gaji_bulanan'];

        $stSum = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_t FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ?");
        $stSum->bind_param("iii", $id_staff, $bulan, $tahun);
        $stSum->execute();
        $rSum = $stSum->get_result()->fetch_assoc();
        $stSum->close();
        $totalTambahan = (float)($rSum['total_t'] ?? 0);

        $potonganKasbon = staff_get_periode_kasbon_potongan($db, $id_staff, $bulan, $tahun);

        $stChk = $db->prepare("SELECT id, gaji_pokok, is_gaji_pokok_custom, lembur_total, kontainer_total, status FROM staff_gaji WHERE id_staff = ? AND bulan = ? AND tahun = ? LIMIT 1");
        $stChk->bind_param("iii", $id_staff, $bulan, $tahun);
        $stChk->execute();
        $existing = $stChk->get_result()->fetch_assoc();
        $stChk->close();

        if ($existing) {
            $isCustom = ((int)($existing['is_gaji_pokok_custom'] ?? 0) === 1);
            $gajiPokok = ($isCustom || ($existing['status'] === 'terkirim' && (float)$existing['gaji_pokok'] > 0))
                ? (float)$existing['gaji_pokok']
                : $gajiBulanan;
            $lemburTotal = (float)($existing['lembur_total'] ?? 0);
            $kontainerTotal = (float)($existing['kontainer_total'] ?? 0);
            $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);
            $stUpd = $db->prepare("UPDATE staff_gaji SET gaji_pokok = ?, total_tambahan = ?, potongan_kasbon = ?, total_gaji = ? WHERE id = ?");
            $stUpd->bind_param("ddddi", $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $existing['id']);
            $stUpd->execute();
            $stUpd->close();
        } else {
            $totalGaji = staff_compute_net_gaji($gajiBulanan, 0.0, $totalTambahan, $potonganKasbon, 0.0);
            if ($totalTambahan > 0 || $potonganKasbon > 0) {
                $stIns = $db->prepare("INSERT INTO staff_gaji (id_staff, bulan, tahun, gaji_pokok, is_gaji_pokok_custom, total_tambahan, potongan_kasbon, total_gaji, status) VALUES (?, ?, ?, ?, 0, ?, ?, ?, 'belum')");
                $stIns->bind_param("iiidddd", $id_staff, $bulan, $tahun, $gajiBulanan, $totalTambahan, $potonganKasbon, $totalGaji);
                $stIns->execute();
                $stIns->close();
            }
        }
    }
}

/**
 * Otomatis kirim gaji jika staff memiliki jadwal_gaji (datetime) yang waktunya sudah terlewati
 * untuk tiap bulan sejak tanggal jadwal pertama hingga bulan sekarang (tidak mendahului tanggal_masuk).
 */
if (!function_exists('staff_auto_process_scheduled_salaries')) {
    function staff_auto_process_scheduled_salaries(mysqli $db, ?int $onlyStaffId = null): void
    {
        $sql = "SELECT id, gaji_bulanan, tanggal_masuk, jadwal_gaji, jadwal_tanggal, jadwal_jam FROM staff WHERE status = 'aktif' AND (jadwal_tanggal IS NOT NULL OR jadwal_gaji IS NOT NULL)";
        if ($onlyStaffId !== null && $onlyStaffId > 0) {
            $sql .= " AND id = " . (int)$onlyStaffId;
        }
        $res = $db->query($sql);
        if (!$res) return;

        $nowTs = time();
        $curYear = (int)date('Y', $nowTs);
        $curMonth = (int)date('n', $nowTs);

        while ($stRow = $res->fetch_assoc()) {
            $idStaff = (int)$stRow['id'];
            $gajiBulanan = (float)$stRow['gaji_bulanan'];
            $schedTs = !empty($stRow['jadwal_gaji']) ? strtotime((string)$stRow['jadwal_gaji']) : false;

            $schedDay = !empty($stRow['jadwal_tanggal'])
                ? max(1, min(31, (int)$stRow['jadwal_tanggal']))
                : ($schedTs ? (int)date('j', $schedTs) : 0);
            if ($schedDay <= 0) continue;

            $schedTime = !empty($stRow['jadwal_jam'])
                ? (string)$stRow['jadwal_jam']
                : ($schedTs ? date('H:i:s', $schedTs) : '00:00:00');
            if (strlen($schedTime) === 5) {
                $schedTime .= ':00';
            }

            $startYear = $schedTs ? (int)date('Y', $schedTs) : $curYear;
            $startMonth = $schedTs ? (int)date('n', $schedTs) : $curMonth;

            // Jangan proses bulan sebelum bulan tanggal_masuk staff
            if (!empty($stRow['tanggal_masuk'])) {
                $tmTs = strtotime((string)$stRow['tanggal_masuk']);
                if ($tmTs) {
                    $tmYm = (int)date('Y', $tmTs) * 100 + (int)date('n', $tmTs);
                    $scYm = $startYear * 100 + $startMonth;
                    if ($scYm < $tmYm) {
                        $startYear = (int)date('Y', $tmTs);
                        $startMonth = (int)date('n', $tmTs);
                    }
                }
            }

            // Batasi iterasi wajar ke belakang agar tidak loop terlalu jauh
            if ($startYear < 2020) {
                $startYear = 2020;
                $startMonth = 1;
            }

            $y = $startYear;
            $m = $startMonth;
            while ($y < $curYear || ($y === $curYear && $m <= $curMonth)) {
                $daysInMonth = (int)date('t', strtotime(sprintf('%04d-%02d-01', $y, $m)));
                $dayToRun = min($schedDay, $daysInMonth);
                $targetDatetime = sprintf('%04d-%02d-%02d %s', $y, $m, $dayToRun, $schedTime);

                if (strtotime($targetDatetime) <= $nowTs) {
                    $stChk = $db->prepare("SELECT id, gaji_pokok, is_gaji_pokok_custom, lembur_total, kontainer_total, status FROM staff_gaji WHERE id_staff = ? AND tahun = ? AND bulan = ? LIMIT 1");
                    $stChk->bind_param("iii", $idStaff, $y, $m);
                    $stChk->execute();
                    $gRow = $stChk->get_result()->fetch_assoc();
                    $stChk->close();

                    if (!$gRow || $gRow['status'] !== 'terkirim') {
                        $stSum = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_t FROM staff_gaji_tambahan WHERE id_staff = ? AND tahun = ? AND bulan = ?");
                        $stSum->bind_param("iii", $idStaff, $y, $m);
                        $stSum->execute();
                        $totalTambahan = (float)($stSum->get_result()->fetch_assoc()['total_t'] ?? 0);
                        $stSum->close();

                        $gajiPokok = ($gRow && (int)($gRow['is_gaji_pokok_custom'] ?? 0) === 1)
                            ? (float)$gRow['gaji_pokok']
                            : $gajiBulanan;
                        $lemburTotal = $gRow ? (float)($gRow['lembur_total'] ?? 0) : 0.0;
                        $kontainerTotal = $gRow ? (float)($gRow['kontainer_total'] ?? 0) : 0.0;
                        $potonganKasbon = staff_get_periode_kasbon_potongan($db, $idStaff, $m, $y);
                        $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);

                        if ($gRow) {
                            $stUpd = $db->prepare("UPDATE staff_gaji SET gaji_pokok = ?, total_tambahan = ?, potongan_kasbon = ?, total_gaji = ?, tanggal_gajian = ?, status = 'terkirim', is_auto = 1 WHERE id = ?");
                            $stUpd->bind_param("ddddsi", $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $targetDatetime, $gRow['id']);
                            $stUpd->execute();
                            $stUpd->close();
                        } else {
                            $stIns = $db->prepare("INSERT INTO staff_gaji (id_staff, bulan, tahun, gaji_pokok, is_gaji_pokok_custom, total_tambahan, potongan_kasbon, total_gaji, tanggal_gajian, status, is_auto) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'terkirim', 1)");
                            $stIns->bind_param("iiidddds", $idStaff, $m, $y, $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $targetDatetime);
                            $stIns->execute();
                            $stIns->close();
                        }
                    }
                }

                $m++;
                if ($m > 12) {
                    $m = 1;
                    $y++;
                }
            }
        }
    }
}

/**
 * Rekalkulasi saldo total_kasbon dan status seluruh riwayat kasbon staff secara deterministik.
 */
if (!function_exists('staff_recalculate_kasbon')) {
    function staff_recalculate_kasbon(mysqli $db, int $id_staff): float
    {
        $st = $db->prepare("SELECT id, jenis, tanggal, jumlah FROM staff_kasbon_riwayat WHERE id_staff = ? ORDER BY tanggal ASC, id ASC");
        $st->bind_param("i", $id_staff);
        $st->execute();
        $res = $st->get_result();

        $running = 0.0;
        $lastTanggal = null;
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $st->close();

        foreach ($rows as $r) {
            $amt = (float)$r['jumlah'];
            $jenis = $r['jenis'];
            if ($jenis === 'tambah') {
                $running += $amt;
                $lastTanggal = $r['tanggal'];
            } elseif ($jenis === 'cicilan' || $jenis === 'lunas') {
                $running = max(0.0, $running - $amt);
            } elseif ($jenis === 'koreksi') {
                $running = max(0.0, $amt);
                $lastTanggal = $r['tanggal'];
            }

            $statusRow = ($running <= 0.009) ? 'lunas' : 'belum_lunas';
            $sisaRounded = round($running, 2);

            $stUpdRow = $db->prepare("UPDATE staff_kasbon_riwayat SET sisa_setelah = ?, status = ? WHERE id = ?");
            $stUpdRow->bind_param("dsi", $sisaRounded, $statusRow, $r['id']);
            $stUpdRow->execute();
            $stUpdRow->close();
        }

        $finalKasbon = round(max(0.0, $running), 2);
        if ($lastTanggal !== null) {
            $stUpdSt = $db->prepare("UPDATE staff SET total_kasbon = ?, tanggal_kasbon = ? WHERE id = ?");
            $stUpdSt->bind_param("dsi", $finalKasbon, $lastTanggal, $id_staff);
        } else {
            $stUpdSt = $db->prepare("UPDATE staff SET total_kasbon = ? WHERE id = ?");
            $stUpdSt->bind_param("di", $finalKasbon, $id_staff);
        }
        $stUpdSt->execute();
        $stUpdSt->close();

        return $finalKasbon;
    }
}

/**
 * Handle upload multiple berkas identitas staff.
 */
if (!function_exists('staff_handle_file_uploads')) {
    function staff_handle_file_uploads(mysqli $db, int $id_staff, ?array $files): int
    {
        if (empty($files) || empty($files['name'])) return 0;

        $uploadDirRel = 'uploads/staff_berkas';
        $uploadDirAbs = __DIR__ . '/' . $uploadDirRel;
        if (!is_dir($uploadDirAbs)) {
            @mkdir($uploadDirAbs, 0775, true);
        }
        if (is_dir($uploadDirAbs) && !file_exists($uploadDirAbs . '/index.html')) {
            @file_put_contents($uploadDirAbs . '/index.html', '');
        }

        $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx'];
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        $tmpNames = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
        $errors = is_array($files['error']) ? $files['error'] : [$files['error']];
        $sizes = is_array($files['size']) ? $files['size'] : [$files['size']];
        $types = is_array($files['type']) ? $files['type'] : [$files['type']];

        $savedCount = 0;
        foreach ($names as $idx => $origName) {
            if (($errors[$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
            $tmp = $tmpNames[$idx] ?? '';
            if ($tmp === '' || !is_uploaded_file($tmp)) continue;

            $origName = basename((string)$origName);
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowedExt, true)) continue;

            $fileSize = (int)($sizes[$idx] ?? 0);
            if ($fileSize > 10 * 1024 * 1024) continue; // max 10MB per file

            $safeBase = preg_replace('/[^a-zA-Z0-9_\-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
            $safeBase = trim((string)$safeBase, '_');
            if ($safeBase === '') $safeBase = 'berkas';
            $destFilename = 'staff_' . $id_staff . '_' . time() . '_' . bin2hex(random_bytes(3)) . '_' . substr($safeBase, 0, 40) . '.' . $ext;
            $destAbs = $uploadDirAbs . '/' . $destFilename;
            $destRel = $uploadDirRel . '/' . $destFilename;

            if (@move_uploaded_file($tmp, $destAbs)) {
                $mime = (string)($types[$idx] ?? '');
                $st = $db->prepare("INSERT INTO staff_berkas (id_staff, nama_file_asli, file_path, mime_type, file_size) VALUES (?, ?, ?, ?, ?)");
                $st->bind_param("isssi", $id_staff, $origName, $destRel, $mime, $fileSize);
                $st->execute();
                $st->close();
                $savedCount++;
            }
        }
        return $savedCount;
    }
}

/**
 * Handler AJAX terpusat untuk CRUD master Divisi dan Label Tambahan Gaji.
 */
if (!function_exists('staff_handle_master_ajax')) {
    function staff_handle_master_ajax(mysqli $db): bool
    {
        if (!isset($_GET['ajax'])) return false;
        $ajax = $_GET['ajax'];

        $handled = [
            'add_area',
            'add_divisi', 'update_divisi', 'delete_divisi',
            'add_gaji_label', 'update_gaji_label', 'delete_gaji_label'
        ];
        if (!in_array($ajax, $handled, true)) return false;

        header('Content-Type: application/json; charset=utf-8');

        // AREA MASTER
        if ($ajax === 'add_area') {
            $nama = trim((string)($_POST['nama'] ?? ''));
            if ($nama === '') {
                echo json_encode(['ok' => false, 'msg' => 'Nama area tidak boleh kosong']);
                exit();
            }
            $savedName = staff_ensure_area($db, $nama);
            $st = $db->prepare("SELECT id, region_name FROM areas WHERE region_name = ? LIMIT 1");
            $st->bind_param("s", $savedName);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            echo json_encode(['ok' => true, 'id' => (int)($row['id'] ?? 0), 'nama' => $row['region_name'] ?? $savedName]);
            exit();
        }

        // DIVISI MASTER
        if ($ajax === 'add_divisi') {
            $nama = trim((string)($_POST['nama'] ?? ''));
            if ($nama === '') {
                echo json_encode(['ok' => false, 'msg' => 'Nama divisi tidak boleh kosong']);
                exit();
            }
            staff_ensure_divisi($db, $nama);
            $st = $db->prepare("SELECT id, nama_divisi FROM staff_divisi_master WHERE nama_divisi = ? LIMIT 1");
            $st->bind_param("s", $nama);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            echo json_encode(['ok' => true, 'id' => (int)($row['id'] ?? 0), 'nama' => $row['nama_divisi'] ?? $nama]);
            exit();
        }

        if ($ajax === 'update_divisi') {
            $id = (int)($_POST['id'] ?? 0);
            $nama = trim((string)($_POST['nama'] ?? ''));
            if ($id <= 0 || $nama === '') {
                echo json_encode(['ok' => false, 'msg' => 'Parameter update divisi tidak valid']);
                exit();
            }
            $stOld = $db->prepare("SELECT nama_divisi FROM staff_divisi_master WHERE id = ? LIMIT 1");
            $stOld->bind_param("i", $id);
            $stOld->execute();
            $oldRow = $stOld->get_result()->fetch_assoc();
            $stOld->close();
            if (!$oldRow) {
                echo json_encode(['ok' => false, 'msg' => 'Divisi tidak ditemukan']);
                exit();
            }
            $oldName = $oldRow['nama_divisi'];

            $stDup = $db->prepare("SELECT id FROM staff_divisi_master WHERE nama_divisi = ? AND id != ? LIMIT 1");
            $stDup->bind_param("si", $nama, $id);
            $stDup->execute();
            if ($stDup->get_result()->fetch_assoc()) {
                $stDup->close();
                echo json_encode(['ok' => false, 'msg' => 'Nama divisi sudah ada']);
                exit();
            }
            $stDup->close();

            $stUpd = $db->prepare("UPDATE staff_divisi_master SET nama_divisi = ? WHERE id = ?");
            $stUpd->bind_param("si", $nama, $id);
            $stUpd->execute();
            $stUpd->close();

            if ($oldName !== $nama) {
                $stSync = $db->prepare("UPDATE staff SET divisi = ? WHERE divisi = ?");
                $stSync->bind_param("ss", $nama, $oldName);
                $stSync->execute();
                $stSync->close();
            }

            echo json_encode(['ok' => true, 'id' => $id, 'old_nama' => $oldName, 'nama' => $nama]);
            exit();
        }

        if ($ajax === 'delete_divisi') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['ok' => false, 'msg' => 'ID divisi tidak valid']);
                exit();
            }
            $stDel = $db->prepare("DELETE FROM staff_divisi_master WHERE id = ?");
            $stDel->bind_param("i", $id);
            $stDel->execute();
            $stDel->close();
            echo json_encode(['ok' => true, 'id' => $id]);
            exit();
        }

        // GAJI LABEL MASTER
        if ($ajax === 'add_gaji_label') {
            $nama = trim((string)($_POST['nama'] ?? ''));
            if ($nama === '') {
                echo json_encode(['ok' => false, 'msg' => 'Nama label tidak boleh kosong']);
                exit();
            }
            staff_ensure_gaji_label($db, $nama);
            $st = $db->prepare("SELECT id, nama_label FROM staff_gaji_label_master WHERE nama_label = ? LIMIT 1");
            $st->bind_param("s", $nama);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            echo json_encode(['ok' => true, 'id' => (int)($row['id'] ?? 0), 'nama' => $row['nama_label'] ?? $nama]);
            exit();
        }

        if ($ajax === 'update_gaji_label') {
            $id = (int)($_POST['id'] ?? 0);
            $nama = trim((string)($_POST['nama'] ?? ''));
            if ($id <= 0 || $nama === '') {
                echo json_encode(['ok' => false, 'msg' => 'Parameter update label tidak valid']);
                exit();
            }
            $stOld = $db->prepare("SELECT nama_label FROM staff_gaji_label_master WHERE id = ? LIMIT 1");
            $stOld->bind_param("i", $id);
            $stOld->execute();
            $oldRow = $stOld->get_result()->fetch_assoc();
            $stOld->close();
            if (!$oldRow) {
                echo json_encode(['ok' => false, 'msg' => 'Label tidak ditemukan']);
                exit();
            }
            $oldName = $oldRow['nama_label'];

            $stDup = $db->prepare("SELECT id FROM staff_gaji_label_master WHERE nama_label = ? AND id != ? LIMIT 1");
            $stDup->bind_param("si", $nama, $id);
            $stDup->execute();
            if ($stDup->get_result()->fetch_assoc()) {
                $stDup->close();
                echo json_encode(['ok' => false, 'msg' => 'Nama label sudah ada']);
                exit();
            }
            $stDup->close();

            $stUpd = $db->prepare("UPDATE staff_gaji_label_master SET nama_label = ? WHERE id = ?");
            $stUpd->bind_param("si", $nama, $id);
            $stUpd->execute();
            $stUpd->close();

            if ($oldName !== $nama) {
                $stSync = $db->prepare("UPDATE staff_gaji_tambahan SET label = ? WHERE label = ?");
                $stSync->bind_param("ss", $nama, $oldName);
                $stSync->execute();
                $stSync->close();
            }

            echo json_encode(['ok' => true, 'id' => $id, 'old_nama' => $oldName, 'nama' => $nama]);
            exit();
        }

        if ($ajax === 'delete_gaji_label') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['ok' => false, 'msg' => 'ID label tidak valid']);
                exit();
            }
            $stDel = $db->prepare("DELETE FROM staff_gaji_label_master WHERE id = ?");
            $stDel->bind_param("i", $id);
            $stDel->execute();
            $stDel->close();
            echo json_encode(['ok' => true, 'id' => $id]);
            exit();
        }

        return true;
    }
}

/**
 * Handler POST terpadu untuk Detail & Edit Gaji (Gaji Utama per bulan, Tambahan Gaji, Status/Tgl Gajian, Kasbon)
 * Digunakan bersama di data-staff.php dan detail-staff.php agar tidak terjadi duplikasi logika.
 */
if (!function_exists('staff_handle_gaji_kasbon_post')) {
    function staff_handle_gaji_kasbon_post(mysqli $db, int $userId, string $redirectUrl): bool
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['action'])) {
            return false;
        }
        $action = $_POST['action'];
        $handled = [
            'update_gaji_periode',
            'tambah_tambahan_gaji',
            'hapus_tambahan_gaji',
            'kirim_gaji_manual',
            'bulk_kirim_gaji',
            'atur_kasbon',
            'edit_cicilan_kasbon',
            'hapus_cicilan_kasbon'
        ];
        if (!in_array($action, $handled, true)) {
            return false;
        }

        $pBulan = max(1, min(12, (int)($_POST['bulan'] ?? date('n'))));
        $pTahun = max(2020, min(2099, (int)($_POST['tahun'] ?? date('Y'))));
        $idStaff = (int)($_POST['id_staff'] ?? 0);

        // 0. Bulk Tandai Sudah Gajian (dari checklist tabel Gaji Bulan)
        if ($action === 'bulk_kirim_gaji') {
            $rawIds = $_POST['staff_ids'] ?? [];
            if (is_string($rawIds)) {
                $rawIds = array_filter(array_map('intval', explode(',', $rawIds)));
            } else {
                $rawIds = array_filter(array_map('intval', (array)$rawIds));
            }
            $tglInput = trim((string)($_POST['tanggal_gajian'] ?? ''));
            $tglFinal = ($tglInput !== '') ? date('Y-m-d H:i:s', strtotime($tglInput)) : date('Y-m-d H:i:s');

            if (empty($rawIds)) {
                $_SESSION['flash_error'] = "Pilih minimal 1 staff terlebih dahulu.";
                header("Location: " . $redirectUrl);
                exit();
            }

            $processed = 0;
            foreach (array_unique($rawIds) as $sid) {
                if ($sid <= 0) continue;
                $stStaff = $db->prepare("SELECT gaji_bulanan FROM staff WHERE id = ? LIMIT 1");
                $stStaff->bind_param("i", $sid);
                $stStaff->execute();
                $sRow = $stStaff->get_result()->fetch_assoc();
                $stStaff->close();
                if (!$sRow) continue;

                $stChk = $db->prepare("SELECT id, gaji_pokok, is_gaji_pokok_custom, lembur_total, kontainer_total FROM staff_gaji WHERE id_staff = ? AND bulan = ? AND tahun = ? LIMIT 1");
                $stChk->bind_param("iii", $sid, $pBulan, $pTahun);
                $stChk->execute();
                $ex = $stChk->get_result()->fetch_assoc();
                $stChk->close();

                $gajiPokok = ($ex && (int)($ex['is_gaji_pokok_custom'] ?? 0) === 1)
                    ? (float)$ex['gaji_pokok']
                    : (float)$sRow['gaji_bulanan'];
                $lemburTotal = $ex ? (float)($ex['lembur_total'] ?? 0) : 0.0;
                $kontainerTotal = $ex ? (float)($ex['kontainer_total'] ?? 0) : 0.0;

                $stSum = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_t FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ?");
                $stSum->bind_param("iii", $sid, $pBulan, $pTahun);
                $stSum->execute();
                $totalTambahan = (float)($stSum->get_result()->fetch_assoc()['total_t'] ?? 0);
                $stSum->close();
                $potonganKasbon = staff_get_periode_kasbon_potongan($db, $sid, $pBulan, $pTahun);
                $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);

                if ($ex) {
                    $stUpd = $db->prepare("UPDATE staff_gaji SET gaji_pokok = ?, total_tambahan = ?, potongan_kasbon = ?, total_gaji = ?, tanggal_gajian = ?, status = 'terkirim', is_auto = 0 WHERE id = ?");
                    $stUpd->bind_param("ddddsi", $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $tglFinal, $ex['id']);
                    $stUpd->execute();
                    $stUpd->close();
                } else {
                    $stIns = $db->prepare("INSERT INTO staff_gaji (id_staff, bulan, tahun, gaji_pokok, is_gaji_pokok_custom, total_tambahan, potongan_kasbon, total_gaji, tanggal_gajian, status, is_auto) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'terkirim', 0)");
                    $stIns->bind_param("iiidddds", $sid, $pBulan, $pTahun, $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $tglFinal);
                    $stIns->execute();
                    $stIns->close();
                }
                $processed++;
            }

            $_SESSION['flash_success'] = "$processed staff berhasil ditandai Sudah Gajian pada periode " . staff_bulan_nama($pBulan) . " $pTahun.";
            header("Location: " . $redirectUrl);
            exit();
        }

        // 1. Update Gaji Utama (custom override per periode) + Lembur (per jam) + Status & Tanggal Gajian
        if ($action === 'update_gaji_periode') {
            if ($idStaff <= 0) {
                $_SESSION['flash_error'] = "Staff tidak valid.";
                header("Location: " . $redirectUrl);
                exit();
            }
            $gajiUtamaBaru = staff_unformat_num($_POST['gaji_pokok'] ?? '0');
            $lemburJam = max(0.0, round((float)str_replace(',', '.', (string)($_POST['lembur_jam'] ?? '0')), 2));
            $lemburTarif = staff_unformat_num($_POST['lembur_tarif'] ?? '0');
            if ($lemburJam > 0 && $lemburTarif <= 0) {
                $lemburTarif = staff_get_default_lembur_tarif($db);
            }
            $lemburTotal = round($lemburJam * $lemburTarif, 2);

            $k20Jumlah = 0;
            $k20Tarif = 0.0;
            $k20Total = 0.0;
            $k40Jumlah = 0;
            $k40Tarif = 0.0;
            $k40Total = 0.0;

            if (isset($_POST['kontainer_ukuran_items']) && is_array($_POST['kontainer_ukuran_items'])) {
                $ukItems = $_POST['kontainer_ukuran_items'];
                $trItems = $_POST['kontainer_tarif_items'] ?? [];
                $jmItems = $_POST['kontainer_jumlah_items'] ?? [];
                foreach ($ukItems as $idx => $ukRaw) {
                    $uk = ($ukRaw === '40') ? '40' : '20';
                    $jml = max(0, (int)($jmItems[$idx] ?? 0));
                    $trf = staff_unformat_num($trItems[$idx] ?? '0');
                    if ($trf <= 0) {
                        $trf = ($uk === '40') ? 500000.0 : 250000.0;
                    }
                    $sub = round($jml * $trf, 2);
                    if ($uk === '40') {
                        $k40Jumlah += $jml;
                        $k40Tarif = $trf;
                        $k40Total = round($k40Jumlah * $k40Tarif, 2);
                    } else {
                        $k20Jumlah += $jml;
                        $k20Tarif = $trf;
                        $k20Total = round($k20Jumlah * $k20Tarif, 2);
                    }
                }
            } else {
                $kontainerUkuran = (($_POST['kontainer_ukuran'] ?? '20') === '40') ? '40' : '20';
                $kontainerJumlah = max(0, (int)($_POST['kontainer_jumlah'] ?? 0));
                $kontainerTarif = staff_unformat_num($_POST['kontainer_tarif'] ?? '0');
                if ($kontainerJumlah > 0 && $kontainerTarif <= 0) {
                    $kontainerTarif = ($kontainerUkuran === '40') ? 500000.0 : 250000.0;
                }
                if ($kontainerUkuran === '40') {
                    $k40Jumlah = $kontainerJumlah;
                    $k40Tarif = $kontainerTarif;
                    $k40Total = round($k40Jumlah * $k40Tarif, 2);
                } else {
                    $k20Jumlah = $kontainerJumlah;
                    $k20Tarif = $kontainerTarif;
                    $k20Total = round($k20Jumlah * $k20Tarif, 2);
                }
            }

            $kontainerJumlah = $k20Jumlah + $k40Jumlah;
            $kontainerTotal = round($k20Total + $k40Total, 2);
            $kontainerUkuran = ($k40Jumlah > 0 && $k20Jumlah === 0) ? '40' : '20';
            $kontainerTarif = ($k40Jumlah > 0 && $k20Jumlah === 0) ? $k40Tarif : $k20Tarif;

            $statusBaru = ($_POST['status_gaji'] ?? 'belum') === 'terkirim' ? 'terkirim' : 'belum';
            $tglInput = trim((string)($_POST['tanggal_gajian'] ?? ''));
            $tglDb = ($statusBaru === 'terkirim')
                ? ($tglInput !== '' ? date('Y-m-d H:i:s', strtotime($tglInput)) : date('Y-m-d H:i:s'))
                : null;

            $stSum = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_t FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ?");
            $stSum->bind_param("iii", $idStaff, $pBulan, $pTahun);
            $stSum->execute();
            $totalTambahan = (float)($stSum->get_result()->fetch_assoc()['total_t'] ?? 0);
            $stSum->close();

            // Catat pembayaran kasbon (cicilan / pelunasan) jika diisi di modal Detail & Edit Gajian
            $kasbonMsg = '';
            if (isset($_POST['metode_kasbon'])) {
                $metodeKasbon = $_POST['metode_kasbon'] === 'lunas' ? 'lunas' : 'dicicil';
                $tglKasbon = !empty($_POST['tanggal_pelunasan']) ? (string)$_POST['tanggal_pelunasan'] : date('Y-m-d');
                $cicilanAmt = staff_unformat_num($_POST['jumlah_cicilan'] ?? '0');

                $stCur = $db->prepare("SELECT total_kasbon FROM staff WHERE id = ? LIMIT 1");
                $stCur->bind_param("i", $idStaff);
                $stCur->execute();
                $curRow = $stCur->get_result()->fetch_assoc();
                $stCur->close();
                $currentKasbon = (float)($curRow['total_kasbon'] ?? 0);

                if ($currentKasbon > 0) {
                    if ($metodeKasbon === 'lunas') {
                        $ket = "Pelunasan penuh kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)";
                        $stInsKb = $db->prepare("INSERT INTO staff_kasbon_riwayat (id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, bulan_gaji, tahun_gaji, created_by) VALUES (?, 'lunas', ?, ?, 0, 'lunas', ?, ?, ?, ?)");
                        $stInsKb->bind_param("isdsiii", $idStaff, $tglKasbon, $currentKasbon, $ket, $pBulan, $pTahun, $userId);
                        $stInsKb->execute();
                        $stInsKb->close();
                        staff_recalculate_kasbon($db, $idStaff);
                        $kasbonMsg = " Kasbon berhasil dilunasi (Rp 0).";
                    } elseif ($cicilanAmt > 0) {
                        if ($cicilanAmt > $currentKasbon) {
                            $cicilanAmt = $currentKasbon;
                        }
                        $jenisEntry = ($cicilanAmt >= $currentKasbon) ? 'lunas' : 'cicilan';
                        $ket = ($jenisEntry === 'lunas')
                            ? "Cicilan pelunasan kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)"
                            : "Cicilan kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)";
                        $stInsKb = $db->prepare("INSERT INTO staff_kasbon_riwayat (id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, bulan_gaji, tahun_gaji, created_by) VALUES (?, ?, ?, ?, 0, 'belum_lunas', ?, ?, ?, ?)");
                        $stInsKb->bind_param("issdsiii", $idStaff, $jenisEntry, $tglKasbon, $cicilanAmt, $ket, $pBulan, $pTahun, $userId);
                        $stInsKb->execute();
                        $stInsKb->close();
                        staff_recalculate_kasbon($db, $idStaff);
                        $kasbonMsg = " Cicilan kasbon sebesar " . staff_format_rp($cicilanAmt) . " ikut tercatat.";
                    }
                }
            }

            $potonganKasbon = staff_get_periode_kasbon_potongan($db, $idStaff, $pBulan, $pTahun);
            $totalGaji = staff_compute_net_gaji($gajiUtamaBaru, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);

            $stChk = $db->prepare("SELECT id FROM staff_gaji WHERE id_staff = ? AND bulan = ? AND tahun = ? LIMIT 1");
            $stChk->bind_param("iii", $idStaff, $pBulan, $pTahun);
            $stChk->execute();
            $ex = $stChk->get_result()->fetch_assoc();
            $stChk->close();

            if ($ex) {
                $stUpd = $db->prepare("UPDATE staff_gaji SET gaji_pokok = ?, is_gaji_pokok_custom = 1, lembur_jam = ?, lembur_tarif = ?, lembur_total = ?, kontainer_ukuran = ?, kontainer_jumlah = ?, kontainer_tarif = ?, kontainer_total = ?, kontainer_20_jumlah = ?, kontainer_20_tarif = ?, kontainer_20_total = ?, kontainer_40_jumlah = ?, kontainer_40_tarif = ?, kontainer_40_total = ?, total_tambahan = ?, potongan_kasbon = ?, total_gaji = ?, tanggal_gajian = ?, status = ?, is_auto = 0 WHERE id = ?");
                $stUpd->bind_param("ddddsiddiddidddddssi", $gajiUtamaBaru, $lemburJam, $lemburTarif, $lemburTotal, $kontainerUkuran, $kontainerJumlah, $kontainerTarif, $kontainerTotal, $k20Jumlah, $k20Tarif, $k20Total, $k40Jumlah, $k40Tarif, $k40Total, $totalTambahan, $potonganKasbon, $totalGaji, $tglDb, $statusBaru, $ex['id']);
                $stUpd->execute();
                $stUpd->close();
            } else {
                $stIns = $db->prepare("INSERT INTO staff_gaji (id_staff, bulan, tahun, gaji_pokok, is_gaji_pokok_custom, lembur_jam, lembur_tarif, lembur_total, kontainer_ukuran, kontainer_jumlah, kontainer_tarif, kontainer_total, kontainer_20_jumlah, kontainer_20_tarif, kontainer_20_total, kontainer_40_jumlah, kontainer_40_tarif, kontainer_40_total, total_tambahan, potongan_kasbon, total_gaji, tanggal_gajian, status, is_auto) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
                $stIns->bind_param("iiiddddsiddiddidddddss", $idStaff, $pBulan, $pTahun, $gajiUtamaBaru, $lemburJam, $lemburTarif, $lemburTotal, $kontainerUkuran, $kontainerJumlah, $kontainerTarif, $kontainerTotal, $k20Jumlah, $k20Tarif, $k20Total, $k40Jumlah, $k40Tarif, $k40Total, $totalTambahan, $potonganKasbon, $totalGaji, $tglDb, $statusBaru);
                $stIns->execute();
                $stIns->close();
            }

            $_SESSION['flash_success'] = "Perubahan gaji periode " . staff_bulan_nama($pBulan) . " $pTahun berhasil disimpan." . $kasbonMsg;
            header("Location: " . $redirectUrl);
            exit();
        }

        // 2. Tambah Tambahan Gaji (mendukung single id_staff maupun bulk staff_ids + multiple blok via "+ tambahan lain", serta mode AJAX)
        if ($action === 'tambah_tambahan_gaji') {
            $isAjax = (($_POST['ajax_mode'] ?? '') === '1')
                || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');
            $labels = $_POST['label'] ?? [];
            $jumlahs = $_POST['jumlah'] ?? [];
            $keterangans = $_POST['keterangan'] ?? [];

            $rawBulkIds = $_POST['staff_ids'] ?? '';
            $targetStaffIds = [];
            if (is_string($rawBulkIds) && trim($rawBulkIds) !== '') {
                $targetStaffIds = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawBulkIds)), fn($x) => $x > 0)));
            } elseif (is_array($rawBulkIds) && !empty($rawBulkIds)) {
                $targetStaffIds = array_values(array_unique(array_filter(array_map('intval', $rawBulkIds), fn($x) => $x > 0)));
            } elseif ($idStaff > 0) {
                $targetStaffIds = [$idStaff];
            }

            if (empty($targetStaffIds)) {
                if ($isAjax) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok' => false, 'msg' => 'Staff tidak valid.']);
                    exit();
                }
                $_SESSION['flash_error'] = 'Staff tidak valid.';
                header("Location: " . $redirectUrl);
                exit();
            }

            $validItems = [];
            foreach ($labels as $idx => $lblRaw) {
                $lbl = trim((string)$lblRaw);
                $amt = staff_unformat_num($jumlahs[$idx] ?? '0');
                $ket = trim((string)($keterangans[$idx] ?? ''));
                if ($lbl === '' || $amt <= 0) continue;
                staff_ensure_gaji_label($db, $lbl);
                $validItems[] = ['label' => $lbl, 'jumlah' => $amt, 'keterangan' => $ket];
            }

            if (empty($validItems)) {
                if ($isAjax) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok' => false, 'msg' => 'Pastikan Label dan Jumlah (> 0) diisi dengan benar.']);
                    exit();
                }
                $_SESSION['flash_error'] = "Pastikan Label dan Jumlah (> 0) diisi dengan benar.";
                header("Location: " . $redirectUrl);
                exit();
            }

            $inserted = 0;
            $staffAffected = 0;
            foreach ($targetStaffIds as $sid) {
                $didStaff = false;
                foreach ($validItems as $vi) {
                    $st = $db->prepare("INSERT INTO staff_gaji_tambahan (id_staff, bulan, tahun, label, jumlah, keterangan, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $st->bind_param("iiisdsi", $sid, $pBulan, $pTahun, $vi['label'], $vi['jumlah'], $vi['keterangan'], $userId);
                    if ($st->execute()) {
                        $inserted++;
                        $didStaff = true;
                    }
                    $st->close();
                }
                if ($didStaff) {
                    staff_sync_gaji_record($db, $sid, $pBulan, $pTahun);
                    $staffAffected++;
                }
            }

            $msgSuccess = "$inserted rincian tambahan gaji berhasil ditambahkan" . ($staffAffected > 1 ? " untuk $staffAffected staff terpilih." : ".");
            if ($isAjax) {
                $sidSingle = (int)($targetStaffIds[0] ?? 0);
                $itemsOut = [];
                $sumTmbOut = 0.0;
                $stList = $db->prepare("SELECT id, label, jumlah, keterangan FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ? ORDER BY id ASC");
                $stList->bind_param("iii", $sidSingle, $pBulan, $pTahun);
                $stList->execute();
                $resList = $stList->get_result();
                while ($rowIt = $resList->fetch_assoc()) {
                    $itemsOut[] = [
                        'id' => (int)$rowIt['id'],
                        'label' => $rowIt['label'],
                        'jumlah' => (float)$rowIt['jumlah'],
                        'keterangan' => $rowIt['keterangan'] ?? ''
                    ];
                    $sumTmbOut += (float)$rowIt['jumlah'];
                }
                $stList->close();

                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'msg' => $msgSuccess,
                    'tambahan_items' => $itemsOut,
                    'total_tambahan' => round($sumTmbOut, 2)
                ]);
                exit();
            }

            $_SESSION['flash_success'] = $msgSuccess;
            header("Location: " . $redirectUrl);
            exit();
        }

        // 3. Hapus Rincian Tambahan Gaji
        if ($action === 'hapus_tambahan_gaji') {
            $idTambahan = (int)($_POST['id_tambahan'] ?? 0);
            if ($idTambahan > 0 && $idStaff > 0) {
                $st = $db->prepare("DELETE FROM staff_gaji_tambahan WHERE id = ? AND id_staff = ?");
                $st->bind_param("ii", $idTambahan, $idStaff);
                $st->execute();
                $st->close();
                staff_sync_gaji_record($db, $idStaff, $pBulan, $pTahun);
                $_SESSION['flash_success'] = "Item tambahan gaji berhasil dihapus.";

                if (staff_is_ajax_request()) {
                    $itemsOut = [];
                    $sumTmbOut = 0.0;
                    $stList = $db->prepare("SELECT id, label, jumlah, keterangan FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ? ORDER BY id ASC");
                    $stList->bind_param("iii", $idStaff, $pBulan, $pTahun);
                    $stList->execute();
                    $resList = $stList->get_result();
                    while ($rowIt = $resList->fetch_assoc()) {
                        $itemsOut[] = [
                            'id' => (int)$rowIt['id'],
                            'label' => $rowIt['label'],
                            'jumlah' => (float)$rowIt['jumlah'],
                            'keterangan' => $rowIt['keterangan'] ?? ''
                        ];
                        $sumTmbOut += (float)$rowIt['jumlah'];
                    }
                    $stList->close();

                    unset($_SESSION['flash_success']);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'ok' => true,
                        'tambahan_items' => $itemsOut,
                        'total_tambahan' => round($sumTmbOut, 2),
                    ]);
                    exit();
                }
            }
            header("Location: " . $redirectUrl);
            exit();
        }

        // 4. Tandai Sudah Gajian / Kirim Gaji Manual
        if ($action === 'kirim_gaji_manual') {
            $tglInput = trim((string)($_POST['tanggal_gajian'] ?? ''));
            $tglFinal = ($tglInput !== '') ? date('Y-m-d H:i:s', strtotime($tglInput)) : date('Y-m-d H:i:s');

            if ($idStaff > 0) {
                $stStaff = $db->prepare("SELECT gaji_bulanan FROM staff WHERE id = ? LIMIT 1");
                $stStaff->bind_param("i", $idStaff);
                $stStaff->execute();
                $sRow = $stStaff->get_result()->fetch_assoc();
                $stStaff->close();

                if ($sRow) {
                    $stChk = $db->prepare("SELECT id, gaji_pokok, is_gaji_pokok_custom, lembur_total, kontainer_total FROM staff_gaji WHERE id_staff = ? AND bulan = ? AND tahun = ? LIMIT 1");
                    $stChk->bind_param("iii", $idStaff, $pBulan, $pTahun);
                    $stChk->execute();
                    $ex = $stChk->get_result()->fetch_assoc();
                    $stChk->close();

                    $gajiPokok = ($ex && (int)($ex['is_gaji_pokok_custom'] ?? 0) === 1)
                        ? (float)$ex['gaji_pokok']
                        : (float)$sRow['gaji_bulanan'];
                    $lemburTotal = $ex ? (float)($ex['lembur_total'] ?? 0) : 0.0;
                    $kontainerTotal = $ex ? (float)($ex['kontainer_total'] ?? 0) : 0.0;

                    $stSum = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) AS total_t FROM staff_gaji_tambahan WHERE id_staff = ? AND bulan = ? AND tahun = ?");
                    $stSum->bind_param("iii", $idStaff, $pBulan, $pTahun);
                    $stSum->execute();
                    $totalTambahan = (float)($stSum->get_result()->fetch_assoc()['total_t'] ?? 0);
                    $stSum->close();
                    $potonganKasbon = staff_get_periode_kasbon_potongan($db, $idStaff, $pBulan, $pTahun);
                    $totalGaji = staff_compute_net_gaji($gajiPokok, $lemburTotal, $totalTambahan, $potonganKasbon, $kontainerTotal);

                    if ($ex) {
                        $stUpd = $db->prepare("UPDATE staff_gaji SET gaji_pokok = ?, total_tambahan = ?, potongan_kasbon = ?, total_gaji = ?, tanggal_gajian = ?, status = 'terkirim', is_auto = 0 WHERE id = ?");
                        $stUpd->bind_param("ddddsi", $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $tglFinal, $ex['id']);
                        $stUpd->execute();
                        $stUpd->close();
                    } else {
                        $stIns = $db->prepare("INSERT INTO staff_gaji (id_staff, bulan, tahun, gaji_pokok, is_gaji_pokok_custom, total_tambahan, potongan_kasbon, total_gaji, tanggal_gajian, status, is_auto) VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, 'terkirim', 0)");
                        $stIns->bind_param("iiidddds", $idStaff, $pBulan, $pTahun, $gajiPokok, $totalTambahan, $potonganKasbon, $totalGaji, $tglFinal);
                        $stIns->execute();
                        $stIns->close();
                    }
                    $_SESSION['flash_success'] = "Status gaji berhasil ditandai Terkirim.";
                }
            }
            header("Location: " . $redirectUrl);
            exit();
        }

        // 5. Atur Kasbon (Lunas / Dicicil)
        if ($action === 'atur_kasbon') {
            $metode = ($_POST['metode_kasbon'] ?? '') === 'lunas' ? 'lunas' : 'dicicil';
            $tglKasbon = !empty($_POST['tanggal_pelunasan']) ? $_POST['tanggal_pelunasan'] : date('Y-m-d');
            $cicilanAmt = staff_unformat_num($_POST['jumlah_cicilan'] ?? '0');

            if ($idStaff > 0) {
                $stCur = $db->prepare("SELECT total_kasbon FROM staff WHERE id = ? LIMIT 1");
                $stCur->bind_param("i", $idStaff);
                $stCur->execute();
                $curRow = $stCur->get_result()->fetch_assoc();
                $stCur->close();

                $currentKasbon = (float)($curRow['total_kasbon'] ?? 0);
                if ($currentKasbon <= 0) {
                    $_SESSION['flash_error'] = "Staff tidak memiliki sisa kasbon saat ini.";
                    header("Location: " . $redirectUrl);
                    exit();
                }

                if ($metode === 'lunas') {
                    $ket = "Pelunasan penuh kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)";
                    $stIns = $db->prepare("INSERT INTO staff_kasbon_riwayat (id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, created_by) VALUES (?, 'lunas', ?, ?, 0, 'lunas', ?, ?)");
                    $stIns->bind_param("isdsi", $idStaff, $tglKasbon, $currentKasbon, $ket, $userId);
                    $stIns->execute();
                    $stIns->close();
                    staff_recalculate_kasbon($db, $idStaff);
                    $_SESSION['flash_success'] = "Kasbon staff berhasil dilunasi (Rp 0).";
                } else {
                    if ($cicilanAmt <= 0) {
                        $_SESSION['flash_error'] = "Jumlah cicilan harus lebih besar dari 0.";
                        header("Location: " . $redirectUrl);
                        exit();
                    }
                    if ($cicilanAmt > $currentKasbon) {
                        $cicilanAmt = $currentKasbon;
                    }
                    $jenisEntry = ($cicilanAmt >= $currentKasbon) ? 'lunas' : 'cicilan';
                    $ket = ($jenisEntry === 'lunas')
                        ? "Cicilan pelunasan kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)"
                        : "Cicilan kasbon (" . staff_bulan_nama($pBulan) . " $pTahun)";
                    $stIns = $db->prepare("INSERT INTO staff_kasbon_riwayat (id_staff, jenis, tanggal, jumlah, sisa_setelah, status, keterangan, created_by) VALUES (?, ?, ?, ?, 0, 'belum_lunas', ?, ?)");
                    $stIns->bind_param("issdsi", $idStaff, $jenisEntry, $tglKasbon, $cicilanAmt, $ket, $userId);
                    $stIns->execute();
                    $stIns->close();
                    staff_recalculate_kasbon($db, $idStaff);
                    $_SESSION['flash_success'] = "Cicilan kasbon sebesar " . staff_format_rp($cicilanAmt) . " berhasil disimpan.";
                }
            }
            header("Location: " . $redirectUrl);
            exit();
        }

        // 6. Edit Entri Cicilan / Riwayat Kasbon
        if ($action === 'edit_cicilan_kasbon') {
            $idRiwayat = (int)($_POST['id_riwayat'] ?? 0);
            $jumlahBaru = staff_unformat_num($_POST['jumlah_cicilan_edit'] ?? '0');
            $tglBaru = !empty($_POST['tanggal_cicilan_edit']) ? $_POST['tanggal_cicilan_edit'] : date('Y-m-d');

            if ($idRiwayat > 0 && $idStaff > 0 && $jumlahBaru > 0) {
                $stPer = $db->prepare("SELECT bulan_gaji, tahun_gaji, jenis FROM staff_kasbon_riwayat WHERE id = ? AND id_staff = ? LIMIT 1");
                $stPer->bind_param("ii", $idRiwayat, $idStaff);
                $stPer->execute();
                $perRow = $stPer->get_result()->fetch_assoc();
                $stPer->close();

                if (!$perRow) {
                    if (staff_is_ajax_request()) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode(['ok' => false, 'msg' => 'Data pelunasan kasbon tidak ditemukan.']);
                        exit();
                    }
                    $_SESSION['flash_error'] = "Data pelunasan kasbon tidak ditemukan.";
                    header("Location: " . $redirectUrl);
                    exit();
                }

                $stUpd = $db->prepare("UPDATE staff_kasbon_riwayat SET jumlah = ?, tanggal = ? WHERE id = ? AND id_staff = ?");
                $stUpd->bind_param("dsii", $jumlahBaru, $tglBaru, $idRiwayat, $idStaff);
                $stUpd->execute();
                $stUpd->close();

                $finalKasbon = staff_recalculate_kasbon($db, $idStaff);
                if (in_array($perRow['jenis'], ['cicilan', 'lunas'], true)) {
                    $jenisBaru = ($finalKasbon <= 0.009) ? 'lunas' : 'cicilan';
                    $stJns = $db->prepare("UPDATE staff_kasbon_riwayat SET jenis = ? WHERE id = ? AND id_staff = ?");
                    $stJns->bind_param("sii", $jenisBaru, $idRiwayat, $idStaff);
                    $stJns->execute();
                    $stJns->close();
                }

                $syncBulan = !empty($perRow['bulan_gaji']) ? (int)$perRow['bulan_gaji'] : $pBulan;
                $syncTahun = !empty($perRow['tahun_gaji']) ? (int)$perRow['tahun_gaji'] : $pTahun;
                if ($syncBulan > 0 && $syncTahun > 0) {
                    staff_sync_gaji_record($db, $idStaff, $syncBulan, $syncTahun);
                }

                if (staff_is_ajax_request()) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(staff_build_kasbon_ajax_payload($db, $idStaff, $pBulan, $pTahun));
                    exit();
                }
                $_SESSION['flash_success'] = "Data pelunasan/cicilan kasbon berhasil diperbarui.";
            } else {
                if (staff_is_ajax_request()) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok' => false, 'msg' => 'Nominal cicilan/pelunasan harus lebih dari 0.']);
                    exit();
                }
                $_SESSION['flash_error'] = "Nominal cicilan harus lebih dari 0.";
            }
            header("Location: " . $redirectUrl);
            exit();
        }

        // 7. Hapus Entri Cicilan / Riwayat Kasbon
        if ($action === 'hapus_cicilan_kasbon') {
            $idRiwayat = (int)($_POST['id_riwayat'] ?? 0);
            if ($idRiwayat > 0 && $idStaff > 0) {
                $stPer = $db->prepare("SELECT bulan_gaji, tahun_gaji FROM staff_kasbon_riwayat WHERE id = ? AND id_staff = ? LIMIT 1");
                $stPer->bind_param("ii", $idRiwayat, $idStaff);
                $stPer->execute();
                $perRow = $stPer->get_result()->fetch_assoc();
                $stPer->close();

                $stDel = $db->prepare("DELETE FROM staff_kasbon_riwayat WHERE id = ? AND id_staff = ?");
                $stDel->bind_param("ii", $idRiwayat, $idStaff);
                $stDel->execute();
                $stDel->close();
                staff_recalculate_kasbon($db, $idStaff);
                $syncBulan = !empty($perRow['bulan_gaji']) ? (int)$perRow['bulan_gaji'] : $pBulan;
                $syncTahun = !empty($perRow['tahun_gaji']) ? (int)$perRow['tahun_gaji'] : $pTahun;
                if ($syncBulan > 0 && $syncTahun > 0) {
                    staff_sync_gaji_record($db, $idStaff, $syncBulan, $syncTahun);
                }

                if (staff_is_ajax_request()) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(staff_build_kasbon_ajax_payload($db, $idStaff, $pBulan, $pTahun));
                    exit();
                }
                $_SESSION['flash_success'] = "Data cicilan kasbon berhasil dihapus & saldo disesuaikan.";
            }
            header("Location: " . $redirectUrl);
            exit();
        }

        return true;
    }
}

/**
 * Render Sidebar yang menyesuaikan konteks login saat ini (Fayyfir 1 vs Fayyfir 2).
 * Menggunakan sticky top-0 h-screen pada desktop agar tetap statis saat scroll vertikal.
 */
if (!function_exists('staff_render_sidebar')) {
    function staff_render_sidebar(string $activeSub = 'penggajian'): void
    {
        $dbMode = $_SESSION['db'] ?? 'db1';
        $isF2 = ($dbMode === 'db2');
        $prefix = $isF2 ? 'abdul-hadi/' : '';
        $level = $_SESSION['role_id'] ?? '';
        $region = $_SESSION['region'] ?? '';
        $logoSrc = $isF2 ? 'abdul-hadi/assets/logo-fayyfir3-2.png' : 'assets/logo-fayyfir3.png';
        ?>
        <aside id="sidebar" class="bg-gray-800 w-72 h-screen space-y-6 py-7 px-2 fixed inset-y-0 left-0 transform -translate-x-full lg:sticky lg:top-0 lg:translate-x-0 transition duration-200 ease-in-out z-50 overflow-y-auto shrink-0">
          <div class="flex items-center justify-between px-4">
            <div class="flex items-center space-x-2">
              <img src="<?= htmlspecialchars($logoSrc) ?>" alt="Logo Fayyfir" class="h-8" />
            </div>
            <button onclick="toggleSidebar()" class="lg:hidden text-white">
              <span class="material-symbols-outlined">close</span>
            </button>
          </div>
          <nav class="px-4 space-y-2">
            <?php if (!($level == "1" && $region == "Gaharu")): ?>
              <div>
                <button onclick="toggleDropdownMenu('dropdownMenu4')" class="w-full flex items-center justify-between text-gray-300 hover:text-white px-3 py-2 focus:outline-none">
                  <div class="flex items-center space-x-2">
                    <span class="material-symbols-outlined text-sm">home</span>
                    <span class="text-base">Dashboard</span>
                  </div>
                  <span class="material-symbols-outlined text-sm">expand_more</span>
                </button>
                <div id="dropdownMenu4" class="hidden ml-8 mt-1 space-y-1">
                  <a href="<?= $prefix ?>index" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                    <span class="material-symbols-outlined text-sm">dashboard</span>
                    <span class="text-base">Beranda</span>
                  </a>
                  <a href="<?= $prefix ?>tambah-kontainer" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                    <span class="material-symbols-outlined text-sm">battery_0_bar</span>
                    <span class="text-base">Kontainer Baru</span>
                  </a>
                  <?php if ($level == "2" || $level == "3"): ?>
                    <a href="<?= $prefix ?>full" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                      <span class="material-symbols-outlined text-sm">battery_full</span>
                      <span class="text-base">Kontainer Full</span>
                    </a>
                    <a href="<?= $prefix ?>verifikasi" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                      <span class="material-symbols-outlined text-sm">verified_user</span>
                      <span class="text-base">Kontainer Verified</span>
                    </a>
                    <a href="<?= $prefix ?>sudah-diterima" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                      <span class="material-symbols-outlined text-sm">checklist</span>
                      <span class="text-base">Kontainer Diterima</span>
                    </a>
                    <a href="<?= $prefix ?>lunas" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                      <span class="material-symbols-outlined text-sm">check_box</span>
                      <span class="text-base">Kontainer Lunas</span>
                    </a>
                  <?php endif; ?>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($level == "2" || $level == "3"): ?>
              <a href="<?= $prefix ?>daftar-tim" class="flex items-center space-x-2 text-gray-300 hover:text-white px-3 py-2">
                <span class="material-symbols-outlined text-sm">person</span>
                <span class="text-base">Team</span>
              </a>

              <!-- Menu Data Staff (Aktif) -->
              <div class="space-y-1">
                <a href="data-staff" class="flex items-center space-x-2 px-3 py-2 rounded-lg <?= $activeSub === 'penggajian' ? 'bg-gray-900 text-yellow-400 font-semibold' : 'text-yellow-300 hover:text-white hover:bg-gray-700' ?>">
                  <span class="material-symbols-outlined text-sm">badge</span>
                  <span class="text-base">Data Staff</span>
                </a>
                <a href="daftar-staff" class="flex items-center space-x-2 ml-6 px-2 py-1 rounded text-sm <?= $activeSub === 'daftar' || $activeSub === 'detail' ? 'text-yellow-400 font-semibold bg-gray-900/70' : 'text-gray-300 hover:text-white' ?>">
                  <span class="material-symbols-outlined text-xs">group</span>
                  <span>Daftar &amp; Profil Staff</span>
                </a>
              </div>

              <div>
                <button onclick="toggleDropdownMenu('dropdownMenu2')" class="w-full flex items-center justify-between text-gray-300 hover:text-white px-3 py-2 focus:outline-none">
                  <div class="flex items-center space-x-2">
                    <span class="material-symbols-outlined text-sm">groups</span>
                    <span class="text-base">Petani/ Supplier</span>
                  </div>
                  <span class="material-symbols-outlined text-sm">expand_more</span>
                </button>
                <div id="dropdownMenu2" class="hidden ml-8 mt-1 space-y-1">
                  <a href="<?= $prefix ?>daftar-supplier" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                    <span class="material-symbols-outlined text-sm">groups</span>
                    <span class="text-base">Data Petani/ Supplier</span>
                  </a>
                  <a href="<?= $prefix ?>riwayat-dp-supplier" class="flex items-center space-x-2 text-gray-300 hover:text-white px-2 py-1">
                    <span class="material-symbols-outlined text-sm">credit_score</span>
                    <span class="text-base">DP Petani/ Supplier</span>
                  </a>
                </div>
              </div>

              <a href="<?= $prefix ?>riwayat-operasional" class="flex items-center space-x-2 text-gray-300 hover:text-white px-3 py-2">
                <span class="material-symbols-outlined text-sm">payments</span>
                <span class="text-base">Cost Operasional</span>
              </a>
              <a href="<?= $prefix ?>modal-dan-aset" class="flex items-center space-x-2 text-gray-300 hover:text-white px-3 py-2">
                <span class="material-symbols-outlined text-sm">account_balance</span>
                <span class="text-base">Modal &amp; Aset</span>
              </a>

              <?php if ($isF2): ?>
                <a href="abdul-hadi/belanja-harian/dashboard.php" class="flex items-center space-x-2 text-gray-300 hover:text-white px-3 py-2">
                  <span class="material-symbols-outlined text-sm">add_shopping_cart</span>
                  <span class="text-base">Belanja Bahan</span>
                </a>
                <a href="abdul-hadi/data-perusahaan" class="flex items-center space-x-2 text-indigo-300 hover:text-white px-3 py-2">
                  <span class="material-symbols-outlined text-sm">business</span>
                  <span class="text-base">Data Perusahaan</span>
                </a>
              <?php endif; ?>
            <?php endif; ?>

            <div class="pt-4 border-t border-gray-700 mt-4">
              <a href="<?= $prefix ?>index" class="flex items-center space-x-2 text-yellow-400 hover:text-yellow-300 px-3 py-2">
                <span class="material-symbols-outlined text-sm">chevron_left</span>
                <span class="text-base">Kembali ke Dashboard <?= $isF2 ? '(Fayyfir 2)' : '(Fayyfir 1)' ?></span>
              </a>
            </div>
          </nav>
        </aside>
        <?php
    }
}
