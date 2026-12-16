<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';

if (!q_val('SELECT COUNT(*) FROM admins')) {
    redirect(admin_url('setup.php'));
}
if (current_admin()) {
    redirect(admin_url('index.php'));
}
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    if (login_blocked()) {
        $err = 'Too many failed attempts. Please wait 10 minutes.';
    } else {
        $a = q_one('SELECT * FROM admins WHERE username = ?', [trim((string) ($_POST['username'] ?? ''))]);
        if ($a && password_verify((string) ($_POST['password'] ?? ''), $a['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $a['id'];
            redirect(admin_url('index.php'));
        }
        login_failed();
        $err = 'Invalid username or password.';
    }
}
page_header('Admin login', 'center');
?>
<div class="card login-card">
  <h1><?= e(cfg('app_name')) ?> Admin</h1>
  <?php render_flashes(); ?>
  <?php if ($err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>Username <input type="text" name="username" required autofocus></label>
    <label>Password <input type="password" name="password" required></label>
    <button class="btn primary block" type="submit">Login</button>
  </form>
</div>
</body></html>
