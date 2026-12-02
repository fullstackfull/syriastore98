<?php

namespace Tests\Unit\Saas;

use App\Support\Saas\RenewalAnchor;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * THE PREMISE OWNER RULING `J28` RESTS ON: NO CALLER MAY FORGE THE SAME-PLAN TEST.
 * =================================================================================================
 *
 * `App\Support\Saas\RenewalAnchor` preserves unused paid time only for a **same-plan** renewal, and
 * it decides that from the subject's `plan_id` as it stands when `User::assignPlan()` is entered.
 * That value is a premise, not a fact: a caller that writes `$user->plan_id = <the plan being
 * bought>` before the call makes the test true for a plan CHANGE, and the merchant is then handed
 * the old plan's remainder on top of the new plan's period — entitlement nobody bought.
 *
 * **IT HAD ALREADY HAPPENED ONCE.** Measured 2026-12-02 across `app/` and `packages/`: of **99**
 * `->assignPlan(` invocations with a variable receiver, exactly **ONE** wrote the receiver's own
 * `plan_id` beforehand — `PlanRequestController::acceptRequest()`, three lines above the call and
 * followed by a `save()`, so even re-reading the row could not recover the previous plan. The write
 * was redundant (`assignPlan()` sets and saves `plan_id` itself) and is gone; this census is what
 * stops the next caller reintroducing it, because nothing else would notice — the symptom is a
 * silently generous expiry on an operator screen.
 *
 * **THE RECEIVER IS THE KEY, AND A NAIVE CENSUS REPORTS 37 WHERE THERE IS 1.** `->plan_id\s*=`
 * matches `$order->plan_id` and `$planorder->plan_id` in 36 gateway returns — the **PlanOrder's**
 * column, which has nothing to do with the subject's entitlement. So the scan resolves the variable
 * the call is made ON and asks only about that one. Keying on the spelling instead of on the
 * receiver is the census failure mode CLAUDE.md §3 records.
 *
 * **BOTH DIRECTIONS.** A census over an empty population passes forever, so the reachability half
 * asserts that the scan really found the invocations it claims to have read. A rename of
 * `assignPlan()` would otherwise make this file green while measuring nothing.
 */
final class RenewalAnchorPremiseTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every `$receiver->assignPlan(` invocation in `app/` and `packages/`, as
     * `['file', 'receiver', 'wrote the receiver\'s plan_id first']`.
     *
     * COMMENT-STRIPPED, and that is load-bearing here rather than decorative: the removal above is
     * explained in a comment that quotes `$user->plan_id = $plan_request->plan_id;` verbatim, so a
     * census reading comments would be satisfied — or rather broken — by the prose about the thing
     * it measures. CLAUDE.md §3 has eight instances of exactly that.
     *
     * @return array<int, array{file: string, receiver: string, forged: bool}>
     */
    private function invocations(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (['app', 'packages'] as $tree) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                /*
                 * PRE-FILTERED ON THE RAW BYTES, for two reasons that are both about the shared
                 * stripper rather than about speed. `sourceWithoutComments()` asserts the file does
                 * not strip to nothing -- a correct guard, since a stripper that eats a file makes
                 * every absence assertion a free pass -- and `packages/` contains files that are
                 * only a licence header, so stripping the whole of both trees fails on a file this
                 * census does not care about. It also files one `assertFileExists` per file, which
                 * over 70 vendored modules is tens of thousands of assertions to answer a question
                 * about 74 files. A raw `str_contains` cannot be fooled in the direction that
                 * matters: it is a SUPERSET of the comment-stripped population, so a file whose
                 * only mention is in prose is still read and then correctly found to hold no
                 * invocation.
                 */
                if (! str_contains((string) file_get_contents($file->getPathname()), '->assignPlan(')) {
                    continue;
                }

                $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
                $code = $this->sourceWithoutComments($relative);

                if (! preg_match_all('/(\$[A-Za-z_][A-Za-z0-9_]*)->assignPlan\(/', $code, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                foreach ($matches[1] as $index => $capture) {
                    $receiver = $capture[0];
                    $at = $matches[0][$index][1];

                    /*
                     * THE WINDOW IS THE ENCLOSING FUNCTION, NOT A FIXED CHARACTER COUNT. A fixed
                     * look-back is the "dangerous spellings" shape one level down: 1,500 characters
                     * happens to cover the one real site and would miss a write placed 1,600 back.
                     * Back to the previous `function ` keyword, which is where a local variable
                     * could first have been assigned.
                     */
                    $functionStart = strrpos(substr($code, 0, $at), 'function ');
                    $window = substr($code, $functionStart === false ? 0 : $functionStart, $at - ($functionStart === false ? 0 : $functionStart));

                    $found[] = [
                        'file' => $relative,
                        'receiver' => $receiver,
                        'forged' => (bool) preg_match(
                            '/' . preg_quote($receiver, '/') . '->plan_id\s*=(?!=)/',
                            $window
                        ),
                    ];
                }
            }
        }

        return $found;
    }

    #[Test]
    public function test_no_caller_writes_the_subjects_plan_id_before_assigning(): void
    {
        $forged = [];

        foreach ($this->invocations() as $invocation) {
            if ($invocation['forged']) {
                $forged[] = $invocation['file'] . ' (' . $invocation['receiver'] . ')';
            }
        }

        $this->assertSame(
            [],
            $forged,
            "A CALLER WRITES THE SUBJECT'S plan_id BEFORE CALLING assignPlan().\n"
            . "Owner ruling J28 preserves unused paid time for a SAME-PLAN renewal only, and\n"
            . "App\\Support\\Saas\\RenewalAnchor decides that from plan_id as assignPlan() finds it.\n"
            . "Writing the plan being bought into that column first makes the test true for a plan\n"
            . "CHANGE, so the merchant keeps the old plan's remainder on top of the new plan's\n"
            . "period -- entitlement nobody bought, on an operator screen, with no other symptom.\n"
            . "assignPlan() sets and saves plan_id itself, so the write is redundant: delete it.\n"
            . 'Found: ' . json_encode($forged)
        );
    }

    /** The reachability half: the scan read a real population, so the pass above is not vacuous. */
    #[Test]
    public function test_the_scan_really_found_the_assign_plan_invocations(): void
    {
        $invocations = $this->invocations();

        $this->assertGreaterThan(
            80,
            count($invocations),
            'PREMISE: the scan found almost no `$x->assignPlan(` invocations, so the census above '
            . 'passed over an empty set. 99 were measured on 2026-12-02; a collapse to nearly zero '
            . 'means the method was renamed or the trees moved, not that the codebase got safer.'
        );

        $this->assertContains(
            'app/Http/Controllers/PlanRequestController.php',
            array_column($invocations, 'file'),
            'PREMISE: the one file that really did forge the same-plan test is no longer in the '
            . 'scanned population, so this census can no longer see the shape it exists for.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The policy itself, with no database and no clock.
     * ---------------------------------------------------------------------------------------------
     */

    private function plan(int $id): \App\Models\Plan
    {
        $plan = new \App\Models\Plan();
        $plan->id = $id;
        $plan->duration = 'Month';

        return $plan;
    }

    #[Test]
    public function test_a_same_plan_renewal_with_live_time_is_measured_from_that_expiry(): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');

        $this->assertSame(
            '2026-12-16',
            RenewalAnchor::forAssignment($this->plan(7), 7, '2026-12-16', null, $now)->format('Y-m-d')
        );
    }

    /**
     * EVERY WAY THE POLICY MUST FALL BACK TO `now()`, in one case, because a test for any one of
     * them alone passes against code that answers the same way to all of them.
     *
     * @return array<string, array{mixed, mixed}>
     */
    public static function nonAccumulating(): array
    {
        return [
            'a different plan'                  => [9, '2026-12-16'],
            'no held plan at all'               => [null, '2026-12-16'],
            'an empty held plan'                => ['', '2026-12-16'],
            'an expiry that has passed'         => [7, '2026-11-25'],
            'no expiry'                         => [7, null],
            'a blank expiry'                    => [7, '   '],
            'an unreadable expiry'              => [7, '1999-99-99'],
            "MySQL's zero-date sentinel"        => [7, '0000-00-00 00:00:00'],
            'free text where a date belongs'    => [7, 'Yearly'],
        ];
    }

    #[DataProvider('nonAccumulating')]
    #[Test]
    public function test_nothing_else_accumulates(mixed $heldPlanId, mixed $heldExpiry): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');

        $this->assertNull(
            RenewalAnchor::preservedPaidThrough($this->plan(7), $heldPlanId, $heldExpiry, $now),
            'this state has no unused PAID time to preserve, so the period must run from now()'
        );

        $this->assertSame(
            $now->format('Y-m-d H:i:s'),
            RenewalAnchor::forAssignment($this->plan(7), $heldPlanId, $heldExpiry, null, $now)
                ->format('Y-m-d H:i:s')
        );
    }

    /**
     * THE EXPIRY DAY ITSELF IS PRESERVED, AND IT IS A NO-OP RATHER THAN A CLIFF.
     *
     * `SubscriptionLifecycle` treats the expiry date as the LAST DAY OF SERVICE, so an expiry dated
     * today has not passed and is preserved. The anchor is then today's midnight and
     * `addMonths(1)` writes the same `Y-m-d` that `now()->addMonths(1)` would have — which is why
     * the boundary needs no special case. Asserted rather than reasoned about, because this project
     * has already paid for a five-way disagreement on this exact boundary.
     */
    #[Test]
    public function test_an_expiry_dated_today_is_preserved_and_agrees_with_now(): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');

        $preserved = RenewalAnchor::preservedPaidThrough($this->plan(7), 7, '2026-11-26', $now);

        $this->assertNotNull($preserved, 'an expiry dated today is still live, so it is preserved');
        $this->assertSame(
            $now->addMonths(1)->format('Y-m-d'),
            $preserved->addMonths(1)->format('Y-m-d'),
            'on the boundary day the two rules must write the same date'
        );
    }

    /**
     * A PRESERVED ANCHOR IS NEVER BEFORE `now()`. The property that makes `J28` safe to apply with
     * no floor: a renewal can only move an expiry outward, never back.
     */
    #[Test]
    public function test_a_preserved_anchor_is_never_earlier_than_now(): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');

        foreach (['2026-11-26', '2026-11-27', '2026-12-16', '2030-01-01'] as $expiry) {
            $preserved = RenewalAnchor::preservedPaidThrough($this->plan(7), 7, $expiry, $now);

            $this->assertNotNull($preserved, $expiry . ' is live and should have been preserved');
            $this->assertGreaterThanOrEqual(
                $now->startOfDay()->format('Y-m-d'),
                $preserved->format('Y-m-d'),
                'a preserved anchor earlier than today would make a renewal SHORTEN a subscription'
            );
        }
    }

    /** No resolvable plan means no same-plan question, so nothing accumulates. */
    #[Test]
    public function test_a_missing_plan_accumulates_nothing(): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');

        $this->assertNull(RenewalAnchor::preservedPaidThrough(null, 7, '2026-12-16', $now));
        $this->assertSame(
            $now->format('Y-m-d H:i:s'),
            RenewalAnchor::forAssignment(null, 7, '2026-12-16', null, $now)->format('Y-m-d H:i:s')
        );
    }

    /**
     * AN EXPLICIT ANCHOR WINS OVER THE PRESERVED EXPIRY, AND THAT ORDERING IS THE SAFE ONE.
     *
     * The explicit anchor exists for `GAP-1193`: the replay guard says "this payment bought a
     * period measured from HERE". If the preserved expiry won instead, a replay by a merchant with
     * live time would be measured from that expiry and GAIN a period — the defect the anchor was
     * added to bound, arriving through the parameter meant to close it.
     */
    #[Test]
    public function test_an_explicit_anchor_wins_over_a_preserved_expiry(): void
    {
        $now = CarbonImmutable::parse('2026-11-26 12:00:00');
        $purchased = CarbonImmutable::parse('2026-11-06 09:00:00');

        $this->assertSame(
            '2026-11-06',
            RenewalAnchor::forAssignment($this->plan(7), 7, '2026-12-16', $purchased, $now)
                ->format('Y-m-d'),
            'an explicit anchor must not be overridden by the preserved expiry: that would turn the '
            . 'bound on a replay into a grant'
        );
    }

    /**
     * ONLY A `CarbonInterface` IS AN ANCHOR. The safe set, enumerated — every other shape is
     * ignored by default, including the one nobody thought of.
     *
     * @return array<string, array{mixed}>
     */
    public static function notAnchors(): array
    {
        return [
            'a plan duration'                 => ['Month'],
            'a payment frequency'             => ['monthly'],
            'a future date string'            => ['2099-01-01'],
            'a past date string'              => ['1970-01-01'],
            'an ISO datetime string'          => ['2099-01-01T00:00:00+00:00'],
            'an integer timestamp'            => [4070908800],
            'a numeric string'                => ['4070908800'],
            'an array'                        => [['2099-01-01']],
            'a float'                         => [1.5],
            'true'                            => [true],
            'a DateTime, which is NOT Carbon' => [new \DateTimeImmutable('2099-01-01')],
        ];
    }

    #[DataProvider('notAnchors')]
    #[Test]
    public function test_only_a_carbon_instance_is_honoured_as_an_anchor(mixed $value): void
    {
        $this->assertNull(
            RenewalAnchor::explicitAnchor($value),
            'this value was accepted as the moment a paid period is measured from. Twelve live '
            . 'call sites already pass a second argument to assignPlan() and nine of them take it '
            . 'straight off the HTTP request, so anything but a CarbonInterface instance must be '
            . 'ignored.'
        );
    }

    /** And a real Carbon in either flavour IS honoured, so the case above is not vacuous. */
    #[Test]
    public function test_both_carbon_flavours_are_honoured(): void
    {
        foreach ([
            \Carbon\Carbon::parse('2026-11-06 09:00:00'),
            CarbonImmutable::parse('2026-11-06 09:00:00'),
        ] as $value) {
            $anchor = RenewalAnchor::explicitAnchor($value);

            $this->assertInstanceOf(CarbonImmutable::class, $anchor);
            $this->assertSame('2026-11-06 09:00:00', $anchor->format('Y-m-d H:i:s'));
        }
    }
}
