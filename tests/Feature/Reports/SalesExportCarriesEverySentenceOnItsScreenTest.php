<?php

namespace Tests\Feature\Reports;

use App\Support\Metrics\MetricCaveat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P05-15 (1), (2) and (5) — THE SALES REPORT'S TWO FILES CARRY EVERY SENTENCE ITS SCREEN PRINTS.
 * =================================================================================================
 *
 * WHAT THIS ROW RECORDED, and it was measured on MariaDB rather than inferred: *"THE SALES REPORT'S
 * OWN TWO FILES CARRY NONE OF THE SENTENCES THEIR SCREEN PRINTS. The nine-column export note is the
 * plural precision sentence and nothing else; the screen says `this is not payments received, and
 * not profit` and five more."* Phase 05's rule is that an export carries the same caveats as the
 * screen and that an export which drops one is a defect.
 *
 * AND (5), WHICH IS WHY THE EXISTING TESTS COULD NOT SEE IT: the comparison they make asserts the
 * FILE's sentence is contained in the SCREEN. A caveat present on the screen and missing from the
 * file cannot fail that — and that is the direction the requirement protects. The row records the
 * cost: two later commits added disclosures to a screen without touching any export and the export
 * tests stayed green.
 *
 * SO THIS FILE COMPARES IN THE OTHER DIRECTION, AND AGAINST THE RENDERED DOM. A census over Blade
 * SOURCE is a census of a different document than the reader gets, so the screen half is obtained
 * by rendering `reports/_sales_stats` through the real Blade compiler and reading every
 * `p.ss-stat__hint` out of the result with `DOMDocument`. Every sentence the DOM carries must be in
 * the file.
 *
 * WHY THE PARTIAL IS RENDERED AND THE ROUTE IS NOT. Both handlers that render this card —
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()` — carry MySQL-only
 * date functions, so a Feature request to either answers HTTP 500 under SQLite (CLAUDE.md §1). The
 * EXPORTS are reachable: they read the caller's own session and run no dated SQL, which is the
 * premise `ReportExportsCarryTheScreensCaveatTest` already asserts. So the screen's own view is
 * rendered directly with the data the handler passes it, and the export is driven over HTTP with
 * the session the handler would have written. Nothing is mocked: both halves are the real view and
 * the real handler. `tests/Support/Security/bin/verify-ana005-sales-collection-on-mysql.php` drives
 * the handlers themselves on a real server.
 *
 * THE COLLECTION TILE IS SEEDED IN BOTH HALVES FROM ONE ARRAY, because that is the one tile whose
 * sentence is data-dependent: `_sales_stats` renders it only `@if (!empty($collection))`, and
 * `ReportFigureNote::salesRowHint()` returns the plural precision sentence alone when the session
 * carries none. Handing both halves the same array is what makes the comparison about the
 * disclosure rather than about which half had a ledger.
 */
final class SalesExportCarriesEverySentenceOnItsScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The two sales exports and the session key each one replays. */
    private const EXPORTS = [
        'order line chart' => ['/order-report-export', 'order_line_chart_report'],
        'order bar chart' => ['/order-barchart-report-export', 'order_bar_chart_report'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * The ledger tile as the handler builds it: a `CaveatedFigure` flattened with `toArray()`,
     * which is what `salesCollectionTile()` returns and what the session carries.
     *
     * @return array{value: string, period: string, hint: string, caveats: list<string>}
     */
    private function collectionTile(): array
    {
        return [
            'value' => '1,234.00 USD',
            'period' => 'from 2 November 2026',
            'hint' => 'Payments received from customers, from the payment ledger. This is not order value.',
            'caveats' => [MetricCaveat::ENTITLEMENT_RECORD_INCOMPLETE],
        ];
    }

    /** The data the chart handlers hand `reports/_sales_stats`. */
    private function cardData(array $collection): array
    {
        return [
            'currency' => '$',
            'periodLabel' => 'This month',
            'TotalgrossSale' => '1,500.00',
            'TotalNetSale' => '1,400.00',
            'TotalOrder' => 7,
            'PurchasedProductItemTotal' => 19,
            'TotalShippingCharge' => '50.00',
            'TotalCouponAmount' => '10.00',
            'collection' => $collection,
        ];
    }

    /**
     * Every disclosure sentence the rendered card carries, read out of the DOM.
     *
     * `p.ss-stat__hint` IS THE DISCLOSURE ELEMENT and the class is read rather than the text:
     * `<x-ss.stat>` renders its `hint` as exactly that element with an `aria-describedby` link to
     * the value (the P5-11 repair — before it, the hint was inside `ss-visually-hidden`, which
     * `store-syria-ds.css` clips to 1×1, so nine of these sentences were invisible to every sighted
     * merchant). Reading the class means this test measures what a merchant can actually see.
     *
     * @return array<string, string> the tile's label => its disclosure sentence
     */
    private function disclosuresOnTheScreen(array $collection): array
    {
        $html = view('reports._sales_stats', $this->cardData($collection))->render();

        $document = new \DOMDocument();
        /* The fragment is not a whole document and carries entities; libxml's warnings about both
           are noise, and suppressing them is narrower than wrapping the fragment in a shell. */
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);
        $tiles = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat ')]");

        $this->assertNotSame(0, $tiles->length,
            'premise: the card rendered tiles at all. Without this every assertion below is vacuous.');

        $found = [];

        foreach ($tiles as $tile) {
            $labels = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat__label ')]", $tile);
            $hints = $xpath->query(".//p[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat__hint ')]", $tile);

            if ($labels->length === 0 || $hints->length === 0) {
                continue;
            }

            $tidy = static fn (string $raw): string => trim(preg_replace('/\s+/u', ' ', $raw));

            $found[$tidy($labels->item(0)->textContent)] = $tidy($hints->item(0)->textContent);
        }

        return $found;
    }

    /** The disclosure cell of one export, driven over HTTP with the session the handler writes. */
    private function disclosureInTheFile(string $uri, string $sessionKey, array $collection, $as, int $storeId): string
    {
        $response = $this->actingAs($as)
            ->withSession([
                $sessionKey => [
                    'collection' => $collection,
                    'collection_store_id' => $storeId,
                ],
            ])
            ->get($uri);

        $response->assertStatus(200);

        $payload = json_decode($response->getContent(), true);

        $this->assertIsArray($payload, "{$uri} did not answer JSON: " . json_last_error_msg());
        $this->assertArrayHasKey('figureNote', $payload,
            "{$uri} answers no `figureNote`, so the CSV the browser builds has no disclosure column.");

        return (string) $payload['figureNote'];
    }

    public function test_the_premise_that_the_card_renders_more_than_one_disclosure(): void
    {
        $screen = $this->disclosuresOnTheScreen($this->collectionTile());

        $this->assertGreaterThanOrEqual(5, count($screen), sprintf(
            'premise: the sales card prints several disclosures. It printed %d, so a comparison '
            . 'against the file would be nearly vacuous. The tiles found: %s',
            count($screen),
            json_encode(array_keys($screen))
        ));
    }

    /**
     * ONE DECLARED EQUIVALENCE, AND IT IS DECLARED RATHER THAN TOLERATED.
     *
     * Each tile's own hint ends with `FLOAT_PRECISION` -- "THIS figure is stored at limited
     * precision" -- because a tile names one figure. The file carries `MONEY_FLOAT_PRECISION`
     * instead, ONCE, because a nine-column row has six money columns and "this figure" cannot say
     * which; that is the whole reason the plural key exists beside the singular one, and
     * `ReportExportsCarryTheScreensCaveatTest` asserts in BOTH directions that each is used only
     * where it is true.
     *
     * So the comparison subtracts the singular sentence from each screen hint and separately
     * requires the plural one in the file. It is subtracted by IDENTITY against
     * `MetricCaveat::message()` rather than by a pattern, so a change to either sentence shows up
     * here instead of being absorbed, and `test_the_plural_precision_statement_is_still_there`
     * holds the other half.
     */
    private function withoutTheSingularPrecisionSentence(string $hint): string
    {
        /*
         * `P05-05` [2026-12-06]: THE SHARED CANCELLATION SENTENCE IS SUBTRACTED FOR EXACTLY THE
         * REASON THE PRECISION ONE IS, and the two are now the same shape of claim.
         *
         * `ReportFigureNote::cancellationsIncluded()` is appended to EVERY money figure by
         * `ReportFigureNote::figure()`, so each tile's hint on the screen ends
         * "<definition> <cancellations> <precision>". The FILE states it ONCE for the row -- it is
         * one claim about all six money columns, and repeating it six times inside one disclosure
         * cell would read as six different claims. That is the identical argument the paragraph
         * above makes for `MONEY_FLOAT_PRECISION` standing in for six singular sentences.
         *
         * SUBTRACTED HERE AND REQUIRED SEPARATELY BELOW, so the file cannot drop it: this helper
         * only stops the comparison demanding a CONTIGUOUS screen string that the file
         * deliberately writes apart, and
         * `test_the_shared_cancellation_statement_is_still_there` holds the other half. By
         * IDENTITY against the one source, not by a pattern, so a reworded sentence fails here
         * rather than being absorbed.
         */
        return trim(preg_replace('/\s+/', ' ', str_replace(
            [
                MetricCaveat::message(MetricCaveat::FLOAT_PRECISION),
                \App\Support\Reports\ReportFigureNote::cancellationsIncluded(),
            ],
            '',
            $hint
        )));
    }

    /**
     * THE OTHER HALF OF THE SUBTRACTION ABOVE: the shared cancellation statement really is in both
     * files, so removing it from each screen hint cannot hide a dropped disclosure.
     *
     * It is the one sentence on these two screens that says what the six money columns DO with an
     * order that was cancelled after it was placed -- measured as the gap `P05-05` closed: the
     * `Orders` COUNT tile had declared that basis since `ANA-007`(h) and the four money tiles
     * beside it had not.
     */
    public function test_the_shared_cancellation_statement_is_still_there(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $collection = $this->collectionTile();
        $sentence = \App\Support\Reports\ReportFigureNote::cancellationsIncluded();

        foreach (self::EXPORTS as $name => [$uri, $sessionKey]) {
            $note = $this->disclosureInTheFile($uri, $sessionKey, $collection, $merchant->fresh(), $store->id);

            $this->assertStringContainsString($sentence, $note,
                'The '.$name.' export drops the cancellation basis every money column on its '
                .'screen carries. Phase 05: an export that drops a caveat is a defect.');

            $this->assertSame(1, substr_count($note, $sentence),
                'The '.$name.' export states the cancellation basis '.substr_count($note, $sentence)
                .' times. It is ONE claim about six columns -- repeated, it reads as six '
                .'different claims, which is why the helper above subtracts it from each tile.');
        }
    }

    /**
     * THE REQUIREMENT, IN THE DIRECTION IT PROTECTS: every sentence on the screen is in the file.
     */
    public function test_every_disclosure_on_the_card_is_in_both_sales_files(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $collection = $this->collectionTile();
        $screen = $this->disclosuresOnTheScreen($collection);

        foreach (self::EXPORTS as $name => [$uri, $sessionKey]) {
            $note = $this->disclosureInTheFile($uri, $sessionKey, $collection, $merchant->fresh(), $store->id);

            $this->assertStringContainsString(
                MetricCaveat::message(MetricCaveat::MONEY_FLOAT_PRECISION),
                $note,
                "The {$name} export carries neither precision statement, so subtracting the "
                . 'singular one from the screen below would hide a dropped caveat.'
            );

            foreach ($screen as $label => $sentence) {
                $owed = $this->withoutTheSingularPrecisionSentence($sentence);

                $this->assertNotSame('', $owed, sprintf(
                    'the %s tile\'s hint is nothing but the precision sentence, so this case '
                    . 'asserts nothing about it.', $label
                ));

                $this->assertStringContainsString($owed, $note, sprintf(
                    "The %s export drops the disclosure the screen prints under \"%s\".\n"
                    . "  screen: %s\n  file:   %s\n"
                    . 'Phase 05: an export that drops a caveat is a defect.',
                    $name,
                    $label,
                    $owed,
                    $note
                ));
            }
        }
    }

    /**
     * *Payments received* SPECIFICALLY, because the row names it: it was added to the screen four
     * hours after this row was first closed and no export was touched.
     */
    public function test_payments_received_reaches_both_files_with_its_period_and_its_caveat(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $collection = $this->collectionTile();

        foreach (self::EXPORTS as $name => [$uri, $sessionKey]) {
            $note = $this->disclosureInTheFile($uri, $sessionKey, $collection, $merchant->fresh(), $store->id);

            $this->assertStringContainsString($collection['value'], $note,
                "The {$name} export does not carry the Payments received figure at all.");
            $this->assertStringContainsString($collection['hint'], $note,
                "The {$name} export carries the Payments received NUMBER without the screen's own "
                . 'sentence about what it is and is not.');
            $this->assertStringContainsString('over this report\'s period', $note,
                "The {$name} export states a window total with no statement that it is one total "
                . 'for the period rather than a figure for each row.');
        }
    }

    /**
     * THE PLURAL PRECISION SENTENCE SURVIVES THE ADDITION. A nine-column row has six money columns,
     * so `FLOAT_PRECISION`'s "This figure" cannot name the one it means; adding the per-figure
     * definitions must not displace the statement that covers all of them.
     */
    public function test_the_plural_precision_statement_is_still_there(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $plural = MetricCaveat::message(MetricCaveat::MONEY_FLOAT_PRECISION);

        foreach (self::EXPORTS as $name => [$uri, $sessionKey]) {
            $note = $this->disclosureInTheFile($uri, $sessionKey, $this->collectionTile(), $merchant->fresh(), $store->id);

            $this->assertStringContainsString($plural, $note,
                "The {$name} export lost the plural precision statement when the per-figure "
                . 'definitions were added.');
        }
    }

    /**
     * A FILE WITH NO LEDGER TILE STILL CARRIES THE REST. `salesRowHint()` answers the plural
     * sentence alone for a null tile — "the question cannot be asked", which is not zero — and the
     * five definitions do not depend on the ledger, so they must be there anyway. This is the
     * empty-session case the sibling file drives, asserted for what it must still contain.
     */
    public function test_a_file_with_no_ledger_tile_still_states_what_each_money_column_is(): void
    {
        [$merchant] = $this->makeTenant();

        $screen = $this->disclosuresOnTheScreen([]);

        foreach (self::EXPORTS as $name => [$uri, $_sessionKey]) {
            $response = $this->actingAs($merchant->fresh())->get($uri);
            $response->assertStatus(200);

            $note = (string) json_decode($response->getContent(), true)['figureNote'];

            foreach ($screen as $label => $sentence) {
                $owed = $this->withoutTheSingularPrecisionSentence($sentence);

                $this->assertStringContainsString($owed, $note, sprintf(
                    'With no ledger tile, the %s export still drops the screen\'s disclosure under '
                    . '"%s": %s',
                    $name,
                    $label,
                    $owed
                ));
            }

            $this->assertStringNotContainsString('1,234.00 USD', $note,
                "The {$name} export invented a Payments received figure for a session that holds "
                . 'none. A null is "the question cannot be asked", not zero and not a stale value.');
        }
    }

    /**
     * THE SENTENCES COME FROM THE ONE SOURCE, not from a copy in the controller. The sibling file
     * records the mutation that proves containment alone cannot see a verbatim copy, which is why
     * `ReportFigureNoteIsTheOnlySourceTest` exists; this asserts the composition is the method's
     * own output so a handler cannot assemble its own.
     */
    public function test_the_file_sends_the_single_sources_own_composition(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $collection = $this->collectionTile();
        $expected = \App\Support\Reports\ReportFigureNote::salesRowHint($collection);

        foreach (self::EXPORTS as $name => [$uri, $sessionKey]) {
            $note = $this->disclosureInTheFile($uri, $sessionKey, $collection, $merchant->fresh(), $store->id);

            $this->assertSame($expected, $note,
                "The {$name} export no longer sends ReportFigureNote::salesRowHint() verbatim. If "
                . 'the composition has been copied into the controller it will drift from the screen.');
        }
    }
}
