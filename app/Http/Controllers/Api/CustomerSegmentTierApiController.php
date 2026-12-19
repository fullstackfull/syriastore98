<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Models\CustomerSegmentMember;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Segments\ProgrammeTier;
use App\Support\Segments\SegmentDefinition;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `MKT-005` / `GAP-191` — THE MEMBERSHIP TIER A SEGMENT CARRIES, FOR THE SHIPPED ADMIN APP.
 * =================================================================================================
 *
 * WHAT WAS MISSING, MEASURED FROM BOTH SIDES. `customer-segments/{id}/tier` is declared in
 * `routes/web.php` inside the `['auth','xss','setlocate','verified']` panel group and has **no
 * `api/admin` door at all** — so a merchant could publish a tier to their storefront from a laptop
 * and, from their phone, could not even READ which tier a segment carries. A tier is the one segment
 * field that reaches a SHOPPER, so "what is live on my storefront right now" was a question the
 * admin app could not answer.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS THE READ HALF, AND THE WRITE HALF IS DELIBERATELY NOT HERE
 * -------------------------------------------------------------------------------------------------
 *
 * The web door is a `POST` ({@see \App\Http\Controllers\CustomerSegmentController::updateTier()})
 * whose own docblock records why a blank field may mean *"clear this"* THERE and not on the create
 * form: *"this form is rendered with the current values in it"*. A phone that could clear
 * `tier_benefit` by omitting a key would reproduce exactly the defect that handler exists to
 * correct — a merchant re-saving one field and silently taking a storefront label down. So the app
 * is given the state first; a write door is a separate decision with its own refusal set, and
 * inventing one here would put publishing behind a request shape nobody has reviewed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION IS THE WEB SCREEN'S, LIMB FOR LIMB
 * -------------------------------------------------------------------------------------------------
 *
 * `Manage Customer`, resolved **operator → tenant owner → permission**, which is
 * {@see \App\Http\Controllers\CustomerSegmentController::permits()} unchanged and is the ordering
 * this codebase gets wrong by default:
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here, and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR — there is no
 *      super-admin bypass on this platform.
 *   2. **THEN THE TENANT OWNER**, so a merchant created before the permission name existed is not
 *      locked out of their own customers. `creatorId()` returns `$this->id` for type `admin`.
 *   3. **THEN THE SEEDED NAME.** `Manage Customer` and no new one: a permission absent from
 *      `Utility::addNewData()` cannot exist as a row, evaluates FALSE for everybody including the
 *      tenant owner, and that exact lockout has happened in this repository.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it on an `api/admin` route while
 * `auth('web')` stays null. The principal is therefore derived from the `web` guard with an
 * `instanceof User` test and nothing in this handler reads an identity from request input.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SEGMENT IS RESOLVED THROUGH THE TENANT PREDICATE, NEVER `find()`
 * -------------------------------------------------------------------------------------------------
 *
 * `customer_segments` is in neither `config/tenancy.php`'s `scoped_models` nor the `Cachable` set,
 * so **`CustomerSegment::forStore()` is the whole of the isolation** — a bare `find()` would let one
 * merchant read another's published tier by guessing an id, the pattern CLAUDE.md names as the most
 * productive defect class here. The store comes from {@see AdminApiStore}, i.e. from the PRINCIPAL;
 * a `store_id` in the query string can only SELECT among the stores they already own.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS HTTP 200 + `status: 0`, AND EACH CARRIES ITS OWN SENTENCE
 * -------------------------------------------------------------------------------------------------
 *
 * **NEVER A 401 ON ANY PATH.** The shipped Flutter app force-clears its session on one, so a
 * driver's token touching this endpoint would log a merchant out of the whole app. And the four
 * sentences are the WEB handler's own, verbatim — *"Permission denied."*, *"No store is selected."*,
 * *"Segment not found."* — because a 302 from a gate and a 302 from a missing row are the same
 * status and opposite facts on the web, and a `status: 0` from each is the same on the wire. The
 * tests key on the message.
 *
 * @see \App\Http\Controllers\CustomerSegmentController::show()  the web twin whose data this mirrors
 * @see \App\Support\Segments\ProgrammeTier                      the only thing that decides what a shopper is told
 */
class CustomerSegmentTierApiController extends Controller
{
    use ApiResponser;

    /** The seeded ability the web screen requires. No new name is introduced. */
    public const PERMISSION = 'Manage Customer';

    /** The principal may not read this store's customers at all. The web screen's own sentence. */
    public const REFUSED_NOT_AUTHORISED = 'Permission denied.';

    /** Nothing resolved — an operator who named no merchant, or a principal with no store. */
    public const REFUSED_NO_STORE = 'No store is selected.';

    /** No such segment IN THIS STORE. Another tenant's id lands here, which is the point. */
    public const REFUSED_NOT_FOUND = 'Segment not found.';

    /**
     * The merged-state invariant's refusal. The web spells the same sentence as a `required_if`
     * message; this door checks the RESULT rather than the request, for the reason `update()` gives.
     */
    public const REFUSED_PUBLISHED_WITHOUT_NAME = 'A tier shoppers can see needs a name written for them.';

    /**
     * `store()`'s refusal for a dynamic segment with no rule — the web handler's own sentence
     * ({@see \App\Http\Controllers\CustomerSegmentController::store()}). `applyTo()` makes an empty
     * definition match NOTHING, so saving it gives the merchant a permanently empty segment and no
     * explanation; refusing says why.
     */
    public const REFUSED_DYNAMIC_NEEDS_RULE = 'A rule-based segment needs at least one rule.';

    /**
     * `addMember`'s refusal for a dynamic segment — the web handler's own sentence
     * ({@see \App\Http\Controllers\CustomerSegmentController::addMember()}). A dynamic segment's
     * membership IS its rule, so a hand-added row would be invisible on the screen (which reads the
     * rule) while sitting in the table for whatever else reads memberships — two sources of truth.
     */
    public const REFUSED_DYNAMIC_MEMBERS = 'This segment is defined by a rule, so its members cannot be edited by hand.';

    /** No such customer IN THIS STORE. Another tenant's customer id lands here, which is the point. */
    public const REFUSED_CUSTOMER_NOT_FOUND = 'Customer not found.';

    /** The members list's page size — the web `show()`'s own (50). */
    public const MEMBERS_PER_PAGE = 50;

    /**
     * The page size, which is the WEB SCREEN'S OWN and not a number chosen here.
     *
     * `CustomerSegmentController::index()` paginates at 25 for a stated reason: the loop below runs
     * ONE UNCACHED COUNT SUBQUERY PER ROW, because a dynamic segment's membership IS its rule
     * evaluated now and a stored `member_count` column would be the thing that drifts. A larger page
     * here would multiply that cost against a surface whose web twin already decided it.
     */
    public const PER_PAGE = 25;

    /**
     * `GET api/admin/customer-segments`
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     page       optional; 1 when absent or unreadable.
     *
     * WHY THIS DOOR EXISTS AT ALL, SAID PLAINLY: `show()` below answers for ONE segment and the app
     * had no way to learn a segment id. Nothing in the shipped client carries one — measured, the
     * string `segment` occurs in three files of `lib/` and in none as an identifier — so the tier
     * endpoint without this one is a screen a merchant cannot reach. It mirrors
     * {@see \App\Http\Controllers\CustomerSegmentController::index()}, which has shipped on the web
     * since `MKT-004`, and it changes no existing contract.
     *
     * READ ONLY, and the SAME three refusals as `show()` — one gate, one store resolver, one
     * vocabulary, so the list and the detail cannot disagree about who may look.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        /*
         * THE PAGE NUMBER IS SANITISED HERE AND NOT HANDED TO THE PAGINATOR RAW. `?page[]=1` makes
         * `query()` an ARRAY, and `(int)` on an array is a TypeError -- a 500 on a merchant's list
         * screen. {@see AdminApiStore::integer()} is the shared coercion and answers null for every
         * shape that is not a positive integer; a page past the end is a legitimate request and
         * answers an empty list, which is what the paginator does with it.
         */
        $page = AdminApiStore::integer($request->query('page')) ?? 1;

        $segments = CustomerSegment::forStore($storeId)
            ->orderBy('name')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        /*
         * ONE QUERY FOR THE WHOLE PAGE, NOT ONE PER ROW. `publishedFor()` is the authoritative
         * disclosure predicate (see `show()`'s note on why it is asked rather than re-spelled); its
         * ids are collected once and each row is tested against that set.
         */
        $live = ProgrammeTier::publishedFor($storeId)
            ->map(static fn (CustomerSegment $row): int => (int) $row->id)
            ->all();

        $kinds = CustomerSegment::kinds();

        $rows = [];

        foreach ($segments as $segment) {
            /*
             * A DYNAMIC SEGMENT WHOSE STORED RULE NO LONGER PARSES MATCHES NOTHING, and the merchant
             * must be TOLD rather than shown a zero -- the web screen's own words. `SegmentDefinition`
             * drops a rule it does not recognise, because the row outlives the code, so an empty
             * definition on a dynamic segment means either "never configured" or "configured with
             * something this version dropped". Either way the honest word is "no rule", not "0
             * customers", and a client cannot derive this from the count.
             */
            $ruleMissing = $segment->isDynamic() && $segment->rule()->isEmpty();

            $rows[] = [
                'id' => (int) $segment->id,
                'name' => (string) $segment->name,
                'kind' => (string) $segment->kind,
                'kind_label' => __($kinds[$segment->kind] ?? $segment->kind),
                'is_dynamic' => $segment->isDynamic(),
                'rule_missing' => $ruleMissing,
                'customers_count' => (int) $segment->customers()->count(),
                /*
                 * THE TIER SUMMARY TRAVELS WITH THE ROW so the list itself answers "which of my
                 * segments is live on my storefront" -- the question this whole slice exists for --
                 * without 25 further requests. `benefit` is NOT here: it is a paragraph, it belongs
                 * on the detail screen, and sending it 25 times would make the list payload the
                 * largest thing the app downloads for the smallest thing it shows.
                 */
                'tier' => [
                    'published' => (bool) $segment->tier_published,
                    'public_name' => $segment->tier_public_name === null
                        ? null
                        : (string) $segment->tier_public_name,
                    'rank' => (int) $segment->tier_rank,
                    'shown_to_shoppers' => in_array((int) $segment->id, $live, true),
                ],
            ];
        }

        return $this->success([
            'store_id' => $storeId,
            'segments' => $rows,
            /*
             * THE SHAPE `Api\DashboardController::CustomerList()` ALREADY PUBLISHES, key for key.
             * A third pagination spelling in one API is a client branch nobody asked for.
             */
            'pagination' => [
                'total' => $segments->total(),
                'per_page' => $segments->perPage(),
                'current_page' => $segments->currentPage(),
                'last_page' => $segments->lastPage(),
                'has_more' => $segments->hasMorePages(),
            ],
        ], 'customer segments');
    }

    /**
     * `GET api/admin/customer-segments/{id}/tier`
     *
     *     {id}       the SEGMENT, read as a METHOD ARGUMENT and never as `$request->id`:
     *                `Request::__get` reads `all()` BEFORE route parameters, so a query key of the
     *                same name would win and the handler would authorise one row while answering
     *                for another.
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *
     * READ ONLY. It writes nothing — not the tier, not a view count, not a timestamp.
     */
    public function show(Request $request, $id): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        /*
         * NO ROUTE-MODEL BINDING, and the id is coerced here rather than in a signature type. A
         * bound model resolves BEFORE any gate runs and would read the row for a principal this
         * handler is about to refuse; `(int)` on a non-numeric segment yields 0, which `forStore()`
         * matches against nothing — the same refusal as a foreign id, which is correct.
         */
        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        /*
         * "IS IT LIVE?" IS ASKED OF `ProgrammeTier`, NOT RE-SPELLED HERE, and that is the one piece
         * of this payload worth arguing about. The web view prints its badge on
         * `tier_published && trim(tier_public_name) !== ''`; `ProgrammeTier::publishedFor()` carries
         * the SAME rule as a query, with `whereNotNull` AND `!= ''` for the reason its docblock
         * gives — a published row with no shopper-facing name is not a tier, and falling back to the
         * internal name is the one thing that may not happen. A third spelling of that predicate is
         * how a phone comes to say "live" about a tier no shopper can see. Asking the authoritative
         * query means a change to the disclosure rule moves this endpoint with it.
         */
        $live = ProgrammeTier::publishedFor($storeId)
            ->contains(static fn (CustomerSegment $row): bool => (int) $row->id === (int) $segment->id);

        $kinds = CustomerSegment::kinds();

        return $this->success([
            'store_id' => $storeId,
            'segment' => [
                'id' => (int) $segment->id,
                /*
                 * THE INTERNAL NAME TRAVELS, AND ONLY BECAUSE THIS IS THE MERCHANT'S OWN DOOR. The
                 * owner's rule is that a SHOPPER-facing surface must not disclose segment
                 * definitions; `ProgrammeTier::publicPayload()` is what enforces that and builds two
                 * authored strings for the storefront. Here the reader is the merchant, holding
                 * `Manage Customer` for their own store, looking at the screen whose whole purpose
                 * is to print the internal and the public name SIDE BY SIDE so they can check which
                 * is which. Omitting it would make the app unable to say which segment it is showing.
                 */
                'name' => (string) $segment->name,
                'kind' => (string) $segment->kind,
                'kind_label' => __($kinds[$segment->kind] ?? $segment->kind),
                'is_dynamic' => $segment->isDynamic(),
                /*
                 * THE COUNT THE SCREEN PRINTS, computed and not stored — for a dynamic segment it
                 * CANNOT be stored, because its membership is its rule evaluated now, and computing
                 * the static ones the same way keeps one definition. The web `index()` docblock
                 * records the same decision: *"a cached `member_count` column would be the thing
                 * that drifts"*.
                 */
                'customers_count' => (int) $segment->customers()->count(),
            ],
            'tier' => [
                /*
                 * THE MERCHANT'S FOUR STORED VALUES, cast the way the model casts them so the app
                 * parses a real boolean and a real integer rather than `"0"` — which is TRUTHY in
                 * both languages. `result.dart` records 132 of 353 rows going red across 25 of 32
                 * response models from a server sending a type a model did not expect.
                 */
                'published' => (bool) $segment->tier_published,
                'public_name' => $segment->tier_public_name === null
                    ? null
                    : (string) $segment->tier_public_name,
                'benefit' => $segment->tier_benefit === null ? null : (string) $segment->tier_benefit,
                'rank' => (int) $segment->tier_rank,
                /*
                 * `shown_to_shoppers` IS NOT A SECOND SPELLING OF `published`, and that is why it is
                 * on the wire. A row can be `published` with a blank public name — the create form
                 * made that reachable before `updateTier()` existed — and `ProgrammeTier` treats it
                 * as UNPUBLISHED. An app that received `published` alone would tell a merchant a
                 * label is live on their storefront when no shopper can see it, which is the single
                 * most expensive thing this endpoint could get wrong.
                 */
                'shown_to_shoppers' => $live,
            ],
        ], 'customer segment tier');
    }

    /**
     * The three principals, in the order that works here.
     *
     * A VERBATIM MIRROR OF `CustomerSegmentController::permits()`, limb for limb, and the one place
     * this slice copies rather than shares. The web method reads `auth('web')->user()` itself and
     * returns `bool`; extracting it would mean editing a reviewed panel handler, which this slice is
     * not authorised to do as a shortcut. The copy is three limbs long and each is asserted against
     * the web door's behaviour by `Mkt005SegmentTierApiDoorTest`, in both directions, so the two
     * cannot silently drift.
     */

    /**
     * Write the merchant's four tier fields — the Flutter admin's counterpart to the web's
     * `CustomerSegmentController::updateTier()`.
     *
     * WHY THIS DOOR EXISTS AT ALL: the read half shipped as `show()` and the write half did not, so
     * the app could print a tier label and not change it while the web could. That asymmetry was
     * recorded as the one residual of the parity lane.
     *
     * THE REASON IT WAS HELD BACK, AND WHY THIS HANDLER IS NOT A COPY OF THE WEB ONE. `updateTier()`
     * reads all four fields unconditionally — `boolean('tier_published')`, `input('tier_public_name')`,
     * `input('tier_benefit')`, `input('tier_rank', 0)` — and that is CORRECT THERE, because the form is
     * rendered with the current values in it, so a browser always posts all four. An HTTP client does
     * not. A phone sending `tier_benefit` alone would have `boolean()` answer **false** for an absent
     * `tier_published` and silently take a live storefront label down, blank the benefit and zero the
     * rank: three unasked-for writes from one asked-for one. That is the defect `updateTier()` was
     * built to prevent, arriving through the door that mirrors it.
     *
     * SO THE WIRE CONTRACT HERE IS A PARTIAL UPDATE, keyed on KEY EXISTENCE and not on truthiness
     * (`has()`, not `filled()` — `filled()` would make `""` and `0` unsendable, and `""` is how a
     * merchant CLEARS a benefit and `0` is a real rank). A key the request does not carry is not
     * written. `App\Support\Commerce\ProductBundle::pricingRuleIn()` takes the same decision for the
     * same reason and is the in-repo precedent: `array_key_exists` rather than `??`, because a key
     * the caller omitted and a key they sent badly are different facts and must not collapse into
     * one. (THIS SENTENCE CITED `definitionFrom()` UNTIL `CitedMethodsExistTest` REFUSED IT — a
     * method of that name exists nowhere on that class, and the citation read as verified while
     * naming nothing. The plausible-sounding wrong name is the failure mode that test exists for.)
     *
     * AND THE PUBLISHED-WITH-NO-NAME INVARIANT IS CHECKED ON THE RESULT, NOT ON THE REQUEST, which is
     * the one place this door is deliberately STRICTER than the web's. The web rule is
     * `required_if:tier_published,1,true,on`, i.e. a statement about what was POSTED; under a partial
     * update the published flag and the name can arrive in different requests, so a request carrying
     * only `tier_published=1` would satisfy that rule and still leave a row `ProgrammeTier` refuses to
     * show. The merged values are what a shopper is affected by, so the merged values are what is
     * validated — the same predicate `ProgrammeTier::publishedFor()` applies (`published` AND a
     * non-blank public name), asked of the state this request would create.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        /* NO ROUTE-MODEL BINDING, for `show()`'s reason: a bound model resolves before any gate runs. */
        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        /*
         * THE TYPES OF WHATEVER ARRIVED. Every rule is `nullable`, because absence is meaningful here
         * and is handled below rather than by a rule; what these refuse is a key that IS present and
         * is the wrong shape. The `max:` figures are the web's, so the two doors cannot disagree about
         * what fits in the column.
         */
        $validator = \Validator::make($request->all(), [
            'tier_published' => 'nullable|boolean',
            'tier_public_name' => 'nullable|string|max:60',
            'tier_benefit' => 'nullable|string|max:255',
            'tier_rank' => 'nullable|integer|min:0|max:65535',
        ]);

        if ($validator->fails()) {
            return $this->error([], $validator->getMessageBag()->first());
        }

        /*
         * THE MERGE. `has()` asks whether the key is in the payload at all — a `null` value counts as
         * sent, which is how a merchant clears the public name or the benefit.
         */
        $published = $request->has('tier_published')
            ? $request->boolean('tier_published')
            : (bool) $segment->tier_published;

        $publicName = $request->has('tier_public_name')
            ? self::trimmedOrNull($request->input('tier_public_name'))
            : ($segment->tier_public_name === null ? null : (string) $segment->tier_public_name);

        $benefit = $request->has('tier_benefit')
            ? self::trimmedOrNull($request->input('tier_benefit'))
            : ($segment->tier_benefit === null ? null : (string) $segment->tier_benefit);

        $rank = $request->has('tier_rank')
            ? (int) $request->input('tier_rank')
            : (int) $segment->tier_rank;

        /*
         * THE INVARIANT, ON THE MERGED STATE. A published tier with no shopper-facing name is a row
         * `ProgrammeTier` will not show, so accepting it would store a state the product then lies
         * about — `show()`'s `shown_to_shoppers` would answer false while `published` answered true.
         * The message is the web's own, so a merchant reads one sentence on both surfaces.
         */
        if ($published && ($publicName === null || $publicName === '')) {
            return $this->error([], __(self::REFUSED_PUBLISHED_WITHOUT_NAME));
        }

        $wasPublished = (bool) $segment->tier_published;

        $segment->tier_published = $published;
        $segment->tier_public_name = $publicName;
        $segment->tier_benefit = $benefit;
        $segment->tier_rank = $rank;
        $segment->save();

        /*
         * WHICH WAY IT WENT, in the web handler's four cases and its words. "Saved" is true of every
         * transition and tells a merchant nothing about whether a label is now live on their
         * storefront, which is the one thing they opened this screen to change.
         */
        if ($published) {
            $message = $wasPublished
                ? __('The tier shoppers see has been updated.')
                : __('The tier is now shown to the shoppers in it.');
        } else {
            $message = $wasPublished
                ? __('The tier is no longer shown to shoppers.')
                : __('Saved. This tier is not shown to shoppers.');
        }

        /*
         * THE REPLY IS THE ROW AS IT NOW STANDS, including `shown_to_shoppers` from the authoritative
         * query rather than from the boolean just written — so an app re-renders from the server's
         * view of the world and cannot drift from it. `show()`'s payload shape is reused key for key,
         * because an app that can parse one of these must be able to parse the other.
         */
        $live = ProgrammeTier::publishedFor($storeId)
            ->contains(static fn (CustomerSegment $row): bool => (int) $row->id === (int) $segment->id);

        return $this->success([
            'store_id' => $storeId,
            'message' => $message,
            'segment' => [
                'id' => (int) $segment->id,
                'name' => (string) $segment->name,
            ],
            'tier' => [
                'published' => (bool) $segment->tier_published,
                'public_name' => $segment->tier_public_name === null ? null : (string) $segment->tier_public_name,
                'benefit' => $segment->tier_benefit === null ? null : (string) $segment->tier_benefit,
                'rank' => (int) $segment->tier_rank,
                'shown_to_shoppers' => $live,
            ],
        ], 'customer segment tier updated');
    }

    /**
     * `POST api/admin/customer-segments` — CREATE a segment, or re-save one by name (the web's UPSERT).
     *
     * THE FLUTTER ADMIN'S COUNTERPART TO `CustomerSegmentController::store()`, and it is a faithful port
     * of that handler rather than a new contract, limb for limb:
     *
     *   - UPSERT BY NAME WITHIN THE STORE. Re-posting an existing name UPDATES that segment's name, kind
     *     and rule — the contract the unique index enforces and the merchant's intent ("this is what
     *     that segment means now"). A new name creates a row.
     *   - THE TIER FIELDS ARE WRITTEN ON CREATE ONLY, which is a correction and not a limitation: the
     *     web records that re-saving a segment's RULE must not silently un-publish its tier and erase
     *     the benefit sentence a merchant wrote. An EXISTING segment's tier is edited where it is SHOWN,
     *     by {@see self::update()} — the only screen that can display the current wording and so the
     *     only one where a blank field means "clear this" rather than "I was not asked".
     *   - A DYNAMIC SEGMENT WITH NO RULE IS REFUSED, because `applyTo()` makes an empty definition match
     *     nothing; the rule is sanitised through `SegmentDefinition` on the way in as well as out, so an
     *     unknown key or an out-of-range value never reaches the column and a round trip cannot widen a
     *     segment.
     *   - `store_id` AND `created_by` ARE SET AS PROPERTIES, never filled. Neither is in `$fillable`, so
     *     no mass assignment — from this request or anywhere — can place a segment in another tenant,
     *     the defect class CLAUDE.md names as this codebase's most productive.
     *
     * Same gate, same store resolver, same refusal set as the rest of this class, and the validation
     * `max:` figures are the column widths the web uses, so the two surfaces cannot disagree about what
     * fits. Every refusal is HTTP 200 `status: 0`; never a 401.
     */
    public function store(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        $validator = \Validator::make($request->all(), [
            'name' => 'required|string|max:60',
            'kind' => 'required|string|in:'.implode(',', array_keys(CustomerSegment::kinds())),
            'tier_published' => 'nullable|boolean',
            'tier_public_name' => 'nullable|string|max:60|required_if:tier_published,1,true,on',
            'tier_benefit' => 'nullable|string|max:255',
            'tier_rank' => 'nullable|integer|min:0|max:65535',
        ], [
            'tier_public_name.required_if' => __(self::REFUSED_PUBLISHED_WITHOUT_NAME),
        ]);

        if ($validator->fails()) {
            return $this->error([], $validator->getMessageBag()->first());
        }

        $kind = (string) $request->input('kind');
        $name = trim((string) $request->input('name'));

        $definition = $kind === CustomerSegment::KIND_DYNAMIC
            ? SegmentDefinition::fromArray((array) $request->input('rules', []))
            : SegmentDefinition::fromArray([]);

        if ($kind === CustomerSegment::KIND_DYNAMIC && $definition->isEmpty()) {
            return $this->error([], __(self::REFUSED_DYNAMIC_NEEDS_RULE));
        }

        $segment = CustomerSegment::forStore($storeId)->where('name', $name)->first()
            ?? new CustomerSegment();

        $isNew = ! $segment->exists;

        $segment->name = $name;
        $segment->kind = $kind;
        $segment->definition = $definition->toStored();

        if ($isNew) {
            $segment->tier_published = $request->boolean('tier_published');
            $segment->tier_public_name = self::trimmedOrNull($request->input('tier_public_name'));
            $segment->tier_benefit = self::trimmedOrNull($request->input('tier_benefit'));
            $segment->tier_rank = (int) $request->input('tier_rank', 0);
        }

        $segment->store_id = $storeId;

        if ($isNew) {
            $segment->created_by = (int) $principal->id;
        }

        $segment->save();

        $live = ProgrammeTier::publishedFor($storeId)
            ->contains(static fn (CustomerSegment $row): bool => (int) $row->id === (int) $segment->id);

        $kinds = CustomerSegment::kinds();

        return $this->success([
            'store_id' => $storeId,
            'created' => $segment->wasRecentlyCreated,
            'message' => $segment->wasRecentlyCreated ? __('Segment created.') : __('Segment updated.'),
            'segment' => [
                'id' => (int) $segment->id,
                'name' => (string) $segment->name,
                'kind' => (string) $segment->kind,
                'kind_label' => __($kinds[$segment->kind] ?? $segment->kind),
                'is_dynamic' => $segment->isDynamic(),
                'customers_count' => (int) $segment->customers()->count(),
                'tier' => [
                    'published' => (bool) $segment->tier_published,
                    'public_name' => $segment->tier_public_name === null ? null : (string) $segment->tier_public_name,
                    'rank' => (int) $segment->tier_rank,
                    'shown_to_shoppers' => $live,
                ],
            ],
        ], 'customer segment saved');
    }

    /**
     * `DELETE api/admin/customer-segments/{id}` — remove a segment and its memberships.
     *
     * THE FLUTTER ADMIN'S COUNTERPART TO `CustomerSegmentController::destroy()`.
     *
     *   - `{id}` IS A METHOD ARGUMENT, never `$request->id`: `Request::__get` reads `all()` before route
     *     parameters, so a body key of the same name would win and the handler would authorise one row
     *     while deleting another. `(int)` on a non-numeric id yields 0, which `forStore()` matches
     *     against nothing — the same refusal as a foreign id, which is correct.
     *   - RESOLVED THROUGH `forStore()`, NEVER `find()`. `customer_segments` is in no `scoped_models`
     *     list, so a bare `find()` would let one merchant delete another's segment by guessing an id.
     *   - THE MEMBERSHIPS GO WITH IT, inside a transaction, keyed on `segment_id` ALONE — the web
     *     records that adding `store_id` here would let a mis-stamped row SURVIVE the delete, the exact
     *     orphan a later feature reads as a live membership. `segment_id` identifies one segment
     *     platform-wide and the segment was already resolved through the tenant predicate above.
     *
     * NO MONEY. Every refusal is HTTP 200 `status: 0` with the web screen's own sentence; never a 401.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        $deletedId = (int) $segment->id;

        DB::transaction(function () use ($segment): void {
            CustomerSegmentMember::where('segment_id', $segment->id)->delete();
            $segment->delete();
        });

        return $this->success([
            'store_id' => $storeId,
            'deleted' => $deletedId,
            'message' => __('Segment deleted.'),
        ], 'customer segment deleted');
    }

    /**
     * `GET api/admin/customer-segments/{id}/members` — the customers IN this segment, paginated.
     *
     * The read behind member management: a merchant curating a static segment needs to SEE who is in
     * it. Mirrors the web {@see \App\Http\Controllers\CustomerSegmentController::show()}'s customer
     * list, which answers for BOTH kinds through `CustomerSegment::customers()` — a static segment is
     * its rows, a dynamic one is its rule evaluated now — so this door does not branch on kind either.
     *
     * ONLY id + name travel, NOT the e-mail. The merchant may of course read their own customers'
     * contact details, but on the existing customer screens; this door answers "who is in this
     * segment", for which a name is enough, so it carries the least that identifies a row to remove.
     */
    public function members(Request $request, $id): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        $page = AdminApiStore::integer($request->query('page')) ?? 1;

        $customers = $segment->customers()
            ->orderBy('customers.id')
            ->paginate(self::MEMBERS_PER_PAGE, ['customers.id', 'customers.first_name', 'customers.last_name'], 'page', $page);

        $rows = [];

        foreach ($customers as $customer) {
            $rows[] = [
                'id' => (int) $customer->id,
                'name' => trim((string) $customer->first_name . ' ' . (string) $customer->last_name),
            ];
        }

        return $this->success([
            'store_id' => $storeId,
            'segment' => [
                'id' => (int) $segment->id,
                'name' => (string) $segment->name,
                'is_dynamic' => $segment->isDynamic(),
            ],
            'members' => $rows,
            'pagination' => [
                'total' => $customers->total(),
                'per_page' => $customers->perPage(),
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'has_more' => $customers->hasMorePages(),
            ],
        ], 'customer segment members');
    }

    /**
     * `POST api/admin/customer-segments/{id}/members` — add a customer to a STATIC segment.
     *
     *     customer_id   the shopper to add, resolved INSIDE this store.
     *
     * A faithful port of {@see \App\Http\Controllers\CustomerSegmentController::addMember()}:
     *   - REFUSED FOR A DYNAMIC SEGMENT, and not silently — its membership is its rule, so a
     *     hand-added row would be invisible on the rule-reading screen while sitting in the table.
     *   - THE CUSTOMER IS RESOLVED INSIDE THIS STORE. `customers.id` values are reused across tenants
     *     in a shared database, so a posted id naming another store's customer must not resolve;
     *     `Customer` IS in `scoped_models`, so the explicit `store_id` predicate is written out (the
     *     scope adds nothing for a principal who resolves no tenant). The soft-delete scope is kept,
     *     so a deleted customer cannot be added.
     *   - IDEMPOTENT: a double-submit is a success, not an error.
     *   - `store_id`/`added_by` set as properties, never from input.
     */
    public function addMember(Request $request, $id): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        if ($segment->isDynamic()) {
            return $this->error([], __(self::REFUSED_DYNAMIC_MEMBERS));
        }

        $customer = Customer::where('store_id', $storeId)
            ->where('id', AdminApiStore::integer($request->input('customer_id')) ?? 0)
            ->first();

        if ($customer === null) {
            return $this->error([], __(self::REFUSED_CUSTOMER_NOT_FOUND));
        }

        $existing = CustomerSegmentMember::where('segment_id', $segment->id)
            ->where('customer_id', $customer->id)
            ->where('store_id', $storeId)
            ->first();

        if ($existing === null) {
            $member = new CustomerSegmentMember();
            $member->segment_id = (int) $segment->id;
            $member->store_id = $storeId;
            $member->customer_id = (int) $customer->id;
            $member->added_by = (int) $principal->id;
            $member->save();
        }

        return $this->success([
            'store_id' => $storeId,
            'segment_id' => (int) $segment->id,
            'customer_id' => (int) $customer->id,
            'already_member' => $existing !== null,
            'message' => __('Customer added to the segment.'),
        ], 'customer segment member added');
    }

    /**
     * `DELETE api/admin/customer-segments/{id}/members/{customer}` — remove a customer from a segment.
     *
     * `{customer}` is a METHOD ARGUMENT, never request input, for the reason `show()`/`destroy()` give.
     * Keyed on segment + customer + store; a foreign segment id is `forStore()`-refused above, and a
     * foreign customer id simply matches no row (an idempotent no-op), never another tenant's.
     */
    public function removeMember(Request $request, $id, $customer): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        if (! $this->permits($principal)) {
            return $this->error([], __(self::REFUSED_NOT_AUTHORISED));
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->error([], __(self::REFUSED_NO_STORE));
        }

        $segment = CustomerSegment::forStore($storeId)->where('id', (int) $id)->first();

        if ($segment === null) {
            return $this->error([], __(self::REFUSED_NOT_FOUND));
        }

        CustomerSegmentMember::where('segment_id', $segment->id)
            ->where('customer_id', (int) $customer)
            ->where('store_id', $storeId)
            ->delete();

        return $this->success([
            'store_id' => $storeId,
            'segment_id' => (int) $segment->id,
            'customer_id' => (int) $customer,
            'message' => __('Customer removed from the segment.'),
        ], 'customer segment member removed');
    }

    /**
     * Trim to null, so `""` and `"   "` both clear the column rather than storing whitespace that
     * `ProgrammeTier`'s `!= ''` predicate would then treat as a name.
     */
    private static function trimmedOrNull($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function permits(User $principal): bool
    {
        if (UserPolicy::isOperator($principal)) {
            return true;
        }

        if ((int) $principal->creatorId() === (int) $principal->id) {
            return true;
        }

        return (bool) $principal->isAbleTo(self::PERMISSION);
    }
}
