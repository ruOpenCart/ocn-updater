<?php
declare(strict_types=1);

namespace OcnUpdater;

require_once __DIR__ . '/components.php';

/** The audit trail deliberately excludes request bodies, URLs, traces and credentials. */
final class Activity {
    private const ERRORS = ['network','missing','forbidden','rate_limit','unverified','incompatible','conflict',
        'busy','backup','changed','failed','recovery','schema','data','interrupted'];
    private string $log = DB_PREFIX . 'ocn_update_log';
    private string $timer = DB_PREFIX . 'ocn_update_schedule';

    public function __construct(private object $db) {}

    public function install(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS {$this->log} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, created DATETIME NOT NULL,
            operation VARCHAR(16) NOT NULL, code VARCHAR(64) NOT NULL,
            old_version VARCHAR(64) NOT NULL, new_version VARCHAR(64) NOT NULL,
            issue VARCHAR(24) NOT NULL
        ) ENGINE=InnoDB");
        $this->db->query("CREATE TABLE IF NOT EXISTS {$this->timer} (
            id TINYINT PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 0, started DATETIME NULL
        ) ENGINE=InnoDB");
        $this->db->query("INSERT IGNORE INTO {$this->timer} (id) VALUES (1)");
    }

    public function settings(): array {
        $r = $this->db->query("SELECT enabled, started, DATE_ADD(started,INTERVAL 1 DAY) AS due
            FROM {$this->timer} WHERE id=1")->row;
        return ['enabled'=>!empty($r['enabled']), 'last'=>$r['started'] ?? '',
            'next'=>!empty($r['enabled']) ? ($r['due'] ?? '') : ''];
    }

    public function schedule(bool $enabled): void {
        $this->db->query("UPDATE {$this->timer} SET enabled=" . (int)$enabled . " WHERE id=1");
        $this->record('schedule', 'all', '', $enabled ? '1' : '0');
    }

    public function history(bool $errors = false): array {
        $filter = $errors ? "WHERE issue<>''" : '';
        $rows = $this->db->query("SELECT created,operation AS action,code,old_version,new_version,issue AS error
            FROM {$this->log} $filter ORDER BY id DESC LIMIT 50")->rows;
        return array_map(static fn($r)=>[
            'created'=>$r['created'],'action'=>$r['action'],'code'=>$r['code'],'before'=>$r['old_version'],
            'after'=>$r['new_version'],'error'=>$r['error']
        ], $rows);
    }

    /** Revalidate even historical rows. Never copy arbitrary database fields into support files. */
    public function diagnostics(array $versions, array $preflight = []): array {
        $version = static fn(string $v): string => preg_match('/^\d{1,4}(?:\.\d{1,5}){0,3}(?:\.RE\d+|-(?:alpha|beta|rc)\.\d+)?$/iD', $v) ? $v : '';
        $clean = static fn(array $row): array => [
            'utc' => preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $row['created']) ? $row['created'] : '',
            'operation' => in_array($row['action'], ['apply','rollback','preview','update','restore','refresh','auto','schedule'], true) ? $row['action'] : 'unknown',
            'component' => preg_match('/^(?:re|all|ocn_[a-z0-9_]{1,60})$/D', $row['code']) ? $row['code'] : 'unknown',
            'before' => $version($row['before']),
            'after' => $version($row['after']),
            'error' => $row['error'] === '' || in_array($row['error'], self::ERRORS, true) ? $row['error'] : 'failed'
        ];
        $checks = [
            'phase'=>in_array($preflight['phase'] ?? '', ['applying','undoing','applied','rolled_back'], true) ? $preflight['phase'] : 'none',
            'restore'=>in_array($preflight['restore'] ?? '', ['admin','admin_or_cli','independent_backup'], true) ? $preflight['restore'] : 'unknown'
        ];
        foreach (['database', 'modules', 'ocmod'] as $name) {
            $value = $preflight[$name] ?? null;
            $checks[$name] = is_bool($value) ? $value : null;
        }
        foreach (['checked', 'changed_or_unreadable', 'not_writable'] as $name) {
            $value = $preflight['files'][$name] ?? null;
            $checks['files'][$name] = is_int($value) && $value >= 0 ? $value : null;
        }
        return [
            'format' => 2, 'generated_utc' => gmdate('c'),
            'versions' => array_map($version, array_intersect_key($versions, array_flip(['opencart','re','php','updater','kit']))),
            'requirements' => Requirements::runtime(),
            'preflight' => $checks,
            'history' => array_map($clean, $this->history()),
            'errors' => array_map($clean, $this->history(true))
        ];
    }

    private static function value(string $value): string {
        return preg_match('/^[a-z0-9._+-]{0,64}$/iD', $value) ? $value : '';
    }

    public static function reason(\Throwable $e): string {
        return match ($e->getMessage()) {
            'Update in progress','Restore the interrupted package first'=>'busy',
            'Preflight failed','File changed','Baseline changed','Registration changed'=>'conflict',
            'Backup damaged','Backup verification failed'=>'backup',
            default=>in_array($e->getMessage(), self::ERRORS, true) ? $e->getMessage() : 'failed'
        };
    }

    public function record(string $action, string $code, string $before, string $after, string $error = ''): int {
        $code = self::value($code);
        $before = self::value($before);
        $after = self::value($after);
        $action = self::value($action);
        $issue = $error === '' || in_array($error, self::ERRORS, true) ? $error : 'failed';
        $this->db->query("INSERT INTO {$this->log} (created,operation,code,old_version,new_version,issue)
            VALUES (UTC_TIMESTAMP(),'$action','$code','$before','$after','$issue')");
        $id = (int)$this->db->query('SELECT LAST_INSERT_ID() AS id')->row['id'];
        if ($id > 2000 && $id % 100 === 0) {
            $this->db->query("DELETE FROM {$this->log} WHERE id<=" . ($id-2000));
        }
        return $id;
    }

    /** A killed worker leaves an interrupted record, separate from the recovery journal. */
    public function track(string $action, string $code, string $before, string $after, callable $operation): void {
        $id = $this->record($action, $code, $before, $after, 'interrupted');
        $issue = '';
        try {
            $operation();
        } catch (\Throwable $e) {
            $issue = self::reason($e);
            throw $e;
        } finally {
            try {
                $this->db->query("UPDATE {$this->log} SET issue='$issue' WHERE id=$id");
                if ($issue !== '' && $action !== 'preview') {
                    $this->notify($action === 'auto' ? 'check' : 'error');
                } elseif ($action === 'auto' && $this->available() > 0) {
                    $this->notify('available');
                }
            } catch (\Throwable) {
                // Do not report a committed migration as failed if the audit connection was lost.
            }
        }
    }

    /** Publish only fixed messages. Never forward provider responses to the global feed. */
    private function notify(string $type): void {
        $prefix = DB_PREFIX;
        $lang = $this->db->query("SELECT value FROM `{$prefix}setting` WHERE store_id=0 AND `key`='config_language_admin' LIMIT 1")->row['value'] ?? '';
        $ru = str_starts_with($lang, 'ru');
        $message = match ($type) {
            'check' => $ru ? 'Не удалось проверить обновления. Откройте журнал центра обновлений.' : 'Update check failed. Review the update center log.',
            'available' => $ru ? 'Доступны обновления. Проверьте совместимость в центре обновлений.' : 'Updates available. Check compatibility in the update center.',
            default => $ru ? 'Операция не завершена. Проверьте журнал центра обновлений перед повтором.' : 'Operation failed. Review the update center log before retrying.'
        };
        $text = $this->db->escape($message);
        $table = "`{$prefix}notification`";
        $this->db->query("INSERT INTO $table (title,text,status,date_added) SELECT 'OCN Updater','$text',0,NOW() FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM $table WHERE status=0 AND title='OCN Updater' AND text='$text')");
    }

    public function available(): int {
        return (new Components($this->db))->available();
    }

    /** Called by the OpenCart scheduler. Reserve a UTC slot before any network I/O. */
    public function daily(): void {
        $key = hash('sha256', DB_DATABASE . ':' . $this->timer);
        if ((int)$this->db->query("SELECT GET_LOCK('$key',0) AS acquired")->row['acquired'] !== 1) return;
        try {
            $this->db->query("UPDATE {$this->timer} SET started=UTC_TIMESTAMP() WHERE id=1 AND enabled=1
                AND (started IS NULL OR started <= DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY))");
            if ((int)$this->db->query('SELECT ROW_COUNT() AS n')->row['n'] !== 1) return;
            $this->track('auto', 'all', '', '', function () {
                (new Components($this->db))->refresh('', true);
            });
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('$key')");
        }
    }
}
