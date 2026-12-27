<?php
// Build an offline bridge from two reviewed artifacts. The store never accepts a path or executable from a form.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/ocn_updater.ocmod/system/library/updater.php';
require_once __DIR__ . '/re3.php';
$base = $argv[1] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE2.zip';
$target = realpath($argv[2] ?? __DIR__.'/../re/build/updater-base/upload');
if (!$target) throw new RuntimeException('Run the RE builder with --allow-dirty --prepare-updater first');
$patch = Re3Bridge::generate($base, $target);
$legacy = Re3Bridge::legacy($base);
$src = __DIR__.'/ocn_updater.ocmod/';
$dist = __DIR__.'/dist/';
if (!is_dir($dist)) mkdir($dist);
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
$zip['system/library/re_index.php'] = file_get_contents($target.'/system/library/re_index.php');
$zip['system/library/patch.php'] = $legacy;
$zip['system/library/patch3.php'] = "<?php\nreturn ".var_export($patch,true).";\n";
unset($zip);
if (!rename($tmp,$out)) throw new RuntimeException('Cannot write package');
file_put_contents($out.'.sha256', hash_file('sha256',$out).'  '.basename($out)."\n");
echo count($patch['files'])." static changes + inventory, ".filesize($out)." bytes\n";
