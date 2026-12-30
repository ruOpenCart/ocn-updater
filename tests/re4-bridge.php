<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../re4.php';
$base = $argv[1] ?? __DIR__ . '/../../re/dist/opencart-4.1.0.4.RE3.zip';
$package = $argv[2] ?? __DIR__ . '/../dist/1.2.0/ocn_updater.ocmod.zip';
$zip = new PharData(realpath($package));
$original = new PharData(realpath($base));
$root = __DIR__ . '/../dist/re4-test-' . bin2hex(random_bytes(8)) . '/';
define('DIR_OPENCART', $root);
define('DIR_SYSTEM', $root . 'system/');
define('DIR_EXTENSION', $root . 'extension/');
define('DB_PREFIX', 'oc_');
define('DB_DATABASE', 'test');
define('OCN_RE_VERSION', Re4Bridge::FROM);

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

function stage(string $path, string $bytes): void {
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
    check(file_put_contents($path, $bytes) === strlen($bytes), "Stage $path");
}

$paths = [...Re4Bridge::PATHS, 'system/ocn-integrity.json'];
try {
    foreach (Re4Bridge::previousFiles($base) as $name=>$bytes) {
        check($zip[$name]->getContent() === $bytes, "Original recovery data: $name");
    }
    foreach (['updater.php', 'patch.php', 'patch3.php', 'patch4.php'] as $file) {
        stage($root . "updater/$file", $zip["system/library/$file"]->getContent());
    }
    foreach ($paths as $name) stage($root . $name, $original["upload/$name"]->getContent());

    require $root . 'updater/updater.php';
    $db = new class {
        public array $pending = [];
        public array $snapshot = [];
        public function query(string $sql): object {
            if (str_starts_with($sql, 'SELECT id FROM oc_ocn_updater WHERE phase')) return (object)['rows'=>$this->pending];
            if (str_contains($sql, 'WHERE id=3')) return (object)['row'=>$this->snapshot];
            throw new RuntimeException("Unexpected SQL: $sql");
        }
    };
    $updater = new OcnUpdater\Updater($db);
    $call = fn(string $name, ...$args) => (new ReflectionMethod($updater, $name))->invoke($updater, ...$args);
    $call('selectStep');
    $patch = (new ReflectionProperty($updater, 'patch'))->getValue($updater);
    check(array_key_last($patch) === 'system/startup.php', 'Version is written last');
    check($call('records') === [] && $call('registrationMatches', [], false),
        'RE4 uses no Admin registration or version');
    $snapshot = $call('snapshot', []);
    $install = json_decode(base64_decode($patch['system/ocn-integrity.json']['data']), true, 16, JSON_THROW_ON_ERROR);
    $prior = json_decode($original['upload/system/ocn-integrity.json']->getContent(), true, 16, JSON_THROW_ON_ERROR);
    check($install['version'] === Re4Bridge::TO && $install['packages'] === $prior['packages'], 'Inventory preserves packages');
    $call('write', $snapshot, false);
    foreach ($paths as $name) check(hash_file('sha256', $root . $name) === $patch[$name]['to'], "Apply $name");
    $db->pending = [['id'=>3]];
    $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
    $db->snapshot = ['snapshot'=>$json, 'checksum'=>hash('sha256', $json)];
    $call('selectStep');
    check($call('patchId') === $snapshot['patch'], 'Interrupted recovery uses original inventory and same patch');
    $call('write', $snapshot, true);
    foreach ($paths as $name) check(file_get_contents($root . $name) === $original["upload/$name"]->getContent(), "Rollback $name");
    echo "PASS RE3 baseline, RE4 write, inventory, recovery, rollback and legacy bridge bytes\n";
} finally {
    if (is_dir($root)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir()) rmdir($entry->getPathname()); else unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
