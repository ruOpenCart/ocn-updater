<?php
// Run from a test store root using PHP CLI. Temporary tables belong to this session only.
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('OCN_NOTICE_TEST') !== '1') exit(2);
require 'config.php';
// Bind the library to a private namespace before loading any of its classes.
define('OcnUpdater\\DB_PREFIX', 'test_');
require DIR_EXTENSION . 'ocn_updater/system/library/activity.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connection = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$connection->set_charset('utf8mb4');
$db = new class($connection) {
    public function __construct(private mysqli $db) {}
    public function query(string $sql): object {
        if (preg_match('/^(INSERT INTO|UPDATE|DELETE FROM) /', $sql) &&
            !preg_match('/^(INSERT INTO|UPDATE|DELETE FROM) `?test_(notification|setting|ocn_update_log)`? /', $sql)) {
            throw new RuntimeException('Non-fixture write refused');
        }
        if (str_starts_with($sql, 'INSERT INTO `test_notification`')) {
            // MySQL cannot read the same temporary table twice in one query.
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS test_previous');
            $this->db->query('CREATE TEMPORARY TABLE test_previous AS SELECT * FROM test_notification');
            $sql = str_replace('SELECT 1 FROM `test_notification`', 'SELECT 1 FROM test_previous', $sql);
        }
        $result = $this->db->query($sql);
        $rows = $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        return (object)['rows'=>$rows, 'row'=>$rows[0] ?? []];
    }
    public function escape(string $value): string { return $this->db->real_escape_string($value); }
};
$p = OcnUpdater\DB_PREFIX;
foreach (['setting','notification','ocn_update_log'] as $table) {
    $connection->query("CREATE TEMPORARY TABLE {$p}$table LIKE " . DB_PREFIX . $table);
}
$activity = new OcnUpdater\Activity($db);
foreach (['ru-ru'=>'Не удалось', 'en-gb'=>'Update check'] as $locale=>$prefix) {
    $db->query("INSERT INTO {$p}setting (store_id,code,`key`,value,serialized) VALUES (0,'config','config_language_admin','$locale',0)");
    foreach (['preview','auto','auto'] as $action) {
        try {
            $activity->track($action, 'all', '', '', static function () { throw new RuntimeException('fixture-private'); });
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'fixture-private') throw $e;
        }
    }
    $rows = $db->query("SELECT * FROM {$p}notification WHERE status=0")->rows;
    if (count($rows) !== 1 || !str_starts_with($rows[0]['text'],$prefix) || str_contains($rows[0]['text'],'fixture-private')) {
        throw new RuntimeException("Unexpected notice $locale");
    }
    $db->query("UPDATE {$p}notification SET status=1");
    $db->query("DELETE FROM {$p}setting WHERE code='config'");
}
echo "PASS updater RU/EN notices, privacy, preview exclusion and deduplication\n";
