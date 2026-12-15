<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE RETURN WINDOW ON THE FORM WHERE THE SHOPPER DECIDES.  OWNER DECISION 10.  `P04-RET-02`.
 * =================================================================================================
 *
 * *"Expose the policy consistently through the storefront, merchant interface and Flutter where
 * applicable."*
 *
 * MEASURED BEFORE THIS SLICE: the window was on the order LIST
 * (`front_end/pages/order_list_filter.blade.php`), on the merchant's order screen
 * (`order/view.blade.php`), in `Order::order_detail()`'s payload and in the admin API — and
 * **nowhere on `front_end/pages/refund_order.blade.php`**, the one screen where the shopper picks a
 * reason, enters quantities, attaches evidence and submits. So a shopper whose window had closed
 * did all of that work and met the refusal only as a flash error afterwards.
 *
 * **AND ON THIS FORM IT IS NOT MERELY LATE, IT IS THE INSTRUCTION FOR THE FIELD UNDERNEATH.** The
 * reason select immediately below decides the outcome: a discretionary reason is refused once the
 * window closes and a statutory one is not (`ReturnWindowPolicy::PROTECTED_REASONS`, which the
 * setting cannot bound). A shopper reading "closed" with no carve-out concludes they have no rights
 * at all, which is untrue; a shopper shown neither line cannot choose at all.
 *
 * ONE RENDERER, TWO SOURCES, AND THE SECOND IS THE ONLY CORRECT ONE HERE. The partial already
 * words the five states and the carve-out; this form passes
 * `Order::order_detail()`'s own window keys rather than letting the partial re-derive them, because
 * the payload's `delivery_date` is `Order::getDeliveryDateAttribute()`'s value and that accessor
 * suppresses the column for any status but delivered.
 * `test_premise_re_deriving_the_window_from_the_payload_really_disagrees` measures that, in both
 * directions, so the parameter cannot be mistaken for indirection and "simplified" back.
 *
 * THE SAME FILE ALSO COVERS THE SHOPPER'S OWN ORDER PAGE
 * (`front_end/sections/order_view.blade.php`, `GET {slug}/customerorder/{id}`), which is the page a
 * shopper opens to ask *"can I still send this back?"* and which stated the window nowhere either.
 * One fixture serves both screens because they are one journey; a third file would have been a
 * third copy of the same order, shopper and policy setup.
 *
 * EVERY CASE ASSERTS THE RENDERED SENTENCE AND A LIVENESS CONTROL. The door answers
 * `response()->json(['html' => ...])`, so an empty or error page would satisfy "the closed sentence
 * is absent" — each case therefore also asserts the form itself rendered (the reason label), which
 * is CLAUDE.md's rule that an absence assertion needs a positive control in the same response.
 */
final class ReturnWindowOnTheRefundFormTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OPEN_SENTENCE = 'Returns are open until';

    private const CLOSED_SENTENCE = 'Returns closed on';

    private const CARVE_OUT = 'statutory return rights regardless of this window';

    /*
     * THE LIVENESS MARKER IS THE FORM'S ID AND NOT A LABEL, because one case renders the page in
     * ARABIC. The first version used the English string `Order Refund Reason`, and the Arabic case
     * then failed on the PREMISE rather than on its subject -- a locale-dependent liveness control
     * is a control that stops working in exactly the case it is most needed. `form_refund_data` is
     * markup, is specific to this form, and reads the same in both languages.
     */
    private const FORM_RENDERED = 'form_refund_data';

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        [$this->merchant, $this->store] = $this->makeTenant();

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'ret02form-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
            'billable_id' => $this->store->created_by, 'billable_type' => User::class,
        ]);
    }

    private function order(?string $deliveredOn, int $deliveredStatus = 1): Order
    {
        return $this->makeOrder($this->store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $this->shopper->id,
            'is_guest' => 0,
            'delivered_status' => $deliveredStatus,
            'delivery_date' => $deliveredOn,
            'product_price' => 400, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 440,
            'product_json' => json_encode([
                ['product_id' => 777, 'name' => 'Widget', 'variant_id' => 0, 'qty' => 4, 'final_price' => 400],
            ]),
        ]);
    }

    /** The refund REQUEST form: `{id}` is an order id on the `refund=true` branch. */
    private function form(Order $order, string $extraQuery = ''): string
    {
        $response = $this->actingAs($this->shopper, 'customers')
            ->get('/' . $this->store->slug . '/order-refund/' . $order->id . '?refund=true' . $extraQuery);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'the refund form door answered %d, so every assertion about its HTML would hold for '
            . 'the wrong reason. Driven: GET /%s/order-refund/{id}?refund=true.',
            $response->getStatusCode(), $this->store->slug
        ));

        $html = (string) $response->json('html');

        $this->assertStringContainsString(self::FORM_RENDERED, $html,
            'premise: the form itself did not render, so an absent window line proves nothing.');

        return $html;
    }

    // =============================================================================================
    //  THE FIVE STATES AS THE SHOPPER MEETS THEM
    // =============================================================================================

    #[Test]
    public function test_an_open_window_is_stated_on_the_form(): void
    {
        $order = $this->order(now()->subDays(2)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_OPEN,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the window is open.');

        $html = $this->form($order);

        $this->assertStringContainsString(self::OPEN_SENTENCE, $html,
            'the shopper is not told the window is open, or until when.');
        $this->assertStringNotContainsString(self::CLOSED_SENTENCE, $html,
            'an open window printed the closed sentence.');
    }

    /**
     * THE CASE THAT MATTERS MOST, AND BOTH SENTENCES ARE REQUIRED. "Closed" alone tells a shopper
     * with defective goods that they have no rights, which Decision 10 forbids the setting doing.
     */
    #[Test]
    public function test_a_closed_window_is_stated_with_its_statutory_carve_out(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the window is closed.');

        $html = $this->form($order);

        $this->assertStringContainsString(self::CLOSED_SENTENCE, $html,
            'the shopper is not told the window has closed, on the very form they are filling in.');
        $this->assertStringContainsString(self::CARVE_OUT, $html,
            'the window was said to have closed with no statutory carve-out beside it, which reads '
            . 'as "you have no return rights" and is untrue for defective, incorrect or '
            . 'misdescribed goods.');
    }

    /**
     * *"No retrospective denial of existing legitimate return rights."* An order placed before the
     * snapshot existed is bound by no window, so the form must say NOTHING about one rather than
     * invent a deadline — and must still be usable.
     */
    #[Test]
    public function test_an_order_with_no_recorded_policy_gets_no_window_line_and_a_usable_form(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        DB::table(ReturnWindowPolicy::TABLE)->where('order_id', $order->id)->delete();

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_RECORDED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise: the snapshot is gone.');

        $html = $this->form($order);

        $this->assertStringNotContainsString(self::CLOSED_SENTENCE, $html,
            'an unbound order was told its window had closed.');
        $this->assertStringNotContainsString(self::OPEN_SENTENCE, $html,
            'an unbound order was given a deadline that does not exist.');
    }

    #[Test]
    public function test_an_undelivered_order_is_told_the_window_starts_at_delivery(): void
    {
        $order = $this->order(null, 0);

        $this->assertSame(ReturnWindowPolicy::STATE_NOT_DELIVERED,
            ReturnWindowPolicy::forOrder($order->fresh())['state'], 'premise.');

        $this->assertStringContainsString('starts when this order is delivered', $this->form($order),
            'an undelivered order got no explanation of when its window begins.');
    }

    // =============================================================================================
    //  WHY THE PAYLOAD'S OWN KEYS ARE PASSED RATHER THAN RE-DERIVED
    // =============================================================================================

    /**
     * THE PREMISE THAT MAKES THE `$returnWindow` PARAMETER LOAD-BEARING, measured in both
     * directions rather than argued. `Order::order_detail()` computes the five window keys from the
     * MODEL; its array's `delivery_date` is the ACCESSOR's value, and the accessor returns null for
     * any `delivered_status` but `1`. So on a RETURNED order the two derivations disagree, and a
     * partial that re-derived from the payload would print *"no recorded delivery date"* on an
     * order that has one.
     */
    #[Test]
    public function test_premise_re_deriving_the_window_from_the_payload_really_disagrees(): void
    {
        /* Delivered, window closed, and then marked RETURNED -- the state a return dispute is in. */
        $order = $this->order(now()->subDays(60)->toDateString());

        DB::table('orders')->where('id', $order->id)->update(['delivered_status' => 3]);
        (new Order)->flushCache();

        $model = Order::find($order->id);

        $this->assertNull($model->delivery_date, sprintf(
            'premise (cause 1): the accessor must suppress delivery_date for delivered_status 3. '
            . 'It answered %s.', var_export($model->delivery_date, true)
        ));
        $this->assertNotNull($model->getAttributes()['delivery_date'],
            'premise (cause 1): the stored column must still hold the date.');

        $payload = Order::order_detail($order->id);

        /*
         * CAUSE 2, AND IT WAS FOUND BY THIS CASE FAILING RATHER THAN BY READING. The first version
         * of this test expected `delivery_date_not_recorded` and measured `not_delivered`: the
         * payload is a DIFFERENT SHAPE and does not carry `delivered_status` at all -- it speaks
         * `order_status` and `order_status_text`. So the policy reads null for the status before it
         * ever reaches the suppressed date. Both causes point the same way and the second is the
         * stronger one, so both are asserted and both are named in the partial's docblock.
         */
        $this->assertArrayNotHasKey('delivered_status', $payload,
            'premise (cause 2): the payload is expected not to carry the policy\'s status column. '
            . 'If it now does, re-measure the disagreement below and correct the recorded reason.');
        $this->assertArrayHasKey('return_window_state', $payload,
            'premise: the payload must carry the server\'s own answer, which is what is passed.');

        $fromTheModel = ReturnWindowPolicy::forOrder($model);
        $fromThePayload = ReturnWindowPolicy::forOrder($payload);

        $this->assertSame(ReturnWindowPolicy::STATE_CLOSED, $fromTheModel['state'],
            'the server\'s own answer is not "closed", so the disagreement below is not the one '
            . 'this case is about.');
        $this->assertSame(ReturnWindowPolicy::STATE_NOT_DELIVERED, $fromThePayload['state'],
            'RE-DERIVING FROM THE PAYLOAD AGREED WITH THE MODEL, so the `$returnWindow` parameter '
            . 'is indirection and the partial may read `$order` directly. If this assertion fails, '
            . 'the reason recorded in the partial and in refund_order.blade.php is wrong and must '
            . 'be corrected rather than left as a justification nothing supports.');
        $this->assertSame($fromTheModel['state'], $payload['return_window_state'],
            'the payload\'s own window key disagrees with the model, which would mean '
            . 'Order::order_detail() is not computing it from the model after all.');

        /* AND THE FORM SHOWS THE MODEL'S ANSWER, which is the property the parameter buys. */
        $html = $this->form($order);

        $this->assertStringContainsString(self::CLOSED_SENTENCE, $html,
            'the form printed the payload-derived answer instead of the server\'s own.');
        $this->assertStringNotContainsString('starts when this order is delivered', $html,
            'the form told the shopper their window has not started yet, on a DELIVERED and '
            . 'returned order whose window has closed -- the exact defect the parameter prevents.');
    }

    // =============================================================================================
    //  BILINGUAL AND BIDIRECTIONAL
    // =============================================================================================

    /**
     * ARABIC. The six sentences are already in both catalogues, so this asserts the FORM reaches
     * them rather than that the translation exists — a line rendered from `__()` in a view the
     * locale never reaches is the failure this catches.
     */
    #[Test]
    public function test_the_window_is_stated_in_arabic(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        /*
         * AN ARABIC STORE, WHICH IS THE PRODUCT'S OWN MECHANISM. Two earlier attempts measured an
         * English page and both are worth recording, because each looked right:
         *
         *   1. `app()->setLocale('ar')` in the test body. `themelanguage` runs on this route and
         *      resolves the locale PER REQUEST, so anything set beforehand is overwritten. A test
         *      that sets the locale itself cannot tell a translated view from an untranslated one.
         *   2. `?lang=ar`. That parameter is honoured only on INDEXABLE PUBLIC SEO ROUTES --
         *      `PublicLocales::forRequest()` returns null for any other route name, and
         *      `order.refund` is not one. So the query string was simply ignored.
         *
         * `ThemeLanguage`'s ladder for a route like this one is: the LANGUAGE cookie, then the
         * signed-in user, then `stores.default_language`, then the platform default. An Arabic
         * merchant's store is the real scenario and the last durable rung, so the fixture sets it.
         */
        $this->store->default_language = 'ar';
        $this->store->save();

        $raw = (string) trans('Returns closed on :date', [], 'ar');

        $this->assertNotSame('Returns closed on :date', $raw,
            'premise: the Arabic catalogue must really answer for this key.');

        $html = $this->form($order);

        /* The date differs, so the assertion is on the sentence's own stem. */
        $stem = trim((string) preg_replace('/:date.*$/u', '', $raw));

        $this->assertNotSame('', $stem, 'premise: the Arabic sentence has no stem to match on.');
        $this->assertStringContainsString($stem, $html,
            'the Arabic storefront did not state the closed window. The key resolves in `ar.json`, '
            . 'so this is the form not reaching it.');
    }

    /**
     * DIRECTION-SAFE BY CONSTRUCTION, asserted over the partial's own source rather than by
     * rendering twice. A one-sided margin or a hard text alignment is what breaks an RTL
     * storefront, and the partial is small enough that enumerating the SAFE set is exact: it may
     * use `mt-`/`mb-` (vertical) and nothing horizontal.
     */
    #[Test]
    public function test_the_window_partial_carries_no_direction_specific_styling(): void
    {
        $source = (string) file_get_contents(
            base_path('resources/views/front_end/pages/partials/return-window.blade.php')
        );

        /* Blade comments first: this file's own prose discusses text direction. */
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        foreach (['ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right', 'float-left', 'float-right'] as $banned) {
            $this->assertStringNotContainsString($banned, $source, sprintf(
                'the return-window partial uses `%s`, which pins the line to one side and so '
                . 'renders wrongly in the other text direction. The storefront is bilingual '
                . 'Arabic (RTL) and English (LTR); use a logical or vertical utility.', $banned
            ));
        }

        /* A positive control, so a partial emptied of all classes could not pass this. */
        $this->assertStringContainsString('text-sm', $source,
            'premise: the partial really carries the utility classes this case is scanning.');
    }

    /**
     * MEANING IN THE WORDS, NOT THE COLOUR — the property that makes the line survive dark mode,
     * asserted as the partial's own invariant. Claude B's verification found option names at
     * 1.00:1 white-on-white in a dark mode, and a status carried only by a colour is that failure
     * waiting to happen.
     */
    #[Test]
    public function test_every_state_is_carried_by_a_full_sentence(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());
        $html = $this->form($order);

        /* The closed state's two lines are whole sentences, not a badge or a bare date. */
        foreach ([self::CLOSED_SENTENCE, self::CARVE_OUT] as $sentence) {
            $this->assertStringContainsString($sentence, $html);
        }

        $this->assertMatchesRegularExpression('/data-return-window="closed"/', $html,
            'the state is not marked on the element, so no harness can find it.');
    }
    // =============================================================================================
    //  THE SHOPPER'S OWN ORDER PAGE -- the same journey, one screen earlier
    // =============================================================================================

    /** The order page over its real route; a full view here, not the form's JSON fragment. */
    private function orderPage(Order $order): string
    {
        /*
         * THE ID IS ENCRYPTED ON THIS ROUTE. `customerorder()` opens with `Crypt::decrypt()`, so a
         * plain id answers HTTP 500 (`DecryptException: The payload is invalid.`) -- diagnosed with
         * `withoutExceptionHandling()`, because the framework's handler turns it into a bare 500
         * that reads exactly like a broken view. Verified by stashing the view change and
         * re-running: the 500 was the FIXTURE, not the include. Note this is an ENCODING and not a
         * control -- CLAUDE.md records that APP_KEY is in git history and unrotated -- so it is
         * spelled this way to match the route, not because it protects anything.
         */
        $response = $this->actingAs($this->shopper, 'customers')
            ->get('/' . $this->store->slug . '/customerorder/' . Crypt::encrypt($order->id));

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: the shopper order page answered %d. Driven: GET /%s/customerorder/{id}.',
            $response->getStatusCode(), $this->store->slug
        ));

        return (string) $response->getContent();
    }

    #[Test]
    public function test_the_shoppers_order_page_states_a_closed_window_with_its_carve_out(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        $html = $this->orderPage($order);

        $this->assertStringContainsString('data-return-window="closed"', $html,
            'the shopper\'s own order page states nothing about the return window, which is the '
            . 'page they open to ask whether they can still send the order back.');
        $this->assertStringContainsString(self::CARVE_OUT, $html,
            'the order page said the window had closed with no statutory carve-out beside it.');
    }

    #[Test]
    public function test_the_shoppers_order_page_states_an_open_window(): void
    {
        $order = $this->order(now()->subDays(2)->toDateString());

        $html = $this->orderPage($order);

        $this->assertStringContainsString('data-return-window="open"', $html);
        $this->assertStringNotContainsString('data-return-window="closed"', $html,
            'an open window rendered as closed on the order page.');
    }

    /**
     * THE SAME PAYLOAD HAZARD, ASSERTED ON THIS SCREEN TOO, because the include is a second site
     * and a second site is a second chance to pass `$order`. On a delivered, window-closed, then
     * returned order the page must still say CLOSED; re-deriving from this view's array would say
     * the window has not started.
     */
    #[Test]
    public function test_the_order_page_shows_the_servers_answer_and_not_the_payloads(): void
    {
        $order = $this->order(now()->subDays(60)->toDateString());

        DB::table('orders')->where('id', $order->id)->update(['delivered_status' => 3]);
        (new Order)->flushCache();

        $html = $this->orderPage($order);

        $this->assertStringContainsString('data-return-window="closed"', $html,
            'the order page printed the payload-derived answer instead of the server\'s own.');
        $this->assertStringNotContainsString('data-return-window="not_delivered"', $html,
            'the page told the shopper their window has not started on an order delivered sixty '
            . 'days ago -- the defect the `$returnWindow` parameter exists to prevent.');
    }
}
