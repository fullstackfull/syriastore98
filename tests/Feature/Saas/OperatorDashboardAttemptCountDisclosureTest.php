<?php

namespace Tests\Feature\Saas;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `Total Plan Orders` KEEPS ITS FIGURE, AND THE SENTENCE BESIDE IT NOW STATES THE APPROVED RULE.
 * =================================================================================================
 *
 * **AMENDED 2026-11-29 BY OWNER DECISION `J48`, "Approve Mirror F257".** This file was written for
 * `GAP-231`, whose asymmetry was its whole subject: the two RANKINGS had been given a settled
 * predicate while this COUNT was deliberately left unfiltered, and the disclosure existed to say
 * which was which. `J48` overrules the narrowing, so the asymmetry is gone and the sentence had to
 * change with it.
 *
 * WHAT DID NOT CHANGE, AND IT IS THE HALF THIS FILE WAS RIGHT ABOUT. `Total Plan Orders` is
 * `PlanOrder::count()`, every attempt included, and that is a DEFENSIBLE operational number: "how
 * many purchase attempts exist" is a real question an operator asks, and it is the only card that
 * can answer it. `GAP-231`'s own reasoning for leaving it alone — *"adding a predicate would have
 * silently redefined a figure the owner reads, to answer a question nobody asked"* — is the
 * reasoning `J48` has now applied to the two cards beside it. The figure was right and the SILENCE
 * was wrong; that remains the finding, and `test_the_count_still_includes_unpaid_attempts` below is
 * unchanged.
 *
 * WHAT THE SENTENCE NOW CLAIMS. All three cards count every purchase attempt whatever its payment
 * status, because `F257` excludes only CANCELLED orders and a plan purchase has no cancelled state
 * (measured — `App\Support\Operator\OperatorPlanRankings` carries the derivation and
 * `OperatorRankingsMirrorF257Test` the tripwire). The words `actually paid for` and
 * `whose order can be found` are gone from `CLAIMS` because the first is now FALSE and the second
 * moved into a figure: the redemptions excluded for naming no existing order are printed as a
 * COUNT in a second paragraph, which `OperatorRankingsMirrorF257Test` asserts in both languages.
 * That is `J48`'s third sentence — *"Disclose excluded orphan records clearly rather than silently
 * dropping them"* — and a sentence saying an exclusion happens is not the same as a number saying
 * how much of it happened.
 *
 * NOT A `:hint` ON A CARD, and the reason is mechanical: `<x-dashboard-card>` has no hint slot, and
 * `DashboardCardIconLinkHasANameTest` asserts this dashboard renders EXACTLY SIX of them, so a
 * disclosure can be neither a prop nor a seventh card. A standalone `ss-stat__hint` beside the row
 * is the shape the analytics screens already use for a disclosure belonging to a group rather than
 * to one tile — and it is invisible to `StatHintIsVisibleTest` by construction, which counts
 * `:hint=` on `x-ss.stat`, so it moves no ratchet.
 */
final class OperatorDashboardAttemptCountDisclosureTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The claims the sentence has to make, as words that can only come from it.
     *
     * REPLACED BY `J48`. `actually paid for` was the settled rule and is now false; the matchable-
     * order claim became the orphan COUNT in the paragraph below the sentence, asserted by
     * `OperatorRankingsMirrorF257Test` rather than restated here, so the two cannot disagree about
     * which exclusion the screen makes.
     */
    private const CLAIMS = [
        'every purchase attempt',          // all three cards count attempts, not receipts
        'whatever its payment status',     // so none of the three is narrowed by settlement
        'has no cancelled state',          // why F257's one exclusion has nothing to exclude here
    ];

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin();
        $this->makeStore($this->operator, ['default_language' => 'en']);
        (new User)->flushCache();
        Cache::forget('admin_details');
    }

    private function dashboard(?string $language = null): string
    {
        if ($language !== null) {
            $this->operator->language = $language;
            $this->operator->save();
            (new User)->flushCache();
        }

        $response = $this->actingAs(User::find($this->operator->id))->get('/dashboard');

        $response->assertOk();

        return (string) $response->getContent();
    }

    #[Test]
    public function test_the_disclosure_states_all_three_of_its_claims_in_english(): void
    {
        $body = $this->dashboard('en');

        foreach (self::CLAIMS as $claim) {
            $this->assertStringContainsString($claim, $body,
                'the operator dashboard no longer discloses "' . $claim . '", so a reader cannot '
                . 'tell which of the three cards counts attempts and which count payments.');
        }
    }

    /**
     * AND IN ARABIC, because `__()` returns its key: an undeclared sentence renders correctly in
     * English by accident and IN ENGLISH on the Arabic page, and no "is it non-empty" check can
     * tell those apart.
     */
    #[Test]
    public function test_the_disclosure_renders_in_arabic(): void
    {
        $body = $this->dashboard('ar');

        $this->assertStringContainsString('كل محاولة شراء', $body,
            'the disclosure rendered in English on the Arabic dashboard, so its key is undeclared '
            . 'in ar.json.');

        $this->assertStringNotContainsString('every purchase attempt', $body);
    }

    /** It is a visible hint, not a `title` attribute or a screen-reader-only aside. */
    #[Test]
    public function test_the_disclosure_is_a_visible_design_system_hint(): void
    {
        $body = $this->dashboard('en');

        $this->assertMatchesRegularExpression(
            '/<p[^>]*class="[^"]*\bss-stat__hint\b[^"]*"[^>]*>\s*[^<]*every purchase attempt/s',
            $body,
            'the disclosure is not rendered as a visible ss-stat__hint paragraph, so it is either '
            . 'invisible or it is not carrying the design system\'s hint styling.'
        );

        /* AND NOT SCREEN-READER-ONLY. `ss-visually-hidden` on this paragraph would satisfy the
           regex above while hiding the sentence from the operator reading the cards. */
        $this->assertDoesNotMatchRegularExpression(
            '/<p[^>]*class="[^"]*\bss-visually-hidden\b[^"]*"[^>]*>\s*[^<]*every purchase attempt/s',
            $body,
            'the disclosure is visually hidden, so the reader who needs it cannot see it.'
        );
    }

    /**
     * THE FIGURE ITSELF IS UNCHANGED — the half of this fix that is a decision not to act.
     * Every plan order counts, settled or not, so the disclosure describes the card rather than
     * excusing it.
     */
    #[Test]
    public function test_the_count_still_includes_unpaid_attempts(): void
    {
        $plan = \App\Models\Plan::create([
            'name' => 'P-' . $this->uniqueFixtureRef(),
            'price' => 49, 'duration' => 'Month', 'themes' => '[]', 'storage_limit' => '100',
        ]);

        foreach (['succeeded', 'pending', 'failed'] as $status) {
            \App\Models\PlanOrder::create([
                'order_id' => 'PO-' . $this->uniqueFixtureRef(),
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'price' => 49,
                'price_currency' => 'USD',
                'txn_id' => 'TX-' . $this->uniqueFixtureRef(),
                'user_id' => $this->operator->id,
                'store_id' => $this->operator->current_store,
                'payment_status' => $status,
            ]);
        }

        $this->assertSame(3, \App\Models\PlanOrder::total_orders(),
            'Total Plan Orders was given a settled predicate. That was deliberately NOT done: the '
            . 'attempt count is the only card that can answer "how many attempts exist", and '
            . 'changing it silently redefines a figure the owner reads. If it should be filtered, '
            . 'that is an owner decision, not a defect fix.');
    }
}
