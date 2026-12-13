<?php

namespace Tests\Feature\Commerce;

use App\Support\Commerce\PriceListDirectory;
use App\Support\Commerce\PriceListRate;
use App\Support\Commerce\PriceListReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `GAP-186` — THE ONE AXIS OF THIS REQUIREMENT THAT IS NOT BUILT, PINNED SO IT CANNOT
 * DECAY INTO SILENCE.
 * =================================================================================================
 *
 * The requirement is four nouns in one clause: «قوائم أسعار للجملة والشرائح والأسواق والقنوات.» —
 * *price lists for wholesale, tiers, markets and channels*
 * (`MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:310`, §04-E; the English gloss is
 * `DECISION-ID-REGISTER.md`'s own, line 99). Three of the four are built and heavily driven:
 * wholesale and segments by the first-party `price_lists` layer, tiers by the vendored quantity
 * break reached through `WholesaleLinePrice`'s seam, channels by `channel_product_rules`'
 * `price_override`. **MARKETS IS NOT BUILT**, and until this file nothing said so — the
 * `PHASE-04-PRICE-002-FIRST-PARTY-PRICE-LISTS.md` write-up names the noun once, in the requirement
 * it quotes, and disposes of it nowhere.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A TEST AND NOT ONLY A DOCUMENT LINE
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §4.1: *"Never silently reduce the approved scope."* A requirement with three of four
 * axes delivered, a green suite and a confident write-up is exactly the shape that reads as
 * complete — `GAP-186`'s register row said the whole family was *"Not located"* for sixteen days
 * after it shipped, and a row that is wrong in the other direction (saying nothing is there when
 * most of it is) is how a lane comes to rebuild a vertical. This file is the opposite instrument:
 * it asserts the ABSENCE, so the absence has to be re-read rather than inherited.
 *
 * **WHEN THE MARKET AXIS IS BUILT THIS FILE GOES RED, AND THAT IS DELIBERATE.** Invert it then —
 * do not delete it — exactly as `CommerceJourneyTest`'s 04-B default case was inverted when `J74`
 * landed. The replacement assertion is named in `test_the_detector_would_see_a_market_dimension`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CENSUS ENUMERATES THE SAFE SET, NOT THE DANGEROUS SPELLINGS
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md`: *"when a census hunts for something dangerous, enumerate the safe set instead. A
 * list of dangerous spellings is always short by the one nobody thought of."* A market dimension
 * could arrive spelled `market_id`, `country_id`, `region`, `iso_country`, `locale`, `zone_id` or
 * as a word nobody has thought of, so this does not grep for any of them: it declares the columns
 * the table has TODAY and fails on anything else. A new dimension of any name is caught by default,
 * and the second case proves the predicate really would catch one rather than passing vacuously.
 *
 * The same inversion is applied to the API: a market could be smuggled in as an ARGUMENT with no
 * column at all (the reader already takes a customer-group audience that way), so every public
 * parameter name on the three first-party price-list classes is enumerated too.
 */
class Price002MarketAxisResidualTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Every column `price_lists` declares, measured from the migration's own structure.
     *
     * NOT a list of forbidden names — the complete permitted set. Adding a dimension of any
     * spelling fails the case below until this constant is edited, which is the point: the edit is
     * where a human reads what the dimension is.
     */
    private const DECLARED_COLUMNS = [
        'id',
        'store_id',
        'product_id',
        'variant_id',
        'customer_group_id',
        'unit_price',
        'is_active',
        'priority',
        'created_at',
        'updated_at',
    ];

    /**
     * Every parameter name the first-party price-list API accepts, across its public methods.
     *
     * Same inversion as the columns. `$storeId`, `$productId`, `$variantId`, `$customerGroupId`,
     * `$customer` and the row/attribute carriers are the whole vocabulary; a `$market`, `$country`
     * or `$zone` reaching any of them fails here even if no column was added.
     */
    private const DECLARED_PARAMETERS = [
        'storeId', 'productId', 'variantId', 'customerGroupId', 'customerGroupIds', 'groupIds',
        /* `$active` is the Directory's is-this-row-enabled flag on create and update -- the
           `is_active` column's write side, not a dimension. Measured, not assumed: the case below
           listed these three names on its first run, which is the census doing its job. */
        'active',
        'customer', 'customerId', 'id', 'row', 'attributes', 'rate', 'rates',
        'quantity', 'qty', 'unitPrice', 'priority', 'isActive', 'actor', 'perPage',
        'page', 'filters', 'storeIds', 'productIds', 'variantIds', 'only', 'value',
    ];

    /**
     * PREMISE: the table is really there, so the absence this file records is the absence of a
     * DIMENSION and not of the whole feature.
     *
     * Without this, a migration that silently stopped running would make every assertion below
     * pass for the wrong reason — the four-axis claim would read "markets is missing" when the
     * truth was "price lists are missing", which is the stale `GAP-186` reading all over again.
     */
    public function test_premise_the_price_list_table_and_its_three_built_axes_exist(): void
    {
        $this->assertTrue(Schema::hasTable('price_lists'),
            'premise: `price_lists` is absent, so this file is measuring the wrong absence. '
            . 'PRICE-002\'s wholesale and segment axes are the table itself.');

        $this->assertTrue(Schema::hasColumn('price_lists', 'customer_group_id'),
            'premise: the SEGMENT axis is the `customer_group_id` column; without it the '
            . 'three-of-four count below is wrong.');

        /* The CHANNEL axis lives on a different table, and it is a PUBLICATION price rather than a
           charge in this storefront -- `ChannelCatalogue::priceFor()` is read by
           `ChannelOutboundSync` and `MerchantChannelController`, never by a cart reader. Asserted
           here so the four-axis disposition in the matrix row cannot drift from the code. */
        $this->assertTrue(Schema::hasTable('channel_product_rules'),
            'premise: the CHANNEL axis is `channel_product_rules.price_override`.');
        $this->assertTrue(Schema::hasColumn('channel_product_rules', 'price_override'),
            'premise: the CHANNEL axis is the `price_override` column on that table.');
    }

    /**
     * THE RESIDUAL ITSELF: no market, country, region or zone dimension anywhere on the price list.
     */
    public function test_the_price_list_carries_no_market_dimension(): void
    {
        $actual = Schema::getColumnListing('price_lists');
        sort($actual);

        $expected = self::DECLARED_COLUMNS;
        sort($expected);

        $this->assertSame($expected, $actual,
            "`price_lists` no longer holds exactly the columns this file declares.\n\n"
            . "IF A MARKET DIMENSION HAS LANDED, THIS FILE IS THE ONE TO INVERT -- do not delete "
            . "it and do not simply add the column name here. PRICE-002's fourth axis would then "
            . "be built, and what has to be proved instead is the thing this absence protects: "
            . "that EVERY EXISTING CONFIGURATION PRICES EXACTLY AS BEFORE (a NULL market must "
            . "apply to every market, so no stored row changes a charge), and that the market is "
            . "resolved by ONE server-authoritative function that answers IDENTICALLY on the "
            . "catalogue page and at checkout -- `J18`: \"the same basket must produce the same "
            . "financial result across every supported checkout and payment path\". A market read "
            . "from a delivery address is not that function: the catalogue has no address.\n\n"
            . "IF A COLUMN WAS ADDED FOR SOMETHING ELSE, say so in this constant with its reason.");
    }

    /**
     * AND NOT AS AN ARGUMENT EITHER. The reader already takes an audience (`customerGroupId`)
     * without a column of its own on the call, so "no column" is not "no axis".
     */
    public function test_the_price_list_api_accepts_no_market_argument(): void
    {
        $unexpected = [];

        foreach ([PriceListReader::class, PriceListRate::class, PriceListDirectory::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    if (! in_array($parameter->getName(), self::DECLARED_PARAMETERS, true)) {
                        $unexpected[] = sprintf('%s::%s($%s)',
                            class_basename($class), $method->getName(), $parameter->getName());
                    }
                }
            }
        }

        $this->assertSame([], $unexpected,
            "the first-party price-list API accepts a parameter this file does not declare: "
            . implode(', ', $unexpected) . ".\n\n"
            . 'If it is a market, PRICE-002\'s fourth axis has landed and this file is to be '
            . 'INVERTED, not amended -- see the message on the column case. If it is anything '
            . 'else, add it to DECLARED_PARAMETERS with its reason.');
    }

    /**
     * THE CONTROL. A census that enumerates a safe set proves nothing unless it is shown to reject
     * something outside it — CLAUDE.md records a safe-set census reporting 13 undriven routes where
     * there were zero, and the cheap check that would have caught it.
     */
    public function test_the_detector_would_see_a_market_dimension(): void
    {
        $fabricated = array_merge(self::DECLARED_COLUMNS, ['market_id']);
        sort($fabricated);

        $expected = self::DECLARED_COLUMNS;
        sort($expected);

        $this->assertNotSame($expected, $fabricated,
            'the column predicate cannot distinguish a table carrying a market dimension from one '
            . 'that does not, so the absence case above would pass whatever the table held.');

        $this->assertFalse(in_array('market_id', self::DECLARED_PARAMETERS, true),
            'the parameter predicate would admit a market argument, so its case passes vacuously.');

        /* And the reader's own return type is still the scalar price, not a per-market structure:
           a market axis could also arrive as a richer answer with no new column and no new
           parameter. */
        $unitPrice = (new ReflectionMethod(PriceListReader::class, 'unitPriceForShopper'))->getReturnType();

        $this->assertInstanceOf(ReflectionNamedType::class, $unitPrice,
            'the reader\'s shopper price is no longer a single named type, which is how a '
            . 'per-market answer would arrive without touching a column or a parameter.');
        $this->assertSame('float', $unitPrice->getName(),
            'the reader\'s shopper price is no longer a float.');
    }
}
