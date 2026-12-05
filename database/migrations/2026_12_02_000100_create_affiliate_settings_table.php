<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `J37` — THE REFERRAL REWARD RULE'S TABLE, BROUGHT INTO THE HOST FOR DEVELOPMENT AND TEST.
 * =================================================================================================
 *
 * The owner's `J37`, 2026-12-02: *"Complete the original approved referral and loyalty scope using
 * the existing architecture... **Prepare necessary development/test migrations and verification
 * without executing production changes.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS EXISTS AT ALL, AND IT IS THE WHOLE REASON `J37` NEEDED A MIGRATION
 * -------------------------------------------------------------------------------------------------
 *
 * The referral substrate is **vendored**: `packages/workdo/ProductAffiliate` carries the only
 * migrations for these tables, and a vendored module's migrations run only where that module has
 * been installed. So in this repository the tables are ABSENT — `GAP-191` measured it across the
 * whole substrate: *"host migrations NONE, vendored for all four"*. The consequence is not that the
 * referral code is unfinished; it is that **it cannot be verified either way**, because every test
 * that drives it fails on a missing table rather than on the behaviour under test. That is the
 * argument I put to the owner for leaving referrals unbuilt, and the owner refused it: the
 * migrations are *part of the work*, not a reason to skip it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BASIS IS THE VENDORED MIGRATION, NOT A MEASURED PRODUCTION DUMP — AND THAT IS WEAKER
 * -------------------------------------------------------------------------------------------------
 *
 * `GATE F`'s fifteen migrations are derived from `information_schema` on a restored copy of the
 * production dump, and `GateFSchemaGuard::assertCompatible()` compares a live table against that
 * measurement. **Nothing equivalent is available here**, and saying so is the point: these tables
 * are not in the production dump, because the module is not installed there either. So the basis is
 * `packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033247_create_affiliate_settings_table.php`,
 * read as source.
 *
 * THAT FILE IS THEREFORE PINNED BY HASH, by `ReferralSubstrateMigrationParityTest`, which also
 * re-derives the column set from it and compares it with this file. An upstream module update that
 * changes the structure FAILS THE BUILD instead of silently leaving the host and the module with
 * two different ideas of the same table — which is the same rule this project applies to a vendored
 * view it overrides.
 *
 * -------------------------------------------------------------------------------------------------
 * `hasTable()` IS THE GUARD HERE, AND UNLIKE GATE F THAT IS THE HONEST CHOICE
 * -------------------------------------------------------------------------------------------------
 *
 * Gate F's migrations refuse to trust `hasTable()` because a table of the WRONG shape would make
 * the wrong schema permanent and invisible. The reasoning does not transfer: there, the authority
 * is a measurement of the live structure, so a comparison is possible. Here the only other
 * authority IS the vendored migration — so if this table already exists, it exists because that
 * migration created it, and re-asserting its own definition against itself would compare a file
 * with a copy of itself. Returning early is correct, and the parity test is what keeps the
 * definition true.
 *
 * -------------------------------------------------------------------------------------------------
 * `down()` IS A DOCUMENTED NO-OP, FOR A REASON THIS PROJECT PAID FOR ONCE
 * -------------------------------------------------------------------------------------------------
 *
 * Two Gate F drafts dropped a column *because* it existed, and a rollback destroyed 45 `cost_price`
 * values. The same hazard is sharper here: this table may have been created by the VENDORED
 * migration in an environment where the module is installed, and a `dropIfExists` in a host
 * migration would then delete a merchant's configured referral rule on a rollback that was about
 * something else entirely. A host migration must never drop a table it does not own.
 *
 * -------------------------------------------------------------------------------------------------
 * DEVELOPMENT AND TEST ONLY
 * -------------------------------------------------------------------------------------------------
 *
 * `J37` authorises preparing this and verifying against it. It authorises no production change, and
 * none has been made: nothing in this change has been run against any production database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('affiliate_settings')) {
            return;
        }

        Schema::create('affiliate_settings', function (Blueprint $table) {
            /*
             * EVERY TYPE IS THE VENDORED MIGRATION'S OWN, INCLUDING THE TWO THAT ARE WRONG FOR THEIR
             * PURPOSE. `percentage` and `minimum_threshold_amount` are `integer`, so a merchant
             * cannot set 2.5% and cannot set a payout minimum with cents. That is a real limitation
             * and it is NOT corrected here, deliberately: a host migration that widened a vendored
             * column would give the host and the module two different ideas of the same table, and
             * the module's own migration would then be refused by its `hasTable()` guard while its
             * code kept writing integers. Recorded as a finding instead -- `GAP-962`.
             */
            $table->id();
            $table->integer('percentage');
            $table->integer('minimum_threshold_amount');
            $table->integer('is_enable')->default(0);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->integer('created_by');
            $table->timestamps();
        });
    }

    /** A DOCUMENTED NO-OP. See the class docblock: a host migration must never drop a vendored table. */
    public function down(): void
    {
        // Intentionally empty.
    }
};
