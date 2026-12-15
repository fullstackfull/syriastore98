<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingRecoveryCandidate;
use App\Models\Setting;
use App\Services\Marketing\RecoveryNudgeReleaser;
use App\Support\Marketing\AutomationPolicy;
use App\Support\Marketing\RecoveryCandidates;
use App\Support\Marketing\RecoveryRelease;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-007` — THE MERCHANT'S CONTROLS OVER AUTOMATIC FOLLOW-UP.
 * =================================================================================================
 *
 * The rules a merchant can set, the door they go through, and the words the screen says about them.
 * {@see RecoveryReleaseSendTest} asserts what the sweep DOES with these values; this file asserts
 * that a merchant can set them, that nobody else can, and that the screen tells the truth about
 * what is switched on.
 *
 * THE DOOR IS THE EXISTING ONE AND IS RE-ASSERTED RATHER THAN ASSUMED. `RecoveryQueueController`
 * already gates this surface on `Abandon Cart` with the operator limb first, and the age form is
 * tested there -- but a NEW write action on a screen is a new door, and "the other action on the
 * same controller is guarded" is precisely the reasoning that leaves one handler open.
 *
 * AND EVERY REFUSAL HAS A POSITIVE CONTROL. The project skill's trap 1: a 302 from a gate and a 302
 * from a handler that found nothing are the same status and opposite facts, so each refusal case is
 * paired with the same request succeeding for a principal who should be admitted -- and the refusal
 * is additionally checked to have written NOTHING.
 */
final class RecoveryAutomationControlsTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/recovery-queue';

    private const POST = '/recovery-queue/automation';

    private const PERMISSION = 'Abandon Cart';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('marketing_recovery_candidates');
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    /** @return array<string, mixed> a complete, valid payload */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'release_' . RecoveryCandidates::KIND_BASKET => '1',
            'min_interval_hours' => '48',
            'daily_cap' => '10',
            'quiet_from' => '22',
            'quiet_until' => '8',
        ], $overrides);
    }

    private function stored(int $storeId, string $name): ?string
    {
        $value = Setting::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('name', $name)
            ->value('value');

        return $value === null ? null : (string) $value;
    }

    // =============================================================================================
    // The form
    // =============================================================================================

    public function test_the_screen_offers_the_controls(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('Automatic follow-up'), false);
        $response->assertSee(__('What to follow up automatically'), false);
        $response->assertSee(route('recovery-queue.automation'), false);
        $response->assertSee('name="min_interval_hours"', false);
        $response->assertSee('name="daily_cap"', false);
        $response->assertSee('name="quiet_from"', false);
    }

    public function test_the_form_shows_what_the_merchant_already_set(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($this->merchantOn($store, $merchant))->post(self::POST, $this->payload([
            'min_interval_hours' => '96',
            'daily_cap' => '7',
        ]));

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee('value="96"', false);
        $response->assertSee('value="7"', false);
        $response->assertSee(__('Automatic follow-up is on'), false);
    }

    public function test_the_screen_reports_a_platform_floor_that_overrides_the_stores_own_limit(): void
    {
        config(['marketing.nudge_min_interval_seconds' => 30 * 24 * 3600]);

        [$merchant, $store] = $this->makeTenant();

        $this->actingAs($this->merchantOn($store, $merchant))
            ->post(self::POST, $this->payload(['min_interval_hours' => '2']));

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee(
            __('Your limit of :mine hours is raised to :used hours by a platform-wide minimum.', ['mine' => '2', 'used' => '720']),
            false
        );
    }

    // =============================================================================================
    // Saving
    // =============================================================================================

    public function test_a_merchant_switches_automation_on_and_the_sweep_reads_it(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(self::POST, $this->payload());

        $response->assertRedirect(route('recovery-queue.index'));
        $this->assertFalse($this->refused($response));

        $policy = AutomationPolicy::forStore((int) $store->id);

        $this->assertTrue($policy->releasesAnything());
        $this->assertTrue($policy->isEnabledFor(RecoveryCandidates::KIND_BASKET));
        $this->assertFalse($policy->isEnabledFor(RecoveryCandidates::KIND_PAYMENT));
        $this->assertSame(48, $policy->minIntervalHours);
        $this->assertSame(10, $policy->dailyCap);
        $this->assertSame(22, $policy->quietFromHour);
        $this->assertSame(8, $policy->quietUntilHour);
        $this->assertNotNull($policy->activatedAt);

        /* AND THE ENTRY POINT THE SCHEDULER USES NOW LISTS THIS STORE, which is the end-to-end link. */
        $this->assertContains((int) $store->id, AutomationPolicy::enabledStoreIds());
    }

    public function test_switching_it_off_leaves_the_activation_stamp_where_it_was(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        $this->actingAs($merchant)->post(self::POST, $this->payload());
        $stamp = $this->stored((int) $store->id, AutomationPolicy::SETTING_ACTIVATED_AT);

        $this->assertNotNull($stamp);

        $this->actingAs($merchant)->post(self::POST, $this->payload([
            'release_' . RecoveryCandidates::KIND_BASKET => '0',
        ]));

        $this->assertFalse(AutomationPolicy::forStore((int) $store->id)->releasesAnything());
        $this->assertSame($stamp, $this->stored((int) $store->id, AutomationPolicy::SETTING_ACTIVATED_AT),
            'switching off moved or cleared the activation stamp, so switching on again would chase the old backlog');
    }

    public function test_quiet_hours_may_be_cleared(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        $this->actingAs($merchant)->post(self::POST, $this->payload());
        $this->assertSame(22, AutomationPolicy::forStore((int) $store->id)->quietFromHour);

        $this->actingAs($merchant)->post(self::POST, $this->payload(['quiet_from' => '', 'quiet_until' => '']));

        $policy = AutomationPolicy::forStore((int) $store->id);

        $this->assertNull($policy->quietFromHour);
        $this->assertNull($policy->quietUntilHour);
        $this->assertTrue($policy->sendableAt(CarbonImmutable::parse('2026-06-10 03:00:00')),
            'a cleared quiet window still holds messages back, so clearing it does nothing');
    }

    // =============================================================================================
    // Validation — and nothing is saved when anything is refused
    // =============================================================================================

    public static function badPayloads(): array
    {
        return [
            'one quiet bound only' => [['quiet_from' => '22', 'quiet_until' => '']],
            'the other quiet bound only' => [['quiet_from' => '', 'quiet_until' => '8']],
            'equal quiet bounds' => [['quiet_from' => '22', 'quiet_until' => '22']],
            'an hour out of range' => [['quiet_from' => '24', 'quiet_until' => '8']],
            'a zero cadence' => [['min_interval_hours' => '0']],
            'a cadence beyond a year' => [['min_interval_hours' => '9000']],
            'a zero cap' => [['daily_cap' => '0']],
            'an absurd cap' => [['daily_cap' => '100000']],
            'a missing cadence' => [['min_interval_hours' => '']],
            'a missing cap' => [['daily_cap' => '']],
        ];
    }

    /**
     * @dataProvider badPayloads
     */
    public function test_a_refused_payload_changes_nothing_at_all(array $overrides): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        /* A known-good policy first, so "nothing changed" is a real comparison and not an absence. */
        $this->actingAs($merchant)->post(self::POST, $this->payload());

        $before = AutomationPolicy::forStore((int) $store->id);

        $response = $this->actingAs($merchant)->post(self::POST, $this->payload($overrides));

        $this->assertTrue($this->refused($response), 'the payload was accepted');

        $after = AutomationPolicy::forStore((int) $store->id);

        $this->assertSame($before->minIntervalHours, $after->minIntervalHours);
        $this->assertSame($before->dailyCap, $after->dailyCap);
        $this->assertSame($before->quietFromHour, $after->quietFromHour);
        $this->assertSame($before->quietUntilHour, $after->quietUntilHour);
        $this->assertSame($before->enabled, $after->enabled);
    }

    /**
     * THE POSITIVE CONTROL FOR EVERY CASE ABOVE. Without it they all pass against a handler that
     * refuses everything, which is the project skill's trap 1 in its simplest form.
     */
    public function test_the_same_shape_of_payload_is_accepted_when_it_is_valid(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))
            ->post(self::POST, $this->payload(['quiet_from' => '23', 'quiet_until' => '7']));

        $this->assertFalse($this->refused($response));
        $this->assertSame(23, AutomationPolicy::forStore((int) $store->id)->quietFromHour);
    }

    // =============================================================================================
    // The door
    // =============================================================================================

    public function test_a_signed_out_visitor_cannot_set_the_rules(): void
    {
        [, $store] = $this->makeTenant();

        $response = $this->post(self::POST, $this->payload());

        $this->assertTrue($response->isRedirect());
        $this->assertNull($this->stored((int) $store->id, AutomationPolicy::SETTING_MIN_INTERVAL_HOURS));
    }

    public function test_a_staff_member_without_the_permission_cannot_set_the_rules(): void
    {
        [$owner, $store] = $this->makeTenant();
        $staff = $this->makeMerchant(['type' => 'staff', 'created_by' => $owner->id]);
        $staff->current_store = $store->id;
        $staff->save();

        $response = $this->actingAs($staff->fresh())->post(self::POST, $this->payload());

        $this->assertTrue($this->refused($response));
        $this->assertNull($this->stored((int) $store->id, AutomationPolicy::SETTING_MIN_INTERVAL_HOURS));

        /*
         * THE CONTROL, AND IT IS WHAT MAKES THE REFUSAL MEAN ANYTHING. Granting the one permission
         * to the same principal on the same store admits them, so the 302 above was the gate and
         * not a missing store, a missing route or a validation error.
         */
        $granted = $this->grantMerchantGlobalRole($staff->fresh(), [self::PERMISSION]);
        $granted->current_store = $store->id;
        $granted->save();

        $allowed = $this->actingAs($granted->fresh())->post(self::POST, $this->payload());

        $this->assertFalse($this->refused($allowed));
        $this->assertSame('48', $this->stored((int) $store->id, AutomationPolicy::SETTING_MIN_INTERVAL_HOURS));
    }

    public function test_one_merchant_cannot_set_another_stores_rules(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        /*
         * THE STORE IS NEVER TAKEN FROM THE REQUEST, so naming another store in the payload must
         * change nothing about that store. CLAUDE.md: a tenant predicate built from caller-supplied
         * input is not a tenant check, and this has produced four separate defects here.
         */
        $this->actingAs($this->merchantOn($storeA, $merchantA))
            ->post(self::POST, $this->payload(['store_id' => $storeB->id]));

        $this->assertSame('48', $this->stored((int) $storeA->id, AutomationPolicy::SETTING_MIN_INTERVAL_HOURS));
        $this->assertNull($this->stored((int) $storeB->id, AutomationPolicy::SETTING_MIN_INTERVAL_HOURS));
        $this->assertFalse(AutomationPolicy::forStore((int) $storeB->id)->releasesAnything());
    }

    public function test_an_operator_who_has_selected_no_store_is_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator = $this->grantOperatorGlobalRole($operator, [self::PERMISSION]);
        $operator->current_store = null;
        $operator->save();

        $response = $this->actingAs($operator->fresh())->post(self::POST, $this->payload());

        $this->assertTrue($this->refused($response));
    }

    // =============================================================================================
    // The words on the page
    // =============================================================================================

    public function test_a_held_row_says_the_new_reasons_in_words(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        $this->actingAs($merchant)->post(self::POST, $this->payload());

        $row = new MarketingRecoveryCandidate();
        $row->store_id = (int) $store->id;
        $row->kind = RecoveryCandidates::KIND_BASKET;
        $row->subject_type = 'cart';
        $row->subject_id = 4242;
        $row->customer_id = null;
        $row->detected_at = now()->subHour();
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = RecoveryNudgeReleaser::HELD_THROTTLED;
        $row->save();

        $response = $this->actingAs($merchant)->get(self::URI);

        $response->assertOk();

        /*
         * INSIDE THE TABLE BODY, for the reason the sibling file records: a page-wide `assertSee`
         * was satisfied by the card at the top of the page while the row's own reason had been
         * mutated away.
         */
        $body = $response->getContent();
        $start = strpos($body, '<tbody>');
        $end = strpos($body, '</tbody>');

        $this->assertNotFalse($start, 'the queue table has no body, so the assertion below is vacuous');

        $rows = substr($body, $start, $end - $start);

        $this->assertStringContainsString(__('This shopper was messaged recently'), $rows);
    }

    public function test_the_permanent_reason_is_named_as_permanent(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        $this->actingAs($merchant)->post(self::POST, $this->payload());

        $row = new MarketingRecoveryCandidate();
        $row->store_id = (int) $store->id;
        $row->kind = RecoveryCandidates::KIND_BASKET;
        $row->subject_type = 'cart';
        $row->subject_id = 4343;
        $row->customer_id = null;
        $row->detected_at = now()->subYear();
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = RecoveryRelease::VERDICT_BEFORE_ACTIVATION;
        $row->save();

        $response = $this->actingAs($merchant)->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('First seen before automatic follow-up started, so it is never sent'), false);
    }

    public function test_the_controls_are_translated(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        /*
         * `withSession(['LANGUAGE' => 'ar'])` DRIVES THE REAL PATH. `App::setLocale()` in a test
         * body does not work here: `SetLocate` re-reads the language from the session on every panel
         * request, so a locale set beforehand is overwritten before any view renders. The sibling
         * file records the same measurement.
         */
        $en = $this->actingAs($merchant)->withSession(['LANGUAGE' => 'en'])
            ->get(self::URI)->assertOk()->getContent();

        $ar = $this->actingAs($merchant)->withSession(['LANGUAGE' => 'ar'])
            ->get(self::URI)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~\p{Arabic}~u', $ar,
            'premise: the Arabic request rendered no Arabic script, so the comparison below is between two identical pages');

        /*
         * THE LITERAL, NEVER `__()` AT ASSERTION TIME: `__()` in a test body resolves under whatever
         * locale the last request left behind, so after the Arabic request it would return the
         * Arabic string and this would assert the Arabic sentence is on the English page.
         */
        $english = 'Choose what your store follows up on its own, and the limits it must stay inside.';

        $this->assertStringContainsString($english, $en, 'premise: the English page does not carry the sentence');
        $this->assertStringNotContainsString($english, $ar,
            'the Arabic page renders the ENGLISH sentence, so `__()` fell back to its key');
    }
}
