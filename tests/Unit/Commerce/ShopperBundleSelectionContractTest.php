<?php

namespace Tests\Unit\Commerce;

use App\Services\Commerce\BundleBasket;
use App\Support\Commerce\BundleOrderLine;
use App\Support\Commerce\BundleRefusalMessages;
use App\Support\Commerce\CartBundleSelection;
use App\Support\Commerce\ProductBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `J62` / `PRD-005` CLAUSE (ii) — THE SHOPPER-SIDE CONTRACT, WITHOUT A DATABASE.
 * =================================================================================================
 *
 * The owner directive: *"Immediately complete the remaining PRD-005 functionality, including the
 * shopper-facing flexible selector and its actual checkout integration. Use the existing
 * ProductBundle architecture and refusalForSelection contract… Each refusal constant must reach the
 * shopper as its own sentence in both languages. Never a generic 'invalid'."*
 *
 * This file is the pure half: the document shape, the sentence map, the order-line reader, and the
 * two SOURCE censuses that keep *"do not create a second pricing engine"* and *"do not touch
 * stock"* ratchets rather than promises. `tests/Feature/Storefront/ShopperBundleSelectorTest`
 * drives the real pages and the real basket.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE SENTENCE MAP IS ASSERTED AS A SET, IN BOTH DIRECTIONS.** A test that checked each known
 *    reason has a sentence would stay green when a new reason arrived with none — and an unmapped
 *    reason reaches a shopper as the last-resort sentence, which is the generic refusal the
 *    directive forbids wearing a different costume. So {@see test_every_refusal_reason_has_its_own_sentence}
 *    asserts the sentences are DISTINCT and {@see test_the_reason_set_is_exactly_the_constants_the_feature_can_produce}
 *    asserts the set equals the constants the two producing classes declare, read by reflection.
 *
 * 2. **THE CENSUSES STRIP COMMENTS.** `CLAUDE.md` records eight occasions on which a census was
 *    satisfied — or broken — by prose about the thing it measures, and these two files' docblocks
 *    talk at length about pricing and stock. `Tests\Support\StripsSourceComments` tokenises.
 *
 * 3. **A CENSUS THAT HUNTS FOR SOMETHING DANGEROUS ENUMERATES THE SAFE SET INSTEAD** — the rule
 *    `CLAUDE.md` draws from a concatenation census that reported one dynamic raw-SQL site where
 *    there were fifteen. So the stock census does not list the five `ProductStockService` method
 *    names; it asserts that the whole stock vocabulary — the service, `decrement`, `increment`,
 *    and the two stock columns — is absent from the file, which no unthought-of spelling of a
 *    stock write can slip past.
 *
 * 4. **THE DOCUMENT PARSER IS DRIVEN WITH THE INPUTS THAT SEPARATE THE TWO READINGS.** `'5.9'`,
 *    `5.9` and `'1e2'` are the values `is_numeric()` accepts and `FILTER_VALIDATE_INT` refuses,
 *    and they cast to the real row ids 5, 5 and 100 — the exact trio
 *    `PHASE-04-J62-PRODUCT-BUNDLES.md` §7 records a mutation finding, because a test that asserts
 *    only against `'x'` cannot tell the two parsers apart.
 */
class ShopperBundleSelectionContractTest extends TestCase
{
    /*
     * `RefreshDatabase` FOR A FILE THAT IS OTHERWISE PURE, AND THE REASON IS A MEASUREMENT.
     *
     * `CartBundleSelection::forWrite()` asks the LIVE schema first -- that absent-safety is what
     * makes a development-and-test-only migration honest -- so with no migrated database there is
     * no `carts` table at all, `available()` is false, and every document case would have been
     * measuring the PRODUCTION-shaped arm while reading as a pass about the feature. Driven: the
     * first run of this file reported `premise: carts.bundle_selection is absent` and four
     * consequential failures, which is trap 3 of the tenancy skill's seventeen arriving in the
     * premise assertion written to catch it. Forty-six files in `tests/Unit` already use the trait.
     */
    use RefreshDatabase;
    use StripsSourceComments;

    private const SERVICE = 'app/Services/Commerce/BundleBasket.php';

    private const MESSAGES = 'app/Support/Commerce/BundleRefusalMessages.php';

    // -------------------------------------------------------------------------------------------
    // the stored document
    // -------------------------------------------------------------------------------------------

    /**
     * THE COLUMN IS PRESENT IN THE SUITE, which is the premise every other case here rests on.
     *
     * Asserted rather than assumed: `available()` is memoised per process and the migration is a
     * development-and-test one, so a case that silently measured the absent arm would pass by
     * doing nothing at all — which is trap 3 of the tenancy skill's seventeen ("a precondition was
     * never met, so the handler was never reached").
     */
    #[Test]
    public function test_the_grouping_column_exists_in_this_suite(): void
    {
        CartBundleSelection::forget();

        $this->assertTrue(
            CartBundleSelection::available(),
            'premise: carts.' . CartBundleSelection::COLUMN . ' is absent, so every case in this '
            . 'file would be measuring the production-shaped arm rather than the feature'
        );
    }

    #[Test]
    public function test_a_document_round_trips_through_the_one_parser(): void
    {
        $group = CartBundleSelection::newGroup();

        $written = CartBundleSelection::forWrite(10, ProductBundle::FLEXIBLE, [21 => 2, 22 => 1], $group);

        $this->assertArrayHasKey(CartBundleSelection::COLUMN, $written);

        $read = CartBundleSelection::decode($written[CartBundleSelection::COLUMN]);

        $this->assertSame([
            'parent' => 10,
            'group' => $group,
            'kind' => ProductBundle::FLEXIBLE,
            'selection' => [21 => 2, 22 => 1],
        ], $read);
    }

    /**
     * REPEATED KEYS ARE SUMMED, NOT OVERWRITTEN — and the reason is that
     * `ProductBundle::refusalForSelection()` sums them too.
     *
     * A document that recorded 2 where the validator saw 3 would describe a basket that is not the
     * one that was checked. The two readings differ for exactly this input, which is what makes it
     * a case rather than a restatement.
     */
    #[Test]
    public function test_repeats_in_a_selection_are_summed_the_way_the_validator_sums_them(): void
    {
        $this->assertSame([21 => 3], CartBundleSelection::selectionMap(['21' => 1, 21 => 3]));

        $bundle = ProductBundle::fromArray([
            'kind' => ProductBundle::FLEXIBLE,
            'eligible' => [['product_id' => 21, 'min' => 0, 'max' => 2]],
            'select_min' => 1,
            'select_max' => 1,
        ]);

        // THE PAIR THAT MAKES THE SUM LOAD-BEARING: three units is above the member's maximum of
        // two, so the validator refuses — and it refuses the summed map, which is the map stored.
        $this->assertSame(
            ProductBundle::ABOVE_MEMBER_MAXIMUM,
            $bundle->refusalForSelection(CartBundleSelection::selectionMap([21 => 3]))
        );
    }

    /**
     * THE IDENTIFIER PARSER IS `FILTER_VALIDATE_INT` AND NOT `is_numeric()`.
     *
     * The three inputs that separate them, and the row each would have reached. See trap 4 on the
     * class.
     */
    #[Test]
    public function test_the_values_is_numeric_would_have_accepted_are_refused(): void
    {
        foreach (['5.9', 5.9, '1e2', '0x1A', '1_0', '5.0', true, null, '', [], '-3', '0'] as $value) {
            $this->assertSame(
                [],
                CartBundleSelection::selectionMap([21 => $value]),
                'a quantity of ' . var_export($value, true) . ' was accepted'
            );
        }

        /*
         * AND WHAT `FILTER_VALIDATE_INT` DOES ACCEPT, measured rather than assumed -- because the
         * first draft of this case asserted that `' 7'` is refused and it is not.
         *
         * The filter TRIMS surrounding whitespace and honours a leading `+`, so `' 7'`, `'7 '` and
         * `'+5'` parse to 7, 7 and 5. That is harmless and it is also the behaviour
         * `ProductBundle::identifier()` has always had -- this parser is deliberately the same one
         * -- but it is recorded here because an assertion that states the opposite is worse than
         * no assertion: it reads as a guarantee nobody is giving.
         */
        $this->assertSame([21 => 7], CartBundleSelection::selectionMap([21 => ' 7']));
        $this->assertSame([21 => 7], CartBundleSelection::selectionMap([21 => '7 ']));
        $this->assertSame([21 => 5], CartBundleSelection::selectionMap([21 => '+5']));

        foreach (['5.9', 5.9, '1e2', true, '0'] as $value) {
            $this->assertSame(
                [],
                CartBundleSelection::forWrite($value, ProductBundle::FIXED, [21 => 1], CartBundleSelection::newGroup()),
                'a parent id of ' . var_export($value, true) . ' was accepted'
            );
        }
    }

    /** A group token is exactly what `newGroup()` produces, and nothing else is one. */
    #[Test]
    public function test_only_a_real_group_token_is_a_group_token(): void
    {
        $this->assertTrue(CartBundleSelection::isGroup(CartBundleSelection::newGroup()));

        foreach ([
            'A1B2C3D4E5F6A7B8',             // upper case — a different string for a `===` filter
            'a1b2c3d4e5f6a7b',              // 15
            'a1b2c3d4e5f6a7b89',            // 17
            'a1b2c3d4e5f6a7bg',             // not hex
            '',
            null,
            123,
            'a1b2c3d4e5f6a7b8 ',
        ] as $value) {
            $this->assertFalse(
                CartBundleSelection::isGroup($value),
                var_export($value, true) . ' was accepted as a group token'
            );
        }
    }

    /**
     * A MALFORMED STORED DOCUMENT IS AN ORDINARY LINE, NEVER AN EXCEPTION.
     *
     * A basket row outlives the code that wrote it and the column is nullable, so every pre-feature
     * row reads NULL. `ProductBundle::fromArray()`'s own docblock sets this posture for the
     * definition — *"an exception here would turn a bad stored row into a 500 on a storefront
     * product page"* — and a basket is a worse place for it than a product page.
     */
    #[Test]
    public function test_an_unreadable_document_reads_as_no_bundle(): void
    {
        foreach ([
            null,
            '',
            'not json',
            '[]',
            '{}',
            '{"parent":10}',
            '{"parent":10,"group":"a1b2c3d4e5f6a7b8","kind":"flexible"}',
            '{"parent":10,"group":"a1b2c3d4e5f6a7b8","kind":"flexible","selection":{}}',
            '{"parent":10,"group":"nope","kind":"flexible","selection":{"21":1}}',
            '{"parent":10,"group":"a1b2c3d4e5f6a7b8","kind":"loose","selection":{"21":1}}',
            '{"parent":0,"group":"a1b2c3d4e5f6a7b8","kind":"fixed","selection":{"21":1}}',
        ] as $raw) {
            $this->assertSame([], CartBundleSelection::decode($raw), var_export($raw, true) . ' parsed');
        }
    }

    // -------------------------------------------------------------------------------------------
    // the sentence map — the directive's own clause
    // -------------------------------------------------------------------------------------------

    /**
     * EVERY REASON HAS ITS OWN SENTENCE, AND NO TWO ARE THE SAME SENTENCE.
     *
     * Distinctness is the half that bites. A map that answered one sentence for two reasons would
     * satisfy "has a sentence" while telling the shopper the same thing about two different
     * problems — and `ProductBundle::refusalForSelection()`'s docblock is explicit that a mutant
     * changing WHICH rule refuses is invisible to a test asking only "whether".
     */
    #[Test]
    public function test_every_refusal_reason_has_its_own_sentence(): void
    {
        $sentences = [];

        foreach (BundleRefusalMessages::reasons() as $reason) {
            $sentence = BundleRefusalMessages::forReason($reason);

            $this->assertNotSame('', trim($sentence), $reason . ' has an empty sentence');
            $this->assertStringNotContainsStringIgnoringCase('invalid', $sentence, $reason);
            $sentences[$reason] = $sentence;
        }

        $this->assertCount(
            count($sentences),
            array_unique($sentences),
            'two reasons answer the same sentence, so the shopper cannot tell them apart: '
            . json_encode(array_keys($sentences, array_values(array_diff_assoc($sentences, array_unique($sentences)))[0] ?? null))
        );
    }

    /**
     * THE LAST-RESORT ARM IS UNREACHABLE FOR EVERY REASON THE FEATURE CAN PRODUCE.
     *
     * Read by REFLECTION off the two classes that produce reasons, so a constant added to either
     * one without a sentence fails here rather than reaching a shopper. That is the "enumerate the
     * safe set" rule applied to a vocabulary: the set is whatever the producers declare, not a list
     * copied into this test.
     */
    #[Test]
    public function test_the_reason_set_is_exactly_the_constants_the_feature_can_produce(): void
    {
        $produced = [];

        foreach ([ProductBundle::class, BundleRefusalMessages::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                if (! is_string($value)) {
                    continue;
                }

                // The two KINDS are not refusals, and they are the only string constants on
                // `ProductBundle` that are not. Named rather than pattern-matched, because a
                // pattern over constant names is the spelling-keyed census this project records
                // failing four times.
                if ($value === ProductBundle::FIXED || $value === ProductBundle::FLEXIBLE) {
                    continue;
                }

                $produced[$value] = $class . '::' . $name;
            }
        }

        $mapped = BundleRefusalMessages::reasons();

        sort($mapped);
        $keys = array_keys($produced);
        sort($keys);

        $this->assertSame($keys, $mapped, sprintf(
            "the reason vocabulary and the sentence map disagree.\nunmapped: %s\nmapped but not produced: %s",
            json_encode(array_values(array_diff($keys, $mapped))),
            json_encode(array_values(array_diff($mapped, $keys)))
        ));

        foreach ($keys as $reason) {
            $this->assertTrue(BundleRefusalMessages::knows($reason), $reason);
        }
    }

    /**
     * THE TWO MEMBER SENTENCES NAME THE PRODUCT AND THE BOUND, and the locator agrees with the
     * engine about WHICH member.
     *
     * The locator is the one method in `BundleRefusalMessages` that looks at quantities, and the
     * class docblock calls it a locator rather than a check. This case is what makes that claim
     * testable: the engine's reason and the located member are asserted together, so a locator
     * that drifted would be caught here rather than printing a sentence about the wrong product.
     */
    #[Test]
    public function test_a_member_refusal_names_the_member_and_its_bound(): void
    {
        $bundle = ProductBundle::fromArray([
            'kind' => ProductBundle::FLEXIBLE,
            'eligible' => [
                ['product_id' => 21, 'min' => 1, 'max' => 2],
                ['product_id' => 22, 'min' => 0, 'max' => 3],
            ],
            'select_min' => 1,
            'select_max' => 2,
        ]);

        $names = [21 => 'Blue mug', 22 => 'Tea tin'];

        // ABOVE the second member's maximum of three.
        $above = [21 => 1, 22 => 4];
        $this->assertSame(ProductBundle::ABOVE_MEMBER_MAXIMUM, $bundle->refusalForSelection($above));
        $this->assertSame(22, BundleRefusalMessages::offendingMember(ProductBundle::ABOVE_MEMBER_MAXIMUM, $bundle, $above));

        $sentence = BundleRefusalMessages::forReason(ProductBundle::ABOVE_MEMBER_MAXIMUM, $bundle, $above, $names);
        $this->assertStringContainsString('Tea tin', $sentence);
        $this->assertStringContainsString('3', $sentence);

        // BELOW the first member's minimum of one: it was not chosen at all.
        $below = [22 => 1];
        $this->assertSame(ProductBundle::BELOW_MEMBER_MINIMUM, $bundle->refusalForSelection($below));
        $this->assertSame(21, BundleRefusalMessages::offendingMember(ProductBundle::BELOW_MEMBER_MINIMUM, $bundle, $below));

        $sentence = BundleRefusalMessages::forReason(ProductBundle::BELOW_MEMBER_MINIMUM, $bundle, $below, $names);
        $this->assertStringContainsString('Blue mug', $sentence);
    }

    /**
     * WITH NO NAME AND WITH NO BUNDLE, THE SENTENCE IS STILL A SENTENCE ABOUT A BUNDLE.
     *
     * Both fallbacks are driven because both are reachable: a name is missing when the product row
     * is gone, and the bundle is null for the two reasons about a definition that no longer exists.
     */
    #[Test]
    public function test_the_member_sentence_degrades_without_a_name_and_without_a_bundle(): void
    {
        $bundle = ProductBundle::fromArray([
            'kind' => ProductBundle::FLEXIBLE,
            'eligible' => [['product_id' => 21, 'min' => 1, 'max' => 2]],
            'select_min' => 1,
            'select_max' => 1,
        ]);

        $noName = BundleRefusalMessages::forReason(ProductBundle::BELOW_MEMBER_MINIMUM, $bundle, [], []);
        $this->assertNotSame('', trim($noName));
        $this->assertStringContainsString('1', $noName);

        $noBundle = BundleRefusalMessages::forReason(ProductBundle::BELOW_MEMBER_MINIMUM, null, [], []);
        $this->assertNotSame('', trim($noBundle));
    }

    // -------------------------------------------------------------------------------------------
    // the order line
    // -------------------------------------------------------------------------------------------

    /**
     * THE ORDER SENTENCE NAMES WHAT WAS BOUGHT, FROM THE ORDER'S OWN SIBLING LINES.
     *
     * The quantities come off the lines and NOT off the stored selection, which is the half that
     * matters: a shopper may change a line's quantity with the basket's ordinary stepper after
     * adding the bundle, and an order records what was bought. So the fixture below deliberately
     * disagrees with its own selection document — line 21 was bought 5 times against a chosen 2 —
     * and the sentence must say 5.
     */
    #[Test]
    public function test_an_order_line_names_the_members_and_the_quantities_that_were_bought(): void
    {
        $group = CartBundleSelection::newGroup();
        $document = json_decode(
            CartBundleSelection::forWrite(10, ProductBundle::FLEXIBLE, [21 => 2, 22 => 1], $group)[CartBundleSelection::COLUMN],
            true
        );

        $lines = [
            ['product_id' => 21, 'qty' => 5, 'name' => 'Blue mug', 'bundle' => $document],
            ['product_id' => 22, 'qty' => 1, 'name' => 'Tea tin', 'bundle' => $document],
            ['product_id' => 99, 'qty' => 1, 'name' => 'Loose thing'],
        ];

        $this->assertTrue(BundleOrderLine::isBundleLine($lines[0]));
        $this->assertFalse(BundleOrderLine::isBundleLine($lines[2]));
        $this->assertSame($group, BundleOrderLine::groupOn($lines[1]));

        $described = BundleOrderLine::describe($lines[0], $lines);

        $this->assertSame(ProductBundle::FLEXIBLE, $described['kind']);
        $this->assertSame(
            [
                ['product_id' => 21, 'qty' => 5, 'name' => 'Blue mug'],
                ['product_id' => 22, 'qty' => 1, 'name' => 'Tea tin'],
            ],
            $described['members'],
            'the quantities must be the ones that were BOUGHT, not the ones that were chosen'
        );

        $sentence = BundleOrderLine::sentence($lines[0], $lines);
        $this->assertStringContainsString('5', $sentence);
        $this->assertStringContainsString('Blue mug', $sentence);
        $this->assertStringContainsString('Tea tin', $sentence);
        $this->assertStringNotContainsString('Loose thing', $sentence);

        $this->assertSame('', BundleOrderLine::sentence($lines[2], $lines), 'a loose line is unmarked');
    }

    /** A member with no recorded name is named by its id rather than dropped. */
    #[Test]
    public function test_a_member_whose_name_was_not_recorded_is_still_named(): void
    {
        $group = CartBundleSelection::newGroup();
        $document = json_decode(
            CartBundleSelection::forWrite(10, ProductBundle::FIXED, [21 => 1], $group)[CartBundleSelection::COLUMN],
            true
        );

        $lines = [['product_id' => 21, 'qty' => 1, 'name' => '', 'bundle' => $document]];

        $this->assertStringContainsString('21', BundleOrderLine::sentence($lines[0], $lines));
    }

    // -------------------------------------------------------------------------------------------
    // the two ratchets the ruling turns into tests
    // -------------------------------------------------------------------------------------------

    /**
     * *"DO NOT CREATE A SECOND PRICING ENGINE"* — ASSERTED OVER THE SERVICE'S SOURCE.
     *
     * The same ratchet `FlexibleBundleThroughTheExistingEngineTest` puts on the definition layer.
     * The ONE arithmetic expression this file is allowed is the line price the ordinary cart writer
     * also writes (`final_price * qty`), which both cart readers then recompute and ignore — so it
     * is named explicitly and everything else is refused.
     *
     * Comments stripped, because this file's own docblock discusses pricing at length and
     * `CLAUDE.md` records eight censuses satisfied or broken by exactly that.
     */
    #[Test]
    public function test_the_service_does_no_money_arithmetic_beyond_the_ordinary_line_price(): void
    {
        $source = $this->sourceWithoutComments(self::SERVICE);

        $allowed = '$cart->price = floatval($product->final_price) * $quantity;';

        $this->assertStringContainsString($allowed, $source, sprintf(
            'premise: the one permitted arithmetic statement is not in %s, so the absence '
            . 'assertions below would hold for a file that simply does not price a line at all',
            self::SERVICE
        ));

        $withoutTheLinePrice = str_replace($allowed, '', $source);

        foreach (['*', '/', '+=', '-=', '*=', 'round(', 'number_format('] as $operator) {
            $this->assertStringNotContainsString($operator, $withoutTheLinePrice, sprintf(
                '%s performs arithmetic beyond the ordinary line price (%s). J62\'s ruling is '
                . '"Do not create a second pricing engine"; the bundle discount is '
                . 'ProductPricingRule::productPricingApply()\'s to compute.',
                self::SERVICE, $operator
            ));
        }
    }

    /**
     * THE SERVICE TOUCHES NO STOCK, AND THE CENSUS ENUMERATES THE SAFE SET RATHER THAN THE
     * DANGEROUS SPELLINGS.
     *
     * A list of forbidden method names is always short by the one nobody thought of — the rule
     * `CLAUDE.md` draws from a concatenation census that reported one dynamic raw-SQL site where
     * there were fifteen. So this asserts the whole stock VOCABULARY is absent: the service class,
     * the two builder write verbs, and the two stock columns. A stock write cannot be spelled
     * without at least one of them.
     *
     * The directive asks that *"a bundle line must consume the member products' stock through the
     * existing `ProductStockService`"*, and it does — because a bundle IS its member lines, and
     * `AppliesCartStockChanges` / `PaymentService` decrement every basket line through that service
     * already. The feature's correctness here is an ABSENCE, which is why this is the instrument.
     */
    #[Test]
    public function test_the_service_contains_no_stock_vocabulary_at_all(): void
    {
        $source = $this->sourceWithoutComments(self::SERVICE);

        foreach ([
            'ProductStockService',
            'decrement',
            'increment',
            'product_stock',
            'stock_order_status',
        ] as $token) {
            $this->assertStringNotContainsString($token, $source, sprintf(
                '%s names "%s". Stock is consumed by the existing checkout path '
                . '(AppliesCartStockChanges, PaymentService) through ProductStockService, because '
                . 'a bundle is its member lines; a second writer here would be a second clamp.',
                self::SERVICE, $token
            ));
        }
    }

    /**
     * THE SENTENCE MAP DECIDES NOTHING — no comparison against a bound anywhere but the locator.
     *
     * `BundleRefusalMessages`'s docblock claims it is *"a translation of a decision already
     * taken"*. This is what makes that a ratchet: the only method allowed to compare quantities is
     * `offendingMember()`, so the census reads the file with that method's body removed and
     * refuses every comparison operator in what is left.
     */
    #[Test]
    public function test_the_sentence_map_contains_no_validation_of_its_own(): void
    {
        $source = $this->sourceWithoutComments(self::MESSAGES);

        $start = strpos($source, 'public static function offendingMember');
        $this->assertNotFalse($start, 'premise: the locator is not in ' . self::MESSAGES);

        $withoutLocator = substr($source, 0, $start);

        foreach ([' < ', ' > ', ' <= ', ' >= ', 'refusalForSelection'] as $token) {
            $this->assertStringNotContainsString($token, $withoutLocator, sprintf(
                '%s compares or re-validates outside its locator ("%s"). A second validator drifts '
                . 'from the first, and the shopper is then told one thing while the server does '
                . 'another.',
                self::MESSAGES, $token
            ));
        }
    }

    /**
     * THE ORDER-LINE READER ISSUES NO QUERY.
     *
     * Its docblock gives the measured reason: `order/view.blade.php` records that
     * `Product::where('id', $item['product_id'])` *"returned whichever product held that id…
     * store A's order naming store B's product id rendered store B's file path"*. A reader that
     * resolved a name from the catalogue would reintroduce that, and would also print today's
     * catalogue over last month's receipt.
     */
    #[Test]
    public function test_the_order_line_reader_resolves_nothing_from_the_database(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Commerce/BundleOrderLine.php');

        /*
         * THE TOKENS ARE QUERY SPELLINGS, NOT THE WORD "Product".
         *
         * The first draft refused the bare string `Product` and failed -- `label()` compares
         * against `ProductBundle::FLEXIBLE`, which is the definition's own constant and not a
         * query. A census keyed on a word that appears in a legitimate class name is the
         * spelling-keyed census this project records failing four times; what this case is about
         * is a DATABASE READ, so the tokens are the ways one is written here, plus the absence of
         * any `App\Models` import at all -- which is the safe-set half: this file cannot reach a
         * model it never names.
         */
        $this->assertStringNotContainsString('App\Models', $source, 'BundleOrderLine imports a model');

        foreach (['DB::', '::query(', '::where(', '::find(', 'Schema::', 'Eloquent'] as $token) {
            $this->assertStringNotContainsString($token, $source, sprintf(
                'app/Support/Commerce/BundleOrderLine.php names "%s". An order line is a record of '
                . 'what was bought and product_json can name a foreign or deleted product id; the '
                . 'names come from the order\'s own sibling lines.',
                $token
            ));
        }
    }

    /**
     * THE BASKET SERVICE RESOLVES EVERY PRODUCT WITH AN EXPLICIT `products.store_id` PREDICATE.
     *
     * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
     * scope adds no predicate for ANY principal — `Product::find()` and route-model binding both
     * reach every tenant's catalogue, which is the S19 stock drain. The Feature file drives a
     * foreign product id through the real door; this asserts the spelling that makes it possible,
     * so a refactor that swapped the predicate for a scope would be caught without a database.
     */
    #[Test]
    public function test_the_basket_service_never_reads_a_product_without_naming_the_store(): void
    {
        $source = $this->sourceWithoutComments(self::SERVICE);

        $this->assertStringContainsString("->where('products.store_id', \$storeId)", $source);

        foreach (['Product::find(', 'Product::findOrFail(', 'getCurrentStore('] as $token) {
            $this->assertStringNotContainsString($token, $source, self::SERVICE . ' names ' . $token);
        }
    }

    /** The feature's one validator is `ProductBundle::refusalForSelection()`, called from one place. */
    #[Test]
    public function test_the_only_selection_validator_is_the_engine_contract(): void
    {
        $source = $this->sourceWithoutComments(self::SERVICE);

        $this->assertSame(
            2,
            substr_count($source, 'refusalForSelection('),
            self::SERVICE . ' must call ProductBundle::refusalForSelection() exactly twice — once '
            . 'for an add and once for the basket re-validation — and must contain no other '
            . 'selection check. A second rule about minima or maxima is a rule that will '
            . 'eventually be applied differently from the first.'
        );

        $this->assertInstanceOf(BundleBasket::class, new BundleBasket());
    }
}
