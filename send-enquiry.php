<?php
/**
 * Enquiry handler for every form on the website.
 * 1. validates the submission, 2. saves it (database + CSV backup),
 * 3. emails it, 4. syncs it to Google Sheets (optional), 5. refreshes the Excel copy.
 * Returns JSON for the site's fetch() call, or redirects to the Thank You page for no-JS posts.
 */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/leads.php';

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function respond(bool $ok, string $msg, int $code = 200): never {
    global $wantsJson;
    if ($wantsJson) json_out(['ok' => $ok, 'message' => $msg, 'redirect' => $ok ? 'thank-you.html' : null], $code);
    if ($ok) { header('Location: thank-you.html', true, 303); exit; }
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width'><meta name=robots content=noindex><title>Enquiry</title>"
       . "<body style='font-family:system-ui;padding:40px;max-width:560px;margin:auto'><h1>Sorry</h1><p>" . h($msg) . "</p>"
       . "<p><a href='javascript:history.back()'>Go back</a> · <a href='tel:+919030055509'>Call +91 90300 55509</a></p></body>";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'Method not allowed.', 405);
if (!empty($_POST['website'])) respond(true, 'Thank you.');   // honeypot: bots fill hidden fields
// Time trap: real people take more than a couple of seconds to fill a form (ft = ms since the form appeared)
if (isset($_POST['ft']) && (int)$_POST['ft'] > 0 && (int)$_POST['ft'] < 2500) { log_msg('spam', 'too fast from ' . client_ip()); respond(true, 'Thank you.'); }

$clean = fn(string $k, int $max = 200): string =>
    trim(mb_substr(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? '')), 0, $max));

$name    = $clean('name', 80);
$phone   = preg_replace('/[^\d+]/', '', $clean('phone', 20));
$email   = $clean('email', 120);
$project = $clean('project', 60);
$message = trim(mb_substr(str_replace("\r", '', (string)($_POST['message'] ?? '')), 0, 1000));
$page    = $clean('page', 160);
$form    = $clean('form', 30);                 // which form was used, e.g. 'construction-quote'
$location = $clean('location', 120);
$ctype   = $clean('ctype', 30);

// Strip a +91 / 0 prefix only when the number is longer than 10 digits (so 91xxxxxxxx stays intact)
$digits = preg_replace('/\D/', '', $phone);
if (strlen($digits) === 12 && str_starts_with($digits, '91')) $digits = substr($digits, 2);
elseif (strlen($digits) === 11 && $digits[0] === '0') $digits = substr($digits, 1);
// Options come from _src/partials/project-options.html
$allowedProjects = ['Orchids Emerald', 'Orchids Emerald 2.0', 'Orchids Gardenia', 'Orchids Elite', 'Aura', '2 & 3 BHK homes', 'Apartments', 'Open plots', 'Construction', 'Not sure yet'];

if (mb_strlen($name) < 2)                          respond(false, 'Please enter your name.', 422);
if (!preg_match('/^[6-9]\d{9}$/', $digits))        respond(false, 'Please enter a valid 10-digit mobile number.', 422);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Please enter a valid email address.', 422);
if (!in_array($project, $allowedProjects, true))   $project = 'Not sure yet';
if ($form === 'construction-quote') {
    $project = 'Construction';
    if (mb_strlen($location) < 2)                                   respond(false, 'Please enter the project location.', 422);
    if (!in_array($ctype, CONSTRUCTION_TYPES, true))                respond(false, 'Please choose the type of construction.', 422);
} else {
    $ctype = in_array($ctype, CONSTRUCTION_TYPES, true) ? $ctype : '';
}
// Obvious spam: link-stuffed messages
if (preg_match_all('#https?://|www\.#i', $message . ' ' . $name . ' ' . $location) > 1) { log_msg('spam', 'links from ' . client_ip()); respond(true, 'Thank you.'); }

// Rate limit: one submission per IP every 20 seconds
$ip = client_ip();
$rateFile = DATA_DIR . '/cache/rate_' . md5($ip);
// A repeat from the same number is merged into the earlier lead below, so it is not rate limited
try { $isRepeat = recent_lead_id('+91 ' . $digits, 30) > 0; } catch (Throwable) { $isRepeat = false; }
if (!$isRepeat && is_file($rateFile) && time() - (int)filemtime($rateFile) < 20) respond(false, 'Please wait a moment before sending again.', 429);
@touch($rateFile);
// No more than 15 enquiries a day from one connection
$dayFile = DATA_DIR . '/cache/day_' . date('Ymd') . '_' . md5($ip);
$dayCount = (int)@file_get_contents($dayFile) + 1;
@file_put_contents($dayFile, (string)$dayCount);
if ($dayCount > 15) { log_msg('spam', 'daily limit ' . $ip); respond(false, 'We have already received your enquiries today. Please call +91 90300 55509.', 429); }

// Where the visitor came from (sent by the browser from the ad / landing URL)
$clickId = '';
foreach (['gclid', 'gbraid', 'wbraid', 'fbclid'] as $k) if ($v = preg_replace('/[^\w\-.]/', '', $clean($k, 200))) { $clickId = $k . ':' . $v; break; }
$utmSource = $clean('utm_source', 60); $utmMedium = $clean('utm_medium', 60); $ref = $clean('ref', 200);
$leadSource = classify_source($utmSource, $utmMedium, $clickId, $ref);

$lead = [
    'name' => $name, 'phone' => '+91 ' . $digits, 'email' => $email, 'project' => $project, 'message' => $message, 'page' => $page,
    'referrer'     => $clean('ref', 200),
    'utm_source'   => $utmSource, 'utm_medium' => $utmMedium, 'utm_campaign' => $clean('utm_campaign', 120),
    'utm_term' => $clean('utm_term', 120), 'utm_content' => $clean('utm_content', 120), 'click_id' => $clickId,
    'landing_page' => $clean('landing', 200), 'lead_source' => $leadSource, 'location' => $location, 'ctype' => $ctype, 'form' => $form,
    'ip' => $ip, 'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250),
];

// Same mobile number again within 30 minutes (double click, back button, resubmit): keep one lead
try {
    if ($dup = recent_lead_id($lead['phone'], 30)) {
        $note = 'Sent the form again on ' . date('d M, h:i A') . ($lead['message'] ? ': ' . $lead['message'] : '') . ($ctype ? " ($ctype, $location)" : '');
        db()->prepare("UPDATE leads SET notes = CASE WHEN notes = '' THEN ? ELSE notes || char(10) || ? END, updated_at = ? WHERE id = ?")
            ->execute([$note, $note, date('Y-m-d H:i:s'), $dup]);
        respond(true, 'Thank you. Our team will call you shortly.');
    }
} catch (Throwable $e) { log_msg('error', 'dup check: ' . $e->getMessage()); }

try {
    $id = save_lead($lead);
} catch (Throwable $e) {
    log_msg('error', 'save_lead: ' . $e->getMessage());
    // The CSV backup in save_lead() runs before the database, so the lead is still on disk.
    $id = 0;
}

// Reply to the visitor straight away, then do the slower work (email, Sheets, Excel).
if ($wantsJson && function_exists('fastcgi_finish_request')) {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'message' => 'Thank you. Our team will call you shortly.', 'redirect' => 'thank-you.html']);
    fastcgi_finish_request();
    $replied = true;
}
if ($id) {
    try { notify_lead($id); } catch (Throwable $e) { log_msg('error', 'notify: ' . $e->getMessage()); }
    try { sync_lead_to_sheet($id); } catch (Throwable $e) { log_msg('error', 'sheets: ' . $e->getMessage()); }
    try { refresh_excel_copy(); } catch (Throwable $e) { log_msg('error', 'excel: ' . $e->getMessage()); }
} else {
    // Database unavailable: still email the lead directly.
    $t = "New website enquiry\n\n"; foreach ($lead as $k => $v) $t .= "$k: $v\n";
    send_mail((array)setting('lead_emails'), "New enquiry: $project - $name", $t);
}
maybe_run_daily();
if (!empty($replied)) exit;
respond(true, 'Thank you. Our team will call you shortly.');
