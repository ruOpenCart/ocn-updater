<?php
declare(strict_types=1);

namespace OcnUpdater;

final class Requirements {
    public static function runtime(): array {
        return [
            'php_8_1' => PHP_VERSION_ID >= 80100,
            'opcache' => !ini_get('opcache.enable') || ini_get('opcache.validate_timestamps') || function_exists('opcache_invalidate'),
            'curl' => function_exists('curl_init'),
            'zip' => class_exists(\ZipArchive::class),
            'simplexml' => function_exists('simplexml_load_string'),
            'tokenizer' => class_exists(\PhpToken::class) && function_exists('token_get_all'),
            'fnmatch' => function_exists('fnmatch'),
        ];
    }

    public static function package(array $meta, string $code, string $version, string $core): bool {
        if ($code === 'ocn_language_russian') {
            if (!preg_match('/^' . preg_quote($core, '/') . '\.RE[1-9][0-9]*$/D', $version)) return false;
            if (!array_key_exists('compatibility', $meta)) return true;
        }
        $compat = $meta['compatibility'] ?? null;
        return is_array($compat) && is_string($compat['opencart_min'] ?? null)
            && preg_match('/^\d+(?:\.\d+){3}$/D', $compat['opencart_min'])
            && is_string($compat['php_min'] ?? null) && preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $compat['php_min'])
            && is_array($compat['opencart_tested'] ?? null) && array_is_list($compat['opencart_tested'])
            && in_array($core, $compat['opencart_tested'], true)
            && version_compare($core, $compat['opencart_min'], '>=') && version_compare(PHP_VERSION, $compat['php_min'], '>=');
    }

    public static function installed(string $code, string $version, string $core): bool {
        if (!preg_match('/^ocn_[a-z0-9_]{1,60}$/D', $code)) return false;
        $dir = DIR_EXTENSION . $code;
        $path = $dir . '/install.json';
        if (is_link($dir) || is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 65536) return false;
        $bytes = file_get_contents($path, false, null, 0, 65537);
        $meta = $bytes === false ? null : json_decode($bytes, true, 32);
        return is_array($meta) && ($meta['code'] ?? null) === $code && ($meta['version'] ?? null) === $version
            && self::package($meta, $code, $version, $core);
    }
}
