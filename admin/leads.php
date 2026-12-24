<?php
/** Leads: every enquiry, with search, filters, status, notes and Excel/CSV download. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/leads.php';
require_login();

/** Build the WHERE clause from the filters (shared with the export). */
function lead_filter(): array {
    $w = ['1=1']; $a = [];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') { $w[] = '(name LIKE ? OR phone LIKE ? OR email LIKE ? OR message LIKE ? OR notes LIKE ? OR location LIKE ? OR utm_campaign LIKE ?)'; array_push($a, ...array_fill(0, 7, "%$q%")); }
    if (in_array($_GET['status'] ?? '', LEAD_STATUSES, true)) { $w[] = 'status = ?'; $a[] = $_GET['status']; }
    if (($_GET['project'] ?? '') !== '') { $w[] = 'project = ?'; $a[] = (string)$_GET['project']; }
    if (in_array($_GET['src'] ?? '', LEAD_SOURCES, true)) { $w[] = "COALESCE(NULLIF(lead_source,''),'Direct Website') = ?"; $a[] = $_GET['src']; }
    if (in_array($_GET['ctype'] ?? '', CONSTRUCTION_TYPES, true)) { $w[] = 'ctype = ?'; $a[] = $_GET['ctype']; }
    if (preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['from'] ?? '')) { $w[] = 'substr(created_at,1,10) >= ?'; $a[] = $_GET['from']; }
    if (preg_match('/^\d{4}-\d\d-\d\d$/', $_GET['to'] ?? '')) { $w[] = 'substr(created_at,1,10) <= ?'; $a[] = $_GET['to']; }
    return [implode(' AND ', $w), $a];
}

[$where, $args] = lead_filter();

// Downloads
if (in_array($_GET['export'] ?? '', ['xlsx', 'csv'], true)) {
    $name = 'sri-leads-' . date('Y-m-d');
    audit('export leads', $_GET['export']);
    if ($_GET['export'] === 'xlsx') {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"$name.xlsx\"");
        echo leads_xlsx($where, $args);
    } else {
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"$name.csv\"");
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, LEAD_COLUMNS, ',', '"', '');
        foreach (lead_rows($where, $args) as $r) fputcsv($out, array_map(fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v, $r), ',', '"', '');
    }
    exit;
}

$per = 25;
$page = max(1, (int)($_GET['p'] ?? 1));
$st = db()->prepare("SELECT COUNT(*) FROM leads WHERE $where"); $st->execute($args); $total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per)); $page = min($page, $pages);
$st = db()->prepare("SELECT * FROM leads WHERE $where ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per)); $st->execute($args);
$leads = $st->fetchAll();
$projects = db()->query('SELECT DISTINCT project FROM leads ORDER BY project')->fetchAll(PDO::FETCH_COLUMN);
$counts = db()->query('SELECT status, COUNT(*) FROM leads GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$qs = fn(array $over) => '?' . http_build_query(array_merge(array_diff_key($_GET, ['p' => 1, 'export' => 1]), $over));

admin_head('Leads', 'leads');
?>
<div class="kpis">
  <div class="kpi"><small>All leads</small><b><?= array_sum($counts) ?></b></div>
  <div class="kpi"><small>New (not contacted)</small><b><?= (int)($counts['New'] ?? 0) ?></b></div>
  <div class="kpi"><small>Site visits booked</small><b><?= (int)($counts['Site visit booked'] ?? 0) + (int)($counts['Visited'] ?? 0) ?></b></div>
  <div class="kpi"><small>Booked</small><b><?= (int)($counts['Booked'] ?? 0) ?></b></div>
</div>

<div class="card">
  <form class="form-row" method="get" role="search" style="align-items:end">
    <div class="field"><label for="q">Search</label><input id="q" type="search" name="q" value="<?= h($_GET['q'] ?? '') ?>" placeholder="Name, mobile, email, notes"></div>
    <div class="field"><label for="st">Status</label><select id="st" name="status"><option value="">All</option>
      <?php foreach (LEAD_STATUSES as $s): ?><option<?= ($_GET['status'] ?? '') === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="pr">Interested in</label><select id="pr" name="project"><option value="">All</option>
      <?php foreach ($projects as $p): ?><option<?= ($_GET['project'] ?? '') === $p ? ' selected' : '' ?>><?= h($p) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="sc">Lead source</label><select id="sc" name="src"><option value="">All</option>
      <?php foreach (LEAD_SOURCES as $s): ?><option<?= ($_GET['src'] ?? '') === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="ct">Construction type</label><select id="ct" name="ctype"><option value="">All</option>
      <?php foreach (CONSTRUCTION_TYPES as $s): ?><option<?= ($_GET['ctype'] ?? '') === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="fr">From</label><input id="fr" type="date" name="from" value="<?= h($_GET['from'] ?? '') ?>"></div>
    <div class="field"><label for="to">To</label><input id="to" type="date" name="to" value="<?= h($_GET['to'] ?? '') ?>"></div>
    <div class="row"><button class="btn btn--primary" type="submit">Filter</button><a class="btn" href="leads.php">Clear</a></div>
  </form>
</div>

<div class="card">
  <div class="card__head">
    <div><h2><?= $total ?> lead<?= $total === 1 ? '' : 's' ?></h2><p>Change the status as you follow up. Everything is saved automatically.</p></div>
    <div class="row">
      <a class="btn" href="<?= h($qs(['export' => 'xlsx'])) ?>"><?= icon('M12 3v12m0 0-4-4m4 4 4-4M4 21h16') ?>Download Excel</a>
      <a class="btn btn--sm" href="<?= h($qs(['export' => 'csv'])) ?>">CSV</a>
    </div>
  </div>
  <?php if (!$leads): ?><p class="empty"><?= $total === 0 && $where === '1=1' ? 'No enquiries yet. Every form submitted on the website appears here instantly.' : 'No leads match these filters.' ?></p><?php else: ?>
  <div class="table-wrap">
  <table class="t t--stack">
    <thead><tr><th>Received</th><th>Name</th><th>Mobile</th><th>Interested in</th><th>Source</th><th>Message</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($leads as $l): ?>
      <tr data-id="<?= (int)$l['id'] ?>">
        <td data-l="Received"><?= h(date('d M Y', strtotime($l['created_at']))) ?><br><small class="muted"><?= h(date('h:i A', strtotime($l['created_at']))) ?></small></td>
        <td><b><?= h($l['name']) ?></b><?php if ($l['email']): ?><br><a href="mailto:<?= h($l['email']) ?>"><small><?= h($l['email']) ?></small></a><?php endif; ?></td>
        <td data-l="Mobile"><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $l['phone'])) ?>"><?= h($l['phone']) ?></a><br><a href="https://wa.me/<?= h(preg_replace('/\D/', '', strlen(preg_replace('/\D/', '', $l['phone'])) === 10 ? '91' . $l['phone'] : $l['phone'])) ?>" target="_blank" rel="noopener"><small>WhatsApp</small></a></td>
        <td data-l="Interested in"><?= h($l['project']) ?><?php if ($l['ctype']): ?><br><small class="muted"><?= h($l['ctype']) ?><?= $l['location'] ? ' · ' . h($l['location']) : '' ?></small><?php endif; ?></td>
        <td data-l="Source"><span class="pill pill--<?= h(strtolower(strtok($l['lead_source'] ?: 'Direct', ' '))) ?>"><?= h($l['lead_source'] ?: 'Direct Website') ?></span><?php if ($l['utm_campaign']): ?><br><small class="muted"><?= h(mb_strimwidth($l['utm_campaign'], 0, 32, '…')) ?></small><?php endif; ?></td>
        <td data-l="Message" style="max-width:280px"><?= nl2br(h(mb_strimwidth((string)$l['message'], 0, 140, '…'))) ?: '<span class="muted">-</span>' ?>
          <?php if ($l['notes']): ?><br><small class="muted">Note: <?= h(mb_strimwidth($l['notes'], 0, 80, '…')) ?></small><?php endif; ?></td>
        <td><select class="status-sel" data-status aria-label="Status for <?= h($l['name']) ?>" data-v="<?= h($l['status']) ?>">
          <?php foreach (LEAD_STATUSES as $s): ?><option<?= $l['status'] === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select>
          <?php if ((int)$l['email_sent'] === -1): ?><br><small class="pill pill--warn" title="The email alert failed. The lead is safe here.">Email not sent</small><?php endif; ?></td>
        <td><button class="btn btn--sm" type="button" data-open='<?= h(json_encode(['id' => (int)$l['id'], 'name' => $l['name'], 'phone' => $l['phone'], 'email' => $l['email'], 'project' => $l['project'], 'message' => $l['message'], 'notes' => $l['notes'], 'page' => $l['page'], 'ctype' => $l['ctype'], 'location' => $l['location'], 'lead_source' => $l['lead_source'] ?: 'Direct Website', 'source' => trim($l['utm_source'] . ($l['utm_medium'] ? ' / ' . $l['utm_medium'] : '')) ?: ($l['referrer'] ?: '-'), 'campaign' => $l['utm_campaign'], 'term' => trim($l['utm_term'] . ($l['utm_content'] ? ' / ' . $l['utm_content'] : '')), 'click' => $l['click_id'] ? strtok($l['click_id'], ':') . ' (ad click ID saved)' : '', 'landing' => $l['landing_page'], 'date' => date('d M Y, h:i A', strtotime($l['created_at']))])) ?>'>Details</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="row mt row--end"><?php if ($page > 1): ?><a class="btn btn--sm" href="<?= h($qs(['p' => $page - 1])) ?>">← Newer</a><?php endif; ?>
    <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn btn--sm" href="<?= h($qs(['p' => $page + 1])) ?>">Older →</a><?php endif; ?></div>
  <?php endif; endif; ?>
</div>

<dialog id="lead-dlg" aria-labelledby="ld-title">
  <div class="dlg__head"><h2 id="ld-title">Lead</h2><button class="x" type="button" data-close aria-label="Close">×</button></div>
  <div class="dlg__body">
    <div class="list" id="ld-info"></div>
    <div class="field"><label for="ld-notes">Follow-up notes</label><textarea id="ld-notes" placeholder="e.g. Called on 12 Jan, wants a site visit on Sunday"></textarea></div>
  </div>
  <div class="dlg__foot"><button class="btn btn--danger" type="button" id="ld-del" data-confirm="Delete this lead permanently? This cannot be undone.">Delete lead</button><span class="spacer"></span><button class="btn" type="button" data-close>Cancel</button><button class="btn btn--primary" type="button" id="ld-save">Save notes</button></div>
</dialog>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast, esc } = SRI;
  $$('[data-status]').forEach(sel => sel.addEventListener('change', async () => {
    const id = sel.closest('tr').dataset.id;
    const r = await api('lead_update', { id, status: sel.value });
    if (r.ok) { sel.dataset.v = sel.value; toast('Status saved'); } else toast(r.error, true);
  }));
  const dlg = $('#lead-dlg'); let cur = null;
  $$('[data-open]').forEach(b => b.addEventListener('click', () => {
    cur = JSON.parse(b.dataset.open);
    $('#ld-title').textContent = cur.name;
    const rows = [['Received', cur.date], ['Mobile', cur.phone], ['Email', cur.email || '-'], ['Interested in', cur.project], ...(cur.ctype ? [['Construction type', cur.ctype], ['Project location', cur.location || '-']] : []), ['Message', cur.message || '-'], ['Lead source', cur.lead_source], ['Campaign', cur.campaign || '-'], ['Keyword / ad', cur.term || '-'], ['Source / medium', cur.source], ...(cur.click ? [['Ad click', cur.click]] : []), ['Landing page', cur.landing || '-'], ['Sent from page', cur.page || '-']];
    $('#ld-info').innerHTML = rows.map(([k, v]) => `<div><span class="muted" style="width:130px;flex:none">${k}</span><span style="white-space:pre-wrap">${esc(v)}</span></div>`).join('');
    $('#ld-notes').value = cur.notes || '';
    dlg.showModal();
  }));
  $$('[data-close]', dlg).forEach(b => b.addEventListener('click', () => dlg.close()));
  $('#ld-save').addEventListener('click', async () => {
    const r = await api('lead_update', { id: cur.id, notes: $('#ld-notes').value });
    if (r.ok) { toast('Notes saved'); setTimeout(() => location.reload(), 500); } else toast(r.error, true);
  });
  $('#ld-del').addEventListener('click', async () => {
    const r = await api('lead_delete', { id: cur.id });
    if (r.ok) { toast('Lead deleted'); setTimeout(() => location.reload(), 500); } else toast(r.error, true);
  });
});
</script>
<?php admin_foot();
