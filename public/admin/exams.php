<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $id = (int) ($_POST['id'] ?? 0);
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'toggle') {
        q('UPDATE exams SET published = 1 - published WHERE id = ?', [$id]);
        flash('Exam status updated.', 'ok');
    } elseif ($act === 'delete') {
        foreach (q_all('SELECT image FROM questions WHERE exam_id = ? AND image IS NOT NULL', [$id]) as $im) {
            @unlink(UPLOAD_DIR . '/q/' . basename((string) $im['image']));
        }
        delete_exam_media($id);
        q('DELETE FROM exams WHERE id = ?', [$id]);
        flash('Exam deleted with all its questions, attempts and results.', 'ok');
    }
    redirect(admin_url('exams.php'));
}

$exams = q_all(
    'SELECT e.*,
        (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) AS nq,
        (SELECT COUNT(*) FROM exam_candidates c WHERE c.exam_id = e.id) AS ncand,
        (SELECT COUNT(*) FROM attempts a WHERE a.exam_id = e.id) AS natt
     FROM exams e ORDER BY e.id DESC'
);

admin_header('Exams', 'exams');
echo '<p><a class="btn primary" href="' . e(admin_url('exam_edit.php')) . '">+ Create exam</a></p>';
echo '<div class="panel"><table class="tbl"><tr><th>Exam</th><th>Status</th><th>Window (' . e(date_default_timezone_get()) . ')</th><th>Duration</th><th>Questions</th><th>Candidates</th><th>Attempts</th><th>Actions</th></tr>';
foreach ($exams as $x) {
    $win = ($x['available_from'] || $x['available_until'])
        ? e(fmt_dt($x['available_from'] !== null ? (int) $x['available_from'] : null)) . '<br>to ' . e(fmt_dt($x['available_until'] !== null ? (int) $x['available_until'] : null))
        : 'Anytime';
    $ol = exam_open_link($x);
    echo '<tr><td><b>' . e($x['title']) . '</b>'
        . ($ol ? '<div class="small"><input type="text" readonly class="linkbox" value="' . e($ol) . '"> <button type="button" class="btn small copy-btn">Copy open link</button></div>' : '') . '</td>'
        . '<td><span class="badge ' . ((int) $x['published'] ? 'ok' : '') . '">' . ((int) $x['published'] ? 'Published' : 'Draft') . '</span></td>'
        . '<td class="small">' . $win . '</td><td>' . (int) $x['duration_min'] . ' min</td>'
        . '<td>' . (int) $x['nq'] . '</td><td>' . (int) $x['ncand'] . '</td><td>' . (int) $x['natt'] . '</td><td class="acts">'
        . '<a href="' . e(admin_url('exam_edit.php?id=' . $x['id'])) . '">Settings</a> · '
        . '<a href="' . e(admin_url('questions.php?exam_id=' . $x['id'])) . '">Questions</a> · '
        . '<a href="' . e(admin_url('candidates.php?exam_id=' . $x['id'])) . '">Candidates &amp; links</a> · '
        . '<a href="' . e(admin_url('results.php?exam_id=' . $x['id'])) . '">Results</a>'
        . '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int) $x['id'] . '"><input type="hidden" name="action" value="toggle">'
        . '<button class="link" type="submit">' . ((int) $x['published'] ? 'Unpublish' : 'Publish') . '</button></form>'
        . '<form method="post" class="inline" data-confirm="Delete this exam with ALL its questions, attempts and results? This cannot be undone.">' . csrf_field()
        . '<input type="hidden" name="id" value="' . (int) $x['id'] . '"><input type="hidden" name="action" value="delete"><button class="link danger-t" type="submit">Delete</button></form>'
        . '</td></tr>';
}
if (!$exams) {
    echo '<tr><td colspan="8" class="muted">No exams yet.</td></tr>';
}
echo '</table></div>';
admin_footer();
