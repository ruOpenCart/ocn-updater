<?php
declare(strict_types=1);

namespace OcnUpdater;

use RuntimeException as Failure;

/**
 * Package accepts precisely one OCMOD, AI Simple's loader.php patch.
 * Rebuild only that file. Never clear or rewrite unrelated extension caches.
 */
final class Ocmod {
    private const FILE = 'system/engine/loader.php';

    public static function verify(object $db, array &$j, array $mod, Package $old, Package $new): void {
        if ($j['code'] !== 'ocn_theme_ai_simple' || $mod['code'] !== $j['code']) throw new Failure('conflict');
        $plan = ['id'=>(int)$mod['modification_id'], 'active'=>(bool)$mod['status']];
        if ($plan['active']) {
            self::exclusive($db, $plan['id']);
            [$before, $after] = self::build($old, $new);
            $plan['before'] = hash('sha256', $before);
            $plan['after'] = hash('sha256', $after);
            $actual = hash_file('sha256', DIR_EXTENSION . 'ocmod/' . self::FILE);
            // In a pending operation the files may have been written before a DB rollback.
            $expected = $j['undo'] ? $plan['after'] : $plan['before'];
            if ($actual !== $expected && (!isset($j['maintenance']) ||
                !in_array($actual, [$plan['before'], $plan['after']], true))) throw new Failure('conflict');
        }
        if (isset($j['ocmod']) && $j['ocmod'] !== $plan) throw new Failure('changed');
        $j['ocmod'] = $plan;
    }

    /** Preserve the installed ID, name and order. Another owner of the loader needs manual review. */
    private static function exclusive(object $db, int $id): void {
        $prefix = DB_PREFIX;
        foreach ($db->query("SELECT xml FROM {$prefix}modification WHERE status=1 AND modification_id<>$id FOR UPDATE")->rows as $row) {
            self::other($row['xml']);
        }
        $local = glob(DIR_SYSTEM . '*.ocmod.xml');
        if ($local === false) throw new Failure('conflict');
        foreach ($local as $path) {
            if (is_link($path) || !is_readable($path)) throw new Failure('conflict');
            self::other((string)file_get_contents($path));
        }
    }

    private static function other(string $source): void {
        if (self::targets($source, [self::FILE])) throw new Failure('conflict');
    }

    private static function targets(string $source, array $affected, int $flags = 0): array {
        if ($source === '' || str_contains($source, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $source)) throw new Failure('conflict');
        $xml = @simplexml_load_string($source, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if (!$xml || $xml->getName() !== 'modification' || $xml->getDocNamespaces(true)) throw new Failure('conflict');
        $matches = [];
        foreach ($xml->xpath('//file') as $file) {
            foreach (explode('|', str_replace('\\', '/', (string)$file['path'])) as $path) {
                $path = strtolower($path);
                $root = strstr($path, '/', true);
                if ($root === false) continue;
                foreach ($affected as $name) {
                    if (!str_starts_with($name, "$root/")) continue;
                    if (str_contains($path, '..') || str_contains($path, '{') || !function_exists('fnmatch')) {
                        throw new Failure('conflict');
                    }
                    if (fnmatch($path, $name, $flags)) $matches[$name] = true;
                }
            }
        }
        return array_keys($matches);
    }

    // Check active definitions even before a modification cache is generated.
    public static function conflicts(object $db, array $affected, bool $lock = false): array {
        $prefix = DB_PREFIX;
        $sources = array_column($db->query("SELECT xml FROM {$prefix}modification WHERE status=1" .
            ($lock ? ' FOR UPDATE' : ''))->rows, 'xml');
        $local = glob(DIR_SYSTEM . '*.ocmod.xml');
        if ($local === false) throw new Failure('conflict');
        foreach ($local as $path) {
            $bytes = !is_link($path) && is_readable($path) ? file_get_contents($path) : false;
            if ($bytes === false) throw new Failure('conflict');
            $sources[] = $bytes;
        }
        $matches = [];
        foreach ($sources as $source) {
            $matches = [...$matches, ...self::targets($source, $affected, FNM_PATHNAME)];
        }
        return array_values(array_unique($matches));
    }

    private static function build(Package $old, Package $new): array {
        $cache = DIR_EXTENSION . 'ocmod/' . self::FILE;
        $original = DIR_SYSTEM . 'engine/loader.php';
        foreach ([$cache, dirname($cache), dirname($cache, 2), dirname($cache, 3), $original, dirname($original)] as $path) {
            clearstatcache(true, $path);
            if (is_link($path)) throw new Failure('conflict');
        }
        if (!is_file($cache) || !is_writable(dirname($cache)) || !is_file($original)) throw new Failure('conflict');
        $source = file_get_contents($original);
        if (!$source) throw new Failure('conflict');
        return [self::render($source, $old->xml), self::render($source, $new->xml)];
    }

    /** Match OpenCart 4.1 line operations. Decline unsupported directives or ambiguous matches. */
    private static function render(string $source, string $xml): string {
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if (!$doc || (string)$doc->file['path'] !== self::FILE) throw new Failure('incompatible');
        $lines = explode("\n", str_replace("\r\n", "\n", $source));
        foreach ($doc->file->operation as $op) {
            if (count($op->attributes()) || count($op->children()) !== 2 || count($op->search->attributes()) ||
                count($op->add->attributes()) !== 1 || count($op->search->children()) || count($op->add->children())) {
                throw new Failure('incompatible');
            }
            $needle = trim((string)$op->search);
            $hits = array_keys(array_filter($lines, static fn($line) => stripos($line, $needle) !== false));
            if (count($hits) !== 1 || substr_count($lines[$hits[0]], $needle) !== 1) throw new Failure('conflict');
            $index = $hits[0];
            $add = (string)$op->add;
            switch ((string)$op->add['position']) {
                case 'before': array_splice($lines, $index, 0, explode("\n", $add)); break;
                case 'after': array_splice($lines, $index + 1, 0, explode("\n", $add)); break;
                case 'replace': $lines[$index] = str_replace($needle, $add, $lines[$index]); break;
                default: throw new Failure('incompatible');
            }
        }
        $php = implode("\n", $lines);
        try {
            token_get_all($php, TOKEN_PARSE);
        } catch (\ParseError) {
            throw new Failure('incompatible');
        }
        return $php;
    }

    public static function apply(array $j, Package $old, Package $new, bool $back): void {
        if (empty($j['ocmod']['active'])) return;
        [$before, $after] = self::build($old, $new);
        $plan = $j['ocmod'];
        if (hash('sha256', $before) !== $plan['before'] || hash('sha256', $after) !== $plan['after']) throw new Failure('changed');
        $id = hash('sha256', serialize($plan));
        Tree::loader($back ? $after : $before, $back ? $before : $after, $id);
    }
}
