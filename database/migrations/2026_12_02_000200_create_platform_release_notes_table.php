<?php

use App\Support\Database\ThemeSchemaGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J46` — "سجل تغييرات" READ THE SECOND WAY: RELEASE NOTES.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING by the `J46` ruling, which authorises
 * *"development/test implementation only"*. **Not applied to production, and applying it needs the
 * owner's separate authorisation** — the same posture as every sibling in this family.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SECOND TABLE IS THE RIGHT ANSWER HERE, WHEN A SECOND TABLE IS USUALLY THE WRONG ONE.
 *
 * `CTRL-003` is *"سياسات عامة وإعلانات صيانة وسجل تغييرات"* — public policies, maintenance
 * announcements, and a **change log**. The third limb has two defensible readings and
 * `OWNER-DECISION-PACKAGE.md` §`J46` put both to the owner:
 *
 *     (a) the OPERATOR's audit record of platform-control changes  -> `platform_control_changes`
 *     (b) MERCHANT-READABLE release notes                          -> this table
 *
 * The engineering recommendation was *"Keep the operator's-record reading … and do not add
 * merchant-readable release notes"*, on the ground that *"it is a different product rather than an
 * extension of this one"*. **The owner ruled for both**:
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * So the recommendation's own argument becomes the design: they ARE different products, and the way
 * to deliver both is two stores, not one store with a flag. `ARCH-002` forbids a parallel engine,
 * and this is not one — nothing here duplicates a mechanism that exists. The alternative really was
 * worse, and it is worth naming because it is the obvious first draft: a `merchant_visible` column
 * on `platform_control_changes` would make an APPEND-ONLY audit table carry editorial copy that
 * somebody has to be able to rewrite before publishing, which is a direct contradiction — the model
 * throws on `updating` precisely so that cannot happen.
 *
 * WHERE THE TWO TOUCH, AND IT IS ONE DIRECTION ONLY: every write to this table records an entry in
 * `platform_control_changes` through `PlatformChangeLog`, exactly as the announcement writer does.
 * The operator's audit record therefore covers the release notes, and the release notes never read
 * the audit record. One arrow, so neither becomes the other.
 *
 * -------------------------------------------------------------------------------------------------
 * NO AUDIENCE COLUMN, AND UNDER `J47` THAT IS A DECISION RATHER THAN AN OMISSION.
 *
 * `J45` gave `platform_maintenance_announcements` a plan/store/pilot audience. This table
 * deliberately has none, and the reason is the ruling beside it:
 *
 * > `J47` — Keep internal pilot membership details private unless explicitly intended for merchant
 * > disclosure. Merchants should receive accurate explanations of their available features without
 * > exposing internal operational targeting.
 *
 * A maintenance announcement says what is HAPPENING to the platform, so "only the stores on the
 * affected shard" is a real audience. A release note says what the PRODUCT now does — and a
 * release note shown to some merchants and not others tells the ones who receive it that a feature
 * exists for a subset, which is internal operational targeting leaking through a publication
 * channel. The honest shape is: release notes are platform-wide, and a feature a merchant does not
 * have is explained to them by `MerchantFeatureExplanations` in terms of their own account.
 *
 * Adding an audience later would be additive, so nothing is foreclosed — but it should be an owner
 * decision made against `J47`, not an engineering default.
 *
 * -------------------------------------------------------------------------------------------------
 * BILINGUAL IN THE SCHEMA, NOT IN A TRANSLATION FILE — `platform_maintenance_announcements`'
 * reasoning verbatim. These are words the OPERATOR writes about a release; they are not
 * application strings and cannot go through `resources/lang/*.json`, which needs a deploy. One row
 * per note with both languages in it, so a save is atomic and the two halves cannot drift into two
 * rows with different dates.
 *
 * `version_label` IS 40 CHARACTERS AND THE WIDTH IS BORROWED RATHER THAN CHOSEN. `GAP-108`'s
 * documentation front matter caps a declared `version:` at 40, and that row records the measurement
 * this column has to live with: *"nothing in this repository carries a version to populate it
 * from — `composer.json` and `config/app.php` both have none"*. So the column is **nullable** and
 * the operator types whatever the release is called, if anything. A note with no version is a
 * perfectly good note; a column that demanded one would make the surface unusable until the product
 * decides whether it versions itself at all, which is owner question `I19`'s last clause.
 *
 * `released_at` IS NOT `created_at`, and the pair is the same split `is_published` and the window
 * make for an announcement. `created_at` is when somebody typed it; `released_at` is the date the
 * merchant reads, and an operator writing up Thursday's release on Friday needs to say Thursday.
 * Nullable, because a note may be written before the date is known.
 *
 * NO FOREIGN KEY ON `created_by`, the same posture as `audit_logs`, `theme_publication_events` and
 * `platform_maintenance_announcements`: a record of what the platform told its merchants must not
 * disappear with the account that wrote it.
 */
return new class extends Migration
{
    public function up(): void
    {
        ThemeSchemaGuard::assertCompatible(
            'platform_release_notes',
            [
                'version_label', 'title_en', 'title_ar', 'body_en', 'body_ar',
                'released_at', 'is_published', 'created_by', 'created_at', 'updated_at',
            ],
            ['prn_published'],
            []
        );

        if (Schema::hasTable('platform_release_notes')) {
            return;
        }

        Schema::create('platform_release_notes', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* 40, borrowed from `GAP-108`'s documentation front matter. Nullable: nothing in this
               repository carries a version to populate it from. See the class docblock. */
            $table->string('version_label', 40)->nullable();

            /* 160 and not 255, `platform_maintenance_announcements`' own reasoning: a heading a
               merchant reads in a list. Production runs non-strict `sql_mode`, where an over-long
               value is TRUNCATED rather than refused, so the screen carries the same `maxlength`. */
            $table->string('title_en', 160)->nullable();
            $table->string('title_ar', 160)->nullable();

            $table->text('body_en')->nullable();
            $table->text('body_ar')->nullable();

            /* The date the merchant reads, which is not when somebody typed it. */
            $table->timestamp('released_at')->nullable();

            /* The operator's intent. A new note is a DRAFT. */
            $table->boolean('is_published')->default(false);

            /* Not a foreign key -- see the class docblock. */
            $table->unsignedBigInteger('created_by')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * THE ONLY QUERY A MERCHANT REQUEST MAKES: "what has been published, newest first".
             * `is_published` first because it is the selective column -- in a mature table almost
             * every row is published, so a date-first index would be scanned end to end anyway,
             * and the flag-first order lets the engine skip drafts outright.
             */
            $table->index(['is_published', 'released_at'], 'prn_published');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as its three siblings and every GATE F migration.
     *
     * Dropping this destroys the operator's editorial copy about every release the platform has
     * made — which is not recoverable from the change log, because `platform_control_changes`
     * snapshots a note's publication STATE and deliberately not its prose. Removing it is a
     * deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
