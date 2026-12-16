<?php

namespace Tests\Unit\Commerce;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `PRD-003`, `PRD-004`, `PRD-006` -- PRODUCT CUSTOMISATION AND COLLECTIONS, MEASURED PIECE BY PIECE.
 * ==================================================================================================
 *
 * Three approved decisions, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 *     PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
 *              Manual and smart product collections, linked to themes
 *
 * None of the three appears in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` or
 * `MASTER-PLAN-GAP-REGISTER.md`. Each names several distinct things, and the honest answer differs
 * per thing -- so a single status label for any of them would be wrong whichever label was chosen.
 * This file pins the measured state of each named piece so the gaps are exact and cannot drift.
 *
 * -------------------------------------------------------------------------------------------------
 * `PRD-003`, PIECE BY PIECE.
 *
 *   VARIANTS   BUILT. `product_variants` (variant, stock, price, variation_option) plus
 *              `products.variant_product`.
 *
 *   OPTIONS    BUILT AS A VOCABULARY, and they carry NO PRICE. `product_attributes` holds
 *              name/slug; `product_attribute_options` holds `terms` and a sort `order` and nothing
 *              else. So an option can be offered but cannot cost anything, which is the half
 *              `PRD-004` then asks to be stored in the order.
 *
 *   TEXT       BUILT PER PRODUCT, 2026-12-05. It WAS order-level only: the vendored
 *              `AdditionalFieldInCheckout` offers `text`, `textarea`, `number` and `select` at
 *              checkout and stores the answers in
 *              `checkout_additional_fields(order_id, field_name, value)`, with no product link.
 *              That table is UNCHANGED and still holds whatever past orders wrote. The per-product
 *              path is `product_customisations(store_id, product_id, type, label, ...)` with
 *              answers in `product_customisation_values`, keyed on `cart_id` before checkout and
 *              `order_id` after, so two personalised products in one basket each carry their own.
 *              Still no price -- see `PRD-004` below, which is deliberate and is asserted.
 *
 *   FILE       BUILT PER PRODUCT, 2026-12-05, same pair of tables. It WAS order-level only:
 *              `CheckoutAttachment` stores `checkout_attachments(product_order_id, attachment)` --
 *              ONE attachment per order, with no product or variant column -- and that table is
 *              also unchanged. `product_customisation_values.file_path` is per answer, so a basket
 *              with two personalised items can carry two files.
 *
 *   COLOUR     BUILT, 2026-12-05, in a FIRST-PARTY vocabulary and NOT by editing a vendored one.
 *              Both vendored vocabularies still lack it, which this file still asserts: the
 *              product-field module offers text/textarea/date/select/radio/checkbox and the
 *              checkout module offers text/textarea/number/select, and `packages/workdo/` is out
 *              of bounds. `App\Support\Catalogue\CustomisationFieldType` is the one list --
 *              text/textarea/colour/file/select, with `color` normalising to `colour` so an
 *              existing integration posting the American spelling still works. A colour value is
 *              judged by the SHARED `RichText::cssColor()` rule rather than by a second rule
 *              written beside it.
 *
 * ONE SURFACE LOOKS LIKE THE ANSWER AND IS NOT, which is why it is named here. The vendored
 * `AdditionalCustomFields` module has a `type` column and an `options` JSON column and looks like a
 * shopper customisation system. It is not: its storefront view renders the values as a read-only
 * `<dt>/<dd>` list under the heading **"Product Specifications" / "Detailed technical specifications
 * and features"**, and the value in `product_additional_custom_fields.value` is authored by the
 * MERCHANT per product. It is a spec sheet. Reading its `text` type as `PRD-003`'s "تخصيصات نصية"
 * would report a customisation system that no shopper can type into.
 *
 * -------------------------------------------------------------------------------------------------
 * `PRD-004`: THE CHOICE IS PARTLY STORED. THE PRICE IS NOT STORED AT ALL.
 *
 *   CHOICE  PARTIAL. `checkout_additional_fields` persists the order-level answers against
 *           `order_id`, and `carts.size_data` (the `SizeGuideline` module's size selection) rides
 *           the cart line into `orders.product_json`.
 *
 *   PRICE   STILL ABSENT, AND NOW ABSENT ON PURPOSE. **Not one** of the NINE customisation and
 *           option tables carries a price, amount, surcharge or cost column, and `app/` contains no
 *           customisation-price concept under any spelling. The two tables PRD-003 added on
 *           2026-12-05 are in that list, so the price-absence assertion below now covers them too
 *           -- which is what keeps the exclusion honest rather than merely stated.
 *
 *           WHY IT IS AN EXCLUSION. `PRD-004` is owned by the pricing lane as `PRICE-003`, and the
 *           missing column is the same object. A second lane adding it would be two lanes writing
 *           one schema. WHERE IT GOES when that lane arrives, recorded here so the shape does not
 *           have to be re-derived: `product_customisations` for the merchant's PRICE LIST (one
 *           nullable decimal for a per-field surcharge, or a `price` key inside each entry of the
 *           existing `options` JSON for a per-option one), and `product_customisation_values` for
 *           the CHARGED amount, beside the `label_snapshot` and `type_snapshot` columns that are
 *           already there for the same reason -- `PRD-004` says the ORDER RECORD, and a price read
 *           live off the field at invoice time would re-price a historical order every time the
 *           merchant edited their list. Nothing in `PRD-003` needs the price, which is why it was
 *           built rather than blocked.
 *
 * -------------------------------------------------------------------------------------------------
 * `PRD-006`: BUILT, 2026-12-05. THE PARAGRAPHS BELOW ARE WHY IT COULD NOT BE ASSEMBLED FROM WHAT
 * WAS THERE, and they are kept because that is the argument for the three tables that now exist:
 * `product_collections` (manual or smart by its `kind` column, with the rule set in `rules` and
 * `rule_match` for all/any), `product_collection_products` (the manual membership, with a
 * `position` so the merchant's arrangement is theirs), and `product_collection_placements` --
 * THE THEME LINK, which is the piece this file said there was nothing to link TO.
 *
 * WHY A PLACEMENT TABLE RATHER THAN A `theme_customizes` KEY, decided on three measured grounds:
 * that table is read as a flat `pluck('value', 'name')` so a repeating structure has no place in
 * it; it has a known duplicate-row hazard; and a placement needs ordering, an on/off switch and a
 * joinable key, none of which a key/value row gives. A placement is per `(store_id, theme_id,
 * slot)`, so switching theme does not destroy the arrangement built for the other one.
 *
 * WHAT IS NOT BUILT, STATED PLAINLY: no theme template renders a placement yet. The slots are
 * declared (`App\Support\Catalogue\CollectionSlot`) and `ProductCollectionResolver::slotContent()`
 * answers them, but `front_end/layouts/app.blade.php` exists in FOUR copies -- one per theme plus
 * the `resources/views` fallback -- and editing storefront templates is Phase 03's lane.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE BEFORE, AND WHY IT WAS NOT A COLLECTION
 *
 * There was no `collections` or `product_collections` table. What existed is taxonomy and one
 * rule engine that is not reusable:
 *
 *   - `categories` -- and `products.category_id` is SINGLE-VALUED, so a product belongs to one
 *     category. That is a tree, not a curated list a product can be in several of.
 *   - `tags`, `product_brands` -- more taxonomy.
 *   - `flash_sale_conditions` -- a genuine RULE-BASED product selector (its `condition` column
 *     documents Shop / Product / Category / Product price), which is what `PRD-006` means by
 *     "ذكية". But it is bound to `flashsale_id`, so the rules can only select products for a flash
 *     SALE. They cannot define a collection.
 *   - `theme_customizes(store_id, theme_id, name, value)` -- a key/value store, so there is nothing
 *     for `PRD-006`'s "ربطها بالثيمات" to link a collection TO.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY SEVERAL ASSERTIONS HERE PROVE AN ABSENCE, AND WHAT HAPPENS WHEN ONE IS BUILT.
 *
 * They fail. That is the design. An absence that nothing asserts is an absence the register can go
 * on describing after it has stopped being true -- and the whole reason this family needed
 * measuring is that its decisions were never tracked at all. When a colour field type, a
 * customisation price or a collections table arrives, the assertion that says "absent" fails, and
 * whoever built it has to come here, read the decision text and update its disposition. That is the
 * outcome wanted: a decision moving forward should cost somebody five minutes of bookkeeping, not
 * pass unnoticed.
 */
class PrdCustomisationAndCollectionsTest extends TestCase
{
    use StripsSourceComments;

    /** Column names that would let a customisation or an option cost money. */
    private const PRICE_LIKE = '/(^|_)(price|amount|surcharge|cost|fee|extra)(_|$)/i';

    /**
     * The NINE tables that model a customisation, an option or a checkout answer.
     *
     * SEVEN UNTIL 2026-12-05. The last two arrived with `PRD-003` and are listed here deliberately:
     * this is the set `test_no_customisation_table_can_hold_a_price()` walks, so adding them is
     * what makes the `PRD-004` exclusion an ASSERTION rather than a promise in prose. A lane that
     * puts a price column on either of them fails that test and has to come and read why.
     *
     * @var list<string>
     */
    private const CUSTOMISATION_TABLES = [
        'product_attributes',
        'product_attribute_options',
        'additional_fields',
        'checkout_additional_fields',
        'checkout_attachments',
        'additional_custom_fields',
        'product_additional_custom_fields',
        'product_customisations',
        'product_customisation_values',
    ];

    /** @return list<string> every host and vendored migration path */
    private function migrationFiles(): array
    {
        $root = dirname(__DIR__, 3);

        $files = array_merge(
            glob($root . '/database/migrations/*.php') ?: [],
            glob($root . '/packages/workdo/*/src/database/migrations/*.php') ?: [],
            glob($root . '/packages/workdo/*/src/Database/Migrations/*.php') ?: []
        );

        sort($files);

        return $files;
    }

    /**
     * The column names a table is created with, or `null` when no migration creates it.
     *
     * Reads the `Schema::create('<table>'` block to its closing `});`, comments stripped, so prose
     * about a column cannot be mistaken for one.
     *
     * @return list<string>|null
     */
    /**
     * Every column a migration gives `$table`, or `null` when nothing creates it.
     *
     * **IT READ `Schema::create` ALONE UNTIL 2026-12-15 AND THAT WAS A HOLE IN EVERY ASSERTION
     * BUILT ON IT, NOT ONLY IN THE ONE THAT CAUGHT IT.** A column added by a later `Schema::table`
     * ALTER was invisible here, so `test_only_the_two_prd003_tables_carry_the_price_prd004_asked_for`
     * — which in its previous form asserted that NOT ONE customisation table could hold a price, and
     * whose docblock called itself *"the sharpest measurement in this file"* — would have read
     * clean against a price column added by an ALTER. The hole was found the only way a hole like
     * this gets found: `PRICE-003` added its two columns by ALTER, the inverted assertion expected
     * to see them, and the census answered an empty set. It would have been just as silent if the
     * change had gone the other way.
     *
     * So the reader now takes the UNION of the create block and every `Schema::table` block in
     * every migration, host and vendored. Three consequences worth stating:
     *
     *   * `null` still means *"no migration creates this table"*, which several cases above depend
     *     on, and an ALTER alone does not make a table exist here;
     *   * only a chain STARTING at `$table->` is read, so `->after('max_length')` inside an ALTER
     *     does not report `max_length` as a second column of its own — a bug that could not arise
     *     while only create blocks were read, because they chain no positional modifiers; and
     *   * a `drop*` call is skipped. That is a denylist of exactly one prefix and it is about
     *     REMOVAL rather than about recognising a column, so it is not the dangerous-spellings
     *     hazard CLAUDE.md warns of: an unthought-of ADD spelling still over-reports, which is the
     *     safe direction for every assertion in this file. A `down()` that drops what its `up()`
     *     added is the common shape and would otherwise be read as an addition.
     *
     * @return list<string>|null
     */
    private function columnsOf(string $table): ?array
    {
        $created = null;
        $altered = [];

        foreach ($this->migrationFiles() as $file) {
            $code = php_strip_whitespace($file);

            if ($created === null) {
                $created = $this->columnsInBlock($code, "Schema::create('" . $table . "'", false);
            }

            $from = 0;
            $needle = "Schema::table('" . $table . "'";

            while (($position = strpos($code, $needle, $from)) !== false) {
                $altered = array_merge(
                    $altered,
                    (array) $this->columnsInBlock(substr($code, $position), $needle, true)
                );
                $from = $position + strlen($needle);
            }
        }

        if ($created === null) {
            return null;
        }

        return array_values(array_unique(array_merge($created, $altered)));
    }

    /**
     * The column names inside one `Schema::create`/`Schema::table` closure.
     *
     * @param  bool  $chainStartsOnly  read only `$table->method('name'` and skip `drop*`
     * @return list<string>|null  null when `$needle` is not in `$code` at all
     */
    private function columnsInBlock(string $code, string $needle, bool $chainStartsOnly): ?array
    {
        $position = strpos($code, $needle);

        if ($position === false) {
            return null;
        }

        $block = substr($code, $position);
        $end = strpos($block, '});');

        if ($end !== false) {
            $block = substr($block, 0, $end);
        }

        $pattern = $chainStartsOnly
            ? "/\\\$table\s*->\s*([a-zA-Z]+)\(\s*'([^']+)'/"
            : "/->\s*([a-zA-Z]+)\(\s*'([^']+)'/";

        if (preg_match_all($pattern, $block, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }

        $columns = [];

        foreach ($matches as $match) {
            if (str_starts_with(strtolower($match[1]), 'drop')) {
                continue;
            }

            $columns[] = $match[2];
        }

        return array_values(array_unique($columns));
    }

    /** @return list<string> the quoted field-type literals a module's PHP offers */
    /**
     * One repository file's source with its PHP comments stripped, or null when it is not there.
     *
     * COMMENTS ARE STRIPPED because this file's own docblocks quote the very constants the
     * assertions look for — `const COLOUR = 'colour'` appears in prose two screens above — and a
     * census that reads comments can be satisfied by writing about the thing it measures. CLAUDE.md
     * records eight occasions, four of them on one day.
     */
    private function sourceOf(string $relative): ?string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        if (! is_file($path)) {
            return null;
        }

        $out = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    private function fieldTypeLiteralsIn(string $packageRelativePath): array
    {
        $root = dirname(__DIR__, 3) . '/packages/workdo/' . $packageRelativePath;

        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = php_strip_whitespace($file->getPathname());

            if (preg_match_all(
                "/'(text|textarea|number|select|radio|checkbox|date|file|upload|image|color|colour)'/i",
                $code,
                $matches
            ) > 0) {
                foreach ($matches[1] as $literal) {
                    $found[strtolower($literal)] = true;
                }
            }
        }

        $types = array_keys($found);
        sort($types);

        return $types;
    }

    /** THE PREMISE: the migration set is real, and the schema reader really reads a schema. */
    public function test_the_schema_reader_works(): void
    {
        $this->assertGreaterThan(
            200,
            count($this->migrationFiles()),
            'PREMISE: host and vendored migrations together should be several hundred files.'
        );

        // A table that certainly exists, read for a column that certainly exists.
        $this->assertContains(
            'product_stock',
            (array) $this->columnsOf('products'),
            'PREMISE: the reader must be able to find a known column on a known table.'
        );

        // And a table that certainly does not.
        $this->assertNull(
            $this->columnsOf('a_table_that_does_not_exist'),
            'PREMISE: the reader must answer null rather than an empty list for a missing table.'
        );
    }

    /** `PRD-003`: variants and options exist. The BUILT half, asserted so a regression shows. */
    public function test_variants_and_options_exist(): void
    {
        $variants = $this->columnsOf('product_variants');
        $this->assertNotNull($variants, 'PRD-003 requires variants; product_variants is missing.');

        foreach (['variant', 'stock', 'price'] as $column) {
            $this->assertContains($column, $variants, "product_variants.$column");
        }

        $this->assertNotNull(
            $this->columnsOf('product_attributes'),
            'PRD-003 requires options; product_attributes is missing.'
        );

        $options = $this->columnsOf('product_attribute_options');
        $this->assertNotNull($options, 'PRD-003 requires options; the options table is missing.');
        $this->assertContains('terms', $options);
    }

    /**
     * `PRD-003`/`PRD-004`: an option carries no price.
     *
     * This is the join between the two decisions. `PRD-003` offers options; `PRD-004` asks for the
     * choice AND ITS PRICE in the order record. An option that cannot cost anything gives `PRD-004`
     * nothing to store.
     */
    public function test_an_option_cannot_carry_a_price(): void
    {
        $options = (array) $this->columnsOf('product_attribute_options');

        $priced = array_values(array_filter(
            $options,
            fn (string $column): bool => preg_match(self::PRICE_LIKE, $column) === 1
        ));

        $this->assertSame(
            [],
            $priced,
            'product_attribute_options has gained a price column. PRD-004 asks for the '
            . 'customisation price to be stored in the ORDER record, so if options can now cost '
            . "money, PRD-004's disposition must be updated and the order record checked for it: "
            . implode(', ', $priced)
        );
    }

    /**
     * `PRD-004`, THE PRICE HALF: EXACTLY TWO PRICE COLUMNS, EXACTLY WHERE `PRICE-003` PUT THEM.
     *
     * **THIS CASE USED TO ASSERT THE OPPOSITE AND THE INVERSION IS THE RECORD OF A DECISION
     * ARRIVING, NOT OF AN ASSERTION BEING RELAXED.** Until 2026-12-15 it read *"not one
     * customisation table can hold a price"* and its docblock called that *"the sharpest
     * measurement in this file, and the one that makes `PRD-004` unverifiable rather than merely
     * partial"*. `PRICE-003` built the price: a per-FIELD amount on `product_customisations`, and
     * the RECORD of what was actually charged on `product_customisation_values`. The old
     * assertion's own failure message named the obligation this inversion discharges --
     * *"PRD-004 has moved from 'no implementation' to 'partially implemented' and its disposition
     * must be updated"*.
     *
     * **WHAT IS ASSERTED IS STRICTLY MORE THAN BEFORE, WHICH IS THE TEST OF AN HONEST INVERSION.**
     * The old shape said "zero price columns anywhere". This one says "exactly these two, named
     * exactly this, and still zero in the other seven" -- so a THIRD price column, a rename of
     * either of these, or a price column appearing on one of the seven vendored or checkout tables
     * all fail. A lane that relaxes this to "the customisation tables may carry prices" has removed
     * the measurement rather than updated it.
     *
     * The per-OPTION amount is deliberately NOT in this set: it lives as a third key inside the
     * existing `options` JSON, which is a column this census already sees as `options` and which
     * `PRICE_LIKE` does not match. That was the create migration's own prescription and it is why
     * priced CHOICES need no migration at all.
     */
    public function test_only_the_two_prd003_tables_carry_the_price_prd004_asked_for(): void
    {
        /*
         * The complete allowlist: table.column, and nothing else may match `PRICE_LIKE`.
         * `surcharge` and not `price`, because the create migration's header prescribed that word
         * and `ProductCustomisationController`'s docblock prescribed the other one; the migration's
         * won, as the one that described the structure. See
         * `2026_12_15_000300_add_surcharge_to_product_customisations`.
         */
        $allowed = [
            'product_customisations.surcharge',
            'product_customisation_values.surcharge',
        ];

        $found = [];
        $missing = [];

        foreach (self::CUSTOMISATION_TABLES as $table) {
            $columns = $this->columnsOf($table);

            if ($columns === null) {
                $missing[] = $table;
                continue;
            }

            foreach ($columns as $column) {
                if (preg_match(self::PRICE_LIKE, $column) === 1) {
                    $found[] = "$table.$column";
                }
            }
        }

        // The declared set must be real, or the assertions below are about nothing.
        $this->assertSame(
            [],
            $missing,
            'PREMISE: a declared customisation table no longer exists, so this assertion would be '
            . 'vacuous for it: ' . implode(', ', $missing)
        );

        sort($found);
        sort($allowed);

        $this->assertSame(
            $allowed,
            $found,
            "PRD-004 asked for the customisation's price in the order record and PRICE-003 built "
            . 'it as exactly two columns. The set of price-like columns across the nine '
            . 'customisation tables has changed. If a column was ADDED, say why here and in the '
            . "migration's header; if one was RENAMED or REMOVED, the recorded amount on every "
            . 'order placed since 2026-12-15 is what moved with it. Found: '
            . implode(', ', $found)
        );

        /*
         * AND THE RECORD COLUMN IS THE ONE THAT MATTERS, ASSERTED ON ITS OWN. An offer column with
         * no record column would charge money it could not remember charging -- the shape
         * `label_snapshot` and `type_snapshot` exist to prevent for the answer itself.
         */
        $this->assertContains(
            'surcharge',
            (array) $this->columnsOf('product_customisation_values'),
            'The ANSWER table has lost its recorded amount. A customisation can then be charged '
            . 'and not remembered: the offer may change, and nothing reconstructs what a shopper '
            . 'actually paid for the engraving on an order already placed.'
        );
    }

    /**
     * `PRD-003`, THE COLOUR HALF — BOTH SIDES OF IT, which is why this method kept its assertion
     * and gained a sibling rather than being deleted.
     *
     * THE VENDORED VOCABULARIES STILL LACK COLOUR, and that is still worth asserting: they are in
     * `packages/workdo/`, which is out of bounds, so if a colour type ever appears in one of them
     * somebody has edited vendored code and the next upgrade will silently drop it. This assertion
     * now means "the vendored modules were NOT the place this was fixed" rather than "colour is
     * missing".
     *
     * Where it WAS fixed is `test_the_first_party_vocabulary_offers_colour()` below.
     */
    public function test_no_field_type_vocabulary_offers_a_colour_customisation(): void
    {
        foreach ([
            'AdditionalCustomFields/src' => 'the product-field module',
            'AdditionalFieldInCheckout/src' => 'the checkout-field module',
        ] as $package => $description) {
            $types = $this->fieldTypeLiteralsIn($package);

            $this->assertNotEmpty(
                $types,
                "PREMISE: no field-type literals were found in $description, so asserting the "
                . 'absence of a colour type would prove nothing.'
            );

            foreach (['color', 'colour'] as $colour) {
                $this->assertNotContains(
                    $colour,
                    $types,
                    "$description now offers a '$colour' field type. PRD-003's colour half was "
                    . 'closed on 2026-12-05 in a FIRST-PARTY vocabulary '
                    . '(App\\Support\\Catalogue\\CustomisationFieldType) precisely so that '
                    . 'packages/workdo/ did not have to be touched. A colour type appearing HERE '
                    . 'means vendored code was edited, and the next vendor upgrade will drop it.'
                );
            }
        }
    }

    /**
     * `PRD-003`, THE COLOUR HALF, THE OTHER DIRECTION: the first-party vocabulary DOES offer it.
     *
     * BOTH DIRECTIONS OR NEITHER. Without this, the assertion above is satisfied by colour being
     * absent everywhere — which was the state this file was written to record, and is exactly the
     * reading a future reader would get from a green run. Together they say something sharper:
     * colour exists, and it exists in the one place that survives a vendor upgrade.
     *
     * Read out of SOURCE rather than by calling the class, because this test case is also the
     * premise for the one above and must not depend on an autoloader or a container to be
     * comparable with it.
     */
    public function test_the_first_party_vocabulary_offers_colour(): void
    {
        $source = $this->sourceOf('app/Support/Catalogue/CustomisationFieldType.php');

        $this->assertNotNull($source, 'PREMISE: the first-party vocabulary must exist at all');

        foreach ([
            "const COLOUR = 'colour'" => 'the canonical token',
            "const TEXT = 'text'" => "PRD-003's text half",
            "const FILE = 'file'" => "PRD-003's file half",
            "'color' => self::COLOUR" => 'the American spelling, aliased so an existing caller works',
        ] as $fragment => $why) {
            $this->assertStringContainsString(
                $fragment,
                (string) $source,
                'App\\Support\\Catalogue\\CustomisationFieldType no longer declares ' . $why
                . ". PRD-003 names text, file and colour customisations; if this vocabulary has "
                . 'moved or been renamed, update this test and the disposition above together.'
            );
        }

        /*
         * COMMENTS STRIPPED, AND THE REASON IS THIS ASSERTION'S OWN HISTORY.
         *
         * It read `strtolower((string) $source)` over the RAW file until 2026-12-15 and said *"a
         * price concept in this vocabulary would be two lanes writing one schema"*. `PRICE-003`
         * then put the per-option amount in this very class, and the first thing that happened was
         * not a real failure: the word `PRICE-003` in the new code's own COMMENT lowercases to
         * `price-003`, which contains `price`, so this case would have gone red for prose
         * explaining the change rather than for the change. That is the census-reads-comments trap
         * this repository has now measured eight times, arriving in the assertion that was about
         * to be edited anyway.
         *
         * So the check is kept and made true: the vocabulary may not name a `price` IN CODE, and
         * `App\Support\Catalogue\CustomisationSurcharge` is where the amount's meaning lives.
         * Prose may name `PRICE-003` freely, which is what lets the next reader find out why.
         */
        $code = strtolower($this->sourceWithoutComments('app/Support/Catalogue/CustomisationFieldType.php'));

        $this->assertStringNotContainsString(
            'price',
            $code,
            'the customisation PRICE is PRD-004 and PRICE-003 built it as a `surcharge`. A '
            . '`price` concept in this vocabulary would be a second name for one amount, and the '
            . 'two names would drift: the column, the option key, the recorded snapshot and the '
            . 'Flutter reader all spell it `surcharge`.'
        );

        $this->assertStringContainsString(
            'surcharge',
            $code,
            'PRICE-003 puts the per-OPTION amount in this vocabulary\'s own `cleanOptions()`, as a '
            . 'third key beside `value` and `label`. If it has gone, a merchant\'s priced choices '
            . 'are being dropped on save and every such option silently costs nothing.'
        );
    }

    /**
     * `PRD-003`, THE FILE HALF: `checkout_attachments` IS STILL ORDER-LEVEL, AND THAT IS NOW THE
     * POINT RATHER THAN THE GAP.
     *
     * The per-product file path was added on 2026-12-05 as `product_customisation_values.file_path`
     * — a NEW pair of tables — and this one was deliberately left alone, because it holds what
     * past orders really uploaded and a migration that reshaped it would rewrite history. So this
     * assertion has changed meaning: it used to say "a shopper cannot attach a file to a product
     * line", and now it says "the old order-level table was not repurposed". If a `product_id`
     * appears here, two tables are answering the same question and an order's attachment can be
     * read from whichever one a given handler happens to use.
     *
     * `test_the_per_product_answer_table_exists()` below is the other half.
     */
    public function test_the_shopper_attachment_is_order_level_and_not_per_product(): void
    {
        $columns = $this->columnsOf('checkout_attachments');

        $this->assertNotNull(
            $columns,
            'PREMISE: checkout_attachments is the only shopper file upload in the tree.'
        );

        $this->assertContains('product_order_id', $columns);

        foreach (['product_id', 'variant_id'] as $productColumn) {
            $this->assertNotContains(
                $productColumn,
                $columns,
                "checkout_attachments.$productColumn now exists. PRD-003's per-product file "
                . 'customisation is `product_customisation_values.file_path`; this vendored '
                . 'order-level table was left alone on purpose, because it holds what past orders '
                . 'uploaded. Two tables answering one question is worse than either alone.'
            );
        }
    }

    /**
     * `PRD-003`, THE TEXT AND FILE HALVES, THE OTHER DIRECTION: the per-product answer table exists
     * and is keyed so that two lines in one basket cannot share an answer.
     *
     * THE CART KEY IS THE WHOLE DIFFERENCE from the tables this replaces.
     * `checkout_additional_fields` is keyed on `order_id` and `checkout_attachments` holds one row
     * per order, so a basket with two personalised products had one answer and one file between
     * them. A `cart_id` plus a `customisation_id` gives each line its own.
     */
    public function test_the_per_product_answer_table_exists(): void
    {
        $fields = $this->columnsOf('product_customisations');
        $values = $this->columnsOf('product_customisation_values');

        $this->assertNotNull($fields, 'PRD-003 built `product_customisations`; it must still exist');
        $this->assertNotNull($values, 'PRD-003 built `product_customisation_values`');

        foreach (['store_id', 'product_id', 'type', 'label'] as $column) {
            $this->assertContains($column, $fields, "product_customisations.$column");
        }

        foreach (['store_id', 'customisation_id', 'product_id', 'order_id', 'cart_id'] as $column) {
            $this->assertContains(
                $column,
                $values,
                "product_customisation_values.$column — the cart key is what gives each basket "
                . 'line its own answer, and the order key is what makes it part of the order record'
            );
        }

        foreach (['label_snapshot', 'type_snapshot'] as $column) {
            $this->assertContains(
                $column,
                $values,
                "product_customisation_values.$column — an answer stays legible after the merchant "
                . 'renames or retires the field it was given against, which is also where PRD-004 '
                . "'s charged price belongs when the pricing lane adds it"
            );
        }
    }

    /**
     * `PRD-006`: THE COLLECTION ENTITY EXISTS, IS BOTH MANUAL AND SMART, AND IS LINKED TO A THEME.
     *
     * This method used to assert the ABSENCE of all three tables and was the red run that brought
     * whoever built them here — which is what the docblock at the top of this file says should
     * happen. It is now the positive assertion, naming each piece of the decision text separately,
     * because "collections exist" and "collections can be linked to themes" are different claims
     * and `PRD-006` asks for both: «مجموعات منتجات يدوية وذكية وربطها بالثيمات».
     *
     * ONE TABLE PER CLAUSE, so a partial regression names itself:
     *   يدوية  (manual) -> `product_collection_products`, with a `position`
     *   ذكية   (smart)  -> `product_collections.rules` + `rule_match`
     *   بالثيمات (themes) -> `product_collection_placements`, per `(theme_id, slot)`
     */
    public function test_the_product_collection_entity_exists_in_all_three_parts(): void
    {
        $collections = $this->columnsOf('product_collections');

        $this->assertNotNull($collections, 'PRD-006 built `product_collections`');

        foreach (['store_id', 'name', 'slug', 'kind', 'status'] as $column) {
            $this->assertContains($column, $collections, "product_collections.$column");
        }

        // ذكية — a smart collection is a rule set, and `rule_match` is the all/any switch.
        foreach (['rules', 'rule_match'] as $column) {
            $this->assertContains(
                $column,
                $collections,
                "product_collections.$column — without it a collection cannot be SMART, which is "
                . "half of PRD-006's text"
            );
        }

        // يدوية — a manual collection is an arranged list, so `position` is not optional.
        $members = $this->columnsOf('product_collection_products');
        $this->assertNotNull($members, 'PRD-006 built `product_collection_products`');

        foreach (['store_id', 'collection_id', 'product_id', 'position'] as $column) {
            $this->assertContains(
                $column,
                $members,
                "product_collection_products.$column — `position` is what makes a MANUAL "
                . "collection the merchant's own arrangement rather than a set"
            );
        }

        // ربطها بالثيمات — the clause this file previously recorded as having nothing to link TO.
        $placements = $this->columnsOf('product_collection_placements');
        $this->assertNotNull(
            $placements,
            "PRD-006's theme link is `product_collection_placements`. This file used to record "
            . 'that `theme_customizes` is key/value and so there was nothing for a collection to '
            . 'link to; if this table has gone, that gap is back.'
        );

        foreach (['store_id', 'collection_id', 'theme_id', 'slot', 'position', 'status'] as $column) {
            $this->assertContains($column, $placements, "product_collection_placements.$column");
        }
    }

    /**
     * AND THE OLD ROUTE IS STILL CLOSED: `theme_customizes` is still key/value, so nothing has
     * quietly started storing a collection in it alongside the placement table.
     *
     * Two stores for one fact is the hazard, not the key/value shape itself.
     */
    public function test_the_theme_customise_table_is_still_key_value(): void
    {
        $columns = $this->columnsOf('theme_customizes');

        $this->assertNotNull($columns, 'PREMISE: theme_customizes is the table this is about');

        foreach (['name', 'value'] as $column) {
            $this->assertContains($column, $columns);
        }

        foreach (['collection_id', 'slot'] as $column) {
            $this->assertNotContains(
                $column,
                $columns,
                "theme_customizes.$column now exists, so a collection's placement can live in two "
                . 'tables at once. The placement table is `product_collection_placements`; a flat '
                . "pluck('value', 'name') read is why this one cannot hold a repeating structure."
            );
        }
    }

    /**
     * `PRD-006`: the one rule-based product selector that exists is bound to a flash sale, so it
     * cannot define a reusable collection.
     *
     * Asserted rather than described, because "smart collections are missing" and "a rule engine
     * exists but is not reusable" are different dispositions and lead to different work.
     */
    public function test_the_rule_based_selector_is_bound_to_a_flash_sale(): void
    {
        $conditions = $this->columnsOf('flash_sale_conditions');

        $this->assertNotNull(
            $conditions,
            'PREMISE: flash_sale_conditions is the rule engine this assertion is about.'
        );

        $this->assertContains(
            'condition',
            $conditions,
            'The rule column PRD-006 would need is `condition`.'
        );

        $this->assertContains(
            'flashsale_id',
            $conditions,
            'PRD-006 asks for SMART collections. The only rule-based product selector in the tree '
            . 'is bound to flashsale_id, which is why it cannot define a collection. If that '
            . "binding is gone the engine may now be reusable and PRD-006's disposition changes."
        );
    }

    /**
     * `PRD-006`: a product belongs to ONE category, so the existing taxonomy cannot stand in for a
     * manual collection.
     *
     * A curated collection is many-to-many by definition -- a product can be in "Summer" and in
     * "Gifts". `products.category_id` is a single column, so the taxonomy cannot express that.
     */
    public function test_a_product_belongs_to_one_category_so_taxonomy_is_not_a_collection(): void
    {
        $products = (array) $this->columnsOf('products');

        $this->assertContains(
            'category_id',
            $products,
            'PREMISE: products.category_id is the single-valued link this assertion is about.'
        );

        $this->assertNull(
            $this->columnsOf('category_product'),
            'A `category_product` pivot now exists, so a product can be in several categories. '
            . "That is closer to PRD-006's manual collection and its disposition should be "
            . 're-read.'
        );
    }
}
