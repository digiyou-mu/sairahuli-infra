<?php
/** Media library: upload, browse, replace an image everywhere, delete unused uploads. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/media.php';
require_login();
$items = media_list();
$folders = array_values(array_unique(array_column($items, 'folder'))); sort($folders);
$total = array_sum(array_column($items, 'kb'));
admin_head('Media library', 'media');
?>
<div class="card">
  <label class="drop" id="drop" for="up">
    <b>Drop images here or click to upload</b><br>
    <span>JPG, PNG, WebP or GIF up to 12 MB. Large photos are resized to 2000 px and compressed automatically.</span>
  </label>
  <input id="up" type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple hidden>
  <p class="hint mt" id="up-status" aria-live="polite"></p>
</div>
<div class="card">
  <div class="card__head">
    <div><h2><?= count($items) ?> images</h2><p><?= number_format($total / 1024, 1) ?> MB in total</p></div>
    <div class="row"><input type="search" id="q" placeholder="Search by name" style="width:200px">
      <select id="folder" style="width:auto"><option value="">All folders</option><?php foreach ($folders as $f): ?><option><?= h($f) ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="media" id="grid">
    <?php foreach ($items as $i): ?>
      <div class="media__item" data-name="<?= h(strtolower($i['src'])) ?>" data-folder="<?= h($i['folder']) ?>">
        <button class="pick" type="button" data-src="<?= h($i['src']) ?>" data-upload="<?= $i['upload'] ? 1 : 0 ?>" aria-label="Details for <?= h($i['name']) ?>"><img loading="lazy" src="../<?= h($i['src']) ?>" alt=""></button>
        <div><b title="<?= h($i['name']) ?>"><?= h($i['name']) ?></b><span class="muted"><?= h($i['folder']) ?> · <?= $i['kb'] ?> KB<?= $i['kb'] > 450 ? ' <span class="pill pill--warn">large</span>' : '' ?></span></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<dialog id="dlg" aria-labelledby="d-title">
  <div class="dlg__head"><h2 id="d-title">Image</h2><button class="x" type="button" data-close aria-label="Close">×</button></div>
  <div class="dlg__body">
    <img id="d-img" alt="" style="max-height:340px;object-fit:contain;background:var(--soft);border-radius:10px;width:100%">
    <div class="field"><label for="d-path">Image address</label><input id="d-path" type="text" readonly onclick="this.select()"></div>
    <p id="d-used" class="hint"></p>
    <div class="note"><b>Replace everywhere:</b> upload or choose another image and it will be used on every page instead of this one.
      <div class="row mt"><label class="btn btn--sm" for="d-up">Upload replacement</label><input id="d-up" type="file" accept="image/*" hidden></div></div>
  </div>
  <div class="dlg__foot"><button class="btn btn--danger" type="button" id="d-del" hidden data-confirm="Delete this uploaded image? This cannot be undone.">Delete</button><span class="spacer"></span><a class="btn" id="d-open" target="_blank" rel="noopener">Open full size</a><button class="btn" type="button" data-close>Close</button></div>
</dialog>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const { $, $$, api, toast } = SRI;
  const filter = () => { const q = $('#q').value.toLowerCase(), f = $('#folder').value;
    $$('#grid .media__item').forEach(i => i.hidden = (q && !i.dataset.name.includes(q)) || (f && i.dataset.folder !== f)); };
  $('#q').addEventListener('input', filter); $('#folder').addEventListener('change', filter);

  async function upload(files) {
    let done = 0;
    for (const f of files) {
      $('#up-status').textContent = `Uploading ${f.name}…`;
      const fd = new FormData(); fd.append('file', f);
      const r = await api('media_upload', fd, true);
      if (!r.ok) { toast(`${f.name}: ${r.error}`, true); continue; }
      done++;
    }
    $('#up-status').textContent = done ? `${done} image${done > 1 ? 's' : ''} uploaded.` : '';
    if (done) setTimeout(() => location.reload(), 700);
  }
  $('#up').addEventListener('change', e => upload(e.target.files));
  const drop = $('#drop');
  ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('is-over'); }));
  ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('is-over'); }));
  drop.addEventListener('drop', e => upload(e.dataTransfer.files));

  const dlg = $('#dlg'); let cur = null;
  $$('[data-close]', dlg).forEach(b => b.addEventListener('click', () => dlg.close()));
  $('#grid').addEventListener('click', async e => {
    const b = e.target.closest('[data-src]'); if (!b) return;
    cur = b.dataset.src;
    $('#d-title').textContent = cur.split('/').pop(); $('#d-img').src = '../' + cur; $('#d-path').value = cur; $('#d-open').href = '../' + cur;
    $('#d-del').hidden = b.dataset.upload !== '1'; $('#d-used').textContent = 'Checking where it is used…';
    dlg.showModal();
    const r = await api('media_usage', { src: cur });
    $('#d-used').textContent = r.ok ? (r.pages.length ? 'Used on: ' + r.pages.join(', ') : 'Not used on any page.') : '';
  });
  $('#d-up').addEventListener('change', async e => {
    const f = e.target.files[0]; if (!f) return;
    const fd = new FormData(); fd.append('file', f);
    const up = await api('media_upload', fd, true); if (!up.ok) return toast(up.error, true);
    const r = await api('media_replace', { from: cur, to: up.src });
    if (r.ok) { toast(`Replaced on ${r.pages} page${r.pages === 1 ? '' : 's'}`); setTimeout(() => location.reload(), 800); } else toast(r.error, true);
  });
  $('#d-del').addEventListener('click', async () => {
    const r = await api('media_delete', { src: cur });
    if (r.ok) { toast('Deleted'); setTimeout(() => location.reload(), 500); } else toast(r.error, true);
  });
});
</script>
<?php admin_foot();
