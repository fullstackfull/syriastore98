<?php

namespace App\Support\Iam;

use Illuminate\Routing\Route;

/**
 * `IAM-001` — WHICH CAPABILITY A ROUTE NEEDS, for a SCOPED operator staff member.
 *
 * Read only by `App\Http\Middleware\OperatorCapabilityGate`, and only for a principal who holds a
 * row in `operator_capability_grants`. A FULL operator (no row) never reaches this class, so
 * nothing here can narrow what the platform's own operator may do.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `CLAUDE.md`: *"when a census hunts for something dangerous, enumerate the SAFE set instead. A
 * list of dangerous spellings is always short by the one nobody thought of."* `IAM-003` paid for
 * that lesson twice in this very family — `plan.delete` was missing from `proposed_actions` because
 * that list was built by reading the operator SURFACE and `PlanController@destroy`'s gate is in the
 * handler, and the census that replaced it read only one spelling of the operator test and measured
 * 15 where there are 36.
 *
 * So this class is **default-deny over its own surface**: `capabilityFor()` answers `DENY` for any
 * route on the operator surface that is not mapped, and the two-sided census in
 * `Tests\Feature\Security\OperatorCapabilityDelegationTest` fails if (a) a route carrying
 * `PlatformOperatorOnly` resolves no capability or (b) a key here names a handler no route uses.
 * A new operator screen is therefore a RED TEST rather than a screen a support assistant can open.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * THREE SETS, AND WHY THE SURFACE IS BIGGER THAN `PlatformOperatorOnly`
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * 1. `OPERATOR_SURFACE` — every route carrying `PlatformOperatorOnly`, keyed on
 *    `$route->getActionName()` (the skill's §7 rule: key on the handler, never on a uri spelling).
 *
 * 2. `SHARED_SURFACE` — every key in `config('operator_approvals.route_dispositions')`, which is
 *    the measured census of *operator-reachable handlers* — the union of "carries
 *    `PlatformOperatorOnly`" and "asks the operator question in the handler, in either spelling".
 *    It is already asserted against the booted route table in both directions by
 *    `OperatorPlanDeletionApprovalTest`, so reusing it rather than making a second copy is the
 *    same rule as citing a method rather than a line. **A member of this set maps either to a
 *    capability or to `SHARED`** — `SHARED` meaning "this door is not an operator capability; the
 *    handler's own authorization decides", which is true of authentication, public registration,
 *    a shopper's order and a gateway callback.
 *
 *    **THE FAIL-SAFE DIRECTION FOR A DOOR SHARED WITH MERCHANTS IS THE CAPABILITY, NOT `SHARED`.**
 *    This gate only ever applies to a scoped operator, so mapping a merchant-and-operator door to
 *    a capability costs a merchant nothing — a merchant is not an operator and never reaches this
 *    class. That is why `SettingController@SystemSettings` is `PLATFORM_CONFIGURATION` even though
 *    merchants post to it: for an operator that handler writes the PLATFORM's settings, and
 *    `getCurrentStore()` answers the hardcoded literal `1` for a `super admin`, so an unmapped
 *    scoped operator there would write into fallback store 1. `SHARED` is reserved for the small
 *    set a staff member must be able to use whatever they hold.
 *
 * 3. `BEYOND_THE_DISPOSITIONS` — four handlers that are operator doors and are NOT disposition
 *    keys, each with its reason. Declared separately so the two-sided census above stays exact:
 *    folding them into `SHARED_SURFACE` would make "every key is a disposition key" false and the
 *    repair would be to weaken the census. Each key is asserted to name a real method.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THIS DOES NOT CONFINE, STATED RATHER THAN LEFT TO BE DISCOVERED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A route in none of the three sets is not gated here, and a scoped operator reaches it exactly as
 * a FULL operator does. That is bounded rather than open-ended: outside these sets a `super admin`
 * holds no Laratrust permission (`isAbleTo()` refuses them for every name) and resolves no tenant
 * of their own, so the surface that remains is the one the dispositions census classified as safe
 * FOR AN OPERATOR. **"Safe for an operator" is not the same claim as "safe for a scoped
 * operator"**, and the honest statement is that this family confines the operator surface the
 * repository can enumerate, which is every `PlatformOperatorOnly` route plus every handler another
 * census measured as asking the operator question. A door that asks the operator question in a
 * third spelling would be invisible to both censuses and to this class.
 */
final class OperatorCapabilityMap
{
    /**
     * The answer for a door a staff member may use whatever they hold. Not a capability: the
     * handler's own authorization decides, as it does for everybody else.
     */
    public const SHARED = '__shared__';

    /** The answer for an operator-surface route this map does not name. Refuse. */
    public const DENY = '__deny__';

    /**
     * Every route carrying `PlatformOperatorOnly`, by `getActionName()`.
     *
     * Two-sided-asserted against the booted route table. If this list and that table disagree in
     * either direction the census fails — a new operator screen cannot ship reachable by a support
     * assistant, and a stale entry cannot sit here pretending to classify a route that has moved.
     *
     * @var array<string, string>
     */
    public const OPERATOR_SURFACE = [
        /* SaaS billing — plans, their coupons, their orders, and the bank-transfer receipts. */
        'App\Http\Controllers\PlanCouponController@index' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@create' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@store' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@show' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@edit' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@update' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanCouponController@destroy' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanController@planDisable' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\PlanController@refund' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\BankTransferController@orderapprove' => OperatorCapabilities::PLATFORM_BILLING,
        'App\Http\Controllers\BankTransferController@orderreject' => OperatorCapabilities::PLATFORM_BILLING,

        /* Platform-wide reading. `SuperAdminRevenueController` is REVENUE and not ANALYTICS on
           purpose: `PlatformRevenueSeparationIsTwoSidedTest` exists because platform revenue (what
           merchants pay Store Syria) and merchant sales are two different figures, and a staff
           member who may read traffic need not be able to read the platform's income. */
        'App\Http\Controllers\PlatformAnalyticsController@index' => OperatorCapabilities::PLATFORM_ANALYTICS,
        'App\Http\Controllers\PlatformAnalyticsController@export' => OperatorCapabilities::PLATFORM_ANALYTICS,
        'App\Http\Controllers\SuperAdminResourcesController@index' => OperatorCapabilities::PLATFORM_ANALYTICS,
        'App\Http\Controllers\SuperAdminRevenueController@index' => OperatorCapabilities::PLATFORM_REVENUE,

        /* Store 360 — one named tenant's own data. */
        'App\Http\Controllers\StoreThreeSixtyController@index' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\StoreThreeSixtyController@show' => OperatorCapabilities::PLATFORM_STORES,

        /* Identity documents. Personal data, so its own capability rather than a fold into
           `PLATFORM_STORES`: reading a merchant's dashboard and reading their passport are not the
           same permission to give somebody.

           `J31`, 2026-12-06 -- `@queue`, `@decideDocument` and `@decideRecord` LEFT this map, and
           it is a removal rather than a reclassification: their routes swapped
           `PlatformOperatorOnly` for `KycReviewerOnly` so that `J31`'s delegated reviewer can reach
           them at all, so no route behind the operator gate uses them and an entry here would be a
           statement about nothing. The `I10`/`I19` precedent under `PLATFORM_CONTENT` below is the
           same movement for the same reason. **They remain operator-reachable** -- the operator
           passes `KycReviewerOnly` through its operator limb -- and a SCOPED operator reaching them
           is now governed by that middleware plus `KycAccess::permitsReview()` rather than by this
           map, which is a narrowing of this census's reach and is recorded rather than implied.

           WHAT STAYS IS THE APPOINTMENT ITSELF, and it takes `PLATFORM_VERIFICATION` for the
           reason `DocumentationEditorialController@delegate` takes `PLATFORM_CONTENT`: what it
           grants is review of identity documents, not operator capability, so it belongs to its
           subject matter and not to `PLATFORM_STAFF`. **The capability is not the whole control
           here and must not be read as it**: `PLATFORM_VERIFICATION` IS grantable, so a scoped
           operator could otherwise appoint further readers of every tenant's passports -- the
           delegation-escalating-itself axis that `PLATFORM_STAFF`'s non-grantability closes one
           surface over. Both writers therefore ask `OperatorDelegations::isFullOperator()` in the
           handler as well, and `KycReviewerDelegationTest` drives a SCOPED operator holding exactly
           this capability against them with the route gate removed, so the two limbs are asserted
           separately instead of covering for each other. */
        'App\Http\Controllers\KycVerificationController@delegateReviewer' => OperatorCapabilities::PLATFORM_VERIFICATION,
        'App\Http\Controllers\KycVerificationController@revokeReviewer' => OperatorCapabilities::PLATFORM_VERIFICATION,

        /* The support-access desk. */
        'App\Http\Controllers\SupportAccessOperatorController@index' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,
        'App\Http\Controllers\SupportAccessOperatorController@store' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,
        'App\Http\Controllers\SupportAccessOperatorController@approve' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,
        'App\Http\Controllers\SupportAccessOperatorController@decline' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,
        'App\Http\Controllers\SupportAccessOperatorController@revoke' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,

        /* The SCOPED READ CONSOLE, `SUPPORT-004`'s fourth clause (2026-12-13). The same
           capability as the desk above, and the alternative was considered rather than skipped:
           these two handlers read a merchant's own orders, catalogue or customers, which is
           `PLATFORM_STORES`' subject matter, so requiring that capability TOO is the obvious
           tightening. It is refused for a reason this map should state. A holder of
           `PLATFORM_STORES` can already read a named tenant's data through Store 360 with NO
           grant, consent or expiry at all, so adding it here would guard nothing a grant does
           not already guard more narrowly -- while a support agent holding only
           `PLATFORM_SUPPORT_ACCESS` could request and receive a consented grant and then be
           unable to read under it, which is precisely the dormancy this clause was built to
           end (every real interaction pushed to `full`, the one scope that admits
           impersonation). The narrowing that matters here is not a second capability: it is
           the grant itself: `SupportAccessConsole::openableGrants()` serves only grants whose
           `grantee_id` IS the caller and that `SupportAccessGate::grantIsActive()` still admits,
           and `SupportAccessConsoleController::show()` re-asks `grantIsActive()` per hit, so a
           consent withdrawn or an expiry passed between two clicks refuses the second. */
        'App\Http\Controllers\SupportAccessConsoleController@index' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,
        'App\Http\Controllers\SupportAccessConsoleController@show' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,

        /* The two-person approval queue. A delegation that includes this is how `IAM-003`'s §5.2
           prerequisite — "at least two operator accounts provisioned" — becomes reachable, which is
           the one dependency this requirement discharges for another. */
        'App\Http\Controllers\OperatorApprovalController@index' => OperatorCapabilities::PLATFORM_APPROVALS,
        'App\Http\Controllers\OperatorApprovalController@approve' => OperatorCapabilities::PLATFORM_APPROVALS,
        'App\Http\Controllers\OperatorApprovalController@reject' => OperatorCapabilities::PLATFORM_APPROVALS,

        /* Operations: health, the incident log, and the maintenance notice every merchant sees. */
        'App\Http\Controllers\SuperAdminOperationsController@index' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\SuperAdminIncidentsController@index' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\SuperAdminIncidentsController@show' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\SuperAdminIncidentsController@store' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\SuperAdminIncidentsController@note' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\SuperAdminIncidentsController@transition' => OperatorCapabilities::PLATFORM_OPERATIONS,

        /* Identity documents, RESTORED 2026-12-06 after the `J31` swap removed them -- see
           `GATES_THAT_ADMIT_THE_OPERATOR` for the measurement. A scoped operator must hold
           `PLATFORM_VERIFICATION` to read or decide a tenant's passport, which is what the removal
           silently stopped requiring. The capability is unchanged from before the swap, so this
           restores the confinement rather than inventing a classification: these three are why
           `PLATFORM_VERIFICATION` exists, and without them it was a capability that unlocked
           nothing while a scoped operator read everything. */
        'App\Http\Controllers\KycVerificationController@queue' => OperatorCapabilities::PLATFORM_VERIFICATION,
        'App\Http\Controllers\KycVerificationController@decideDocument' => OperatorCapabilities::PLATFORM_VERIFICATION,
        'App\Http\Controllers\KycVerificationController@decideRecord' => OperatorCapabilities::PLATFORM_VERIFICATION,

        /* The editorial reading surface, added in the same change and for the same reason: the
           `I10`/`I19` swap to `DocumentationEditorialAccessOnly` took these two out of this map's
           reach as well. Lower severity than the identity documents -- unpublished editorial copy,
           not personal data -- and the same mechanism exactly, which is why it is fixed here rather
           than left as a second instance waiting to be found. `PLATFORM_CONTENT` is the capability
           its sibling `@delegate` already takes. */
        'App\Http\Controllers\DocumentationEditorialController@index' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\DocumentationEditorialController@preview' => OperatorCapabilities::PLATFORM_CONTENT,
        /* `@review` IS A THIRD INSTANCE AND THE WIDENING FOUND IT, which is the argument for having
           widened rather than only restored the three handlers the review named. It is a WRITE --
           `POST platform/documentation/review`, the editorial decision on an unreleased article --
           behind `DocumentationEditorialAccessOnly`, and it had no capability either. Nobody had
           looked for it: it was outside the one spelling, so no census had it in its input, and it
           is not in the set the KYC review named. A scoped operator holding only, say,
           `PLATFORM_ANALYTICS` could decide what the product's documentation says. */
        'App\Http\Controllers\DocumentationEditorialController@review' => OperatorCapabilities::PLATFORM_CONTENT,

        /* `P01-LEDGER-SEC-32` and `P01-F7`, declared 2026-12-06 at integration because
           `OperatorCapabilityDelegationTest` named all three by themselves -- the default-deny
           working as designed, on routes that DO carry `PlatformOperatorOnly`, which is the
           contrast that proves the hole above was about the GATE and not about diligence.

           Domain claims take `PLATFORM_STORES`: a claim decides which store answers on a hostname,
           and `@release` takes a merchant's live storefront address away, so it belongs with the
           store surface rather than with configuration. It is additionally the first route behind
           this gate wired to two-person approval (`host_claim.release`), so a scoped operator
           holding `PLATFORM_STORES` still cannot release one alone once enforcement is on.

           The security log takes `PLATFORM_OPERATIONS`, the capability the incident log above
           already uses: both are the platform's own operational record, and the log's rows include
           refusals on every other screen in this map -- so reading it is an operations act, and
           giving somebody the platform's incident history and its refusal history is one decision
           rather than two. */
        'App\Http\Controllers\SuperAdminHostClaimsController@index' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\SuperAdminHostClaimsController@release' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\SuperAdminSecurityLogController@index' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\PlatformMaintenanceController@index' => OperatorCapabilities::PLATFORM_OPERATIONS,
        'App\Http\Controllers\PlatformMaintenanceController@apply' => OperatorCapabilities::PLATFORM_OPERATIONS,

        /* Which features reach which stores. */
        'App\Http\Controllers\PlatformFeatureControlController@index' => OperatorCapabilities::PLATFORM_FEATURE_CONTROL,
        'App\Http\Controllers\PlatformFeatureControlController@state' => OperatorCapabilities::PLATFORM_FEATURE_CONTROL,
        'App\Http\Controllers\PlatformFeatureControlController@target' => OperatorCapabilities::PLATFORM_FEATURE_CONTROL,
        'App\Http\Controllers\PlatformFeatureControlController@pilot' => OperatorCapabilities::PLATFORM_FEATURE_CONTROL,

        /* The platform's own published words. `DocumentationEditorialController@delegate` is here
           and not under `PLATFORM_STAFF` although it grants somebody something: what it grants is
           editorial review of documentation, not operator capability, and `I19`'s own ruling made
           it NARROWER than the screen it sits on (a delegate must not delegate onward). */
        'App\Http\Controllers\PlatformContentController@index' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\PlatformContentController@edit' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\PlatformContentController@update' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\PlatformReleaseNotesController@index' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\PlatformReleaseNotesController@apply' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\DocumentationEditorialController@delegate' => OperatorCapabilities::PLATFORM_CONTENT,

        /* Operator staff. NOT GRANTABLE, so in practice only a FULL operator passes here — which
           is the rule that stops delegation widening itself. */
        'App\Http\Controllers\OperatorStaffController@index' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorStaffController@store' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorStaffController@capabilities' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorStaffController@revoke' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorStaffController@restore' => OperatorCapabilities::PLATFORM_STAFF,

        /* The operator-access SCOPING screen (the `operator-access` area), classified 2026-12-07 at
           integration -- `OperatorCapabilityDelegationTest` named all three by default-deny on routes
           that DO carry `PlatformOperatorOnly`. It SCOPES operator staff (restrict / lift which areas
           each one may reach), so it is the same self-governance as `OperatorStaffController` above
           and takes the same NOT-GRANTABLE `PLATFORM_STAFF`: a scoped operator must never widen or
           lift another operator's scope -- the rule that stops delegation widening itself. The
           handlers also check `OperatorAreaAccess::isUnrestrictedOperator()` directly (belt and
           braces), so the two limbs are asserted separately rather than covering for each other. */
        'App\Http\Controllers\OperatorAccessController@index' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorAccessController@restrict' => OperatorCapabilities::PLATFORM_STAFF,
        'App\Http\Controllers\OperatorAccessController@lift' => OperatorCapabilities::PLATFORM_STAFF,

        /* `J35` / ADM-001 operator decision queue (`platform/decisions`), classified 2026-12-07.
           READ-ONLY -- it lists what is awaiting an operator decision and routes to the screen that
           owns each one, holding no writer at all (`OperatorDecisionQueueTest` asserts against the
           booted router that no state-changing route exists under the path). `PLATFORM_APPROVALS`,
           the capability the two-person approval queue beside it already uses: the decision queue is
           the approvals/decisions hub, and each item's ACTION screen enforces its OWN capability
           (KYC -> `PLATFORM_VERIFICATION`, support access -> `PLATFORM_SUPPORT_ACCESS`), so this
           gates visibility of the aggregated list and never a decision itself.

           CHOSEN BREADTH, NOT A HOLE (independent review, 2026-12-07): the aggregated list shows
           cross-domain METADATA -- a verification's merchant and store, a support-access request's
           scope / expiry / requester, a plan request's merchant and plan -- to a holder of
           `PLATFORM_APPROVALS` alone, which is wider than the two-person queue and reaches domains
           whose dedicated screens that holder cannot open. It is read-only, exposes queue metadata
           and not the identity documents or support data themselves, and no action is possible
           without the per-domain capability, so it is not a tenant-isolation or escalation defect;
           it is the price of a single decisions hub, recorded here so the breadth is a decision
           rather than a surprise. Strict per-domain least privilege on the LIST would mean splitting
           the hub or filtering its rows by the viewer's capabilities, which `J35` did not ask for. */
        'App\Http\Controllers\OperatorDecisionQueueController@index' => OperatorCapabilities::PLATFORM_APPROVALS,

        /* The Lynomia integration console. First-party module, super-admin group. */
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@show' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@remoteHealth' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@approve' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@decommission' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@reauthenticate' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@restore' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@resume' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@revoke' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@suspend' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@issueCommerceCredential' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@revokeCommerceCredential' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@storeAddon' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@grantAddon' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@updateMarketingAllowance' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
        'Workdo\LynomiaChat\app\Http\Controllers\SuperAdmin\IntegrationController@updateSeats' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
    ];

    /**
     * THE TWO CLOSURE ROUTES, BY URI PREFIX — because `getActionName()` cannot tell them apart.
     *
     * Every closure route in the application answers the single string `Closure`, so a `Closure`
     * key in `OPERATOR_SURFACE` would require `PLATFORM_INTEGRATIONS` of a scoped operator on EVERY
     * unnamed closure route in the product. `IAM-003`'s own census states this blind spot and pins
     * the count at two; this map resolves those two by the only thing that distinguishes them.
     *
     * Asserted: exactly the operator-surface routes whose action is `Closure` match a prefix here,
     * and every prefix here matches at least one.
     *
     * @var array<string, string>
     */
    public const OPERATOR_SURFACE_CLOSURES = [
        'zid/' => OperatorCapabilities::PLATFORM_INTEGRATIONS,
    ];

    /**
     * Every key of `config('operator_approvals.route_dispositions')`, mapped to a capability or to
     * `SHARED`. Two-sided-asserted against that config.
     *
     * Entries already in `OPERATOR_SURFACE` are NOT repeated: `capabilityFor()` asks the operator
     * surface first, and a value in two places is the duplicated-figure hazard `CLAUDE.md` records.
     * The census therefore accepts a disposition key that is covered by either list.
     *
     * @var array<string, string>
     */
    public const SHARED_SURFACE = [
        /*
         * `SHARED` — the small set a staff member must be able to use whatever they hold. Each is
         * a door whose operator branch is not an operator CAPABILITY.
         */

        /* Authentication. Gating sign-in on a capability would lock a staff member out of the
           product entirely, which is the `FinancePermission` lockout `CLAUDE.md` names. */
        'App\Http\Controllers\Auth\AuthenticatedSessionController@store' => self::SHARED,
        'App\Http\Controllers\Api\DashboardController@login' => self::SHARED,

        /* Public self-registration. It creates the registrant's own tenant; nobody signed in. */
        'App\Http\Controllers\Auth\RegisteredUserController@store' => self::SHARED,

        /* Their own notifications. Reading and dismissing a notice addressed to you is not a
           platform capability, and withholding it would make the layout's bell inert. */
        'App\Http\Controllers\MerchantNotificationController@markRead' => self::SHARED,
        'App\Http\Controllers\MerchantNotificationController@markAllRead' => self::SHARED,

        /* The disposition's own reason: "This handler REFUSES the operator outright, so there is no
           operator action here to govern." A capability would be dead code. */
        'App\Http\Controllers\FlashSaleController@updateStatus' => self::SHARED,

        /* A shopper's order through the storefront or the till. The handler's own `isOperator` test
           is a RESTRAINT (it refuses an operator who has selected no store), so the operator branch
           is narrower than the merchant one and this map must not widen it by gating the door. */
        'App\Http\Controllers\OrderController@store' => self::SHARED,

        /* A payment provider's trigger. Nobody navigates here and no session is involved. */
        'App\Http\Controllers\PaymentController@handlePaymeraTrigger' => self::SHARED,

        /* A MERCHANT ENDS OR RESUMES THEIR OWN SUBSCRIPTION. Both handlers REFUSE a platform
           operator outright ("A platform operator cannot cancel a subscription from this screen. It
           belongs to the merchant's own account."), so the `isOperator` test is a RESTRAINT and not
           a capability -- the exact shape as `OrderController@store` below, and `SHARED` for the same
           reason: there is no operator-alone action here to govern and a capability would be dead
           code. Classified 2026-12-07; the dispositions census moved 37 -> 39 and named both. */
        'App\Http\Controllers\SubscriptionController@cancel' => self::SHARED,
        'App\Http\Controllers\SubscriptionController@resume' => self::SHARED,

        /* A MERCHANT MOVES THEIR OWN TICKET'S STATUS, and the operator is REFUSED by name:
           «Support tickets belong to a store. Open a merchant through support access to work
           theirs.» So the `isOperator` test is a RESTRAINT in exactly the two senses above, and
           `SHARED` for exactly their reason -- there is no operator-alone action to govern and a
           capability would be dead code. The sentence also points at the door that IS governed:
           `PLATFORM_SUPPORT_ACCESS`, through `StoreController@changeStore` and the support
           console. READ FROM THE HANDLER rather than inferred from the commit subject.
           Classified 2026-12-13: the door arrived with `SUPPORT-001 (d)` / `D-P6-14` in
           `a00e84bd2` and the dispositions census had been red on the shared branch since, 39
           against a measured 40, for the same reason this lane's own two handlers were -- that
           census lives in `tests/Feature/Security` and was in neither slice's per-slice set. */
        'App\Http\Controllers\SupportTicketController@ticket_status_change' => self::SHARED,

        /*
         * CAPABILITIES. Each of these doors does something on the platform's behalf when an
         * operator drives it, so a scoped operator needs the capability that names it.
         */

        /* Money into and out of a merchant's wallet. `api/admin` routes the shipped Flutter app
           reaches, and the dangerous direction (`deductBalanceApi`) takes value away. */
        'App\Http\Controllers\StoreFinanceController@addBalanceApi' => OperatorCapabilities::PLATFORM_REVENUE,
        'App\Http\Controllers\StoreFinanceController@deductBalanceApi' => OperatorCapabilities::PLATFORM_REVENUE,

        /* Reaching into a merchant's tenant. The handler's own docblock calls `changeStore()` *"THE
           SECOND WAY INTO A MERCHANT'S TENANT"* under `SUPPORT-004`, so it takes the same
           capability as the support-access desk rather than `PLATFORM_STORES`: choosing which
           merchant to BE is a support-access decision, not a reading one. */
        'App\Http\Controllers\StoreController@changeStore' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,

        /* Merchant accounts and their stores, customers and catalogue flags. */
        'App\Http\Controllers\StoreController@store' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\StoreController@destroy' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\Api\DashboardController@createStoreApi' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\UserController@store' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\UserController@userUnable' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\CustomerController@store' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\CustomerController@customerStatus' => OperatorCapabilities::PLATFORM_STORES,
        'App\Http\Controllers\ProductLabelController@changeStatus' => OperatorCapabilities::PLATFORM_STORES,

        /* Platform configuration: the settings screens, the geography tables every store picks an
           address from, the language list, the mail templates, and the add-on switch. */
        'App\Http\Controllers\SettingController@settingForm' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\SettingController@SystemSettings' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\SettingController@BusinessSettings' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\SettingController@ChatgptSettings' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\SettingController@RecaptchaSetting' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\SettingController@getEmailSettingFields' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\AppSettingController@image_delete' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\CountryController@store' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\CountryController@update' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\CountryController@destroy' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\StateController@destroy' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\CityController@destroy' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\LanguageController@disableLang' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\EmailTemplateController@updateEmailNotificationStatus' => OperatorCapabilities::PLATFORM_CONFIGURATION,
        'App\Http\Controllers\ModuleController@enable' => OperatorCapabilities::PLATFORM_CONFIGURATION,

        /* The platform's menus and custom links. */
        'App\Http\Controllers\MenuController@deleteItem' => OperatorCapabilities::PLATFORM_CONTENT,
        'App\Http\Controllers\MenuItemsController@deleteCustomLink' => OperatorCapabilities::PLATFORM_CONTENT,
    ];

    /**
     * FOUR OPERATOR DOORS THAT ARE NOT DISPOSITION KEYS, each with its reason.
     *
     * Declared apart from `SHARED_SURFACE` so that *"every key there is a disposition key"* stays
     * an exact two-sided assertion. Folding these in would have made that assertion false and the
     * cheapest repair would have been to weaken it — which is how a census stops measuring.
     *
     * Every key here is asserted to name a method that exists, the way `CitedMethodsExistTest`
     * asserts a docblock's citations: a renamed handler must fail rather than silently stop being
     * gated.
     *
     * @var array<string, string>
     */
    public const BEYOND_THE_DISPOSITIONS = [
        /* Impersonation. `SUPPORT-004` wired consent and expiry into this door; a scoped operator
           reaching it without the support-access capability would be the unconstrained door that
           requirement exists to narrow. */
        'App\Http\Controllers\StoreController@LoginWithAdmin' => OperatorCapabilities::PLATFORM_SUPPORT_ACCESS,

        /* ENDING an impersonated session. `SHARED` deliberately and emphatically: a staff member
           who could enter a tenant but not leave it would be stuck inside somebody else's account,
           and the way out must never depend on a capability somebody can revoke mid-session. */
        'App\Http\Controllers\StoreController@ExitAdmin' => self::SHARED,

        /* Deleting a plan. `IAM-003` §4.1a measured this as the IRREVERSIBLE form of
           `plan.disable`, through a door whose gate is in the handler — the exact shape a surface
           census cannot see. It is governed by two-person approval and it is also a billing
           capability: the two are independent, because approval asks "did a second person agree"
           and this asks "may this person ask at all". */
        'App\Http\Controllers\PlanController@destroy' => OperatorCapabilities::PLATFORM_BILLING,

        /* Deleting a user. `docs/security/P0-USER-DELETION-CASCADE.md` is the analysis; for an
           operator this door reaches a merchant's own account, so it takes the merchant-account
           capability. The merchant branch of the same door is unaffected: a merchant is not an
           operator and never reaches this class. */
        'App\Http\Controllers\UserController@destroy' => OperatorCapabilities::PLATFORM_STORES,
    ];

    /**
     * Which capability this route needs of a SCOPED operator.
     *
     * Answers `SHARED` for a door any staff member may use, `DENY` for a route on the operator
     * surface this map does not name, a capability name for everything it does name, and `null`
     * for a route outside all three sets — on which this family has nothing to say and the
     * handler's own authorization applies unchanged.
     */
    public static function capabilityFor(?Route $route): ?string
    {
        if ($route === null) {
            return null;
        }

        $action = $route->getActionName();

        if (isset(self::OPERATOR_SURFACE[$action])) {
            return self::OPERATOR_SURFACE[$action];
        }

        if (isset(self::BEYOND_THE_DISPOSITIONS[$action])) {
            return self::BEYOND_THE_DISPOSITIONS[$action];
        }

        if (isset(self::SHARED_SURFACE[$action])) {
            return self::SHARED_SURFACE[$action];
        }

        /*
         * DEFAULT-DENY, AND ONLY WITHIN THE GATE'S OWN SURFACE. A route carrying
         * `PlatformOperatorOnly` that nothing above named is a new operator screen: refuse it, and
         * let the census say which one it is. Asking the middleware list rather than a uri keeps
         * this true for a screen declared anywhere, including a module's own route file.
         */
        if (self::carriesTheOperatorGate($route)) {
            foreach (self::OPERATOR_SURFACE_CLOSURES as $prefix => $capability) {
                if (str_starts_with($route->uri(), $prefix)) {
                    return $capability;
                }
            }

            return self::DENY;
        }

        return null;
    }

    /** Whether the route carries `PlatformOperatorOnly`, however it was spelled on the route. */
    /**
     * EVERY MIDDLEWARE WHOSE OPERATOR LIMB IS `PlatformOperatorOnly`'s OWN -- i.e. every gate that
     * admits the platform operator and therefore every gate behind which a SCOPED operator must
     * still be confined by this map.
     *
     * **THIS WAS ONE SPELLING UNTIL 2026-12-06 AND THAT COST A CROSS-TENANT READ OF PERSONAL DATA.**
     * `capabilityFor()` default-denies only within this method's answer, so a route this method does
     * not recognise resolves `null`, and `OperatorCapabilityGate::handle()` reads `null` as *"the
     * handler's own authorization applies, unchanged"* and calls `$next($request)`. When owner
     * ruling `J31` moved `platform/verification`, `.../documents/{document}/decide` and
     * `.../{record}/decide` from `PlatformOperatorOnly` to `KycReviewerOnly`, those three handlers
     * left this map in the same change -- and the note under *Identity documents* above recorded
     * the reason as *"a SCOPED operator reaching them is now governed by that middleware plus
     * `KycAccess::permitsReview()` rather than by this map"*. **That sentence was false in the one
     * direction that mattered:** `permitsReview()` is operator-first, so it returns true at
     * `UserPolicy::isOperator()` for a scoped staff member -- `OperatorStaffController::store()`
     * sets `$staff->type = UserPolicy::PLATFORM_ADMIN`, scoping lives only in
     * `operator_capability_grants`, and nothing on that path read it. So a staff member provisioned
     * with `content_editor` (platform content only), AND one whose delegation had been REVOKED,
     * could read and decide every tenant's identity documents. Governance did not move; it vanished.
     *
     * The failure was invisible to the two censuses in this area for the same reason the hole
     * existed: both compute their subject set from *routes carrying `PlatformOperatorOnly`*, so the
     * three routes left the input at the moment they lost the confinement. A dangerous-spellings
     * list is always short by the one nobody thought of, and here the list had exactly one entry.
     *
     * `DocumentationEditorialAccessOnly` is the identical shape from the `I10`/`I19` precedent and
     * was checked rather than assumed: its two handlers were also absent from this map, so the same
     * hole existed on the editorial surface at lower severity. Both are closed by this list plus the
     * entries restored in `OPERATOR_SURFACE`.
     *
     * TWO HALVES DELIBERATELY, BECAUSE EITHER ALONE DECAYS. The explicit entries say which
     * capability each handler belongs to, which is the real control; this list makes the DEFAULT
     * deny reach the next gate somebody swaps, so the next `J31` fails a census instead of opening
     * a door. Adding a gate here without entries turns its routes into default-deny, which locks a
     * scoped operator out until somebody classifies them -- the safe direction, and the one a
     * census names.
     *
     * @var list<string>
     */
    public const GATES_THAT_ADMIT_THE_OPERATOR = [
        'PlatformOperatorOnly',
        'KycReviewerOnly',
        'DocumentationEditorialAccessOnly',
    ];

    public static function carriesTheOperatorGate(Route $route): bool
    {
        foreach (array_filter($route->middleware(), 'is_string') as $middleware) {
            foreach (self::GATES_THAT_ADMIT_THE_OPERATOR as $gate) {
                if (str_contains($middleware, $gate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every capability some route in this map requires. Used by the vocabulary census to assert
     * that no capability is a name nothing opens — a capability an operator can grant and which
     * unlocks nothing is the *"stores a scope nothing reads"* failure `SUPPORT-005` names.
     *
     * @return list<string>
     */
    public static function capabilitiesInUse(): array
    {
        $seen = [];

        foreach ([self::OPERATOR_SURFACE, self::SHARED_SURFACE, self::BEYOND_THE_DISPOSITIONS, self::OPERATOR_SURFACE_CLOSURES] as $set) {
            foreach ($set as $capability) {
                if ($capability !== self::SHARED && $capability !== self::DENY) {
                    $seen[$capability] = true;
                }
            }
        }

        return array_values(array_keys($seen));
    }
}
