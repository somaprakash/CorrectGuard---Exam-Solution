<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
$admin = require_admin();

$examId = (int) ($_GET['exam_id'] ?? 0);
$exam = get_exam($examId);
if (!$exam) {
    http_response_code(404);
    exit('Exam not found');
}
$type = (string) ($_GET['type'] ?? 'results');

/** Stop spreadsheet formula injection from candidate-typed values. */
function csv_safe($v): string
{
    $s = (string) $v;
    return ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) ? "'" . $s : $s;
}

$slug = preg_replace('/[^A-Za-z0-9]+/', '_', $exam['title']);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $slug . '_' . $type . '_' . date('Ymd_His') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");

if ($type === 'links') {
    fputcsv($out, ['Name', 'Email', 'Personal exam link']);
    foreach (q_all('SELECT s.name, s.email, c.token FROM exam_candidates c JOIN students s ON s.id = c.student_id WHERE c.exam_id = ? ORDER BY s.name', [$examId]) as $r) {
        fputcsv($out, [csv_safe($r['name']), csv_safe($r['email']), invite_link($r['token'])]);
    }
    exit;
}

finalize_all_expired();
$rows = q_all(
    'SELECT a.*, s.name AS acc_name, s.roll_no, s.email AS acc_email, cp.data AS pdata
     FROM attempts a JOIN students s ON s.id = a.student_id
     LEFT JOIN candidate_profiles cp ON cp.exam_id = a.exam_id AND cp.student_id = a.student_id
     WHERE a.exam_id = ? ORDER BY a.score DESC, a.id',
    [$examId]
);
$labels = [];
foreach ($rows as $r) {
    foreach (array_keys($r['pdata'] ? (json_decode((string) $r['pdata'], true) ?: []) : []) as $l) {
        $labels[$l] = true;
    }
}
$labels = array_keys($labels);
$pm = $exam['pass_marks'] !== null ? (float) $exam['pass_marks'] : null;
fputcsv($out, array_merge(['Login ID'], $labels, ['Status', 'Score', 'Max score', 'Auto score', 'Result', 'Warnings', 'Started', 'Submitted', 'Evaluation', 'Remarks', 'IP']));
foreach ($rows as $r) {
    $d = $r['pdata'] ? (json_decode((string) $r['pdata'], true) ?: []) : [];
    $line = [csv_safe($r['roll_no'])];
    foreach ($labels as $l) {
        $line[] = csv_safe($d[$l] ?? '');
    }
    $line[] = ATTEMPT_LABELS[$r['status']] ?? $r['status'];
    $line[] = $r['score'] !== null ? round((float) $r['score'], 2) : '';
    $line[] = $r['max_score'] !== null ? round((float) $r['max_score'], 2) : '';
    $line[] = $r['auto_score'] !== null ? round((float) $r['auto_score'], 2) : '';
    $line[] = ($pm !== null && $r['score'] !== null) ? ((float) $r['score'] >= $pm ? 'Pass' : 'Fail') : '';
    $line[] = (int) $r['violations'];
    $line[] = date('Y-m-d H:i:s', (int) $r['started_at']);
    $line[] = $r['submitted_at'] ? date('Y-m-d H:i:s', (int) $r['submitted_at']) : '';
    $line[] = $r['status'] === 'in_progress' ? '' : $r['eval_status'];
    $line[] = csv_safe($r['eval_remarks']);
    $line[] = $r['ip'];
    fputcsv($out, $line);
}
fclose($out);
