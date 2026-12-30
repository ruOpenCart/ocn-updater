<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
const DB_PREFIX = 'qa_';
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/activity.php';

$db = new class {
    public function query(string $sql): object {
        if (!str_contains($sql, 'ORDER BY id DESC LIMIT 50')) throw new RuntimeException('Unbounded report');
        $row = ['created'=>'2026-12-27 10:00:00', 'action'=>'update', 'code'=>'ocn_privacy',
            'old_version'=>'1.0.1', 'new_version'=>'1.0.2', 'error'=>'conflict', 'extra'=>'private'];
        return (object)['rows'=>str_contains($sql, "issue<>''") ? [$row] : [
            $row, array_fill_keys(array_keys($row), 'https://private/admin/?user_token=secret')
        ]];
    }
};
$report = (new OcnUpdater\Activity($db))->diagnostics(
    ['updater'=>'1.3.0','re'=>'4.1.0.4.RE5','domain'=>'private'],
    ['database'=>true, 'modules'=>'private', 'ocmod'=>false, 'files'=>['checked'=>10, 'not_writable'=>'private']]
);
if (count($report['history']) !== 2 || count($report['errors']) !== 1 ||
    $report['errors'][0]['error'] !== 'conflict' || $report['history'][0]['component'] !== 'ocn_privacy' ||
    $report['versions']['re'] !== '4.1.0.4.RE5' || $report['preflight']['ocmod'] !== false ||
    $report['preflight']['modules'] !== null || $report['preflight']['files']['checked'] !== 10 ||
    $report['preflight']['files']['not_writable'] !== null || $report['requirements']['php_8_1'] !== true ||
    str_contains(json_encode($report, JSON_THROW_ON_ERROR), 'private')) {
    throw new RuntimeException('Invalid support report');
}
echo "Diagnostic fields, redaction and limits OK\n";
