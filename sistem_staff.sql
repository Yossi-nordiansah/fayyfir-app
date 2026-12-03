-- =========================================================================
-- SISTEM DATA STAFF, PENGGAJIAN & TRACKING KASBON (Fayyfir 1 & Fayyfir 2)
-- Database Target: yossinor_db (db1) — diakses bersama dari Fayyfir 1 & Fayyfir 2
-- =========================================================================

CREATE TABLE IF NOT EXISTS `staff_divisi_master` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_divisi` VARCHAR(150) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staff_nama_divisi` (`nama_divisi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `staff_divisi_master` (`nama_divisi`) VALUES
('Produksi'),
('Gudang'),
('Operasional'),
('Logistik / Supir'),
('Admin'),
('Keuangan');

CREATE TABLE IF NOT EXISTS `staff_gaji_label_master` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_label` VARCHAR(150) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staff_nama_label` (`nama_label`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `staff_gaji_label_master` (`nama_label`) VALUES
('Bonus'),
('Lembur'),
('Tunjangan'),
('THR'),
('Uang Makan'),
('Transport');

CREATE TABLE IF NOT EXISTS `staff` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(150) NOT NULL,
  `no_whatsapp` VARCHAR(30) DEFAULT NULL,
  `alamat` TEXT DEFAULT NULL,
  `tanggal_masuk` DATE DEFAULT NULL,
  `area` VARCHAR(100) DEFAULT NULL,
  `divisi` VARCHAR(150) DEFAULT NULL,
  `jabatan` VARCHAR(150) DEFAULT NULL,
  `gaji_bulanan` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `total_kasbon` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `tanggal_kasbon` DATE DEFAULT NULL,
  `jadwal_gaji` DATETIME DEFAULT NULL,
  `jadwal_tanggal` TINYINT DEFAULT NULL,
  `jadwal_jam` TIME DEFAULT NULL,
  `status` ENUM('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
  `created_by` INT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_staff_nama` (`nama`),
  KEY `idx_staff_divisi` (`divisi`),
  KEY `idx_staff_area` (`area`),
  KEY `idx_staff_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_berkas` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_staff` INT NOT NULL,
  `nama_file_asli` VARCHAR(255) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) DEFAULT NULL,
  `file_size` INT DEFAULT NULL,
  `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_berkas_staff` (`id_staff`),
  CONSTRAINT `fk_staff_berkas_staff` FOREIGN KEY (`id_staff`) REFERENCES `staff` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_gaji` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_staff` INT NOT NULL,
  `bulan` TINYINT NOT NULL,
  `tahun` SMALLINT NOT NULL,
  `gaji_pokok` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `is_gaji_pokok_custom` TINYINT(1) NOT NULL DEFAULT 0,
  `lembur_jam` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `lembur_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `lembur_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_ukuran` ENUM('20','40') NOT NULL DEFAULT '20',
  `kontainer_jumlah` INT NOT NULL DEFAULT 0,
  `kontainer_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_20_jumlah` INT NOT NULL DEFAULT 0,
  `kontainer_20_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_20_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_40_jumlah` INT NOT NULL DEFAULT 0,
  `kontainer_40_tarif` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `kontainer_40_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `total_tambahan` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `potongan_kasbon` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `total_gaji` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `tanggal_gajian` DATETIME DEFAULT NULL,
  `status` ENUM('belum','terkirim') NOT NULL DEFAULT 'belum',
  `is_auto` TINYINT(1) NOT NULL DEFAULT 0,
  `catatan` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staff_gaji_periode` (`id_staff`, `tahun`, `bulan`),
  KEY `idx_staff_gaji_periode` (`tahun`, `bulan`),
  CONSTRAINT `fk_staff_gaji_staff` FOREIGN KEY (`id_staff`) REFERENCES `staff` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_gaji_tambahan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_staff` INT NOT NULL,
  `bulan` TINYINT NOT NULL,
  `tahun` SMALLINT NOT NULL,
  `label` VARCHAR(150) NOT NULL,
  `jumlah` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tambahan_periode` (`id_staff`, `tahun`, `bulan`),
  CONSTRAINT `fk_staff_gaji_tambahan_staff` FOREIGN KEY (`id_staff`) REFERENCES `staff` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_kasbon_riwayat` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_staff` INT NOT NULL,
  `jenis` ENUM('tambah','cicilan','lunas','koreksi') NOT NULL DEFAULT 'cicilan',
  `tanggal` DATE NOT NULL,
  `jumlah` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `sisa_setelah` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('belum_lunas','lunas') NOT NULL DEFAULT 'belum_lunas',
  `keterangan` VARCHAR(255) DEFAULT NULL,
  `bulan_gaji` TINYINT DEFAULT NULL,
  `tahun_gaji` SMALLINT DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_kasbon_staff` (`id_staff`),
  KEY `idx_kasbon_tanggal` (`tanggal`),
  KEY `idx_kasbon_periode` (`id_staff`, `tahun_gaji`, `bulan_gaji`),
  CONSTRAINT `fk_staff_kasbon_staff` FOREIGN KEY (`id_staff`) REFERENCES `staff` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
