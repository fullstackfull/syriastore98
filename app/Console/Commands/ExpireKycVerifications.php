<?php

namespace App\Console\Commands;

use App\Services\Kyc\KycRenewal;
use Illuminate\Console\Command;

/**
 * KYC-002's RENEWAL CLAUSE, as a maintenance pass. `php artisan kyc:expire`
 *
 * IT TAKES NO ARGUMENTS AND NO STORE, and that is a control rather than a simplification: there is
 * no parameter for a caller to put a request value into, and no route reaches it. `KycRenewal::sweep()`
 * is platform-wide by design — it is housekeeping over every tenant's dates, run from the console.
 *
 * AND NOTHING DEPENDS ON IT HAVING RUN. `KycVerification::isCurrent()` and `KycDocument::isCurrent()`
 * read the stored date, so a record whose expiry passed an hour ago is already not current. A missed
 * run therefore cannot GRANT anything; it only leaves the stored status, and the trail, behind. That
 * is deliberately the opposite way round from the projection pattern elsewhere in this codebase: a
 * projection the gate trusts is a projection whose staleness is an authorization bug.
 *
 * IT IS SCHEDULED DAILY, SINCE `J85` (2026-12-02), AND THIS PARAGRAPH USED TO SAY THE OPPOSITE.
 * It said *"how often a platform runs its compliance housekeeping is an operations decision"* and
 * refused to take it, which was the right refusal and is now spent: the owner answered
 * *"Authorize daily scheduled KYC expiry processing in development and test. Preserve audit
 * evidence. Do not invent new notification, suspension or entitlement policies."* The entry is in
 * `routes/console.php` beside the other four, and `KycExpirySweepCadenceTest` asserts the cadence is
 * daily and exactly daily — the ratchet that used to pin the absence now pins the grant, so a lane
 * that quietly makes it hourly reddens instead of succeeding.
 *
 * AND IT STILL TELLS NOBODY — `J85`'s second sentence. No merchant notification, no suspension, no
 * plan withdrawal; what a lapse COSTS is `D-P6-46` and is still open. The sweep's only outputs are
 * the stored status and one audit row per transition, and
 * `KycExpirySweepCadenceTest::test_the_sweep_notifies_nobody` fakes both transports and asserts
 * nothing leaves through either.
 *
 * `J85` AUTHORISES THIS IN DEVELOPMENT AND TEST. It is not a production deployment and implies none;
 * `php artisan schedule:run` in a server's crontab remains an unverified Phase 7 readiness item.
 */
class ExpireKycVerifications extends Command
{
    protected $signature = 'kyc:expire';

    protected $description = 'Mark verification documents and records whose expiry date has passed, and log each lapse.';

    public function handle(): int
    {
        $counts = KycRenewal::sweep();

        $this->info(sprintf(
            '%d document(s) and %d verification record(s) marked expired.',
            $counts['documents'],
            $counts['verifications']
        ));

        return self::SUCCESS;
    }
}
