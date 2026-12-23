<?php

namespace Tests\Feature\Security;

use App\Models\Plan;
use App\Models\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\PaymentTypeColumnWrites;

/**
 * THE THIRD COMPARISON IN `plans/receipt.blade.php` — F153 corrected two of the three and left this
 * one, in the same file, under a comment that says the defect is fixed.
 * =================================================================================================
 *
 * `plans/receipt.blade.php` decides which receipt a plan purchase gets from `payment_type`. F153
 * routed the `Manually` and `Bank Transfer` arms through `App\Payments\PlanPaymentType`, so they
 * recognise the buyer's language. The STRIPE arm was left comparing the English literal, while
 * `StripePaymentController` writes that column through the translator — so a merchant who bought a
 * plan with a card while using the product in German stored `Strippen`, matched no arm, and got the
 * bare `-`: no invoice link, no explanation. FOURTEEN of the sixteen shipped locales translate it (every one but `en` and `ar`, whose key
 * P2.5-SET-03 had already removed)
 * (`de`/`nl` `Strippen`, `da` `Stribe`, `it` `Codice di sicurezza`, `pt`/`pt-br` `Cadeira`, `ru`
 * `СТРИП`, `zh` `子`, and six more). English was the only language the invoice link worked in.
 *
 * Ledger row **F116** measured the whole family and recorded it unfixed because a read-side map was
 * thought to need a production backfill. F153 then showed the read side can be taught instead — but
 * only where a spelling belongs to exactly one gateway, and
 * `StoredPaymentTypeIsLocaleIndependentTest::test_a_general_read_side_mapping_back_to_a_gateway_is_ambiguous`
 * measures that Stripe's does NOT: under `zh`, `子` is also `CoinGAte`, `Razorpay` and `Sspay`.
 *
 * SO THIS IS FIXED ON THE WRITE SIDE ONLY, FORWARD. The column stores the canonical literal from
 * now on, in every language, which is what F116 itself proposed (*"as Paystack now does"*).
 * **Rows written before this change keep their stored value and still show the bare `-`.** That
 * remains the owner's data decision and `test_a_row_written_before_this_change_is_unchanged` pins
 * it, so nobody reads this file as a claim that the history was repaired.
 *
 * THE VALUE UNDER TEST IS READ FROM THE WRITE SITE, NOT RESTATED HERE. A test that hardcoded
 * `'STRIPE'` would pass the moment somebody typed it and prove nothing about what the controller
 * stores. `storedValueFor()` parses the controller's own `payment_type` expression and evaluates it
 * under the locale, so the case tracks the source: if the write site changes shape to something it
 * cannot read, it fails and says so rather than quietly measuring the wrong thing.
 *
 * NO OUTBOUND CALL. `StripePaymentController`'s plan handler charges a card, so the handler itself
 * is never driven — CLAUDE.md records a lane sending a fabricated credential to a live provider from
 * this container. Only its stored VALUE is taken from source, exactly as
 * `PlanOrderApprovalLocaleTest` fabricates the row rather than driving `BankTransferController`.
 */
class PlanReceiptLinkSurvivesTheBuyersLanguageTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const WRITE_SITE = 'app/Http/Controllers/StripePaymentController.php';

    private const RECEIPT_URL = 'https://pay.example.test/receipt/abc123';

    /**
     * @dataProvider shippedLocaleProvider
     */
    public function test_a_card_plan_purchase_keeps_its_invoice_link_in_every_language(string $locale): void
    {
        $this->app->setLocale($locale);

        $stored = $this->storedValueFor($locale);
        $order = $this->planOrderPaidWith($stored, self::RECEIPT_URL);

        // PREMISE: the row really holds what that locale produces, so a case that passes because
        // both sides are English proves nothing.
        $this->assertSame($stored, $order->payment_type);

        $html = (string) view('plans.receipt', ['order' => $order])->render();

        $this->assertStringContainsString(
            self::RECEIPT_URL,
            $html,
            sprintf(
                'A card plan purchase stored as "%s" (locale %s) shows no invoice link. '
                . '`plans/receipt.blade.php` compares `payment_type` against the English literal, '
                . 'so the merchant\'s own receipt is unreachable from the plan-orders list.',
                $stored,
                $locale
            )
        );
    }

    /**
     * THE REPOSITORY ROOT IS COMPUTED, NOT RESOLVED THROUGH THE CONTAINER.
     *
     * A PHPUnit data provider runs BEFORE the application boots, so `resource_path()` fatals with
     * "Call to undefined method Illuminate\Container\Container::resourcePath()" — measured here,
     * and the same trap `StripsSourceComments` records. `dirname(__DIR__, 3)` is
     * `tests/Feature/Security` -> `tests/Feature` -> `tests` -> the repository root.
     */
    public static function shippedLocaleProvider(): array
    {
        $locales = [];

        foreach ((array) glob(dirname(__DIR__, 3) . '/resources/lang/*.json') as $file) {
            $name = basename((string) $file, '.json');

            if ($name !== 'language') {
                $locales[$name] = [$name];
            }
        }

        ksort($locales);

        return $locales;
    }

    /**
     * ANTI-VACUITY, AND THE FIRST VERSION OF IT DID NOT WORK — recorded because the mutation
     * roster is what found that out.
     *
     * The link must be drawn for a CARD purchase and for nothing else, so the mutation to beat is
     * the arm losing its payment-type test altogether. The free-coupon case below cannot see that
     * mutation: a coupon row's `receipt` IS the string `'free coupon'`, so the first arm stays
     * false on its other operand and the coupon branch answers either way. Measured —
     * `M9 … SURVIVED`. CLAUDE.md's rule for a survivor is to ask which input makes the two
     * behaviours disagree rather than to weaken the mutation, and this is it: a payment type that
     * matches NO arm, carrying a real receipt URL. Correct code falls through to the bare `-`;
     * the mutant links the receipt of every gateway.
     */
    public function test_a_payment_type_with_no_arm_is_not_given_the_card_invoice_link(): void
    {
        $this->app->setLocale('en');

        $order = $this->planOrderPaidWith('Paystack', self::RECEIPT_URL);

        $html = (string) view('plans.receipt', ['order' => $order])->render();

        $this->assertStringNotContainsString(
            self::RECEIPT_URL,
            $html,
            'The card-receipt arm is drawn for a payment type it was never written for, so the '
            . 'per-locale cases above would pass however that arm is spelled.'
        );
    }

    /**
     * ANTI-VACUITY, the other direction: the arm is conditional on the receipt too.
     */
    public function test_a_free_coupon_upgrade_still_explains_itself_instead_of_linking(): void
    {
        $this->app->setLocale('ar');

        $order = $this->planOrderPaidWith($this->storedValueFor('ar'), 'free coupon');

        $html = (string) view('plans.receipt', ['order' => $order])->render();

        $this->assertStringNotContainsString('fa-file-invoice', $html,
            'a 100% coupon upgrade has no provider receipt to link to.');
        $this->assertStringContainsString(__('discount coupon code.'), $html);
    }

    /**
     * THE HISTORY IS NOT REPAIRED, AND THAT IS DELIBERATE.
     *
     * A row written while `ar.json` still translated the brand holds `الشريط`. It keeps that value
     * — no migration rewrites a column a financial workflow reads — so it still falls through to
     * the bare `-`. Pinned so this file cannot be read as a claim that the backlog is cleared, and
     * so that the day an owner authorises a read-side map or a backfill, this case is the one that
     * goes red and points at the decision.
     */
    public function test_a_row_written_before_this_change_is_unchanged(): void
    {
        $this->app->setLocale('en');

        $order = $this->planOrderPaidWith('الشريط', self::RECEIPT_URL);

        $html = (string) view('plans.receipt', ['order' => $order])->render();

        $this->assertStringNotContainsString(
            self::RECEIPT_URL,
            $html,
            'A historical Arabic-spelled card purchase now resolves. If that is intended, the '
            . 'ambiguity measured in StoredPaymentTypeIsLocaleIndependentTest must have been '
            . 'resolved by an owner decision — record it before deleting this case.'
        );
    }

    /** The write site is still the one this file reads, and it is still a plan order. */
    public function test_premise_the_write_site_is_a_plan_order_column(): void
    {
        $writes = array_values(array_filter(
            PaymentTypeColumnWrites::all(base_path()),
            static fn ($write) => $write['file'] === self::WRITE_SITE
        ));

        $this->assertCount(2, $writes,
            'StripePaymentController no longer has exactly two payment_type column writes, the plan that costs '
            . 'nothing and the charged one, so storedValueFor() may be reading the wrong one.');

        $source = (string) file_get_contents(base_path(self::WRITE_SITE));

        $this->assertStringContainsString('PlanOrder::create(', $source,
            'PREMISE: this write is still the SaaS plan table. A write to `orders` would make the '
            . 'refund-rail measurements in StoredPaymentTypeIsLocaleIndependentTest a live defect.');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * What `StripePaymentController` stores for `payment_type` under `$locale`, derived from its
     * own expression.
     *
     * Only the two shapes this codebase uses are understood; anything else fails loudly rather than
     * guessing, because a helper that silently returned a default would make every case above pass.
     */
    private function storedValueFor(string $locale): string
    {
        $writes = array_values(array_filter(
            PaymentTypeColumnWrites::all(base_path()),
            static fn ($write) => $write['file'] === self::WRITE_SITE
        ));

        $this->assertCount(2, $writes, 'PREMISE: two payment_type column writes in ' . self::WRITE_SITE);
        $this->assertCount(1, array_unique(array_column($writes, 'expression')), 'PREMISE: both write the same word.');

        $expression = $writes[0]['expression'];

        if (preg_match("/^__\(\s*'([^']*)'\s*\)$/", $expression, $matches)) {
            return (string) trans($matches[1], [], $locale);
        }

        if (preg_match("/^'([^']*)'$/", $expression, $matches)) {
            return $matches[1];
        }

        $this->fail(
            'The payment_type write in ' . self::WRITE_SITE . ' is now `' . $expression . '`, a '
            . 'shape this test cannot evaluate. Teach it that shape rather than hardcoding a '
            . 'value — the point of reading the source is that the test follows the controller.'
        );
    }

    /**
     * `plan_name`, `price_currency` and `txn_id` are NOT NULL and `$fillable` omits several columns
     * the table declares, so the row is built with forceFill rather than create() — the same reason
     * `PlanOrderApprovalLocaleTest` does.
     */
    private function planOrderPaidWith(string $paymentType, string $receipt): PlanOrder
    {
        $merchant = $this->makeMerchant();

        $plan = Plan::create([
            'name' => 'Growth ' . uniqid(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => '',
            'trial' => 0,
            'trial_days' => 0,
        ]);

        $order = new PlanOrder();

        $order->forceFill([
            'order_id' => 'PO-' . uniqid(),
            'user_id' => $merchant->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'price' => $plan->price,
            'price_currency' => 'USD',
            'txn_id' => 'TXN-' . uniqid(),
            'payment_type' => $paymentType,
            'payment_status' => 'Succeeded',
            'receipt' => $receipt,
            'is_refund' => 0,
        ])->save();

        return $order->refresh();
    }
}
