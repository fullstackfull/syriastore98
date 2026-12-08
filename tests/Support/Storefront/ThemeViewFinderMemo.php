<?php

namespace Tests\Support\Storefront;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\View\View;
use Qirolab\Theme\Theme;

/**
 * DID THIS TEST RENDER ONE THEME'S STOREFRONT VIEW WHILE A DIFFERENT THEME WAS ACTIVE?
 *
 * THE DEFECT THIS WATCHES FOR IS IN THE FRAMEWORK, NOT IN THIS PROJECT, AND IT HAS NO
 * PRODUCTION CONSEQUENCE -- WHICH IS EXACTLY WHY IT HAD TO BE WATCHED FROM THE TEST SIDE.
 *
 * `Qirolab\Theme\Theme::set()` -> `ThemeViewFinder::setActiveTheme()` -> `clearThemes()` then
 * `registerTheme()` -> `Illuminate\View\FileViewFinder::prependLocation()`. `FileViewFinder`
 * MEMOISES every resolved view name in its own `$views` array, and neither `prependLocation()`
 * nor `setPaths()` clears that memo. So within ONE php process the FIRST theme to resolve a view
 * name owns that name for every later resolution, whatever theme is active by then.
 *
 * Production never notices: php-fpm builds a container per request and `laravel/octane` does not
 * appear in `composer.json` (measured: zero occurrences), so no two storefront requests share a
 * view finder there. A PHPUnit test METHOD is the opposite -- `Illuminate\Foundation\Testing\
 * TestCase::refreshApplication()` runs once per method, so every `$this->get()` inside one method
 * shares one finder and one memo. The blast radius is therefore a test method, not a file.
 *
 * AND THE BLAST RADIUS IS NOT JUST THE HOME PAGE. Every one of the three themes carries its own
 * `front_end/layouts/app.blade.php`, `front_end/partison/header.blade.php`, `footer.blade.php`,
 * `components/product-card.blade.php`, `components/product-card-button.blade.php`,
 * `components/search-popup.blade.php`, `components/header-button.blade.php`,
 * `components/blog-card.blade.php` and `main_file.blade.php`; `front_end/common/menu`,
 * `offer`, `sale`, `subscribe`, `product_slider` and `announcement` exist in two of the three.
 * So a second storefront render under a different theme takes the first theme's LAYOUT, HEADER,
 * FOOTER and PRODUCT CARD -- i.e. a test asserting on a theme's own markup is measuring the
 * wrong theme, and nothing says so: the page still renders and the status is still 200.
 *
 * WHY THIS WATCHES THE MISMATCH RATHER THAN COUNTING THEMES. "Two themes rendered in one method
 * without a flush" is the cause; serving theme A's file while theme B is active is the effect,
 * and only the effect is a defect. Keying the guard on the effect means a method that renders two
 * themes but shares no view name between them is not accused of anything, and a method that
 * flushes the memo between renders passes without having to declare that it did. Measured on this
 * repository: every pair of themes shares `front_end/layouts/app.blade.php`, so any method that
 * really does render two themes' storefront pages without flushing trips this -- the precise
 * trigger is not a weaker one here.
 *
 * THE REMEDY IN A TEST IS ONE LINE, BEFORE THE SECOND RENDER:
 *
 *     $this->app['view']->getFinder()->flush();
 *
 * Found 2026-12-06 by a mutation that should have failed and did not: with greentic's collection
 * slot removed from greentic's own `main_file.blade.php`, a greentic store's home page still
 * rendered the slot, because it was rendering stylique's `main_file.blade.php`
 * (`ProductCollectionStorefrontSlotTest`).
 */
final class ThemeViewFinderMemo
{
    /** @var list<array{theme: string, name: string, path: string, reason: string}> */
    private static array $mismatches = [];

    /** @var array<string, true> */
    private static array $themesThatRendered = [];

    /** @var array<string, bool>|null */
    private static ?array $overrideExists = null;

    private static ?string $ledger = null;

    /**
     * Record every theme-overridable view resolution of this test, and whether it came from the
     * theme that was active at the time.
     *
     * A wildcard view composer is the observation point because it is the one place that sees the
     * view's RESOLVED PATH (`View::getPath()`) next to its NAME. The finder's own memo is private
     * and reading the paths list afterwards cannot say which file a name actually resolved to.
     */
    public static function watch(Application $app): void
    {
        self::$mismatches = [];
        self::$themesThatRendered = [];

        $base = (string) config('theme.base_path');

        if ($base === '' || ! is_dir($base)) {
            return;
        }

        $app['view']->composer('*', static function (View $view) use ($base): void {
            $path = (string) $view->getPath();

            // Cheap gate first: only a view that lives in a theme tree, or one a theme could have
            // overridden, can be wrong. Everything else is the admin panel and most of the suite.
            $inTheme = str_starts_with($path, $base . DIRECTORY_SEPARATOR);
            $name = (string) $view->name();

            if (! $inTheme && ! self::couldBeThemed($name)) {
                return;
            }

            // THE RECORDER MUST NEVER BE THE REASON A TEST FAILS. This runs inside a view composer
            // on EVERY view of EVERY test, so a container that has no `theme.finder` binding -- a
            // test that swaps providers, a partially booted app -- would otherwise turn a render
            // into an exception. A watcher that cannot read the active theme records nothing, which
            // is the same disposition as a test that renders no storefront page at all.
            try {
                $active = (string) (Theme::active() ?? '');
            } catch (\Throwable) {
                return;
            }

            if ($active === '') {
                return;
            }

            if ($inTheme) {
                $themeOfFile = explode(DIRECTORY_SEPARATOR, substr($path, strlen($base) + 1))[0];
                self::$themesThatRendered[$themeOfFile] = true;

                if ($themeOfFile !== $active) {
                    self::$mismatches[] = [
                        'theme' => $active,
                        'name' => $name,
                        'path' => $path,
                        'reason' => "resolved to theme `{$themeOfFile}` while `{$active}` was the active theme",
                    ];
                }

                return;
            }

            // The other direction: the active theme DOES carry an override for this name, and the
            // render took the fallback anyway, because a theme without that override resolved the
            // name first.
            $override = $base . DIRECTORY_SEPARATOR . $active . DIRECTORY_SEPARATOR . 'views'
                . DIRECTORY_SEPARATOR . str_replace('.', DIRECTORY_SEPARATOR, $name) . '.blade.php';

            if (self::fileExists($override) && $override !== $path) {
                self::$themesThatRendered[$active] = true;
                self::$mismatches[] = [
                    'theme' => $active,
                    'name' => $name,
                    'path' => $path,
                    'reason' => "took the fallback while `{$active}` carries its own copy at {$override}",
                ];
            }
        });
    }

    /**
     * The failure text, or null when this test resolved every theme view from the theme that was
     * active at the time.
     */
    public static function describeMismatches(string $test): ?string
    {
        if (self::$ledger !== null) {
            self::record($test);
        }

        if (self::$mismatches === []) {
            return null;
        }

        $lines = [];
        $seen = [];

        foreach (self::$mismatches as $mismatch) {
            $key = $mismatch['theme'] . '|' . $mismatch['name'] . '|' . $mismatch['path'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $lines[] = '  - `' . $mismatch['name'] . '` ' . $mismatch['reason'];
        }

        return "{$test} rendered more than one theme's storefront views in one process, and the "
            . "view finder's memo served the wrong theme's file:\n"
            . implode("\n", $lines)
            . "\n\nThis is the FileViewFinder memo described on Tests\\Support\\Storefront\\"
            . "ThemeViewFinderMemo. The test is measuring a theme it did not mean to measure. "
            . "Flush the memo before the second render:\n"
            . "    \$this->app['view']->getFinder()->flush();";
    }

    /**
     * DISCARD WHAT THIS TEST RECORDED, so that `tearDown()` has nothing to fail on.
     *
     * THERE IS EXACTLY ONE LEGITIMATE CALLER AND IT IS THE GUARD'S OWN TEST, which has to trip the
     * detector on purpose to prove it detects anything. Any other caller is a test switching the
     * guard off for itself, which is the failure mode this whole slice exists to remove -- so
     * `ThemeViewFinderMemoGuardTest::test_the_escape_hatch_has_exactly_one_caller()` censuses the
     * call sites and fails when a second one appears.
     */
    public static function forget(): void
    {
        self::$mismatches = [];
        self::$themesThatRendered = [];
    }

    /** @return list<string> */
    public static function themesThatRendered(): array
    {
        $themes = array_keys(self::$themesThatRendered);
        sort($themes);

        return $themes;
    }

    /**
     * CENSUS MODE. With `SS_THEME_MEMO_LEDGER` pointing at a file, every test that rendered a
     * theme view appends one json line to it and nothing fails. That is how the suspect set was
     * enumerated the safe-set way -- by measuring what each test really rendered rather than by
     * grepping for a spelling of `Theme::set` that a fixture need not use.
     */
    public static function useLedgerFromEnvironment(): void
    {
        $ledger = getenv('SS_THEME_MEMO_LEDGER');

        self::$ledger = is_string($ledger) && $ledger !== '' ? $ledger : null;
    }

    public static function isLedgerMode(): bool
    {
        return self::$ledger !== null;
    }

    private static function record(string $test): void
    {
        if (self::$themesThatRendered === [] && self::$mismatches === []) {
            return;
        }

        file_put_contents(self::$ledger, json_encode([
            'test' => $test,
            'themes' => self::themesThatRendered(),
            'mismatches' => self::$mismatches,
        ]) . "\n", FILE_APPEND);
    }

    private static function couldBeThemed(string $name): bool
    {
        return str_starts_with($name, 'front_end.')
            || str_starts_with($name, 'components.')
            || $name === 'main_file';
    }

    private static function fileExists(string $path): bool
    {
        if (self::$overrideExists === null) {
            self::$overrideExists = [];
        }

        return self::$overrideExists[$path] ??= is_file($path);
    }
}
