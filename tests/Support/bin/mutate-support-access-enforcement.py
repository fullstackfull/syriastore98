#!/usr/bin/env python3
"""
MUTATIONS FOR `SUPPORT-004` (b) — WHAT MAKES ENFORCEMENT SAFE TO SWITCH ON.

Each entry reverts ONE predicate of the four-state enforcement decision and names the test that
must notice. They are applied one at a time, so each site is shown to bite on its own: two
predicates removed together would let one test's failure stand in for both.

THE MOST IMPORTANT ENTRY IS `readiness = content`. It is the mutation a well-meaning author would
actually write -- "if there are no grants yet, do not enforce" reads as the kind choice -- and it is
a permanent bypass of the whole requirement: the table is empty until the first grant, so
enforcement would never begin, and an operator could revoke the last grant to switch enforcement
off from inside the product. If that one ever survives, the mechanism is decorative.

Run from the repository root:
    python3 tests/Support/bin/mutate-support-access-enforcement.py
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

ENFORCEMENT = "app/Support/SupportAccess/SupportAccessEnforcement.php"
SCHEMA = "app/Support/SupportAccess/SupportAccessSchema.php"
GATE = "app/Support/SupportAccess/SupportAccessGate.php"
DOOR = "app/Http/Controllers/StoreController.php"
CONSENT = "app/Support/SupportAccess/SupportAccessConsent.php"
QUEUE = "app/Support/SupportAccess/SupportAccessQueue.php"
GRANTS = "app/Support/SupportAccess/SupportAccessGrants.php"
READY_LINE = (
    "        return ! self::configuredStartIsUnreadable() && self::schemaFault() === null;"
)
READINESS_TEST = "tests/Feature/Support/SupportAccessEnforcementReadinessTest.php"
MODE_TEST = "tests/Unit/Support/SupportAccessEnforcementModeTest.php"
SCREENS_TEST = (
    "tests/Feature/Support/SupportAccessScreensSurviveAnUnappliedMigrationTest.php"
)
ARM = "app/Console/Commands/SupportAccessArm.php"
ARM_TEST = "tests/Feature/Support/SupportAccessArmCommandTest.php"

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    #  THE BYPASS. If this survives, SUPPORT-004 is decorative.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="readiness = CONTENT: an empty grant table reads as not-ready (the permanent bypass)",
        path=ENFORCEMENT,
        old=READY_LINE,
        new="        return ! self::configuredStartIsUnreadable() && self::schemaFault() === null\n"
            "            && \\App\\Models\\SupportAccessGrant::query()->count() > 0;",
        test_file=READINESS_TEST,
        filter="test_an_empty_grant_table_is_ready_so_enforcement_still_refuses",
    ),

    Mutation(
        # THE SAME BYPASS AT THE OTHER LAYER. Once the probe moved to `SupportAccessSchema`, this
        # became the likelier place for a future author to add "...and there are grants", so both
        # layers are mutated: the roster must not depend on which one somebody edits.
        name="readiness = CONTENT at the schema probe: an empty table reads as a fault",
        path=SCHEMA,
        old="""        try {
            foreach (self::TABLES as $table) {""",
        new="""        try {
            if (\\App\\Models\\SupportAccessGrant::query()->count() === 0) {
                return 'missing_table:empty';
            }

            foreach (self::TABLES as $table) {""",
        test_file=READINESS_TEST,
        filter="test_an_empty_grant_table_is_ready_so_enforcement_still_refuses",
    ),

    # ---------------------------------------------------------------------------------------------
    #  THE FOUR-STATE DECISION
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="mode(): drop the NOT_READY branch, so an undeployable mechanism enforces",
        path=ENFORCEMENT,
        old="""        if (! self::isReady()) {
            return self::NOT_READY;
        }

        if (! SupportAccessGate::isEnforced()) {""",
        new="""        if (! SupportAccessGate::isEnforced()) {""",
        test_file=READINESS_TEST,
        filter="test_enforcement_does_not_refuse_when_the_mechanism_cannot_be_honoured",
    ),
    Mutation(
        name="mode(): invert the grace test, so a window enforces and no window graces",
        path=ENFORCEMENT,
        old="        return self::graceEndsAt() !== null ? self::GRACE : self::ENFORCING;",
        new="        return self::graceEndsAt() === null ? self::GRACE : self::ENFORCING;",
        test_file=MODE_TEST,
        filter="test_a_future_window_admits_and_a_past_one_refuses",
    ),
    Mutation(
        name="refuses(): invert, so the three admitting modes refuse",
        path=ENFORCEMENT,
        old="        return ($mode ?? self::mode()) === self::ENFORCING;",
        new="        return ($mode ?? self::mode()) !== self::ENFORCING;",
        test_file=MODE_TEST,
        filter="test_the_shipped_default_is_the_measuring_mode",
    ),

    # ---------------------------------------------------------------------------------------------
    #  THE WINDOW ITSELF
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="graceEndsAt(): drop isFuture(), so the window never closes",
        path=ENFORCEMENT,
        old="        return $configured->isFuture() ? $configured : null;",
        new="        return $configured;",
        test_file=READINESS_TEST,
        filter="test_after_the_grace_window_enforcement_refuses",
    ),
    Mutation(
        name="graceEndsAt(): the boundary -- still in grace AT the configured instant",
        path=ENFORCEMENT,
        old="        return $configured->isFuture() ? $configured : null;",
        new="        return $configured->isPast() ? null : $configured;",
        test_file=MODE_TEST,
        filter="test_the_window_is_closed_at_the_configured_instant",
    ),
    Mutation(
        name="isReady(): stop treating an unreadable window as undeployable",
        path=ENFORCEMENT,
        old=READY_LINE,
        new="        return self::schemaFault() === null;",
        test_file=MODE_TEST,
        filter="test_an_unreadable_window_makes_the_mechanism_not_ready",
    ),

    # ---------------------------------------------------------------------------------------------
    #  WHAT THE TRAIL IS TOLD -- the gap figure's honesty
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="ungrantedAction(): the REFUSING mode hands out an admitted action name",
        path=ENFORCEMENT,
        old="            self::ENFORCING => null,",
        new="            self::ENFORCING => SupportAccessAudit::UNGRANTED,",
        test_file=MODE_TEST,
        filter="test_each_admitting_mode_has_its_own_action_and_the_refusing_one_has_none",
    ),
    Mutation(
        # The hole the reviewer checklist found in this slice: `refuses()` admits an unrecognised
        # mode by design, so a null action there is an admission with NOTHING in the trail.
        name="ungrantedAction(): an unrecognised mode admits SILENTLY",
        path=ENFORCEMENT,
        old="            default => SupportAccessAudit::NOT_READY,",
        new="            default => null,",
        test_file=MODE_TEST,
        filter="test_an_unrecognised_mode_still_produces_an_audit_action",
    ),
    Mutation(
        name="ungrantedAction(): conflate an undeployed mechanism with a missing consent",
        path=ENFORCEMENT,
        old="            default => SupportAccessAudit::NOT_READY,",
        new="            default => SupportAccessAudit::UNGRANTED,",
        test_file=READINESS_TEST,
        filter="test_an_absent_schema_is_not_counted_as_a_missing_consent",
    ),

    # ---------------------------------------------------------------------------------------------
    #  THE TWO LIVE SITES -- the gate's read, and the door's branch
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="activeGrant(): remove the schema guard, restoring the HTTP 500 on the support door",
        path=GATE,
        old="""        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

        $candidates = SupportAccessGrant::query()""",
        new="""        $candidates = SupportAccessGrant::query()""",
        test_file=READINESS_TEST,
        filter="test_the_shipped_default_mode_survives_an_unapplied_migration",
    ),
    Mutation(
        name="the door: branch on the old boolean, so the grace window refuses",
        path=DOOR,
        old="""        if (! $supportAccess['allowed']
            && \\App\\Support\\SupportAccess\\SupportAccessEnforcement::refuses($enforcementMode)) {""",
        new="""        if (! $supportAccess['allowed']
            && \\App\\Support\\SupportAccess\\SupportAccessGate::isEnforced()) {""",
        test_file=READINESS_TEST,
        filter="test_within_the_grace_window_enforcement_admits_and_records_the_grace",
    ),
    # ---------------------------------------------------------------------------------------------
    #  THE TWO SCREENS -- the same root cause as the door's 500, on surfaces a person looks at
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="the merchant consent screen: remove the schema guard, restoring its HTTP 500",
        path=CONSENT,
        old="""        if (! SupportAccessSchema::isApplied()) {
            return new Collection;
        }

""",
        new="",
        test_file=SCREENS_TEST,
        filter="test_the_merchant_consent_screen_renders_an_empty_state",
    ),
    Mutation(
        name="the merchant WRITE path: remove the schema guard from grantFor()",
        path=CONSENT,
        old="""        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

""",
        new="",
        test_file=SCREENS_TEST,
        filter="test_no_write_path_reports_success_while_the_schema_is_absent",
    ),
    Mutation(
        name="the operator queue: remove the schema guard, restoring its HTTP 500",
        path=QUEUE,
        old="""        if (! SupportAccessSchema::isApplied()) {
            return new Collection;
        }

""",
        new="",
        test_file=SCREENS_TEST,
        filter="test_the_operator_queue_renders_an_empty_state",
    ),
    Mutation(
        name="the operator WRITE path: remove the schema guard from grantFor()",
        path=QUEUE,
        old="""        if (! SupportAccessSchema::isApplied()) {
            return null;
        }

""",
        new="",
        test_file=SCREENS_TEST,
        filter="test_both_predicates_answer_empty_rather_than_raising",
    ),
    # ---------------------------------------------------------------------------------------------
    # THE THREE FOUND BY AN INDEPENDENT REVIEW OF THE SLICE, 2026-12-05. Each was a live defect,
    # so each gets an entry here: a fix a reviewer found is exactly the kind that a later author
    # removes as redundant, because the comment explaining it reads as history.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="the CREATION door: remove the schema guard, restoring the operator's HTTP 500",
        path=GRANTS,
        old="""        if (! SupportAccessSchema::isApplied()) {
            throw new InvalidArgumentException(
                'Support access is not available: the support_access_grants table is not present.'
            );
        }

""",
        new="",
        test_file=SCREENS_TEST,
        filter="test_the_creation_door_refuses_rather_than_raising_while_the_schema_is_absent",
    ),
    Mutation(
        name="parseConfiguredStart(): accept a relative expression, so the grace window never closes",
        path=ENFORCEMENT,
        old="""        if (self::isRelativeExpression($value)) {
            return null;
        }

""",
        new="",
        test_file=MODE_TEST,
        filter="test_a_relative_window_opens_no_grace_and_is_named_as_such",
    ),
    Mutation(
        # ONE BASE INSTEAD OF TWO is the plausible "simplification", and it is the one that makes
        # the discriminator answer FALSE for everything: a value compared with itself is equal.
        name="isRelativeExpression(): compare one base with itself, so nothing is ever relative",
        path=ENFORCEMENT,
        old="        $fromLate = strtotime($value, 2000000000);",
        new="        $fromLate = strtotime($value, 1000000000);",
        test_file=MODE_TEST,
        filter="test_the_discriminator_separates_an_instant_from_an_expression",
    ),
    # ---------------------------------------------------------------------------------------------
    #  THE REPORT THE DECISION IS TAKEN FROM. Three of these are the review's F4: the predicate was
    #  already right and the command still asked the older question, so the operator read the exact
    #  wrong remedy off a correct mechanism. A mutation on a printed LINE is worth having for the
    #  same reason the gate ones are: nothing else notices when prose and behaviour part company.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        # Ask "unreadable" first, which is what the command did until 2026-12-05. It answers TRUE
        # for a relative value too, so the operator is told `+14 days` cannot be parsed.
        name="arm: order the start-instant verdicts so a relative value reads as unparseable",
        path=ARM,
        old="""            $startIsRelative
                ? 'is RELATIVE, so it names a different instant on every request: '""",
        new="""            false
                ? 'is RELATIVE, so it names a different instant on every request: '""",
        test_file=ARM_TEST,
        filter="test_it_names_a_relative_window_as_relative_rather_than_unreadable",
    ),
    Mutation(
        # Drop the relative branch of the window block, so the report falls through to "none" and
        # tells the operator enforcement will be IMMEDIATE from a value that enforces nothing.
        name="arm: drop the unusable-window branch, so a relative value reads as immediate",
        path=ARM,
        old="        } elseif ($startIsRelative) {",
        new="        } elseif (false) {",
        test_file=ARM_TEST,
        filter="test_it_names_a_relative_window_as_relative_rather_than_unreadable",
    ),
    Mutation(
        # The understatement an independent review refused: for the operator reading this report
        # the created_by predicate is SKIPPED, so "any store on the platform" is the fact. The
        # replacement is a TRUE sentence about a merchant that reads as the whole truth.
        name="arm: understate the ungated door by dropping the operator's unconstrained reach",
        path=ARM,
        old="""        $this->line('    all, and for YOU it is not constrained either: the created_by predicate is');
        $this->line('    skipped for type "super admin" by design, so an operator can switch to any');
        $this->line('    store on the platform without impersonating anyone, and that writes');
        $this->line('    users.current_store — the tenant discriminator. It is recorded as');""",
        new="""        $this->line('    all: it is constrained to stores the caller owns and nothing else, so');
        $this->line('    switching stores is not governed by this flag however it is set.');
        $this->line('    It is recorded as');""",
        test_file=ARM_TEST,
        filter="test_the_ready_report_names_the_door_the_flip_does_not_cover",
    ),
    Mutation(
        # F3: the creation door's refusal. With the guard gone the handler reaches
        # SupportAccessGrant::create() against a table that is not there -- a 500 and no flash,
        # which is what the case asserts the absence of.
        name="grants: drop the schema guard, so the creation door raises instead of refusing",
        path=GRANTS,
        old="        if (! SupportAccessSchema::isApplied()) {",
        new="        if (false) {",
        test_file=SCREENS_TEST,
        filter="test_the_creation_door_refuses_rather_than_raising_while_the_schema_is_absent",
    ),
]

if __name__ == "__main__":
    sys.exit(main(MUTATIONS))
