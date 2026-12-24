<?php
/**
 * Admin authentication: hardened sessions, bcrypt/argon passwords, login throttling,
 * CSRF tokens and security headers for every admin response.
 */
declare(strict_types=1);
defined('SRI') || exit;

const SESSION_IDLE = 7200;      // sign out after 2 hours without activity
const MAX_ATTEMPTS = 5;         // failed logins per IP ...
const LOCK_WINDOW  = 900;       // ... within 15 minutes

function admin_headers(): void {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, max-age=0');
    header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('sri_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $dir = DATA_DIR . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_writable($dir)) session_save_path($dir);
    session_start();
    if (!empty($_SESSION['user'])) {
        $fp = hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . setting('track_salt'));
        if (($_SESSION['fp'] ?? '') !== $fp || time() - (int)($_SESSION['seen'] ?? 0) > SESSION_IDLE) {
            $_SESSION = []; session_regenerate_id(true);
        } else {
            $_SESSION['seen'] = time();
        }
    }
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function user_count(): int { return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn(); }
function is_logged_in(): bool { return !empty($_SESSION['user']); }

function require_login(bool $api = false): void {
    admin_headers();
    start_session();
    if (user_count() === 0) { header('Location: setup.php'); exit; }
    if (!is_logged_in()) {
        if ($api) json_out(['ok' => false, 'error' => 'Your session has ended. Please sign in again.'], 401);
        header('Location: login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? 'index.php')); exit;
    }
}

function csrf_token(): string { return (string)($_SESSION['csrf'] ?? ''); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function check_csrf(): void {
    $t = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '');
    if ($t === '' || !hash_equals(csrf_token(), $t)) {
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'json') || isset($_SERVER['HTTP_X_CSRF'])) json_out(['ok' => false, 'error' => 'Security check failed. Reload the page and try again.'], 403);
        http_response_code(403); exit('Security check failed. Reload the page and try again.');
    }
}

function login_locked(): bool {
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ts > ?');
    $st->execute([client_ip(), time() - LOCK_WINDOW]);
    return (int)$st->fetchColumn() >= MAX_ATTEMPTS;
}

function attempt_login(string $user, string $pass): string {
    if (login_locked()) return 'Too many failed attempts. Please wait 15 minutes and try again.';
    $st = db()->prepare('SELECT * FROM users WHERE username = ? COLLATE NOCASE');
    $st->execute([trim($user)]);
    $u = $st->fetch();
    // Always run a hash check so response time does not reveal whether the user exists
    $ok = password_verify($pass, $u['hash'] ?? '$2y$12$abcdefghijklmnopqrstuuJ5Q9b3cQ6m9M0yYz8m3r2qkBvXy8JbS');
    if (!$u || !$ok) {
        db()->prepare('INSERT INTO login_attempts (ip, ts) VALUES (?, ?)')->execute([client_ip(), time()]);
        log_msg('security', 'failed login for "' . mb_substr($user, 0, 40) . '" from ' . client_ip());
        return 'Incorrect username or password.';
    }
    if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['user'] = $u['username'];
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['seen'] = time();
    $_SESSION['fp'] = hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . setting('track_salt'));
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $u['id']]);
    db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([client_ip()]);
    audit('login', 'from ' . client_ip());
    return '';
}

function password_problem(string $p): string {
    if (mb_strlen($p) < 10) return 'Use at least 10 characters.';
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) return 'Use both letters and numbers.';
    return '';
}

/** One-time setup code, readable only through the hosting file manager. */
function setup_code(): string {
    $f = DATA_DIR . '/SETUP-CODE.txt';
    if (!is_file($f)) {
        $code = strtoupper(substr(bin2hex(random_bytes(8)), 0, 12));
        file_put_contents($f, "Admin setup code: $code\n\nEnter this code on /admin/setup.php to create the first admin account.\nThis file is deleted automatically once setup is complete.\n");
    }
    preg_match('/code: ([A-F0-9]+)/', (string)file_get_contents($f), $m);
    return $m[1] ?? '';
}
