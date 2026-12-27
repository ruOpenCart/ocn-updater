<?php
declare(strict_types=1);

use OcnUpdater\{Ocmod,Package,Tree};

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/components.php';
const DB_PREFIX = 'test_';
$dir = sys_get_temp_dir() . '/ocmod-' . bin2hex(random_bytes(8)) . '/';
define('DIR_SYSTEM', $dir . 'system/');
define('DIR_EXTENSION', $dir . 'extension/');
define('DIR_STORAGE', $dir);
$cache = DIR_EXTENSION . 'ocmod/system/engine/loader.php';
$original = DIR_SYSTEM . 'engine/loader.php';
mkdir(dirname($cache), 0700, true);
mkdir(dirname($original), 0700, true);
$db = new class {
    public array $rows = [];
    public function query(string $q): object { return $this; }
};
function check(bool $ok): void {
    if (!$ok) throw new LogicException('Unexpected cache state');
}
function blocked(callable $check): void {
    try { $check(); } catch (RuntimeException $e) {
        check(in_array($e->getMessage(), ['changed','incompatible','conflict'],true));
        return;
    }
    throw new LogicException('Unexpected acceptance');
}

try {
    $old = (new ReflectionClass(Package::class))->newInstanceWithoutConstructor();
    $new = clone $old;
    $old->xml = '<modification><file path="system/engine/loader.php"><operation><search>class Loader {}</search>' .
        '<add position="replace">class OldLoader {}</add></operation></file></modification>';
    $new->xml = str_replace('OldLoader', 'NewLoader', $old->xml);
    $originalData = "<?php\nclass Loader {}";
    $before = str_replace('class Loader', 'class OldLoader', $originalData);
    $after = str_replace('OldLoader', 'NewLoader', $before);
    $j = ['code'=>'ocn_theme_ai_simple','undo'=>false];
    $mod = ['modification_id'=>4,'code'=>$j['code'],'status'=>1];
    $verify = static function() use ($db,&$j,&$mod,$old,$new) { Ocmod::verify($db,$j,$mod,$old,$new); };
    file_put_contents($cache, $before);
    file_put_contents($original, $originalData);
    $db->rows = [['xml'=>'<modification><file path="catalog/controller/*.php"/></modification>']];
    $verify();
    $mod['status'] = 0;
    blocked($verify);
    $mod['status'] = 1;
    $db->rows = [['xml'=>'<modification><file path="system/engine/*.php"/></modification>']];
    blocked($verify);
    $db->rows = [];
    file_put_contents($original, $originalData . "\nclass Loader {}");
    blocked($verify);
    file_put_contents($original, $originalData);
    file_put_contents($cache, $before . ' ');
    blocked($verify);
    file_put_contents($cache, $before);
    $new->xml = str_replace('NewLoader','!',$new->xml);
    blocked($verify);
    $new->xml = str_replace('OldLoader', 'NewLoader', $old->xml);
    Ocmod::apply($j,$old,$new,false);
    check(file_get_contents($cache) === $after);
    blocked($verify);
    $j['maintenance'] = '0';
    $verify(); // PHP stopped after writing the new cache, before COMMIT.
    Ocmod::apply($j,$old,$new,true);
    check(file_get_contents($cache) === $before);
    $id = hash('sha256',serialize($j['ocmod']));
    $tmp = dirname($cache) . '/.ocn-' . hash('sha256',$id . 'loader.php') . '.tmp';
    file_put_contents($tmp,substr($after,0,-1));
    Ocmod::apply($j,$old,$new,true);
    check(!file_exists($tmp));
    // Simulate an interruption after writing the new cache and a partial theme file.
    $package = DIR_EXTENSION . $j['code'];
    mkdir($package);
    mkdir(DIR_STORAGE . 'marketplace');
    $old->files = ['install.json'=>'theme-old'];
    $new->files = ['install.json'=>'theme-new'];
    $j += ['sha'=>hash('sha256','zip2'),'before'=>base64_encode('zip1'),'after'=>base64_encode('zip2')];
    $id = hash('sha256', serialize([$j['ocmod'], $j['sha'], hash('sha256', $j['before'])]));
    $partial = $package . '/.ocn-' . hash('sha256', $id . 'install.json') . '.tmp';
    $archive = Tree::archive($j['code']);
    try {
        file_put_contents($archive, 'zip2');
        file_put_contents($package . '/install.json','theme-new');
        file_put_contents($partial, 'theme-o');
        file_put_contents($cache, $after);
        $verify();
        Tree::apply($j,$old,$new,true);
        Ocmod::apply($j,$old,$new,true);
        check(file_get_contents($cache) === $before && file_get_contents($archive) === 'zip1' &&
            file_get_contents($package . '/install.json') === 'theme-old' && !file_exists($partial));
    } finally {
        foreach ([$archive,$package . '/install.json',$partial] as $file) if (is_file($file)) unlink($file);
        rmdir($package);
        rmdir(DIR_STORAGE . 'marketplace');
    }
    unset($j['maintenance'],$j['ocmod']);
    $mod['status'] = 0;
    unlink($cache);
    $verify();
    Ocmod::apply($j,$old,$new,false);
    check(!file_exists($cache));
    echo "OCMOD cache, interruption, conflicts, disabled XML OK\n";
} finally {
    foreach ([$cache,$original,$tmp ?? ''] as $file) if (is_file($file)) unlink($file);
    foreach ([dirname($cache),dirname($cache,2),dirname($cache,3),DIR_EXTENSION,dirname($original),DIR_SYSTEM,$dir] as $folder) rmdir($folder);
}
