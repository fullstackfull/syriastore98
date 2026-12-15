<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * SIX MERCHANT-ADMIN CONTROLS THAT THE BROWSER COMPUTES NO ACCESSIBLE NAME FOR.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-12-01, in two steps, and the SECOND step is the one that matters.
 *
 * Step 1 -- the four-combination merchant-admin sweep (61 surfaces x 4 combinations, 244 of 244
 * cells, APP_DEBUG off) reported 76 nameless-control findings in 11 distinct shapes.
 *
 * Step 2 -- EVERY ONE OF THE ELEVEN WAS RE-READ FROM THE BROWSER'S OWN ACCESSIBILITY TREE
 * (`Accessibility.getPartialAXTree` over CDP), because the sweep's `accName()` is a hand-rolled
 * approximation and CLAUDE.md's standing warning is that a quick probe is not the instrument. That
 * refuted FIVE of the eleven and confirmed six:
 *
 *     REFUTED (the browser names them, from a descendant `img[alt]` the sweep does not read)
 *       /users      a[href$=avatar-placeholder.svg]  -> "Profile photo of Rami Haddad"
 *       /dashboard  a.user-img                       -> "user-image"
 *       /dashboard  a.rounded-1                      -> "Damask Cotton Scarf"
 *       /stock-report a.buttons-reset                -> "Reset"
 *       /stock-report a.buttons-reload               -> "Reload"
 *
 *     CONFIRMED (name is genuinely the empty string)
 *       /app-setting  a[href*=logo.png]   x2   role=link      name=""
 *       /stock-report a.page-link         x9   role=link      name=""
 *       /order/create button.remove-product    role=button    name=""
 *       /order/create input.product-price      role=spinbutton name=""
 *       /order/create input.product-subtotal   role=textbox   name=""
 *
 * AND THE SWEEP MISSED ONE THAT THE BROWSER AGREES IS NAMELESS: `input.product-qty`, role
 * spinbutton, name "". Its `value="1"` satisfied the sweep's fallback, and `value` is NOT an
 * accessible-name source for a number field -- only for `input[type=button|submit|reset]`. So the
 * approximation was wrong in BOTH directions, which is why the fix below is driven by the
 * accessibility tree and not by the sweep's own list.
 *
 * ON THE FOUR `<label class="form-label">` ELEMENTS IN THE ORDER-CREATE PRODUCT ROW: they carried
 * no `for` and did not wrap their control, so they were captions rather than labels. Two of the
 * four controls therefore announced nothing at all and the other two announced their own value.
 * The repair is `for`/`id` on all four, in BOTH copies of the row -- the Blade one and the
 * JavaScript template `#add-product` appends -- because a merchant who adds a second line gets the
 * second copy, and a fix to one is invisible in the other.
 *
 * THE ASSERTIONS ARE SCOPED TO THE BLOCK, not to the file. CLAUDE.md records a 44px mutation that
 * survived because another component in the same sheet carried the same rule, so each assertion
 * below counts sites inside the markup it is about.
 */
class MerchantAdminAccessibleNamesTest extends TestCase
{
    use StripsSourceComments;

    private const APP_SETTING = 'resources/views/AppSetting/index.blade.php';
    private const CREATE_ORDER = 'resources/views/order/createOrder.blade.php';

    /**
     * The six views whose DataTables pagination is icon-only, with the MEASURED number of
     * `language.paginate` blocks in each. The count is the assertion: a view with three tables has
     * three blocks and fixing one of them is not fixing the view.
     *
     * @var array<string, int>
     */
    private const DATATABLE_VIEWS = [
        'resources/views/reports/stock_report.blade.php' => 3,
        'resources/views/country/index.blade.php' => 3,
        'resources/views/woocommerce/product.blade.php' => 1,
        'resources/views/woocommerce/category.blade.php' => 1,
        'resources/views/woocommerce/coupon.blade.php' => 1,
        'resources/views/woocommerce/customer.blade.php' => 1,
    ];

    /**
     * THE TWO FULL-SIZE IMAGE LINKS ON /app-setting. Measured name="" because the `<img>` inside
     * carried no `alt` -- and the five REFUTED findings above are all cases where an `alt` is
     * exactly what gave the link its name, so this is the same repair the codebase already relies
     * on elsewhere.
     */
    public function test_the_app_setting_logo_links_name_themselves(): void
    {
        $source = $this->sourceWithoutComments(self::APP_SETTING);

        foreach ([
            ['id' => 'invoiceLogo', 'label' => 'Invoice Logo'],
            ['id' => 'storeImage', 'label' => 'Store Image'],
        ] as $image) {
            $this->assertSame(
                1,
                preg_match('/<img[^>]*id="' . $image['id'] . '"[^>]*>/s', $source, $m),
                self::APP_SETTING . ': no <img id="' . $image['id'] . '"> to measure'
            );

            $this->assertMatchesRegularExpression(
                '/alt="\{\{ __\(\'' . preg_quote($image['label'], '/') . '\'\) \}\}"/',
                $m[0],
                self::APP_SETTING . ": the <img id=\"{$image['id']}\"> has no translated alt, so the "
                . 'anchor wrapping it computes an EMPTY accessible name -- measured over CDP, '
                . 'role=link name="". An image link with no name announces only "link".'
            );
        }
    }

    /**
     * THE DATATABLES PAGINATION ARROWS. `language.paginate` replaces the control's whole contents
     * with an `<i>` glyph, so name-from-content finds nothing: measured role=link name="" on nine
     * page links. A `title` on the `<i>` would not help -- measured on a synthetic page,
     * `<a href="#"><i title="Reset"></i></a>` computes name "".
     */
    public function test_every_icon_only_datatables_pagination_control_carries_a_hidden_label(): void
    {
        foreach (self::DATATABLE_VIEWS as $view => $expectedBlocks) {
            $source = $this->sourceWithoutComments($view);

            $blocks = preg_match_all('/paginate:\s*\{(.*?)\}/s', $source, $m);

            $this->assertSame(
                $expectedBlocks,
                $blocks,
                $view . ': the number of DataTables `paginate` language blocks has moved from the '
                . 'measured ' . $expectedBlocks . '. Counting them is the point -- a view with '
                . 'three tables has three, and repairing one is not repairing the view.'
            );

            foreach ($m[1] as $i => $block) {
                foreach (['next', 'previous'] as $direction) {
                    $this->assertSame(
                        1,
                        preg_match('/' . $direction . ':\s*\'([^\']*)\'/', $block, $arrow),
                        $view . ": paginate block #$i has no `$direction:` arrow to measure"
                    );

                    $this->assertStringContainsString(
                        'ss-visually-hidden',
                        $arrow[1],
                        $view . ": paginate block #$i's `$direction` arrow is an icon with no "
                        . 'screen-reader label, so it computes an empty accessible name. '
                        . '`.ss-visually-hidden` is the design system\'s own, and the contrast '
                        . 'harness already excludes it by ancestor so it adds no finding.'
                    );
                    $this->assertMatchesRegularExpression(
                        '/aria-hidden="true"/',
                        $arrow[1],
                        $view . ": paginate block #$i's `$direction` glyph is not hidden from the "
                        . 'accessibility tree, so the control announces the icon font as well'
                    );
                }
            }
        }
    }

    /**
     * BOTH COPIES OF THE ORDER-CREATE PRODUCT ROW. The Blade one renders the first line; the
     * JavaScript template behind `#add-product` renders every line after it. A fix to one is
     * invisible in the other, which is why both are counted here.
     */
    public function test_both_copies_of_the_order_product_row_label_their_controls(): void
    {
        $source = $this->sourceWithoutComments(self::CREATE_ORDER);

        /* The row markup appears twice: once as Blade, once inside a JS template literal. Both
           start at `class="product-item row` and end at the closing of their last column. */
        $rows = preg_match_all('/class="product-item row.*?remove-product.*?<\/button>/s', $source, $m);

        $this->assertSame(
            2,
            $rows,
            self::CREATE_ORDER . ': expected exactly TWO copies of the product row (the Blade one '
            . 'and the `#add-product` JavaScript template). Found ' . $rows . '. If a third copy '
            . 'appeared, it needs the same labels.'
        );

        foreach ($m[0] as $i => $row) {
            /* Every label must point at a control, and every control must carry that id. */
            $labels = preg_match_all('/<label class="form-label" for="([^"]+)"/', $row, $forAttrs);

            $this->assertSame(
                4,
                $labels,
                self::CREATE_ORDER . " row copy #$i: expected 4 labels carrying `for` (product, "
                . 'quantity, price, subtotal). A `<label>` with no `for` that does not wrap its '
                . 'control is a caption, not a label: measured role=spinbutton name="" on the '
                . 'price and quantity fields, and role=textbox name="" on the subtotal.'
            );

            foreach ($forAttrs[1] as $id) {
                $this->assertMatchesRegularExpression(
                    '/id="' . preg_quote($id, '/') . '"/',
                    $row,
                    self::CREATE_ORDER . " row copy #$i: the label points at id=\"$id\" and no "
                    . 'control in the row carries it, so the association is dead'
                );
            }

            $this->assertSame(
                1,
                preg_match('/<button[^>]*remove-product[^>]*>/s', $row, $button),
                self::CREATE_ORDER . " row copy #$i: no remove-product button to measure"
            );
            $this->assertStringContainsString(
                'aria-label',
                $button[0],
                self::CREATE_ORDER . " row copy #$i: the remove button's only content is an "
                . '`<i class="ti ti-trash">`, so it computes role=button name="" -- a screen '
                . 'reader announces "button" for the control that deletes an order line.'
            );
        }
    }

    /**
     * Both halves of the one new string, by name. A repo-wide ar/en symmetry ratchet is satisfied
     * by a SYMMETRIC PAIR OF ABSENCES, so the string this change introduces is asserted here.
     */
    public function test_the_new_string_is_translated_in_both_catalogues(): void
    {
        $root = dirname(__DIR__, 3);
        $ar = json_decode(file_get_contents($root . '/resources/lang/ar.json'), true);
        $en = json_decode(file_get_contents($root . '/resources/lang/en.json'), true);

        $key = 'Remove this product from the order';

        $this->assertArrayHasKey($key, $en, "en.json has no entry for \"$key\"");
        $this->assertArrayHasKey($key, $ar, "ar.json has no entry for \"$key\"");
        $this->assertNotSame('', trim((string) $ar[$key]), "ar.json's \"$key\" is empty");
    }

    /**
     * PREMISE: the design system really does define the screen-reader-only class this repair uses.
     * A class that does not exist turns a hidden label into ordinary visible text -- which is the
     * failure mode `store-syria-ds.css`'s own note on `.ss-visually-hidden` records, and the exact
     * shape of the `.ss-text-muted` defect this lane fixed the day before.
     */
    public function test_premise_the_screen_reader_only_class_exists(): void
    {
        $css = $this->sourceWithoutComments('public/css/store-syria-ds.css');

        $this->assertMatchesRegularExpression(
            '/\.ss-visually-hidden\s*\{[^}]*position:\s*absolute/s',
            $css,
            'the design system no longer defines `.ss-visually-hidden`, so every hidden label this '
            . 'file asserts would render as ordinary visible text in the middle of a pagination '
            . 'control'
        );
    }
}
