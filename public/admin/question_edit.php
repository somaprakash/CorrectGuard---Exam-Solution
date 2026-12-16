<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$examId = (int) ($_GET['exam_id'] ?? 0);
$exam = get_exam($examId);
if (!$exam) {
    redirect(admin_url('exams.php'));
}
$id = (int) ($_GET['id'] ?? 0);
$q = $id ? q_one('SELECT * FROM questions WHERE id = ? AND exam_id = ?', [$id, $examId]) : null;
if ($id && !$q) {
    flash('Question not found.', 'error');
    redirect(admin_url('questions.php?exam_id=' . $examId));
}
$existingOpts = $q ? q_all('SELECT * FROM options WHERE question_id = ? ORDER BY position, id', [$id]) : [];
$errors = [];

/** Validate + store an uploaded question image. Returns [filename|null, error|null]. */
function save_question_image(?array $f): array
{
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
        return [null, 'Image upload failed or is larger than 2 MB.'];
    }
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$ext) {
        return [null, 'Only JPG, PNG, GIF or WEBP images are allowed.'];
    }
    if (!is_dir(UPLOAD_DIR . '/q')) {
        @mkdir(UPLOAD_DIR . '/q', 0775, true);
    }
    $name = random_token(12) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . '/q/' . $name)) {
        return [null, 'Could not save the image (is public/uploads/q writable?).'];
    }
    return [$name, null];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $type = (string) ($_POST['qtype'] ?? 'single');
    $texts = (array) ($_POST['opt_text'] ?? []);
    $oids = (array) ($_POST['opt_id'] ?? []);
    $correctIdx = array_map('intval', (array) ($_POST['correct'] ?? []));

    $rows = [];
    foreach ($texts as $i => $t) {
        $t = trim((string) $t);
        if ($t !== '') {
            $rows[] = ['id' => (int) ($oids[$i] ?? 0), 'text' => $t, 'correct' => in_array((int) $i, $correctIdx, true)];
        }
    }
    $f = [
        'section'    => trim((string) ($_POST['section'] ?? '')) ?: 'General',
        'qtype'      => $type,
        'text'       => trim((string) ($_POST['text'] ?? '')),
        'marks'      => (float) ($_POST['marks'] ?? 1),
        'negative'   => abs((float) ($_POST['negative'] ?? 0)),
        'tolerance'  => abs((float) ($_POST['tolerance'] ?? 0)),
        'answer_key' => $type === 'text' ? trim((string) ($_POST['answer_text'] ?? '')) : trim((string) ($_POST['answer_num'] ?? '')),
    ];
    $err = validate_question($f, $rows);
    [$newImg, $imgErr] = save_question_image($_FILES['image'] ?? null);
    if ($imgErr) {
        $err = $err ?: $imgErr;
    }
    if ($err) {
        $errors[] = $err;
        if ($newImg) {
            @unlink(UPLOAD_DIR . '/q/' . $newImg);
        }
        $q = array_merge($q ?: ['image' => null, 'position' => 0], $f);
        $existingOpts = array_map(fn($r) => ['id' => $r['id'], 'text' => $r['text'], 'is_correct' => $r['correct'] ? 1 : 0], $rows);
    } else {
        $isChoice = in_array($type, ['single', 'multiple'], true);
        $pdo = db();
        $pdo->beginTransaction();
        if ($id) {
            $image = $q['image'];
            if (!empty($_POST['remove_image']) || $newImg) {
                if ($image) {
                    @unlink(UPLOAD_DIR . '/q/' . basename((string) $image));
                }
                $image = $newImg;
            }
            $pos = trim((string) ($_POST['position'] ?? '')) === '' ? (int) $q['position'] : (int) $_POST['position'];
            q(
                'UPDATE questions SET section = ?, qtype = ?, text = ?, image = ?, marks = ?, negative = ?, answer_key = ?, tolerance = ?, position = ? WHERE id = ?',
                [$f['section'], $type, $f['text'], $image, $f['marks'], $f['negative'], in_array($type, ['numeric', 'text'], true) ? $f['answer_key'] : null, $f['tolerance'], $pos, $id]
            );
            // Update options in place so already-saved candidate answers keep pointing at the right option.
            $keep = [];
            if ($isChoice) {
                $have = array_column(q_all('SELECT id FROM options WHERE question_id = ?', [$id]), 'id');
                foreach ($rows as $i => $r) {
                    if ($r['id'] && in_array((string) $r['id'], array_map('strval', $have), true)) {
                        q('UPDATE options SET text = ?, is_correct = ?, position = ? WHERE id = ? AND question_id = ?', [$r['text'], $r['correct'] ? 1 : 0, $i, $r['id'], $id]);
                        $keep[] = $r['id'];
                    } else {
                        q('INSERT INTO options(question_id, text, is_correct, position) VALUES(?,?,?,?)', [$id, $r['text'], $r['correct'] ? 1 : 0, $i]);
                        $keep[] = (int) $pdo->lastInsertId();
                    }
                }
            }
            foreach (q_all('SELECT id FROM options WHERE question_id = ?', [$id]) as $o) {
                if (!in_array((int) $o['id'], array_map('intval', $keep), true)) {
                    q('DELETE FROM options WHERE id = ?', [(int) $o['id']]);
                }
            }
            $pdo->commit();
            flash('Question updated.', 'ok');
        } else {
            $f['image'] = $newImg;
            create_question($examId, $f, $rows);
            $pdo->commit();
            flash('Question added. You can add the next one.', 'ok');
            if (!empty($_POST['save_new'])) {
                redirect(admin_url('question_edit.php?exam_id=' . $examId));
            }
        }
        redirect(admin_url('questions.php?exam_id=' . $examId));
    }
}

$sections = array_column(q_all('SELECT DISTINCT section FROM questions WHERE exam_id = ?', [$examId]), 'section');
$v = $q ?: ['section' => $sections ? end($sections) : 'General', 'qtype' => 'single', 'text' => '', 'marks' => 1, 'negative' => 0, 'tolerance' => 0, 'answer_key' => '', 'image' => null, 'position' => ''];
$optRows = $existingOpts ?: [];
while (count($optRows) < 4) {
    $optRows[] = ['id' => 0, 'text' => '', 'is_correct' => 0];
}

admin_header($id ? 'Edit question' : 'Add question', 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; <a href="' . e(admin_url('questions.php?exam_id=' . $examId)) . '">' . e($exam['title']) . '</a></p>';
foreach ($errors as $er) {
    echo '<div class="flash flash-error">' . e($er) . '</div>';
}
?>
<form method="post" enctype="multipart/form-data" class="panel form-grid" id="qform">
  <?= csrf_field() ?>
  <div class="row3">
    <label>Question type
      <select name="qtype" id="qtype">
        <?php foreach (QTYPES as $k => $label): ?>
          <option value="<?= e($k) ?>" <?= $v['qtype'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select></label>
    <label>Section
      <input type="text" name="section" list="sections" value="<?= e($v['section']) ?>" maxlength="100" required>
      <datalist id="sections"><?php foreach ($sections as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?></datalist>
      <small>Candidates see sections as tabs (e.g. Aptitude, Reasoning).</small></label>
    <label>Order number (optional)
      <input type="number" name="position" value="<?= e($v['position']) ?>"><small>Lower numbers come first.</small></label>
  </div>

  <label>Question text
    <textarea name="text" rows="5" required><?= e($v['text']) ?></textarea></label>

  <div class="row3">
    <label>Marks for correct answer <input type="number" step="0.01" min="0.01" name="marks" value="<?= e($v['marks']) ?>" required></label>
    <label>Negative marks for wrong answer <input type="number" step="0.01" min="0" name="negative" value="<?= e($v['negative']) ?>"><small>Enter 0.25 to deduct 0.25. Unanswered questions never lose marks.</small></label>
    <label>Question image (optional, max 2 MB)
      <input type="file" name="image" accept="image/png,image/jpeg,image/gif,image/webp">
      <?php if (!empty($v['image'])): ?>
        <small><img src="<?= e(url('uploads/q/' . $v['image'])) ?>" class="thumb" alt=""><br>
        <label class="check"><input type="checkbox" name="remove_image" value="1"> Remove current image</label></small>
      <?php endif; ?></label>
  </div>

  <div class="qt qt-choice">
    <h3>Options <small class="muted">tick the correct answer<span class="only-multi">(s)</span></small></h3>
    <div id="optList">
      <?php foreach ($optRows as $i => $o): ?>
        <div class="optrow">
          <input type="hidden" name="opt_id[<?= $i ?>]" value="<?= (int) $o['id'] ?>">
          <label class="check small-check"><input type="checkbox" name="correct[]" value="<?= $i ?>" class="correct-box" <?= !empty($o['is_correct']) ? 'checked' : '' ?>> Correct</label>
          <input type="text" name="opt_text[<?= $i ?>]" value="<?= e($o['text']) ?>" placeholder="Option text">
          <button type="button" class="btn small rm-opt">Remove</button>
        </div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn" id="addOpt">+ Add option</button>
  </div>

  <div class="qt qt-numeric">
    <h3>Correct numeric answer</h3>
    <div class="row3">
      <label>Correct value <input type="text" name="answer_num" value="<?= e($q && $q['qtype'] === 'numeric' ? $v['answer_key'] : '') ?>" placeholder="e.g. 60 or 3.14"></label>
      <label>Allowed error (± tolerance) <input type="number" step="any" min="0" name="tolerance" value="<?= e($v['tolerance']) ?>"></label>
    </div>
  </div>

  <div class="qt qt-text">
    <h3>Accepted answers</h3>
    <label>One accepted answer per line (not case-sensitive)
      <textarea name="answer_text" rows="3"><?= e($q && $q['qtype'] === 'text' ? $v['answer_key'] : '') ?></textarea></label>
  </div>

  <div class="qt qt-descriptive">
    <p class="muted">Descriptive answers are not auto-marked. You give marks on the candidate's review page after the exam.</p>
  </div>

  <div class="actions">
    <button class="btn primary" type="submit">Save question</button>
    <?php if (!$id): ?><button class="btn" type="submit" name="save_new" value="1">Save &amp; add another</button><?php endif; ?>
    <a class="btn" href="<?= e(admin_url('questions.php?exam_id=' . $examId)) ?>">Cancel</a>
  </div>
</form>
<?php admin_footer();
