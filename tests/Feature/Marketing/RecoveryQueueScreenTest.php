<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingRecoveryCandidate;
use App\Models\Setting;
use App\Support\Marketing\RecoveryCandidates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * MKT-007 — THE QUEUE SCREEN: who may read it, whose rows it shows, and what it promises.
 *
 * THE PROMISE IS THE PART WORTH TESTING. A screen that lists recoverable baskets reads as "these
 * have been chased" unless it says otherwise, and a merchant who believed that would stop chasing
 * them by hand. So the screen is asserted to state, in words, that nothing is sent automatically —
 * and to offer no control that could send.
 *
 * `Abandon Cart` IS THE GATE, reused from the existing one-click recovery rather than invented: the
 * same people, the same activity, seen as a list. A new permission name would be worse than reusing
 * this one, because a name absent from `Utility::addNewData()` cannot exist as a row and evaluates
 * false for everybody, the tenant owner included.
 */
final class RecoveryQueueScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const URI = '/recovery-queue';

    private const POST = '/recovery-queue/ages';

    private const PERMISSION = 'Abandon Cart';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function refused($response): bool
    {
        return $response->status() === 403 || ($response->isRedirect() && session()->has('error'));
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    private function candidate($store, string $kind = RecoveryCandidates::KIND_BASKET, int $subjectId = 7): MarketingRecoveryCandidate
    {
        $row = new MarketingRecoveryCandidate();
        $row->store_id = $store->id;
        $row->kind = $kind;
        $row->subject_type = RecoveryCandidates::KINDS[$kind]['subject_type'];
        $row->subject_id = $subjectId;
        $row->customer_id = null;
        $row->detected_at = now()->subDay();
        $row->send_state = MarketingRecoveryCandidate::STATE_HELD;
        $row->held_reason = MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        $row->save();

        return $row;
    }

    private function stored(int $storeId, string $name): ?string
    {
        $value = Setting::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('name', $name)
            ->value('value');

        return $value === null ? null : (string) $value;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The promise
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_screen_says_nothing_is_sent_automatically(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->candidate($store);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('Nothing is sent automatically'), false);

        /*
         * `MKT-007` RELEASE — THE SENTENCE CHANGED AND THE CLAIM DID NOT, which is why this
         * assertion is updated rather than dropped.
         *
         * It read *"Consent enforcement is off, so no promotional message may be sent
         * automatically."* -- a statement about a PLATFORM config, which was the only reason
         * nothing was ever sent while there was no sender. There is one now, per store, so for
         * THIS store the true reason is that its merchant has not switched it on; printing the
         * platform sentence here would tell a merchant that no store can ever send, which is no
         * longer true and is exactly the kind of stale reassurance this screen exists to avoid.
         * What is asserted is unchanged: the heading says nothing is sent, and the line beneath it
         * says WHY, for this store.
         */
        $response->assertSee(
            __('Automatic follow-up is switched off for this store, so nothing below is messaged. You can still follow up on any basket yourself.'),
            false
        );
    }

    /**
     * `D1` / `GAP-226` — THE SCREEN SAYS WHETHER AN ACTIVATION POINT HAS BEEN APPROVED.
     *
     * *"Release only eligible candidates detected after the approved activation point."* With none
     * approved — the shipped state — a merchant reading a queue has no way to learn that nothing
     * below can ever be sent automatically, and would reasonably read the list as a backlog waiting
     * for a switch. The sentence is the truthful indicator the owner's `D2` asks for, applied here.
     */
    public function test_the_screen_says_no_activation_point_is_approved(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->candidate($store);

        $this->assertNull(
            config('marketing_consent.recovery_activation_at'),
            'premise: an activation point is configured, so this case is measuring the wrong branch'
        );

        /*
         * `MKT-007` RELEASE — AND THE STORE HAS NOT SWITCHED AUTOMATION ON, which is now the second
         * half of this branch's premise. A store that HAS switched it on carries its own activation
         * stamp and would take the other branch with no platform config at all, so without this
         * assertion the case would silently stop measuring what it names.
         */
        $this->assertNull(
            \App\Support\Marketing\AutomationPolicy::forStore((int) $store->id)->activatedAt,
            'premise: this store has an activation stamp, so the no-start-date branch is not the one under test'
        );

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('Automatic follow-up has no start date yet, so nothing below can be sent. It starts from the moment you switch it on, and never reaches back before then.'), false);
    }

    /**
     * AND WITH ONE APPROVED IT NAMES IT, AND COUNTS WHAT IT PERMANENTLY EXCLUDES.
     *
     * THE COUNT IS THE LOAD-BEARING HALF. `D1` forbids retrospective bulk sending, so the rows
     * detected before the approval can never go out — and a merchant who is not told will keep
     * waiting for them. Two rows the wrong side of the line and one the right side, so a count that
     * read the whole queue would answer 3 and a count that read nothing would answer 0; neither can
     * be mistaken for 2.
     *
     * AND THE OTHER BRANCH's SENTENCE MUST BE GONE, asserted explicitly: a page that printed both
     * would be telling a merchant that nothing is approved and naming the approval in the same
     * paragraph.
     */
    public function test_the_screen_names_the_activation_point_and_counts_what_it_excludes(): void
    {
        [$merchant, $store] = $this->makeTenant();

        config(['marketing_consent.recovery_activation_at' => '2026-06-15 11:22:33']);

        $this->candidate($store, RecoveryCandidates::KIND_BASKET, 101)
            ->forceFill(['detected_at' => '2026-01-01 00:00:00'])->save();
        $this->candidate($store, RecoveryCandidates::KIND_PAYMENT, 102)
            ->forceFill(['detected_at' => '2026-02-02 00:00:00'])->save();
        $this->candidate($store, RecoveryCandidates::KIND_BASKET, 103)
            ->forceFill(['detected_at' => '2026-11-30 09:00:00'])->save();

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();

        /*
         * THE DATE IS SPELLED OUT RATHER THAN COMPUTED FROM THE CODE UNDER TEST. Re-deriving it
         * with `toDayDateTimeString()` here would assert the view agrees with itself: a mutation
         * changing the format would change both sides and be invisible. The literal is the format
         * the merchant reads, and it is the same one the `First seen` column on this screen already
         * uses, so the two dates on the page cannot be in different styles.
         */
        $response->assertSee(
            __('Automatic follow-up applies only to items first seen after :date.', ['date' => 'Mon, Jun 15, 2026 11:22 AM']),
            false
        );

        $response->assertSee(
            __('Of the items below, :count were first seen before then and will never be followed up automatically. You can still follow them up yourself.', ['count' => '2']),
            false
        );

        $response->assertDontSee(
            __('Automatic follow-up has no start date yet, so nothing below can be sent. It starts from the moment you switch it on, and never reaches back before then.'),
            false
        );
    }

    /**
     * AND ANOTHER STORE'S PRE-ACTIVATION ROWS ARE NOT IN THIS MERCHANT'S COUNT.
     *
     * The count is a figure on a merchant's own screen and `MarketingRecoveryCandidate` is absent
     * from `config/tenancy.php`'s `scoped_models`, so no global scope supplies the predicate for
     * any principal: a reader that forgot it would show one merchant another's numbers, and with
     * one store in the fixture nothing would say so.
     */
    public function test_another_stores_pre_activation_rows_are_not_counted(): void
    {
        [$merchant, $store] = $this->makeTenant();
        [, $otherStore] = $this->makeTenant();

        config(['marketing_consent.recovery_activation_at' => '2026-06-15 11:22:33']);

        $this->candidate($store, RecoveryCandidates::KIND_BASKET, 201)
            ->forceFill(['detected_at' => '2026-01-01 00:00:00'])->save();

        foreach ([301, 302, 303] as $subjectId) {
            $this->candidate($otherStore, RecoveryCandidates::KIND_BASKET, $subjectId)
                ->forceFill(['detected_at' => '2026-01-01 00:00:00'])->save();
        }

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();

        $response->assertSee(
            __('Of the items below, :count were first seen before then and will never be followed up automatically. You can still follow them up yourself.', ['count' => '1']),
            false
        );

        $response->assertDontSee(
            __('Of the items below, :count were first seen before then and will never be followed up automatically. You can still follow them up yourself.', ['count' => '4']),
            false
        );
    }

    /**
     * AND THE ARABIC PAGE SAYS IT IN ARABIC.
     *
     * COMPARED BETWEEN THE TWO LOCALES AND NOT CHECKED FOR `__()` IN THE SOURCE, for the reason
     * `EmptyStateTest` records: `__()` falls back to its KEY, so a missing Arabic entry renders
     * correctly-written English on the Arabic page and every source-level check still passes. That
     * is the one bilingual failure a source census structurally cannot see.
     */
    public function test_the_activation_sentence_is_translated(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->candidate($store);
        $merchant = $this->merchantOn($store, $merchant);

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
        $en = $this->actingAs($merchant)->withSession(['LANGUAGE' => 'en'])
            ->get(self::URI)->assertOk()->getContent();

        $ar = $this->actingAs($merchant)->withSession(['LANGUAGE' => 'ar'])
            ->get(self::URI)->assertOk()->getContent();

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
        $english = 'Automatic follow-up has no start date yet, so nothing below can be sent. It starts from the moment you switch it on, and never reaches back before then.';

        $this->assertStringContainsString($english, $en, 'premise: the English page does not carry the sentence');

        $this->assertStringNotContainsString(
            $english,
            $ar,
            'the Arabic page renders the ENGLISH activation sentence, so `__()` fell back to its key'
        );

    }

    public function test_the_screen_offers_no_control_that_could_send(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->candidate($store);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();

        /*
         * THE RATCHET ON THE OWNER'S INSTRUCTION. Automatic promotional sending stays disabled until
         * consent enforcement is approved and active; a "send all" button added to this screen would
         * route around the gate AND around the deliberate backlog release, and it would look like a
         * feature.
         *
         * ASSERTED OVER THE VIEW'S OWN SOURCE, NOT THE RENDERED PAGE, and review is why: a
         * page-wide `assertDontSee` covers the layout and the sidebar, so `release` would have
         * matched any chrome string containing it and a send control named anything else would have
         * passed. The source is this feature's markup and nothing else.
         */
        $markup = $this->sourceWithoutComments('resources/views/recovery_queue/index.blade.php');

        foreach (\Tests\Unit\Marketing\ConsentLedgerCensusTest::SENDER_MARKERS as $sender) {
            $this->assertStringNotContainsString($sender, $markup,
                'the queue view references the sender `'.$sender.'`. It reports what was detected '
                .'and that nothing was sent; it must not be able to send.');
        }

        foreach (['carts.emailsend', 'wishlist.message.send', 'recovery-queue/send', 'recovery-queue.release'] as $route) {
            $this->assertStringNotContainsString($route, $markup,
                'the queue view links to `'.$route.'`, which would release the queue from a screen '
                .'rather than through the owner\'s decision.');
        }
    }

    public function test_a_held_row_shows_the_reason_it_was_held(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->candidate($store);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();

        /*
         * ASSERTED INSIDE THE TABLE BODY, and that is not fussiness -- it is the difference between
         * this test working and not. A plain `assertSee('Consent enforcement is off')` passed with
         * the ROW's reason mutated away, because the card at the top of the page says "Consent
         * enforcement is off, so no promotional message may be sent automatically" and the row's
         * text is a prefix of it. The page-wide assertion was answering with the card.
         */
        $body = $response->getContent();
        $start = strpos($body, '<tbody>');
        $end = strpos($body, '</tbody>');

        $this->assertNotFalse($start, 'the queue table has no body, so the row assertion below would be vacuous');
        $this->assertNotFalse($end);

        $rows = substr($body, $start, $end - $start);

        $this->assertStringContainsString(__('Not sent'), $rows);
        $this->assertStringContainsString(__('Consent enforcement is off'), $rows,
            'the ROW does not say why it was held, so a merchant cannot tell a held candidate from '
            .'one that was simply never looked at');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_signed_out_visitor_cannot_open_it(): void
    {
        $response = $this->get(self::URI);

        $this->assertTrue($response->isRedirect());
        $this->assertNotSame(401, $response->status(),
            'a 401 forces a logout in the shipped Flutter client; this codebase redirects or answers 403');
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $this->assertFalse($staff->fresh()->isAbleTo(self::PERMISSION),
            'Premise: the staff member holds no abandoned-cart permission.');

        $this->assertTrue($this->refused($this->actingAs($staff->fresh())->get(self::URI)));
    }

    /**
     * THE WORD "SEEDED" IS NOW TESTED, not just asserted in a docblock.
     *
     * FOUND BY REVIEW: `SecurityTestCase::grantPermission()` does
     * `Permission::firstOrCreate(['name' => $permission])`, so it CREATES the row on demand -- and
     * this case would therefore have passed for a permission name that exists nowhere in
     * `Utility::addNewData()`. That is the exact lockout both controllers' docblocks rest on not
     * happening: a name absent from the seed cannot exist as a row in production and evaluates
     * FALSE for everybody, the tenant owner included. The claim happens to be true, which is why
     * this was a missing premise rather than a defect.
     */
    public function test_the_seeded_permission_admits_a_staff_member(): void
    {
        /*
         * READ FROM `Utility::addNewData()`'s OWN SOURCE, because the list is a literal array inside
         * that method and there is no static to query -- checked, not assumed. Comments stripped,
         * since that file discusses permission names at length.
         */
        $this->assertStringContainsString(
            "'".self::PERMISSION."',",
            $this->sourceWithoutComments(app_path('Models/Utility.php')),
            'premise: `'.self::PERMISSION.'` must be in the application\'s seeded permission list. '
            .'If it is not, this test still passes (grantPermission creates the row on demand) while '
            .'production locks everybody out of the screen -- including the tenant owner.'
        );

        [$merchant, $store] = $this->makeTenant();
        $holder = $this->makeStaff($merchant);
        $this->grantPermission($holder, self::PERMISSION);
        $holder->current_store = $store->id;
        $holder->save();

        $this->actingAs($holder->fresh())->get(self::URI)->assertOk();
    }

    public function test_an_operator_who_has_selected_no_store_is_refused(): void
    {
        $operator = $this->makePlatformAdmin(['current_store' => null]);

        $this->assertTrue($this->refused($this->actingAs($operator)->get(self::URI)),
            'the platform operator was shown a store\'s recovery queue with no store selected');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Whose rows
     * ---------------------------------------------------------------------------------------------
     */

    public function test_another_stores_candidates_are_not_listed(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $this->candidate($theirs, RecoveryCandidates::KIND_PAYMENT, 999999);

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('Nothing is waiting for follow-up.'), false);
        $response->assertDontSee('999999', false);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The ages
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_sets_an_age_and_the_detector_reads_it(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($mine, $merchant))->post(self::POST, [
            // Posted and ignored: the store comes from the session, never the body.
            'store_id' => $theirs->id,
            RecoveryCandidates::KIND_BASKET => '48',
            RecoveryCandidates::KIND_PAYMENT => '',
        ]);

        $this->assertFalse($this->refused($response));

        $configured = RecoveryCandidates::configuredFor((int) $mine->id);

        $this->assertSame([RecoveryCandidates::KIND_BASKET => 48], $configured);

        $this->assertNull(
            $this->stored((int) $theirs->id, RecoveryCandidates::KINDS[RecoveryCandidates::KIND_BASKET]['setting']),
            'a `store_id` in the request body wrote the age into another tenant'
        );
    }

    public function test_clearing_an_age_switches_that_kind_off(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $signedIn = $this->merchantOn($store, $merchant);

        $this->actingAs($signedIn)->post(self::POST, [RecoveryCandidates::KIND_BASKET => '48']);
        $this->actingAs($signedIn)->post(self::POST, [RecoveryCandidates::KIND_BASKET => '']);

        $this->assertSame([], RecoveryCandidates::configuredFor((int) $store->id),
            'clearing the field left detection on, so a merchant cannot turn it off');
    }

    public function test_an_absurd_or_zero_age_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $signedIn = $this->merchantOn($store, $merchant);

        foreach (['0', '-1', '100000', 'soon'] as $bad) {
            $response = $this->actingAs($signedIn)->post(self::POST, [RecoveryCandidates::KIND_BASKET => $bad]);

            $this->assertTrue($this->refused($response),
                'an age of '.var_export($bad, true).' was accepted');
        }

        $this->assertSame([], RecoveryCandidates::configuredFor((int) $store->id));
    }

    public function test_a_staff_member_without_the_permission_cannot_set_an_age(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $response = $this->actingAs($staff->fresh())->post(self::POST, [
            RecoveryCandidates::KIND_BASKET => '48',
        ]);

        $this->assertTrue($this->refused($response));
        $this->assertSame([], RecoveryCandidates::configuredFor((int) $store->id));
    }

    public function test_the_form_shows_the_age_the_merchant_already_set(): void
    {
        [$merchant, $store] = $this->makeTenant();

        Setting::putForStore(
            RecoveryCandidates::KINDS[RecoveryCandidates::KIND_BASKET]['setting'],
            '72',
            (int) $store->id,
            (int) $merchant->id
        );

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $response->assertOk();
        $response->assertSee('value="72"', false);
    }
}
