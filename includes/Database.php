<?php
/**
 * Database Engine MySQL (PDO) untuk SILAHUT E-VISA
 * - Otomatis membuat database `db_silahut_evisa` dan tabel-tabel terindeks saat pertama kali dijalankan
 * - Otomatis memigrasikan data JSON lama (lembaga, users, settings, records, jamaah_master, sync_logs) ke MySQL
 * - Menyediakan in-memory cache per request agar pembacaan berulang sangat ringan (0 overhead disk I/O)
 * - Fallback transparan ke JSON jika layanan MySQL sedang dimatikan
 */

final class Database
{
    public const DB_HOST = '127.0.0.1';
    public const DB_PORT = 3306;
    public const DB_NAME = 'db_silahut_evisa';
    public const DB_USER = 'root';
    public const DB_PASS = '';

    private static ?\PDO $pdo = null;
    private static bool $connectionAttempted = false;
    private static bool $schemaEnsured = false;

    /** @var array<string, array> Cache in-memory selama 1 siklus HTTP request */
    private static array $recordsCache = [];
    private static array $settingsCache = [];
    private static ?array $lembagaCache = null;
    private static ?array $usersCache = null;

    public static function pdo(): ?\PDO
    {
        if (self::$connectionAttempted) {
            return self::$pdo;
        }
        self::$connectionAttempted = true;

        if (!extension_loaded('pdo_mysql')) {
            return null;
        }

        $host = getenv('EVISA_DB_HOST') ?: self::DB_HOST;
        $port = (int)(getenv('EVISA_DB_PORT') ?: self::DB_PORT);
        $db   = getenv('EVISA_DB_NAME') ?: self::DB_NAME;
        $user = getenv('EVISA_DB_USER') ?: self::DB_USER;
        $pass = getenv('EVISA_DB_PASS') !== false ? (string)getenv('EVISA_DB_PASS') : self::DB_PASS;

        $markerFile = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . '.mysql_schema_ready_v1';
        $isReady = is_file($markerFile);

        $options = [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
            \PDO::ATTR_TIMEOUT            => 2,
            \PDO::ATTR_PERSISTENT         => true,
        ];

        try {
            if ($isReady) {
                $dsnWithDb = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
                self::$pdo = new \PDO($dsnWithDb, $user, $pass, $options);
                self::$schemaEnsured = true;
                return self::$pdo;
            }
        } catch (\Throwable $e) {
            // Jika database belum ada, lanjutkan ke blok inisialisasi di bawah
        }

        try {
            $dsnNoDb = "mysql:host={$host};port={$port};charset=utf8mb4";
            $tmpPdo = new \PDO($dsnNoDb, $user, $pass, $options);
            $tmpPdo->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $tmpPdo->exec("USE `{$db}`");
            self::$pdo = $tmpPdo;
            self::ensureSchemaAndMigrate();
            if (is_dir(dirname($markerFile))) {
                @file_put_contents($markerFile, date('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            self::$pdo = null;
        }

        return self::$pdo;
    }

    public static function isAvailable(): bool
    {
        return self::pdo() !== null;
    }

    public static function clearCache(?string $slug = null): void
    {
        if ($slug !== null) {
            unset(self::$recordsCache[$slug], self::$settingsCache[$slug]);
        } else {
            self::$recordsCache = [];
            self::$settingsCache = [];
            self::$lembagaCache = null;
            self::$usersCache = null;
        }
    }

    private static function ensureSchemaAndMigrate(): void
    {
        if (self::$schemaEnsured || !self::$pdo) {
            return;
        }
        self::$schemaEnsured = true;

        $pdo = self::$pdo;

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `tenant_settings` (
                `lembaga_slug` VARCHAR(64) NOT NULL,
                `settings_json` MEDIUMTEXT NOT NULL,
                `updated_at` VARCHAR(32) NOT NULL DEFAULT '',
                PRIMARY KEY (`lembaga_slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `jamaah_master` (
                `lembaga_slug` VARCHAR(64) NOT NULL,
                `paspor` VARCHAR(32) NOT NULL,
                `nama` VARCHAR(191) NOT NULL DEFAULT '',
                `kloter` VARCHAR(64) NOT NULL DEFAULT '',
                `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`lembaga_slug`, `paspor`),
                KEY `idx_jm_slug_order` (`lembaga_slug`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::migrateJsonToMysqlIfNeeded();
    }

    /**
     * Migrasikan data dari berkas JSON ke MySQL secara otomatis bila tabel MySQL masih kosong.
     */
    public static function migrateJsonToMysqlIfNeeded(bool $force = false): void
    {
        $pdo = self::$pdo;
        if (!$pdo) {
            return;
        }

        // 1. Migrasi Lembaga
        $lemCount = (int)$pdo->query("SELECT COUNT(*) FROM `lembaga`")->fetchColumn();
        if ($force || $lemCount === 0) {
            $lemFile = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'lembaga.json';
            $lemList = is_file($lemFile) ? (json_decode((string)@file_get_contents($lemFile), true) ?: []) : [];
            if (!empty($lemList)) {
                self::saveLembagaList($lemList, false);
            }
        }

        // 2. Migrasi Users
        $usrCount = (int)$pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
        if ($force || $usrCount === 0) {
            $usrFile = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'users.json';
            $usrList = is_file($usrFile) ? (json_decode((string)@file_get_contents($usrFile), true) ?: []) : [];
            if (!empty($usrList)) {
                self::saveUsersList($usrList, false);
            }
        }

        // 3. Migrasi data masing-masing tenant (storage/lembaga/{slug}/data/*)
        $baseLembagaDir = STORAGE_DIR . DIRECTORY_SEPARATOR . 'lembaga';
        $slugs = ['phu-pasuruan'];
        if (is_dir($baseLembagaDir)) {
            foreach (glob($baseLembagaDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $s = basename($dir);
                if ($s !== '' && !in_array($s, $slugs, true)) {
                    $slugs[] = $s;
                }
            }
        }

        foreach ($slugs as $slug) {
            $tDataDir = $baseLembagaDir . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'data';
            if (!is_dir($tDataDir) && $slug === 'phu-pasuruan') {
                $tDataDir = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data';
            }

            // Settings
            $stmtSet = $pdo->prepare("SELECT COUNT(*) FROM `tenant_settings` WHERE `lembaga_slug` = ?");
            $stmtSet->execute([$slug]);
            if ($force || (int)$stmtSet->fetchColumn() === 0) {
                $setFile = $tDataDir . DIRECTORY_SEPARATOR . 'settings.json';
                if (is_file($setFile)) {
                    $setArr = json_decode((string)@file_get_contents($setFile), true);
                    if (is_array($setArr)) {
                        self::saveTenantSettings($slug, $setArr, false);
                    }
                }
            }

            // Biovisa Records
            $stmtRec = $pdo->prepare("SELECT COUNT(*) FROM `biovisa_records` WHERE `lembaga_slug` = ?");
            $stmtRec->execute([$slug]);
            if ($force || (int)$stmtRec->fetchColumn() === 0) {
                $recFile = $tDataDir . DIRECTORY_SEPARATOR . 'records.json';
                if (is_file($recFile)) {
                    $recArr = json_decode((string)@file_get_contents($recFile), true);
                    if (is_array($recArr) && !empty($recArr)) {
                        self::saveTenantRecords($slug, $recArr, false);
                    }
                }
            }

            // Jamaah Master
            $stmtJm = $pdo->prepare("SELECT COUNT(*) FROM `jamaah_master` WHERE `lembaga_slug` = ?");
            $stmtJm->execute([$slug]);
            if ($force || (int)$stmtJm->fetchColumn() === 0) {
                $jmFile = $tDataDir . DIRECTORY_SEPARATOR . 'jamaah_master.json';
                if (is_file($jmFile)) {
                    $jmArr = json_decode((string)@file_get_contents($jmFile), true);
                    if (is_array($jmArr) && !empty($jmArr)) {
                        self::saveTenantJamaah($slug, $jmArr, false);
                    }
                }
            }

            // Sync Logs
            $stmtLg = $pdo->prepare("SELECT COUNT(*) FROM `sync_logs` WHERE `lembaga_slug` = ?");
            $stmtLg->execute([$slug]);
            if ($force || (int)$stmtLg->fetchColumn() === 0) {
                $lgFile = $tDataDir . DIRECTORY_SEPARATOR . 'sync_logs.json';
                if (is_file($lgFile)) {
                    $lgArr = json_decode((string)@file_get_contents($lgFile), true);
                    if (is_array($lgArr) && !empty($lgArr)) {
                        self::saveTenantLogs($slug, $lgArr, false);
                    }
                }
            }
        }
    }

    // =========================================================================
    // LEMBAGA & USERS (AUTH)
    // =========================================================================

    public static function getLembagaList(): ?array
    {
        if (self::$lembagaCache !== null) {
            return self::$lembagaCache;
        }
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $rows = $pdo->query("SELECT * FROM `lembaga` ORDER BY `created_at` ASC, `id` ASC")->fetchAll();
        if (empty($rows)) {
            return [];
        }
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id' => $r['id'],
                'slug' => $r['slug'],
                'nama' => $r['nama'],
                'source_email' => $r['source_email'],
                'target_gdrive_email' => $r['target_gdrive_email'],
                'gdrive_folder_name' => $r['gdrive_folder_name'],
                'gas_gdrive_webapp_url' => $r['gas_gdrive_webapp_url'] ?? '',
                'gas_gmail_webapp_url' => $r['gas_gmail_webapp_url'] ?? '',
                'source_accounts' => json_decode((string)($r['source_accounts_json'] ?? '[]'), true) ?: [],
                'aktif' => !empty($r['aktif']),
                'created_at' => $r['created_at'],
                'updated_at' => $r['updated_at'] ?: $r['created_at'],
            ];
        }
        self::$lembagaCache = $list;
        return $list;
    }

    public static function saveLembagaList(array $list, bool $mirrorJson = true): bool
    {
        self::$lembagaCache = array_values($list);
        $pdo = self::pdo();
        if ($pdo) {
            $pdo->beginTransaction();
            try {
                $pdo->exec("DELETE FROM `lembaga`");
                $stmt = $pdo->prepare("
                    INSERT INTO `lembaga`
                    (`id`, `slug`, `nama`, `source_email`, `target_gdrive_email`, `gdrive_folder_name`,
                     `gas_gdrive_webapp_url`, `gas_gmail_webapp_url`, `source_accounts_json`, `aktif`, `created_at`, `updated_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($list as $lem) {
                    if (!is_array($lem)) continue;
                    $slug = trim((string)($lem['slug'] ?? ''));
                    if ($slug === '') continue;
                    $id = trim((string)($lem['id'] ?? ('lem_' . substr(md5($slug), 0, 10))));
                    $stmt->execute([
                        $id,
                        $slug,
                        (string)($lem['nama'] ?? $slug),
                        (string)($lem['source_email'] ?? ''),
                        (string)($lem['target_gdrive_email'] ?? ''),
                        (string)($lem['gdrive_folder_name'] ?? ''),
                        (string)($lem['gas_gdrive_webapp_url'] ?? ''),
                        (string)($lem['gas_gmail_webapp_url'] ?? ''),
                        json_encode($lem['source_accounts'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        !isset($lem['aktif']) || !empty($lem['aktif']) ? 1 : 0,
                        (string)($lem['created_at'] ?? date('Y-m-d H:i:s')),
                        (string)($lem['updated_at'] ?? date('Y-m-d H:i:s')),
                    ]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }
        if ($mirrorJson) {
            $lemFile = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'lembaga.json';
            $json = json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            @file_put_contents($lemFile, $json, LOCK_EX);
        }
        return true;
    }

    public static function getUsersList(): ?array
    {
        if (self::$usersCache !== null) {
            return self::$usersCache;
        }
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $rows = $pdo->query("SELECT * FROM `users` ORDER BY `created_at` ASC, `id` ASC")->fetchAll();
        if (empty($rows)) {
            return [];
        }
        $list = [];
        foreach ($rows as $r) {
            $item = [
                'id' => $r['id'],
                'username' => $r['username'],
                'password_hash' => $r['password_hash'],
                'nama' => $r['nama'],
                'role' => $r['role'],
                'lembaga_id' => $r['lembaga_id'],
                'aktif' => !empty($r['aktif']),
                'created_at' => $r['created_at'],
            ];
            if (!empty($r['password_updated_at'])) {
                $item['password_updated_at'] = $r['password_updated_at'];
            }
            $list[] = $item;
        }
        self::$usersCache = $list;
        return $list;
    }

    public static function saveUsersList(array $users, bool $mirrorJson = true): bool
    {
        self::$usersCache = array_values($users);
        $pdo = self::pdo();
        if ($pdo) {
            $pdo->beginTransaction();
            try {
                $pdo->exec("DELETE FROM `users`");
                $stmt = $pdo->prepare("
                    INSERT INTO `users`
                    (`id`, `username`, `password_hash`, `nama`, `role`, `lembaga_id`, `aktif`, `created_at`, `password_updated_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($users as $u) {
                    if (!is_array($u)) continue;
                    $uname = trim((string)($u['username'] ?? ''));
                    if ($uname === '') continue;
                    $stmt->execute([
                        (string)($u['id'] ?? ('usr_' . uniqid())),
                        $uname,
                        (string)($u['password_hash'] ?? ''),
                        (string)($u['nama'] ?? $uname),
                        (string)($u['role'] ?? 'admin'),
                        !empty($u['lembaga_id']) ? (string)$u['lembaga_id'] : null,
                        !isset($u['aktif']) || !empty($u['aktif']) ? 1 : 0,
                        (string)($u['created_at'] ?? date('Y-m-d H:i:s')),
                        (string)($u['password_updated_at'] ?? ''),
                    ]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }
        if ($mirrorJson) {
            $usrFile = STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'users.json';
            $json = json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            @file_put_contents($usrFile, $json, LOCK_EX);
        }
        return true;
    }

    // =========================================================================
    // TENANT SETTINGS
    // =========================================================================

    public static function getTenantSettings(string $slug): ?array
    {
        if (isset(self::$settingsCache[$slug])) {
            return self::$settingsCache[$slug];
        }
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT `settings_json` FROM `tenant_settings` WHERE `lembaga_slug` = ? LIMIT 1");
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        if (!$row || empty($row['settings_json'])) {
            return [];
        }
        $decoded = json_decode((string)$row['settings_json'], true);
        if (!is_array($decoded)) {
            return [];
        }
        self::$settingsCache[$slug] = $decoded;
        return $decoded;
    }

    public static function saveTenantSettings(string $slug, array $settings, bool $mirrorJson = true): bool
    {
        self::$settingsCache[$slug] = $settings;
        $pdo = self::pdo();
        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($pdo) {
            $stmt = $pdo->prepare("
                INSERT INTO `tenant_settings` (`lembaga_slug`, `settings_json`, `updated_at`)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE `settings_json` = VALUES(`settings_json`), `updated_at` = VALUES(`updated_at`)
            ");
            $stmt->execute([$slug, $json, date('Y-m-d H:i:s')]);
        }
        if ($mirrorJson) {
            $file = STORAGE_DIR . DIRECTORY_SEPARATOR . 'lembaga' . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settings.json';
            if (is_dir(dirname($file))) {
                @file_put_contents($file, $json, LOCK_EX);
            }
            if ($slug === 'phu-pasuruan') {
                @file_put_contents(STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settings.json', $json, LOCK_EX);
            }
        }
        return true;
    }

    // =========================================================================
    // BIOVISA RECORDS (INDEXED MYSQL TABLE)
    // =========================================================================

    public static function getTenantRecords(string $slug): ?array
    {
        if (isset(self::$recordsCache[$slug])) {
            return self::$recordsCache[$slug];
        }
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $stmt = $pdo->prepare("
            SELECT `payload_json`
            FROM `biovisa_records`
            WHERE `lembaga_slug` = ?
            ORDER BY `sort_order` ASC, `processed_at` DESC
        ");
        $stmt->execute([$slug]);
        $rows = $stmt->fetchAll();
        $records = [];
        foreach ($rows as $row) {
            $item = json_decode((string)$row['payload_json'], true);
            if (is_array($item)) {
                $records[] = $item;
            }
        }
        self::$recordsCache[$slug] = $records;
        return $records;
    }

    public static function saveTenantRecords(string $slug, array $records, bool $mirrorJson = true): bool
    {
        $cleanList = array_values($records);
        self::$recordsCache[$slug] = $cleanList;
        $pdo = self::pdo();
        if ($pdo) {
            $pdo->beginTransaction();
            try {
                $delStmt = $pdo->prepare("DELETE FROM `biovisa_records` WHERE `lembaga_slug` = ?");
                $delStmt->execute([$slug]);

                $insStmt = $pdo->prepare("
                    INSERT INTO `biovisa_records`
                    (`lembaga_slug`, `id`, `paspor`, `nama`, `enrollment_id`, `enrollment_time`, `filename`,
                     `size_bytes`, `size_kb`, `message_id`, `source_account_email`, `source_account_label`,
                     `gdrive_uploaded`, `gdrive_file_id`, `gdrive_url`, `siskohat_uploaded`, `siskohat_uploaded_at`,
                     `processed_at`, `sort_order`, `payload_json`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                foreach ($cleanList as $idx => $r) {
                    if (!is_array($r)) continue;
                    $recId = trim((string)($r['id'] ?? ('bv_' . uniqid())));
                    $r['id'] = $recId;
                    $insStmt->execute([
                        $slug,
                        $recId,
                        strtoupper(trim((string)($r['paspor'] ?? ''))),
                        strtoupper(trim((string)($r['nama'] ?? ''))),
                        (string)($r['enrollment_id'] ?? ''),
                        (string)($r['enrollment_time'] ?? ''),
                        (string)($r['filename'] ?? ''),
                        (int)($r['size_bytes'] ?? 0),
                        (float)($r['size_kb'] ?? 0),
                        (string)($r['message_id'] ?? ''),
                        (string)($r['source_account_email'] ?? ($r['to_email'] ?? '')),
                        (string)($r['source_account_label'] ?? ''),
                        !empty($r['gdrive_uploaded']) ? 1 : 0,
                        (string)($r['gdrive_file_id'] ?? ''),
                        (string)($r['gdrive_url'] ?? ''),
                        !empty($r['siskohat_uploaded']) ? 1 : 0,
                        (string)($r['siskohat_uploaded_at'] ?? ''),
                        (string)($r['processed_at'] ?? date('Y-m-d H:i:s')),
                        $idx,
                        json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }
        if ($mirrorJson) {
            $json = json_encode($cleanList, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $file = STORAGE_DIR . DIRECTORY_SEPARATOR . 'lembaga' . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'records.json';
            if (is_dir(dirname($file))) {
                @file_put_contents($file, $json, LOCK_EX);
            }
            if ($slug === 'phu-pasuruan') {
                @file_put_contents(STORAGE_DIR . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'records.json', $json, LOCK_EX);
            }
        }
        return true;
    }

    /**
     * Cari slug tenant pemilik recordId secara cepat lewat INDEX MySQL `idx_bv_id`.
     */
    public static function findRecordTenantSlug(string $recordId): ?string
    {
        $pdo = self::pdo();
        if (!$pdo || $recordId === '') {
            return null;
        }
        $stmt = $pdo->prepare("SELECT `lembaga_slug` FROM `biovisa_records` WHERE `id` = ? LIMIT 1");
        $stmt->execute([$recordId]);
        $slug = $stmt->fetchColumn();
        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    // =========================================================================
    // JAMAAH MASTER & SYNC LOGS
    // =========================================================================

    public static function getTenantJamaah(string $slug): ?array
    {
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT `nama`, `paspor`, `kloter` FROM `jamaah_master` WHERE `lembaga_slug` = ? ORDER BY `sort_order` ASC");
        $stmt->execute([$slug]);
        return $stmt->fetchAll();
    }

    public static function saveTenantJamaah(string $slug, array $list, bool $mirrorJson = true): bool
    {
        $pdo = self::pdo();
        if ($pdo) {
            $pdo->beginTransaction();
            try {
                $del = $pdo->prepare("DELETE FROM `jamaah_master` WHERE `lembaga_slug` = ?");
                $del->execute([$slug]);
                $ins = $pdo->prepare("INSERT INTO `jamaah_master` (`lembaga_slug`, `paspor`, `nama`, `kloter`, `sort_order`) VALUES (?, ?, ?, ?, ?)");
                foreach (array_values($list) as $idx => $item) {
                    if (!is_array($item)) continue;
                    $p = strtoupper(trim((string)($item['paspor'] ?? '')));
                    if ($p === '') continue;
                    $ins->execute([
                        $slug,
                        $p,
                        strtoupper(trim((string)($item['nama'] ?? ''))),
                        (string)($item['kloter'] ?? ''),
                        $idx
                    ]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }
        if ($mirrorJson) {
            $json = json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $file = STORAGE_DIR . DIRECTORY_SEPARATOR . 'lembaga' . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'jamaah_master.json';
            if (is_dir(dirname($file))) {
                @file_put_contents($file, $json, LOCK_EX);
            }
        }
        return true;
    }

    public static function getTenantLogs(string $slug, int $limit = 150): ?array
    {
        $pdo = self::pdo();
        if (!$pdo) {
            return null;
        }
        $stmt = $pdo->prepare("
            SELECT `log_id`, `log_time`, `log_type`, `message`, `context_json`
            FROM `sync_logs`
            WHERE `lembaga_slug` = ?
            ORDER BY `seq` DESC
            LIMIT " . max(1, min(500, $limit))
        );
        $stmt->execute([$slug]);
        $rows = $stmt->fetchAll();
        $logs = [];
        foreach ($rows as $r) {
            $logs[] = [
                'id' => $r['log_id'],
                'time' => $r['log_time'],
                'type' => $r['log_type'],
                'message' => $r['message'],
                'context' => json_decode((string)($r['context_json'] ?? '[]'), true) ?: []
            ];
        }
        return $logs;
    }

    public static function addTenantLog(string $slug, string $type, string $message, array $context = []): bool
    {
        $pdo = self::pdo();
        if (!$pdo) {
            return false;
        }
        // Cek entri terakhir agar tidak duplikat spam beruntun
        $lastStmt = $pdo->prepare("SELECT `seq`, `log_type`, `message` FROM `sync_logs` WHERE `lembaga_slug` = ? ORDER BY `seq` DESC LIMIT 1");
        $lastStmt->execute([$slug]);
        $last = $lastStmt->fetch();
        $now = date('Y-m-d H:i:s');

        if ($last && ($last['message'] ?? '') === $message && ($last['log_type'] ?? '') === $type) {
            $upd = $pdo->prepare("UPDATE `sync_logs` SET `log_time` = ? WHERE `seq` = ?");
            $upd->execute([$now, $last['seq']]);
            return true;
        }

        $ins = $pdo->prepare("
            INSERT INTO `sync_logs` (`lembaga_slug`, `log_id`, `log_time`, `log_type`, `message`, `context_json`)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $slug,
            uniqid('log_'),
            $now,
            $type,
            $message,
            json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ]);
        return true;
    }

    public static function saveTenantLogs(string $slug, array $logs, bool $mirrorJson = true): bool
    {
        $pdo = self::pdo();
        if ($pdo) {
            $pdo->beginTransaction();
            try {
                $del = $pdo->prepare("DELETE FROM `sync_logs` WHERE `lembaga_slug` = ?");
                $del->execute([$slug]);
                $ins = $pdo->prepare("
                    INSERT INTO `sync_logs` (`lembaga_slug`, `log_id`, `log_time`, `log_type`, `message`, `context_json`)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                // Simpan dari terlama ke terbaru agar urutan AUTO_INCREMENT `seq` DESC sesuai
                foreach (array_reverse(array_slice($logs, 0, 150)) as $l) {
                    if (!is_array($l)) continue;
                    $ins->execute([
                        $slug,
                        (string)($l['id'] ?? uniqid('log_')),
                        (string)($l['time'] ?? date('Y-m-d H:i:s')),
                        (string)($l['type'] ?? 'info'),
                        (string)($l['message'] ?? ''),
                        json_encode($l['context'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    ]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }
        if ($mirrorJson) {
            $json = json_encode(array_slice($logs, 0, 150), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $file = STORAGE_DIR . DIRECTORY_SEPARATOR . 'lembaga' . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'sync_logs.json';
            if (is_dir(dirname($file))) {
                @file_put_contents($file, $json, LOCK_EX);
            }
        }
        return true;
    }
}
