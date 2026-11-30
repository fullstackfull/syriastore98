<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Security\DetectsActiveMarkup;
use Tests\Support\Security\EnablesWorkdoModules;
use Tests\Support\StripsSourceComments;

/**
 * `J43` -- THE CONTAINMENT OF THE SIXTEEN NON-`LandingPage` DISPOSITION-`M` SINKS.
 * =================================================================================================
 *
 * WHAT THIS CLOSES. `docs/security/J43-DISPOSITION-M-CORRECTION.md` §4 says, in as many words, what
 * it did NOT establish: *"It does not say the other 16 `M` sites (EMailBox, Helpdesk, Marketing,
 * Campaigns, PDFVouchers, ProductAffiliate, ProductBarCode) are anonymously reachable. They were
 * not measured here. ... each of those 16 needs its own containment statement, or none."* This file
 * is the measurement behind those sixteen statements; the statements themselves are
 * `docs/security/J43-DISPOSITION-M-CONTAINMENT.md`, and the two that had NO containment are fixed in
 * the same change.
 *
 * TWO OF THE SIXTEEN WERE LIVE, AND BOTH ARE THE SHAPE `J43` ALREADY FOUND FOUR TIMES -- one view
 * printing raw what its siblings print with `{{ }}`:
 *
 *   1. `Marketing/card/theme2/index.blade.php` prints `$store->industry` with `{!! !!}`. **The other
 *      twenty card themes print the same column with `{{ }}`**, and the editor behind it is
 *      `Form::text('sub_title', ...)` -- a plain field. Measured: `GET cards/{slug}` carries no
 *      authentication (`storefront` in `App\Support\ModuleRouteManifest`) and answered **HTTP 200
 *      with `<img src=x onerror=...>` verbatim** to a request with no session at all.
 *   2. `ProductBarCode/pages/qrcode.blade.php` prints `DNS1D::getBarcodeHTML($code, $barcode_type,
 *      1, 30, $barcode_color)`. `Milon\Barcode\DNS1D::getBarcodeHTML()` interpolates `$color` into
 *      `style="background-color:...` **with no escaping**, and `barcode_color` is a `settings` row a
 *      merchant writes through `POST barcode-settings` with a bare `required` rule. The sink is on
 *      the STOREFRONT CART: `front_end/pages/cart-list.blade.php` includes
 *      `front_end/hooks/cart_table_body.blade.php`, which includes that view. Measured: the HTML
 *      `POST {storeSlug}/cart-list-sidebar` hands an **anonymous** shopper carried the payload.
 *
 * NEITHER FIX EDITS `packages/workdo/`. One is a first-party view composer (the pattern
 * `App\View\Composers\CampaignsTenantFilterScope` already established here), the other a first-party
 * subclass bound over the package's `DNS1D` container binding -- i.e. *"escaped where the value is
 * built"*, which is the `ProductVariant::variantlist()` precedent and the reason those two vendored
 * `SkipCart` views carry `E` rather than `M` in the census. Both sites therefore move from `M` to
 * `E`, and `UnescapedOutputCensusTest`'s distribution moves with them.
 *
 * WHAT EACH CASE IS FOR, because a containment statement is only worth its measurement:
 *
 *   - a PREMISE case per fix that removes the fix for one request (`Event::forget` for the composer,
 *     a rebinding for the barcode) and shows the DOM oracle finding the payload. A detector that
 *     cannot see the defect proves nothing about its absence.
 *   - a CONTROL case per fix that an ordinary value still renders. Over-escaping a shopper-facing
 *     page is the way these two fixes could do real damage, and no assertion above would notice.
 *   - the READER of the Campaigns pair driven anonymously on `GET /`, because that is the half the
 *     correction document left open; its WRITER is already measured operator-only by
 *     `AnonymousAdministrativeModuleRoutesTest::test_a_merchant_cannot_write_the_platform_landing_page_but_the_operator_can`.
 *   - the ProductAffiliate sink shown to have no value to print: no column, no writer, and the
 *     vendored view's own `@if` in front of it.
 *   - the Helpdesk four shown to be SHADOWED by the host's override views (P1-SEC-75), so the
 *     vendored prints never render. `HelpdeskStoredXssTest::test_premise_the_override_is_what_the_module_resolves`
 *     measures the view finder; this file pins the two properties that statement depends on.
 *   - the two MAIL-BODY sinks shown to be reachable only as outgoing mail, by census over the repo.
 *
 * AND ONE TRAP WORTH NAMING BECAUSE IT IS VISIBLE IN THIS FILE'S OWN OUTPUT: `module_is_active()`
 * resolves its principal from `Auth::check()` first, so from a test BODY with nobody signed in it
 * answers false for a module whose row, `has`, `isEnabled` and `getByStatus` all read true
 * (CLAUDE.md §1). Inside the storefront request it answers from the ROUTE's slug and the store
 * owner's plan, which is why the barcode fixture seeds a `plans` row and why the premise is asserted
 * on the rendered markup rather than on that helper.
 */
final class VendoredModuleRawPrintContainmentTest extends SecurityTestCase
{
    use DetectsActiveMarkup;
    use EnablesWorkdoModules;
    use RefreshDatabase;
    use StripsSourceComments;

    /** `$showCode` is 0 at the vendored call site, so the COLOUR is the only value the library interpolates. */
    private const BARCODE_COLOUR_PAYLOAD = 'black;"></div><img src=x onerror=confirm("XSS-BARCODE")><div style="';

    private const INDUSTRY_PAYLOAD = '<img src=x onerror=confirm("XSS-INDUSTRY")>';

    private const CAMPAIGN_HEADING_PAYLOAD = '<img src=x onerror=confirm("XSS-CAMPAIGN")>';

    /**
     * WHAT THE CARD PAGE'S OWN MARKUP ANSWERS THE ORACLE WITH, measured and asserted rather than
     * subtracted.
     *
     * `DetectsActiveMarkup` scopes three of its seven queries to this file's `XSS-` marker and
     * leaves four unscoped, on the premise that an `<img onerror>`, a loading `<svg>`, a
     * `javascript:` frame and a `javascript:` link never legitimately occur. On THIS page one does:
     * `card/theme2/index.blade.php` writes `href="javascript:;"` and `href="javascript:void(0)"` in
     * its own gallery, video and share controls (eight occurrences), so the oracle answers `a script
     * URL` for a page with no stored value on it at all.
     *
     * Asserted as an EXACT SET and not subtracted: if the industry print went live again the set
     * GROWS (the premise case above shows it growing by exactly two), and if a module update drops
     * those anchors the set SHRINKS and this constant has to be re-measured. A harness that
     * subtracts a constant is wrong on the next surface (CLAUDE.md records that for the debug bar);
     * an exact set says so instead.
     *
     * @var list<string>
     */
    private const CARD_PAGE_OWN_ACTIVE_MARKUP = ['a script URL'];

    /**
     * The sixteen sites, as the census keys them, with the disposition each carries AFTER this change.
     *
     * Keyed `path :: expression` exactly as `Tests\Support\Security\UnescapedOutputCensus::key()`
     * builds it, so the premise case can compare this list with the census's own inventory in both
     * directions rather than trusting the figure in a sentence.
     *
     * @var array<string, string>
     */
    private const SITES = [
        // Campaigns -- the platform landing page. Operator-written, anonymously read.
        'packages/workdo/Campaigns/src/resources/views/superAdmin/campaigns.blade.php :: $settings[\'product_campaign_description\']' => 'M',
        'packages/workdo/Campaigns/src/resources/views/superAdmin/campaigns.blade.php :: $settings[\'product_campaign_heading\']' => 'M',

        // EMailBox -- three IMAP message bodies and one OUTGOING mail body.
        'packages/workdo/EMailBox/src/resources/views/mail/create.blade.php :: $message->getHTMLBody(true)' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/email_template.blade.php :: $content' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/reply.blade.php :: $message->getHTMLBody(true)' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/show.blade.php :: $message->getHTMLBody(true)' => 'M',

        // Helpdesk -- shadowed by the host's override views (P1-SEC-75).
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/show.blade.php :: $conversion->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/show.blade.php :: $ticket->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/ticket_reply.blade.php :: $conversion->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/ticket_reply.blade.php :: $ticket->description' => 'M',

        // Marketing -- two within-tenant summernote notes, and the card page this change fixes.
        'packages/workdo/Marketing/src/resources/views/appointments/add_note.blade.php :: $appointment->note' => 'M',
        'packages/workdo/Marketing/src/resources/views/contacts/add_note.blade.php :: $contact->note' => 'M',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $store->industry' => 'E',

        // PDFVouchers -- an outgoing mail body.
        'packages/workdo/PDFVouchers/src/resources/views/mail_setting/coupen_mail.blade.php :: $data[\'content\']' => 'M',

        // ProductAffiliate -- a column that does not exist and nothing writes.
        'packages/workdo/ProductAffiliate/src/resources/views/pages/tabs_view.blade.php :: $setting->guideline' => 'M',

        // ProductBarCode -- the storefront cart barcode this change fixes.
        'packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)' => 'E',
    ];

    /**
     * `$_SERVER['HTTP_USER_AGENT']`, which `Workdo\Marketing\app\Http\Controllers\StoreController::getcard()` reads from the SUPERGLOBAL.
     *
     * `withServerVariables()` populates the Request's own server bag and NOT the superglobal, so
     * without this the card page is an `ErrorException` ("Undefined array key HTTP_USER_AGENT") for
     * every case below -- a 500 that would satisfy "the payload is not on the page" in the laziest
     * possible way. Measured while writing this file.
     */
    private ?string $userAgent = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (StoreSyria test)';
    }

    protected function tearDown(): void
    {
        if ($this->userAgent === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $this->userAgent;
        }

        parent::tearDown();
    }

    // =============================================================================================
    //  0. THE PREMISE OF THE WHOLE FILE -- these sixteen keys are the census's own
    // =============================================================================================

    /**
     * The sixteen this file judges are exactly the census's non-`LandingPage` module sinks.
     *
     * BOTH DIRECTIONS. A site that leaves the inventory, a new vendored sink in one of these seven
     * modules, or a re-disposition anybody makes without reading this file, all fail here -- which
     * is what stops a containment document decaying into a sentence about a tree that has moved.
     */
    public function test_premise_these_sixteen_are_the_censuss_own_non_landingpage_module_sinks(): void
    {
        $inventory = (new \ReflectionClass(\Tests\Unit\Security\UnescapedOutputCensusTest::class))
            ->getConstant('INVENTORY');

        $this->assertIsArray($inventory, 'premise: the census inventory could not be read');

        $mine = [];

        foreach ($inventory as $key => $code) {
            if (! str_starts_with($key, 'packages/workdo/') || str_starts_with($key, 'packages/workdo/LandingPage/')) {
                continue;
            }

            if (in_array($code, ['M', 'E'], true) && array_key_exists($key, self::SITES)) {
                $mine[$key] = $code;
                continue;
            }

            $this->assertNotSame('M', $code,
                "a vendored module sink carries disposition `M` and this file does not judge it: {$key}. "
                . 'Either give it a containment statement in docs/security/J43-DISPOSITION-M-CONTAINMENT.md '
                . 'and a row in SITES, or say why it needs none.');
        }

        ksort($mine);
        $expected = self::SITES;
        ksort($expected);

        $this->assertSame($expected, $mine,
            'the sixteen sites this file judges are no longer the census\'s own set, or one of them '
            . 'carries a different disposition. Read the census before changing this list.');

        $this->assertSame(14, count(array_filter(self::SITES, fn ($code) => $code === 'M')),
            'fourteen of the sixteen stay `M` (contained, not escaped); the two this change escapes are `E`.');
    }

    // =============================================================================================
    //  1. Marketing: the card page -- WRITER a merchant, READER anybody
    // =============================================================================================

    private function marketingTenant(string $industry): array
    {
        $failed = $this->enableWorkdoModules(['Marketing']);

        $this->assertNotEmpty(
            array_filter(Route::getRoutes()->getRoutes(), fn ($r) => str_starts_with(ltrim($r->getActionName(), '\\'), 'Workdo\\Marketing\\')),
            'premise: Marketing is not loaded, so this case would reach nothing. Failed migrations: ' . implode('; ', $failed)
        );

        [$merchant, $store] = $this->makeTenant();

        /*
         * `card_theme` MUST BE JSON, and a plain `'theme2'` silently renders THEME ONE.
         * `getcard()` reads `json_decode($business->card_theme, true) ?? []` and then
         * `$card_theme['theme'] ?? 'theme1'`, so a non-JSON value falls back -- and every assertion
         * about theme2's raw print would then have been made against a view that escapes it.
         * Measured while writing this file.
         */
        DB::table('stores')->where('id', $store->id)->update([
            'industry' => $industry,
            'card_theme' => json_encode(['theme' => 'theme2', 'order' => [
                'description' => '1', 'service' => '2', 'product' => '3', 'contact_info' => '4',
                'bussiness_hour' => '5', 'appointment' => '6', 'gallery' => '7', 'more' => '8',
                'testimonials' => '9', 'social' => '10', 'payment' => '11', 'custom_html' => '12',
            ]]),
        ]);
        (new \App\Models\Store())->flushCache();

        return [$merchant, $store->fresh()];
    }

    /** The card page as an anonymous visitor gets it. */
    private function cardPage(string $slug)
    {
        $response = $this->get('cards/' . $slug);

        $this->assertSame(200, $response->status(),
            'premise: the public card page did not render, so nothing below is measuring its print.');
        $this->assertNull(auth('web')->user(), 'premise: this request carried a panel session.');
        $this->assertNull(auth('customers')->user(), 'premise: this request carried a shopper session.');

        return $response;
    }

    /**
     * THE PREMISE, AND THE ORACLE'S LIVENESS. With the composer removed for one request the payload
     * is ACTIVE on the page -- which is the state measured before this change and the proof that the
     * detector can see it.
     *
     * `Event::forget('composing: <view>')` is how a composer is taken off: `View::composer()`
     * registers it as that event (`Factory::addViewEvent`). Removing the registration is the
     * smallest possible revert of the fix and needs no edit to any file.
     */
    public function test_premise_the_vendored_card_view_prints_a_stores_industry_raw_without_the_composer(): void
    {
        [, $store] = $this->marketingTenant(self::INDUSTRY_PAYLOAD);

        $this->assertStringContainsString(
            '{!!  $store->industry  !!}',
            $this->sourceWithoutComments('packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php'),
            'premise: the vendored view no longer prints the industry raw. If a module update changed '
            . 'it to `{{ }}`, the composer must go -- it would now DOUBLE-escape, and shoppers would '
            . 'see the entities.'
        );

        Event::forget('composing: marketing::card.theme2.index');

        $body = $this->cardPage($store->slug)->getContent();

        $this->assertStringContainsString(self::INDUSTRY_PAYLOAD, $body,
            'premise: the raw print did not reach the page, so the case below is not measuring it.');

        /*
         * THE MARKER-SCOPED QUERY FIRST, because it is the one that cannot be satisfied by the
         * page's own markup: `a handler on any element` is
         * `//*[@*[starts-with(name(), "on") and contains(., "XSS-")]]`, so only a payload with this
         * file's `XSS-` marker answers it. `an image with a handler` is `//img[@onerror]` with no
         * marker, and is asserted second precisely so a reader can see which of the two carries the
         * proof.
         */
        $this->assertSame(
            ['an image with a handler', 'a script URL', 'a handler on any element'],
            $this->activeMarkupIn($body),
            'premise: the detector cannot see the payload even when it is printed raw, so it proves '
            . 'nothing about its absence.'
        );
    }

    /** THE FIX. A merchant's `industry` reaches the public card page as TEXT. */
    public function test_a_stores_industry_reaches_the_public_card_page_as_text(): void
    {
        [, $store] = $this->marketingTenant(self::INDUSTRY_PAYLOAD);

        $body = $this->cardPage($store->slug)->getContent();

        $this->assertSame(self::CARD_PAGE_OWN_ACTIVE_MARKUP, $this->activeMarkupIn($body),
            'the platform served an anonymous visitor a card page that runs, requests or navigates '
            . 'from `stores.industry` -- the column twenty of the twenty-one card themes print with '
            . '`{{ }}`.');
        $this->assertStringNotContainsString(self::INDUSTRY_PAYLOAD, $body, 'the payload is on the page verbatim.');
        $this->assertStringContainsString(e(self::INDUSTRY_PAYLOAD), $body,
            'and it is on the page as TEXT: the value is still shown, escaped exactly as the sibling '
            . 'themes show it.');
    }

    /**
     * THE CONTROL. An ordinary sub-title still renders, unchanged and un-entity-ed.
     *
     * Over-escaping is how this fix could do damage that no assertion above would notice: every
     * merchant's card page would show `&amp;` for an ampersand. `e()` is what the twenty sibling
     * themes apply through `{{ }}`, so parity with them is the property.
     */
    public function test_an_ordinary_sub_title_still_renders_on_the_card_page(): void
    {
        [, $store] = $this->marketingTenant('Coffee & Tea — Damascus');

        $body = $this->cardPage($store->slug)->getContent();

        $this->assertStringContainsString('Coffee &amp; Tea — Damascus', $body,
            'the sub-title is printed exactly as `{{ }}` would print it in the other twenty themes.');
        $this->assertStringNotContainsString('&amp;amp;', $body, 'the value was escaped twice.');
    }

    // =============================================================================================
    //  2. ProductBarCode: the storefront cart barcode -- WRITER a merchant, READER any shopper
    // =============================================================================================

    /** @return array{0: \App\Models\User, 1: \App\Models\Store, 2: string} merchant, store, cart cookie */
    private function barcodeTenant(string $colour): array
    {
        $failed = $this->enableWorkdoModules(['ProductBarCode']);

        $this->assertNotEmpty(
            array_filter(Route::getRoutes()->getRoutes(), fn ($r) => str_starts_with(ltrim($r->getActionName(), '\\'), 'Workdo\\ProductBarCode\\')),
            'premise: ProductBarCode is not loaded, so this case would reach nothing. Failed migrations: ' . implode('; ', $failed)
        );

        [$merchant, $store] = $this->makeTenant();

        /*
         * THE PLAN ROW IS THE PREMISE, not decoration. On a storefront route `module_is_active()`
         * takes the slug's store, reads its owner's `plan_id` and asks whether the plan's `modules`
         * list names the module. Without it `front_end/hooks/cart_table_body.blade.php` skips the
         * include and every assertion below would hold against a cart with no barcode in it at all.
         */
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'j43-barcode-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off', 'modules' => 'ProductBarCode',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['enable_product_barcode' => 'on', 'barcode_type' => 'C128', 'barcode_color' => $colour] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $product = Product::forceCreate([
            'name' => 'J43 barcode product', 'slug' => 'j43-' . $this->uniqueFixtureRef(),
            'description' => 'x', 'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1, 'price' => 100.00, 'sale_price' => 100.00,
            'product_code' => 'J43BARCODE', 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        $cookie = 'j43-cart-' . $this->uniqueFixtureRef();

        Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'price' => 100.00, 'store_id' => $store->id, 'cookie_session_id' => $cookie,
        ]);

        return [$merchant, $store, $cookie];
    }

    /**
     * The cart markup the storefront hands an ANONYMOUS shopper.
     *
     * `withCookie` and not `withUnencryptedCookie` -- the same measured choice
     * `StorefrontGuestStaleCartLineTest` records: through the other one the basket comes back empty
     * and every assertion here would be vacuous.
     */
    private function cartMarkup($store, string $cookie): string
    {
        $response = $this->withCookie('cart', $cookie)
            ->post('/' . $store->slug . '/cart-list-sidebar', ['slug' => $store->slug]);

        $this->assertSame(200, $response->status(), 'premise: the cart route did not answer.');
        $this->assertSame(1, $response->json('cart_total_product'),
            'premise: the guest basket is empty, so no product row -- and no barcode -- was rendered.');
        $this->assertNull(auth('customers')->user(), 'premise: this request carried a shopper session.');

        $markup = (string) $response->json('checkout_html') . (string) $response->json('html');

        $this->assertStringContainsString('background-color:', $markup,
            'premise: the barcode markup is not in the cart at all, so nothing below is measuring '
            . 'it. Check the plan row, `enable_product_barcode` and `module_is_active`.');

        return $markup;
    }

    /**
     * THE PREMISE, AND THE ORACLE'S LIVENESS. With the package's own `DNS1D` back in the container
     * for one request, the stored colour breaks out of the `style` attribute.
     */
    public function test_premise_the_packages_barcode_builder_puts_a_stored_colour_into_the_style_raw(): void
    {
        [, $store, $cookie] = $this->barcodeTenant(self::BARCODE_COLOUR_PAYLOAD);

        $this->app->singleton('DNS1D', fn () => new \Milon\Barcode\DNS1D());

        $markup = $this->cartMarkup($store, $cookie);

        $this->assertContains('an image with a handler', $this->activeMarkupIn($markup),
            'premise: the detector cannot see the payload even when the package builds the markup, '
            . 'so it proves nothing about its absence.');
    }

    /** THE FIX. A stored barcode colour cannot leave the declaration it is printed in. */
    public function test_a_stored_barcode_colour_cannot_break_out_of_the_cart_markup(): void
    {
        [, $store, $cookie] = $this->barcodeTenant(self::BARCODE_COLOUR_PAYLOAD);

        $markup = $this->cartMarkup($store, $cookie);

        $this->assertSame([], $this->activeMarkupIn($markup),
            'the storefront cart served an anonymous shopper markup that runs, requests or navigates '
            . 'from the `barcode_color` setting.');
        $this->assertStringNotContainsString('onerror', $markup, 'the payload reached the cart markup.');
        $this->assertStringContainsString('background-color:black;', $markup,
            'a value that is not a colour is replaced by the default, so the barcode still paints.');
    }

    /** THE CONTROL. A colour the settings screen really offers still paints the bars. */
    public function test_a_colour_the_settings_screen_offers_still_paints_the_barcode(): void
    {
        [, $store, $cookie] = $this->barcodeTenant('brown');

        $markup = $this->cartMarkup($store, $cookie);

        $this->assertStringContainsString('background-color:brown;', $markup,
            'one of the six colours `pages/barcode-setting.blade.php` offers no longer paints the '
            . 'barcode, which is a regression and not a tightening.');
    }

    // =============================================================================================
    //  3. Campaigns: the platform landing page -- WRITER the operator, READER anybody
    // =============================================================================================

    /**
     * THE HALF THE CORRECTION DOCUMENT LEFT OPEN: the two Campaigns sinks render for a visitor with
     * no session, on the HOST's root route.
     *
     * NOT FIXED, and the reason is the one that makes the `LandingPage` 49 what they are: the value
     * is written only by the platform operator (`POST campaigns/campaigns-system-setup`, rule
     * `operator` in `App\Support\ModuleRouteManifest`, measured in both directions by
     * `AnonymousAdministrativeModuleRoutesTest`). That is an authorization control over who may
     * write platform content, NOT an escaping control, and the escaping question stays open with the
     * rest of `M`.
     */
    public function test_the_campaigns_landing_sections_render_for_a_visitor_with_no_session(): void
    {
        $failed = $this->enableWorkdoModules(['Campaigns', 'LandingPage']);

        $this->assertNotEmpty(
            array_filter(Route::getRoutes()->getRoutes(), fn ($r) => str_starts_with(ltrim($r->getActionName(), '\\'), 'Workdo\\Campaigns\\')),
            'premise: Campaigns is not loaded. Failed migrations: ' . implode('; ', $failed)
        );

        $operator = $this->makePlatformAdmin();
        $operatorStore = $this->makeStore($operator);
        $operator->current_store = $operatorStore->id;
        $operator->save();

        /* `getSuperAdminAllSetting()` memoises the operator for an hour; without this the settings
           bag comes back empty however many rows were inserted (CLAUDE.md records the same trap for
           `admin_details`). */
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');

        /* EVERY `$setting[...]` KEY THE VENDORED LAYOUT DEREFERENCES WITHOUT A GUARD, extracted from
           the view rather than discovered one 500 at a time: it prints `$setting['SIGNUP']`,
           `SITE_RTL`, `color`, `color_flag`, `cust_darklayout`, `enable_cookie`, `favicon` and
           `footer_text` with no `isset()`, and Laravel promotes the warning to an ErrorException. */
        foreach ([
            'display_landing' => 'on', 'SIGNUP' => 'off', 'SITE_RTL' => 'off', 'color' => 'theme-3',
            'color_flag' => 'false', 'cust_darklayout' => 'off', 'cust_theme_bg' => 'off',
            'enable_cookie' => 'off', 'favicon' => '', 'footer_text' => 'Store Syria',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $operator->id,
                'store_id' => $operatorStore->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            'product_campaign' => 'on', 'product_campaign_title' => 'Promoted stores',
            'product_campaign_heading' => self::CAMPAIGN_HEADING_PAYLOAD,
            'product_campaign_description' => 'D',
        ] as $name => $value) {
            DB::table('landing_page_settings')->insert([
                'name' => $name, 'value' => $value, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        [$merchant, $store] = $this->makeTenant();

        DB::table('campaigns')->insert([
            'name' => 'C', 'user' => $merchant->id, 'store' => $store->id, 'product' => 0,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(), 'status' => 1,
            'approval' => 1, 'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->get('/');

        $this->assertSame(200, $response->status(), 'premise: the root route did not render the landing page.');
        $this->assertNull(auth('web')->user(), 'premise: this request carried a panel session.');

        $body = $response->getContent();

        $this->assertStringContainsString('id="campaign"', $body,
            'premise: the Campaigns section is not on the landing page, so this case measures nothing. '
            . 'It is pushed into `@stack(\'campaignsPage\')` by the module\'s own ViewComposer.');
        $this->assertStringContainsString(self::CAMPAIGN_HEADING_PAYLOAD, $body,
            'MEASURED STATE, not a defect this change introduces: `product_campaign_heading` reaches '
            . 'an anonymous visitor verbatim. Its containment is the WRITER -- operator only -- and '
            . 'the escaping question stays open with the rest of disposition `M`. If this ever stops '
            . 'being true, the containment statement in '
            . 'docs/security/J43-DISPOSITION-M-CONTAINMENT.md has to say so.');
    }

    // =============================================================================================
    //  4. ProductAffiliate: a sink with nothing to print
    // =============================================================================================

    /**
     * `$setting->guideline` can only ever be null, so the vendored `@if` in front of it never fires.
     *
     * Three properties, because any one of them changing re-opens the sink: the column does not
     * exist after the module's own migrations run; nothing in `app/` or `packages/workdo/` writes
     * the attribute; and the vendored view still guards the print.
     */
    public function test_the_product_affiliate_guideline_has_no_column_and_no_writer(): void
    {
        $failed = $this->enableWorkdoModules(['ProductAffiliate']);

        $this->assertTrue(Schema::hasTable('affiliate_settings'),
            'premise: the module\'s own table was not created, so the column question is moot. '
            . 'Failed migrations: ' . implode('; ', $failed));

        $this->assertFalse(Schema::hasColumn('affiliate_settings', 'guideline'),
            '`affiliate_settings.guideline` now exists, so the vendored view\'s raw print has a value '
            . 'to print and its containment statement is void.');

        $this->assertNotContains('guideline',
            \Workdo\ProductAffiliate\app\Models\AffiliateSetting::make()->getFillable(),
            'the model now mass-assigns `guideline`.');

        $view = 'packages/workdo/ProductAffiliate/src/resources/views/pages/tabs_view.blade.php';

        $this->assertStringContainsString('@if(isset($setting) && $setting->guideline)',
            $this->sourceWithoutComments($view),
            'the vendored view no longer guards the raw print, so a value from anywhere would render.');

        /*
         * AND NO WRITER ANYWHERE. A whitelist is not available here -- the question is "does any
         * code assign this attribute" -- so the census is over the two trees that can contain a
         * writer, with comments stripped, and the ONE legitimate occurrence (the view's own guarded
         * print) is subtracted by path rather than by directory.
         */
        $writers = [];

        foreach (['app', 'packages/workdo'] as $tree) {
            $walker = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($tree), \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($walker as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $path = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');

                if ($path === $view) {
                    continue;
                }

                if (str_contains(file_get_contents($file->getPathname()), 'guideline')) {
                    $writers[] = $path;
                }
            }
        }

        $this->assertSame([], $writers,
            'something now names `guideline`: ' . implode(', ', $writers) . '. If it is a writer, '
            . 'the ProductAffiliate containment statement is void and the sink is live.');
    }

    // =============================================================================================
    //  5. Helpdesk: the four sites the host's override views shadow
    // =============================================================================================

    /**
     * The two properties the Helpdesk containment statement rests on.
     *
     * That the OVERRIDE is what the module resolves is measured with the module loaded by
     * `HelpdeskStoredXssTest::test_premise_the_override_is_what_the_module_resolves`, and driven end
     * to end by the three screen cases beside it; this file does not repeat that. What it pins is
     * that the override files still exist and still clean BOTH expressions, and that the vendored
     * ones still print raw -- so an override deleted, or a module update that renamed a variable,
     * is a red build rather than a silent return to the defect.
     */
    public function test_the_helpdesk_sinks_are_shadowed_by_the_hosts_override_views(): void
    {
        foreach (['show', 'ticket_reply'] as $name) {
            $override = "resources/views/vendor/helpdesk/helpdesk_ticket/{$name}.blade.php";
            $vendored = "packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/{$name}.blade.php";

            $this->assertFileExists(base_path($override),
                "the host override for helpdesk::helpdesk_ticket.{$name} is gone, so the vendored raw "
                . 'print is what renders again (P1-SEC-75).');

            $overrideSource = $this->sourceWithoutComments($override);
            $vendoredSource = $this->sourceWithoutComments($vendored);

            foreach (['$ticket->description', '$conversion->description'] as $expression) {
                $this->assertStringContainsString(
                    '{!! \\App\\Support\\Html\\RichText::clean(' . $expression . ') !!}',
                    $overrideSource,
                    "the override of {$name} no longer cleans {$expression}."
                );
                $this->assertStringContainsString('{!! ' . $expression . ' !!}', $vendoredSource,
                    "the vendored {$name} no longer prints {$expression} raw -- if a module update "
                    . 'fixed it, the override is now a verbatim copy with nothing to change and the '
                    . 'census entry has to go.');

                /*
                 * AND THE OVERRIDE HOLDS NO BARE ECHO OF THE SAME VALUE. Asserting only that the
                 * cleaned form is PRESENT is satisfied by a file that prints the value twice, once
                 * cleaned and once raw -- which is why the escaping checks in this project are
                 * scoped to the individual echo rather than to the file.
                 */
                $this->assertStringNotContainsString('{!! ' . $expression . ' !!}', $overrideSource,
                    "the override of {$name} ALSO prints {$expression} raw somewhere, so cleaning it "
                    . 'elsewhere in the same file buys nothing.');
            }
        }
    }

    // =============================================================================================
    //  6. EMailBox and PDFVouchers: the two sinks that are not pages
    // =============================================================================================

    /**
     * `mail/email_template.blade.php` and `mail_setting/coupen_mail.blade.php` are rendered ONLY as
     * outgoing mail bodies.
     *
     * That is their whole containment: the author of the text and the sender are the same principal,
     * and the reader is the recipient's own mail client -- there is no page in this application that
     * prints either one. The census is over both view trees plus `app/`, and it is keyed on the view
     * NAME rather than on a controller list, so a new renderer anywhere fails it.
     */
    public function test_the_two_mail_body_views_are_rendered_only_by_mailables(): void
    {
        $expected = [
            'email-box::mail.email_template' => ['packages/workdo/EMailBox/src/app/Emails/ReplyMail.php', 'packages/workdo/EMailBox/src/app/Emails/EmailsSendMail.php'],
            'pdfvouchers::mail_setting.coupen_mail' => ['packages/workdo/PDFVouchers/src/app/Mail/CouponStatusMail.php'],
        ];

        foreach ($expected as $viewName => $mailables) {
            $found = [];

            foreach (['app', 'packages/workdo', 'resources/views', 'themes'] as $tree) {
                $walker = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator(base_path($tree), \FilesystemIterator::SKIP_DOTS)
                );

                foreach ($walker as $file) {
                    if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                        continue;
                    }

                    if (str_contains(file_get_contents($file->getPathname()), $viewName)) {
                        $found[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
                    }
                }
            }

            sort($found);
            $want = $mailables;
            sort($want);

            $this->assertSame($want, $found,
                "{$viewName} is named somewhere new. It is classified as an outgoing MAIL BODY and "
                . 'not an application page; if a controller or a view now renders it, that '
                . 'containment statement is void.');

            foreach ($mailables as $mailable) {
                $this->assertStringContainsString('extends Mailable',
                    $this->sourceWithoutComments($mailable),
                    "{$mailable} is no longer a Mailable, so {$viewName} is no longer only a mail body.");
            }
        }
    }

    /**
     * The three IMAP message bodies and the two Marketing notes need a PANEL SESSION, measured from
     * the resolved route table rather than read off the module's route file.
     *
     * This is the half of those five statements that a reader cannot get from the view's location:
     * each of these routes is declared inside the module's own `['auth', 'web',
     * 'PlanModuleCheck:<module>']` group, so an anonymous caller is refused before the handler runs
     * and the reader of each sink is a signed-in user of that tenant.
     */
    public function test_the_emailbox_and_marketing_note_readers_require_a_panel_session(): void
    {
        $failed = $this->enableWorkdoModules(['EMailBox', 'Marketing']);

        $expected = [
            'emailbox.show' => 'EMailBox',          // mail/show.blade.php
            'emailbox.create' => 'EMailBox',        // mail/create.blade.php
            'emailbox.mail.reply' => 'EMailBox',    // mail/reply.blade.php
            'appointment.add-note' => 'Marketing',  // appointments/add_note.blade.php
            'contact.add-note' => 'Marketing',      // contacts/add_note.blade.php
        ];

        foreach ($expected as $name => $module) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route,
                "premise: the route `{$name}` is absent, so this case measures nothing. Failed "
                . 'migrations: ' . implode('; ', $failed));

            $middleware = array_map(
                fn ($m) => is_string($m) ? $m : (is_object($m) ? get_class($m) : 'closure'),
                app('router')->gatherRouteMiddleware($route)
            );

            $this->assertContains(\Illuminate\Auth\Middleware\Authenticate::class, $middleware,
                "`{$name}` no longer carries an authentication middleware, so the sink it renders is "
                . 'reachable without a panel session and its containment statement is void.');
            $this->assertNotEmpty(
                array_filter($middleware, fn ($m) => str_ends_with($m, "PlanModuleCheck:{$module}")),
                "`{$name}` no longer carries the plan gate for {$module}. Middleware: " . implode(', ', $middleware)
            );
        }
    }
}
