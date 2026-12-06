<?php

namespace Tests\Unit\Catalogue;

use App\Services\Catalogue\ProductTemplates;
use App\Support\Catalogue\ProductTemplate;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\StripsSourceComments;

/**
 * PRD-002 — THE PARSING RULE A PRODUCT TEMPLATE RESTS ON, DRIVEN IN BOTH DIRECTIONS.
 * =================================================================================================
 *
 * {@see ProductTemplate} has no I/O, no container and no facade, so these cases run under a bare
 * `PHPUnit\Framework\TestCase` — the arrangement `CatalogueStringsAreTranslatedTest` uses for the
 * four vocabulary classes, and the reason this file can assert the parser's edges without a
 * database.
 *
 * THE CASE THIS FILE EXISTS FOR IS {@see test_an_absent_default_and_a_stated_false_are_different}.
 * Every other property here would survive a lenient parser; that one is what a helpful `??` would
 * destroy, and it would destroy it SILENTLY — the template stored would be valid, just not the
 * merchant's. `J62` recorded the same shape as the first mutation of its roster, and the bundle
 * work found a live instance of it (a present-but-unparseable `pricing_rule_id` degrading to "no
 * rule").
 */
class ProductTemplateTest extends TestCase
{
    use StripsSourceComments;

    public function test_a_template_needs_a_label_and_nothing_else(): void
    {
        $template = ProductTemplate::fromArray(['label' => 'Shoes']);

        $this->assertNotNull($template, 'a template with a name and no defaults is a legitimate '
            . 'template: it names a starting point the merchant will fill in by hand');
        $this->assertSame('Shoes', $template->label());
        $this->assertSame([], $template->defaults());
        $this->assertSame(0, $template->statedCount());
    }

    public function test_a_template_with_no_usable_label_is_refused(): void
    {
        foreach ([
            'absent' => [],
            'empty' => ['label' => ''],
            'whitespace only' => ['label' => "  \t "],
            'not a string' => ['label' => ['Shoes']],
            'null' => ['label' => null],
            'a newline inside it' => ['label' => "Sho\nes"],
            'over the limit' => ['label' => str_repeat('x', ProductTemplate::LABEL_LIMIT + 1)],
            'not an array at all' => 'Shoes',
        ] as $why => $raw) {
            $this->assertNull(
                ProductTemplate::fromArray($raw),
                $why . ': this was accepted as a template name, and a template a merchant cannot '
                . 'read on their own list is one they cannot correct or remove'
            );
        }
    }

    public function test_a_label_at_the_limit_is_accepted_and_trimmed(): void
    {
        $atLimit = str_repeat('x', ProductTemplate::LABEL_LIMIT);

        $this->assertNotNull(ProductTemplate::fromArray(['label' => $atLimit]),
            'the bound is off by one: a label of exactly the limit is refused');

        $this->assertSame('Shoes', ProductTemplate::fromArray(['label' => '  Shoes  '])?->label());
    }

    /**
     * THE CASE THE PARSER EXISTS FOR.
     *
     * `status => false` is "create it as a draft", a decision. An absent `status` is "this template
     * says nothing about publishing". `??` cannot tell those apart, and a form that treated the
     * second as the first would quietly publish every product spawned from every template that
     * happens not to mention it.
     */
    public function test_an_absent_default_and_a_stated_false_are_different(): void
    {
        $silent = ProductTemplate::fromArray(['label' => 'T']);
        $draft = ProductTemplate::fromArray(['label' => 'T', 'status' => '0']);
        $live = ProductTemplate::fromArray(['label' => 'T', 'status' => '1']);

        $this->assertFalse($silent->has('status'), 'an absent key reads as stated');
        $this->assertNull($silent->value('status'));

        $this->assertTrue($draft->has('status'), 'a stated false reads as unstated, which is the '
            . 'reading that silently publishes a draft template\'s products');
        $this->assertFalse($draft->value('status'));

        $this->assertTrue($live->has('status'));
        $this->assertTrue($live->value('status'));

        $this->assertSame(1, $draft->statedCount());
    }

    public function test_the_same_distinction_holds_for_stock_tracking(): void
    {
        $untracked = ProductTemplate::fromArray(['label' => 'T', 'track_stock' => 0]);

        $this->assertTrue($untracked->has('track_stock'));
        $this->assertFalse($untracked->value('track_stock'));
    }

    public function test_an_unrecognised_flag_refuses_the_whole_template(): void
    {
        foreach (['yes', 2, '', null, [], 'maybe'] as $posted) {
            $this->assertNull(
                ProductTemplate::fromArray(['label' => 'T', 'status' => $posted]),
                'an unrecognised flag was accepted, so a template now carries a publish decision '
                . 'nobody made'
            );
        }
    }

    public function test_an_id_is_parsed_strictly(): void
    {
        $this->assertSame(7, ProductTemplate::fromArray(['label' => 'T', 'category_id' => '7'])?->value('category_id'),
            'a posted id arrives as a string and must be stored as an integer');

        foreach (['5.9', '5abc', '0', 0, '', null, -3, ['7'], 'abc'] as $bad) {
            $this->assertNull(
                ProductTemplate::fromArray(['label' => 'T', 'category_id' => $bad]),
                'a present but unusable id was not refused — the exact shape that degraded a '
                . 'bundle to "no pricing rule" while reporting success'
            );
        }
    }

    public function test_an_id_list_is_refused_whole_when_one_member_is_bad(): void
    {
        $this->assertSame(
            [3, 5],
            ProductTemplate::fromArray(['label' => 'T', 'tax_ids' => ['3', '5', '3']])?->value('tax_ids'),
            'duplicates are not collapsed, so the same tax can be stored twice'
        );

        $this->assertNull(
            ProductTemplate::fromArray(['label' => 'T', 'tax_ids' => ['3', 'nope']]),
            'one bad member was dropped and the rest kept, so a template silently charges the '
            . 'wrong taxes on every product spawned from it'
        );

        $this->assertNull(ProductTemplate::fromArray(['label' => 'T', 'tax_ids' => 'not an array']));
    }

    public function test_an_empty_placeholder_member_is_skipped_rather_than_refused(): void
    {
        $template = ProductTemplate::fromArray(['label' => 'T', 'tag_ids' => ['', '4']]);

        $this->assertNotNull($template, 'the placeholder option the shipped selects carry posts an '
            . 'empty member, and refusing it makes an untouched control an error');
        $this->assertSame([4], $template->value('tag_ids'));
    }

    public function test_an_empty_id_list_states_nothing_rather_than_clearing(): void
    {
        $template = ProductTemplate::fromArray(['label' => 'T', 'tag_ids' => []]);

        $this->assertNotNull($template);
        $this->assertFalse(
            $template->has('tag_ids'),
            'an empty list was stored as a stated default, so applying the template would clear '
            . 'whatever the form had — a decision nobody made'
        );
    }

    public function test_only_the_three_tax_statuses_are_accepted(): void
    {
        foreach (ProductTemplate::TAX_STATUSES as $status) {
            $this->assertSame(
                $status,
                ProductTemplate::fromArray(['label' => 'T', 'tax_status' => $status])?->value('tax_status')
            );
        }

        foreach (['Taxable', 'taxable ', 'shipping', 1, null, ['none']] as $bad) {
            $this->assertNull(ProductTemplate::fromArray(['label' => 'T', 'tax_status' => $bad]));
        }
    }

    public function test_the_stored_shape_round_trips(): void
    {
        $raw = [
            'label' => 'Shoes',
            'category_id' => 4,
            'tag_ids' => [1, 2],
            'tax_status' => 'taxable',
            'status' => false,
        ];

        $first = ProductTemplate::fromArray($raw);
        $second = ProductTemplate::fromArray($first->toArray());

        $this->assertNotNull($second, 'a template this class wrote cannot be read back');
        $this->assertSame($first->toArray(), $second->toArray());
        $this->assertSame($first->defaults(), $second->defaults());
    }

    /**
     * EVERY ID FIELD NAMES A TABLE, AND EVERY TABLE HAS A READER — ASSERTED IN BOTH DIRECTIONS.
     *
     * This is the one case here that is really about the SERVICE, and it is the reason it exists: a
     * field added to {@see ProductTemplate::SINGLE_IDS} with no entry in `referencedRows()` would be
     * stored with NO OWNERSHIP CHECK AT ALL, and a table in `referencedRows()` with no reader in
     * `ProductTemplates::READERS` would refuse every template that used it. Neither shows up as a
     * failure anywhere else, and the first one is a cross-tenant reference arriving through a screen
     * that never mentions another store.
     */
    public function test_every_id_field_names_a_table_and_every_table_has_a_reader(): void
    {
        $everyField = [];

        foreach (ProductTemplate::SINGLE_IDS as $field) {
            $everyField[$field] = 1;
        }

        foreach (ProductTemplate::ID_LISTS as $field) {
            $everyField[$field] = [1];
        }

        $template = ProductTemplate::fromArray(['label' => 'T'] + $everyField);

        $this->assertNotNull($template, 'a template naming every id field does not parse, so this '
            . 'census is measuring nothing');

        $tables = array_keys($template->referencedRows());

        $this->assertCount(
            count($everyField),
            $tables,
            'an id field names no table in referencedRows(), so it would be stored with no '
            . 'ownership check: ' . implode(', ', array_keys($everyField))
        );

        $readers = (new ReflectionClass(ProductTemplates::class))->getConstant('READERS');

        $this->assertSame(
            [],
            array_diff($tables, array_keys($readers)),
            'a referenced table has no reader in ProductTemplates::READERS, so its ownership check '
            . 'cannot run'
        );

        $this->assertSame(
            [],
            array_diff(array_keys($readers), $tables),
            'a reader names a table no field references — a dead entry, which is how the next '
            . 'reader concludes the set is complete when it is not'
        );
    }

    /**
     * THE THREE FAMILIES THIS TEMPLATE DELIBERATELY DOES NOT CARRY, asserted over the source.
     *
     * A prose promise in a docblock is not a guard: a later slice adding `price` or
     * `stock_order_status` to the field lists would be doing something the owner reserved
     * (`INV-004`'s default, and a second pricing mechanism `ARCH-002` forbids) and nothing would
     * say so. Comments are stripped, because the class's own docblock NAMES all three while
     * explaining their absence — the census-reads-its-own-prose trap CLAUDE.md records eight
     * instances of.
     */
    public function test_the_field_lists_carry_no_price_no_identity_and_no_backorder_choice(): void
    {
        $fields = array_merge(
            ProductTemplate::SINGLE_IDS,
            ProductTemplate::ID_LISTS,
            ProductTemplate::FLAGS,
            ['tax_status']
        );

        foreach (['price', 'sale_price', 'cost_price', 'stock_order_status', 'name', 'slug', 'sku'] as $forbidden) {
            $this->assertNotContains(
                $forbidden,
                $fields,
                $forbidden . ' is now a template field. Each of the three families is reserved: '
                . 'the backorder choice by INV-004 ("prevent selling above available by default"), '
                . 'money by ARCH-002, and identity because a pre-filled name creates duplicates '
                . 'whose slug then collides.'
            );
        }

        $source = $this->sourceWithoutComments('app/Support/Catalogue/ProductTemplate.php');

        $this->assertStringNotContainsString('not_allow', $source,
            'the parser now knows the backorder vocabulary, which it has no business knowing');
    }
}
