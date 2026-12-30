<?php
declare(strict_types=1);

// The published install ZIP is read only as data.
final class Re4Bridge {
    public const BASE = 'bbe0f2c1c1b4d8ee641b1072d62d4f82927da68c1fe2ab625bba601714176c8e';
    public const FROM = '4.1.0.4.RE3';
    public const TO = '4.1.0.4.RE4';
    public const PATHS = [
        'system/library/cart/cart.php',
        'catalog/view/stylesheet/stylesheet.css',
        'catalog/view/stylesheet/stylesheet.scss',
        'system/startup.php',
    ];

    private static function archive(string $path): PharData {
        if (!is_file($path) || hash_file('sha256', $path) !== self::BASE) {
            throw new RuntimeException('Expected published RE3 ZIP');
        }
        return new PharData(realpath($path));
    }

    public static function generate(string $archive, string $target): array {
        $base = self::archive($archive);
        $manifest = json_decode($base['upload/system/ocn-integrity.json']->getContent(), true, 16, JSON_THROW_ON_ERROR);
        $files = [];
        foreach (self::PATHS as $name) {
            $before = $base["upload/$name"]->getContent();
            $after = file_get_contents("$target/$name");
            if ($after === false || $before === $after) throw new RuntimeException("Expected RE4 change: $name");
            if ($name === 'system/startup.php' && $after !== str_replace(self::FROM, self::TO, $before)) {
                throw new RuntimeException('Unreviewed RE4 startup change');
            }
            if (str_ends_with($name, '.php')) PhpToken::tokenize($after, TOKEN_PARSE);
            $files[$name] = ['from'=>hash('sha256',$before), 'to'=>hash('sha256',$after), 'data'=>base64_encode($after)];
        }
        $core = array_filter($manifest['files'], static fn($name) => !str_starts_with($name,'extension/ocn_'), ARRAY_FILTER_USE_KEY);
        return ['from'=>self::FROM, 'to'=>self::TO, 'files'=>$files, 'core'=>$core];
    }

    public static function previousFiles(string $archive): array {
        $base = self::archive($archive);
        $tmp = sys_get_temp_dir() . '/ocn-re3-' . bin2hex(random_bytes(12)) . '.zip';
        try {
            $bytes = $base['upload/system/storage/marketplace/ocn_updater.ocmod.zip']->getContent();
            if (file_put_contents($tmp, $bytes) !== strlen($bytes)) throw new RuntimeException('Cannot stage original Updater');
            $module = new PharData($tmp);
            $files = [];
            foreach (['patch.php', 'patch3.php', 're_index.php'] as $file) {
                $path = 'system/library/' . $file;
                $files[$path] = $module[$path]->getContent();
            }
            unset($module);
            return $files;
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }
}
