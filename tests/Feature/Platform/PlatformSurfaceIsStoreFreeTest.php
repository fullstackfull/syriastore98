<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScansDeclaredStoreReaders;
use Tests\TestCase;

/**
 * THE PLATFORM SITE HAS NO TENANT, SO NOTHING IT RENDERS MAY READ ONE PRINCIPAL'S STORE.
 * =================================================================================================
 *
 * `storesyria.com` is the company's own site. It has no `store_id`, no merchant and, on its public
 * pages, no signed-in principal it should care about. Every setting it shows belongs to the
 * platform operator.
 *
 * THIS GUARD EXISTS BECAUSE OF A HAZARD THAT WAS REPORTED RATHER THAN HIT, and the reason it was
 * reported is that the obvious helper is the wrong one. `Utility`-style logo helpers read
 * `getAdminAllSetting()`, which resolves `auth()->user()`'s own store:
 *
 *     function light_logo() {
 *         if (\Auth::check()) { $company_settings = getAdminAllSetting();  ... }
 *         else               { $admin_settings   = getSuperAdminAllSetting(); ... }
 *     }
 *
 * So `light_logo()` on a public page serves the PLATFORM's mark to a visitor and **a signed-in
 * merchant's own mark to that merchant** — registration is open and `web` is a separate session
 * from `customers`, so a visitor can hold a panel login while reading the company's home page.
 * `PlatformSiteStructuredData` publishes no `logo` for exactly this reason and pins the absence,
 * but the next person to add a platform page will reach for the same helper, and nothing was
 * stopping them.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS ENUMERATED, AND THE DANGEROUS SET IS **DERIVED** — NEITHER IS A GUESSED LIST
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md's rule is *"when a census hunts for something dangerous, enumerate the SAFE SET
 * instead"*, because a list of forbidden names is always short by the one nobody thought of. A
 * forbidden-helper-name list would have been exactly that: asked to name the store-scoped helpers I
 * would have written `getAdminAllSetting`, `light_logo` and `dark_logo` and stopped. **Measured,
 * there are THIRTEEN**, and the ones I would have missed are the ones a page is most likely to
 * reach for: `currency_format_with_sym`, `order_currency_format_with_sym`, `SetNumberFormat`,
 * `admin_setting`, `sidebar_logo`, `check_file`, `multi_upload_file`, `delete_file`,
 * `delete_folder`. `check_file` is the sharpest of them — it looks like a filesystem predicate and
 * it reads the signed-in principal's storage settings.
 *
 * So BOTH axes are computed:
 *
 *   1. THE DANGEROUS SET IS DERIVED FROM SOURCE, to a fixed point. Every global function defined in
 *      `app/Helper/helper.php` whose body calls a store-scoped bag reader is store-scoped, and so is
 *      every function that calls one of those. A new helper that reads the principal's store joins
 *      the set with no edit to this file. (Measured: the closure settles after one pass and adds
 *      nothing beyond the direct callers — asserted, not assumed, because "the transitive step found
 *      nothing" and "the transitive step does not run" look identical in a green test.)
 *
 *   2. THE SAFE SET IS THE ALLOWLIST THAT MATTERS, and it is small enough to be closed:
 *      `app/Helper/helper.php` defines **87** global functions and the whole platform surface names
 *      **three**. Any other one — including a store-scoped helper that axis 1's derivation cannot
 *      see, because it reads `auth()->user()->store_id` directly instead of going through a bag
 *      reader — is red by default.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND THE POPULATION IS DERIVED TOO, FROM THE ROUTE TABLE RATHER THAN FROM A LIST
 * -------------------------------------------------------------------------------------------------
 *
 * `ScansDeclaredStoreReaders` records that the one axis it leaves as an enumeration — *which places
 * a reader can live in* — is the axis that produced the hole it was built to replace. So the
 * platform surface here is not a list of files: it is every controller behind a route named
 * `platform.*`, read from the live router, plus every Blade file under `resources/views/platform`.
 * A new platform route brings its controller into the census the moment it is declared. Measured:
 * **16 controllers and 25 views**.
 *
 * THE OPERATOR SCREENS ARE IN SCOPE DELIBERATELY, and it is worth saying why rather than leaving it
 * to look like over-reach. `platform.documentation.*`, `platform.approvals.*` and the SuperAdmin
 * screens sit behind authentication, so `getAdminAllSetting()` there resolves the OPERATOR's own
 * store — which is a real bag, which is why the call would look correct, and which is still not
 * "the platform". An operator who switches `current_store` would change what those screens report
 * about the platform. Measured at **zero** mentions across all 41 files before this guard was
 * written, so nothing was grandfathered in.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS CANNOT SEE, STATED RATHER THAN LEFT TO BE DISCOVERED
 * -------------------------------------------------------------------------------------------------
 *
 *  - IT IS NOT A CALL GRAPH. A platform controller calling a first-party service that itself reads
 *    the principal's store is invisible here: axis 1's closure runs inside `app/Helper/helper.php`
 *    only. Axis 2 narrows that gap for the helper population and closes nothing outside it.
 *  - THE STOREFRONT IS OUT OF SCOPE, and not by oversight. Each theme's `views` directory and
 *    (the wildcard path is written out in words here on purpose: a star followed by a slash
 *    CLOSES a PHP block comment, which is how the first version of this docblock produced a
 *    parse error at the line that was explaining something else)
 *    `resources/views/front_end` serve ONE store's shop, where the store is the subject rather
 *    than the leak — but the principal there is a shopper on the `customers` guard while
 *    `getAdminAllSetting()` reads the `web` guard, so the same helper is wrong there for a
 *    different reason. That needs its own instrument with its own safe set, and asserting it here
 *    on this one's premises would be the wrong shape.
 *  - A NAME CAN BE WRITTEN SO THAT IT IS NOT A NAME. `('get' . 'AdminAllSetting')()` carries no
 *    matching token. That is an evasion rather than an accident, which is the same disposition
 *    `ScansDeclaredStoreReaders` records for the same hole.
 *
 * Comments are stripped before every assertion, and here that is load-bearing rather than
 * hygienic: `platform/layout.blade.php` and `platform/contact.blade.php` each explain, in prose,
 * that `getSuperAdminAllSetting()` is used *"unlike `getAdminAllSetting()`"*. Measured — an
 * unstripped scan reports both files as store-scoped readers, which is two false findings in a
 * safe set, and a false row in a safe set is a licence.
 */
class PlatformSurfaceIsStoreFreeTest extends TestCase
{
    use ScansDeclaredStoreReaders;

    /** Where the global helpers live. The derivation reads this file; it does not list its names. */
    private const HELPERS = 'app/Helper/helper.php';

    /**
     * The two bag readers the derivation starts from.
     *
     * These are seeds, not the answer: they are the functions that resolve a settings bag from the
     * signed-in principal rather than from the operator. Everything else in the set is computed.
     */
    private const SEEDS = ['getAdminAllSetting', 'getCompanyAllSetting'];

    /**
     * The whole set, measured, so the derivation can be checked in BOTH directions.
     *
     * A derivation nothing compares against is a derivation that can quietly start returning two
     * names. If this list and the computed set disagree, read the diff before editing either: a new
     * name here is a new hazard the guard now covers, and a missing one means a helper stopped
     * reading the principal's store, which is good news that still has to be noticed.
     */
    private const STORE_SCOPED = [
        'SetNumberFormat',
        'admin_setting',
        'check_file',
        'currency_format_with_sym',
        'dark_logo',
        'default_currency_format_with_sym',
        'delete_file',
        'delete_folder',
        'getAdminAllSetting',
        'getCompanyAllSetting',
        'light_logo',
        'multi_upload_file',
        'order_currency_format_with_sym',
        'sidebar_logo',
    ];

    /**
     * THE ONE STORE-SCOPED NAME A PLATFORM FILE MAY CARRY, AND THE CASE THAT LICENSES IT.
     *
     * `default_currency_format_with_sym()` is store-capable in ONE of its two limbs -- the one
     * handed a `$store_id`, which since GAP-529 really does read that store's bag. The platform
     * views call the other limb, and `test_premise_the_platform_price_formatter_is_never_passed_a_store_id`
     * is what asserts they keep doing so.
     *
     * So the licence is keyed to that case BY METHOD NAME, not by a line and not by prose, and the
     * case below refuses to honour it if the method is gone or if the helper has left STORE_SCOPED.
     * An exemption whose basis has been deleted is worse than no exemption at all, because it reads
     * as something somebody reviewed.
     *
     * @var array<string, string> helper name => the test method that makes it safe here
     */
    private const PLATFORM_FILE_EXEMPT = [
        'default_currency_format_with_sym' =>
            'test_premise_the_platform_price_formatter_is_never_passed_a_store_id',
    ];

    /**
     * THE SAFE SET: the only global helpers the platform surface may name, with why each is
     * store-free. Three of the eighty-seven.
     */
    private const STORE_FREE_HELPERS = [
        'getSuperAdminAllSetting' => 'reads the SUPER ADMIN\'s own settings — `User::where(\'type\', '
            . '\'super admin\')->first()` and that row\'s `current_store` — so it answers the same '
            . 'bag for every visitor, signed in or not. It is the correct reader for this site, '
            . 'and the two views that use it wrap it in a try/catch because the platform site must '
            . 'render on an installation where neither the Setting rows nor the operator exist yet.',
        'withoutPageExposedCredentials' => 'takes an array and unsets one key. It reads nothing and '
            . 'has no principal. It is here because `getSuperAdminAllSetting()` returns the RAW bag, '
            . 'and a vendored view once printed its `password` row into a page (P1-SEC-22).',
        'default_currency_format_with_sym' => 'is the ONE entry here that is store-CAPABLE, and '
            . 'it is permitted only because a second case holds. Handed no store id it formats '
            . 'through `getSuperAdminAllSetting()` -- the platform\'s own currency settings, which '
            . 'is what a plan price on the pricing page is denominated in. Handed one it formats '
            . 'through `getAdminAllSetting(null, $store_id)`, that store\'s own bag, which is why '
            . 'the name is in STORE_SCOPED as well and why PLATFORM_FILE_EXEMPT keys its licence to '
            . 'the premise case. Until GAP-529 this entry said the store limb reached '
            . '`getSuperAdminAllSetting()` too and that the argument was discarded: TRUE when '
            . 'written, false now, which is the worst shape a stale claim takes -- a correct '
            . 'conclusion resting on a mechanism that has gone.',
    ];

    /** @return array<string, string> helper name => its body, comments stripped */
    private function helperBodies(): array
    {
        $tokens = token_get_all($this->sourceWithoutComments(self::HELPERS));
        $tokens = array_values(array_filter(
            $tokens,
            static fn ($t) => ! is_array($t) || ! in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)
        ));

        $count = count($tokens);
        $bodies = [];

        for ($i = 0; $i < $count; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $j = $i + 1;

            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }

            if ($j >= $count || ! is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;       // a closure, or `function &name`
            }

            $name = $tokens[$j][1];
            $depth = 0;
            $started = false;
            $body = '';

            for ($k = $j; $k < $count; $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];

                if ($text === '{') {
                    $depth++;
                    $started = true;
                } elseif ($text === '}') {
                    $depth--;

                    if ($started && $depth === 0) {
                        break;
                    }
                }

                if ($started) {
                    $body .= $text;
                }
            }

            $bodies[$name] = $body;
        }

        return $bodies;
    }

    /**
     * The store-scoped helpers, to a fixed point, and how many passes it took.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function derivedStoreScoped(): array
    {
        $bodies = $this->helperBodies();
        $scoped = array_fill_keys(self::SEEDS, true);
        $passes = 0;

        do {
            $passes++;
            $before = count($scoped);

            foreach ($bodies as $name => $body) {
                if (isset($scoped[$name])) {
                    continue;
                }

                foreach (array_keys($scoped) as $reader) {
                    if (preg_match('~\b' . preg_quote($reader, '~') . '\s*\(~', $body) === 1) {
                        $scoped[$name] = true;

                        break;
                    }
                }
            }
        } while (count($scoped) > $before && $passes < 20);

        $names = array_keys($scoped);
        sort($names);

        return [$names, $passes];
    }

    /**
     * Every file the platform surface is built from, as repository-relative paths.
     *
     * Derived: the controllers come from the live router, the views from the tree.
     *
     * @return list<string>
     */
    private function platformSurface(): array
    {
        $root = $this->readerTreeRoot();
        $paths = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if ($name === null || ! str_starts_with($name, 'platform.')) {
                continue;
            }

            $action = $route->getActionName();

            if ($action === 'Closure') {
                continue;       // a closure route has no file of its own to scan
            }

            [$class] = explode('@', $action);

            try {
                $file = (new \ReflectionClass($class))->getFileName();
            } catch (\Throwable $e) {
                continue;
            }

            if (is_string($file) && str_starts_with($file, $root)) {
                $paths[ltrim(substr($file, strlen($root)), '/')] = true;
            }
        }

        $views = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/resources/views/platform', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($views as $view) {
            if ($view->isFile() && str_ends_with($view->getFilename(), '.blade.php')) {
                $paths[ltrim(substr($view->getPathname(), strlen($root)), '/')] = true;
            }
        }

        $list = array_keys($paths);
        sort($list);

        return $list;
    }

    #[Test]
    public function test_premise_the_platform_surface_is_derived_from_the_route_table(): void
    {
        $surface = $this->platformSurface();

        $controllers = array_values(array_filter($surface, static fn ($p) => str_starts_with($p, 'app/')));
        $views = array_values(array_filter($surface, static fn ($p) => str_starts_with($p, 'resources/')));

        /* Not an equality, deliberately: a lane adding a platform route SHOULD widen this census,
           and a figure asserted exactly would make that lane edit this file for no reason. A floor
           catches the failure that matters — the router answering nothing, which would make every
           assertion below vacuous. */
        $this->assertGreaterThanOrEqual(10, count($controllers),
            'The router returned almost no `platform.*` controllers, so this census has no '
            . 'population and everything below it passes for the wrong reason.');
        $this->assertGreaterThanOrEqual(20, count($views),
            'resources/views/platform holds almost no Blade files, so the view half of this '
            . 'census is empty.');

        /* The three entry points by name, so a refactor that moves the public site out from under
           this census is a red test rather than a quiet reduction in what it covers. */
        foreach ([
            'app/Http/Controllers/PlatformSiteController.php',
            'app/Http/Controllers/PlatformDocsController.php',
            'app/Http/Controllers/Seo/PlatformSitemapController.php',
            'resources/views/platform/layout.blade.php',
        ] as $expected) {
            $this->assertContains($expected, $surface,
                "{$expected} is not in the derived platform surface. Either it no longer serves a "
                . '`platform.*` route, or the derivation is broken.');
        }
    }

    #[Test]
    public function test_premise_the_store_scoped_helper_set_is_derived_and_not_guessed(): void
    {
        [$derived, $passes] = $this->derivedStoreScoped();

        $this->assertSame(self::STORE_SCOPED, $derived,
            "The helpers that reach a store have changed.\n"
            . "  declared: " . implode(', ', self::STORE_SCOPED) . "\n"
            . "  derived:  " . implode(', ', $derived) . "\n"
            . 'A NEW name is a new hazard this guard now covers — add it here and check no platform '
            . 'file calls it. A MISSING name means a helper stopped reading the signed-in '
            . "principal's store, which is good news that still has to be recorded.");

        /* THE CLOSURE RUNS. "The transitive step found nothing" and "the transitive step does not
           run" are the same green test, so the pass count is asserted: a fixed point is reached in
           2 passes, which is one productive pass plus the pass that proves it settled. If a future
           helper calls `light_logo()` without naming a bag reader, this becomes 3 and the derivation
           is what noticed. */
        $this->assertSame(2, $passes,
            "The derivation settled after {$passes} pass(es), not 2. More passes means a helper now "
            . 'reaches a store at one remove, which is exactly what the closure is for; fewer would '
            . 'mean it is not running.');

        /* And each derived name really does reach a seed, so the set cannot be padded. */
        $bodies = $this->helperBodies();

        foreach ($derived as $name) {
            if (in_array($name, self::SEEDS, true)) {
                continue;
            }

            $this->assertArrayHasKey($name, $bodies, "{$name} is not defined in " . self::HELPERS);

            $reaches = false;

            foreach ($derived as $reader) {
                if ($reader !== $name
                    && preg_match('~\b' . preg_quote($reader, '~') . '\s*\(~', $bodies[$name]) === 1) {
                    $reaches = true;

                    break;
                }
            }

            $this->assertTrue($reaches,
                "{$name} is in the store-scoped set but its body calls none of the others, so the "
                . 'derivation has started including functions for some other reason.');
        }
    }

    #[Test]
    public function test_no_platform_file_names_a_store_scoped_setting_reader(): void
    {
        /* THE EXEMPTION'S BASIS IS CHECKED BEFORE THE EXEMPTION IS HONOURED, in both directions:
           the helper must still be one this file calls store-scoped, and the case that licenses it
           must still exist under that name. Either missing and the licence is void. */
        foreach (self::PLATFORM_FILE_EXEMPT as $helper => $case) {
            $this->assertContains($helper, self::STORE_SCOPED,
                "{$helper} is exempt from this case but is no longer in STORE_SCOPED, so the "
                . 'exemption narrows nothing and should be deleted rather than left behind.');

            $this->assertTrue(method_exists($this, $case),
                "{$helper} is exempt from this case because {$case}() bounds the hazard, and that "
                . 'method no longer exists. Restore it or withdraw the exemption -- do not leave a '
                . 'licence whose reason has been deleted.');
        }

        $offenders = [];

        foreach ($this->platformSurface() as $relative) {
            $tokens = array_values(array_diff(
                $this->tokensIn(
                    $this->sourceWithoutComments($relative),
                    self::STORE_SCOPED
                ),
                array_keys(self::PLATFORM_FILE_EXEMPT)
            ));

            if ($tokens !== []) {
                $offenders[$relative] = $tokens;
            }
        }

        $this->assertSame([], $offenders,
            "A platform file reaches one principal's store:\n  "
            . implode("\n  ", array_map(
                static fn ($p, $t) => $p . ' -> ' . implode(', ', $t),
                array_keys($offenders),
                $offenders
            ))
            . "\n\nThe platform site has no tenant. These helpers resolve `auth()->user()`'s own "
            . "store, so on a public page they serve the platform's answer to a visitor and a "
            . "SIGNED-IN MERCHANT'S OWN answer to that merchant — registration is open and `web` "
            . 'is a separate session from `customers`, so one visitor can be both. Read '
            . "`getSuperAdminAllSetting()` instead, wrap it (the site must render before the "
            . 'operator row exists) and filter it with `withoutPageExposedCredentials()`.');
    }

    #[Test]
    public function test_the_platform_surface_calls_only_declared_store_free_helpers(): void
    {
        $defined = array_keys($this->helperBodies());

        /* THE SAFE-SET AXIS. Of the global helpers that exist, the platform surface may name only
           the declared ones — so a store-scoped helper this file's derivation cannot see, because
           it reads `auth()->user()->store_id` without going through a bag reader, is still red. */
        $this->assertGreaterThan(60, count($defined),
            'Almost no global helpers were found in ' . self::HELPERS . ', so this axis has no '
            . 'population to narrow and would pass against anything.');

        $used = [];

        foreach ($this->platformSurface() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            foreach ($defined as $name) {
                if (preg_match('~\b' . preg_quote($name, '~') . '\s*\(~', $code) === 1) {
                    $used[$name][] = $relative;
                }
            }
        }

        ksort($used);

        $undeclared = array_diff(array_keys($used), array_keys(self::STORE_FREE_HELPERS));

        $this->assertSame([], array_values($undeclared),
            "The platform surface calls a global helper that is not in its safe set: "
            . implode(', ', $undeclared)
            . "\n\nThis is the axis that catches the helper nobody thought of. Establish that it "
            . "answers the same thing for every visitor — that it reads no `auth()->user()`, no "
            . '`current_store` and no `store_id` — then add it to STORE_FREE_HELPERS with that '
            . 'reason in one sentence. If it does read the principal, it belongs nowhere on this '
            . 'site and the file that calls it is the thing to change.');

        /* BOTH DIRECTIONS. An allowlist nobody prunes is how an exemption outlives its reason. */
        $unused = array_diff(array_keys(self::STORE_FREE_HELPERS), array_keys($used));

        $this->assertSame([], array_values($unused),
            'The platform surface no longer calls: ' . implode(', ', $unused)
            . '. Remove the entry rather than leaving a licence behind for a call that is gone.');
    }

    /**
     * THE ONE ALLOWLISTED HELPER WHOSE SIGNATURE SUGGESTS A STORE, AND WHY THAT IS SAFE HERE.
     *
     * `default_currency_format_with_sym($price, $store_id = null)` reads as per-store, and its body
     * branches on `$store_id`. **Since GAP-529 that branch really is per-store**: it calls
     * `getAdminAllSetting(null, $store_id)`, whose anonymous limb answers the NAMED store's bag.
     * Handed no store id — the limb these two views take — it reads `getSuperAdminAllSetting()`,
     * the platform's own format, which is what a plan price on the pricing page is denominated in.
     *
     * SO THIS CASE IS WHAT MAKES THE ALLOWLIST ENTRY TRUE, AND IT IS LOAD-BEARING NOW IN A WAY IT
     * WAS NOT WHEN IT WAS WRITTEN. Until GAP-529 the store limb handed its argument to
     * `getSuperAdminAllSetting()`, which declares no parameters, so PHP discarded it silently and
     * BOTH limbs computed the platform's format: a second argument on a platform page was
     * misleading but harmless. That is no longer so — a store id at one of these call sites would
     * now denominate a plan price in some merchant's currency settings, on a page that has no
     * tenant. The assertion below did not change; what changed is the cost of it failing, and
     * PLATFORM_FILE_EXEMPT names this method as the reason the helper may appear here at all.
     *
     * Measured 2026-12-06 and re-measured 2026-12-16: across `app/`, `resources/`, `routes/`,
     * `themes/` and `packages/` there are exactly **three** callers — the two platform views this
     * case walks, and the vendored LandingPage layout — every one passing a single argument.
     */
    #[Test]
    public function test_premise_the_platform_price_formatter_is_never_passed_a_store_id(): void
    {
        $callers = [];

        foreach ($this->platformSurface() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            if (preg_match_all('~default_currency_format_with_sym\s*\(([^()]*(?:\([^()]*\))?[^()]*)\)~', $code, $m) === 0) {
                continue;
            }

            foreach ($m[1] as $args) {
                $callers[] = $relative . ': (' . trim($args) . ')';

                $this->assertStringNotContainsString(',', $args,
                    "{$relative} passes a second argument to default_currency_format_with_sym(). "
                    . 'That argument is a `$store_id`, and since GAP-529 it REACHES that store: '
                    . 'the limb calls `getAdminAllSetting(null, $store_id)`, whose anonymous limb '
                    . "answers the named store's bag with no principal predicate at all. So this "
                    . "call would denominate a plan price in some MERCHANT's currency settings on "
                    . 'a page that has no tenant. Pass one argument and the helper reads the '
                    . "platform's own format, which is what a plan price is in.");
            }
        }

        $this->assertCount(2, $callers,
            'Expected exactly the two platform plan-price call sites, found: '
            . implode(' | ', $callers)
            . '. A new one is not forbidden — but the allowlist entry above rests on these being '
            . 'plan prices denominated in the platform\'s own currency, so read it before widening.');
    }
}
