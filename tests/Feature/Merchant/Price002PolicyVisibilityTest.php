<?php

namespace Tests\Feature\Merchant;

use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `PRICE-003` — THE SELECTED POLICY IS VISIBLE AND UNDERSTANDABLE, IN BOTH LANGUAGES.
 * =================================================================================================
 *
 * AUTHORITY: owner Decision 4 (`docs/development/OWNER-DECISIONS-2026-12-05.md` §4) —
 * *"**Make the selected policy visible and understandable.** Use **deterministic explicit
 * priorities.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT "VISIBLE AND UNDERSTANDABLE" HAD TO MEAN HERE, AND WHY IT IS THREE FACTS AND NOT ONE
 * -------------------------------------------------------------------------------------------------
 * The panel already offered the two radios before this slice. What it could not say is the thing
 * the two-regime default creates: a store on `STACK_ALL` because a merchant CHOSE it and a store
 * on `STACK_ALL` because nobody ever looked are charged the same and are not the same situation.
 * The ruling retains the legacy behaviour *"only as an explicit compatibility policy"*, so the
 * panel has to distinguish them. Three facts, because a merchant cannot act on fewer:
 *
 *   1. WHICH rule is in force          — `DiscountStackPolicy::modeFor()`, i.e. what is charged.
 *   2. WHETHER anybody chose it        — `regimeFor()`: *Legacy compatibility* or *Your choice*.
 *   3. WHAT IT DOES to a basket        — in money, on a worked example, and the ranking numbered.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE TRAP THIS FILE EXISTS TO PIN: THE PANEL MUST NOT PRESELECT THE NEW DEFAULT
 * -------------------------------------------------------------------------------------------------
 * `NEW_CONFIGURATION_DEFAULT` is `HIGHEST_PRIORITY_ONLY`, and the obvious reading of *"default to
 * HIGHEST_PRIORITY_ONLY"* is to preselect that radio. For a store in the compatibility regime that
 * would show a merchant a control set to a rule their shoppers are **not** being charged under —
 * a screen and a charge that disagree, which is the failure this codebase has already paid for at
 * the coupon preview (P1-ORD-01 review item (A)). So the radio shows the EFFECTIVE mode and the
 * new default is OFFERED in prose, where it can say that saving is what makes it take effect.
 * `test_the_panel_does_not_preselect_a_rule_the_store_is_not_charging_under` is that pin.
 *
 * @see \App\Support\Commerce\DiscountStackPolicy
 * @see \Tests\Feature\Merchant\DiscountStackSettingTest  the writer and its permission gate
 * @see \Tests\Feature\Commerce\Price002StackingRegimeTest the regime vocabulary itself
 */
final class Price002PolicyVisibilityTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        Cache::flush();
    }

    /*
    |--------------------------------------------------------------------------
    | 1. WHICH RULE, AND WHETHER ANYBODY CHOSE IT
    |--------------------------------------------------------------------------
    */

    /** A store nobody configured is told so, by name, and told its prices have not changed. */
    public function test_a_compatibility_store_is_told_nobody_chose_its_rule(): void
    {
        $content = $this->panel();

        $this->assertStringContainsString('Active rule', $content,
            'the panel does not name the rule in force. A merchant looking at two radios cannot '
            . 'tell which one their shoppers are being charged under.');

        $this->assertStringContainsString('Legacy compatibility', $content,
            'the panel does not say that this store is on the RETAINED compatibility policy '
            . 'rather than on a rule somebody chose. The ruling keeps STACK_ALL "only as an '
            . 'explicit compatibility policy", which is a label as much as a behaviour.');

        $this->assertStringContainsString('Nobody has chosen a discount rule for this store yet', $content,
            'the panel does not explain the compatibility regime in plain language.');

        /*
         * KEYED WITHOUT THE APOSTROPHE, and that is not a convenience. `{{ }}` escapes, so the
         * string renders as `Your shoppers&#039; prices have not changed` -- the first draft of
         * this case asserted the source spelling and failed against a CORRECT panel, which is the
         * census-reads-the-wrong-document trap `CLAUDE.md` §3 records one level down. The escaping
         * is asserted separately below, because it is the behaviour wanted and not an obstacle.
         */
        $this->assertStringContainsString('prices have not changed', $content,
            'the panel does not reassure the merchant on the one point the owner named first: no '
            . 'existing store experiences an unannounced price increase.');

        $this->assertStringContainsString('shoppers&#039; prices', $content,
            'the apostrophe is no longer HTML-escaped, so this sentence is being emitted through '
            . 'an unescaped directive. `UnescapedOutputCensusTest` reads this view.');

        $this->assertStringNotContainsString('Your choice', $content,
            'an unconfigured store was told the rule was its own choice.');
    }

    /** And a store that DID choose is told that, and not told it is on the compatibility policy. */
    public function test_an_explicitly_configured_store_is_told_the_rule_is_its_own_choice(): void
    {
        foreach ([DiscountStackPolicy::STACK_ALL, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY] as $mode) {
            $this->storeMode($mode);

            $content = $this->panel();

            $this->assertStringContainsString('Your choice', $content,
                "a store explicitly configured for `$mode` was not told the rule is its own.");
            $this->assertStringNotContainsString('Legacy compatibility', $content,
                "a store explicitly configured for `$mode` was labelled as being on the retained "
                . 'compatibility policy. That is the distinction the whole two-regime default '
                . 'exists to make, and getting it backwards tells the merchant their saved choice '
                . 'was never recorded.');
            $this->assertStringNotContainsString('Nobody has chosen a discount rule', $content);
        }
    }

    /**
     * AN UNREADABLE ROW IS THE COMPATIBILITY POLICY, NOT A CHOICE.
     *
     * The engine reads such a row as `STACK_ALL`, so announcing it as the merchant's selection
     * would state a rule that is not being applied.
     */
    public function test_an_unreadable_row_is_shown_as_the_compatibility_policy(): void
    {
        $this->storeMode('one_discount_only_please');

        $content = $this->panel();

        $this->assertStringContainsString('Legacy compatibility', $content);
        $this->assertStringNotContainsString('Your choice', $content);
    }

    /**
     * THE NAMED RULE IS THE RULE THE ENGINE CHARGES UNDER — asserted against a real charge.
     *
     * A label assertion on its own is satisfied by a panel that names whatever it likes. This case
     * reads the panel AND prices the product, in both regimes, so the two cannot drift.
     */
    public function test_the_rule_the_panel_names_is_the_rule_the_engine_charges(): void
    {
        $product = $this->catalogue();

        // COMPATIBILITY: the panel names "combine every discount", the engine compounds to 72.00.
        $compat = $this->panel();
        $this->assertStringContainsString('Combine every discount that applies', $compat);
        $this->assertSame(72.00, $this->charged($product),
            'premise: the compatibility regime compounds the campaign onto the sale price.');

        // EXPLICIT: the panel names "only the highest-ranked", the engine charges 90.00.
        $this->storeMode(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $explicit = $this->panel();
        $this->assertMatchesRegularExpression(
            '/Active rule[^<]*:?\s*(<[^>]*>\s*)*Apply only the highest-ranked discount/',
            preg_replace('/\s+/', ' ', $explicit),
            'the panel does not name "Apply only the highest-ranked discount" as the ACTIVE rule '
            . 'for a store configured for it. Both labels appear on the page as radio labels, so '
            . 'the assertion is keyed on the active-rule line and not on the string existing.'
        );
        $this->assertSame(90.00, $this->charged($product),
            'the engine does not charge what the panel just announced.');
    }

    /**
     * AND THE PANEL DOES NOT PRESELECT A RULE THE STORE IS NOT CHARGING UNDER.
     *
     * See this class's docblock: the new-configuration default is `HIGHEST_PRIORITY_ONLY`, and
     * preselecting it for a compatibility store would show a control disagreeing with the charge.
     */
    public function test_the_panel_does_not_preselect_a_rule_the_store_is_not_charging_under(): void
    {
        $content = $this->panel();

        $this->assertTrue(
            $this->radioIsChecked($content, DiscountStackPolicy::STACK_ALL),
            'the compatibility store\'s panel does not have the rule it is CHARGING under '
            . 'selected. A merchant who presses Save without touching anything would then change '
            . 'their shoppers\' prices by accident.'
        );
        $this->assertFalse(
            $this->radioIsChecked($content, DiscountStackPolicy::HIGHEST_PRIORITY_ONLY),
            'the panel preselected the NEW-configuration default for a store that is not being '
            . 'charged under it, so the control and the charge disagree.'
        );

        // AND the recommendation is still offered, in prose, with what makes it take effect.
        $this->assertStringContainsString('we recommend applying only the highest-ranked discount', $content,
            'the new-configuration default is neither preselected nor offered, so the ruling\'s '
            . 'second sentence is invisible to the merchant setting a store up today.');
        $this->assertStringContainsString('save to make it take effect', $content);
    }

    /*
    |--------------------------------------------------------------------------
    | 2. DETERMINISTIC EXPLICIT PRIORITIES, MADE READABLE
    |--------------------------------------------------------------------------
    */

    /**
     * THE FIVE LAYERS ARE LISTED, IN THE ENGINE'S OWN DECLARED ORDER.
     *
     * Rendered from `declaredOrder(LAYERS)`, so the list a merchant reads cannot drift from the
     * table `appliesWith()` consults. The assertion is on the ORDER and not merely on presence:
     * a ranking shown in the wrong order is worse than none.
     */
    public function test_the_declared_priority_is_listed_in_the_engines_own_order(): void
    {
        $content = $this->panel();

        $this->assertStringContainsString('Your discount ranking, highest first', $content);

        $expected = [
            'A price list or quantity tier',
            'A flash sale campaign',
            'A product sale price',
            'A pricing rule',
            'A coupon',
        ];

        $positions = [];
        foreach ($expected as $label) {
            $at = strpos($content, $label);
            $this->assertNotFalse($at, "the ranking does not name `$label`, so the priority is "
                . 'stated in the code and nowhere a merchant can read it.');
            $positions[$label] = $at;
        }

        $sorted = $positions;
        asort($sorted);

        $this->assertSame(
            array_keys($positions),
            array_keys($sorted),
            'the ranking is rendered in a different order from DiscountStackPolicy::PRIORITY. The '
            . 'order is what the rule consults, so a list in another order tells the merchant the '
            . 'opposite of what their store does. Rendered: ' . json_encode(array_keys($sorted))
        );

        // The count, so a layer added to the engine and not to the panel is a red test.
        $this->assertCount(
            count(DiscountStackPolicy::LAYERS),
            $expected,
            'the engine knows a different number of layers from the number this panel lists.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. BILINGUAL
    |--------------------------------------------------------------------------
    */

    /**
     * AN ARABIC MERCHANT READS THE WHOLE STATUS BLOCK IN ARABIC.
     *
     * The CONTROL comes first and is the reason this proves a translation rather than a language
     * switch: `Discount Rules` is already in `ar.json`, so if the switch were inert the control
     * would come back English and say so, and the real assertions below could not be read as a
     * missing key. Same door, same session language — the pattern
     * `DiscountStackSettingTest::test_an_arabic_merchant_reads_the_no_store_refusal_in_arabic`
     * records.
     */
    public function test_an_arabic_merchant_reads_the_active_policy_in_arabic(): void
    {
        $english = ['Active rule', 'Legacy compatibility', 'Your discount ranking, highest first',
            'A price list or quantity tier', 'A coupon'];

        /* PREMISE: in English this panel really does carry those strings. */
        $en = $this->panel('en');
        foreach ($english as $needle) {
            $this->assertStringContainsString($needle, $en, "premise: `$needle` is on the English panel.");
        }

        $ar = $this->panel('ar');

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar,
            'premise: the language switch did not reach this panel at all, so a missing key and '
            . 'an inert switch cannot be told apart below.');

        foreach ($english as $needle) {
            $this->assertStringNotContainsString($needle, $ar, sprintf(
                'an Arabic merchant reads the raw English `%s`: the string is missing from '
                . 'resources/lang/ar.json, so __() fell back to its own key.', $needle
            ));
        }

        foreach ([
            'القاعدة المطبَّقة',
            'توافق مع الإعداد السابق',
            'ترتيب خصوماتك، الأعلى أولاً',
            'قائمة أسعار أو شريحة كمية',
            'قسيمة خصم',
        ] as $arabic) {
            $this->assertStringContainsString($arabic, $ar,
                "the Arabic panel does not carry `$arabic`.");
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /** The rendered discount tab, through the shared settings-tab machinery. */
    private function panel(string $language = 'en'): string
    {
        $response = $this->actingAs(User::find($this->merchant->id))
            ->withSession(['LANGUAGE' => $language])
            ->post('/setting-form', ['tab_type' => 'discount_setting']);

        $this->assertSame(200, $response->getStatusCode(),
            'the discount tab did not render, so every assertion about it is vacuous.');

        $json = json_decode($response->getContent(), true);

        $this->assertTrue((bool) ($json['is_success'] ?? false),
            'the discount panel came back as a refusal: ' . ($json['msg'] ?? ''));

        $content = (string) ($json['data']['content'] ?? '');

        $this->assertNotSame('', $content, 'the discount panel rendered empty.');

        return $content;
    }

    /**
     * Is the radio carrying `$value` rendered with the bare `checked` attribute?
     *
     * Keyed on the INPUT element that carries the value, not on the string `checked` existing
     * somewhere on the page — the panel has two radios and one of them is always checked, so a
     * page-wide search answers true for both and proves nothing.
     */
    private function radioIsChecked(string $content, string $value): bool
    {
        $at = strpos($content, 'value="' . $value . '"');

        $this->assertNotFalse($at, "premise: the panel offers the `$value` option at all.");

        $open = strrpos(substr($content, 0, $at), '<input');
        $close = strpos($content, '>', $at);

        $this->assertNotFalse($open, 'premise: the value sits inside an <input>.');

        return str_contains(substr($content, $open, $close - $open), 'checked');
    }

    private function charged(Product $product): float
    {
        Cache::flush();

        return round((float) Product::ProductPrice($this->store->slug, $product->id), 2);
    }

    /** 100.00 list, 80.00 sale price, a live 10% campaign — the shape the two regimes differ on. */
    private function catalogue(): Product
    {
        $product = Product::forceCreate([
            'name' => 'Vis widget', 'slug' => 'vis-' . strtolower(substr(uniqid(), -10)),
            'price' => 100.00, 'sale_price' => 80.00, 'product_stock' => 500,
            'track_stock' => 0, 'variant_product' => 0, 'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id,
        ]);

        FlashSale::forceCreate([
            'name' => 'Vis campaign', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => 'percentage', 'discount_amount' => 10.0, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $this->merchant->id, 'store_id' => $this->store->id,
        ]);

        Cache::flush();

        return $product;
    }

    private function storeMode(string $value): void
    {
        Setting::query()->where('store_id', $this->store->id)
            ->where('name', DiscountStackPolicy::SETTING)->delete();

        $setting = new Setting();
        $setting->forceFill([
            'name' => DiscountStackPolicy::SETTING, 'value' => $value,
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id,
        ])->save();

        Cache::flush();
    }
}
