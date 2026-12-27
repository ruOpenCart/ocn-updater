<?php
declare(strict_types=1);
namespace OcnUpdater;

// In a fresh self.yml project, start db with --wait and run --rm tester php /tests/batch-live.php.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/tests' || !getenv('OCN_SELF_PASSWORD')) exit(2);
define('DIR_STORAGE', '/tmp/batch-shop/');
define('DIR_EXTENSION', DIR_STORAGE . 'extension/');
define('DB_PREFIX', 'batch_');
define('DB_DATABASE', 'self_test');
require '/core/library/db.php';
require '/core/library/db/mysqli.php';
require '/ocn_updater.ocmod/system/library/batch.php';

function check(bool $ok, string $name): void {
    if (!$ok) throw new \LogicException($name);
}

// Only the HTTP transport is simulated. Unknown endpoints fail without network I/O.
function curl_init(string $url): object {
    global $responses;
    return (object)['bytes'=>$responses[$url] ?? throw new \LogicException($url)];
}
function curl_setopt_array(object $ch, array $options): bool {
    $ch->write = $options[CURLOPT_WRITEFUNCTION];
    return true;
}
function curl_getinfo(object $ch, int $key): int|string { return $key === CURLINFO_HTTP_CODE ? 200 : ''; }
function curl_exec(object $ch): bool { return ($ch->write)($ch, $ch->bytes) === strlen($ch->bytes); }

$db = new \Opencart\System\Library\DB('mysqli', 'db', 'self_test', getenv('OCN_SELF_PASSWORD'), DB_DATABASE, '3306');
foreach ([
    'extension_install(extension_install_id INT PRIMARY KEY,code VARCHAR(64),name TEXT,description TEXT,version VARCHAR(64),author TEXT,link TEXT,status TINYINT)',
    'extension_path(extension_path_id INT AUTO_INCREMENT PRIMARY KEY,extension_install_id INT,path VARCHAR(255))',
    'extension(extension VARCHAR(64),type VARCHAR(64),code VARCHAR(64))',
    'modification(modification_id INT,code VARCHAR(64),extension_install_id INT,version VARCHAR(64),xml TEXT,status TINYINT)',
    'setting(store_id INT,code VARCHAR(64),`key` VARCHAR(64),value TEXT)',
    'ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20))',
    'notification(title VARCHAR(100),text TEXT,status TINYINT,date_added DATETIME)'
] as $table) $db->query("CREATE TABLE batch_$table ENGINE=InnoDB");
$db->query("INSERT INTO batch_setting VALUES(0,'config','config_maintenance','0')");
$svc = new Components($db);
$svc->install();
(new Activity($db))->install();
mkdir(DIR_STORAGE . 'marketplace', 0755, true);
$catalog = ['format'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),
    'packages'=>array_fill_keys((new Github())->sources(), ['error'=>'missing'])];
$codes = ['ocn_slider','ocn_benefits','ocn_footer'];
foreach ($codes as $id=>$code) {
    $module = substr($code, 4);
    $db->query("INSERT INTO batch_extension_install VALUES($id,'$code','$code','test','1.0.0','OCN','',1)");
    $db->query("INSERT INTO batch_extension VALUES('$code','module','$module')");
    $db->query("CREATE TABLE batch_{$code}_demo(id INT PRIMARY KEY) ENGINE=InnoDB");
    $db->query("INSERT INTO batch_{$code}_demo VALUES(42)");
    foreach (['1.0.0','1.0.1'] as $version) {
        $old = $version === '1.0.0';
        $meta = ['name'=>$code,'code'=>$code,'version'=>$version,
            'compatibility'=>['php_min'=>'8.1','opencart_min'=>'4.1.0.4','opencart_tested'=>['4.1.0.4']],
            'ocn_schema'=>['format'=>1,'from'=>['1.0.0'],'tables'=>[
                'demo'=>['create'=>false,'columns'=>['label'=>'string'],'indexes'=>[]]]]];
        $files = ['install.json'=>json_encode($meta), "admin/view/template/module/$module.twig"=>$version,
            'system/' . ($old ? 'old' : 'new') . '.txt'=>$version];
        foreach (['admin/controller/kit/menu','system/library/kit/release',"admin/controller/module/$module",
            "admin/language/en-gb/module/$module","admin/language/ru-ru/module/$module"] as $file) {
            $files[$file . '.php'] = "<?php return '$version';";
        }
        $zip = new \ZipArchive();
        $archive = $old ? Tree::archive($code) : "/tmp/$code.zip";
        check($zip->open($archive, \ZipArchive::CREATE) === true, 'create');
        $paths = [];
        foreach ($files as $name=>$bytes) {
            check($zip->addFromString($name, $bytes), 'add');
            if (!$old) continue;
            $path = "$code/$name";
            $target = DIR_EXTENSION . $path;
            if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
            file_put_contents($target, $bytes);
            while ($path !== '.') {
                $paths[$path] = true;
                $path = dirname($path);
            }
        }
        check($zip->close(), 'close');
        foreach ($paths as $path=>$_) $db->query("INSERT INTO batch_extension_path VALUES(NULL,$id,'$path')");
        $packages[$code][$version] = new Package($archive, $code, $version);
        $hashes[$code][$version] = hash_file('sha256', $archive);
    }
    $repo = 'ruOpenCart/' . str_replace('_','-',$code);
    $base = "https://github.com/$repo/releases";
    $asset = "$base/download/v1.0.1/$code.ocmod.zip";
    $responses[$asset] = file_get_contents($archive);
    $sha = $hashes[$code]['1.0.1'];
    $responses["https://api.github.com/repos/$repo/releases/latest"] = json_encode([
        'draft'=>false,'prerelease'=>false,'tag_name'=>'v1.0.1','assets'=>[[
            'name'=>"$code.ocmod.zip",'state'=>'uploaded','browser_download_url'=>$asset,
            'digest'=>"sha256:$sha",'size'=>strlen($responses[$asset])]]]);
    $catalog['packages'][$code] = ['version'=>'1.0.1','url'=>"$base/tag/v1.0.1",'asset'=>$asset,'sha256'=>$sha];
}
$responses['https://opencart.name/updates/v1.json'] = json_encode($catalog);
$svc->refresh();
$row = static fn($code)=>array_column($svc->listing(), null, 'code')[$code];
$verify = static function (array $updated) use ($db,$row,$codes,$packages,$hashes): void {
    foreach ($codes as $code) {
        $new = in_array($code, $updated, true);
        $version = $new ? '1.0.1' : '1.0.0';
        check($row($code)['current'] === $version && $row($code)['can_restore'] === $new, "registry $code");
        Tree::verify($code, $packages[$code][$version]);
        check(hash_file('sha256',Tree::archive($code)) === $hashes[$code][$version], "archive $code");
        $data = $db->query("SELECT * FROM batch_{$code}_demo")->rows;
        check($data === [$new ? ['id'=>'42','label'=>null] : ['id'=>'42']], "schema and data $code");
    }
    check($db->query("SELECT value FROM batch_setting")->row['value'] === '0', 'maintenance');
    check(!$db->query("SELECT 1 FROM batch_ocn_snapshots WHERE slot='pending'")->rows, 'pending');
};
foreach ($codes as $code) {
    $svc->preview($code, $row($code)['revision']);
    $selected[$code] = $row($code)['revision'];
}
unset($selected['ocn_footer']);
$batch = new Batch($svc);
$state = $batch->start($batch->plan($selected));
$verify([]);
$state = $batch->step($state, $state['token']);
check($state['status'] === 'running', 'first ' . $state['error']);
$verify(['ocn_slider']);
$state = $batch->step($state, $state['token']);
check($state['status'] === 'done' && $state['done'] === 2, 'second ' . $state['error']);
$verify(['ocn_slider','ocn_benefits']);
echo "PASS two selected updates, unselected module untouched, files, ZIPs, registry, DDL, rows and checkpoints\n";
foreach (array_keys($selected) as $code) {
    $svc->restore($code, $row($code)['revision']);
    unset($selected[$code]);
    $verify(array_keys($selected));
}
echo "PASS independent rollback of both packages, original schema and data retained\n";
