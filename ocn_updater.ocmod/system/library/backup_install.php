<?php
declare(strict_types=1);

namespace OcnUpdater;

use RuntimeException as Failure;

/** Offline operator API. No HTTP route. The store and its workers must stay stopped. */
trait BackupInstall {
    private function backupVault(): string {
        $vault = getenv('OCN_BACKUP_DIR');
        if (!$vault || realpath($vault) !== $vault || !is_dir($vault) || (fileperms($vault) & 0077)) {
            throw new Failure('vault');
        }
        return $vault;
    }

    private function backupExclusive(callable $action): void {
        if (PHP_SAPI !== 'cli' || getenv('OCN_BACKUP_INSTALL_OFFLINE') !== '1') throw new Failure('offline');
        $lock = hash('sha256', DB_DATABASE . ':' . $this->p . 'ocn_updater');
        if ((int)$this->query("SELECT GET_LOCK('$lock',0) AS ok")->row['ok'] !== 1) throw new Failure('busy');
        try {
            $tables = $this->query("SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name IN ('{$this->p}setting','{$this->p}extension_install','{$this->p}extension_path',
                '{$this->p}modification','{$this->p}ocn_snapshots') AND ENGINE='InnoDB'")->rows;
            if (count($tables) !== 5 || $this->maintenance() !== '1'
                || $this->query("SELECT id FROM {$this->p}ocn_updater WHERE phase IN ('applying','undoing')")->rows
                || $this->query("SELECT extension FROM {$this->p}extension WHERE extension='ocn_backup'
                    AND type='module' AND code='backup'")->rows !== [['extension'=>'ocn_backup']]) throw new Failure('conflict');
            $action();
        } finally {
            $this->query("SELECT RELEASE_LOCK('$lock')");
        }
    }

    private function backupTransaction(callable $action): void {
        $this->query('START TRANSACTION');
        try {
            if ($this->maintenance() !== '1') throw new Failure('offline');
            $action();
            $this->query('COMMIT');
        } catch (\Throwable $error) {
            $this->query('ROLLBACK');
            throw $error;
        }
    }

    private function backupJournal(string $receipt): array {
        $j = $this->snapshot('ocn_backup', 'pending');
        if (empty($j['write_id']) || !hash_equals($j['write_id'], $receipt) || $j['undo'] !== false
            || !hash_equals($j['vault'], hash('sha256', $this->backupVault()))
            || !hash_equals($j['old_sha'], hash('sha256', base64_decode($j['before'], true)))
            || !hash_equals($j['sha'], hash('sha256', base64_decode($j['after'], true)))) throw new Failure('backup');
        return $j;
    }

    private function backupSwitch(string $receipt, bool $back, bool $confirm = false): void {
        $j = $this->backupJournal($receipt);
        $temp = tempnam(sys_get_temp_dir(), 'ocn');
        if (!$temp) throw new Failure('backup');
        try {
            [$old,$new] = $this->unpack($j, $temp);
        } finally {
            unlink($temp);
        }
        $this->backupTransaction(function () use ($j,$old,$new,$back,$confirm) {
            $current = $this->registry('ocn_backup');
            $j['undo'] = $current == $j['new'];
            if ($confirm && !$j['undo']) throw new Failure('changed');
            $this->sync($j, $old, $new, !$confirm && $back === $j['undo']);
            if (!$confirm) Tree::apply($j, $old, $new, $back);
            Tree::verify('ocn_backup', $back ? $old : $new);
            if (!hash_equals($j[$back ? 'old_sha' : 'sha'], hash_file('sha256', Tree::archive('ocn_backup')))) {
                throw new Failure('conflict');
            }
            if ($back || $confirm) {
                $this->query("DELETE FROM {$this->p}ocn_snapshots WHERE code='ocn_backup' AND slot='pending'");
            }
        });
    }

    /** Both digests come from trusted release metadata, never from the incoming ZIP. */
    public function installBackup(\OcnBackup\Engine $engine, string $from, string $oldSha, string $zip,
        string $sha, string $to, string $point, string $digest): void {
        $this->backupExclusive(function () use ($engine,$from,$oldSha,$zip,$sha,$to,$point,$digest) {
            if ($this->pending()) throw new Failure('busy');
            $this->backupVault();
            $archive = Tree::archive('ocn_backup');
            foreach ([[$archive,$oldSha],[$zip,$sha]] as [$path,$expected]) {
                if (!stream_is_local($path) || is_link($path) || !is_file($path) || filesize($path) > 8388608
                    || !hash_equals($expected, hash_file('sha256', $path))) throw new Failure('unverified');
            }
            if (!preg_match('/^\d+\.\d+\.\d+$/D', $to) || !version_compare($to, $from, '>')) throw new Failure('incompatible');
            $old = new Package($archive, 'ocn_backup', $from);
            $new = new Package($zip, 'ocn_backup', $to);
            $legacy = $from === '1.6.0';
            if ($legacy && ($to !== '1.7.0' || $oldSha !== self::BACKUP_160
                || $sha !== self::BACKUP_170)) throw new Failure('unverified');
            $schema = $new->meta['ocn_schema'] ?? [];
            if (($schema['format'] ?? null) !== 1 || ($schema['tables'] ?? null) !== []
                || !in_array($from, $schema['from'] ?? [], true) || !Requirements::runtime()['opcache']) throw new Failure('incompatible');
            foreach ([$old,$new] as $pkg) {
                foreach (['engine','update_bridge','runtime','snapshot'] as $file) {
                    if ($legacy && $pkg === $old && $file === 'update_bridge') continue;
                    if (empty($pkg->files["system/library/$file.php"])) throw new Failure('incompatible');
                }
            }
            Tree::verify('ocn_backup', $old);
            $receipt = bin2hex(random_bytes(24));
            $preserve = function (string $expected) use ($old,$new,$archive,$oldSha,$zip,$sha,$receipt) {
                $this->backupTransaction(function () use ($expected,$old,$new,$archive,$oldSha,$zip,$sha,$receipt) {
                    $current = $this->registry('ocn_backup');
                    if ($current['version'] !== $expected || $this->pending()) throw new Failure('changed');
                    Tree::verify('ocn_backup', $old);
                    $j = ['code'=>'ocn_backup','write_id'=>$receipt,'undo'=>false,'old'=>$current,
                        'vault'=>hash('sha256', $this->backupVault()),
                        'new'=>array_replace($current, array_intersect_key($new->meta, array_flip(['name','description','version','author','link']))),
                        'old_sha'=>$oldSha,'sha'=>$sha,'before'=>base64_encode(file_get_contents($archive)),
                        'after'=>base64_encode(file_get_contents($zip))];
                    $this->sync($j, $old, $new, false);
                    $this->save('pending', $j);
                    $this->backupJournal($receipt);
                });
                return $receipt;
            };
            if ($legacy) {
                $this->upgradeBackup160($engine, $preserve, $point, $digest, $receipt);
                return;
            }
            require_once DIR_EXTENSION . 'ocn_backup/system/library/update_bridge.php';
            $installer = new class(fn()=>$this->registry('ocn_backup')['version'], $preserve,
                fn()=>$this->backupSwitch($receipt, false), fn($id)=>$this->backupSwitch($id, true))
                implements \OcnBackup\IndependentInstaller {
                public function __construct(private \Closure $version, private \Closure $save,
                    private \Closure $apply, private \Closure $restore) {}
                public function installed(): string { return ($this->version)(); }
                public function preserve(string $expected): string { return ($this->save)($expected); }
                public function install(string $zip, string $sha256, string $target): void {
                    // Only use the verified bytes already committed to the pending journal.
                    ($this->apply)();
                }
                public function rollback(string $receipt): void { ($this->restore)($receipt); }
            };
            \OcnBackup\UpdateBridge::apply($engine, $installer, $zip, $sha, $from, $to, $point, $digest);
            $this->backupSwitch($receipt, false, true);
        });
    }

    // Backup 1.6.0 predates UpdateBridge. Keep the rollback journal through a real
    // restore with the new code, outside the PHP process holding the old classes.
    private function upgradeBackup160(\OcnBackup\Engine $engine, \Closure $preserve, string $point,
        string $digest, string $receipt): void {
        $vault = $this->backupVault();
        $dir = getenv('OCN_RESTORE_DIR');
        if (!function_exists('proc_open') || !is_file(__DIR__.'/backup_trial.php') || !$dir
            || realpath($dir) !== $dir || !is_dir($dir)
            || (fileperms($dir) & 0077) || count(scandir($dir)) !== 2
            || !getenv('OCN_RESTORE_DATABASE') || !getenv('OCN_RESTORE_USER') || !getenv('OCN_RESTORE_PASSWORD')
            || !strcasecmp(DB_DATABASE, getenv('OCN_RESTORE_DATABASE')) || !is_file(DIR_APPLICATION . 'config.php')
            || !preg_match('/^[a-f0-9]{32}$/D', $point) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new Failure('trial');
        }
        $schedule = static function () use ($vault): string {
            $path = "$vault/.schedule.json";
            if (is_link($path) || (file_exists($path) && !is_file($path))) throw new Failure('schedule');
            return is_file($path) ? hash_file('sha256', $path) : '';
        };
        $saved = false;
        $initial = '';
        try {
            $engine->whileIdle(function () use ($engine,$point,$digest,$vault,$preserve,$receipt,$schedule,&$saved,&$initial) {
                $path = "$vault/.last-restore.json";
                if (is_link($path) || !is_file($path) || filesize($path) > 65536) throw new Failure('trial');
                $trial = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
                if (($trial['state'] ?? '') !== 'passed' || ($trial['id'] ?? '') !== $point
                    || ($trial['sha256'] ?? '') !== $digest || !is_int($trial['at'] ?? null)
                    || $trial['at'] > time() || $trial['at'] < time()-86400) throw new Failure('trial');
                $engine->assertSafetyCopy($point,$digest);
                $manifest = "$vault/$point/manifest.json";
                if (is_link("$vault/$point") || is_link($manifest) || !is_file($manifest)
                    || !hash_equals($digest, hash_file('sha256', $manifest))
                    || (json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR)['package'] ?? '') !== '1.6.0') {
                    throw new Failure('trial');
                }
                $initial = $schedule();
                $preserve('1.6.0');
                $saved = true;
                $this->backupSwitch($receipt, false);
            });
            $child = proc_open([PHP_BINARY, __DIR__.'/backup_trial.php', $point, $digest],
                [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w']], $pipes, DIR_APPLICATION);
            if (!is_resource($child)) throw new Failure('trial');
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($child) !== 0 || $result !== $digest) throw new Failure('trial');
            $engine->whileIdle(function () use ($initial,$schedule,$receipt) {
                if ($initial !== $schedule()) throw new Failure('schedule');
                $this->backupSwitch($receipt, false, true);
            });
        } catch (\Throwable $error) {
            if ($saved && $this->pending()) {
                $engine->whileIdle(fn()=>$this->backupSwitch($receipt, true));
            }
            throw $error;
        }
    }

    /** A fresh offline process needs only Updater, the DB and the maintenance gate. */
    public function recoverBackup(?string $expectedJournal = null): void {
        $this->backupExclusive(function () use ($expectedJournal) {
            $j = $this->snapshot('ocn_backup', 'pending');
            if ($expectedJournal !== null && (!hash_equals($expectedJournal, hash('sha256', json_encode($j, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))
                || $j['old']['version'] !== '1.6.0' || $j['new']['version'] !== '1.7.0'
                || $j['old_sha'] !== self::BACKUP_160 || $j['sha'] !== self::BACKUP_170)) throw new Failure('changed');
            $vault = $this->backupVault();
            if (!hash_equals($j['vault'], hash('sha256', $vault))) throw new Failure('vault');
            // Match Engine::whileIdle without loading PHP from the interrupted installation.
            $names = ['','.vault','.dispatch','.destinations','.service','.schedule','.update-point.json','.console','.rescue'];
            foreach (['mock','live'] as $mode) {
                foreach (['yandex','google','dropbox'] as $provider) {
                    $names[] = ".cloud-$mode-$provider";
                    $names[] = ".cloud-$mode-$provider.queue";
                }
            }
            $locks = [];
            try {
                foreach ($names as $name) {
                    $path = "$vault/$name.lock";
                    clearstatcache(true, $path);
                    if (is_link($path) || (file_exists($path) && (!is_file($path) || stat($path)['nlink'] !== 1))) {
                        throw new Failure('vault');
                    }
                    $handle = fopen($path, 'c');
                    if (!$handle) throw new Failure('vault');
                    $locks[] = $handle;
                    clearstatcache(true, $path);
                    $opened = fstat($handle);
                    $current = lstat($path);
                    if (!$opened || !$current || $opened['ino'] !== $current['ino'] || $opened['dev'] !== $current['dev']
                        || $current['nlink'] !== 1 || !flock($handle, LOCK_EX | LOCK_NB)) throw new Failure('busy');
                }
                foreach (['job.json','.rescue.json','.update-point.json'] as $name) {
                    $path = "$vault/$name";
                    if (is_link($path)) throw new Failure('vault');
                    if (!file_exists($path)) continue;
                    if (!is_file($path) || filesize($path) > 1048576) throw new Failure('vault');
                    $data = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
                    if (!is_array($data) || ($name === 'job.json' && !in_array($data['state'] ?? '', ['done','failed'], true))
                        || ($data['phase'] ?? '') === 'switching'
                        || (($data['state'] ?? '') === 'queued' && ($data['created'] ?? time()) > time()-3600)
                        || (($data['state'] ?? '') === 'ready' && strtotime($data['receipt']['expires'] ?? '') > time())) {
                        throw new Failure('busy');
                    }
                }
                if (file_exists("$vault/.maintenance")) throw new Failure('busy');
                $this->backupSwitch($j['write_id'] ?? '', true);
            } finally {
                foreach ($locks as $handle) fclose($handle);
            }
        });
    }
}
