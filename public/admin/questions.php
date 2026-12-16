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
$self = admin_url('questions.php?exam_id=' . $examId);

/** @return array{0:int,1:string[]} imported count + errors */
function import_questions_csv(int $examId, string $path): array
{
    $fh = fopen($path, 'r');
    if (!$fh) {
        return [0, ['Could not read the uploaded file.']];
    }
    $header = fgetcsv($fh);
    if (!$header) {
        return [0, ['The file is empty.']];
    }
    $header[0] = ltrim((string) $header[0], "\xEF\xBB\xBF");
    $cols = [];
    foreach ($header as $i => $h) {
        $cols[strtolower(trim((string) $h))] = $i;
    }
    if (!isset($cols['question'])) {
        return [0, ['The first row must be a header containing at least a "question" column. Download the sample file.']];
    }
    $get = function (array $row, string $name) use ($cols): string {
        return isset($cols[$name]) ? trim((string) ($row[$cols[$name]] ?? '')) : '';
    };
    $imported = 0;
    $errors = [];
    $line = 1;
    db()->beginTransaction();
    try {
        while (($row = fgetcsv($fh)) !== false) {
            $line++;
            if ($line > 1001) {
                $errors[] = 'Stopped after 1000 rows.';
                break;
            }
            if (count(array_filter($row, fn($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $type = strtolower($get($row, 'type')) ?: 'single';
            $q = [
                'section' => $get($row, 'section') ?: 'General',
                'qtype' => $type, 'text' => $get($row, 'question'), 'image' => null,
                'marks' => $get($row, 'marks') === '' ? 1 : (float) $get($row, 'marks'),
                'negative' => abs((float) $get($row, 'negative')),
                'tolerance' => (float) $get($row, 'tolerance'),
                'answer_key' => '',
            ];
            $opts = [];
            for ($i = 1; $i <= 10; $i++) {
                $t = $get($row, 'option' . $i);
                if ($t !== '') {
                    $opts[] = ['text' => $t, 'correct' => false];
                }
            }
            $correct = $get($row, 'correct');
            if (in_array($type, ['single', 'multiple'], true)) {
                foreach (preg_split('/[\s,;|]+/', $correct, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
                    $idx = ctype_digit($tok) ? (int) $tok - 1 : (ctype_alpha($tok) && strlen($tok) === 1 ? ord(strtoupper($tok)) - 65 : -1);
                    if (isset($opts[$idx])) {
                        $opts[$idx]['correct'] = true;
                    }
                }
            } else {
                $q['answer_key'] = $correct;
            }
            $err = validate_question($q, $opts);
            if ($err) {
                $errors[] = 'Row ' . $line . ': ' . $err;
                continue;
            }
            create_question($examId, $q, $opts);
            $imported++;
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        return [0, ['Import failed: ' . $e->getMessage()]];
    } finally {
        fclose($fh);
    }
    return [$imported, $errors];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'delete') {
        $qid = (int) ($_POST['id'] ?? 0);
        $row = q_one('SELECT image FROM questions WHERE id = ? AND exam_id = ?', [$qid, $examId]);
        if ($row) {
            if ($row['image']) {
                @unlink(UPLOAD_DIR . '/q/' . basename((string) $row['image']));
            }
            q('DELETE FROM questions WHERE id = ?', [$qid]);
            flash('Question deleted.', 'ok');
        }
    } elseif ($act === 'import') {
        $f = $_FILES['csv'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
            flash('Choose a CSV file (max 2 MB).', 'error');
        } else {
            [$n, $errs] = import_questions_csv($examId, $f['tmp_name']);
            flash($n . ' question(s) imported.' . ($errs ? ' ' . count($errs) . ' row(s) skipped: ' . implode(' | ', array_slice($errs, 0, 8)) : ''), $errs ? 'warn' : 'ok');
        }
    }
    redirect($self);
}

$qs = q_all('SELECT * FROM questions WHERE exam_id = ? ORDER BY position, id', [$examId]);
$opts = [];
foreach (q_all('SELECT o.* FROM options o JOIN questions q ON q.id = o.question_id WHERE q.exam_id = ? ORDER BY o.position, o.id', [$examId]) as $o) {
    $opts[(int) $o['question_id']][] = $o;
}
$nAttempts = (int) q_val('SELECT COUNT(*) FROM attempts WHERE exam_id = ?', [$examId]);
$total = array_sum(array_map(fn($q) => (float) $q['marks'], $qs));

admin_header('Questions: ' . $exam['title'], 'exams');
echo '<p class="crumbs"><a href="' . e(admin_url('exams.php')) . '">Exams</a> &rsaquo; ' . e($exam['title']) . '</p>';
if ($nAttempts) {
    echo '<div class="flash flash-warn">' . $nAttempts . ' candidate attempt(s) exist. Editing or deleting questions now can change their scores and break their saved answers.</div>';
}
echo '<p><a class="btn primary" href="' . e(admin_url('question_edit.php?exam_id=' . $examId)) . '">+ Add question</a> '
    . '<a class="btn" href="' . e(admin_url('candidates.php?exam_id=' . $examId)) . '">Candidates &amp; links</a> '
    . '<a class="btn" href="' . e(admin_url('exam_edit.php?id=' . $examId)) . '">Exam settings</a></p>';

echo '<div class="panel"><h2>' . count($qs) . ' questions · ' . e(round($total, 2)) . ' total marks</h2><table class="tbl"><tr><th>#</th><th>Section</th><th>Type</th><th>Question</th><th>Marks</th><th>Correct answer</th><th></th></tr>';
$n = 0;
foreach ($qs as $q) {
    $n++;
    $ans = '';
    if (in_array($q['qtype'], ['single', 'multiple'], true)) {
        $parts = [];
        foreach ($opts[(int) $q['id']] ?? [] as $i => $o) {
            if ((int) $o['is_correct']) {
                $parts[] = chr(65 + $i) . '. ' . mb_substr((string) $o['text'], 0, 30);
            }
        }
        $ans = implode(', ', $parts);
    } elseif ($q['qtype'] === 'numeric') {
        $ans = $q['answer_key'] . ((float) $q['tolerance'] > 0 ? ' (±' . $q['tolerance'] . ')' : '');
    } elseif ($q['qtype'] === 'text') {
        $ans = str_replace("\n", ' | ', (string) $q['answer_key']);
    } else {
        $ans = 'Manual evaluation';
    }
    echo '<tr><td>' . $n . '</td><td>' . e($q['section']) . '</td><td><span class="badge">' . e($q['qtype']) . '</span></td>'
        . '<td>' . e(mb_substr((string) $q['text'], 0, 90)) . ($q['image'] ? ' <span class="muted">[image]</span>' : '') . '</td>'
        . '<td>+' . e(round((float) $q['marks'], 2)) . ((float) $q['negative'] > 0 ? ' / −' . e(round((float) $q['negative'], 2)) : '') . '</td>'
        . '<td class="small">' . e($ans) . '</td><td class="acts"><a href="' . e(admin_url('question_edit.php?exam_id=' . $examId . '&id=' . $q['id'])) . '">Edit</a>'
        . '<form method="post" class="inline" data-confirm="Delete this question?">' . csrf_field()
        . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int) $q['id'] . '"><button class="link danger-t" type="submit">Delete</button></form></td></tr>';
}
if (!$qs) {
    echo '<tr><td colspan="7" class="muted">No questions yet. Add them one by one or import a CSV.</td></tr>';
}
echo '</table></div>';
?>
<div class="panel">
  <h2>Import many questions from CSV</h2>
  <p class="muted small">Columns: <code>section, type, question, option1 … option10, correct, marks, negative, tolerance</code>.
    Types: <code>single</code>, <code>multiple</code>, <code>numeric</code>, <code>text</code>, <code>descriptive</code>.
    <code>correct</code> = option number or letter (<code>2</code> or <code>B</code>; <code>1,3</code> for multiple), the number for numeric, accepted answers separated by <code>|</code> for text.
    <a href="<?= e(url('samples/sample_questions.csv')) ?>">Download sample file</a></p>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="import">
    <input type="file" name="csv" accept=".csv,text/csv" required>
    <button class="btn" type="submit">Import</button>
  </form>
</div>
<?php admin_footer();
