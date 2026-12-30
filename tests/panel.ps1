param([switch]$Mysql,[switch]$Live)
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
$p=$env:OCN_PROJECT
if($p -notmatch '^ocn-updater-213\d\d-[a-f0-9]{8}$'){throw 'Use docker/ports.php updater temp vanilla'}
Set-Location "$PSScriptRoot/../../backup/tests"

$env:ACCEPT_CORE=$env:ACCEPT_CASE='stock'
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.4.29'
if($Mysql){$env:ACCEPT_DB='mysql:8.4';$env:ACCEPT_PHP='8.5.14'}
$env:ACCEPT_RUN=$p
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:UPDATER_ROOT=(Resolve-Path "$PSScriptRoot/..").Path
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f',"$PSScriptRoot/backup160.yaml",'-f',"$PSScriptRoot/panel.yaml")
if($Live){
 $env:PANEL_ZIP_SHA=((Get-Content "$PSScriptRoot/../dist/1.5.0/ocn_updater.ocmod.zip.sha256" -Raw).Trim() -split '\s+')[0]
 $dc+=@('-f',"$PSScriptRoot/panel-live.yaml")
}
function Get-Resources {
 foreach($kind in 'container','volume','network'){docker $kind ls -q --filter "label=com.docker.compose.project=$p" $(if($kind -eq 'container'){'--all'})}
}
if(Get-Resources){throw 'Occupied'}
function Invoke-PanelCheck([string]$State) {
 docker @dc exec -T --user www-data shop php /opt/panel.php $State
}
function Invoke-BackupWorker {
 param([string]$Mode='good')
 $source=if($Live){'OCN_LIVE=1'}elseif($Mysql){"OCN_TEST_FEED=$Mode"}else{'OCN_BACKUP_INSTALL_ZIP=/opt/new.zip'}
 $options=if($Mysql -and !$Live){@('-d','auto_prepend_file=/opt/panel-feed.php')}else{@()}
 docker @dc exec -T --user www-data -w /var/www/html/admin -e OCN_BACKUP_INSTALL_OFFLINE=1 -e $source -e OCN_RESTORE_DATABASE=rehearsal170 -e OCN_RESTORE_DIR=/tmp/restore170 shop php @options ../extension/ocn_updater/system/library/backup_worker.php --process-confirmed-backup
}
try {
 docker @dc up -d --pull never --wait --wait-timeout 150 shop
 docker @dc exec -T --user www-data shop php -d memory_limit=512M /opt/transition.php setup
 Invoke-PanelCheck setup
 $cases=@('disabled','files','commit','success')
 if($Mysql -and !$Live){$cases=@('bad')+$cases}
 foreach ($stage in $cases) {
  Invoke-BackupWorker
  Invoke-PanelCheck ready
  docker @dc run --rm --no-deps browser node /opt/panel.cjs ready $(if($stage -eq 'files'){'guards'}else{'submit'})
  Invoke-PanelCheck queued
  if($stage -in 'disabled','bad'){
   if($stage -eq 'disabled'){Invoke-PanelCheck disable}
   $PSNativeCommandUseErrorActionPreference=$false
   Invoke-BackupWorker $stage
   $rc=$LASTEXITCODE
   $PSNativeCommandUseErrorActionPreference=$true
   if ($rc -ne 1){throw "Expected $stage to block the worker"}
   Invoke-PanelCheck failed
   if($stage -eq 'disabled'){Invoke-PanelCheck enable}
   Write-Output "PASS blocked $stage after submission"
  } elseif($stage -eq 'success'){
   Invoke-BackupWorker
   Invoke-PanelCheck done
   docker @dc run --rm --no-deps browser node /opt/panel.cjs done
  } else {
   $PSNativeCommandUseErrorActionPreference=$false
   $feed=if($Mysql -and !$Live){@('-e','OCN_TEST_FEED=good')}else{@()}
   $options=if($Mysql -and !$Live){@('-d','auto_prepend_file=/opt/panel-feed.php')}else{@()}
   docker @dc exec -T --user www-data -e OCN_PANEL_TEST=1 @feed shop php @options /opt/transition.php $stage
   $rc=$LASTEXITCODE
   $PSNativeCommandUseErrorActionPreference=$true
   if ($rc -ne $(if($stage -eq 'files'){73}else{74})){throw "Interruption $stage exit $rc"}
   Write-Output "Interrupted $stage exit $rc"
   Invoke-BackupWorker
   Invoke-PanelCheck recover
   docker @dc run --rm --no-deps browser node /opt/panel.cjs recover
   Invoke-BackupWorker
   Invoke-PanelCheck restored
  }
 }
} finally {
 docker @dc down -v
 if(Get-Resources){throw 'Cleanup'}
 Write-Output "Clean $p"
}
