<?php
// Pass via stdin to a disposable Docker test shop only. A process stop intentionally leaves a recovery point.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('OCN_TEST_SHOP') !== 're2-up-4388') exit(1);
require '/var/www/html/admin/config.php';
require DIR_SYSTEM . 'library/db.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
require DIR_EXTENSION . 'ocn_updater/system/library/updater.php';
define('VERSION','4.1.0.4');
define('OCN_RE_VERSION','4.1.0.4.RE1');
$db = new class {
    private object $db;
    public bool $injected = false;
    public function __construct() {
        $this->db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT);
    }
    public function escape(string $value): string { return $this->db->escape($value); }
    public function query(string $sql) {
        if (str_starts_with($sql, 'UPDATE '.DB_PREFIX.'extension_install SET version=')) {
            $this->injected = true;
            if (getenv('OCN_FAULT') === 'exit') exit(73);
            throw new RuntimeException('Simulated database failure');
        }
        return $this->db->query($sql);
    }
};
$updater = new \OcnUpdater\Updater($db);
try {
    $updater->apply();
    throw new RuntimeException('Expected fault');
} catch (Throwable $e) {
    if (!$db->injected || $e->getMessage() !== 'Simulated database failure' || $updater->inspect()['state'] !== 'rolled_back') {
        fwrite(STDERR, 'Unexpected result: '.get_class($e).PHP_EOL);
        exit(2);
    }
    echo "Automatic restore passed\n";
}
