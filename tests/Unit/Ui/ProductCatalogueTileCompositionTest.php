<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-F-02` — THE PRODUCT CATALOGUE GRID, ASSERTED AS STRUCTURE RATHER THAN APPEARANCE.
 * =================================================================================================
 *
 * `/product-list` is the merchant's catalogue. The aiming list in
 * `PHASE-2.5-OPEN-OWNER-DECISIONS-2026-11-30.md` §2 records it at 31 page controls of which 20
 * were visible, and 18 targets under the owner's 44px floor — and the control count was the least
 * of what was wrong with it. Nine composition defects were measured on the rendered page before
 * this change; the view's own header names all nine. The ones asserted below are the ones a
 * status code, a contrast sweep and a control census all read straight through:
 *
 *   1. THE COVER IMAGE HAD NO ELSE ARM, so a product without one rendered no frame at all and the
 *      grid was ragged. Measured: 0 of 11 cards carried an image. The frame is now unconditional.
 *   2. THE PRODUCT NAME WAS AN ANCHOR WITH NO DESTINATION — it looked like a link, took no focus,
 *      announced nothing and went nowhere. The only way into a product was the kebab.
 *   3. FOUR `<h6>` PER CARD WERE VALUE HOLDERS, so eleven products produced forty-four headings
 *      that are not headings. The card now has ONE heading and it is the product's name.
 *   4. THREE NESTED HOST CARD SHELLS PER PRODUCT — thirty-three for eleven products. One card per
 *      thing; a card inside a card is a layout failure.
 *   5. LABEL AFTER VALUE, in muted small text. The design system's grammar is key then value, and
 *      a definition list says which is which to a screen reader as well as to the eye.
 *   6. AN EMPTY CATALOGUE RENDERED NOTHING AT ALL — a blank page on the one screen where a new
 *      merchant most needs to be told what to do.
 *
 * AND THE GATES ARE UNCHANGED, asserted as a multiset: a composition change that moved an
 * authorisation would be a security change wearing a design change's clothes. The `Create Product`
 * permission now wraps the add tile INCLUDING its grid cell, which is the `/deliveryboy` fix of
 * the same pass — before, a merchant without it received an empty cell.
 *
 * WHY STRUCTURE AND NOT PIXELS. The capture evidence for this surface is real and is committed
 * under `docs/development/phase-2.5/evidence/f02-premium-merchant-2026-12-16/`, taken in all four
 * combinations with `APP_DEBUG` off. What it cannot do is fail in CI, so everything readable from
 * the source is asserted here. Nobody has looked at this screen with human eyes and the two Arabic
 * strings it adds have not had a native reader; both are stated in the view's own header.
 */
final class ProductCatalogueTileCompositionTest extends TestCase
{
    private const VIEW = 'resources/views/product/list.blade.php';

    private function source(): string
    {
        $path = base_path(self::VIEW);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** The view with its Blade comments removed: prose about a class is not a use of it. */
    private function markup(): string
    {
        $markup = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->source());

        $this->assertStringContainsString('ssp-tiles', $markup, 'Premise: the grid is gone.');

        return $markup;
    }

    #[Test]
    public function test_the_card_heading_is_the_product_name_and_it_is_a_real_link(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/<h2[^>]*class="ss-card__title[^"]*"[^>]*>\s*<a class="ssp-tile__link" href="\{\{ route\(\'product\.edit\', \$product->id\) \}\}">\s*<bdi>\{\{ \$product->name \}\}<\/bdi>/s',
            $markup,
            'The product name is no longer the card\'s heading, or no longer a real anchor with a '
            . 'destination. Both halves matter: before this redesign the name WAS an anchor and had '
            . 'no href at all, so it announced nothing and went nowhere.'
        );

        /* ONE heading per card. Four <h6> value holders per card is the shape that was replaced. */
        $this->assertSame(
            0,
            preg_match_all('/<h6[^>]*>/', $markup),
            'An <h6> is back in the catalogue tile. Four of them per card were value holders, so '
            . 'eleven products produced forty-four headings that name nothing.'
        );

        $this->assertSame(
            1,
            preg_match_all('/<h2[^>]*class="ss-card__title/', $markup),
            'The tile has more than one heading, or none. The product is one thing and its name '
            . 'is its heading.'
        );
    }

    #[Test]
    public function test_every_tile_carries_a_media_frame_whether_or_not_there_is_an_image(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/@if \(filled\(\$ssCover\)\).*?class="ssp-media".*?@else.*?class="ssp-media ssp-media--empty"/s',
            $markup,
            'The cover-image conditional has lost its else arm. That is the measured defect: with '
            . 'no else, 0 of 11 cards rendered a frame and the grid was ragged, because the '
            . 'column is nullable on every store.'
        );

        /* The image is decoration; the name beside it is the card's heading. An unnamed link
           around the raw upload is the defect /deliveryboy closed earlier in this same pass. */
        $this->assertSame(
            1,
            preg_match_all('/<img class="ssp-media__img"[^>]*alt=""/', $markup),
            'The tile image has lost its empty alt, so the product name is announced twice per '
            . 'card — or the image is wrapped in something that needs a name and has none.'
        );

        $this->assertStringNotContainsString(
            'get_file($product->cover_image_path)" target',
            $markup,
            'The cover image is a link to the raw upload again: an unnamed link per card.'
        );
    }

    #[Test]
    public function test_the_facts_are_a_definition_list_with_the_key_before_the_value(): void
    {
        $markup = $this->markup();

        $this->assertStringContainsString('<dl class="ss-deflist">', $markup,
            'The tile\'s facts are no longer a definition list.');

        foreach (['Price', 'Stock Quantity', 'Variants'] as $key) {
            $this->assertMatchesRegularExpression(
                '/<dt class="ss-deflist__key">\{\{ __\(\'' . preg_quote($key, '/') . '\'\) \}\}<\/dt>\s*<dd class="ss-deflist__val">/s',
                $markup,
                'The "' . $key . '" row is no longer a key/value pair in document order. Before '
                . 'this redesign the value came first and the label followed it in muted small '
                . 'text, which inverts the design system\'s grammar and tells a screen reader '
                . 'nothing about which is which.'
            );
        }

        $this->assertStringContainsString('class="ss-money"', $markup,
            'The price has lost the design system\'s money class, which carries tabular figures '
            . 'and bidi isolation — a Latin digit run beside Arabic text reorders without it.');
    }

    #[Test]
    public function test_one_card_shell_per_product(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            preg_match_all('/<article class="ss-card ssp-tile">/', $markup),
            'The tile is no longer exactly one design-system card per product.'
        );

        $this->assertSame(
            0,
            preg_match_all('/<div class="card[\s"]/', $markup),
            'A host Bootstrap card shell is back inside the catalogue grid. There were THREE '
            . 'nested per product before this redesign — thirty-three shells for eleven products '
            . '— and a card inside a card is a layout failure, not a style preference.'
        );
    }

    #[Test]
    public function test_an_empty_catalogue_says_what_to_do(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/@if \(isset\(\$products\) && \$products->isEmpty\(\)\)\s*<x-ss\.empty/s',
            $markup,
            'An empty catalogue renders nothing again. A new merchant\'s first visit to this '
            . 'screen is the one that most needs an instruction, and a blank page answers 200.'
        );
    }

    #[Test]
    public function test_the_primary_action_is_visible_and_only_deletion_is_behind_the_menu(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/<div class="ss-card__footer ss-card__footer--between">.*?<a href="\{\{ route\(\'product\.edit\', \$product->id\) \}\}" class="ss-btn ss-btn--secondary ss-btn--sm">/s',
            $markup,
            'Edit is no longer a visible control in the tile footer. Before this redesign every '
            . 'action on the catalogue was behind a 20x20 kebab.'
        );

        $this->assertMatchesRegularExpression(
            '/aria-label="\{\{ __\(\'More actions\'\) \}\}: \{\{ \$product->name \}\}"/',
            $markup,
            'The kebab no longer names which product it acts on, so eleven of them announce the '
            . 'same thing.'
        );
    }

    #[Test]
    public function test_the_add_tile_and_its_grid_cell_are_both_inside_the_permission(): void
    {
        $markup = $this->markup();

        $this->assertMatchesRegularExpression(
            '/@permission\(\'Create Product\'\)\s*<a class="ssp-new"/s',
            $markup,
            'The add tile\'s own element is outside the Create Product permission again, so a '
            . 'merchant without it receives an empty grid cell — the defect the driver roster '
            . 'closed earlier in this pass.'
        );
    }

    /**
     * MEASURED, NOT PREFERRED. On the rendered grid at 1440px every tile's name box is 45px — the
     * name is not the cause — while the meta row is 30px on most cards and 60px on the one card
     * per row whose category name pushes the stock badge onto a second line. Every row therefore
     * had exactly one card whose fact list began 30px below its neighbours'. Reserving the slot
     * takes the spread to 0 in every row, re-measured in the browser.
     *
     * The reservation is scoped to the multi-column arm: below the grid's one-column breakpoint
     * there is no neighbour to align with, so a phone pays nothing for it.
     */
    #[Test]
    public function test_the_meta_row_reserves_its_slot_so_the_tiles_interiors_align(): void
    {
        $css = (string) preg_replace(
            '#/\*.*?\*/#s',
            '',
            (string) file_get_contents(base_path('public/css/store-syria-premium-merchant.css'))
        );

        $this->assertMatchesRegularExpression(
            '/@media \(min-width: 30em\) \{\s*\.ssp-tile__meta \{\s*min-block-size: [^;]+;/s',
            $css,
            'The tile meta row no longer reserves its slot inside the multi-column arm, so a card '
            . 'whose category name wraps the stock badge onto a second line starts its fact list '
            . '30px below its neighbours — measured, once per row in an eleven-product grid.'
        );
    }

    #[Test]
    public function test_the_redesign_moved_no_authorisation(): void
    {
        preg_match_all("/@permission\('([^']+)'\)/", $this->markup(), $after);

        $names = $after[1];
        sort($names);

        $this->assertSame(
            ['Create Product', 'Create Product', 'product export', 'product import'],
            $names,
            'The set of permissions this view names has changed. The composition redesign is not '
            . 'allowed to move a gate: that would be a security change wearing a design change\'s '
            . 'clothes. Two Create Product gates are expected — the action bar and the add tile.'
        );

        $this->assertSame(
            substr_count($this->markup(), '@permission('),
            substr_count($this->markup(), '@endpermission'),
            'A permission block is unbalanced, which in Blade silently swallows markup rather '
            . 'than failing.'
        );
    }
}
