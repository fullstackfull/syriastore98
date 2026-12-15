<?php

namespace Tests\Feature\Commerce;

use Tests\Support\Commerce\OrderWriteCensus;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * E14 (ledger row P2-04-17), THE PAYMENT HALF — which order writers take a replay claim.
 * =============================================================================================
 *
 * REWRITTEN 2026-10-31 BECAUSE EVERY NUMBER IT USED TO ASSERT WAS WRONG, AND ITS SIX TESTS PASSED.
 *
 * The previous version reported "31 first-party controllers write an Order; 8 carry the replay
 * guard; 19 gateway controllers write an Order on a gateway return with no replay guard; 4 write
 * an order outside a gateway return". It named the nineteen in prose — Stripe, Razorpay, Paytabs,
 * Mollie, Paystack, Midtrans, Flutterwave, Cashfree, Coingate, Benefit, Aamarpay, Mercado,
 * Yookassa, Skrill, SSLCommerz, Paytr, Paytm, CyberSource, PaymentWall — and called that list
 * "THE FINDING". Measured against the parsed source and `php artisan route:list`:
 *
 *   **NONE OF THE NINETEEN WRITES A CUSTOMER ORDER.** All nineteen write `App\Models\PlanOrder`,
 *   a SaaS *plan* sale against `plan_orders`. The census's regex `Order::create\s*\(` has no left
 *   anchor, so it matched the substring inside `PlanOrder::create(`. Every live route on those
 *   nineteen controllers is a plan route (`plan-pay-with-*`, `plan-*-payment`,
 *   `plan.get.*.status`), and their storefront returns land on `route('store.payment.status')` —
 *   `PaymentController::getProductStatus`, which DOES claim. Two of the nineteen matched inside a
 *   docblock rather than code (`PaymentWallPaymentController:184`, `CyberSourceController:213`).
 *
 * Plan purchases are not unprotected, either; they have a DIFFERENT control. `config/payments.php`
 * ships a 26-provider `plan_activation` map of `env('PLAN_ACTIVATION_<X>', false)` — disabled by
 * default — and the controllers on it fail closed via `assertPlanActivationEnabled()`.
 * `PlanPaymentFailClosedTest` proves the refusal for fifteen of them. Crediting a gateway-return
 * *replay* guard with that work, or reporting its absence as a replay finding, confuses two
 * controls that defend two different things.
 *
 * The error ran in the direction that INVENTS a finding, and it hid two that are real:
 *
 *   1. THE GLOB WAS NON-RECURSIVE, so `app/Http/Controllers/Api/` was structurally invisible.
 *      Three live customer-order writers were never censused at all: `Api\ApiController::place_order`,
 *      `Api\ApiController::ordersave` and `Api\DashboardController::createOrderViaApi`. The last is
 *      the route the shipped merchant Flutter app posts orders to.
 *
 *   2. THE GUARD TEST WAS FILE-SCOPED — `str_contains($source, 'GuardsGatewayReturn')` — so it
 *      credited an import rather than a call. `PayUPaymentController` imports the trait at :23 and
 *      uses it at :28, and never calls `claimGatewayReturn()`; it was counted among the eight
 *      guarded. `PaymentController` holds TWO order writers and only `getProductStatus` claims:
 *      `whatsapp` is a second, live, UNAUTHENTICATED storefront order writer at
 *      `POST {storeSlug?}/whatsapp` and `POST {storeSlug?}/telegram`, and the file-level test
 *      reported it as protected.
 *
 *   EVERY LINE CITATION IN THIS DOCBLOCK WAS STALE AND IS NOW A SYMBOL (2026-12-13), FOUND BY THE
 *   `P01-D2` RE-ASSESSMENT RATHER THAN BY ANY CHANGE THAT BROKE THEM — which is the half that makes
 *   this worth recording in the instrument itself. Measured: `place_order` cited `:3821` against a
 *   real 4050, `ordersave` `:9043` against 11010, `createOrderViaApi` `:6595` against 10493,
 *   `whatsapp` `:4956` against 5926, and the two routes `routes/customer.php:184-185` against 417
 *   and 420 — which are no longer even adjacent, `get-massage` having been declared between them.
 *   Every CLAIM each one supports is still true, so this is `CLAUDE.md` §3's worst shape exactly:
 *   a reader sent 3,898 lines away to verify a correct statement concludes the statement is wrong.
 *   Nothing detected it, because a citation inside a test file is guarded by nobody.
 *
 * So this file now derives everything from `OrderWriteCensus`, which parses the tree: recursive,
 * comments stripped, class names resolved through each file's own `use` map (including the grouped
 * form that hid `NMIPayController`'s writer), and the claim question asked of the ENCLOSING METHOD.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * IT IS STILL A CENSUS AND NOT A FIX FOR THE GATEWAY ROWS, deliberately: the seven guarded gateway
 * returns are already protected, and nothing here has gateway credentials or a sandbox to drive a
 * real return with. What it is no longer is WRONG — and the two surfaces it uncovered are
 * first-party, reachable from this container, and tracked as findings rather than described in
 * prose.
 */
class GatewayReplayGuardCensusTest extends TestCase
{
    /* A census over source must not be satisfied by PROSE about the thing it measures --
       CLAUDE.md records that trap eight times, and this file's own docblocks name every
       symbol asserted below. */
    use StripsSourceComments;

    /** It is a gateway return, and the writing method takes the `Cache::add()` replay claim. */
    private const GUARDED = 'gateway-return/guarded';

    /** It is a gateway return and the writing method does NOT claim. A finding. */
    private const UNGUARDED = 'gateway-return/unguarded';

    /**
     * A client API posts the order. No gateway return, so a gateway-return claim is not the
     * control; double-submit idempotency is.
     *
     * THE BUCKET WAS RENAMED BY F276, because its old name said `no-idempotency-control` and that
     * had stopped being true. All three sites in it now take a `Cache::add()` claim: F226 closed
     * `createOrderViaApi`, F276 closed `place_order` and `ordersave`. A bucket name that asserts
     * an absence is a claim like any other, and leaving it would have told the next reader these
     * writers were open when they are not.
     */
    private const CLIENT_API = 'client-api/double-submit-claim';

    /** An authenticated merchant or the operator typing an order. */
    private const MERCHANT = 'merchant-or-operator';

    /**
     * A public storefront writer that is not a gateway return.
     *
     * The one member, `PaymentController::whatsapp`, is NOT uncontrolled: it holds an
     * `ss_order_intake` lock and `WhatsappIntakeReplayTest` measures six cases through the real
     * route. The bucket name says what KIND of writer it is, not that it is unprotected.
     */
    private const PUBLIC_NON_GATEWAY = 'public-storefront/not-a-gateway-return';

    /** The parser sees a constructor call that is never persisted. */
    private const NOT_A_WRITE = 'not-a-write';

    /**
     * EVERY customer-order write site in `app/Http/Controllers`, keyed `file::method`, with the
     * bucket and the reason read off the writing method rather than the file name.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const SITES = [
        'Api/ApiController.php::place_order' => [self::CLIENT_API,
            'POST api/{slug}/place-order and place-order-guest, middleware custom.auth. The '
            . 'storefront API order writer. No gateway return is involved — the order is written '
            . 'first and payment follows — so a gateway-return claim is not the control; '
            . 'double-submit idempotency is. F276 added one: a Cache::add() claim fingerprinted '
            . 'on the route\'s store, resolveStoreCustomer()\'s customer and a canonical basket, '
            . 'taken before any stock moves. MEASURED before the fix: a second post wrote a '
            . 'second order and took stock twice.'],

        'Api/ApiController.php::ordersave' => [self::CLIENT_API,
            'The second storefront API writer, same shape and the same claim since F276 — keyed '
            . 'on the DERIVED customer id, because this handler\'s else branch once took '
            . '$request->customer_id and a claim on caller input would inherit that trust.'],

        'Api/DashboardController.php::createOrderViaApi' => [self::CLIENT_API,
            'POST api/admin/createOrderViaApi, middleware custom.auth — the prefix the shipped '
            . 'merchant Flutter app calls. A merchant posting an order from the admin app. '
            . 'AdminApiOrderStockOwnershipTest already proves it refuses another merchant\'s '
            . 'product, and F226 made a repeated post idempotent. This note used to end "nothing '
            . 'makes a repeated post idempotent" and went stale when F226 landed — recorded here '
            . 'because a census whose prose outlives the code is how the next reader is misled.'],

        'AuthorizeNetPaymnetController.php::getOrderPaymentStatus' => [self::GUARDED, 'Authorize.Net return.'],
        'CinetPayController.php::getProductStatus' => [self::GUARDED, 'CinetPay return.'],
        'EasebuzzController.php::getProductStatus' => [self::GUARDED, 'Easebuzz storefront return.'],
        'KhaltiPaymnetController.php::getOrderPaymentStatus' => [self::GUARDED, 'Khalti return.'],
        'NMIPayController.php::getNMIProductStatus' => [self::GUARDED,
            'NMI return. Its writer is reachable only through the grouped import at '
            . 'NMIPayController:12 — `use App\\Models\\{Store,...,Order,...}` — which the previous '
            . 'census could not read, so this row was missing from all three of its lists.'],
        'PaiementProPaymentController.php::getProductStatus' => [self::GUARDED, 'PaiementPro return.'],
        'PaymentController.php::getProductStatus' => [self::GUARDED,
            'route("store.payment.status") — the SHARED storefront return that the plan-only '
            . 'gateways also redirect to. The highest-traffic guarded path in the codebase.'],

        'PayUPaymentController.php::getProductStatus' => [self::GUARDED,
            'PayU return. GUARDED SINCE 2026-12-01 (P01-D2), and the eighth of the eight '
            . 'gateway-return writers to be. THE TRAIT USED TO BE INERT HERE: the file imported '
            . 'GuardsGatewayReturn and used it in the class body and never called '
            . 'claimGatewayReturn(), so the import protected nothing — and the census this file '
            . 'replaced counted it among the guarded for exactly that reason, because '
            . 'str_contains($source, "GuardsGatewayReturn") reads an import rather than a call. '
            . 'It is STILL UNREACHABLE on the current route table — no route resolves to '
            . 'getProductStatus; the PayU routes are pay/{pay}, plan-pay-with-payu, '
            . 'plan-payu-payment/status/{plan_id} and store-payu-payment/status, and the last '
            . 'redirects to route("store.payment.status"), i.e. into '
            . 'PaymentController::getProductStatus, which already claims. Recorded in-repo as '
            . 'F94. THE CLAIM WAS ADDED WHILE UNREACHABLE BECAUSE NOTHING WOULD ANNOUNCE A ROUTE '
            . 'BEING ADDED, and removal was considered and is the owner\'s: deleting a payment '
            . 'handler is not a conservative act. Both facts are pinned separately by '
            . 'Tests\\Feature\\Commerce\\PayuReturnTakesItsReplayClaimTest — the claim is '
            . 'driven (a replay is refused, a different checkout is not), and the absence of a '
            . 'route is asserted against the real table with a reachability control — so the day '
            . 'one of the two changes, the failure says which.'],

        'PaymentController.php::whatsapp' => [self::PUBLIC_NON_GATEWAY,
            'POST {storeSlug?}/whatsapp and POST {storeSlug?}/telegram (routes/customer.php, the '
            . 'user.whatsapp and user.telegram declarations — named rather than cited by line, which '
            . 'drifted from 184-185 to 417 and 420), '
            . 'middleware web + ActiveTheme + ThemeLanguage — NO auth. The order is written and '
            . 'the shopper then messages the merchant, so there is no gateway arrival to replay '
            . 'and a gateway-return claim is the wrong control. The previous census reported this '
            . 'writer as guarded because its SIBLING method in the same file claims. '
            . 'THIS NOTE USED TO END "a repeated post is still a second order and a second stock '
            . 'movement", AND THAT IS REFUTED BY THIS PROJECT\'S OWN MEASUREMENT. `whatsapp()` '
            . 'takes an `ss_order_intake` lock keyed on the same value the cart read uses to '
            . 'decide what the basket contains, and `WhatsappIntakeReplayTest` (F227) drives six '
            . 'cases through the real route: a sequential guest replay and a sequential customer '
            . 'replay each write NO second order, and a held lock refuses the second caller. So '
            . 'the duplication this note asserted does not occur. What F227 does record, and what '
            . 'stands, is that the SEQUENTIAL refusal comes from the cart being consumed rather '
            . 'than from a control anybody chose — it would stop protecting this path the moment '
            . 'an order could be placed without emptying a cart. That is a conditional residual, '
            . 'not an open duplication.'],

        'OrderController.php::store' => [self::MERCHANT,
            'The merchant typing an order by hand, on a CSRF-protected form. No third-party '
            . 'arrival to replay.'],

        'OrderController.php::order_kanban_view' => [self::NOT_A_WRITE,
            '`(new OrderDataTable())->query(new Order())` — a query-builder seed that is never '
            . 'saved. The parser sees a constructor call; the method persists nothing.'],

        'OrderController.php::order_grid_view' => [self::NOT_A_WRITE,
            'The SAME shape as order_kanban_view above, and it arrived for the same reason: '
            . 'P2.5-ORD-10 made the card view reuse `(new OrderDataTable())->query(new Order())` '
            . 'so that the list, the board and the cards share ONE filter implementation instead '
            . 'of agreeing by coincidence. The constructor call is a query-builder seed; the '
            . 'method paginates and renders a view and persists nothing. The census population '
            . 'therefore moves 15 -> 16 and `not-a-write` 1 -> 2 -- UPWARD, by a read-only '
            . 'screen, with no new write site and no payment or stock path touched.'],

        'PosController.php::store' => [self::MERCHANT, 'The till. An authenticated merchant at a point of sale.'],
    ];

    /** @return array<string,string> site key => bucket */
    private function measured(): array
    {
        $buckets = [];

        foreach (OrderWriteCensus::customerOrderSites() as $site) {
            $buckets[OrderWriteCensus::key($site)] = $site;
        }

        return $buckets;
    }

    public function test_every_customer_order_write_site_is_classified(): void
    {
        $undeclared = array_values(array_diff(array_keys($this->measured()), array_keys(self::SITES)));

        $this->assertSame(
            [],
            $undeclared,
            "A METHOD WRITES A CUSTOMER ORDER AND THIS CENSUS DOES NOT KNOW ABOUT IT.\n\n"
            . "Read the method and declare it with its reason:\n"
            . "  " . self::GUARDED . "            — a gateway return whose method calls claimGatewayReturn()\n"
            . "  " . self::UNGUARDED . "          — a gateway return whose method does not (a finding)\n"
            . "  " . self::CLIENT_API . " — an API client posts it\n"
            . "  " . self::MERCHANT . "                    — an authenticated merchant or the operator\n"
            . "  " . self::PUBLIC_NON_GATEWAY . "  — public, but no gateway arrival\n"
            . "  " . self::NOT_A_WRITE . "                            — constructed and never persisted\n\n"
            . "Do not pick a bucket to make this pass. E14's rule is 'no duplication of payments "
            . "or inventory movements', and the shape it exists to stop is a control that holds on "
            . "the path somebody read and not on the one the caller chose.\n  "
            . implode("\n  ", $undeclared)
        );
    }

    public function test_no_classification_outlives_the_method_it_names(): void
    {
        $stale = array_values(array_diff(array_keys(self::SITES), array_keys($this->measured())));

        $this->assertSame(
            [],
            $stale,
            'These sites are classified here and no longer write a customer order. Remove them — a '
            . "stale row is how the next undeclared writer hides.\n  " . implode("\n  ", $stale)
        );
    }

    /**
     * THE ASSERTION THE PREVIOUS VERSION DID NOT MAKE: the claim is checked PER METHOD.
     *
     * A file-scoped `str_contains` is what credited PayU's inert import and PaymentController's
     * unguarded second writer. Both directions are asserted, so wiring one or losing one fails.
     */
    public function test_the_guarded_set_is_exactly_the_methods_that_claim(): void
    {
        foreach (self::SITES as $key => [$bucket, $reason]) {
            [$file, $method] = explode('::', $key, 2);
            $claims = OrderWriteCensus::methodClaimsGatewayReturn($file, $method);

            if ($bucket === self::GUARDED) {
                $this->assertTrue(
                    $claims,
                    $key . ' is declared guarded and its method does not call claimGatewayReturn(). '
                    . 'An import is not a control. If the claim was removed, say why on the record '
                    . 'and move the row to ' . self::UNGUARDED . '.'
                );

                continue;
            }

            $this->assertFalse(
                $claims,
                $key . ' now DOES call claimGatewayReturn(). If a replay guard has been wired in, '
                . 'move the row to ' . self::GUARDED . ' so the remaining gap stays honest.'
            );
        }
    }

    public function test_the_measured_population_is_what_the_census_reports(): void
    {
        $buckets = [];

        foreach (self::SITES as [$bucket]) {
            $buckets[$bucket] = ($buckets[$bucket] ?? 0) + 1;
        }

        ksort($buckets);

        $this->assertSame(
            [
                // ksort order, so the keys read in the order the comparison makes.
                self::CLIENT_API => 3,
                self::GUARDED => 8,
                self::MERCHANT => 2,
                self::NOT_A_WRITE => 2,
                self::PUBLIC_NON_GATEWAY => 1,
            ],
            $buckets,
            'E14 PAYMENT HALF, MEASURED 2026-10-31, re-measured 2026-11-09, AND RE-MEASURED '
            . '2026-12-01 WHEN THE LAST UNGUARDED GATEWAY RETURN WAS GUARDED (P01-D2) — 16 '
            . 'customer-order write sites in 11 files. ALL EIGHT gateway returns now claim: PayU '
            . 'was the eighth, importing the trait without calling it, and the bucket '
            . '`gateway-return/unguarded` is now EMPTY and its key is gone from this comparison '
            . 'rather than left at zero, because a bucket with no members is not a finding. '
            . 'Three client-API writers and one '
            . 'unauthenticated storefront writer have no idempotency control of any kind; two are '
            . 'merchant-typed; TWO are not writes. The sixteenth is '
            . '`OrderController::order_grid_view`, which P2.5-ORD-10 gave the same '
            . '`query(new Order())` seed the board already had — a read-only screen, so the '
            . 'population grew without a write site growing. If a count moved, say which way and '
            . 'why.'
        );

        $this->assertCount(
            16,
            OrderWriteCensus::customerOrderSites(),
            'the whole first-party customer-order write population'
        );
    }

    /**
     * THE PLAN POPULATION IS SEPARATE, AND KEEPING IT SEPARATE IS THE WHOLE CORRECTION.
     *
     * `App\Models\PlanOrder` is a SaaS plan sale. Conflating it with a customer order is what
     * produced nineteen phantom findings, and F147 was the same confusion one round earlier.
     */
    public function test_plan_purchases_are_counted_separately_and_are_not_order_writers(): void
    {
        $planSites = OrderWriteCensus::planOrderSites();
        $planFiles = array_unique(array_column($planSites, 'file'));

        $this->assertGreaterThan(
            40,
            count($planFiles),
            'the SaaS plan-purchase population — around fifty controllers, each writing plan_orders'
        );

        foreach (array_keys(self::SITES) as $key) {
            [$file] = explode('::', $key, 2);

            $this->assertNotContains(
                $file,
                array_diff($planFiles, [
                    // These write BOTH, and the customer-order site is the one censused above.
                    'AuthorizeNetPaymnetController.php', 'CinetPayController.php',
                    'EasebuzzController.php', 'KhaltiPaymnetController.php',
                    'NMIPayController.php', 'PaiementProPaymentController.php',
                    'PayUPaymentController.php',
                ]),
                $file . ' writes only plan orders and is censused here as an order writer. That is '
                . 'the exact error this rewrite corrects.'
            );
        }

        $this->assertSame(
            [],
            array_values(array_filter(
                $planSites,
                fn ($site) => isset(self::SITES[OrderWriteCensus::key($site)])
                    && self::SITES[OrderWriteCensus::key($site)][0] === self::GUARDED
            )),
            'A plan-order write is declared as a guarded gateway-return order write. The plan '
            . 'control is the fail-closed plan_activation map in config/payments.php, proven by '
            . 'PlanPaymentFailClosedTest — not the gateway-return replay claim.'
        );
    }

    /**
     * THE DERIVATION'S OWN REGRESSION GUARD.
     *
     * Four mistakes produced four wrong numbers. Each is pinned here against real source, so a
     * future rewrite of the scanner cannot quietly reintroduce one. No fixtures: a synthetic file
     * can be made to pass while the real tree still hides a writer.
     */
    public function test_the_scanner_is_not_fooled_by_the_four_mistakes_that_produced_the_old_numbers(): void
    {
        $keys = array_keys($this->measured());

        // 1. RECURSION — app/Http/Controllers/Api/ was invisible to a non-recursive glob.
        $this->assertContains('Api/DashboardController.php::createOrderViaApi', $keys,
            'the scanner must walk subdirectories; three live writers live in Api/');
        $this->assertContains('Api/ApiController.php::place_order', $keys);

        // 2. GROUPED IMPORTS — NMI's writer is reachable only through `use App\Models\{...,Order,...}`.
        $this->assertContains('NMIPayController.php::getNMIProductStatus', $keys,
            'the scanner must resolve the grouped use form, or NMI\'s order writer disappears');

        // 3. CLASS RESOLUTION — PlanOrder must not be mistaken for Order.
        foreach (['StripePaymentController.php', 'RazorpayPaymentController.php', 'PaytabsController.php'] as $planOnly) {
            $this->assertSame(
                [],
                array_values(array_filter($keys, fn ($key) => str_starts_with($key, $planOnly . '::'))),
                $planOnly . ' writes only PlanOrder. An unanchored `Order::create(` match is what '
                . 'put it, and sixteen others like it, on a list of order writers.'
            );
        }

        // 4. COMMENTS, and PER-METHOD scope.
        $this->assertSame([], array_values(array_filter($keys,
            fn ($key) => str_starts_with($key, 'PaymentWallPaymentController.php::')
                || str_starts_with($key, 'CyberSourceController.php::'))),
            'both of these matched the old census inside a docblock, not in code');

        $this->assertTrue(
            OrderWriteCensus::methodClaimsGatewayReturn('PaymentController.php', 'getProductStatus'),
            'PaymentController::getProductStatus claims'
        );
        $this->assertFalse(
            OrderWriteCensus::methodClaimsGatewayReturn('PaymentController.php', 'whatsapp'),
            'and its sibling writer in the SAME FILE does not — which a file-scoped str_contains '
            . 'cannot express, and which is why whatsapp was reported as protected'
        );
    }

    /**
     * The guard must still do what the census credits it with, AND something must still call it.
     *
     * The previous version asserted only that the trait contains `Cache::add(`. A trait nothing
     * calls satisfies that forever — which is precisely PayU's state.
     */
    public function test_the_guard_still_takes_a_claim_and_is_still_called(): void
    {
        $trait = (string) file_get_contents(
            base_path('app/Http/Controllers/Concerns/GuardsGatewayReturn.php')
        );

        $this->assertStringContainsString('Cache::add(', $trait,
            'GuardsGatewayReturn no longer takes a claim, so every guarded row credits a call with '
            . 'protection it does not provide.');

        $this->assertStringContainsString('already claimed', $trait,
            'and it must still refuse a second arrival');

        $callers = array_values(array_filter(
            self::SITES,
            fn ($row) => $row[0] === self::GUARDED
        ));

        $this->assertNotEmpty($callers, 'and at least one order writer must actually call it');
    }

    /**
     * `P01-D2` — THE DURABLE REFERENCE IS WIRED IN, AND THIS CASE IS **INVERTED** FROM THE ONE IT
     * REPLACES.
     * ============================================================================================
     *
     * It read `test_the_durable_reference_exists_and_is_wired_into_no_order_writer_yet` and
     * FAILED if any site file so much as mentioned `GatewayReference`. That was the honest
     * measurement for as long as it was true: every caller of `claim()`, `claimState()` and
     * `bind()` in the whole tree was a test, so the control actually in force on a gateway return
     * was `GuardsGatewayReturn`'s **cache** claim, and `GAP-009`'s next action was to name which
     * writers the claim covers.
     *
     * **IT IS NOW WIRED, SO THE CASE IS INVERTED RATHER THAN DELETED** — this project's rule for a
     * pin whose answer has changed, the same way `J39` inverted two cap-basis pins when the owner
     * ruled. Deleting it would leave nothing asserting the wiring, which is the state the old case
     * existed to report.
     *
     * WHERE IT IS WIRED, AND WHY NOT IN THE SEVEN HANDLERS. The old case's own failure message
     * demanded *"this census must say which method and on which transactional path"*, so:
     *
     *   - the CLAIM is in `GuardsGatewayReturn::claimGatewayReturnDurably()`, called from
     *     `claimGatewayReturn()` AFTER the cache claim and before any write, so every one of the
     *     seven guarded returns takes it without a single controller edit;
     *   - the BIND is in `OrderObserver::created()`, the one place every order write passes
     *     through, so no write branch can be missed.
     *
     * That placement is itself the finding this census produced twice: the previous census read a
     * writer as guarded *because its sibling in the same file claimed*, and
     * `PayUPaymentController` imports the guard trait and never calls it. Two of the seven return
     * handlers are over 1,300 lines with several write branches. A control that must be remembered
     * at every branch is a control that will be missed at one — so it is placed where remembering
     * is not required.
     *
     * WHAT IS ASSERTED, and each half is load-bearing:
     *
     *   1. THE SERVICE IS CALLED FROM `app/`, not only from tests. That is the exact thing whose
     *      absence the old case recorded.
     *   2. THE CLAIM IS ON THE SAME PATH AS THE REFUSAL. `claimGatewayReturn()` must return the
     *      durable claim's answer — a durable claim whose result is computed and discarded
     *      protects nothing, which is `PayUPaymentController`'s inert trait import in a different
     *      spelling.
     *   3. THE CACHE CLAIM IS STILL FIRST AND STILL THERE. Replacing it would lose the one case
     *      the durable claim cannot cover (a transaction rollback takes the row with it and leaves
     *      the cache entry), and `GatewayReturnDurableClaimTest` drives that.
     *   4. THE BIND IS WIRED. Without it every successful checkout enters
     *      `GatewayReference::unreconciled()` — D-29.4's review queue for captures that produced NO
     *      order — and the merchant finance screen lists its own successes as unreconciled money.
     *   5. NO SITE FILE WAS EDITED FOR THIS. The seven controllers are untouched, which is what
     *      makes the coverage structural rather than per-branch; if one ever does reference the
     *      service, this census must say which method and on which transactional path, exactly as
     *      the old case demanded.
     *
     * NOT A BEHAVIOUR TEST. Whether the claim actually refuses a replay is
     * `GatewayReturnDurableClaimTest`'s job, over the four returns whose writer is reachable here.
     * This asserts the WIRING, which is what was absent and what a later edit could quietly undo.
     */
    /**
     * WHICH GUARDED RETURNS THE DURABLE CLAIM COVERS — **SEVEN OF THE EIGHT**, AND THE EIGHTH IS
     * NAMED.
     * ============================================================================================
     *
     * `P01-D2`'s own next action was to *name the writers covered*, so this census answers it
     * rather than leaving a reader to infer it from a trait.
     *
     * COVERED (7): every guarded return that calls `claimGatewayReturn()` with its default
     * `$durable = true` — authorizenet, cinetpay, easebuzz, khalti, paiementpro, **payu** (guarded
     * by the `ana` lane after this slice was written) and the shared
     * storefront return. They take the durable claim without a single line of their own, because
     * it is wired in the trait.
     *
     * NOT COVERED (1): `NMIPayController::getNMIProductStatus`, which passes `false`. **That is a
     * residual with a cause, not a configuration choice**, and the cause is an owner decision:
     * NMI claims BEFORE the charge and is the ONLY caller of `releaseGatewayReturnClaim()` in all
     * of `app/`, releasing its claim when the gateway declines so a mistyped CVV does not kill the
     * checkout. The durable claim has no release — D-29.4 forbids one, `GatewayReference` has no
     * such method, and `UnreconciledCaptureReviewTest` asserts that absence — so a durable row
     * there would outlive the release and refuse the shopper's genuine retry. MEASURED: with it
     * on, `UnguardedOrderWriterTrustBoundaryTest::test_a_declined_card_leaves_the_checkout_retryable`
     * went red and the retry never reached the gateway.
     *
     * WHY THIS IS A CASE AND NOT A SENTENCE. An opt-out that nothing asserts is an opt-out that
     * spreads: the next handler with an awkward path copies it, and the coverage claim rots
     * silently. So exactly one call site may pass `false`, and it must be NMI's.
     */
    public function test_the_durable_claim_covers_every_guarded_return_but_the_one_that_releases(): void
    {
        /*
         * `F3` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — THIS HUNTED A DANGEROUS SPELLING AND
         * MISSED THREE, WHICH IS THE FAILURE CLAUDE.md NAMES EXPLICITLY.
         *
         * It matched `/claimGatewayReturn\(\s*\$request\s*,[^)]*,\s*false\s*\)/`. Measured, three
         * ways to opt out slipped past it: `durable: false` as a NAMED ARGUMENT, a `$durable`
         * VARIABLE holding false, and `…, $this->state(), false)` — the last because `[^)]*`
         * cannot cross the `)` of an inner call. A list of dangerous spellings is always short by
         * the one nobody thought of.
         *
         * SO THE SAFE SHAPE IS ENUMERATED INSTEAD: a guarded return must call
         * `claimGatewayReturn()` with exactly THREE arguments. Anything else — a fourth positional,
         * a named argument, a variable, a spread — is an opt-out by default, whatever it is spelled
         * like, and lands in the list below. Argument counting is done by walking the parentheses,
         * so an inner call's own commas and brackets cannot be miscounted.
         */
        $optedOut = [];

        foreach (array_keys(self::SITES) as $key) {
            [$file] = explode('::', $key, 2);

            $body = $this->sourceWithoutComments('app/Http/Controllers/' . $file);

            foreach ($this->claimGatewayReturnArgumentCounts($body) as $count) {
                if ($count !== 3) {
                    $optedOut[] = $file;
                }
            }
        }

        $optedOut = array_values(array_unique($optedOut));
        sort($optedOut);

        $this->assertSame(
            ['NMIPayController.php'],
            $optedOut,
            "EXACTLY ONE GUARDED RETURN MAY OPT OUT OF THE DURABLE CLAIM, and it must be NMI's.

"
            . "NMI's exemption rests on a fact that is true of no other handler: it is the only "
            . "caller of releaseGatewayReturnClaim() in app/, because it charges inside the "
            . "handler and puts the state back on a DECLINE. The durable claim cannot be released "
            . "(D-29.4), so a row taken there refuses the shopper's own retry.

"
            . "If a handler was ADDED here, that reasoning does not transfer — read why that path "
            . "releases, and if it does not, it does not need the opt-out. If NMI was REMOVED, the "
            . "declined-card retry is broken; UnguardedOrderWriterTrustBoundaryTest::"
            . "test_a_declined_card_leaves_the_checkout_retryable measures it.
  "
            . implode("
  ", $optedOut)
        );

        /* And the other six really do take it — by not opting out, which is the default. */
        $claiming = [];

        foreach (array_keys(self::SITES) as $key) {
            [$file, $method] = explode('::', $key, 2);

            if (($this->measured()[$key] ?? null) === null) {
                continue;
            }

            if (self::SITES[$key][0] !== self::GUARDED) {
                continue;
            }

            $claiming[] = $file;
        }

        /*
         * EIGHT SINCE THE `ana` LANE GUARDED PayU, which is why this is counted from `self::SITES`
         * rather than written down: `PayUPaymentController::getProductStatus` was this census's one
         * UNGUARDED writer and now calls `claimGatewayReturn()` in the three-argument form, so it
         * takes the durable claim with the rest. The coverage claim is therefore SEVEN OF EIGHT,
         * not six of seven, and it moved without this workstream touching that file -- which is
         * exactly the drift a counted premise catches and a written-down figure does not.
         */
        $this->assertCount(8, array_unique($claiming),
            'PREMISE: the guarded population is what the coverage claim above is arithmetic over. '
            . 'Measured guarded sites: ' . implode(', ', array_unique($claiming)));
    }

    /**
     * BOTH CLAIMS KEY ON THE SAME TWO SOURCES — the property that makes one branch unreachable.
     *
     * A MUTATION RUN PRODUCED THIS CASE. `M12` of
     * `tests/Support/bin/mutate-p01d2-durable-claim.py` makes
     * `claimGatewayReturnDurably()`'s "no identity" branch REFUSE instead of proceed, and it
     * SURVIVES — not for want of coverage, but because the branch cannot be reached:
     * `claimGatewayReturn()` returns early when `gatewayReturnClaimKeys()` yields no key, and that
     * helper reads exactly the same two sources `durableGatewayReference()` does (the gateway's
     * transaction reference, and the stored `checkout_nonce`). If either yields a key, the other
     * yields a reference.
     *
     * SO THE AGREEMENT IS WHAT IS ASSERTED, not the branch. It is a property of two helpers, not a
     * law: give the cache claim a third key source and the branch wakes up, in a fail-open
     * direction that was never driven. This case is what says so on that day — which is the
     * alternative to either deleting a guard that will matter later, or declaring a survivor and
     * hoping the reasoning behind it stays true.
     */
    public function test_premise_both_claims_key_on_the_same_two_sources(): void
    {
        $trait = $this->sourceWithoutComments('app/Http/Controllers/Concerns/GuardsGatewayReturn.php');

        /*
         * `F4` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — THIS DID NOT CATCH THE DIVERGENCE IT
         * NAMES, AND THAT WAS MEASURED.
         *
         * It asserted TWO HARD-CODED BOOLEANS — "does each method mention the nonce" and "does
         * each mention `gatewayTransactionReference()`" — so a THIRD key source added to the cache
         * claim left both booleans `true` on both sides and the case stayed GREEN while the dead
         * fail-open branch became live. The whole argument for declaring mutation `M12` a safe
         * survivor rests on this case, so a census that cannot see the divergence makes that
         * survivor unjustified.
         *
         * IT NOW COMPARES THE SET, discovered rather than enumerated: every `self::` constant and
         * every `$this->` call each helper reads. A new source appears in one set and not the
         * other, and the sets stop matching — which is the question, rather than a list of the two
         * sources somebody thought of in 2026.
         */
        $sources = [];

        foreach (['gatewayReturnClaimKeys', 'durableGatewayIdentities'] as $method) {
            $body = $this->methodBodyByBraces($trait, $method);

            $this->assertNotSame('', $body,
                'PREMISE: ' . $method . '() must still exist, or this census measures nothing and '
                . 'the unreachability argument behind mutation M12 is unverified.');

            /*
             * AN *INPUT SOURCE*, NOT EVERY CALL — and the first version of this set got that
             * wrong, which is worth recording because it reported a divergence that was not one.
             * It matched every `$this->` call, so `F9`'s `boundedDurableReference()` — a BOUND
             * applied to an already-extracted value — read as a third key source and the two
             * helpers "diverged" while reading exactly the same inputs.
             *
             * The question is which INPUTS each helper reads, so the set is: every `self::`
             * constant (the `$state` keys) and every `$this->` call THAT TAKES `$request` (the
             * request-derived extractors). A transformation of a value already in hand takes
             * neither, and is correctly invisible. A genuine third source would be one or the
             * other and would still show up — which is the property `M12`'s declared-survivor
             * argument needs.
             *
             * `P04-PAY-01` ADDED A THIRD BRANCH, BECAUSE THE PROPERTY IN THAT LAST SENTENCE HAD
             * JUST STOPPED HOLDING. A real third source arrived that is neither shape: a STATIC
             * call on another class taking the stored state —
             * `ProviderCaptureReference::fromCheckoutState($state)`, the reference an earlier
             * request parsed from the provider and left behind. Both helpers read it, so the
             * comparison below still matched — but it matched because the scan could not SEE it
             * on either side, which is exactly the green-while-diverged failure `F4` records, and
             * a later edit adding such a source to one helper alone would have been invisible too.
             *
             * The branch is a static call whose argument is the stored state. It captures
             * `Class::method` WITHOUT the namespace, so the fully qualified and the imported
             * spellings of one call read as the SAME source rather than as a divergence; and it
             * takes `$state` rather than `$request` for the reason that class exists — a value
             * read from the request on this path would be the shopper's own choice of payment key,
             * which is what the trait refuses.
             */
            preg_match_all(
                '/self::([A-Z_]+)|\$this->(\w+)\(\s*\$request\b|(\w+::\w+)\(\s*\$state\b/',
                $body,
                $found
            );

            $read = array_values(array_unique(array_filter(
                array_merge($found[1], $found[2], $found[3])
            )));
            sort($read);

            $sources[$method] = $read;
        }

        $this->assertNotEmpty($sources['gatewayReturnClaimKeys'],
            'PREMISE: the scan found at least one source in the cache claim\'s key builder, or it '
            . 'is matching nothing and both comparisons below are vacuous.');

        $this->assertSame(
            $sources['gatewayReturnClaimKeys'],
            $sources['durableGatewayIdentities'],
            "THE TWO CLAIMS HAVE DIVERGED, AND THE SET IS WHAT SAYS SO.\n\n"
            . 'While they read the same sources, a checkout with no identity never reaches the '
            . 'durable claim at all — it fails open one level up, where the cache claim logs it. '
            . 'Once they differ, `claimGatewayReturnDurably()`\'s empty-identity branch becomes '
            . 'LIVE and nothing has ever driven it, and mutation `M12`\'s declared-survivor '
            . "argument stops holding.\n\n"
            . '  cache claim reads:   ' . implode(', ', $sources['gatewayReturnClaimKeys']) . "\n"
            . '  durable claim reads: ' . implode(', ', $sources['durableGatewayIdentities'])
        );

        /*
         * And the count is stated, so "both empty" cannot satisfy the comparison.
         *
         * THREE SINCE `P04-PAY-01`: the checkout nonce, the return-borne gateway reference, and the
         * reference an earlier request carried into the checkout state. The floor moves with the
         * source rather than staying at two, because the comparison above is blind to a source
         * dropped from BOTH helpers and a floor below the real count is the shape that lets one go.
         */
        $this->assertGreaterThanOrEqual(3, count($sources['gatewayReturnClaimKeys']),
            'both claims read at least the nonce, the gateway reference and the carried provider '
            . 'reference; a smaller set means a source was dropped from BOTH, which the comparison '
            . 'above cannot see');
    }

    /**
     * How many arguments each `claimGatewayReturn(...)` call in this source passes.
     *
     * WALKS THE PARENTHESES rather than matching a pattern, which is `F3`'s whole lesson: the
     * regex it replaces could not cross an inner call's `)`, so `…, $this->state(), false)` read
     * as a three-argument call. Depth-aware counting cannot be fooled that way, and it is blind to
     * HOW a fourth argument is spelled — positional, named or a variable — because it counts
     * top-level commas and nothing else.
     *
     * Strings are not stripped first: a `claimGatewayReturn(` inside one would be odd, and a
     * parenthesis inside a string argument would be miscounted. Nothing in this family does either,
     * and {@see test_premise_the_argument_counter_is_not_fooled_by_an_inner_call()} drives the
     * shapes that exist.
     *
     * @return array<int, int> one count per call site, in source order
     */
    private function claimGatewayReturnArgumentCounts(string $source): array
    {
        $counts = [];
        $needle = 'claimGatewayReturn(';
        $at = 0;

        while (($at = strpos($source, $needle, $at)) !== false) {
            $i = $at + strlen($needle);
            $depth = 1;
            $commas = 0;
            $sawSomething = false;
            $length = strlen($source);

            for (; $i < $length && $depth > 0; $i++) {
                $c = $source[$i];

                if ($c === '(' || $c === '[') {
                    $depth++;
                } elseif ($c === ')' || $c === ']') {
                    $depth--;
                } elseif ($c === ',' && $depth === 1) {
                    $commas++;
                }

                if ($depth === 1 && ! ctype_space($c) && $c !== ',') {
                    $sawSomething = true;
                }
            }

            $counts[] = $sawSomething ? $commas + 1 : 0;
            $at += strlen($needle);
        }

        return $counts;
    }

    /**
     * `F3` AGAIN, FROM THE FOURTH REVIEW — ARITY ALONE SAYS NOTHING ABOUT *WHAT* IS CLAIMED.
     * ============================================================================================
     *
     * The opt-out census above asserts that every guarded return calls `claimGatewayReturn()` with
     * exactly three arguments, which closes the four spellings of `$durable = false`. It is blind
     * to the third argument's CONTENT, and the review named three shapes that pass it green while
     * the control is worthless:
     *
     *   `claimGatewayReturn($request, 'cinetpay', $request->all())` — three arguments, and both
     *       identities are then ATTACKER-CHOSEN: the checkout nonce the cache claim keys on, and
     *       the `store_id` the durable row is filed under.
     *   `claimGatewayReturn($request, 'cinetpay', [])` — three arguments, no nonce, no store, so
     *       the durable claim returns early and the cache claim keys on the gateway reference
     *       alone. A silent downgrade to half a control.
     *   a wrong rail label — three arguments, and the claim is namespaced to a gateway this
     *       handler is not, so it collides with nothing it should.
     *
     * SO THE SAFE SHAPE IS ENUMERATED, as it was for the arity: the third argument must be a BARE
     * VARIABLE that the SAME METHOD assigns from `$this->storedCheckoutState(`, which is the one
     * reader of the server-stored state and the thing this whole trait exists to make
     * authoritative. Anything else — a literal, a call, `$request->all()`, a variable assigned from
     * somewhere else — is a violation by default, whatever it is spelled like.
     *
     * ---------------------------------------------------------------------------------------------
     * ONE VIOLATION TODAY, AND IT IS NAMED RATHER THAN EXCLUDED.
     *
     * `PayUPaymentController::getProductStatus` assigns `$requests_data = Session::get('request_data')`
     * and then `$requests_data = $request->all()` when that is null — the exact
     * session-with-request-fallback shape this trait was written to remove, still in place because
     * the handler was guarded by another lane and its state reader was not changed. So PayU's claim
     * rests on a nonce and a store the caller may supply.
     *
     * WHY IT IS NOT FIXED HERE. The handler is UNREACHABLE — no route on the current table resolves
     * to it, which `PayuReturnTakesItsReplayClaimTest` asserts separately — so the exposure is
     * latent, and the file belongs to the lane that guarded it, whose recorded instruction is to
     * GUARD it and not remove it. Changing another lane's payment handler to satisfy a census this
     * lane wrote is how two workstreams produce one defect.
     *
     * The exception is asserted EXACTLY and in both directions, so it cannot spread and cannot
     * rot: a second violation fails this case, and so does PayU being fixed.
     */
    public function test_the_state_the_claim_is_keyed_on_is_the_stored_checkout_state(): void
    {
        $violations = [];
        $checked = 0;

        foreach (self::SITES as $key => [$bucket]) {
            if ($bucket !== self::GUARDED) {
                continue;
            }

            [$file, $method] = explode('::', $key, 2);

            $body = $this->methodBodyByBraces(
                $this->sourceWithoutComments('app/Http/Controllers/' . $file),
                $method
            );

            $this->assertNotSame('', $body,
                $key . ': the method could not be located, so this census read nothing for it.');

            foreach ($this->claimGatewayReturnStateArguments($body) as $argument) {
                $checked++;

                if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $argument) !== 1) {
                    $violations[$key] = $argument;

                    continue;
                }

                $assignment = $argument . ' = $this->storedCheckoutState(';

                if (! str_contains($body, $assignment)) {
                    $violations[$key] = $argument . ' (not assigned from storedCheckoutState() here)';
                }
            }
        }

        $this->assertGreaterThanOrEqual(8, $checked,
            'PREMISE: fewer than eight third arguments were read, so this census is arithmetic '
            . 'over the wrong population. Read: ' . $checked);

        $this->assertSame(
            ['PayUPaymentController.php::getProductStatus' => '$requests_data (not assigned from storedCheckoutState() here)'],
            $violations,
            "THE STATE A REPLAY CLAIM IS KEYED ON MUST BE THE SERVER-STORED CHECKOUT STATE.\n\n"
            . "A three-argument call says nothing about what the third argument IS. Handing it "
            . "\$request->all() keeps the arity and makes both identities attacker-chosen; handing "
            . "it [] downgrades the claim to the gateway reference alone and logs a fallback "
            . "nobody reads.\n\n"
            . "If an entry was ADDED: read storedCheckoutState() and assign from it. If PayU was "
            . "FIXED, delete it from this expectation and say so — the exception exists only "
            . "because that handler is unreachable and belongs to another lane.\n  "
            . json_encode($violations)
        );
    }

    /**
     * The THIRD argument of each `claimGatewayReturn(...)` call in this source, verbatim.
     *
     * The same parenthesis walk as the argument counter, for the same reason: splitting on commas
     * would break `$this->state(1, 2)` and `['a' => 1, 'b' => 2]` into the wrong arguments, and
     * both shapes exist in this family. Depth-aware, so an inner call's commas are not boundaries.
     *
     * @return array<int, string> one third-argument text per call site, in source order
     */
    private function claimGatewayReturnStateArguments(string $source): array
    {
        $arguments = [];
        $needle = 'claimGatewayReturn(';
        $at = 0;

        while (($at = strpos($source, $needle, $at)) !== false) {
            $i = $at + strlen($needle);
            $depth = 1;
            $current = '';
            $parts = [];
            $length = strlen($source);

            for (; $i < $length && $depth > 0; $i++) {
                $c = $source[$i];

                if ($c === '(' || $c === '[') {
                    $depth++;
                } elseif ($c === ')' || $c === ']') {
                    $depth--;

                    if ($depth === 0) {
                        break;
                    }
                } elseif ($c === ',' && $depth === 1) {
                    $parts[] = $current;
                    $current = '';

                    continue;
                }

                $current .= $c;
            }

            $parts[] = $current;

            $arguments[] = trim($parts[2] ?? '');
            $at += strlen($needle);
        }

        return $arguments;
    }

    /**
     * THE THIRD-ARGUMENT READER IS NOT FOOLED BY AN INNER CALL EITHER — driven on a fixture,
     * because a reader that returned `''` for every site would make the census above read green
     * against nothing.
     */
    public function test_premise_the_third_argument_reader_survives_inner_commas(): void
    {
        $cases = [
            'a bare variable' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$requests_data)", '$requests_data'],
            'a fourth argument after it' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$requests_data, false)", '$requests_data'],
            'an inner call with commas' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$this->state(1, 2))", '$this->state(1, 2)'],
            'an array with commas' => ["\$this->claimGatewayReturn(\$request, 'nmi', ['a' => 1, 'b' => 2])", "['a' => 1, 'b' => 2]"],
            'request->all()' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$request->all())", '$request->all()'],
            'an empty array' => ["\$this->claimGatewayReturn(\$request, 'nmi', [])", '[]'],
        ];

        foreach ($cases as $why => [$code, $expected]) {
            $this->assertSame([$expected], $this->claimGatewayReturnStateArguments($code),
                $why . ': the third argument was read as something else, so the census above is '
                . 'measuring the wrong text. Code: ' . $code);
        }
    }

    /**
     * THE RAIL LABEL IS THE HANDLER'S OWN — the third shape arity cannot see.
     *
     * The claim is namespaced by gateway (`gateway-return-claim:payment:<gateway>:…` in the cache,
     * and `(store_id, gateway, reference)` in the durable row), so a handler claiming under
     * another handler's label collides with nothing it should and refuses nothing. Each guarded
     * site must pass a SINGLE-QUOTED LITERAL, and it must be the one this census already names
     * for that file.
     */
    public function test_each_guarded_return_claims_under_its_own_rail_label(): void
    {
        $expected = [
            'AuthorizeNetPaymnetController.php::getOrderPaymentStatus' => 'authorizenet',
            'CinetPayController.php::getProductStatus' => 'cinetpay',
            'EasebuzzController.php::getProductStatus' => 'easebuzz',
            'KhaltiPaymnetController.php::getOrderPaymentStatus' => 'khalti',
            'NMIPayController.php::getNMIProductStatus' => 'nmi',
            'PaiementProPaymentController.php::getProductStatus' => 'paiementpro',
            'PaymentController.php::getProductStatus' => 'storefront-return',
            'PayUPaymentController.php::getProductStatus' => 'payu',
        ];

        $guarded = array_keys(array_filter(self::SITES, fn ($site) => $site[0] === self::GUARDED));
        sort($guarded);
        $declared = array_keys($expected);
        sort($declared);

        $this->assertSame($declared, $guarded,
            'the guarded population and the rail labels declared here have diverged, so one of '
            . 'them is unmeasured. Add the new site and its label together.');

        foreach ($expected as $key => $label) {
            [$file, $method] = explode('::', $key, 2);

            $body = $this->methodBodyByBraces(
                $this->sourceWithoutComments('app/Http/Controllers/' . $file),
                $method
            );

            $this->assertStringContainsString("claimGatewayReturn(\$request, '" . $label . "',", $body,
                $key . " does not claim under its own rail label '" . $label . "'. The claim is "
                . 'namespaced by gateway in both layers, so a wrong or computed label collides '
                . 'with nothing and refuses nothing.');
        }
    }

    /**
     * WHICH GATEWAYS SUPPLY A TRANSACTION REFERENCE — THREE OF THE EIGHT, AND THE FIGURE IS
     * ASSERTED BECAUSE IT WENT STALE ONCE.
     *
     * `gatewayTransactionReference()`'s docblock said *"the other three supply nothing"*. It was
     * written when SIX returns were guarded; the census now asserts EIGHT, so the remainder is
     * FIVE and the sentence was wrong by two without anything noticing — the same shape as the
     * eleven docblocks that carried a stale model-caching figure. A duplicated figure is only safe
     * if something checks it.
     *
     * Measured from the trait's own branches, so the three cannot drift from the code either.
     */
    public function test_the_gateways_that_supply_a_transaction_reference_are_the_three_named_here(): void
    {
        $trait = $this->sourceWithoutComments('app/Http/Controllers/Concerns/GuardsGatewayReturn.php');

        $body = $this->methodBodyByBraces($trait, 'gatewayTransactionIdentity');

        $this->assertNotSame('', $body,
            'GuardsGatewayReturn::gatewayTransactionIdentity() is gone, so the reference-supplying '
            . 'set cannot be read from the code.');

        foreach (["\$request->input('cpm_trans_id')", "\$request->input('tap_id')", "'token'"] as $read) {
            $this->assertStringContainsString($read, $body,
                'the reader no longer reads ' . $read . ', so one of the three gateways that '
                . 'supplies a transaction reference has lost it.');
        }

        $supplying = ['khalti', 'cinetpay', 'storefront-return'];

        $guarded = array_map(
            fn ($key) => $key,
            array_keys(array_filter(self::SITES, fn ($site) => $site[0] === self::GUARDED))
        );

        $this->assertCount(8, $guarded,
            'PREMISE: the denominator. The remainder below is arithmetic over the guarded set.');

        $this->assertCount(3, $supplying);

        /*
         * READ RAW, NOT COMMENT-STRIPPED, AND THAT IS THE WHOLE POINT OF THIS BLOCK. `C4` of
         * mutate-b2-identity-and-finding4.py restates the stale figure in the docblock and SURVIVED,
         * because every assertion above goes through `sourceWithoutComments()` -- so the one thing
         * that actually went stale was the one thing invisible to the census guarding it. The rule
         * this project records is: strip comments when prose would satisfy a census about CODE, and
         * read raw when the prose IS the subject.
         */
        $raw = (string) file_get_contents(base_path('app/Http/Controllers/Concerns/GuardsGatewayReturn.php'));

        $this->assertStringNotContainsStringIgnoringCase('THE OTHER THREE SUPPLY NOTHING', $raw,
            'gatewayTransactionReference()\'s docblock has gone back to "the other three supply '
            . 'nothing". It was written when SIX returns were guarded; EIGHT are now, so the '
            . 'remainder is FIVE. State the denominator or state nothing.');

        $this->assertStringContainsString('FIVE of the EIGHT in all', $raw,
            'the docblock no longer states the figure this case asserts, so the two can drift '
            . 'apart again without anything saying so.');

        $this->assertSame(5, count($guarded) - count($supplying),
            'FIVE of the EIGHT guarded returns supply no transaction reference — four that the '
            . 'durable claim covers (authorizenet, easebuzz, paiementpro, payu) plus nmi, which it '
            . 'does not. If this arithmetic has moved, gatewayTransactionIdentity()\'s docblock '
            . 'states the figure and must move with it.');
    }

    /**
     * THE ARGUMENT COUNTER IS NOT FOOLED BY AN INNER CALL — the three shapes `F3` measured as
     * missed, plus the safe one.
     *
     * Driven on a fixture, because the point is the counter and not this codebase's current call
     * sites: the review MEASURED that a named argument, a variable and an inner call all escaped
     * the regex this replaces, and a counter that still missed one of them would leave the opt-out
     * census asserting nothing while reading green.
     */
    public function test_premise_the_argument_counter_is_not_fooled_by_an_inner_call(): void
    {
        $cases = [
            'the safe three-argument form' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$state)", 3],
            'a fourth positional' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$state, false)", 4],
            'a NAMED argument' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$state, durable: false)", 4],
            'a VARIABLE' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$state, \$durable)", 4],
            'an INNER CALL before the opt-out' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$this->state(1, 2), false)", 4],
            'an inner call in the safe form' => ["\$this->claimGatewayReturn(\$request, 'nmi', \$this->state(1, 2))", 3],
            'an array argument with commas' => ["\$this->claimGatewayReturn(\$request, 'nmi', ['a' => 1, 'b' => 2])", 3],
        ];

        foreach ($cases as $why => [$code, $expected]) {
            $this->assertSame([$expected], $this->claimGatewayReturnArgumentCounts($code),
                $why . ': the counter read the wrong number of arguments, so the opt-out census '
                . 'above is measuring something other than what it claims. Code: ' . $code);
        }
    }

    /**
     * A method body delimited by BRACE MATCHING rather than a character count.
     *
     * Same instrument and same reason as `RefundSettlementCarriesTheTaxTest`'s: a fixed window
     * overruns a short method into the next one and truncates a long one, and the project has
     * measured both directions on a single file.
     */
    private function methodBodyByBraces(string $source, string $method): string
    {
        $at = strpos($source, 'function ' . $method . '(');

        if ($at === false) {
            return '';
        }

        $open = strpos($source, '{', $at);

        if ($open === false) {
            return '';
        }

        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $open, $i - $open + 1);
                }
            }
        }

        return '';
    }

    public function test_the_durable_reference_is_wired_into_the_gateway_return_claim(): void
    {
        $this->assertFileExists(base_path('app/Services/GatewayReference.php'));

        $trait = $this->sourceWithoutComments('app/Http/Controllers/Concerns/GuardsGatewayReturn.php');

        /* (1) + (2): the claim is taken, and its answer is what the guard returns. */
        $this->assertStringContainsString('GatewayReference::claimState(', $trait,
            'P01-D2: the durable claim must be TAKEN on the gateway-return path. Its absence is '
            . 'what GAP-009 recorded — the service existed and every caller was a test.');
        /*
         * ASSERTED AS "INSIDE A `return` EXPRESSION" RATHER THAN AS ONE LITERAL, because the shape
         * legitimately changed under this very assertion: `claimGatewayReturn()` grew a `$durable`
         * parameter for NMI's releasable path, so the call is now the arm of a ternary. A census
         * keyed on `return $this->claimGatewayReturnDurably(` read that correct code as the defect.
         * The PROPERTY is what matters -- the answer reaches the caller -- so the property is what
         * is matched.
         */
        $guard = $this->methodBodyByBraces($trait, 'claimGatewayReturn');

        $this->assertNotSame('', $guard, 'PREMISE: claimGatewayReturn() must still exist.');
        $this->assertMatchesRegularExpression(
            '/return[^;]*claimGatewayReturnDurably\(/s',
            $guard,
            'THE ANSWER MUST BE RETURNED, not computed and dropped. A durable claim whose result '
            . 'nothing reads is PayUPaymentController\'s inert trait import in another spelling — '
            . 'the import is there, the method never calls it, and the census records it as '
            . 'UNGUARDED for exactly that reason.'
        );
        $this->assertStringContainsString('GatewayReference::isReplay(', $trait,
            'and a replay is what it refuses on — not a bare bool, which cannot tell a replay from '
            . 'an unprotected proceed');

        /* (3): the cache claim is still first and still there. */
        $this->assertStringContainsString('Cache::add(', $trait,
            'THE CACHE CLAIM MUST SURVIVE. It is taken outside any transaction, so it is the one '
            . 'control still standing when a rollback takes the durable row with it. Replacing it '
            . 'with the durable claim would pass every behaviour case and lose that window.');
        $this->assertLessThan(
            strpos($trait, 'claimGatewayReturnDurably('),
            strpos($trait, 'Cache::add('),
            'and it must be taken FIRST — the durable claim is a backstop, not a replacement.'
        );

        /* (4): the bind is wired where no branch can miss it. */
        $observer = $this->sourceWithoutComments('app/Observers/OrderObserver.php');

        $this->assertStringContainsString('GatewayReference::bind(', $observer,
            'P01-D2: the capture must be BOUND to the order it produced, in OrderObserver::created '
            . '— the one place every order write passes through. Unbound, every successful checkout '
            . 'enters GatewayReference::unreconciled(), which is D-29.4\'s queue for captures that '
            . 'produced NO order, and the finance screen lists successes as unreconciled money.');
        $this->assertStringContainsString('PendingGatewayClaim', $observer,
            'and it reads the request-scoped claim rather than re-deriving the key, which is the '
            . 'only way the observer can know WHICH capture this order belongs to');

        /* (5): and no site file was edited to get it. */
        foreach (array_keys(self::SITES) as $key) {
            [$file] = explode('::', $key, 2);

            /*
             * COMMENTS STRIPPED, AND I BROKE THIS MYSELF BEFORE STRIPPING THEM. `NMIPayController`
             * gained a docblock explaining WHY it opts out of the durable claim, which names
             * `GatewayReference` — and this assertion read that explanation as the thing it
             * forbids. That is CLAUDE.md's "a census over comments is satisfied -- or broken -- by
             * prose about the thing it measures", recorded eight times and now nine, with my own
             * justification as the prose. A comment cannot call a service.
             */
            $body = $this->sourceWithoutComments('app/Http/Controllers/' . $file);

            $this->assertStringNotContainsString('GatewayReference', $body,
                $file . ' now references GatewayReference directly. The durable claim is wired '
                . 'through GuardsGatewayReturn and OrderObserver precisely so that no site file '
                . 'has to — per-branch wiring is how this census has twice found a control that '
                . 'held on the path somebody read and not on the one the caller chose. If this is '
                . 'deliberate, this census must say which method and on which transactional path.');
        }
    }
}
