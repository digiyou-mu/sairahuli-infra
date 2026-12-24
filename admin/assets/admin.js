/* SRI website admin: shared helpers */
(() => {
  'use strict';
  const $ = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));
  const csrf = $('meta[name="csrf"]')?.content || '';

  // Mobile sidebar
  const side = $('#side'), menuBtn = $('[data-menu]');
  menuBtn?.addEventListener('click', () => {
    const open = side.classList.toggle('is-open');
    menuBtn.setAttribute('aria-expanded', String(open));
  });
  document.addEventListener('click', e => {
    if (side?.classList.contains('is-open') && !side.contains(e.target) && !menuBtn.contains(e.target)) { side.classList.remove('is-open'); menuBtn.setAttribute('aria-expanded', 'false'); }
  });

  // Toast messages
  let tt;
  function toast(msg, isErr = false) {
    const t = $('#toast'); if (!t) return alert(msg);
    t.textContent = msg; t.classList.toggle('is-err', isErr); t.classList.add('is-on');
    clearTimeout(tt); tt = setTimeout(() => t.classList.remove('is-on'), isErr ? 6000 : 3200);
  }

  // JSON API calls (CSRF protected)
  async function api(action, data = {}, isForm = false) {
    let body, headers = { 'X-CSRF': csrf, Accept: 'application/json' };
    if (isForm) { body = data; body.append('action', action); }
    else { body = JSON.stringify({ action, ...data }); headers['Content-Type'] = 'application/json'; }
    try {
      const res = await fetch('api.php', { method: 'POST', body, headers, credentials: 'same-origin' });
      const json = await res.json().catch(() => ({ ok: false, error: 'Unexpected server response (' + res.status + ').' }));
      if (res.status === 401) { toast(json.error || 'Please sign in again.', true); setTimeout(() => location.href = 'login.php?next=' + encodeURIComponent(location.pathname + location.search), 1500); }
      return json;
    } catch (e) { return { ok: false, error: 'Network error. Check your connection and try again.' }; }
  }

  // Character counters: <input data-count="30-60">
  function counter(input) {
    const [min, max] = input.dataset.count.split('-').map(Number);
    let c = input.parentElement.querySelector('.count');
    if (!c) { c = document.createElement('span'); c.className = 'count'; input.insertAdjacentElement('afterend', c); }
    const n = input.value.trim().length;
    c.textContent = `${n} characters (aim for ${min}–${max})`;
    c.classList.toggle('is-bad', n < min || n > max);
  }
  $$('[data-count]').forEach(i => { counter(i); i.addEventListener('input', () => counter(i)); });

  // Confirm before destructive buttons: <button data-confirm="Delete?">
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-confirm]');
    if (b && !confirm(b.dataset.confirm)) { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);

  // Line/bar chart from arrays. series: [{name, color, values, type:'line'|'bar'}], labels: []
  function chart(el, labels, series) {
    if (!el) return;
    const W = Math.max(el.clientWidth, 300), H = el.clientHeight || 220, pad = { l: 34, r: 8, t: 10, b: 24 };
    const top = Math.max(1, ...series.flatMap(s => s.values));
    const stepV = Math.max(1, Math.ceil(top / 4 / Math.pow(10, Math.floor(Math.log10(Math.max(1, top / 4))))) * Math.pow(10, Math.floor(Math.log10(Math.max(1, top / 4)))));
    const max = Math.ceil(top / stepV) * stepV;
    const iw = W - pad.l - pad.r, ih = H - pad.t - pad.b, n = labels.length;
    const x = i => pad.l + (n <= 1 ? iw / 2 : (i * iw) / (n - 1));
    const y = v => pad.t + ih - (v / max) * ih;
    let svg = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Chart">`;
    for (let v = 0; v <= max; v += stepV) {
      const yy = y(v);
      svg += `<line x1="${pad.l}" x2="${W - pad.r}" y1="${yy}" y2="${yy}" stroke="#eef1f5"/><text x="${pad.l - 6}" y="${yy + 4}" font-size="11" text-anchor="end" fill="#8a94a3">${Math.round(v)}</text>`;
    }
    const step = Math.ceil(n / Math.min(n, Math.floor(iw / 60)));
    labels.forEach((l, i) => { if (i % step === 0 || i === n - 1) svg += `<text x="${x(i)}" y="${H - 6}" font-size="11" text-anchor="middle" fill="#8a94a3">${l}</text>`; });
    series.forEach(s => {
      if (s.type === 'bar') {
        const bw = Math.max(3, Math.min(22, iw / n * 0.55));
        s.values.forEach((v, i) => { if (v) svg += `<rect x="${x(i) - bw / 2}" y="${y(v)}" width="${bw}" height="${pad.t + ih - y(v)}" rx="3" fill="${s.color}"><title>${labels[i]}: ${v} ${s.name}</title></rect>`; });
      } else {
        const pts = s.values.map((v, i) => `${x(i)},${y(v)}`).join(' ');
        svg += `<polyline points="${pad.l},${pad.t + ih} ${pts} ${x(n - 1)},${pad.t + ih}" fill="${s.color}" opacity=".08"/>`;
        svg += `<polyline points="${pts}" fill="none" stroke="${s.color}" stroke-width="2.2" stroke-linejoin="round"/>`;
        s.values.forEach((v, i) => { svg += `<circle cx="${x(i)}" cy="${y(v)}" r="${n > 40 ? 0 : 3}" fill="${s.color}"><title>${labels[i]}: ${v} ${s.name}</title></circle>`; });
      }
    });
    el.innerHTML = svg + '</svg>';
  }

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  window.SRI = { $, $$, api, toast, chart, esc, csrf };
})();
