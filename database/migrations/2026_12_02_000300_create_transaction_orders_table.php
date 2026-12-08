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
 * AND UNTIL 2026-12-02 THAT LAST SENTENCE WAS A FICTION, WHICH IS WHY IT IS CALLED OUT RATHER THAN
 * QUIETLY CORRECTED. `App\Support\Referrals\ReferralRewards` did not query this table at all: it
 * clamped a reversal against `customers.commission_amount`, a GROSS counter that no payout ever
 * reduces, so a referrer already paid in full still showed the full balance and the reversal
 * "recovered" money that had gone. An independent review found it; `GAP-1141` records it. The
 * reader now exists ({@see \App\Support\Referrals\ReferralRewards::paidOutTo()}) and this
 * migration's justification is true. A migration justified by a reader that does not exist is worse
 * than an unjustified one, because the next reader believes the control is there.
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
             * same mismatch `affiliate_transactions.company_id` carries.
             *
             * `status` IS AN UNTYPED INTEGER AND ITS VOCABULARY IS NOW CENSUSED RATHER THAN GUESSED
             * AT. This comment used to say *"the first-party reader therefore treats ANY row as
             * money that may already have left, which is the conservative direction"* -- and that
             * was wrong twice over: no such reader existed, and the reading is not conservative. A
             * merely REQUESTED payout has not left, so counting it would clamp a legitimate
             * reversal and write off recoverable money as a shortfall. Read from
             * `ProductAffiliateController`: `1` requested, `2` accepted (money gone), `0` rejected
             * -- either arm -- and a cancellation DELETES the row.
             * {@see \App\Support\Referrals\ReferralRewards::paidOutTo()} counts `2` alone, which is
             * what all three vendored readers do.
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
