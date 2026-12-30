# php docker/ports.php updater temp re -- pwsh -NoProfile -File ocn/updater/tests/re6-live.ps1
param([string]$Commit = '', [switch]$Re5Recovery)
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$project = $env:OCN_PROJECT
if ($project -notmatch '^ocn-updater-21350-[a-f0-9]{8}$' -or $env:OCN_HTTP_PORT -ne '21350') {
    throw 'Use the locked updater temp re profile'
}
if ($Commit -and $Commit -notmatch '^[a-f0-9]{7,40}$') { throw 'Expected the reviewed core commit' }

$label = "label=com.docker.compose.project=$project"
$parent = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../../re/build'))
$work = Join-Path $parent $project
$compose = @('-p', $project, '-f', 'ocn/re/install-test/compose.yml', '-f', 'ocn/re/tests/stage3.yml')
$settings = @{
    RE_TEST_PHP = '8.1.34'
    RE_TEST_DB_IMAGE = 'mariadb:11.4'
    RE_TEST_PORT = '21350'
    RE_TEST_DB_PORT = '21351'
    RE_TEST_DIR = $work
}

function Assert-ProjectEmpty {
    if ((docker ps -aq --filter $label) -or (docker network ls -q --filter $label) -or (docker volume ls -q --filter $label)) {
        throw "Unexpected Docker resources for $project"
    }
}

Push-Location "$PSScriptRoot/../../.."
try {
    $base = 'ocn/re/dist/opencart-4.1.0.4.RE5.zip'
    $updater = "$PSScriptRoot/../dist/1.5.0/ocn_updater.ocmod.zip"
    $baseHash = 'c15b41e79541ed8e574226a4a732983eac4b6e6b1dc7d316481f15ee3dc3734b'
    $version = '1.5.0'
    if ($Re5Recovery) {
        $base = 'ocn/re/dist/opencart-4.1.0.4.RE4.zip'
        $baseHash = '8297ce04946ceb3bacc5a83c983e8d830cec02c1609d672a4d1b60873e1461ab'
        $version = '1.3.0'
        $updater = 'ocn/updater/dist/1.3.0/ocn_updater.ocmod.zip'
    }
    $expected = (Get-Content -LiteralPath "$updater.sha256" -Raw).Trim().Split(' ')[0]
    if ((Get-FileHash -LiteralPath $updater).Hash -ne $expected -or
        (Get-FileHash -LiteralPath $base).Hash -ne $baseHash) {
        throw 'Unexpected test archives'
    }
    if (Test-Path -LiteralPath $work) { throw 'Need a fresh work directory' }
    Assert-ProjectEmpty
    $saved = @{}
    if (-not $env:NODE_PATH) {
        $settings.NODE_PATH = "$env:USERPROFILE/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules"
    }
    foreach ($name in $settings.Keys) {
        $saved[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
        [Environment]::SetEnvironmentVariable($name, $settings[$name], 'Process')
    }
    try {
        if (!$Re5Recovery) { php -r '$zip=new PharData($argv[1]);$patch=require "phar://".realpath($argv[1])."/system/library/patch6.php";foreach ($patch["files"] as $name=>$item) if (!$argv[2] && hash("sha256",str_replace("\r\n","\n",file_get_contents("upload/".$name)))!==$item["to"]) throw new Exception($name);' $updater "$Commit" }
        node -e "require('playwright')"
        docker image inspect --format '{{.Id}}' "ocn-php:$($settings.RE_TEST_PHP)" $settings.RE_TEST_DB_IMAGE
        $options = @('--language=ru-ru', '--install=ocn_admin,ocn_updater,ocn_seo,ocn_theme_ai_simple',
            "--php=$($settings.RE_TEST_PHP)", "--db=$($settings.RE_TEST_DB_IMAGE)", "--name=$project", '--port=21350', '--keep')
        php -d extension=zip ocn/re/install-test.php $base @options
        $web = "$project-web-1"
        $tar = Join-Path $work 'shop.tar'
        tar.exe -cf $tar -C (Join-Path $work 'upload') .
        docker compose @compose up -d --no-build --no-deps --force-recreate web
        docker cp $tar "$($web):/tmp/shop.tar"
        docker exec $web sh -ec 'tar -xf /tmp/shop.tar -C /var/www/html; rm /tmp/shop.tar; chown -R www-data:www-data /var/www/html'
        docker cp $updater "$($web):/tmp/ocn_updater.ocmod.zip"
        docker exec $web php -r '$zip=new ZipArchive(); if ($zip->open("/tmp/ocn_updater.ocmod.zip",ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true || !$zip->extractTo("extension/ocn_updater")) exit(1);'
        docker exec $web sh -ec 'cp /tmp/ocn_updater.ocmod.zip system/storage/marketplace/ocn_updater.ocmod.zip; chown -R www-data:www-data extension/ocn_updater system/storage/marketplace/ocn_updater.ocmod.zip'
        ('UPDATE oc_extension_install SET version="' + $version + '" WHERE code="ocn_updater";') |
            docker exec -i "$project-db-1" sh -ec 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot opencart'
        if ($Re5Recovery) {
            node ocn/updater/tests/re5-recovery.cjs $project
        } else {
            node "$PSScriptRoot/re6-live.cjs" $project $Commit
        }
    } finally {
        try {
            docker compose @compose down -v
            Assert-ProjectEmpty
            Write-Output "Verified cleanup of containers, networks and volumes for $project"
        } finally {
            foreach ($name in $saved.Keys) { [Environment]::SetEnvironmentVariable($name, $saved[$name], 'Process') }
            if (Test-Path -LiteralPath $work) {
                $target = Get-Item -LiteralPath $work
                if ($target.Parent.FullName -ne $parent -or $target.Name -ne $project -or
                    $target.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
                    throw "Unsafe cleanup path $work"
                }
                Remove-Item -LiteralPath $target.FullName -Recurse -Force
            }
        }
    }
} finally { Pop-Location }
