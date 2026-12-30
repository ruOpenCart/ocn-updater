<?php
declare(strict_types=1);

namespace OcnUpdater;

// Offline transport: the production code still configures cURL, validates each hop and streams chunks.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/ocn_updater.ocmod/system/library/github.php';

function check(bool $ok, string $message): void {
    if (!$ok) throw new \LogicException($message);
}

function fails(string $reason, callable $test): void {
    try {
        $test();
    } catch (\RuntimeException $error) {
        check($error->getMessage() === $reason, 'Unexpected error: ' . $error->getMessage());
        return;
    }
    throw new \LogicException('Expected ' . $reason);
}

function curl_init(string $url): object {
    global $queue;
    check((bool)$queue, 'Unexpected request');
    $response = array_shift($queue);
    check($response[0] === $url, 'Unexpected source');
    return (object)['status' => $response[1], 'data' => $response[2] ?? '', 'headers'=>$response[4] ?? [], 'location' => $response[3] ?? ''];
}

function curl_setopt_array(object $ch, array $options): bool {
    check($options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_SSL_VERIFYPEER] &&
        $options[CURLOPT_SSL_VERIFYHOST] === 2, 'Unsafe cURL settings');
    foreach ($ch->headers as $line) ($options[CURLOPT_HEADERFUNCTION])($ch, $line);
    $GLOBALS['sentHeaders'] = $options[CURLOPT_HTTPHEADER];
    $ch->callback = $options[CURLOPT_WRITEFUNCTION];
    return true;
}

function curl_getinfo(object $ch, int $key): int|string {
    return match ($key) {
        CURLINFO_HTTP_CODE => $ch->status,
        CURLINFO_REDIRECT_URL => $ch->location
    };
}

function curl_exec(object $ch): bool {
    foreach ((array)$ch->data as $chunk) {
        if (($ch->callback)($ch, $chunk) !== strlen($chunk)) return false;
    }
    return $ch->status !== 0;
}

$github = new Github();
$codes = $github->codes();
check(count(array_unique($codes)) === 40 && count($codes) === 40, 'Expected 40 components');
check(count(array_unique($github->sources())) === 41 && count($github->sources()) === 41, 'Expected 41 sources including Backup');
check(!array_diff(['ocn_bundles','ocn_gifts','ocn_price_drop','ocn_recent','ocn_related',
    'ocn_callback','ocn_contacts','ocn_stories','ocn_timer'], $codes), 'Missing storefront component');
check(!array_diff(['ocn_translate','ocn_activity','ocn_trash'], $codes), 'Missing RE5 component');
$manifest = dirname(__DIR__, 2) . '/re/release.json';
if (is_file($manifest)) {
    $expected = [];
    $packages = json_decode(file_get_contents($manifest), true, 64, JSON_THROW_ON_ERROR)['packages'];
    foreach ($packages as $item) {
        if (($item['prerelease'] ?? false) === true) {
            check(str_contains($item['version'], '-'), 'Stable package marked as prerelease');
            continue;
        }
        $expected[] = $item['code'];
    }
    check(!in_array('ocn_backup', $codes, true), 'Backup must stay outside batch updates');
    check(!array_diff($expected, $codes, ['ocn_backup']), 'An RE package is missing');
}
$queue = [];
fails('missing', fn() => (new Github())->direct('ocn_other'));
fails('missing', fn() => (new Github())->direct('../opencart'));
$zip = "PK\x03\x04" . 'archive';
$digest = hash('sha256', $zip);
foreach (['ocn_backup', ...$codes] as $code) {
    $repo = match ($code) {
        're' => 'opencart',
        'ocn_language_russian' => 'opencart-language-russian-4',
        'ocn_theme_ai_simple' => 'theme-ai-simple',
        default => str_replace('_', '-', $code)
    };
    $tag = match ($code) {
        're' => '4.1.0.4.RE1',
        'ocn_language_russian' => '4.1.0.4.RE11',
        default => 'v1.0.0'
    };
    $api = "https://api.github.com/repos/ruOpenCart/$repo/releases/latest";
    $name = $code === 're' ? "opencart-$tag.zip" : "$code.ocmod.zip";
    $asset = "https://github.com/ruOpenCart/$repo/releases/download/$tag/$name";
    $metadata = ['name' => $name, 'state' => 'uploaded', 'size' => strlen($zip),
        'digest' => 'sha256:' . $digest, 'browser_download_url' => $asset];
    $release = ['draft' => false, 'prerelease' => false, 'tag_name' => $tag,
        'assets' => [['name' => 'ocn_language_russian.install.zip'], $metadata]];
    $queue[] = [$api, 200, json_encode($release)];
    $result = (new Github())->direct($code);
    check($result === ['version' => ltrim($tag, 'v'), 'url' => "https://github.com/ruOpenCart/$repo/releases/tag/$tag",
        'asset' => $asset, 'sha256' => $digest], 'Wrong release for ' . $code);
    $catalog[$code] = $result;
    if ($code === 'ocn_admin') {
        foreach (['1.0.0', 'v01.0.0', 'v1.0.0-beta.1', 'v1.0.0+foo', 'v1.0.0/../bad'] as $badTag) {
            $queue[] = [$api, 200, json_encode(['tag_name' => $badTag] + $release)];
            fails('missing', fn() => (new Github())->direct($code));
        }
    }
}
foreach ([['draft' => true], ['prerelease' => true], ['assets' => []], ['tag_name' => 'v4.1.0.4.RE1']] as $change) {
    $queue[] = [$api, 200, json_encode($change + $release)];
    fails('missing', fn() => (new Github())->direct('re'));
}
foreach ([['size' => 67108865], ['digest' => null], ['digest' => 'md5:' . $digest], ['browser_download_url' => 'https://other.test/']] as $change) {
    $queue[] = [$api, 200, json_encode(['assets' => [$change + $metadata]] + $release)];
    fails('unverified', fn() => (new Github())->direct('re'));
}
foreach ([0 => 'network', 404 => 'missing', 503 => 'network', 302 => 'unverified', 200 => 'network'] as $status => $reason) {
    $queue[] = [$api, $status, 'bad JSON'];
    fails($reason, fn() => (new Github())->direct('re'));
}
foreach ([403, 429] as $status) {
    $limited = new Github();
    $queue[] = [$api, $status, '', '', ['X-RateLimit-Remaining: 0', 'X-RateLimit-Reset: 2000000000']];
    fails('rate_limit', fn() => $limited->direct('re'));
    check($limited->retryAt() === 2000000000, 'Rate limit reset');
    fails('rate_limit', fn() => $limited->direct('ocn_admin'));
}

$queue[] = [$api, 403];
fails('forbidden', fn() => (new Github())->direct('re'));
$queue[] = [$api, 429, '', '', ['retry-after: 120']];
$client = new Github();
$now = time();
fails('rate_limit', fn() => $client->direct('re'));
check($client->retryAt() >= $now + 120, 'Retry-After ignored');
$endpoint = 'https://opencart.name/updates/v1.json';
$document = ['format'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'packages'=>$catalog];
$queue[] = [$endpoint, 200, json_encode($document)];
foreach ($github->sources() as $key) check($github->latest($key) === $catalog[$key], 'Single request');
foreach (['url','version','sha256','timestamp','absent'] as $key) {
    $bad = $document;
    if ($key === 'timestamp') $bad['generated_at'] = '2020-01-01T00:00:00Z';
    elseif ($key === 'absent') unset($bad['packages']['ocn_admin']);
    else $bad['packages']['ocn_admin'][$key] = 'invalid';
    $queue[] = [$endpoint, 200, json_encode($bad)];
    try { (new Github())->catalog(); throw new \LogicException('Bad catalog accepted'); }
    catch (\RuntimeException $error) { check(!$queue, 'Catalog was fetched'); }
}
$path = tempnam(sys_get_temp_dir(), 'ocn-test-');
$redirect = 'https://release-assets.githubusercontent.com/github-production-release-asset/123/abc?x=1';
try {
    foreach (['asset', 'url', 'sha256'] as $field) {
        fails('unverified', fn() => (new Github())->download('re', [$field => ''] + $result, $path));
    }
    $queue[] = [$api, 200, json_encode($release)];
    fails('unverified', fn() => (new Github())->download('re', ['sha256'=>str_repeat('b',64)] + $result, $path));
    foreach (['http://objects.githubusercontent.com/a', 'https://release-assets.githubusercontent.com.invalid/a',
        'https://objects.githubusercontent.com@other.test/path', 'https://localhost/a', 'file:///tmp/foo'] as $url) {
        $queue[] = [$api, 200, json_encode($release)];
    $queue[] = [$asset, 302, '', $url];
        fails('unverified', fn() => (new Github())->download('re', $result, $path));
    }
    $queue[] = [$api, 200, json_encode($release)];
    $queue[] = [$asset, 200, $zip . 'extra'];
    fails('unverified', fn() => (new Github())->download('re', $result, $path));
    check(file_get_contents($path) === '', 'Bad archive retained');
    $queue[] = [$api, 200, json_encode($release)];
    $queue[] = [$asset, 302, 'Ignore redirect body', $redirect];
    $queue[] = [$redirect, 200, str_split($zip, 3)];
    (new Github())->download('re', $result, $path);
    fails('unverified', fn() => (new Github())->download('re', $result, $path));
    check(file_get_contents($path) === $zip, 'Wrong archive');
    check(!$queue, 'Unconsumed responses');
} finally {
    unlink($path);
}
$v2 = 'https://opencart.name/updates/v2.json';
$code = 'ocn_exchange';
$entry = function(string $version, ?array $from) use ($catalog, $code) {
    $row = $catalog[$code];
    foreach (['url','asset','version'] as $key) $row[$key] = str_replace('1.0.0', $version, $row[$key]);
    return $row + ['tag'=>'v'.$version, 'from'=>$from];
};
$latest = $entry('1.4.0',['1.3.0']);
$via = $entry('1.3.0',['1.2.0']);
$index = ['format'=>2,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'packages'=>[$code=>[$latest,$via]]];
$load = function(array $index) use (&$queue,$v2,$github,$code,$latest) {
    $queue[] = [$v2,200,json_encode($index)];
    return (new Github())->path($code,'1.2.0',$latest);
};
$route = $load($index);
check(array_column($route,'version')===['1.3.0','1.4.0'],'Exchange bridge');
$bad = $index;
$bad['packages'][$code][1]['php']='99.0';
fails('incompatible',fn()=>$load($bad));
foreach ([[$latest], [$latest,$entry('1.3.0',['1.4.0'])], [$latest,$entry('1.3.0',null)]] as $list) {
    $bad = $index;
    $bad['packages'][$code]=$list;
    fails('incompatible',fn()=>$load($bad));
}
foreach (['url','asset','sha256','tag'] as $k) {
    $bad=$index;
    $bad['packages'][$code][1][$k]='bad';
    fails('unverified',fn()=>$load($bad));
}
$bad=$index;
$bad['packages'][$code][0]['sha256']=str_repeat('b',64);
fails('unverified',fn()=>$load($bad));
$bad=$index;
$bad['generated_at']='2020-01-01T00:00:00Z';
fails('unverified',fn()=>$load($bad));
$queue[]=[$v2,404];
fails('missing',fn()=>(new Github())->path($code,'1.2.0',$latest));
$tagApi='https://api.github.com/repos/ruOpenCart/ocn-exchange/releases/tags/v1.3.0';
$queue[]=[$tagApi,200,json_encode($release)];
fails('missing',fn()=>(new Github())->direct($code,'1.3.0'));
$release['tag_name']='v1.3.0';
$release['assets']=[['name'=>'ocn_exchange.ocmod.zip','browser_download_url'=>$via['asset']]+$metadata];
$queue[]=[$tagApi,200,json_encode($release)];
$queue[]=[$via['asset'],200,$zip];
$tmp=tempnam(sys_get_temp_dir(),'ocn-tag-');
try {
    (new Github())->download($code,$route[0],$tmp,true);
    check(!$queue && file_get_contents($tmp)===$zip,'Pinned tag ZIP');
} finally { unlink($tmp); }
define('DIR_CACHE', __DIR__ . '/ocn-etag-' . bin2hex(random_bytes(8)) . '/');
mkdir(DIR_CACHE);
try {
    $client = new Github();
    $queue[]=[$tagApi,200,json_encode($release),'',['ETag: W/"release"']];
    $first = $client->direct($code,'1.3.0');
    check($first === $client->direct($code,'1.3.0'), 'Duplicate request');
    $queue[]=[$tagApi,304];
    check($first === (new Github())->direct($code,'1.3.0'), 'Invalid 304 result');
    check(in_array('If-None-Match: W/"release"', $sentHeaders, true), 'Validator missing');
    foreach ([403=>'forbidden', 429=>'rate_limit', 0=>'network'] as $status=>$reason) {
        $queue[]=[$tagApi,$status];
        fails($reason, fn()=>(new Github())->direct($code,'1.3.0'));
    }
    $queue[]=[$api,304];
    fails('network',fn()=>(new Github())->direct('re'));
    check(!$queue, 'Missing transport verification');
} finally {
    foreach (glob(DIR_CACHE . '*.json') as $path) unlink($path);
    rmdir(DIR_CACHE);
}
echo "OK: v1 and v2, Exchange route, missing bridges, independent GitHub checks, stable releases, rate limits, redirects and verified ZIP staging\n";
