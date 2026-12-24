<?php
/** Site health: server checks, security checks, Google PageSpeed scores, error log and activity log. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/seo.php';
require_login();

$checks = [];
$add = function (string $group, bool $ok, string $label, string $fix = '', bool $warnOnly = false) use (&$checks) { $checks[$group][] = compact('ok', 'label', 'fix', 'warnOnly'); };
$add('Server', PHP_VERSION_ID >= 80400, 'PHP version ' . PHP_VERSION, 'Choose PHP 8.4 or newer in Hostinger hPanel → Advanced → PHP Configuration.');
foreach (['pdo_sqlite' => 'Database (SQLite)', 'gd' => 'Image processing (GD)', 'openssl' => 'Secure connections (OpenSSL)', 'curl' => 'Outgoing requests (cURL)', 'mbstring' => 'Text handling (mbstring)'] as $ext => $name)
    $add('Server', extension_loaded($ext), $name, "Enable the $ext extension in hPanel → PHP Configuration → PHP extensions.");
$free = @disk_free_space(SITE_ROOT);
$add('Server', $free === false || $free > 200 * 1024 * 1024, 'Free disk space: ' . ($free === false ? 'unknown' : number_format($free / 1073741824, 1) . ' GB'), 'Free up space or upgrade the hosting plan.', true);
$add('Server', is_writable(SITE_ROOT . '/index.html'), 'Pages can be saved from the dashboard', 'Set page file permissions to 644 in File Manager.');
$add('Server', is_writable(DATA_DIR), 'Private data folder is writable', 'Set _data folder permissions to 755.');
$add('Server', !is_dir(UPLOAD_DIR) || is_writable(UPLOAD_DIR), 'Upload folder is writable', 'Set assets/img/uploads permissions to 755.');
$dbSize = @filesize(DATA_DIR . '/site.sqlite');
$add('Server', true, 'Database size: ' . ($dbSize ? number_format($dbSize / 1048576, 1) . ' MB' : 'new'));

$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$add('Security', $https, 'Admin opened over HTTPS', 'Turn on the free SSL certificate in hPanel → Security → SSL.');
$host = parse_url(site_url(), PHP_URL_HOST);
$sslDays = null;
if ($host && function_exists('stream_socket_client')) {
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_server_name' => $host]]);
    $c = @stream_socket_client("ssl://$host:443", $en, $es, 6, STREAM_CLIENT_CONNECT, $ctx);
    if ($c) { $cert = openssl_x509_parse(stream_context_get_params($c)['options']['ssl']['peer_certificate']); $sslDays = (int)floor(($cert['validTo_time_t'] - time()) / 86400); fclose($c); }
}
$add('Security', $sslDays === null || $sslDays > 14, $sslDays === null ? "SSL certificate for $host: could not check" : "SSL certificate valid for $sslDays more days", 'Renew the SSL certificate in hPanel (it is usually automatic).', $sslDays === null);
$add('Security', is_file(DATA_DIR . '/.htaccess'), 'Private data folder is locked', 'Reload any admin page to recreate _data/.htaccess.');
$add('Security', !is_file(DATA_DIR . '/SETUP-CODE.txt'), 'One-time setup code removed', 'Delete _data/SETUP-CODE.txt in File Manager.');
$add('Security', is_file(UPLOAD_DIR . '/.htaccess'), 'Scripts blocked in the upload folder', 'Restore assets/img/uploads/.htaccess from the website files.');
$add('Security', (int)db()->query('SELECT COUNT(*) FROM login_attempts WHERE ts > ' . (time() - 86400))->fetchColumn() < 20, 'Failed sign-ins in the last 24 hours: ' . (int)db()->query('SELECT COUNT(*) FROM login_attempts WHERE ts > ' . (time() - 86400))->fetchColumn(), 'Many failed sign-ins: use long, unique passwords.', true);

$emails = (array)setting('lead_emails');
$failed = (int)db()->query('SELECT COUNT(*) FROM leads WHERE email_sent = -1')->fetchColumn();
$add('Leads', (bool)$emails, $emails ? 'Lead alerts go to ' . implode(', ', $emails) : 'No email address receives lead alerts', 'Add one in Settings → Email.');
$add('Leads', $failed === 0, $failed ? "$failed lead email(s) failed to send" : 'All lead emails sent', 'Set up SMTP in Settings → Email for reliable delivery.');
$add('Leads', (bool)setting('smtp_host'), setting('smtp_host') ? 'Email sent through SMTP (' . setting('smtp_host') . ')' : 'Email sent with the basic PHP mailer', 'SMTP with your domain mailbox is more reliable (Settings → Email).', true);
$add('Leads', is_file(DATA_DIR . '/leads-backup.csv') || !(int)db()->query('SELECT COUNT(*) FROM leads')->fetchColumn(), 'Backup copy of every lead (CSV) kept', '');
$stamp = @file_get_contents(DATA_DIR . '/cache/daily.stamp');
$add('Leads', $stamp && $stamp >= date('Y-m-d', strtotime('-2 days')), 'Daily tasks last ran: ' . ($stamp ?: 'not yet'), 'Daily tasks run automatically when the site gets visits. Add the cron job in Settings for guaranteed timing.', true);

$errLog = DATA_DIR . '/logs/error.log';
$errors = is_file($errLog) ? array_slice(file($errLog, FILE_IGNORE_NEW_LINES) ?: [], -15) : [];
$auditRows = db()->query('SELECT * FROM audit ORDER BY id DESC LIMIT 30')->fetchAll();
$psi = db()->query('SELECT * FROM psi_runs ORDER BY id DESC LIMIT 12')->fetchAll();
$total = array_sum(array_map('count', $checks));
$okCount = array_sum(array_map(fn($g) => count(array_filter($g, fn($c) => $c['ok'])), $checks));
admin_head('Site health', 'health');
?>
<div class="kpis">
  <div class="kpi"><small>Health checks passed</small><b><?= $okCount ?>/<?= $total ?></b></div>
  <div class="kpi"><small>SSL certificate</small><b><?= $sslDays === null ? '-' : $sslDays . ' days' ?></b><span>until renewal</span></div>
  <div class="kpi"><small>Latest mobile speed score</small><b id="k-perf"><?= h(($r = array_values(array_filter($psi, fn($p) => $p['strategy'] === 'mobile'))[0] ?? null) ? $r['perf'] : '-') ?></b><span>Google PageSpeed</span></div>
</div>

<div class="card">
  <div class="card__head"><div><h2>Speed and quality test</h2><p>Runs Google PageSpeed Insights (free) on the live site. Takes about 30 seconds.</p></div>
    <div class="row"><select id="psi-page" style="width:auto"><?php foreach (site_pages() as $p): if (in_array($p, SYSTEM_PAGES, true)) continue; ?><option value="<?= h($p) ?>"><?= h($p) ?></option><?php endforeach; ?></select>
      <select id="psi-strategy" style="width:auto"><option value="mobile">Mobile</option><option value="desktop">Desktop</option></select>
      <button class="btn btn--primary" id="psi-run" type="button">Run test</button></div></div>
  <div id="psi-out"></div>
  <?php if ($psi): ?>
  <div class="table-wrap mt"><table class="t"><thead><tr><th>Tested</th><th>Page</th><th>Device</th><th class="num">Speed</th><th class="num">SEO</th><th class="num">Accessibility</th><th class="num">Best practice</th><th class="num">LCP</th><th class="num">CLS</th></tr></thead><tbody>
  <?php foreach ($psi as $p): ?><tr><td><?= h(date('d M, h:i A', strtotime($p['ts']))) ?></td><td><?= h($p['url']) ?></td><td><?= h(ucfirst($p['strategy'])) ?></td>
    <?php foreach (['perf', 'seo', 'a11y', 'bp'] as $k): $v = (int)$p[$k]; ?><td class="num"><span class="pill pill--<?= $v >= 90 ? 'ok' : ($v >= 50 ? 'warn' : 'err') ?>"><?= $v ?></span></td><?php endforeach; ?>
    <td class="num"><?= round((float)$p['lcp'] / 1000, 1) ?>s</td><td class="num"><?= round((float)$p['cls'], 3) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</div>

<div class="grid grid-2">
<?php foreach ($checks as $group => $list): ?>
  <div class="card"><div class="card__head"><h2><?= h($group) ?></h2></div>
    <?php foreach ($list as $c): ?><div class="issue"><?= $c['ok'] ? '<span class="pill pill--ok">OK</span>' : ($c['warnOnly'] ? '<span class="pill pill--warn">Check</span>' : '<span class="pill pill--err">Fix</span>') ?><span><?= h($c['label']) ?></span><?php if (!$c['ok'] && $c['fix']): ?><small><?= h($c['fix']) ?></small><?php endif; ?></div><?php endforeach; ?>
  </div>
<?php endforeach; ?>
</div>

<div class="grid grid-2">
  <div class="card"><div class="card__head"><div><h2>Activity log</h2><p>Who changed what in the dashboard.</p></div></div>
    <div class="table-wrap"><table class="t"><thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead><tbody>
    <?php foreach ($auditRows as $a): ?><tr><td><small><?= h(date('d M, h:i A', strtotime($a['ts']))) ?></small></td><td><?= h($a['user']) ?></td><td><?= h($a['action']) ?> <small class="muted"><?= h(mb_strimwidth((string)$a['detail'], 0, 80, '…')) ?></small></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
  <div class="card"><div class="card__head"><div><h2>Recent errors</h2><p>Technical messages for your developer.</p></div></div>
    <?php if (!$errors): ?><p class="note note--ok">No errors logged.</p><?php else: ?><pre class="mono"><?= h(implode("\n", $errors)) ?></pre><?php endif; ?></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, api, toast, esc } = SRI;
  const base = <?= json_encode(site_url()) ?>, key = <?= json_encode((string)setting('psi_key')) ?>;
  $('#psi-run').addEventListener('click', async () => {
    const page = $('#psi-page').value, strategy = $('#psi-strategy').value, b = $('#psi-run');
    const url = base + (page === 'index.html' ? '' : page);
    b.classList.add('is-busy'); b.textContent = 'Testing…'; $('#psi-out').innerHTML = `<p class="muted">Google is loading ${esc(url)}…</p>`;
    const q = new URLSearchParams({ url, strategy }); ['performance', 'seo', 'accessibility', 'best-practices'].forEach(c => q.append('category', c)); if (key) q.set('key', key);
    try {
      const res = await fetch('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' + q);
      const j = await res.json();
      if (!res.ok) throw new Error(j.error?.message || 'PageSpeed failed');
      const c = j.lighthouseResult.categories, a = j.lighthouseResult.audits;
      const scores = { performance: Math.round(c.performance.score * 100), seo: Math.round(c.seo.score * 100), accessibility: Math.round(c.accessibility.score * 100), best: Math.round(c['best-practices'].score * 100) };
      await api('psi_save', { page, strategy, scores, lcp: a['largest-contentful-paint'].numericValue, cls: a['cumulative-layout-shift'].numericValue, tbt: a['total-blocking-time'].numericValue, fcp: a['first-contentful-paint'].numericValue });
      const opp = Object.values(a).filter(x => x.details?.type === 'opportunity' && x.score !== null && x.score < 0.9).sort((x, y) => (y.details.overallSavingsMs || 0) - (x.details.overallSavingsMs || 0)).slice(0, 5);
      const cls = v => v >= 90 ? 'ok' : v >= 50 ? 'warn' : 'err';
      $('#psi-out').innerHTML = `<div class="kpis">${Object.entries({ Speed: scores.performance, SEO: scores.seo, Accessibility: scores.accessibility, 'Best practice': scores.best }).map(([k, v]) => `<div class="kpi"><small>${k}</small><b><span class="pill pill--${cls(v)}" style="font-size:22px">${v}</span></b></div>`).join('')}</div>
        <p class="mt"><b>Loading:</b> main content shows in ${esc(a['largest-contentful-paint'].displayValue)} · layout shift ${esc(a['cumulative-layout-shift'].displayValue)}</p>
        ${opp.length ? '<h3 class="mt" style="font-size:15px">Top suggestions</h3>' + opp.map(o => `<div class="issue"><span class="pill pill--info">Tip</span><span>${esc(o.title)}</span><small>${esc(o.displayValue || '')}</small></div>`).join('') : ''}`;
      toast('Test complete and saved');
    } catch (e) { $('#psi-out').innerHTML = `<p class="note note--warn">${esc(e.message)}. Google limits free tests without a key: add a free PageSpeed API key in Settings → Google for unlimited tests.</p>`; }
    b.classList.remove('is-busy'); b.textContent = 'Run test';
  });
});
</script>
<?php admin_foot();
