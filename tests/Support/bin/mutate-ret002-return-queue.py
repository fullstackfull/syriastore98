#!/usr/bin/env python3
"""
BITE ROSTER FOR `RET-002`'s RETURNS WORKLIST (2026-12-06).

`RET-002` shipped the door that records one returned line's condition and the gate all three restock
doors consult. The worklist had no surface: the only control that posts to that door lived on the
refund-request detail screen, so examining returned goods was reachable only through a refund
REQUEST, and the order list's return filter narrows on `return_status = 1` alone, so an APPROVED
return cannot be reached from it at all. This roster is the revert half of the slice that closed it.

    python3 tests/Support/bin/mutate-ret002-return-queue.py --check   # anchors and filters only
    python3 tests/Support/bin/mutate-ret002-return-queue.py           # the real runs

WHY IT EXISTS. Both suites were green on their first full run, which in this repository is the shape
a test that passes for the wrong reason takes. The project rule is stricter than the vendored TDD
skill's: after the fix, REVERT it and confirm the test goes red. Doing that once by hand proves
nothing a month from now, so each revert is a row here.

WHAT IT CANNOT MEASURE, stated rather than left to be discovered. Three things:

  * **CONTRAST AND WHETHER THE ARABIC READS LIKE ARABIC.** A human and a contrast harness
    respectively; this project records that a quick colour probe is NOT the instrument.
  * **THE COST OF THE READ.** `forStore()` pages over orders and then batches one inspection query
    per page; collapsing that into a query per order would answer identically and only be slower,
    and SQLite will not notice. The service's own header carries the reasoning instead.
  * **WHETHER A MERCHANT FINDS THE SCREEN.** The sidebar entry is asserted statically by
    `Ret002ReturnInspectionQueueTest`, which is the only instrument there is for a menu the test
    suite never renders.
"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from mutate import Mutation, main  # noqa: E402

READER = 'app/Support/Orders/ReturnInspectionQueue.php'
INSPECTION = 'app/Services/ReturnInspection.php'
WEB = 'app/Http/Controllers/OrderReturnQueueController.php'
MENU = 'app/Listeners/CompanyMenuListener.php'
VIEW = 'resources/views/order/return-queue.blade.php'
AR = 'resources/lang/ar.json'

T_QUEUE = 'tests/Feature/Commerce/Ret002ReturnInspectionQueueTest.php'
T_SCREEN = 'tests/Feature/Commerce/Ret002ReturnQueueScreenTest.php'

MUTATIONS = [
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # TENANCY. `Order` carries no `StoreScope` and is in no `scoped_models` list, and
    # `order_return_inspections` has a model that is NOT `Cachable` and NOT scoped either — so
    # every predicate below IS the control, not a belt beside a brace.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name="the worklist read loses its store predicate, so every tenant's returns are listed",
        path=READER,
        old="            $query = Order::query()\n"
            "                ->where('store_id', $store)\n"
            "                ->whereIn('return_status', $state === null ? self::STATES : [$state]);",
        new="            $query = Order::query()\n"
            "                ->whereIn('return_status', $state === null ? self::STATES : [$state]);",
        test_file=T_QUEUE,
        filter='test_one_stores_return_is_present_for_its_owner_and_absent_for_the_other',
    ),
    Mutation(
        name="the batch verdict reader loses its store predicate, so another store's verdict is "
             "read onto this store's line and goods go back on sale on somebody else's say-so",
        path=INSPECTION,
        old="                ->where('store_id', (int) $storeId)\n"
            "                ->whereIn('order_id', array_values($ids))",
        new="                ->whereIn('order_id', array_values($ids))",
        test_file=T_QUEUE,
        filter='test_a_verdict_filed_under_another_store_is_not_read_onto_this_stores_line',
    ),
    Mutation(
        name='the handler takes its store from the request instead of the operator selection, which '
             'is not a tenant check at all — it only compares the caller\'s own two values',
        path=WEB,
        old='        $storeId = OperatorStoreSelection::reportStoreId();',
        new='        $storeId = (int) request()->query(\'store_id\', OperatorStoreSelection::reportStoreId());',
        test_file=T_QUEUE,
        filter='test_a_store_id_in_the_query_string_is_read_by_nothing',
    ),
    Mutation(
        name='an operator who has chosen nothing is shown store 1 — an ordinary merchant\'s tenant '
             '— instead of being refused (GAP-223(b))',
        path=WEB,
        old='        if ($storeId <= 0) {',
        new='        if (false) {',
        test_file=T_QUEUE,
        filter='test_the_operator_who_has_chosen_nothing_is_refused_and_never_shown_store_ones_returns',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # AUTHORIZATION. `permissions_as_gates => false`, so `@can()`/`$user->can()` are always false
    # for a PERMISSION; there is no super-admin bypass, and `isAbleTo()` is store-blind.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the permission check goes, so any signed-in staff member works the worklist',
        path=WEB,
        old='        if (! $this->permits($user, $storeId)) {',
        new='        if (false) {',
        test_file=T_QUEUE,
        filter='test_a_staff_member_holding_nothing_is_refused',
    ),
    Mutation(
        name='the gate becomes store-blind (`isAbleTo` unions every role with no store predicate), '
             'so a grant in store B works store A\'s returns',
        path=WEB,
        old="        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);",
        new="        return $user->isAbleTo(self::PERMISSION);",
        test_file=T_QUEUE,
        filter='test_a_grant_in_another_store_does_not_work_this_stores_returns',
    ),
    Mutation(
        name='the screen grows a tenant-root limb the inspection door does not have, so a roleless '
             'merchant is offered a control on every line and every press is refused (`P4-F033`)',
        path=WEB,
        old="        return MerchantPermissions::allows($user, self::PERMISSION, $storeId);",
        new="        return $user->creatorId() === $user->id\n"
            "            || MerchantPermissions::allows($user, self::PERMISSION, $storeId);",
        test_file=T_QUEUE,
        filter='test_a_tenant_root_holding_no_role_is_refused_because_the_door_would_refuse_them',
    ),
    Mutation(
        name='the class check goes, so a Customer carrying `type = super admin` reaches a Laratrust '
             'call that is a FATAL on a non-subject (GAP-307\'s shape)',
        path=WEB,
        old='        if (! $user instanceof User) {',
        new='        if ($user === null) {',
        test_file=T_QUEUE,
        filter='test_a_customer_session_does_not_reach_the_queue',
    ),
    Mutation(
        name='the permission service stops admitting the platform operator, so the one principal '
             'who may read every store is locked out of the worklist',
        path='app/Services/MerchantPermissions.php',
        old='        if (UserPolicy::isOperator($user)) {',
        new='        if (false) {',
        test_file=T_QUEUE,
        filter='test_the_operators_admission_comes_from_the_permission_service_and_is_asserted_here',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # WHAT THE WORKLIST SAYS. Each of these is a sentence a merchant acts on.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='a cancelled return enters the worklist, putting work in front of a merchant that does '
             'not exist — the goods were never sent back',
        path=READER,
        old='    public const STATES = [self::RETURN_REQUESTED, self::RETURN_APPROVED];',
        new='    public const STATES = [self::RETURN_REQUESTED, self::RETURN_APPROVED, 3];',
        test_file=T_QUEUE,
        filter='test_the_state_filter_narrows_a_cancelled_return_is_never_listed_and_an_unknown_state_is_ignored',
    ),
    Mutation(
        name='an unrecognised `ss_return_state` is taken at face value instead of dropped, so a '
             'stale bookmark empties the worklist and says the merchant has nothing to do',
        path=READER,
        old='            if (is_numeric($askedState) && (int) $askedState === $candidate) {\n'
            '                $state = $candidate;\n'
            '            }',
        new='            $state = is_numeric($askedState) ? (int) $askedState : $state;\n'
            '            unset($candidate);',
        test_file=T_QUEUE,
        filter='test_the_state_filter_narrows_a_cancelled_return_is_never_listed_and_an_unknown_state_is_ignored',
    ),
    Mutation(
        name='the variant is collapsed to 0 when the verdict is looked up, so one verdict covers '
             'both variants of a product and the merchant reads "damaged" while the goods sell',
        path=READER,
        old="            $verdict = $recorded[$productId . ':' . $variantId] ?? null;",
        new="            $verdict = $recorded[$productId . ':0'] ?? null;",
        test_file=T_QUEUE,
        filter='test_each_line_carries_the_condition_recorded_for_it_and_the_variant_is_not_collapsed',
    ),
    Mutation(
        name='an unreadable `product_json` is reported as an order with nothing to inspect — a '
             'positive answer to a question that could not be asked, while the restock gate will '
             'still be asked about those lines',
        path=READER,
        old="        if (! is_array($decoded) && trim($raw) !== '') {\n            return null;\n        }",
        new='        /* mutation */',
        test_file=T_QUEUE,
        filter='test_an_order_whose_lines_cannot_be_read_is_not_reported_as_nothing_to_inspect',
    ),
    Mutation(
        name='the store policy is not read, so the screen cannot say whether an uninspected line is '
             'stock being held or merely unrecorded — two different pieces of news',
        path=READER,
        old="        $empty['inspection_required'] = RefundPolicy::allows(RefundPolicy::REQUIRE_INSPECTION, $store);",
        new="        $empty['inspection_required'] = false;",
        test_file=T_QUEUE,
        filter='test_the_screen_states_whether_this_store_holds_an_uninspected_line_out_of_stock',
    ),
    Mutation(
        name='an absent table reads as an empty worklist — "you have nothing to inspect" — instead '
             'of a stated absence',
        path=READER,
        old="        if ($store === false || $store <= 0 || ! $empty['available']) {",
        new='        if ($store === false || $store <= 0) {',
        test_file=T_QUEUE,
        filter='test_the_screen_states_the_absence_when_the_table_is_not_installed',
    ),
    Mutation(
        name='the awaiting tally counts every line rather than the uninspected ones, so a merchant '
             'who has finished an order still sees work on it',
        path=READER,
        old="                if ($line['condition'] === self::LINE_AWAITING) {",
        new='                if (true) {',
        test_file=T_QUEUE,
        filter='test_two_returned_lines_on_one_order_are_two_items_of_work',
    ),
    Mutation(
        name='the pager ignores the page it was asked for, so the second page repeats the first and '
             'the oldest returns are unreachable',
        path=READER,
        old='            $orders = $query->orderByDesc(\'id\')\n                ->forPage($page, $perPage)',
        new='            $orders = $query->orderByDesc(\'id\')\n                ->forPage(1, $perPage)',
        test_file=T_QUEUE,
        filter='test_the_second_page_carries_the_rest_and_the_filter_travels_with_it',
    ),

    # ═════════════════════════════════════════════════════════════════════════════════════════════
    # THE SCREEN. Rendered in both languages with `APP_DEBUG` off; a source assertion cannot see
    # any of these.
    # ═════════════════════════════════════════════════════════════════════════════════════════════
    Mutation(
        name='the view is written in the `<x-*-layout>` slot shape, which renders perfect chrome, '
             'HTTP 200 and an EMPTY content area — invisible to a status assertion',
        path=VIEW,
        old="@extends('layouts.app')",
        new='{{-- mutation --}}',
        test_file=T_SCREEN,
        filter='test_the_worklist_renders_with_its_returned_lines_in_both_directions',
    ),
    Mutation(
        name='a physical direction enters the markup, so the table header is correct in English and '
             'wrong in Arabic',
        path=VIEW,
        old='<table class="table ss-table">',
        new='<table class="table ss-table text-left">',
        test_file=T_SCREEN,
        filter='test_the_view_names_no_physical_direction',
    ),
    Mutation(
        name='the per-line control posts to a writer of its own instead of the door that already '
             'exists, which would have to re-earn the policy, the vocabulary and the audit entry',
        path=VIEW,
        old="                fetch('{{ route('order.return.inspection') }}', {",
        new="                fetch('{{ route('order.return.queue') }}', {",
        test_file=T_SCREEN,
        filter='test_the_worklist_renders_with_its_returned_lines_in_both_directions',
    ),
    Mutation(
        name='the verdicts offered are hand-written rather than read from the door\'s own '
             'vocabulary, so the screen can offer a value the door refuses',
        path=VIEW,
        old='                                                    @foreach (array_keys($ssInspection::VERDICTS) as $ssVerdict)',
        new="                                                    @foreach (['resellable', 'damaged'] as $ssVerdict)",
        test_file=T_SCREEN,
        filter='test_the_worklist_renders_with_its_returned_lines_in_both_directions',
    ),
    Mutation(
        name='the script authors its own refusal sentence instead of showing the door\'s, so two '
             'screens start describing the same refusal differently',
        path=VIEW,
        old='                    if (authored) {\n'
            '                        show_toastr(\'{{ __(\'Error\') }}\', result.payload.message, \'error\');',
        new='                    if (authored) {\n'
            '                        show_toastr(\'{{ __(\'Error\') }}\', \'That item is not on this order.\', \'error\');',
        test_file=T_SCREEN,
        filter='test_the_script_shows_the_doors_own_sentence_rather_than_one_of_its_own',
    ),
    Mutation(
        name='a bare English literal enters the script, which renders inside an Arabic page with no '
             'error — and only once something has already gone wrong, when nobody is looking',
        path=VIEW,
        old="                        show_toastr('{{ __('Error') }}', '{{ __('Something went wrong. Please try again.') }}', 'error');\n"
            '                    }\n'
            '                }).catch(function () {',
        new="                        show_toastr('{{ __('Error') }}', 'Something went wrong. Please try again.', 'error');\n"
            '                    }\n'
            '                }).catch(function () {',
        test_file=T_SCREEN,
        filter='test_the_script_block_echoes_no_bare_english_literal_either',
    ),
    Mutation(
        name='the two empty states collapse into one sentence, so a filtered worklist and a '
             'merchant who has never had a return read identically — which is how a merchant '
             'concludes the feature is broken',
        path=VIEW,
        old="                @if ($ssAskedState !== '')\n"
            "                    <p class=\"ss-muted\">\n"
            "                        {{ __('No order of yours is in that return state. Clear the filter to see them all.') }}\n"
            "                    </p>\n"
            "                @else",
        new="                @if (false)\n"
            "                    <p class=\"ss-muted\">\n"
            "                        {{ __('No order of yours is in that return state. Clear the filter to see them all.') }}\n"
            "                    </p>\n"
            "                @else",
        test_file=T_SCREEN,
        filter='test_the_empty_worklist_says_which_emptiness_it_is',
    ),
    Mutation(
        name='the absent-table notice goes, so an installation without the feature shows an empty '
             'worklist and a confident lie',
        path=VIEW,
        old="        @if (! $ssQueue['available'])",
        new='        @if (false)',
        test_file=T_SCREEN,
        filter='test_the_screen_states_the_absence_when_the_table_is_not_installed',
    ),
    Mutation(
        name='the Arabic entry for the filter label goes, so the Arabic page renders perfectly, in '
             'the right direction, in English — the quietest failure this screen can have',
        path=AR,
        old='"Return state": "حالة الإرجاع",',
        new='',
        test_file=T_SCREEN,
        filter='test_the_arabic_page_is_in_arabic_and_not_the_english_fallback',
    ),
    Mutation(
        name='the sidebar entry is re-parented to a section that does not exist, so the screen is '
             'built, gated, tested and unreachable',
        path=MENU,
        old="            'name' => 'order-return-queue',\n            'parent' => 'orders',",
        new="            'name' => 'order-return-queue',\n            'parent' => 'no-such-section',",
        test_file=T_QUEUE,
        filter='test_the_queue_route_and_its_sidebar_entry_arrive_together',
    ),
    Mutation(
        name='the sidebar entry carries the REFUND permission instead of the one the door checks, '
             'so a holder of that permission alone is offered a screen whose every press is refused',
        path=MENU,
        old="            'route' => 'order.return.queue',\n"
            "            'module' => $module,\n"
            "            'permission' => 'Manage Order'",
        new="            'route' => 'order.return.queue',\n"
            "            'module' => $module,\n"
            "            'permission' => 'Manage Order Refund Request'",
        test_file=T_QUEUE,
        filter='test_the_queue_route_and_its_sidebar_entry_arrive_together',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
