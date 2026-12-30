<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
const DB_PREFIX = 'test_';
const VERSION = '4.1.0.4';
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/components.php';

$service = new OcnUpdater\Components(new stdClass());
$stockDb = new class {
    public bool $held = true;
    public function query(string $sql): object {
        if (str_contains($sql, "table_name='test_ocn_quick_order_hold'")) return (object)['row'=>[1]];
        if ($sql !== 'SELECT 1 FROM `test_ocn_quick_order_hold` LIMIT 1 FOR UPDATE') throw new LogicException($sql);
        return (object)['row'=>$this->held ? [1] : []];
    }
};
$stock = new OcnUpdater\Components($stockDb);
$guard = new ReflectionMethod($stock, 'guardStock');
foreach (['1.22.0','1.23.0','1.23.1-beta.1','1.23.1','1.24.0'] as $version) {
    foreach ([[true,false,true],[false,true,true],[false,false,true],[true,false,false]] as [$undo,$cancel,$held]) {
        $stockDb->held = $held;
        $blocked = false;
        try {
            $guard->invoke($stock, ['code'=>'ocn_quick_order','undo'=>$undo,'old'=>['version'=>$version]], $cancel);
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'stock') throw $e;
            $blocked = true;
        }
        if ($blocked !== ($held && ($undo || $cancel) && in_array($version,['1.22.0','1.23.0','1.23.1-beta.1'],true))) {
            throw new LogicException('Unexpected Quick Order rollback decision for '.$version);
        }
    }
}
echo "Quick Order stock guard OK\n";
$state = new ReflectionMethod($service, 'state');
foreach ([
    ['ocn_benefits','1.0.0-beta.1','1.0.0','available'],
    ['ocn_admin','1.1.0-beta.2','1.0.0','newer'],
    ['ocn_theme_ai_simple','1.0.0','1.0.0','current'],
    ['ocn_language_russian','4.1.0.4.RE9','4.1.0.4.RE11','available'],
    ['ocn_language_russian','4.1.0.4.RE10','4.1.0.5.RE11','incompatible'],
    ['ocn_benefits','4.1.7.0','1.0.0','incompatible'],
    ['ocn_updater','1.0.0-beta.2','1.0.0','manual'],
    ['re','4.1.0.4.RE1','4.1.0.4.RE2','manual']
] as [$code,$current,$latest,$expected]) {
    $release = ['version'=>$latest,'sha256'=>str_repeat('a', 64)];
    if ($state->invoke($service, $code, $current, $release) !== $expected) throw new LogicException($code);
}

$root = sys_get_temp_dir() . '/ocn-' . bin2hex(random_bytes(8)) . '/';
define('DIR_EXTENSION', $root);
define('DIR_STORAGE', $root);
$code = 'ocn_benefits';
mkdir($root . $code, 0700, true);
mkdir($root . 'marketplace');
$old = (new ReflectionClass(OcnUpdater\Package::class))->newInstanceWithoutConstructor();
$new = clone $old;
$old->files = ['install.json'=>'v1','retired.txt'=>'removed'];
$new->files = ['install.json'=>'v2','admin/new.txt'=>'added'];
$j = ['code'=>$code, 'before'=>base64_encode('zip1'), 'after'=>base64_encode('zip2')];
$zip = OcnUpdater\Tree::archive($code);
try {
    foreach ($old->files as $name=>$bytes) file_put_contents("$root$code/$name", $bytes);
    file_put_contents($zip, 'zip1');
    OcnUpdater\Tree::apply($j, $old, $new, false);
    if (file_get_contents($zip) !== 'zip2') throw new LogicException('archive');
    file_put_contents("$root$code/install.json", 'edited');
    try {
        OcnUpdater\Tree::apply($j, $old, $new, true);
        throw new LogicException('lost local edit');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'conflict') throw $e;
    }
    // Simulate an interruption between individual replacements.
    file_put_contents("$root$code/install.json", 'v1');
    OcnUpdater\Tree::apply($j, $old, $new, true);
    OcnUpdater\Tree::verify($code, $old);
    if (file_get_contents($zip) !== 'zip1') throw new LogicException('restore');
} finally {
    foreach ($old->files + $new->files as $name=>$_) if (is_file("$root$code/$name")) unlink("$root$code/$name");
    if (is_dir("$root$code/admin")) rmdir("$root$code/admin");
    if (is_file($zip)) unlink($zip);
    rmdir($root . 'marketplace');
    rmdir($root . $code);
    rmdir($root);
}
echo "Component versions, tree conflict and interrupted rollback OK\n";
