<?php
declare(strict_types=1);

// Run only from the store's admin directory, using the same PHP guard as the shop.
if (PHP_SAPI!=='cli' || $argc!==2 || $argv[1]!=='--process-confirmed-backup'
    || getenv('OCN_BACKUP_INSTALL_OFFLINE')!=='1') exit(2);
umask(0077);
ini_set('display_errors','0');
try {
    require getcwd().'/config.php';
    if (realpath(DIR_APPLICATION)!==getcwd() || !defined('DIR_CATALOG') || DB_DRIVER!=='mysqli'
        || realpath(DIR_EXTENSION.'ocn_updater/system/library')!==__DIR__) exit(2);
    if (!preg_match("~define\\('VERSION', '([0-9.]+)'\\);~",file_get_contents('index.php'),$match)) exit(2);
    define('VERSION',$match[1]);
    require DIR_SYSTEM.'library/db.php';
    require DIR_SYSTEM.'library/db/mysqli.php';
    require __DIR__.'/backup_panel.php';
    $db = new \Opencart\System\Library\DB(DB_DRIVER,DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(string)DB_PORT,
        defined('DB_SSL_KEY') ? DB_SSL_KEY : '',defined('DB_SSL_CERT') ? DB_SSL_CERT : '',defined('DB_SSL_CA') ? DB_SSL_CA : '');
    (new \OcnUpdater\BackupPanel($db))->tick();
} catch (\Throwable $error) {
    fwrite(STDERR,"Backup worker: operation blocked or failed. Check Updater and the protected restore point.\n");
    exit(1);
}
