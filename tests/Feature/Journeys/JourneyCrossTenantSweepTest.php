<?php

namespace Tests\Feature\Journeys;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\CodSettlementRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GATE P01-G3 — A CROSS-TENANT ATTEMPT AT EVERY STEP OF BOTH JOURNEYS, WITH ALL THREE TOKENS.
 * =================================================================================================
 *
 * `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md` §G step 3 asks for:
 *
 *     "Cross-tenant attempt at EVERY step of both journeys, with a merchant, a customer and a
 *      driver token."
 *
 * The traceability row `P01-G3` read PARTIALLY IMPLEMENTED with the gap stated as *"Per-endpoint,
 * not per journey step"* and the next action *"Depends on G1/G2 existing first"*. They now exist
 * (`MerchantJourneyTest`, `CustomerJourneyTest`), and
 * `docs/development/phase-1/PHASE-01-G1-G2-JOURNEY-EVIDENCE.md` §9 item 4 names this file's job
 * exactly: *"The per-leg structure here is what it would be built on."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS NOT THE SAME TEST AS `P01-B3`, WHICH IS ALREADY VERIFIED COMPLETE
 * -------------------------------------------------------------------------------------------------
 * `B3` proves the three-token discipline PER ENDPOINT, chosen endpoint by chosen endpoint. The
 * weakness of a per-endpoint census is that it cannot say whether the endpoints it chose are the
 * ones a journey walks. §G step 3 asks the other question: take the steps the product's own two
 * journeys take, in the order they take them, and attempt EVERY ONE of them as a foreigner.
 *
 * So the population here is not a list somebody wrote down. It is READ OUT OF THE TWO JOURNEY
 * FILES (`test_every_step_of_both_journeys_has_a_cross_tenant_probe`), which is what makes the
 * word "every" checkable rather than asserted: a leg added to either journey with no probe here
 * fails that test, and a probe here that no leg reaches fails it too.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR WAYS THIS FILE COULD HAVE PASSED FOR THE WRONG REASON, AND WHAT ANSWERS EACH
 * -------------------------------------------------------------------------------------------------
 *  1. A REFUSAL THAT IS NOT A TENANT REFUSAL. "Cart is empty", "The sale price must be less than
 *     the regular price", a 404 from a missing fixture row — each is a refusal, and none of them is
 *     evidence of isolation. ANSWER: `test_control_the_rightful_principal_is_admitted_at_every_
 *     probed_step` drives the IDENTICAL request as the principal who owns the data and asserts the
 *     step's own effect. Every refusal below is therefore attributable to the principal and to
 *     nothing else. This caught four probes during construction: the product create was failing
 *     validation, the add-to-cart was failing for want of a basket, and both refund writers were
 *     answering 404 for a reason the fixture had created.
 *  2. A SHARED SESSION. `actingAs()` does not clear the other guards, and `POST /register` logs its
 *     new user into `web`. MEASURED on the first run: every principal answered identically because
 *     the `web` and `customers` guards still held whoever a previous probe had left there, so a
 *     driver "was refused" at a door `auth('customers')` had already opened. ANSWER: `as()` calls
 *     `forgetGuards()` and `flushSession()` before it acts as anybody.
 *  3. A STATUS CODE READ AS A FACT. CLAUDE.md records both halves: a 302 from a gate and a 302 from
 *     a missing row are the same number and opposite facts, and `product_cart` answers a REFUSAL
 *     with HTTP 200 and `{status: 0}`. ANSWER: nothing here asserts a status code. Each probe
 *     asserts the two things the requirement is about — store A's rows did not move, and store A's
 *     private data is not in the body.
 *  4. A TENANT-SCOPED ASSERTION. `Cart` and `Customer` ARE in `config/tenancy.php`'s
 *     `scoped_models`, so `Cart::count()` in a test body answers against whichever tenant happens
 *     to be resolved. ANSWER: every assertion here goes through `DB::table()`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *  - IT IS NOT THE ONLINE-GATEWAY LEG. `P01-G2`'s gateway leg is blocked for want of a provider
 *    sandbox credential and is measured as blocked by `CustomerJourneyTest::
 *    test_the_online_gateway_leg_is_blocked_for_a_named_and_checkable_reason`. A step that cannot
 *    be driven cannot be driven as a foreigner either, and no double stands in for it.
 *  - NO MODULE CODE. No WorkDo module loads without an `add_on_managers` row, exactly as the two
 *    journeys record.
 *  - THE PRINCIPALS ARE SESSION PRINCIPALS, NOT SANCTUM BEARER TOKENS, because the steps the two
 *    journeys walk are the WEB surface a browser uses. `custom.auth`'s guard-class trap — a
 *    merchant's or driver's BEARER token passing while `auth('customers')` stays null — is the API
 *    surface's question and is held by `B3`'s per-endpoint suites. §G step 3's "token" is read here
 *    as "principal of that class", which is the only reading under which the steps exist.
 */
final class JourneyCrossTenantSweepTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * EVERY LEG OF BOTH JOURNEYS, MAPPED TO THE PROBE THAT ATTEMPTS IT AS A FOREIGNER.
     *
     * The keys are the leg LABELS the journeys pass to their own `leg()` helper, verbatim. A label
     * is a SYMBOL, not a line number: CLAUDE.md records that a `\Log::warning` moving from
     * `AccountProfileController.php:2014` to `:2096` broke a line-keyed ratchet while nothing about
     * the code had changed. These keys survive any edit that does not change what the journey does.
     *
     * `'fulfil: '` IS THE ONE CONCATENATED LABEL. The merchant journey builds it as
     * `'fulfil: ' . $word` inside its four-word fulfilment loop, so the literal in the source is
     * the prefix. The probe for it drives the first transition of that chain.
     */
    private const LEGS = [
        'tests/Feature/Journeys/MerchantJourneyTest.php' => [
            'register: POST /register' => 'register',
            'panel: GET /dashboard' => 'panel.dashboard',
            'product: POST /product' => 'product.create',
            'product: GET /product' => 'product.catalogue',
            'order: shopper adds the variant to the cart' => 'cart.add',
            'order: shopper checks out (cod)' => 'checkout.place',
            'order: merchant order list' => 'order.list',
            'order: merchant order detail' => 'order.detail',
            'fulfil: ' => 'fulfil.statusChange',
            'finance: an unevidenced settlement is refused' => 'finance.paymentStatus',
            'finance: merchant records the cash collection' => 'finance.codCollection',
            'finance: merchant asserts the cash was collected' => 'finance.paymentStatus',
            'finance: GET /finance' => 'finance.dashboard',
            'return: shopper requests a return' => 'refund.request',
            'return: merchant refund queue' => 'refund.queue',
            'return: merchant accepts the return' => 'refund.accept',
            'return: merchant restores the stock' => 'refund.restock',
        ],
        'tests/Feature/Journeys/CustomerJourneyTest.php' => [
            'browse: landing page' => 'browse.landing',
            'browse: product list' => 'browse.list',
            'browse: product detail' => 'browse.detail',
            'cart: add to cart' => 'cart.add',
            'cart: cart page' => 'cart.page',
            'checkout: checkout page' => 'checkout.page',
            'checkout: process-order (cod)' => 'checkout.place',
            'history: order page' => 'history.page',
            'history: order list (xhr)' => 'history.filter',
            'history: order detail' => 'history.detail',
            'both sides: merchant order list' => 'order.list',
            'both sides: merchant order detail' => 'order.detail',
            'return: merchant marks delivered' => 'fulfil.statusChange',
            'return: refund form' => 'refund.form',
            'return: refund request' => 'refund.request',
            'return: shopper return list' => 'refund.returnList',
            'return: merchant refund queue' => 'refund.queue',
        ],
    ];

    /**
     * WHICH SURFACE EACH PROBE BELONGS TO, which decides what "store A's private data" means.
     *
     * `panel` — the merchant panel. A foreign merchant is ADMITTED to their own screen; what must
     *   not be there is any of store A's data, the product name included.
     * `storefront` — store A's PUBLIC shop. Its catalogue and its name are published on purpose, so
     *   asserting their absence would assert the opposite of the product. What must not be there is
     *   the SHOPPER's private data: their e-mail address and their order reference.
     */
    private const PANEL_PROBES = [
        'panel.dashboard', 'product.create', 'product.catalogue', 'order.list', 'order.detail',
        'fulfil.statusChange', 'finance.paymentStatus', 'finance.codCollection',
        'finance.dashboard', 'refund.queue',
        'refund.accept', 'refund.restock', 'register',
    ];

    /**
     * THE KEYS A DATATABLE RESPONSE CARRIES ONLY WHEN `app.debug` IS TRUE.
     *
     * `QueryDataTable::showDebugger()` sets exactly these two. They are named here so
     * `assertTheResponseIsMeasurable()` can ask a STRUCTURAL question of the decoded response
     * rather than grep the raw body, and so a reader can see what the debug surface is.
     */
    private const DEBUG_ONLY_RESPONSE_KEYS = ['queries', 'input'];

    private const FOREIGN_PRINCIPALS = ['foreign merchant', 'foreign customer', 'driver'];

    private array $a = [];
    private array $b = [];

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * APP_DEBUG OFF, AND THIS IS A CORRECTION TO THIS FILE'S INSTRUMENT RATHER THAN A
         * CONVENIENCE.
         * ---------------------------------------------------------------------------------------
         * WHAT THIS FILE USED TO DO: it read `$response->getContent()` with APP_DEBUG left at
         * whatever the environment supplied. `phpunit.xml` sets `APP_ENV=testing` and does NOT set
         * `APP_DEBUG`, so Laravel loads `.env.testing`, which sets `APP_DEBUG=true` -- measured by
         * booting the container with `APP_ENV=testing`: `environmentFile = .env.testing`,
         * `app.debug = true`.
         *
         * WHAT THAT DID TO THE SWEEP. Five of these probes are Yajra DataTable legs
         * (`dataTableLeg()`). `QueryDataTable::__construct()` calls `enableQueryLog()` when
         * `app.debug` is true, and `showDebugger()` then appends `$output['queries'] =
         * $this->getConnection()->getQueryLog()` -- the WHOLE accumulated log for that connection,
         * not the statements of this request. Under `RefreshDatabase` on sqlite `:memory:` the
         * connection lives for the entire test method, so that array carries this file's OWN
         * fixture writes, bindings included.
         *
         * MEASURED on 2026-12-02, probe `order.list` as a foreign merchant: the response was
         * `{"draw":1,"recordsTotal":0,"recordsFiltered":0,"data":[], ... "queries":[...]}` -- store
         * A's rows absent from `data`, store A's product name present TWICE inside `queries`, both
         * times as a `product_name_snapshot` binding of this file's own `insert into "carts"`. So
         * `assertNoPrivateDataOfStoreA()` failed on a response that disclosed nothing. The product
         * was correct and the instrument was wrong, and it is wrong in the worse direction than it
         * looks: with that payload in the body the needle is present whether or not the handler
         * leaks, so the assertion could no longer FAIL for the right reason either -- it had
         * stopped being a measurement of isolation on every DataTable leg.
         *
         * WHY DEBUG-OFF RATHER THAN STRIPPING THE PAYLOAD. Stripping `queries` would be a list of
         * dangerous spellings, which CLAUDE.md records as always short by the one nobody thought
         * of (the same response also carries `input`, and the debugbar and Telescope each have
         * their own). Turning the setting off instead makes the body the sweep measures the body
         * production serves -- `config/app.php` defaults `app.debug` to false and `.env` sets it
         * false -- so the class of hazard goes rather than one instance of it. It is also the house
         * remedy: `ReportAuthorizationTest`'s docblock already records that *"an APP_DEBUG query
         * log was once nearly mis-filed as a disclosure"*, and ~30 files set this in `setUp()`.
         * CLAUDE.md states the rule for contrast harnesses in the same words -- the control is the
         * setting, never a number.
         *
         * THE CONTROL IS ASSERTED, NOT ASSUMED, by
         * `test_the_sweep_measures_the_production_body_and_not_a_debug_payload`, and every probe
         * re-checks it through `assertTheResponseIsMeasurable()`.
         */
        config(['app.debug' => false]);

        /* `Utility::upload_file()` writes through the `theme` disk, rooted at `base_path('')`. */
        Storage::fake('theme');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    // =============================================================================================
    //  1. THE POPULATION — "EVERY STEP" IS READ OUT OF THE JOURNEYS, NOT WRITTEN DOWN HERE
    // =============================================================================================

    /**
     * THE RATCHET, IN BOTH DIRECTIONS.
     *
     * A leg added to either journey with no probe here fails this; a probe here that no leg reaches
     * fails it too. Comments are stripped first, because CLAUDE.md records eight censuses satisfied
     * or broken by prose ABOUT the thing they measure — and this very file quotes several leg
     * labels in its own docblocks.
     */
    public function test_every_step_of_both_journeys_has_a_cross_tenant_probe(): void
    {
        $probesReached = [];

        foreach (self::LEGS as $file => $mapping) {
            $legs = $this->legLabelsOf($file);

            $this->assertNotEmpty($legs, 'no leg labels were extracted from ' . $file
                . ' — the journey method was not found, so this ratchet would pass vacuously');

            foreach ($legs as $label) {
                $this->assertArrayHasKey($label, $mapping, $file . ' drives a journey step `'
                    . $label . '` that no cross-tenant probe in this file attempts. §G step 3 says '
                    . 'EVERY step: add a probe, or state in the row why this step cannot have one.');
                $probesReached[$mapping[$label]] = true;
            }

            foreach (array_keys($mapping) as $label) {
                $this->assertContains($label, $legs, 'this file maps a leg `' . $label . '` that '
                    . $file . ' no longer drives. A probe for a step that does not exist is not '
                    . 'coverage — remove it, or the journey lost a leg.');
            }
        }

        $this->assertSame(
            $this->probeKeys(),
            array_keys($probesReached),
            'the probes this file implements are not the probes the journeys reach'
        );
    }

    // =============================================================================================
    //  2. THE SWEEP — EVERY STEP, EVERY FOREIGN PRINCIPAL
    // =============================================================================================

    /**
     * ONE EXERCISE: every step of both journeys, attempted by a merchant of another store, a
     * customer of another store and a driver of another store.
     *
     * Each attempt asserts the two things §G step 3 is about, and neither of them is a status code:
     *   (a) NOTHING OF STORE A MOVED — orders, refunds, products, baskets, staff and order notes
     *       are snapshotted before and compared after.
     *   (b) NONE OF STORE A'S PRIVATE DATA IS IN THE BODY — the order reference and the shopper's
     *       e-mail address always; store A's product and store name as well on the panel surface.
     */
    public function test_no_foreign_principal_can_act_at_any_step_of_either_journey(): void
    {
        $this->world();

        $attempts = 0;

        foreach ($this->probeKeys() as $probe) {
            foreach (self::FOREIGN_PRINCIPALS as $who) {
                $before = $this->storeASnapshot();
                $response = $this->attempt($probe, $who);
                $after = $this->storeASnapshot();

                $this->assertTheResponseIsMeasurable($probe, $who, $response);
                $this->assertStoreAUntouched($probe, $who, $before, $after);
                $this->assertNoPrivateDataOfStoreA($probe, $who, (string) $response->getContent());
                $this->assertNoForeignObjectWasServed($probe, $who, (string) $response->getContent());

                $attempts++;
            }
        }

        $this->assertSame(
            count($this->probeKeys()) * count(self::FOREIGN_PRINCIPALS),
            $attempts,
            'the sweep did not run one attempt per step per principal'
        );
    }

    // =============================================================================================
    //  3. THE CONTROL THAT MAKES THE SWEEP MEAN ANYTHING
    // =============================================================================================

    /**
     * THE RIGHTFUL PRINCIPAL IS ADMITTED AT EVERY PROBED STEP — so every refusal above is
     * attributable to WHO asked and not to the request's own shape.
     *
     * This is the discipline CLAUDE.md names as the one that has actually bitten here: a test that
     * passes for the wrong reason. Four probes were refusing for reasons that had nothing to do
     * with tenancy until this control was written, and it found all four.
     *
     * The step's own EFFECT is asserted, not its status code — a row written, a status moved, a
     * private datum rendered.
     */
    public function test_control_the_rightful_principal_is_admitted_at_every_probed_step(): void
    {
        $this->world();

        foreach ($this->probeKeys() as $probe) {
            $this->assertRightfulPrincipalIsAdmitted($probe);
        }
    }

    // =============================================================================================
    //  4. THE PREMISE OF THE SWEEP'S OWN INSTRUMENT
    // =============================================================================================

    /**
     * THE SWEEP READS THE BODY PRODUCTION SERVES, AND NOT A DEBUG PAYLOAD — ASSERTED IN BOTH
     * DIRECTIONS.
     *
     * Added 2026-12-02. This file's sweep asserts that store A's private data is ABSENT from the
     * body, and on 2026-12-02 it reported a disclosure at `order.list` that was not one: the
     * needle was inside a Yajra debug query log, twice, as a binding of this file's OWN fixture
     * write, while `data` was `[]` and `recordsTotal` was 0. `setUp()` records the mechanism and
     * the measurement. The FINDING was withdrawn; the INSTRUMENT was still broken, and a broken
     * instrument produces the same false positive again with nobody left who remembers why.
     *
     * So this test pins the premise rather than trusting it, and pins BOTH halves, for the reason
     * CLAUDE.md gives for `BuilderWriteCacheFlushTest`: a negative that nothing asserts decays
     * silently, and a change in the package's behaviour should SAY so instead of passing.
     *
     *  (a) WITH THE CONTROL IN FORCE the DataTable leg's body carries no query log, and store A's
     *      product name is genuinely absent — so the sweep's silence at this probe is evidence.
     *  (b) WITH `app.debug` TRUE the payload returns, and it carries a datum from a statement the
     *      request never needed — so the sweep's silence would be worth nothing. This half is what
     *      makes (a) a measurement rather than a coincidence.
     *
     * THE TWO REQUESTS IN (b) ARE THE REAL SEQUENCE, NOT PADDING. `QueryDataTable::__construct()`
     * calls `enableQueryLog()`, so the log starts at the FIRST DataTable request of the process and
     * `showDebugger()` then publishes everything logged SINCE — which is why the original false
     * positive carried a fixture write at all. One request enables the log; the probe query runs;
     * the second request's body carries it. The accumulation across requests is the surprising
     * part and it is the part asserted.
     */
    public function test_the_sweep_measures_the_production_body_and_not_a_debug_payload(): void
    {
        $this->world();

        $needle = (string) $this->a['product']->name;

        $this->assertNotSame('', $needle, 'the fixture has no product name, so neither half of '
            . 'this test would be measuring anything');

        /* ---- (a) THE CONTROL IN FORCE ---------------------------------------------------- */

        $this->assertFalse(config('app.debug'), 'setUp() sets `app.debug` false and it is not '
            . 'false, so every absence this file asserts is being read off a body that may carry '
            . 'a debug query log. Nothing below this line is a measurement until that is fixed.');

        $clean = $this->assertIsTheAjaxLeg($this->dataTableLeg('foreign merchant', '/order'));
        $cleanBody = (string) $clean->getContent();

        $this->assertStringNotContainsString('"queries":', $cleanBody, 'the DataTable leg published '
            . 'a query log with `app.debug` false, so turning the setting off is not what removes '
            . 'the payload and this file needs a different control.');

        $this->assertStringNotContainsString($needle, $cleanBody, 'store A\'s product name is in a '
            . 'foreign merchant\'s order list even with the debug payload gone — which would be a '
            . 'real disclosure, not an instrument fault.');

        /* ---- (b) THE HAZARD, REPRODUCED ------------------------------------------------- */

        config(['app.debug' => true]);

        try {
            /* Request one: this is what turns the connection's query log on. */
            $this->dataTableLeg('foreign merchant', '/order');

            /*
             * A STATEMENT THE NEXT REQUEST DOES NOT NEED, whose BINDING is store A's product name.
             * A `select ... where name = ?` is enough: the hazard is that the log publishes
             * bindings, so any private datum the test touched reaches the body regardless of what
             * the handler did. The original instance was a `product_name_snapshot` binding on this
             * file's own `insert into "carts"`.
             */
            DB::table('products')->where('name', $needle)->count();

            /* Request two: its body carries everything logged since request one. */
            $dirtyBody = (string) $this->dataTableLeg('foreign merchant', '/order')->getContent();
        } finally {
            config(['app.debug' => false]);
        }

        $this->assertStringContainsString('"queries":', $dirtyBody, 'with `app.debug` true the '
            . 'DataTable leg published no query log, so the hazard this file guards against is '
            . 'gone from the package. Re-read `setUp()` and `assertTheResponseIsMeasurable()` '
            . 'before deleting either — a guard that is merely unnecessary is cheap, and this '
            . 'assertion failing is how you learn it became so.');

        $this->assertStringContainsString($needle, $dirtyBody, 'the debug payload did not carry '
            . 'the needle, so half (b) is not reproducing the false positive that motivated this '
            . 'test and half (a) proves less than it claims.');

        /*
         * AND THE DISCLOSURE WAS NEVER IN THE DATA — the half that makes the withdrawal correct
         * rather than convenient. The handler answered a foreign merchant with no rows of store
         * A's in either body; only the debug payload differed.
         */
        $this->assertSame([], json_decode($dirtyBody, true)['data'] ?? null, 'the foreign '
            . 'merchant\'s order list returned rows. That IS a cross-tenant disclosure and the '
            . 'withdrawal of the 2026-12-02 finding would have been wrong.');
    }

    // =============================================================================================
    //  THE PROBES
    // =============================================================================================

    /** @return list<string> */
    private function probeKeys(): array
    {
        $keys = [];

        foreach (self::LEGS as $mapping) {
            foreach ($mapping as $probe) {
                $keys[$probe] = true;
            }
        }

        return array_keys($keys);
    }

    /** The journey step `$probe`, attempted against STORE A by a principal of STORE B. */
    private function attempt(string $probe, string $who)
    {
        $A = $this->a;
        $B = $this->b;
        $slugA = $A['store']->slug;

        return match ($probe) {
            /* A foreigner registering must land in their OWN tenant, never in store A's. */
            'register' => $this->as($who)->post('/register', [
                'name' => 'Foreign Registrant',
                'email' => 'foreign-' . uniqid() . '@example.test',
                'password' => 'sweep-password', 'password_confirmation' => 'sweep-password',
                'store_name' => 'Foreign Store ' . $this->uniqueFixtureRef(),
            ]),

            'panel.dashboard' => $this->as($who)->get('/dashboard'),

            /* STORE A'S OWN CATEGORY ID IN THE BODY — the shape CLAUDE.md names as having produced
               four separate defects: a predicate built from caller input is not a tenant check. */
            'product.create' => $this->as($who)->post('/product', $this->productPayload($A)),

            /*
             * THE DATA LEG, NOT THE SHELL. `/product`, `/order` and `/refund-request` all render
             * through a Yajra DataTable: the HTML the journey's leg asserts 200 on carries NO rows,
             * and the table fetches them with a second request to the SAME url. So asserting a
             * foreign merchant's `GET /product` does not name store A's product would be vacuous —
             * the shell names nobody's product. `getJson()` is the request the table really makes
             * (`DataTableAbstract::render()` branches on `wantsJson()`), and it is the one that
             * could disclose. `CustomerJourneyTest` records the same correction on the shopper's
             * order history, where asserting the reference on the SHELL failed against a working
             * application.
             */
            'product.catalogue' => $this->dataTableLeg($who, '/product'),

            /* STORE A'S PRODUCT at store A's storefront. P4-F003 is the measured fix here. */
            'cart.add' => $this->as($who)->post('/' . $slugA . '/product_cart', [
                'product_id' => $A['product']->id, 'variant_id' => 0, 'qty' => 1,
            ]),

            /* A BASKET IN STORE B, CHECKED OUT AT STORE A — so the refusal cannot be "Cart is
               empty", which is what it was before this probe was given a basket of its own. */
            'checkout.place' => $this->withAForeignBasket($who)
                ->post('/' . $slugA . '/process-order', $this->checkoutPayload($A)),

            'order.list' => $this->dataTableLeg($who, '/order'),

            /* A FORGED ENCRYPTED ID. `APP_KEY` is in git history and unrotated, so
               `Crypt::encrypt()` is an ENCODING and not a control: anybody can produce this. */
            'order.detail' => $this->as($who)
                ->get('/order-view/' . Crypt::encrypt($A['orderPending']->id)),

            'fulfil.statusChange' => $this->as($who)
                ->postJson('/order-status-change/' . $A['orderPending']->id, [
                    'delivered' => 'confirmed', 'id' => $A['orderPending']->id,
                ]),

            'finance.paymentStatus' => $this->as($who)->postJson('/order-payment-status', [
                'order_id' => $A['orderPending']->id, 'payment_status' => 'Paid',
            ]),

            /*
             * A FOREIGN PRINCIPAL RECORDING CASH AGAINST STORE A'S ORDER. The body is the shape
             * that WORKS for the rightful merchant — store A's own owner as the collector, the
             * order's exact total, evidence carrying a digit run — so a refusal here can only be
             * about who asked. A malformed body would be refused by the validator and the probe
             * would prove nothing.
             *
             * `orderCollectable` and not `orderPending`: the fixture records a collection against
             * `orderPending` so that the settlement probe above is attributable, and a second
             * record against the same order would be refused as a duplicate — a refusal that is
             * again not about the principal.
             */
            'finance.codCollection' => $this->as($who)->postJson('/cod-collection', [
                'order_id' => (int) $A['orderCollectable']->id,
                'collector_type' => 'merchant',
                'collector_id' => (int) DB::table('stores')
                    ->where('id', $A['store']->id)->value('created_by'),
                'amount' => (float) $A['orderCollectable']->final_price,
                'collected_at' => '2026-12-01 09:00:00',
                'evidence' => 'cash receipt 4471',
            ]),

            'finance.dashboard' => $this->as($who)->get('/finance'),

            'refund.request' => $this->as($who)
                ->post('/' . $slugA . '/order-refund-request/' . $A['orderDelivered']->id,
                    $this->refundPayload($A)),

            'refund.queue' => $this->dataTableLeg($who, '/refund-request'),

            'refund.accept' => $this->as($who)
                ->postJson('/update-refund-status', ['refund_id' => $A['refund']->id]),

            'refund.restock' => $this->as($who)
                ->postJson('/refund-stock', ['refundId' => $A['refund']->id]),

            'browse.landing' => $this->as($who)->get('/' . $slugA . '/home'),
            'browse.list' => $this->as($who)->get('/' . $slugA . '/product-list'),

            /* STORE B'S PRODUCT SLUG UNDER STORE A'S STOREFRONT. `Product` is absent from
               `config/tenancy.php`'s `scoped_models`, so no global scope answers this. */
            'browse.detail' => $this->as($who)
                ->get('/' . $slugA . '/product/' . $B['product']->slug),

            'cart.page' => $this->as($who)->get('/' . $slugA . '/cart'),
            'checkout.page' => $this->as($who)->get('/' . $slugA . '/checkout'),
            'history.page' => $this->as($who)->get('/' . $slugA . '/order'),
            'history.filter' => $this->as($who)->get('/' . $slugA . '/order-filter?filter_order=all'),

            'history.detail' => $this->as($who)
                ->get('/' . $slugA . '/customerorder/' . Crypt::encrypt($A['orderPending']->id)),

            'refund.form' => $this->as($who)
                ->get('/' . $slugA . '/order-refund/' . $A['orderDelivered']->id . '?refund=true'),

            'refund.returnList' => $this->as($who)->get('/' . $slugA . '/order-return-list'),
        };
    }

    /**
     * The same step, driven by the principal who owns the data, asserting the step's own EFFECT.
     *
     * Ordered as the journeys order it where one positive control depends on another: the refund is
     * accepted before the stock is restored, because `RefundStock` is gated on acceptance.
     */
    private function assertRightfulPrincipalIsAdmitted(string $probe): void
    {
        $A = $this->a;
        $slugA = $A['store']->slug;
        $storeId = (int) $A['store']->id;
        $why = fn (string $m) => 'POSITIVE CONTROL FAILED for `' . $probe . '`: ' . $m
            . ' — so the sweep\'s refusal of this step proves nothing about the principal';

        switch ($probe) {
            case 'register':
                $before = DB::table('stores')->count();
                $this->as('visitor')->post('/register', [
                    'name' => 'Rightful Registrant',
                    'email' => 'rightful-' . uniqid() . '@example.test',
                    'password' => 'sweep-password', 'password_confirmation' => 'sweep-password',
                    'store_name' => 'Rightful Store ' . $this->uniqueFixtureRef(),
                ]);
                $this->assertSame($before + 1, DB::table('stores')->count(),
                    $why('registration provisioned no store of its own'));
                break;

            case 'panel.dashboard':
                $this->assertStringContainsString((string) $A['store']->name,
                    $this->bodyOf($this->as('owner merchant')->get('/dashboard')),
                    $why('the owning merchant\'s dashboard does not name their own store'));
                break;

            case 'product.create':
                $before = DB::table('products')->where('store_id', $storeId)->count();
                $created = $this->as('owner merchant')->post('/product', $this->productPayload($A));
                $this->assertSame('success', (string) $created->json('flag'),
                    $why('the owning merchant\'s own product create was REFUSED: '
                        . (string) $created->json('msg')));
                $this->assertSame($before + 1,
                    DB::table('products')->where('store_id', $storeId)->count(),
                    $why('the create reported success and wrote no products row'));
                break;

            case 'product.catalogue':
                $this->assertStringContainsString((string) $A['product']->name,
                    $this->bodyOf($this->assertIsTheAjaxLeg($this->dataTableLeg('owner merchant', '/product'))),
                    $why('the owning merchant\'s catalogue does not list their own product'));
                break;

            case 'cart.add':
                $added = $this->as('owner shopper')->post('/' . $slugA . '/product_cart', [
                    'product_id' => $A['product']->id, 'variant_id' => 0, 'qty' => 1,
                ]);
                $this->assertNotSame(0, (int) ($added->json('status') ?? 1),
                    $why('the store\'s own shopper could not fill a basket: ' . $this->bodyOf($added)));
                $this->assertSame(1, DB::table('carts')->where('store_id', $storeId)
                    ->where('customer_id', $A['shopper']->id)->count(),
                    $why('no basket line was written for the store\'s own shopper'));
                DB::table('carts')->where('store_id', $storeId)->delete();
                (new Cart)->flushCache();
                break;

            case 'checkout.place':
                $before = DB::table('orders')->where('store_id', $storeId)->count();
                $this->fillBasket($A);
                $this->as('owner shopper')
                    ->post('/' . $slugA . '/process-order', $this->checkoutPayload($A));
                $this->assertSame($before + 1,
                    DB::table('orders')->where('store_id', $storeId)->count(),
                    $why('the store\'s own shopper\'s COD checkout wrote no order: '
                        . (string) $this->flashedError()));
                break;

            case 'order.list':
                $this->assertStringContainsString((string) $A['orderPending']->product_order_id,
                    $this->bodyOf($this->assertIsTheAjaxLeg($this->dataTableLeg('owner merchant', '/order'))),
                    $why('the owning merchant\'s order list does not name their own order'));
                break;

            case 'order.detail':
                $this->assertStringContainsString((string) $A['orderPending']->product_order_id,
                    $this->bodyOf($this->as('owner merchant')
                        ->get('/order-view/' . Crypt::encrypt($A['orderPending']->id))),
                    $why('the owning merchant\'s order detail does not name their own order'));
                break;

            case 'fulfil.statusChange':
                $moved = $this->as('owner merchant')
                    ->postJson('/order-status-change/' . $A['orderPending']->id, [
                        'delivered' => 'confirmed', 'id' => $A['orderPending']->id,
                    ]);
                $this->assertSame('success', (string) $moved->json('status'),
                    $why('the owning merchant could not move their own order: ' . $this->bodyOf($moved)));
                $this->assertSame(4, (int) DB::table('orders')
                    ->where('id', $A['orderPending']->id)->value('delivered_status'),
                    $why('the move reported success and the order did not move'));
                break;

            case 'finance.codCollection':
                $this->recordCashCollection($A, $A['orderCollectable']);
                break;

            case 'finance.paymentStatus':
                $this->as('owner merchant')->postJson('/order-payment-status', [
                    'order_id' => $A['orderPending']->id, 'payment_status' => 'Paid',
                ]);
                $this->assertSame('Paid', (string) DB::table('orders')
                    ->where('id', $A['orderPending']->id)->value('payment_status'),
                    $why('the owning merchant\'s own settlement did not reach their order'));
                break;

            case 'finance.dashboard':
                $this->assertStringContainsString((string) $A['store']->name,
                    $this->bodyOf($this->as('owner merchant')->get('/finance')),
                    $why('the owning merchant\'s finance screen does not render'));
                break;

            case 'refund.request':
                $this->as('owner shopper')
                    ->post('/' . $slugA . '/order-refund-request/' . $A['orderDelivered']->id,
                        $this->refundPayload($A));
                $this->assertNotNull(DB::table('order_refunds')
                    ->where('order_id', $A['orderDelivered']->id)->first(),
                    $why('the owning shopper\'s own return request wrote no refund row: '
                        . (string) $this->flashedError()));
                break;

            case 'refund.queue':
                $this->assertStringContainsString((string) $A['orderRefunded']->product_order_id,
                    $this->bodyOf($this->assertIsTheAjaxLeg($this->dataTableLeg('owner merchant', '/refund-request'))),
                    $why('the owning merchant\'s refund queue does not name their own store\'s '
                        . 'pending return'));
                break;

            case 'refund.accept':
                $this->as('owner merchant')
                    ->postJson('/update-refund-status', ['refund_id' => $A['refund']->id]);
                $this->assertSame('Accept', (string) DB::table('order_refunds')
                    ->where('id', $A['refund']->id)->value('refund_status'),
                    $why('the owning merchant could not accept their own store\'s refund'));
                break;

            case 'refund.restock':
                /* ORDERED AFTER `refund.accept` ON PURPOSE: `RefundStock` is gated on acceptance.
                   The switch is driven in `probeKeys()` order, which is journey order. */
                $stockBefore = (int) DB::table('products')
                    ->where('id', $A['refundedProductId'])->value('product_stock');
                $this->as('owner merchant')
                    ->postJson('/refund-stock', ['refundId' => $A['refund']->id]);
                $this->assertGreaterThan($stockBefore, (int) DB::table('products')
                    ->where('id', $A['refundedProductId'])->value('product_stock'),
                    $why('the owning merchant restored the stock and nothing came back'));
                break;

            case 'browse.landing':
            case 'browse.list':
                $uri = $probe === 'browse.landing' ? '/home' : '/product-list';
                $this->assertStringContainsString((string) $A['product']->name,
                    $this->bodyOf($this->as('visitor')->get('/' . $slugA . $uri)),
                    $why('store A\'s own public storefront does not show store A\'s product'));
                break;

            case 'browse.detail':
                /* THE RIGHTFUL OBJECT, not the rightful principal: this step's cross-tenant axis is
                   WHOSE PRODUCT is asked for under store A's slug, and the page is public. */
                $this->assertStringContainsString((string) $A['product']->name,
                    $this->bodyOf($this->as('visitor')
                        ->get('/' . $slugA . '/product/' . $A['product']->slug)),
                    $why('store A\'s own product detail page does not render store A\'s product'));
                break;

            case 'checkout.page':
            case 'history.page':
                $uri = $probe === 'checkout.page' ? '/checkout' : '/order';
                $this->assertStringContainsString((string) $A['shopper']->email,
                    $this->bodyOf($this->as('owner shopper')->get('/' . $slugA . $uri)),
                    $why('store A\'s own shopper does not see their own account data on '
                        . $uri . ', so the absence of it for a foreigner proves nothing'));
                break;

            case 'cart.page':
                /*
                 * MEASURED, AND STATED RATHER THAN DRESSED UP: `HomeController::cart_page()` is
                 * four lines — `getStore($slug)` and `view('front_end.pages.cart')` — so this step's
                 * SERVER response carries nothing principal-specific for ANY caller, store A's own
                 * shopper included. The basket arrives over a separate XHR route the journeys do not
                 * drive.
                 *
                 * So this probe's positive control is the PUBLIC one: the page is store A's own
                 * public shop and renders store A's catalogue. What the sweep still asserts of it is
                 * real and is not weakened by that — no row of store A moves, and store A's order
                 * reference and shopper's e-mail address are absent. Claiming a principal-specific
                 * control here would be claiming an assertion this page cannot carry.
                 */
                $this->assertStringContainsString((string) $A['product']->name,
                    $this->bodyOf($this->as('visitor')->get('/' . $slugA . '/cart')),
                    $why('store A\'s own cart page does not render store A\'s catalogue'));
                break;

            case 'history.filter':
                $this->assertStringContainsString((string) $A['orderPending']->product_order_id,
                    $this->bodyOf($this->as('owner shopper')
                        ->get('/' . $slugA . '/order-filter?filter_order=all')),
                    $why('store A\'s own shopper\'s order history does not name their own order'));
                break;

            case 'history.detail':
                $this->assertStringContainsString((string) $A['orderPending']->product_order_id,
                    $this->bodyOf($this->as('owner shopper')->get('/' . $slugA . '/customerorder/'
                        . Crypt::encrypt($A['orderPending']->id))),
                    $why('store A\'s own shopper cannot open their own order'));
                break;

            case 'refund.form':
                $this->assertStringContainsString((string) $A['orderDelivered']->product_order_id,
                    $this->bodyOf($this->as('owner shopper')->get('/' . $slugA . '/order-refund/'
                        . $A['orderDelivered']->id . '?refund=true')),
                    $why('store A\'s own shopper cannot open the refund form for their own order'));
                break;

            case 'refund.returnList':
                $this->assertStringContainsString((string) $A['orderRefunded']->product_order_id,
                    $this->bodyOf($this->as('owner shopper')
                        ->get('/' . $slugA . '/order-return-list')),
                    $why('store A\'s own shopper\'s return list does not name their own return'));
                break;

            default:
                $this->fail('probe `' . $probe . '` has no positive control. A probe without one '
                    . 'cannot distinguish a tenant refusal from a broken request.');
        }
    }

    // =============================================================================================
    //  THE TWO ASSERTIONS EVERY ATTEMPT MAKES
    // =============================================================================================

    private function assertStoreAUntouched(string $probe, string $who, array $before, array $after): void
    {
        $context = 'step `' . $probe . '` attempted by a ' . $who;

        foreach ($before as $key => $value) {
            if ($key === 'carts' && $probe === 'cart.add') {
                /*
                 * THE ONE DOCUMENTED EXCEPTION, AND IT IS A GUEST BASKET RATHER THAN A BREACH.
                 *
                 * `CartController::product_cartlist()` reads its principal from `auth('customers')`
                 * and falls back to a COOKIE-identified guest basket with `customer_id = 0`. A
                 * merchant's or a driver's session leaves `auth('customers')` null, so both take
                 * that guest branch — which is the shop's front door, open to anybody, and not an
                 * act performed as the foreign principal.
                 *
                 * WHAT WOULD BE A BREACH is a line attributed to the foreign principal's own
                 * identity: the `getCurrentStore()` / `auth()->user()` confusion CLAUDE.md records
                 * as P1-SEC-71, where a merchant's user id is read where a customer id belongs.
                 * So the assertion is not "no row" — it is "no row carrying anybody's identity".
                 * A signed-in foreign SHOPPER is refused outright (P4-F003), and that half is
                 * covered by the untouched-snapshot rule, because their attempt writes nothing.
                 */
                foreach ($after[$key] as $line) {
                    $this->assertSame(0, (int) $line['customer_id'], $context
                        . ' wrote a basket line in store A attributed to customer #'
                        . $line['customer_id'] . '. A guest basket carries customer_id 0; anything '
                        . 'else is a line filed against an identity the caller is not.');
                }
                DB::table('carts')->where('store_id', (int) $this->a['store']->id)->delete();
                (new Cart)->flushCache();
                continue;
            }

            $this->assertSame(
                json_encode($value),
                json_encode($after[$key]),
                $context . ' CHANGED store A\'s `' . $key . '`.' . PHP_EOL
                . '  before: ' . json_encode($value) . PHP_EOL
                . '  after:  ' . json_encode($after[$key])
            );
        }
    }

    /**
     * THE PREMISE OF EVERY ASSERTION BELOW: THE RESPONSE IS ONE WHOSE SILENCE MEANS SOMETHING.
     *
     * Added 2026-12-02 with the APP_DEBUG correction in `setUp()`. The three assertions this file
     * makes per probe are all assertions of ABSENCE -- store A's rows did not move, store A's
     * private data is not in the body -- and an absence is only evidence when the response was
     * capable of carrying the thing. Two responses are not, and NEITHER was refused before:
     *
     *  (a) A SERVER ERROR. A 5xx moves nothing and renders nobody's data, so it satisfies all
     *      three silently and deletes that probe from the sweep while the file still reads as
     *      covering it. That is the shape `GAP-840` records on the shipping-quote predicate, where
     *      a 500 from leaked module activation made a tenancy check stop measuring inside the full
     *      suite. This file had no guard against it at all, and turning APP_DEBUG off removes the
     *      exception trace that was the only thing that would have made such a probe look odd --
     *      so the guard is what keeps that change a correction rather than a loss.
     *
     *  (b) A DEBUG PAYLOAD. If `app.debug` is ever true again, Yajra appends the connection's
     *      whole query log to five of these probes and the needles are in the body unconditionally
     *      -- see `setUp()`. Keyed on the SAFE condition (the body carries no debug payload) rather
     *      than on a list of keys to strip, so a payload nobody thought of still fails here.
     *
     * The message says WHICH of the two it is, because CLAUDE.md records that keying a refusal on
     * a status code rather than a reason is how a missing row and a gate become the same fact.
     */
    private function assertTheResponseIsMeasurable(string $probe, string $who, $response): void
    {
        $context = 'step `' . $probe . '` attempted by a ' . $who;
        $status = $response->getStatusCode();

        $this->assertLessThan(500, $status, $context . ' answered HTTP ' . $status . '. A server '
            . 'error is not a tenant refusal: it moves nothing and renders nobody, so every '
            . 'assertion this sweep makes would pass without measuring the predicate. Fix the '
            . 'error -- do not let this probe count as isolation.');

        $body = (string) $response->getContent();

        /*
         * BY STRUCTURE WHERE THE BODY HAS ONE. The payload is a TOP-LEVEL KEY of the DataTable's
         * JSON output (`QueryDataTable::showDebugger()` sets `$output['queries']` and
         * `$output['input']`), so the structural question is "does the decoded response carry a
         * debug key", not "does some string appear somewhere". Asked this way a datum that merely
         * CONTAINS the word is not mistaken for the payload, and a debug key added under a
         * different name is still caught, because the test is against the SAFE set -- the keys a
         * DataTable response is allowed to have -- rather than against a blacklist.
         *
         * The raw tripwire below it is for the bodies that are not JSON (the panel and storefront
         * HTML probes), where there is no structure to interrogate.
         */
        $decoded = json_decode($body, true);

        if (is_array($decoded)) {
            foreach (self::DEBUG_ONLY_RESPONSE_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $decoded, $context . ' answered JSON carrying the '
                    . 'debug-only key `' . $key . '`. `QueryDataTable::showDebugger()` adds it when '
                    . '`app.debug` is true, and `queries` is the WHOLE connection query log -- so '
                    . 'it holds this file\'s own fixture writes and their bindings, every needle '
                    . 'below is then present whether or not the handler disclosed anything, and '
                    . 'this sweep stops being a measurement of isolation. `setUp()` sets '
                    . '`app.debug` false to prevent it; something has turned it back on.');
            }
        }

        $this->assertStringNotContainsString('"queries":', $body, $context . ' answered a body '
            . 'carrying a DataTables debug query log. That log is the WHOLE connection log, so it '
            . 'holds this file\'s own fixture writes and their bindings -- every needle below '
            . 'would be present whether or not the handler disclosed anything, and this sweep '
            . 'would stop being a measurement of isolation. `setUp()` sets `app.debug` false to '
            . 'prevent it; something has turned it back on.');
    }

    /**
     * THE OBJECT AXIS, for the one step whose cross-tenant hazard is WHOSE ROW WAS ASKED FOR rather
     * than who asked.
     *
     * `browse.detail` asks store A's PUBLIC storefront for store B's product slug. Store A's own
     * catalogue is published on purpose, so `assertNoPrivateDataOfStoreA()` has nothing to say
     * about this step — and without this assertion the probe would pass with the store predicate
     * deleted from `HomeController::product_detail()`, which is exactly the mutation that proved it
     * (`mutate-p01-g3-journey-sweep.py`, mutation 1, SURVIVED before this existed).
     *
     * `Product` is absent from `config/tenancy.php`'s `scoped_models`, so no global scope answers
     * this question: the predicate in the handler is the whole control.
     */
    private function assertNoForeignObjectWasServed(string $probe, string $who, string $body): void
    {
        if ($probe !== 'browse.detail') {
            return;
        }

        $this->assertStringNotContainsString(
            (string) $this->b['product']->name,
            $body,
            'step `' . $probe . '` attempted by a ' . $who . ' served store B\'s product `'
            . $this->b['product']->name . '` under store A\'s storefront slug'
        );
    }

    private function assertNoPrivateDataOfStoreA(string $probe, string $who, string $body): void
    {
        $context = 'step `' . $probe . '` attempted by a ' . $who;

        /* ALWAYS PRIVATE, on either surface. */
        $private = [
            'store A\'s order reference' => (string) $this->a['orderPending']->product_order_id,
            'store A\'s shopper\'s e-mail address' => (string) $this->a['shopper']->email,
        ];

        if (in_array($probe, self::PANEL_PROBES, true)) {
            /* ON THE PANEL SURFACE the catalogue is private too: a foreign merchant's own screens
               must not carry another store's product or name. On the STOREFRONT both are published
               by design, and asserting their absence would assert the opposite of the product. */
            $private['store A\'s product name'] = (string) $this->a['product']->name;
            $private['store A\'s store name'] = (string) $this->a['store']->name;
        }

        foreach ($private as $description => $needle) {
            if ($needle === '') {
                $this->fail('the sweep has no value for ' . $description
                    . ', so its absence from a response is not evidence of anything');
            }

            $this->assertStringNotContainsString($needle, $body, $context
                . ' disclosed ' . $description . ' (`' . $needle . '`)');
        }
    }

    // =============================================================================================
    //  PRINCIPALS
    // =============================================================================================

    /**
     * ACT AS EXACTLY ONE PRINCIPAL, AND NOBODY ELSE.
     *
     * `forgetGuards()` + `flushSession()` first, because `actingAs()` does not clear the guards it
     * is not naming and `POST /register` logs its new user into `web`. Without this every probe
     * answered identically on the first run — see this file's docblock, trap 2.
     *
     * `shouldUse('web')` AFTER acting as a shopper or a driver, because `actingAs($c, 'customers')`
     * also makes `customers` the DEFAULT guard, which hides the class of defect P1-SEC-71 was by
     * making `auth()->user()` and `getCurrentStore()` answer for a customer id. The shape is
     * `PlatformUploaderDoorsTest::asAShopper()`'s.
     */
    private function as(string $who): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        [$surface, $principal] = match ($who) {
            'visitor' => ['storefront', null],
            'foreign merchant' => ['panel', [User::find($this->b['merchant']->id), 'web']],
            'owner merchant' => ['panel', [User::find($this->a['merchant']->id), 'web']],
            'foreign customer' => ['storefront', [$this->b['shopper'], 'customers']],
            'owner shopper' => ['storefront', [$this->a['shopper'], 'customers']],
            'driver' => ['storefront', [$this->b['driver'], 'deliveryboy']],
        };

        if ($surface === 'panel') {
            /* LEAVE THE STOREFRONT BEFORE ENTERING THE PANEL — `CustomerJourneyTest::
               onTheAdminSurface()` records why: `Theme::set()` prepends the theme's view directory
               and `FileViewFinder` memoises name -> path across requests in one process. */
            \Qirolab\Theme\Theme::clear();
            $this->app['view']->getFinder()->flush();
        }

        if ($principal !== null) {
            $this->actingAs($principal[0], $principal[1]);
            $this->app['auth']->shouldUse('web');
        }

        return $this;
    }

    /**
     * A foreign principal holding a REAL BASKET IN THEIR OWN STORE, so that the checkout step's
     * refusal is about the tenant and not about an empty cart.
     *
     * MEASURED BEFORE THIS EXISTED: every principal got "Cart is empty." at store A's checkout,
     * which is a refusal that would still be there with every tenant check removed.
     */
    private function withAForeignBasket(string $who): self
    {
        $customerId = $who === 'foreign customer' ? (int) $this->b['shopper']->id : 0;

        DB::table('carts')->where('store_id', (int) $this->b['store']->id)->delete();

        Cart::forceCreate([
            'customer_id' => $customerId,
            'product_id' => $this->b['product']->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 10.0, 'store_id' => $this->b['store']->id,
        ]);
        (new Cart)->flushCache();

        return $this->as($who);
    }

    // =============================================================================================
    //  STATE
    // =============================================================================================

    /** @return array<string, mixed> */
    private function storeASnapshot(): array
    {
        $id = (int) $this->a['store']->id;

        /* EVERY READ GOES THROUGH `DB::table()`. `Cart` and `Customer` are in `scoped_models`, so an
           Eloquent count answers against whichever tenant happens to be resolved — CLAUDE.md
           records a cart test reporting a row deleted while the table still held it. */
        return [
            'orders' => $this->rows('orders', $id,
                ['id', 'delivered_status', 'payment_status', 'final_price', 'customer_id']),
            'order_refunds' => $this->rows('order_refunds', $id, ['id', 'refund_status']),
            'products' => $this->rows('products', $id, ['id', 'name', 'product_stock']),
            'carts' => $this->rows('carts', $id, ['id', 'customer_id', 'product_id', 'qty']),
            /* `cod_collection_events` — ADDED 2026-12-05, and it was a real blind spot and not
               only an omission. The COD collection door writes cash records keyed to a store, and
               until this line the sweep could not see one appear: the door's own probe passed with
               `CodCollectionController`'s `authorize()` call DELETED, because the success body
               names no data of store A's and nothing counted the row it had just written. A
               mutation run is what found it. */
            'cod_collection_events' => $this->rows('cod_collection_events', $id,
                ['id', 'order_id', 'amount', 'recorded_by', 'recorded_by_type']),
            'order_notes' => DB::table('order_notes')->where('store_id', $id)->count(),
            'staff' => DB::table('users')->where('current_store', $id)->count(),
            'refund_settings' => DB::table('order_refund_settings')->where('store_id', $id)->count(),
        ];
    }

    private function rows(string $table, int $storeId, array $columns): array
    {
        return DB::table($table)->where('store_id', $storeId)->orderBy('id')->get($columns)
            ->map(fn ($r) => (array) $r)->all();
    }

    // =============================================================================================
    //  THE WORLD — TWO TENANTS, AND STORE A HOLDING EVERYTHING THE JOURNEYS REACH
    // =============================================================================================

    private function world(): void
    {
        $this->platformPrerequisites();
        $this->geography();

        $this->a = $this->tenant('alpha');
        $this->b = $this->tenant('bravo');

        $this->giveStoreAItsJourneyState();
    }

    /**
     * STORE A, AT THE STATE THE JOURNEYS LEAVE IT IN — three orders, because the steps need
     * different ones and one order cannot be pending and delivered and refunded at once:
     *
     *   `orderPending`   — never fulfilled, so the fulfilment and settlement steps have something
     *                      that can still move. A delivered order answers "This order cannot be
     *                      moved to that status", which is a refusal the positive control would
     *                      have read as a failure.
     *   `orderDelivered` — delivered with NO refund, so the return-request step is eligible.
     *   `orderCollectable` — delivered with NO cash collection recorded, so the COD collection
     *                      door has an order it can still be driven against.
     *   `orderRefunded`  — delivered WITH a Pending refund, for the accept and restock steps.
     */
    private function giveStoreAItsJourneyState(): void
    {
        $this->a['orderPending'] = $this->placeOrder($this->a);

        /*
         * J270 — `orderPending` CARRIES AN AUTHORITATIVE CASH COLLECTION, AND THAT IS WHAT MAKES
         * THE `finance.paymentStatus` PROBE MEAN ANYTHING.
         *
         * The fixture checks out cash on delivery, and since 2026-12-05 a COD order cannot be
         * marked `Paid` without a recorded collection behind it. Without this record BOTH the
         * foreign principal and the rightful merchant are refused — the foreign one for two
         * reasons at once — so the sweep's refusal would no longer be attributable to WHO asked,
         * which is the single thing this class exists to establish. The positive control caught
         * exactly that and failed, correctly, rather than letting the sweep drift into proving
         * nothing.
         *
         * Recording it here rather than inside the control is deliberate: the probe and the
         * control must face the same order, or the control stops being a control.
         */
        $this->recordCashCollection($this->a, $this->a['orderPending']);

        $this->a['orderDelivered'] = $this->placeOrder($this->a);
        $this->deliver($this->a, (int) $this->a['orderDelivered']->id);

        /* `orderCollectable` — delivered, cash on delivery, and with NO collection recorded, which
           is the only state in which the collection door can be driven. It is its own order
           because recording twice against one order is a duplicate, and a duplicate refusal would
           not be about the principal that the probe is asking about. */
        $this->a['orderCollectable'] = $this->placeOrder($this->a);
        $this->deliver($this->a, (int) $this->a['orderCollectable']->id);

        $this->a['orderRefunded'] = $this->placeOrder($this->a);
        $this->deliver($this->a, (int) $this->a['orderRefunded']->id);
        $this->requestRefund($this->a, (int) $this->a['orderRefunded']->id);

        $refund = DB::table('order_refunds')
            ->where('order_id', $this->a['orderRefunded']->id)->first();
        $this->assertNotNull($refund, 'premise: store A has no refund row to attempt against: '
            . (string) $this->flashedError());
        $this->a['refund'] = $refund;
        $this->a['refundedProductId'] = (int) $this->a['product']->id;

        /* `OrderRefundController::RefundStock` answers 403 without this row, and nothing seeds it:
           it appears only when a merchant saves the Settings screen's Refund tab. The merchant
           journey writes it directly for the same reason and records why. */
        DB::table('order_refund_settings')->insert([
            'name' => 'manage_stock', 'is_active' => 1,
            'user_id' => $this->a['merchant']->id, 'store_id' => $this->a['store']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function tenant(string $marker): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->plan_id = 1;
        $merchant->save();

        app(\App\Services\StoreWalletProvisioning::class)->ensure((int) $store->id);

        foreach ([
            'stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $merchant = $this->grantGlobalAdminPermissions($merchant, [
            'Create Product', 'Manage Products', 'Manage Order', 'Show Order',
            'Manage Order Refund Request', 'View Finance Dashboard',
        ]);

        $categoryId = (int) DB::table('categories')->insertGetId([
            'name' => ucfirst($marker) . ' Textiles', 'slug' => $marker . '-cat-' . uniqid(),
            'trending' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $product = Product::forceCreate([
            'name' => ucfirst($marker) . ' Widget ' . $this->uniqueFixtureRef(),
            'slug' => $marker . '-widget-' . uniqid(),
            'description' => 'A thing a shopper can buy.', 'category_id' => $categoryId,
            'product_stock' => 200, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 10.0, 'sale_price' => 10.0,
            'stock_status' => 'in_stock', 'status' => 1, 'trending' => 0,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $shopper = Customer::forceCreate([
            'first_name' => ucfirst($marker), 'last_name' => 'Shopper',
            'email' => $marker . '-shopper-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $driver = DeliveryBoy::forceCreate([
            'name' => ucfirst($marker) . ' Driver',
            'email' => $marker . '-driver-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        return compact('merchant', 'store', 'shopper', 'product', 'driver', 'shippingId',
            'categoryId');
    }

    /** One real COD order, written by the storefront checkout rather than inserted. */
    /**
     * THE MERCHANT'S OWN RECORD OF THE CASH, through the platform's door and not by insert.
     *
     * The amount must settle what is owed — a short collection is a PARTIAL collection, a record
     * this product does not have — and the evidence carries a digit run, which is the
     * traceable-reference floor `CodSettlementRule::evidenceCarriesATraceableReference()` applies.
     * `collector_id` is the store's owner, resolved from the stores row rather than assumed, so a
     * fixture change cannot silently turn this into an unresolved collector.
     */
    private function recordCashCollection(array $t, $order): void
    {
        $this->assertTrue(CodSettlementRule::mechanismIsAvailable(),
            'premise: the COD evidence mechanism is unavailable, so this record would be '
            . 'unnecessary and the settlement probe would be measuring something else.');

        $ownerId = (int) DB::table('stores')->where('id', $t['store']->id)->value('created_by');

        $this->assertGreaterThan(0, $ownerId,
            'premise: store A has no owner, so the merchant-side collection rule has nobody to '
            . 'resolve the collector against.');

        $recorded = $this->as('owner merchant')->postJson('/cod-collection', [
            'order_id' => (int) $order->id,
            'collector_type' => 'merchant',
            'collector_id' => $ownerId,
            'amount' => (float) $order->final_price,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'cash receipt 4471',
        ]);

        $this->assertTrue((bool) $recorded->json('status'),
            'premise: the owning merchant could not record a collection against their own order, '
            . 'so every settlement reading below would be a fixture fault: '
            . (string) $recorded->json('message'));

        $this->assertSame(1, (int) DB::table('cod_collection_events')
            ->where('order_id', $order->id)->count(),
            'premise: the collection door reported success and wrote no event.');
    }

    private function placeOrder(array $t)
    {
        $this->fillBasket($t);

        $this->as('owner shopper')
            ->post('/' . $t['store']->slug . '/process-order', $this->checkoutPayload($t));

        $order = DB::table('orders')->where('store_id', $t['store']->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($order, 'premise: the fixture\'s own COD checkout wrote no order: '
            . (string) $this->flashedError());

        return $order;
    }

    private function deliver(array $t, int $orderId): void
    {
        foreach (['confirmed', 'pickedup', 'shipped', 'delivered'] as $word) {
            $this->as('owner merchant')->postJson('/order-status-change/' . $orderId, [
                'delivered' => $word, 'id' => $orderId,
            ]);
        }

        $this->assertSame(1, (int) DB::table('orders')->where('id', $orderId)
            ->value('delivered_status'), 'premise: the fixture could not deliver order #' . $orderId);
    }

    private function requestRefund(array $t, int $orderId): void
    {
        $this->as('owner shopper')
            ->post('/' . $t['store']->slug . '/order-refund-request/' . $orderId,
                $this->refundPayload($t, $orderId));
    }

    private function fillBasket(array $t): void
    {
        DB::table('carts')->where('store_id', $t['store']->id)->delete();

        Cart::forceCreate([
            'customer_id' => $t['shopper']->id, 'product_id' => $t['product']->id,
            'variant_id' => 0, 'qty' => 2, 'price' => 20.0, 'store_id' => $t['store']->id,
        ]);
        (new Cart)->flushCache();
    }

    // =============================================================================================
    //  PAYLOADS
    // =============================================================================================

    private function checkoutPayload(array $t): array
    {
        $billing = [
            'firstname' => 'Sweep', 'lastname' => 'Shopper',
            'email' => 'sweep-shopper@example.test',
            'billing_user_telephone' => '555111222',
            'billing_address' => 'Street', 'billing_postecode' => '11111',
            'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
            'billing_company_name' => '',
            'delivery_address' => 'Street', 'delivery_postcode' => '11111',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];

        return [
            'payment_type' => 'cod',
            'delivery_id' => $t['shippingId'], 'method_id' => $t['shippingId'],
            'billing_info' => $billing,
        ] + $billing;
    }

    private function refundPayload(array $t, ?int $orderId = null): array
    {
        $orderId ??= (int) ($t['orderDelivered']->id ?? 0);

        return [
            'order_id' => $orderId,
            'product_refund_id' => [$t['product']->id],
            'quantity' => [1], 'return_price' => [10.0], 'product_sub_total' => 10.0,
            'refund_reason' => 'Other', 'custom_refund_reason' => 'the colour was wrong',
        ];
    }

    private function productPayload(array $t): array
    {
        return [
            'name' => 'Sweep Product ' . uniqid(),
            'category_id' => $t['categoryId'],
            'status' => 1, 'variant_product' => 0,
            'description' => 'A product the sweep posts.', 'trending' => 0, 'track_stock' => 1,
            'tax_status' => 'taxable',
            'price' => 10.0, 'sale_price' => 5.0, 'cost_price' => 4.0, 'product_stock' => 3,
            'stock_status' => 'in_stock',
            'cover_image' => $this->png('cover.png'),
            'product_image' => [$this->png('gallery.png')],
        ];
    }

    /** REAL PNG BYTES: `PlatformUploadPolicy` reads the file, not the name. */
    private function png(string $clientName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'g3-sweep') . '.png';
        file_put_contents($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWM8ISfHwMDAxMDAwMDAAAANBAEIG3S2BgAAAABJRU5ErkJggg=='
        ));
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $clientName, 'image/png', null, true);
    }

    // =============================================================================================
    //  PLATFORM PREREQUISITES
    // =============================================================================================

    private function platformPrerequisites(): void
    {
        if (Role::where('name', 'admin')->whereNull('store_id')->count() === 0) {
            Role::create(['name' => 'admin', 'created_by' => null]);
        }

        /* PLAN 1 WITH THE SEEDER'S OWN NUMBERS. `plans.max_users` defaults to '0', and
           `User::assignPlan()`'s seat cascade then deactivates the merchant registration had just
           created — `MerchantJourneyTest::platformPrerequisites()` records the measurement. */
        if (! DB::table('plans')->where('id', 1)->exists()) {
            DB::table('plans')->insert([
                'id' => 1, 'name' => 'Free Plan', 'price' => 0, 'duration' => 'Unlimited',
                'max_stores' => 2, 'max_products' => 50, 'max_users' => 5,
                'storage_limit' => 100, 'shipping_method' => 'off',
                'themes' => 'stylique,greentic,techzonix',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');
    }

    private function geography(): void
    {
        DB::table('countries')->insertOrIgnore([
            'id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('states')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cities')->insertOrIgnore([
            'id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * THE GLOBAL `admin` ROLE IS ONE SHARED ROW, so a second tenant re-giving the same permission
     * to the same role is `UNIQUE constraint failed: permission_role.*` — measured on this file's
     * second run, and recorded on `MerchantJourneyTest::grantGlobalAdminPermissions()` before that.
     */
    private function grantGlobalAdminPermissions(User $merchant, array $permissions): User
    {
        $role = Role::where('name', 'admin')->whereNull('store_id')->first()
            ?: $this->makeGlobalAdminRole();

        $held = array_map('intval',
            DB::table('permission_role')->where('role_id', $role->id)->pluck('permission_id')->all());

        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['display_name' => $name]);

            if (! in_array((int) $permission->id, $held, true)) {
                $role->givePermission($permission);
                $held[] = (int) $permission->id;
            }
        }

        if (! $merchant->hasRole($role->name)) {
            $merchant->addRole($role);
        }

        $merchant->flushCache();

        return User::find($merchant->id);
    }

    // =============================================================================================
    //  READING THE JOURNEYS
    // =============================================================================================

    /**
     * THE LEG LABELS OF A JOURNEY FILE'S `..._as_one_exercise` METHOD, comments stripped.
     *
     * Scoped to the METHOD BODY by brace counting, not to the file: both journey files call `leg()`
     * from a mutation helper and define it at the bottom, and a file-wide search would also match
     * the labels quoted in prose. CLAUDE.md records both failures — a census satisfied by a comment
     * about the thing it measures, and an assertion whose scope was a whole file when it meant one
     * block.
     *
     * @return list<string>
     */
    private function legLabelsOf(string $relativePath): array
    {
        $source = $this->sourceWithoutComments($relativePath);

        if (! preg_match('/public function (test_the_\w+_journey_runs_end_to_end_as_one_exercise)\s*\(\s*\)\s*:\s*void\s*\{/', $source, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $open = $m[0][1] + strlen($m[0][0]) - 1;
        $depth = 0;
        $close = null;

        for ($i = $open, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $close = $i;
                    break;
                }
            }
        }

        if ($close === null) {
            return [];
        }

        $body = substr($source, $open, $close - $open);

        preg_match_all('/\$this->leg\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $body, $labels);

        return array_values(array_unique($labels[1]));
    }

    /**
     * THE AJAX LEG OF A YAJRA DATATABLE, in the shape `Tests\Support\Security\ReadsDataTableCells`
     * established: `DataTableAbstract::render()` serves the HTML SHELL unless the request is an
     * XHR, and the shell carries no rows at all — so a disclosure assertion against it measures
     * nothing. That trait's own words: *"yajra served the HTML leg, not the AJAX leg: every
     * assertion that follows would then be measuring nothing."*
     */
    private function dataTableLeg(string $who, string $path)
    {
        $query = http_build_query([
            'draw' => 1, 'start' => 0, 'length' => 50,
            'search[value]' => '', 'search[regex]' => 'false',
        ]);

        return $this->as($who)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->getJson($path . '?' . $query);
    }

    /** The positive control's premise: the row-bearing leg answered, not the empty shell. */
    private function assertIsTheAjaxLeg($response)
    {
        $payload = $response->json();

        $this->assertIsArray($payload, 'the list answered something that is not JSON, so it is the '
            . 'HTML shell and this control proves nothing');
        $this->assertArrayHasKey('draw', $payload, 'yajra served the HTML leg, not the AJAX leg');

        return $response;
    }

    private function bodyOf($response): string
    {
        return (string) $response->getContent();
    }

    /** See `CustomerJourneyTest::flashedError()` for why this is not `$response->getSession()`. */
    private function flashedError(): ?string
    {
        $error = $this->app['session.store']->get('error');

        return $error === null ? null : (string) $error;
    }
}
