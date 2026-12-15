<?php

namespace App\Http\Controllers;

use App\Models\PlatformMaintenanceAnnouncement;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Control\AnnouncementAudience;
use App\Support\Control\FeatureControl;
use App\Support\Control\MaintenanceAnnouncements;
use App\Support\Control\PlatformChangeLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PHASE 06 `CTRL-003` — THE OPERATOR WRITES, SCHEDULES AND WITHDRAWS A MAINTENANCE ANNOUNCEMENT.
 * =================================================================================================
 *
 * `CTRL-003`'s second limb. The table's docblock carries the schema decisions,
 * `MaintenanceAnnouncements` the resolution, `x-ss.maintenance-notice` the merchant's side, and
 * this is the operator's.
 *
 * TWO ROUTES, NOT SEVEN. One GET that lists everything and carries the form, one POST that takes
 * an `action`. A resource controller would put `create`, `edit` and `destroy` on the gate for no
 * gain: there is nothing to create on a separate page (the form is three fields and two dates),
 * and there is **no destroy at all** — `MaintenanceAnnouncements::withdraw()` unpublishes, because
 * the words the platform published and the times it published them are the record somebody asks
 * for after an incident. That is `CTRL-004`'s shape applied to this surface, and the absence of a
 * delete is asserted rather than left to be noticed.
 *
 * THE GATE IS IDENTITY, NOT A PERMISSION — `PlatformOperatorOnly` on the routes and the same test
 * again in both actions. The reasoning is `PlatformFeatureControlController`'s verbatim, and the
 * predicate is copied character-for-character from it for the reason that file states: a second
 * SPELLING of an operator test is how `PlatformOperatorOnly` came to admit `' super admin'` while
 * every other check refused it. `instanceof User` comes FIRST and the order is the control.
 *
 * NO STORE IS RESOLVED ANYWHERE IN THIS FILE. An announcement reaches every tenant, so there is no
 * subject to resolve — and `getCurrentStore()` answers the hardcoded literal 1 for a `super
 * admin`, so a handler that asked would silently attribute a platform announcement to one tenant.
 *
 * THE WRITE ROUTE DROPS `xss`, AND HERE IT IS THE `platform/site-content` CASE EXACTLY. This route's
 * entire purpose is to carry PROSE the operator typed about tonight's maintenance, and
 * `App\Http\Middleware\XSS` deletes `['&lt;', '&gt;', 'javascript', 'alert']` from every string it
 * sees — so "we are fixing the javascript error on the checkout page" would publish as "we are
 * fixing the  error on the checkout page", to every merchant on the platform, with nothing to say
 * it had happened. What stops markup reaching a reader is Blade's `{{ }}` in the component and on
 * this screen, and `MaintenanceAnnouncementTest` proves that escaping rather than asserting it.
 */
class PlatformMaintenanceController extends Controller
{
    public function index(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        return view('platform.maintenance', [
            'announcements' => MaintenanceAnnouncements::all(),
            'severities' => PlatformMaintenanceAnnouncement::SEVERITIES,
            /*
             * `J45`. THE AUDIENCE CHOICES, AND THE PILOT GROUPS THAT ACTUALLY EXIST.
             *
             * The group list comes from `FeatureControl::pilotGroups()` -- the groups with at least
             * one member -- so the operator picks a group that exists rather than retyping a slug.
             * It is a CONVENIENCE and not the validation: a slug may legitimately be typed for a
             * group about to be populated, which the form allows and says so. The store and plan
             * axes are the other way round and `apply()` refuses an id no row carries, because
             * those are rows that either exist or do not.
             */
            'audiences' => AnnouncementAudience::ALL,
            'pilotGroups' => FeatureControl::pilotGroups(),
            /*
             * THIS SUBJECT'S CHANGES AND NOT THE WHOLE FEED. `PlatformChangeLog::recent()` would
             * put feature-flag rollouts on an announcements screen, where every row an operator
             * reads is one they have to decide is irrelevant. `forSubjectType()` exists for this
             * and takes no key, because an announcement has no name -- its `subject_key` is its id.
             */
            'changes' => PlatformChangeLog::forSubjectType(PlatformChangeLog::SUBJECT_ANNOUNCEMENT, 15),
        ]);
    }

    public function apply(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        $validated = $request->validate([
            'action' => 'required|string|in:save,publish,withdraw',
            'id' => 'nullable|integer|min:1',
            'title_en' => 'nullable|string|max:160',
            'title_ar' => 'nullable|string|max:160',
            'body_en' => 'nullable|string|max:20000',
            'body_ar' => 'nullable|string|max:20000',
            'severity' => 'nullable|string|in:' . implode(',', PlatformMaintenanceAnnouncement::SEVERITIES),
            /*
             * `date` AND NOT `date_format`, because the control is `datetime-local` and browsers
             * post `Y-m-d\TH:i` -- sometimes with seconds, sometimes without. A `date_format` rule
             * pinned to one of those shapes refuses the other browser, which is a refusal nobody
             * can reproduce. `after_or_equal` is the only ORDERING rule: an end before a start is
             * a window that can never open, and the operator should be told at the form rather
             * than discover it when no merchant sees the notice.
             */
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after_or_equal:starts_at',
            /*
             * `J45`. A CLOSED LIST FOR THE AXIS AND A LENGTH FOR THE KEY, AND NOTHING MORE HERE.
             *
             * `in:` is the whole validation the axis needs -- `AnnouncementAudience::ALL` is four
             * values. The KEY cannot be validated by a rule, because what makes it valid depends on
             * which axis was chosen: a store id must name a store, a plan id must name a plan, and a
             * pilot slug may legitimately name a group with no members yet. `refuseAnAudienceThatNamesNobody()`
             * below asks the question the rule cannot.
             */
            'audience_type' => 'nullable|string|in:' . implode(',', AnnouncementAudience::ALL),
            'audience_key' => 'nullable|string|max:191',
        ]);

        $actor = auth()->user();
        $action = (string) $validated['action'];
        $id = isset($validated['id']) ? (int) $validated['id'] : null;

        if ($action === 'save') {
            /*
             * AT LEAST ONE TITLE, IN EITHER LANGUAGE, OR THERE IS NOTHING TO ANNOUNCE.
             *
             * Not a `required` rule on both: the resolver falls back from one language to the
             * other on purpose, so demanding both would refuse the 2am announcement this surface
             * exists for. But an announcement with no title in EITHER language is skipped by
             * `live()` entirely -- it would be a published row that reaches nobody and looks
             * configured, which is the shape this whole workstream keeps refusing at the door.
             */
            if (trim((string) ($validated['title_en'] ?? '')) === ''
                && trim((string) ($validated['title_ar'] ?? '')) === '') {
                return redirect()->route('platform.maintenance.index')
                    ->with('error', __('An announcement needs a title in at least one language, or no merchant can see it.'));
            }

            $audienceRefusal = $this->refuseAnAudienceThatNamesNobody($validated);

            if ($audienceRefusal !== null) {
                return redirect()->route('platform.maintenance.index')->with('error', $audienceRefusal);
            }

            $retargetRefusal = $this->refuseARetargetOfSomethingAlreadySent($request, $validated, $id);

            if ($retargetRefusal !== null) {
                return redirect()->route('platform.maintenance.index')->with('error', $retargetRefusal);
            }

            MaintenanceAnnouncements::save($validated, $actor, $id);

            return redirect()->route('platform.maintenance.index')->with(
                'success',
                $id === null
                    ? __('The announcement is saved as a draft. No merchant sees it until it is published.')
                    : __('The announcement is updated.')
            );
        }

        if ($id === null) {
            return redirect()->route('platform.maintenance.index')
                ->with('error', __('That announcement no longer exists.'));
        }

        if ($action === 'publish') {
            $done = MaintenanceAnnouncements::publish($id, $actor);

            return redirect()->route('platform.maintenance.index')->with(
                $done ? 'success' : 'error',
                $done
                    ? __('The announcement is published. Merchants see it while it is inside its window.')
                    : __('That announcement no longer exists.')
            );
        }

        $done = MaintenanceAnnouncements::withdraw($id, $actor);

        return redirect()->route('platform.maintenance.index')->with(
            $done ? 'success' : 'error',
            $done
                ? __('The announcement is withdrawn. Its wording and its dates are kept, so it can be published again.')
                : __('That announcement no longer exists.')
        );
    }

    /**
     * `J45`. Refuse a RETARGET of an announcement merchants have already read. Null when it is fine.
     *
     * THE OWNER RULING, verbatim: *"an announcement already sent is not retargetable -- the setting
     * governs admission, never retrospect."* The reasoning is in
     * `MaintenanceAnnouncements::audienceIsFrozen()`, where the predicate lives; this is the half
     * the operator reads, and the half that exists because A RULE THE SCREEN ONLY ENFORCES IS A
     * RULE THE OPERATOR MEETS AS A REFUSAL. The picker is rendered disabled with the reason beside
     * it, so this message is the second line of defence for a form that was already open when the
     * announcement went out, or a request that did not come from the form at all.
     *
     * IT IS NOT THE ONLY ENFORCEMENT, and that is deliberate. `MaintenanceAnnouncements::save()`
     * keeps the stored audience whatever it is handed, so a caller that never reaches this handler
     * cannot retarget either. CLAUDE.md's `GAP-307` records what a handler-only check is worth.
     *
     * A SAVE THAT SAYS NOTHING ABOUT THE AUDIENCE IS NOT AN ATTEMPT TO RETARGET, which is why the
     * field's PRESENCE is tested before its value. An operator fixing a typo in a live notice, or
     * a client posting only the fields it changed, must not be refused for a field it never sent --
     * and silence is safe in both directions here, because the service keeps the stored audience
     * rather than taking the absent value as `everyone`.
     *
     * THE REFUSAL NAMES WHAT IS STILL POSSIBLE. "You cannot do that" would leave the operator with
     * a live notice aimed at the wrong audience and no idea what to do next; the sentence says the
     * wording and the dates are still editable and that a different audience means a new
     * announcement.
     *
     * @param  array<string, mixed>  $validated
     */
    private function refuseARetargetOfSomethingAlreadySent(Request $request, array $validated, ?int $id): ?string
    {
        if ($id === null) {
            return null;        // a new announcement has reached nobody yet
        }

        if (trim((string) $request->input('audience_type', '')) === '') {
            return null;        // the save says nothing about the audience; see the docblock
        }

        if (! MaintenanceAnnouncements::audienceIsFrozen($id)) {
            return null;
        }

        if (! MaintenanceAnnouncements::audienceWouldChange($validated, $id)) {
            return null;        // resubmitting the same audience changes nothing
        }

        return __('That announcement has already been sent, so who it reaches can no longer be changed. Its wording, its urgency and its dates can still be edited; to reach a different audience, write a new one.');
    }

    /**
     * `J45`. Refuse an audience that reaches nobody, with the reason. Null when the audience is fine.
     *
     * WHY THIS IS A HANDLER CHECK AND NOT A VALIDATION RULE. An `exists:` rule would need a
     * different table per axis, and the axis is a sibling field — so the rule would have to be
     * composed at runtime, which is the shape that silently validates against the wrong table when a
     * fifth axis arrives. Asking the three questions here, in one method, keeps them readable.
     *
     * AND IT IS A PRODUCT REQUIREMENT RATHER THAN HARDENING. An operator who aims a notice at store
     * `4242` and mistypes a digit gets a published announcement that looks configured and reaches
     * nobody — the exact failure this whole family keeps refusing at the door, and the one that
     * CLAUDE.md records as *"HTTP 200 on the dashboard, which a status-code assertion photographs as
     * the screen"* in a different costume. The window and the publication flag already have four
     * named states on this screen for the same reason.
     *
     * THE PILOT AXIS IS DELIBERATELY NOT SYMMETRICAL, and the asymmetry is the point. A store id and
     * a plan id are rows that exist or do not, so an id no row carries is a typo. A pilot group is a
     * SLUG THE OPERATOR INVENTS — `FeatureControl::addToPilotGroup()` creates the group by naming it
     * — so an empty group is a real intention ("announce to the ring I am about to populate") and
     * refusing it would make the axis unusable in the order an operator actually works. The screen
     * prints the current membership count beside the choice instead, which is the honest answer:
     * `0 stores` is information, not an error.
     *
     * NO REQUEST VALUE REACHES A TENANT PREDICATE HERE. These lookups ask *"does any row carry this
     * id"* — a platform-wide existence question asked by the platform operator about the platform.
     * They are not a tenant check and are not used as one: the tenant boundary is enforced on the
     * READ side, by `AnnouncementAudience::reaches()` against axes derived from the reader's own
     * store. CLAUDE.md records a predicate built from caller input being mistaken for a tenant check
     * as the cause of four defects, so the distinction is written down rather than assumed.
     *
     * @param  array<string, mixed>  $validated
     */
    private function refuseAnAudienceThatNamesNobody(array $validated): ?string
    {
        $type = AnnouncementAudience::normalise((string) ($validated['audience_type'] ?? ''));

        if (! AnnouncementAudience::needsKey($type) || $type === '') {
            return null;        // the whole platform names nobody in particular, by design
        }

        $key = AnnouncementAudience::normalise((string) ($validated['audience_key'] ?? ''));

        if ($key === '') {
            return __('Choose who the announcement is for, or leave it set to every merchant. A targeted announcement with nothing named reaches nobody.');
        }

        if ($type === AnnouncementAudience::STORE) {
            /*
             * `FILTER_VALIDATE_INT` AND NOT `is_numeric`. The skill records that `is_numeric`
             * accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5 in a
             * `WHERE id = ?` comparison -- so a key that is not strictly an integer must be refused
             * here rather than handed to the engine to interpret.
             */
            $storeId = filter_var($key, FILTER_VALIDATE_INT);

            if ($storeId === false || $storeId <= 0 || ! DB::table('stores')->where('id', $storeId)->exists()) {
                return __('No store has that identifier, so the announcement would reach nobody. Check the number and try again.');
            }

            return null;
        }

        if ($type === AnnouncementAudience::PLAN) {
            $planId = filter_var($key, FILTER_VALIDATE_INT);

            if ($planId === false || $planId <= 0 || ! DB::table('plans')->where('id', $planId)->exists()) {
                return __('No plan has that identifier, so the announcement would reach nobody. Check the number and try again.');
            }

            return null;
        }

        /* The pilot axis. See the method docblock for why an empty group is allowed. */
        return null;
    }

    /**
     * DEFENCE IN DEPTH, AND NOT A SECOND SPELLING OF THE ROUTE GATE.
     *
     * Copied character-for-character from `PlatformFeatureControlController` and
     * `SuperAdminResourcesController`. `RouteCollection::addToCollections()` keys on
     * method+domain+uri, so a later declaration of the same verb and URI REPLACES the earlier one
     * and silently drops its middleware — `GAP-268` found a real instance in `routes/web.php`.
     *
     * `instanceof User` FIRST, and the ORDER is the control: `UserPolicy::isOperator()` takes an
     * untyped `$actor` and reads `$actor->type`, and `customers` HAS a `type` column with `'type'`
     * in `Customer::$fillable`.
     */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403);
        }
    }
}
