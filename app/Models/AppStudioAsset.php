<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2b) — a content-addressed asset blob of a project
 * (design §4.1/§4.3): an icon, an onboarding image, or a Firebase client file. Addressing is PER
 * PROJECT (unique `project_id, sha256, kind`), never global — one merchant must not learn another holds
 * an identical file (§4.3).
 *
 * NOT `Cachable` (operational/audited state, like `AuditLog`; the §1 cached-model census lists it).
 *
 * IMMUTABILITY (§4.2 I-5): assets are never overwritten; a `booted` guard throws on update/delete and
 * the table has no `updated_at`. Deletion is only by retention (§6.2), never a mutation here; no purge of
 * assets exists yet, and `app_studio.max_project_asset_bytes` bounds what a project can keep.
 *
 * SECRET DISCIPLINE (§4.4): `meta` holds ONLY the parsed non-secret summary of a Firebase client file
 * (project id/number, application id, package/bundle id, bucket) — never the API key inside the file,
 * never a service-account or private key (those are refused at upload and their bytes discarded). The
 * row stores a storage path and a digest, never the bytes.
 *
 * TENANCY — not store-scoped itself (no `store_id`; reached only through its owning project). The service
 * resolves+authorises the project first and then its assets; an asset id is never bound from request
 * input (§4.6, the guard-class trap).
 */
class AppStudioAsset extends Model
{
    use HasFactory;

    public const KIND_IMAGE = 'image';
    public const KIND_FIREBASE_ANDROID = 'firebase_android';
    public const KIND_FIREBASE_IOS = 'firebase_ios';
    /** Artwork the platform produced from an upload when a revision was frozen; never uploaded, never listed. */
    public const KIND_DERIVED = 'derived';

    public $timestamps = false;

    protected $table = 'app_studio_assets';

    /** Immutable; every field is assigned explicitly by the service, nothing caller-fillable. */
    protected $guarded = ['*'];

    protected $casts = [
        'meta' => 'array',
        'size_bytes' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('app_studio_assets is immutable (I-5); assets are never overwritten.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('app_studio_assets is deleted only by retention (§6.2), not by a model delete.');
        });
    }

    public function project()
    {
        return $this->belongsTo(AppStudioProject::class, 'project_id');
    }
}
