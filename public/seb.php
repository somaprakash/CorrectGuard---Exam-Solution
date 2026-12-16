<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

/* Download of the Safe Exam Browser configuration file of an exam, for logged-in candidates only. */
$student = require_student();
$examId = (int) ($_GET['id'] ?? 0);
$exam = get_exam($examId);
$file = seb_config_path($examId);
if (!$exam || !(int) $exam['published'] || !(int) $exam['require_seb'] || !is_file($file)
    || exam_availability($exam, (int) $student['id']) === 'not_assigned') {
    http_response_code(404);
    exit('Not found.');
}
header('Content-Type: application/seb');
header('Content-Disposition: attachment; filename="exam-' . $examId . '.seb"');
header('Content-Length: ' . filesize($file));
header('X-Content-Type-Options: nosniff');
readfile($file);
