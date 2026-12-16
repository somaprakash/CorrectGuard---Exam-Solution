<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

/* Start page of the Safe Exam Browser file for exams WITHOUT the open link: candidates enter the access code of their personal link. */
$examId = (int) ($_GET['x'] ?? 0);
$exam = get_exam($examId);
if (!$exam || !(int) $exam['published']) {
    http_response_code(404);
    page_header('Not available', 'center');
    echo '<div class="card login-card"><h1>Not available</h1><p>This exam is not available.</p></div></body></html>';
    exit;
}
if (seb_learn_active($examId)) {
    seb_learn_page(full_url('exam.php?id=' . $examId), 'Continuing the Safe Exam Browser setup...');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    // accept the full personal link or just its 32-character code
    if (preg_match('/[0-9a-f]{32}/i', (string) ($_POST['code'] ?? ''), $m)) {
        redirect(url('join.php?t=' . strtolower($m[0])));
    }
    flash('That code is not valid. Paste the personal link you received.', 'error');
}
page_header($exam['title'], 'center');
echo '<div class="card login-card"><h1>' . e($exam['title']) . '</h1><p>Paste your personal exam link (or its code) to continue.</p>';
render_flashes();
echo ''
    . '<form method="post">' . csrf_field() . '<label>Exam link or code <input type="text" name="code" required></label>'
    . '<button class="btn primary block" type="submit">Continue</button></form></div></body></html>';
