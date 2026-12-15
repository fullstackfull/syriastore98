<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Utility;
use App\Providers\EventServiceProvider;
use App\Services\Orders\OrderDocumentToken;
use App\Services\Orders\StampOrderDocumentCredentialOnMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * THE EMAILED ORDER LINK WORKS FOR THE BUYER WHO RECEIVED IT.  `P01-LEDGER-ORD-09`.
 * =================================================================================================
 *
 * The row's remaining item: the other emailed consumers of the order-document credential are the
 * VENDORED modules' own links, and `packages/workdo/` cannot be edited to mint one. A guest
 * following such a link was refused by `OrderDocumentAccessGuard` — correctly, since `APP_KEY` is
 * in git history and the `Crypt` id in the URL is forgeable — and had to detour via the
 * order-tracking page, type their order number and e-mail, and use the link THAT page builds.
 *
 * `StampOrderDocumentCredentialOnMail` closes it on the `MessageSending` seam, which sits in front
 * of the only `transport->send` in `Illuminate\Mail` and therefore sees a link whoever built it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CASE THAT DECIDED THE DESIGN, AND IT IS A SECURITY CASE RATHER THAN A LINK ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `orders` and `auction_product_orders` have independent id spaces, and `AuctionProduct` mails an
 * auction order's id through the shared funnel whose `{order_url}` renders `/{slug}/order/<id>` —
 * the CORE order route. So "decrypt the id and sign it" would have minted an `orders` credential
 * for an auction order's primary key: a working credential for a DIFFERENT buyer's order.
 * `test_a_core_order_link_is_not_stamped_when_the_id_only_exists_in_the_auction_table` is that
 * case, and it is the reason the stamper proves the row exists in the table the PATH names and
 * belongs to the store the SLUG names before it mints anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IN THAT PARAGRAPH IS EXECUTED AND WHAT IS READ — STATED, BECAUSE THE DIFFERENCE IS THE RISK
 * -------------------------------------------------------------------------------------------------
 *
 * The claim has three joints, and they are not equally well evidenced. A later reader should not
 * have to rediscover which is which, so:
 *
 *   EXECUTED, in host code.  That the funnel renders an auction order's key into the CORE
 *   `/order/` route is DRIVEN here, against `App\Models\Utility::replaceVariables()` — the single
 *   place `{order_url}` is built, reached by every caller of `Utility::sendEmailTemplate()`, and
 *   unconditional: there is no module branch on the URL. The same method then decrypts that one
 *   parameter and looks the id up in `orders`, and looks the SAME id up in
 *   `auction_product_orders` when the module is active. One parameter, two id spaces.
 *   `test_the_host_funnel_renders_an_auction_orders_key_into_the_core_order_route` drives it and
 *   then hands the funnel's OWN output to the stamper, so the refusal is measured against a real
 *   emitted URL rather than one this test composed. Mutation-proved in both joints: pointing the
 *   funnel at an auction-specific path reddens it, and making the stamper's ownership proof return
 *   true reddens it.
 *
 *   EXECUTED, against the module's real schema.  `auction_product_orders` is NOT in the test
 *   schema and `AuctionProduct` is NOT loaded by the suite — there is no `add_on_managers` row
 *   under `RefreshDatabase` and `loadAddons()` is never reached for it, which is the structural
 *   blindness `CLAUDE.md` records. This file therefore loads the module itself, by the recipe
 *   `Price002WholesaleTierLayerMeasurementTest` established, and builds the table from the
 *   module's OWN migration. It used to `Schema::create()` two columns here instead; that was
 *   honest and weaker, because the auction half of the security case then rested on a shape the
 *   test had invented. `giveTheSchemaTheAuctionTable()` carries the detail.
 *
 *   READ FROM SOURCE, and this is the residual.  That each module emitter hands
 *   `Crypt::encrypt(<its own table's key>)` to the shared funnel is read, not driven, from
 *   `Workdo\AuctionProduct\app\Http\Controllers\AuctionOrdersController::order_status_change()`
 *   (the 'Status Change' template) and `Workdo\AuctionProduct\app\Console\Auction::handle()`
 *   (the 'Order Created' template, after `new AuctionProductOrder()` ... `save()`).
 *   `test_premise_both_module_emitters_mail_their_own_tables_key_through_the_funnel` pins both,
 *   comment-stripped and scoped to the method, and that case also records WHY driving them is not
 *   cheap: each wraps the send in a `catch` that swallows the failure, so a fixture mistake and a
 *   real refusal are the same observation and a driving test would pass vacuously.
 *
 * Those are METHOD citations and not line citations deliberately: `CLAUDE.md` records 147 stale
 * line citations across the test files alone, and a vendored file is the worst case for one,
 * because a module update moves every line and nothing in this repository reviews the diff.
 *
 * -------------------------------------------------------------------------------------------------
 * THE OTHER HALF OF THE ROW'S SENTENCE IS DISPOSED OF BY MEASUREMENT, NOT BY CODE
 * -------------------------------------------------------------------------------------------------
 *
 * The row names two links: `AuctionProduct`'s order link and `ReviewReminder`'s review link. The
 * first needs the credential. **The second does not, and that was measured rather than assumed:**
 * `order-review/{slug}/{order?}` is not in `OrderDocumentAccessGuard::TARGETS` — deliberately, as
 * the row itself records, because the handler compacts only `$slug`, `$orderId`, `$storeId` and
 * `$storeName` and the template reads just `$storeName`, so no order, customer, address or amount
 * reaches that view — and its POST is already guarded by
 * `ModuleStorefrontInputGuard::orderReview()`, which is anonymous by design and keys on the slug.
 * So a guest's review link works today and a credential would decorate it without changing any
 * outcome. `test_a_review_link_is_left_alone` pins that it is NOT stamped, so a later reader does
 * not "complete" the pair and put a credential in every review e-mail for nothing.
 */
final class OrderDocumentMailLinkTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const AUCTION_TABLE = 'auction_product_orders';

    private const AUCTION_MIGRATION = 'packages/workdo/AuctionProduct/src/database/migrations/'
        . '2024_09_18_070205_create_auction_product_orders_table.php';

    private const AUCTION_ORDER_MODEL = \Workdo\AuctionProduct\app\Models\AuctionProductOrder::class;

    private const AUCTION_CONTROLLER = 'packages/workdo/AuctionProduct/src/app/Http/Controllers/'
        . 'AuctionOrdersController.php';

    private const AUCTION_COMMAND = 'packages/workdo/AuctionProduct/src/app/Console/Auction.php';

    /** @return array{0: \App\Models\Store, 1: \App\Models\Order} */
    private function storeWithOrder(): array
    {
        $store = $this->makeStore($this->makeMerchant());

        return [$store, $this->makeOrder($store, ['customer_id' => 0])];
    }

    /**
     * LOAD THE REAL MODULE AND BUILD ITS TABLE FROM ITS OWN MIGRATION.
     *
     * This helper used to `Schema::create()` a two-column table here, which was honest but weaker
     * in exactly the way that matters: the auction half of this file's security case would then
     * have rested on a shape invented by the test. `AuctionProduct` is not loaded by the suite --
     * no `add_on_managers` row exists under `RefreshDatabase` and `loadAddons()` is never reached
     * for it -- so the recipe is the one `Price002WholesaleTierLayerMeasurementTest` established:
     * insert the row, flush the module caches, reflect into `PackageServiceProvider::loadAddons()`,
     * then `require` the module's OWN migration and call `up()`. `Artisan::call('migrate')` is a
     * silent no-op from inside the suite, and `RefreshDatabase` has already migrated by the time
     * the addon is loaded.
     *
     * The two mechanisms are separate, as `CLAUDE.md` records: the row controls *reachability*
     * (`Module::getByStatus(1)` IS that table) and `loadAddons()` controls whether the class and
     * provider are *loaded*. This file needs both -- the table from the migration, the model class
     * for the premise below.
     */
    private function giveTheSchemaTheAuctionTable(): void
    {
        if (Schema::hasTable(self::AUCTION_TABLE)) {
            return;
        }

        AddOnManager::create([
            'module' => 'AuctionProduct', 'name' => 'AuctionProduct',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'auction-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        (new \ReflectionMethod($provider, 'loadAddons'))->invoke($provider, ['AuctionProduct']);

        $migration = require base_path(self::AUCTION_MIGRATION);
        $migration->up();

        $this->assertTrue(Schema::hasTable(self::AUCTION_TABLE),
            'premise: the module\'s own migration created its table, so every auction figure below '
            . 'is read through the shipped schema rather than one this test invented.');

        $this->assertTrue(class_exists(self::AUCTION_ORDER_MODEL),
            'premise: the module is loaded, so the id space this file reasons about is the real '
            . 'one. Without this the suite is structurally blind to the module and the auction '
            . 'half of the security case would be a claim about source only.');
    }

    /**
     * The named method of a file, comments removed.
     *
     * TWO SHARED TOOLS COMPOSED, AND DELIBERATELY NO THIRD COPY OF EITHER. `StripsSourceComments`
     * strips but cannot scope to a method; `ScansPhpMethods` scopes but does not strip, so a
     * comment inside a method body would satisfy a signal -- the census-reads-comments trap, which
     * `CLAUDE.md` records has now fired eight times. The stripper preserves line count, so the
     * scanner reads the same shape it would read on disk. A second brace walk or a second
     * stripper written here would be the duplicated-instrument hazard, and the duplicate was
     * wrong AND passing the last time this project paid for it.
     *
     * The temporary file is uniquely named because the session scratchpad is shared by every lane
     * while the worktrees are not.
     */
    private function methodWithoutComments(string $relative, string $method): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ord09-method-');

        try {
            file_put_contents($path, $this->sourceWithoutComments(base_path($relative)));

            foreach ($this->methodsIn($path) as $found) {
                if ($found['name'] === $method) {
                    return $found['body'];
                }
            }
        } finally {
            @unlink($path);
        }

        $this->fail('the census names ' . $method . '(), which ' . $relative . ' does not declare.');
    }

    private function auctionOrderIn(int $storeId): int
    {
        $this->giveTheSchemaTheAuctionTable();

        return (int) DB::table(self::AUCTION_TABLE)->insertGetId(['store_id' => $storeId]);
    }

    private function link(string $slug, string $document, int|string $id): string
    {
        return 'https://shop.example.test/' . $slug . '/' . $document . '/'
            . (is_int($id) ? Crypt::encrypt($id) : $id);
    }

    /** Sends a real message through the array transport, so the listener runs where it is wired. */
    private function send(string $html, ?string $text = null): Email
    {
        Mail::html($html, function ($message) use ($text) {
            $message->to('buyer@example.test')->subject('Your order');

            if ($text !== null) {
                $message->text($text);
            }
        });

        return Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    }

    /** Runs the listener on a body without a transport, for the cases that only read the rewrite. */
    private function stamp(string $html): string
    {
        $message = (new Email())->to('buyer@example.test')->subject('x')->html($html);

        $this->assertNull(
            (new StampOrderDocumentCredentialOnMail())->handle(new MessageSending($message)),
            'the listener returned non-null. `MessageSending` is dispatched with `until()`, so that '
            . 'would halt the chain and `StampUnsubscribeLinkOnMail` would never run again.'
        );

        return (string) $message->getHtmlBody();
    }

    private function credentialIn(string $body): ?string
    {
        return preg_match('/[?&]' . OrderDocumentToken::PARAMETER . '=([^"\'\s<>&]+)/', $body, $m)
            ? rawurldecode($m[1])
            : null;
    }

    // =============================================================================================
    //  THE WIRING
    // =============================================================================================

    /**
     * REGISTERED EXACTLY ONCE, AND AFTER THE CONSENT GATE. Both halves have bitten this repository:
     * a listener in `app/Listeners/` is registered by discovery AND by the explicit entry and runs
     * twice (recorded on `RecordImpersonation`), which here would append a second `doc=`; and the
     * consent enforcer must stay first so a HELD message never has a credential minted for it.
     */
    #[Test]
    public function test_the_listener_is_registered_once_and_after_the_consent_gate(): void
    {
        $listeners = (new \ReflectionClass(EventServiceProvider::class))
            ->getProperty('listen')->getValue(new EventServiceProvider($this->app));

        $forMail = $listeners[MessageSending::class] ?? [];

        $this->assertSame(1, count(array_filter($forMail,
            fn ($l) => $l === StampOrderDocumentCredentialOnMail::class)),
            'the stamper is not registered exactly once for MessageSending.');

        $this->assertGreaterThan(
            array_search(\App\Services\Marketing\EnforceMarketingConsentOnMail::class, $forMail, true),
            array_search(StampOrderDocumentCredentialOnMail::class, $forMail, true),
            'the stamper runs BEFORE the marketing consent enforcer, so a message the gate holds '
            . 'would still have a credential minted for it.'
        );

        $this->assertStringNotContainsString('app/Listeners', str_replace('\\', '/',
            (new \ReflectionClass(StampOrderDocumentCredentialOnMail::class))->getFileName()),
            'the stamper sits in `app/Listeners/`, where event discovery registers it a second time: '
            . 'it would run twice and stamp two credentials onto one URL.');
    }

    // =============================================================================================
    //  IT STAMPS WHAT IT SHOULD
    // =============================================================================================

    #[Test]
    public function test_an_emailed_core_order_link_is_given_this_orders_credential(): void
    {
        [$store, $order] = $this->storeWithOrder();
        $url = $this->link($store->slug, 'order', (int) $order->id);

        $body = $this->send('<html><body><a href="' . $url . '">' . $url . '</a></body></html>')
            ->getHtmlBody();

        $credential = $this->credentialIn((string) $body);

        $this->assertNotNull($credential,
            'the emailed order link carries no credential, so a guest following it is refused by '
            . 'OrderDocumentAccessGuard and must detour via the order-tracking page — which is the '
            . 'regression `P01-LEDGER-ORD-09` left open. This case also proves the listener is '
            . 'reached on a real send, not only when called directly.');

        $this->assertTrue(OrderDocumentToken::admits('orders', (int) $order->id, $credential),
            'the credential does not admit THIS order on the `orders` table.');
    }

    #[Test]
    public function test_the_credential_is_bound_to_that_one_order(): void
    {
        [$store, $order] = $this->storeWithOrder();
        $other = $this->makeOrder($store, ['customer_id' => 0]);

        $credential = $this->credentialIn(
            $this->stamp('<a href="' . $this->link($store->slug, 'order', (int) $order->id) . '">x</a>')
        );

        // Asserted first: without it both negatives below are satisfied by a NULL credential, so
        // this case would read green against a listener that stamped nothing at all.
        $this->assertNotNull($credential, 'PREMISE: nothing was minted.');
        $this->assertFalse(OrderDocumentToken::admits('orders', (int) $other->id, $credential),
            'the minted credential opens another order of the same store. It must be bound to the '
            . 'one order the URL named.');
        $this->assertFalse(OrderDocumentToken::admits(self::AUCTION_TABLE, (int) $order->id, $credential),
            'the credential crosses to the other orders table on the same id.');
    }

    #[Test]
    public function test_a_customerpayment_link_is_stamped_too(): void
    {
        [$store, $order] = $this->storeWithOrder();

        $credential = $this->credentialIn($this->stamp(
            '<a href="' . $this->link($store->slug, 'customerpayment', (int) $order->id) . '">x</a>'
        ));

        $this->assertTrue(OrderDocumentToken::admits('orders', (int) $order->id, $credential),
            '`{storeSlug?}/customerpayment/{id}` is in the guard\'s TARGETS against `orders`, so a '
            . 'guest\'s settle-a-balance link needs the same credential.');
    }

    #[Test]
    public function test_an_auction_order_link_is_stamped_against_the_auction_table(): void
    {
        $store = $this->makeStore($this->makeMerchant());
        $auctionOrderId = $this->auctionOrderIn((int) $store->id);

        $credential = $this->credentialIn($this->stamp(
            '<a href="' . $this->link($store->slug, 'auction-order', $auctionOrderId) . '">x</a>'
        ));

        $this->assertTrue(OrderDocumentToken::admits(self::AUCTION_TABLE, $auctionOrderId, $credential),
            '`{storeSlug}/auction-order/{id}` became a guarded target in the same change that built '
            . 'the credential, so the shopper\'s auction order link needs one — against the AUCTION '
            . 'table, which is what the guard reads for that path.');
        $this->assertFalse(OrderDocumentToken::admits('orders', $auctionOrderId, $credential),
            'the auction link was credentialed against `orders`.');
    }

    #[Test]
    public function test_the_text_part_is_stamped_and_a_missing_part_is_not_created(): void
    {
        [$store, $order] = $this->storeWithOrder();
        $url = $this->link($store->slug, 'order', (int) $order->id);

        $withBoth = $this->send('<html><body>' . $url . '</body></html>', 'Your order: ' . $url);

        $this->assertNotNull($this->credentialIn((string) $withBoth->getTextBody()),
            'the plain-text part of the e-mail still carries the unusable link — which is the one a '
            . 'client showing text/plain renders.');

        $htmlOnly = $this->send('<html><body>' . $url . '</body></html>');

        $this->assertNull($htmlOnly->getTextBody(),
            'an HTML-only message grew a text part, which changes how every client renders it.');
    }

    // =============================================================================================
    //  IT LEAVES ALONE WHAT IT MUST
    // =============================================================================================

    /**
     * THE HAZARD THAT DECIDED THE DESIGN. `AuctionProduct` mails an auction order's id through the
     * shared funnel, whose `{order_url}` renders the CORE `/order/` route. A stamper that trusted
     * the id would mint an `orders` credential for a different buyer's order with the same key.
     */
    #[Test]
    public function test_a_core_order_link_is_not_stamped_when_the_id_only_exists_in_the_auction_table(): void
    {
        $store = $this->makeStore($this->makeMerchant());
        $this->giveTheSchemaTheAuctionTable();

        // An auction order whose id is NOT an `orders` id. `orders` is empty in this case, so any
        // id at all satisfies that.
        $auctionOrderId = $this->auctionOrderIn((int) $store->id);
        $this->assertFalse(DB::table('orders')->where('id', $auctionOrderId)->exists(),
            'PREMISE: the id exists in `orders` too, so this case cannot measure the crossing.');

        $body = $this->stamp(
            '<a href="' . $this->link($store->slug, 'order', $auctionOrderId) . '">x</a>'
        );

        $this->assertNull($this->credentialIn($body),
            'a credential was minted for an `orders` id that names no row. When that id DOES name a '
            . 'row — another buyer\'s order with the same primary key — this is a working credential '
            . 'for somebody else\'s order, handed out by the platform in an e-mail.');
    }

    /**
     * THE HOST FUNNEL REALLY RENDERS AN AUCTION ORDER'S KEY INTO THE CORE `/order/` ROUTE.
     *
     * This is the executed half of the claim above, and it is executed in HOST code: nothing here
     * reads module source. `Utility::replaceVariables()` is the single place `{order_url}` is
     * built, it is reached by every caller of `Utility::sendEmailTemplate()`, and it builds the
     * path unconditionally -- there is no module branch on the URL. So a module handing it its own
     * table's primary key gets a core-order URL, and the crossing is a property of the funnel
     * rather than of any one module.
     *
     * The funnel's own next statements say the same thing in the other direction, which is why
     * this is not a reading of intent: it does `Crypt::decrypt($order)` and looks the id up in
     * `orders`, then looks the SAME id up in `auction_product_orders` when the module is active.
     * One parameter, two id spaces, and the URL already written.
     */
    #[Test]
    public function test_the_host_funnel_renders_an_auction_orders_key_into_the_core_order_route(): void
    {
        $store = $this->makeStore($this->makeMerchant());
        $auctionOrderId = $this->auctionOrderIn((int) $store->id);

        $this->assertFalse(DB::table('orders')->where('id', $auctionOrderId)->exists(),
            'premise: the key names a core order too, so this case cannot show the crossing.');

        $rendered = Utility::replaceVariables(
            '{order_url}',
            ['order_id' => 'A-' . $auctionOrderId, 'order_status' => 'Pending'],
            $store,
            Crypt::encrypt($auctionOrderId)
        );

        $this->assertMatchesRegularExpression(
            '#/' . preg_quote((string) $store->slug, '#') . '/order/#',
            $rendered,
            'the funnel did not render the CORE `/order/` path for an auction order key. If this '
            . 'ever becomes an auction-specific route the stamper\'s cross-table proof is still '
            . 'correct but is no longer load-bearing, and this file should say so.'
        );

        $this->assertStringNotContainsString('auction', strtolower($rendered),
            'the rendered URL names the auction module, so the two id spaces no longer share one '
            . 'route and the hazard this design is built around has been fixed upstream.');

        // The id inside the rendered URL is the AUCTION row's key, read back out of the funnel's
        // own output rather than from the value handed in.
        $this->assertTrue((bool) preg_match('#/order/([^"\'\\s<>]+)#', $rendered, $m),
            'no id could be read back out of the rendered URL.');

        $this->assertSame($auctionOrderId, (int) Crypt::decrypt(rawurldecode($m[1])),
            'the id in the emitted URL is not the auction row\'s key.');

        // AND THE STAMPER REFUSES THAT EXACT BODY. The two measurements are joined here on
        // purpose: the body below is the funnel's own output, not a URL this test composed.
        $this->assertNull($this->credentialIn($this->stamp(
            '<a href="' . strip_tags($rendered, '<a>') . '">x</a>' . $rendered
        )),
            'a credential was minted for the funnel\'s own auction URL, which is the live defect '
            . 'this design exists to prevent rather than a hypothetical one.'
        );
    }

    /**
     * THE MODULE HALF, PINNED RATHER THAN BELIEVED -- and it is the ONE part of this file's
     * security case that is read from source instead of driven.
     *
     * WHY IT IS NOT DRIVEN: both emitters wrap `Utility::sendEmailTemplate()` in a
     * `try { } catch (\Exception)` that swallows the failure, so a test driving either one sees
     * "no mail" for a fixture mistake and for a real refusal alike -- it would pass vacuously. To
     * make the send actually happen the fixture needs an `EmailTemplate`, a matching
     * `EmailTemplateLang` for the owner's language, an ACTIVE `UserEmailTemplate` and the admin
     * mail settings, and `AuctionProductOrder::order_detail()` must return a
     * `delivery_informations.email`. That is not cheap, and buying it would measure the vendored
     * module\'s fixture surface rather than the stamper. The funnel measurement above is the part
     * that matters, and it IS driven.
     *
     * So this census is the residual, and it is narrow on purpose: each emitter hands
     * `Crypt::encrypt(<ITS OWN table\'s key>)` to the shared funnel. Comment-stripped and scoped
     * to the method, so neither a docblock nor a neighbouring method can satisfy it, and it
     * reddens if the vendored module is ever updated -- which is the point, because nothing else
     * in the repository would notice.
     */
    #[Test]
    public function test_premise_both_module_emitters_mail_their_own_tables_key_through_the_funnel(): void
    {
        $statusChange = $this->methodWithoutComments(self::AUCTION_CONTROLLER, 'order_status_change');

        foreach ([
            '$data[\'order_id\'] = $request->id;' => 'the id mailed is the request\'s own id',
            'AuctionProductOrder::find($data[\'order_id\'])' => 'that id is looked up in the AUCTION table, so it is an auction key',
            'Crypt::encrypt($data[\'order_id\'])' => 'the auction key is what gets encrypted',
            "sendEmailTemplate('Status Change'" => 'the encrypted auction key goes into the shared funnel',
        ] as $signal => $why) {
            $this->assertStringContainsString($signal, $statusChange,
                'AuctionOrdersController::order_status_change() no longer shows that ' . $why
                . '. Re-read the emitter: the cross-table proof in the stamper may now be '
                . 'guarding a path that no longer exists, or guarding the wrong one.');
        }

        $handle = $this->methodWithoutComments(self::AUCTION_COMMAND, 'handle');

        // THE INSTRUMENT PROVES ITSELF ON THIS FILE. `Order Mail` appears in `handle()` only as a
        // line comment, so if the stripper were not running the signal below would be found -- and
        // every signal in this census could then be satisfied by prose about the code rather than
        // by the code. This is the eighth-recorded trap asserted against, not just avoided.
        $this->assertStringNotContainsString('Order Mail', $handle,
            'a string that exists only in a comment was found in the stripped method body, so this '
            . 'census is reading comments and none of its signals mean what they say.');

        foreach ([
            'new AuctionProductOrder()' => 'the row mailed about is an auction order',
            'Crypt::encrypt($order->id)' => 'its own primary key is what gets encrypted',
            "sendEmailTemplate('Order Created'" => 'the encrypted auction key goes into the shared funnel',
        ] as $signal => $why) {
            $this->assertStringContainsString($signal, $handle,
                'Workdo\\AuctionProduct\\app\\Console\\Auction::handle() no longer shows that '
                . $why . '.');
        }
    }


    #[Test]
    public function test_a_link_naming_another_stores_order_is_not_stamped(): void
    {
        [, $order] = $this->storeWithOrder();
        $other = $this->makeStore($this->makeMerchant());

        $body = $this->stamp(
            '<a href="' . $this->link($other->slug, 'order', (int) $order->id) . '">x</a>'
        );

        $this->assertNull($this->credentialIn($body),
            'a credential was minted for an order the slug\'s store does not own. The stamper must '
            . 'prove ownership against the store the URL names, because that is the question the '
            . 'guard itself asks.');
    }

    #[Test]
    public function test_a_url_that_already_carries_a_credential_is_left_alone(): void
    {
        [$store, $order] = $this->storeWithOrder();
        $url = OrderDocumentToken::appendTo(
            $this->link($store->slug, 'order', (int) $order->id), 'orders', (int) $order->id
        );

        $body = $this->stamp('<a href="' . $url . '">x</a>');

        $this->assertSame(1, preg_match_all('/' . OrderDocumentToken::PARAMETER . '=/', $body),
            'a second credential was appended. Two `doc=` parameters in one URL is what a double '
            . 'registration of this listener produces, and the later one wins silently.');
        $this->assertStringContainsString($url, $body, 'the existing credential was altered.');
    }

    #[Test]
    public function test_an_unresolvable_id_leaves_the_link_byte_identical(): void
    {
        $store = $this->makeStore($this->makeMerchant());

        foreach ([
            'a ciphertext that does not decrypt' => 'not-a-real-ciphertext',
            'an id naming no row' => '987654321',
        ] as $why => $id) {
            $html = '<a href="' . $this->link($store->slug, 'order', $id) . '">x</a>';

            $this->assertSame($html, $this->stamp($html), $why . ' was stamped.');
        }

        $html = '<a href="' . $this->link('no-such-store-slug', 'order', 1) . '">x</a>';
        $this->assertSame($html, $this->stamp($html), 'a URL naming no store was stamped.');
    }

    /**
     * THE REVIEW LINK NEEDS NO CREDENTIAL, AND THAT IS THE MEASURED DISPOSITION OF THE OTHER HALF
     * OF THE ROW'S RESIDUAL — see this class's docblock. Pinned so nobody "completes the pair".
     */
    #[Test]
    public function test_a_review_link_is_left_alone(): void
    {
        [$store, $order] = $this->storeWithOrder();

        $html = '<a href="https://shop.example.test/order-review/' . $store->slug . '/'
            . Crypt::encrypt((int) $order->id) . '">Review Link</a>';

        $this->assertSame($html, $this->stamp($html),
            'the review link was stamped. `order-review/{slug}/{order?}` is NOT a guarded target — '
            . 'its view reads only the store\'s own public name, and its POST is already guarded by '
            . '`ModuleStorefrontInputGuard::orderReview()` on the slug — so a credential there '
            . 'changes no outcome and only puts a token in every review e-mail.');
    }

    #[Test]
    public function test_a_body_with_no_order_link_is_untouched(): void
    {
        $html = '<html><body><p>Thank you for shopping.</p><a href="https://shop.example.test/">Home</a></body></html>';

        $this->assertSame($html, $this->stamp($html));
    }

    // =============================================================================================
    //  END TO END THROUGH THE GUARD
    // =============================================================================================

    /**
     * THE WHOLE POINT, DRIVEN: the stamped URL admits an ANONYMOUS caller at the guard.
     *
     * The guard's door is driven through `/shippinglabel/{id}` for `OrderDocumentTokenTest`'s
     * reason — `{storeSlug}/order/{id}`'s handler needs a resolved storefront theme, so a 200 from
     * it would measure the theme stack and not the guard — and the credential this case spends is
     * the one the LISTENER minted from the e-mail body, not one the test minted itself. The
     * assertion is on the refusal (403) and nothing else, because `deny()` is the only thing under
     * test here.
     */
    #[Test]
    public function test_the_credential_from_the_email_admits_an_anonymous_caller_at_the_guard(): void
    {
        $this->enableAutomaticOrderPrinting();
        [$store, $order] = $this->storeWithOrder();

        $credential = $this->credentialIn($this->stamp(
            '<a href="' . $this->link($store->slug, 'order', (int) $order->id) . '">x</a>'
        ));
        $this->assertNotNull($credential, 'PREMISE: nothing was minted, so nothing can be spent.');

        $bare = '/shippinglabel/' . Crypt::encrypt((int) $order->id);

        $this->assertSame(403, $this->get($bare)->getStatusCode(),
            'PREMISE: the guard no longer refuses a bare emailed link, so this case cannot show '
            . 'that the credential is what admits the caller.');

        $this->assertNotSame(403,
            $this->get($bare . '?' . OrderDocumentToken::PARAMETER . '=' . urlencode($credential))
                ->getStatusCode(),
            'the guard refused the credential the platform itself put in the buyer\'s e-mail.');
    }

    /** Copied from `OrderDocumentTokenTest::enableAddon()`: without it the uri 404s and measures nothing. */
    private function enableAutomaticOrderPrinting(): void
    {
        \App\Models\AddOnManager::create([
            'module' => 'AutomaticOrderPrinting',
            'name' => 'Automatic Order Printing',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'automatic-order-printing',
        ]);

        \Illuminate\Support\Facades\Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AutomaticOrderPrinting']);
    }
}
