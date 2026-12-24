<?php
/**
 * Free Google integrations through a service account (no OAuth pop-ups, no subscription):
 *   - Search Console: clicks, impressions, top queries and pages, URL indexing status
 *   - Google Analytics 4: users, sessions and page views
 * The service account key is uploaded in Settings and stored privately in /_data.
 * Results are cached for a few hours to stay well inside Google's free quotas.
 */
declare(strict_types=1);
defined('SRI') || exit;

const GOOGLE_KEY_FILE = DATA_DIR . '/google-service-account.json';

function google_key(): ?array {
    if (!is_file(GOOGLE_KEY_FILE)) return null;
    $k = json_decode((string)file_get_contents(GOOGLE_KEY_FILE), true);
    return (is_array($k) && !empty($k['client_email']) && !empty($k['private_key'])) ? $k : null;
}

function google_token(): array {
    $k = google_key();
    if (!$k) return ['error' => 'Upload a Google service account key in Settings → Google.'];
    $cache = DATA_DIR . '/cache/google-token.json';
    $c = is_file($cache) ? json_decode((string)file_get_contents($cache), true) : null;
    if ($c && ($c['exp'] ?? 0) > time() + 60 && ($c['client'] ?? '') === $k['client_email']) return ['token' => $c['token']];
    $b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $now = time();
    $jwt = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
        'iss' => $k['client_email'], 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
        'scope' => 'https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly',
    ]));
    if (!openssl_sign($jwt, $sig, $k['private_key'], OPENSSL_ALGO_SHA256)) return ['error' => 'The service account key could not be read.'];
    $jwt .= '.' . $b64($sig);
    $r = google_http('https://oauth2.googleapis.com/token', http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]), null, 'application/x-www-form-urlencoded');
    if (empty($r['access_token'])) return ['error' => 'Google sign-in failed: ' . ($r['error_description'] ?? $r['error'] ?? 'unknown error')];
    file_put_contents($cache, json_encode(['token' => $r['access_token'], 'exp' => $now + (int)($r['expires_in'] ?? 3600), 'client' => $k['client_email']]));
    return ['token' => $r['access_token']];
}

function google_http(string $url, ?string $body = null, ?string $token = null, string $type = 'application/json'): array {
    $headers = ["Content-Type: $type"];
    if ($token) $headers[] = "Authorization: Bearer $token";
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $out = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($out === false) return ['error' => 'Network error: ' . curl_error($ch)];
    $j = json_decode((string)$out, true) ?: [];
    if ($code >= 400) {
        $msg = $j['error']['message'] ?? $j['error_description'] ?? ('HTTP ' . $code);
        if (is_string($j['error'] ?? null) && !isset($j['error_description'])) $j['error_description'] = $j['error'];
        return ['error' => $msg] + $j;
    }
    return $j;
}

function google_cached(string $key, int $ttl, callable $fn): array {
    $f = DATA_DIR . '/cache/g-' . md5($key) . '.json';
    if (is_file($f) && time() - filemtime($f) < $ttl) return json_decode((string)file_get_contents($f), true) ?: [];
    $r = $fn();
    if (empty($r['error'])) file_put_contents($f, json_encode($r));
    return $r;
}

/** Search Console performance for the last N days (Google's data lags about 2 days). */
function gsc_report(int $days = 28, bool $fresh = false): array {
    $site = (string)setting('gsc_site');
    if ($site === '') return ['error' => 'Add your Search Console property in Settings → Google.'];
    $run = function () use ($site, $days) {
        $t = google_token(); if (isset($t['error'])) return $t;
        $end = date('Y-m-d', strtotime('-2 days')); $start = date('Y-m-d', strtotime("-" . ($days + 1) . " days"));
        $url = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($site) . '/searchAnalytics/query';
        $q = fn(array $dims, int $limit) => google_http($url, json_encode(['startDate' => $start, 'endDate' => $end, 'dimensions' => $dims, 'rowLimit' => $limit]), $t['token']);
        $byDate = $q(['date'], 500); if (isset($byDate['error'])) return ['error' => 'Search Console: ' . $byDate['error']];
        return ['start' => $start, 'end' => $end, 'by_date' => $byDate['rows'] ?? [], 'queries' => $q(['query'], 25)['rows'] ?? [], 'pages' => $q(['page'], 25)['rows'] ?? [],
                'devices' => $q(['device'], 5)['rows'] ?? [], 'fetched' => date('d M, h:i A')];
    };
    return $fresh ? $run() : google_cached("gsc$site$days", 6 * 3600, $run);
}

/** Indexing status of one URL (Search Console URL Inspection; 2,000 free checks a day). */
function gsc_inspect(string $url): array {
    $t = google_token(); if (isset($t['error'])) return $t;
    $r = google_http('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', json_encode(['inspectionUrl' => $url, 'siteUrl' => (string)setting('gsc_site')]), $t['token']);
    if (isset($r['error'])) return ['error' => 'Search Console: ' . $r['error']];
    $i = $r['inspectionResult']['indexStatusResult'] ?? [];
    return ['verdict' => $i['verdict'] ?? 'UNKNOWN', 'coverage' => $i['coverageState'] ?? '', 'last_crawl' => $i['lastCrawlTime'] ?? '', 'robots' => $i['robotsTxtState'] ?? '', 'canonical' => $i['googleCanonical'] ?? ''];
}

/** GA4 overview for the last N days. */
function ga4_report(int $days = 28, bool $fresh = false): array {
    $prop = preg_replace('/\D/', '', (string)setting('ga4_property'));
    if ($prop === '') return ['error' => 'Add your GA4 property ID (numbers only) in Settings → Google.'];
    $run = function () use ($prop, $days) {
        $t = google_token(); if (isset($t['error'])) return $t;
        $url = "https://analyticsdata.googleapis.com/v1beta/properties/$prop:runReport";
        $range = [['startDate' => $days . 'daysAgo', 'endDate' => 'today']];
        $tot = google_http($url, json_encode(['dateRanges' => $range, 'metrics' => [['name' => 'activeUsers'], ['name' => 'sessions'], ['name' => 'screenPageViews'], ['name' => 'engagementRate'], ['name' => 'averageSessionDuration']]]), $t['token']);
        if (isset($tot['error'])) return ['error' => 'Google Analytics: ' . $tot['error']];
        $src = google_http($url, json_encode(['dateRanges' => $range, 'dimensions' => [['name' => 'sessionDefaultChannelGroup']], 'metrics' => [['name' => 'sessions']], 'limit' => 8]), $t['token']);
        $v = $tot['rows'][0]['metricValues'] ?? [];
        return ['users' => (int)($v[0]['value'] ?? 0), 'sessions' => (int)($v[1]['value'] ?? 0), 'views' => (int)($v[2]['value'] ?? 0),
                'engagement' => round((float)($v[3]['value'] ?? 0) * 100), 'duration' => (int)($v[4]['value'] ?? 0),
                'channels' => array_map(fn($r) => ['name' => $r['dimensionValues'][0]['value'], 'sessions' => (int)$r['metricValues'][0]['value']], $src['rows'] ?? []),
                'fetched' => date('d M, h:i A')];
    };
    return $fresh ? $run() : google_cached("ga4$prop$days", 3 * 3600, $run);
}
