<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 4 — THE LINES AN IMPORT COULD NOT MATCH, AND THE MERCHANT'S ANSWER.
 * =================================================================================================
 *
 * *«استيراد الطلبات الخارجية دون تكرار»* — §04-G's fourth bullet. `ExternalOrderImport` is the
 * deduplication claim; this is the half nothing had: **an unmatched line surfaces for the merchant
 * to resolve rather than being dropped.**
 *
 * The migration's header carries the argument for the table in full. In one paragraph: an importer
 * has three choices for a line it cannot match, and two are defects. DROP IT and the order ships
 * with a wrong total. REFUSE AND FORGET and the shopper has paid on the channel and the merchant
 * never hears about the order — the direction CLAUDE.md already records as the worse one in this
 * very feature (*"a silently dropped external order, not a duplicate … because a duplicate is
 * visible and a missing order is not"*). So: HOLD the order, record every unmatched line here, and
 * **never write a partial order**.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * A RESOLUTION IS A DURABLE MAPPING, NOT A ONE-OFF FIX
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see resolvedSkuMap()} hands `ChannelOrderImporter` every SKU this store has ever answered on
 * this channel, so a merchant answers a SKU **once** rather than once per order. That is the
 * difference between a feature and a chore, and it is why the SKU stays on a row after it is
 * resolved: the row is the mapping as well as the exception.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY AND OWNERSHIP — TWO DIFFERENT QUESTIONS, BOTH ASKED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Every statement names `store_id`, written out by hand: there is no model, `sales_channels` and its
 * siblings are not in `config/tenancy.php`'s `scoped_models`, and `null_tenant => 'open'` would add
 * nothing even if they were.
 * `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant` reads
 * every statement in this namespace to assert it.
 *
 * **AND THE PRODUCT A MERCHANT NAMES IN A RESOLUTION IS A SECOND QUESTION.** `Product` is NOT in
 * `scoped_models` — CLAUDE.md: it *"adds no predicate for ANY principal"*, and `Product::find($id)`
 * reaching every tenant's catalogue is the S19 stock drain. {@see resolve()} therefore asks about
 * the ROW rather than the value: it reads the candidate WITHOUT a store filter and refuses if the
 * row it finds belongs to somebody else, which is the skill's §4 rule and tells "missing" apart
 * from "someone else's".
 *
 * No permission check here: whether this principal may be on the channel screens at all is
 * `MerchantChannelAccess`'s question and the controller's. This class records what a resolved
 * tenant tells it.
 */
final class ChannelImportExceptions
{
    public const TABLE = 'channel_import_line_exceptions';

    /** The channel sent no SKU and no title, so there is nothing to match on at all. */
    public const NO_IDENTIFIER = 'no_identifier';

    /** A SKU this store's catalogue does not hold. The common case, and the resolvable one. */
    public const UNKNOWN_SKU = 'unknown_sku';

    /**
     * A SKU this store holds on a product it does not currently sell (`status` is not 1).
     *
     * **NO IMPORTER PRODUCES THIS TODAY, AND THE OMISSION IS A DECISION RATHER THAN A GAP.**
     * `ChannelOrderImporter::matchLines()` matches a product by identity and does NOT consult
     * `status`: the shopper has already bought the thing, so holding the order because the merchant
     * withdrew the product from sale afterwards would strand a paid order over a catalogue flag —
     * the same argument {@see resolve()} makes for accepting a withdrawn product as a merchant's
     * answer. The value stays in the vocabulary because a second importer, or a channel that sends
     * an order for something this store deliberately delisted, is a case a merchant would want
     * named rather than lumped in with "unknown code"; `record()` refuses a reason outside
     * {@see REASONS}, so adding it later is a one-line change and inventing it later is not.
     */
    public const NOT_SOLD = 'not_sold';

    /** @var list<string> */
    public const REASONS = [self::NO_IDENTIFIER, self::UNKNOWN_SKU, self::NOT_SOLD];

    public const RECORDED = 'recorded';

    public const UNAVAILABLE = 'unavailable';

    public const NOT_RECORDED = 'not_recorded';

    public const RESOLVED = 'resolved';

    public const REFUSED_UNKNOWN_LINE = 'refused_unknown_line';

    public const REFUSED_FOREIGN_PRODUCT = 'refused_foreign_product';

    public const REFUSED_UNKNOWN_PRODUCT = 'refused_unknown_product';

    public const REFUSED_UNKNOWN_REASON = 'refused_unknown_reason';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function available(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * Record one line an import could not match.
     *
     * INSERT AND LET THE UNIQUE INDEX FAIL, the shape `ExternalOrderImport::claim()` and
     * `ChannelSyncLedger::record()` both use: a read-then-insert passes every single-process test
     * and races. A repeat is {@see RECORDED} too, because the line IS on record — which is the
     * answer a retried import needs, and the row's resolution is deliberately left alone so a
     * retry cannot un-answer what the merchant already answered.
     *
     * **AND THE CATCH IS NARROWED**, for the reason `claim()`'s 2026-12-03 defect establishes: a
     * write refused by something that is not the key means NOTHING was recorded, and reporting that
     * as recorded would let the importer carry on believing the merchant can see the line.
     *
     * @param  array{ref: string, sku: ?string, name: ?string, quantity: int, unit_price: string}  $line
     *                                                                   `ExternalOrderPayload`'s
     *                                                                   line, whose other keys
     *                                                                   (`external_product_ref`)
     *                                                                   are not stored: this table
     *                                                                   holds what the MERCHANT has
     *                                                                   to recognise, and a
     *                                                                   provider's internal id is
     *                                                                   not that.
     */
    public function record(
        int $storeId,
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        array $line,
        string $reason
    ): string {
        if (! $this->available()) {
            return self::UNAVAILABLE;
        }

        if (! in_array($reason, self::REASONS, true)) {
            // A reason outside the vocabulary would render as nothing on the merchant's screen and
            // could not be acted on. Refused rather than stored, the same rule
            // `ChannelCatalogue::setRule()` applies to an unknown publication state.
            return self::REFUSED_UNKNOWN_REASON;
        }

        $code = mb_substr(trim($channelCode), 0, 64);
        $shop = mb_substr(trim($channelStoreId), 0, 191);
        $order = mb_substr(trim($externalOrderId), 0, 191);
        $ref = mb_substr(trim((string) $line['ref']), 0, 191);

        try {
            /*
             * EVERY COLUMN OF THE KEY IS NAMED IN THE STATEMENT, and the first form of this method
             * built the key into a `$key` array and passed `$key + [...]`. That is the same INSERT
             * and it is invisible to
             * `ChannelOutboundSyncTest::test_every_statement_in_the_channels_namespace_names_the_tenant`,
             * which reads the SOURCE of each statement for the tenant column -- so a statement that
             * carries the tenant only through a variable passes nothing and asserts nothing. The
             * census is right to ask for the literal: a tenant that arrives via an array built
             * elsewhere is exactly how a predicate stops being checkable by reading.
             */
            $this->db->table(self::TABLE)->insert([
                'store_id' => $storeId,
                'channel_code' => $code,
                'channel_store_id' => $shop,
                'external_order_id' => $order,
                'external_line_ref' => $ref,
                'external_sku' => $line['sku'],
                'external_name' => $line['name'],
                'quantity' => max(1, (int) $line['quantity']),
                'unit_price' => $line['unit_price'],
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return self::RECORDED;
        } catch (QueryException $e) {
            if (! $this->lineExists($storeId, $code, $shop, $order, $ref)) {
                Log::error('a channel import line exception could not be recorded', [
                    'store_id' => $storeId,
                    'channel_code' => $code,
                    'external_order_id' => $order,
                    'external_line_ref' => $ref,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);

                return self::NOT_RECORDED;
            }

            /*
             * THE LINE IS ALREADY ON RECORD, which is what a retried import finds -- and the row's
             * `resolved_product_id` is deliberately NOT touched. A retry that reset it would
             * un-answer the merchant's own answer, which is the one thing this table must never do.
             */
            return self::RECORDED;
        }
    }

    /**
     * The merchant's answer: this external line is THIS product of mine.
     *
     * `$productId` arrives from a form. Two separate questions are asked and both have to pass:
     * the LINE must be this store's (the predicate below), and the PRODUCT must be this store's —
     * asked about the ROW, not the value, because `Product` has no tenant scope and a store-filtered
     * lookup would report a foreign product as merely missing. "Missing" and "someone else's" are
     * different facts, and a merchant should be told them apart.
     *
     * A PRODUCT THE STORE DOES NOT CURRENTLY SELL IS STILL ACCEPTED, deliberately: the merchant is
     * telling us which of their products this is, which is a statement about identity, and whether
     * it is on sale is a question the order write asks separately. Refusing here would strand an
     * order because a product is temporarily withdrawn.
     */
    public function resolve(int $storeId, int $exceptionId, int $productId, ?int $resolvedBy = null): string
    {
        if (! $this->available()) {
            return self::UNAVAILABLE;
        }

        $row = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $exceptionId)
            ->first();

        if ($row === null) {
            // ONE ANSWER FOR "not yours" AND "not there". Telling them apart would make this an
            // existence oracle over every store's import exceptions.
            return self::REFUSED_UNKNOWN_LINE;
        }

        $owner = $this->productOwner($productId);

        if ($owner === null) {
            return self::REFUSED_UNKNOWN_PRODUCT;
        }

        if ($owner !== $storeId) {
            return self::REFUSED_FOREIGN_PRODUCT;
        }

        $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('id', $exceptionId)
            ->update([
                'resolved_product_id' => $productId,
                'resolved_at' => now(),
                'resolved_by' => $resolvedBy,
                'updated_at' => now(),
            ]);

        return self::RESOLVED;
    }

    /**
     * This store's unresolved lines on one channel, newest external order last.
     *
     * @return array<int, array<string, mixed>>
     */
    public function unresolvedFor(int $storeId, string $channelCode): array
    {
        if (! $this->available()) {
            return [];
        }

        return $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_code', trim($channelCode))
            ->whereNull('resolved_product_id')
            ->orderBy('id')
            ->get()
            ->map(static fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Are any of one external order's lines still unanswered?
     *
     * **WHAT THIS IS NOT, BECAUSE THE FIRST VERSION OF THIS DOCBLOCK SAID IT WAS.** It claimed to be
     * *"the question the importer asks before it writes an order"*. The importer does not call this
     * method at all, and should not: `ChannelOrderImporter::matchLines()` counts the lines it could
     * not match AS IT MATCHES THEM and decides from its own counter, which is both cheaper and
     * correct — a read of this table would answer about a PREVIOUS attempt's rows and could not see
     * a line the current payload has just failed to match.
     *
     * In this repository a load-bearing comment that is false is its own defect class (CLAUDE.md
     * §3 records several), so the sentence is corrected rather than deleted: the rule it stated —
     * no partial order is ever written, so one unresolved line holds the whole document — is TRUE
     * and is enforced in `matchLines()`.
     *
     * Its real callers are merchant-facing readers that ask about an order already held: the import
     * screen and anything that needs to know whether a held order is now answerable.
     */
    public function hasUnresolved(int $storeId, string $channelCode, string $channelStoreId, string $externalOrderId): bool
    {
        if (! $this->available()) {
            return false;
        }

        return $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId))
            ->whereNull('resolved_product_id')
            ->exists();
    }

    /**
     * Every SKU this store has ever answered on this channel → the product it answered with.
     *
     * THE DURABLE MAPPING. `ChannelOrderImporter` consults this when matching a LATER order's
     * lines, so a SKU is answered once rather than once per order. Keyed on the SKU as the channel
     * wrote it; a row whose SKU is NULL contributes nothing, because `NO_IDENTIFIER` means there was
     * nothing to key on and a resolution of such a line cannot generalise to another order.
     *
     * @return array<string, int>
     */
    public function resolvedSkuMap(int $storeId, string $channelCode): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_code', trim($channelCode))
            ->whereNotNull('resolved_product_id')
            ->whereNotNull('external_sku')
            ->orderBy('id')
            ->get(['external_sku', 'resolved_product_id']);

        $map = [];

        foreach ($rows as $row) {
            // A later answer wins: `orderBy('id')` means the newest resolution for a SKU is the one
            // left standing, which is what a merchant correcting themselves expects.
            $map[(string) $row->external_sku] = (int) $row->resolved_product_id;
        }

        return $map;
    }

    /**
     * One external order's resolved lines, keyed by line reference, for the importer.
     *
     * @return array<string, int>
     */
    public function resolutionsForOrder(int $storeId, string $channelCode, string $channelStoreId, string $externalOrderId): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->db->table(self::TABLE)
            ->where('store_id', $storeId)
            ->where('channel_code', trim($channelCode))
            ->where('channel_store_id', trim($channelStoreId))
            ->where('external_order_id', trim($externalOrderId))
            ->whereNotNull('resolved_product_id')
            ->get(['external_line_ref', 'resolved_product_id']);

        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row->external_line_ref] = (int) $row->resolved_product_id;
        }

        return $map;
    }

    private function lineExists(
        int $storeId,
        string $channelCode,
        string $channelStoreId,
        string $externalOrderId,
        string $lineRef
    ): bool {
        try {
            return $this->db->table(self::TABLE)
                ->where('store_id', $storeId)
                ->where('channel_code', $channelCode)
                ->where('channel_store_id', $channelStoreId)
                ->where('external_order_id', $externalOrderId)
                ->where('external_line_ref', $lineRef)
                ->exists();
        } catch (QueryException $e) {
            // Fail CLOSED: a connection that has gone away must not report a line as recorded.
            return false;
        }
    }

    /**
     * Which store owns a product, or null when no such row exists.
     *
     * ASKED WITHOUT A STORE FILTER ON PURPOSE. `Product` is not in `scoped_models`, so this reaches
     * every tenant's catalogue by design — and that is what makes the refusal above possible. A
     * store-filtered lookup would report a foreign product as simply missing, and those are
     * different facts. A NULL `store_id` answers null: `products.store_id` is nullable and a
     * store-less product is nobody's, so it is not this store's either.
     */
    private function productOwner(int $productId): ?int
    {
        $rows = $this->db->select('SELECT store_id FROM products WHERE id = ? LIMIT 1', [$productId]);

        if ($rows === [] || $rows[0]->store_id === null) {
            return null;
        }

        return (int) $rows[0]->store_id;
    }
}
