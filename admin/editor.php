<?php
/** Visual page editor. */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
require dirname(__DIR__) . '/inc/html.php';
require_login();
$page = (string)($_GET['page'] ?? 'index.html');
if (!valid_page($page)) { header('Location: pages.php'); exit; }
admin_head('Editing ' . $page, 'pages', 'is-editor');
?>
<div class="ed" id="ed" data-page="<?= h($page) ?>" data-hash="<?= h(page_hash($page)) ?>">
  <div class="ed__stage" id="stage" data-view="desktop">
    <iframe class="ed__frame" id="frame" title="Page preview for editing" src="frame.php?page=<?= h(rawurlencode($page)) ?>&amp;t=<?= time() ?>"></iframe>
  </div>
  <aside class="ed__panel" aria-label="Editor tools">
    <section>
      <div class="row">
        <div class="view-switch" role="group" aria-label="Preview size">
          <button type="button" data-view="desktop" aria-pressed="true">Desktop</button><button type="button" data-view="tablet" aria-pressed="false">Tablet</button><button type="button" data-view="mobile" aria-pressed="false">Mobile</button>
        </div>
        <a class="btn btn--sm" href="../<?= h(page_url($page)) ?>" target="_blank" rel="noopener">Open live</a>
      </div>
      <div class="row"><button class="btn btn--primary" id="save" type="button" disabled>Save changes</button><button class="btn" id="discard" type="button" disabled>Discard</button></div>
      <p class="ed__changes" id="changes" aria-live="polite">Click any text or image on the page to edit it.</p>
    </section>

    <section id="p-empty">
      <h2>How to edit</h2>
      <ul class="hint" style="margin:0;padding-left:18px;display:grid;gap:6px">
        <li><b>Text:</b> click it and type. Press Enter when done. Shift+Enter adds a line break.</li>
        <li><b>Bold or italic:</b> select words and use the buttons that appear here.</li>
        <li><b>Images:</b> click an image, then choose or upload a new one.</li>
        <li><b>Sections:</b> move or hide whole blocks below.</li>
        <li>Nothing goes live until you press <b>Save changes</b>.</li>
      </ul>
    </section>

    <section id="p-text" hidden>
      <h2 id="t-title">Text</h2>
      <p class="hint">Type directly on the page. <span id="t-shared" hidden><b>This is in the header or footer</b>, so it appears on every page.</span></p>
      <div class="row" id="t-format"><button class="btn btn--sm" type="button" data-fmt="bold"><b>B</b> Bold</button><button class="btn btn--sm" type="button" data-fmt="italic"><i>I</i> Italic</button><button class="btn btn--sm" type="button" data-fmt="removeFormat">Clear style</button></div>
      <div class="field" id="t-link" hidden><label for="t-href">Link goes to</label><input id="t-href" type="text" placeholder="contact.html, tel:+91…, https://…"><small>Use a page name like <code>projects.html</code>, <code>tel:</code> for phone numbers or a full https:// address.</small></div>
    </section>

    <section id="p-img" hidden>
      <h2>Image</h2>
      <img class="ed__thumb" id="i-thumb" alt="">
      <div class="row"><button class="btn btn--primary btn--sm" type="button" id="i-pick">Choose from library</button><label class="btn btn--sm" for="i-up">Upload new</label><input id="i-up" type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden></div>
      <div class="field"><label for="i-alt">Description (alt text)</label><textarea id="i-alt" rows="2" placeholder="e.g. Entrance arch at Orchids Emerald, Tirupati"></textarea><small>Helps Google and visitors using screen readers. Describe what the photo shows.</small></div>
      <div class="field" id="i-link" hidden><label for="i-href">Image links to</label><input id="i-href" type="text"></div>
      <p class="hint" id="i-src"></p>
    </section>

    <section>
      <div class="row"><h2 style="flex:1">Sections</h2><span class="hint">top to bottom</span></div>
      <div class="seclist"><ul id="secs"></ul></div>
      <p class="hint">Hidden sections stay in the page and can be shown again any time.</p>
    </section>
    <section>
      <label class="check"><input type="checkbox" id="shared-all" checked><span>When I change the header or footer, update it on every page</span></label>
    </section>
  </aside>
</div>

<dialog id="lib" aria-labelledby="lib-t">
  <div class="dlg__head"><h2 id="lib-t">Choose an image</h2><input type="search" id="lib-q" placeholder="Search" style="max-width:220px"><button class="x" type="button" data-close aria-label="Close">×</button></div>
  <div class="dlg__body"><div class="media" id="lib-grid"></div></div>
</dialog>
<?php admin_foot(['editor.js']);
