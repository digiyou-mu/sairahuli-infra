<?php
/** First-run setup: create the first admin account (needs the one-time setup code). */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/admin_layout.php';
admin_headers();
start_session();

if (user_count() > 0) { header('Location: login.php'); exit; }
if (PHP_VERSION_ID < 80400) {
    auth_page('Setup', function () { ?>
      <h1>PHP 8.4 or newer is needed</h1>
      <p>This server runs PHP <?= h(PHP_VERSION) ?>. In Hostinger hPanel open <b>Advanced → PHP Configuration</b>, choose <b>PHP 8.4</b> (or newer), save, and reload this page.</p>
    <?php });
    exit;
}
$code = setup_code();
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $user = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    $email = trim((string)($_POST['email'] ?? ''));
    if (login_locked()) $err = 'Too many attempts. Please wait 15 minutes.';
    elseif (!hash_equals($code, strtoupper(trim((string)($_POST['code'] ?? ''))))) {
        db()->prepare('INSERT INTO login_attempts (ip, ts) VALUES (?, ?)')->execute([client_ip(), time()]);
        $err = 'The setup code is not correct.';
    }
    elseif (!preg_match('/^[\w.\-@]{3,40}$/', $user)) $err = 'Choose a username of 3–40 letters or numbers.';
    elseif ($p = password_problem($pass)) $err = $p;
    elseif ($pass !== ($_POST['password2'] ?? '')) $err = 'The two passwords do not match.';
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Enter the email address that should receive new leads.';
    else {
        db()->prepare('INSERT INTO users (username, hash, created_at) VALUES (?,?,?)')->execute([$user, password_hash($pass, PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
        save_settings(['lead_emails' => [$email]]);
        @unlink(DATA_DIR . '/SETUP-CODE.txt');
        attempt_login($user, $pass);
        audit('setup', 'first admin created');
        header('Location: index.php?welcome=1'); exit;
    }
}
auth_page('Set up the admin', function () use ($err) { ?>
  <h1>Set up your admin account</h1>
  <p class="muted">Find the setup code in <code>_data/SETUP-CODE.txt</code> using the Hostinger File Manager. It is only needed once.</p>
  <?php if ($err): ?><div class="note note--err" role="alert"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="form" autocomplete="off">
    <?= csrf_field() ?>
    <div class="field"><label for="code">Setup code</label><input id="code" name="code" type="text" required autocomplete="off" spellcheck="false"></div>
    <div class="field"><label for="u">Username</label><input id="u" name="username" type="text" required value="<?= h($_POST['username'] ?? 'admin') ?>"></div>
    <div class="field"><label for="p">Password</label><input id="p" name="password" type="password" required minlength="10" autocomplete="new-password"><small>At least 10 characters, with letters and numbers.</small></div>
    <div class="field"><label for="p2">Repeat password</label><input id="p2" name="password2" type="password" required autocomplete="new-password"></div>
    <div class="field"><label for="e">Send new leads to</label><input id="e" name="email" type="email" required value="<?= h($_POST['email'] ?? '') ?>"><small>You can add more addresses later in Settings.</small></div>
    <button class="btn btn--primary" type="submit">Create account</button>
  </form>
<?php });
