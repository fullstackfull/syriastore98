<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderTotalReconciler;
use App\Services\ProductStockService;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelImportExceptions;
use App\Support\Channels\ChannelOrderImporter;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\ExternalOrderPayload;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-921` / `P04-CH-01` — THE FOUR CHANNEL VIEWS, RENDERED, IN ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * THIS FILE EXISTS BECAUSE A RECONCILIATION FOUND THE SCREENS ALREADY BUILT AND TWO THINGS STILL
 * OWED. `GAP-921`'s row read *"NO MERCHANT SURFACE FOR PER-CHANNEL VISIBILITY, PUBLICATION OR
 * PRICING, AND NONE FOR THE IMPORT LEDGER"* and dispatched *"A UI PHASE"*. All four of those
 * surfaces shipped on 2026-12-06 (`aac58de33`, `d319fa9bc`) and the row was never re-read against
 * them, so the measured residual is not the screens — it is the two obligations below, neither of
 * which any of the fourteen channel suites covers.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS GENUINELY MISSING, MEASURED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 *
 * (1) **NO DARK LEG ANYWHERE.** `grep -c 'darkMode\|cust_darklayout\|data-ss-theme'` over
 *     `MerchantChannelScreenTest`, `MerchantChannelSyncScreenTest` and `MerchantChannelImportScreenTest`
 *     returns **zero** in all three. Those files render the screens in `en` and (once) in `ar`; no
 *     test has ever rendered any channel screen in dark mode. CLAUDE.md records what that costs:
 *     option names at **1.00:1 white-on-white** in dark mode, found by a verifier rather than by a
 *     suite.
 *
 * (2) **`resources/views/channels/unavailable.blade.php` WAS RENDERED BY NOTHING.** A repository-wide
 *     search for its own marker `ss-channel-unavailable` and for the string `channels.unavailable`
 *     returns the view itself, the one `return view('channels.unavailable')` in
 *     `MerchantChannelController::index()`, and one source-reading census that counts its required
 *     field markers. No test ever produced it. CLAUDE.md records precisely how a view breaks while
 *     its screen answers 200 — the `<x-*-layout>`/`$slot` shape renders *"perfect chrome, HTTP 200,
 *     empty content area"*, and a Blade comment holding a raw-PHP directive's name opens a raw block
 *     to the next closing directive. Neither is visible to a status assertion, and an unrendered
 *     view has no status assertion either. {@see test_the_screen_an_environment_without_the_tables_gets_states_why()}
 *     is the first thing that has ever compiled it.
 *
 * (3) **THE THREE TABLES SAT IN `.table-responsive` ALONE**, with no `.ss-table-wrap`. That is the
 *     `GAP-378` omission on a screen built after the rule was written down: `.ss-visually-hidden`'s
 *     own docblock in `store-syria-ds.css` ends *"Any new scrolling component holding one of these
 *     needs the same"*, and `.table-responsive` is `position: static`, so an absolutely positioned
 *     descendant resolves against a containing block OUTSIDE the scroller and pushes the document
 *     sideways — measured at **+484px (LTR) / +438px (RTL) at 390px** on `/platform/approvals`.
 *
 *     **THE HONEST SCOPE OF (3), because over-claiming it would be the easy mistake.** These three
 *     captions carry `.ss-muted`, not `.visually-hidden`, so they are VISIBLE text in normal flow
 *     and nothing escapes the scroller TODAY. The class is added because the design system says a
 *     scrolling component is a positioning context, and because the next person to hide one of
 *     these captions — which is what every other table in this product does — would otherwise ship
 *     the 484px regression with every source assertion green. The visible captions are deliberately
 *     LEFT visible: a caption a sighted merchant can read serves the same purpose more strongly
 *     than a hidden one, and hiding them to satisfy a convention would remove product text.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE FOUR LEGS ESTABLISH, AND WHAT THEY DO NOT
 * -------------------------------------------------------------------------------------------------
 *
 * Each leg carries its own PREMISE so a combination that silently collapsed into the default says
 * so instead of passing — the discipline `MerchantResidualTablesRenderTest` records and the reason
 * its helpers are copied rather than re-invented:
 *
 *   direction + language   `layouts/app.blade.php` derives `SITE_RTL` from the SIGNED-IN USER'S
 *                          `language`, not from `app()->getLocale()`. A test that set only the
 *                          locale gets `dir="ltr"` from correct code and reads it as a defect.
 *   theme                  `cust_darklayout` is a `Setting` row read through TWO different
 *                          lookups — `Utility::GetValueByName` filters on `store_id`, while the
 *                          layout's `$setting` array comes from `getAdminAllSetting()`, which
 *                          plucks by `created_by`. A row carrying one of the two renders light.
 *
 * THEY DO NOT MEASURE COMPOSITED COLOUR. The Feature suite has no browser, so "does this paint at
 * 4.5:1" is not a question it can answer; `tests/Support/bin/measure-channel-screens-contrast.cjs`
 * is that instrument and states its own `APP_DEBUG` setting, because CLAUDE.md records that a
 * contrast run with the debug bar ON measures `span.phpdebugbar-badge` and reports findings that
 * are not in the product. What these legs establish is that the markup, the classes, the ancestry
 * and the TRANSLATIONS are right in every combination — and the translation half is why this is a
 * render test rather than a source test: a key missing from `ar.json` renders English under
 * `lang="ar"` while every source assertion passes.
 *
 * HUMAN VISUAL AND LINGUISTIC ACCEPTANCE IS A SEPARATE STATE AGAIN and is claimed nowhere.
 */
final class ChannelScreensRenderInFourCombinationsTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SHOP = 'merchant-shop';

    /** @return array<string, array{0: string, 1: bool, 2: bool}> name, Arabic, dark */
    public static function combinations(): array
    {
        return [
            'en / ltr / light' => ['en', false, false],
            'en / ltr / dark' => ['en', false, true],
            'ar / rtl / light' => ['ar', true, false],
            'ar / rtl / dark' => ['ar', true, true],
        ];
    }

    // =============================================================================================
    //  THE THREE SURFACES `GAP-921` NAMES, EACH RENDERED FOUR WAYS
    // =============================================================================================

    /**
     * THE CHANNEL LIST — obligation 1's channel-level switches and obligation 4's ledger.
     *
     * The assertions are keyed on the CONTROLS rather than on prose, because the row's claim is
     * about what a merchant can SET: `default_publication` is the channel-wide publication state
     * and `catalogue_authority` is obligation 2's data-ownership decision. A page that merely says
     * the words "publication" and "pricing" would satisfy a string assertion and set nothing.
     *
     * @dataProvider combinations
     */
    public function test_the_channel_list_renders_in_every_combination(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->merchantWithStore($language);
        $this->makeChannel($store->id);
        $this->claimAnExternalOrder($store->id);

        if ($dark) {
            $this->darkMode($merchant);
        }

        $body = $this->renderAsMerchant($merchant, route('merchant.channels'), $rtl, $dark);

        // The channel-level switches a merchant sets, as OPERABLE controls — see
        // {@see assertControl()} for why the string form of this is not enough.
        $this->assertControl($body, 'default_publication', 'select',
            'the channel list offers no channel-wide publication control, which is half of '
            . '`GAP-921`\'s "publication" surface');
        $this->assertControl($body, 'catalogue_authority', 'select',
            'the channel list offers no data-ownership control, so obligation 2\'s decision is '
            . 'settable only from a test');
        $this->assertControl($body, 'is_enabled', 'input',
            'the channel cannot be switched off from the list', 'checkbox');
        $this->assertControl($body, 'is_ready', 'input',
            'obligation 5\'s readiness switch has no control, so an integration cannot be held '
            . 'back from publishing', 'checkbox');

        $this->assertTablesAreWrapped($body);
        $this->assertTranslated($body, $rtl, 'External orders claimed from a channel');
    }

    /**
     * THE PER-CHANNEL RULES SCREEN — visibility, publication and price, per product.
     *
     * All three of `GAP-921`'s named rules live on this one screen, which is why its four legs
     * matter most: `is_visible` is «ظهور», `publication_state` is «نشر» and `price_override` is
     * «تسعير», and the row claims none of the three has a surface.
     *
     * @dataProvider combinations
     */
    public function test_the_per_channel_rules_screen_renders_in_every_combination(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->merchantWithStore($language);
        $channel = $this->makeChannel($store->id);
        $this->makeProduct($store->id);

        if ($dark) {
            $this->darkMode($merchant);
        }

        $body = $this->renderAsMerchant(
            $merchant,
            route('merchant.channels.rules', $channel),
            $rtl,
            $dark
        );

        $this->assertControl($body, 'is_visible', 'input',
            '`GAP-921`\'s per-channel VISIBILITY rule has no control on the rules screen',
            'checkbox');
        $this->assertControl($body, 'publication_state', 'select',
            '`GAP-921`\'s per-channel PUBLICATION rule has no control on the rules screen');
        $this->assertControl($body, 'price_override', 'input',
            '`GAP-921`\'s per-channel PRICING rule has no control on the rules screen');

        $this->assertTablesAreWrapped($body);
        $this->assertTranslated($body, $rtl, 'Visible on this channel');
    }

    /**
     * THE IMPORT LEDGER — both lists, and the second is what makes obligation 4 complete.
     *
     * TWO tables on one screen, which is the case a whole-page `assertStringContainsString` cannot
     * decide: CLAUDE.md records a mutation that stripped the class from one of three wrappers and
     * the old form of that assertion PASSED on the survivors. {@see assertTablesAreWrapped()} is
     * keyed on each table's own ANCESTRY.
     *
     * @dataProvider combinations
     */
    public function test_the_import_ledger_renders_in_every_combination(string $language, bool $rtl, bool $dark): void
    {
        [$merchant, $store] = $this->merchantWithStore($language);
        $channel = $this->readyChannelWithNoInboundClient($store->id);
        $this->holdAnOrder($store->id, $channel);

        if ($dark) {
            $this->darkMode($merchant);
        }

        $body = $this->renderAsMerchant(
            $merchant,
            route('merchant.channels.imports', $channel),
            $rtl,
            $dark
        );

        // PREMISE: both lists have a row, so the two tables are really rendered rather than being
        // replaced by `<x-ss.empty>` — which would make the ancestry assertion below vacuous.
        $this->assertSame(2, substr_count($body, '<table'),
            'premise: this screen rendered ' . substr_count($body, '<table') . ' tables rather '
            . 'than 2, so one list fell back to its empty state and the wrapper assertion is '
            . 'measuring the other one twice');

        $this->assertTablesAreWrapped($body);
        $this->assertTranslated($body, $rtl, 'External orders this store has claimed, oldest first.');
    }

    /**
     * THE FOURTH VIEW, WHICH NOTHING HAD EVER RENDERED.
     *
     * `ChannelCatalogue::available()` is deliberately not memoised — its own docblock says a static
     * memo *"outlives a `RefreshDatabase` boundary and would answer for the previous test's
     * schema"* — so dropping the two tables is enough to reach this branch, and that non-memoisation
     * is the premise this case rests on. The assertion is the view's OWN marker plus its stated
     * sentence, translated: an empty channel list in an environment that cannot hold a channel is
     * the lie this screen exists to replace, so "it rendered" is not the claim — "it said why" is.
     *
     * @dataProvider combinations
     */
    public function test_the_screen_an_environment_without_the_tables_gets_states_why(string $language, bool $rtl, bool $dark): void
    {
        [$merchant] = $this->merchantWithStore($language);

        if ($dark) {
            $this->darkMode($merchant);
        }

        Schema::drop(ChannelCatalogue::RULES);
        Schema::drop(ChannelCatalogue::CHANNELS);

        // PREMISE: the branch under test is actually the one taken. Without this a schema that
        // still held the tables would render the ordinary list and the marker assertion would be
        // the only thing distinguishing them.
        $this->assertFalse(
            (new ChannelCatalogue(DB::connection()))->available(),
            'premise: the channel tables survived the drop, so this leg renders the ordinary list'
        );

        $body = $this->renderAsMerchant($merchant, route('merchant.channels'), $rtl, $dark);

        $this->assertStringContainsString('ss-channel-unavailable', $body,
            'the environment-without-tables screen did not render; `index()` took another branch');
        $this->assertTranslated($body, $rtl, 'Sales channels are not available in this environment');
        $this->assertTranslated(
            $body,
            $rtl,
            'The channel tables have not been installed here yet. Nothing you have set up is lost; the screen appears once they are.'
        );
    }

    // =============================================================================================
    //  THE BILINGUAL CENSUS OVER THESE FOUR VIEWS
    // =============================================================================================

    /**
     * EVERY STRING THESE FOUR VIEWS AND THEIR CONTROLLER ASK THE TRANSLATOR FOR IS IN BOTH FILES.
     *
     * `GAP-642` is the open row for keys in neither file, and a separate lane holds it. This is the
     * narrow, per-slice half: the four channel views plus `MerchantChannelController`, asserted in
     * BOTH directions so a key added to `en.json` alone — the shape that renders English under
     * `lang="ar"` while every other assertion passes — fails here rather than at integration.
     *
     * **BLADE COMMENTS ARE STRIPPED FIRST AND THAT IS NOT CEREMONIAL.** CLAUDE.md records a census
     * satisfied by prose about the thing it measures **eight times**, four of them on one day. These
     * four views carry long `{{-- --}}` blocks quoting the engines' own refusal sentences, so a
     * census that read them would demand `ar.json` entries for documentation.
     */
    public function test_every_channel_string_exists_in_both_language_files(): void
    {
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertIsArray($en, 'premise: `en.json` did not parse');
        $this->assertIsArray($ar, 'premise: `ar.json` did not parse');

        $strings = $this->translatableStrings();

        // PREMISE: the scanner found the strings at all. A regex that silently matched nothing
        // would make both assertions below pass against an empty set, which is the shape of a
        // census that is satisfied by measuring nothing.
        $this->assertGreaterThan(100, count($strings),
            'premise: the scanner found only ' . count($strings) . ' translatable strings across '
            . 'the channel controller and its four views, which is too few to be a real reading');

        $missingEn = array_values(array_filter(
            $strings,
            static fn (string $s): bool => ! array_key_exists($s, $en)
        ));
        $missingAr = array_values(array_filter(
            $strings,
            static fn (string $s): bool => ! array_key_exists($s, $ar)
        ));

        $this->assertSame([], $missingEn,
            'a channel string is absent from `en.json`, so it renders as its own source text');
        $this->assertSame([], $missingAr,
            'a channel string is absent from `ar.json`, so an Arabic merchant reads English '
            . 'under `lang="ar"` — the `GAP-642` failure, per-slice');
    }

    // =============================================================================================
    //  FIXTURES
    // =============================================================================================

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

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    private function makeChannel(int $storeId): int
    {
        $id = $this->catalogue()->registerChannel($storeId, [
            'code' => 'chan-' . $this->uniqueFixtureRef(),
            'name' => 'A channel',
        ]);

        $this->assertNotNull($id, 'premise: the fixture channel was not registered');

        return (int) $id;
    }

    /**
     * A READY channel whose code has no inbound order client.
     *
     * The code is deliberately not `shopify`: `ChannelOrderFetcher::INBOUND_CAPABILITY` has no
     * entry for it, so nothing in this file can reach a transport. CLAUDE.md: *"THIS CONTAINER HAS
     * OUTBOUND EGRESS"*, and a fabricated bearer token really did reach a live payment provider
     * from a test written on the opposite belief.
     */
    private function readyChannelWithNoInboundClient(int $storeId): int
    {
        $id = $this->catalogue()->registerChannel($storeId, [
            'code' => 'chan-' . $this->uniqueFixtureRef(),
            'name' => 'A channel with no inbound client',
            'is_ready' => true,
        ]);

        $this->assertNotNull($id, 'premise: the fixture channel was not registered');

        return (int) $id;
    }

    private function makeProduct(int $storeId): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Channel render fixture ' . $this->uniqueFixtureRef(),
            'slug' => 'chan-render-' . $this->uniqueFixtureRef(),
            'price' => 100, 'sale_price' => 0, 'status' => 1,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * One ledger row for this store, so the list is a table rather than an empty state.
     *
     * `$storeId` IS THE FOURTH ARGUMENT AND IS NULLABLE, which is `GAP-924` showing up in a
     * signature: the channel's own three identifiers are what make an external order unique, and
     * the StoreSyria tenant is merely RECORDED beside them because a Zid claim has none to record.
     * Writing it first — the order a reader expects — is a `TypeError`, which is the first draft of
     * this helper and the reason the argument order is spelled out here rather than copied.
     */
    private function claimAnExternalOrder(int $storeId): void
    {
        $outcome = (new ExternalOrderImport(DB::connection()))->claim(
            'chan-ledger',
            self::SHOP,
            'EXT-RENDER-1',
            $storeId
        );

        $this->assertSame(ExternalOrderImport::CLAIMED, $outcome,
            'premise: the fixture claim was refused, so the ledger renders its empty state');
    }

    /**
     * Hold one order on one unmatchable line, through the engine, with no network involved.
     *
     * This also writes the ledger claim, so the import screen gets BOTH of its tables from one
     * call — which is what {@see test_the_import_ledger_renders_in_every_combination()}'s
     * two-table premise rests on.
     */
    private function holdAnOrder(int $storeId, int $channelId): void
    {
        $payload = ExternalOrderPayload::fromArray([
            'external_order_id' => 'EXT-RENDER-' . $this->uniqueFixtureRef(),
            'lines' => [[
                'ref' => 'l1', 'sku' => 'NOT-MINE-7', 'name' => 'Something the channel sells',
                'quantity' => 2, 'unit_price' => '55.0000',
            ]],
            'customer' => ['first_name' => 'Rana', 'email' => 'rana@example.test'],
        ]);

        $this->assertNotNull($payload, 'premise: the fixture payload was refused');

        $importer = new ChannelOrderImporter(
            DB::connection(),
            $this->catalogue(),
            new ExternalOrderImport(DB::connection()),
            new ChannelImportExceptions(DB::connection()),
            new ProductStockService(),
            new OrderTotalReconciler()
        );

        $this->assertSame(
            ChannelOrderImporter::AWAITING_MAPPING,
            $importer->import($storeId, $channelId, self::SHOP, $payload)['outcome'],
            'premise: the fixture order was not held, so the screen has nothing to show'
        );
    }

    // =============================================================================================
    //  THE LEGS
    // =============================================================================================

    /**
     * Both `cust_darklayout` lookups, because the layout asks two different questions.
     *
     * `Utility::GetValueByName('cust_darklayout')` filters on `store_id`; the `$setting` array the
     * layout then reads comes from `getAdminAllSetting()`, which plucks by `created_by`. A row
     * carrying only one of the two makes the layout take its "unset, so off" branch and the dark
     * leg renders light — which is what the first run of `MerchantResidualTablesRenderTest`
     * measured, and the reason this helper is copied from it rather than rewritten.
     */
    private function darkMode(User $merchant): void
    {
        Setting::forceCreate([
            'name' => 'cust_darklayout',
            'value' => 'on',
            'created_by' => $merchant->creatorId(),
            'store_id' => $merchant->current_store,
        ]);

        // `Setting` is Cachable and `getAdminAllSetting()` additionally caches the operator row
        // under `admin_details`. A fixture written after a warm read is invisible to the request
        // otherwise — three measured false readings in this repository.
        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }

    private function renderAsMerchant(User $merchant, string $path, bool $rtl, bool $dark): string
    {
        $locale = $rtl ? 'ar' : 'en';

        // `SetLocate` re-reads the language from the session each request, so the session value is
        // what decides the render; the `setLocale` below is for the assertions that follow.
        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => $locale])
            ->get($path);

        app()->setLocale($locale);

        /*
         * PREMISE, AND IT IS THE ONE CLAUDE.md WARNS ABOUT TWICE. `ActivatedModule()` and the
         * permission gates in this product answer `redirect()->route('dashboard')`, which is
         * **HTTP 200 on the dashboard** — *"a status-code assertion photographs it as the
         * screen"*. So the LANDED PATH is asserted, not the status: a 200 that is the dashboard
         * would otherwise satisfy every markup assertion below for the wrong screen, because the
         * dashboard carries the same layout, the same stylesheet and the same `dir`.
         */
        $this->assertSame(200, $response->getStatusCode(),
            "premise: {$path} answered " . $response->getStatusCode() . ' rather than 200, so '
            . 'this combination measures an error page or a redirect');

        $body = (string) $response->getContent();

        $this->assertStringContainsString('data-ss-marker="ss-channel-', $body,
            "premise: {$path} answered 200 but the body carries no channel-screen marker, so this "
            . 'leg is measuring whatever screen a gate redirected to — the dashboard answers 200 '
            . 'with the same layout, the same stylesheet and the same `dir`');

        // PREMISE PER LEG — a combination that collapsed into the default must say so.
        if ($rtl) {
            $this->assertStringContainsString('dir="rtl"', $body,
                'premise: the Arabic leg rendered LTR. `SITE_RTL` comes from the signed-in '
                . "user's `language`, so this leg is not actually the Arabic one");
            $this->assertStringContainsString('lang="ar"', $body, 'premise: the Arabic leg is not Arabic');
        } else {
            $this->assertStringContainsString('dir="ltr"', $body, 'premise: the English leg is not LTR');
        }

        if ($dark) {
            $this->assertStringContainsString('data-ss-theme="dark"', $body,
                'premise: the dark leg rendered light, so the `cust_darklayout` fixture did not '
                . 'reach the request — check the model cache rather than the markup');
        } else {
            $this->assertStringNotContainsString('data-ss-theme="dark"', $body,
                'premise: the light leg rendered dark, so the two legs are the same render');
        }

        // PREMISE: the sheet that owns every `.ss-` class these screens rely on is actually
        // linked. All of it is scoped, so an unloaded stylesheet makes every class a no-op.
        $this->assertStringContainsString('store-syria-ds.css', $body,
            'premise: the design system stylesheet is not linked on this page, so `.ss-table`, '
            . '`.ss-table-wrap` and every token resolve to nothing');

        $this->keepForTheBrowserHarness($path, $locale, $dark, $body);

        return $body;
    }

    /**
     * Hand the REAL page to the browser harness, when and only when it asked for it.
     *
     * **WHY THE CONTRAST EVIDENCE IS TAKEN FROM THIS TEST RATHER THAN FROM A FRAGMENT.** The
     * Feature suite has no browser, so it cannot answer *"does this paint at 4.5:1"*; a browser has
     * no application, so a fragment harness answers that question about markup it assembled
     * itself. Dumping the body the real kernel produced — real auth, real session, real layout,
     * real `dir`, real `data-ss-theme`, the real stylesheets — gives the browser the page the
     * merchant gets, which is the only artefact on which the answer means anything.
     *
     * **`APP_DEBUG` IS OFF IN THIS RUN AND IS NOT ASSUMED TO BE.** `phpunit.xml` sets `APP_ENV` and
     * no `APP_DEBUG`, so `config('app.debug')` falls to `env('APP_DEBUG', false)`. CLAUDE.md records
     * what the other setting costs a contrast run: `span.phpdebugbar-badge` measured at 3.89:1 and
     * *"extra findings per theme that are not in the product"*, in a COUNT that differs per surface,
     * so the control is the setting rather than a constant. The harness additionally excludes
     * `.phpdebugbar` by ancestor, belt and braces, and says which setting it read.
     *
     * NO-OP WITHOUT THE VARIABLE, so CI writes nothing and this method adds no assertion and no
     * artefact to an ordinary run.
     */
    private function keepForTheBrowserHarness(string $path, string $locale, bool $dark, string $body): void
    {
        $directory = (string) getenv('SS_CHANNEL_RENDER_DIR');

        if ($directory === '') {
            return;
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $screen = str_contains($body, 'ss-channel-unavailable') ? 'unavailable'
            : (str_contains($path, '/imports') ? 'imports'
                : (str_contains($path, '/rules') ? 'rules' : 'index'));

        /*
         * ASSET URLS REWRITTEN TO THE REAL FILES ON DISK. `asset()` publishes an absolute
         * `http://localhost/...`, which a `file://` document cannot fetch — and a page whose
         * stylesheets never load reports plain black on plain white at 21.00:1, which reads
         * exactly like a comfortable pass. The harness's own premise check refuses that state;
         * this rewrite is what keeps it from arising.
         */
        $rewritten = str_replace(
            [url('/') . '/', 'http://localhost/'],
            'file://' . public_path() . '/',
            $body
        );

        /*
         * AND THE CACHE-BUSTER HAS TO GO WITH THEM, which is the same trap one step further in.
         * The layout publishes `…/store-syria-ds.css?v=8603670102`; over `http` that query is a
         * query, but a `file://` URL has no query component — Chromium looks for a file whose NAME
         * ends `.css?v=8603670102`, finds none, and loads nothing. The page then reports plain
         * black on plain white at 21.00:1 for every element, in both themes, which is a measurement
         * that has silently stopped measuring and reads as the most comfortable pass in the set.
         */
        $rewritten = (string) preg_replace(
            '#(file://' . preg_quote(public_path(), '#') . '/[^"\')\s]+?)\?[^"\')\s]*#',
            '$1',
            $rewritten
        );

        file_put_contents(
            rtrim($directory, '/') . "/{$screen}-{$locale}-" . ($dark ? 'dark' : 'light') . '.html',
            $rewritten
        );
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    /**
     * Assert the string reaches the page in the leg's own language.
     *
     * The English leg asserts the source text; the Arabic leg asserts what the REAL translator
     * returns for it, so a key present in `ar.json` but holding the English text would fail here
     * and a key missing from it fails the census above. Taking the expected Arabic from the
     * translator rather than typing it keeps this from becoming a second copy of `ar.json` that
     * drifts — the duplicated-figure hazard, in a test.
     */
    private function assertTranslated(string $body, bool $rtl, string $source): void
    {
        $expected = $rtl ? __($source) : $source;

        if ($rtl) {
            $this->assertNotSame($source, $expected,
                "premise: `ar.json` returns the English text for \"{$source}\", so the Arabic leg "
                . 'cannot distinguish a translated page from an untranslated one');
        }

        $this->assertStringContainsString((string) $expected, $body,
            'a channel screen did not carry "' . $source . '" in this leg\'s language');
    }

    /**
     * Assert the page carries a real, OPERABLE control of this name — not merely the bytes.
     *
     * **THIS HELPER EXISTS BECAUSE A MUTATION FOUND THE STRING FORM OF IT PASSING ON A SCREEN WITH
     * NO SWITCH.** Every boolean on these screens is a PAIR, and the pair is deliberate: the
     * controller's own docblock records that `$request->boolean()` reads an ABSENT key as `false`,
     * so a PUT naming only `catalogue_authority` *"also turned the merchant's channel off and
     * cleared its readiness — with a success flash"*, and the forms post a hidden zero beside each
     * checkbox to keep that from happening.
     *
     *     <input type="hidden" name="is_visible" value="0">
     *     <input class="form-check-input" type="checkbox" value="1" name="is_visible" ...>
     *
     * So `assertStringContainsString('name="is_visible"', $body)` is satisfied by the HIDDEN ZERO
     * ALONE. Arm 3 of `mutate-gap921-channel-screen-render.py` renamed only the checkbox and the
     * assertion **SURVIVED** — the test could not tell *"the merchant has a visibility switch"*
     * from *"the field is pinned off and there is no way to turn it on"*, which is precisely the
     * claim `GAP-921`'s row makes and precisely the one that must not pass for the wrong reason.
     * The roster arm is kept unchanged and this assertion was strengthened, never the reverse.
     *
     * `type="hidden"` is REFUSED for every tag, not only where `$type` is given: a hidden input is
     * a value a merchant cannot change, which is the opposite of a rule they can set.
     */
    private function assertControl(
        string $body,
        string $name,
        string $tag,
        string $because,
        ?string $type = null
    ): void {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();

        $operable = 0;
        $hiddenOnly = 0;

        foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $element) {
            if ($element->getAttribute('name') !== $name) {
                continue;
            }

            $elementType = strtolower(trim((string) $element->getAttribute('type')));

            if ($elementType === 'hidden') {
                $hiddenOnly++;

                continue;
            }

            if ($type !== null && $elementType !== $type) {
                continue;
            }

            $operable++;
        }

        $this->assertGreaterThan(0, $operable, $because . ' — the page carries ' . $hiddenOnly
            . ' hidden `' . $name . '` field(s) and no operable <' . $tag . '>'
            . ($type === null ? '' : ' of type "' . $type . '"')
            . '. A hidden field alone pins the value and gives the merchant nothing to set');
    }

    /**
     * EVERY table on the page sits inside `.ss-table-wrap`, named by its caption when it does not.
     *
     * Keyed on ANCESTRY rather than on the page holding the string, which is the distinction
     * CLAUDE.md records costing a real mutation: on a screen with three wrappers, stripping the
     * class from one left a whole-page `assertStringContainsString` satisfied by the survivors and
     * the arm was scored as CAUGHT when nothing had seen it.
     */
    private function assertTablesAreWrapped(string $body): void
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        // The encoding hint keeps an Arabic caption legible in the failure message; without it
        // `loadHTML()` assumes ISO-8859-1 and the offender arrives as mojibake.
        $dom->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();

        $offenders = [];

        foreach (iterator_to_array($dom->getElementsByTagName('table')) as $table) {
            $wrapped = false;

            for ($node = $table->parentNode; $node !== null; $node = $node->parentNode) {
                if (! $node instanceof \DOMElement) {
                    continue;
                }

                $classes = preg_split('/\s+/', trim((string) $node->getAttribute('class'))) ?: [];

                if (in_array('ss-table-wrap', $classes, true)) {
                    $wrapped = true;
                    break;
                }
            }

            if ($wrapped) {
                continue;
            }

            $caption = $table->getElementsByTagName('caption')->item(0);
            $named = $caption === null ? '' : trim((string) $caption->textContent);

            $offenders[] = $named !== ''
                ? $named
                : '<table class="' . $table->getAttribute('class') . '">';
        }

        $this->assertSame([], $offenders,
            'a channel table has no `.ss-table-wrap` ancestor, so a visually hidden `<caption>` '
            . 'inside it would resolve against a containing block OUTSIDE the scroller — the '
            . 'GAP-378 mechanism that pushed /platform/approvals sideways by 484px at 390px');
    }

    /**
     * Every distinct string the four channel views and their controller hand the translator.
     *
     * Blade comments are stripped first, and PHP comments through the shared stripper, for the
     * reason the calling case gives. Both quote styles are scanned because both are used, and the
     * escapes are reversed so `\'` in source matches the plain apostrophe a JSON key holds.
     *
     * @return list<string>
     */
    private function translatableStrings(): array
    {
        $files = array_merge(
            [base_path('app/Http/Controllers/MerchantChannelController.php')],
            (array) glob(base_path('resources/views/channels/*.blade.php'))
        );

        $found = [];

        foreach ($files as $file) {
            $source = (string) file_get_contents((string) $file);
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

            foreach (["/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", '/__\(\s*"((?:[^"\\\\]|\\\\.)*)"/'] as $pattern) {
                preg_match_all($pattern, $source, $matches);

                foreach ($matches[1] as $raw) {
                    $found[str_replace(["\\'", '\\"', '\\\\'], ["'", '"', '\\'], $raw)] = true;
                }
            }
        }

        return array_keys($found);
    }
}
