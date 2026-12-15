<?php

namespace App\Support\Channels;

use App\Models\Order;
use App\Models\OrderBillingDetail;
use App\Models\OrderNote;
use App\Models\Product;
use App\Models\Store;
use App\Services\OrderTotalReconciler;
use App\Services\ProductStockService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * `P04-CH-01` OBLIGATION 4 — AN EXTERNAL ORDER BECOMES A REAL ORDER IN THIS STORE.
 * =================================================================================================
 *
 * *«استيراد الطلبات الخارجية دون تكرار»* — §04-G's fourth bullet, *importing external orders without
 * duplication.*
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT EXISTED, MEASURED, AND WHY IT IS NOT THIS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `P04-CH-01`'s row is precise about the state of this obligation and its own assessment is the
 * brief for this class:
 *
 *     *"`zid_orders` … `ZidProcessEvents` … describes itself as 'Save Zid order events into
 *     zid_orders and create Delivery Syria parcels' … **So duplication is guarded (`processed_at`)
 *     and isolation holds for this path — but the orders become `zid_orders` rows and courier
 *     parcels, not `orders` rows.** It is a delivery-provider bridge, not a sales-channel import
 *     into the commerce engine the requirement is about."*
 *
 * And `ExternalOrderImport`, added 2026-12-02, is the DEDUPLICATION CLAIM and nothing else: it
 * records that an external order was seen and what local row it became, and it has no idea how to
 * make one. So the obligation's own verb — *import* — had no implementation anywhere. Measured
 * before this class: nothing in `app/` maps an external order's lines to local products, and the
 * only writers of `orders` are the storefront, the till, the two admin forms and the replacement
 * service.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * IT USES THE EXISTING ORDER-CREATION PATH. IT IS NOT A SECOND ORDER ENGINE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ARCH-002` («عدم تكرار محركات ... الطلبات ...» — no duplicate order engines) and `EX-002` forbid
 * one, so every step below is the step `OrderController::store()` already takes, in the same order,
 * through the same services:
 *
 *   the total        `OrderTotalReconciler::reconcileLineItems()` — and the channel's claimed total
 *                    is reconciled against the lines rather than stored, which is the same
 *                    treatment that writer gives a merchant-posted figure: *"the posted figure is
 *                    still reconciled against the computed one, so a divergence is MEASURED rather
 *                    than silently discarded"*. Here the divergence matters MORE, because the
 *                    figure came from a third party.
 *   the stock        `ProductStockService::decrementProductStock()`, with `track_stock` honoured —
 *                    `P4-F059`'s rule, since a store with `stock_management` off has
 *                    `product_stock = 0` on every simple product with no merchant decision behind
 *                    it, and refusing those lines would make the feature unusable out of the box.
 *   the order        `Order::create()` with `product_json`, then `OrderBillingDetail` and
 *                    `OrderNote`, which is the triple that writer produces.
 *   the provenance   `Order::SOURCE_CHANNEL`, a new member of the vocabulary and a SALE — see that
 *                    constant's docblock for why it is a sale and why it is not `SOURCE_IMPORT`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * NO PARTIAL ORDER IS EVER WRITTEN. AN UNMATCHED LINE HOLDS THE WHOLE DOCUMENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * An external order names products in the CHANNEL's vocabulary and a store's catalogue may not hold
 * a match. Dropping the line writes an order whose total disagrees with what the shopper paid and
 * whose goods are never picked; refusing and forgetting loses an order the shopper has already paid
 * for, which CLAUDE.md records as the worse direction in this very feature. So an unmatched line
 * becomes a `ChannelImportExceptions` row, the claim is kept with no `local_id` — *"an import that
 * was seen and not finished, which is a state worth being able to see"*, in that table's own words
 * — and {@see AWAITING_MAPPING} is the answer. The merchant resolves each line on their own screen
 * and the import completes.
 *
 * **A RESOLUTION IS DURABLE.** `ChannelImportExceptions::resolvedSkuMap()` means a SKU is answered
 * once rather than once per order.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * IDEMPOTENCE: THE SAME EXTERNAL ORDER TWICE IS ONE ORDER, UNDER A RACE TOO
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Three mechanisms, and they answer three different questions:
 *
 *   1. `ExternalOrderImport::claim()` INSERTS against the UNIQUE index
 *      `channel_order_imports_external_unique` over `(channel_code, channel_store_id,
 *      external_order_id)` and reads the violation as the answer. That is what stops two
 *      concurrent importers both deciding an order is new.
 *   2. **A CLAIM IS NOT A FINISHED IMPORT**, so `already_imported` alone is not enough: an import
 *      that claimed and then failed to match its lines must be resumable, or one unresolvable line
 *      would lock the order out for ever. The LINK (`local_id`) is what decides, and
 *      {@see import()} resumes a claim that has none.
 *   3. The resume is itself re-checked **inside the transaction, with the claim row locked**
 *      ({@see ExternalOrderImport::lockedLinkFor()}), because two resumes racing would otherwise
 *      both see "claimed, not linked" and both write an order. On MySQL that is a real row lock; on
 *      SQLite the connection is a single writer and the transaction is the guarantee.
 *
 * It decides nothing for Zid, exactly as `ExternalOrderImport`'s header requires: `zid_orders`
 * keeps its own unique index and `ZidProcessEvents` keeps deciding there. Nothing in this class is
 * reachable from that path.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY — AND THE EXTERNAL IDENTIFIER IS NEVER A TENANT KEY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `$storeId` is the caller's RESOLVED tenant and is a required argument: `MerchantChannelAccess::
 * storeIdFor()` from the authenticated principal, never a request key. `$channelStoreId` and
 * `$externalOrderId` are the CHANNEL's own strings and are **caller-supplied data**: they key the
 * dedup claim and they are never, anywhere, used to decide which store an order belongs to. That is
 * the distinction `ChannelOrderConflicts` and `J294` exist because of — `zid_orders.store_id` is
 * Zid's own identifier and reading it as a tenant would show one merchant another's orders.
 *
 * Every product this class touches is checked against the store's own rows: `Product` is NOT in
 * `config/tenancy.php`'s `scoped_models`, so `Product::find($id)` reaches every tenant's catalogue
 * — the S19 stock drain — and a matched line that resolved to a foreign product would decrement
 * somebody else's stock. {@see productFor()} names `store_id`.
 */
final class ChannelOrderImporter
{
    /** An order was created in this store. */
    public const IMPORTED = 'imported';

    /** This external order already became a local order. Nothing was written. */
    public const ALREADY_IMPORTED = 'already_imported';

    /** Claimed, every unmatched line recorded, and NO order written until the merchant answers. */
    public const AWAITING_MAPPING = 'awaiting_mapping';

    public const REFUSED_UNAVAILABLE = 'refused_unavailable';

    public const REFUSED_UNKNOWN_CHANNEL = 'refused_unknown_channel';

    public const REFUSED_CHANNEL_NOT_READY = 'refused_channel_not_ready';

    public const REFUSED_MALFORMED = 'refused_malformed_payload';

    /** The ledger could not answer, so nothing is known about whether this order was imported. */
    public const REFUSED_LEDGER_UNAVAILABLE = 'refused_ledger_unavailable';

    /**
     * The order's money could not be represented exactly at the money scale, so there is no total
     * to store. NOT "the channel's total disagrees with the lines": see {@see writeFromPayload()}
     * for why a disagreement is RECORDED and imported while an unrepresentable figure is refused.
     */
    public const REFUSED_TOTAL_NOT_REPRESENTABLE = 'refused_total_not_representable';

    /** The order write itself threw. Nothing is committed and the claim stays resumable. */
    public const REFUSED_WRITE_FAILED = 'refused_write_failed';

    /**
     * ANOTHER STORE ON THIS PLATFORM HOLDS THE CLAIM FOR THIS EXTERNAL ORDER, so it cannot be
     * imported here — and the merchant is TOLD, which is the whole point of the outcome existing.
     *
     * `channel_order_imports`' unique key spans only `(channel_code, channel_store_id,
     * external_order_id)`, all three channel-supplied strings, so the claim namespace is
     * PLATFORM-GLOBAL while this writer is per-tenant. Two stores whose
     * `settings.shopify_store_url` holds the same value therefore share a namespace, and before
     * this outcome existed the second one silently received the first one's local order id as
     * `ALREADY_IMPORTED`: its paid order was never created and never could be.
     *
     * **WHY THIS RATHER THAN WIDENING THE UNIQUE INDEX, which was the other offered fix.** Adding
     * `store_id` to that index would break the OPERATOR path. Zid claims carry `store_id = NULL`
     * (`J294` — nothing ties a Zid shop to a tenant), and MySQL permits any number of NULLs in a
     * unique index, which `verify-chan004-import-idempotence-on-mysql.php` §[2] measures directly:
     * the same key was accepted 5 times out of 5 with one column NULL. So a widened index would
     * stop deduplicating Zid deliveries altogether — it would convert a latent misconfiguration
     * failure into a live duplicate-order one on the path that runs today.
     *
     * The condition is a MISCONFIGURATION and the refusal is the correct guidance: one shop
     * identifier cannot legitimately belong to two tenants, so the merchant is told to check it.
     */
    public const REFUSED_CLAIMED_BY_ANOTHER_STORE = 'refused_claimed_by_another_store';

    /**
     * The mapping table each channel keeps between its own product ids and this store's, measured
     * from the migrations rather than assumed.
     *
     * `null` means no mapping table exists for that channel in this repository, which is a statement
     * about THIS codebase and not about the provider. The shape is the same for both: `store_id`,
     * `module`, the provider's id and `original_id` (the local product).
     *
     * Zid is absent on purpose and not as an oversight: `zid_stores` links a Zid store to a Delivery
     * Syria account rather than to a tenant (`J294`), so there is no store-scoped mapping to read.
     *
     * @var array<string, array{table: string, column: string}|null>
     */
    public const PRODUCT_MAPPINGS = [
        'shopify' => ['table' => 'shopify_conections', 'column' => 'shopify_id'],
        'woocommerce' => ['table' => 'woocommerce_conections', 'column' => 'woocomerce_id'],
    ];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ChannelCatalogue $catalogue,
        private readonly ExternalOrderImport $ledger,
        private readonly ChannelImportExceptions $exceptions,
        private readonly ProductStockService $stock,
        private readonly OrderTotalReconciler $totals
    ) {
    }

    /**
     * Import one external order into this store, or say exactly why not.
     *
     * `$storeId` is the caller's resolved tenant. `$channelId` is this store's own channel row;
     * ownership is asked FIRST, before the payload is looked at, so a caller cannot use a payload to
     * reach another store's channel.
     *
     * @return array{outcome: string, order_id: int|null, unmatched: int}
     */
    public function import(
        int $storeId,
        int $channelId,
        string $channelStoreId,
        ExternalOrderPayload $payload
    ): array {
        $channel = $this->catalogue->channelForStore($storeId, $channelId);

        if ($channel === null) {
            // ONE ANSWER FOR "not yours" AND "not there", matching every other channel door.
            return $this->answer(self::REFUSED_UNKNOWN_CHANNEL);
        }

        if (! (bool) $channel['is_enabled'] || ! (bool) $channel['is_ready']) {
            /*
             * OBLIGATION 5 AT THE INBOUND DOOR. «عزل التكاملات غير الجاهزة حتى لا توقف المتجر» --
             * isolate an integration that is not ready so it cannot stop the store. An unready
             * integration writing real ORDERS is the strongest form of that risk: an order is a
             * commitment to a customer and a decrement of stock, and `is_ready` is the merchant
             * saying they have checked the connection works. The outbound door refuses the same
             * state for the same reason.
             */
            return $this->answer(self::REFUSED_CHANNEL_NOT_READY);
        }

        if (! $this->ledger->available() || ! $this->exceptions->available()) {
            /*
             * NO LEDGER MEANS NO DEDUPLICATION, AND THE OBLIGATION IS *WITHOUT DUPLICATION*. An
             * import that cannot claim an order cannot promise it will not create a second one, so
             * it refuses rather than importing hopefully -- which is the fail-closed direction, and
             * the opposite of what `claim()`'s own 2026-12-03 defect did.
             */
            return $this->answer(self::REFUSED_LEDGER_UNAVAILABLE);
        }

        $code = (string) $channel['code'];
        $shop = trim($channelStoreId);
        $externalId = $payload->externalOrderId();

        if ($shop === '' || $externalId === '') {
            return $this->answer(self::REFUSED_MALFORMED);
        }

        $claim = $this->ledger->claim($code, $shop, $externalId, $storeId);

        if (ExternalOrderImport::isDuplicate($claim)) {
            /*
             * A CLAIM IS NOT A FINISHED IMPORT. `already_imported` means a row exists -- it does NOT
             * mean an order was written, because the claim is taken BEFORE the order exists (that
             * is what stops a second importer starting). So the LINK decides: a claim with no
             * `local_id` is an import that was seen and not finished, and it is resumed.
             */
            $link = $this->ledger->linkFor($code, $shop, $externalId, $storeId);

            if ($link !== null && $link['local_id'] !== null) {
                return [
                    'outcome' => self::ALREADY_IMPORTED,
                    'order_id' => (int) $link['local_id'],
                    'unmatched' => 0,
                ];
            }

            if ($link === null) {
                /*
                 * THE KEY IS TAKEN AND THE ROW IS NOT THIS STORE'S. The scoped read above answers
                 * null for two different facts, so they are told apart here rather than both
                 * falling through into a resume: a claim of ANOTHER store's (the shared-namespace
                 * collision {@see REFUSED_CLAIMED_BY_ANOTHER_STORE} describes, including a Zid
                 * claim whose tenant is NULL), or no row at all.
                 *
                 * The tenant-blind read is the DIAGNOSIS, never the decision — nothing downstream
                 * is derived from the foreign row, and its order id is not returned to this caller.
                 *
                 * Both branches fail closed, and the second deliberately does not resume: `claim()`
                 * has just told us the key is occupied, so a row that the very next read cannot
                 * find has been deleted underneath us and nothing is known about whether this order
                 * was imported. Importing hopefully there is the duplicate the obligation forbids.
                 */
                return $this->answer(
                    $this->ledger->linkFor($code, $shop, $externalId) !== null
                        ? self::REFUSED_CLAIMED_BY_ANOTHER_STORE
                        : self::REFUSED_LEDGER_UNAVAILABLE
                );
            }
        } elseif ($claim !== ExternalOrderImport::CLAIMED) {
            // `refused_write_failed` or `refused_no_external_id`: NOTHING is known about whether
            // this order was imported before, so importing now could duplicate. Fail closed.
            return $this->answer(self::REFUSED_LEDGER_UNAVAILABLE);
        }

        return $this->writeFromPayload($storeId, $channelId, $code, $shop, $payload);
    }

    /**
     * Match, reconcile and write, inside one transaction.
     *
     * Separated from the ownership and claim questions above so the transaction is as short as it
     * can be and holds no network call and no decision that could be made earlier.
     *
     * @return array{outcome: string, order_id: int|null, unmatched: int}
     */
    private function writeFromPayload(
        int $storeId,
        int $channelId,
        string $code,
        string $shop,
        ExternalOrderPayload $payload
    ): array {
        $externalId = $payload->externalOrderId();

        [$matched, $unmatched] = $this->matchLines($storeId, $code, $shop, $externalId, $payload);

        if ($unmatched > 0) {
            // HELD, NOT DROPPED AND NOT LOST. The claim stays, with no link, and every unmatched
            // line is now a row on the merchant's screen.
            return [
                'outcome' => self::AWAITING_MAPPING,
                'order_id' => null,
                'unmatched' => $unmatched,
            ];
        }

        $reconciliation = $this->totals->reconcileLineItems(
            array_map(
                static fn (array $line) => ['price' => $line['unit_price'], 'qty' => $line['quantity']],
                $matched
            ),
            ['tax_price' => $payload->tax(), 'delivery_price' => $payload->delivery()],
            $payload->claimedTotal() ?? '0'
        );

        if ($reconciliation['expected'] === null) {
            /*
             * THE COMPONENTS COULD NOT BE REPRESENTED EXACTLY, so there is no computed total to
             * store. `OrderController::store()` falls back to the posted figure here; this writer
             * REFUSES instead, and the asymmetry is deliberate: there the figure is a merchant's own
             * typed number on a form they are looking at, and here it is a third party's. Storing a
             * total this platform could not derive would be a money figure nobody can explain.
             */
            return $this->answer(self::REFUSED_TOTAL_NOT_REPRESENTABLE);
        }

        if ($reconciliation['matches'] !== true) {
            /*
             * A DISAGREEMENT IS RECORDED AND THE ORDER IS STILL IMPORTED, AND THAT ASYMMETRY WITH
             * THE REFUSAL ABOVE IS THE DECISION WORTH READING.
             *
             * The two failures are not the same kind of thing. An unrepresentable figure means
             * there is NO total this platform can store, so there is nothing to write. A
             * disagreement means there are TWO totals and they differ -- and the likeliest cause is
             * something the channel models and this platform does not: a channel-side discount, a
             * gift card, a rounding rule, a fee. Refusing would drop an order the shopper has
             * already paid for on the strength of a figure this platform did not compute, which is
             * the silently-missing-order direction §04-G's own wording rules out.
             *
             * SO THE COMPUTED TOTAL IS WHAT IS STORED and the divergence is logged with both
             * numbers. That is the same treatment `OrderController::store()` gives a merchant's
             * posted figure -- *"the posted figure is still reconciled against the computed one, so
             * a divergence is MEASURED rather than silently discarded"* -- and the money on the
             * order is then a figure this platform can derive from the lines it holds.
             */
            Log::warning('a channel order total disagreed with its own lines', [
                'store_id' => $storeId,
                'channel_code' => $code,
                'external_order_id' => $externalId,
                'reason' => $reconciliation['reason'],
                'expected' => $reconciliation['expected'],
                'claimed' => $reconciliation['claimed'],
                'difference' => $reconciliation['difference'],
            ]);
        }

        try {
            /*
             * TWO VALUES COME BACK, NOT ONE, AND THE SECOND WAS ADDED AFTER A REAL MySQL MEASURED
             * THE DIFFERENCE. The transaction answers the order id AND whether THIS call is the one
             * that wrote it, because the locked re-check below can answer with an order this call
             * did not create -- and reporting that as `imported` is a count the merchant reads.
             *
             * Measured 2026-12-06 by
             * `tests/Support/Security/bin/verify-chan004-import-idempotence-on-mysql.php`, eight
             * concurrent real processes importing one external order on MariaDB 10.11.14: ONE
             * `orders` row, stock decremented ONCE, every child answering with the same order id --
             * the safety property held exactly as designed -- and all EIGHT reporting `imported`.
             * `MerchantChannelController::fetchSentenceFor()` builds the merchant's sentence from
             * that count, so two concurrent fetches told them two orders had been imported when one
             * had.
             *
             * **THIS BRANCH IS REACHABLE ONLY CONCURRENTLY, WHICH IS WHY THE SUITE COULD NOT SEE
             * IT.** A sequential caller whose claim is a duplicate short-circuits on `linkFor()`
             * above, and one whose claim is fresh finds no link here; only a resume that loses the
             * row lock to another process arrives with `local_id` set. `FOR UPDATE` is a no-op on
             * SQLite, so no `:memory:` test can produce the state at all. The harness is this
             * branch's only regression guard and says so in its own header.
             */
            [$orderId, $wrote] = $this->db->transaction(function () use (
                $storeId, $channelId, $code, $shop, $externalId, $payload, $matched, $reconciliation
            ) {
                /*
                 * THE RACE THE CLAIM ALONE DOES NOT CLOSE. Two resumes of the same unfinished claim
                 * would both have seen "claimed, not linked" above and both write an order. Re-read
                 * the claim with the row LOCKED and abort if it was linked meanwhile.
                 */
                $link = $this->ledger->lockedLinkFor($code, $shop, $externalId, $storeId);

                if ($link !== null && $link['local_id'] !== null) {
                    return [(int) $link['local_id'], false];
                }

                return [
                    $this->writeOrder($storeId, $channelId, $code, $shop, $externalId, $payload, $matched, $reconciliation),
                    true,
                ];
            });
        } catch (Throwable $e) {
            /*
             * NOTHING IS COMMITTED AND THE CLAIM STAYS RESUMABLE. The claim row is OUTSIDE this
             * transaction on purpose -- it was written before the matching began, because it is
             * what stops a concurrent importer starting -- so a failed write leaves "seen and not
             * finished", which is the state a retry can act on. Deleting the claim here would
             * reopen the duplicate the obligation forbids.
             */
            Log::error('a channel order could not be imported', [
                'store_id' => $storeId,
                'channel_code' => $code,
                'external_order_id' => $externalId,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return $this->answer(self::REFUSED_WRITE_FAILED);
        }

        return [
            // `ALREADY_IMPORTED` means "a row exists and this call did not write it", which is the
            // same thing the top-of-method link check means. One vocabulary, two places it can be
            // decided, and the loser of the row lock belongs in the second.
            'outcome' => $wrote ? self::IMPORTED : self::ALREADY_IMPORTED,
            'order_id' => $orderId,
            'unmatched' => 0,
        ];
    }

    /**
     * Match every line to one of this store's products, recording the ones that cannot be matched.
     *
     * FOUR WAYS TO MATCH, IN THIS ORDER, and the order is the point — the merchant's own explicit
     * answer must beat every automatic guess:
     *
     *   1. **A RESOLUTION FOR THIS LINE OF THIS ORDER.** The merchant answered this exact line.
     *   2. **A RESOLUTION FOR THIS SKU ON THIS CHANNEL.** The merchant answered this SKU before, on
     *      another order. Durable, so a SKU is answered once rather than once per order.
     *   3. **THIS STORE'S OWN `product_variants.sku`.** There is no `products.sku` column in this
     *      schema — measured against the migration — so the store's own code lives on the variant,
     *      and an exact match there is the honest automatic one.
     *   4. **THE CHANNEL'S OWN PRODUCT MAPPING.** `shopify_conections` / `woocommerce_conections`,
     *      the tables the existing catalogue importers already write, keyed on the channel's product
     *      id. This is the one that makes a real Shopify order work, because a Shopify line's `sku`
     *      is frequently empty while its `product_id` always is not.
     *
     * Every one of the four is predicated on `store_id`.
     *
     * @return array{0: list<array{product_id: int, name: string, quantity: int, unit_price: string}>, 1: int}
     */
    private function matchLines(
        int $storeId,
        string $code,
        string $shop,
        string $externalId,
        ExternalOrderPayload $payload
    ): array {
        $perLine = $this->exceptions->resolutionsForOrder($storeId, $code, $shop, $externalId);
        $perSku = $this->exceptions->resolvedSkuMap($storeId, $code);

        $matched = [];
        $unmatched = 0;

        foreach ($payload->lines() as $line) {
            $productId = $perLine[$line['ref']] ?? null;

            if ($productId === null && $line['sku'] !== null) {
                $productId = $perSku[$line['sku']] ?? $this->productForSku($storeId, $line['sku']);
            }

            if ($productId === null && $line['external_product_ref'] !== null) {
                $productId = $this->productForChannelReference($storeId, $code, $line['external_product_ref']);
            }

            $product = $productId === null ? null : $this->productFor($storeId, $productId);

            if ($product === null) {
                $unmatched++;

                $this->exceptions->record($storeId, $code, $shop, $externalId, $line, $this->reasonFor($line));

                continue;
            }

            $matched[] = [
                'product_id' => (int) $product->id,
                'name' => (string) ($product->name ?? ''),
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                /*
                 * THE CHANNEL'S PRICE IS WHAT IS STORED, NOT THE CATALOGUE'S. The shopper paid the
                 * channel's figure, and an imported order is a RECORD of a sale that happened at
                 * that price. Re-pricing it from this store's catalogue would make the order
                 * disagree with the receipt the customer holds, which is a worse error than a
                 * price the merchant can see is different. `ChannelCatalogue::priceFor()` is for
                 * the outbound direction and is deliberately not consulted here.
                 */
                'catalogue_price' => $product->price ?? $line['unit_price'],
                'cover' => (string) ($product->cover_image_url ?? ''),
                'track_stock' => (int) ($product->track_stock ?? 0),
            ];
        }

        return [$matched, $unmatched];
    }

    /** Which `ChannelImportExceptions` reason this unmatched line is. */
    private function reasonFor(array $line): string
    {
        if ($line['sku'] === null && $line['external_product_ref'] === null) {
            return ChannelImportExceptions::NO_IDENTIFIER;
        }

        return ChannelImportExceptions::UNKNOWN_SKU;
    }

    /**
     * Write the order, its billing detail and its note — the triple `OrderController::store()`
     * writes, in the same order.
     *
     * @param  list<array<string, mixed>>  $matched
     * @param  array<string, mixed>  $reconciliation
     */
    private function writeOrder(
        int $storeId,
        int $channelId,
        string $code,
        string $shop,
        string $externalId,
        ExternalOrderPayload $payload,
        array $matched,
        array $reconciliation
    ): int {
        $productJson = [];
        $productIds = [];
        $lineTotal = '0';

        foreach ($matched as $line) {
            $productIds[] = $line['product_id'];

            $productJson[] = [
                'product_id' => $line['product_id'],
                'name' => $line['name'],
                'price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                /*
                 * FORMATTED, NOT A RAW FLOAT PRODUCT. `(string) ((float) 299.99 * 1)` renders
                 * `299.99999999999994` on the merchant's order screen. The STORED money columns are
                 * unaffected -- `orders.final_price` comes from `OrderTotalReconciler` and this
                 * array is the order screen's line snapshot -- so this is presentation only, and a
                 * merchant reading that number does not care that it is presentational.
                 */
                'final_price' => number_format((float) $line['unit_price'] * $line['quantity'], 4, '.', ''),
                'orignal_price' => $line['catalogue_price'],
                'variant_id' => 0,
                'variant_name' => null,
                'image' => $line['cover'],
                'return' => false,
            ];
        }

        $lineTotal = $this->totals->sumLineItems(array_map(
            static fn (array $line) => ['price' => $line['unit_price'], 'qty' => $line['quantity']],
            $matched
        ));

        $customer = $payload->customer();

        $order = Order::create([
            'product_order_id' => 'CHN-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $code) ?: 'CH', 0, 4))
                . '-' . strtoupper(bin2hex(random_bytes(5))),
            'order_date' => now(),
            /*
             * NO `customer_id`, AND THAT IS NOT AN OMISSION. A shopper who bought on a channel has
             * no account in this store, and inventing one -- or attaching the order to an existing
             * `Customer` matched on an email the channel supplied -- would merge a stranger's order
             * into a real customer's history on the strength of an untrusted field. The billing
             * detail below carries everything needed to fulfil the order, which is what the guest
             * storefront path already relies on.
             */
            'is_guest' => 1,
            'product_json' => json_encode($productJson),
            'product_id' => implode(',', $productIds),
            'product_price' => $lineTotal,
            'delivery_price' => $payload->delivery(),
            'tax_price' => $payload->tax(),
            'coupon_price' => 0,
            // THE COMPUTED TOTAL, never the channel's claimed one. See writeFromPayload().
            'final_price' => $reconciliation['expected'],
            'payment_type' => 'channel',
            /*
             * `Unpaid` UNTIL SOMEBODY PROVES OTHERWISE, and this is the one decision in this class
             * that is about money. The channel says the shopper paid, and this platform has verified
             * nothing: `PaymentVerificationService` exists because *"a literal 'Paid' was a false
             * claim because nothing had asked a gateway whether money moved"*. A channel's own
             * assertion is not this platform's observation, and owner principle 3's reasoning for
             * COD applies unchanged -- a figure is paid only after verified collection. The merchant
             * marks it paid when they have reconciled with the channel's payout, which is a door
             * that already exists and already refuses a COD order with no collection event.
             */
            'payment_status' => 'Unpaid',
            'delivered_status' => 0,
            'return_status' => 0,
            'additional_note' => '',
            'store_id' => $storeId,
            // `ORD-007` / `CHAN-004`. The channel is recorded ON the order, in the one column built
            // to answer "which path created this order". WHICH channel is the import ledger's link.
            'order_source' => Order::SOURCE_CHANNEL,
            /*
             * `created_by` IS THE STORE'S OWNER AND NOT `auth()->id()`. An import may be triggered
             * by a merchant, and it may equally be triggered by a scheduled or inbound path with
             * nobody signed in -- and `orders.created_by` is read as "who in this tenant made this".
             * Reading the session here would make the column depend on how the import happened to
             * be started, so it names the tenant's own root.
             */
            'created_by' => $this->ownerOf($storeId),
            'currency_code' => $payload->currencyCode() !== '' ? $payload->currencyCode() : $this->storeCurrency($storeId),
            'currency_symbol' => '',
        ]);

        /*
         * `store_id` BELOW IS INERT, AND IT IS KEPT WITH THIS NOTE RATHER THAN REMOVED. The
         * `order_billing_details` table has no `store_id` column and the key is not in the model's
         * `$fillable`, so `create()` discards it silently. Behaviour is correct either way -- the
         * row is reachable only through its order, whose tenant IS recorded -- but the line READS
         * like a tenant anchor that does not exist, and a census asking "does the order triple carry
         * `store_id`" would be half wrong about this file. `AnalyticsEloquentTenancyCensusTest`
         * already files this model's writes as `no_store_column` for the same reason.
         */
        OrderBillingDetail::create([
            'order_id' => $order->id,
            'first_name' => $customer['first_name'],
            'last_name' => $customer['last_name'],
            'email' => $customer['email'],
            'telephone' => $customer['telephone'],
            'address' => $customer['address'],
            'city' => $customer['city'],
            'state' => $customer['state'],
            'country' => $customer['country'],
            'postcode' => $customer['postcode'],
            'store_id' => $storeId,
        ]);

        /*
         * THE NOTE NAMES THE CHANNEL AND THE EXTERNAL REFERENCE, which is what makes the order
         * traceable from a screen rather than only from the ledger. `notes` and `note_type` are the
         * columns that exist -- `OrderController::store()` records that passing `note` and
         * `changeble_status` here silently writes a blank note, because neither is a column.
         */
        OrderNote::create([
            'order_id' => $order->id,
            'status' => 'Order imported',
            'note_type' => 'created',
            'notes' => 'Imported from the ' . $code . ' sales channel, order ' . $externalId,
            'store_id' => $storeId,
        ]);

        foreach ($matched as $line) {
            if ($line['track_stock'] !== 1) {
                /*
                 * `P4-F059`'s RULE: only a product whose stock is MAINTAINED has an availability
                 * rule. A store with `stock_management` off carries `product_stock = 0` on every
                 * simple product with no merchant decision behind it, so decrementing would drive
                 * the column negative for a figure nobody counts.
                 */
                continue;
            }

            /*
             * `allowOversell: true` AND `requireAvailability: false`, WHICH IS THE OPPOSITE OF THE
             * MANUAL WRITER AND IS DELIBERATE.
             *
             * `OrderController::store()` refuses a line it cannot cover, and it is right to: the
             * merchant is typing the order and can change it. **AN IMPORTED ORDER HAS ALREADY
             * HAPPENED.** The shopper bought on the channel and has a receipt; refusing the
             * decrement would not un-sell the goods, it would only leave this store's stock figure
             * too high and the order missing. So the sale is recorded and the stock follows it,
             * which is also the direction that makes the oversell VISIBLE -- a negative or zero
             * figure on the product screen is how the merchant finds out the channel sold something
             * they did not have. Suppressing that is the error.
             */
            /*
             * THE EVIDENCE KEYS ARE THE ONES `ProductStockService::recordMovement()` ACTUALLY
             * READS, AND THE FIRST VERSION'S WERE NOT. It passed `source`, `channel` and
             * `external_order_id`; that method reads `store_id`, `order_id`, `reason` and
             * `correlation_token`, and RETURNS EARLY with no log line when none is present. So
             * every channel import moved stock and wrote no `stock_movements` row, and the three
             * keys were read by nobody. Nothing double-restored over it -- `movedOutFor()` answers
             * UNKNOWN, which falls through and restores -- what was lost was the DURABLE RECORD of
             * the decrement, and above all of the oversell the comment below argues must be
             * visible, which existed only as a `Log::critical`.
             *
             * `reason` is truncated to 32 characters by `StockMovement::record()`, so it is a short
             * machine token; the channel and the external order are already on the order's note and
             * on the claim row, which is where a reader looks for them.
             */
            $this->stock->decrementProductStock(
                $this->productFor($storeId, (int) $line['product_id']),
                $line['quantity'],
                true,
                false,
                ['store_id' => $storeId, 'order_id' => (int) $order->id, 'reason' => 'channel_import']
            );
        }

        /*
         * THE LINK. A claim with no link is "seen and not finished"; this is what makes it finished,
         * and it is what a later import of the same external order reads to answer ALREADY_IMPORTED.
         *
         * **ITS `false` IS THROWN ON RATHER THAN DISCARDED, AND DISCARDING IT WAS A MONEY DEFECT.**
         * By this file's own design a committed order whose claim did NOT link is a RESUMABLE claim,
         * so the next press of the button would write a second order and decrement the stock again.
         * Throwing here rolls the whole transaction back -- no order, no decrement, the claim left
         * exactly as it was -- and the caller answers `REFUSED_WRITE_FAILED`, which is a state a
         * retry can act on. `claim()` and `ChannelImportExceptions::record()` both take care to
         * distinguish written from not-written; this is the third place that has to.
         *
         * Scoped by `$storeId`, so the UPDATE cannot stamp this order's id onto another store's
         * claim row -- which is the write half of the shared-namespace collision.
         */
        if (! $this->ledger->linkTo($code, $shop, $externalId, 'orders', (int) $order->id, $storeId)) {
            throw new RuntimeException(
                'the channel order was written but its claim could not be linked, so the write is rolled back'
            );
        }

        return (int) $order->id;
    }

    /**
     * This store's own product, or null.
     *
     * NAMES `store_id`, because `Product` is not in `scoped_models` and `Product::find($id)` reaches
     * every tenant's catalogue — the S19 stock drain. A matched line resolving to a foreign product
     * would decrement somebody else's stock and put their product's name on this order.
     * `withoutGlobalScopes()` so the answer is the TABLE's and not whichever tenant happens to be
     * resolved, which is the rule CLAUDE.md gives for assertions and holds just as well for a read
     * a money path depends on.
     */
    private function productFor(int $storeId, int $productId): ?Product
    {
        return Product::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->whereKey($productId)
            ->first();
    }

    /** This store's own variant SKU → its product, or null. */
    private function productForSku(int $storeId, string $sku): ?int
    {
        $rows = $this->db->select(
            'SELECT product_id FROM product_variants WHERE sku = ? AND store_id = ? ORDER BY id LIMIT 1',
            [$sku, $storeId]
        );

        return $rows === [] ? null : (int) $rows[0]->product_id;
    }

    /**
     * The channel's own product id → this store's product, through the mapping table the existing
     * catalogue importers already write.
     *
     * The table and column are declared per channel in {@see PRODUCT_MAPPINGS} and the name is never
     * built from the channel code, which would be a table name made of caller-supplied data.
     * `Schema::hasTable()` first, because a module that was never installed has no table and that is
     * "no mapping" rather than an error.
     */
    private function productForChannelReference(int $storeId, string $code, string $reference): ?int
    {
        $mapping = self::PRODUCT_MAPPINGS[$code] ?? null;

        if ($mapping === null || ! $this->db->getSchemaBuilder()->hasTable($mapping['table'])) {
            return null;
        }

        $id = $this->db->table($mapping['table'])
            ->where('store_id', $storeId)
            ->where('module', 'product')
            ->where($mapping['column'], $reference)
            ->orderBy('id')
            ->value('original_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The tenant's own root user. See `writeOrder()` for why this is not `auth()->id()`.
     *
     * Read through `Store` rather than `$this->db` because the honest predicate here is the store's
     * PRIMARY KEY, and `ChannelOutboundSyncTest`'s tenant census is right to refuse a raw statement
     * against a table that names no `store_id` -- the exemption would have to be written down, and
     * an Eloquent read needs none. `Store` is in neither `scoped_models` nor any global scope, so
     * `withoutGlobalScopes()` is documentation rather than effect, and it says which.
     */
    private function ownerOf(int $storeId): int
    {
        return (int) (Store::withoutGlobalScopes()->whereKey($storeId)->value('created_by') ?? 0);
    }

    /** The store's own currency code, used only when the channel names none. */
    private function storeCurrency(int $storeId): string
    {
        $rows = $this->db->select(
            "SELECT value FROM settings WHERE store_id = ? AND name = 'defult_currency' LIMIT 1",
            [$storeId]
        );

        return $rows === [] ? '' : (string) $rows[0]->value;
    }

    /** @return array{outcome: string, order_id: null, unmatched: int} */
    private function answer(string $outcome): array
    {
        return ['outcome' => $outcome, 'order_id' => null, 'unmatched' => 0];
    }
}
