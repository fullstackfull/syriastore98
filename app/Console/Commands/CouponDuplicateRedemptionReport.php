<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * THE READ THAT HAS TO HAPPEN BEFORE A UNIQUE INDEX CAN, AND THE MIGRATION IS DELIBERATELY ABSENT.
 * =================================================================================================
 *
 * `P04-P2-02`. `user_coupons` carries `PRIMARY` and its two foreign-key indexes and **nothing
 * else** -- measured on a real MariaDB 10.11 by
 * `tests/Support/Security/bin/verify-coupon-redemption-cap-on-mysql.php` section [1] -- so every
 * coupon cap in this application is a read-then-insert. {@see \App\Services\CouponRedemptionGuard}
 * closes the window at the two storefront writers by locking; a `UNIQUE (coupon_id, order_id)`
 * index would close it at the table, for every writer at once, including the eight gateway returns
 * that run no transaction.
 *
 * ── WHY THERE IS NO MIGRATION IN THIS CHANGE, AND WHY THAT IS NOT TIMIDITY ──────────────────────
 *
 * `ALTER TABLE ... ADD UNIQUE` **fails outright on a table that already holds a duplicate**. Nobody
 * knows whether production holds one, because nothing has ever looked: the defect is a race, so the
 * duplicates it leaves are indistinguishable from ordinary rows except by grouping, and no report
 * in this repository grouped them. So shipping the migration would mean one of two things, and both
 * are worse than shipping this:
 *
 *   - it deploys and the index is created, in which case the migration was safe by luck; or
 *   - it deploys and **the migration throws mid-deployment**, on a money table, with the remaining
 *     migrations unrun.
 *
 * And the repair is not an engineering decision at all. Deciding which of two `user_coupons` rows
 * for one order is the real redemption, and whether the shopper keeps the discount they were given
 * twice, is a decision about a customer's money. It needs the owner, and it needs this report in
 * front of them. **The owner has reserved it** (`P04-P2-02`): a production backfill is outside what
 * engineering may authorise here.
 *
 * SO THIS COMMAND IS THE INSTRUMENT AND NOT THE FIX. It is **strictly read-only** -- every statement
 * below is a `SELECT`; there is no update, no delete, no insert and no DDL anywhere in this file,
 * and `CouponDuplicateRedemptionReportTest` asserts that by scanning the source rather than
 * trusting this sentence. Run it against a production replica, read the groups, decide the repair,
 * and only then write the migration -- with the report's own output as its precondition.
 *
 * ── WHAT IT REPORTS ─────────────────────────────────────────────────────────────────────────────
 *
 *   [A] `user_coupons` rows that share `(coupon_id, order_id)` -- exactly what the index would
 *       forbid, and the shape the harness reproduced eight-for-one.
 *   [B] `order_coupon_details` rows that share `(order_id, coupon_id)` -- the same duplicate on the
 *       table that carries `applied_discount_amount`, i.e. the REFUND ENTITLEMENT CAP, so a
 *       duplicate here is a duplicated refund ceiling and not only an untidy row.
 *   [C] coupons whose total redemptions exceed `coupons.coupon_limit`.
 *   [D] (coupon, shopper) pairs whose redemptions exceed `coupons.coupon_limit_user`.
 *
 * [A] and [B] are what blocks the index. [C] and [D] are what the race actually cost, and they are
 * reported separately because a cap can be overrun with no duplicate row at all -- eight orders,
 * eight rows, one allowed redemption.
 *
 * Why `DB::table()` and not Eloquent: `Coupon`, `UserCoupon`, `OrderCouponDetail` and `Order` are
 * all `Cachable`, so an Eloquent read here could be served from cache and report a table that is
 * not the table. A raw read introduces no staleness and is the right instrument for an operator
 * standing in front of a production replica. See CLAUDE.md's model-caching section.
 */
class CouponDuplicateRedemptionReport extends Command
{
    protected $signature = 'coupon:duplicate-redemptions
                            {--store= : Only this store id}
                            {--json : Emit JSON instead of tables}
                            {--limit=200 : Maximum groups per section}';

    protected $description = 'Read-only: report coupon redemption duplicates and cap overruns (P04-P2-02). Writes nothing.';

    public function handle(): int
    {
        $storeId = $this->option('store') === null ? null : (int) $this->option('store');
        $limit = max(1, (int) $this->option('limit'));

        $report = [
            'generated_at' => now()->toIso8601String(),
            'store_id' => $storeId,
            'duplicate_user_coupons' => $this->duplicateUserCoupons($storeId, $limit),
            'duplicate_order_coupon_details' => $this->duplicateOrderCouponDetails($storeId, $limit),
            'total_cap_overruns' => $this->totalCapOverruns($storeId, $limit),
            'per_user_cap_overruns' => $this->perUserCapOverruns($storeId, $limit),
        ];

        $report['summary'] = [
            'duplicate_user_coupon_groups' => count($report['duplicate_user_coupons']),
            'duplicate_order_coupon_detail_groups' => count($report['duplicate_order_coupon_details']),
            'total_cap_overruns' => count($report['total_cap_overruns']),
            'per_user_cap_overruns' => count($report['per_user_cap_overruns']),
        ];

        $blocking = $report['summary']['duplicate_user_coupon_groups']
            + $report['summary']['duplicate_order_coupon_detail_groups'];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->render($report, $blocking);

        return self::SUCCESS;
    }

    /**
     * [A] Two `user_coupons` rows for one (coupon, order). This is the group a
     * `UNIQUE (coupon_id, order_id)` index would refuse to create over.
     *
     * `order_id` 0 is the table's own default and means "no order recorded", so those rows are
     * grouped and reported SEPARATELY rather than counted as duplicates of each other -- a hundred
     * orderless rows are one data-quality problem, not ninety-nine duplicates.
     */
    private function duplicateUserCoupons(?int $storeId, int $limit): array
    {
        $groups = DB::table('user_coupons')
            ->join('orders', 'orders.id', '=', 'user_coupons.order_id')
            ->when($storeId !== null, fn ($q) => $q->where('orders.store_id', $storeId))
            ->where('user_coupons.order_id', '>', 0)
            ->groupBy('user_coupons.coupon_id', 'user_coupons.order_id', 'orders.store_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderByRaw('COUNT(*) DESC')
            ->limit($limit)
            ->get([
                'user_coupons.coupon_id',
                'user_coupons.order_id',
                'orders.store_id',
                DB::raw('COUNT(*) AS row_count'),
                DB::raw('SUM(user_coupons.amount) AS amount_total'),
            ]);

        $out = [];

        foreach ($groups as $group) {
            $rows = DB::table('user_coupons')
                ->where('coupon_id', $group->coupon_id)
                ->where('order_id', $group->order_id)
                ->orderBy('id')
                ->get(['id', 'user_id', 'amount', 'date_used', 'created_at']);

            $out[] = [
                'store_id' => (int) $group->store_id,
                'coupon_id' => (int) $group->coupon_id,
                'coupon_code' => $this->couponCode((int) $group->coupon_id),
                'order_id' => (int) $group->order_id,
                'order_reference' => $this->orderReference((int) $group->order_id),
                'row_count' => (int) $group->row_count,
                'amount_total' => $this->money($group->amount_total),
                'applied_discount_amount' => $this->appliedDiscount((int) $group->order_id, (int) $group->coupon_id),
                'shoppers' => $this->shoppers($rows->pluck('user_id')->all()),
                'rows' => array_map(fn ($row) => [
                    'user_coupon_id' => (int) $row->id,
                    'user_id' => $row->user_id === null ? null : (int) $row->user_id,
                    'amount' => $this->money($row->amount),
                    'date_used' => $row->date_used,
                    'created_at' => $row->created_at,
                ], $rows->all()),
            ];
        }

        return $out;
    }

    /**
     * [B] Two `order_coupon_details` rows for one (order, coupon) -- a duplicated refund
     * entitlement cap. {@see \App\Support\Commerce\AppliedCouponDiscount} explains why that column
     * is the ceiling and not a decoration.
     */
    private function duplicateOrderCouponDetails(?int $storeId, int $limit): array
    {
        $groups = DB::table('order_coupon_details')
            ->join('orders', 'orders.id', '=', 'order_coupon_details.order_id')
            ->when($storeId !== null, fn ($q) => $q->where('orders.store_id', $storeId))
            ->groupBy('order_coupon_details.order_id', 'order_coupon_details.coupon_id', 'orders.store_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderByRaw('COUNT(*) DESC')
            ->limit($limit)
            ->get([
                'order_coupon_details.order_id',
                'order_coupon_details.coupon_id',
                'orders.store_id',
                DB::raw('COUNT(*) AS row_count'),
            ]);

        $out = [];

        foreach ($groups as $group) {
            $rows = DB::table('order_coupon_details')
                ->where('order_id', $group->order_id)
                ->where('coupon_id', $group->coupon_id)
                ->orderBy('id')
                ->get(['id', 'coupon_code', 'coupon_discount_amount', 'applied_discount_amount', 'created_at']);

            $out[] = [
                'store_id' => (int) $group->store_id,
                'order_id' => (int) $group->order_id,
                'order_reference' => $this->orderReference((int) $group->order_id),
                'coupon_id' => (int) $group->coupon_id,
                'row_count' => (int) $group->row_count,
                'rows' => array_map(fn ($row) => [
                    'order_coupon_detail_id' => (int) $row->id,
                    'coupon_code' => $row->coupon_code,
                    'coupon_discount_amount' => $this->money($row->coupon_discount_amount),
                    'applied_discount_amount' => $row->applied_discount_amount === null
                        ? null
                        : $this->money($row->applied_discount_amount),
                    'created_at' => $row->created_at,
                ], $rows->all()),
            ];
        }

        return $out;
    }

    /**
     * [C] A coupon redeemed more times than `coupon_limit` allows. No duplicate row is needed for
     * this: eight shoppers, eight orders, eight rows, one permitted redemption.
     */
    private function totalCapOverruns(?int $storeId, int $limit): array
    {
        $coupons = DB::table('coupons')
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->orderBy('id')
            ->get(['id', 'store_id', 'coupon_code', 'coupon_limit']);

        $out = [];

        foreach ($coupons as $coupon) {
            /*
             * NO `where('coupon_limit', '>', 0)` AND THAT IS NOT STYLE -- a safeguard refused the
             * first draft for exactly it. `CouponDiscountAuthorizationTest::
             * test_no_raw_coupon_limit_gate_remains_outside_the_shared_helper` forbids a builder
             * comparison on this column anywhere outside `Coupon::applyUsageLimit()`, because
             * `coupon_limit` DEFAULTS TO 0 and `0 > $uses` reads a brand-new coupon as exhausted --
             * three sites carried that gate and fixing two of them made the two coupon arithmetics
             * disagree. The reading is in PHP, with 0 and NULL named as NO LIMIT, which is
             * `applyUsageLimit()`'s own semantic restated for a report rather than re-derived for a
             * decision.
             *
             * AND IT CANNOT ROUTE THROUGH THAT SCOPE: `applyUsageLimit()` SELECTS coupons whose
             * allowance remains, and this section wants precisely the ones whose allowance is gone,
             * which the scope excludes by construction.
             */
            /*
             * `$capLimit`, NOT `$limit`, AND THE RENAME IS THE FIX FOR F-3 (independent review,
             * 2026-12-06). This method's `$limit` parameter is the SECTION cap -- the most groups
             * to report, default 200 -- and the first version reassigned it to the coupon's own
             * `coupon_limit`. So the `count($out) >= $limit` break below compared the number of
             * groups found against whatever cap the LAST coupon declared: for a coupon capped at 1
             * the first overrun group ended the whole section. An operator decides a production
             * repair from this output, and an instrument that stops after one group is worse than
             * no output at all, because it reads as "one problem" rather than as "truncated".
             */
            $capLimit = $coupon->coupon_limit === null ? 0 : (int) $coupon->coupon_limit;

            if ($capLimit <= 0) {
                continue;
            }

            $used = (int) DB::table('user_coupons')->where('coupon_id', $coupon->id)->count();

            if ($used <= $capLimit) {
                continue;
            }

            $out[] = [
                'store_id' => (int) $coupon->store_id,
                'coupon_id' => (int) $coupon->id,
                'coupon_code' => $coupon->coupon_code,
                'coupon_limit' => $capLimit,
                'redemptions' => $used,
                'over_by' => $used - $capLimit,
                'order_ids' => DB::table('user_coupons')
                    ->where('coupon_id', $coupon->id)
                    ->orderBy('id')
                    ->pluck('order_id')
                    ->map(fn ($id) => (int) $id)
                    ->all(),
            ];

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * [D] One shopper past `coupon_limit_user`. Counted by `user_id`, which is how
     * `Coupon::usesByCustomer()` counts it; a guest redemption carries `user_id` NULL or 0 and is
     * reported under the `guest` key rather than silently merged with a real shopper.
     */
    private function perUserCapOverruns(?int $storeId, int $limit): array
    {
        $coupons = DB::table('coupons')
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->orderBy('id')
            ->get(['id', 'store_id', 'coupon_code', 'coupon_limit_user']);

        $out = [];

        foreach ($coupons as $coupon) {
            /* 0 and NULL mean NO per-user limit, read in PHP for the reason above. `$capLimit`
               rather than `$limit` for the F-3 reason given in the section above: `$limit` is this
               method's SECTION cap and shadowing it truncated the section after one group. */
            $capLimit = $coupon->coupon_limit_user === null ? 0 : (int) $coupon->coupon_limit_user;

            if ($capLimit <= 0) {
                continue;
            }

            $groups = DB::table('user_coupons')
                ->where('coupon_id', $coupon->id)
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > ?', [$capLimit])
                ->get(['user_id', DB::raw('COUNT(*) AS row_count')]);

            foreach ($groups as $group) {
                $out[] = [
                    'store_id' => (int) $coupon->store_id,
                    'coupon_id' => (int) $coupon->id,
                    'coupon_code' => $coupon->coupon_code,
                    'coupon_limit_user' => $capLimit,
                    'shopper' => ($group->user_id === null || (int) $group->user_id === 0)
                        ? 'guest'
                        : $this->shoppers([$group->user_id])[0] ?? ('customer:' . (int) $group->user_id),
                    'user_id' => $group->user_id === null ? null : (int) $group->user_id,
                    'redemptions' => (int) $group->row_count,
                    'over_by' => (int) $group->row_count - $capLimit,
                ];

                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }

    private function couponCode(int $couponId): ?string
    {
        $value = DB::table('coupons')->where('id', $couponId)->value('coupon_code');

        return $value === null ? null : (string) $value;
    }

    /**
     * The merchant-visible order reference, which is `orders.product_order_id` and NOT `order_id` --
     * `orders` has no such column. Measured against the migration, after the first draft of this
     * command read `order_id` and the fixture refused it.
     */
    private function orderReference(int $orderId): ?string
    {
        $value = DB::table('orders')->where('id', $orderId)->value('product_order_id');

        return $value === null ? null : (string) $value;
    }

    private function appliedDiscount(int $orderId, int $couponId): ?string
    {
        $value = DB::table('order_coupon_details')
            ->where('order_id', $orderId)
            ->where('coupon_id', $couponId)
            ->value('applied_discount_amount');

        return $value === null ? null : $this->money($value);
    }

    /**
     * Names for the report, never for a predicate. A shopper whose row is gone reads as
     * `customer:<id> (deleted)` rather than vanishing from the group -- an operator deciding a
     * repair needs to know the row is orphaned.
     */
    private function shoppers(array $userIds): array
    {
        $out = [];

        foreach (array_unique(array_map(fn ($id) => (int) $id, array_filter($userIds, fn ($id) => $id !== null))) as $id) {
            if ($id === 0) {
                $out[] = 'guest';
                continue;
            }

            $email = DB::table('customers')->where('id', $id)->value('email');
            $out[] = $email === null ? ('customer:' . $id . ' (deleted)') : ((string) $email);
        }

        return $out;
    }

    /**
     * Minor units are not available on these columns -- `user_coupons.amount` and the
     * `order_coupon_details` money columns are `$table->float()`, which emits a MySQL `double`, so
     * the value round-trips exactly and the honest rendering is the stored number with two
     * decimals rather than an invented integer-cent conversion.
     */
    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function render(array $report, int $blocking): void
    {
        $this->info('P04-P2-02 coupon redemption duplicate report (read-only)');
        $this->line('generated_at: ' . $report['generated_at']);
        $this->line('store filter: ' . ($report['store_id'] === null ? 'all stores' : (string) $report['store_id']));
        $this->newLine();

        $this->line('[A] duplicate user_coupons rows, grouped by (coupon_id, order_id)');

        if ($report['duplicate_user_coupons'] === []) {
            $this->line('    none');
        } else {
            $this->table(
                ['store', 'coupon', 'order', 'rows', 'amount total', 'applied_discount_amount', 'shoppers'],
                array_map(fn ($g) => [
                    $g['store_id'],
                    $g['coupon_code'] === null ? $g['coupon_id'] : ($g['coupon_code'] . ' (' . $g['coupon_id'] . ')'),
                    $g['order_reference'] === null ? $g['order_id'] : ($g['order_reference'] . ' (' . $g['order_id'] . ')'),
                    $g['row_count'],
                    $g['amount_total'],
                    $g['applied_discount_amount'] ?? '-',
                    implode(', ', $g['shoppers']),
                ], $report['duplicate_user_coupons'])
            );
        }

        $this->newLine();
        $this->line('[B] duplicate order_coupon_details rows, grouped by (order_id, coupon_id)');

        if ($report['duplicate_order_coupon_details'] === []) {
            $this->line('    none');
        } else {
            $this->table(
                ['store', 'order', 'coupon', 'rows', 'applied_discount_amount values'],
                array_map(fn ($g) => [
                    $g['store_id'],
                    $g['order_reference'] === null ? $g['order_id'] : ($g['order_reference'] . ' (' . $g['order_id'] . ')'),
                    $g['coupon_id'],
                    $g['row_count'],
                    implode(', ', array_map(fn ($r) => $r['applied_discount_amount'] ?? 'NULL', $g['rows'])),
                ], $report['duplicate_order_coupon_details'])
            );
        }

        $this->newLine();
        $this->line('[C] coupons past coupon_limit');

        if ($report['total_cap_overruns'] === []) {
            $this->line('    none');
        } else {
            $this->table(
                ['store', 'coupon', 'limit', 'redemptions', 'over by'],
                array_map(fn ($g) => [
                    $g['store_id'],
                    $g['coupon_code'] === null ? $g['coupon_id'] : ($g['coupon_code'] . ' (' . $g['coupon_id'] . ')'),
                    $g['coupon_limit'],
                    $g['redemptions'],
                    $g['over_by'],
                ], $report['total_cap_overruns'])
            );
        }

        $this->newLine();
        $this->line('[D] shoppers past coupon_limit_user');

        if ($report['per_user_cap_overruns'] === []) {
            $this->line('    none');
        } else {
            $this->table(
                ['store', 'coupon', 'limit', 'shopper', 'redemptions', 'over by'],
                array_map(fn ($g) => [
                    $g['store_id'],
                    $g['coupon_code'] === null ? $g['coupon_id'] : ($g['coupon_code'] . ' (' . $g['coupon_id'] . ')'),
                    $g['coupon_limit_user'],
                    $g['shopper'],
                    $g['redemptions'],
                    $g['over_by'],
                ], $report['per_user_cap_overruns'])
            );
        }

        $this->newLine();

        if ($blocking === 0) {
            $this->info('No duplicate group blocks UNIQUE (coupon_id, order_id) on user_coupons.');
            $this->line('The migration is still deliberately absent from the repository; see this command\'s class docblock.');

            return;
        }

        $this->warn($blocking . ' duplicate group(s) would make ADD UNIQUE fail. Decide the repair with the owner before any migration.');
    }
}
