<?php
/** Dashboard overview: key numbers, trend, latest leads and quick health. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/stats.php';
require_login();
require_once dirname(__DIR__) . '/inc/leads.php';
import_old_leads();
maybe_run_daily();

$days = range_days();
$s = stats($days);
$latest = db()->query('SELECT * FROM leads ORDER BY id DESC LIMIT 6')->fetchAll();
$todayLeads = (int)db()->query("SELECT COUNT(*) FROM leads WHERE substr(created_at,1,10) = date('now','localtime')")->fetchColumn();
$newLeads = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status = 'New'")->fetchColumn();
$emailFails = (int)db()->query("SELECT COUNT(*) FROM leads WHERE email_sent = -1")->fetchColumn();
$cfg = settings();

admin_head('Overview', 'index');
?>
<?php if (isset($_GET['welcome'])): ?>
  <div class="note note--ok"><b>Your admin is ready.</b> Next steps: send a test email under <a href="settings.php#email">Settings → Email</a>, then add Google Analytics and Search Console under <a href="settings.php#google">Settings → Google</a>.</div>
<?php endif; ?>
<?php if (!$cfg['lead_emails']): ?><div class="note note--err">No email address receives leads yet. <a href="settings.php#email">Add one in Settings</a>. Leads are still saved here.</div><?php endif; ?>
<?php if ($emailFails): ?><div class="note note--warn"><?= $emailFails ?> lead email<?= $emailFails > 1 ? 's' : '' ?> could not be sent. The leads are safe below. Check <a href="settings.php#email">Settings → Email</a> (SMTP is the most reliable).</div><?php endif; ?>

<div class="row">
  <div class="tabs" role="tablist" aria-label="Period">
    <?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '12 months'] as $d => $l): ?>
      <a href="?days=<?= $d ?>"<?= $d === $days ? ' aria-current="page"' : '' ?>><?= $l ?></a>
    <?php endforeach; ?>
  </div>
</div>

<div class="kpis">
  <div class="kpi"><small>Visitors</small><b><?= number_format($s['visitors']) ?></b><span><?= delta($s['visitors'], $s['prev']['visitors']) ?></span></div>
  <div class="kpi"><small>Page views</small><b><?= number_format($s['views']) ?></b><span><?= delta($s['views'], $s['prev']['views']) ?></span></div>
  <div class="kpi"><small>Enquiries</small><b><?= number_format($s['leads']) ?></b><span><?= delta($s['leads'], $s['prev']['leads']) ?></span></div>
  <div class="kpi"><small>Conversion rate</small><b><?= $s['conv'] ?>%</b><span>visitors who sent an enquiry</span></div>
  <div class="kpi"><small>Button clicks</small><b><?= number_format($s['clicks']) ?></b><span>calls, WhatsApp, enquire…</span></div>
</div>

<div class="card">
  <div class="card__head"><h2>Traffic and enquiries</h2>
    <div class="legend"><span><i style="background:#0d7dc0"></i>Visitors</span><span><i style="background:#16794a"></i>Enquiries</span></div></div>
  <div class="chart" id="chart"></div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card__head"><h2>Latest enquiries</h2><a class="btn btn--sm" href="leads.php">All leads</a></div>
    <?php if (!$latest): ?><p class="empty">No enquiries yet. They will appear here the moment someone submits a form.</p><?php else: ?>
    <div class="list">
      <?php foreach ($latest as $l): ?>
        <div><div style="flex:1;min-width:0"><b><?= h($l['name']) ?></b> <span class="muted">· <?= h($l['project']) ?></span><br><small class="muted"><?= h(date('d M, h:i A', strtotime($l['created_at']))) ?> · <?= h($l['phone']) ?></small></div>
          <span class="pill <?= $l['status'] === 'New' ? 'pill--info' : '' ?>"><?= h($l['status']) ?></span></div>
      <?php endforeach; ?>
    </div><?php endif; ?>
  </div>
  <div class="card">
    <div class="card__head"><h2>At a glance</h2></div>
    <div class="list">
      <div><span style="flex:1">Enquiries today</span><b><?= $todayLeads ?></b></div>
      <div><span style="flex:1">Leads waiting for a call (status New)</span><b><?= $newLeads ?></b></div>
      <div><span style="flex:1">Form completion (started → sent)</span><b><?= $s['form_conv'] ?>%</b></div>
      <div><span style="flex:1">Most viewed page</span><b><?= h($s['pages'][0]['path'] ?? '-') ?></b></div>
      <div><span style="flex:1">Top enquiry interest</span><b><?= h($s['lead_projects'][0]['project'] ?? '-') ?></b></div>
      <div><span style="flex:1">Google Analytics</span><?= $cfg['ga4_id'] ? '<span class="pill pill--ok">Connected</span>' : '<a class="pill pill--warn" href="settings.php#google">Not set up</a>' ?></div>
    </div>
    <div class="row mt"><a class="btn btn--sm" href="analytics.php?days=<?= $days ?>">Full analytics</a><a class="btn btn--sm" href="health.php">Site health</a><a class="btn btn--sm" href="seo.php">SEO check</a></div>
  </div>
</div>
<script>window.addEventListener('load', () => SRI.chart(document.getElementById('chart'), <?= json_encode($s['series']['labels']) ?>, [
  { name: 'visitors', color: '#0d7dc0', values: <?= json_encode($s['series']['visitors']) ?> },
  { name: 'enquiries', color: '#16794a', type: 'bar', values: <?= json_encode($s['series']['leads']) ?> }]));</script>
<?php admin_foot();
