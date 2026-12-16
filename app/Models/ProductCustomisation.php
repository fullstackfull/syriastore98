<?php

namespace App\Models;

use App\Support\Catalogue\CustomisationFieldType;
use App\Support\Catalogue\CustomisationSurcharge;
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
        /*
         * `PRICE-003` / `PRD-004`. The per-FIELD surcharge: "any engraving, +5.00". NULL means
         * nothing extra, which is what every field declared before this column existed carries, so
         * no configured product changed price when it arrived. A field whose options cost DIFFERENT
         * amounts carries them inside `options` instead, and the per-option amount wins — see
         * {@see \App\Support\Catalogue\CustomisationSurcharge::offeredFor()}, which is the only
         * place that precedence is decided.
         */
        'surcharge',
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
        /* NOT cast to `float`. Money crosses this boundary as a 2-dp STRING, because
           `0.1 + 0.2 !== 0.3` and a basket adds a surcharge per line before comparing the total
           with what the gateway was told. `decimal:2` keeps the string and fixes the scale. */
        'surcharge' => 'decimal:2',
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

    /**
     * WHAT THIS FIELD WOULD CHARGE for one chosen option, as a 2-dp string — the LIVE read.
     *
     * Delegates, and does not implement: {@see \App\Support\Catalogue\CustomisationSurcharge} is
     * the one place the per-option / per-field precedence lives, because a second copy of a
     * precedence rule is the hazard this repository keeps measuring. Called at ANSWER TIME only
     * (`ProductCustomisations::put()`); a basket read uses the recorded snapshot instead.
     */
    public function surchargeFor(?string $chosenValue): string
    {
        return CustomisationSurcharge::offeredFor($this, $chosenValue);
    }

    /**
     * The flat per-FIELD amount as a 2-dp string, `'0.00'` when there is none.
     *
     * NOT the same question as {@see isCharged()}, and the merchant list prints both because they
     * are different sentences: a flat amount is charged whatever the shopper answers, while an
     * amount on an OPTION is charged only when that option is the one chosen. A column that
     * collapsed the two would tell a merchant who priced four options that the field is free.
     */
    public function flatCharge(): string
    {
        return CustomisationSurcharge::cleanAmount($this->surcharge ?? null) ?? CustomisationSurcharge::NONE;
    }

    /** Whether the flat per-FIELD amount is set and positive. */
    public function hasFlatCharge(): bool
    {
        return CustomisationSurcharge::isCharged($this->flatCharge());
    }

    /** Whether ANY option on this field carries its own amount. */
    public function hasPricedOption(): bool
    {
        foreach ($this->optionList() as $option) {
            if (CustomisationSurcharge::isCharged((string) ($option[CustomisationSurcharge::KEY] ?? '0'))) {
                return true;
            }
        }

        return false;
    }

    /** Does this field cost anything at all, for any choice? For a screen deciding whether to say so. */
    public function isCharged(): bool
    {
        return $this->hasFlatCharge() || $this->hasPricedOption();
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
