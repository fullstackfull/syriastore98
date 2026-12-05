<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PayUPaymentController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P01-D2` — THE EIGHTH GATEWAY-RETURN WRITER NOW TAKES ITS REPLAY CLAIM, AND IS STILL UNROUTED.
 * =================================================================================================
 *
 * `OrderWriteCensus` measures **16** order write sites in `app/Http/Controllers`, of which **8**
 * are gateway returns. Seven call `claimGatewayReturn()`;
 * `PayUPaymentController::getProductStatus` **imported the trait at the top of the file, used it in
 * the class body, and never called it** — so the import protected nothing. It is also unreachable:
 * no route on the current table resolves to it (recorded in-repo as F94).
 *
 * **WHY THIS WAS WORTH DOING WHILE IT IS UNREACHABLE, in the owner's own framing of it:** an
 * unreachable unguarded writer becomes a reachable one the moment a route is added, and **nothing
 * would announce that**. The seven siblings make the claim; adding the eighth call makes this
 * handler consistent with a shape already in force rather than introducing a rule.
 *
 * **REMOVAL WAS CONSIDERED AND IS NOT ENGINEERING'S.** Deleting a payment handler is not a
 * conservative act — an unrouted handler may be one somebody intends to route — so the decision
 * recorded for this change is *guard it, do not remove it*.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH PROPERTIES ARE ASSERTED, SO THE DAY ONE CHANGES THE TEST SAYS WHICH
 * -------------------------------------------------------------------------------------------------
 *
 * The handler's own docblock used to end *"THIS METHOD HAS NO ROUTE AND NO CALLER … so the question
 * is moot until it is routed"*, and that sentence was the only thing standing between this writer
 * and a live replay. A sentence is not a ratchet. So this file pins **two separate facts**:
 *
 *   1. the claim is taken — driven, by replaying a return and requiring the replay refusal;
 *   2. no route resolves to the method — asserted against the real route table, with a
 *      reachability control so a rename cannot make the scan pass vacuously (CLAUDE.md §7: a
 *      census keyed on spelling has missed what it claimed to cover four times here).
 *
 * If a route is added later, (2) fails and names the route — which is the announcement that did not
 * exist. If the claim is removed, (1) fails. Neither failure can be read as the other.
 *
 * **THE HANDLER IS CALLED DIRECTLY**, and not only because it has no route to drive. CLAUDE.md §1:
 * a handler-level check behind an `abort()`ing middleware is invisible to an HTTP test. Here there
 * is no middleware at all, and calling the method is the only way to reach the claim.
 */
class PayuReturnTakesItsReplayClaimTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** `GuardsGatewayReturn::gatewayReturnReplayRefusal()`'s own text. */
    private const REPLAY_REFUSAL = 'This payment has already been recorded against an order';

    /** The gateway label this handler claims under; see `claimGatewayReturn()`. */
    private const GATEWAY = 'payu';

    /**
     * The stored checkout state a PayU return reads, carrying the nonce the claim is keyed on.
     *
     * **PayU SUPPLIES NO TRANSACTION REFERENCE**, measured: `gatewayTransactionReference()` names
     * only `khalti`, `cinetpay` and the multi-rail return, so for this gateway the claim rests on
     * the checkout nonce alone — exactly as it does for `authorizenet`, `easebuzz`, `nmi` and
     * `paiementpro`. That matters for the fixture: a state with NO nonce makes
     * `claimGatewayReturn()` return **true** on its documented fallback, and a test built on such a
     * state would pass with the guard deleted.
     *
     * @return array<string, mixed>
     */
    private function storedState(string $slug, string $nonce): array
    {
        return [
            'slug' => $slug,
            'customer_id' => 0,
            /* THROUGH THE USING CLASS, not the trait: PHP refuses
               `GuardsGatewayReturn::CHECKOUT_NONCE_KEY` with *"Cannot access trait constant
               directly"*, and reading it from the controller is also the more honest reference --
               it is the constant THIS handler claims under. */
            PayUPaymentController::CHECKOUT_NONCE_KEY => $nonce,
        ];
    }

    private function callHandler(array $state): mixed
    {
        Session::put('request_data', $state);

        $request = Request::create('/store-payu-payment/status', 'POST', []);
        $request->setLaravelSession(app('session.store'));

        return (new PayUPaymentController())->getProductStatus($request, $state['slug'] ?? '');
    }

    /*
    |--------------------------------------------------------------------------
    | 1. The claim is taken
    |--------------------------------------------------------------------------
    */

    /**
     * THE PREMISE, because every assertion below rests on it: the fixture state really does carry a
     * claimable identity. Without the nonce, `claimGatewayReturn()` logs *"carries no claimable
     * identity"* and returns true for every caller, and a replay test on such a state is vacuous.
     */
    #[Test]
    public function test_the_premise_that_the_fixture_state_carries_a_claimable_identity(): void
    {
        $state = $this->storedState('any-slug', 'nonce-premise');

        $this->assertArrayHasKey(PayUPaymentController::CHECKOUT_NONCE_KEY, $state);
        $this->assertNotSame('', trim((string) $state[PayUPaymentController::CHECKOUT_NONCE_KEY]));

        $this->assertTrue(
            method_exists(PayUPaymentController::class, 'getProductStatus'),
            'the method this file is about does not exist, so the route census below would pass '
            . 'for the wrong reason'
        );
    }

    /**
     * THE CLAIM IS CONSUMED ONCE AND REFUSES THE SECOND ARRIVAL.
     *
     * Driven rather than grepped: a source census for `claimGatewayReturn` in this file would have
     * been satisfied by the `use` statement that was already there and protecting nothing — which
     * is precisely the mistake `OrderWriteCensus`'s docblock records the previous census making
     * (`str_contains($source, 'GuardsGatewayReturn')` credited the import, and PayU was counted
     * among the eight guarded).
     */
    #[Test]
    public function test_a_replayed_payu_return_is_refused_by_the_claim(): void
    {
        [, $store] = $this->makeTenant();
        $nonce = 'payu-nonce-' . $this->uniqueFixtureRef();

        /*
         * THE FIRST ARRIVAL IS NOT ASSERTED TO SUCCEED, and that is deliberate rather than a gap.
         * This handler needs a cart, a plan and a provider to write an order, and none of that is
         * what is under test: what is under test is that the FIRST call takes the claim and the
         * SECOND is refused for that reason. So the first call's own outcome is ignored and only
         * the second is judged — by its refusal text, not by its status.
         */
        $this->callHandler($this->storedState($store->slug, $nonce));

        $second = $this->callHandler($this->storedState($store->slug, $nonce));

        $error = (string) (session('error') ?? '');

        $this->assertStringContainsString(self::REPLAY_REFUSAL, $error,
            'The replayed PayU return was not refused by the replay claim. What the session '
            . 'actually carried was: ' . ($error === '' ? '(nothing)' : $error)
            . ' — and "nothing happened" is also what a crash produces, which is why this asserts '
            . 'the REASON and not the absence of an order.');

        $this->assertNotNull($second, 'the handler returned nothing on the replay');
    }

    /**
     * A DIFFERENT CHECKOUT IS NOT REFUSED — the half that keeps the guard from being "refuse
     * everything", which a one-sided test would have passed.
     */
    #[Test]
    public function test_a_different_checkout_is_not_refused_by_another_checkouts_claim(): void
    {
        [, $store] = $this->makeTenant();

        $this->callHandler($this->storedState($store->slug, 'payu-first-' . $this->uniqueFixtureRef()));

        Session::forget('error');

        $this->callHandler($this->storedState($store->slug, 'payu-second-' . $this->uniqueFixtureRef()));

        $this->assertStringNotContainsString(self::REPLAY_REFUSAL, (string) (session('error') ?? ''),
            'A second, genuinely different PayU checkout was refused as a replay. The claim is '
            . 'keyed on the checkout nonce, so two different nonces must not collide.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2. …and it is still unrouted
    |--------------------------------------------------------------------------
    */

    /**
     * NO ROUTE RESOLVES TO IT, asserted on the real table and keyed on the ACTION NAME.
     *
     * CLAUDE.md §7: four completeness claims here have missed what they covered because they were
     * keyed on a uri word, a `Route::post` line or a uri prefix rather than on
     * `$route->getActionName()`. The control below is the other half of that rule — a scan that
     * finds no PayU route at all would "pass" after a rename.
     */

    /**
     * Every route action naming this controller, and the subset that names the handler.
     *
     * EXTRACTED SO THE CENSUS ITSELF CAN BE DRIVEN AGAINST A TABLE THAT HAS SOMETHING TO FIND.
     * Three mutations of the in-line version SURVIVED, and all three for the same structural
     * reason rather than a test gap: it is a NEGATIVE assertion over a table where the answer is
     * currently empty, so weakening it (`assertSame([], [], …)`) changes nothing a mutant can be
     * judged by. `test_the_route_census_really_refuses_a_routed_handler` below registers a route
     * and requires this method to find it, which is the positive control that makes the negative
     * worth anything.
     *
     * @return array{all: list<string>, routed: list<string>}
     */
    private function payuRouteCensus(): array
    {
        $actions = [];

        foreach (Route::getRoutes() as $route) {
            $actions[] = (string) $route->getActionName();
        }

        $all = array_values(array_filter(
            $actions,
            fn (string $action): bool => str_contains($action, 'PayUPaymentController@')
        ));

        return [
            'all' => $all,
            'routed' => array_values(array_filter(
                $all,
                fn (string $action): bool => str_ends_with($action, '@getProductStatus')
            )),
        ];
    }

    #[Test]
    public function test_no_route_resolves_to_the_payu_product_status_handler(): void
    {
        ['all' => $payu, 'routed' => $routed] = $this->payuRouteCensus();

        $this->assertNotSame([], $payu,
            'CONTROL: the route table carries no PayUPaymentController route at all, so the '
            . 'absence assertion below is satisfied by the scan seeing nothing. If the controller '
            . 'was renamed, re-point this census rather than deleting it.');

        $this->assertSame([], $routed, sprintf(
            "A route now resolves to `PayUPaymentController::getProductStatus` (%s).\n\n"
            . "THAT IS NOT A FAILURE OF THE GUARD -- the claim is in place and its own case above "
            . "still passes. It is the ANNOUNCEMENT this file exists to make: the handler has gone "
            . "from unreachable to reachable, so everything the eight gateway-return writers are "
            . "held to now applies to it in production and not only in principle. Re-read the "
            . "handler against its seven siblings -- the state adoption, the quantity and foreign-"
            . "product refusals and the payment verification, not only the replay claim -- and "
            . "then update this expectation deliberately.",
            implode(', ', $routed)
        ));
    }

    /**
     * AND THE SIBLING THAT *IS* ROUTED STILL GOES SOMEWHERE ELSE, which is the fact that made the
     * handler unreachable in the first place and is worth pinning beside it: the PayU return route
     * redirects to `store.payment.status`, i.e. into `PaymentController::getProductStatus` — one of
     * the seven that already claims. If that redirect were ever pointed here instead, the case
     * above fails and says so.
     */
    #[Test]
    public function test_the_routed_payu_return_still_lands_on_the_guarded_payment_controller(): void
    {
        $this->assertTrue(Route::has('store.payment.status'),
            'premise: `store.payment.status` is the route the PayU return redirects to.');

        $action = (string) Route::getRoutes()->getByName('store.payment.status')->getActionName();

        $this->assertStringContainsString('PaymentController@getProductStatus', $action,
            '`store.payment.status` no longer resolves to the guarded PaymentController handler, '
            . 'so the PayU return now lands somewhere this file has not read.');
    }

    /**
     * THE POSITIVE CONTROL FOR THE CENSUS ABOVE, and the reason it exists is a measurement.
     *
     * Two mutations of the absence assertion survived — one replacing it with a tautology, one
     * removing its reachability control — and neither was a test gap: an assertion that a set is
     * empty cannot be killed while the set is empty for real. The only way to prove the census
     * would SPEAK is to give it something to find.
     *
     * So this registers a route to the very handler and requires the census to return it. If the
     * filter is ever weakened — keyed on a uri word, a prefix, or `Route::post` lines instead of
     * `getActionName()`, which are the four spellings CLAUDE.md §7 records this project's censuses
     * having been fooled by — this case fails even though the real table has nothing in it.
     *
     * The route is registered on the test's own router and is gone with the application instance;
     * it reaches no middleware and is never dispatched.
     */
    #[Test]
    public function test_the_route_census_really_refuses_a_routed_handler(): void
    {
        $this->assertSame([], $this->payuRouteCensus()['routed'],
            'premise: nothing is routed to the handler before this case registers one.');

        Route::post('_test_payu_status_probe', [PayUPaymentController::class, 'getProductStatus']);

        $routed = $this->payuRouteCensus()['routed'];

        $this->assertNotSame([], $routed,
            'The census did not see a route registered directly to '
            . 'PayUPaymentController::getProductStatus, so its absence assertion in the sibling '
            . 'case proves nothing. Key it on $route->getActionName().');

        $this->assertSame(
            [PayUPaymentController::class . '@getProductStatus'],
            $routed,
            'the census found something other than the route just registered'
        );
    }
}
