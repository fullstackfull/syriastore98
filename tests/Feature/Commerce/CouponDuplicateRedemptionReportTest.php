<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `P04-P2-02` — THE READ THAT HAS TO HAPPEN BEFORE THE UNIQUE INDEX CAN.
 * =================================================================================================
 *
 * `App\Console\Commands\CouponDuplicateRedemptionReport` is the instrument an operator runs against
 * a production replica so that the repair of duplicate coupon redemptions is a decision taken with
 * the groups in front of them rather than a query written under deployment pressure. **The
 * migration that would add `UNIQUE (coupon_id, order_id)` is deliberately absent** — it fails
 * outright on a table that already holds a duplicate, nobody knows whether production holds one
 * because nothing has ever grouped them, and deciding which of two rows for one order is the real
 * redemption is a decision about a customer's money that the owner has reserved.
 *
 * SO THE THING THIS FILE MOST HAS TO HOLD IS THAT THE INSTRUMENT IS AN INSTRUMENT. A report that
 * acquired a `--fix` flag, or an `insert` in a helper, would be a production write path reached by a
 * command whose name says it only reads. That is asserted structurally and in both directions: the
 * command's own source carries no write, and it leaves a seeded table byte-for-byte as it found it.
 */
final class CouponDuplicateRedemptionReportTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private function codeOnly(string $body): string
    {
        $out = '';

        foreach (token_get_all('<?php ' . $body) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /**
     * One coupon, one order, and two `user_coupons` rows for it — the group the index would refuse.
     *
     * Written RAW, which is both what the race leaves behind and what the command reads. An Eloquent
     * write here would be a different shape from the thing being reported.
     */
    private function seedDuplicate(int $storeId, int $limit = 100, int $limitUser = 100): array
    {
        $couponId = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => 'DUP', 'coupon_code' => 'DUP-' . strtoupper(substr(uniqid(), -6)),
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => $limit, 'coupon_limit_user' => $limitUser,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $storeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'DUPORD-' . strtoupper(substr(uniqid(), -6)),
            'customer_id' => 0, 'store_id' => $storeId,
            'final_price' => 100, 'coupon_price' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([733, 9267] as $amount) {
            DB::table('user_coupons')->insert([
                'user_id' => null, 'coupon_id' => $couponId, 'amount' => $amount / 100,
                'order_id' => $orderId, 'date_used' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$couponId, $orderId];
    }

    public function test_it_names_the_duplicate_group_with_its_store_order_and_amounts(): void
    {
        [, $store] = $this->makeTenant();
        [$couponId, $orderId] = $this->seedDuplicate($store->id);

        $json = $this->reportJson();

        $this->assertSame(1, $json['summary']['duplicate_user_coupon_groups'],
            'the command did not group the two rows written for one (coupon, order)');

        $group = $json['duplicate_user_coupons'][0];

        $this->assertSame($store->id, $group['store_id'], 'the group did not name the store it belongs to');
        $this->assertSame($couponId, $group['coupon_id']);
        $this->assertSame($orderId, $group['order_id']);
        $this->assertSame(2, $group['row_count']);

        /*
         * EXACT MINOR UNITS: 733 + 9267 = 10000, i.e. 7.33 + 92.67 = 100.00. These columns are
         * `$table->float()`, which emits a MySQL `double`, so the figures round-trip exactly and a
         * report that renders them wrong is reporting the wrong money, not a rounding artefact.
         */
        $this->assertSame('100.00', $group['amount_total'],
            'the group\'s amounts do not add up to the money the duplicate rows actually hold');
        $this->assertSame(['7.33', '92.67'], array_column($group['rows'], 'amount'));
    }

    public function test_it_reports_a_cap_overrun_that_has_no_duplicate_row_at_all(): void
    {
        [, $store] = $this->makeTenant();

        $couponId = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => 'OVER', 'coupon_code' => 'OVER-' . strtoupper(substr(uniqid(), -6)),
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 1, 'coupon_limit_user' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * THREE SHOPPERS, THREE ORDERS, THREE ROWS AND NO DUPLICATE GROUP. This is what the race
         * actually costs and it is why [C] and [D] exist separately from [A] and [B]: a cap can be
         * overspent without a single row the unique index would have refused.
         */
        foreach ([201, 202, 203] as $i) {
            $orderId = (int) DB::table('orders')->insertGetId([
                'product_order_id' => 'OVR-' . $i, 'customer_id' => 0, 'store_id' => $store->id,
                'final_price' => 100, 'coupon_price' => 10, 'created_at' => now(), 'updated_at' => now(),
            ]);

            DB::table('user_coupons')->insert([
                'user_id' => null, 'coupon_id' => $couponId, 'amount' => 10,
                'order_id' => $orderId, 'date_used' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $json = $this->reportJson();

        $this->assertSame(0, $json['summary']['duplicate_user_coupon_groups'],
            'there is no duplicate group here, so reporting one means the grouping is wrong');
        $this->assertSame(1, $json['summary']['total_cap_overruns'],
            'a coupon redeemed three times against a limit of one was not reported');

        $overrun = $json['total_cap_overruns'][0];

        $this->assertSame(1, $overrun['coupon_limit']);
        $this->assertSame(3, $overrun['redemptions']);
        $this->assertSame(2, $overrun['over_by']);
        $this->assertCount(3, $overrun['order_ids'],
            'the overrun did not name the orders an operator has to decide about');
    }

    public function test_the_store_filter_excludes_another_tenants_duplicate(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->seedDuplicate($storeA->id);
        $this->seedDuplicate($storeB->id);

        $this->assertSame(2, $this->reportJson()['summary']['duplicate_user_coupon_groups'],
            'both tenants\' groups should be visible with no filter');

        $filtered = $this->reportJson(['--store' => $storeA->id]);

        $this->assertSame(1, $filtered['summary']['duplicate_user_coupon_groups'],
            'the store filter did not narrow the report to one tenant');
        $this->assertSame($storeA->id, $filtered['duplicate_user_coupons'][0]['store_id'],
            'the store filter returned the wrong tenant\'s group');
    }

    public function test_it_says_plainly_when_nothing_blocks_the_index(): void
    {
        [, $store] = $this->makeTenant();
        $this->seedDuplicate($store->id, 100, 100);

        DB::table('user_coupons')->delete();

        $this->artisan('coupon:duplicate-redemptions')
            ->expectsOutputToContain('No duplicate group blocks UNIQUE (coupon_id, order_id)')
            ->expectsOutputToContain('deliberately absent')
            ->assertExitCode(0);
    }

    public function test_it_warns_when_a_group_would_make_the_migration_fail(): void
    {
        [, $store] = $this->makeTenant();
        $this->seedDuplicate($store->id);

        $this->artisan('coupon:duplicate-redemptions')
            ->expectsOutputToContain('would make ADD UNIQUE fail')
            ->assertExitCode(0);
    }

    /**
     * THE INSTRUMENT IS READ-ONLY, ASSERTED ON ITS SOURCE RATHER THAN ON ITS DOCBLOCK.
     *
     * A sentence promising "no write path" is worth nothing once somebody adds a `--fix`. The safe
     * set here is enumerated the way this project has learned to: the builder verbs that WRITE are
     * named, and the whole file is refused if any appears, rather than hunting for one spelling of
     * a repair.
     */
    public function test_the_command_contains_no_write_of_any_kind(): void
    {
        $file = 'app/Console/Commands/CouponDuplicateRedemptionReport.php';
        $source = $this->codeOnly(file_get_contents(base_path($file)));

        foreach ([
            '->insert(', '->insertGetId(', '->insertOrIgnore(', '->update(', '->updateOrInsert(',
            '->delete(', '->truncate(', '->increment(', '->decrement(', '->upsert(',
            'DB::statement(', 'DB::unprepared(', 'DB::insert(', 'DB::update(', 'DB::delete(',
            'Schema::', '->save(', '->forceFill(', '->forceDelete(',
        ] as $write) {
            $this->assertStringNotContainsString($write, $source,
                "{$file} now contains `{$write}` — a report an operator runs against production "
                . 'must not be able to write, and its own docblock says the repair is the owner\'s');
        }
    }

    /**
     * AND READ-ONLY IS MEASURED AS WELL AS SCANNED: the seeded tables are identical afterwards.
     *
     * The scan above cannot see a write reached through something it does not name; this case cannot
     * see a write that happens to be idempotent. Neither is sufficient alone, which is why both are
     * here.
     */
    public function test_running_the_report_changes_no_row(): void
    {
        [, $store] = $this->makeTenant();
        $this->seedDuplicate($store->id);

        $before = [
            'user_coupons' => DB::table('user_coupons')->orderBy('id')->get()->toArray(),
            'order_coupon_details' => DB::table('order_coupon_details')->orderBy('id')->get()->toArray(),
            'coupons' => DB::table('coupons')->orderBy('id')->get()->toArray(),
            'orders' => DB::table('orders')->orderBy('id')->get()->toArray(),
        ];

        $this->reportJson();

        foreach ($before as $table => $rows) {
            $this->assertEquals($rows, DB::table($table)->orderBy('id')->get()->toArray(),
                "running the report changed `{$table}`");
        }
    }

    /**
     * THE ABSENT MIGRATION IS ASSERTED ABSENT, so "deliberately absent" cannot quietly become
     * "somebody added it".
     *
     * If a later slice is authorised to add the index, this case fails and names itself — which is
     * the point. It is not a prohibition; it is a tripwire on an owner-reserved decision.
     */
    public function test_premise_no_migration_adds_the_unique_index(): void
    {
        $offenders = [];

        foreach (glob(base_path('database/migrations/*.php')) as $path) {
            $source = $this->codeOnly(file_get_contents($path));

            if (! str_contains($source, 'user_coupons')) {
                continue;
            }

            if (str_contains($source, 'unique(') || str_contains($source, 'ADD UNIQUE')) {
                $offenders[] = basename($path);
            }
        }

        $this->assertSame([], $offenders,
            'a migration now adds a unique index to `user_coupons`. That is the owner-reserved step '
            . 'this report exists to precede: it fails on a table that already holds a duplicate, so '
            . 'the report must be run against production first. Migrations: ' . implode(', ', $offenders));
    }

    /**
     * `Artisan::call()` AND NOT `$this->artisan()`, deliberately.
     *
     * `PendingCommand` defers the run until an expectation resolves it, so `Artisan::output()` is
     * empty at the moment a test reads it -- measured: `json_decode` returned NULL for three cases
     * against a command that was working. The `expectsOutputToContain` cases below do use
     * `$this->artisan()`, which is what it is good at.
     */
    private function reportJson(array $options = []): array
    {
        $exit = \Illuminate\Support\Facades\Artisan::call(
            'coupon:duplicate-redemptions',
            $options + ['--json' => true]
        );

        $this->assertSame(0, $exit, 'the report exited non-zero');

        $output = \Illuminate\Support\Facades\Artisan::output();
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded, "the report did not emit JSON:\n" . $output);

        return $decoded;
    }
}
