<?php

namespace App\Support\Marketing;

use App\Models\User;
use App\Services\MarketingScreenAccess;

/**
 * `MKT-001` — «قسم تسويق مستقل مرتبط بالتحليلات». WHAT THE MARKETING SECTION CONTAINS.
 * =================================================================================================
 *
 * The requirement is *"an independent marketing section, linked to analytics"*, and
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row classifies its residual into six
 * clauses. Two of them are the subject of this class, and the row says of both that **no owner
 * decision is needed**:
 *
 *   **(b) NOT IMPLEMENTED — the REVERSE direction.** *"No analytics, report or finance screen links
 *   to any marketing screen. Buildable with no owner decision: it is the mirror of (a), one shared
 *   partial plus an include."*
 *
 *   **(c) NOT IMPLEMENTED — a marketing landing/overview.**
 *
 * (c) is the measurable one: `CompanyMenuListener` registers `marketing` with **`'route' => ''`** —
 * a sidebar parent that is a container and nothing else. A merchant who thinks "marketing" has
 * nowhere to go; they must already know which of seven children they want. That is the opposite of
 * `MKT-002`'s *«تجربة بسيطة افتراضياً»* — simple by default.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE LIST, AND IT IS HELD AGAINST THE MENU REGISTRY BY A TEST RATHER THAN BY HOPE
 * -------------------------------------------------------------------------------------------------
 *
 * The seven capabilities below are already declared once, in `App\Listeners\CompanyMenuListener`,
 * with their routes and permissions. A hand-kept second list is the duplicated-figure hazard this
 * project records repeatedly — eleven docblocks carried a stale model-caching figure and nothing
 * checked any of them. So `MarketingSectionRegistryTest` re-derives the set from that listener's
 * source **in both directions**: a capability added to the menu and not here fails, and a name here
 * that the menu does not register fails too. The duplication is real; what makes it safe is that
 * something reads both.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE IS THE DESTINATION'S OWN QUESTION, AND WHERE IT CANNOT BE, IT IS THE NARROWER ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `resources/views/marketing/_analytics_link.blade.php` — direction (a), already built — records the
 * rule this follows: *"the question asked here is the question the route will answer, from one
 * predicate, and a refused principal is shown nothing rather than a link to a refusal."* It also
 * records why `@permission` is the wrong test: Laratrust has no super-admin bypass, so
 * `isAbleTo()` alone hides a link from the platform operator, whom the route admits.
 *
 * Five of the seven destinations share exactly one predicate — {@see MarketingScreenAccess::refusal}
 * — so for those the question here IS the destination's question, called rather than copied.
 *
 * **THE OTHER TWO ARE ASKED A NARROWER QUESTION ON PURPOSE, AND THE DIRECTION OF THAT ERROR IS THE
 * WHOLE ARGUMENT.** `CustomerSegmentController::permits()` and `RecoveryQueueController::permits()`
 * are *operator OR tenant owner OR permission*; both methods are `private`, and extracting them
 * would mean editing two controllers on a path this slice does not otherwise touch. So those two
 * tiles ask *operator OR permission*:
 *
 *   - It is a **subset** of what the destination admits, so this cannot show a link to a refusal.
 *     The error it CAN make is hiding a tile from somebody who could open it — a usability loss on
 *     one surface, while the sidebar still carries both entries.
 *   - **And in practice it admits them anyway, which is measured and not assumed:** the owner pass
 *     exists for a merchant whose seeded role predates a permission name, and `Manage Customer` and
 *     `Abandon Cart` are both granted to the `admin` role by `Utility::addNewData()` — the call that
 *     runs on every successful login. A tenant owner holds that role.
 *
 * {@see \Tests\Unit\Marketing\MarketingSectionRegistryTest::test_the_declared_gate_asymmetry_is_still_the_two_it_names()}
 * pins WHICH two tiles ask the narrower question, and
 * {@see \Tests\Unit\Marketing\MarketingSectionRegistryTest::test_the_premise_of_the_asymmetry_the_two_destinations_admit_the_tenant_owner()}
 * pins the premise it rests on -- that both destinations still admit the tenant owner -- so the
 * asymmetry cannot silently invert into the dangerous one.
 *
 * THIS SENTENCE NAMED A TEST THAT DOES NOT EXIST (`MarketingSectionGateTest`) until the slice's own
 * authorization review grepped for it. Both assertions were real and in `MarketingSectionRegistryTest`
 * all along, so the CLAIM was true and only the KEY was wrong -- which is the failure mode CLAUDE.md
 * §3 records for a line citation, arriving here as a *name*: a reader checking the argument would
 * have found nothing and concluded the argument was unasserted. Cited by METHOD for the same reason
 * a line is not cited at all.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * It computes no figure and counts no row. `MKT-001`'s clause (d) — rate figures on the overview —
 * *"need a definition first and are recorded in the decision register, not built"*, and a tile
 * showing a number nobody has defined is the thing `PHASE-05-METRIC-DEFINITIONS.md` exists to
 * prevent. An overview that routes is the whole of (c); an overview that measures is (d), and (d)
 * is not engineering's to start.
 */
final class MarketingSection
{
    /**
     * THE SEVEN CAPABILITIES, in the order a merchant meets them.
     *
     * `gate` names which question the tile asks. `MarketingScreenAccess::refusal()` is the shared
     * predicate five of the destinations literally call; `screen_access_subset` marks the two whose
     * own predicate is wider, so the asymmetry is declared in the data rather than hidden in a
     * branch — see the class docblock.
     *
     * `description` IS THE ONLY STRING CHOSEN HERE and it says what the capability is FOR, not what
     * it is called: a tile whose text repeats its own title helps nobody decide.
     *
     * @var list<array{name: string, title: string, route: string, permission: string, icon: string, description: string, gate: string}>
     */
    public const CAPABILITIES = [
        /*
         * `P05-09`. THE CAMPAIGN COMPOSER, FIRST, because it is the thing a merchant comes to this
         * section to do and `MKT-002`'s «تجربة بسيطة افتراضياً» puts it before the discount
         * mechanics. Its gate is `screen_access` -- the SHARED predicate, literally called by
         * `MarketingCampaignController::resolveStore()` -- so the question this tile asks IS the
         * question the route answers, which is the property the class docblock above calls the rule
         * and which five of the other tiles also meet.
         *
         * ITS PERMISSION IS `Manage Campaigns` AND NOT THE SECTION'S OWN `Manage Marketing`, which
         * this tile first shipped with for one release and which broke a different property of this
         * screen: every principal who can reach the overview holds `Manage Marketing` by
         * construction, so a tile asking for it is never filtered out and the honest empty state
         * below became unreachable. `MarketingOverviewScreenTest::test_a_principal_entitled_to_the_
         * section_and_nothing_in_it_is_told_so` is what said so. The name is seeded in
         * `Utility::addNewData()`'s `$companyNewPermission`, which runs on every login, so this is
         * not the lockout shape `GatedPermissionNamesAreSeededTest` guards against.
         */
        [
            'name' => 'marketing_campaigns',
            'title' => 'Campaigns',
            'route' => 'marketing.campaigns.index',
            'permission' => 'Manage Campaigns',
            'icon' => 'send',
            'description' => 'A message written once and sent to a group of shoppers who agreed to hear from you.',
            'gate' => 'screen_access',
        ],
        /*
         * `MKT-005`. THE REFERRAL PROGRAMME REPORT. Its gate is `screen_access` -- the shared
         * predicate `ReferralProgrammeController::resolveStore()` literally calls -- so this tile
         * asks the question the route answers.
         *
         * ITS PERMISSION IS `Manage Referrals` AND NOT THE SECTION'S OWN `Manage Marketing`, and
         * the first attempt at this tile used the latter with a paragraph here arguing it was
         * harmless because the campaign tile would still be filtered. THAT ARGUMENT WAS WRONG and
         * is kept as a warning: the overview's empty state needs EVERY tile to be filterable, not
         * just one, so a single tile asking for the section permission is enough to make it
         * unreachable. `MarketingOverviewScreenTest::test_a_principal_entitled_to_the_section_and_
         * nothing_in_it_is_told_so` is the test that says so, for the second time in two slices.
         */
        [
            'name' => 'marketing_referrals',
            'title' => 'Referral programme',
            'route' => 'marketing.referrals.index',
            'permission' => 'Manage Referrals',
            'icon' => 'users',
            'description' => 'What your customers have earned for introducing other customers, and what was taken back.',
            'gate' => 'screen_access',
        ],
        /*
         * `MKT-005` — «نقاط ولاء». THE LOYALTY PROGRAMME'S OWN TILE.
         *
         * `Manage Loyalty` AND NOT `Manage Marketing`, for the third time in three slices and with
         * the reason now written in two other places: the overview filters its tiles by permission
         * and `Manage Marketing` gates the overview itself, so a tile asking for it is visible to
         * everybody who can reach the page and the honest empty state becomes unreachable.
         */
        [
            'name' => 'marketing_loyalty',
            'title' => 'Loyalty points',
            'route' => 'marketing.loyalty.index',
            'permission' => 'Manage Loyalty',
            'icon' => 'award',
            'description' => 'What your customers earn for shopping with you, and what a point is worth when they spend it.',
            'gate' => 'screen_access',
        ],
        /*
         * `MKT-003`. THE PROMOTION SITS NEXT TO COUPONS AND BEFORE THEM, because it is the discount
         * a shopper does not have to know about: it resolves first and a coupon then applies to
         * what is left to pay. `Manage Promotions` and not `Manage Marketing`, for the fourth time
         * and the same reason as the three tiles above.
         */
        [
            'name' => 'marketing_promotions',
            'title' => 'Buy and get free',
            'route' => 'marketing.promotions.index',
            'permission' => 'Manage Promotions',
            'icon' => 'gift',
            'description' => 'Give an item away when a shopper buys enough of them. The cheapest qualifying item is the free one.',
            'gate' => 'screen_access',
        ],
        [
            'name' => 'coupon',
            'title' => 'Coupons',
            'route' => 'coupon.index',
            'permission' => 'Manage Coupon',
            'icon' => 'ticket',
            'description' => 'Discount codes a shopper types at checkout.',
            'gate' => 'screen_access',
        ],
        [
            'name' => 'flashsale',
            'title' => 'Flash Sale',
            'route' => 'flash-sale.index',
            'permission' => 'Manage Flash Sale',
            'icon' => 'bolt',
            'description' => 'A price reduction that runs for a fixed window.',
            'gate' => 'screen_access',
        ],
        [
            'name' => 'customer_segments',
            'title' => 'Customer segments',
            'route' => 'customer-segments.index',
            'permission' => 'Manage Customer',
            'icon' => 'users-group',
            'description' => 'Static and dynamic groups of shoppers to act on.',
            'gate' => 'screen_access_subset',
        ],
        [
            'name' => 'recovery_queue',
            'title' => 'Recovery queue',
            'route' => 'recovery-queue.index',
            'permission' => 'Abandon Cart',
            'icon' => 'rotate-clockwise',
            'description' => 'Baskets and payments that were left unfinished.',
            'gate' => 'screen_access_subset',
        ],
        [
            'name' => 'abandon_cart',
            'title' => 'Abandoned baskets',
            'route' => 'abandon.carts.handled',
            'permission' => 'Manage Cart',
            'icon' => 'shopping-cart',
            'description' => 'Which baskets were left, and what was sent about them.',
            'gate' => 'screen_access',
        ],
        [
            'name' => 'wishlist',
            'title' => 'Abandoned wishlists',
            'route' => 'wishlist.index',
            'permission' => 'Manage Wishlist',
            'icon' => 'heart',
            'description' => 'Saved items a shopper never bought.',
            'gate' => 'screen_access',
        ],
        [
            'name' => 'newsletter',
            'title' => 'Newsletter',
            'route' => 'newsletter.index',
            'permission' => 'Manage Newsletter',
            'icon' => 'mail',
            'description' => 'Addresses collected from the storefront.',
            'gate' => 'screen_access',
        ],
    ];

    private function __construct()
    {
    }

    /**
     * THE CAPABILITIES THIS PRINCIPAL MAY ACTUALLY OPEN.
     *
     * @return list<array{name: string, title: string, route: string, permission: string, icon: string, description: string, gate: string}>
     */
    public static function visibleFor(?User $user): array
    {
        return array_values(array_filter(
            self::CAPABILITIES,
            static fn (array $capability): bool => self::permits($user, $capability)
        ));
    }

    /**
     * MAY THIS PRINCIPAL OPEN THIS ONE CAPABILITY?
     *
     * Both arms call {@see MarketingScreenAccess::refusal()} today, and the `gate` key is still
     * carried rather than collapsed: it records WHICH question each tile is asking, which is the
     * thing a reader needs when one of the two destinations changes its own predicate. Collapsing
     * it would make the asymmetry in the class docblock unreadable from the code.
     *
     * @param  array{name: string, title: string, route: string, permission: string, icon: string, description: string, gate: string}  $capability
     */
    public static function permits(?User $user, array $capability): bool
    {
        return MarketingScreenAccess::refusal($user, $capability['permission']) === null;
    }

    /**
     * MAY THIS PRINCIPAL OPEN THE OVERVIEW ITSELF?
     *
     * `Manage Marketing` is the name `CompanyMenuListener` already gates the sidebar parent on, and
     * it is seeded — it appears in `Utility::addNewData()`, so a role can hold it. The project skill
     * is explicit that *"a permission that no row exists for can be held by no role, so gating on it
     * is a permanent 403"*, which is why the name is reused rather than invented.
     *
     * THE OPERATOR IS ADMITTED, through the shared predicate's own operator-first limb. An overview
     * that routes and measures nothing cannot show them anything the sidebar does not, and a
     * lockout is the error this project treats as the serious one.
     *
     * -------------------------------------------------------------------------------------------
     * `$user` IS NOT THE WHOLE ANSWER: THE STORE LIMB ASKS THE SESSION, NOT THE ARGUMENT
     * -------------------------------------------------------------------------------------------
     *
     * Raised by the independent authorization review of this slice, as hardening and **not** a live
     * defect. {@see \App\Services\MarketingScreenAccess::refusal()} answers its first two limbs
     * about the `$user` it is given, and its last limb is `getStoreById(getCurrentStore())` —
     * and `getCurrentStore()` reads `auth()->user()`, i.e. the DEFAULT `web` guard, not the
     * argument. CLAUDE.md §1 records that exact asymmetry as a defect source.
     *
     * Both callers today pass `auth('web')->user()`
     * ({@see \App\Http\Controllers\MarketingOverviewController::index()} and
     * `resources/views/marketing/_marketing_link.blade.php`), so argument and session are the same
     * principal and the answer is right. What the public static signature invites is a THIRD caller
     * asking *"what can user X see"* — an impersonation preview, an operator-facing audit screen,
     * or the rate figures clause (d) will put on this surface — which would get the SESSION
     * principal's store answer for user X's permissions. **Do not add such a caller without first
     * making the store limb take its store from the argument**; a predicate that silently mixes two
     * principals is the shape that produced `P1-SEC-71`.
     */
    public static function permitsOverview(?User $user): ?string
    {
        return MarketingScreenAccess::refusal($user, 'Manage Marketing');
    }
}
