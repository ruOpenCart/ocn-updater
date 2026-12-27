<?php
declare(strict_types=1);

// Run the verified spare copy, never the half-replaced files in the live extension.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$core = $argc === 2 && $argv[1] === '--tested-backup-and-confirm-core-recovery';
if (!$core && ($argc !== 2 || $argv[1] !== '--tested-backup-and-confirm-recovery')) {
    fwrite(STDERR, <<<'HELP'
Recovery replaces Updater files and its registry. First test on a test store and keep an independent backup.
You use this software at your own risk. The author accepts no liability whatsoever.
Восстановление заменит файлы и регистрацию Updater. Сначала проверьте на тестовом магазине и сохраните независимую копию.
Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности
Run from the store root only after verifying a separate ZIP outside the site and accepting the risks.
Из корня магазина после проверки отдельного ZIP вне сайта и подтверждения рисков выполните
php /trusted/ocn_updater/system/library/recover.php --tested-backup-and-confirm-recovery
For interrupted RE file updates only, run from the admin directory. This restores the old core files and migration records.
Только для прерванного перехода RE запустите из каталога админки. Будут возвращены файлы ядра и записи перехода.
php /trusted/ocn_updater/system/library/recover.php --tested-backup-and-confirm-core-recovery

HELP);
    exit(2);
}
ini_set('display_errors', '0');
try {
    $root = realpath('.');
    if (!$root || !is_file($root . '/config.php') || !is_file($root . '/index.php')
        || str_starts_with(strtolower(__FILE__), strtolower($root . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('invalid location');
    }
    require $root . '/config.php';
    if (DB_DRIVER !== 'mysqli' || realpath($core ? DIR_APPLICATION : DIR_OPENCART) !== $root
        || str_starts_with(strtolower(__FILE__), strtolower(realpath(DIR_OPENCART) . DIRECTORY_SEPARATOR))
        || realpath(DIR_EXTENSION . 'ocn_updater/system/library') === __DIR__) {
        throw new RuntimeException('invalid configuration');
    }
    require DIR_SYSTEM . 'library/db.php';
    require DIR_SYSTEM . 'library/db/mysqli.php';
    require __DIR__ . '/components.php';
    $db = new \Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (string)DB_PORT,
        defined('DB_SSL_KEY') ? DB_SSL_KEY : '', defined('DB_SSL_CERT') ? DB_SSL_CERT : '', defined('DB_SSL_CA') ? DB_SSL_CA : '');
    if ($core) {
        // Read only the two version declarations. Do not bootstrap a half-updated store.
        foreach (['VERSION'=>'index.php', 'OCN_RE_VERSION'=>DIR_SYSTEM.'startup.php'] as $key=>$file) {
            if (!preg_match("~^define\\('$key', '([0-9.RE]+)'\\);~m",file_get_contents($file),$match)) {
                throw new RuntimeException('Unrecognized store');
            }
            define($key,$match[1]);
        }
        require_once __DIR__.'/updater.php';
        $updater = new \OcnUpdater\Updater($db,false);
        $report = $updater->inspect();
        if ($report['state'] !== 'recovery' || !$report['can_rollback']) {
            fwrite(STDERR,"No safe pending RE recovery. Нет доступного прерванного перехода RE.\n");
            exit(3);
        }
        $updater->recoverInterrupted();
        echo "RE restored. Restart PHP workers. RE восстановлена. Перезапустите обработчики PHP.\n";
        exit(0);
    }
    $service = new \OcnUpdater\Components($db);
    $row = array_column($service->listing(), null, 'code')['ocn_updater'] ?? [];
    if (($row['state'] ?? '') !== 'recovery' || !$row['can_restore']) {
        fwrite(STDERR, "No pending self-update. Нет прерванного самообновления.\n");
        exit(3);
    }
    $service->restore('ocn_updater', $row['revision']);
    echo "Updater restored. Restart PHP workers. Updater восстановлен. Перезапустите обработчики PHP.\n";
} catch (Throwable) {
    fwrite(STDERR, "Recovery failed. Check your independent backup. Восстановление не завершено. Проверьте независимую копию.\n");
    exit(1);
}
