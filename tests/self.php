<?php
declare(strict_types=1);
namespace OcnUpdater;

// Disposable private Compose network only.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/tests' || !getenv('OCN_SELF_PASSWORD')) exit(2);
const SHOP = '/tmp/self-shop/';
const SRC = '/ocn_updater.ocmod/';
const CODE = 'ocn_updater';
define('OcnUpdater\TARGET', json_decode(file_get_contents(SRC . 'install.json'), true)['version']);
const ASSET = 'https://github.com/ruOpenCart/ocn-updater/releases/download/v' . TARGET . '/ocn_updater.ocmod.zip';
function verify(bool $ok, string $name): void {
    if (!$ok) throw new \LogicException($name);
}
function blocked(callable $action, string $reason): void {
    try { $action(); } catch (\RuntimeException $e) {
        verify($e->getMessage() === $reason, 'Unexpected error ' . $e->getMessage());
        return;
    }
    throw new \LogicException('Expected ' . $reason);
}

// Fake only transport. Exercise catalog and direct digest verification.
function curl_init(string $url): object {
    global $catalog, $github, $requests;
    $requests[] = $url;
    return (object)['data'=>match ($url) {
        'https://opencart.name/updates/v1.json'=>json_encode($catalog),
        'https://api.github.com/repos/ruOpenCart/ocn-updater/releases/latest'=>json_encode($github),
        ASSET=>file_get_contents('/tmp/target.zip')
    }];
}
function curl_setopt_array(object $ch, array $options): bool {
    $ch->write = $options[CURLOPT_WRITEFUNCTION];
    return true;
}
function curl_getinfo(object $ch, int $key): int|string { return $key === CURLINFO_HTTP_CODE ? 200 : ''; }
function curl_exec(object $ch): bool { return ($ch->write)($ch, $ch->data) === strlen($ch->data); }
function packFixture(string $path, array $files): void {
    $zip = new \ZipArchive();
    verify($zip->open($path, \ZipArchive::CREATE) === true, 'zip open');
    foreach ($files as $name=>$bytes) verify($zip->addFromString($name, $bytes), 'zip add');
    verify($zip->close(), 'zip close');
}
$fault = in_array($argv[1] ?? '', ['--fault','--undo-fault'], true);
if (!$fault) {
    mkdir(SHOP);
    mkdir(SHOP . 'extension/ocn_updater', 0755, true);
    mkdir(SHOP . 'marketplace');
    touch(SHOP . 'index.php');
    file_put_contents(SHOP . 'config.php', <<<'CONFIG'
<?php
const DIR_OPENCART = '/tmp/self-shop/';
const DIR_STORAGE = DIR_OPENCART;
const DIR_EXTENSION = DIR_OPENCART . 'extension/';
const DIR_SYSTEM = '/core/';
const DB_PREFIX = 'qa_';
const DB_DATABASE = 'self_test';
const DB_USERNAME = 'self_test';
const DB_HOSTNAME = 'db';
const DB_DRIVER = 'mysqli';
const DB_PORT = 3306;
define('DB_PASSWORD', getenv('OCN_SELF_PASSWORD'));
CONFIG);
}
chdir(SHOP);
require SHOP . 'config.php';
require DIR_SYSTEM . 'library/db.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
require SRC . 'system/library/components.php';
$db = new class {
    public string $fault = '';
    private object $db;
    public function __construct() {
        $this->db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT);
    }
    public function query(string $sql) {
        if ($this->fault !== '' && str_starts_with($sql, "UPDATE qa_setting SET value='0'")) {
            if ($this->fault === 'exit') exit(73);
            $this->fault = '';
            throw new \RuntimeException('simulated');
        }
        return $this->db->query($sql);
    }
    public function escape(string $s): string { return $this->db->escape($s); }
};
$artifacts = getenv('OCN_SELF_ARTIFACTS') === '1';
$current = json_decode(file_get_contents(SRC . 'install.json'), true);
$before = $current['version'] = getenv('OCN_SELF_FROM') ?: '1.0.0-beta.22';
$svc = new Components($db);
$row = static fn()=>array_column($svc->listing(), null, 'code')[CODE];
$revision = static fn()=>$row()['revision'];
$mode = static fn()=>$db->query("SELECT value FROM qa_setting WHERE code='config'")->row['value'];
if (!$fault) {
    foreach ([
        'extension_install(extension_install_id INT PRIMARY KEY, code VARCHAR(64),name TEXT,description TEXT,version VARCHAR(64),author TEXT,link TEXT,status TINYINT)',
        'extension_path(extension_path_id INT AUTO_INCREMENT PRIMARY KEY, extension_install_id INT, path VARCHAR(255))',
        'extension(extension VARCHAR(64),type VARCHAR(64),code VARCHAR(64))',
        'modification(modification_id INT,code VARCHAR(64),extension_install_id INT,version VARCHAR(64),xml TEXT,status TINYINT)',
        'setting(store_id INT,code VARCHAR(64),`key` VARCHAR(64),value TEXT)',
        'ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20))',
        'notification(title VARCHAR(100),text TEXT,status TINYINT,date_added DATETIME)'
    ] as $table) $db->query("CREATE TABLE qa_$table ENGINE=InnoDB");
    $db->query("INSERT INTO qa_extension_install VALUES(1,'ocn_updater','Updater','test','$before','OCN','',1),(2,'ocn_backup','Backup','test','1.0.0','OCN','',1)");
    $db->query("INSERT INTO qa_extension VALUES('ocn_updater','other','updater')");
    $db->query("INSERT INTO qa_setting VALUES(0,'config','config_maintenance','0')");
    $db->query("INSERT INTO qa_ocn_updater VALUES(1,'applied')");
    $svc->install();
    (new Activity($db))->install();
    if ($artifacts) {
        $sourceZip = "/dist/$before/ocn_updater.ocmod.zip";
        $files = (new Package($sourceZip, CODE, $before))->files;
    } else {
        $files = ['system/library/patch.php'=>'<?php return [];', 'system/library/re_index.php'=>'<?php return true;', 'system/old.txt'=>'old'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(SRC, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $files[substr($f->getPathname(), strlen(SRC))] = file_get_contents($f->getPathname());
        }
        $files['install.json'] = json_encode($current);
    }
    $paths = [];
    foreach ($files as $name=>$bytes) {
        $path = CODE . '/' . $name;
        $file = DIR_EXTENSION . $path;
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true);
        file_put_contents($file, $bytes);
        while ($path !== '.') {
            $paths[$path] = true;
            $path = dirname($path);
        }
    }
    foreach (array_keys($paths) as $path) $db->query("INSERT INTO qa_extension_path VALUES(NULL,1,'$path')");
    if ($artifacts) {
        copy($sourceZip, Tree::archive(CODE));
        copy('/dist/' . TARGET . '/ocn_updater.ocmod.zip', '/tmp/target.zip');
    } else {
        packFixture(Tree::archive(CODE), $files);
        $current['version'] = TARGET;
        $files['install.json'] = json_encode($current);
        $files['system/new.txt'] = 'new';
        unset($files['system/old.txt']);
        packFixture('/tmp/target.zip', $files);
    }
}
$sha = hash_file('sha256','/tmp/target.zip');
$github = ['draft'=>false,'prerelease'=>false,'tag_name'=>'v' . TARGET,'assets'=>[[
    'name'=>'ocn_updater.ocmod.zip','state'=>'uploaded','browser_download_url'=>ASSET,
    'digest'=>'sha256:' . $sha,'size'=>filesize('/tmp/target.zip')
]]];
if ($fault) {
    $db->fault = 'exit';
    if ($argv[1] === '--undo-fault') $svc->restore(CODE, $revision());
    else $svc->update(CODE, $revision());
    exit(22);
}
$catalog = ['format'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),
    'packages'=>array_fill_keys((new Github())->sources(), ['error'=>'missing'])];
$catalog['packages'][CODE] = ['version'=>TARGET, 'url'=>'https://github.com/ruOpenCart/ocn-updater/releases/tag/v' . TARGET,
    'asset'=>ASSET, 'sha256'=>$sha];
$catalog['packages']['ocn_backup'] = ['version'=>'1.1.0', 'url'=>'https://github.com/ruOpenCart/ocn-backup/releases/tag/v1.1.0',
    'asset'=>'https://github.com/ruOpenCart/ocn-backup/releases/download/v1.1.0/ocn_backup.ocmod.zip', 'sha256'=>str_repeat('a',64)];
$svc->refresh();
verify(count($requests) === 1, 'single catalog request');
$stored = $row();
$catalog['generated_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 259200);
blocked(fn()=>(new Components($db))->refresh(), 'unverified');
$stale = $row();
verify($stale['latest'] === TARGET && $stale['checked'] === $stored['checked']
    && $stale['revision'] !== $stored['revision'] && $stale['stale']
    && !$stale['can_preview'] && !$stale['can_update'], 'keep version and invalidate plan after invalid catalog');
$catalog['generated_at'] = gmdate('Y-m-d\TH:i:s\Z');
$svc = new Components($db);
$svc->refresh();
$backup = array_column($svc->listing(), null, 'code')['ocn_backup'];
verify($backup['state'] === 'manual' && !$backup['can_preview'] && !$backup['can_update'] && !$backup['can_restore'], 'separate Backup');
$new = new Package('/tmp/target.zip', CODE, TARGET);
$old = new Package(Tree::archive(CODE), CODE, $before);
$bad = clone $new;
$bad->files['system/library/patch.php'] .= ' ';
blocked(fn()=>Package::selfTransition($old, $bad, true), 'conflict');
unset($bad->files['system/library/recover.php']);
blocked(fn()=>Package::selfTransition($old, $bad, false), 'unverified');
$bad = clone $new;
$bad->meta['ocn_schema']['tables'] = ['unsafe'=>[]];
blocked(fn()=>Package::selfTransition($old, $bad, true), 'incompatible');
$github['assets'][0]['digest'] = 'sha256:' . str_repeat('f',64);
blocked(fn()=>$svc->preview(CODE, $revision()), 'unverified');
verify($row()['stale'] && !$row()['can_preview'] && !$row()['can_update'], 'digest mismatch invalidates plan');
$github['assets'][0]['digest'] = 'sha256:' . $sha;
$svc = new Components($db);
$svc->refresh(CODE);
if ($artifacts && !$fault) {
    // RE1 and RE2 own separate journals. Only changed patches must block updates.
    $legacyChanged = $old->files['system/library/patch.php'] !== $new->files['system/library/patch.php'];
    $re3Changed = ($old->files['system/library/patch3.php'] ?? null) !== ($new->files['system/library/patch3.php'] ?? null);
    if (!$legacyChanged) Package::selfTransition($old, $new, true);
    $db->query("INSERT INTO qa_ocn_updater VALUES(2,'applied')");
    if ($legacyChanged || $re3Changed) {
        blocked(fn()=>$svc->preview(CODE, $revision()), 'conflict');
        echo "PASS changed RE patch blocked with active rollback point\n";
        $db->query("UPDATE qa_ocn_updater SET phase='fresh'");
    }
}
verify($row()['can_preview'] && !$row()['can_update'], 'preview required');
$svc->preview(CODE, $revision());
verify($row()['can_update'], 'preview');
$db->fault = 'throw';
blocked(fn()=>$svc->update(CODE, $revision()), 'simulated');
verify($mode() === '0' && $row()['current'] === $before, 'automatic rollback');
Tree::verify(CODE, $old);
echo "PASS catalog, Backup isolation, patch, recovery and digest guards, automatic rollback\n";
$svc->update(CODE, $revision());
verify($row()['current'] === TARGET && $row()['can_restore'], 'applied');
Tree::verify(CODE, $new);
$svc->restore(CODE, $revision());
verify($row()['current'] === $before && !$row()['can_restore'], 'reverted');
Tree::verify(CODE, $old);
echo "PASS preview, apply, registry, file set, manual rollback\n";
passthru('php /tests/self.php --fault', $status);
verify($status === 73 && $row()['state'] === 'recovery' && $mode() === '1', 'interrupted');
$pending = json_decode($db->query("SELECT payload FROM qa_ocn_snapshots WHERE slot='pending'")->row['payload'], true);
$leftover = DIR_EXTENSION . CODE . '/.ocn-' . hash('sha256', $pending['write_id'] . 'install.json') . '.tmp';
file_put_contents($leftover, substr($new->files['install.json'], 0, 16));
$cli = 'php /ocn_updater.ocmod/system/library/recover.php --tested-backup-and-confirm-recovery';
passthru($cli, $status);
verify($status === 0 && !file_exists($leftover) && $row()['current'] === $before && $mode() === '0', 'recovery');
Tree::verify(CODE, $old);
passthru($cli, $status);
verify($status === 3, 'repeat recovery ignored');
echo "PASS killed worker, partial write, standalone CLI recovery and repeat guard\n";
$svc->update(CODE, $revision());
passthru('php /tests/self.php --undo-fault', $status);
verify($status === 73 && $row()['state'] === 'recovery' && $mode() === '1', 'rollback interrupted');
passthru($cli, $status);
verify($status === 0 && $row()['current'] === $before && $mode() === '0' && !$row()['can_restore'], 'rollback recovery');
Tree::verify(CODE, $old);
echo "PASS interrupted rollback and recovery\n";
