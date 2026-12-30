<?php
// php -d extension=zip tests/chain.php [directory containing 1.2.0/, 1.3.0/, 1.4.0/]
declare(strict_types=1);

namespace OcnUpdater;

if (PHP_SAPI !== 'cli') exit;
define('DB_PREFIX', 'ocn_chain_test_');
require __DIR__ . '/github.php'; // offline cURL and error assertions
require __DIR__ . '/../ocn_updater.ocmod/system/library/components.php';

$source = $argv[1] ?? dirname(__DIR__, 2) . '/exchange/dist';
$sums = [
    '1.2.0'=>'7cea331b2f1e25cfac0a5a5cffbde1fb598a3513e317cce8839a5266cfada356',
    '1.3.0'=>'60852abe4ce987aff12097e6c914454d83e2eed33d864bdec709476b9cc1888f',
    '1.4.0'=>'9668ed94e050b113cce5433c33933459fcf45439eaa436a5058551ecb14196c7'
];
$archives = [];
foreach ($sums as $version=>$hash) {
    $archives[$version] = file_get_contents("$source/$version/ocn_exchange.ocmod.zip");
    check(hash('sha256',$archives[$version]) === $hash, "Check published ZIP $version");
}
$index['packages'][$code][0]['sha256']=$latest['sha256']=$sums['1.4.0'];
$index['packages'][$code][1]['sha256']=$sums['1.3.0'];
$release['assets'][0]['digest']='sha256:'.$sums['1.3.0'];
$release['assets'][0]['size']=strlen($archives['1.3.0']);
$service = new Components(new \stdClass()); // no SQL during file-only planning
$build = new \ReflectionMethod($service,'stages');
$unpack = new \ReflectionMethod($service,'unpack');
$tmp = tempnam(sys_get_temp_dir(), 'ocn-route-');
try {
    $queue = [[$v2,200,json_encode($index)]];
    $route = $github->path($code,'1.2.0',$latest);
    $plan = static fn() => $build->invoke($service,$code,['version'=>'1.2.0','name'=>'Exchange'],
        $archives['1.2.0'],$tmp,$route);
    foreach ([false,true] as $corrupted) {
        file_put_contents($tmp,$archives['1.4.0']);
        $queue = [[$tagApi,200,json_encode($release)],[$via['asset'],200,$archives['1.3.0'].($corrupted?'x':'')]];
        if ($corrupted) {
            array_shift($queue); // The verified metadata is shared, the ZIP must be fetched again.
            fails('unverified',$plan);
        } else {
            $steps=$plan();
            check(count($steps)===2,'Two steps');
            foreach ($steps as $i=>$step) {
                [$src,$dst]=$unpack->invoke($service,$step,$tmp);
                check($src->meta['version']===array_keys($sums)[$i] && $dst->meta['version']===array_keys($sums)[$i+1],
                    'Version pair');
                check($step['schema']===[] && in_array($src->meta['version'],$dst->meta['ocn_schema']['from'],true),
                    'The destination manifest approves the previous version');
            }
            check($steps[0]['after']===$steps[1]['before'],'Adjacent snapshots share the same ZIP');
        }
        check(!$queue,'Expected pinned release requests');
    }
} finally { unlink($tmp); }

// The first bridge remains reversible when the newer one is added. Never discard a live RE3 point.
$type = new \ReflectionClass(Package::class);
$old = $type->newInstanceWithoutConstructor();
$old->meta=['code'=>'ocn_updater','version'=>'1.0.2','ocn_self_update'=>1,'ocn_schema'=>['format'=>1,'from'=>[],'tables'=>[]]];
foreach (['admin/controller/event/header.php','catalog/controller/cron/updater.php','system/library/kit/notice.php',
    'system/library/kit/kit.json','system/library/activity.php','system/library/components.php','system/library/github.php',
    'system/library/package.php','system/library/schema.php','system/library/tree.php','system/library/patch.php',
    'system/library/re_index.php','system/library/recover.php'] as $name) $old->files[$name]='same';
$new=clone $old;
$new->meta['version']='1.1.0';
$new->files['system/library/patch3.php']='new';
Package::selfTransition($old,$new,true);
fails('conflict',fn()=>Package::selfTransition($old,$new,true,true));
$old->files['system/library/patch3.php']='new';
Package::selfTransition($old,$new,true,true);
$new->files['system/library/patch3.php']='changed';
fails('conflict',fn()=>Package::selfTransition($old,$new,false,true));
echo "OK: published Exchange 1.2.0, 1.3.0, 1.4.0, manifest checks, changed bridge and both RE guards\n";
