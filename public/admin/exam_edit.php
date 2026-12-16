<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$id = (int) ($_GET['id'] ?? 0);
$exam = $id ? get_exam($id) : null;
if ($id && !$exam) {
    flash('Exam not found.', 'error');
    redirect(admin_url('exams.php'));
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $f = [
        'title'             => trim((string) ($_POST['title'] ?? '')),
        'description'       => trim((string) ($_POST['description'] ?? '')),
        'instructions'      => trim((string) ($_POST['instructions'] ?? '')),
        'duration_min'      => (int) ($_POST['duration_min'] ?? 0),
        'max_violations'    => max(0, (int) ($_POST['max_violations'] ?? 0)),
        'shuffle_questions' => !empty($_POST['shuffle_questions']) ? 1 : 0,
        'shuffle_options'   => !empty($_POST['shuffle_options']) ? 1 : 0,
        'show_result'       => !empty($_POST['show_result']) ? 1 : 0,
        'published'         => !empty($_POST['published']) ? 1 : 0,
        'access'            => ($_POST['access'] ?? '') === 'all' ? 'all' : 'assigned',
        'available_from'    => parse_dt($_POST['available_from'] ?? ''),
        'available_until'   => parse_dt($_POST['available_until'] ?? ''),
        'fixed_end'         => !empty($_POST['fixed_end']) ? 1 : 0,
        'pass_marks'        => trim((string) ($_POST['pass_marks'] ?? '')) === '' ? null : (float) $_POST['pass_marks'],
        'profile_std'       => implode(',', array_values(array_intersect(array_keys(PROFILE_STD), (array) ($_POST['profile_std'] ?? [])))),
        'profile_custom'    => trim((string) ($_POST['profile_custom'] ?? '')),
        'browsers'          => ($_POST['browsers'] ?? '') === 'chrome_edge' ? 'chrome_edge' : 'any',
        'open_link'         => !empty($_POST['open_link']) ? 1 : 0,
        'open_token'        => ($exam['open_token'] ?? '') ?: random_token(16),
        'require_seb'       => !empty($_POST['require_seb']) ? 1 : 0,
        'seb_keys'          => trim((string) ($_POST['seb_keys'] ?? '')),
        'proctor_cam'       => !empty($_POST['proctor_cam']) ? 1 : 0,
        'proctor_mic'       => !empty($_POST['proctor_mic']) ? 1 : 0,
        'proctor_screen'    => !empty($_POST['proctor_screen']) ? 1 : 0,
        'single_screen'     => !empty($_POST['single_screen']) ? 1 : 0,
        'snap_interval'     => max(10, min(120, (int) ($_POST['snap_interval'] ?? 20))),
    ];
    if ($f['title'] === '') {
        $errors[] = 'Exam title is required.';
    }
    if ($f['duration_min'] < 1 || $f['duration_min'] > 720) {
        $errors[] = 'Duration must be between 1 and 720 minutes.';
    }
    if ($f['available_from'] !== null && $f['available_until'] !== null && $f['available_until'] <= $f['available_from']) {
        $errors[] = 'The closing time must be after the opening time.';
    }
    if ($f['seb_keys'] !== '' && !preg_match('/[0-9a-f]{64}/i', $f['seb_keys'])) {
        $errors[] = 'A Safe Exam Browser key must be 64 hexadecimal characters.';
    }
    $sebUp = $_FILES['seb_file'] ?? null;
    if ($sebUp && (int) $sebUp['error'] === UPLOAD_ERR_OK) {
        if (strtolower(pathinfo((string) $sebUp['name'], PATHINFO_EXTENSION)) !== 'seb' || $sebUp['size'] > 2 * 1024 * 1024 || $sebUp['size'] < 20) {
            $errors[] = 'The exam file must be a .seb file (up to 2 MB) created in the Safe Exam Browser Config Tool.';
        }
    } elseif ($sebUp && (int) $sebUp['error'] !== UPLOAD_ERR_NO_FILE) {
        $errors[] = 'The .seb file could not be uploaded (error ' . (int) $sebUp['error'] . ').';
    }
    if (!$errors) {
        $storeSeb = function (int $examId) use ($sebUp): void {
            $dest = seb_config_path($examId);
            if (!empty($_POST['remove_seb_file'])) {
                @unlink($dest);
            }
            if ($sebUp && (int) $sebUp['error'] === UPLOAD_ERR_OK) {
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                move_uploaded_file((string) $sebUp['tmp_name'], $dest);
            }
        };
        $cols = array_keys($f);
        if ($exam) {
            q('UPDATE exams SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?', array_merge(array_values($f), [$id]));
            $storeSeb($id);
            flash('Exam settings saved.', 'ok');
            redirect(admin_url('exams.php'));
        }
        $f['created_at'] = time();
        q('INSERT INTO exams(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
        $newId = (int) db()->lastInsertId();
        $storeSeb($newId);
        flash('Exam created. Now add the questions.', 'ok');
        redirect(admin_url('questions.php?exam_id=' . $newId));
    }
    $exam = array_merge($exam ?: [], $f);
}

$v = $exam ?: [
    'title' => '', 'description' => '', 'instructions' => "1. Do not refresh, close or leave the exam window.\n2. Your answers are saved automatically.\n3. The exam is submitted automatically when time ends.",
    'duration_min' => 60, 'max_violations' => 3, 'shuffle_questions' => 0, 'shuffle_options' => 0, 'show_result' => 0,
    'published' => 0, 'access' => 'assigned', 'available_from' => null, 'available_until' => null, 'fixed_end' => 1,
    'pass_marks' => null, 'profile_std' => 'org', 'profile_custom' => '',
    'browsers' => 'any', 'open_link' => 0, 'open_token' => '',
    'require_seb' => 0, 'seb_keys' => '', 'proctor_cam' => 0, 'proctor_mic' => 0, 'proctor_screen' => 0, 'single_screen' => 0, 'snap_interval' => 20,
];
$hasSebFile = $id && is_file(seb_config_path($id));
$std = array_filter(explode(',', (string) $v['profile_std']));
$hasAttempts = $id && (int) q_val('SELECT COUNT(*) FROM attempts WHERE exam_id = ?', [$id]) > 0;

admin_header($id ? 'Exam settings' : 'Create exam', 'exams');
foreach ($errors as $er) {
    echo '<div class="flash flash-error">' . e($er) . '</div>';
}
if ($hasAttempts) {
    echo '<div class="flash flash-warn">Candidates have already started this exam. Duration changes apply only to new attempts.</div>';
}
?>
<form method="post" class="panel form-grid" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <h2>Basics</h2>
  <label>Exam title <input type="text" name="title" value="<?= e($v['title']) ?>" required maxlength="190"></label>
  <label>Short description (shown on candidate dashboard) <input type="text" name="description" value="<?= e($v['description']) ?>" maxlength="250"></label>
  <label>Instructions (shown before the exam starts)
    <textarea name="instructions" rows="6"><?= e($v['instructions']) ?></textarea></label>

  <h2>Time</h2>
  <div class="row3">
    <label>Duration for each candidate (minutes)
      <input type="number" name="duration_min" min="1" max="720" value="<?= (int) $v['duration_min'] ?>" required>
      <small>The timer starts when the candidate clicks Start and cannot be paused.</small></label>
    <label>Exam opens at (<?= e(date_default_timezone_get()) ?>)
      <input type="datetime-local" name="available_from" value="<?= e(input_dt($v['available_from'] !== null ? (int) $v['available_from'] : null)) ?>">
      <small>Leave empty = open immediately.</small></label>
    <label>Exam closes at (<?= e(date_default_timezone_get()) ?>)
      <input type="datetime-local" name="available_until" value="<?= e(input_dt($v['available_until'] !== null ? (int) $v['available_until'] : null)) ?>">
      <small>Nobody can start after this time. Leave empty = no end.</small></label>
  </div>
  <label class="check"><input type="checkbox" name="fixed_end" value="1" <?= (int) $v['fixed_end'] ? 'checked' : '' ?>>
    Hard stop at the closing time: a candidate who starts late gets only the time that is left before the exam closes (everyone is auto-submitted at the closing time).</label>

  <h2>Access</h2>
  <label>Who can take this exam?
    <select name="access">
      <option value="assigned" <?= $v['access'] === 'assigned' ? 'selected' : '' ?>>Only candidates I add (personal links / login)</option>
      <option value="all" <?= $v['access'] === 'all' ? 'selected' : '' ?>>Any candidate account that can log in</option>
    </select></label>
  <label class="check"><input type="checkbox" name="open_link" value="1" <?= (int) $v['open_link'] ? 'checked' : '' ?>>
    <b>Single open link for everyone.</b> Anyone with the link enters their name and details, submits, and the exam starts. No candidate list needed.</label>
  <?php if ($exam && (int) $v['open_link'] && !empty($exam['open_token'])): ?>
    <div class="linkrow"><input type="text" readonly class="linkbox wide" value="<?= e((string) exam_open_link($exam)) ?>"> <button type="button" class="btn small copy-btn">Copy</button></div>
  <?php elseif ((int) $v['open_link']): ?><p class="muted small">The link appears here after you save.</p><?php endif; ?>
  <label>Browser candidates may use
    <select name="browsers">
      <option value="any" <?= $v['browsers'] === 'any' ? 'selected' : '' ?>>Any desktop browser</option>
      <option value="chrome_edge" <?= $v['browsers'] === 'chrome_edge' ? 'selected' : '' ?>>Google Chrome or Microsoft Edge only (others are asked to switch)</option>
    </select></label>
  <label class="check"><input type="checkbox" name="published" value="1" <?= (int) $v['published'] ? 'checked' : '' ?>> Published (candidates can see and start it). Keep unticked while you are still building the exam.</label>

  <h2>Candidate details form</h2>
  <p class="muted small">Every candidate must fill in these details before the exam. Name, email and mobile number are always asked.</p>
  <div class="checks">
    <?php foreach (PROFILE_STD as $key => $label): ?>
      <label class="check"><input type="checkbox" name="profile_std[]" value="<?= e($key) ?>" <?= in_array($key, $std, true) ? 'checked' : '' ?>> <?= e($label) ?></label>
    <?php endforeach; ?>
  </div>
  <label>Extra fields you want to ask (one label per line, e.g. "Roll number", "Department")
    <textarea name="profile_custom" rows="3"><?= e($v['profile_custom']) ?></textarea></label>

  <h2>Lockdown &amp; proctoring</h2>
  <p class="muted small">A web page alone cannot block Alt+Tab, Ctrl+W/T, virtual machines or remote-desktop tools. For that, require <b>Safe Exam Browser</b> (free app, Windows / macOS): the exam then opens only inside it. The camera, microphone and screen options let you review the candidate afterwards.</p>
  <label class="check"><input type="checkbox" name="require_seb" value="1" <?= (int) $v['require_seb'] ? 'checked' : '' ?>>
    <b>Require Safe Exam Browser.</b> Normal browsers are refused.</label>
  <?php if ($exam): ?>
    <p><a class="btn" href="<?= e(admin_url('seb_setup.php?exam_id=' . (int) $exam['id'])) ?>">Set up Safe Exam Browser (creates the exam file for you)</a>
      <span class="muted small">Status: <?= $hasSebFile && (count(seb_learned($exam)) >= 3 || trim((string) $v['seb_keys']) !== '') ? '<b class="ok-t">ready</b>' : '<b class="bad-t">not set up yet</b>' ?></span></p>
  <?php else: ?><p class="muted small">Save the exam first, then a button to create the Safe Exam Browser file appears here.</p><?php endif; ?>
  <details><summary class="small">Advanced: use my own file and key (made in the SEB Config Tool)</summary>
  <label>Allowed Safe Exam Browser key(s), one per line
    <textarea name="seb_keys" rows="2" placeholder="64-character Config Key or Browser Exam Key"><?= e($v['seb_keys']) ?></textarea>
    <small>From the SEB Config Tool: the <b>Config Key</b> or the <b>Browser Exam Key</b>. Candidates whose SEB does not match are refused.</small></label>
  <label>Exam file for candidates (.seb) <input type="file" name="seb_file" accept=".seb">
    <small>Replaces the file created by the setup button.
    <?php if ($hasSebFile): ?><br><b>A file is already stored.</b> <label class="check"><input type="checkbox" name="remove_seb_file" value="1"> remove it</label><?php endif; ?></small></label>
  </details>
  <div class="checks">
    <label class="check"><input type="checkbox" name="proctor_cam" value="1" <?= (int) $v['proctor_cam'] ? 'checked' : '' ?>> Webcam: candidate must allow the camera; a photo is saved at every interval</label>
    <label class="check"><input type="checkbox" name="proctor_mic" value="1" <?= (int) $v['proctor_mic'] ? 'checked' : '' ?>> Microphone: candidate must allow the microphone; audio is recorded in 30-second clips</label>
    <label class="check"><input type="checkbox" name="proctor_screen" value="1" <?= (int) $v['proctor_screen'] ? 'checked' : '' ?>> Screen: candidate must share the <b>entire screen</b>; a screenshot is saved at every interval (usually not available inside Safe Exam Browser, which has its own screen lock)</label>
    <label class="check"><input type="checkbox" name="single_screen" value="1" <?= (int) $v['single_screen'] ? 'checked' : '' ?>> Allow only one monitor (detected in Chrome / Edge; a second monitor counts as a warning)</label>
  </div>
  <label>Capture interval (seconds, 10 to 120)
    <input type="number" name="snap_interval" min="10" max="120" value="<?= (int) $v['snap_interval'] ?>">
    <small>Shorter = better coverage but more storage (about 20 KB per webcam photo, 60 KB per screenshot).</small></label>
  <p class="muted small">Losing the camera, microphone or screen sharing during the exam shows a blocking warning and counts as a violation until the candidate switches it on again.</p>

  <h2>Rules &amp; results</h2>
  <div class="row3">
    <label>Warnings allowed before auto-submit
      <input type="number" name="max_violations" min="0" max="20" value="<?= (int) $v['max_violations'] ?>">
      <small>Leaving full screen / switching tab = 1 warning. The next one after this limit submits the exam. 0 = only record, never auto-submit.</small></label>
    <label>Pass marks (optional)
      <input type="number" step="0.01" name="pass_marks" value="<?= $v['pass_marks'] !== null ? e($v['pass_marks']) : '' ?>"></label>
  </div>
  <div class="checks">
    <label class="check"><input type="checkbox" name="shuffle_questions" value="1" <?= (int) $v['shuffle_questions'] ? 'checked' : '' ?>> Shuffle question order inside each section (different for every candidate)</label>
    <label class="check"><input type="checkbox" name="shuffle_options" value="1" <?= (int) $v['shuffle_options'] ? 'checked' : '' ?>> Shuffle MCQ options</label>
    <label class="check"><input type="checkbox" name="show_result" value="1" <?= (int) $v['show_result'] ? 'checked' : '' ?>> Show the score to the candidate after submission (if the exam has descriptive questions, only after you mark the evaluation as done)</label>
  </div>
  <div class="actions"><button class="btn primary" type="submit">Save exam</button> <a class="btn" href="<?= e(admin_url('exams.php')) ?>">Cancel</a></div>
</form>
<?php admin_footer();
