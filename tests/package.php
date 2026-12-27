<?php
// php -d extension=zip tests/package.php [directory-with-ocn-zips ...]
declare(strict_types=1);

use OcnUpdater\Package;

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/package.php';

require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/github.php';

function ensurePackage(bool $ok, string $what): void {
    if (!$ok) throw new LogicException($what);
}

function invalidPackage(string $path, string $reason, string $code = 'ocn_benefits', string $version = '1.0.0'): void {
    try {
        new Package($path, $code, $version);
    } catch (RuntimeException $e) {
        ensurePackage($e->getMessage() === $reason, $e->getMessage() . ' instead of ' . $reason);
        return;
    }
    throw new LogicException('Accepted invalid package ' . $code);
}

function writePackage(string $path, array $files, string $link = ''): void {
    $zip = new ZipArchive();
    ensurePackage($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'open');
    foreach ($files as $name => $content) {
        ensurePackage($zip->addFromString($name, $content), $name);
    }
    if ($link !== '') {
        ensurePackage($zip->setExternalAttributesName($link, ZipArchive::OPSYS_UNIX, 0120777 << 16), 'link');
    }
    ensurePackage($zip->close(), 'close');
}

$meta = ['name' => 'Benefits', 'code' => 'ocn_benefits', 'version' => '1.0.0',
    'compatibility' => ['opencart_min' => '4.1.0.4', 'opencart_tested' => ['4.1.0.4'], 'php_min' => '8.1']];
$php = '<?php return true;';
$files = [
    'install.json' => json_encode($meta),
    'admin/controller/module/benefits.php' => $php,
    'admin/language/ru-ru/module/benefits.php' => $php,
    'admin/language/en-gb/module/benefits.php' => $php,
    'admin/view/template/module/benefits.twig' => 'test',
    'admin/controller/kit/menu.php' => $php,
    'system/library/kit/release.php' => $php
];
$path = tempnam(sys_get_temp_dir(), 'ocn-zip-');
try {
    writePackage($path, $files);
    $package = new Package($path, 'ocn_benefits', '1.0.0');
    ensurePackage($package->files === $files && $package->xml === '' && $package->meta === $meta, 'Contents');
    invalidPackage($path, 'unverified', 'ocn_slider');
    invalidPackage($path, 'unverified', 'ocn_benefits', '1.0.1');
    foreach (['../outside.php', '/admin/x.php', 'C:/x.php', 'admin/../test.php', 'admin/x.php/../a.php',
        'admin\\controller\\x.php', 'admin//file.php', 'admin/.user.ini', 'admin/con.php', 'admin/a.php:stream',
        'admin/controller/module/Benefits.php', 'admin/controller/module/benefits.php/a.php',
        'ocmod/ocn_theme_ai_simple.ocmod.xml', 'system/hidden.ocmod.xml', 'install.xml', 'other/a.php'] as $name) {
        writePackage($path, $files + [$name => $php]);
        invalidPackage($path, 'unverified');
    }
    writePackage($path, $files, 'admin/controller/module/benefits.php');
    invalidPackage($path, 'unverified');
    writePackage($path, ['install.json' => '{'] + $files);
    invalidPackage($path, 'unverified');
    foreach (['php_min' => '99.0', 'opencart_min' => '5.0.0.0', 'opencart_tested' => ['4.1.0.3']] as $key => $value) {
        $bad = $meta;
        $bad['compatibility'][$key] = $value;
        writePackage($path, ['install.json' => json_encode($bad)] + $files);
        invalidPackage($path, 'incompatible');
    }
    writePackage($path, $files + ['catalog/a.php' => '<?php function (']);
    invalidPackage($path, 'incompatible');
    writePackage($path, array_diff_key($files, ['admin/controller/module/benefits.php' => true]));
    invalidPackage($path, 'unverified');
    writePackage($path, $files + ['catalog/a.txt' => str_repeat('A', 32 * 1024 * 1024)]);
    invalidPackage($path, 'unverified');
    $fp = fopen($path, 'r+b');
    ftruncate($fp, 8 * 1024 * 1024 + 1);
    fclose($fp);
    invalidPackage($path, 'unverified');

    // Catalog entries must have a concrete package layout. The RE core is a separate archive.
    $codes = array_values(array_diff((new OcnUpdater\Github())->sources(), ['re']));
    $routes = (new ReflectionClass(Package::class))->getConstant('ROUTES');
    $accepted = array_map(static fn(string $name): string => 'ocn_' . $name, array_keys($routes));
    sort($codes);
    sort($accepted);
    ensurePackage($accepted === $codes, 'Package routes differ from catalog sources');
    foreach (['bundles', 'gifts', 'price_drop', 'recent', 'related', 'callback', 'contacts', 'stories', 'timer'] as $name) {
        $code = 'ocn_' . $name;
        $route = match ($name) {
            'bundles', 'gifts' => 'total/' . $code,
            'price_drop' => 'other/price_drop',
            default => 'module/' . $code
        };
        $fixture = ['install.json' => json_encode(['code' => $code] + $meta)];
        foreach ($files as $file => $content) {
            if ($file !== 'install.json') $fixture[str_replace('module/benefits', $route, $file)] = $content;
        }
        writePackage($path, $fixture);
        ensurePackage((new Package($path, $code, '1.0.0'))->files === $fixture, $code);
        unset($fixture["admin/controller/$route.php"]);
        $fixture["admin/controller/module/$name.php"] = $php;
        writePackage($path, $fixture);
        invalidPackage($path, 'unverified', $code);
    }

    $build = dirname(__DIR__, 2) . '/re/build/';
    $dirs = array_slice($argv, 1) ?: [$build . 're-fix-4360/upload/system/storage/marketplace', $build . 'github-qa-old'];
    $count = 0;
    foreach ($dirs as $dir) {
        $archives = glob($dir . '/ocn*.ocmod.zip');
        if ($argc > 1) ensurePackage((bool)$archives, 'No OCN archives in ' . $dir);
        foreach ($archives as $archive) {
            $zip = new ZipArchive();
            ensurePackage($zip->open($archive, ZipArchive::RDONLY) === true, $archive);
            $info = json_decode($zip->getFromName('install.json'), true, 32, JSON_THROW_ON_ERROR);
            $code = basename($archive, '.ocmod.zip');
            $package = new Package($archive, $code, $info['version']);
            ensurePackage($package->meta === $info, 'Manifest ' . $archive);
            ensurePackage(count($package->files) + (int)($package->xml !== '') === $zip->numFiles, 'File count ' . $archive);
            foreach ($package->files as $file => $bytes) {
                ensurePackage($zip->getFromName($file) === $bytes, $file);
            }
            if ($code === 'ocn_theme_ai_simple') {
                $xml = 'ocmod/ocn_theme_ai_simple.ocmod.xml';
                ensurePackage($package->xml === $zip->getFromName($xml), 'Theme XML');
                foreach (['', '<broken', '<!DOCTYPE modification>' . $package->xml,
                    str_replace('system/engine/loader.php', '../outside.php', $package->xml),
                    str_replace('<code>ocn_theme_ai_simple', '<code>bad', $package->xml)] as $content) {
                    writePackage($path, $package->files + [$xml => $content]);
                    invalidPackage($path, 'unverified', $code, $info['version']);
                }
            }
            $zip->close();
            $count++;
        }
    }
    echo "OK: package guards and $count local OCN archives\n";
} finally {
    if (is_file($path)) unlink($path);
}
