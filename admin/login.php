<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
admin_headers();
start_session();
if (user_count() === 0) { header('Location: setup.php'); exit; }

$next = (string)($_GET['next'] ?? $_POST['next'] ?? 'index.php');
if (!preg_match('#^(/[\w\-./]*admin/)?[\w\-]+\.php(\?[\w=&%.\-]*)?$#', $next)) $next = 'index.php';
if (is_logged_in()) { header('Location: ' . $next); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $err = attempt_login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
    if ($err === '') { header('Location: ' . $next); exit; }
    usleep(400000);
}
auth_page('Sign in', function () use ($err, $next) { ?>
  <h1>Sign in to the website admin</h1>
  <?php if (isset($_GET['out'])): ?><div class="note note--ok">You have signed out.</div><?php endif; ?>
  <?php if ($err): ?><div class="note note--err" role="alert"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="form">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= h($next) ?>">
    <div class="field"><label for="u">Username</label><input id="u" name="username" type="text" required autocomplete="username" autofocus></div>
    <div class="field"><label for="p">Password</label><input id="p" name="password" type="password" required autocomplete="current-password"></div>
    <button class="btn btn--primary" type="submit">Sign in</button>
  </form>
  <p class="hint">Forgot your password? Ask another admin to reset it in Settings, or your developer.</p>
<?php });
