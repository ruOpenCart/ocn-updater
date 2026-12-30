<?php
// Build an offline bridge from two reviewed artifacts. The store never accepts a path or executable from a form.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/ocn_updater.ocmod/system/library/updater.php';
require_once __DIR__ . '/re3.php';
$re4 = ($argv[1] ?? '') === '--re4';
$re5 = ($argv[1] ?? '') === '--re5';
$re6 = ($argv[1] ?? '') === '--re6';
if ($re6) {
    require_once __DIR__ . '/re6.php';
    $base = $argv[2] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE5.zip';
    $source = $argv[3] ?? __DIR__.'/../../upload';
    $target = str_starts_with($source, '--commit=') ? $source : realpath($source);
    if (!$target) throw new RuntimeException('Expected reviewed RE6 upload directory');
    $patch = Re6Bridge::generate($base, $target);
    $generated = Re6Bridge::previousFiles($base);
    $generated['system/library/patch6.php'] = "<?php\nreturn " . var_export($patch, true) . ";\n";
} elseif ($re5) {
    require_once __DIR__ . '/re5.php';
    $base = $argv[2] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE4.zip';
    $source = $argv[3] ?? __DIR__.'/../re/build/updater-base/upload';
    $target = str_starts_with($source, '--commit=') ? $source : realpath($source);
    if (!$target) throw new RuntimeException('Expected reviewed RE5 upload directory');
    $patch = Re5Bridge::generate($base, $target);
    $generated = Re5Bridge::previousFiles($base);
    $generated['system/library/patch5.php'] = "<?php\nreturn " . var_export($patch, true) . ";\n";
} elseif ($re4) {
    require_once __DIR__ . '/re4.php';
    $base = $argv[2] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE3.zip';
    $target = realpath($argv[3] ?? __DIR__.'/../re/build/updater-base/upload');
    if (!$target) throw new RuntimeException('Expected reviewed RE4 upload directory');
    $patch = Re4Bridge::generate($base, $target);
    $generated = Re4Bridge::previousFiles($base);
    $generated['system/library/patch4.php'] = "<?php
return ".var_export($patch,true).";
";
} else {
    $base = $argv[1] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE2.zip';
    $target = realpath($argv[2] ?? __DIR__.'/../re/build/updater-base/upload');
    if (!$target) throw new RuntimeException('Run the RE builder with --allow-dirty --prepare-updater first');
    $patch = Re3Bridge::generate($base, $target);
    $generated = [
        'system/library/re_index.php' => file_get_contents($target.'/system/library/re_index.php'),
        'system/library/patch.php' => Re3Bridge::legacy($base),
        'system/library/patch3.php' => "<?php
return ".var_export($patch,true).";
",
    ];
}
$src = __DIR__.'/ocn_updater.ocmod/';
$dist = __DIR__.'/dist/';
if ($re4 || $re5 || $re6) $dist .= json_decode(file_get_contents($src.'install.json'), true, 16, JSON_THROW_ON_ERROR)['version'].'/';
if (!is_dir($dist)) mkdir($dist, 0755, true);
$out = $dist.'ocn_updater.ocmod.zip';
$tmp = $dist.'build-'.bin2hex(random_bytes(5)).'.zip';
$zip = new PharData($tmp);
foreach (['admin/controller/other/updater.php','system/library/updater.php','install.json'] as $required) {
    if (!is_file($src.$required)) throw new RuntimeException($required);
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
    $file = str_replace('\\','/', $f->getPathname());
    $name = substr($file,strlen($src));
    if ($f->isLink() || !preg_match('~^(?:install\.json|system/library/kit/kit\.json|catalog/controller/cron/updater\.php|(?:admin|system)/[a-z0-9_/-]+\.(?:php|twig|css|js))$~D',$name)) throw new RuntimeException($name);
    $bytes = str_replace("\r\n","\n",file_get_contents($file));
    if (str_ends_with($name,'.php')) PhpToken::tokenize($bytes,TOKEN_PARSE);
    $zip[$name] = $bytes;
}
foreach (['LICENSE','LICENSE.ru.txt'] as $name) $zip['system/library/licenses/'.$name] = file_get_contents(__DIR__.'/'.$name);
foreach ($generated as $name => $bytes) $zip[$name] = $bytes;
unset($zip);
if (!rename($tmp,$out)) throw new RuntimeException('Cannot write package');
file_put_contents($out.'.sha256', hash_file('sha256',$out).'  '.basename($out)."\n");
echo count($patch['files'])." static changes + inventory, ".filesize($out)." bytes\n";
