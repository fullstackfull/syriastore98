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
READY_LINE = (
    "        return ! self::configuredStartIsUnreadable() && self::schemaFault() === null;"
)
READINESS_TEST = "tests/Feature/Support/SupportAccessEnforcementReadinessTest.php"
MODE_TEST = "tests/Unit/Support/SupportAccessEnforcementModeTest.php"
SCREENS_TEST = (
    "tests/Feature/Support/SupportAccessScreensSurviveAnUnappliedMigrationTest.php"
)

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
]

if __name__ == "__main__":
    sys.exit(main(MUTATIONS))
