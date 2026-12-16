<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

/* Single open link: /open.php?e=<token>. Candidate enters name + details, submits, and lands on the exam instructions. */
$tok = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_GET['e'] ?? '')));
$exam = strlen($tok) === 32 ? q_one('SELECT * FROM exams WHERE open_token = ? AND open_link = 1', [$tok]) : null;
if (!$exam || !(int) $exam['published']) {
    http_response_code(404);
    page_header('Link not valid', 'center');
    echo '<div class="card login-card"><h1>Link not valid</h1><p>This exam link is invalid or the exam is not open. Please contact the exam administrator.</p></div></body></html>';
    exit;
}
$examId = (int) $exam['id'];
$self = url('open.php?e=' . $tok);

if (seb_learn_active($examId) && seb_learn_record()) {
    seb_learn_page(full_url('exam.php?id=' . $examId), 'Step 1 of 3 recorded. Continuing...');
}
exam_gate($exam, current_request_url());

// Already registered in this browser: continue straight to the exam.
$me = current_student();
if ($me && is_assigned($examId, (int) $me['id'])) {
    redirect(url('exam.php?id=' . $examId));
}

$now = time();
$msg = null;
if ($exam['available_from'] !== null && $now < (int) $exam['available_from']) {
    $msg = 'This exam opens at <b>' . e(fmt_dt((int) $exam['available_from'])) . '</b> (' . e(date_default_timezone_get()) . '). Please come back then.';
} elseif ($exam['available_until'] !== null && $now > (int) $exam['available_until']) {
    $msg = 'This exam window has closed.';
}
if ($msg !== null) {
    page_header($exam['title'], 'center');
    echo '<div class="card login-card"><h1>' . e($exam['title']) . '</h1><p>' . $msg . '</p></div></body></html>';
    exit;
}

$errors = [];
$vals = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    if (login_blocked()) {
        $errors[] = 'Too many attempts. Please wait a few minutes and try again.';
    } else {
        [$student, $errors] = register_open_candidate($exam, $_POST);
        if ($student) {
            student_login($student);
            redirect(url('exam.php?id=' . $examId));
        }
    }
    foreach (profile_fields($exam) as $f) {
        $vals[$f['key']] = (string) ($_POST['f_' . $f['key']] ?? '');
    }
}

page_header($exam['title'], 'center');
echo '<div class="wrap narrow"><div class="card"><h1>' . e($exam['title']) . '</h1>';
if (trim((string) $exam['description']) !== '') {
    echo '<p class="muted">' . e($exam['description']) . '</p>';
}
echo '<p>Fill in your details and submit. The instructions open next, and the exam starts when you click <b>Start exam</b>.</p>';
foreach ($errors as $er) {
    echo '<div class="flash flash-error">' . e($er) . '</div>';
}
echo '<form method="post" action="' . e($self) . '">' . csrf_field();
foreach (profile_fields($exam) as $f) {
    $v = (string) ($vals[$f['key']] ?? '');
    echo '<label>' . e($f['label']) . ' <span class="req">*</span>';
    if ($f['type'] === 'select') {
        echo '<select name="f_' . e($f['key']) . '" required><option value="">-- select --</option>';
        foreach (['Male', 'Female', 'Other', 'Prefer not to say'] as $g) {
            echo '<option' . ($v === $g ? ' selected' : '') . '>' . e($g) . '</option>';
        }
        echo '</select>';
    } else {
        echo '<input type="' . e($f['type']) . '" name="f_' . e($f['key']) . '" value="' . e($v) . '" maxlength="190" required'
            . ($f['type'] === 'date' ? ' max="' . e(date('Y-m-d')) . '"' : '') . '>';
    }
    echo '</label>';
}
echo '<button class="btn primary block" type="submit">Submit &amp; continue</button></form></div></div></body></html>';
