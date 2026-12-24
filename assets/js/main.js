/* Sai Rahuli Infra — site interactions (Lenis optional, loaded from CDN).
   Progressive enhancement: every page works without JavaScript. */
(() => {
  'use strict';

  const doc = document.documentElement;
  const $ = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const WA_NUMBER = '919030055509';
  const hasIO = 'IntersectionObserver' in window;

  /* ---------- Motion setup ---------- */
  const motion = hasIO && !reduceMotion;
  if (motion) doc.classList.add('anim');

  // Smooth scrolling (Lenis, if it loaded); native scroll otherwise
  let lenis = null;
  if (motion && typeof window.Lenis === 'function') {
    lenis = new window.Lenis({ duration: 1.1, easing: t => Math.min(1, 1.001 - Math.pow(2, -10 * t)) });
    const raf = (t) => { lenis.raf(t); requestAnimationFrame(raf); };
    requestAnimationFrame(raf);
  }
  const scrollToEl = (el) => {
    if (lenis) lenis.scrollTo(el, { offset: -96 });
    else el.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
  };
  document.addEventListener('click', (e) => {
    const a = e.target.closest('a[href^="#"]');
    if (!a || a.getAttribute('href').length < 2) return;
    const el = document.getElementById(a.getAttribute('href').slice(1));
    if (!el) return;
    e.preventDefault();
    if (typeof closeMenu === 'function') closeMenu();
    scrollToEl(el);
    history.replaceState(null, '', a.getAttribute('href'));
  });

  /* ---------- Header: glass pill on scroll, hides going down, returns going up ---------- */
  const hdr = $('.hdr');
  let lastY = window.scrollY, ticking = false;
  const onScroll = () => {
    const y = window.scrollY;
    if (hdr) {
      const open = hdr.classList.contains('is-open');
      hdr.classList.toggle('is-scrolled', y > 40);
      const hide = !open && y > lastY + 2 && y > 320;
      const show = y < lastY - 2 || y <= 320;
      if (hide) hdr.classList.add('is-hidden');
      else if (show) hdr.classList.remove('is-hidden');
      doc.classList.toggle('hdr-shown', y > 40 && !hdr.classList.contains('is-hidden'));
    }
    // hero parallax: background drifts, copy eases away
    if (heroBg && y < window.innerHeight * 1.2) {
      heroBg.style.transform = `translate3d(0, ${y * 0.28}px, 0)`;
      if (heroContent) heroContent.style.opacity = String(Math.max(0, 1 - y / (window.innerHeight * 0.75)));
    }
    lastY = y; ticking = false;
  };
  const heroBg = motion ? $('.hero__bg, .phero__bg') : null;
  const heroContent = motion ? $('.hero__content') : null;
  window.addEventListener('scroll', () => { if (!ticking) { ticking = true; requestAnimationFrame(onScroll); } }, { passive: true });
  onScroll();

  // Communities dropdown: hover on desktop, click / keyboard everywhere
  $$('[data-dropdown]').forEach(item => {
    const btn = $('.nav__link', item);
    let t;
    const canHover = window.matchMedia('(hover: hover)').matches;
    const open = (v) => { item.classList.toggle('is-open', v); btn.setAttribute('aria-expanded', String(v)); };
    item.addEventListener('mouseenter', () => { clearTimeout(t); open(true); });
    item.addEventListener('mouseleave', () => { t = setTimeout(() => open(false), 160); });
    // Touch screens: first tap opens the menu, second tap follows the Projects link
    btn.addEventListener('click', (e) => {
      if (btn.tagName === 'BUTTON' || (!canHover && !item.classList.contains('is-open'))) { e.preventDefault(); open(!item.classList.contains('is-open')); }
    });
    btn.addEventListener('keydown', e => { if (e.key === 'ArrowDown') { e.preventDefault(); open(true); const f = $('.mega a', item); f && f.focus(); } });
    item.addEventListener('keydown', e => { if (e.key === 'Escape') { open(false); btn.focus(); } });
    item.addEventListener('focusout', e => { if (!item.contains(e.relatedTarget)) open(false); });
    document.addEventListener('click', e => { if (!item.contains(e.target)) open(false); });
  });

  // Full-screen mobile menu
  const burger = $('[data-burger]');
  const menu = $('#mmenu');
  function closeMenu() {
    if (!menu || !menu.classList.contains('is-open')) return;
    menu.classList.remove('is-open'); hdr.classList.remove('is-open');
    burger.setAttribute('aria-expanded', 'false'); burger.setAttribute('aria-label', 'Open menu');
    menu.setAttribute('aria-hidden', 'true'); menu.inert = true; document.body.style.overflow = '';
    lenis && lenis.start();
  }
  if (burger && menu) {
    menu.inert = true;
    burger.addEventListener('click', () => {
      if (menu.classList.contains('is-open')) return closeMenu();
      menu.classList.add('is-open'); hdr.classList.add('is-open'); hdr.classList.remove('is-hidden');
      burger.setAttribute('aria-expanded', 'true'); burger.setAttribute('aria-label', 'Close menu');
      menu.setAttribute('aria-hidden', 'false'); menu.inert = false; document.body.style.overflow = 'hidden';
      lenis && lenis.stop();
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeMenu(); });
    $$('a', menu).forEach(a => a.addEventListener('click', closeMenu));
    window.addEventListener('resize', () => { if (window.innerWidth >= 1180) closeMenu(); });
  }

  /* ---------- Split headings into words ---------- */
  const splitWords = (el) => {
    const words = el.textContent.trim().split(/\s+/);
    el.setAttribute('aria-label', el.textContent.trim());
    el.innerHTML = words.map(w => `<span class="w" aria-hidden="true"><span>${w.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</span></span>`).join(' ');
    $$('.w > span', el).forEach((s, i) => { s.style.transitionDelay = `${Math.min(i * 0.06, 0.6)}s`; });
  };

  /* ---------- Hero: entrance, word rise and slow crossfading backgrounds ---------- */
  const heroTitle = $('.hero__title');
  if (motion && heroTitle) splitWords(heroTitle);
  const ready = () => requestAnimationFrame(() => requestAnimationFrame(() => doc.classList.add('is-ready')));
  if (document.fonts && document.fonts.ready) Promise.race([document.fonts.ready, new Promise(r => setTimeout(r, 900))]).then(ready);
  else ready();

  // Background video: small file on phones, skipped for reduced motion or data saver (poster stays)
  const heroVideo = $('.hero__video');
  const saveData = navigator.connection && navigator.connection.saveData;
  if (heroVideo && !reduceMotion && !saveData) {
    heroVideo.src = window.matchMedia('(max-width: 767px)').matches ? heroVideo.dataset.srcSm : heroVideo.dataset.srcLg;
    heroVideo.addEventListener('playing', () => heroVideo.classList.add('is-playing'), { once: true });
    const tryPlay = () => { const p = heroVideo.play(); if (p && p.catch) p.catch(() => {}); };
    tryPlay();
    document.addEventListener('visibilitychange', () => { if (document.hidden) heroVideo.pause(); else tryPlay(); });
  }

  const slides = $$('.hero__slide');
  if (slides.length > 1 && !reduceMotion) {
    let i = 0;
    setInterval(() => {
      if (document.hidden) return;
      slides[i].classList.remove('is-active');
      i = (i + 1) % slides.length;
      slides[i].classList.add('is-active');
    }, 7000);
  }

  /* ---------- Reveals: sections, headings, images ---------- */
  if (motion) {
    $$('.sec-head .h2, .split').forEach(h => { if (!h.closest('.hero')) { h.classList.add('split'); splitWords(h); } });
    $$('.offer__media, .pcard__media, .service__media, .frame, .rcard figure, .card--media figure, .compare__pair, .mosaic > div')
      .forEach(el => { if (!(el.parentElement && el.parentElement.matches('[data-stagger]'))) el.classList.add('ri'); });
    const io = new IntersectionObserver(entries => {
      entries.forEach(en => { if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); } });
    }, { rootMargin: '0px 0px -10% 0px' });
    $$('[data-reveal], [data-stagger], .split, .ri').forEach(el => io.observe(el));
  }

  /* ---------- Page transitions between internal pages ---------- */
  if (motion) {
    document.addEventListener('click', (e) => {
      const a = e.target.closest('a[href]');
      if (!a || e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
      if (a.target === '_blank' || a.hasAttribute('download') || a.hasAttribute('data-wa')) return;
      const url = new URL(a.href, location.href);
      if (url.origin !== location.origin || /^(tel|mailto):/.test(a.getAttribute('href'))) return;
      if (url.pathname === location.pathname && url.hash) return;
      if (!/(\.html|\/)$/.test(url.pathname)) return;
      e.preventDefault();
      doc.classList.add('is-leaving');
      setTimeout(() => { location.href = url.href; }, 380);
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted) doc.classList.remove('is-leaving'); });
  }

  /* ---------- Counters ---------- */
  const fmt = n => Math.round(n).toLocaleString('en-IN');
  $$('[data-count]').forEach(el => {
    const to = parseFloat(el.dataset.count);
    if (!hasIO || reduceMotion) { el.textContent = fmt(to); return; }
    el.textContent = '0';
    const io = new IntersectionObserver(([en]) => {
      if (!en.isIntersecting) return;
      io.disconnect();
      const t0 = performance.now(), dur = 1400;
      const tick = (t) => {
        const p = Math.min(1, (t - t0) / dur);
        el.textContent = fmt(to * (1 - Math.pow(1 - p, 3)));
        if (p < 1) requestAnimationFrame(tick);
      };
      requestAnimationFrame(tick);
    }, { threshold: .4 });
    io.observe(el);
  });

  /* ---------- Carousel arrows ---------- */
  $$('[data-rail]').forEach(wrap => {
    const rail = $('.rail', wrap);
    const prev = $('[data-prev]', wrap), next = $('[data-next]', wrap);
    if (!rail) return;
    const step = () => (rail.firstElementChild ? rail.firstElementChild.getBoundingClientRect().width + 16 : 300);
    const update = () => {
      if (prev) prev.disabled = rail.scrollLeft < 8;
      if (next) next.disabled = rail.scrollLeft + rail.clientWidth > rail.scrollWidth - 8;
    };
    prev && prev.addEventListener('click', () => rail.scrollBy({ left: -step(), behavior: 'smooth' }));
    next && next.addEventListener('click', () => rail.scrollBy({ left: step(), behavior: 'smooth' }));
    rail.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
    update();
  });

  /* ---------- Tabs ---------- */
  $$('[role="tablist"]').forEach(list => {
    const tabs = $$('[role="tab"]', list);
    const select = (tab) => tabs.forEach(t => {
      const on = t === tab;
      t.setAttribute('aria-selected', String(on)); t.tabIndex = on ? 0 : -1;
      const panel = document.getElementById(t.getAttribute('aria-controls'));
      if (panel) { panel.hidden = !on; if (on) { loadMaps(panel); $$('[data-reveal], [data-stagger]', panel).forEach(e => e.classList.add('is-in')); } }
    });
    tabs.forEach((t, i) => {
      t.addEventListener('click', () => select(t));
      t.addEventListener('keydown', e => {
        const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
        if (!d) return;
        e.preventDefault(); const n = tabs[(i + d + tabs.length) % tabs.length]; n.focus(); select(n);
      });
    });
  });

  /* ---------- Filters (projects, gallery) ---------- */
  $$('[data-filter-group]').forEach(group => {
    const target = document.querySelector(group.dataset.filterGroup);
    if (!target) return;
    const items = $$('[data-cat]', target);
    const buttons = $$('button[data-filter]', group);
    const counter = document.querySelector(group.dataset.filterCount || '#none');
    const apply = (f, push) => {
      buttons.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.filter === f)));
      let shown = 0;
      items.forEach(i => {
        const on = f === 'all' || i.dataset.cat.split(' ').includes(f);
        i.classList.toggle('is-hidden', !on);
        if (on) { shown++; i.classList.add('is-in'); }
      });
      if (counter) counter.textContent = `Showing ${shown} ${shown === 1 ? 'listing' : 'listings'}`;
      const active = buttons.find(b => b.dataset.filter === f);
      if (active && group.scrollWidth > group.clientWidth) group.scrollLeft = active.offsetLeft - 16;
      if (push) {
        const u = new URL(location.href);
        if (f === 'all') u.searchParams.delete('type'); else u.searchParams.set('type', f);
        history.replaceState(null, '', u);
      }
    };
    buttons.forEach(b => b.addEventListener('click', () => apply(b.dataset.filter, true)));
    // links elsewhere on the page that pick a category, e.g. <a data-pick="plots">
    $$('[data-pick]').forEach(a => a.addEventListener('click', () => apply(a.dataset.pick, true)));
    const q = new URLSearchParams(location.search).get('type');
    apply(q && buttons.some(b => b.dataset.filter === q) ? q : 'all', false);
  });

  /* ---------- Sub-nav active state (project pages) ---------- */
  const subnav = $('.subnav');
  if (subnav && hasIO) {
    const links = $$('a[href^="#"]:not(.btn)', subnav);
    const map = new Map(links.map(a => [a.getAttribute('href').slice(1), a]));
    const io = new IntersectionObserver(entries => {
      entries.forEach(en => {
        if (!en.isIntersecting) return;
        links.forEach(l => l.classList.remove('is-active'));
        const a = map.get(en.target.id);
        if (a) a.classList.add('is-active');
      });
    }, { rootMargin: '-40% 0px -55% 0px' });
    map.forEach((_, id) => { const s = document.getElementById(id); if (s) io.observe(s); });
  }

  /* ---------- Lazy Google Maps ---------- */
  function loadMaps(scope = document) {
    $$('iframe[data-src]', scope).forEach(f => {
      if (f.closest('[hidden]')) return;
      const go = () => { f.src = f.dataset.src; f.removeAttribute('data-src'); };
      if (!hasIO) return go();
      const io = new IntersectionObserver(([en]) => { if (en.isIntersecting) { go(); io.disconnect(); } }, { rootMargin: '300px' });
      io.observe(f);
    });
  }
  loadMaps();

  /* ---------- Lightbox ---------- */
  const lb = $('.lb');
  if (lb) {
    const img = $('img', lb), cap = $('figcaption', lb);
    let group = [], idx = 0, lastFocus = null;
    const show = (i) => {
      idx = (i + group.length) % group.length;
      const el = group[idx], thumb = el.querySelector('img');
      img.style.opacity = 0;
      const full = el.dataset.full || thumb.currentSrc || thumb.src;
      const pre = new Image(); pre.onload = () => { img.src = full; img.style.opacity = 1; }; pre.src = full;
      img.alt = thumb.alt || '';
      cap.textContent = el.dataset.caption || thumb.alt || '';
      $('.lb__prev', lb).hidden = $('.lb__next', lb).hidden = group.length < 2;
    };
    const open = (el) => {
      group = $$(`[data-zoom="${el.dataset.zoom}"]`).filter(e => !e.closest('.is-hidden'));
      lastFocus = el; show(group.indexOf(el));
      lb.classList.add('is-open'); lb.setAttribute('aria-hidden', 'false'); document.body.style.overflow = 'hidden';
      $('.lb__close', lb).focus();
    };
    const close = () => {
      lb.classList.remove('is-open'); lb.setAttribute('aria-hidden', 'true'); document.body.style.overflow = '';
      lastFocus && lastFocus.focus();
    };
    document.addEventListener('click', e => { const t = e.target.closest('[data-zoom]'); if (t) { e.preventDefault(); open(t); } });
    $('.lb__close', lb).addEventListener('click', close);
    $('.lb__prev', lb).addEventListener('click', () => show(idx - 1));
    $('.lb__next', lb).addEventListener('click', () => show(idx + 1));
    lb.addEventListener('click', e => { if (e.target === lb) close(); });
    document.addEventListener('keydown', e => {
      if (!lb.classList.contains('is-open')) return;
      if (e.key === 'Escape') close();
      if (e.key === 'ArrowLeft') show(idx - 1);
      if (e.key === 'ArrowRight') show(idx + 1);
    });
    let sx = 0;
    lb.addEventListener('touchstart', e => { sx = e.touches[0].clientX; }, { passive: true });
    lb.addEventListener('touchend', e => { const dx = e.changedTouches[0].clientX - sx; if (Math.abs(dx) > 50) show(idx + (dx < 0 ? 1 : -1)); });
  }

  /* ---------- Enquiry forms ---------- */
  const presetProject = new URLSearchParams(location.search).get('project');
  const formsShownAt = Date.now();
  $$('form[data-enquiry]').forEach(form => {
    const sel = form.querySelector('select[name="project"]');
    const preset = presetProject || form.dataset.project;
    if (sel && preset && [...sel.options].some(o => o.value === preset)) sel.value = preset;

    const rules = {
      name: v => v.trim().length >= 2 || 'Please enter your name.',
      phone: v => { let d = v.replace(/\D/g, ''); if (d.length === 12 && d.startsWith('91')) d = d.slice(2); else if (d.length === 11 && d[0] === '0') d = d.slice(1); return /^[6-9]\d{9}$/.test(d) || 'Enter a valid 10-digit mobile number.'; },
      email: v => !v.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()) || 'Enter a valid email address.',
      project: v => !!v || 'Please choose a project.',
      location: v => v.trim().length >= 2 || 'Please enter the project location.',
      ctype: v => !!v || 'Please choose the type of construction.'
    };
    const check = (input) => {
      const rule = rules[input.name]; if (!rule) return true;
      const res = rule(input.value), ok = res === true, field = input.closest('.field');
      if (field) {
        field.classList.toggle('is-invalid', !ok);
        let err = field.querySelector('.field__err');
        if (!err) { err = document.createElement('span'); err.className = 'field__err'; err.id = (input.id || input.name) + '-err'; field.appendChild(err); }
        err.textContent = ok ? '' : res;
        input.setAttribute('aria-invalid', String(!ok));
        if (!ok) input.setAttribute('aria-describedby', err.id);
      }
      return ok;
    };
    $$('input, select', form).forEach(i => {
      i.addEventListener('blur', () => { if (i.value) check(i); });
      i.addEventListener('input', () => { if (i.closest('.is-invalid')) check(i); });
      i.addEventListener('change', () => { if (i.closest('.is-invalid')) check(i); });
    });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const bad = $$('input[name], select[name]', form).filter(i => rules[i.name] && !check(i));
      if (bad.length) { bad[0].focus(); return; }
      const data = new FormData(form);
      if (data.get('website')) return; // honeypot
      data.append('page', location.pathname);
      data.append('ft', String(Date.now() - formsShownAt));
      const src = visitSource();
      Object.keys(src).forEach(k => data.append(k, src[k]));
      form.classList.add('is-busy');
      let ok = false, json = {};
      try {
        const res = await fetch(form.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        json = await res.json().catch(() => ({}));
        ok = res.ok && json.ok === true;
      } catch (_) { ok = false; }
      form.classList.remove('is-busy');
      if (ok) {
        track('lead', data.get('ctype') ? 'Construction: ' + data.get('ctype') : (data.get('project') || ''));
        try { sessionStorage.setItem('sri_ty_name', String(data.get('name') || '').trim().split(/\s+/)[0].slice(0, 30)); } catch (_) {}
        // Give the tracking beacon a moment, then show the Thank You page
        setTimeout(() => { location.href = json.redirect || 'thank-you.html'; }, 150);
        return;
      }
      if (!ok) {
        // Fallback: hand the enquiry to WhatsApp so the lead is never lost.
        // Shown as a button (pop-ups opened after a network wait are blocked on most phones).
        const msg = `Hello SRI Pvt. Ltd., I'd like to enquire.\nName: ${data.get('name')}\nPhone: ${data.get('phone')}` +
          (data.get('project') ? `\nProject: ${data.get('project')}` : '') +
          (data.get('ctype') ? `\nConstruction: ${data.get('ctype')}` : '') +
          (data.get('location') ? `\nLocation: ${data.get('location')}` : '') +
          (data.get('message') ? `\nMessage: ${data.get('message')}` : '');
        const s = form.querySelector('.form__success');
        if (s) {
          s.classList.add('is-fallback');
          const h = s.querySelector('h3'), p = s.querySelector('p'), a = s.querySelector('a');
          if (h) h.textContent = 'One last step: send it on WhatsApp.';
          if (p) p.textContent = "We couldn't send your enquiry from this page. Tap below and your details will be ready to send to our team on WhatsApp, or call +91 90300 55509.";
          if (a) { a.href = `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(msg)}`; a.lastChild.textContent = ' Send on WhatsApp'; }
        }
      }
      form.classList.add('is-sent');
      const s = form.querySelector('.form__success'); if (s) { s.setAttribute('tabindex', '-1'); s.focus(); }
    });
  });

  /* ---------- WhatsApp links ---------- */
  $$('[data-wa]').forEach(a => {
    const text = a.dataset.wa || "Hello SRI Pvt. Ltd., I'd like to know more about your projects.";
    a.href = `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(text)}`;
    a.target = '_blank'; a.rel = 'noopener';
  });

  $$('[data-year]').forEach(el => { el.textContent = new Date().getFullYear(); });

  /* ---------- Thank You page: greet by first name (kept in this tab only) ---------- */
  const tyName = $('[data-ty-name]');
  if (tyName) {
    let n = ''; try { n = sessionStorage.getItem('sri_ty_name') || ''; } catch (_) {}
    if (n) tyName.textContent = ', ' + n;
  }

  /* ---------- Analytics: first-party beacons + optional Google Analytics 4 ---------- */
  // Remember where this visit came from (UTM tags or referring site) for lead records.
  function visitSource() {
    let v = {};
    try { v = JSON.parse(sessionStorage.getItem('sri_src') || '{}'); } catch (_) {}
    return v;
  }
  (() => {
    try {
      const q = new URLSearchParams(location.search), v = {};
      const keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'gbraid', 'wbraid', 'fbclid'];
      const tagged = keys.some(k => q.get(k));
      // Keep the first source of the visit, unless this page view comes from a new ad or campaign link
      if (sessionStorage.getItem('sri_src') && !tagged) return;
      keys.forEach(k => { if (q.get(k)) v[k] = q.get(k).slice(0, 150); });
      if (!v.utm_source && (v.gclid || v.gbraid || v.wbraid)) { v.utm_source = 'google'; v.utm_medium = 'cpc'; }
      if (document.referrer && !document.referrer.startsWith(location.origin)) v.ref = document.referrer.slice(0, 200);
      v.landing = (location.pathname + location.search).slice(0, 200);
      if (tagged || v.ref) {
        // Remember an ad / campaign / referral visit for 30 days (last non-direct visit, as Google Analytics does)
        try { localStorage.setItem('sri_src_last', JSON.stringify({ ...v, t: Date.now() })); } catch (_) {}
      } else {
        // A direct return visit: credit the earlier ad or campaign if it was within 30 days
        try {
          const last = JSON.parse(localStorage.getItem('sri_src_last') || 'null');
          if (last && Date.now() - last.t < 30 * 864e5) { delete last.t; Object.assign(v, last); }
        } catch (_) {}
      }
      sessionStorage.setItem('sri_src', JSON.stringify(v));
    } catch (_) {}
  })();

  const cfg = window.SRI_CFG || {};
  const trackUrl = new URL('api/track.php', document.baseURI).href;
  const canTrack = /^https?:$/.test(location.protocol) && !/github\.io$/.test(location.hostname) && navigator.doNotTrack !== '1';
  function track(type, label) {
    if (window.gtag) {
      const map = { pageview: null, lead: 'generate_lead', form_start: 'form_start', click: 'cta_click' };
      if (map[type]) window.gtag('event', map[type], { event_label: label || '', page_path: location.pathname });
    }
    if (!canTrack) return;
    const src = visitSource();
    const body = JSON.stringify({ t: type, p: location.pathname, l: label || '', r: type === 'pageview' ? (src.ref || document.referrer) : '', u: src.utm_source || '', w: window.innerWidth });
    try {
      if (!(navigator.sendBeacon && navigator.sendBeacon(trackUrl, new Blob([body], { type: 'text/plain' })))) {
        fetch(trackUrl, { method: 'POST', body, keepalive: true, headers: { 'Content-Type': 'text/plain' } }).catch(() => {});
      }
    } catch (_) {}
  }
  if (cfg.ga4 && /^G-[A-Z0-9]+$/.test(cfg.ga4)) {
    const g = document.createElement('script'); g.async = true; g.src = 'https://www.googletagmanager.com/gtag/js?id=' + cfg.ga4;
    document.head.appendChild(g);
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date()); window.gtag('config', cfg.ga4);
  }
  track('pageview');

  // Button and link clicks that matter: calls, WhatsApp, enquiries, directions, brochures
  document.addEventListener('click', e => {
    const a = e.target.closest('a, button'); if (!a) return;
    const href = a.getAttribute('href') || '', text = (a.textContent || a.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 60);
    let kind = '';
    if (href.startsWith('tel:')) kind = 'Call';
    else if (a.hasAttribute('data-wa') || /wa\.me|whatsapp/i.test(href)) kind = /brochure/i.test(href + text) ? 'Brochure' : 'WhatsApp';
    else if (href.startsWith('mailto:')) kind = 'Email';
    else if (/maps\.google|goo\.gl\/maps|maps\.app/i.test(href)) kind = 'Directions';
    else if (/#enquire|#quote|contact\.html/.test(href) || /enquire|site visit|book|quote/i.test(text)) kind = 'Enquire';
    else if (a.matches('.btn, [data-track]')) kind = 'Button';
    if (kind) track('click', kind + (text ? ': ' + text : ''));
  }, { capture: true, passive: true });

  // First interaction with any enquiry form (for form conversion rate)
  $$('form[data-enquiry]').forEach(form => {
    form.addEventListener('focusin', () => track('form_start', location.pathname), { once: true });
  });
})();
