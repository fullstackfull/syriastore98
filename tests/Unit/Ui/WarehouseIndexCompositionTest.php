<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-F-02` — THE WAREHOUSE INDEX IS A PREMIUM TILE GRID, NOT A TABLE.
 * =================================================================================================
 *
 * `warehouses/index.blade.php` lists the merchant's stock LOCATIONS. A warehouse is an object a
 * merchant recognises by its name and one or two facts — exactly the catalogue-tile shape that
 * `product/list.blade.php` settled in the first surface of this pass. This screen was a plain
 * `ss-table` of five columns inside a card; it is now the `.ssp-tiles` grid, one `.ssp-tile` per
 * place, reusing the premium internals (`store-syria-premium-merchant.css`) rather than inventing
 * any CSS of its own.
 *
 * WHAT THIS TEST PINS, and why each thing is here rather than taken on trust:
 *
 *   1. THE GRID REPLACED THE TABLE. A `.ssp-tiles` grid, and NOT the old `<table class="table
 *      ss-table">`. The grid's column count comes from the available width, so a tile cannot
 *      disagree with its neighbour the way four fixed Bootstrap column steps could.
 *   2. ONE CARD PER PLACE, WRITTEN ONCE. One `<article class="ss-card ssp-tile">` and one media
 *      frame, produced by one loop — a second hand-written shell is a second thing to drift.
 *   3. THE NAME IS A REAL LINK to the same edit screen the visible Edit button already points at.
 *      `product/list`'s own history records the defect this prevents: a name that LOOKED like a
 *      link, was not focusable, was not announced as one, and went nowhere.
 *   4. THE FACTS ARE A DEFINITION LIST, KEY BEFORE VALUE — the design system's grammar, so the
 *      label is read before the figure.
 *   5. THE ORDER-OF-USE FIGURE CARRIES `ss-num`, so it stays left-to-right on an Arabic page.
 *   6. THE IN-USE STATE IS A BADGE KEYED ON `is_active`, never a bare word, so the painted tone and
 *      the stated state cannot diverge.
 *   7. THE EMPTY SCREEN SAYS SO, through the design system's own `<x-ss.empty>` — the old markup
 *      hid an empty list inside a card with a bare sentence; the grid shows the teaching instead.
 *
 * WHAT IS DELIBERATELY UNTOUCHED, AND IS ASSERTED AS UNTOUCHED BY ITS OWN GUARD RATHER THAN HERE:
 * the destroy form's confirmation contract (`ConfirmationDialogContractTest`), the add form's
 * required marker (`RequiredFieldMarkerTest`), the bilingual render and the not-installed notice
 * (`WarehouseScreensRenderBilinguallyTest`, whose `@if (! $installed)` anchor the P04 roster also
 * pins). This test stays on the premium composition and does not duplicate those.
 *
 * Every assertion below is proved to bite by `tests/Support/bin/mutate-p25-f02-premium-merchant.py`;
 * `PremiumMerchantMutationRosterIsLiveTest` refuses the run if any of those anchors stops matching.
 */
final class WarehouseIndexCompositionTest extends TestCase
{
    private const VIEW = 'resources/views/warehouses/index.blade.php';

    /** The view source with every Blade comment stripped — the census-reads-prose rule. */
    private function markup(): string
    {
        $path = base_path(self::VIEW);

        $this->assertFileExists($path);

        $markup = (string) preg_replace(
            '/\{\{--.*?--\}\}/s',
            '',
            (string) file_get_contents($path)
        );

        $this->assertStringContainsString('ssp-tiles', $markup, 'Premise: no tile grid at all.');

        return $markup;
    }

    #[Test]
    public function test_the_places_are_a_tile_grid_not_a_table(): void
    {
        $markup = $this->markup();

        $this->assertStringContainsString('<div class="ssp-tiles">', $markup,
            'The warehouses are no longer laid out as the premium tile grid.');

        $this->assertStringNotContainsString('<table class="table ss-table">', $markup,
            'The host data table is back. This screen lists places a merchant recognises by name, '
            . 'which is the catalogue-tile shape, not a five-column table.');

        $this->assertStringNotContainsString('<th scope="col">', $markup,
            'A table header row is back, so the grid has reverted to a table.');
    }

    #[Test]
    public function test_one_card_shell_and_one_media_frame_per_place(): void
    {
        $markup = $this->markup();

        foreach ([
            '<article class="ss-card ssp-tile">' => 'tile card shell',
            '<span class="ssp-media ssp-media--empty" aria-hidden="true">' => 'media frame',
        ] as $needle => $what) {
            $this->assertSame(
                1,
                substr_count($markup, $needle),
                'The ' . $what . ' is written ' . substr_count($markup, $needle) . ' times rather '
                . 'than once. The tiles are produced by one loop precisely so they cannot drift '
                . 'apart; a second hand-written shell is a second thing to edit.'
            );
        }

        $this->assertSame(0, substr_count($markup, '<div class="card">'),
            'A host Bootstrap card shell is back around a tile. One design-system card per place.');
    }

    #[Test]
    public function test_the_name_is_the_product_name_and_a_real_link_to_edit(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, '<a class="ssp-tile__link" href="{{ route(\'warehouses.edit\', $warehouse[\'id\']) }}">'),
            'The warehouse name is no longer a real link to its edit screen. A name that looks '
            . 'like a link but has no destination is the dead-anchor defect product/list records: '
            . 'not focusable, not announced as a link, going nowhere.'
        );

        $this->assertStringContainsString('<h2 class="ss-card__title h6 mb-0 ssp-tile__name">', $markup,
            'The name is no longer the card\'s single heading at the tile heading level.');
    }

    #[Test]
    public function test_the_facts_are_a_definition_list_with_the_key_before_the_value(): void
    {
        $markup = $this->markup();

        $this->assertStringContainsString('<dl class="ss-deflist">', $markup,
            'The facts are no longer the design system\'s definition list.');

        $this->assertStringContainsString('<dt class="ss-deflist__key">{{ __(\'Code\') }}</dt>', $markup,
            'The Code fact no longer leads with its key, so the figure is read before the label '
            . 'that says what it is.');

        $this->assertStringContainsString('<dt class="ss-deflist__key">{{ __(\'Order of use\') }}</dt>', $markup,
            'The Order-of-use fact no longer leads with its key.');
    }

    #[Test]
    public function test_the_order_of_use_figure_stays_left_to_right(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, '<dd class="ss-deflist__val"><span class="ss-num">{{ $warehouse[\'priority\'] }}</span></dd>'),
            'The order-of-use figure has lost its ss-num wrapper, so the number is reordered by the '
            . 'surrounding Arabic text instead of staying left-to-right.'
        );
    }

    #[Test]
    public function test_the_in_use_state_is_a_badge_keyed_on_is_active(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            preg_match_all('/:tone="\$warehouse\[\'is_active\'\] \? \'success\' : \'neutral\'"/', $markup),
            'The in-use state is no longer a badge whose tone is driven by is_active, so the '
            . 'painted colour and the stated state can diverge.'
        );

        $this->assertStringContainsString(
            ':label="$warehouse[\'is_active\'] ? __(\'In use\') : __(\'Out of service\')"',
            $markup,
            'The in-use badge no longer states which state it shows.'
        );
    }

    #[Test]
    public function test_an_empty_screen_says_what_to_do(): void
    {
        $markup = $this->markup();

        $this->assertSame(
            1,
            substr_count($markup, '@if (count($warehouses) === 0)'),
            'The empty branch is gone, so a store with no warehouses renders an empty grid with no '
            . 'sentence saying the list is empty — the defect product/list\'s own empty state records.'
        );

        $this->assertStringContainsString('<x-ss.empty icon="building-warehouse"', $markup,
            'The empty state is no longer the design system\'s own component.');
    }
}
