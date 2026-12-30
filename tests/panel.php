<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || __FILE__!=='/opt/panel.php' || getenv('ACCEPT_CASE')!=='stock'
    || !is_file('/core.tar') || getenv('OCN_BACKUP_DIR')!=='/var/www/vault') exit(2);
chdir('/var/www/html');
require 'admin/config.php';
$db = new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$module = DIR_EXTENSION.'ocn_updater';
if (in_array($argv[1],['disable','enable'],true)) {
    $status = (int)($argv[1]==='enable');
    $db->query("UPDATE oc_user SET status=$status WHERE username='admin'");
    exit;
}
if ($argv[1]==='setup') {
    $live = getenv('PANEL_ZIP_SHA');
    $version = $live ? '1.5.0' : '1.4.0';
    if ($live) {
        $zip = new ZipArchive();
        if (is_dir($module) || !hash_equals($live,hash_file('sha256','/opt/release.zip'))
            || $zip->open('/opt/release.zip')!==true || !$zip->extractTo($module)
            || json_decode(file_get_contents("$module/install.json"),true)['version']!==$version) exit(7);
        echo "Updater $version ZIP $live\n";
    } else {
        if (is_dir($module) || hash_file('sha256','/opt/base.zip')!=='95c1f2ecdbebee8249f5a48ddf01e9b75224d42b341e13ab2d0217ab391087bf') exit(3);
        $zip = new ZipArchive();
        if ($zip->open('/opt/base.zip')!==true || !$zip->extractTo($module)) exit(4);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/opt/source',FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $module.substr($file->getPathname(),strlen('/opt/source'));
            if (!is_dir(dirname($path))) mkdir(dirname($path),0755,true);
            if (!copy($file->getPathname(),$path)) exit(5);
        }
    }
    $db->query("INSERT INTO oc_setting SET store_id=0,code='other_updater',`key`='other_updater_status',value='1',serialized=0");
    $db->query("INSERT INTO oc_extension SET extension='ocn_updater',type='other',code='updater'");
    $db->query("INSERT INTO oc_extension_install SET name='Updater',code='ocn_updater',description='test',version='$version',author='OCN',link='',status=1,date_added=NOW()");
    require "$module/system/library/backup_panel.php";
    foreach (['admin','observer'] as $user) {
        $id = (int)$db->query("SELECT user_group_id FROM oc_user WHERE username='$user'")->fetch_row()[0];
        $rights = json_decode($db->query("SELECT permission FROM oc_user_group WHERE user_group_id=$id")->fetch_row()[0],true);
        $rights['access'] = array_merge($rights['access'],OcnUpdater\BackupPanel::ACCESS);
        $rights['modify'] = array_merge($rights['modify'],OcnUpdater\BackupPanel::MODIFY);
        if ($user==='observer') $rights['modify'] = array_values(array_diff($rights['modify'],['extension/ocn_backup/permission/restore']));
        $db->query("UPDATE oc_user_group SET permission='".$db->real_escape_string(json_encode($rights))."' WHERE user_group_id=$id");
    }
    exit;
}
$payload = $db->query("SELECT payload FROM oc_ocn_snapshots WHERE slot='panel'")->fetch_row()[0];
if (json_decode($payload,true)['state']!==$argv[1]) throw new LogicException('unexpected state');
if (in_array($argv[1],['restored','done'],true)) {
    $success = $argv[1]==='done';
    $version = $success?'1.7.0':'1.6.0';
    $archive = DIR_STORAGE.'marketplace/ocn_backup.ocmod.zip';
    $registry = serialize([$db->query("SELECT * FROM oc_extension_install WHERE code='ocn_backup'")->fetch_all(MYSQLI_ASSOC),
        $db->query('SELECT * FROM oc_extension_path ORDER BY extension_path_id')->fetch_all(MYSQLI_ASSOC)]);
    if (!$success && !hash_equals(file_get_contents('/tmp/reg'),$registry)) throw new LogicException('path IDs');
    if ($db->query("SELECT version FROM oc_extension_install WHERE code='ocn_backup'")->fetch_row()[0]!==$version
        || hash_file('sha256',$archive)!==hash_file('sha256',$success?'/opt/new.zip':'/opt/old.zip')
        || $db->query("SELECT code FROM oc_ocn_snapshots WHERE slot='pending'")->num_rows) throw new LogicException('registry');
    require "$module/system/library/components.php";
    OcnUpdater\Tree::verify('ocn_backup',new OcnUpdater\Package($archive,'ocn_backup',$version));
    [$point,$digest,$before,$schedule] = json_decode(file_get_contents('/tmp/point'),true);
    if (hash_file('sha256','/var/www/vault/.schedule.json')!==$schedule
        || hash_file('sha256',"/var/www/vault/$point/manifest.json")!==$digest) throw new LogicException('vault');
    if ($success) {
        require DIR_EXTENSION.'ocn_backup/system/library/files.php';
        $meta = json_decode(file_get_contents("/var/www/vault/$point/manifest.json"),true);
        foreach ($before as $table=>$signature) {
            if (!preg_match('/^oc_[a-z0-9_]+$/iD',$table)) exit(6);
            $rows = [];
            foreach ($db->query("SELECT * FROM rehearsal170.`$table`") as $row) $rows[]=hash('sha256',serialize($row));
            sort($rows,SORT_STRING);
            if ([count($rows),hash('sha256',implode('',$rows))]!==$signature) throw new LogicException($table);
        }
        $count = 0;
        foreach (OcnBackup\Files::entries("/var/www/vault/$point",$meta['files']) as $path=>$entry) {
            if (hash_file('sha256',"/tmp/restore170/$path")!==$entry['sha256']) throw new LogicException('file');
            $count++;
        }
        if ($count!==$meta['files']['count']) exit(7);
        echo count($before),' tables ',array_sum(array_column($before,0))," rows $count files\n";
    }
    echo "PASS $version package registration archive schedule and journal\n";
}
