<?php

namespace App\Http\Controllers;

use App\Models\CustomerSegment;
use App\Services\Marketing\CampaignSender;
use App\Services\MarketingScreenAccess;
use App\Support\Marketing\CampaignAudience;
use App\Support\Marketing\CampaignOutcome;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * `P05-09` / `MKT-001` — THE CAMPAIGN COMPOSER: WRITE, PREVIEW, SCHEDULE, SEND, READ THE RESULT.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P05-09` row said campaign MANAGEMENT was not blocked
 * and nothing in the product managed one: the Marketing section offered coupons, flash sales, a
 * newsletter list and a recovery queue, and no way to write a message to a segment. These eight
 * handlers are that journey, end to end, and `MKT-004`'s segments are what they aim at — which is
 * what makes a segment feature worth having rather than a list nobody can act on.
 *
 * -------------------------------------------------------------------------------------------------
 * AUTHORIZATION: THE SHARED MARKETING PREDICATE, NOT A FOURTH COPY OF THE ORDERING
 * -------------------------------------------------------------------------------------------------
 *
 * {@see MarketingScreenAccess::refusal()} — operator FIRST (Laratrust has no super-admin bypass and
 * `permissions_as_gates => false`, so `isAbleTo()` alone refuses the one principal who sees every
 * store), then `Manage Marketing`, then the two store guards that make `GAP-223(b)`'s refusal
 * happen instead of store 1 being served to an operator who chose nothing.
 *
 * `Manage Marketing` IS SEEDED AND IS HELD BY THE TENANT OWNER. It is in `Utility::addNewData()`'s
 * `admin`-role list, so the predicate's lack of an explicit owner pass costs a merchant nothing —
 * measured, not assumed, and pinned as a premise by this feature's own test. A new permission name
 * was NOT invented: a name absent from that method cannot exist as a row and evaluates FALSE for
 * everybody including the owner, and that exact lockout has happened in this repository.
 *
 * **THE SAME NAME GATES SENDING AS GATES READING, AND THAT IS A DECISION RATHER THAN AN OVERSIGHT.**
 * A separate "may send" name would have to be seeded to be holdable, and seeding a new name grants
 * it to the `admin` role — i.e. to exactly the principals who already hold `Manage Marketing` — so
 * the two would differ only for delegated staff, whose capabilities a merchant can already control
 * by not granting `Manage Marketing` at all. What a split would really buy is a second lockout
 * risk. `MarketingScreenAccess`'s own docblock makes the mirror-image argument for why it has no
 * owner pass, and `FlashSaleTenancyTest` pins the operator being refused a flash-sale WRITE; this
 * screen deliberately does not follow that, because a campaign is one capability and a read-only
 * campaign composer is not one.
 *
 * -------------------------------------------------------------------------------------------------
 * NO `store_id` IS A PARAMETER, AND NO ID IS READ FROM THE BODY
 * -------------------------------------------------------------------------------------------------
 *
 * The store comes from `OperatorStoreSelection::reportStoreId()`. Every campaign id arrives as a
 * METHOD ARGUMENT, so the route parameter is what the handler reads and a posted `id` cannot win —
 * the project skill is explicit that `Request::__get` reads `all()` BEFORE route parameters, so
 * `$request->id` would resolve to the posted body when both are present, and those are opposite
 * answers to the same question.
 *
 * Every lookup goes through {@see Campaigns::find()}, which carries the store predicate and parses
 * the id with `FILTER_VALIDATE_INT`. A foreign id and a nonexistent one get the SAME answer, which
 * is deliberate: a handler that distinguished them would be an enumeration oracle for how many
 * campaigns other tenants have.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING HERE DECIDES WHO RECEIVES A MESSAGE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see CampaignAudience} does, and it requires an explicit `granted` consent event per address in
 * every mode and every environment — see its docblock for why a campaign does not inherit the send
 * gate's `off` default. The preview and the send call the SAME object, so the figure on the screen
 * is the figure the loop uses. A controller that counted an audience its own way would be the
 * second place the audience is computed and therefore the place the two disagree.
 */
class MarketingCampaignController extends Controller
{
    /*
     * `Manage Campaigns`, NOT `Manage Marketing`, and the reason is recorded where the name is
     * seeded -- `Utility::addNewData()`'s `$companyNewPermission` list, which grants it to every
     * merchant's `admin` role on every successful login, so no existing merchant is locked out by
     * its arrival. In short: `Manage Marketing` gates the marketing OVERVIEW, so gating a tile on
     * it made the overview's honest empty state unreachable, and mass mail is the one capability in
     * this section a merchant should be able to withhold from a delegate who may edit coupons.
     */
    private const PERMISSION = 'Manage Campaigns';

    /** @return int|\Illuminate\Http\RedirectResponse the store, or the refusal */
    private function resolveStore()
    {
        $refusal = MarketingScreenAccess::refusal(auth('web')->user(), self::PERMISSION);

        if ($refusal !== null) {
            /*
             * `dashboard` AND NOT `back()`. `CustomerSegmentController::resolveStore()` records the
             * reason: `back()` on a refused GET resolves to this handler and loops.
             */
            return redirect()->route('dashboard')->with('error', __($refusal));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __(MarketingScreenAccess::NO_STORE));
        }

        return $storeId;
    }

    /**
     * THE LIST. Newest first, with the four counts each campaign recorded when it finished.
     *
     * IT SAYS WHEN THE FEATURE IS NOT INSTALLED RATHER THAN THROWING. The tables come from a
     * development migration and no production migration is authorised, so `available()` is asked
     * and the view renders an explanation. `ReferralRewards` and `LoyaltyLedger` take the same
     * posture for the same reason.
     */
    public function index()
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        return view('marketing.campaigns.index', [
            'available' => Campaigns::available(),
            'campaigns' => Campaigns::available() ? Campaigns::page($resolved) : null,
        ]);
    }

    /** THE COMPOSER. An empty draft, or whatever the merchant last previewed. */
    public function create()
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        return view('marketing.campaigns.create', [
            'available' => Campaigns::available(),
            'segments' => $this->segmentChoices($resolved),
            'draft' => ['name' => '', 'subject' => '', 'body' => '', 'segment_id' => ''],
            'preview' => null,
        ]);
    }

    /**
     * PREVIEW. WHO WOULD RECEIVE THIS, WHO WOULD NOT, AND WHY NOT — AND NOTHING IS SENT OR SAVED.
     *
     * A POST BECAUSE IT CARRIES THE DRAFT, and it returns the composer with the draft intact. The
     * alternative — save a draft and then preview it — would litter the list with rows a merchant
     * created only to look at a number.
     *
     * **IT IS THE SAME CALL THE SEND MAKES.** `CampaignAudience::resolve()` is called here with the
     * same arguments the sender will use, so the figures are not an estimate of the send: they are
     * the send's own decisions, not acted on. The project skill's trap 9 is a test that cannot tell
     * two readings apart; a preview computed differently from the send is that trap shipped as a
     * feature.
     */
    public function preview(Request $request, CampaignAudience $audience)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $draft = $this->draftFromRequest($request);

        $validator = Validator::make($draft, $this->draftRules($resolved));

        if ($validator->fails()) {
            return view('marketing.campaigns.create', [
                'available' => Campaigns::available(),
                'segments' => $this->segmentChoices($resolved),
                'draft' => $draft,
                'preview' => null,
                'errors' => $validator->errors(),
            ]);
        }

        $segmentId = $draft['segment_id'] === '' ? null : (int) $draft['segment_id'];

        $contacts = $audience->resolve($resolved, $segmentId, self::PREVIEW_LIMIT);

        $eligible = 0;
        $reasons = [];

        foreach ($contacts as $contact) {
            if ($contact['outcome'] === CampaignOutcome::SENT) {
                $eligible++;

                continue;
            }

            $reason = (string) $contact['reason'];
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }

        arsort($reasons);

        return view('marketing.campaigns.create', [
            'available' => Campaigns::available(),
            'segments' => $this->segmentChoices($resolved),
            'draft' => $draft,
            'preview' => [
                'eligible' => $eligible,
                'considered' => count($contacts),
                'reasons' => $reasons,
                /*
                 * WHETHER THE FIGURES ARE A FLOOR. A store with more contacts than the walk's bound
                 * is told so rather than shown a number that silently means "the first N". The
                 * `MKT-007` screen makes the same distinction about its own queue, and for the same
                 * reason: a merchant who cannot tell "none" from "not looked at" acts on the wrong
                 * one.
                 */
                'truncated' => count($contacts) >= self::PREVIEW_LIMIT,
                'limit' => self::PREVIEW_LIMIT,
            ],
        ]);
    }

    /**
     * THE BOUND ON A PREVIEW WALK.
     *
     * Ten thousand contacts is more than any store this product has, and small enough that the walk
     * is bounded in memory as well as in rows. It is a NAMED CONSTANT because the screen prints it:
     * a figure a merchant is shown and a figure the code uses must be the same figure, which is the
     * duplicated-figure rule CLAUDE.md states for documents and which applies just as well here.
     */
    public const PREVIEW_LIMIT = 10000;

    /** SAVE A DRAFT. */
    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        if (! Campaigns::available()) {
            return redirect()->route('marketing.campaigns.index')
                ->with('error', __('Campaigns are not available in this installation.'));
        }

        $draft = $this->draftFromRequest($request);

        $validator = Validator::make($draft, $this->draftRules($resolved));

        if ($validator->fails()) {
            /*
             * `withInput($draft)` AND NOT A BARE `withInput()`, which flashes the WHOLE request
             * body. This form owns exactly the four fields `draftFromRequest()` names and none of
             * them is a credential, so nothing is leaking today -- but a bare call re-flashes
             * whatever was POSTED, including a field this form does not have, and
             * `CredentialSinksTest` is explicit that the request-scrubbing middleware is the net
             * for the VENDORED sites and not a licence for a host-app handler to stop excluding
             * its own fields at source. Naming `$draft` is also the stronger shape for a second
             * reason: it repopulates the form from the values that were VALIDATED, so what the
             * merchant sees on the way back is what was judged, trimmed the same way.
             */
            return redirect()->route('marketing.campaigns.create')
                ->withInput($draft)
                ->with('error', $validator->getMessageBag()->first());
        }

        $segmentId = $draft['segment_id'] === '' ? null : (int) $draft['segment_id'];

        /*
         * THE SEGMENT IS RE-RESOLVED INSIDE THE STORE and its NAME is copied onto the campaign. Two
         * separate reasons: the id arrives from a form, so a posted id naming another tenant's
         * segment must not resolve (`customer_segments.id` values are reused across tenants in a
         * shared database); and a merchant may delete a segment after sending, while the sent
         * campaign must keep saying what it was aimed at.
         */
        $segmentName = null;

        if ($segmentId !== null) {
            $segment = CustomerSegment::forStore($resolved)->where('id', $segmentId)->first();

            if ($segment === null) {
                /* `$draft` rather than the whole body, for the reason given at the validator
                   refusal above. */
                return redirect()->route('marketing.campaigns.create')
                    ->withInput($draft)
                    ->with('error', __('Segment not found.'));
            }

            $segmentName = (string) $segment->name;
        }

        $id = Campaigns::createDraft(
            $resolved,
            (int) auth('web')->id(),
            $draft['name'],
            $draft['subject'],
            $draft['body'],
            $segmentId,
            $segmentName,
        );

        return redirect()->route('marketing.campaigns.show', $id)
            ->with('success', __('Campaign saved as a draft.'));
    }

    /**
     * ONE CAMPAIGN: the message, the audience it names, the counts, and what happened per recipient.
     *
     * THE RECIPIENT LIST SHOWS MASKED ADDRESSES BECAUSE THE TABLE HOLDS NO OTHERS. The migration's
     * docblock gives the reason: a per-recipient outcome table carrying real addresses would be the
     * exported mailing list the guide article calls the commonest way a small shop loses its
     * customers' data, readable by every staff member holding `Manage Marketing`.
     */
    public function show($id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $campaign = Campaigns::available() ? Campaigns::find($resolved, $id) : null;

        if ($campaign === null) {
            return redirect()->route('marketing.campaigns.index')->with('error', __('Campaign not found.'));
        }

        $campaignId = (int) $campaign->id;

        return view('marketing.campaigns.show', [
            'campaign' => $campaign,
            'status' => CampaignStatus::tryFromStored($campaign->status),
            'counts' => Campaigns::countsFor($resolved, $campaignId),
            'exclusions' => Campaigns::exclusionReasonsFor($resolved, $campaignId),
            'recipients' => Campaigns::recipientPage($resolved, $campaignId),
        ]);
    }

    /**
     * SCHEDULE IT.
     *
     * THE TIME IS READ IN THE APPLICATION'S TIMEZONE AND THE FORM SAYS SO. A per-store timezone
     * would be the better product and is a change to how every date in the panel is read, not to
     * this handler; inventing one here would make this one screen disagree with the rest.
     *
     * IT MUST BE IN THE FUTURE. A past time would be sent by the very next sweep, which is "send
     * now" wearing a schedule's clothes — and a merchant who typed yesterday by mistake would have
     * sent a campaign they thought they had deferred.
     */
    public function schedule(Request $request, $id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $campaignId = Campaigns::parseId($id);

        if ($campaignId === null || ! Campaigns::available()) {
            return redirect()->route('marketing.campaigns.index')->with('error', __('Campaign not found.'));
        }

        $validator = Validator::make($request->all(), [
            'scheduled_at' => 'required|date|after:now',
        ]);

        if ($validator->fails()) {
            return redirect()->route('marketing.campaigns.show', $campaignId)
                ->with('error', __('Choose a date and time in the future.'));
        }

        $at = Carbon::parse((string) $request->input('scheduled_at'));

        if (! Campaigns::schedule($resolved, $campaignId, $at)) {
            return redirect()->route('marketing.campaigns.index')->with('error', __('Campaign not found.'));
        }

        return redirect()->route('marketing.campaigns.show', $campaignId)
            ->with('success', __('Campaign scheduled.'));
    }

    /**
     * SEND IT NOW.
     *
     * SYNCHRONOUS, DELIBERATELY. `ScheduledAnalyticsReport` records the reason this project does not
     * queue a send: no queue worker is guaranteed to be running in this deployment, and a campaign
     * sitting in a queue nobody drains is a send that silently never happens. A merchant pressing
     * Send waits and is then shown what happened; a store large enough for that to be a problem is
     * the store that uses the schedule, which the sweep runs out of the request cycle.
     */
    public function send($id, CampaignSender $sender)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $campaignId = Campaigns::parseId($id);

        if ($campaignId === null || ! Campaigns::available()) {
            return redirect()->route('marketing.campaigns.index')->with('error', __('Campaign not found.'));
        }

        $counts = $sender->send($resolved, $campaignId);

        if ($counts === null) {
            /*
             * NULL IS NOT "ZERO SENT". It means this request did not own the send -- the row is not
             * this store's, it is already sent or cancelled, or another run holds it. Saying "0
             * sent" here would tell a merchant their campaign reached nobody when it may have
             * reached everybody a moment earlier.
             */
            return redirect()->route('marketing.campaigns.index')
                ->with('error', __('That campaign cannot be sent now. It may already have been sent, or it is being sent.'));
        }

        return redirect()->route('marketing.campaigns.show', $campaignId)->with(
            'success',
            $counts[CampaignOutcome::SENT] === 0
                ? __('Nothing was sent: nobody in that audience has agreed to receive offers.')
                : __('Sent to :count of :considered.', [
                    'count' => number_format($counts[CampaignOutcome::SENT]),
                    'considered' => number_format($counts[CampaignOutcome::SENT] + $counts[CampaignOutcome::EXCLUDED] + $counts[CampaignOutcome::FAILED]),
                ])
        );
    }

    /** CANCEL A DRAFT OR A SCHEDULE. A sent campaign cannot be cancelled, because it has happened. */
    public function cancel($id)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $campaignId = Campaigns::parseId($id);

        if ($campaignId === null || ! Campaigns::available() || ! Campaigns::cancel($resolved, $campaignId)) {
            return redirect()->route('marketing.campaigns.index')->with('error', __('That campaign cannot be cancelled.'));
        }

        return redirect()->route('marketing.campaigns.show', $campaignId)
            ->with('success', __('Campaign cancelled.'));
    }

    /**
     * THE DRAFT, NORMALISED, AND THE ONLY PLACE REQUEST INPUT IS READ.
     *
     * FOUR KEYS AND NOTHING ELSE. `$request->all()` passed to a writer is how `BusinessSettings`
     * came to accept every posted name (P1-SEC-80 round 3), so the shape is built explicitly here
     * and the validator and the writer both read THIS array rather than the request.
     *
     * @return array{name: string, subject: string, body: string, segment_id: string}
     */
    private function draftFromRequest(Request $request): array
    {
        return [
            'name' => trim((string) $request->input('name', '')),
            'subject' => trim((string) $request->input('subject', '')),
            'body' => trim((string) $request->input('body', '')),
            'segment_id' => trim((string) $request->input('segment_id', '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function draftRules(int $storeId): array
    {
        return [
            'name' => 'required|string|max:'.Campaigns::MAX_NAME,
            'subject' => 'required|string|max:'.Campaigns::MAX_SUBJECT,
            'body' => 'required|string|max:'.Campaigns::MAX_BODY,
            /*
             * `nullable` AND THE EXISTENCE CHECK IS DONE SEPARATELY, in the store. An `exists` rule
             * here would have to name the table and a `where` on the store, and the project skill's
             * rule is to ask about the ROW rather than the value: `CustomerSegment::forStore()` is
             * the predicate the rest of the feature uses, so the same question is asked the same
             * way rather than restated as a validation rule that could drift from it.
             */
            'segment_id' => 'nullable|integer|min:1',
        ];
    }

    /**
     * THE AUDIENCES A MERCHANT MAY CHOOSE, with the whole-store option named rather than implied.
     *
     * `''` IS "EVERY CONSENTING CUSTOMER" AND IT IS LABELLED, not an empty first option. An unnamed
     * blank default is how a merchant sends to the whole store believing they chose nothing — and
     * the figure beside it in the preview is what makes the choice checkable before it is made.
     *
     * @return array<string, string>
     */
    private function segmentChoices(int $storeId): array
    {
        $choices = ['' => 'Everyone who has agreed to receive offers'];

        foreach (CustomerSegment::forStore($storeId)->orderBy('name')->get(['id', 'name']) as $segment) {
            $choices[(string) $segment->id] = (string) $segment->name;
        }

        return $choices;
    }
}
