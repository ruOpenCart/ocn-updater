<?php
// php tests/bridge.php [RE1.zip] [updater.zip] [admin.zip] [staging-local/upload]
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
        if (isset($argv[4])) {
            // Git exports LF even when the development store uses CRLF.
            $target = rtrim($argv[4], '/\\') . '/' . $name;
            verified(is_file($target) && hash_file('sha256', $target) === $change['to'], "RE2 target mismatch: $name");
        }
        $path = $root . $name;
        $parent = $name === 'admin/view/javascript/ocn/retention.js' ? dirname($path, 2) : dirname($path);
        if (!is_dir($parent)) mkdir($parent, 0755, true);
        if (isset($release['upload/' . $name])) file_put_contents($path, $release['upload/' . $name]->getContent());
    }
    $db = new class {
        public array $queries = [];
        public function query(string $sql): object {
            $this->queries[] = $sql;
            $admin = str_contains($sql, 'FROM test_extension_install') ? [['status' => 1, 'extension_install_id' => 42]] : [];
            return (object)['rows' => $admin];
        }
        public function escape(string $value): string { return $value; }
    };
    $updater = new OcnUpdater\Updater($db);
    $call = static fn(string $method, ...$args) => (new ReflectionMethod($updater, $method))->invoke($updater, ...$args);
    $before = $call('records');
    $call('migrate', $before);
    $queries = implode("\n", $db->queries);
    $installer = file_get_contents(dirname($base, 2) . '/upload/install/ocn_install.php');
    foreach ([
        'ui' => 'admin/view/marketplace/extension/after',
        'before' => 'admin/controller/extension/*/before',
        'after' => 'admin/controller/extension/*/after',
    ] as $method => $trigger) {
        $code = "re_retention_$method";
        $action = "ocn/retention.$method";
        verified(substr_count($queries, "'$code'") === 2 && substr_count($queries, "'$action'") === 2, "Conflict guard $code");
        verified(str_contains($queries, "`trigger`='$trigger',action='$action',status=1"), "Migration $code");
        verified(substr_count($installer, "'$code'") === 1 && str_contains($installer, "'$trigger', '$action'"), "Installer $code");
    }
    $ids = [['event_id' => 20], ['event_id' => 21], ['event_id' => 22]];
    $call('reverse', ['before' => $before, 'after' => ['events' => $ids, 'paths' => []]]);
    foreach ($ids as $event) {
        verified(in_array('DELETE FROM test_event WHERE event_id=' . $event['event_id'], $db->queries, true), 'Remove registered event');
    }
    $modified = ['catalog/model/checkout/order.php', 'system/library/cart/cart.php', 'admin/view/template/sale/returns_form.twig'];
    verified($call('overrides', array_keys($patch)) === [], 'No OCMOD copies');
    foreach ([...$modified, 'catalog/controller/checkout/checkout.php'] as $name) {
        $path = DIR_EXTENSION . 'ocmod/' . $name;
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
        file_put_contents($path, 'copy');
    }
    $found = $call('overrides', array_keys($patch));
    sort($found);
    sort($modified);
    verified($found === $modified, 'OCMOD copies of migrated files only');
    $copy = $call('snapshot', $before);
    $call('write', $copy, false);
    verified(is_file(DIR_SYSTEM . 'library/retention_history.php'), 'Retention cleanup library');
    verified(is_file(DIR_SYSTEM . 'library/retention_comparison.php'), 'Retention comparison library');
    verified(is_file(DIR_SYSTEM . 'library/re_scheduler.php'), 'RE scheduler');
    $jsDir = DIR_APPLICATION . 'view/javascript/ocn';
    verified($copy['create_js_dir'] && is_file($jsDir . '/retention.js'), 'RE1 missing JS directory');
    foreach (['controller/ocn/retention.php', 'language/en-gb/ocn/retention.php', 'language/ru-ru/ocn/retention.php'] as $name) {
        verified(is_file(DIR_APPLICATION . $name), $name);
    }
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
    verified(!is_dir($jsDir), 'Remove newly created empty directory');
    $call('write', $copy, false);
    file_put_contents($jsDir . '/custom.js', 'custom');
    $call('write', $copy, true);
    verified(file_get_contents($jsDir . '/custom.js') === 'custom', 'Preserve local files');
    unlink($jsDir . '/custom.js');
    $existing = $call('snapshot', $before);
    $call('write', $existing, false);
    $call('write', $existing, true);
    verified(is_dir($jsDir), 'Keep pre-existing empty directory');
    echo count($patch) . ' changes, ' . count($expected) . " new paths, conflict and rollback OK\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($root);
}
