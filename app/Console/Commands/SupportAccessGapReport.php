<?php

namespace App\Console\Commands;

use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessEnforcement;
use App\Support\SupportAccess\SupportAccessGate;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `J30`, FIRST HALF — HOW OFTEN SUPPORT REACHES A MERCHANT'S DATA WITH NO CONSENT. THE NUMBER.
 * =================================================================================================
 *
 * The owner answered `J30` on 2026-11-30: **"Measure first, then enforce."** This is the
 * measurement. `config('support_access.enforce')` stays `false`; this command reads nothing about
 * enforcement except, for the report's own header, whether it is on — because a count measured
 * under one mode means something different from the same count measured under the other.
 *
 * WHY IT CAN EXIST AT ALL, which is the point that made `J30` answerable rather than a guess:
 * enforcement being off is **not silent**. `StoreController::LoginWithAdmin()` writes a
 * `support_access_ungranted` row every time an operator reaches a merchant with no live grant, so
 * the size of the gap `SUPPORT-004` names is countable BEFORE it is enforced. Nobody had the count,
 * because nothing read those rows.
 *
 * -------------------------------------------------------------------------------------------------
 *  A COMMAND RATHER THAN AN OPERATOR SCREEN, AND THE CHOICE WAS MADE BY READING WHAT EXISTS
 * -------------------------------------------------------------------------------------------------
 *
 * `App\Console\Commands\TokenInventoryReport` is the precedent and the shape is identical: a
 * read-only inventory that exists so an owner decision is taken against a number instead of a
 * guess, for a figure that lives in the PRODUCTION database. Its own docblock says the thing that
 * decides it — *"This container has no production tokens; the command is the instrument, and the
 * figure it is for lives in the production database. Running it in a test or a dev environment
 * tells you about the fixtures, not about the fleet."* That is exactly true here.
 *
 * An operator screen would additionally need a navigation entry, Arabic and English strings and a
 * contrast run, for a figure the owner reads once before taking a decision — and it would put a
 * live number on a page beside the controls that change the thing it measures, which invites
 * reading the two as one surface. If the owner later wants this standing rather than on demand, the
 * query is here to lift.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ONE THING THAT WOULD HAVE MADE THIS REPORT WRONG, MEASURED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 *
 * **`audit_logs.store_id` IS NULL ON EVERY `support_access_ungranted` ROW**, so a report that
 * grouped by it would print "0 stores affected" beside a non-zero count — a measurement that
 * silently stopped measuring, which reads exactly like a result.
 *
 * `App\Support\Audit\AuditAttribution::storeFor()` is why, and both of its limbs decline:
 *
 *   the subject   is the target `User` — there is no grant to be the subject, which is the whole
 *                 fact being recorded (`SupportAccessAudit::recordUngranted()`'s docblock) — and a
 *                 `User` carries no `store_id`, so `storeOfSubject()` answers null.
 *   the actor     is the platform OPERATOR, and the attribution deliberately answers null for them
 *                 rather than the hardcoded `1` that `getCurrentStore()` fabricates.
 *
 * The store ids are in `new_values.stores`, written by the door itself. So this report decodes
 * `new_values` — and `SupportAccessGapReportTest::test_the_premise_...` asserts both halves of that
 * before it reads a single figure, so the day attribution changes, the premise fails rather than
 * the number quietly going wrong.
 *
 * DECODED IN PHP, NOT IN SQL. `JSON_EXTRACT` is a MySQL function and the suite runs on SQLite
 * (`phpunit.xml`), so a JSON predicate in the query would make this command's own tests
 * unrunnable. The precedent is `ReportController`, whose MySQL-only constructs made most of its
 * handlers answer HTTP 500 under the suite and is how a whole file went unmeasured; **those
 * constructs were removed on 2026-12-01, so the figures that used to be quoted here are history and
 * CLAUDE.md s1 owns them** — the HAZARD is what this paragraph is citing, not a current count. The
 * rows are walked in chunks instead, which is engine-neutral and keeps the table's size from being a
 * reason not to run it.
 *
 * -------------------------------------------------------------------------------------------------
 *  IT REPORTS, AND CHANGES NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's answer says so in those words. There is no write in this file — asserted as a census
 * over the comment-stripped source, enumerating the READING verbs rather than hunting for the
 * writing ones — and no branch of it consults a gate or alters a grant. It prints neither a
 * merchant's name nor an operator's: aggregates and distinct counts only, the same restraint
 * `TokenInventoryReport` applies for the same reason, since "who reached whose data" is a
 * different document from "how big is the gap", with a different audience.
 */
class SupportAccessGapReport extends Command
{
    protected $signature = 'support:access-gap
        {--days=30 : How many days back from now to count, when --since is not given}
        {--since= : The first day to count, as a date (YYYY-MM-DD)}
        {--until= : The last day to count, as a date (YYYY-MM-DD). Defaults to today}
        {--json : Print the figures as JSON instead of a table}';

    protected $description = 'Read-only count of support access taken without merchant consent (J30: measure before enforcing)';

    /**
     * Rows read per page.
     *
     * A property rather than a literal so a test can shrink it and drive the paging, which is
     * `TokenInventoryReport`'s own reason for the same field.
     */
    private int $pageSize = 1000;

    public function handle(): int
    {
        [$since, $until] = $this->window();

        if ($since === null) {
            $this->error('--since must not be after --until: that window contains no days.');

            return 2;
        }

        $ungranted = $this->ungranted($since, $until);
        $comparison = $this->comparison($since, $until);

        $figures = [
            'period' => [
                'since' => $since->toDateTimeString(),
                'until' => $until->toDateTimeString(),
                'days' => $since->diffInDays($until) + 1,
            ],
            'enforced' => SupportAccessGate::isEnforced(),
            'enforcement' => $this->enforcement(),
            'ungranted' => $ungranted,
            'comparison' => $comparison,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($figures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        $this->printTable($figures);

        return 0;
    }

    /**
     * The window, or `[null, …]` when it contains no days.
     *
     * WHOLE DAYS, deliberately: `startOfDay()` and `endOfDay()` rather than a bare timestamp, so
     * "since 2026-03-01" includes everything that happened on the first and "until 2026-03-31"
     * includes everything that happened on the last. A bare date is midnight, and a window ending
     * at midnight silently drops a whole day's rows — a boundary this project has already paid for
     * eighteen times in `ReportController`.
     *
     * @return array{0: ?Carbon, 1: Carbon}
     */
    private function window(): array
    {
        $until = $this->option('until')
            ? Carbon::parse((string) $this->option('until'))->endOfDay()
            : Carbon::now()->endOfDay();

        if ($this->option('since')) {
            $since = Carbon::parse((string) $this->option('since'))->startOfDay();
        } else {
            $days = max(1, (int) $this->option('days'));
            $since = $until->copy()->startOfDay()->subDays($days - 1);
        }

        return [$since->greaterThan($until) ? null : $since, $until];
    }

    /**
     * The gap itself.
     *
     * DISTINCT MERCHANTS, OPERATORS AND STORES, not just a row count, because the three answer
     * different questions: twelve rows could be one operator helping one merchant twelve times, or
     * twelve merchants reached once each. Those are the same number and different facts, and the
     * owner is deciding whether to refuse the access.
     *
     * @return array<string, mixed>
     */
    private function ungranted(Carbon $since, Carbon $until): array
    {
        $rows = 0;
        $merchants = [];
        $operators = [];
        $stores = [];
        $doors = [];

        DB::table('audit_logs')
            ->where('action', SupportAccessAudit::UNGRANTED)
            ->whereBetween('created_at', [$since->toDateTimeString(), $until->toDateTimeString()])
            ->orderBy('id')
            ->chunkById($this->pageSize, function ($page) use (&$rows, &$merchants, &$operators, &$stores, &$doors): void {
                foreach ($page as $row) {
                    $rows++;

                    if ($row->subject_id !== null) {
                        $merchants[(int) $row->subject_id] = true;
                    }

                    if ($row->user_id !== null) {
                        $operators[(int) $row->user_id] = true;
                    }

                    /*
                     * `new_values` IS DECODED DEFENSIVELY. It is a json column and a row written by
                     * an older door — or by hand — may carry no `stores` key at all. A missing key
                     * must not become a store id and must not raise: it means "this row cannot tell
                     * us which store", and the row still counts toward the gap, which is the figure
                     * being measured.
                     */
                    $details = json_decode((string) $row->new_values, true);

                    if (is_array($details)) {
                        foreach ((array) ($details['stores'] ?? []) as $storeId) {
                            if ((int) $storeId > 0) {
                                $stores[(int) $storeId] = true;
                            }
                        }

                        $door = $details['door'] ?? null;

                        if (is_string($door) && $door !== '') {
                            $doors[$door] = ($doors[$door] ?? 0) + 1;
                        }
                    }
                }
            });

        ksort($doors);

        return [
            'rows' => $rows,
            'distinct_merchants' => count($merchants),
            'distinct_operators' => count($operators),
            'distinct_stores' => count($stores),
            'by_door' => $doors,
        ];
    }

    /**
     * The counterpart actions over the same window.
     *
     * THE GAP ALONE IS NOT INTERPRETABLE. Twelve ungranted logins beside four consents says the
     * consent screen is in use and support sometimes goes around it; twelve beside none says nobody
     * has consented to anything yet. Enforcing against the first is a different decision from
     * enforcing against the second, so both are in the one report rather than in two.
     *
     * `support_access_refused` is expected to be 0 while enforcement is off — it is the row the
     * ENFORCED mode writes — and it is listed precisely so that a non-zero value says plainly that
     * the mode has changed since the number was last read.
     *
     * @return array<string, int>
     */
    private function comparison(Carbon $since, Carbon $until): array
    {
        $counts = [];

        foreach ([
            SupportAccessAudit::REQUESTED,
            SupportAccessAudit::CONSENTED,
            SupportAccessAudit::REVOKED,
            SupportAccessAudit::USED,
            SupportAccessAudit::EMERGENCY_APPROVED,
            SupportAccessAudit::EMERGENCY_DECLINED,
            SupportAccessAudit::REFUSED,
            // The two states that say the figure above may be measuring nothing. NOT_READY is the
            // decisive one: a non-zero count means support reached merchant data while the
            // mechanism could not express a consent at all, so those accesses are not evidence
            // about consent. GRACE counts accesses that WOULD have been refused had the
            // first-deploy window already closed -- the figure that says whether it may close.
            SupportAccessAudit::NOT_READY,
            SupportAccessAudit::GRACE,
        ] as $action) {
            $counts[$action] = DB::table('audit_logs')
                ->where('action', $action)
                ->whereBetween('created_at', [$since->toDateTimeString(), $until->toDateTimeString()])
                ->count();
        }

        return $counts;
    }

    /**
     * THE STATE OF THE MECHANISM ITSELF, BECAUSE THE GAP FIGURE IS NOT INTERPRETABLE WITHOUT IT.
     *
     * `support_access.enforce` was a boolean and this report printed it as ON or OFF. Two states
     * were not enough, and the missing one is the one that invalidates the whole measurement:
     * **if the mechanism is not deployed, every access is ungranted BY CONSTRUCTION**, because no
     * consent can be expressed at all. `SUPPORT-004` (c) records that the migration is NOT applied
     * to production — which is the database this command's next action points it at. So a reader
     * could have taken a 100% gap as evidence about how support behaves when it was only evidence
     * that a migration had not run, and then answered the enforcement question from it.
     *
     * The door no longer writes `support_access_ungranted` in that state (it writes
     * `support_access_enforcement_not_ready`), so the figure is clean going forward; this block and
     * the warning in `printTable()` are what say so for a window that straddles the change.
     *
     * @return array<string, mixed>
     */
    private function enforcement(): array
    {
        $mode = SupportAccessEnforcement::mode();
        $graceEndsAt = SupportAccessEnforcement::graceEndsAt();

        return [
            'mode' => $mode,
            'refuses_ungranted_access' => SupportAccessEnforcement::refuses($mode),
            'ready' => SupportAccessEnforcement::isReady(),
            'not_ready_reason' => SupportAccessEnforcement::notReadyReason(),
            'enforcement_starts_at' => SupportAccessEnforcement::parseConfiguredStart()?->toIso8601String(),
            'grace_window_open_until' => $graceEndsAt?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $figures */
    private function printTable(array $figures): void
    {
        $this->newLine();
        $this->line('Support access without merchant consent — J30, "measure first, then enforce"');
        $this->line('=============================================================================');
        $this->line(sprintf(
            '  period        %s to %s  (%d days)',
            $figures['period']['since'],
            $figures['period']['until'],
            $figures['period']['days']
        ));
        $this->line('  enforcement   ' . ($figures['enforced'] ? 'ON' : 'OFF') . '   (config support_access.enforce)');
        $this->line('  mode          ' . strtoupper((string) $figures['enforcement']['mode'])
            . '   (refuses an ungranted access: '
            . ($figures['enforcement']['refuses_ungranted_access'] ? 'YES' : 'no') . ')');

        if ($figures['enforcement']['not_ready_reason'] !== null) {
            $this->line('  NOT READY     ' . (string) $figures['enforcement']['not_ready_reason']);
        }

        if ($figures['enforcement']['grace_window_open_until'] !== null) {
            $this->line('  grace until   ' . (string) $figures['enforcement']['grace_window_open_until']
                . '   (ungranted access is admitted and recorded until then)');
        }

        $this->newLine();

        $this->line('  ' . str_pad(SupportAccessAudit::UNGRANTED, 38) . (string) $figures['ungranted']['rows']);
        $this->line('    ' . str_pad('distinct merchants reached', 36) . (string) $figures['ungranted']['distinct_merchants']);
        $this->line('    ' . str_pad('distinct operators', 36) . (string) $figures['ungranted']['distinct_operators']);
        $this->line('    ' . str_pad('distinct stores named on the rows', 36) . (string) $figures['ungranted']['distinct_stores']);

        foreach ((array) $figures['ungranted']['by_door'] as $door => $count) {
            $this->line('    ' . str_pad('by door: ' . $door, 36) . (string) $count);
        }

        $this->newLine();
        $this->line('  for comparison, in the same period');

        foreach ((array) $figures['comparison'] as $action => $count) {
            $this->line('    ' . str_pad($action, 36) . (string) $count);
        }

        /*
         * THE WARNING THAT PROTECTS THE DECISION. Printed from the ROW COUNT over the window, not
         * from today's config: the question is whether the mechanism was deployable while these
         * rows were written, and a config read today cannot answer that for a past window.
         */
        $notReady = (int) ($figures['comparison'][SupportAccessAudit::NOT_READY] ?? 0);

        if ($notReady > 0 || $figures['enforcement']['ready'] === false) {
            $this->newLine();
            $this->error('  THE FIGURE ABOVE MAY BE MEASURING AN UNDEPLOYED MECHANISM.');
            $this->line('    ' . $notReady . ' access(es) in this window were taken while support access');
            $this->line('    could not be authorised at all -- no schema, or an unreadable');
            $this->line('    enforcement_starts_at. No consent CAN exist in that state, so those');
            $this->line('    accesses are not evidence about consent and must not be read as a gap.');
            $this->line('    Apply the migration (SUPPORT-004 (c) needs separate authorisation),');
            $this->line('    then re-measure. `php artisan support:access-arm` reports readiness.');
        }

        $this->newLine();
        $this->line('  WHAT THIS NUMBER IS');
        $this->line('    How often support reached a merchant\'s data with no live, consented grant,');
        $this->line('    in the period above, on the doors that consult the grant mechanism.');
        $this->newLine();
        $this->line('  WHAT IT IS NOT');
        $this->line('    It is not a count of wrongdoing: with enforcement off and no consent screen');
        $this->line('    in use, EVERY legitimate support login is one of these rows.');
        $this->line('    It is not every path to a merchant\'s data either — only the doors that');
        $this->line('    consult the mechanism write these rows, and today that is impersonation.');
        $this->line('    Run it against the database the figure is about: in a test or a development');
        $this->line('    environment it describes the fixtures.');
        $this->newLine();
    }
}
