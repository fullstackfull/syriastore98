<?php

namespace Tests\Feature\Merchant;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ExtractsTranslationKeys;
use Tests\Support\ScansPhpMethods;
use Tests\TestCase;

/**
 * P05-16. EVERY PANEL SCREEN A ROUTE CAN REACH IS BILINGUAL, AND THE POPULATION IS DERIVED.
 * =========================================================================================
 *
 * WHY THIS EXISTS RATHER THAN A WIDER GLOB LIST.
 *
 * `Tests\Unit\Merchant\ArabicUiCoverageTest` asks the right question of a list of places to look:
 * nineteen `glob()` patterns naming the directories somebody remembered. Its own comments record
 * the list being at fault FIVE times -- `product/partials`, `customer/`, `platform/content/`,
 * `theme_customize/`, and most recently `delivery-syria/`, where NINE of 28 keys on a live
 * sidebar screen rendered in English and nothing could ever have said so. Each time the fix was
 * to add the directory that had just been missed.
 *
 * That is the shape `CLAUDE.md` names for a different subject and it is the same mistake:
 * **a census keyed on a list of dangerous spellings is always short by the one nobody thought of,
 * so enumerate the SAFE set instead.** Applied to reach rather than to syntax, the safe set is
 * not "the directories we remembered" -- it is "the screens that exist". So this census takes its
 * population from the ROUTE TABLE and the view tree:
 *
 *   1. every GET route whose action is a first-party `App\Http\Controllers\...` method behind an
 *      `auth` middleware -- the panel, as Laravel itself knows it;
 *   2. the view name(s) that method actually renders, read out of the method body;
 *   3. the transitive closure of those views over `@include`, `@includeIf`, `@extends` and
 *      `@each`, so a partial is covered BY DEFAULT rather than when somebody adds its directory.
 *
 * A new screen is therefore **uncovered only if no route reaches it**. Adding a controller and a
 * route puts its view in this census in the same commit, with nobody having to remember a glob.
 *
 * WHAT IT FOUND ON ITS FIRST RUN (2026-12-06), all of it pre-existing and none of it visible to
 * the glob census: **142 panel-reachable view files outside every glob, carrying 88 `__()`
 * strings with no `ar.json` entry.** The concentrations were
 *
 *   - `inventory/index.blade.php` -- 16 of its 20 keys, i.e. the WHOLE explanatory copy of the
 *     stock screen ("What you hold, what is already promised to orders, and what is actually left
 *     to sell"), in English for an Arabic merchant, on a screen about their own stock;
 *   - `plans/stripe.blade.php` and two sibling payment screens -- 29 third-party gateway
 *     wordmarks, which turned out to be a DECIDED question rather than a gap; see the EXEMPT
 *     discussion on `isExemptFromTranslation()`, including the answer this file got wrong first;
 *   - `AppSetting/index`, `deliveryboy/create`, `deliveryboy/edit`, `menu/edit`, `module/index`,
 *     `users/profile`, `plans/Braintreepayment` -- the remainder, one to four keys each.
 *
 * ALL 88 ARE ACCOUNTED FOR IN THE SAME CHANGE: 23 new keys in BOTH language files, 29 exempt as
 * canonical gateway wordmarks by a predicate rather than a list, and four in the VIEW rather than
 * in a language file, because a key can be wrong to translate:
 *
 *   - `__('console.log("hello");')` was a JavaScript sample in a textarea placeholder. A
 *     translated code sample is a defect, so the call is unwrapped.
 *   - `__('Custom Links ')` carried a TRAILING SPACE, so it could never match the
 *     `Custom Links` entry both files already have. The space is removed.
 *   - `__('V')` prefixed a version number. A single Latin letter is not translatable copy; the
 *     existing `Version` key, already in both files, replaces it.
 *   - `plans/stripe.blade.php` held a `__()` literal running over THREE LINES and ending in the
 *     indentation of its own closing `') }}`, so the key carried two newlines and 56 spaces --
 *     unmatchable by any language file, and silently changed by any re-indentation of the view.
 *     Collapsed to one line. It cost a wrong conclusion on the way: printed on one line it reads
 *     exactly like the sentence that had just been added to both files, which is why
 *     `oneLine()` now marks a key whose whitespace it altered.
 *
 * THIS DOES NOT REPLACE THE GLOB CENSUS AND MUST NOT BE READ AS NARROWING IT. The two populations
 * are different and neither contains the other: a route cannot name `components/ss/*`, a layout
 * partial included by chrome rather than by a screen, or a view a module renders, and this census
 * cannot see them either except through the include closure. `ArabicUiCoverageTest::SURFACES`
 * stays exactly as it is.
 *
 * WHAT IT DELIBERATELY DOES NOT COVER
 * ===================================
 *
 *   - **MODULE ROUTES.** `CLAUDE.md`: no WorkDo module loads in a test run without an
 *     `add_on_managers` row, and loading one pollutes the process-global Composer ClassLoader. The
 *     route table visible here is the host's, which `EveryRouteActionExistsTest` records the same
 *     way.
 *   - **`api/` URIs.** They answer JSON; `custom.auth` contains the substring `auth`, so they
 *     reach the middleware filter, and they are skipped by URI instead. They render no view, so
 *     they would drop out anyway -- being explicit is cheaper than relying on that.
 *   - **A VIEW NAME BUILT AT RUN TIME.** `view($something)` yields no literal to resolve. Those
 *     screens are invisible here, exactly as they are to any static census, and the premise case
 *     below asserts the resolved population is large rather than pretending it is complete.
 *   - **WHETHER A TRANSLATION IS GOOD.** This is key presence. A WRONG translation renders
 *     perfectly -- the glob census's docblock records `'Manual' => 'دليل'` (a handbook) on four
 *     payment radios -- and no source census can see it. Human linguistic acceptance of the
 *     Arabic added with this change remains OUTSTANDING.
 */
class PanelSurfaceTranslationCensusTest extends TestCase
{
    use ExtractsTranslationKeys;
    use RefreshDatabase;
    use ScansPhpMethods;

    /**
     * TWO ROUTED VIEW NAMES THAT RESOLVE TO NO FILE, WHICH MEANS THOSE TWO GET ROUTES THROW.
     *
     * Both are PRE-EXISTING and neither is this change's to fix:
     *
     *   - `otp.integration`, rendered by `OtpIntegrationController::index()`. That controller's own
     *     docblock states it, names `view()->exists('otp.integration')` as FALSE, and records the
     *     pair in `docs/security/P1-SEC-55-OUTBOUND-SENDER-CENSUS.md` rather than quietly tidying
     *     them -- deleting a controller method was reserved there as a scope decision.
     *   - `currency_rates.index`, rendered by `CurrencyRateController::index()`. The same shape and
     *     not recorded anywhere; it is reported with this change.
     *
     * They are declared rather than skipped, and asserted in BOTH directions, so the set cannot
     * grow quietly and an entry that starts resolving must be deleted from here. A census that
     * silently drops what it cannot resolve is how a 500 survives a green suite.
     *
     * @var list<string>
     */
    private const UNRESOLVABLE_VIEW_NAMES = [
        'currency_rates.index',
        'otp.integration',
    ];

    /**
     * THE ONLY EXEMPTION IS DERIVED FROM A FIRST-PARTY CONSTANT, AND MY FIRST ANSWER WAS WRONG.
     *
     * 29 of the 88 keys this census found are third-party gateway names -- `Stripe`, `Paystack`,
     * `MyFatoorah`, `PowerTranz`. An exemption class called "a proper noun" is a list of names,
     * so it is short by the next gateway, which is the whole failure this census ends. So the
     * first attempt wrote all 29 into `ar.json` as IDENTITY entries (`"Stripe": "Stripe"`), on the
     * reasoning that `en.json` already does exactly that and the census then needs no exemption
     * mechanism at all.
     *
     * THAT WAS REFUTED BY THE SUITE, WHICH HAD ALREADY MEASURED AND DECIDED THE QUESTION.
     * `ArabicInventoryRatchetTest` pins three named Arabic-inventory numbers in both directions,
     * and its docblock answers this in advance: all 35 English keys with no Arabic row ARE gateway
     * brands, the absence is *"not a backlog, it is the SHIPPED FIX"* (P2.5-SET-03, after Stripe
     * shipped as `الشريط` -- "the ribbon" -- and Paystack as `كومة الدفع`, "payment pile"), and
     * *"writing them back as identity rows would render identically and merely move 35 rows from
     * this group into the next one."* Four of its cases went red on the 29 identity entries, plus
     * `RefusalReasonsAreTranslatedTest`, and they were right: `__()` falling back to the key is
     * what puts the provider's own spelling on an Arabic screen. The entries were removed.
     *
     * So the exemption is a PREDICATE over `App\Payments\PaymentTypeLabel::BRANDS` -- the
     * canonical gateway map the product itself resolves labels through -- and not a list in a
     * test. A new gateway is exempt the moment it is in that constant and not before, nobody has
     * to remember this file, and `every_exempt_key_is_a_canonical_gateway_brand()` additionally
     * asserts that each exempted key really has NO `ar.json` row, so this census cannot drift
     * from the ratchet that owns the decision.
     *
     * `PaymentTypeLabel::BRANDS` is private, so it is read by reflection -- the same way
     * `ArabicInventoryRatchetTest` reads it. Reflecting a private constant is the cost of not
     * copying 40 brand names into a second place.
     */
    private function isCanonicalGatewayBrand(string $key): bool
    {
        return in_array(mb_strtolower(trim($key)), self::canonicalBrandNames(), true);
    }

    /**
     * THE GATE AND THE EXEMPTION AUDIT GO THROUGH THE SAME METHOD, AND THAT IS NOT TIDINESS --
     * TWO MUTATIONS SURVIVED UNTIL THEY DID.
     *
     * The first draft had the gate skip a brand inline and the audit re-derive its own exempt set
     * from `ar.json` absence. Both mutations the pair existed to refuse then passed:
     *
     *   - adding `"Stripe": "Stripe"` back to `ar.json` dropped Stripe out of the audit's set
     *     (it only looked at keys with no row), so the `assertArrayNotHasKey` that was supposed to
     *     catch exactly that never ran on it;
     *   - adding `|| $key === 'On hand'` to the gate's own condition exempted an ordinary merchant
     *     sentence, and the audit -- deriving its set separately -- never saw the widening.
     *
     * An audit of a predicate has to call the predicate. With one method, the audit enumerates the
     * keys the GATE really lets through and both mutations are caught.
     */
    private function isExemptFromTranslation(string $key): bool
    {
        return $this->isCanonicalGatewayBrand($key);
    }

    /**
     * The keys `ArabicInventoryRatchetTest` has dispositioned as deliberately having no Arabic
     * row, read from that test rather than copied -- it owns the decision and its docblock
     * carries the measurement behind it.
     *
     * @return list<string>
     */
    private static function dispositionedMissingRows(): array
    {
        /** @var list<string> $rows */
        $rows = (new \ReflectionClass(\Tests\Unit\Localisation\ArabicInventoryRatchetTest::class))
            ->getConstant('MISSING_ARABIC_ROW');

        self::assertIsArray($rows, 'premise: `ArabicInventoryRatchetTest::MISSING_ARABIC_ROW` is '
            . 'gone, so the cross-check below is comparing against nothing.');
        self::assertGreaterThan(20, count($rows), 'premise: that ratchet now declares only '
            . count($rows) . ' untranslated rows, so either it has been narrowed or this '
            . 'cross-check has stopped meaning anything.');

        return $rows;
    }

    /** @return list<string> lower-cased canonical brand names */
    private static function canonicalBrandNames(): array
    {
        /** @var array<string,string> $brands */
        $brands = (new \ReflectionClass(\App\Payments\PaymentTypeLabel::class))
            ->getConstant('BRANDS');

        self::assertIsArray($brands, 'premise: `PaymentTypeLabel::BRANDS` is no longer an array, '
            . 'so the one exemption this census has is derived from nothing.');
        self::assertGreaterThan(20, count($brands), 'premise: `PaymentTypeLabel::BRANDS` holds only '
            . count($brands) . ' entries, so the exemption has collapsed and gateway screens are '
            . 'about to be demanded in Arabic against a measured decision not to translate them.');

        return array_values(array_unique(array_map(
            fn ($name) => mb_strtolower(trim((string) $name)),
            $brands
        )));
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The panel, as the route table knows it: GET routes on first-party controller methods behind
     * an `auth` middleware, with `api/` URIs excluded by URI rather than by middleware.
     *
     * @return list<array{name: string, uri: string, class: string, method: string}>
     */
    private function panelRoutes(): array
    {
        $out = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            if (! str_starts_with($class, 'App\\Http\\Controllers\\')) {
                continue;
            }

            if (str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $middleware = implode(',', array_map(
                fn ($m) => is_string($m) ? $m : 'closure',
                $route->gatherMiddleware()
            ));

            if (! str_contains($middleware, 'auth')) {
                continue;
            }

            $out[] = [
                'name' => (string) ($route->getName() ?? '(unnamed)'),
                'uri' => $route->uri(),
                'class' => $class,
                'method' => $method,
            ];
        }

        return $out;
    }

    /**
     * Every view NAME a panel route renders, as a literal read out of the controller method, with
     * the route that renders it.
     *
     * @return array<string, string> view name => "route name (uri)"
     */
    private function routedViewNames(): array
    {
        $names = [];

        foreach ($this->panelRoutes() as $route) {
            $relative = 'app/Http/Controllers/'
                . str_replace('\\', '/', substr($route['class'], strlen('App\\Http\\Controllers\\')))
                . '.php';

            if (! is_file(self::root() . '/' . $relative)) {
                continue;
            }

            foreach ($this->methodsIn($relative) as $parsed) {
                if ($parsed['name'] !== $route['method']) {
                    continue;
                }

                preg_match_all(
                    '/view\(\s*[\'"]([A-Za-z0-9_\-\.\/]+)[\'"]/',
                    $parsed['body'],
                    $matches
                );

                foreach ($matches[1] as $view) {
                    $names[$view] ??= sprintf('%s (%s)', $route['name'], $route['uri']);
                }
            }
        }

        ksort($names);

        return $names;
    }

    private static function fileForViewName(string $view): string
    {
        return 'resources/views/' . str_replace('.', '/', $view) . '.blade.php';
    }

    /**
     * The seed views, and then the closure over the Blade directives that pull another view in.
     *
     * @return array{seed: array<string,string>, closure: array<string,string>}
     */
    private function population(): array
    {
        $seed = [];

        foreach ($this->routedViewNames() as $view => $where) {
            $file = self::fileForViewName($view);

            if (is_file(self::root() . '/' . $file)) {
                $seed[$file] = $where;
            }
        }

        $closure = $seed;
        $queue = array_keys($seed);

        while ($queue !== []) {
            $file = array_pop($queue);
            $source = $this->sourceWithoutComments(self::root() . '/' . $file);

            preg_match_all(
                '/@(?:include|includeIf|includeWhen|includeUnless|extends|each)\(\s*[\'"]([A-Za-z0-9_\-\.\/]+)[\'"]/',
                $source,
                $matches
            );

            foreach ($matches[1] as $view) {
                $next = self::fileForViewName($view);

                if (! is_file(self::root() . '/' . $next) || isset($closure[$next])) {
                    continue;
                }

                $closure[$next] = 'included by ' . $file;
                $queue[] = $next;
            }
        }

        ksort($closure);

        return ['seed' => $seed, 'closure' => $closure];
    }

    /** @return array<string,string> */
    private static function arJson(): array
    {
        $path = self::root() . '/resources/lang/ar.json';
        self::assertFileExists($path);

        /** @var array<string,string> $data */
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * THE PREMISE, AND IT IS THE CASE THAT MATTERS MOST HERE.
     *
     * A derived population is only an improvement on a list while it is actually derived. If the
     * route filter, the method scan or the view-name regex stops matching, this census finds
     * nothing and PASSES for every screen -- the exact green-for-the-wrong-reason that
     * `CLAUDE.md` says to write a premise against. Measured at the first run: 459 GET controller
     * routes reached the filter with `api/` included, 225 seed views, 274 after the closure, 142
     * of them outside every `ArabicUiCoverageTest` glob.
     */
    #[Test]
    public function the_population_is_derived_and_large(): void
    {
        $routes = $this->panelRoutes();
        $this->assertGreaterThan(150, count($routes),
            'premise: only ' . count($routes) . ' panel GET routes were found, so the route filter '
            . 'has stopped matching and this census is measuring almost nothing.');

        $population = $this->population();

        $this->assertGreaterThan(150, count($population['seed']),
            'premise: only ' . count($population['seed']) . ' views were resolved out of '
            . count($routes) . ' routes, so the `view(...)` scan has stopped matching.');

        $this->assertGreaterThan(count($population['seed']), count($population['closure']),
            'premise: the include closure added nothing, so partials are no longer covered by '
            . 'default and the `product/partials` class of gap is open again.');
    }

    /**
     * THE POPULATION IS NOT THE GLOB LIST, IN BOTH DIRECTIONS.
     *
     * `CLAUDE.md` names the cheap sanity check for a census built beside another one: *a census
     * that credits none of a known census's coverage should be suspected on that alone.* So this
     * asserts the two OVERLAP substantially -- if they stopped overlapping, one of them has
     * collapsed -- and that this one reaches a large number of files the other cannot, which is
     * the reason it exists.
     */
    #[Test]
    public function the_population_is_wider_than_the_glob_list_and_still_overlaps_it(): void
    {
        $globs = (new \ReflectionClass(\Tests\Unit\Merchant\ArabicUiCoverageTest::class))
            ->getConstant('SURFACES');

        $this->assertIsArray($globs);
        $this->assertGreaterThan(20, count($globs),
            'premise: the glob census it is compared with has lost its surface list.');

        $globbed = [];

        foreach ($globs as $pattern) {
            foreach (glob(self::root() . '/' . $pattern) ?: [] as $file) {
                $globbed[str_replace(self::root() . '/', '', $file)] = true;
            }
        }

        $closure = $this->population()['closure'];
        $shared = array_intersect_key($closure, $globbed);
        $onlyHere = array_diff_key($closure, $globbed);

        $this->assertGreaterThan(20, count($shared),
            'premise: this census and the glob census now share only ' . count($shared)
            . ' files. One of the two has collapsed; a route-reachable population must still '
            . 'contain most of the globbed product and order screens.');

        $this->assertGreaterThan(80, count($onlyHere),
            'premise: this census reaches only ' . count($onlyHere) . ' files the glob list does '
            . 'not, so it has stopped being the wider instrument it was written to be.');
    }

    /**
     * EVERY TRANSLATABLE STRING ON EVERY PANEL-REACHABLE VIEW HAS AN ARABIC ENTRY.
     *
     * `__()` with no entry does not fail, warn or log -- it returns the key, so the Arabic screen
     * shows the English string and nothing anywhere says so.
     */
    #[Test]
    public function every_panel_reachable_view_is_translated(): void
    {
        $ar = self::arJson();
        $missing = [];
        $examined = 0;

        foreach ($this->population()['closure'] as $file => $where) {
            foreach ($this->translationKeysIn(self::root() . '/' . $file) as $key) {
                /*
                 * THE COUNTER SITS BETWEEN THE TWO `continue`s, AND BOTH OTHER PLACEMENTS WERE
                 * MEASURED WRONG -- each by a mutation that then survived.
                 *
                 * The vacuity guard below asks: HOW MANY KEYS DID THIS GATE REQUIRE A
                 * TRANSLATION FOR. After both `continue`s it counts only the failures and reads
                 * ZERO on a green run. Before both, it counts every key on every view -- so an
                 * exemption predicate mutated to `return true` still reads 2,747 and the guard
                 * passes while nothing at all is required. Here, it counts exactly the keys that
                 * reached the requirement.
                 */
                if ($this->isExemptFromTranslation($key)) {
                    continue;
                }

                $examined++;

                if (array_key_exists($key, $ar)) {
                    continue;
                }

                $missing[] = sprintf('%s  [%s -- %s]', $this->oneLine($key), $file, $where);
            }
        }

        sort($missing);

        /*
         * A VACUITY GUARD, because every assertion above is satisfied by examining nothing. An
         * exemption predicate that answered TRUE for everything, or a population that collapsed
         * between the premise cases and this one, would leave `$missing` empty and this case
         * green with no string checked at all. Measured at the first green run: 2,747 keys
         * examined across 274 views.
         */
        $this->assertGreaterThan(2000, $examined,
            'premise: only ' . $examined . ' translatable strings were examined, so this gate is '
            . 'passing on an empty or near-empty set rather than on a translated panel.');

        $this->assertSame([], $missing, count($missing)
            . " string(s) render in ENGLISH on an Arabic merchant's screen. Every one of these is "
            . "on a view a GET route reaches. Add each to `resources/lang/ar.json` -- and to "
            . "`en.json` if it is not there either:\n  " . implode("\n  ", $missing));
    }

    /**
     * A ROUTED VIEW NAME THAT RESOLVES TO NO FILE IS A 500, NOT A GAP IN THE CENSUS.
     *
     * Asserted in both directions against the declared pair, so the set cannot grow quietly and a
     * fixed one must be deleted from the constant.
     */
    #[Test]
    public function only_the_declared_view_names_fail_to_resolve(): void
    {
        $unresolvable = [];

        foreach ($this->routedViewNames() as $view => $where) {
            if (! is_file(self::root() . '/' . self::fileForViewName($view))) {
                $unresolvable[$view] = $where;
            }
        }

        $found = array_keys($unresolvable);
        sort($found);

        $expected = self::UNRESOLVABLE_VIEW_NAMES;
        sort($expected);

        $this->assertSame($expected, $found, sprintf(
            "A GET route renders a view that does not exist, so the route throws. Found:\n  %s\n"
            . 'Declared: %s. Fix the route or declare it with its reason.',
            implode("\n  ", array_map(
                fn ($v) => $v . '  <- ' . $unresolvable[$v],
                $found
            )) ?: '(none)',
            implode(', ', $expected)
        ));
    }

    /**
     * EVERY KEY THIS CENSUS LETS THROUGH IS A CANONICAL GATEWAY BRAND THAT REALLY HAS NO ARABIC
     * ROW, WHICH IS THE SHIPPED DECISION RATHER THAN A BACKLOG.
     *
     * Both halves matter. The first stops the exemption widening into ordinary copy: a key is
     * exempt only because `PaymentTypeLabel::BRANDS` names it. The second keeps this census
     * agreeing with `ArabicInventoryRatchetTest`, which owns the decision -- if somebody adds
     * `"Stripe": "..."` to `ar.json`, that key stops being exempt here and this case says so,
     * instead of two instruments quietly disagreeing about the same 29 strings.
     */
    #[Test]
    public function every_exempt_key_is_a_canonical_gateway_brand(): void
    {
        $ar = self::arJson();
        $exempted = [];

        foreach ($this->population()['closure'] as $file => $where) {
            foreach ($this->translationKeysIn(self::root() . '/' . $file) as $key) {
                // THE GATE'S OWN PREDICATE, and deliberately NOT "has no `ar.json` row": a key
                // that gained a row would otherwise drop out of this audit, which is the first of
                // the two mutations that survived here.
                if ($this->isExemptFromTranslation($key)) {
                    $exempted[$key] = $file;
                }
            }
        }

        $this->assertGreaterThan(20, count($exempted),
            'premise: only ' . count($exempted) . ' gateway wordmarks were exempted, where the '
            . 'payment screens carry 29. The exemption predicate or the population has changed, '
            . 'and the gate below is no longer being tested against the case it was built for.');

        foreach ($exempted as $key => $file) {
            $this->assertTrue($this->isCanonicalGatewayBrand($key), sprintf(
                '`%s` on %s is exempt from translation without being a canonical gateway brand. '
                . 'The exemption has widened into ordinary merchant copy, which can then lose its '
                . 'Arabic with every other case in this file still green.', $key, $file
            ));

            /*
             * A BRAND WITH AN ARABIC ROW IS FINE, AND ASSERTING OTHERWISE WAS AN OVER-CLAIM THIS
             * FILE MADE AND MEASURED. The first version asserted that NO exempted brand has an
             * `ar.json` row, on the reading that P2.5-SET-03 removed them all. It went red on
             * `Skrill`, which reads `سكريل` -- and so do `Paypal` (`بايبال`), `Khalti` (`خالتي`)
             * and `Esewa` (`إيسوا`), while `NMI` sits there as an identity row. Brand handling is
             * MIXED and `ArabicInventoryRatchetTest` is what governs it, key by key, with a
             * written disposition each.
             *
             * So the agreement asserted here is the one that is true: a brand this census lets
             * through WITHOUT an Arabic row must be one that ratchet has dispositioned. A new
             * gateway shipping with no Arabic and no disposition fails here, and a brand that
             * gains a row simply stops being in this set.
             */
            if (! array_key_exists($key, $ar)) {
                $this->assertContains($key, self::dispositionedMissingRows(), sprintf(
                    '`%s` (on %s) has no `ar.json` row and is not one of the keys '
                    . '`ArabicInventoryRatchetTest` has dispositioned. Either translate it or add '
                    . 'it there with a written reason -- this census must not be the place a new '
                    . 'untranslated brand quietly lands.', $key, $file
                ));
            }
        }
    }

    /**
     * A KEY IS PRINTED ON ONE LINE, AND IT SAYS SO WHEN THAT CHANGED IT.
     *
     * This cost a wrong conclusion while the census was being closed. `plans/stripe.blade.php`
     * held a `__()` literal running over three lines and ending in the indentation of its own
     * closing `') }}`, so the key carried two newlines and 56 spaces. Collapsed for display it
     * read EXACTLY like the single-line sentence that had just been added to both language files,
     * so the obvious reading was "the entry is there and the census is wrong" -- when the truth
     * was that the view held a key no language file can carry.
     *
     * So a key whose own whitespace was altered to print it is marked. A reader comparing a
     * failure message with a language file is otherwise comparing two different strings that look
     * the same, which is the stale-citation hazard in miniature: the claim is right and the thing
     * it points at is not what it appears to be.
     */
    private function oneLine(string $value): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', $value));
        $marker = $flat === $value ? '' : '  <-- CONTAINS WHITESPACE SHOWN COLLAPSED HERE: '
            . json_encode($value, JSON_UNESCAPED_UNICODE);

        return (mb_strlen($flat) > 90 ? (mb_substr($flat, 0, 90) . '...') : $flat) . $marker;
    }
}
