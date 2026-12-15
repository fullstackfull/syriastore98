<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;

/**
 * `P04-CH-01` OBLIGATION 3 — `كشف التعارضات`, CONFLICT DETECTION ACROSS THE CHANNEL BOUNDARY.
 * =================================================================================================
 *
 * WHAT THE OWNER ASKED FOR, QUOTED FROM SOURCE. `DECISION-ID-REGISTER.md` §04-G
 * (`CHAN-001`…`CHAN-004`, family-level only — 5 bullets against 4 ids, so no per-id pairing is
 * derivable) lists five obligations. The third is three words:
 *
 *     - كشف التعارضات.
 *
 * Conflict detection. The fifth is `عزل التكاملات غير الجاهزة حتى لا توقف المتجر` — isolate
 * integrations that are not ready so they do not stop the store. Those two are the pair taken here,
 * because each is a property of integrations that ALREADY EXIST and so needs no new owner decision;
 * the other three (per-channel catalogue rules, governed two-way sync with data ownership, external
 * import without duplication) are each a programme and remain the phase's to scope.
 *
 * DETECTION, NOT RESOLUTION — THE OBLIGATION'S OWN WORD, AND THE RIGHT BOUNDARY. Every conflict
 * below is a state where two systems disagree about one order, and in every case the repair is a
 * money or logistics action: cancelling a dispatched parcel, recovering goods already in transit,
 * re-pricing a COD amount, telling a courier to return a shipment. This class is READ-ONLY and
 * `ChannelOrderConflictsTest::test_the_detector_performs_no_write` asserts it by listening to the
 * connection — the same discipline `SettlementEntitlementReconciliation` carries, for the same
 * reason: a reporter that repairs is a reporter nobody dares run.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THESE THREE AND NOT A SCHEMA FULL OF THEM
 * -------------------------------------------------------------------------------------------------
 *
 * Each is a state the SHIPPED code can actually reach, traced to the line that reaches it, rather
 * than a conflict a channel integration might have in the abstract. The Zid integration is the one
 * channel in this repository that imports external orders and dispatches them onward, so it is the
 * one with a boundary to disagree across.
 *
 *   C1  DISPATCHED, THEN THE CHANNEL CANCELLED — the money one, and the reason this class exists.
 *       `ZidProcessEvents::saveOrder()` updates an existing row from every later Zid payload and
 *       deliberately preserves `parcel_status` (its own comment says so). `sendPendingOrders()`
 *       selects `parcel_status = 'pending'` ONLY. So the cancelled-status refusal inside
 *       `sendOrder()` can never fire for a parcel that is already `sent`: a cancellation arriving
 *       after dispatch is written to `status_code` and read by nothing. Goods keep moving, and on an
 *       unpaid Zid order `sendOrder()` sets `cod_amount2` to the order total — so they move COD, for
 *       an order the channel says is dead.
 *   C2  BELIEVED SENT, WITH NO TRACKING REFERENCE. The 409 branch of `sendOrder()` sets
 *       `parcel_status = 'sent'` with `parcel_error = 'الطرد موجود مسبقاً'` and writes NO
 *       `parcel_tracking`. It is right that the parcel exists and leaves the row unreconcilable: we
 *       believe something was dispatched and hold no reference to ask the courier about it.
 *   C3  DISPATCHED FOR A CHANNEL STORE THAT IS NO LONGER CONNECTED. `sendOrder()` refuses and marks
 *       FAILED when `zid_stores` holds no row — but only BEFORE dispatch. Disconnecting afterwards
 *       leaves a `sent` parcel whose credentials are gone, so nobody can reconcile or cancel it.
 *       An order that has NOT been dispatched is deliberately not reported: that case is already
 *       handled and explained in `parcel_error`, and repeating it here would train the reader to
 *       skip C3.
 *
 * THE DEAD-STATUS VOCABULARY IS SHARED WITH THE DISPATCHER AND HELD BY A TEST, not by a comment
 * asking the next reader to remember. `ZidProcessEvents::sendOrder()` refuses to create a parcel for
 * these statuses; this class reports a parcel that already exists for one. A detector that knew a
 * narrower list than the dispatcher would report fewer conflicts than the dispatcher can create, so
 * `ChannelOrderConflictsTest::test_the_detectors_dead_status_list_matches_the_dispatchers` reads the
 * dispatcher's own `in_array` and compares — the pattern
 * `SettlementEntitlementReconciliation::normalisedSettlementSql()` uses for its SQL/PHP pair.
 *
 * NO TENANT PREDICATE, AND THAT IS NOT AN OVERSIGHT. `zid_orders.store_id` is **Zid's own store id**,
 * not a StoreSyria `stores.id`; `zid_stores` links it to a Delivery Syria merchant account rather
 * than to a tenant, so there is no column here to write an ownership predicate against. The same
 * reading is already recorded in `routes/web.php` at the two `/zid/{storeId}/...` routes, which are
 * limited to the platform operator for exactly this reason (P1-SEC-18 F7). **Any surface built on
 * this class must therefore be operator-only.** It is not a merchant report and must not become one
 * without a column that ties a Zid store to a tenant.
 *
 * RAW `select()` ON AN INJECTED CONNECTION, like the finance reconciler: no model exists for these
 * tables, `app/Models/` carries a census that every new model must edit (CLAUDE.md §1), and a model
 * would buy nothing here because there is no tenant scope to inherit and no caching worth having on
 * a reconciliation read.
 */
final class ChannelOrderConflicts
{
    /**
     * The channel statuses that mean the order is dead.
     *
     * MUST EQUAL `ZidProcessEvents::sendOrder()`'s own `in_array` list, which refuses to create a
     * parcel for any of them. Asserted against that source by
     * `ChannelOrderConflictsTest::test_the_detectors_dead_status_list_matches_the_dispatchers`, so
     * the pair cannot drift silently in either direction.
     */
    public const DEAD_CHANNEL_STATUSES = ['cancelled', 'canceled', 'refunded', 'voided', 'failed', 'expired'];

    /** How many example rows a finding carries. Enough to act on, not a data dump in a log. */
    private const SAMPLE_LIMIT = 20;

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * @return array<int, array{code: string, title: string, detail: array<string, mixed>}>
     *         One entry per conflict class PRESENT. An empty array means the channel reconciles.
     */
    public function items(): array
    {
        if (! $this->db->getSchemaBuilder()->hasTable('zid_orders')) {
            // The Zid tables are GATE F tables: absent from an environment that never ran those
            // migrations. Nothing to reconcile is not a conflict.
            return [];
        }

        return array_values(array_filter([
            $this->dispatchedThenCancelled(),
            $this->sentWithoutTracking(),
            $this->dispatchedForDisconnectedStore(),
        ]));
    }

    /**
     * C1 — a parcel is moving for an order the channel has since killed.
     *
     * `parcel_status` is compared against `'sent'` rather than `<> 'pending'` deliberately:
     * `'failed'` means the dispatcher refused, which is the correct outcome and not a conflict.
     */
    private function dispatchedThenCancelled(): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::DEAD_CHANNEL_STATUSES), '?'));

        $rows = $this->db->select(
            "SELECT id, zid_order_id, store_id, status_code, parcel_status, parcel_tracking,
                    total, payment_method, updated_at
               FROM zid_orders
              WHERE parcel_status = 'sent'
                AND LOWER(TRIM(COALESCE(status_code, ''))) IN ({$placeholders})
              ORDER BY id",
            self::DEAD_CHANNEL_STATUSES
        );

        return $this->item(
            'C1',
            'A parcel was dispatched for an order the channel has since cancelled, refunded or voided',
            $rows,
            ['why' => 'sendPendingOrders() selects only `pending`, so the cancelled-status refusal in '
                . 'sendOrder() cannot fire once a parcel is `sent`. On an unpaid order the parcel '
                . 'carries the order total as COD.',
                'resolution_is_not_ours' => 'cancelling a dispatched parcel or recovering goods in '
                . 'transit is a logistics action and the owner\'s']
        );
    }

    /**
     * C2 — we believe a parcel exists and hold no reference to it.
     *
     * An empty string counts as absent as well as NULL: the 409 branch writes no tracking at all,
     * but a provider that answered with an empty field would be the same unreconcilable state, and
     * a detector keyed on NULL alone would miss it.
     */
    private function sentWithoutTracking(): ?array
    {
        $rows = $this->db->select(
            "SELECT id, zid_order_id, store_id, status_code, parcel_status, parcel_error, updated_at
               FROM zid_orders
              WHERE parcel_status = 'sent'
                AND COALESCE(TRIM(parcel_tracking), '') = ''
              ORDER BY id"
        );

        return $this->item(
            'C2',
            'A parcel is recorded as sent with no tracking reference, so it cannot be reconciled with the courier',
            $rows,
            ['why' => 'the 409 branch of sendOrder() records `sent` from the provider\'s own '
                . '"already exists" answer and writes no tracking number']
        );
    }

    /** C3 — dispatched, and then the channel store was disconnected. */
    private function dispatchedForDisconnectedStore(): ?array
    {
        if (! $this->db->getSchemaBuilder()->hasTable('zid_stores')) {
            return null;
        }

        $rows = $this->db->select(
            "SELECT o.id, o.zid_order_id, o.store_id, o.status_code, o.parcel_status,
                    o.parcel_tracking, o.updated_at
               FROM zid_orders o
               LEFT JOIN zid_stores s ON s.store_id = o.store_id
              WHERE o.parcel_status = 'sent'
                AND s.store_id IS NULL
              ORDER BY o.id"
        );

        return $this->item(
            'C3',
            'A parcel was dispatched for a channel store that is no longer connected',
            $rows,
            ['why' => 'sendOrder() refuses and marks FAILED when zid_stores has no row, but only '
                . 'before dispatch; a store disconnected afterwards leaves a sent parcel whose '
                . 'credentials are gone',
                'not_reported' => 'an order that was never dispatched is already handled by '
                . 'sendOrder() with a stated reason in parcel_error']
        );
    }

    /**
     * @param  array<int, object>  $rows
     * @param  array<string, mixed>  $extra
     * @return array{code: string, title: string, detail: array<string, mixed>}|null
     */
    private function item(string $code, string $title, array $rows, array $extra = []): ?array
    {
        if ($rows === []) {
            return null;
        }

        return [
            'code' => $code,
            'title' => $title,
            'detail' => array_merge([
                'total' => count($rows),
                'sample' => array_slice(array_map(static fn ($r) => (array) $r, $rows), 0, self::SAMPLE_LIMIT),
                'truncated' => count($rows) > self::SAMPLE_LIMIT,
            ], $extra),
        ];
    }
}
