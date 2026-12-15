<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * `PlatformOperatorOnly` MUST CHECK WHAT THE PRINCIPAL IS BEFORE IT READS WHAT IT CLAIMS TO BE.
 *
 * The middleware asked `UserPolicy::isOperator($user)`, which takes an UNTYPED `$actor` and reads
 * `$actor->type` — and `customers` has a `type` column, with `'type'` in `Customer::$fillable`. So
 * a `Customer` row whose `type` read `super admin` was admitted by the only check on every route
 * the gate carries — handlers whose own docblocks say they rely on this middleware.
 *
 * THAT COUNT WAS 14 IN THIS FILE AND IN THE MIDDLEWARE UNTIL 2026-11-26, WHEN IT WAS MEASURED AT
 * 37. IT IS NOW 51, AND HOW IT GOT THERE IS THE LESSON. FOUR workstreams added to this
 * gate independently from that same base of 37. Two of them conflicted in git and each had
 * correctly updated this table to its own total -- `ADM-002` added Store 360's `platform/stores`
 * and `platform/stores/{store}` and wrote 39; `IAM-003` added three `platform/approvals` routes
 * and wrote 40. THE THIRD DID NOT CONFLICT AT ALL: `KYC-002` added three `platform/verification`
 * routes lower in the same file and left this table alone, so it was invisible to the merge.
 * The integrator resolved the visible conflict as the union of the two sides, wrote 42, and was
 * WRONG -- reconciling the conflicting sides answers only the question git asked. THIS TEST
 * MEASURED 45 AND REFUSED IT. A pinned total is the right instrument precisely because it is not
 * merge-safe: a three-way addition to one gate cannot be resolved by reading two diffs, only by
 * measuring the booted table. A FOURTH then arrived the same way: `OPS-001`/`OPS-003` added
 * `platform/operations` and five `platform/incidents` routes and wrote 43, from the same base of
 * 37 again. The integrator predicted 42, measured 45, and would have predicted 51 wrongly too --
 * each round the only reliable step was running this test and reading its number.
 *
 * A FIFTH, `CTRL-001`/`002`/`003`, arrived the same way and from the same base of 37: four
 * `platform/feature-control` routes and two `platform/maintenance` ones, declared as 43. It went
 * to 57, MEASURED BY RUNNING THIS TEST, which reported `platform/` at 29 against the 23 standing
 * here. A SIXTH, `SUPPORT-004`/`SUPPORT-005`, added the operator's support-access queue -- five
 * routes, four of them writers -- and IT WAS THEN 63, again measured by running this test rather
 * than added up: the ratchet reddened first and the arithmetic came out of its failure message. The arithmetic would have reached the same number this time; it is still not where the
 * number came from, because four earlier rounds established that arithmetic over two diffs cannot
 * see a branch that did not conflict.
 *
 * Measured from the booted route table, and the partition is
 * written out so the arithmetic is checkable from the file rather than trusted:
 *
 *     LynomiaChat super-admin group   15
 *     platform/* operator screens     42   (the file said "three", then 9, then
 *                                           11/12/14/17/23/29/34/35/38/39/40)
 *     plan-coupon                      7
 *     plan.order.refund, plan.disable,
 *       order.approve, order.reject    4
 *     zid/{storeId}/*                  2
 *                                     --
 *                                     70
 *
 * A SEVENTH, `IAM-001`, added the operator-staff and capability-delegation screen -- five routes,
 * four of them writers -- taking it to 68, again measured by running this test. It is the first
 * set on this gate whose subject is the OPERATOR SURFACE ITSELF: every route above decides
 * something about a merchant, a plan, a feature or the platform's own words, and these five decide
 * who may open the others. So the clause below now stands between a non-`User` principal and the
 * delegation of platform access, and the handlers carry a THIRD refusal of their own -- a SCOPED
 * operator is refused here as well as a non-operator, because one request on that screen is
 * permanent self-escalation.
 *
 * AN EIGHTH ROUND IS WHY THE TOTAL IS 70 AND NOT 68, AND IT IS THE ONLY ROUND SO FAR THAT WAS NOT
 * ONE WORKSTREAM'S: two landed on this gate from the same base and were merged. `IAM-001` with
 * `J31` measured 67 (five `platform/staff` routes joined, the three `platform/verification` ones
 * LEFT for `KycReviewerOnly`, two `platform/verification/reviewers` writers joined), and
 * `P01-LEDGER-SEC-32`/`P01-F7` measured 66 (two `platform/host-claims` routes and one
 * `platform/security-log`). Neither figure was wrong and neither is the merged one: the partition
 * is a UNION, so every route both rounds named is in the `platform/*` row above, the subtraction
 * stays subtracted, and the total was MEASURED by running this test on the merged tree. The
 * arithmetic is written out only so a reader can check it -- the ninth round should not trust it
 * either, for the reason the fifth and sixth rounds record: arithmetic over two diffs cannot see a
 * branch that did not conflict.
 *
 * The figure grew with the Lynomia group and with the `platform/*` screens that `GAP-192`,
 * `GAP-195`, `GAP-232` (Store 360's two), `IAM-003` (three `platform/approvals`),
 * `KYC-002` (three `platform/verification`), `OPS-001`/`OPS-003` (`platform/operations` plus five
 * `platform/incidents`), `CTRL-001`/`002`/`003` (four `platform/feature-control` plus two
 * `platform/maintenance`), `SUPPORT-004`/`SUPPORT-005` (five `platform/support-access`) and
 * `J46` (two `platform/release-notes`) added -- and, on 2026-12-02, with the two
 * `platform/documentation` routes `GAP-107` had added LEAVING again for
 * `DocumentationEditorialAccessOnly`, so that `I19`'s delegated reviewer is not refused before any
 * handler runs. That is the first subtraction this figure has ever recorded. Nothing behaved wrongly at 14; a reader's threat model was
 * understated by 43 routes, which is why
 * `test_premise_the_measured_blast_radius_matches_the_recorded_partition`
 * asserts the partition instead of leaving the number in prose where it went stale once already.
 *
 * AND THE RATCHET DID ITS JOB AGAIN: the `CTRL` change did not have to remember this file. It
 * reddened here first, with the arithmetic in the failure message, which is the whole point of
 * asserting a partition rather than a total.
 *
 * LATENT RATHER THAN LIVE, measured on both links before the fix was called hardening: nothing in
 * production makes `customers` the default guard (`shouldUse(` appears zero times outside tests
 * and prose), and every `Customer` creator in `app/` hard-codes `'customer'`. Two independent
 * missing links. Fixed anyway — the blast radius if either ever closes is every route above, and
 * the cost is one `instanceof` clause.
 *
 * Found by the independent authorization review of `/platform/documentation`, whose controller
 * carries the identical guard; this file pins the MIDDLEWARE, which the review found had the same
 * shape and many times the reach.
 *
 * WHY THIS DRIVES ROUTES RATHER THAN THE CLASS. A unit test of the predicate would not have caught
 * a middleware that never calls it, and the thing being asserted is "a Customer cannot reach this
 * URL".
 *
 * AND WHY IT DRIVES FIVE OF THEM RATHER THAN ONE. Until 2026-11-26 this file drove
 * `platform/analytics` alone, described as "one of the fourteen" — a sound choice of representative
 * (a plain read, so a regression in the test moves no money, unlike `plan.order.refund`) but a
 * sample of one standing for a set that turned out to be 37, and is 39 since Store 360 shipped. A gate is attached PER ROUTE, so
 * "this middleware refuses a Customer" and "every route that claims this middleware refuses a
 * Customer" are different statements, and only the second one is the control. One representative
 * from each of the five groups is now driven, chosen for no route parameters wherever possible so
 * that `SubstituteBindings` — which runs BEFORE route middleware — cannot answer 404 ahead of the
 * gate and satisfy an assertion that was never reached.
 *
 * EXACTLY 403 EVERYWHERE, and `assertNotSame(200, ...)` is not good enough — measured on this very
 * file, see `test_a_customer_carrying_the_operators_type_is_refused`.
 */
class PlatformOperatorOnlyPrincipalTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const GUARDED_URI = '/platform/analytics';

    /**
     * ONE REPRESENTATIVE PER GROUP, as `group => [verb, uri]`.
     *
     * Chosen for NO ROUTE PARAMETERS wherever the group has such a route, because
     * `SubstituteBindings` is `web`-group middleware and therefore runs before the route's own
     * `PlatformOperatorOnly`: a missing bound model would answer 404 before the gate was reached,
     * and a test asserting "refused" would be satisfied by a route that never ran the guard.
     * `zid/{storeId}/orders` is the one exception and is safe — it is a CLOSURE route, so there is
     * no typed parameter and no implicit binding to miss.
     *
     * `plan-disable` is a POST and needs no token: Laravel's CSRF middleware skips itself under
     * `runningUnitTests()`.
     */
    private const REPRESENTATIVES = [
        'lynomia super-admin' => ['GET', '/super-admin/lynomia-integration'],
        'platform/* screens' => ['GET', '/platform/analytics'],
        'plan-coupon' => ['GET', '/plan-coupon'],
        'plan/order actions' => ['POST', '/plan-disable'],
        'zid' => ['GET', '/zid/7/orders'],
    ];

    /** The measured size of each group, summing to the blast radius in the docblock. */
    private const GROUP_SIZES = [
        'super-admin/lynomia' => 15,
        // 9, then +2 Store 360 (`ADM-002`), +3 `platform/approvals` (`IAM-003`),
        // +3 `platform/verification` (`KYC-002`), +6 operations/incidents (`OPS-001`/`OPS-003`),
        // +6 feature-control x4 and maintenance x2 (`CTRL-001`/`002`/`003`)
        // -- five branches off one base of 9, so the merged value is the union of all five.
        // MEASURED each time, never computed: the integrator's arithmetic was wrong twice.
        // +5 `platform/support-access` (`SUPPORT-004`/`SUPPORT-005`: index, store, approve,
        // decline, revoke) -- the operator's support-access queue, four of them WRITERS.
        //
        // 2026-12-02, OWNER RULINGS `J46` AND `I10`/`I19`: 34 -> 35 by THREE separate movements,
        // which is why the net +1 is written out rather than left as a number.
        //   +2  `platform/release-notes` index and apply (`J46`'s merchant-readable release notes,
        //       operator side). Both on this gate for the reason its six neighbours are.
        //   -2  `platform/documentation` index and preview LEFT this gate for
        //       `DocumentationEditorialAccessOnly`. `PlatformOperatorOnly` abort(403)s every
        //       non-operator before any handler runs, so `I19`'s delegated reviewer would have
        //       been refused before the handler's own gate was reached -- dead code that every
        //       HTTP test agrees with. The new middleware's operator limb is this one's own.
        //   +1  `platform/documentation/delegate`, which is deliberately NARROWER than the screen
        //       it sits on: a delegate must not be able to delegate onward.
        //
        // 2026-12-06, `J31`: 40 -> 39, THE SECOND TIME ROUTES LEFT THIS GATE and the first time a
        // movement was NET NEGATIVE. Three movements again, so the net -1 is written out:
        //   -3  `platform/verification` queue and both decision writers LEFT for
        //       `KycReviewerOnly`. `J31`'s ruling puts the approver set at the operator PLUS a
        //       delegated reviewer, and `PlatformOperatorOnly` abort(403)s every non-operator
        //       before any handler runs -- so the delegate would have been refused before the
        //       handler's own gate was reached, and the whole approver limb would have been dead
        //       code every HTTP test agreed with. The identical shape as `I19`'s two routes below,
        //       deliberately: `KycReviewerOnly`'s operator limb is this gate's own, through the
        //       same `UserPolicy::isOperator()` call behind the same `instanceof User` clause in
        //       the same order, and the only principal it adds holds `Review Store Verification`
        //       AND an unrevoked `kyc_reviewers` row only an operator can write.
        //   +2  `platform/verification/reviewers` and its revoke writer, which are deliberately
        //       NARROWER than the screen they sit on: a delegate must not delegate onward, or the
        //       operator's revocation stops being reliable.
        //
        // 2026-12-06, `IAM-001`: 35 -> 40. `platform/staff` index plus four writers — the operator
        // staff and capability-delegation screen `PHASE-06-IAM-FAMILY.md` §3 names as this
        // requirement's missing mechanism, and the provisioning path `IAM-003` §5.2 was waiting on
        // ("at least two operator accounts provisioned ... there is no self-service path — that is
        // `IAM-001`"). They are on this gate for the reason every neighbour is, and the handlers
        // carry a THIRD refusal of their own: a SCOPED operator is refused here as well as a
        // non-operator, because one request on this screen is permanent self-escalation.
        //
        // 2026-12-06, AT THE MERGE: 39 AND 38 BOTH BECAME 42, and the entry is here rather than in
        // a commit message because the two sides' figures are both still correct about their own
        // branch and neither is this file's answer. `IAM-001`/`J31` above measured 39; a second
        // round measured 38 for the same group, having added `platform/host-claims` index and
        // release (`P01-LEDGER-SEC-32`) and `platform/security-log` (`P01-F7`) to the base of 35.
        // The group is a UNION of both: 35 + 5 staff - 3 verification + 2 reviewers + 2 host-claims
        // + 1 security-log = 42, and the figure was MEASURED by running this test on the merged
        // tree, not reached by that sum. The sum is written out only so a reader can check it.
        // **The reason it is worth a note at all: taking either side's number would have been a
        // green test asserting a partition that omits the other side's routes** -- a count that
        // agrees with itself while the table underneath it has stopped accounting for every route,
        // which is the one failure this ratchet exists to make impossible.
        // 2026-12-07, p-h-saas integration: 42 -> 46. `IAM-001`'s `platform/operator-access`
        // (OperatorAccessController) added one GET index and two writers (restrict/lift, whose
        // subject is another OPERATOR), and the decisions queue added one more platform route;
        // measured by running this test on the merged tree, not summed. Only this group moved.
        //
        // 2026-12-13, `SUPPORT-004` fourth clause: 46 -> 48. `platform/support-console` index and
        // its one parameterised reader (`SupportAccessConsoleController`) -- the surface that SERVES
        // a narrow scope, which until now could only be refused on. THE FIRST MOVEMENT ONTO THIS
        // GATE THAT ADDS NO WRITER: both are GETs over read-only queries, and the only write behind
        // them is `recordUse()`, which writes the merchant's own audit trail rather than their data.
        // Measured by running this test, not summed. Only this group moved.
        'platform/' => 48,
        'plan-coupon' => 7,
        'plan/order actions' => 4,
        'zid/' => 2,
    ];

    /** @return array<string, int> the gate's routes, counted into the five groups */
    private function measuredGroups(): array
    {
        $counts = array_fill_keys(array_keys(self::GROUP_SIZES), 0);

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $carries = false;

            foreach (array_filter($route->middleware(), 'is_string') as $middleware) {
                if (str_contains($middleware, 'PlatformOperatorOnly')) {
                    $carries = true;
                }
            }

            if (! $carries) {
                continue;
            }

            $uri = $route->uri();

            if (str_starts_with($uri, 'super-admin/lynomia')) {
                $counts['super-admin/lynomia']++;
            } elseif (str_starts_with($uri, 'platform/')) {
                $counts['platform/']++;
            } elseif (str_starts_with($uri, 'plan-coupon')) {
                $counts['plan-coupon']++;
            } elseif (str_starts_with($uri, 'zid/')) {
                $counts['zid/']++;
            } else {
                $counts['plan/order actions']++;
            }
        }

        return $counts;
    }

    /**
     * THE FIGURE THIS FILE AND THE MIDDLEWARE BOTH GOT WRONG, now asserted instead of stated.
     *
     * Both said 14, then 37, then 39/40/43 on four separate branches, then 57, then 62, 63, and
     * then 66 and 67 and 68 on three more, then 70 at an eighth-round merge. IT IS 74, measured by
     * running this test against the booted route table (p-h-saas integration 2026-12-07 added
     * `platform/operator-access` x3 and the `platform/decisions` queue, moving the `platform/`
     * group 42 -> 46) -- and this sentence said "It is 39" while
     * the assertion below said 51, which is the drift a figure in prose always has.
     *
     * **THE FIGURE WAS IN THIS METHOD'S NAME UNTIL 2026-12-06, AND THAT WAS THE SAME MISTAKE ONE
     * LEVEL UP.** The name read `..._is_still_63` on one branch and `..._is_still_68` on another,
     * which made the method's own identifier a duplicated figure -- and because nine files cite
     * this method BY NAME (`CitedMethodsExistTest` enforces that they resolve), the next legitimate
     * movement of the gate had exactly two outcomes available: leave a name that states a number
     * the assertion contradicts, or rename and re-point nine citations. This is CLAUDE.md's own
     * *cite a method, never a line* rule applied to the method name itself -- a key carrying a
     * figure is a figure nothing checks.
     *
     * **TWO BRANCHES REACHED THAT CONCLUSION INDEPENDENTLY AND PICKED DIFFERENT NAMES, WHICH IS
     * THE PART WORTH RECORDING.** One renamed to `..._matches_the_recorded_partition`, the other to
     * `..._is_unchanged`, and each re-pointed every citation it could see -- so the merge arrived
     * with eighteen citations split across two names for one method, and `CitedMethodsExistTest`
     * would have reddened on whichever half lost. The surviving name is
     * `..._matches_the_recorded_partition`, chosen because it states what the assertion actually
     * does: it compares a measured partition against a recorded one. *"Is unchanged"* states a
     * claim about HISTORY that the method does not check -- the gate is expected to grow, and this
     * test's job is not to say it has not, but to say the table underneath still accounts for every
     * route. The number lives only in `GROUP_SIZES`, which is asserted. **The lesson is one step
     * past "do not put a figure in a key": a rename is itself a shared edit, so two lanes fixing
     * the same key concurrently produce a split key, which is the one failure mode the original
     * figure-in-the-name did not have.**
     *
     * A count living only in prose is exactly what
     * went stale here, so the
     * partition is measured against the booted route table in both directions: a group that grows
     * fails, and a group that shrinks fails too. When it does fail, update BOTH this const and the
     * table in `PlatformOperatorOnly`'s docblock -- they are the same claim in two files.
     *
     * THE SIX ROUTES THAT TOOK IT TO 57 ARE DRIVEN ELSEWHERE, so `REPRESENTATIVES` is unchanged:
     * they are all in the `platform/*` group, which already has one, and
     * `Tests\Feature\Control\PlatformFeatureControlScreenTest` and
     * `Tests\Feature\Control\MaintenanceAnnouncementTest` drive every one of them against a
     * merchant AND against a `Customer` typed `super admin` -- the latter with the route gate
     * removed, which is the only way to see the handler's own clause. The FIVE that took it to 62
     * are likewise driven elsewhere, by `Tests\Feature\Saas\SupportAccessOperatorQueueTest`,
     * which calls the handler directly for both principals for the same reason.
     *
     * **THE 2026-12-02 MOVEMENT IS THE FIRST TIME ROUTES LEFT THIS GATE RATHER THAN JOINING IT**, and
     * that direction is worth naming because the assertion is two-sided precisely for it: `I19`'s
     * delegation needed `platform/documentation` index and preview to admit a non-operator, and this
     * middleware `abort(403)`s before any handler, so they moved to
     * `DocumentationEditorialAccessOnly` -- whose operator limb is this one's own
     * `UserPolicy::isOperator()` call behind the same `instanceof User` clause in the same order.
     * Two more joined (`J46`'s `platform/release-notes` pair) and one more (`platform/documentation/delegate`),
     * for a net 34 -> 35 in the `platform/` group. **The release-notes pair is also the half this
     * test caught that its author had missed**: that commit ran the Control suite and not this one,
     * so it left a latent failure in a required gate until the editorial change re-ran it.
     *
     * FOUR of the six are WRITES
     * -- AND THAT CLAIM ABOUT THE FIVE WAS FALSE FOR THE FIRST DAY IT EXISTED. It is corrected
     * here rather than deleted, because this file is the one a reader trusts most about this gate.
     * When it was written only the READER (`index`) was driven directly; the four WRITING routes
     * were driven over HTTP as an operator, so a reader would have taken them as covered when they
     * were not. An independent authorization review found it and found no hole -- this middleware
     * aborts first and each writer has a second independent refusal inside `SupportAccessGrants`
     * -- and the coverage was then added:
     * `SupportAccessOperatorQueueTest::test_every_writer_refuses_a_non_operator_with_the_route_gate_removed`
     * puts a merchant AND a `web`-guard `Customer` in front of `store`, `approve` and `revoke`
     * with no middleware, asserting 403 on a REAL grant (a 404 would mean the gate was skipped) and
     * that both tables are unchanged. The sentence is now true of all five.
     * that change platform CONFIGURATION, which is a narrower category than OPS-003's writes to
     * the platform's operational history and is recorded in the middleware's own docblock.
     */
    /*
     * THE FIGURE LEFT THIS METHOD'S NAME ON 2026-12-06, AND THE REASON IS THIS FILE'S OWN LESSON
     * APPLIED ONE STEP FURTHER OUT.
     *
     * It was `..._is_still_64`, and before that 63, 62, 57 -- the number in the name, deliberately,
     * so a count could not live in prose alone. But a method name carrying a figure IS a duplicated
     * figure, which is the hazard CLAUDE.md measures directly, and the duplicate is CITED: when
     * `IAM-001` took the radius to 67, renaming the method broke **ten citations across two source
     * files and seven documents**, and `CitedTestMethodsExistTest` reported every one of them --
     * 35 minutes of work for an arithmetic change, repeated on every future operator route.
     *
     * The figure is not weakened by the rename: it is asserted three times below (the per-group
     * table, the sum, and the partition in the docblock), and `GROUP_SIZES` remains the oracle. The
     * name now says WHAT is asserted and the assertions say WHAT IT IS, which is the same rule as
     * citing a method rather than a line -- a key must not be a value.
     */
    #[Test]
    public function test_premise_the_measured_blast_radius_matches_the_recorded_partition(): void
    {
        $measured = $this->measuredGroups();

        $this->assertSame(
            self::GROUP_SIZES,
            $measured,
            'The set of routes carrying `PlatformOperatorOnly` has changed shape. This is not a '
            . 'defect by itself -- a new operator route is ordinary -- but the blast radius '
            . 'recorded in this file and in the middleware\'s own docblock is now wrong, and that '
            . 'number is what a reader uses to judge how much rests on one `instanceof` clause. '
            . 'Re-measure, update GROUP_SIZES and the table in PlatformOperatorOnly, and check '
            . 'whether the new route belongs in REPRESENTATIVES.'
        );

        // 2026-12-07, p-h-saas integration: 70 -> 74. The `platform/` group moved 42 -> 46
        // (operator-access index/restrict/lift + the J35 decisions queue); no other group moved.
        // Measured by running this test on the merged tree, not summed.
        //
        // 2026-12-13, `SUPPORT-004`'s fourth clause: 74 -> 76. The `platform/` group moved 46 -> 48
        // (`platform/support-console` index and its one parameterised reader), and no other group
        // moved. BOTH ARE READERS -- the first movement onto this gate that adds no writer, which
        // is worth noting here because this total is what a reader uses to judge how much rests on
        // one `instanceof` clause, and two more GETs is a smaller addition to that than two more
        // writers would be. Measured by running this test, not summed.
        $this->assertSame(
            76,
            array_sum($measured),
            'the group counts no longer sum to the 76 this file documents.'
        );
    }

    /**
     * PREMISE FOR THE FIVE-GROUP CASES. Each representative must EXIST and must actually carry the
     * gate -- otherwise a 403 below could be coming from somewhere else entirely, or a 404 from a
     * route that was renamed, and either would satisfy an assertion the guard never reached.
     */
    #[Test]
    public function test_premise_every_representative_route_exists_and_carries_the_gate(): void
    {
        foreach (self::REPRESENTATIVES as $group => [$verb, $uri]) {
            $route = \Illuminate\Support\Facades\Route::getRoutes()->match(
                \Illuminate\Http\Request::create($uri, $verb)
            );

            $carries = false;

            foreach (array_filter($route->middleware(), 'is_string') as $middleware) {
                if (str_contains($middleware, 'PlatformOperatorOnly')) {
                    $carries = true;
                }
            }

            $this->assertTrue(
                $carries,
                $verb . ' ' . $uri . ' (representing ' . $group . ') does not carry '
                . '`PlatformOperatorOnly`. Either it lost the gate -- which is the defect, not a '
                . 'test problem -- or it is the wrong representative for that group.'
            );
        }
    }

    /**
     * THE DEFECT, ACROSS THE WHOLE GATE AND NOT ONE ROUTE OF IT.
     *
     * The gate is attached per route, so one route refusing a Customer does not establish that the
     * other 36 do. Exactly 403 everywhere, for the reason recorded on the single-route case below.
     *
     * WHAT EACH GROUP ACTUALLY DOES WITHOUT THE `instanceof` CLAUSE -- measured by removing it from
     * `PlatformOperatorOnly` and reading all five statuses, because "it fails" is not the useful
     * part and NOT ONE OF THEM IS A REFUSAL:
     *
     *     lynomia super-admin   500   admitted; the handler expected a User and broke
     *     platform/* screens    500   same
     *     plan-coupon           500   same
     *     plan/order actions    200   ADMITTED AND THE HANDLER RAN -- see below
     *     zid                   404   admitted; the closure answered not-found
     *
     * `plan/order actions` IS THE ONE THAT MATTERS, and it corrects something the middleware's own
     * docblock implies. `planDisable` has a check of its own --
     * `$actor->type !== UserPolicy::PLATFORM_ADMIN` -- and the middleware records that for
     * `plan.disable` "the handler's own strict `!==` refused the lookalike, so the pair composed
     * fail-closed". That is true of the LEADING-SPACE lookalike (`' super admin'`) and NOT of this
     * defect: a `Customer` typed exactly `super admin` satisfies a plain string comparison, because
     * the handler never asks what class the principal is. Measured: the request answered 200 with
     * the handler's own business-logic JSON, both inside this loop and in isolation. So for that
     * route the `instanceof` clause is the ONLY thing standing there, not the second of two.
     *
     * WHY `platform/analytics` AND NOT `platform/revenue` AS THE REPRESENTATIVE, which is a trap I
     * walked into and measured my way out of. `/platform/revenue` was the obvious pick -- it is the
     * screen `GAP-178` is about -- and under the mutation it answered **403**, masking the
     * middleware regression entirely, because `SuperAdminRevenueController` now carries its own
     * `instanceof` guard (`PlatformAdminSurfaceDefenceInDepthTest`). A representative that is
     * defended twice cannot detect a regression in either defence. `platform/analytics` relies on
     * the middleware alone, which is exactly what makes it the right probe for it -- and it is a
     * plain read, so a regression here moves no money.
     */
    #[Test]
    public function test_a_customer_carrying_the_operators_type_is_refused_on_every_group(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        $observed = [];

        foreach (self::REPRESENTATIVES as $group => [$verb, $uri]) {
            $observed[$group] = $this->actingAs($customer, 'customers')
                ->call($verb, $uri)
                ->getStatusCode();
        }

        $this->assertSame(
            array_fill_keys(array_keys(self::REPRESENTATIVES), 403),
            $observed,
            'A Customer row typed `super admin` was not REFUSED with 403 on every group the gate '
            . 'covers. 200 means it was admitted. 500 means it got PAST the guard and broke the '
            . 'handler, which is not a refusal and is the exact shape the `instanceof` clause '
            . 'exists for. 404 means the route is gone or a bound model was missing, so the guard '
            . 'never ran -- fix the representative, do not accept the pass. 419 would mean CSRF '
            . 'answered first.'
        );
    }

    /**
     * AND THE ORDINARY CASE: a merchant, on every group. This is the one a reader assumes is
     * covered and which a single-route test did not establish either.
     */
    #[Test]
    public function test_an_ordinary_merchant_is_refused_on_every_group(): void
    {
        $merchant = $this->makeMerchant();
        $this->makeStore($merchant);

        $observed = [];

        foreach (self::REPRESENTATIVES as $group => [$verb, $uri]) {
            $observed[$group] = $this->actingAs($merchant)->call($verb, $uri)->getStatusCode();
        }

        $this->assertSame(
            array_fill_keys(array_keys(self::REPRESENTATIVES), 403),
            $observed,
            'An ordinary merchant was not refused with 403 on every group. `plan-coupon` operates '
            . 'on the PLATFORM\'s own subscription discount codes, `plan-disable` on its plans, '
            . 'and the Lynomia group on cross-tenant integration links -- none of them is a '
            . 'merchant capability.'
        );
    }

    /**
     * CROSS-GROUP CONTROL. The operator must not be refused ANYWHERE, or the two cases above are
     * satisfied by five screens that refuse everybody.
     *
     * `assertNotSame(403)` and not `assertSame(200)`, deliberately: three of these representatives
     * are write actions, and asserting a successful outcome would mean asserting that this test
     * disabled a plan. What the control needs to establish is only that the GATE does not refuse
     * the operator; what the handler then does with an empty payload is another file's subject.
     */
    #[Test]
    public function test_control_the_operator_is_refused_by_no_group(): void
    {
        $operator = $this->makePlatformAdmin();

        foreach (self::REPRESENTATIVES as $group => [$verb, $uri]) {
            $status = $this->actingAs($operator)->call($verb, $uri)->getStatusCode();

            $this->assertNotSame(
                403,
                $status,
                $verb . ' ' . $uri . ' (' . $group . ') refused the platform OPERATOR, so the gate '
                . 'refuses everybody there and the refusals asserted above prove nothing about it.'
            );
        }
    }

    /**
     * THE PREMISE. If `customers.type` could not hold this value, the defect would be unreachable
     * and the assertion below would prove nothing.
     */
    #[Test]
    public function test_the_premise_a_customer_row_can_carry_the_operators_type_word(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        $this->assertSame(
            'super admin',
            $customer->fresh()->getAttribute('type'),
            'premise: `type` is fillable on Customer and the value persisted. If this ever stops '
            . 'being true the defect is unreachable and this file can go — but delete it on that '
            . 'evidence, not on the assumption.'
        );
    }

    /**
     * THE DEFECT.
     */
    #[Test]
    public function test_a_customer_carrying_the_operators_type_is_refused(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $customer = Customer::create([
            'name' => 'Impostor',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);

        $response = $this->actingAs($customer, 'customers')->get(self::GUARDED_URI);

        /*
         * EXACTLY 403, AND `assertNotSame(200, ...)` IS NOT GOOD ENOUGH — measured, on this file.
         *
         * The first version of this test asserted "not 200" and SURVIVED the mutation that
         * removes the `instanceof` clause. Probing the mutant showed why: without the class check
         * the Customer gets PAST the middleware, reaches the handler, and the handler — which
         * expects a `User` — raises an HTTP **500**. So "not 200" was satisfied by the crash
         * rather than by any refusal, and the test would have gone on passing with the guard
         * removed.
         *
         * A 500 IS NOT A REFUSAL. It means the principal was admitted and the code behind the
         * door happened to break. On this route that is merely loud; on another of the fourteen
         * the handler might cope and answer, which is the whole point of fixing the middleware
         * rather than relying on what is behind it.
         *
         * So the assertion names the one status that means "the guard refused this principal".
         * With the clause: 403. Without it: 500. The mutation is now CAUGHT.
         */
        $this->assertSame(
            403,
            $response->getStatusCode(),
            'A Customer carrying `type = "super admin"` was not REFUSED by the operator guard. '
            . '`UserPolicy::isOperator()` reads `->type` off whatever it is handed, and a Customer '
            . 'has that column, so the principal\'s CLASS has to be checked first. A 500 here '
            . 'means it got past the guard and broke the handler, which is not the same thing.'
        );
    }

    /**
     * CONTROL ONE. The real operator must still get in, or the guard refuses everybody and the
     * assertion above is satisfied by a broken screen rather than by a working check.
     */
    #[Test]
    public function test_control_the_platform_operator_is_still_admitted(): void
    {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)->get(self::GUARDED_URI);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'The platform operator was refused their own screen. CLAUDE.md records that there is '
            . 'no super-admin bypass in this codebase, so an authorization check that refuses the '
            . 'operator is the characteristic failure here, not an edge case.'
        );
    }

    // =============================================================================================
    //  GAP-307 -- THE OTHER THREE ROUTES IN THIS GATE'S `plan/order actions` BUCKET
    // =============================================================================================

    /**
     * EVERY ROUTE IN THE BUCKET, NOT JUST THE ONE. The assertions above drove
     * `/platform/analytics` alone, so they proved the MIDDLEWARE is class-safe and said nothing
     * about the other routes it is the sole control on.
     *
     * These four are the `plan/order actions` bucket, and `order_approve` is the one that matters
     * most: it sets `payment_status = 'Approved'` and calls `assignPlan()`, so it is a
     * money-to-entitlement write. None of the four uses route-model binding, so
     * `SubstituteBindings` cannot answer 404 ahead of the gate either -- the gate really is what
     * stands in front of them.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function bucketRoutes(): array
    {
        return [
            'plan refund' => ['get', '/refund/1/1'],
            'bank order approve' => ['get', '/order_approve/1'],
            'bank order reject' => ['get', '/order_reject/1'],
            'plan disable' => ['post', '/plan-disable'],
        ];
    }

    #[Test]
    #[DataProvider('bucketRoutes')]
    public function test_a_customer_carrying_the_operators_type_is_refused_on_every_bucket_route(
        string $verb,
        string $uri
    ): void {
        $customer = $this->impostor();

        $response = $this->actingAs($customer, 'customers')->{$verb . 'Json'}($uri);

        $this->assertSame(
            403,
            $response->getStatusCode(),
            'EXACTLY 403, for the reason the first case in this file records: a 500 from the '
            . 'handler also fails `assertNotSame(200, ...)`, so only the exact code tells a refusal '
            . 'from a crash. Route ' . strtoupper($verb) . ' ' . $uri
            . ' answered ' . $response->getStatusCode()
        );
    }

    /** THE CONTROL on every route: the operator is not refused by any of them. */
    #[Test]
    #[DataProvider('bucketRoutes')]
    public function test_control_the_operator_is_not_refused_on_any_bucket_route(
        string $verb,
        string $uri
    ): void {
        $operator = $this->makePlatformAdmin();

        $response = $this->actingAs($operator)->{$verb . 'Json'}($uri);

        $this->assertNotSame(
            403,
            $response->getStatusCode(),
            'The platform operator was refused their own route, which is the characteristic failure '
            . 'in this codebase -- there is no super-admin bypass, so a check that refuses them is '
            . 'a lockout rather than a tightening. Route ' . strtoupper($verb) . ' ' . $uri
        );
    }

    /**
     * AND NOW THE HALF AN HTTP TEST CANNOT SEE. GAP-307.
     *
     * `PlatformOperatorOnly` `abort(403)`s, so every case above passes whether or not the HANDLER
     * carries a check of its own -- the middleware answers first and the handler is never reached.
     * That is exactly the shape that makes a gate the SOLE control on a money write, and
     * CLAUDE.md records the way it breaks: a later route re-declaration for the same method+URI
     * silently replaces the earlier one and drops its middleware.
     *
     * So each handler is called DIRECTLY, with the middleware out of the path, and must refuse a
     * principal that is not a `User`. `planDisable` is the only one of the four with any
     * in-handler check at all today, and it is CLASS-BLIND: `$actor->type !== PLATFORM_ADMIN` reads
     * `->type` off whatever it is handed, and `'type'` is in `Customer::$fillable`. It also uses a
     * raw `!==` rather than `UserPolicy::isOperator()`, so it misses that helper's PAD-SPACE
     * normalisation as well.
     *
     * NOT A CLAIM THAT THIS IS LIVE TODAY. These are `web` routes behind `auth`, so the default
     * guard holds a `User` in production and the middleware runs first; the register records the
     * defect as LATENT for exactly that reason. This drives the handler's own check as a check --
     * a control is correct in its own right or it is decoration.
     *
     * KEYED ON THE REASON, not merely on "something refused": a handler with NO check reaches its
     * own "not found" branch for the absent fixtures, which is a 302 redirect and would satisfy a
     * loose assertion. The refusal must be the GATE's.
     */
    #[Test]
    public function test_each_handler_refuses_a_non_user_principal_on_its_own(): void
    {
        $customer = $this->impostor();

        // The handler reads `auth()->user()` -- the DEFAULT guard. Signing the impostor in there is
        // what puts a non-`User` in front of the handler's own check with no middleware in the way.
        $this->actingAs($customer);

        $refusals = [];

        $refusals['planDisable'] = $this->refusalShapeOf(
            fn () => (new \App\Http\Controllers\PlanController())->planDisable(
                \Illuminate\Http\Request::create('/plan-disable', 'POST', ['plan_id' => 1, 'is_disable' => 1])
            )
        );

        $refusals['refund'] = $this->refusalShapeOf(
            fn () => (new \App\Http\Controllers\PlanController())->refund(
                \Illuminate\Http\Request::create('/refund/1/1', 'GET'), 1, 1
            )
        );

        $refusals['orderapprove'] = $this->refusalShapeOf(
            fn () => (new \App\Http\Controllers\BankTransferController())->orderapprove(1)
        );

        $refusals['orderreject'] = $this->refusalShapeOf(
            fn () => (new \App\Http\Controllers\BankTransferController())->orderreject(1)
        );

        foreach ($refusals as $handler => $shape) {
            $this->assertSame(
                'REFUSED',
                $shape,
                $handler . ' admitted a principal that is not an App\\Models\\User. Its own check is '
                . 'either absent or class-blind, which leaves PlatformOperatorOnly as the sole '
                . 'control -- and a route re-declaration drops middleware silently. Saw: ' . $shape
            );
        }
    }

    /**
     * Did the gate refuse, or did the handler simply run and fail on its own missing fixtures?
     *
     * `REFUSED` only for the gate's own answer: a 403, or a redirect carrying the gate's message.
     * A handler with no gate reaches "Order not found." / "Something is wrong", which is also a
     * 302 -- so the MESSAGE is what separates them, and that is why this returns a word rather
     * than a boolean.
     */
    private function refusalShapeOf(callable $call): string
    {
        try {
            $response = $call();
        } catch (\Illuminate\Auth\Access\AuthorizationException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return $e->getStatusCode() === 403 ? 'REFUSED' : 'THREW ' . $e->getStatusCode();
        } catch (\Throwable $e) {
            return 'THREW ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 80);
        }

        $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 0;

        if ($status === 403) {
            return 'REFUSED';
        }

        $said = '';

        if ($response instanceof \Illuminate\Http\RedirectResponse) {
            $said = (string) ($response->getSession()?->get('error') ?? '');
        } elseif ($response instanceof \Illuminate\Http\JsonResponse) {
            $said = json_encode($response->getData(true));
        }

        if (str_contains($said, 'Permission denied')) {
            return 'REFUSED';
        }

        return 'ADMITTED (' . $status . ' ' . substr($said, 0, 60) . ')';
    }

    /** A `Customer` row carrying the operator's own type word. */
    private function impostor(): Customer
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        return Customer::create([
            'name' => 'Impostor',
            'email' => 'impostor' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => bcrypt('secret-probe'),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'type' => 'super admin',
        ]);
    }

    /**
     * CONTROL TWO. An ordinary merchant is refused — so the screen is genuinely operator-only and
     * the first assertion is not passing because everybody gets 200.
     */
    #[Test]
    public function test_control_an_ordinary_merchant_is_refused(): void
    {
        [$merchant] = $this->makeTenant();

        $response = $this->actingAs($merchant)->get(self::GUARDED_URI);

        $this->assertNotSame(
            200,
            $response->getStatusCode(),
            'A merchant reached an operator-only screen.'
        );
    }
}
