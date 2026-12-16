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
$self = admin_url('candidates.php?exam_id=' . $examId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'add') {
        $added = 0;
        $bad = [];
        foreach (preg_split('/\R/', (string) ($_POST['lines'] ?? '')) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Accept "Name, email", "email, Name", "email" or "Name <email>"
            $name = '';
            $email = '';
            if (preg_match('/^(.*?)<([^>]+)>$/', $line, $m)) {
                $name = trim($m[1]);
                $email = trim($m[2]);
            } else {
                foreach (preg_split('/[,;\t]/', $line) as $part) {
                    $part = trim($part);
                    if (filter_var($part, FILTER_VALIDATE_EMAIL)) {
                        $email = $part;
                    } elseif ($name === '') {
                        $name = $part;
                    }
                }
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $bad[] = $line;
                continue;
            }
            add_candidate_to_exam($examId, $name, $email);
            $added++;
        }
        flash($added . ' candidate(s) added.' . ($bad ? ' Skipped (no valid email): ' . implode(' | ', array_slice($bad, 0, 5)) : ''), $bad ? 'warn' : 'ok');
    } elseif ($act === 'remove') {
        $sid = (int) ($_POST['student_id'] ?? 0);
        if (get_attempt($examId, $sid)) {
            flash('This candidate has already started the exam, so they cannot be removed. Delete their attempt from the results page first.', 'error');
        } else {
            q('DELETE FROM exam_candidates WHERE exam_id = ? AND student_id = ?', [$examId, $sid]);
            flash('Candidate removed from this exam.', 'ok');
        }
    } elseif ($act === 'newlink') {
        q('UPDATE exam_candidates SET token = ? WHERE exam_id = ? AND student_id = ?', [random_token(16), $examId, (int) ($_POST['student_id'] ?? 0)]);
        flash('New link generated. The old link no longer works.', 'ok');
    }
    redirect($self);
}

$rows = q_all(
    'SELECT c.token, s.id AS sid, s.name, s.email, s.roll_no, cp.data AS pdata,
            a.status, a.id AS aid
     FROM exam_candidates c JOIN students s ON s.id = c.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = c.exam_id AND cp.student_id = c.student_id
     LEFT JOIN attempts a ON a.exam_id = c.exam_id AND a.student_id = c.student_id
     WHERE c.exam_id = ? ORDER BY s.name',
    [$examId]
);
$window = ($exam['available_from'] || $exam['available_until'])
    ? fmt_dt($exam['available_from'] !== null ? (int) $exam['available_from'] : null) . ' to ' . fmt_dt($exam['available_until'] !== null ? (int) $exam['available_until'] : null)
    : 'any time';

admin_header('Candidates: ' . $exam['title'], 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; ' . e($exam['title']) . '</p>';
if (!(int) $exam['published']) {
    echo '<div class="flash flash-warn">This exam is still a <b>draft</b>. Candidates will see "not available" until you publish it (Exams &rsaquo; Publish).</div>';
}
?>
<div class="panel">
  <h2>Add candidates</h2>
  <p class="muted small">One per line: <code>Full Name, email@example.com</code> (or just the email). Each candidate gets their own personal exam link. Existing candidates are reused, not duplicated.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <textarea name="lines" rows="5" placeholder="Rahul Sharma, rahul@example.com&#10;Priya Singh, priya@example.com" required></textarea>
    <button class="btn primary" type="submit">Add &amp; generate links</button>
  </form>
</div>

<div class="panel">
  <h2><?= count($rows) ?> candidate(s) · personal links</h2>
  <p class="muted small">Send each candidate <b>their own</b> link (the link logs them in, no password needed). Exam time: <?= e($window) ?> · <?= (int) $exam['duration_min'] ?> minutes.
    <a href="<?= e(admin_url('export.php?type=links&exam_id=' . $examId)) ?>">Download all links (CSV)</a></p>
  <table class="tbl">
    <tr><th>Candidate</th><th>Personal link</th><th>Details filled</th><th>Status</th><th></th></tr>
    <?php foreach ($rows as $r):
        $link = invite_link($r['token']);
        $name = profile_display_name($r['pdata'], $r['name']);
        $subject = 'Online exam: ' . $exam['title'];
        $body = "Dear $name,\n\nYou are invited to take the online exam \"" . $exam['title'] . "\".\n\nYour personal exam link (do not share it):\n$link\n\n"
            . 'Exam time: ' . $window . "\nDuration: " . (int) $exam['duration_min'] . " minutes.\n\nUse a laptop/desktop with Chrome, Edge or Firefox and a stable internet connection. "
            . "The exam runs in full screen and the timer cannot be paused once you click Start.\n";
    ?>
      <tr>
        <td><b><?= e($name) ?></b><br><span class="muted small"><?= e($r['email'] ?: $r['roll_no']) ?></span></td>
        <td><input type="text" readonly class="linkbox" value="<?= e($link) ?>">
          <button type="button" class="btn small copy-btn">Copy</button>
          <a class="btn small" href="mailto:<?= e($r['email']) ?>?subject=<?= e(rawurlencode($subject)) ?>&amp;body=<?= e(rawurlencode($body)) ?>">Email</a></td>
        <td><?= $r['pdata'] ? '<span class="badge ok">Yes</span>' : '<span class="badge">No</span>' ?></td>
        <td><?= $r['status'] ? e(ATTEMPT_LABELS[$r['status']] ?? $r['status']) . ' · <a href="' . e(admin_url('attempt.php?id=' . $r['aid'])) . '">Review</a>' : '<span class="muted">Not started</span>' ?></td>
        <td class="acts">
          <form method="post" class="inline" data-confirm="Generate a new link? The old link will stop working.">
            <?= csrf_field() ?><input type="hidden" name="action" value="newlink"><input type="hidden" name="student_id" value="<?= (int) $r['sid'] ?>"><button class="link" type="submit">New link</button></form>
          <?php if (!$r['status']): ?>
          <form method="post" class="inline" data-confirm="Remove this candidate from the exam?">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="student_id" value="<?= (int) $r['sid'] ?>"><button class="link danger-t" type="submit">Remove</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="5" class="muted">No candidates added yet.</td></tr><?php endif; ?>
  </table>
</div>

<div class="panel">
  <h2>Common exam link</h2>
  <p class="muted small">Candidates who have a login ID and password (Admin &rsaquo; Candidates) can also open this link and log in:</p>
  <input type="text" readonly class="linkbox wide" value="<?= e(full_url('exam.php?id=' . $examId)) ?>"> <button type="button" class="btn small copy-btn">Copy</button>
</div>
<?php admin_footer();
