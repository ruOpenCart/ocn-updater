<?php
declare(strict_types=1);

namespace OcnUpdater;

/** One offline release migration per confirmation. Only the package owns the patch and destination list. */
final class Updater {
    private const RE1 = '4.1.0.4.RE1';
    private const RE2 = '4.1.0.4.RE2';
    private const RE3 = '4.1.0.4.RE3';
    private const RE4 = '4.1.0.4.RE4';
    private const RE6 = '4.1.0.4.RE6';
    private const RE5 = '4.1.0.4.RE5';
    private const SCSS = 'catalog/view/stylesheet/stylesheet.scss';
    private const CSS = 'catalog/view/stylesheet/stylesheet.css';
    private const INVENTORY = 'system/ocn-integrity.json';
    private string $from = self::RE1;
    private string $to = self::RE2;
    private int $slot = 1;
    private bool $previous = false;
    public const ADMIN_TARGET = '1.1.0';
    private const ARCHIVE = 'system/storage/marketplace/ocn_admin.ocmod.zip';
    // Files outside admin/, image/ and extension/ are allowed one by one.
    private const CORE = [
        'catalog/controller/api/cart.php', 'catalog/controller/api/order.php', 'catalog/controller/checkout/cart.php',
        'catalog/controller/checkout/shipping_method.php',
        'catalog/controller/checkout/confirm.php', 'catalog/controller/common/cart.php', 'catalog/controller/cron/subscription.php',
        'catalog/controller/mail/order.php', 'catalog/controller/startup/session.php', 'catalog/model/catalog/product.php',
        'catalog/model/checkout/cart.php', 'catalog/model/checkout/order.php', 'catalog/model/tool/image.php', 'cron.php'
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

    // Always choose the interrupted operation before looking at the version marker.
    // The marker can already have changed when the final COMMIT was interrupted.
    private function selectStep(): void {
        $edition = defined('OCN_RE_VERSION') ? OCN_RE_VERSION : '';
        if (!in_array($edition, [self::RE2,self::RE3,self::RE4,self::RE5,self::RE6], true)) return;
        $pending = $this->sql("SELECT id FROM $this->table WHERE phase IN ('applying','undoing')")->rows;
        if (count($pending) > 1) throw new \RuntimeException('Ambiguous recovery');
        $pendingId = (int)($pending[0]['id'] ?? 0);
        if ($this->previous) {
            $newest = match ($edition) {
                self::RE2 => 2,
                self::RE3 => 3,
                self::RE4 => 4,
                self::RE5 => 5,
                default => 0,
            };
            if (!$newest || $pendingId ||
                $this->sql("SELECT id FROM $this->table WHERE id=$newest AND phase<>'rolled_back'")->row) {
                throw new \RuntimeException('Restore the newest edition first');
            }
            if ($edition === self::RE2) return;
        }
        if ($pendingId === 1) return;
        $this->slot = $pendingId ?: match ($edition) {
            self::RE2 => 2,
            self::RE3 => $this->previous ? 2 : 3,
            self::RE4 => $this->previous || !is_file(__DIR__ . '/patch5.php') ? 3 : 4,
            self::RE5 => $this->previous || !is_file(__DIR__ . '/patch6.php') ? 4 : 5,
            self::RE6 => 5,
        };
        [$this->from, $this->to] = match ($this->slot) {
            2 => [self::RE2, self::RE3],
            3 => [self::RE3, self::RE4],
            4 => [self::RE4, self::RE5],
            5 => [self::RE5, self::RE6],
            default => throw new \RuntimeException('Unknown migration'),
        };
        $bridge = require __DIR__ . '/patch' . ($this->slot + 1) . '.php';
        if ($bridge['from'] !== $this->from || $bridge['to'] !== $this->to ||
            ($this->slot === 5 && ($bridge['schema'] ?? null) !== ['lazy'=>['re6_job','re6_domain'], 'rollback'=>'keep']) ||
            ($this->slot === 2 && $bridge['admin'] !== self::ADMIN_TARGET)) {
            throw new \RuntimeException('Unknown migration');
        }
        $this->patch = $bridge['files'];
        $this->patch[self::INVENTORY] = [];
        // Keep startup.php last. The journal owns the original, including pre-applied mobile CSS.
        $start = $this->patch['system/startup.php'];
        unset($this->patch['system/startup.php']);
        $this->patch['system/startup.php'] = $start;
        $row = $this->sql("SELECT snapshot,checksum FROM $this->table WHERE id=$this->slot AND phase<>'rolled_back'")->row;
        $source = [];
        if ($row) {
            if (!hash_equals($row['checksum'], hash('sha256', $row['snapshot']))) throw new \RuntimeException('Backup damaged');
            $source = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR)['files'];
        }
        if ($this->slot === 2) {
            $css = &$this->patch[self::CSS];
            $cssHash = $row ? hash('sha256',base64_decode($source[self::CSS],true)) : $this->baselineDigest(self::CSS);
            if ($cssHash === $css['to']) $css['from'] = $cssHash;
        }
        // Preserve the installed package inventory. A store upgraded from RE1 has a
        // smaller inventory than a clean RE2. Never re-baseline an arbitrary manifest.
        $data = $row ? base64_decode($source[self::INVENTORY],true) :
            $this->baselineInventory();
        $hash = hash('sha256', $data);
        $current = !$row && $edition === $this->to;
        if ($current) {
            $info = json_decode($data,true);
            $valid = ($info['version'] ?? '') === $this->to && ($info['files']['system/startup.php'] ?? '') === $start['to'];
            $updated = $data;
        } else {
            $info = json_decode($data, true);
            $valid = match ($this->slot) {
                2 => in_array($hash, $bridge['manifests'], true),
                3 => ($info['format'] ?? null) === 1 && is_array($info['packages'] ?? null)
                    && is_array($info['files'] ?? null)
                    && array_filter($info['files'], static fn($name) => !str_starts_with($name,'extension/ocn_'), ARRAY_FILTER_USE_KEY) === $bridge['core'],
                4, 5 => ($info['format'] ?? null) === 1 && is_array($info['packages'] ?? null) && is_array($info['files'] ?? null),
            };
            $updated = $valid ? $this->updatedInventory($data, $this->from, $this->to) : '';
            $valid = $valid && $updated !== '';
        }
        $this->patch[self::INVENTORY] = ['from'=>$valid ? $hash : '', 'to'=>$valid ? hash('sha256',$updated) : '',
            'data'=>base64_encode($updated)];
    }

    // Baseline selection only reads files. The inspection reports inaccessible
    // paths and checks write access before an update or rollback is allowed.
    private function baselineDigest(string $name): ?string {
        try {
            return $this->digest($this->destination($name, forWrite: false));
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function baselineInventory(): string {
        try {
            $file = $this->destination(self::INVENTORY, forWrite: false);
            return is_file($file) && filesize($file) <= 4194304 ? (file_get_contents($file) ?: '') : '';
        } catch (\RuntimeException) {
            return '';
        }
    }

    // The source digest has already been checked against the approved RE2 manifests.
    // Only PHP files have inventory entries. Preserve the installed package subset.
    private function updatedInventory(string $data, string $from = self::RE2, string $to = self::RE3): string {
        $info = json_decode($data, true, 16, JSON_THROW_ON_ERROR);
        if ($info['version'] !== $from) return '';
        foreach ($this->patch as $name => $item) {
            if (!str_ends_with($name, '.php')) continue;
            if (($info['files'][$name] ?? null) !== $item['from']) return '';
            $info['files'][$name] = $item['to'];
        }
        ksort($info['files'], SORT_STRING);
        $info['version'] = $to;
        return json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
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
        $row = $this->sql("SELECT * FROM `$this->table` WHERE id=$this->slot")->row;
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

    private function destination(string $name, bool $forWrite = true): string {
        if (!isset($this->patch[$name])) throw new \RuntimeException('Unknown file');
        [$root, $tail] = match (true) {
            str_starts_with($name, 'admin/') => [DIR_APPLICATION, substr($name, 6)],
            str_starts_with($name, 'image/') => [DIR_IMAGE, substr($name, 6)],
            str_starts_with($name, 'extension/') => [DIR_EXTENSION, substr($name, 10)],
            $name === self::ARCHIVE => [DIR_STORAGE, 'marketplace/ocn_admin.ocmod.zip'],
            $name === 'system/library/retention_history.php' => [DIR_SYSTEM, 'library/retention_history.php'],
            $name === 'system/library/retention_comparison.php' => [DIR_SYSTEM, 'library/retention_comparison.php'],
            $name === 'system/library/mail/smtp.php' => [DIR_SYSTEM, 'library/mail/smtp.php'],
            $this->slot === 5 && $name === 'system/library/re_jobs.php' => [DIR_SYSTEM, 'library/re_jobs.php'],
            $name === 'system/library/re_thumbnail.php' => [DIR_SYSTEM, 'library/re_thumbnail.php'],
            $name === 'system/library/re_scheduler.php' => [DIR_SYSTEM, 'library/re_scheduler.php'],
            $name === 'system/library/re_index.php' => [DIR_SYSTEM, 'library/re_index.php'],
            $name === 'system/library/session/re_db.php' => [DIR_SYSTEM, 'library/session/re_db.php'],
            $name === self::CSS, $name === self::SCSS, in_array($name, self::CORE, true) => [DIR_OPENCART, $name],
            $name === 'system/library/cart/cart.php' => [DIR_SYSTEM, 'library/cart/cart.php'],
            $this->slot >= 4 && in_array($name, ['system/library/db.php', 'system/engine/event.php'], true)
                => [DIR_SYSTEM, substr($name, 7)],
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
        $parent = $this->destinationDirectory($name, $path);
        if (!is_dir($parent) || ($forWrite && !is_writable($parent))
            || (file_exists($path) && (!is_file($path) || !is_readable($path)))) {
            throw new \RuntimeException('Cannot replace file');
        }
        return $path;
    }

    private function destinationDirectory(string $name, string $path): string {
        $parent = dirname($path);
        // RE1 does not ship this subdirectory. Preflight must not create it.
        return $name === self::RETENTION_JS && !file_exists($parent) ? dirname($parent) : $parent;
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
        if ($this->slot >= 3) return [];
        if ($this->slot === 2) {
            return ['admin'=>$this->sql("SELECT extension_install_id,version,status FROM {$p}extension_install WHERE code='ocn_admin'" . $suffix)->rows];
        }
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

    private function registrationMatches(array $db, bool $atTarget): bool {
        if ($this->slot >= 3) return true;
        if (count($db['admin']) !== 1) return false;
        if ($this->slot === 2) {
            // RE3 without an active migration journal may ship or update Admin independently.
            return $atTarget || $db['admin'][0]['version'] === self::ADMIN_TARGET;
        }
        return $db['admin'][0]['version'] === ($atTarget ? self::ADMIN_TARGET : '1.0.0')
            && (!$db['active'] || $db['admin'][0]['status']) && ($atTarget || (!$db['events'] && !$db['paths']));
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
        $this->selectStep();
        $j = $this->journal();
        $phase = $j['phase'] ?? '';
        $undo = $phase === 'applied';
        $recovery = in_array($phase, ['applying','undoing'], true);
        $edition = defined('OCN_RE_VERSION') ? OCN_RE_VERSION : '';
        $current = $edition ?: VERSION;
        $target = $this->to;
        $atTarget = !$undo && !$recovery && $edition === $this->to;
        $components = $this->sql("SELECT code,version FROM {$p}extension_install WHERE LEFT(code,4)='ocn_' ORDER BY code")->rows;
        $db = $this->records();
        $files = $this->files($j['before'] ?? $db);
        $check('OpenCart', VERSION === '4.1.0.4' && ($recovery ? in_array($edition,[$this->from,$this->to],true) : $edition === ($undo || $atTarget ? $this->to : $this->from)), $current);
        require_once __DIR__ . '/requirements.php';
        $runtime = Requirements::runtime();
        $check('PHP', $runtime['php_8_1'] && $runtime['opcache'], PHP_VERSION . ' · ≥ 8.1');
        $requirementsOk = true;
        $modulesOk = true;
        if ($this->slot >= 4 && !$recovery) {
            $missing = array_keys(array_filter(array_slice($runtime, 2), static fn($ok) => !$ok));
            $requirementsOk = !$missing;
            $check($this->t('Требования PHP для обновления', 'PHP requirements for updating'), $requirementsOk,
                $missing ? $this->t('Недоступно: ', 'Unavailable: ') . implode(', ', $missing) : 'OK');
            if (!$atTarget && !$undo) {
                $installed = $this->sql("SELECT code,version FROM {$p}extension_install WHERE LEFT(code,4)='ocn_' AND status=1 ORDER BY code")->rows;
                $incompatible = array_filter($installed, static fn($module) => !Requirements::installed($module['code'], $module['version'], VERSION));
                $modulesOk = !$incompatible;
                $check($this->t('Совместимость модулей OCN', 'OCN module compatibility'), $modulesOk,
                    $incompatible ? implode(', ', array_column($incompatible, 'code')) : count($installed) . ' · OK');
            }
        }
        if ($this->slot === 5 && $undo && !$recovery) {
            $table = $p . 're6_job';
            $idle = !$this->sql("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->row
                || !$this->sql("SELECT 1 FROM $table WHERE state IN ('queued','running','paused') LIMIT 1")->row;
            $check($this->t('Фоновые задания', 'Background jobs'), $idle, $idle ? 'OK' :
                $this->t('Завершите или отмените задания до отката.', 'Complete or cancel jobs before rollback.'));
        }
        $tables = ['event','extension','extension_path','extension_install','setting','ocn_updater'];
        if ($this->slot >= 4) $tables[] = 'modification';
        $names = array_map(fn($name) => $this->quote($p . $name), $tables);
        $count = $this->sql("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (" . implode(',', $names) . ")")->row['n'];
        $packet = (int)$this->sql('SELECT @@max_allowed_packet AS n')->row['n'];
        $databaseOk = (int)$count === count($names) && $packet >= 1048576;
        $check('InnoDB', $databaseOk, $count . '/' . count($names) . ' · max_allowed_packet ' . round($packet / 1048576, 1) . ' MiB');
        $expected = $undo || $phase === 'undoing' ? ($j['after'] ?? []) : ($j['before'] ?? []);
        $safe = $undo || $recovery ? $this->matches($db, $expected) : $this->registrationMatches($db, $atTarget);
        if ($this->slot === 1 && !$undo && !$recovery && !$atTarget) {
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
        $check($this->t('Регистрация и события','Registration and events'), $safe, $safe ? (isset($db['admin'][0]['version']) ? 'OCN Admin ' . $db['admin'][0]['version'] : 'OK') : $this->t('Конфликт версии, регистрации или событий','Version, registration or event conflict'));
        $maintenance = $this->sql("SELECT value FROM {$p}setting WHERE store_id=0 AND code='config' AND `key`='config_maintenance'")->rows;
        $check($this->t('Режим обслуживания','Maintenance mode'), count($maintenance) === 1 && in_array($maintenance[0]['value'],['0','1'],true),
            $this->t('Включается на время записи. После операции восстановится прежний режим.', 'Enabled during writes. The previous mode is restored afterwards.'));
        $bad = [];
        $readOnly = [];
        $needed = [];
        foreach ($files as $name) {
            $item = $this->patch[$name];
            try {
                $path = $this->destination($name, forWrite: false);
                $hash = $this->digest($path);
                $parent = $this->destinationDirectory($name, $path);
                $needed[$parent] = true;
                if (!is_writable($parent)) $readOnly[] = $name;
                $valid = $recovery ? in_array($hash, [$item['from'],$item['to']], true) : $hash === $item[$undo || $atTarget ? 'to' : 'from'];
                if (!$valid || hash('sha256', base64_decode($item['data'], true)) !== $item['to']) $bad[] = $name;
            } catch (\Throwable) {
                $bad[] = $name;
            }
        }
        $issues = [];
        if ($readOnly) {
            $issues[] = $this->t('Нет прав на запись: ', 'No write access: ') . implode(', ', $readOnly);
        }
        if ($bad) {
            $issues[] = $this->t('Недоступны или изменены: ', 'Unavailable or changed: ') . implode(', ', $bad);
        }
        $check($this->t('Файлы и права записи','Files and write access'), !$issues,
            $issues ? implode(' · ', $issues) : count($files) . ' · SHA-256');
        $free = $needed ? min(array_map('disk_free_space', array_keys($needed))) : false;
        $ocmodOk = true;
        // Re-check modifications even when resuming a partially written patch.
        if (!$atTarget && (!$recovery || $this->slot >= 4)) {
            $copies = $this->overrides($files);
            try {
                if ($this->slot >= 4 && $requirementsOk) {
                    require_once __DIR__ . '/ocmod.php';
                    $copies = array_unique([...$copies, ...Ocmod::conflicts($this->db, $files)]);
                }
                $ocmodOk = !$copies;
                $ocmodDetail = $copies
                ? $this->t('Отключите модификаторы этих файлов и обновите кеш в разделе «Расширения → Модификации»: ',
                    'Disable the modifications of these files and refresh the cache in Extensions → Modifications: ') . implode(', ', $copies)
                : 'OK';
            } catch (\RuntimeException) {
                $ocmodOk = false;
                $ocmodDetail = $this->t('Не удалось проверить определения активных модификаторов.', 'Could not check active modification definitions.');
            }
            $check($this->t('Модификаторы OCMOD','OCMOD modifications'), $ocmodOk, $ocmodDetail);
        }
        $check($this->t('Свободное место','Free space'), $free !== false && $free >= 1048576,
            $free === false ? $this->t('Недоступно','Unavailable') : floor($free / 1048576) . ' MiB / ' . $this->t('требуется 1 МиБ','1 MiB required'));
        $ok = !in_array(false, array_column($checks,'ok'), true);
        $state = $recovery ? 'recovery' : (!$ok ? 'blocked' : ($undo ? 'applied' : ($atTarget ? 'current' : ($phase ?: 'ready'))));
        return compact('current','target','state','checks','files','components') + [
            'from'=>$this->from, 'previous'=>match ($this->slot) {5 => self::RE4, 4 => self::RE3, 3 => self::RE2, default => self::RE1},
            'can_previous'=>$this->slot > 1 && $edition === $this->from && !$undo && !$recovery
                && (bool)$this->sql("SELECT id FROM $this->table WHERE id=" . ($this->slot - 1) . " AND phase='applied'")->row,
            'backup'=>$j['created'] ?? '', 'can_apply'=>$ok && !$undo && !$recovery && !$atTarget,
            'can_rollback'=>$ok && ($undo || $recovery),
            'diagnostics'=>[
                'database'=>$databaseOk,
                'phase'=>$phase ?: 'none',
                'restore'=>$recovery ? 'admin_or_cli' : ($undo ? 'admin' : 'independent_backup'),
                'modules'=>isset($installed) ? $modulesOk : null,
                'ocmod'=>(!$recovery || $this->slot >= 4) && !$atTarget && $requirementsOk ? $ocmodOk : null,
                'files'=>['checked'=>count($files), 'changed_or_unreadable'=>count($bad), 'not_writable'=>count($readOnly)],
            ],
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
        $this->sql("REPLACE INTO `$this->table` (id,phase,created,snapshot,checksum) VALUES($this->slot," .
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
            'create_js_dir'=>$this->slot === 1 && !is_dir(dirname($this->destination(self::RETENTION_JS)))];
    }

    private function write(array $backup, bool $restore): void {
        $files = $this->files($backup['before']);
        // On rollback restore the caller before removing its new thumbnail helper.
        if ($restore && $this->slot === 2) {
            $helper = array_search('system/library/re_thumbnail.php', $files, true);
            $caller = array_search('catalog/model/tool/image.php', $files, true);
            if ($helper !== false && $caller !== false && $helper < $caller) {
                [$files[$helper], $files[$caller]] = [$files[$caller], $files[$helper]];
            }
        }
        // RE5 Event calls DB::profiling(). Keep the original patch and journal hashes
        // unchanged, and order the dependency at write time, including interrupted writes.
        if ($this->slot === 4) {
            $db = array_search('system/library/db.php', $files, true);
            $event = array_search('system/engine/event.php', $files, true);
            if ($db === false || $event === false) throw new \RuntimeException('Incomplete RE5 patch');
            if ($restore ? $db < $event : $db > $event) {
                [$files[$db], $files[$event]] = [$files[$event], $files[$db]];
            }
        }
        if ($restore && $this->slot === 5) {
            // Restore consumers before removing new helper classes.
            $files = array_reverse($files);
            $files = array_values(array_diff($files, ['system/startup.php']));
            $files[] = 'system/startup.php';
        }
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
        $this->selectStep();
        require_once __DIR__ . '/activity.php';
        (new Activity($this->db))->track('apply', 're', $this->from, $this->to, fn() => $this->run(false));
    }

    public function rollback(): void {
        $this->selectStep();
        require_once __DIR__ . '/activity.php';
        (new Activity($this->db))->track('rollback', 're', $this->to, $this->from, fn() => $this->run(true));
    }

    public function rollbackPrevious(): void {
        $old = new self($this->db, $this->ru);
        $old->previous = true;
        $old->rollback();
    }

    public function recoverInterrupted(): void {
        $this->selectStep();
        require_once __DIR__ . '/activity.php';
        (new Activity($this->db))->track('rollback', 're', $this->to, $this->from, fn() => $this->run(true,true));
    }

    private function run(bool $undo, bool $interruptedOnly = false): void {
        if ((int)$this->sql("SELECT GET_LOCK('$this->lock',0) AS acquired")->row['acquired'] !== 1) {
            throw new \RuntimeException('Update in progress');
        }
        $jobs = [];
        try {
            $abort = ignore_user_abort(true);
            // Match ReScheduler::locked, including manually run jobs. Never wait for
            // a worker which could itself be waiting for the Updater lock.
            if ($this->slot > 1) {
                foreach ($this->sql("SELECT cron_id FROM " . DB_PREFIX . "cron ORDER BY cron_id")->rows as $row) {
                    $key = 're.cron.' . substr(hash('sha256',DB_DATABASE.'/'.DB_PREFIX.'/'.(int)$row['cron_id']),0,48);
                    if ((int)$this->sql("SELECT GET_LOCK('$key',0) AS acquired")->row['acquired'] !== 1) {
                        throw new \RuntimeException('Cron job in progress');
                    }
                    $jobs[] = $key;
                }
            }
            if ($this->slot === 5) {
                $key = 're6_' . sha1(DB_DATABASE . DB_PREFIX);
                if ((int)$this->sql("SELECT GET_LOCK('$key',0) AS acquired")->row['acquired'] !== 1) {
                    throw new \RuntimeException('Update in progress');
                }
                $jobs[] = $key;
            }
            $prefix = DB_PREFIX;
            if ($this->sql("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='{$prefix}ocn_snapshots'")->row
                && $this->sql("SELECT 1 FROM {$prefix}ocn_snapshots WHERE slot='pending'")->row) {
                throw new \RuntimeException('Restore the interrupted package first');
            }
            $this->sql('START TRANSACTION');
            $this->selectStep();
            $before = $this->records(true);
            $report = $this->inspect();
            if ($interruptedOnly && $report['state'] !== 'recovery') throw new \RuntimeException('Recovery no longer needed');
            if (!$report[$undo ? 'can_rollback' : 'can_apply']) throw new \RuntimeException('Preflight failed');
            $j = $undo ? $this->journal() : $this->snapshot($before);
            if (!$undo && $this->slot === 1) {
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
            if (!$undo && $this->slot === 1 && $this->performanceSettings(true)) throw new \RuntimeException('Performance setting conflict');
            if ($this->records(true) !== $before) throw new \RuntimeException('Registration changed');
            if ($this->slot >= 4) {
                require_once __DIR__ . '/ocmod.php';
                if ($this->overrides($report['files']) || Ocmod::conflicts($this->db, $report['files'], true)) {
                    throw new \RuntimeException('conflict');
                }
            }
            $this->maintenance($j['maintenance']);
            $this->write($j, $undo);
            if ($undo) {
                if ($this->slot === 1 && $phase === 'undoing') $this->reverse($j);
                $this->save('rolled_back', $j);
            } else {
                if ($this->slot === 1) $this->migrate($before);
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
                $this->sql('START TRANSACTION');
                try {
                    if ($this->slot >= 4) {
                        require_once __DIR__ . '/ocmod.php';
                        $affected = $this->files($pending['before']);
                        if ($this->overrides($affected) || Ocmod::conflicts($this->db, $affected, true)) {
                            throw new \RuntimeException('conflict');
                        }
                    }
                    $this->write($pending,true);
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
            foreach ($jobs as $key) $this->sql("SELECT RELEASE_LOCK('$key')");
            $this->sql("SELECT RELEASE_LOCK('$this->lock')");
        }
    }
}
