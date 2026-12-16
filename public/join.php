<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

// Personal invite link: /join.php?t=<token>  -> logs the candidate in and opens their exam.
$t = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_GET['t'] ?? '')));
$row = null;
if (!login_blocked() && strlen($t) === 32) {
    $row = q_one(
        'SELECT c.exam_id, s.* FROM exam_candidates c JOIN students s ON s.id = c.student_id WHERE c.token = ? AND s.active = 1',
        [$t]
    );
}
if (!$row) {
    login_failed();
    http_response_code(404);
    page_header('Invalid link', 'center');
    echo '<div class="card login-card"><h1>Link not valid</h1><p>This exam link is invalid or has been withdrawn. '
        . 'Please contact the exam administrator.</p></div></body></html>';
    exit;
}
$examId = (int) $row['exam_id'];
unset($row['exam_id']);
require __DIR__ . '/../app/exam_lib.php';
$jx = get_exam($examId);
if ($jx) {
    exam_gate($jx, current_request_url(), '', false);      // wrong browser: show how to open this link in Chrome / Edge / Safe Exam Browser
}
student_login($row);
redirect(url('exam.php?id=' . $examId));
