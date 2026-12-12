<?php

namespace App\Http\Controllers;

use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelImportExceptions;
use App\Support\Channels\ChannelOrderFetcher;
use App\Support\Channels\ChannelSyncLedger;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ChannelSyncRunner;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` — THE MERCHANT'S OWN CHANNEL SCREENS.
 * =================================================================================================
 *
 * §04-G's five obligations were built as engines and verified by 102 tests. What they did not have
 * is a reader. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-CH-01` row states the residual in
 * its own words:
 *
 *     *"WHAT IS STILL GENUINELY ABSENT, and it is a phase boundary rather than a credential: there
 *     is no merchant-facing surface for any of this — no screen to set a per-channel price,
 *     publication or visibility, and none to read the import ledger."*
 *
 * Measured before this controller existed: a census of `app/` for the five engine class names
 * returned two vendored inbound product controllers and one console command. No route named a
 * channel; no view did. So a merchant's own switches — which products a channel may sell, at what
 * price, whether an integration is trusted to publish at all, and who owns the data when it writes
 * back — were all settable only from a test.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CONTROLLER DOES *NOT* DO, AND WHY EACH ABSENCE IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * NO CONFLICT REPORT. `ChannelOrderConflicts` is not reachable from here and must not become
 * reachable. Its own header and the traceability row both carry the prohibition: `zid_orders.store_id`
 * is **Zid's own store identifier**, `zid_stores` links it to a Delivery Syria merchant rather than
 * to a tenant, and *"there is no column to write an ownership predicate against"*. The row states
 * the consequence as a standing constraint on later work — *"a conflict report built on
 * `ChannelOrderConflicts` must be operator-only too, and MUST NOT become a merchant report without
 * a column that ties a Zid store to a tenant"* (`J294`). Adding that column is the prerequisite.
 *
 * NO OUTBOUND PUSH BUTTON. `ChannelOutboundSync::push()` exists and nothing calls it, by choice:
 * who triggers a push (`J292`) and the retry policy for a half-sent one (`J291`) are owner
 * decisions. A button here would answer both by implication.
 *
 * NO CHANNEL ORDER LIST. Same missing column as the conflict report — `J294`.
 *
 * NO `code` EDIT. `ChannelCatalogue::setChannelState()` refuses it: the code is the key an
 * integration looks the channel up by, so renaming it would orphan the rules the integration writes.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANT COMES FROM `MerchantChannelAccess` AND FROM NOWHERE ELSE
 * -------------------------------------------------------------------------------------------------
 *
 * Not from `$request->store_id` (CLAUDE.md: four defects), and not from `getCurrentStore()`, whose
 * column this codebase calls *"the MUTABLE, ATTACKER-WRITABLE switch pointer"*. That resolver's own
 * docblock carries the argument; this controller's job is to call it once per request and pass the
 * answer down. Every engine then predicates on it, which is why `sales_channels` and
 * `channel_product_rules` not being in `config/tenancy.php`'s `scoped_models` costs nothing here:
 * nothing in this file relies on a global scope, and `null_tenant => 'open'` cannot help or harm it.
 *
 * THE ROUTE PARAMETER IS TAKEN AS A METHOD ARGUMENT, NOT OFF THE REQUEST. The skill records that
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->channel` would resolve to a
 * POSTED body key when both are present — a guard authorising one row while the handler mutates
 * another. `$channel` below is the route's, and a body key cannot reach it.
 *
 * THE GATE IS A REDIRECT, NOT AN `abort()`. CLAUDE.md records twice that a handler-level check
 * behind an `abort()`ing middleware is invisible to an HTTP test; a redirect keeps this clause
 * reachable and `MerchantChannelScreenTest::test_the_handler_itself_refuses_a_shopper` drives it by
 * calling the method. The flash sentence is this feature's own, because the platform guard's
 * `Permission denied` and `PlanModuleCheck`'s are the same bytes after translation and would name
 * no middleware.
 */
class MerchantChannelController extends Controller
{
    public function __construct(
        private readonly MerchantChannelAccess $access,
        private readonly ChannelCatalogue $catalogue,
        private readonly ExternalOrderImport $imports,
        private readonly ChannelSyncLedger $syncStates,
        private readonly ChannelSyncRunner $syncRunner,
        private readonly ChannelImportExceptions $importExceptions,
        private readonly ChannelOrderFetcher $fetcher
    ) {
    }

    /**
     * The channel list: both switches, the authority, the rule count, and the import ledger.
     */
    public function index(Request $request)
    {
        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        if (! $this->catalogue->available()) {
            return view('channels.unavailable');
        }

        $channels = $this->catalogue->channelsForStore($storeId);

        foreach ($channels as $i => $channel) {
            $channels[$i]['rule_count'] = count(
                $this->catalogue->rulesForChannel($storeId, (int) $channel['id'])
            );

            /*
             * OBLIGATION 2's STATE, PER CHANNEL. Three figures rather than one "healthy" flag: a
             * channel with 40 synced and 2 failed is a different thing from one with 0 and 42, and
             * a single badge would have to choose which of them to lie about.
             */
            $channels[$i]['sync'] = $this->syncStates->summaryForChannel($storeId, (int) $channel['id']);
        }

        return view('channels.index', [
            'channels' => $channels,
            'imports' => $this->imports->importsForStore($storeId),
            'authorities' => ChannelDataOwnership::AUTHORITIES,
            'publicationStates' => ChannelCatalogue::PUBLICATION_STATES,
            'syncAvailable' => $this->syncStates->available(),
        ]);
    }

    /**
     * Register a channel for this store.
     *
     * `code` and `name` are the merchant's; `store_id` in the body is ignored, which
     * `test_a_merchant_registers_a_channel_against_their_own_store` posts and asserts. `is_ready`
     * is NOT accepted at creation either — obligation 5 is that an integration publishes nothing
     * until somebody records that it works, and `registerChannel()` defaults it false.
     */
    public function store(Request $request)
    {
        /*
         * OWNER DECISION F206, AT THE DOOR RATHER THAN IN THE RESOLVER. *"The platform operator
         * can read merchant catalogues and diagnose their problems, but cannot edit merchants'
         * products, their prices, their stock or their variants, nor delete them, except by
         * explicit and specific delegation."*
         *
         * THIS HANDLER IS A CATALOGUE WRITE IN F206'S SENSE even though it touches no `products`
         * row: `saveRule()` writes `price_override`, and `update()` writes `catalogue_authority`,
         * which decides who may overwrite the merchant's price and stock. `ProductController`
         * asks the identical question nine lines into `update()`; this is the tenth catalogue
         * writer and was the only ungoverned one.
         *
         * WHY HERE AND NOT IN `MerchantChannelAccess`. Removing the operator from the resolver
         * would also remove the READ that F206 preserves in the same sentence, and would
         * reintroduce the operator lockout that the operator-first ordering exists to avoid. The
         * read/write split IS the decision, so it belongs per door -- which is what
         * `OperatorCatalogueWrite`'s own docblock argues for.
         *
         * NOTHING WAS RED BEFORE THIS, and that is the part worth carrying: the service has no
         * source census of "every catalogue writer calls me", so a new writer that omits it is
         * invisible to the whole suite. `MerchantChannelScreenTest` now drives the read and the
         * three writes in one case, so the split cannot silently collapse in either direction.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $request->validate([
            'code' => 'required|string|max:64',
            'name' => 'required|string|max:191',
        ]);

        $id = $this->catalogue->registerChannel($storeId, [
            'code' => (string) $request->input('code'),
            'name' => (string) $request->input('name'),
        ]);

        if ($id === null) {
            return redirect()->route('merchant.channels')->with(
                'error',
                __('That channel code is already in use for this store, or the channel tables are not installed.')
            );
        }

        return redirect()->route('merchant.channels')->with(
            'success',
            __('The sales channel was added. It publishes nothing until you mark it ready.')
        );
    }

    /**
     * The two switches, the display name, the default publication, and the data authority.
     *
     * TWO ENGINE DOORS BEHIND ONE FORM, and the separation is kept on purpose:
     * `setChannelState()` writes the merchant's switches, `setCatalogueAuthority()` writes who owns
     * the data. `ChannelCatalogue` separates them because *"who may overwrite a merchant's price is
     * a decision, not a field on a form, and a door of its own is a door a reviewer can find"*, and
     * the authority door is called ONLY when the field was actually submitted — so a form that does
     * not carry it cannot silently reset a decision to a default.
     */
    public function update(Request $request, $channel)
    {
        /*
         * OWNER DECISION F206, AT THE DOOR RATHER THAN IN THE RESOLVER. *"The platform operator
         * can read merchant catalogues and diagnose their problems, but cannot edit merchants'
         * products, their prices, their stock or their variants, nor delete them, except by
         * explicit and specific delegation."*
         *
         * THIS HANDLER IS A CATALOGUE WRITE IN F206'S SENSE even though it touches no `products`
         * row: `saveRule()` writes `price_override`, and `update()` writes `catalogue_authority`,
         * which decides who may overwrite the merchant's price and stock. `ProductController`
         * asks the identical question nine lines into `update()`; this is the tenth catalogue
         * writer and was the only ungoverned one.
         *
         * WHY HERE AND NOT IN `MerchantChannelAccess`. Removing the operator from the resolver
         * would also remove the READ that F206 preserves in the same sentence, and would
         * reintroduce the operator lockout that the operator-first ordering exists to avoid. The
         * read/write split IS the decision, so it belongs per door -- which is what
         * `OperatorCatalogueWrite`'s own docblock argues for.
         *
         * NOTHING WAS RED BEFORE THIS, and that is the part worth carrying: the service has no
         * source census of "every catalogue writer calls me", so a new writer that omits it is
         * invisible to the whole suite. `MerchantChannelScreenTest` now drives the read and the
         * three writes in one case, so the split cannot silently collapse in either direction.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        // Asked and answered ONCE, here: every engine call below re-checks ownership itself, but a
        // caller that only learned "nothing was written" could not tell a foreign channel from a
        // bad value, and the merchant has to be told which.
        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        /*
         * GUARDED THE WAY `name` IS, AND THE UNGUARDED FORM WAS A SILENT DISABLE.
         * `$request->boolean()` reads an ABSENT key as `false`, so a PUT that named only
         * `catalogue_authority` also turned the merchant's channel off and cleared its readiness
         * -- with a success flash, because this handler redirects the same way either way. The
         * shipped form always posts hidden zeros so the screen was unaffected, which is exactly
         * why nothing noticed: the only caller that could see it was a test, and the one that
         * posts a partial PUT asserted only the authority.
         */
        $state = [];

        if ($request->has('is_enabled')) {
            $state['is_enabled'] = $request->boolean('is_enabled');
        }

        if ($request->has('is_ready')) {
            $state['is_ready'] = $request->boolean('is_ready');
        }

        if ($request->filled('name')) {
            $state['name'] = (string) $request->input('name');
        }

        if ($request->filled('default_publication')) {
            $state['default_publication'] = (string) $request->input('default_publication');
        }

        $outcome = $this->catalogue->setChannelState($storeId, $channelId, $state);

        if ($outcome !== ChannelCatalogue::SAVED) {
            return redirect()->route('merchant.channels')
                ->with('error', $this->sentenceFor($outcome));
        }

        if ($request->filled('catalogue_authority')) {
            $authority = $this->catalogue->setCatalogueAuthority(
                $storeId,
                $channelId,
                (string) $request->input('catalogue_authority')
            );

            if ($authority !== ChannelCatalogue::SAVED) {
                return redirect()->route('merchant.channels')
                    ->with('error', $this->sentenceFor($authority));
            }
        }

        return redirect()->route('merchant.channels')
            ->with('success', __('The sales channel was updated.'));
    }

    /**
     * Obligation 1's screen: this store's catalogue, with each product's rule for ONE channel.
     *
     * The product list is `products` filtered on the resolved store. `Product` is NOT in
     * `config/tenancy.php`'s `scoped_models` — CLAUDE.md: it *"adds no predicate for ANY
     * principal"*, and `Product::find($id)` reaching every tenant's catalogue is the S19 stock
     * drain — so this predicate is written out by hand, from the principal, as the rule says.
     */
    public function rules(Request $request, $channel)
    {
        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);
        $row = $channelId === null ? null : $this->catalogue->channelForStore($storeId, $channelId);

        if ($row === null) {
            return $this->refuseUnknownChannel();
        }

        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'price', 'sale_price', 'status'])
            ->map(static fn ($p) => (array) $p)
            ->all();

        $keyedRules = $this->catalogue->rulesForChannel($storeId, $channelId);
        $syncStates = $this->syncStates->statesForChannel($storeId, $channelId);

        foreach ($products as $i => $product) {
            $key = ((int) $product['id']) . ':' . ChannelCatalogue::NO_VARIANT;

            /*
             * NULL MEANS "NEVER PUSHED" AND THE VIEW RENDERS IT AS AN ABSENCE. `ChannelSyncLedger`
             * stores no value for that state on purpose -- the same rule `Order::SOURCES` gives for
             * a NULL source: *"giving that absence a name would let it be stored, compared and
             * filtered as though somebody had established it"*.
             */
            $products[$i]['sync'] = $syncStates[(int) $product['id']] ?? null;
            $products[$i]['rule'] = $keyedRules[$key] ?? null;
            $products[$i]['central_price'] = $this->catalogue->centralPriceFor(
                $storeId,
                (int) $product['id']
            );
            $products[$i]['channel_price'] = $this->catalogue->priceFor(
                $storeId,
                $channelId,
                (int) $product['id']
            );
        }

        return view('channels.rules', [
            'channel' => $row,
            'products' => $products,
            'publicationStates' => ChannelCatalogue::PUBLICATION_STATES,
            'syncAvailable' => $this->syncStates->available(),
            'syncBatchSize' => ChannelSyncRunner::MAX_PER_RUN,
        ]);
    }

    /**
     * `P04-CH-01` OBLIGATION 2 — PUSH ONE PRODUCT AT THIS CHANNEL, AND SAY WHAT HAPPENED.
     *
     * `J292`'s decision made reachable: the merchant triggers a push themselves, one product at a
     * time, from the screen that shows them the product's state. There is no scheduler and no queue
     * job — `ChannelSyncRunner`'s header carries the argument.
     *
     * **THE REFUSAL IS THE FEATURE.** A push that cannot reach its channel must fail VISIBLY with a
     * reason the merchant can read, never silently: `ChannelSyncReason::sentenceFor()` turns the
     * engine's outcome into a sentence in the reader's own language, and the flash carries it. A
     * refusal that the merchant could plausibly clear by pressing again (only a provider call that
     * failed, `ChannelSyncReason::isWorthRetrying()`) is flashed as a WARNING; one that needs
     * something changed first is flashed as an ERROR, so the two do not look alike.
     *
     * **THE TRANSPORT IS NOT INJECTABLE FROM THE REQUEST** and must never become so: the parameter
     * exists on the engine so a TEST can drive the governance without egress, and a request-supplied
     * transport would be an arbitrary-callable door. This handler passes none, so the real client is
     * used — which is also why `ChannelOutboundSyncTest` drives the runner directly and
     * `MerchantChannelSyncScreenTest` drives this handler only on inputs refused BEFORE anything is
     * sent. CLAUDE.md: this container HAS outbound egress.
     */
    public function syncProduct(Request $request, $channel)
    {
        /*
         * OWNER DECISION F206, AT THE DOOR. *"The platform operator can read merchant catalogues
         * and diagnose their problems, but cannot edit merchants' products, their prices, their
         * stock or their variants."*
         *
         * A PUSH IS NOT AN EDIT OF A `products` ROW AND IS GOVERNED ANYWAY, which is the judgement
         * worth recording. It causes the merchant's price and stock to be WRITTEN INTO A THIRD
         * PARTY'S CATALOGUE under the merchant's own credential — materially the same consequence
         * as editing the price, since it is what the channel's shoppers are then charged, and it is
         * less reversible than a local edit because undoing it means another outbound write. So the
         * same clause `saveRule()` and `update()` carry is applied here; the operator keeps the READ
         * that F206 preserves in the same sentence, which is the sync state on the screen.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $productId = $this->asId($request->input('product_id'));

        if ($productId === null) {
            return redirect()->route('merchant.channels.rules', $channelId)
                ->with('error', __('That product could not be identified.'));
        }

        $answer = $this->syncRunner->syncProduct($storeId, $channelId, $productId);

        return redirect()->route('merchant.channels.rules', $channelId)
            ->with(...$this->flashFor($answer['outcome'], $answer['recorded']));
    }

    /**
     * `P04-CH-01` OBLIGATION 2 — PUSH EVERY PUBLISHED PRODUCT, UP TO ONE RUN'S WORTH.
     *
     * The run is capped (`ChannelSyncRunner::MAX_PER_RUN`) because each product is one synchronous
     * provider call, and a catalogue of two thousand would die at the request timeout leaving a
     * partial run that nothing declared partial. **So the remainder is reported in the flash** and
     * the merchant presses again; already-synced products are skipped by default, so pressing again
     * makes progress instead of re-pushing the same fifty. `resync=1` on the form re-publishes
     * everything, which is what a merchant wants after a bulk price change.
     */
    public function syncChannel(Request $request, $channel)
    {
        /* OWNER DECISION F206 — see `syncProduct()` for why a push is a governed write. */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $result = $this->syncRunner->syncChannel(
            $storeId,
            $channelId,
            null,
            $request->boolean('resync')
        );

        if ($result['attempted'] === 0) {
            return redirect()->route('merchant.channels.rules', $channelId)->with(
                'info',
                __('Nothing needed sending. Publish a product to this channel first, or choose to send everything again.')
            );
        }

        /*
         * THE WHOLE-RUN SENTENCE NAMES EVERY FIGURE, INCLUDING THE ZEROES. "4 sent, 0 failed, 2
         * held back" is a statement; "4 sent" beside a silence about the other two is the silent
         * partial failure this obligation exists to forbid.
         */
        $sentence = __(':sent sent, :failed failed, :refused held back.', [
            'sent' => $result['synced'],
            'failed' => $result['failed'],
            'refused' => $result['refused'],
        ]);

        if ($result['stopped_on'] !== '') {
            return redirect()->route('merchant.channels.rules', $channelId)->with(
                'error',
                $sentence . ' ' . ChannelSyncReason::sentenceFor($result['stopped_on'])
            );
        }

        if ($result['remaining'] > 0) {
            $sentence .= ' ' . __(':count more are waiting — send again to carry on.', [
                'count' => $result['remaining'],
            ]);
        }

        return redirect()->route('merchant.channels.rules', $channelId)->with(
            $result['failed'] > 0 ? 'error' : 'success',
            $sentence
        );
    }

    /**
     * `P04-CH-01` OBLIGATION 4 — THE IMPORT SCREEN: WHAT CAME IN, AND WHAT COULD NOT BE UNDERSTOOD.
     *
     * Two lists, and the second is the one that makes the obligation complete. `channel_order_imports`
     * says which external orders were seen and which local orders they became; `ChannelImportExceptions`
     * says which LINES an import could not match — *"unmatched lines must surface for the merchant to
     * resolve, not be dropped"*. A screen with only the first list would show a merchant that an order
     * arrived and never why it has not become an order.
     *
     * READ-ONLY, so the platform operator is admitted: `F206` preserves the operator's READ of a
     * merchant's catalogue in the same sentence that forbids the write, and diagnosing a stuck import
     * is exactly the case that clause describes. The three POST doors below carry the write clause.
     */
    public function imports(Request $request, $channel)
    {
        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);
        $row = $channelId === null ? null : $this->catalogue->channelForStore($storeId, $channelId);

        if ($row === null) {
            return $this->refuseUnknownChannel();
        }

        /*
         * THE STORE'S OWN PRODUCTS, FOR THE RESOLUTION DROPDOWN. A `store_id` predicate written by
         * hand, because `Product` is NOT in `config/tenancy.php`'s `scoped_models` and adds no
         * predicate for any principal -- offering another store's products here would let a
         * merchant map a channel line onto a catalogue they do not own, and `resolve()` refuses
         * that server-side as well. Both halves, because a `<select>` is not a control.
         */
        $products = DB::table('products')
            ->where('store_id', $storeId)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn ($p) => (array) $p)
            ->all();

        return view('channels.imports', [
            'channel' => $row,
            'imports' => $this->imports->importsForStore($storeId),
            'exceptions' => $this->importExceptions->unresolvedFor($storeId, (string) $row['code']),
            'products' => $products,
            'importsAvailable' => $this->imports->available() && $this->importExceptions->available(),
            'inboundCapable' => (ChannelOrderFetcher::INBOUND_CAPABILITY[(string) $row['code']] ?? null) !== null,
        ]);
    }

    /**
     * `P04-CH-01` OBLIGATION 4 — ASK THE CHANNEL FOR ITS ORDERS, AND SAY WHAT EACH ONE BECAME.
     *
     * `J292`'s decision, applied inbound: the merchant presses a button on their own screen. There
     * is no scheduler and no queue job, and `ChannelOrderFetcher`'s header carries the third reason
     * this direction needs it more than the outbound one did — an import WRITES ORDERS AND MOVES
     * STOCK, so an unattended path that does it is one whose first bad day is found in the stock
     * figures.
     *
     * **THE TRANSPORT IS NOT INJECTABLE FROM THE REQUEST** and must never become so, exactly as in
     * {@see syncProduct()}: the parameter exists on the engine so a test can drive the mapping and
     * the money without egress, and a request-supplied callable would be an arbitrary-callable door.
     * This handler passes none, so the real client is used.
     *
     * **THE FLASH NAMES EVERY FIGURE INCLUDING THE ZEROES**, which is the same rule
     * {@see syncChannel()} states: "2 imported, 0 already here, 1 waiting" is a statement, while "2
     * imported" beside a silence about the third is the silent partial this obligation forbids.
     */
    public function fetchOrders(Request $request, $channel)
    {
        /*
         * OWNER DECISION F206. An import is a WRITE of the merchant's commercial records -- it
         * creates orders and decrements stock -- so it is further from "read and diagnose" than the
         * outbound push was, not closer. The operator keeps the read: {@see imports()} admits them.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $result = $this->fetcher->fetch($storeId, $channelId);

        if ($result['outcome'] !== ChannelOrderFetcher::FETCHED) {
            return redirect()->route('merchant.channels.imports', $channelId)
                ->with('error', $this->fetchSentenceFor($result['outcome']));
        }

        $sentence = __(':imported brought in, :already already here, :awaiting waiting for you.', [
            'imported' => $result['imported'],
            'already' => $result['already'],
            'awaiting' => $result['awaiting'],
        ]);

        if ($result['refused'] > 0) {
            $sentence .= ' ' . __(':count could not be read at all.', ['count' => $result['refused']]);
        }

        /*
         * THE COLLISION GETS ITS OWN SENTENCE AND IT NAMES THE SETTING TO CHECK. A claim collision
         * means another store on this platform already holds the claim for that external order,
         * which can only happen when two stores carry the same channel shop identifier -- so the
         * merchant is told that rather than being told the order was unreadable.
         */
        if (($result['collided'] ?? 0) > 0) {
            $sentence .= ' ' . __(
                ':count are already claimed by another store on this platform. Check this channel\'s shop address: two stores cannot share one.',
                ['count' => $result['collided']]
            );
        }

        return redirect()->route('merchant.channels.imports', $channelId)->with(
            $result['awaiting'] > 0 || $result['refused'] > 0 || ($result['collided'] ?? 0) > 0
                ? 'warning'
                : 'success',
            $sentence
        );
    }

    /**
     * `P04-CH-01` OBLIGATION 4 — THE MERCHANT ANSWERS *"which of my products is this line"*.
     *
     * This is what makes the held order a real order. `ChannelImportExceptions::resolve()` records
     * the answer, and because that answer is DURABLE (`resolvedSkuMap()`) the same SKU on a later
     * order matches itself — a merchant answers a code once, not once per order.
     *
     * **THE IMPORT IS NOT RE-RUN HERE AND THAT IS A DELIBERATE CHOICE, NOT A MISSING STEP.** A
     * resolution says what a line means; it does not say the merchant has finished with the order,
     * and an order with three unmatched lines would otherwise be re-attempted twice for nothing. The
     * screen says how many lines are still waiting, and the merchant presses *bring in new orders*
     * once — the ledger makes that safe, and the claim with no link is exactly the resumable state
     * `ChannelOrderImporter::import()` was built to pick up.
     */
    public function resolveImportLine(Request $request, $channel)
    {
        /* OWNER DECISION F206 -- see `fetchOrders()`: a resolution completes an order write. */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $lineId = $this->asId($request->input('exception_id'));
        $productId = $this->asId($request->input('product_id'));

        if ($lineId === null || $productId === null) {
            return redirect()->route('merchant.channels.imports', $channelId)
                ->with('error', __('Choose which of your products that line is.'));
        }

        $outcome = $this->importExceptions->resolve($storeId, $lineId, $productId, auth()->id());

        if ($outcome !== ChannelImportExceptions::RESOLVED) {
            return redirect()->route('merchant.channels.imports', $channelId)
                ->with('error', $this->resolveSentenceFor($outcome));
        }

        return redirect()->route('merchant.channels.imports', $channelId)->with(
            'success',
            __('Saved. Bring in new orders to finish any order that was waiting on that line.')
        );
    }

    /**
     * Save one product's rule on one channel: «ظهور» visibility, «نشر» publication, «تسعير» price.
     *
     * `price_override` SUBMITTED EMPTY CLEARS the override rather than refusing it, because
     * `setRule()`'s contract is that *"present and null CLEARS an override; present and non-positive
     * is REFUSED"* — and a merchant who empties the box means "charge my catalogue price". A
     * non-positive figure is the one that must be refused loudly, which is `J17`'s rule: the failure
     * direction is goods leaving at nothing.
     */
    public function saveRule(Request $request, $channel)
    {
        /*
         * OWNER DECISION F206, AT THE DOOR RATHER THAN IN THE RESOLVER. *"The platform operator
         * can read merchant catalogues and diagnose their problems, but cannot edit merchants'
         * products, their prices, their stock or their variants, nor delete them, except by
         * explicit and specific delegation."*
         *
         * THIS HANDLER IS A CATALOGUE WRITE IN F206'S SENSE even though it touches no `products`
         * row: `saveRule()` writes `price_override`, and `update()` writes `catalogue_authority`,
         * which decides who may overwrite the merchant's price and stock. `ProductController`
         * asks the identical question nine lines into `update()`; this is the tenth catalogue
         * writer and was the only ungoverned one.
         *
         * WHY HERE AND NOT IN `MerchantChannelAccess`. Removing the operator from the resolver
         * would also remove the READ that F206 preserves in the same sentence, and would
         * reintroduce the operator lockout that the operator-first ordering exists to avoid. The
         * read/write split IS the decision, so it belongs per door -- which is what
         * `OperatorCatalogueWrite`'s own docblock argues for.
         *
         * NOTHING WAS RED BEFORE THIS, and that is the part worth carrying: the service has no
         * source census of "every catalogue writer calls me", so a new writer that omits it is
         * invisible to the whole suite. `MerchantChannelScreenTest` now drives the read and the
         * three writes in one case, so the split cannot silently collapse in either direction.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->route('merchant.channels')
                ->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $storeId = $this->admittedStore();

        if ($storeId === null) {
            return $this->refuse();
        }

        $channelId = $this->asId($channel);

        if ($channelId === null || $this->catalogue->channelForStore($storeId, $channelId) === null) {
            return $this->refuseUnknownChannel();
        }

        $productId = $this->asId($request->input('product_id'));

        if ($productId === null) {
            return redirect()->route('merchant.channels.rules', $channelId)
                ->with('error', __('That product could not be identified.'));
        }

        $attributes = ['is_visible' => $request->boolean('is_visible')];

        if ($request->filled('publication_state')) {
            $attributes['publication_state'] = (string) $request->input('publication_state');
        }

        if ($request->exists('price_override')) {
            $raw = trim((string) $request->input('price_override'));
            $attributes['price_override'] = $raw === '' ? null : $raw;
        }

        $outcome = $this->catalogue->setRule($storeId, $channelId, $productId, $attributes);

        if ($outcome !== ChannelCatalogue::SAVED) {
            return redirect()->route('merchant.channels.rules', $channelId)
                ->with('error', $this->sentenceFor($outcome));
        }

        return redirect()->route('merchant.channels.rules', $channelId)
            ->with('success', __('The channel rule was saved.'));
    }

    // ---- THE GATE AND THE REFUSALS --------------------------------------------------------- //

    /**
     * The resolved store id, or null when this principal may not be here at all.
     *
     * One call per request, from `auth()->user()` on the default guard. `MerchantChannelAccess`
     * holds every reason; this method holds none of them, so there is one definition of "this
     * merchant's store" rather than two.
     */
    private function admittedStore(): ?int
    {
        $user = auth()->user();

        return $this->access->refusalFor($user) === null
            ? $this->access->storeIdFor($user)
            : null;
    }

    private function refuse(): RedirectResponse
    {
        return redirect()->route('dashboard')->with(
            'error',
            __('You do not have permission to manage this store\'s sales channels.')
        );
    }

    /**
     * ONE ANSWER FOR "not yours" AND "not there", deliberately. Telling a caller which would make
     * this screen an existence oracle over every store's channel ids.
     */
    private function refuseUnknownChannel(): RedirectResponse
    {
        return redirect()->route('merchant.channels')->with(
            'error',
            __('That sales channel was not found in this store.')
        );
    }

    /**
     * `filter_var` and NOT `is_numeric`. The skill: *"`is_numeric` is not enough: it accepts `'5.9'`
     * and rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison."*
     *
     * @param  mixed  $value
     */
    private function asId($value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id <= 0 ? null : $id;
    }

    /**
     * An engine outcome as a sentence the merchant can act on.
     *
     * A FOREIGN TARGET IS NEVER TOLD WHICH FIELD WAS WRONG, matching the engines' own ordering
     * (*"Ownership comes before validation so that a foreign target is never told which of its
     * fields was wrong"*): both foreign outcomes map onto the same not-found sentence as
     * `refuseUnknownChannel()`.
     */
    /**
     * One product's sync outcome as a flash key and a sentence the merchant can act on.
     *
     * THREE KEYS, NOT TWO, AND THE DISTINCTION IS THE WHOLE POINT. A push that reached the provider
     * and failed is `warning` — nothing on the merchant's side is wrong and pressing again is a
     * reasonable thing to do. A push that never left is `error` — pressing again changes nothing
     * until the merchant changes something, and the sentence names what. Flashing both the same way
     * would teach the merchant to retry a refusal that will never move, which is worse than either
     * message alone. `ChannelSyncReason::isWorthRetrying()` is the one place that distinction lives.
     *
     * **A LEDGER THAT COULD NOT BE WRITTEN IS APPENDED RATHER THAN SUBSTITUTED**, because the push
     * itself may well have succeeded: reporting a successful outbound write as a failure because
     * the bookkeeping row failed would be the opposite error, and the merchant needs to know that
     * the channel has their price AND that this screen may not show it.
     *
     * @return array{0: string, 1: string}
     */
    private function flashFor(string $outcome, string $recorded): array
    {
        $sentence = ChannelSyncReason::sentenceFor($outcome);

        if ($recorded === ChannelSyncLedger::NOT_RECORDED) {
            $sentence .= ' ' . __('This result could not be saved, so the state shown on this screen may be out of date.');
        }

        if (ChannelSyncReason::stateFor($outcome) === ChannelSyncReason::SYNCED) {
            return ['success', $sentence];
        }

        return [ChannelSyncReason::isWorthRetrying($outcome) ? 'warning' : 'error', $sentence];
    }

    /**
     * A fetch refusal as a sentence naming what the merchant can do about it.
     *
     * THE FOUR REFUSALS NEED FOUR DIFFERENT SENTENCES because they need four different actions, and
     * collapsing them into "could not fetch orders" is the silent failure §04-G forbids wearing a
     * message. A missing CAPABILITY is the one worth reading twice: nothing the merchant configures
     * will change it, so the sentence must not invite them to try.
     */
    private function fetchSentenceFor(string $outcome): string
    {
        return match ($outcome) {
            ChannelOrderFetcher::REFUSED_CHANNEL_NOT_READY => __('This channel is switched off or not marked ready, so no orders were brought in.'),
            ChannelOrderFetcher::REFUSED_NO_INBOUND_CAPABILITY => __('This platform cannot yet read orders from this kind of channel. Nothing you change here will alter that.'),
            ChannelOrderFetcher::REFUSED_NO_CREDENTIAL => __('This store has no saved connection details for this channel, so it could not be asked for orders.'),
            ChannelOrderFetcher::REFUSED_PROVIDER_CALL_FAILED => __('The channel was asked for its orders and did not answer. Nothing was brought in; try again shortly.'),
            default => __('That sales channel was not found in this store.'),
        };
    }

    /**
     * A resolution refusal as a sentence.
     *
     * A FOREIGN PRODUCT AND A MISSING ONE GET THE SAME SENTENCE, matching every other door in this
     * feature: telling a merchant that a product id exists but belongs to somebody else would make
     * this form an existence oracle over every store's catalogue. `ChannelImportExceptions::resolve()`
     * keeps the two outcomes distinct internally so a test can tell them apart; the merchant sees one.
     */
    private function resolveSentenceFor(string $outcome): string
    {
        return match ($outcome) {
            ChannelImportExceptions::UNAVAILABLE => __('The sales channel tables are not installed in this environment.'),
            ChannelImportExceptions::REFUSED_UNKNOWN_LINE => __('That line is not one of this store\'s unmatched channel lines.'),
            default => __('That product was not found in this store.'),
        };
    }

    private function sentenceFor(string $outcome): string
    {
        return match ($outcome) {
            ChannelCatalogue::REFUSED_NEGATIVE_PRICE => __('A channel price must be greater than zero. Leave it empty to charge your catalogue price.'),
            ChannelCatalogue::REFUSED_UNKNOWN_PUBLICATION => __('That publication state is not one this platform recognises.'),
            ChannelCatalogue::REFUSED_UNKNOWN_AUTHORITY => __('That data-ownership setting is not one this platform recognises.'),
            ChannelCatalogue::REFUSED_UNAVAILABLE => __('The sales channel tables are not installed in this environment.'),
            default => __('That sales channel was not found in this store.'),
        };
    }
}
