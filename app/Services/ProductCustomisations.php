<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ProductCustomisation;
use App\Models\ProductCustomisationValue;
use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * `PRD-003` — THE ONE PLACE A PRODUCT'S CUSTOMISATION FIELDS ARE READ AND ANSWERED.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY METHOD TAKES `$storeId` FIRST, AND IT IS REQUIRED
 * -------------------------------------------------------------------------------------------------
 *
 * Not defaulted to `getCurrentStore()`, for the reason `MerchantPermissions::names()` gives for the
 * same choice: a default is the mistake that cannot be seen at the call site. `getCurrentStore()`
 * reads the DEFAULT guard (`web`), so it is null on every storefront request and answers for the
 * wrong tenant for a merchant who also holds a shopper session — and `Product` is not in
 * `config/tenancy.php`'s `scoped_models`, so no global scope would catch it. Making the caller
 * name the store makes the mistake unavailable rather than merely documented.
 *
 * And the store must come from the PRINCIPAL or the ROUTE, never from `$request->store_id`: a
 * predicate built from caller-supplied input is not a tenant check, it compares the caller's own
 * two values, and that shape has produced four separate defects in this repository.
 *
 * -------------------------------------------------------------------------------------------------
 * `record()` RETURNS A REASON PER FIELD RATHER THAN A BOOLEAN
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md lists *a refusal asserted without its reason* among the ways a test passes for the
 * wrong reason: "nothing was stored" is also what a crash, an earlier rule or a missing fixture
 * produces. So each refusal names which rule refused, the shopper gets a message that says what to
 * change, and a mutant that swaps WHICH rule fires — rather than whether one does — is caught.
 *
 * -------------------------------------------------------------------------------------------------
 * THERE IS NO PRICE HERE, AND THAT IS `PRD-004` / `PRICE-003`
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing in this service reads, writes or computes an amount. `PRD-004` asks for the
 * customisation's price in the ORDER RECORD; that column belongs on
 * {@see ProductCustomisationValue}, beside the two snapshots this service already writes, and is
 * owned by another workstream. `record()` is where it would be captured — one line beside
 * `label_snapshot` — which is why the answer row is per BASKET LINE and not per order.
 */
final class ProductCustomisations
{
    /** The field is required and the shopper left it empty. */
    public const REASON_REQUIRED = 'required';

    /** This field is not offered on this product, in this store. Covers the cross-tenant case. */
    public const REASON_NOT_OFFERED = 'not_offered';

    /** Past the ceiling the merchant set for this field. */
    public const REASON_TOO_LONG = 'too_long';

    /** Not one of the options the merchant offers. */
    public const REASON_NOT_AN_OPTION = 'not_an_option';

    /** The value is not of this field's type at all — a colour that is not a colour. */
    public const REASON_UNREADABLE = 'unreadable';

    /** The memo behind {@see available()}. Null means "not asked yet". */
    private static ?bool $available = null;

    /**
     * Whether `PRD-003`'s tables are present.
     *
     * BOTH, not either: the migration's statements are not transactional, so a partial run leaves
     * a prefix. Every entry point asks this first, which makes a half-run leave the feature ABSENT
     * rather than half-wired.
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            self::$available = Schema::hasTable('product_customisations')
                && Schema::hasTable('product_customisation_values');
        }

        return self::$available;
    }

    /** For a test or a console command that creates or drops the tables inside one process. */
    public static function forget(): void
    {
        self::$available = null;
    }

    /**
     * The fields this product OFFERS, in the merchant's order.
     *
     * Offered means `status = 1`. A withdrawn field keeps its past answers readable and stops
     * being shown — which is why withdrawing is a status and not a delete.
     *
     * @return Collection<int, ProductCustomisation>
     */
    public static function forProduct($storeId, $productId): Collection
    {
        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($productId)) {
            return collect();
        }

        return ProductCustomisation::query()
            ->where('product_customisations.store_id', (int) $storeId)
            ->where('product_customisations.product_id', (int) $productId)
            ->where('product_customisations.status', 1)
            ->orderBy('product_customisations.position')
            ->orderBy('product_customisations.id')
            ->get();
    }

    /**
     * Every field of this product, offered or withdrawn — the MERCHANT'S own editing list.
     *
     * Separate from {@see forProduct()} rather than a flag on it, because the shopper-facing read
     * and the merchant-facing read are different questions and a boolean argument is how they come
     * to be answered by the same call at the wrong moment.
     *
     * @return Collection<int, ProductCustomisation>
     */
    public static function allForProduct($storeId, $productId): Collection
    {
        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($productId)) {
            return collect();
        }

        return ProductCustomisation::query()
            ->where('product_customisations.store_id', (int) $storeId)
            ->where('product_customisations.product_id', (int) $productId)
            ->orderBy('product_customisations.position')
            ->orderBy('product_customisations.id')
            ->get();
    }

    /** This store's field with this id, or null. Never another store's. */
    public static function find($storeId, $id): ?ProductCustomisation
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);

        if ($key === false || ! self::available() || ! self::resolvable($storeId)) {
            return null;
        }

        return ProductCustomisation::query()
            ->where('product_customisations.store_id', (int) $storeId)
            ->where('product_customisations.id', $key)
            ->first();
    }

    /**
     * RECORD A SHOPPER'S ANSWERS FOR ONE BASKET LINE.
     *
     * THE FIELDS ARE LOOKED UP FROM THE PRODUCT AND THE STORE, NEVER FROM THE POSTED KEYS. A posted
     * id that is not among them is refused as {@see REASON_NOT_OFFERED} — which is the same
     * refusal another tenant's field gets, deliberately, because from the shopper's side they are
     * the same fact and distinguishing them in the message would disclose that the row exists.
     *
     * @param  array<int|string, mixed>  $answers  posted `customisation id => value`
     * @return array{stored: int, errors: array<int,string>}  errors keyed by field id
     */
    public static function record($storeId, $productId, $cartId, array $answers): array
    {
        $errors = [];
        $stored = 0;

        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($cartId)) {
            return ['stored' => 0, 'errors' => $errors];
        }

        $fields = self::forProduct($storeId, $productId);
        $offered = $fields->keyBy('id');

        // A posted key naming a field this product does not offer. Named here rather than ignored:
        // silently dropping it is how a shopper's engraving disappears without a message.
        foreach ($answers as $postedId => $ignored) {
            $key = filter_var($postedId, FILTER_VALIDATE_INT);

            if ($key === false || ! $offered->has($key)) {
                $errors[(int) $postedId] = self::REASON_NOT_OFFERED;
            }
        }

        foreach ($fields as $field) {
            $raw = $answers[$field->id] ?? null;

            // A file answer is a path and is written by the upload path, not by this method — see
            // the class header. Nothing to judge here.
            if (CustomisationFieldType::storesAFile($field->type)) {
                continue;
            }

            $clean = CustomisationFieldType::cleanValue($field->type, is_string($raw) ? $raw : '');

            if ($clean === null) {
                /*
                 * NULL IS TWO DIFFERENT FACTS AND THEY GET DIFFERENT REASONS: nothing was sent, or
                 * something was sent and the type refused it. Collapsing them would tell a shopper
                 * who typed a bad colour that they left it blank.
                 */
                $sentSomething = is_string($raw) && trim($raw) !== '';

                if ($sentSomething) {
                    $errors[(int) $field->id] = self::REASON_UNREADABLE;

                    continue;
                }

                if ($field->isRequired()) {
                    $errors[(int) $field->id] = self::REASON_REQUIRED;

                    continue;
                }

                // Optional and unanswered: clear any previous answer rather than keeping a stale one.
                self::clear($storeId, $cartId, (int) $field->id);

                continue;
            }

            $ceiling = (int) $field->max_length;

            // mb_strlen, not strlen: four Arabic letters are eight bytes, and a byte ceiling would
            // refuse a name that fits — to Arabic-speaking merchants only.
            if ($ceiling > 0 && mb_strlen($clean) > $ceiling) {
                $errors[(int) $field->id] = self::REASON_TOO_LONG;

                continue;
            }

            if (CustomisationFieldType::needsOptions($field->type)
                && ! CustomisationFieldType::offers($field->optionList(), $clean)
            ) {
                $errors[(int) $field->id] = self::REASON_NOT_AN_OPTION;

                continue;
            }

            self::put($storeId, $cartId, $field, ['value' => $clean, 'file_path' => null]);
            $stored++;
        }

        return ['stored' => $stored, 'errors' => $errors];
    }

    /**
     * Record a FILE answer, whose path the caller has already had judged by `StoredPathPolicy`.
     *
     * SEPARATE FROM `record()` ON PURPOSE. A path is not a value: it is produced by an upload and
     * judged by `App\Services\StoredPathPolicy`, which is this repository's one authority on a
     * stored path. Taking a path through the same door as free text would mean one of those two
     * rules being applied to the wrong rows.
     */
    public static function recordFile($storeId, $cartId, ProductCustomisation $field, string $path): bool
    {
        if (! self::available()
            || ! self::resolvable($storeId)
            || ! self::resolvable($cartId)
            || (int) $field->store_id !== (int) $storeId
            || ! CustomisationFieldType::storesAFile($field->type)
        ) {
            return false;
        }

        self::put($storeId, $cartId, $field, ['value' => null, 'file_path' => $path]);

        return true;
    }

    /**
     * Write one answer, replacing any previous answer to the same field on the same line.
     *
     * THROUGH ELOQUENT, NOT `DB::table()`. CLAUDE.md records three measured false readings from a
     * raw write leaving an Eloquent read — route-model binding included — serving the pre-write
     * row for the rest of the process. `updateOrCreate` also means the pivot's unique key
     * (`cart_id, customisation_id`) is never violated by a double-submitted form.
     *
     * @param  array{value: string|null, file_path: string|null}  $payload
     */
    private static function put($storeId, $cartId, ProductCustomisation $field, array $payload): void
    {
        ProductCustomisationValue::updateOrCreate(
            [
                'cart_id' => (int) $cartId,
                'customisation_id' => (int) $field->id,
            ],
            [
                'store_id' => (int) $storeId,
                'product_id' => (int) $field->product_id,
                'order_id' => null,
                // THE SNAPSHOTS. What the field was called and what type it was, now. Never read
                // back through the live definition — see ProductCustomisationValue's docblock.
                'label_snapshot' => (string) $field->label,
                'type_snapshot' => (string) CustomisationFieldType::normalise($field->type),
                'value' => $payload['value'],
                'file_path' => $payload['file_path'],
            ]
        );
    }

    /** Remove an answer to one field on one basket line. */
    private static function clear($storeId, $cartId, int $fieldId): void
    {
        ProductCustomisationValue::query()
            ->where('store_id', (int) $storeId)
            ->where('cart_id', (int) $cartId)
            ->where('customisation_id', $fieldId)
            ->delete();
    }

    /**
     * The answers on one basket line.
     *
     * @return Collection<int, ProductCustomisationValue>
     */
    public static function forCart($storeId, $cartId): Collection
    {
        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($cartId)) {
            return collect();
        }

        return ProductCustomisationValue::query()
            ->where('product_customisation_values.store_id', (int) $storeId)
            ->where('product_customisation_values.cart_id', (int) $cartId)
            ->orderBy('product_customisation_values.id')
            ->get();
    }

    /**
     * The answers on one order — what the merchant has to make.
     *
     * @return Collection<int, ProductCustomisationValue>
     */
    public static function forOrder($storeId, $orderId): Collection
    {
        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($orderId)) {
            return collect();
        }

        return ProductCustomisationValue::query()
            ->where('product_customisation_values.store_id', (int) $storeId)
            ->where('product_customisation_values.order_id', (int) $orderId)
            ->orderBy('product_customisation_values.product_id')
            ->orderBy('product_customisation_values.id')
            ->get();
    }

    /**
     * RE-POINT this store's basket answers at the order they became. Returns how many moved.
     *
     * ONE ROW FOR THE WHOLE LIFE OF AN ANSWER, rather than a copy: two records of one engraving
     * can disagree, and the one the merchant reads would then depend on which query they ran.
     *
     * THE STORE PREDICATE IS WHY THIS TAKES A LIST OF CART IDS RATHER THAN SWEEPING. The caller
     * knows which lines became this order; this method refuses any of them that belong to another
     * store, so a crafted or stale cart id cannot pull a foreign answer onto this order.
     *
     * @param  list<int|string>  $cartIds
     */
    public static function attachCartToOrder($storeId, array $cartIds, $orderId): int
    {
        if (! self::available() || ! self::resolvable($storeId) || ! self::resolvable($orderId)) {
            return 0;
        }

        /*
         * THE DESTINATION ORDER MUST BE THIS STORE'S, and that is a SECOND question from the one
         * the row predicate below answers.
         *
         * `Order` carries no `StoreScope` and no `config/tenancy.php` entry, so nothing in the
         * framework compares an order id with a store -- an id is just an integer here. The
         * `where('store_id', …)` on the value rows stops another store's ANSWERS being swept up;
         * it says nothing about where they are swept TO. Without this limb, store A's own answers
         * could be stamped with store B's order id, and `forOrder()` -- which filters by store --
         * would then show store A rows under an order number store A does not own while store B's
         * read of its own order shows nothing.
         *
         * EXISTENCE AND OWNERSHIP ARE BOTH ASSERTED, because `orders.store_id` is NULLABLE: a
         * guard that only compared the column would pass for a row that is not there, and a
         * legacy order with no store cannot have a per-product customisation anyway -- this
         * feature postdates every such row. Fails closed: an unmoved answer is still an answer on
         * a basket, which a later checkout can move once it names an order that exists.
         *
         * Eloquent and not `DB::table()`: a read through the model layer shares the cache the
         * writes below invalidate, so a fixture that creates the order through the model cannot
         * be served a pre-insert miss here.
         */
        $ownsOrder = Order::query()
            ->where('orders.id', (int) $orderId)
            ->where('orders.store_id', (int) $storeId)
            ->exists();

        if (! $ownsOrder) {
            return 0;
        }

        $ids = [];

        foreach ($cartIds as $cartId) {
            $key = filter_var($cartId, FILTER_VALIDATE_INT);

            if ($key !== false && $key > 0) {
                $ids[] = $key;
            }
        }

        if ($ids === []) {
            return 0;
        }

        $moved = 0;

        /*
         * THROUGH ELOQUENT, one row at a time, rather than a single builder `update()`. The rows
         * are at most a basket's worth, and a model write flushes the model cache while a builder
         * write on `DB::table()` would not — CLAUDE.md's three measured false readings. The
         * `cart_id` is nulled in the same save, so a row can never answer to both a basket line
         * and an order.
         */
        foreach (ProductCustomisationValue::query()
            ->where('store_id', (int) $storeId)
            ->whereIn('cart_id', $ids)
            ->whereNull('order_id')
            ->get() as $row) {
            $row->order_id = (int) $orderId;
            $row->cart_id = null;
            $row->save();

            $moved++;
        }

        return $moved;
    }

    /** A positive integer identifier. Blank, null and non-numeric all answer false — fail closed. */
    private static function resolvable($value): bool
    {
        return $value !== null
            && $value !== ''
            && filter_var($value, FILTER_VALIDATE_INT) !== false
            && (int) $value > 0;
    }
}
