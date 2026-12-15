<?php
/**
 * Renders setting/partials/storefront_visibility.blade.php to standalone HTML pages, one per
 * (locale x verdict arm), for a real browser contrast and RTL check.
 *
 * Preconditions: run from the repository root. APP_DEBUG is forced OFF, because with it on a
 * contrast harness measures `span.phpdebugbar-badge` and reports findings that are not in the
 * product (CLAUDE.md §6). No debug bar is loaded here at all -- this is a bare page -- and the
 * setting is forced anyway so the run can say which value it used.
 */
$root = dirname(__DIR__, 2);

putenv('APP_DEBUG=false');
$_ENV['APP_DEBUG'] = 'false';
$_SERVER['APP_DEBUG'] = 'false';

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = $argv[1] ?? sys_get_temp_dir() . '/storefront-visibility-shots';

if (! is_dir($out . '/compiled')) {
    mkdir($out . '/compiled', 0777, true);
}

/* A compiled-view directory of its own, so this script cannot race a `php artisan test` run
   sharing `storage/framework/views` in the same worktree. */
config(['app.debug' => false, 'view.compiled' => $out . '/compiled']);


/** A stand-in for StorefrontVisibility: the view only calls methods, and the real object is driven
 *  by tests/Feature/Settings/StorefrontVisibilityPanelTest. This exists to paint pixels. */
function vis(bool $indexable, bool $langs, bool $truncated): object
{
    return new class($indexable, $langs, $truncated) {
        public function __construct(private bool $i, private bool $l, private bool $t) {}
        public function isIndexable(): bool { return $this->i; }
        public function robotsDirective(): string { return $this->i ? 'index, follow' : 'noindex, nofollow'; }
        public function sitemapUrl(): string { return 'https://shop.example.com/demo-store/sitemap.xml'; }
        public function robotsUrl(): string { return 'https://shop.example.com/robots.txt'; }
        public function sitemapIndexUrl(): string { return 'https://shop.example.com/sitemap.xml'; }
        public function publishedCounts(): array { return ['pages' => 8, 'categories' => 12, 'products' => 240, 'articles' => 3, 'custom_pages' => 2]; }
        public function publishedTotal(): int { return 265; }
        public function isTruncated(): bool { return $this->t; }
        public function truncatedCount(): int { return 1240; }
        public function cap(): int { return 5000; }
        public function storedLanguage(): string { return 'arabic!'; }
        public function publishesLanguageVersions(): bool { return $this->l; }
        public function languageVersions(): array
        {
            return [
                'ar' => 'https://shop.example.com/demo-store/home?lang=ar',
                'en' => 'https://shop.example.com/demo-store/home?lang=en',
                'x-default' => 'https://shop.example.com/demo-store/home',
            ];
        }
    };
}


$css = file_get_contents($root . '/public/css/store-syria-ds.css');

$arms = [
    'good' => vis(true, true, false),
    'bad'  => vis(false, false, true),
];

foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $dir) {
    app()->setLocale($locale);

    foreach ($arms as $arm => $v) {
        $body = view('setting.partials.storefront_visibility', ['ssVisibility' => $v])->render();

        foreach (['light', 'dark'] as $theme) {
            $attr = $theme === 'dark' ? ' data-ss-theme="dark"' : '';
            $html = "<!doctype html>\n<html lang=\"{$locale}\" dir=\"{$dir}\"{$attr}>\n<head><meta charset=\"utf-8\">"
                . "<title>storefront visibility {$locale} {$arm} {$theme}</title><style>{$css}</style>"
                . "<style>body{margin:0;padding:24px;background:var(--ss-bg);color:var(--ss-fg)}</style></head>\n"
                . "<body>\n{$body}\n</body></html>\n";
            $name = "visibility-{$locale}-{$arm}-{$theme}.html";
            file_put_contents("{$out}/{$name}", $html);
            printf("wrote %s (%d bytes)\n", $name, strlen($html));
        }
    }
}

printf("app.debug = %s\n", var_export(config('app.debug'), true));
