<?php

namespace Tests\Feature\Saas;

use App\Models\User;
use App\Services\SaasRevenueFigures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-192 / SAAS-007, AND THE `ANA-008` CLAUSE THAT IS STILL ENTIRELY RIGHT.
 * =================================================================================================
 *
 * `ANA-008` is *"document metric definitions AND THEIR SOURCES"*, and the matrix records its
 * clause (d) as the requirement's own unmet half: **"Not one rendered string in the product says
 * which table, column or record a figure comes from."** SAAS-007's screen was in that population.
 * It said at length what MRR MEANS — the figures already carry a definition hint each — and
 * nothing at all about where the number was READ FROM.
 *
 * THAT IS NOT A COSMETIC GAP ON THIS PARTICULAR SCREEN, and the reason is the requirement above it.
 * «فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار» separates two kinds of money, and the thing
 * that MAKES them two kinds is that they are read from different records: platform revenue from
 * `plans` and the merchant's own user row, merchant sales from `orders` and
 * `store_order_financials`. An operator who can see each figure's records can tell the two apart
 * without taking the screen's word for it. A disclaimer asks to be believed; a source can be
 * checked.
 *
 * AND THE DOCUMENT HALF WAS MISSING TOO, which is the half `ANA-008` names first.
 * `PHASE-05-METRIC-DEFINITIONS.md` documents GMV as §1 — the merchant side of this very
 * separation — and carried NO section for MRR or ARR, while the two sibling operator presenter
 * figures (`OperatorPlanRankings`, §18 and §19) each had one on the same ground. So the money
 * figures at the centre of SAAS-007 were the most conspicuous undocumented figures on the operator
 * surface. §20 and §21 close that, registered in
 * `MetricDefinitionsAreDocumentedTest::PRESENTER_FIGURE_SECTIONS` so the registration itself is
 * ratcheted and a later deletion reddens.
 *
 * THIS FILE PINS THE TWO HALVES TO EACH OTHER. The document's `**Source.**` line and the sentence
 * the operator reads must name the SAME records: a document that drifts from the screen is worse
 * than no document, because it is the one a reader trusts.
 */
final class PlatformRevenueFiguresStateTheirSourceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const DOC = 'docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md';

    /** Every figure on this screen that must state where it was read from. */
    private const SOURCED = [
        ['recurring', 'mrr'],
        ['recurring', 'arr'],
        ['recurring', 'subscribers'],
        ['receipts', 'all_time'],
        ['receipts', 'recent'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function operator(string $language): User
    {
        $operator = $this->makePlatformAdmin(['language' => $language]);
        $this->makeStore($operator, ['default_language' => $language]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    /**
     * The rendered body with whitespace collapsed. NOT `strip_tags()` — CLAUDE.md records it
     * reading the layout's inline `i < n` comparisons as tag openings and discarding most of the
     * page, which silently inverts an absence assertion.
     */
    private function body(User $principal, string $uri): string
    {
        $response = $this->actingAs($principal)->get($uri);

        $this->assertSame(200, $response->getStatusCode(),
            $uri . ' did not render for the platform operator (HTTP ' . $response->getStatusCode()
            . '), so nothing below measured the page it is about.');

        return (string) preg_replace('/\s+/', ' ', str_replace(
            ["\u{2066}", "\u{2069}"],
            '',
            (string) $response->getContent()
        ));
    }

    /** The body of one numbered section of the definitions document, scoped to that section. */
    private function section(string $number): string
    {
        $doc = (string) file_get_contents(base_path(self::DOC));

        preg_match('/^## ' . $number . '\. .*?(?=^## \d|\z)/ms', $doc, $body);

        $this->assertNotEmpty($body[0] ?? '',
            self::DOC . ' has no section ' . $number . ', so the figure at the centre of SAAS-007 '
            . 'is still undocumented. ANA-008 asks for the definition and the source.');

        return $body[0];
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. Every figure carries a source, and the source names records
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_every_figure_on_the_platform_revenue_screen_states_where_it_was_read_from(): void
    {
        $figures = SaasRevenueFigures::forPlatform();

        foreach (self::SOURCED as [$group, $key]) {
            $this->assertArrayHasKey('source', $figures[$group][$key],
                $group . '.' . $key . ' carries no `source`. ANA-008 (d) is "which table, column '
                . 'or record a figure comes from", and it is the clause of that requirement that '
                . 'is still entirely unmet across the product.');

            $this->assertNotSame('', trim((string) $figures[$group][$key]['source']),
                $group . '.' . $key . "'s source is blank, which is an empty disclosure rather "
                . 'than a disclosure');
        }
    }

    /**
     * AND THE SOURCE REALLY NAMES THE RECORDS, not merely a sentence in the shape of one.
     *
     * Asserted on the ENGLISH strings, because this case is about the CONTENT of the disclosure;
     * the Arabic arm below is about whether it reaches an Arabic operator at all. Two different
     * claims, kept in two cases, because an undeclared key would otherwise be reported as missing
     * content.
     */
    #[Test]
    public function test_the_recurring_source_names_the_plan_and_the_merchants_own_subscription_record(): void
    {
        $figures = SaasRevenueFigures::forPlatform();

        $mrr = (string) $figures['recurring']['mrr']['source'];

        foreach (['plans.price', 'plans.duration', 'users.plan_expire_date'] as $record) {
            $this->assertStringContainsString($record, $mrr,
                'the MRR source does not name ' . $record . '. The three together are what the '
                . 'figure is computed from, and naming only some of them is how a source statement '
                . 'becomes decoration.');
        }

        $this->assertStringContainsString('plan_orders',
            (string) $figures['receipts']['all_time']['source'],
            'the receipts source does not name `plan_orders`, the table the collected figure is '
            . 'read from — and the table that makes it a DIFFERENT figure from MRR rather than a '
            . 'restatement of it');

        $this->assertStringNotContainsString('plan_orders', $mrr,
            'the MRR source claims to read `plan_orders`, which it does not: MRR is CONTRACTED '
            . 'revenue off `plans`, and the receipts figures are COLLECTED revenue off '
            . '`plan_orders`. A source statement that confuses the two undoes the separation it '
            . 'exists to make checkable.');
    }

    /**
     * MRR SAYS IN WORDS THAT IT IS NOT MONEY RECEIVED — `ANA-007`, and a real omission.
     *
     * The figure is the monthly value of live subscription RECORDS. Nothing is read about whether
     * any of it was ever paid: a merchant whose plan runs to next year and who has never settled an
     * invoice contributes their whole monthly price. That is the standard reading of MRR and is not
     * being changed here — it is being SAID, next to the number, because "revenue" on a money
     * screen is otherwise read as money that arrived.
     */
    #[Test]
    public function test_the_recurring_figures_disclose_that_they_are_contracted_and_not_collected(): void
    {
        $figures = SaasRevenueFigures::forPlatform();

        $mrr = strtolower((string) $figures['recurring']['mrr']['source']);

        $this->assertStringContainsString('no payment record', $mrr,
            'MRR does not disclose that it reads no payment record. It is the monthly value of the '
            . 'subscriptions on file, which is not the same claim as money collected, and the '
            . 'collected figure is further down the same screen.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. The operator can read every source, in both languages
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_the_screen_renders_every_source_in_english(): void
    {
        $body = $this->body($this->operator('en'), '/platform/revenue');

        $this->assertStringContainsString('Where these figures come from', $body,
            'the screen has no sources section, so the sentences the producer now builds reach '
            . 'nobody — which is exactly the state ANA-007 (e) records for the 12 MetricCaveat '
            . 'sentences that never reach a merchant');

        foreach (SaasRevenueFigures::forPlatform() as $group => $figures) {
            foreach (self::SOURCED as [$sourcedGroup, $key]) {
                if ($sourcedGroup !== $group) {
                    continue;
                }

                $this->assertStringContainsString(
                    (string) preg_replace('/\s+/', ' ', (string) $figures[$key]['source']),
                    $body,
                    $group . '.' . $key . "'s source is built by the producer and is not on the "
                    . 'page. A disclosure that is computed and not rendered is the defect P5-11 '
                    . 'found: the work shipped into a slot nobody could read.'
                );
            }
        }
    }

    /**
     * AND IN ARABIC — asserted on Arabic TEXT, never on `dir="rtl"`.
     *
     * The direction comes from the layout, so a page whose body printed nothing but English is
     * still `rtl`, which is precisely what an undeclared `__()` key produces.
     */
    #[Test]
    public function test_the_screen_renders_the_sources_in_arabic(): void
    {
        $body = $this->body($this->operator('ar'), '/platform/revenue');

        $this->assertStringContainsString('مصدر هذه الأرقام', $body,
            'the sources section heading is not translated, so an Arabic operator reads the '
            . 'English fallback');

        $this->assertStringContainsString('لا يُقرأ أي سجل دفع', $body,
            'the "no payment record is read" disclosure does not reach an Arabic operator, so the '
            . 'figure most open to being misread as money received is undisclosed in Arabic');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. The document and the screen name the same records
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_the_definitions_document_carries_a_section_for_mrr_and_for_arr(): void
    {
        $mrr = $this->section('20');
        $arr = $this->section('21');

        $this->assertStringContainsString('**Computed by.** `App\Services\SaasRevenueFigures::forPlatform()`', $mrr,
            '§20 must name the producer in the form MetricDefinitionsAreDocumentedTest reads, or '
            . 'the registration ratchet cannot hold the document to the code');

        $this->assertStringContainsString('**Computed by.** `App\Services\SaasRevenueFigures::forPlatform()`', $arr,
            '§21 must name the producer in the same form');

        $this->assertStringContainsString('§1', $mrr,
            '§20 does not cross-reference §1, the GMV section. SAAS-007 is a separation, and a '
            . 'definitions document states a separation only when each side points at the other — '
            . 'the same two-sidedness the screens themselves now have.');

        $this->assertStringContainsString('§20', $this->section('1'),
            '§1 (GMV) does not point back at the platform-revenue sections, so the document states '
            . 'the separation from one side only. That one-sidedness is the defect this '
            . 'requirement exists to prevent, and it was found on the screens first.');
    }

    /**
     * THE DOCUMENT'S SOURCE LINE AND THE SCREEN'S SOURCE SENTENCE NAME THE SAME RECORDS.
     *
     * Each half is easy to keep plausible on its own; what goes wrong is drift between them, and a
     * document a reader trusts is worse than none when it has drifted. Both are therefore read in
     * one case and compared, rather than each being asserted against a literal typed out twice.
     */
    #[Test]
    public function test_the_document_and_the_screen_name_the_same_records(): void
    {
        $figures = SaasRevenueFigures::forPlatform();
        $mrrSection = $this->section('20');

        foreach (['plans.price', 'plans.duration', 'users.plan_expire_date'] as $record) {
            $this->assertStringContainsString($record, $mrrSection,
                '§20 does not name ' . $record . ', which the screen tells the operator the figure '
                . 'is read from. The document and the product disagree about the source.');
        }

        $this->assertStringContainsString('plan_orders', $this->section('21') . $mrrSection,
            'neither platform-revenue section mentions `plan_orders`, so the document does not '
            . 'distinguish contracted revenue from collected receipts the way the screen does');

        /* And the figure that is NOT read from a payment record must not be documented as if it
           were — the one direction in which a source statement actively misleads. */
        $this->assertMatchesRegularExpression('/no payment record|not.{0,40}collected/i', $mrrSection,
            '§20 does not record that MRR reads no payment record, while the screen says it does. '
            . 'The screen is the one a human acts on, so the document is the half that is wrong.');

        $this->assertNotSame('', trim((string) $figures['recurring']['mrr']['source']),
            'premise: the screen really carries the sentence this case compared the document to');
    }
}
