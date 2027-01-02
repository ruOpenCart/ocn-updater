<?php
declare(strict_types=1);

namespace OcnUpdater;

/** Anonymous, read-only access to the public ruOpenCart release catalog. */
final class Github {
    // These standalone extensions are absent from older v1 catalogues.
    public const VARIANTS = 'ocn_product_variants';
    public const EDITOR = 'ocn_product_editor';
    public const EDITOR_FROM = '1.0.0-beta.1';
    public const EDITOR_TARGET = '1.0.0-beta.2';
    public const EDITOR_OLD_SHA = '1795bdedafdb1a0a5f2973e6b2c4503e5d49d6cb093f3c341ed3bb2c418e1248';
    public const EDITOR_NEW_SHA = '4a1862d42b93d229e14919564248b93b7c03be2e522db03d027f03d28c8a2101';

    public static function betaTarget(string $code, string $current): string {
        return match ($code) {
            self::VARIANTS => self::variantsTarget($current),
            self::EDITOR => $current === self::EDITOR_FROM ? self::EDITOR_TARGET : '',
            default => ''
        };
    }

    public static function variantsTarget(string $current): string {
        return match ($current) {
            '1.0.0-beta.6', '1.0.0-beta.7' => '1.0.0-beta.8',
            '1.0.0-beta.8' => '1.0.0-beta.9',
            default => ''
        };
    }

    private static function betaPin(string $code, ?string $version): bool {
        return ($code === self::VARIANTS && in_array($version, ['1.0.0-beta.8','1.0.0-beta.9'], true))
            || ($code === self::EDITOR && $version === self::EDITOR_TARGET);
    }

    private const STANDALONE = ['ocn_cart_reminder', 'ocn_popup', 'ocn_price_offer'];
    private const MODULES = [
        ...self::STANDALONE, self::VARIANTS,
        'ocn_privacy', 'ocn_seo', 'ocn_currency_cbr', 'ocn_captcha_yandex', 'ocn_metrika',
        'ocn_yml', 'ocn_cdek', 'ocn_pochta', 'ocn_security', 'ocn_exchange', 'ocn_admin',
        'ocn_wall', 'ocn_popular', 'ocn_slider', 'ocn_benefits', 'ocn_collections',
        'ocn_footer', 'ocn_menu_builder', 'ocn_feedback', 'ocn_quick_order', 'ocn_search',
        'ocn_promotions', 'ocn_filters', 'ocn_restock', 'ocn_updater',
        'ocn_bundles', 'ocn_gifts', 'ocn_price_drop', 'ocn_recent', 'ocn_related',
        'ocn_callback', 'ocn_contacts', 'ocn_stories', 'ocn_timer',
        'ocn_translate', 'ocn_activity', 'ocn_trash'
    ];
    private const SPECIAL = [
        'ocn_theme_ai_simple' => 'theme-ai-simple',
        'ocn_language_russian' => 'opencart-language-russian-4',
        're' => 'opencart'
    ];
    private const MAX_ZIP = 67108864;
    private const MAX_JSON = 2097152;
    private const CATALOG = 'https://opencart.name/updates/v1.json';
    private const INDEX = 'https://opencart.name/updates/v2.json';
    private ?array $packages = null;
    private bool $limited = false;
    private array $responses = [];
    private int $retryAt = 0;

    public function retryAt(): int {
        return $this->retryAt;
    }

    private function reject(int $status, array $headers): never {
        $retry = $headers['retry-after'] ?? '';
        $reset = $headers['x-ratelimit-reset'] ?? '';
        $exhausted = ($headers['x-ratelimit-remaining'] ?? '') === '0';
        if ($status === 403 && !$exhausted && $retry === '') {
            throw new \RuntimeException('forbidden');
        }
        $this->limited = true;
        $after = preg_match('/^\d{1,8}$/D', $retry) ? time() + (int)$retry :
            (preg_match('/^[A-Za-z]{3}, .* GMT$/D', $retry) ? (int)strtotime($retry) : 0);
        $until = $exhausted && preg_match('/^\d{1,10}$/D', $reset) ? (int)$reset : 0;
        $this->retryAt = max($after, $until);
        throw new \RuntimeException('rate_limit');
    }

    // Cache only public metadata. A new request must receive 200 or 304 from the same URL.
    private function metadata(string $url): string {
        if (isset($this->responses[$url])) return $this->responses[$url];
        $path = defined('DIR_CACHE') ? DIR_CACHE . 'ocn-updater-' . hash('sha256', $url) . '.json' : '';
        $cached = [];
        if ($path && !is_link($path) && is_file($path) && filesize($path) <= self::MAX_JSON * 3) {
            $record = json_decode((string)@file_get_contents($path), true, 4);
            if (is_string($record['etag'] ?? null) && self::validTag($record['etag'])
                && is_string($record['body'] ?? null) && strlen($record['body']) <= self::MAX_JSON
                && ($record['sha256'] ?? null) === hash('sha256', $url . "\n" . $record['etag'] . "\n" . $record['body'])) {
                $cached = $record;
            }
        }
        $etag = '';
        $body = $this->request($url, null, $cached, $etag);
        if ($path && self::validTag($etag) && is_writable(dirname($path))) {
            $data = json_encode(['etag'=>$etag, 'body'=>$body, 'sha256'=>hash('sha256', $url . "\n" . $etag . "\n" . $body)]);
            $tmp = $path . '.' . bin2hex(random_bytes(8));
            if ($data !== false && @file_put_contents($tmp, $data, LOCK_EX) === strlen($data)) @rename($tmp, $path);
            if (is_file($tmp)) @unlink($tmp);
        }
        return $this->responses[$url] = $body;
    }

    private static function validTag(string $tag): bool {
        return (bool)preg_match('~^(?:W/)?"[!#-\x7e]{1,250}"$~D', $tag);
    }

    /** @return list<string> */
    public function codes(): array {
        return array_merge(self::MODULES, array_keys(self::SPECIAL));
    }

    public function sources(): array {
        return [...$this->codes(), 'ocn_backup'];
    }

    /** One anonymous request, without a list of installed extensions. */
    public function catalog(): array {
        if ($this->packages !== null) return $this->packages;
        $data = $this->document(self::CATALOG, 1);
        $packages = [];
        foreach ($this->sources() as $key) {
            if (($key === self::VARIANTS || in_array($key, self::STANDALONE, true)) && !array_key_exists($key, $data['packages'])) {
                $packages[$key] = ['error'=>'missing'];
                continue;
            }
            $r = $data['packages'][$key] ?? null;
            if (is_array($r) && in_array($r['error'] ?? null, ['missing', 'unverified'], true)) {
                $packages[$key] = ['error'=>$r['error']];
                continue;
            }
            $packages[$key] = $this->release($key, $r);
        }
        return $this->packages = $packages;
    }

    private function document(string $url, int $format): array {
        try {
            $data = json_decode($this->metadata($url), true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('network', 0, $e);
        }
        $at = $data['generated_at'] ?? '';
        $stamp = is_string($at) ? strtotime($at) : false;
        if (($data['format'] ?? null) !== $format || !$stamp || gmdate('Y-m-d\TH:i:s\Z', $stamp) !== $at
            || $stamp > time() + 600 || $stamp < time() - 172800 || !is_array($data['packages'] ?? null)) {
            throw new \RuntimeException('unverified');
        }
        return $data;
    }

    private function release(string $key, mixed $r): array {
        if (!is_string($r['version'] ?? null) || !is_string($r['sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $r['sha256'])) throw new \RuntimeException('unverified');
        $source = $this->coordinates($key, $r['version']);
        if (($r['url'] ?? '') !== $source['url'] || ($r['asset'] ?? '') !== $source['asset']) {
            throw new \RuntimeException('unverified');
        }
        return ['version'=>$r['version'], 'url'=>$source['url'], 'asset'=>$source['asset'], 'sha256'=>$r['sha256']];
    }

    /** v1 remains sufficient for direct upgrades. Fetch v2 only if the verified ZIP requires a bridge. */
    public function path(string $code, string $current, array $latest): array {
        if (in_array($code, ['re','ocn_backup','ocn_updater'], true)) throw new \RuntimeException('incompatible');
        $rows = $this->document(self::INDEX, 2)['packages'][$code] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > 256) {
            throw new \RuntimeException('incompatible');
        }
        $core = defined('VERSION') ? VERSION : '4.1.0.4';
        $versions = [];
        foreach ($rows as $r) {
            $release = $this->release($code, $r);
            $version = $release['version'];
            if (isset($versions[$version]) || $this->coordinates($code, $version)['tag'] !== ($r['tag'] ?? null)
                || !array_key_exists('from', $r) || ($r['from'] !== null
                    && (!is_array($r['from']) || !array_is_list($r['from']) || count($r['from']) > 256))) {
                throw new \RuntimeException('unverified');
            }
            $versions[$version] = $release + ['from'=>$r['from'], 'compatible'=>true];
            foreach (['php'=>PHP_VERSION, 'opencart'=>$core] as $field=>$installed) {
                if (!isset($r[$field])) continue;
                if (!is_string($r[$field]) || !preg_match('/^\d+(?:\.\d+){1,3}$/D', $r[$field])) throw new \RuntimeException('unverified');
                if (version_compare($installed, $r[$field], '<')) $versions[$version]['compatible'] = false;
            }
        }
        $goal = $latest['version'];
        if (!isset($versions[$goal]) || $this->release($code, $versions[$goal]) !== $this->release($code, $latest)) {
            throw new \RuntimeException('unverified');
        }
        // Breadth first, preferring the newest compatible bridge for equal-length paths.
        $queue = [[$goal, []]];
        $seen = [$goal=>true];
        while ($queue) {
            [$target, $suffix] = array_shift($queue);
            $entry = $versions[$target];
            if (!$entry['compatible'] || count($suffix) >= 8) continue;
            $path = [$this->release($code, $entry), ...$suffix];
            $from = $entry['from'] ?? [];
            foreach ($from as $v) if (!is_string($v) || strlen($v) > 64) throw new \RuntimeException('unverified');
            usort($from, static fn($a,$b) => version_compare($b,$a));
            foreach ($from as $v) {
                if (version_compare($v, $target, '>=') || version_compare($v, $current, '<')) continue;
                if ($v === $current) return $path;
                if (!isset($seen[$v]) && isset($versions[$v])) {
                    $seen[$v] = true;
                    $queue[] = [$v, $path];
                }
            }
        }
        throw new \RuntimeException('incompatible');
    }

    public function latest(string $code): array {
        $this->repository($code);
        $release = $this->catalog()[$code];
        if (isset($release['error'])) throw new \RuntimeException($release['error']);
        return $release;
    }

    private function repository(string $code, bool $beta = false): string {
        if ($beta && $code === self::EDITOR) return 'ocn-product-editor';
        if (isset(self::SPECIAL[$code])) {
            return self::SPECIAL[$code];
        }
        if ($code !== 'ocn_backup' && !in_array($code, self::MODULES, true)) {
            throw new \RuntimeException('missing');
        }
        return str_replace('_', '-', $code);
    }

    private function coordinates(string $code, string $version, bool $beta = false): array {
        $repo = $this->repository($code, $beta);
        $edition = $code === 're' || $code === 'ocn_language_russian';
        $pattern = $edition ? '/^(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){3}\.RE[1-9][0-9]*$/D'
            : '/^(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){2}$/D';
        if ($beta ? !self::betaPin($code, $version)
            : (strlen($version) > 64 || !preg_match($pattern, $version))) {
            throw new \RuntimeException('missing');
        }
        $tag = $edition ? $version : 'v' . $version;
        $file = $code === 're' ? "opencart-$version.zip" : "$code.ocmod.zip";
        $base = "https://github.com/ruOpenCart/$repo/releases";
        return ['tag' => $tag, 'file' => $file, 'url' => "$base/tag/$tag", 'asset' => "$base/download/$tag/$file"];
    }

    /** @return array{version:string,url:string,asset:string,sha256:string} */
    public function variantsBeta(string $target): array {
        return $this->explicitBeta(self::VARIANTS, $target);
    }

    public function explicitBeta(string $code, string $target): array {
        if (!self::betaPin($code, $target)) throw new \RuntimeException('missing');
        return $this->direct($code, $target) + ['beta'=>true];
    }

    public function direct(string $code, ?string $pinned = null): array {
        $beta = self::betaPin($code, $pinned);
        $repo = $this->repository($code, $beta);
        if ($this->limited) {
            throw new \RuntimeException('rate_limit');
        }
        $endpoint = $pinned === null ? 'latest' : 'tags/' . $this->coordinates($code, $pinned, $beta)['tag'];
        $body = $this->metadata("https://api.github.com/repos/ruOpenCart/$repo/releases/" . $endpoint);
        $release = json_decode($body, true, 32);
        if (!is_array($release) || !is_string($release['tag_name'] ?? null)) {
            throw new \RuntimeException('network');
        }
        $tag = $release['tag_name'];
        $version = str_starts_with($tag, 'v') ? substr($tag, 1) : $tag;
        $source = $this->coordinates($code, $version, $beta);
        if (($pinned !== null && $pinned !== $version) || ($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== $beta ||
            $tag !== $source['tag'] || !is_array($release['assets'] ?? null)) {
            throw new \RuntimeException('missing');
        }
        foreach ($release['assets'] as $asset) {
            if (($asset['name'] ?? null) !== $source['file'] || ($asset['state'] ?? null) !== 'uploaded') {
                continue;
            }
            if (($asset['browser_download_url'] ?? null) !== $source['asset'] ||
                !is_int($asset['size'] ?? null) || $asset['size'] <= 0 || $asset['size'] > self::MAX_ZIP ||
                !is_string($asset['digest'] ?? null) || !preg_match('/^sha256:([a-f0-9]{64})$/D', $asset['digest'], $match)) {
                throw new \RuntimeException('unverified');
            }
            if ($code === self::EDITOR && !hash_equals(self::EDITOR_NEW_SHA, $match[1])) {
                throw new \RuntimeException('unverified');
            }
            return ['version' => $version, 'url' => $source['url'], 'asset' => $source['asset'], 'sha256' => $match[1]];
        }
        throw new \RuntimeException('missing');
    }

    /** $release must come from latest() or its server-side cache. $path is an empty tempnam file. */
    public function download(string $code, array $release, string $path, bool $intermediate = false): void {
        $beta = ($release['beta'] ?? false) === true;
        $source = $this->coordinates($code, is_string($release['version'] ?? null) ? $release['version'] : '', $beta);
        if (($release['url'] ?? null) !== $source['url'] || ($release['asset'] ?? null) !== $source['asset'] ||
            !is_string($release['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $release['sha256'])) {
            throw new \RuntimeException('unverified');
        }
        if (is_link($path) || !is_file($path) || !($file = @fopen($path, 'r+b'))) {
            throw new \RuntimeException('unverified');
        }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB) || (fstat($file)['size'] ?? -1) !== 0) {
                throw new \RuntimeException('unverified');
            }
            try {
                // A compromised or stale catalog must never authorize an installation.
                $verified = $this->direct($code, $intermediate || $beta ? $release['version'] : null);
                if ($verified['version'] !== $release['version'] || !hash_equals($verified['sha256'], $release['sha256'])) {
                    throw new \RuntimeException('unverified');
                }
                $this->request($source['asset'], $file);
                if (!fflush($file) || !rewind($file) || fread($file, 4) !== "PK\x03\x04" || !rewind($file)) {
                    throw new \RuntimeException('unverified');
                }
                $hash = hash_init('sha256');
                if (hash_update_stream($hash, $file) !== fstat($file)['size'] ||
                    !hash_equals($release['sha256'], hash_final($hash))) {
                    throw new \RuntimeException('unverified');
                }
            } catch (\Throwable $error) {
                ftruncate($file, 0);
                throw $error;
            }
        } finally {
            fclose($file);
        }
    }

    /** @param resource|null $file */
    private function request(string $url, $file = null, array $cached = [], string &$etag = ''): string {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('network');
        }
        $limit = $file ? self::MAX_ZIP : self::MAX_JSON;
        for ($hop = 0; $hop <= 3; $hop++) {
            $curl = curl_init($url);
            if (!$curl) {
                throw new \RuntimeException('network');
            }
            $body = '';
            $length = 0;
            $failed = false;
            $headers = [];
            $options = [
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                    if (str_starts_with($line, 'HTTP/')) $headers = [];
                    if (str_contains($line, ':')) {
                        [$key, $value] = explode(':', $line, 2);
                        $key = strtolower(trim($key));
                        if (in_array($key, ['etag','retry-after','x-ratelimit-remaining','x-ratelimit-reset'], true)) {
                            $headers[$key] = trim($value);
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_USERAGENT => 'OCN-Updater',
                CURLOPT_HTTPHEADER => ['Accept: ' . ($file ? 'application/octet-stream' : (in_array($url, [self::CATALOG,self::INDEX], true) ? 'application/json' : 'application/vnd.github+json'))],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $file ? 90 : 12,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($file, $limit, &$body, &$length, &$failed): int {
                    $bytes = strlen($chunk);
                    $length += $bytes;
                    if ($length > $limit) {
                        $failed = true;
                        return 0;
                    }
                    if (curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200) {
                        if (!$file) {
                            $body .= $chunk;
                        } elseif (fwrite($file, $chunk) !== $bytes) {
                            $failed = true;
                            return 0;
                        }
                    }
                    return $bytes;
                }
            ];
            if ($cached) $options[CURLOPT_HTTPHEADER][] = 'If-None-Match: ' . $cached['etag'];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new \RuntimeException('network');
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($status === 403 || $status === 429) {
                $this->reject($status, $headers);
            }
            if ($status === 404) {
                throw new \RuntimeException('missing');
            }
            if (!$ok) {
                throw new \RuntimeException($failed ? 'unverified' : 'network');
            }
            if ($status === 304 && $cached && ($headers['etag'] ?? $cached['etag']) === $cached['etag']) return $cached['body'];
            if ($status === 200) {
                $etag = $headers['etag'] ?? '';
                return $body;
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                throw new \RuntimeException('network');
            }
            // Never follow API redirects. Signed asset links are short-lived and must not escape GitHub.
            $url = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if (!$file || !is_string($url) ||
                !preg_match('~^https://(?:release-assets|objects)\.githubusercontent\.com/[!-\x7e]+$~D', $url) ||
                str_contains($url, '\\')) {
                throw new \RuntimeException('unverified');
            }
        }
        throw new \RuntimeException('unverified');
    }
}
