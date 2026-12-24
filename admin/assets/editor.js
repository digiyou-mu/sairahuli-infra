/* Visual editor panel (parent window). Talks to editor-frame.js inside the iframe. */
(() => {
  'use strict';
  const { $, $$, api, toast, esc } = SRI;
  const ed = $('#ed'), frame = $('#frame'), page = ed.dataset.page;
  let hash = ed.dataset.hash;
  let changes = {};        // id -> {text|html|src|alt|href}
  let sections = [];       // [{id,label,hidden}]
  let secDirty = false;
  let cur = null;
  const CMS = () => frame.contentWindow.CMS;

  function count() { return Object.keys(changes).length + (secDirty ? 1 : 0); }
  function refresh() {
    const n = count();
    $('#save').disabled = $('#discard').disabled = n === 0;
    $('#changes').textContent = n ? `${n} unsaved change${n > 1 ? 's' : ''}` : 'No unsaved changes. Click any text or image to edit it.';
  }
  function merge(id, data) { changes[id] = Object.assign(changes[id] || {}, data); refresh(); }

  function show(id) { ['p-empty', 'p-text', 'p-img'].forEach(p => $('#' + p).hidden = p !== id); }

  window.EDITOR = {
    ready() { sections = CMS().sections(); drawSections(); },
    select(info) {
      cur = info;
      if (!info) return show('p-empty');
      if (info.type === 'img') {
        show('p-img');
        $('#i-thumb').src = '../' + (changes[info.id]?.src || info.src).replace(/^\.\.\//, '');
        $('#i-alt').value = changes[info.id]?.alt ?? info.alt ?? '';
        $('#i-src').textContent = changes[info.id]?.src || info.src;
        $('#i-link').hidden = info.href === null; $('#i-href').value = changes[info.id]?.href ?? info.href ?? '';
      } else {
        show('p-text');
        $('#t-title').textContent = ({ h1: 'Main heading (H1)', h2: 'Heading (H2)', h3: 'Sub-heading (H3)', h4: 'Small heading', a: 'Link text', button: 'Button text', li: 'List item', p: 'Paragraph' })[info.tag] || 'Text';
        $('#t-format').hidden = info.type !== 'html';
        $('#t-shared').hidden = info.region !== 'shared';
        $('#t-link').hidden = info.href === null; $('#t-href').value = changes[info.id]?.href ?? info.href ?? '';
      }
    },
    change(id, data) { merge(id, data); },
  };

  $('#t-href').addEventListener('input', e => { if (cur) { merge(cur.id, { href: e.target.value }); CMS().setHref(cur.id, e.target.value); } });
  $('#i-href').addEventListener('input', e => { if (cur) merge(cur.id, { href: e.target.value }); });
  $('#i-alt').addEventListener('input', e => { if (cur) { merge(cur.id, { alt: e.target.value }); CMS().setImage(cur.id, null, e.target.value); } });
  $$('[data-fmt]').forEach(b => b.addEventListener('mousedown', e => { e.preventDefault(); CMS().format(b.dataset.fmt); }));

  // Preview size
  $$('[data-view]').forEach(b => b.addEventListener('click', () => {
    $('#stage').dataset.view = b.dataset.view;
    $$('[data-view]').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
  }));

  // Sections list
  function drawSections() {
    $('#secs').innerHTML = sections.map((s, i) => `<li class="${s.hidden ? 'is-hidden' : ''}" data-id="${s.id}">
      <span title="${esc(s.label)}">${esc(s.label)}</span>
      <button type="button" data-act="go" title="Show on page" aria-label="Show ${esc(s.label)} on the page">👁</button>
      <button type="button" data-act="up" ${i === 0 ? 'disabled' : ''} aria-label="Move up">↑</button>
      <button type="button" data-act="down" ${i === sections.length - 1 ? 'disabled' : ''} aria-label="Move down">↓</button>
      <button type="button" data-act="hide">${s.hidden ? 'Show' : 'Hide'}</button></li>`).join('');
  }
  $('#secs').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    const id = b.closest('li').dataset.id, i = sections.findIndex(s => s.id === id);
    if (b.dataset.act === 'go') return CMS().showSection(id);
    if (b.dataset.act === 'up' && i > 0) { [sections[i - 1], sections[i]] = [sections[i], sections[i - 1]]; CMS().moveSection(id, -1); }
    if (b.dataset.act === 'down' && i < sections.length - 1) { [sections[i + 1], sections[i]] = [sections[i], sections[i + 1]]; CMS().moveSection(id, 1); }
    if (b.dataset.act === 'hide') { sections[i].hidden = !sections[i].hidden; CMS().toggleSection(id, sections[i].hidden); }
    secDirty = true; drawSections(); refresh();
  });

  // Image library
  const lib = $('#lib'); let items = [];
  async function openLib() {
    if (!items.length) { const r = await api('media_list'); if (!r.ok) return toast(r.error, true); items = r.items; }
    drawLib(); lib.showModal(); $('#lib-q').focus();
  }
  function drawLib() {
    const q = $('#lib-q').value.toLowerCase();
    $('#lib-grid').innerHTML = items.filter(i => !q || i.src.toLowerCase().includes(q)).slice(0, 300).map(i =>
      `<div class="media__item"><button class="pick" type="button" data-src="${esc(i.src)}"><img loading="lazy" src="../${esc(i.src)}" alt=""></button><div><b title="${esc(i.name)}">${esc(i.name)}</b><span class="muted">${esc(i.folder)} · ${i.kb} KB</span></div></div>`).join('') || '<p class="empty">No images found.</p>';
  }
  $('#lib-q').addEventListener('input', drawLib);
  $$('[data-close]', lib).forEach(b => b.addEventListener('click', () => lib.close()));
  $('#lib-grid').addEventListener('click', e => { const b = e.target.closest('[data-src]'); if (b) { useImage(b.dataset.src); lib.close(); } });
  $('#i-pick').addEventListener('click', openLib);
  function useImage(src) {
    if (!cur) return;
    merge(cur.id, { src }); CMS().setImage(cur.id, src);
    $('#i-thumb').src = '../' + src; $('#i-src').textContent = src;
  }
  $('#i-up').addEventListener('change', async e => {
    const f = e.target.files[0]; if (!f) return;
    const fd = new FormData(); fd.append('file', f);
    toast('Uploading…');
    const r = await api('media_upload', fd, true);
    e.target.value = '';
    if (!r.ok) return toast(r.error, true);
    items = []; useImage(r.src); toast(`Uploaded (${r.width}×${r.height}, ${r.kb} KB)`);
  });

  // Save / discard
  $('#save').addEventListener('click', async () => {
    const b = $('#save'); b.classList.add('is-busy'); b.textContent = 'Saving…';
    const payload = { page, hash, changes: Object.entries(changes).map(([id, c]) => ({ id, ...c })), shared_all: $('#shared-all').checked };
    if (secDirty) payload.sections = { order: sections.map(s => s.id), hidden: sections.filter(s => s.hidden).map(s => s.id) };
    const r = await api('page_save', payload);
    b.classList.remove('is-busy'); b.textContent = 'Save changes';
    if (!r.ok) { toast(r.error, true); if (r.conflict && confirm(r.error + '\n\nReload now? Your unsaved changes will be lost.')) location.reload(); return; }
    hash = r.hash; changes = {}; secDirty = false; refresh();
    toast('Saved and live' + (r.shared ? ` (header/footer also updated on ${r.shared} other page${r.shared > 1 ? 's' : ''})` : ''));
    frame.src = frame.src.replace(/&t=\d+/, '&t=' + Date.now());
    show('p-empty');
  });
  $('#discard').addEventListener('click', () => {
    if (!confirm('Discard all unsaved changes on this page?')) return;
    changes = {}; secDirty = false; refresh(); frame.contentWindow.location.reload(); show('p-empty');
  });
  window.addEventListener('beforeunload', e => { if (count()) { e.preventDefault(); e.returnValue = ''; } });
  refresh();
})();
