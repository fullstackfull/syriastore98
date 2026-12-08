<?php

namespace Tests\Feature\Reports;

use App\Models\Customer;
use App\Support\Metrics\MetricCaveat;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-15`(a) / `D-N38` — THE CUSTOMER REPORT'S DOWNLOAD CARRIES WHAT ITS COUNTS COUNT.
 * =================================================================================================
 *
 * WHAT WAS WRONG. Five of the six report exports carry their screen's sentences in a column on
 * every row. The sixth — the customer report — carried none, and the traceability row had called it
 * *"correctly caveat-free"*. That was true only if a caveat must be about MONEY, which nothing
 * rules: its screen prints three qualifying sentences on its four count tiles, and a merchant who
 * downloaded the file got five bare count columns.
 *
 * **`D-N38` IS DECIDED AS (a), 2026-12-06**, by the engineering lane under the Phase-wide
 * autonomous decision authority, and it is this register row's own engineering recommendation:
 * every qualifying sentence on a screen travels with its figure, because *a count read apart from
 * what it counts misleads as easily as a sum does, and the mechanism that carries one sentence
 * carries another*. The decision is recorded in `PHASE-05-OWNER-DECISION-REGISTER.md` and beside
 * the code in `ReportFigureNote::customerCountFigures()`.
 *
 * WHY A SEPARATE FILE RATHER THAN MORE CASES IN `ReportExportsCarryTheScreensCaveatTest`. That file
 * drives every export with an EMPTY session on purpose, so the one thing it cannot see is the half
 * of this change that depends on the session: the sign-ups tile's omission line is CONDITIONAL on a
 * count, and the file must make the same choice as the screen with the SAME number. Both directions
 * of that condition are measured here, which needs a screen request before the export and a
 * customer fixture — neither of which belongs in that file's premise.
 *
 * THE SET-EQUALITY RATCHET IS STILL THERE AND NOW COVERS THIS PAIR:
 * `ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file`
 * gained `'customer' => ['/reports-chart', '/report-export']`, so a sentence added to this screen
 * reddens the build until the export carries it, and a sentence the file invents reddens it too.
 */
final class CustomerExportCarriesItsCountQualifiersTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /* The debug bar injects its own markup into a rendered page; `APP_DEBUG` off is the
           condition every UI measurement in this project states rather than assumes. */
        config(['app.debug' => false]);
    }

    /** The JSON an export answers, with the envelope checked rather than assumed. */
    private function payload(string $uri, $as): array
    {
        $response = $this->actingAs($as)->get($uri);
        $response->assertStatus(200);

        $decoded = json_decode($response->getContent(), true);

        $this->assertIsArray($decoded, "{$uri} did not answer JSON: " . json_last_error_msg());

        return $decoded;
    }

    /**
     * The rendered chart fragment's disclosure sentences, READ OUT OF THE DOM.
     *
     * A census over Blade source is a census of a different document than the reader gets, and
     * `json_encode` escapes non-ASCII, so an Arabic sentence is invisible in the raw body while
     * sitting there escaped. Decode, then read `p.ss-stat__hint` — which is what `<x-ss.stat>`
     * renders its hint as, and what a sighted merchant actually sees.
     *
     * @return list<string>
     */
    private function screenSentences(string $uri, $as): array
    {
        $response = $this->actingAs($as)->get($uri);
        $response->assertStatus(200);

        $decoded = json_decode($response->getContent(), true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('html', $decoded, "{$uri} no longer answers an `html` envelope.");

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><div>' . $decoded['html'] . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);
        $hints = $xpath->query("//p[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat__hint ')]");

        $found = [];

        foreach ($hints as $hint) {
            foreach ($this->sentencesIn($hint->textContent) as $sentence) {
                $found[$sentence] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * One disclosure split into its claims. Split on a full stop followed by whitespace so a
     * formatted number is not a boundary; fragments under 20 characters are list heads and stray
     * punctuation, not claims. The same rule as `ReportExportsCarryTheScreensCaveatTest`'s, because
     * the two files compare the same two strings.
     *
     * @return list<string>
     */
    private function sentencesIn(string $disclosure): array
    {
        $tidy = trim((string) preg_replace('/\s+/u', ' ', $disclosure));

        if ($tidy === '') {
            return [];
        }

        $sentences = [];

        foreach (preg_split('/(?<=\.)\s+/u', $tidy) as $sentence) {
            $sentence = trim($sentence);

            if (mb_strlen($sentence) >= 20) {
                $sentences[] = $sentence;
            }
        }

        return $sentences;
    }

    /** A shopper who has been active but has no recorded registration date: the omitted row. */
    private function undatedCustomer(int $storeId): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $storeId,
            'last_active' => Carbon::now()->startOfMonth()->addDay()->toDateString(),
            'regiester_date' => null,
        ]);
    }

    /**
     * PREMISE. Without this the comparisons below are vacuous in the way this project has measured
     * twice: a screen that renders no disclosure makes "every sentence it renders is in the file"
     * trivially true.
     */
    public function test_the_premise_that_the_customer_screen_prints_qualifiers_at_all(): void
    {
        [$merchant] = $this->makeTenant();

        $onScreen = $this->screenSentences('/reports-chart?chart_data=this-month', $merchant->fresh());

        $this->assertNotSame([], $onScreen,
            'the customer chart fragment rendered no `p.ss-stat__hint` at all, so every assertion '
            . 'in this file about what the screen says is measuring nothing.');

        /*
         * PER SENTENCE, NOT PER METHOD, AND A RED RUN TAUGHT THAT RATHER THAN A STYLE PREFERENCE:
         * `ordersPlaced()` is TWO sentences ("...whatever their payment status." then "It is not a
         * money figure..."), so its whole return value is never a MEMBER of a set split on sentence
         * boundaries. Asserting the method's string as one item failed against a screen that was
         * printing every word of it. The comparison this file exists to make is per sentence
         * throughout, so the premise has to be asked the same way.
         */
        foreach ([ReportFigureNote::ordersPlaced(), ReportFigureNote::guestFlagSplit(), ReportFigureNote::signUpsCounted()] as $hint) {
            foreach ($this->sentencesIn($hint) as $sentence) {
                $this->assertContains($sentence, $onScreen, sprintf(
                    "the screen no longer prints a sentence this export is built to carry:\n  %s",
                    $sentence
                ));
            }
        }
    }

    /**
     * THE CLAIM THE REQUIREMENT PROTECTS: every sentence the screen shows is in the file, and the
     * file invents none — set equality, per sentence rather than as a string, because nothing asks
     * the two to compose their claims in the same order.
     */
    public function test_the_file_states_exactly_the_sentences_the_screen_states(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->undatedCustomer((int) $store->id);

        $onScreen = $this->screenSentences('/reports-chart?chart_data=this-month', $merchant->fresh());
        $inTheFile = $this->sentencesIn((string) $this->payload('/report-export', $merchant->fresh())['figureNote']);

        sort($onScreen);
        sort($inTheFile);

        $this->assertSame($onScreen, $inTheFile, sprintf(
            "the customer export and its screen do not state the same set of sentences.\n"
            . "  only on screen: %s\n  only in file:   %s",
            json_encode(array_values(array_diff($onScreen, $inTheFile))),
            json_encode(array_values(array_diff($inTheFile, $onScreen)))
        ));
    }

    /**
     * THE CELL IS THE SINGLE SOURCE'S OWN STRING. `assertSame` against `ReportFigureNote` pins the
     * whole composition, so a handler that sent two of the three sentences fails here.
     */
    public function test_the_disclosure_is_the_single_sources_own_composition(): void
    {
        [$merchant] = $this->makeTenant();

        $note = (string) $this->payload('/report-export', $merchant->fresh())['figureNote'];

        $this->assertSame(ReportFigureNote::customerRowHint(0), $note,
            'the customer export composes its own cell instead of calling the one method its '
            . 'screen calls, which is how a file and a screen drift apart.');

        $this->assertNotSame('', trim($note),
            'the export sent an EMPTY disclosure. An empty cell in a spreadsheet reads as '
            . '"nothing to say about this number", which is the opposite of the truth.');
    }

    /**
     * THE CONDITIONAL SENTENCE, IN BOTH DIRECTIONS AND WITH THE SAME NUMBER.
     *
     * The screen appends the omission line only when something really is omitted, because an
     * "excluded: 0" reads as a defect report about nothing. A file that printed it unconditionally
     * would make a claim about a clean store; a file that never printed it would drop the one
     * sentence that says the figure is incomplete. Both halves are measured, and the count is
     * asserted rather than the shape of the sentence.
     */
    public function test_the_omission_line_is_in_the_file_exactly_when_it_is_on_the_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $merchant->fresh();

        /* NOTHING OMITTED. */
        $clean = $this->screenSentences('/reports-chart?chart_data=this-month', $merchant);
        $cleanFile = (string) $this->payload('/report-export', $merchant)['figureNote'];

        $this->assertStringNotContainsString('excluded', $cleanFile,
            'with no undated customer the file claimed rows were excluded.');
        $this->assertSame([], array_filter($clean, fn (string $s): bool => str_contains($s, 'excluded')),
            'premise: the screen said nothing was excluded, so the file must not either.');

        /* ONE ROW OMITTED. */
        $this->undatedCustomer((int) $store->id);

        $withOne = $this->screenSentences('/reports-chart?chart_data=this-month', $merchant);
        $withOneFile = (string) $this->payload('/report-export', $merchant)['figureNote'];

        $expected = ReportFigureNote::undatedCustomersExcluded(1);

        $this->assertContains($expected, $withOne, sprintf(
            "premise: the screen did not state the omission for one undated customer.\n  wanted: %s",
            $expected
        ));
        $this->assertStringContainsString($expected, $withOneFile,
            'the screen stated that one row is left out of the sign-ups figure and the file did '
            . 'not. The count comes from the session the screen wrote, so a file with a different '
            . 'number would mean two expressions for one figure.');
    }

    /**
     * NO MONEY, SO NO PRECISION CAVEAT — asserted, because the absence is a claim.
     *
     * Every column in this file is a count. Attaching either precision sentence would state a
     * limitation that does not apply, and the plural one would also imply money columns that are
     * not there.
     */
    public function test_the_file_carries_no_money_precision_statement(): void
    {
        [$merchant] = $this->makeTenant();

        $note = (string) $this->payload('/report-export', $merchant->fresh())['figureNote'];

        foreach ([MetricCaveat::FLOAT_PRECISION, MetricCaveat::MONEY_FLOAT_PRECISION] as $caveat) {
            $this->assertStringNotContainsString(MetricCaveat::message($caveat), $note, sprintf(
                'the customer export carries a precision caveat (%s) although not one of its five '
                . 'columns is money.',
                $caveat
            ));
        }
    }

    /**
     * END TO END IN ARABIC. `ReportFigureNote` resolves through `__()`, so an Arabic merchant must
     * download Arabic — and the English must not be there beside it. The locale comes from the
     * user's own `language` column, because `SetLocate` re-resolves it per request and
     * `app()->setLocale()` in a test body does not survive one.
     */
    public function test_an_arabic_merchant_downloads_an_arabic_disclosure(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $merchant->language = 'ar';
        $merchant->save();

        $this->undatedCustomer((int) $store->id);

        $this->screenSentences('/reports-chart?chart_data=this-month', $merchant->fresh());
        $note = (string) $this->payload('/report-export', $merchant->fresh())['figureNote'];

        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $note,
            'the customer export sent an Arabic merchant a disclosure with no Arabic in it: ' . $note);

        $this->assertStringNotContainsString('Orders placed in this period', $note,
            'the export sent the ENGLISH definition to an Arabic merchant.');
        $this->assertStringNotContainsString('Split by the flag', $note,
            'the export sent the ENGLISH guest-split qualifier to an Arabic merchant.');
        $this->assertStringNotContainsString('excluded:', $note,
            'the export sent the ENGLISH omission line to an Arabic merchant.');
    }

    /**
     * THE COLUMN REALLY REACHES THE FILE, and this is the half no JSON assertion can see: the CSV
     * is built in the browser from the payload, so a disclosure the handler sends and the builder
     * ignores is a green test and a bare download.
     *
     * The page is RENDERED rather than read as source — which also compiles the Blade, so a comment
     * or directive mistake in the change surfaces here instead of in production.
     */
    public function test_the_screen_builds_the_csv_with_the_disclosure_column(): void
    {
        [$merchant] = $this->makeTenant();

        $response = $this->actingAs($merchant->fresh())->get('/reports');
        $response->assertStatus(200);

        $html = $response->getContent();

        $this->assertStringContainsString(__('What these figures count and which rows they leave out'), $html,
            'the CSV header has no disclosure column, so the sentences never reach the file.');
        $this->assertStringContainsString('data.figureNote', $html,
            'the builder does not read the disclosure the handler sends.');
        /*
         * THE CELL IS QUOTED AND THE HEADER IS NOT, which is not an inconsistency: the column's
         * LABEL is comma-free in both language files (`ReportCsvHeaderLocalisationTest` holds this
         * file to that, and refused the first wording of the label for exactly that reason), while
         * the cell is PROSE and prose carries commas. `encodeURI` escapes neither.
         */
        $this->assertStringContainsString('var csvField = function (v)', $html,
            'the builder has no quoting helper for the disclosure cell, so the commas in those '
            . 'sentences split every row into extra columns.');

        $this->assertStringContainsString('csvField(note)', $html,
            'the disclosure is not written into each ROW, so it cannot survive sorting or copying '
            . 'a range out of a spreadsheet — the measured reason every other export repeats it '
            . 'per row rather than putting it in a header.');
    }
}
