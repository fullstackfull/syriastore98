<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P03-D-04` / `GAP-107` / OWNER RULING `I10` + `I19` — DELEGATION, AND A REVIEW HISTORY.
 * =================================================================================================
 *
 * APPROVED FOR DEVELOPMENT AND ISOLATED DATABASE TESTING by the `I10`/`I19` ruling, which authorises
 * *"development and test implementation only"*. **Not applied to production, and applying it needs
 * the owner's separate authorisation.**
 *
 * > `I10` / `I19` — Implement the documentation editorial workflow, role-based reviewer permissions,
 * > delegation and version history. The owner will assign actual people later. **Do not invent named
 * > personnel.**
 *
 * `docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` is the process and it shipped with
 * three things named as outstanding, all three in the ruling: the reviewer permissions, delegation
 * to a non-operator, and a history. **Nothing here names a person.** A delegation row names a
 * `users.id` the OWNER'S OPERATOR chose at run time; the migration invents no row, no seeder writes
 * one, and the two roles the process document leaves blank (*"NOT YET NAMED — owner decision"*) stay
 * blank.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY DELEGATION IS A TABLE AND NOT JUST A PERMISSION — THIS IS THE SECURITY ARGUMENT, NOT A
 * STRUCTURAL PREFERENCE.
 *
 * The process document records why the editorial screen is gated on IDENTITY rather than on a
 * permission name, and the reason is still true: *"A merchant creates their own roles through the
 * product, so any permission name is substantially self-assignable."* A merchant can mint a role,
 * tick `Review Documentation` on it and grant it to themselves — so seeding that permission and
 * gating on it ALONE would hand every merchant on the platform the right to read the platform's
 * unreleased content. That is not a hypothetical: `Utility::addNewData()` runs on every login and
 * the role editor is a merchant-facing screen.
 *
 * So the two halves of the ruling are **interdependent, and the interdependence is the control**:
 *
 *     a delegated reviewer = holds `Review Documentation`  AND  has a live row in this table
 *
 * A merchant can give themselves the first. **Only the platform operator can write the second**, and
 * `documentation_reviewers` has no merchant-facing writer anywhere in the application. The
 * permission alone grants nothing; the delegation alone grants nothing. `Approve Documentation` is
 * the second permission and gates the one WRITE a reviewer can make — recording a decision — so a
 * delegate can be given reading without approving.
 *
 * -------------------------------------------------------------------------------------------------
 * `documentation_reviewers` — WHO THE OPERATOR HAS DELEGATED TO.
 *
 * `locale` IS PART OF THE DELEGATION BECAUSE THE PROCESS NAMES A ROLE THAT IS SPECIFICALLY
 * BILINGUAL. §3.1's second blank row is *"Arabic reviewer: a native Arabic reader. Approves the
 * Arabic text of an article before it is published."* A delegation that could not say "the Arabic
 * only" would make that role unexpressible, and the whole point of the ruling is that the mechanism
 * exists before the people are chosen. `ar`, `en` or `*` for both.
 *
 * REVOKED, NOT DELETED. `revoked_at` rather than a row the operator removes, for `CTRL-004`'s reason
 * applied here: who could read the platform's unreleased content, and between which dates, is the
 * question asked after a leak. A delete would answer it with silence.
 *
 * NO UNIQUE INDEX ON `user_id` ALONE, deliberately: one person can hold the Arabic delegation and
 * the English one as separate grants with separate dates, which is how a reviewer who is given the
 * second language later reads in the record. The identity is `(user_id, locale, revoked_at)` and
 * that cannot be a unique index because MySQL treats each NULL as distinct — so the LIVE-row rule
 * (at most one unrevoked grant per user and locale) is enforced in
 * `DocumentationEditorialAccess::delegate()` instead, and the index below is the one the read uses.
 *
 * -------------------------------------------------------------------------------------------------
 * `documentation_review_records` — THE VERSION HISTORY, AND WHAT "VERSION" MEANS HERE.
 *
 * The corpus is Markdown in the repository and **this does not change that**. The process document's
 * §3.3 argument stands: *"A web form that rewrote `resources/docs/*.md` would write to a container
 * filesystem that is replaced on the next deploy, and the edit would be lost with no trace."* A
 * contract test fails if a form, a button or a filesystem write appears, and nothing here adds one.
 *
 * So the version history is a history of **review decisions against a revision of the text**, not a
 * history of the text. `revision_hash` is the SHA-256 of the article file's raw bytes, which is what
 * makes a record mean something: *"this reviewer approved THIS wording"*. When the file changes
 * afterwards the hash no longer matches, and the screen says the approval is stale rather than
 * silently crediting it to text nobody reviewed. That is the one thing a `status:` line in front
 * matter cannot record, and it is why this half of the ruling needs a table at all.
 *
 * `char(64)`, not a `string`: SHA-256 hex is 64 characters, always.
 *
 * **NO WRITER IN THIS APPLICATION UPDATES OR DELETES ONE OF THESE ROWS, AND THAT IS NOT THE SAME AS
 * THE TABLE BEING IMMUTABLE.** Owner ruling `J46`'s second sentence is *"Do not describe a mutable
 * table as immutable"*, and it was issued over a screen that told an operator a change log *"cannot
 * be edited or removed"* about a table a raw `DELETE` empties. So, plainly: nothing in the database
 * refuses an `UPDATE` or a `DELETE` here, `DB::table('documentation_review_records')->delete()`
 * works, and so does a database client. What is true is narrower and still worth having — the
 * service exposes `record()` and the readers and nothing else, `created_at` is the only timestamp,
 * and a correction is a new row.
 *
 * NO FOREIGN KEYS ON `reviewer_id` OR `granted_by`, the posture `audit_logs`,
 * `theme_publication_events` and `platform_maintenance_announcements` all take: a record of who was
 * allowed to read unreleased content, or who approved it, must not disappear with the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documentation_reviewers')) {
            Schema::create('documentation_reviewers', function (Blueprint $table) {
                $table->bigIncrements('id');

                /* A `users.id` the operator chose at run time. Not a foreign key -- see above. */
                $table->unsignedBigInteger('reviewer_id');

                /* `ar`, `en` or `*`. 2 would fit the two locales and not the wildcard. */
                $table->string('locale', 8)->default('*');

                /* The operator who delegated. Null when a fixture or a console wrote the row. */
                $table->unsignedBigInteger('granted_by')->nullable();

                /* Why, in the operator's own words. Optional and never required: the ruling says
                   not to invent personnel, and a mandatory note invites inventing a job title. */
                $table->string('note', 255)->nullable();

                /* REVOKED, NOT DELETED. See the class docblock. */
                $table->timestamp('revoked_at')->nullable();
                $table->unsignedBigInteger('revoked_by')->nullable();

                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();

                /*
                 * THE ONLY QUERY THE GATE MAKES: "has this user a live delegation". The reviewer
                 * first because it is the selective column -- the gate always knows who is asking
                 * -- and `revoked_at` second so the engine can skip revoked grants without reading
                 * them.
                 */
                $table->index(['reviewer_id', 'revoked_at'], 'docrev_live');
            });
        }

        if (Schema::hasTable('documentation_review_records')) {
            return;
        }

        Schema::create('documentation_review_records', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* `category/article`, as the editorial screen and the public route both spell it. 191
               so that `(article_slug, locale)` fits inside InnoDB's 767-byte index prefix under
               `utf8mb4`, which is the same 191 `platform_feature_flag_targets.target_key` uses. */
            $table->string('article_slug', 191);

            /* `ar` or `en` -- a decision is about ONE language's text. Never `*`: approving "both"
               in one row would lose which reviewer read which half, and §3.1's Arabic-reviewer
               role exists precisely because those are different people. */
            $table->string('locale', 8);

            /* SHA-256 of the article file's raw bytes. Hex is always 64 characters. */
            $table->char('revision_hash', 64);

            /* `approved` | `changes_requested`. A plain string for `theme_publication_events.action`'s
               reason: an enum needs a migration to extend. Anything unrecognised reads as neither,
               so a corrupted value cannot become an approval. */
            $table->string('decision', 24);

            /* Who decided. Not a foreign key -- see the class docblock. The NAME is denormalised
               beside the id for the reason `platform_control_changes` gives: a record of who
               approved something must still say so when the account is gone. */
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->string('reviewer_name', 191)->nullable();

            $table->text('note')->nullable();

            /* `created_at` only. See the class docblock on what that does and does not mean. */
            $table->timestamp('created_at')->nullable();

            /*
             * THE SCREEN'S QUERY: "the decisions for this article and language, newest first".
             * `revision_hash` is NOT in the index: the staleness comparison happens in PHP against
             * the file on disk, so there is no lookup by hash.
             */
            $table->index(['article_slug', 'locale'], 'docrec_article');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the posture every migration in this family takes.
     *
     * Dropping `documentation_reviewers` silently revokes every delegation — which fails CLOSED and
     * so is the quieter of the two directions, but still loses the record of who could read
     * unreleased content and between which dates. Dropping `documentation_review_records` destroys
     * the review history outright, and that history is not reconstructible from anything: the
     * repository records who COMMITTED a status change, never who read the Arabic and approved it.
     *
     * CLAUDE.md records two drafts that dropped a column *because* it existed and a rollback that
     * destroyed 45 `cost_price` values. Removing either table is a deliberate operator action.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
