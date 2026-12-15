<?php

namespace Tests\Feature\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycReview;
use App\Services\Kyc\KycValidity;
use App\Services\Kyc\KycWithdrawalRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `KYC-002` / `J31`'s SECOND LIMB — AN APPROVAL WITH NO DATE WAS PERMANENT.
 * =================================================================================================
 *
 * `KycVerification::isCurrent()` answers TRUE for an `approved` record whose `expires_on` is NULL,
 * which is correct — a record with no expiry has not expired. And `expires_on` was written by
 * whoever remembered to type into an OPTIONAL field on the approve form. Put together, the shipped
 * behaviour was *"an approval is forever unless a person typed a date"*, and every mechanism built
 * on the expiry — `KycRenewal::sweep()`, `dueForRenewal()`, the operator's lapse column and `D-29`'s
 * withdrawal restriction — was reading a fact nobody wrote.
 *
 * `test_premise_an_approval_with_no_period_and_no_date_never_lapses` is that measurement, kept as a
 * PERMANENT CONTROL rather than deleted once it was fixed: it drives the two authorities the
 * decision deliberately leaves without a period, so it both records the old behaviour and asserts
 * the new policy did not quietly extend to them.
 *
 * THE ORDERING IS THE DESIGN AND ALL THREE ARMS ARE DRIVEN: an explicit reviewer date beats the
 * period, the period beats nothing, and a record that already carries a date is not re-stamped.
 */
class ApprovalCarriesAValidityPeriodTest extends SecurityTestCase
{
    use RefreshDatabase;
    use MakesKycFixtures;

    /**
     * Approve a record with every document its authority asks for.
     *
     * The kinds are configured EMPTY for the two non-Store-Syria authorities by default, and an
     * empty list means `KycReview::missingKinds()` finds nothing outstanding — so those records
     * approve with no upload, which is the posture `config/kyc.php` states for them.
     */
    private function approve(KycVerification $record, ?string $expiresOn = null): KycVerification
    {
        $this->configureKycKinds((string) $record->subject_type, (string) $record->authority, []);

        return KycReview::decideVerification($record, $this->kycOperator(), KycReview::APPROVE, null, $expiresOn);
    }

    #[Test]
    public function test_premise_the_decision_is_what_the_config_says(): void
    {
        $this->assertSame(365, KycValidity::daysFor(KycAuthority::STORE_SYRIA));
        $this->assertNull(KycValidity::daysFor(KycAuthority::PAYMENT_PROVIDER));
        $this->assertNull(KycValidity::daysFor(KycAuthority::GOVERNMENT_LICENCE));

        $this->assertTrue(KycValidity::hasPeriod(KycAuthority::STORE_SYRIA));
        $this->assertFalse(KycValidity::hasPeriod(KycAuthority::PAYMENT_PROVIDER));

        $this->assertNull(KycValidity::daysFor('not_an_authority'), 'an unknown authority has no period');
    }

    #[Test]
    public function test_an_approval_with_no_date_expires_a_year_later(): void
    {
        Carbon::setTestNow('2026-03-01 11:00:00');

        [, $store] = $this->kycMerchantWithStore();

        $record = $this->approve($this->kycRecord($store, KycAuthority::STORE_SYRIA));

        $this->assertSame(
            '2027-03-01',
            $record->fresh()->expires_on?->toDateString(),
            'the reviewer left the date blank, so the authority period decides — and it is the one '
            . 'Store Syria performs itself'
        );

        Carbon::setTestNow('2027-03-01 23:59:00');
        $this->assertTrue($record->fresh()->isCurrent(), 'the last day is still current');

        Carbon::setTestNow('2027-03-02 00:01:00');
        $this->assertFalse($record->fresh()->isCurrent(), 'the day after is not');

        Carbon::setTestNow();
    }

    #[Test]
    public function test_premise_an_approval_with_no_period_and_no_date_never_lapses(): void
    {
        /*
         * THE OLD BEHAVIOUR, KEPT AS A CONTROL. This is exactly what every `store_syria` approval
         * did before the period existed, and it is still correct for the two authorities Store
         * Syria only RECORDS: inventing an expiry for a payment provider's own verification would
         * expire a record whose authority is somebody else's.
         */
        [, $store] = $this->kycMerchantWithStore();

        $record = $this->approve($this->kycRecord($store, KycAuthority::PAYMENT_PROVIDER));

        $this->assertNull($record->fresh()->expires_on);

        Carbon::setTestNow(now()->addYears(10));
        $this->assertTrue(
            $record->fresh()->isCurrent(),
            'a recorded third-party verification with no date does not lapse on the platform\'s clock'
        );
        Carbon::setTestNow();
    }

    #[Test]
    public function test_the_reviewers_own_date_beats_the_period(): void
    {
        Carbon::setTestNow('2026-03-01 11:00:00');

        [, $store] = $this->kycMerchantWithStore();

        $record = $this->approve($this->kycRecord($store, KycAuthority::STORE_SYRIA), '2026-06-30');

        $this->assertSame(
            '2026-06-30',
            $record->fresh()->expires_on?->toDateString(),
            'the reviewer is holding the document — a policy default that overrode them would be '
            . 'the product telling the person with the evidence that it knows better'
        );

        Carbon::setTestNow();
    }

    #[Test]
    public function test_a_date_already_on_the_record_is_not_restamped(): void
    {
        Carbon::setTestNow('2026-03-01 11:00:00');

        [, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->expires_on = '2026-05-05';
        $record->save();

        $this->approve($record);

        $this->assertSame(
            '2026-05-05',
            $record->fresh()->expires_on?->toDateString(),
            'the period fills a blank and does not overwrite a decision already recorded'
        );

        Carbon::setTestNow();
    }

    #[Test]
    public function test_a_rejection_stamps_no_expiry(): void
    {
        [, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $this->configureKycKinds((string) $record->subject_type, (string) $record->authority, []);

        KycReview::decideVerification($record, $this->kycOperator(), KycReview::REJECT);

        $this->assertNull(
            $record->fresh()->expires_on,
            'a rejection expires nothing: there is no approval to put a clock on, and a date here '
            . 'would read on the roster as a lapse that is about to happen'
        );
    }

    #[Test]
    public function test_the_lapse_the_period_creates_really_restricts_withdrawals(): void
    {
        /*
         * THE WHOLE POINT, END TO END. `D-29` restricts withdrawals on a LAPSE, and before this
         * limb a `store_syria` approval could never lapse unless somebody typed a date — so the
         * two pieces only connect through the period. This case is the join.
         */
        Carbon::setTestNow('2026-03-01 11:00:00');

        [, $store] = $this->kycMerchantWithStore();

        $this->approve($this->kycRecord($store, KycAuthority::STORE_SYRIA));

        $this->assertFalse(
            KycWithdrawalRestriction::blocks((int) $store->id),
            'the day it is approved it is current, so nothing is restricted'
        );

        Carbon::setTestNow('2027-03-05 09:00:00');

        $this->assertTrue(
            KycWithdrawalRestriction::blocks((int) $store->id),
            'a year and four days later the approval has lapsed and the money door closes — which '
            . 'is the consequence `D-29` ruled and the period is what makes it reachable'
        );

        Carbon::setTestNow();
    }

    #[Test]
    public function test_the_notice_says_which_of_the_two_states_it_is(): void
    {
        /*
         * A MERCHANT WHO CANNOT TELL A POLICY FROM AN OMISSION CANNOT PLAN. Both sentences are
         * asserted because an empty string for the second would read on the screen as "nothing is
         * known about renewal" — which is the state this closes, not a description of it.
         */
        $this->assertStringContainsString('one year', KycValidity::noticeFor(KycAuthority::STORE_SYRIA));
        $this->assertStringContainsString('No periodic renewal', KycValidity::noticeFor(KycAuthority::PAYMENT_PROVIDER));

        config(['kyc.validity_days.store_syria' => 60]);
        $this->assertStringContainsString('2 months', KycValidity::noticeFor(KycAuthority::STORE_SYRIA));

        config(['kyc.validity_days.store_syria' => 45]);
        $this->assertStringContainsString('45 days', KycValidity::noticeFor(KycAuthority::STORE_SYRIA));
    }

    #[Test]
    public function test_a_zero_or_negative_period_is_no_period_and_not_an_instant_lapse(): void
    {
        /*
         * THE TYPO CASE, AND IT IS A MONEY ONE. Read as "expires today", a `0` would stamp today's
         * date on every approval and `D-29` would close the withdrawal door for that authority
         * overnight — a configuration slip turning into a platform-wide money refusal. Read as "no
         * period", it restores the behaviour that was shipped for a year.
         */
        foreach ([0, -1, '0', 'twelve', 12.5, [], null] as $bad) {
            config(['kyc.validity_days.store_syria' => $bad]);

            $this->assertNull(
                KycValidity::daysFor(KycAuthority::STORE_SYRIA),
                'a period of ' . json_encode($bad) . ' is not a policy'
            );

            $this->assertNull(KycValidity::expiryFor(KycAuthority::STORE_SYRIA));
        }
    }
}
