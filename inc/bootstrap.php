<?php
/**
 * Shared core for the Sai Rahuli Infra website back end:
 * paths, settings, SQLite database, helpers and the daily job trigger.
 * Everything private lives in /_data (blocked from the web by .htaccess).
 */
declare(strict_types=1);

define('SRI', true);
ini_set('display_errors', '0');   // never leak warnings into pages or JSON
ini_set('log_errors', '1');
define('SITE_ROOT', dirname(__DIR__));
define('DATA_DIR', SITE_ROOT . '/_data');
define('UPLOAD_DIR', SITE_ROOT . '/assets/img/uploads');
date_default_timezone_set('Asia/Kolkata');
mb_internal_encoding('UTF-8');

/* ---------- private data folder ---------- */
function ensure_data_dir(): void {
    foreach ([DATA_DIR, DATA_DIR . '/backups', DATA_DIR . '/exports', DATA_DIR . '/cache', DATA_DIR . '/logs'] as $d) {
        if (!is_dir($d)) @mkdir($d, 0750, true);
    }
    if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
    if (!is_file(DATA_DIR . '/index.html')) @file_put_contents(DATA_DIR . '/index.html', '');
}
ensure_data_dir();

function log_msg(string $file, string $msg): void {
    @file_put_contents(DATA_DIR . "/logs/$file.log", '[' . date('Y-m-d H:i:s') . "] $msg\n", FILE_APPEND | LOCK_EX);
}

/* ---------- settings (private JSON file) ---------- */
const DEFAULT_SETTINGS = [
    'lead_emails'     => [],            // set on the admin setup screen
    'from_email'      => 'no-reply@sairahuliinfrapvtltd.com',
    'from_name'       => 'SRI Website',
    'smtp_host'       => '', 'smtp_port' => 465, 'smtp_secure' => 'ssl', 'smtp_user' => '', 'smtp_pass' => '',
    'daily_digest'    => true, 'digest_hour' => 9,
    'sheets_webhook'  => '',
    'ga4_id'          => '', 'ga4_property' => '',
    'gsc_site'        => 'sc-domain:sairahuliinfrapvtltd.com',
    'gsc_verify_file' => '',
    'psi_key'         => '',
    'looker_url'      => '',
    'site_url'        => 'https://sairahuliinfrapvtltd.com/',
    'cron_key'        => '',
    'track_salt'      => '',
];

function settings(bool $reload = false): array {
    static $s = null;
    if ($s !== null && !$reload) return $s;
    $file = DATA_DIR . '/settings.json';
    $saved = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $s = array_merge(DEFAULT_SETTINGS, $saved);
    $fill = [];
    foreach (['cron_key', 'track_salt'] as $k) if ($s[$k] === '') $fill[$k] = $s[$k] = bin2hex(random_bytes(16));
    if ($fill || !is_file($file)) write_settings($s);
    return $s;
}
function setting(string $k) { return settings()[$k] ?? null; }
function write_settings(array $all): void {
    $file = DATA_DIR . '/settings.json';
    file_put_contents($file, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($file, 0640);
}
function save_settings(array $changes): array {
    $all = array_merge(settings(true), $changes);
    write_settings($all);
    return settings(true);
}

/* ---------- database ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . DATA_DIR . '/site.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at TEXT NOT NULL, name TEXT, phone TEXT, email TEXT, project TEXT, message TEXT,
        page TEXT, referrer TEXT, utm_source TEXT, utm_medium TEXT, utm_campaign TEXT,
        ip TEXT, user_agent TEXT, status TEXT NOT NULL DEFAULT 'New', notes TEXT DEFAULT '',
        email_sent INTEGER DEFAULT 0, sheet_synced INTEGER DEFAULT 0, updated_at TEXT
      );
      CREATE TABLE IF NOT EXISTS events (
        id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT NOT NULL, day TEXT NOT NULL, type TEXT NOT NULL,
        path TEXT, label TEXT, ref_host TEXT, device TEXT, visitor TEXT, utm_source TEXT
      );
      CREATE INDEX IF NOT EXISTS ev_day ON events(day, type);
      CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, hash TEXT NOT NULL,
        created_at TEXT NOT NULL, last_login TEXT
      );
      CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, ts INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT NOT NULL, user TEXT, action TEXT, detail TEXT
      );
      CREATE TABLE IF NOT EXISTS psi_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT NOT NULL, url TEXT, strategy TEXT,
        perf INTEGER, a11y INTEGER, bp INTEGER, seo INTEGER, lcp REAL, cls REAL, tbt REAL, fcp REAL
      );
    ");
    // Columns added after the first release (construction quote form and lead-source tracking)
    $have = array_column($pdo->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
    $added = false;
    foreach (['location', 'ctype', 'lead_source', 'utm_term', 'utm_content', 'click_id', 'landing_page', 'form'] as $col) {
        if (!in_array($col, $have, true)) { $pdo->exec("ALTER TABLE leads ADD COLUMN $col TEXT DEFAULT ''"); $added = true; }
    }
    if ($added) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS leads_phone ON leads(phone, created_at)');
        $up = $pdo->prepare('UPDATE leads SET lead_source = ? WHERE id = ?');
        foreach ($pdo->query("SELECT id, utm_source, utm_medium, referrer FROM leads WHERE lead_source = ''")->fetchAll() as $r)
            $up->execute([classify_source((string)$r['utm_source'], (string)$r['utm_medium'], '', (string)$r['referrer']), $r['id']]);
    }
    return $pdo;
}

const LEAD_SOURCES = ['Google Ads', 'Meta Ads', 'Organic Search', 'Social Media', 'Referral', 'Email / Other Campaign', 'Direct Website'];

/**
 * Put a lead into one clear channel.
 * $clickId is 'gclid:…' (Google Ads auto-tagging) or 'fbclid:…' (Facebook / Instagram link).
 */
function classify_source(string $src, string $medium, string $clickId, string $ref): string {
    $src = strtolower(trim($src)); $medium = strtolower(trim($medium));
    $paid = (bool)preg_match('/cpc|ppc|paid|ads?\b|cpm|display|sponsored|retarget|remarketing/', $medium);
    $refHost = strtolower((string)parse_url($ref, PHP_URL_HOST));
    if (preg_match('/^(gclid|gbraid|wbraid):/', $clickId) || ($paid && preg_match('/google|adwords|youtube/', $src))) return 'Google Ads';
    if (preg_match('/facebook|^fb|instagram|^ig\b|^ig$|meta|messenger|whatsapp/', $src) || str_starts_with($clickId, 'fbclid:')) {
        return ($paid || (str_starts_with($clickId, 'fbclid:') && $src !== '' && $medium !== 'social' && $medium !== 'organic')) ? 'Meta Ads' : 'Social Media';
    }
    if ($paid) return 'Email / Other Campaign';
    if ($src !== '') return preg_match('/google|bing|yahoo|duckduckgo/', $src) ? 'Organic Search' : 'Email / Other Campaign';
    if ($refHost !== '') {
        if (preg_match('/(^|\.)(google|bing|yahoo|duckduckgo|yandex|ecosia|baidu)\./', $refHost)) return 'Organic Search';
        if (preg_match('/facebook|instagram|linkedin|twitter|t\.co$|x\.com|youtube|pinterest|reddit|quora/', $refHost)) return 'Social Media';
        return 'Referral';
    }
    return 'Direct Website';
}

function audit(string $action, string $detail = ''): void {
    try {
        db()->prepare('INSERT INTO audit (ts, user, action, detail) VALUES (?,?,?,?)')
            ->execute([date('Y-m-d H:i:s'), $_SESSION['user'] ?? 'system', $action, mb_substr($detail, 0, 500)]);
    } catch (Throwable $e) { log_msg('error', 'audit: ' . $e->getMessage()); }
}

/* ---------- helpers ---------- */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function json_out(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }

function site_url(string $path = ''): string {
    return rtrim((string)setting('site_url'), '/') . '/' . ltrim($path, '/');
}

/** Editable pages: the *.html files in the site root (home first). */
function site_pages(): array {
    $out = array_map('basename', glob(SITE_ROOT . '/*.html') ?: []);
    $out = array_values(array_filter($out, fn($f) => preg_match('/^[a-z0-9][a-z0-9-]*\.html$/', $f) && !preg_match('/^google[0-9a-f]+\.html$/', $f)));
    usort($out, fn($a, $b) => ($a === 'index.html' ? -1 : ($b === 'index.html' ? 1 : strcmp($a, $b))));
    return $out;
}
function valid_page(string $p): bool {
    return (bool)preg_match('/^[a-z0-9][a-z0-9-]*\.html$/', $p) && is_file(SITE_ROOT . '/' . $p);
}
function page_url(string $p): string { return $p === 'index.html' ? '' : $p; }

/** Daily lead digest and refreshed Excel file. Cheap to call on any request; runs once a day. */
function maybe_run_daily(bool $force = false): void {
    $stamp = DATA_DIR . '/cache/daily.stamp';
    $today = date('Y-m-d');
    $last = is_file($stamp) ? trim((string)file_get_contents($stamp)) : '';
    if (!$force && ($last === $today || (int)date('G') < (int)setting('digest_hour'))) return;
    $fh = @fopen(DATA_DIR . '/cache/daily.lock', 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) return;
    file_put_contents($stamp, $today);
    try {
        require_once __DIR__ . '/leads.php';
        daily_job();
    } catch (Throwable $e) {
        log_msg('error', 'daily: ' . $e->getMessage());
    } finally {
        flock($fh, LOCK_UN); fclose($fh);
    }
}
