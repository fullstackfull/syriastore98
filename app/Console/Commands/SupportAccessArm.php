<?php

namespace App\Console\Commands;

use App\Models\SupportAccessGrant;
use App\Support\SupportAccess\SupportAccessEnforcement;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * THE BOOTSTRAP PATH: WHAT TO SET, AND WHETHER IT IS SAFE TO SET IT YET.
 * =================================================================================================
 *
 * `SUPPORT-004` (b). The requirement row records enforcement as off by default with a true reason —
 * *"`true` with an empty grant table would refuse EVERY support login on first deploy"* — and that
 * reason can never be spent, because the day enforcement is switched on is always a day the table
 * is empty. `SupportAccessEnforcement`'s grace window removes it. This command is how a person
 * finds that out before they flip anything.
 *
 * -------------------------------------------------------------------------------------------------
 *  READ-ONLY. IT ARMS NOTHING.
 * -------------------------------------------------------------------------------------------------
 *
 * The name is the question it answers — *is this armed, and may it be* — not a mutation. It writes
 * no row, no file and no config value, for two reasons and the second is the binding one:
 *
 *  1. `config/support_access.php` reads both keys from `env()`, so the values live in an env file
 *     this process has no business rewriting, and a config value written at runtime would be lost
 *     on the next boot while reading as applied.
 *  2. **SWITCHING ENFORCEMENT ON IS THE OWNER'S DECISION — question 1 in
 *     `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, answered on
 *     2026-11-30 with "measure first, then enforce".** A command that flipped it would take that
 *     decision by being run, and CLAUDE.md §4.1 is explicit that an engineering deferral is not an
 *     owner decision. So this prints the two lines to add and stops.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT CHECKS, AND WHY EACH ONE WOULD OTHERWISE BE FOUND THE HARD WAY
 * -------------------------------------------------------------------------------------------------
 *
 *   the schema          `SUPPORT-004` (c): the migration is NOT applied to production. Before this
 *                       slice the support login door answered **HTTP 500** on such a host — the
 *                       gate queried a missing table from above the enforcement test. That is now
 *                       a loud admit instead, and this is where it is meant to be noticed.
 *   the window          A mistyped `enforcement_starts_at` makes the mechanism unready. Resolved
 *                       and printed here, so a typo is caught before the flip rather than after.
 *   the consent surface Enforcement with no way for a merchant to consent is a lockout with extra
 *                       steps. Both surfaces exist (`GET /support-access` and the operator queue);
 *                       their routes are asserted present rather than assumed, because a route
 *                       removed by a later change would make this advice wrong and silent.
 *   live grants         Reported, NEVER required. An empty table must not block arming: it is the
 *                       state every first deploy is in, and requiring grants first is the circular
 *                       objection this whole mechanism exists to break. It is printed so the reader
 *                       knows how many merchants would hit the grace window on day one.
 *
 * Exit codes: `0` ready, `1` not ready (the reason is printed). So it can gate a deploy step.
 */
class SupportAccessArm extends Command
{
    protected $signature = 'support:access-arm {--grace-days=14 : Days of grace to recommend}';

    protected $description = 'Report whether support-access enforcement is safe to switch on, and what to set';

    public function handle(): int
    {
        $mode = SupportAccessEnforcement::mode();
        $ready = SupportAccessEnforcement::isReady();
        $reason = SupportAccessEnforcement::notReadyReason();

        $this->newLine();
        $this->line('Support access enforcement — readiness and the lines to set');
        $this->line('==========================================================');
        $this->line('  config support_access.enforce      ' . (SupportAccessGate::isEnforced() ? 'true' : 'false'));
        $this->line('  resolved mode                      ' . strtoupper($mode));
        $this->line('  refuses an ungranted access         ' . (SupportAccessEnforcement::refuses($mode) ? 'YES' : 'no'));
        $this->newLine();

        $this->line('  PRECONDITIONS');
        $this->checkLine('grant schema applied', $this->schemaApplied(), SupportAccessSchema::fault());
        // ASK "RELATIVE" FIRST, because `configuredStartIsUnreadable()` is TRUE for a relative
        // value too -- it is defined as "present and `parseConfiguredStart()` answers null", and a
        // relative expression now answers null by design. Until 2026-12-05 this line therefore
        // printed `cannot be parsed: '+14 days'` for a value that parses perfectly well, sending
        // the operator to hunt a typo there is none of. That is the exact wrong remedy
        // `notReadyReason()`'s own ordering exists to avoid, and an independent review found the
        // command still carrying it after the predicate had been fixed.
        $startIsRelative = SupportAccessEnforcement::configuredStartIsRelative();
        $startIsUnreadable = SupportAccessEnforcement::configuredStartIsUnreadable();

        // The label must fit `checkLine()`'s 34-column pad or the detail is printed flush against
        // it with no space -- measured: `enforcement_starts_at is a fixed instantcannot be parsed`.
        $this->checkLine('enforcement_starts_at usable', ! $startIsUnreadable && ! $startIsRelative,
            $startIsRelative
                ? 'is RELATIVE, so it names a different instant on every request: '
                    . var_export(config('support_access.enforcement_starts_at'), true)
                    . ' — write the date it falls on'
                : ($startIsUnreadable
                    ? 'cannot be parsed: ' . var_export(config('support_access.enforcement_starts_at'), true)
                    : null));
        $this->checkLine('merchant consent surface routed', $this->routeExists('support-access.index'), null);
        $this->checkLine('operator request/approval surface routed', $this->operatorSurfaceRouted(), null);

        $this->newLine();
        $this->line('  CONTEXT (reported, never required — an empty table must not block arming)');
        $this->line('    live consented grants            ' . $this->liveGrantCount());
        $this->line('    grants of any state              ' . $this->totalGrantCount());

        $configured = SupportAccessEnforcement::parseConfiguredStart();
        $graceOpen = SupportAccessEnforcement::graceEndsAt();

        $this->newLine();

        if ($configured !== null) {
            $this->line('  CONFIGURED WINDOW');
            $this->line('    enforcement_starts_at            ' . $configured->toIso8601String());
            $this->line('    state                            ' . ($graceOpen !== null
                ? 'OPEN — ungranted access is admitted and recorded as support_access_enforcement_grace'
                : 'CLOSED — ungranted access is refused once enforce is true'));
        } elseif ($startIsRelative) {
            // THE SECOND LINE THE REVIEW CAUGHT. `parseConfiguredStart()` answers null here, so
            // without this branch the report fell through to "none" below and told the operator
            // enforcement would be IMMEDIATE -- the opposite of the truth, since a relative value
            // makes the mechanism NOT READY and nothing is refused at all.
            $this->line('  CONFIGURED WINDOW                  unusable');
            $this->line('    enforcement_starts_at is relative (' . var_export(config('support_access.enforcement_starts_at'), true) . '),');
            $this->line('    so it moves forward on every request and no window can be honoured. This is');
            $this->line('    NOT immediate enforcement and NOT an open grace window: the mechanism is NOT');
            $this->line('    READY, ungranted access is admitted and recorded, and the remedy is to write');
            $this->line('    the fixed instant the expression was meant to fall on.');
        } else {
            $this->line('  CONFIGURED WINDOW                  none');
            $this->line('    With enforce=true and no window, enforcement is IMMEDIATE. That is not a');
            $this->line('    bug: a config key whose absence quietly disables a security control is the');
            $this->line('    failure mode this mechanism is written against. Ask for a window instead.');
        }

        if (! $ready) {
            $this->newLine();
            $this->error('  NOT READY — do not switch enforcement on.');
            $this->line('    reason: ' . (string) $reason);
            $this->line('    While this holds, enforce=true does NOT refuse: the access is admitted and');
            $this->line('    recorded as support_access_enforcement_not_ready, because a refusal no');
            $this->line('    merchant could lift is an unrecoverable outage of the support function.');
            $this->newLine();

            return 1;
        }

        $this->recommend();

        return 0;
    }

    /**
     * The two lines to add, with the grace window resolved to a real instant.
     *
     * AN INSTANT, NOT A DURATION, and that is the design rather than a formatting choice. A
     * duration would have to be re-evaluated on every request against some anchor — "7 days from
     * when?" — and the only honest anchors are a deploy time nothing records and a first-grant time
     * an operator controls. A fixed instant is readable, auditable, and **closes by itself with no
     * second deploy and no second decision**, which is the property that makes the flip a single
     * act rather than a schedule somebody has to remember.
     */
    private function recommend(): void
    {
        $days = max(1, (int) $this->option('grace-days'));
        $starts = Carbon::now()->addDays($days)->startOfHour();

        $this->newLine();
        $this->line('  READY. To switch enforcement on with a ' . $days . '-day grace window, set both:');
        $this->newLine();
        $this->line('    SUPPORT_ACCESS_ENFORCE=true');
        $this->line('    SUPPORT_ACCESS_ENFORCEMENT_STARTS_AT=' . $starts->toIso8601String());
        $this->newLine();
        $this->line('  Until that instant an access with no grant is ADMITTED and recorded as');
        $this->line('  support_access_enforcement_grace; from it, refused. Read the grace count with');
        $this->line('  `php artisan support:access-gap`: it is the number of accesses that would');
        $this->line('  have been refused, so a window whose last days are empty may close.');
        $this->newLine();
        /*
         * WHAT THE FLIP DOES *NOT* COVER, SAID BEFORE IT IS MADE RATHER THAN AFTER.
         *
         * `StoreController::changeStore()` consults no grant, and for the OPERATOR it is not
         * constrained by ownership either — the `created_by` limb is inside
         * `if ($user->type !== 'super admin')`, so it is skipped for them and any store resolves.
         * The first version of this block said it was *"constrained to stores the caller owns"*,
         * which is the merchant's case and not the reader's; an independent review caught it the
         * same day. An operator reading a READY report would otherwise reasonably believe the flip
         * closes every route into a merchant's data, and the line that says it does not belongs
         * HERE, where the decision is about to be taken.
         */
        $this->line('  WHAT THIS FLIP DOES NOT COVER');
        $this->line('    The impersonation door (StoreController::LoginWithAdmin) is the one the gate');
        $this->line('    guards. The store-switch door (POST change-store/{id}) consults no grant at');
        $this->line('    all, and for YOU it is not constrained either: the created_by predicate is');
        $this->line('    skipped for type "super admin" by design, so an operator can switch to any');
        $this->line('    store on the platform without impersonating anyone, and that writes');
        $this->line('    users.current_store — the tenant discriminator. It is recorded as');
        $this->line('    operator_store_switched. Whether it should also require a grant is open:');
        $this->line('    owner question 1c in');
        $this->line('    docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md.');
        $this->newLine();
        $this->line('  THE FLIP ITSELF IS THE OWNER\'S DECISION — question 1 of');
        $this->line('  docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md, answered');
        $this->line('  2026-11-30 with "measure first, then enforce". This command arms nothing.');
        $this->newLine();
    }

    private function checkLine(string $label, bool $ok, ?string $detail): void
    {
        $this->line('    ' . ($ok ? '[ ok ] ' : '[FAIL] ') . str_pad($label, 34)
            . ($ok ? '' : (string) $detail));
    }

    /**
     * Asked of `SupportAccessEnforcement`, NOT re-implemented — see `schemaFault()`'s docblock.
     *
     * This method DID carry its own `Schema::hasTable()` loop, without the `catch`, and on a host
     * whose database file is absent the command threw an uncaught `QueryException` out of the very
     * check whose job is to report that the mechanism is not ready. Measured in this container.
     */
    private function schemaApplied(): bool
    {
        return SupportAccessSchema::isApplied();
    }

    /**
     * Is the operator's request/approval surface routed?
     *
     * `SUPPORT-004` (b) and the owner-questions document's "what is not built" list both recorded
     * this screen as ABSENT until 2026-12-05, after it had shipped. Asked of the router rather than
     * written down, so the answer cannot go stale the same way — and a route REMOVED by a later
     * change makes this precondition fail loudly instead of leaving stale advice in place.
     *
     * THE PREFIX WAS GUESSED WRONG FIRST TIME, which is the argument for the test beside this
     * method rather than for a more careful guess. The merchant's screen is `support-access.index`
     * and the operator's is `platform.support_access.*` — different separators in the same feature
     * — so a plausible-looking `support-access.operator*` matched nothing and this precondition
     * would have reported FAIL against a surface that is routed and working. A precondition that
     * fails closed on its own typo is worse than none: it would have stopped a safe flip.
     * `SupportAccessArmCommandTest::test_the_preconditions_pass_on_a_ready_mechanism` is the guard.
     */
    private function operatorSurfaceRouted(): bool
    {
        foreach (\Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (str_starts_with($name, 'platform.support_access.')) {
                return true;
            }
        }

        return false;
    }

    private function routeExists(string $name): bool
    {
        return \Route::has($name);
    }

    /**
     * Grants that would admit an access right now.
     *
     * READ THROUGH THE GATE'S OWN PREDICATE rather than by re-implementing "live" in SQL. A second
     * definition of active would drift from `SupportAccessGate::grantIsActive()` and this command
     * would then report a readiness its own door disagrees with. The table is small (one row per
     * support conversation) and this is a once-before-a-decision command.
     */
    private function liveGrantCount(): int
    {
        if (! $this->schemaApplied()) {
            return 0;
        }

        return SupportAccessGrant::query()->get()
            ->filter(fn (SupportAccessGrant $g) => SupportAccessGate::grantIsActive($g, (string) $g->scope))
            ->count();
    }

    private function totalGrantCount(): int
    {
        return $this->schemaApplied() ? SupportAccessGrant::query()->count() : 0;
    }
}
