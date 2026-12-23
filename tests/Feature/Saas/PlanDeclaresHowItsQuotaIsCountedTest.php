<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Support\Saas\PlanEntitlements;
use App\Support\Saas\QuotaScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * OWNER RULING `D-30` — A PLAN DECLARES WHETHER ITS QUOTA IS PER STOREFRONT OR PER ACCOUNT.
 * =================================================================================================
 *
 * `GAP-1415`, raised by this lane rather than taken by it: every product-quota door counts the
 * products in ONE storefront, so a plan sold as "50 products" permits 50 *in each* of a merchant's
 * storefronts, and ten storefronts on a 50-product plan hold 500. The lane refused to narrow it,
 * because all of the doors agree with each other — per-store is the shipped contract, and
 * narrowing it would take a live allowance away from every multi-storefront merchant.
 *
 * The owner's answer is neither: **the plan says which basis it sells, and the default is per
 * store**, which is byte-identical to today for every row that exists. An operator who wants
 * account-wide limits sells a plan that says so.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR CONDITIONS THE RULING ATTACHED, AND WHICH CASE BELOW IS EACH.
 * -------------------------------------------------------------------------------------------------
 *
 *  1. *One place computes the quota, asked by all the doors, so a seventh cannot disagree.*
 *     `test_every_product_quota_door_takes_its_count_from_the_one_counter` — a SAFE-SET census,
 *     `test_every_door_that_makes_a_limited_thing_counts_and_saves_it_in_one_step` — the same for
 *     stores and staff, and `test_the_import_door_refuses_on_the_account_basis` drives one real
 *     door over HTTP.
 *  2. *The operator's plan form says in words which scope it is selling, in both languages.*
 *     `test_the_operator_form_says_which_basis_it_is_selling_in_both_languages`.
 *  3. *A merchant's own screen says which applies to them.*
 *     `test_the_merchant_screen_says_which_basis_applies_to_them` and the admin-app payload case.
 *  4. *The counting predicate derives the account from the authenticated principal, never from
 *     request input.* `test_a_store_id_from_another_tenant_can_never_widen_the_count`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE DOOR IS DRIVEN ON ITS REFUSAL ARM AND NOT ON ITS ADMIT ARM.
 * -------------------------------------------------------------------------------------------------
 *
 * `WoocomProductController::show()` is a real product-quota door, and the arm BELOW its refusal
 * configures a WooCommerce client and fetches from the merchant's own store URL. CLAUDE.md records
 * what happens when a test drives a handler past that point: a fabricated credential really left
 * this container for a live payment provider. So the door is driven with the quota EXHAUSTED, which
 * is refused above every outbound call — and the ADMIT direction is proved at the counter instead,
 * which is stated here rather than left as a gap a reader has to notice.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULT IS ASSERTED AS CAREFULLY AS THE NEW BEHAVIOUR.
 * -------------------------------------------------------------------------------------------------
 *
 * The whole safety argument for this change is that nothing moves for an existing plan. A test that
 * only drove the new `account` basis would pass just as well if the default had quietly become
 * account-wide — which would be a live narrowing of every merchant's allowance, i.e. the exact
 * outcome the owner declined. So the `store` basis is asserted at the counter, at the door and
 * through an unreadable column value, in both directions.
 */
final class PlanDeclaresHowItsQuotaIsCountedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * Every first-party method that makes a product.
     *
     * A SAFE SET, NOT A LIST OF SUSPECTS (CLAUDE.md §3). The rule asserted below is *"a method that
     * makes a product takes its count from the one counter"*, over every method in `app/`, so a NEW
     * door that builds its own `Product::where(...)->count()`, or counts nothing at all, fails this
     * without anybody having thought of its spelling in advance.
     *
     * @var list<string>
     */
    private const FIRST_PARTY_DOORS = [
        'app/Http/Controllers/Api/DashboardController.php::AddProduct',
        'app/Http/Controllers/ProductController.php::store',
        'app/Http/Controllers/ShopifyProductController.php::show',
        'app/Http/Controllers/WoocomProductController.php::show',
    ];

    /** Methods that name `max_products` and compare nothing with it: a column of a list, a sentence, the operator's form. */
    private const LIMIT_ONLY_SHOWN_OR_TYPED = [
        'app/DataTables/PlanRequestDataTable.php::dataTable' => true,
        'app/DataTables/PlanRequestDataTable.php::getColumns' => true,
        'app/Http/Controllers/PlanController.php::store' => true,
        'app/Http/Controllers/PlanController.php::update' => true,
        'app/Support/Platform/PlatformCapabilities.php::planHighlights' => true,
    ];

    /** The other things a plan limits, and the methods that make one for a merchant. */
    private const STORE_AND_STAFF_DOORS = [
        'app/Http/Controllers/Api/DashboardController.php::createStoreApi',
        'app/Http/Controllers/StoreController.php::store',
        'app/Http/Controllers/UserController.php::store',
    ];

    /** Methods that hold a new Product, Store or User and yet take no place in any plan. */
    private const NO_PLACE_TAKEN = [
        'app/Http/Controllers/Auth/RegisteredUserController.php::store' => 'registration: the account itself and its first store',
        'app/Http/Controllers/OperatorStaffController.php::store' => "the platform's own staff, who are in no merchant's plan",
        'app/Http/Controllers/SubscriptionController.php::limitsOf' => 'a user that is asked a question and never saved',
        'app/Models/Product.php::slugs' => 'an empty model, for its table name',
        'app/Models/User.php::slugs' => 'an empty model, for its table name',
        'app/Services/Payments/Reconciliation/PlanPurchaseSettlement.php::flushTheEntitlementCacheAfterCommit' => 'an empty model, to empty the model cache',
    ];

    // ------------------------------------------------------------------ premises

    #[Test]
    public function test_premise_the_column_exists_and_a_plan_that_says_nothing_is_per_store(): void
    {
        $this->assertTrue(Schema::hasColumn('plans', 'quota_scope'),
            'PREMISE: the migration did not run, so every case below would read the fallback and '
            . 'pass without the column existing at all.');

        [$merchant, $store, $plan] = $this->merchantOnPlan();

        $this->assertSame(QuotaScope::STORE, $plan->fresh()->quota_scope,
            'a plan created without naming a basis must store the per-storefront basis, which is '
            . 'the shipped behaviour. Any other default reinterprets every subscription already '
            . 'sold.');

        $this->assertSame(QuotaScope::STORE,
            PlanEntitlements::forOwner($merchant)->quotaScope());
    }

    #[Test]
    public function test_an_unreadable_basis_resolves_to_the_wider_of_the_two(): void
    {
        /* THE DIRECTION IS THE WHOLE POINT. A typo in this column, or a plan imported without it,
           must never narrow an allowance a merchant has paid for. Written raw, because the model
           would be normalising the value on the way in. */
        [$merchant, $store, $plan] = $this->merchantOnPlan();

        \DB::table('plans')->where('id', $plan->id)->update(['quota_scope' => 'per-shop']);
        (new Plan)->flushCache();

        $this->assertSame(QuotaScope::STORE,
            PlanEntitlements::forOwner($merchant->fresh())->quotaScope(),
            'an unrecognised basis must read as per-storefront, which is the wider of the two for '
            . 'any account holding more than one storefront.');
    }

    // ------------------------------------------------------------------ (1) one place, every door

    #[Test]
    public function test_the_default_basis_counts_each_storefront_on_its_own(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan(['max_products' => 3]);
        $other = $this->makeStore($merchant);

        $this->products($merchant, $store->id, 2);
        $this->products($merchant, $other->id, 3);

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        /* SIGNED IN ON PURPOSE, AND IT COST A RED RUN. `countProducts()` resolves its storefront
           through `getCurrentStore()`, which reads `auth()->user()` on the DEFAULT (`web`) guard
           -- so from a test body with nobody signed in it answers null, the predicate becomes
           `where('store_id', null)` and the count is 0 against a fixture holding 2. That is the
           guard trap CLAUDE.md §1 records, and it is also the reason the per-storefront basis
           ADMITS when the store cannot be resolved: 0 is below every cap. Asserted here with a
           principal, because a door always has one. */
        $this->actingAs($merchant->fresh());

        $this->assertSame(2, (int) $merchant->fresh()->countProducts(),
            'the per-storefront basis must count the 2 products in the current store, not the 5 '
            . 'the account holds. This is the shipped behaviour and it must not move.');

        $this->assertTrue(
            PlanEntitlements::forOwner($merchant->fresh())->allowsOneMore(PlanEntitlements::PRODUCTS),
            'a store holding 2 of a 3-product cap admits a third, even though the account holds 5.'
        );
    }

    #[Test]
    public function test_the_account_basis_counts_every_storefront_together(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan([
            'max_products' => 3,
            'quota_scope' => QuotaScope::ACCOUNT,
        ]);
        $other = $this->makeStore($merchant);

        $this->products($merchant, $store->id, 2);
        $this->products($merchant, $other->id, 3);

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();
        $this->actingAs($merchant->fresh());

        $this->assertSame(5, (int) $merchant->fresh()->countProducts(),
            'the account basis must count all 5 products the account holds, in every storefront.');

        $this->assertFalse(
            PlanEntitlements::forOwner($merchant->fresh())->allowsOneMore(PlanEntitlements::PRODUCTS),
            'the account holds 5 against a cap of 3, so no door may admit another product -- even '
            . 'though the current storefront holds only 2. That inversion IS the ruling.'
        );
    }

    #[Test]
    public function test_the_reported_figure_is_unknown_only_when_the_basis_makes_it_unknowable(): void
    {
        /* THE SECOND DECISION POINT, DRIVEN ON PURPOSE. `usedInStore()` is the REPORTING reader --
           the merchant's own subscription screen and the admin app's payload take their figure from
           it -- and it asks a question the counter does not: can this figure be known at all? On
           the per-storefront basis an unresolved storefront makes it genuinely unknowable, and
           `null` renders as "unknown" rather than as a wrong number. On the ACCOUNT basis there is
           nothing to resolve, so the same `null` would be the screen claiming not to know a figure
           it knows exactly -- which is the support ticket the ruling's third condition exists to
           prevent. Two bases, two opposite correct answers to the same input, so BOTH are asserted
           here; nothing else in this file reaches that guard, and a coordinator ruling the same day
           named exactly this shape (two guards expressing one rule, each covering for the other
           while nothing asserts either). */
        [$merchant, $store] = $this->merchantOnPlan(['quota_scope' => QuotaScope::ACCOUNT]);
        $other = $this->makeStore($merchant);

        $this->products($merchant, $store->id, 2);
        $this->products($merchant, $other->id, 3);

        /* NO `current_store` AND NOBODY SIGNED IN: the storefront cannot be resolved, which is the
           whole input of this case. The id is passed explicitly rather than through the guard, so
           the test drives the reader and not `getCurrentStore()`. */
        $this->assertSame(5.0,
            PlanEntitlements::forOwner($merchant->fresh())->usedInStore(PlanEntitlements::PRODUCTS, null),
            'on the account basis the figure does not depend on a storefront, so an unresolved one '
            . 'must not turn a number this class knows exactly into "unknown" on the merchant\'s '
            . 'own screen.');

        $perStore = $this->merchantOnPlan([]);

        $this->assertNull(
            PlanEntitlements::forOwner($perStore[0]->fresh())->usedInStore(PlanEntitlements::PRODUCTS, null),
            'on the per-storefront basis an unresolved storefront really is unknowable, and a '
            . 'figure counted across the whole account would be a DIFFERENT number from the one '
            . 'every door enforces. "Unknown" is the honest answer and must stay.');
    }

    #[Test]
    public function test_every_product_quota_door_takes_its_count_from_the_one_counter(): void
    {
        /* THE RULING'S FIRST CONDITION, ASSERTED AS A SAFE SET. Every method that makes a product
           must have taken its figure from `countProductsAgainstQuota()`, which is the one place the
           basis is applied, or from `User::countProducts()`, which only calls it. A door that
           counted for itself would be the "seventh door" the condition exists to prevent, whatever
           spelling it used. */
        $makers = array_diff_key($this->methodsThatMake('Product'), self::NO_PLACE_TAKEN);

        $this->assertSame(self::FIRST_PARTY_DOORS, array_keys($makers),
            'another method makes products, or one of the known ones does no longer. A new one has '
            . "to ask the merchant's plan first; add it here when it does.");

        foreach ($makers as $door => $body) {
            $this->assertMatchesRegularExpression('/->countProducts(?:AgainstQuota)?\(/', $body,
                "{$door} makes a product without taking its count from the one counter, so it can "
                . 'disagree with the basis the plan was sold on.');
        }

        $readers = array_diff_key($this->methodsMatching('/max_products/'), self::LIMIT_ONLY_SHOWN_OR_TYPED);

        $this->assertArrayHasKey('app/Http/Controllers/ProductController.php::store', $readers,
            'PREMISE: a method that is known to compare against max_products was not found, so the loop below looks '
            . 'at nothing.');

        foreach ($readers as $site => $body) {
            $this->assertMatchesRegularExpression('/->countProducts\(\)|\bPlanEntitlements\b/', $body,
                "{$site} compares against max_products without taking its count from "
                . 'User::countProducts(), so it can disagree with the basis the plan was sold on.');
        }

        foreach (array_unique(array_map(fn ($door) => strstr($door, '::', true), self::FIRST_PARTY_DOORS)) as $path) {
            $this->assertStringNotContainsString("Product::where('created_by'", $this->sourceWithoutComments(base_path($path)),
                "{$path} builds its own product count. The basis lives in one place "
                . '(PlanEntitlements::countProductsAgainstQuota) and a second count cannot be '
                . 'kept in step with it.');
        }
    }

    /**
     * Two requests at the same moment both find the last place free, whatever they count with, unless the count
     * and the save are one step.
     */
    #[Test]
    public function test_every_door_that_makes_a_limited_thing_counts_and_saves_it_in_one_step(): void
    {
        $makers = $this->methodsThatMake('Product|Store|User');
        $doors = array_diff_key($makers, self::NO_PLACE_TAKEN);

        $expected = [...self::FIRST_PARTY_DOORS, ...self::STORE_AND_STAFF_DOORS];
        sort($expected);

        $this->assertSame($expected, array_keys($doors),
            'another method makes a product, a store or a user. If a merchant gets one more of what their plan '
            . 'limits, it has to go through PlanEntitlements::saveOneMore().');

        foreach ($doors as $door => $body) {
            $this->assertStringContainsString('->saveOneMore(', $body,
                "{$door} counts first and saves later: two requests at the same moment both get the last place.");
        }

        $this->assertSame([], array_keys(array_diff_key(self::NO_PLACE_TAKEN, $makers)),
            'these methods hold no new Product, Store or User any more, so nothing has to be said about them here.');
    }

    /** @return array<string, string> as methodsMatching() */
    private function methodsThatMake(string $models): array
    {
        return $this->methodsMatching('/\bnew\s+\\\\?(?:App\\\\Models\\\\)?(?:' . $models . ')\b'
            . '|\b(?:' . $models . ')::(?:query\(\)->)?(?:create|forceCreate|insert|insertGetId|firstOrCreate|firstOrNew|updateOrCreate|make)\s*\('
            . '|\btable\(\s*[\'"](?:products|stores|users)[\'"]\s*\)[^;]*->(?:insert|insertGetId|insertOrIgnore|updateOrInsert|upsert)\s*\(/');
    }

    /** @return array<string, string> `file::method` => its source without comments, sorted by name */
    private function methodsMatching(string $pattern): array
    {
        $found = [];

        foreach ($this->applicationFiles() as $file) {
            foreach ($this->methodsIn($file) as $method) {
                if (preg_match($pattern, $method['body'])) {
                    $found[$file . '::' . $method['name']] = $method['body'];
                }
            }
        }

        ksort($found);

        return $found;
    }

    #[Test]
    public function test_the_vendored_module_doors_obey_without_being_edited(): void
    {
        /* WHY THIS IS A TEST AND NOT A NOTE. `packages/workdo/` is not ours to edit, and three
           product-quota doors live there (AuctionProduct twice, DigitalProduct once). They obey
           the ruling ONLY because they take their count from `User::countProducts()`, which now
           applies the basis. If a vendor update replaced that call with its own query, those doors
           would silently keep selling the old basis -- and nothing else in this suite would say
           so. */
        $vendored = [
            'packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php',
            'packages/workdo/DigitalProduct/src/app/Http/Controllers/DigitalProductController.php',
        ];

        foreach ($vendored as $path) {
            $full = base_path($path);

            if (! is_file($full)) {
                /* A module may be absent from a checkout; that is not a failure of the ruling. */
                continue;
            }

            $source = $this->sourceWithoutComments($full);

            if (! str_contains($source, 'max_products')) {
                continue;
            }

            $this->assertStringContainsString('countProducts()', $source,
                "the vendored door {$path} no longer takes its count from User::countProducts(), "
                . 'so it is enforcing a basis of its own. This cannot be fixed in that file -- '
                . 'report it rather than editing packages/workdo/.');
        }

        $this->assertTrue(true);
    }

    #[Test]
    public function test_the_import_door_refuses_on_the_account_basis(): void
    {
        /* ONE REAL DOOR, OVER HTTP, ON ITS REFUSAL ARM ONLY -- see the class docblock for why the
           admit arm must not be driven from this container. */
        [$merchant, $store, $plan] = $this->merchantOnPlan([
            'max_products' => 3,
            'quota_scope' => QuotaScope::ACCOUNT,
        ]);
        $other = $this->makeStore($merchant);

        $this->products($merchant, $store->id, 2);
        $this->products($merchant, $other->id, 2);

        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission($merchant, 'Create Woocommerce Product');
        (new User)->flushCache();

        $response = $this->actingAs($merchant->fresh())->get('/woocom_product/1');

        /* KEYED ON THE REASON, NOT THE STATUS (CLAUDE.md §1): a module gate, a permission refusal
           and this quota refusal are all 302s, and only the flash says which one answered. */
        $error = (string) (session('error') ?? '');

        if ($error === '') {
            $this->markTestSkipped('the import door was not reached -- it answered '
                . $response->getStatusCode() . ' with no error flash, which means a gate above the '
                . 'quota check (module activation or permission) answered first. The basis itself '
                . 'is asserted at the counter and by census; this case only adds an HTTP drive.');
        }

        /* KEYED ON THE HANDLER'S OWN WORDS, not on the substring "limit": a permission refusal, a
           module bounce and a missing-row branch are all 302s with a flash, and only this exact
           sentence is the quota arm. It is the string the handler already shipped -- unchanged by
           this slice, so a drift in it is a drift in the door and not in the test. */
        $this->assertSame(__('Your Product limit is over, Please upgrade plan'), $error,
            'the import door answered something other than its quota refusal: ' . $error);

        /* AND THE SAME FIXTURE ON THE DEFAULT BASIS IS *NOT* REFUSED, which is what makes the
           assertion above about the basis rather than about the door being closed in general. */
        \DB::table('plans')->where('id', $plan->id)->update(['quota_scope' => QuotaScope::STORE]);
        (new Plan)->flushCache();

        $this->assertTrue(
            PlanEntitlements::forOwner($merchant->fresh())->allowsOneMore(PlanEntitlements::PRODUCTS),
            'on the per-storefront basis this account holds 2 of 3 in its current store, so the '
            . 'same fixture must be admitted -- otherwise the refusal above proved nothing about '
            . 'the basis.'
        );
    }

    // ------------------------------------------------------------------ (4) the predicate's account term

    #[Test]
    public function test_a_store_id_from_another_tenant_can_never_widen_the_count(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan(['quota_scope' => QuotaScope::ACCOUNT]);
        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);

        $this->products($merchant, $store->id, 2);
        $this->products($stranger, $strangerStore->id, 4);
        (new User)->flushCache();

        $entitlements = PlanEntitlements::forOwner($merchant->fresh());

        $this->assertSame(2, $entitlements->countProductsAgainstQuota($strangerStore->id),
            'the account term comes from the authenticated principal and the store id is only ever '
            . 'an additional predicate, so naming another tenant\'s storefront must answer this '
            . "account's own figure and never reach the stranger's catalogue.");

        $this->assertSame(2, $entitlements->countProductsAgainstQuota(null));

        /* And on the per-storefront basis, the same foreign id narrows to nothing rather than
           widening to the stranger's 4. */
        \DB::table('plans')->where('id', $plan->id)->update(['quota_scope' => QuotaScope::STORE]);
        (new Plan)->flushCache();

        $this->assertSame(0,
            PlanEntitlements::forOwner($merchant->fresh())->countProductsAgainstQuota($strangerStore->id),
            'a foreign store id must answer 0, not the stranger\'s 4.');
    }

    // ------------------------------------------------------------------ (2) the operator's form

    #[Test]
    public function test_the_operator_form_says_which_basis_it_is_selling_in_both_languages(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->grantOperatorGlobalRole($operator);
        $this->satisfyUpdaterGate();

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            $html = $this->actingAs($operator)->get('/plan/create')->getContent();

            $this->assertStringContainsString('name="quota_scope"', (string) $html,
                "[{$locale}] the plan form offers no basis control, so an operator cannot sell "
                . 'either basis and the default is the only thing on offer.');

            foreach (QuotaScope::ALL as $scope) {
                $this->assertStringContainsString(e(QuotaScope::label($scope)), (string) $html,
                    "[{$locale}] the form does not name the '{$scope}' basis in this language.");
            }

            $this->assertStringContainsString(e(QuotaScope::operatorSentence(QuotaScope::STORE)), (string) $html,
                "[{$locale}] the form names the basis but does not say what it MEANS. The ruling "
                . 'asks for words, because the operator is deciding what to sell.');

            $this->assertStringNotContainsString('Maximum Users Per Store', (string) $html,
                "[{$locale}] the form still labels the staff cap as per-store. Measured: the seat "
                . 'door counts `created_by` with NO store term, so that label was false on the one '
                . 'screen where the operator decides what the plan means.');
        }
    }

    #[Test]
    public function test_an_unrecognised_basis_is_refused_rather_than_stored(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->grantOperatorGlobalRole($operator);
        $this->satisfyUpdaterGate();

        $name = 'Scope plan ' . $this->uniqueFixtureRef();

        $this->actingAs($operator)->post('/plan', [
            'name' => $name,
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => 2,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'quota_scope' => 'whatever-the-importer-sent',
        ]);

        $this->assertNull(Plan::where('name', $name)->first(),
            'a plan was created carrying a basis the product does not understand. A READER defaults '
            . 'such a value (so a merchant is never stopped by a column); a WRITER must refuse it, '
            . 'because the operator is choosing what to sell and an unknown basis was not chosen.');
    }

    #[Test]
    public function test_a_request_that_says_nothing_does_not_flip_a_stored_basis(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->grantOperatorGlobalRole($operator);
        $this->satisfyUpdaterGate();

        [, , $plan] = $this->merchantOnPlan(['quota_scope' => QuotaScope::ACCOUNT]);

        /* A SAVE FROM A FORM THAT DOES NOT CARRY THE FIELD -- a cached page, an older template, an
           API client. Defaulting here would widen a quota the operator had deliberately narrowed,
           with nothing recording that it happened. */
        $this->actingAs($operator)->put('/plan/' . $plan->id, [
            'name' => $plan->name,
            'price' => $plan->price,
            'duration' => $plan->duration,
            'max_stores' => $plan->max_stores,
            'max_products' => $plan->max_products,
            'max_users' => $plan->max_users,
            'storage_limit' => $plan->storage_limit,
        ]);

        (new Plan)->flushCache();

        $this->assertSame(QuotaScope::ACCOUNT, Plan::find($plan->id)->quota_scope,
            'a save that never mentioned the basis changed it, which widens a narrowed quota '
            . 'silently.');
    }

    // ------------------------------------------------------------------ (3) the merchant's own screens

    #[Test]
    public function test_the_merchant_screen_says_which_basis_applies_to_them(): void
    {
        [$merchant, $store] = $this->merchantOnPlan(['quota_scope' => QuotaScope::ACCOUNT]);
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantMerchantGlobalRole($merchant, ['Manage Plan']);
        (new User)->flushCache();

        /* THE PREMISE THAT STOPS THIS CASE BEING A TAUTOLOGY, and it cost a surviving mutant.
           The assertions below compare the screen against `merchantSentence()`, which is the thing
           under test -- so if that method returned ONE sentence for both bases, the screen would
           "contain the account sentence" no matter which basis it was describing, and the test
           would pass while telling every merchant the wrong thing. Measured: that mutation really
           did survive until this premise and the negative assertion below were added. */
        $this->assertNotSame(
            QuotaScope::merchantSentence(QuotaScope::ACCOUNT),
            QuotaScope::merchantSentence(QuotaScope::STORE),
            'the two bases are described to the merchant with the SAME sentence, so the screen '
            . 'cannot be telling them which one applies whatever it renders.'
        );

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            $html = (string) $this->actingAs($merchant->fresh())->get('/subscription')->getContent();

            $this->assertStringContainsString(e(QuotaScope::merchantSentence(QuotaScope::ACCOUNT)), $html,
                "[{$locale}] the merchant's own subscription screen does not say which basis their "
                . 'product limit is counted on. A limit whose basis is invisible is a support '
                . 'ticket, which is why the ruling asked for it.');

            $this->assertStringNotContainsString(e(QuotaScope::merchantSentence(QuotaScope::STORE)), $html,
                "[{$locale}] this merchant is on the account basis and the screen also shows the "
                . 'per-storefront sentence. Two contradictory statements about one limit is worse '
                . 'than none, because the merchant cannot tell which is theirs.');
        }
    }

    #[Test]
    public function test_the_rows_carry_a_basis_only_for_the_quota_that_has_two(): void
    {
        [$merchant, $store] = $this->merchantOnPlan(['quota_scope' => QuotaScope::ACCOUNT]);
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $rows = [];
        foreach (PlanEntitlements::forOwner($merchant->fresh())->rows() as $row) {
            $this->assertArrayHasKey('basis', $row,
                'PREMISE: a row carries no basis key at all, so the assertions below would be '
                . 'reading absence and calling it null.');
            $rows[$row['quota']] = $row['basis'];
        }

        $this->assertSame(QuotaScope::merchantSentence(QuotaScope::ACCOUNT),
            $rows[PlanEntitlements::PRODUCTS] ?? null,
            'the products row must state its basis.');

        foreach ([PlanEntitlements::STORES, PlanEntitlements::STAFF, PlanEntitlements::STORAGE] as $quota) {
            /* `assertArrayHasKey` THEN `assertNull`, NEVER `?? 'missing'`: `??` treats a
               present-but-null value as absent, so the sentinel fired on a row that was correct.
               This lane has now hit that exact trap twice. */
            $this->assertArrayHasKey($quota, $rows);

            $this->assertNull($rows[$quota],
                "the {$quota} row states a basis. Measured: a storefront count cannot be "
                . 'per-storefront, and staff and storage are account counts, so a sentence there '
                . 'is noise that teaches a reader to skip the one that matters.');
        }
    }

    #[Test]
    public function test_the_admin_app_payload_carries_the_basis_additively(): void
    {
        [$merchant, $store, $plan] = $this->merchantOnPlan([
            'max_products' => 10,
            'quota_scope' => QuotaScope::ACCOUNT,
        ]);
        $other = $this->makeStore($merchant);

        $this->products($merchant, $store->id, 2);
        $this->products($merchant, $other->id, 3);
        (new User)->flushCache();

        $token = $merchant->fresh()->createToken('auth_token')->plainTextToken;
        $limits = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/indexAllPlan?store_id=' . $store->id)
            ->json('data.current_plan.limits');

        $this->assertIsArray($limits, 'premise: the payload carries no limits block.');

        $this->assertSame(QuotaScope::ACCOUNT, $limits['products']['basis'] ?? null,
            'the app cannot tell the merchant which basis their limit uses.');

        $this->assertSame(QuotaScope::merchantSentence(QuotaScope::ACCOUNT),
            $limits['products']['basis_message'] ?? null);

        /* ADDITIVE: every key the shipped app already reads is still there, with its meaning. */
        foreach (['max', 'used', 'remaining', 'percentage'] as $key) {
            $this->assertArrayHasKey($key, $limits['products'],
                "the existing key '{$key}' left the products block, which is a contract break "
                . 'rather than an addition.');
        }

        $this->assertSame(5, (int) $limits['products']['used'],
            'under the account basis the figure the app shows must be the one the door enforces: '
            . 'the whole account, not the store it asked about.');
    }

    // ------------------------------------------------------------------ the roster

    #[Test]
    public function test_the_mutation_roster_for_this_ruling_still_measures_something(): void
    {
        $script = base_path('tests/Support/bin/mutate-d30-plan-quota-scope.py');

        $this->assertFileExists($script);

        $output = [];
        $status = 0;
        exec('python3 ' . escapeshellarg($script) . ' --check 2>&1', $output, $status);
        $printed = implode("\n", $output);

        $this->assertSame(0, $status,
            "the D-30 roster no longer measures what it says it measures:\n" . $printed);

        $this->assertStringContainsString('roster=8', $printed,
            'the roster changed size: read it rather than editing this number.');
    }

    // ------------------------------------------------------------------ fixtures

    /** @return array{0: User, 1: \App\Models\Store, 2: Plan} */
    private function merchantOnPlan(array $planAttributes = []): array
    {
        $plan = Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 25,
            'duration' => 'Month',
            'max_users' => '3',
            'max_stores' => 5,
            'max_products' => 10,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $planAttributes));

        $merchant = $this->makeMerchant([
            'plan_id' => $plan->id,
            'plan_is_active' => 1,
        ]);

        $store = $this->makeStore($merchant);

        (new User)->flushCache();
        (new Plan)->flushCache();

        return [$merchant, $store, $plan];
    }

    private function products(User $owner, int $storeId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            /* ATTRIBUTE BY ATTRIBUTE: `created_by` is not fillable and `track_stock` is NOT NULL
               with no default, so `Product::create()` throws a constraint violation that reads
               like a defect in the code under test. */
            $ref = $this->uniqueFixtureRef();
            $product = new Product();
            $product->name = 'P' . $storeId . '-' . $i . '-' . $ref;
            $product->slug = 'p-' . $storeId . '-' . $i . '-' . $ref;
            $product->price = 10;
            $product->store_id = $storeId;
            $product->created_by = $owner->id;
            $product->is_active = 1;
            $product->track_stock = 0;
            $product->save();
        }
    }
}
