<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

$preId = (int) ($_GET['id'] ?? 0);
if ($preId && seb_learn_active($preId) && seb_learn_record()) {
    seb_learn_page(full_url('api.php?action=begin'), 'Step 2 of 3 recorded. Continuing...');
}
$student = require_student();
$sid = (int) $student['id'];
$examId = (int) ($_GET['id'] ?? 0);
$exam = get_exam($examId);
$dash = url('dashboard.php');

if (!$exam || !(int) $exam['published']) {
    flash('That exam is not available.', 'error');
    redirect($dash);
}

$attempt = get_attempt($examId, $sid);
if ($attempt) {
    $attempt = finalize_if_expired($attempt);
    if ($attempt['status'] !== 'in_progress') {
        flash('You have already completed this exam. It cannot be taken again.', 'info');
        redirect($dash);
    }
}

$avail = exam_availability($exam, $sid);
if (!$attempt && in_array($avail, ['unpublished', 'not_assigned'], true)) {
    flash('You are not allowed to take this exam.', 'error');
    redirect($dash);
}
if (!$attempt && $avail === 'closed') {
    flash('This exam window has closed.', 'error');
    redirect($dash);
}

/* ---------- right browser / Safe Exam Browser? ---------- */

$sebState = seb_state($exam);
$myToken = q_val('SELECT token FROM exam_candidates WHERE exam_id = ? AND student_id = ?', [$examId, $sid]);
exam_gate($exam, exam_open_link($exam) ?: ($myToken ? invite_link((string) $myToken) : current_request_url()), $dash);

/* ---------- small renderers ---------- */

function exam_page_start(string $title): void
{
    page_header($title, 'exam-body');
}

function render_details_form(array $exam, array $student, array $errors, array $values): void
{
    exam_page_start('Candidate details');
    echo '<div class="wrap narrow"><div class="card"><h1>Candidate details</h1>'
        . '<p class="muted">' . e($exam['title']) . ' &mdash; please fill in your details correctly. They are shown to the evaluator.</p>';
    foreach ($errors as $er) {
        echo '<div class="flash flash-error">' . e($er) . '</div>';
    }
    echo '<form method="post">' . csrf_field();
    foreach (profile_fields($exam) as $f) {
        $v = (string) ($values[$f['key']] ?? '');
        echo '<label>' . e($f['label']) . ($f['required'] ? ' <span class="req">*</span>' : '');
        if ($f['type'] === 'select') {
            echo '<select name="f_' . e($f['key']) . '"><option value="">-- select --</option>';
            foreach (['Male', 'Female', 'Other', 'Prefer not to say'] as $g) {
                echo '<option' . ($v === $g ? ' selected' : '') . '>' . e($g) . '</option>';
            }
            echo '</select>';
        } else {
            echo '<input type="' . e($f['type']) . '" name="f_' . e($f['key']) . '" value="' . e($v) . '" maxlength="190"'
                . ($f['type'] === 'date' ? ' max="' . e(date('Y-m-d')) . '"' : '') . ($f['required'] ? ' required' : '') . '>';
        }
        echo '</label>';
    }
    echo '<button class="btn primary block" type="submit">Save &amp; continue</button></form>'
        . '<p class="small"><a href="' . e(url('dashboard.php')) . '">&larr; Back</a></p></div></div></body></html>';
}

/* ---------- not yet open: waiting room ---------- */

if (!$attempt && $avail === 'not_open') {
    exam_page_start('Exam not open yet');
    $opens = (int) $exam['available_from'];
    echo '<div class="wrap narrow"><div class="card center-text"><h1>' . e($exam['title']) . '</h1>'
        . '<p>This exam opens at <b>' . e(fmt_dt($opens)) . '</b> (' . e(date_default_timezone_get()) . ').</p>'
        . '<div class="bigclock" id="waitClock">--:--:--</div>'
        . '<p class="muted">Keep this page open. It will continue automatically when the exam opens.</p>'
        . '<p class="small"><a href="' . e($dash) . '">&larr; Back to my exams</a></p></div></div>'
        . '<script type="application/json" id="cfg">' . json_encode(['mode' => 'wait', 'opens_in' => max(0, $opens - time())]) . '</script>'
        . '<script src="' . e(url('assets/exam.js')) . '"></script></body></html>';
    exit;
}

/* ---------- candidate details (before the attempt starts) ---------- */

$profile = get_profile($examId, $sid);
if (!$attempt) {
    $wantEdit = isset($_GET['edit']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_require();
        $errors = save_profile($exam, $student, $_POST);
        if (!$errors) {
            redirect(url('exam.php?id=' . $examId));
        }
        $vals = [];
        foreach (profile_fields($exam) as $f) {
            $vals[$f['key']] = $_POST['f_' . $f['key']] ?? '';
        }
        render_details_form($exam, $student, $errors, $vals);
        exit;
    }
    if (!$profile || $wantEdit) {
        $vals = ['name' => $student['name'], 'email' => (string) $student['email']];
        if ($profile) {
            foreach (profile_fields($exam) as $f) {
                $vals[$f['key']] = $profile['data'][$f['label']] ?? '';
            }
        }
        render_details_form($exam, $student, [], $vals);
        exit;
    }
}

/* ---------- instructions + locked exam screen (single page, no navigation after Start) ---------- */

$profile = $profile ?: get_profile($examId, $sid);
$candName = profile_display_name($profile ? json_encode($profile['data']) : null, $student['name']);

$sections = q_all(
    'SELECT section, COUNT(*) AS n, SUM(marks) AS total FROM questions WHERE exam_id = ? GROUP BY section ORDER BY MIN(position)',
    [$examId]
);
$totalQ = array_sum(array_map(fn($s) => (int) $s['n'], $sections));
$totalMarks = array_sum(array_map(fn($s) => (float) $s['total'], $sections));
$hasNeg = (bool) q_val('SELECT 1 FROM questions WHERE exam_id = ? AND negative > 0 LIMIT 1', [$examId]);
$resume = $attempt && $attempt['status'] === 'in_progress';
$effMin = $resume ? 0 : (int) floor((compute_deadline($exam, time()) - time()) / 60);

$cfg = [
    'mode'       => $resume ? 'resume' : 'start',
    'examId'     => $examId,
    'csrf'       => csrf_token(),
    'api'        => url('api.php'),
    'dashboard'  => $dash,
    'remaining'  => $resume ? attempt_remaining($attempt) : 0,
    'maxViol'    => (int) $exam['max_violations'],
    'title'      => $exam['title'],
    'seb'        => $sebState === 'ok',
    'cam'        => (int) $exam['proctor_cam'] === 1,
    'mic'        => (int) $exam['proctor_mic'] === 1,
    'screen'     => (int) $exam['proctor_screen'] === 1,
    'oneScreen'  => (int) $exam['single_screen'] === 1,
    'snapEvery'  => max(10, min(120, (int) $exam['snap_interval'])),
];
$needChecks = $cfg['cam'] || $cfg['mic'] || $cfg['screen'] || $cfg['oneScreen'];

exam_page_start($exam['title']);
?>
<div id="stage-intro" class="intro">
  <div class="wrap">
    <div class="card">
      <h1><?= e($exam['title']) ?></h1>
      <p class="muted">Candidate: <b><?= e($candName) ?></b> (<?= e($student['roll_no']) ?>)
        <?php if (!$resume): ?> · <a href="<?= e(url('exam.php?id=' . $examId . '&edit=1')) ?>">Edit details</a><?php endif; ?></p>

      <?php if ($resume): ?>
        <div class="flash flash-warn">
          <b>Your exam is in progress and the timer is still running.</b><br>
          Time left: <b id="resumeTimer">--:--:--</b>. Click the button below to re-enter full screen and continue.
        </div>
      <?php else: ?>
        <table class="kv">
          <tr><th>Duration</th><td><?= (int) $exam['duration_min'] ?> minutes
            <?php if ($effMin < (int) $exam['duration_min']): ?>
              <span class="bad-t">(limited to <?= max(0, $effMin) ?> minutes because the exam closes at <?= e(fmt_dt((int) $exam['available_until'])) ?>)</span>
            <?php endif; ?></td></tr>
          <tr><th>Questions</th><td><?= $totalQ ?> · Total marks <?= e(round($totalMarks, 2)) ?></td></tr>
          <?php foreach ($sections as $s): ?>
            <tr><th><?= e($s['section']) ?></th><td><?= (int) $s['n'] ?> questions · <?= e(round((float) $s['total'], 2)) ?> marks</td></tr>
          <?php endforeach; ?>
          <?php if ($hasNeg): ?><tr><th>Negative marking</th><td>Yes, some questions deduct marks for wrong answers (shown on each question).</td></tr><?php endif; ?>
          <?php if ((int) $exam['max_violations'] > 0): ?>
            <tr><th>Warnings allowed</th><td><?= (int) $exam['max_violations'] ?> (leaving full screen / switching tab). The next violation submits your exam automatically.</td></tr>
          <?php endif; ?>
        </table>

        <?php if (trim((string) $exam['instructions']) !== ''): ?>
          <h3>Exam instructions</h3>
          <div class="pre"><?= e($exam['instructions']) ?></div>
        <?php endif; ?>

        <h3>General instructions</h3>
        <ol class="gi">
          <li>The exam opens in <b>full-screen mode</b>. Do not exit full screen, switch tabs or open other windows. Every attempt is recorded and counted as a warning.</li>
          <li>The <b>timer starts the moment you click Start Exam</b> and cannot be paused, stopped or restarted. If you close or refresh the page the timer keeps running.</li>
          <li>You cannot go back to the login page or leave until you submit or the time ends. The exam is <b>submitted automatically</b> when time is over.</li>
          <li>Your answers are <b>saved automatically</b>. You can move between questions freely using the question palette.</li>
          <li>Copy, paste, right-click and developer shortcuts are disabled.</li>
          <li>Use a desktop browser (Chrome, Edge or Firefox) with a stable internet connection.</li>
          <?php if ($needChecks): ?>
            <li><b>Proctoring:</b> during the exam
              <?= e(implode(', ', array_filter([$cfg['cam'] ? 'your webcam' : '', $cfg['mic'] ? 'your microphone' : '', $cfg['screen'] ? 'your screen' : '']))) ?>
              <?= ($cfg['cam'] || $cfg['mic'] || $cfg['screen']) ? 'will be recorded' : '' ?> and can be reviewed by the examiner.
              Do not cover the camera, mute or unplug devices, or stop sharing: each of these counts as a warning.
              <?= $cfg['oneScreen'] ? 'Only one monitor may be connected.' : '' ?> Sit alone, in a well-lit place, facing the camera.</li>
          <?php endif; ?>
        </ol>
      <?php endif; ?>

      <?php if ($needChecks): ?>
        <h3>System check</h3>
        <p class="muted small">Complete every step below. They are repeated if you reload the page. Recording runs only while the exam is in progress.</p>
        <table class="kv" id="checks">
          <?php if ($cfg['cam'] || $cfg['mic']): ?>
          <tr><th><?= $cfg['cam'] && $cfg['mic'] ? 'Camera &amp; microphone' : ($cfg['cam'] ? 'Camera' : 'Microphone') ?></th>
            <td><span id="chkCamState" class="bad-t">Not allowed yet</span>
              <button class="btn small" id="btnCam" type="button">Allow access</button>
              <?php if ($cfg['cam']): ?><br><video id="camPrev" class="camprev" muted autoplay playsinline hidden></video><?php endif; ?></td></tr>
          <?php endif; ?>
          <?php if ($cfg['screen']): ?>
          <tr><th>Screen sharing</th>
            <td><span id="chkScrState" class="bad-t">Not shared yet</span>
              <button class="btn small" id="btnScr" type="button">Share entire screen</button>
              <br><span class="muted small">Choose <b>Entire screen</b> in the browser window that opens. Sharing a single window or tab is not accepted.</span></td></tr>
          <?php endif; ?>
          <?php if ($cfg['oneScreen']): ?>
          <tr><th>Single monitor</th><td><span id="chkOneState" class="muted">Checking...</span></td></tr>
          <?php endif; ?>
        </table>
      <?php endif; ?>

      <div id="introMsg" class="flash flash-error" hidden></div>
      <?php if (!$resume): ?>
        <label class="check"><input type="checkbox" id="agree"> I have read and understood the instructions and I am ready to begin. I understand the exam cannot be restarted.</label>
      <?php endif; ?>
      <div class="actions">
        <a class="btn" href="<?= e($dash) ?>" id="btnLeave"<?= $resume ? ' hidden' : '' ?>>Back</a>
        <button class="btn primary" id="btnStart" <?= ($resume && !$needChecks) ? '' : 'disabled' ?>><?= $resume ? 'Resume exam (full screen)' : 'Start exam' ?></button>
      </div>
    </div>
  </div>
</div>

<div id="stage-exam" hidden>
  <header class="x-top">
    <div class="x-title" id="xTitle"></div>
    <div class="x-right">
      <div class="x-cand"><span class="x-avatar">&#128100;</span><div><b id="xName"></b><small id="xId"></small></div></div>
      <div class="x-timer">Time left <b id="xTimer">00:00:00</b></div>
    </div>
  </header>
  <nav class="x-sections" id="xSections"></nav>
  <div class="x-body">
    <section class="x-q" id="xQ">
      <div class="x-qhead"><b id="xQno"></b><span class="x-marks" id="xMarks"></span></div>
      <div class="x-qtext" id="xQtext"></div>
      <img id="xQimg" class="x-qimg" alt="" hidden>
      <div class="x-hint" id="xHint"></div>
      <div class="x-opts" id="xOpts"></div>
    </section>
    <aside class="x-pal">
      <div class="x-legend" id="xLegend"></div>
      <div class="x-palname" id="xPalName"></div>
      <div class="x-grid" id="xGrid"></div>
      <div class="x-save" id="xSave"></div>
      <button class="btn danger block" id="btnSubmit">Submit exam</button>
    </aside>
  </div>
  <footer class="x-foot">
    <div><button class="btn" id="btnMark">Mark for review &amp; next</button> <button class="btn" id="btnClear">Clear response</button></div>
    <div><button class="btn" id="btnPrev">&laquo; Previous</button> <button class="btn" id="btnNext">Next &raquo;</button> <button class="btn primary" id="btnSave">Save &amp; next</button></div>
  </footer>
</div>

<div class="ov" id="overlay" hidden>
  <div class="ov-box">
    <h2 id="ovTitle"></h2>
    <p id="ovMsg"></p>
    <p class="ov-time">Time left: <b id="ovTimer">--:--:--</b></p>
    <button class="btn primary" id="ovBtn">Return to exam</button>
  </div>
</div>

<div class="ov" id="modal" hidden>
  <div class="ov-box wide">
    <h2>Exam summary</h2>
    <div id="sumTable"></div>
    <p><b>Are you sure you want to submit?</b> You will not be able to change your answers afterwards.</p>
    <button class="btn" id="sumNo">No, go back</button> <button class="btn danger" id="sumYes">Yes, submit</button>
  </div>
</div>

<div id="stage-done" class="intro" hidden>
  <div class="wrap narrow"><div class="card center-text">
    <h1 id="doneTitle"></h1>
    <p id="doneMsg"></p>
    <div id="doneResult"></div>
    <a class="btn primary" href="<?= e($dash) ?>">Back to my exams</a>
  </div></div>
</div>

<div class="toast" id="toast"></div>
<script type="application/json" id="cfg"><?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(url('assets/exam.js')) ?>"></script>
</body></html>
