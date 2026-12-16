<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
$admin = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $new = (string) ($_POST['new'] ?? '');
    if (!password_verify((string) ($_POST['current'] ?? ''), $admin['password_hash'])) {
        flash('Current password is wrong.', 'error');
    } elseif (strlen($new) < 8) {
        flash('New password must be at least 8 characters.', 'error');
    } elseif ($new !== (string) ($_POST['new2'] ?? '')) {
        flash('New passwords do not match.', 'error');
    } else {
        q('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), (int) $admin['id']]);
        flash('Password changed.', 'ok');
    }
    redirect(admin_url('account.php'));
}
admin_header('Account', 'account');
?>
<div class="panel narrow">
  <h2>Change password</h2>
  <p class="muted">Logged in as <b><?= e($admin['username']) ?></b></p>
  <form method="post">
    <?= csrf_field() ?>
    <label>Current password <input type="password" name="current" required></label>
    <label>New password (min 8) <input type="password" name="new" required minlength="8"></label>
    <label>Repeat new password <input type="password" name="new2" required minlength="8"></label>
    <button class="btn primary" type="submit">Change password</button>
  </form>
</div>
<?php admin_footer();
