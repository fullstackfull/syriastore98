<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-i) — the result of a generator `--check` run over a
 * project's draft (design §4.1). Project-scoped data; transient (pruned after 7 days, §6.2).
 *
 * NOT `Cachable` (operational state; the §1 cached-model census lists it).
 *
 * `issues_json` carries only code/field/severity — never manifest content, never a secret. A check is
 * mutable only while `pending`: once `finished_at` is set the row is a frozen result and a `booted`
 * guard refuses further mutation, so a passed/failed verdict cannot be rewritten.
 *
 * TENANCY — not store-scoped itself (reached only through its owning project); the service authorises
 * the project first (explicit 403) and never binds a check id from request input (§4.6).
 */
class AppStudioCheck extends Model
{
    use HasFactory;

    public const STATE_PENDING = 'pending';
    public const STATE_PASSED = 'passed';
    public const STATE_FAILED = 'failed';

    protected $table = 'app_studio_checks';

    /** Identity (`project_id`, `requested_by`) is assigned by the service; only result fields fill. */
    protected $fillable = [
        'draft_sha256',
        'template_version',
        'generator_version',
        'state',
        'issues_json',
        'finished_at',
    ];

    protected $casts = [
        'issues_json' => 'array',
        'finished_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (AppStudioCheck $check): void {
            // Once a check has finished, its verdict is frozen.
            if ($check->getOriginal('finished_at') !== null) {
                throw new RuntimeException('app_studio_checks is immutable once finished.');
            }
        });
    }

    public function project()
    {
        return $this->belongsTo(AppStudioProject::class, 'project_id');
    }
}
