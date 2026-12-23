<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 07 App Builder (Amendment 04, AB-03) — the one mutable working draft of a project's
 * configuration (§4.1). Exactly one per project (`unique project_id`). `form_json` is the secret-free
 * dashboard model; it is validated and frozen into an immutable `AppStudioRevision` (a later slice)
 * rather than exported directly.
 *
 * NOT `Cachable` (operational/mutable state; a stale draft read would mislead a save).
 *
 * TENANCY — deliberately NOT store-scoped itself (the drafts table has no `store_id`, §4.1). A draft is
 * reached ONLY through its project, and `AppStudioProjectService` resolves+authorises the project first
 * (scope + explicit 403) and then its draft via the relationship. This is the §4.6 rule that the scope
 * is never the only tenant check; binding a draft by its own id from request input is refused.
 *
 * `row_version` is an optimistic-concurrency token: a save that carries a stale version is refused so
 * two dashboard tabs cannot silently overwrite each other.
 */
class AppStudioDraft extends Model
{
    use HasFactory;

    protected $table = 'app_studio_drafts';

    /*
     * `base_revision_id` is DELIBERATELY NOT fillable (tenant-authz review, AB-03). It points at an
     * `AppStudioRevision` that a later slice adds; until that slice validates the referenced revision
     * belongs to the SAME project/store, a mass-assignable `base_revision_id` would be a cross-tenant
     * pointer. The revision slice must set it by explicit property assignment after an ownership check.
     */
    protected $fillable = [
        'form_json',
        'form_schema_version',
    ];

    protected $casts = [
        'form_schema_version' => 'integer',
        'row_version' => 'integer',
    ];

    public function project()
    {
        return $this->belongsTo(AppStudioProject::class, 'project_id');
    }
}
