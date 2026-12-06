<?php

namespace App\Support\Channels;

/**
 * `P04-CH-01` OBLIGATION 4 — ONE EXTERNAL ORDER, NORMALISED, WITH NO I/O AT ALL.
 * =================================================================================================
 *
 * *«استيراد الطلبات الخارجية دون تكرار»* — §04-G's fourth bullet. `ExternalOrderImport` is the
 * deduplication claim, `ChannelOrderImporter` is the import, and this is the SHAPE they both work
 * on: a channel's own order, read into one vocabulary, before anything touches a database.
 *
 * **NO I/O, NO DATABASE, NO REQUEST, NO TENANT.** The same separation `ProductBundle` has from
 * `ProductBundleDefinitions`: this class holds the reading rules and nothing else, so every refusal
 * below is provable without a fixture and the importer's own tests never have to build a payload
 * through a provider. It deliberately does NOT know which store it is for — the tenant is the
 * importer's, resolved from the authenticated principal, and a payload that carried one would be a
 * tenant key made of caller-supplied data, which CLAUDE.md records four defects from.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * EVERY FIELD OF AN EXTERNAL PAYLOAD IS UNTRUSTED DATA, INCLUDING THE NUMBERS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A provider's JSON is not a form this application validated. So:
 *
 *   - **A QUANTITY IS A POSITIVE INTEGER OR THE PAYLOAD IS REFUSED.** `filter_var` with
 *     `FILTER_VALIDATE_INT` and not `is_numeric`, which *"accepts `'5.9'` and rejects `'5abc'`,
 *     while MySQL coerces `'5abc'` to row 5"*. A zero or negative quantity on an order line is not
 *     a line, and a fractional one cannot be multiplied exactly into a total.
 *   - **A PRICE IS NON-NEGATIVE AND EXACTLY REPRESENTABLE**, judged by the money engine
 *     (`OrderTotalReconciler::amountsMatch()`'s own `tryToMinorUnits()` does the arithmetic later);
 *     here the test is only that it is numeric and not negative. A negative line price is a refund,
 *     which is a different document, and `0` is allowed because a channel really does ship free
 *     gifts as lines.
 *   - **THE CLAIMED TOTAL IS KEPT AND NEVER TRUSTED.** It is what the channel says the shopper
 *     paid, and the importer reconciles it against the lines through `OrderTotalReconciler`, which
 *     is the same treatment `OrderController::store()` gives a merchant-posted total: *"the posted
 *     figure is still reconciled against the computed one, so a divergence is MEASURED rather than
 *     silently discarded"*. A payload with no total at all is accepted — some channels send none —
 *     and the reconciler then has nothing to disagree with.
 *   - **EVERY STRING IS LENGTH-CAPPED HERE**, at the width of the column it eventually reaches.
 *     `channel_import_line_exceptions.external_sku` is `varchar(191)`, and on MySQL in strict mode
 *     an over-long value is an ERROR while SQLite's type affinity enforces no length at all — so a
 *     payload that works in the suite and fails in production is exactly CLAUDE.md's hidden-engine
 *     defect class. Capped with `mb_substr`, never `substr`: a byte cut through a UTF-8 sequence is
 *     itself a write error on MySQL and invisible on SQLite.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * A LINE WITHOUT AN IDENTIFIER GETS ITS POSITION, AND THAT IS NOT A FALLBACK TO SHRUG AT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `external_line_ref` is part of `channel_import_line_exceptions`' unique key, and **MySQL allows
 * any number of NULLs in a unique index** — so a line with no reference would be recorded again on
 * every retry and the merchant's list would grow by one row per attempt. A channel that supplies no
 * line id therefore gets the line's 0-based position, which is stable for a payload that has not
 * changed. It is recorded as `pos:<n>` rather than as a bare number so that a channel whose own
 * line ids happen to be small integers cannot collide with it.
 */
final class ExternalOrderPayload
{
    /** The width of every `varchar(191)` column a payload value can reach. */
    private const TEXT = 191;

    /**
     * @param  list<array{ref: string, sku: ?string, name: ?string, quantity: int, unit_price: string}>  $lines
     * @param  array<string, string>  $customer
     */
    private function __construct(
        private readonly string $externalOrderId,
        private readonly array $lines,
        private readonly ?string $claimedTotal,
        private readonly string $tax,
        private readonly string $delivery,
        private readonly string $currencyCode,
        private readonly array $customer,
        private readonly ?string $placedAt
    ) {
    }

    /**
     * Read a payload in this platform's own normalised shape, or null when it is not one.
     *
     * NULL AND NOT AN EXCEPTION, so a malformed payload is a refusal the importer reports with a
     * reason rather than a 500 on an inbound path. {@see ChannelOrderImporter::REFUSED_MALFORMED}
     * is what a caller sees.
     *
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): ?self
    {
        $externalId = self::text($raw['external_order_id'] ?? null);

        if ($externalId === null) {
            return null;
        }

        $lines = [];
        $position = -1;

        foreach (is_array($raw['lines'] ?? null) ? $raw['lines'] : [] as $rawLine) {
            $position++;

            if (! is_array($rawLine)) {
                return null;
            }

            $quantity = filter_var($rawLine['quantity'] ?? null, FILTER_VALIDATE_INT);

            if ($quantity === false || $quantity < 1) {
                // Not "treat it as one": a quantity nobody can read is a line nobody can price,
                // and guessing it would put a figure on a commercial record that the channel
                // never stated.
                return null;
            }

            $price = $rawLine['unit_price'] ?? null;

            if (! is_numeric($price) || (float) $price < 0) {
                return null;
            }

            $lines[] = [
                'ref' => self::text($rawLine['ref'] ?? null) ?? 'pos:' . $position,
                'sku' => self::text($rawLine['sku'] ?? null),
                /*
                 * THE CHANNEL'S OWN PRODUCT ID, WHICH IS NOT THE SKU AND IS OFTEN THE ONLY ONE
                 * THERE IS. A Shopify line's `sku` is frequently empty -- it is whatever the
                 * merchant typed into the variant -- while its `product_id` always is not, and
                 * `shopify_conections` / `woocommerce_conections` are keyed on exactly that id.
                 * Carried separately from `sku` because they are different namespaces and
                 * `ChannelOrderImporter::matchLines()` asks different tables about each.
                 */
                'external_product_ref' => self::text($rawLine['external_product_ref'] ?? null),
                'name' => self::text($rawLine['name'] ?? null),
                'quantity' => $quantity,
                'unit_price' => (string) $price,
            ];
        }

        if ($lines === []) {
            // An order with no lines is not an order. Refused rather than imported as an empty one,
            // which would be a zero-total record nobody can explain.
            return null;
        }

        $total = $raw['total'] ?? null;

        if ($total !== null && ! is_numeric($total)) {
            return null;
        }

        return new self(
            $externalId,
            $lines,
            $total === null ? null : (string) $total,
            self::money($raw['tax'] ?? null),
            self::money($raw['delivery'] ?? null),
            self::currency($raw['currency'] ?? null),
            self::customerFrom(is_array($raw['customer'] ?? null) ? $raw['customer'] : []),
            self::text($raw['placed_at'] ?? null)
        );
    }

    /**
     * Read SHOPIFY's own order shape.
     *
     * The one provider in this repository with a real inbound ORDER read capability:
     * `ShopifyAdminApi::get()` already exists and reads any admin path — what was missing was a
     * caller asking for `orders.json` rather than `products.json`. The field names below are
     * Shopify's Admin REST order object as the existing product importers' sibling endpoints use
     * it, and the mapping is kept HERE rather than in the importer so that a second provider is a
     * second method on this class and not a second importer.
     *
     * **`variant_id` IS DELIBERATELY NOT CARRIED, AND `product_id` IS.** Three namespaces are in
     * play and only two of them are answerable here: `sku` is the merchant's own code in both
     * systems, which is why it is the key the merchant can also answer by hand; `product_id` is
     * what `shopify_conections` maps to a local product, so it is the key an automatic match can
     * use; and `variant_id` is mapped by nothing in this repository, so resolving a line by it
     * would be a lookup against a column that does not hold it. Both of the first two travel as
     * `sku` and `external_product_ref`, and `ChannelOrderImporter::matchLines()` tries them in
     * that order.
     *
     * @param  array<string, mixed>  $order
     */
    public static function fromShopifyOrder(array $order): ?self
    {
        $lines = [];

        foreach (is_array($order['line_items'] ?? null) ? $order['line_items'] : [] as $item) {
            if (! is_array($item)) {
                return null;
            }

            $lines[] = [
                'ref' => isset($item['id']) ? (string) $item['id'] : null,
                'sku' => $item['sku'] ?? null,
                'external_product_ref' => $item['product_id'] ?? null,
                'name' => $item['title'] ?? ($item['name'] ?? null),
                'quantity' => $item['quantity'] ?? null,
                'unit_price' => $item['price'] ?? null,
            ];
        }

        $address = is_array($order['shipping_address'] ?? null)
            ? $order['shipping_address']
            : (is_array($order['billing_address'] ?? null) ? $order['billing_address'] : []);

        return self::fromArray([
            'external_order_id' => $order['id'] ?? null,
            'lines' => $lines,
            'total' => $order['total_price'] ?? null,
            'tax' => $order['total_tax'] ?? null,
            'delivery' => self::shopifyShipping($order),
            'currency' => $order['currency'] ?? null,
            'placed_at' => $order['created_at'] ?? null,
            'customer' => [
                'first_name' => $address['first_name'] ?? null,
                'last_name' => $address['last_name'] ?? null,
                'email' => $order['email'] ?? null,
                'telephone' => $address['phone'] ?? ($order['phone'] ?? null),
                'address' => trim((string) ($address['address1'] ?? '') . ' ' . (string) ($address['address2'] ?? '')),
                'city' => $address['city'] ?? null,
                'state' => $address['province'] ?? null,
                'country' => $address['country'] ?? null,
                'postcode' => $address['zip'] ?? null,
            ],
        ]);
    }

    public function externalOrderId(): string
    {
        return $this->externalOrderId;
    }

    /** @return list<array{ref: string, sku: ?string, external_product_ref: ?string, name: ?string, quantity: int, unit_price: string}> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** What the CHANNEL says the shopper paid. Never trusted: reconciled against the lines. */
    public function claimedTotal(): ?string
    {
        return $this->claimedTotal;
    }

    public function tax(): string
    {
        return $this->tax;
    }

    public function delivery(): string
    {
        return $this->delivery;
    }

    public function currencyCode(): string
    {
        return $this->currencyCode;
    }

    /** @return array<string, string> */
    public function customer(): array
    {
        return $this->customer;
    }

    public function placedAt(): ?string
    {
        return $this->placedAt;
    }

    /**
     * Shopify reports shipping as a LIST of priced lines, not a field.
     *
     * Summed as a string through plain float arithmetic and formatted at the money scale, because
     * the figure then goes through `OrderTotalReconciler`, which refuses anything it cannot
     * represent exactly — so an artefact here is caught there rather than stored.
     *
     * @param  array<string, mixed>  $order
     */
    private static function shopifyShipping(array $order): string
    {
        $sum = 0.0;

        foreach (is_array($order['shipping_lines'] ?? null) ? $order['shipping_lines'] : [] as $line) {
            if (is_array($line) && is_numeric($line['price'] ?? null)) {
                $sum += (float) $line['price'];
            }
        }

        return number_format($sum, 4, '.', '');
    }

    /** @param  array<string, mixed>  $raw */
    private static function customerFrom(array $raw): array
    {
        $out = [];

        foreach ([
            'first_name', 'last_name', 'email', 'telephone',
            'address', 'city', 'state', 'country', 'postcode',
        ] as $field) {
            $out[$field] = self::text($raw[$field] ?? null) ?? '';
        }

        return $out;
    }

    /**
     * A scalar as capped text, or null when it is absent or not a scalar.
     *
     * `mb_substr` AND NOT `substr`: the cap is the width of a `varchar(191)`, which MySQL counts in
     * CHARACTERS, and a byte cut through a UTF-8 sequence is itself a write error on MySQL and
     * invisible on SQLite. An array or object answers null rather than being stringified — a
     * provider that nests where we expect a scalar is a payload we do not understand.
     *
     * @param  mixed  $value
     */
    private static function text($value): ?string
    {
        if ($value === null || is_array($value) || is_object($value) || is_bool($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, self::TEXT);
    }

    /** @param  mixed  $value */
    private static function money($value): string
    {
        return is_numeric($value) && (float) $value >= 0 ? (string) $value : '0';
    }

    /**
     * A currency code, or the empty string.
     *
     * NOT DEFAULTED TO THE STORE'S CURRENCY HERE, because this class does not know the store. The
     * importer supplies the store's own code when the channel names none, which keeps the
     * substitution in the one place that can be right about it.
     *
     * @param  mixed  $value
     */
    private static function currency($value): string
    {
        $code = strtoupper((string) (self::text($value) ?? ''));

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : '';
    }
}
