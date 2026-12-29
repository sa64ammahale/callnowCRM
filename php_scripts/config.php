<?php
date_default_timezone_set('Asia/Kolkata');


    // Load a local .env file if present (shared hosting without env support)
    if (file_exists(__DIR__ . '/../.env')) {
        $lines = @file(__DIR__ . '/../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) continue;
                [$k, $v] = explode('=', $trimmed, 2);
                $k = trim($k);
                $v = trim(trim($v), '"\'');
                if (!getenv($k)) {
                    putenv("$k=$v");
                    $_ENV[$k] = $v;
                }
            }
        }
    }

    if (!defined('APP_DEBUG')) {
        define('APP_DEBUG', getenv('APP_DEBUG') === '1');
    }
    if (APP_DEBUG) {
        error_reporting(E_ALL);
        ini_set('display_errors', '1');
        ini_set('display_startup_errors', '1');
    } else {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
    }
    ini_set('log_errors', '1');

    if (!function_exists('str_starts_with')) {
        function str_starts_with(string $haystack, string $needle): bool {
            return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
        }
    }

    require_once __DIR__ . '/tenant.php';
    require_once __DIR__ . '/phone_helper.php';

    if (PHP_SAPI !== 'cli') {
        startAppSession();
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
        || (isset($_SERVER['REQUEST_SCHEME']) && strtolower((string)$_SERVER['REQUEST_SCHEME']) === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos((string)$_SERVER['HTTP_CF_VISITOR'], '"https"') !== false);
    $protocol = $isHttps ? 'https' : 'http';
    $rawHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $host = preg_replace('/[^a-zA-Z0-9\.\-:]/', '', $rawHost);
    if ($host === '') $host = 'localhost';

    $appRootPath = str_replace('\\', '/', dirname(__DIR__));
    $appRootReal = str_replace('\\', '/', realpath($appRootPath) ?: $appRootPath);
    $rawDocRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $docRootNorm = rtrim(str_replace('\\', '/', $rawDocRoot), '/');
    $docRootReal = $rawDocRoot !== '' ? rtrim(str_replace('\\', '/', realpath($rawDocRoot) ?: $rawDocRoot), '/') : '';
    $appPath = '';
    if ($docRootReal !== '' && strpos($appRootReal, $docRootReal) === 0) {
        $appPath = rtrim(substr($appRootReal, strlen($docRootReal)), '/');
    } elseif ($docRootNorm !== '' && strpos($appRootPath, $docRootNorm) === 0) {
        $appPath = rtrim(substr($appRootPath, strlen($docRootNorm)), '/');
    } else {
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/');
        $appPath = rtrim(dirname($scriptName), '/\\');
    }
    if ($appPath !== '' && $appPath[0] !== '/') {
        $appPath = '/' . $appPath;
    }

    $envAppBase = getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? (getenv('APP_BASE') ?: ($_ENV['APP_BASE'] ?? '')));
    if ($envAppBase) {
        define('APP_BASE', rtrim($envAppBase, '/'));
    } else {
        define('APP_BASE', rtrim($protocol . '://' . $host . $appPath, '/'));
    }
    define('APP_PATH', $appPath);

    // Local vendored asset URL (no external CDNs — works on shared hosting).
    // Always anchored to the app root so module pages resolve correctly.
    if (!function_exists('vnd')) {
        function vnd(string $path): string {
            return APP_BASE . '/assets/vendor/' . ltrim($path, '/');
        }
    }

    if (!function_exists('url')) {
        function url(string $path): string {
            $path = ltrim($path, '/');
            $path = preg_replace('/\.php$/', '', $path);
            return (defined('APP_BASE') ? APP_BASE : '') . '/' . $path;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Canonical table names (lowercase). Reference these constants in
    // every SQL statement instead of raw strings. MySQL/MariaDB table
    // names are case-sensitive on Linux (Hostinger), so hardcoding the
    // correct lowercase form here prevents "table doesn't exist" errors
    // that only appear in production.
    // ─────────────────────────────────────────────────────────────
    if (!defined('TBL_ACTIVITY_LOG')) {
        define('TBL_ACTIVITY_LOG',      'activity_log');
        define('TBL_API_ACCESS_LOGS',    'api_access_logs');
        define('TBL_API_DB_ASSIGNMENTS', 'api_database_assignments');
        define('TBL_API_SETTINGS',       'api_settings');
        define('TBL_API_TOKENS',         'api_tokens');
        define('TBL_APP_SETTINGS',       'app_settings');
        define('TBL_CALL_LOGS',          'call_logs');
        define('TBL_LEADS',              'leads_table');
        define('TBL_LEAD_NOTES',         'lead_notes');
        define('TBL_LEAD_FOLLOWUPS',     'lead_followups');
        define('TBL_LEAD_ASSIGNMENTS',   'lead_assignments');
        define('TBL_MAIN',               'main_database');
        define('TBL_MAIN_ARCHIVE',       'main_database_archive');
        define('TBL_PERMISSIONS',        'permissions');
        define('TBL_ROLE_PERMISSIONS',   'role_permissions');
        define('TBL_ROLES',              'roles');
        define('TBL_SUPER_ADMIN_PLANS',      'super_admin_plans');
        define('TBL_SUPER_ADMIN_ACCOUNT',    'super_admin_account');
        define('TBL_SUPER_ADMIN_LIMIT_LOGS', 'super_admin_limit_logs');
        define('TBL_TEAMS',              'teams');
        define('TBL_TEMP',               'temporary_database');
        define('TBL_USER_PAGE_FILTERS',  'user_page_filters');
        define('TBL_USER_PERMISSIONS',   'user_permissions');
        define('TBL_USERS',              'users');
        define('TBL_CONTACT_LEAD_CONVERSIONS', 'contact_lead_conversions');
        define('TBL_REPORTING_TARGETS',  'reporting_targets');
        define('TBL_TELECALLER_ENGAGEMENT', 'telecaller_engagement');
        define('TBL_BANKS',              'banks');
        define('TBL_BACK_OFFICE_MANAGER_ACCESS', 'back_office_manager_access');
    }

    // ── Self-heal guard (defense against a stale/deployed config or
    // opcache serving an old copy where these constants were undefined
    // or equal to their own name, e.g. TBL_USERS === 'TBL_USERS') ──
    $__cn_tbl = [
        'TBL_ACTIVITY_LOG'      => 'activity_log',
        'TBL_API_ACCESS_LOGS'   => 'api_access_logs',
        'TBL_API_DB_ASSIGNMENTS'=> 'api_database_assignments',
        'TBL_API_SETTINGS'      => 'api_settings',
        'TBL_API_TOKENS'        => 'api_tokens',
        'TBL_APP_SETTINGS'      => 'app_settings',
        'TBL_CALL_LOGS'         => 'call_logs',
        'TBL_LEADS'            => 'leads_table',
        'TBL_LEAD_NOTES'       => 'lead_notes',
        'TBL_LEAD_FOLLOWUPS'   => 'lead_followups',
        'TBL_LEAD_ASSIGNMENTS' => 'lead_assignments',
        'TBL_MAIN'             => 'main_database',
        'TBL_MAIN_ARCHIVE'     => 'main_database_archive',
        'TBL_PERMISSIONS'      => 'permissions',
        'TBL_ROLE_PERMISSIONS'=> 'role_permissions',
        'TBL_ROLES'            => 'roles',
        'TBL_SUPER_ADMIN_PLANS'      => 'super_admin_plans',
        'TBL_SUPER_ADMIN_ACCOUNT'    => 'super_admin_account',
        'TBL_SUPER_ADMIN_LIMIT_LOGS' => 'super_admin_limit_logs',
        'TBL_TEAMS'            => 'teams',
        'TBL_TEMP'             => 'temporary_database',
        'TBL_USER_PAGE_FILTERS'=> 'user_page_filters',
        'TBL_USER_PERMISSIONS' => 'user_permissions',
        'TBL_USERS'            => 'users',
        'TBL_CONTACT_LEAD_CONVERSIONS' => 'contact_lead_conversions',
        'TBL_REPORTING_TARGETS' => 'reporting_targets',
        'TBL_DND_REGISTRY'     => 'dnd_registry',
        'TBL_TELECALLER_ENGAGEMENT' => 'telecaller_engagement',
        'TBL_BACK_OFFICE_MANAGER_ACCESS' => 'back_office_manager_access',
    ];
    foreach ($__cn_tbl as $__cn_k => $__cn_v) {
        $__cn_cur = defined($__cn_k) ? constant($__cn_k) : null;
        // Fix if undefined, empty, or accidentally equal to its own name.
        if ($__cn_cur === null || $__cn_cur === '' || $__cn_cur === $__cn_k) {
            // Can't redefine an existing constant; use runkit if present,
            // otherwise redefine via a clean trick only when not yet defined.
            if (!defined($__cn_k)) {
                define($__cn_k, $__cn_v);
            } elseif (function_exists('runkit_constant_redefine')) {
                runkit_constant_redefine($__cn_k, $__cn_v);
            } else {
                // Last-resort: expose a global map so code can fall back.
                $GLOBALS['__cn_tbl_override'][$__cn_k] = $__cn_v;
            }
        }
    }
    // Safe table-name resolver: falls back to the override map if a
    // constant could not be redefined (should never happen with opcache off).
    if (!function_exists('tn')) {
        function tn(string $name): string {
            if (defined($name)) {
                $v = constant($name);
                if ($v !== '' && $v !== $name) return $v;
            }
            return $GLOBALS['__cn_tbl_override'][$name] ?? $name;
        }
    }

    if (!function_exists('crmSchemaMarked')) {
        function crmSchemaMarked(mysqli $link, string $key): bool {
            $tbl = tn('TBL_APP_SETTINGS');
            $stmt = @$link->prepare("SELECT setting_value FROM `{$tbl}` WHERE setting_key = ? LIMIT 1");
            if (!$stmt) return false;
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row && (string)$row['setting_value'] === '1';
        }
    }

    if (!function_exists('crmMarkSchema')) {
        function crmMarkSchema(mysqli $link, string $key): void {
            $tbl = tn('TBL_APP_SETTINGS');
            $stmt = @$link->prepare("INSERT INTO `{$tbl}` (setting_key, setting_value) VALUES (?, '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
            if (!$stmt) return;
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $stmt->close();
        }
    }
    unset($__cn_tbl, $__cn_k, $__cn_v, $__cn_cur);

    if (!function_exists('ensureLoginSchemaHeal')) {
        require_once __DIR__ . '/login_schema_heal.php';
    }
    if (!function_exists('crmExecPreparedHeal')) {
        require_once __DIR__ . '/schema_null_heal.php';
    }
    if (!function_exists('resolveActivityActorName')) {
        require_once __DIR__ . '/activity_log.php';
    }

    $DB_SERVERNAME = getenv('DB_SERVERNAME') ?: (getenv('DB_HOST') ?: "localhost");
    $DB_PORT = getenv('DB_PORT') ?: "3306";
    $DB_USERNAME = getenv('DB_USERNAME') ?: "root";
    $DB_PASSWORD = getenv('DB_PASSWORD') !== false ? (string)getenv('DB_PASSWORD') : "";
    $DB_NAME = getenv('DB_NAME') ?: "callnow_incredit";

    if (getenv('DB_NAME') && str_starts_with(getenv('DB_NAME'), 'callnow_audit_')) {
        $link = mysqli_connect($DB_SERVERNAME, $DB_USERNAME, $DB_PASSWORD, getenv('DB_NAME'), (int)$DB_PORT);
        if ($link === false) {
            if (defined('APP_DEBUG') && APP_DEBUG) {
                die("ERROR: Could Not Connect to Database, Reason:- " . mysqli_connect_error());
            }
            die("ERROR: Could not connect to the database. Please contact the administrator.");
        }
        mysqli_set_charset($link, 'utf8mb4');
        crmEnableStrictMode($link);
        @mysqli_query($link, "SET time_zone = '+05:30'");
        mysqli_report(MYSQLI_REPORT_OFF);
    } else {
        $link = getTenantConnection();
    }

    // ─────────────────────────────────────────────────────────────
    // Shared AJAX helpers. Call api_init() at the top of any JSON
    // endpoint so unexpected fatals are returned as JSON (not a blank
    // page or HTML error) and the UI can show the real message.
    // ─────────────────────────────────────────────────────────────
    if (!function_exists('api_send_json')) {
        function api_send_json($payload, int $code = 200): void {
            while (ob_get_level()) { ob_end_clean(); }
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($payload, JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    if (!function_exists('api_error')) {
        function api_error(string $message, int $code = 500, $extra = []): void {
            $payload = array_merge(['error' => true, 'message' => $message], (array)$extra);
            api_send_json($payload, $code);
        }
    }
    if (!function_exists('api_init')) {
        function api_init(): void {
            set_exception_handler(function ($e) {
                api_error(APP_DEBUG ? ($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()) : 'Server error', 500);
            });
            register_shutdown_function(function () {
                $err = error_get_last();
                if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                    api_error(APP_DEBUG ? ($err['message'] . ' @ ' . $err['file'] . ':' . $err['line']) : 'Server error', 500);
                }
            });
        }
    }

    if (!defined('APP_DEBUG')) {
        define('APP_DEBUG', getenv('APP_DEBUG') === '1');
    }
    error_reporting(E_ALL);
    ini_set('display_errors', APP_DEBUG ? '1' : '0');
    ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');
    ini_set('log_errors', '1');

    if (!function_exists('ensureCsrfToken')) {
        function ensureCsrfToken(): void {
            if (session_status() !== PHP_SESSION_ACTIVE) { startAppSession(); }
            if (empty($_SESSION['csrf_token'])) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }
        }
    }
    if (!function_exists('verifyCsrfToken')) {
        function verifyCsrfToken(?string $token): bool {
            ensureCsrfToken();
            return is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
        }
    }
    if (!function_exists('csrfField')) {
        function csrfField(): string {
            ensureCsrfToken();
            return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') . '">';
        }
    }

    if (!function_exists('ensureApiSchema')) {
        function ensureApiSchema(mysqli $link): void {
            static $done = false;
            if ($done) return;
            if (crmSchemaMarked($link, 'api_schema_ready_20261203')) {
                $done = true;
                return;
            }

            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_API_SETTINGS') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                setting_key VARCHAR(100) NOT NULL,
                setting_value TEXT DEFAULT NULL,
                description TEXT DEFAULT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_setting_key (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_API_TOKENS') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token VARCHAR(128) NOT NULL,
                name VARCHAR(100) DEFAULT 'Mobile App',
                expires_at DATETIME DEFAULT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                last_used_at DATETIME DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY idx_token (token),
                KEY idx_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_API_DB_ASSIGNMENTS') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                database_type ENUM('temporary','main','leads') NOT NULL,
                team_id INT DEFAULT NULL,
                assigned_by INT DEFAULT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY idx_user_db (user_id, database_type),
                KEY idx_team_id (team_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_API_ACCESS_LOGS') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                token_id INT DEFAULT NULL,
                user_id INT DEFAULT NULL,
                endpoint VARCHAR(255) DEFAULT NULL,
                method VARCHAR(10) DEFAULT NULL,
                ip_address VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                response_code INT DEFAULT 200,
                execution_time_ms INT DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY idx_token_id (token_id),
                KEY idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            // Ensure TBL_CALL_LOGS exists
            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_CALL_LOGS') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                record_id INT NOT NULL,
                source ENUM('TEMP','MAIN','LEADS') NOT NULL DEFAULT 'MAIN',
                user_id INT NOT NULL,
                call_status VARCHAR(50) NOT NULL DEFAULT 'Connected',
                call_duration INT NOT NULL DEFAULT 0,
                total_duration INT NULL,
                timing_classification VARCHAR(30) NULL,
                notes TEXT NULL,
                metadata LONGTEXT NULL,
                next_followup DATETIME NULL,
                recording_url VARCHAR(500) NULL,
                sim_slot VARCHAR(50) NULL,
                call_time DATETIME NULL,
                dial_time DATETIME NULL,
                call_end_time DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_record (record_id, source),
                KEY idx_user (user_id),
                KEY idx_status (call_status),
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            // Self-heal column renames/additions if table existed with legacy columns
            $existingCols = [];
            $colRes = mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_CALL_LOGS'));
            if ($colRes) {
                while ($cRow = mysqli_fetch_assoc($colRes)) {
                    $existingCols[strtolower($cRow['Field'])] = true;
                }
            }

            if (!empty($existingCols)) {
                if (!isset($existingCols['record_id']) && isset($existingCols['lead_id'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " CHANGE COLUMN lead_id record_id INT NOT NULL");
                    $existingCols['record_id'] = true;
                } elseif (!isset($existingCols['record_id'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN record_id INT NOT NULL DEFAULT 0 AFTER id");
                }

                if (!isset($existingCols['source']) && isset($existingCols['call_type'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " CHANGE COLUMN call_type source ENUM('TEMP','MAIN','LEADS') NOT NULL DEFAULT 'MAIN'");
                    $existingCols['source'] = true;
                } elseif (!isset($existingCols['source'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN source ENUM('TEMP','MAIN','LEADS') NOT NULL DEFAULT 'MAIN' AFTER record_id");
                }

                if (!isset($existingCols['call_status']) && isset($existingCols['status'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " CHANGE COLUMN status call_status VARCHAR(50) NOT NULL DEFAULT 'Connected'");
                    $existingCols['call_status'] = true;
                } elseif (!isset($existingCols['call_status'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN call_status VARCHAR(50) NOT NULL DEFAULT 'Connected' AFTER user_id");
                }

                if (!isset($existingCols['call_duration']) && isset($existingCols['duration_seconds'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " CHANGE COLUMN duration_seconds call_duration INT NOT NULL DEFAULT 0");
                    $existingCols['call_duration'] = true;
                } elseif (!isset($existingCols['call_duration'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN call_duration INT NOT NULL DEFAULT 0 AFTER call_status");
                }

                if (!isset($existingCols['recording_url'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN recording_url VARCHAR(500) NULL AFTER notes");
                }
                if (!isset($existingCols['next_followup'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN next_followup DATETIME NULL AFTER recording_url");
                }
                if (!isset($existingCols['call_time'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN call_time DATETIME NULL AFTER next_followup");
                }
                if (!isset($existingCols['timing_classification'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN timing_classification VARCHAR(30) NULL AFTER total_duration");
                }
                if (!isset($existingCols['notes'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN notes TEXT NULL AFTER timing_classification");
                }
                if (!isset($existingCols['dial_time'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN dial_time DATETIME NULL AFTER call_time");
                }
                if (!isset($existingCols['call_end_time'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN call_end_time DATETIME NULL AFTER dial_time");
                }
                if (!isset($existingCols['total_duration'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN total_duration INT NULL AFTER call_duration");
                }
                if (!isset($existingCols['sim_slot'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN sim_slot VARCHAR(50) NULL AFTER recording_url");
                }
                if (!isset($existingCols['metadata'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN metadata LONGTEXT NULL AFTER notes");
                }
                if (!isset($existingCols['client_call_id'])) {
                    mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN client_call_id VARCHAR(128) NULL, ADD COLUMN request_hash CHAR(64) NULL, ADD UNIQUE KEY uniq_user_client_call (user_id, client_call_id)");
                }
                if (!isset($existingCols['updated_at'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
                }
            }

            // Ensure users table has profile_photo and current_calling_db
            $userCols = [];
            $uColRes = mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_USERS'));
            if ($uColRes) {
                while ($uRow = mysqli_fetch_assoc($uColRes)) {
                    $userCols[strtolower($uRow['Field'])] = true;
                }
            }
            if (!empty($userCols)) {
                if (!isset($userCols['profile_photo'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_USERS') . " ADD COLUMN profile_photo VARCHAR(255) DEFAULT NULL");
                }
                if (!isset($userCols['profile_picture_blob'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_USERS') . " ADD COLUMN profile_picture_blob MEDIUMBLOB DEFAULT NULL");
                }
                if (!isset($userCols['profile_picture'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_USERS') . " ADD COLUMN profile_picture LONGTEXT DEFAULT NULL");
                }
                if (!isset($userCols['current_calling_db'])) {
                    @mysqli_query($link, "ALTER TABLE " . tn('TBL_USERS') . " ADD COLUMN current_calling_db ENUM('temporary','main','leads') NOT NULL DEFAULT 'temporary'");
                }
            }

            require_once __DIR__ . '/reporting_schema.php';
            ensureReportingAndConversionSchema($link);

            $hasIndex = static function(mysqli $link, string $table, string $idxName): bool {
                $r = @mysqli_query($link, "SHOW INDEX FROM " . $table . " WHERE Key_name = '" . $idxName . "'");
                return ($r && mysqli_num_rows($r) > 0);
            };

            $mainCols = [];
            $mRes = @mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_MAIN'));
            if ($mRes) {
                while ($mr = mysqli_fetch_assoc($mRes)) $mainCols[strtolower($mr['Field'])] = true;
            }
            if (!empty($mainCols) && !isset($mainCols['batch_assigned_at'])) {
                @mysqli_query($link, "ALTER TABLE " . tn('TBL_MAIN') . " ADD COLUMN BATCH_ASSIGNED_AT datetime DEFAULT NULL AFTER MAINDATABASE_CALL_DIALED_USER");
            }
            if (!$hasIndex($link, tn('TBL_MAIN'), 'idx_main_concurrency_batch')) {
                @mysqli_query($link, "ALTER TABLE " . tn('TBL_MAIN') . " ADD INDEX idx_main_concurrency_batch (MAINDATABASE_CALL_DIALED_STATUS, BATCH_ASSIGNED_AT, LAST_DIALED_DATE_TIME, ID)");
            }

            $tempCols = [];
            $tRes = @mysqli_query($link, "SHOW COLUMNS FROM " . tn('TBL_TEMP'));
            if ($tRes) {
                while ($tr = mysqli_fetch_assoc($tRes)) $tempCols[strtolower($tr['Field'])] = true;
            }
            if (!empty($tempCols) && !isset($tempCols['batch_assigned_at'])) {
                @mysqli_query($link, "ALTER TABLE " . tn('TBL_TEMP') . " ADD COLUMN BATCH_ASSIGNED_AT datetime DEFAULT NULL AFTER CALL_DIALED_TELECALLER");
            }
            if (!$hasIndex($link, tn('TBL_TEMP'), 'idx_temp_concurrency_batch')) {
                @mysqli_query($link, "ALTER TABLE " . tn('TBL_TEMP') . " ADD INDEX idx_temp_concurrency_batch (CALL_DIALED_STATUS, BATCH_ASSIGNED_AT, LAST_DIALED_DATE_TIME, ID)");
            }

            if (!$hasIndex($link, tn('TBL_CALL_LOGS'), 'idx_logs_user_daily')) {
                @mysqli_query($link, "ALTER TABLE " . tn('TBL_CALL_LOGS') . " ADD INDEX idx_logs_user_daily (user_id, created_at, call_duration)");
            }

            mysqli_query($link, "CREATE TABLE IF NOT EXISTS " . tn('TBL_DND_REGISTRY') . " (
                id INT AUTO_INCREMENT PRIMARY KEY,
                phone_number VARCHAR(10) NOT NULL,
                reason VARCHAR(255) DEFAULT 'Customer Requested DND',
                source VARCHAR(50) DEFAULT 'CALL_RESULT',
                created_by INT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_dnd_phone (phone_number),
                KEY idx_dnd_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            @mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_DND_REGISTRY') . " (phone_number, reason, source, created_at)
                SELECT DISTINCT 
                    RIGHT(REGEXP_REPLACE(MAINDATABASE_MOBILE, '[^0-9]', ''), 10) AS phone_number,
                    'Historical DND Migration' AS reason,
                    'SYSTEM_MIGRATION' AS source,
                    COALESCE(LAST_DIALED_DATE_TIME, NOW()) AS created_at
                FROM " . tn('TBL_MAIN') . "
                WHERE LOWER(COALESCE(MAINDATABASE_CALL_DIALED_STATUS, '')) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
                  AND LENGTH(REGEXP_REPLACE(MAINDATABASE_MOBILE, '[^0-9]', '')) >= 10");

            @mysqli_query($link, "INSERT IGNORE INTO " . tn('TBL_DND_REGISTRY') . " (phone_number, reason, source, created_at)
                SELECT DISTINCT 
                    RIGHT(REGEXP_REPLACE(CUST_MOBILE, '[^0-9]', ''), 10) AS phone_number,
                    'Historical DND Migration' AS reason,
                    'SYSTEM_MIGRATION' AS source,
                    COALESCE(LAST_DIALED_DATE_TIME, NOW()) AS created_at
                FROM " . tn('TBL_TEMP') . "
                WHERE LOWER(COALESCE(CALL_DIALED_STATUS, '')) IN ('do not call', 'dnd', 'dnc', 'dnd number', 'do not disturb', 'do_not_call', 'do_not_disturb', 'not_connected_dnd')
                  AND LENGTH(REGEXP_REPLACE(CUST_MOBILE, '[^0-9]', '')) >= 10");

            $tokenRes = @$link->query("SELECT id, token FROM " . tn('TBL_API_TOKENS') . " WHERE token NOT LIKE 'sha256:%'");
            if ($tokenRes) {
                $tokenUp = $link->prepare("UPDATE " . tn('TBL_API_TOKENS') . " SET token = ? WHERE id = ?");
                if ($tokenUp) {
                    while ($tokenRow = $tokenRes->fetch_assoc()) {
                        $tokenId = (int)$tokenRow['id'];
                        $digest = 'sha256:' . hash('sha256', (string)$tokenRow['token']);
                        $tokenUp->bind_param('si', $digest, $tokenId);
                        $tokenUp->execute();
                    }
                    $tokenUp->close();
                }
            }

            crmMarkSchema($link, 'api_schema_ready_20261203');
            $done = true;
        }
    }

?>
