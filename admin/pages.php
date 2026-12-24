<?php
/** Pages & content: pick a page to edit visually, see its SEO score and edit history. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/seo.php';
require_login();

$rows = [];
foreach (site_pages() as $p) {
    $a = audit_page($p);
    $views = (int)db()->query("SELECT COUNT(*) FROM events WHERE type='pageview' AND day >= date('now','-30 days') AND path = " . db()->quote('/' . page_url($p)))->fetchColumn();
    $backups = count(glob(DATA_DIR . '/backups/' . basename($p, '.html') . '/*.html') ?: []);
    $rows[] = $a + ['views' => $views, 'backups' => $backups, 'modified' => date('d M Y', (int)filemtime(SITE_ROOT . '/' . $p))];
}
$names = ['index.html' => 'Home', '404.html' => 'Page not found (404)', 'thank-you.html' => 'Thank you (after a form)'];
admin_head('Pages & content', 'pages');
?>
<div class="note">Click <b>Edit page</b> to change text and images right on the page. Click any text to type, click an image to replace it, and use the <b>Sections</b> list to move or hide blocks. Every save keeps a backup you can restore.</div>
<div class="card">
  <div class="table-wrap">
  <table class="t t--stack pagelist">
    <thead><tr><th>Page</th><th>Address</th><th class="num">Views (30 days)</th><th>SEO</th><th>Last changed</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $p = $r['page']; $cls = $r['score'] >= 85 ? 'ok' : ($r['score'] >= 65 ? 'warn' : 'err'); ?>
      <tr>
        <td><b><?= h($names[$p] ?? preg_replace('/\s*[|·–-].*$/u', '', $r['title']) ?: $p) ?></b><?php if ($r['noindex']): ?> <span class="pill">Hidden from Google</span><?php endif; ?></td>
        <td data-l="Address"><a href="../<?= h(page_url($p)) ?>" target="_blank" rel="noopener"><code>/<?= h(page_url($p)) ?></code></a></td>
        <td class="num" data-l="Views"><?= number_format($r['views']) ?></td>
        <td data-l="SEO"><a class="pill pill--<?= $cls ?>" href="seo.php?page=<?= h($p) ?>"><?= $r['score'] ?>/100</a></td>
        <td data-l="Last changed"><?= h($r['modified']) ?></td>
        <td><div class="row"><a class="btn btn--primary btn--sm" href="editor.php?page=<?= h($p) ?>">Edit page</a><a class="btn btn--sm" href="seo.php?page=<?= h($p) ?>">SEO</a><?php if ($r['backups']): ?><button class="btn btn--sm" type="button" data-history="<?= h($p) ?>">History (<?= $r['backups'] ?>)</button><?php endif; ?></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<dialog id="hist" aria-labelledby="hist-t">
  <div class="dlg__head"><h2 id="hist-t">Earlier versions</h2><button class="x" type="button" data-close aria-label="Close">×</button></div>
  <div class="dlg__body"><p class="muted">Restoring brings the page back exactly as it was at that time. The current version is backed up first, so you can undo a restore.</p><div class="list" id="hist-list"></div></div>
</dialog>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast, esc } = SRI; const dlg = $('#hist');
  $$('[data-close]', dlg).forEach(b => b.addEventListener('click', () => dlg.close()));
  $$('[data-history]').forEach(b => b.addEventListener('click', async () => {
    const page = b.dataset.history; const r = await api('backups', { page });
    if (!r.ok) return toast(r.error, true);
    $('#hist-t').textContent = 'Earlier versions of ' + page;
    $('#hist-list').innerHTML = r.items.map(i => `<div><span style="flex:1">${esc(i.label)}</span><a class="btn btn--sm" target="_blank" href="api.php?action=backup_view&page=${encodeURIComponent(page)}&file=${encodeURIComponent(i.file)}">View</a><button class="btn btn--sm" data-restore="${esc(i.file)}">Restore</button></div>`).join('');
    $$('[data-restore]', dlg).forEach(x => x.addEventListener('click', async () => {
      if (!confirm('Restore this version? The current page will be replaced (and backed up).')) return;
      const rr = await api('restore', { page, file: x.dataset.restore });
      if (rr.ok) { toast('Version restored'); setTimeout(() => location.reload(), 600); } else toast(rr.error, true);
    }));
    dlg.showModal();
  }));
});
</script>
<?php admin_foot();
