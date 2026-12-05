<?php

namespace Tests\Feature\Marketing;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GAP-962` — A FRACTIONAL REFERRAL RATE, AND THE MONEY THAT STAYS BEHIND WHEN IT IS REVERSED.
 * =================================================================================================
 *
 * The owner's authorisation of 2026-12-04: *"correct decimal precision for referral reward rates
 * and monetary balances. **Preserve legitimate fractional rewards. Do not round a 2.5% configured
 * rate into 3%. Do not lose fractional recoveries.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * THIS FILE MEASURES THE HALF OF `GAP-962` THAT THE SUITE *CAN* SEE, AND THAT IS NOT A TECHNICALITY
 * -------------------------------------------------------------------------------------------------
 *
 * `GAP-962` was recorded as a COLUMN-TYPE finding and its two evidence scripts
 * (`verify-referral-integer-balance-on-mysql.php`, `verify-referral-money-integer-columns-on-mysql.php`)
 * both say, correctly, that no PHPUnit test can see it: `phpunit.xml` runs SQLite, whose `INTEGER`
 * columns have type AFFINITY rather than a type, so `2.5` stored in one reads back as `2.5`.
 *
 * **THAT BLINDNESS IS WHAT HID A SECOND DEFECT, WHICH IS IN THE HOST'S OWN PHP AND IS FULLY VISIBLE
 * HERE.** Precisely *because* SQLite keeps the fraction, `rewardRule()` hands `grant()` a real 2.5
 * on every run of this suite — and the log write casts it:
 *
 *     'commission' => (int) $rule['percentage'],
 *
 * The grant is computed from the FULL rate and the log records the TRUNCATED one. The reversal then
 * recomputes the granted amount from the log row, by design, so for any rate that is not a whole
 * number the two disagree:
 *
 *     rate 2.5%, basket 1,000.00   granted 25.00   log row says 2   recovered 20.00
 *                                  balance left behind 5.00, and NO shortfall row, because the
 *                                  reversal believes it recovered everything it granted.
 *
 * So the referrer keeps a fifth of a reversed commission and the `J310` ledger — whose entire
 * purpose is to say how much money the clamp policy has cost — records nothing at all. That is the
 * opposite reading error from `GAP-1142`'s false shortfall, in the same ledger, and it is worse:
 * a false row over-states a known gap, while this one is money gone with no row of any kind.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY NO EXISTING CASE COULD HAVE CAUGHT IT
 * -------------------------------------------------------------------------------------------------
 *
 * `ReferralRewardsTest::rule()` declares `int $percentage`. Fifty cases drive it and every one of
 * them passes a whole number, for which `(int) $x === $x` and the two paths agree exactly. The
 * defect is not merely untested: the fixture is *structurally unable to express* it — the same
 * shape as that file's own recorded `payment_status` hole, where thirty cases measured an earn path
 * against an order whose payment state was unreadable.
 *
 * {@see self::test_the_control_a_whole_rate_reverses_exactly} is the control that keeps this file
 * honest: on the same code, the same basket and a whole rate, nothing is left behind. So every
 * failure below is about the fraction and not about the reversal being broken for everything.
 *
 * THE COLUMN TYPES THEMSELVES remain measurable only on a real engine, and they are measured there
 * — `verify-referral-decimal-precision-on-mysql.php` drives the prepared migration on MariaDB.
 */
final class ReferralFractionalRatePrecisionTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 5631;

    private int $nextOrderId = 9700;

    /** `forceCreate` through Eloquent: `Customer` is `Cachable` and a raw insert would be invisible. */
    private function customer(int $code = 0, int $usedCode = 0, float $balance = 0.0): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'c' . uniqid('', true) . '@example.com',
            'password' => 'x',
            'store_id' => self::STORE,
            'created_by' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => $balance,
        ]);
    }

    private function order(float $finalPrice): object
    {
        $id = ++$this->nextOrderId;

        DB::table('orders')->insert([
            'id' => $id,
            'store_id' => self::STORE,
            'product_order_id' => $id,
            'final_price' => $finalPrice,
            'payment_status' => 'Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('orders')->where('id', $id)->first();
    }

    /** `float $percentage`, which is the whole point: the existing helper types it `int`. */
    private function rule(float $percentage): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => 0,
            'is_enable' => 1,
            'store_id' => self::STORE,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /** @return array{granted: float, recovered: float, balance: float, shortfalls: int, recordedRate: float} */
    private function grantThenReverse(float $percentage, float $basket): array
    {
        $this->rule($percentage);

        $referrer = $this->customer(code: 414141);
        $buyer = $this->customer(code: 515151, usedCode: 414141);
        $order = $this->order($basket);

        $granted = ReferralRewards::grantFor($order, $buyer);
        $recordedRate = (float) DB::table('affiliate_transactions')
            ->where('order_id', $order->id)
            ->value('commission');

        $recovered = ReferralRewards::reverseFor($order, 'cancelled');

        return [
            'granted' => $granted,
            'recovered' => $recovered,
            'balance' => $this->balanceOf($referrer),
            'shortfalls' => AuditLog::query()
                ->where('action', ReferralRewards::SHORTFALL)
                ->where('subject_id', $order->id)
                ->count(),
            'recordedRate' => $recordedRate,
        ];
    }

    /**
     * THE PREMISE, AND IT IS THE ONE THING THIS WHOLE FILE RESTS ON.
     *
     * SQLite's affinity must really be keeping the fraction. If it ever stops, every case below
     * starts measuring a rate of `2` and passes for the wrong reason — the engine-hides-it failure
     * mode, arriving in the file written to exploit it.
     */
    public function test_the_premise_a_fractional_rate_survives_the_test_engine(): void
    {
        $this->rule(2.5);

        $this->assertSame(
            2.5,
            (float) DB::table('affiliate_settings')->where('store_id', self::STORE)->value('percentage'),
            'the test engine no longer keeps a fractional rate in this column, so every case in '
            . 'this file would now measure a whole rate and pass vacuously'
        );

        $this->assertSame(
            2.5,
            ReferralRewards::rewardRule(self::STORE)['percentage'] ?? 0.0,
            'the service no longer reads the rate at full precision, which is a different defect '
            . 'from the one this file measures'
        );
    }

    /**
     * «لا تفقد الاستردادات الجزئية» — DO NOT LOSE FRACTIONAL RECOVERIES.
     *
     * A 2.5% rate on a 1,000.00 basket. 25.00 is granted; 25.00 must come back.
     */
    public function test_a_fractional_rate_is_reversed_in_full(): void
    {
        $result = $this->grantThenReverse(2.5, 1000.00);

        $this->assertSame(25.00, $result['granted'],
            'premise: the grant itself must use the full rate, or this case is about the grant');

        $this->assertSame(25.00, $result['recovered'],
            'A FRACTIONAL COMMISSION WAS NOT FULLY RECOVERED. The reversal recomputes the granted '
            . 'amount from the log row, so a log row that records a TRUNCATED rate under-recovers '
            . 'by the fraction -- here ' . (25.00 - $result['recovered']) . ' of the referrer\'s '
            . 'commission stays behind on a reversed order.');

        $this->assertSame(0.00, $result['balance'],
            'the referrer kept ' . $result['balance'] . ' of a commission that was reversed, and '
            . 'nothing in the product will ever take it back');

        $this->assertSame(0, $result['shortfalls'],
            'AND NOTHING RECORDED IT. A shortfall row would at least put the gap in the `J310` '
            . 'ledger; an under-recovery the reversal believes was complete writes no row of any '
            . 'kind, so the money is gone and invisible.');
    }

    /** THE LOG ROW IS THE AUTHORITY THE REVERSAL READS, so it must record the rate it was given. */
    public function test_the_log_row_records_the_configured_rate_at_full_precision(): void
    {
        $result = $this->grantThenReverse(2.5, 1000.00);

        $this->assertSame(2.5, $result['recordedRate'],
            '`affiliate_transactions.commission` recorded ' . $result['recordedRate'] . ' for a '
            . 'configured rate of 2.5. `MKT-005`\'s transaction log is the record the reversal '
            . 'recomputes from, so a rate it rounds is a reversal that cannot be right.');
    }

    /**
     * THE CONTROL. Same code, same basket, a WHOLE rate: nothing is left behind.
     *
     * Without this, a failure above could be the reversal being broken for every rate, which is a
     * different and larger defect.
     */
    public function test_the_control_a_whole_rate_reverses_exactly(): void
    {
        $result = $this->grantThenReverse(3.0, 1000.00);

        $this->assertSame(30.00, $result['granted']);
        $this->assertSame(30.00, $result['recovered']);
        $this->assertSame(0.00, $result['balance']);
        $this->assertSame(0, $result['shortfalls']);
    }

    /**
     * A RATE WITH TWO DECIMAL PLACES, which is what `decimal(5,2)` buys and the thing a merchant
     * setting "2.25%" is actually asking for.
     */
    public function test_a_two_place_rate_is_granted_and_reversed_exactly(): void
    {
        $result = $this->grantThenReverse(2.25, 400.00);

        $this->assertSame(9.00, $result['granted']);
        $this->assertSame(9.00, $result['recovered']);
        $this->assertSame(0.00, $result['balance']);
    }

    /**
     * AND THE CENTS SURVIVE THE BALANCE. 2.5% of 123.50 is 3.0875 -> 3.09.
     *
     * On the test engine this case is about the ARITHMETIC only; whether the stored column can hold
     * 3.09 is a question about MySQL and is measured by the real-engine harness. Both are needed:
     * this one fails if the service ever starts rounding to whole units in PHP, which no column
     * change would fix.
     */
    public function test_a_commission_with_cents_is_granted_and_reversed_exactly(): void
    {
        $result = $this->grantThenReverse(2.5, 123.50);

        $this->assertSame(3.09, $result['granted'], 'round(3.0875, 2) is 3.09');
        $this->assertSame(3.09, $result['recovered']);
        $this->assertSame(0.00, $result['balance']);
        $this->assertSame(0, $result['shortfalls'],
            'a fully recovered commission must record no shortfall -- `GAP-1142` is the false row '
            . 'in the other direction and this is the case that would show it coming back');
    }

    /**
     * THE RATE IS CARRIED AT THE COLUMN'S OWN SCALE, WHICH IS WHAT MAKES THE TWO PATHS AGREE EVEN IF
     * THE TWO COLUMNS EVER STOP AGREEING.
     *
     * `ReferralRewards::RATE_SCALE` rounds the configured rate once, in `rewardRule()`, so the value
     * the grant's arithmetic uses is the value written to `affiliate_transactions.commission`. The
     * prepared migration gives both columns `decimal(5,2)` and the engine would keep them equal by
     * itself — but those are two VENDORED-owned columns, and "upstream will widen them together" is
     * a premise this codebase does not control. An upstream `percentage` of `decimal(8,4)` against a
     * `commission` of `decimal(5,2)` is the fractional-recovery defect again, silently.
     *
     * THE TEST ENGINE CANNOT SHOW THAT DISAGREEMENT (its affinity keeps whatever it is handed), so
     * this case pins the CONTRACT instead: a rate carrying more places than the log row can hold is
     * read at the log row's scale, by both paths, so neither can drift from the other. Mutating the
     * `round()` in `rewardRule()` back to a bare `(float)` cast fails here.
     */
    public function test_a_rate_with_more_places_than_the_log_row_holds_is_read_at_the_log_rows_scale(): void
    {
        $this->rule(2.5675);

        $this->assertSame(
            2.57,
            ReferralRewards::rewardRule(self::STORE)['percentage'] ?? 0.0,
            'the configured rate is not normalised to the scale the reward log stores, so a rate '
            . 'with more decimal places than `affiliate_transactions.commission` can hold would be '
            . 'granted at one value and recovered at another'
        );

        $referrer = $this->customer(code: 616161);
        $buyer = $this->customer(code: 717171, usedCode: 616161);
        $order = $this->order(1000.00);

        $granted = ReferralRewards::grantFor($order, $buyer);

        $this->assertSame(25.70, $granted, 'the grant must use the normalised rate, not the raw one');

        $this->assertSame(
            2.57,
            (float) DB::table('affiliate_transactions')->where('order_id', $order->id)->value('commission'),
            'and the log must record the same normalised rate'
        );

        $this->assertSame(25.70, ReferralRewards::reverseFor($order, 'cancelled'));
        $this->assertSame(0.00, $this->balanceOf($referrer));
    }

}
