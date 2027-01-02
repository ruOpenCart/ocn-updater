<?php
declare(strict_types=1);

namespace OcnUpdater;

/** Both reviewed Editor ZIPs use these existing tables. The package switch never writes to them. */
final class EditorSchema {
    private const PURCHASE = [
        'product_id'=>'int', 'identity'=>'char(64)', 'revision'=>'bigint unsigned', 'value'=>'text?',
    ];
    private const LOG = [
        'id'=>'bigint unsigned+', 'actor'=>'int', 'operation'=>'char(32)', 'product_id'=>'int', 'language_id'=>'int',
        'stores'=>'text', 'created'=>'datetime', 'undo_of'=>'bigint unsigned?',
    ];
    private const LOG_KEYS = [
        'PRIMARY'=>[true,['id']], 'once_per_actor'=>[true,['actor','operation']],
        'once_per_entry'=>[true,['undo_of']], 'product_history'=>[false,['product_id','id']],
    ];

    public static function verify(object $db, string $prefix): void {
        self::table($db, $prefix . Github::EDITOR . '_purchase', self::PURCHASE, ['PRIMARY'=>[true,['product_id']]]);
        self::table($db, $prefix . Github::EDITOR . '_purchase_log',
            self::LOG + ['identity'=>'char(64)', 'revision'=>'bigint unsigned', 'snapshot'=>'text'], self::LOG_KEYS);
        self::table($db, $prefix . Github::EDITOR . '_log', self::LOG + ['changes'=>'mediumtext'], self::LOG_KEYS);
    }

    private static function table(object $db, string $name, array $expectedColumns, array $expectedIndexes): void {
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name)) throw new \RuntimeException('schema');
        try {
            // Inside a transaction this read retains a metadata lock through the package and registry change.
            $db->query("SELECT 1 FROM `$name` LIMIT 0");
            $table = $db->query("SELECT ENGINE AS table_engine,TABLE_COLLATION AS table_collation
                FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$name'")->row;
            $columns = $db->query("SELECT COLUMN_NAME AS col_name,COLUMN_TYPE AS col_type,IS_NULLABLE AS col_nullable,
                EXTRA AS col_extra,CHARACTER_SET_NAME AS col_charset FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$name'")->rows;
            $indexes = $db->query("SELECT INDEX_NAME AS key_name, COLUMN_NAME AS key_column, NON_UNIQUE AS key_non_unique,
                SUB_PART AS key_prefix, SEQ_IN_INDEX AS key_position, INDEX_TYPE AS key_type, COLLATION AS key_direction
                FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$name'
                ORDER BY INDEX_NAME,SEQ_IN_INDEX")->rows;
        } catch (\Exception $error) {
            throw new \RuntimeException('schema', 0, $error);
        }
        if (($table['table_engine'] ?? '') !== 'InnoDB' || !str_starts_with($table['table_collation'] ?? '', 'utf8mb4_')) {
            throw new \RuntimeException('schema');
        }
        $actualColumns = [];
        foreach ($columns as $column) {
            // MariaDB exposes integer display widths. They are not storage sizes.
            $type = preg_replace('/^(int|bigint)\([0-9]+\)(?= |$)/', '$1', strtolower($column['col_type']));
            $nullable = $column['col_nullable'];
            $extra = $column['col_extra'];
            if (!in_array($nullable, ['YES','NO'], true) || !in_array($extra, ['', 'auto_increment'], true)
                || ($column['col_charset'] !== null && $column['col_charset'] !== 'utf8mb4')) throw new \RuntimeException('schema');
            $actualColumns[$column['col_name']] = $type . ($nullable === 'YES' ? '?' : '') . ($extra === 'auto_increment' ? '+' : '');
        }
        $actualIndexes = [];
        foreach ($indexes as $index) {
            $key = $index['key_name'];
            $unique = (int)$index['key_non_unique'] === 0;
            $actualIndexes[$key] ??= [$unique, []];
            if ($index['key_prefix'] !== null || $index['key_type'] !== 'BTREE' || $index['key_direction'] !== 'A'
                || $unique !== $actualIndexes[$key][0] || (int)$index['key_position'] !== count($actualIndexes[$key][1]) + 1) {
                throw new \RuntimeException('schema');
            }
            $actualIndexes[$key][1][] = $index['key_column'];
        }
        if ($actualColumns != $expectedColumns || $actualIndexes != $expectedIndexes) throw new \RuntimeException('schema');
    }
}
