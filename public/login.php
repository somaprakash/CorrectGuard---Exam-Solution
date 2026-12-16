<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

if (current_student()) {
    redirect(url('dashboard.php'));
}
$err = '';
$next = (string) ($_POST['next'] ?? $_GET['next'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    if (login_blocked()) {
        $err = 'Too many failed attempts. Please wait 10 minutes and try again.';
    } else {
        $roll = trim((string) ($_POST['roll'] ?? ''));
        $s = $roll !== '' ? q_one('SELECT * FROM students WHERE roll_no = ? AND active = 1', [$roll]) : null;
        if ($s && password_verify((string) ($_POST['password'] ?? ''), $s['password_hash'])) {
            student_login($s);
            redirect(safe_next($next, url('dashboard.php')));
        }
        login_failed();
        $err = 'Invalid login ID or password.';
    }
}

page_header('Candidate login', 'center');
?>
<div class="card login-card">
  <h1><?= e(cfg('app_name')) ?></h1>
  <p class="muted">Online Examination · Candidate Login</p>
  <?php render_flashes(); ?>
  <?php if ($err): ?><div class="flash flash-error"><?= e($err) ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <label>Login ID (email / roll number)
      <input type="text" name="roll" required autofocus>
    </label>
    <label>Password
      <input type="password" name="password" required>
    </label>
    <button class="btn primary block" type="submit">Login</button>
  </form>
  <p class="muted small">Received a personal exam link? Just open that link, no password needed.</p>
</div>
</body></html>
