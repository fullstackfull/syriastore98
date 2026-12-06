#!/usr/bin/env python3
"""
`CHAN-004` / `P04-CH-01` obligation 4 -- is the external-order importer load-bearing in every limb?

The implementation went green on its first run, which this project treats as a reason for suspicion
rather than for confidence: a test that passes for the wrong reason is the failure mode that has
actually bitten here. These mutations put each wrong implementation in and require the suite to say
so.

  M1   the resume check removed, so a CLAIMED-but-unlinked import is reported as already imported.
       That is the defect that would lock a held order out for ever: one unresolvable line and the
       shopper's paid order can never be created.
  M2   the no-partial-order guard removed, so an order is written with its unmatched lines simply
       dropped. A financially wrong order that ships -- the worst of the three options the
       exception table's header enumerates.
  M3   the `store_id` predicate dropped from the product read. The S19 stock-drain shape on a money
       path: a line matched to a foreign product decrements somebody else's stock.
  M4   the `store_id` predicate dropped from the channel's own product mapping read. The same
       defect one link further down the match chain, and the one a reader is least likely to check.
  M5   the channel-mapping lookup keyed on the channel CODE as a table name rather than on the
       declared `PRODUCT_MAPPINGS` entry -- the "obvious simplification" that makes a table name
       out of caller-adjacent data. Expected to be CAUGHT by the mapping case, because no table is
       named after the fixture's code.
  M6   `payment_status` stamped `Paid`, which is the channel's own assertion presented as this
       platform's observation.
  M7   the channel's CLAIMED total stored instead of the computed one.
  M8   the `track_stock` gate removed, so a store with stock management off has its 0 driven
       negative by an order nobody counts stock for.
  M9   the not-ready refusal removed at the inbound door -- obligation 5's isolation, which matters
       more here than outbound because an import writes ORDERS.
  M10  `Order::SOURCE_STOREFRONT` stamped instead of `SOURCE_CHANNEL`: a confident false provenance
       in the one column built to answer "which path created this order".
  M11  the fetcher reading an unusable provider answer as an EMPTY one, so a broken integration
       reads to the merchant as "you have no orders" -- the silent failure the obligation forbids.
  M12  the inbound capability check removed, which in this container means a fetch would really
       dial a provider. Caught by the FEATURE file's premise case, which is the one that keeps the
       egress claim honest.
  M13  F206's catalogue-write clause removed from the fetch door, so the platform operator can
       create orders in a merchant's store.
  M14  F206's clause removed from the resolve door.
  M15  the operator refusal moved onto the READ as well, which is the wrong fix for M13/M14: it
       satisfies them and breaks the clause F206 preserves in the same sentence.

All fifteen are expected to be CAUGHT.

THREE OF THEM SURVIVED ON THE FIRST RUN AND THE TESTS WERE WRONG, NOT THE MUTATIONS -- which is the
whole reason this roster exists, and the three are worth reading because each passed for a DIFFERENT
wrong reason:

  M3 survived because every link of the match chain is already store-scoped, so the final product
     read looked like defence in depth with no case behind it. It is not: a RESOLUTION is durable,
     and a product that moves stores afterwards leaves a stored id pointing at a row this store no
     longer owns. `test_a_resolution_whose_product_has_since_moved_stores_is_not_matched` is that.
  M4 survived because `productFor()`'s predicate refused the foreign product anyway -- the two
     checks MASKED EACH OTHER, so neither was individually load-bearing. The shape that tells them
     apart is store B's mapping row naming store A's OWN product, which lets store B choose what
     store A's line becomes without any foreign row being returned.
  M5 survived because for `shopify` the derived names are EXACTLY the right two, so the shopify case
     cannot distinguish the implementations at all. `woocommerce`'s column is spelt `woocomerce_id`
     and its table is not, so only a WooCommerce case can.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

IMPORTER = 'app/Support/Channels/ChannelOrderImporter.php'
FETCHER = 'app/Support/Channels/ChannelOrderFetcher.php'
CTRL = 'app/Http/Controllers/MerchantChannelController.php'
UNIT = 'tests/Unit/Commerce/ChannelOrderImportTest.php'
FEAT = 'tests/Feature/Commerce/MerchantChannelImportScreenTest.php'

F206_FETCH = """        if (\\App\\Services\\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \\App\\Services\\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $result = $this->fetcher->fetch($storeId, $channelId);"""

F206_RESOLVE = """        if (\\App\\Services\\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \\App\\Services\\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $lineId = $this->asId($request->input('exception_id'));"""

MUTATIONS = [
    Mutation(
        name='M1 the resume check removed: a claimed-but-unlinked import reads as already imported',
        path=IMPORTER,
        old="""            if ($link !== null && $link['local_id'] !== null) {
                return [
                    'outcome' => self::ALREADY_IMPORTED,""",
        new="""            if ($link !== null) {
                return [
                    'outcome' => self::ALREADY_IMPORTED,""",
        test_file=UNIT,
        filter='test_once_the_merchant_answers_the_held_order_is_created_on_a_second_import',
    ),
    Mutation(
        name='M2 the no-partial-order guard removed: unmatched lines are dropped and the order ships',
        path=IMPORTER,
        old="""        if ($unmatched > 0) {""",
        new="""        if (false) {""",
        test_file=UNIT,
        filter='test_a_line_this_store_cannot_match_holds_the_whole_order_and_is_surfaced',
    ),
    Mutation(
        name='M3 the store_id predicate dropped from the product read',
        path=IMPORTER,
        old="""        return Product::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->whereKey($productId)
            ->first();""",
        new="""        return Product::withoutGlobalScopes()
            ->whereKey($productId)
            ->first();""",
        test_file=UNIT,
        filter='test_a_resolution_whose_product_has_since_moved_stores_is_not_matched',
    ),
    Mutation(
        name='M4 the store_id predicate dropped from the channel product mapping read',
        path=IMPORTER,
        old="""        $id = $this->db->table($mapping['table'])
            ->where('store_id', $storeId)
            ->where('module', 'product')""",
        new="""        $id = $this->db->table($mapping['table'])
            ->where('module', 'product')""",
        test_file=UNIT,
        filter='test_another_stores_mapping_row_cannot_point_at_this_stores_product',
    ),
    Mutation(
        name='M5 the mapping table named from the channel code rather than from the declared map',
        path=IMPORTER,
        old="""        $mapping = self::PRODUCT_MAPPINGS[$code] ?? null;""",
        new="""        $mapping = ['table' => $code . '_conections', 'column' => $code . '_id'];""",
        test_file=UNIT,
        filter='test_the_woocommerce_mapping_is_read_by_its_own_declared_column_name',
    ),
    Mutation(
        name='M6 payment_status stamped Paid on the channel\'s own say-so',
        path=IMPORTER,
        old="""            'payment_status' => 'Unpaid',""",
        new="""            'payment_status' => 'Paid',""",
        test_file=UNIT,
        filter='test_an_external_order_becomes_a_real_order_with_the_channel_recorded_on_it',
    ),
    Mutation(
        name='M7 the channel\'s claimed total stored instead of the computed one',
        path=IMPORTER,
        old="""            'final_price' => $reconciliation['expected'],""",
        new="""            'final_price' => $payload->claimedTotal() ?? $reconciliation['expected'],""",
        test_file=UNIT,
        filter='test_a_claimed_total_that_disagrees_with_the_lines_is_not_the_figure_stored',
    ),
    Mutation(
        name='M8 the track_stock gate removed, so an unmaintained figure is driven negative',
        path=IMPORTER,
        old="""            if ($line['track_stock'] !== 1) {""",
        new="""            if (false) {""",
        test_file=UNIT,
        filter='test_an_untracked_products_stock_is_left_alone',
    ),
    Mutation(
        name='M9 obligation 5 removed at the inbound door: an unready channel writes orders',
        path=IMPORTER,
        old="""        if (! (bool) $channel['is_enabled'] || ! (bool) $channel['is_ready']) {
            /*
             * OBLIGATION 5 AT THE INBOUND DOOR.""",
        new="""        if (false) {
            /*
             * OBLIGATION 5 AT THE INBOUND DOOR.""",
        test_file=UNIT,
        filter='test_a_channel_that_is_not_ready_imports_nothing',
    ),
    Mutation(
        name='M10 SOURCE_STOREFRONT stamped instead of SOURCE_CHANNEL',
        path=IMPORTER,
        old="""            'order_source' => Order::SOURCE_CHANNEL,""",
        new="""            'order_source' => Order::SOURCE_STOREFRONT,""",
        test_file=UNIT,
        filter='test_an_external_order_becomes_a_real_order_with_the_channel_recorded_on_it',
    ),
    Mutation(
        name='M11 an unusable provider answer read as an empty one',
        path=FETCHER,
        old="""        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }""",
        new="""        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }""",
        test_file=UNIT,
        filter='test_a_channel_that_does_not_answer_is_a_failure_and_an_empty_channel_is_not',
    ),
    Mutation(
        name='M12 the inbound capability check removed, so a fetch would dial a provider',
        path=FETCHER,
        old="""        if ((self::INBOUND_CAPABILITY[$code] ?? null) === null) {""",
        new="""        if (false) {""",
        test_file=FEAT,
        filter='test_premise_no_fetch_this_file_drives_can_reach_a_transport',
    ),
    Mutation(
        name='M13 F206 removed from the fetch door: the operator creates orders in a merchant store',
        path=CTRL,
        old=F206_FETCH,
        new=F206_FETCH.replace(
            """        if (\\App\\Services\\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \\App\\Services\\OperatorCatalogueWrite::message());
        }

""",
            '',
        ),
        test_file=FEAT,
        filter='test_the_operator_may_read_the_import_screen_and_may_not_import_or_resolve',
    ),
    Mutation(
        name='M14 F206 removed from the resolve door',
        path=CTRL,
        old=F206_RESOLVE,
        new=F206_RESOLVE.replace(
            """        if (\\App\\Services\\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \\App\\Services\\OperatorCatalogueWrite::message());
        }

""",
            '',
        ),
        test_file=FEAT,
        filter='test_the_operator_may_read_the_import_screen_and_may_not_import_or_resolve',
    ),
    Mutation(
        name='M15 the operator refusal applied to the READ as well, which F206 preserves',
        path=CTRL,
        old="""    public function imports(Request $request, $channel)
    {
        $storeId = $this->admittedStore();""",
        new="""    public function imports(Request $request, $channel)
    {
        if (\\App\\Services\\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \\App\\Services\\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();""",
        test_file=FEAT,
        filter='test_the_operator_may_read_the_import_screen_and_may_not_import_or_resolve',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
