<?php
/**
 * Enquiry handler for Sai Rahuli Infra website forms.
 * Emails each lead to the sales inbox and appends it to a private CSV log.
 * Returns JSON for the site's fetch() call; plain HTML fallback for no-JS posts.
 */
declare(strict_types=1);

const TO_EMAIL   = 'support@sairahuliinfrapvtltd.com';
const FROM_EMAIL = 'no-reply@sairahuliinfrapvtltd.com';
const LOG_FILE   = __DIR__ . '/_leads/enquiries.csv';

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function respond(bool $ok, string $msg, int $code = 200): void {
    global $wantsJson;
    http_response_code($code);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $msg]);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $safe = htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
        echo "<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width'><title>Enquiry</title>"
           . "<body style='font-family:system-ui;padding:40px;max-width:560px;margin:auto'><h1>" . ($ok ? 'Thank you' : 'Sorry') . "</h1><p>$safe</p>"
           . "<p><a href='./'>Back to the website</a> · <a href='tel:+919030055509'>Call +91 90300 55509</a></p></body>";
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'Method not allowed.', 405);

// Honeypot: bots fill hidden fields; pretend success
if (!empty($_POST['website'])) respond(true, 'Thank you.');

$clean = fn(string $k, int $max = 200): string =>
    trim(mb_substr(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? '')), 0, $max));

$name    = $clean('name', 80);
$phone   = preg_replace('/[^\d+]/', '', $clean('phone', 20));
$email   = $clean('email', 120);
$project = $clean('project', 60);
$message = trim(mb_substr((string)($_POST['message'] ?? ''), 0, 1000));
$page    = $clean('page', 120);

$digits = preg_replace('/^(\+?91|0)/', '', $phone);
$allowedProjects = ['Orchids Emerald', 'Orchids Emerald 2.0', 'Orchids Bloom', 'Orchids Gardenia', 'Orchids Elite', 'Aura', '2 & 3 BHK homes', 'Apartments', 'Open plots', 'Construction', 'Not sure yet'];

if (mb_strlen($name) < 2)                          respond(false, 'Please enter your name.', 422);
if (!preg_match('/^[6-9]\d{9}$/', $digits))        respond(false, 'Please enter a valid 10-digit mobile number.', 422);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Please enter a valid email address.', 422);
if (!in_array($project, $allowedProjects, true))   respond(false, 'Please choose a project.', 422);

// Simple rate limit: one submission per IP every 30 seconds
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateFile = sys_get_temp_dir() . '/sri_rate_' . md5($ip);
if (is_file($rateFile) && time() - (int)filemtime($rateFile) < 30) respond(false, 'Please wait a moment before sending again.', 429);
@touch($rateFile);

$when = date('Y-m-d H:i:s');
$body = "New website enquiry\n\n"
      . "Name:    $name\n"
      . "Mobile:  +91 $digits\n"
      . "Email:   " . ($email ?: '-') . "\n"
      . "Project: $project\n"
      . "Message: " . ($message ?: '-') . "\n\n"
      . "Page:    $page\nTime:    $when\nIP:      $ip\n";

$headers = [
    'From: SRI Website <' . FROM_EMAIL . '>',
    'Content-Type: text/plain; charset=UTF-8',
];
if ($email !== '') $headers[] = 'Reply-To: ' . $email;

$sent = @mail(TO_EMAIL, "Site enquiry: $project – $name", $body, implode("\r\n", $headers));

// Keep a private log so no lead is lost if mail delivery fails
$logged = false;
if (!is_dir(dirname(LOG_FILE))) @mkdir(dirname(LOG_FILE), 0750, true);
if ($fh = @fopen(LOG_FILE, 'a')) {
    fputcsv($fh, [$when, $name, '+91' . $digits, $email, $project, $message, $page, $ip]);
    fclose($fh);
    $logged = true;
}

if ($sent || $logged) respond(true, 'Thank you. Our team will call you shortly.');
respond(false, 'We could not send your enquiry. Please call +91 90300 55509.', 500);
