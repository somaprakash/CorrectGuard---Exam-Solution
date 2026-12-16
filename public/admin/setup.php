<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';

// First-run only: creates the first administrator. Disabled as soon as an admin exists.
if (q_val('SELECT COUNT(*) FROM admins')) {
    redirect(admin_url('login.php'));
}
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $u = trim((string) ($_POST['username'] ?? ''));
    $p = (string) ($_POST['password'] ?? '');
    $key = (string) cfg('setup_key', '');
    if ($key !== '' && !hash_equals($key, (string) ($_POST['setup_key'] ?? ''))) {
        $err = 'Wrong setup key.';
    } elseif (!preg_match('/^[A-Za-z0-9_.\-]{3,40}$/', $u)) {
        $err = 'Username must be 3-40 characters (letters, numbers, . _ -).';
    } elseif (strlen($p) < 8) {
        $err = 'Password must be at least 8 characters.';
    } elseif ($p !== (string) ($_POST['password2'] ?? '')) {
        $err = 'Passwords do not match.';
    } else {
        q('INSERT INTO admins(username, password_hash, created_at) VALUES(?,?,?)', [$u, password_hash($p, PASSWORD_DEFAULT), time()]);
        flash('Administrator created. Please log in.', 'ok');
        redirect(admin_url('login.php'));
    }
}
page_header('First-run setup', 'center');
?>
<div class="card login-card">
  <h1>Create administrator</h1>
  <p class="muted">First-run setup. This page disappears once an administrator exists.</p>
  <?php if ($err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <?php if ((string) cfg('setup_key', '') !== ''): ?>
      <label>Setup key (from config.local.php) <input type="password" name="setup_key" required></label>
    <?php endif; ?>
    <label>Admin username <input type="text" name="username" required autofocus></label>
    <label>Password (min 8 characters) <input type="password" name="password" required minlength="8"></label>
    <label>Repeat password <input type="password" name="password2" required minlength="8"></label>
    <button class="btn primary block" type="submit">Create administrator</button>
  </form>
</div>
</body></html>
