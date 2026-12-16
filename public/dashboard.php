<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

$student = require_student();
$sid = (int) $student['id'];

$exams = q_all(
    "SELECT e.* FROM exams e WHERE e.published = 1 AND
        (e.access = 'all' OR EXISTS (SELECT 1 FROM exam_candidates c WHERE c.exam_id = e.id AND c.student_id = ?))
     ORDER BY e.id DESC",
    [$sid]
);

page_header('My exams');
student_nav($student);
echo '<div class="wrap"><h1>My exams</h1>';
render_flashes();
if (!$exams) {
    echo '<div class="card"><p>No exams are assigned to you right now.</p></div>';
}
foreach ($exams as $ex) {
    $att = get_attempt((int) $ex['id'], $sid);
    if ($att) {
        $att = finalize_if_expired($att);
    }
    $avail = exam_availability($ex, $sid);
    $window = ($ex['available_from'] !== null || $ex['available_until'] !== null)
        ? fmt_dt($ex['available_from'] !== null ? (int) $ex['available_from'] : null) . '  →  ' . fmt_dt($ex['available_until'] !== null ? (int) $ex['available_until'] : null)
        : 'Anytime';
    echo '<div class="card exam-card"><div><h2>' . e($ex['title']) . '</h2>'
        . '<p class="muted">' . e($ex['description']) . '</p>'
        . '<p class="small">Duration: <b>' . (int) $ex['duration_min'] . ' min</b> · Window: ' . e($window) . '</p></div><div class="exam-action">';
    if ($att && $att['status'] === 'in_progress') {
        echo '<span class="badge warn">In progress</span><a class="btn primary" href="' . e(url('exam.php?id=' . $ex['id'])) . '">Resume exam</a>';
    } elseif ($att) {
        echo '<span class="badge ok">Completed</span>';
        $r = student_result($ex, $att);
        if ($r && empty($r['pending'])) {
            echo '<div class="small">Score: <b>' . e($r['score']) . ' / ' . e($r['max']) . '</b>'
                . ($r['pass'] === null ? '' : ($r['pass'] ? ' · <span class="ok-t">Pass</span>' : ' · <span class="bad-t">Fail</span>')) . '</div>';
        } elseif ($r) {
            echo '<div class="small muted">Result will be published after evaluation.</div>';
        }
    } elseif ($avail === 'open') {
        echo '<a class="btn primary" href="' . e(url('exam.php?id=' . $ex['id'])) . '">Open exam</a>';
    } elseif ($avail === 'not_open') {
        echo '<span class="badge">Not open yet</span><a class="btn" href="' . e(url('exam.php?id=' . $ex['id'])) . '">Details</a>';
    } else {
        echo '<span class="badge bad">Closed</span>';
    }
    echo '</div></div>';
}
echo '</div></body></html>';
