<?php
declare(strict_types=1);

namespace OcnUpdater;

require_once __DIR__ . '/requirements.php';
require_once __DIR__ . '/github.php';

/** Verified OCN extension contents. Never extract the archive directly into the store. */
final class Package {
    public array $files = [];
    public array $meta;
    public string $xml = '';

    private const ROUTES = [
        'product_editor' => 'module/ocn_product_editor',
        'product_variants' => 'module/ocn_product_variants',
        'cart_reminder' => 'module/ocn_cart_reminder', 'popup' => 'module/ocn_popup',
        'price_offer' => 'module/ocn_price_offer',
        'backup' => 'module/backup', 'admin' => 'other/admin', 'benefits' => 'module/benefits', 'captcha_yandex' => 'captcha/yandex',
        'bundles' => 'total/ocn_bundles', 'gifts' => 'total/ocn_gifts', 'price_drop' => 'other/price_drop',
        'recent' => 'module/ocn_recent', 'related' => 'module/ocn_related', 'callback' => 'module/ocn_callback',
        'contacts' => 'module/ocn_contacts', 'stories' => 'module/ocn_stories', 'timer' => 'module/ocn_timer',
        'cdek' => 'shipping/cdek', 'collections' => 'module/collections', 'currency_cbr' => 'currency/cbr',
        'exchange' => 'module/exchange', 'feedback' => 'module/feedback', 'filters' => 'module/filters',
        'footer' => 'module/footer', 'language_russian' => 'language/russian', 'menu_builder' => 'module/menu_builder',
        'metrika' => 'analytics/metrika', 'pochta' => 'shipping/pochta', 'popular' => 'module/popular',
        'privacy' => 'other/privacy', 'promotions' => 'module/promotions', 'quick_order' => 'module/quick_order',
        'restock' => 'module/restock', 'search' => 'other/search', 'security' => 'other/security',
        'seo' => 'other/seo', 'slider' => 'module/slider', 'theme_ai_simple' => 'theme/ai_simple',
        'updater' => 'other/updater', 'wall' => 'module/wall', 'yml' => 'feed/yml',
        'translate' => 'other/translate', 'activity' => 'other/activity', 'trash' => 'other/trash'
    ];
    private const THEME = 'ocn_theme_ai_simple';
    private const XML = 'ocmod/ocn_theme_ai_simple.ocmod.xml';

    public function __construct(string $path, string $code, string $version) {
        if (!class_exists(\ZipArchive::class) || !function_exists('token_get_all')) {
            throw new \RuntimeException('incompatible');
        }
        $route = self::ROUTES[substr($code, 4)] ?? '';
        self::verify(str_starts_with($code, 'ocn_') && $route !== '' && !is_link($path) && is_file($path));
        clearstatcache(true, $path);
        $size = filesize($path);
        self::verify($size > 0 && $size <= 8 * 1024 * 1024);
        if ($code === Github::EDITOR) {
            $expected = match ($version) {
                Github::EDITOR_FROM => Github::EDITOR_OLD_SHA,
                Github::EDITOR_TARGET => Github::EDITOR_NEW_SHA,
                default => ''
            };
            self::verify($expected !== '' && hash_file('sha256', $path) === $expected);
        }
        $zip = new \ZipArchive();
        self::verify(@$zip->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) === true);
        try {
            $this->read($zip, $code);
        } finally {
            $zip->close();
        }
        $this->manifest($code, $version);
        $required = [
            "admin/controller/$route.php", "admin/language/en-gb/$route.php",
            "admin/language/ru-ru/$route.php", "admin/view/template/$route.twig"
        ];
        $extra = match ($code) {
            self::THEME => ['assets.json', 'palettes.json', 'live.php', 'catalog/controller/startup/plain.php',
                'catalog/view/template/common/header.twig', 'catalog/view/template/common/footer.twig'],
            'ocn_language_russian' => ['admin/language/ru-ru/default.php', 'catalog/language/ru-ru/default.php',
                'admin/controller/event/translation.php', 'catalog/controller/event/translation.php'],
            'ocn_updater' => ['system/library/updater.php', 'admin/controller/event/menu.php'],
            default => ['admin/controller/kit/menu.php', 'system/library/kit/release.php']
        };
        foreach (array_merge($required, $extra) as $file) {
            self::verify(trim($this->files[$file] ?? '') !== '');
        }
        if ($code === self::THEME) {
            $this->modification($version);
        }
    }

    private static function verify(bool $ok): void {
        if (!$ok) throw new \RuntimeException('unverified');
    }

    /** Both sides must understand the same pending snapshot and the same recovery entry points. */
    public static function selfTransition(self $old, self $new, bool $ownsBridge, bool $ownsRe3 = false, bool $ownsRe4 = false, bool $ownsRe5 = false, bool $ownsRe6 = false): void {
        foreach ([$old,$new] as $pkg) {
            if (($pkg->meta['code'] ?? '') !== 'ocn_updater' || ($pkg->meta['ocn_self_update'] ?? null) !== 1
                || ($pkg->meta['ocn_schema'] ?? null) !== ['format'=>1, 'from'=>[], 'tables'=>[]]) {
                throw new \RuntimeException('incompatible');
            }
            foreach (['admin/controller/event/header.php', 'catalog/controller/cron/updater.php',
                'system/library/kit/notice.php', 'system/library/kit/kit.json',
                'system/library/activity.php', 'system/library/components.php', 'system/library/github.php',
                'system/library/package.php', 'system/library/schema.php', 'system/library/tree.php',
                'system/library/patch.php', 'system/library/re_index.php', 'system/library/recover.php'] as $file) {
                self::verify(trim($pkg->files[$file] ?? '') !== '');
            }
        }
        if (!Schema::selfVersion($old->meta['version'], $new->meta['version'])) throw new \RuntimeException('incompatible');
        // An applied RE1 bridge owns the rollback journal until its patch is rolled back.
        if ($ownsBridge && $old->files['system/library/patch.php'] !== $new->files['system/library/patch.php']) {
            throw new \RuntimeException('conflict');
        }
        foreach ([3=>$ownsRe3, 4=>$ownsRe4, 5=>$ownsRe5, 6=>$ownsRe6] as $edition=>$owns) {
            $path = "system/library/patch$edition.php";
            if ($owns && (empty($old->files[$path]) || ($new->files[$path] ?? null) !== $old->files[$path])) {
                throw new \RuntimeException('conflict');
            }
        }
    }

    private function read(\ZipArchive $zip, string $code): void {
        self::verify($zip->numFiles > 0 && $zip->numFiles <= 4096);
        $total = 0;
        $seen = $dirs = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            self::verify($stat !== false && $stat['size'] >= 0 && ($stat['encryption_method'] ?? 0) === 0);
            $total += $stat['size'];
            self::verify($total <= 32 * 1024 * 1024);
            $name = $stat['name'];
            $dir = str_ends_with($name, '/');
            $path = $dir ? substr($name, 0, -1) : $name;
            self::verify(strlen($path) <= 240 && $zip->getExternalAttributesIndex($i, $os, $attr));
            $type = ($attr >> 16) & 0170000;
            self::verify(($type === 0 || $type === ($dir ? 0040000 : 0100000)) && !($attr & 0x400));
            $parts = explode('/', $path);
            $parent = '';
            foreach ($parts as $part) {
                self::verify((bool)preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/D', $part) && !str_ends_with($part, '.') &&
                    !preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $part));
                $parent .= ($parent === '' ? '' : '/') . $part;
                $key = strtolower($parent);
                if ($parent !== $path || $dir) {
                    self::verify(!isset($seen[$key]) || $seen[$key] === 'dir');
                    self::verify(($dirs[$key] ?? $parent) === $parent);
                    $dirs[$key] = $parent;
                }
            }
            self::verify(!isset($seen[$key]) && ($dir || !isset($dirs[$key])));
            $seen[$key] = $dir ? 'dir' : 'file';
            $tree = in_array($parts[0], ['admin', 'catalog', 'system'], true);
            if ($dir) {
                self::verify($stat['size'] === 0 && ($tree || ($code === self::THEME && $path === 'ocmod')));
                continue;
            }
            $xml = $code === self::THEME && $path === self::XML;
            $ext = pathinfo($path, PATHINFO_EXTENSION);
            self::verify($xml || $path === 'install.json' ||
                (in_array($code, ['ocn_popup', Github::EDITOR], true) && in_array($path, ['LICENSE', 'LICENSE.ru.txt'], true)) ||
                ($code === self::THEME && in_array($path, ['assets.json', 'palettes.json', 'live.php'], true)) ||
                ($tree && count($parts) > 1 && ($path === 'system/library/licenses/LICENSE' ||
                in_array($ext, ['php', 'twig', 'js', 'css', 'json', 'txt', 'md', 'png', 'svg', 'woff2'], true))));
            $bytes = @$zip->getFromIndex($i, $stat['size'] + 1);
            self::verify(is_string($bytes) && strlen($bytes) === $stat['size'] && crc32($bytes) === $stat['crc']);
            if ($ext === 'php') {
                self::verify(str_contains($bytes, '<?php'));
                try {
                    token_get_all($bytes, TOKEN_PARSE);
                } catch (\ParseError $error) {
                    throw new \RuntimeException('incompatible', 0, $error);
                }
            }
            if ($xml) {
                $this->xml = $bytes;
            } else {
                $this->files[$path] = $bytes;
            }
        }
    }

    private function manifest(string $code, string $version): void {
        $meta = json_decode($this->files['install.json'] ?? '', true, 32);
        self::verify(is_array($meta) && ($meta['code'] ?? null) === $code && ($meta['version'] ?? null) === $version &&
            is_string($meta['name'] ?? null) && trim($meta['name']) !== '');
        $this->meta = $meta;
        $core = defined('VERSION') ? VERSION : '4.1.0.4';
        if ($code !== 'ocn_language_russian') {
            self::verify((bool)preg_match('/^(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){2}(?:-(?:alpha|beta|rc)\.[1-9]\d*)?$/D', $version));
        }
        if (!Requirements::package($meta, $code, $version, $core)) {
            throw new \RuntimeException('incompatible');
        }
    }

    private function modification(string $version): void {
        if (!function_exists('simplexml_load_string')) throw new \RuntimeException('incompatible');
        self::verify($this->xml !== '' && !str_contains($this->xml, "\0") &&
            !preg_match('/<!DOCTYPE|<!ENTITY/i', $this->xml));
        $xml = @simplexml_load_string($this->xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        self::verify($xml !== false && $xml->getName() === 'modification' && !$xml->getDocNamespaces(true) &&
            count($xml->code) === 1 && (string)$xml->code === self::THEME && count($xml->version) === 1 &&
            (string)$xml->version === $version && count($xml->file) === 1 &&
            (string)$xml->file['path'] === 'system/engine/loader.php' && count($xml->file->operation) > 0);
        foreach ($xml->children() as $node) {
            self::verify(in_array($node->getName(), ['name', 'description', 'code', 'version', 'author', 'link', 'file'], true));
        }
        foreach ($xml->file->children() as $operation) {
            self::verify($operation->getName() === 'operation' && count($operation->search) === 1 &&
                count($operation->add) === 1 && trim((string)$operation->search) !== '' &&
                trim((string)$operation->add) !== '' &&
                in_array((string)$operation->add['position'], ['replace', 'before', 'after'], true));
        }
    }
}
