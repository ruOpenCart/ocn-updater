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

    private static function write(string $path, ?string $src, ?string $dst): void {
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
            $tmp = $dir . '/.ocn-' . bin2hex(random_bytes(12)) . '.tmp';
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

    public static function apply(array $j, Package $old, Package $new, bool $back): void {
        $code = $j['code'];
        [$src, $dst] = $back ? [$new, $old] : [$old, $new];
        self::verify($code, $src, $dst);
        foreach ($src->files + $dst->files as $name => $_) {
            self::write(DIR_EXTENSION . "$code/$name", $src->files[$name] ?? null, $dst->files[$name] ?? null);
        }
        self::write(self::archive($code), base64_decode($j[$back ? 'after' : 'before']), base64_decode($j[$back ? 'before' : 'after']));
        self::verify($code, $dst);
    }
}
