<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SAAS-001 «الفواتير» — THE SUBSCRIPTION INVOICE RECORD, WHICH THIS PRODUCT HAD NONE OF.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as every migration added in Phase 06 is, and for the same
 * reason: who may run a migration against production is the owner's decision and is not a property
 * of this file. Nothing here has been run against production.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE BEFORE, MEASURED.
 * -------------------------------------------------------------------------------------------------
 *
 * `SAAS-001`'s four limbs are plans, trials, invoices and usage limits. Its traceability row says of
 * the third: *"`resources/views/plans/receipt.blade.php` is a one-cell DataTable fragment, and
 * driven per payment type it emits the GATEWAY's hosted receipt for `STRIPE`, the MERCHANT's own
 * uploaded slip for bank transfer, prose for manual and free-coupon, and `-` for every other
 * gateway; **zero** migrations name an invoice, so there is no number series, issuer identity, tax
 * treatment or line items. «الفواتير» is NOT delivered."*
 *
 * Re-measured in this pass: still true. `grep -il invoice database/migrations/*` matched nothing
 * about subscriptions, and the only thing a merchant could obtain for a payment they made to the
 * PLATFORM was a link to somebody else's document. This table is the missing record.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE INVOICE PER SETTLED `plan_orders` ROW, AND IT IS IMMUTABLE.
 * -------------------------------------------------------------------------------------------------
 *
 * `plan_order_id` is UNIQUE, so issuing is idempotent: a merchant refreshing their billing page
 * cannot mint a second document for one payment, and a replayed gateway return cannot either. The
 * repository never updates a row — an invoice is a statement of what was true when it was issued,
 * and a document that changes after the fact is not an invoice.
 *
 * EVERY COMMERCIAL FIELD IS A SNAPSHOT, deliberately, and that is the whole reason this is a table
 * rather than a view over `plan_orders` joined to `plans`. The plan can be renamed, re-priced or
 * deleted; the platform's own name and address can change. An invoice issued in March must still
 * say what it said in March. `plan_name`, `plan_price`, `plan_duration`, `issuer_name`,
 * `issuer_detail` and `currency_code` are therefore copied in at issue and never recomputed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NUMBER SERIES, AND WHY IT IS A COLUMN WITH A UNIQUE INDEX.
 * -------------------------------------------------------------------------------------------------
 *
 * `number` is `SS-<year>-<six digits>`, allocated per calendar year of issue. The unique index is
 * the control: two concurrent issues computing the same `max + 1` make the second INSERT fail
 * rather than produce two documents with one number, which is the failure mode an invoice series
 * cannot have. `App\Support\Saas\SubscriptionInvoices::issueFor()` retries on that collision.
 *
 * -------------------------------------------------------------------------------------------------
 * `tax_note` IS A SENTENCE, NOT A RATE, AND THAT IS A DELIBERATE REFUSAL TO INVENT A LEGAL FACT.
 * -------------------------------------------------------------------------------------------------
 *
 * A tax line needs a registration number, a jurisdiction and a rate, and the platform records none
 * of the three: nothing in `settings` or `plans` names a tax registration for the PLATFORM's own
 * sales (the `tax` tables are the MERCHANT's, applied to shopper orders). Inventing a rate on a
 * document a merchant may file is exactly the "never fabricate legal facts" line. So the column
 * carries the treatment as a stated sentence — by default "No tax has been applied to this
 * subscription charge." — and an owner who later registers for tax supplies the real text and
 * fields, which is an owner decision with a number attached and not a default.
 *
 * -------------------------------------------------------------------------------------------------
 * `user_id` CARRIES NO FOREIGN KEY, AND THE OMISSION IS THE POINT.
 * -------------------------------------------------------------------------------------------------
 *
 * `plan_orders.user_id` has `onDelete('cascade')`. An invoice is a financial record of a payment
 * the platform RECEIVED, so deleting the payer must not delete the platform's record of it — the
 * same reasoning `AuditLog` is built on, and the reason this project has already had a cascade
 * delete destroy an audit trail. The merchant's identity is snapshotted into `merchant_name` and
 * `merchant_email` so the document survives the row it refers to.
 *
 * `down()` IS A DELIBERATE NO-OP for the same reason: dropping this table destroys issued
 * documents, and a rollback in this repository has already destroyed 45 `cost_price` values
 * (`docs/GATE-F-VERIFIED-SCHEMA.md`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('plan_invoices')) {
            return;
        }

        Schema::create('plan_invoices', function (Blueprint $table) {
            $table->id();

            /* The series. Unique is the race control; see the header. */
            $table->string('number', 32)->unique();

            /* One invoice per payment. Unique makes issuing idempotent. No FK: see the header. */
            $table->unsignedBigInteger('plan_order_id')->unique();

            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('store_id')->nullable()->index();

            /* Snapshots of the payer, so the document outlives the row. */
            $table->string('merchant_name', 191)->nullable();
            $table->string('merchant_email', 191)->nullable();

            /* Snapshots of the platform, so the document outlives a settings change. */
            $table->string('issuer_name', 191);
            $table->text('issuer_detail')->nullable();

            /* Snapshots of the line item. */
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('plan_name', 191);
            $table->string('plan_duration', 32)->nullable();

            /* Money. DECIMAL and not float: an invoice total is quoted, not estimated.
               `plan_orders.price` is a float column (a MySQL `double`, measured), and the whole
               point of a snapshot is that this record states one exact figure. */
            $table->string('currency_code', 10);
            $table->decimal('gross_amount', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);
            $table->string('coupon_code', 100)->nullable();

            /* The period this payment bought, from `App\Support\Saas\PaidPeriod` — the existing
               authority, not a second copy of the arithmetic. Both nullable: an `Unlimited` plan
               buys no bounded term and saying so is honest, where a fabricated end date is not. */
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();

            $table->string('payment_type', 100)->nullable();
            $table->string('payment_status', 100)->nullable();

            /* A sentence, never a rate. See the header. */
            $table->string('tax_note', 255)->nullable();

            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Intentionally empty. See the header.
    }
};
