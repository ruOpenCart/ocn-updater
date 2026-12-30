<?php
declare(strict_types=1);

final class Re5Bridge {
    public const BASE = '8297ce04946ceb3bacc5a83c983e8d830cec02c1609d672a4d1b60873e1461ab';
    public const FROM = '4.1.0.4.RE4';
    public const TO = '4.1.0.4.RE5';
    public const PATHS = [
        'admin/controller/ocn/tools.php',
        'admin/view/template/ocn/tools.twig',
        'admin/language/ru-ru/ocn/tools.php',
        'admin/language/en-gb/ocn/tools.php',
        'admin/controller/common/column_left.php',
        'system/library/db.php',
        'system/engine/event.php',
        'catalog/model/tool/image.php',
        'system/startup.php',
    ];

    private static function archive(string $path): PharData {
        if (!is_file($path) || hash_file('sha256', $path) !== self::BASE) {
            throw new RuntimeException('Expected published RE4 ZIP');
        }
        return new PharData(realpath($path));
    }

    private static function fromCommit(string $commit, string $name): string {
        if (!preg_match('/^[a-f0-9]{7,40}$/D', $commit)) throw new RuntimeException('Expected a core commit hash');
        $command = ['git', '-C', dirname(__DIR__, 2), 'cat-file', 'blob', "$commit:upload/$name"];
        $process = proc_open($command, [1=>['pipe', 'w'], 2=>STDERR], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot read core commit');
        $bytes = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $bytes === false) throw new RuntimeException("Cannot read reviewed RE5 file: $name");
        return $bytes;
    }

    public static function generate(string $archive, string $target): array {
        $base = self::archive($archive);
        $files = [];
        foreach (self::PATHS as $name) {
            $before = isset($base["upload/$name"]) ? $base["upload/$name"]->getContent() : null;
            if (str_starts_with($target, '--commit=')) {
                $after = self::fromCommit(substr($target, 9), $name);
            } else {
                $path = "$target/$name";
                if (!is_file($path) || is_link($path)) throw new RuntimeException("Missing reviewed RE5 file: $name");
                $after = file_get_contents($path);
            }
            if ($after === false || $before === $after) throw new RuntimeException("Expected RE5 change: $name");
            if ($name === 'system/startup.php' && ($before === null || $after !== str_replace(self::FROM, self::TO, $before))) {
                throw new RuntimeException('Unreviewed RE5 startup change');
            }
            if (str_ends_with($name, '.php')) PhpToken::tokenize($after, TOKEN_PARSE);
            $files[$name] = [
                'from'=>$before === null ? null : hash('sha256', $before),
                'to'=>hash('sha256', $after),
                'data'=>base64_encode($after),
            ];
        }
        return ['from'=>self::FROM, 'to'=>self::TO, 'files'=>$files];
    }

    public static function previousFiles(string $archive): array {
        $base = self::archive($archive);
        $path = sys_get_temp_dir() . '/ocn-re4-' . bin2hex(random_bytes(12)) . '.zip';
        try {
            $bytes = $base['upload/system/storage/marketplace/ocn_updater.ocmod.zip']->getContent();
            if (file_put_contents($path, $bytes) !== strlen($bytes)) throw new RuntimeException('Cannot stage original Updater');
            $zip = new PharData($path);
            $files = [];
            foreach (['patch.php', 'patch3.php', 'patch4.php', 're_index.php'] as $name) {
                $name = "system/library/$name";
                $files[$name] = $zip[$name]->getContent();
            }
            unset($zip);
            return $files;
        } finally {
            if (is_file($path)) unlink($path);
        }
    }
}
