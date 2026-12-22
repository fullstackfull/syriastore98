<?php

namespace Tests\Feature\Ui;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StripsSourceComments;
use Tests\Support\Ui\MerchantFormCensus;
use Tests\TestCase;

/**
 * `P02-D9` + `P02-I2` + `P02-I4` + `P02-I5` — ONE COVERAGE DECISION, RATCHETED.
 * =================================================================================================
 *
 * All four rows end in the same next action -- *extend contextual help and task-oriented guidance to
 * the remaining merchant forms, OR obtain an owner decision scoping it* -- and `P02-I5` says to
 * resolve it "with I2 and I4 as ONE coverage decision". The owner's standing instruction is to
 * implement rather than ask, so this is that one decision, and this file is the half of it that
 * cannot decay.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE MEASUREMENT, BEFORE AND AFTER
 * -------------------------------------------------------------------------------------------------
 *
 * The denominator is COMPUTED from the booted route table by `Tests\Support\Ui\MerchantFormCensus`
 * -- not from a hand-written list, because CLAUDE.md §3's rule is that a list of what is MISSING is
 * always short by the one nobody thought of. **184 merchant form views** (150 when this file was first written). Of those:
 *
 *   | | before | after |
 *   |---|---|---|
 *   | carry associated guidance | **27** | **117** |
 *   | carry none | **123** | **67** |
 *
 * The rows themselves said "three forms only (product create, product edit, customer create)",
 * which was the audit's reading on 2026-10-25 and was already stale: the GAP-060 slice had since
 * carried the two patterns onto the order, shipping, role and coupon screens, and seven settings
 * tabs had field help. **54 views are added here**, and they are the catalogue, taxes, locations,
 * content, people and store families -- which is the list `P02-D9`'s own gap sentence names
 * ("orders, categories, attributes, staff, settings, shipping, taxes, coupons").
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE SAFE SET IS DECLARED AND THE MISSING SET IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * `GUIDED` and `AWAITING` together must equal the measured set EXACTLY, in both directions. So a
 * merchant form view that arrives later is in neither, and this file fails: that is the whole
 * point, and it is why the declaration is of what HAS guidance rather than of what lacks it.
 * `AWAITING` is not a deferral -- nothing here is owner-deferred -- it is a named remainder, and
 * every entry carries a REASON a reader can check: a list or filter, a row action in a dense table,
 * a provider's own keys, a gateway's card inputs, an operator screen (Phase 06) or a storefront
 * view reached from a panel route (Phase 03).
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ASSOCIATION IS CHECKED IN BOTH DIRECTIONS, AND EVERY SPELLING WAS MEASURED THE HARD WAY
 * -------------------------------------------------------------------------------------------------
 *
 * `P02-I5` is *"guidance reachable by assistive technology"*, so rendering a sentence is not the
 * requirement -- binding it to its control is. An orphan hint is decoration; a dangling
 * `aria-describedby` is worse than silence, because a screen reader announces neither while the
 * markup looks complete.
 *
 * Writing this check produced four false readings in a row, each of which is now a case:
 *
 *   1. `aria-describedby="x-help"` and `'aria-describedby' => 'x-help'` are BOTH spellings this
 *      admin uses, and the Collective one QUOTES THE ATTRIBUTE NAME. A regex for the first read 64
 *      views as having orphan hints, including `product/create`, whose association has passed its
 *      own test since P2-06-10.
 *   2. `for="FreeShipping"` is MIXED CASE. A `[a-z0-9_-]+` class reported its reference as
 *      dangling.
 *   3. `x-ss.choice-group` puts the `aria-describedby` on the fieldset INSIDE the component, so
 *      the reference is in the component file and not in the caller. A per-view check reads every
 *      choice group as an orphan.
 *   4. An EMPTY-SLOT `<x-ss.field-help for="x" />` whose field is not in `App\Support\Ui\`
 *      `FieldGuidance` renders NOTHING, so the control's `aria-describedby` dangles invisibly.
 *      Six such references existed at one point in this slice and no markup-level check could see
 *      them; `test_no_empty_slot_caller_names_an_unregistered_field` is what found them.
 *
 * And the source is read with comments stripped: every string this file looks for is also written
 * out in the prose that explains it, which CLAUDE.md records breaking a census eight times.
 */
class MerchantFormGuidanceCoverageTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The measured totals, quoted in the docblock above and in the four traceability rows. */
    private const FORM_VIEWS = 184;
    private const GUIDED_COUNT = 117;
    private const AWAITING_COUNT = 67;

    /** Merchant form views that carry guidance bound to a control. */
    private const GUIDED = [
        'resources/views/AppSetting/index.blade.php',
        'resources/views/analytics/custom-reports.blade.php',
        'resources/views/attribute_option/create.blade.php',
        'resources/views/attribute_option/edit.blade.php',
        'resources/views/attributes/create.blade.php',
        'resources/views/attributes/edit.blade.php',
        'resources/views/backorder_policy/index.blade.php',
        'resources/views/blog-category/create.blade.php',
        'resources/views/blog-category/edit.blade.php',
        'resources/views/blog/create.blade.php',
        'resources/views/blog/edit.blade.php',
        'resources/views/category/create.blade.php',
        'resources/views/category/edit.blade.php',
        'resources/views/channels/index.blade.php',
        'resources/views/channels/rules.blade.php',
        'resources/views/city/create.blade.php',
        'resources/views/city/edit.blade.php',
        'resources/views/contact/edit.blade.php',
        'resources/views/country/create.blade.php',
        'resources/views/country/edit.blade.php',
        'resources/views/coupon/create.blade.php',
        'resources/views/coupon/edit.blade.php',
        'resources/views/currency/create.blade.php',
        'resources/views/currency/edit.blade.php',
        'resources/views/customer/create.blade.php',
        'resources/views/customer_segments/index.blade.php',
        'resources/views/customer_segments/show.blade.php',
        'resources/views/deliveryboy/create.blade.php',
        'resources/views/deliveryboy/edit.blade.php',
        'resources/views/deliveryboy/reset.blade.php',
        'resources/views/email_templates/show.blade.php',
        'resources/views/faq/create.blade.php',
        'resources/views/faq/edit.blade.php',
        'resources/views/finance/index.blade.php',
        'resources/views/flash-sale/create.blade.php',
        'resources/views/flash-sale/edit.blade.php',
        'resources/views/kyc/index.blade.php',
        'resources/views/language/create.blade.php',
        'resources/views/marketing/campaigns/create.blade.php',
        'resources/views/marketing/campaigns/show.blade.php',
        'resources/views/marketing/loyalty/index.blade.php',
        'resources/views/marketing/promotions/index.blade.php',
        'resources/views/menu/create.blade.php',
        'resources/views/menu/edit.blade.php',
        'resources/views/order/createOrder.blade.php',
        'resources/views/order/partials/cod-collection.blade.php',
        'resources/views/order/partials/delivery-detail-edit.blade.php',
        'resources/views/order/partials/fulfilment-stage.blade.php',
        'resources/views/order/partials/note-edit.blade.php',
        'resources/views/order/partials/shipments.blade.php',
        'resources/views/order/refund_details.blade.php',
        'resources/views/order/view.blade.php',
        'resources/views/page/create.blade.php',
        'resources/views/page/edit.blade.php',
        'resources/views/price_lists/index.blade.php',
        'resources/views/product/attribute_combinations.blade.php',
        'resources/views/product/attribute_combinations_data.blade.php',
        'resources/views/product/create.blade.php',
        'resources/views/product/edit.blade.php',
        'resources/views/product/partials/business-type-template.blade.php',
        'resources/views/product/show.blade.php',
        'resources/views/product_brand/create.blade.php',
        'resources/views/product_brand/edit.blade.php',
        'resources/views/product_bundle/index.blade.php',
        'resources/views/product_bundle/pricing_rule.blade.php',
        'resources/views/product_collection/_form.blade.php',
        'resources/views/product_complement/index.blade.php',
        'resources/views/product_customisation/index.blade.php',
        'resources/views/product_label/create.blade.php',
        'resources/views/product_label/edit.blade.php',
        'resources/views/product_template/index.blade.php',
        'resources/views/recovery_queue/index.blade.php',
        'resources/views/roles/create.blade.php',
        'resources/views/roles/edit.blade.php',
        'resources/views/setting/brand_setting.blade.php',
        'resources/views/setting/chatgpt_setting.blade.php',
        'resources/views/setting/currency_setting.blade.php',
        'resources/views/setting/discount_setting.blade.php',
        'resources/views/setting/email_setting.blade.php',
        'resources/views/setting/recaptcha_setting.blade.php',
        'resources/views/setting/refund_setting.blade.php',
        'resources/views/setting/seo_setting.blade.php',
        'resources/views/setting/stock_setting.blade.php',
        'resources/views/setting/storage_setting.blade.php',
        'resources/views/setting/system_setting.blade.php',
        'resources/views/setting/tax_opt_setting.blade.php',
        'resources/views/setting/whatsapp_notify_setting.blade.php',
        'resources/views/shipping/create.blade.php',
        'resources/views/shipping/edit.blade.php',
        'resources/views/shipping_method/edit.blade.php',
        'resources/views/shipping_method/free_shipping.blade.php',
        'resources/views/shipping_method/local_shipping.blade.php',
        'resources/views/shippingzone/create.blade.php',
        'resources/views/shippingzone/edit.blade.php',
        'resources/views/state/create.blade.php',
        'resources/views/state/edit.blade.php',
        'resources/views/stock_hold/index.blade.php',
        'resources/views/store/create.blade.php',
        'resources/views/store/edit.blade.php',
        'resources/views/store/reset.blade.php',
        'resources/views/store/user-create.blade.php',
        'resources/views/store_markets/index.blade.php',
        'resources/views/support/edit.blade.php',
        'resources/views/support_team/index.blade.php',
        'resources/views/tag/create.blade.php',
        'resources/views/tag/edit.blade.php',
        'resources/views/taxes-method/create.blade.php',
        'resources/views/taxes-method/edit.blade.php',
        'resources/views/taxes/create.blade.php',
        'resources/views/taxes/edit.blade.php',
        'resources/views/testimonial/create.blade.php',
        'resources/views/testimonial/edit.blade.php',
        'resources/views/users/create.blade.php',
        'resources/views/users/edit.blade.php',
        'resources/views/users/profile.blade.php',
        'resources/views/warehouses/edit.blade.php',
        'resources/views/warehouses/index.blade.php',
    ];

    /** Merchant form views that do not, each with the measured reason. */
    private const AWAITING = [
        'resources/views/AppSetting/mobile_content.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/DPO/pay.blade.php'
            => 'paying for a plan: the fields are a payment gateway\'s own card and billing inputs, where a sentence beside a card number is noise and the wording belongs to the provider',
        'resources/views/analytics/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/channels/imports.blade.php'
            => 'a row action: one labelled control beside the record it acts on, inside a dense table where a sentence per row would bury the figures',
        'resources/views/country/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/customer/filter.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/customer/grid.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/customer/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/finance/withdrawals.blade.php'
            => 'one required note while rejecting a withdrawal, whose placeholder and label already ask for the reason',
        'resources/views/front_end/pages/account.blade.php'
            => 'a STOREFRONT view, reached from a panel route because it carries `auth`; the storefront is Phase 03 scope',
        'resources/views/language/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/menu/item-nest.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/menu/script.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/module/add.blade.php'
            => 'the platform operator\'s own screen (plans, module catalogue), which is Phase 06 scope and not Merchant Experience',
        'resources/views/module/index.blade.php'
            => 'the platform operator\'s own screen (plans, module catalogue), which is Phase 06 scope and not Merchant Experience',
        'resources/views/module/review-detail.blade.php'
            => 'the platform operator\'s own screen (plans, module catalogue), which is Phase 06 scope and not Merchant Experience',
        'resources/views/order/cod-reconciliation.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/order/partials/filters.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/order/partials/kanban-card.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/order/return-queue.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/order/shipment-queue.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/payment/nmi-payment.blade.php'
            => 'paying for a plan: the fields are a payment gateway\'s own card and billing inputs, where a sentence beside a card number is noise and the wording belongs to the provider',
        'resources/views/pixel/create.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/pixel/update.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/plans/Powertranz-payment.blade.php'
            => 'paying for a plan: the fields are a payment gateway\'s own card and billing inputs, where a sentence beside a card number is noise and the wording belongs to the provider',
        'resources/views/plans/Powertranz-planpayment.blade.php'
            => 'paying for a plan: the fields are a payment gateway\'s own card and billing inputs, where a sentence beside a card number is noise and the wording belongs to the provider',
        'resources/views/plans/create.blade.php'
            => 'the platform operator\'s own screen (plans, module catalogue), which is Phase 06 scope and not Merchant Experience',
        'resources/views/plans/edit.blade.php'
            => 'the platform operator\'s own screen (plans, module catalogue), which is Phase 06 scope and not Merchant Experience',
        'resources/views/plans/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/plans/request.blade.php'
            => 'paying for a plan: the fields are a payment gateway\'s own card and billing inputs, where a sentence beside a card number is noise and the wording belongs to the provider',
        'resources/views/pos/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/pos/product_variant.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/product-question/edit.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/product/partials/filters.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/product_collection/edit.blade.php'
            => 'a grid of page positions, each a tick box and an optional heading whose own label names the position; the collection form it wraps carries the help',
        'resources/views/reports/sale_by_brand.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/reports/sale_by_category.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/reports/sale_by_product.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/setting/cookie_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/email_fields.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/setting/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/setting/loyality_pro_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/otp_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/payment_partials/gateway_image.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/setting/payment_partials/payment_gateway.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/setting/payment_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/pwa_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/shopify_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/style_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/test_mail.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/test_whatsappmessage.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/twilio_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/whatsapp_msg_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/whatsapp_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/setting/woocom_setting.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/stocktake/partials/line.blade.php'
            => 'a row action: one labelled control beside the record it acts on, inside a dense table where a sentence per row would bury the figures',
        'resources/views/store/index.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/store/view-storelinks.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/subscription/index.blade.php'
            => 'one optional question asked while cancelling, whose label is already the whole question; there is nothing further to explain',
        'resources/views/support_queue/index.blade.php'
            => 'a row action: one labelled control beside the record it acts on, inside a dense table where a sentence per row would bury the figures',
        'resources/views/theme_customize/customize-script.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/theme_customize/customize.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/users/user_info.blade.php'
            => 'a list, filter or read surface: its controls are a search box, a date range or a row action, not fields a merchant fills in to save a record',
        'resources/views/warehouses/partials/transfer-form.blade.php'
            => 'a row action: one labelled control beside the record it acts on, inside a dense table where a sentence per row would bury the figures',
        'resources/views/warehouses/stock.blade.php'
            => 'a row action: one labelled control beside the record it acts on, inside a dense table where a sentence per row would bury the figures',
        'resources/views/webhook/create.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
        'resources/views/webhook/edit.blade.php'
            => 'an integration or credential form whose every field is a provider\'s own key, id or token; a generic sentence would be filler and a specific one needs each provider\'s current naming, so it is named here as the next slice rather than guessed at',
    ];

    private function census(): MerchantFormCensus
    {
        return new MerchantFormCensus(base_path(), fn (string $p) => $this->sourceWithoutComments($p));
    }

    /**
     * Give each `{{ ... }}` a plain name, the same expression always the same one.
     *
     * A per-row id is written `ss-line-{{ $key }}-help`. Splitting that on spaces produced nonsense,
     * so per-row targets used to be skipped, and two fields that pointed at an id the component never
     * prints (`ss-shipment-line-help-{{ $key }}`, `edit-surcharge-help-{{ $field->id }}`) went unseen.
     */
    private function withComputedIdsNamed(string $source): string
    {
        return (string) preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s',
            static fn (array $m): string => str_contains($m[1], 'aria-describedby')
                ? $m[0]   // `{{ Form::text(..., ['aria-describedby' => ...]) }}` is the control itself
                : 'x' . substr(md5($m[1]), 0, 8), $source);
    }

    /** Every `aria-describedby` target a view names, in BOTH spellings and any letter case. */
    private function references(string $source): array
    {
        $refs = [];
        $source = $this->withComputedIdsNamed($source);

        if (preg_match_all('/[\'"]?aria-describedby[\'"]?\s*(?:=>|=)\s*["\']([^"\']+)["\']/i', $source, $matches) > 0) {
            foreach ($matches[1] as $value) {
                foreach (preg_split('/\s+/', trim($value)) as $one) {
                    if ($one !== '') {
                        $refs[$one] = true;
                    }
                }
            }
        }

        return array_keys($refs);
    }

    /**
     * Every description id a view OFFERS.
     *
     * `x-ss.field-help` contributes `<for>-help` -- but ONLY when the sentence really renders,
     * which for an empty-slot caller means the field is registered. A literal `id="x-help"` counts
     * too, because `kyc/index` and the settings tabs write one by hand.
     */
    private function offeredIds(string $source): array
    {
        $ids = [];
        $source = $this->withComputedIdsNamed($source);

        if (preg_match_all('/<x-ss\.field-help\s+for="([A-Za-z0-9_\-]+)"([^>]*?)(\/>|>)/', $source, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $hasSlot = $match[3] === '>';
                $context = preg_match('/context="([A-Za-z0-9_\-]+)"/', $match[2], $c) === 1 ? $c[1] : null;

                if ($hasSlot || \App\Support\Ui\FieldGuidance::for($match[1], $context) !== null) {
                    $ids[$match[1] . '-help'] = true;
                }
            }
        }

        /* `_hint` is the spelling the report builder and the support-team screen use. */
        if (preg_match_all('/id="([A-Za-z0-9_\-]+(?:-help|_hint))"/', $source, $matches) > 0) {
            foreach ($matches[1] as $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The choice-group names a view declares.
     *
     * Their association lives INSIDE `components/ss/choice-group.blade.php`, which is why they are
     * counted as guidance here and excluded from the orphan check: `ChoiceGroupGuidanceTest`
     * drives that component's own both-directions assertion through a rendered page.
     */
    private function choiceGroups(string $source): array
    {
        /*
         * `:name="'stock_order_status_' . $safe_str"` IS ALSO A DECLARATION, and missing it read
         * `product/attribute_combinations.blade.php` as having no choice group at all. The group
         * name there is computed per attribute row, so what this method answers is "does this view
         * declare a choice group", not "what is it called".
         */
        preg_match_all('/<x-ss\.choice-group\b[\s\S]*?:?name="([^"]+)"/', $source, $matches);

        return $matches[1];
    }

    // =============================================================================================
    //  1. THE PREMISE -- the instrument reads the application
    // =============================================================================================

    public function test_premise_the_census_reads_the_panel_and_finds_its_forms(): void
    {
        $census = $this->census();

        $panel = $census->panelScreens();
        $views = $census->formViews();

        $this->assertGreaterThan(300, count($panel),
            'the census found almost no panel screens, so every assertion below is vacuous.');

        $this->assertSame(self::FORM_VIEWS, count($views),
            'the number of merchant form views changed. Read the new ones and put each in GUIDED '
            . 'or AWAITING; do not change this figure to make the run green.');

        /*
         * THE POST ARM, ASSERTED. The Settings screen fetches each tab's form over ajax from
         * `Route::post('/setting-form')`, and `SettingController::settingForm()` names the views in
         * an ARRAY inside its own body. A GET-only census, or one keyed on `view('x.y')`, misses
         * all 28 -- seven of which already had field help. Both corrections are premises here.
         */
        $this->assertArrayHasKey('resources/views/setting/system_setting.blade.php', $views,
            'premise: the census no longer reaches the settings tabs, which arrive through a POST '
            . 'route whose handler dispatches on an array of view names.');

        $this->assertArrayHasKey('resources/views/setting/payment_setting.blade.php', $views,
            'premise: the settings tab dispatch is no longer followed.');

        /* And the operator's own screens are OUT, deliberately: Phase 06 owns those. */
        $this->assertNotEmpty($census->operatorScreens(),
            'premise: no operator screens were excluded, so the merchant/operator split is not '
            . 'being made at all.');

        foreach (array_keys($views) as $view) {
            $this->assertStringStartsNotWith('resources/views/platform/', $view,
                'an operator platform view is in the merchant form set.');
        }
    }

    // =============================================================================================
    //  2. THE RATCHET -- nothing lands outside the declared sets
    // =============================================================================================

    public function test_every_merchant_form_view_is_guided_or_declared_awaiting(): void
    {
        $measured = array_keys($this->census()->formViews());
        $declared = array_merge(self::GUIDED, array_keys(self::AWAITING));

        sort($measured);
        sort($declared);

        $this->assertSame($measured, $declared,
            'A merchant form view is in neither GUIDED nor AWAITING, or a declared one no longer '
            . 'exists. If a FORM WAS ADDED: give it `<x-ss.field-help>` bound to its control and '
            . 'put it in GUIDED, or put it in AWAITING with a reason a reader can check. This is '
            . 'the assertion that stops a new merchant form landing with no help text.');

        $this->assertSame([], array_values(array_intersect(self::GUIDED, array_keys(self::AWAITING))),
            'a view is declared both guided and awaiting.');
    }

    /** An AWAITING entry that already offers bound help is a stale reason, not a remaining gap. */
    public function test_no_awaiting_view_already_carries_bound_guidance(): void
    {
        $done = [];

        foreach (array_keys(self::AWAITING) as $view) {
            $source = $this->sourceWithoutComments($view);

            if (array_intersect($this->offeredIds($source), $this->references($source)) !== []
                || $this->choiceGroups($source) !== []) {
                $done[] = $view;
            }
        }

        $this->assertSame([], $done, 'these views have help bound to a control: move them to GUIDED.');
    }

    public function test_every_awaiting_entry_states_a_reason(): void
    {
        foreach (self::AWAITING as $view => $reason) {
            $this->assertGreaterThan(40, strlen($reason),
                $view . ': an AWAITING entry needs a reason a reader can check, not a label.');
        }

        $this->assertSame(self::AWAITING_COUNT, count(self::AWAITING), 'the awaiting figure moved');
        $this->assertSame(self::GUIDED_COUNT, count(self::GUIDED), 'the guided figure moved');
    }

    // =============================================================================================
    //  3. GUIDANCE MEANS ASSOCIATED GUIDANCE -- P02-I5
    // =============================================================================================

    public function test_every_guided_view_carries_guidance_bound_to_a_control(): void
    {
        foreach (self::GUIDED as $view) {
            $source = $this->sourceWithoutComments($view);

            $refs = $this->references($source);
            $ids = $this->offeredIds($source);
            $groups = $this->choiceGroups($source);

            $bound = array_values(array_intersect($ids, $refs));

            $this->assertTrue($bound !== [] || $groups !== [],
                $view . ' is declared GUIDED but offers no description that any control points at. '
                . 'A hint nothing references is decoration: `P02-I5` asks for guidance reachable by '
                . 'assistive technology.');
        }
    }

    public function test_no_guided_view_points_at_a_description_that_is_not_there(): void
    {
        $dangling = [];

        foreach (self::GUIDED as $view) {
            $source = $this->sourceWithoutComments($view);
            $ids = $this->offeredIds($source);

            foreach ($this->references($source) as $ref) {
                /*
                 * Only help targets are this file's business (`-help` anywhere in the id, or `_hint`). An `-error` target is the
                 * validation-message contract (`@error` blocks render those ids), and a
                 * `-group-help` target belongs to the choice-group component.
                 */
                if ((! str_contains($ref, '-help') && ! str_ends_with($ref, '_hint'))
                    || str_ends_with($ref, '-group-help')) {
                    continue;
                }

                if (! in_array($ref, $ids, true)) {
                    $dangling[] = $view . ' -> ' . $ref;
                }
            }
        }

        $this->assertSame([], $dangling,
            'a control names a description that is not on the page. A dangling `aria-describedby` '
            . 'leaves the accessible description EMPTY while the markup looks complete, so it is '
            . 'worse than no hint at all.');
    }

    /**
     * THE REFERENCE SITS ON A CONTROL, NEVER ONLY ON ITS LABEL.
     *
     * THIS CASE EXISTS BECAUSE THE SWEEP THAT ADDED 54 VIEWS GOT ONE WRONG, in precisely the way
     * CLAUDE.md §3 names: the sweep script read the view's RAW source, and
     * `taxes/create.blade.php` carries a Blade comment that writes out `Form::text('name', ...)`
     * while explaining an earlier label fix. The script matched inside the COMMENT, its lazy
     * terminator ran on to the next `])`, and the attribute landed on `Form::label(...)`. A label
     * with an `aria-describedby` describes nothing: the CONTROL is what a screen reader announces,
     * so the page looked complete and the description was unreachable. The rendered test found it;
     * this case is what keeps it found, over every guided view rather than the three that test
     * drives.
     *
     * `Form::label('x', ...)` and `<label ...>` are the two label spellings this admin uses, and
     * both are excluded by matching the LINE the reference sits on.
     */
    public function test_no_guided_view_hangs_its_only_reference_on_a_label(): void
    {
        $onLabelOnly = [];

        foreach (self::GUIDED as $view) {
            $source = $this->sourceWithoutComments($view);

            $onAControl = false;
            $onALabel = [];

            foreach (preg_split('/\n/', $source) as $line) {
                if (preg_match('/[\'"]?aria-describedby[\'"]?\s*(?:=>|=)/i', $line) !== 1) {
                    continue;
                }

                if (preg_match('/Form::label\s*\(|<label\b/i', $line) === 1) {
                    $onALabel[] = trim($line);

                    continue;
                }

                $onAControl = true;
            }

            if (! $onAControl && $onALabel !== []) {
                $onLabelOnly[] = $view . ' -> ' . $onALabel[0];
            }
        }

        $this->assertSame([], $onLabelOnly,
            'a guided view\'s only `aria-describedby` is on a LABEL. A label does not carry a '
            . 'control\'s accessible description, so the hint is on the page and unreachable -- '
            . 'the exact half-done shape `P02-I5` is about.');
    }

    // =============================================================================================
    //  4. THE REGISTRY -- no empty-slot caller may name an unregistered field
    // =============================================================================================

    public function test_no_empty_slot_caller_names_an_unregistered_field(): void
    {
        $unregistered = [];
        $usedFields = [];
        $usedContexts = [];

        foreach ($this->allFirstPartyViews() as $view) {
            /*
             * THE RAW PRE-FILTER IS NOT AN OPTIMISATION. `StripsSourceComments` asserts that
             * stripping did not eat the whole file -- a deliberate guard, because a stripper that
             * returns nothing makes every `assertStringNotContainsString` a free pass -- and
             * `front_end/hooks/cart_sidebar.blade.php` IS entirely a `{{-- --}}` comment, so
             * stripping every view in the tree fails on a file this check has no business reading.
             */
            if (! str_contains((string) file_get_contents(base_path($view)), 'x-ss.field-help')) {
                continue;
            }

            $source = $this->sourceWithoutComments($view);

            if (preg_match_all('/<x-ss\.field-help\s+for="([A-Za-z0-9_\-]+)"([^>]*?)(\/>|>)/', $source, $matches, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($matches as $match) {
                if ($match[3] === '>') {
                    continue;                    // a slot was given; the registry is not consulted
                }

                $context = preg_match('/context="([A-Za-z0-9_\-]+)"/', $match[2], $c) === 1 ? $c[1] : null;

                if ($context !== null) {
                    $usedContexts[$context . '::' . $match[1]] = true;
                }

                if (\App\Support\Ui\FieldGuidance::for($match[1], $context) === null) {
                    $unregistered[] = $view . ' -> for="' . $match[1] . '"'
                        . ($context === null ? '' : ' context="' . $context . '"');
                } else {
                    $usedFields[$match[1]] = true;
                }
            }
        }

        $this->assertSame([], $unregistered,
            'an empty-slot `<x-ss.field-help>` names a field `App\\Support\\Ui\\FieldGuidance` does '
            . 'not know, so it renders NOTHING and the control\'s `aria-describedby` dangles with no '
            . 'markup to show it. Register the field or pass the sentence as a slot.');

        /* AND NO DEAD COPY: an entry nothing uses is a translation key no merchant ever reads. */
        $this->assertSame([], array_values(array_diff(array_keys(\App\Support\Ui\FieldGuidance::GUIDANCE), array_keys($usedFields))),
            'a `FieldGuidance::GUIDANCE` entry has no empty-slot caller. Wire it up or delete it.');

        $this->assertSame([], array_values(array_diff(array_keys(\App\Support\Ui\FieldGuidance::OVERRIDES), array_keys($usedContexts))),
            'a `FieldGuidance::OVERRIDES` entry has no caller passing that context.');
    }

    public function test_every_registry_sentence_ships_in_both_languages(): void
    {
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $missing = [];

        foreach (\App\Support\Ui\FieldGuidance::sentences() as $sentence) {
            if (! array_key_exists($sentence, $en)) {
                $missing[] = 'en: ' . $sentence;
            }

            if (! array_key_exists($sentence, $ar)) {
                $missing[] = 'ar: ' . $sentence;
            }

            if (isset($ar[$sentence]) && $ar[$sentence] === $sentence) {
                $missing[] = 'ar is the English string: ' . $sentence;
            }
        }

        $this->assertSame([], $missing,
            'a field-guidance sentence is not translated. An `aria-describedby` target in English '
            . 'on a bilingual admin names the control in one language for every merchant.');
    }

    /** @return list<string> every first-party Blade view, relative to the repository root */
    private function allFirstPartyViews(): array
    {
        $views = [];

        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($walker as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $views[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($views);

        return $views;
    }
}
