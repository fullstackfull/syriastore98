<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-001` / OWNER RULING `J47` — THE WORDS A MERCHANT IS *MEANT* TO READ.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING by the `J47` ruling, which authorises
 * *"development/test implementation only"*. **Not applied to production, and applying it needs the
 * owner's separate authorisation.**
 *
 * > `J47` — Keep internal pilot membership details private **unless explicitly intended for
 * > merchant disclosure**. Merchants should receive accurate explanations of their available
 * > features without exposing internal operational targeting.
 *
 * The engineering recommendation was to keep the shipped posture — *"nothing merchant-facing was
 * built"* — and leave merchants with no way to find out why their panel differs from a neighbour's.
 * The ruling asks for the explanation while keeping the targeting private, and **the clause that
 * decides the design is "unless explicitly intended for merchant disclosure"**: it makes disclosure
 * an act the operator performs, not a property the platform infers.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY NEW COLUMNS AND NOT `label` AND `description`, WHICH ALREADY EXIST.
 *
 * This is the finding the ruling is about, and it is worth stating as a finding rather than as a
 * design note. `platform_feature_flags.label` and `.description` are **internal operator copy**:
 * `FeatureControl::define()` takes whatever the operator types, and the operator's own screen is
 * the only thing that has ever printed them. A merchant-facing screen built on those two columns
 * would publish, to the merchant, whatever the operator wrote for themselves — and an operator
 * naming a flag *"early-access checkout for ring 7"* would have disclosed the existence of a ring,
 * that there are several, and which one the reader is in. That is exactly the internal operational
 * targeting `J47` keeps private, arriving through a label rather than through a membership list.
 *
 * So disclosure is OPT-IN AND PER FLAG: a feature appears on the merchant's screen only when the
 * operator has written merchant-facing words for it, in at least one language. A flag with none is
 * invisible to merchants, whatever its internal label says. `MerchantFeatureExplanations` is the
 * only reader and asserts both halves.
 *
 * FOUR COLUMNS AND NOT ONE, for the reason `platform_maintenance_announcements` gives verbatim:
 * these are words the OPERATOR writes about a feature, not application strings, and they cannot go
 * through `resources/lang/*.json`, which needs a deploy. One row with both languages in it, so a
 * save is atomic and the two halves cannot drift.
 *
 * `120` FOR THE LABEL, MATCHING `label` ITSELF rather than choosing a new width, so an operator
 * cannot write a merchant-facing name that the internal column would have refused. Production runs
 * non-strict `sql_mode`, where an over-long value is TRUNCATED rather than refused, so the screen
 * carries the same `maxlength`.
 *
 * -------------------------------------------------------------------------------------------------
 * NULLABLE, WITH NO DEFAULT, AND THAT IS THE SAFE DIRECTION.
 *
 * Every existing flag gets NULL in all four columns, so **no feature becomes merchant-visible by
 * this migration running**. The alternative — back-filling `merchant_label_en` from `label` — is
 * the one thing this migration must not do: it would publish every internal flag name on the day it
 * was applied, which is the disclosure `J47` forbids, performed automatically and with no operator
 * deciding anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_feature_flags')) {
            /* The create migration is itself approved for development and isolated testing only, so
               first-party code runs against databases without the table; a column migration must
               not be the thing that fails there. */
            return;
        }

        if (Schema::hasColumn('platform_feature_flags', 'merchant_label_en')) {
            return;     // idempotent
        }

        Schema::table('platform_feature_flags', function (Blueprint $table) {
            /* 120, matching `label`. See the class docblock. */
            $table->string('merchant_label_en', 120)->nullable()->after('description');
            $table->string('merchant_label_ar', 120)->nullable()->after('merchant_label_en');

            $table->text('merchant_description_en')->nullable()->after('merchant_label_ar');
            $table->text('merchant_description_ar')->nullable()->after('merchant_description_en');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as its siblings and every GATE F migration.
     *
     * Dropping these four columns would make every merchant-visible feature invisible at once —
     * which fails in the quiet direction rather than the loud one, and is therefore the kind of
     * rollback whose effect nobody notices until a merchant asks why a page went blank. CLAUDE.md
     * records two drafts that dropped a column *because* it existed and a rollback that destroyed
     * 45 `cost_price` values; the operator's merchant-facing copy is not recoverable from anywhere
     * else, because the internal `label` is deliberately a different sentence.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
