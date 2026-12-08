<?php

namespace Tests\Feature\Seo;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Storefront\StorefrontDirectoryListing;
use App\Support\Storefront\StorefrontVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE MERCHANT'S OWN CONTROL OVER APPEARING IN THE PLATFORM STORE DIRECTORY.
 * `P03-MP-01` §8 bullet 8.
 * =================================================================================================
 *
 * The bullet raised one consequence of the sitemap index and left it open as an owner question:
 * *"No page becomes reachable that was not already public, but the LIST becomes enumerable in one
 * request, and whether a merchant or the operator may exclude a store needs a stored flag — a
 * persistent migration, which is the owner's to authorise."*
 *
 * The decision — the merchant's control, default listed, a `settings` row and therefore **no
 * migration at all**, operator refused by the same predicate that scopes a merchant to their own
 * stores — is recorded on `App\Support\Storefront\StorefrontDirectoryListing` and
 * `StorefrontDirectoryListingController`. This file is the evidence.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PREMISE CASE IS NOT DECORATION
 * -------------------------------------------------------------------------------------------------
 * `test_premise_every_active_store_is_listed_when_nobody_has_asked` drives the index with no
 * setting rows at all. Without it, every "the excluded store is absent" assertion below would be
 * satisfied by a predicate that excludes EVERYONE — a sitemap index listing nothing passes an
 * `assertStringNotContainsString` beautifully. It is also the backward-compatibility assertion:
 * absence of a row means listed, so no existing store moves.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO FACTS THE WORDING PROMISES ARE ASSERTED, BECAUSE THEY ARE THE EASY THINGS TO GET WRONG
 * -------------------------------------------------------------------------------------------------
 * A merchant who opts out is told, in words, that their shop is not hidden: their own sitemap keeps
 * answering and their pages stay indexable. Had the implementation 404ed the store's sitemap or
 * flipped its `robots` verdict, every index assertion here would still pass and the panel would be
 * lying. So `test_the_excluded_stores_own_sitemap_still_answers` and
 * `test_the_excluded_stores_pages_are_still_indexable` drive the real routes.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH READERS ARE DRIVEN WITH EVERY SPELLING, AND DUPLICATE ROWS ARE DRIVEN TOO
 * -------------------------------------------------------------------------------------------------
 * `isListed()` (the panel's reader) and `excludedStoreIds()` (the index's) answer the same question
 * through different SQL. CLAUDE.md's rule for a duplicated rule is that it is only safe if
 * something checks it, so `test_the_two_readers_agree_about_every_stored_spelling` drives both over
 * the whole falsy set and over four values that must read as listed.
 *
 * And `settings` has no unique index: `Setting::putForStore()` exists because a `(name, store_id)`
 * pair really does carry duplicates here, with readers serving the NEWEST row and
 * `updateOrCreate()` landing on the oldest. A `whereExists` subquery over "has a falsy row" would
 * therefore keep a merchant out of the directory after they turned the setting back on — silently,
 * and only on a store carrying duplicates. `test_the_newest_row_wins_on_a_store_with_duplicates`
 * drives both orders.
 */
class PlatformDirectoryListingTest extends TestCase
{
    use RefreshDatabase;

    private User $merchantA;

    private Store $storeA;

    private User $merchantB;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchantA, $this->storeA] = $this->makeMerchant('directory-shop-a');
        [$this->merchantB, $this->storeB] = $this->makeMerchant('directory-shop-b');
    }

    /** @return array{0:User,1:Store} */
    private function makeMerchant(string $slug, int $active = 1): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Shop ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => $active,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant, $store];
    }

    /**
     * A stored value, written RAW on purpose.
     *
     * The writer is driven through its own HTTP door in the writer cases below. Here the reading
     * side is under test, and a raw insert is the only way to put a spelling in the column that the
     * door would never write — which is exactly the population `meansNotListed()` exists for, since
     * the blanket settings writers can reach this name too.
     */
    private function storeSetting(int $storeId, string $value): int
    {
        return (int) DB::table('settings')->insertGetId([
            'name' => StorefrontDirectoryListing::SETTING,
            'value' => $value,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function index(): string
    {
        $response = $this->get('/sitemap.xml');
        $response->assertStatus(200);

        return (string) $response->getContent();
    }

    private function sitemapUrlOf(Store $store): string
    {
        return route(\App\Support\Storefront\StorefrontSitemapRoute::NAME, $store->slug);
    }

    private function liveValue(int $storeId): ?string
    {
        $row = DB::table('settings')
            ->where('name', StorefrontDirectoryListing::SETTING)
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->first(['value']);

        return $row === null ? null : (string) $row->value;
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the premise, which is also the backward-compatibility assertion
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_premise_every_active_store_is_listed_when_nobody_has_asked(): void
    {
        $this->assertSame([], StorefrontDirectoryListing::excludedStoreIds());

        $body = $this->index();

        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $body);
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeB), $body);

        $this->assertTrue(StorefrontDirectoryListing::isListed($this->storeA->id));
        $this->assertTrue(StorefrontDirectoryListing::isListed($this->storeB->id));
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the index honours the choice
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_store_that_asked_not_to_be_listed_is_absent_from_the_index(): void
    {
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);

        $body = $this->index();

        $this->assertStringNotContainsString($this->sitemapUrlOf($this->storeA), $body);

        /* AND THE OTHER STORE IS STILL THERE. Without this the case passes against a predicate
           that excludes every store, which is the shape a wrong `whereNotIn` produces. */
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeB), $body);
    }

    #[Test]
    public function test_the_official_sites_own_sitemap_is_never_affected(): void
    {
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);
        $this->storeSetting($this->storeB->id, StorefrontDirectoryListing::NOT_LISTED);

        $body = $this->index();

        /* Every store opted out, so the index holds exactly the platform's own document. A merchant
           setting may not empty the platform's sitemap index. */
        $this->assertStringContainsString(
            route(\App\Http\Controllers\Seo\PlatformSitemapController::OFFICIAL_NAME),
            $body
        );
        $this->assertStringNotContainsString($this->sitemapUrlOf($this->storeA), $body);
        $this->assertStringNotContainsString($this->sitemapUrlOf($this->storeB), $body);
    }

    // ---------------------------------------------------------------------------------------------
    // 3. what the wording promises: this is not a way to hide a shop
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_excluded_stores_own_sitemap_still_answers(): void
    {
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);

        $response = $this->get('/' . $this->storeA->slug . '/sitemap.xml');

        $response->assertStatus(200);
        $this->assertStringContainsString('<urlset', (string) $response->getContent());
    }

    #[Test]
    public function test_the_excluded_stores_pages_are_still_indexable(): void
    {
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);

        $response = $this->get('/' . $this->storeA->slug . '/home');
        $response->assertStatus(200);

        /*
         * PARSED AND COMPARED WHOLE, NOT SEARCHED FOR AS A SUBSTRING. `assertStringContainsString`
         * stood here until the mutation roster ran: **`noindex, follow` CONTAINS `index, follow`**,
         * so the case read green against a mutant that had made every excluded store's pages
         * `noindex` -- which is the exact misunderstanding the panel's wording exists to prevent,
         * implemented. `mutate-i-directory-listing.py`'s D11 is the measurement.
         */
        $this->assertSame('index, follow', $this->robotsOf((string) $response->getContent()));
    }

    /** The `<meta name="robots">` content, or null when the page emits none. */
    private function robotsOf(string $html): ?string
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ((new \DOMXPath($document))->query('//meta[@name="robots"]') as $element) {
            return $element->getAttribute('content');
        }

        return null;
    }

    // ---------------------------------------------------------------------------------------------
    // 4. the two readers, and the duplicate-row case
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_two_readers_agree_about_every_stored_spelling(): void
    {
        /*
         * THE SPELLINGS ARE NAMED HERE, NOT READ FROM THE CONSTANT UNDER TEST. This loop iterated
         * `StorefrontDirectoryListing::MEANS_NOT_LISTED` until the mutation roster ran, and D5 --
         * shrinking that constant to `['0']` -- SURVIVED: a test that takes its expectations from
         * the thing it is testing cannot see the thing shrink. Both halves are asserted now: the
         * literal set below, and that the constant still HOLDS exactly it.
         */
        $this->assertSame(
            ['0', 'off', 'false', 'no'],
            StorefrontDirectoryListing::MEANS_NOT_LISTED,
            'the falsy set changed; decide deliberately and update this case'
        );

        foreach (['0', 'off', 'false', 'no'] as $spelling) {
            foreach ([$spelling, strtoupper($spelling), ' ' . $spelling . ' '] as $stored) {
                DB::table('settings')->where('name', StorefrontDirectoryListing::SETTING)->delete();
                $this->storeSetting($this->storeA->id, $stored);

                $this->assertFalse(
                    StorefrontDirectoryListing::isListed($this->storeA->id),
                    'isListed() read ' . var_export($stored, true) . ' as listed'
                );
                $this->assertSame(
                    [$this->storeA->id],
                    StorefrontDirectoryListing::excludedStoreIds(),
                    'excludedStoreIds() disagreed with isListed() about ' . var_export($stored, true)
                );
            }
        }

        /* And four values that must read as LISTED, including the empty string and a spelling no
           writer here produces. Failing towards the published default is the direction that cannot
           quietly remove a merchant from the directory. */
        foreach ([StorefrontDirectoryListing::LISTED, 'on', '', 'yes'] as $stored) {
            DB::table('settings')->where('name', StorefrontDirectoryListing::SETTING)->delete();
            $this->storeSetting($this->storeA->id, $stored);

            $this->assertTrue(
                StorefrontDirectoryListing::isListed($this->storeA->id),
                'isListed() read ' . var_export($stored, true) . ' as not listed'
            );
            $this->assertSame([], StorefrontDirectoryListing::excludedStoreIds());
        }
    }

    #[Test]
    public function test_the_newest_row_wins_on_a_store_with_duplicates(): void
    {
        /* Off, then back on. A `whereExists` subquery over "has a falsy row" answers "excluded"
           here, which is the defect this shape exists to refuse. */
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::LISTED);

        $this->assertTrue(StorefrontDirectoryListing::isListed($this->storeA->id));
        $this->assertSame([], StorefrontDirectoryListing::excludedStoreIds());
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $this->index());

        DB::table('settings')->where('name', StorefrontDirectoryListing::SETTING)->delete();

        /* And the other order, so the case is not passing because the LAST row happens to be the
           one the test wants. */
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::LISTED);
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);

        $this->assertFalse(StorefrontDirectoryListing::isListed($this->storeA->id));
        $this->assertSame([$this->storeA->id], StorefrontDirectoryListing::excludedStoreIds());
        $this->assertStringNotContainsString($this->sitemapUrlOf($this->storeA), $this->index());
    }

    #[Test]
    public function test_the_panels_reader_is_the_same_reader(): void
    {
        $this->assertTrue(StorefrontVisibility::for($this->storeA)->isListedInPlatformDirectory());

        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);
        (new Setting)->flushCache();

        $this->assertFalse(StorefrontVisibility::for($this->storeA)->isListedInPlatformDirectory());
    }

    // ---------------------------------------------------------------------------------------------
    // 5. the writer
    // ---------------------------------------------------------------------------------------------

    /** NOT named `post()`: that is `MakesHttpRequests`' own method and overriding it is a fatal. */
    private function choose(User $as, array $payload)
    {
        return $this->actingAs($as)->post('/storefront-directory-listing', $payload);
    }

    #[Test]
    public function test_a_merchant_can_leave_the_directory_and_come_back(): void
    {
        $this->choose($this->merchantA, ['store_sitemap_listed' => '0'])->assertSessionHas('success');

        $this->assertSame(StorefrontDirectoryListing::NOT_LISTED, $this->liveValue($this->storeA->id));
        $this->assertStringNotContainsString($this->sitemapUrlOf($this->storeA), $this->index());

        $this->choose($this->merchantA, ['store_sitemap_listed' => '1'])->assertSessionHas('success');

        $this->assertSame(StorefrontDirectoryListing::LISTED, $this->liveValue($this->storeA->id));
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $this->index());
    }

    #[Test]
    public function test_the_door_writes_only_the_callers_own_store_whatever_the_body_says(): void
    {
        /* A `store_id` in the body is the shape CLAUDE.md records as having produced four separate
           defects. This door takes its store from the principal, so the extra field changes
           nothing -- and the assertion is on store B's row, not on a status code. */
        $this->choose($this->merchantA, [
            'store_sitemap_listed' => '0',
            'store_id' => $this->storeB->id,
        ])->assertSessionHas('success');

        $this->assertSame(StorefrontDirectoryListing::NOT_LISTED, $this->liveValue($this->storeA->id));
        $this->assertNull($this->liveValue($this->storeB->id));
        $this->assertTrue(StorefrontDirectoryListing::isListed($this->storeB->id));
    }

    #[Test]
    public function test_a_second_merchant_cannot_unlist_the_first_merchants_store(): void
    {
        $this->choose($this->merchantB, ['store_sitemap_listed' => '0'])->assertSessionHas('success');

        $this->assertSame(StorefrontDirectoryListing::NOT_LISTED, $this->liveValue($this->storeB->id));
        $this->assertNull($this->liveValue($this->storeA->id));
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $this->index());
    }

    /**
     * A `current_store` POINTING AT ANOTHER TENANT'S STORE CHANGES NOTHING, and this case exists
     * because the mutation roster said it had to.
     *
     * `D7` -- deleting `->where('created_by', $root)` from the door -- SURVIVED the first run. The
     * operator case above could not see it: the ternary's `$root !== null` limb already refuses a
     * `super admin`, so the mutant still refused the operator and the measurement was green. What
     * the ownership predicate actually defends is THIS: a merchant whose `current_store` names a
     * store they do not own. `getCurrentStore()` returns that id verbatim -- it reads the column
     * and asks nothing about ownership -- so without the predicate merchant B would have unlisted
     * merchant A's shop, written as A's own setting, with B's own permission satisfied.
     */
    #[Test]
    public function test_a_current_store_naming_another_tenants_store_cannot_unlist_it(): void
    {
        $this->merchantB->current_store = $this->storeA->id;
        $this->merchantB->save();

        $this->choose($this->merchantB, ['store_sitemap_listed' => '0'])->assertSessionHas('error');

        $this->assertNull($this->liveValue($this->storeA->id));
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $this->index());
    }

    #[Test]
    public function test_a_staff_member_without_the_settings_permission_is_refused(): void
    {
        $staff = User::forceCreate([
            'name' => 'Shop assistant',
            'email' => 'directory-assistant@example.test',
            'password' => bcrypt('x'),
            'type' => 'staff',
            'created_by' => $this->merchantA->id,
            'current_store' => $this->storeA->id,
            'email_verified_at' => now(),
        ]);

        $this->choose($staff, ['store_sitemap_listed' => '0'])->assertSessionHas('error');

        $this->assertNull($this->liveValue($this->storeA->id));
    }

    /**
     * THE OPERATOR IS REFUSED, AND BY THE OWNERSHIP PREDICATE RATHER THAN BY A BRANCH.
     *
     * `getCurrentStore()` answers the hardcoded literal `1` for a `super admin` with no
     * `current_store` — the SEO tab's own comment in `SettingController` records it — and store A is
     * id 1 here, so without the ownership limb this post would have unlisted a real merchant's shop
     * as that merchant's own setting. `UserPolicy::merchantTenantRoot()` answers null for the
     * operator, so the one check that scopes a merchant to their own stores closes this too.
     */
    #[Test]
    public function test_the_platform_operator_is_refused_and_store_one_is_untouched(): void
    {
        $this->assertSame(1, (int) $this->storeA->id, 'the premise of this case is that store A is id 1');

        $operator = User::forceCreate([
            'name' => 'Platform operator',
            'email' => 'directory-operator@example.test',
            'password' => bcrypt('x'),
            'type' => 'super admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        /*
         * THE HANDLER IS CALLED DIRECTLY, AND CLAUDE.md's `GAP-307` IS WHY. Driving this over HTTP
         * cannot measure the refusal for a `super admin`: `XSS::handle()`'s updater gate redirects
         * the operator to `LaravelUpdater::welcome` under `RefreshDatabase` (98 pending migrations),
         * so the route answers a 302 with no flash whether or not the handler refuses -- measured
         * here first, as a missing `error` key. A direct call puts the handler's own refusal under
         * the assertion, and the assertion is keyed on the REASON rather than on a status, because
         * a bare 302 is also what a successful save answers.
         */
        $this->actingAs($operator);

        $request = \Illuminate\Http\Request::create(
            '/storefront-directory-listing',
            'POST',
            ['store_sitemap_listed' => '0']
        );
        $request->setLaravelSession($this->app['session']->driver());

        $response = (new \App\Http\Controllers\Storefront\StorefrontDirectoryListingController)->store($request);

        $this->assertSame(
            __('No store of your own is selected, so this setting cannot be saved.'),
            $response->getSession()->get('error')
        );

        /* AND THE ROW IS UNTOUCHED over HTTP as well, whichever gate answers there. This is the
           fact that matters: store 1 belongs to a real merchant. */
        $this->choose($operator, ['store_sitemap_listed' => '0']);

        $this->assertNull($this->liveValue($this->storeA->id));
        $this->assertStringContainsString($this->sitemapUrlOf($this->storeA), $this->index());
    }

    #[Test]
    public function test_a_guest_cannot_reach_the_door(): void
    {
        /* No `actingAs`. The route is inside the panel's `auth` group, so this never reaches the
           handler -- and the assertion is on the ROW, because a redirect is also what a successful
           save answers. */
        $this->post('/storefront-directory-listing', ['store_sitemap_listed' => '0']);

        $this->assertGuest();
        $this->assertNull($this->liveValue($this->storeA->id));
    }

    #[Test]
    public function test_a_value_outside_the_declared_pair_is_refused_and_nothing_is_stored(): void
    {
        $this->choose($this->merchantA, ['store_sitemap_listed' => 'banana'])->assertSessionHas('error');
        $this->assertNull($this->liveValue($this->storeA->id));

        $this->choose($this->merchantA, [])->assertSessionHas('error');
        $this->assertNull($this->liveValue($this->storeA->id));
    }

    #[Test]
    public function test_the_stored_value_is_the_declared_constant_and_not_the_callers_bytes(): void
    {
        /*
         * THE TWO CONSTANTS' OWN VALUES ARE PINNED FIRST, and that is what makes the rest of this
         * case mean something. `mutate-i-directory-listing.py`'s D9 -- storing the caller's own
         * bytes instead of the declared constant -- SURVIVES, and it survives because it is an
         * EQUIVALENT MUTANT rather than because anything is untested: `boolean` admits only `true`,
         * `false`, `1`, `0`, `'1'`, `'0'`, every one of which arrives as the string `'1'` or `'0'`,
         * which is exactly what these two constants are. Pinning the literals is what would break
         * that equivalence loudly if either constant were ever given a different value.
         */
        $this->assertSame('1', StorefrontDirectoryListing::LISTED);
        $this->assertSame('0', StorefrontDirectoryListing::NOT_LISTED);

        /*
         * `boolean` IS NARROWER THAN TRUTHINESS, AND MEASURING IT CORRECTED THIS CASE RATHER THAN
         * THE CODE. It admits exactly `true`, `false`, `1`, `0`, `'1'`, `'0'` -- NOT `'on'` and not
         * `'true'`, which this case asserted until it was run. So the door is stricter than the
         * reading side's defensive `meansNotListed()` set, and both halves are now asserted: the
         * accepted spellings land on a declared constant, and a loose truthy word is REFUSED.
         */
        foreach ([['1', StorefrontDirectoryListing::LISTED], ['0', StorefrontDirectoryListing::NOT_LISTED]] as [$posted, $stored]) {
            DB::table('settings')->where('name', StorefrontDirectoryListing::SETTING)->delete();
            $this->choose($this->merchantA, ['store_sitemap_listed' => $posted])->assertSessionHas('success');
            $this->assertSame($stored, $this->liveValue($this->storeA->id));
        }

        foreach (['on', 'true', 'off', 'false', 'no', '2'] as $loose) {
            DB::table('settings')->where('name', StorefrontDirectoryListing::SETTING)->delete();
            $this->choose($this->merchantA, ['store_sitemap_listed' => $loose])->assertSessionHas('error');
            $this->assertNull(
                $this->liveValue($this->storeA->id),
                var_export($loose, true) . ' reached the column'
            );
        }
    }

    #[Test]
    public function test_the_write_lands_on_the_newest_row_rather_than_inserting_a_third(): void
    {
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);
        $this->storeSetting($this->storeA->id, StorefrontDirectoryListing::NOT_LISTED);

        $this->choose($this->merchantA, ['store_sitemap_listed' => '1'])->assertSessionHas('success');

        $this->assertSame(2, DB::table('settings')
            ->where('name', StorefrontDirectoryListing::SETTING)
            ->where('store_id', $this->storeA->id)
            ->count());

        $this->assertSame(StorefrontDirectoryListing::LISTED, $this->liveValue($this->storeA->id));
        $this->assertTrue(StorefrontDirectoryListing::isListed($this->storeA->id));
    }
}
