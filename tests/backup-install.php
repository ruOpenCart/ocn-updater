<?php
declare(strict_types=1);

namespace OcnBackup;

// The Backup suite owns full restore trials. Inject their outcomes at the Engine boundary.
if (getenv('FAULT') === 'real') {
    require '/tmp/extension/ocn_backup/system/library/engine.php';
} elseif (getenv('FAULT') !== 'recover') {
final class Engine {
    public int $checks = 0;
    public function whileIdle(callable $action): void {
        if (getenv('FAULT') === 'busy') throw new \RuntimeException('busy');
        $action();
    }
    public function assertTestedPoint(string $point, string $digest): void {
        if (++$this->checks === 2) {
            if (getenv('FAULT') === 'committed') exit(73);
            if (getenv('FAULT') === 'trial') throw new \RuntimeException('trial');
        }
    }
}

}
namespace OcnUpdater;

if (PHP_SAPI !== 'cli' || __DIR__ !== '/tests' || !getenv('OCN_SELF_PASSWORD')) exit(2);
const DIR_STORAGE = '/tmp/storage/';
const DIR_EXTENSION = '/tmp/extension/';
const DB_PREFIX = 'qa_';
const DB_DATABASE = 'self_test';
const CODE = 'ocn_backup';
const FROM = '1.7.0-alpha.1';
const OLD = '270870cf661e7a2101c36a7bc0804de9efdec58819c482162cf4d52e60ac8e9f';
const TARGET = '/tmp/new.zip';
require '/ocn_updater.ocmod/system/library/components.php';
function check(bool $ok, string $label): void {
    if (!$ok) throw new \LogicException($label);
}
function blocked(callable $work, string $reason): void {
    try { $work(); } catch (\RuntimeException $e) {
        if ($e->getMessage() !== $reason) throw $e;
        return;
    }
    throw new \LogicException("expected $reason");
}
function rename(string $from, string $to): bool {
    $ok = \rename($from, $to);
    if ($ok && getenv('FAULT') === 'files' && str_ends_with($to,'/install.json')) exit(73);
    return $ok;
}
$db = new class {
    public \mysqli $conn;
    public function __construct() {
        $this->conn = new \mysqli('db','self_test',getenv('OCN_SELF_PASSWORD'),DB_DATABASE);
        $this->conn->set_charset('utf8mb4');
    }
    public function query(string $sql): object {
        $r = $this->conn->query($sql);
        $rows = is_object($r) ? $r->fetch_all(MYSQLI_ASSOC) : [];
        return (object)['rows'=>$rows,'row'=>$rows[0] ?? []];
    }
    public function escape(string $s): string { return $this->conn->real_escape_string($s); }
};
$svc = new Components($db);
$archive = Tree::archive(CODE);
$mode = getenv('FAULT');
putenv('OCN_BACKUP_INSTALL_OFFLINE=1');
putenv('OCN_BACKUP_DIR=/tmp/vault');
$registration = fn()=>[$db->query('SELECT * FROM qa_extension_install')->rows,
    $db->query('SELECT * FROM qa_extension_path ORDER BY extension_path_id')->rows];
if (!$mode) {
    mkdir(DIR_EXTENSION . CODE, 0700, true);
    mkdir(DIR_STORAGE . 'marketplace', 0700, true);
    mkdir('/tmp/vault',0700);
    file_put_contents('/tmp/vault/.schedule','keep');
    check(hash_file('sha256','/fixture.zip') === OLD,'fixture');
    copy('/fixture.zip',$archive);
    $pkg = new Package($archive,CODE,FROM);
    $z = new \ZipArchive();
    check($z->open($archive) === true && $z->extractTo(DIR_EXTENSION.CODE),'fixture install');
    $z->close();
    $svc->install();
    foreach ([
        'extension_install(extension_install_id INT PRIMARY KEY,code VARCHAR(64),name TEXT,description TEXT,version VARCHAR(64),author TEXT,link TEXT,status TINYINT)',
        'extension_path(extension_path_id INT AUTO_INCREMENT PRIMARY KEY,extension_install_id INT,path VARCHAR(255))',
        'extension(extension VARCHAR(64),type VARCHAR(64),code VARCHAR(64))',
        'modification(modification_id INT,code VARCHAR(64),extension_install_id INT,version VARCHAR(64),xml TEXT,status TINYINT)',
        'setting(store_id INT,code VARCHAR(64),`key` VARCHAR(64),value TEXT)',
        'ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20))'
    ] as $table) $db->query("CREATE TABLE qa_$table ENGINE=InnoDB");
    $db->query("INSERT INTO qa_setting VALUES(0,'config','config_maintenance','1')");
    $db->query("INSERT INTO qa_extension VALUES('ocn_backup','module','backup')");
    $db->query("INSERT INTO qa_extension_install VALUES(1,'ocn_backup','Backup','old','1.7.0-alpha.1','OCN','',1)");
    $paths = [];
    foreach ($pkg->files as $name=>$_) {
        for ($p = CODE.'/'.$name; $p !== '.'; $p = dirname($p)) $paths[$p] = true;
    }
    foreach ($paths as $path=>$_) $db->query("INSERT INTO qa_extension_path VALUES(NULL,1,'$path')");
    file_put_contents('/tmp/registration',serialize($registration()));
    $meta = $pkg->meta;
    $meta['version'] = '1.7.0';
    $meta['ocn_schema']['from'] = [FROM];
    $z->open(TARGET,\ZipArchive::CREATE);
    $pkg->files['install.json'] = json_encode($meta);
    $pkg->files['system/library/new.php'] = '<?php // added';
    unset($pkg->files['system/library/licenses/LICENSE']);
    foreach ($pkg->files as $name=>$data) $z->addFromString($name,$data);
    $z->close();
    foreach (['real','busy','trial','files','committed','success'] as $case) {
        passthru("FAULT=$case php /tests/backup-install.php",$rc);
        if (in_array($case,['files','committed'],true)) {
            check($rc === 73,'interruption');
            passthru('FAULT=recover php /tests/backup-install.php',$rc);
        }
        check($rc === 0,$case);
        echo "PASS $case\n";
    }
    exit;
}
$sha = hash_file('sha256',TARGET);
$apply = fn($hash,$to='1.7.0')=>$svc->installBackup(new \OcnBackup\Engine(),FROM,OLD,TARGET,$hash,$to,'point','digest');
if ($mode === 'real') {
    $engine = new \OcnBackup\Engine($db->conn,'/tmp/vault','4.1.0.4',DB_PREFIX);
    $run = fn()=>$svc->installBackup($engine,FROM,OLD,TARGET,$sha,'1.7.0','point','digest');
    $held = fopen('/tmp/vault/.schedule.lock','c');
    check(flock($held,LOCK_EX),'schedule lock');
    blocked($run,'busy');
    fclose($held);
    blocked($run,'snapshot');
} elseif ($mode === 'recover') {
    check(!interface_exists('OcnBackup\IndependentInstaller',false),'fresh process');
    $held = fopen('/tmp/vault/.lock','c');
    check(flock($held,LOCK_EX),'vault lock');
    blocked(fn()=>$svc->recoverBackup(),'busy');
    fclose($held);
    file_put_contents('/tmp/vault/job.json','{"state":"running"}');
    blocked(fn()=>$svc->recoverBackup(),'busy');
    unlink('/tmp/vault/job.json');
    $path = DIR_EXTENSION.CODE.'/install.json';
    $before = file_get_contents($path);
    file_put_contents($path,'local edit');
    blocked(fn()=>$svc->recoverBackup(),'conflict');
    check(file_get_contents($path) === 'local edit','local edit');
    file_put_contents($path,$before);
    $svc->recoverBackup();
    check(!interface_exists('OcnBackup\IndependentInstaller',false),'independent');
} elseif ($mode === 'busy') {
    blocked(fn()=>$apply('bad'),'unverified');
    blocked(fn()=>$apply($sha,'1.7.0-beta.1'),'incompatible');
    blocked(fn()=>$apply($sha),'busy');
} elseif ($mode === 'trial') {
    blocked(fn()=>$apply($sha),'trial');
} else {
    $apply($sha);
}
if ($mode !== 'success') {
    check(serialize($registration()) === file_get_contents('/tmp/registration'),'registry and path IDs');
    check(hash_file('sha256',$archive) === OLD,'original archive');
    Tree::verify(CODE,new Package($archive,CODE,FROM));
} else {
    check(hash_file('sha256',$archive) === $sha && $registration()[0][0]['version'] === '1.7.0','target');
    Tree::verify(CODE,new Package($archive,CODE,'1.7.0'));
}
check(!$db->query('SELECT * FROM qa_ocn_snapshots')->rows,'pending cleared');
check(file_get_contents('/tmp/vault/.schedule') === 'keep','schedule');
