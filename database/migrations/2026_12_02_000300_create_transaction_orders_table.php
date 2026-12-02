<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `J37` — REFERRAL PAYOUT REQUESTS, FOR DEVELOPMENT AND TEST.
 * =================================================================================================
 *
 * A referrer's request to be PAID what they have earned. It is the third piece of the substrate and
 * it is brought in with the other two because of what it does to a reversal: a commission that has
 * already been paid out cannot simply be taken back, and `MKT-006` («عكس المكافآت عند الإلغاء
 * والاسترداد») does not say what happens then. The first-party reversal therefore has to be able to
 * SEE the payouts, which needs this table present — and whether a balance may be driven negative is
 * a monetary policy, left configurable and unset and put to the owner as `J310`.
 *
 * NOTHING IN THIS SLICE WRITES TO IT. The payout request is raised by the vendored module's own
 * controller; the first-party reversal only reads it, to answer "how much of this referrer's
 * earnings has already left".
 *
 * THE FULL REASONING for a host migration over a vendored table is in
 * `2026_12_02_000100_create_affiliate_settings_table.php`.
 *
 * DEVELOPMENT AND TEST ONLY. `J37` authorises no production change and none has been made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('transaction_orders')) {
            return;
        }

        Schema::create('transaction_orders', function (Blueprint $table) {
            /*
             * `req_user_id` IS A CUSTOMER ID, named for a `User` in another WorkDo product -- the
             * same mismatch `affiliate_transactions.company_id` carries. `status` is an untyped
             * integer whose vocabulary lives only in the vendored controller; the first-party
             * reader therefore treats ANY row as money that may already have left, which is the
             * conservative direction.
             */
            $table->id();
            $table->decimal('req_amount', 15, 2)->default(0.0);
            $table->integer('req_user_id');
            $table->integer('status')->default(0);
            $table->date('date')->nullable();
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
