<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

finalize_all_expired();
$rows = q_all(
    "SELECT a.*, e.title, s.name AS acc_name, cp.data AS pdata,
            (SELECT COUNT(*) FROM answers w WHERE w.attempt_id = a.id AND w.response IS NOT NULL) AS answered,
            (SELECT MAX(id) FROM media m WHERE m.attempt_id = a.id AND m.kind = 'cam') AS cam_id,
            (SELECT MAX(id) FROM media m WHERE m.attempt_id = a.id AND m.kind = 'screen') AS scr_id,
            (SELECT COUNT(*) FROM questions q WHERE q.exam_id = a.exam_id) AS nq
     FROM attempts a JOIN exams e ON e.id = a.exam_id JOIN students s ON s.id = a.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = a.exam_id AND cp.student_id = a.student_id
     WHERE a.status = 'in_progress' ORDER BY a.started_at"
);
$events = q_all(
    "SELECT v.*, a.exam_id, s.name AS acc_name, cp.data AS pdata FROM violations v
     JOIN attempts a ON a.id = v.attempt_id JOIN students s ON s.id = a.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = a.exam_id AND cp.student_id = a.student_id
     ORDER BY v.id DESC LIMIT 25"
);

admin_header('Live monitor', 'monitor');
echo '<div data-refresh="10" hidden></div><p class="muted">Refreshes every 10 seconds · ' . e(date('H:i:s')) . '</p>';
echo '<div class="panel"><h2>Running now (' . count($rows) . ')</h2><table class="tbl"><tr><th>Candidate</th><th>Webcam</th><th>Screen</th><th>Exam</th><th>Time left</th><th>Answered</th><th>Warnings</th><th>Last seen</th><th></th></tr>';
foreach ($rows as $r) {
    $ago = time() - (int) ($r['last_seen'] ?? $r['started_at']);
    $thumb = fn($mid) => $mid ? '<a href="' . e(admin_url('media.php?id=' . $mid)) . '" target="_blank" rel="noopener"><img class="thumb" src="' . e(admin_url('media.php?id=' . $mid)) . '" alt=""></a>' : '<span class="muted small">-</span>';
    echo '<tr><td><b>' . e(profile_display_name($r['pdata'], $r['acc_name'])) . '</b></td><td>' . $thumb($r['cam_id']) . '</td><td>' . $thumb($r['scr_id']) . '</td><td>' . e($r['title']) . '</td>'
        . '<td>' . e(fmt_hms(attempt_remaining($r))) . '</td><td>' . (int) $r['answered'] . ' / ' . (int) $r['nq'] . '</td>'
        . '<td>' . ((int) $r['violations'] > 0 ? '<span class="bad-t">' . (int) $r['violations'] . '</span>' : '0') . '</td>'
        . '<td>' . ($ago > 40 ? '<span class="bad-t">' . $ago . 's ago (offline?)</span>' : $ago . 's ago') . '</td>'
        . '<td><a class="btn small" href="' . e(admin_url('attempt.php?id=' . $r['id'])) . '">Open</a></td></tr>';
}
if (!$rows) {
    echo '<tr><td colspan="9" class="muted">Nobody is taking an exam right now.</td></tr>';
}
echo '</table></div>';
echo '<div class="panel"><h2>Latest events</h2><table class="tbl"><tr><th>Time</th><th>Candidate</th><th>Event</th><th>Warning?</th><th>Detail</th></tr>';
foreach ($events as $v) {
    echo '<tr><td class="small">' . e(fmt_dt((int) $v['created_at'])) . '</td><td>' . e(profile_display_name($v['pdata'], $v['acc_name'])) . '</td>'
        . '<td>' . e(str_replace('_', ' ', $v['type'])) . '</td><td>' . ((int) $v['counted'] ? '<span class="bad-t">Yes</span>' : 'No') . '</td><td class="small">' . e($v['detail']) . '</td></tr>';
}
if (!$events) {
    echo '<tr><td colspan="5" class="muted">No events yet.</td></tr>';
}
echo '</table></div>';
admin_footer();
