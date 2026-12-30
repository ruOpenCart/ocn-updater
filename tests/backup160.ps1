param([switch]$Mysql)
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
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f',"$PSScriptRoot/backup160.yaml")
function Get-Resources {
 foreach($kind in 'container','volume','network'){docker $kind ls -q --filter "label=com.docker.compose.project=$p" $(if($kind -eq 'container'){'--all'})}
}
if(Get-Resources){throw 'Occupied'}
try {
 docker @dc up -d --pull never --wait --wait-timeout 120 shop
 foreach($step in 'setup','guards','files','recover','commit','recover','fail','success'){
  $expected=switch($step){'files'{73} 'commit'{74} default{0}}
  $PSNativeCommandUseErrorActionPreference=$false
  docker @dc exec -T --user www-data shop php -d memory_limit=512M /opt/transition.php $step
  $rc=$LASTEXITCODE
  $PSNativeCommandUseErrorActionPreference=$true
  if($rc -ne $expected){throw "$step returned $rc instead of $expected"}
  Write-Output "$step exit $rc"
 }
} finally {
 docker @dc down -v
 if(Get-Resources){throw 'Cleanup'}
 Write-Output "Clean $p"
}
