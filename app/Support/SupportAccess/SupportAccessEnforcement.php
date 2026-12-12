<?php

namespace App\Support\SupportAccess;

use Illuminate\Support\Carbon;

/**
 * WHAT MAKES `support_access.enforce => true` SAFE TO SWITCH ON.
 * =================================================================================================
 *
 * `SUPPORT-004` (b). The requirement row records enforcement as OFF by default, with a reason that
 * is true: *"`true` with an empty grant table would refuse EVERY support login on first deploy"*.
 *
 * LEFT THERE, THAT REASON MAKES THE SAFE DEFAULT THE PERMANENTLY-OFF ONE. The day enforcement is
 * switched on is always a day the grant table is empty and no merchant has yet been asked to
 * consent, so the objection is never spent and the mechanism — built, measured, audited — can never
 * begin. This class exists to remove the objection rather than to restate it, so that the owner's
 * decision is about POLICY and not about whether the platform will survive the flip.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FOUR STATES, IN THE ORDER THEY ARE TESTED
 * -------------------------------------------------------------------------------------------------
 *
 *   NOT_READY   The mechanism CANNOT be honoured — the schema is absent, or the configured start
 *               instant cannot be read. Admit, and record it loudly. Checked FIRST, ahead of
 *               `enforce`, for a reason that is about honesty rather than about access: see
 *               "WHY NOT_READY OUTRANKS `enforce => false`" below.
 *   MEASURING   `enforce => false`, the shipped default. Admit, and write
 *               `support_access_ungranted`. Byte-for-byte the behaviour `SUPPORT-004` (d) already
 *               describes; nothing in this slice changes it.
 *   GRACE       `enforce => true`, ready, and `enforcement_starts_at` is still in the future.
 *               Admit, and record the grace. THIS IS THE FIRST-DEPLOY WINDOW — the whole answer to
 *               the objection above. The owner flips the flag, merchants get a stated period in
 *               which to consent and operators to request, support keeps working throughout, and
 *               the window closes by itself.
 *   ENFORCING   `enforce => true`, ready, grace elapsed or never configured. Refuse.
 *
 * -------------------------------------------------------------------------------------------------
 *  AN EMPTY GRANT TABLE IS `ENFORCING`. READINESS IS SCHEMA PRESENCE, NEVER CONTENT.
 * -------------------------------------------------------------------------------------------------
 *
 * THIS IS THE LOAD-BEARING DECISION IN THIS FILE, and the kinder-looking alternative is a complete
 * bypass of `SUPPORT-004`. If "no grants exist" counted as not-ready:
 *
 *   • the table is empty until the first grant, so enforcement would never begin — the
 *     permanently-off default again, wearing a mechanism's clothes; and
 *   • an operator could revoke the last grant to turn enforcement OFF from inside the product,
 *     which hands the governed party the switch.
 *
 * `config/support_access.php` already refuses a zero approver requirement rather than letting an
 * unset value become unlimited access. This is that rule one level up, and
 * `SupportAccessEnforcementReadinessTest::test_an_empty_grant_table_is_ready_so_enforcement_still_refuses`
 * is the standing guard on it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `NOT_READY` OUTRANKS `enforce => false`, WHICH LOOKS REDUNDANT AND IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * In `false` mode the access is admitted either way, so the state could not matter less for ACCESS.
 * It matters for the FIGURE. `SUPPORT-004` (d) makes the gap countable, and (e)'s next action is to
 * run `support:access-gap` against production and put that number to the owner. With the schema
 * absent — which (c) says is production's state today — every access is ungranted BY CONSTRUCTION,
 * because no consent can be expressed at all. Counting those as `support_access_ungranted` would
 * report a 100% consent gap as evidence about how support behaves, when it is only evidence that
 * the migration has not run. The owner would then be deciding policy from a number measuring
 * nothing. So an unready mechanism writes its own action name and the gap report excludes and
 * reports it separately.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY AN UNREADABLE MECHANISM ADMITS RATHER THAN REFUSES, STATED AS THE JUDGEMENT IT IS
 * -------------------------------------------------------------------------------------------------
 *
 * Refusing would be the reflex of a security control, and here it is wrong. With no schema there is
 * nowhere for a consent to live, so a refusal is not "access denied until consented" — it is
 * "support can never reach any merchant again, and no action by any merchant or operator can
 * change that". That is an unrecoverable outage of the support function, triggered by a host whose
 * migrations are behind, diagnosable only by someone who reads this file.
 *
 * It does NOT widen access. `MEASURING` is the shipped default and admits the same access today;
 * `NOT_READY` is that same behaviour reached deliberately, with its own audit row, instead of the
 * **HTTP 500** the door really answered before this slice (`SupportAccessGate::activeGrant()`
 * queried a missing table from above the `isEnforced()` test — measured, not inferred). The
 * principals who reach the door have already passed `UserPolicy::impersonate`, so the window is an
 * operator skipping a consent they would otherwise need, loudly recorded, on a host they do not
 * control the schema of. `php artisan support:access-arm` refuses to recommend the flip while this
 * state holds, which is where the condition is meant to be caught.
 *
 * -------------------------------------------------------------------------------------------------
 *  NOTHING HERE IS CACHED, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * `isReady()` costs one `Schema::hasTable()` per table per call and the obvious improvement is a
 * static memo.
 * It is not taken. CLAUDE.md records process-global memoisation as a measured source of
 * cross-test pollution, and the models behind this feature are deliberately NOT `Cachable` because
 * *a cached answer to an authorization question is a stale answer to an authorization question*.
 * The same argument applies to the question "is enforcement live", which must change the instant a
 * migration runs. The door it guards is a support login — a handful a day, not a hot path — so the
 * trade is a query nobody will measure against a staleness class this feature has already been
 * burned by. Callers that branch more than once ask `mode()` ONCE and pass the result.
 */
final class SupportAccessEnforcement
{
    /** The mechanism cannot be honoured: no schema, or no readable start instant. */
    public const NOT_READY = 'not_ready';

    /** `enforce => false` — the shipped default. Admit and count the gap. */
    public const MEASURING = 'measuring';

    /** Enforcement is on, and its start instant has not arrived. Admit and record. */
    public const GRACE = 'grace';

    /** Enforcement is on and live. Refuse an access with no grant. */
    public const ENFORCING = 'enforcing';

    /**
     * The one question every door asks. See the class docblock for the ordering.
     *
     * Call this ONCE per request and pass the value; it is not memoised.
     */
    public static function mode(): string
    {
        if (! self::isReady()) {
            return self::NOT_READY;
        }

        if (! SupportAccessGate::isEnforced()) {
            return self::MEASURING;
        }

        return self::graceEndsAt() !== null ? self::GRACE : self::ENFORCING;
    }

    /**
     * Does this mode REFUSE an access that holds no live grant?
     *
     * Exactly one of the four does. Written as an allowlist of the refusing state rather than as a
     * list of the admitting ones, so a fifth state added later admits — and is caught by the tests
     * that assert the refusal — instead of silently refusing every support login.
     */
    public static function refuses(?string $mode = null): bool
    {
        return ($mode ?? self::mode()) === self::ENFORCING;
    }

    /**
     * THE SHIPPED DEFAULT FOR `support_access.enforce` WHEN `SUPPORT_ACCESS_ENFORCE` IS UNSET.
     * =============================================================================================
     *
     * OWNER DELEGATED DECISION, 2026-12-12 (ops/admin lane, `J30`/`SUPPORT-004`). The owner's
     * 2026-11-30 answer to question 1 was "measure first, then enforce": `enforce` stays off IN
     * PRODUCTION until the consent gap has been measured and the merchant-facing consent screen is
     * live. That decision is about PRODUCTION — its stated reason is that `true` with an empty grant
     * table refuses every support login on the FIRST DEPLOY and leaves support staff unable to help
     * a merchant who is on the phone — and it is unchanged here: a production host (and any host that
     * does not set `SUPPORT_ACCESS_ENFORCE`) still resolves `false`.
     *
     * The 2026-12-12 delegated instruction adds the other half: a built, measured, audited mechanism
     * must not be DORMANT in development. So enforcement is ON BY DEFAULT in the `local` environment
     * — a developer or a dev/test deployment, where the two support-access tables' migrations run —
     * so the real enforced behaviour is exercised end to end, and OFF everywhere else.
     *
     *   local       → true   (dev/test deployment: the mechanism is live and exercised)
     *   production  → false  (inert, honouring "measure first, then enforce")
     *   testing     → false  (the automated suite; see below)
     *   anything    → false  (fail OPEN to the safe, non-breaking posture by default)
     *
     * WHY THE AUTOMATED `testing` SUITE STAYS `false`, AND IT IS NOT AN OVERSIGHT. Two things pin it,
     * and both are correct to preserve: the owner's measure-first decision is asserted in the
     * `testing` env by `SupportAccessConsentScreenTest::test_enforcement_is_still_off_and_nothing_here_reads_it`
     * and `SupportAccessOwnerQuestionsTest::test_enforcement_ships_off_so_turning_it_on_is_a_deliberate_act`;
     * and the whole impersonation suite (`ImpersonationIsAuditedTest`, `ImpersonationTest`,
     * `AuditTrailAttributesAnImpersonatedWriteTest`, `OperatorStoreSwitchIsAuditedTest`,
     * `StoreThreeSixtyFactsTest`, …) relies on the shipped-off default to admit an ungranted support
     * login as it does today. A global `testing` default of `true` would break all of them. The
     * ENFORCING path is not left untested by this choice: `SupportAccessEnforcementTest` sets
     * `support_access.enforce` to `true` and `false` explicitly in every case and asserts opposite
     * outcomes, so the enforced door is driven directly.
     *
     * THIS MIRRORS AN ESTABLISHED, SHIPPED IDIOM. `config/kyc.php`'s `encryption.required` is
     * `env('KYC_DOCUMENT_ENCRYPTION_REQUIRED', env('APP_ENV') === 'production')` — a security control
     * whose default is environment-aware and overridable by one env var. This is the same shape with
     * the mirror polarity, because the safe-by-default posture is the opposite one here: KYC fails
     * CLOSED in production (refuse an unencrypted upload), support access fails OPEN in production
     * (admit and measure, do not lock support out on day one).
     *
     * PURE AND SIDE-EFFECT-FREE, so the config file may call it during `LoadConfiguration`: it reads
     * `APP_ENV` through `env()` only (never `config()`), which is loaded before configuration, and
     * takes an explicit `$environment` so the polarity is unit-testable without re-`require`ing the
     * config file. `config:cache` evaluates it once and freezes the resulting boolean for the
     * environment it was cached in, exactly as it does for the KYC idiom above.
     */
    public static function enforcedByDefaultIn(?string $environment = null): bool
    {
        $environment = $environment ?? (string) env('APP_ENV', '');

        return strtolower(trim($environment)) === 'local';
    }

    /**
     * Is the mechanism able to authorise anything at all?
     *
     * SCHEMA PRESENCE AND A READABLE WINDOW. **Never table contents** — see the class docblock;
     * emptiness as unreadiness is a permanent bypass.
     *
     * A throw is treated as "not ready" rather than allowed to escape. `Schema::hasTable()` can
     * raise on a connection that has gone away, and the alternative is the 500 this slice exists to
     * remove. It cannot widen access past `MEASURING`, which is what the platform runs today.
     */
    public static function isReady(): bool
    {
        return ! self::configuredStartIsUnreadable() && self::schemaFault() === null;
    }

    /**
     * Is the migration applied? — delegated to `SupportAccessSchema`, which holds the reasoning.
     *
     * IT LIVES THERE AND NOT HERE BECAUSE IT IS NOT AN ENFORCEMENT QUESTION. The answer is the same
     * in all four modes, and the merchant consent screen — which `J30` forbids from reading
     * enforcement at all, asserted by a census over its comment-stripped source — must be able to
     * ask it. A method of this class could not be called from there without tripping that census on
     * the class name, and re-pointing the census would have weakened a real guard to admit a probe.
     *
     * The delegation keeps ONE `Schema::hasTable()` loop in the feature, which matters: in this
     * slice the second copy was already wrong, because `SupportAccessArm` carried its own and
     * omitted the `catch`, so it threw from the check whose job was to report the fault.
     */
    public static function schemaIsApplied(): bool
    {
        return SupportAccessSchema::isApplied();
    }

    /**
     * The schema fault, named, or null when the migration is applied.
     *
     * A THROW IS A FAULT, NOT AN ESCAPE. `Schema::hasTable()` raises on an absent or unreachable
     * database, and letting that propagate would restore the **HTTP 500** at the support login door
     * that this slice exists to remove. It cannot widen access past `MEASURING`, which is the mode
     * the platform runs today.
     */
    public static function schemaFault(): ?string
    {
        return SupportAccessSchema::fault();
    }

    /**
     * Why the mechanism is not ready, for the audit row's details and for `support:access-arm`.
     *
     * THE THREE CAUSES ARE KEPT APART ON THE RECORD. "Run the migration", "fix the typo" and
     * "write the date `+14 days` falls on" are different remedies, and a row saying only "not
     * ready" sends whoever reads the trail to try all three — one of which has already been done.
     * The relative case is asked FIRST because such a value is also unreadable by the limb below,
     * and "unreadable" would send them looking for a typo there is none of.
     */
    public static function notReadyReason(): ?string
    {
        if (self::configuredStartIsRelative()) {
            return 'relative_enforcement_starts_at';
        }

        return self::configuredStartIsUnreadable()
            ? 'unreadable_enforcement_starts_at'
            : self::schemaFault();
    }

    /**
     * The instant enforcement begins, if a window is configured AND still open; else null.
     *
     * NULL MEANS "NO OPEN WINDOW" AND THEREFORE ENFORCE NOW — never "enforcement is off". A config
     * key whose ABSENCE quietly disables a security control is the failure mode
     * `config/support_access.php` is written against, and the one it already refuses for
     * `required_approvals` (a zero requirement refuses rather than self-approving). So an unset
     * `enforcement_starts_at` with `enforce => true` is immediate enforcement, and the way to get a
     * window is to ask for one.
     *
     * AN UNREADABLE VALUE IS A DIFFERENT CASE and does not come here: it makes the mechanism
     * `NOT_READY`, because enforcement whose start cannot be determined cannot be honoured. A typo
     * in a timestamp therefore keeps support working and says so in the trail, rather than either
     * locking every agent out or silently standing enforcement down. `support:access-arm` resolves
     * and prints this value, which is where a typo is meant to be caught before the flip.
     */
    public static function graceEndsAt(): ?Carbon
    {
        $configured = self::parseConfiguredStart();

        if ($configured === null) {
            return null;
        }

        return $configured->isFuture() ? $configured : null;
    }

    /**
     * The configured start instant, parsed, whether or not it has passed. Null if unset.
     *
     * A RELATIVE EXPRESSION IS NOT AN INSTANT, AND ACCEPTING ONE MADE ENFORCEMENT NEVER START.
     * `Carbon::parse()` takes `+14 days`, `tomorrow` and `next monday` happily, and resolves each
     * against the moment of the call -- so the "start" moved forward on every request and
     * `graceEndsAt()` was perpetually in the future: mode GRACE for ever, `support:access-arm`
     * printing a plausible ISO instant, and the gap report counting each admitted access as a
     * legitimate grace admission. Measured 2026-12-05 for all three spellings, and `now` is the
     * same class of value. Found by an independent review of this slice.
     *
     * So a relative value is treated as UNREADABLE -- the mechanism cannot be honoured, which is
     * the state that admits loudly and names its remedy in the trail, exactly as a mistyped
     * timestamp already did. It is NOT treated as "no window", because that would mean immediate
     * enforcement from a value the operator wrote intending a delay.
     *
     * -----------------------------------------------------------------------------------------
     *  AND IT IS NOT ADMISSION-NEUTRAL FOR EVERY VALUE IT RECLASSIFIES. ONE CLASS LOSES A REFUSAL.
     * -----------------------------------------------------------------------------------------
     *
     * For the three spellings above the posture does not move: `+14 days` resolved perpetually into
     * the future, so the mode was GRACE and the access was ADMITTED, and NOT_READY admits it too --
     * the change makes the trail honest, not stricter. An independent review of this slice refused
     * the first version of this docblock for arguing that of every value, which is false for the
     * AMBIGUOUS-ABSOLUTE class that `isRelativeExpression()` also catches, deliberately, because
     * the discriminator cannot tell the two apart and should not try:
     *
     *   `'09:00:00'`  -- BEFORE: `Carbon::parse()` filled today's date in, which on any run after
     *                   09:00 is a PAST instant, so `graceEndsAt()` answered null, the mode was
     *                   ENFORCING, and an ungranted access was REFUSED.
     *                   AFTER: the two bases disagree, so it reads relative, which is NOT_READY,
     *                   and the same access is ADMITTED and recorded.
     *
     * That is a refusal turned into an admission, and the reason it is still the right trade is
     * that the refusal was an ACCIDENT of the clock: the same config refused after 09:00 and
     * admitted before it, on the same day, with nothing in the trail saying which had happened.
     * NOT_READY is the state that says so. It is also latent -- `enforce` ships false, so no
     * deployment refuses anything today -- and loud, because `support:access-arm` reports NOT
     * READY and names the value. The alternative, refusing on an unreadable window, is owner
     * question 1d in `docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` and is
     * not decided here.
     */
    public static function parseConfiguredStart(): ?Carbon
    {
        $raw = config('support_access.enforcement_starts_at');

        if ($raw instanceof Carbon) {
            return $raw;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $value = trim($raw);

        if (self::isRelativeExpression($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Is the configured value a relative expression rather than an instant?
     *
     * TWO BASES TWELVE YEARS APART, which is the whole trick and it has no side effects: an
     * ABSOLUTE instant resolves to the same timestamp from both, a RELATIVE one moves with its
     * base. A value `strtotime()` cannot read at all answers `false` from both, which compares
     * EQUAL and so reads as "not relative" -- correct, because it is already caught as unreadable
     * by {@see configuredStartIsUnreadable()}; this method's job is only to separate the readable
     * ones.
     *
     * It also catches the ambiguous spellings nobody thinks of -- a bare `09:00:00`, a `12-20`
     * with no year -- for the same reason and without a list of them, which is this repository's
     * rule about censuses applied to a parser: enumerate the safe shape, not the dangerous ones.
     */
    private static function isRelativeExpression(string $value): bool
    {
        $fromEarly = strtotime($value, 1000000000);
        $fromLate = strtotime($value, 2000000000);

        return $fromEarly !== false && $fromLate !== false && $fromEarly !== $fromLate;
    }

    /**
     * Is a value present that reads as a time but means a different instant on every request?
     *
     * Kept apart from "garbage" because the remedies differ: `+14 days` is a value somebody wrote
     * deliberately, meaning a delay, and the fix is to write the date it falls on. A row or an arm
     * line saying only "unreadable" sends them to look for a typo there is none of.
     */
    public static function configuredStartIsRelative(): bool
    {
        $raw = config('support_access.enforcement_starts_at');

        return is_string($raw) && trim($raw) !== '' && self::isRelativeExpression(trim($raw));
    }

    /**
     * Is a value present that is NOT a readable instant?
     *
     * The distinction `parseConfiguredStart()` cannot carry on its own: it answers null both for
     * "nothing configured" (enforce now) and for "garbage" (cannot be honoured), and those are
     * opposite outcomes.
     */
    public static function configuredStartIsUnreadable(): bool
    {
        $raw = config('support_access.enforcement_starts_at');

        if ($raw === null || $raw instanceof Carbon) {
            return false;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return false;
        }

        return self::parseConfiguredStart() === null;
    }

    /**
     * The audit action for admitting an access that holds no live grant, in this mode.
     *
     * NULL FOR `ENFORCING` ALONE, which does not admit — the refusal is recorded by
     * `SupportAccessAudit::REFUSED` at the door instead, and returning an "admitted" action name
     * for a refusing mode is how a trail comes to claim an access that never happened.
     *
     * AND ANYTHING UNRECOGNISED IS RECORDED, NOT NULL. This was `default => null` and that was a
     * real hole, found by applying the `tenant-authz-reviewer` checklist to this slice: `refuses()`
     * is an allowlist of the one refusing state, so a fifth state added later ADMITS — and with a
     * null action it would have admitted **silently**, leaving `enforce` reading as ON while
     * nothing was governed and nothing in the trail said so. The two methods have to agree:
     * whatever admits is recorded. `NOT_READY` is the honest name for a mode this code cannot
     * characterise, and it is the one the gap report already excludes from the consent figure.
     */
    public static function ungrantedAction(string $mode): ?string
    {
        return match ($mode) {
            self::ENFORCING => null,
            self::MEASURING => SupportAccessAudit::UNGRANTED,
            self::GRACE => SupportAccessAudit::GRACE,
            default => SupportAccessAudit::NOT_READY,
        };
    }
}
