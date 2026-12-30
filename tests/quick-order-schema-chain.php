<?php
declare(strict_types=1);

use OcnUpdater\Schema;

// The caller supplies a disposable database and the verified Quick Order release ZIPs.
if (PHP_SAPI !== 'cli' || !getenv('OCN_DB_PORT') || !getenv('OCN_SCHEMA_TEST_DB')) exit(2);
define('DB_PREFIX', 'qa_' . bin2hex(random_bytes(5)) . '_');
require __DIR__ . '/../ocn_updater.ocmod/system/library/schema.php';

function check(bool $valid, string $message): void {
    if (!$valid) throw new LogicException($message);
}

function reject(string $expected, callable $operation): void {
    try {
        $operation();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === $expected) return;
        throw $e;
    }
    throw new LogicException("Expected $expected");
}

$db = new class {
    private mysqli $connection;
    public function __construct() {
        $this->connection = new mysqli('127.0.0.1', 'root', '', getenv('OCN_SCHEMA_TEST_DB'), (int)getenv('OCN_DB_PORT'));
    }
    public function query(string $sql): object {
        $result = $this->connection->query($sql);
        return (object)['row'=>$result instanceof mysqli_result ? ($result->fetch_assoc() ?? []) : []];
    }
};
$path = $argv[1] ?? __DIR__ . '/../../re/build';
$versions = ['1.7.0', '1.15.0', '1.16.0', '1.17.0', '1.18.0', '1.19.0', '1.20.0'];
$from = '1.6.0';
$steps = [];
foreach ($versions as $version) {
    $zip = new PharData(realpath("$path/qo4-$version.zip"));
    $meta = json_decode($zip['install.json']->getContent(), true, 16, JSON_THROW_ON_ERROR);
    check($meta['version'] === $version, "Release $version");
    $steps[] = ['from'=>$from, 'meta'=>$meta];
    $from = $version;
}
$schema = new Schema($db);
$code = 'ocn_quick_order';
$table = DB_PREFIX . $code . '_journal';
try {
    $plans = $schema->planChain($code, $steps);
    check($plans[0][$table]['before'] === null, 'Initial table absent');
    check($plans[0][$table]['after'] === $plans[1][$table]['before'], 'Exact adjacent definitions');
    check(str_contains($plans[1][$table]['after'], '`source`'), 'Source column planned');
    check(array_slice($plans, 2) === array_fill(0, 5, []), 'Remaining hops have no DDL');
    $schema->verify($plans[0], false);
    reject('schema', fn() => $schema->planChain($code, [...$steps, $steps[0]]));
    check($schema->planChain($code, $steps) === $plans, 'Stable preview after rejected chain');
    $schema->apply($plans[0], false, false);
    $db->query("INSERT INTO $table (store_id) VALUES (7)");
    $db->query("ALTER TABLE $table ADD COLUMN unplanned INT");
    reject('conflict', fn() => $schema->apply($plans[1], false, false));
    $db->query("ALTER TABLE $table DROP COLUMN unplanned");
    $schema->apply($plans[1], false, false);
    $db->query("UPDATE $table SET source='web'");
    reject('data', fn() => $schema->apply($plans[1], true, false));
    check($db->query("SELECT source FROM $table")->row['source'] === 'web', 'Source data intact');
    $db->query("UPDATE $table SET source=NULL");
    $schema->apply($plans[1], true, false);
    reject('data', fn() => $schema->apply($plans[0], true, false));
    check((int)$db->query("SELECT store_id FROM $table")->row['store_id'] === 7, 'Journal row intact');
    $db->query("DELETE FROM $table");
    $schema->apply($plans[0], true, false);
    $schema->verify($plans[0], false);
    echo "PASS Quick Order 1.6.0 to 1.20.0 schema chain, drift, data protection and rollback\n";
} finally {
    $db->query("DROP TABLE IF EXISTS $table");
}
