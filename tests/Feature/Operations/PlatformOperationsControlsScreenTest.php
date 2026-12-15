<?php

namespace Tests\Feature\Operations;

use App\Support\Operations\PlatformOperationsControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J42` / `OPS-003` — THE FIVE CONTROLS, ON THE OPERATOR'S SCREEN, SAYING WHICH ARE UNANSWERED.
 * =================================================================================================
 *
 * The owner's ruling asked for *"configurable thresholds, recipients, response targets, merchant
 * visibility and retention controls"*, and `D2` for *"configurable infrastructure and truthful
 * indicators"*. The reader and the configuration are the infrastructure; this is the indicator.
 *
 * WITHOUT IT THE CONFIGURATION IS INVISIBLE AND THEREFORE WORSE THAN ABSENT. An operator reading a
 * page of real figures has no way to learn that five controls exist, that none is set, or that
 * setting one changes nothing about who is told — and the one thing worse than an unanswered
 * question is an unanswered question nobody can see.
 *
 * IT STATES RETENTION AS "FOR EVER", WHICH IS THE ONE THAT WAS BEING DECIDED BY DEFAULT. Nothing
 * deletes an incident or its audit trail, so the answer today is *for ever*; before `J42` that was
 * true and unstated, which is the difference between a decision and an accident.
 *
 * `APP_DEBUG` IS OFF for the run, per `CLAUDE.md`: with it on, the debug bar adds its own badges to
 * every assertion over rendered HTML.
 */
final class PlatformOperationsControlsScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/platform/operations';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function screen(): string
    {
        $operator = $this->makePlatformAdmin();

        return $this->actingAs($operator->fresh())->get(self::URI)->assertStatus(200)->getContent();
    }

    /** THE SHIPPED STATE, NAMED CONTROL BY CONTROL: five questions, none answered. */
    public function test_the_screen_names_all_five_controls_as_not_configured(): void
    {
        $this->assertSame(
            [],
            PlatformOperationsControls::configuredControls(),
            'premise: a control is configured, so this is not the shipped state'
        );

        $html = $this->screen();

        $this->assertStringContainsString(__('Operational controls'), $html);

        foreach ([
            __('When a figure becomes an incident'),
            __('Who is told, and how'),
            __('What a severity commits the platform to'),
            __('What a merchant sees of a platform incident'),
            __('How long an incident and its trail are kept'),
        ] as $label) {
            $this->assertStringContainsString(
                $label,
                $html,
                "the [{$label}] control is not named on the operator's screen, so an operator cannot "
                . 'see that the question exists'
            );
        }

        $this->assertStringContainsString(
            __('Not set. Nothing is judged against a value, because no value has been approved.'),
            $html
        );

        $this->assertStringContainsString(
            __('Nobody. No recipient and no channel are approved, and nothing is built to deliver to one.'),
            $html
        );

        $this->assertStringContainsString(
            __('Nothing. No severity carries a response commitment.'),
            $html
        );

        $this->assertStringContainsString(
            __('Nothing. A platform incident is visible to the operator only.'),
            $html
        );

        $this->assertStringContainsString(
            __('For ever. Nothing removes an incident or its trail, which is why this is stated rather than left to be discovered.'),
            $html
        );
    }

    /**
     * AND A CONFIGURED CONTROL IS SHOWN AS CONFIGURED — the other direction.
     *
     * Without this, every sentence above is satisfied by a card that prints the same five
     * "not set" lines whatever the configuration, which is failure mode 1 in the project skill's
     * list: a surface that cannot tell the two readings apart.
     */
    public function test_a_configured_control_is_shown_as_configured(): void
    {
        config([
            'platform_operations.thresholds' => ['queue_depth' => 500.0],
            'platform_operations.retention' => ['incidents' => 365, 'incident_events' => null],
        ]);

        $html = $this->screen();

        $this->assertStringNotContainsString(
            __('Not set. Nothing is judged against a value, because no value has been approved.'),
            $html,
            'a threshold is configured and the screen still says none is'
        );

        $this->assertStringContainsString('queue_depth', $html, 'the configured figure is not named');
        $this->assertStringContainsString('500', $html, 'the configured threshold is not shown');

        $this->assertStringNotContainsString(
            __('For ever. Nothing removes an incident or its trail, which is why this is stated rather than left to be discovered.'),
            $html,
            'a retention period is configured and the screen still says things are kept for ever'
        );

        $this->assertStringContainsString('365', $html, 'the configured retention period is not shown');
    }

    /**
     * AND THE ARABIC PAGE SAYS IT IN ARABIC.
     *
     * Compared between the locales rather than checked for `__()` in the source: `__()` falls back
     * to its KEY, so a missing Arabic entry renders correctly-written English on the Arabic page
     * while every source-level check passes. These five sentences are the ones an operator reads to
     * learn that nothing alerts anybody, which is exactly the claim that must not be English-only.
     */
    public function test_the_control_sentences_are_translated(): void
    {
        $operator = $this->makePlatformAdmin()->fresh();

        /*
         * THE LOCALE IS SET THE WAY THE PRODUCT SETS IT, AND `App::setLocale()` DOES NOT WORK HERE.
         *
         * Measured: the first version of this case called `App::setLocale('ar')` before the request
         * and the page still came back `lang="en" dir="ltr"`. `App\Http\Middleware\SetLocate`
         * runs on every panel request and re-reads the language from `Session::get('LANGUAGE')`
         * first, so a locale set in the test body is overwritten before any view renders. That is
         * the same class of mistake as asserting on a guard a middleware has already answered: the
         * test was configuring something the request does not read.
         *
         * `withSession(['LANGUAGE' => 'ar'])` is what the panel's own language switcher writes, so
         * this drives the real path.
         */
        $en = $this->actingAs($operator)->withSession(['LANGUAGE' => 'en'])
            ->get(self::URI)->assertStatus(200)->getContent();

        $ar = $this->actingAs($operator)->withSession(['LANGUAGE' => 'ar'])
            ->get(self::URI)->assertStatus(200)->getContent();

        /*
         * THE PREMISE IS ARABIC SCRIPT ON THE PAGE, AND IT IS NOT `dir="rtl"` — which the first
         * version of this case asserted and which was the wrong question. Measured:
         * `layouts/app.blade.php` renders `dir` from `$setting['SITE_RTL']`, a STORE SETTING, not
         * from the locale, so an Arabic page with that setting off is `dir="ltr"` and correct. A
         * premise keyed on it would have failed against a working translation.
         */
        $this->assertMatchesRegularExpression(
            '~\p{Arabic}~u',
            $ar,
            'premise: the Arabic request rendered no Arabic script at all, so the locale never '
            . 'changed and the comparisons below are between two identical pages'
        );

        /*
         * THE LITERAL AND NEVER `__()` AT ASSERTION TIME, and the first version of this case got it
         * wrong in a way worth recording: `__()` in the test BODY resolves under whatever locale the
         * last request left behind, so after the Arabic request it returned the ARABIC string and
         * the case asserted the Arabic sentence was on the ENGLISH page. The English key IS the
         * English sentence here (`en.json` maps each key to itself), so the literal is both the key
         * and the expected English text, and it cannot be moved by a leaked locale.
         */
        foreach ([
            'Operational controls',
            'When a figure becomes an incident',
            'Not set. Nothing is judged against a value, because no value has been approved.',
            'Nobody. No recipient and no channel are approved, and nothing is built to deliver to one.',
            'For ever. Nothing removes an incident or its trail, which is why this is stated rather than left to be discovered.',
        ] as $english) {
            $this->assertStringContainsString(
                $english,
                $en,
                "premise: the English page does not carry [{$english}]"
            );

            $this->assertStringNotContainsString(
                $english,
                $ar,
                "the Arabic page renders the ENGLISH sentence [{$english}], so `__()` fell back to "
                . 'its key and an Arabic-reading operator is told in English that nothing alerts '
                . 'anybody'
            );
        }

    }

    /**
     * AND THE SCREEN NEVER CLAIMS SOMETHING IS SENT, however much is configured.
     *
     * `D2`: *"Keep outbound delivery disabled until approved configuration exists."* The dangerous
     * direction is a card that, on seeing a recipient, reports the platform as alerting.
     */
    public function test_the_screen_never_claims_an_alert_is_sent(): void
    {
        config([
            'platform_operations.recipients' => ['ops@example.com'],
            'platform_operations.delivery_channel' => 'email',
            'platform_operations.thresholds' => ['disk_used_percent' => 90.0],
            'platform_operations.response_targets' => ['critical' => 15],
            'platform_operations.merchant_visibility' => PlatformOperationsControls::VISIBILITY_BANNER,
        ]);

        $html = $this->screen();

        $this->assertStringContainsString('ops@example.com', $html, 'premise: the recipient is not on the page at all');

        $this->assertStringContainsString(
            __('Nothing is delivered to them: no sender is built, so a crossing is visible here and nobody is told.'),
            $html,
            'with every control configured the screen stopped saying that nothing is delivered. '
            . 'Nothing is: there is no transport, `deliveryIsWired()` is false and '
            . '`isAlertingConfigured()` is false.'
        );

        $this->assertStringContainsString(
            'sends an alert',
            $html,
            'the page-level notice stopped saying that nothing sends an alert'
        );
    }
}
