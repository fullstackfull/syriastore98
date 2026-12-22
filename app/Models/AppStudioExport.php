<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-ii) — one generation request and its result
 * (design §4.1/§4.2).
 *
 * NOT `Cachable` (operational state machine; the §1 cached-model census lists it).
 *
 * INVARIANTS enforced by the `booted` guard:
 *  - IDENTITY NEVER CHANGES (I-3): `project_id`, `revision_id`, `template_version`, `generator_version`
 *    are set at insert and may never be updated — an export references exactly one revision and one
 *    template version.
 *  - RESULT HASHES ARE WRITTEN ONCE (I-4): `source_tree_sha256`, `template_tree_sha256`,
 *    `manifest_sha256`, `archive_sha256` may go from null to a value, but a non-null value may never
 *    change. Regeneration after expiry is a NEW row (which must reproduce the same `source_tree_sha256`).
 *
 * The mutable fields are the lifecycle ones (`state`, `attempts`, lease/claim, timestamps,
 * `failure_class`, `issues_json`, `last_error`, `download_count`, `dedupe_key`). `dedupe_key` is cleared
 * to NULL on terminal failure/expiry so a retry is not blocked (I-3).
 *
 * TENANCY — not store-scoped itself; reached only through its owning project (the service authorises the
 * project first, §4.6). Holds NO secret: hashes, sizes, a private storage path and state only — never a
 * signing secret or Firebase Admin key (Amendment 04 boundary).
 */
class AppStudioExport extends Model
{
    use HasFactory;

    public const STATE_QUEUED = 'queued';
    public const STATE_CLAIMED = 'claimed';
    public const STATE_RUNNING = 'running';
    public const STATE_SUCCEEDED = 'succeeded';
    public const STATE_FAILED = 'failed';
    public const STATE_EXPIRED = 'expired';

    /** The states in which `dedupe_key` is held (I-3); outside these it is NULL. */
    public const LIVE_STATES = [self::STATE_QUEUED, self::STATE_CLAIMED, self::STATE_RUNNING, self::STATE_SUCCEEDED];

    private const IDENTITY = ['project_id', 'revision_id', 'template_version', 'generator_version'];

    private const WRITE_ONCE = ['source_tree_sha256', 'template_tree_sha256', 'manifest_sha256', 'archive_sha256'];

    protected $table = 'app_studio_exports';

    /** Every field is assigned explicitly by the service; nothing is mass-assignable. */
    protected $guarded = ['*'];

    protected $casts = [
        'issues_json' => 'array',
        'attempts' => 'integer',
        'archive_size' => 'integer',
        'file_count' => 'integer',
        'download_count' => 'integer',
        'deliver_after' => 'datetime',
        'lease_expires_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (AppStudioExport $export): void {
            foreach (self::IDENTITY as $field) {
                if ($export->isDirty($field)) {
                    throw new RuntimeException("app_studio_exports {$field} is immutable (I-3); an export references one revision/template.");
                }
            }

            foreach (self::WRITE_ONCE as $field) {
                if ($export->isDirty($field) && $export->getOriginal($field) !== null) {
                    throw new RuntimeException("app_studio_exports {$field} is written once at success (I-4).");
                }
            }
        });
    }

    public function project()
    {
        return $this->belongsTo(AppStudioProject::class, 'project_id');
    }

    public function revision()
    {
        return $this->belongsTo(AppStudioRevision::class, 'revision_id');
    }

    /** Is a build of this project waiting or running? A merchant's builds are made one at a time. */
    public static function inFlight(int $projectId): bool
    {
        return self::where('project_id', $projectId)
            ->whereIn('state', [self::STATE_QUEUED, self::STATE_CLAIMED, self::STATE_RUNNING])
            ->exists();
    }

    /** The idempotency key for a live export over (revision, template version, generator version). */
    public static function dedupeKey(int $revisionId, string $templateVersion, string $generatorVersion): string
    {
        return hash('sha256', $revisionId . '|' . $templateVersion . '|' . $generatorVersion);
    }
}
