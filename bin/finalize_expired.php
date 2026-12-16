<?php
declare(strict_types=1);
/*
 * Optional cron job: scores and closes any attempt whose time has run out, even if nobody is looking.
 * (The app also does this automatically whenever a page is opened.)
 *
 * cPanel > Cron Jobs, every minute:
 *   * * * * * /usr/local/bin/php /home/CPANELUSER/examguard/bin/finalize_expired.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/exam_lib.php';
$n = finalize_all_expired();
echo date('c') . " finalized $n attempt(s)\n";
