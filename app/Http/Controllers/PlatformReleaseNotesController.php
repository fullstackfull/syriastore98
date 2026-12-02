<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Control\PlatformChangeLog;
use App\Support\Control\ReleaseNotes;
use Illuminate\Http\Request;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J46` — THE OPERATOR WRITES A RELEASE NOTE.
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * `App\Support\Control\ReleaseNotes` carries the reasoning for the second store; the migration
 * carries the schema decisions; `MerchantReleaseNotesController` is the merchant's side; this is the
 * operator's.
 *
 * TWO ROUTES, NOT SEVEN, AND NO `destroy` AT ALL — `PlatformMaintenanceController`'s shape, chosen
 * for its reasons rather than copied for symmetry. One GET that lists everything and carries the
 * form, one POST that takes an `action`. There is nothing to create on a separate page, and
 * withdrawing unpublishes because what the platform told its merchants about a release, and when,
 * is the record somebody asks for afterwards. That is `CTRL-004`'s shape applied here, and the
 * absence of a delete is asserted rather than left to be noticed.
 *
 * THE ID ARRIVES IN THE BODY, and that is load-bearing rather than incidental. With an `{id}` route
 * segment, `SubstituteBindings` — `web`-group middleware, which runs BEFORE route middleware — can
 * answer 404 ahead of the operator check, which is how a refusal test comes to be satisfied by a
 * route that never reached the guard. `PlatformMaintenanceController`'s docblock records the same
 * decision for the same reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE IS IDENTITY, NOT A PERMISSION, and the predicate is copied character-for-character.
 *
 * `PlatformOperatorOnly` on both routes AND the same test again in both actions. Every part of that
 * is deliberate and the reasoning is `PlatformFeatureControlController`'s verbatim:
 *
 *   - NOT `@can()` / `$user->can()`. Laratrust runs with `permissions_as_gates => false`, so both
 *     are ALWAYS FALSE and a gate written with them refuses everybody, operator included.
 *   - NOT `isAbleTo()` ALONE. There is no super-admin bypass here: the platform operator holds no
 *     Laratrust role, so `isAbleTo()` refuses the one person who may use this screen.
 *   - NOT A PERMISSION NAME AT ALL. A merchant mints their own roles through the product, so any
 *     permission name is substantially self-assignable — and the subject here is what the platform
 *     publishes to every tenant at once.
 *   - `UserPolicy::isOperator()` AND NOT A SECOND SPELLING OF IT. It is
 *     `strtolower(rtrim($type, ' '))`, matching MySQL's PAD SPACE: a TRAILING space is ignored by
 *     the engine and a LEADING one is not, so `' super admin'` is a non-operator to the database and
 *     must be one here too. A second spelling is how `PlatformOperatorOnly` once came to admit
 *     `' super admin'` while every other check refused it.
 *   - `instanceof User` FIRST, AND THE ORDER IS THE CONTROL. `UserPolicy::isOperator()` takes
 *     `$actor` untyped and reads `$actor->type`, and `customers` HAS a `type` column with `'type'`
 *     in `Customer::$fillable`, so a registration path that mass-assigns request input decides its
 *     value. CLAUDE.md records a `Customer` typed `super admin` reaching a real handler behind a
 *     gate whose HTTP tests were green.
 *
 * THE HANDLER REPEATS THE ROUTE'S TEST because `RouteCollection::addToCollections()` keys on
 * method+domain+uri, so a later declaration of the same verb and URI REPLACES the earlier one and
 * silently drops its middleware — `GAP-268` found a real instance in `routes/web.php`.
 *
 * NO STORE IS RESOLVED ANYWHERE IN THIS FILE. A release note is the platform's and reaches every
 * tenant, so there is no subject to resolve — and `getCurrentStore()` answers the hardcoded literal
 * `1` for a `super admin`, so a handler that asked would silently attribute a platform release note
 * to one tenant.
 *
 * THE WRITE ROUTE DROPS `xss`, AND THIS IS `platform/site-content`'s CASE EXACTLY. The route's
 * entire purpose is to carry PROSE the operator typed about a release, and `App\Http\Middleware\XSS`
 * deletes `['&lt;', '&gt;', 'javascript', 'alert']` from every string it sees — so "we fixed the
 * javascript error on the product form" would publish, to every merchant, as "we fixed the  error on
 * the product form", with nothing anywhere to say it had happened. `str_replace` is case-sensitive,
 * so "JavaScript" would survive and "javascript" would not. What stops markup reaching a reader is
 * Blade's `{{ }}` on both screens, and `ReleaseNotesSurfaceTest` drives a hostile title through the
 * real route to the real merchant screen and asserts the escaping rather than assuming it.
 */
class PlatformReleaseNotesController extends Controller
{
    public function index(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        return view('platform.release_notes', [
            'notes' => ReleaseNotes::all(),
            /*
             * THIS SUBJECT'S CHANGES AND NOT THE WHOLE FEED. `PlatformChangeLog::recent()` would put
             * feature-flag rollouts on a release-notes screen, where every row an operator reads is
             * one they have to decide is irrelevant. `forSubjectType()` exists for this and takes no
             * key, because a release note has no name -- its `subject_key` is its id.
             */
            'changes' => PlatformChangeLog::forSubjectType(PlatformChangeLog::SUBJECT_RELEASE_NOTE, 15),
        ]);
    }

    public function apply(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        $validated = $request->validate([
            'action' => 'required|string|in:save,publish,withdraw',
            'id' => 'nullable|integer|min:1',
            'version_label' => 'nullable|string|max:' . ReleaseNotes::MAX_VERSION_LABEL,
            'title_en' => 'nullable|string|max:160',
            'title_ar' => 'nullable|string|max:160',
            'body_en' => 'nullable|string|max:20000',
            'body_ar' => 'nullable|string|max:20000',
            /*
             * `date` AND NOT `date_format`, `PlatformMaintenanceController`'s measurement verbatim:
             * the control is `datetime-local` and browsers post `Y-m-d\TH:i` -- sometimes with
             * seconds, sometimes without -- so a `date_format` rule pinned to one shape refuses the
             * other browser, which is a refusal nobody can reproduce.
             */
            'released_at' => 'nullable|date',
        ]);

        $actor = auth()->user();
        $action = (string) $validated['action'];
        $id = isset($validated['id']) ? (int) $validated['id'] : null;

        if ($action === 'save') {
            /*
             * AT LEAST ONE TITLE, IN EITHER LANGUAGE, OR THERE IS NOTHING TO PUBLISH.
             *
             * Not a `required` rule on both: the merchant resolver falls back from one language to
             * the other on purpose, so demanding both would refuse a note written in one. But a
             * note with no title in EITHER language is skipped by `published()` entirely -- a
             * published row that reaches nobody and looks configured, which is the shape this whole
             * family refuses at the door.
             */
            if (trim((string) ($validated['title_en'] ?? '')) === ''
                && trim((string) ($validated['title_ar'] ?? '')) === '') {
                return redirect()->route('platform.release_notes.index')
                    ->with('error', __('A release note needs a title in at least one language, or no merchant can read it.'));
            }

            ReleaseNotes::save($validated, $actor, $id);

            return redirect()->route('platform.release_notes.index')->with(
                'success',
                $id === null
                    ? __('The release note is saved as a draft. No merchant reads it until it is published.')
                    : __('The release note is updated.')
            );
        }

        if ($id === null) {
            return redirect()->route('platform.release_notes.index')
                ->with('error', __('That release note no longer exists.'));
        }

        if ($action === 'publish') {
            $done = ReleaseNotes::publish($id, $actor);

            return redirect()->route('platform.release_notes.index')->with(
                $done ? 'success' : 'error',
                $done
                    ? __('The release note is published. Every merchant can read it.')
                    : __('That release note no longer exists.')
            );
        }

        $done = ReleaseNotes::withdraw($id, $actor);

        return redirect()->route('platform.release_notes.index')->with(
            $done ? 'success' : 'error',
            $done
                ? __('The release note is withdrawn. Its wording and its date are kept, so it can be published again.')
                : __('That release note no longer exists.')
        );
    }

    /** The platform operator and nobody else. See the class docblock for every part of this. */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403);
        }
    }
}
