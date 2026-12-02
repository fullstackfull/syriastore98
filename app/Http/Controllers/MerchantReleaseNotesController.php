<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Control\ReleaseNotes;
use App\Support\Help\ContextualHelp;

/**
 * PHASE 06 `CTRL-003` / OWNER RULING `J46` — WHAT CHANGED IN THE PRODUCT, AS THE MERCHANT READS IT.
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record **and** provide a separate
 * > merchant-readable release-notes surface where required by the original plan.
 *
 * This is the *separate merchant-readable surface*. `App\Support\Control\ReleaseNotes` carries the
 * reasoning for why it has its own store rather than a flag on the operator's audit record, and the
 * one-way arrow between them.
 *
 * -------------------------------------------------------------------------------------------------
 * NOT THE SAME SCREEN AS `merchant-announcements`, AND THE DISTINCTION IS WHY IT IS A SECOND ROUTE.
 *
 * A maintenance announcement says what is HAPPENING to the platform: an outage tonight, a window,
 * a severity, and — since `J45` — possibly an audience. A release note says what the PRODUCT now
 * does: platform-wide, dated by release rather than by window, with no severity and no audience at
 * all. Folding them would put rows answering to two different publication rules on one screen,
 * which `routes/web.php` records as *"how a cross-tenant read gets written by somebody who
 * reasonably assumed the other kind"* about the notification/announcement split one level up.
 *
 * NOT A SECOND READER EITHER. `ReleaseNotes::published()` is the only thing that reads the table for
 * a merchant, and this controller is its only caller. `J45` taught that lesson at cost: the
 * announcement audience was built into one of three readers of its table, and the other two leaked
 * for a commit. There is exactly one merchant reader here, and
 * `ReleaseNotesSurfaceTest::test_only_declared_files_reach_the_release_note_store` asserts it —
 * with `::test_the_merchant_door_only_asks_for_published_notes`, which is the half the census it
 * replaced could not see: a new CALLER of `ReleaseNotes::all()` (drafts, and no gate of its own)
 * inside an already-declared file.
 *
 * -------------------------------------------------------------------------------------------------
 * GET ONLY, AND NO WRITE OF ANY KIND.
 *
 * A merchant cannot dismiss, acknowledge or hide a release note. `merchant-announcements` records
 * the same decision for the same reason, and the absence is asserted.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRINCIPAL IS READ FROM THE `web` GUARD AND TESTED HERE, NOT INFERRED FROM THE ROUTE.
 *
 * `auth()->user()` reads the DEFAULT guard, which `CustomAuth` sets from a token's TOKENABLE
 * CLASS — so on a request carrying a shopper's token the default guard is `customers`, and a
 * defaulted read would hand this handler a `Customer`. The guard is named, and the handler tests
 * `instanceof User` itself rather than trusting the route group, because CLAUDE.md records that a
 * handler check behind an `abort()`ing middleware is invisible to an HTTP test.
 *
 * A REDIRECT RATHER THAN `abort(403)`, and keyed on a REASON rather than a status: there is no
 * "not found" branch here — the list is never missing — so the test asserts the LANDED PATH, which
 * is the sign-in screen. `MerchantAnnouncementController` records the identical choice.
 *
 * NO STORE IS RESOLVED, AND THAT IS NOT AN OVERSIGHT. A release note has no audience (see
 * `ReleaseNotes`' docblock on `J47`), so there is nothing to scope by — and every merchant gets a
 * byte-identical list, which `ReleaseNotesSurfaceTest` asserts by comparing two tenants' payloads
 * rather than by arguing it.
 */
class MerchantReleaseNotesController extends Controller
{
    public function index()
    {
        $merchant = auth('web')->user();

        if (! $merchant instanceof User) {
            return redirect()->route('login');
        }

        return view('release_notes.index', [
            'notes' => ReleaseNotes::published($this->locale($merchant)),
        ]);
    }

    /**
     * The reader's language.
     *
     * `app()->getLocale()` is what `SetLocate` already resolved for this request — session, cookie,
     * then `users.language` — so the panel's own answer is reused rather than a second rule written
     * beside it. `ContextualHelp::normaliseLocale()` folds it to one of the two the table has
     * columns for, and accepts a regional tag.
     */
    private function locale(User $merchant): string
    {
        $locale = (string) app()->getLocale();

        return ContextualHelp::normaliseLocale(
            $locale !== '' ? $locale : (string) ($merchant->language ?? '')
        );
    }
}
