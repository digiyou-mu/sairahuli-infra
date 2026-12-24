<?php
/**
 * Page editing engine (needs PHP 8.4+ for the HTML5 parser, Dom\HTMLDocument).
 *
 * A page is parsed and every editable piece gets a stable id from its position:
 *   m12  text or image inside <main>         (this page only)
 *   x7   text or image in the header/footer  (can be applied to every page)
 *   s3   a top-level section of <main>       (move / hide)
 * The same walk runs when the editor is drawn and when changes are saved, so ids
 * always point at the same element as long as the file has not changed in between
 * (checked with a hash).
 */
declare(strict_types=1);
defined('SRI') || exit;

const SKIP_TAGS   = ['script', 'style', 'noscript', 'template', 'svg', 'select', 'option', 'textarea', 'input', 'iframe', 'video', 'audio', 'canvas', 'head'];
const INLINE_OK   = ['em', 'strong', 'b', 'i', 'br', 'small', 'wbr', 'sup', 'sub', 'span', 'u', 'mark'];
const TEXT_PARENT = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'a', 'button', 'figcaption', 'td', 'th', 'dt', 'dd', 'label', 'blockquote',
                     'small', 'span', 'b', 'strong', 'em', 'summary', 'caption', 'legend', 'div', 'cite', 'q', 'time', 'address', 'i', 'mark', 'u', 'figure', 'section', 'article', 'header', 'footer', 'nav', 'aside'];

/** Child elements of a node (PHP 8.4 has no ->children yet). */
function kids(Dom\Node $n): array {
    $out = [];
    foreach ($n->childNodes as $c) if ($c instanceof Dom\Element) $out[] = $c;
    return $out;
}

function page_path(string $page): string { return SITE_ROOT . '/' . $page; }

function load_page(string $page): Dom\HTMLDocument {
    return Dom\HTMLDocument::createFromString((string)file_get_contents(page_path($page)), LIBXML_NOERROR | LIBXML_COMPACT);
}
function page_hash(string $page): string { return sha1_file(page_path($page)) ?: ''; }

function is_skipped(Dom\Element $el): bool {
    $t = strtolower($el->localName);
    if (in_array($t, SKIP_TAGS, true)) return true;
    $cls = ' ' . (string)$el->getAttribute('class') . ' ';
    return str_contains($cls, ' hp ') || str_contains($cls, ' lb ') || $el->hasAttribute('data-cms-ignore');
}

function has_direct_text(Dom\Element $el): bool {
    foreach ($el->childNodes as $n) if ($n instanceof Dom\Text && trim($n->data) !== '') return true;
    return false;
}

/** True when the element holds only text and simple inline formatting (safe to edit as rich text). */
function is_rich_simple(Dom\Element $el): bool {
    foreach ($el->childNodes as $n) {
        if ($n instanceof Dom\Element) {
            if (!in_array(strtolower($n->localName), INLINE_OK, true)) return false;
            if (!is_rich_simple($n)) return false;
        }
    }
    return true;
}

/**
 * Walk the page and return every editable unit.
 * @return array<string,array{type:string,el:Dom\Element,node?:Dom\Text,region:string}>
 */
function page_units(Dom\HTMLDocument $doc): array {
    $units = [];
    $count = ['m' => 0, 'x' => 0];
    $main = $doc->querySelector('main');
    $walk = function (Dom\Element $el, string $region) use (&$walk, &$units, &$count, $main) {
        foreach (kids($el) as $c) {
            if (is_skipped($c)) continue;
            $r = ($main && ($c === $main || $main->contains($c))) ? 'm' : $region;
            $tag = strtolower($c->localName);
            if ($tag === 'img') {
                if (!str_starts_with((string)$c->getAttribute('src'), 'data:')) $units[$r . $count[$r]++] = ['type' => 'img', 'el' => $c, 'region' => $r];
                continue;
            }
            if (in_array($tag, TEXT_PARENT, true) && has_direct_text($c)) {
                if (is_rich_simple($c)) {
                    $units[$r . $count[$r]++] = ['type' => 'html', 'el' => $c, 'region' => $r];
                    continue;           // its inline children belong to this unit
                }
                foreach ($c->childNodes as $n) {
                    if ($n instanceof Dom\Text && trim($n->data) !== '') $units[$r . $count[$r]++] = ['type' => 'text', 'el' => $c, 'node' => $n, 'region' => $r];
                }
            }
            $walk($c, $r);
        }
    };
    if ($doc->body) $walk($doc->body, 'x');
    return $units;
}

/** Top-level blocks of <main> that can be moved or hidden. */
function page_sections(Dom\HTMLDocument $doc): array {
    $out = []; $i = 0;
    $main = $doc->querySelector('main');
    if (!$main) return $out;
    foreach (kids($main) as $c) {
        if (strtolower($c->localName) === 'script') continue;
        $out['s' . $i++] = $c;
    }
    return $out;
}

function section_label(Dom\Element $el): string {
    foreach (['h1', 'h2', '.eyebrow', 'h3', 'p'] as $sel) {
        $h = $el->querySelector($sel);
        if ($h && trim($h->textContent) !== '') return mb_strimwidth(trim(preg_replace('/\s+/', ' ', $h->textContent)), 0, 70, '…');
    }
    $cls = trim((string)$el->getAttribute('class'));
    return $cls !== '' ? ucfirst(explode(' ', $cls)[0]) . ' block' : ucfirst(strtolower($el->localName));
}

function unit_value(array $u): array {
    return match ($u['type']) {
        'img'  => ['src' => (string)$u['el']->getAttribute('src'), 'alt' => (string)$u['el']->getAttribute('alt')],
        'text' => ['text' => $u['node']->data],
        'html' => ['html' => $u['el']->innerHTML],
    };
}

/** Keep only plain text and simple inline formatting from editor input. */
function sanitize_inline(string $html): string {
    $doc = Dom\HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
    $out = function (Dom\Node $n) use (&$out): string {
        $s = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof Dom\Text) { $s .= htmlspecialchars($c->data, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'); continue; }
            if (!$c instanceof Dom\Element) continue;
            $t = strtolower($c->localName);
            if (in_array($t, ['script', 'style', 'iframe', 'object'], true)) continue;
            if ($t === 'br' || $t === 'wbr') { $s .= "<$t>"; continue; }
            if ($t === 'div' || $t === 'p') { $inner = $out($c); $s .= ($s !== '' && $inner !== '' ? '<br>' : '') . $inner; continue; }
            if (!in_array($t, INLINE_OK, true)) { $s .= $out($c); continue; }
            if ($t === 'b') $t = 'strong';
            if ($t === 'i') $t = 'em';
            $cls = in_array($t, ['span', 'small'], true) ? preg_replace('/[^\w\- ]/', '', (string)$c->getAttribute('class')) : '';
            $extra = ($t === 'span' && $c->hasAttribute('data-year')) ? ' data-year' : '';
            $s .= "<$t" . ($cls !== '' ? ' class="' . $cls . '"' : '') . $extra . '>' . $out($c) . "</$t>";
        }
        return $s;
    };
    $res = $out($doc->body);
    return preg_replace('/(<br>)+$/', '', trim($res));
}

function safe_href(string $href): ?string {
    $href = trim($href);
    if ($href === '' || preg_match('/^\s*(javascript|data|vbscript):/i', $href)) return null;
    return mb_substr($href, 0, 500);
}
function safe_img_src(string $src): ?string {
    $src = trim($src);
    if (preg_match('#^assets/img/[\w\-/.]+\.(jpe?g|png|webp|gif|svg|avif)$#i', $src) && !str_contains($src, '..') && is_file(SITE_ROOT . '/' . $src)) return $src;
    if (preg_match('#^https://[\w.\-]+/[^\s"<>]+$#', $src)) return $src;
    return null;
}

/** Apply one change to a unit. Returns an error message or ''. */
function apply_unit_change(array $u, array $c): string {
    switch ($u['type']) {
        case 'img':
            if (isset($c['src'])) {
                $src = safe_img_src((string)$c['src']);
                if ($src === null) return 'That image path is not allowed.';
                $u['el']->setAttribute('src', $src);
                foreach (['srcset', 'sizes'] as $a) $u['el']->removeAttribute($a);
            }
            if (isset($c['alt'])) $u['el']->setAttribute('alt', mb_substr(trim((string)$c['alt']), 0, 250));
            break;
        case 'text':
            if (isset($c['text'])) {
                $t = preg_replace('/\s+/u', ' ', (string)$c['text']);
                $orig = $u['node']->data;
                // keep the original leading/trailing spacing so layout does not shift
                preg_match('/^\s*/u', $orig, $lead); preg_match('/\s*$/u', $orig, $trail);
                $u['node']->data = $lead[0] . trim($t) . $trail[0];
            }
            break;
        case 'html':
            if (isset($c['html'])) {
                $clean = sanitize_inline((string)$c['html']);
                if (trim(strip_tags($clean)) === '' && !$u['el']->hasAttribute('data-cms-allow-empty')) return 'Text cannot be empty. Hide the section instead.';
                $u['el']->innerHTML = $clean;
            }
            break;
    }
    if (isset($c['href'])) {
        $a = strtolower($u['el']->localName) === 'a' ? $u['el'] : $u['el']->closest('a');
        if ($a) {
            $href = safe_href((string)$c['href']);
            if ($href === null) return 'That link is not allowed.';
            $a->setAttribute('href', $href);
        }
    }
    return '';
}

function backup_page(string $page): void {
    $dir = DATA_DIR . '/backups/' . basename($page, '.html');
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @copy(page_path($page), $dir . '/' . date('Ymd-His') . '.html');
    $files = glob($dir . '/*.html') ?: [];
    rsort($files);
    foreach (array_slice($files, 40) as $old) @unlink($old);
}

function save_doc(string $page, Dom\HTMLDocument $doc): void {
    backup_page($page);
    $html = $doc->saveHtml();
    $html = preg_replace('/^<!DOCTYPE html>/i', '<!doctype html>', $html);
    file_put_contents(page_path($page), $html, LOCK_EX);
}

/**
 * Save editor changes.
 * @param array $changes   [{id, text|html|src|alt|href}]
 * @param array $sections  {order: [s-ids], hidden: [s-ids]} or []
 * @return array{ok:bool,error?:string,shared?:int}
 */
function save_page_changes(string $page, string $hash, array $changes, array $sections = [], bool $applyShared = true): array {
    if (!valid_page($page)) return ['ok' => false, 'error' => 'Unknown page.'];
    if ($hash !== '' && !hash_equals(page_hash($page), $hash)) return ['ok' => false, 'error' => 'This page was changed somewhere else since you opened it. Reload the editor to get the latest version.', 'conflict' => true];
    $doc = load_page($page);
    $units = page_units($doc);
    $shared = [];
    foreach ($changes as $c) {
        $id = (string)($c['id'] ?? '');
        if (!isset($units[$id])) return ['ok' => false, 'error' => "Element $id was not found. Reload the editor."];
        $before = unit_value($units[$id]);
        if ($err = apply_unit_change($units[$id], $c)) return ['ok' => false, 'error' => $err];
        if ($units[$id]['region'] === 'x') $shared[] = [$id, $before, $c];
    }
    if ($sections) {
        $secs = page_sections($doc);
        $main = $doc->querySelector('main');
        foreach ($secs as $sid => $el) {
            if (in_array($sid, $sections['hidden'] ?? [], true)) $el->setAttribute('hidden', '');
            elseif ($el->hasAttribute('hidden')) $el->removeAttribute('hidden');
        }
        $order = array_values(array_filter($sections['order'] ?? [], fn($s) => isset($secs[$s])));
        if ($order && count($order) === count($secs)) {
            $tail = [];
            foreach (kids($main) as $c) if (strtolower($c->localName) === 'script') $tail[] = $c;
            foreach ($order as $sid) { $main->append("\n    "); $main->append($secs[$sid]); }
            foreach ($tail as $t) { $main->append("\n    "); $main->append($t); }
            $main->append("\n  ");
        }
    }
    save_doc($page, $doc);
    $n = 0;
    if ($applyShared && $shared) {
        foreach (site_pages() as $other) {
            if ($other === $page) continue;
            $d2 = load_page($other); $u2 = page_units($d2); $changed = false;
            foreach ($shared as [$id, $before, $c]) {
                if (isset($u2[$id]) && unit_value($u2[$id]) == $before) {
                    if (apply_unit_change($u2[$id], $c) === '') $changed = true;
                }
            }
            if ($changed) { save_doc($other, $d2); $n++; }
        }
    }
    audit('edit page', $page . ' (' . count($changes) . ' changes' . ($sections ? ', sections' : '') . ($n ? ", header/footer on $n other pages" : '') . ')');
    return ['ok' => true, 'shared' => $n, 'hash' => page_hash($page)];
}

/** Build the HTML shown inside the editor frame: scripts removed, ids marked, editor tools added. */
function render_editor_frame(string $page): string {
    $doc = load_page($page);
    $units = page_units($doc);
    $secs = page_sections($doc);
    foreach ($doc->querySelectorAll('script') as $s) $s->remove();
    foreach ($units as $id => $u) {
        if ($u['type'] === 'text') {
            $span = $doc->createElement('span');
            $span->setAttribute('data-cms', $id);
            $span->setAttribute('data-cms-type', 'text');
            $u['node']->parentNode->replaceChild($span, $u['node']);
            $span->append($u['node']);
        } else {
            $u['el']->setAttribute('data-cms', $id);
            $u['el']->setAttribute('data-cms-type', $u['type']);
        }
        $a = strtolower($u['el']->localName) === 'a' ? $u['el'] : $u['el']->closest('a');
        if ($a && $u['type'] !== 'img') {
            $target = $u['type'] === 'text' ? $doc->querySelector('[data-cms="' . $id . '"]') : $u['el'];
            $target?->setAttribute('data-cms-href', (string)$a->getAttribute('href'));
        }
    }
    foreach ($secs as $sid => $el) {
        $el->setAttribute('data-cms-sec', $sid);
        $el->setAttribute('data-cms-label', section_label($el));
        if ($el->hasAttribute('hidden')) { $el->removeAttribute('hidden'); $el->setAttribute('data-cms-hidden', ''); }
    }
    $head = $doc->head;
    foreach ($doc->querySelectorAll('base') as $b) $b->remove();
    $base = $doc->createElement('base'); $base->setAttribute('href', '../');
    $head->prepend($base);
    $css = $doc->createElement('link'); $css->setAttribute('rel', 'stylesheet'); $css->setAttribute('href', 'admin/assets/editor-frame.css?v=' . @filemtime(SITE_ROOT . '/admin/assets/editor-frame.css'));
    $head->append($css);
    $js = $doc->createElement('script'); $js->setAttribute('src', 'admin/assets/editor-frame.js?v=' . @filemtime(SITE_ROOT . '/admin/assets/editor-frame.js'));
    $doc->body->append($js);
    $doc->body->setAttribute('data-cms-page', $page);
    return $doc->saveHtml();
}
