<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();
Schedule::command('zid:process-events')->everyMinute()->withoutOverlapping();

/*
 * ANA-003 — the merchant analytics exports whose schedule is due.
 *
 * HOURLY, NOT EVERY MINUTE. The runner computes each row's next due time from NOW when it claims
 * it, so the tick rate only bounds how late a report can be, not how often one is sent. Hourly
 * keeps a daily schedule accurate to within an hour and costs 24 near-empty queries a day instead
 * of 1,440.
 *
 * `withoutOverlapping()` as well as the runner's own conditional claim. The claim is what makes
 * double-sending impossible; this is what stops two ticks competing for the same rows and doing the
 * work twice over for nothing.
 *
 * NOTE WHAT THIS DOES NOT GUARANTEE: `php artisan schedule:run` must be in the server's crontab,
 * and the project's Phase 7 readiness notes record that as an unverified item for production. The
 * merchant-facing list shows each schedule's last run for exactly that reason -- see
 * `ScheduledReportRunner`.
 */
Schedule::command('analytics:send-scheduled-reports')->hourly()->withoutOverlapping();

/*
 * ANA-009 — the metric floors each merchant set, checked hourly.
 *
 * HOURLY FOR THE SAME REASON ANA-003 IS, and it is safe for a different one: the alert is
 * deduplicated on the PERIOD (metric plus the window's end date), not on the run, so twenty-four
 * ticks over one breached day record ONE notice. The tick rate bounds how late an alert can be, not
 * how many there are.
 *
 * IT DOES NOTHING ON A PLATFORM WHERE NOBODY HAS SET A FLOOR, which is the shipped state: the
 * command's candidate set comes from `settings`, so with no configuration it answers in one query
 * and returns. There is no default threshold anywhere in this feature, by design — choosing one
 * would be inventing a business policy.
 *
 * THE SAME CAVEAT AS ANA-003: `php artisan schedule:run` must be in the server's crontab, which the
 * Phase 7 readiness notes record as unverified for production.
 */
Schedule::command('analytics:check-metric-thresholds')->hourly()->withoutOverlapping();

/*
 * MKT-007 — the recovery sweep.
 *
 * HOURLY, because the requirement's measured complaint was that nothing looks for an abandoned
 * basket unless a person remembers to. `withoutOverlapping()` because two concurrent sweeps race on
 * the dedup insert -- the unique key would refuse the second row, but a lock is cheaper than an
 * exception per candidate.
 *
 * IT SENDS NOTHING, and that is the owner's instruction rather than an unfinished edge: automatic
 * promotional sending stays disabled until the required consent enforcement is approved and active.
 * The sweep queues what it finds and records WHICH gate held it, so switching sending on later is a
 * deliberate release of a known backlog rather than a surprise.
 *
 * IT DOES NOTHING ON A PLATFORM WHERE NOBODY HAS SET AN AGE, which is the shipped state: there is no
 * default age anywhere in this feature, because how long before a basket counts as abandoned is a
 * marketing judgement.
 *
 * SAME CAVEAT AS ITS TWO SIBLINGS: `php artisan schedule:run` must be in the server's crontab, which
 * the Phase 7 readiness notes record as unverified for production -- so the screen says so too.
 */
Schedule::command('marketing:detect-recovery-candidates')->hourly()->withoutOverlapping();
/*
 * KYC-002 — the compliance renewal sweep. `J85`, answered 2026-12-02.
 *
 * DAILY, AND THE CADENCE IS THE OWNER'S RATHER THAN ENGINEERING'S. `ExpireKycVerifications`'
 * docblock refused to schedule this for nine days, on the grounds that how often a platform runs
 * its compliance housekeeping is an operations decision; `KycExpirySweepCadenceTest` ratcheted the
 * absence so that nobody could take the decision quietly. The owner has now taken it:
 *
 *   > "Authorize daily scheduled KYC expiry processing in development and test. Preserve audit
 *   > evidence. Do not invent new notification, suspension or entitlement policies."
 *
 * DAILY AND NOT HOURLY, UNLIKE ITS FOUR NEIGHBOURS ABOVE, and the reason is the opposite of theirs.
 * Each of those is deduplicated, so a higher tick rate only bounds how late their work can be. This
 * one is NOT deduplicated — it writes one `audit_logs` row per transition, every time it finds one
 * — but its subject is a DATE, and a date changes once a day. An hourly sweep would therefore find
 * the same day's lapses at 00:00 and nothing at 01:00 through 23:00: no extra rows, and no extra
 * information either. Daily is the owner's word and is also the only rate at which the work exists.
 *
 * IT GRANTS NOTHING AND WITHDRAWS NOTHING. `KycVerification::isCurrent()` and
 * `KycDocument::isCurrent()` read the stored date, so a record whose expiry passed an hour ago is
 * ALREADY not current whether or not this has run — asserted in both directions by
 * `KycExpirySweepCadenceTest::test_the_sweep_changes_no_entitlement_answer`. So turning the schedule
 * on cannot change any entitlement answer on any deployment of this branch. What it changes is that
 * the operator's screens stop showing `approved` against a record that lapsed, and that the lapse
 * is in the audit trail on the day it happened rather than on the day somebody noticed.
 *
 * AND IT TELLS NOBODY. No merchant notification, no suspension, no plan withdrawal — `J85`'s second
 * sentence, and `D-P6-46` is still open on what a lapse costs. A lapse notification is a
 * communication about a merchant's standing and the owner withheld it;
 * `KycExpirySweepCadenceTest::test_the_sweep_notifies_nobody` fakes both the notification and the
 * mail transports and asserts nothing left through either, with a premise proving the sweep really
 * did expire something.
 *
 * `withoutOverlapping()` for the same reason as its neighbours: a second concurrent sweep would find
 * the first one's rows mid-transition and could write a duplicate audit row for one lapse.
 *
 * SAME CAVEAT AS ALL FOUR ABOVE: `php artisan schedule:run` must be in the server's crontab, which
 * the Phase 7 readiness notes record as unverified for production. `J85` authorises this in
 * development and test; it is not a production deployment and does not imply one.
 */
Schedule::command('kyc:expire')->daily()->withoutOverlapping();

/*
 * `P05-09` — THE MERCHANT CAMPAIGNS WHOSE SCHEDULED TIME HAS PASSED.
 *
 * EVERY FIVE MINUTES, NOT HOURLY, AND THE DIFFERENCE IS THE PRODUCT RATHER THAN THE COST. Its four
 * siblings above are hourly because an hour's lateness is invisible in a daily report, a threshold
 * check or a KYC lapse. A merchant who schedules a campaign for 09:00 and sees it go at 09:58 has
 * been given a schedule that does not work; a five-minute window is the coarsest one in which
 * "scheduled for 9" still means nine. The query is one indexed read over
 * (`status`, `scheduled_at`) and answers nothing almost every time.
 *
 * **THIS ONE SENDS, UNLIKE `marketing:detect-recovery-candidates` ABOVE, AND THAT IS A DECISION
 * RATHER THAN AN INCONSISTENCY.** The recovery sweep is held because nobody asked for an
 * abandoned-basket nudge and consent enforcement is not yet approved. A campaign was composed by a
 * merchant, aimed at an audience they chose, and reaches only addresses with an explicit `granted`
 * consent event — `App\Support\Marketing\CampaignAudience` requires one in every enforcement mode,
 * which is the condition the recovery sweep is waiting on. The schedule only defers an action the
 * merchant has already taken. The command's own docblock carries the full argument.
 *
 * `withoutOverlapping()` IS NOT THE DUPLICATION CONTROL. `CampaignSender` claims a campaign with a
 * conditional `UPDATE` and writes each recipient through a unique index before handing the message
 * over, so a concurrent run loses the race cleanly. This flag only keeps the process table tidy.
 *
 * SAME CAVEAT AS ALL FIVE ABOVE: `php artisan schedule:run` must be in the server's crontab, which
 * this product cannot verify. The campaign screen shows each campaign's status and its due time for
 * exactly that reason — a schedule that never fires reads as a row still saying "Scheduled" past
 * its time, rather than as silence.
 */
Schedule::command('marketing:send-due-campaigns')->everyFiveMinutes()->withoutOverlapping();

/*
 * `MKT-007` — THE RECOVERY RELEASE SWEEP.
 *
 * `marketing:detect-recovery-candidates` (above) looks and queues; this sends. The split is why
 * detection can run for every store with no consent question while sending runs only for stores
 * whose merchant switched it on, and the two are scheduled separately so a merchant enabling
 * automation does not have to wait for the next detection pass.
 *
 * `withoutOverlapping()` IS NOT THE DUPLICATE CONTROL and must not be mistaken for it. The control
 * is the nudge ledger's identity key, which the sweep shares with the merchant's one-click button,
 * so two overlapping passes -- or a pass overlapping a merchant's click -- lose the race cleanly.
 * This flag only keeps a slow pass from stacking.
 */
Schedule::command('marketing:release-recovery-nudges')->everyFiveMinutes()->withoutOverlapping();

/*
 * Phase 07 App Builder (AB-05) — drain the App Studio source-generation queue (design §5.1).
 *
 * EVERY MINUTE with `withoutOverlapping()`, the `zid:process-events` precedent. The claim routine is
 * conditional (one running export per project, oldest first) so a tick that overlaps the previous one
 * competes cleanly rather than double-running; the flag only stops a slow drain from stacking. The
 * design depends on the scheduler, not on a queue worker being configured (an open operator question),
 * and a future `ShouldQueue` job would call the same `claimNext()` routine.
 */
Schedule::command('app-studio:run-exports')->everyMinute()->withoutOverlapping(20); // minutes: a killed drain must not stop all builds for a day

/*
 * Phase 07 App Builder (AB-05) — delete expired export archives, keeping the latest per project
 * (design §6.2). Daily; the archive is large and reproducible from its revision, so only the bytes
 * are removed — the export row (hashes, history) stays.
 */
Schedule::command('app-studio:prune-exports')->daily()->withoutOverlapping(120);
