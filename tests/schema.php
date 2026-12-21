<?php
declare(strict_types=1);

use OcnUpdater\Schema;

if (PHP_SAPI !== 'cli') exit(1);
$live = getenv('OCN_TEST_SHOP') === 're2-db-4390';
if ($live) {
    require '/var/www/html/admin/config.php';
    require DIR_SYSTEM . 'library/db.php';
    require DIR_SYSTEM . 'library/db/mysqli.php';
    require DIR_EXTENSION . 'ocn_updater/system/library/schema.php';
} else {
    define('DB_PREFIX', 'test_');
    require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/schema.php';
}

function expectFailure(string $expected, callable $call): void {
    try {
        $call();
    } catch (RuntimeException $e) {
        if ($expected === $e->getMessage()) return;
        throw $e;
    }
    throw new LogicException('Expected ' . $expected);
}

$code = 'ocn_benefits';
$a = 'qa_' . bin2hex(random_bytes(5));
$b = $a . '_extra';
$meta = ['code'=>$code, 'version'=>'1.0.1', 'ocn_schema'=>[
    'format'=>1,'from'=>['1.0.0'],'tables'=>[
        $a=>['create'=>false,'columns'=>['priority'=>'integer'],'indexes'=>['by_priority'=>['priority']]],
        $b=>['create'=>true,'columns'=>['title'=>'string'],'indexes'=>[]]
    ]
]];
$rules = static fn($m)=>Schema::rules($code, '1.0.0', $m);
if (count($rules($meta)) !== 2) throw new LogicException('Valid manifest rejected');
expectFailure('schema', fn()=>$rules(['code'=>$code,'version'=>'1.0.1']));
expectFailure('schema', fn()=>Schema::rules($code, '0.9.0', $meta));
foreach ([
    ['columns'=>['invalid name'=>'integer']],['columns'=>['a'=>'SQL']],
    ['create'=>'true'],['drop'=>true],['indexes'=>['key'=>['bad-field']]],
    ['columns'=>['id'=>'flag']]
] as $change) {
    $bad = $meta;
    $bad['ocn_schema']['tables'][$a] = $change + $meta['ocn_schema']['tables'][$a];
    expectFailure('schema', fn()=>$rules($bad));
}
echo "Manifest guards OK\n";
if (!$live) exit;

$db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$schema = new Schema($db);
[$first,$second] = array_keys($rules($meta));
$db->query("CREATE TABLE $first (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(64)) ENGINE=InnoDB");
try {
    $db->query("INSERT INTO $first (title) VALUES ('before')");
    $plan = $schema->plan($code, '1.0.0', $meta);
    $schema->verify($plan, false);
    $schema->apply([$first=>$plan[$first]], false, false);
    $schema->apply($plan, true, true);
    $schema->verify($plan, false);
    $schema->apply($plan, false, false);
    $db->query("INSERT INTO $first (title,priority) VALUES ('after',0)");
    expectFailure('data', fn()=>$schema->apply($plan, true, false));
    $db->query("UPDATE $first SET priority=NULL");
    $db->query("INSERT INTO $second (title) VALUES ('')");
    expectFailure('data', fn()=>$schema->apply($plan, true, false));
    $db->query("DELETE FROM $second");
    $db->query("ALTER TABLE $first ADD COLUMN unplanned INT");
    expectFailure('conflict', fn()=>$schema->apply($plan, true, false));
    $db->query("ALTER TABLE $first DROP COLUMN unplanned");
    $schema->apply([$second=>$plan[$second]], true, false);
    $schema->apply($plan, true, true);
    $schema->verify($plan, false);
    if (array_column($db->query("SELECT title FROM $first ORDER BY id")->rows, 'title') !== ['before','after']) {
        throw new LogicException('Lost unrelated data');
    }
    echo PHP_VERSION . ' ' . $db->query("SELECT VERSION() AS v")->row['v'] . " schema recovery OK\n";
} finally {
    $db->query("DROP TABLE IF EXISTS $second");
    $db->query("DROP TABLE $first");
}
