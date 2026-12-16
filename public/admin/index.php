<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    if (($_POST['action'] ?? '') === 'demo') {
        $id = seed_demo(false);
        flash('Demo exam created with 2 demo candidates. Open Exams > Candidates & links to get their links.', 'ok');
        redirect(admin_url('exams.php'));
    }
}

finalize_all_expired();
$stats = [
    'Exams'            => (int) q_val('SELECT COUNT(*) FROM exams'),
    'Candidates'       => (int) q_val('SELECT COUNT(*) FROM students'),
    'Running now'      => (int) q_val("SELECT COUNT(*) FROM attempts WHERE status = 'in_progress'"),
    'Completed'        => (int) q_val("SELECT COUNT(*) FROM attempts WHERE status <> 'in_progress'"),
    'Need evaluation'  => (int) q_val("SELECT COUNT(*) FROM attempts WHERE status <> 'in_progress' AND eval_status = 'pending'"),
];
$weak = false;
foreach (q_all('SELECT password_hash FROM admins') as $a) {
    if (password_verify('admin123', $a['password_hash'])) {
        $weak = true;
    }
}
$recent = q_all(
    'SELECT a.*, e.title, s.name AS acc_name, cp.data AS pdata FROM attempts a
     JOIN exams e ON e.id = a.exam_id JOIN students s ON s.id = a.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = a.exam_id AND cp.student_id = a.student_id
     ORDER BY a.started_at DESC LIMIT 10'
);

admin_header('Dashboard', 'index');
if ($weak) {
    echo '<div class="flash flash-warn">You are still using the default password <b>admin123</b>. <a href="' . e(admin_url('account.php')) . '">Change it now</a>.</div>';
}
echo '<div class="stats">';
foreach ($stats as $label => $n) {
    echo '<div class="stat"><b>' . $n . '</b><span>' . e($label) . '</span></div>';
}
echo '</div>';
if (!$stats['Exams']) {
    echo '<div class="panel"><h2>Get started</h2><p>Create your first exam, add questions, then add candidates to get their personal links.</p>'
        . '<a class="btn primary" href="' . e(admin_url('exam_edit.php')) . '">Create exam</a> '
        . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="demo"><button class="btn" type="submit">Load demo exam</button></form></div>';
}
echo '<div class="panel"><h2>Recent attempts</h2><table class="tbl"><tr><th>Candidate</th><th>Exam</th><th>Status</th><th>Score</th><th>Violations</th><th>Started</th><th></th></tr>';
foreach ($recent as $r) {
    echo '<tr><td>' . e(profile_display_name($r['pdata'], $r['acc_name'])) . '</td><td>' . e($r['title']) . '</td>'
        . '<td>' . e(ATTEMPT_LABELS[$r['status']] ?? $r['status']) . '</td>'
        . '<td>' . ($r['score'] !== null ? e(round((float) $r['score'], 2)) . ' / ' . e(round((float) $r['max_score'], 2)) : '—') . '</td>'
        . '<td>' . (int) $r['violations'] . '</td><td>' . e(fmt_dt((int) $r['started_at'])) . '</td>'
        . '<td><a href="' . e(admin_url('attempt.php?id=' . $r['id'])) . '">Review</a></td></tr>';
}
if (!$recent) {
    echo '<tr><td colspan="7" class="muted">No attempts yet.</td></tr>';
}
echo '</table></div>';
admin_footer();
