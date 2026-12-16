<?php

namespace Tests\Unit\Security;

use App\Http\Middleware\ModuleAdministrativeRouteGuard;
use App\Services\StoredPathPolicy;
use App\Support\ModuleRouteManifest;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `P1-SEC-99`, RESIDUAL LIMB — EVERY PLACE A STORE SLUG COULD BECOME A FILESYSTEM PATH, ENUMERATED.
 * =================================================================================================
 *
 * The queue entry closed the sink and the fourth writer and left one thing open that is NOT the character
 * grammar: *"the standing risk that the NEXT sink is written against a column nothing constrains"*, and
 * *"any OTHER sink that interpolates `stores.slug` into a path is still open, and no inventory of such sinks
 * exists"*. An inventory that is written once and not asserted answers the first reader and nobody after
 * them. This is the assertion.
 *
 * -------------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * -------------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §3: *"WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD. A list of
 * dangerous spellings is always short by the one nobody thought of."* Taken literally here. The population
 * is every METHOD in `app/`, `packages/workdo/`, `routes/` and `themes/` whose body names **both** a slug
 * and a filesystem primitive; the safe set is `DECLARED`, this file's own table, with one disposition per
 * method; **anything in the population that is not declared fails**, whatever it does. A new sink therefore
 * cannot arrive quietly: it arrives as a red test naming the method, and a human reads the handler.
 *
 * The first instrument asked the question ONE LINE AT A TIME — a line naming both a slug and a primitive —
 * and found **ZERO** hits across 138 candidate files, because the real shape is two statements
 * (`$filename = $store->slug . '.csv';` … `file_put_contents(base_path() . '/uploads/sample/' . $filename)`)
 * and the known sink is exactly that shape. A census that reports zero against a finding whose existence is
 * already established is not evidence of safety, it is evidence of the wrong window. The window is a METHOD.
 *
 * -------------------------------------------------------------------------------------------------------
 *  WHAT THE POPULATION MEASURED, 2026-12-16
 * -------------------------------------------------------------------------------------------------------
 *
 * 42 methods, and the disposition that matters is that **exactly one** of them puts a store slug into a path:
 * `Workdo\Marketing\…\StoreController::cardCookieConsent()`, the sink the queue entry closed. That is an
 * INDEPENDENT confirmation of the entry's *"the sink set … has exactly one member"* by a different
 * instrument, and the three candidates that looked like a second one are each refuted by reading:
 *
 *   - `StoreController::index()` (Marketing) computes `$store->slug . '.csv'` and hands it to the VIEW; the
 *     only writer of that name is `cardCookieConsent()`, which recomputes it from the stored slug.
 *   - `getVcardDownload($slug)` takes the slug as a LOOKUP KEY and writes to the fixed
 *     `public_path('card/card_logo.jpg')`.
 *   - `ViewServiceProvider::registerViewFinder()`, `ApiController::landingpage()`, `::product_banner()` and
 *     `AppSettingController::MobileScreenContent()` build `base_path('themes/' . $store->theme_id . '/…')`
 *     — the theme id, an integer FK, not the slug; and the four PWA manifest writers key on `$store->id`.
 *
 * -------------------------------------------------------------------------------------------------------
 *  WHAT THIS DOES NOT DO
 * -------------------------------------------------------------------------------------------------------
 *
 * AND IT FOUND SOMETHING ON ITS FIRST RUN, WHICH IS THE ARGUMENT FOR WRITING THE PREDICATE'S CASES RATHER
 * THAN ONLY THE CENSUS'S. `isSinglePathSegment()` -- the shipped guard predicate this file's new sibling
 * replaces -- **accepted `.` and `..`** as whole values, and had since `P1-SEC-99`'s writer limb shipped.
 * Latent rather than live: the one sink appends `.csv`, so a slug of `..` becomes the ordinary filename
 * `...csv` and escapes nothing, which is exactly why it survived a review that read the sink. It is refused
 * now because the method's PROMISE is "one path component" and the next sink that uses a slug as a
 * DIRECTORY component would escape on it. Nothing legitimate is refused: neither `Str::slug()` nor
 * `[a-z0-9-]+` can produce either value, so only the vendored card door could ever have written one.
 *
 * It does not impose a character grammar, and one case asserts that it does not. Which characters a slug may
 * contain decides the storefront's public identity space and what an existing store may be renamed to; that
 * is the owner's, open on `P1-SEC-99`, and a change here is not the place to settle it.
 */
class StoreSlugPathSinkCensusTest extends TestCase
{
    use ScansPhpMethods;

    /** The four dispositions. A method is declared as exactly one of them. */
    private const SINK_JUDGED = 'the store slug reaches a filesystem path, and a control judges it first';
    private const PATH_FROM_ID = 'a store slug is read, but every path here is a constant or is built from the store id or theme id';
    private const OTHER_SLUG = 'the slug here belongs to a product, category, brand, blog, tag, attribute, documentation article or theme page, not to a store';
    private const NOT_A_PATH = 'a store slug is read and becomes a key, a URL or a string handed to a view, never a path in this method';

    /**
     * THE SAFE SET. Written out rather than derived: a census that reads the table it is checking passes
     * whatever the table says.
     *
     * @var array<string,string>
     */
    private const DECLARED = [
        // --- the one sink -------------------------------------------------------------------------------
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::cardCookieConsent' => self::SINK_JUDGED,

        // --- a store slug is read; the path is a constant, the store id or the theme id -------------------
        'app/Http/Controllers/Api/ApiController.php::confirm_order' => self::PATH_FROM_ID,
        'app/Http/Controllers/Api/ApiController.php::landingpage' => self::PATH_FROM_ID,
        'app/Http/Controllers/Api/ApiController.php::ordersave' => self::PATH_FROM_ID,
        'app/Http/Controllers/Api/ApiController.php::payment_list' => self::PATH_FROM_ID,
        'app/Http/Controllers/Api/ApiController.php::product_banner' => self::PATH_FROM_ID,
        'app/Http/Controllers/Api/ApiController.php::user_detail' => self::PATH_FROM_ID,
        'app/Http/Controllers/AppSettingController.php::MobileScreenContent' => self::PATH_FROM_ID,
        'app/Http/Controllers/StoreController.php::pwaSetting' => self::PATH_FROM_ID,
        'app/Models/Setting.php::paymentList' => self::PATH_FROM_ID,
        'app/Models/Store.php::pwa_store' => self::PATH_FROM_ID,
        'app/Providers/ViewServiceProvider.php::registerViewFinder' => self::PATH_FROM_ID,
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::getVcardDownload' => self::PATH_FROM_ID,
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::savePWA' => self::PATH_FROM_ID,
        'packages/workdo/Marketing/src/app/Models/Store.php::pwa_business' => self::PATH_FROM_ID,

        // --- a store slug is read, and becomes something that is not a path -------------------------------
        'app/Http/Controllers/Api/DashboardController.php::updateStoreOwnerInfo' => self::NOT_A_PATH,
        'app/Providers/RouteServiceProvider.php::boot' => self::NOT_A_PATH,
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::index' => self::NOT_A_PATH,
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::updatedata' => self::NOT_A_PATH,

        // --- the `slug` in this method is not a store's ----------------------------------------------------
        'app/Http/Controllers/BlogController.php::update' => self::OTHER_SLUG,
        'app/Http/Controllers/CategoryController.php::store' => self::OTHER_SLUG,
        'app/Http/Controllers/CategoryController.php::update' => self::OTHER_SLUG,
        'app/Http/Controllers/ProductBrandController.php::store' => self::OTHER_SLUG,
        'app/Http/Controllers/ProductController.php::store' => self::OTHER_SLUG,
        'app/Http/Controllers/ProductController.php::update' => self::OTHER_SLUG,
        'app/Http/Controllers/ShopifyCategoryController.php::edit' => self::OTHER_SLUG,
        'app/Http/Controllers/ShopifyCategoryController.php::show' => self::OTHER_SLUG,
        'app/Http/Controllers/ShopifyProductController.php::edit' => self::OTHER_SLUG,
        'app/Http/Controllers/ShopifyProductController.php::show' => self::OTHER_SLUG,
        'app/Http/Controllers/WoocomCategoryController.php::edit' => self::OTHER_SLUG,
        'app/Http/Controllers/WoocomCategoryController.php::show' => self::OTHER_SLUG,
        'app/Http/Controllers/WoocomProductController.php::show' => self::OTHER_SLUG,
        'app/Support/Docs/DocumentationLibrary.php::build' => self::OTHER_SLUG,
        'app/Support/Docs/DocumentationLibrary.php::pathOf' => self::OTHER_SLUG,
        'app/Support/Docs/DocumentationReviewHistory.php::revisionOf' => self::OTHER_SLUG,
        'app/Support/Theme/ThemeFieldCatalog.php::editableFields' => self::OTHER_SLUG,
        'app/Support/Theme/ThemeFieldTree.php::forTheme' => self::OTHER_SLUG,
        'app/Support/Theme/ThemeFieldTree.php::pageIndex' => self::OTHER_SLUG,
        'packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php::store' => self::OTHER_SLUG,
        'packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php::update' => self::OTHER_SLUG,
        'packages/workdo/DigitalProduct/src/app/Http/Controllers/DigitalProductController.php::store' => self::OTHER_SLUG,
        'packages/workdo/DigitalProduct/src/app/Http/Controllers/DigitalProductController.php::update' => self::OTHER_SLUG,
    ];

    /**
     * GENUINE FILESYSTEM PRIMITIVES ONLY.
     *
     * The first list also held `->put(`, `->move(`, `->store(`, `->delete(` and `Image::`, which match
     * `session()->put()`, `Cache::put()` and an image render, and inflated the population from 42 to 72 with
     * thirty rows whose only honest disposition is *"that is not a path at all"*. A census whose population
     * is mostly noise is a census nobody keeps. `File::` and `Storage::` already catch the filesystem forms
     * of those calls, which is why dropping the bare spellings narrows the noise and not the reach.
     *
     * @var list<string>
     */
    private const PRIMITIVES = [
        'storage_path', 'public_path', 'base_path', 'resource_path', 'app_path', 'File::', 'Storage::',
        'fopen', 'file_put_contents', 'file_get_contents', 'mkdir', 'unlink', 'rmdir', 'scandir', 'glob(',
        'is_dir', 'file_exists', 'readfile', 'move_uploaded_file', 'realpath', 'rename(', 'copy(',
    ];

    /** Broad on purpose: over-inclusion is the safe error for a safe-set census. */
    private const SLUG = '/(->slug\b|\$slug\b|storeSlug|store_slug|[\'"]slug[\'"])/i';

    /** @return list<string> every `relative/path.php` under the roots this census walks */
    private function scannedFiles(): array
    {
        $files = [];
        $root = $this->repositoryRoot();

        foreach (['app', 'packages/workdo', 'routes', 'themes'] as $dir) {
            if (! is_dir($root . '/' . $dir)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $entry) {
                if ($entry->isFile() && $entry->getExtension() === 'php') {
                    $files[] = $dir . substr($entry->getPathname(), strlen($root . '/' . $dir));
                }
            }
        }

        sort($files);

        return $files;
    }

    /** @return array<string,string> `relative/path.php::method` => the primitives its body names */
    private function population(): array
    {
        $found = [];

        foreach ($this->scannedFiles() as $relative) {
            $raw = (string) file_get_contents($this->repositoryRoot() . '/' . $relative);

            // Cheap pre-filter on the raw bytes; the real question is asked of the comment-free body below.
            if (preg_match(self::SLUG, $raw) !== 1) {
                continue;
            }

            foreach ($this->methodsIn($relative) as $method) {
                $body = $method['body'];

                if (preg_match(self::SLUG, $body) !== 1) {
                    continue;
                }

                $named = array_values(array_filter(
                    self::PRIMITIVES,
                    static fn (string $p): bool => str_contains($body, $p)
                ));

                if ($named === []) {
                    continue;
                }

                $found[$relative . '::' . $method['name']] = implode(' ', $named);
            }
        }

        ksort($found);

        return $found;
    }

    // ═════════════════════════════════════════════════════════════════════════════ THE RATCHET

    /**
     * EVERY METHOD THAT COULD PUT A SLUG IN A PATH IS DISPOSITIONED — in both directions.
     *
     * An undeclared method fails because it might be a new sink; a declared method that has left the
     * population fails too, because a disposition that names nothing is a stale citation, and this project
     * has measured 147 of those across 104 test files.
     */
    public function test_every_method_naming_both_a_slug_and_a_path_is_dispositioned(): void
    {
        $population = $this->population();

        foreach ($population as $key => $primitives) {
            $this->assertArrayHasKey($key, self::DECLARED,
                "UNDISPOSITIONED SLUG-AND-PATH METHOD: {$key} (names {$primitives}).\n"
                . "Read the handler and answer one question: does a STORE slug reach a filesystem path "
                . "there?\n"
                . "  - if it does, it is a NEW SINK for P1-SEC-99 — it needs a control before it needs a "
                . "disposition, and `StoredPathPolicy::isSafeStoreSlugSegment()` is the thing to call;\n"
                . '  - if it does not, add it to DECLARED with the disposition that says why. Do not widen '
                . 'PRIMITIVES or narrow SLUG to make this pass: that is how a safe set becomes a '
                . 'dangerous-spellings list.');
        }

        foreach (array_keys(self::DECLARED) as $key) {
            $this->assertArrayHasKey($key, $population,
                "STALE DISPOSITION: {$key} is declared here but no longer names both a slug and a path "
                . 'primitive. If the method was renamed or removed, delete the row; if the census stopped '
                . 'seeing it, the census is broken and the other direction of this case is no longer '
                . 'protecting anything.');
        }

        $this->assertSame(42, count($population),
            'the population size moved; both directions above should already have said which method, so a '
            . 'failure here alone means the recognisers changed rather than the code');
    }

    /** Exactly one method in the whole repository puts a store slug into a path. */
    public function test_exactly_one_declared_method_is_a_judged_sink(): void
    {
        $sinks = array_keys(array_filter(
            self::DECLARED,
            static fn (string $d): bool => $d === self::SINK_JUDGED
        ));

        $this->assertSame(
            ['packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::cardCookieConsent'],
            $sinks,
            'the set of methods that put a store slug into a filesystem path has changed. P1-SEC-99 rests '
            . 'on there being exactly one, and on that one being judged by a route rule before the handler '
            . 'runs; a second one needs its own control, not a second row here.'
        );
    }

    /** And that sink's route really does carry the shape rule that judges the slug. */
    public function test_the_judged_sink_carries_the_shape_rule_on_its_route(): void
    {
        $rules = array_filter(
            ModuleRouteManifest::ADMINISTRATIVE,
            static fn (string $rule): bool => str_starts_with($rule, 'tenant-store-slug:')
        );

        $this->assertNotEmpty($rules,
            'no route in the manifest carries a `tenant-store-slug:` rule any more. That rule is what '
            . "refuses a slug that is not a single path segment — for every caller including the operator, "
            . 'before ownership is asked — and without it the one judged sink is unjudged. P1-SEC-99.');

        foreach (array_keys($rules) as $key) {
            $this->assertStringContainsString('cookie', strtolower($key),
                "a `tenant-store-slug:` rule is on `{$key}`, which is not a consent route. That may be "
                . 'right, but this census asserts the sink set and the rule set agree, so widen it '
                . 'deliberately rather than by accident.');
        }
    }

    // ═══════════════════════════════════════════════════ THE PREDICATE A NEW SINK HAS TO CALL

    /** The shared predicate refuses exactly the shapes that are not one path component. */
    public function test_the_predicate_refuses_a_value_that_is_not_one_path_component(): void
    {
        foreach ([
            '' => 'the empty string',
            '.' => 'the current directory',
            '..' => 'the parent directory',
            '../../etc/passwd' => 'a traversal',
            'a/b' => 'a forward slash',
            'a\\b' => 'a backslash',
            "a\0b" => 'a NUL byte',
            "a\nb" => 'a newline',
            "a\x7Fb" => 'a DEL byte',
        ] as $value => $what) {
            $this->assertFalse(StoredPathPolicy::isSafeStoreSlugSegment($value),
                "the predicate accepted {$what}, which is not one path component");
        }

        foreach ([null, 0, 1, [], ['a'], new \stdClass()] as $value) {
            $this->assertFalse(StoredPathPolicy::isSafeStoreSlugSegment($value),
                'the predicate accepted a non-string. Coercing one produces `\'\'`, `\'0\'` or `\'Array\'`, '
                . 'and two of those three would then be ACCEPTED — refusing is the only answer that cannot '
                . 'be read as "this value is fine".');
        }
    }

    /**
     * AND IT ACCEPTS EVERYTHING THE FOUR WRITERS CAN ALREADY PRODUCE, so adopting it at a sink refuses
     * nothing legitimate.
     */
    public function test_the_predicate_accepts_every_slug_the_writers_can_mint(): void
    {
        foreach ([
            'acme-store',
            'a',
            'store-1',
            '0',
            str_repeat('a', 191),
            \Illuminate\Support\Str::slug('Acme Store — Damascus'),
        ] as $value) {
            $this->assertTrue(StoredPathPolicy::isSafeStoreSlugSegment($value),
                "the predicate refused `{$value}`, which a shipped writer can already store. That is a "
                . 'lockout on the storefront identity space, not a tightening.');
        }
    }

    /**
     * IT IMPOSES NO CHARACTER GRAMMAR, AND THAT IS THE POINT OF THIS CASE.
     *
     * `[a-z0-9-]+` at one door, `Str::slug()` at two and this shape rule at the fourth is a real
     * disagreement, and settling it decides what an existing store may be renamed to — the owner's, open on
     * `P1-SEC-99`. Whoever narrows this predicate will fail here and read that, instead of shrinking a
     * shipped identity space from a security change.
     */
    public function test_the_predicate_does_not_impose_a_character_grammar(): void
    {
        foreach ([
            'Ünïcödé-شام' => 'a non-ASCII slug',
            'MiXeD-CaSe' => 'upper case',
            'a b' => 'a space',
            'store_1' => 'an underscore',
            'store.one' => 'a dot inside the segment',
            'platform' => 'a RESERVED slug — reserved is a different question, asked by Store::slugIsReserved()',
        ] as $value => $what) {
            $this->assertTrue(StoredPathPolicy::isSafeStoreSlugSegment($value),
                "the predicate now refuses {$what}. If a character rule is wanted, it is an OWNER decision "
                . 'on the storefront identity space (`cards/{slug}`, `api/{slug}/...`) and on what an '
                . 'existing store may be renamed to — see P1-SEC-99. It is not settled by editing this '
                . 'predicate.');
        }
    }

    /**
     * THE GUARD DELEGATES RATHER THAN KEEPING A SECOND COPY — asserted structurally AND behaviourally.
     *
     * The behavioural half alone would pass against two identical copies and keep passing until one of them
     * drifted; the structural half alone would pass against a delegation that was never called.
     */
    public function test_the_route_guard_delegates_to_the_shared_predicate(): void
    {
        $body = null;

        foreach ($this->methodsIn('app/Http/Middleware/ModuleAdministrativeRouteGuard.php') as $method) {
            if ($method['name'] === 'isSinglePathSegment') {
                $body = $method['body'];
            }
        }

        $this->assertNotNull($body,
            'ModuleAdministrativeRouteGuard no longer declares isSinglePathSegment(); if the shape question '
            . 'moved, this case must move with it rather than be deleted');
        $this->assertStringContainsString('StoredPathPolicy::isSafeStoreSlugSegment', $body,
            'the guard holds its own copy of the shape predicate again. Two copies that must agree is the '
            . 'drift hazard ScansPhpMethods records: the one that is subtly wrong keeps passing.');

        $guard = new ModuleAdministrativeRouteGuard();
        $delegate = new \ReflectionMethod($guard, 'isSinglePathSegment');
        $delegate->setAccessible(true);

        foreach (['acme-store', '', '.', '..', 'a/b', 'a\\b', "a\0b", 'Ünïcödé', 'platform'] as $value) {
            $this->assertSame(
                StoredPathPolicy::isSafeStoreSlugSegment($value),
                $delegate->invoke($guard, $value),
                'the guard and the policy disagree about ' . json_encode($value)
                . ' — which is the state this delegation exists to make impossible'
            );
        }
    }
}
