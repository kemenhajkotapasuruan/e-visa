<?php
/**
 * Skrip Migrasi & Inisialisasi Database MySQL `db_silahut_evisa`
 * - Membuat database `db_silahut_evisa` beserta 6 tabel utama berindeks
 * - Memigrasikan seluruh data JSON (lembaga, users, tenant_settings, biovisa_records, jamaah_master, sync_logs) ke MySQL
 * - Mengekspor berkas dump SQL standar ke `database/db_silahut_evisa.sql`
 */

require_once __DIR__ . '/../config.php';

$pdo = Database::pdo();
if (!$pdo) {
    fwrite(STDERR, "Gagal terhubung ke MySQL (127.0.0.1:3306). Pastikan layanan MySQL di Laragon sudah menyala.\n");
    exit(1);
}

Database::migrateJsonToMysqlIfNeeded(true);

$counts = [
    'lembaga'         => (int)$pdo->query("SELECT COUNT(*) FROM `lembaga`")->fetchColumn(),
    'users'           => (int)$pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn(),
    'tenant_settings' => (int)$pdo->query("SELECT COUNT(*) FROM `tenant_settings`")->fetchColumn(),
    'biovisa_records' => (int)$pdo->query("SELECT COUNT(*) FROM `biovisa_records`")->fetchColumn(),
    'jamaah_master'   => (int)$pdo->query("SELECT COUNT(*) FROM `jamaah_master`")->fetchColumn(),
    'sync_logs'       => (int)$pdo->query("SELECT COUNT(*) FROM `sync_logs`")->fetchColumn(),
];

echo "=== MIGRASI DATABASE MYSQL (db_silahut_evisa) BERHASIL ===\n";
foreach ($counts as $tbl => $cnt) {
    echo sprintf(" - Tabel %-18s : %d baris\n", $tbl, $cnt);
}

// Buat juga file dump SQL skema database (tanpa menyertakan password_hash / kredensial sensitif di dump statis)
$sqlSchema = <<<'SQL'
-- ============================================================================
-- Skema Database MySQL: db_silahut_evisa (SILAHUT E-VISA Kemenhaj Pasuruan)
-- ============================================================================
CREATE DATABASE IF NOT EXISTS `db_silahut_evisa` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `db_silahut_evisa`;

CREATE TABLE IF NOT EXISTS `lembaga` (
    `id` VARCHAR(64) NOT NULL,
    `slug` VARCHAR(64) NOT NULL,
    `nama` VARCHAR(191) NOT NULL,
    `source_email` VARCHAR(191) NOT NULL DEFAULT '',
    `target_gdrive_email` VARCHAR(191) NOT NULL DEFAULT '',
    `gdrive_folder_name` VARCHAR(191) NOT NULL DEFAULT '',
    `gas_gdrive_webapp_url` TEXT,
    `gas_gmail_webapp_url` TEXT,
    `source_accounts_json` MEDIUMTEXT,
    `aktif` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` VARCHAR(32) NOT NULL DEFAULT '',
    `updated_at` VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_lembaga_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` VARCHAR(64) NOT NULL,
    `username` VARCHAR(64) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `nama` VARCHAR(191) NOT NULL DEFAULT '',
    `role` VARCHAR(32) NOT NULL DEFAULT 'admin',
    `lembaga_id` VARCHAR(64) DEFAULT NULL,
    `aktif` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` VARCHAR(32) NOT NULL DEFAULT '',
    `password_updated_at` VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_users_username` (`username`),
    KEY `idx_users_lembaga` (`lembaga_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tenant_settings` (
    `lembaga_slug` VARCHAR(64) NOT NULL,
    `settings_json` MEDIUMTEXT NOT NULL,
    `updated_at` VARCHAR(32) NOT NULL DEFAULT '',
    PRIMARY KEY (`lembaga_slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `biovisa_records` (
    `lembaga_slug` VARCHAR(64) NOT NULL,
    `id` VARCHAR(64) NOT NULL,
    `paspor` VARCHAR(32) NOT NULL DEFAULT '',
    `nama` VARCHAR(191) NOT NULL DEFAULT '',
    `enrollment_id` VARCHAR(64) NOT NULL DEFAULT '',
    `enrollment_time` VARCHAR(32) NOT NULL DEFAULT '',
    `filename` VARCHAR(255) NOT NULL DEFAULT '',
    `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
    `size_kb` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    `message_id` VARCHAR(128) NOT NULL DEFAULT '',
    `source_account_email` VARCHAR(191) NOT NULL DEFAULT '',
    `source_account_label` VARCHAR(191) NOT NULL DEFAULT '',
    `gdrive_uploaded` TINYINT(1) NOT NULL DEFAULT 0,
    `gdrive_file_id` VARCHAR(128) NOT NULL DEFAULT '',
    `gdrive_url` TEXT,
    `siskohat_uploaded` TINYINT(1) NOT NULL DEFAULT 0,
    `siskohat_uploaded_at` VARCHAR(32) NOT NULL DEFAULT '',
    `processed_at` VARCHAR(32) NOT NULL DEFAULT '',
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `payload_json` MEDIUMTEXT NOT NULL,
    PRIMARY KEY (`lembaga_slug`, `id`),
    KEY `idx_bv_slug_paspor` (`lembaga_slug`, `paspor`),
    KEY `idx_bv_slug_order` (`lembaga_slug`, `sort_order`),
    KEY `idx_bv_id` (`id`),
    KEY `idx_bv_paspor` (`paspor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jamaah_master` (
    `lembaga_slug` VARCHAR(64) NOT NULL,
    `paspor` VARCHAR(32) NOT NULL,
    `nama` VARCHAR(191) NOT NULL DEFAULT '',
    `kloter` VARCHAR(64) NOT NULL DEFAULT '',
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`lembaga_slug`, `paspor`),
    KEY `idx_jm_slug_order` (`lembaga_slug`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sync_logs` (
    `seq` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `lembaga_slug` VARCHAR(64) NOT NULL,
    `log_id` VARCHAR(64) NOT NULL DEFAULT '',
    `log_time` VARCHAR(32) NOT NULL DEFAULT '',
    `log_type` VARCHAR(24) NOT NULL DEFAULT 'info',
    `message` TEXT NOT NULL,
    `context_json` TEXT,
    PRIMARY KEY (`seq`),
    KEY `idx_logs_slug_seq` (`lembaga_slug`, `seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

file_put_contents(__DIR__ . '/schema_db_silahut_evisa.sql', $sqlSchema);
echo "File skema SQL tersimpan di: database/schema_db_silahut_evisa.sql\n";
