<?php
/**
 * SEO management: page meta tags, indexing, sitemap.xml, URL changes with 301 redirects,
 * a redirect manager (in .htaccess) and an automatic SEO audit with recommendations.
 */
declare(strict_types=1);
defined('SRI') || exit;
require_once __DIR__ . '/html.php';

const SYSTEM_PAGES = ['404.html', 'thank-you.html'];

function meta_el(Dom\HTMLDocument $doc, string $attr, string $name): ?Dom\Element {
    return $doc->querySelector('meta[' . $attr . '="' . $name . '"]');
}
function set_meta(Dom\HTMLDocument $doc, string $attr, string $name, string $content): void {
    $m = meta_el($doc, $attr, $name);
    if (!$m) {
        $m = $doc->createElement('meta'); $m->setAttribute($attr, $name);
        $anchor = $doc->querySelector('meta[name="description"]') ?? $doc->querySelector('title');
        $anchor ? $anchor->after($m) : $doc->head->append($m);
    }
    $m->setAttribute('content', $content);
}

function page_seo(string $page): array {
    $doc = load_page($page);
    $units = page_units($doc);
    $robots = strtolower((string)meta_el($doc, 'name', 'robots')?->getAttribute('content'));
    $headings = []; $images = [];
    foreach ($units as $id => $u) {
        $tag = strtolower($u['el']->localName);
        if ($u['region'] !== 'm') continue;
        if ($u['type'] === 'img') {
            $images[] = ['id' => $id, 'src' => (string)$u['el']->getAttribute('src'), 'alt' => (string)$u['el']->getAttribute('alt'),
                         'decorative' => $u['el']->closest('[aria-hidden="true"]') !== null];
        } elseif (preg_match('/^h[1-3]$/', $tag)) {
            $headings[] = ['id' => $id, 'tag' => $tag, 'type' => $u['type'], 'text' => trim(preg_replace('/\s+/', ' ', $u['type'] === 'text' ? $u['node']->data : $u['el']->textContent)),
                           'html' => $u['type'] === 'html' ? $u['el']->innerHTML : null];
        }
    }
    // Headings that hold no direct text (e.g. a heading made only of a link) still count for structure
    $all = [];
    foreach ($doc->querySelectorAll('main h1, main h2, main h3') as $hEl) $all[] = ['tag' => strtolower($hEl->localName), 'text' => trim(preg_replace('/\s+/', ' ', $hEl->textContent))];
    return [
        'page' => $page, 'url' => site_url(page_url($page)), 'hash' => page_hash($page),
        'title' => trim((string)$doc->querySelector('title')?->textContent),
        'description' => (string)meta_el($doc, 'name', 'description')?->getAttribute('content'),
        'canonical' => (string)$doc->querySelector('link[rel="canonical"]')?->getAttribute('href'),
        'og_image' => (string)meta_el($doc, 'property', 'og:image')?->getAttribute('content'),
        'noindex' => str_contains($robots, 'noindex'),
        'headings' => $headings, 'outline' => $all, 'images' => $images,
        'modified' => date('d M Y, h:i A', (int)filemtime(page_path($page))),
    ];
}

function save_page_seo(string $page, array $in): array {
    if (!valid_page($page)) return ['ok' => false, 'error' => 'Unknown page.'];
    $doc = load_page($page);
    $title = trim(preg_replace('/\s+/', ' ', (string)($in['title'] ?? '')));
    $desc  = trim(preg_replace('/\s+/', ' ', (string)($in['description'] ?? '')));
    if ($title === '') return ['ok' => false, 'error' => 'The meta title cannot be empty.'];
    $t = $doc->querySelector('title');
    if (!$t) { $t = $doc->createElement('title'); $doc->head->append($t); }
    $t->textContent = mb_substr($title, 0, 120);
    set_meta($doc, 'name', 'description', mb_substr($desc, 0, 320));
    set_meta($doc, 'property', 'og:title', mb_substr($title, 0, 120));
    set_meta($doc, 'property', 'og:description', mb_substr($desc, 0, 320));
    if (!empty($in['og_image']) && ($src = safe_img_src((string)$in['og_image']))) {
        set_meta($doc, 'property', 'og:image', str_starts_with($src, 'http') ? $src : site_url($src));
    }
    $noindex = !empty($in['noindex']);
    $r = meta_el($doc, 'name', 'robots');
    if ($noindex) set_meta($doc, 'name', 'robots', 'noindex, follow');
    elseif ($r) $r->remove();
    save_doc($page, $doc);
    write_sitemap();
    audit('seo', "$page meta updated" . ($noindex ? ' (noindex)' : ''));
    return ['ok' => true, 'hash' => page_hash($page)];
}

function page_is_noindex(string $page): bool {
    $head = (string)file_get_contents(page_path($page), false, null, 0, 6000);
    return (bool)preg_match('/<meta[^>]+name="robots"[^>]+noindex/i', $head);
}

function write_sitemap(): int {
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    $n = 0;
    foreach (site_pages() as $p) {
        if (in_array($p, SYSTEM_PAGES, true) || page_is_noindex($p)) continue;
        $xml .= '  <url><loc>' . h(site_url(page_url($p))) . '</loc><lastmod>' . date('Y-m-d', (int)filemtime(page_path($p))) . "</lastmod></url>\n";
        $n++;
    }
    file_put_contents(SITE_ROOT . '/sitemap.xml', $xml . "</urlset>\n", LOCK_EX);
    return $n;
}

/* ---------- redirects (managed block inside .htaccess) ---------- */
const REDIRECT_BEGIN = '# BEGIN admin redirects (managed by the dashboard)';
const REDIRECT_END   = '# END admin redirects';

function get_redirects(): array {
    $ht = (string)@file_get_contents(SITE_ROOT . '/.htaccess');
    $out = [];
    if (preg_match('/' . preg_quote(REDIRECT_BEGIN, '/') . '(.*?)' . preg_quote(REDIRECT_END, '/') . '/s', $ht, $m)) {
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^# from: (\S+) to: (\S+)$/', trim($line), $r)) $out[] = ['from' => $r[1], 'to' => $r[2]];
        }
    }
    return $out;
}

function set_redirects(array $list): void {
    $file = SITE_ROOT . '/.htaccess';
    $ht = (string)@file_get_contents($file);
    $block = REDIRECT_BEGIN . "\n";
    foreach ($list as $r) {
        $from = trim($r['from'], '/');
        $block .= "# from: /$from to: {$r['to']}\n";
        $block .= 'RewriteRule ^' . preg_quote($from, '') . '/?$ ' . $r['to'] . " [R=301,L,NC]\n";
    }
    $block .= REDIRECT_END;
    if (str_contains($ht, REDIRECT_BEGIN)) {
        $ht = preg_replace('/' . preg_quote(REDIRECT_BEGIN, '/') . '.*?' . preg_quote(REDIRECT_END, '/') . '/s', str_replace('$', '\$', $block), $ht);
    } else {
        $ht = preg_replace('/(RewriteRule \^ https:.*?\n)/', "$1\n$block\n", $ht, 1, $c);
        if (!$c) $ht .= "\n$block\n";
    }
    @copy($file, DATA_DIR . '/backups/htaccess-' . date('Ymd-His') . '.txt');
    file_put_contents($file, $ht, LOCK_EX);
}

function add_redirect(string $from, string $to): string {
    $from = '/' . trim(parse_url($from, PHP_URL_PATH) ?: $from, '/');
    if (!preg_match('#^/[\w\-./]+$#', $from) || $from === '/') return 'Enter the old address as a path, for example /old-page.html';
    if (!preg_match('#^(/[\w\-./]*|https://[^\s]+)$#', $to)) return 'Enter the new address as a path such as /projects.html or a full https:// link.';
    if (is_file(SITE_ROOT . $from)) return "$from is a live page. Rename or delete it before redirecting it.";
    $list = array_values(array_filter(get_redirects(), fn($r) => $r['from'] !== $from));
    $list[] = ['from' => $from, 'to' => $to];
    set_redirects($list);
    audit('redirect', "$from -> $to");
    return '';
}
function remove_redirect(string $from): void {
    set_redirects(array_values(array_filter(get_redirects(), fn($r) => $r['from'] !== $from)));
    audit('redirect removed', $from);
}

/** Change a page's address: rename the file, update links on every page, add a 301 redirect. */
function rename_page(string $page, string $newSlug): array {
    if (!valid_page($page) || in_array($page, array_merge(['index.html'], SYSTEM_PAGES), true)) return ['ok' => false, 'error' => 'This page address cannot be changed.'];
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(preg_replace('/\.html$/', '', $newSlug))), '-');
    if ($slug === '' || strlen($slug) > 70) return ['ok' => false, 'error' => 'Use letters, numbers and dashes, for example open-plots-tirupati.'];
    $new = $slug . '.html';
    if (is_file(page_path($new))) return ['ok' => false, 'error' => "$new already exists."];
    backup_page($page);
    foreach (site_pages() as $p) {
        $src = (string)file_get_contents(page_path($p));
        $out = preg_replace('/((?:href|action)=")' . preg_quote($page, '/') . '(?=["#?])/', '$1' . $new, $src);
        $out = str_replace(site_url($page), site_url($new), $out);
        if ($out !== $src) { if ($p !== $page) backup_page($p); file_put_contents(page_path($p), $out, LOCK_EX); }
    }
    rename(page_path($page), page_path($new));
    $old = '/' . $page;
    $list = array_values(array_filter(get_redirects(), fn($r) => $r['from'] !== $old && $r['from'] !== '/' . $new));
    foreach ($list as &$r) if ($r['to'] === $old) $r['to'] = '/' . $new;   // keep older redirects pointing at the live page
    unset($r);
    $list[] = ['from' => $old, 'to' => '/' . $new];
    $list[] = ['from' => '/' . basename($page, '.html'), 'to' => '/' . $new];
    set_redirects($list);
    write_sitemap();
    audit('rename page', "$page -> $new");
    return ['ok' => true, 'page' => $new];
}

/* ---------- SEO audit ---------- */
function audit_page(string $page): array {
    $doc = load_page($page);
    $issues = [];
    $add = function (string $level, string $msg, string $fix) use (&$issues) { $issues[] = compact('level', 'msg', 'fix'); };
    $title = trim((string)$doc->querySelector('title')?->textContent);
    $desc = (string)meta_el($doc, 'name', 'description')?->getAttribute('content');
    $tl = mb_strlen($title); $dl = mb_strlen($desc);
    $system = in_array($page, SYSTEM_PAGES, true);
    if ($tl === 0) $add('error', 'Missing meta title.', 'Add a title of 30–60 characters with the main keyword, e.g. "Open Plots in Tirupati".');
    elseif ($tl < 30) $add('warn', "Meta title is short ($tl characters).", 'Aim for 30–60 characters and include a location keyword such as Tirupati.');
    elseif ($tl > 65) $add('warn', "Meta title is long ($tl characters) and may be cut off in Google.", 'Shorten it to about 60 characters.');
    if ($dl === 0) $add('error', 'Missing meta description.', 'Write 120–160 characters that describe the page and invite a click.');
    elseif ($dl < 70) $add('warn', "Meta description is short ($dl characters).", 'Aim for 120–160 characters.');
    elseif ($dl > 165) $add('warn', "Meta description is long ($dl characters).", 'Trim it to under 160 characters.');
    $h1s = $doc->querySelectorAll('main h1');
    if (count($h1s) === 0) $add('error', 'No H1 heading on the page.', 'Each page needs one H1 that says what the page is about.');
    elseif (count($h1s) > 1) $add('warn', count($h1s) . ' H1 headings on one page.', 'Keep a single H1 and change the others to H2.');
    $prev = 1;
    foreach ($doc->querySelectorAll('main h1, main h2, main h3, main h4') as $hEl) {
        $lvl = (int)substr($hEl->localName, 1);
        if ($lvl > $prev + 1) { $add('info', 'Heading level skipped (H' . $prev . ' to H' . $lvl . ': "' . mb_strimwidth(trim($hEl->textContent), 0, 40, '…') . '").', 'Use headings in order (H1 → H2 → H3) for clearer structure.'); break; }
        $prev = $lvl;
    }
    $missingAlt = 0; $bigImgs = [];
    foreach ($doc->querySelectorAll('main img') as $img) {
        $src = (string)$img->getAttribute('src');
        if (str_starts_with($src, 'data:')) continue;
        if (!$img->hasAttribute('alt')) $missingAlt++;
        elseif (trim((string)$img->getAttribute('alt')) === '' && !$img->closest('[aria-hidden="true"]') && !$img->closest('.phero__bg, .hero')) $missingAlt++;
        $path = SITE_ROOT . '/' . strtok($src, '?');
        if (!str_starts_with($src, 'http') && is_file($path) && filesize($path) > 450 * 1024) $bigImgs[] = basename($src) . ' (' . round(filesize($path) / 1024) . ' KB)';
        if (!str_starts_with($src, 'http') && !is_file($path)) $add('error', 'Broken image: ' . $src, 'Replace the image in the page editor.');
    }
    if ($missingAlt) $add('warn', "$missingAlt image" . ($missingAlt > 1 ? 's have' : ' has') . ' no alt text.', 'Describe each image in a few words (e.g. "Entrance gate at Orchids Emerald"). Edit them under SEO → Images.');
    if ($bigImgs) $add('info', 'Large images slow the page: ' . implode(', ', array_slice($bigImgs, 0, 4)), 'Upload a smaller version (under 400 KB) in the Media library; uploads are resized automatically.');
    if (!$doc->querySelector('link[rel="canonical"]')) $add('warn', 'No canonical link.', 'Add a canonical tag so Google knows the main address of the page.');
    if (!$system && page_is_noindex($page)) $add('warn', 'This page is hidden from Google (noindex).', 'Untick "Hide from search engines" if it should appear in search results.');
    foreach ($doc->querySelectorAll('a[href]') as $a) {
        $href = (string)$a->getAttribute('href');
        if (preg_match('/^([a-z0-9-]+\.html)(?:[#?]|$)/', $href, $m) && !is_file(SITE_ROOT . '/' . $m[1])) { $add('error', "Broken link to $m[1].", 'Fix the link in the page editor or add a redirect under SEO → Redirects.'); break; }
    }
    $words = str_word_count(strip_tags((string)$doc->querySelector('main')?->textContent));
    if (!$system && $words < 250) $add('info', "Only about $words words of text.", 'Pages with more helpful text (300+ words) tend to rank better.');
    foreach ($doc->querySelectorAll('script[type="application/ld+json"]') as $ld) {
        json_decode($ld->textContent);
        if (json_last_error()) { $add('error', 'Structured data (JSON-LD) is invalid.', 'Ask your developer to fix the schema markup.'); break; }
    }
    $score = 100;
    foreach ($issues as $i) $score -= ['error' => 18, 'warn' => 8, 'info' => 3][$i['level']];
    return ['page' => $page, 'title' => $title, 'score' => max(0, $score), 'issues' => $issues, 'noindex' => page_is_noindex($page), 'words' => $words];
}

function site_seo_checks(): array {
    $out = [];
    $robots = (string)@file_get_contents(SITE_ROOT . '/robots.txt');
    $out[] = ['ok' => $robots !== '' && !preg_match('/Disallow:\s*\/\s*$/m', $robots), 'label' => 'robots.txt allows search engines', 'fix' => 'robots.txt should not contain "Disallow: /".'];
    $out[] = ['ok' => str_contains($robots, 'Sitemap:'), 'label' => 'robots.txt points to the sitemap', 'fix' => 'Add "Sitemap: ' . site_url('sitemap.xml') . '" to robots.txt.'];
    $sm = (string)@file_get_contents(SITE_ROOT . '/sitemap.xml');
    $out[] = ['ok' => substr_count($sm, '<loc>') > 0, 'label' => 'sitemap.xml lists ' . substr_count($sm, '<loc>') . ' pages', 'fix' => 'Rebuild the sitemap from the SEO page.'];
    $titles = [];
    foreach (site_pages() as $p) {
        if (in_array($p, SYSTEM_PAGES, true)) continue;
        if (preg_match('/<title>(.*?)<\/title>/s', (string)file_get_contents(page_path($p), false, null, 0, 4000), $m)) $titles[trim($m[1])][] = $p;
    }
    $dupes = array_filter($titles, fn($v) => count($v) > 1);
    $out[] = ['ok' => !$dupes, 'label' => $dupes ? 'Duplicate titles: ' . implode('; ', array_map(fn($v) => implode(', ', $v), $dupes)) : 'Every page has a unique title', 'fix' => 'Give each page its own title.'];
    $out[] = ['ok' => str_starts_with((string)setting('site_url'), 'https://'), 'label' => 'Site address uses HTTPS', 'fix' => 'Set the site address in Settings to https://…'];
    return $out;
}
