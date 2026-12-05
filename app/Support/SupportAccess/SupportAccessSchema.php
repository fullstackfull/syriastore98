<?php

namespace App\Support\SupportAccess;

use Illuminate\Support\Facades\Schema;

/**
 * IS THE SUPPORT-ACCESS MIGRATION APPLIED? — ONE DEFINITION, AND DELIBERATELY NOT AN ENFORCEMENT ONE.
 * =================================================================================================
 *
 * `SUPPORT-004` (c) records that `database/migrations/2026_11_26_000100_*` is **NOT applied to
 * production**: the code ships, the tables do not. Every unguarded read of `support_access_grants`
 * on such a host raises, and that produced a measured **HTTP 500** on three surfaces — the
 * impersonation door, the merchant's consent screen and the operator's queue.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS ITS OWN CLASS AND NOT A METHOD ON `SupportAccessEnforcement`
 * -------------------------------------------------------------------------------------------------
 *
 * It began as one, and `SupportAccessConsentScreenTest::test_enforcement_is_still_off_and_nothing_here_reads_it`
 * refused it — correctly. That census asserts that the merchant consent screen's **code** contains
 * no `/enforce/i` token at all, because `J30` (2026-11-30) authorised measuring and **not**
 * enforcing, and the screen must add no code path that behaves as if `enforce` were true. A call to
 * `SupportAccessEnforcement::schemaIsApplied()` tripped it on the class NAME.
 *
 * **The census was right and re-pointing it would have been the wrong repair.** "Is the migration
 * applied" is not an enforcement question: the answer is the same in all four enforcement modes, it
 * is read by surfaces that must never consult enforcement, and treating it as part of enforcement is
 * what made a schema probe look like one. So the probe lives here, the consent screen reads THIS
 * class, and the census keeps its full strength — a single assertion over an unmodified regex —
 * rather than gaining an exemption that would also have excused a real enforcement read.
 *
 * `SupportAccessEnforcement` delegates here, so there is still exactly one `Schema::hasTable()` loop
 * in the feature. CLAUDE.md: a second copy of a check is the same hazard as a second copy of a
 * figure — and in this very slice the second copy was already wrong, because the arm command's own
 * loop omitted the `catch` and threw from the check whose job was to report the fault.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * **IT NEVER READS TABLE CONTENTS.** An empty grant table is APPLIED. `SupportAccessEnforcement`'s
 * docblock carries the reasoning at length: emptiness-as-unreadiness would mean enforcement could
 * never begin, and would let an operator revoke the last grant to switch enforcement off from
 * inside the product.
 */
final class SupportAccessSchema
{
    /** The two tables `database/migrations/2026_11_26_000100_*` creates. */
    public const TABLES = ['support_access_grants', 'support_access_approvals'];

    public static function isApplied(): bool
    {
        return self::fault() === null;
    }

    /**
     * The fault, named, or null when both tables are present.
     *
     * A THROW IS A FAULT, NOT AN ESCAPE. `Schema::hasTable()` raises on an absent or unreachable
     * database — measured in this container, where the dev sqlite file does not exist — and letting
     * it propagate is exactly the 500 this class exists to remove. The two causes are kept apart on
     * the record because "run the migration" and "the database is unreachable" are different
     * remedies.
     */
    public static function fault(): ?string
    {
        try {
            foreach (self::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    return 'missing_table:' . $table;
                }
            }
        } catch (\Throwable) {
            return 'schema_unreadable';
        }

        return null;
    }
}
