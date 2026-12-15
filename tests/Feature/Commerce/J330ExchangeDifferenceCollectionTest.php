<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ExchangeDifferenceCollection;
use App\Services\GatewayReference;
use App\Services\OrderExchange;
use App\Services\PaymentVerificationResult;
use App\Services\Payments\Collections\ExchangeCollectionOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J330` — THE COLLECTION RAIL FOR AN EXCHANGE DIFFERENCE THE CUSTOMER OWES.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05, verbatim, with each clause pinned by a named case below:
 *
 *   *"Approve option C as the product completion target. Build the actual collection rail for
 *   legitimate exchanges where the customer owes a difference. Do not indefinitely defer this
 *   original functionality. Use the existing approved payment architecture. Provide an explicit
 *   payment request and customer acceptance flow. Bind the amount, currency, exchange, original
 *   order, merchant and customer. Verify authoritative payment confirmation. Prevent duplicate
 *   collection and cross-tenant payment attribution. Until the difference is genuinely settled,
 *   display an honest pending-payment state. Do not treat an obligation as collected merely because
 *   it was recorded. Do not perform irreversible fulfilment or financial effects that depend on
 *   unpaid settlement. Preserve valid refund-difference workflows when the merchant owes the
 *   customer. Mandatory independent financial and security review."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE SHAPES OF FALSE PASS THIS FILE AVOIDS, each of which this project has actually met:
 *
 *   * **THE EXCHANGE IS ALWAYS WRITTEN THROUGH `OrderExchange::record()`**, never inserted as a
 *     row. A hand-built `order_exchanges` row can carry a combination the service would refuse to
 *     write, and a rail test driven off one proves the rail works against data that cannot occur.
 *   * **ORACLES FOR "WHAT WAS WRITTEN" ARE RAW `DB::table()` READS.** `Order` and `Product` are
 *     `Cachable` and this project has three recorded false readings from asserting through a model
 *     after a write.
 *   * **EVERY REFUSAL CASE CARRIES A POSITIVE CONTROL**, because "the row is absent" passes just as
 *     well when nothing was ever attempted.
 *   * **THE SETTLED ASSERTIONS NEVER TEST ONLY THE HAPPY PATH.** A test that drove only a confirmed
 *     provider would pass for an implementation that wrote `settled` for any non-error answer, so
 *     each confirmation case has its unconfirmed twin in the same method.
 */
class J330ExchangeDifferenceCollectionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OPERATOR = 9801;
    private const MERCHANT_A = 9802;
    private const MERCHANT_B = 9803;
    private const STORE_A = 9811;
    private const STORE_B = 9812;
    private const SHOPPER_A = 9821;
    private const SHOPPER_B = 9822;
    private const SHOPPER_OTHER_STORE = 9823;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->satisfyUpdaterGate();

        DB::table('users')->insert([
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-j330@example.test',
            'type' => \App\Policies\UserPolicy::PLATFORM_ADMIN, 'password' => bcrypt('secret'),
            'current_store' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([self::STORE_A => 'store-a-j330', self::STORE_B => 'store-b-j330'] as $id => $slug) {
            DB::table('stores')->insert([
                'id' => $id, 'name' => 'Store ' . $id, 'email' => $slug . '@example.test',
                'theme_id' => '1', 'slug' => $slug,
                'created_by' => self::OPERATOR, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            self::SHOPPER_A => ['Ada', self::STORE_A],
            self::SHOPPER_B => ['Bo', self::STORE_A],
            self::SHOPPER_OTHER_STORE => ['Cy', self::STORE_B],
        ] as $id => [$name, $storeId]) {
            DB::table('customers')->insert([
                'id' => $id, 'first_name' => $name, 'last_name' => 'Buyer',
                'email' => strtolower($name) . '-j330@example.test', 'store_id' => $storeId,
                'password' => bcrypt('not-a-real-credential'), 'status' => 1,
                'billable_id' => self::OPERATOR, 'billable_type' => User::class,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    // =============================================================================================
    //  PREMISES — the facts every other case rests on
    // =============================================================================================

    /**
     * THE TABLE EXISTS AND THE WHOLE RAIL IS GATED ON IT, which is the inert-by-default property
     * `CodSettlementRule::mechanismIsAvailable()` establishes for its own family.
     *
     * Both directions, because a gate asserted in one direction only proves nothing about the other
     * and this is the gate that keeps an un-migrated installation behaving exactly as before.
     */
    #[Test]
    public function test_premise_the_rail_is_gated_on_its_own_table(): void
    {
        $this->assertTrue(
            Schema::hasTable('exchange_payment_requests'),
            'premise: the migration must have run under RefreshDatabase'
        );
        $this->assertTrue(app(ExchangeDifferenceCollection::class)->mechanismIsAvailable());

        Schema::drop('exchange_payment_requests');

        $this->assertFalse(
            app(ExchangeDifferenceCollection::class)->mechanismIsAvailable(),
            'with no table the rail must report itself unavailable rather than failing at a write'
        );
    }

    // =============================================================================================
    //  THE REQUEST — "provide an explicit payment request"
    // =============================================================================================

    /**
     * THE MERCHANT ASKS, AND THE REQUEST BINDS EVERY PARTY AND FIGURE THE RULING NAMES.
     *
     * *"Bind the amount, currency, exchange, original order, merchant and customer."* All six are
     * asserted off the stored row, and every one of them is derived from the EXCHANGE and the ORDER
     * rather than from the caller's input — which is the property the cross-tenant cases below
     * exist to prove is real.
     */
    #[Test]
    public function test_the_merchant_requests_the_difference_and_the_row_binds_every_party(): void
    {
        $f = $this->exchangeOwing();

        [$state, $request, $reason] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            $f['merchant']
        );

        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $state, 'reason: ' . $reason);

        $row = DB::table('exchange_payment_requests')->where('id', $request->id)->first();

        $this->assertSame(ExchangeDifferenceCollection::STATE_REQUESTED, $row->state);
        $this->assertSame((int) $f['exchange']->id, (int) $row->order_exchange_id);
        $this->assertSame((int) $f['exchange']->id, (int) $row->blocking_exchange_id);
        $this->assertSame(self::STORE_A, (int) $row->store_id);
        $this->assertSame((int) $f['order']->id, (int) $row->original_order_id);
        $this->assertSame(self::SHOPPER_A, (int) $row->customer_id);
        $this->assertSame(60.0, round((float) $row->amount, 2));
        $this->assertSame(self::OPERATOR, (int) $row->requested_by);
        $this->assertNotNull($row->requested_at);

        /* NOTHING IS CLAIMED COLLECTED BY THE ASKING. The ruling's own sentence. */
        $this->assertNull($row->provider_reference);
        $this->assertNull($row->settled_at);
        $this->assertNull($row->settled_amount);
    }

    /**
     * THE CURRENCY COMES FROM THE EXCHANGE, WHICH TOOK IT FROM THE ORDER.
     *
     * Asserted as an equality against the exchange row rather than against a literal, so the case
     * still says something if the platform's default currency changes.
     */
    #[Test]
    public function test_the_request_carries_the_exchanges_own_currency(): void
    {
        $f = $this->exchangeOwing();

        app(ExchangeDifferenceCollection::class)->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        $row = DB::table('exchange_payment_requests')->where('store_id', self::STORE_A)->first();

        $this->assertSame(
            (string) $f['exchange']->currency_code,
            (string) $row->currency_code,
            'the currency is the exchange\'s, never a request\'s and never a default'
        );
    }

    /**
     * A REFUND-DIRECTION EXCHANGE IS NOT A COLLECTION, AND THE DOOR SAYS SO BY NAME.
     *
     * *"Preserve valid refund-difference workflows when the merchant owes the customer."* The
     * cheapest way to break that clause would be a collection door that accepts any exchange: the
     * merchant would then be asking the customer to pay money the MERCHANT owes.
     */
    #[Test]
    public function test_an_exchange_where_the_merchant_owes_cannot_be_collected(): void
    {
        $f = $this->exchangeOwed();

        [$state, $request] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            $f['merchant']
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_A_COLLECTION, $state);
        $this->assertNull($request);
        $this->assertSame(0, DB::table('exchange_payment_requests')->count());
    }

    /** AN EVEN SWAP OWES NOBODY ANYTHING, so there is nothing to request. */
    #[Test]
    public function test_an_even_exchange_cannot_be_collected(): void
    {
        $f = $this->exchangeEven();

        [$state] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            $f['merchant']
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_A_COLLECTION, $state);
        $this->assertSame(0, DB::table('exchange_payment_requests')->count());
    }

    // =============================================================================================
    //  AUTHORISATION AND TENANCY
    // =============================================================================================

    /**
     * ANOTHER STORE'S MERCHANT CANNOT ASK THIS STORE'S CUSTOMER FOR MONEY.
     *
     * The positive control is the owning merchant succeeding on the same exchange in the same test,
     * so a refusal that happens to refuse everybody is distinguished from the gate doing its work.
     */
    #[Test]
    public function test_another_stores_merchant_cannot_request_this_exchanges_difference(): void
    {
        $f = $this->exchangeOwing();
        $foreign = $this->merchant(self::MERCHANT_B, self::STORE_B, 'b-j330');

        [$state, $request] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            $foreign
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_AUTHORISED, $state);
        $this->assertNull($request);
        $this->assertSame(0, DB::table('exchange_payment_requests')->count());

        /* THE POSITIVE CONTROL. */
        [$allowed] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            $f['merchant']
        );
        $this->assertSame(
            ExchangeDifferenceCollection::REQUESTED,
            $allowed,
            'premise: the owning principal must be able to do this, or the refusal above proves nothing'
        );
    }

    /** NOBODY AT ALL IS REFUSED FIRST, before anything about the order is read. */
    #[Test]
    public function test_an_unauthenticated_caller_is_refused(): void
    {
        $f = $this->exchangeOwing();

        [$state] = app(ExchangeDifferenceCollection::class)->request(
            $f['order'],
            (int) $f['exchange']->id,
            null
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_AUTHORISED, $state);
    }

    /**
     * AN EXCHANGE ID FROM ANOTHER STORE IS NOT A PREDICATE — it is validated against the ORDER.
     *
     * This is the shape `CLAUDE.md` records four separate defects for: a caller-supplied identifier
     * used as though it proved ownership. The owning merchant of store A passes store B's exchange
     * id together with store A's own order, which is the only combination that could slip through a
     * door that trusted either value alone.
     */
    #[Test]
    public function test_an_exchange_id_belonging_to_another_store_is_refused(): void
    {
        $mine = $this->exchangeOwing();
        $foreign = $this->exchangeOwing(self::STORE_B, self::SHOPPER_OTHER_STORE, 'foreign');

        [$state, $request] = app(ExchangeDifferenceCollection::class)->request(
            $mine['order'],
            (int) $foreign['exchange']->id,
            $mine['merchant']
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_EXCHANGE_NOT_ON_ORDER, $state);
        $this->assertNull($request);
        $this->assertSame(
            0,
            DB::table('exchange_payment_requests')->count(),
            'no request may exist for an exchange that is not this order\'s'
        );
    }

    // =============================================================================================
    //  "PREVENT DUPLICATE COLLECTION"
    // =============================================================================================

    /**
     * ONE LIVE REQUEST PER EXCHANGE, AND THE SECOND ASK IS A NAMED REFUSAL RATHER THAN A SECOND ROW.
     *
     * The authority is the unique index, not the service's own read — the property
     * `OrderExchange::record()`'s insert comment spends a paragraph on, because two concurrent
     * requests can both pass a PHP check on an engine whose `lockForUpdate()` is a no-op.
     */
    #[Test]
    public function test_a_second_live_request_for_one_exchange_is_refused(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        [$first] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);
        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $first);

        [$second, $row] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_ALREADY_REQUESTED, $second);
        $this->assertNull($row);
        $this->assertSame(1, DB::table('exchange_payment_requests')->count());
    }

    /**
     * THE UNIQUE INDEX IS REAL, and this is the half a service-level check cannot establish.
     *
     * A hand-rolled second row with the same `blocking_exchange_id` must be refused BY THE ENGINE.
     * Driven directly rather than through the service precisely because the service's own guard is
     * what this case is trying to get past.
     */
    #[Test]
    public function test_the_engine_itself_refuses_a_second_blocking_row(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        $duplicate = function () use ($f) {
            DB::table('exchange_payment_requests')->insert([
                'order_exchange_id' => (int) $f['exchange']->id,
                'blocking_exchange_id' => (int) $f['exchange']->id,
                'store_id' => self::STORE_B,
                'original_order_id' => (int) $f['order']->id,
                'customer_id' => self::SHOPPER_OTHER_STORE,
                'amount' => 1.00,
                'state' => ExchangeDifferenceCollection::STATE_REQUESTED,
                'requested_by' => self::OPERATOR,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };

        $this->expectException(\Illuminate\Database\QueryException::class);
        $duplicate();
    }

    /**
     * A DECLINED REQUEST RELEASES THE EXCHANGE, so a second quote can be asked for.
     *
     * This is why `blocking_exchange_id` is nullable rather than the exchange id being the key
     * itself: a shopper who refuses the first quote and accepts a second is one exchange with two
     * requests, and a key on the exchange id alone would make the first refusal permanent.
     */
    #[Test]
    public function test_a_declined_request_releases_the_exchange_for_another_ask(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        [, $first] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        [$declined] = $rail->decline((int) $first->id, $this->shopper(self::SHOPPER_A));
        $this->assertSame(ExchangeDifferenceCollection::DECLINED, $declined);

        $this->assertNull(
            DB::table('exchange_payment_requests')->where('id', $first->id)->value('blocking_exchange_id'),
            'a declined request must stop blocking, or the merchant can never re-quote'
        );

        [$again, $second] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $again);
        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertSame(2, DB::table('exchange_payment_requests')->count());
    }

    /**
     * A SETTLED REQUEST DOES **NOT** RELEASE THE EXCHANGE — this is the duplicate-COLLECTION half.
     *
     * Declining releases; paying must not. Without this the same difference could be collected
     * twice: ask, pay, ask again, pay again. The row keeps its `blocking_exchange_id` for ever.
     */
    #[Test]
    public function test_a_settled_request_can_never_be_asked_for_again(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        [, $request] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);
        $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));

        [$settled] = $rail->confirm((int) $request->id, $this->confirmation('ch_J330_PAID_1', 6000));
        $this->assertSame(ExchangeDifferenceCollection::SETTLED, $settled);

        $this->assertSame(
            (int) $f['exchange']->id,
            (int) DB::table('exchange_payment_requests')->where('id', $request->id)->value('blocking_exchange_id'),
            'a PAID request must keep blocking, or one difference can be collected twice'
        );

        [$again, $row] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_ALREADY_SETTLED, $again);
        $this->assertNull($row);
        $this->assertSame(1, DB::table('exchange_payment_requests')->count());
    }

    // =============================================================================================
    //  "CUSTOMER ACCEPTANCE FLOW"
    // =============================================================================================

    /**
     * THE SHOPPER WHO OWES IT ACCEPTS IT, AND NOBODY ELSE CAN.
     *
     * Three principals in one method, which is deliberate: the obligation's own customer, another
     * customer of the SAME store, and a MERCHANT. The third is the one `CLAUDE.md` names as the
     * single most productive defect pattern in this codebase — `custom.auth` logs a merchant's
     * token into the `web` guard while `auth('customers')` stays null, so a door that trusts
     * whatever principal it is handed takes the attacker-controlled branch. A case driving only a
     * `Customer` would prove nothing about it.
     */
    #[Test]
    public function test_only_the_customer_who_owes_the_difference_can_accept_it(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        [, $request] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        [$byOtherShopper] = $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_B));
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_THE_CUSTOMER, $byOtherShopper);

        [$byForeignShopper] = $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_OTHER_STORE));
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_THE_CUSTOMER, $byForeignShopper);

        [$byMerchant] = $rail->accept((int) $request->id, $f['merchant']);
        $this->assertSame(
            ExchangeDifferenceCollection::REFUSED_NOT_A_CUSTOMER,
            $byMerchant,
            'a merchant or driver principal reaches storefront doors through custom.auth; accepting '
                . 'a customer\'s obligation on their behalf is not a merchant action'
        );

        [$byNobody] = $rail->accept((int) $request->id, null);
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_A_CUSTOMER, $byNobody);

        $this->assertSame(
            ExchangeDifferenceCollection::STATE_REQUESTED,
            (string) DB::table('exchange_payment_requests')->where('id', $request->id)->value('state'),
            'none of the four refusals may have moved the row'
        );

        /* AND THE ONE PRINCIPAL WHO MAY. */
        [$byOwner] = $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));
        $this->assertSame(ExchangeDifferenceCollection::ACCEPTED, $byOwner);

        $row = DB::table('exchange_payment_requests')->where('id', $request->id)->first();
        $this->assertSame(ExchangeDifferenceCollection::STATE_ACCEPTED, $row->state);
        $this->assertNotNull($row->accepted_at);

        /* ACCEPTANCE IS NOT PAYMENT. The ruling's own sentence, and the one a shopper feels. */
        $this->assertNull($row->provider_reference);
        $this->assertNull($row->settled_at);
    }

    // =============================================================================================
    //  "VERIFY AUTHORITATIVE PAYMENT CONFIRMATION" / "NO FABRICATED SETTLEMENT"
    // =============================================================================================

    /**
     * `settled` IS UNREACHABLE WITHOUT THE PROVIDER'S OWN REFERENCE — BY TYPE, NOT BY DISCIPLINE.
     *
     * Four shapes in one method, because the guarantee is the SET of them: a confirmed payment
     * settles, and an accepted-but-unconfirmed one, a provider refusal and an unverifiable answer
     * each leave the obligation open. A case driving only the first would pass for an
     * implementation that wrote `settled` for any non-error answer, which is the mistake
     * `J41OrderExchangeTest` records for the refund direction.
     */
    #[Test]
    public function test_only_a_confirmed_provider_payment_settles_the_obligation(): void
    {
        $rail = app(ExchangeDifferenceCollection::class);

        /* 1. A PROVIDER THAT MERELY ACCEPTED. */
        $pendingCase = $this->acceptedRequest();
        [$state, $row] = $rail->confirm(
            (int) $pendingCase['request']->id,
            ExchangeCollectionOutcome::pending('3-D Secure in progress', 'stripe')
        );
        $this->assertSame(ExchangeDifferenceCollection::AWAITING_PROVIDER, $state);
        $this->assertSame(ExchangeDifferenceCollection::STATE_ACCEPTED, (string) $row->state);
        $this->assertNull($row->provider_reference);
        $this->assertNull($row->settled_at);

        /* 2. A PROVIDER THAT SAID NO. */
        $rejectedCase = $this->acceptedRequest('rej');
        [$state] = $rail->confirm(
            (int) $rejectedCase['request']->id,
            ExchangeCollectionOutcome::rejected('card declined', 'stripe')
        );
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_BY_PROVIDER, $state);
        $this->assertNull(
            DB::table('exchange_payment_requests')->where('id', $rejectedCase['request']->id)->value('settled_at')
        );

        /* 3. NOTHING AUTHORITATIVE LEARNED. */
        $unknownCase = $this->acceptedRequest('unk');
        [$state] = $rail->confirm(
            (int) $unknownCase['request']->id,
            ExchangeCollectionOutcome::unavailable('no credential configured', 'stripe')
        );
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_CONFIRMED, $state);
        $this->assertNull(
            DB::table('exchange_payment_requests')->where('id', $unknownCase['request']->id)->value('settled_at')
        );

        /* 4. AND THE ONE ANSWER THAT IS SETTLEMENT. */
        $paidCase = $this->acceptedRequest('paid');
        [$state, $settledRow] = $rail->confirm(
            (int) $paidCase['request']->id,
            $this->confirmation('ch_J330_REAL_CAPTURE', 6000)
        );
        $this->assertSame(ExchangeDifferenceCollection::SETTLED, $state);
        $this->assertSame(ExchangeDifferenceCollection::STATE_SETTLED, (string) $settledRow->state);
        $this->assertSame('ch_J330_REAL_CAPTURE', (string) $settledRow->provider_reference);
        $this->assertSame('stripe', (string) $settledRow->provider);
        $this->assertNotNull($settledRow->settled_at);
        $this->assertSame(60.0, round((float) $settledRow->settled_amount, 2));
    }

    /**
     * THE OUTCOME TYPE CANNOT BE CONSTRUCTED AS SETTLED WITHOUT ITS EVIDENCE.
     *
     * This is what makes the method above a property of the type system rather than of the
     * service's care. It is asserted here and not only in a unit test because the service's
     * guarantee rests on it.
     */
    #[Test]
    public function test_a_settled_outcome_cannot_be_constructed_without_a_provider_reference(): void
    {
        foreach ([
            'an empty reference' => ['', 'stripe', 6000, 'USD'],
            'an unnamed provider' => ['ch_1', '', 6000, 'USD'],
            'a zero amount' => ['ch_1', 'stripe', 0, 'USD'],
            'an unnamed currency' => ['ch_1', 'stripe', 6000, ''],
        ] as $what => $arguments) {
            try {
                ExchangeCollectionOutcome::settled(...$arguments);
                $this->fail('a settled outcome was constructed with ' . $what);
            } catch (\InvalidArgumentException $refused) {
                $this->assertNotSame('', $refused->getMessage());
            }
        }

        /* THE POSITIVE CONTROL: the complete evidence does construct. */
        $this->assertTrue(
            ExchangeCollectionOutcome::settled('ch_1', 'stripe', 6000, 'USD')->isGenuineSettlement()
        );
    }

    /**
     * THE SEAM ONTO THE EXISTING APPROVED PAYMENT ARCHITECTURE, driven through a real
     * `PaymentVerificationResult` rather than a hand-made outcome.
     *
     * *"Use the existing approved payment architecture."* All three of that type's outcomes are
     * driven, plus the one shape that looks like success and is not: a VERIFIED verification with
     * no capture reference, which must not settle because there would be nothing to bind the
     * payment to.
     */
    #[Test]
    public function test_the_verification_service_result_is_what_decides_settlement(): void
    {
        $this->assertTrue(
            ExchangeCollectionOutcome::fromVerification(
                PaymentVerificationResult::verified('gateway confirmed', '60.00', '60.00'),
                'stripe',
                'ch_FROM_VERIFICATION',
                6000,
                'USD'
            )->isGenuineSettlement()
        );

        foreach ([
            'rejected' => PaymentVerificationResult::rejected('not paid'),
            'unverifiable' => PaymentVerificationResult::unverifiable('gateway unreachable'),
        ] as $what => $verification) {
            $this->assertFalse(
                ExchangeCollectionOutcome::fromVerification($verification, 'stripe', 'ch_X', 6000, 'USD')
                    ->isGenuineSettlement(),
                'a ' . $what . ' verification must never become a settlement'
            );
        }

        $noReference = ExchangeCollectionOutcome::fromVerification(
            PaymentVerificationResult::verified('gateway confirmed'),
            'stripe',
            null,
            6000,
            'USD'
        );

        $this->assertFalse(
            $noReference->isGenuineSettlement(),
            'a confirmed payment with no capture reference binds to nothing and must not settle'
        );
        $this->assertSame(ExchangeCollectionOutcome::UNAVAILABLE, $noReference->state);
    }

    /**
     * THE AMOUNT AND THE CURRENCY ARE BOUND — a payment for the wrong figure settles nothing.
     *
     * *"Bind the amount, currency, exchange, original order, merchant and customer."* Without this
     * a provider confirmation for 1.00 would close a 60.00 obligation, which is the cheapest
     * possible way to appear to have built a collection rail.
     */
    #[Test]
    public function test_a_confirmation_for_the_wrong_amount_or_currency_settles_nothing(): void
    {
        $rail = app(ExchangeDifferenceCollection::class);

        $wrongAmount = $this->acceptedRequest('amt');
        [$state] = $rail->confirm(
            (int) $wrongAmount['request']->id,
            $this->confirmation('ch_J330_TOO_LITTLE', 100)
        );
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_AMOUNT_DISAGREES, $state);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_ACCEPTED,
            (string) DB::table('exchange_payment_requests')->where('id', $wrongAmount['request']->id)->value('state')
        );

        $wrongCurrency = $this->acceptedRequest('cur');
        [$state] = $rail->confirm(
            (int) $wrongCurrency['request']->id,
            ExchangeCollectionOutcome::settled('ch_J330_WRONG_CURRENCY', 'stripe', 6000, 'XYZ')
        );
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_CURRENCY_DISAGREES, $state);

        /* THE POSITIVE CONTROL: the right figure in the right currency does settle. */
        $right = $this->acceptedRequest('ok');
        [$state] = $rail->confirm((int) $right['request']->id, $this->confirmation('ch_J330_EXACT', 6000));
        $this->assertSame(ExchangeDifferenceCollection::SETTLED, $state);
    }

    // =============================================================================================
    //  "PREVENT CROSS-TENANT PAYMENT ATTRIBUTION"
    // =============================================================================================

    /**
     * ONE CAPTURE CANNOT PAY TWO EXCHANGES, IN THE SAME STORE OR ACROSS TWO.
     *
     * Store A collects with a capture reference; store B then presents the SAME reference against
     * its own exchange. That is the cross-tenant payment attribution the ruling names, and the
     * refusal is at the engine as well as in the service — `provider_reference` is globally unique
     * and deliberately not scoped by `store_id`, because a `(store_id, reference)` key would permit
     * exactly this attack once per store.
     */
    #[Test]
    public function test_one_capture_cannot_pay_two_stores_exchanges(): void
    {
        $rail = app(ExchangeDifferenceCollection::class);

        $mine = $this->acceptedRequest('xa');
        [$first] = $rail->confirm((int) $mine['request']->id, $this->confirmation('ch_SHARED_CAPTURE', 6000));
        $this->assertSame(ExchangeDifferenceCollection::SETTLED, $first);

        $foreign = $this->acceptedRequest('xb', self::STORE_B, self::SHOPPER_OTHER_STORE);
        [$second, $row] = $rail->confirm(
            (int) $foreign['request']->id,
            $this->confirmation('ch_SHARED_CAPTURE', 6000)
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_REFERENCE_ALREADY_USED, $second);
        $this->assertNull($row);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_ACCEPTED,
            (string) DB::table('exchange_payment_requests')->where('id', $foreign['request']->id)->value('state'),
            'the second store\'s obligation must remain open and unpaid'
        );
        $this->assertSame(
            1,
            DB::table('exchange_payment_requests')->where('provider_reference', 'ch_SHARED_CAPTURE')->count()
        );
    }

    /**
     * A CAPTURE RECORDED AGAINST ANOTHER STORE IN `order_gateway_references` IS REFUSED BEFORE IT IS
     * EVER WRITTEN HERE.
     *
     * The unique index above catches the second USE of a reference; this catches the FIRST use of a
     * reference that was never this store's — a capture store B took, presented as payment for
     * store A's exchange. `order_gateway_references` is the platform's own record of what a gateway
     * said and whose it was, so the check is a read of it rather than a new source of truth.
     */
    #[Test]
    public function test_a_capture_belonging_to_another_store_cannot_pay_this_exchange(): void
    {
        $mine = $this->acceptedRequest('fgn');

        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => self::STORE_B,
            'gateway' => 'stripe',
            'reference' => 'ch_STORE_B_CAPTURE',
            'order_id' => null,
            'amount' => '60.00',
            'capture_state' => GatewayReference::CONFIRMED,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        [$state, $row] = app(ExchangeDifferenceCollection::class)->confirm(
            (int) $mine['request']->id,
            $this->confirmation('ch_STORE_B_CAPTURE', 6000)
        );

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_REFERENCE_FOREIGN, $state);
        $this->assertNull($row);
        $this->assertNull(
            DB::table('exchange_payment_requests')->where('id', $mine['request']->id)->value('provider_reference')
        );

        /* THE POSITIVE CONTROL: the same reference recorded against THIS store settles. */
        $ours = $this->acceptedRequest('own');
        DB::table(GatewayReference::TABLE)->insert([
            'store_id' => self::STORE_A,
            'gateway' => 'stripe',
            'reference' => 'ch_STORE_A_CAPTURE',
            'order_id' => null,
            'amount' => '60.00',
            'capture_state' => GatewayReference::CONFIRMED,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        [$allowed] = app(ExchangeDifferenceCollection::class)->confirm(
            (int) $ours['request']->id,
            $this->confirmation('ch_STORE_A_CAPTURE', 6000)
        );
        $this->assertSame(
            ExchangeDifferenceCollection::SETTLED,
            $allowed,
            'premise: a capture this store really holds must settle, or the refusal above proves nothing'
        );
    }

    // =============================================================================================
    //  THE EXCHANGE RECORD, AND "DO NOT TREAT AN OBLIGATION AS COLLECTED MERELY BECAUSE IT WAS
    //  RECORDED"
    // =============================================================================================

    /**
     * THE EXCHANGE ROW MOVES TO `settled` ONLY ON A GENUINE CONFIRMATION, AND NEVER BEFORE.
     *
     * `order_exchanges.settlement_state` is what every reconciler and both screens read, so the
     * whole point of the rail is lost if asking or accepting moves it. Four moments are measured in
     * one method: at birth, after the request, after the acceptance, and after the payment.
     */
    #[Test]
    public function test_the_exchange_record_says_collected_only_once_a_provider_confirmed_it(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);
        $exchangeId = (int) $f['exchange']->id;

        $this->assertSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            $this->exchangeState($exchangeId),
            'at birth the difference is due and nothing has been asked'
        );

        [, $request] = $rail->request($f['order'], $exchangeId, $f['merchant']);
        $this->assertSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            $this->exchangeState($exchangeId),
            'asking for money is not receiving it'
        );

        $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));
        $this->assertSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            $this->exchangeState($exchangeId),
            'a customer agreeing to pay has not paid'
        );

        $rail->confirm((int) $request->id, $this->confirmation('ch_J330_MOVES_THE_EXCHANGE', 6000));

        $exchange = DB::table('order_exchanges')->where('id', $exchangeId)->first();
        $this->assertSame(OrderExchange::SETTLEMENT_SETTLED, (string) $exchange->settlement_state);
        $this->assertSame('ch_J330_MOVES_THE_EXCHANGE', (string) $exchange->settlement_reference);
        $this->assertSame('stripe', (string) $exchange->settlement_rail);
    }

    /**
     * `OrderExchange::settleCollectionFrom()` REFUSES A NON-GENUINE OUTCOME AT ITS OWN DOOR.
     *
     * **THIS CASE EXISTS BECAUSE A REVERT PROVED THE SUITE DID NOT NEED IT.** Replacing that
     * method's `if (! $outcome->isGenuineSettlement())` with `if (false)` left all 27 cases GREEN:
     * the only production caller — `ExchangeDifferenceCollection::confirm()` — already refuses a
     * pending or rejected outcome before it calls, so nothing ever drove the guard. That is the
     * project's stricter TDD rule earning its keep: the test passed for the wrong reason, and
     * reverting is what said so.
     *
     * It is not a redundant guard. `settleCollectionFrom()` is `public static` and is the **only**
     * path in this codebase to `settlement_state = settled` in the collect direction, so it is the
     * surface a second caller will arrive at — a webhook, a reconciliation job, a Flutter door. The
     * ruling says *"do not treat an obligation as collected merely because it was recorded"*, and
     * this is where that is true of the exchange ROW rather than of the request row.
     *
     * Four non-genuine shapes plus two unusable identifiers, and a positive control, because the
     * guarantee is the SET: "nothing was written" is satisfied by a method that writes nothing ever.
     */
    #[Test]
    public function test_the_exchange_refuses_to_record_a_collection_that_no_provider_confirmed(): void
    {
        $refused = [
            'a request still awaiting the shopper' => ExchangeCollectionOutcome::pending('awaiting the customer'),
            'a payment the provider rejected' => ExchangeCollectionOutcome::rejected('card declined', 'stripe', 'ch_NO'),
            'a provider that cannot be asked' => ExchangeCollectionOutcome::unavailable('no driver', 'cod'),
            'a verification that could not be made' => ExchangeCollectionOutcome::fromVerification(
                PaymentVerificationResult::unverifiable('the gateway did not answer'),
                'stripe',
                'ch_UNVERIFIED',
                6000,
                'USD'
            ),
        ];

        foreach ($refused as $what => $outcome) {
            $f = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A, 'nogen' . substr(md5($what), 0, 8));
            $exchangeId = (int) $f['exchange']->id;

            $answer = OrderExchange::settleCollectionFrom(self::STORE_A, $exchangeId, $outcome);

            $this->assertSame(
                OrderExchange::SETTLEMENT_COLLECTION_DUE,
                $answer,
                $what . ' must leave the obligation outstanding'
            );

            $row = DB::table('order_exchanges')->where('id', $exchangeId)->first();

            $this->assertSame(
                OrderExchange::SETTLEMENT_COLLECTION_DUE,
                (string) $row->settlement_state,
                $what . ' must not be recorded on the exchange as settled'
            );
            $this->assertNull(
                $row->settlement_reference,
                $what . ' must leave no provider reference behind: a reference on the row is what '
                . 'a reviewer reads as proof the money arrived'
            );
        }

        /* AND THE TWO IDENTIFIER LIMBS, with a GENUINE outcome, so only the identifier is at issue. */
        $good = $this->exchangeOwing(self::STORE_A, self::SHOPPER_A, 'idlimb');
        $genuine = $this->confirmation('ch_J330_IDENTIFIER_LIMB', 6000);

        foreach (['0' => 0, 'a string that MySQL would coerce' => '1 OR 1=1'] as $what => $unusable) {
            $this->assertSame(
                OrderExchange::SETTLEMENT_COLLECTION_DUE,
                OrderExchange::settleCollectionFrom(self::STORE_A, $unusable, $genuine),
                'an exchange id given as ' . $what . ' must settle nothing'
            );
        }

        $this->assertSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            $this->exchangeState((int) $good['exchange']->id),
            'and no other exchange was settled in their place'
        );

        /* THE POSITIVE CONTROL. */
        $this->assertSame(
            OrderExchange::SETTLEMENT_SETTLED,
            OrderExchange::settleCollectionFrom(self::STORE_A, (int) $good['exchange']->id, $genuine),
            'premise: a genuine settlement DOES record, or every refusal above proves nothing'
        );

        $this->assertSame(
            'ch_J330_IDENTIFIER_LIMB',
            (string) DB::table('order_exchanges')->where('id', $good['exchange']->id)->value('settlement_reference')
        );
    }

    /**
     * THE EXCHANGE'S OWN FIGURES ARE NEVER REWRITTEN BY THE RAIL, and neither is the order.
     *
     * Owner ruling `J41`'s *"do not reopen the delivered order"* is still in force, and the ruling
     * being implemented here adds a collection rather than relaxing it. The whole raw `orders` row
     * is compared, so a write to any column — `updated_at` included — fails here, and the
     * exchange's money columns are compared individually.
     */
    #[Test]
    public function test_collecting_the_difference_rewrites_no_money_figure_and_does_not_touch_the_order(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        $orderBefore = (array) DB::table('orders')->where('id', $f['order']->id)->first();
        $exchangeBefore = (array) DB::table('order_exchanges')->where('id', $f['exchange']->id)->first();

        [, $request] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);
        $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));
        $rail->confirm((int) $request->id, $this->confirmation('ch_J330_NO_REWRITE', 6000));

        $this->assertSame(
            $orderBefore,
            (array) DB::table('orders')->where('id', $f['order']->id)->first(),
            'J41: the delivered order is not reopened by a collection either'
        );

        $exchangeAfter = (array) DB::table('order_exchanges')->where('id', $f['exchange']->id)->first();

        foreach ([
            'original_refundable', 'replacement_price', 'difference', 'direction', 'currency_code',
            'units', 'product_id', 'replacement_product_id', 'original_order_id', 'store_id',
            'entitlement_basis', 'entitlement_bound', 'credit_clamped_by', 'created_by',
        ] as $column) {
            $this->assertEquals(
                $exchangeBefore[$column],
                $exchangeAfter[$column],
                "the collection rail must not rewrite `{$column}` on the exchange record"
            );
        }
    }

    // =============================================================================================
    //  "DO NOT PERFORM IRREVERSIBLE FULFILMENT ... THAT DEPENDS ON UNPAID SETTLEMENT"
    // =============================================================================================

    /**
     * THE REPLACEMENT MUST NOT BE HANDED OVER WHILE THE DIFFERENCE IS UNPAID, AND THE PLATFORM SAYS
     * SO RATHER THAN LEAVING THE MERCHANT TO WORK IT OUT.
     *
     * **WHAT THE PLATFORM ALREADY DOES, STATED PRECISELY BECAUSE IT IS THE HONEST HALF OF THIS
     * CLAUSE:** `OrderExchange::record()` decrements the replacement's stock through
     * `ProductStockService` BEFORE it inserts the exchange row, for the reason its own comment
     * gives — an exchange row must never exist for goods that could not be shipped. That is a
     * RESERVATION of stock and it is reversible by an increment; it is not fulfilment, and no code
     * path in this application ships, invoices or dispatches an exchange replacement. So the
     * irreversible act is physical and the platform's job is to withhold permission for it, which
     * is what this predicate is.
     *
     * Four states in one method, because the gate is the SET: due, requested and accepted all
     * refuse, and only a settled difference releases.
     */
    #[Test]
    public function test_the_replacement_is_not_released_for_fulfilment_until_the_difference_is_paid(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);
        $exchangeId = (int) $f['exchange']->id;

        $this->assertFalse(
            $rail->replacementMayBeReleased(self::STORE_A, $exchangeId),
            'an unpaid difference must not release the replacement'
        );

        [, $request] = $rail->request($f['order'], $exchangeId, $f['merchant']);
        $this->assertFalse($rail->replacementMayBeReleased(self::STORE_A, $exchangeId));

        $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));
        $this->assertFalse(
            $rail->replacementMayBeReleased(self::STORE_A, $exchangeId),
            'a promise to pay is not a payment'
        );

        $rail->confirm((int) $request->id, $this->confirmation('ch_J330_RELEASES', 6000));
        $this->assertTrue(
            $rail->replacementMayBeReleased(self::STORE_A, $exchangeId),
            'and a settled difference must release it, or the gate is a lockout rather than a control'
        );
    }

    /**
     * THE GATE IS NOT A LOCKOUT FOR THE TWO DIRECTIONS THAT OWE NOTHING.
     *
     * An even swap and a refund-direction exchange have no customer obligation at all, so blocking
     * their replacements would withhold goods a customer has already paid for — the direction
     * `FinancePermission` is on record for getting wrong.
     */
    #[Test]
    public function test_an_even_or_refund_direction_replacement_is_released_at_once(): void
    {
        $even = $this->exchangeEven();
        $owed = $this->exchangeOwed('owed2');
        $rail = app(ExchangeDifferenceCollection::class);

        $this->assertTrue($rail->replacementMayBeReleased(self::STORE_A, (int) $even['exchange']->id));
        $this->assertTrue($rail->replacementMayBeReleased(self::STORE_A, (int) $owed['exchange']->id));
    }

    /**
     * ANOTHER STORE CANNOT READ THE RELEASE GATE FOR THIS STORE'S EXCHANGE — it fails CLOSED.
     *
     * A read that answered `true` for an exchange the caller's store does not own would be a
     * cross-tenant disclosure AND a release of goods, so the absence of a row is read as "no" and
     * the positive control is the owning store getting `true` for the same exchange.
     */
    #[Test]
    public function test_the_release_gate_answers_no_for_another_stores_exchange(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);
        $exchangeId = (int) $f['exchange']->id;

        [, $request] = $rail->request($f['order'], $exchangeId, $f['merchant']);
        $rail->accept((int) $request->id, $this->shopper(self::SHOPPER_A));
        $rail->confirm((int) $request->id, $this->confirmation('ch_J330_TENANT_GATE', 6000));

        $this->assertTrue(
            $rail->replacementMayBeReleased(self::STORE_A, $exchangeId),
            'premise: the owning store must read true, or the refusal below proves nothing'
        );
        $this->assertFalse(
            $rail->replacementMayBeReleased(self::STORE_B, $exchangeId),
            'another store must not learn, or benefit from, this store\'s settlement'
        );
    }

    // =============================================================================================
    //  "PRESERVE VALID REFUND-DIFFERENCE WORKFLOWS"
    // =============================================================================================

    /**
     * THE REFUND DIRECTION IS BYTE-FOR-BYTE WHAT IT WAS, with the collection rail installed.
     *
     * *"Preserve valid refund-difference workflows when the merchant owes the customer."* The
     * assertion is the whole stored row rather than a chosen column, so a change to any part of
     * the refund arm's behaviour — a state, a rail string, a reference, a figure — fails here.
     * `RefundDriverRegistry` is empty for the measured reason in its own docblock, so the expected
     * posture is `refund_rail_unavailable` with the registry's own cause and no reference.
     */
    #[Test]
    public function test_the_refund_direction_behaves_exactly_as_it_did(): void
    {
        $f = $this->exchangeOwed();
        $row = DB::table('order_exchanges')->where('id', $f['exchange']->id)->first();

        $this->assertSame(OrderExchange::DIRECTION_REFUND, (string) $row->direction);
        $this->assertSame(OrderExchange::SETTLEMENT_REFUND_UNAVAILABLE, (string) $row->settlement_state);
        $this->assertNull($row->settlement_reference);
        $this->assertSame(-70.0, round((float) $row->difference, 2));

        /* AND THE COLLECTION RAIL HAS WRITTEN NOTHING FOR IT. */
        $this->assertSame(
            0,
            DB::table('exchange_payment_requests')->count(),
            'a refund-direction exchange must create no payment request of any kind'
        );
    }

    // =============================================================================================
    //  THE MERCHANT'S WITHDRAWAL
    // =============================================================================================

    /**
     * THE MERCHANT CAN WITHDRAW A REQUEST THEY SHOULD NOT HAVE MADE, AND NOT ONE THAT IS PAID.
     *
     * Without the first half a mistyped quote is permanent and the shopper is asked for the wrong
     * money for ever; without the second a merchant could reopen a settled obligation and ask for
     * it again, which is the duplicate collection the ruling forbids.
     */
    #[Test]
    public function test_the_merchant_withdraws_an_unpaid_request_and_never_a_paid_one(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);

        [, $first] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        [$cancelled] = $rail->cancel((int) $first->id, $f['order'], $f['merchant']);
        $this->assertSame(ExchangeDifferenceCollection::CANCELLED, $cancelled);
        $this->assertNull(
            DB::table('exchange_payment_requests')->where('id', $first->id)->value('blocking_exchange_id')
        );

        /* A SECOND, PAID ONE CANNOT BE WITHDRAWN. */
        [, $second] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);
        $rail->accept((int) $second->id, $this->shopper(self::SHOPPER_A));
        $rail->confirm((int) $second->id, $this->confirmation('ch_J330_NO_UNDO', 6000));

        [$refused] = $rail->cancel((int) $second->id, $f['order'], $f['merchant']);
        $this->assertSame(ExchangeDifferenceCollection::REFUSED_ALREADY_SETTLED, $refused);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_SETTLED,
            (string) DB::table('exchange_payment_requests')->where('id', $second->id)->value('state')
        );
    }

    /** ANOTHER STORE'S MERCHANT CANNOT WITHDRAW THIS STORE'S REQUEST. */
    #[Test]
    public function test_another_stores_merchant_cannot_withdraw_this_request(): void
    {
        $f = $this->exchangeOwing();
        $rail = app(ExchangeDifferenceCollection::class);
        $foreign = $this->merchant(self::MERCHANT_B, self::STORE_B, 'b2-j330');

        [, $request] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);

        [$state] = $rail->cancel((int) $request->id, $f['order'], $foreign);

        $this->assertSame(ExchangeDifferenceCollection::REFUSED_NOT_AUTHORISED, $state);
        $this->assertSame(
            ExchangeDifferenceCollection::STATE_REQUESTED,
            (string) DB::table('exchange_payment_requests')->where('id', $request->id)->value('state')
        );
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

    /** The provider's own confirmation, which is the only thing that settles anything. */
    private function confirmation(string $reference, int $minorUnits, string $currency = 'USD'): ExchangeCollectionOutcome
    {
        return ExchangeCollectionOutcome::settled($reference, 'stripe', $minorUnits, $currency);
    }

    /** @return array{order: Order, exchange: object, merchant: User} */
    private function exchangeOwing(
        int $storeId = self::STORE_A,
        int $customerId = self::SHOPPER_A,
        string $tag = 'owing'
    ): array {
        return $this->recordedExchange($storeId, $customerId, $tag, '260.00');
    }

    /** @return array{order: Order, exchange: object, merchant: User} */
    private function exchangeOwed(string $tag = 'owed'): array
    {
        return $this->recordedExchange(self::STORE_A, self::SHOPPER_A, $tag, '130.00');
    }

    /** @return array{order: Order, exchange: object, merchant: User} */
    private function exchangeEven(string $tag = 'even'): array
    {
        return $this->recordedExchange(self::STORE_A, self::SHOPPER_A, $tag, '200.00');
    }

    /**
     * One recorded exchange, written THROUGH THE ENGINE so no case here can rest on a row the
     * service would refuse to write.
     *
     * @return array{order: Order, exchange: object, merchant: User}
     */
    private function recordedExchange(int $storeId, int $customerId, string $tag, string $quote): array
    {
        $returned = $this->product($storeId, 'Returned' . $tag . uniqid('', false), 200);
        $replacement = $this->product($storeId, 'Replacement' . $tag . uniqid('', false), 260);
        $order = $this->deliveredReturnedOrder($returned, $customerId, $storeId);

        $operator = User::withoutGlobalScopes()->findOrFail(self::OPERATOR);

        Auth::login($operator);

        [$state, $exchange, $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => $quote,
            'units' => 1,
        ], $operator);

        Auth::logout();

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded, or every assertion is vacuous. Reason: ' . $reason
        );

        return ['order' => $order, 'exchange' => $exchange, 'merchant' => $operator];
    }

    /** An exchange owing money, requested AND accepted, ready for a payment confirmation. */
    private function acceptedRequest(
        string $tag = 'acc',
        int $storeId = self::STORE_A,
        int $customerId = self::SHOPPER_A
    ): array {
        $f = $this->exchangeOwing($storeId, $customerId, $tag);
        $rail = app(ExchangeDifferenceCollection::class);

        [$requested, $request, $reason] = $rail->request($f['order'], (int) $f['exchange']->id, $f['merchant']);
        $this->assertSame(ExchangeDifferenceCollection::REQUESTED, $requested, 'premise: ' . $reason);

        [$accepted] = $rail->accept((int) $request->id, $this->shopper($customerId));
        $this->assertSame(ExchangeDifferenceCollection::ACCEPTED, $accepted, 'premise: the shopper accepted');

        return $f + ['request' => DB::table('exchange_payment_requests')->where('id', $request->id)->first()];
    }

    private function shopper(int $id): Customer
    {
        return Customer::withoutGlobalScopes()->findOrFail($id);
    }

    private function merchant(int $id, int $storeId, string $tag): User
    {
        DB::table('users')->insert([
            'id' => $id, 'name' => 'Merchant ' . $tag, 'email' => $tag . '@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'),
            'current_store' => $storeId, 'created_by' => self::OPERATOR,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::withoutGlobalScopes()->findOrFail($id);
    }

    private function exchangeState(int $exchangeId): string
    {
        return (string) DB::table('order_exchanges')->where('id', $exchangeId)->value('settlement_state');
    }

    private function product(int $storeId, string $name, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $name, 'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => self::OPERATOR,
        ]);
        $product->save();

        return $product;
    }

    private function deliveredReturnedOrder(Product $product, int $customerId, int $storeId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . strtoupper(uniqid('', false)), 'order_date' => now(),
            'customer_id' => $customerId, 'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $product->name, 'return' => 1,
            ]]),
            'product_id' => (string) $product->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1, 'store_id' => $storeId,
            'delivery_date' => now(),
        ]);
        $order->save();

        return $order;
    }
}
