<?php

namespace Tests\Feature\Commerce;

use App\Support\Channels\ChannelOrderConflicts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 3 — `كشف التعارضات`, CONFLICT DETECTION.
 * =================================================================================================
 *
 * WHAT THE OWNER ASKED FOR, READ FROM SOURCE RATHER THAN FROM THE ROW'S SUMMARY.
 * `DECISION-ID-REGISTER.md` §04-G (`CHAN-001`…`CHAN-004`, family-level) lists five obligations
 * verbatim. The third is one word long:
 *
 *     - كشف التعارضات.            "conflict detection"
 *
 *  and the fifth is `عزل التكاملات غير الجاهزة حتى لا توقف المتجر` — isolating integrations that
 * are not ready so they do not stop the store. Those two are the pair this slice takes, because
 * both are properties of integrations that ALREADY EXIST and so need no new owner decision; the
 * other three (per-channel catalogue rules, governed two-way sync, external import without
 * duplication) are each a programme and remain the phase's to scope.
 *
 * DETECTION, NOT RESOLUTION, AND THE DISTINCTION IS THE OWNER'S NOT MINE. The obligation says
 * *detect*. Every conflict below is a state where two systems disagree about the same order, and in
 * each case the repair is a money or logistics action — cancelling a dispatched parcel, re-pricing a
 * COD amount, telling a courier to return goods. `ChannelOrderConflicts` is therefore READ-ONLY and
 * asserted to be so by `test_the_detector_performs_no_write`, the same discipline
 * `SettlementEntitlementReconciliation` carries for the finance reconciler.
 *
 * WHY THESE THREE CONFLICTS AND NOT A SCHEMA FULL OF THEM. Each is a state the SHIPPED code can
 * actually produce, traced to the line that produces it, rather than a conflict a channel
 * integration might have in the abstract:
 *
 *   C1 DISPATCHED THEN CANCELLED. `ZidProcessEvents::saveOrder()` updates an existing row from each
 *      later Zid payload — deliberately preserving `parcel_status`, as its own comment says. So a
 *      cancellation that arrives AFTER dispatch is written to `status_code` and nothing reads it
 *      again: `sendPendingOrders()` only ever selects `parcel_status = 'pending'`, so once a parcel
 *      is `sent` the cancelled-status refusal in `sendOrder()` can never fire for it. Goods keep
 *      moving, and on an unpaid Zid order they move COD, for an order the channel says is dead.
 *      **This is the money conflict and it is why the slice exists.**
 *   C2 SENT WITH NO TRACKING REFERENCE. The 409 branch of `sendOrder()` sets `parcel_status = 'sent'`
 *      with `parcel_error = 'الطرد موجود مسبقاً'` and writes NO `parcel_tracking`. That is correct
 *      about the parcel existing and leaves the row unreconcilable with the courier: we believe a
 *      parcel was dispatched and hold no reference to ask about it.
 *   C3 DISPATCHED FOR A STORE NO LONGER CONNECTED. `sendOrder()` refuses and marks FAILED when
 *      `zid_stores` has no row — but only before dispatch. Disconnecting afterwards leaves a `sent`
 *      parcel whose credentials are gone, so nobody can reconcile or cancel it.
 *
 * EVERY CASE HAS A NEGATIVE CONTROL BESIDE IT. A detector that always fires is worth nothing, which
 * is the lesson `SettlementEntitlementReconciliation`'s own "consistent store reports nothing" test
 * exists for, so each conflict is paired with the nearest state that must NOT be reported.
 */
final class ChannelOrderConflictsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function zidOrder(array $overrides = []): int
    {
        $this->seq++;

        return DB::table('zid_orders')->insertGetId(array_replace([
            'zid_order_id' => 9000 + $this->seq,
            'store_id' => 'zid-store-1',
            'customer_name' => 'Customer ' . $this->seq,
            'customer_mobile' => '0991234567',
            'city' => 'دمشق',
            'address' => 'somewhere',
            'total' => 100.0,
            'payment_method' => 'cod',
            'status_code' => 'ready',
            'raw' => '{}',
            'parcel_status' => 'pending',
            'parcel_tracking' => null,
            'parcel_error' => null,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function connectStore(string $storeId = 'zid-store-1'): void
    {
        DB::table('zid_stores')->insert([
            'store_id' => $storeId,
            'authorization' => 'x',
            'access_token' => 'y',
            'ds_secret' => 'z',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, array<string, mixed>> code => detail */
    private function conflicts(): array
    {
        $out = [];
        foreach ((new ChannelOrderConflicts(DB::connection()))->items() as $item) {
            $out[$item['code']] = $item;
        }

        return $out;
    }

    // ---------------------------------------------------------------- the negative control

    public function test_a_channel_whose_orders_all_reconcile_reports_nothing(): void
    {
        $this->connectStore();
        $this->zidOrder(['parcel_status' => 'sent', 'parcel_tracking' => 'DS-1', 'status_code' => 'ready']);
        $this->zidOrder(['parcel_status' => 'pending', 'status_code' => 'cancelled']);   // not yet dispatched
        $this->zidOrder(['parcel_status' => 'failed', 'status_code' => 'cancelled']);    // refused, correctly

        $this->assertSame(
            [],
            (new ChannelOrderConflicts(DB::connection()))->items(),
            'The detector fired on a channel that reconciles. A detector that always fires trains its '
            . 'reader to ignore it, so this case guards every positive control below.'
        );
    }

    public function test_an_empty_channel_reports_nothing_rather_than_raising(): void
    {
        $this->assertSame([], (new ChannelOrderConflicts(DB::connection()))->items());
    }

    // ---------------------------------------------------------------- C1

    public function test_a_parcel_already_dispatched_for_an_order_the_channel_cancelled_is_reported(): void
    {
        $this->connectStore();
        $id = $this->zidOrder([
            'parcel_status' => 'sent',
            'parcel_tracking' => 'DS-7',
            'status_code' => 'cancelled',
            'total' => 250.0,
        ]);

        $conflicts = $this->conflicts();

        $this->assertArrayHasKey(
            'C1',
            $conflicts,
            'A parcel is moving for an order Zid reports cancelled and nothing reported it. '
            . '`sendPendingOrders()` only selects `pending`, so the cancelled-status refusal in '
            . '`sendOrder()` can never fire once a parcel is `sent`.'
        );
        $this->assertSame(1, $conflicts['C1']['detail']['total']);
        $this->assertSame($id, (int) $conflicts['C1']['detail']['sample'][0]['id']);
        $this->assertSame(
            'cancelled',
            $conflicts['C1']['detail']['sample'][0]['status_code'],
            'the reported row must carry the channel status, or a reader cannot tell what disagreed'
        );
    }

    /**
     * EVERY SPELLING THE SHIPPED REFUSAL KNOWS, and the list is read from the code rather than
     * written from memory: `ZidProcessEvents::sendOrder()` refuses
     * `['cancelled', 'canceled', 'refunded', 'voided', 'failed', 'expired']`. A detector that knew a
     * narrower set than the dispatcher would report fewer conflicts than the dispatcher can create.
     */
    public function test_every_dead_status_the_dispatcher_refuses_is_also_detected_after_dispatch(): void
    {
        $this->connectStore();

        foreach (ChannelOrderConflicts::DEAD_CHANNEL_STATUSES as $status) {
            $this->zidOrder(['parcel_status' => 'sent', 'parcel_tracking' => 'DS-' . $status, 'status_code' => $status]);
        }

        $conflicts = $this->conflicts();

        $this->assertSame(
            count(ChannelOrderConflicts::DEAD_CHANNEL_STATUSES),
            $conflicts['C1']['detail']['total'] ?? 0,
            'the detector knows a narrower vocabulary than the dispatcher, so it reports fewer '
            . 'conflicts than the dispatcher can create'
        );
    }

    /**
     * THE VOCABULARY IS HELD TOGETHER BY A TEST, NOT BY A COMMENT ASKING YOU TO REMEMBER — the
     * pattern `SettlementEntitlementReconciliation` uses for its SQL/PHP normalisation pair. If
     * `ZidProcessEvents` gains a status, this fails rather than the detector going quietly stale.
     */
    public function test_the_detectors_dead_status_list_matches_the_dispatchers(): void
    {
        $source = (string) file_get_contents(base_path('app/Console/Commands/ZidProcessEvents.php'));

        $this->assertSame(
            1,
            preg_match("/in_array\\(\\\$order->status_code, \\[([^\\]]+)\\]/", $source, $m),
            'the dispatcher\'s refusal list could not be found, so this pairing is not being checked'
        );

        preg_match_all("/'([a-z]+)'/", $m[1], $found);
        sort($found[1]);
        $mine = ChannelOrderConflicts::DEAD_CHANNEL_STATUSES;
        sort($mine);

        $this->assertSame(
            $found[1],
            $mine,
            'The detector and the dispatcher disagree about which channel statuses mean the order is '
            . 'dead. The dispatcher refuses to create a parcel for these; the detector reports a '
            . 'parcel that already exists for one. They must be the same list.'
        );
    }

    public function test_a_dispatched_parcel_for_a_live_order_is_not_a_conflict(): void
    {
        $this->connectStore();
        $this->zidOrder(['parcel_status' => 'sent', 'parcel_tracking' => 'DS-9', 'status_code' => 'in_progress']);

        $this->assertArrayNotHasKey('C1', $this->conflicts());
    }

    // ---------------------------------------------------------------- C2

    public function test_a_parcel_believed_sent_with_no_tracking_reference_is_reported(): void
    {
        $this->connectStore();
        $this->zidOrder([
            'parcel_status' => 'sent',
            'parcel_tracking' => null,
            'parcel_error' => 'الطرد موجود مسبقاً',
        ]);

        $conflicts = $this->conflicts();

        $this->assertArrayHasKey(
            'C2',
            $conflicts,
            'The 409 branch of `sendOrder()` writes `sent` with no tracking number, so the row is '
            . 'unreconcilable with the courier: we believe a parcel exists and hold no reference to '
            . 'ask about it.'
        );
        $this->assertSame(1, $conflicts['C2']['detail']['total']);
    }

    public function test_an_empty_string_tracking_number_is_no_reference_either(): void
    {
        $this->connectStore();
        $this->zidOrder(['parcel_status' => 'sent', 'parcel_tracking' => '']);

        $this->assertArrayHasKey(
            'C2',
            $this->conflicts(),
            'an empty tracking string is not a reference; only NULL was being treated as absent'
        );
    }

    public function test_a_pending_parcel_without_tracking_is_not_a_conflict(): void
    {
        $this->connectStore();
        $this->zidOrder(['parcel_status' => 'pending', 'parcel_tracking' => null]);

        $this->assertArrayNotHasKey(
            'C2',
            $this->conflicts(),
            'a parcel that has not been dispatched is SUPPOSED to have no tracking number'
        );
    }

    // ---------------------------------------------------------------- C3

    public function test_a_dispatched_parcel_whose_channel_store_is_no_longer_connected_is_reported(): void
    {
        // deliberately no connectStore(): the row was dispatched and the store later disconnected
        $this->zidOrder(['parcel_status' => 'sent', 'parcel_tracking' => 'DS-11']);

        $conflicts = $this->conflicts();

        $this->assertArrayHasKey(
            'C3',
            $conflicts,
            'A parcel was dispatched for a channel store that is no longer connected, so its '
            . 'credentials are gone and nobody can reconcile or cancel it.'
        );
        $this->assertSame('zid-store-1', $conflicts['C3']['detail']['sample'][0]['store_id']);
    }

    public function test_an_undispatched_order_for_a_disconnected_store_is_not_this_conflict(): void
    {
        $this->zidOrder(['parcel_status' => 'pending']);

        $this->assertArrayNotHasKey(
            'C3',
            $this->conflicts(),
            '`sendOrder()` already refuses and marks these FAILED with a stated reason, so reporting '
            . 'them here would duplicate a handled case and train the reader to ignore C3'
        );
    }

    // ---------------------------------------------------------------- the read-only property

    public function test_the_detector_performs_no_write(): void
    {
        $this->connectStore();
        $this->zidOrder(['parcel_status' => 'sent', 'status_code' => 'cancelled', 'parcel_tracking' => null]);

        $before = DB::table('zid_orders')->orderBy('id')->get()->toArray();

        $statements = [];
        DB::listen(function ($q) use (&$statements) {
            if (preg_match('/^\s*(insert|update|delete|replace|truncate|alter|drop)\b/i', $q->sql)) {
                $statements[] = $q->sql;
            }
        });

        (new ChannelOrderConflicts(DB::connection()))->items();

        $this->assertSame(
            [],
            $statements,
            'The conflict detector issued a write. It exists to REPORT a disagreement between two '
            . 'systems; resolving one is a money or logistics action and the owner\'s.'
        );
        $this->assertEquals($before, DB::table('zid_orders')->orderBy('id')->get()->toArray());
    }

    public function test_one_order_can_carry_more_than_one_conflict_and_each_is_reported(): void
    {
        // dispatched, cancelled, no tracking, and the store disconnected: all three at once
        $this->zidOrder([
            'parcel_status' => 'sent',
            'status_code' => 'cancelled',
            'parcel_tracking' => null,
        ]);

        $conflicts = $this->conflicts();

        $this->assertSame(
            ['C1', 'C2', 'C3'],
            array_keys($conflicts),
            'The conflicts are independent questions about the same row and must not shadow each '
            . 'other -- a reader fixing the cancellation still needs to know there is no tracking '
            . 'reference and no connected store.'
        );
    }
}
