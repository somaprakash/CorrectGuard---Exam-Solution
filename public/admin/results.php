<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$examId = (int) ($_GET['exam_id'] ?? 0);
$exam = get_exam($examId);
if (!$exam) {
    flash('Exam not found.', 'error');
    redirect(admin_url('exams.php'));
}
finalize_all_expired();

$search = trim((string) ($_GET['q'] ?? ''));
$fStatus = (string) ($_GET['status'] ?? '');
$fEval = (string) ($_GET['eval'] ?? '');
$sort = (string) ($_GET['sort'] ?? 'score');

$where = ['a.exam_id = ?'];
$params = [$examId];
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = '(s.name LIKE ? OR s.roll_no LIKE ? OR s.email LIKE ? OR cp.data LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($fStatus === 'running') {
    $where[] = "a.status = 'in_progress'";
} elseif ($fStatus === 'done') {
    $where[] = "a.status <> 'in_progress'";
} elseif ($fStatus === 'violation') {
    $where[] = 'a.violations > 0';
}
if ($fEval === 'pending') {
    $where[] = "a.status <> 'in_progress' AND a.eval_status = 'pending'";
} elseif ($fEval === 'done') {
    $where[] = "a.eval_status = 'evaluated'";
}
$order = ['score' => 'a.score DESC, a.id', 'time' => 'a.started_at DESC', 'violations' => 'a.violations DESC, a.id', 'name' => 's.name'][$sort] ?? 'a.score DESC, a.id';

$rows = q_all(
    'SELECT a.*, s.name AS acc_name, s.roll_no, s.email AS acc_email, cp.data AS pdata
     FROM attempts a JOIN students s ON s.id = a.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = a.exam_id AND cp.student_id = a.student_id
     WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order,
    $params
);

$done = array_filter($rows, fn($r) => $r['status'] !== 'in_progress' && $r['score'] !== null);
$scores = array_map(fn($r) => (float) $r['score'], $done);
$pm = $exam['pass_marks'] !== null ? (float) $exam['pass_marks'] : null;
$passN = $pm !== null ? count(array_filter($scores, fn($s) => $s >= $pm)) : null;

$notStarted = q_all(
    'SELECT s.name, s.email, s.roll_no, cp.data AS pdata FROM exam_candidates c JOIN students s ON s.id = c.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = c.exam_id AND cp.student_id = c.student_id
     WHERE c.exam_id = ? AND NOT EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id = c.exam_id AND a.student_id = c.student_id) ORDER BY s.name',
    [$examId]
);

admin_header('Results: ' . $exam['title'], 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; ' . e($exam['title']) . '</p>';
echo '<div class="stats">'
    . '<div class="stat"><b>' . count($rows) . '</b><span>Attempts shown</span></div>'
    . '<div class="stat"><b>' . count($done) . '</b><span>Completed</span></div>'
    . '<div class="stat"><b>' . ($scores ? round(array_sum($scores) / count($scores), 2) : '—') . '</b><span>Average score</span></div>'
    . '<div class="stat"><b>' . ($scores ? round(max($scores), 2) : '—') . '</b><span>Highest</span></div>'
    . '<div class="stat"><b>' . ($passN !== null && $scores ? $passN . ' / ' . count($scores) : '—') . '</b><span>Passed' . ($pm !== null ? ' (≥ ' . e($pm) . ')' : '') . '</span></div>'
    . '</div>';
?>
<form method="get" class="panel filters">
  <input type="hidden" name="exam_id" value="<?= $examId ?>">
  <input type="text" name="q" value="<?= e($search) ?>" placeholder="Search name / email / phone / any detail">
  <select name="status">
    <option value="">All attempts</option>
    <option value="running" <?= $fStatus === 'running' ? 'selected' : '' ?>>Running now</option>
    <option value="done" <?= $fStatus === 'done' ? 'selected' : '' ?>>Completed</option>
    <option value="violation" <?= $fStatus === 'violation' ? 'selected' : '' ?>>With violations</option>
  </select>
  <select name="eval">
    <option value="">Any evaluation</option>
    <option value="pending" <?= $fEval === 'pending' ? 'selected' : '' ?>>Needs evaluation</option>
    <option value="done" <?= $fEval === 'done' ? 'selected' : '' ?>>Evaluated</option>
  </select>
  <select name="sort">
    <option value="score" <?= $sort === 'score' ? 'selected' : '' ?>>Sort: highest score</option>
    <option value="time" <?= $sort === 'time' ? 'selected' : '' ?>>Sort: latest started</option>
    <option value="violations" <?= $sort === 'violations' ? 'selected' : '' ?>>Sort: most violations</option>
    <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Sort: name</option>
  </select>
  <button class="btn" type="submit">Filter</button>
  <a class="btn" href="<?= e(admin_url('export.php?type=results&exam_id=' . $examId)) ?>">Export CSV (with candidate details)</a>
</form>
<div class="panel">
<table class="tbl">
  <tr><th>Candidate</th><th>Email / phone</th><th>Status</th><th>Score</th><th>Result</th><th>Violations</th><th>Started</th><th>Time used</th><th>Evaluation</th><th></th></tr>
<?php foreach ($rows as $r):
    $d = $r['pdata'] ? (json_decode((string) $r['pdata'], true) ?: []) : [];
    $name = trim((string) ($d['Full name'] ?? '')) ?: $r['acc_name'];
    $end = $r['submitted_at'] !== null ? (int) $r['submitted_at'] : ($r['status'] === 'in_progress' ? time() : (int) $r['deadline']);
    $used = max(0, $end - (int) $r['started_at']);
    $isDone = $r['status'] !== 'in_progress';
    ?>
  <tr>
    <td><b><?= e($name) ?></b><?php if ($name !== $r['acc_name']): ?><br><span class="muted small">account: <?= e($r['acc_name']) ?></span><?php endif; ?></td>
    <td class="small"><?= e($d['Email address'] ?? $r['acc_email']) ?><br><?= e($d['Mobile number'] ?? '') ?></td>
    <td><?= e(ATTEMPT_LABELS[$r['status']] ?? $r['status']) ?></td>
    <td><?= $r['score'] !== null ? '<b>' . e(round((float) $r['score'], 2)) . '</b> / ' . e(round((float) $r['max_score'], 2)) : '—' ?></td>
    <td><?= ($pm !== null && $r['score'] !== null) ? ((float) $r['score'] >= $pm ? '<span class="ok-t">Pass</span>' : '<span class="bad-t">Fail</span>') : '—' ?></td>
    <td><?= (int) $r['violations'] > 0 ? '<span class="bad-t">' . (int) $r['violations'] . '</span>' : '0' ?></td>
    <td class="small"><?= e(fmt_dt((int) $r['started_at'])) ?></td>
    <td class="small"><?= e(fmt_hms($used)) ?></td>
    <td><?= !$isDone ? '—' : ($r['eval_status'] === 'evaluated' ? '<span class="badge ok">Evaluated</span>' : '<span class="badge warn">Pending</span>') ?></td>
    <td><a class="btn small" href="<?= e(admin_url('attempt.php?id=' . $r['id'])) ?>">Review</a></td>
  </tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="10" class="muted">No attempts match.</td></tr><?php endif; ?>
</table>
</div>
<?php if ($notStarted && $search === '' && $fStatus === '' && $fEval === ''): ?>
<div class="panel"><h2>Not started yet (<?= count($notStarted) ?>)</h2>
  <p class="small"><?php foreach ($notStarted as $n) {
      echo e(profile_display_name($n['pdata'], $n['name'])) . ' (' . e($n['email'] ?: $n['roll_no']) . ') &nbsp;·&nbsp; ';
  } ?></p></div>
<?php endif; ?>
<?php admin_footer();
