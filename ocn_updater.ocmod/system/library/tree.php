<?php
declare(strict_types=1);

namespace OcnUpdater;

use RuntimeException as Failure;

/** Reconcile only files known to both sides of a verified operation. */
final class Tree {
    public static function archive(string $code): string {
        $dir = DIR_STORAGE . 'marketplace';
        $path = "$dir/$code.ocmod.zip";
        if (is_link($dir) || is_link($path)) throw new Failure('conflict');
        return $path;
    }

    public static function verify(string $code, Package $from, ?Package $other = null): void {
        $root = DIR_EXTENSION . $code;
        if (is_link($root) || !is_dir($root)) throw new Failure('conflict');
        $dir = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
        $todo = $from->files;
        foreach (new \RecursiveIteratorIterator($dir, \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            if ($file->isLink()) throw new Failure('conflict');
            if ($file->isDir()) continue;
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root)+1));
            if (!$file->isFile() || (!isset($todo[$name]) && !isset($other->files[$name]))) throw new Failure('conflict');
            $sha = hash_file('sha256', $file->getPathname());
            if (!self::matches($sha, $todo[$name] ?? null) && !self::matches($sha, $other->files[$name] ?? null)) throw new Failure('conflict');
            unset($todo[$name]);
        }
        if ($other === null ? $todo : array_intersect_key($todo, $other->files)) throw new Failure('conflict');
    }

    private static function matches(string $sha, ?string $data): bool {
        return $data !== null && hash('sha256', $data) === $sha;
    }

    private static function scratch(string $path, string $id): string {
        return dirname($path) . '/.ocn-' . ($id === '' ? bin2hex(random_bytes(12)) : hash('sha256', $id . basename($path))) . '.tmp';
    }

    /** Only a partial write from this exact operation can be discarded after a worker exit. */
    private static function interrupted(string $path, string $id, ?string $src, ?string $dst): void {
        $tmp = self::scratch($path, $id);
        if (is_link($tmp)) throw new Failure('conflict');
        if (!file_exists($tmp)) return;
        if (!is_file($tmp) || filesize($tmp) > max(strlen($src ?? ''), strlen($dst ?? ''))) throw new Failure('conflict');
        $bytes = file_get_contents($tmp);
        if ($bytes === false || !(($src !== null && str_starts_with($src, $bytes)) ||
            ($dst !== null && str_starts_with($dst, $bytes))) || !unlink($tmp)) throw new Failure('conflict');
    }

    private static function write(string $path, ?string $src, ?string $dst, string $id = ''): void {
        clearstatcache(true, $path);
        if (is_link($path)) throw new Failure('conflict');
        if (file_exists($path)) {
            $sha = hash_file('sha256', $path);
            if (self::matches($sha, $dst)) return;
            if (!self::matches($sha, $src)) throw new Failure('conflict');
        } elseif ($dst === null) {
            return;
        } elseif ($src !== null) {
            throw new Failure('conflict');
        }
        $dir = dirname($path);
        if ($dst === null) {
            if (!unlink($path)) throw new Failure('failed');
            while (dirname($dir) !== DIR_EXTENSION && !is_file($dir . '/install.json') && !is_link($dir) && @rmdir($dir)) $dir = dirname($dir);
        } else {
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new Failure('failed');
            $tmp = self::scratch($path, $id);
            $handle = fopen($tmp, 'xb');
            if (!$handle) throw new Failure('failed');
            try {
                if (fwrite($handle, $dst) !== strlen($dst) || !fflush($handle)) throw new Failure('failed');
                fclose($handle);
                if (!chmod($tmp, $src === null ? 0644 : fileperms($path) & 0777)
                    || !self::matches(hash_file('sha256', $tmp), $dst)) throw new Failure('failed');
                // A Windows bind mount may briefly hold a just-read file open.
                for ($i = 0; ; $i++) {
                    clearstatcache(true, $path);
                    if (is_link($path) || ($src === null ? file_exists($path) :
                        !is_file($path) || !self::matches(hash_file('sha256', $path), $src))) throw new Failure('conflict');
                    if (@rename($tmp, $path)) break;
                    if ($i === 5) throw new Failure('failed');
                    usleep(20000 << $i);
                }
            } finally {
                if (is_resource($handle)) fclose($handle);
                if (is_file($tmp)) unlink($tmp);
            }
        }
        if (str_ends_with($path, '.php') && function_exists('opcache_invalidate')) opcache_invalidate($path, true);
    }

    /** The only cache entry targeted by the XML accepted in Package::modification. */
    public static function loader(string $src, string $dst, string $id): void {
        $path = DIR_EXTENSION . 'ocmod/system/engine/loader.php';
        self::interrupted($path, $id, $src, $dst);
        self::write($path, $src, $dst, $id);
        if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
    }

    public static function apply(array $j, Package $old, Package $new, bool $back): void {
        $code = $j['code'];
        [$src, $dst] = $back ? [$new, $old] : [$old, $new];
        $id = in_array($code, ['ocn_updater','ocn_backup'], true) ? $j['write_id'] : '';
        // Resuming a theme update must also reconcile interrupted package writes,
        // otherwise an unfinished .tmp file would block cache recovery.
        if (isset($j['ocmod'])) {
            $id = hash('sha256', serialize([$j['ocmod'], $j['sha'], hash('sha256', $j['before'])]));
        }
        $before = base64_decode($j[$back ? 'after' : 'before']);
        $after = base64_decode($j[$back ? 'before' : 'after']);
        $names = $src->files + $dst->files;
        if ($id !== '') {
            // Publish new dependencies first and retire old files only after replacing callers.
            $names = array_diff_key($dst->files, $src->files) + $dst->files + $src->files;
            foreach ($names as $name => $_) {
                $path = DIR_EXTENSION . "$code/$name";
                $dir = DIR_EXTENSION . $code;
                foreach (explode('/', $name) as $part) {
                    if (is_link($dir)) throw new Failure('conflict');
                    $dir .= '/' . $part;
                }
                self::interrupted($path, $id, $src->files[$name] ?? null, $dst->files[$name] ?? null);
            }
            self::interrupted(self::archive($code), $id, $before, $after);
        }
        self::verify($code, $src, $dst);
        foreach ($names as $name => $_) {
            self::write(DIR_EXTENSION . "$code/$name", $src->files[$name] ?? null, $dst->files[$name] ?? null, $id);
        }
        self::write(self::archive($code), $before, $after, $id);
        self::verify($code, $dst);
    }
}
