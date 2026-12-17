<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Control\ReleaseNotes;
use App\Support\Help\ContextualHelp;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GAP-1045` / `CTRL-003` / OWNER RULING `J46` — THE RELEASE NOTES, ON THE PHONE.
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * The merchant-readable surface shipped on the WEB only. `GAP-1045`: *"the three new platform and
 * merchant surfaces have no Flutter parity, so a merchant who only uses the app sees none of them"*
 * — `routes/api.php`'s `admin` group was untouched by that work. So an operator could publish what
 * the product now does and every app-only merchant would read nothing, which is the same shape
 * `SUPPORT-002` closed for announcements one requirement earlier and the reason that door exists.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAME READER THE WEB SCREEN USES, WHICH IS THE WHOLE POINT RATHER THAN A CONVENIENCE.
 *
 * `MerchantReleaseNotesController` calls `ReleaseNotes::published()`; so does this. Two readers over
 * one table is how two clients come to disagree about what the platform published, and `J45` taught
 * that at cost — the announcement audience was built into one of three readers and the other two
 * leaked for a commit. `ReleaseNotesSurfaceTest` declares every file that may reach the store and
 * what each may ask it, so this controller is in that safe set and is declared to ask for
 * `published()` and nothing else: `ReleaseNotes::all()` returns DRAFTS and carries no gate.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORISATION IS THE WEB SCREEN'S, REUSED RATHER THAN RE-DECIDED: AN AUTHENTICATED `User`.
 *
 * `MerchantReleaseNotesController::index()` gates on `auth('web')->user() instanceof User` and
 * nothing else, and the web route sits in `['auth','xss','setlocate','verified']`. **A PERMISSION
 * WOULD BE A DIFFERENT GATE, NOT A SAFER ONE**: CLAUDE.md records that a merchant creates their own
 * roles through the product, so a Laratrust permission is theirs to grant, and `isAbleTo()` alone
 * ALSO refuses the platform operator, who has no super-admin bypass. A release note is the platform
 * talking to the account; it is not a feature an admin grants. So the predicate is identity, here as
 * there, and a merchant's STAFF read what changed in the product too.
 *
 * `custom.auth` IS NOT THAT CHECK. CLAUDE.md: it logs a token's owner into whichever guard matches
 * the TOKENABLE CLASS, so a shopper's and a driver's token both PASS it on an `api/admin` route
 * while `auth('web')` stays null. The principal is therefore DERIVED from the guard by name and
 * tested with `instanceof User`, and **nothing in this handler reads an identifier from the
 * request** — there is none to read: a release note has no audience and no tenant, so every
 * merchant on the platform receives a byte-identical list.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL IS A 200 WITH `status: 0`, AND THAT IS A CONTRACT PROPERTY RATHER THAN A SHORTCUT.
 *
 * CLAUDE.md: `ApiResponser::error()` answers HTTP **200** with `{status: 0, …}` unless a code is
 * passed, **and the shipped Flutter app forces a logout on any 401**. A 401 here would log a
 * merchant out of the app because a driver's token reached a release-notes endpoint. The message is
 * the one `Api\MerchantHelpController` already sends, which repo B's `network/result.dart` NAMES as
 * what the backend sends when it refuses on permission.
 *
 * -------------------------------------------------------------------------------------------------
 * NO `limit` PARAMETER, AND THE ABSENCE IS DELIBERATE — SEE `GAP-1300`.
 *
 * `Api\MerchantHelpController` accepts one for announcements, and that door had to be rebuilt once
 * the `J45` audience arrived: filtering an already-truncated window let `N` minus the rows served
 * tell a caller how many of the platform's newest announcements were somebody else's. A release note
 * has no audience at all, so no such inference channel can exist here even in principle — and
 * passing no number at all is strictly better than passing one, because then **both clients ask for
 * the same list**, which is the single-reader argument one step on. `ReleaseNotes::published()`'s
 * own default is the page size, exactly as it is for the web screen.
 */
class MerchantReleaseNotesApiController extends Controller
{
    use ApiResponser;

    /**
     * What the platform has published about the product, newest release first.
     */
    public function index(Request $request): JsonResponse
    {
        $merchant = auth('web')->user();

        if (! $merchant instanceof User) {
            return $this->error([], __('You do not have permission to perform this action.'));
        }

        $locale = $this->locale($request, $merchant);

        return $this->success([
            'locale' => $locale,
            'release_notes' => $this->rows($locale),
        ], 'release notes');
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /**
     * The published notes, with `released_at` rendered for the wire.
     *
     * `ReleaseNotes::published()` hands back a `Carbon|null` because the web Blade formats it two
     * ways (`toDateString()` for the `<time datetime>` attribute, `TimelineMoment::formatDate()` for
     * the reader). A client cannot use either, so the date is flattened HERE rather than in the
     * shared reader: changing the reader would change the web screen, and `toDateTimeString()` is
     * the spelling `GET api/admin/announcements` already uses for `starts_at`/`ends_at`, so the app
     * has ONE date parser for both surfaces instead of two.
     *
     * AN ABSENT DATE TRAVELS AS `''`, NOT AS `null`. `released_at` is nullable — an operator may
     * publish a note before deciding its release date — and repo B reads every field through
     * `apiText()`, whose fallback is the empty string. Sending `null` would have each client decide
     * what a missing date renders as, which is the drift this payload exists to prevent.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $locale): array
    {
        $out = [];

        foreach (ReleaseNotes::published($locale) as $note) {
            $out[] = [
                'id' => (int) $note['id'],
                'version_label' => (string) ($note['version_label'] ?? ''),
                'title' => (string) ($note['title'] ?? ''),
                'body' => (string) ($note['body'] ?? ''),
                'released_at' => $note['released_at']?->toDateTimeString() ?? '',
            ];
        }

        return $out;
    }

    /**
     * The reader's language: what the app asked for if the platform ships it, else their panel
     * setting.
     *
     * THE APP'S LANGUAGE IS A DEVICE CHOICE THE SERVER CANNOT KNOW, which is why `lang` is accepted
     * at all — a merchant who set the app to Arabic must not read English release notes because
     * `users.language` still says `en`. It selects between the two locales the table has columns
     * for and nothing else: `ContextualHelp::normaliseLocale()` folds anything unrecognised, so this
     * is a presentation preference and not a predicate over data. `Api\MerchantHelpController`
     * resolves it the same way, from the same helper, for the same reason.
     */
    private function locale(Request $request, User $merchant): string
    {
        $asked = $request->query('lang');
        $asked = is_string($asked) ? trim($asked) : '';

        if ($asked !== '') {
            return ContextualHelp::normaliseLocale($asked);
        }

        return ContextualHelp::normaliseLocale((string) ($merchant->language ?? ''));
    }
}
