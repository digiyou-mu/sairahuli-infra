<?php
/** Analytics: traffic, sources, devices, button clicks, form conversions, plus Google Analytics when connected. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/stats.php';
require_login();
$days = range_days();
$s = stats($days);
$ga = null;
if (setting('ga4_property') && is_file(DATA_DIR . '/google-service-account.json')) { require_once dirname(__DIR__) . '/inc/google.php'; $ga = ga4_report(min($days, 365)); }

function bars(array $rows, string $label, string $value, int $limit = 12, ?callable $fmt = null): string {
    if (!$rows) return '<p class="muted">No data yet for this period.</p>';
    $max = max(1, ...array_map(fn($r) => (int)$r[$value], $rows));
    $o = '<div class="list">';
    foreach (array_slice($rows, 0, $limit) as $r) {
        $l = $fmt ? $fmt($r[$label]) : $r[$label];
        $o .= '<div style="display:block"><div class="row"><span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . h($l) . '</span><b>' . number_format((int)$r[$value]) . '</b></div><div class="bar"><i style="width:' . round($r[$value] / $max * 100) . '%"></i></div></div>';
    }
    return $o . '</div>';
}
$kindNames = ['call' => 'Call buttons', 'whatsapp' => 'WhatsApp buttons', 'brochure' => 'Brochure downloads', 'email' => 'Email links', 'directions' => 'Directions / maps', 'enquire' => 'Enquire / book visit', 'button' => 'Other buttons'];
admin_head('Analytics', 'analytics');
?>
<div class="row">
  <div class="tabs"><?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '12 months'] as $d => $l): ?><a href="?days=<?= $d ?>"<?= $d === $days ? ' aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach; ?></div>
  <span class="spacer"></span><span class="hint">Built-in, cookie-free visitor counting. No consent banner needed.</span>
</div>
<div class="kpis">
  <div class="kpi"><small>Visitors</small><b><?= number_format($s['visitors']) ?></b><span><?= delta($s['visitors'], $s['prev']['visitors']) ?></span></div>
  <div class="kpi"><small>Page views</small><b><?= number_format($s['views']) ?></b><span><?= $s['visitors'] ? round($s['views'] / $s['visitors'], 1) : 0 ?> pages per visitor</span></div>
  <div class="kpi"><small>Started a form</small><b><?= number_format($s['starts']) ?></b><span>visitors who began typing</span></div>
  <div class="kpi"><small>Enquiries sent</small><b><?= number_format($s['leads']) ?></b><span><?= delta($s['leads'], $s['prev']['leads']) ?></span></div>
  <div class="kpi"><small>Conversion rate</small><b><?= $s['conv'] ?>%</b><span>of visitors sent an enquiry</span></div>
</div>
<div class="card">
  <div class="card__head"><h2>Visitors, page views and enquiries</h2><div class="legend"><span><i style="background:#0d7dc0"></i>Visitors</span><span><i style="background:#8cc9f0"></i>Page views</span><span><i style="background:#16794a"></i>Enquiries</span></div></div>
  <div class="chart" id="chart"></div>
</div>
<div class="card">
  <div class="card__head"><div><h2>Enquiry funnel</h2><p>Where visitors drop off on the way to an enquiry.</p></div></div>
  <?php $f = [['Visitors', $s['visitors']], ['Clicked a button', (int)db()->query("SELECT COUNT(DISTINCT day||visitor) FROM events WHERE type='click' AND day >= date('now','-" . ($days - 1) . " days')")->fetchColumn()], ['Started a form', $s['starts']], ['Sent an enquiry', $s['leads']]]; $fm = max(1, $f[0][1]); ?>
  <div class="list"><?php foreach ($f as [$l, $v]): ?><div style="display:block"><div class="row"><span style="flex:1"><?= h($l) ?></span><b><?= number_format($v) ?></b><span class="muted" style="width:52px;text-align:right"><?= round($v / $fm * 100) ?>%</span></div><div class="bar"><i style="width:<?= min(100, round($v / $fm * 100)) ?>%"></i></div></div><?php endforeach; ?></div>
</div>
<div class="grid grid-3">
  <div class="card"><div class="card__head"><h2>Most viewed pages</h2></div><?= bars($s['pages'], 'path', 'views') ?></div>
  <div class="card"><div class="card__head"><h2>Where visitors come from</h2></div><?= bars($s['refs'], 'src', 'visitors') ?></div>
  <div class="card"><div class="card__head"><h2>Devices</h2></div><?= bars($s['devices'], 'device', 'visitors', 5, 'ucfirst') ?></div>
</div>
<div class="grid grid-2">
  <div class="card"><div class="card__head"><div><h2>Button clicks by type</h2><p>Calls, WhatsApp, brochure and enquiry buttons.</p></div></div><?= bars($s['click_kinds'], 'kind', 'n', 10, fn($k) => $kindNames[strtolower((string)$k)] ?? ucfirst((string)$k)) ?></div>
  <div class="card"><div class="card__head"><h2>Most clicked buttons</h2></div>
    <?php if (!$s['click_top']): ?><p class="muted">No clicks recorded yet.</p><?php else: ?>
    <div class="table-wrap"><table class="t"><thead><tr><th>Button</th><th>Page</th><th class="num">Clicks</th></tr></thead><tbody>
    <?php foreach ($s['click_top'] as $r): ?><tr><td><?= h(preg_replace('/^[^:]+:\s*/', '', (string)$r['label'])) ?></td><td><small class="muted"><?= h($r['path']) ?></small></td><td class="num"><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div>
</div>
<div class="grid grid-3">
  <div class="card"><div class="card__head"><h2>Enquiries by project</h2></div><?= bars($s['lead_projects'], 'project', 'n') ?></div>
  <div class="card"><div class="card__head"><h2>Enquiries by page</h2></div><?= bars($s['lead_pages'], 'page', 'n') ?></div>
  <div class="card"><div class="card__head"><h2>Enquiries by source</h2></div><?= bars($s['lead_sources'], 'src', 'n') ?></div>
</div>

<div class="card" id="ga">
  <div class="card__head"><div><h2>Google Analytics 4</h2><p>Free. Adds deeper reports (audiences, campaigns, real time) in your Google account.</p></div>
    <?php if (setting('ga4_id')): ?><a class="btn btn--sm" href="https://analytics.google.com/" target="_blank" rel="noopener">Open Google Analytics</a><?php endif; ?></div>
  <?php if (!setting('ga4_id')): ?><p class="note">Not connected. Add your Measurement ID (starts with G-) under <a href="settings.php#google">Settings → Google</a>. Tracking starts on every page immediately.</p>
  <?php elseif (!$ga): ?><p class="note note--ok">Tracking is active (<?= h(setting('ga4_id')) ?>). To show GA4 numbers here as well, add the GA4 property ID and a Google service account under <a href="settings.php#google">Settings → Google</a>.</p>
  <?php elseif (!empty($ga['error'])): ?><p class="note note--warn"><?= h($ga['error']) ?></p>
  <?php else: ?>
    <div class="kpis">
      <div class="kpi"><small>Users</small><b><?= number_format($ga['users']) ?></b></div><div class="kpi"><small>Sessions</small><b><?= number_format($ga['sessions']) ?></b></div>
      <div class="kpi"><small>Views</small><b><?= number_format($ga['views']) ?></b></div><div class="kpi"><small>Engagement</small><b><?= $ga['engagement'] ?>%</b></div>
      <div class="kpi"><small>Avg. session</small><b><?= floor($ga['duration'] / 60) ?>m <?= $ga['duration'] % 60 ?>s</b></div>
    </div>
    <div class="mt"><?= bars($ga['channels'], 'name', 'sessions') ?></div><p class="hint mt">Updated <?= h($ga['fetched']) ?></p>
  <?php endif; ?>
</div>
<?php if (setting('looker_url')): ?>
<div class="card"><div class="card__head"><h2>Looker Studio report</h2><a class="btn btn--sm" href="<?= h(setting('looker_url')) ?>" target="_blank" rel="noopener">Open full screen</a></div>
  <iframe src="<?= h(setting('looker_url')) ?>" style="width:100%;height:720px;border:0;border-radius:10px" loading="lazy" title="Looker Studio report" sandbox="allow-scripts allow-same-origin allow-popups"></iframe></div>
<?php endif; ?>
<script>window.addEventListener('load', () => SRI.chart(document.getElementById('chart'), <?= json_encode($s['series']['labels']) ?>, [
  { name: 'page views', color: '#8cc9f0', values: <?= json_encode($s['series']['views']) ?> },
  { name: 'visitors', color: '#0d7dc0', values: <?= json_encode($s['series']['visitors']) ?> },
  { name: 'enquiries', color: '#16794a', type: 'bar', values: <?= json_encode($s['series']['leads']) ?> }]));</script>
<?php admin_foot();
