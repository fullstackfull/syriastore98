<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J45` — WHO A MAINTENANCE ANNOUNCEMENT IS FOR.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING by the `J45` ruling, which authorises
 * *"development/test implementation only"*. **Not applied to production, and applying it needs the
 * owner's separate authorisation** — the same posture as every sibling in this family, because
 * CLAUDE.md reserves a persistent migration to the owner.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT CHANGED, AND WHY THE TABLE'S OWN DOCBLOCK NOW READS AS HISTORY RATHER THAN AS POLICY.
 *
 * `2026_11_26_000300_create_platform_maintenance_announcements_table` states, in full and
 * deliberately: *"PLATFORM-WIDE, WITH NO AUDIENCE TARGETING, AND THAT IS A SCOPE DECISION RATHER
 * THAN A SHORTCUT … Adding a plan/store/pilot audience here would be inventing a requirement."*
 * That reasoning was correct when it was written — `CTRL-003` names no axis — and it ends with the
 * right disposal: *"It is recorded as an open question in the findings document instead of built."*
 *
 * The question was asked and **the owner answered it the other way**:
 *
 * > `J45` — Support platform-wide maintenance announcements and authorized audience targeting.
 * > Preserve tenant boundaries and auditability.
 *
 * So the axis is no longer invented; it is instructed. The earlier docblock is left UNEDITED,
 * because it records why the shipped behaviour was what it was and a reader who finds the two
 * together should be able to see the ruling arrive rather than find the reasoning quietly deleted.
 * `MaintenanceAnnouncementAudienceTest` asserts that both documents exist and disagree in that
 * order, so the pair cannot silently become one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AXES ARE `CTRL-001`'S THREE, SPELLED THE SAME WAY, AND THAT IS THE WHOLE POINT.
 *
 * `CTRL-001` is *"تفعيل الميزات حسب الباقات والمتاجر والمجموعات التجريبية"* — plan, store, pilot
 * group — and `platform_feature_flag_targets` already carries exactly those three in
 * `PlatformFeatureFlagTarget::TARGET_TYPES`. This column reuses those spellings verbatim rather
 * than inventing a second vocabulary, and `App\Support\Control\AnnouncementAudience::AXES` is
 * asserted equal to `TARGET_TYPES` in both directions. Two vocabularies for one concept is how a
 * `pilot_group` target and a `pilot-group` audience come to mean different things to two resolvers.
 *
 * -------------------------------------------------------------------------------------------------
 * `everyone` IS THE DEFAULT, SO NOT ONE EXISTING ROW CHANGES AUDIENCE.
 *
 * Every row written before this migration has no opinion about audience, and the opinion it did not
 * express was *"the whole platform"*. A `NOT NULL DEFAULT 'everyone'` makes the back-fill the
 * identity: MySQL writes the default into existing rows, so an announcement published yesterday
 * still reaches everybody. A nullable column would have left the resolver asking what NULL means,
 * and that question has two defensible answers, which is the shape this project keeps paying for.
 *
 * TWO DEFAULTS, DIFFERING ON PURPOSE — the shape `DocumentationStatus` already uses here and for
 * the same stated reason. An **absent or empty** audience reads as `everyone`, because it predates
 * the field and the row's whole prior meaning was platform-wide. An **unrecognised non-empty**
 * audience reaches **nobody**, because somebody meant something and we cannot tell what, and
 * `PlatformFeatureFlagTarget`'s docblock already rules that *"an unrecognised type never matches"*
 * in either direction. Neither is a loophole and both are asserted.
 *
 * -------------------------------------------------------------------------------------------------
 * 191 AND NOT 255 FOR THE KEY, AND IT IS THE SAME 191 THE TARGET TABLE USES.
 *
 * `platform_feature_flag_targets.target_key` is `varchar(191)` so that `(flag_id, target_type,
 * target_key)` fits inside InnoDB's 767-byte index prefix under `utf8mb4`. This column is not
 * indexed — see below — but a key that cannot round-trip between the two tables would make the
 * shared vocabulary a lie at the 192nd character, so the width is copied rather than chosen.
 *
 * NO NEW INDEX, AND THAT IS MEASURED RATHER THAN LAZY. `pma_live` already answers the only query
 * every merchant request makes — `is_published` plus the two window bounds — and the audience is
 * matched in PHP over the handful of rows that survive it, deliberately:
 * `MaintenanceAnnouncements`' docblock records that this class ALREADY reads every live row in
 * order to sort by severity, so audience matching adds no scan. Matching in PHP also removes the
 * collation question entirely, which is the half that bites: CLAUDE.md records that MySQL's default
 * collation is case- and accent-insensitive while SQLite's `=` is not, so a `whereIn` over pilot
 * slugs would group one way in production and another under the suite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_maintenance_announcements')) {
            /*
             * NOTHING TO ADD A COLUMN TO. The create migration is itself approved for development
             * and isolated testing only, so first-party code runs against databases without the
             * table; a column migration must not be the thing that fails there.
             */
            return;
        }

        if (Schema::hasColumn('platform_maintenance_announcements', 'audience_type')) {
            return;     // idempotent; see `down()` for why re-running must be safe
        }

        Schema::table('platform_maintenance_announcements', function (Blueprint $table) {
            /* `everyone` | `plan` | `store` | `pilot_group`. See the class docblock for the
               two deliberately different defaults and why the vocabulary is shared. */
            $table->string('audience_type', 16)->default('everyone')->after('severity');

            /* The plan id, the store id or the pilot-group slug. Null for `everyone`, which is the
               only audience that names nothing. */
            $table->string('audience_key', 191)->nullable()->after('audience_type');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as the create migration and every GATE F migration.
     *
     * Dropping these two columns would turn every targeted announcement back into a platform-wide
     * one — silently, and in the direction that shouts: a notice the operator aimed at one pilot
     * store would reach every merchant on the platform the moment the rollback ran. CLAUDE.md
     * records two drafts that dropped a column *because* it existed and a rollback that destroyed
     * 45 `cost_price` values; this is the same hazard with an audience instead of a price.
     *
     * Removing the audience is therefore a deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
