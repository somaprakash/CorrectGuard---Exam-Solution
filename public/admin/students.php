<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

function gen_password(): string
{
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 9; $i++) {
        $p .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $p;
}

$created = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'add') {
        // lines: login_id, name, email, password(optional)
        foreach (preg_split('/\R/', (string) ($_POST['lines'] ?? '')) as $line) {
            $p = array_map('trim', str_getcsv(trim($line)));
            if (($p[0] ?? '') === '') {
                continue;
            }
            if (q_val('SELECT 1 FROM students WHERE roll_no = ?', [$p[0]])) {
                flash('Login ID "' . $p[0] . '" already exists, skipped.', 'warn');
                continue;
            }
            $pw = ($p[3] ?? '') !== '' ? $p[3] : gen_password();
            q(
                'INSERT INTO students(roll_no, name, email, password_hash, active, created_at) VALUES(?,?,?,?,1,?)',
                [$p[0], ($p[1] ?? '') !== '' ? $p[1] : $p[0], ($p[2] ?? '') !== '' ? $p[2] : null, password_hash($pw, PASSWORD_DEFAULT), time()]
            );
            $created[] = [$p[0], $p[1] ?? $p[0], $pw];
        }
    } elseif ($act === 'reset') {
        $pw = gen_password();
        $sid = (int) ($_POST['id'] ?? 0);
        q('UPDATE students SET password_hash = ?, current_session = NULL WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $sid]);
        $r = q_one('SELECT roll_no, name FROM students WHERE id = ?', [$sid]);
        $created[] = [$r['roll_no'], $r['name'], $pw];
    } elseif ($act === 'toggle') {
        q('UPDATE students SET active = 1 - active, current_session = NULL WHERE id = ?', [(int) ($_POST['id'] ?? 0)]);
    } elseif ($act === 'delete') {
        foreach (q_all('SELECT id FROM attempts WHERE student_id = ?', [(int) ($_POST['id'] ?? 0)]) as $ra) {
            delete_attempt_media((int) $ra['id']);
        }
        q('DELETE FROM students WHERE id = ?', [(int) ($_POST['id'] ?? 0)]);
        flash('Candidate and all their attempts deleted.', 'ok');
    }
    if (!$created) {
        redirect(admin_url('students.php'));
    }
}

$rows = q_all(
    'SELECT s.*, (SELECT COUNT(*) FROM attempts a WHERE a.student_id = s.id) AS natt,
            (SELECT COUNT(*) FROM exam_candidates c WHERE c.student_id = s.id) AS nex
     FROM students s ORDER BY s.id DESC'
);

admin_header('Candidates', 'students');
if ($created) {
    echo '<div class="panel flash-ok"><h2>Login credentials (shown once. Copy them now)</h2><table class="tbl"><tr><th>Login ID</th><th>Name</th><th>Password</th></tr>';
    foreach ($created as $c) {
        echo '<tr><td>' . e($c[0]) . '</td><td>' . e($c[1]) . '</td><td><code>' . e($c[2]) . '</code></td></tr>';
    }
    echo '</table></div>';
}
?>
<div class="panel">
  <h2>Create login accounts</h2>
  <p class="muted small">Only needed for candidates who log in with an ID and password. For personal links, add them from the exam page (Exams &rsaquo; Candidates &amp; links).
    One per line: <code>login id, name, email, password</code> (name, email and password optional; a password is generated if left blank).</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <textarea name="lines" rows="4" placeholder="CS2024001, Rahul Sharma, rahul@example.com"></textarea>
    <button class="btn primary" type="submit">Create accounts</button></form>
</div>
<div class="panel">
  <h2><?= count($rows) ?> candidate account(s)</h2>
  <table class="tbl"><tr><th>Login ID</th><th>Name</th><th>Email</th><th>Exams</th><th>Attempts</th><th>Active</th><th></th></tr>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= e($r['roll_no']) ?></td><td><?= e($r['name']) ?></td><td><?= e($r['email']) ?></td><td><?= (int) $r['nex'] ?></td><td><?= (int) $r['natt'] ?></td>
      <td><?= (int) $r['active'] ? 'Yes' : '<span class="bad-t">Blocked</span>' ?></td>
      <td class="acts">
        <form method="post" class="inline" data-confirm="Generate a new password for this candidate?"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="link" type="submit">Reset password</button></form>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="link" type="submit"><?= (int) $r['active'] ? 'Block' : 'Unblock' ?></button></form>
        <form method="post" class="inline" data-confirm="Delete this candidate and ALL their attempts?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="link danger-t" type="submit">Delete</button></form>
      </td></tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="muted">No candidates yet.</td></tr><?php endif; ?>
  </table>
</div>
<?php admin_footer();
