<?php
declare(strict_types=1);

/** 'mysql' (MySQL / MariaDB, use on cPanel) or 'sqlite' (local testing). */
function db_driver(): string
{
    $d = strtolower((string) (cfg('db')['driver'] ?? 'sqlite'));
    return $d === 'mysql' ? 'mysql' : 'sqlite';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = (array) cfg('db', []);
    if (db_driver() === 'mysql') {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $c['host'] ?? 'localhost',
            (int) ($c['port'] ?? 3306),
            $c['name'] ?? '',
            $c['charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, (string) ($c['user'] ?? ''), (string) ($c['pass'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } else {
        if (!is_dir(DATA_DIR)) {
            @mkdir(DATA_DIR, 0775, true);
        }
        $pdo = new PDO('sqlite:' . DATA_DIR . '/exam.sqlite', null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 8000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
    }
    ensure_schema($pdo);
    return $pdo;
}

/** Prepared statement helper: returns the executed statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function q_val(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

/* ---------- driver specific SQL ---------- */

/** INSERT that silently skips duplicates (unique key). */
function sql_insert_ignore(string $table, array $cols): string
{
    $kw = db_driver() === 'mysql' ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
    return $kw . ' ' . $table . '(' . implode(',', $cols) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')';
}

/**
 * Save an answer. Params order: attempt_id, question_id, response, marked, visited, seq, updated_at.
 * An older write (smaller seq) never overwrites a newer one; "visited" can only go 0 -> 1.
 */
function sql_upsert_answer(): string
{
    if (db_driver() === 'mysql') {
        return 'INSERT INTO answers(attempt_id, question_id, response, marked, visited, seq, updated_at) VALUES(?,?,?,?,?,?,?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'response = IF(VALUES(seq) >= seq, VALUES(response), response), '
            . 'marked = IF(VALUES(seq) >= seq, VALUES(marked), marked), '
            . 'updated_at = IF(VALUES(seq) >= seq, VALUES(updated_at), updated_at), '
            . 'visited = GREATEST(visited, VALUES(visited)), '
            . 'seq = IF(VALUES(seq) >= seq, VALUES(seq), seq)';
    }
    return 'INSERT INTO answers(attempt_id, question_id, response, marked, visited, seq, updated_at) VALUES(?,?,?,?,?,?,?) '
        . 'ON CONFLICT(attempt_id, question_id) DO UPDATE SET '
        . 'response = excluded.response, marked = excluded.marked, updated_at = excluded.updated_at, '
        . 'visited = MAX(answers.visited, excluded.visited), seq = excluded.seq '
        . 'WHERE excluded.seq >= answers.seq';
}

/* ---------- schema ---------- */

function schema_statements(string $drv): array
{
    $my  = $drv === 'mysql';
    $ID  = $my ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $FK  = $my ? 'BIGINT NOT NULL' : 'INTEGER NOT NULL';
    $TS  = $my ? 'BIGINT' : 'INTEGER';
    $S   = $my ? 'VARCHAR(190)' : 'TEXT';
    $L   = $my ? 'MEDIUMTEXT' : 'TEXT';
    $R   = $my ? 'DOUBLE' : 'REAL';
    $ci  = $my ? '' : ' COLLATE NOCASE';
    $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    return [
        "CREATE TABLE IF NOT EXISTS meta(k $S NOT NULL PRIMARY KEY, v $S)$eng",

        "CREATE TABLE IF NOT EXISTS admins(
            id $ID, username $S NOT NULL UNIQUE, password_hash $S NOT NULL, created_at $TS NOT NULL)$eng",

        "CREATE TABLE IF NOT EXISTS students(
            id $ID, roll_no $S$ci NOT NULL UNIQUE, name $S NOT NULL, email $S, password_hash $S NOT NULL,
            active INTEGER NOT NULL DEFAULT 1, current_session $S, created_at $TS NOT NULL)$eng",

        "CREATE TABLE IF NOT EXISTS exams(
            id $ID, title $S NOT NULL, description TEXT, instructions $L,
            duration_min INTEGER NOT NULL DEFAULT 60, max_violations INTEGER NOT NULL DEFAULT 3,
            shuffle_questions INTEGER NOT NULL DEFAULT 0, shuffle_options INTEGER NOT NULL DEFAULT 0,
            show_result INTEGER NOT NULL DEFAULT 0, published INTEGER NOT NULL DEFAULT 0,
            access $S NOT NULL DEFAULT 'assigned',
            available_from $TS, available_until $TS, fixed_end INTEGER NOT NULL DEFAULT 1,
            pass_marks $R, profile_std $S, profile_custom TEXT,
            require_seb INTEGER NOT NULL DEFAULT 0, seb_keys TEXT,
            proctor_cam INTEGER NOT NULL DEFAULT 0, proctor_mic INTEGER NOT NULL DEFAULT 0,
            proctor_screen INTEGER NOT NULL DEFAULT 0, single_screen INTEGER NOT NULL DEFAULT 0,
            snap_interval INTEGER NOT NULL DEFAULT 20,
            browsers $S NOT NULL DEFAULT 'any', open_link INTEGER NOT NULL DEFAULT 0, open_token $S, seb_learned TEXT,
            created_at $TS NOT NULL)$eng",

        "CREATE TABLE IF NOT EXISTS exam_candidates(
            exam_id $FK, student_id $FK, token $S NOT NULL UNIQUE, created_at $TS NOT NULL,
            PRIMARY KEY(exam_id, student_id),
            FOREIGN KEY(exam_id) REFERENCES exams(id) ON DELETE CASCADE,
            FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS candidate_profiles(
            exam_id $FK, student_id $FK, data $L NOT NULL, ip $S, submitted_at $TS NOT NULL,
            PRIMARY KEY(exam_id, student_id),
            FOREIGN KEY(exam_id) REFERENCES exams(id) ON DELETE CASCADE,
            FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS questions(
            id $ID, exam_id $FK, section $S NOT NULL DEFAULT 'General', qtype $S NOT NULL DEFAULT 'single',
            text $L NOT NULL, image $S, marks $R NOT NULL DEFAULT 1, negative $R NOT NULL DEFAULT 0,
            answer_key TEXT, tolerance $R NOT NULL DEFAULT 0, position INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY(exam_id) REFERENCES exams(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS options(
            id $ID, question_id $FK, text TEXT NOT NULL, is_correct INTEGER NOT NULL DEFAULT 0,
            position INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY(question_id) REFERENCES questions(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS attempts(
            id $ID, exam_id $FK, student_id $FK, status $S NOT NULL DEFAULT 'in_progress',
            started_at $TS NOT NULL, deadline $TS NOT NULL, submitted_at $TS, end_reason $S,
            auto_score $R, score $R, max_score $R, violations INTEGER NOT NULL DEFAULT 0, seed INTEGER NOT NULL,
            eval_status $S NOT NULL DEFAULT 'pending', eval_remarks TEXT, evaluated_at $TS,
            last_seen $TS, ip $S, user_agent $S,
            UNIQUE(exam_id, student_id),
            FOREIGN KEY(exam_id) REFERENCES exams(id) ON DELETE CASCADE,
            FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS answers(
            attempt_id $FK, question_id $FK, response TEXT, marked INTEGER NOT NULL DEFAULT 0,
            visited INTEGER NOT NULL DEFAULT 0, seq $TS NOT NULL DEFAULT 0, updated_at $TS NOT NULL,
            manual_marks $R, remark TEXT,
            PRIMARY KEY(attempt_id, question_id),
            FOREIGN KEY(attempt_id) REFERENCES attempts(id) ON DELETE CASCADE,
            FOREIGN KEY(question_id) REFERENCES questions(id) ON DELETE CASCADE)$eng",

        "CREATE TABLE IF NOT EXISTS violations(
            id $ID, attempt_id $FK, type $S NOT NULL, detail $S, counted INTEGER NOT NULL DEFAULT 0,
            client_id $S, created_at $TS NOT NULL,
            UNIQUE(attempt_id, client_id),
            FOREIGN KEY(attempt_id) REFERENCES attempts(id) ON DELETE CASCADE)$eng",

        media_table_sql($drv),

        "CREATE TABLE IF NOT EXISTS login_failures(id $ID, ip $S NOT NULL, created_at $TS NOT NULL)$eng",
    ];
}

/** Proctoring captures (webcam / screen JPEGs and audio clips). The files live in data/media, never in public/. */
function media_table_sql(string $drv): string
{
    $my  = $drv === 'mysql';
    $ID  = $my ? 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $FK  = $my ? 'BIGINT NOT NULL' : 'INTEGER NOT NULL';
    $TS  = $my ? 'BIGINT' : 'INTEGER';
    $S   = $my ? 'VARCHAR(190)' : 'TEXT';
    $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    return "CREATE TABLE IF NOT EXISTS media(
            id $ID, attempt_id $FK, kind $S NOT NULL, file $S NOT NULL, bytes INTEGER NOT NULL DEFAULT 0,
            created_at $TS NOT NULL,
            FOREIGN KEY(attempt_id) REFERENCES attempts(id) ON DELETE CASCADE)$eng";
}

/** Upgrade a database created by an older version (schema 1 -> 2). Safe to run more than once. */
function migrate_schema(PDO $pdo, int $from): void
{
    if ($from < 2) {
        $cols = [
            'require_seb INTEGER NOT NULL DEFAULT 0', 'seb_keys TEXT',
            'proctor_cam INTEGER NOT NULL DEFAULT 0', 'proctor_mic INTEGER NOT NULL DEFAULT 0',
            'proctor_screen INTEGER NOT NULL DEFAULT 0', 'single_screen INTEGER NOT NULL DEFAULT 0',
            'snap_interval INTEGER NOT NULL DEFAULT 20',
            "browsers VARCHAR(190) NOT NULL DEFAULT 'any'", 'open_link INTEGER NOT NULL DEFAULT 0', 'open_token VARCHAR(190)', 'seb_learned TEXT',
        ];
        foreach ($cols as $c) {
            try {
                $pdo->exec("ALTER TABLE exams ADD COLUMN $c");
            } catch (PDOException $e) {
                // column already there
            }
        }
        $pdo->exec(media_table_sql(db_driver()));
        try {
            $pdo->exec('CREATE INDEX idx_media_att ON media(attempt_id, kind, id)');
        } catch (PDOException $e) {
            // already exists
        }
        $pdo->exec("UPDATE meta SET v = '2' WHERE k = 'schema'");
    }
}

function ensure_schema(PDO $pdo): void
{
    try {
        $v = $pdo->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn();
        if ($v !== false) {
            if ((int) $v < 2) {
                migrate_schema($pdo, (int) $v);
            }
            return;
        }
    } catch (PDOException $e) {
        // meta table missing: first run
    }

    foreach (schema_statements(db_driver()) as $sql) {
        $pdo->exec($sql);
    }
    $indexes = [
        'idx_q_exam'   => 'questions(exam_id, position)',
        'idx_o_q'      => 'options(question_id, position)',
        'idx_a_exam'   => 'attempts(exam_id, status)',
        'idx_a_status' => 'attempts(status, deadline)',
        'idx_v_att'    => 'violations(attempt_id)',
        'idx_lf_ip'    => 'login_failures(ip, created_at)',
        'idx_media_att' => 'media(attempt_id, kind, id)',
    ];
    foreach ($indexes as $name => $def) {
        try {
            $pdo->exec("CREATE INDEX $name ON $def");
        } catch (PDOException $e) {
            // already exists
        }
    }
    $pdo->prepare("INSERT INTO meta(k, v) VALUES('schema', '2')")->execute();

    if (cfg('seed_demo')) {
        require_once __DIR__ . '/exam_lib.php';
        seed_demo(true);
    }
}
