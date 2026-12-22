<?php
// php tests/bridge.php [RE1.zip] [updater.zip] [admin.zip]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

function verified(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}

$base = dirname(__DIR__);
$release = new PharData(realpath($argv[1] ?? "$base/../re/dist/opencart-4.1.0.4.RE1.zip"));
$package = new PharData(realpath($argv[2] ?? "$base/dist/ocn_updater.ocmod.zip"));
$admin = new PharData(realpath($argv[3] ?? "$base/../admin/dist/ocn_admin.ocmod.zip"));
$root = "$base/dist/test-" . bin2hex(random_bytes(8)) . '/';
define('DIR_OPENCART', $root);
define('DIR_APPLICATION', $root . 'admin/');
define('DIR_EXTENSION', $root . 'extension/');
define('DIR_IMAGE', $root . 'image/');
define('DIR_SYSTEM', $root . 'system/');
define('DIR_STORAGE', DIR_SYSTEM . 'storage/');
define('DB_PREFIX', 'test_');
define('DB_DATABASE', 'test');
mkdir($root);
try {
    verified(json_decode($package['system/library/kit/kit.json']->getContent(), true)['version'] === '0.2.0', 'Kit');
    foreach (['patch.php','updater.php'] as $file) {
        file_put_contents($root . $file, $package['system/library/' . $file]->getContent());
    }
    require $root . 'updater.php';
    $patch = require $root . 'patch.php';
    foreach ($patch as $name => $change) {
        $path = $root . $name;
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
        if (isset($release['upload/' . $name])) file_put_contents($path, $release['upload/' . $name]->getContent());
    }
    $db = new class {
        public function escape(string $value): string { return $value; }
    };
    $updater = new OcnUpdater\Updater($db);
    $call = static fn(string $method, ...$args) => (new ReflectionMethod($updater, $method))->invoke($updater, ...$args);
    $before = ['admin' => [['status' => 1]]];
    $copy = $call('snapshot', $before);
    $call('write', $copy, false);
    $expected = [];
    $items = new RecursiveIteratorIterator($admin);
    foreach ($items as $file) {
        $name = 'extension/ocn_admin/' . str_replace('\\', '/', $items->getSubPathName());
        $old = $release['upload/' . $name] ?? null;
        if (!$old) $expected[] = "'" . substr($name, 10) . "'";
        if (!$old || $old->getContent() !== $file->getContent()) {
            verified(file_get_contents($root . $name) === $file->getContent(), $name);
        }
    }
    $actual = $call('newAdminPaths');
    sort($actual);
    sort($expected);
    verified($expected === $actual, 'New extension_path rows');
    $risk = $root . 'extension/ocn_admin/system/library/kit/risk.php';
    $original = file_get_contents($risk);
    file_put_contents($risk, 'local edit');
    try {
        $call('write', $copy, true);
        throw new LogicException('Rollback accepted local edit');
    } catch (RuntimeException $e) {
        verified($e->getMessage() === 'File changed' && file_get_contents($risk) === 'local edit', 'Conflict');
    }
    file_put_contents($risk, $original);
    $call('write', $copy, true);
    verified($call('snapshot', $before) === $copy, 'RE1 snapshot after rollback');
    echo count($patch) . ' changes, ' . count($expected) . " new paths, conflict and rollback OK\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($root);
}
