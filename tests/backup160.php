<?php
declare(strict_types=1);
namespace OcnUpdater;

use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || __FILE__ !== '/opt/transition.php' || !is_file('/core.tar')
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || getenv('OCN_RESTORE_DATABASE') !== 'probe'
    || getenv('ACCEPT_CASE') !== 'stock' || !getenv('TEST_PASSWORD')) exit(2);
umask(0077);
chdir('/var/www/html');
require 'admin/config.php';
define('VERSION','4.1.0.4');
require DIR_SYSTEM.'library/db.php';
require DIR_SYSTEM.'library/db/mysqli.php';
$lib = getenv('OCN_PANEL_TEST') ? DIR_EXTENSION.'ocn_updater/system/library/' : '/opt/updater/';
require $lib.'components.php';
const OLD = '3a3f7f9e6981caa0398885730130666efe99bc1885ee17b17e58033d8f8591cd';
const NEW_SHA = 'eb87ec3f3c5364c6e0562750d348fd38c5d325070e0436bd049349b6ac89e7f2';
const CODE = 'ocn_backup';
const TARGET = '/opt/new.zip';

function check(bool $ok,string $msg): void {
    if (!$ok) throw new \LogicException($msg);
}
function rename(string $src,string $dst): bool {
    $ok = \rename($src,$dst);
    if ($ok && $GLOBALS['phase'] === 'files' && str_ends_with($dst,'/install.json')) exit(73);
    return $ok;
}
function signatures(object $db,string $schema,array $tables): array {
    $all = [];
    foreach ($tables as $name) {
        check((bool)preg_match('/^oc_[a-zA-Z0-9_]+$/D',$name),'table');
        $rows = [];
        foreach ($db->query("SELECT * FROM $schema.`$name`")->rows as $row) $rows[] = hash('sha256',serialize($row));
        sort($rows,SORT_STRING);
        $all[$name] = [count($rows),hash('sha256',implode('',$rows))];
    }
    ksort($all);
    return $all;
}

$phase = $argv[1];
putenv('OCN_BACKUP_INSTALL_OFFLINE=1');
$db = new class {
    private object $db;
    public function __construct() {
        $this->db = new \Opencart\System\Library\DB('mysqli','db','root',getenv('TEST_PASSWORD'),DB_DATABASE,'3306');
    }
    public function query(string $sql) {
        $r = $this->db->query($sql);
        if ($GLOBALS['phase'] === 'commit' && $sql === 'COMMIT'
            && $this->db->query("SELECT version FROM oc_extension_install WHERE code='ocn_backup'")->row['version'] === '1.7.0') exit(74);
        return $r;
    }
    public function escape(string $s): string {return $this->db->escape($s);}
};
$svc = new Components($db);
if (getenv('OCN_PANEL_TEST')==='1' && in_array($phase,['files','commit'],true)) {
    require $lib.'backup_panel.php';
    putenv('OCN_RESTORE_DATABASE=rehearsal170');
    putenv('OCN_RESTORE_DIR=/tmp/restore170');
    if (!getenv('PANEL_ZIP_SHA') && !getenv('OCN_TEST_FEED')) putenv('OCN_BACKUP_INSTALL_ZIP=/opt/new.zip');
    (new BackupPanel($db))->tick();
    throw new \LogicException('missing interruption');
}
$zip = Tree::archive(CODE);
$vault = getenv('OCN_BACKUP_DIR');
$module = DIR_EXTENSION.CODE;
$reg = fn()=>serialize([$db->query("SELECT * FROM oc_extension_install WHERE code='ocn_backup'")->rows,
    $db->query('SELECT * FROM oc_extension_path ORDER BY extension_path_id')->rows]);
$pending = fn()=>count($db->query("SELECT code FROM oc_ocn_snapshots WHERE slot='pending'")->rows);
check(hash_file('sha256','/opt/old.zip')===OLD && hash_file('sha256',TARGET)===NEW_SHA,'pinned releases');
$old = new Package('/opt/old.zip',CODE,'1.6.0');
$new = new Package(TARGET,CODE,'1.7.0');
if ($phase === 'setup') {
    check(!file_exists($module) && copy('/opt/old.zip',$zip),'source');
    $z = new \ZipArchive();
    check($z->open($zip)===true && $z->extractTo($module),'install');
    $z->close();
    $svc->install();
    $db->query("CREATE TABLE oc_ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20)) ENGINE=InnoDB");
    $db->query("INSERT INTO oc_extension SET extension='ocn_backup',type='module',code='backup'");
    $db->query("INSERT INTO oc_extension_install SET name='Backup',code='ocn_backup',description='test',version='1.6.0',author='OCN',link='',status=1,date_added=NOW()");
    $id = (int)$db->query("SELECT extension_install_id FROM oc_extension_install WHERE code='ocn_backup'")->row['extension_install_id'];
    $paths = [];
    foreach ($old->files as $file=>$_) for ($p=CODE.'/'.$file;$p!=='.';$p=dirname($p)) $paths[$p]=true;
    foreach ($paths as $path=>$_) $db->query("INSERT INTO oc_extension_path SET extension_install_id=$id,path='".$db->escape($path)."'");
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'");
    $db->query("INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_maintenance',value='1',serialized=0");
    $db->query('CREATE DATABASE rehearsal170 CHARACTER SET utf8mb4');
    $db->query("GRANT SELECT, INSERT, CREATE ON rehearsal170.* TO 'trial'@'%'");
    check(mkdir('/tmp/restore170',0700),'target');
    file_put_contents('/tmp/reg',$reg());
}
if ($phase === 'recover') {
    check($pending()===1 && !class_exists('OcnBackup\Engine',false),'pending');
    $svc->recoverBackup();
    check(!class_exists('OcnBackup\Engine',false),'independence');
} else {
    require_once "$module/system/library/schedule.php";
    $engine = Runtime::open(getcwd(),'db',3306,'root',getenv('TEST_PASSWORD'),DB_DATABASE,DB_PREFIX);
    if ($phase === 'setup') {
        (new \OcnBackup\Schedule($engine))->configure(['enabled'=>'1','tested'=>'1','time'=>'03:15',
            'profile'=>'full','daily'=>'7','weekly'=>'2']);
        $tables = array_column($db->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema='opencart'")->rows,'t');
        $before = signatures($db,'opencart',$tables);
        $job = $engine->start('full');
        while (!in_array($job['state'],['done','failed'],true)) $job = $engine->step($job['id'],$job['cursor']);
        check($job['state']==='done','full');
        $copy = $engine->status()['copies'][0];
        $point = $copy['id'];
        $digest = $copy['sha256'];
        $engine->protect($point,$digest,1);
        $reader = Runtime::open(getcwd(),'db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe',DB_PREFIX);
        $reader->restore($point,$digest,DB_DATABASE);
        check(signatures($db,'probe',$tables)===$before,'initial trial');
        file_put_contents('/tmp/point',json_encode([$point,$digest,$before,hash_file('sha256',"$vault/.schedule.json")]));
        echo "PASS full 1.6.0, protected and restored\n";
        exit;
    }
    [$point,$digest] = json_decode(file_get_contents('/tmp/point'),true);
    putenv('OCN_RESTORE_DATABASE=rehearsal170');
    putenv('OCN_RESTORE_DIR=/tmp/restore170');
    if ($phase==='guards') {
        $held = fopen("$vault/.schedule.lock",'c');
        check(flock($held,LOCK_EX|LOCK_NB),'schedule lock');
        foreach (['busy','trial','unverified'] as $expected) {
            if ($expected==='trial') fclose($held);
            try {
                $svc->installBackup($engine,'1.6.0',OLD,TARGET,$expected==='unverified' ? OLD : NEW_SHA,
                    '1.7.0',$point,$expected==='trial' ? str_repeat('0',64) : $digest);
                throw new \LogicException("expected $expected");
            } catch (\RuntimeException $error) {
                if ($error->getMessage()!==$expected) throw $error;
            }
            check(!$pending() && $reg()===file_get_contents('/tmp/reg') && hash_file('sha256',$zip)===OLD,'guard');
        }
        echo "PASS busy schedule, mismatched point, wrong ZIP digest\n";
        exit;
    }
    if ($phase === 'fail') putenv('OCN_RESTORE_USER=missing_trial');
    try {
        $svc->installBackup($engine,'1.6.0',OLD,TARGET,NEW_SHA,'1.7.0',$point,$digest);
        check($phase==='success','unexpected success');
    } catch (\RuntimeException $e) {
        if ($phase!=='fail' || $e->getMessage()!=='trial') throw $e;
    }
}
[$point,$digest,$before,$schedule] = json_decode(file_get_contents('/tmp/point'),true);
check($pending()===0 && hash_file('sha256',"$vault/.schedule.json")===$schedule,'journal/schedule');
check(hash_file('sha256',"$vault/$point/manifest.json")===$digest,'point');
if ($phase==='success') {
    Tree::verify(CODE,$new);
    check(hash_file('sha256',$zip)===NEW_SHA && $db->query("SELECT version FROM oc_extension_install WHERE code='ocn_backup'")->row['version']==='1.7.0','release');
    check(signatures($db,'rehearsal170',array_keys($before))===$before,'restored rows');
    $meta = json_decode(file_get_contents("$vault/$point/manifest.json"),true);
    $count = 0;
    foreach (\OcnBackup\Files::entries("$vault/$point",$meta['files']) as $path=>$entry) {
        check(hash_file('sha256',"/tmp/restore170/$path")===$entry['sha256'],'restored file');
        $count++;
    }
    check($count===$meta['files']['count'],'file count');
    echo 'PASS 1.6.0 -> 1.7.0, ',count($before),' tables, ',array_sum(array_column($before,0))," rows, $count files, schedule, ZIP, registry\n";
} else {
    Tree::verify(CODE,$old);
    check(hash_file('sha256',$zip)===OLD && $reg()===file_get_contents('/tmp/reg'),'rollback');
    echo "PASS $phase 1.6.0 ZIP, files, registration and path IDs, schedule, snapshot\n";
}
