<?php

namespace App\Models;

use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `PRD-003` — ONE CUSTOMISATION FIELD THIS PRODUCT OFFERS.
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * THE `product_id` COLUMN IS THE WHOLE POINT. The two vendored tables that collected a shopper's
 * text and file before this one — `checkout_additional_fields(order_id, …)` and
 * `checkout_attachments(product_order_id, attachment)` — have no product column, so a merchant
 * could say *"every order may carry one note"* and never *"this mug takes an engraving"*.
 *
 * NO PRICE COLUMN, AND THAT IS DELIBERATE. `PRD-004` asks for the customisation's price in the
 * order record and is `PRICE-003`'s object, owned by another workstream.
 * {@see CustomisationFieldType} names the two places a price lands when it does — a third key
 * inside this row's `options` JSON, or one nullable column here plus one on
 * {@see ProductCustomisationValue}. `ProductCustomisationSchema` REFUSES a migration that adds one
 * here without re-measuring, which is what keeps the two decisions from drifting apart silently.
 *
 * NOT `Cachable` and no `BelongsToStore` — the reasons are on {@see ProductCollection} and the row
 * is classified in `tests/Feature/Tenancy/TenantModelClassificationTest`. A bare
 * `ProductCustomisation::find($id)` therefore reaches every tenant's fields; read through
 * {@see \App\Services\ProductCustomisations} or write the predicate yourself.
 */
class ProductCustomisation extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'product_id',
        'type',
        'label',
        'help_text',
        'required',
        'position',
        'status',
        'max_length',
        'options',
    ];

    protected $casts = [
        'options' => 'array',
        'required' => 'boolean',
        'status' => 'integer',
        'position' => 'integer',
        'store_id' => 'integer',
        'product_id' => 'integer',
        'max_length' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(ProductCustomisationValue::class, 'customisation_id');
    }

    /**
     * The cleaned choice list, as a list of `{value, label}`.
     *
     * Read through {@see CustomisationFieldType::cleanOptions()} rather than off the column, so a
     * row written before a rule tightened — or by a future importer — still answers with values the
     * current rule accepts. A stored colour is re-judged by the shared colour rule here, which
     * means a swatch that would not survive a style sink never reaches one.
     *
     * @return list<array{value: string, label: string}>
     */
    public function optionList(): array
    {
        return CustomisationFieldType::cleanOptions($this->type, $this->options);
    }

    public function isRequired(): bool
    {
        return (bool) $this->required;
    }

    public function isOffered(): bool
    {
        return (int) $this->status === 1;
    }
}
