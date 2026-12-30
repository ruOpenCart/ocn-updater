<?php
declare(strict_types=1);
namespace OcnUpdater;

require_once __DIR__.'/components.php';

use RuntimeException as Failure;

/** The web process may approve one short-lived plan. Only the offline CLI may execute it. */
final class BackupPanel {
    public const ACCESS = ['extension/ocn_updater/other/updater','extension/ocn_backup/module/backup'];
    public const MODIFY = ['extension/ocn_updater/other/updater','marketplace/installer',
        'extension/ocn_backup/permission/create','extension/ocn_backup/permission/restore'];
    private const OLD = Components::BACKUP_160;
    private const TARGET = Components::BACKUP_170;
    private string $p = DB_PREFIX;

    public function __construct(private object $db) {}

    private function locked(callable $work): void {
        $name = hash('sha256',DB_DATABASE.':'.$this->p.'backup_panel');
        if ((int)$this->db->query("SELECT GET_LOCK('$name',0) AS ok")->row['ok']!==1) throw new Failure('busy');
        try { $work(); } finally { $this->db->query("SELECT RELEASE_LOCK('$name')"); }
    }

    private function read(): array {
        $r = $this->db->query("SELECT payload,checksum FROM {$this->p}ocn_snapshots WHERE code='ocn_backup' AND slot='panel'")->row;
        if (!$r) return [];
        if (!hash_equals($r['checksum'],hash('sha256',$r['payload']))) throw new Failure('conflict');
        return json_decode($r['payload'],true,8,JSON_THROW_ON_ERROR);
    }

    private function save(string $state,array $details=[]): void {
        $data = ['state'=>$state,'nonce'=>bin2hex(random_bytes(24)),'until'=>time()+300]+$details;
        $raw = json_encode($data,JSON_THROW_ON_ERROR);
        $sha = hash('sha256',$raw);
        $this->db->query("REPLACE INTO {$this->p}ocn_snapshots (code,slot,created,previous,checksum,payload)
            VALUES ('ocn_backup','panel',UTC_TIMESTAMP(),'1.6.0','$sha','".$this->db->escape($raw)."')");
    }

    private function enabled(): bool {
        $values = $this->db->query("SELECT `key`,value FROM {$this->p}setting WHERE store_id=0 AND
            ((code='config' AND `key`='config_maintenance') OR (code='other_updater' AND `key`='other_updater_status'))")->rows;
        return count($values)===2 && count(array_unique(array_column($values,'key')))===2
            && array_column($values,'value')===['1','1'];
    }

    private function authorize(int $uid): void {
        $user = $this->db->query("SELECT g.permission FROM {$this->p}user u JOIN {$this->p}user_group g
            ON u.user_group_id=g.user_group_id WHERE u.user_id=$uid AND u.status=1")->row;
        $rights = json_decode($user['permission']??'[]',true);
        if (!$this->enabled() || array_diff(self::ACCESS,$rights['access']??[])
            || array_diff(self::MODIFY,$rights['modify']??[])) throw new Failure('forbidden');
    }

    public function view(): array {
        $s = $this->read();
        if (!$s) return [];
        $action = match ($s['state']) {'ready'=>'install','recover'=>'recover',default=>''};
        if ($action && (!$this->enabled() || $s['until']<time())) return ['state'=>'offline'];
        if ($s['state']==='queued' && $s['until']<time()) return ['state'=>'expired'];
        return ['state'=>$s['state'],'action'=>$action,'revision'=>$s['nonce'],
            'tested'=>isset($s['tested']) ? gmdate('Y-m-d H:i:s',$s['tested']) : '', 'sha'=>self::TARGET];
    }

    public function request(int $uid,string $action,string $revision): void {
        $this->locked(function () use ($uid,$action,$revision) {
            $this->authorize($uid);
            $s = $this->read();
            $view = $this->view();
            if (!$action || ($view['action']??'')!==$action || !hash_equals($s['nonce'],$revision)) throw new Failure('changed');
            $this->save('queued',['uid'=>$uid,'action'=>$action]+$s);
        });
    }

    private function plan(): array {
        $vault = getenv('OCN_BACKUP_DIR');
        if (!$vault || realpath($vault)!==$vault || (fileperms($vault)&0077)
            || !class_exists(\OcnBackup\Writers::class,false) || !\OcnBackup\Writers::active($vault)) throw new Failure('offline');
        $path = "$vault/.last-restore.json";
        if (!is_file($path) || is_link($path) || filesize($path)>65536) throw new Failure('point');
        $trial = json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        if (($trial['state']??'')!=='passed' || !is_int($trial['at']??null) || $trial['at']>time() || $trial['at']<time()-86400
            || !preg_match('/^[a-f0-9]{32}$/D',$trial['id']??'') || !preg_match('/^[a-f0-9]{64}$/D',$trial['sha256']??'')) {
            throw new Failure('point');
        }
        $row = $this->db->query("SELECT extension_install_id,version FROM {$this->p}extension_install WHERE code='ocn_backup' AND status=1")->rows;
        if (count($row)!==1 || $row[0]['version']!=='1.6.0') throw new Failure('changed');
        $archive = Tree::archive('ocn_backup');
        if (!is_file($archive) || !hash_equals(self::OLD,hash_file('sha256',$archive))) throw new Failure('unverified');
        Tree::verify('ocn_backup',new Package($archive,'ocn_backup','1.6.0'));
        $zip = getenv('OCN_BACKUP_INSTALL_ZIP');
        if ($zip) {
            if (!stream_is_local($zip) || realpath($zip)!==$zip || !is_file($zip) || filesize($zip)>8388608
                || !hash_equals(self::TARGET,hash_file('sha256',$zip))) throw new Failure('unverified');
        } else {
            $this->release(new Github());
        }
        return ['point'=>$trial['id'],'digest'=>$trial['sha256'],'tested'=>$trial['at'],
            'id'=>(int)$row[0]['extension_install_id'],'local'=>(bool)$zip];
    }

    private function release(Github $github): array {
        $release = $github->latest('ocn_backup');
        if ($release['version']!=='1.7.0' || ($release['sha256']??'')!==self::TARGET) throw new Failure('unverified');
        return $release;
    }

    private function install(array $s): void {
        $plan = $this->plan();
        foreach ($plan as $key=>$value) if ($s[$key]!==$value) throw new Failure('changed');
        $zip = getenv('OCN_BACKUP_INSTALL_ZIP');
        $tmp = null;
        try {
            if (!$zip) {
                $github = new Github();
                $release = $this->release($github);
                $tmp = tempnam(sys_get_temp_dir(),'ocn');
                if (!$tmp) throw new Failure('failed');
                $github->download('ocn_backup',$release,$tmp);
                $zip = $tmp;
            }
            $this->authorize($s['uid']);
            if ($s['until']<time()) throw new Failure('expired');
            Tree::verify('ocn_backup',new Package(Tree::archive('ocn_backup'),'ocn_backup','1.6.0'));
            require_once DIR_EXTENSION.'ocn_backup/system/library/runtime.php';
            $engine = \OcnBackup\Runtime::open(dirname(DIR_APPLICATION),DB_HOSTNAME,(int)DB_PORT,
                DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
            (new Components($this->db))->installBackup($engine,'1.6.0',self::OLD,$zip,self::TARGET,'1.7.0',$s['point'],$s['digest']);
        } finally {
            if ($tmp && is_file($tmp)) unlink($tmp);
        }
    }

    private function pending(): string {
        $row = $this->db->query("SELECT checksum,payload FROM {$this->p}ocn_snapshots WHERE code='ocn_backup' AND slot='pending'")->row;
        if (!$row) return '';
        $j = json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
        if (!hash_equals($row['checksum'],hash('sha256',$row['payload'])) || ($j['old_sha']??'')!==self::OLD
            || ($j['sha']??'')!==self::TARGET) throw new Failure('conflict');
        return $row['checksum'];
    }

    public function tick(): void {
        if (PHP_SAPI!=='cli' || getenv('OCN_BACKUP_INSTALL_OFFLINE')!=='1') throw new Failure('offline');
        $this->locked(function () {
            $s = $this->read();
            $pending = $this->pending();
            $state = $s['state']??'';
            if ($state==='queued') {
                try {
                    if ($s['until']<time()) throw new Failure('expired');
                    $this->authorize($s['uid']);
                    $this->save('running',$s);
                    if ($s['action']==='recover') {
                        if (!$pending || !hash_equals($s['journal'],$pending)) throw new Failure('changed');
                        (new Components($this->db))->recoverBackup($s['journal']);
                        $this->save('restored');
                    } else {
                        if ($s['action']!=='install' || $pending) throw new Failure('changed');
                        $this->install($s);
                        $this->save('done');
                    }
                } catch (\Throwable $error) {
                    $this->save('failed');
                    throw $error;
                }
                return;
            }
            if (!$this->enabled()) return;
            if ($pending) {
                if ($state!=='recover' || $s['journal']!==$pending || $s['until']<time()+90) {
                    $this->save('recover',['journal'=>$pending]);
                }
                return;
            }
            if ($state==='done') return;
            if ($state==='running') { $this->save('failed'); return; }
            if ($state==='ready' && $s['until']>=time()+90) return;
            try {
                $this->save('ready',$this->plan());
            } catch (\Throwable $e) {
                $this->save($e->getMessage()==='unverified' ? 'unverified' : 'blocked');
                throw $e;
            }
        });
    }
}
