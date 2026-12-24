<?php
/** Shared admin page frame: sidebar navigation, top bar and footer scripts. */
declare(strict_types=1);
defined('SRI') || exit;

const ADMIN_NAV = [
    'index'     => ['Overview', 'M3 13h8V3H3zm10 8h8V11h-8zM3 21h8v-6H3zm10-18v6h8V3z'],
    'leads'     => ['Leads', 'M16 11a4 4 0 1 0-8 0 4 4 0 0 0 8 0zM4 21a8 8 0 0 1 16 0'],
    'pages'     => ['Pages & content', 'M4 4h16v16H4zM4 9h16M9 9v11'],
    'media'     => ['Media library', 'M4 5h16v14H4zM4 15l5-5 4 4 3-3 4 4M15 9h.01'],
    'seo'       => ['SEO', 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM21 21l-5-5'],
    'analytics' => ['Analytics', 'M4 20V10M10 20V4M16 20v-7M22 20H2'],
    'health'    => ['Site health', 'M3 12h4l3-8 4 16 3-8h4'],
    'settings'  => ['Settings', 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z'],
];

function icon(string $d, int $size = 20): string {
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
}

function admin_head(string $title, string $active, string $bodyClass = ''): void {
    $newLeads = 0;
    try { $newLeads = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status = 'New'")->fetchColumn(); } catch (Throwable) {}
    $v = @filemtime(SITE_ROOT . '/admin/assets/admin.css');
    ?><!doctype html>
<html lang="en-IN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="csrf" content="<?= h(csrf_token()) ?>">
  <title><?= h($title) ?> · SRI Admin</title>
  <link rel="icon" href="../assets/img/favicon.png">
  <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Google+Sans+Flex:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css?v=<?= $v ?>">
</head>
<body class="<?= h($bodyClass) ?>">
<a class="skip" href="#content">Skip to content</a>
<div class="shell">
  <aside class="side" id="side">
    <a class="side__brand" href="index.php"><img src="../assets/img/favicon.png" alt=""><span><b>Sai Rahuli Infra</b><small>Website admin</small></span></a>
    <nav class="side__nav" aria-label="Admin">
      <?php foreach (ADMIN_NAV as $k => [$label, $d]): ?>
        <a href="<?= $k ?>.php"<?= $k === $active ? ' aria-current="page"' : '' ?>><?= icon($d) ?><span><?= h($label) ?></span><?php if ($k === 'leads' && $newLeads): ?><em class="badge"><?= $newLeads ?></em><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="side__foot">
      <a href="../" target="_blank" rel="noopener"><?= icon('M14 3h7v7M10 14 21 3M21 14v7H3V3h7') ?><span>View website</span></a>
      <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit"><?= icon('M9 21H5V3h4M16 17l5-5-5-5M21 12H9') ?><span>Sign out (<?= h($_SESSION['user'] ?? '') ?>)</span></button></form>
    </div>
  </aside>
  <div class="main">
    <header class="top">
      <button class="top__menu" type="button" aria-controls="side" aria-expanded="false" data-menu><?= icon('M3 6h18M3 12h18M3 18h18', 22) ?><span class="sr">Menu</span></button>
      <h1><?= h($title) ?></h1>
      <div class="top__actions" id="top-actions"></div>
    </header>
    <main id="content" class="content">
<?php
}

function admin_foot(array $scripts = []): void {
    $v = @filemtime(SITE_ROOT . '/admin/assets/admin.js');
    ?>
    </main>
  </div>
</div>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script src="assets/admin.js?v=<?= $v ?>"></script>
<?php foreach ($scripts as $s): ?><script src="assets/<?= h($s) ?>?v=<?= @filemtime(SITE_ROOT . '/admin/assets/' . $s) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/** Simple standalone page (login, setup). */
function auth_page(string $title, callable $body): void {
    $v = @filemtime(SITE_ROOT . '/admin/assets/admin.css');
    ?><!doctype html>
<html lang="en-IN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> · SRI Admin</title><link rel="icon" href="../assets/img/favicon.png">
<link href="https://fonts.googleapis.com/css2?family=Google+Sans+Flex:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/admin.css?v=<?= $v ?>"></head>
<body class="auth"><main class="auth__card"><img class="auth__logo" src="../assets/img/favicon.png" alt=""><?php $body(); ?></main></body></html>
<?php
}
