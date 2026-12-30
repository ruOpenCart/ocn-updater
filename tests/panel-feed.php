<?php
declare(strict_types=1);

namespace OcnUpdater;

if (__FILE__!=='/opt/panel-feed.php' || PHP_SAPI!=='cli' || !getenv('OCN_TEST_FEED') || !is_file('/core.tar')) exit(2);
require '/opt/guard.php';

// Replace the network only. The real catalogue, GitHub and ZIP checks still run.
function curl_init(string $url): object {
    $repo = 'https://github.com/ruOpenCart/ocn-backup/releases';
    $asset = "$repo/download/v1.7.0/ocn_backup.ocmod.zip";
    $hash = Components::BACKUP_170;
    $packages = array_fill_keys((new Github())->sources(),['error'=>'missing']);
    $packages['ocn_backup'] = ['version'=>'1.7.0','url'=>"$repo/tag/v1.7.0",'asset'=>$asset,'sha256'=>$hash];
    $body = match ($url) {
        'https://opencart.name/updates/v1.json'=>json_encode(['format'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'packages'=>$packages]),
        'https://api.github.com/repos/ruOpenCart/ocn-backup/releases/latest'=>json_encode([
            'tag_name'=>'v1.7.0','draft'=>false,'prerelease'=>false,'assets'=>[[
                'name'=>'ocn_backup.ocmod.zip','browser_download_url'=>$asset,'state'=>'uploaded',
                'size'=>filesize('/opt/new.zip'),'digest'=>'sha256:'.(getenv('OCN_TEST_FEED')==='bad'?str_repeat('0',64):$hash)
            ]]
        ]),
        $asset=>file_get_contents('/opt/new.zip')
    };
    return (object)['body'=>$body];
}
function curl_setopt_array(object $ch,array $options): bool {
    $ch->write=$options[CURLOPT_WRITEFUNCTION];
    return true;
}
function curl_getinfo(object $ch,int $key): int {return 200;}
function curl_exec(object $ch): bool {return ($ch->write)($ch,$ch->body)===strlen($ch->body);}
