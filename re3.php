<?php
declare(strict_types=1);

// Build time only. A release ZIP is data, never a source of executable PHP.
final class Re3Bridge {
    public const BASE = '1f8bd9aaee72a4c674d271fa3da59c932e4f63d333907e6fc6113b5825d41bee';
    public const LEGACY = '8918bb1cab19f8711ce619f800ac2ffe1f6120ab637fcacf901475ba3f65d533';
    public const MOBILE_MANIFEST = 'a895a079cfa1dbd8aae89bf314a6b52aac1ea4def025b046519f3f95e0c7248f';

    public static function generate(string $archive, string $target, bool $freshInstall = false): array {
        if (!is_file($archive) || hash_file('sha256', $archive) !== self::BASE) {
            throw new RuntimeException('Expected original RE2 ZIP');
        }
        $base = new PharData(realpath($archive));
        $manifest = 'system/ocn-integrity.json';
        $start = 'system/startup.php';
        $thumbnail = 'system/library/re_thumbnail.php';
        $core = ['system/library/mail/smtp.php','catalog/controller/checkout/confirm.php', 'system/library/re_scheduler.php', $thumbnail, 'catalog/model/tool/image.php',
            'catalog/model/catalog/product.php', $start];
        $css = 'catalog/view/stylesheet/stylesheet.css';
        $previous = $base["upload/$manifest"]->getContent();
        $old = json_decode($previous, true, 16, JSON_THROW_ON_ERROR);
        $new = json_decode(file_get_contents("$target/$manifest"), true, 16, JSON_THROW_ON_ERROR);
        if ($new['version'] !== '4.1.0.4.RE3' || $new['packages']['ocn_admin'] !== ($freshInstall ? '1.2.0' : '1.1.0')) {
            throw new RuntimeException('Unexpected RE3 Admin version for this build mode');
        }
        // On fresh installs RE verifies Admin separately against the published ZIP.
        // Keep the original RE2 manifest (including Admin) for recovery.
        foreach ([$old,$new] as $i => $data) {
            foreach ($data['packages'] as $code => $_) {
                if (($freshInstall && $i) || $code !== 'ocn_admin') unset($data['packages'][$code]);
            }
            foreach ($data['files'] as $name => $_) {
                if (str_starts_with($name,'extension/ocn_') && (($freshInstall && $i) || !str_starts_with($name,'extension/ocn_admin/'))) {
                    unset($data['files'][$name]);
                }
            }
            if (!$i) {
                $reduced = json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) . "\n";
                $expected = $data;
                if ($freshInstall) {
                    unset($expected['packages']['ocn_admin']);
                    $expected['files'] = array_filter($expected['files'], static fn($name) => !str_starts_with($name,'extension/ocn_admin/'), ARRAY_FILTER_USE_KEY);
                }
                $expected['version'] = '4.1.0.4.RE3';
                foreach ($core as $name) {
                    if (!is_file("$target/$name")) throw new RuntimeException("Missing RE3 file: $name");
                    $expected['files'][$name] = hash_file('sha256', "$target/$name");
                }
                ksort($expected['files'], SORT_STRING);
            } elseif ($data !== $expected) {
                throw new RuntimeException('RE3 core or Admin changed outside the reviewed migration');
            }
        }
        $files = [];
        foreach ([$css,...$core] as $name) {
            $before = $name === $thumbnail ? null : $base["upload/$name"]->getContent();
            $after = file_get_contents("$target/$name");
            if (!$after || $before === $after) throw new RuntimeException("Expected change: $name");
            if ($name === $start && $after !== str_replace('4.1.0.4.RE2','4.1.0.4.RE3',$before)) {
                throw new RuntimeException('Unreviewed startup change');
            }
            $files[$name] = ['from'=>$before === null ? null : hash('sha256',$before),'to'=>hash('sha256',$after),'data'=>base64_encode($after)];
        }
        return ['from'=>'4.1.0.4.RE2', 'to'=>'4.1.0.4.RE3', 'admin'=>'1.1.0', 'files'=>$files,
            'manifests'=>[hash('sha256',$previous),hash('sha256',$reduced),self::MOBILE_MANIFEST]];
    }

    public static function legacy(string $archive): string {
        if (hash_file('sha256', $archive) !== self::BASE) throw new RuntimeException('Expected original RE2 ZIP');
        $zip = new PharData(realpath($archive));
        $tmp = tempnam(sys_get_temp_dir(), 're2');
        try {
            file_put_contents($tmp, $zip['upload/system/storage/marketplace/ocn_updater.ocmod.zip']->getContent());
            $module = new ZipArchive();
            if ($module->open($tmp) !== true) throw new RuntimeException('Invalid Updater');
            $patch = $module->getFromName('system/library/patch.php');
            $module->close();
            if (!$patch || hash('sha256',$patch) !== self::LEGACY) throw new RuntimeException('Wrong RE1 bridge');
            return $patch;
        } finally { unlink($tmp); }
    }
}
