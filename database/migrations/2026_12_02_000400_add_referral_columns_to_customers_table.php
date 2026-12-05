<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-005` / `J37` — A SHOPPER'S REFERRAL CODE AND EARNINGS, FOR DEVELOPMENT AND TEST.
 * =================================================================================================
 *
 * Three columns on `customers`: the code this shopper gives out, the code they arrived with, and
 * what they have earned. `Customer::$fillable` already names the first two — so the host's own
 * model has been declaring columns the host's own schema does not create, which is the shape of
 * absence `GAP-191` measured and is why nothing about referrals could be verified either way.
 *
 * THE FULL REASONING for a host migration over a vendored structure is in
 * `2026_12_02_000100_create_affiliate_settings_table.php`. Two differences specific to this one:
 *
 * -------------------------------------------------------------------------------------------------
 * 1. THE VENDORED MIGRATION BACKFILLS A RANDOM CODE FOR EVERY EXISTING CUSTOMER. THIS ONE DOES NOT.
 * -------------------------------------------------------------------------------------------------
 *
 * The vendored migration loops over every `type = 'customer'` row and writes `rand(100000, 999999)`,
 * re-rolling while the value already exists. Three reasons not to copy it, and the third decides it:
 *
 *   (a) **It is a data write, not a schema change.** `J37` authorises development and test
 *       migrations; a loop that writes a row per customer is the kind of thing that must not be in
 *       a migration whose production counterpart nobody has approved.
 *   (b) **Its uniqueness check is cross-tenant and its guarantee is not one.** The `while` asks
 *       `DB::table('customers')->where('affiliate_code', $code)->exists()` with no store predicate,
 *       so it treats every tenant's codes as one space -- and there is no unique INDEX, so two
 *       concurrent runs can still collide. A code generated here would look guaranteed and not be.
 *   (c) **A code nobody asked for is a referral programme nobody switched on.** `affiliate_settings.is_enable`
 *       defaults to 0 and the reward rule ships unset, so the feature is inert; minting a code for
 *       every existing shopper would put a referral identity on people before any merchant has
 *       decided to run a referral programme. `0` is the shipped value and it means "no code", which
 *       the first-party writer refuses to match on.
 *
 * So the columns arrive with their defaults and nothing else happens. Issuing a code is a product
 * action, not a migration.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. `down()` DROPS NOTHING, AND HERE THE REASON IS MONEY
 * -------------------------------------------------------------------------------------------------
 *
 * `commission_amount` is a referrer's earned balance. A rollback that dropped it would destroy
 * money owed to real people -- which is the Gate F lesson exactly (*"a rollback destroyed 45
 * `cost_price` values"*), one column worse. And these columns may have been added by the VENDORED
 * migration in an environment where the module is installed, so a host `down()` would be deleting
 * something it does not own.
 *
 * DEVELOPMENT AND TEST ONLY. `J37` authorises no production change and none has been made.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customers')) {
            return;
        }

        /*
         * COLUMN BY COLUMN, not keyed on the first one. The vendored migration asks
         * `hasColumn('affiliate_code')` and then adds all three, so a table carrying only the first
         * -- which is what a partial earlier run leaves -- is skipped entirely and the other two
         * never arrive. Asking per column cannot do that.
         */
        $columns = [
            'affiliate_code' => 'regiester_date',
            'used_affiliate_code' => 'affiliate_code',
            'commission_amount' => 'used_affiliate_code',
        ];

        foreach ($columns as $column => $after) {
            if (Schema::hasColumn('customers', $column)) {
                continue;
            }

            Schema::table('customers', function (Blueprint $table) use ($column, $after) {
                /*
                 * `integer` FOR ALL THREE, WHICH IS THE VENDORED TYPE AND IS WRONG FOR THE THIRD.
                 * `commission_amount` holds money and an integer cannot hold cents, so a commission
                 * of 2.50 truncates. Not corrected here, for the reason the settings migration
                 * gives: a host column wider than the module's gives the two code paths different
                 * ideas of the same column. Recorded as `GAP-962`, with the arithmetic consequence
                 * measured in `ReferralRewards`' docblock rather than guessed at.
                 */
                $table->integer($column)->default(0)->after($after);
            });
        }
    }

    /** A DOCUMENTED NO-OP. `commission_amount` is money owed to a person. */
    public function down(): void
    {
        // Intentionally empty.
    }
};
