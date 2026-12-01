<?php

namespace Tests\Feature\Saas;

use App\Models\PlanOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SAAS-001` — «الفواتير» (*invoices*): WHAT THE ONE SURFACE CALLED `Invoice` ACTUALLY EMITS.
 * =================================================================================================
 *
 * `SAAS-001`'s four limbs are plans, trials, invoices and usage limits. Its row records three as
 * present and reports the fourth as *"measured — `resources/views/plans/receipt.blade.php` exists;
 * I did **not** locate a general plan-invoicing surface and do not claim one"*, and its next action
 * is to *"establish whether a plan invoice (as against a receipt view) is required before calling
 * this limb delivered."*
 *
 * THIS FILE IS THAT MEASUREMENT, AND THE ANSWER IS THAT NO PLATFORM-ISSUED INVOICE EXISTS. Driven
 * rather than read: the cell is rendered for each payment type and its output asserted.
 *
 *   - `plans/receipt.blade.php` is a **one-cell DataTable fragment**, not a page and not a
 *     document: `PlanOrderDataTable` renders it into the `receipt` column, whose title is
 *     `__('Invoice')`. It is reachable only from the plan-orders grid.
 *   - For `STRIPE` it emits an anchor to `$order->receipt` — **Stripe's own hosted receipt URL**, a
 *     third party's document that this platform neither issues nor stores.
 *   - For `bank_transfer` it emits an anchor to `asset($order->receipt)` — **the merchant's own
 *     uploaded payment slip**, i.e. the buyer's evidence of paying, which is the opposite document
 *     from an invoice.
 *   - For `manually` and the free-coupon case it emits **prose and no document at all**.
 *   - For **every other gateway** — and the application writes many distinct spellings into
 *     `plan_orders.payment_type` — it emits `-`.
 *
 * So the column labelled `Invoice` links to somebody else's document, the buyer's own document, or
 * nothing. There is no invoice **record**: no `plan_invoices` table and no invoice migration of any
 * kind (`ls database/migrations | grep -i invoice` is empty, measured), therefore no number series,
 * no issuer identity, no tax treatment and no line items.
 *
 * WHY THIS FILE DECIDES NOTHING. What a Store Syria subscription invoice must CONTAIN — an issuer
 * identity, a numbering series, whether tax applies and at what rate, retention, and whether the
 * merchant may download one per payment or per period — is commercial and legal policy. CLAUDE.md
 * §2 and the standing rule at the top of `OWNER-DECISION-PACKAGE.md` both forbid engineering
 * inventing it. So this test pins the measurement and `SAAS-001`'s invoicing limb is escalated,
 * not built. The cases below are `test_MEASURED_*` by this repository's convention: whoever builds
 * the invoice inverts them in the same change.
 */
final class PlanInvoiceSurfaceTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** Render the cell exactly as `PlanOrderDataTable` renders it. */
    private function cell(array $attributes): string
    {
        $order = new PlanOrder();
        $order->forceFill(array_merge([
            'order_id' => 'PO-' . $this->uniqueFixtureRef(),
            'payment_type' => 'STRIPE',
            'receipt' => 'https://pay.stripe.test/receipt/abc',
        ], $attributes));

        return trim(preg_replace('/\s+/', ' ', View::make('plans.receipt', ['order' => $order])->render()));
    }

    public function test_premise_the_invoice_column_is_this_view(): void
    {
        $source = $this->sourceWithoutComments('app/DataTables/PlanOrderDataTable.php');

        $this->assertStringContainsString("view('plans.receipt'", $source,
            'premise: the plan-orders grid still renders this view into a cell');
        $this->assertStringContainsString("'receipt' => ['title' => __('Invoice')]", $source,
            'premise: that cell is the column the operator reads as `Invoice`');
    }

    public function test_premise_no_invoice_record_exists_anywhere(): void
    {
        $migrations = glob(database_path('migrations/*.php')) ?: [];

        $invoiceMigrations = array_values(array_filter(
            $migrations,
            static fn (string $path): bool => stripos(basename($path), 'invoice') !== false
        ));

        $this->assertSame(
            [],
            array_map('basename', $invoiceMigrations),
            'AN INVOICE MIGRATION HAS APPEARED. `SAAS-001`\'s invoicing limb was escalated on the '
            . 'measurement that no invoice record exists at all; if one now does, this file and '
            . 'that escalation are both stale.'
        );
    }

    public function test_MEASURED_the_stripe_branch_links_a_third_partys_document(): void
    {
        $html = $this->cell(['payment_type' => 'STRIPE', 'receipt' => 'https://pay.stripe.test/r/1']);

        $this->assertStringContainsString('https://pay.stripe.test/r/1', $html,
            'the Stripe branch no longer emits the stored receipt URL');

        $this->assertStringNotContainsString('storesyria', strtolower($html),
            'TODAY this links a URL the gateway minted. A platform-issued invoice would be served '
            . 'by this platform; nothing here is.');
    }

    public function test_MEASURED_the_bank_transfer_branch_links_the_buyers_own_slip(): void
    {
        /*
         * THE STORED VALUE IS THE DISPLAY LABEL, NOT THE CONSTANT, and getting that wrong is how
         * this case first read as `-`. `BankTransferController` writes `__('Bank Transfer')` into
         * `plan_orders.payment_type`, and `PlanPaymentType::canonical()` folds the stored value
         * against the SPELLINGS, not against `self::BANK_TRANSFER` — `fold()` lowercases and
         * collapses whitespace but does not touch an underscore, so `'bank_transfer'` matches
         * nothing. Driving the constant would have had this case fall through to `-` and "prove"
         * the fall-through arm twice while never reaching the branch it is named for.
         */
        $html = $this->cell([
            'payment_type' => 'Bank Transfer',
            'receipt' => 'uploads/plan-slips/slip.png',
        ]);

        $this->assertStringContainsString('uploads/plan-slips/slip.png', $html,
            'THE BANK-TRANSFER BRANCH SHOWS THE MERCHANT\'S OWN UPLOAD under the heading '
            . '`Invoice`. A payment slip is the buyer\'s evidence of having paid; an invoice is the '
            . 'seller\'s demand for payment. They are opposite documents and this column calls one '
            . 'the other.');
    }

    public function test_MEASURED_the_manual_and_coupon_branches_emit_no_document(): void
    {
        foreach ([
            ['payment_type' => 'Manually', 'receipt' => null],
            ['payment_type' => 'STRIPE', 'receipt' => 'free coupon'],
        ] as $attributes) {
            $html = $this->cell($attributes);

            $this->assertStringNotContainsString('<a ', $html,
                'this branch has grown a link; it emitted prose only when the limb was escalated');
        }
    }

    /**
     * THE BRANCH THAT COVERS EVERY OTHER GATEWAY, AND THE REASON THE LABEL IS WRONG RATHER THAN
     * MERELY NARROW.
     *
     * The application writes many distinct spellings into `plan_orders.payment_type` — measured by
     * grepping the `'payment_type' =>` writes in `app/Http/Controllers` and `app/Services`:
     * `Razorpay`, `Paytm`, `Paystack`, `Mercado`, `Benefit`, `Aamarpay`, `coingate`, `Cashfree`,
     * `Skrill`, `Mollie`, `Midtrans`, `Flutterwave`, `Cybersource`, `SSLCommerz`, `paiementpro`,
     * `Paytr` and more. The view branches on two of them. A sample is driven here rather than the
     * whole census, because the claim is about the FALL-THROUGH arm and one gateway that reaches it
     * proves the arm is reachable; the census itself is in this file's docblock.
     */
    public function test_MEASURED_every_other_gateway_gets_no_invoice_at_all(): void
    {
        foreach (['Razorpay', 'Paystack', 'Flutterwave', 'Mollie', 'coingate', 'Benefit'] as $gateway) {
            $html = $this->cell(['payment_type' => $gateway, 'receipt' => 'whatever']);

            $this->assertSame(
                '<span class="d-flex gap-1 justify-content-center"> - </span>',
                $html,
                "`{$gateway}` falls through to `-`: a merchant who paid for a subscription through "
                . 'this gateway has NO invoice, no receipt and no explanation on the only surface '
                . 'the product calls `Invoice`. That is the measurement behind escalating '
                . 'SAAS-001\'s invoicing limb rather than calling it delivered.'
            );
        }
    }
}
