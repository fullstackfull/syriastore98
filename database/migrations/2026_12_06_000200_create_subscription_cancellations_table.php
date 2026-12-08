<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SAAS-002 «الترقيات والتخفيضات والتجديد» — THE MERCHANT'S OWN CANCELLATION, WHICH DID NOT EXIST.
 *
 * **DEVELOPMENT AND TEST ONLY**, as every Phase 06 migration is; see
 * `2026_12_06_000100_create_plan_invoices_table.php`'s header for the reason.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT CANCELLING MEANT BEFORE THIS TABLE: NOTHING, AND NO SCREEN SAID SO.
 * -------------------------------------------------------------------------------------------------
 *
 * Measured. There is no auto-renewal in this product — no stored card, no recurring charge, no
 * scheduled job that bills anybody: a merchant pays for a period and
 * `AuthenticatedSessionController::store()` downgrades them to plan 1 at their next login once
 * `plan_expire_date` has passed plus the grace period. So a merchant who wanted to stop had exactly
 * one mechanism available: **stop paying and find out at the next login what that cost them.**
 *
 * **THIS TABLE DOES NOT STOP A CHARGE, AND MUST NEVER BE DESCRIBED AS DOING SO.** There is no
 * charge to stop. What it does is turn a silent lapse into a STATED, DATED AND REVERSIBLE decision:
 *
 *   - the merchant records that they will not renew, and the record has a date;
 *   - the product tells them, in figures taken from the free plan's own limits rather than from
 *     prose, exactly what changes on that date — which storefronts and staff seats switch off, and
 *     that nothing is deleted (`SAAS-006`);
 *   - service continues to the day they paid for. Cancellation is END-OF-TERM, never immediate,
 *     because an immediate cancellation would destroy paid-for time — the same money defect
 *     `J28` was raised about renewal, inverted;
 *   - and they may change their mind, which `resumed_at` records rather than deletes.
 *
 * -------------------------------------------------------------------------------------------------
 * HISTORY, NOT A FLAG, AND NOT A COLUMN ON `users`.
 * -------------------------------------------------------------------------------------------------
 *
 * A boolean on `users` would answer "is it cancelled" and nothing else. A merchant who cancels,
 * resumes and cancels again has made three decisions about money and the platform should be able to
 * say when each was taken and by whom — a support conversation about "I never cancelled" is
 * unanswerable from a flag. `cancelled_by` is recorded separately from `user_id` because a staff
 * member with the permission may take the decision for the account, and the two are different
 * facts.
 *
 * No unique index on `user_id`: the current state is the most recent row with a null `resumed_at`,
 * which is what `App\Support\Saas\SubscriptionCancellations::current()` reads.
 *
 * `effective_at` IS NULLABLE AND A NULL IS A FACT: the merchant holds a plan with no expiry
 * (`Unlimited`), so there is no date on which anything changes. Writing `now()` there would make
 * the product claim an end date nobody agreed to.
 *
 * No foreign key, and `down()` is a deliberate no-op: both for the reasons the invoice migration's
 * header gives. A record of a decision a merchant took about money must outlive the row it points
 * at, and a rollback in this repository has already destroyed 45 `cost_price` values.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_cancellations')) {
            return;
        }

        Schema::create('subscription_cancellations', function (Blueprint $table) {
            $table->id();

            /* The ACCOUNT whose subscription this is — always the tenant root. */
            $table->unsignedBigInteger('user_id')->index();

            /* The principal who took the decision, which may be a staff member. */
            $table->unsignedBigInteger('cancelled_by')->nullable();

            /* Snapshots, so the record states what was true when the decision was taken. */
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('plan_name', 191)->nullable();

            $table->timestamp('requested_at')->nullable();

            /* The day service ends: the merchant's own paid-through date at the moment they
               cancelled. Null for a plan with no expiry; see the header. */
            $table->date('effective_at')->nullable();

            /* Optional and never required. A merchant is not obliged to explain. */
            $table->string('reason', 500)->nullable();

            /* Changing their mind is recorded, not erased. */
            $table->timestamp('resumed_at')->nullable();
            $table->unsignedBigInteger('resumed_by')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Intentionally empty. See the header.
    }
};
