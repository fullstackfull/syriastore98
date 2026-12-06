<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `KYC-002` / `J31`'s THIRD LIMB — WHO MAY APPROVE A VERIFICATION, BEYOND THE PLATFORM OPERATOR.
 * =================================================================================================
 *
 * **DEVELOPMENT AND ISOLATED DATABASE TESTING ONLY. Not applied to production, and applying it needs
 * the owner's separate authorisation** (`CLAUDE.md` §2 makes a persistent migration an escalation).
 * The same posture as `2026_12_02_000500_create_documentation_editorial_tables.php` and
 * `2026_11_26_000100_create_kyc_verifications_table.php`, both of which say so in their own headers.
 *
 * **NOTHING HERE NAMES A PERSON.** A row names a `users.id` the OPERATOR chooses at run time; no
 * seeder writes one, and the table ships empty — so on the day this runs, the approver set is
 * exactly what it is today, the platform operator and nobody else. The mechanism exists before the
 * people are chosen, which is the shape owner ruling `I10`/`I19` asked for on the documentation side
 * and the only shape available to engineering here.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY A TABLE AND NOT A PERMISSION — THE SECURITY ARGUMENT, NOT A STRUCTURAL PREFERENCE
 * -------------------------------------------------------------------------------------------------
 *
 * **A MERCHANT CREATES THEIR OWN ROLES THROUGH THE PRODUCT**, so any permission name is
 * substantially self-assignable: a merchant can mint a role, tick `Review Store Verification` on it
 * and grant it to themselves. Seeding that permission and gating on it ALONE would hand every
 * merchant on the platform the right to read other merchants' identity documents — the single worst
 * outcome available in this feature, since the data is exactly what `KYC-002` calls private.
 *
 * So the two halves are interdependent, and the interdependence IS the control:
 *
 *     a delegated reviewer = holds `Review Store Verification`  AND  a live row in this table
 *
 * A merchant can give themselves the first. **Only the platform operator can write the second**, and
 * this table has no merchant-facing writer anywhere in the application. The permission alone grants
 * nothing; the row alone grants nothing.
 *
 * **AND A THIRD CLAUSE THE DOCUMENTATION PATTERN DID NOT NEED: A DELEGATE MAY NOT DECIDE A RECORD OF
 * THEIR OWN TENANT.** An unreleased article belongs to the platform, so a reviewer reading one has
 * no conflict to have. A verification belongs to a STORE, and a delegate who also runs a store could
 * otherwise approve their own — self-verification, which is the whole thing KYC exists to prevent.
 * `App\Services\Kyc\KycAccess::permitsReviewOf()` refuses it and a test drives it; the refusal is on
 * the DECISION rather than on the delegation, because the operator cannot know at delegation time
 * which stores a person will later come to own.
 *
 * -------------------------------------------------------------------------------------------------
 *  `authority` IS PART OF THE DELEGATION, FOR `KYC-003`'S REASON
 * -------------------------------------------------------------------------------------------------
 *
 * `KYC-003` is the separation of Store Syria's own verification from a payment provider's and a
 * government licence body's, and it is enforced everywhere else in this feature — the unique key,
 * the document lists, the restriction switches. A delegation that could not say *"the Store Syria
 * checks only"* would be the one place the three authorities collapse into one, and it would do so
 * at the point where somebody reads identity papers. `*` covers all three, for an operator who wants
 * exactly that and says so.
 *
 * REVOKED, NOT DELETED, for `CTRL-004`'s reason applied here: who could read merchants' identity
 * documents, and between which dates, is the question asked after a leak, and a delete answers it
 * with silence.
 *
 * NO UNIQUE INDEX ON `reviewer_id` ALONE, deliberately: one person may hold the `store_syria`
 * delegation and a second one later as separate grants with separate dates, which is how a reviewer
 * who is given a second authority reads in the record. The LIVE-row rule — at most one unrevoked
 * grant per reviewer and authority — is enforced in `KycReviewers::delegate()` instead, because
 * MySQL treats each NULL `revoked_at` as distinct and a unique index could not express it.
 *
 * NO FOREIGN KEYS, the posture `audit_logs`, `documentation_reviewers` and
 * `theme_publication_events` all take: a record of who was allowed to read identity documents must
 * not disappear with the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kyc_reviewers')) {
            return;
        }

        Schema::create('kyc_reviewers', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* A `users.id` the operator chose at run time. Not a foreign key — see the header. */
            $table->unsignedBigInteger('reviewer_id');

            /*
             * `store_syria`, `payment_provider`, `government_licence` or `*`. 24 rather than the
             * longest value's 18, so a fourth authority name does not need a migration.
             */
            $table->string('authority', 24)->default('*');

            /* The operator who delegated. Null when a fixture or a console wrote the row. */
            $table->unsignedBigInteger('granted_by')->nullable();

            /*
             * Why, in the operator's own words. Optional and never required: a mandatory note
             * invites inventing a job title, which is the thing `I10`/`I19` said not to do.
             */
            $table->string('note', 255)->nullable();

            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();

            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            /*
             * THE ONLY QUERY THE GATE MAKES: "has this user a live delegation". The reviewer first
             * because it is the selective column — the gate always knows who is asking — and
             * `revoked_at` second so the engine can skip revoked grants without reading them.
             */
            $table->index(['reviewer_id', 'revoked_at'], 'kycrev_live');
        });
    }

    /**
     * A DOCUMENTED NO-OP, and the reason is this project's own measured history: two Gate F drafts
     * dropped a column BECAUSE it existed and a rollback destroyed 45 `cost_price` values. Dropping
     * this table on a rollback would destroy the record of who could read identity documents and
     * when — the one thing the header says a delete must never do. A table to be removed is removed
     * deliberately, not by reversing a migration.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
