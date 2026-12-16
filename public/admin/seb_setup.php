<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$id = (int) ($_GET['exam_id'] ?? 0);
$exam = get_exam($id);
if (!$exam) {
    flash('Exam not found.', 'error');
    redirect(admin_url('exams.php'));
}
$self = admin_url('seb_setup.php?exam_id=' . $id);
$file = seb_config_path($id);

if (isset($_GET['download'])) {
    if (!is_file($file)) {
        http_response_code(404);
        exit('Create the file first.');
    }
    header('Content-Type: application/seb');
    header('Content-Disposition: attachment; filename="exam-' . $id . '.seb"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'generate') {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        file_put_contents($file, seb_build_config($exam, trim((string) ($_POST['quit_password'] ?? ''))));
        // a new file means a new configuration: what was learned from the old one no longer applies
        q('UPDATE exams SET seb_learned = NULL, require_seb = 1 WHERE id = ?', [$id]);
        seb_learn_stop();
        flash('Exam file created. Now run step 2.', 'ok');
    } elseif ($act === 'learn') {
        if (!is_file($file)) {
            flash('Create the exam file first.', 'error');
        } else {
            seb_learn_start($id);
            flash('Waiting for your Safe Exam Browser for 15 minutes.', 'ok');
        }
    } elseif ($act === 'forget') {
        q('UPDATE exams SET seb_learned = NULL WHERE id = ?', [$id]);
        seb_learn_stop();
        flash('Learned Safe Exam Browser settings cleared.', 'ok');
    }
    redirect($self);
}

$exam = get_exam($id);
$learned = seb_learned($exam);
$hasFile = is_file($file);
$sess = seb_learn_session();
$waiting = $sess !== null && $sess[0] === $id;
$ready = count($learned) >= 3 || (trim((string) $exam['seb_keys']) !== '');

admin_header('Safe Exam Browser setup', 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; <a href="' . e(admin_url('exam_edit.php?id=' . $id)) . '">' . e($exam['title']) . '</a> &rsaquo; Safe Exam Browser</p>';
if ($waiting) {
    echo '<div data-refresh="5" hidden></div>';
}
?>
<div class="panel">
  <h2>Status</h2>
  <p><?php if ($ready): ?><span class="ok-t">Ready.</span> Safe Exam Browser started from this exam's file is accepted.<?php elseif ($waiting): ?><span class="warn-t">Waiting for your Safe Exam Browser...</span> (<?= count($learned) ?> of 3 steps recorded)<?php else: ?><span class="bad-t">Not set up.</span> While "Require Safe Exam Browser" is on, nobody can open this exam until you finish the steps below.<?php endif; ?></p>
  <p class="muted small">Required in the exam settings: <?= (int) $exam['require_seb'] ? '<b>yes</b>' : '<b>no</b> (creating the file switches it on)' ?> · Candidates start from: <code><?= e(seb_start_url($exam)) ?></code></p>
</div>

<form method="post" class="panel">
  <?= csrf_field() ?><input type="hidden" name="action" value="generate">
  <h2>Step 1: create the exam file</h2>
  <p class="muted small">The file locks Safe Exam Browser into the exam: full screen, no Alt+Tab / Ctrl+Esc / Alt+F4 / function keys / right-click / print screen, no virtual machines, no screen sharing, one monitor, no back button. Creating it again resets the setup below.</p>
  <label>Quit password (optional). With a password candidates cannot close Safe Exam Browser during the exam; give it to the invigilator.
    <input type="text" name="quit_password" autocomplete="off" placeholder="leave empty to allow quitting"></label>
  <div class="actions"><button class="btn primary" type="submit"><?= $hasFile ? 'Create the file again' : 'Create exam file' ?></button>
    <?php if ($hasFile): ?><a class="btn" href="<?= e($self . '&download=1') ?>">Download exam-<?= $id ?>.seb</a><?php endif; ?></div>
</form>

<form method="post" class="panel">
  <?= csrf_field() ?><input type="hidden" name="action" value="learn">
  <h2>Step 2: let the server learn it (once)</h2>
  <p>Install <a href="https://safeexambrowser.org/download_en.html" target="_blank" rel="noopener">Safe Exam Browser</a> on <b>this computer or this network</b>, double-click the downloaded file, then press the button below <b>before</b> or within 15 minutes of opening it. Safe Exam Browser walks through three pages by itself and shows "Safe Exam Browser verified". Close it with Ctrl+Q.</p>
  <div class="actions"><button class="btn primary" type="submit" <?= $hasFile ? '' : 'disabled' ?>><?= $waiting ? 'Restart the 15 minute wait' : 'Start waiting' ?></button></div>
  <p class="muted small">Only a Safe Exam Browser on the same internet address as you is accepted while this is running. Learned: <?= count($learned) ?> of 3 steps.</p>
</form>

<form method="post" class="panel" data-confirm="Forget everything learned for this exam?">
  <?= csrf_field() ?><input type="hidden" name="action" value="forget">
  <h2>Step 3: give candidates the file</h2>
  <p>The exam page shows candidates a <b>Download exam file (.seb)</b> button. They install Safe Exam Browser and open that file. Exams with a single open link start straight on the details form; other exams ask for the personal link or code.</p>
  <button class="btn" type="submit">Forget learned settings</button>
</form>
<?php admin_footer();
