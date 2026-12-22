<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2a) — a FROZEN, immutable snapshot of a project's
 * configuration (§4.1). An export is built from a revision, never from the live draft (§4.2 I-2).
 *
 * NOT `Cachable` (operational/audited state, like `AuditLog`; the §1 cached-model census lists it).
 *
 * IMMUTABILITY (§4.2 I-1): a revision is append-only. A `booted` guard throws on `update` and `delete`
 * (which also stops `Model::save()` on a loaded row and the query-builder mass `update`/`delete` that
 * route through model events is NOT caught — those are refused at the service by never issuing them).
 * The table has no `updated_at`. A correction is a NEW revision whose `parent_revision_id` points at the
 * old one. `created_at` is set explicitly at insert.
 *
 * TENANCY — deliberately NOT store-scoped itself (the table has no `store_id`, §4.1). A revision is
 * reached ONLY through its project; `AppStudioProjectService` resolves+authorises the project (scope +
 * explicit 403) and then its revisions via the relationship, never by binding a revision id from
 * request input (§4.6, the guard-class trap).
 */
class AppStudioRevision extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'app_studio_revisions';

    /**
     * Identity and content are assigned explicitly by the service at freeze time, never mass assigned —
     * a revision carries no caller-fillable field (it is immutable once written).
     */
    protected $guarded = ['*'];

    protected $casts = [
        'revision_no' => 'integer',
        'manifest_schema_version' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('app_studio_revisions is append-only (I-1); write a new revision.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('app_studio_revisions is append-only (I-1); revisions are never deleted.');
        });
    }

    public function project()
    {
        return $this->belongsTo(AppStudioProject::class, 'project_id');
    }

    public function parent()
    {
        return $this->belongsTo(AppStudioRevision::class, 'parent_revision_id');
    }
}
