<?php
declare(strict_types=1);

final class Re6Bridge {
    public const BASE = 'c15b41e79541ed8e574226a4a732983eac4b6e6b1dc7d316481f15ee3dc3734b';
    public const FROM = '4.1.0.4.RE5';
    public const TO = '4.1.0.4.RE6';
    public const PATHS = [
        'system/library/re_jobs.php',
        'admin/controller/ocn/tools.php',
        'admin/view/template/ocn/tools.twig',
        'admin/language/ru-ru/ocn/tools.php',
        'admin/language/en-gb/ocn/tools.php',
        'cron.php',
        'catalog/model/catalog/product.php',
        'system/startup.php',
    ];

    private static function archive(string $path): PharData {
        if (!is_file($path) || hash_file('sha256', $path) !== self::BASE) {
            throw new RuntimeException('Expected published RE5 ZIP');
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
        if (proc_close($process) !== 0 || $bytes === false) throw new RuntimeException("Cannot read reviewed RE6 file: $name");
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
                if (!is_file($path) || is_link($path)) throw new RuntimeException("Missing reviewed RE6 file: $name");
                $after = str_replace("\r\n", "\n", file_get_contents($path));
            }
            if ($before === $after && $name !== 'system/startup.php') continue;
            if ($after === false || $before === $after) throw new RuntimeException("Expected RE6 change: $name");
            if ($name === 'system/startup.php' && ($before === null || $after !== str_replace(self::FROM, self::TO, $before))) {
                throw new RuntimeException('Unreviewed RE6 startup change');
            }
            if (str_ends_with($name, '.php')) PhpToken::tokenize($after, TOKEN_PARSE);
            $files[$name] = [
                'from'=>$before === null ? null : hash('sha256', $before),
                'to'=>hash('sha256', $after),
                'data'=>base64_encode($after),
            ];
        }
        return ['from'=>self::FROM, 'to'=>self::TO, 'schema'=>['lazy'=>['re6_job','re6_domain'], 'rollback'=>'keep'], 'files'=>$files];
    }

    public static function previousFiles(string $archive): array {
        $base = self::archive($archive);
        $path = sys_get_temp_dir() . '/ocn-re5-' . bin2hex(random_bytes(12)) . '.zip';
        try {
            $bytes = $base['upload/system/storage/marketplace/ocn_updater.ocmod.zip']->getContent();
            if (file_put_contents($path, $bytes) !== strlen($bytes)) throw new RuntimeException('Cannot stage original Updater');
            $zip = new PharData($path);
            $files = [];
            foreach (['patch.php', 'patch3.php', 'patch4.php', 'patch5.php', 're_index.php'] as $name) {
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
