<?php
declare(strict_types=1);
// The instrumented library is outside both the live store and the trusted recovery copy.
if (PHP_SAPI !== 'cli' || !preg_match('/^ocn-updater-21350-[a-f0-9]{8}$/D', getenv('OCN_TEST_SHOP') ?: '')
    || !preg_match('/^[0-9]+$/D', $argv[1] ?? '') || !in_array($argv[2] ?? '', ['apply','rollback'], true)) exit(2);
require '/var/www/html/admin/config.php';
require DIR_SYSTEM . 'library/db.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
define('VERSION','4.1.0.4');
if (!preg_match("~^define\('OCN_RE_VERSION', '([0-9.RE]+)'\);~m", file_get_contents(DIR_SYSTEM . 'startup.php'), $match)) exit(6);
define('OCN_RE_VERSION', $match[1]);
$src = file_get_contents('/tmp/trusted/updater.php');
$needle = 'if ($this->digest($path) !== $target) throw new \RuntimeException(\'Write verification failed\');';
$src = str_replace($needle, $needle . ' if (--$GLOBALS["remaining"] === 0) exit(73);', $src, $count);
if ($count !== 1) exit(3);
$remaining = (int)$argv[1];
if (!$remaining) {
    $src = str_replace('private function write(array $backup, bool $restore): void {', 'private function write(array $backup, bool $restore): void { exit(73);', $src);
}
if (!file_put_contents('/tmp/fault/updater.php', $src)) exit(4);
require '/tmp/fault/updater.php';
$db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT);
(new \OcnUpdater\Updater($db))->{$argv[2]}();
exit(5);
