<?php

namespace Tests\Unit\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAccessLog;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycRenewal;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Kyc\MakesKycFixtures;
use Tests\TestCase;

/**
 * `KYC-002`'s RENEWAL CLAUSE — THE SWEEP THAT NOW RUNS NIGHTLY, AND WHAT IT STILL MUST NOT DO.
 * =================================================================================================
 *
 * «إدارة الوثائق الخاصة والمراجعات والتجديد وسجلات الوصول» — *manage private documents, reviews,
 * renewal and access logs*. The renewal limb is `KycRenewal::sweep()`, reached by
 * `php artisan kyc:expire`, which is registered as a command, tested, and — since `J85` on
 * 2026-12-02 — **scheduled daily**.
 *
 * THIS FILE'S SUBJECT CHANGED SIDES AND THE FILE WAS KEPT. It was written to ratchet an ABSENCE:
 * the command refused to schedule itself because the cadence was an operations decision, nothing
 * checked that refusal, and a lane adding a schedule entry would have taken the decision silently.
 * The owner has now taken it — *"Authorize daily scheduled KYC expiry processing in development and
 * test. Preserve audit evidence. Do not invent new notification, suspension or entitlement
 * policies."* — so `test_the_kyc_expiry_sweep_is_deliberately_not_scheduled` became
 * `test_the_kyc_expiry_sweep_is_scheduled_daily`, asserting the expression and not merely the
 * presence. Deleting the case instead would have thrown away the only thing standing between the
 * owner's *daily* and somebody's `everyMinute()`.
 *
 * AND THE GRANT CAME WITH TWO REFUSALS, which are the two cases added with it: the sweep must
 * preserve its audit evidence (one `audit_logs` row per transition) and must still tell nobody.
 *
 * AND "NOT SCHEDULED" HAD TO BE ASKED OF THE CONTAINER RATHER THAN OF THE FILE, which is the first
 * thing this file measured and the reason the premise case below enumerates eleven entries.
 * `routes/console.php` declares **four**; the booted schedule holds **eleven** — `inspire` from the
 * framework and **six `lynomia:*` commands** registered by the first-party LynomiaChat module, which
 * `PackageServiceProvider`'s `$staticAddons` loads with `add_on_managers` EMPTY (CLAUDE.md section
 * 1). So a census over `routes/console.php` as text would have been blind to **seven of the eleven**
 * and could have answered "nothing else is scheduled" while six module commands ran every minute —
 * the same shape as reading a Markdown source instead of the rendered DOM.
 *
 * SO ON EVERY DEPLOYMENT OF THIS BRANCH THE SWEEP HAS NEVER RUN, AND THE FIRST QUESTION IS WHETHER
 * THAT GRANTS ANYTHING. It does not, and that is the load-bearing fact this file pins. `ExpireKyc
 * Verifications`' own docblock asserts it in prose — *"a record whose expiry passed an hour ago is
 * already not current... A missed run therefore cannot GRANT anything"* — and
 * `KycRenewalTest::test_an_expired_document_is_not_current_before_any_sweep_runs` asserts it for a
 * DOCUMENT. Two things were left unasserted and are asserted here:
 *
 *   1. the same for a verification **RECORD**, which is the object an operator and every reader
 *      actually ask "is this store verified" of;
 *   2. that running the sweep does not CHANGE the answer for any record — expired, unexpired or
 *      undated. That is the difference between "the sweep is bookkeeping" and "the sweep is the
 *      control", and only the first is safe to leave unscheduled. It is a stronger statement than
 *      `test_the_sweep_changes_nothing_but_the_status`, which reads the columns rather than the
 *      entitlement answer those columns feed.
 *
 * AND THE ABSENCE OF THE SCHEDULE ENTRY IS ITSELF RATCHETED, which is the point of the third case.
 * The command's docblock says *"IT IS NOT SCHEDULED HERE... how often a platform runs its
 * compliance housekeeping is an operations decision"* — a deliberate refusal, and the right one, of
 * exactly the kind `OPS-003` makes about alert severities. But nothing checked it, so a lane adding
 * `Schedule::command('kyc:expire')` would silently make that paragraph false and would take an
 * operations decision nobody had been asked for. Now it reddens, and whoever reddens it is sent to
 * `J85`.
 *
 * WHY THIS IS A Unit TEST THAT TOUCHES THE DATABASE: so does `KycRenewalTest`, in this same
 * directory and suite, for the same reason — the sweep is a database operation and the claim is
 * about rows. The schedule case needs no database at all and is in the same file because it is the
 * same finding.
 */
final class KycExpirySweepCadenceTest extends TestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    /**
     * EVERY SCHEDULED COMMAND, AS THE APPLICATION DECLARES IT.
     *
     * Read off the container's own `Schedule`, not off `routes/console.php` as text: a census over
     * the file would be satisfied by a commented-out entry and blind to one added anywhere else,
     * and `CLAUDE.md` records eight occasions on which a census was satisfied by prose about the
     * thing it measures.
     *
     * @return list<string>
     */
    private function scheduledCommands(): array
    {
        $found = [];

        foreach (app(Schedule::class)->events() as $event) {
            $found[] = (string) ($event->command ?? $event->getSummaryForDisplay());
        }

        return $found;
    }

    /**
     * THE PREMISE, FIRST: the application really does declare a schedule in this environment.
     *
     * Without it the next case passes by reading an empty list — "kyc:expire is not scheduled"
     * would be true of a container that scheduled nothing at all, which is failure mode 1 in the
     * project skill's list of ways a test passes for the wrong reason.
     */
    public function test_premise_the_application_declares_a_schedule_at_all(): void
    {
        $commands = $this->scheduledCommands();

        $this->assertNotSame([], $commands, 'premise: no scheduled command was found, so the next case reads nothing');

        $this->assertCount(
            16,
            $commands,
            "the number of scheduled commands moved. That is not this file's subject, but it is this "
            . "file's premise, and the figure is the BOOTED schedule's, not `routes/console.php`'s: "
            . "six `lynomia:*` commands come from the first-party LynomiaChat module's provider, "
            . "`inspire` from the framework, and the rest (`zid:process-events`, two `analytics:*`, "
            . "three `marketing:*`, `kyc:expire` and two `app-studio:*`) from the application's own "
            . "schedule. The two `marketing:*` recovery commands arrived with the marketing lane at the "
            . "2026-12-06/07 integration; the two `app-studio:*` commands (`run-exports` every minute, "
            . "`prune-exports` daily) arrived with the Phase 07 App Builder generation worker (AB-05) on "
            . "2026-12-21. Read the new one, then update this figure.\n  found: " . implode(', ', $commands)
        );
    }

    /**
     * AND `kyc:expire` IS NOW AMONG THEM, DAILY — `J85`, answered 2026-12-02.
     *
     * THIS CASE USED TO ASSERT THE OPPOSITE and it is replaced rather than deleted, because the
     * absence it pinned was a deliberate refusal and the owner has now lifted it:
     *
     *   > "Authorize daily scheduled KYC expiry processing in development and test. Preserve audit
     *   > evidence. Do not invent new notification, suspension or entitlement policies."
     *
     * So the ratchet turns over rather than off. What it pinned was "nobody took the cadence
     * decision"; what it pins now is the cadence the owner took — **daily**, and daily exactly. A
     * lane that makes this hourly, or every minute, is taking a different decision from the one
     * granted, and the expression is asserted rather than merely the presence of the entry.
     */
    public function test_the_kyc_expiry_sweep_is_scheduled_daily(): void
    {
        $scheduled = implode(' | ', $this->scheduledCommands());

        $this->assertStringContainsString(
            'kyc:expire',
            $scheduled,
            "`kyc:expire` has left the schedule. `J85` authorised a DAILY sweep in development and "
            . "test; removing the entry withdraws an owner decision. If it is being withdrawn on "
            . "purpose, say so at BOTH sites -- `routes/console.php` and "
            . "`ExpireKycVerifications`' docblock -- and then change this case."
            . "\n  scheduled: " . $scheduled
        );

        $expressions = [];

        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) ($event->command ?? $event->getSummaryForDisplay()), 'kyc:expire')) {
                $expressions[] = (string) $event->expression;
            }
        }

        $this->assertSame(
            ['0 0 * * *'],
            $expressions,
            "`kyc:expire` is scheduled, but not once daily. `J85` authorised *daily* processing; a "
            . "different cadence is a different decision -- an hourly sweep writes up to 24 times "
            . "the audit rows for the same lapses, and `everyMinute()` would do so 1,440 times. "
            . "Exactly one entry, at `0 0 * * *`."
        );
    }

    /**
     * AND THE SWEEP TELLS NOBODY — the half of `J85` that is a refusal rather than a grant.
     *
     * *"Do not invent new notification, suspension or entitlement policies."* A lapse notification
     * is a communication about a merchant's standing, and nothing in the three approved `KYC-*`
     * sentences says a merchant is told, by what channel, or in whose words. Before `J85` the sweep
     * ran nowhere, so the absence was free; now it runs every night on every deployment of this
     * branch, and the absence is a property that has to hold on a schedule.
     *
     * DRIVEN THROUGH THE COMMAND AND NOT THE SERVICE, because the schedule invokes the command and
     * a notification could be added at either layer.
     *
     * THE PREMISE IS THE LOAD-BEARING HALF: without it this passes against a sweep that found
     * nothing to expire, which is failure mode 3 in the project skill's list -- a precondition
     * never met, so the handler was never reached. The fixture has one record to expire and the
     * assertion below proves the sweep expired it.
     */
    public function test_the_sweep_notifies_nobody(): void
    {
        [, , $expired] = $this->expiredRecordFixture();

        Notification::fake();
        Mail::fake();

        $this->artisan('kyc:expire')->assertSuccessful();

        $this->assertSame(
            KycVerification::EXPIRED,
            (string) DB::table('kyc_verifications')->where('id', $expired->id)->value('status'),
            'premise: the sweep expired nothing, so "it notified nobody" is vacuous'
        );

        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    /**
     * AND IT PRESERVES THE AUDIT EVIDENCE — the other half of `J85`, as a positive.
     *
     * *"Preserve audit evidence."* One access-log row per transition, which is the whole reason the
     * sweep writes through Eloquent in a chunked loop rather than one bulk `update()`. Asserted
     * through the raw table: a count that the sweep's own reader produced could be wrong in the
     * same direction as the sweep.
     */
    public function test_the_sweep_writes_one_audit_row_per_transition(): void
    {
        [, , $expired] = $this->expiredRecordFixture();

        $before = (int) DB::table('audit_logs')->count();

        $this->artisan('kyc:expire')->assertSuccessful();

        $rows = DB::table('audit_logs')
            ->where('action', KycAccessLog::VERIFICATION_EXPIRED)
            ->where('subject_type', KycVerification::class)
            ->where('subject_id', $expired->id)
            ->count();

        $this->assertSame(
            1,
            (int) $rows,
            'the nightly sweep transitioned a verification and left no audit row for it, so `J85`\'s '
            . '"preserve audit evidence" is not satisfied by the thing the schedule now runs'
        );

        $this->assertGreaterThan(
            $before,
            (int) DB::table('audit_logs')->count(),
            'premise: the log did not grow at all'
        );
    }

    /**
     * THE RECORD-LEVEL CLAIM: an approved verification whose expiry has passed is already not
     * current, with no sweep ever having run.
     */
    public function test_an_expired_record_is_not_current_before_any_sweep_runs(): void
    {
        [, , $record] = $this->expiredRecordFixture();

        $this->assertSame(KycVerification::APPROVED, (string) $record->status,
            'premise: the stored status still says approved, which is what makes this case worth making');

        $this->assertFalse(
            $record->isCurrent(),
            'an approved verification whose expiry date has passed read as CURRENT before the sweep '
            . 'ran -- which would make the unscheduled sweep a control rather than bookkeeping'
        );
    }

    /**
     * AND THE SWEEP DOES NOT CHANGE THE ANSWER, for any of the three shapes a record can have.
     *
     * This is the case that decides whether leaving the command unscheduled is safe. If any answer
     * moved, the sweep would be part of the entitlement decision and an unscheduled sweep would be
     * a bug rather than a cadence question.
     */
    public function test_the_sweep_changes_no_entitlement_answer(): void
    {
        [$merchant, $store, $expired] = $this->expiredRecordFixture();

        $unexpired = $this->kycRecord($store, KycAuthority::GOVERNMENT_LICENCE, KycVerification::COMPANY, $merchant);
        $unexpired->forceFill([
            'status' => KycVerification::APPROVED,
            'expires_on' => Carbon::now()->addMonth()->toDateString(),
        ])->save();

        $undated = $this->kycRecord($store, KycAuthority::PAYMENT_PROVIDER, KycVerification::COMPANY, $merchant);
        $undated->forceFill(['status' => KycVerification::APPROVED, 'expires_on' => null])->save();

        $before = [
            'expired' => $expired->fresh()->isCurrent(),
            'unexpired' => $unexpired->fresh()->isCurrent(),
            'undated' => $undated->fresh()->isCurrent(),
        ];

        $this->assertSame(
            ['expired' => false, 'unexpired' => true, 'undated' => true],
            $before,
            'premise: the three shapes answer differently from one another, else the comparison below '
            . 'is between three identical values and proves nothing'
        );

        KycRenewal::sweep();

        $after = [
            'expired' => $expired->fresh()->isCurrent(),
            'unexpired' => $unexpired->fresh()->isCurrent(),
            'undated' => $undated->fresh()->isCurrent(),
        ];

        $this->assertSame(
            $before,
            $after,
            'the sweep CHANGED an entitlement answer. Then it is not bookkeeping: it is part of the '
            . 'decision, and leaving `kyc:expire` unscheduled is a defect rather than the open '
            . 'cadence question `J85` describes.'
        );
    }

    /**
     * WHAT THE SWEEP DOES CHANGE, so the case above is not read as "the sweep does nothing".
     *
     * Asserted through the raw table. `KycVerification` is neither in `config/tenancy.php`'s
     * `scoped_models` nor `Cachable`, so an Eloquent read would be exact here — the raw read is
     * used anyway, because that premise is itself something a later change could break and a raw
     * read cannot be wrong about it either way.
     */
    public function test_the_sweep_does_transition_the_stored_status(): void
    {
        [, , $expired] = $this->expiredRecordFixture();

        $this->assertSame(
            KycVerification::APPROVED,
            (string) DB::table('kyc_verifications')->where('id', $expired->id)->value('status')
        );

        KycRenewal::sweep();

        $this->assertSame(
            KycVerification::EXPIRED,
            (string) DB::table('kyc_verifications')->where('id', $expired->id)->value('status'),
            'the sweep left the stored status alone, so running it achieves nothing at all and the '
            . 'cadence question is moot -- which contradicts the renewal clause having a mechanism'
        );
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store, 2: KycVerification} */
    private function expiredRecordFixture(): array
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA, KycVerification::COMPANY, $merchant);

        $record->forceFill([
            'status' => KycVerification::APPROVED,
            'expires_on' => Carbon::now()->subDays(30 + (int) config('kyc.expiry_grace_days', 0))->toDateString(),
        ])->save();

        return [$merchant, $store, $record->fresh()];
    }
}
