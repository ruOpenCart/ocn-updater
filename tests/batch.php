<?php
// php tests/batch.php. No network, credentials, shop files or persistent database.
declare(strict_types=1);

use OcnUpdater\Batch;
use OcnUpdater\Components;

if (PHP_SAPI !== 'cli') exit;
const DB_PREFIX = 'qa_';
const VERSION = '4.1.0.4';
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/batch.php';

function check(bool $ok, string $test): void {
    if (!$ok) throw new LogicException($test);
}

function rejected(callable $attempt): void {
    try {
        $attempt();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'changed') return;
        throw $e;
    }
    throw new LogicException('Stale or unauthorized batch accepted');
}

// Use the real listing and real revision algorithm, with a read-only DB fixture.
$db = new class {
    public array $versions = [
        'ocn_privacy'=>'1.0.0', 'ocn_theme_ai_simple'=>'1.0.0', 'ocn_language_russian'=>'4.1.0.4.RE11'
    ];
    public array $digests = [];
    public array $backups = [];
    public bool $preview = true;
    public bool $pending = false;

    public function query(string $sql): object {
        $rows = [];
        if (str_contains($sql, 'information_schema.tables')) {
            $rows = [[], []];
        } elseif (str_contains($sql, 'FROM qa_extension_install')) {
            foreach ($this->versions as $code=>$version) {
                $rows[] = compact('code','version') + ['name'=>$code,'extension_install_id'=>count($rows)+1];
            }
        } elseif (str_contains($sql, 'FROM qa_ocn_releases')) {
            foreach ($this->versions as $code=>$from) {
                $meta = ['version'=>$code === 'ocn_language_russian' ? '4.1.0.4.RE13' : '1.0.1',
                    'sha256'=>$this->digests[$code] ?? hash('sha256', $code)];
                if ($this->preview) $meta['preview'] = ['from'=>$from,'hash'=>hash('sha256', $from)];
                $rows[] = ['code'=>$code,'report'=>json_encode($meta, JSON_THROW_ON_ERROR)];
            }
        } elseif (str_contains($sql, 'FROM qa_ocn_snapshots')) {
            if (str_contains($sql, "slot='pending'")) {
                if ($this->pending) $rows[] = ['code'=>'ocn_other'];
            } elseif (!str_contains($sql, 'JSON_EXTRACT')) {
                $rows = array_values($this->backups);
            }
        } else {
            throw new LogicException('Unexpected query');
        }
        return (object)['rows'=>$rows];
    }
};
$service = new class($db) {
    public array $calls = [];
    public string $failure = '';
    public function __construct(public object $db) {}
    public function listing(): array {
        $rows = (new Components($this->db))->listing();
        // Even an erroneously enabled future row must not bypass separate update flows.
        foreach (['re','ocn_backup','ocn_updater'] as $code) {
            $rows[] = ['code'=>$code, 'revision'=>hash('sha256',$code), 'can_update'=>true,
                'state'=>'available','current'=>'1.0.0','latest'=>'1.0.1'];
        }
        return $rows;
    }
    public function update(string $code, string $revision): void {
        $row = array_column($this->listing(), null, 'code')[$code];
        check($row['revision'] === $revision && $row['can_update'], 'Wrong component revision');
        $this->calls[] = $code;
        if ($this->failure !== '') throw new RuntimeException($this->failure);
        $this->db->backups[$code] = ['code'=>$code, 'slot'=>'last', 'previous'=>$row['current']];
        $this->db->versions[$code] = $row['latest'];
    }
};
$batch = new Batch($service);
$available = array_column($service->listing(), 'revision', 'code');
$selected = array_intersect_key($available, $db->versions);
$before = $db->versions;
foreach ([[], [1=>reset($selected)], ['ocn_privacy'=>[]], ['ocn_fake'=>reset($selected)],
          ['ocn_privacy'=>str_repeat('f', 64)]] as $bad) {
    rejected(fn() => $batch->plan($bad));
}
foreach (['re','ocn_backup','ocn_updater'] as $code) {
    rejected(fn() => $batch->plan($selected + [$code=>$available[$code]]));
}
$db->preview = false;
rejected(fn() => $batch->plan(array_intersect_key(array_column($service->listing(),'revision','code'), $selected)));
$db->preview = true;
$plan = $batch->plan($selected);
check($plan['status'] === 'planned' && !$plan['token'] && $plan['done'] === 0, 'Plan already authorized');
check($plan['items'][2]['current'] === '4.1.0.4.RE11' && $plan['items'][2]['latest'] === '4.1.0.4.RE13', 'Version pair');
check($batch->inspect($plan) === $plan['revision'], 'Backup receipt binding');
check($batch->plan(array_reverse($selected))['revision'] !== $plan['revision'], 'Changed order');
check($batch->plan(array_slice($selected, 0, 2))['revision'] !== $plan['revision'], 'Changed scope');
rejected(fn() => $batch->step($plan, ''));
$db->digests['ocn_privacy'] = hash('sha256','replaced while backing up');
rejected(fn() => $batch->inspect($plan));
rejected(fn() => $batch->start($plan));
$db->digests = [];
$running = $batch->start($plan);
rejected(fn() => $batch->start($running));
rejected(fn() => $batch->step($running, ''));
rejected(fn() => $batch->step($running, str_repeat('0',64)));
$expired = array_replace($running, ['expires'=>time()-1]);
check($batch->step($expired, $expired['token'])['status'] === 'failed', 'Expired queue');
$db->pending = true;
check($batch->step($running, $running['token'])['status'] === 'failed', 'Interrupted update ignored');
$db->pending = false;
check(!$service->calls, 'Mutation before preflight');

$first = $batch->step($running, $running['token']);
check($first['done'] === 1 && $first['status'] === 'running' && $first['token'] !== $running['token'], 'First step');
rejected(fn() => $batch->step($first, $running['token']));
$db->digests['ocn_language_russian'] = hash('sha256','last ZIP changed with the same version');
$failed = $batch->step($first, $first['token']);
check($failed['status'] === 'failed' && $failed['error'] === 'changed' && $failed['done'] === 1
    && !$failed['token'] && $service->calls === ['ocn_privacy'], 'Did not stop before second package');
rejected(fn() => $batch->step($failed, $first['token']));
$db->digests = [];
$db->versions = $before;
check($batch->step($first, $first['token'])['status'] === 'failed', 'Earlier rollback ignored');

foreach (['conflict'=>'conflict', 'provider-private-data'=>'failed'] as $failure=>$reason) {
    $db->versions = $before;
    $db->backups = $service->calls = [];
    $state = $batch->start($batch->plan($selected));
    $state = $batch->step($state, $state['token']);
    $service->failure = $failure;
    $state = $batch->step($state, $state['token']);
    check($state['status'] === 'failed' && $state['error'] === $reason && $state['done'] === 1
        && array_keys($db->backups) === ['ocn_privacy'] && count($service->calls) === 2, 'Stop on error');
    $service->failure = '';
}
$db->versions = $before;
$db->backups = $service->calls = [];
$state = $batch->start($batch->plan($selected));
foreach (array_keys($selected) as $i=>$code) {
    // OpenCart sessions are serialized as JSON between requests.
    $state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, 8, JSON_THROW_ON_ERROR);
    $state = $batch->step($state, $state['token']);
    check($state['done'] === $i+1 && $service->calls[$i] === $code && isset($db->backups[$code]), 'Order or checkpoint');
}
check($state['status'] === 'done' && !$state['token'] && !$state['error'], 'Queue did not finish');
rejected(fn() => $batch->step($state, ''));
echo "PASS batch scope, receipt, digest drift, one step per POST, rollback, expiry, stop on failure and completion\n";
