<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'begin' && seb_learn_active() && seb_learn_record()) {
    seb_learn_stop();
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><html><head><meta charset="utf-8"><title>Safe Exam Browser setup</title></head><body style="font-family:Arial,sans-serif;padding:40px">'
        . '<h2>Safe Exam Browser verified</h2><p>This Safe Exam Browser configuration is now accepted for the exam. You can close Safe Exam Browser and go back to the admin panel.</p></body></html>');
}

header('Content-Type: application/json; charset=utf-8');

function out(array $d, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Response telling the browser the exam is over (never sends answers keys, only what the candidate may see). */
function finished_payload(array $exam, array $attempt): array
{
    $msg = [
        'submitted'       => 'Your exam has been submitted successfully.',
        'auto_submitted'  => 'Time is up. Your exam was submitted automatically.',
        'terminated'      => 'Your exam was submitted automatically because the allowed number of violations was exceeded.',
        'admin_submitted' => 'Your exam was submitted by the administrator.',
    ];
    return [
        'ok'       => true,
        'finished' => true,
        'status'   => $attempt['status'],
        'message'  => $msg[$attempt['status']] ?? 'Your exam has ended.',
        'result'   => student_result($exam, $attempt),
    ];
}

function build_state(array $exam, array $attempt, array $student): array
{
    $answers = [];
    foreach (q_all('SELECT question_id, response, marked, visited FROM answers WHERE attempt_id = ?', [(int) $attempt['id']]) as $a) {
        $answers[(int) $a['question_id']] = [
            'r' => $a['response'] === null ? null : json_decode((string) $a['response'], true),
            'm' => (int) $a['marked'],
            'v' => (int) $a['visited'],
        ];
    }
    $profile = get_profile((int) $exam['id'], (int) $student['id']);
    return [
        'ok'         => true,
        'finished'   => false,
        'status'     => 'in_progress',
        'attempt_id' => (int) $attempt['id'],
        'exam'       => [
            'id'             => (int) $exam['id'],
            'title'          => $exam['title'],
            'duration_min'   => (int) $exam['duration_min'],
            'max_violations' => (int) $exam['max_violations'],
        ],
        'candidate'  => [
            'name' => profile_display_name($profile ? json_encode($profile['data']) : null, $student['name']),
            'id'   => $student['roll_no'],
        ],
        'remaining'  => attempt_remaining($attempt),
        'violations' => (int) $attempt['violations'],
        'questions'  => ordered_questions($exam, $attempt),
        'answers'    => (object) $answers,
    ];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(['ok' => false, 'error' => 'method', 'message' => 'POST only.'], 405);
}
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in) || !$in) {
    $in = $_POST ?: [];          // media uploads are multipart form posts
}
$token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($in['_csrf'] ?? ''));
if (!csrf_check($token)) {
    out(['ok' => false, 'error' => 'csrf', 'message' => 'Invalid request token. Please reload the page.'], 403);
}
$student = current_student();
if (!$student) {
    out(['ok' => false, 'error' => 'auth', 'message' => 'Your session has ended. You may have logged in on another device.'], 401);
}
$examId = (int) ($in['exam_id'] ?? 0);
$exam = get_exam($examId);
if (!$exam || !(int) $exam['published']) {
    out(['ok' => false, 'error' => 'exam', 'message' => 'This exam is not available.'], 404);
}
$action = (string) ($_GET['action'] ?? '');
$sid = (int) $student['id'];

try {
    /* ---- begin: start a new attempt (irreversible) or resume the running one ---- */
    if ($action === 'begin') {
        if (!browser_ok($exam)) {
            out(['ok' => false, 'error' => 'browser', 'message' => 'This exam must be taken in Google Chrome or Microsoft Edge.'], 403);
        }
        $seb = seb_state($exam);
        if ($seb !== 'ok' && $seb !== 'off') {
            out(['ok' => false, 'error' => 'seb', 'message' => 'This exam can only be opened in Safe Exam Browser.'], 403);
        }
        $attempt = get_attempt($examId, $sid);
        if ($attempt) {
            $attempt = finalize_if_expired($attempt);
        } else {
            $avail = exam_availability($exam, $sid);
            if ($avail !== 'open') {
                out(['ok' => false, 'error' => 'unavailable', 'message' => 'This exam is not open for you right now (' . $avail . ').'], 403);
            }
            if (!get_profile($examId, $sid)) {
                out(['ok' => false, 'error' => 'profile', 'message' => 'Please fill in your candidate details first.'], 400);
            }
            $attempt = create_attempt($exam, $student);
        }
        if ($attempt['status'] !== 'in_progress') {
            out(finished_payload($exam, $attempt));
        }
        touch_attempt((int) $attempt['id']);
        out(build_state($exam, $attempt, $student));
    }

    /* ---- everything else needs a running attempt ---- */
    $attempt = get_attempt($examId, $sid);
    if (!$attempt) {
        out(['ok' => false, 'error' => 'no_attempt', 'message' => 'Exam not started.'], 404);
    }
    $attempt = finalize_if_expired($attempt);
    if ($attempt['status'] !== 'in_progress') {
        out(finished_payload($exam, $attempt));
    }
    $attemptId = (int) $attempt['id'];
    $grace = (int) cfg('save_grace_seconds', 5);
    $withinTime = time() <= (int) $attempt['deadline'] + $grace;

    if ($action === 'ping') {
        touch_attempt($attemptId);
        out(['ok' => true, 'remaining' => attempt_remaining($attempt), 'violations' => (int) $attempt['violations'], 'server_time' => time()]);
    }

    if ($action === 'save') {
        $n = $withinTime ? apply_answer_items($attempt, (array) ($in['items'] ?? [])) : 0;
        touch_attempt($attemptId);
        out(['ok' => true, 'saved' => $n, 'remaining' => attempt_remaining($attempt), 'violations' => (int) $attempt['violations']]);
    }

    if ($action === 'violation') {
        $type = preg_replace('/[^a-z_]/', '', strtolower((string) ($in['type'] ?? 'other'))) ?: 'other';
        $type = substr($type, 0, 40);
        $counted = in_array($type, COUNTED_VIOLATIONS, true) ? 1 : 0;
        $detail = mb_substr((string) ($in['detail'] ?? ''), 0, 180);
        $cid = substr(preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($in['cid'] ?? '')), 0, 60) ?: null;

        // One refresh / close = one warning: the browser reports it as a page unload AND as a tab/full-screen change
        // within the same moment. Count only the first of those events.
        $sameMoment = ['page_unload', 'tab_switch', 'fullscreen_exit', 'window_blur'];
        if ($counted && in_array($type, $sameMoment, true)) {
            $other = $type === 'page_unload' ? array_diff($sameMoment, ['page_unload']) : ['page_unload'];
            $ph = implode(',', array_fill(0, count($other), '?'));
            $dup = q_val(
                "SELECT COUNT(*) FROM violations WHERE attempt_id = ? AND counted = 1 AND created_at >= ? AND type IN ($ph)",
                array_merge([$attemptId, time() - 3], array_values($other))
            );
            if ((int) $dup > 0) {
                $counted = 0;
                $detail = trim('merged with a simultaneous event. ' . $detail);
            }
        }

        $st = q(sql_insert_ignore('violations', ['attempt_id', 'type', 'detail', 'counted', 'client_id', 'created_at']), [$attemptId, $type, $detail, $counted, $cid, time()]);
        $inserted = $st->rowCount() > 0;
        if ($inserted && $counted) {
            q('UPDATE attempts SET violations = violations + 1 WHERE id = ?', [$attemptId]);
        }
        $attempt = get_attempt($examId, $sid);
        $max = (int) $exam['max_violations'];
        if ($counted && $max > 0 && (int) $attempt['violations'] > $max) {
            $attempt = finalize_attempt($attemptId, 'terminated', 'Too many violations (' . $attempt['violations'] . ')');
            out(finished_payload($exam, $attempt));
        }
        out(['ok' => true, 'counted' => (bool) $counted, 'violations' => (int) $attempt['violations'], 'max' => $max, 'remaining' => attempt_remaining($attempt)]);
    }

    if ($action === 'media') {
        $kind = (string) ($in['kind'] ?? '');
        $wanted = ['cam' => 'proctor_cam', 'screen' => 'proctor_screen', 'audio' => 'proctor_mic'];
        if (!isset($wanted[$kind]) || !(int) $exam[$wanted[$kind]]) {
            out(['ok' => false, 'error' => 'media', 'message' => 'Not requested for this exam.'], 400);
        }
        if (!$withinTime || empty($_FILES['file']) || (int) $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            out(['ok' => false, 'error' => 'media', 'message' => 'No file received.'], 400);
        }
        // keep a runaway client from filling the disk: at most one capture per 3 s per kind, 6000 files per attempt
        if ((int) q_val('SELECT COUNT(*) FROM media WHERE attempt_id = ? AND kind = ? AND created_at >= ?', [$attemptId, $kind, time() - 3]) > 0
            || (int) q_val('SELECT COUNT(*) FROM media WHERE attempt_id = ?', [$attemptId]) >= 6000) {
            out(['ok' => true, 'skipped' => true]);
        }
        $mid = save_media($attemptId, $kind, (string) $_FILES['file']['tmp_name']);
        touch_attempt($attemptId);
        out($mid ? ['ok' => true, 'id' => $mid] : ['ok' => false, 'error' => 'media', 'message' => 'File rejected.'], $mid ? 200 : 400);
    }

    if ($action === 'submit') {
        if ($withinTime && !empty($in['items'])) {
            apply_answer_items($attempt, (array) $in['items']);
        }
        $timeUp = (($in['reason'] ?? '') === 'time') || !$withinTime;
        $attempt = finalize_attempt($attemptId, $timeUp ? 'auto_submitted' : 'submitted', $timeUp ? 'Time expired' : null, $timeUp ? min(time(), (int) $attempt['deadline']) : null);
        out(finished_payload($exam, $attempt));
    }

    out(['ok' => false, 'error' => 'action', 'message' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log('[examguard api] ' . $e->getMessage());
    out(['ok' => false, 'error' => 'server', 'message' => 'Server error. Your answers are kept on this device and will be retried.'], 500);
}
