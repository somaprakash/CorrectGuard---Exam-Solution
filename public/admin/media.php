<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/../../app/exam_lib.php';
require_admin();

/* Serves one stored webcam / screen image or audio clip to a signed-in admin. The files themselves are outside public/. */
$row = q_one('SELECT * FROM media WHERE id = ?', [(int) ($_GET['id'] ?? 0)]);
$file = $row ? media_dir((int) $row['attempt_id']) . '/' . basename((string) $row['file']) : '';
if (!$row || !is_file($file)) {
    http_response_code(404);
    exit('Not found.');
}
header('Content-Type: ' . ($row['kind'] === 'audio' ? 'audio/webm' : 'image/jpeg'));
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
