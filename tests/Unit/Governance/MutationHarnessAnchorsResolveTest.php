<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MUTATIONS THAT MEASURE NOTHING, AND A FULL RUN REPORTS EVERY ONE AS "SURVIVED".
 * =================================================================================================
 *
 * A mutation whose `old` string occurs ZERO times in its target changes no bytes, so the test runs
 * against unmodified source and passes — and `run()` files that as a survivor, which reads as *"the
 * assertion is weaker than it looks"* when the truth is *"the mutation never arrived"*. One that
 * occurs TWICE is not applied either. `mutate.py`'s own docblock calls this the first of the three
 * ways a mutation run lies, and its fifth says the quiet part: nothing ever runs the harnesses, so
 * it becomes permanent and silent.
 *
 * Re-measured 2026-12-17 over both harness directories — 297 scripts, 3,493 arms resolved:
 *
 *     234  every arm this instrument can resolve lands exactly once
 *      41  carry at least one arm that does not land (81 arms in all)
 *      23  this instrument cannot read at all (see UNREADABLE below)
 *
 * THE HEADLINE USED TO CARRY A COUNT OF ITS OWN AND IT DISAGREED WITH THIS BLOCK — it said
 * EIGHTY-FIVE while the measurement three lines below said 82, and nothing asserted either. It is
 * deleted rather than updated, which is this project's own rule for a restated figure: the number
 * lives in `DEAD_ARM_REGISTER` and `DEAD_ARM_CEILING`, where a test compares it against the
 * auditor. The 2026-12-16 reading was 296 / 3,492 / 82 / 22; what moved on 2026-12-17 is one
 * repaired arm (`mutate-cod-settlement-and-waypoint.py`, 2 -> 1, re-pointed at the claim that
 * survived the `J410` limb-2 ruling) and one new script that is not a harness
 * (`probe-mutate-baseline.py`, which arrived with the shared driver's clean-source baseline and
 * carries no roster at all).
 *
 * The first two figures are what is LEFT after this lane re-pointed ten harnesses (20 arms); the
 * census that found them read 48 harnesses and 96 arms, cross-checked harness-for-harness by two
 * independent instruments — this auditor and `mutate.check()` driven over every roster it could
 * resolve — which agreed exactly.
 *
 * The widest was `mutate-mkt006-loyalty-refund-reversal.py` at SEVEN dead arms of sixteen, on a
 * loyalty-points money path. Two harnesses were dead in EVERY arm — `mutate-g1-census-figure-
 * ratchets.py` (three, all quoting census FIGURES, the thing in this repository most certain to
 * move) and `mutate-arabic-ui-coverage-comment-strip.py` (two, after the comment-stripped read was
 * lifted into a shared trait) — and both have been re-pointed; a battery that lands nothing is the
 * sharpest form of this, because it exists to prove a ratchet CAN fail and had itself stopped.
 *
 * -------------------------------------------------------------------------------------------------
 *  A DEAD ARM CAN HIDE BEHIND A LIVE-LOOKING RATCHET, WHICH IS WHY THIS FILE IS SEPARATE FROM THEM
 * -------------------------------------------------------------------------------------------------
 *
 * Seventeen `*MutationRosterIsLive*Test` files already register 57 rosters and assert that
 * `python3 <roster> --check` exits 0. TWELVE of those rosters called `check(MUTATIONS)` and threw
 * the status away, so `--check` printed *"anchor appears 0 times … this mutation proves NOTHING"*
 * five times for `mutate-prd006-storefront-slot.py` and exited 0 anyway, and the registered gate
 * read clean. All twelve now `sys.exit(check(...))`, and breaking one anchor by hand was verified
 * to redden `ShopperFavouritesMutationRosterIsLiveTest` where before it did not. So a per-roster
 * gate is only as honest as the status the roster returns; this file reads the ARMS, not an exit
 * code it did not compute.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS TEST'S GREEN DOES AND DOES NOT MEAN — READ BEFORE TRUSTING IT
 * -------------------------------------------------------------------------------------------------
 *
 * `MutationHarnessRootsAreComputedTest` carries a paragraph saying plainly that its PHP half is a
 * floor rather than a census. This whole test needs that paragraph, and here it is.
 *
 * ITS GREEN IS NOT "EVERY MUTATION IN THE REPOSITORY LANDS". It is three narrower statements:
 *
 *   1. No harness has JOINED the dead-arm register since it was measured, and the total has not
 *      grown. A newly dead arm in a clean harness fails `test_no_harness_joins_the_dead_arm_
 *      register`; a newly dead arm inside a registered one fails the ceiling.
 *   2. No harness is still ON the register after being repaired — a resolved entry must be
 *      DELETED, the rule `.github/known-test-outcomes.json` already follows.
 *   3. The set of harnesses the instrument cannot read is exactly the declared one, so a harness
 *      cannot drift from checked to unchecked in silence.
 *
 * THE REGISTER IS A DEBT RECORD, NOT A QUARANTINE, and the difference is that it cannot grow and
 * every entry must leave by repair. Nothing here is skipped, relaxed or marked expected-to-fail;
 * every dead arm is named so a reader can see it, where before they were invisible. They are not
 * repaired here because re-pointing an anchor is a judgement about what the code now says, and 55
 * of the 96 originally measured had NO surviving line of the text they quoted — for
 * `mutate-single-tax-application.py` the config keys two arms switch (`enabled`,
 * `jurisdiction_conditional_band`) have been deleted outright, so re-pointing it would mean
 * revising what the harness claims rather than where it points, which is a different change
 * needing its own review.
 *
 * AND ITS ZERO IS WEAKER THAN THE ROOTS AUDITOR'S ZERO. That one enumerates its safe set
 * completely — `ast.parse` sees every module-level assignment, so an unthought-of spelling is
 * caught by default. This one can only check an arm it can FIND, and four strategies over varied
 * harness shapes is not a complete enumeration however carefully each is grounded in the harness's
 * own code. `tests/Support/bin/audit-harness-anchors.py` states each strategy and its blind spots.
 */
final class MutationHarnessAnchorsResolveTest extends TestCase
{
    private const AUDITOR = 'tests/Support/bin/audit-harness-anchors.py';

    private const DIRECTORIES = [
        'tests/Support/bin',
        'tests/Support/Security/bin',
    ];

    /**
     * EVERY HARNESS MEASURED 2026-12-16 TO CARRY AT LEAST ONE ARM THAT DOES NOT LAND, with how
     * many. Delete an entry when the harness is repaired — do not edit the number down to match a
     * partial repair unless the harness still has at least one dead arm, and never add one to make
     * a red run green: that is the only thing this register must not be used for.
     *
     * @var array<string, int>
     */
    private const DEAD_ARM_REGISTER = [
        'tests/Support/Security/bin/mutate-single-tax-application.py' => 5,
        'tests/Support/bin/mutate-ana-001-003-004.py' => 2,
        'tests/Support/bin/mutate-cod-collection-card.py' => 1,
        'tests/Support/bin/mutate-cod-settlement-and-waypoint.py' => 1,
        'tests/Support/bin/mutate-ctrl001-002-003.py' => 1,
        'tests/Support/bin/mutate-d1-recovery-activation.py' => 1,
        'tests/Support/bin/mutate-downgrade-actor-census.py' => 1,
        'tests/Support/bin/mutate-f1-f2-f3-password-and-newsletter.py' => 2,
        'tests/Support/bin/mutate-gap060-ws5.py' => 2,
        'tests/Support/bin/mutate-j31-validity.py' => 1,
        'tests/Support/bin/mutate-j37-referral-rewards.py' => 5,
        'tests/Support/bin/mutate-j43-m-containment.py' => 2,
        'tests/Support/bin/mutate-j63-payment-refusal-correlation.py' => 2,
        'tests/Support/bin/mutate-j8-cart-name-snapshot.py' => 1,
        'tests/Support/bin/mutate-market002-seed-guard.py' => 1,
        'tests/Support/bin/mutate-mkt001f-menu-zone-coverage.py' => 1,
        'tests/Support/bin/mutate-mkt003-bogo.py' => 2,
        'tests/Support/bin/mutate-mkt005-ledger.py' => 1,
        'tests/Support/bin/mutate-mkt005-loyalty-programme.py' => 2,
        'tests/Support/bin/mutate-mkt006-loyalty-refund-reversal.py' => 7,
        'tests/Support/bin/mutate-nav004.py' => 1,
        'tests/Support/bin/mutate-operator-contrast-census.py' => 3,
        'tests/Support/bin/mutate-p01d2-durable-claim.py' => 4,
        'tests/Support/bin/mutate-p03-a03-product-tab-strip-ink.py' => 2,
        'tests/Support/bin/mutate-p03-e02-targets-ratchet.py' => 3,
        'tests/Support/bin/mutate-p03-mp01-product-ld.py' => 4,
        'tests/Support/bin/mutate-p04-p4-02-variant-allocation.py' => 1,
        'tests/Support/bin/mutate-p04-p4-02-warehouse-ui.py' => 1,
        'tests/Support/bin/mutate-p04-p4-02-warehouse.py' => 3,
        'tests/Support/bin/mutate-p05-17-dashboard-table-stacking.py' => 4,
        'tests/Support/bin/mutate-p0502-inline-money-census.py' => 1,
        'tests/Support/bin/mutate-p0504-customer-average-order-value.py' => 1,
        'tests/Support/bin/mutate-p0505-report-chart-currency.py' => 3,
        'tests/Support/bin/mutate-p0514-figure-parity.py' => 1,
        'tests/Support/bin/mutate-p0515-export-sentences.py' => 1,
        'tests/Support/bin/mutate-p0517-dashboard-table-overflow.py' => 1,
        'tests/Support/bin/mutate-p25-f02-deliveryboy-roster.py' => 1,
        'tests/Support/bin/mutate-s-front-storefront-visibility.py' => 1,
        'tests/Support/bin/mutate-saas005-reactivation-funnel.py' => 1,
        'tests/Support/bin/mutate-ship04d-carrier-performance.py' => 1,
        'tests/Support/bin/mutate-support001-teams.py' => 2,
    ];

    /**
     * THE HONEST NUMBER. Scripts whose arms this instrument checked NOT AT ALL — a reader counting
     * any of these as clean is making the mistake this file documents.
     *
     * SIX are not mutation harnesses (the two auditors, `audit-lost-row-promotions.py`,
     * `measure-p0518-…`, `normalise-j197-…`, `probe-mutate-baseline.py`) and two more take their
     * roster from `sys.argv`. The probe is the newest and the clearest of them: it holds no
     * `MUTATIONS` at all — it imports `mutate.run()` and drives it against a stub runner to prove
     * the clean-source baseline still refuses a red premise — so there is no arm here to resolve. The
     * rest are genuine batteries that build their roster behind a closure, inside a helper
     * function, or in a bespoke apply/revert loop whose written file cannot be traced to one
     * element of each entry — and `verify-gap143-patch-charges-once.py` has no
     * `if __name__ == '__main__'` guard at all, so importing it would RUN it and the auditor
     * deliberately does not.
     *
     * A NEW ENTRY HERE IS A COST, NOT A FORMALITY: it says one more battery is unchecked. Prefer
     * handing the roster to `mutate.run()`/`main()` so strategy D reaches it.
     *
     * @var list<string>
     */
    private const UNREADABLE = [
        'tests/Support/Security/bin/map-module-id-lookups.py',
        'tests/Support/Security/bin/mutate-tenant-root-fixes.py',
        'tests/Support/Security/bin/verify-gap143-patch-charges-once.py',
        'tests/Support/bin/audit-harness-anchors.py',
        'tests/Support/bin/audit-harness-roots.py',
        'tests/Support/bin/audit-lost-row-promotions.py',
        'tests/Support/bin/measure-p0518-handler-check-masks-the-probe.py',
        'tests/Support/bin/mutate-adm001-operator-navigation-prefix.py',
        'tests/Support/bin/mutate-cust003-arabic-fold.py',
        'tests/Support/bin/mutate-dn35-settlement-figures.py',
        'tests/Support/bin/mutate-gap374-merchant-name-fold.py',
        'tests/Support/bin/mutate-iam003-approval-switch-named.py',
        'tests/Support/bin/mutate-inv003-stocktake.py',
        'tests/Support/bin/mutate-kyc001-merchant-verification-nav.py',
        'tests/Support/bin/mutate-nav004.py',
        'tests/Support/bin/mutate-p03-a03-fixture-slug-keying.py',
        'tests/Support/bin/mutate-p0510-coupon-performance.py',
        'tests/Support/bin/mutate-p25-admin-paginator-view.py',
        'tests/Support/bin/mutate-saas001-plan-trial-door.py',
        'tests/Support/bin/mutate-saas002-trial-end-date.py',
        'tests/Support/bin/mutate-symbol-keyed-inventories.py',
        'tests/Support/bin/normalise-j197-payment-views.py',
        'tests/Support/bin/probe-mutate-baseline.py',
    ];

    /** The dead-arm total at the measurement above: a CEILING, so a partial repair stays green. */
    private const DEAD_ARM_CEILING = 81;

    /** Computed, not `base_path()`: this is a plain TestCase and boots no container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function audit(array $directories): array
    {
        /*
         * `-I` is deliberately NOT passed: the auditor imports each harness, and a harness imports
         * `mutate` from its own directory. That is the point of it, and isolated mode would break
         * every strategy at once — which would read as a clean repository.
         */
        $command = sprintf(
            'cd %s && python3 %s --json %s 2>&1',
            escapeshellarg($this->root()),
            escapeshellarg(self::AUDITOR),
            implode(' ', array_map('escapeshellarg', $directories))
        );

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        $decoded = json_decode(implode("\n", $output), true);

        $this->assertIsArray($decoded, sprintf(
            "the auditor did not answer JSON, so this test measured nothing. Output:\n%s",
            implode("\n", array_slice($output, 0, 25))
        ));

        return [$exit, $decoded];
    }

    /** @return array<string, int> harness => dead arms */
    private function deadArms(array $report): array
    {
        $counts = [];

        foreach ($report['offenders'] ?? [] as $offender) {
            $file = (string) $offender['file'];
            $counts[$file] = ($counts[$file] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    #[Test]
    public function test_premise_the_auditor_is_present_and_resolves_most_of_the_arms(): void
    {
        $this->assertFileExists($this->root() . '/' . self::AUDITOR,
            'the auditor this ratchet depends on is gone. Restore it rather than deleting the test.');

        [, $report] = $this->audit(self::DIRECTORIES);

        $this->assertGreaterThan(250, (int) ($report['scanned'] ?? 0),
            'the auditor scanned too few scripts: a path moved or the walk is broken, and a broken '
            . 'walk reports a clean repository.');

        /*
         * A FLOOR ON THE ARMS, and it is the assertion that matters most in this file. Every
         * statement below is about arms the auditor RESOLVED, so a change that quietly stopped it
         * resolving anything would leave the register empty and every case green. 3,492 were
         * resolved at the measurement; the floor is well under that so ordinary roster edits do
         * not touch it, and far above zero so a broken extractor cannot hide.
         */
        $this->assertGreaterThan(3000, (int) ($report['arms'] ?? 0), sprintf(
            'the auditor resolved only %d arms, against 3,492 when this was measured. Its '
            . 'strategies have stopped reaching the rosters, so the register below is being '
            . 'compared against almost nothing.',
            (int) ($report['arms'] ?? 0)
        ));
    }

    /**
     * THE INSTRUMENT CASE. A census that cannot fail is this project's named failure mode, so the
     * auditor is shown a directory holding one harness whose anchor is dead, one whose anchor
     * lands, and one whose roster it cannot see, and must sort all three correctly.
     */
    #[Test]
    public function test_the_auditor_sorts_a_dead_arm_a_live_one_and_an_unreadable_roster(): void
    {
        $dir = sys_get_temp_dir() . '/harness-anchor-fixture-' . bin2hex(random_bytes(6));

        $this->assertTrue(mkdir($dir, 0o700, true), 'premise: the fixture directory was created.');

        try {
            file_put_contents($dir . '/target.txt', "alpha\nbeta\ngamma\nbeta\n");

            $preamble = <<<'PY'
            import os, sys
            sys.path.insert(0, 'tests/Support/bin')
            from mutate import Mutation, run
            TARGET = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'target.txt')
            PY;

            /* Lands: `alpha` occurs exactly once in the fixture target. */
            file_put_contents($dir . '/lands.py', $preamble . "\n" . <<<'PY'
            MUTATIONS = [Mutation(name='lands', path=TARGET, old='alpha', new='ALPHA',
                                  test_file=__file__, filter='test_nothing')]
            if __name__ == '__main__':
                sys.exit(run(MUTATIONS))
            PY);

            /* Dead one way: `delta` occurs zero times. Dead the other: `beta` occurs twice. */
            file_put_contents($dir . '/dead.py', $preamble . "\n" . <<<'PY'
            MUTATIONS = [
                Mutation(name='absent', path=TARGET, old='delta', new='DELTA',
                         test_file=__file__, filter='test_nothing'),
                Mutation(name='ambiguous', path=TARGET, old='beta', new='BETA',
                         test_file=__file__, filter='test_nothing'),
            ]
            if __name__ == '__main__':
                sys.exit(run(MUTATIONS))
            PY);

            /* Unreadable: the arms are built inside a closure the auditor cannot evaluate. */
            file_put_contents($dir . '/opaque.py', <<<'PY'
            import sys
            EDITS = [('alpha', lambda text: text.replace('alpha', 'ALPHA'))]
            if __name__ == '__main__':
                sys.exit(0)
            PY);

            [$exit, $report] = $this->audit([$dir]);

            /* Three PYTHON files; `target.txt` is the thing they mutate, not a harness. */
            $this->assertSame(3, (int) $report['scanned'],
                'premise: all three fixture harnesses were scanned.');
            $this->assertSame(1, $exit, 'the auditor must exit non-zero when it finds a dead arm.');

            $dead = [];
            foreach ($report['offenders'] as $offender) {
                $dead[basename((string) $offender['file'])][] = $offender['count'];
            }

            $this->assertSame(['dead.py'], array_keys($dead), sprintf(
                "the auditor named %s. It must name dead.py and NOT lands.py — crediting an arm "
                . 'that lands as dead would make the register meaningless, and missing one that '
                . 'does not is the silence this whole file is about.',
                json_encode(array_keys($dead))
            ));

            sort($dead['dead.py']);
            $this->assertSame([0, 2], $dead['dead.py'],
                'the auditor must report BOTH failure modes: an anchor occurring zero times and '
                . 'one occurring twice. `run()` applies neither.');

            $unreadable = array_map(
                static fn (array $note): string => basename((string) $note['file']),
                $report['unresolvable']
            );

            $this->assertContains('opaque.py', $unreadable,
                'the auditor must SAY it could not read a roster rather than passing over it: a '
                . 'silently skipped harness is exactly the instrument failure being ratcheted.');
            $this->assertNotContains('lands.py', $unreadable);
            $this->assertNotContains('dead.py', $unreadable);
        } finally {
            /*
             * RECURSIVE, because importing a harness used to leave a `__pycache__/` here: a
             * non-empty directory made `rmdir()` warn and PHPUnit marked the case RISKY, which is
             * a green-looking non-result. The auditor now sets `sys.dont_write_bytecode`, so this
             * is the second line rather than the fix.
             */
            foreach (glob($dir . '/*') ?: [] as $entry) {
                if (is_dir($entry)) {
                    foreach (glob($entry . '/*') ?: [] as $nested) {
                        unlink($nested);
                    }

                    rmdir($entry);

                    continue;
                }

                unlink($entry);
            }

            rmdir($dir);
        }
    }

    /** THE RATCHET, DIRECTION ONE: nothing new joins the register. */
    #[Test]
    public function test_no_harness_joins_the_dead_arm_register(): void
    {
        [, $report] = $this->audit(self::DIRECTORIES);

        $joined = array_values(array_diff(
            array_keys($this->deadArms($report)),
            array_keys(self::DEAD_ARM_REGISTER)
        ));

        $this->assertSame([], $joined, sprintf(
            "a mutation harness has stopped measuring what it says: one of its anchors no longer "
            . "occurs exactly once, so the arm changes no bytes and `run()` reports it as "
            . "SURVIVED.\n  %s\n\nRe-point the anchor at the text as it stands now and re-run the "
            . 'harness. Do NOT delete the mutation, weaken the test it drives, or add the harness '
            . 'to the register here — the register records debt measured on 2026-12-16 and is not '
            . 'a place to park a new one.',
            implode("\n  ", $joined)
        ));
    }

    /** THE RATCHET, DIRECTION TWO: a repaired harness must LEAVE the register. */
    #[Test]
    public function test_the_register_names_no_harness_that_is_now_clean(): void
    {
        [, $report] = $this->audit(self::DIRECTORIES);

        $clean = array_values(array_diff(
            array_keys(self::DEAD_ARM_REGISTER),
            array_keys($this->deadArms($report))
        ));

        $this->assertSame([], $clean, sprintf(
            "every arm of these harnesses lands again, so their entries in DEAD_ARM_REGISTER are "
            . "stale:\n  %s\n\nDELETE each line. A debt register that keeps a discharged entry is "
            . 'the same stale key this repository records everywhere else, and it tells the next '
            . 'reader a repair has not happened when it has.',
            implode("\n  ", $clean)
        ));
    }

    /**
     * AND THE CEILING, because the two set assertions above cannot see a NEW dead arm inside a
     * harness that is already on the register — `mutate-mkt006-loyalty-refund-reversal.py` could
     * go from seven to sixteen and both would stay green.
     */
    #[Test]
    public function test_the_dead_arm_total_does_not_grow(): void
    {
        [, $report] = $this->audit(self::DIRECTORIES);

        $total = count($report['offenders'] ?? []);

        $this->assertLessThanOrEqual(self::DEAD_ARM_CEILING, $total, sprintf(
            'dead arms have risen from %d to %d. Some harness already on the register has lost '
            . "another anchor; the per-harness figures are there to say which:\n  %s",
            self::DEAD_ARM_CEILING,
            $total,
            implode("\n  ", array_map(
                static fn (string $file, int $n): string => $file . ' => ' . $n,
                array_keys($this->deadArms($report)),
                array_values($this->deadArms($report))
            ))
        ));

        $this->assertSame(array_sum(self::DEAD_ARM_REGISTER), self::DEAD_ARM_CEILING,
            'the ceiling and the per-harness figures disagree, so one of them was edited without '
            . 'the other. Re-measure rather than reconciling them by hand.');
    }

    /**
     * THE COVERAGE ASSERTION. Exact in both directions: a harness must not drift from checked to
     * unchecked, and one that becomes readable must be struck off so the honest number shrinks.
     */
    #[Test]
    public function test_the_set_of_harnesses_the_auditor_cannot_read_is_the_declared_one(): void
    {
        [, $report] = $this->audit(self::DIRECTORIES);

        $unreadable = array_values(array_unique(array_map(
            static fn (array $note): string => (string) $note['file'],
            $report['unresolvable'] ?? []
        )));

        sort($unreadable);

        $declared = self::UNREADABLE;
        sort($declared);

        $this->assertSame($declared, $unreadable, sprintf(
            "the set of harnesses whose arms are checked by NOTHING has changed.\n"
            . "  now unreadable and undeclared: %s\n  declared but now readable: %s\n\n"
            . 'A new entry means one more battery nobody is checking — hand its roster to '
            . '`mutate.run()`/`main()` instead of declaring it. A departed entry is good news: '
            . 'delete the line.',
            json_encode(array_values(array_diff($unreadable, $declared))),
            json_encode(array_values(array_diff($declared, $unreadable)))
        ));
    }
}
