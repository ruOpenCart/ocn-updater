<?php
declare(strict_types=1);

// Internal CLI worker. The caller holds Updater's DB lock until this process exits.
if (PHP_SAPI !== 'cli' || getenv('OCN_BACKUP_INSTALL_OFFLINE') !== '1' || $argc !== 3
    || !preg_match('/^[a-f0-9]{32}$/D',$argv[1]) || !preg_match('/^[a-f0-9]{64}$/D',$argv[2])) exit(2);
umask(0077);
ini_set('display_errors', '0');
try {
    require getcwd().'/config.php';
    if (realpath(DIR_APPLICATION) !== getcwd() || !defined('DIR_CATALOG')) exit(2);
    $root = dirname(rtrim(DIR_EXTENSION,'/'));
    $module = DIR_EXTENSION.'ocn_backup/';
    require_once __DIR__.'/package.php';
    require_once __DIR__.'/tree.php';
    $zip = \OcnUpdater\Tree::archive('ocn_backup');
    if (hash_file('sha256',$zip) !== 'eb87ec3f3c5364c6e0562750d348fd38c5d325070e0436bd049349b6ac89e7f2') exit(3);
    \OcnUpdater\Tree::verify('ocn_backup',new \OcnUpdater\Package($zip,'ocn_backup','1.7.0'));
    require_once $module.'system/library/schedule.php';
    $reader = \OcnBackup\Runtime::open($root,DB_HOSTNAME,(int)DB_PORT,getenv('OCN_RESTORE_USER'),
        getenv('OCN_RESTORE_PASSWORD'),getenv('OCN_RESTORE_DATABASE'),DB_PREFIX);
    $reader->restore($argv[1],$argv[2],DB_DATABASE);
    $reader->whileIdle(static function () use ($reader,$argv) {
        $reader->assertTestedPoint($argv[1],$argv[2]);
        (new \OcnBackup\Schedule($reader))->status();
    });
    echo $argv[2];
} catch (\Throwable) {
    exit(4);
}
