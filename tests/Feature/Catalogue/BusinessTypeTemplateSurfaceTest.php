<?php

namespace Tests\Feature\Catalogue;

use App\Models\Setting;
use App\Models\User;
use App\Support\Catalogue\BusinessTypeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER DECISION `J61` (`PRD-002`, `GAP-183`) — THE MERCHANT SURFACE OF THE PRODUCT-TEMPLATE
 * ARCHITECTURE, DRIVEN ON THE REAL SCREEN IN BOTH DIRECTIONS AND BOTH LANGUAGES.
 * ==================================================================================================
 *
 * The ruling, verbatim: *"Authorize a configurable business-type allowlist and associated
 * product-template architecture. **Do not invent an authoritative market taxonomy.** Preserve
 * extensibility and explicit owner configuration."*
 *
 * `BusinessTypeAllowlistDecisionTest` holds the mechanism. This file holds the one thing a unit
 * test cannot see: **what a merchant's product form actually contains.**
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLAIM, AND WHY ITS NEGATIVE HALF NEEDS A POSITIVE TWIN.
 *
 * With the allowlist empty — the shipped state — the region renders **nothing at all**: not a
 * disabled control, not an empty select, not a notice about missing configuration. An empty select
 * is a promise the product cannot keep, and a configuration notice is an operator's problem shown
 * to a merchant who cannot act on it.
 *
 * On its own, "nothing is rendered" is satisfied by a partial that renders nothing unconditionally,
 * by a view that is not included at all, and by a 500 — the §6.1 shape. So every negative case here
 * has a twin that supplies one type through `config()` and asserts the region APPEARS with its
 * template, and the status and the landed path are asserted rather than only the markup.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE CONDITIONS, SEPARATELY, because satisfying two of three is the state a careless
 * implementation ships.
 *
 *   1. the owner configured a type;
 *   2. THIS store chose one that is still on the list; and
 *   3. that type offers a template.
 *
 * A case for each, so the region cannot appear for a store that has chosen nothing, and cannot
 * appear for a store whose chosen type the owner has since REMOVED — which is the half that makes
 * `forStore()`'s re-validation load-bearing rather than defensive.
 *
 * -------------------------------------------------------------------------------------------------
 * `strip_tags()` IS NOT USED, for the reason CLAUDE.md records: the merchant layout inlines scripts
 * containing bare `<` comparisons, and `strip_tags()` reads each as a tag opening and discards
 * everything to the next `>` — measured at **80,007 bytes becoming 18,679** on `/finance`, taking a
 * whole rendered block with it. It silently inverts an ABSENCE assertion, which is most of this
 * file. Assertions are against the raw body with whitespace collapsed, and the positive twin proves
 * the assertion can see anything at all.
 */
class BusinessTypeTemplateSurfaceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Not a plausible trade: a fixture name in a committed test is a taxonomy proposal. */
    private const FIXTURE = [
        'example_trade' => [
            'templates' => [
                'example_template' => [
                    'fields' => ['example_field_one'],
                ],
            ],
        ],
    ];

    protected function tearDown(): void
    {
        BusinessTypeRegistry::forget();

        parent::tearDown();
    }

    private function withOwnerSuppliedTypes(array $types): void
    {
        config(['business_types.types' => $types]);
        BusinessTypeRegistry::forget();
    }

    /**
     * A merchant who can open the product form, with a store that is neither store 1 nor their own
     * user id — the collapse `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()` records.
     *
     * The plan is not optional: `ProductController::store()` 500s without one, and `create()`
     * refuses without a resolvable store.
     *
     * @return array{merchant:User,store:\App\Models\Store}
     */
    private function merchantWithAProductForm(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Create Product');
        $this->grantPermission(User::find($merchant->id), 'Edit Products');

        $merchant = User::find($merchant->id);
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'j61-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        \Illuminate\Support\Facades\Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** The store's chosen business type, written the way the registry writes it. */
    private function chooseType($store, User $merchant, string $type): void
    {
        $setting = new Setting();
        $setting->name = (string) config('business_types.setting_name');
        $setting->value = $type;
        $setting->store_id = $store->id;
        $setting->created_by = $merchant->id;
        $setting->save();

        (new Setting())->flushCache();

        $this->assertSame(
            $type,
            DB::table('settings')->where('store_id', $store->id)
                ->where('name', config('business_types.setting_name'))->value('value'),
            'premise: the store\'s business type was not stored, so every assertion that depends '
            . 'on it is about nothing'
        );
    }

    /**
     * The product form's body, whitespace collapsed. Never `strip_tags()` — see the class note.
     *
     * THE LOCALE IS DRIVEN THROUGH THE SESSION, NOT THROUGH `app()->setLocale()`, AND MEASURING
     * THAT CORRECTED A TEST THAT PASSED FOR THE WRONG REASON.
     *
     * `App\Http\Middleware\SetLocate` reads `Session::get('LANGUAGE')` first and then calls
     * `App::setLocale($lang)` on every panel request, so a locale set in the test body is
     * OVERWRITTEN before the view renders. The first version of this file called
     * `app()->setLocale('ar')` and its Arabic case passed — because the case asserts an ABSENCE,
     * and an absence assertion on an English page holds whether or not the Arabic one is right.
     * That is CLAUDE.md §3's inverted-absence trap, found here by the POSITIVE Arabic case failing
     * on the same mechanism.
     *
     * So `$locale` goes into the session, and `arabicPremise()` asserts the page really arrived in
     * Arabic before any Arabic assertion is made.
     */
    private function formBody(User $merchant, string $path, string $locale = 'en'): string
    {
        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => $locale])
            ->get($path);

        $this->assertNotSame(404, $response->getStatusCode(),
            $path . ': the route does not exist, so a "nothing is rendered" assertion is satisfied '
            . 'by a 404');

        $this->assertNotSame(500, $response->getStatusCode(),
            $path . ': the form 500s, so a "nothing is rendered" assertion holds either way');

        $this->assertSame(200, $response->getStatusCode(),
            $path . ': the form did not render for a merchant holding the permission it asks for, '
            . 'so this run measures a redirect and not a screen');

        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    /**
     * THE PAGE REALLY ARRIVED IN ARABIC — asserted before any Arabic claim about it.
     *
     * The needle is the layout's own skip link, chosen for two reasons measured here: it has
     * nothing to do with this decision, so it cannot be satisfied by the strings under test; and it
     * is unconditional, unlike the product form's own groups — the first needle tried was the
     * backorder legend, which is behind a stock-settings condition and is absent from a plain
     * `/product/create` render, so the premise failed against a page that WAS in Arabic.
     */
    private function assertArabicPage(string $body): void
    {
        $this->assertStringContainsString('الانتقال إلى المحتوى الرئيسي', $body,
            'premise: the page did not render in Arabic at all — `SetLocate` reads '
            . "Session::get('LANGUAGE') and overwrites whatever the test body set, so an Arabic "
            . 'assertion against an English page is the inverted-absence trap');
    }

    private function productIdFor($store, User $merchant): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'J61 Product',
            'slug' => 'j61-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 5,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ══════════════════════════════════════════════════════════ THE SHIPPED STATE — NOTHING SHOWS

    /** THE PREMISE: the application really ships with no business types. */
    /**
     * INVERTED 2026-12-06. This read `test_the_shipped_allowlist_is_empty` and was the premise for
     * every "nothing renders" case below.
     *
     * **THE PREMISE MOVED TO THE CASES THAT NEED IT, AND THAT IS THE IMPORTANT HALF OF THIS
     * INVERSION.** Two cases below asserted that nothing renders *"while the allowlist is empty"*
     * and relied on this one for the emptiness; the shipped list is now populated, and those two
     * still passed — because the fixture store has chosen no type, so the region is hidden for a
     * different reason than the one their names give. They now stage the empty list themselves.
     * That is CLAUDE.md §3's four-ways-to-pass-for-the-wrong-reason arriving at the moment a
     * premise changes under a test that did not name it.
     */
    public function test_the_shipped_allowlist_is_populated(): void
    {
        $types = BusinessTypeRegistry::types();

        $this->assertNotSame([], $types,
            'the shipped business-type list is empty again, so the chooser and both product forms '
            . 'offer nothing at all -- with no error anywhere');

        $this->assertContains('general', $types,
            'the general fallback is gone, so a merchant whose trade is unlisted can choose '
            . 'nothing');

        foreach ($types as $type) {
            $this->assertNotSame('', BusinessTypeRegistry::labelFor($type));
            $this->assertNotSame([], BusinessTypeRegistry::templatesFor($type));
        }
    }

    /**
     * THE SHIPPED LIST REACHES BOTH PRODUCT FORMS, in English and Arabic, with the shipped strings.
     *
     * The positive half of the inversion, and the case the emptiness could never have: a merchant
     * who chooses `groceries` is offered the packaged-food template and sees its own words, not a
     * dotted key and not humanised English on the Arabic page.
     */
    public function test_a_shipped_type_reaches_both_product_forms_in_both_languages(): void
    {
        $f = $this->merchantWithAProductForm();
        $productId = $this->productIdFor($f['store'], $f['merchant']);

        $this->chooseType($f['store'], $f['merchant'], 'groceries');

        foreach (['/product/create', '/product/' . $productId . '/edit'] as $path) {
            $body = $this->formBody($f['merchant'], $path);

            $this->assertStringContainsString('business_type_template', $body, $path);
            $this->assertStringContainsString('data-ss-business-type="groceries"', $body, $path);
            $this->assertStringContainsString('Packaged food', $body,
                $path . ': the template is offered without its English name');
            $this->assertStringNotContainsString('business_type.', $body,
                $path . ': a dotted translation key reached the page');
        }

        $arabic = $this->formBody($f['merchant'], '/product/create', 'ar');

        $this->assertArabicPage($arabic);

        $this->assertStringContainsString('مواد غذائية معلّبة', $arabic,
            'the Arabic product form shows the template in English or as a key. `labelFor()` '
            . 'humanises a name it cannot translate, so a missing Arabic string renders readable '
            . 'English words with no error and no log line -- which is exactly what this asserts '
            . 'against');

        $this->assertStringNotContainsString('Packaged food', $arabic,
            'the English template name is on the Arabic form, so the Arabic group file is not '
            . 'being read at all');
    }

    /**
     * WITH THE ALLOWLIST EMPTY, NEITHER PRODUCT FORM CARRIES THE REGION — and both forms render.
     *
     * The status assertions inside `formBody()` are what separate this from the three ways the
     * absence is satisfied for the wrong reason.
     */
    public function test_neither_product_form_offers_a_template_while_the_allowlist_is_empty(): void
    {
        $f = $this->merchantWithAProductForm();
        $productId = $this->productIdFor($f['store'], $f['merchant']);

        /* STAGED HERE SINCE 2026-12-06, when the shipped list stopped being empty. Before that this
           case leant on `test_the_shipped_allowlist_is_empty` for its premise and kept passing
           after that premise went away -- for the unrelated reason that the fixture store has
           chosen no type. A case must stage the condition its own name states. */
        $this->withOwnerSuppliedTypes([]);
        $this->chooseType($f['store'], $f['merchant'], 'groceries');

        $this->assertSame([], BusinessTypeRegistry::types(),
            'premise: the allowlist is not empty, so this case is not measuring what it says');

        foreach (['/product/create', '/product/' . $productId . '/edit'] as $path) {
            $body = $this->formBody($f['merchant'], $path);

            foreach (['business_type_template', 'data-ss-business-type', 'Product template'] as $needle) {
                $this->assertStringNotContainsString($needle, $body,
                    $path . ': the template region rendered `' . $needle . '` with no business type '
                    . 'configured. `J61` authorises the mechanism and withholds the taxonomy, so a '
                    . 'control with nothing in it is a promise the product cannot keep.');
            }
        }
    }

    /** The same on the Arabic form, because a view can be conditional in one direction only. */
    public function test_the_arabic_product_form_offers_no_template_either(): void
    {
        $f = $this->merchantWithAProductForm();

        // See the English case: the emptiness is staged here rather than assumed.
        $this->withOwnerSuppliedTypes([]);
        $this->chooseType($f['store'], $f['merchant'], 'groceries');

        $body = $this->formBody($f['merchant'], '/product/create', 'ar');

        $this->assertArabicPage($body);

        $this->assertStringNotContainsString('business_type_template', $body);
        $this->assertStringNotContainsString('قالب المنتج', $body,
            'the Arabic label rendered with no business type configured');
    }

    /** A store that has chosen nothing gets no region even once the owner HAS configured a type. */
    public function test_a_store_that_has_chosen_no_type_gets_no_region(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $this->assertSame(['example_trade'], BusinessTypeRegistry::types(),
            'premise: the owner-supplied type did not reach the registry, so this case is the same '
            . 'as the empty-allowlist one');

        $body = $this->formBody($f['merchant'], '/product/create');

        $this->assertStringNotContainsString('business_type_template', $body,
            'the region rendered for a store that has chosen no business type, so the control '
            . 'offers templates from a trade this merchant never claimed');
    }

    /**
     * AND A TYPE THE OWNER HAS SINCE REMOVED STOPS BEING SERVED — the case that makes
     * `forStore()`'s re-validation load-bearing.
     *
     * Without it the allowlist would be a one-time validation and every configuration change would
     * leave dangling references behind it.
     */
    public function test_a_type_removed_from_the_allowlist_stops_being_offered(): void
    {
        $f = $this->merchantWithAProductForm();

        $this->withOwnerSuppliedTypes(self::FIXTURE);
        $this->chooseType($f['store'], $f['merchant'], 'example_trade');

        $this->assertStringContainsString('business_type_template',
            $this->formBody($f['merchant'], '/product/create'),
            'premise: the region does not render even while the type IS on the list, so its '
            . 'disappearance below proves nothing');

        /*
         * THE OWNER REMOVES THAT ONE TYPE AND KEEPS ANOTHER. The stored `settings` row is untouched.
         *
         * NOT `[]`, AND A SURVIVING MUTANT IS WHY. `forStore()` short-circuits BEFORE the query
         * when the whole list is empty — a deliberate saving on a path the product form takes on
         * every render — so emptying the list exercised the short-circuit and NOT the
         * re-validation. A mutation that replaced `isKnown($stored) ? ... : null` with "any
         * non-empty stored string" therefore SURVIVED, measured 2026-12-02.
         *
         * The input that makes the two behaviours disagree is a NON-EMPTY list that no longer
         * contains the stored value: the query runs, and only the re-validation refuses. Skill
         * §6.9 — ask what input separates the readings rather than weakening the mutation.
         */
        $this->withOwnerSuppliedTypes([
            'second_example' => ['templates' => ['another_template' => ['fields' => []]]],
        ]);

        $this->assertSame(['second_example'], BusinessTypeRegistry::types(),
            'premise: the list is now EMPTY, so `forStore()` short-circuits before its query and '
            . 'this case measures the short-circuit instead of the re-validation it is about');

        $this->assertSame(
            'example_trade',
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value'),
            'premise: the stored row went away by itself, so this case is not about re-validation'
        );

        $this->assertNull(BusinessTypeRegistry::forStore($f['store']->id),
            'a stored business type the owner has removed is still being served');

        $this->assertStringNotContainsString('business_type_template',
            $this->formBody($f['merchant'], '/product/create'),
            'the region still renders for a business type the owner removed from the allowlist'
        );
    }

    // ══════════════════════════════════════════════════ THE OTHER DIRECTION — IT WORKS WHEN FILLED

    /**
     * WITH A TYPE CONFIGURED AND CHOSEN, BOTH FORMS CARRY THE REGION, ITS TEMPLATE AND ITS HELP.
     *
     * This is what makes every absence above an assertion. It also proves the `aria-describedby`
     * association, because an instruction nothing references is announced by no screen reader —
     * the rule `<x-ss.field-help>` exists for.
     */
    public function test_both_forms_offer_the_owners_template_once_one_is_configured(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes(self::FIXTURE);
        $this->chooseType($f['store'], $f['merchant'], 'example_trade');

        $productId = $this->productIdFor($f['store'], $f['merchant']);

        foreach (['/product/create', '/product/' . $productId . '/edit'] as $path) {
            $body = $this->formBody($f['merchant'], $path);

            $this->assertStringContainsString('name="business_type_template"', $body,
                $path . ': the template control is absent although the owner configured a type and '
                . 'the store chose it, so the architecture is not reachable from the product form');

            $this->assertStringContainsString('data-ss-business-type="example_trade"', $body,
                $path . ': the region does not say which business type it is serving');

            $this->assertStringContainsString('value="example_template"', $body,
                $path . ': the configured template is not offered');

            $this->assertStringContainsString('Product template', $body,
                $path . ': the control has no label');

            $this->assertStringContainsString('aria-describedby="business_type_template-help"', $body,
                $path . ': the instruction is not associated with the control, so it is announced '
                . 'by no screen reader');

            $this->assertStringContainsString('id="business_type_template-help"', $body,
                $path . ': the `aria-describedby` points at nothing, which is worse than silence '
                . 'because a reader announces neither');

            $this->assertStringContainsString('Example Field One', $body,
                $path . ': the template\'s field names are not carried, so "product template" '
                . 'names nothing a merchant can read');
        }
    }

    /** And the Arabic form carries the Arabic strings, not the English ones. */
    public function test_the_arabic_form_carries_the_arabic_strings(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes(self::FIXTURE);
        $this->chooseType($f['store'], $f['merchant'], 'example_trade');

        $body = $this->formBody($f['merchant'], '/product/create', 'ar');

        $this->assertArabicPage($body);

        $this->assertStringContainsString('name="business_type_template"', $body,
            'premise: the region is absent on the Arabic form, so the string assertions below are '
            . 'about nothing');

        $this->assertStringContainsString('قالب المنتج', $body,
            'the Arabic label is missing, so an Arabic-reading merchant is shown the English one — '
            . 'which `__()` produces silently for a missing key');

        $this->assertStringContainsString('بدون قالب', $body,
            'the "no template" option is not translated');

        $this->assertStringNotContainsString('Product template', $body,
            'the English label is on the Arabic page, so `__()` fell back to the key');
    }

    /**
     * THE REGION NEVER ARRIVES AS A SECOND TENANT'S TRADE.
     *
     * Store B chooses a type; store A's merchant opens their own product form. `Setting` is NOT in
     * `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate for anybody —
     * the read's own `where('store_id', ...)` is the whole of it, and this case is what proves that
     * predicate is really there rather than the scope appearing to do it.
     */
    public function test_another_stores_chosen_type_does_not_reach_this_form(): void
    {
        $f = $this->merchantWithAProductForm();

        [$otherMerchant, $otherStore] = $this->makeTenant();
        $this->withOwnerSuppliedTypes(self::FIXTURE);
        $this->chooseType($otherStore, User::find($otherMerchant->id), 'example_trade');

        $this->assertSame('example_trade', BusinessTypeRegistry::forStore($otherStore->id),
            'premise: the other store does not actually hold the type, so the refusal below is '
            . 'about nothing');

        $this->assertNull(BusinessTypeRegistry::forStore($f['store']->id),
            'another store\'s business type was served for this store');

        $this->assertStringNotContainsString('business_type_template',
            $this->formBody($f['merchant'], '/product/create'),
            'the product form offers templates from a trade a DIFFERENT merchant claimed');
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE WRITER

    /**
     * THE WRITER IS BUILT, GATED AND — WHILE THE LIST IS EMPTY — CLOSED, which is the `J31` posture
     * this decision was told to copy.
     */
    /**
     * THE WRITER REFUSES WHAT IS NOT ON THE LIST — with a DIFFERENT reason for an empty list than
     * for an unlisted value, because they are opposite facts.
     *
     * Inverted 2026-12-06: this read `..._while_the_allowlist_is_empty` and only drove the empty
     * case. Both are now driven, and the shipped list is what the second one is measured against.
     */
    public function test_the_writer_refuses_every_value_that_is_not_on_the_list(): void
    {
        $f = $this->merchantWithAProductForm();

        // THE SHIPPED LIST: a value that is not a configured trade is refused as unlisted.
        foreach (['example_trade', '', 'GROCERIES', 'groceries '] as $candidate) {
            $this->assertSame(
                BusinessTypeRegistry::NOT_ON_THE_LIST,
                BusinessTypeRegistry::rememberForStore($f['store']->id, $candidate, $f['merchant']->id),
                'the writer accepted ' . var_export($candidate, true) . ', which is not a '
                . 'configured business type'
            );
        }

        // AND WITH NO LIST AT ALL the reason is the other one -- a deployer's problem, not the
        // merchant's, and the two must not share a message.
        $this->withOwnerSuppliedTypes([]);

        foreach (['example_trade', '', 'groceries'] as $candidate) {
            $this->assertSame(
                BusinessTypeRegistry::NONE_CONFIGURED,
                BusinessTypeRegistry::rememberForStore($f['store']->id, $candidate, $f['merchant']->id),
                'the writer accepted ' . var_export($candidate, true) . ' with no allowlist'
            );
        }

        $this->assertSame(0,
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->count(),
            'a refused business type was nonetheless written to `settings`'
        );
    }

    /** And it stores an owner-configured one, which is the half that makes the refusal meaningful. */
    public function test_the_writer_stores_an_owner_configured_type(): void
    {
        $f = $this->merchantWithAProductForm();
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $this->assertSame('',
            BusinessTypeRegistry::rememberForStore($f['store']->id, 'example_trade', $f['merchant']->id),
            'the writer refused a type the owner configured, so the mechanism is not extensible');

        $this->assertSame('example_trade',
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value'),
            'nothing was stored');

        $this->assertSame(
            BusinessTypeRegistry::NOT_ON_THE_LIST,
            BusinessTypeRegistry::rememberForStore($f['store']->id, 'some_other_trade', $f['merchant']->id),
            'a type that is not on the list was accepted'
        );

        $this->assertSame('example_trade',
            DB::table('settings')->where('store_id', $f['store']->id)
                ->where('name', config('business_types.setting_name'))->value('value'),
            'the refused write overwrote the stored value anyway, so a refusal is destructive'
        );
    }
}
