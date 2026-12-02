<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * `P04-CH-01` OBLIGATION 4 — «استيراد الطلبات الخارجية دون تكرار.»
 * =================================================================================================
 *
 * *Importing external orders WITHOUT DUPLICATION.* §04-G's fourth bullet, verbatim from
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT ALREADY WORKED, AND WHAT THIS ADDS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `P04-CH-01`'s row calls this the one obligation with real coverage and is right about the Zid
 * path: `ZidProcessEvents::saveNewEvents()` acts only on `zid_events` rows whose `processed_at` is
 * NULL and stamps it afterwards, and `saveOrder()` keys on the EXTERNAL id with a UNIQUE index
 * behind it. **Nothing asserted any of that** — measured 2026-12-02: no test in the repository
 * named the Zid order import outside the OAuth install and the conflict detector.
 *
 * Two things were missing, and this class is the second:
 *
 *   1. the ASSERTIONS. `ZidExternalOrderImportTest` now drives the duplicate path end to end and
 *      asks the ENGINE about the unique index, so a migration that lost it fails a test instead of
 *      quietly turning the guarantee into a lucky branch.
 *   2. the guarantee as a property of the PLATFORM rather than of one integration. A second
 *      importer — Shopify and WooCommerce import catalogue objects today, so the obligation does
 *      not arise for them yet — would otherwise reinvent it, and the obvious reinvention races.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * INSERT AND LET IT FAIL. NEVER READ-THEN-INSERT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `if (! isImported(...)) { insert(...); }` passes every single-process test and races in
 * production: two deliveries handled concurrently both read "absent" and both insert.
 * {@see claim()} therefore INSERTS and reads a unique violation as {@see ALREADY_IMPORTED}. The
 * guarantee is the index named in the migration, which is why this is a table and not a set.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * IT DECIDES NOTHING FOR ZID
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `zid_orders.zid_order_id` has its own UNIQUE index and `saveOrder()` keys on it. Two mechanisms
 * that can disagree about whether an order is new would need a reconciler, which is the parallel
 * engine `ARCH-002` («عدم تكرار محركات ... الطلبات ...») and `EX-002` forbid. So Zid RECORDS here
 * and still DECIDES there, and `ZidExternalOrderImportTest::
 * test_the_ledger_does_not_decide_whether_a_zid_order_is_new` asserts the separation: emptying this
 * table changes nothing about Zid's duplicate handling.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE TENANT IS NULLABLE, AND THE READER REFUSES TO GUESS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The key is `(channel_code, channel_store_id, external_order_id)`. `channel_store_id` is the
 * CHANNEL's own shop identifier — Zid's `varchar`, not a `stores.id` — because an external order id
 * is unique only inside the channel's namespace and `(channel, external_id)` alone would make two
 * shops' order #1 collide.
 *
 * `store_id` is the StoreSyria tenant and may be NULL, because `zid_stores` links a Zid store to a
 * Delivery Syria account rather than to a tenant. **So this class has TWO kinds of reader and the
 * distinction is the control:** {@see isImported()} answers the operator-level question keyed on the
 * channel, and {@see importsForStore()} is the merchant-scoped one and names `store_id` — so a row
 * with no tenant is shown to nobody rather than to everybody. `ChannelOrderConflicts`'s header
 * records the same gap and the same consequence (a surface over untenanted channel rows must be
 * operator-only, P1-SEC-18 F7).
 *
 * That is why this file is a DECLARED exception in
 * `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant`'s
 * channel-keyed form rather than silently satisfying it: `channel_store_id` contains the substring
 * `store_id`, so a census keyed on that substring would have passed this file for the wrong reason.
 */
final class ExternalOrderImport
{
    public const TABLE = 'channel_order_imports';

    public const CLAIMED = 'claimed';

    public const ALREADY_IMPORTED = 'already_imported';

    public const UNAVAILABLE = 'unavailable';

    public const REFUSED_NO_EXTERNAL_ID = 'refused_no_external_id';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function available(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Claim an external order. {@see CLAIMED} the first time, {@see ALREADY_IMPORTED} after that.
     *
     * `$storeId` is the StoreSyria tenant where one is known and NULL where the channel store is
     * not tied to one. It is RECORDED and is not part of the key: the channel's own identifiers are
     * what make an external order unique, and a key that included a nullable column would let the
     * same order be claimed twice — once with a tenant and once without.
     */
    public function claim(
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        ?int $storeId = null
    ): string {
        if (! $this->available()) {
            return self::UNAVAILABLE;
        }

        $channelCode = trim($channelCode);
        $channelStoreId = trim($channelStoreId);
        $externalOrderId = trim($externalOrderId);

        if ($channelCode === '' || $channelStoreId === '' || $externalOrderId === '') {
            // An empty identifier would collide with every other empty one, so "duplicate" would
            // stop meaning anything. Refused rather than normalised to something.
            return self::REFUSED_NO_EXTERNAL_ID;
        }

        try {
            $this->db->table(self::TABLE)->insert([
                'store_id' => $storeId,
                'channel_code' => $channelCode,
                'channel_store_id' => $channelStoreId,
                'external_order_id' => $externalOrderId,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return self::CLAIMED;
        } catch (QueryException $e) {
            /*
             * THE EXPECTED PATH FOR A REPEAT, not an error. The unique index refused it, which is
             * the answer. `last_seen_at` moves and `first_seen_at` deliberately does NOT: the
             * ledger's value is partly in saying when an order first arrived, and a repeat sighting
             * that rewrote it would destroy that.
             */
            $this->db->table(self::TABLE)
                ->where('channel_code', $channelCode)
                ->where('channel_store_id', $channelStoreId)
                ->where('external_order_id', $externalOrderId)
                ->update(['last_seen_at' => now(), 'updated_at' => now()]);

            return self::ALREADY_IMPORTED;
        }
    }

    /**
     * Has this channel's shop already had that order imported?
     *
     * THE OPERATOR-LEVEL QUESTION, keyed on the channel's own identifiers because for the one
     * channel that imports orders today there is no tenant column to key on. Not a merchant read:
     * see {@see importsForStore()}.
     */
    public function isImported(string $channelCode, string $channelStoreId, string $externalOrderId): bool
    {
        if (! $this->available()) {
            return false;
        }

        return $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId))
            ->exists();
    }

    /**
     * Record which local row an import became. True when a claim existed to link.
     *
     * Separate from {@see claim()} because an import is claimed BEFORE the local row exists — the
     * claim is what stops a second importer starting on the same order — so the link is a second
     * step and a claim with no link is a visible state: seen and not finished.
     */
    public function linkTo(
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        string $localTable,
        int $localId
    ): bool {
        if (! $this->available()) {
            return false;
        }

        return $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId))
            ->update([
                'local_table' => $localTable,
                'local_id' => $localId,
                'updated_at' => now(),
            ]) > 0;
    }

    /**
     * THE MERCHANT-SCOPED READER. Only rows whose recorded tenant IS this store.
     *
     * A row with `store_id = NULL` is answered for nobody. That is the control, not an omission:
     * NULL means the channel store is not tied to a tenant, and treating "no tenant recorded" as
     * "this merchant's" is how one merchant would be shown another's channel orders.
     *
     * @return array<int, array<string, mixed>>
     */
    public function importsForStore(int $storeId): array
    {
        if (! $this->available()) {
            return [];
        }

        return $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->get()
            ->map(static fn ($row) => (array) $row)
            ->all();
    }
}
