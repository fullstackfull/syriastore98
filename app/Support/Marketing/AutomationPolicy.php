<?php

namespace App\Support\Marketing;

use App\Models\Setting;
use Carbon\CarbonImmutable;

/**
 * MKT-007 — THE MERCHANT'S OWN AUTOMATION RULES, and the reason the release step can exist at all.
 * =================================================================================================
 *
 * `RecoveryCandidates` detects. `MarketingRecoveryCandidate` queues. `RecoveryRelease` says whether
 * a queued row may be followed up. And then nothing happened, for a reason written into
 * `RecoveryRelease`'s own docblock: *"no sender exists; this is a statement, not an instruction"*.
 *
 * THREE LIMBS OF THAT REFUSAL CHAIN WERE GLOBAL `config()` VALUES, which is why no merchant could
 * ever switch recovery on:
 *
 *   - `marketing_consent.recovery_activation_at` -- unset, so every candidate is pre-activation;
 *   - `marketing.send_gate.*` -- ships `off`, so the mode is never `enforce`;
 *   - `marketing.nudge_min_interval_seconds` -- unset, so there is no cadence.
 *
 * Each was left global and unset on the same honest grounds: the number is a marketing judgement
 * and engineering must not invent one. That reasoning is right about the NUMBER and wrong about the
 * OWNER of it. A single environment value cannot be a marketing judgement in a multi-tenant SaaS,
 * because there is no single marketer: a pharmacy and a fashion store legitimately differ on how
 * soon and how often a shopper may be chased, and an operator-set global makes every store obey
 * whichever one asked first. So the number is not invented here either -- it is asked of the
 * merchant whose shoppers it is, which is the only party who can answer it.
 *
 * -------------------------------------------------------------------------------------------------
 * POLICY DECISIONS, each recorded because each could defensibly have gone the other way
 * -------------------------------------------------------------------------------------------------
 *
 * 1. AUTOMATION IS OFF FOR EVERY EXISTING STORE AND CANNOT BE SWITCHED ON BY A MIGRATION, A SEEDER
 *    OR AN OPERATOR. {@see self::forStore()} reads nothing but this store's own `settings` rows,
 *    and with none set {@see self::releasesAnything()} is false. There is no global default that
 *    turns it on, deliberately: a feature that mails a merchant's customers must be reachable only
 *    through that merchant pressing a button.
 *
 * 2. THE ACTIVATION POINT IS THE MOMENT THE MERCHANT ENABLED IT, AND IT NEVER MOVES BACKWARDS.
 *    `D1` forbids retrospective bulk sending, and the global activation point existed to enforce
 *    that. A per-store stamp enforces it better: a store that enables automation today can only
 *    ever chase baskets detected after today, so the queue it already has is permanently excluded
 *    by the same rule, without an operator having to pick a date for somebody else's shop. The
 *    global value is kept as a FLOOR -- {@see self::activationFloorFor()} takes the LATER of the
 *    two -- so an operator can still hold the whole platform back, and can never widen one store.
 *
 * 3. QUIET HOURS ARE A WINDOW IN WHICH NOTHING IS SENT, not a window in which sending is delayed
 *    and then released in a burst at the end of it. A candidate held by quiet hours is simply not
 *    released on that pass; the next pass after the window closes finds it still queued. The
 *    alternative -- queueing the holds and flushing them -- produces a 7am spike of everything
 *    accumulated overnight, which is the behaviour quiet hours exist to prevent.
 *
 * 4. A DAILY CAP IS COUNTED PER STORE AND PER DAY ON SUCCESSFUL SENDS ONLY. A refusal costs a
 *    shopper nothing, so counting refusals against the cap would let a store with a lot of
 *    unconsented contacts exhaust its own budget without a single message arriving.
 *
 * 5. THE CADENCE IS PER STORE, AND THE GLOBAL VALUE IS A FLOOR HERE TOO. {@see self::cadenceSecondsFor()}
 *    takes the LONGER of the two, so an operator who sets a platform minimum of 7 days cannot be
 *    undercut by a store asking for 1 hour, and a store asking for 30 days gets 30 days.
 *
 * 6. NO WRITE PATH FOR THE ACTIVATION STAMP OTHER THAN "THE MERCHANT ENABLED SOMETHING". It is
 *    written by {@see self::saveFor()} on the transition from "nothing enabled" to "something
 *    enabled" and never cleared, so switching automation off and on again does NOT re-open the
 *    baskets abandoned while it was off. Clearing it would make `D1`'s guarantee depend on a
 *    merchant not toggling a switch.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `settings` ROWS AND NOT A MODEL
 * -------------------------------------------------------------------------------------------------
 *
 * The same reason `RecoveryCandidates` uses them for the ages, plus one more: CLAUDE.md's model
 * census asserts the contents of `app/Models/` against a paragraph in CLAUDE.md itself, so a new
 * model here would collide with every workstream. `Setting::putForStore()` is the existing write
 * path and carries the ownership behaviour `App\Services\SettingOwnership` depends on.
 *
 * @see \App\Services\Marketing\RecoveryNudgeReleaser  what reads this and sends
 * @see \App\Support\Marketing\RecoveryRelease         the refusal chain this parameterises
 */
final class AutomationPolicy
{
    /** The `settings.name` of every value this policy owns. One place, so a reader finds them all. */
    public const SETTING_ENABLED_PREFIX = 'recovery_release_enabled_';

    public const SETTING_ACTIVATED_AT = 'recovery_release_activated_at';

    public const SETTING_MIN_INTERVAL_HOURS = 'recovery_release_min_interval_hours';

    public const SETTING_QUIET_FROM = 'recovery_release_quiet_from';

    public const SETTING_QUIET_UNTIL = 'recovery_release_quiet_until';

    public const SETTING_DAILY_CAP = 'recovery_release_daily_cap';

    /**
     * THE DEFAULTS, WHICH APPLY ONLY ONCE A MERCHANT HAS ENABLED SOMETHING.
     *
     * These are not "a number engineering invented and switched on". Nothing reads them for a store
     * that has enabled nothing -- {@see self::releasesAnything()} is false there and no send is even
     * considered. They are the starting position of a form the merchant is looking at, and every
     * one of them is more conservative than sending without a rule: a cadence of three days, no
     * quiet window, and twenty messages a day. A merchant who enables automation and changes
     * nothing gets a defensible programme rather than an unbounded one.
     */
    public const DEFAULT_MIN_INTERVAL_HOURS = 72;

    public const DEFAULT_DAILY_CAP = 20;

    /** A year in hours, as `RecoveryQueueController` already uses for the ages. Above this is a typo. */
    public const MAX_MIN_INTERVAL_HOURS = 8760;

    public const MAX_DAILY_CAP = 1000;

    /**
     * @param  array<string, bool>  $enabled  kind => on, over `RecoveryCandidates::KINDS`
     */
    private function __construct(
        public readonly int $storeId,
        public readonly array $enabled,
        public readonly ?CarbonImmutable $activatedAt,
        public readonly int $minIntervalHours,
        public readonly ?int $quietFromHour,
        public readonly ?int $quietUntilHour,
        public readonly int $dailyCap,
    ) {}

    /** A policy that releases nothing. The state of every store that has not opted in. */
    public static function off(int $storeId): self
    {
        return new self(
            $storeId,
            array_fill_keys(array_keys(RecoveryCandidates::KINDS), false),
            null,
            self::DEFAULT_MIN_INTERVAL_HOURS,
            null,
            null,
            self::DEFAULT_DAILY_CAP,
        );
    }

    /**
     * This store's policy, read from its own `settings` rows.
     *
     * THE STORE IS A PARAMETER AND IS NEVER READ FROM THE REQUEST OR FROM `getCurrentStore()`.
     * `Setting` is store-scoped by an explicit predicate here because the sweep that calls this runs
     * from the console, where `null_tenant => 'open'` means a global scope would add no predicate at
     * all -- the trap CLAUDE.md names, and the reason every statement in this file states its store.
     */
    public static function forStore(int $storeId): self
    {
        if ($storeId <= 0) {
            return self::off($storeId);
        }

        $rows = Setting::where('store_id', $storeId)
            ->whereIn('name', self::settingNames())
            ->pluck('value', 'name')
            ->all();

        $enabled = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $enabled[$kind] = self::readFlag($rows[self::SETTING_ENABLED_PREFIX . $kind] ?? null);
        }

        return new self(
            $storeId,
            $enabled,
            self::readStamp($rows[self::SETTING_ACTIVATED_AT] ?? null),
            self::readBoundedInt(
                $rows[self::SETTING_MIN_INTERVAL_HOURS] ?? null,
                1,
                self::MAX_MIN_INTERVAL_HOURS,
                self::DEFAULT_MIN_INTERVAL_HOURS
            ),
            self::readHour($rows[self::SETTING_QUIET_FROM] ?? null),
            self::readHour($rows[self::SETTING_QUIET_UNTIL] ?? null),
            self::readBoundedInt(
                $rows[self::SETTING_DAILY_CAP] ?? null,
                1,
                self::MAX_DAILY_CAP,
                self::DEFAULT_DAILY_CAP
            ),
        );
    }

    /** Every `settings.name` this policy owns, including one per detection kind. */
    public static function settingNames(): array
    {
        $names = [
            self::SETTING_ACTIVATED_AT,
            self::SETTING_MIN_INTERVAL_HOURS,
            self::SETTING_QUIET_FROM,
            self::SETTING_QUIET_UNTIL,
            self::SETTING_DAILY_CAP,
        ];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $names[] = self::SETTING_ENABLED_PREFIX . $kind;
        }

        return $names;
    }

    public function isEnabledFor(string $kind): bool
    {
        return ($this->enabled[$kind] ?? false) === true;
    }

    /** True when at least one kind is on. The single question the sweep asks before doing any work. */
    public function releasesAnything(): bool
    {
        foreach ($this->enabled as $on) {
            if ($on === true) {
                return true;
            }
        }

        return false;
    }

    public function cadenceSeconds(): int
    {
        return $this->minIntervalHours * 3600;
    }

    /**
     * THE EFFECTIVE CADENCE: THE LONGER OF THIS STORE'S RULE AND ANY PLATFORM FLOOR.
     *
     * Longer, never shorter, so an operator minimum cannot be undercut by a store and a store
     * asking for more restraint than the platform gets it. See policy decision 5.
     */
    public function effectiveCadenceSeconds(?int $platformFloorSeconds): int
    {
        $mine = $this->cadenceSeconds();

        if ($platformFloorSeconds === null || $platformFloorSeconds <= 0) {
            return $mine;
        }

        return max($mine, $platformFloorSeconds);
    }

    /**
     * THE ACTIVATION POINT FOR THIS STORE, or null when nothing may be released.
     *
     * Null for a store that has enabled nothing, and null is the refusing answer -- so this is
     * strictly no wider than the shipped global behaviour for any store that has not opted in.
     * When a platform floor is also set the LATER of the two wins, which can only narrow.
     */
    public function activationFloorFor(?CarbonImmutable $platformFloor): ?CarbonImmutable
    {
        if (! $this->releasesAnything() || $this->activatedAt === null) {
            return null;
        }

        if ($platformFloor === null) {
            return $this->activatedAt;
        }

        return $platformFloor->greaterThan($this->activatedAt) ? $platformFloor : $this->activatedAt;
    }

    /** True when no quiet window is set, or when `$at` falls outside it. */
    public function sendableAt(CarbonImmutable $at): bool
    {
        if ($this->quietFromHour === null || $this->quietUntilHour === null) {
            return true;
        }

        if ($this->quietFromHour === $this->quietUntilHour) {
            /*
             * EQUAL BOUNDS ARE AN EMPTY WINDOW, NOT A WHOLE-DAY ONE. "Quiet from 22 until 22" is
             * far more likely to be a half-finished form than an instruction to never send again,
             * and reading it the other way would silently disable a merchant's programme with no
             * message anywhere saying why. The form refuses the pair as well; this is the second
             * reading, for a row written before the form existed or by hand.
             */
            return true;
        }

        $hour = (int) $at->format('G');

        if ($this->quietFromHour < $this->quietUntilHour) {
            return $hour < $this->quietFromHour || $hour >= $this->quietUntilHour;
        }

        /*
         * THE WINDOW WRAPS MIDNIGHT, which is the normal case for quiet hours (22 until 8) and the
         * one a naive `between` gets wrong -- it would make 22-until-8 mean "quiet for the two
         * hours in the middle of the day that are not in it", i.e. almost always sendable.
         */
        return $hour < $this->quietFromHour && $hour >= $this->quietUntilHour;
    }

    /**
     * Write a merchant's choices, stamping the activation point on the first enable.
     *
     * @param  array<string, bool>  $enabled  kind => on
     */
    public static function saveFor(
        int $storeId,
        int $actorId,
        array $enabled,
        int $minIntervalHours,
        ?int $quietFromHour,
        ?int $quietUntilHour,
        int $dailyCap,
        ?CarbonImmutable $now = null
    ): self {
        $before = self::forStore($storeId);

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            Setting::putForStore(
                self::SETTING_ENABLED_PREFIX . $kind,
                ($enabled[$kind] ?? false) ? '1' : '',
                $storeId,
                $actorId
            );
        }

        Setting::putForStore(self::SETTING_MIN_INTERVAL_HOURS, (string) $minIntervalHours, $storeId, $actorId);
        Setting::putForStore(self::SETTING_DAILY_CAP, (string) $dailyCap, $storeId, $actorId);
        Setting::putForStore(
            self::SETTING_QUIET_FROM,
            $quietFromHour === null ? '' : (string) $quietFromHour,
            $storeId,
            $actorId
        );
        Setting::putForStore(
            self::SETTING_QUIET_UNTIL,
            $quietUntilHour === null ? '' : (string) $quietUntilHour,
            $storeId,
            $actorId
        );

        /*
         * THE STAMP IS WRITTEN ONCE AND NEVER REWRITTEN. See policy decision 6: re-stamping on a
         * later enable would re-open every basket abandoned while automation was off, which is the
         * retrospective send `D1` forbids arriving through a toggle rather than through a decision.
         */
        $nowEnabled = false;

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            if (($enabled[$kind] ?? false) === true) {
                $nowEnabled = true;
            }
        }

        if ($nowEnabled && $before->activatedAt === null) {
            Setting::putForStore(
                self::SETTING_ACTIVATED_AT,
                ($now ?? CarbonImmutable::now())->toDateTimeString(),
                $storeId,
                $actorId
            );
        }

        return self::forStore($storeId);
    }

    /**
     * The stores that have enabled at least one kind.
     *
     * NO STORE PREDICATE, AND THAT IS THE POINT: this is the sweep's entry point, a console caller
     * resolves no tenant, and every row it returns carries its own `store_id`, which is the value
     * the releaser is then given. The same shape and the same reasoning as `Campaigns::due()`.
     *
     * @return array<int, int>
     */
    public static function enabledStoreIds(): array
    {
        $names = [];

        foreach (array_keys(RecoveryCandidates::KINDS) as $kind) {
            $names[] = self::SETTING_ENABLED_PREFIX . $kind;
        }

        return Setting::whereIn('name', $names)
            ->where('value', '!=', '')
            ->whereNotNull('store_id')
            ->pluck('store_id')
            ->map(static fn ($id) => (int) $id)
            ->filter(static fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private static function readFlag($value): bool
    {
        if ($value === null) {
            return false;
        }

        return trim((string) $value) !== '' && trim((string) $value) !== '0';
    }

    /**
     * THE STAMP, OR NULL. Unparseable is null and null refuses everything, for the reason
     * `RecoveryRelease::activationPoint()` records at length: `CarbonImmutable::parse()` answers
     * year minus one for a MySQL zero-date rather than throwing, which would make every queued row
     * post-activation. So this reads back ONE format -- the one `saveFor()` writes -- and refuses
     * anything that does not round-trip as itself.
     */
    private static function readStamp($value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim($value));

        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== trim($value)) {
            return null;
        }

        return CarbonImmutable::instance($parsed);
    }

    /** An hour of the day 0-23, or null. Out of range is null, which means "no window". */
    private static function readHour($value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $hour = filter_var(trim((string) $value), FILTER_VALIDATE_INT);

        if ($hour === false || $hour < 0 || $hour > 23) {
            return null;
        }

        return $hour;
    }

    private static function readBoundedInt($value, int $min, int $max, int $fallback): int
    {
        if ($value === null || trim((string) $value) === '') {
            return $fallback;
        }

        $parsed = filter_var(trim((string) $value), FILTER_VALIDATE_INT);

        if ($parsed === false || $parsed < $min || $parsed > $max) {
            return $fallback;
        }

        return $parsed;
    }
}
