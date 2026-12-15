<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelOutboundSync;
use App\Support\Channels\ChannelSyncLedger;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ChannelSyncRunner;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-CH-01` OBLIGATION 2 — THE MERCHANT'S OWN SEND BUTTON, AND WHAT IT IS ALLOWED TO REACH.
 * =================================================================================================
 *
 * `ChannelOutboundSync::push()` had NO CALLER in the product — no route, no command, no listener —
 * because *"who triggers a push"* was reserved as `J292` and *"the retry policy for a half-sent
 * one"* as `J291`. Both are decided (`ChannelSyncRunner`'s header carries them in full: the merchant
 * triggers it from their own screen, one attempt, never an automatic retry) and this file is the
 * evidence for the two doors that implement them.
 *
 * `ChannelSyncLedgerTest` drives the engine and the state machine. This file drives the HTTP doors,
 * which is where the risk actually is: a channel id arriving from a URL and a product id from a
 * form — *"a tenant predicate built from caller-supplied input is not a tenant check"*, the shape
 * CLAUDE.md records four separate defects from.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * NO OUTBOUND CALL LEAVES THIS CONTAINER, AND THE HANDLER MAKES THAT HARD RATHER THAN EASY
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *"THIS CONTAINER HAS OUTBOUND EGRESS … a lane acting on [a document saying otherwise]
 * drove a gateway route with a valid plan id, so every run really sent a probe and a fake credential
 * to `api.paystack.co`."* The engine's transport is injectable **and the controller injects
 * nothing**, deliberately: a request-supplied transport would be an arbitrary-callable door. So the
 * real `ShopifyAdminApi::write()` is what a reachable push would use, and this file must never make
 * one reachable.
 *
 * THE RULE APPLIED HERE, and it is asserted rather than promised: every case drives a channel whose
 * push is refused **before any transport is consulted**, and
 * {@see test_premise_every_outcome_this_file_produces_is_refused_before_anything_is_sent} holds the
 * whole file to that by reading the ledger back. The two shapes used are a channel code with no
 * write client at all (`refused_no_provider_write_capability`) and a `shopify` channel with no
 * credential (`refused_no_verified_credential`) — both of which `ChannelOutboundSync::decide()`
 * answers before it reaches `push()`'s send. **A `shopify` channel with a credential is never
 * built in this file**, which is the one fixture that would reach the internet.
 *
 * Reachability is therefore proved by a signature only the handler emits — the ledger row and the
 * translated refusal sentence — and never by a status code, since `['auth','xss','setlocate',
 * 'verified']` answers 302 for its own reasons.
 */
final class MerchantChannelSyncScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The outcomes `ChannelOutboundSync::decide()` answers BEFORE `push()` sends anything.
     *
     * The SAFE set, not a list of dangerous ones: a case whose outcome is not here either reached a
     * provider or is a new engine answer nobody has classified, and both deserve a red test rather
     * than a silent run. `pushed` and `refused_provider_call_failed` are the two that are
     * deliberately absent — each of them means a transport was called.
     *
     * @var list<string>
     */
    private const REFUSED_BEFORE_SENDING = [
        ChannelOutboundSync::REFUSED_UNAVAILABLE,
        ChannelOutboundSync::REFUSED_UNREGISTERED_CHANNEL,
        ChannelOutboundSync::REFUSED_CHANNEL_NOT_READY,
        ChannelOutboundSync::REFUSED_NOT_PUBLISHED,
        ChannelOutboundSync::REFUSED_PLATFORM_DOES_NOT_OWN_IT,
        ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE,
        ChannelOutboundSync::REFUSED_NO_CREDENTIAL,
    ];

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        return [User::find($merchant->id), $store];
    }

    private function makeProduct(int $storeId): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Sync screen fixture ' . $this->uniqueFixtureRef(),
            'slug' => 'sync-screen-' . $this->uniqueFixtureRef(),
            'price' => 100, 'sale_price' => 0, 'status' => 1,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A READY channel with NO write client — the shape whose push is refused furthest from the wire.
     *
     * The code is unique per fixture and is deliberately NOT `shopify`, `woocommerce` or `zid`:
     * `ChannelOutboundSync::PROVIDER_WRITE_CAPABILITY` has no entry for it, so `decide()` answers
     * `refused_no_provider_write_capability` and no credential lookup, no mapping lookup and no
     * transport is ever reached.
     */
    private function readyChannelWithNoWriteClient(int $storeId): int
    {
        $id = $this->catalogue()->registerChannel($storeId, [
            'code' => 'chan-' . $this->uniqueFixtureRef(),
            'name' => 'A channel with no write client',
            'is_ready' => true,
        ]);

        $this->assertNotNull($id, 'the fixture channel was not registered');

        return (int) $id;
    }

    private function publish(int $storeId, int $channelId, int $productId): void
    {
        $this->assertSame(
            ChannelCatalogue::SAVED,
            $this->catalogue()->setRule($storeId, $channelId, $productId, [
                'publication_state' => ChannelCatalogue::PUBLISHED,
            ])
        );
    }

    /** The raw ledger rows, never an Eloquent read and never the service's own reader. */
    private function ledgerRows(): array
    {
        return DB::table(ChannelSyncLedger::TABLE)->orderBy('id')->get()->map(
            static fn ($row) => (array) $row
        )->all();
    }

    // ---- WHAT THE MERCHANT SEES ------------------------------------------------------------ //

    /**
     * THE RULES SCREEN CARRIES THE SEND BUTTONS, THE CAP AND "NEVER SENT".
     *
     * *"Never sent"* rather than a row of zeroes: `ChannelSyncLedger` stores no state for a product
     * nobody has pushed, so a screen rendering it as a measurement would assert something nobody
     * measured — the rule `Order::SOURCES` states for a NULL source.
     */
    public function test_the_rules_screen_offers_a_send_and_says_nothing_has_been_sent(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $response = $this->actingAs($merchant)->get(route('merchant.channels.rules', $channel));

        $response->assertOk();

        $body = (string) preg_replace('/\s+/', ' ', $response->getContent());

        $this->assertStringContainsString(route('merchant.channels.sync', $channel), $body);
        $this->assertStringContainsString(route('merchant.channels.sync.product', $channel), $body);
        $this->assertStringContainsString('Never sent', $body);
        $this->assertStringContainsString('Send this product now', $body);

        // The cap is STATED on the screen, read from the constant rather than written out again.
        $this->assertStringContainsString(
            'up to ' . ChannelSyncRunner::MAX_PER_RUN . ' products',
            $body,
            'a merchant who is not told the run is capped reads the remainder as lost work'
        );
    }

    /**
     * AND AFTER A SEND, THE SCREEN CARRIES THE STATE AND THE REASON IT DID NOT GO.
     *
     * This is the obligation's own requirement in the merchant's hands: a sync that cannot reach its
     * channel fails VISIBLY with a reason they can read, never silently.
     */
    public function test_after_a_refused_send_the_screen_shows_the_state_and_the_reason(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $channel), [
            'product_id' => $product,
        ])->assertRedirect(route('merchant.channels.rules', $channel));

        $body = (string) preg_replace(
            '/\s+/',
            ' ',
            $this->actingAs($merchant)->get(route('merchant.channels.rules', $channel))->getContent()
        );

        $this->assertStringContainsString('Held back', $body);
        $this->assertStringContainsString(
            'This platform cannot write to that channel yet',
            $body,
            'the merchant is shown WHY it did not go, in a sentence they can act on'
        );
        $this->assertStringContainsString('Attempts: 1', $body);
    }

    /** The channel list carries the three figures, zeroes included. */
    public function test_the_channel_list_carries_the_sync_figures(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $before = (string) preg_replace('/\s+/', ' ',
            $this->actingAs($merchant)->get(route('merchant.channels'))->getContent());

        $this->assertStringContainsString('Nothing sent to this channel yet', $before);

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $channel), [
            'product_id' => $product,
        ]);

        $after = (string) preg_replace('/\s+/', ' ',
            $this->actingAs($merchant)->get(route('merchant.channels'))->getContent());

        $this->assertStringContainsString('Held back: 1', $after);
        $this->assertStringContainsString('Failed: 0', $after,
            'a failure count that disappears when it is zero is indistinguishable from a platform '
            . 'that does not count failures');
    }

    // ---- THE REFUSAL IS READABLE IN BOTH LANGUAGES ----------------------------------------- //

    /**
     * THE SAME REFUSAL, READ BY AN ARABIC-SPEAKING MERCHANT, IS ARABIC.
     *
     * The row stores the engine's outcome CONSTANT and never a sentence, so the sentence is resolved
     * at render time in the reader's own language. A stored sentence would be stuck in whichever
     * language the writing session happened to use — which is the whole reason for the design.
     */
    public function test_an_arabic_merchant_reads_the_refusal_in_arabic(): void
    {
        [$merchant, $store] = $this->merchantWithStore('ar');
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $response = $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $channel), [
            'product_id' => $product,
        ]);

        $flash = (string) session('error');

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $flash,
            'the refusal reached an Arabic-speaking merchant in English');
        $this->assertStringNotContainsString('cannot write to that channel', $flash);

        // AND THE SCREEN IS RTL, so the sentence is not merely translated but readable.
        $page = (string) $this->actingAs($merchant)
            ->get(route('merchant.channels.rules', $channel))->getContent();

        $this->assertStringContainsString('dir="rtl"', $page);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $page);

        $response->assertRedirect(route('merchant.channels.rules', $channel));
    }

    // ---- TENANCY: THE CHANNEL AND THE PRODUCT BOTH ARRIVE FROM THE CALLER ------------------ //

    /**
     * ANOTHER STORE'S CHANNEL ID IN THE URL IS REFUSED AND NOTHING IS RECORDED.
     *
     * A ledger row carries `store_id` and `channel_id` together, so a row written for a foreign
     * channel would be this merchant making a record about somebody else's integration — and it
     * would then appear on this merchant's own screen.
     *
     * KEYED ON THE REASON AND ON THE ROWS, not on the 302: the handler's own "not found" branch and
     * the group's `auth` redirect are the same status and opposite facts.
     */
    public function test_another_stores_channel_is_refused_and_writes_no_row(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $foreignChannel = $this->readyChannelWithNoWriteClient($otherStore->id);
        $foreignProduct = $this->makeProduct($otherStore->id);
        $this->publish($otherStore->id, $foreignChannel, $foreignProduct);

        $response = $this->actingAs($merchant)->post(
            route('merchant.channels.sync.product', $foreignChannel),
            ['product_id' => $foreignProduct]
        );

        $response->assertRedirect(route('merchant.channels'));
        $response->assertSessionHas('error', __('That sales channel was not found in this store.'));

        $this->assertSame([], $this->ledgerRows(),
            'a sync row was written against another store\'s channel');

        // A POSITIVE CONTROL. Without it the case passes against a channel that is simply broken:
        // the same route and verb, for the merchant who owns the channel, reaches the handler.
        $own = $this->readyChannelWithNoWriteClient($store->id);
        $ownProduct = $this->makeProduct($store->id);
        $this->publish($store->id, $own, $ownProduct);

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $own), [
            'product_id' => $ownProduct,
        ])->assertRedirect(route('merchant.channels.rules', $own));

        $this->assertCount(1, $this->ledgerRows());
        $this->assertSame($store->id, (int) $this->ledgerRows()[0]['store_id']);
    }

    /**
     * ANOTHER STORE'S PRODUCT ID IN THE FORM IS REFUSED BY THE ENGINE, AND THE RECORD SAYS SO.
     *
     * `Product` is NOT in `config/tenancy.php`'s `scoped_models` — CLAUDE.md: it *"adds no predicate
     * for ANY principal"*, and `Product::find($id)` reaching every tenant's catalogue is the S19
     * stock drain. The handler hands the id to `ChannelSyncRunner`, which hands it to
     * `ChannelOutboundSync`, whose publication question is predicated on the store — so a foreign
     * product is `refused_not_published` rather than pushed.
     */
    public function test_another_stores_product_is_not_pushed_at_this_merchants_channel(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $foreignProduct = $this->makeProduct($otherStore->id);

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $channel), [
            'product_id' => $foreignProduct,
        ])->assertRedirect(route('merchant.channels.rules', $channel));

        $rows = $this->ledgerRows();

        $this->assertCount(1, $rows);
        $this->assertSame(ChannelOutboundSync::REFUSED_NOT_PUBLISHED, $rows[0]['outcome'],
            'another store\'s product was treated as publishable on this merchant\'s channel');
        $this->assertSame($store->id, (int) $rows[0]['store_id']);
    }

    /**
     * A POSTED `store_id` IS IGNORED. The tenant comes from the authenticated principal through
     * `MerchantChannelAccess::storeIdFor()` and from nowhere else.
     */
    public function test_a_posted_store_id_changes_nothing(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $channel), [
            'product_id' => $product,
            'store_id' => $otherStore->id,
        ])->assertRedirect(route('merchant.channels.rules', $channel));

        $rows = $this->ledgerRows();

        $this->assertCount(1, $rows);
        $this->assertSame($store->id, (int) $rows[0]['store_id']);
    }

    /** An unparseable product id is refused before any engine is consulted. */
    public function test_a_product_id_that_is_not_an_id_is_refused(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);

        $response = $this->actingAs($merchant)->post(
            route('merchant.channels.sync.product', $channel),
            ['product_id' => '5abc']
        );

        $response->assertSessionHas('error', __('That product could not be identified.'));

        $this->assertSame([], $this->ledgerRows(),
            'MySQL coerces \'5abc\' to row 5 in a WHERE id = ? comparison, so filter_var and not '
            . 'is_numeric is what keeps this out');
    }

    // ---- THE WHOLE-CHANNEL RUN -------------------------------------------------------------- //

    public function test_a_channel_run_with_nothing_published_says_so_and_records_nothing(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $this->makeProduct($store->id);

        $response = $this->actingAs($merchant)->post(route('merchant.channels.sync', $channel));

        $response->assertRedirect(route('merchant.channels.rules', $channel));
        $response->assertSessionHas('info');

        $this->assertSame([], $this->ledgerRows());
    }

    /** A run over a channel with no write client stops on the first product and says why. */
    public function test_a_channel_run_reports_every_figure_including_the_zeroes(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);

        foreach (range(1, 3) as $i) {
            $this->publish($store->id, $channel, $this->makeProduct($store->id));
        }

        $response = $this->actingAs($merchant)->post(route('merchant.channels.sync', $channel));

        $flash = (string) session('error');

        $this->assertStringContainsString('0 sent', $flash);
        $this->assertStringContainsString('0 failed', $flash);
        $this->assertStringContainsString('1 held back', $flash);
        $this->assertStringContainsString('This platform cannot write to that channel yet', $flash,
            'the run stopped on a channel-wide refusal and the merchant is told which');

        $this->assertCount(1, $this->ledgerRows(),
            'a channel-wide refusal wrote one row per product instead of stopping');

        $response->assertRedirect(route('merchant.channels.rules', $channel));
    }

    // ---- THE GATES ------------------------------------------------------------------------- //

    /**
     * THE HANDLERS THEMSELVES REFUSE A SHOPPER, measured by a DIRECT CALL.
     *
     * CLAUDE.md records twice that a handler-level check behind an `abort()`ing middleware is
     * invisible to an HTTP test — once with a `Customer` typed `super admin` reaching a real handler
     * at HTTP 200 (`GAP-307`). The group's `auth` redirects rather than aborting, so the clause is
     * reachable; this calls the methods to prove it is the CLAUSE answering and not the middleware.
     */
    public function test_the_sync_handlers_themselves_refuse_a_shopper(): void
    {
        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'sync-shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => 1,
            'type' => 'customer',
        ]);

        $this->actingAs($customer, 'customers');

        // CLAUDE.md: `actingAs($c, 'customers')` makes `customers` the DEFAULT guard, which hides
        // the real production reading. Put `web` back, as `asAShopper()` does.
        $this->app['auth']->shouldUse('web');
        $this->assertNull(auth()->user(), 'premise: the default guard holds nobody, as in production');

        $controller = app(\App\Http\Controllers\MerchantChannelController::class);

        foreach (['syncProduct', 'syncChannel'] as $method) {
            $response = $controller->{$method}(
                Request::create(route('merchant.channels.sync', 1), 'POST'),
                1
            );

            $this->assertSame(302, $response->getStatusCode(), $method);
            $this->assertSame(route('dashboard'), $response->headers->get('Location'), $method);
        }

        $this->assertSame([], $this->ledgerRows());
    }

    /**
     * OWNER DECISION F206 — THE OPERATOR MAY READ THE SYNC STATE AND MAY NOT TRIGGER A PUSH.
     *
     * *"The platform operator can read merchant catalogues and diagnose their problems, but cannot
     * edit merchants' products, their prices, their stock or their variants."* A push is not an edit
     * of a `products` row and is governed anyway: it writes the merchant's price and stock into a
     * third party's catalogue under the merchant's own credential, which is what the channel's
     * shoppers are then charged, and it is less reversible than a local edit.
     *
     * BOTH LIMBS IN ONE CASE, because the read is what F206 preserves in the same sentence and a
     * test that only drove the refusal could be satisfied by an operator lockout.
     */
    public function test_the_operator_may_read_the_sync_state_and_may_not_trigger_a_push(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $channel, $product);

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $store->id;
        $operator->save();

        $this->assertSame('super admin', strtolower(trim((string) $operator->type)),
            'premise: the principal really is the platform operator, since operator status in this '
            . 'codebase is a STRING COMPARISON on users.type and nothing else');

        $read = $this->actingAs(User::find($operator->id))->get(route('merchant.channels.rules', $channel));
        $read->assertOk();
        $this->assertStringContainsString('Never sent', (string) $read->getContent());

        foreach (['merchant.channels.sync.product', 'merchant.channels.sync'] as $route) {
            $response = $this->actingAs(User::find($operator->id))->post(route($route, $channel), [
                'product_id' => $product,
            ]);

            $response->assertRedirect(route('merchant.channels'));
            $response->assertSessionHas('error', \App\Services\OperatorCatalogueWrite::message());
        }

        $this->assertSame([], $this->ledgerRows(),
            'the operator triggered an outbound write of a merchant\'s price, which F206 forbids');
    }

    /**
     * NEITHER DOOR ANSWERS A `GET`.
     *
     * A push writes into a third party's catalogue, so a state-changing GET would be reachable by a
     * prefetch, a crawler and an `<img src>` — which is how a merchant's channel prices get
     * republished by somebody else's page. `StateChangingGetInventoryTest` exists for this class.
     */
    public function test_neither_sync_door_answers_a_get(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->readyChannelWithNoWriteClient($store->id);

        foreach (['merchant.channels.sync.product', 'merchant.channels.sync'] as $name) {
            $this->actingAs($merchant)->get(route($name, $channel))->assertStatus(405);
        }

        $this->assertSame([], $this->ledgerRows());
    }

    // ---- THE FILE'S OWN PREMISE: NOTHING HERE REACHES THE INTERNET ------------------------- //

    /**
     * EVERY OUTCOME THIS FILE PRODUCES IS ONE `decide()` ANSWERS **BEFORE** ANYTHING IS SENT.
     *
     * The controller injects no transport, so a reachable push would use the real
     * `ShopifyAdminApi::write()` and this container has egress. Rather than promise in prose that no
     * fixture reaches it, this case REPLAYS the file's own fixtures and reads the ledger back: an
     * outcome outside {@see REFUSED_BEFORE_SENDING} means a transport was called, and fails here.
     *
     * It is a premise case, not a coverage one — it does not claim to enumerate the other cases'
     * fixtures. What it establishes is that the two channel shapes this file builds are both refused
     * short of the wire, which is why none of them can send: a channel code with no write client,
     * and a `shopify` channel with no credential.
     */
    public function test_premise_every_outcome_this_file_produces_is_refused_before_anything_is_sent(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $noClient = $this->readyChannelWithNoWriteClient($store->id);
        $product = $this->makeProduct($store->id);
        $this->publish($store->id, $noClient, $product);

        // The OTHER shape: a real provider code whose credential is deliberately absent. The
        // refusal is `refused_no_verified_credential`, which decide() reaches before push() sends.
        $shopify = (int) $this->catalogue()->registerChannel($store->id, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);
        $shopifyProduct = $this->makeProduct($store->id);
        $this->publish($store->id, $shopify, $shopifyProduct);

        $this->assertSame(
            0,
            DB::table('settings')->where('store_id', $store->id)->where('name', 'shopify_access_token')->count(),
            'premise: no Shopify credential exists for this store, so the push cannot reach a provider'
        );

        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $noClient), ['product_id' => $product]);
        $this->actingAs($merchant)->post(route('merchant.channels.sync.product', $shopify), ['product_id' => $shopifyProduct]);

        $rows = $this->ledgerRows();
        $this->assertCount(2, $rows, 'premise: both pushes reached the handler');

        foreach ($rows as $row) {
            $this->assertContains((string) $row['outcome'], self::REFUSED_BEFORE_SENDING,
                'THIS FIXTURE REACHED A PROVIDER. The controller injects no transport, so the real '
                . 'Shopify client would have been called and this container has outbound egress. '
                . 'Outcome: ' . $row['outcome']);

            $this->assertSame(ChannelSyncReason::REFUSED, (string) $row['state']);
        }
    }
}
