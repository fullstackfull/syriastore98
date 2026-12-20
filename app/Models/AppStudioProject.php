<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Phase 07 App Builder (Amendment 04, AB-03) — one application project per store.
 *
 * NOT `Cachable` on purpose: App Studio rows are operational/audited state (like `AuditLog`), and a
 * stale read of a project's `state` or `template_pin` would be a correctness hazard, not a speed win —
 * the reason CLAUDE.md §1's cached-model census lists it as an exception.
 *
 * Tenancy: `BelongsToStore` registers `StoreScope` and the model is on `config/tenancy.php`'s
 * `scoped_models`, so it filters by the resolved store. Because `null_tenant => 'open'` adds no
 * predicate when no tenant resolves, every caller MUST still assert ownership explicitly (a 403 on
 * mismatch) — `AppStudioProjectService` does, never relying on the scope alone (§4.6).
 *
 * `store_key` is `st_` + ULID, opaque and stable; it is generated once at creation and NEVER updated
 * (public app identity is separate from store identity). Only `state` and `template_pin` are mutable.
 */
class AppStudioProject extends Model
{
    use HasFactory, BelongsToStore;

    public const STATE_ACTIVE = 'active';
    public const STATE_SUSPENDED = 'suspended';
    public const STATE_ARCHIVED = 'archived';

    protected $table = 'app_studio_projects';

    /**
     * `store_id`, `owner_user_id` and `store_key` are assigned explicitly by the service, never mass
     * assigned, so an identity cannot be set from request data. Only the two mutable fields are
     * fillable.
     */
    protected $fillable = [
        'state',
        'template_pin',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
    ];

    /** Mint a fresh opaque store key (`st_` + ULID, 29 chars). */
    public static function newStoreKey(): string
    {
        return 'st_' . strtolower((string) Str::ulid());
    }

    public function draft()
    {
        return $this->hasOne(AppStudioDraft::class, 'project_id');
    }
}
