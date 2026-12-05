<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `PRD-006`'s "ربطها بالثيمات" — WHERE A COLLECTION APPEARS ON A STORE'S SHOP FRONT.
 *
 * One row says: *in THIS store, under THIS theme, in THIS named slot, show THIS collection, at
 * THIS position, under THIS heading*. The migration's header gives the three measured reasons this
 * is a table rather than a key in `theme_customizes`, the key/value store that was the only
 * existing theme-side storage and had nothing for a collection to be linked to.
 *
 * `theme_id` IS THE THEME SLUG — `stylique`, `techzonix`, `greentic` — because that is what
 * `stores.theme_id` and `theme_customizes.theme_id` already hold. There is no `themes` table in
 * this repository. Writes are validated against `App\Support\Theme\ThemeFieldCatalog::themes()`,
 * the existing authority for *"a theme that really ships"*, and never against request input alone:
 * `stores.theme_id` is merchant-writable free text (`ThemeCustomizeController` writes
 * `$request->theme_id` guarded only by `isset()`, and an EMPTY STRING passes `isset`), so "the
 * store's current theme" is not a validated value either.
 *
 * NOT `Cachable` and no `BelongsToStore`, for the reasons on {@see ProductCollection}. The
 * storefront reads these with no authenticated principal, where a global scope adds nothing.
 */
class ProductCollectionPlacement extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'collection_id',
        'theme_id',
        'slot',
        'position',
        'status',
        'heading',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'collection_id' => 'integer',
        'position' => 'integer',
        'status' => 'integer',
    ];

    public function collection(): BelongsTo
    {
        return $this->belongsTo(ProductCollection::class, 'collection_id');
    }

    /** What the storefront prints above the row — the merchant's override, else the collection's name. */
    public function headingText(): string
    {
        $heading = trim((string) $this->heading);

        return $heading !== '' ? $heading : (string) ($this->collection->name ?? '');
    }
}
