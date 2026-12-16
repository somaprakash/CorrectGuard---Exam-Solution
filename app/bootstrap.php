<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
define('UPLOAD_DIR', APP_ROOT . '/public/uploads');

$GLOBALS['__cfg'] = require __DIR__ . '/config.php';
if (is_file(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
    if (is_array($local)) {
        foreach ($local as $k => $v) {
            $GLOBALS['__cfg'][$k] = (is_array($v) && isset($GLOBALS['__cfg'][$k]) && is_array($GLOBALS['__cfg'][$k]))
                ? array_merge($GLOBALS['__cfg'][$k], $v)
                : $v;
        }
    }
}
function cfg(string $key, $default = null)
{
    return $GLOBALS['__cfg'][$key] ?? $default;
}

date_default_timezone_set((string) cfg('timezone', 'UTC'));

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'; form-action 'self'");
    header('Cache-Control: no-store, max-age=0');
    if (session_status() === PHP_SESSION_NONE) {
        session_name('examguard_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

require __DIR__ . '/db.php';

/* ---------- small helpers ---------- */

function e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_url(): string
{
    $d = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (str_ends_with($d, '/admin')) {
        $d = substr($d, 0, -6);
    }
    return $d;
}

function url(string $path = ''): string
{
    return base_url() . '/' . ltrim($path, '/');
}

function admin_url(string $path = ''): string
{
    return base_url() . '/admin/' . ltrim($path, '/');
}

function full_url(string $path = ''): string
{
    $scheme = is_https() ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . url($path);
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function flash(string $msg, string $type = 'info'): void
{
    $_SESSION['__flash'][] = ['m' => $msg, 't' => $type];
}

function take_flashes(): array
{
    $f = $_SESSION['__flash'] ?? [];
    unset($_SESSION['__flash']);
    return $f;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

function fmt_dt(?int $ts): string
{
    return $ts ? date('d M Y, h:i:s A', $ts) : '—';
}

function fmt_hms(int $sec): string
{
    $sec = max(0, $sec);
    return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
}

function input_dt(?int $ts): string
{
    return $ts ? date('Y-m-d\TH:i', $ts) : '';
}

function parse_dt(?string $s): ?int
{
    $s = trim((string) $s);
    if ($s === '') {
        return null;
    }
    $t = strtotime($s);
    return $t === false ? null : $t;
}

function random_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['__csrf'])) {
        $_SESSION['__csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['__csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(string $token): bool
{
    return $token !== '' && hash_equals(csrf_token(), $token);
}

function csrf_require(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_check((string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid or expired form token. Go back, reload the page and try again.');
    }
}

/* ---------- login throttling ---------- */

function login_blocked(): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM login_failures WHERE ip = ? AND created_at > ?');
    $st->execute([client_ip(), time() - 600]);
    return (int) $st->fetchColumn() >= (int) cfg('login_max_failures', 10);
}

function login_failed(): void
{
    db()->prepare('INSERT INTO login_failures(ip, created_at) VALUES(?, ?)')->execute([client_ip(), time()]);
    db()->prepare('DELETE FROM login_failures WHERE created_at < ?')->execute([time() - 86400]);
}

/* ---------- auth ---------- */

function current_admin(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $id = $_SESSION['admin_id'] ?? null;
    if (!$id) {
        return $cache = null;
    }
    $st = db()->prepare('SELECT * FROM admins WHERE id = ?');
    $st->execute([(int) $id]);
    return $cache = ($st->fetch() ?: null);
}

function require_admin(): array
{
    $a = current_admin();
    if (!$a) {
        redirect(admin_url('login.php'));
    }
    return $a;
}

function current_student(): ?array
{
    $id = $_SESSION['student_id'] ?? null;
    if (!$id) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM students WHERE id = ? AND active = 1');
    $st->execute([(int) $id]);
    $s = $st->fetch();
    if (!$s) {
        return null;
    }
    // Single active session per candidate: a newer login replaces older ones.
    if (!hash_equals((string) $s['current_session'], hash('sha256', session_id()))) {
        return null;
    }
    return $s;
}

function require_student(): array
{
    $s = current_student();
    if (!$s) {
        $next = $_SERVER['REQUEST_URI'] ?? '';
        redirect(url('login.php') . '?next=' . rawurlencode($next));
    }
    return $s;
}

function student_login(array $student): void
{
    session_regenerate_id(true);
    $_SESSION['student_id'] = (int) $student['id'];
    db()->prepare('UPDATE students SET current_session = ? WHERE id = ?')
        ->execute([hash('sha256', session_id()), (int) $student['id']]);

    // If this replaced a live session during a running exam, leave a note for the evaluator.
    if (!empty($student['current_session'])) {
        $aid = q_val("SELECT id FROM attempts WHERE student_id = ? AND status = 'in_progress'", [(int) $student['id']]);
        if ($aid) {
            q(
                'INSERT INTO violations(attempt_id, type, detail, counted, created_at) VALUES(?,?,?,0,?)',
                [(int) $aid, 'session_replaced', 'Logged in again from IP ' . client_ip(), time()]
            );
        }
    }
}

/** Only allow redirects back into this app (no open redirect). */
function safe_next(?string $next, string $fallback): string
{
    $next = (string) $next;
    if ($next !== '' && $next[0] === '/' && !str_starts_with($next, '//') && !str_contains($next, "\\")
        && str_starts_with($next, base_url() . '/') && !str_contains($next, '/admin/')) {
        return $next;
    }
    return $fallback;
}

/* ---------- layout ---------- */

function page_header(string $title, string $bodyClass = ''): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' · ' . e(cfg('app_name')) . '</title>'
        . '<link rel="stylesheet" href="' . e(url('assets/app.css')) . '"></head>'
        . '<body class="' . e($bodyClass) . '">';
}

function render_flashes(): void
{
    foreach (take_flashes() as $f) {
        echo '<div class="flash flash-' . e($f['t']) . '">' . e($f['m']) . '</div>';
    }
}

function student_nav(array $student): void
{
    echo '<header class="s-nav"><div class="s-brand">' . e(cfg('app_name')) . '</div>'
        . '<div class="s-user">' . e($student['name']) . ' <span class="muted">(' . e($student['roll_no']) . ')</span>'
        . ' · <a href="' . e(url('logout.php')) . '">Logout</a></div></header>';
}

function admin_header(string $title, string $active = ''): void
{
    $nav = [
        'index'    => ['Dashboard', 'index.php'],
        'exams'    => ['Exams', 'exams.php'],
        'students' => ['Candidates', 'students.php'],
        'monitor'  => ['Live Monitor', 'monitor.php'],
        'account'  => ['Account', 'account.php'],
    ];
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' · ' . e(cfg('app_name')) . ' Admin</title>'
        . '<link rel="stylesheet" href="' . e(url('assets/app.css')) . '"></head><body class="admin">'
        . '<aside class="a-side"><div class="a-logo">' . e(cfg('app_name')) . '<small>Admin</small></div><nav>';
    foreach ($nav as $key => [$label, $href]) {
        echo '<a class="' . ($key === $active ? 'on' : '') . '" href="' . e(admin_url($href)) . '">' . e($label) . '</a>';
    }
    echo '<a href="' . e(admin_url('logout.php')) . '">Logout</a></nav>'
        . '<div class="a-tz">Server time<br><b>' . e(date('d M Y H:i')) . '</b><br>' . e(date_default_timezone_get()) . '</div></aside>'
        . '<main class="a-main"><h1>' . e($title) . '</h1>';
    render_flashes();
}

function admin_footer(): void
{
    echo '</main><script src="' . e(url('assets/admin.js')) . '"></script></body></html>';
}
