<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `PRD-003` — WHAT ONE SHOPPER ASKED FOR, ON ONE LINE OF ONE BASKET.
 *
 * The answer to a {@see ProductCustomisation}. It rides a cart line (`cart_id`) and is re-pointed
 * to the order (`order_id`) at checkout, so there is ONE row for the whole life of an answer
 * rather than a copy that can disagree with its original.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE TWO SNAPSHOTS ARE THE POINT, NOT DENORMALISATION FOR SPEED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `label_snapshot` and `type_snapshot` are what the field was CALLED and what TYPE it was at the
 * moment this was answered. A merchant renames "Engraving" to "Personalisation", or withdraws the
 * field entirely, and every past order must keep saying what the shopper was shown. Reading the
 * label back through the live definition would silently rewrite history — the same reason
 * `carts.product_name_snapshot` exists for a delisted product's name.
 *
 * **AND THAT IS ALSO WHY THE PRICE BELONGS HERE WHEN `PRD-004` LANDS.** *«حفظ خيارات التخصيص
 * والسعر في سجل الطلب»* — store the choice AND ITS PRICE in the order record — is one nullable
 * decimal column on this row, written by the same code that writes the two snapshots beside it,
 * because the charged amount is a fact about this answer and not about the live definition. It is
 * NOT added here: that column is `PRICE-003`'s object and is owned by another workstream. The row
 * being per LINE rather than per order is what gives it somewhere to go at all; an order-level
 * answer, which is what the two vendored tables store today, has nowhere to put a price belonging
 * to one line of a basket.
 *
 * `value` AND `file_path` ARE SEPARATE COLUMNS and not one overloaded column, because a path is
 * judged by `App\Services\StoredPathPolicy` and a free-text answer is not. One column holding both
 * would mean one of those two rules is being applied to the wrong rows.
 *
 * NOT `Cachable` and no `BelongsToStore` — the reasons are on {@see ProductCollection}. This one
 * has a third of its own: these rows are read while a basket is being changed, and a cached answer
 * to *"what is on this line"* is a wrong engraving on a real parcel.
 */
class ProductCustomisationValue extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'customisation_id',
        'product_id',
        'order_id',
        'cart_id',
        'label_snapshot',
        'type_snapshot',
        /*
         * `PRICE-003` / `PRD-004`. THE THIRD SNAPSHOT, and the basket's only input.
         *
         * The per-UNIT amount in force when the shopper answered, written by the same method that
         * writes the two snapshots beside it. The basket multiplies by the line's quantity and adds
         * the result; it never re-reads the live offer. What that buys is that the amount SHOWN and
         * the amount CHARGED are the same number by construction; what it costs is that raising a
         * price does not re-price an open basket, which is the correct side to err on for a quoted
         * extra and is what `carts.product_name_snapshot` already does for the product's own name.
         */
        'surcharge',
        'value',
        'file_path',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'customisation_id' => 'integer',
        'product_id' => 'integer',
        'order_id' => 'integer',
        'cart_id' => 'integer',
        /* A 2-dp STRING, not a float — see the column's note above and `CustomisationSurcharge`. */
        'surcharge' => 'decimal:2',
    ];

    public function customisation(): BelongsTo
    {
        return $this->belongsTo(ProductCustomisation::class, 'customisation_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * What a merchant's order screen prints for this answer.
     *
     * Reads the SNAPSHOT and never the live definition — see the class docblock. A file answer
     * prints its stored path's basename rather than the path, because the path is an internal
     * location and the shopper's own file name is the useful half.
     */
    public function displayValue(): string
    {
        if ((string) $this->type_snapshot === \App\Support\Catalogue\CustomisationFieldType::FILE) {
            return basename((string) $this->file_path);
        }

        return (string) $this->value;
    }
}
