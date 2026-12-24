<?php
/** Analytics queries over the first-party events table and the leads table. */
declare(strict_types=1);
defined('SRI') || exit;

function range_days(): int {
    $d = (int)($_GET['days'] ?? 30);
    return in_array($d, [7, 30, 90, 365], true) ? $d : 30;
}

function stats(int $days): array {
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $prevFrom = date('Y-m-d', strtotime('-' . (2 * $days - 1) . ' days'));
    $q = function (string $sql, array $a = []) { $st = db()->prepare($sql); $st->execute($a); return $st; };
    $one = fn(string $sql, array $a = []) => (int)$q($sql, $a)->fetchColumn();

    $visitors = $one("SELECT COUNT(DISTINCT day||visitor) FROM events WHERE type='pageview' AND day >= ?", [$from]);
    $views    = $one("SELECT COUNT(*) FROM events WHERE type='pageview' AND day >= ?", [$from]);
    $starts   = $one("SELECT COUNT(DISTINCT day||visitor) FROM events WHERE type='form_start' AND day >= ?", [$from]);
    $clicks   = $one("SELECT COUNT(*) FROM events WHERE type='click' AND day >= ?", [$from]);
    $leads    = $one("SELECT COUNT(*) FROM leads WHERE substr(created_at,1,10) >= ?", [$from]);
    $pVisitors = $one("SELECT COUNT(DISTINCT day||visitor) FROM events WHERE type='pageview' AND day >= ? AND day < ?", [$prevFrom, $from]);
    $pViews    = $one("SELECT COUNT(*) FROM events WHERE type='pageview' AND day >= ? AND day < ?", [$prevFrom, $from]);
    $pLeads    = $one("SELECT COUNT(*) FROM leads WHERE substr(created_at,1,10) >= ? AND substr(created_at,1,10) < ?", [$prevFrom, $from]);

    // daily series
    $labels = []; $sv = []; $sp = []; $sl = [];
    $byDayV = $q("SELECT day, COUNT(DISTINCT visitor) v, COUNT(*) p FROM events WHERE type='pageview' AND day >= ? GROUP BY day", [$from])->fetchAll(PDO::FETCH_UNIQUE);
    $byDayL = $q("SELECT substr(created_at,1,10) d, COUNT(*) n FROM leads WHERE substr(created_at,1,10) >= ? GROUP BY d", [$from])->fetchAll(PDO::FETCH_KEY_PAIR);
    $group = $days > 90 ? 'month' : 'day';
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $k = $group === 'month' ? substr($d, 0, 7) : $d;
        if (!isset($labels[$k])) { $labels[$k] = $group === 'month' ? date('M y', strtotime($d)) : date('j M', strtotime($d)); $sv[$k] = $sp[$k] = $sl[$k] = 0; }
        $sv[$k] += (int)($byDayV[$d]['v'] ?? 0); $sp[$k] += (int)($byDayV[$d]['p'] ?? 0); $sl[$k] += (int)($byDayL[$d] ?? 0);
    }

    $top = fn(string $sql) => $q($sql, [$from])->fetchAll();
    return [
        'days' => $days, 'visitors' => $visitors, 'views' => $views, 'leads' => $leads, 'clicks' => $clicks, 'starts' => $starts,
        'conv' => $visitors ? min(100, round($leads / $visitors * 100, 1)) : 0,
        'form_conv' => $starts ? round(min($leads, $starts) / $starts * 100) : 0,
        'prev' => ['visitors' => $pVisitors, 'views' => $pViews, 'leads' => $pLeads],
        'series' => ['labels' => array_values($labels), 'visitors' => array_values($sv), 'views' => array_values($sp), 'leads' => array_values($sl)],
        'pages'    => $top("SELECT path, COUNT(*) views, COUNT(DISTINCT day||visitor) visitors FROM events WHERE type='pageview' AND day >= ? GROUP BY path ORDER BY views DESC LIMIT 15"),
        'refs'     => $top("SELECT COALESCE(NULLIF(utm_source,''), NULLIF(ref_host,''), 'Direct / unknown') src, COUNT(DISTINCT day||visitor) visitors FROM events WHERE type='pageview' AND day >= ? GROUP BY src ORDER BY visitors DESC LIMIT 12"),
        'devices'  => $top("SELECT device, COUNT(DISTINCT day||visitor) visitors FROM events WHERE type='pageview' AND day >= ? GROUP BY device ORDER BY visitors DESC"),
        'click_kinds' => $top("SELECT CASE WHEN instr(label, ':') > 0 THEN substr(label, 1, instr(label, ':') - 1) ELSE label END kind, COUNT(*) n FROM events WHERE type='click' AND day >= ? GROUP BY kind ORDER BY n DESC"),
        'click_top' => $top("SELECT label, path, COUNT(*) n FROM events WHERE type='click' AND day >= ? GROUP BY label, path ORDER BY n DESC LIMIT 15"),
        'lead_projects' => $top("SELECT project, COUNT(*) n FROM leads WHERE substr(created_at,1,10) >= ? GROUP BY project ORDER BY n DESC"),
        'lead_pages' => $top("SELECT COALESCE(NULLIF(page,''),'-') page, COUNT(*) n FROM leads WHERE substr(created_at,1,10) >= ? GROUP BY page ORDER BY n DESC LIMIT 10"),
        'lead_sources' => $top("SELECT COALESCE(NULLIF(lead_source,''), 'Direct Website') src, COUNT(*) n FROM leads WHERE substr(created_at,1,10) >= ? GROUP BY src ORDER BY n DESC"),
    ];
}

function delta(int $now, int $prev): string {
    if ($prev === 0) return $now ? '<span class="up">New</span> vs previous period' : 'No change';
    $p = round(($now - $prev) / $prev * 100);
    return '<span class="' . ($p >= 0 ? 'up' : 'down') . '">' . ($p >= 0 ? '▲ ' : '▼ ') . abs($p) . '%</span> vs previous period';
}
