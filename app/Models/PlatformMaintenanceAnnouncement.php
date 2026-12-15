<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * PHASE 06 `CTRL-003` — one thing the platform is telling its merchants.
 *
 * DELIBERATELY NOT `Cachable`, against the grain of most models in this directory, and for
 * the reason its siblings give plus one of its own: **withdrawing an announcement has to take
 * effect at once.** The case that matters is an operator who published the wrong window, or
 * announced an outage that was then cancelled — a banner that keeps telling every merchant the
 * platform is going down in an hour, until a cache expires, is worse than no banner. And
 * `PlanController::update`'s docblock records that on production's non-taggable `database` store a
 * model-cache flush degrades to `Cache::flush()` over everything.
 *
 * NO GLOBAL SCOPE AND NO `store_id`, AND THAT IS STILL TRUE AFTER `J45` ADDED AN AUDIENCE. The row
 * belongs to the PLATFORM; `audience_type`/`audience_key` say who it is FOR, which is a different
 * thing from who owns it. A `store_id` would make the announcement tenant data and would put it
 * inside a global scope that `config/tenancy.php` does not list — so the resolver would silently
 * depend on `null_tenant => 'open'` for the operator's own screen. The audience is matched by
 * `App\Support\Control\AnnouncementAudience` against axes derived from the reader's own store.
 *
 * `CTRL-003` NAMES NO AUDIENCE AND THE OWNER ADDED ONE: the original decision text is three limbs
 * with no targeting axis, which is why none was invented, and `J45` instructed the axis afterwards.
 * The migration that adds the columns quotes both in order.
 */
class PlatformMaintenanceAnnouncement extends Model
{
    /** The quieter of the two, and what an unrecognised stored value reads as. */
    public const SEVERITY_NOTICE = 'notice';

    /** The operator saying this one matters. */
    public const SEVERITY_URGENT = 'urgent';

    public const SEVERITIES = [self::SEVERITY_NOTICE, self::SEVERITY_URGENT];

    protected $fillable = [
        'title_en', 'title_ar', 'body_en', 'body_ar',
        'severity', 'audience_type', 'audience_key',
        'starts_at', 'ends_at', 'is_published', 'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_published' => 'boolean',
        'created_by' => 'integer',
    ];

    /**
     * The severity, normalised, with anything unrecognised reported as `notice`.
     *
     * THE QUIET DIRECTION IS THE SAFE ONE HERE, and it is the opposite of the feature flag's.
     * `PlatformFeatureFlag::resolvedState()` reads an unrecognised value as `off` because an
     * availability control must fail closed. A corrupted severity has no security meaning at all —
     * so it fails towards the calmer badge, because a truncated column shouting "urgent" at every
     * merchant on the platform is the worse outcome of the two.
     */
    public function resolvedSeverity(): string
    {
        $severity = strtolower(trim((string) $this->getAttribute('severity')));

        return in_array($severity, self::SEVERITIES, true) ? $severity : self::SEVERITY_NOTICE;
    }

    /**
     * `J45`. The stored audience type as written, normalised, with an empty value read as `everyone`.
     *
     * DELIBERATELY NOT "VALIDATED" HERE, which is the difference from `resolvedSeverity()` above and
     * is worth stating because the two methods look alike and answer opposite questions. A severity
     * nobody recognises is reported as the quieter badge, because a corrupted column must not shout.
     * An AUDIENCE nobody recognises must not be reported as `everyone` for exactly the same reason —
     * that WOULD be the shout — so this method hands back whatever is stored and
     * `App\Support\Control\AnnouncementAudience::reaches()` reads an unrecognised value as reaching
     * nobody. The operator screen prints the raw value so the row can be repaired rather than left
     * silently unreachable.
     */
    public function resolvedAudienceType(): string
    {
        $type = strtolower(trim((string) $this->getAttribute('audience_type')));

        return $type === '' ? \App\Support\Control\AnnouncementAudience::EVERYONE : $type;
    }

    /** The plan id, store id or pilot-group slug this announcement names, normalised; '' for none. */
    public function resolvedAudienceKey(): string
    {
        return strtolower(trim((string) $this->getAttribute('audience_key')));
    }
}
