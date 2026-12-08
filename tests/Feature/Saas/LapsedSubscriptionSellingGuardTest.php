<?php

namespace Tests\Feature\Saas;

use App\Http\Middleware\LapsedSubscriptionSellingGuard;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * SAAS-004 — "تقييد البيع الجديد بعد انتهاء فترة السماح": RESTRICT NEW SELLING AFTER THE GRACE
 * PERIOD, WHILE PRESERVING EXISTING ORDERS, TRACKING AND SUPPORT.
 * =============================================================================================
 *
 * NOTHING RESTRICTED ANYTHING, MEASURED. Before this slice the whole platform's response to a
 * lapsed subscription was `assignPlan(1)` at the next login — a DOWNGRADE, which switches off
 * stores past plan 1's `max_stores` but does not stop selling on the ones that remain. And
 * `ActiveTheme::handle()`'s own `abort('403', 'The store is not active.')` is COMMENTED OUT, so
 * even a store with `is_active = 0` still serves its storefront and still takes orders. The second
 * half of SAAS-004 was satisfied by accident and the first half did not exist.
 *
 * THE DOORS. **THERE ARE SIX, AND THIS PARAGRAPH SAID THREE UNTIL 2026-12-05 — IN THE FILE WHOSE
 * WHOLE PURPOSE IS TO BE THE TRUSTED ENUMERATION.** It read *"ENUMERATED FROM THE ROUTE TABLE
 * RATHER THAN GUESSED. There are exactly three places a NEW order can be opened from outside the
 * panel"* and listed `process-order`, `place-order` and `place-order-guest`.
 * {@see LapsedSubscriptionSellingGuard} records on its own docblock that THAT SENTENCE WAS THE
 * ERROR: a route table says which routes exist, not which handlers write an order, and three more
 * doors were found by asking the second question. The corrected paragraph went onto the middleware
 * and this one — the one a reviewer opens first — kept the superseded count, which is how a stale
 * premise outlives its own correction. Nothing asserted either paragraph. {@see
 * self::GATED_ENTRY_DOORS} is the machine-checked list, and
 * `test_every_new_order_door_carries_the_guard` drives all six against the live router, so read the
 * constant rather than any prose here, this paragraph included.
 *
 * The six, as the constant holds them:
 *
 *   POST {storeSlug?}/process-order    PaymentController::processOrder   name `payment.process`
 *   POST {storeSlug?}/whatsapp         PaymentController::whatsapp       gated 2026-12-04
 *   POST {storeSlug?}/telegram         PaymentController::whatsapp       gated 2026-12-04
 *   POST api/{slug}/place-order        Api\ApiController::place_order
 *   POST api/{slug}/place-order-guest  Api\ApiController::place_order
 *   POST api/{slug}/order-save         Api\ApiController::ordersave      gated 2026-12-04
 *
 * The first is what the shipped checkout form posts to
 * (`front_end/common/checkout/checkout_form.blade.php` builds `['payment.process', $store->slug]`);
 * `GAP-267` records that the old `{storeSlug?}/place-order` web route pointed at a method that does
 * not exist and was withdrawn. The two relays reach the same writer as the checkout. The last
 * three are the storefront API, which no client in either repository calls — gated anyway,
 * because they create orders.
 *
 * THE ~20 GATEWAY CALLBACK CONTROLLERS ARE DELIBERATELY NOT GATED, and that is a measured decision
 * rather than an omission: `Order::create`/`new Order()` appears in twenty-odd payment controllers,
 * and each of those is the CONTINUATION of a checkout that already passed the door above. Gating a
 * callback would refuse a sale AFTER the shopper's money moved, which is the opposite of what
 * SAAS-004 asks for and the worst failure mode available.
 *
 * AND THE PRESERVED SURFACES ARE ASSERTED POSITIVELY. `{storeSlug?}/track-order`,
 * `{storeSlug?}/support-ticket`, the cart pages and the storefront itself are NOT gated, because
 * SAAS-004 names orders, tracking and support as things to preserve. This project has shipped two
 * "fixes" that broke the storefront with a green board, which is why
 * `EnsureCustomerAuthenticated`'s own docblock insists on positive assertions for the public
 * surface; this file does the same.
 *
 * **THIS SLICE IS LIVE, AND THIS PARAGRAPH SAID THE OPPOSITE UNTIL 2026-12-04.** It read *"INERT
 * UNTIL THE OWNER SETS THE GRACE PERIOD ... `config('saas.grace_period_days')` ships NULL ... So
 * attaching this guard changes NOTHING for any live merchant today"*. Measured against the booted
 * container: `config/saas.php:48` ships `env('SAAS_GRACE_PERIOD_DAYS', 14)` — **the default is
 * present** — because owner decision `J27` settled the period at 14 days on 2026-11-30. So a
 * subscription that lapsed 15 days ago **does** stop new selling on every door this guard is
 * attached to, today, for every merchant.
 *
 * WHY THE STALE SENTENCE MATTERED MORE THAN AN ORDINARY STALE FIGURE. It was the premise a reader
 * would use to decide whether an UNGATED order door is a real divergence or a theoretical one — and
 * it said the whole slice was dormant. It is not: the storefront doors refuse on day 15 and the
 * merchant-side doors do not, which is a live difference in behaviour between two ways of creating
 * the same order. {@see self::test_every_order_writer_is_gated_or_declared()} is the census that
 * makes that difference enumerable, and the owner question it raises is stated in its own docblock.
 *
 * `test_with_no_grace_period_configured_a_lapsed_store_still_sells` REMAINS, and is still not to be
 * "fixed": it pins what happens when the value is explicitly unset, which is a reachable state
 * (`SAAS_GRACE_PERIOD_DAYS=` in an environment file) and must stay a sell rather than a refusal.
 * What changed is that it is no longer the case that keeps the slice inert, because the slice is not.
 */
final class LapsedSubscriptionSellingGuardTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    /**
     * HOW AN `App\Models\Order` ROW IS BORN — THE CREATION VOCABULARY, BOUNDARY-ANCHORED.
     * ---------------------------------------------------------------------------------------------
     *
     * THE FIRST VERSION OF THIS CENSUS USED THE SUBSTRINGS `new Order(` AND `Order::create(`, AND
     * `Order::create(` IS A SUBSTRING OF `PlanOrder::create(`. It reported **39** order writers
     * where there are **18**: twenty of the twenty-one extras were SaaS *plan purchases* in the
     * gateway controllers (`PlanOrder` is the subscription order, a different table and a different
     * model). Had the buckets been built from that list, twenty entries would have invited the
     * reading that a plan purchase is a sale to gate — and gating a plan purchase would stop a
     * lapsed merchant from **paying to come back**, which is the single worst outcome SAAS-004
     * could produce. The collision is why the signal is a boundary-anchored pattern and not a
     * substring, and why {@see self::test_premise_the_substring_form_of_this_signal_over_reports()}
     * keeps the evidence.
     *
     * THE LOOKBEHIND ALLOWS `\` AND REFUSES A LETTER. `\App\Models\Order::create(` is the same
     * class written out in full and must match; `PlanOrder::create(` must not. The construction arm
     * takes an optional backslash-qualified namespace for the same reason.
     *
     * THE VERBS ARE THE WHOLE ELOQUENT CREATION FAMILY, not the two this codebase happens to use.
     * A census keyed on today's two spellings is the "dangerous spellings" shape CLAUDE.md §3
     * records failing repeatedly: `Order::updateOrCreate(...)` added tomorrow would be invisible.
     */
    private const ORDER_CONSTRUCTION = '/\bnew\s+(?:\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\\\\)?Order\s*\(/';

    private const ORDER_CREATION = '/(?<![A-Za-z0-9_])Order::(?:create|make|forceCreate|firstOrCreate|firstOrNew|updateOrCreate|insert|insertGetId)\s*\(/';

    /**
     * BUCKET 1 — THE STOREFRONT ENTRY DOORS, which SAAS-004 restricts and which the owner has
     * already approved restricting. Keyed by what the door is, valued by the route key
     * `middlewareByUri()` produces, so {@see self::test_every_new_order_door_carries_the_guard()}
     * checks each against the router rather than against this list.
     *
     * THREE OF THE SIX WERE ADDED ON 2026-12-04 and are the finding this census was written to
     * produce. `whatsapp`/`telegram` are the checkout payment list's relay options — the shopper
     * posts to them instead of to `process-order` and `PaymentController::whatsapp()` writes an
     * `Order::SOURCE_STOREFRONT` row with, in that method's own words, "no gateway" inside it.
     * `order-save` is the storefront API's analogue of `place-order`, which was already gated.
     * All three sold on day 15 of a lapse while the other three refused.
     */
    public const GATED_ENTRY_DOORS = [
        'web checkout' => 'POST {storeSlug?}/process-order',
        'web checkout, WhatsApp relay' => 'POST {storeSlug?}/whatsapp',
        'web checkout, Telegram relay' => 'POST {storeSlug?}/telegram',
        'storefront API' => 'POST api/{slug}/place-order',
        'storefront API, guest' => 'POST api/{slug}/place-order-guest',
        'storefront API, order-save' => 'POST api/{slug}/order-save',
    ];

    /** Where the open question is stated for the owner. Asserted to exist, and to name every row of bucket 3. */
    public const OWNER_QUESTION_DOCUMENT = 'docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md';

    /** The writers those doors reach. A writer is not always the method the route names. */
    public const GATED_ENTRY_WRITERS = [
        // `processOrder()` -> `processPayment()` -> `PaymentService::process()` -> here, and the
        // same method is also the generic gateway return; see GATEWAY_CONTINUATION_WRITERS.
        'PaymentController::getProductStatus' => 'reached from processOrder(), POST process-order (gated) [2026-11-30]',
        'PaymentService::getProductStatus' => 'reached only from PaymentService::process(), itself called only from PaymentController::processPayment() inside the gated processOrder() [2026-11-30]',
        'PaymentController::whatsapp' => 'POST {storeSlug?}/whatsapp and /telegram, gated 2026-12-04',
        'ApiController::place_order' => 'POST api/{slug}/place-order and place-order-guest (gated) [2026-11-30]',
        'ApiController::ordersave' => 'POST api/{slug}/order-save, gated 2026-12-04',
    ];

    /**
     * BUCKET 2 — THE GATEWAY CONTINUATIONS, DELIBERATELY NOT GATED, and this is the bucket whose
     * reasoning must not be "simplified". Each of these is reached when a shopper comes BACK from a
     * payment provider, so a refusal here refuses a sale **after the money has moved** — the worst
     * failure mode SAAS-004 has available, and the opposite of what it asks for.
     *
     * `PaymentController::getProductStatus` IS IN BOTH BUCKETS, AND THAT IS THE MEASUREMENT THAT
     * MATTERED MOST. It is the writer behind the gated `process-order` **and** is itself routed at
     * `ANY {storeSlug?}/get-payment-status`, which looks exactly like an ungated bypass of the
     * guard. It is not: `store.payment.status` is built as a `return_url`, `callback_url` or
     * `success_url` **48 times** in `PaymentService`, so it is the generic storefront return. Do
     * not gate it. The three doors added to bucket 1 were separated from this one by that
     * measurement and by nothing else.
     */
    public const GATEWAY_CONTINUATION_WRITERS = [
        'AuthorizeNetPaymnetController::getOrderPaymentStatus' => 'ANY {storeSlug?}/authorizenet-status [2026-11-30]',
        'CinetPayController::getProductStatus' => 'ANY {storeSlug?}/get-payment-cinetPay [2026-11-30]',
        'EasebuzzController::getProductStatus' => 'ANY {storeSlug?}/get-payment-easebuzz [2026-11-30]',
        'KhaltiPaymnetController::getOrderPaymentStatus' => 'POST {storeSlug?}/order-khalti [2026-11-30]',
        'NMIPayController::getNMIProductStatus' => 'ANY {storeSlug?}/get-payment-NMI [2026-11-30]',
        'PaiementProPaymentController::getProductStatus' => 'ANY {storeSlug?}/get-payment-paiementpro [2026-11-30]',
        'PayUPaymentController::getProductStatus' => 'the PayU return leg [2026-11-30]',
    ];

    /**
     * BUCKET 3 — THE MERCHANT-SIDE WRITERS. **THE SELLING POLICY IS DECIDED (2026-12-06) AND THIS
     * MAP IS WHERE IT IS RECORDED**, asserted in both directions by
     * {@see self::test_the_merchant_side_selling_gate_is_wired_and_inert_by_default()}.
     *
     * SAAS-004 asks to restrict NEW SELLING. Every row here creates an order without a shopper
     * checking out: a merchant typing a phone order into the panel, the admin Flutter app, a POS
     * till serving someone standing in the shop, an exchange that replaces a returned item, and a
     * lottery draw that records the prize as a paid order.
     *
     * THE RULING: **gate new sales, not obligations.** The panel, the admin app and the till are
     * new sales and carry `LapsedSubscriptionMerchantSellingGuard`. The exchange path is the
     * completion of an obligation the merchant already incurred — the customer has handed the
     * goods back — creates no new revenue, and stays OPEN. The vendored lottery draw is out of
     * scope because `packages/workdo/` is not edited here. Reasoning, in the project's tie-break
     * order, is in `LapsedSubscriptionMerchantSellingGuard`'s docblock and in §3 of
     * `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`.
     *
     * The POS counter case the question raised is answered by WHAT THE MERCHANT SEES rather than by
     * leaving the till open: the merchant-side refusal names the lapse and links to renewal, which
     * the shopper-facing refusal deliberately does not.
     *
     * A ROW'S REASON SAYS WHICH DISPOSITION IT HOLDS, so changing one requires editing it here,
     * which is where the next reader meets the ruling.
     */
    /*
     * OWNER DECISION 2026-12-07 — THE MERCHANT-SIDE SELLING GATE IS WIRED, INERT BY DEFAULT.
     * ================================================================================
     * `SAAS-004`'s merchant-side selling gate is a MATERIAL BUSINESS RULE: it would refuse a
     * lapsed merchant's own new-order creation from the panel, the admin app and the POS till.
     * The lane's own §3 question ("None of them will be gated without a decision from you") put
     * that to the owner. First answer (§3b): INTEGRATE INERT, HOLD GATE — ship the guard but wire
     * it to no door. Then the same-day completion directive (§3c): implement the §3a ruling across
     * the doors for dev/test WITHOUT production activation. So each NEW-SALE writer below now
     * CARRIES the guard, but enforcement is gated behind `saas.merchant_selling_gate_active`, which
     * DEFAULTS FALSE — inert in production until the owner sets `SAAS_MERCHANT_SELLING_GATE`.
     * `test_the_merchant_side_selling_gate_is_wired_and_inert_by_default` asserts exactly that: the
     * class exists, the doors DO carry it, the activation flag ships false, and the ruling document
     * records it. "Activation remains an owner decision" is preserved AS that flag. The storefront
     * guard (`LapsedSubscriptionSellingGuard`, owner decision `J27`) is a SEPARATE, already-approved
     * control and stays live.
     */
    public const MERCHANT_SIDE_WRITERS = [
        'OrderController::store' => 'merchant panel manual order, POST order — a NEW SALE: LapsedSubscriptionMerchantSellingGuard WIRED, enforcing only when saas.merchant_selling_gate_active is set (default false, inert in production) [wired 2026-12-07]',
        'DashboardController::createOrderViaApi' => 'admin Flutter app, POST api/admin/createOrderViaApi — a NEW SALE: LapsedSubscriptionMerchantSellingGuard WIRED, flag-gated (default false, inert in production) [wired 2026-12-07]',
        'PosController::store' => 'POS till, POST pos and POST pos/data/store — a NEW SALE: LapsedSubscriptionMerchantSellingGuard WIRED, flag-gated (default false, inert in production) [wired 2026-12-07]',
        'OrderReplacement::cancelAndReplace' => 'exchange/replacement service, no route of its own — COMPLETES AN OBLIGATION already incurred, creates no new revenue: not gated [decided 2026-12-06]',
        'ChannelOrderImporter::writeOrder' => 'sales-channel import (P04-CH-01), no route of its own — records a sale already concluded on another channel, so gating it would lose the record and desynchronise stock rather than prevent a sale: not gated [held 2026-12-07]',
    ];

    /**
     * BUCKET 4 — NAMES THE VOCABULARY BUT WRITES NO ORDER. Each of these is a real code site, not
     * a comment (the scanner drops comments by token type), and each is a `new Order()` that is
     * never persisted.
     */
    public const NOT_AN_ORDER_WRITER = [
        'OrderController::order_grid_view' => '->query(new Order()) — a datatable query target, a read [2026-12-04]',
        'OrderController::order_kanban_view' => '->query(new Order()) — a datatable query target, a read [2026-12-04]',
    ];

    /**
     * THE VENDORED MODULES ARE A SEPARATE POPULATION, because `applicationFiles()` walks `app/`
     * only and `packages/workdo/` must never be edited. Measured 2026-12-04: four sites, of which
     * exactly one writes an order on a request path.
     */
    public const VENDORED_WRITERS = [
        'packages/workdo/LotteryPrizes/src/app/Http/Controllers/LotteryResultController.php' =>
            'LotteryResultController::store — a lottery draw saves a Paid order per winning ticket. '
            . 'A merchant-side writer: same open owner question as bucket 3, and uneditable here anyway [2026-12-04]',
        'packages/workdo/AutomaticOrderPrinting/src/app/Http/Controllers/AutomaticOrderPrintingController.php' =>
            'invoice_preview() builds an unsaved new Order() to render a template sample — writes nothing [2026-12-04]',
        'packages/workdo/LynomiaChat/src/database/seeders/LynomiaStagingFixtureSeeder.php' =>
            'a seeder, on no request path [2026-12-04]',
    ];

    /**
     * Every method in `app/` that constructs or creates an `App\Models\Order`, as
     * `Class::method => body`. Uses the shared tokenising scanner — so comments are dropped by
     * token type and method bodies are cut by brace matching — and applies this file's own
     * boundary-anchored signal, which is where the signal belongs.
     *
     * @return array<string, string>
     */
    private function orderWritingMethods(): array
    {
        $found = [];

        foreach ($this->applicationFiles() as $relative) {
            $class = basename($relative, '.php');

            foreach ($this->methodsIn($relative) as $method) {
                if (preg_match(self::ORDER_CONSTRUCTION, $method['body']) === 1
                    || preg_match(self::ORDER_CREATION, $method['body']) === 1) {
                    $found[$class . '::' . $method['name']] = $method['body'];
                }
            }
        }

        return $found;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 3,
            'max_products' => 50,
            'max_users' => 3,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $overrides));
    }

    /** A store whose owner's subscription expired `$daysAgo` days ago. */
    private function storeWhoseOwnerLapsed(int $daysAgo): Store
    {
        $plan = $this->makePlan();
        [$merchant, $store] = $this->makeTenant();

        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $merchant->save();

        return $store;
    }

    private function storeWhoseOwnerIsPaidUp(): Store
    {
        $plan = $this->makePlan();
        [$merchant, $store] = $this->makeTenant();

        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = date('Y-m-d', strtotime('+20 days'));
        $merchant->save();

        return $store;
    }

    // ------------------------------------------------- the store-keyed predicate

    #[Test]
    public function test_the_predicate_reads_the_stores_own_owner(): void
    {
        config(['saas.grace_period_days' => 7]);

        $lapsed = $this->storeWhoseOwnerLapsed(30);
        $current = $this->storeWhoseOwnerIsPaidUp();

        $this->assertTrue(SubscriptionLifecycle::restrictsNewSellingForStore($lapsed));
        $this->assertFalse(SubscriptionLifecycle::restrictsNewSellingForStore($current));
    }

    /**
     * A STORE WHOSE OWNER CANNOT BE READ AS A MERCHANT IS NOT RESTRICTED.
     *
     * `stores.created_by` is written as the merchant's own id at both creation sites
     * (`StoreController::store()` writes `$user->id` on the self-service path and again on the
     * operator path, where it is the NEW merchant and not the operator). But a selling door must
     * never refuse a sale because an ownership read was ambiguous, so a missing owner, a non-admin
     * owner and a null store all answer "do not restrict" — fail-open on the RESTRICTION, which is
     * fail-safe for the merchant's revenue. CLAUDE.md records `created_by = 1` being read as a
     * tenant costing an account takeover, so the type check is not optional.
     */
    #[Test]
    public function test_a_store_with_no_readable_merchant_owner_is_not_restricted(): void
    {
        config(['saas.grace_period_days' => 0]);

        $this->assertFalse(
            SubscriptionLifecycle::restrictsNewSellingForStore(null),
            'a null store restricts nothing'
        );

        /*
         * A STORE WITH A DANGLING `created_by` CANNOT BE BUILT, AND THAT IS A SCHEMA FACT WORTH
         * RECORDING RATHER THAN WORKING AROUND: `stores.created_by` carries a FOREIGN KEY, so
         * setting it to a missing id fails with "FOREIGN KEY constraint failed". The predicate's
         * missing-owner branch is therefore unreachable through the schema and is kept as defence
         * for a partially-selected model or a future schema change, not as a live case. The
         * null-store branch above and the non-admin branch below are the reachable ones.
         */
        $staffOwned = $this->storeWhoseOwnerLapsed(30);
        $owner = User::withoutGlobalScopes()->find($staffOwned->created_by);
        $owner->type = 'staff';
        $owner->save();

        $this->assertFalse(
            SubscriptionLifecycle::restrictsNewSellingForStore($staffOwned->fresh()),
            'a store whose owner is not a type-admin row restricts nothing'
        );

        /*
         * AND THIS ASSERTION IS REDUNDANT DEFENCE RATHER THAN THE CONTROL, stated because a mutant
         * proved it: replacing `restrictsNewSellingForStore()`'s `isMerchant($owner)` with a plain
         * `$owner === null` left every case here green. `restrictsNewSelling()` -> `stateFor()`
         * applies its OWN `isMerchant()` and answers `NOT_A_MERCHANT`, so the type test is enforced
         * twice and either copy alone is sufficient. The outer one is kept -- two spellings of an
         * ownership test on a selling door is the cheap direction -- but it is not what makes the
         * assertion above pass, and a reader should not believe it is.
         */
        $this->assertSame(
            SubscriptionLifecycle::NOT_A_MERCHANT,
            SubscriptionLifecycle::stateFor(
                User::withoutGlobalScopes()->find($staffOwned->created_by),
                null
            ),
            'the inner predicate is where the type test actually bites'
        );
    }

    /**
     * ADDED BECAUSE A MUTANT SURVIVED: the predicate must work on a PARTIALLY-SELECTED `Store`.
     *
     * Replacing `StorePlan::ownerOf($store)` with a bare `User::find($store->created_by)` left
     * every other case green, because a fully-hydrated `Store` always carries `created_by` — so
     * the reuse looked cosmetic. It is not. `StorePlan::ownerOf()` re-reads `created_by` from the
     * table when the model it was handed does not have it, which is exactly what a caller doing
     * `Store::select('id', 'slug')->find(...)` hands over; the bare read gets null, `User::find(null)`
     * is null, and the guard fails open on a store whose subscription is past grace.
     *
     * That is the kind of difference this codebase has paid for before — `StorePlan` exists because
     * a global `admin_details` cache made every store answer with ONE merchant's plan — so the
     * seam is now load-bearing here rather than a tidy-up.
     */
    #[Test]
    public function test_the_predicate_works_on_a_store_selected_without_its_owner_column(): void
    {
        config(['saas.grace_period_days' => 0]);

        $lapsed = $this->storeWhoseOwnerLapsed(30);

        $partial = Store::withoutGlobalScopes()->select(['id', 'slug'])->find($lapsed->id);

        $this->assertNull(
            $partial->getAttribute('created_by'),
            'premise: the column really is absent from this model, which is what makes the case'
        );

        $this->assertTrue(
            SubscriptionLifecycle::restrictsNewSellingForStore($partial),
            'a partially-selected store must not fail open'
        );
    }

    // ------------------------------------------------- the guard, called directly

    /**
     * CALLED DIRECTLY, NOT THROUGH A ROUTE, AND THAT IS DELIBERATE. CLAUDE.md: "A HANDLER-LEVEL
     * CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST" — and the converse
     * applies here. `payment.process` sits behind `ActiveTheme` and `themelanguage` and renders a
     * theme view, so an HTTP probe's status says as much about theme resolution as about this
     * guard. Driving `handle()` with a `$next` that records whether it ran is the only assertion
     * that distinguishes "refused" from "failed for another reason".
     */
    private function drive(Store $store, bool $json = false): array
    {
        $ran = false;
        $request = \Illuminate\Http\Request::create(
            ($json ? '/api/' : '/') . $store->slug . ($json ? '/place-order' : '/process-order'),
            'POST'
        );

        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }

        $response = (new LapsedSubscriptionSellingGuard())->handle(
            $request,
            function () use (&$ran) {
                $ran = true;

                return response('reached the handler');
            },
            $store->slug
        );

        return ['passed' => $ran, 'response' => $response];
    }

    #[Test]
    public function test_a_store_past_the_grace_period_cannot_open_a_new_order(): void
    {
        config(['saas.grace_period_days' => 7]);

        $result = $this->drive($this->storeWhoseOwnerLapsed(30));

        $this->assertFalse($result['passed'], 'the checkout handler must not be reached');
        $this->assertSame(302, $result['response']->getStatusCode());
    }

    #[Test]
    public function test_a_paid_up_store_sells_exactly_as_before(): void
    {
        config(['saas.grace_period_days' => 7]);

        $result = $this->drive($this->storeWhoseOwnerIsPaidUp());

        $this->assertTrue($result['passed'], 'a paying merchant must be untouched');
    }

    #[Test]
    public function test_a_store_inside_the_grace_period_still_sells(): void
    {
        config(['saas.grace_period_days' => 7]);

        $result = $this->drive($this->storeWhoseOwnerLapsed(3));

        $this->assertTrue($result['passed'], 'the grace period is time to pay, not a soft block');
    }

    /**
     * AN EXPLICITLY UNSET GRACE PERIOD STILL SELLS — AND THIS IS NO LONGER "the case that keeps
     * this slice inert", WHICH IS WHAT THIS DOCBLOCK CLAIMED UNTIL 2026-12-04.
     *
     * The slice is live: `config/saas.php:48` ships a default of **14** since owner decision `J27`
     * (2026-11-30), so day 15 restricts new selling. This case does not hold that back; it pins a
     * different and still-reachable state — the value explicitly emptied, as `SAAS_GRACE_PERIOD_DAYS=`
     * in an environment file does, which `SubscriptionLifecycle::graceDays()` answers `null` for.
     *
     * STILL DO NOT "FIX" IT, and the reason is unchanged in substance: with no period at all the
     * system does not know when a restriction would start, and guessing produces a refusal nobody
     * authorised. `EXPIRED_GRACE_UNDEFINED` sells. What must not be inferred from this case any
     * more is that the shipped configuration behaves the same way — it does not.
     */
    #[Test]
    public function test_with_no_grace_period_configured_a_lapsed_store_still_sells(): void
    {
        config(['saas.grace_period_days' => null]);

        $result = $this->drive($this->storeWhoseOwnerLapsed(365));

        $this->assertTrue(
            $result['passed'],
            'the grace period is an owner decision; until it is set, nothing is restricted'
        );

        // AND THE REASON IS NAMED, so "not restricted" cannot be read as "subscription fine".
        $store = $this->storeWhoseOwnerLapsed(365);
        $owner = User::withoutGlobalScopes()->find($store->created_by);

        $this->assertSame(
            SubscriptionLifecycle::REASON_GRACE_UNDEFINED,
            SubscriptionLifecycle::whyNotRestricted($owner, Plan::find($owner->plan_id))
        );
    }

    /**
     * NEVER 401, ON EITHER SHAPE. The shipped Flutter client force-clears its session on any 401
     * (`lib/network/network.dart`'s `_handleUnauthorized`), so a subscription refusal must not be
     * one — the same rule `EnsureCustomerAuthenticated` records at length.
     */
    #[Test]
    public function test_the_refusal_is_never_a_401(): void
    {
        config(['saas.grace_period_days' => 0]);

        foreach ([false, true] as $json) {
            $result = $this->drive($this->storeWhoseOwnerLapsed(30), $json);

            $this->assertFalse($result['passed']);
            $this->assertNotSame(
                401,
                $result['response']->getStatusCode(),
                ($json ? 'json' : 'web') . ': a 401 logs the shipped client out'
            );
        }
    }

    /** A JSON caller gets JSON, not a redirect to a theme page. */
    #[Test]
    public function test_a_json_caller_is_refused_in_json(): void
    {
        config(['saas.grace_period_days' => 0]);

        $result = $this->drive($this->storeWhoseOwnerLapsed(30), true);

        $this->assertFalse($result['passed']);
        $this->assertSame(403, $result['response']->getStatusCode());
        $this->assertJson((string) $result['response']->getContent());
    }

    // ------------------------------------------------- the guard THROUGH the real route

    /**
     * ADDED BECAUSE A MUTANT SURVIVED, AND IT IS THE MOST IMPORTANT CASE IN THE FILE.
     *
     * Deleting `?? $request->route('slug')` from `resolveStore()` — so the guard reads only
     * `{storeSlug}` and the two API doors resolve NULL — left all eleven earlier cases green. The
     * reason is that `drive()` hands the slug in as the third middleware parameter, so it never
     * exercises route resolution at all, and the wiring cases only assert that the class is
     * ATTACHED. A guard that is attached and resolves nothing is exactly the failure this file's
     * own docblock warns about, and nothing here could see it.
     *
     * So this drives `POST api/{slug}/place-order` over HTTP, through `custom.auth` with a real
     * customer token, and requires the 403 to come from THIS guard — both directions, so a 403 for
     * some other reason cannot stand in for the measurement.
     */
    #[Test]
    public function test_the_api_door_resolves_its_own_slug_parameter(): void
    {
        config(['saas.grace_period_days' => 0]);

        $lapsed = $this->storeWhoseOwnerLapsed(30);
        $shopper = \App\Models\Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $this->uniqueFixtureRef(),
            'email' => 'shop' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('shopper-password-1'),
            'store_id' => $lapsed->id,
        ]);
        $token = $shopper->createToken('auth_token')->plainTextToken;

        $refused = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/' . $lapsed->slug . '/place-order', []);

        $this->assertSame(
            403,
            $refused->getStatusCode(),
            'the guard must resolve the API route\'s {slug} and refuse. Body: '
            . substr((string) $refused->getContent(), 0, 300)
        );
        $this->assertSame(
            __('This store is not accepting new orders at the moment.'),
            $refused->json('message'),
            'and the 403 must be THIS guard, not some other refusal on the same path'
        );

        // THE OTHER DIRECTION: the same call on a paid-up store is NOT refused by this guard. It
        // may well fail for its own reasons -- `place_order` with an empty body -- so the control
        // is the guard's own message, never the status.
        $current = $this->storeWhoseOwnerIsPaidUp();
        $shopper2 = \App\Models\Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $this->uniqueFixtureRef(),
            'email' => 'shop' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('shopper-password-1'),
            'store_id' => $current->id,
        ]);
        $token2 = $shopper2->createToken('auth_token')->plainTextToken;

        $allowed = $this->withHeader('Authorization', 'Bearer ' . $token2)
            ->postJson('/api/' . $current->slug . '/place-order', []);

        $this->assertNotSame(
            __('This store is not accepting new orders at the moment.'),
            $allowed->json('message'),
            'a paying merchant must not be refused by this guard'
        );
    }

    /**
     * `GAP-1403` ITEM (g), WHICH THAT ROW CARRIED AS **OPEN, RECORD ONLY** — closed 2026-12-05.
     *
     * The guard chose its answer shape from the CALLER's `Accept` header
     * (`$request->expectsJson() || $request->ajax()`), so an `api/` caller that sent no such header
     * fell to `redirect()->back()->with('error', ...)`. The `api` middleware group has no
     * `StartSession`, so what that caller actually got was a **302 to `/` and a flash nobody can
     * read** — on a path where every other answer in the product is JSON.
     *
     * THE SHAPE OF THE FIX IS THE PROJECT'S OWN RULE, not a preference. `CLAUDE.md` §1 records
     * `P1-SEC-73`: *"decide 'panel' by the route (`PlatformUploadPolicy::panelSession()`), never by
     * `auth('web')->check()`"*. A request's `Accept` header is caller-supplied in exactly the same
     * way, and the question *"is this an API door"* has an answer that cannot be influenced from
     * outside: the ROUTE the request was matched to. So the guard asks the route first and the
     * header only for the routes where both answers are legitimate.
     *
     * WHAT IS NOT CHANGED, AND IT IS THE HALF THAT NEEDS AN OWNER. The same `GAP-1403` bullet also
     * notes that this envelope is `{status: false}` at **403** where `ApiResponser` ships
     * `{status: 0}` at **200**. That is a public API compatibility question — `CLAUDE.md` §2
     * reserves those to the owner — and the 403 is deliberate for a reason recorded in this class's
     * docblock (never 401, because the shipped Flutter client force-clears on one). So the status
     * code and the envelope are untouched here; only the medium is corrected, and the row's
     * remaining half is restated in `PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`.
     *
     * Still latent rather than live: no endpoint in
     * `tests/Support/ApiContract/manifests/flutter-endpoints.json` names any of the three API
     * doors, so no shipped client sees either shape today.
     */
    #[Test]
    public function test_an_api_door_answers_in_json_even_when_the_caller_sends_no_accept_header(): void
    {
        config(['saas.grace_period_days' => 0]);

        $lapsed = $this->storeWhoseOwnerLapsed(30);
        $shopper = \App\Models\Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $this->uniqueFixtureRef(),
            'email' => 'shop' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('shopper-password-1'),
            'store_id' => $lapsed->id,
        ]);
        $token = $shopper->createToken('auth_token')->plainTextToken;

        // `post()` rather than `postJson()`: no `Accept: application/json`, no `X-Requested-With`.
        $refused = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->post('/api/' . $lapsed->slug . '/place-order', []);

        $this->assertFalse(
            $refused->isRedirect(),
            'an api/ caller was answered with a redirect. The `api` group has no StartSession, so '
            . 'that is a 302 to / and a flash nobody can read, where every other answer on this '
            . 'path is JSON. Location: ' . (string) $refused->headers->get('Location')
        );

        $this->assertStringContainsString(
            'application/json',
            (string) $refused->headers->get('Content-Type'),
            'the refusal on an api/ route is not JSON'
        );

        /*
         * KEYED ON THE REASON, NOT THE STATUS, which is this repository's rule for a refusal
         * assertion: a 403 from some other gate and a 403 from this one are the same code and
         * opposite facts.
         */
        $this->assertSame(
            __('This store is not accepting new orders at the moment.'),
            $refused->json('message'),
            'the JSON answer is not THIS guard\'s refusal'
        );

        /*
         * AND THE OTHER DIRECTION, because "always answer JSON" would satisfy the assertions above
         * on a guard that had stopped refusing anything: the identical call against a paid-up store
         * must not carry this guard's message. It may fail for `place_order`'s own reasons.
         */
        $current = $this->storeWhoseOwnerIsPaidUp();
        $shopper2 = \App\Models\Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $this->uniqueFixtureRef(),
            'email' => 'shop' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('shopper-password-1'),
            'store_id' => $current->id,
        ]);
        $token2 = $shopper2->createToken('auth_token')->plainTextToken;

        $allowed = $this->withHeader('Authorization', 'Bearer ' . $token2)
            ->post('/api/' . $current->slug . '/place-order', []);

        $this->assertNotSame(
            __('This store is not accepting new orders at the moment.'),
            $allowed->json('message'),
            'a paying merchant must not be refused by this guard'
        );
    }

    /**
     * THE WEB DOORS KEEP THEIR REDIRECT, which is the half a route-shaped rule could break. A
     * shopper on `{slug}/process-order` is in a browser with a session, and a JSON body there would
     * be a blank page instead of the storefront with a message on it.
     */
    #[Test]
    public function test_a_storefront_browser_door_still_gets_a_redirect_with_the_flash(): void
    {
        config(['saas.grace_period_days' => 0]);

        $result = $this->drive($this->storeWhoseOwnerLapsed(30), false);

        $this->assertFalse($result['passed']);
        $this->assertTrue(
            $result['response']->isRedirect(),
            'a browser door answered something other than a redirect, so the shopper gets no page'
        );

        /*
         * AND THE FLASH THIS CASE IS NAMED FOR. Added 2026-12-05 by the integrator, on an
         * independent review of the `GAP-1403` (g) change: the name promised the flash and the body
         * asserted only the 302, so a mutant deleting `->with('error', $message)` from `handle()`
         * survived it and a shopper getting a bare redirect with no message read as a pass. That is
         * the user-visible half the case exists for -- a redirect alone is indistinguishable from
         * the storefront simply reloading.
         */
        $this->assertSame(
            __('This store is not accepting new orders at the moment.'),
            $result['response']->getSession()->get('error'),
            'the browser door redirected without flashing the refusal, so the shopper is returned '
            . 'to the checkout with no explanation'
        );
    }

    // ------------------------------------------------- the route wiring, both directions

    /**
     * Middleware per `<VERB> <uri>`, with EVERY verb a route answers listed separately.
     *
     * `payment.process` is declared with `Route::any`, so its method list is
     * `GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS` and keying on `implode('|', methods())` produced
     * `GET|HEAD|POST|PUT|... {storeSlug?}/process-order` — which no `POST {storeSlug?}/...` lookup
     * could ever find. The premise assertion in each case reported that as a missing route rather
     * than as a missing guard, which is the only reason it was not read as a wiring failure.
     *
     * @return array<string, list<string>> "<VERB> <uri>" => middleware
     */
    private function middlewareByUri(): array
    {
        $out = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $key = $method . ' ' . $route->uri();
                /*
                 * STRINGS ONLY. `gatherMiddleware()` can return a CLOSURE -- some routes in this
                 * application register middleware inline -- and `array_unique()` stringifies its
                 * input, so "Object of class Closure could not be converted to string" came out of
                 * this line rather than any assertion. A closure is not a class name and this map
                 * only ever answers "is this class present".
                 */
                $out[$key] = array_values(array_unique(array_merge(
                    $out[$key] ?? [],
                    array_filter($route->gatherMiddleware(), 'is_string')
                )));
            }
        }

        return $out;
    }

    /**
     * EVERY ORDER WRITER IS ACCOUNTED FOR — THE SAFE SET, NOT A LIST OF DOORS SOMEBODY THOUGHT OF.
     * =============================================================================================
     *
     * WHAT WAS WRONG WITH THE SIBLING CASE BELOW, WHICH IS KEPT AND IS STILL USEFUL. It names three
     * route URIs and asserts each carries the guard. That is a **dangerous-spellings list wearing a
     * safe-set costume**, which CLAUDE.md records as a repeat defect source here: it proves the
     * three doors it names are gated and says nothing about a fourth. Measured 2026-12-04, there are
     * SIX further methods in `app/` that create an `Order` row and are not storefront checkout —
     * the merchant panel, the admin API, POS, the exchange replacement path, and two in vendored
     * modules — and the old formulation was blind to every one of them.
     *
     * THE INVERSION. `Order` is the only writer of the `orders` table (measured: no
     * `DB::table('orders')->insert` anywhere in `app/` or `packages/workdo/`), so every creation
     * site names `new Order` or `Order::create(`. This case enumerates those methods from
     * comment-stripped source and requires each to appear in exactly one declared bucket. **A new
     * order writer added anywhere in `app/` fails this case by default**, which is the property the
     * three-URI list could never have.
     *
     * COMMENT-STRIPPED, because this codebase has been bitten eight times by a census that matched
     * prose about the thing it measures — and `LapsedSubscriptionSellingGuard`'s own docblock
     * contains the literal `new Order()` while explaining which sites it deliberately skips.
     *
     * THE BUCKETS ARE A CLASSIFICATION, NOT AN EXEMPTION. Each entry carries the reason it is where
     * it is, and {@see self::GATED_ENTRY_DOORS} is checked against the router by the sibling case,
     * so a door declared gated and not gated reddens there.
     */
    #[Test]
    public function test_every_order_writer_is_gated_or_declared(): void
    {
        $writers = array_keys($this->orderWritingMethods());

        $this->assertGreaterThan(5, count($writers),
            'the order-writer census found almost nothing, so this case would pass whatever the '
            . 'doors do. The signal strings, not the codebase, are the likely cause — `Order` is '
            . 'the only writer of the `orders` table, so every site names one of them.');

        $declared = array_merge(
            array_keys(self::GATED_ENTRY_WRITERS),
            array_keys(self::GATEWAY_CONTINUATION_WRITERS),
            array_keys(self::MERCHANT_SIDE_WRITERS),
            array_keys(self::NOT_AN_ORDER_WRITER)
        );

        $undeclared = array_values(array_diff($writers, $declared));
        sort($undeclared);

        $this->assertSame([], $undeclared, sprintf(
            "These methods create an `Order` row and are in no SAAS-004 bucket:\n  %s\n\n"
            . "SAAS-004 restricts NEW SELLING for a lapsed subscription, and the guard is LIVE "
            . "(`config/saas.php` ships a 14-day period since `J27`), so a new order writer is a "
            . "new way to sell. Put it in one of the four buckets with a reason and a date. DO NOT "
            . "attach the guard to make this pass: whether a merchant-side door should refuse is an "
            . "owner question this file states and does not answer.",
            implode("\n  ", $undeclared)
        ));

        $gone = array_values(array_diff($declared, $writers));
        sort($gone);

        $this->assertSame([], $gone, sprintf(
            "These methods are declared as order writers and no longer create an `Order` row:\n  %s"
            . "\n\nEither they were renamed — re-point the declaration — or they stopped writing "
            . "orders, in which case the entry is a false statement about this surface. A stale "
            . "declaration is how a bucket becomes an excuse.",
            implode("\n  ", $gone)
        ));
    }

    /**
     * THE PREMISE THE CENSUS RESTS ON: ELOQUENT IS THE ONLY WRITER OF THE `orders` TABLE.
     *
     * A census over `App\Models\Order` is a census over order creation only while nothing inserts
     * into the table behind the model's back. Measured 2026-12-04 across `app/` and
     * `packages/workdo/`: `table('orders')` appears at 15 sites in `app/` and **zero** in the
     * vendored modules, and not one of them is followed by an insert verb. This case keeps that
     * measurement from decaying silently — a `DB::table('orders')->insert(...)` added anywhere
     * would be a selling door no amount of bucket discipline could see.
     */
    /**
     * AND ONE OF THE THREE NEW DOORS IS DRIVEN OVER HTTP, THROUGH THE ROUTER, because the census
     * above proves a CLASS IS IN `gatherMiddleware()` and that is not the same claim.
     *
     * CLAUDE.md §1 records that a later route declaration **replaces** an earlier one for the same
     * method+URI and silently drops its middleware; `gatherMiddleware()` on the registered route
     * does see the surviving declaration, but it still cannot tell you that the stack as composed
     * refuses — an earlier middleware could answer first, which is exactly how a handler-level
     * check behind an `abort()`ing middleware became invisible to its own HTTP tests (`GAP-307`).
     * `{storeSlug?}/whatsapp` is the one of the three that needs no bearer token, so it is the one
     * driven here.
     *
     * THE ASSERTION IS KEYED ON THE REASON, NOT THE STATUS. A storefront POST can 403 for several
     * reasons and `ActiveTheme`/`themelanguage` sit ahead of this guard in the stack, so the
     * refusal is identified by the guard's own sentence, which nothing else in the application
     * emits. The paid-up half asserts the absence of that sentence rather than a success status:
     * the handler beyond the guard needs a cart this fixture does not build, so "it got past the
     * guard" is the only honest positive claim available here.
     */
    #[Test]
    public function test_the_relay_door_refuses_through_the_real_router(): void
    {
        config(['saas.grace_period_days' => 7]);

        $refusal = __('This store is not accepting new orders at the moment.');

        $lapsed = $this->storeWhoseOwnerLapsed(30);
        $refused = $this->postJson('/' . $lapsed->slug . '/whatsapp', []);

        $refused->assertStatus(403);
        $this->assertSame($refusal, $refused->json('message'),
            'POST {storeSlug?}/whatsapp must be refused BY THE SAAS-004 GUARD. A 403 from anything '
            . 'else here would photograph as a pass while the guard was never reached.');

        $paidUp = $this->storeWhoseOwnerIsPaidUp();
        $allowed = $this->postJson('/' . $paidUp->slug . '/whatsapp', []);

        $this->assertNotSame($refusal, $allowed->json('message'),
            'a paid-up store was refused by the SAAS-004 guard on the relay door. SAAS-004 '
            . 'restricts selling after the grace period and must not touch a current subscription.');
    }

    /**
     * THE MEDIUM IS DECIDED BY THE MATCHED ROUTE, AND BOTH BRANCHES ARE DRIVEN THROUGH THE ROUTER
     * WITH NO `Accept` HEADER AT ALL.
     * =============================================================================================
     *
     * `isApiDoor()` asked `$request->is('api/*')` until 2026-12-05 and now asks the matched route's
     * middleware groups, falling back to the path only when no route is bound (which is how
     * `drive()` reaches it). The sibling case above proves the fallback; nothing proved the route
     * branch, because every HTTP case in this file sends `Accept: application/json` and so would
     * pass on `expectsJson()` alone. These two drives send NO `Accept`, so the only thing that can
     * choose the medium is the route.
     *
     * WHY THE KEY WAS CHANGED, AND THE PREDICTED DEFECT THAT TURNED OUT TO BE UNREACHABLE.
     * An independent review of the `GAP-1403` (g) change observed that `Store::RESERVED_SLUGS` is
     * `['platform']`, so a merchant may name their store "API", and reasoned that the store's own
     * checkout path `api/process-order` would satisfy `api/*` and hand its shoppers JSON.
     * MEASURED, and it does not happen for a reason neither of us had in view: a single-segment
     * path under the `api` prefix is swallowed by `routes/api.php`'s own `api/{slug}` base-url
     * endpoint before any storefront route is considered. `POST /api/whatsapp` answers HTTP 200
     * with `{"message":"Base url get successfully."}` -- so for such a store the storefront
     * checkout never reaches this guard at all, and the medium is moot. The finding is therefore
     * REFUTED as a live defect and is recorded that way rather than deleted, because the next
     * reader will reason exactly as the reviewer did.
     *
     * The key is still the route, for the half that was not refuted: `Str::is()` always matches
     * with the `u` modifier while Symfony's compiled route regex does not, so a path carrying
     * invalid UTF-8 can match `api/{slug}/place-order` while `is('api/*')` answers false. Asking
     * the route removes that divergence class, and {@see LapsedSubscriptionSellingGuard::isApiDoor}
     * carries the detail.
     *
     * BOTH ASSERTIONS ARE KEYED ON THE GUARD'S OWN SENTENCE. A 403 and a 302 on these paths each
     * have several possible authors, and a 302 from `SetLocate` and a 302 from this guard are the
     * same status and opposite facts.
     */
    #[Test]
    public function test_the_medium_is_decided_by_the_matched_route_with_no_accept_header(): void
    {
        config(['saas.grace_period_days' => 0]);

        $refusal = __('This store is not accepting new orders at the moment.');

        // THE API BRANCH, route-bound, no `Accept` header: JSON at 403.
        $lapsed = $this->storeWhoseOwnerLapsed(30);
        $shopper = \App\Models\Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $this->uniqueFixtureRef(),
            'email' => 'shop' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('shopper-password-1'),
            'store_id' => $lapsed->id,
        ]);
        $token = $shopper->createToken('auth_token')->plainTextToken;

        $api = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->post('/api/' . $lapsed->slug . '/place-order', []);

        $this->assertSame(403, $api->getStatusCode(),
            'an API door with no Accept header must still be refused in JSON at 403. Body: '
            . substr((string) $api->getContent(), 0, 300));
        $this->assertSame($refusal, $api->json('message'),
            'the 403 must be THIS guard. Before 2026-12-05 this caller got a 302 to / with a flash '
            . 'no `api`-group request can read, because that group has no StartSession.');

        // THE BROWSER BRANCH, route-bound, no `Accept` header: a redirect carrying the reason.
        $relay = $this->post('/' . $lapsed->slug . '/whatsapp', ['payment_type' => 'whatsapp']);

        $this->assertTrue($relay->isRedirect(),
            'a storefront relay door answered something other than a redirect, so the shopper gets '
            . 'no page. Status: ' . $relay->getStatusCode());
        $this->assertSame($refusal, session('error'),
            'the storefront redirect carried no refusal, so this 302 is some other middleware\'s '
            . 'and the guard was never reached -- the premise of this leg, not its claim.');
    }

    /**
     * THE GUARD AND THE HANDLER MUST RESOLVE THE SAME STORE FROM THE SAME SEGMENT.
     * =============================================================================================
     *
     * FOUND BY AN INDEPENDENT REVIEW OF THE CHANGE THAT WIRED THE RELAY DOORS, ON THE SAME DAY, AND
     * IT IS A BYPASS OF THE GUARD RATHER THAN A MISSING GUARD — which is why neither the writer
     * census nor the router drive above could see it. Both of those ask *which routes carry the
     * class*. This asks whether the class, once reached, looks at the same store the handler does.
     *
     * THE ASYMMETRY. `LapsedSubscriptionSellingGuard::resolveStore()` trimmed the route segment
     * only to test it for emptiness and then queried the **untrimmed** string, while
     * `PaymentController::whatsapp()` assigns `trim($slug)` and resolves from that. So
     * `POST /%20<slug>/whatsapp` gave the guard a slug that matched no row — and
     * `SubscriptionLifecycle::restrictsNewSellingForStore()` answers **false** for everything that
     * is not a `Store`, by design, because an unreadable case must never refuse a paid-up store —
     * so the guard failed open, and the handler then trimmed, resolved the lapsed store and wrote
     * the order. Measured before the fix: HTTP 200, no guard sentence.
     *
     * WHY THE OTHER FOUR DOORS WERE NEVER EXPOSED, measured rather than assumed: `getStore()` does
     * not trim either, so on `process-order`, `place-order`, `-guest` and `order-save` the guard
     * and the handler use the identical byte string and a padded slug fails in both places.
     * `whatsapp()` is the only order writer in the application that normalises its slug.
     *
     * THE SECOND VARIANT IS CLOSED IN THE HANDLER, NOT IN THE GUARD, AND THAT PLACEMENT IS THE
     * POINT. A whitespace-only segment (`POST /%20/whatsapp`) leaves the guard nothing to resolve —
     * `trim(' ')` is empty, so it returns null and fails open — while `whatsapp()`'s documented
     * body fallback picks `slug` out of REQUEST INPUT and sells. Teaching the guard to read the
     * body would break the one rule it exists to uphold (CLAUDE.md §1: a tenant predicate built
     * from caller-supplied input is not a tenant check, four defects). So the handler refuses a
     * route segment that is present but whitespace, and the fallback keeps working for a segment
     * that is genuinely absent.
     *
     * THE ASSERTIONS ARE KEYED ON THE GUARD'S OWN SENTENCE, not on a status: `whatsapp()`'s own
     * refusals are HTTP 200 `{status: 0}`, so a status assertion here would be satisfied by the
     * wrong thing in both directions.
     */
    #[Test]
    public function test_a_padded_slug_cannot_walk_past_the_guard(): void
    {
        config(['saas.grace_period_days' => 7]);

        $refusal = __('This store is not accepting new orders at the moment.');
        $lapsed = $this->storeWhoseOwnerLapsed(30);

        $padded = $this->postJson('/%20' . $lapsed->slug . '/whatsapp', ['payment_type' => 'whatsapp']);

        $this->assertSame($refusal, $padded->json('message'), sprintf(
            'A LEADING SPACE IN THE SLUG SEGMENT WALKED PAST THE SAAS-004 GUARD. The guard resolved '
            . 'no store from "%s" and fails open for an unreadable store by design, while '
            . '`PaymentController::whatsapp()` trims and resolves it. The guard must resolve the '
            . 'store the handler will use. Got: %s',
            ' ' . $lapsed->slug,
            json_encode($padded->json())
        ));

        $before = \App\Models\Order::withoutGlobalScopes()->where('store_id', $lapsed->id)->count();

        $whitespaceOnly = $this->postJson('/%20/whatsapp', [
            'payment_type' => 'whatsapp',
            'slug' => $lapsed->slug,
        ]);

        /*
         * KEYED ON THE REASON AND ON THE TABLE, NOT ON THE STATUS — and the first draft of this
         * assertion was `assertNotSame(200, ...)`, which FAILED AGAINST THE WORKING FIX. CLAUDE.md
         * §1 says it in one line: `ApiResponser::error()` returns **HTTP 200** with `{status: 0}`
         * unless a code is passed, and the shipped Flutter app force-logs-out on any 401, so this
         * handler's refusals are deliberately 200s. A status assertion here is satisfied by the
         * wrong thing in both directions: it reads a successful order and a refusal identically.
         *
         * The order count is the claim that actually matters — SAAS-004 is about whether a sale
         * happens — and it is read `withoutGlobalScopes()` because `Order` is in no `scoped_models`
         * allowlist and a scoped read would answer against whichever tenant happened to resolve.
         */
        $this->assertSame('Store not found.', $whitespaceOnly->json('data.message'), sprintf(
            'A WHITESPACE-ONLY SLUG SEGMENT PLUS A POSTED `slug` WALKED PAST THE SAAS-004 GUARD. '
            . 'The guard has nothing to resolve from a blank segment and must not read the body to '
            . 'find out — so the refusal belongs in `PaymentController::whatsapp()`, which must '
            . 'treat a present-but-blank route segment as an unknown store rather than falling '
            . 'back to request input. Got: %s',
            json_encode($whitespaceOnly->json())
        ));

        $this->assertSame(
            $before,
            \App\Models\Order::withoutGlobalScopes()->where('store_id', $lapsed->id)->count(),
            'an order was written on a store past its grace period through a blank route segment '
            . 'and a posted slug. The refusal message is not the claim — this is.'
        );
    }

    /**
     * AND THE PAID-UP DIRECTION OF THE SAME FIX, because trimming inside the guard makes it resolve
     * MORE stores and a fix that only tightens still has to be shown not to refuse a current
     * subscription. A padded slug for a paid-up store must not produce the guard's sentence.
     */
    #[Test]
    public function test_a_padded_slug_does_not_refuse_a_paid_up_store(): void
    {
        config(['saas.grace_period_days' => 7]);

        $refusal = __('This store is not accepting new orders at the moment.');
        $paidUp = $this->storeWhoseOwnerIsPaidUp();

        $padded = $this->postJson('/%20' . $paidUp->slug . '/whatsapp', ['payment_type' => 'whatsapp']);

        $this->assertNotSame($refusal, $padded->json('message'),
            'trimming inside the guard made it refuse a PAID-UP store. The fix for the padded-slug '
            . 'bypass may only ever tighten what is refused for a lapsed subscription.');
    }

    #[Test]
    public function test_premise_nothing_writes_the_orders_table_raw(): void
    {
        $offenders = [];

        foreach ($this->applicationFiles() as $relative) {
            $class = basename($relative, '.php');

            foreach ($this->methodsIn($relative) as $method) {
                if (preg_match_all('/table\(\s*[\'"]orders[\'"]\s*\)/', $method['body'], $m, PREG_OFFSET_CAPTURE) < 1) {
                    continue;
                }

                foreach ($m[0] as $hit) {
                    $tail = substr($method['body'], $hit[1], 400);

                    if (preg_match('/->\s*(insert|insertGetId|insertOrIgnore|updateOrInsert)\s*\(/', $tail) === 1) {
                        $offenders[] = $class . '::' . $method['name'];
                    }
                }
            }
        }

        $offenders = array_values(array_unique($offenders));
        sort($offenders);

        $this->assertSame([], $offenders, sprintf(
            "These methods insert into the `orders` table without going through `App\\Models\\Order`:"
            . "\n  %s\n\nThe SAAS-004 order-writer census (and every Eloquent-keyed guard, observer "
            . "and cache flush on orders) is blind to a raw insert. Write through the model.",
            implode("\n  ", $offenders)
        ));
    }

    /**
     * THE COLLISION THAT MADE THE FIRST VERSION OF THIS CENSUS REPORT 39 WRITERS FOR 18.
     *
     * Kept as a case rather than as prose because it is the reason the signal is a pattern and not
     * a substring, and because a future reader "simplifying" `ORDER_CREATION` back to
     * `str_contains($body, 'Order::create(')` would reintroduce twenty `PlanOrder` plan purchases
     * into a population whose buckets decide what gets refused. Gating a plan purchase would stop
     * a lapsed merchant paying to be reinstated.
     *
     * The assertion is a strict inequality in the direction measured, not the two figures: this
     * file's §3 rule is that a duplicated figure is only safe if something checks it, and the
     * honest check here is "the substring form still over-reports", which stays true as the
     * codebase moves.
     */
    #[Test]
    public function test_premise_the_substring_form_of_this_signal_over_reports(): void
    {
        $loose = array_keys($this->methodsNaming(['new Order(', 'Order::create(']));
        $precise = array_keys($this->orderWritingMethods());

        $extra = array_values(array_diff($loose, $precise));

        $this->assertNotSame([], $extra,
            'the substring form of this signal no longer over-reports. Either `PlanOrder::create(` '
            . 'has left the codebase — in which case delete this case and say so — or the precise '
            . 'pattern has been widened to admit the collision it exists to exclude.');

        $planSites = $this->methodsNaming(['PlanOrder::create(']);

        $planPurchases = array_values(array_filter(
            $extra,
            fn (string $site): bool => isset($planSites[$site])
        ));

        $this->assertNotSame([], $planPurchases,
            'the extra sites the substring form reports are no longer plan purchases, so the reason '
            . 'recorded in ORDER_CONSTRUCTION/ORDER_CREATION no longer describes what is happening. '
            . 'Re-measure before trusting either list.');
    }

    /**
     * THE VENDORED POPULATION IS DECLARED TOO, because `applicationFiles()` cannot see it and
     * `packages/workdo/` must not be edited. A new vendored order writer arriving with a module
     * upgrade is a selling door nobody chose, and this is the only place that would say so.
     */
    #[Test]
    public function test_every_vendored_order_writer_is_declared(): void
    {
        $found = [];
        $root = base_path('packages/workdo');

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if (! $entry->isFile() || $entry->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($entry->getPathname());

            if (preg_match(self::ORDER_CONSTRUCTION, $source) === 1
                || preg_match(self::ORDER_CREATION, $source) === 1) {
                $found[] = 'packages/workdo' . substr($entry->getPathname(), strlen($root));
            }
        }

        $found = array_values(array_unique($found));
        sort($found);

        $declared = array_keys(self::VENDORED_WRITERS);
        sort($declared);

        $this->assertSame($declared, $found, sprintf(
            "The vendored files naming the order-creation vocabulary have changed.\n  declared: %s"
            . "\n  found:    %s\n\nA module upgrade can add an order writer. Classify it in "
            . "VENDORED_WRITERS — and if it writes an order on a request path, it belongs in the "
            . "owner question, not in a guard added here: `packages/workdo/` is not ours to edit.",
            implode(', ', $declared),
            implode(', ', $found)
        ));
    }

    /**
     * THE DECIDED MERCHANT-SIDE SELLING POLICY IS ENFORCED, IN BOTH DIRECTIONS.
     * =============================================================================================
     *
     * This case replaces `test_the_unresolved_selling_policy_question_is_stated()`, whose whole job
     * was to keep the question from being answered quietly. It has now been answered LOUDLY — in
     * the declaration above, in `LapsedSubscriptionMerchantSellingGuard`'s docblock and in §3 of
     * the owner document — so this case asserts the answer instead of the question:
     *
     *  1. the guard class EXISTS (the mechanism is present, not reverted);
     *  2. each of the three new-sale doors CARRIES it (wired 2026-12-07);
     *  3. none of them carries the shopper-facing `LapsedSubscriptionSellingGuard` either (that
     *     guard is the separate, `J27`-approved storefront control and belongs on storefront doors);
     *  4. the owner's activation flag ships FALSE, so the wired guard is INERT in production; and
     *  5. the owner document records the decision in prose, because a decision recorded only in a
     *     test is one nobody can read.
     *
     * OWNER DECISION 2026-12-07 -- INTEGRATE INERT, then (per the same-day completion directive)
     * WIRE for dev/test WITHOUT production activation. The §3a engineering ruling to wire this guard
     * to the three new-sale doors is now adopted, but enforcement is gated behind
     * `saas.merchant_selling_gate_active` (config/saas.php), which DEFAULTS TO FALSE -- so the doors
     * carry the guard yet production is unchanged until the owner sets `SAAS_MERCHANT_SELLING_GATE`.
     * "Activation remains an owner decision" (§3b) is preserved AS that flag.
     * `MerchantSideSellingRestrictionTest` proves the refusal is correct with the flag on, and that
     * the gate is inert with the flag off.
     */
    #[Test]
    public function test_the_merchant_side_selling_gate_is_wired_and_inert_by_default(): void
    {
        $statement = base_path(self::OWNER_QUESTION_DOCUMENT);

        $this->assertFileExists($statement,
            'the SAAS-004 selling-policy decision has no owner-facing statement. The hold must '
            . 'be readable as prose, not only as a test constant.');

        $text = (string) file_get_contents($statement);
        $all = $this->middlewareByUri();

        // The mechanism is PRESENT: the guard class ships even while it is not wired.
        $this->assertTrue(
            class_exists(\App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class),
            'the merchant-side selling guard class is gone; the owner decision was to HOLD it inert, '
            . 'not to remove it. Removing the mechanism would make a later owner approval a rebuild.'
        );

        // The owner document records the HOLD decision.
        $this->assertMatchesRegularExpression(
            '/INTEGRATE INERT|HOLD GATE|held inert|inert by default|activation remains an owner decision/i',
            $text,
            self::OWNER_QUESTION_DOCUMENT . ' no longer records the owner 2026-12-07 decision that '
            . 'the merchant-side gate stays inert by default pending the owner activating it.'
        );

        foreach (self::MERCHANT_SIDE_WRITERS as $writer => $reason) {
            $this->assertMatchesRegularExpression(
                '/a NEW SALE: LapsedSubscriptionMerchantSellingGuard WIRED|COMPLETES AN OBLIGATION|records a sale already concluded/',
                $reason,
                $writer . ' no longer states its SAAS-004 disposition. Every merchant-side order '
                . 'writer is either a new sale (guard wired, flag-gated inert by default) or the '
                . 'completion of an obligation (open); record which, here and in '
                . self::OWNER_QUESTION_DOCUMENT . '.'
            );

            $this->assertStringContainsString($writer, $text,
                $writer . ' is a merchant-side order writer and is not named in '
                . self::OWNER_QUESTION_DOCUMENT . '. The decision must name every door it concerns.');
        }

        /* THE THREE NEW-SALE DOORS NOW CARRY THE GUARD (WIRED 2026-12-07). */
        $wired = [
            'POST order',
            'POST api/admin/createOrderViaApi',
            'POST pos',
            'POST pos/data/store',
        ];

        foreach ($wired as $uri) {
            $this->assertArrayHasKey($uri, $all, "premise: the route {$uri} exists");

            $this->assertContains(
                \App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class,
                $all[$uri],
                $uri . ' is a merchant-side NEW-SALE door and must carry the merchant-side selling '
                . 'guard (SAAS-004, wired 2026-12-07). Enforcement remains the owner\'s to activate '
                . 'via the flag; see ' . self::OWNER_QUESTION_DOCUMENT . '.'
            );

            $this->assertNotContains(
                LapsedSubscriptionSellingGuard::class,
                $all[$uri],
                $uri . ' must NOT carry the SHOPPER-facing guard: it is the storefront control (J27).'
            );
        }

        /* AND IT IS INERT BY DEFAULT: the owner's activation flag ships FALSE, so a wired guard
           refuses nothing in production until the owner flips SAAS_MERCHANT_SELLING_GATE. */
        $this->assertFalse(
            (bool) config('saas.merchant_selling_gate_active'),
            'the SAAS-004 merchant-side gate is active by default. Activation is the owner\'s '
            . 'decision (§3b), preserved as the flag saas.merchant_selling_gate_active, whose '
            . 'shipped default must be FALSE so production is inert until the owner sets '
            . 'SAAS_MERCHANT_SELLING_GATE.'
        );

        /* THE EXCHANGE/REPLACEMENT PATH CARRIES NEITHER GUARD, in every state of this decision. */
        foreach ($all as $uri => $middleware) {
            if (! str_contains((string) $uri, 'replace') && ! str_contains((string) $uri, 'exchange')) {
                continue;
            }

            $this->assertNotContains(
                \App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard::class,
                $middleware,
                $uri . ' reaches the exchange/replacement path, which completes an obligation and '
                . 'is not a new sale.'
            );
        }
    }

    #[Test]
    public function test_every_new_order_door_carries_the_guard(): void
    {
        $doors = array_values(self::GATED_ENTRY_DOORS);

        $all = $this->middlewareByUri();

        foreach ($doors as $door) {
            $this->assertArrayHasKey($door, $all, "premise: the route {$door} exists");
            $this->assertContains(
                LapsedSubscriptionSellingGuard::class,
                $all[$door],
                $door . ' opens a new order and must carry the SAAS-004 guard'
            );
        }
    }

    /**
     * AND THE PRESERVED SURFACES CARRY IT ON NONE OF THEM. SAAS-004 names existing orders, tracking
     * and support as things to PRESERVE, so this is the half that must be asserted positively —
     * a guard that crept onto the tracking route would break the requirement it was added for.
     */
    #[Test]
    public function test_no_preserved_surface_carries_the_guard(): void
    {
        $preserved = [
            'GET {storeSlug?}/track-order',
            'POST {storeSlug?}/order-track',
            'GET {storeSlug?}/support-ticket',
            'GET {storeSlug?}/add-ticket',
            'POST {storeSlug?}/store-ticket',
            'GET {storeSlug?}/cart',
        ];

        $all = $this->middlewareByUri();

        foreach ($preserved as $uri) {
            $this->assertArrayHasKey($uri, $all, "premise: the route {$uri} exists");
            $this->assertNotContains(
                LapsedSubscriptionSellingGuard::class,
                $all[$uri],
                $uri . ' is a surface SAAS-004 preserves and must NOT be gated'
            );
        }
    }

    /**
     * THE PANEL IS NOT GATED EITHER. SAAS-004 restricts new SELLING, not the merchant's access to
     * their own data — and `SetLocate`'s commented-out `return redirect()` is the shape that would
     * have done the opposite.
     */
    #[Test]
    public function test_the_merchant_panel_is_not_gated(): void
    {
        $all = $this->middlewareByUri();

        $panel = array_filter(
            $all,
            fn (string $uri) => str_starts_with($uri, 'GET dashboard')
                || str_starts_with($uri, 'GET order')
                || str_starts_with($uri, 'GET support_ticket'),
            ARRAY_FILTER_USE_KEY
        );

        $this->assertNotEmpty($panel, 'premise: panel routes were found');

        foreach ($panel as $uri => $middleware) {
            $this->assertNotContains(
                LapsedSubscriptionSellingGuard::class,
                $middleware,
                $uri . ' is the merchant reaching their own data and must not be gated'
            );
        }
    }
}
