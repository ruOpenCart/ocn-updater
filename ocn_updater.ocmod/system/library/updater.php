<?php
declare(strict_types=1);

namespace OcnUpdater;

/** Offline, one-step release migration. Only the package owns the patch and destination list. */
final class Updater {
    private const FROM = '4.1.0.4.RE1';
    private const TO = '4.1.0.4.RE2';
    public const ADMIN_TARGET = '1.1.0';
    private const ARCHIVE = 'system/storage/marketplace/ocn_admin.ocmod.zip';
    // Files outside admin/, image/ and extension/ are allowed one by one.
    private const CORE = [
        'catalog/controller/api/cart.php', 'catalog/controller/api/order.php', 'catalog/controller/checkout/cart.php',
        'catalog/controller/checkout/shipping_method.php',
        'catalog/controller/checkout/confirm.php', 'catalog/controller/common/cart.php', 'catalog/controller/cron/subscription.php',
        'catalog/controller/mail/order.php', 'catalog/controller/startup/session.php', 'catalog/model/catalog/product.php',
        'catalog/model/checkout/cart.php', 'catalog/model/checkout/order.php', 'cron.php'
    ];
    private const RETENTION_JS = 'admin/view/javascript/ocn/retention.js';
    private const RETENTION_EVENTS = [
        ['re_retention_ui', 'Show OCN data retention options', 'admin/view/marketplace/extension/after', 'ocn/retention.ui', 100],
        ['re_retention_before', 'Check OCN data retention before uninstall', 'admin/controller/extension/*/before', 'ocn/retention.before', 1],
        ['re_retention_after', 'Finish OCN data retention after uninstall', 'admin/controller/extension/*/after', 'ocn/retention.after', 100],
    ];
    private const ICON = 'catalog/ocn-re.png';
    private array $patch;
    private string $table;
    private string $lock;

    public function __construct(private object $db, private bool $ru = true) {
        $this->patch = require __DIR__ . '/patch.php';
        $this->table = DB_PREFIX . 'ocn_updater';
        $this->lock = hash('sha256', DB_DATABASE . ':' . $this->table);
    }

    private function sql(string $sql) {
        return $this->db->query($sql);
    }

    private function quote(string $value): string {
        return "'" . $this->db->escape($value) . "'";
    }

    private function t(string $ru, string $en): string {
        return $this->ru ? $ru : $en;
    }

    public function install(): void {
        $this->sql("CREATE TABLE IF NOT EXISTS `$this->table` (
            id TINYINT UNSIGNED PRIMARY KEY, phase VARCHAR(20) NOT NULL,
            created DATETIME NOT NULL, snapshot MEDIUMTEXT NOT NULL, checksum CHAR(64) NOT NULL
        ) ENGINE=InnoDB");
    }

    private function journal(): array {
        $row = $this->sql("SELECT * FROM `$this->table` WHERE id=1")->row;
        if (!$row) return [];
        if (!hash_equals($row['checksum'], hash('sha256', $row['snapshot']))) throw new \RuntimeException('Backup damaged');
        $backup = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
        if ($backup['patch'] !== $this->patchId()) {
            if ($row['phase'] === 'rolled_back') return [];
            throw new \RuntimeException('Restore with the original updater');
        }
        return ['phase' => $row['phase'], 'created' => $row['created']] + $backup;
    }

    private function patchId(): string {
        return hash('sha256', serialize(array_map(static fn($item) => [$item['from'], $item['to']], $this->patch)));
    }

    private function destination(string $name): string {
        if (!isset($this->patch[$name])) throw new \RuntimeException('Unknown file');
        [$root, $tail] = match (true) {
            str_starts_with($name, 'admin/') => [DIR_APPLICATION, substr($name, 6)],
            str_starts_with($name, 'image/') => [DIR_IMAGE, substr($name, 6)],
            str_starts_with($name, 'extension/') => [DIR_EXTENSION, substr($name, 10)],
            $name === self::ARCHIVE => [DIR_STORAGE, 'marketplace/ocn_admin.ocmod.zip'],
            $name === 'system/library/retention_history.php' => [DIR_SYSTEM, 'library/retention_history.php'],
            $name === 'system/library/retention_comparison.php' => [DIR_SYSTEM, 'library/retention_comparison.php'],
            $name === 'system/library/re_scheduler.php' => [DIR_SYSTEM, 'library/re_scheduler.php'],
            $name === 'system/library/re_index.php' => [DIR_SYSTEM, 'library/re_index.php'],
            $name === 'system/library/session/re_db.php' => [DIR_SYSTEM, 'library/session/re_db.php'],
            in_array($name, self::CORE, true) => [DIR_OPENCART, $name],
            $name === 'system/library/cart/cart.php' => [DIR_SYSTEM, 'library/cart/cart.php'],
            $name === 'system/ocn-integrity.json' => [DIR_SYSTEM, 'ocn-integrity.json'],
            $name === 'system/startup.php' => [DIR_SYSTEM, 'startup.php'],
            default => throw new \RuntimeException('Unknown destination')
        };
        $base = realpath($root);
        if (!$base) throw new \RuntimeException('Missing destination');
        $path = $base;
        foreach (explode('/', $tail) as $part) {
            $path .= DIRECTORY_SEPARATOR . $part;
            if ($part === '..' || $part === '' || is_link($path)) throw new \RuntimeException('Unsafe destination');
        }
        $parent = dirname($path);
        // RE1 does not ship this subdirectory. Preflight must not create it.
        if ($name === self::RETENTION_JS && !file_exists($parent)) $parent = dirname($parent);
        if (!is_dir($parent) || !is_writable($parent) || (file_exists($path) && (!is_file($path) || !is_readable($path)))) {
            throw new \RuntimeException('Cannot replace file');
        }
        return $path;
    }

    private function digest(string $path): ?string {
        clearstatcache(true, $path);
        if (!file_exists($path)) return null;
        $hash = hash_file('sha256', $path);
        if (!$hash) throw new \RuntimeException('Unreadable file');
        return $hash;
    }

    // Only newly introduced Admin files need registration. Keep existing ownership intact.
    private function newAdminPaths(): array {
        $paths = [];
        foreach ($this->patch as $name => $item) {
            if ($item['from'] === null && str_starts_with($name, 'extension/ocn_admin/')) {
                $paths[] = $this->quote(substr($name, strlen('extension/')));
            }
        }
        return $paths;
    }

    // Only these records belong to the migration. Orders, unrelated settings and permissions are never restored.
    private function records(bool $lock = false): array {
        $p = DB_PREFIX;
        $suffix = $lock ? ' FOR UPDATE' : '';
        $codes = implode(',', array_map([$this, 'quote'], array_column(self::RETENTION_EVENTS, 0)));
        $actions = implode(',', array_map([$this, 'quote'], array_column(self::RETENTION_EVENTS, 3)));
        $out = [];
        foreach ([
            'admin' => "SELECT extension_install_id,version,status FROM {$p}extension_install WHERE code='ocn_admin'",
            'active' => "SELECT extension_id FROM {$p}extension WHERE extension='ocn_admin' AND type='other' AND code='admin'",
            'paths' => "SELECT extension_path_id,extension_install_id,path FROM {$p}extension_path WHERE path IN (" . implode(',', $this->newAdminPaths()) . ") ORDER BY extension_path_id",
            'events' => "SELECT event_id,code,description,`trigger`,action,status,sort_order FROM {$p}event
                WHERE code IN ('re_footer_version','ocn_admin_sidebar','re_no_promotion','re_no_featured',$codes)
                OR action IN ('ocn/fixes.footer','extension/ocn_admin/event/sidebar','ocn/fixes.promotion','ocn/fixes.featured',$actions) ORDER BY event_id",
            'icon' => "SELECT setting_id,value FROM {$p}setting WHERE store_id=0 AND `key`='config_icon'",
        ] as $key => $query) {
            $out[$key] = $this->sql($query . $suffix)->rows;
        }
        return $out;
    }

    private function matches(array $now, array $expected): bool {
        // A custom shop icon is not part of a migration.
        if (($expected['icon'][0]['value'] ?? '') !== 'catalog/opencart.ico' && ($expected['icon'][0]['value'] ?? '') !== self::ICON) {
            unset($now['icon'], $expected['icon']);
        }
        return $now === $expected;
    }

    private function files(array $db): array {
        return array_values(array_filter(array_keys($this->patch), static fn($name) =>
            !str_starts_with($name, 'extension/') || !empty($db['admin'][0]['status'])));
    }

    // OpenCart 4.1 loads a modified copy instead of the original file and keeps it after the original is replaced.
    private function overrides(array $files): array {
        clearstatcache();
        return array_values(array_filter($files, static fn($name) => is_file(DIR_EXTENSION . 'ocmod/' . $name)));
    }

    private function categoryIndex(): \Opencart\System\Library\ReIndex {
        // On RE1 the matching core library has not been deployed yet.
        if (!class_exists(\Opencart\System\Library\ReIndex::class, false)) {
            require_once __DIR__ . '/re_index.php';
        }
        return new \Opencart\System\Library\ReIndex($this->db, DB_PREFIX);
    }

    private function performanceSettings(bool $lock = false): array {
        return $this->sql("SELECT setting_id FROM " . DB_PREFIX . "setting WHERE store_id=0
            AND `key` IN ('re_skip_empty_sessions','re_catalog_fast')" . ($lock ? ' FOR UPDATE' : ''))->rows;
    }

    public function inspect(): array {
        $p = DB_PREFIX;
        $checks = [];
        $check = static function(string $label, bool $ok, string $detail) use (&$checks): void {
            $checks[] = compact('label', 'ok', 'detail');
        };
        $j = $this->journal();
        $phase = $j['phase'] ?? '';
        $undo = $phase === 'applied';
        $recovery = in_array($phase, ['applying','undoing'], true);
        $edition = defined('OCN_RE_VERSION') ? OCN_RE_VERSION : '';
        $current = $edition ?: VERSION;
        $target = self::TO;
        $atTarget = !$undo && !$recovery && $edition === self::TO;
        $components = $this->sql("SELECT code,version FROM {$p}extension_install WHERE LEFT(code,4)='ocn_' ORDER BY code")->rows;
        $db = $this->records();
        $files = $this->files($j['before'] ?? $db);
        $check('OpenCart', VERSION === '4.1.0.4' && ($recovery ? in_array($edition,[self::FROM,self::TO],true) : $edition === ($undo || $atTarget ? self::TO : self::FROM)), $current);
        $check('PHP', PHP_VERSION_ID >= 80100 && (!ini_get('opcache.enable') || ini_get('opcache.validate_timestamps') || function_exists('opcache_invalidate')), PHP_VERSION);
        $names = array_map(fn($name) => $this->quote($p . $name), ['event','extension','extension_path','extension_install','setting','ocn_updater']);
        $count = $this->sql("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (" . implode(',', $names) . ")")->row['n'];
        $packet = (int)$this->sql('SELECT @@max_allowed_packet AS n')->row['n'];
        $check('InnoDB', (int)$count === count($names) && $packet >= 1048576, $count . '/6 · max_allowed_packet ' . round($packet / 1048576, 1) . ' MiB');
        $expected = $undo || $phase === 'undoing' ? ($j['after'] ?? []) : ($j['before'] ?? []);
        if ($undo || $recovery) {
            $safe = $this->matches($db, $expected);
        } else {
            $safe = count($db['admin']) === 1 && $db['admin'][0]['version'] === ($atTarget ? self::ADMIN_TARGET : '1.0.0')
                && (!$db['active'] || $db['admin'][0]['status']) && ($atTarget || (!$db['events'] && !$db['paths']));
        }
        if (!$undo && !$recovery && !$atTarget) {
            $index = $this->categoryIndex()->state();
            $check('category_path(path_id)', $index !== 'conflict', match ($index) {
                'missing' => $this->t('Будет создан индекс. Требуется право ALTER.', 'Will add an index. ALTER privilege required.'),
                'conflict' => $this->t('Имя индекса занято.', 'Index name conflict.'),
                default => $this->t('Существующий индекс сохранится.', 'Existing index will be preserved.'),
            });
            $clear = !$this->performanceSettings();
            $check($this->t('Настройки оптимизации', 'Performance settings'), $clear,
                $clear ? 'OK' : $this->t('Ключи настроек уже используются.', 'Setting keys are already in use.'));
        }
        $check($this->t('Регистрация и события','Registration and events'), $safe, $safe ? 'OCN Admin ' . $db['admin'][0]['version'] : $this->t('Конфликт версии, регистрации или событий','Version, registration or event conflict'));
        $maintenance = $this->sql("SELECT value FROM {$p}setting WHERE store_id=0 AND code='config' AND `key`='config_maintenance'")->rows;
        $check($this->t('Режим обслуживания','Maintenance mode'), count($maintenance) === 1 && in_array($maintenance[0]['value'],['0','1'],true),
            $this->t('Включается на время записи. После операции восстановится прежний режим.', 'Enabled during writes. The previous mode is restored afterwards.'));
        $bad = [];
        $needed = [];
        foreach ($files as $name) {
            $item = $this->patch[$name];
            try {
                $path = $this->destination($name);
                $hash = $this->digest($path);
                $needed[is_dir(dirname($path)) ? dirname($path) : dirname($path, 2)] = true;
                $valid = $recovery ? in_array($hash, [$item['from'],$item['to']], true) : $hash === $item[$undo || $atTarget ? 'to' : 'from'];
                if (!$valid || hash('sha256', base64_decode($item['data'], true)) !== $item['to']) $bad[] = $name;
            } catch (\Throwable) {
                $bad[] = $name;
            }
        }
        $check($this->t('Файлы и права записи','Files and write access'), !$bad, $bad ? implode(', ', $bad) : count($files) . ' · SHA-256');
        $free = $needed ? min(array_map('disk_free_space', array_keys($needed))) : false;
        // Recovery must stay available, and an installed RE2 has nothing left to replace.
        if (!$recovery && !$atTarget) {
            $copies = $this->overrides($files);
            $check($this->t('Модификаторы OCMOD','OCMOD modifications'), !$copies, $copies
                ? $this->t('Отключите модификаторы этих файлов и обновите кеш в разделе «Расширения → Модификации»: ',
                    'Disable the modifications of these files and refresh the cache in Extensions → Modifications: ') . implode(', ', $copies)
                : 'OK');
        }
        $check($this->t('Свободное место','Free space'), $free !== false && $free >= 1048576,
            $free === false ? $this->t('Недоступно','Unavailable') : floor($free / 1048576) . ' MiB / ' . $this->t('требуется 1 МиБ','1 MiB required'));
        $ok = !in_array(false, array_column($checks,'ok'), true);
        $state = $recovery ? 'recovery' : (!$ok ? 'blocked' : ($undo ? 'applied' : ($atTarget ? 'current' : ($phase ?: 'ready'))));
        return compact('current','target','state','checks','files','components') + [
            'backup'=>$j['created'] ?? '', 'can_apply'=>$ok && !$undo && !$recovery && !$atTarget,
            'can_rollback'=>$ok && ($undo || $recovery)
        ];
    }

    // The flag is committed with the recovery journal and restored with the final state.
    private function maintenance(?string $value = null): string {
        $where = "store_id=0 AND code='config' AND `key`='config_maintenance'";
        $table = DB_PREFIX . 'setting';
        $rows = $this->sql("SELECT value FROM {$table} WHERE $where FOR UPDATE")->rows;
        if (count($rows) !== 1 || !in_array($rows[0]['value'], ['0','1'], true)) {
            throw new \RuntimeException('Invalid maintenance setting');
        }
        if ($value !== null) $this->sql("UPDATE {$table} SET value=" . $this->quote($value) . " WHERE $where");
        return $rows[0]['value'];
    }

    private function save(string $phase, array $backup): void {
        unset($backup['phase']);
        $created = $backup['created'] ?? gmdate('Y-m-d H:i:s');
        unset($backup['created']);
        $bytes = json_encode($backup, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->sql("REPLACE INTO `$this->table` (id,phase,created,snapshot,checksum) VALUES(1," .
            $this->quote($phase) . ',' . $this->quote($created) . ',' . $this->quote($bytes) . ',' . $this->quote(hash('sha256',$bytes)) . ')');
        if ($this->journal()['phase'] !== $phase) throw new \RuntimeException('Backup verification failed');
    }

    private function snapshot(array $before): array {
        $copy = [];
        foreach ($this->files($before) as $name) {
            $path = $this->destination($name);
            $bytes = is_file($path) ? file_get_contents($path) : null;
            if (($bytes === null ? null : hash('sha256',$bytes)) !== $this->patch[$name]['from']) {
                throw new \RuntimeException('Baseline changed');
            }
            $copy[$name] = $bytes === null ? null : base64_encode($bytes);
        }
        return ['patch'=>$this->patchId(),'before'=>$before,'files'=>$copy,
            'create_js_dir'=>!is_dir(dirname($this->destination(self::RETENTION_JS)))];
    }

    private function write(array $backup, bool $restore): void {
        $files = $this->files($backup['before']);
        // Write the version marker last in both directions.
        foreach ($files as $name) {
            $path = $this->destination($name);
            $item = $this->patch[$name];
            $expected = $item[$restore ? 'to' : 'from'];
            $target = $item[$restore ? 'from' : 'to'];
            $hash = $this->digest($path);
            if ($hash === $target) continue;
            if ($hash !== $expected) throw new \RuntimeException('File changed');
            if ($target === null) {
                if (!unlink($path)) throw new \RuntimeException('Cannot remove new file');
            } else {
                $bytes = base64_decode($restore ? $backup['files'][$name] : $item['data'], true);
                if (hash('sha256',$bytes) !== $target) throw new \RuntimeException('Invalid content');
                if ($name === self::RETENTION_JS && !is_dir(dirname($path))) {
                    if ($restore || !$backup['create_js_dir'] || !mkdir(dirname($path), 0755)) {
                        throw new \RuntimeException('Cannot create admin script directory');
                    }
                    $path = $this->destination($name);
                }
                $tmp = dirname($path) . '/.ocn-' . bin2hex(random_bytes(12)) . '.tmp';
                $out = fopen($tmp,'xb');
                if (!$out) throw new \RuntimeException('Cannot stage');
                try {
                    if (fwrite($out,$bytes) !== strlen($bytes) || !fflush($out)) throw new \RuntimeException('Incomplete write');
                    fclose($out);
                    if (!chmod($tmp, $hash ? fileperms($path) & 0777 : 0644)
                        || $this->digest($tmp) !== $target || $this->digest($path) !== $expected || !rename($tmp,$path)) {
                        throw new \RuntimeException('Cannot publish file');
                    }
                } finally {
                    if (is_resource($out)) fclose($out);
                    if (file_exists($tmp)) unlink($tmp);
                }
            }
            if (function_exists('opcache_invalidate') && str_ends_with($path,'.php')) opcache_invalidate($path,true);
            if ($this->digest($path) !== $target) throw new \RuntimeException('Write verification failed');
        }
        if ($restore && $backup['create_js_dir']) {
            $directory = dirname($this->destination(self::RETENTION_JS));
            if (is_dir($directory) && scandir($directory) === ['.', '..'] && !rmdir($directory)) {
                throw new \RuntimeException('Cannot remove admin script directory');
            }
        }
    }

    private function migrate(array $before): void {
        $p = DB_PREFIX;
        $admin = $before['admin'][0];
        $id = (int)$admin['extension_install_id'];
        $this->sql("UPDATE {$p}extension_install SET version='" . self::ADMIN_TARGET . "' WHERE extension_install_id=$id");
        if ($admin['status']) {
            foreach ($this->newAdminPaths() as $path) {
                $this->sql("INSERT INTO {$p}extension_path SET extension_install_id=$id,path=$path");
            }
        }
        $this->sql("INSERT INTO {$p}event SET code='re_no_promotion',description='Skip OpenCart recommendations in extension lists',`trigger`='admin/controller/marketplace/promotion/before',action='ocn/fixes.promotion',status=1,sort_order=100");
        $this->sql("INSERT INTO {$p}event SET code='re_no_featured',description='Hide featured placements in the OpenCart marketplace',`trigger`='admin/view/marketplace/marketplace_list/before',action='ocn/fixes.featured',status=1,sort_order=100");
        $this->sql("INSERT INTO {$p}event SET code='re_footer_version',description='Show Russian Edition version in the admin footer',`trigger`='admin/view/common/footer/before',action='ocn/fixes.footer',status=1,sort_order=1");
        foreach (self::RETENTION_EVENTS as [$code, $description, $trigger, $action, $order]) {
            $this->sql("INSERT INTO {$p}event SET code='$code',description='$description',`trigger`='$trigger',action='$action',status=1,sort_order=$order");
        }
        if ($before['active']) {
            $this->sql("INSERT INTO {$p}event SET code='ocn_admin_sidebar',description='OCN Admin: sidebar',`trigger`='admin/view/common/column_left/before',action='extension/ocn_admin/event/sidebar',status=1,sort_order=950");
        }
        if (($before['icon'][0]['value'] ?? '') === 'catalog/opencart.ico') {
            $this->sql("UPDATE {$p}setting SET value='" . self::ICON . "' WHERE setting_id=" . (int)$before['icon'][0]['setting_id']);
        }
    }

    private function reverse(array $j): void {
        $p = DB_PREFIX;
        $admin = $j['before']['admin'][0];
        // The bridge requires both keys to be absent on RE1. Leave other preferences alone.
        $this->sql("DELETE FROM {$p}setting WHERE store_id=0 AND code='re_performance'
            AND `key` IN ('re_skip_empty_sessions','re_catalog_fast') AND value='0' AND serialized=0");
        $this->sql("UPDATE {$p}extension_install SET version='1.0.0' WHERE extension_install_id=" . (int)$admin['extension_install_id']);
        foreach ($j['after']['events'] as $event) {
            $this->sql("DELETE FROM {$p}event WHERE event_id=" . (int)$event['event_id']);
        }
        foreach ($j['after']['paths'] as $row) {
            $this->sql("DELETE FROM {$p}extension_path WHERE extension_path_id=" . (int)$row['extension_path_id']);
        }
        if (($j['before']['icon'][0]['value'] ?? '') === 'catalog/opencart.ico') {
            $this->sql("UPDATE {$p}setting SET value='catalog/opencart.ico' WHERE setting_id=" . (int)$j['before']['icon'][0]['setting_id']);
        }
        if (!$this->matches($this->records(), $j['before'])) throw new \RuntimeException('Restore verification failed');
    }

    public function apply(): void {
        require_once __DIR__ . '/activity.php';
        (new Activity($this->db))->track('apply', 're', self::FROM, self::TO, fn() => $this->run(false));
    }

    public function rollback(): void {
        require_once __DIR__ . '/activity.php';
        (new Activity($this->db))->track('rollback', 're', self::TO, self::FROM, fn() => $this->run(true));
    }

    private function run(bool $undo): void {
        if ((int)$this->sql("SELECT GET_LOCK('$this->lock',0) AS acquired")->row['acquired'] !== 1) {
            throw new \RuntimeException('Update in progress');
        }
        try {
            $abort = ignore_user_abort(true);
            $prefix = DB_PREFIX;
            if ($this->sql("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$prefix}ocn_snapshots'")->row
                && $this->sql("SELECT 1 FROM {$prefix}ocn_snapshots WHERE slot='pending'")->row) {
                throw new \RuntimeException('Restore the interrupted package first');
            }
            $this->sql('START TRANSACTION');
            $before = $this->records(true);
            $report = $this->inspect();
            if (!$report[$undo ? 'can_rollback' : 'can_apply']) throw new \RuntimeException('Preflight failed');
            $j = $undo ? $this->journal() : $this->snapshot($before);
            if (!$undo) {
                if ($this->performanceSettings(true)) throw new \RuntimeException('Performance setting conflict');
                if ($this->categoryIndex()->state() === 'missing') $j['path_index'] = bin2hex(random_bytes(16));
            }
            $phase = $undo ? ($j['phase'] === 'applying' ? 'applying' : 'undoing') : 'applying';
            // Persist the recovery point before changing the first file.
            if ($report['state'] !== 'recovery') $j['maintenance'] = $this->maintenance('1');
            $this->save($phase, $j);
            $this->sql('COMMIT');
            // Never run DDL inside either transaction. Recovery uses the durable
            // marker to identify the exact key even if the ALTER response was lost.
            if (isset($j['path_index'])) $this->categoryIndex()->set(!$undo, $j['path_index']);
            $this->sql('START TRANSACTION');
            if (!$undo && $this->performanceSettings(true)) throw new \RuntimeException('Performance setting conflict');
            if ($this->records(true) !== $before) throw new \RuntimeException('Registration changed');
            $this->maintenance($j['maintenance']);
            $this->write($j, $undo);
            if ($undo) {
                if ($phase === 'undoing') $this->reverse($j);
                $this->save('rolled_back', $j);
            } else {
                $this->migrate($before);
                $j['after'] = $this->records();
                $this->save('applied', $j);
            }
            $this->sql('COMMIT');
        } catch (\Throwable $error) {
            $this->sql('ROLLBACK');
            // On an interrupted commit, the durable phase tells us which database snapshot won.
            $pending = $this->journal();
            if (!$undo && ($pending['phase'] ?? '') === 'applying' && isset($j)) {
                if (isset($pending['path_index'])) $this->categoryIndex()->set(false, $pending['path_index']);
                $this->write($pending,true);
                $this->sql('START TRANSACTION');
                try {
                    $this->maintenance($pending['maintenance']);
                    $this->save('rolled_back',$pending);
                    $this->sql('COMMIT');
                } catch (\Throwable $restore) {
                    $this->sql('ROLLBACK');
                    throw $restore;
                }
            }
            throw $error;
        } finally {
            if (isset($abort)) ignore_user_abort((bool)$abort);
            $this->sql("SELECT RELEASE_LOCK('$this->lock')");
        }
    }
}
