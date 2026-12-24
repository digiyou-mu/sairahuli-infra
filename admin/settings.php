<?php
/** Settings: lead email, Google Sheet, Google Analytics / Search Console, users, backups. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require_login();

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $sec = (string)($_POST['section'] ?? '');
    $c = [];
    if ($sec === 'email') {
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['lead_emails'] ?? '')) ?: []))));
        foreach ($list as $e) if (!filter_var($e, FILTER_VALIDATE_EMAIL)) $err = "\"$e\" is not a valid email address.";
        if (!$list) $err = 'Enter at least one email address for lead alerts.';
        $from = trim((string)($_POST['from_email'] ?? ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $err = 'Enter a valid "send from" address (ideally on your own domain).';
        $c = ['lead_emails' => $list, 'from_email' => $from, 'from_name' => mb_substr(trim((string)($_POST['from_name'] ?? 'SRI Website')), 0, 60),
              'smtp_host' => trim((string)($_POST['smtp_host'] ?? '')), 'smtp_port' => (int)($_POST['smtp_port'] ?? 465),
              'smtp_secure' => in_array($_POST['smtp_secure'] ?? '', ['ssl', 'tls', ''], true) ? $_POST['smtp_secure'] : 'ssl',
              'smtp_user' => trim((string)($_POST['smtp_user'] ?? '')), 'daily_digest' => !empty($_POST['daily_digest']),
              'digest_hour' => max(0, min(23, (int)($_POST['digest_hour'] ?? 9)))];
        if (($_POST['smtp_pass'] ?? '') !== '') $c['smtp_pass'] = (string)$_POST['smtp_pass'];
        if (!empty($_POST['smtp_clear'])) $c['smtp_pass'] = '';
    } elseif ($sec === 'sheet') {
        $u = trim((string)($_POST['sheets_webhook'] ?? ''));
        if ($u !== '' && !preg_match('#^https://script\.google\.com/macros/s/[\w\-]+/exec$#', $u)) $err = 'The link should look like https://script.google.com/macros/s/…/exec';
        $c = ['sheets_webhook' => $u];
    } elseif ($sec === 'google') {
        $ga = strtoupper(trim((string)($_POST['ga4_id'] ?? '')));
        if ($ga !== '' && !preg_match('/^G-[A-Z0-9]{4,15}$/', $ga)) $err = 'The Measurement ID should look like G-XXXXXXXXXX.';
        $vf = trim((string)($_POST['gsc_verify_file'] ?? ''));
        if ($vf !== '' && !preg_match('/^google[0-9a-f]{8,32}\.html$/', $vf)) $err = 'The verification file name should look like google1234abcd.html';
        $looker = trim((string)($_POST['looker_url'] ?? ''));
        if ($looker !== '' && !preg_match('#^https://lookerstudio\.google\.com/embed/#', $looker)) $err = 'Use the Looker Studio embed link (File → Embed report), starting with https://lookerstudio.google.com/embed/';
        $c = ['ga4_id' => $ga, 'ga4_property' => preg_replace('/\D/', '', (string)($_POST['ga4_property'] ?? '')), 'gsc_site' => trim((string)($_POST['gsc_site'] ?? '')),
              'gsc_verify_file' => $vf, 'psi_key' => preg_replace('/[^\w\-]/', '', (string)($_POST['psi_key'] ?? '')), 'looker_url' => $looker,
              'site_url' => rtrim(trim((string)($_POST['site_url'] ?? '')), '/') . '/'];
        if (!str_starts_with($c['site_url'], 'https://')) $err = 'The website address must start with https://';
        if (!$err && !empty($_FILES['sa']['tmp_name']) && is_uploaded_file($_FILES['sa']['tmp_name'])) {
            $k = json_decode((string)file_get_contents($_FILES['sa']['tmp_name']), true);
            if (($k['type'] ?? '') !== 'service_account' || empty($k['private_key']) || empty($k['client_email'])) $err = 'That file is not a Google service account key (JSON).';
            else { file_put_contents(DATA_DIR . '/google-service-account.json', json_encode($k)); @chmod(DATA_DIR . '/google-service-account.json', 0600); @unlink(DATA_DIR . '/cache/google-token.json'); audit('google key uploaded', $k['client_email']); }
        }
    }
    if (!$err && $c) {
        $old = settings();
        save_settings($c);
        if ($sec === 'google') {
            file_put_contents(SITE_ROOT . '/assets/js/site-config.js', 'window.SRI_CFG = ' . json_encode(['ga4' => $c['ga4_id']]) . ";\n");
            if ($old['gsc_verify_file'] && $old['gsc_verify_file'] !== $c['gsc_verify_file']) @unlink(SITE_ROOT . '/' . $old['gsc_verify_file']);
            if ($c['gsc_verify_file']) file_put_contents(SITE_ROOT . '/' . $c['gsc_verify_file'], 'google-site-verification: ' . $c['gsc_verify_file']);
            foreach (glob(DATA_DIR . '/cache/g-*.json') ?: [] as $f) @unlink($f);
        }
        audit('settings', $sec);
        $msg = 'Settings saved.';
    }
}
$s = settings(true);
$sheetKey = substr(hash('sha256', $s['cron_key'] . 'sheet'), 0, 24);
$cronUrl = site_url('api/cron.php?key=' . $s['cron_key']);
$users = db()->query('SELECT username, created_at, last_login FROM users ORDER BY id')->fetchAll();
$sa = is_file(DATA_DIR . '/google-service-account.json') ? json_decode((string)file_get_contents(DATA_DIR . '/google-service-account.json'), true) : null;
admin_head('Settings', 'settings');
?>
<?php if ($msg): ?><div class="note note--ok" role="status"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="note note--err" role="alert"><?= h($err) ?></div><?php endif; ?>

<div class="tabs" role="tablist">
  <a href="#email">Email alerts</a><a href="#sheet">Google Sheet</a><a href="#google">Google Analytics &amp; Search Console</a><a href="#users">Users</a><a href="#backup">Backups &amp; automation</a>
</div>

<div class="card" id="email">
  <div class="card__head"><div><h2>Lead email alerts</h2><p>Every enquiry is emailed instantly, and a daily summary with the Excel file is sent each morning.</p></div><button class="btn" type="button" id="test-mail">Send test email</button></div>
  <form class="form" method="post">
    <?= csrf_field() ?><input type="hidden" name="section" value="email">
    <div class="field"><label for="le">Send leads to</label><input id="le" name="lead_emails" type="text" value="<?= h(implode(', ', (array)$s['lead_emails'])) ?>" required><small>Separate several addresses with commas.</small></div>
    <div class="form-row">
      <div class="field"><label for="fe">Send from address</label><input id="fe" name="from_email" type="email" value="<?= h($s['from_email']) ?>"><small>Use an address on your domain (create it in Hostinger → Emails) so alerts don't land in spam.</small></div>
      <div class="field"><label for="fn">Sender name</label><input id="fn" name="from_name" type="text" value="<?= h($s['from_name']) ?>"></div>
    </div>
    <details class="acc"><summary>SMTP (recommended for reliable delivery)</summary><div>
      <p class="hint">For a Hostinger mailbox use host <code>smtp.hostinger.com</code>, port <code>465</code>, SSL, and the mailbox address and password.</p>
      <div class="form-row">
        <div class="field"><label for="sh">SMTP host</label><input id="sh" name="smtp_host" type="text" value="<?= h($s['smtp_host']) ?>" placeholder="smtp.hostinger.com"></div>
        <div class="field"><label for="sp">Port</label><input id="sp" name="smtp_port" type="number" value="<?= (int)$s['smtp_port'] ?>"></div>
        <div class="field"><label for="ss">Security</label><select id="ss" name="smtp_secure"><?php foreach (['ssl' => 'SSL (465)', 'tls' => 'STARTTLS (587)', '' => 'None'] as $k => $l): ?><option value="<?= $k ?>"<?= $s['smtp_secure'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="su">Username</label><input id="su" name="smtp_user" type="text" value="<?= h($s['smtp_user']) ?>" autocomplete="off"></div>
        <div class="field"><label for="spw">Password</label><input id="spw" name="smtp_pass" type="password" autocomplete="new-password" placeholder="<?= $s['smtp_pass'] ? 'Saved. Leave empty to keep it' : '' ?>"><?php if ($s['smtp_pass']): ?><label class="check mt"><input type="checkbox" name="smtp_clear"><span>Remove saved password</span></label><?php endif; ?></div>
      </div>
    </div></details>
    <div class="form-row">
      <label class="check"><input type="checkbox" name="daily_digest" <?= $s['daily_digest'] ? 'checked' : '' ?>><span>Send a daily summary with the Excel file of all leads</span></label>
      <div class="field"><label for="dh">Summary time</label><select id="dh" name="digest_hour"><?php for ($i = 6; $i <= 22; $i++): ?><option value="<?= $i ?>"<?= (int)$s['digest_hour'] === $i ? ' selected' : '' ?>><?= date('g A', mktime($i, 0)) ?></option><?php endfor; ?></select></div>
    </div>
    <div class="row"><button class="btn btn--primary" type="submit">Save email settings</button></div>
  </form>
</div>

<div class="card" id="sheet">
  <div class="card__head"><div><h2>Google Sheet (live Excel online)</h2><p>Optional and free: every new lead and status change is added to a Google Sheet your team can open in Excel or on the phone. The dashboard also keeps its own Excel file either way.</p></div>
    <div class="row"><button class="btn btn--sm" type="button" id="test-sheet">Test</button><button class="btn btn--sm" type="button" id="resync">Send all leads again</button></div></div>
  <details class="acc"><summary>How to connect (5 minutes, one time)</summary><div>
    <ol style="margin:0;padding-left:20px;display:grid;gap:8px">
      <li>Create a new Google Sheet (sheets.new) and name it, e.g. "Website leads".</li>
      <li>Open <b>Extensions → Apps Script</b>, delete what is there and paste the code below. Click <b>Save</b>.</li>
      <li>Click <b>Deploy → New deployment</b>, choose type <b>Web app</b>, set "Execute as" to <b>Me</b> and "Who has access" to <b>Anyone</b>. Click <b>Deploy</b> and allow access.</li>
      <li>Copy the <b>Web app URL</b> (ends in /exec), paste it below and save. Then press <b>Test</b>.</li>
    </ol>
    <pre class="mono" id="gs-code">const KEY = '<?= h($sheetKey) ?>';
const HEAD = ['Lead ID', 'Date', 'Name', 'Mobile', 'Email', 'Interested in', 'Message', 'Status', 'Page', 'Lead source', 'Construction type', 'Project location', 'Campaign'];
function doPost(e) {
  const d = JSON.parse(e.postData.contents);
  if (d.key !== KEY) return ContentService.createTextOutput('denied');
  const sh = SpreadsheetApp.getActiveSpreadsheet().getSheets()[0];
  if (sh.getLastRow() === 0) { sh.appendRow(HEAD); sh.getRange(1, 1, 1, HEAD.length).setFontWeight('bold'); sh.setFrozenRows(1); }
  if (d.test) return ContentService.createTextOutput('ok');
  const row = [d.id, d.date, d.name, "'" + d.phone, d.email, d.project, d.message, d.status, d.page, d.source, d.ctype || '', d.location || '', d.campaign || ''];
  const ids = sh.getRange(1, 1, sh.getLastRow(), 1).getValues().map(r => String(r[0]));
  const at = ids.indexOf(String(d.id));
  if (at > 0) sh.getRange(at + 1, 1, 1, row.length).setValues([row]); else sh.appendRow(row);
  return ContentService.createTextOutput('ok');
}</pre>
    <div class="row"><button class="btn btn--sm" type="button" id="copy-gs">Copy code</button></div>
  </div></details>
  <form class="form mt" method="post"><?= csrf_field() ?><input type="hidden" name="section" value="sheet">
    <div class="field"><label for="wh">Web app URL</label><input id="wh" name="sheets_webhook" type="url" value="<?= h($s['sheets_webhook']) ?>" placeholder="https://script.google.com/macros/s/…/exec"></div>
    <div class="row"><button class="btn btn--primary" type="submit">Save</button></div></form>
</div>

<div class="card" id="google">
  <div class="card__head"><div><h2>Google Analytics &amp; Search Console</h2><p>Both are free. The Measurement ID turns on Google Analytics tracking on every page. The service account lets this dashboard show your Google numbers.</p></div><button class="btn btn--sm" type="button" id="test-google">Test connection</button></div>
  <form class="form" method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="section" value="google">
    <div class="form-row">
      <div class="field"><label for="ga">GA4 Measurement ID</label><input id="ga" name="ga4_id" type="text" value="<?= h($s['ga4_id']) ?>" placeholder="G-XXXXXXXXXX"><small>Google Analytics → Admin → Data streams → Web.</small></div>
      <div class="field"><label for="gp">GA4 property ID (numbers)</label><input id="gp" name="ga4_property" type="text" value="<?= h($s['ga4_property']) ?>" placeholder="123456789"><small>Admin → Property settings. Needed to show GA numbers here.</small></div>
    </div>
    <div class="form-row">
      <div class="field"><label for="gs">Search Console property</label><input id="gs" name="gsc_site" type="text" value="<?= h($s['gsc_site']) ?>" placeholder="sc-domain:example.com"><small>Domain property: <code>sc-domain:yourdomain.com</code>. URL property: the full https:// address.</small></div>
      <div class="field"><label for="gv">Search Console verification file</label><input id="gv" name="gsc_verify_file" type="text" value="<?= h($s['gsc_verify_file']) ?>" placeholder="google1234abcd.html"><small>When adding a URL property, choose "HTML file" and type the file name here. We create the file for you.</small></div>
    </div>
    <div class="field"><label for="sa">Google service account key (JSON file)</label>
      <?php if ($sa): ?><p class="note note--ok">Connected as <code><?= h($sa['client_email']) ?></code>. <button class="btn btn--sm btn--danger" type="button" id="sa-rm" data-confirm="Remove the Google key?">Remove</button></p><?php endif; ?>
      <input id="sa" name="sa" type="file" accept="application/json,.json">
      <small>Free setup: in Google Cloud Console create a project, enable "Google Search Console API" and "Google Analytics Data API", create a service account and download a JSON key. Then add the service account's email as a user in Search Console (Settings → Users, Restricted) and in GA4 (Admin → Property access, Viewer).</small></div>
    <div class="form-row">
      <div class="field"><label for="pk">PageSpeed API key (optional)</label><input id="pk" name="psi_key" type="text" value="<?= h($s['psi_key']) ?>"><small>Free from Google Cloud. Removes the limit on speed tests.</small></div>
      <div class="field"><label for="lk">Looker Studio report (optional)</label><input id="lk" name="looker_url" type="url" value="<?= h($s['looker_url']) ?>" placeholder="https://lookerstudio.google.com/embed/…"><small>Shown on the Analytics page.</small></div>
    </div>
    <div class="field"><label for="su2">Website address</label><input id="su2" name="site_url" type="url" value="<?= h($s['site_url']) ?>"><small>Used for the sitemap, Google and speed tests.</small></div>
    <div class="row"><button class="btn btn--primary" type="submit">Save Google settings</button></div>
  </form>
  <div id="google-out" class="mt"></div>
</div>

<div class="grid grid-2" id="users">
  <div class="card"><div class="card__head"><h2>Admin users</h2></div>
    <div class="list"><?php foreach ($users as $u): ?><div><div style="flex:1"><b><?= h($u['username']) ?></b><?= $u['username'] === $_SESSION['user'] ? ' <span class="pill pill--info">you</span>' : '' ?><br><small class="muted">Last sign-in: <?= h($u['last_login'] ? date('d M Y, h:i A', strtotime($u['last_login'])) : 'never') ?></small></div>
      <?php if ($u['username'] !== $_SESSION['user']): ?><button class="btn btn--sm" type="button" data-reset="<?= h($u['username']) ?>">Reset password</button><button class="btn btn--sm btn--danger" type="button" data-rmuser="<?= h($u['username']) ?>" data-confirm="Remove <?= h($u['username']) ?>?">Remove</button><?php endif; ?></div><?php endforeach; ?></div>
    <form class="form mt" id="adduser"><h3 style="font-size:15px">Add a user</h3>
      <div class="form-row"><div class="field"><label for="nu">Username</label><input id="nu" name="username" type="text" required autocomplete="off"></div>
      <div class="field"><label for="np">Password</label><input id="np" name="password" type="password" required autocomplete="new-password" minlength="10"></div></div>
      <div class="row"><button class="btn" type="submit">Add user</button></div></form></div>
  <div class="card"><div class="card__head"><h2>Change my password</h2></div>
    <form class="form" id="pw">
      <div class="field"><label for="cp">Current password</label><input id="cp" name="current" type="password" required autocomplete="current-password"></div>
      <div class="field"><label for="pn">New password</label><input id="pn" name="new" type="password" required minlength="10" autocomplete="new-password"><small>At least 10 characters with letters and numbers.</small></div>
      <div class="row"><button class="btn btn--primary" type="submit">Change password</button></div></form></div>
</div>

<div class="card" id="backup">
  <div class="card__head"><div><h2>Backups &amp; automation</h2></div></div>
  <div class="list">
    <div><span style="flex:1"><b>All leads in Excel</b><br><small class="muted">Updated after every enquiry and every morning.</small></span><a class="btn btn--sm" href="leads.php?export=xlsx">Download</a></div>
    <div><span style="flex:1"><b>Website pages backup (ZIP)</b><br><small class="muted">All pages as edited here plus uploaded images. Give this to your developer before they upload a new version of the site, so your dashboard edits are kept.</small></span><a class="btn btn--sm" href="api.php?action=site_zip">Download</a></div>
    <div><span style="flex:1"><b>Run daily tasks now</b><br><small class="muted">Retries failed emails, syncs the Google Sheet, refreshes the Excel file and sends the summary.</small></span><button class="btn btn--sm" type="button" id="run-daily">Run now</button></div>
    <div style="display:block"><b>Scheduled task (optional)</b><p class="hint">Daily tasks already run on their own when the website gets visits. For exact timing, add a cron job in Hostinger hPanel → Advanced → Cron Jobs that runs every hour with this command:</p>
      <input type="text" readonly value="<?= h('curl -s "' . $cronUrl . '" > /dev/null') ?>" onclick="this.select()"></div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast, esc } = SRI;
  const btn = (id, action, okMsg) => $(id)?.addEventListener('click', async e => { const b = e.currentTarget; b.classList.add('is-busy'); const r = await api(action); b.classList.remove('is-busy'); r.ok ? toast(okMsg(r)) : toast(r.error, true); return r; });
  btn('#test-mail', 'test_email', r => `Test email sent to ${r.to} (via ${r.via})`);
  btn('#test-sheet', 'test_sheet', () => 'Google Sheet connected');
  btn('#resync', 'sheet_resync', r => `${r.count} leads sent to the sheet`);
  btn('#run-daily', 'run_daily', () => 'Daily tasks complete');
  $('#test-google').addEventListener('click', async () => { $('#google-out').innerHTML = '<p class="muted">Connecting to Google…</p>'; const r = await api('google_test');
    $('#google-out').innerHTML = r.ok ? Object.entries(r.result).map(([k, v]) => `<p class="note ${v === 'Connected' ? 'note--ok' : 'note--warn'}"><b>${k === 'gsc' ? 'Search Console' : 'Google Analytics'}:</b> ${esc(v)}</p>`).join('') : `<p class="note note--warn">${esc(r.error)}</p>`; });
  $('#sa-rm')?.addEventListener('click', async () => { const r = await api('google_key_remove'); if (r.ok) location.reload(); });
  $('#copy-gs').addEventListener('click', () => { navigator.clipboard.writeText($('#gs-code').textContent).then(() => toast('Code copied')); });
  $('#pw').addEventListener('submit', async e => { e.preventDefault(); const f = new FormData(e.target); const r = await api('password', { current: f.get('current'), new: f.get('new') }); if (r.ok) { toast('Password changed'); e.target.reset(); } else toast(r.error, true); });
  $('#adduser').addEventListener('submit', async e => { e.preventDefault(); const f = new FormData(e.target); const r = await api('user_add', { username: f.get('username'), password: f.get('password') }); if (r.ok) location.reload(); else toast(r.error, true); });
  $$('[data-rmuser]').forEach(b => b.addEventListener('click', async () => { const r = await api('user_remove', { username: b.dataset.rmuser }); if (r.ok) location.reload(); else toast(r.error, true); }));
  $$('[data-reset]').forEach(b => b.addEventListener('click', async () => { const p = prompt(`New password for ${b.dataset.reset} (at least 10 characters, letters and numbers):`); if (!p) return; const r = await api('user_reset', { username: b.dataset.reset, password: p }); r.ok ? toast('Password reset') : toast(r.error, true); }));
});
</script>
<?php admin_foot();
