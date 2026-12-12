<?php
/*
 * Shared server core for the application portal + admin panel.
 *   - loads config, opens MySQL (creates database/tables automatically on first use)
 *   - secure sessions, request checks, rate limits, activity log, JSON helpers
 */
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';
const SCHEMA_VERSION = 8;

$GLOBALS['CFG'] = require APP_ROOT . '/config/config.php';
date_default_timezone_set('Asia/Kolkata');
mb_internal_encoding('UTF-8');

function cfg(?string $key = null)
{
    $c = $GLOBALS['CFG'];
    if ($key === null) return $c;
    foreach (explode('.', $key) as $k) {
        if (!is_array($c) || !array_key_exists($k, $c)) return null;
        $c = $c[$k];
    }
    return $c;
}

function is_local(): bool { return cfg('env') === 'local'; }

/* ---------- errors: never show internals to visitors, always log them ---------- */
ini_set('display_errors', '0');
error_reporting(E_ALL);

function app_log(string $msg, array $ctx = []): void
{
    $dir = APP_ROOT . '/storage/logs';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents($dir . '/app.log', date('c') . ' ' . $msg . ($ctx ? ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . PHP_EOL, FILE_APPEND | LOCK_EX);
}

set_error_handler(function (int $no, string $str, string $file, int $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});

/* ---------- database ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = cfg('db');
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $dsn = "mysql:host={$c['host']};port={$c['port']};charset=utf8mb4";
    try {
        $pdo = new PDO($dsn . ";dbname={$c['name']}", $c['user'], $c['password'], $opts);
    } catch (PDOException $e) {
        // on this computer, create the database the first time
        if (is_local() && str_contains($e->getMessage(), 'Unknown database')) {
            $tmp = new PDO($dsn, $c['user'], $c['password'], $opts);
            $tmp->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $c['name']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $pdo = new PDO($dsn . ";dbname={$c['name']}", $c['user'], $c['password'], $opts);
        } else {
            throw $e;
        }
    }
    $pdo->exec("SET time_zone = '+05:30'");
    migrate($pdo);
    return $pdo;
}

/**
 * A plain explanation when the database can't be reached — safe to show on an error page
 * (no passwords or server details), so a setup problem on the live server can be fixed without the log.
 */
function db_problem(Throwable $e): ?string
{
    if (!$e instanceof PDOException) return null;
    $m = $e->getMessage();
    $c = cfg('db');
    $where = is_local() ? ' (settings file: config/' . cfg('env_file') . ', database: ' . $c['name'] . ', user: ' . $c['user'] . ')' : '';
    if (str_contains($m, '[1045]') || str_contains($m, 'Access denied')) return 'The database refused the username or password' . $where . '. Check the password in the settings file matches the one in the hosting panel.';
    if (str_contains($m, '[1044]')) return 'The database user has no access to this database' . $where . '. In the hosting panel, make sure the user belongs to the database.';
    if (str_contains($m, '[1049]') || str_contains($m, 'Unknown database')) return 'The database does not exist' . $where . '. Create it in the hosting panel, or fix the name in the settings file.';
    if (str_contains($m, '[2002]') || str_contains($m, '[2005]') || str_contains($m, '[2006]')) return 'The database server could not be reached' . $where . '. Check the database host (usually "localhost").';
    if (str_contains($m, 'could not find driver')) return 'PHP on this server has no MySQL support (pdo_mysql). Turn it on in the hosting panel → PHP extensions.';
    if (is_local() && preg_match('/SQLSTATE\[(42|HY)/', $m)) return 'A database command failed while setting up the tables' . $where . ': ' . mb_substr(preg_replace('/^SQLSTATE\[[^\]]+\]:?\s*/', '', $m), 0, 200);
    return null;
}

function migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $v = (int) ($pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn() ?: 0);
    if ($v >= SCHEMA_VERSION) return;

    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS applicants (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone CHAR(10) NOT NULL,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL DEFAULT '',
        program VARCHAR(10) NOT NULL,
        details LONGTEXT NULL, fee LONGTEXT NULL, profiling LONGTEXT NULL, video LONGTEXT NULL,
        cbcat LONGTEXT NULL, interview LONGTEXT NULL, result LONGTEXT NULL,
        steps_done TINYINT UNSIGNED NOT NULL DEFAULT 0,
        stage VARCHAR(20) NOT NULL DEFAULT 'details',
        signup_ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        last_login_at DATETIME NULL,
        UNIQUE KEY uq_phone (phone), KEY k_stage (stage), KEY k_created (created_at), KEY k_program (program)
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS otp_codes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        phone CHAR(10) NOT NULL,
        purpose VARCHAR(10) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        channel VARCHAR(20) NOT NULL DEFAULT 'whatsapp',
        provider_ref VARCHAR(120) NULL,
        ip VARCHAR(45) NULL,
        expires_at DATETIME NOT NULL,
        consumed_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_phone (phone, created_at)
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cbcat_violations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        applicant_id INT UNSIGNED NOT NULL,
        attempt SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        type VARCHAR(30) NOT NULL,
        message VARCHAR(255) NOT NULL,
        snapshot VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_applicant (applicant_id, attempt),
        CONSTRAINT fk_viol_app FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_leads (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        applicant_id INT UNSIGNED NOT NULL,
        stage VARCHAR(20) NOT NULL,
        ok TINYINT(1) NOT NULL DEFAULT 0,
        http_code SMALLINT NOT NULL DEFAULT 0,
        response VARCHAR(1000) NULL,
        payload LONGTEXT NOT NULL,
        attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY k_applicant (applicant_id), KEY k_ok (ok),
        CONSTRAINT fk_crm_app FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admins (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL,
        name VARCHAR(100) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login_at DATETIME NULL,
        UNIQUE KEY uq_username (username)
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        applicant_id INT UNSIGNED NULL,
        admin_id INT UNSIGNED NULL,
        action VARCHAR(50) NOT NULL,
        details VARCHAR(500) NOT NULL DEFAULT '',
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_applicant (applicant_id, created_at), KEY k_created (created_at)
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
        k VARCHAR(120) PRIMARY KEY,
        hits INT UNSIGNED NOT NULL,
        window_start INT UNSIGNED NOT NULL
    ) $t");
    // v2: students log in with a password (sign-up is verified once by WhatsApp OTP)
    $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applicants' AND COLUMN_NAME = 'password_hash'")->fetchColumn();
    if (!$has) $pdo->exec('ALTER TABLE applicants ADD COLUMN password_hash VARCHAR(255) NULL AFTER email');

    // v3: interview slots — one row per booked slot; the primary key makes a slot impossible to book twice
    $pdo->exec("CREATE TABLE IF NOT EXISTS interview_slots (
        slot_at DATETIME NOT NULL PRIMARY KEY,
        applicant_id INT UNSIGNED NOT NULL,
        booked_by VARCHAR(10) NOT NULL DEFAULT 'student',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_applicant (applicant_id),
        CONSTRAINT fk_slot_app FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
    ) $t");

    // v4: influencer referrals — one permanent code per influencer, link clicks, and who referred each applicant
    $pdo->exec("CREATE TABLE IF NOT EXISTS influencers (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(20) NOT NULL,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL,
        phone VARCHAR(15) NOT NULL DEFAULT '',
        platform VARCHAR(60) NOT NULL DEFAULT '',
        handle VARCHAR(120) NOT NULL DEFAULT '',
        notes VARCHAR(500) NOT NULL DEFAULT '',
        password_hash VARCHAR(255) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login_at DATETIME NULL,
        UNIQUE KEY uq_code (code), UNIQUE KEY uq_email (email)
    ) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS referral_clicks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        influencer_id INT UNSIGNED NOT NULL,
        visitor CHAR(32) NOT NULL,
        landing VARCHAR(40) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY k_inf (influencer_id, created_at),
        CONSTRAINT fk_click_inf FOREIGN KEY (influencer_id) REFERENCES influencers(id) ON DELETE CASCADE
    ) $t");
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applicants'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('influencer_id', $cols, true)) {
        $pdo->exec('ALTER TABLE applicants ADD COLUMN influencer_id INT UNSIGNED NULL AFTER program, ADD COLUMN referral_code VARCHAR(20) NULL AFTER influencer_id,
            ADD COLUMN referred_at DATETIME NULL AFTER referral_code, ADD KEY k_influencer (influencer_id)');
    }

    // v5: registration fee step (after an offer of admission) + admin roles (full admin / sub user)
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applicants'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('registration', $cols, true)) $pdo->exec('ALTER TABLE applicants ADD COLUMN registration LONGTEXT NULL AFTER result');
    $acols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('role', $acols, true)) $pdo->exec("ALTER TABLE admins ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER name");

    // v6: the browser (visitor id) a referred student signed up from, so link visitors are never fewer than sign-ups
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applicants'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('ref_visitor', $cols, true)) $pdo->exec('ALTER TABLE applicants ADD COLUMN ref_visitor CHAR(32) NULL AFTER referred_at');

    // v7: the discount (₹) a consultant's referral code gives students on the application fee (0 = no discount)
    $icols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'influencers'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('discount', $icols, true)) $pdo->exec('ALTER TABLE influencers ADD COLUMN discount INT UNSIGNED NOT NULL DEFAULT 0 AFTER active');

    // v8: money actually paid to a consultant, recorded by hand by an admin (bank transfer / UPI done outside the site)
    $pdo->exec("CREATE TABLE IF NOT EXISTS consultant_payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        influencer_id INT UNSIGNED NOT NULL,
        amount INT UNSIGNED NOT NULL,
        paid_on DATE NOT NULL,
        method VARCHAR(30) NOT NULL DEFAULT '',
        reference VARCHAR(100) NOT NULL DEFAULT '',
        note VARCHAR(255) NOT NULL DEFAULT '',
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY k_inf (influencer_id, paid_on),
        CONSTRAINT fk_pay_inf FOREIGN KEY (influencer_id) REFERENCES influencers(id) ON DELETE CASCADE
    ) $t");

    $pdo->prepare("REPLACE INTO settings (k, v) VALUES ('schema_version', ?)")->execute([(string) SCHEMA_VERSION]);
}

/* ---------- small helpers ---------- */
function now(): string { return date('Y-m-d H:i:s'); }
function iso(?string $dt): ?string { return $dt ? date('c', strtotime($dt)) : null; }
function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
function h($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function clean_str($v, int $max = 200): string
{
    $v = is_scalar($v) ? (string) $v : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

function valid_mobile(string $m): bool { return (bool) preg_match('/^[6-9]\d{9}$/', $m); }

function jdecode(?string $s): ?array
{
    if ($s === null || $s === '') return null;
    $v = json_decode($s, true);
    return is_array($v) ? $v : null;
}
function jencode($v): ?string { return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

/** fixed-window rate limit; returns false when the limit is exceeded */
function rate_limit(string $key, int $max, int $windowSec): bool
{
    $pdo = db();
    $now = time();
    $row = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE k = ?');
    $row->execute([$key]);
    $r = $row->fetch();
    if (!$r || $r['window_start'] <= $now - $windowSec) {
        $pdo->prepare('REPLACE INTO rate_limits (k, hits, window_start) VALUES (?, 1, ?)')->execute([$key, $now]);
        if (random_int(1, 50) === 1) $pdo->prepare('DELETE FROM rate_limits WHERE window_start < ?')->execute([$now - 86400]);
        return true;
    }
    if ($r['hits'] >= $max) return false;
    $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE k = ?')->execute([$key]);
    return true;
}

function log_activity(?int $applicantId, string $action, string $details = '', ?int $adminId = null): void
{
    try {
        db()->prepare('INSERT INTO activity_log (applicant_id, admin_id, action, details, ip) VALUES (?, ?, ?, ?, ?)')
            ->execute([$applicantId, $adminId, $action, mb_substr($details, 0, 500), client_ip()]);
    } catch (Throwable $e) {
        app_log('activity log failed: ' . $e->getMessage());
    }
}

/* ---------- sessions ---------- */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('cbcsid');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_start();
}

/* ---------- file storage ---------- */
function storage_path(string $sub): string
{
    $dir = APP_ROOT . '/storage/' . $sub;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}
