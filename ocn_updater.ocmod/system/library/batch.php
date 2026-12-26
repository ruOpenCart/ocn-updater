<?php
declare(strict_types=1);

namespace OcnUpdater;

if (!class_exists(Components::class, false)) require_once __DIR__ . '/components.php';

use RuntimeException as Failure;

/**
 * The controller stores the queue in the administrator's session, never in a form.
 * A single update-point receipt covers the ordered list of reviewed releases.
 * Each component still has its own lock, activity entry and rollback snapshot.
 */
final class Batch {
    private const SEPARATE = ['re', 'ocn_backup', 'ocn_updater'];

    /** @param Components $components */
    public function __construct(private object $components) {}

    private function item(array $rows, string $code, string $revision): array {
        $row = $rows[$code] ?? [];
        if (!preg_match('/^ocn_[a-z0-9_]{1,60}$/D', $code) || in_array($code, self::SEPARATE, true)
            || empty($row['can_update']) || ($row['state'] ?? null) !== 'available'
            || !preg_match('/^[a-f0-9]{64}$/D', $revision) || !hash_equals($row['revision'], $revision)) {
            throw new Failure('changed');
        }
        return ['code'=>$code, 'current'=>$row['current'], 'latest'=>$row['latest'], 'revision'=>$revision];
    }

    private function revision(array $items): string {
        // The row revisions also cover the archive SHA-256, preview and previous backup.
        return hash('sha256', "ocn-batch-v1\n" . json_encode($items, JSON_THROW_ON_ERROR));
    }

    /** @param array<string,string> $selected component code => reviewed row revision */
    public function plan(array $selected): array {
        $rows = array_column($this->components->listing(), null, 'code');
        if (!$selected || count($selected) > count($rows)) throw new Failure('changed');
        $items = [];
        foreach ($selected as $code=>$revision) {
            if (!is_string($code) || !is_string($revision)) throw new Failure('changed');
            $items[] = $this->item($rows, $code, $revision);
        }
        return ['revision'=>$this->revision($items), 'items'=>$items, 'done'=>0, 'status'=>'planned',
            'token'=>'', 'error'=>''];
    }

    /** Recheck the plan before consuming the full backup and before each write. */
    public function inspect(array $state): string {
        $items = $state['items'] ?? [];
        $done = $state['done'] ?? null;
        if (!$items || !array_is_list($items) || !is_int($done) || $done < 0 || $done >= count($items)
            || !hash_equals($this->revision($items), $state['revision'] ?? '')) throw new Failure('changed');
        $rows = array_column($this->components->listing(), null, 'code');
        foreach ($items as $i=>$item) {
            $code = $item['code'];
            if ($i < $done) {
                // An operator may have rolled back an earlier item in another tab.
                if (($rows[$code]['current'] ?? null) !== $item['latest']) throw new Failure('changed');
            } elseif ($this->item($rows, $code, $item['revision']) !== $item) {
                throw new Failure('changed');
            }
        }
        return $state['revision'];
    }

    /** Only after confirmation and, when installed, a verified OCN Backup receipt. */
    public function start(array $state): array {
        if (($state['status'] ?? '') !== 'planned' || ($state['done'] ?? null) !== 0) throw new Failure('changed');
        $this->inspect($state);
        $state['status'] = 'running';
        $state['token'] = bin2hex(random_bytes(32));
        $state['expires'] = time() + 3600;
        return $state;
    }

    /** One authorized POST per package. A stopped queue cannot advance or silently retry. */
    public function step(array $state, string $token): array {
        if (($state['status'] ?? '') !== 'running' || $token === '' || !hash_equals($state['token'], $token)) {
            throw new Failure('changed');
        }
        $state['token'] = '';
        try {
            if (($state['expires'] ?? 0) <= time()) throw new Failure('changed');
            $this->inspect($state);
            $item = $state['items'][$state['done']];
            $last = $state['done'] + 1 === count($state['items']);
            $next = $last ? '' : bin2hex(random_bytes(32));
            // Components checks the revision again under its lock and verifies the downloaded ZIP.
            $this->components->update($item['code'], $item['revision']);
            $state['done']++;
            $state['status'] = $last ? 'done' : 'running';
            $state['token'] = $next;
        } catch (\Throwable $error) {
            $state['status'] = 'failed';
            $state['error'] = Activity::reason($error);
        }
        return $state;
    }
}
