$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
if ($env:OCN_COMPONENT -ne 'updater' -or !$env:OCN_PROJECT) { throw 'Use docker/ports.php updater temp vanilla' }
$project=$env:OCN_PROJECT
$dc=@('compose','-p',$project,'-f',"$PSScriptRoot/self.yml")
$env:OCN_SELF_PASSWORD=[guid]::NewGuid().ToString('N')
$fixture=(Resolve-Path "$PSScriptRoot/../../backup/tests/screens/1.7.0-alpha.1/ocn_backup.ocmod.zip").Path
try {
    docker @dc up --wait -d db
    docker @dc run --rm --no-deps -v "${fixture}:/fixture.zip:ro" tester php /tests/backup-install.php
} finally {
    docker @dc down -v
    $label="label=com.docker.compose.project=$project"
    if ((docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) { throw "Unclean project $project" }
    Write-Output "Cleaned $project"
}
