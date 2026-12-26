#Requires -Version 7.4
param([ValidateSet('8.1.34','8.6.1')][string]$Php='8.1.34',
      [ValidateSet('mariadb:11.4','mysql:8.4.13')][string]$Db='mariadb:11.4', [switch]$Artifacts,
      [ValidatePattern('^1\.\d+\.\d+(-beta\.\d+)?$')][string]$From='1.0.0-beta.22')
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
$project='ocn-self-'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$project,'-f',"$PSScriptRoot/self.yml")
$env:OCN_SELF_PHP="ocn-php:$Php"
$env:OCN_SELF_DB=$Db
$env:OCN_SELF_PASSWORD=[guid]::NewGuid().ToString('N')
try {
    docker @dc up --wait -d db
    if ($Artifacts) {
        docker @dc run --rm --no-deps -e OCN_SELF_ARTIFACTS=1 -e "OCN_SELF_FROM=$From" -v "${PSScriptRoot}/../dist:/dist:ro" tester
    } else {
        docker @dc run --rm --no-deps -e "OCN_SELF_FROM=$From" tester
    }
    docker @dc run --rm --no-deps tester php /tests/components.php
    docker @dc run --rm --no-deps tester php /tests/package.php
} finally {
    try {
        docker @dc down -v
        $label="label=com.docker.compose.project=$project"
        if ((docker ps -a -q --filter $label) -or (docker network ls -q --filter $label)) { throw "Unclean project $project" }
        Write-Output "Cleaned $project"
    } finally {
        Remove-Item Env:OCN_SELF_PASSWORD,Env:OCN_SELF_DB,Env:OCN_SELF_PHP
    }
}
