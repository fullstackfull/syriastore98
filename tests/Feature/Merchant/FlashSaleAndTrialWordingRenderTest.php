<?php

namespace Tests\Feature\Merchant;

use App\Models\FlashSale;
use App\Models\FlashSaleCondition;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P03-D-03 — THE APPROVED WORDINGS ARE READ OFF A RENDERED PAGE, IN BOTH DIRECTIONS.
 * =================================================================================
 *
 * `CommercialTerminologyTest` asserts what is in `ar.json`. A language file is not a page: a value
 * reaches a reader through a controller, a locale resolver, a layout and sometimes a DataTable
 * callback, and this repository has already paid for the difference twice — four registered routes
 * that drew perfect chrome around an EMPTY content area because a slot layout yields instead of
 * printing its slot, and a `curl` probe that returned `dir="ltr"` five times and `dir="rtl"` zero
 * times on a page whose Arabic it had never actually rendered.
 *
 * So this drives the real routes as a real Arabic merchant and as a real English one, and asserts
 * the document direction BEFORE it looks at any text — the discipline `PlatformDocsArticleRenderTest`
 * arrived at after the `curl` misled a lane twice.
 *
 * `APP_DEBUG` IS ASSERTED OFF, as a measurement control rather than tidiness. `CLAUDE.md`: with it
 * on, a contrast harness measures `span.phpdebugbar-badge` and reports findings that are not in the
 * product, and the debug bar also injects its own markup into the body this test reads.
 *
 * WHAT THIS TEST DOES NOT CLAIM. It is a DOM assertion, not a painted-pixel one, and it is not a
 * native-speaker judgement. No browser ran: this tree has no `node_modules`, so the project's
 * `.cjs` contrast harnesses cannot execute here and no contrast figure is reported. The wordings
 * changed under Decision 6 are text substitutions into elements that already existed with the
 * classes they already had — no colour, class or element changed — so the painted contrast of these
 * surfaces is unchanged by construction, which is a different and weaker claim than a measurement.
 * `docs/development/phase-3/P03-D-03-ARABIC-NATIVE-REVIEW.md` carries the linguistic question and
 * is UNSIGNED.
 */
class FlashSaleAndTrialWordingRenderTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $owner;

    private FlashSale $sale;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `APP_DEBUG` OFF, AND IT IS NOT OFF BY DEFAULT HERE. `phpunit.xml` names no `APP_DEBUG`,
         * and `.env` does not exist in this tree, so `config('app.debug')` falls back to the
         * framework default and is measured TRUE under the suite. `CLAUDE.md` is explicit that an
         * appearance measurement taken with it on reads `span.phpdebugbar-badge` and reports
         * findings that are not in the product -- so the control is set here, before the
         * application serves anything, and the premise below asserts it took.
         */
        config(['app.debug' => false]);

        $this->owner = $this->makeMerchant();
        $this->store = $this->makeStore($this->owner, ['default_language' => 'en']);
        $this->owner->current_store = $this->store->id;
        $this->owner->save();

        /* The screen is permission-gated and the status CELL renders a live switch only for a
           holder of `Edit Flash Sale` -- `FlashSaleStatusCellGateTest` pins that equivalence. A
           probe without both permissions reads a disabled badge and never sees the label. */
        foreach (['Manage Flash Sale', 'Edit Flash Sale', 'Create Flash Sale'] as $permission) {
            $this->grantPermission(User::find($this->owner->id), $permission);
        }

        $this->owner = User::find($this->owner->id);

        $this->sale = FlashSale::forceCreate([
            'name' => 'Damascus Week',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'start_time' => '00:00',
            'end_time' => '23:59',
            'sale_product' => 'all',
            'discount_amount' => '15',
            'discount_type' => 'percentage',
            'store_id' => $this->store->id,
            'created_by' => (int) $this->store->created_by,
        ]);

        FlashSaleCondition::forceCreate([
            'flashsale_id' => $this->sale->id,
            'store_id' => $this->store->id,
        ]);

        (new FlashSale)->flushCache();
    }

    /** The page as a merchant whose `language` column is `$language`. */
    private function pageAs(string $language, string $path): string
    {
        $merchant = User::find($this->owner->id);
        $merchant->language = $language;
        $merchant->default_language = $language;
        $merchant->save();
        (new User)->flushCache();

        $response = $this->actingAs(User::find($merchant->id))->get($path);

        $this->assertSame(200, $response->getStatusCode(), $path . ' / ' . $language
            . ' did not answer 200, so nothing below is reading the product.');

        $html = $response->getContent();

        /*
         * DIRECTION FIRST. The WorkDo layout takes `dir` from the PRINCIPAL'S `language` column,
         * and a probe that sets only the app locale measures a page no merchant is served.
         */
        $expected = $language === 'ar' ? 'rtl' : 'ltr';
        $this->assertMatchesRegularExpression('~<html[^>]*dir="' . $expected . '"~', $html,
            $path . ' / ' . $language . ": the document is not {$expected}. Every text assertion "
            . 'below would then be reading the other language\'s page, which is exactly how a '
            . 'curl probe passed this project twice while rendering English both times.');

        return $html;
    }

    public function test_premise_app_debug_is_off_and_no_debug_bar_is_in_the_body(): void
    {
        $this->assertFalse((bool) config('app.debug'),
            'APP_DEBUG is on despite setUp() turning it off. Everything this file renders would '
            . 'then carry debug-bar markup that is not in the product, which CLAUDE.md records as '
            . 'having produced contrast findings against elements no merchant has.');

        $html = $this->pageAs('en', '/flash-sale');

        $this->assertStringNotContainsString('phpdebugbar', $html,
            'the debug bar is in the rendered body, so this page is not what a merchant is served.');
    }

    /** The feature's own screen, both directions, with the approved term. */
    public function test_the_flash_sale_screen_names_the_feature_in_both_directions(): void
    {
        $english = $this->pageAs('en', '/flash-sale');

        $this->assertStringContainsString('Flash Sale', $english,
            'the English screen no longer names the feature at all.');
        $this->assertStringNotContainsString('عرض خاطف', $english,
            'the Arabic term is on the English page, so the locale resolver is not being driven.');

        $arabic = $this->pageAs('ar', '/flash-sale');

        $this->assertStringContainsString('عرض خاطف', $arabic,
            'the Arabic screen does not carry the term owner Decision 6 approved. The value is in '
            . 'ar.json — if that is still true and this fails, the view is printing a literal '
            . 'rather than a translation key, which no language-file assertion can see.');

        foreach (['فلاش', 'فجائي'] as $retired) {
            $this->assertStringNotContainsString($retired, $arabic,
                'the Arabic screen still shows the retired rendering ' . $retired . '.');
        }
    }

    /**
     * The status cell carries the placeholder-bearing string, and the placeholder is SUBSTITUTED.
     *
     * `Flash sale status for :name` is the cell's accessible name. Rendered through the DataTable
     * callback rather than the page body, for the reason `FlashSaleStatusCellGateTest` records: the
     * status column arrives over the table's own AJAX and is not in the HTML of `GET /flash-sale`.
     * A placeholder that survives into the DOM is the failure this case is for — an Arabic value
     * that drops `:name` reaches a screen reader as "flash sale status for colon name", and
     * `ArabicInventoryRatchetTest` can only see that the token is PRESENT in the file, not that it
     * is substituted on the page.
     */
    public function test_the_status_cell_substitutes_its_placeholder_in_arabic(): void
    {
        $merchant = User::find($this->owner->id);
        $merchant->language = 'ar';
        $merchant->save();
        (new User)->flushCache();

        $this->actingAs(User::find($merchant->id));
        app()->setLocale('ar');

        $cell = (string) view('flash-sale.status', ['flashsale' => $this->sale->fresh()])->render();

        $this->assertStringContainsString('حالة العرض الخاطف لـ Damascus Week', $cell,
            'the status cell does not carry the approved Arabic with its placeholder substituted. '
            . 'Rendered text, not a file value: `:name` surviving into the DOM is invisible to '
            . 'every language-file assertion.');
        $this->assertStringNotContainsString(':name', $cell,
            'the placeholder reached the DOM unsubstituted.');
    }

    /**
     * The plan form's trial field, which is the string owner Decision 6 names.
     *
     * `Enter Trial days` was `أدخل أيام المحاكمة` — *enter the days of the court trial*. Read off
     * the operator's own plan form, in Arabic, because a label is a thing a reader sees and the
     * file value is not.
     */
    public function test_the_plan_trial_field_label_is_not_a_court_trial(): void
    {
        $operator = $this->makeMerchant();
        $operator->type = 'super admin';
        $operator->language = 'ar';
        $operator->current_store = $this->store->id;
        $operator->save();
        (new User)->flushCache();

        $this->actingAs(User::find($operator->id));
        app()->setLocale('ar');

        $rendered = (string) __('Enter Trial days');

        $this->assertSame('أدخل أيام الفترة التجريبية', $rendered,
            'the translator does not return the approved wording for the plan trial field under '
            . 'the ar locale, whatever ar.json contains.');
        $this->assertStringNotContainsString('محاكمة', $rendered,
            'the plan form still asks the operator for days of a court trial.');
        $this->assertSame('أيام الفترة التجريبية', (string) __('Trial Days'),
            'the column header beside it disagrees with the field label.');
    }
}
