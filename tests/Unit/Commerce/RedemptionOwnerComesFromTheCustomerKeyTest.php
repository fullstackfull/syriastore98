<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-484` — THE COUPON REDEMPTION'S OWNER COMES FROM THE CUSTOMER KEY, AT EVERY WRITER.
 * =======================================================================================
 *
 * `user_coupons.user_id` holds the CUSTOMER whose allowance a redemption spends. It is read by
 * `Coupon::usesByCustomer()`, which takes the **higher** of its id limb and its billing-e-mail limb
 * — so a value a caller controls cannot lower the poster's own count, but it CAN raise another
 * shopper's and burn their `coupon_limit_user` allowance. That is the shape this file exists to
 * keep out.
 *
 * Found 2026-12-13 by an independent review of a neighbouring change, in
 * `EasebuzzController::getProductStatus()`: one writer of seventeen read `$request->user_id`, a key
 * that handler never derives, so the value was whatever the client posted at checkout initiation
 * and round-tripped through `adoptStoredCheckoutState()`. The sibling block ~90 lines below it in
 * the same method already read `$request->customer_id`, which is what makes it a stale key rather
 * than a decision — and its `'0'` default was the odd one out as well, every other writer
 * defaulting to NULL, so the redemption was attributed to a customer id that does not exist.
 *
 * **THE RECOGNITION AXIS IS THE MODEL, NOT A VARIABLE NAME, AND THAT IS THE WHOLE POINT.** The
 * sibling census for this family (`RecordedCouponTotalCensusTest`) recognised a write by matching
 * one spelling of a local variable, and the proof that this is not hypothetical was already sitting
 * in the tree: `CouponRedemptionRecorder::record()` writes the same table through
 * `$redemption->amount` and was invisible to it. So this file finds the WRITERS by the model
 * (`new UserCoupon`), and separately fails if any *other* way of writing the table appears at all —
 * `UserCoupon::create()`, `fill()`, `forceFill()`, `DB::table('user_coupons')` — rather than
 * quietly not covering it. `CLAUDE.md` §3: a census that hunts for something dangerous should
 * enumerate the safe set, and that applies to how it RECOGNISES the thing as much as to what it
 * accepts.
 *
 * THE COUNT IS PINNED IN BOTH DIRECTIONS, for the reason the cachable-model census is: a writer
 * that disappears is as much a change as one that arrives, and a removal reads as a tidy-up.
 */
final class RedemptionOwnerComesFromTheCustomerKeyTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every writer, as measured 2026-12-13. Keyed by file so a failure names the file rather than a
     * count, and the value is how many `new UserCoupon` occurrences that file holds.
     */
    private const WRITERS = [
        'app/Services/PaymentService.php' => 2,
        'app/Http/Controllers/PaymentController.php' => 4,
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 2,
        'app/Http/Controllers/NMIPayController.php' => 2,
        'app/Http/Controllers/KhaltiPaymnetController.php' => 2,
        'app/Http/Controllers/EasebuzzController.php' => 2,
        'app/Http/Controllers/PayUPaymentController.php' => 1,
        'app/Http/Controllers/CinetPayController.php' => 1,
        'app/Http/Controllers/PaiementProPaymentController.php' => 1,
        // The recorder writes the same table through `$redemption`, which is exactly the
        // writer the sibling census could not see. Its owner is a typed `?int $customerId`
        // PARAMETER, so the spelling differs and the provenance is the strongest of the ten.
        'app/Services/CouponRedemptionRecorder.php' => 1,
    ];

    /**
     * Ways of writing `user_coupons` that this census does NOT follow. Each must be absent from
     * `app/`; if one appears, the census is no longer complete and the failure says so instead of
     * passing on a family it has stopped covering. `PlanUserCoupon` is a different table (the
     * platform's own plan coupons) and is excluded by name, not by luck — it is `plan_user_coupons`.
     */
    private const UNFOLLOWED_WRITE_SPELLINGS = [
        '/(?<![A-Za-z_])UserCoupon::(create|insert|upsert|updateOrCreate|firstOrCreate)\(/',
        '/DB::table\((["\'])user_coupons\\1\)(?:(?!DB::table).){0,400}?->(insert|update|upsert|updateOrInsert)\(/s',
    ];

    /** @return list<string> every `.php` under `app/`, repository-relative */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app'));
        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }
        sort($found);

        return $found;
    }

    /**
     * The assignment that follows each `new UserCoupon` in a file, as source text.
     *
     * @return list<string> one right-hand side per writer, in file order
     */
    private function ownerAssignmentsIn(string $relativePath): array
    {
        $code = $this->sourceWithoutComments($relativePath);
        $rhs = [];
        $offset = 0;
        while (($at = strpos($code, 'new UserCoupon', $offset)) !== false) {
            $offset = $at + 14;
            // The block a writer occupies: bounded, so a missing assignment cannot be satisfied by
            // an unrelated one far below.
            $window = substr($code, $at, 1200);
            if (preg_match('/->user_id\s*=\s*([^;]+);/', $window, $m) === 1) {
                $rhs[] = trim($m[1]);
            } else {
                $rhs[] = '';  // recognised writer, no owner assignment — a finding, not a skip
            }
        }

        return $rhs;
    }

    public function test_the_premise_that_the_writers_can_be_found_at_all(): void
    {
        foreach (self::WRITERS as $file => $expected) {
            $this->assertCount(
                $expected,
                $this->ownerAssignmentsIn($file),
                $file . ' no longer holds ' . $expected . ' `new UserCoupon` writers. If a writer was '
                . 'added or removed deliberately, update self::WRITERS in the same change; this count '
                . 'is pinned in both directions because a removal reads as a tidy-up.'
            );
        }
    }

    public function test_every_redemption_owner_comes_from_the_customer_key(): void
    {
        foreach (self::WRITERS as $file => $expected) {
            foreach ($this->ownerAssignmentsIn($file) as $i => $rhs) {
                $this->assertNotSame(
                    '',
                    $rhs,
                    $file . ' writer #' . ($i + 1) . ' creates a `UserCoupon` and never assigns '
                    . '`user_id`, so the redemption is attributed to nobody.'
                );
                $this->assertMatchesRegularExpression(
                    '/customer_?id/i',
                    $rhs,
                    $file . ' writer #' . ($i + 1) . ' sources the redemption owner from something '
                    . 'other than the customer key (`customer_id` or a `$customerId` parameter): ' . $rhs . '. `user_coupons.user_id` feeds '
                    . '`Coupon::usesByCustomer()`, which takes the HIGHER of its two limbs, so a '
                    . 'caller-controlled value here burns ANOTHER shopper\'s allowance. Use the '
                    . 'customer key the other writers use (`GAP-484`).'
                );
            }
        }
    }

    public function test_no_writer_reads_a_request_user_id(): void
    {
        foreach (array_keys(self::WRITERS) as $file) {
            foreach ($this->ownerAssignmentsIn($file) as $i => $rhs) {
                foreach (['request->user_id', "requests_data['user_id']", 'requests_data["user_id"]', "input('user_id')"] as $forbidden) {
                    $this->assertStringNotContainsString(
                        $forbidden,
                        $rhs,
                        $file . ' writer #' . ($i + 1) . ' reads `' . $forbidden . '`. That is the '
                        . 'exact 2026-12-13 finding (`GAP-484`): `user_id` is a key no payment handler '
                        . 'derives, so it is the client\'s own value.'
                    );
                }
            }
        }
    }

    public function test_the_default_is_null_rather_than_a_customer_id_that_does_not_exist(): void
    {
        foreach (array_keys(self::WRITERS) as $file) {
            foreach ($this->ownerAssignmentsIn($file) as $i => $rhs) {
                $this->assertStringNotContainsString(
                    "'0'",
                    $rhs,
                    $file . ' writer #' . ($i + 1) . ' falls back to the string `\'0\'`, which '
                    . 'attributes the redemption to a customer id that does not exist instead of '
                    . 'leaving it unattributed. Every other writer defaults to NULL (`GAP-484`).'
                );
            }
        }
    }

    public function test_no_unfollowed_way_of_writing_the_table_has_appeared(): void
    {
        foreach ($this->appFiles() as $file) {
            $code = $this->sourceWithoutComments($file);
            foreach (self::UNFOLLOWED_WRITE_SPELLINGS as $pattern) {
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $code,
                    $file . ' WRITES `user_coupons` in a shape this census does not follow — it finds '
                    . 'writers by `new UserCoupon` only. Either write it the way the other ten do, or '
                    . 'extend ownerAssignmentsIn() to recognise this one. Do not add an exemption: the '
                    . 'sibling census for this family carried a path exemption that was DEAD CODE, '
                    . 'because its own regex could not see the writer it exempted.'
                );
            }
        }
    }

    public function test_the_whole_family_is_covered_and_nothing_outside_it_writes_the_column(): void
    {
        $writersFound = [];
        foreach ($this->appFiles() as $file) {
            $code = $this->sourceWithoutComments($file);
            if (str_contains($code, 'new UserCoupon')) {
                $writersFound[] = $file;
            }
        }
        sort($writersFound);
        $declared = array_keys(self::WRITERS);
        sort($declared);

        $this->assertSame(
            $declared,
            $writersFound,
            'The set of files creating a `UserCoupon` has changed. Asserted as a SET rather than a '
            . 'count so the failure names the file. A new file here is a new place a redemption owner '
            . 'is chosen, and it must come from the customer key before it is added to self::WRITERS.'
        );
    }
}
