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
 * nothing. Every `test_MEASURED_*` case below is STILL TRUE of that cell and is left standing:
 * `plans/receipt.blade.php` was not changed, and a measurement of what it emits does not expire.
 *
 * WHAT DID CHANGE, 2026-12-06: THE INVOICE RECORD NOW EXISTS, SO ONE PREMISE IS INVERTED AND THIS
 * PARAGRAPH REPLACES THE ONE THAT SAID THERE IS NONE. That paragraph read *"There is no invoice
 * **record**: no `plan_invoices` table and no invoice migration of any kind … therefore no number
 * series, no issuer identity, no tax treatment and no line items"*, and
 * `test_premise_no_invoice_record_exists_anywhere` asserted it with the instruction that *"if one
 * now does, this file and that escalation are both stale"*. One does: `plan_invoices` (migration
 * `2026_12_06_000100`), produced by `App\Support\Saas\SubscriptionInvoices` and rendered by
 * `resources/views/subscription/invoice.blade.php`. The premise case is INVERTED rather than
 * deleted, per this repository's convention, and it now pins the record's existence and its
 * producer in the same shape.
 *
 * WHY THIS FILE STILL DECIDES NOTHING ABOUT POLICY, which was the reason for the escalation and is
 * the reason it is discharged this way rather than by inventing one. What a Store Syria
 * subscription invoice must CONTAIN — an issuer identity, a numbering series, whether tax applies
 * and at what rate, retention, and whether the merchant may download one per payment or per
 * period — is commercial and legal policy, which CLAUDE.md §2 and the standing rule at the top of
 * `OWNER-DECISION-PACKAGE.md` both forbid engineering inventing. The delivered record invents no
 * legal fact: every amount, the issuer identity and the plan are SNAPSHOTS stored at issue, and
 * the tax treatment is a **sentence** the platform configures rather than a rate this repository
 * computes — with the translated default rendered at read time, because a stored default freezes
 * in whichever language first rendered the document (measured).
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

    /**
     * INVERTED 2026-12-06, FROM `test_premise_no_invoice_record_exists_anywhere`.
     *
     * The old case asserted that `ls database/migrations | grep -i invoice` is EMPTY and said in
     * its own failure message that an invoice migration appearing makes this file and `SAAS-001`'s
     * escalation stale. It appeared; both were updated in the same change. The case is inverted
     * rather than deleted because the thing worth guarding has only changed direction: the
     * platform must have exactly one invoice record and one producer, and a second table or a
     * second writer is the drift this file is positioned to catch.
     */
    public function test_premise_the_platform_now_issues_its_own_invoice_record(): void
    {
        $migrations = glob(database_path('migrations/*.php')) ?: [];

        $invoiceMigrations = array_map('basename', array_values(array_filter(
            $migrations,
            static fn (string $path): bool => stripos(basename($path), 'invoice') !== false
        )));

        $this->assertSame(
            ['2026_12_06_000100_create_plan_invoices_table.php'],
            $invoiceMigrations,
            'THE INVOICE RECORD IS EXPECTED TO BE EXACTLY ONE TABLE. A second invoice migration '
            . 'means either a second record for the same document — two number series that will '
            . 'disagree — or a different document that should say so in its own name.'
        );

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('plan_invoices'),
            'the migration exists but the table does not build');

        /* THE PRODUCER IS NAMED, because a table without a single writer is how two surfaces start
           issuing numbers from the same series. `SubscriptionInvoices::issueFor()` is idempotent on
           `plan_orders.plan_order_id` UNIQUE, which is the property that makes a backfill safe. */
        $this->assertTrue(method_exists(\App\Support\Saas\SubscriptionInvoices::class, 'issueFor'),
            'the invoice producer named in this file\'s docblock has gone');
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
                . 'this gateway has NO invoice, no receipt and no explanation on the surface '
                . 'the PLAN-ORDERS GRID calls `Invoice`. That is the measurement behind escalating '
                . 'SAAS-001\'s invoicing limb, and it stands: the platform\'s own invoice now '
                . 'exists beside this cell (see the docblock) and this vendored cell is unchanged.'
            );
        }
    }
}
