<?php
declare(strict_types=1);

const QTYPES = [
    'single'      => 'Multiple choice - ONE correct answer',
    'multiple'    => 'Multiple choice - MORE THAN ONE correct answer',
    'numeric'     => 'Numerical answer (candidate types a number)',
    'text'        => 'Short text answer (auto-checked against accepted answers)',
    'descriptive' => 'Descriptive / long answer (you evaluate manually)',
];

/** Violation types that count towards the warning limit. Everything else is logged only. */
const COUNTED_VIOLATIONS = ['fullscreen_exit', 'tab_switch', 'window_blur', 'page_unload'];

/** Optional candidate-detail fields the admin can switch on per exam. */
const PROFILE_STD = [
    'dob'           => 'Date of birth',
    'gender'        => 'Gender',
    'city'          => 'City / State',
    'org'           => 'College / Organisation',
    'qualification' => 'Qualification / Designation',
];

const ATTEMPT_LABELS = [
    'in_progress'    => 'In progress',
    'submitted'      => 'Submitted',
    'auto_submitted' => 'Auto-submitted (time up)',
    'terminated'     => 'Terminated (violations)',
    'admin_submitted' => 'Submitted by admin',
];

/* =====================================================================
 * Exams / availability
 * ===================================================================== */

function get_exam(int $id): ?array
{
    return q_one('SELECT * FROM exams WHERE id = ?', [$id]);
}

function get_attempt(int $examId, int $studentId): ?array
{
    return q_one('SELECT * FROM attempts WHERE exam_id = ? AND student_id = ?', [$examId, $studentId]);
}

function is_assigned(int $examId, int $studentId): bool
{
    return (bool) q_val('SELECT 1 FROM exam_candidates WHERE exam_id = ? AND student_id = ?', [$examId, $studentId]);
}

/** 'open' | 'unpublished' | 'not_assigned' | 'not_open' | 'closed' */
function exam_availability(array $exam, int $studentId): string
{
    if (!(int) $exam['published']) {
        return 'unpublished';
    }
    if ($exam['access'] === 'assigned' && !is_assigned((int) $exam['id'], $studentId)) {
        return 'not_assigned';
    }
    $now = time();
    if ($exam['available_from'] !== null && $now < (int) $exam['available_from']) {
        return 'not_open';
    }
    if ($exam['available_until'] !== null && $now > (int) $exam['available_until']) {
        return 'closed';
    }
    return 'open';
}

/** Deadline for an attempt that starts at $start. Never later than the window end when fixed_end is on. */
function compute_deadline(array $exam, int $start): int
{
    $d = $start + (int) $exam['duration_min'] * 60;
    if ((int) $exam['fixed_end'] && $exam['available_until'] !== null) {
        $d = min($d, (int) $exam['available_until']);
    }
    return $d;
}

function create_attempt(array $exam, array $student): array
{
    $now = time();
    try {
        q(
            'INSERT INTO attempts(exam_id, student_id, status, started_at, deadline, seed, last_seen, ip, user_agent) VALUES(?,?,?,?,?,?,?,?,?)',
            [
                (int) $exam['id'], (int) $student['id'], 'in_progress', $now, compute_deadline($exam, $now),
                random_int(1, 2147483646), $now, client_ip(), substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190),
            ]
        );
    } catch (PDOException $e) {
        // Two simultaneous requests: the other one already created it.
    }
    return get_attempt((int) $exam['id'], (int) $student['id']);
}

function touch_attempt(int $attemptId): void
{
    q('UPDATE attempts SET last_seen = ? WHERE id = ?', [time(), $attemptId]);
}

function attempt_remaining(array $attempt): int
{
    return max(0, (int) $attempt['deadline'] - time());
}

/* =====================================================================
 * Questions
 * ===================================================================== */

/** Questions in the order this candidate sees them (sections grouped, optional per-attempt shuffle). No answers included. */
function ordered_questions(array $exam, array $attempt): array
{
    $qs = q_all('SELECT * FROM questions WHERE exam_id = ? ORDER BY position, id', [(int) $exam['id']]);
    $optRows = q_all(
        'SELECT o.id, o.question_id, o.text FROM options o JOIN questions q ON q.id = o.question_id
         WHERE q.exam_id = ? ORDER BY o.position, o.id',
        [(int) $exam['id']]
    );
    $opts = [];
    foreach ($optRows as $o) {
        $opts[(int) $o['question_id']][] = ['id' => (int) $o['id'], 'text' => $o['text']];
    }
    $seed = (int) $attempt['seed'];

    $sections = [];
    foreach ($qs as $q) {
        $sections[$q['section']][] = $q;
    }
    $out = [];
    foreach ($sections as $name => $list) {
        if ((int) $exam['shuffle_questions']) {
            usort($list, fn($a, $b) => crc32($seed . ':q' . $a['id']) <=> crc32($seed . ':q' . $b['id']));
        }
        foreach ($list as $q) {
            $o = $opts[(int) $q['id']] ?? [];
            if ((int) $exam['shuffle_options'] && in_array($q['qtype'], ['single', 'multiple'], true)) {
                usort($o, fn($a, $b) => crc32($seed . ':o' . $a['id']) <=> crc32($seed . ':o' . $b['id']));
            }
            $out[] = [
                'id'       => (int) $q['id'],
                'section'  => $q['section'],
                'type'     => $q['qtype'],
                'text'     => $q['text'],
                'image'    => $q['image'] ? url('uploads/q/' . $q['image']) : null,
                'marks'    => (float) $q['marks'],
                'negative' => (float) $q['negative'],
                'options'  => $o,
            ];
        }
    }
    return $out;
}

/** question id => ['type'=>..., 'opt_ids'=>[...]] used to validate saved answers. */
function question_map(int $examId): array
{
    static $cache = [];
    if (isset($cache[$examId])) {
        return $cache[$examId];
    }
    $map = [];
    foreach (q_all('SELECT id, qtype FROM questions WHERE exam_id = ?', [$examId]) as $q) {
        $map[(int) $q['id']] = ['type' => $q['qtype'], 'opt_ids' => []];
    }
    foreach (q_all('SELECT o.id, o.question_id FROM options o JOIN questions q ON q.id = o.question_id WHERE q.exam_id = ?', [$examId]) as $o) {
        $map[(int) $o['question_id']]['opt_ids'][] = (int) $o['id'];
    }
    return $cache[$examId] = $map;
}

/** Validate/normalise a candidate's response. Returns null for "no answer". */
function normalize_response(array $qm, $r)
{
    switch ($qm['type']) {
        case 'single':
            if (is_array($r)) {
                $r = $r[0] ?? null;
            }
            if (is_numeric($r) && in_array((int) $r, $qm['opt_ids'], true)) {
                return (int) $r;
            }
            return null;
        case 'multiple':
            $ids = [];
            foreach ((array) $r as $v) {
                if (is_numeric($v) && in_array((int) $v, $qm['opt_ids'], true)) {
                    $ids[(int) $v] = (int) $v;
                }
            }
            $ids = array_values($ids);
            sort($ids);
            return $ids ?: null;
        case 'numeric':
            $s = trim((string) $r);
            if ($s === '' || !preg_match('/^-?\d{0,15}(\.\d{0,10})?$/', $s)) {
                return null;
            }
            return $s;
        case 'text':
            $s = trim((string) $r);
            return $s === '' ? null : mb_substr($s, 0, 200);
        case 'descriptive':
            $s = trim(str_replace("\r\n", "\n", (string) $r));
            return $s === '' ? null : mb_substr($s, 0, 8000);
    }
    return null;
}

/** Apply a batch of saved answers. Returns number applied. */
function apply_answer_items(array $attempt, array $items): int
{
    $map = question_map((int) $attempt['exam_id']);
    $sql = sql_upsert_answer();
    $n = 0;
    foreach (array_slice($items, 0, 200) as $it) {
        if (!is_array($it)) {
            continue;
        }
        $qid = (int) ($it['qid'] ?? 0);
        if (!isset($map[$qid])) {
            continue;
        }
        $resp = normalize_response($map[$qid], $it['r'] ?? null);
        $seq  = (int) ($it['seq'] ?? 0);
        q($sql, [
            (int) $attempt['id'], $qid,
            $resp === null ? null : json_encode($resp, JSON_UNESCAPED_UNICODE),
            !empty($it['m']) ? 1 : 0, !empty($it['v']) ? 1 : 0, $seq, time(),
        ]);
        $n++;
    }
    return $n;
}

/* =====================================================================
 * Scoring / finalising
 * ===================================================================== */

function norm_text(string $s): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
}

/**
 * Score an attempt. Per question: auto marks (from the answer key) and final marks
 * (manual override if the evaluator set one).
 */
function score_attempt(int $attemptId): array
{
    $att = q_one('SELECT exam_id FROM attempts WHERE id = ?', [$attemptId]);
    $examId = (int) $att['exam_id'];
    $qs = q_all('SELECT * FROM questions WHERE exam_id = ? ORDER BY position, id', [$examId]);

    $correctIds = [];
    $optText = [];
    foreach (q_all('SELECT o.* FROM options o JOIN questions q ON q.id = o.question_id WHERE q.exam_id = ? ORDER BY o.position, o.id', [$examId]) as $o) {
        $optText[(int) $o['question_id']][(int) $o['id']] = $o['text'];
        if ((int) $o['is_correct']) {
            $correctIds[(int) $o['question_id']][] = (int) $o['id'];
        }
    }
    $ans = [];
    foreach (q_all('SELECT * FROM answers WHERE attempt_id = ?', [$attemptId]) as $a) {
        $ans[(int) $a['question_id']] = $a;
    }

    $res = ['auto' => 0.0, 'final' => 0.0, 'max' => 0.0, 'correct' => 0, 'wrong' => 0, 'unattempted' => 0, 'pending_manual' => 0, 'rows' => []];
    foreach ($qs as $q) {
        $qid   = (int) $q['id'];
        $marks = (float) $q['marks'];
        $neg   = abs((float) $q['negative']);
        $a     = $ans[$qid] ?? null;
        $resp  = ($a && $a['response'] !== null) ? json_decode((string) $a['response'], true) : null;

        $verdict = 'unattempted';
        $auto = 0.0;
        if ($resp !== null && $resp !== '' && $resp !== []) {
            switch ($q['qtype']) {
                case 'single':
                    $ok = in_array((int) $resp, $correctIds[$qid] ?? [], true);
                    $verdict = $ok ? 'correct' : 'wrong';
                    break;
                case 'multiple':
                    $given = array_map('intval', (array) $resp);
                    $want = $correctIds[$qid] ?? [];
                    sort($given);
                    sort($want);
                    $verdict = ($given === $want) ? 'correct' : 'wrong';
                    break;
                case 'numeric':
                    if (is_numeric($resp) && is_numeric($q['answer_key'])) {
                        $ok = abs((float) $resp - (float) $q['answer_key']) <= (float) $q['tolerance'] + 1e-9;
                        $verdict = $ok ? 'correct' : 'wrong';
                    } else {
                        $verdict = 'unattempted';
                    }
                    break;
                case 'text':
                    $accepted = array_filter(array_map('norm_text', preg_split('/[|\n]/', (string) $q['answer_key'])));
                    $verdict = in_array(norm_text((string) $resp), $accepted, true) ? 'correct' : 'wrong';
                    break;
                case 'descriptive':
                    $verdict = 'manual';
                    break;
            }
            if ($verdict === 'correct') {
                $auto = $marks;
            } elseif ($verdict === 'wrong') {
                $auto = -$neg;
            }
        }

        $manual = ($a && $a['manual_marks'] !== null) ? (float) $a['manual_marks'] : null;
        $final  = $manual ?? $auto;
        if ($verdict === 'manual' && $manual === null) {
            $res['pending_manual']++;
        }

        $res['auto']  += $auto;
        $res['final'] += $final;
        $res['max']   += $marks;
        if ($verdict === 'correct') {
            $res['correct']++;
        } elseif ($verdict === 'wrong') {
            $res['wrong']++;
        } elseif ($verdict === 'unattempted') {
            $res['unattempted']++;
        }
        $res['rows'][$qid] = [
            'q' => $q, 'resp' => $resp, 'verdict' => $verdict, 'auto' => $auto, 'manual' => $manual,
            'marks' => $final, 'remark' => $a['remark'] ?? null, 'marked' => (int) ($a['marked'] ?? 0),
            'visited' => (int) ($a['visited'] ?? 0),
            'opt_text' => $optText[$qid] ?? [], 'correct_ids' => $correctIds[$qid] ?? [],
        ];
    }
    foreach (['auto', 'final', 'max'] as $k) {
        $res[$k] = round($res[$k], 2);
    }
    return $res;
}

function finalize_attempt(int $attemptId, string $status = 'submitted', ?string $reason = null, ?int $at = null): ?array
{
    $a = q_one('SELECT * FROM attempts WHERE id = ?', [$attemptId]);
    if (!$a || $a['status'] !== 'in_progress') {
        return $a;
    }
    $s = score_attempt($attemptId);
    q(
        "UPDATE attempts SET status = ?, submitted_at = ?, end_reason = ?, auto_score = ?, score = ?, max_score = ?
         WHERE id = ? AND status = 'in_progress'",
        [$status, $at ?? time(), $reason, $s['auto'], $s['final'], $s['max'], $attemptId]
    );
    return q_one('SELECT * FROM attempts WHERE id = ?', [$attemptId]);
}

/** Auto-submit an attempt whose time ran out (lazy: runs whenever somebody looks at it). */
function finalize_if_expired(array $attempt): array
{
    if ($attempt['status'] === 'in_progress' && time() > (int) $attempt['deadline'] + (int) cfg('save_grace_seconds', 5)) {
        $new = finalize_attempt((int) $attempt['id'], 'auto_submitted', 'Time expired', (int) $attempt['deadline']);
        return $new ?: $attempt;
    }
    return $attempt;
}

function finalize_all_expired(): int
{
    $rows = q_all(
        "SELECT * FROM attempts WHERE status = 'in_progress' AND deadline < ?",
        [time() - (int) cfg('save_grace_seconds', 5)]
    );
    foreach ($rows as $r) {
        finalize_if_expired($r);
    }
    return count($rows);
}

/** Recompute the stored score after the evaluator changed manual marks. */
function recompute_scores(int $attemptId): array
{
    $s = score_attempt($attemptId);
    q('UPDATE attempts SET auto_score = ?, score = ?, max_score = ? WHERE id = ?', [$s['auto'], $s['final'], $s['max'], $attemptId]);
    return $s;
}

function exam_has_descriptive(int $examId): bool
{
    return (bool) q_val("SELECT 1 FROM questions WHERE exam_id = ? AND qtype = 'descriptive' LIMIT 1", [$examId]);
}

/** What the candidate may see after finishing (null = nothing). */
function student_result(array $exam, array $attempt): ?array
{
    if (!(int) $exam['show_result'] || $attempt['status'] === 'in_progress') {
        return null;
    }
    if (exam_has_descriptive((int) $exam['id']) && $attempt['eval_status'] !== 'evaluated') {
        return ['pending' => true];
    }
    $s = score_attempt((int) $attempt['id']);
    $pass = $exam['pass_marks'] !== null ? ($s['final'] >= (float) $exam['pass_marks']) : null;
    return [
        'pending' => false, 'score' => $s['final'], 'max' => $s['max'],
        'correct' => $s['correct'], 'wrong' => $s['wrong'], 'unattempted' => $s['unattempted'], 'pass' => $pass,
    ];
}

/* =====================================================================
 * Candidate details (profile) form
 * ===================================================================== */

function profile_fields(array $exam): array
{
    $f = [
        ['key' => 'name',  'label' => 'Full name',     'type' => 'text',  'required' => true],
        ['key' => 'email', 'label' => 'Email address', 'type' => 'email', 'required' => true],
        ['key' => 'phone', 'label' => 'Mobile number', 'type' => 'tel',   'required' => true],
    ];
    $chosen = array_filter(explode(',', (string) ($exam['profile_std'] ?? '')));
    foreach (PROFILE_STD as $key => $label) {
        if (in_array($key, $chosen, true)) {
            $type = $key === 'dob' ? 'date' : ($key === 'gender' ? 'select' : 'text');
            $f[] = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => true];
        }
    }
    $i = 1;
    foreach (preg_split('/\R/', (string) ($exam['profile_custom'] ?? '')) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $f[] = ['key' => 'c' . $i, 'label' => mb_substr($line, 0, 80), 'type' => 'text', 'required' => true];
            $i++;
        }
    }
    return $f;
}

function get_profile(int $examId, int $studentId): ?array
{
    $r = q_one('SELECT * FROM candidate_profiles WHERE exam_id = ? AND student_id = ?', [$examId, $studentId]);
    if (!$r) {
        return null;
    }
    $r['data'] = json_decode((string) $r['data'], true) ?: [];
    return $r;
}

/** Candidate's own typed name if available, else the account name. */
function profile_display_name(?string $json, string $fallback): string
{
    $d = $json ? (json_decode($json, true) ?: []) : [];
    return trim((string) ($d['Full name'] ?? '')) ?: $fallback;
}

/** @return string[] list of error messages (empty = saved) */
function save_profile(array $exam, array $student, array $post): array
{
    $errors = [];
    $data = [];
    foreach (profile_fields($exam) as $f) {
        $v = trim((string) ($post['f_' . $f['key']] ?? ''));
        $v = mb_substr($v, 0, 190);
        if ($v === '' && $f['required']) {
            $errors[] = $f['label'] . ' is required.';
        } elseif ($f['key'] === 'email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        } elseif ($f['key'] === 'phone' && $v !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $v)) {
            $errors[] = 'Enter a valid mobile number.';
        } elseif ($f['key'] === 'dob' && $v !== '') {
            $t = strtotime($v);
            if (!$t || $t > time()) {
                $errors[] = 'Enter a valid date of birth.';
            }
        } elseif ($f['key'] === 'gender' && $v !== '' && !in_array($v, ['Male', 'Female', 'Other', 'Prefer not to say'], true)) {
            $errors[] = 'Select a valid gender option.';
        }
        $data[$f['label']] = $v;
    }
    if ($errors) {
        return $errors;
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    $pdo = db();
    $pdo->beginTransaction();
    q('DELETE FROM candidate_profiles WHERE exam_id = ? AND student_id = ?', [(int) $exam['id'], (int) $student['id']]);
    q(
        'INSERT INTO candidate_profiles(exam_id, student_id, data, ip, submitted_at) VALUES(?,?,?,?,?)',
        [(int) $exam['id'], (int) $student['id'], $json, client_ip(), time()]
    );
    $pdo->commit();
    return [];
}

/* =====================================================================
 * Candidates & invite links
 * ===================================================================== */

/** Find-or-create a candidate account by email and assign them to an exam. Returns [student_id, token]. */
function add_candidate_to_exam(int $examId, string $name, string $email): array
{
    $email = trim($email);
    $name  = trim($name) !== '' ? trim($name) : ($email !== '' ? $email : 'Candidate');
    $roll  = $email !== '' ? $email : 'C' . strtoupper(substr(random_token(4), 0, 8));

    $s = q_one('SELECT * FROM students WHERE roll_no = ?', [$roll]);
    if (!$s) {
        q(
            'INSERT INTO students(roll_no, name, email, password_hash, active, created_at) VALUES(?,?,?,?,1,?)',
            [$roll, $name, $email ?: null, password_hash(random_token(12), PASSWORD_DEFAULT), time()]
        );
        $sid = (int) db()->lastInsertId();
    } else {
        $sid = (int) $s['id'];
    }
    $c = q_one('SELECT token FROM exam_candidates WHERE exam_id = ? AND student_id = ?', [$examId, $sid]);
    if ($c) {
        return [$sid, $c['token']];
    }
    $token = random_token(16);
    q('INSERT INTO exam_candidates(exam_id, student_id, token, created_at) VALUES(?,?,?,?)', [$examId, $sid, $token, time()]);
    return [$sid, $token];
}

function invite_link(string $token): string
{
    return full_url('join.php?t=' . $token);
}

/* =====================================================================
 * Question create / validate / import helpers (admin + CSV + seed)
 * ===================================================================== */

/** @param array{text:string,correct:bool}[] $options  @return string|null error */
function validate_question(array $q, array $options): ?string
{
    if (!isset(QTYPES[$q['qtype']])) {
        return 'Unknown question type.';
    }
    if (trim((string) $q['text']) === '') {
        return 'Question text is required.';
    }
    if ((float) $q['marks'] <= 0) {
        return 'Marks must be greater than 0.';
    }
    if ((float) $q['negative'] < 0) {
        return 'Negative marks cannot be below 0 (enter 0.25 to deduct 0.25).';
    }
    $nonEmpty = array_values(array_filter($options, fn($o) => trim($o['text']) !== ''));
    $nCorrect = count(array_filter($nonEmpty, fn($o) => $o['correct']));
    switch ($q['qtype']) {
        case 'single':
            if (count($nonEmpty) < 2) {
                return 'Add at least 2 options.';
            }
            if ($nCorrect !== 1) {
                return 'Mark exactly ONE option as correct.';
            }
            break;
        case 'multiple':
            if (count($nonEmpty) < 2) {
                return 'Add at least 2 options.';
            }
            if ($nCorrect < 1) {
                return 'Mark at least one option as correct.';
            }
            break;
        case 'numeric':
            if (!is_numeric($q['answer_key'])) {
                return 'Enter the correct numeric answer.';
            }
            break;
        case 'text':
            if (trim((string) $q['answer_key']) === '') {
                return 'Enter at least one accepted answer.';
            }
            break;
    }
    return null;
}

function create_question(int $examId, array $q, array $options): int
{
    $pos = isset($q['position']) ? (int) $q['position']
        : (int) q_val('SELECT COALESCE(MAX(position), 0) + 1 FROM questions WHERE exam_id = ?', [$examId]);
    $isChoice = in_array($q['qtype'], ['single', 'multiple'], true);
    q(
        'INSERT INTO questions(exam_id, section, qtype, text, image, marks, negative, answer_key, tolerance, position) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [
            $examId, trim((string) $q['section']) ?: 'General', $q['qtype'], trim((string) $q['text']), $q['image'] ?? null,
            (float) $q['marks'], (float) $q['negative'],
            in_array($q['qtype'], ['numeric', 'text'], true) ? trim((string) $q['answer_key']) : null,
            (float) ($q['tolerance'] ?? 0), $pos,
        ]
    );
    $qid = (int) db()->lastInsertId();
    if ($isChoice) {
        $i = 0;
        foreach ($options as $o) {
            if (trim($o['text']) === '') {
                continue;
            }
            q('INSERT INTO options(question_id, text, is_correct, position) VALUES(?,?,?,?)', [$qid, trim($o['text']), $o['correct'] ? 1 : 0, $i++]);
        }
    }
    return $qid;
}

/* =====================================================================
 * Demo data
 * ===================================================================== */

function seed_demo(bool $withAdmin): int
{
    if ($withAdmin && !q_val('SELECT COUNT(*) FROM admins')) {
        q(
            'INSERT INTO admins(username, password_hash, created_at) VALUES(?,?,?)',
            ['admin', password_hash('admin123', PASSWORD_DEFAULT), time()]
        );
    }
    q(
        'INSERT INTO exams(title, description, instructions, duration_min, max_violations, shuffle_questions, shuffle_options,
                           show_result, published, access, fixed_end, pass_marks, profile_std, profile_custom, created_at)
         VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            'Demo Aptitude Test', 'Sample exam showing every question type.',
            "1. Do not refresh, close or leave the exam window.\n2. Your answers are saved automatically.\n3. Each wrong answer in a negative-marking question deducts marks.",
            10, 3, 0, 1, 1, 1, 'assigned', 1, 8, 'org,city', 'Roll number', time(),
        ]
    );
    $eid = (int) db()->lastInsertId();

    $mk = fn($t) => ['text' => $t, 'correct' => false];
    $ok = fn($t) => ['text' => $t, 'correct' => true];

    create_question($eid, ['section' => 'Quantitative Aptitude', 'qtype' => 'single', 'text' => 'What is 15% of 240?', 'marks' => 2, 'negative' => 0.5, 'answer_key' => ''],
        [$mk('24'), $mk('30'), $ok('36'), $mk('42')]);
    create_question($eid, ['section' => 'Quantitative Aptitude', 'qtype' => 'multiple', 'text' => 'Select all prime numbers.', 'marks' => 2, 'negative' => 0.5, 'answer_key' => ''],
        [$ok('2'), $mk('9'), $ok('11'), $mk('15')]);
    create_question($eid, ['section' => 'Quantitative Aptitude', 'qtype' => 'numeric', 'text' => 'A train covers 180 km in 3 hours. What is its speed in km/h?', 'marks' => 2, 'negative' => 0, 'answer_key' => '60', 'tolerance' => 0], []);
    create_question($eid, ['section' => 'Logical Reasoning', 'qtype' => 'single', 'text' => "Find the next number in the series:\n2, 6, 12, 20, ?", 'marks' => 2, 'negative' => 0.5, 'answer_key' => ''],
        [$mk('26'), $ok('30'), $mk('28'), $mk('32')]);
    create_question($eid, ['section' => 'Logical Reasoning', 'qtype' => 'text', 'text' => 'Which vegetable is the odd one out: Apple, Banana, Carrot, Mango? (type one word)', 'marks' => 1, 'negative' => 0, 'answer_key' => 'Carrot'], []);
    create_question($eid, ['section' => 'Written', 'qtype' => 'descriptive', 'text' => 'In 3-4 lines, explain why backups are important for any online system.', 'marks' => 5, 'negative' => 0, 'answer_key' => ''], []);

    add_candidate_to_exam($eid, 'Demo Candidate One', 'candidate1@example.com');
    add_candidate_to_exam($eid, 'Demo Candidate Two', 'candidate2@example.com');
    return $eid;
}
