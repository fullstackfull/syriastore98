<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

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
 * THE CLAIM NAMESPACE IS PLATFORM-GLOBAL, AND EVERY READER MUST BE TOLD WHOSE CLAIM IT WANTS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **READ THIS BEFORE ADDING A READER.** The unique index spans
 * `(channel_code, channel_store_id, external_order_id)` — three strings a CHANNEL supplies — and
 * carries **no `store_id`**. `store_id` is a recorded attribute of the claim, not part of its
 * identity. So the namespace is platform-global while the merchant importer above it is per-tenant,
 * and any reader keyed on the index alone answers about whichever store got there first.
 *
 * Found by an independent review on 2026-12-06, latent rather than attacker-driven: planting a row
 * in a victim's namespace needs a token valid for the victim's shop, and `ChannelOrderFetcher`
 * refuses before any claim when the body has no `orders` key. The trigger is CONFIGURATION — one
 * merchant running two Store Syria stores off one Shopify, a cloned setup, two merchants who typed
 * the same placeholder — and the loss is a PAID ORDER, which is not benign. Store B imported
 * external order 5551; store A's import was then answered `already_imported` with **B's** local
 * order id and A's order was never created and never could be. In the seen-not-finished state it
 * was worse: A resumed B's claim and `linkTo()` stamped A's order id onto a row whose `store_id`
 * is B, so B's screen rendered A's order number.
 *
 * **SO `claim()`, `isImported()`, `linkFor()`, `lockedLinkFor()` and `linkTo()` ALL TAKE AN
 * OPTIONAL `?int $storeId`, AND A MERCHANT-PATH CALLER MUST PASS IT.** With it they answer
 * *"a claim of MINE"*; without it they answer the operator-level question, which is the only one a
 * Zid claim can answer (`J294` leaves no column tying a Zid shop to a tenant, so those rows carry
 * `store_id = NULL`). `rowExists()` is the single deliberate exception and its own docblock says
 * why. `ChannelOrderImporter::import()` compares the two readings and answers
 * `REFUSED_CLAIMED_BY_ANOTHER_STORE`, telling the merchant to check the shop identifier, which is
 * the actual misconfiguration.
 *
 * **WIDENING THE INDEX WAS THE OTHER CANDIDATE FIX AND WOULD HAVE BROKEN THE PATH THAT RUNS
 * TODAY.** Adding `store_id` to it leaves Zid's claims carrying NULL there, and MySQL permits any
 * number of NULLs in a unique index — measured, 5 of 5 accepted, by
 * `tests/Support/Security/bin/verify-chan004-import-idempotence-on-mysql.php` §[2]. Zid would stop
 * deduplicating altogether: a latent misconfiguration failure traded for a live duplicate-order
 * one.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * AND THE GUARD FAILS CLOSED: "ALREADY IMPORTED" MEANS A ROW IS REALLY THERE  (2026-12-03)
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The catch above was **unconditional** until 2026-12-03, so every database error on the INSERT —
 * a data-too-long provider reference, a deadlock, a column missing after a partial migration —
 * answered {@see ALREADY_IMPORTED} with no row written and nothing logged. Since this class is the
 * gate a second importer uses, that answer makes the importer SKIP the order: **a silently dropped
 * external order, not a duplicate**, and the worse of the two because a duplicate is visible.
 *
 * {@see claim()} now reaches that answer only through a row it has SEEN. Anything else is
 * {@see REFUSED_WRITE_FAILED}, logged at `error`, and {@see isDuplicate()} is the discriminator so
 * a caller cannot read a refusal as a duplicate. The check is *does the row exist*, not *which
 * SQLSTATE* — a per-driver error-code list is the dangerous-spellings census this project has been
 * caught by repeatedly, and it would be wrong on the next engine.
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

    /**
     * The INSERT was refused by something that is NOT the dedup key, so nothing is recorded and
     * NOTHING IS KNOWN about whether this order was imported before. See {@see claim()}.
     */
    public const REFUSED_WRITE_FAILED = 'refused_write_failed';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * THE ONLY OUTCOME THAT MEANS "DO NOT IMPORT THIS ORDER". Use this rather than comparing.
     *
     * An importer's natural shape is `if (! claimed) { skip; }`, and that is the bug: `unavailable`
     * and both refusals are *"the ledger could not answer"*, not *"we already have it"*. Treating
     * them as a duplicate drops a real external order, which is worse than a duplicate because a
     * duplicate is visible. `ExternalOrderImportTest::test_only_already_imported_counts_as_a_duplicate`
     * drives every constant, so a new outcome cannot default into meaning "skip".
     */
    public static function isDuplicate(string $outcome): bool
    {
        return $outcome === self::ALREADY_IMPORTED;
    }

    public function available(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Claim an external order. {@see CLAIMED} the first time, {@see ALREADY_IMPORTED} after that.
     *
     * AND {@see REFUSED_WRITE_FAILED} WHEN THE INSERT WAS REFUSED BY SOMETHING ELSE, which is not
     * the same answer and must not be treated as one — nothing is recorded and nothing is known.
     * Use {@see isDuplicate()} rather than `!== CLAIMED` to decide whether to skip an order.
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
             * ══════════════════════════════════════════════════════════════════════════════════
             *  "ALREADY IMPORTED" IS ONLY TRUE IF THE ROW IS REALLY THERE.  (fixed 2026-12-03)
             * ══════════════════════════════════════════════════════════════════════════════════
             *
             * A unique violation IS the answer for a repeat, and that design is right. **But this
             * catch used to be unconditional**, so EVERY database error on the INSERT was answered
             * `already_imported` -- with no row written and nothing logged.
             *
             * THAT IS FAIL-OPEN IN THE DIRECTION THAT LOSES AN ORDER. This class's own header
             * states what it is for: a second importer gets its guarantee here, through an INSERT
             * that is allowed to fail. An importer told `already_imported` SKIPS the order. So the
             * failure mode was not a duplicate -- it was a silently dropped external order, which
             * is worse, because a duplicate is visible and a missing order is not.
             *
             * The shapes that reach here and are NOT the dedup key: a **data-too-long** value
             * (`channel_store_id` and `external_order_id` are `varchar(191)`, and on MySQL in
             * strict mode a longer provider reference is an error -- SQLite enforces no length, so
             * that one cannot be shown in the suite at all); a **deadlock or lock-wait timeout**
             * under the very concurrency this class exists to be correct under; a column missing
             * after a partial migration; any other `NOT NULL` refusal.
             *
             * AND THE EVIDENCE WAS ALREADY IN HAND AND THROWN AWAY: the `update()` below matched
             * **zero rows** in every one of those cases, and the method returned
             * `already_imported` regardless.
             *
             * THE TEST IS THE ROW, NOT THE SQLSTATE. Parsing a driver error code would be a
             * per-engine census of exactly the kind that is always short by one spelling -- this
             * project's own standing lesson. Asking whether the row exists is engine-agnostic and
             * answers the question that actually matters. Under a race it is still correct: the
             * winner's row is committed by the time the loser's violation fires, so the loser sees
             * it; and a deadlock, where no row appears, reads as "unknown" rather than as a
             * duplicate, which is the fail-closed answer.
             */
            if (! $this->rowExists($channelCode, $channelStoreId, $externalOrderId)) {
                Log::error('a channel order import could not be claimed and is NOT a duplicate', [
                    'channel_code' => $channelCode,
                    'channel_store_id' => $channelStoreId,
                    'external_order_id' => $externalOrderId,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);

                return self::REFUSED_WRITE_FAILED;
            }

            /*
             * THE ROW IS THERE, SO THIS IS A REPEAT. `last_seen_at` moves and `first_seen_at`
             * deliberately does NOT: the ledger's value is partly in saying when an order first
             * arrived, and a repeat sighting that rewrote it would destroy that.
             *
             * The touch is isolated because the ANSWER no longer depends on it. The row exists, so
             * this IS a duplicate whether or not the timestamp can be moved; letting a failed
             * bookkeeping write turn a known duplicate into `refused_write_failed` would reopen
             * the defect from the other side and admit the duplicate this class exists to refuse.
             */
            try {
                $touch = $this->db->table(self::TABLE)
                    ->where('channel_code', $channelCode)
                    ->where('channel_store_id', $channelStoreId)
                    ->where('external_order_id', $externalOrderId);

                /*
                 * SCOPED, AND IT WAS NOT -- A CROSS-TENANT WRITE, FOUND BY NARROWING THE CENSUS
                 * RATHER THAN BY A REVIEW.
                 *
                 * `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_
                 * the_tenant()` exempted this whole FILE for naming the channel triple. Scoped to
                 * the four reader methods that earn the exemption, it immediately reported this
                 * statement: store A attempting a claim on a key store B owns UPDATED B's row, so
                 * B's "last seen" recorded A's activity. Small next to the claim collision itself,
                 * and still a write to another tenant's row from a path whose tenant is resolved.
                 *
                 * Null-guarded, so the operator-level Zid claim (`store_id` NULL, `J294`) keeps
                 * being touched exactly as before. When the row is another store's the UPDATE now
                 * matches nothing, and the ANSWER is unaffected for the reason the comment above
                 * gives: `rowExists()` has already established that the key is occupied, which is
                 * what makes this a duplicate.
                 */
                if ($storeId !== null) {
                    $touch->where('store_id', $storeId);
                }

                $touch->update(['last_seen_at' => now(), 'updated_at' => now()]);
            } catch (QueryException $touchFailed) {
                Log::warning('a repeat channel order sighting was not timestamped', [
                    'channel_code' => $channelCode,
                    'external_order_id' => $externalOrderId,
                    'message' => $touchFailed->getMessage(),
                ]);
            }

            return self::ALREADY_IMPORTED;
        }
    }

    /**
     * Is the claim really on record? The one question that separates a duplicate from a failure.
     *
     * ITS OWN FAILURE IS ANSWERED `false`, which keeps the whole path fail-closed: a connection
     * that has gone away cannot produce `already_imported`, because the only route to that answer
     * is a row this method SAW.
     *
     * **DELIBERATELY TENANT-BLIND, AND THIS IS THE ONE PLACE IN THE CLASS WHERE THAT IS THE WHOLE
     * POINT.** It narrows a `QueryException` from the INSERT by asking whether the UNIQUE INDEX is
     * occupied, and that index spans only the three channel columns. Adding a tenant here would ask
     * a different question — *"is MY claim on record"* — and answer `false` for a key another store
     * holds, which is precisely the shape the catch above refuses to produce: it would log
     * `is NOT a duplicate` and return `refused_write_failed` for an INSERT that failed because the
     * key really is taken. The collision is told apart one level up, by
     * `ChannelOrderImporter::import()`, which compares the scoped and the tenant-blind readings.
     */
    private function rowExists(string $channelCode, string $channelStoreId, string $externalOrderId): bool
    {
        try {
            return $this->db->table(self::TABLE)
                ->where('channel_code', $channelCode)
                ->where('channel_store_id', $channelStoreId)
                ->where('external_order_id', $externalOrderId)
                ->exists();
        } catch (QueryException $e) {
            return false;
        }
    }

    /**
     * Has this channel's shop already had that order imported?
     *
     * THE OPERATOR-LEVEL QUESTION, keyed on the channel's own identifiers because for the one
     * channel that imports orders *at operator level* there is no tenant column to key on (`J294`:
     * a Zid delivery arrives with nothing tying the channel store to a store of this platform).
     * Called with no `$storeId` it keeps exactly that meaning.
     *
     * **`$storeId` IS NOT OPTIONAL FOR A CALLER WHOSE TENANT IS RESOLVED, AND LEAVING IT OUT WAS A
     * DEFECT IN ALL FOUR READERS OF THIS CLASS.** See `claim()`'s header: the unique index spans
     * only the three channel-supplied strings, so a claim row is a PLATFORM-GLOBAL resource keyed
     * entirely on external data. A merchant-path reader that omits the tenant therefore answers
     * about ANOTHER STORE'S claim row whenever two stores' `settings.shopify_store_url` hold the
     * same string. Pass the resolved tenant and a foreign row is invisible, which is what lets
     * `ChannelOrderImporter::import()` refuse instead of answering with a stranger's order id.
     */
    public function isImported(
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        ?int $storeId = null
    ): bool {
        if (! $this->available()) {
            return false;
        }

        $query = $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId));

        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        return $query->exists();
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
        int $localId,
        ?int $storeId = null
    ): bool {
        if (! $this->available()) {
            return false;
        }

        $query = $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId));

        /*
         * THE WORST OF THE FOUR WITHOUT A TENANT, because this one WRITES. Keyed on the three
         * channel strings alone it stamps a local id onto whichever row holds the key -- so store A
         * resuming store B's claim wrote A's order number onto a claim row whose `store_id` is B,
         * and B's own screen then rendered A's order while B's import of that order was answered
         * `already_imported` for ever. Scoped, the UPDATE matches no row and returns false, which
         * `ChannelOrderImporter::writeOrder()` now THROWS on rather than discarding.
         */
        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        return $query->update([
            'local_table' => $localTable,
            'local_id' => $localId,
            'updated_at' => now(),
        ]) > 0;
    }

    /**
     * The claim for one external order, or null — `local_table` and `local_id` say whether it became
     * anything.
     *
     * **WHY A SEPARATE READER FROM {@see isImported()}, WHICH ALREADY ANSWERS "IS THERE A ROW":**
     * because a row is NOT a finished import. The claim is taken BEFORE the local row exists — that
     * is what stops a second importer starting on the same order — so an import that claimed and
     * then failed to match its lines leaves a row with a NULL `local_id`. `isImported()` answers
     * true for it, and an importer that stopped there would lock the order out for ever: one
     * unresolvable line would mean the shopper's paid order could never be created, which is the
     * silently-dropped-order direction `claim()`'s own header calls the worse failure. So
     * `ChannelOrderImporter::import()` reads the LINK and resumes a claim that has none.
     *
     * **TWO READINGS, AND THE CALLER CHOOSES WHICH BY PASSING A TENANT OR NOT.** With `$storeId` the
     * answer is *"is there a claim of MINE"*, and a row belonging to another store reads as absent,
     * which is what `ChannelOrderImporter::import()` needs in order to tell a collision apart from
     * its own unfinished claim. Without it the answer is the operator-level one, keyed on the three
     * channel strings alone -- still needed, because that is the only question a Zid claim with a
     * NULL tenant can answer, and because the importer uses the tenant-blind reading to DIAGNOSE a
     * collision after the scoped one has come back null.
     *
     * The tenant-blind form is this file's declared rule rather than an exemption from the tenant
     * census -- see `ChannelOutboundSyncTest`'s `$channelKeyed` map, which is now scoped to the
     * statements that genuinely cannot name a tenant -- and {@see importsForStore()} is the
     * merchant-facing read that always names one.
     *
     * @return array{local_table: ?string, local_id: ?int, store_id: ?int}|null
     */
    public function linkFor(
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        ?int $storeId = null
    ): ?array {
        if (! $this->available()) {
            return null;
        }

        $query = $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId));

        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        $row = $query->first(['local_table', 'local_id', 'store_id']);

        return $row === null ? null : [
            'local_table' => $row->local_table === null ? null : (string) $row->local_table,
            'local_id' => $row->local_id === null ? null : (int) $row->local_id,
            'store_id' => $row->store_id === null ? null : (int) $row->store_id,
        ];
    }

    /**
     * The same read with the claim row LOCKED, for use inside a transaction.
     *
     * **THE RACE {@see claim()} ALONE DOES NOT CLOSE.** The unique index stops two importers both
     * deciding an order is NEW. It does not stop two RESUMES of the same unfinished claim: both read
     * "claimed, not linked", both match their lines, both write an order, and the obligation is
     * *import without duplication*. Reading the claim again under a row lock inside the writing
     * transaction serialises them, so the second sees the first's link and returns it.
     *
     * On MySQL `lockForUpdate()` is `FOR UPDATE` on an indexed unique lookup. **On SQLite it
     * compiles to nothing, and that is not a gap in the test environment**: a SQLite connection has
     * one writer and the surrounding transaction is itself the guarantee. So the two engines reach
     * the same outcome by different mechanisms, and the behaviour a test measures here is the real
     * one even though the SQL is not.
     *
     * @return array{local_table: ?string, local_id: ?int, store_id: ?int}|null
     */
    public function lockedLinkFor(
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        ?int $storeId = null
    ): ?array {
        if (! $this->available()) {
            return null;
        }

        $query = $this->db->table(self::TABLE)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId));

        // Scoped, this locks only a claim of this store's -- which is the only row this caller may
        // link. A foreign row is left unlocked and unseen, and the write then fails closed on
        // `linkTo()` returning false rather than stamping a stranger's claim.
        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        $row = $query->lockForUpdate()
            ->first(['local_table', 'local_id', 'store_id']);

        return $row === null ? null : [
            'local_table' => $row->local_table === null ? null : (string) $row->local_table,
            'local_id' => $row->local_id === null ? null : (int) $row->local_id,
            'store_id' => $row->store_id === null ? null : (int) $row->store_id,
        ];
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
