<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$id = (int) ($_GET['id'] ?? 0);
$att = q_one('SELECT * FROM attempts WHERE id = ?', [$id]);
if (!$att) {
    flash('Attempt not found.', 'error');
    redirect(admin_url('exams.php'));
}
$att = finalize_if_expired($att);
$exam = get_exam((int) $att['exam_id']);
$self = admin_url('attempt.php?id=' . $id);
$resultsUrl = admin_url('results.php?exam_id=' . (int) $exam['id']);

/* ---------- actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $act = (string) ($_POST['action'] ?? '');

    if ($act === 'save_eval' || $act === 'save_next') {
        $mm = (array) ($_POST['mm'] ?? []);
        $rm = (array) ($_POST['rm'] ?? []);
        foreach (q_all('SELECT id, marks, negative FROM questions WHERE exam_id = ?', [(int) $exam['id']]) as $qq) {
            $qid = (int) $qq['id'];
            if (!array_key_exists($qid, $mm) && !array_key_exists($qid, $rm)) {
                continue;
            }
            $raw = trim((string) ($mm[$qid] ?? ''));
            $manual = ($raw === '' || !is_numeric($raw)) ? null : max(-abs((float) $qq['negative']), min((float) $qq['marks'], (float) $raw));
            $remark = trim((string) ($rm[$qid] ?? ''));
            $remark = $remark === '' ? null : mb_substr($remark, 0, 500);
            if (q_val('SELECT 1 FROM answers WHERE attempt_id = ? AND question_id = ?', [$id, $qid])) {
                q('UPDATE answers SET manual_marks = ?, remark = ? WHERE attempt_id = ? AND question_id = ?', [$manual, $remark, $id, $qid]);
            } elseif ($manual !== null || $remark !== null) {
                q(
                    'INSERT INTO answers(attempt_id, question_id, response, marked, visited, seq, updated_at, manual_marks, remark) VALUES(?,?,?,?,?,?,?,?,?)',
                    [$id, $qid, null, 0, 0, 0, time(), $manual, $remark]
                );
            }
        }
        $done = !empty($_POST['evaluated']);
        q(
            'UPDATE attempts SET eval_status = ?, eval_remarks = ?, evaluated_at = ? WHERE id = ?',
            [$done ? 'evaluated' : 'pending', mb_substr(trim((string) ($_POST['eval_remarks'] ?? '')), 0, 2000) ?: null, $done ? time() : null, $id]
        );
        if ($att['status'] !== 'in_progress') {
            recompute_scores($id);
        }
        flash('Evaluation saved.', 'ok');
        if ($act === 'save_next') {
            $nx = q_val(
                "SELECT id FROM attempts WHERE exam_id = ? AND status <> 'in_progress' AND eval_status = 'pending' AND id <> ? ORDER BY id LIMIT 1",
                [(int) $exam['id'], $id]
            );
            redirect($nx ? admin_url('attempt.php?id=' . $nx) : $resultsUrl);
        }
    } elseif ($act === 'force_submit' && $att['status'] === 'in_progress') {
        finalize_attempt($id, 'admin_submitted', 'Submitted by admin');
        flash('Exam submitted on behalf of the candidate.', 'ok');
    } elseif ($act === 'add_time') {
        $min = max(1, min(600, (int) ($_POST['minutes'] ?? 0)));
        if ($att['status'] === 'in_progress') {
            q('UPDATE attempts SET deadline = deadline + ? WHERE id = ?', [$min * 60, $id]);
            flash("Added $min minute(s) to the candidate's timer.", 'ok');
        } else {
            q(
                "UPDATE attempts SET status = 'in_progress', deadline = ?, submitted_at = NULL, end_reason = NULL, score = NULL, auto_score = NULL, max_score = NULL, eval_status = 'pending', evaluated_at = NULL WHERE id = ?",
                [time() + $min * 60, $id]
            );
            flash("Attempt re-opened with $min minute(s). The candidate can resume from their link.", 'ok');
        }
    } elseif ($act === 'reset_violations') {
        q('UPDATE attempts SET violations = 0 WHERE id = ?', [$id]);
        flash('Warning counter reset to 0 (the log is kept).', 'ok');
    } elseif ($act === 'delete_attempt') {
        delete_attempt_media($id);
        q('DELETE FROM attempts WHERE id = ?', [$id]);
        flash('Attempt deleted. The candidate can take the exam again.', 'ok');
        redirect($resultsUrl);
    }
    redirect($self);
}

/* ---------- data ---------- */
$stu = q_one('SELECT * FROM students WHERE id = ?', [(int) $att['student_id']]);
$profile = get_profile((int) $exam['id'], (int) $att['student_id']);
$name = profile_display_name($profile ? json_encode($profile['data']) : null, $stu['name']);
$s = score_attempt($id);
$viol = q_all('SELECT * FROM violations WHERE attempt_id = ? ORDER BY id', [$id]);
$running = $att['status'] === 'in_progress';
$pm = $exam['pass_marks'] !== null ? (float) $exam['pass_marks'] : null;
$prev = q_val('SELECT id FROM attempts WHERE exam_id = ? AND id < ? ORDER BY id DESC LIMIT 1', [(int) $exam['id'], $id]);
$next = q_val('SELECT id FROM attempts WHERE exam_id = ? AND id > ? ORDER BY id LIMIT 1', [(int) $exam['id'], $id]);
$all = !empty($_GET['all']);
$lim = $all ? 5000 : 60;
$cnt = ['cam' => 0, 'screen' => 0, 'audio' => 0];
foreach (q_all('SELECT kind, COUNT(*) AS n FROM media WHERE attempt_id = ? GROUP BY kind', [$id]) as $mr) {
    $cnt[$mr['kind']] = (int) $mr['n'];
}
$shots = [];
foreach (array_keys($cnt) as $kind) {
    // newest N, shown oldest first
    $shots[$kind] = array_reverse(q_all('SELECT id, created_at FROM media WHERE attempt_id = ? AND kind = ? ORDER BY id DESC LIMIT ' . $lim, [$id, $kind]));
}
$proctored = exam_proctored($exam) || array_sum($cnt) > 0;
$end = $att['submitted_at'] !== null ? (int) $att['submitted_at'] : ($running ? time() : (int) $att['deadline']);

function show_response(array $row): string
{
    $q = $row['q'];
    $r = $row['resp'];
    if ($r === null || $r === '' || $r === []) {
        return '<span class="muted">Not answered</span>';
    }
    if ($q['qtype'] === 'single') {
        return e($row['opt_text'][(int) $r] ?? '?');
    }
    if ($q['qtype'] === 'multiple') {
        return e(implode(' | ', array_map(fn($i) => $row['opt_text'][(int) $i] ?? '?', (array) $r)));
    }
    if ($q['qtype'] === 'descriptive') {
        return '<div class="pre answerbox">' . e((string) $r) . '</div>';
    }
    return e((string) $r);
}
function show_correct(array $row): string
{
    $q = $row['q'];
    if (in_array($q['qtype'], ['single', 'multiple'], true)) {
        return e(implode(' | ', array_map(fn($i) => $row['opt_text'][$i] ?? '?', $row['correct_ids'])));
    }
    if ($q['qtype'] === 'numeric') {
        return e($q['answer_key']) . ((float) $q['tolerance'] > 0 ? ' (±' . e($q['tolerance']) . ')' : '');
    }
    if ($q['qtype'] === 'text') {
        return e(str_replace("\n", ' | ', (string) $q['answer_key']));
    }
    return '<span class="muted">Manual</span>';
}

admin_header('Candidate review', 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; <a href="' . e($resultsUrl) . '">' . e($exam['title']) . ' results</a> &rsaquo; ' . e($name)
    . ' <span class="pager">' . ($prev ? '<a href="' . e(admin_url('attempt.php?id=' . $prev)) . '">&laquo; previous</a>' : '') . ' '
    . ($next ? '<a href="' . e(admin_url('attempt.php?id=' . $next)) . '">next &raquo;</a>' : '') . '</span></p>';
?>
<div class="two-col">
  <div class="panel">
    <h2>Candidate details</h2>
    <table class="kv">
      <?php if ($profile): foreach ($profile['data'] as $label => $val): ?>
        <tr><th><?= e($label) ?></th><td><?= e($val) ?></td></tr>
      <?php endforeach; else: ?>
        <tr><th>Name</th><td><?= e($stu['name']) ?></td></tr>
        <tr><td colspan="2" class="muted">The candidate did not fill in the details form.</td></tr>
      <?php endif; ?>
      <tr><th>Login ID</th><td><?= e($stu['roll_no']) ?></td></tr>
      <?php if ($profile): ?><tr><th>Details submitted</th><td><?= e(fmt_dt((int) $profile['submitted_at'])) ?> from <?= e($profile['ip']) ?></td></tr><?php endif; ?>
    </table>
  </div>
  <div class="panel">
    <h2>Attempt</h2>
    <table class="kv">
      <tr><th>Status</th><td><b><?= e(ATTEMPT_LABELS[$att['status']] ?? $att['status']) ?></b><?= $att['end_reason'] ? ' · ' . e($att['end_reason']) : '' ?></td></tr>
      <tr><th>Started</th><td><?= e(fmt_dt((int) $att['started_at'])) ?></td></tr>
      <tr><th>Ended / deadline</th><td><?= e($running ? 'Deadline ' . fmt_dt((int) $att['deadline']) : fmt_dt($end)) ?></td></tr>
      <tr><th>Time used</th><td><?= e(fmt_hms(max(0, $end - (int) $att['started_at']))) ?></td></tr>
      <tr><th>Score</th><td><b class="bigscore small-score"><?= e($s['final']) ?> / <?= e($s['max']) ?></b>
        <?php if ($pm !== null && !$running): ?> · <?= $s['final'] >= $pm ? '<span class="ok-t">PASS</span>' : '<span class="bad-t">FAIL</span>' ?> (pass mark <?= e($pm) ?>)<?php endif; ?>
        <br><span class="muted small">Auto-marked: <?= e($s['auto']) ?> · Correct <?= $s['correct'] ?> · Wrong <?= $s['wrong'] ?> · Unattempted <?= $s['unattempted'] ?><?= $s['pending_manual'] ? ' · <b class="bad-t">' . $s['pending_manual'] . ' descriptive answer(s) waiting for your marks</b>' : '' ?></span></td></tr>
      <tr><th>Warnings</th><td><?= (int) $att['violations'] ?> / <?= (int) $exam['max_violations'] ?></td></tr>
      <tr><th>Device</th><td class="small"><?= e($att['ip']) ?> · <?= e($att['user_agent']) ?></td></tr>
    </table>
    <div class="actions-col">
      <?php if ($running): ?>
        <form method="post" class="inline" data-confirm="Submit this candidate's exam now?"><?= csrf_field() ?><input type="hidden" name="action" value="force_submit"><button class="btn" type="submit">Submit now</button></form>
      <?php endif; ?>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="add_time">
        <input type="number" name="minutes" min="1" max="600" value="10" class="tiny"> min
        <button class="btn" type="submit"><?= $running ? 'Add time' : 'Re-open with time' ?></button></form>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset_violations"><button class="btn" type="submit">Reset warnings</button></form>
      <form method="post" class="inline" data-confirm="Delete this attempt and all its answers? The candidate will be able to start the exam again."><?= csrf_field() ?><input type="hidden" name="action" value="delete_attempt"><button class="btn danger" type="submit">Delete attempt (allow retake)</button></form>
    </div>
  </div>
</div>

<?php if ($proctored): ?>
<div class="panel">
  <h2>Proctoring recordings</h2>
  <p class="muted small">Webcam photos: <?= $cnt['cam'] ?> · Screenshots: <?= $cnt['screen'] ?> · Audio clips (30 s each): <?= $cnt['audio'] ?>.
    <?= (max($cnt) > $lim) ? 'Showing the latest ' . $lim . ' of each. <a href="' . e($self . '&all=1') . '">Show all</a>' : ($all ? '<a href="' . e($self) . '">Show latest only</a>' : '') ?>
    <?= $running ? ' · <a href="' . e($self) . '">Refresh</a>' : '' ?></p>
  <?php foreach (['cam' => 'Webcam', 'screen' => 'Screen'] as $kind => $label): if (!(int) $exam['proctor_' . $kind] && !$cnt[$kind]) { continue; } ?>
    <h3><?= e($label) ?></h3>
    <div class="shots">
      <?php foreach ($shots[$kind] as $m): ?>
        <a href="<?= e(admin_url('media.php?id=' . $m['id'])) ?>" target="_blank" rel="noopener"><img loading="lazy" src="<?= e(admin_url('media.php?id=' . $m['id'])) ?>" alt=""><?= e(date('H:i:s', (int) $m['created_at'])) ?></a>
      <?php endforeach; ?>
      <?php if (!$shots[$kind]): ?><span class="muted">Nothing recorded yet.</span><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ((int) $exam['proctor_mic'] || $cnt['audio']): ?>
    <h3>Audio</h3>
    <div class="clips">
      <?php foreach ($shots['audio'] as $m): ?>
        <div><span class="small"><?= e(date('H:i:s', (int) $m['created_at'])) ?></span><audio controls preload="none" src="<?= e(admin_url('media.php?id=' . $m['id'])) ?>"></audio></div>
      <?php endforeach; ?>
      <?php if (!$shots['audio']): ?><span class="muted">Nothing recorded yet.</span><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="panel">
  <h2>Activity &amp; violation log (<?= count($viol) ?>)</h2>
  <table class="tbl"><tr><th>Time</th><th>Event</th><th>Counted as warning</th><th>Detail</th></tr>
  <?php foreach ($viol as $v): ?>
    <tr><td class="small"><?= e(fmt_dt((int) $v['created_at'])) ?></td><td><?= e(str_replace('_', ' ', $v['type'])) ?></td>
      <td><?= (int) $v['counted'] ? '<span class="bad-t">Yes</span>' : 'No' ?></td><td class="small"><?= e($v['detail']) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$viol): ?><tr><td colspan="4" class="muted">Clean attempt: no violations recorded.</td></tr><?php endif; ?>
  </table>
</div>

<form method="post" class="panel">
  <?= csrf_field() ?>
  <h2>Answer sheet &amp; evaluation</h2>
  <p class="muted small">"Auto" is the marks from the answer key. Type a value in <b>Your marks</b> only to override it (leave blank to keep the automatic marks). Descriptive answers need your marks.</p>
  <table class="tbl evaltbl">
    <tr><th>#</th><th>Question</th><th>Candidate's answer</th><th>Correct answer</th><th>Auto</th><th>Your marks</th><th>Remark</th></tr>
    <?php $n = 0; foreach ($s['rows'] as $qid => $row): $n++; $q = $row['q']; ?>
      <tr class="v-<?= e($row['verdict']) ?>">
        <td><?= $n ?></td>
        <td><span class="badge"><?= e($q['section']) ?> · <?= e($q['qtype']) ?></span><br><?= nl2br(e(mb_substr((string) $q['text'], 0, 300))) ?>
          <div class="muted small">Max <?= e(round((float) $q['marks'], 2)) ?><?= (float) $q['negative'] > 0 ? ' · negative ' . e(round((float) $q['negative'], 2)) : '' ?></div></td>
        <td><?= show_response($row) ?>
          <div class="small"><?= $row['verdict'] === 'correct' ? '<span class="ok-t">✓ correct</span>' : ($row['verdict'] === 'wrong' ? '<span class="bad-t">✗ wrong</span>' : ($row['verdict'] === 'manual' ? '<span class="warn-t">needs your marks</span>' : '')) ?></div></td>
        <td class="small"><?= show_correct($row) ?></td>
        <td><?= e(round($row['auto'], 2)) ?></td>
        <td><input type="number" step="0.01" class="tiny" name="mm[<?= (int) $qid ?>]" value="<?= $row['manual'] !== null ? e($row['manual']) : '' ?>" placeholder="<?= e(round($row['auto'], 2)) ?>"></td>
        <td><input type="text" name="rm[<?= (int) $qid ?>]" value="<?= e($row['remark']) ?>" maxlength="500" placeholder="optional"></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <label>Overall remarks (visible to admins only)
    <textarea name="eval_remarks" rows="3"><?= e($att['eval_remarks']) ?></textarea></label>
  <label class="check"><input type="checkbox" name="evaluated" value="1" <?= $att['eval_status'] === 'evaluated' ? 'checked' : '' ?>> Evaluation complete for this candidate<?= (int) $exam['show_result'] ? ' (this also releases the score to the candidate)' : '' ?></label>
  <div class="actions">
    <button class="btn primary" type="submit" name="action" value="save_eval">Save evaluation</button>
    <button class="btn" type="submit" name="action" value="save_next">Save &amp; next pending candidate</button>
  </div>
</form>
<?php admin_footer();
