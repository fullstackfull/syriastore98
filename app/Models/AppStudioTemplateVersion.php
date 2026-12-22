<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-i) — a registry entry for one version of a
 * generator template (design §4.1). PLATFORM-level (no `store_id`): it describes a template tree and the
 * generator/worker image that build it; an export references exactly one of these.
 *
 * NOT `Cachable` (operational registry state; the §1 cached-model census lists it).
 *
 * STATUS IS FORWARD-ONLY (§4.2 I-6): `draft` → `supported` → `deprecated` → `withdrawn`. A `booted`
 * guard refuses a status that moves backward. Once `supported`, `tree_sha256`, `generator_version` and
 * `image_ref` are FROZEN — a mistake is a NEW version, never an edit (so a build is reproducible). This
 * model is managed by the platform/operator (AB-06), not by a merchant; it is not store-scoped and no
 * merchant-facing door writes it.
 */
class AppStudioTemplateVersion extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUPPORTED = 'supported';
    public const STATUS_DEPRECATED = 'deprecated';
    public const STATUS_WITHDRAWN = 'withdrawn';

    /** Forward-only rank; a transition may not lower it. */
    private const RANK = [
        self::STATUS_DRAFT => 0,
        self::STATUS_SUPPORTED => 1,
        self::STATUS_DEPRECATED => 2,
        self::STATUS_WITHDRAWN => 3,
    ];

    protected $table = 'app_studio_template_versions';

    protected $fillable = [
        'template_id',
        'version',
        'status',
        'tree_sha256',
        'generator_version',
        'manifest_schemas',
        'capabilities',
        'toolchain',
        'image_ref',
        'released_at',
        'notes',
    ];

    protected $casts = [
        'manifest_schemas' => 'array',
        'capabilities' => 'array',
        'toolchain' => 'array',
        'released_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (AppStudioTemplateVersion $version): void {
            if ($version->isDirty('status')) {
                $from = self::RANK[$version->getOriginal('status')] ?? -1;
                $to = self::RANK[$version->status] ?? -1;
                if ($to < $from) {
                    throw new RuntimeException('app_studio_template_versions status is forward-only (I-6).');
                }
            }

            // Frozen once supported: a build must stay reproducible (I-6).
            $wasSupported = ($version->getOriginal('status') !== self::STATUS_DRAFT);
            foreach (['tree_sha256', 'generator_version', 'image_ref'] as $frozen) {
                if ($wasSupported && $version->isDirty($frozen)) {
                    throw new RuntimeException("app_studio_template_versions {$frozen} is frozen once supported (I-6); make a new version.");
                }
            }
        });
    }

    public function isUsable(): bool
    {
        return in_array($this->status, [self::STATUS_SUPPORTED, self::STATUS_DEPRECATED], true);
    }
}
