<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\SupportAccessConsoleController;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessConsole;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use App\Support\SupportAccess\SupportAccessTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SUPPORT-004`'s FOURTH CLAUSE — A READ SURFACE THAT HONOURS A NARROW SCOPE.
 * =================================================================================================
 *
 * WHAT WAS MISSING, QUOTED FROM THE TWO PLACES THAT NAMED IT.
 * `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, "what is NOT built", item 4: *"Read surfaces that
 * honour a narrow scope. The narrow scopes are expressible, consentable and refused at the
 * impersonation door, but no surface yet SERVES a scoped grant."* And `SupportAccessScope`'s own
 * header: *"Narrower scopes are enforced by whichever read surface consults the gate with that scope
 * name; the only door wired today is impersonation."*
 *
 * SO THE SCOPE COLUMN WAS HALF A CONTROL: it could refuse and it could authorise nothing. The
 * damage was not a missing feature — it was that every real support interaction had to be requested
 * as `full`, the one scope that admits impersonation, because the narrow ones led nowhere.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WOULD MAKE THIS SURFACE PASS ITS TESTS AND STILL BE WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **IT SERVES ANOTHER OPERATOR'S GRANT.** Both principals pass `PlatformOperatorOnly` and both
 *    pass `SupportAccessQueue::permits()`, so the gate and the middleware are no help at all: the
 *    only thing between operator A and a grant issued to operator B is `grantee_id`.
 *    {@see test_a_grant_issued_to_another_operator_is_refused_and_says_so} drives exactly that pair.
 * 2. **IT SERVES THE WRONG STORE'S ROWS.** `Order` and `Product` are in NEITHER `scoped_models` nor
 *    registered with `StoreScope`, so they add no predicate for anybody; `Customer` IS scoped and
 *    adds none for the operator either (`MODE_SUPER_ADMIN`). With `null_tenant => 'open'` there is
 *    no case where the ORM would help. Each of the three slices is a SEPARATE query with its own
 *    `where('store_id', …)`, so each gets its own cross-tenant case — one case proves one query.
 * 3. **IT SERVES A GRANT THAT IS NO LONGER LIVE.** Revoked, expired, unconsented and
 *    wrong-scope are four different reasons to refuse and they are asserted one at a time, by the
 *    SENTENCE each produces. CLAUDE.md: a redirect from a missing row and a redirect from a gate
 *    are the same status and opposite facts.
 * 4. **IT READS WITHOUT TELLING THE MERCHANT.** The whole promise of the mechanism is
 *    `recordUse()`'s *"a merchant gets a list rather than a yes"*, so the audit row is asserted to
 *    name the SLICE, and the merchant's own screen is driven to show the sentence.
 * 5. **IT QUIETLY STARTS ENFORCING.** `J30` is *"measure first, then enforce"*; a census over the
 *    comment-stripped source asserts no file in this slice reads the switch.
 *
 * MUTATIONS: `tests/Support/bin/mutate-support004-scoped-console.py`, ten of them — every
 * authorisation clause, both tenant predicates, the soft-delete predicate, the audit write, the
 * per-slice door value and the row ceiling, each deleted in turn and each caught here. The roster's
 * anchors are kept live by `Tests\Unit\Saas\ScopedSupportConsoleMutationRosterIsLiveTest`, because
 * `mutate.py`'s own docstring records that an entry stops measuring anything the moment an unrelated
 * change edits the line it quotes and nothing says so. The delivery is written up in
 * `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, under the residual it
 * closes — a section of that document rather than a 36th file in the directory, because CLAUDE.md
 * asserts the count of documents there and a new file would need an edit to the instruction file for
 * prose that belongs beside the question it answers.
 */
class SupportAccessScopedConsoleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private function controller(): SupportAccessConsoleController
    {
        return new SupportAccessConsoleController();
    }

    /**
     * A store owned by a merchant, whose id is neither 1 nor its owner's.
     *
     * `SupportAccessOperatorQueueTest::merchantWithAStore()`'s reason, which is
     * `PlatformUploaderDoorsTest`'s: on a fresh database "the store under test", "store 1" and "its
     * owner's user id" collapse into one number, and a mutant that reads the wrong one is then
     * invisible. The decoys also supply the second tenant every cross-store case needs.
     *
     * @return array{0: User, 1: Store}
     */
    private function merchantWithAStore(): array
    {
        $this->makeStore($this->makeMerchant());
        $this->makeMerchant();

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $this->assertNotSame(1, (int) $store->id, 'the fixture store is store 1 again');
        $this->assertNotSame((int) $merchant->id, (int) $store->id,
            'the store id equals its owner id, so a wrong-target mutant cannot be seen');

        return [$merchant, $store];
    }

    /**
     * A LIVE, CONSENTED GRANT — through the real writers, never `forceFill`.
     *
     * `request()` derives `merchant_id` from the store's own owner and refuses a grantee who is not
     * a platform operator; `consent()` refuses anybody but that merchant. A row assembled by hand
     * could be a shape the product cannot produce, and a fixture that lies about the data is worse
     * than one that is thin.
     */
    private function liveGrant(User $operator, Store $store, User $merchant, string $scope): SupportAccessGrant
    {
        $grant = SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::SUPPORT,
            $scope,
            'Investigating a reported problem on this store',
            60,
            $operator,
        );

        SupportAccessGrants::consent($grant->fresh(), $merchant->fresh());

        return $grant->fresh();
    }

    private function seedOrder(Store $store, string $reference): int
    {
        return (int) DB::table('orders')->insertGetId([
            'product_order_id' => $reference,
            'order_date' => now()->toDateTimeString(),
            'payment_type' => 'COD',
            'payment_status' => 'pending',
            'delivered_status' => 'Order Placed',
            'final_price' => 1234.50,
            'currency_code' => 'SYP',
            'currency_symbol' => 'SYP ',
            'store_id' => (int) $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedProduct(Store $store, string $name): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'slug' => strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . bin2hex(random_bytes(3)),
            'price' => 99.00,
            'sale_price' => 79.00,
            'product_stock' => 7,
            'stock_status' => 'in_stock',
            'status' => 1,
            'track_stock' => 1,
            'created_by' => (int) $store->created_by,
            'store_id' => (int) $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedCustomer(Store $store, string $email, ?string $deletedAt = null): int
    {
        return (int) DB::table('customers')->insertGetId([
            'first_name' => 'Shopper',
            'last_name' => explode('@', $email)[0],
            'email' => $email,
            'mobile' => '0900000000',
            'status' => 1,
            'store_id' => (int) $store->id,
            'created_by' => (int) $store->created_by,
            'deleted_at' => $deletedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /* ------------------------------------------------------------------- premises */

    /**
     * PREMISE: the operator can open the console, and it is not the dashboard.
     *
     * `ActivatedModule()` makes every module gate answer `redirect()->route('dashboard')`, which is
     * **HTTP 200 on the dashboard** — a status assertion photographs the wrong screen. So the body
     * is asserted to carry this page's own handle.
     */
    #[Test]
    public function test_premise_the_operator_can_open_the_console(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)->get('/platform/support-console');

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-console', false);
    }

    /**
     * PREMISE: three slices are served, `settings` is not, and `full` is not "unserved".
     *
     * The three-way distinction is the product decision this surface rests on, so it is pinned
     * directly rather than inferred from a page: `settings` is KNOWN and deliberately unserved
     * (a name/value store with an open key set, holding gateway credentials), `full` is known and
     * served by covering all three, and a word that is not in the vocabulary at all is neither.
     */
    #[Test]
    public function test_premise_the_console_serves_three_slices_and_deliberately_not_settings(): void
    {
        $this->assertSame(
            [SupportAccessScope::ORDERS, SupportAccessScope::CATALOGUE, SupportAccessScope::CUSTOMERS],
            SupportAccessConsole::slices(),
            'the served slices have changed; the labels, the doors and the Arabic must change with them'
        );

        $this->assertFalse(SupportAccessConsole::servesSlice(SupportAccessScope::SETTINGS));
        $this->assertTrue(SupportAccessConsole::isKnownButUnserved(SupportAccessScope::SETTINGS),
            'a settings grant must be recognised as deliberately unserved, so the screen can say so '
            . 'rather than render an empty page a reader takes for "this store has no settings"');

        $this->assertFalse(SupportAccessConsole::isKnownButUnserved(SupportAccessScope::FULL),
            'full is served by covering all three slices, so it is not an unserved scope');
        $this->assertFalse(SupportAccessConsole::isKnownButUnserved('not-a-scope'),
            'an unknown word is not a known-but-unserved scope; it is unknown');

        /* EVERY SERVED SLICE HAS A DOOR VALUE AND A LABEL, because a slice with neither would read
           as `console_catalogue` on a merchant's screen and as its machine name on the operator's.
           Both maps are derived from `slices()`, so this is the derivation, not a second copy. */
        foreach (SupportAccessConsole::slices() as $slice) {
            $this->assertArrayHasKey($slice, SupportAccessConsole::DOORS);
            $this->assertNotSame($slice, SupportAccessConsoleController::sliceLabels()[$slice] ?? $slice,
                'the slice `' . $slice . '` renders as its machine name');
            $this->assertNotSame(
                SupportAccessConsole::DOORS[$slice],
                SupportAccessTrail::detailValue('door', SupportAccessConsole::DOORS[$slice]),
                'the door value `' . SupportAccessConsole::DOORS[$slice] . '` reaches the merchant\'s '
                . 'trail as a machine name'
            );
        }
    }

    /** PREMISE: every door on this surface is a GET. A support grant is consent to LOOK. */
    #[Test]
    public function test_premise_the_console_has_no_writing_route(): void
    {
        $methods = [];

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'platform/support-console')) {
                $methods = array_merge($methods, $route->methods());
            }
        }

        $this->assertNotSame([], $methods, 'the console routes have gone');
        $this->assertSame([], array_values(array_diff(array_unique($methods), ['GET', 'HEAD'])),
            'the support console has a writing route. A support grant is consent to look, so a '
            . 'write here would be access the merchant did not agree to: ' . implode(', ', $methods));
    }

    /* ----------------------------------------------------- the clause, served */

    /**
     * A NARROW `orders` GRANT OPENS THE ORDERS PAGE AND SHOWS ONLY THAT STORE'S ORDERS.
     *
     * THE POSITIVE CONTROL FOR THE WHOLE REQUIREMENT. Before this surface existed the same grant
     * authorised nothing at all.
     */
    #[Test]
    public function test_an_orders_grant_opens_the_orders_page_and_shows_only_that_stores_orders(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();
        $otherStore = $this->makeStore($this->makeMerchant());

        $this->seedOrder($store, 'SS-OWN-4182');
        $this->seedOrder($otherStore, 'SS-OTHER-9999');

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-console-slice="orders"', false);
        $response->assertSee('SS-OWN-4182', false);
        $response->assertDontSee('SS-OTHER-9999', false);
    }

    /** The catalogue slice is its own query, so it gets its own cross-store case. */
    #[Test]
    public function test_a_catalogue_grant_opens_the_products_page_and_shows_only_that_stores_products(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();
        $otherStore = $this->makeStore($this->makeMerchant());

        $this->seedProduct($store, 'Own Store Kettle');
        $this->seedProduct($otherStore, 'Other Store Kettle');

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::CATALOGUE);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::CATALOGUE);

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-console-slice="catalogue"', false);
        $response->assertSee('Own Store Kettle', false);
        $response->assertDontSee('Other Store Kettle', false);
    }

    /** And the customers slice, which is the third query and the one holding personal data. */
    #[Test]
    public function test_a_customers_grant_opens_the_customers_page_and_shows_only_that_stores_shoppers(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();
        $otherStore = $this->makeStore($this->makeMerchant());

        $this->seedCustomer($store, 'own-shopper@example.test');
        $this->seedCustomer($otherStore, 'other-shopper@example.test');

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::CUSTOMERS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::CUSTOMERS);

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-console-slice="customers"', false);
        $response->assertSee('own-shopper@example.test', false);
        $response->assertDontSee('other-shopper@example.test', false);
    }

    /**
     * A SOFT-DELETED SHOPPER IS NOT SHOWN, and this is the one predicate `DB::table()` loses.
     *
     * `customers` carries `deleted_at` and the model carries `SoftDeletingScope`; a builder read
     * reaches the model layer not at all, so without an explicit `whereNull` the console would show
     * support a set of people the MERCHANT cannot see on their own screen. The merchant consented
     * to support seeing their customers — the ones they have.
     */
    #[Test]
    public function test_a_removed_shopper_is_not_shown_on_the_customers_page(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $this->seedCustomer($store, 'present-shopper@example.test');
        $this->seedCustomer($store, 'removed-shopper@example.test', now()->subDay()->toDateTimeString());

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::CUSTOMERS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::CUSTOMERS);

        $response->assertStatus(200);
        $response->assertSee('present-shopper@example.test', false);
        $response->assertDontSee('removed-shopper@example.test', false);
    }

    /** A `full` grant covers all three, because `SupportAccessScope::covers()` says it does. */
    #[Test]
    public function test_a_full_grant_opens_every_served_slice(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::FULL);

        foreach (SupportAccessConsole::slices() as $slice) {
            $response = $this->actingAs($operator)
                ->get('/platform/support-console/' . $grant->id . '/' . $slice);

            $response->assertStatus(200);
            $response->assertSee('data-ss-support-access-console-slice="' . $slice . '"', false);
        }
    }

    /** The index names the grant and offers exactly the slices its scope covers. */
    #[Test]
    public function test_the_index_offers_only_the_slices_the_grant_covers(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        $response = $this->actingAs($operator)->get('/platform/support-console');

        $response->assertStatus(200);
        $response->assertSee('data-ss-console-grant="' . $grant->id . '"', false);
        $response->assertSee($store->name, false);
        $response->assertSee('data-ss-console-slice="' . $grant->id . ':orders"', false);
        $response->assertDontSee('data-ss-console-slice="' . $grant->id . ':catalogue"', false);
        $response->assertDontSee('data-ss-console-slice="' . $grant->id . ':customers"', false);
    }

    /** A settings grant is listed and says in words that it opens nothing. */
    #[Test]
    public function test_a_settings_grant_is_listed_and_says_it_opens_nothing(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::SETTINGS);

        $response = $this->actingAs($operator)->get('/platform/support-console');

        $response->assertStatus(200);
        $response->assertSee('data-ss-console-grant="' . $grant->id . '"', false);
        $response->assertSee('Store settings are not shown here.', false);
        $response->assertDontSee('data-ss-console-slice="' . $grant->id . ':', false);
    }

    /** Another operator's live grant is not listed on this operator's index. */
    #[Test]
    public function test_the_index_lists_only_the_signed_in_operators_own_grants(): void
    {
        $mine = $this->makePlatformAdmin();
        $theirs = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $myGrant = $this->liveGrant($mine, $store, $merchant, SupportAccessScope::ORDERS);
        $theirGrant = $this->liveGrant($theirs, $store, $merchant, SupportAccessScope::CATALOGUE);

        $response = $this->actingAs($mine)->get('/platform/support-console');

        $response->assertStatus(200);
        $response->assertSee('data-ss-console-grant="' . $myGrant->id . '"', false);
        $response->assertDontSee('data-ss-console-grant="' . $theirGrant->id . '"', false);
    }

    /* --------------------------------------------------- refusals, each by reason */

    /**
     * THE CLAUSE NO MIDDLEWARE AND NO GATE CAN SUPPLY.
     *
     * Both principals are platform operators, so `PlatformOperatorOnly` admits both and
     * `SupportAccessQueue::permits()` answers true for both. The ONLY thing between operator A and
     * a grant issued to operator B is `grantee_id === $operator->id`, and it is asserted by the
     * sentence it produces rather than by a status, because four of this handler's five refusals
     * are the same redirect.
     */
    #[Test]
    public function test_a_grant_issued_to_another_operator_is_refused_and_says_so(): void
    {
        $mine = $this->makePlatformAdmin();
        $theirs = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $this->seedOrder($store, 'SS-NOT-YOURS-1');

        $grant = $this->liveGrant($theirs, $store, $merchant, SupportAccessScope::ORDERS);

        $response = $this->actingAs($mine)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That support access grant was issued to somebody else.');

        $this->assertSame(0, (int) $grant->fresh()->uses,
            'a refused open still recorded a use against the grant');
    }

    /**
     * A REVOKED GRANT IS REFUSED, and revocation is the merchant's own control.
     *
     * The gate re-asks on EVERY hit, so this is about the second click rather than the first: a
     * surface that resolved authorisation once at login would keep serving after the merchant
     * ended the access.
     */
    #[Test]
    public function test_a_revoked_grant_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        /* PREMISE FIRST: the same request succeeds before the revocation, so the refusal below is
           the revocation and not something wrong with the fixture. */
        $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS)
            ->assertStatus(200);

        SupportAccessGrants::revoke($grant->fresh(), $merchant->fresh(), 'No longer needed');

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That grant does not open this part of the store, or it is no longer live.');
    }

    /** An expired grant is refused — "مؤقت" is the decision's first adjective. */
    #[Test]
    public function test_an_expired_grant_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        /* `expires_at` is not in `$fillable` on purpose — see the model — so the fixture writes the
           past through `forceFill`, which is what the writers themselves use for this column. */
        $grant->forceFill(['expires_at' => now()->subMinute()])->save();

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That grant does not open this part of the store, or it is no longer live.');
    }

    /** A grant the merchant has never consented to is refused — consent is the third clause. */
    #[Test]
    public function test_a_grant_with_no_merchant_consent_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->merchantWithAStore();

        $grant = SupportAccessGrants::request(
            $operator, (int) $store->id, AccessKind::SUPPORT, SupportAccessScope::ORDERS,
            'Asked for, not yet agreed to', 60, $operator,
        );

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That grant does not open this part of the store, or it is no longer live.');
    }

    /**
     * A LIVE GRANT FOR ANOTHER SLICE IS REFUSED — the scope doing its positive and negative work on
     * the same row. This is the case that distinguishes "scoped" from "a column".
     */
    #[Test]
    public function test_an_orders_grant_does_not_open_the_products_page(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $this->seedProduct($store, 'Kettle Behind A Narrow Grant');

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::CATALOGUE);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That grant does not open this part of the store, or it is no longer live.');
        $response->assertSessionMissing('success');
    }

    /** A settings grant is refused at the slice door too, with the settings sentence. */
    #[Test]
    public function test_a_settings_slice_is_refused_with_its_own_sentence(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::SETTINGS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::SETTINGS);

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error',
            'Store settings are not shown here. A settings grant opens nothing in the support console.');
    }

    /** A word that is not a slice at all gets the other sentence, so the two are told apart. */
    #[Test]
    public function test_an_unknown_slice_is_refused_with_a_different_sentence(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::FULL);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/payments');

        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That is not a part of a store the support console shows.');
    }

    /** A grant id that is not a run of digits is not an id, and must not be an HTTP 500. */
    #[Test]
    public function test_a_non_numeric_grant_segment_is_refused_without_a_crash(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/not-an-id/' . SupportAccessScope::ORDERS);

        $this->assertNotSame(500, $response->getStatusCode(),
            'a non-numeric grant segment crashed the request');
        $response->assertRedirect(route('platform.support_access_console.index'));
        $response->assertSessionHas('error', 'That support access grant no longer exists.');
    }

    /**
     * THE HANDLER ITSELF REFUSES A MERCHANT, not merely the route's middleware.
     *
     * `GAP-307`: the route answers 403 for a merchant whether or not the handler checks anything, so
     * a handler-level clause behind an `abort()`ing middleware is invisible to an HTTP test. Called
     * directly, twice — the index and the slice door are two handlers and two chances to forget.
     */
    #[Test]
    public function test_both_handlers_refuse_a_merchant_with_the_route_gate_out_of_the_way(): void
    {
        $merchant = $this->makeMerchant();

        $this->actingAs($merchant);

        foreach (['index', 'slice'] as $door) {
            try {
                $door === 'index'
                    ? $this->controller()->index(Request::create('/platform/support-console'))
                    : $this->controller()->show(Request::create('/platform/support-console/1/orders'), '1', 'orders');

                $this->fail('the ' . $door . ' handler admitted a merchant with the route gate absent');
            } catch (HttpException $refusal) {
                $this->assertSame(403, $refusal->getStatusCode(),
                    'the ' . $door . ' handler refused a merchant for some reason other than authorization');
            }
        }
    }

    /**
     * A `Customer` ROW TYPED `super admin` IS REFUSED, and this is a measured defect shape rather
     * than a hypothetical: `customers` has a `type` column with `'type'` in `$fillable`, and
     * `UserPolicy::isOperator()` is untyped — so `plan.disable` answered **200** for exactly this
     * principal (`GAP-307`). `instanceof User` must come FIRST.
     */
    #[Test]
    public function test_both_handlers_refuse_a_customer_carrying_the_operators_type(): void
    {
        $customer = Customer::create([
            'first_name' => 'Imposter',
            'last_name' => 'Shopper',
            'email' => 'imposter-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('password'),
            'type' => 'super admin',
            'status' => 1,
        ]);

        $this->assertTrue(UserPolicy::isOperator($customer),
            'premise: the string comparison admits this row, which is why `instanceof User` is the '
            . 'clause under test here');

        /* SET ON THE GUARD DIRECTLY, because over HTTP `auth` refuses a `customers`-guard principal
           before the handler runs and the case would be vacuous. */
        $this->app['auth']->guard('web')->setUser($customer);

        foreach (['index', 'slice'] as $door) {
            try {
                $door === 'index'
                    ? $this->controller()->index(Request::create('/platform/support-console'))
                    : $this->controller()->show(Request::create('/platform/support-console/1/orders'), '1', 'orders');

                $this->fail('the ' . $door . ' handler admitted a Customer typed `super admin`');
            } catch (HttpException $refusal) {
                $this->assertSame(403, $refusal->getStatusCode());
            }
        }
    }

    /* ------------------------------------------------------------- the audit trail */

    /**
     * OPENING A SLICE RECORDS A USE THAT NAMES THAT SLICE, AND THE MERCHANT READS IT.
     *
     * Three assertions because three things can each be right alone: the counter advances, the
     * audit row carries the slice's own `door` value, and the merchant's screen renders it as a
     * sentence rather than as `console_orders`.
     */
    #[Test]
    public function test_opening_a_slice_records_a_use_the_merchant_can_read(): void
    {
        $operator = $this->makePlatformAdmin(['name' => 'Noor Haddad']);
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::FULL);

        $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::CATALOGUE)
            ->assertStatus(200);

        $this->assertSame(1, (int) $grant->fresh()->uses, 'the use counter did not advance');

        $row = AuditLog::query()
            ->where('subject_type', SupportAccessGrant::class)
            ->where('subject_id', (int) $grant->id)
            ->where('action', SupportAccessAudit::USED)
            ->latest('id')
            ->first();

        $this->assertNotNull($row, 'opening a slice wrote no audit row at all');
        $this->assertSame('console_catalogue', (string) ($row->new_values['door'] ?? ''),
            'the audit row does not say WHICH part of the store was read, which is the whole of what '
            . 'the merchant is promised');

        $html = $this->actingAs($merchant->fresh())->get('/support-access')
            ->assertStatus(200)->getContent();

        $this->assertStringContainsString('Read your products', $html,
            'the merchant\'s own trail does not name what support read');
        $this->assertStringNotContainsString('console_catalogue', $html,
            'the merchant\'s trail renders the machine name');
    }

    /**
     * AND EACH SLICE IS ITS OWN LINE, which is why `door` carries three values rather than one
     * `console` plus a second key: a key outside `SupportAccessTrail::SHOWN_DETAILS` is dropped, so
     * `['door' => 'console', 'slice' => 'orders']` would have told the merchant only that support
     * read *something*.
     */
    #[Test]
    public function test_each_slice_opened_is_its_own_line_on_the_merchants_trail(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::FULL);

        foreach (SupportAccessConsole::slices() as $slice) {
            $this->actingAs($operator)
                ->get('/platform/support-console/' . $grant->id . '/' . $slice)
                ->assertStatus(200);
        }

        $this->assertSame(3, (int) $grant->fresh()->uses);

        $doors = AuditLog::query()
            ->where('subject_type', SupportAccessGrant::class)
            ->where('subject_id', (int) $grant->id)
            ->where('action', SupportAccessAudit::USED)
            ->get()
            ->map(fn ($row) => (string) ($row->new_values['door'] ?? ''))
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            ['console_catalogue', 'console_customers', 'console_orders'],
            $doors,
            'the three reads are not three distinguishable lines'
        );

        $html = $this->actingAs($merchant->fresh())->get('/support-access')
            ->assertStatus(200)->getContent();

        foreach (['Read your orders', 'Read your products', 'Read your customers'] as $sentence) {
            $this->assertStringContainsString($sentence, $html,
                'the merchant\'s trail is missing: ' . $sentence);
        }
    }

    /* ----------------------------------------------------------------- the ceiling */

    /**
     * THE CUT IS STATED RATHER THAN HIDDEN. A reader who does not know a list is truncated reads
     * the oldest row shown as the oldest row there is, and would tell a merchant so.
     */
    #[Test]
    public function test_a_truncated_slice_says_how_many_rows_there_really_are(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->merchantWithAStore();

        $total = SupportAccessConsole::ROW_LIMIT + 3;

        for ($i = 1; $i <= $total; $i++) {
            $this->seedOrder($store, 'SS-BULK-' . $i);
        }

        $grant = $this->liveGrant($operator, $store, $merchant, SupportAccessScope::ORDERS);

        $response = $this->actingAs($operator)
            ->get('/platform/support-console/' . $grant->id . '/' . SupportAccessScope::ORDERS);

        $response->assertStatus(200);
        $response->assertSee('Showing the newest ' . SupportAccessConsole::ROW_LIMIT . ' of ' . $total, false);

        /* AND THE CEILING IS REAL: the newest row is on the page and the oldest is not. */
        $response->assertSee('SS-BULK-' . $total, false);
        $response->assertDontSee('SS-BULK-1<', false);
    }

    /* -------------------------------------------------------------------- censuses */

    /**
     * NOTHING IN THIS SLICE READS `support_access.enforce`.
     *
     * `J30` is *"measure first, then enforce"*. That switch governs whether the IMPERSONATION door
     * refuses without a grant; this surface has the opposite default — it serves nothing without a
     * live grant in either mode, because there is no pre-existing behaviour here to preserve.
     * Comment-stripped, because a docblock explaining that the switch is NOT read would otherwise
     * satisfy the search it is explaining (CLAUDE.md, hit eight times).
     */
    #[Test]
    public function test_this_slice_does_not_read_the_enforcement_switch(): void
    {
        foreach ($this->sliceFiles() as $file) {
            $stripped = $this->strippedSource($file);

            $this->assertStringNotContainsString('support_access.enforce', $stripped,
                basename($file) . ' reads the enforcement switch. J30 authorised the measurement '
                . 'and the surfaces, not enforcement.');
            $this->assertStringNotContainsString('isEnforced', $stripped,
                basename($file) . ' reads the enforcement switch through the gate.');
        }
    }

    /**
     * AND NOTHING IN IT TAKES A STORE ID FROM REQUEST INPUT.
     *
     * CLAUDE.md: *"a tenant predicate built from caller-supplied input is not a tenant check — it
     * only compares the caller's own two values"*, four separate defects. The whole point of this
     * surface is that the operator names a GRANT they hold and the store comes off the row the
     * merchant consented to. A census rather than a reading, because the next edit is the one that
     * adds a convenient `?store_id=`.
     */
    #[Test]
    public function test_the_console_never_takes_a_store_id_from_request_input(): void
    {
        foreach ($this->sliceFiles() as $file) {
            $stripped = $this->strippedSource($file);

            foreach (["input('store_id')", 'input("store_id")', '->store_id,', "get('store_id')"] as $shape) {
                $this->assertStringNotContainsString('request' . $shape, $stripped,
                    basename($file) . ' reads a store id from the request');
                $this->assertStringNotContainsString('$request->' . ltrim($shape, '->'), $stripped,
                    basename($file) . ' reads a store id from the request');
            }
        }

        /* THE SAFE SET, STATED POSITIVELY, because a list of dangerous spellings is always short by
           the one nobody thought of: the ONLY `store_id` the controller names is the one it reads
           off the grant row. */
        $controller = $this->strippedSource('app/Http/Controllers/SupportAccessConsoleController.php');

        $this->assertSame(
            1,
            substr_count($controller, 'store_id'),
            'the controller names `store_id` more than once; the only legitimate mention is '
            . '`$row->store_id`, taken off the grant the merchant consented to'
        );
        $this->assertStringContainsString('$row->store_id', $controller,
            'premise: the controller no longer reads the store id off the grant row at all');
    }

    // =============================================================================================
    //  THE OPERATOR AREA — added 2026-12-13, because declaring a vocabulary entry proves nothing
    // =============================================================================================

    /**
     * `IAM-001` × `SUPPORT-004`: AN AREA-RESTRICTED OPERATOR IS REFUSED THIS SURFACE BY NAME.
     *
     * WHY THIS CASE EXISTS AT ALL. `platform/support-console` belonged to NO declared area until
     * 2026-12-13 — `OperatorAreaCensusTest` named both its routes — and `OperatorAreas::forPath()`
     * answers null for an undeclared segment, which `OperatorAreaAccess::permits()` reads as *"this
     * control has nothing to say"* and ADMITS. So before the segment was declared, every
     * area-restricted operator reached a surface that reads merchants' orders, catalogues and
     * customers, with nothing refusing them and nothing red.
     *
     * Adding a word to `OperatorAreas::AREAS` is the whole fix, and a word is exactly the kind of
     * change that can be wrong without anything noticing: the vocabulary test asserts the word is
     * THERE, not that it DOES anything. These two cases drive the middleware both ways round, so the
     * declaration is proved by a refusal and by an admission rather than by a list.
     *
     * The area is deliberately NOT `support-access`: those screens work the grants, this one reads
     * the merchant's data under one, and keeping them separable is what lets one staff member
     * approve support access and another use it. `OperatorAreas::AREAS` carries that reasoning.
     */
    #[Test]
    public function test_an_operator_restricted_to_other_areas_is_refused_the_console(): void
    {
        $actor = $this->makePlatformAdmin();
        $grantee = $this->makePlatformAdmin();

        // `support-access` and not `support-console`: the neighbouring area is the one a reader
        // would expect to carry this surface, so it is the honest negative.
        $this->assertNull(
            \App\Support\Iam\OperatorAreaAccess::restrict($actor, $grantee, ['support-access']),
            'premise: the restriction was refused, so this case would measure an unrestricted operator'
        );

        $this->assertSame(
            'support-console',
            \App\Support\Iam\OperatorAreas::forPath('platform/support-console'),
            'premise: the console path resolves to no area, so the middleware has nothing to refuse on'
        );

        $index = $this->actingAs($grantee)->get('/platform/support-console');
        $index->assertStatus(403);
        $index->assertDontSee('data-ss-support-access-console', false);

        // The slice route too: one declaration per route, and the census named both.
        $this->actingAs($grantee)
            ->get('/platform/support-console/1/' . SupportAccessScope::ORDERS)
            ->assertStatus(403);
    }

    /** The other direction: the area the console really belongs to still opens it. */
    #[Test]
    public function test_an_operator_restricted_to_the_console_area_still_reaches_it(): void
    {
        $actor = $this->makePlatformAdmin();
        $grantee = $this->makePlatformAdmin();

        $this->assertNull(
            \App\Support\Iam\OperatorAreaAccess::restrict($actor, $grantee, ['support-console']),
            'premise: the restriction was refused'
        );

        $response = $this->actingAs($grantee)->get('/platform/support-console');

        $response->assertStatus(200);
        $response->assertSee('data-ss-support-access-console', false);
    }

    /** @return list<string> the files this slice adds */
    private function sliceFiles(): array
    {
        return [
            'app/Http/Controllers/SupportAccessConsoleController.php',
            'app/Support/SupportAccess/SupportAccessConsole.php',
            'resources/views/superadmin/support_access_console.blade.php',
            'resources/views/superadmin/support_access_console_slice.blade.php',
        ];
    }

    private function strippedSource(string $file): string
    {
        $this->assertFileExists(base_path($file));

        // Blade comments and PHP comments both, since two of the four are views.
        return str_ends_with($file, '.blade.php')
            ? (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(base_path($file)))
            : $this->sourceWithoutComments($file);
    }
}
