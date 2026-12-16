<?php
declare(strict_types=1);
/*
 * Deployment checker. Disabled by default.
 * Enable with  'enable_check' => true  in app/config.local.php, open /check.php, then turn it off again.
 */
require __DIR__ . '/../app/bootstrap.php';

if (!cfg('enable_check')) {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: text/plain; charset=utf-8');
$ok = fn(bool $b) => $b ? '[ OK ]' : '[FAIL]';

echo "ExamGuard environment check\n===========================\n";
echo $ok(version_compare(PHP_VERSION, '8.1.0', '>=')) . ' PHP ' . PHP_VERSION . " (needs 8.1+)\n";
foreach (['pdo', 'pdo_mysql', 'pdo_sqlite', 'mbstring', 'json', 'fileinfo'] as $ext) {
    $need = in_array($ext, ['pdo', 'mbstring', 'json'], true) || ($ext === 'pdo_mysql' && db_driver() === 'mysql') || ($ext === 'pdo_sqlite' && db_driver() === 'sqlite');
    echo ($need ? $ok(extension_loaded($ext)) : '[info]') . " extension $ext: " . (extension_loaded($ext) ? 'yes' : 'no') . "\n";
}
echo $ok(function_exists('getimagesize')) . " GD/image info (question images)\n";
echo $ok(is_https()) . ' HTTPS ' . (is_https() ? 'on' : 'OFF. Use https:// in production (full-screen and keyboard lock work best on HTTPS)') . "\n";
echo '[info] DB driver: ' . db_driver() . "\n";
try {
    db()->query('SELECT 1');
    echo $ok(true) . " Database connection and tables\n";
} catch (Throwable $e) {
    echo $ok(false) . ' Database: ' . $e->getMessage() . "\n";
}
$up = UPLOAD_DIR . '/q';
echo $ok(is_dir($up) && is_writable($up)) . " $up writable\n";
if (db_driver() === 'sqlite') {
    echo $ok(is_writable(DATA_DIR)) . ' ' . DATA_DIR . " writable\n";
}
echo '[info] Timezone: ' . date_default_timezone_get() . ' | server time now: ' . date('Y-m-d H:i:s') . "\n";
echo '[info] The app/ and data/ folders should NOT be inside the web root. Web root should only contain the contents of public/.' . "\n";
