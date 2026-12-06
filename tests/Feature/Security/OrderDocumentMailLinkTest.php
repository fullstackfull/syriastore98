<?php

namespace Tests\Feature\Security;

use App\Providers\EventServiceProvider;
use App\Services\Orders\OrderDocumentToken;
use App\Services\Orders\StampOrderDocumentCredentialOnMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;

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

    private const AUCTION_TABLE = 'auction_product_orders';

    /** @return array{0: \App\Models\Store, 1: \App\Models\Order} */
    private function storeWithOrder(): array
    {
        $store = $this->makeStore($this->makeMerchant());

        return [$store, $this->makeOrder($store, ['customer_id' => 0])];
    }

    /**
     * The auction orders table is not in the test schema (`OrderDocumentTokenTest` records the
     * same), so the two columns the stamper reads are created here. Only `id` and `store_id` are
     * needed: nothing in this path reads another column.
     */
    private function giveTheSchemaTheAuctionTable(): void
    {
        if (Schema::hasTable(self::AUCTION_TABLE)) {
            return;
        }

        Schema::create(self::AUCTION_TABLE, function ($table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
        });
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
