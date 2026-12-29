<?php
declare(strict_types=1);

// Exercise the RE3 file contract without touching a store or creating a release archive.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../ocn_updater.ocmod/system/library/updater.php';
define('DIR_OPENCART', sys_get_temp_dir() . '/ocn-bridge-' . bin2hex(random_bytes(10)) . '/');
define('DIR_SYSTEM', DIR_OPENCART . 'system/');
$updater = (new ReflectionClass(OcnUpdater\Updater::class))->newInstanceWithoutConstructor();
$call = fn(string $name, ...$args) => (new ReflectionMethod($updater, $name))->invoke($updater, ...$args);
$helper = 'system/library/re_thumbnail.php';
$paths = [$helper,'system/library/mail/smtp.php','catalog/model/tool/image.php','catalog/model/catalog/product.php','system/startup.php'];
$source = ['version'=>'4.1.0.4.RE2', 'packages'=>['ocn_admin'=>'1.1.0'], 'files'=>[]];
$patch = [];
$check = static function(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
try {
    foreach ($paths as $name) {
        $file = DIR_OPENCART.$name;
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true);
        if ($name !== $helper) {
            file_put_contents($file, $name);
            $source['files'][$name] = hash('sha256',$name);
        }
        $patch[$name] = ['from'=>$source['files'][$name] ?? null, 'to'=>hash('sha256','new '.$name), 'data'=>base64_encode('new '.$name)];
    }
    (new ReflectionProperty($updater,'slot'))->setValue($updater,2);
    (new ReflectionProperty($updater,'patch'))->setValue($updater,$patch);
    $oldAdmin = ['admin'=>[['version'=>'1.1.0']]];
    $bundledAdmin = ['admin'=>[['version'=>'1.2.0']]];
    $updatedAdmin = ['admin'=>[['version'=>'1.2.1']]];
    $check($call('registrationMatches', $oldAdmin, false), 'RE2 requires the Admin migration baseline');
    $check(!$call('registrationMatches', $bundledAdmin, false), 'Newer Admin cannot replace the RE2 baseline');
    $check($call('registrationMatches', $bundledAdmin, true), 'Clean RE3 accepts bundled Admin');
    $check($call('registrationMatches', $updatedAdmin, true), 'Current RE3 accepts independently updated Admin');
    $check(!$call('registrationMatches', ['admin'=>[]], true), 'Missing registration on RE3');
    $check(!$call('registrationMatches', ['admin'=>[...$bundledAdmin['admin'], ...$updatedAdmin['admin']]], true), 'Duplicate registration on RE3');
    $target = json_decode($call('updatedInventory',json_encode($source)),true,16,JSON_THROW_ON_ERROR);
    $check($target['packages'] === $source['packages'] && $target['version'] === '4.1.0.4.RE3','Inventory');
    $corrupt = $source;
    $corrupt['files'][$helper] = 'user-owned';
    $check($call('updatedInventory',json_encode($corrupt)) === '', 'Unknown helper');
    $snapshot = $call('snapshot', []);
    $call('write', $snapshot, false);
    foreach ($paths as $name) $check(hash_file('sha256',DIR_OPENCART.$name) === $target['files'][$name], $name);
    $call('write', $snapshot, true);
    $check(!file_exists(DIR_OPENCART.$helper), 'New helper must be removed');
    foreach ($source['files'] as $name => $hash) $check(hash_file('sha256',DIR_OPENCART.$name) === $hash, 'Restore '.$name);
    echo "PASS RE3 SMTP, thumbnail helper, catalog, inventory and rollback\n";
} finally {
    foreach ($paths as $name) if (is_file(DIR_OPENCART.$name)) unlink(DIR_OPENCART.$name);
    foreach (['catalog/model/tool','catalog/model/catalog','catalog/model','catalog','system/library/mail','system/library','system',''] as $dir) {
        if (is_dir(DIR_OPENCART.$dir)) rmdir(DIR_OPENCART.$dir);
    }
}
