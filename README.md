# Sai Rahuli Infra website

Static multi-page site (HTML/CSS/JS) with a PHP enquiry handler, built for Hostinger/Apache hosting.

## Edit & build
- Page content lives in `_src/pages/*.html`; shared pieces in `_src/partials/` (head, header, footer, enquiry form, gallery items).
- Icons are `{{i:name}}` shortcodes defined in `_src/icons.ps1`.
- Rebuild after any change (writes the root `*.html` and `sitemap.xml`):
  ```
  powershell -ExecutionPolicy Bypass -File website\build.ps1
  ```
- Local preview: `powershell -File website\serve.ps1 5180`, then open http://localhost:5180 (PHP does not run locally; forms fall back to WhatsApp).
- After changing `main.css` or `main.js`, bump `?v=` in `_src/partials/head.html` / `footer.html` so browsers fetch the new file.

## Deploy
Upload everything in `website/` to `public_html`, **except** `_src/`, `build.ps1`, `serve.ps1` and this README (they are also blocked by `.htaccess` if uploaded).

**Live preview:** https://digiyou-mu.github.io/sairahuli-infra/ (repo `digiyou-mu/sairahuli-infra`). Every push to `main` redeploys it via `.github/workflows/pages.yml`, which publishes the same files as above. GitHub Pages does not run PHP, so on the preview the enquiry form falls back to WhatsApp.

## Forms
`send-enquiry.php` validates each lead, emails it to `support@sairahuliinfrapvtltd.com` and appends it to `_leads/enquiries.csv` (web access denied). If the request fails, the browser opens WhatsApp with the enquiry pre-filled so no lead is lost.
- Make sure the `no-reply@sairahuliinfrapvtltd.com` sender exists (or change `FROM_EMAIL`) so mail isn't rejected.

## Stack
Lenis 1.1.13 (unpkg, optional) adds smooth scrolling; `assets/js/main.js` handles the header, hero slideshow, page transitions, reveals, menu, filters, lightbox, forms and subtle fade-ins. Font: Google Sans Flex (400/500/600/700) from Google Fonts. Transparent logos: `assets/img/logo-mark.webp` (header) and `assets/img/logo-full.webp` (footer). Orchids project pages use the Orchids plum via `body.theme-orchids`. Motion is disabled for visitors who prefer reduced motion.
