<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-1401` / `PRICE-007` -- `order_coupon_details.applied_discount_amount`: THE DISCOUNT THE
 * SERVER ACTUALLY TOOK OFF, AS DISTINCT FROM THE ONE THE COUPON WAS CONFIGURED WITH.
 * =================================================================================================
 *
 * OWNER AUTHORISATION, 2026-12-04: *"Financial records and payable-total reconciliation must use
 * the actual applied monetary discount, not the coupon's configured value (a 20%-off coupon on a
 * 50-unit order is a 10-unit discount, and a fixed-amount coupon larger than the subtotal is
 * capped). Preserve historical rows and backward-compatible API semantics -- do not silently
 * rewrite historical order values."*
 *
 * `PRICE-007`, recovered and previously untracked: *الحساب النهائي على الخادم وحفظ تفاصيل السعر
 * الأصلي في الطلب* -- "final calculation on the server; **store the original price detail in the
 * order**". This column is the first piece of that detail the refund arithmetic actually needs.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A NEW COLUMN AND NOT ONE OF THE THREE THAT ALREADY LOOK LIKE IT
 * -------------------------------------------------------------------------------------------------
 *   - `coupon_discount_number` is the coupon's CONFIGURED value, copied from `coupons.discount_amount`
 *     by `CouponRedemptionRecorder`. It is 7.00 for a 7.00 flat coupon whatever the basket did, and
 *     `10` for a 10% coupon -- a RATE, not money. `Order::returnedAmountOf()` and
 *     `Order::performProductReturn()` both deduct it from a refund, which is the defect.
 *   - `coupon_discount_amount` is nearly right and cannot be trusted at the point of use.
 *     `GAP-413` records that `PaymentService`'s web writer still takes it, guarded, **from the
 *     request** on the branch where no `coupon_code` is posted. A money ceiling must not read a
 *     column a caller can write, and `Order::returnedAmountOf()`'s own docblock makes exactly that
 *     argument for the column it reads today ("If a door ever writes this table from request
 *     input, (2) is the one that goes").
 *   - `orders.coupon_price` is server-written but records the configured number
 *     (`GAP-1401`'s measurement: `final_price` 100.00, `coupon_price` 7.00, nothing subtracted).
 *
 * -------------------------------------------------------------------------------------------------
 * COLUMN SHAPE: NULLABLE `double`, NO DEFAULT, AND THE NULL IS THE LOAD-BEARING PART
 * -------------------------------------------------------------------------------------------------
 * NULL means **"this writer did not establish what was applied"**, which is the honest reading for
 * every row written before this migration and for every writer this change does not reach. The
 * reader (`App\Support\Commerce\AppliedCouponDiscount`) treats NULL as *no cap* and leaves the
 * existing arithmetic byte-for-byte unchanged, so **no historical row changes meaning and no
 * historical figure is rewritten** -- the owner's second clause, expressed in DDL rather than in
 * prose. A `0` default would have claimed "nothing was applied" for 100% of existing rows and
 * silently raised every historical refund ceiling, which is the fabrication the authorisation
 * forbids.
 *
 * `double` rather than `decimal`: `float()` emits a MySQL `double` here (CLAUDE.md, measured --
 * `2500000.49` round-trips exactly) and every money column on this table is already one, so this
 * matches the table it joins rather than introducing a second numeric basis into one row.
 *
 * ADDITIVE AND NON-DESTRUCTIVE. No row is read or rewritten; no existing query result changes; no
 * API response gains a key (`OrderCouponDetail` is never serialised whole -- `Order::order_detail()`
 * and `Order::OrderList()` build `coupon_info` from named columns). `down()` is a DOCUMENTED NO-OP
 * and drops nothing: see its own docblock below.
 *
 * NOT RUN AGAINST PRODUCTION BY THIS WORK: prepared and tested only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_coupon_details')) {
            return;
        }

        if (! Schema::hasColumn('order_coupon_details', 'applied_discount_amount')) {
            Schema::table('order_coupon_details', function (Blueprint $table) {
                // No ->default(): see "THE NULL IS THE LOAD-BEARING PART" above.
                $table->float('applied_discount_amount')->nullable()->after('coupon_discount_amount');
            });
        }
    }

    /**
     * A DOCUMENTED NO-OP, WHICH IS THIS TABLE FAMILY'S CONVENTION AND NOT AN OVERSIGHT.
     *
     * The first draft dropped the column BECAUSE it existed. `CLAUDE.md` §1 records that exact
     * shape: two GATE F drafts did it and a rollback against a restored copy of production
     * destroyed all 45 `products.cost_price` values and both `delivery_boys` commission columns.
     * Here the loss would be silent rather than visible -- the column holds a server-derived
     * figure established once at checkout, which NOTHING reconstructs (that is the whole argument
     * of "WHY A NEW COLUMN" above), and `AppliedCouponDiscount::capFor()` reads a missing figure
     * as *"no cap"*, so every order written since this migration would quietly go back to having
     * the coupon's CONFIGURED value deducted from its refund.
     *
     * `add_name_normalised_to_products_table`, `add_product_name_snapshot_to_carts_table` and
     * `add_referral_columns_to_customers_table` are all no-ops for the same reason. `up()` is
     * already idempotent, so a rollback-and-re-migrate is a no-op in both directions. Drop the
     * column by hand, on purpose, with a backup, or not at all.
     *
     * Asserted rather than merely written down, by
     * `AppliedCouponDiscountCapTest::test_the_migrations_rollback_keeps_the_column_and_its_values`.
     */
    public function down(): void
    {
        // Intentionally empty. See the docblock above.
    }
};
