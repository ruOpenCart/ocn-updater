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
    return (object)['status' => $response[1], 'data' => $response[2] ?? '', 'location' => $response[3] ?? ''];
}

function curl_setopt_array(object $ch, array $options): bool {
    check($options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_SSL_VERIFYPEER] &&
        $options[CURLOPT_SSL_VERIFYHOST] === 2, 'Unsafe cURL settings');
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
check(count(array_unique($codes)) === 28 && count($codes) === 28, 'Expected 28 sources');
$manifest = dirname(__DIR__, 2) . '/re/release.json';
if (is_file($manifest)) {
    $expected = array_column(json_decode(file_get_contents($manifest), true, 64, JSON_THROW_ON_ERROR)['packages'], 'code');
    check(!in_array('ocn_backup', $codes, true), 'Backup updates through its own Version tab');
    check(!array_diff($expected, $codes, ['ocn_backup']), 'An RE package is missing');
}
$queue = [];
fails('missing', fn() => $github->latest('ocn_other'));
fails('missing', fn() => $github->latest('../opencart'));
$zip = "PK\x03\x04" . 'archive';
$digest = hash('sha256', $zip);
foreach ($codes as $code) {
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
    $result = $github->latest($code);
    check($result === ['version' => ltrim($tag, 'v'), 'url' => "https://github.com/ruOpenCart/$repo/releases/tag/$tag",
        'asset' => $asset, 'sha256' => $digest], 'Wrong release for ' . $code);
    if ($code === 'ocn_admin') {
        foreach (['1.0.0', 'v01.0.0', 'v1.0.0-beta.1', 'v1.0.0+foo', 'v1.0.0/../bad'] as $badTag) {
            $queue[] = [$api, 200, json_encode(['tag_name' => $badTag] + $release)];
            fails('missing', fn() => $github->latest($code));
        }
    }
}
foreach ([['draft' => true], ['prerelease' => true], ['assets' => []], ['tag_name' => 'v4.1.0.4.RE1']] as $change) {
    $queue[] = [$api, 200, json_encode($change + $release)];
    fails('missing', fn() => $github->latest('re'));
}
foreach ([['size' => 67108865], ['digest' => null], ['digest' => 'md5:' . $digest], ['browser_download_url' => 'https://other.test/']] as $change) {
    $queue[] = [$api, 200, json_encode(['assets' => [$change + $metadata]] + $release)];
    fails('unverified', fn() => $github->latest('re'));
}
foreach ([0 => 'network', 404 => 'missing', 503 => 'network', 302 => 'unverified', 200 => 'network'] as $status => $reason) {
    $queue[] = [$api, $status, 'bad JSON'];
    fails($reason, fn() => $github->latest('re'));
}
foreach ([403, 429] as $status) {
    $limited = new Github();
    $queue[] = [$api, $status];
    fails('rate_limit', fn() => $limited->latest('re'));
    fails('rate_limit', fn() => $limited->latest('ocn_admin'));
}

$path = tempnam(sys_get_temp_dir(), 'ocn-test-');
$redirect = 'https://release-assets.githubusercontent.com/github-production-release-asset/123/abc?x=1';
try {
    foreach (['asset', 'url', 'sha256'] as $field) {
        fails('unverified', fn() => $github->download('re', [$field => ''] + $result, $path));
    }
    foreach (['http://objects.githubusercontent.com/a', 'https://release-assets.githubusercontent.com.invalid/a',
        'https://objects.githubusercontent.com@other.test/path', 'https://localhost/a', 'file:///tmp/foo'] as $url) {
        $queue[] = [$asset, 302, '', $url];
        fails('unverified', fn() => $github->download('re', $result, $path));
    }
    $queue[] = [$asset, 200, $zip . 'extra'];
    fails('unverified', fn() => $github->download('re', $result, $path));
    check(file_get_contents($path) === '', 'Bad archive retained');
    $queue[] = [$asset, 302, 'Ignore redirect body', $redirect];
    $queue[] = [$redirect, 200, str_split($zip, 3)];
    $github->download('re', $result, $path);
    fails('unverified', fn() => $github->download('re', $result, $path));
    check(file_get_contents($path) === $zip, 'Wrong archive');
    check(!$queue, 'Unconsumed responses');
} finally {
    unlink($path);
}
echo "OK: 28 GitHub sources, stable releases, rate limits, redirects and verified ZIP staging\n";
