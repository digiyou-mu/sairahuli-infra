<?php
/** SEO: site audit and recommendations, per-page meta/headings/alt text, addresses, indexing and redirects. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/seo.php';
require_login();

$page = (string)($_GET['page'] ?? '');
$icons = ['error' => '<span class="pill pill--err">Fix</span>', 'warn' => '<span class="pill pill--warn">Improve</span>', 'info' => '<span class="pill pill--info">Tip</span>'];
$scoreCls = fn(int $s) => $s >= 85 ? 'ok' : ($s >= 65 ? 'warn' : 'err');

if ($page !== '' && valid_page($page)):
    $d = page_seo($page);
    $a = audit_page($page);
    admin_head('SEO · ' . $page, 'seo');
?>
<p><a href="seo.php">← All pages</a></p>
<div class="grid grid-2">
  <div class="card">
    <div class="card__head"><h2>Search result</h2><a class="btn btn--sm" href="editor.php?page=<?= h($page) ?>">Edit page content</a></div>
    <form class="form" id="meta">
      <div class="field"><label for="m-title">Meta title</label><input id="m-title" name="title" type="text" value="<?= h($d['title']) ?>" data-count="30-60" maxlength="120" required></div>
      <div class="field"><label for="m-desc">Meta description</label><textarea id="m-desc" name="description" rows="3" data-count="120-160" maxlength="320"><?= h($d['description']) ?></textarea></div>
      <div class="field"><label for="m-og">Share image (WhatsApp, Facebook)</label><input id="m-og" name="og_image" type="text" value="<?= h(preg_replace('#^https?://[^/]+/#', '', $d['og_image'])) ?>" placeholder="assets/img/…"><small>Copy an image address from the Media library. Best size 1200×630.</small></div>
      <label class="check"><input type="checkbox" name="noindex" <?= $d['noindex'] ? 'checked' : '' ?>><span>Hide this page from Google (noindex)</span></label>
      <div class="row"><button class="btn btn--primary" type="submit">Save</button></div>
    </form>
  </div>
  <div class="card">
    <div class="card__head"><h2>Google preview</h2></div>
    <div style="font-family:Arial,sans-serif;max-width:600px">
      <div style="font-size:13px;color:#4d5156"><?= h(preg_replace('#^https?://#', '', rtrim($d['url'], '/'))) ?></div>
      <div id="pv-t" style="font-size:20px;color:#1a0dab;line-height:1.3;margin:4px 0"></div>
      <div id="pv-d" style="font-size:14px;color:#4d5156;line-height:1.55"></div>
    </div>
    <div class="card__head mt"><h2>Score <?= $a['score'] ?>/100</h2></div>
    <?php if (!$a['issues']): ?><p class="note note--ok">No problems found on this page.</p><?php endif; ?>
    <?php foreach ($a['issues'] as $i): ?><div class="issue"><?= $icons[$i['level']] ?><span><?= h($i['msg']) ?></span><small><?= h($i['fix']) ?></small></div><?php endforeach; ?>
  </div>
</div>

<div class="card">
  <div class="card__head"><div><h2>Headings (H1, H2, H3)</h2><p>Google reads these to understand the page. Keep one H1 that names the page.</p></div></div>
  <div class="form" id="heads">
    <?php foreach ($d['headings'] as $hd): ?>
      <div class="row" style="align-items:center;flex-wrap:nowrap"><span class="pill <?= $hd['tag'] === 'h1' ? 'pill--info' : '' ?>" style="width:46px;justify-content:center"><?= strtoupper($hd['tag']) ?></span>
        <input type="text" data-id="<?= h($hd['id']) ?>" data-type="<?= h($hd['type']) ?>" data-orig="<?= h($hd['text']) ?>" value="<?= h($hd['text']) ?>" <?= ($hd['html'] !== null && str_contains($hd['html'], '<')) ? 'data-rich="1" title="This heading has styled words. Edit it in the page editor to keep the style."' : '' ?>></div>
    <?php endforeach; ?>
    <?php if (!$d['headings']): ?><p class="muted">No editable headings found.</p><?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card__head"><div><h2>Image descriptions (alt text)</h2><p>Describe each photo in a few words. Leave decorative images empty.</p></div><button class="btn btn--primary" type="button" id="save-units">Save headings &amp; image text</button></div>
  <div class="media" id="alts">
    <?php foreach ($d['images'] as $im): ?>
      <div class="media__item"><img loading="lazy" src="../<?= h($im['src']) ?>" alt="">
        <div><textarea rows="2" data-id="<?= h($im['id']) ?>" data-orig="<?= h($im['alt']) ?>" aria-label="Alt text" placeholder="<?= $im['decorative'] ? 'Decorative (can stay empty)' : 'Describe this image' ?>" style="min-height:58px;font-size:13px"><?= h($im['alt']) ?></textarea></div></div>
    <?php endforeach; ?>
  </div>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card__head"><div><h2>Page address</h2><p>Changing it updates every link on the website and adds a permanent (301) redirect so Google rankings carry over.</p></div></div>
    <?php if (in_array($page, array_merge(['index.html'], SYSTEM_PAGES), true)): ?><p class="muted">This page's address cannot be changed.</p><?php else: ?>
    <form class="row" id="rename"><span class="muted"><?= h(preg_replace('#^https?://#', '', site_url())) ?></span><input name="slug" type="text" value="<?= h(basename($page, '.html')) ?>" style="width:auto;flex:1;min-width:160px"><span class="muted">.html</span><button class="btn" type="submit" data-confirm="Change this page's address? Old links will redirect automatically.">Change address</button></form>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card__head"><div><h2>Google index status</h2><p>Checks live with Google Search Console (free).</p></div><button class="btn" type="button" id="inspect">Check now</button></div>
    <div id="inspect-out" class="list"><p class="muted">Not checked yet.</p></div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast, esc } = SRI; const page = <?= json_encode($page) ?>; let hash = <?= json_encode($d['hash']) ?>;
  const pv = () => { $('#pv-t').textContent = $('#m-title').value.slice(0, 62) + ($('#m-title').value.length > 62 ? '…' : '');
    $('#pv-d').textContent = $('#m-desc').value.slice(0, 158) + ($('#m-desc').value.length > 158 ? '…' : ''); };
  pv(); $('#m-title').addEventListener('input', pv); $('#m-desc').addEventListener('input', pv);
  $('#meta').addEventListener('submit', async e => {
    e.preventDefault(); const f = new FormData(e.target);
    const r = await api('seo_save', { page, title: f.get('title'), description: f.get('description'), og_image: f.get('og_image'), noindex: f.get('noindex') ? 1 : 0 });
    if (r.ok) { hash = r.hash; toast('Saved. Sitemap updated.'); } else toast(r.error, true);
  });
  $('#save-units').addEventListener('click', async () => {
    const units = [];
    $$('#heads input').forEach(i => { if (i.value.trim() !== i.dataset.orig) { if (i.dataset.rich) return toast('Styled headings must be edited in the page editor.', true); units.push({ id: i.dataset.id, type: i.dataset.type, text: i.value.trim() }); } });
    $$('#alts textarea').forEach(t => { if (t.value.trim() !== t.dataset.orig) units.push({ id: t.dataset.id, alt: t.value.trim() }); });
    if (!units.length) return toast('Nothing has changed.');
    const r = await api('seo_save_units', { page, hash, units });
    if (r.ok) { toast(`Saved ${units.length} change${units.length > 1 ? 's' : ''}`); setTimeout(() => location.reload(), 600); } else toast(r.error, true);
  });
  $('#rename')?.addEventListener('submit', async e => {
    e.preventDefault();
    const r = await api('rename_page', { page, slug: new FormData(e.target).get('slug') });
    if (r.ok) { toast('Address changed'); setTimeout(() => location.href = 'seo.php?page=' + encodeURIComponent(r.page), 700); } else toast(r.error, true);
  });
  $('#inspect').addEventListener('click', async () => {
    $('#inspect-out').innerHTML = '<p class="muted">Asking Google…</p>';
    const r = await api('gsc_inspect', { page });
    if (!r.ok) return $('#inspect-out').innerHTML = `<p class="note note--warn">${esc(r.error)}</p>`;
    const good = r.verdict === 'PASS';
    $('#inspect-out').innerHTML = `<div><span style="flex:1">Status</span><span class="pill pill--${good ? 'ok' : 'warn'}">${good ? 'Indexed on Google' : esc(r.coverage || r.verdict)}</span></div>
      <div><span style="flex:1">Last crawled</span><b>${r.last_crawl ? new Date(r.last_crawl).toLocaleString() : 'Never'}</b></div>
      <div><span style="flex:1">Google's chosen address</span><code>${esc(r.canonical || '-')}</code></div>`;
  });
});
</script>
<?php admin_foot(); exit; endif;

/* ---------- overview ---------- */
$audits = array_map('audit_page', site_pages());
$avg = (int)round(array_sum(array_column($audits, 'score')) / max(1, count($audits)));
$all = [];
foreach ($audits as $a) foreach ($a['issues'] as $i) $all[] = $i + ['page' => $a['page']];
usort($all, fn($x, $y) => ['error' => 0, 'warn' => 1, 'info' => 2][$x['level']] <=> ['error' => 0, 'warn' => 1, 'info' => 2][$y['level']]);
$checks = site_seo_checks();
$redirects = get_redirects();
$gsc = null;
if (is_file(DATA_DIR . '/google-service-account.json')) { require_once dirname(__DIR__) . '/inc/google.php'; $gsc = gsc_report(28); }
admin_head('SEO', 'seo');
?>
<div class="kpis">
  <div class="kpi"><small>Average SEO score</small><b><?= $avg ?>/100</b><span><?= count($audits) ?> pages checked</span></div>
  <div class="kpi"><small>Problems to fix</small><b><?= count(array_filter($all, fn($i) => $i['level'] === 'error')) ?></b><span>highest priority</span></div>
  <div class="kpi"><small>Improvements</small><b><?= count(array_filter($all, fn($i) => $i['level'] === 'warn')) ?></b><span>recommended</span></div>
  <?php if ($gsc && empty($gsc['error'])): $c = array_sum(array_map(fn($r) => $r['clicks'], $gsc['by_date'])); $im = array_sum(array_map(fn($r) => $r['impressions'], $gsc['by_date'])); ?>
  <div class="kpi"><small>Google clicks (28 days)</small><b><?= number_format($c) ?></b><span><?= number_format($im) ?> times shown in search</span></div>
  <?php endif; ?>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card__head"><h2>Pages</h2><button class="btn btn--sm" type="button" id="sitemap">Rebuild sitemap</button></div>
    <div class="list">
      <?php foreach ($audits as $a): ?>
        <div><div class="score score--<?= $scoreCls($a['score']) ?>" style="width:46px;height:46px;font-size:15px;border-width:4px"><?= $a['score'] ?></div>
          <div style="flex:1;min-width:0"><b><?= h($a['page']) ?></b><?= $a['noindex'] ? ' <span class="pill">noindex</span>' : '' ?><br><small class="muted"><?= h(mb_strimwidth($a['title'], 0, 70, '…')) ?></small></div>
          <a class="btn btn--sm" href="?page=<?= h($a['page']) ?>">Edit SEO</a></div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card">
    <div class="card__head"><h2>Recommendations</h2></div>
    <?php foreach ($checks as $c): ?><div class="issue"><?= $c['ok'] ? '<span class="pill pill--ok">OK</span>' : '<span class="pill pill--warn">Check</span>' ?><span><?= h($c['label']) ?></span><?php if (!$c['ok']): ?><small><?= h($c['fix']) ?></small><?php endif; ?></div><?php endforeach; ?>
    <?php foreach (array_slice($all, 0, 25) as $i): ?><div class="issue"><?= $icons[$i['level']] ?><span><a href="?page=<?= h($i['page']) ?>"><?= h($i['page']) ?></a>: <?= h($i['msg']) ?></span><small><?= h($i['fix']) ?></small></div><?php endforeach; ?>
    <?php if (count($all) > 25): ?><p class="hint mt">…and <?= count($all) - 25 ?> smaller tips on the individual pages.</p><?php endif; ?>
  </div>
</div>

<?php if ($gsc && empty($gsc['error'])): ?>
<div class="grid grid-2">
  <div class="card"><div class="card__head"><div><h2>Top Google searches</h2><p><?= h($gsc['start']) ?> to <?= h($gsc['end']) ?> · from Search Console</p></div></div>
    <div class="table-wrap"><table class="t"><thead><tr><th>Search term</th><th class="num">Clicks</th><th class="num">Shown</th><th class="num">Position</th></tr></thead><tbody>
    <?php foreach (array_slice($gsc['queries'], 0, 15) as $r): ?><tr><td><?= h($r['keys'][0]) ?></td><td class="num"><?= (int)$r['clicks'] ?></td><td class="num"><?= (int)$r['impressions'] ?></td><td class="num"><?= round($r['position'], 1) ?></td></tr><?php endforeach; ?>
    <?php if (!$gsc['queries']): ?><tr><td colspan="4" class="muted">No search data yet. New sites take a few weeks.</td></tr><?php endif; ?></tbody></table></div></div>
  <div class="card"><div class="card__head"><h2>Top pages on Google</h2></div>
    <div class="table-wrap"><table class="t"><thead><tr><th>Page</th><th class="num">Clicks</th><th class="num">Shown</th><th class="num">CTR</th></tr></thead><tbody>
    <?php foreach (array_slice($gsc['pages'], 0, 15) as $r): ?><tr><td><?= h(preg_replace('#^https?://[^/]+#', '', $r['keys'][0]) ?: '/') ?></td><td class="num"><?= (int)$r['clicks'] ?></td><td class="num"><?= (int)$r['impressions'] ?></td><td class="num"><?= round($r['ctr'] * 100, 1) ?>%</td></tr><?php endforeach; ?></tbody></table></div></div>
</div>
<?php elseif ($gsc): ?><div class="note note--warn">Search Console: <?= h($gsc['error']) ?> <a href="settings.php#google">Check Google settings</a></div>
<?php else: ?><div class="note">Connect Google Search Console (free) under <a href="settings.php#google">Settings → Google</a> to see your Google searches, clicks and indexing status here.</div><?php endif; ?>

<div class="card">
  <div class="card__head"><div><h2>Redirects</h2><p>Send an old or mistyped address to a live page (permanent 301). Page address changes add these automatically.</p></div></div>
  <form class="form-row" id="redir" style="align-items:end">
    <div class="field"><label for="r-from">Old address</label><input id="r-from" name="from" type="text" placeholder="/old-page.html" required></div>
    <div class="field"><label for="r-to">Send visitors to</label><input id="r-to" name="to" type="text" placeholder="/projects.html" required></div>
    <div><button class="btn btn--primary" type="submit">Add redirect</button></div>
  </form>
  <div class="list mt">
    <?php foreach ($redirects as $r): ?><div><code><?= h($r['from']) ?></code><span>→</span><code><?= h($r['to']) ?></code><span class="spacer"></span><button class="btn btn--sm btn--danger" type="button" data-rm="<?= h($r['from']) ?>" data-confirm="Remove this redirect?">Remove</button></div><?php endforeach; ?>
    <?php if (!$redirects): ?><p class="muted">No redirects added from the dashboard yet. (Redirects set up by your developer stay in place.)</p><?php endif; ?>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast } = SRI;
  $('#sitemap').addEventListener('click', async () => { const r = await api('sitemap'); r.ok ? toast(`Sitemap rebuilt with ${r.count} pages`) : toast(r.error, true); });
  $('#redir').addEventListener('submit', async e => { e.preventDefault(); const f = new FormData(e.target);
    const r = await api('redirect_add', { from: f.get('from'), to: f.get('to') }); if (r.ok) { toast('Redirect added'); setTimeout(() => location.reload(), 500); } else toast(r.error, true); });
  $$('[data-rm]').forEach(b => b.addEventListener('click', async () => { const r = await api('redirect_remove', { from: b.dataset.rm }); if (r.ok) location.reload(); else toast(r.error, true); }));
});
</script>
<?php admin_foot();
