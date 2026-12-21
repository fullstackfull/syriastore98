<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-P7-01`'s LAST RESIDUAL — DO THE BEHAVIOURAL CENSUSES' VERDICTS COVER THE POPULATION?
 * =================================================================================================
 *
 * THE REQUIREMENT ROW STATES THIS RESIDUAL IN ITS OWN WORDS, and it is the only thing it still
 * holds open:
 *
 *   > all 127 paths are **named**; the four censuses carry **three-principal verdicts** over 124
 *   > routes. *Being named is weaker than carrying a verdict*, and the gate measures the first.
 *   > **What is missing is a statement that the censuses' verdicts cover the population** — smaller
 *   > and more precise than either "unmeasured" or "13 undriven".
 *
 * THE QUOTATION ABOVE IS THE ROW AS WRITTEN ON 2026-12-01 AND IS LEFT VERBATIM; ITS 127 IS NO
 * LONGER THE POPULATION. The owner's `J270` ruling added `cod-collection-confirm` on 2026-12-03,
 * so the live figure is **128** and the 124 is unchanged -- anything added since the censuses were
 * written postdates them by definition. Rewriting a dated quotation to keep a number current would
 * falsify what the row said when it said it; the live figures are below and are DERIVED, so this
 * paragraph can go stale without the gate going quiet.
 *
 * `AdminApiRouteCoverageGateTest` answers the weaker question: *is this live `api/admin/` path
 * named by ANY file under `tests/`?* Its answer is yes for all of them, `UNDRIVEN = []`. That is
 * worth having — a route nothing mentions has no verdict of any kind — but a path can be named by
 * a fixture, a contract test or a journey and still carry no permission verdict at all. **This file
 * is the stronger statement, and it is a SEPARATE file rather than a sixth case in that one** so
 * that the two questions cannot be conflated again: the weaker gate's green must not read as an
 * answer to this one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A "VERDICT" MEANS HERE, STATED AS A BOUND RATHER THAN AS A CLAIM.
 *
 * The four `AdminApiRouteBehaviouralCensus{1,2,3,4}Test` files are the only ones on this surface
 * that drive **three principals** per route — an unpermissioned staff member of the owning store
 * (the verdict), the store's own owner (the positive control, so "nobody got in" cannot pass for a
 * gate) and a merchant of another tenant (the tenancy control). {@see
 * test_premise_each_census_really_drives_the_three_principals()} checks that premise against the
 * files rather than assuming it, because the whole measurement below rests on it.
 *
 * So what this gate measures is: **is this live path named in the CODE of a file that drives the
 * three principals over this surface?** That is strictly stronger than the weaker gate's question
 * and strictly weaker than *"this path appears in that census's own accounting table"*. The middle
 * term is the honest one to assert, and the two bounds are named here rather than left for a reader
 * to assume the strongest:
 *
 *   - STRONGER than "named by some test", because the source set is four files instead of ~700, and
 *     each of the four is independently asserted to carry the three principals.
 *   - WEAKER than "carries a row in the census's accounting table", because a census may name a
 *     path in a fixture or a premise drive without that path being one of its 31. The four censuses
 *     police their own accounting — census 1's
 *     `test_the_census_covers_exactly_the_thirty_one_assigned_routes`, census 2's
 *     `test_the_census_covers_thirty_one_routes`, census 3's
 *     `test_every_one_of_the_thirty_one_routes_has_a_case` — and
 *     {@see test_premise_each_census_still_declares_thirty_one_routes()} holds that those counts are
 *     still what this file's arithmetic assumes.
 *
 * Overclaiming the strong form is exactly the failure `P04-P7-01` records twice already: a token
 * census that measured its own list of helper names, and a path census that measured one spelling
 * of a path. **A measurement must say which question it answered.**
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, AND THE RECOGNITION AXIS IS THE ONE THAT WENT WRONG LAST TIME.
 *
 * `CLAUDE.md` §7 and the weaker gate's own withdrawal record the lesson: *a safe-set census has two
 * axes — what counts as safe, and how the thing is RECOGNISED — and inverting the first does
 * nothing if the second is a guess.* The weaker gate published a residual of thirteen routes that
 * were every one a false positive, because it keyed recognition on `/api/admin/<path>` literals
 * while one census writes its whole data table bare (`'notifications' => ['GET', 'notifications']`)
 * and another passes relative paths to a `read()` helper.
 *
 * This file therefore reuses that gate's CORRECTED recognition — a quoted-or-path-separated string
 * literal boundary — unchanged, deliberately, rather than inventing a second one. Two censuses
 * disagreeing about how a path is spelled is the defect; one shared rule is the fix. The safe set is
 * *a live admin path named in census code*, and every other live path is a residual **by default**,
 * including a route added tomorrow in a spelling nothing here anticipates.
 *
 * Comments are stripped from every census file before the match, because a docblock explaining a
 * route it does not drive would otherwise count as a verdict — the trap `CLAUDE.md` records eight
 * instances of, and the one that makes a ratchet pass forever.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES **NOT** CLAIM.
 *
 * It does not claim that a path with no census verdict is ungated. It claims only that the four
 * three-principal censuses do not reach it, which is a different and checkable fact — and the
 * distinction the row insists on, since a source reading cannot tell a gate that fires from a gate
 * that is merely present. Converting one of the residual paths into a verdict means sending it
 * three requests, which is what the censuses do and what this gate counts.
 */
class AdminApiCensusVerdictCoverageGateTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The four files that carry three-principal verdicts, by relative path.
     *
     * @var list<string>
     */
    private const CENSUS_FILES = [
        'tests/Feature/Security/AdminApiRouteBehaviouralCensus1Test.php',
        'tests/Feature/Security/AdminApiRouteBehaviouralCensus2Test.php',
        'tests/Feature/Security/AdminApiRouteBehaviouralCensus3Test.php',
        'tests/Feature/Security/AdminApiRouteBehaviouralCensus4Test.php',
    ];

    /**
     * THE MEASURED RESIDUAL: the live `api/admin/` paths no behavioural census names, and WHERE
     * each one's three-principal verdict lives instead.
     *
     * **HOW MANY THERE ARE IS NOT WRITTEN HERE, DELIBERATELY, AND IT USED TO BE.** This paragraph
     * read *"Measured 2026-12-01: three. FOUR since 2026-12-03"* and the figure went stale as doors
     * were added by lanes that never read it — the list stood at **thirteen** while the prose still
     * said four. {@see test_the_verdict_coverage_figure_is_derived()} DERIVES the count from the
     * router and the censuses and asserts the list agrees with it, so it is measured on every run;
     * restating it in prose beside the thing it counts is the duplicated-figure hazard `CLAUDE.md`
     * records, and a count is only safe when something checks it.
     *
     * **124 are named by a census — that figure IS stable and is the one to quote.** It is exactly
     * what `P04-P7-01` records, arrived at here independently, and it has not moved, because every
     * path added since postdates the censuses by definition. What moves is the DENOMINATOR, as the
     * admin API grows; the row predicted exactly this: *"The four censuses were written over the
     * population as it was; routes have been added since, and the read-only and notification
     * endpoints were never in their scope."* The row predicted them: *"The four censuses were written over the
     * population as it was; three routes have been added since, and the read-only and notification
     * endpoints were never in their scope."*
     *
     * **A DECLARATION HERE IS NOT AN EXEMPTION — IT NAMES THE THREE CASES THAT CARRY THE VERDICT**,
     * and {@see test_every_declaration_really_carries_its_three_principals()} asserts each one
     * exists on the class it names. So the statement this file makes is not "124 of 128 and four
     * unknowns"; it is **every live admin path carries a three-principal verdict, 124 of them in
     * the censuses and four in their own door tests**. A renamed or deleted case reddens this
     * file, which is what stops a declaration becoming the excuse it looks like.
     *
     * An entry leaves the list the moment a census reaches the route
     * ({@see test_nothing_declared_is_actually_covered()}) and the moment the route stops existing
     * ({@see test_nothing_declared_has_stopped_being_a_route()}).
     *
     * @var array<string,array{file:string,class:class-string,verdict:string,owner:string,tenancy:string,reason:string}>
     */
    private const VERDICT_OUTSIDE_THE_CENSUSES = [
        'orders/shipment' => [
            'file' => 'tests/Feature/Commerce/Inv008ShipmentApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv008ShipmentApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_owning_merchant_records_two_parcels_and_walks_one_to_delivered',
            'tenancy' => 'test_another_stores_merchant_is_refused_with_403_and_not_a_401',
            'reason' => '2026-12-05. `INV-008` (owner Decision 8) -- the parcel-recording write, '
                . 'added long after the four censuses were written, which is why it lands here '
                . 'rather than in one of them. The three legs are the census shape and none is an '
                . 'inspection: the verdict leg is an unpermissioned staff member OF THE OWNING '
                . 'STORE, so `Manage Order` is a question that can be asked of the principal; the '
                . 'owner leg goes all the way through, recording two parcels and walking one to '
                . '`delivered`, so it proves the door is not merely unrefused; the tenancy leg is '
                . 'a 403 AND NOT A 401, asserted as such because the shipped Flutter admin app '
                . 'force-clears its session on any 401. FOUR FURTHER PRINCIPALS ARE DRIVEN BEYOND '
                . 'THE CENSUS\'S THREE, because `custom.auth` admits them all and `shipmentGate()` '
                . 'establishes the principal BEFORE the row lookup: a shopper token and a driver '
                . 'token each pass the middleware and are still refused by name, an anonymous call '
                . 'is refused by the middleware and writes nothing, and a `store_id` in the request '
                . 'body is proved inert. The order comes from `Order::find()` with the POLICY as '
                . 'the tenancy control -- `Order` is in neither `scoped_models` nor under any '
                . 'global scope -- which is registered in `AnalyticsEloquentTenancyCensusTest`\'s '
                . 'dispositions with the reading that preceded it.',
        ],
        'orders/shipment-state' => [
            'file' => 'tests/Feature/Commerce/Inv008ShipmentApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv008ShipmentApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_owning_merchant_records_two_parcels_and_walks_one_to_delivered',
            'tenancy' => 'test_a_parcel_of_another_order_is_not_found_on_this_one',
            'reason' => '2026-12-05. The state-move half of the same `INV-008` pair, sharing '
                . '`shipmentGate()` with its sibling above. ALL THREE NAMED CASES SEND A REQUEST TO '
                . 'THIS PATH AND NOT ONLY TO ITS SIBLING, which had to be made true rather than '
                . 'argued: the verdict and shopper/driver legs originally drove the record door '
                . 'only, so declaring them here would have redirected a reader to a case that never '
                . 'reaches the door being vouched for -- and THIS GATE CANNOT DETECT THAT, because '
                . '`test_every_declaration_really_carries_its_three_principals` checks that the '
                . 'FILE names the path, not that the named METHOD drives it. Each was extended in '
                . 'the same change. The added leg passes a parcel id that does not exist ON '
                . 'PURPOSE: the policy refuses before the parcel is looked up, and the two '
                . 'refusals have DIFFERENT SIGNATURES -- 403 with `status: \'error\'` from '
                . '`orderPermissionDenied()`, against HTTP 200 with `status: 0` from the lookup -- '
                . 'so a 403 proves which check ran first, where a shared status code would have '
                . 'proved nothing. ITS TENANCY LEG IS DELIBERATELY THE NARROWER ONE and is the '
                . 'finding the lane made in its own fix: `OrderShipments::shipmentFor()` is '
                . 'store-scoped, and store-scoping is the tenancy control but not the whole '
                . 'question -- WITHIN one store, order A\'s id with order B\'s parcel id passed '
                . 'the policy on A and moved B\'s parcel. Nothing leaked (both are the same '
                . 'merchant\'s) but the audit trail would have named the wrong order, so both '
                . 'doors now check the parcel belongs to the order as well as to the store. The '
                . 'cross-STORE refusal is carried by the shared tenancy case named on the sibling '
                . 'entry, which drives this path too; this leg covers the one a store scope cannot '
                . 'see.',
        ],
        'orders/cod-collection' => [
            'file' => 'tests/Feature/Commerce/CodCollectionApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\CodCollectionApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_a_merchant_records_a_collection_over_the_api_and_can_then_settle',
            'tenancy' => 'test_a_merchant_cannot_record_against_another_stores_order',
            'reason' => '2026-12-05. The MERCHANT half of the `J270` pair, added alongside '
                . '`cod-collection-confirm` but in a later change that did not reach this list; '
                . 'both censuses went red on the integrator because `tests/Feature/Security` is in '
                . 'no lane\'s per-slice set. THIS ONE IS AN ORDINARY PERMISSION VERDICT, unlike '
                . 'its courier sibling: the principal is a `users` row, so `Manage Order` is a '
                . 'question that can be asked of it, and the verdict case is exactly the census '
                . 'shape -- an unpermissioned staff member OF THE OWNING STORE, refused. The owner '
                . 'leg is a positive control that goes all the way through: it records a '
                . 'collection and THEN settles, so it proves the door is not merely unrefused but '
                . 'actually unlocks the settlement `CodSettlementRule` otherwise withholds. The '
                . 'tenancy leg is a refusal, and the door resolves the order by id AND store from '
                . 'the SESSION rather than from the body, which is the predicate four defects in '
                . 'this codebase were missing. Three further principals are driven beyond the '
                . 'census\'s three because `custom.auth` admits them all: a shopper token, a '
                . 'driver token and a non-`User` principal on the default guard are each refused '
                . 'by name.',
        ],
        'cod-collection-confirm' => [
            'file' => 'tests/Feature/Commerce/CodCourierConfirmationTest.php',
            'class' => \Tests\Feature\Commerce\CodCourierConfirmationTest::class,
            'verdict' => 'test_a_merchants_token_cannot_confirm_a_courier_collection',
            'owner' => 'test_the_assigned_courier_confirms_their_own_collection',
            'tenancy' => 'test_a_courier_of_another_store_is_refused_even_when_assigned',
            'reason' => '2026-12-03. Added for the owner\'s `J270` ruling, long after the four '
                . 'censuses were written: it is the authorized courier confirmation surface the '
                . 'ruling asked for in terms. THE VERDICT IS NOT A PERMISSION ONE AND THAT IS THE '
                . 'DECISION, not an oversight: a `DeliveryBoy` is not a Laratrust subject, so '
                . '`MerchantPermissions` answers `[]` for one and a merchant permission on a '
                . 'driver door would refuse every driver on the platform -- a failure mode this '
                . 'project has shipped twice. The gate is the PRINCIPAL instead, which is why the '
                . 'verdict case is a MERCHANT\'s token rather than an unpermissioned staff '
                . 'member\'s: `custom.auth` logs a `User` into the `web` guard, so a merchant '
                . 'token passes the middleware while `auth(\'deliveryboy\')` stays null, and a '
                . 'handler with an input fallback would have taken the attacker-controlled branch '
                . '(CLAUDE.md records thirty-one handlers defeated by exactly that). The shopper '
                . 'half of the same trap is '
                . '`test_a_customers_token_cannot_confirm_a_courier_collection`. The tenancy leg '
                . 'is a REFUSAL rather than an equality, and it fabricates the assignment on '
                . 'purpose: `CodCollectionService::collectorDoesNotBelongToThisStore()` resolves '
                . 'the courier against `delivery_boys` for the ORDER\'s own store, so the two '
                . 'controls are independent and either alone would hold.',
        ],
        'announcements' => [
            'file' => 'tests/Feature/Support/MerchantHelpApiTest.php',
            'class' => \Tests\Feature\Support\MerchantHelpApiTest::class,
            'verdict' => 'test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_help_routes',
            'owner' => 'test_a_merchant_token_is_served_the_live_announcement',
            'tenancy' => 'test_a_platform_wide_announcement_reaches_two_merchants_of_two_stores',
            'reason' => '2026-12-01. Added for SUPPORT-002 after the four censuses were written. '
                . 'The verdict is UNGATED and that is the decision, not an oversight: the handler '
                . 'gates on `instanceof User` alone so a merchant\'s STAFF are told about an outage '
                . 'too, and `platform_maintenance_announcements` has no `store_id`, so the tenancy '
                . 'control is asserted as an EQUALITY rather than a refusal — there is no '
                . 'per-tenant channel for a refusal to protect. The staff drive did not exist until '
                . 'this change and is what made these two measurable at all. RE-POINTED '
                . '2026-12-02: the tenancy case was `test_two_merchants_of_two_stores_'
                . 'receive_identical_payloads` until owner ruling J45 made a DIFFERENCE '
                . 'between two principals the feature, so its name and its message now say '
                . 'what it actually measures -- a PLATFORM-WIDE notice reaching both -- and '
                . 'it asserts that premise itself instead of inheriting it from setUp(). '
                . 'The targeted half lives in '
                . 'TargetedAnnouncementReachesOneReaderPerClientTest, across all three '
                . 'doors.',
        ],
        'help-topics' => [
            'file' => 'tests/Feature/Support/MerchantHelpApiTest.php',
            'class' => \Tests\Feature\Support\MerchantHelpApiTest::class,
            'verdict' => 'test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_help_routes',
            'owner' => 'test_the_whole_help_map_comes_back_in_one_call',
            'tenancy' => 'test_staff_of_two_different_stores_receive_identical_help_payloads',
            'reason' => '2026-12-01. Same handler, same door, same SUPPORT-002 slice as '
                . '`announcements`. The articles are FILES under `resources/docs/` with no tenant '
                . 'dimension at all, so the second-tenant leg is again an equality; its non-empty '
                . 'premise is load-bearing, because two refusals are identical too and a mutation '
                . 'survived without it.',
        ],
        'notification/mark-as-read' => [
            'file' => 'tests/Feature/Security/NotificationReadStateApiDoorTest.php',
            'class' => \Tests\Feature\Security\NotificationReadStateApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_notifications_permission_is_refused',
            'owner' => 'test_the_owning_merchant_marks_one_notification_read_and_the_count_falls',
            'tenancy' => 'test_another_stores_merchant_is_refused_and_the_row_is_untouched',
            'reason' => '2026-12-06. `P02-K12` -- the merchant notification read-state write, added '
                . 'long after the four censuses were written, which is why it lands here rather '
                . 'than in one of them. THE VERDICT IS AN ORDINARY PERMISSION ONE and is exactly '
                . 'the census shape: an unpermissioned staff member OF THE OWNING STORE, so '
                . '`Manage Order` is a question that can be asked of the principal, and the '
                . 'refusal is asserted against the STORED `is_read` column rather than the status '
                . '-- `ApiResponser::error()` answers HTTP 200, so a status code cannot tell '
                . 'admission from refusal on this surface. The owner leg is a positive control '
                . 'that goes all the way through and asserts the FIGURE (two unread, one marked, '
                . 'count 1), so a handler answering a constant would not pass it. The tenancy leg '
                . 'is a refusal whose premise asserts that merchant B HOLDS the permission, so it '
                . 'can only be about the store. FOUR FURTHER PRINCIPALS ARE DRIVEN BEYOND THE '
                . 'CENSUS\'S THREE, because `custom.auth` admits them all: a shopper token and a '
                . 'driver token each pass the middleware and are refused 403 and never 401 (the '
                . 'shipped app force-clears its session on any 401), an anonymous call is refused '
                . 'by the middleware and writes nothing, and the platform operator is driven on '
                . 'the sibling path below. The handler is an ADAPTER over '
                . '`MerchantNotificationController::markRead`, and the store is resolved from the '
                . 'authenticated principal: a `store_id` in the request body is proved inert in '
                . 'BOTH directions, which is the predicate four defects in this codebase were '
                . 'missing.',
        ],
        'notification/mark-all-as-read' => [
            'file' => 'tests/Feature/Security/NotificationReadStateApiDoorTest.php',
            'class' => \Tests\Feature\Security\NotificationReadStateApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_notifications_permission_is_refused',
            'owner' => 'test_the_owning_merchant_marks_every_notification_read_in_one_call',
            'tenancy' => 'test_the_operators_mark_all_does_not_reach_another_tenants_rows',
            'reason' => '2026-12-06. The mass-write half of the same `P02-K12` pair, sharing the '
                . 'file and the adapter with its sibling above. ALL THREE NAMED CASES SEND A '
                . 'REQUEST TO THIS PATH and not only to the sibling -- the Inv008 entries record '
                . 'why that had to be made true rather than argued, since '
                . '`test_every_declaration_really_carries_its_three_principals` checks that the '
                . 'FILE names the path, not that the named METHOD drives it. ITS TENANCY LEG IS '
                . 'THE PLATFORM OPERATOR, DELIBERATELY, because that is the principal this door '
                . 'can actually leak through: `scope()` omits the store predicate for the '
                . 'operator -- reading across stores is their contract -- so without '
                . '`markAllRead()`\'s own store limb one POST by a `super admin` flipped '
                . '`is_read` on EVERY tenant\'s rows, with no mark-unread anywhere to undo it. '
                . 'The case asserts both halves: the operator\'s own store WAS marked (so the '
                . 'untouched row is the predicate and not a write that failed) and the other '
                . 'tenant\'s was not. A second operator case covers the empty `current_store`, '
                . 'where `getCurrentStore()` answers the literal 1 and would mass-mark whichever '
                . 'tenant happens to be store 1. The ordinary cross-tenant refusal is carried by '
                . 'the sibling entry\'s tenancy case, which drives the single-row path.',
        ],
        'orders/fulfilment-stage' => [
            'file' => 'tests/Feature/Commerce/Ord008FulfilmentStageApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Ord008FulfilmentStageApiDoorTest::class,
            'verdict' => 'test_a_staff_member_holding_no_permission_is_refused',
            'owner' => 'test_the_owning_merchant_walks_an_order_forward_and_back',
            'tenancy' => 'test_another_stores_merchant_is_refused_and_the_stage_is_untouched',
            'reason' => '2026-12-01. ORD-008\'s own door test carries a STRONGER set than the '
                . 'censuses do — the three principals plus the platform operator, a shopper token '
                . 'and a driver token, each asserted against the stored stage rather than the '
                . 'status. Driving it again inside a census would be a second definition of one '
                . 'rule, which is the duplication this project records as a defect source; the '
                . 'honest fix is to name where the verdict is, not to copy it.',
        ],
        'productbrandlist' => [
            'file' => 'tests/Feature/Security/ProductTaxonomyApiDoorTest.php',
            'class' => \Tests\Feature\Security\ProductTaxonomyApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_management_permission_is_refused_both_lists',
            'owner' => 'test_the_owning_merchant_reads_their_own_brands_and_not_another_tenants',
            'tenancy' => 'test_another_tenants_merchant_is_refused_and_reads_nothing',
            'reason' => '2026-12-06. LANE N ITEM 3 -- the brand list, a route that did not exist '
                . 'when any of the four censuses was written, which is why it lands here. THE '
                . 'VERDICT IS AN ORDINARY PERMISSION ONE and is exactly the census shape: an '
                . 'unpermissioned staff member OF THE OWNING STORE, so `Manage Product Brand` is a '
                . 'question that can be asked of the principal, and the refusal is asserted '
                . 'against the BODY as well as the 403 -- a refusal that still carried the rows '
                . 'would be a disclosure with a status code painted on it. The owner leg is a '
                . 'positive control that asserts the SET (exactly this tenant\'s one brand, and '
                . 'not the other tenant\'s), so a handler answering every row or no rows fails '
                . 'it. The tenancy leg\'s premise asserts that merchant B HOLDS the permission, so '
                . 'it can only be about the store, and it keys on `storeAccessDenied()`\'s own '
                . 'words rather than on 403, which both refusals answer. FOUR FURTHER PRINCIPALS '
                . 'ARE DRIVEN BEYOND THE CENSUS\'S THREE: a shopper token and a driver token each '
                . 'pass `custom.auth` and are refused 403 and never 401 (the shipped app '
                . 'force-clears its session on any 401), an anonymous call is refused by the '
                . 'middleware and discloses nothing, and the PLATFORM OPERATOR is admitted and '
                . 'then asserted to receive the named store\'s tenant only -- `ownedStoreIds()` '
                . 'answers every store on the platform for a `super admin`, so that case is what '
                . 'pins the predicate. A fifth case proves a merchant\'s SECOND store is not a '
                . 'boundary, which is the lockout direction.',
        ],
        'productlabellist' => [
            'file' => 'tests/Feature/Security/ProductTaxonomyApiDoorTest.php',
            'class' => \Tests\Feature\Security\ProductTaxonomyApiDoorTest::class,
            'verdict' => 'test_the_brand_permission_does_not_open_the_label_list',
            'owner' => 'test_the_owning_merchant_reads_their_own_labels_and_not_another_tenants',
            'tenancy' => 'test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused',
            'reason' => '2026-12-06. The label half of the pair above, sharing the file and every '
                . 'decision in the two handlers. ALL THREE NAMED CASES SEND A REQUEST TO THIS '
                . 'PATH and not only to the brand sibling. ITS VERDICT LEG IS THE STRONGER OF THE '
                . 'TWO AVAILABLE and is the one that could not be written as a merchant: '
                . '`callerMayActInStore()`\'s FIRST limb is `callerIsStoreOwner()`, so the '
                . 'store\'s own owner is admitted whatever they hold and a merchant granted only '
                . '`Manage Product Brand` reads BOTH lists -- the first draft of that case '
                . 'measured nothing for exactly that reason and was rewritten to drive a STAFF '
                . 'member holding the brand name and not the label name, with the brand list as '
                . 'the control. Without it one grant would satisfy both doors and a gate naming '
                . 'one name for both would pass. The unpermissioned-staff case named on the brand '
                . 'entry drives this path too. The tenancy leg named here is the driver token, '
                . 'whose refusal is the no-`User`-on-the-web-guard limb a customer-token probe '
                . 'cannot reach; the cross-STORE refusal for this family is asserted on the brand '
                . 'entry\'s tenancy case, and `test_the_platform_operator_reads_the_named_stores_'
                . 'tenant_and_not_the_platform` covers the operator for both handlers, which '
                . 'share one `tenantStoreIdsOf()` predicate.',
        ],
        'stock-holds' => [
            'file' => 'tests/Feature/Commerce/Inv002StockHoldPlaceDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv002StockHoldPlaceDoorTest::class,
            'verdict' => 'test_a_merchant_without_the_permission_is_refused_without_a_401',
            'owner' => 'test_a_permitted_merchant_places_a_hold',
            'tenancy' => 'test_naming_another_tenants_store_resolves_nothing',
            'reason' => '2026-12-07. `INV-002` -- the stock-hold admin API, added long after the '
                . 'four censuses were written, which is why it lands here rather than in one of them. '
                . 'This URI carries BOTH a GET (index, the read twin) and a POST (place, the write '
                . 'door) and does not collide; the three named cases drive the PLACE door, which is '
                . 'the census shape over `api/admin/stock-holds` and the consequential half. The '
                . 'verdict leg is an unpermissioned principal OF THE OWNING STORE refused without a '
                . '401 (the shipped Flutter admin app force-clears its session on any 401); the owner '
                . 'leg goes all the way through and actually places a hold, so the door is not merely '
                . 'unrefused; the tenancy leg names ANOTHER tenant\'s store in the body and resolves '
                . 'nothing, the store coming from the authenticated principal and never the body. '
                . 'Beyond the three, a customer token and a driver token each pass `custom.auth` and '
                . 'are still refused, and a `store_id` in the body is proved inert -- the predicate '
                . 'four defects in this codebase were missing.',
        ],
        'stock-holds/{hold}/release' => [
            'file' => 'tests/Feature/Commerce/Inv002StockHoldReleaseDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv002StockHoldReleaseDoorTest::class,
            'verdict' => 'test_a_merchant_without_the_permission_is_refused_without_a_401',
            'owner' => 'test_a_permitted_merchant_ends_the_hold',
            'tenancy' => 'test_another_stores_hold_and_a_missing_hold_are_different_sentences',
            'reason' => '2026-12-07. The RELEASE half of the `INV-002` pair, sharing '
                . '`StockHoldApiController`\'s tenancy resolution with the place door above. The '
                . 'verdict leg is an unpermissioned principal of the owning store refused without a '
                . '401; the owner leg ends a real hold, a positive control that goes all the way '
                . 'through rather than merely being unrefused; the tenancy leg asks for ANOTHER '
                . 'store\'s hold and gets a "not found" DISTINCT from the missing-hold sentence, so '
                . 'the refusal is about the store and not a generic absence. The hold is resolved by '
                . 'id AND store from the SESSION, never the body, and a posted hold key cannot '
                . 'redirect the release (`test_a_posted_hold_key_cannot_redirect_the_release`); a '
                . 'customer token and a driver token each pass `custom.auth` and are still refused.',
        ],
        'customer-segments' => [
            'file' => 'tests/Feature/Marketing/Mkt005SegmentTierApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\Mkt005SegmentTierApiDoorTest::class,
            'verdict' => 'test_the_list_refuses_the_same_three_principals_as_the_detail_door',
            'owner' => 'test_the_list_admits_each_principal_by_the_limb_that_alone_admits_them',
            'tenancy' => 'test_the_list_is_this_stores_segments_and_carries_each_tier_summary',
            'reason' => '2026-12-13. `MKT-005`\'s segment LIST, one of three `api/admin` doors added '
                . 'after the four censuses were written. The verdict leg refuses the same three '
                . 'principals the detail door refuses, asserted against that door so the two cannot '
                . 'come to disagree about who may look; the owner leg is the stronger of the two '
                . 'admission proofs, driving each principal through THE LIMB THAT ALONE ADMITS THEM '
                . '-- its own docblock records that a naive `super admin` fixture leaves the operator '
                . 'limb green, because `creatorId()`\'s case-sensitive comparison makes the '
                . 'tenant-owner limb admit that spelling, which is why the `Super Admin` spelling is '
                . 'the one driven; the tenancy leg seeds a SECOND tenant holding a segment named '
                . '"Their whales" and asserts both its id and its name absent from the list, so the '
                . 'proof is of absence from a real population rather than of an empty one. Isolation '
                . 'is `CustomerSegment::forStore()` in SQL and not a global scope -- the model is in '
                . 'neither `scoped_models` nor under any scope, which an independent authorization '
                . 'review re-measured against `config/tenancy.php` rather than quoting.',
        ],
        'customer-segments/{id}/tier' => [
            'file' => 'tests/Feature/Marketing/Mkt005SegmentTierApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\Mkt005SegmentTierApiDoorTest::class,
            'verdict' => 'test_a_merchant_without_the_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_is_served_the_tier_the_web_screen_shows',
            'tenancy' => 'test_another_tenants_segment_is_not_found_rather_than_served',
            'reason' => '2026-12-13. `MKT-005`\'s tier DETAIL door, sharing one handler class with '
                . 'the list above. The verdict leg is keyed on the REFUSAL SENTENCE and not the '
                . 'status, because every refusal here is HTTP 200 with `status: 0` -- '
                . '`ApiResponser::error()` defaults to 200 and no call site passes a code, which is '
                . 'deliberate: the shipped Flutter admin app force-clears its session on any 401. The '
                . 'owner leg is served the same tier the web screen shows, a positive control rather '
                . 'than mere non-refusal. The tenancy leg asks for ANOTHER tenant\'s segment by id '
                . 'and is NOT FOUND rather than served, reached through `forStore(...)->where(id)` '
                . 'and never `find()`, with no route-model binding. Beyond the three: a customer '
                . 'token and a driver token each pass `custom.auth` and are still refused, a '
                . '`Customer` row typed `super admin` is refused AT THE HANDLER by `instanceof User` '
                . '(the GAP-307 shape, driven in BOTH guards because the `customers`-guard half alone '
                . 'proves nothing about the type), and a `store_id` naming another tenant resolves '
                . 'nothing.',
        ],
        /*
         * `MKT-004` / `MKT-005` / `MKT-camp` -- FIVE marketing doors that merged to the integration
         * branch in an earlier session and never reached this gate, because `tests/Feature/Security`
         * is in no lane's per-slice set (the blind spot CLAUDE.md §3 records). They were declared
         * here on 2026-12-19 when a sibling ANA door turned the gate red on them; extending the
         * declared set is the fix, never relaxing it. Each path's three legs live in its own door
         * test under `tests/Feature/Marketing/`, which drives the three principals.
         */
        'customer-segments/{id}' => [
            'file' => 'tests/Feature/Marketing/Mkt005SegmentTierApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\Mkt005SegmentTierApiDoorTest::class,
            'verdict' => 'test_staff_without_the_permission_cannot_create_or_delete_and_is_refused_by_reason',
            'owner' => 'test_the_owner_deletes_their_segment_and_its_memberships',
            'tenancy' => 'test_another_tenants_segment_cannot_be_deleted_and_is_not_found',
            'reason' => '2026-12-19. `MKT-004`\'s segment DELETE (`destroy`) door, `DELETE '
                . 'customer-segments/{id}` (the POST `store` upsert shares the `customer-segments` '
                . 'path already declared above, and the gate is method-agnostic). The verdict leg is '
                . 'an unpermissioned staff member of the owning store refused BY REASON on both the '
                . 'create and delete handlers, so `Manage Customer` is a question that can be asked of '
                . 'them; the owner leg deletes their own segment AND its memberships, a positive '
                . 'control that goes all the way through; the tenancy leg asks to delete ANOTHER '
                . 'tenant\'s segment by id and is `not_found` rather than served, the segment resolved '
                . 'through `CustomerSegment::forStore()` and never `find()` (the model is in neither '
                . '`scoped_models` nor under any global scope). Beyond the three, a customer token and '
                . 'a driver token each pass `custom.auth` and cannot create or delete, and the handler '
                . 'never answers 401 (the shipped app force-clears its session on one).',
        ],
        'customer-segments/{id}/members' => [
            'file' => 'tests/Feature/Marketing/Mkt005SegmentTierApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\Mkt005SegmentTierApiDoorTest::class,
            'verdict' => 'test_a_customer_token_and_a_driver_token_cannot_manage_members',
            'owner' => 'test_the_owner_adds_lists_and_removes_a_member',
            'tenancy' => 'test_another_tenants_segment_members_are_not_found_for_list_add_or_remove',
            'reason' => '2026-12-19. `MKT-004`\'s static-segment MEMBER management, `GET` (list) and '
                . '`POST` (add) on `customer-segments/{id}/members`. THE VERDICT LEG IS A '
                . 'TOKEN-BOUNDARY REFUSAL rather than a permission one, deliberately and like '
                . '`cod-collection-confirm` above: the member doors share one gate with the '
                . 'create/delete handlers (whose staff-permission verdict is named on the '
                . '`customer-segments/{id}` entry), and the leg that drives the MEMBER path is the '
                . 'customer/driver refusal -- each passes `custom.auth` while `auth(\'web\')` stays '
                . 'null and is still refused. The owner leg adds, lists and removes a member, a '
                . 'positive control across all three member verbs; the tenancy leg asks for ANOTHER '
                . 'tenant\'s segment\'s members for list, add AND remove and is `not_found` for each. '
                . 'A dynamic segment refuses hand-added members, and a customer of another store '
                . 'cannot be added -- the cross-store control on the member rows themselves.',
        ],
        'customer-segments/{id}/members/{customer}' => [
            'file' => 'tests/Feature/Marketing/Mkt005SegmentTierApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\Mkt005SegmentTierApiDoorTest::class,
            'verdict' => 'test_a_customer_token_and_a_driver_token_cannot_manage_members',
            'owner' => 'test_the_owner_adds_lists_and_removes_a_member',
            'tenancy' => 'test_another_tenants_segment_members_are_not_found_for_list_add_or_remove',
            'reason' => '2026-12-19. `MKT-004`\'s member REMOVE, `DELETE '
                . 'customer-segments/{id}/members/{customer}`, sharing the file and the gate with the '
                . 'list/add door above. All three named legs drive THIS path and not only the sibling: '
                . 'the owner leg removes a member (so it hits `/members/{customer}`), the tenancy leg '
                . 'asserts another tenant\'s segment is `not_found` for remove as well as list and add, '
                . 'and the customer/driver verdict leg exercises the whole member surface. The '
                . 'customer id travels in the PATH here because it is a numeric key, not merchant-typed '
                . 'text; resolution is through the store\'s own segment, so another tenant\'s id '
                . 'removes nothing.',
        ],
        'marketing-campaigns' => [
            'file' => 'tests/Feature/Marketing/MarketingCampaignApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\MarketingCampaignApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_campaigns_is_refused',
            'owner' => 'test_the_entitled_merchant_reads_their_campaigns_without_the_body',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_campaigns',
            'reason' => '2026-12-19. `MKT-camp`\'s campaigns LIST read door, `GET marketing-campaigns`, '
                . 'reusing `Campaigns::page()` and `CampaignStatus` so the phone and the web campaign '
                . 'list cannot disagree. READ ONLY, no body, no money -- status travels as a machine '
                . 'key plus a label. The verdict leg is an unpermissioned staff member of the owning '
                . 'store refused, so `Manage Marketing` is a question that can be asked of them; the '
                . 'owner leg reads the campaigns and finds no money/body key; the tenancy leg is a '
                . 'foreign merchant who reads only their own campaigns, the store resolved from the '
                . 'PRINCIPAL. Beyond the three: a staff member WITH the permission is admitted, a '
                . 'foreign `store_id` in the query resolves nothing, an operator who selected no store '
                . 'is refused `no_store`, a shopper\'s and a driver\'s token are refused, and the read '
                . 'writes nothing.',
        ],
        'referral-programme' => [
            'file' => 'tests/Feature/Marketing/ReferralProgrammeApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\ReferralProgrammeApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_referrals_is_refused',
            'owner' => 'test_the_entitled_merchant_reads_the_programme',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_programme',
            'reason' => '2026-12-19. `MKT-005`\'s referral-programme summary read door, `GET '
                . 'referral-programme`, summary-only with money as server-composed strings. The '
                . 'verdict leg is an unpermissioned staff member of the owning store refused, so '
                . '`Manage Marketing` is a question that can be asked of them; the owner leg reads the '
                . 'programme; the tenancy leg is a foreign merchant who reads only their own programme, '
                . 'the store resolved from the PRINCIPAL. Beyond the three: a staff member WITH the '
                . 'permission is admitted, a foreign `store_id` in the query resolves nothing, an '
                . 'operator who selected no store is refused `no_store`, a shopper\'s and a driver\'s '
                . 'token are refused, and the read writes nothing and carries no ledger row.',
        ],
        /*
         * `INV-001` / `INV-002` -- the two warehouse READ doors. ONE door test carries both, because
         * both evaluate ONE resolver (`WarehouseApiController::resolve()`) and every authorization
         * case below drives BOTH paths in a loop -- so splitting the verdict across two files would
         * be two records of one measurement.
         */
        'warehouses' => [
            'file' => 'tests/Feature/Commerce/WarehouseApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\WarehouseApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_is_served_their_warehouses_and_the_breakdown',
            'tenancy' => 'test_another_tenants_warehouse_and_product_are_absent_from_both_doors',
            'reason' => '2026-12-15. `INV-001`/`INV-002`\'s warehouse READ doors, the fourth and fifth added after the'
                . 'censuses. The web panel has shipped the whole warehouse surface since `INV-001` and this API'
                . 'declared NONE of it, so a merchant standing in their own warehouse holding a phone could see'
                . 'what was RESERVED and what was being PICKED and not where anything IS. The gate is the web'
                . 'twin\'s OWN method -- `WarehouseController::permits()`, made public static for this door rather'
                . 'than copied -- so the three limbs and their ORDER cannot drift between the browser and the'
                . 'phone: operator first (`isAbleTo()` alone refuses the platform operator), then the tenant root,'
                . 'then `Manage Products` EVALUATED IN THIS STORE through `MerchantPermissions::allows()`, because'
                . '`allPermissions()` unions every role with no store predicate anywhere in it. THAT is why this'
                . 'door resolves the store BEFORE the permission, the opposite of `orders/pick-list` above, which'
                . 'asks a question with no store in it. The verdict leg is an unpermissioned member of the owning'
                . 'store refused BY REASON on both doors; the owner leg is served the list in the service\'s own'
                . 'automatic-selection order and the breakdown with the authoritative total beside it; the tenancy'
                . 'leg is the one worth reading -- `Product` carries a `StoreScope` and is NOT in `scoped_models`,'
                . 'so the scope adds no predicate for ANY principal and the handler\'s own store_id predicate is the'
                . 'whole control, with a `product_id` filter naming another tenant\'s product yielding an EMPTY page'
                . 'rather than that product. Beyond the three: a shopper\'s and a driver\'s token each pass'
                . '`custom.auth` and are refused by the `instanceof User` guard before any permission is asked, an'
                . 'operator naming no merchant is refused rather than served store 1 with a decoy burning id 1, a'
                . 'merchant naming another tenant\'s `store_id` is refused for want of a STORE rather than for want'
                . 'of a permission, and the dimension\'s absence is a REFUSAL carrying `installed: false` rather'
                . 'than an empty list. SUPERSEDED THE SAME DAY, AND THE SUPERSEDED TEXT IS KEPT BECAUSE IT IS THE'
                . 'FOURTH PLACE THIS ARGUMENT WAS WRITTEN AND THE ONLY ONE NOT IN THE DIFF THAT RETRACTED IT --'
                . 'it read: "READ ONLY by decision: the allocation SET and `INV-003`\'s MOVE carry their own'
                . 'refusal set and two MySQL concurrency harnesses whose guarantees are about a REAL engine, and'
                . '`lockForUpdate()` compiles to nothing on SQLite, so no Feature test here could fail for a'
                . 'concurrency defect in a new write door. A read door cannot oversell." BOTH HALVES FAILED. A'
                . 'write door implements no concurrency -- it calls the same `WarehouseInventory` mutators the web'
                . 'panel has called since `INV-001`, so what a door adds is a gate, a store resolution, four'
                . 'coercions and nine sentences, every one of which this suite measures exactly as it measures the'
                . 'web twin\'s; and the harnesses the sentence called a reason to withhold the doors ALREADY'
                . 'EXISTED in this repository and were re-run before the doors were declared (18 checks / 0'
                . 'failures and 16 / 0 on MariaDB 10.11.14). The two STOCK write doors are declared below. AND ON'
                . ' 2026-12-18 A THIRD VERB LANDED ON THIS PATH: `POST warehouses` CREATES a warehouse-PLACE, the'
                . ' phone\'s twin of the web `warehouses` resource, driven with three principals by'
                . ' `WarehousePlaceWriteDoorTest` (`test_the_first_warehouse_is_created_as_the_default...`, the'
                . ' staff-refusal verdict, and the foreign-store tenancy case). The gate is keyed on the PATH and'
                . ' is method-agnostic, so the read door\'s verdict named here still covers it; the create\'s own'
                . ' three-principal coverage, and the RENAME/REMOVE on `warehouses/{warehouse}`, are recorded in'
                . ' that file and in the `warehouses/{warehouse}` entry below (the `stock-holds` GET+POST pair is'
                . ' the precedent for one path, one entry).',
        ],
        'warehouses/stock' => [
            'file' => 'tests/Feature/Commerce/WarehouseApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\WarehouseApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_is_served_their_warehouses_and_the_breakdown',
            'tenancy' => 'test_another_tenants_warehouse_and_product_are_absent_from_both_doors',
            'reason' => '2026-12-15. `INV-001`/`INV-002`\'s warehouse READ doors, the fourth and fifth added after the'
                . 'censuses. The web panel has shipped the whole warehouse surface since `INV-001` and this API'
                . 'declared NONE of it, so a merchant standing in their own warehouse holding a phone could see'
                . 'what was RESERVED and what was being PICKED and not where anything IS. The gate is the web'
                . 'twin\'s OWN method -- `WarehouseController::permits()`, made public static for this door rather'
                . 'than copied -- so the three limbs and their ORDER cannot drift between the browser and the'
                . 'phone: operator first (`isAbleTo()` alone refuses the platform operator), then the tenant root,'
                . 'then `Manage Products` EVALUATED IN THIS STORE through `MerchantPermissions::allows()`, because'
                . '`allPermissions()` unions every role with no store predicate anywhere in it. THAT is why this'
                . 'door resolves the store BEFORE the permission, the opposite of `orders/pick-list` above, which'
                . 'asks a question with no store in it. The verdict leg is an unpermissioned member of the owning'
                . 'store refused BY REASON on both doors; the owner leg is served the list in the service\'s own'
                . 'automatic-selection order and the breakdown with the authoritative total beside it; the tenancy'
                . 'leg is the one worth reading -- `Product` carries a `StoreScope` and is NOT in `scoped_models`,'
                . 'so the scope adds no predicate for ANY principal and the handler\'s own store_id predicate is the'
                . 'whole control, with a `product_id` filter naming another tenant\'s product yielding an EMPTY page'
                . 'rather than that product. Beyond the three: a shopper\'s and a driver\'s token each pass'
                . '`custom.auth` and are refused by the `instanceof User` guard before any permission is asked, an'
                . 'operator naming no merchant is refused rather than served store 1 with a decoy burning id 1, a'
                . 'merchant naming another tenant\'s `store_id` is refused for want of a STORE rather than for want'
                . 'of a permission, and the dimension\'s absence is a REFUSAL carrying `installed: false` rather'
                . 'than an empty list. THE READ half of the breakdown pair -- its WRITE sibling is'
                . '`warehouses/stock/{product}` below, declared the same day, and this entry no longer says the'
                . 'writes are withheld. Sharing the'
                . 'resolver and therefore the three cases. Its own additions are the per-variant breakdown -- a'
                . 'variant sells from `product_variants.stock` and not from the product\'s row, which is the defect'
                . '`P04-P4-02` gap (c) fixed on the web -- and the `product_id` filter, which is caller input'
                . 'narrowing a set the store predicate has already bounded.',
        ],
        /*
         * `INV-001` / `INV-003` -- the two warehouse WRITE doors, declared 2026-12-15, the day after
         * the READ pair above. ONE door test carries both for the same reason the READ pair shares
         * one: both evaluate the SAME resolver, and every authorization case drives both URIs in a
         * loop, so splitting the verdict would be two records of one measurement.
         */
        'warehouses/stock/{product}' => [
            'file' => 'tests/Feature/Commerce/WarehouseApiWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\WarehouseApiWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_allocates_and_is_told_the_new_state',
            'tenancy' => 'test_another_tenants_warehouse_and_product_are_refused',
            'reason' => '2026-12-15. `INV-001`\'s allocation SET -- the WRITE half of `warehouses/stock` above, and'
                . 'the entry that retracts what the `warehouses` entry used to say about withholding it. The gate'
                . 'is the READ pair\'s own resolver, unchanged: `Api\WarehouseApiController::resolve()` asks the'
                . 'named guard, then `instanceof User`, then `AdminApiStore::forPrincipal()`, then the web twin\'s'
                . 'own `WarehouseController::permits()`, then `WarehouseInventory::available()` -- so a write door'
                . 'cannot drift from the read door beside it or from the browser. STORE BEFORE PERMISSION is'
                . 'required and not tidy, because `MerchantPermissions::allows()` filters roles ON `store_id`: a'
                . 'null-store role counts in every store of that tenant and a store-scoped role only in its own,'
                . 'so the permission question is unanswerable without a store. THE PARSE COMES AFTER THE GATE, so'
                . 'an unauthorised caller is told the gate\'s sentence and never a coercion\'s. What a WRITE adds'
                . 'over the read: `strictInt()` rather than `AdminApiStore::integer()`, deliberately, because that'
                . 'helper refuses `<= 0` and a `quantity` of 0 CLEARS an allocation while -1 must earn its own'
                . 'refusal -- both measured by mutation, each caught by one case; and `postedVariant()`, which'
                . 'refuses a NEGATIVE variant because the service does `max(0, $variantId)` and would otherwise'
                . 'silently write the product\'s own dimension -- also caught by mutation. The verdict leg is an'
                . 'unpermissioned member of the owning store refused BY REASON on both write URIs; the owner leg'
                . 'allocates and reads the new state back from `warehouse_inventory` itself rather than from the'
                . 'envelope; the tenancy leg names another tenant\'s warehouse AND product and proves the refusal'
                . 'against the allocations table, which matters because `Product` carries a `StoreScope` and is'
                . 'NOT in `scoped_models`, so the service\'s own `store_id` predicates are the whole control.'
                . 'Beyond the three: a shopper\'s and a driver\'s token each pass `custom.auth` and are refused by'
                . '`instanceof User`, no token at all is 401 `Unauthenticated.` from the middleware, an operator'
                . 'naming no merchant resolves no store, and the default warehouse is refused as a target because'
                . 'its figure is DERIVED (the authoritative total minus what the real warehouses hold).',
        ],
        'warehouses/transfer/{product}' => [
            'file' => 'tests/Feature/Commerce/WarehouseApiWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\WarehouseApiWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_a_transfer_moves_the_units_and_preserves_the_total',
            'tenancy' => 'test_a_move_onto_another_tenants_warehouse_is_refused',
            'reason' => '2026-12-15. `INV-003`\'s MOVE, the second write door, sharing the resolver and therefore the'
                . 'three legs with the SET above. Its own additions are what a move has and an allocation does'
                . 'not: TWO warehouse ids, both checked for ownership BEFORE the transaction opens, so a move'
                . 'onto another tenant\'s depot is refused rather than half-applied; a same-warehouse move refused'
                . 'before any query; a move OUT of the derived default allowed, because the default holds the'
                . 'remainder and moving out of it is how stock first enters a real warehouse; and the invariant'
                . 'the owner leg actually asserts -- the sum over the breakdown and `products.product_stock` are'
                . 'both UNCHANGED, a move being the one write that must not alter how many units exist. The'
                . 'concurrency those two orderings rest on is NOT measurable here (`lockForUpdate()` compiles to'
                . 'nothing on SQLite, which is single-writer), which is why the row lock is measured instead by'
                . '`tests/Support/Security/bin/verify-warehouse-transfer-on-mysql.php` -- 16 checks, 0 failed on'
                . 'MariaDB 10.11.14, with B observed BLOCKING on A\'s row lock and the conditional decrement'
                . 'affecting zero rows behind a committed writer. That harness existed BEFORE this door and an'
                . 'earlier register entry said it had to be built: an entry naming an artefact as missing must'
                . 'name the path it looked at.',
        ],
        'warehouses/{warehouse}' => [
            'file' => 'tests/Feature/Commerce/WarehousePlaceWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\WarehousePlaceWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_renames_a_warehouse',
            'tenancy' => 'test_update_of_a_foreign_or_missing_warehouse_is_not_found',
            'reason' => '2026-12-18. `INV-001` PLACE CRUD -- the RENAME (`POST warehouses/{warehouse}`) and REMOVE'
                . ' (`DELETE warehouses/{warehouse}`) doors, which share this one path and this one entry because'
                . ' the gate is keyed on the path and both verbs run the same resolver. (The CREATE, `POST'
                . ' warehouses`, shares the `warehouses` path above, whose entry already carries a verdict; the'
                . ' three place writes are the phone\'s twin of the web `warehouses` resource.) These manage the'
                . ' PLACES, not the stock: nothing here touches `products.product_stock`, which is why they are a'
                . ' scope decision the owner did not need to re-approve, unlike the stocktake/adjustment pair. The'
                . ' gate is the READ door\'s own resolver, unchanged: `Api\WarehouseApiController::resolve()` asks'
                . ' the named `web` guard, then `instanceof User` (so a shopper\'s or driver\'s token that passed'
                . ' `custom.auth` is refused), then `AdminApiStore::forPrincipal()` (which INTERSECTS the asked'
                . ' store with the principal\'s own, so an outsider naming a foreign store is refused for want of'
                . ' one of theirs, not served the foreign store), then the web twin\'s own'
                . ' `WarehouseController::permits()`, then `WarehouseInventory::available()`. STORE BEFORE'
                . ' PERMISSION is required and not tidy, because `MerchantPermissions::allows()` filters roles ON'
                . ' `store_id`. The verdict leg is an unpermissioned member of the owning store refused BY REASON'
                . ' on all three doors; the owner leg renames a warehouse and reads the new name back from the'
                . ' `warehouses` table rather than the envelope; the tenancy leg names another tenant\'s warehouse'
                . ' id and is answered "not found" (the same sentence as a missing id, so the door is not an'
                . ' existence oracle), proving the row survived -- which matters because `Warehouse` is in no'
                . ' `scoped_models` list, so the service\'s explicit `store_id` predicate plus `ownsWarehouse()`'
                . ' is the whole tenancy control. Beyond the three: the field rules each earn their own sentence'
                . ' (blank name, over-long field, bad priority), the default warehouse cannot be removed while'
                . ' another exists (named before the service call, because `deleteWarehouse()` answers false for'
                . ' both "not yours" and "the locked default" -- opposite facts), the sole remaining default CAN'
                . ' be removed, and an unchecked active flag on update takes the warehouse out of service.',
        ],
        'stocktake' => [
            'file' => 'tests/Feature/Commerce/Inv003StocktakeApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv003StocktakeApiDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_on_all_three_doors',
            'owner' => 'test_the_read_door_lists_only_this_stores_products',
            'tenancy' => 'test_another_tenants_merchant_naming_this_store_is_refused',
            'reason' => '2026-12-15. `INV-003`\'s READ: the catalogue with what each line holds, is promised and has'
                . 'free, which is the figure the two write doors below reconcile. The gate is the WEB TWIN\'S OWN'
                . 'METHOD -- `StocktakeController::permits()`, made `public static` in the same change -- so the'
                . 'three limbs and their ORDER cannot drift between the browser and the phone, and the door is'
                . 'asserted on CALLING it rather than on behaving like it, because a copy would pass every'
                . 'behavioural case. STORE BEFORE PERMISSION is required and not tidy:'
                . '`MerchantPermissions::allows()` filters roles ON `store_id`, so a null-store role counts in'
                . 'every store of that tenant and a store-scoped role only in its own, and the permission'
                . 'question is unanswerable without a store. THIS DOOR ASKS THE READ NAME (`Manage Products`)'
                . 'AND THE TWO WRITES ASK `Edit Products`, which no route can express: an employee who may look'
                . 'at the figures may not move them, and the read publishes `may_write` -- answered by the same'
                . 'three limbs -- so the app hides a form rather than offering one that fails on submit. The'
                . 'verdict leg is a shopper\'s token, which passes `custom.auth` because the middleware matches'
                . 'the TOKENABLE CLASS and is refused by `instanceof User`, with a driver\'s token beside it'
                . 'because a `Customer` takes the SAFE branch of that shape; the owner leg proves the list holds'
                . 'this store\'s catalogue and no other, which is the whole tenancy control since `Product`'
                . 'carries a `StoreScope` and is NOT in `scoped_models`; the tenancy leg is another tenant\'s'
                . 'merchant, holding a valid `web` token and both permission names, naming THIS store in'
                . '`?store_id=` -- refused by `AdminApiStore::forPrincipal()`\'s intersection, which is an empty'
                . 'SET and not a comparison between the caller\'s own two values. Beyond the three: an operator'
                . 'who has named no merchant is refused where the browser would serve them store 1, and an'
                . 'operator who HAS named one is served, which keeps that case honest.',
        ],
        'stocktake/count' => [
            'file' => 'tests/Feature/Commerce/Inv003StocktakeApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv003StocktakeApiDoorTest::class,
            'verdict' => 'test_the_read_permission_alone_does_not_open_a_write_door',
            'owner' => 'test_the_write_permission_opens_both_write_doors_for_an_employee',
            'tenancy' => 'test_a_product_of_another_store_is_refused_and_nothing_is_written',
            'reason' => '2026-12-15. THE COUNT: *"I counted the shelf and there are seven"*, and the first door on'
                . 'this API whose PURPOSE is to change `products.product_stock`. Authorised by the owner on'
                . '2026-12-15 -- the sibling `WarehouseApiController` docblock says the opposite and is'
                . 'superseded, not refuted. NOT ONE STOCK WRITE IS IN THE CONTROLLER: it calls'
                . '`ProductStockService::applyCountedStock()`, the method the stock-writer census already'
                . 'declares, so no second engine exists to disagree with the first and the model cache is'
                . 'flushed by the Eloquent write the way `DB::table()` would not. THE OPTIMISTIC PREDICATE IS THE'
                . 'POINT: the read door publishes `recorded`, the client posts it back as `shown`, and the write'
                . 'lands only while the column still holds it -- a count against a figure a sale has moved is'
                . 'refused with `FIGURE_MOVED` and handed the NEW figure, so the merchant counts again instead'
                . 'of overwriting the sale. The verdict leg is an employee holding the READ name alone, refused'
                . 'by reason with the column asserted afterwards; the owner leg is the same employee once'
                . 'granted `Edit Products`, which is the other half and keeps the first honest; the tenancy leg'
                . 'names another store\'s product and proves the refusal on THAT store\'s column. Beyond the'
                . 'three, each with the column asserted after it: `counted = 0` is accepted because an empty'
                . 'shelf is the likeliest count after a write-off and the shared `AdminApiStore::integer()`'
                . 'coercion would have refused it; a negative count is refused; `7.5`, `7abc`, `[7]` and `true`'
                . 'are each refused by `filter_var` rather than `is_numeric`, which accepts `5.9`; and'
                . '`variant_id = -1` is refused rather than silently retargeted at the parent product, which the'
                . 'service\'s own `max(0, $variantId)` would otherwise do and report as a success.',
        ],
        'stocktake/adjust' => [
            'file' => 'tests/Feature/Commerce/Inv003StocktakeApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Inv003StocktakeApiDoorTest::class,
            'verdict' => 'test_an_event_outside_the_adjustment_set_is_refused',
            'owner' => 'test_both_writes_are_recorded_in_the_history_under_the_web_twins_own_source',
            'tenancy' => 'test_a_product_of_another_store_is_refused_and_nothing_is_written',
            'reason' => '2026-12-15. THE WRITE-OFF: units were damaged, lost, found or put back, and the merchant'
                . 'says which. Shares the resolver and therefore the gate with the two doors above; what it adds'
                . 'is the REASON, narrowed to `StockCorrections::ADJUSTMENT_EVENTS` at the door and NOT in the'
                . 'service, because the service\'s vocabulary serves every writer of the stock columns and a'
                . 'merchant must not be able to file their own write-off as `product_update` and have the'
                . 'history read it as a catalogue edit. That is the verdict leg, driven on four values including'
                . 'the product form\'s own event and the count\'s own event. The owner leg is the AUDIT HISTORY,'
                . 'which is why it is this door\'s: both writes land in `stock_corrections` under'
                . '`SOURCE_STOCKTAKE` -- the browser\'s own source and deliberately not a fifth `admin_api` one,'
                . 'since a history filtered to the stocktake source would otherwise omit every count filed from'
                . 'a phone and *"when did I last count this?"* would answer with half the truth. The tenancy leg'
                . 'is shared with the count and drives BOTH URIs against another store\'s product. Beyond the'
                . 'three: a removal larger than the figure earns `NOT_ENOUGH_TO_REMOVE` and writes NO history'
                . 'row, which is the distinction `FIGURE_MOVED` must not collapse into -- one means count again,'
                . 'the other means you are wrong about what you have; a `delta` of 0 is refused; and a count'
                . 'that AGREED still writes a row, stating one position twice, because the table has no'
                . 'direction and no quantity column (`D-15`) and the row answers *"when was this last counted"*.',
        ],
        'backorder-policy/default' => [
            'file' => 'tests/Feature/Commerce/BackorderPolicyApiWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\BackorderPolicyApiWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_edit_products_is_refused_and_writes_nothing',
            'owner' => 'test_the_owning_merchant_sets_the_store_default',
            'tenancy' => 'test_a_body_store_id_cannot_redirect_the_write',
            'reason' => '2026-12-18. `INV-006`\'s WRITE half -- the store default door, the phone\'s twin of the'
                . ' web `BackorderPolicyController::storeDefault`, gated by `Edit Products` where the READ beside'
                . ' it (`backorder-policy`, in a census) asks only `Manage Products`: an employee who may LOOK at'
                . ' the policy may not RAISE the store\'s floor, which no single route can express. The gate is'
                . ' the shared `BackorderPolicyApiController::resolve()`, limb-for-limb the read door\'s own:'
                . ' `instanceof User` first (so a shopper\'s or driver\'s token that passed `custom.auth` is'
                . ' refused), then operator-first `isAbleTo($permission)` (because `permissions_as_gates => false`'
                . ' makes `isAbleTo()` ALONE refuse the operator), then `AdminApiStore::forPrincipal()`, which'
                . ' INTERSECTS the asked store with the principal\'s own -- so the store is from the PRINCIPAL and'
                . ' never the request. It reuses `BackorderPromises::rememberDefault()` and invents no rule: the'
                . ' default applies to products CREATED FROM HERE ON and touches no existing'
                . ' `products.stock_order_status`, so it is not the live stock-rule change CLAUDE.md s2 reserves'
                . ' to the owner. The verdict leg is an employee of the owning store holding no role, refused by'
                . ' reason with BOTH the settings-row count and `defaultChoiceFor()` asserted afterwards so a'
                . ' refusal that still wrote would be caught; the owner leg sets the default and reads it back'
                . ' through the one authority; the tenancy leg names a FOREIGN `store_id` in the BODY and proves'
                . ' the merchant\'s own store took the default while the named store stayed on its strict floor,'
                . ' which is the whole control since `Setting` is in no `scoped_models` list. Beyond the three: an'
                . ' invalid or absent choice is refused as `invalid_choice` and writes nothing, an operator naming'
                . ' no store is `no_store`, an operator naming one is served, and a missing bearer token is the'
                . ' one 401 `custom.auth` answers before the handler runs.',
        ],
        'backorder-policy/products/{product}/promise' => [
            'file' => 'tests/Feature/Commerce/BackorderPolicyApiWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\BackorderPolicyApiWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_edit_products_is_refused_and_writes_nothing',
            'owner' => 'test_a_date_is_promised_on_an_owned_product',
            'tenancy' => 'test_a_foreign_product_is_refused_as_foreign',
            'reason' => '2026-12-18. `INV-006`\'s second WRITE door -- the per-product promised-date, twin of the'
                . ' web `BackorderPolicyController::promise`, sharing the `resolve()` gate and therefore the three'
                . ' limbs with the default door above, and gated by the same `Edit Products`. THE PRODUCT ID IS'
                . ' THE ROUTE PARAMETER, NEVER A BODY KEY: `Request::__get` reads `all()` ahead of route'
                . ' parameters, so a posted `product` would authorise one row while the handler mutated another --'
                . ' `promise()` takes it as a method argument and `BackorderPromises::rememberPromise()` re-checks'
                . ' the product\'s own store (a foreign id refused AS foreign, an unknown one AS unknown) BEFORE'
                . ' storing, which is possible only because `Product` is outside `scoped_models` so the lookup'
                . ' reaches every tenant by design. A promised date is INFORMATION about an already-permitted'
                . ' sale, never a permission: the two readers that decide whether a sale happens'
                . ' (`ProductStockService::mustNotOversell()` and `PaymentController::assertStockAvailable()`) read'
                . ' neither the list nor this document. The verdict leg is the owning store\'s unpermissioned'
                . ' employee refused by reason; the owner leg promises a future date on an owned permissive'
                . ' product and reads it back off `promisedDateFor()` AND the refreshed envelope; the tenancy leg'
                . ' promises a date on ANOTHER store\'s product and proves the writer refused it `product_not_in'
                . '_store` while that store\'s promise stayed null. Beyond the three: an empty date CLEARS a'
                . ' promise (the screen\'s one control is a date input), an unknown id is `unknown_product`, a'
                . ' past date `date_in_past`, one past the `HORIZON_DAYS` ceiling `date_too_far`, a malformed'
                . ' calendar day `invalid_date`, and a body `product` key cannot redirect the route\'s own target.',
        ],
        'orders/pick-list' => [
            'file' => 'tests/Feature/Commerce/Ord008PickListApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\Ord008PickListApiDoorTest::class,
            'verdict' => 'test_a_merchant_without_the_read_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_is_served_the_wave_the_web_document_renders',
            'tenancy' => 'test_a_foreign_order_is_absent_from_the_wave_and_only_counted',
            'reason' => '2026-12-13. `ORD-008`\'s warehouse pick-list wave, the third door added '
                . 'after the censuses. The ORDER IDS are caller input and the store they are '
                . 'filtered against is not, which is the whole of the tenancy design. The verdict leg '
                . 'is an unpermissioned principal of the owning store refused by reason; the owner '
                . 'leg is served the same wave the web document renders, in the STORE\'s language and '
                . 'direction rather than the reader\'s. The tenancy leg is the one worth reading: a '
                . 'FOREIGN order in the `orders[]` wave is ABSENT from the result and only COUNTED '
                . '-- `PickList::forOrders()` filters `store_id` in SQL, the count is never the ids, '
                . 'and it is not an existence oracle, since a non-existent id and another tenant\'s '
                . 'id each contribute exactly 1. An all-foreign wave is a refusal with its own '
                . 'sentence rather than an empty success. Beyond the three: a body `orders` key '
                . 'cannot name the wave (`query()`, not `input()`), an operator naming no store is '
                . 'refused rather than served store 1 with a decoy tenant burning id 1, and no money '
                . 'travels on the wave -- pinned as an ABSENCE by the contract suite.',
        ],
        'merchant-release-notes' => [
            'file' => 'tests/Feature/Support/Gap1045MerchantSurfaceApiTest.php',
            'class' => \Tests\Feature\Support\Gap1045MerchantSurfaceApiTest::class,
            'verdict' => 'test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_new_doors',
            'owner' => 'test_the_owning_merchant_is_served_the_published_release_note',
            'tenancy' => 'test_two_merchants_of_two_stores_receive_identical_release_notes',
            'reason' => '2026-12-16. `GAP-1045` / `J46` -- the merchant-readable release notes, which '
                . 'shipped on the web and had no `api/admin` door, so an operator could publish what '
                . 'the product now does and every app-only merchant would read nothing. Added long '
                . 'after the four censuses were written, which is why it lands here. THE VERDICT IS '
                . 'UNGATED AND THAT IS THE DECISION, not an oversight: the handler gates on '
                . '`instanceof User` alone because `MerchantReleaseNotesController` does, so a '
                . 'merchant\'s STAFF read what changed in the product too -- a Laratrust permission '
                . 'would be a DIFFERENT gate rather than a safer one, since a merchant mints their '
                . 'own roles through the product and `isAbleTo()` alone refuses the platform '
                . 'operator. The tenancy leg is an EQUALITY rather than a refusal: '
                . '`platform_release_notes` has no `store_id` and no audience at all (that is '
                . '`ReleaseNotes`\' reading of `J47`, and `J345` is the owner question about '
                . 'changing it), so there is no per-tenant channel for a refusal to protect and a '
                . 'DIFFERENCE between two principals would be the finding. Its non-empty premise is '
                . 'load-bearing for the reason `help-topics` records: two refusals are identical '
                . 'too. Beyond the three: a draft and a withdrawn note never travel (asserted '
                . 'against a published control, so an empty answer cannot satisfy it), a shopper\'s '
                . 'and a driver\'s token are both refused -- both pass `custom.auth` while '
                . '`auth(\'web\')` stays null -- and every refusal is a 200 with `status: 0`, '
                . 'pinned by the contract suite because the shipped app force-logs-out on any 401.',
        ],
        'my-features' => [
            'file' => 'tests/Feature/Support/Gap1045MerchantSurfaceApiTest.php',
            'class' => \Tests\Feature\Support\Gap1045MerchantSurfaceApiTest::class,
            'verdict' => 'test_an_unpermissioned_staff_member_of_the_store_is_admitted_to_both_new_doors',
            'owner' => 'test_the_owning_merchant_is_served_their_own_availability',
            'tenancy' => 'test_each_tenant_reads_its_own_availability_and_cannot_ask_for_anothers',
            'reason' => '2026-12-16. `GAP-1045` / `J47` -- the merchant\'s accurate feature '
                . 'explanation, the second surface of the same gap and the same slice as '
                . '`merchant-release-notes` above. THE VERDICT IS UNGATED for the identical reason '
                . 'and is shared with that entry: one case drives both doors with one unpermissioned '
                . 'staff principal, because they have one gate. **THE TENANCY LEG IS THE OPPOSITE '
                . 'SHAPE TO ITS SIBLING\'S AND THAT IS THE WHOLE DIFFERENCE BETWEEN THE TWO DOORS**: '
                . 'availability IS per store, so what honesty demands here is a DIFFERENCE -- the '
                . 'targeted store is told it has the feature and an untargeted one is told it does '
                . 'not, with the feature DISCLOSED to both so the two answers are comparable -- and '
                . 'then that the difference is driven by the PRINCIPAL. The same request carrying '
                . 'the other tenant\'s id in `?store_id=` and in `?store=` answers identically; the '
                . 'store comes from `MerchantFeatureAvailabilityController::availabilityStoreIdFor()'
                . '`, the web twin\'s own predicate promoted to `public static` in this change so '
                . 'its three limbs are not restated beside it. Beyond the three: an operator with no '
                . '`current_store` reads the EMPTY list rather than store 1\'s (`getCurrentStore()` '
                . 'answers the literal 1 for such a principal, and the case asserts a store 1 exists '
                . 'so it cannot pass for the wrong reason), an undisclosed flag is invisible, and '
                . 'the payload carries no `key`, `label`, bucket or percentage -- asserted over the '
                . 'ENCODED body by the contract suite, because a nested key hides from '
                . '`array_keys()`.',
        ],
        'order-exchanges' => [
            'file' => 'tests/Feature/Commerce/OrderExchangeApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderExchangeApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_read_door_lists_this_orders_exchanges',
            'tenancy' => 'test_another_stores_merchant_cannot_read_this_orders_exchanges',
            'reason' => '2026-12-17. `RET-003`/`RET-004`\'s READ -- the exchanges recorded against one '
                . 'delivered order, added long after the four censuses were written, which is why it '
                . 'lands here. The ORDER is the anchor and the POLICY is the gate: `Order` is in '
                . 'neither `scoped_models` nor under any global scope, so `Order::find()` reaches '
                . 'every tenant and the scope is not the control -- `OrderPolicy::updateStatus` is, '
                . 'operator-first, the same ability the web handler and `OrderExchange::record()` '
                . 'use, re-checked here because `OrderExchange::forOrder()` is a raw read with no gate '
                . 'of its own. The verdict leg is an unpermissioned staff member OF THE OWNING STORE, '
                . 'so `Manage Order` is a question that can be asked of them and the answer is no; the '
                . 'owner leg records one exchange and then lists it, so the read is proved to return '
                . 'this order\'s own rows (`forOrder()` keys on `store_id` AND `original_order_id`, '
                . 'the store taken from the authorised order and never the request); the tenancy leg '
                . 'is another tenant\'s merchant holding a valid `web` token and `Manage Order`, '
                . 'refused by the OWNERSHIP limb and not the permission one. Every refusal is '
                . '`status: 0` at HTTP 200 and asserted to be anything but 401, because the shipped '
                . 'app force-clears its session on one; a shopper\'s and a driver\'s token each pass '
                . '`custom.auth` and are refused by `instanceof User` on the named `web` guard.',
        ],
        'order-exchange' => [
            'file' => 'tests/Feature/Commerce/OrderExchangeApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderExchangeApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_owning_merchant_records_an_exchange_and_is_told_the_figures',
            'tenancy' => 'test_another_stores_merchant_is_refused_and_not_a_401',
            'reason' => '2026-12-17. `RET-003`/`RET-004`\'s WRITE -- record one exchange against a '
                . 'delivered order, the admin-API mirror of the web `order.exchange` handler. It is a '
                . 'faithful TRANSPORT mirror and invents nothing: it forwards the merchant\'s values '
                . 'to `OrderExchange::record()`, which gates FIRST (so a non-owner learns nothing '
                . 'about the order), then validates every identifier against the order and its own '
                . 'store. O3\'s reserved variant-picker LIMB is parked -- the Flutter journey adds no '
                . 'replacement-variant picker, exactly as the web panel surfaces none -- so no '
                . 'money-path behaviour choice is made here. The verdict leg is the shared '
                . 'unpermissioned staff member; the owner leg records an exchange and is handed the '
                . 'figures (`difference` is SIGNED, money two-place on both engines), proving the '
                . 'door is not merely unrefused; the tenancy leg is another store\'s merchant refused '
                . 'by ownership with nothing written. Beyond the three, each with the '
                . '`order_exchanges` count asserted after it: a shopper\'s token and a driver\'s '
                . 'token each pass `custom.auth` and record nothing, a missing order is '
                . '`order_not_found` where a foreign one is `not_authorised` (web parity, 404 vs '
                . '403), and a line that is on the order but not returned earns the engine\'s own '
                . '`line_not_returned` rather than a generic error, proving the state travels '
                . 'through. Never a 401 on any path.',
        ],
        'order-returns' => [
            'file' => 'tests/Feature/Commerce/OrderReturnQueueApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderReturnQueueApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_return_worklist',
            'tenancy' => 'test_another_stores_merchant_sees_only_their_own_worklist',
            'reason' => '2026-12-17. `RET-002`\'s READ -- the return-inspection worklist for one '
                . 'store, the admin-API door onto `ReturnInspectionQueue::forStore()`, the builder '
                . 'the web return queue has rendered since `RET-002`. Added long after the four '
                . 'censuses were written, which is why it lands here. Unlike the exchange doors it is '
                . 'STORE-anchored, not order-anchored: the store is resolved from the PRINCIPAL by '
                . '`AdminApiStore::forPrincipal()` and never from request input, and the builder '
                . 'store-scopes its own Eloquent read -- the whole tenancy control, because `Order` '
                . 'is in no `scoped_models` list. The gate is operator-first then `Manage Order`, the '
                . 'same permission the web twin\'s worklist requires. The verdict leg is an '
                . 'unpermissioned staff member of the owning store, so `Manage Order` is a question '
                . 'that can be asked of them and the answer is no; the owner leg reads the worklist '
                . 'and finds the store\'s own returned order with its lines, so the read is proved to '
                . 'return rows and not merely to be unrefused; the tenancy leg is another tenant\'s '
                . 'merchant holding a valid `web` token and `Manage Order`, who reads THEIR OWN empty '
                . 'worklist and never this store\'s returns, because the store comes from the '
                . 'principal. Beyond the three: an operator who has selected no store is refused '
                . '`no_store` (a different fact from `not_authorised`, and never store 1 by a '
                . 'literal), a shopper\'s and a driver\'s token each pass `custom.auth` and are '
                . 'refused by `instanceof User` on the named `web` guard, the state filter narrows to '
                . 'one `return_status`, pagination bounds the page, and NO per-line money key travels '
                . '-- asserted both at the door and over the encoded body by the contract suite, '
                . 'because `RefundIntegrityService` owns money and a second answer is `ARCH-002`. '
                . 'READ ONLY; every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'order-return-inspection' => [
            'file' => 'tests/Feature/Commerce/OrderReturnQueueApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderReturnQueueApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_cannot_record_a_verdict',
            'owner' => 'test_the_owning_merchant_records_a_verdict',
            'tenancy' => 'test_a_foreign_merchant_cannot_record_a_verdict',
            'reason' => '2026-12-17. `RET-002`\'s WRITE -- recording one returned line\'s inspection '
                . 'verdict from the phone, the admin-API twin of '
                . '`OrderController::order_return_inspection()`. Order-anchored, not store-anchored: '
                . 'the order is resolved by `Order::whereKey()` (in no `scoped_models` list, so it '
                . 'reaches every tenant) and `OrderPolicy::updateStatus` is the control, checked with '
                . '`Gate::allows()` rather than `authorize()` so a non-owner gets the refusal envelope '
                . 'and not a thrown 403. The verdict leg is an unpermissioned staff member of the '
                . 'owning store, refused by the permission limb with nothing written; the owner leg '
                . 'records `resellable` and the inspection row is counted present; the tenancy leg is '
                . 'another tenant\'s merchant holding `Manage Order`, refused by the OWNERSHIP limb of '
                . '`updateStatus` (not the permission one) with nothing written -- the row count '
                . 'stays zero. Beyond the three: a shopper\'s and a driver\'s token each pass '
                . '`custom.auth` and are refused by `instanceof User` with nothing written, an invalid '
                . 'verdict earns `invalid_verdict` and records nothing, a product not in the order\'s '
                . '`product_json` earns `line_not_on_order` (distinct from the invalid-verdict '
                . 'refusal, proving the state travels through), and a missing order is '
                . '`order_not_found` where a foreign one is `not_authorised` -- web parity, 404 vs '
                . '403. The only write is `ReturnInspection::record()`; it invents no stock or refund '
                . 'semantics. Never a 401 on any path.',
        ],
        /*
         * TAX-RATES(b) -- the three tax-METHOD (rate) WRITE doors, declared 2026-12-18, the WRITE
         * twin of the web `TaxMethodController` and the write half of the TAX-RATES(a) read door.
         * One door test carries all three; the three entries differ only in the positive-control
         * method each names, because the gate, the tenancy control and the refusal shape are one.
         */
        'addtaxmethod' => [
            'file' => 'tests/Feature/Security/AdminApiTaxMethodWritePermissionTest.php',
            'class' => \Tests\Feature\Security\AdminApiTaxMethodWritePermissionTest::class,
            'verdict' => 'test_a_staff_member_without_a_tax_method_permission_cannot_mint_a_rate',
            'owner' => 'test_the_store_owner_mints_a_rate',
            'tenancy' => 'test_a_foreign_tax_id_cannot_be_targeted_on_create',
            'reason' => '2026-12-18. `TAX-RATES(b)` CREATE -- mint a tax rate from the phone, the WRITE '
                . 'twin of `TaxMethodController::store()` on the admin-API write convention '
                . '(`resolveOwnedStore` then `callerMayActInStore`, never a 401). A TAX RATE IS A '
                . 'MONEY INPUT -- `TaxMethod::tax_rate` feeds `Cart::getProductTaxAmount()` -- so this '
                . 'reproduces the web writer\'s F263 controls: the store is resolved through the '
                . 'CALLER and the `tax_id` is resolved THROUGH that store before assignment, so a '
                . 'foreign class cannot be targeted (the verdict\'s own tenancy leg mints nothing '
                . 'against another tenant\'s class), and AUD-4 jurisdiction (a city needs a state) is '
                . 'refused before the write. The verdict leg is an unpermissioned staff member of the '
                . 'owning store refused 403 with no row minted; the owner leg mints a rate and the '
                . 'row is counted present, so the gate is not short-circuiting the handler. '
                . '`TaxMethod` is `Cachable` and in no `scoped_models` list, so every read here is '
                . 'the query builder, not Eloquent. Never a 401.',
        ],
        'updatetaxmethod' => [
            'file' => 'tests/Feature/Security/AdminApiTaxMethodWritePermissionTest.php',
            'class' => \Tests\Feature\Security\AdminApiTaxMethodWritePermissionTest::class,
            'verdict' => 'test_a_staff_member_without_a_tax_method_permission_cannot_change_a_rate',
            'owner' => 'test_the_store_owner_changes_a_rate',
            'tenancy' => 'test_another_tenants_member_is_refused_and_changes_no_rate',
            'reason' => '2026-12-18. `TAX-RATES(b)` UPDATE -- change a tax rate, the WRITE twin of '
                . '`TaxMethodController::update()`. The row is found BY this store\'s id '
                . '(`where(store_id)`), so `store_id` and `tax_id` are never reassigned -- the line '
                . 'that was the F258/F263 row theft is simply absent. The verdict leg is an '
                . 'unpermissioned staff member refused 403 with the rate AND the name unchanged (a '
                . 'status-only assertion could not tell admitted from refused, since '
                . '`ApiResponser::error()` is HTTP 200 `{status:0}`); the owner leg changes the rate '
                . 'and reads the new value from `tax_methods` itself; the tenancy leg is another '
                . 'tenant\'s member holding `Edit Tax Method` in their OWN store, answered a success '
                . 'envelope (`status:0`) for THIS store\'s rate and changing none of it. The operator '
                . 'is admitted here as on the tax-class sibling -- a recorded pending-owner divergence '
                . 'from the web, not a side effect. Never a 401.',
        ],
        'deletetaxmethod' => [
            'file' => 'tests/Feature/Security/AdminApiTaxMethodWritePermissionTest.php',
            'class' => \Tests\Feature\Security\AdminApiTaxMethodWritePermissionTest::class,
            'verdict' => 'test_a_staff_member_without_a_tax_method_permission_cannot_delete_a_rate',
            'owner' => 'test_the_store_owner_deletes_a_rate',
            'tenancy' => 'test_another_tenants_member_is_refused_and_changes_no_rate',
            'reason' => '2026-12-18. `TAX-RATES(b)` DELETE -- remove a tax rate, the WRITE twin of '
                . '`TaxMethodController::destroy()`. Store-scoped lookup first, so a foreign or absent '
                . 'id resolves to null and refuses with the same message (not an existence oracle). '
                . 'The verdict leg is an unpermissioned staff member refused 403 with the row still '
                . 'present; the owner leg deletes the rate and the row is gone from `tax_methods`; the '
                . 'tenancy leg (shared with UPDATE, because one cross-tenant member drives both write '
                . 'URIs) is another tenant\'s member holding `Delete Tax Method` in their OWN store, '
                . 'answered a `status:0` envelope for THIS store\'s rate and deleting none of it. '
                . 'Unlike the tax CLASS delete there is no cascade below this row -- a `tax_method` is '
                . 'a leaf -- so the money at stake is the single rate, not a class\'s worth. Never a '
                . '401.',
        ],
        'order-status-report' => [
            'file' => 'tests/Feature/Commerce/OrderStatusAnalyticsApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderStatusAnalyticsApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_permission_is_refused',
            'owner' => 'test_the_owning_merchant_reads_status_counts',
            'tenancy' => 'test_a_foreign_merchant_sees_only_their_own_counts',
            'reason' => '2026-12-17. `ANA-002`\'s READ -- the order count by `delivered_status` for '
                . 'one store, the admin-API door onto `OrderStatusAnalytics::countsFor()`, the SAME '
                . 'aggregation reader the web order-status report '
                . '(`ReportController::showOrderStatusReport`) now delegates to, so the panel and the '
                . 'phone cannot disagree about the count. Added long after the four censuses were '
                . 'written, which is why it lands here. STORE-anchored: the store is resolved from the '
                . 'PRINCIPAL by `AdminApiStore::forPrincipal()` and never from request input, and the '
                . 'reader\'s `store_id` predicate is the whole tenancy control because `Order` is in no '
                . '`scoped_models` list. The gate is operator-first then `Manage Order Reports`, the '
                . 'SAME permission the web twin requires (`ReportPermission`\'s `ORDERS` action, not '
                . 'the general `Manage Reports`). The verdict leg is an unpermissioned staff member of '
                . 'the owning store, so the report permission is a question that can be asked of them '
                . 'and the answer is no; the owner leg reads the counts and finds the store\'s own '
                . 'orders bucketed by status, so the read is proved to return figures and not merely '
                . 'to be unrefused; the tenancy leg is another tenant\'s merchant holding a valid '
                . '`web` token and the permission, who reads THEIR OWN zero total and never this '
                . 'store\'s orders, because the store comes from the principal. Beyond the three: an '
                . 'operator who has selected no store is refused `no_store` (a different fact from '
                . '`not_authorised`, and never store 1 by a literal), a shopper\'s and a driver\'s '
                . 'token each pass `custom.auth` and are refused by `instanceof User` on the named '
                . '`web` guard, the period is OPT-IN (absent means all time, not a 30-day default) and '
                . 'narrows the count when a key is given, an out-of-range status lands in the `-1` '
                . '"other" bucket and never silently drops, and NO money key travels -- a status is an '
                . 'operational fact, not a figure, asserted both at the door and over the encoded body '
                . 'by the contract suite. READ ONLY; every refusal is `status: 0` at HTTP 200 and '
                . 'anything but 401.',
        ],
        'merchant-analytics' => [
            'file' => 'tests/Feature/Commerce/MerchantAnalyticsSummaryApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\MerchantAnalyticsSummaryApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_permission_is_refused',
            'owner' => 'test_the_owning_merchant_reads_its_kpis',
            'tenancy' => 'test_a_foreign_merchant_resolves_only_their_own_store',
            'reason' => '2026-12-18. `ANA-SUMMARY`\'s READ -- the merchant analytics headline for one '
                . 'store, the admin-API door onto `MerchantAnalyticsFigures::forStore()`, the SAME '
                . 'aggregator the web `/analytics` screen (`MerchantAnalyticsController::index`) renders, '
                . 'so the panel and the phone cannot disagree about a figure. Added long after the four '
                . 'censuses were written, which is why it lands here. It surfaces ONLY the five '
                . 'operational KPIs -- orders, visits, conversion, customers, retention -- each as a '
                . '`{value, caveats, authoritative}` triple with the caveat MACHINE KEYS (the app '
                . 'translates, because the admin API does not run `SetLocate`); the money tiles '
                . '(`payments`, `profit`) and currency stay on the web dashboard pending the owner\'s '
                . 'deferred financial review, so NO money travels -- asserted recursively over `data` at '
                . 'the door and over the raw body (`max_price` pinned to 0) by the contract suite. '
                . 'STORE-anchored: the store is resolved from the PRINCIPAL by '
                . '`AdminApiStore::forPrincipal()` and never from request input. The gate is '
                . '`ReportAccess::permits()`, the web `index` action\'s own predicate -- operator-first, '
                . 'then the tenant owner (`creatorId() === id`), then `Manage Reports` -- STORE-UNAWARE '
                . 'in faithful parity with the `ReportPermission` middleware. The verdict leg is an '
                . 'unpermissioned staff member of the owning store, so the report permission is a '
                . 'question that can be asked of them and the answer is no; the owner leg reads the KPIs '
                . 'and finds the triple-shaped tiles with a non-null orders value, so the read is proved '
                . 'to return figures and not merely to be unrefused; the tenancy leg is another tenant\'s '
                . 'merchant holding a valid `web` token who resolves THEIR OWN store, never this one. '
                . 'Beyond the three: a tenant owner with no report role still reads (the owner limb), an '
                . 'operator who has selected no store is refused `no_store` (a different fact from '
                . '`not_authorised`, never store 1 by a literal), a shopper\'s and a driver\'s token each '
                . 'pass `custom.auth` and are refused by `instanceof User` on the named `web` guard, the '
                . 'period is OPT-IN (absent means the screen\'s default window) and is echoed when a key '
                . 'is given, and the door writes nothing. READ ONLY; every refusal is `status: 0` at '
                . 'HTTP 200 and anything but 401.',
        ],
        'analytics-custom-reports' => [
            'file' => 'tests/Feature/Analytics/CustomReportDefinitionApiDoorTest.php',
            'class' => \Tests\Feature\Analytics\CustomReportDefinitionApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_permission_is_refused',
            'owner' => 'test_the_owning_merchant_lists_builds_and_deletes',
            'tenancy' => 'test_a_foreign_merchant_cannot_delete_this_stores_report',
            'reason' => '2026-12-19. `ANA-003` -- custom report DEFINITIONS, the admin-API twin of the '
                . 'web `analytics/reports` journey (`MerchantAnalyticsController::customReports`, '
                . '`storeCustomReport`, `destroyCustomReport`), reusing the screen\'s own '
                . '`CustomReportDefinition` value object and `CustomReportDefinitions` per-store '
                . 'document, so the panel and the phone cannot disagree about what a definition is or '
                . 'where it lives. Added long after the four censuses were written, which is why it '
                . 'lands here. ONE PATH, THREE VERBS: GET lists this store\'s definitions plus the '
                . 'closed vocabulary, POST saves or replaces one, DELETE removes one by name in the '
                . 'BODY (merchant-typed text stays out of the URL, the web twin\'s own decision); the '
                . 'gate is keyed on the path and is method-agnostic, and all three named legs drive the '
                . 'path -- the verdict leg GET, the owner leg GET+POST+DELETE in one journey, the '
                . 'tenancy leg DELETE. A definition is METADATA (one grouping, one-to-five measures, an '
                . 'optional order-state filter, a name): no figure is computed here, so NO money and NO '
                . 'PII travels -- asserted recursively over `data` for both money and customer keys. '
                . 'STORE-anchored: the store is resolved from the PRINCIPAL by '
                . '`AdminApiStore::forPrincipal()` and never from request input, and '
                . '`CustomReportDefinitions` reads no request input and writes onto `Setting` through '
                . 'its tenant-safe `booted()` hook. The gate is `ReportAccess::permits(.., '
                . '\'Manage Reports\')`, the web routes\' own predicate -- operator-first, then the '
                . 'tenant owner (`creatorId() === id`), then the named permission -- STORE-UNAWARE in '
                . 'faithful parity. The verdict leg is an unpermissioned staff member of the owning '
                . 'store, so the report permission is a question that can be asked of them and the '
                . 'answer is no; the owner leg goes all the way through -- empty list with vocabulary '
                . 'present, build one, list it back, delete it -- so the doors are proved to act and '
                . 'not merely to be unrefused; the tenancy leg drives DELETE with THIS store\'s report '
                . 'name as ANOTHER tenant\'s merchant, resolves their own store, is `not_found` there, '
                . 'and store A keeps its report. Beyond the three: a tenant owner with no report role '
                . 'still builds (the owner limb), an operator who has selected no store is refused '
                . '`no_store` (a different fact from `not_authorised`, never store 1 by a literal), a '
                . 'shopper\'s and a driver\'s token each pass `custom.auth` and are refused by '
                . '`instanceof User` on the named `web` guard, a foreign merchant LISTS only their own '
                . 'store, the three input refusals are named apart on `data.field` (name, dimension, '
                . 'measures), a measure outside the closed set is DROPPED rather than accepted as text '
                . '(the injection direction), the per-store cap holds while re-saving an existing name '
                . 'at the cap updates, and the read door writes no setting row. Every refusal is '
                . '`status: 0` at HTTP 200 and anything but 401.',
        ],
        'analytics-custom-report-run' => [
            'file' => 'tests/Feature/Analytics/CustomReportDefinitionApiDoorTest.php',
            'class' => \Tests\Feature\Analytics\CustomReportDefinitionApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_permission_cannot_run',
            'owner' => 'test_the_owner_runs_a_saved_report_and_money_travels_as_a_string',
            'tenancy' => 'test_a_foreign_merchant_cannot_run_this_stores_report',
            'reason' => '2026-12-19. `ANA-003` (run) — the door that RUNS a saved definition and '
                . 'returns its result, `GET analytics-custom-report-run`, the completion of the '
                . 'custom-report journey whose list/save/delete sibling is the `analytics-custom-reports` '
                . 'entry above. THE ONE DOOR OF THIS FAMILY THAT CARRIES MONEY, by the '
                . '`product-price-explanation` argument — a report result with its figures removed '
                . 'explains nothing — and it carries it as a SERVER-COMPOSED STRING '
                . '(`MoneyText::amount`), never a float, with counts as integers, which the owner leg '
                . 'asserts by type (orders an int, order_value a string containing the summed amount). '
                . 'It reuses `CustomReportRun::compute`, the SAME computation the web screen and export '
                . 'run. The verdict leg is an unpermissioned staff member of the owning store refused; '
                . 'the owner leg runs a real report over two seeded orders and reads the typed totals, '
                . 'a positive control that goes all the way through; the tenancy leg drives run with '
                . 'THIS store\'s report name as another tenant\'s merchant, resolves their own store, '
                . 'and is `report_not_found` there — the definition resolved through '
                . '`CustomReportDefinitions::find()` on the principal\'s own store, never request input, '
                . 'and `Order` carries a named `store_id` predicate (it is in no `scoped_models` list). '
                . 'The run writes nothing. Every refusal is `status: 0` at HTTP 200 and anything but '
                . '401.',
        ],
        'store-staff' => [
            'file' => 'tests/Feature/Security/StoreStaffApiDoorTest.php',
            'class' => \Tests\Feature\Security\StoreStaffApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_user_is_refused',
            'owner' => 'test_the_owning_merchant_reads_their_team_with_roles',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_team',
            'reason' => '2026-12-19. `STAFF-001` — the merchant\'s own TEAM roster, `GET store-staff`, '
                . 'the admin-API READ twin of the web `users` roster (`UserController::index`), added '
                . 'long after the four censuses. READ ONLY: inviting/editing/enabling a login stay on '
                . 'the web. THE MOST DEFECT-PRONE SURFACE IN THIS CODEBASE, so the gate is named limb '
                . 'by limb and the OPERATOR trap is driven explicitly. The verdict leg is a staff '
                . 'member of the owning store holding a role WITHOUT `Manage User`, refused — the '
                . 'census shape; the owner leg reads the team and finds the staff rows (created_by = '
                . 'owner) with their role names, the owner\'s own row absent (created_by null); the '
                . 'tenancy leg is a foreign merchant who reads only their OWN store\'s staff, the '
                . 'roster scoped by TWO named predicates (`created_by = creatorId()` AND '
                . '`current_store`) because `User` is in no `scoped_models` list. Beyond the three: '
                . 'the PLATFORM OPERATOR is refused EVEN WITH A STORE SELECTED '
                . '(`test_the_platform_operator_is_refused_even_with_a_store`), because '
                . '`User::creatorId()` returns `$this->id` for a `super admin` too and the '
                . 'tenant-owner limb would otherwise admit them — the `type === \'admin\'` check is '
                . 'what refuses them, the `UserPolicy::sameTenant()` hardening applied here; a '
                . 'staff-WITH-`Manage User` member reads the team and is flagged `is_self`; a '
                . 'shopper\'s and a driver\'s token each pass `custom.auth` and are refused; NO '
                . 'contact PII travels (name/roles/type/status only, never email or phone — asserted '
                . 'recursively); and the door writes nothing. Every refusal is `status: 0` at HTTP '
                . '200 and anything but 401.',
        ],
        'store-roles' => [
            'file' => 'tests/Feature/Security/StoreRoleApiDoorTest.php',
            'class' => \Tests\Feature\Security\StoreRoleApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_role_is_refused',
            'owner' => 'test_the_owning_merchant_reads_their_roles_with_permissions',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_roles',
            'reason' => '2026-12-19. `ROLE-001` — the tenant\'s ROLES and the permission names each '
                . 'grants, `GET store-roles`, the READ twin of the web `roles` roster '
                . '(`RoleController::index`) and the companion to `store-staff` (who is on the team '
                . 'vs what each role may do). READ ONLY. NO PII — role and permission names only. The '
                . 'gate and operator boundary are the staff door\'s discipline exactly: `Manage Role` '
                . 'with a type-`admin` tenant-owner pass, and the platform operator refused UP FRONT '
                . 'via `UserPolicy::isOperator` because the `super admin` holds every permission by '
                . 'seeding (so the permission limb would admit them) and `creatorId() === id` answers '
                . 'true for a super admin (so the owner limb would too); the `super admin` ROLE is '
                . 'also excluded from the result by name. The verdict leg is a staff member of the '
                . 'owning store without `Manage Role`, refused; the owner leg reads the roles with '
                . 'their permission names; the tenancy leg is a foreign merchant who reads only their '
                . 'OWN tenant\'s roles, scoped by `created_by = creatorId()` because `Role` is in no '
                . '`scoped_models` list. Beyond the three: the operator is refused EVEN HOLDING '
                . '`Manage Role` and a selected store '
                . '(`test_the_platform_operator_is_refused_even_holding_manage_role_and_a_store`), a '
                . 'staff-WITH-`Manage Role` member reads the roles, a shopper\'s and a driver\'s token '
                . 'are each refused, no PII travels (asserted recursively), and the door writes '
                . 'nothing. Every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'product-price-explanation' => [
            'file' => 'tests/Feature/Security/ProductPriceExplanationApiDoorTest.php',
            'class' => \Tests\Feature\Security\ProductPriceExplanationApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_products_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_breakdown',
            'tenancy' => 'test_a_foreign_merchant_cannot_read_this_stores_breakdown',
            'reason' => '2026-12-17. `PRICE-006` -- "explain how this price was calculated", the '
                . 'admin-API twin of the web `product-price-explanation/{id}` preview, added long '
                . 'after the four censuses were written, which is why it lands here rather than in '
                . 'one of them. THE VERDICT IS AN ORDINARY PERMISSION ONE and is exactly the census '
                . 'shape: an unpermissioned staff member OF THE OWNING STORE, so `Manage Products` '
                . 'is a question that can be asked of the principal, and the refusal is asserted '
                . 'against the ABSENCE of this store\'s price configuration from the body as well as '
                . 'the `not_authorised` outcome -- a refusal that still carried the breakdown would '
                . 'be a disclosure with a status painted on it, and `ApiResponser::error()` answers '
                . 'HTTP 200 so the status cannot tell admission from refusal. The owner leg is a '
                . 'positive control that goes all the way through, asserting the engine\'s reconciled '
                . 'charge (the sale price overriding the list price), so a handler answering a '
                . 'constant or an empty breakdown fails it. The tenancy leg is a FOREIGN merchant '
                . 'holding `Manage Products`: the store is resolved from the PRINCIPAL and never the '
                . 'request, so merchant B resolves their OWN store and STORE_A\'s product is '
                . '`product_not_found`, with STORE_A\'s list and sale prices proved absent from the '
                . 'body -- `Product` carries no effective scope (not in `scoped_models`), so the '
                . 'hand-written store_id predicate IS the whole isolation. Beyond the three: a '
                . 'shopper token and a driver token each pass `custom.auth` and are refused by the '
                . '`instanceof User` guard and never 401 (the shipped app force-clears its session '
                . 'on any 401); an operator naming no store is refused `no_store` where the web twin '
                . 'reads any store, and an operator who DOES name one reads it, which keeps that case '
                . 'honest; a non-integer id `5abc` is refused `invalid_id` by `filter_var` rather '
                . 'than coerced to row 5; and a variant of another product is refused '
                . '`variant_not_on_product` rather than used to price a foreign row through an '
                . 'authorised product. READ ONLY -- no money is written; the breakdown it reads '
                . 'carries money because that is the feature it explains.',
        ],
        'backorder-policy' => [
            'file' => 'tests/Feature/Commerce/BackorderPolicyApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\BackorderPolicyApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_products_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_backorder_policy',
            'tenancy' => 'test_a_foreign_merchant_sees_only_their_own_policy',
            'reason' => '2026-12-18. `INV-006`\'s READ -- the store\'s backorder default and the '
                . 'promised dates, the admin-API door onto `BackorderPromises::defaultChoiceFor()` '
                . 'and `::promises()`, the SAME readers the web backorder screen '
                . '(`BackorderPolicyController::index`) renders. Added long after the four censuses '
                . 'were written, which is why it lands here. STORE-anchored: the store is resolved '
                . 'from the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from request '
                . 'input, and the explicit `products.store_id` predicate (plus the `store_id` the '
                . 'readers name inside the `settings` document) is the whole tenancy control, '
                . 'because `Product` and `Setting` are both in no `scoped_models` list and carry no '
                . 'effective global scope. The gate is operator-first then `Manage Products` -- the '
                . 'SAME permission the web twin\'s read screen requires; no new name. The web twin '
                . 'has NO operator limb because its `getCurrentStore()` answers a literal 1 for an '
                . 'operator who has chosen no store, a door into a real merchant\'s store; this '
                . 'door does not share that hazard, because `forPrincipal()` refuses an operator who '
                . 'has named no store (→ `no_store`) and never returns store 1 by a literal. The '
                . 'verdict leg is an unpermissioned staff member OF THE OWNING STORE, so `Manage '
                . 'Products` is a question that can be asked of them and the answer is no; the owner '
                . 'leg reads the policy and finds the store\'s own default, the choice set and ONLY '
                . 'the products whose own `stock_order_status` permits a backorder (the strict and '
                . 'the legacy NULL-equivalent rows absent, exactly as the web screen lists them), '
                . 'with a promised date travelling on the one that has one and null on the one that '
                . 'does not -- so the read is proved to return the policy and not merely to be '
                . 'unrefused; the tenancy leg is another tenant\'s merchant holding a valid `web` '
                . 'token and `Manage Products`, who reads THEIR OWN strict floor and empty product '
                . 'list and never this store\'s default or promise, because the store comes from '
                . 'the principal. Beyond the three: an operator who has selected no store is refused '
                . '`no_store` (a different fact from `not_authorised`, never store 1 by a literal), '
                . 'a shopper\'s and a driver\'s token each pass `custom.auth` and are refused by '
                . '`instanceof User` on the named `web` guard, pagination bounds the page, and a '
                . 'GET writes NO `settings` row -- a read must not change whether any product may '
                . 'oversell, which is the whole safety property of the slice (the write half -- the '
                . 'store default and the promised date -- stays with the web screen\'s own `Edit '
                . 'Products`-gated handlers). READ ONLY; every refusal is `status: 0` at HTTP 200 '
                . 'and anything but 401.',
        ],
        'price-lists' => [
            'file' => 'tests/Feature/Commerce/PriceListApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\PriceListApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_product_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_price_lists',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_price_lists',
            'reason' => '2026-12-18. `PRICE-002`\'s READ -- the store\'s configured price-list rows '
                . '(per-product base prices, each optionally targeted at a customer segment and a '
                . 'market, with a priority and an active flag), the admin-API door onto '
                . '`PriceListDirectory::forStore()`, the SAME single-table store-scoped reader the '
                . 'web price-list screen (`PriceListController::index`) renders. Added long after the '
                . 'four censuses were written, which is why it lands here. STORE-anchored: the store '
                . 'is resolved from the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from '
                . 'request input, and the reader\'s own `where(\'price_lists.store_id\', ...)` is the '
                . 'whole tenancy control, because `price_lists` is in no `scoped_models` list and '
                . 'carries no global scope. The gate mirrors the web twin\'s three limbs exactly -- '
                . 'operator-first (`isAbleTo()` alone refuses the operator under '
                . '`permissions_as_gates => false`), then the type-`admin` tenant owner '
                . '(`creatorId() === id`, which a self-demoted merchant FAILS because `creatorId()` '
                . 'then drops to `created_by`), then `Manage Product` (the web twin\'s seeded name, '
                . 'singular; no new row). The web twin has NO operator limb into store 1 by a '
                . 'literal because `forPrincipal()` refuses an operator who has named no store '
                . '(→ `no_store`). The verdict leg is an unpermissioned staff member OF THE OWNING '
                . 'STORE, so `Manage Product` is a question that can be asked of them and the answer '
                . 'is no; the owner leg is a type-`admin` merchant who is NOT granted the permission '
                . '(so it also proves limb 2) reading their own rows -- the trimmed `unit_price` '
                . 'string, the store-scoped segment and market NAMES, the priority and active flag -- '
                . 'so the read is proved to return the list and not merely to be unrefused; the '
                . 'tenancy leg is another tenant\'s merchant holding a valid `web` token who reads '
                . 'THEIR OWN empty list and never this store\'s rows, prices or names, because the '
                . 'store comes from the principal. Beyond the three: a foreign `store_id` in the '
                . 'query resolves nothing (`forPrincipal` selects only among the principal\'s own '
                . 'stores → `no_store`), an operator who has selected no store is refused `no_store` '
                . '(never store 1), a shopper\'s and a driver\'s token each pass `custom.auth` and '
                . 'are refused by `instanceof User` on the named `web` guard, a row naming a foreign '
                . 'segment or market renders its name BLANK (store-scoped resolvers, no leak), '
                . 'pagination bounds the page, and a GET re-prices and mints nothing -- a '
                . '`unit_price` TRAVELS (a merchant must see their price) but cannot be MOVED here; '
                . 'the pricing engine\'s own `PriceListReader` does not read this door and the '
                . 'directory\'s write methods are not referenced. The write half stays with the web '
                . 'screen\'s own `Manage Product`-gated handlers. READ ONLY; every refusal is '
                . '`status: 0` at HTTP 200 and anything but 401. '
                . 'UPDATE 2026-12-18 [`PRICE-002` WRITE]: the CREATE door (`POST api/admin/price-lists`, '
                . '`PriceListApiController::store`) now also lands on this path, sharing the GET list\'s '
                . 'URI with a distinct method, exactly as the `stock-holds` and `warehouses` precedents '
                . 'carry a GET and a write under one entry. It is driven by `PriceListApiWriteDoorTest`, '
                . 'reuses the same gate and `AdminApiStore::forPrincipal` store, and takes the target '
                . 'from the body only for the product/segment/market it attaches (each checked against '
                . 'the caller\'s own store); the re-price and remove doors are the sibling '
                . '`price-lists/{priceList}` entry.',
        ],
        'price-lists/{priceList}' => [
            'file' => 'tests/Feature/Commerce/PriceListApiWriteDoorTest.php',
            'class' => \Tests\Feature\Commerce\PriceListApiWriteDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_product_permission_is_refused_by_reason',
            'owner' => 'test_the_owning_merchant_reprices_a_row',
            'tenancy' => 'test_update_of_a_foreign_or_missing_row_is_not_found',
            'reason' => '2026-12-18. `PRICE-002`\'s WRITE selector -- re-price '
                . '(`POST api/admin/price-lists/{priceList}`, `PriceListApiController::update`) and '
                . 'remove (`DELETE .../{priceList}`, `::destroy`), the write twins of the web '
                . '`PriceListController::update`/`destroy`, onto the SAME store-scoped writer '
                . '`PriceListDirectory::update()`/`delete()`. The CREATE shares the `price-lists` path '
                . '(sibling entry). The target ROW id is taken from the ROUTE segment only '
                . '(`strictInt`, never the body), and the directory\'s own '
                . '`where(\'price_lists.store_id\', ...)` is the whole tenancy control because '
                . '`price_lists` is in no `scoped_models` list -- a foreign or missing id writes '
                . 'NOTHING and comes back `not_found`, never success, which the tenancy leg proves by '
                . 'having store B name store A\'s row id and finding store A\'s price untouched. The '
                . 'gate mirrors the web twin\'s three limbs exactly (operator-first, then the '
                . 'type-`admin` tenant owner, then `Manage Product`); the verdict leg is an '
                . 'unpermissioned staff member of the owning store refused on all three verbs, and the '
                . 'owner leg is a type-`admin` merchant (NOT granted the permission, so it also proves '
                . 'limb 2) re-pricing their own row and seeing the new price stored. Beyond the three: '
                . 'a shopper\'s and a driver\'s token each pass `custom.auth` and are refused by '
                . '`instanceof User` on the named `web` guard (driver driven FIRST so no prior `web` '
                . 'login leaks), an operator with no store selected is `no_store`, a non-positive or '
                . 'non-numeric price is `price_invalid`, a foreign product/segment/market on create is '
                . 'refused by reason, the `unit_price` is rounded to 2 dp before storing, and '
                . '`market_id` is read with `has()` not `isset()` so a present-but-empty value clears '
                . 'the market while an absent key leaves it -- the web twin\'s documented money rule. A '
                . '`unit_price` TRAVELS (a merchant re-prices by typing one) but the only OTHER numeric '
                . 'on the raw envelope is the framework\'s `max_price => 0`. Customer-segment targeting '
                . 'on the Flutter side stays on the web (no segment catalogue on the admin API), so an '
                . 'app-created row is every-customer. Every refusal is `status: 0` at HTTP 200 and '
                . 'anything but 401.',
        ],
        'store-markets' => [
            'file' => 'tests/Feature/Commerce/StoreMarketApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\StoreMarketApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_product_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_markets',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_markets',
            'reason' => '2026-12-18. `PRICE-002`\'s FOURTH axis seen on a phone -- the store\'s '
                . 'markets (the regions a store sells into and names for itself, "Gulf", "الشام", '
                . 'that a `price_lists` row targets with its `market_id`), the admin-API door onto '
                . '`MarketDirectory::forStore()`, the SAME single-table store-scoped reader the web '
                . 'markets screen (`StoreMarketController::index`) renders. Added long after the four '
                . 'censuses were written, which is why it lands here. STORE-anchored: the store is '
                . 'resolved from the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from '
                . 'request input, and the reader\'s own `where(\'store_id\', ...)` is the whole '
                . 'tenancy control because `store_markets` is in no `scoped_models` list and carries '
                . 'no global scope. The per-market price count is counted over '
                . '`price_lists.where(\'store_id\', $storeId)` -- this store\'s OWN price rows, never '
                . 'another tenant\'s. The gate mirrors the web twin\'s three limbs exactly -- '
                . 'operator-first (`isAbleTo()` alone refuses the operator under '
                . '`permissions_as_gates => false`), then the type-`admin` tenant owner '
                . '(`creatorId() === id`, which a self-demoted merchant FAILS because `creatorId()` '
                . 'then drops to `created_by`), then `Manage Product` (the web twin\'s seeded name, '
                . 'singular; no new row). The verdict leg is an unpermissioned staff member OF THE '
                . 'OWNING STORE, so `Manage Product` is a question that can be asked of them and the '
                . 'answer is no; the owner leg is a type-`admin` merchant who is NOT granted the '
                . 'permission (so it also proves limb 2) reading their own markets -- the name '
                . '(Arabic intact), the handle, the default and active flags, and the store\'s own '
                . 'price count per market -- so the read is proved to return the list and not merely '
                . 'to be unrefused; the tenancy leg is another tenant\'s merchant holding a valid '
                . '`web` token who reads THEIR OWN empty market set and never this store\'s markets '
                . 'or counts, because the store comes from the principal. Beyond the three: a foreign '
                . '`store_id` in the query resolves nothing (`forPrincipal` selects only among the '
                . 'principal\'s own stores → `no_store`), the price count is proved NOT to count '
                . 'another store\'s price rows, an operator who has selected no store is refused '
                . '`no_store` (never store 1 by a literal), a shopper\'s and a driver\'s token each '
                . 'pass `custom.auth` and are refused by `instanceof User` on the named `web` guard, '
                . 'pagination bounds the page, and a GET mints, renames, (de)activates or deletes no '
                . 'market and does not move the default -- the directory\'s `create/update/'
                . 'makeDefault/delete` are not referenced here; the write half stays with the web '
                . 'screen\'s own handlers. NO money travels on this door at all -- a market is a name, '
                . 'a handle and two flags, and the only number is the COUNT of price rows that point '
                . 'at it (not a figure a shopper is charged). READ ONLY; every refusal is '
                . '`status: 0` at HTTP 200 and anything but 401.',
        ],
        'inventory' => [
            'file' => 'tests/Feature/Commerce/InventoryApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\InventoryApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_products_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_catalogue',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_catalogue',
            'reason' => '2026-12-18. `INV-002`/`INV-009`\'s stock-levels CATALOGUE on a phone -- a '
                . 'paged walk of the store\'s whole product list, each product and variant carrying '
                . 'the three quantities a reorder decision needs (recorded / available / held / '
                . 'over-committed / reserved / on-hand), the admin-API door onto the SAME engine the '
                . 'web stock-levels screen (`InventoryController::index`) renders -- '
                . '`InventoryFigures::forLine()` over `InventoryQuantities::forProduct()`, serialised '
                . 'by the SAME `StockHoldPayload::line()` shape the `stock-holds` door emits. Distinct '
                . 'from the existing `stock-holds` door, which lists the HELD ledger or one named '
                . 'product rather than the catalogue; this one does not replace it. Added long after '
                . 'the four censuses were written, which is why it lands here. STORE-anchored: the '
                . 'store is resolved from the PRINCIPAL by `AdminApiStore::forPrincipal()` and never '
                . 'from request input, and `Product`\'s own `where(\'store_id\', ...)` is the whole '
                . 'tenancy control because `Product` is in no `scoped_models` list and its '
                . '`StoreScope` short-circuits; the variant read names BOTH `store_id` and '
                . '`product_id`, and `product_id` is already a store-owned product, so a variant '
                . 'cannot surface under another store\'s product. The gate mirrors the web twin\'s '
                . 'three limbs exactly -- operator-first (`isAbleTo()` alone refuses the operator '
                . 'under `permissions_as_gates => false`), then the type-`admin` tenant owner '
                . '(`creatorId() === id`, which a self-demoted merchant FAILS because `creatorId()` '
                . 'then drops to `created_by`), then `Manage Products` (the web twin\'s seeded name, '
                . 'plural; no new row). The verdict leg is an unpermissioned staff member OF THE '
                . 'OWNING STORE, so `Manage Products` is a question that can be asked of them and the '
                . 'answer is no; the owner leg is a type-`admin` merchant who is NOT granted the '
                . 'permission (so it also proves limb 2) reading their own catalogue -- including that '
                . 'a negative `recorded` clamps `available` to 0, which is `INV-009`; the tenancy leg '
                . 'is another tenant\'s merchant holding a valid `web` token who reads THEIR OWN empty '
                . 'catalogue and never this store\'s products or figures, because the store comes from '
                . 'the principal. Beyond the three: a foreign `store_id` in the query resolves nothing '
                . '(`forPrincipal` selects only among the principal\'s own stores → `no_store`), a '
                . 'variant row naming another store is proved NOT to list under this store\'s product, '
                . 'a variant product lists its own variant lines, an operator who has selected no '
                . 'store is refused `no_store` (never store 1 by a literal), a shopper\'s and a '
                . 'driver\'s token each pass `custom.auth` and are refused by `instanceof User` on '
                . 'the named `web` guard, pagination bounds the page, and a GET writes no stock '
                . 'column -- a read must not move `product_stock`, the only figure the oversell gate '
                . 'reads; the write surfaces (stocktake, stock holds) stay with their own `Edit '
                . 'Products` doors. NO money travels on this door at all -- every figure is a unit '
                . 'count. READ ONLY; every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'inventory-history' => [
            'file' => 'tests/Feature/Commerce/InventoryHistoryApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\InventoryHistoryApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_products_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_history',
            'tenancy' => 'test_a_foreign_products_history_is_refused',
            'reason' => '2026-12-18. `INV-003`\'s product stock-movement HISTORY on a phone -- the '
                . 'time-ordered answer to "why is this 7 and not 9", what orders TOOK and GAVE BACK '
                . '(`StockMovement`) interleaved with what a person or an import SET '
                . '(`StockCorrections`) through the one reader `StockHistory::forProduct()`, the '
                . 'admin-API door onto the SAME surface the web `InventoryController::history()` '
                . 'renders. Added long after the four censuses were written, which is why it lands '
                . 'here, and on the SAME controller as `inventory` (`InventoryApiController::history`) '
                . 'so the authz is `index()`\'s exactly. STORE-anchored: the store is resolved from '
                . 'the PRINCIPAL by `AdminApiStore::forPrincipal()`, never request input. The product '
                . 'is read WITHOUT a store filter and its `store_id` compared -- the family convention '
                . '`StockHoldApiController` uses for `?product=` -- so "no such product" (`not_found`) '
                . 'and "another store\'s product" (`foreign_product`) are DIFFERENT sentences, and '
                . '`Product` being in no `scoped_models` list the comparison is the whole tenancy '
                . 'control. The gate mirrors the web twin\'s three limbs: operator-first, then the '
                . 'type-`admin` tenant owner (`creatorId() === id`), then `Manage Products` (the web '
                . 'twin\'s seeded name, plural; no new row). The verdict leg is an unpermissioned '
                . 'staff member of the owning store; the owner leg a type-`admin` merchant (not '
                . 'granted the permission, so it also proves limb 2) reading their own product\'s '
                . 'history -- a movement and a correction, each keeping its own half and nulls in the '
                . 'other\'s columns, with NO balance and NO total on the envelope (D-15 forbids '
                . 'inferring stock from anything but `products.product_stock`); the tenancy leg is '
                . 'merchant A naming store B\'s product id and getting `foreign_product`, never its '
                . 'history. Beyond the three: a missing/invalid/absent `product` is `not_found`, a '
                . 'foreign `store_id` selector resolves `no_store` before the product, a variant '
                . 'product\'s movement (carried with `variant_id` and `product_id` NULL) IS listed '
                . 'because the variant ids are read and passed, an operator with no store selected is '
                . 'refused `no_store`, a shopper\'s and a driver\'s token each pass `custom.auth` and '
                . 'are refused by `instanceof User`, NO money key travels in any row, and a GET writes '
                . 'no stock column and mints no movement row. READ ONLY; every refusal is `status: 0` '
                . 'at HTTP 200 and anything but 401.',
        ],
        'shipping-zones' => [
            'file' => 'tests/Feature/Commerce/ShippingZoneApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\ShippingZoneApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_shipping_zone_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_zones',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_zones',
            'reason' => '2026-12-18. `SHIP-ZONES(a)` -- the store\'s shipping ZONES on a phone, the '
                . 'admin-API twin of the web zones screen (`ShippingZoneController::index`): a paged '
                . 'walk of the store\'s zones, each with its region (country/state NAMES) and the '
                . 'NAMES of the shipping methods attached. STORE-anchored: the store is resolved from '
                . 'the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from request input, and '
                . '`shipping_zones`\' own `where(\'store_id\', ...)` is the whole tenancy control '
                . 'because `ShippingZone` is in no `scoped_models` list and its `StoreScope` adds no '
                . 'predicate (the class docblock on `ShippingZoneController` records the account-'
                . 'takeover an unscoped `find($id)` produced here). The method NAMES are resolved by '
                . '`zone_id IN (this store\'s zone ids)`, confined through the zones rather than by '
                . '`shipping_methods.store_id` (which is nullable), so a method whose own store id was '
                . 'never filled is still shown while another tenant\'s method name cannot leak -- '
                . 'proved by the case that names a foreign store\'s method id in this store\'s CSV and '
                . 'gets it dropped. The gate mirrors the web twin\'s limbs -- operator-first '
                . '(`isAbleTo()` alone refuses the operator under `permissions_as_gates => false`), '
                . 'then the type-`admin` tenant owner (`creatorId() === id`), then `Manage Shipping '
                . 'Zone` (the web twin\'s SEEDED name, held by the tenant owner\'s admin role). The '
                . 'verdict leg is an unpermissioned staff member OF THE OWNING STORE; the owner leg is '
                . 'a type-`admin` merchant NOT granted the permission (so it also proves limb 2) '
                . 'reading their own zones with both method names in CSV order; the tenancy leg is '
                . 'another tenant\'s merchant holding a valid `web` token reading THEIR OWN empty zone '
                . 'list, never this store\'s. Beyond the three: a foreign `store_id` in the query '
                . 'resolves nothing (`forPrincipal` → `no_store`), an operator who has selected no '
                . 'store is refused `no_store` (never store 1 by a literal), a shopper\'s and a '
                . 'driver\'s token each pass `custom.auth` and are refused by `instanceof User`, '
                . 'pagination bounds the page, and a GET writes no zone row. **NO money travels on '
                . 'this door at all** -- `shipping_methods.cost` is never read; a zone is a name, a '
                . 'region and a list of method names, and the only figure is the method COUNT, which '
                . 'the contract asserts by pinning the absence of any `cost` key in the body. The '
                . 'per-method charges and the create/rename/delete writes stay with their own web '
                . 'handlers. READ ONLY; every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'recovery-queue' => [
            'file' => 'tests/Feature/Marketing/RecoveryQueueApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\RecoveryQueueApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_the_permission_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_queue',
            'tenancy' => 'test_a_foreign_merchant_sees_only_their_own_queue',
            'reason' => '2026-12-17. `MKT-007`\'s READ -- the recovery queue (abandoned baskets and '
                . 'unfinished payments worth recovering) for one store, the admin-API door onto '
                . '`MarketingRecoveryCandidate::forStore()`, the SAME single tenant-scoped reader the '
                . 'web screen (`RecoveryQueueController::index`) and the console sweep both use. Added '
                . 'long after the four censuses were written, which is why it lands here. '
                . 'STORE-anchored: the store is resolved from the PRINCIPAL by '
                . '`AdminApiStore::forPrincipal()` and never from request input, and the reader\'s '
                . '`store_id` predicate is the whole tenancy control because this model is in no '
                . '`scoped_models` list and carries no `StoreScope`. The gate is operator-first, then '
                . 'the tenant owner (`creatorId() === id`), then `Abandon Cart` -- the SAME seeded '
                . 'name the web twin and the existing one-click recovery '
                . '(`CartController::abandon_carts_emailsend`) require, because this is that activity '
                . 'seen as a list; no new permission name is introduced. The verdict leg is an '
                . 'unpermissioned staff member of the owning store, so `Abandon Cart` is a question '
                . 'that can be asked of them and the answer is no; the owner leg reads the queue and '
                . 'finds the store\'s own held candidates newest-first, so the read is proved to '
                . 'return rows and not merely to be unrefused; the tenancy leg is another tenant\'s '
                . 'merchant holding a valid `web` token who reads THEIR OWN empty queue and never '
                . 'this store\'s candidates, because the store comes from the principal. Beyond the '
                . 'three: a caller-supplied `?store_id=` naming another tenant\'s store resolves '
                . 'NOTHING and is refused `no_store` fail-closed (it does not fall back to the '
                . 'caller\'s own store), an operator who selected no store is refused `no_store` (a '
                . 'different fact from `not_authorised`, never store 1 by a literal), a shopper\'s '
                . 'and a driver\'s token each pass `custom.auth` and are refused by `instanceof User` '
                . 'on the named `web` guard, the limit/offset bound and page the read (an '
                . 'out-of-range limit clamps to the default rather than unbounding the page), and '
                . 'the envelope STATES that nothing is sent (`sending.enabled` is a literal false) '
                . 'because automatic promotional sending is off by owner decision -- there is no '
                . 'send control on this door at all. NO money travels: '
                . '`marketing_recovery_candidates` has no amount column, so a candidate is an '
                . 'operational fact, not a figure -- asserted both at the door and over the encoded '
                . 'body by the contract suite. READ ONLY; every refusal is `status: 0` at HTTP 200 '
                . 'and anything but 401.',
        ],
        'loyalty-programme' => [
            'file' => 'tests/Feature/Marketing/LoyaltyProgrammeApiDoorTest.php',
            'class' => \Tests\Feature\Marketing\LoyaltyProgrammeApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_loyalty_is_refused',
            'owner' => 'test_the_entitled_merchant_reads_the_programme',
            'tenancy' => 'test_a_foreign_merchant_reads_only_their_own_programme',
            'reason' => '2026-12-18. `MKT-005(a)` -- the merchant\'s loyalty programme on a phone, the '
                . 'admin-API twin of the web loyalty screen (`LoyaltyProgrammeController::index`). It '
                . 'reuses the SAME single authority the web screen reads -- `LoyaltyProgramme::forStore()` '
                . 'for the rules and `::summaryFor()` for the totals -- and computes nothing of its own, '
                . 'so the app, the web screen and a shopper\'s panel cannot disagree (the one-authority '
                . 'invariant the programme was built around). STORE-anchored: the store is resolved from '
                . 'the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from request input, and the '
                . 'service\'s own `store_id` predicates are the whole tenancy control. **THE AUTHZ HAS NO '
                . 'TENANT-OWNER PASS, and that is the decisive difference from the inventory/pricing/'
                . 'shipping doors**: the web twin gates through `MarketingScreenAccess`, which is '
                . 'operator-first then `isAbleTo(\'Manage Loyalty\')` with NO `creatorId() === id` limb -- '
                . 'an owner decision recorded in `MarketingScreenAccess`\'s docblock and pinned by '
                . '`SavedViewPolicy` (admitting a marketing screen\'s owner would make configuring more '
                . 'permissive than seeing). So this door mirrors that exactly rather than adding the '
                . 'owner-pass. The verdict leg is an unpermissioned staff member of the owning store; the '
                . 'owner leg is a merchant HOLDING `Manage Loyalty` reading their switched-on programme '
                . 'with a non-trivial ledger summary; the tenancy leg is another tenant\'s merchant '
                . 'reading THEIR OWN (off) programme, never this store\'s switched-on state. Beyond the '
                . 'three, and proving the no-owner-pass directly: a type-`admin` tenant owner WITHOUT the '
                . 'permission is REFUSED `not_authorised` (the leg that would fail if the door copied the '
                . 'other doors\' owner-limb). Also: a foreign `store_id` resolves `no_store` fail-closed, '
                . 'an operator who selected no store is refused `no_store`, a shopper\'s and a driver\'s '
                . 'token each pass `custom.auth` and are refused by `instanceof User`, the vendored '
                . 'reward-club add-on is reported as `vendored_elsewhere` rather than a broken feature, '
                . 'and a GET writes neither a setting nor a ledger row. **The only money is the '
                . 'merchant\'s OWN point value and the value of their OWN outstanding balance**, as the '
                . 'web screen shows them, each quoted to the minor unit as a string; no point transaction '
                . 'and no per-shopper balance travels, and the contract pins `max_price => 0` so a '
                . 'per-order figure cannot slip in. The switch/rules/redeem WRITES stay with their own '
                . 'web handlers. READ ONLY; every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'subscription-invoices' => [
            'file' => 'tests/Feature/Security/SubscriptionInvoiceApiDoorTest.php',
            'class' => \Tests\Feature\Security\SubscriptionInvoiceApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_plan_is_refused',
            'owner' => 'test_the_owning_merchant_lists_their_own_invoices',
            'tenancy' => 'test_a_foreign_merchant_lists_only_their_own_invoices',
            'reason' => '2026-12-17. `SAAS-001`\'s READ (list) -- the account\'s own subscription '
                . 'invoices, the admin-API twin of the web billing screen '
                . '(`SubscriptionController::index`), onto the SAME immutable repository '
                . '`SubscriptionInvoices::forMerchant()`. Added long after the four censuses were '
                . 'written, which is why it lands here. USER/OWNER-anchored, NOT store-anchored: the '
                . 'subject is the tenant ROOT via `User::creatorId()`, and the owner `user_id` '
                . 'predicate lives INSIDE the service (not optional, not defaulted), which is the '
                . 'whole tenancy control because `plan_invoices` has no global scope. The gate is '
                . 'operator-first, then the seeded `Manage Plan` -- the SAME name the web screen and '
                . 'the plan catalogue require; no new name. The verdict leg is an unpermissioned '
                . 'staff member of the owning store (refused `not_authorised`, no invoices leaked); '
                . 'the owner leg lists the merchant\'s own two invoices newest-issued-first, so the '
                . 'read is proved to return rows; the tenancy leg is another tenant\'s merchant with '
                . 'a valid `web` token reading THEIR OWN empty set, never this merchant\'s, because '
                . 'the owner predicate is keyed on the principal\'s tenant root. Beyond the three: a '
                . 'staff member HOLDING `Manage Plan` reads their MERCHANT\'s invoices (subject is the '
                . 'tenant root, not the actor); the operator lists their own empty set, matching the '
                . 'web index; a shopper\'s and a driver\'s token each pass `custom.auth` and are '
                . 'refused by `instanceof User` on the named `web` guard; and a GET writes NOTHING -- '
                . '`issueMissing: false`, asserted by seeding an uninvoiced `plan_orders` row and '
                . 'proving `plan_invoices` stays empty, because a read must not mint a financial '
                . 'document. Money is MEANT to travel here (an invoice is a statement), quoted to two '
                . 'exact places as a string and reaching only the owner. READ ONLY; every refusal is '
                . '`status: 0` at HTTP 200 and anything but 401.',
        ],
        'order-follow-up' => [
            'file' => 'tests/Feature/Commerce/OrderFollowUpApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\OrderFollowUpApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_order_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_centre',
            'tenancy' => 'test_a_foreign_stores_orders_never_appear',
            'reason' => '2026-12-18. `ORD-009` -- the "needs follow-up" centre on a phone, the '
                . 'admin-API twin of the web follow-up screen (`OrderFollowUpController::index`): every '
                . 'order waiting on the merchant grouped by the REASON each one does. It reads the SAME '
                . 'single authority the web screen renders -- `App\\Support\\Orders\\OrderFollowUp::'
                . 'reasonsFor()` over the web controller\'s own `candidates()` superset query -- so no '
                . 'age threshold and no second normalisation of the free-text `payment_status` column '
                . 'is invented on this surface (both are owner decisions `OrderFollowUp` refuses, and a '
                . 'second reading here would be the drift the project\'s censuses exist to refuse). '
                . 'STORE-anchored: the store is resolved from the PRINCIPAL by '
                . '`AdminApiStore::forPrincipal()` and never from request input, and because `Order` is '
                . 'in NO `config/tenancy.php` `scoped_models` list and under no global scope, the '
                . 'handler\'s `where(\'store_id\', ...)` is the WHOLE tenancy control. The authz carries '
                . 'the owner-pass (operator-first, then `creatorId() === id`, then seeded '
                . '`Manage Order`), mirroring the web twin\'s `permits()` exactly -- unlike the loyalty '
                . 'door, because the web follow-up screen uses that three-limb shape rather than '
                . '`MarketingScreenAccess`. The verdict leg is an unpermissioned staff member of the '
                . 'owning store (refused `not_authorised`, no orders leaked); the owner leg is the '
                . 'owning merchant reading a pending order and a delivered order with a return request, '
                . 'each under its own reason with the per-page counts agreeing; the tenancy leg seeds a '
                . 'waiting order in another store and proves it never appears for merchant A, having '
                . 'first asserted the foreign order really needs follow-up so its absence is the '
                . 'predicate and not the engine. Beyond the three: a foreign `store_id` resolves '
                . '`no_store` fail-closed; an operator who selected no store is refused `no_store` while '
                . 'one naming a store reads its centre; a shopper\'s and a driver\'s token each pass '
                . '`custom.auth` and are refused by `instanceof User` on the named `web` guard; a row '
                . 'carries every reason that applies in the engine\'s urgency order, each with a '
                . 'server-composed heading and one-line next step keyed on `?lang=` (the admin API runs '
                . 'no `SetLocate`), proved by the headings changing between `?lang=en` and `?lang=ar`; '
                . 'an `AWAITING_PREPARATION` row is surfaced through the real `ORD-008` stage table; '
                . 'and a GET mints no row and changes no order status. **NO MONEY travels** -- a reason '
                . 'is a fact about `delivered_status`/`return_status`, the row carries no order total, '
                . 'and the contract pins `max_price => 0` so a figure cannot slip in. READ ONLY; every '
                . 'refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'return-policy' => [
            'file' => 'tests/Feature/Commerce/ReturnPolicyApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\ReturnPolicyApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_setting_is_refused',
            'owner' => 'test_the_owning_merchant_reads_the_window',
            'tenancy' => 'test_a_foreign_store_id_resolves_no_store',
            'reason' => '2026-12-18. `RET-02` -- the return window READ on a phone, the admin-API twin '
                . 'of the web Refund-tab control (`ReturnPolicySettingController::update`, Owner '
                . 'Decision 10). The web panel WRITES the figure; this door only reads it, so the '
                . 'shipped Flutter app can show a merchant their configured window plus the reasons it '
                . 'can never bound. It reads the SAME single authority the web panel and the storefront '
                . 'refund gate use -- `App\\Services\\ReturnWindowPolicy::configuredDaysFor()` for the '
                . 'window (so an unusable stored value falls back to the authorised default in the one '
                . 'place that decision lives, never a second parse here) plus the service\'s own '
                . 'constants for the ceiling, default, basis, terms version and the statutory '
                . 'carve-out. The authz is the web twin\'s gate called DIRECTLY '
                . '(`App\\Services\\StoreSettingsAccess::permits()`: operator-first, then '
                . '`creatorId() === id`, then seeded `Manage Setting`) and is deliberately '
                . 'STORE-UNAWARE, which is FAITHFUL PARITY because the web twin is itself store-unaware '
                . '(it gates on `permits(Auth::user())` with no store argument and resolves the store '
                . 'only afterwards) -- the opposite of the `order-follow-up` door, whose web twin gates '
                . 'store-scoped and whose API twin therefore must too. The rule is to mirror EACH web '
                . 'twin\'s own gate, and a dedicated case asserts `permits()` takes one parameter so a '
                . 'later tightening of one surface and not the other reddens CI. The store is still '
                . 'resolved from the PRINCIPAL by `AdminApiStore::forPrincipal()` and never from '
                . 'request input, so a foreign `store_id` resolves nothing. The verdict leg is an '
                . 'unpermissioned staff member of the owning merchant (refused `not_authorised`); the '
                . 'owner leg is the owning merchant reading a configured 30-day window with the default '
                . 'and ceiling constants; the tenancy leg names another merchant\'s store and gets '
                . '`no_store` fail-closed. Beyond the three: an unconfigured store reads the authorised '
                . 'default not zero, an unusable stored value falls back, a window of 0 is read as 0 '
                . 'not defaulted, an operator naming a store reads its window while one naming none is '
                . 'refused `no_store`, a staff member WITH `Manage Setting` reads, and a shopper\'s and '
                . 'a driver\'s token each pass `custom.auth` and are refused by `instanceof User` on '
                . 'the named `web` guard. **NO MONEY travels** -- a return window is a number of days '
                . 'and a policy, the body carries no price or currency, and the contract pins '
                . '`max_price => 0` so a figure cannot slip in. The GET door writes no setting. **The '
                . 'POST door (`ReturnPolicyApiController::update`, `ReturnPolicyApiWriteDoorTest`) sets '
                . 'the window and shares this path** -- same store-UNAWARE `permits()` gate checked '
                . 'FIRST, same `AdminApiStore::forPrincipal()` store resolution from the principal (a '
                . 'foreign or body `store_id` resolves nothing and writes nothing -- the store comes '
                . 'from `query()`, never the POST body), and the web twin\'s own '
                . '`integer|min:0|max:365` validator expressed as a parse (`invalid_window` on absent, '
                . 'non-integer, decimal, negative or over-ceiling; 0 and 365 storable). It writes the '
                . 'SAME `Setting::updateOrCreate` keyed on `(name, store_id)` the web twin writes and '
                . '`configuredDaysFor()` reads back through Eloquent (model cache flushed), and answers '
                . 'the read envelope with `outcome: saved`; it cannot remove the statutory carve-out '
                . '(a constant) nor move an order already placed (terms snapshotted at creation). '
                . 'Every refusal on BOTH verbs is `status: 0` at HTTP 200 and anything but 401; the one '
                . '401 is `custom.auth`\'s missing-token refusal before either handler.',
        ],
        'sales-channels' => [
            'file' => 'tests/Feature/Commerce/SalesChannelApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\SalesChannelApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_products_is_refused',
            'owner' => 'test_the_owning_merchant_reads_its_channels',
            'tenancy' => 'test_a_foreign_stores_channels_never_appear',
            'reason' => '2026-12-18. `CHAN-001` -- the sales-channel list READ on a phone, the '
                . 'admin-API twin of the web channel screen (`MerchantChannelController::index`). '
                . 'Every channel this store registered, its two switches, the catalogue authority, '
                . 'the default publication, the product-rule count and the per-channel sync tally '
                . '(in step / failed / held back), plus the ledger of external orders claimed. It '
                . 'reads the SAME services the web screen renders -- `App\\Support\\Channels\\'
                . 'ChannelCatalogue`, `ChannelSyncLedger` and `ExternalOrderImport` -- and the '
                . 'authorization is `App\\Support\\Channels\\MerchantChannelAccess` called WHOLE '
                . '(`refusalFor()` then `storeIdFor()`), not reproduced: that service answers the '
                . 'panel-principal question first (a `Customer` has no `isAbleTo()`), the '
                . 'operator-first permission question second (`Manage Products`, store-UNAWARE, '
                . 'exactly as the web screen gates), and resolves the store from the PRINCIPAL\'s '
                . '`current_store` within their owned set -- never from request input, so this door '
                . 'takes NO `?store_id` (the web twin does not). Its three refusal reasons map onto '
                . 'this API\'s outcome vocabulary: not-a-panel-principal and no-permission -> '
                . '`not_authorised`, no-store -> `no_store`. The verdict leg is a staff member of the '
                . 'owning merchant without `Manage Products` (refused `not_authorised`); the owner '
                . 'leg is the owning merchant reading a registered channel with its switches, '
                . 'authority, rule count, full sync tally and a claimed import; the tenancy leg '
                . 'registers a channel in another store and proves it never appears for merchant A, '
                . 'having first asserted the foreign channel really exists through the raw table. '
                . 'Beyond the three: a staff member WITH `Manage Products` reads; an operator whose '
                . '`current_store` points at the store reads it while one with no pointer is refused '
                . '`no_store` (no tenant guess, no literal store 1); the whole enumerated vocabulary '
                . '(authorities / publication states / sync states) travels; a shopper\'s and a '
                . 'driver\'s token each pass `custom.auth` and are refused by the non-User check on '
                . 'the named `web` guard; and when the channel tables are not installed the door '
                . 'answers a SUCCESS with `available: false` and empty lists (the web twin\'s '
                . '`channels.unavailable`), a stated absence rather than an error. **NO MONEY '
                . 'travels** -- a channel is a code, switches, an authority and a sync tally; an '
                . 'import is a code, the channel shop id, the external reference and two timestamps; '
                . 'the contract pins `max_price => 0`. READ ONLY; the door writes no channel and '
                . 'every refusal is `status: 0` at HTTP 200 and anything but 401.',
        ],
        'tax-rates' => [
            'file' => 'tests/Feature/Commerce/TaxRateApiDoorTest.php',
            'class' => \Tests\Feature\Commerce\TaxRateApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_tax_is_refused',
            'owner' => 'test_the_owning_merchant_reads_its_tax_rates',
            'tenancy' => 'test_a_foreign_merchants_tax_rates_never_appear',
            'reason' => '2026-12-18. `TAX-RATES` -- the store\'s tax CLASSES and their RATES on a '
                . 'phone, READ ONLY, the admin-API twin of the web `taxes.index` (the classes) + '
                . '`taxes.show` (one class\'s methods via `TaxMethodDataTable`) rendered in ONE read. '
                . 'The admin API exposed only the bare class NAMES (`taxlist`) and never the rates, so '
                . 'a merchant on a phone saw that a "VAT" class existed and not what percentage it '
                . 'charges or where it applies. Each class carries its methods inline: the rate (a '
                . 'trimmed percentage string), the priority, whether shipping is taxed, and the '
                . 'country/state/city jurisdiction resolved from the GLOBAL reference tables (null = '
                . 'applies everywhere, the datatable\'s `*`). **TENANCY IS THE EXPLICIT `store_id` '
                . 'PREDICATE, STATED BECAUSE IT HAS TO BE: `Tax` and `TaxMethod` register NO global '
                . 'scope and are absent from `config/tenancy.php`\'s `scoped_models`, so a bare '
                . '`Tax::find()` reaches every tenant (the cross-tenant leak `TaxController::'
                . 'callerOwnsTax()` and the F263 docblock on `TaxMethod::tax_methods()` both record).** '
                . 'BOTH queries carry `->where(\'store_id\', $storeId)` where `$storeId` comes from the '
                . 'PRINCIPAL (`AdminApiStore::forPrincipal()`), never request input; the method query '
                . 'mirrors `TaxMethodDataTable::query()` exactly (strict `store_id`, so a null-store '
                . 'legacy row or an injected foreign row the web screen does not show never travels). '
                . 'Authorization is the web `index()` gate, three limbs: operator first (store from '
                . '`forPrincipal`, no literal store 1), then the type-`admin` tenant owner (admitted to '
                . 'their OWN taxes without a `Manage Tax` row), then `Manage Tax` (the seeded web '
                . 'permission, no new name). The verdict leg is a staff member of the owning merchant '
                . 'without `Manage Tax` (refused `not_authorised`); the owner leg is the owning merchant '
                . '(a tenant owner, NOT granted the permission, so it proves limb 2) reading a class '
                . 'with two rate methods and an empty exempt class; the tenancy leg registers a class '
                . 'in another store and proves it never appears for merchant A, having first asserted '
                . 'the foreign class exists. Beyond the three: a staff member WITH `Manage Tax` reads; '
                . 'a `store_id` naming another tenant resolves `no_store`; a method row owned by store '
                . 'B but naming store A\'s class id is dropped; an operator with no `current_store` is '
                . 'refused `no_store`; a shopper\'s and a driver\'s token each pass `custom.auth` and '
                . 'are refused by the non-User check on the `web` guard; the `tax_enabled` flag '
                . 'reflects the store setting while the classes travel either way (the opposite of the '
                . 'web screen, which redirects when tax is off); and pagination bounds the page in name '
                . 'order. **NO MONEY travels** -- a tax rate is a percentage, a policy parameter, not a '
                . 'currency amount; no price, order total or computed tax figure is surfaced, and the '
                . 'contract pins `max_price => 0` plus a regex that no money-shaped key rode into '
                . '`data`. READ ONLY; the door writes no class and no method, and every refusal is '
                . '`status: 0` at HTTP 200 and anything but 401.',
        ],
        'subscription-invoice' => [
            'file' => 'tests/Feature/Security/SubscriptionInvoiceApiDoorTest.php',
            'class' => \Tests\Feature\Security\SubscriptionInvoiceApiDoorTest::class,
            'verdict' => 'test_a_staff_member_without_manage_plan_is_refused_on_the_single_door',
            'owner' => 'test_the_owning_merchant_opens_one_invoice_in_full',
            'tenancy' => 'test_a_foreign_merchant_cannot_open_this_merchants_invoice',
            'reason' => '2026-12-17. `SAAS-001`\'s READ (one invoice in full) -- the admin-API twin '
                . 'of the web `SubscriptionController::invoice()`, onto `SubscriptionInvoices::find()`, '
                . 'the number in the QUERY STRING (`?number=`) like every admin-API identifier rather '
                . 'than a `{number}` path segment that could collide with a store `{slug}/` pattern or '
                . 'need slash-encoding. The gate is operator-first then `Manage Plan`, as the list '
                . 'door. The verdict leg is an unpermissioned staff member refused `not_authorised`; '
                . 'the owner leg opens the merchant\'s own invoice and reads the full row (issuer '
                . 'identity, tax note, merchant snapshot) the list row omits; the tenancy leg is a '
                . 'foreign merchant naming THIS merchant\'s real number and getting `not_found` -- the '
                . 'service\'s owner predicate answers null for a number outside the caller\'s account, '
                . 'and the door reports not-found rather than leaking that the document exists. Beyond '
                . 'the three: the OPERATOR is REFUSED here (`operator_use_store_360`) exactly as the '
                . 'web `invoice()` refuses, because `creatorId()` resolves an operator to their own '
                . 'row and a null read would otherwise look like "no such invoice" -- the operator '
                . 'reads a merchant invoice through Store 360; a missing or unknown number is '
                . '`not_found`. READ ONLY; every refusal is `status: 0` at HTTP 200 and anything but '
                . '401.',
        ],

        /* PHASE 07 APP BUILDER (Amendment 04, owner-authorised 2026-12-21). The App Builder's seven
           admin-API doors arrived across waves AB-03..AB-06, long after the four behavioural
           censuses were written, so none is named by one — they land here, each redirecting to the
           three legs in its own dedicated door test rather than excusing itself. The App Builder
           principal model is NOT `Manage Order`-style permission: `resolve()` requires a `User`
           instance and a store (merchant or operator-with-store), so the VERDICT leg is a principal
           that passes `custom.auth` but is not a merchant (a shopper/driver/non-merchant), refused
           HTTP 200 `status:0` `not_authorised` — never 401, which the shipped Flutter app would
           force-logout on. The TENANCY leg is either project-level isolation (a second merchant
           sees only its own) or the `AdminApiStore::forPrincipal()` limb that refuses a
           caller-supplied `?store_id` — the one control every write door shares. */
        'app-studio' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_a_merchant_creates_and_reads_its_own_project',
            'tenancy' => 'test_a_second_merchant_sees_only_its_own_project',
            'reason' => '2026-12-21. AB-04 the project READ door (`show`). Verdict: a shopper token '
                . 'passes `custom.auth` and is refused `not_authorised` at the SHOW path (a driver '
                . 'token is driven the same way in the sibling case). Owner: the merchant creates '
                . 'and reads back its own project. Tenancy: merchant B reads SHOW and receives its '
                . 'OWN `not_created` state, never A\'s project key — project isolation rests on '
                . '`AdminApiStore::forPrincipal()` resolving the store from the principal, with '
                . '`null_tenant => open` making an explicit ownership check mandatory. Read only.',
        ],
        'app-studio/project' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_a_merchant_creates_and_reads_its_own_project',
            'tenancy' => 'test_a_caller_supplied_foreign_store_id_cannot_widen_the_resolved_store',
            'reason' => '2026-12-21. AB-04 the project CREATE door (`storeProject`). Verdict: a '
                . 'shopper token is refused `not_authorised` at the CREATE path (the same case also '
                . 'drives DRAFT). Owner: the merchant posts CREATE and reads its own project back. '
                . 'Tenancy: merchant A sends `?store_id=<B\'s store>` to the door; the ownership '
                . 'query returns no row, `forPrincipal()` limb 1 resolves null and short-circuits '
                . 'rather than falling through to A\'s own store, and B\'s key never appears in the '
                . 'refusal body — the guard-class trap\'s direct refutation. Never 401.',
        ],
        'app-studio/draft' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_draft_saves_read_back_and_optimistic_lock_refuses_a_stale_version',
            'tenancy' => 'test_a_caller_supplied_foreign_store_id_cannot_widen_the_resolved_store',
            'reason' => '2026-12-21. AB-04 the draft SAVE door (`saveDraft`). Verdict: a shopper '
                . 'token posts DRAFT and is refused `not_authorised`. Owner: the merchant saves a '
                . 'secret-free draft, reads it back, and a stale `row_version` is refused with '
                . '`conflict` rather than silently overwriting (optimistic lock). Tenancy REDIRECTS '
                . 'to the shared control, honestly: a draft is written only onto the project '
                . '`forPrincipal()` resolves for the caller, so the foreign-`store_id` case — which '
                . 'proves that limb cannot be widened by caller input — is the draft\'s cross-tenant '
                . 'control; project-level isolation is the sibling `test_a_second_merchant_sees_'
                . 'only_its_own_project`. Never 401.',
        ],
        'app-studio/assets' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_non_merchant_cannot_upload_or_list_assets',
            'owner' => 'test_a_merchant_uploads_an_image_and_lists_it',
            'tenancy' => 'test_a_second_merchant_does_not_see_the_first_stores_assets',
            'reason' => '2026-12-21. AB-04 v3 the asset LIST+UPLOAD door (`assets`/`uploadAsset`, '
                . 'one path, method-agnostic gate). Verdict: a non-merchant principal can neither '
                . 'upload nor list. Owner: the merchant uploads an image and lists it back (a '
                . 'Firebase client file is summarised WITHOUT its key, and a file carrying server '
                . 'credentials is refused — the secret-free invariant). Tenancy: merchant B does '
                . 'not see merchant A\'s assets. Assets are content-addressed on a private disk and '
                . 'keyed to the caller\'s own resolved project. Never 401.',
        ],
        'app-studio/validate' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_non_merchant_cannot_validate',
            'owner' => 'test_validate_passes_a_complete_configured_draft_with_an_icon',
            'tenancy' => 'test_a_caller_supplied_foreign_store_id_cannot_widen_the_resolved_store',
            'reason' => '2026-12-21. AB-04 v4 the SIMULATED validation-preview door '
                . '(`validateDraft`, read-only, labelled simulated). Verdict: a non-merchant '
                . 'principal cannot validate. Owner: a complete configured draft with an icon passes '
                . '(and a draft with a blocking error reports it). Tenancy REDIRECTS to the shared '
                . 'control: validate reads only the caller\'s OWN draft, resolved through '
                . '`forPrincipal()`, so the foreign-`store_id` case is its cross-tenant control. '
                . 'Computes nothing a merchant could not already see of its own draft; never 401.',
        ],
        'app-studio/capabilities' => [
            'file' => 'tests/Feature/AppStudio/AppStudioApiDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioApiDoorTest::class,
            'verdict' => 'test_a_non_merchant_cannot_read_the_capability_menu',
            'owner' => 'test_the_capability_menu_defaults_until_the_merchant_chooses',
            'tenancy' => 'test_a_second_merchant_does_not_see_the_first_stores_capability_choices',
            'reason' => '2026-12-21. AB-04 v5 the template capability-MENU READ door '
                . '(`capabilities`, read-only). Verdict: a non-merchant principal cannot read the '
                . 'menu. Owner: the menu shows template defaults until the merchant chooses, a saved '
                . 'choice shows selected, and a locked capability ignores a toggle. Tenancy: '
                . 'merchant B does not see merchant A\'s capability choices — the choices live in '
                . 'the caller\'s own draft, resolved by `forPrincipal()`. The menu invents no '
                . 'capability or default; it composes the operator/template registry with the '
                . 'caller\'s own saved choices. Never 401.',
        ],
        'app-studio/operator/overview' => [
            'file' => 'tests/Feature/AppStudio/AppStudioOperatorDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioOperatorDoorTest::class,
            'verdict' => 'test_a_merchant_is_refused_the_operator_overview',
            'owner' => 'test_an_operator_sees_the_platform_wide_overview',
            'tenancy' => 'test_a_shopper_is_refused_the_operator_overview',
            'reason' => '2026-12-21. AB-06 the operator ops-overview door (`operatorOverview`, '
                . 'read-only, operator-only). THIS DOOR INVERTS THE USUAL TENANCY LEG: it is '
                . 'DELIBERATELY platform-wide, because the operator role already spans tenants, so '
                . 'there is no foreign-tenant-refused leg to carry. The three legs are read '
                . 'accordingly: verdict = a MERCHANT (the non-operator principal with a panel '
                . 'login) is refused, gated operator-first on `UserPolicy::isOperator()` because '
                . '`isAbleTo()` alone refuses the operator; owner = the operator sees the '
                . 'platform-wide overview (the positive control); tenancy = a SHOPPER token, which '
                . 'passes `custom.auth`, is refused — the storefront-side principal cannot reach the '
                . 'cross-tenant view (a driver token is refused the same way in the sibling case). '
                . 'The one deliberate cross-tenant read in the service is operator-gated here; it '
                . 'returns aggregate counts, never another store\'s data. Never 401.',
        ],
        'app-studio/generate' => [
            'file' => 'tests/Feature/AppStudio/AppStudioExportDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioExportDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_a_merchant_enqueues_a_build_and_a_second_press_dedupes',
            'tenancy' => 'test_a_second_merchant_cannot_see_the_first_builds',
            'reason' => '2026-12-21. AB-04 v6 the generation-request door (`generate`), added after '
                . 'the four censuses were written, which is why it lands here. Verdict: a shopper '
                . 'token passes `custom.auth` and is refused `not_authorised` at the generate path (a '
                . 'driver token is driven the same way in the sibling case). Owner: the merchant '
                . 'enqueues a build and a second press on an unchanged draft folds into the SAME live '
                . 'export (reused revision + the existing dedupe key). Tenancy: merchant B sees none '
                . 'of A\'s builds, and a caller-supplied foreign `store_id` cannot widen A\'s resolved '
                . 'store — the door only enqueues, runs no generator, and carries no secret. Never 401.',
        ],
        'app-studio/exports' => [
            'file' => 'tests/Feature/AppStudio/AppStudioExportDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioExportDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_build_history_and_detail_report_state_events_and_checksums',
            'tenancy' => 'test_a_second_merchant_cannot_see_the_first_builds',
            'reason' => '2026-12-21. AB-04 v6 the build-HISTORY door (`exports`, read-only). Verdict: '
                . 'a shopper token is refused `not_authorised` at the exports path (a driver token in '
                . 'the sibling case). Owner: the merchant reads its own build history with each '
                . 'build\'s state and secret-free checksum block. Tenancy: merchant B\'s history is '
                . 'empty — it never sees A\'s exports — and the foreign-`store_id` case proves the '
                . 'resolved store cannot be widened by caller input. Secret-free: hashes, sizes and '
                . 'states only, never the archive path or manifest bytes. Never 401.',
        ],
        'app-studio/exports/{export}' => [
            'file' => 'tests/Feature/AppStudio/AppStudioExportDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioExportDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_build_history_and_detail_report_state_events_and_checksums',
            'tenancy' => 'test_a_second_merchant_cannot_see_the_first_builds',
            'reason' => '2026-12-21. AB-04 v6 the build job-progress + verified-artifact DETAIL door '
                . '(`exportShow`, read-only). The export id is a numeric ROUTE parameter authorised '
                . 'THROUGH the caller\'s own resolved project. Verdict: a shopper token is refused '
                . '`not_authorised`. Owner: the merchant reads its own build\'s state, append-only '
                . 'progress events and checksums. Tenancy: merchant B asking for A\'s export id '
                . 'receives a SINGLE `not_found` (HTTP 200 `status:0`) — a cross-project id collapses '
                . 'to one outcome with no 403/404 existence oracle and no 401. Secret-free.',
        ],
        'app-studio/exports/{export}/download' => [
            'file' => 'tests/Feature/AppStudio/AppStudioExportDoorTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioExportDoorTest::class,
            'verdict' => 'test_a_shoppers_token_is_refused_200_not_401',
            'owner' => 'test_an_enabled_internal_download_streams_a_verified_artifact',
            'tenancy' => 'test_a_second_merchant_cannot_download_the_first_stores_artifact',
            'reason' => '2026-12-21. AB-04 v6 / AB-05 the INTERNAL authorized download door '
                . '(`download`). It is gated behind `app_studio.internal_download_enabled` which '
                . 'DEFAULTS OFF (source redistribution / commercial activation stay disabled, '
                . 'Amendment 04 §5): off, it refuses `download_disabled` and streams nothing. Verdict: '
                . 'a shopper token is refused `not_authorised` BEFORE the flag is even read — the '
                . 'principal gate precedes the feature gate. Owner: with the flag on, the merchant '
                . 'downloads its OWN verified artifact, re-verified against its recorded identity '
                . 'before a byte is streamed (no success before verification) and the download '
                . 'recorded. Tenancy: merchant B driving A\'s export id gets a single `not_found` and '
                . 'no bytes. A tampered or unfinished artifact is refused even when enabled. Never 401.',
        ],
        /*
         * 2026-12-21. AB-06 the SUPER ADMIN App Builder operations doors (operator-only, platform-wide),
         * siblings of `operator/overview` above and INVERTING THE TENANCY LEG the same way: there is no
         * owning store, so no foreign-tenant-refused leg exists. The three legs are read as the overview
         * entry reads them — verdict = a MERCHANT (non-operator panel login) refused, gated operator-first
         * on `UserPolicy::isOperator()`; owner = the operator is served (the positive control); tenancy = a
         * SHOPPER token (passes `custom.auth`, `auth('web')` null) refused — and a DRIVER token is refused
         * in the parallel data-set case. Every refusal is 200 `status:0` `not_authorised`, never 401. The
         * verdict and tenancy cases are the shared data-provider methods that drive EVERY door; the owner
         * case is the per-door operator positive. Renaming any of them reddens this file.
         */
        'app-studio/operator/template-versions' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_an_operator_lists_template_versions_with_status',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator template-version registry (read). Operator-only, '
                . 'platform-wide; tenancy leg inverted (see the block above). Driver refused in the '
                . 'parallel data-set case.',
        ],
        'app-studio/operator/template-versions/{templateVersion}' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_an_operator_marks_a_draft_version_supported',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator template-version status change (forward-only, I-6). '
                . 'Operator-only, platform-wide; the version id is a platform resource, not a tenant. '
                . 'Driver refused in the parallel data-set case.',
        ],
        'app-studio/operator/health' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_the_health_door_reports_queue_depth_and_in_flight',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator generator health + queue/worker monitoring (read). '
                . 'Operator-only, platform-wide; tenancy leg inverted. Driver refused in the parallel '
                . 'data-set case.',
        ],
        'app-studio/operator/jobs' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_the_jobs_door_reports_failure_class_without_leaking_internals',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator export job history + failure diagnostics (read; no '
                . 'stack trace or secret). Operator-only, platform-wide. Driver refused in the parallel '
                . 'data-set case.',
        ],
        'app-studio/operator/artifacts' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_the_artifacts_door_reports_retention_and_counts',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator artifact retention / prune status (read, counts only). '
                . 'Operator-only, platform-wide. Driver refused in the parallel data-set case.',
        ],
        'app-studio/operator/audit' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_a_template_status_change_appears_in_the_audit_history',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 operator App Builder audit history (read). Operator-only, '
                . 'platform-wide. Driver refused in the parallel data-set case.',
        ],
        'app-studio/operator/commercial-activation' => [
            'file' => 'tests/Feature/AppStudio/AppStudioSuperAdminOpsTest.php',
            'class' => \Tests\Feature\AppStudio\AppStudioSuperAdminOpsTest::class,
            'verdict' => 'test_a_merchant_is_refused_every_operator_door',
            'owner' => 'test_commercial_activation_is_off_by_default',
            'tenancy' => 'test_a_shopper_is_refused_every_operator_door',
            'reason' => '2026-12-21. AB-06 the server-side commercial-activation gate (GET state + POST '
                . 'attempt). Operator-only, platform-wide; OFF by default and refused server-side while '
                . 'the operator-set entitlement flag is off. Driver refused in the parallel data-set case.',
        ],
    ];

    /* --------------------------------------------------------------------------------------- */

    /** Distinct paths under `api/admin/`, from the booted router rather than from `routes/api.php` as text. */
    private function livePaths(): array
    {
        $paths = [];

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/')) {
                $paths[substr($route->uri(), strlen('api/admin/'))] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * The four census files' CODE, by relative path.
     *
     * @return array<string,string>
     */
    private function censusSources(): array
    {
        $sources = [];

        foreach (self::CENSUS_FILES as $relative) {
            $sources[$relative] = $this->sourceWithoutComments($relative);
        }

        return $sources;
    }

    /**
     * Which census names this admin path, if any.
     *
     * The pattern is `AdminApiRouteCoverageGateTest::driverOf()`'s corrected one, reused verbatim
     * rather than re-derived: a quoted or path-separated occurrence of the path, or of its stem
     * with a trailing `/{param}` removed. Re-deriving it is how the two gates would come to
     * disagree about what counts as naming a route, which is the defect and not the fix.
     */
    private function censusNaming(string $path, array $sources): ?string
    {
        $stem = (string) preg_replace('#/\{[^}]+\}$#', '', $path);

        foreach ([$path, $stem] as $candidate) {
            $pattern = '#[\'"/]' . preg_quote($candidate, '#') . '(?:[\'"?]|/\'|\\\')#';

            foreach ($sources as $name => $source) {
                if (preg_match($pattern, $source) === 1) {
                    return $name;
                }
            }
        }

        return null;
    }

    /* --------------------------------------------------------------------------------------- */

    #[Test]
    public function test_premise_the_router_and_the_four_censuses_were_both_really_read(): void
    {
        $live = $this->livePaths();

        $this->assertGreaterThan(100, count($live),
            'premise: only ' . count($live) . ' `api/admin/` paths resolved from the router, so the '
            . 'coverage figures below are against a population that was not really enumerated.');

        foreach (self::CENSUS_FILES as $relative) {
            $source = $this->sourceWithoutComments($relative);

            $this->assertGreaterThan(10000, strlen($source),
                'premise: ' . $relative . ' read back as ' . strlen($source) . ' bytes of code, so '
                . '"no census names this route" would be a statement about the read rather than '
                . 'about coverage.');
        }
    }

    /**
     * THE PREMISE THE WHOLE FILE RESTS ON: each of the four really drives the three principals.
     *
     * Without this, "named by a census" would mean nothing more than "named by one of four files I
     * chose" — and the row's residual is specifically about VERDICTS, which is what three
     * principals buy. The deciding principal is the unpermissioned staff member (`makeStaff`); the
     * owner is the positive control, without which a blanket refusal reads as a gate; the foreign
     * tenant is the tenancy control.
     */
    #[Test]
    public function test_premise_each_census_really_drives_the_three_principals(): void
    {
        foreach ($this->censusSources() as $relative => $source) {
            $this->assertStringContainsString('makeStaff', $source,
                $relative . ' names no `makeStaff` principal, so it carries no verdict from the '
                . 'unpermissioned staff member — the only principal whose admission proves a route '
                . 'ungated in fact.');

            $this->assertMatchesRegularExpression('/\$owner\b/', $source,
                $relative . ' names no owner principal, so "nobody got in" would pass for a gate in '
                . 'it, and this file would be counting a one-sided measurement as a verdict.');

            $this->assertMatchesRegularExpression('/\$foreign\b/', $source,
                $relative . ' names no foreign-tenant principal, so it carries no tenancy control.');
        }
    }

    /**
     * `P04-P7-01`'s "4 x 31 = 124" IS POLICED BY THREE OF THE FOUR CENSUSES AND BY NEITHER THE
     * FOURTH NOR THIS FILE — WHICH IS A MEASUREMENT, NOT A COMPLAINT.
     *
     * Censuses 1, 2 and 3 each assert their own route count in their own file
     * (`test_the_census_covers_exactly_the_thirty_one_assigned_routes`,
     * `test_the_census_covers_thirty_one_routes`,
     * `test_every_one_of_the_thirty_one_routes_has_a_case`). **Census 4 declares 31 in its docblock
     * PROSE and asserts it nowhere** — measured 2026-12-01 by matching `assertCount|assertSame(31`
     * over its stripped code. So the familiar figure is three-quarters checked, and a reader
     * quoting "124" should know which quarter is not.
     *
     * THIS FILE'S OWN ARITHMETIC DOES NOT DEPEND ON IT, deliberately: {@see
     * test_the_verdict_coverage_figure_is_derived()} counts NAMING against the booted router and
     * never multiplies anything by 31. The case exists so the asymmetry is visible rather than
     * assumed, and the assertion is deliberately in BOTH directions — **if census 4 gains an
     * accounting assertion this case goes RED. Invert it and delete this note; do not relax it.**
     */
    #[Test]
    public function test_three_censuses_police_their_own_route_count_and_the_fourth_does_not(): void
    {
        $policed = [];

        foreach ($this->censusSources() as $relative => $source) {
            if (preg_match('/assert(Count|Same)\(\s*31\b/', $source) === 1) {
                $policed[] = $relative;
            }
        }

        $this->assertSame([
            'tests/Feature/Security/AdminApiRouteBehaviouralCensus1Test.php',
            'tests/Feature/Security/AdminApiRouteBehaviouralCensus2Test.php',
            'tests/Feature/Security/AdminApiRouteBehaviouralCensus3Test.php',
        ], $policed, 'Which censuses assert their own 31-route count has changed. Three did and '
            . 'census 4 did not, as of 2026-12-01. If census 4 now does, that is an improvement — '
            . 'add it to this list and correct the note on `P04-P7-01`. If one of the three has '
            . 'stopped, its own accounting case has been weakened and that is the thing to fix.');
    }

    /**
     * EVERY DECLARATION REALLY CARRIES THE THREE PRINCIPALS IT CLAIMS.
     *
     * This is what makes {@see VERDICT_OUTSIDE_THE_CENSUSES} a redirection rather than an
     * exemption. A declaration names one case per principal; each must exist on the class it names,
     * and that class must really name the route. Renaming or deleting any of the nine cases reddens
     * this file, so a verdict cannot quietly leave the tree while its declaration still vouches
     * for it.
     */
    #[Test]
    public function test_every_declaration_really_carries_its_three_principals(): void
    {
        foreach (self::VERDICT_OUTSIDE_THE_CENSUSES as $path => $entry) {
            $this->assertTrue(class_exists($entry['class']),
                $path . ' is declared to carry its verdict in ' . $entry['class']
                . ', which does not exist.');

            foreach (['verdict', 'owner', 'tenancy'] as $principal) {
                $this->assertTrue(method_exists($entry['class'], $entry[$principal]),
                    $path . "'s " . $principal . ' principal is declared as '
                    . $entry['class'] . '::' . $entry[$principal] . '(), which does not exist. '
                    . 'Either the case was renamed — re-point this declaration — or the verdict is '
                    . 'gone, in which case this route has none at all and the declaration is now a '
                    . 'false statement about coverage.');
            }

            $source = $this->sourceWithoutComments($entry['file']);
            $stem = (string) preg_replace('#/\{[^}]+\}$#', '', $path);

            $this->assertMatchesRegularExpression(
                '#[\'"/]' . preg_quote($stem, '#') . '(?:[\'"?]|/\'|\\\')#',
                $source,
                $path . ' is declared to be driven by ' . $entry['file'] . ', and that file does '
                . 'not name the route in its code. A declaration that points at a file which never '
                . 'sends the request is the exemption this structure exists to prevent.');
        }
    }

    /* --------------------------------------------------------------------------------------- */

    #[Test]
    public function test_every_admin_api_route_carries_a_census_verdict_or_is_declared(): void
    {
        $sources = $this->censusSources();
        $undeclared = [];

        foreach ($this->livePaths() as $path) {
            if ($this->censusNaming($path, $sources) !== null
                || array_key_exists($path, self::VERDICT_OUTSIDE_THE_CENSUSES)) {
                continue;
            }

            $undeclared[] = $path;
        }

        $this->assertSame([], $undeclared, sprintf(
            "These `api/admin/` routes carry NO three-principal census verdict and are not "
            . "declared:\n  %s\n\n"
            . "`P04-P7-01` asks whether the censuses' verdicts cover the population. A route no "
            . "census reaches has no verdict — which is NOT the same as ungated, and must not be "
            . "recorded as though it were. Either drive it (the pattern is "
            . "`AdminApiRouteBehaviouralCensus1Test`: unpermissioned staff of the owning store, the "
            . "owner as the positive control, a foreign-tenant control) or add it to "
            . "VERDICT_OUTSIDE_THE_CENSUSES, NAMING the three cases that already carry its verdict "
            . "— a declaration there must redirect, never excuse.",
            implode("\n  ", $undeclared)));
    }

    #[Test]
    public function test_nothing_declared_is_actually_covered(): void
    {
        $sources = $this->censusSources();
        $covered = [];

        foreach (array_keys(self::VERDICT_OUTSIDE_THE_CENSUSES) as $path) {
            $naming = $this->censusNaming($path, $sources);

            if ($naming !== null) {
                $covered[] = $path . ' (named by ' . $naming . ')';
            }
        }

        $this->assertSame([], $covered, "These paths are declared to carry their verdict OUTSIDE "
            . "the censuses and a census now names them. Remove each one — the list is only honest "
            . "while it shrinks:\n  " . implode("\n  ", $covered));
    }

    #[Test]
    public function test_nothing_declared_has_stopped_being_a_route(): void
    {
        $gone = array_values(array_diff(
            array_keys(self::VERDICT_OUTSIDE_THE_CENSUSES), $this->livePaths()));

        $this->assertSame([], $gone, 'These paths are declared here and are no longer '
            . '`api/admin/` routes at all, so the list is vouching for something that does not '
            . 'exist: ' . implode(', ', $gone) . '. Remove them.');
    }

    /** Every declaration carries a reason, so the list cannot grow by silent append. */
    #[Test]
    public function test_every_declaration_states_its_reason(): void
    {
        $this->assertNotSame([], self::VERDICT_OUTSIDE_THE_CENSUSES,
            'The declared list is empty. If every route is now census-covered that is good news — '
            . 'delete this case with it rather than leaving an assertion that asserts nothing.');

        foreach (self::VERDICT_OUTSIDE_THE_CENSUSES as $path => $entry) {
            $this->assertMatchesRegularExpression('/\b20\d\d-\d\d-\d\d\b/', $entry['reason'],
                $path . "'s declaration carries no date, so nobody can tell how old it is: "
                . $entry['reason']);

            $this->assertGreaterThan(80, strlen($entry['reason']),
                $path . "'s declaration gives no reason worth reading: " . $entry['reason']);
        }
    }

    /**
     * THE STATEMENT THE ROW ASKS FOR, DERIVED RATHER THAN TYPED.
     *
     * `assertSame` on both halves, so the declared list is exactly the residual: a route that stops
     * carrying a verdict without being declared reddens the case above, and a stale declaration
     * reddens the two before it.
     */
    #[Test]
    public function test_the_verdict_coverage_figure_is_derived(): void
    {
        $live = $this->livePaths();
        $sources = $this->censusSources();

        $withVerdict = count(array_filter(
            $live,
            fn (string $p): bool => $this->censusNaming($p, $sources) !== null
        ));

        $this->assertSame(
            count($live) - $withVerdict,
            count(self::VERDICT_OUTSIDE_THE_CENSUSES),
            sprintf(
                'Verdict coverage moved: %d of %d `api/admin/` paths are named by a three-principal '
                . 'behavioural census, so %d are not, and the declared list holds %d. The two must '
                . 'agree exactly.',
                $withVerdict, count($live), count($live) - $withVerdict,
                count(self::VERDICT_OUTSIDE_THE_CENSUSES)));
    }

    /**
     * AND THIS GATE IS STRICTLY STRONGER THAN THE ONE BESIDE IT, WHICH IS WHY BOTH EXIST.
     *
     * Every path the weaker gate declares undriven must also be undriven here — a path nothing
     * names at all certainly carries no census verdict. The converse does not hold, and that
     * asymmetry IS the residual this file reports. Asserting the relation keeps the two files from
     * drifting into two unrelated measurements, which is how `P04-P7-01` came to carry two
     * contradictory coverage figures on the same day.
     */
    #[Test]
    public function test_this_gate_subsumes_the_weaker_named_by_some_test_gate(): void
    {
        $weaker = new \ReflectionClass(AdminApiRouteCoverageGateTest::class);
        $undriven = $weaker->getConstant('UNDRIVEN');

        $this->assertIsArray($undriven,
            'AdminApiRouteCoverageGateTest::UNDRIVEN is not readable, so the relation between the '
            . 'two gates cannot be asserted and they may have drifted apart.');

        $missing = array_values(array_diff(
            $undriven, array_keys(self::VERDICT_OUTSIDE_THE_CENSUSES)));

        $this->assertSame([], $missing, 'These paths are declared driven by NOTHING in the weaker '
            . 'gate, yet are not declared here as carrying no census verdict: '
            . implode(', ', $missing) . '. A path nothing names cannot carry a three-principal '
            . 'verdict, so this gate must declare at least what that one does.');
    }
}
