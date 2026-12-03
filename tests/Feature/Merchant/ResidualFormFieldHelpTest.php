<?php

namespace Tests\Feature\Merchant;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P02-D9` / `P02-I2` / `P02-I5` — CONTEXTUAL FIELD HELP ON THE FOUR SCREENS THAT HAD NONE.
 * =================================================================================================
 *
 * WHAT THE ROWS ACTUALLY ASK FOR: *"Help attached to the field it is about via `aria-describedby`,
 * in both languages, across the merchant's forms."* `ContextualFieldHelpTest` pins that on the
 * product editor and `CustomerCreateFormTest` on the customer form. `MerchantGuidanceCoverageTest`
 * re-measured the rest on 2026-12-01 and named the residual exactly — **`category`, `coupon`,
 * `attributes`, `attribute_option`** — after the rows' own eight-directory list turned out to be
 * wrong about five of them. This file is that residual, closed and ratcheted.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THESE FOUR ARE NOT A COSMETIC ADDITION: EVERY SENTENCE ADDED HERE STATES A RULE THE SERVER
 * ALREADY ENFORCES AND THE FORM DID NOT MENTION.
 *
 *   - `category.parent_id` — `CategoryController::resolveParentId()` walks UP from the proposed
 *     parent and refuses `The parent category is not valid.` when the walk reaches the category
 *     being edited. The edit form's `<select>` disables only the category ITSELF
 *     (`$cat['id'] == $category->id ? 'disabled'`), so **a descendant is selectable and is
 *     refused on submit**. Nothing on the screen said so.
 *
 *   - `coupon.discount_amount` — `CouponController::store()` and the view's own guard disagreed
 *     about the boundary (`>=` on the server, `>` in the browser), so a discount EQUAL to the
 *     minimum spend passed the client check and was refused by the server. The help states the
 *     server's rule, because the server is what decides.
 *
 *     **THE SERVER'S RULE CHANGED ON 2026-12-03 AND THESE SENTENCES CHANGED WITH IT** — owner
 *     rulings `J180` (a discount may EQUAL the minimum spend) and `J181` (a blank maximum means no
 *     maximum; a maximum of zero is refused). The whole point of this file is that the screen
 *     states what the server does, so a ruling that moves the server moves these three sentences:
 *     `App\\Support\\Commerce\\CouponSpendRule` is the one expression of the rule and
 *     `Tests\\Feature\\Commerce\\CouponSpendLimitRulingTest` is what measures it.
 *
 *   - `coupon.coupon_limit` — sits beside `coupon_limit_user` and `coupon_limit_x_item`, and on
 *     `coupon/edit.blade.php` it is labelled just `Limit`. Three numeric limits in one column with
 *     no statement of which counts what.
 *
 *   - `attributes.name` / `attribute_option.terms` — both labelled `Name`, on two modals opened
 *     from the same screen, one of them being the attribute (`Size`) and the other one of its
 *     values (`Medium`). The label cannot distinguish them; the help does.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THIS IS ASSERTED, AND WHY NOT MORE CHEAPLY.
 *
 * `ContextualFieldHelpTest`'s docblock states the rule this file follows: *"five hints exist" is
 * satisfied by five paragraphs nothing points at, and "five controls have aria-describedby" is
 * satisfied by five references to ids that are not on the page.* Both read as complete markup and
 * both announce nothing. So both directions are asserted, against the RENDERED page.
 *
 * AND THE REFERENCE IS MEASURED INSIDE THE CONTROL'S OWN TAG. `ChoiceGuidanceCoverageTest` records
 * why: *"an assertion that merely asks whether `aria-describedby="payment_type-help"` appears
 * ANYWHERE in a 900-line view passes while the attribute sits on some other field, which is the
 * mutation this ratchet most needs to catch."* `tagFor()` below pulls the one tag whose `name=`
 * is the field's and asserts within it, so moving the attribute to a neighbouring input fails.
 *
 * THE PREMISE IS ASSERTED FOR EVERY SCREEN. Each of these eight views is a modal partial returned
 * by a GET handler behind a permission, and three of the four handlers refuse with a 302 and a
 * flash rather than a 403 — so an un-granted permission would make every assertion below vacuous
 * against an empty redirect body. `screenHtml()` fails on anything but 200 AND on a page that does
 * not carry the control, which is CLAUDE.md §3's "a precondition was never met, so the handler was
 * never reached".
 */
class ResidualFormFieldHelpTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The eight screens, the fields that now carry help, and a phrase proving the text is the
     * right one rather than a restatement of the label.
     *
     * Keyed by screen so a failure names the screen; the phrase is deliberately a fragment of the
     * sentence's INFORMATION ("under itself", "below both"), not of its wording, so an honest
     * rewording survives and a hint replaced by the label's own words does not.
     *
     * @var array<string, array<string, string>>
     */
    private const HELPED = [
        'category create' => ['parent_id' => 'under itself'],
        'category edit' => ['parent_id' => 'under itself'],
        /* GAP-525 added `minimum_spend` and `maximum_spend` to both coupon forms. Registered
           HERE rather than only in the new file, so they are held to this census's four
           questions -- the `aria-describedby` on the control's own tag, the id existing, the
           help not being an orphan, and both languages -- which is the bar the other five were
           brought up to and the reason this list has one home. */
        'coupon create' => [
            'discount_amount' => 'may equal the minimum spend',
            'coupon_limit' => 'by everyone together',
            'coupon_expiry_date' => 'last day',
            'minimum_spend' => 'no spend limits at all',
            'maximum_spend' => 'A maximum of zero is not a limit',
        ],
        'coupon edit' => [
            'discount_amount' => 'may equal the minimum spend',
            'coupon_limit' => 'by everyone together',
            'coupon_expiry_date' => 'last day',
            'minimum_spend' => 'no spend limits at all',
            'maximum_spend' => 'A maximum of zero is not a limit',
        ],
        'attribute create' => ['name' => 'Size or Color'],
        'attribute edit' => ['name' => 'Size or Color'],
        'attribute option create' => ['terms' => 'One value'],
        'attribute option edit' => ['terms' => 'One value'],
    ];

    /** Every help sentence, as the literal `__()` is passed. One home, so the views cannot drift. */
    private const SENTENCES = [
        'Leave this as None for a top level category. A category cannot be placed under itself or under one of its own sub categories.',
        'For Percentage this is a share of the order between 1 and 100. For the other types it is an amount: it may equal the minimum spend but must stay below the maximum spend.',
        'How many times this coupon may be used in total, by everyone together. The next field limits one customer.',
        'The last day the coupon works. Customers cannot use it after this date.',
        'What the customer chooses between, such as Size or Color. You add the values themselves as options afterwards.',
        'One value a customer can choose for this attribute, such as Medium or Red. Add one option for each value you sell.',
        // GAP-525.
        'The order total a customer must reach before this coupon applies. Leave it empty to apply no spend limits at all. If you set one, the discount must not be more than it.',
        'The highest order total this coupon applies to. Leave it empty for no maximum. A maximum of zero is not a limit and is refused; if you set one, the discount must be less than it.',
    ];

    /** The merchant, their store, and every permission these eight handlers ask for. */
    private function merchant(): User
    {
        [$merchant, $store] = $this->makeTenant();

        foreach ([
            'Create Product Category', 'Edit Product Category', 'Manage Product Category',
            'Create Coupon', 'Edit Coupon', 'Manage Coupon',
            'Create Attributes', 'Edit Attributes',
            'Create Attributes Option', 'Edit Attributes Option', 'Manage Attributes',
        ] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $this->storeId = (int) $store->id;

        return User::find($merchant->id);
    }

    private int $storeId = 0;

    /** @return array<string, string> screen => rendered html */
    private function screens(): array
    {
        $merchant = $this->merchant();

        $category = Category::forceCreate([
            'name' => 'Residual Help Category',
            'slug' => 'residual-help-' . $this->uniqueFixtureRef(),
            'parent_id' => 0,
            'trending' => 0,
            'status' => 1,
            'store_id' => $this->storeId,
        ]);

        $coupon = Coupon::forceCreate([
            'coupon_name' => 'RESIDUAL',
            'coupon_code' => 'RESIDUAL' . $this->uniqueFixtureRef(),
            'coupon_type' => 'flat',
            'discount_amount' => 5,
            'coupon_limit' => 10,
            'coupon_expiry_date' => '2030-01-01',
            'status' => 1,
            'store_id' => $this->storeId,
        ]);

        $attribute = ProductAttribute::forceCreate([
            'name' => 'Residual Size',
            'slug' => 'residual-size-' . $this->uniqueFixtureRef(),
            'store_id' => $this->storeId,
        ]);

        $option = ProductAttributeOption::forceCreate([
            'attribute_id' => $attribute->id,
            'terms' => 'Residual Medium',
            'store_id' => $this->storeId,
        ]);

        return [
            'category create' => $this->screenHtml($merchant, '/category/create', 'parent_id'),
            'category edit' => $this->screenHtml($merchant, '/category/' . $category->id . '/edit', 'parent_id'),
            'coupon create' => $this->screenHtml($merchant, '/coupon/create', 'discount_amount'),
            'coupon edit' => $this->screenHtml($merchant, '/coupon/' . $coupon->id . '/edit', 'discount_amount'),
            'attribute create' => $this->screenHtml($merchant, '/product-attributes/create', 'name'),
            'attribute edit' => $this->screenHtml($merchant, '/product-attributes/' . $attribute->id . '/edit', 'name'),
            'attribute option create' => $this->screenHtml($merchant, '/add-attribute-option/' . $attribute->id, 'terms'),
            'attribute option edit' => $this->screenHtml($merchant, '/edit-attribute-option/' . $option->id, 'terms'),
        ];
    }

    /**
     * One screen, with its premise asserted: it rendered, and the control this file is about is on
     * it. Without the second half a permission refusal (302, empty body) satisfies every absence
     * assertion in this file.
     */
    private function screenHtml(User $merchant, string $path, string $control): string
    {
        $response = $this->actingAs($merchant)->get($path);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: GET %s answered %d. Three of these four handlers refuse with a 302 and a '
            . 'flash, so a missing permission would leave every assertion below measuring an '
            . 'empty redirect body.', $path, $response->getStatusCode()));

        $html = (string) $response->getContent();

        $this->assertStringContainsString('name="' . $control . '"', $html, sprintf(
            'premise: GET %s rendered without a control named `%s`, so the help assertions for '
            . 'this screen would be about a field that is not there.', $path, $control));

        return $html;
    }

    /**
     * The one tag whose `name=` is this field's — `<input>`, `<select>` or `<textarea>`.
     *
     * Scoped deliberately: see the class docblock. Returns the whole open tag so an assertion can
     * ask whether the attribute is on THIS control rather than somewhere on the page.
     */
    private function tagFor(string $html, string $field, string $screen): string
    {
        preg_match_all('/<(?:input|select|textarea)\b[^>]*>/i', $html, $tags);

        $matching = array_values(array_filter(
            $tags[0],
            static fn (string $tag): bool => (bool) preg_match(
                '/\bname=["\']' . preg_quote($field, '/') . '["\']/', $tag)
        ));

        $this->assertNotEmpty($matching, sprintf(
            '%s: no <input>/<select>/<textarea> on the page is named `%s`.', $screen, $field));

        $this->assertCount(1, $matching, sprintf(
            "%s: %d controls are named `%s`, so \"the control's own tag\" is ambiguous and the "
            . "assertion below would be about whichever came first:\n  %s",
            $screen, count($matching), $field, implode("\n  ", $matching)));

        return $matching[0];
    }

    /* --------------------------------------------------------------------------------------- */

    public function test_every_helped_control_references_its_help_on_its_own_tag(): void
    {
        foreach ($this->screens() as $screen => $html) {
            foreach (self::HELPED[$screen] as $field => $phrase) {
                $tag = $this->tagFor($html, $field, $screen);

                $this->assertMatchesRegularExpression(
                    '/\baria-describedby=["\'][^"\']*' . preg_quote($field . '-help', '/') . '/',
                    $tag,
                    sprintf(
                        "%s: `%s` does not reference `%s-help` from its OWN tag, so a screen "
                        . "reader announces the control with no description.\nTag as rendered: %s",
                        $screen, $field, $field, $tag));
            }
        }
    }

    public function test_every_help_element_is_really_on_the_page(): void
    {
        foreach ($this->screens() as $screen => $html) {
            foreach (self::HELPED[$screen] as $field => $phrase) {
                $this->assertStringContainsString('id="' . $field . '-help"', $html, sprintf(
                    '%s: a control references `%s-help` and no element has that id. A dangling '
                    . '`aria-describedby` leaves the accessible description EMPTY while the markup '
                    . 'looks complete, which is worse than silence.', $screen, $field));

                $this->assertStringContainsString('data-ss-field-help="' . $field . '"', $html,
                    sprintf('%s: `%s`\'s help is not rendered by `<x-ss.field-help>`, so its id, '
                        . 'its class and the dark-mode contrast defence the component carries come '
                        . 'from somewhere else.', $screen, $field));
            }
        }
    }

    public function test_no_help_element_on_these_screens_is_an_orphan(): void
    {
        /* THE OTHER DIRECTION. A hint nothing points at is on screen for a sighted mouse user and
         * absent from the control's accessible description — decoration, not guidance. This is
         * exactly what `category/create.blade.php` shipped before this change: a
         * `<small class="ss-field__hint d-block">` under the parent select, referenced by nothing. */
        foreach ($this->screens() as $screen => $html) {
            preg_match_all('/data-ss-field-help="([^"]+)"/', $html, $found);

            $this->assertNotEmpty($found[1], $screen . ': premise — the page renders field help at all');

            $orphans = [];

            foreach (array_unique($found[1]) as $field) {
                if (! preg_match('/aria-describedby=["\'][^"\']*' . preg_quote($field . '-help', '/') . '/', $html)) {
                    $orphans[] = $field;
                }
            }

            $this->assertSame([], $orphans, $screen . ': these help elements are rendered and '
                . "nothing references them:\n  " . implode("\n  ", $orphans));
        }
    }

    public function test_the_help_says_something_the_label_does_not(): void
    {
        foreach ($this->screens() as $screen => $html) {
            foreach (self::HELPED[$screen] as $field => $phrase) {
                $this->assertStringContainsString($phrase, $html, sprintf(
                    '%s: `%s`\'s help should contain %s. Help that restates the label is what the '
                    . 'old `title="Sku or Slug"` tooltip already did, and the acceptance names that '
                    . 'case explicitly.', $screen, $field, json_encode($phrase)));
            }
        }
    }

    public function test_the_unassociated_category_hint_is_gone(): void
    {
        /* Named, because "we added help" and "we removed the thing that pretended to be help" are
         * different claims and only the second one is checkable. The old markup is a `<small>` with
         * the design system's hint CLASS and no id, so it looked like help in every screenshot. */
        $root = dirname(__DIR__, 3);

        foreach (['create', 'edit'] as $view) {
            $source = (string) file_get_contents($root . '/resources/views/category/' . $view . '.blade.php');
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

            $this->assertStringNotContainsString('<small class="ss-field__hint d-block">', $source,
                "category/{$view}.blade.php still carries the unassociated `<small>` hint under the "
                . 'parent select. It is styled as help and bound to nothing.');
        }
    }

    public function test_every_sentence_is_on_a_screen_and_in_both_languages(): void
    {
        /* BOTH LANGUAGES is part of the acceptance. Asserted against the lang files, which is where
         * it is decidable without a browser, and by comparing the two locales rather than looking
         * for `__()`: a missing `ar.json` entry makes `__()` return the English key, so an Arabic
         * screen reads in English with nothing red. */
        $root = dirname(__DIR__, 3);

        $en = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true);
        $ar = json_decode((string) file_get_contents($root . '/resources/lang/ar.json'), true);

        $this->assertIsArray($en);
        $this->assertIsArray($ar);

        $rendered = implode("\n", $this->screens());

        foreach (self::SENTENCES as $sentence) {
            $this->assertArrayHasKey($sentence, $en,
                'en.json is missing the help string: ' . $sentence);
            $this->assertArrayHasKey($sentence, $ar,
                'ar.json is missing the help string: ' . $sentence);

            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', (string) $ar[$sentence],
                'the Arabic entry for ' . json_encode(substr($sentence, 0, 48)) . ' is not in '
                . 'Arabic — an English fallback copied into ar.json reads as translated and is not');

            $this->assertStringContainsString($sentence, $rendered,
                'this sentence is declared by the test and reaches none of the eight screens: '
                . $sentence);
        }
    }
}
