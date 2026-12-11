-- ============================================================================
-- DEPLOYMENT MIGRATION TUNGGAL & IDEMPOTENT - MODUL BELANJA BAHAN
-- Pembanding Production : u723245121_rc_ahadi.sql
-- Target Production     : MariaDB 12.3.4 / MySQL 8+ (phpMyAdmin Import Aman)
-- Mencakup              : 004_combined_updates, 006..024, buyer.sql, menu-penjualan.sql
-- Aman dijalankan ulang : Ya (bebas error #1060 Duplicate column / #1061 Duplicate key)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. TABEL BARU MASTER, OPERASIONAL, PRODUKSI, TIMBANG, & PENJUALAN
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `bb_bahan_tambahan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_bahan` VARCHAR(150) NOT NULL,
  `satuan` VARCHAR(50) NOT NULL DEFAULT 'Kg',
  `jumlah_berat` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `stok_minimum` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `harga_per_satuan` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_harga` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `tanggal_beli` DATE NOT NULL,
  `catatan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bt_nama` (`nama_bahan`),
  KEY `idx_bt_tanggal` (`tanggal_beli`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_data_bank` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `company_name` VARCHAR(150) NULL DEFAULT NULL,
  `usd_account_number` VARCHAR(100) NULL DEFAULT NULL,
  `swift_code` VARCHAR(50) NULL DEFAULT NULL,
  `bank_name` VARCHAR(150) NULL DEFAULT NULL,
  `branch_bank` VARCHAR(150) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_hasil_produksi` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_bahan` INT NULL DEFAULT NULL,
  `nama_produk` VARCHAR(150) NOT NULL,
  `jumlah` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `satuan` VARCHAR(50) NOT NULL,
  `keterangan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_hp_bahan` (`id_bahan`),
  CONSTRAINT `fk_hp_bahan` FOREIGN KEY (`id_bahan`) REFERENCES `bb_bahan_master` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_invoice_template` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_template` VARCHAR(150) NOT NULL,
  `file_path` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_karyawan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(150) NOT NULL,
  `no_wa` VARCHAR(30) NULL DEFAULT NULL,
  `basic` ENUM('harian','borongan') NOT NULL DEFAULT 'harian',
  `gaji` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `biaya_lembur` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `id_divisi` INT NULL DEFAULT NULL,
  `foto_ktp` VARCHAR(255) NULL DEFAULT NULL,
  `status` ENUM('aktif','non_aktif') NOT NULL DEFAULT 'aktif',
  `id_bahan` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_karyawan_divisi` (`id_divisi`),
  KEY `idx_karyawan_bahan` (`id_bahan`),
  KEY `idx_karyawan_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_kontainer_pengeluaran` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_kontainer` INT NOT NULL,
  `tanggal` DATE NOT NULL,
  `jenis_pengeluaran` VARCHAR(150) NOT NULL,
  `nominal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bkp_kontainer` (`id_kontainer`),
  KEY `idx_bkp_tanggal` (`tanggal`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_kontainer_timbang` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_kontainer` INT NOT NULL,
  `tanggal_timbang` DATE NOT NULL,
  `berat_kirim` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `berat_sampai` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `susut_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_kontainer_timbang` (`id_kontainer`),
  KEY `idx_bkt_tanggal` (`tanggal_timbang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_packing_fee` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `jenis_packing` VARCHAR(50) NOT NULL DEFAULT 'inner',
  `nama_biaya` VARCHAR(100) NOT NULL,
  `biaya_per_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `keterangan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_pelabuhan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `jenis` ENUM('loading','delivery') NOT NULL,
  `nama_pelabuhan` VARCHAR(150) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_jenis_pelabuhan` (`jenis`,`nama_pelabuhan`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_pembelian_pengeluaran` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembelian` INT NOT NULL,
  `tanggal` DATE NOT NULL,
  `jenis_pengeluaran` VARCHAR(150) NOT NULL,
  `nominal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bpp_pembelian` (`id_pembelian`),
  KEY `idx_bpp_tanggal` (`tanggal`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_pembelian_timbang` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembelian` INT NOT NULL,
  `tanggal_timbang` DATE NOT NULL,
  `berat_kirim` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `berat_sampai` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `susut_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pembelian_timbang` (`id_pembelian`),
  KEY `idx_bpt_tanggal` (`tanggal_timbang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_penjualan_pembayaran` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_penjualan` INT NOT NULL,
  `tanggal_bayar` DATE NOT NULL,
  `jumlah` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `mata_uang` VARCHAR(10) NOT NULL DEFAULT 'IDR',
  `jenis_bayar` ENUM('dp','cicilan','pelunasan') NOT NULL DEFAULT 'cicilan',
  `status` ENUM('cicilan','lunas') NOT NULL DEFAULT 'cicilan',
  `id_template` INT NULL DEFAULT NULL,
  `keterangan` TEXT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pj_bayar` (`id_penjualan`),
  CONSTRAINT `fk_pj_bayar_penjualan` FOREIGN KEY (`id_penjualan`) REFERENCES `bb_penjualan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_production_division` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_divisi` VARCHAR(100) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_produksi_harian_final` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembelian` INT NOT NULL,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_penampungan` INT NULL DEFAULT NULL,
  `id_proses_detail` INT NULL DEFAULT NULL,
  `tanggal` DATE NOT NULL,
  `nama_produk` VARCHAR(100) NOT NULL DEFAULT 'Briket',
  `jumlah_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_phf_pembelian_tgl` (`id_pembelian`,`tanggal`),
  KEY `idx_phf_kode_tgl` (`kode_produksi`,`tanggal`),
  KEY `idx_phf_proses_detail` (`id_proses_detail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_produksi_pengeluaran_lain` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembelian` INT NULL DEFAULT NULL,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_penampungan` INT NULL DEFAULT NULL,
  `id_proses_detail` INT NULL DEFAULT NULL,
  `tahap_produksi` VARCHAR(100) NULL DEFAULT NULL,
  `tanggal` DATE NOT NULL,
  `jenis_pengeluaran` ENUM('bahan_tambahan','lainnya') NOT NULL DEFAULT 'lainnya',
  `kategori` VARCHAR(100) NOT NULL DEFAULT 'Lainnya',
  `id_bahan_tambahan` INT NULL DEFAULT NULL,
  `nama_pengeluaran` VARCHAR(150) NOT NULL,
  `jumlah` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
  `satuan` VARCHAR(50) NOT NULL DEFAULT 'Unit',
  `harga_satuan` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_biaya` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ppl_pembelian` (`id_pembelian`),
  KEY `idx_ppl_kode` (`kode_produksi`),
  KEY `idx_ppl_tanggal` (`tanggal`),
  KEY `idx_ppl_bahan_tambahan` (`id_bahan_tambahan`),
  KEY `idx_ppl_proses_detail` (`id_proses_detail`),
  CONSTRAINT `fk_ppl_bahan_tambahan` FOREIGN KEY (`id_bahan_tambahan`) REFERENCES `bb_bahan_tambahan` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_proses_detail_output` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_proses_detail` INT NOT NULL,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_pembelian` INT NULL DEFAULT NULL,
  `id_penampungan` INT NULL DEFAULT NULL,
  `tanggal_proses` DATE NULL DEFAULT NULL,
  `tipe_tujuan` ENUM('wadah','produk','none') NULL DEFAULT 'none',
  `id_wadah_tujuan` INT NULL DEFAULT NULL,
  `id_hasil_produksi` INT NULL DEFAULT NULL,
  `berat_keluar` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `keterangan` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_proses_detail` (`id_proses_detail`),
  KEY `idx_wadah_tujuan` (`id_wadah_tujuan`),
  KEY `idx_hasil_produksi` (`id_hasil_produksi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_proses_karyawan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_pembelian` INT NULL DEFAULT NULL,
  `tanggal` DATE NULL DEFAULT NULL,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_penampungan` INT NULL DEFAULT NULL,
  `id_proses_detail` INT NULL DEFAULT NULL,
  `id_proses_master` INT NULL DEFAULT NULL,
  `nama_tahap` VARCHAR(100) NULL DEFAULT NULL,
  `id_karyawan` INT NOT NULL,
  `id_divisi` INT NULL DEFAULT NULL,
  `nama_divisi` VARCHAR(100) NULL DEFAULT NULL,
  `tipe_gaji` ENUM('harian','borongan') NOT NULL DEFAULT 'harian',
  `tipe_jam_kerja` ENUM('full_day','per_jam') NOT NULL DEFAULT 'full_day',
  `jam_kerja` DECIMAL(5,2) NOT NULL DEFAULT 8.00,
  `gaji_pokok_harian` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `id_packing_fee` INT NULL DEFAULT NULL,
  `jenis_borongan` VARCHAR(150) NULL DEFAULT NULL,
  `tarif_borongan` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `hasil_kerja_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `is_borongan` TINYINT(1) NOT NULL DEFAULT 0,
  `upah_harian` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `upah_borongan` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `jam_lembur` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `tarif_lembur` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `upah_lembur` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `upah_diterima` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pk_proses_detail` (`id_proses_detail`),
  KEY `idx_pk_karyawan` (`id_karyawan`),
  KEY `idx_pk_packing_fee` (`id_packing_fee`),
  KEY `idx_pk_pembelian_tgl` (`id_pembelian`,`tanggal`),
  KEY `idx_pk_tanggal` (`tanggal`),
  KEY `idx_pk_divisi` (`id_divisi`),
  KEY `idx_pk_proses_master` (`id_proses_master`),
  CONSTRAINT `fk_pk_karyawan` FOREIGN KEY (`id_karyawan`) REFERENCES `bb_karyawan` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pk_proses_detail` FOREIGN KEY (`id_proses_detail`) REFERENCES `bb_proses_detail` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_proses_karyawan_borongan` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_proses_karyawan` INT NOT NULL,
  `id_packing_fee` INT NULL DEFAULT NULL,
  `jenis_borongan` VARCHAR(150) NULL DEFAULT NULL,
  `tarif_borongan` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `hasil_kerja_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `upah_borongan` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pk` (`id_proses_karyawan`),
  CONSTRAINT `fk_pk_borongan` FOREIGN KEY (`id_proses_karyawan`) REFERENCES `bb_proses_karyawan` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_tarif_lembur` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nama_tarif` VARCHAR(100) NOT NULL DEFAULT 'Tarif Lembur Standar',
  `tarif_per_jam` DECIMAL(14,2) NOT NULL DEFAULT 10000.00,
  `keterangan` VARCHAR(255) NULL DEFAULT 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_truk` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `no_plat` VARCHAR(50) NOT NULL,
  `nama_supir` VARCHAR(100) NOT NULL,
  `wilayah` VARCHAR(100) NOT NULL,
  `tanggal_kedatangan` DATE NOT NULL,
  `id_bahan` INT NOT NULL,
  `jumlah_tonase` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `harga_per_kg` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_nilai` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `status` VARCHAR(20) NULL DEFAULT 'aktif',
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `no_plat` (`no_plat`),
  KEY `id_bahan` (`id_bahan`),
  KEY `tanggal_kedatangan` (`tanggal_kedatangan`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_wadah_mutasi` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_wadah` INT NOT NULL,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_proses_detail` INT NULL DEFAULT NULL,
  `tipe` ENUM('masuk','keluar','penyesuaian') NOT NULL,
  `jumlah_kg` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `jumlah_karung` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `keterangan` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_id_wadah` (`id_wadah`),
  KEY `idx_kode_produksi` (`kode_produksi`),
  KEY `idx_id_proses_detail` (`id_proses_detail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_wadah_tahap` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `kode_produksi` VARCHAR(50) NULL DEFAULT NULL,
  `id_pembelian` INT NOT NULL,
  `id_penampungan` INT NULL DEFAULT NULL,
  `nama_tahap` VARCHAR(100) NOT NULL,
  `nama_wadah` VARCHAR(150) NOT NULL,
  `berat_per_karung` DECIMAL(10,2) NOT NULL DEFAULT 25.00,
  `total_masuk` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `total_keluar` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `stok_tersedia` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `catatan` TEXT NULL,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_kode_produksi` (`kode_produksi`),
  KEY `idx_id_pembelian` (`id_pembelian`),
  KEY `idx_nama_tahap` (`nama_tahap`),
  KEY `idx_id_penampungan` (`id_penampungan`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pastikan kolom tambahan pada tabel baru tersedia bila tabel sudah sempat terbuat sebelumnya
SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_bahan_tambahan' AND COLUMN_NAME = 'stok_minimum') = 0,
  'ALTER TABLE `bb_bahan_tambahan` ADD COLUMN `stok_minimum` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `jumlah_berat`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_hasil_produksi' AND COLUMN_NAME = 'id_bahan') = 0,
  'ALTER TABLE `bb_hasil_produksi` ADD COLUMN `id_bahan` INT NULL DEFAULT NULL AFTER `id`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan_pembayaran' AND COLUMN_NAME = 'status') = 0,
  'ALTER TABLE `bb_penjualan_pembayaran` ADD COLUMN `status` ENUM(''cicilan'',''lunas'') NOT NULL DEFAULT ''cicilan'' AFTER `jenis_bayar`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan_pembayaran' AND COLUMN_NAME = 'id_template') = 0,
  'ALTER TABLE `bb_penjualan_pembayaran` ADD COLUMN `id_template` INT NULL DEFAULT NULL AFTER `status`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan_pembayaran' AND COLUMN_NAME = 'keterangan') = 0,
  'ALTER TABLE `bb_penjualan_pembayaran` ADD COLUMN `keterangan` TEXT NULL AFTER `id_template`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan_pembayaran' AND COLUMN_NAME = 'created_by') = 0,
  'ALTER TABLE `bb_penjualan_pembayaran` ADD COLUMN `created_by` INT NULL DEFAULT NULL AFTER `keterangan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan_pembayaran' AND COLUMN_NAME = 'created_at') = 0,
  'ALTER TABLE `bb_penjualan_pembayaran` ADD COLUMN `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 2. ALTER TABEL EKSISTING SECARA IDEMPOTENT (ANTI #1060 / #1061)
-- ----------------------------------------------------------------------------

-- 2a. bb_buyer
ALTER TABLE `bb_buyer`
  MODIFY COLUMN `nama_buyer` VARCHAR(150) NOT NULL,
  MODIFY COLUMN `kontak` VARCHAR(50) NULL DEFAULT NULL,
  MODIFY COLUMN `alamat` TEXT NULL;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'jenis_buyer') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `jenis_buyer` ENUM(''domestik'',''internasional'') NOT NULL DEFAULT ''domestik'' AFTER `id`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'pic_name') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `pic_name` VARCHAR(100) NULL DEFAULT NULL AFTER `nama_buyer`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'email') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `email` VARCHAR(150) NULL DEFAULT NULL AFTER `kontak`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'kota_provinsi') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `kota_provinsi` VARCHAR(120) NULL DEFAULT NULL AFTER `alamat`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'negara') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `negara` VARCHAR(100) NULL DEFAULT NULL AFTER `kota_provinsi`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'pelabuhan_tujuan') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `pelabuhan_tujuan` VARCHAR(150) NULL DEFAULT NULL AFTER `negara`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'notifier') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `notifier` TEXT NULL AFTER `pelabuhan_tujuan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'tax_id') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `tax_id` VARCHAR(100) NULL DEFAULT NULL AFTER `notifier`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'mata_uang') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `mata_uang` VARCHAR(10) NOT NULL DEFAULT ''IDR'' AFTER `tax_id`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_buyer' AND COLUMN_NAME = 'incoterm') = 0,
  'ALTER TABLE `bb_buyer` ADD COLUMN `incoterm` VARCHAR(20) NULL DEFAULT NULL AFTER `mata_uang`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2b. bb_pembelian_awal
SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'sumber_bahan') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `sumber_bahan` ENUM(''supplier'',''truk'',''kontainer'') NOT NULL DEFAULT ''supplier'' AFTER `id_supplier`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'truk_no_plat') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `truk_no_plat` VARCHAR(20) NULL DEFAULT NULL AFTER `sumber_bahan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'truk_nama_supir') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `truk_nama_supir` VARCHAR(100) NULL DEFAULT NULL AFTER `truk_no_plat`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'truk_wilayah') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `truk_wilayah` VARCHAR(100) NULL DEFAULT NULL AFTER `truk_nama_supir`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'truk_tanggal_kedatangan') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `truk_tanggal_kedatangan` DATE NULL DEFAULT NULL AFTER `truk_wilayah`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'id_kontainer') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `id_kontainer` INT NULL DEFAULT NULL AFTER `truk_tanggal_kedatangan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'id_truk') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `id_truk` INT NULL DEFAULT NULL AFTER `id_kontainer`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'berat_nota') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `berat_nota` DECIMAL(12,2) NULL DEFAULT NULL AFTER `berat_awal`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND COLUMN_NAME = 'harga_beli_awal') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD COLUMN `harga_beli_awal` DECIMAL(12,2) NULL DEFAULT NULL AFTER `harga_per_kg`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_pembelian_awal' AND INDEX_NAME = 'idx_id_kontainer') = 0,
  'ALTER TABLE `bb_pembelian_awal` ADD INDEX `idx_id_kontainer` (`id_kontainer`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2c. bb_penampungan_detail
SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penampungan_detail' AND COLUMN_NAME = 'id_penampungan_asal') = 0,
  'ALTER TABLE `bb_penampungan_detail` ADD COLUMN `id_penampungan_asal` INT NULL DEFAULT NULL AFTER `id_penampungan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penampungan_detail' AND INDEX_NAME = 'fk_pnd_penampungan_asal') = 0,
  'ALTER TABLE `bb_penampungan_detail` ADD INDEX `fk_pnd_penampungan_asal` (`id_penampungan_asal`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2d. bb_proses_master
SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_master' AND COLUMN_NAME = 'resep_default') = 0,
  'ALTER TABLE `bb_proses_master` ADD COLUMN `resep_default` TEXT NULL AFTER `urutan_tahap`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2e. bb_proses_detail (bersihkan status NULL/kosong dulu sebelum NOT NULL)
UPDATE `bb_proses_detail`
SET `status` = 'aktif'
WHERE `status` IS NULL OR `status` = '';

ALTER TABLE `bb_proses_detail`
  MODIFY COLUMN `id_proses_master` INT NULL DEFAULT NULL,
  MODIFY COLUMN `status` ENUM('aktif','batal','dihentikan') NOT NULL DEFAULT 'aktif';

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'nama_tahap') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `nama_tahap` VARCHAR(100) NULL DEFAULT NULL AFTER `tahap_ke`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'jenis_pekerjaan') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `jenis_pekerjaan` ENUM(''harian'',''borongan'') NOT NULL DEFAULT ''harian'' AFTER `nama_tahap`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_packing_fee') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_packing_fee` INT NULL DEFAULT NULL AFTER `jenis_pekerjaan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_kontainer') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_kontainer` INT NULL DEFAULT NULL AFTER `id_penampungan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_truk') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_truk` INT NULL DEFAULT NULL AFTER `id_kontainer`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_wadah_asal') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_wadah_asal` INT NULL DEFAULT NULL AFTER `id_truk`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_wadah_tujuan') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_wadah_tujuan` INT NULL DEFAULT NULL AFTER `id_wadah_asal`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'id_hasil_produksi') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `id_hasil_produksi` INT NULL DEFAULT NULL AFTER `id_wadah_tujuan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'metode_produksi') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `metode_produksi` ENUM(''tertimbang'',''belum_tertimbang'') NULL DEFAULT ''tertimbang'' AFTER `status`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'status_batch') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `status_batch` ENUM(''berjalan'',''closed'') NULL DEFAULT ''berjalan'' AFTER `metode_produksi`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'hpp_temporary') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `hpp_temporary` DECIMAL(15,2) NULL DEFAULT NULL AFTER `status_batch`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'hpp_final') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `hpp_final` DECIMAL(15,2) NULL DEFAULT NULL AFTER `hpp_temporary`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'penyusutan_final') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `penyusutan_final` DECIMAL(10,2) NULL DEFAULT NULL AFTER `hpp_final`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND COLUMN_NAME = 'closed_at') = 0,
  'ALTER TABLE `bb_proses_detail` ADD COLUMN `closed_at` DATETIME NULL DEFAULT NULL AFTER `penyusutan_final`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND INDEX_NAME = 'idx_id_kontainer_pd') = 0,
  'ALTER TABLE `bb_proses_detail` ADD INDEX `idx_id_kontainer_pd` (`id_kontainer`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND INDEX_NAME = 'idx_id_wadah_asal') = 0,
  'ALTER TABLE `bb_proses_detail` ADD INDEX `idx_id_wadah_asal` (`id_wadah_asal`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND INDEX_NAME = 'idx_id_wadah_tujuan') = 0,
  'ALTER TABLE `bb_proses_detail` ADD INDEX `idx_id_wadah_tujuan` (`id_wadah_tujuan`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND INDEX_NAME = 'idx_pd_packing_fee') = 0,
  'ALTER TABLE `bb_proses_detail` ADD INDEX `idx_pd_packing_fee` (`id_packing_fee`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_proses_detail' AND INDEX_NAME = 'idx_pd_hasil_produksi') = 0,
  'ALTER TABLE `bb_proses_detail` ADD INDEX `idx_pd_hasil_produksi` (`id_hasil_produksi`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2f. bb_penjualan
ALTER TABLE `bb_penjualan`
  MODIFY COLUMN `no_invoice` VARCHAR(80) NULL DEFAULT NULL;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'jenis_transaksi') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `jenis_transaksi` ENUM(''lokal'',''export'') NOT NULL DEFAULT ''lokal'' AFTER `id`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'invoice_date') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `invoice_date` DATE NULL DEFAULT NULL AFTER `no_invoice`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_barang') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_barang` ENUM(''stok_bahan'',''hasil_produksi'') NOT NULL DEFAULT ''stok_bahan'' AFTER `id_buyer`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'id_bahan') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `id_bahan` INT NULL DEFAULT NULL AFTER `sumber_barang`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'id_hasil_produksi') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `id_hasil_produksi` INT NULL DEFAULT NULL AFTER `id_bahan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_tipe') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_tipe` ENUM(''kontainer'',''penampungan'',''truk'',''supplier'',''umum'',''hasil_produksi'') NULL DEFAULT NULL AFTER `id_hasil_produksi`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_id_pembelian') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_id_pembelian` INT NULL DEFAULT NULL AFTER `sumber_detail_tipe`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_id_kontainer') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_id_kontainer` INT NULL DEFAULT NULL AFTER `sumber_detail_id_pembelian`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_id_penampungan') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_id_penampungan` INT NULL DEFAULT NULL AFTER `sumber_detail_id_kontainer`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_id_truk') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_id_truk` INT NULL DEFAULT NULL AFTER `sumber_detail_id_penampungan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'sumber_detail_label') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `sumber_detail_label` VARCHAR(255) NULL DEFAULT NULL AFTER `sumber_detail_id_truk`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'id_bank') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `id_bank` INT NULL DEFAULT NULL AFTER `sumber_detail_label`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'id_template') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `id_template` INT NULL DEFAULT NULL AFTER `id_bank`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'qty') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `qty` DECIMAL(12,2) NULL DEFAULT NULL AFTER `berat_jual`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'mata_uang') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `mata_uang` VARCHAR(10) NOT NULL DEFAULT ''IDR'' AFTER `qty`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'kurs_idr') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `kurs_idr` DECIMAL(14,2) NULL DEFAULT NULL AFTER `mata_uang`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'hpp_per_satuan') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `hpp_per_satuan` DECIMAL(14,2) NULL DEFAULT NULL AFTER `harga_jual_per_kg`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'hpp_effektif_per_satuan') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `hpp_effektif_per_satuan` DECIMAL(14,2) NULL DEFAULT NULL AFTER `hpp_per_satuan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'total_hpp_beban') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `total_hpp_beban` DECIMAL(14,2) NULL DEFAULT NULL AFTER `hpp_effektif_per_satuan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'total_biaya_lainnya') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `total_biaya_lainnya` DECIMAL(14,2) NULL DEFAULT 0.00 AFTER `total_penjualan`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'metode_pembayaran') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `metode_pembayaran` ENUM(''dp_cicilan'',''lunas'') NULL DEFAULT ''dp_cicilan'' AFTER `total_biaya_lainnya`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'dp_awal') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `dp_awal` DECIMAL(14,2) NULL DEFAULT 0.00 AFTER `metode_pembayaran`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'status_bayar') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `status_bayar` ENUM(''belum_lunas'',''lunas'') NOT NULL DEFAULT ''belum_lunas'' AFTER `dp_awal`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'exporter_ref') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `exporter_ref` VARCHAR(100) NULL DEFAULT NULL AFTER `status_bayar`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'buyer_order_no') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `buyer_order_no` VARCHAR(100) NULL DEFAULT NULL AFTER `exporter_ref`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'buyer_order_date') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `buyer_order_date` DATE NULL DEFAULT NULL AFTER `buyer_order_no`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'hs_code') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `hs_code` VARCHAR(50) NULL DEFAULT NULL AFTER `buyer_order_date`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'detail_packaging') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `detail_packaging` TEXT NULL AFTER `hs_code`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'jumlah_boxes') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `jumlah_boxes` INT NULL DEFAULT NULL AFTER `detail_packaging`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'dimension_size') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `dimension_size` VARCHAR(100) NULL DEFAULT NULL AFTER `jumlah_boxes`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'net_weight_tons') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `net_weight_tons` DECIMAL(12,3) NULL DEFAULT NULL AFTER `dimension_size`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'kontainer_size') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `kontainer_size` VARCHAR(20) NULL DEFAULT NULL AFTER `net_weight_tons`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'notifier_override') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `notifier_override` TEXT NULL AFTER `kontainer_size`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'pre_carriage_by') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `pre_carriage_by` VARCHAR(30) NULL DEFAULT NULL AFTER `notifier_override`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'vessel_flight_no') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `vessel_flight_no` VARCHAR(120) NULL DEFAULT NULL AFTER `pre_carriage_by`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'place_of_receipt') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `place_of_receipt` VARCHAR(150) NULL DEFAULT NULL AFTER `vessel_flight_no`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'port_of_loading') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `port_of_loading` VARCHAR(150) NULL DEFAULT NULL AFTER `place_of_receipt`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'place_of_delivery') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `place_of_delivery` VARCHAR(150) NULL DEFAULT NULL AFTER `port_of_loading`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'country_of_origin') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `country_of_origin` VARCHAR(100) NULL DEFAULT NULL AFTER `place_of_delivery`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'country_final_destination') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `country_final_destination` VARCHAR(100) NULL DEFAULT NULL AFTER `country_of_origin`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'harga_fob_per_ton') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `harga_fob_per_ton` DECIMAL(14,4) NULL DEFAULT NULL AFTER `country_final_destination`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'delivery_payment_term') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `delivery_payment_term` TEXT NULL AFTER `harga_fob_per_ton`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'additional_declaration') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `additional_declaration` TEXT NULL AFTER `delivery_payment_term`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'jumlah_dikirim') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `jumlah_dikirim` DECIMAL(12,2) NULL DEFAULT NULL AFTER `additional_declaration`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'jumlah_tiba') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `jumlah_tiba` DECIMAL(12,2) NULL DEFAULT NULL AFTER `jumlah_dikirim`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'tanggal_pengiriman') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `tanggal_pengiriman` DATE NULL DEFAULT NULL AFTER `jumlah_tiba`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND COLUMN_NAME = 'tanggal_tiba') = 0,
  'ALTER TABLE `bb_penjualan` ADD COLUMN `tanggal_tiba` DATE NULL DEFAULT NULL AFTER `tanggal_pengiriman`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND INDEX_NAME = 'idx_penjualan_jenis') = 0,
  'ALTER TABLE `bb_penjualan` ADD INDEX `idx_penjualan_jenis` (`jenis_transaksi`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND INDEX_NAME = 'idx_penjualan_status') = 0,
  'ALTER TABLE `bb_penjualan` ADD INDEX `idx_penjualan_status` (`status_bayar`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql := IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bb_penjualan' AND INDEX_NAME = 'idx_penjualan_bahan') = 0,
  'ALTER TABLE `bb_penjualan` ADD INDEX `idx_penjualan_bahan` (`sumber_barang`, `id_bahan`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ----------------------------------------------------------------------------
-- 3. VIEW ALIAS & VIEW UTAMA bb_v_stok_bahan (TANPA DEFINER HARDCODE)
-- ----------------------------------------------------------------------------

CREATE OR REPLACE VIEW `bahan_tambahan` AS
SELECT `id`, `nama_bahan`, `satuan`, `jumlah_berat`, `harga_per_satuan`, `total_harga`, `tanggal_beli`, `catatan`, `created_at`, `updated_at`
FROM `bb_bahan_tambahan`;

CREATE OR REPLACE VIEW `karyawan` AS
SELECT `id`, `nama`, `no_wa`, `basic`, `gaji`, `biaya_lembur`, `id_divisi`, `foto_ktp`, `status`, `id_bahan`, `created_at`, `updated_at`, `deleted_at`
FROM `bb_karyawan`;

CREATE OR REPLACE VIEW `packing_fee` AS
SELECT `id`, `jenis_packing`, `nama_biaya`, `biaya_per_kg`, `keterangan`, `created_at`, `updated_at`
FROM `bb_packing_fee`;

CREATE OR REPLACE VIEW `production_division` AS
SELECT `id`, `nama_divisi`, `created_at`, `updated_at`
FROM `bb_production_division`;

CREATE OR REPLACE VIEW `produksi_harian_final` AS
SELECT `id`, `id_pembelian`, `kode_produksi`, `id_penampungan`, `tanggal`, `nama_produk`, `jumlah_kg`, `catatan`, `created_at`, `updated_at`
FROM `bb_produksi_harian_final`;

CREATE OR REPLACE VIEW `produksi_pengeluaran_lain` AS
SELECT `id`, `id_pembelian`, `kode_produksi`, `id_penampungan`, `tanggal`, `jenis_pengeluaran`, `kategori`, `id_bahan_tambahan`, `nama_pengeluaran`, `jumlah`, `satuan`, `harga_satuan`, `total_biaya`, `catatan`, `created_at`, `updated_at`
FROM `bb_produksi_pengeluaran_lain`;

CREATE OR REPLACE VIEW `tarif_lembur` AS
SELECT `id`, `nama_tarif`, `tarif_per_jam`, `keterangan`, `created_at`, `updated_at`
FROM `bb_tarif_lembur`;

CREATE OR REPLACE VIEW `wadah_mutasi` AS
SELECT `id`, `id_wadah`, `kode_produksi`, `id_proses_detail`, `tipe`, `jumlah_kg`, `jumlah_karung`, `keterangan`, `created_at`
FROM `bb_wadah_mutasi`;

CREATE OR REPLACE VIEW `wadah_tahap` AS
SELECT `id`, `kode_produksi`, `id_pembelian`, `id_penampungan`, `nama_tahap`, `nama_wadah`, `berat_per_karung`, `total_masuk`, `total_keluar`, `stok_tersedia`, `catatan`, `created_at`, `updated_at`
FROM `bb_wadah_tahap`;

DROP VIEW IF EXISTS `bb_v_stok_bahan`;

CREATE OR REPLACE VIEW `bb_v_stok_bahan` AS
SELECT
  `bm`.`id` AS `id_bahan`,
  `bm`.`nama_bahan` AS `nama_bahan`,
  `bm`.`satuan` AS `satuan`,
  COALESCE((
    SELECT SUM(COALESCE(`tw_pa`.`total_weight`, `pa`.`berat_nota`, `pa`.`berat_awal`))
    FROM (`bb_pembelian_awal` `pa`
      LEFT JOIN (
        SELECT `transactions`.`container_id` AS `container_id`, SUM(`transactions`.`weight_kg`) AS `total_weight`
        FROM `transactions`
        GROUP BY `transactions`.`container_id`
      ) `tw_pa` ON (`tw_pa`.`container_id` = `pa`.`id_kontainer`)
    )
    WHERE (`pa`.`id_bahan` = `bm`.`id`)
  ), 0) AS `total_kirim`,
  COALESCE((
    SELECT SUM(COALESCE(`bpt`.`susut_kg`, `bkt_pa`.`susut_kg`, 0))
    FROM ((`bb_pembelian_awal` `pa`
      LEFT JOIN `bb_pembelian_timbang` `bpt` ON (`bpt`.`id_pembelian` = `pa`.`id`))
      LEFT JOIN `bb_kontainer_timbang` `bkt_pa` ON (`bkt_pa`.`id_kontainer` = `pa`.`id_kontainer`))
    WHERE (`pa`.`id_bahan` = `bm`.`id`)
  ), 0) AS `total_susut_jalan`,
  COALESCE((
    SELECT SUM(COALESCE(`bpt`.`berat_sampai`, `bkt_pa`.`berat_sampai`, `pa`.`berat_nota`, `pa`.`berat_awal`))
    FROM ((`bb_pembelian_awal` `pa`
      LEFT JOIN `bb_pembelian_timbang` `bpt` ON (`bpt`.`id_pembelian` = `pa`.`id`))
      LEFT JOIN `bb_kontainer_timbang` `bkt_pa` ON (`bkt_pa`.`id_kontainer` = `pa`.`id_kontainer`))
    WHERE (`pa`.`id_bahan` = `bm`.`id`)
  ), 0) AS `total_sampai`,
  COALESCE((
    SELECT SUM(COALESCE(`bpt`.`berat_sampai`, `bkt_pa`.`berat_sampai`, `pa`.`berat_nota`, `pa`.`berat_awal`))
    FROM ((`bb_pembelian_awal` `pa`
      LEFT JOIN `bb_pembelian_timbang` `bpt` ON (`bpt`.`id_pembelian` = `pa`.`id`))
      LEFT JOIN `bb_kontainer_timbang` `bkt_pa` ON (`bkt_pa`.`id_kontainer` = `pa`.`id_kontainer`))
    WHERE (`pa`.`id_bahan` = `bm`.`id`)
  ), 0) AS `total_beli`,
  COALESCE((
    SELECT SUM(`pd`.`berat_masuk`)
    FROM (((`bb_proses_detail` `pd`
      LEFT JOIN `bb_pembelian_awal` `pa_p` ON (`pa_p`.`id` = `pd`.`id_pembelian`))
      LEFT JOIN `bb_penampungan` `pn_p` ON (`pn_p`.`id` = `pd`.`id_penampungan`))
      LEFT JOIN `bb_proses_master` `pm_p` ON (`pm_p`.`id` = `pd`.`id_proses_master`))
    WHERE (
      (`pd`.`tahap_ke` = 0)
      AND (`pd`.`status` <> 'batal')
      AND (
        (`pa_p`.`id_bahan` = `bm`.`id`)
        OR ((`pd`.`id_pembelian` IS NULL) AND (`pn_p`.`id_bahan` = `bm`.`id`))
        OR ((`pd`.`id_pembelian` IS NULL) AND (`pd`.`id_penampungan` IS NULL) AND (`pd`.`id_kontainer` IS NOT NULL)
            AND ((SELECT `pa_k`.`id_bahan` FROM `bb_pembelian_awal` `pa_k` WHERE (`pa_k`.`id_kontainer` = `pd`.`id_kontainer`) LIMIT 1) = `bm`.`id`))
        OR ((`pd`.`id_pembelian` IS NULL) AND (`pd`.`id_penampungan` IS NULL) AND (`pd`.`id_kontainer` IS NULL) AND (`pm_p`.`id_bahan` = `bm`.`id`))
      )
    )
  ), 0) AS `total_proses`,
  COALESCE((
    SELECT SUM(
      CASE
        WHEN `pj`.`jenis_transaksi` = 'export' THEN COALESCE(`pj`.`qty`, `pj`.`berat_jual`, 0)
        ELSE COALESCE(`pj`.`jumlah_dikirim`, `pj`.`berat_jual`, 0)
      END
    )
    FROM `bb_penjualan` `pj`
    WHERE (`pj`.`sumber_barang` = 'stok_bahan' AND `pj`.`id_bahan` = `bm`.`id`)
  ), 0) AS `total_terjual`,
  (
    COALESCE((
      SELECT SUM(COALESCE(`bpt`.`berat_sampai`, `bkt_pa`.`berat_sampai`, `pa`.`berat_nota`, `pa`.`berat_awal`))
      FROM ((`bb_pembelian_awal` `pa`
        LEFT JOIN `bb_pembelian_timbang` `bpt` ON (`bpt`.`id_pembelian` = `pa`.`id`))
        LEFT JOIN `bb_kontainer_timbang` `bkt_pa` ON (`bkt_pa`.`id_kontainer` = `pa`.`id_kontainer`))
      WHERE (`pa`.`id_bahan` = `bm`.`id`)
    ), 0)
    - COALESCE((
      SELECT SUM(`pd`.`berat_masuk`)
      FROM (((`bb_proses_detail` `pd`
        LEFT JOIN `bb_pembelian_awal` `pa_p` ON (`pa_p`.`id` = `pd`.`id_pembelian`))
        LEFT JOIN `bb_penampungan` `pn_p` ON (`pn_p`.`id` = `pd`.`id_penampungan`))
        LEFT JOIN `bb_proses_master` `pm_p` ON (`pm_p`.`id` = `pd`.`id_proses_master`))
      WHERE (
        (`pd`.`tahap_ke` = 0)
        AND (`pd`.`status` <> 'batal')
        AND (
          (`pa_p`.`id_bahan` = `bm`.`id`)
          OR ((`pd`.`id_pembelian` IS NULL) AND (`pn_p`.`id_bahan` = `bm`.`id`))
          OR ((`pd`.`id_pembelian` IS NULL) AND (`pd`.`id_penampungan` IS NULL) AND (`pd`.`id_kontainer` IS NOT NULL)
              AND ((SELECT `pa_k`.`id_bahan` FROM `bb_pembelian_awal` `pa_k` WHERE (`pa_k`.`id_kontainer` = `pd`.`id_kontainer`) LIMIT 1) = `bm`.`id`))
          OR ((`pd`.`id_pembelian` IS NULL) AND (`pd`.`id_penampungan` IS NULL) AND (`pd`.`id_kontainer` IS NULL) AND (`pm_p`.`id_bahan` = `bm`.`id`))
        )
      )
    ), 0)
    - COALESCE((
      SELECT SUM(
        CASE
          WHEN `pj`.`jenis_transaksi` = 'export' THEN COALESCE(`pj`.`qty`, `pj`.`berat_jual`, 0)
          ELSE COALESCE(`pj`.`jumlah_dikirim`, `pj`.`berat_jual`, 0)
        END
      )
      FROM `bb_penjualan` `pj`
      WHERE (`pj`.`sumber_barang` = 'stok_bahan' AND `pj`.`id_bahan` = `bm`.`id`)
    ), 0)
  ) AS `stok_tersedia`
FROM `bb_bahan_master` `bm`
WHERE (`bm`.`deleted_at` IS NULL)
ORDER BY `bm`.`nama_bahan`;

-- ----------------------------------------------------------------------------
-- 4. DATA SEED MASTER & SINKRONISASI DATA EKSISTING
-- ----------------------------------------------------------------------------

INSERT INTO `bb_data_bank` (`company_name`, `usd_account_number`, `swift_code`, `bank_name`, `branch_bank`)
SELECT 'PT. Alsharif Jaya Grup', '5730808889', 'CENAIDJA', 'PT. Bank Central Asia Tbk', 'C\'one Plaza Jakarta'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `bb_data_bank` LIMIT 1);

INSERT IGNORE INTO `bb_pelabuhan` (`jenis`, `nama_pelabuhan`) VALUES
  ('loading', 'TANJUNG PERAK ( SURABAYA )'),
  ('loading', 'TANJUNG PRIUK (JAKARTA)'),
  ('delivery', 'Dammam Port');

INSERT INTO `bb_tarif_lembur` (`nama_tarif`, `tarif_per_jam`, `keterangan`)
SELECT 'Tarif Lembur Standar', 10000.00, 'Tarif lembur terpusat per jam untuk seluruh karyawan produksi'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `bb_tarif_lembur` LIMIT 1);

INSERT INTO `bb_production_division` (`nama_divisi`)
SELECT v.nama_divisi
FROM (
  SELECT 'Packing' AS nama_divisi
  UNION ALL SELECT 'Mixer'
  UNION ALL SELECT 'Blending'
  UNION ALL SELECT 'cetak'
  UNION ALL SELECT 'rotary'
) v
WHERE NOT EXISTS (SELECT 1 FROM `bb_production_division` LIMIT 1);

INSERT INTO `bb_packing_fee` (`jenis_packing`, `nama_biaya`, `biaya_per_kg`, `keterangan`)
SELECT v.jenis_packing, v.nama_biaya, v.biaya_per_kg, v.keterangan
FROM (
  SELECT 'inner' AS jenis_packing, 'Packing Inner' AS nama_biaya, 500.00 AS biaya_per_kg, 'Packing memasukkan ke plastik kecil' AS keterangan
  UNION ALL SELECT 'master', 'Packing Master < 20 kg', 1000.00, 'Packing memasukkan dari plastik kecil ke kardus (< 20 kg)'
  UNION ALL SELECT 'master', 'Packing Master > 20 kg', 1200.00, 'Packing memasukkan dari plastik kecil ke kardus (> 20 kg)'
) v
WHERE NOT EXISTS (SELECT 1 FROM `bb_packing_fee` LIMIT 1);

UPDATE `bb_penjualan`
SET `status_bayar` = 'lunas', `metode_pembayaran` = 'lunas'
WHERE `id` IN (
  SELECT t.id FROM (
    SELECT `id` FROM `bb_penjualan` WHERE `id_bahan` IS NULL AND `total_penjualan` > 0
  ) AS t
);

SET FOREIGN_KEY_CHECKS = 1;
