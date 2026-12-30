<?php
namespace OcnUpdater;

// The isolated controller fixture has no installed Backup or worker.
final class BackupPanel {
    public const ACCESS = ['extension/ocn_backup/module/backup'];
    public const MODIFY = ['extension/ocn_backup/permission/restore'];
    public function __construct(object $db) {}
    public function view(): array { return []; }
}
