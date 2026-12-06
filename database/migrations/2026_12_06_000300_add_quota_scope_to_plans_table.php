<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OWNER RULING `D-30` — A PLAN DECLARES WHETHER ITS QUOTA IS PER STOREFRONT OR PER ACCOUNT.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as every migration added in Phase 06 is, and for the same
 * reason: who may run a migration against production is the owner's decision and is not a property
 * of this file. Nothing here has been run against production.
 *
 * -------------------------------------------------------------------------------------------------
 * THE QUESTION THIS COLUMN ANSWERS, AND WHY IT IS A COLUMN RATHER THAN A FIX.
 * -------------------------------------------------------------------------------------------------
 *
 * Measured and raised as `GAP-1415`: every product-quota door counts products in ONE STORE. So a
 * plan sold as "50 products" permits 50 products *per storefront*, and a merchant holding ten
 * storefronts on that plan may hold 500 products. That is a real revenue leak.
 *
 * But it is not a bug, and that is the whole reason this is a column. All of the doors agree with
 * each other, so per-store is the SHIPPED CONTRACT — narrowing it would take a live allowance away
 * from every multi-storefront merchant, and `SAAS-006` forbids the platform destroying what a
 * merchant already has. The owner's ruling (`D-30`) is therefore neither "leave it" nor "narrow
 * it": **the plan says which it sells, and the default is per store**, which is byte-identical to
 * today for every row that exists.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `DEFAULT 'store'` IS THE SAFE DIRECTION AND NOT MERELY THE CONVENIENT ONE.
 * -------------------------------------------------------------------------------------------------
 *
 * For any account holding more than one storefront, a per-store quota is WIDER than a per-account
 * quota of the same number. So an unreadable or absent value resolving to `store`
 * (`App\Support\Saas\QuotaScope::normalise()`) can only ever fail in the direction of leaving a
 * merchant what they already had. The opposite default would mean that a typo in this column, or a
 * plan row imported without it, silently reinterprets a subscription somebody has already paid
 * for — which is the class of defect `J28` and `SAAS-006` both exist to prevent.
 *
 * The column is therefore NOT nullable: a plan that says nothing is indistinguishable from a plan
 * that says "per store", and the product must not have to tell those apart.
 *
 * -------------------------------------------------------------------------------------------------
 * A STRING AND NOT A BOOLEAN.
 * -------------------------------------------------------------------------------------------------
 *
 * `is_account_wide` would be shorter and would read as the negation of itself in half the places it
 * is used ("not account-wide" is not an explanation a merchant can be shown). The two values are
 * named in `QuotaScope`, written to screens through its own labels in both languages, and a third
 * basis — if one is ever sold — is a new value rather than a second boolean.
 *
 * `20` characters: the two values are 5 and 7, and the width is chosen so that a future value needs
 * no second migration against a table every merchant's entitlement is read from.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plans') || Schema::hasColumn('plans', 'quota_scope')) {
            return;
        }

        Schema::table('plans', function (Blueprint $table) {
            /* See the header: NOT nullable, and defaulted to the wider of the two bases so that
               every row that already exists keeps exactly the allowance it was sold. */
            $table->string('quota_scope', 20)->default('store')->after('max_users');
        });
    }

    public function down(): void
    {
        /*
         * INTENTIONALLY EMPTY, and this is the project's standing rule rather than laziness.
         *
         * CLAUDE.md §1 records two Gate F drafts that dropped a column *because* it existed, and a
         * rollback that destroyed 45 `cost_price` values. Dropping this column would silently
         * return every account-scoped plan to the per-store basis — i.e. widen a quota the operator
         * had deliberately narrowed — with nothing recording that it had happened.
         */
    }
};
