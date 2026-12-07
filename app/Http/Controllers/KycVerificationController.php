<?php

namespace App\Http\Controllers;

use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Models\Store;
use App\Models\User;
use App\Services\Kyc\KycAccess;
use App\Services\Kyc\KycAccessLog;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycDocumentStore;
use App\Services\Kyc\KycRefusal;
use App\Services\Kyc\KycRenewal;
use App\Services\Kyc\KycReview;
use App\Services\Kyc\KycReviewers;
use App\Services\Kyc\KycRoster;
use App\Services\Kyc\KycWithdrawalRestriction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * KYC-001…KYC-003 — THE DOORS. A MERCHANT'S OWN VERIFICATION, AND THE OPERATOR'S REVIEW QUEUE.
 * =================================================================================================
 *
 * EVERY HANDLER DERIVES ITS TENANT FROM THE PRINCIPAL OR FROM THE ROW, NEVER FROM REQUEST INPUT.
 * There is no `$request->store_id` anywhere in this file, and that is the single most productive
 * defect shape in this codebase: CLAUDE.md records a predicate built from caller-supplied input
 * producing four separate defects directly, and the `custom.auth` variant — a handler shaped
 * `if (! auth('customers')->user()) { $id = $request->some_id; }` — producing thirty-one more.
 *
 *   a merchant's own screens   the store comes from `KycAccess::ownStore(Auth::user())`, which
 *                              reads `current_store` AND VERIFIES THE PRINCIPAL OWNS IT, gives the
 *                              operator null rather than the fabricated store 1 that
 *                              `getCurrentStore()` returns for them, and gives a platform-rooted
 *                              principal null rather than a guess.
 *   a document or a record     the store comes from the ROW, and `KycAccess` is asked whether this
 *                              principal may reach that store. One predicate serves both the
 *                              merchant door and the operator door, so they cannot drift.
 *
 * THE HANDLER CHECKS AGAIN BEHIND THE ROUTE'S MIDDLEWARE, and that is not a second spelling of the
 * same gate. `RouteCollection::addToCollections()` keys on method+domain+uri, so a LATER declaration
 * of the same verb and URI replaces the earlier one and silently drops its middleware —
 * `OrderDocumentAccessGuard`'s docblock has the measured instance, where a vendored module
 * re-declared a host route and `Authenticate` disappeared with the action name unchanged.
 *
 * AND THE TESTS CALL `KycAccess`/`KycReview` DIRECTLY as well as through HTTP, because CLAUDE.md
 * records that *a handler-level check behind an `abort()`ing middleware is invisible to an HTTP
 * test*: the middleware answers 403 and the handler never runs, so the route answers 403 whether or
 * not the handler checks anything. `PlanController::planDisable` admitted a `Customer` typed
 * `super admin` behind a gate whose HTTP tests were green.
 *
 * A CROSS-TENANT DOCUMENT ANSWERS 404 AND STILL WRITES A REFUSAL ROW. Two separate decisions:
 *
 *   404 and not 403   a 403 would confirm that a document with that id exists, which for identity
 *                     papers is itself a disclosure (whose, and that they have one).
 *   a logged refusal  the status code tells the caller nothing and the trail tells the MERCHANT
 *                     everything: somebody asked for their document and was refused. That is
 *                     KYC-002's access log doing the job it exists for, and it is also why the
 *                     tests key their refusal assertions on the AUDIT ROW rather than on the
 *                     status — CLAUDE.md: *"a 302 from a missing row and a 302 from a gate are the
 *                     same status and opposite facts"*.
 *
 * 403 AND NEVER 401 for a signed-in principal who may not: repo B's `lib/network/network.dart`
 * maps any 401 to a forced logout that clears stored preferences.
 *
 * WHAT THIS CONTROLLER DOES NOT HAVE: a delete door. How long identity papers are kept, and what
 * happens to them when a store closes, is an owner decision (`D-P6-46`), and a destructive
 * operation on personal data is an escalation under this project's standing rules. A replaced
 * document is superseded, not removed.
 */
class KycVerificationController extends Controller
{
    /**
     * THE `Content-Type` THIS DOOR WILL SEND, BY EXTENSION. A FIXED MAP, NOT THE STORED COLUMN.
     *
     * `kyc_documents.mime` records what was received; it is not an instruction to a browser. Even
     * now that it is guessed from the bytes rather than taken from the client's claim, serving a
     * stored string as a response header would mean one row in a database decides what a reviewer's
     * browser does with a stranger's file. The map is the whole vocabulary this door can speak, and
     * anything outside it is `application/octet-stream` — which, with `attachment` and `nosniff`, is
     * a download and nothing else.
     *
     * Keyed on `config('kyc.accepted_extensions')`'s members. An extension the owner adds without a
     * row here is served as a download rather than rendered, which is the safe direction.
     *
     * @var array<string, string>
     */
    private const SERVED_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];

    /**
     * THE MERCHANT'S OWN VERIFICATION SCREEN — one card per authority, which is KYC-003 on screen.
     */
    public function index(Request $request)
    {
        $user = Auth::guard('web')->user();
        $storeId = KycAccess::ownStore($user);

        if ($storeId === null || ! KycAccess::permitsOwnDocuments($user, $storeId)) {
            abort(403);
        }

        $records = KycVerification::query()
            ->where('store_id', $storeId)
            ->orderBy('authority')
            ->get()
            ->keyBy('authority');

        $documents = KycDocument::query()
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->get()
            ->groupBy('authority');

        return view('kyc.index', [
            'storeId' => $storeId,
            'authorities' => KycAuthority::ALL,
            'records' => $records,
            'documents' => $documents,
            'dueForRenewal' => KycRenewal::dueForRenewal($storeId),
            'subjectTypes' => KycVerification::SUBJECT_TYPES,
            /*
             * `D-29`. The merchant reads the refusal on the screen that can CLEAR it, not only on
             * the money screen that refused. `$storeId` is `KycAccess::ownStore()`, resolved from
             * the principal above — the operator gets null there rather than the fabricated store 1
             * `getCurrentStore()` would hand them.
             */
            'kycWithdrawalsBlocked' => KycWithdrawalRestriction::blocks((int) $storeId),
            'kycWithdrawalRefusal' => KycWithdrawalRestriction::blocks((int) $storeId)
                ? KycWithdrawalRestriction::refusalMessage((int) $storeId)
                : '',
        ]);
    }

    /**
     * THE MERCHANT UPLOADS ONE DOCUMENT.
     *
     * The authority and the subject type are validated against the closed vocabularies, and the
     * store is the principal's. `document_kind` is checked by `KycDocumentStore` against
     * `config('kyc.document_kinds')`, whose two `store_syria` cells carry the owner's nine kinds
     * since `J31` (2026-11-30) and whose four other cells are deliberately `[]` — so this door
     * accepts a Store Syria paper and still refuses every payment-provider and government-licence
     * upload, which is the correct default for sensitive personal data nobody has asked for.
     * (Read *"ships EMPTY"* until 2026-12-06; the config was filled a week earlier.)
     */
    public function store(Request $request)
    {
        $user = Auth::guard('web')->user();
        $storeId = KycAccess::ownStore($user);

        if ($storeId === null || ! KycAccess::permitsOwnDocuments($user, $storeId)) {
            abort(403);
        }

        $validated = $request->validate([
            'authority' => ['required', 'string', 'in:' . implode(',', KycAuthority::ALL)],
            'subject_type' => ['required', 'string', 'in:' . implode(',', KycVerification::SUBJECT_TYPES)],
            'document_kind' => ['required', 'string', 'max:64'],
            'document' => ['required', 'file'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
        ]);

        try {
            $record = KycReview::recordFor(
                $storeId,
                $validated['authority'],
                $validated['subject_type'],
                $user instanceof User ? $user : null
            );

            KycDocumentStore::store(
                $record,
                $request->file('document'),
                $validated['document_kind'],
                $user instanceof User ? $user : null,
                [
                    'issued_on' => $validated['issued_on'] ?? null,
                    'expires_on' => $validated['expires_on'] ?? null,
                ]
            );
        } catch (KycRefusal $refusal) {
            return redirect()->route('kyc.index')->with('error', $refusal->getMessage());
        }

        return redirect()->route('kyc.index')->with('success', __('The document was stored.'));
    }

    /** The merchant says a record is ready to be looked at. */
    public function submit(Request $request, string $record)
    {
        $user = Auth::guard('web')->user();
        $found = $this->recordFor($user, $record);

        if ($found === null) {
            abort(404);
        }

        try {
            KycReview::submit($found, $user);
        } catch (KycRefusal $refusal) {
            return redirect()->route('kyc.index')->with('error', $refusal->getMessage());
        }

        return redirect()->route('kyc.index')->with('success', __('The record was submitted for review.'));
    }

    /**
     * SERVE THE BYTES — THE ONE PLACE A PRIVATE DOCUMENT LEAVES THE SERVER, and it writes the
     * access-log row in the same call because `KycDocumentStore::readForActor()` does.
     *
     * `Content-Disposition: attachment` AND A SERVER-CHOSEN FILENAME. The stored name is the secret
     * (see `KycDocument`'s docblock) so it is never in the response, and the client's own name is a
     * stranger's text that must not become a header verbatim — it is reduced to a safe base the same
     * way `PlatformUploadPolicy::storedName()` reduces an uploaded name. `attachment` rather than
     * `inline` because a document rendered in the browser on this application's own origin is a
     * document that can carry script there; the accepted list excludes SVG for the same reason.
     *
     * `X-Content-Type-Options: nosniff` so a browser does not re-decide the type from the bytes.
     */
    public function download(Request $request, string $document)
    {
        $user = Auth::guard('web')->user();
        $found = $this->documentFor($user, $document);

        if ($found === null) {
            abort(404);
        }

        try {
            $bytes = KycDocumentStore::readForActor($found, $user);
        } catch (KycRefusal $refusal) {
            abort(404, $refusal->getMessage());
        }

        $safeBase = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) pathinfo((string) $found->original_name, PATHINFO_FILENAME)), '_');
        $extension = strtolower((string) pathinfo((string) $found->original_name, PATHINFO_EXTENSION));
        $accepted = array_filter((array) config('kyc.accepted_extensions', []), 'is_string');

        $filename = ($safeBase !== '' ? $safeBase : 'document')
            . (in_array($extension, $accepted, true) ? '.' . $extension : '');

        return response($bytes, 200, [
            'Content-Type' => self::SERVED_TYPES[in_array($extension, $accepted, true) ? $extension : ''] ?? 'application/octet-stream',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * WHO HAS LOOKED AT THIS DOCUMENT — the merchant's own view of KYC-002's access log.
     *
     * THIS IS THE READER `AuditAttribution` WARNED ABOUT, in its own words: the historical rows
     * filed under store 1 *"becomes one the day a reader is added"*. So it is predicated on the
     * SUBJECT and on the STORE, and it can return nothing but rows about this one document.
     */
    public function accessLog(Request $request, string $document)
    {
        $user = Auth::guard('web')->user();
        $found = $this->documentFor($user, $document);

        if ($found === null) {
            abort(404);
        }

        return view('kyc.access-log', [
            'document' => $found,
            'entries' => KycAccessLog::forDocument($found)->limit(200)->get(),
        ]);
    }

    /**
     * THE OPERATOR'S CROSS-STORE REVIEW QUEUE. Operator only, and the route says so too.
     *
     * The `authority` filter is the ONE value this controller takes from the request, and it is
     * normalised against the closed vocabulary (`KycAuthority::normalise()` throws rather than
     * guesses) before it reaches a query. It narrows a list the operator may already see in full,
     * so it is a filter and not a tenant predicate — the distinction CLAUDE.md insists on.
     */
    public function queue(Request $request)
    {
        $user = Auth::guard('web')->user();

        if (! KycAccess::permitsAnyStore($user)) {
            abort(403);
        }

        /*
         * `J31`'s APPROVER LIMB — THE QUEUE IS SCOPED TO THE AUTHORITIES THIS PRINCIPAL MAY REVIEW.
         *
         * All three for the operator; a delegate's own set otherwise. Without this predicate
         * `KYC-003`'s separation would be worth nothing at the one door it matters most: a
         * `store_syria` delegate would read payment-provider records on the way past, and the
         * document link beside each row is a link to somebody's passport.
         *
         * `reviewableAuthorities()` returns EMPTY for a principal who may not review, which this
         * `whereIn` renders as "no rows" — the safe reading. That case is unreachable here because
         * `permitsAnyStore()` has already refused above, and relying on the order would be the
         * `GAP-307` shape, so the predicate is written to be correct on its own.
         */
        $reviewable = KycAccess::reviewableAuthorities($user);

        $query = KycVerification::query()
            ->whereIn('status', [KycVerification::SUBMITTED, KycVerification::IN_REVIEW])
            ->whereIn('authority', $reviewable)
            ->orderBy('submitted_at');

        $authority = $request->query('authority');

        if (is_string($authority) && $authority !== '' && KycAuthority::isKnown($authority)) {
            $query->where('authority', KycAuthority::normalise($authority));
        }

        $records = $query->limit(200)->get();

        /*
         * THE PLATFORM-WIDE PICTURE, beside the work queue rather than instead of it.
         *
         * The queue above reads `submitted`/`in_review`, so until 2026-12-06 an approved record left
         * this screen and was never shown on any operator surface again — and a LAPSED one did the
         * same, silently. `KycRoster`'s docblock carries the measurement and the tenancy statement:
         * every read in it is deliberately platform-wide, which is legitimate for this principal and
         * for no other, and this handler is its only caller. The authority filter is passed through
         * unvalidated ON PURPOSE because the roster drops it unless `KycAuthority::isKnown()` —
         * an allowlist of three constants. No store id crosses this boundary in either direction.
         */
        /*
         * THE PLATFORM-WIDE ROSTER IS THE OPERATOR'S ALONE, and that is a decision rather than an
         * oversight. `KycRoster::forOperator()` takes ONE authority filter, so for a delegate
         * holding two of the three it could only be right by accident — and its figures are
         * platform-wide counts of every tenant's compliance state, which is legitimate for the
         * principal who runs the platform and is not part of reviewing a queue. A delegate gets the
         * work; the operator gets the picture. An empty roster renders as the screen's own absence
         * state rather than as zeros, so nothing reads as "no lapses" when it means "not shown".
         */
        $isOperator = $user instanceof \App\Models\User && \App\Policies\UserPolicy::isOperator($user);

        $roster = $isOperator
            ? KycRoster::forOperator(null, is_string($authority) ? $authority : null)
            : null;

        $storeIds = $records->pluck('store_id')
            ->merge($roster === null ? [] : $roster['current']->pluck('store_id'))
            ->merge($roster === null ? [] : $roster['lapsed']->pluck('store_id'))
            ->merge($roster === null ? [] : $roster['lapsing']->pluck('store_id'))
            ->unique()
            ->all();

        /*
            THE RENEWALS LIST IS A SECOND, SEPARATE READ AND NOT A WIDENING OF THE QUEUE.
            ----------------------------------------------------------------------------
            The queue above is `submitted` + `in_review`, which is what REVIEWING means, and
            widening it to include lapsed approvals would put records with no pending decision in
            front of a reviewer. KYC-002's renewal clause needs the other list: what has run out, or
            is about to. `KycRenewal::lapsingForPlatform()` takes NO store id -- see its docblock --
            so there is no parameter on this path a request value could reach.

            THE RENEWAL PICTURE IS THE OPERATOR'S ALONE, gated on `$isOperator` exactly as the
            roster above it (2026-12-07, tenant-authz review Finding 1). `lapsingForPlatform()` reads
            every tenant's verification renewals with no store predicate and no authority filter, so
            handing it to a per-authority delegate would disclose other tenants' renewal metadata
            across all three authorities -- a cross-tenant and KYC-003 authority-separation breach,
            the opposite of the per-authority scoping the review queue at the top deliberately
            applies. A delegate gets the work (the authority-scoped queue); the operator gets the
            picture. The `authority` filter is still deliberately NOT applied FOR THE OPERATOR: that
            select is the review queue's filter, and silently narrowing a safety list with it would
            hide lapses an operator did not know they had excluded.
        */
        $lapsing = $isOperator ? KycRenewal::lapsingForPlatform() : collect();

        return view('kyc.queue', [
            'lapsing' => $lapsing,
            'lapsingStores' => Store::query()
                ->whereIn('id', $lapsing->pluck('store_id')->unique()->all() ?: [0])
                ->pluck('name', 'id'),
            'records' => $records,
            'roster' => $roster,
            'stores' => Store::query()
                ->whereIn('id', $storeIds)
                ->pluck('name', 'id'),
            'documents' => KycDocument::query()
                ->whereIn('kyc_verification_id', $records->pluck('id')->all() ?: [0])
                ->orderByDesc('id')
                ->get()
                ->groupBy('kyc_verification_id'),
            'authorities' => KycAuthority::ALL,
            'selectedAuthority' => is_string($authority) && KycAuthority::isKnown($authority) ? $authority : null,
            /*
             * `J31`. THE DELEGATION SECTION IS THE OPERATOR'S, so both of these are null for a
             * delegate rather than empty. An empty list and "you may not see this" render the same
             * zero rows, and a reviewer reading "no reviewers are delegated" on a platform where
             * three are would be a screen that misreports a control. The view branches on null.
             */
            'isOperator' => $isOperator,
            'reviewers' => $isOperator ? KycReviewers::all() : null,
        ]);
    }

    /** The operator decides one document. The gate lives in `KycReview`, which also logs a refusal. */
    public function decideDocument(Request $request, string $document)
    {
        $user = Auth::guard('web')->user();

        $found = KycDocument::query()->whereKey($this->numericId($document))->first();

        if ($found === null) {
            abort(404);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:' . implode(',', KycReview::DECISIONS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'expires_on' => ['nullable', 'date'],
        ]);

        try {
            KycReview::decideDocument(
                $found,
                $user,
                $validated['decision'],
                $validated['note'] ?? null,
                $validated['expires_on'] ?? null
            );
        } catch (KycRefusal $refusal) {
            // `not_a_reviewer` is already an access-log row, written by KycReview.
            if ($refusal->reason === 'not_a_reviewer') {
                abort(403);
            }

            return redirect()->route('kyc.queue')->with('error', $refusal->getMessage());
        }

        return redirect()->route('kyc.queue')->with('success', __('The document decision was recorded.'));
    }

    /** The operator decides a whole record. */
    public function decideRecord(Request $request, string $record)
    {
        $user = Auth::guard('web')->user();

        $found = KycVerification::query()->whereKey($this->numericId($record))->first();

        if ($found === null) {
            abort(404);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:' . implode(',', KycReview::DECISIONS)],
            'note' => ['nullable', 'string', 'max:1000'],
            'expires_on' => ['nullable', 'date'],
        ]);

        try {
            KycReview::decideVerification(
                $found,
                $user,
                $validated['decision'],
                $validated['note'] ?? null,
                $validated['expires_on'] ?? null
            );
        } catch (KycRefusal $refusal) {
            if ($refusal->reason === 'not_a_reviewer') {
                abort(403);
            }

            return redirect()->route('kyc.queue')->with('error', $refusal->getMessage());
        }

        return redirect()->route('kyc.queue')->with('success', __('The verification decision was recorded.'));
    }

    /**
     * `J31` — DELEGATE REVIEW OF ONE KIND OF VERIFICATION, OR OF ALL THREE.
     *
     * THE OPERATOR ONLY, AND CHECKED HERE AS WELL AS AT THE ROUTE. `GAP-307` measured a
     * handler-level check behind an `abort()`ing middleware being invisible to its own green HTTP
     * tests, so the converse claim — that this handler refuses on its own — needs the test to call
     * it directly, and `KycReviewerDelegationTest` does.
     *
     * THE REVIEWER IS NAMED BY EMAIL, NOT CHOSEN FROM A LIST. A `<select>` here would have to be
     * populated with users, and the only honest population is every user on the platform — every
     * tenant's merchants and staff, enumerable by anyone who reaches this screen. An email address
     * the operator already holds discloses nothing, and the refusal below deliberately does not say
     * whether an address exists; it says the delegation was not made.
     *
     * THE PERMISSION IS NOT GRANTED HERE. A row without `Review Store Verification` grants nothing
     * — `KycReviewers::authoritiesFor()` refuses on the permission before it reads the table — and
     * this handler does NOT assign the role, because minting a platform-wide permission from a
     * delegation form is the escalation the conjunction exists to prevent. The screen states, per
     * row, whether the named reviewer currently holds it.
     */
    public function delegateReviewer(Request $request)
    {
        $user = Auth::guard('web')->user();

        $this->refuseAnyoneButTheOperator($user);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'authority' => ['required', 'string'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $authority = trim((string) $validated['authority']);

        if ($authority !== KycReviewers::AUTHORITY_ANY && ! KycAuthority::isKnown($authority)) {
            return redirect()->route('kyc.queue')
                ->with('error', __('That is not a kind of verification this platform issues.'));
        }

        $reviewer = User::withoutGlobalScopes()
            ->where('email', $validated['email'])
            ->first();

        if (! $reviewer instanceof User) {
            return redirect()->route('kyc.queue')
                ->with('error', __('No reviewer was delegated: that address does not belong to a user of this platform.'));
        }

        $id = KycReviewers::delegate(
            (int) $reviewer->id,
            $authority,
            $user,
            $validated['note'] ?? null
        );

        if ($id === null) {
            return redirect()->route('kyc.queue')
                ->with('error', __('No reviewer was delegated. The platform operator already reviews every verification and cannot be delegated to.'));
        }

        return redirect()->route('kyc.queue')
            ->with('success', __('That person may now review this kind of verification, once they hold the reviewer permission.'));
    }

    /**
     * `J31` — END A DELEGATION. STAMPED, NEVER DELETED.
     *
     * A deleted row would make the history say the access never existed, and the history is the
     * only account of who could read a merchant's identity papers and when. `KycReviewers::revoke()`
     * writes `revoked_at` and `revoked_by`; `all()` lists live rows first and then the ended ones.
     *
     * REVOKING TWICE IS NOT AN ERROR AND NOT A SECOND REVOCATION: the `whereNull('revoked_at')`
     * predicate makes the second call a no-op, so the first revoker and the first time stand.
     */
    public function revokeReviewer(Request $request, string $delegation)
    {
        $user = Auth::guard('web')->user();

        $this->refuseAnyoneButTheOperator($user);

        $ended = KycReviewers::revoke($this->numericId($delegation), $user);

        if (! $ended) {
            return redirect()->route('kyc.queue')
                ->with('error', __('That delegation had already ended, or there is no such delegation.'));
        }

        return redirect()->route('kyc.queue')
            ->with('success', __('That person may no longer review verifications.'));
    }

    /**
     * 403 for anybody but a FULL platform operator.
     *
     * SEPARATE FROM `KycAccess::permitsReview()` ON PURPOSE. That predicate admits a delegate, which
     * is right for the review doors and wrong for these two: a delegate must not delegate onward,
     * or the operator's revocation stops being reliable — revoke one row and a row it created
     * still stands.
     *
     * AND A SCOPED OPERATOR IS REFUSED TOO, which is the clause a reader would not predict from the
     * capability map. `platform.verification` IS grantable, so a scoped operator holding it can
     * review every tenant's identity papers — and if they could also APPOINT reviewers, the set of
     * people reading those papers would grow without the full operator who scoped them ever
     * deciding so. That is the delegation-escalating-itself axis `OperatorCapabilities`' own header
     * describes one surface over: *"a scoped operator who could grant capabilities could grant
     * themselves everything in one request, which would make the whole family decorative."*
     * `OperatorStaffController::refuseAnyoneButAFullOperator()` is the same clause for the same
     * reason, and this is deliberately its shape.
     *
     * NOT A SECOND SPELLING OF THE CAPABILITY CHECK, which matters because two guards that make
     * each other untestable are not twice as safe (`D-29`'s measured survivor). The capability map
     * decides WHICH operator surface these handlers belong to and is asserted by
     * `OperatorCapabilityDelegationTest`; this clause decides that appointment is not delegable at
     * all, and `KycReviewerDelegationTest` drives a scoped operator holding exactly
     * `platform.verification` against both writers with the route gate removed. Each limb has its
     * own failing case.
     *
     * **ONE CLAUSE, AND IT WAS TWO UNTIL A MUTATION SAID SO.** This method first read
     * `if (! $user instanceof User || ! UserPolicy::isOperator($user)) abort; if
     * (! isFullOperator($user)) abort;` — and `OperatorDelegations::isFullOperator()` is itself
     * `instanceof User && UserPolicy::isOperator() && for() === null`, so the first `if` was
     * entirely subsumed by the second. The cost was not the duplication: mutation `A9` replaced the
     * first clause with a predicate that admits any delegated reviewer and **SURVIVED**, because
     * the second clause refused them anyway. That is this lane's own two-guards finding arriving in
     * its own code — a pair where neither half can be shown to matter — so the redundant half is
     * gone and the roster now mutates the single decision point twice, once per principal it must
     * refuse (`A9` a delegate, `A9b` a scoped operator), each with its own failing case.
     */
    private function refuseAnyoneButTheOperator(mixed $user): void
    {
        if (! \App\Support\Iam\OperatorDelegations::isFullOperator($user)) {
            abort(403);
        }
    }

    /**
     * A document this principal may reach, or null — AND A LOGGED REFUSAL WHEN THE ROW EXISTS.
     *
     * NO ROUTE-MODEL BINDING, deliberately. `KycDocument` is not in `config/tenancy.php`'s
     * `scoped_models`, so `StoreScope::isActiveFor()` short-circuits and the binding would reach
     * EVERY tenant's rows — the shape `OwnedResourceMethodsAreGuardedTest` ratchets, and the shape
     * that made `Product::find($id)` the S19 stock drain. The lookup is explicit and the
     * authorization is a separate statement after it, so neither can be mistaken for the other.
     */
    private function documentFor(mixed $user, string $id): ?KycDocument
    {
        $document = KycDocument::query()->whereKey($this->numericId($id))->first();

        if ($document === null) {
            return null;
        }

        /*
         * TWO WAYS TO BE ALLOWED, AND THEY ARE DIFFERENT FACTS: this is the merchant's own store, or
         * this principal may REVIEW this record's authority and the record is not their own tenant's
         * (`J31`'s approver limb; `KycAccess::permitsReviewOf()` carries the conflict-of-interest
         * clause). A reviewer who could not open the document could not review anything, so the
         * delegation would be a button that refuses.
         *
         * THE AUTHORITY COMES FROM THE ROW. A `store_syria` delegate opening a payment-provider
         * document is the leak `KYC-003` exists to prevent, and the refusal is still logged against
         * the document either way.
         */
        $allowed = KycAccess::permitsOwnDocuments($user, (int) $document->store_id)
            || KycAccess::permitsReviewOf($user, (int) $document->store_id, (string) $document->authority);

        if (! $allowed) {
            KycDocumentStore::refuse($document, 'not_this_store', $user instanceof User ? $user : null);

            return null;
        }

        return $document;
    }

    private function recordFor(mixed $user, string $id): ?KycVerification
    {
        $record = KycVerification::query()->whereKey($this->numericId($id))->first();

        if ($record === null) {
            return null;
        }

        if (! KycAccess::permitsOwnDocuments($user, (int) $record->store_id)) {
            KycAccessLog::record(
                KycAccessLog::REFUSED,
                $record,
                ['reason' => 'not_this_store'],
                $user instanceof User ? $user : null
            );

            return null;
        }

        return $record;
    }

    /**
     * A route segment read as an id, or 0.
     *
     * `0` AND NOT THE RAW STRING, because `whereKey('abc')` on SQLite matches a row whose id is 0
     * and on MySQL compares a string to an integer with the engine's own coercion. An id that is
     * not a run of digits is not an id, and `0` is never a primary key here.
     */
    private function numericId(string $id): int
    {
        return ctype_digit($id) ? (int) $id : 0;
    }
}
