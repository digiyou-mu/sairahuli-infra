/* Runs inside the editor frame: click to select, type to edit, report changes to the editor. */
(() => {
  'use strict';
  const ED = window.parent && window.parent.EDITOR;
  if (!ED) return;
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));
  let sel = null;

  // Never leave the page or submit forms while editing
  document.addEventListener('click', e => { if (e.target.closest('a, button, form, summary, label')) e.preventDefault(); }, true);
  document.addEventListener('submit', e => e.preventDefault(), true);

  function info(el) {
    const type = el.dataset.cmsType;
    const tag = el.tagName.toLowerCase();
    const parentTag = type === 'text' ? el.parentElement.tagName.toLowerCase() : tag;
    return {
      id: el.dataset.cms, type, tag: parentTag,
      region: el.dataset.cms[0] === 'x' ? 'shared' : 'page',
      href: el.dataset.cmsHref ?? null,
      src: type === 'img' ? el.getAttribute('src') : null,
      alt: type === 'img' ? el.getAttribute('alt') : null,
      text: type === 'img' ? null : el.innerText.trim(),
    };
  }

  function select(el) {
    if (sel === el) return;
    if (sel) { sel.classList.remove('cms-sel'); if (sel.isContentEditable) sel.contentEditable = 'false'; }
    sel = el;
    if (!el) { ED.select(null); return; }
    el.classList.add('cms-sel');
    if (el.dataset.cmsType !== 'img') {
      try { el.contentEditable = el.dataset.cmsType === 'text' ? 'plaintext-only' : 'true'; } catch (_) { el.contentEditable = 'true'; }
      el.focus();
    }
    ED.select(info(el));
  }

  document.addEventListener('click', e => {
    // Background photos sit under overlays: fall back to the image under the pointer
    const el = e.target.closest('[data-cms]') || document.elementsFromPoint(e.clientX, e.clientY).find(n => n.matches && n.matches('[data-cms-type="img"]'));
    if (el) { e.preventDefault(); e.stopPropagation(); select(el); }
    else select(null);
  });

  // Keep pasted text plain; Enter adds a line break in rich text and finishes plain text
  document.addEventListener('paste', e => {
    if (!sel || !sel.isContentEditable) return;
    e.preventDefault();
    const t = (e.clipboardData || window.clipboardData).getData('text/plain');
    document.execCommand('insertText', false, sel.dataset.cmsType === 'text' ? t.replace(/\s+/g, ' ') : t);
  });
  document.addEventListener('keydown', e => {
    if (!sel || !sel.isContentEditable) return;
    if (e.key === 'Enter') {
      e.preventDefault();
      if (sel.dataset.cmsType === 'html' && e.shiftKey) document.execCommand('insertLineBreak');
      else select(null);
    }
    if (e.key === 'Escape') select(null);
    if ((e.ctrlKey || e.metaKey) && ['u'].includes(e.key.toLowerCase())) e.preventDefault();
  });
  document.addEventListener('input', e => {
    const el = e.target.closest('[data-cms]');
    if (!el) return;
    el.classList.add('cms-changed');
    const type = el.dataset.cmsType;
    ED.change(el.dataset.cms, type === 'html' ? { html: el.innerHTML } : { text: el.innerText }, info(el));
  });

  // API for the editor panel
  window.CMS = {
    setImage(id, src, alt) {
      const img = document.querySelector(`[data-cms="${id}"]`); if (!img) return;
      if (src) { img.removeAttribute('srcset'); img.removeAttribute('sizes'); img.src = src; img.classList.add('cms-changed'); }
      if (alt !== undefined) img.alt = alt;
    },
    setHref(id, href) { const el = document.querySelector(`[data-cms="${id}"]`); if (el) el.dataset.cmsHref = href; },
    format(cmd) { if (sel && sel.dataset.cmsType === 'html') { document.execCommand(cmd); sel.dispatchEvent(new Event('input', { bubbles: true })); } },
    sections() {
      const main = document.querySelector('main');
      return main ? $$(':scope > [data-cms-sec]', main).map(s => ({ id: s.dataset.cmsSec, label: s.dataset.cmsLabel, hidden: s.classList.contains('cms-sec-hidden') || s.hasAttribute('data-cms-hidden') })) : [];
    },
    moveSection(id, dir) {
      const s = document.querySelector(`[data-cms-sec="${id}"]`); if (!s) return;
      const sib = dir < 0 ? s.previousElementSibling : s.nextElementSibling;
      if (!sib || !sib.hasAttribute('data-cms-sec')) return;
      dir < 0 ? sib.before(s) : sib.after(s);
      s.scrollIntoView({ block: 'start' }); s.classList.remove('cms-sec-flash'); void s.offsetWidth; s.classList.add('cms-sec-flash');
    },
    toggleSection(id, hidden) { const s = document.querySelector(`[data-cms-sec="${id}"]`); if (s) { s.classList.toggle('cms-sec-hidden', hidden); s.removeAttribute('data-cms-hidden'); } },
    showSection(id) { const s = document.querySelector(`[data-cms-sec="${id}"]`); if (s) { s.scrollIntoView({ block: 'start' }); s.classList.remove('cms-sec-flash'); void s.offsetWidth; s.classList.add('cms-sec-flash'); } },
    focus(id) { const el = document.querySelector(`[data-cms="${id}"]`); if (el) { el.scrollIntoView({ block: 'center' }); select(el); } },
    deselect() { select(null); },
  };
  $$('[data-cms-hidden]').forEach(s => s.classList.add('cms-sec-hidden'));
  ED.ready();
})();
