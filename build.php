<?php
// Build an offline bridge from two reviewed artifacts. The store never accepts a path or executable from a form.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/ocn_updater.ocmod/system/library/updater.php';
const BASE = '7eff40765a1a3a764a9a9fb0a8d4402f7fda778d5a847164c0f035cc1c9ff5fb';
function artifact(string $path, string $hash): PharData {
    if (!is_file($path) || hash_file('sha256', $path) !== $hash) throw new RuntimeException("Unexpected release: $path");
    return new PharData(realpath($path));
}
$a = artifact($argv[1] ?? __DIR__.'/../re/dist/opencart-4.1.0.4.RE1.zip', BASE);
// The RE builder has exported the committed core and installed the Admin package at this point.
$target = realpath($argv[2] ?? __DIR__.'/../re/build/staging/upload');
if (!$target || !str_contains(file_get_contents($target.'/system/startup.php'), "define('OCN_RE_VERSION', '4.1.0.4.RE2')") ||
    json_decode(file_get_contents($target.'/extension/ocn_admin/install.json'),true)['version'] !== \OcnUpdater\Updater::ADMIN_TARGET) {
    throw new RuntimeException('Expected staged RE2 with OCN Admin ' . \OcnUpdater\Updater::ADMIN_TARGET);
}
$paths = [
    'admin/controller/ocn/fixes.php', 'catalog/model/catalog/product.php',
    'catalog/controller/startup/session.php', 'system/library/session/re_db.php', 'system/library/re_index.php', 'image/catalog/ocn-re.png', 'cron.php',
    'system/library/retention_history.php',
    'system/library/retention_comparison.php',
    'system/library/re_scheduler.php',
    'extension/ocn_admin/admin/controller/event/extensions.php',
    'extension/ocn_admin/admin/language/en-gb/event/management.php',
    'extension/ocn_admin/admin/language/ru-ru/event/management.php',
    'extension/ocn_admin/admin/language/en-gb/other/service_demo.php',
    'extension/ocn_admin/admin/language/en-gb/other/service_performance.php',
    'extension/ocn_admin/admin/language/ru-ru/other/service_demo.php',
    'extension/ocn_admin/admin/language/ru-ru/other/service_performance.php',
    'extension/ocn_admin/admin/model/demo_images.php',
    'extension/ocn_admin/admin/model/demo_manifest.php',
    'extension/ocn_admin/admin/model/other/references.php',
    'extension/ocn_admin/admin/model/service_demo.php',
    'extension/ocn_admin/admin/model/service_performance.php',
    'extension/ocn_admin/admin/view/javascript/extensions.js',
    'extension/ocn_admin/admin/view/template/event/extensions.twig',
    'extension/ocn_admin/admin/view/template/event/service_demo.twig',
    'extension/ocn_admin/admin/view/template/event/service_performance.twig',
    'extension/ocn_admin/admin/controller/event/service.php',
    'extension/ocn_admin/admin/controller/event/toolbar.php',
    'extension/ocn_admin/admin/language/en-gb/event/tools.php',
    'extension/ocn_admin/admin/language/en-gb/other/service.php',
    'extension/ocn_admin/admin/language/en-gb/other/service_cache.php',
    'extension/ocn_admin/admin/language/en-gb/other/service_logs.php',
    'extension/ocn_admin/admin/language/ru-ru/event/tools.php',
    'extension/ocn_admin/admin/language/ru-ru/other/service.php',
    'extension/ocn_admin/admin/language/ru-ru/other/service_cache.php',
    'extension/ocn_admin/admin/language/ru-ru/other/service_logs.php',
    'extension/ocn_admin/admin/model/service_cache.php',
    'extension/ocn_admin/admin/model/service_logs.php',
    'extension/ocn_admin/admin/view/template/event/service.twig',
    'extension/ocn_admin/admin/view/template/event/service_cache.twig',
    'extension/ocn_admin/admin/view/template/event/service_cron.twig',
    'extension/ocn_admin/admin/view/template/event/service_logs.twig',
    'extension/ocn_admin/admin/view/template/event/tools.twig',

    'admin/controller/ocn/retention.php',
    'admin/language/en-gb/ocn/retention.php',
    'admin/language/ru-ru/ocn/retention.php',
    'admin/view/javascript/ocn/retention.js',
    'extension/ocn_admin/admin/controller/event/sidebar.php',
    'extension/ocn_admin/admin/controller/other/admin.php',
    'extension/ocn_admin/admin/language/en-gb/kit/risk.php',
    'extension/ocn_admin/admin/language/en-gb/kit/settings_history.php',
    'extension/ocn_admin/admin/language/en-gb/kit/version.php',
    'extension/ocn_admin/admin/language/en-gb/other/admin.php',
    'extension/ocn_admin/admin/language/en-gb/other/filemanager.php',
    'extension/ocn_admin/admin/language/ru-ru/kit/risk.php',
    'extension/ocn_admin/admin/language/ru-ru/kit/settings_history.php',
    'extension/ocn_admin/admin/language/ru-ru/kit/version.php',
    'extension/ocn_admin/admin/language/ru-ru/other/admin.php',
    'extension/ocn_admin/admin/language/ru-ru/other/filemanager.php',
    'extension/ocn_admin/admin/model/kit/settings_history.php',
    'extension/ocn_admin/admin/model/kit/version.php',
    'extension/ocn_admin/admin/view/javascript/admin.js',
    'extension/ocn_admin/admin/view/javascript/filemanager.js',
    'extension/ocn_admin/admin/view/javascript/kit/notice.js',
    'extension/ocn_admin/admin/view/javascript/kit/settings-history.js',
    'extension/ocn_admin/admin/view/javascript/kit/version.js',
    'extension/ocn_admin/admin/view/template/kit/version.twig',
    'extension/ocn_admin/admin/view/template/other/admin.twig',
    'extension/ocn_admin/admin/view/template/other/filemanager.twig',
    'extension/ocn_admin/install.json',
    'extension/ocn_admin/system/library/kit/kit.json',
    'extension/ocn_admin/system/library/kit/notice.php',
    'extension/ocn_admin/system/library/kit/risk.php',
    'system/storage/marketplace/ocn_admin.ocmod.zip',
    'system/startup.php'
];
// Keep the patch allowlist explicit. Reject unreviewed package changes or a stale marketplace copy.
$admin = new PharData($target . '/system/storage/marketplace/ocn_admin.ocmod.zip');
if ((json_decode($admin['system/library/kit/kit.json']->getContent(), true)['version'] ?? '') !== '0.2.0') {
    throw new RuntimeException('Expected OCN Admin with Kit 0.2.0');
}
$items = new RecursiveIteratorIterator($admin);
foreach ($items as $file) {
    $name = 'extension/ocn_admin/' . str_replace('\\', '/', $items->getSubPathName());
    $key = 'upload/' . $name;
    $new = $file->getContent();
    if (!isset($a[$key]) || $a[$key]->getContent() !== $new) {
        if (!in_array($name, $paths, true) || file_get_contents($target . '/' . $name) !== $new) {
            throw new RuntimeException('Unreviewed Admin change: ' . $name);
        }
    }
}
$patch = [];
foreach ($paths as $name) {
    if (str_starts_with($name, 'extension/ocn_admin/') && !isset($admin[substr($name, strlen('extension/ocn_admin/'))])) {
        throw new RuntimeException('Missing Admin file: ' . $name);
    }
    $key = 'upload/'.$name;
    $old = isset($a[$key]) ? $a[$key]->getContent() : null;
    $new = file_get_contents($target.'/'.$name);
    if ($new === $old || !$new) throw new RuntimeException($key);
    $patch[$name] = ['from' => $old === null ? null : hash('sha256',$old), 'to' => hash('sha256',$new), 'data'=>base64_encode($new)];
}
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
$zip['system/library/patch.php'] = "<?php\nreturn ".var_export($patch,true).";\n";
unset($zip);
if (!rename($tmp,$out)) throw new RuntimeException('Cannot write package');
file_put_contents($out.'.sha256', hash_file('sha256',$out).'  '.basename($out)."\n");
echo count($patch)." changes, ".filesize($out)." bytes\n";
