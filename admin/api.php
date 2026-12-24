<?php
/** Admin JSON API. Every action needs a signed-in admin and a valid CSRF token. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/leads.php';
require dirname(__DIR__) . '/inc/seo.php';
require dirname(__DIR__) . '/inc/media.php';
require_login(true);

$in = $_POST;
if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($in['action'] ?? $_GET['action'] ?? '');

// Read-only GET actions (open in a new tab)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'backup_view') {
        $page = (string)($_GET['page'] ?? ''); $file = basename((string)($_GET['file'] ?? ''));
        $path = DATA_DIR . '/backups/' . basename($page, '.html') . '/' . $file;
        if (!valid_page($page) || !preg_match('/^\d{8}-\d{6}\.html$/', $file) || !is_file($path)) { http_response_code(404); exit('Not found'); }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: script-src 'none'");
        echo preg_replace('/<head>/i', '<head><base href="../">', (string)file_get_contents($path), 1);
        exit;
    }
    if ($action === 'site_zip') {
        audit('download site backup');
        $files = [];
        foreach (array_merge(site_pages(), ['.htaccess', 'sitemap.xml', 'robots.txt', 'assets/js/site-config.js']) as $f) if (is_file(SITE_ROOT . '/' . $f)) $files[$f] = (string)file_get_contents(SITE_ROOT . '/' . $f);
        if (is_dir(UPLOAD_DIR)) foreach (glob(UPLOAD_DIR . '/*.{jpg,jpeg,png,webp,gif}', GLOB_BRACE) ?: [] as $f) $files['assets/img/uploads/' . basename($f)] = (string)file_get_contents($f);
        require_once dirname(__DIR__) . '/inc/xlsx.php';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="sri-website-pages-' . date('Y-m-d') . '.zip"');
        echo zip_store($files);
        exit;
    }
    json_out(['ok' => false, 'error' => 'Unknown request.'], 400);
}

check_csrf();
$ok = fn(array $extra = []) => json_out(['ok' => true] + $extra);
$fail = fn(string $msg, int $code = 400) => json_out(['ok' => false, 'error' => $msg], $code);

try {
    switch ($action) {
        /* ---------- leads ---------- */
        case 'lead_update':
            $id = (int)($in['id'] ?? 0);
            if (!get_lead($id)) $fail('Lead not found.');
            if (isset($in['status'])) {
                if (!in_array($in['status'], LEAD_STATUSES, true)) $fail('Unknown status.');
                db()->prepare('UPDATE leads SET status = ?, updated_at = ? WHERE id = ?')->execute([$in['status'], date('Y-m-d H:i:s'), $id]);
                audit('lead status', "#$id {$in['status']}");
            }
            if (isset($in['notes'])) {
                db()->prepare('UPDATE leads SET notes = ?, updated_at = ? WHERE id = ?')->execute([mb_substr(trim((string)$in['notes']), 0, 4000), date('Y-m-d H:i:s'), $id]);
                audit('lead notes', "#$id");
            }
            if (setting('sheets_webhook')) sync_lead_to_sheet($id);
            refresh_excel_copy();
            $ok();
        case 'lead_delete':
            $id = (int)($in['id'] ?? 0);
            $l = get_lead($id); if (!$l) $fail('Lead not found.');
            db()->prepare('DELETE FROM leads WHERE id = ?')->execute([$id]);
            audit('lead deleted', "#$id {$l['name']} {$l['phone']}");
            refresh_excel_copy();
            $ok();

        /* ---------- pages ---------- */
        case 'page_save':
            $page = (string)($in['page'] ?? '');
            $changes = array_values(array_filter((array)($in['changes'] ?? []), 'is_array'));
            if (count($changes) > 500) $fail('Too many changes at once. Save in smaller steps.');
            $r = save_page_changes($page, (string)($in['hash'] ?? ''), $changes, (array)($in['sections'] ?? []), !empty($in['shared_all']));
            json_out($r, $r['ok'] ? 200 : 409);
        case 'backups':
            $page = (string)($in['page'] ?? ''); if (!valid_page($page)) $fail('Unknown page.');
            $files = glob(DATA_DIR . '/backups/' . basename($page, '.html') . '/*.html') ?: [];
            rsort($files);
            $ok(['items' => array_map(fn($f) => ['file' => basename($f), 'label' => 'Before the change on ' . date('d M Y, h:i A', (int)strtotime(preg_replace('/^(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)(\d\d)\.html$/', '$1-$2-$3 $4:$5:$6', basename($f))))], $files)]);
        case 'restore':
            $page = (string)($in['page'] ?? ''); $file = basename((string)($in['file'] ?? ''));
            $path = DATA_DIR . '/backups/' . basename($page, '.html') . '/' . $file;
            if (!valid_page($page) || !preg_match('/^\d{8}-\d{6}\.html$/', $file) || !is_file($path)) $fail('Backup not found.');
            $content = (string)file_get_contents($path);
            backup_page($page);
            file_put_contents(page_path($page), $content, LOCK_EX);
            audit('restore page', "$page from $file");
            $ok();

        /* ---------- media ---------- */
        case 'media_list':
            $ok(['items' => media_list()]);
        case 'media_upload':
            if (empty($_FILES['file'])) $fail('Choose an image to upload.');
            $r = media_upload($_FILES['file']);
            json_out($r, $r['ok'] ? 200 : 400);
        case 'media_usage':
            $ok(['pages' => media_usage((string)($in['src'] ?? ''))]);
        case 'media_delete':
            ($e = media_delete((string)($in['src'] ?? ''))) ? $fail($e) : $ok();
        case 'media_replace':
            // Swap one image for another on every page that uses it
            $from = (string)($in['from'] ?? ''); $to = safe_img_src((string)($in['to'] ?? ''));
            if (!$to || !preg_match('#^assets/img/[\w\-/.]+$#', $from)) $fail('Choose a valid image.');
            $n = 0;
            foreach (site_pages() as $p) {
                $src = (string)file_get_contents(page_path($p));
                $out = preg_replace('/(src|content|href)="((?:https?:\/\/[^"]*\/)?)' . preg_quote($from, '/') . '"/', '$1="$2' . $to . '"', $src);
                $out = preg_replace('/\s(srcset|sizes)="[^"]*' . preg_quote(pathinfo($from, PATHINFO_FILENAME), '/') . '[^"]*"/', '', $out);
                if ($out !== $src) { backup_page($p); file_put_contents(page_path($p), $out, LOCK_EX); $n++; }
            }
            audit('replace image', "$from -> $to on $n pages");
            $ok(['pages' => $n]);

        /* ---------- SEO ---------- */
        case 'seo_save':
            $r = save_page_seo((string)($in['page'] ?? ''), $in);
            json_out($r, $r['ok'] ? 200 : 400);
        case 'seo_save_units':
            // headings and alt texts from the SEO screen
            $page = (string)($in['page'] ?? '');
            $changes = [];
            foreach ((array)($in['units'] ?? []) as $u) {
                if (!is_array($u) || empty($u['id'])) continue;
                $c = ['id' => (string)$u['id']];
                if (isset($u['alt'])) $c['alt'] = (string)$u['alt'];
                if (isset($u['text'])) { $c[$u['type'] === 'html' ? 'html' : 'text'] = $u['type'] === 'html' ? h((string)$u['text']) : (string)$u['text']; }
                $changes[] = $c;
            }
            $r = save_page_changes($page, (string)($in['hash'] ?? ''), $changes, [], false);
            json_out($r, $r['ok'] ? 200 : 409);
        case 'sitemap':
            $ok(['count' => write_sitemap()]);
        case 'rename_page':
            $r = rename_page((string)($in['page'] ?? ''), (string)($in['slug'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 400);
        case 'redirect_add':
            ($e = add_redirect((string)($in['from'] ?? ''), (string)($in['to'] ?? ''))) ? $fail($e) : $ok();
        case 'redirect_remove':
            remove_redirect((string)($in['from'] ?? '')); $ok();
        case 'gsc_inspect':
            require_once dirname(__DIR__) . '/inc/google.php';
            $page = (string)($in['page'] ?? ''); if (!valid_page($page)) $fail('Unknown page.');
            $r = gsc_inspect(site_url(page_url($page)));
            isset($r['error']) ? $fail($r['error']) : $ok($r);

        /* ---------- performance ---------- */
        case 'psi_save':
            // Results of a PageSpeed Insights run done in the browser
            $page = (string)($in['page'] ?? ''); $strategy = ($in['strategy'] ?? '') === 'desktop' ? 'desktop' : 'mobile';
            $s = array_map(fn($v) => max(0, min(100, (int)$v)), (array)($in['scores'] ?? []));
            db()->prepare('INSERT INTO psi_runs (ts, url, strategy, perf, a11y, bp, seo, lcp, cls, tbt, fcp) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([
                date('Y-m-d H:i:s'), $page, $strategy, $s['performance'] ?? 0, $s['accessibility'] ?? 0, $s['best'] ?? 0, $s['seo'] ?? 0,
                (float)($in['lcp'] ?? 0), (float)($in['cls'] ?? 0), (float)($in['tbt'] ?? 0), (float)($in['fcp'] ?? 0)]);
            $ok();

        /* ---------- settings ---------- */
        case 'test_email':
            require_once dirname(__DIR__) . '/inc/mailer.php';
            $to = (array)setting('lead_emails');
            if (!$to) $fail('Add at least one email address first and save.');
            $r = send_mail($to, 'Test email from your website admin', "This is a test from the Sai Rahuli Infra website admin.\n\nIf you can read this, lead alerts will reach you.\n\nSent " . date('d M Y, h:i A'), '');
            $r['ok'] ? $ok(['via' => $r['via'], 'to' => implode(', ', $to)]) : $fail('Sending failed: ' . $r['error']);
        case 'test_sheet':
            $url = (string)setting('sheets_webhook');
            if (!$url) $fail('Paste the Google Sheet web app link first and save.');
            $okk = http_post_json($url, json_encode(['test' => true, 'key' => substr(hash('sha256', setting('cron_key') . 'sheet'), 0, 24)]));
            $okk ? $ok() : $fail('Google did not accept the test. Check the link and that the web app is deployed for "Anyone".');
        case 'sheet_resync':
            $n = 0; foreach (db()->query('SELECT id FROM leads ORDER BY id')->fetchAll() as $r) $n += sync_lead_to_sheet((int)$r['id']) ? 1 : 0;
            $ok(['count' => $n]);
        case 'run_daily':
            maybe_run_daily(true); $ok();
        case 'password':
            $st = db()->prepare('SELECT hash FROM users WHERE username = ?'); $st->execute([$_SESSION['user']]);
            if (!password_verify((string)($in['current'] ?? ''), (string)$st->fetchColumn())) $fail('Your current password is not correct.');
            if ($p = password_problem((string)($in['new'] ?? ''))) $fail($p);
            db()->prepare('UPDATE users SET hash = ? WHERE username = ?')->execute([password_hash((string)$in['new'], PASSWORD_DEFAULT), $_SESSION['user']]);
            audit('password changed');
            $ok();
        case 'user_add':
            $u = trim((string)($in['username'] ?? ''));
            if (!preg_match('/^[\w.\-@]{3,40}$/', $u)) $fail('Choose a username of 3–40 letters or numbers.');
            if ($p = password_problem((string)($in['password'] ?? ''))) $fail($p);
            try { db()->prepare('INSERT INTO users (username, hash, created_at) VALUES (?,?,?)')->execute([$u, password_hash((string)$in['password'], PASSWORD_DEFAULT), date('Y-m-d H:i:s')]); }
            catch (PDOException) { $fail('That username already exists.'); }
            audit('user added', $u);
            $ok();
        case 'user_remove':
            $u = (string)($in['username'] ?? '');
            if ($u === $_SESSION['user']) $fail('You cannot remove your own account.');
            if (user_count() <= 1) $fail('At least one admin is needed.');
            db()->prepare('DELETE FROM users WHERE username = ?')->execute([$u]);
            audit('user removed', $u);
            $ok();
        case 'user_reset':
            $u = (string)($in['username'] ?? '');
            if ($p = password_problem((string)($in['password'] ?? ''))) $fail($p);
            $st = db()->prepare('UPDATE users SET hash = ? WHERE username = ?'); $st->execute([password_hash((string)$in['password'], PASSWORD_DEFAULT), $u]);
            if (!$st->rowCount()) $fail('User not found.');
            audit('password reset', $u);
            $ok();
        case 'google_key_remove':
            @unlink(DATA_DIR . '/google-service-account.json'); @unlink(DATA_DIR . '/cache/google-token.json');
            audit('google key removed'); $ok();
        case 'google_test':
            require_once dirname(__DIR__) . '/inc/google.php';
            $out = [];
            if (setting('gsc_site')) { $g = gsc_report(28, true); $out['gsc'] = $g['error'] ?? 'Connected'; }
            if (setting('ga4_property')) { $g = ga4_report(28, true); $out['ga4'] = $g['error'] ?? 'Connected'; }
            if (!$out) $fail('Add a Search Console property or GA4 property ID first.');
            $ok(['result' => $out]);
        case 'cache_clear':
            foreach (glob(DATA_DIR . '/cache/g-*.json') ?: [] as $f) @unlink($f);
            $ok();
    }
    $fail('Unknown action.');
} catch (Throwable $e) {
    log_msg('error', "api $action: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    $fail('Something went wrong: ' . $e->getMessage(), 500);
}
