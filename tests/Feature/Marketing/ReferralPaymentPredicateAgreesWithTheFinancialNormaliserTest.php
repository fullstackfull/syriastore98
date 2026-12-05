<?php

namespace Tests\Feature\Marketing;

use App\Services\OrderFinancialService;
use App\Support\Referrals\ReferralRewards;
use ReflectionMethod;
use Tests\TestCase;

/**
 * ONE QUESTION, TWO ANSWERERS, HELD IN AGREEMENT BY A TEST RATHER THAN BY HOPE.
 * =================================================================================================
 *
 * *"Has the money for this order arrived?"* is asked in two places, for two different payments:
 *
 *   `OrderFinancialService::normalizePaymentStatus()`  decides the MERCHANT's wallet credit
 *   `ReferralRewards::paymentHasSettled()`             decides the REFERRER's commission
 *
 * and `orders.payment_status` is free text written from many sites in half a dozen spellings (the
 * COUNT is not restated -- nothing asserted it, and it had three stale copies in this surface;
 * `GAP-1147`). CLAUDE.md
 * §4's rule is the reason this file exists: **a duplicated figure is only safe if something checks
 * it.** Eleven docblocks once carried a stale model-caching count and nothing asserted any of them.
 *
 * WHY THE DUPLICATION IS NOT COLLAPSED INSTEAD. The normaliser is `private` and returns one of SIX
 * states; making it public to serve one reader would widen the surface of the service that moves a
 * merchant's wallet, for a caller that only needs a boolean. The project has already made this
 * exact choice once -- `OrderFinancialService`'s own docblock records that *"the Lynomia commerce
 * API needs the two told apart and keeps its own map for that reason; the two are held in agreement
 * by a test rather than by hope."* This is that test, for the third reader.
 *
 * THE CENSUS IS NOT RE-WRITTEN EITHER. `Feature\Commerce\PaymentStatusNormalizationTest` already
 * measured every literal this codebase writes to a `payment_status` column, and which model owns
 * it; that private constant is read here by reflection, so there is ONE census and a new spelling
 * arrives in both files at once. A second hand-maintained list would be the hazard this file is
 * about.
 *
 * SO A DRIFT FAILS RATHER THAN PASSING. If somebody teaches the normaliser a new settled spelling
 * -- as happened for `'succeeded'`, which was missing for twenty gateways and cost every one of
 * them its wallet credit -- this file goes red until the referral predicate learns it too. And the
 * converse: a spelling added to the referral list and not to the normaliser fails just as loudly,
 * which is the direction that would pay a commission for money the platform does not think
 * arrived.
 */
final class ReferralPaymentPredicateAgreesWithTheFinancialNormaliserTest extends TestCase
{
    /**
     * Values outside the measured census, included because the two answers must agree about them
     * too: the default arm. `null` is the one that actually occurs -- the column is nullable.
     *
     * @var list<string|null>
     */
    private const OUTSIDE_THE_CENSUS = [
        null,
        '',
        ' ',
        'PAID ',
        ' paid',
        'Authorized',
        'part paid',
        'paid-in-full',
        'unpaid',
        'nonsense',
    ];

    private function normalise(?string $raw): string
    {
        $method = new ReflectionMethod(OrderFinancialService::class, 'normalizePaymentStatus');
        $method->setAccessible(true);

        return (string) $method->invoke(app(OrderFinancialService::class), $raw);
    }

    /** @return array<string, string> literal => owning model, from the measured census */
    private function census(): array
    {
        $property = new \ReflectionClass(\Tests\Feature\Commerce\PaymentStatusNormalizationTest::class);
        $known = $property->getConstant('KNOWN_WRITES');

        return is_array($known) ? $known : [];
    }

    /** Guards every assertion below against a census that could not be read. */
    public function test_the_premise_the_measured_census_can_be_read(): void
    {
        $census = $this->census();

        $this->assertGreaterThan(
            8,
            count($census),
            'PREMISE FAILED: `PaymentStatusNormalizationTest::KNOWN_WRITES` could not be read, so '
            . 'the agreement below is being asserted over an empty set. If that constant was '
            . 'renamed or removed, point this file at wherever the census moved to -- do not '
            . 'replace it with a second hand-written list.'
        );

        $this->assertContains(
            'succeeded',
            array_keys($census),
            'PREMISE FAILED: the census no longer names `succeeded`, which is the spelling whose '
            . 'absence from the normaliser cost twenty gateways their wallet credit. Either the '
            . 'census shrank or this file is reading the wrong constant.'
        );
    }

    /**
     * THE AGREEMENT, over every literal the codebase writes plus the unrecognised ones.
     *
     * Asserted in BOTH directions by construction: the expectation is derived from the normaliser's
     * own answer, so a spelling either service learns alone fails here.
     */
    public function test_the_two_answers_agree_about_every_payment_status_this_codebase_writes(): void
    {
        $values = array_merge(array_keys($this->census()), self::OUTSIDE_THE_CENSUS);

        $disagreements = [];

        foreach ($values as $value) {
            $financialSaysPaid = $this->normalise($value) === 'paid';
            $referralSaysPaid = ReferralRewards::paymentHasSettled($value);

            if ($financialSaysPaid !== $referralSaysPaid) {
                $disagreements[] = sprintf(
                    '%s: OrderFinancialService says %s, ReferralRewards::paymentHasSettled() says %s',
                    $value === null ? 'null' : var_export($value, true),
                    $financialSaysPaid ? 'PAID' : 'not paid',
                    $referralSaysPaid ? 'PAID' : 'not paid'
                );
            }
        }

        $this->assertSame([], $disagreements, sprintf(
            "The merchant's wallet and the referrer's commission disagree about whether money "
            . "arrived:\n  %s\n\n"
            . 'Both read the same free-text column. One of them is now crediting for a payment the '
            . 'other does not believe in, which is a money defect whichever way round it is. Teach '
            . "BOTH lists the spelling, in the same change.\n",
            implode("\n  ", $disagreements)
        ));
    }

    /**
     * AND THE AGREEMENT IS NOT VACUOUS. If the predicate answered `false` for everything the two
     * would still "agree" about every unpaid spelling, so this asserts that the shared set is
     * non-empty and that it really is the paid one.
     */
    public function test_the_agreement_covers_a_real_paid_set_and_a_real_unpaid_set(): void
    {
        $paid = [];
        $unpaid = [];

        foreach (array_merge(array_keys($this->census()), self::OUTSIDE_THE_CENSUS) as $value) {
            if (ReferralRewards::paymentHasSettled($value)) {
                $paid[] = $value;

                continue;
            }

            $unpaid[] = $value;
        }

        $this->assertGreaterThanOrEqual(
            4,
            count($paid),
            'the referral predicate answers PAID for fewer than four of the measured spellings, so '
            . 'the agreement above could be two near-empty sets agreeing with each other'
        );

        $this->assertGreaterThanOrEqual(
            4,
            count($unpaid),
            'the referral predicate answers PAID for almost everything, so it is not a predicate'
        );

        $this->assertTrue(ReferralRewards::paymentHasSettled('Paid'));
        $this->assertFalse(ReferralRewards::paymentHasSettled('Pending'));
    }
}
