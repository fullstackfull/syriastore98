<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `J37` — «سجل حركات» FOR REFERRALS. THE REWARD LOG, FOR DEVELOPMENT AND TEST.
 * =================================================================================================
 *
 * `MKT-005` is *"loyalty points, VIP and referrals, **with a transaction log**"*. This table is the
 * referral half of that log, and it is the reason this slice does not build a second one:
 * `ARCH-002` forbids a parallel engine and the recovered Phase 05 objective says the same thing in
 * the plan's own words — «دون إنشاء نظام محاسبي موازٍ», *without creating a parallel accounting
 * system*. One row per rewarded order, which is what makes a reversal possible at all: `MKT-006`
 * («عكس المكافآت عند الإلغاء والاسترداد») can only reverse an amount something recorded.
 *
 * THE FULL REASONING — why a host migration for a vendored table, why the basis is weaker than Gate
 * F's, why `hasTable()` is the right guard here and why `down()` is empty — is in
 * `2026_12_02_000100_create_affiliate_settings_table.php` and is not repeated.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE THINGS THIS DEFINITION DOES NOT FIX, EACH NAMED RATHER THAN SILENTLY INHERITED
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`company_id` IS A CUSTOMER ID.** The column is named for a different concept in another
 *      WorkDo product and holds `customers.id` here; `Utility::affiliateTransaction()` writes it as
 *      one. Renaming it in the host would diverge from the module.
 *   2. **`commission` IS AN `integer` PERCENTAGE**, not the money that was granted. So the log
 *      records the RATE and the order's `final_price`, and the amount is their product — which is
 *      recomputable and therefore reversible, but it is not what a reader of a reward log expects
 *      to find.
 *   3. **THERE IS NO UNIQUE KEY ON `(store_id, order_id)`**, so nothing in the schema stops two
 *      rows for one order. The first-party writer's idempotence is therefore a PREDICATE and not a
 *      constraint, which is a weaker guarantee under concurrency and is recorded as `GAP-961`
 *      rather than fixed here: adding a unique key the vendored module does not have would make
 *      this table's shape differ from the module's, which is the divergence the parity test exists
 *      to prevent.
 *
 * DEVELOPMENT AND TEST ONLY. `J37` authorises no production change and none has been made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('affiliate_transactions')) {
            return;
        }

        Schema::create('affiliate_transactions', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('order_id');
            $table->integer('product_order_id');
            $table->decimal('final_price', 15, 2)->default(0.0);
            $table->integer('commission');
            $table->integer('affiliate_code')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->timestamps();
        });
    }

    /** A DOCUMENTED NO-OP. A host migration must never drop a vendored table. */
    public function down(): void
    {
        // Intentionally empty.
    }
};
