<?php
/**
 * First-party, cookie-free analytics. The site sends small beacons for page views,
 * button clicks, form starts and leads. Visitors are counted with a daily-rotating
 * anonymous hash (no cookies, no IP stored), so no consent banner is required.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|lighthouse|headless|pingdom|uptime|monitor|curl|wget|python|scrapy|facebookexternalhit|whatsapp/i', $ua)) {
    http_response_code(204); exit;
}
$raw = file_get_contents('php://input', false, null, 0, 4096) ?: '';
$d = json_decode($raw, true);
if (!is_array($d)) { http_response_code(400); exit; }

$types = ['pageview', 'click', 'form_start', 'lead'];
$type = in_array($d['t'] ?? '', $types, true) ? $d['t'] : null;
if (!$type) { http_response_code(400); exit; }

$s = fn($v, $n) => mb_substr(trim(preg_replace('/[\x00-\x1F]/', '', (string)$v)), 0, $n);
$path = $s(parse_url((string)($d['p'] ?? '/'), PHP_URL_PATH) ?: '/', 120);
$path = preg_replace('#/index\.html$#', '/', $path);
$label = $s($d['l'] ?? '', 80);
$refHost = '';
if (!empty($d['r'])) {
    $host = strtolower((string)parse_url((string)$d['r'], PHP_URL_HOST));
    $own = strtolower((string)parse_url((string)setting('site_url'), PHP_URL_HOST));
    if ($host && $host !== $own && $host !== ($_SERVER['HTTP_HOST'] ?? '')) $refHost = $s(preg_replace('/^www\./', '', $host), 80);
}
$w = (int)($d['w'] ?? 0);
$device = preg_match('/iPad|Tablet/i', $ua) ? 'Tablet' : (preg_match('/Mobi|Android|iPhone/i', $ua) || ($w && $w < 768) ? 'Mobile' : 'Desktop');
$day = date('Y-m-d');
$visitor = substr(hash('sha256', $day . '|' . client_ip() . '|' . $ua . '|' . setting('track_salt')), 0, 16);

// Light abuse guard: at most 400 events per visitor per day
$n = db()->prepare('SELECT COUNT(*) FROM events WHERE day = ? AND visitor = ?');
$n->execute([$day, $visitor]);
if ((int)$n->fetchColumn() > 400) { http_response_code(204); exit; }

db()->prepare('INSERT INTO events (ts, day, type, path, label, ref_host, device, visitor, utm_source) VALUES (?,?,?,?,?,?,?,?,?)')
   ->execute([date('Y-m-d H:i:s'), $day, $type, $path, $label, $refHost, $device, $visitor, $s($d['u'] ?? '', 60)]);

http_response_code(204);
maybe_run_daily();
