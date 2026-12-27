# Run in a checkout of the RE fork with the public RE2 ZIP, Docker, PHP CLI, Chrome and Playwright.
param([ValidateSet('1.0.0','1.1.0')][string]$From='1.0.0')
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
$project='re-xml3-'+[guid]::NewGuid().ToString('N').Substring(0,8)
$label="label=com.docker.compose.project=$project"
$work="ocn/updater/dist/$project"
Push-Location "$PSScriptRoot/../../.."
try {
    if ((Test-Path "ocn/re/build/$project") -or (Test-Path $work) -or (docker ps -aq --filter $label) -or
        (docker network ls -q --filter $label) -or (docker volume ls -q --filter $label) -or
        ([Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port |
            Where-Object {$_ -in 4496,4497})) { throw 'Need free ports 4496,4497 and an isolated project' }
    $archive='ocn/re/dist/opencart-4.1.0.4.RE2.zip'
    if ((Get-FileHash $archive).Hash -ne '1f8bd9aaee72a4c674d271fa3da59c932e4f63d333907e6fc6113b5825d41bee') {
        throw 'Need the public RE2 ZIP'
    }
    New-Item -ItemType Directory -Path $work | Out-Null
    try {
        foreach ($v in '1.0.0','1.1.0','1.2.0') {
            curl.exe -fsSL "https://github.com/ruOpenCart/theme-ai-simple/releases/download/v$v/ocn_theme_ai_simple.ocmod.zip" -o "$work/$v.zip"
        }
        php -d extension=zip ocn/re/install-test.php $archive --language=ru-ru '--copy=ocn_admin,ocn_updater' '--install=ocn_admin,ocn_updater' --php=8.1.34 --db=mariadb:11.4 --name=$project --port=4496 --keep
        node ocn/updater/tests/ocmod-live.cjs $project $From
    } finally {
        docker compose -p $project -f ocn/re/install-test/compose.yml down -v
        if ((docker ps -aq --filter $label) -or (docker network ls -q --filter $label) -or (docker volume ls -q --filter $label)) {
            throw "Resources remain for $project"
        }
    }
} finally { Pop-Location }
