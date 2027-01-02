<?php
declare(strict_types=1);

namespace OcnUpdater;

require_once __DIR__ . '/github.php';
require_once __DIR__ . '/package.php';
require_once __DIR__ . '/tree.php';
require_once __DIR__ . '/ocmod.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/backup_install.php';

use RuntimeException as Failure;

final class Components {
    use BackupInstall;
    public const BACKUP_160 = '3a3f7f9e6981caa0398885730130666efe99bc1885ee17b17e58033d8f8591cd';
    public const BACKUP_170 = 'eb87ec3f3c5364c6e0562750d348fd38c5d325070e0436bd049349b6ac89e7f2';
    private Github $github;
    private string $p = DB_PREFIX;

    public function __construct(private object $db, private bool $ru = true) {
        $this->github = new Github();
    }

    private function query(string $sql) {
        return $this->db->query($sql);
    }

    private function quote(string $s): string {
        return "'" . $this->db->escape($s) . "'";
    }

    public function install(): void {
        $this->query("CREATE TABLE IF NOT EXISTS {$this->p}ocn_releases (
            code VARCHAR(64) PRIMARY KEY, checked DATETIME NOT NULL, report TEXT NOT NULL
        ) ENGINE=InnoDB");
        // A pending operation never overwrites the last successful restore point.
        $this->query("CREATE TABLE IF NOT EXISTS {$this->p}ocn_snapshots (
            code VARCHAR(64), slot VARCHAR(12), created DATETIME NOT NULL,
            previous VARCHAR(64), checksum CHAR(64), payload LONGTEXT NOT NULL,
            PRIMARY KEY(code,slot)
        ) ENGINE=InnoDB");
    }

    private function installed(): array {
        $all = [];
        if (defined('OCN_RE_VERSION')) {
            $all['re'] = ['version'=>OCN_RE_VERSION, 'name'=>'OpenCart Russian Edition'];
        }
        $rows = $this->query("SELECT code,name,version,extension_install_id FROM {$this->p}extension_install WHERE status=1 ORDER BY name")->rows;
        foreach ($rows as $r) {
            if ($r['code'] === Github::EDITOR || (in_array($r['code'], $this->github->sources(), true) && $r['code'] !== 're')) {
                $all[$r['code']] = $r;
            }
        }
        return $all;
    }

    private function betaChoice(string $code, array $item): array {
        $target = Github::betaTarget($code, $item['version']);
        if ($target === '') return [];
        $archive = Tree::archive($code);
        if (is_link($archive) || !is_file($archive) || filesize($archive) > 8388608) return [];
        $sha = @hash_file('sha256', $archive);
        if ($sha === false || ($code === Github::EDITOR && !hash_equals(Github::EDITOR_OLD_SHA, $sha))) return [];
        return ['target'=>$target, 'sha256'=>$sha, 'revision'=>hash('sha256', serialize([$item, $target, $sha]))];
    }

    private function state(string $code, string $current, array $r): string {
        if (!$r) return 'unchecked';
        if (isset($r['error'])) return $r['error'];
        $latest = $r['version'];
        if (in_array($code, ['re','ocn_language_russian'], true)) {
            $core = defined('VERSION') ? VERSION : (defined('OCN_RE_VERSION') ? explode('.RE', OCN_RE_VERSION)[0] : '');
            $pattern = '/^' . preg_quote($core, '/') . '\.RE([1-9][0-9]*)$/D';
            if (!preg_match($pattern, $current, $a) || !preg_match($pattern, $latest, $b)) return 'incompatible';
            $cmp = $a[1] <=> $b[1];
        } else {
            if (!preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?$/iD', $current)) return 'incompatible';
            $cmp = version_compare($current, $latest);
        }
        if ($cmp >= 0) return $cmp ? 'newer' : 'current';
        if (in_array($code, ['re','ocn_backup'], true)) return 'manual';
        if ($code === 'ocn_updater' && !Schema::selfVersion($current, $latest)) return 'manual';
        return !empty($r['sha256']) ? 'available' : 'unverified';
    }

    private function pending(): array {
        return $this->query("SELECT code FROM {$this->p}ocn_snapshots WHERE slot='pending'")->rows;
    }

    public function assertRemovable(bool $hold = false): void {
        if ($hold) {
            $lock = hash('sha256', DB_DATABASE . ':' . $this->p . 'ocn_updater');
            if ((int)$this->query("SELECT GET_LOCK('$lock',0) AS ok")->row['ok'] !== 1) throw new Failure('busy');
            register_shutdown_function(function () use ($lock) {
                try {
                    $this->query("SELECT RELEASE_LOCK('$lock')");
                } catch (\Throwable) {
                    // The server releases the lock when the connection closes.
                }
            });
        }
        if ($this->pending() || $this->query("SELECT id FROM {$this->p}ocn_updater
            WHERE id IN (1,2,3,4,5) AND phase IN ('applying','undoing','applied')")->rows) throw new Failure('conflict');
    }

    public function listing(): array {
        // RE installs packages via SQL and beta.1 predates these tables.
        if (count($this->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('{$this->p}ocn_releases','{$this->p}ocn_snapshots')")->rows) !== 2) $this->install();
        $reports = array_column($this->query("SELECT * FROM {$this->p}ocn_releases")->rows, null, 'code');
        $backups = array_column($this->query("SELECT code,created,previous,checksum,slot FROM {$this->p}ocn_snapshots WHERE slot IN ('last','pending') ORDER BY slot")->rows, null, 'code');
        $summary = $backups ? array_column($this->query("SELECT code,JSON_EXTRACT(payload,'$.summary') AS steps
            FROM {$this->p}ocn_snapshots WHERE slot IN ('last','pending') ORDER BY slot")->rows, 'steps', 'code') : [];
        $pending = $this->pending();
        $rows = [];
        foreach ($this->installed() as $code => $item) {
            $cache = $reports[$code] ?? [];
            $release = json_decode($cache['report'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
            $b = $backups[$code] ?? [];
            $recovery = ($b['slot'] ?? '') === 'pending';
            $state = $recovery ? 'recovery' : $this->state($code, $item['version'], $release);
            $choice = !$pending ? $this->betaChoice($code, $item) : [];
            if (!empty($release['beta']) && !$recovery && $state === 'available'
                && (($choice['sha256'] ?? '') !== ($release['source_sha256'] ?? null)
                    || ($choice['target'] ?? '') !== $release['version'])) $state = 'incompatible';
            $preview = ($state === 'available' && ($release['preview']['from'] ?? '') === $item['version']) ? $release['preview'] : [];
            $language = $this->ru ? 'ru' : 'en';
            $steps = json_decode($summary[$code] ?? '[]', true);
            $migration = $preview[$language] ?? [];
            foreach ($steps[$language] ?? [] as $step) {
                $migration[] = ($this->ru ? 'Откат · ' : 'Rollback · ') . $step;
            }
            $rows[] = [
                'code'=>$code, 'name'=>$item['name'] ?? $code, 'variants_choice'=>$code === Github::VARIANTS ? $choice : [], 'editor_choice'=>$code === Github::EDITOR ? $choice : [],
                'current'=>$item['version'], 'latest'=>$release['version'] ?? '',
                'url'=>$release['url'] ?? '', 'state'=>$state, 'checked'=>isset($release['version']) ? ($cache['checked'] ?? '') : '',
                'stale'=>isset($release['version']) && (isset($release['error']) || strtotime(($cache['checked'] ?? '1970-01-01') . ' UTC') < time() - 172800),
                'retry'=>($release['retry_at'] ?? 0) > time() ? gmdate('Y-m-d H:i:s', $release['retry_at']) : '',
                'backup'=>$b['created'] ?? '', 'previous'=>$b['previous'] ?? '',
                'revision'=>hash('sha256', serialize([$item, $cache, $b])),
                'migration'=>$migration, 'can_preview'=>!$pending && $state === 'available',
                'chain'=>$preview['chain'] ?? [],
                'can_update'=>!$pending && (bool)$preview,
                'can_restore'=>($recovery || (!$pending && $b)) && !in_array($code, ['re','ocn_backup'], true)
            ];
        }
        return $rows;
    }

    /** Header read path: no network, no snapshot payloads and no schema changes. */
    public function available(): int {
        $count = 0;
        // Existing OpenCart tables and the release cache can use different collations.
        $reports = $this->query("SELECT r.code,r.report,i.version FROM {$this->p}ocn_releases r
            LEFT JOIN {$this->p}extension_install i ON i.code=CAST(r.code AS BINARY) AND i.status=1")->rows;
        foreach ($reports as $r) {
            $version = $r['code'] === 're' && defined('OCN_RE_VERSION') ? OCN_RE_VERSION : $r['version'];
            $data = json_decode($r['report'], true, 8);
            if (!$version || !is_array($data) || !isset($data['version'])) continue;
            if (in_array($this->state($r['code'], $version, $data), ['available','manual'], true)) $count++;
        }
        return $count;
    }

    // Preserve the last verified version and timestamp, but invalidate its installation plan.
    private function stale(string $code, string $reason, ?string $expected = null): void {
        $row = $this->query("SELECT report FROM {$this->p}ocn_releases WHERE code='$code'")->row;
        if (!$row) return;
        $old = json_decode($row['report'], true, 8);
        if ($expected !== null && ($old['version'] ?? '') !== $expected) return;
        unset($old['preview']);
        $old['error'] = $reason;
        $old['retry_at'] = $this->github->retryAt();
        $json = $this->quote(json_encode($old, JSON_THROW_ON_ERROR));
        $this->query("UPDATE {$this->p}ocn_releases SET report=$json WHERE code='$code' AND BINARY report=" . $this->quote($row['report']));
    }

    public function refresh(string $code = '', bool $automatic = false, ?array $explicitBeta = null): void {
        $items = $this->installed();
        if ($code !== '' && !isset($items[$code])) throw new Failure('changed');
        $choice = [];
        if ($explicitBeta !== null) {
            if ($automatic || $this->pending()) throw new Failure('changed');
            $choice = $this->betaChoice($code, $items[$code]);
            if (!$choice || $choice['target'] !== ($explicitBeta['target'] ?? null)
                || !is_string($explicitBeta['revision'] ?? null)
                || !hash_equals($choice['revision'], $explicitBeta['revision'])) throw new Failure('changed');
        }
        // A failed catalogue request must not discard the last successful checks.
        try {
            if (!$explicitBeta) $this->github->catalog();
        } catch (Failure $e) {
            foreach ($code === '' ? array_keys($items) : [$code] as $key) $this->stale($key, Activity::reason($e));
            throw $e;
        }
        $activity = new Activity($this->db);
        $cache = array_column($this->query("SELECT code,report FROM {$this->p}ocn_releases")->rows, 'report', 'code');
        $firstError = '';
        foreach ($code === '' ? array_keys($items) : [$code] as $key) {
            try {
                $old = json_decode($cache[$key] ?? '[]', true, 8);
                if (!$explicitBeta && $code === '' && (($key === Github::VARIANTS && !empty($old['beta'])) || $key === Github::EDITOR)) continue;
                $r = $choice ? $this->github->explicitBeta($key, $choice['target']) + ['source_sha256'=>$choice['sha256']]
                    : $this->github->latest($key);
                if ($choice && ($this->betaChoice($key, $this->installed()[$key] ?? ['version'=>'']) !== $choice || $this->pending())) {
                    throw new Failure('changed');
                }
                if (isset($old['preview']) && ($old['sha256'] ?? '') === $r['sha256']
                    && ($old['version'] ?? '') === $r['version']
                    && ($old['source_sha256'] ?? null) === ($r['source_sha256'] ?? null)) $r['preview'] = $old['preview'];
            } catch (Failure $e) {
                if ($choice) throw $e;
                $r = ['error'=>Activity::reason($e)];
                if ($r['error'] !== 'missing') $firstError = $firstError ?: $r['error'];
            }
            if (isset($r['error'], $cache[$key])) {
                $this->stale($key, $r['error']);
            } else {
                $this->query("REPLACE INTO {$this->p}ocn_releases VALUES ('$key',UTC_TIMESTAMP()," . $this->quote(json_encode($r, JSON_THROW_ON_ERROR)) . ")");
            }
            if (!$automatic || isset($r['error'])) {
                $activity->record('refresh', $key, $items[$key]['version'], $r['version'] ?? '', $r['error'] ?? '');
            }
        }
        if ($automatic && $firstError) throw new Failure($firstError);
    }

    public function preview(string $code, string $revision): void {
        $this->change($code, $revision, false, true);
    }

    public function update(string $code, string $revision): void {
        $this->change($code, $revision, false);
    }

    public function restore(string $code, string $revision): void {
        $this->change($code, $revision, true);
    }

    private function snapshot(string $code, string $slot): array {
        $r = $this->query("SELECT * FROM {$this->p}ocn_snapshots WHERE code='$code' AND slot='$slot'")->row;
        if (!$r || hash('sha256', $r['payload']) !== $r['checksum']) throw new Failure('backup');
        $snapshot = json_decode($r['payload'], true, 16, JSON_THROW_ON_ERROR);
        if (($snapshot['code'] ?? '') !== $code) throw new Failure('backup');
        return $snapshot;
    }

    private function save(string $slot, array $j): void {
        $bytes = json_encode($j, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sha = hash('sha256', $bytes);
        $this->query("REPLACE INTO {$this->p}ocn_snapshots VALUES ('{$j['code']}','$slot',UTC_TIMESTAMP()," .
            $this->quote($j['old']['version']) . ",'$sha'," . $this->quote($bytes) . ")");
        $this->snapshot($j['code'], $slot);
    }

    private function maintenance(?string $set = null): string {
        $where = "store_id=0 AND code='config' AND `key`='config_maintenance'";
        $r = $this->query("SELECT value FROM {$this->p}setting WHERE $where FOR UPDATE")->rows;
        if (count($r) !== 1 || !in_array($r[0]['value'], ['0','1'], true)) throw new Failure('conflict');
        if ($set !== null) $this->query("UPDATE {$this->p}setting SET value=" . $this->quote($set) . " WHERE $where");
        return $r[0]['value'];
    }

    private function registry(string $code): array {
        $rows = $this->query("SELECT extension_install_id,name,description,version,author,link FROM {$this->p}extension_install
            WHERE code='$code' AND status=1 FOR UPDATE")->rows;
        if (count($rows) !== 1) throw new Failure('changed');
        return $rows[0];
    }

    private function prepare(string $code, bool $undo, string $temp, string $revision, array &$next): array {
        $archive = Tree::archive($code);
        if (!is_file($archive) || filesize($archive) > 8388608) throw new Failure('conflict');
        $current = $this->registry($code);
        $bytes = file_get_contents($archive);
        if ($undo) {
            $j = $this->snapshot($code, 'last');
            unset($j['maintenance']);
            if ($j['new'] != $current || hash('sha256', $bytes) !== $j['sha']) throw new Failure('changed');
        } else {
            $cache = $this->query("SELECT * FROM {$this->p}ocn_releases WHERE code='$code'")->row;
            $item = $this->installed()[$code];
            $backup = $this->query("SELECT code,created,previous,checksum,slot FROM {$this->p}ocn_snapshots WHERE code='$code' AND slot='last'")->row;
            if (!hash_equals($revision, hash('sha256', serialize([$item, $cache, $backup])))) throw new Failure('changed');
            $r = json_decode($cache['report'], true, 8, JSON_THROW_ON_ERROR);
            if ($this->state($code, $current['version'], $r) !== 'available') throw new Failure('changed');
            if (!empty($r['beta']) && (Github::betaTarget($code, $current['version']) !== $r['version']
                || ($r['source_sha256'] ?? null) !== hash('sha256', $bytes))) throw new Failure('changed');
            $this->github->download($code, $r, $temp);
            $pkg = new Package($temp, $code, $r['version']);
            if ($code === Github::EDITOR && ($pkg->meta['ocn_schema'] ?? null)
                !== ['format'=>1,'from'=>[Github::EDITOR_FROM],'tables'=>[]]) throw new Failure('schema');
            $from = $pkg->meta['ocn_schema']['from'] ?? null;
            if (!empty($r['beta']) && (!is_array($from) || !in_array($current['version'], $from, true)
                || ($pkg->meta['ocn_schema']['tables'] ?? null) !== [])) throw new Failure('schema');
            if ($code !== 'ocn_updater' && is_array($from) && !in_array($current['version'], $from, true)) {
                // Resolve only after verifying the final ZIP. Each earlier ZIP must independently
                // authorize its predecessor. Keep all downloads outside the write transaction.
                $path = $this->github->path($code, $current['version'], $r);
                if (count($path) < 2) throw new Failure('incompatible');
                $next = $this->stages($code, $current, $bytes, $temp, $path);
                $first = array_shift($next);
                $first['report'] = $cache['report'];
                return $first;
            }
            $new = array_replace($current, array_intersect_key($pkg->meta, array_flip(['name','description','version','author','link'])));
            $j = ['code'=>$code,'old'=>$current,'new'=>$new,'sha'=>$r['sha256'],'before'=>base64_encode($bytes)];
            if ($code === 'ocn_updater') {
                $j['old_sha'] = hash('sha256', $bytes);
                $j['write_id'] = bin2hex(random_bytes(16));
            }
            $j['report'] = $cache['report'];
            $bytes = file_get_contents($temp);
        }
        $j['after'] = base64_encode($bytes);
        $j['undo'] = $undo;
        return $j;
    }

    /** Resolve a bounded chain. Never execute package PHP or trust the index to describe actual DDL. */
    private function stages(string $code, array $current, string $bytes, string $temp, array $path): array {
        $final = file_get_contents($temp);
        $before = base64_encode($bytes);
        $size = strlen($bytes);
        $stages = [];
        $steps = [];
        foreach ($path as $i=>$release) {
            $last = $i === count($path) - 1;
            if ($last) {
                if (file_put_contents($temp, $final) !== strlen($final)) throw new Failure('backup');
            } else {
                if (file_put_contents($temp, '') !== 0) throw new Failure('backup');
                $this->github->download($code, $release, $temp, true);
            }
            $pkg = new Package($temp, $code, $release['version']);
            $bytes = file_get_contents($temp);
            $size += strlen($bytes);
            if ($size > 16 * 1024 * 1024 || !hash_equals($release['sha256'], hash('sha256',$bytes))) throw new Failure('unverified');
            $new = array_replace($current, array_intersect_key($pkg->meta, array_flip(['name','description','version','author','link'])));
            $steps[] = ['from'=>$current['version'], 'meta'=>$pkg->meta];
            $after = base64_encode($bytes);
            $stages[] = ['code'=>$code,'old'=>$current,'new'=>$new,'before'=>$before,'after'=>$after,
                'sha'=>$release['sha256'],'undo'=>false];
            $before = $after;
            $current = $new;
            unset($pkg);
        }
        $plans = (new Schema($this->db))->planChain($code, $steps);
        foreach ($plans as $i=>$plan) $stages[$i]['schema'] = $plan;
        return $stages;
    }

    private function unpack(array $j, string $temp): array {
        $pairs = [];
        foreach (['before'=>'old','after'=>'new'] as $k=>$key) {
            $data = base64_decode($j[$k], true);
            if ($j['code'] === 'ocn_updater' &&
                (!$data || !hash_equals($j[$k === 'before' ? 'old_sha' : 'sha'] ?? '', hash('sha256', $data)))) {
                throw new Failure('backup');
            }
            if (!$data || file_put_contents($temp, $data) !== strlen($data)) throw new Failure('backup');
            $pairs[] = new Package($temp, $j['code'], $j[$key]['version']);
        }
        return $pairs;
    }

    private function paths(string $code, Package $pkg): array {
        $paths = [$code=>true];
        foreach ($pkg->files as $name=>$_) {
            $path = "$code/$name";
            if (strlen($path) > 255) throw new Failure('incompatible');
            while (!isset($paths[$path])) {
                $paths[$path] = true;
                $path = dirname($path);
            }
        }
        return $paths;
    }

    private function sync(array &$j, Package $old, Package $new, bool $write): void {
        $code = $j['code'];
        $back = $j['undo'];
        $id = (int)$j['old']['extension_install_id'];
        if ($this->registry($code) != $j[$back ? 'new' : 'old']) throw new Failure('changed');
        [$src, $dst] = $back ? [$new,$old] : [$old,$new];
        $from = $this->paths($code, $src);
        $to = $this->paths($code, $dst);
        $rows = $this->query("SELECT extension_path_id,path FROM {$this->p}extension_path WHERE extension_install_id=$id FOR UPDATE")->rows;
        $paths = array_column($rows, 'extension_path_id', 'path');
        if (count($rows) !== count($from) || array_diff_key($from, $paths)) throw new Failure('conflict');
        if (!$back && !$write) $j['removed'] = array_diff_key($paths, $to);
        foreach ($this->query("SELECT type,code FROM {$this->p}extension WHERE extension='$code'")->rows as $ext) {
            $editor = "admin/controller/{$ext['type']}/{$ext['code']}.php";
            if (isset($src->files[$editor]) && !isset($dst->files[$editor])) throw new Failure('incompatible');
        }
        $mods = $this->query("SELECT modification_id,code,version,xml,status FROM {$this->p}modification WHERE extension_install_id=$id FOR UPDATE")->rows;
        if (count($mods) !== (int)($src->xml !== '') || (bool)$src->xml !== (bool)$dst->xml) throw new Failure('conflict');
        if ($mods) {
            $mod = $mods[0];
            if ($mod['xml'] !== $src->xml || $mod['version'] !== $src->meta['version']) throw new Failure('conflict');
            Ocmod::verify($this->db, $j, $mod, $old, $new);
            if ($write) $this->query("UPDATE {$this->p}modification SET xml=" . $this->quote($dst->xml) .
                ",version=" . $this->quote($dst->meta['version']) . " WHERE extension_install_id=$id");
        }
        if ($code === Github::EDITOR) {
            if ($old->meta['version'] !== Github::EDITOR_FROM || $new->meta['version'] !== Github::EDITOR_TARGET
                || !hash_equals(Github::EDITOR_OLD_SHA, hash('sha256', base64_decode($j['before'], true)))
                || !hash_equals(Github::EDITOR_NEW_SHA, $j['sha']) || ($j['schema'] ?? []) !== []) throw new Failure('schema');
            require_once __DIR__ . '/editor_schema.php';
            EditorSchema::verify($this->db, $this->p);
        }
        if ($code === Github::VARIANTS && Github::variantsTarget($old->meta['version']) === $new->meta['version']) {
            $this->checkVariantsJournal();
            if ($back && $dst->meta['version'] === '1.0.0-beta.6') {
                if (!$this->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
                    AND table_name='{$this->p}event' AND ENGINE='InnoDB'")->row) throw new Failure('schema');
                if ($write) $this->query("DELETE FROM {$this->p}event WHERE BINARY code='ocn_product_variants_exact_search'
                    AND BINARY `trigger`='catalog/ocn_search/exact_variant'
                    AND BINARY action='extension/ocn_product_variants/module/ocn_product_variants.exactSearch'");
            }
        }
        // Admin registers this event on the first settings visit after a file-only update.
        $sidebar = 'admin/controller/event/sidebar.php';
        if ($back && $code === 'ocn_admin' && isset($src->files[$sidebar]) && !isset($dst->files[$sidebar])) {
            if (!$this->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name='{$this->p}event' AND ENGINE='InnoDB'")->rows) throw new Failure('incompatible');
            if ($write) $this->query("DELETE FROM {$this->p}event WHERE BINARY code='ocn_admin_sidebar'
                AND BINARY `trigger`='admin/view/common/column_left/before' AND BINARY action='extension/ocn_admin/event/sidebar'");
        }
        if (!$write) return;
        // An older center cannot handle the recovery guard registered on first entry.
        if ($back && $code === 'ocn_updater'
            && !str_contains($dst->files['admin/controller/other/updater.php'] ?? '', 'function guardRemoval(')
            && $this->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name='{$this->p}event' AND ENGINE='InnoDB'")->row) {
            $this->query("DELETE FROM {$this->p}event WHERE BINARY code='ocn_updater_guard'
                AND BINARY action='extension/ocn_updater/other/updater.guardRemoval'");
        }
        $remove = array_diff_key($paths, $to);
        if ($remove) $this->query("DELETE FROM {$this->p}extension_path WHERE extension_install_id=$id AND extension_path_id IN (" .
            implode(',', array_map('intval', $remove)) . ")");
        $values = [];
        foreach (array_diff_key($to, $from) as $path=>$_) {
            $key = $back ? (int)$j['removed'][$path] : 'NULL';
            $values[] = "($key,$id," . $this->quote($path) . ")";
        }
        if ($values) $this->query("INSERT INTO {$this->p}extension_path (extension_path_id,extension_install_id,path) VALUES " . implode(',', $values));
        $set = [];
        foreach (['name','description','version','author','link'] as $field) {
            $v = $j[$back ? 'old' : 'new'][$field];
            $set[] = "$field=" . ($v === null ? 'NULL' : $this->quote($v));
        }
        $this->query("UPDATE {$this->p}extension_install SET " . implode(',', $set) . " WHERE extension_install_id=$id");
        if ($this->registry($code) != $j[$back ? 'old' : 'new']) throw new Failure('failed');
    }

    private function checkVariantsJournal(): void {
        $table = $this->p . 'ocn_product_variants_journal';
        if (!$this->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name='$table' AND ENGINE='InnoDB'")->row) throw new Failure('schema');
        $columns = array_column($this->query("SELECT COLUMN_NAME AS column_name_value, DATA_TYPE AS column_kind, COLUMN_TYPE AS column_definition,
            CHARACTER_MAXIMUM_LENGTH AS column_capacity, EXTRA AS column_extra FROM information_schema.columns
            WHERE table_schema=DATABASE() AND table_name='$table'")->rows, null, 'column_name_value');
        if (count($columns) !== 3 || ($columns['id']['column_kind'] ?? '') !== 'int'
            || !str_contains(($columns['id']['column_definition'] ?? ''), 'unsigned') || ($columns['id']['column_extra'] ?? '') !== 'auto_increment'
            || ($columns['token']['column_kind'] ?? '') !== 'varchar' || (int)($columns['token']['column_capacity'] ?? 0) !== 191
            || ($columns['payload']['column_kind'] ?? '') !== 'text') throw new Failure('schema');
        $indexes = $this->query("SELECT INDEX_NAME AS index_name_value,COLUMN_NAME AS indexed_column FROM information_schema.statistics
            WHERE table_schema=DATABASE() AND table_name='$table' ORDER BY index_name,seq_in_index")->rows;
        if (count($indexes) !== 2 || array_column($indexes,'indexed_column','index_name_value')
            != ['lookup_token'=>'token','PRIMARY'=>'id']) throw new Failure('schema');
        $row = $this->query("SELECT token,payload FROM `$table` WHERE id=1 FOR UPDATE")->row;
        $root = json_decode($row['payload'] ?? '', true, 12);
        if (($row['token'] ?? '') !== 'root' || !is_array($root)
            || !preg_match('/^c-[0-9a-f]{32}$/D', (string)($root['catalog_key'] ?? ''))
            || !is_array($root['keys'] ?? null) || !is_array($root['versions'] ?? null)
            || !is_int($root['epoch'] ?? null) || $root['epoch'] < 0) throw new Failure('schema');
    }

    private function guardStock(array $j, bool $cancel = false): void {
        if ($j['code'] !== 'ocn_quick_order' || (!$j['undo'] && !$cancel)
            || version_compare($j['old']['version'], '1.23.1', '>=')) return;

        // One package serves every store. Even expired holds require stock reconciliation.
        $table = $this->p . 'ocn_quick_order_hold';
        if ($this->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->row
            && $this->query("SELECT 1 FROM `$table` LIMIT 1 FOR UPDATE")->row) {
            throw new Failure('stock');
        }
    }

    private function finish(array $j, Package $old, Package $new, bool $cancel, bool $resume = false): void {
        $code = $j['code'];
        (new Schema($this->db))->apply($j['schema'] ?? [], $j['undo'] || $cancel, $resume || $cancel);
        $this->query('START TRANSACTION');
        try {
            $this->guardStock($j, $cancel);
            // A shutdown callback on the same DB connection can implicitly commit
            // registry writes (e.g. OPTIMIZE TABLE) before the pending slot is retired.
            // Verify the complete opposite tree of DB paths and XML in that case.
            if (($cancel || $resume) && $this->registry($code) == $j[$j['undo'] ? 'old' : 'new']) {
                $committed = $j;
                $committed['undo'] = !$j['undo'];
                // Abort a committed update, or finish an already committed rollback.
                $this->sync($committed, $old, $new, $cancel);
            } else {
                $this->sync($j, $old, $new, !$cancel);
            }
            Tree::apply($j, $old, $new, $cancel || $j['undo']);
            Ocmod::apply($j, $old, $new, $cancel || $j['undo']);
            $this->maintenance($j['maintenance']);
            $this->query("DELETE FROM {$this->p}ocn_snapshots WHERE code='$code' AND slot='pending'");
            if (!$cancel) {
                if ($j['undo']) {
                    $this->query("DELETE FROM {$this->p}ocn_snapshots WHERE code='$code' AND slot='last'");
                    if (!empty($j['prior'])) {
                        $slot = 'hop' . (int)$j['prior'];
                        $previous = $this->snapshot($code, $slot);
                        if ($previous['new'] != $j['old'] || !hash_equals($previous['sha'], hash('sha256', base64_decode($j['before'], true)))) {
                            throw new Failure('backup');
                        }
                        $this->query("UPDATE {$this->p}ocn_snapshots SET slot='last' WHERE code='$code' AND slot='$slot'");
                    }
                } else {
                    unset($j['after']);
                    if (!empty($j['prior'])) {
                        $slot = 'hop' . (int)$j['prior'];
                        $this->query("UPDATE {$this->p}ocn_snapshots SET slot='$slot' WHERE code='$code' AND slot='last'");
                        $this->snapshot($code, $slot);
                    } else {
                        $this->query("DELETE FROM {$this->p}ocn_snapshots WHERE code='$code' AND slot LIKE 'hop%'");
                    }
                    $this->save('last', $j);
                }
            }
            $this->query('COMMIT');
        } catch (\Throwable $e) {
            $this->query('ROLLBACK');
            throw $e;
        }
    }

    private function change(string $code, string $revision, bool $undo, bool $preview = false): void {
        $row = array_column($this->listing(), null, 'code')[$code] ?? throw new Failure('changed');
        try {
            (new Activity($this->db))->track($preview ? 'preview' : ($undo ? 'restore' : 'update'),
                $code, $row['current'], $undo ? $row['previous'] : $row['latest'],
                fn() => $this->executeChange($code, $revision, $undo, $preview));
        } catch (Failure $e) {
            if (!$undo && in_array($e->getMessage(), ['rate_limit','forbidden','network','unverified','missing'], true)) {
                $this->stale($code, $e->getMessage(), $row['latest']);
            }
            throw $e;
        }
    }

    private function executeChange(string $code, string $revision, bool $undo, bool $preview): void {
        $lock = hash('sha256', DB_DATABASE . ':' . $this->p . 'ocn_updater');
        if ((int)$this->query("SELECT GET_LOCK('$lock',0) AS ok")->row['ok'] !== 1) throw new Failure('busy');
        $temp = false;
        try {
            $row = array_column($this->listing(), null, 'code')[$code] ?? [];
            $action = $preview ? 'can_preview' : ($undo ? 'can_restore' : 'can_update');
            if (empty($row[$action]) || !hash_equals($row['revision'], $revision)) throw new Failure('changed');
            $bridges = array_column($this->query("SELECT id,phase FROM {$this->p}ocn_updater WHERE id IN (1,2,3,4,5)
                AND phase IN ('applying','undoing','applied')")->rows, 'phase', 'id');
            if (array_intersect($bridges, ['applying','undoing'])) throw new Failure('busy');
            // The first bridge owns Admin files. The second only records its version.
            // Preserve a single reversible step back to the recorded 1.1.0.
            if (($bridges[1] ?? $bridges[2] ?? false) && $code === 'ocn_admin' && !isset($bridges[2])) throw new Failure('conflict');
            $temp = tempnam(sys_get_temp_dir(), 'ocn');
            if (!$temp) throw new Failure('backup');
            $pending = $row['state'] === 'recovery';
            $next = [];
            $j = $pending ? $this->snapshot($code, 'pending') : $this->prepare($code, $undo, $temp, $revision, $next);
            [$old,$new] = $this->unpack($j, $temp);
            if (($bridges[1] ?? $bridges[2] ?? false) && $code === 'ocn_admin' && (
                !defined('OCN_RE_VERSION') || !in_array(OCN_RE_VERSION, ['4.1.0.4.RE3', '4.1.0.4.RE4', '4.1.0.4.RE5', '4.1.0.4.RE6'], true) ||
                $old->meta['version'] !== '1.1.0' || $new->meta['version'] !== '1.2.0' || $next
            )) throw new Failure('conflict');
            if ($code === 'ocn_updater') {
                Package::selfTransition($old, $new, isset($bridges[1]), isset($bridges[2]), isset($bridges[3]), isset($bridges[4]), isset($bridges[5]));
                if (($j['schema'] ?? []) !== [] || !preg_match('/^[a-f0-9]{32}$/D', $j['write_id'] ?? '')) throw new Failure('backup');
            }
            if (!$pending) {
                if (ini_get('opcache.enable') && !ini_get('opcache.validate_timestamps') && !function_exists('opcache_invalidate')) throw new Failure('incompatible');
                $tables = $this->query("SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND
                    table_name IN ('{$this->p}setting','{$this->p}extension_install','{$this->p}extension_path','{$this->p}modification','{$this->p}ocn_snapshots')
                    AND ENGINE='InnoDB'")->rows;
                if (count($tables) !== 5) throw new Failure('incompatible');
                Tree::verify($code, $undo ? $new : $old);
                $schema = new Schema($this->db);
                if (!$undo) {
                    $j['schema'] ??= $schema->plan($code, $j['old']['version'], $new->meta);
                    $this->sync($j, $old, $new, false);
                    $scope = [$j['schema'], $j['old'], hash('sha256', $j['before']), $j['sha'], $j['ocmod'] ?? null];
                    foreach ($next as $step) $scope[] = [$step['new']['version'], $step['sha'], $step['schema']];
                    $hash = hash('sha256', serialize($scope));
                    $report = json_decode($j['report'], true, 8, JSON_THROW_ON_ERROR);
                    if ($preview) {
                        $report['preview'] = ['hash'=>$hash,'from'=>$j['old']['version'],
                            'ru'=>Schema::describe($j['schema'], true, false), 'en'=>Schema::describe($j['schema'], false, false)];
                        if ($next) {
                            $report['preview']['chain'] = [];
                            $report['preview']['ru'] = $report['preview']['en'] = [];
                            foreach ([$j,...$next] as $step) {
                                $v = $step['new']['version'];
                                $report['preview']['chain'][] = $v;
                                foreach (['ru','en'] as $lang) {
                                    foreach (Schema::describe($step['schema'], $lang === 'ru', false) as $line) {
                                        $report['preview'][$lang][] = $v . ' · ' . $line;
                                    }
                                }
                            }
                        }
                        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                        if (strlen($json) > 65000) throw new Failure('schema');
                        $this->query("UPDATE {$this->p}ocn_releases SET report=" . $this->quote($json) .
                            " WHERE code='$code' AND BINARY report=" . $this->quote($j['report']));
                        if ($this->query("SELECT report FROM {$this->p}ocn_releases WHERE code='$code'")->row['report'] !== $json) throw new Failure('changed');
                        return;
                    }
                    if (($report['preview']['hash'] ?? '') !== $hash) throw new Failure('changed');
                    unset($j['report']);
                    $j['summary'] = ['ru'=>Schema::describe($j['schema'], true, true), 'en'=>Schema::describe($j['schema'], false, true)];
                    $j['target'] = $report['version'];
                }
            }
            if ($next) {
                // Record the first hop separately from the aggregate result, even when a later step stops.
                (new Activity($this->db))->track('update', $code, $j['old']['version'], $j['new']['version'],
                    fn() => $this->commitStep($j, $old, $new, false));
            } else {
                $this->commitStep($j, $old, $new, $pending);
            }
            unset($old,$new);
            foreach ($next as $step) {
                $step['target'] = $j['target'];
                $step['summary'] = ['ru'=>Schema::describe($step['schema'], true, true), 'en'=>Schema::describe($step['schema'], false, true)];
                (new Activity($this->db))->track('update', $code, $step['old']['version'], $step['new']['version'],
                    function () use ($step, $temp, $code) {
                        [$src,$dst] = $this->unpack($step, $temp);
                        Tree::verify($code, $src);
                        $this->commitStep($step, $src, $dst, false);
                    });
            }
        } finally {
            if ($temp && is_file($temp)) unlink($temp);
            $this->query("SELECT RELEASE_LOCK('$lock')");
        }
    }

    private function commitStep(array $j, Package $old, Package $new, bool $pending): void {
        $undo = $j['undo'];
        if (!$pending) {
            (new Schema($this->db))->verify($j['schema'] ?? [], $undo);
            $this->query('START TRANSACTION');
            try {
                $this->guardStock($j);
                $this->sync($j, $old, $new, false);
                if (!$undo && $this->query("SELECT 1 FROM {$this->p}ocn_snapshots WHERE code='{$j['code']}' AND slot='last' FOR UPDATE")->row) {
                    $prior = $this->snapshot($j['code'], 'last');
                    if (($prior['target'] ?? '') === $j['target'] && $prior['new'] == $j['old']
                        && hash_equals($prior['sha'], hash('sha256', base64_decode($j['before'], true)))) {
                        $j['prior'] = 1 + ($prior['prior'] ?? 0);
                    }
                }
                $j['maintenance'] = $this->maintenance('1');
                $this->save('pending', $j);
                $this->query('COMMIT');
            } catch (\Throwable $e) {
                $this->query('ROLLBACK');
                throw $e;
            }
        }
        try {
            $this->finish($j, $old, $new, $pending && !$j['undo'], $pending);
        } catch (\Throwable $e) {
            if (!$this->pending()) throw $e;
            if ($undo || $pending) throw new Failure('recovery');
            try {
                $this->finish($j, $old, $new, true);
            } catch (\Throwable) {
                throw new Failure('recovery');
            }
            throw $e;
        }
    }
}
