<?php

namespace Tests\Unit\Routing;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * TWO DECLARATIONS OF ONE METHOD+URI: THE SECOND WINS AND THE FIRST VANISHES WITH ITS MIDDLEWARE.
 * =================================================================================================
 *
 * `RouteCollection::addToCollections()` keys on method + domain + uri, so a later declaration
 * REPLACES an earlier one — the earlier route's action, its middleware and its name binding all go,
 * with no warning at declare time, nothing at boot and nothing in any log. CLAUDE.md records this
 * as a standing hazard; this file measures it.
 *
 * FOUND BY ACCIDENT, WHICH IS THE ARGUMENT FOR HAVING IT. While withdrawing GAP-268's dead routes I
 * duplicated a line by mistake (`POST ticket/{id}/conversion`, declared twice in one edit). Same
 * action and same middleware, so nothing broke and no test would have said a word.
 *
 * IT TAKES TWO MECHANISMS, AND THE FIRST VERSION OF THIS FILE HAD ONLY ONE — which is recorded here
 * because the hole read exactly like coverage. Censusing the BUILT route table finds a duplicate
 * only when the two declarations carry different METHOD SETS: `Route::any` stores its route in
 * `allRoutes` under its last method (`OPTIONS<uri>`) while `Route::post` stores under `POST<uri>`,
 * so both objects survive iteration and a per-method count sees POST twice. But two `Route::post`
 * declarations of one URI share that key, the second OVERWRITES the first, and the built table
 * cannot show what is no longer in it. MEASURED: with a deliberate `Route::post('duplicate-probe-
 * ws4', ...)` added twice, the table-based assertion stayed GREEN. So the source files are censused
 * too, comment-stripped.
 *
 * WHAT THE SOURCE CENSUS CANNOT SEE, stated plainly because an overstated guard is how this
 * project's defects survive: it matches the literal first argument of `Route::<verb>(` and does NOT
 * resolve `Route::prefix()` groups. So it produces FALSE POSITIVES — two identical literals in
 * groups with different prefixes are different URIs — and it is blind to a real collision assembled
 * from different literals, or spread across two files. Both false positives below are therefore
 * recorded with the measured effective URIs that make them harmless, rather than filtered out by a
 * rule that would also hide a real one.
 *
 * THE ONE WITH A LIVE CONSEQUENCE, and I did not fix it on purpose:
 *
 *     Route::post('/plan-pay-with-esewa', [ESewaPaymentController::class, 'failure'])
 *         ->name('plan.esewa.payment.failure');
 *     Route::any ('/plan-pay-with-esewa', [ESewaPaymentController::class, 'success'])
 *         ->name('plan.esewa.payment.success');
 *
 * (Cited by ROUTE NAME and not by line: this pair was written here as `routes/web.php:857` and
 * `:858` and is really at `:796`/`:797`. See the note above `CITED_ANCHORS`.)
 *
 * `Route::any` includes POST, so the second takes the `POST /plan-pay-with-esewa` slot. MEASURED:
 * that POST dispatches `ESewaPaymentController@success`, and `route('plan.esewa.payment.failure')`
 * still resolves BY NAME to the same URL — so the eSewa failure callback is unreachable and anything
 * generating the failure URL sends the payer to the success handler. Present verbatim at this
 * branch's merge base (`dc9a01b1f`), so it is not new. The Sofort pair three lines above uses two
 * DIFFERENT URIs (`/plan-pay-with-soforts` vs `/plan-pay-with-sofort`), so eSewa looks like a
 * missing `s` — but "looks like" is no basis for re-routing a payment callback: the fix would make a
 * handler that has never run start running on a real gateway's POST. That is a change to payment
 * behaviour and an owner decision, so it is reported, not changed.
 *
 * THE FOUR EXACT RE-DECLARATIONS are harmless TODAY and are left alone for the same reason in
 * reverse — deleting them changes nothing observable, and they are not this batch's subject. They
 * are declared so they are visible: each is the same action, the same route name and the same
 * middleware twice over, verified line by line with no group boundary between the pair. The hazard
 * is the next edit, which will change the copy that loses.
 */
class NoAccidentalDuplicateRouteDeclarationsTest extends TestCase
{
    use StripsSourceComments;

    /**
     * `"<METHOD> <literal uri>" => measured status`. Asserted as an exact map, both directions.
     *
     * @var array<string, string>
     */
    private const KNOWN_DUPLICATE_LITERALS = [
        'GET getAvailableLanguages' => 'Both declarations name '
            . 'DashboardController::getAvailableLanguages and both sit inside '
            . "Route::prefix('admin'), so the effective uri is api/admin/getAvailableLanguages "
            . 'twice. EXACT re-declaration: same action, same middleware [custom.auth, '
            . 'AdminApiLog]. No middleware lost. Route name: none -- neither declaration names '
            . 'one, which is why this entry cites the controller method instead.',
        'GET pricing' => 'FALSE POSITIVE of a prefix-blind census, and the two are told apart by '
            . 'their NAMES rather than by where they sit: PlatformSiteController::pricing is '
            . "inside ->prefix('platform')->name('platform.') so its uri is platform/pricing and "
            . 'its name is platform.pricing; HomeController::Pricing is the storefront-facing one '
            . 'at pricing, named apps.pricing. Different URIs, both live, and both names resolve.',
        'GET sitemap.xml' => 'FALSE POSITIVE of a prefix-blind census, and the same shape as '
            . '`GET pricing` above. `P03-MP-01(b)`: PlatformSitemapController::official is inside '
            . "->prefix('platform')->name('platform.') so its uri is platform/sitemap.xml and its "
            . 'name is platform.sitemap; PlatformSitemapController::index is declared at the top '
            . 'level of routes/web.php as sitemap.xml, named sitemap.index -- the platform sitemap '
            . 'INDEX that the shared robots.txt advertises. Different URIs, both live, both names '
            . 'resolve, and no middleware is lost. MEASURED, and the other direction of this very '
            . 'file is what proves it: `the set of duplicates in the built table is the measured '
            . "one` stays green, so neither declaration takes the other's method+URI slot. The "
            . 'platform one sits in that group BECAUSE of a real collision, found by measuring and '
            . 'not by reading: declared at the foot of routes/web.php it was SWALLOWED by '
            . "StorefrontSitemapRoute's {storeSlug}/sitemap.xml, which matches platform/sitemap.xml "
            . "with storeSlug = 'platform' and aborts 404 for the store that does not exist. "
            . "Probed through the real router: match('/platform/sitemap.xml') answered "
            . 'storefront.sitemap.',
        'POST abandon-wish-emailsend' => 'Both declarations name '
            . 'WishlistController::abandon_wish_emailsend and both name the route wish.emailsend, '
            . 'with no group boundary between them. EXACT re-declaration: same action, same name, '
            . 'same middleware. No middleware lost.',
        'POST adminlogin' => 'FALSE POSITIVE of a prefix-blind census. Both name '
            . 'DashboardController::login; one is declared at the top level of routes/api.php '
            . "(api/adminlogin) and one inside Route::prefix('admin') (api/admin/adminlogin) -- "
            . 'the admin app\'s own base URL. Different URIs, both live, both [AdminApiLog, '
            . 'throttle:auth]. Neither names a route, so the controller method is the anchor.',
        'POST products/attribute_combination' => 'Both declarations name '
            . 'ProductController::attribute_combination and both name the route '
            . 'products.attribute_combination, with no group boundary between them. EXACT '
            . 're-declaration: same action, same name, same middleware. No middleware lost. '
            . 'MEASURED when the citations were re-anchored: four Route:: lines in this file '
            . 'mention attribute_combination and only TWO are this duplicate -- the other two are '
            . 'products/attribute_combination/edit (PUT) and '
            . 'products/attribute_combination_data/edit (ANY), different URIs that merely share '
            . 'the word. So the "two" in this entry is right; it was only the line numbers that '
            . 'were wrong.',
        'POST updateStoreLanguage' => 'Both declarations name '
            . 'DashboardController::updateStoreLanguage and both sit inside '
            . "Route::prefix('admin'), so the effective uri is api/admin/updateStoreLanguage "
            . 'twice. EXACT re-declaration: same action, same middleware [custom.auth, '
            . 'AdminApiLog]. No middleware lost.',
        /*
         * `RESOURCE stores` WAS HERE AND IS NOT ANY MORE, AND THE NOTE GOES WITH IT RATHER THAN
         * THE ROW BEING DELETED SILENTLY -- CLAUDE.md §6b's rule for these inventories.
         *
         * It read: *"routes/web.php:988 and :1014, no group boundary between them -- the TENANT
         * management surface, and the widest shape of this defect because one declaration
         * generates seven routes. EXACT re-declaration: measured from the built table, each of the
         * ten stores.* routes appears ONCE with identical middleware [web, web, auth, xss,
         * setlocate, verified], so nothing is lost today. Found while measuring the platform-admin
         * surface for GAP-178, by which point this census had been green over it for a whole
         * commit -- `Route::resource` is not `Route::<verb>(`, so the first version of the regex
         * could not see it."*
         *
         * `ADM-002`'s *Next action* asked for it: *"Remove one of the two `Route::resource('stores',
         * …)` declarations, or record why both stand."* The EARLIER of the two was deleted on
         * 2026-12-01, keeping the one that was already winning the slot, so the built table did not
         * move: dumped before and after (1,495 routes; method, uri, name, action and gathered
         * middleware, sorted) the two are IDENTICAL. The reasoning is in `routes/web.php` above the
         * survivor.
         *
         * AND BOTH LINE NUMBERS IN THAT NOTE WERE STALE -- :988 and :1014 against a real :994 and
         * :1020. Nothing asserted them, so they decayed quietly, which is CLAUDE.md's reason for
         * citing a METHOD rather than a line. The entry is gone now so they cannot decay further,
         * but it is worth recording that the inventory a reader trusts had been six lines wrong
         * about where to look.
         */
    ];

    /**
     * WHAT EACH ENTRY ABOVE CITES, AS SOMETHING THAT CANNOT GO STALE — AND IT IS CHECKED.
     * =============================================================================================
     *
     * EVERY `file:line` CITATION IN THIS FILE WAS MEASURED ON 2026-12-01 AND **TWELVE OF THIRTEEN
     * WERE WRONG.** Not slightly: the eSewa pair was written `routes/web.php:857`/`:858` and is
     * really at `:796`/`:797`; `abandon-wish-emailsend` was `:1498`/`:1516` against a real
     * `:1839`/`:1857`, off by 341; `getAvailableLanguages` and `updateStoreLanguage` were ~45 and
     * ~45 adrift in `routes/api.php`; `pricing` was `:433`/`:460` against `:391`/`:418`. The ONE
     * that held — `routes/api.php:83` for `adminlogin` — held by coincidence, since its partner
     * `:183` was really `:207`.
     *
     * `RESOURCE stores`'s own removal note, two screens up, records the same thing for the pair it
     * quotes. So this is not one decayed citation; it is the whole convention decaying, exactly as
     * CLAUDE.md predicts: *AN ABSOLUTE LINE CITATION GOES STALE ON ANY INSERTION ABOVE IT — only
     * the ones a TEST covers will say so.* None of these was covered by anything. The entries' own
     * CLAIMS were all still true — same action, same name, same middleware — which is what makes a
     * stale citation worse than a wrong one: it sends a reader to the wrong place to verify a
     * statement that is correct, and they conclude the statement is wrong.
     *
     * SO THE PROSE NOW CITES A METHOD OR A ROUTE NAME, which is CLAUDE.md's convention
     * (*`ApiController::place_order()` cannot drift and a grep finds it*), AND THIS ARRAY MAKES THE
     * CITATIONS SELF-CHECKING. Each entry lists the anchors its prose names; the two cases below
     * assert that every anchor RESOLVES against the real application, and that every anchor is
     * really mentioned in the prose it belongs to. A citation that stops resolving reddens here
     * instead of quietly misleading somebody, and prose that drops its anchor reddens too.
     *
     * NOT A STRING SEARCH OVER THE PROSE, deliberately. Extracting anchors by pattern from a
     * paragraph would pick up `custom.auth` and `throttle:auth` — middleware names that look
     * exactly like route names — and a census keyed on spelling is the failure CLAUDE.md records
     * seven times. The anchors are declared, so there is nothing to guess.
     *
     * @var array<string, array{methods: list<string>, routes: list<string>}>
     */
    private const CITED_ANCHORS = [
        'GET getAvailableLanguages' => [
            'methods' => ['App\\Http\\Controllers\\Api\\DashboardController::getAvailableLanguages'],
            'routes' => [],
        ],
        'GET pricing' => [
            'methods' => [
                'App\\Http\\Controllers\\PlatformSiteController::pricing',
                'App\\Http\\Controllers\\HomeController::Pricing',
            ],
            'routes' => ['platform.pricing', 'apps.pricing'],
        ],
        'GET sitemap.xml' => [
            'methods' => [
                'App\\Http\\Controllers\\Seo\\PlatformSitemapController::official',
                'App\\Http\\Controllers\\Seo\\PlatformSitemapController::index',
            ],
            'routes' => ['platform.sitemap', 'sitemap.index'],
        ],
        'POST abandon-wish-emailsend' => [
            'methods' => ['App\\Http\\Controllers\\WishlistController::abandon_wish_emailsend'],
            'routes' => ['wish.emailsend'],
        ],
        'POST adminlogin' => [
            'methods' => ['App\\Http\\Controllers\\Api\\DashboardController::login'],
            'routes' => [],
        ],
        'POST products/attribute_combination' => [
            'methods' => ['App\\Http\\Controllers\\ProductController::attribute_combination'],
            'routes' => ['products.attribute_combination'],
        ],
        'POST updateStoreLanguage' => [
            'methods' => ['App\\Http\\Controllers\\Api\\DashboardController::updateStoreLanguage'],
            'routes' => [],
        ],
    ];

    /**
     * THE ANCHORS RESOLVE. A cited controller method exists; a cited route name is registered.
     *
     * This is the half a line number could never have. `CitedMethodsExistTest` exists in this
     * project because phantom citations are common: it once caught a lane citing a method
     * `markRestoredLines` on the class `RestoresCancelledOrderStock`, which has never had one --
     * the real method is `markCancelledLinesRestored()`.
     *
     * THAT SENTENCE IS WRITTEN WITH THE CLASS AND THE METHOD NAMED SEPARATELY, ON PURPOSE, AND
     * ITS FIRST DRAFT BROKE THE VERY CENSUS IT IS ABOUT. Written in the ordinary
     * `Class::method()` shape it IS a citation to `CitedMethodsExistTest`'s reader, so that test
     * went red on this file -- reporting a phantom citation that was a sentence about phantom
     * citations. CLAUDE.md records this exact shape: *a census that reads comments can be
     * satisfied -- or broken -- by prose ABOUT the thing it measures*, eight times in three
     * syntaxes. The fix is the one that test's own failure message prescribes: *"keep the sentence
     * and take it out of the citation shape -- name the class and the method separately and say it
     * does not exist."*
     */
    #[Test]
    public function test_every_cited_anchor_resolves(): void
    {
        $broken = [];

        foreach (self::CITED_ANCHORS as $entry => $anchors) {
            foreach ($anchors['methods'] as $cited) {
                [$class, $method] = explode('::', $cited);

                if (! class_exists($class)) {
                    $broken[] = $entry . ': class ' . $class . ' does not exist';
                    continue;
                }

                if (! method_exists($class, $method)) {
                    $broken[] = $entry . ': ' . $cited . ' does not exist';
                }
            }

            foreach ($anchors['routes'] as $name) {
                if (! Route::has($name)) {
                    $broken[] = $entry . ': route name `' . $name . '` is not registered';
                }
            }
        }

        $this->assertSame([], $broken,
            "An entry in KNOWN_DUPLICATE_LITERALS cites something that does not exist. Twelve of "
            . "this file's thirteen `file:line` citations were stale before they were replaced by "
            . "these anchors; the point of the anchors is that THIS fails instead of a reader "
            . "being sent to the wrong place:
  " . implode("
  ", $broken));
    }

    /**
     * AND THE ANCHORS ARE ACTUALLY THE ONES THE PROSE USES, so the two halves cannot drift apart.
     *
     * Without this, somebody rewriting an entry's sentence could drop the method name and the case
     * above would keep passing against a declaration nothing refers to -- a ratchet guarding a
     * citation that is no longer made. The bare `Class::method` tail is compared, not the fully
     * qualified name, because the prose names the controller the way a reader says it.
     */
    #[Test]
    public function test_every_cited_anchor_is_named_in_its_own_entry(): void
    {
        $missing = [];

        foreach (self::CITED_ANCHORS as $entry => $anchors) {
            $this->assertArrayHasKey($entry, self::KNOWN_DUPLICATE_LITERALS,
                'CITED_ANCHORS names `' . $entry . '`, which is not a declared duplicate.');

            $prose = self::KNOWN_DUPLICATE_LITERALS[$entry];

            foreach ($anchors['methods'] as $cited) {
                $short = implode('::', array_slice(explode('\\', $cited), -1));

                if (! str_contains($prose, $short)) {
                    $missing[] = $entry . ': prose does not name ' . $short;
                }
            }

            foreach ($anchors['routes'] as $name) {
                if (! str_contains($prose, $name)) {
                    $missing[] = $entry . ': prose does not name route `' . $name . '`';
                }
            }
        }

        $this->assertSame([], $missing,
            "An anchor is declared but the entry's own sentence no longer names it, so the "
            . "resolution check above is guarding a citation nobody makes:
  "
            . implode("
  ", $missing));
    }

    /**
     * The cross-method duplicates the BUILT table can see, as `"<METHOD> <uri>"`.
     *
     * @var list<string>
     */
    private const KNOWN_DUPLICATES_IN_TABLE = [
        'POST plan-pay-with-esewa',
    ];

    /** @return list<string> "METHOD uri" appearing more than once in the built table */
    private function duplicatesInBuiltTable(): array
    {
        $counts = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                /* HEAD is auto-added alongside every GET and duplicates nothing of its own. */
                if ($method === 'HEAD') {
                    continue;
                }

                $key = $method . ' ' . $route->uri();
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        $dups = array_keys(array_filter($counts, static fn (int $n): bool => $n > 1));
        sort($dups);

        return $dups;
    }

    /** @return list<string> "METHOD literal-uri" declared more than once in one route file */
    private function duplicateLiteralsInSource(): array
    {
        /*
         * `resource` AND `apiResource` ARE IN THIS LIST BECAUSE LEAVING THEM OUT WAS A REAL
         * HOLE, found while measuring the platform-admin surface for `GAP-178`:
         * `Route::resource('stores', StoreController::class)` is declared TWICE in
         * `routes/web.php` and this census could not see it, because `Route::resource` is
         * not `Route::<verb>(`. One declaration generates seven routes, so a duplicate
         * resource is the widest version of this defect, not a narrower one.
         */
        $verbs = 'get|post|put|patch|delete|options|any|resource|apiResource';
        $dups = [];

        foreach (['api', 'auth', 'customer', 'web'] as $file) {
            $src = $this->sourceWithoutComments('routes/' . $file . '.php');

            preg_match_all(
                '/Route::(' . $verbs . ')\s*\(\s*([\'"])([^\'"]*)\2/i',
                $src,
                $matches,
                PREG_SET_ORDER
            );

            $counts = [];

            foreach ($matches as $m) {
                $key = strtoupper($m[1]) . ' ' . ltrim($m[3], '/');
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }

            foreach (array_filter($counts, static fn (int $n): bool => $n > 1) as $key => $_) {
                $dups[] = $key;
            }
        }

        $dups = array_values(array_unique($dups));
        sort($dups);

        return $dups;
    }

    /**
     * PREMISE. Both mechanisms read something. Without this they pass against nothing — the failure
     * mode that let the first GAP-268 ratchet examine 0 of 1,500 routes and go green.
     */
    #[Test]
    public function test_premise_both_the_table_and_the_source_were_actually_read(): void
    {
        $routes = 0;

        foreach (Route::getRoutes() as $route) {
            $routes++;
        }

        $this->assertGreaterThan(1000, $routes, 'PREMISE: only ' . $routes . ' routes were read.');

        $declarations = preg_match_all(
            '/Route::(get|post|put|patch|delete|options|any)\s*\(\s*[\'"]/i',
            $this->sourceWithoutComments('routes/web.php')
        );

        $this->assertGreaterThan(
            200,
            $declarations,
            'PREMISE: only ' . $declarations . ' literal route declarations were found in '
            . 'routes/web.php, so the source census is reading almost nothing.'
        );
    }

    /** THE SOURCE CENSUS — catches the same-verb copy-paste the built table cannot show. */
    #[Test]
    public function test_the_set_of_duplicate_literal_declarations_is_the_measured_one(): void
    {
        $observed = $this->duplicateLiteralsInSource();

        $declared = array_keys(self::KNOWN_DUPLICATE_LITERALS);
        sort($declared);

        $this->assertSame($declared, $observed, sprintf(
            "The set of duplicate literal route declarations changed.\n  observed: %s\n  declared: %s\n\n"
            . 'A NEW entry means one method+URI is declared twice in one file: the LAST declaration '
            . 'wins and the earlier one disappears along with its middleware, silently. Check '
            . 'whether the two carry the SAME middleware before deciding it is harmless — if they '
            . 'differ, a guard has just been dropped. A MISSING entry means a duplicate was '
            . 'resolved; delete it from KNOWN_DUPLICATE_LITERALS, and if it is one of the two '
            . 'recorded there as prefix-blind false positives, check you have not removed a live '
            . 'route by mistake.',
            json_encode($observed),
            json_encode($declared)
        ));
    }

    /** THE BUILT-TABLE CENSUS — catches the cross-method case, which is the one with a consequence. */
    #[Test]
    public function test_the_set_of_duplicates_in_the_built_table_is_the_measured_one(): void
    {
        $observed = $this->duplicatesInBuiltTable();

        $declared = self::KNOWN_DUPLICATES_IN_TABLE;
        sort($declared);

        $this->assertSame($declared, $observed, sprintf(
            "The set of cross-method duplicate declarations changed.\n  observed: %s\n  declared: %s\n\n"
            . 'This is the shape with real consequences: a `Route::any` and a `Route::post` on one '
            . 'URI both reach the table, and the later one takes the POST slot while the earlier '
            . "route's name still resolves to that URL. Do not add an entry here to get green.",
            json_encode($observed),
            json_encode($declared)
        ));
    }

    /**
     * The consequence itself, driven rather than described — so the eSewa entry cannot be retired by
     * editing a comment.
     */
    #[Test]
    public function test_the_esewa_failure_callback_is_still_the_one_that_loses_the_slot(): void
    {
        $post = Route::getRoutes()->match(
            \Illuminate\Http\Request::create('/plan-pay-with-esewa', 'POST')
        );

        $this->assertSame(
            \App\Http\Controllers\ESewaPaymentController::class . '@success',
            $post->getActionName(),
            'POST /plan-pay-with-esewa no longer dispatches @success. If it now reaches @failure, '
            . 'the duplicate was resolved by reordering — which changes which handler a real '
            . 'gateway POST runs. Confirm that was intended, then update this case and the '
            . 'declared sets.'
        );

        $this->assertNotNull(
            Route::getRoutes()->getByName('plan.esewa.payment.failure'),
            'the failure route NAME is gone. That is an improvement only if nothing generates it; '
            . 'otherwise `route()` throws at render time.'
        );
    }
}
