<?php
/** Optional scheduled task: hPanel → Cron Jobs → curl https://yourdomain/api/cron.php?key=… (hourly). */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
header('X-Robots-Tag: noindex');
header('Content-Type: text/plain; charset=utf-8');
$key = (string)($_GET['key'] ?? '');
if ($key === '' || !hash_equals((string)setting('cron_key'), $key)) { http_response_code(403); exit('denied'); }
maybe_run_daily();
echo 'ok';
