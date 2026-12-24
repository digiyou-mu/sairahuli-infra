<?php
/**
 * Lead storage, notifications, Excel export, Google Sheets sync and the daily digest.
 * Order of safety: every lead is written to the database AND a CSV backup before
 * anything else is attempted, so a mail or network failure never loses a lead.
 */
declare(strict_types=1);
defined('SRI') || exit;
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/xlsx.php';

const LEAD_STATUSES = ['New', 'Contacted', 'Site visit booked', 'Visited', 'Negotiation', 'Booked', 'Closed', 'Not interested'];
const LEAD_COLUMNS = ['ID', 'Date & time', 'Name', 'Mobile', 'Email', 'Interested in', 'Construction type', 'Project location', 'Message', 'Status', 'Notes', 'Lead source', 'UTM source', 'UTM medium', 'Campaign', 'Keyword / term', 'Ad content', 'Ad click ID', 'Landing page', 'Form page', 'Referrer'];
const CONSTRUCTION_TYPES = ['Residential', 'Commercial', 'Villa', 'Layout development', 'Renovation', 'Other'];

function save_lead(array $l): int {
    $now = date('Y-m-d H:i:s');
    // 1. CSV backup first (append-only, never rewritten)
    $csv = DATA_DIR . '/leads-backup.csv';
    $new = !is_file($csv);
    if ($fh = @fopen($csv, 'a')) {
        if ($new) fputcsv($fh, ['created_at', 'name', 'phone', 'email', 'project', 'message', 'page', 'utm_source', 'referrer', 'ip', 'location', 'construction_type', 'lead_source', 'utm_campaign'], ',', '"', '');
        fputcsv($fh, [$now, $l['name'], $l['phone'], $l['email'], $l['project'], $l['message'], $l['page'], $l['utm_source'], $l['referrer'], $l['ip'], $l['location'] ?? '', $l['ctype'] ?? '', $l['lead_source'] ?? '', $l['utm_campaign']], ',', '"', '');
        fclose($fh);
    }
    // 2. database
    $st = db()->prepare('INSERT INTO leads (created_at, name, phone, email, project, message, page, referrer, utm_source, utm_medium, utm_campaign, ip, user_agent, updated_at,
                         location, ctype, lead_source, utm_term, utm_content, click_id, landing_page, form)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$now, $l['name'], $l['phone'], $l['email'], $l['project'], $l['message'], $l['page'], $l['referrer'],
                  $l['utm_source'], $l['utm_medium'], $l['utm_campaign'], $l['ip'], $l['user_agent'], $now,
                  $l['location'] ?? '', $l['ctype'] ?? '', $l['lead_source'] ?? '', $l['utm_term'] ?? '', $l['utm_content'] ?? '', $l['click_id'] ?? '', $l['landing_page'] ?? '', $l['form'] ?? '']);
    return (int)db()->lastInsertId();
}

/** The same mobile number already sent an enquiry in the last $minutes minutes? Returns that lead's id. */
function recent_lead_id(string $phone, int $minutes = 30): int {
    $st = db()->prepare("SELECT id FROM leads WHERE phone = ? AND created_at >= ? ORDER BY id DESC LIMIT 1");
    $st->execute([$phone, date('Y-m-d H:i:s', time() - $minutes * 60)]);
    return (int)$st->fetchColumn();
}

function get_lead(int $id): ?array {
    $st = db()->prepare('SELECT * FROM leads WHERE id = ?'); $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Email one lead to the notification inbox. */
function notify_lead(int $id): bool {
    $l = get_lead($id); if (!$l) return false;
    $rows = [
        'Name' => $l['name'], 'Mobile' => $l['phone'], 'Email' => $l['email'] ?: '-', 'Interested in' => $l['project'],
        'Construction type' => $l['ctype'] ?? '', 'Project location' => $l['location'] ?? '',
        'Message' => $l['message'] ?: '-', 'Page' => $l['page'] ?: '-',
        'Lead source' => ($l['lead_source'] ?? '') ?: 'Direct Website',
        'Campaign' => trim(($l['utm_campaign'] ?: '') . (($l['utm_term'] ?? '') ? ' / ' . $l['utm_term'] : '')) ?: '-',
        'Source detail' => trim(($l['utm_source'] ?: '') . ' ' . ($l['utm_medium'] ? '/ ' . $l['utm_medium'] : '') . ' ' . ($l['utm_campaign'] ? '/ ' . $l['utm_campaign'] : '')) ?: ($l['referrer'] ?: 'Direct'),
        'Received' => date('d M Y, h:i A', strtotime($l['created_at'])),
    ];
    $text = "New website enquiry (#{$l['id']})\n\n";
    $rows = array_filter($rows, fn($v) => $v !== '');
    foreach ($rows as $k => $v) $text .= str_pad($k . ':', 19) . $v . "\n";
    $tel = 'tel:' . preg_replace('/[^\d+]/', '', $l['phone']);
    $wa = 'https://wa.me/' . preg_replace('/\D/', '', $l['phone']);
    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;border:1px solid #e3e8ef;border-radius:12px;overflow:hidden">'
          . '<div style="background:#0a659e;color:#fff;padding:18px 22px"><div style="font-size:13px;opacity:.85">Sai Rahuli Infra website</div><div style="font-size:20px;font-weight:bold">New enquiry: ' . h($l['project']) . '</div></div>'
          . '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    foreach ($rows as $k => $v) $html .= '<tr><td style="padding:9px 22px;color:#5b6676;width:130px;border-bottom:1px solid #eef1f5">' . h($k) . '</td><td style="padding:9px 22px;border-bottom:1px solid #eef1f5">' . nl2br(h($v)) . '</td></tr>';
    $html .= '</table><div style="padding:18px 22px"><a href="' . h($tel) . '" style="background:#0a659e;color:#fff;padding:10px 18px;border-radius:999px;text-decoration:none;font-weight:bold">Call now</a> '
           . '&nbsp;<a href="' . h($wa) . '" style="background:#25d366;color:#fff;padding:10px 18px;border-radius:999px;text-decoration:none;font-weight:bold">WhatsApp</a>'
           . '<p style="font-size:12px;color:#8a94a3;margin-top:18px">Lead #' . (int)$l['id'] . ' is saved in the admin dashboard under Leads.</p></div></div>';
    $r = send_mail((array)setting('lead_emails'), "New enquiry: {$l['project']}" . (($l['ctype'] ?? '') ? " ({$l['ctype']})" : '') . " - {$l['name']}" . (($l['lead_source'] ?? '') && $l['lead_source'] !== 'Direct Website' ? " [{$l['lead_source']}]" : ''), $text, $html, [], (string)$l['email']);
    db()->prepare('UPDATE leads SET email_sent = ? WHERE id = ?')->execute([$r['ok'] ? 1 : -1, $id]);
    if (!$r['ok']) log_msg('mail', "Lead #$id email failed: {$r['error']}");
    return $r['ok'];
}

/** Push a lead to a Google Sheet through a free Apps Script web app (optional). */
function sync_lead_to_sheet(int $id): bool {
    $url = (string)setting('sheets_webhook');
    if ($url === '' || !str_starts_with($url, 'https://script.google.com/')) return false;
    $l = get_lead($id); if (!$l) return false;
    $payload = json_encode(['id' => (int)$l['id'], 'date' => $l['created_at'], 'name' => $l['name'], 'phone' => $l['phone'], 'email' => $l['email'],
        'project' => $l['project'], 'message' => $l['message'], 'status' => $l['status'], 'page' => $l['page'],
        'source' => $l['lead_source'] ?: 'Direct Website', 'ctype' => $l['ctype'], 'location' => $l['location'], 'campaign' => $l['utm_campaign'], 'key' => substr(hash('sha256', setting('cron_key') . 'sheet'), 0, 24)]);
    $ok = http_post_json($url, $payload);
    db()->prepare('UPDATE leads SET sheet_synced = ? WHERE id = ?')->execute([$ok ? 1 : -1, $id]);
    if (!$ok) log_msg('sheets', "Lead #$id sync failed");
    return $ok;
}

function http_post_json(string $url, string $json, int $timeout = 12): bool {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => $timeout]);
        $out = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return $out !== false && $code >= 200 && $code < 400;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $json, 'timeout' => $timeout]]);
    return @file_get_contents($url, false, $ctx) !== false;
}

/** Rows for Excel/CSV export. */
function lead_rows(string $where = '1=1', array $args = []): array {
    $st = db()->prepare("SELECT * FROM leads WHERE $where ORDER BY id DESC");
    $st->execute($args);
    $rows = [];
    foreach ($st as $l) {
        $rows[] = [(int)$l['id'], date('d-m-Y h:i A', strtotime($l['created_at'])), $l['name'], $l['phone'], $l['email'], $l['project'], $l['ctype'], $l['location'], $l['message'],
                   $l['status'], $l['notes'], $l['lead_source'] ?: 'Direct Website', $l['utm_source'], $l['utm_medium'], $l['utm_campaign'], $l['utm_term'], $l['utm_content'],
                   $l['click_id'], $l['landing_page'], $l['page'], $l['referrer']];
    }
    return $rows;
}
function leads_xlsx(string $where = '1=1', array $args = []): string {
    return xlsx_build(LEAD_COLUMNS, lead_rows($where, $args), 'Leads', [7, 19, 22, 16, 26, 20, 18, 22, 40, 16, 30, 18, 14, 12, 18, 16, 16, 22, 24, 22, 24]);
}
/** Keep an always-current Excel copy on the server (refreshed after every lead and daily). */
function refresh_excel_copy(): void {
    @file_put_contents(DATA_DIR . '/exports/all-leads.xlsx', leads_xlsx(), LOCK_EX);
}

/** Retry failed emails/syncs, refresh the Excel copy and send yesterday's digest. */
function daily_job(): void {
    foreach (db()->query("SELECT id FROM leads WHERE email_sent = -1 AND created_at >= datetime('now','-3 days','localtime')")->fetchAll() as $r) notify_lead((int)$r['id']);
    if (setting('sheets_webhook')) foreach (db()->query("SELECT id FROM leads WHERE sheet_synced <> 1 ORDER BY id DESC LIMIT 50")->fetchAll() as $r) sync_lead_to_sheet((int)$r['id']);
    refresh_excel_copy();
    // prune raw analytics older than 13 months
    db()->exec("DELETE FROM events WHERE day < date('now','-13 months')");
    db()->exec("DELETE FROM login_attempts WHERE ts < " . (time() - 86400));
    if (!setting('daily_digest')) return;
    $y = date('Y-m-d', strtotime('-1 day'));
    $count = (int)db()->query("SELECT COUNT(*) FROM leads WHERE substr(created_at,1,10) = " . db()->quote($y))->fetchColumn();
    $open = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status = 'New'")->fetchColumn();
    $total = (int)db()->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $visitors = (int)db()->query("SELECT COUNT(DISTINCT visitor) FROM events WHERE type='pageview' AND day = " . db()->quote($y))->fetchColumn();
    $list = '';
    foreach (db()->query("SELECT * FROM leads WHERE substr(created_at,1,10) = " . db()->quote($y) . ' ORDER BY id') as $l) {
        $list .= '- ' . substr($l['created_at'], 11, 5) . "  {$l['name']}  {$l['phone']}  {$l['project']}\n";
    }
    $text = 'Daily summary for ' . date('d M Y', strtotime($y)) . "\n\nNew leads: $count\nVisitors: $visitors\nLeads still marked New: $open\nAll-time leads: $total\n\n"
          . ($list ?: "No new enquiries yesterday.\n") . "\nThe attached Excel file has every lead to date.";
    $r = send_mail((array)setting('lead_emails'), "Daily leads: $count new (" . date('d M', strtotime($y)) . ')', $text, '',
        [['name' => 'sri-leads-' . date('Y-m-d') . '.xlsx', 'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'data' => leads_xlsx()]]);
    log_msg('daily', 'digest ' . ($r['ok'] ? 'sent' : 'failed: ' . $r['error']));
}

/** One-time import of leads saved by the previous form script (_leads/enquiries.csv). */
function import_old_leads(): int {
    $file = SITE_ROOT . '/_leads/enquiries.csv';
    $mark = DATA_DIR . '/cache/old-leads-imported';
    if (!is_file($file) || is_file($mark)) return 0;
    $n = 0;
    if ($fh = @fopen($file, 'r')) {
        $st = db()->prepare("INSERT INTO leads (created_at, name, phone, email, project, message, page, ip, status, notes, email_sent) VALUES (?,?,?,?,?,?,?,?, 'New', 'Imported from the earlier website form', 1)");
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($r) < 7 || !preg_match('/\d/', (string)$r[2])) continue;   // skip header or broken lines
            $ts = strtotime((string)$r[0]);
            $st->execute([$ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s'), $r[1], preg_replace('/^\+91\s*/', '+91 ', (string)$r[2]), $r[3], $r[4], $r[5], $r[6], $r[7] ?? '']);
            $n++;
        }
        fclose($fh);
    }
    file_put_contents($mark, date('c') . " $n");
    if ($n) { audit('import', "$n leads from the earlier form"); refresh_excel_copy(); }
    return $n;
}
