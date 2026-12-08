<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;
use Tests\Support\Ui\LoadedAdminStylesheets;

/**
 * `P2.5-F-02` — THE POS TILL, COMPOSED WHERE COMPOSING IT IS SAFE.
 * =================================================================================================
 *
 * The SOURCE half. `PosTillScreenRendersTest` drives the real route in all four language/scheme
 * combinations, because a source census alone has twice photographed a screen that rendered
 * nothing in this project.
 *
 * THIS TEST ASSERTS AN UNUSUAL THING IN THE MIDDLE OF IT, AND THAT IS THE POINT. Every other
 * merchant redesign on this branch asserts that `class="card"`, `class="card-header"` and
 * `class="card-body"` are GONE. Here it asserts they are still THERE, in both directions: present
 * in the view, and required by three POS layout rules that are themselves asserted to exist. The
 * POS panels cannot move to `.ss-card` without silently dropping a panel shadow, the cart table's
 * first-column padding and the mobile padding — `style.css` keys all three on the host class names,
 * one of them on `.sop-card.billing-table.card` with all three classes on one element. Two censuses
 * in this suite already exempt this file by name for the same reason. An assertion that merely said
 * "the host classes are gone" would have been satisfiable only by breaking the till.
 *
 * WHAT IT DOES ASSERT AS COMPOSITION is the part that is not load-bearing for host geometry: the
 * tax chip on `x-ss.status-badge`, the discount field on `.ss-field`/`.ss-label`/`.ss-input`, the
 * money figures on `.ss-deflist__key`/`__val`, the two actions on `.ss-btn--*`, and the stepper
 * repair, which lives in `public/css/store-syria-ds.css` rather than here because the cart row has
 * a SECOND builder in `ProductController` whose rows a Blade class could never reach.
 *
 * AND IT ASSERTS WHAT WAS DELIBERATELY NOT REMOVED. Four classes on this screen have zero
 * declarations in any loaded stylesheet and were KEPT, because the view's own 608-line script block
 * binds to them. "No declarations" is not a licence to delete, and a dead-class sweep that did not
 * know the difference would have broken the till's totals, its empty state and its PAY button.
 */
final class PosTillScreenCompositionTest extends TestCase
{
    use LoadedAdminStylesheets;
    use StripsSourceComments;

    private const VIEW = 'resources/views/pos/index.blade.php';

    private const DS_SHEET = 'public/css/store-syria-ds.css';

    /** Dead in every loaded sheet AND unreferenced by any script, so removed. */
    private const REMOVED_AS_DEAD = [
        'button-list', 'text-left', 'rounded-right', 'pr-4', 'b-bottom',
        'catgory-pad', 'rounded-circle-sale', 'hover-shadow-lg', 'cart-summary-table',
    ];

    /** Dead in every loaded sheet but bound by the view's script block, so KEPT. */
    private const KEPT_BECAUSE_SCRIPTED = ['no-found', 'totalamount', 'discount_price', 'btn-empty'];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function raw(string $rel): string
    {
        $path = $this->root() . '/' . $rel;

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** The view with PHP and Blade comments removed, so the docblock cannot satisfy a census. */
    private function source(): string
    {
        return (string) preg_replace(
            '~\{\{--.*?--\}\}~s',
            '',
            $this->sourceWithoutComments($this->root() . '/' . self::VIEW),
        );
    }

    /** Only `@section('content')`, so the script block's own markup strings cannot answer either. */
    private function content(): string
    {
        $parts = explode("@section('content')", $this->source());

        $this->assertCount(2, $parts, 'the content section is no longer delimited as expected');

        return explode('@endsection', $parts[1])[0];
    }

    #[Test]
    public function test_premise_the_view_and_the_strippers_behave(): void
    {
        $src = $this->source();

        $this->assertStringContainsString('id="carthtml"', $src,
            'the stripper removed the markup, so every census below would pass vacuously');

        /* The docblock names all nine removed classes while explaining why they went. If the
           stripper ever stops removing Blade comments, the dead-class case turns into a census that
           is satisfied — and failed — by prose about the thing it measures. */
        $this->assertStringContainsString('catgory-pad', $this->raw(self::VIEW),
            'the raw view no longer discusses the removed classes, so this premise is moot');
        $this->assertStringNotContainsString('catgory-pad', $src,
            'Blade comments are surviving the stripper, so the dead-class census reads its own prose');
    }

    #[Test]
    public function test_the_nine_dead_classes_are_gone_and_were_dead_in_every_loaded_sheet(): void
    {
        $content = $this->content();
        $sheets = $this->loadedAdminStylesheets();

        $this->assertGreaterThan(10, count($sheets),
            'the stylesheet census found almost no sheets, so a "dead" verdict would be an '
            . 'artefact of a bad path rather than a measurement');

        foreach (self::REMOVED_AS_DEAD as $dead) {
            $this->assertSame([], $this->loadedSheetsDeclaring($dead), sprintf(
                '`.%s` now has a declaration in a stylesheet the admin layout loads, so removing '
                . 'it from the till on the grounds that it matched nothing is no longer true',
                $dead,
            ));

            $this->assertStringNotContainsString($dead, $content,
                "`{$dead}` is back on the till and matches nothing this admin ships");
        }
    }

    #[Test]
    public function test_four_classes_dead_in_css_were_kept_because_the_script_block_binds_them(): void
    {
        $content = $this->content();
        $script = explode("@push('custom-script')", $this->raw(self::VIEW))[1] ?? '';

        $this->assertNotSame('', $script, 'the script block is gone, so this case cannot measure');

        foreach (self::KEPT_BECAUSE_SCRIPTED as $kept) {
            $this->assertSame([], $this->loadedSheetsDeclaring($kept), sprintf(
                '`.%s` now has a declaration in a loaded sheet, so it is no longer an example of '
                . '"dead in CSS but not removable" and this case no longer says anything',
                $kept,
            ));

            $this->assertStringContainsString($kept, $content, sprintf(
                '`%s` was removed from the till as a dead class, but the view\'s own script block '
                . 'binds to it — this is the sweep that breaks the totals, the empty state or PAY',
                $kept,
            ));

            $this->assertStringContainsString($kept, $script, sprintf(
                'the script block no longer references `%s`, so keeping it needs a new reason',
                $kept,
            ));
        }
    }

    #[Test]
    public function test_the_host_card_vehicle_is_kept_and_the_rules_that_require_it_still_exist(): void
    {
        $content = $this->content();

        foreach (['class="sop-card card ', 'class="sop-card billing-table card ', 'card-header', 'card-body'] as $host) {
            $this->assertStringContainsString($host, $content, sprintf(
                'the POS panels have been moved off the host `%s` vehicle. Three measured layout '
                . 'rules key on these class names, so this is a geometry regression rather than a '
                . 'restyle — read the view docblock before changing this assertion',
                $host,
            ));
        }

        /* THE PREMISE, so the paragraph above is a measurement and not an opinion. Each selector is
           quoted from a loaded sheet; whitespace is normalised because the sheets wrap them. */
        $declared = '';
        foreach ($this->loadedAdminStylesheets() as $path) {
            $declared .= (string) preg_replace('~\s+~', ' ', (string) file_get_contents($path));
        }

        foreach ([
            '.product-tab-wrp .card {',
            '.product-tab-wrp .sop-card.billing-table.card:not(.table-card) .table tr td:first-child',
            '.product-tab-wrp .sop-card.billing-table .card-body {',
        ] as $rule) {
            $this->assertStringContainsString($rule, $declared, sprintf(
                'no loaded stylesheet declares `%s` any more, so the argument for keeping the host '
                . 'card vehicle on the till has to be re-measured',
                $rule,
            ));
        }
    }

    #[Test]
    public function test_the_stepper_is_repaired_in_the_stylesheet_so_both_row_builders_are_covered(): void
    {
        $content = $this->content();

        $this->assertStringContainsString('class="minus"', $content,
            '`.minus` is the class `public/js/custom.js` binds the stepper handler to');
        $this->assertStringContainsString('class="plus"', $content,
            '`.plus` is the class `public/js/custom.js` binds the stepper handler to');
        $this->assertStringNotContainsString('bg-primary', $content,
            '`bg-primary` is back on the till; its `background-color` never painted the stepper '
            . 'and its `color: var(--bs-white)` is what made the glyph invisible in light mode');

        $this->assertStringContainsString('carttable ss-pos-cart ', $content,
            'the cart container has lost `ss-pos-cart`, which is the hook the stylesheet repair '
            . 'is keyed on and the only way it reaches rows appended by ProductController');

        $ds = (string) preg_replace('~/\*.*?\*/~s', '', $this->raw(self::DS_SHEET));

        foreach (['.minus', '.plus'] as $part) {
            $this->assertStringContainsString(
                '.product-tab-wrp .carttable.ss-pos-cart .quantity.buttons_added ' . $part,
                $ds,
                sprintf('the design system no longer repairs `%s` on the till', $part),
            );
        }

        /* The chain is six classes on purpose: the host rule it has to beat is five, and five here
           would win only by link order. If a future edit shortens it the repair becomes
           order-dependent, which is the arithmetic this project has already been bitten by. */
        $this->assertMatchesRegularExpression(
            '/\.product-tab-wrp \.carttable\.ss-pos-cart \.quantity\.buttons_added \.minus,\s*'
            . '\.product-tab-wrp \.carttable\.ss-pos-cart \.quantity\.buttons_added \.plus \{\s*'
            . 'background-color: var\(--ss-surface\);\s*'
            . 'border-color: var\(--ss-border-strong\);\s*'
            . 'color: var\(--ss-fg\);/',
            $ds,
            'the stepper rule no longer sets all three colour declarations from design-system '
            . 'tokens at the specificity that beats the host rule outright',
        );

        /* AND THE HOST RULE IT BEATS MUST STILL BE THERE. If upstream ever drops it, this repair
           becomes a redundant override and the measurement in the docblock is about nothing. */
        $this->assertNotSame([], $this->loadedSheetsDeclaring('buttons_added'),
            'no loaded sheet declares `.buttons_added` any more, so the cascade argument for the '
            . 'stepper repair needs re-measuring');
    }

    #[Test]
    public function test_no_status_or_tax_chip_is_painted_by_the_host_badge(): void
    {
        $content = $this->content();

        $this->assertStringNotContainsString('badge-primary', $content,
            '`badge-primary` is back; it is hard-coded #10B77F on #E9FFDF in both schemes, 2.45:1');
        $this->assertStringContainsString('<x-ss.status-badge tone="brand"', $content,
            'the tax chip is no longer on the design-system badge');

        /* Premise: the class that was wrong still exists, so the before is a real before. */
        $this->assertNotSame([], $this->loadedSheetsDeclaring('badge-primary'),
            '`.badge-primary` has been removed from the stylesheets, so the measured before in the '
            . 'view docblock describes a rule that no longer ships');
    }

    #[Test]
    public function test_the_heading_outline_has_one_level_between_the_page_and_its_parts(): void
    {
        $content = $this->content();

        $this->assertSame(0, substr_count($content, '<h6'),
            'the money figures are headings again; they skipped three levels below the page h1');
        $this->assertSame(0, substr_count($content, '<h3'),
            'a section title is an h3 again, which skips a level below the page h1');
        $this->assertSame(2, substr_count($content, '<h2 class="ss-card__title'),
            'the two section titles are no longer h2 on the design-system title vehicle');

        /* Premise: the page really does have an h1 above them, emitted by the layout. */
        $this->assertStringContainsString(
            '<h1 class="h3 mb-0 ss-scope ss-page-title">@yield(\'page-title\')</h1>',
            $this->raw('resources/views/layouts/app.blade.php'),
            'the layout no longer emits the page h1, so h2 section titles may now skip a level',
        );
        $this->assertStringContainsString("@section('page-title', __('POS'))", $this->raw(self::VIEW),
            'the till no longer sets a page title, so the layout emits no h1 for it');
    }

    #[Test]
    public function test_no_user_facing_string_is_bare_english_and_every_key_already_existed(): void
    {
        $content = $this->content();

        foreach (['<th> Image</th>', '<th>Action</th>', 'Discount in our product'] as $bare) {
            $this->assertStringNotContainsString($bare, $content,
                "`{$bare}` is untranslatable, so an Arabic store renders it in English");
        }

        $en = json_decode($this->raw('resources/lang/en.json'), true);
        $ar = json_decode($this->raw('resources/lang/ar.json'), true);

        $this->assertIsArray($en);
        $this->assertIsArray($ar);

        /* This slice added NO keys. Asserting that each one it uses was already in both catalogues
           is what makes "no catalogue was touched" checkable rather than a claim in a commit
           message. No linguistic acceptance of the Arabic is claimed by this test or by anyone. */
        foreach (['Image', 'Action', 'Customer', 'Discount', 'Decrease quantity',
                  'Increase quantity', 'Search Product', 'Search by SKU'] as $key) {
            $this->assertStringContainsString("__('{$key}')", $content,
                "the till no longer uses the `{$key}` key, so asserting it exists says nothing");
            $this->assertArrayHasKey($key, $en, "`{$key}` is missing from the English catalogue");
            $this->assertArrayHasKey($key, $ar, "`{$key}` is missing from the Arabic catalogue");
        }
    }

    #[Test]
    public function test_every_control_has_an_accessible_name(): void
    {
        $content = $this->content();

        foreach (['searchproduct', 'searchproductsku'] as $field) {
            $this->assertMatchesRegularExpression(
                '/<label for="' . $field . '"\s+class="ss-visually-hidden">/',
                $content,
                "`#{$field}` is named only by its placeholder again, which is not an accessible "
                . 'name once a value has been typed',
            );
        }

        /* THE TWO REQUIRED FIELDS ARE A SEPARATE SHAPE, and the reason is a ratchet finding.
           Both were already `required` with NO label, so `RequiredFieldMarkerTest`'s detector --
           which pairs a required control with its label -- could not see either; labelling them
           took its total from 182 to 184 and it then correctly reported both unmarked. So each
           carries `.ss-label__required`, and each marker is wrapped with its label in
           `.ss-label-line`, because a sibling span inside a column flex container drops to a row
           of its own (the design system records that measurement beside the rule). The customer
           label is VISIBLE rather than visually hidden for the same reason: a red asterisk beside
           a hidden label is attached to nothing. */
        foreach (['customer', 'discount'] as $required) {
            $this->assertMatchesRegularExpression(
                '~<span class="ss-label-line"><label for="' . $required . '"\s+class="ss-label">'
                . '[^<]*</label><span\s+class="ss-label__required" aria-hidden="true">\*</span>'
                . '</span>~',
                $content,
                sprintf(
                    '`#%s` is a required field whose label and required marker are no longer a '
                    . 'single `.ss-label-line` flex item. Either the label went away, or the '
                    . 'marker did, or the marker is a bare sibling again and will render on a line '
                    . 'of its own',
                    $required,
                ),
            );
        }

        $this->assertStringContainsString("'id' => 'discount'", $content,
            'the discount input has no id, so `for="discount"` binds to nothing');
        $this->assertStringNotContainsString('<label for="customer" class="ss-visually-hidden">', $content,
            'the customer label is hidden again, which leaves its required marker attached to '
            . 'nothing a sighted cashier can see');

        foreach (['Decrease quantity', 'Increase quantity'] as $name) {
            $this->assertStringContainsString('aria-label="{{ __(\'' . $name . '\') }}"', $content,
                "a stepper button has lost its `{$name}` name and reads out as \"- button\"");
        }

        $this->assertStringContainsString('aria-label="{{ __(\'Delete\') }}"', $content,
            'the per-row delete button has no accessible name; `title` on its child icon is not one');

        $this->assertStringNotContainsString('alt="Image placeholder"', $content,
            'the cart thumbnail announces the words "Image placeholder" beside the product name');
        $this->assertStringContainsString('<img alt="" src="{{ get_file($image_url) }}"', $content,
            'the cart thumbnail is no longer marked decorative beside the name cell that repeats it');
    }

    #[Test]
    public function test_the_store_guard_runs_before_the_total_it_used_to_follow(): void
    {
        $content = $this->content();

        $guard = strpos($content, '@continue(!$product || getCurrentStore() != $product->store_id)');
        $accumulate = strpos($content, '$total = $total + (float) $details[');

        $this->assertNotFalse($guard, 'the till no longer guards the row against a missing product '
            . 'and a foreign store before using it');
        $this->assertNotFalse($accumulate, 'the Sub Total is no longer accumulated here, so the '
            . 'ordering this case measures has moved somewhere this test cannot see');

        $this->assertLessThan($accumulate, $guard,
            'the store guard has moved back BELOW the accumulation, so a line the guard rejects '
            . 'moves the displayed Sub Total and Total again — fail-open ordering');

        $this->assertSame(1, substr_count($content, '$total = $total + (float) $details['),
            'the Sub Total is accumulated in more than one place');

        /* The old shape, kept as a named absence: the guard used to be an `@if` wrapping the row,
           which is what allowed the accumulation to sit above it. */
        $this->assertStringNotContainsString(
            '@if (getCurrentStore() == $product->store_id)',
            $content,
            'the row-wrapping store `@if` is back, which is the shape that let the total run ahead '
            . 'of the guard',
        );
    }

    #[Test]
    public function test_the_empty_state_and_pay_are_keyed_on_rows_drawn_not_on_the_session(): void
    {
        $content = $this->content();

        $this->assertStringContainsString('@if ($ssDrawnLines === 0)', $content,
            'the empty state is keyed on something other than the number of rows drawn, so a cart '
            . 'whose every line the store guard rejects renders an empty table with no empty state');
        $this->assertStringContainsString('@if ($ssDrawnLines > 0)', $content,
            'the PAY button is enabled on a cart that drew no rows again');
        $this->assertStringContainsString('$ssDrawnLines++;', $content,
            'nothing increments the drawn-row counter the two assertions above depend on');

        $this->assertStringNotContainsString(
            'session($lastsegment) && !empty(session($lastsegment)) && count(session($lastsegment)) > 0',
            $content,
            'the session-emptiness test is back; it answers a different question from "did any row '
            . 'survive the store guard"',
        );
    }

    #[Test]
    public function test_the_raw_print_sites_are_unchanged_in_number_and_shape(): void
    {
        $src = $this->source();

        $this->assertSame(4, substr_count($src, '{!!'),
            'the number of raw print sites on the till has changed, which is a census edit: see '
            . 'docs/security/J43-OUTPUT-ESCAPING-CENSUS.md');

        preg_match_all('~\{!!\s*(\S+)~', $src, $m);

        foreach ($m[1] as $expression) {
            $this->assertStringStartsWith('Form::', $expression, sprintf(
                'a raw print on the till is now `%s`; every one of them was a Laravel Collective '
                . 'form helper, which is safe by shape',
                $expression,
            ));
        }
    }

    #[Test]
    public function test_the_redesign_moved_no_authorisation(): void
    {
        $src = $this->source();

        preg_match_all('/@permission\(\s*[\'"]([^\'"]+)/', $src, $m);

        $this->assertSame(['Create Pos'], array_values(array_unique($m[1])),
            'the set of permissions gating parts of the till has changed. PAY is gated by '
            . '`Create Pos` and nothing else was, so an added or dropped directive changes who can '
            . 'take money at the counter');

        /* THE DETECTOR PREMISE. An empty or wrong result here would otherwise be indistinguishable
           from a regex that stopped matching. */
        preg_match_all(
            '/@permission\(\s*[\'"]([^\'"]+)/',
            "@permission('Probe A')\n@permission(\"Probe B\")\n",
            $probe,
        );
        $this->assertSame(['Probe A', 'Probe B'], $probe[1],
            'the `@permission` detector no longer matches either quoting style, so the assertion '
            . 'above cannot be trusted in either direction');

        /* The gated tile is a BUTTON inside a wrapper that is not gated, so a merchant without
           `Create Pos` gets the Empty Cart action and no hole in the layout. */
        $this->assertMatchesRegularExpression(
            '/@permission\(\'Create Pos\'\)\s*<button type="button" class="ss-btn ss-btn--primary/',
            $src,
            'the `Create Pos` gate no longer wraps exactly the PAY button',
        );
    }

    #[Test]
    public function test_every_design_system_class_the_till_names_is_one_that_exists(): void
    {
        $content = $this->content();

        /* Echoes are blanked FIRST: `class="ss-badge--{{ $x }}"` would otherwise contribute the
           fragment `ss-badge--`, and a `\bss-[a-z0-9_]+` token regex stops at the first hyphen, so
           `ss-pos-cart` would be censused as the non-existent `ss-pos`. Both failure modes were
           measured on this branch. */
        $blanked = (string) preg_replace(['~\{\{.*?\}\}~s', '~\{!!.*?!!\}~s'], '', $content);

        preg_match_all('~class="([^"]*)"~', $blanked, $attributes);

        $named = [];
        foreach ($attributes[1] as $attribute) {
            foreach (preg_split('~\s+~', trim($attribute)) ?: [] as $token) {
                if (str_starts_with($token, 'ss-') && !str_ends_with($token, '-')) {
                    $named[$token] = true;
                }
            }
        }

        $this->assertNotEmpty($named, 'the census found no design-system classes at all, so it is '
            . 'measuring nothing');

        $sheet = (string) preg_replace('~/\*.*?\*/~s', '', $this->raw(self::DS_SHEET));

        foreach (array_keys($named) as $class) {
            $this->assertSame(1, preg_match('/\.' . preg_quote($class, '/') . '(?=[\s,:{.>+~\[])/', $sheet),
                sprintf(
                    '`.%s` is not declared by the design system. A plausible class that does not '
                    . 'exist is invisible: the till still renders, with none of the styling the '
                    . 'markup claims',
                    $class,
                ),
            );
        }
    }

    #[Test]
    public function test_every_identifier_the_script_block_binds_survived_the_redesign(): void
    {
        $content = $this->content();

        /* Two lists, because the till writes ids in two syntaxes: as an HTML attribute, and as a
           Laravel Collective option. Looking for only the first spelling reported `#vc_name_hidden`
           missing when it is right there in a `Form::hidden` call — a dangerous-spellings list
           wearing a safe-set costume, in the census that exists to catch exactly that. */
        foreach (['carthtml', 'tbody', 'categories-listing', 'product-listing', 'searchproduct',
                  'searchproductsku', 'store_id', 'displaytotal', 'discounttotal', 'empty_cart',
                  'btn-pur'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $content,
                "`#{$id}` is gone from the till and the script block binds to it");
        }

        foreach (['customer', 'discount', 'delete-form-emptycart',
                  'vc_name_hidden', 'discount_hidden'] as $id) {
            $this->assertStringContainsString("'id' => '" . $id . "'", $content,
                "`#{$id}` is gone from the till and the script block binds to it");
        }

        foreach (['customer_select', 'quantity buttons_added', 'input-number', 'total_orignal_price',
                  'show_confirm', 'table-responsive', 'pos-table', 'cart-images', 'card-image',
                  'product-body-nop', 'total-section', 'left-inner', 'right-inner', 'billing-price',
                  'tab-content', 'pro-cat', 'search-btn', 'input-group-prepend'] as $hook) {
            $this->assertStringContainsString($hook, $content,
                "`{$hook}` is gone from the till; it is a script hook or a live host-geometry class");
        }

        $this->assertStringContainsString("@stack('AddBarcodeSearch')", $content,
            'the barcode-search extension point a module pushes into is gone');
    }

    #[Test]
    public function test_the_two_handlers_other_files_cite_by_name_are_still_named_that(): void
    {
        /* SIX CITATIONS TO THIS VIEW WERE SILENTLY STALE THE MOMENT THIS SLICE SPLICED 171 LINES
           ABOVE THEM — four in `PosController`, two in `PosSaleIdempotencyTest`, one in the Phase
           02 ledger — all pointing at `:829`, `:866`, `:836-841` and `:857-861`, and NOTHING
           asserted any of them. They were converted to name these two jQuery handlers instead,
           which a grep finds and an insertion cannot move. This case is the guard the line keys
           never had: if a handler is renamed, the citations that now depend on the name fail here
           rather than quietly pointing at the wrong code. */
        $script = explode("@push('custom-script')", $this->raw(self::VIEW))[1] ?? '';

        $this->assertNotSame('', $script, 'the script block is gone, so the citations that name '
            . 'its handlers have nothing left to point at');

        $this->assertStringContainsString(
            "\$(document).on('click', '.payment-done-btn', function(e) {",
            $script,
            'the `.payment-done-btn` click handler has been renamed or removed. Four docblocks in '
            . '`PosController`, two in `PosSaleIdempotencyTest` and one Phase 02 ledger row cite '
            . 'it by that name as the request that posts the sale',
        );

        $this->assertStringContainsString(
            'data-pos-ajax-popup="true"]',
            $script,
            'the `[data-pos-ajax-popup]` click handler has been renamed or removed. The same '
            . 'docblocks cite it as the second request of the same click, the one that fetches '
            . 'the receipt',
        );

        foreach (["\$('#vc_name_hidden').val()", "\$('#store_id').val()",
                  "\$('#discount_hidden').val()", "\$('.totalamount').text()"] as $field) {
            $this->assertStringContainsString($field, $script, sprintf(
                '`%s` is gone from the sale payload. `PosController`\'s F269 docblock cites that '
                . 'payload by its four field names as the reason two walk-ins hashed identically',
                $field,
            ));
        }
    }
}
