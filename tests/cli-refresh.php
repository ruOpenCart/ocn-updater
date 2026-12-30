<?php
// Run with PHP CLI and ZipArchive. Supply the clean RE5 ZIP and the release Updater ZIP.
namespace Opencart\System\Engine {
    class Controller { public object $request; }
}
namespace Opencart\Admin\Controller\Extension\OcnUpdater\Other {
    function opcache_invalidate(string $file, bool $force): bool {
        if (!$force) throw new \RuntimeException('Expected forced invalidation');
        $GLOBALS['invalidated'][] = $file;
        return true;
    }
}
namespace {
    if (PHP_SAPI !== 'cli' || $argc !== 3) exit(2);
    if (!function_exists('opcache_invalidate')) {
        function opcache_invalidate(string $file, bool $force): bool { throw new RuntimeException('Use the spy'); }
    }
    $dir = sys_get_temp_dir() . '/re6-cli-' . bin2hex(random_bytes(10));
    $directories = ['', '/admin', '/admin/controller', '/admin/controller/other', '/system', '/system/library'];
    foreach ($directories as $part) mkdir($dir . $part, 0700);
    define('DIR_APPLICATION', $dir . '/admin/');
    define('DIR_SYSTEM', $dir . '/system/');
    define('OCN_RE_VERSION', '4.1.0.4.RE6');
    $controller = $dir . '/admin/controller/other/updater.php';
    $patch = DIR_SYSTEM . 'library/patch6.php';
    $startup = DIR_SYSTEM . 'startup.php';
    try {
        $zip = new ZipArchive();
        if ($zip->open($argv[1]) !== true) throw new RuntimeException('Missing RE5');
        $original = $zip->getFromName('upload/system/startup.php');
        $zip->close();
        if ($zip->open($argv[2]) !== true) throw new RuntimeException('Missing Updater');
        file_put_contents($patch, $zip->getFromName('system/library/patch6.php'));
        $zip->close();
        copy(__DIR__.'/../ocn_updater.ocmod/admin/controller/other/updater.php', $controller);
        require $controller;
        $service = new \Opencart\Admin\Controller\Extension\OcnUpdater\Other\Updater();
        $method = new ReflectionMethod($service, 'refreshRecoveredCore');
        foreach ([
            ['POST', [], $original, false],
            ['GET', ['ocn_reloaded'=>1], $original, false],
            ['GET', [], $original."\n", false],
            ['GET', [], str_replace('RE5', 'RE6', $original), false],
            ['GET', [], $original, true],
        ] as [$verb, $params, $body, $expected]) {
            file_put_contents($startup, $body);
            $service->request = (object)['server'=>['REQUEST_METHOD'=>$verb], 'get'=>$params];
            $invalidated = [];
            if ($method->invoke($service) !== $expected || in_array($startup, $invalidated, true) !== $expected) {
                throw new RuntimeException('Unexpected invalidation for '.$verb);
            }
        }
        echo "PASS stale CLI recovery, normal marker, edits, redirect guard and POST\n";
    } finally {
        foreach ([$startup, $patch, $controller] as $file) if (is_file($file)) unlink($file);
        foreach (array_reverse($directories) as $part) rmdir($dir.$part);
    }
}
