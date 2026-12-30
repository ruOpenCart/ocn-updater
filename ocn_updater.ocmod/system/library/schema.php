<?php
declare(strict_types=1);

namespace OcnUpdater;

use RuntimeException as Failure;

/**
 * Only additive package-local DDL. Preview the exact server-specific definitions
 * on temporary copies. Never run SQL or an installer supplied by an archive.
 */
final class Schema {
    private const TYPES = [
        'integer'=>'INT', 'flag'=>'TINYINT', 'string'=>'VARCHAR(191)',
        'text'=>'TEXT', 'datetime'=>'DATETIME', 'hash'=>'BINARY(32)'
    ];

    public function __construct(private object $db) {}

    private static function check(bool $ok): void {
        if (!$ok) throw new Failure('schema');
    }

    private static function identifier(mixed $id): void {
        self::check(is_string($id) && (bool)preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $id));
    }

    private static function keys(array $record, array $keys): void {
        self::check(count($record) === count($keys) && !array_diff(array_keys($record), $keys));
    }

    /** The first build with a reversible updater journal is beta.22. */
    public static function selfVersion(string $from, string $to): bool {
        return preg_match('/^1\.\d+\.\d+(?:-(?:alpha|beta|rc)\.[1-9]\d*)?$/D', $from)
            && preg_match('/^1\.\d+\.\d+$/D', $to)
            && version_compare($from, '1.0.0-beta.22', '>=')
            && version_compare($from, $to, '<');
    }

    public static function rules(string $code, string $from, array $meta): array {
        if ($code === 'ocn_updater') {
            // Replacing the code that owns the pending journal must not migrate the journal itself.
            self::check(($meta['code'] ?? '') === $code && ($meta['ocn_self_update'] ?? null) === 1
                && self::selfVersion($from, $meta['version'] ?? '')
                && ($meta['ocn_schema'] ?? null) === ['format'=>1, 'from'=>[], 'tables'=>[]]);
            return [];
        }
        self::check($code === $meta['code'] && preg_match('/^ocn_[a-z0-9_]+$/D', $code)
            && $code !== 'ocn_kit');
        if (!array_key_exists('ocn_schema', $meta)) {
            // The original RE1 packages predate the schema contract.
            self::check(($code === 'ocn_language_russian' && $meta['version'] === '4.1.0.4.RE11' && $from === '4.1.0.4.RE10')
                || ($meta['version'] === '1.0.0' && preg_match('/^1\.0\.0-(alpha|beta|rc)\.[1-9]\d*$/D', $from)
                    && !($code === 'ocn_exchange' && $from === '1.0.0-beta.1')));
            return [];
        }
        $schema = $meta['ocn_schema'];
        self::check(is_array($schema));
        self::keys($schema, ['format','from','tables']);
        self::check($schema['format'] === 1 && is_array($schema['from']) && array_is_list($schema['from'])
            && in_array($from, $schema['from'], true) && is_array($schema['tables']) && count($schema['tables']) <= 8);
        $rules = [];
        foreach ($schema['tables'] as $suffix=>$spec) {
            self::identifier($suffix);
            $table = DB_PREFIX . $code . '_' . $suffix;
            self::check(strlen($table) <= 64 && preg_match('/^[a-zA-Z0-9_]+$/D', $table) && is_array($spec));
            self::keys($spec, ['create','columns','indexes']);
            self::check(is_bool($spec['create']) && is_array($spec['columns']) && is_array($spec['indexes'])
                && ($spec['columns'] || $spec['indexes']) && count($spec['columns']) <= 24 && count($spec['indexes']) <= 8);
            foreach ($spec['columns'] as $name=>$type) {
                self::identifier($name);
                self::check($name !== 'id' && is_string($type) && isset(self::TYPES[$type]));
            }
            foreach ($spec['indexes'] as $name=>$fields) {
                self::identifier($name);
                self::check($name !== 'primary' && is_array($fields) && array_is_list($fields) && count($fields) >= 1 && count($fields) <= 4);
                foreach ($fields as $field) self::identifier($field);
            }
            $rules[$table] = $spec;
        }
        return $rules;
    }

    private function definition(string $name): string {
        $row = $this->db->query("SHOW CREATE TABLE " . self::tick($name))->row;
        $sql = $row['Create Table'] ?? '';
        self::check(str_contains($sql, 'ENGINE=InnoDB') && !str_contains($sql, 'FOREIGN KEY'));
        $sql = preg_replace('/^CREATE (?:TEMPORARY )?TABLE [^ (]+ /', '', $sql);
        return preg_replace('/(\\) ENGINE=InnoDB) AUTO_INCREMENT=[0-9]+/', '$1', $sql);
    }

    private static function tick(string $name): string {
        self::check((bool)preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name));
        return chr(96) . $name . chr(96);
    }

    private function read(string $table): ?string {
        self::tick($table);
        $result = $this->db->query("SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->row;
        if (!$result) return null;
        self::check($result['t'] === $table && $result['e'] === 'InnoDB');
        if ($this->db->query("SELECT 1 FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=DATABASE()
            AND EVENT_OBJECT_TABLE='$table' LIMIT 1")->row) throw new Failure('schema');
        return $this->definition($table);
    }

    private function ddl(string $table, array $spec, bool $undo, bool $temporary = false): void {
        $name = self::tick($table);
        $prefix = $spec['create'] ? '' : 'ADD ';
        $parts = [];
        if ($undo && $spec['create']) {
            $this->db->query("DROP TABLE $name");
            return;
        }
        if ($undo) {
            foreach ($spec['indexes'] as $key=>$_) $parts[] = 'DROP INDEX ' . self::tick($key);
            foreach ($spec['columns'] as $key=>$_) $parts[] = 'DROP COLUMN ' . self::tick($key);
        } else {
            if ($spec['create']) $parts[] = 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            foreach ($spec['columns'] as $key=>$type) {
                $parts[] = $prefix . self::tick($key) . ' ' . self::TYPES[$type] . ' NULL DEFAULT NULL';
            }
            foreach ($spec['indexes'] as $key=>$fields) {
                $names = array_map([self::class,'tick'], $fields);
                $parts[] = $prefix . 'INDEX ' . self::tick($key) . ' (' . implode(',', $names) . ')';
            }
        }
        $list = implode(', ', $parts);
        $verb = $temporary ? 'CREATE TEMPORARY' : 'CREATE';
        $this->db->query($spec['create'] ? "$verb TABLE $name ($list) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" : "ALTER TABLE $name $list");
    }

    public function plan(string $code, string $from, array $meta): array {
        return $this->planChain($code, [['from'=>$from, 'meta'=>$meta]])[0];
    }

    /** Plan each hop against the definitions left by the preceding hops. */
    public function planChain(string $code, array $steps): array {
        $plans = [];
        $copies = [];
        $supported = false;
        try {
            foreach ($steps as $step) {
                $plan = [];
                $rules = self::rules($code, $step['from'], $step['meta']);
                if ($rules && !$supported) {
                    $version = $this->db->query('SELECT VERSION() AS v')->row['v'];
                    self::check(version_compare($version, stripos($version, 'MariaDB') === false ? '8.0.0' : '10.6.1', '>='));
                    $supported = true;
                }
                foreach ($rules as $table=>$spec) {
                    $before = isset($copies[$table]) ? $this->definition($copies[$table]) : $this->read($table);
                    self::check(($before === null) === $spec['create']);
                    if (!isset($copies[$table])) {
                        $tmp = $copies[$table] = 'ocn_preview_' . bin2hex(random_bytes(10));
                        if (!$spec['create']) {
                            $this->db->query('CREATE TEMPORARY TABLE ' . self::tick($tmp) . ' LIKE ' . self::tick($table));
                            self::check($this->definition($tmp) === $before);
                        }
                    }
                    $tmp = $copies[$table];
                    $this->ddl($tmp, $spec, false, true);
                    $after = $this->definition($tmp);
                    if (!$spec['create']) {
                        $this->ddl($tmp, $spec, true);
                        self::check($before === $this->definition($tmp));
                        $this->ddl($tmp, $spec, false);
                        self::check($after === $this->definition($tmp));
                    }
                    $plan[$table] = ['before'=>$before, 'after'=>$after, 'spec'=>$spec];
                }
                $plans[] = $plan;
            }
        } catch (\Throwable $e) {
            throw new Failure('schema', 0, $e);
        } finally {
            foreach ($copies as $tmp) $this->db->query('DROP TEMPORARY TABLE IF EXISTS ' . self::tick($tmp));
        }
        return $plans;
    }

    private function emptyChanges(string $table, array $spec): void {
        $where = [];
        if (!$spec['create']) {
            foreach ($spec['columns'] as $field=>$_) $where[] = self::tick($field) . ' IS NOT NULL';
            if (!$where) return;
        }
        $filter = $where ? ' WHERE ' . implode(' OR ', $where) : '';
        if ($this->db->query('SELECT 1 FROM ' . self::tick($table) . $filter . ' LIMIT 1')->row) throw new Failure('data');
    }

    public function verify(array $plan, bool $undo, bool $resume = false): void {
        foreach ($plan as $table=>$item) {
            $current = $this->read($table);
            if ($resume && $current === $item[$undo ? 'before' : 'after']) continue;
            if ($current !== $item[$undo ? 'after' : 'before']) throw new Failure('conflict');
            if ($undo) $this->emptyChanges($table, $item['spec']);
        }
    }

    /** DDL implicitly commits. This runs only after the durable pending snapshot, outside transactions. */
    public function apply(array $plan, bool $undo, bool $resume): void {
        $this->verify($plan, $undo, $resume);
        foreach ($undo ? array_reverse($plan, true) : $plan as $table=>$item) {
            $target = $item[$undo ? 'before' : 'after'];
            if ($resume && $this->read($table) === $target) continue;
            $lock = $undo || !$item['spec']['create'];
            if ($lock) $this->db->query('LOCK TABLES ' . self::tick($table) . ' WRITE');
            try {
                if ($lock && $this->definition($table) !== $item[$undo ? 'after' : 'before']) throw new Failure('conflict');
                if ($undo) $this->emptyChanges($table, $item['spec']);
                $this->ddl($table, $item['spec'], $undo);
            } finally {
                if ($lock) $this->db->query('UNLOCK TABLES');
            }
            if ($this->read($table) !== $target) throw new Failure('schema');
        }
    }

    public static function describe(array $plan, bool $ru, bool $undo): array {
        if (!$plan) return [$ru ? 'Без изменения схемы БД' : 'No database schema changes'];
        $out = [];
        foreach ($plan as $table=>$item) {
            $s = $item['spec'];
            $action = $s['create'] ? ($ru ? ($undo ? 'Удалить таблицу' : 'Создать таблицу') : ($undo ? 'Drop table' : 'Create table'))
                : ($ru ? ($undo ? 'Удалить из' : 'Добавить в') : ($undo ? 'Remove from' : 'Add to'));
            $parts = [];
            if ($s['columns']) $parts[] = ($ru ? 'поля ' : 'columns ') . implode(', ', array_keys($s['columns']));
            if ($s['indexes']) $parts[] = ($ru ? 'индексы ' : 'indexes ') . implode(', ', array_keys($s['indexes']));
            $out[] = $action . ' ' . $table . ' · ' . implode(' · ', $parts);
        }
        return $out;
    }
}
