<?php

namespace Tests\Feature\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycRenewal;
use App\Services\Kyc\KycStanding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;
use Tests\Support\StripsSourceComments;

/**
 * KYC-002's RENEWAL CLAUSE ON SCREEN: AN APPROVAL WHOSE DATE HAS PASSED IS NOT AN APPROVAL.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED BEFORE IT WAS FIXED. `kyc_verifications.status` is a stored string and
 * `expires_on` is a stored date, and they go out of step BY DESIGN: `KycVerification::isCurrent()`
 * reads the DATE so that no gate ever waits for a cron run to become correct, while `KycRenewal`
 * writes `expired` into the STATUS on a daily sweep. Between the moment a verification lapses and
 * the moment the sweep runs, the two disagree -- and `resources/views/kyc/index.blade.php` rendered
 * the STATUS: a green **Approved** badge, with *"Valid until <a date in the past>"* in muted grey
 * underneath it, on a record every authorization answer in the codebase already treats as lapsed.
 * The merchant is told they are verified and is not; the operator's queue, which lists only
 * `submitted` and `in_review`, never showed the record at all, so nobody could see the lapse from
 * either side.
 *
 * THE FIX IS A SINGLE DECISION POINT, WHICH IS THE POINT. `App\Services\Kyc\KycStanding::of()` is
 * the only thing in the product that converts a record into what a screen may SAY about it, and it
 * reaches its answer by asking `isCurrent()` -- so there is exactly ONE expiry rule and a screen
 * cannot drift from a gate. CLAUDE.md's sibling lesson, earned on another lane the same week: two
 * guards that make each other untestable are not twice as safe. A view that compared
 * `$record->expires_on` to `now()` for its badge colour while `isCurrent()` decided the gate would
 * be precisely that shape, so `test_the_screen_asks_the_standing_rather_than_comparing_dates`
 * forbids it in the Blade rather than trusting a convention.
 *
 * WHY THE SCREEN IS ASSERTED AND NOT THE PREDICATE ALONE. The badge is the whole defect. A unit
 * test over `KycStanding` would have passed on the broken product, because the broken product did
 * not call it. CLAUDE.md: a status-code assertion photographs the screen -- so these cases read the
 * rendered document for the label and the tone class, and the refusal cases key on the REASON.
 */
class LapsedVerificationNeverReadsAsApprovedTest extends SecurityTestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;
    use StripsSourceComments;

    private const MERCHANT_SCREEN = 'resources/views/kyc/index.blade.php';

    private const OPERATOR_SCREEN = 'resources/views/kyc/queue.blade.php';

    /**
     * THE DEFECT ITSELF: an approval whose date has passed must not render as an approval.
     *
     * The record keeps `status = approved` on purpose -- that is the state the product is really in
     * between a lapse and the next sweep, and writing `expired` here would be testing the sweep
     * instead of the screen.
     */
    public function test_a_verification_whose_date_has_passed_does_not_render_as_approved(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->subDays(3)->toDateString();
        $record->save();

        // The premise: the product's own authority already says this is not current.
        $this->assertFalse($record->fresh()->isCurrent(), 'the fixture does not express a lapse');

        $html = $this->merchantScreen($merchant);

        $this->assertStringNotContainsString(
            'ss-badge--success',
            $this->storeSyriaCard($html),
            'a lapsed verification is still painted as a success'
        );

        $this->assertStringContainsString(
            'Expired on',
            $html,
            'the screen does not say when the verification lapsed'
        );

        $this->assertStringNotContainsString(
            'Valid until',
            $html,
            'the screen still claims the lapsed verification is valid'
        );
    }

    /** THE PRESERVED HALF: a verification that is really current still reads as approved. */
    public function test_a_current_verification_still_renders_as_approved(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->addDays(30)->toDateString();
        $record->save();

        $this->assertTrue($record->fresh()->isCurrent(), 'the fixture does not express a live approval');

        $html = $this->merchantScreen($merchant);

        $this->assertStringContainsString(
            'ss-badge--success',
            $this->storeSyriaCard($html),
            'a live approval is no longer painted as a success'
        );
        $this->assertStringContainsString('Valid until', $html);
        $this->assertStringNotContainsString('Expired on', $html);
    }

    /** An approval with no expiry date is open-ended and must stay approved. */
    public function test_an_approval_with_no_expiry_is_not_treated_as_lapsed(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = null;
        $record->save();

        $this->assertSame(KycStanding::CURRENT, KycStanding::of($record->fresh()));
        $this->assertStringContainsString('ss-badge--success', $this->storeSyriaCard($this->merchantScreen($merchant)));
    }

    /**
     * EVERY STANDING THE CLASS CAN ANSWER, AGAINST THE RECORD STATE THAT PRODUCES IT.
     *
     * A set comparison in both directions, so a seventh standing added without a screen label
     * fails here rather than rendering a machine name to a merchant.
     */
    public function test_the_standings_are_the_declared_set(): void
    {
        $this->assertSame(
            ['none', 'pending', 'rejected', 'current', 'lapsed', 'expired'],
            KycStanding::ALL
        );

        [, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);

        $this->assertSame(KycStanding::NONE, KycStanding::of(null), 'no record at all');

        $cases = [
            KycVerification::UNSUBMITTED => KycStanding::NONE,
            KycVerification::SUBMITTED => KycStanding::PENDING,
            KycVerification::IN_REVIEW => KycStanding::PENDING,
            KycVerification::REJECTED => KycStanding::REJECTED,
            KycVerification::EXPIRED => KycStanding::EXPIRED,
        ];

        foreach ($cases as $status => $expected) {
            $record->status = $status;
            $record->expires_on = null;
            $record->save();

            $this->assertSame($expected, KycStanding::of($record->fresh()), 'status ' . $status);
        }

        $this->assertEqualsCanonicalizing(
            KycStanding::ALL,
            array_values(array_unique(array_merge(
                array_values($cases),
                [KycStanding::NONE, KycStanding::CURRENT, KycStanding::LAPSED]
            ))),
            'a standing exists that no record state produces'
        );
    }

    /** THE PESSIMISTIC DIRECTION: a status the vocabulary does not know never reads as verified. */
    public function test_an_unrecognised_status_is_never_current(): void
    {
        [, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);

        // Written past the model's `saving` hook on purpose: the question is what the READER does
        // with a value it does not recognise, not whether the writer accepts one.
        $record->setRawAttributes(array_merge($record->getAttributes(), ['status' => 'approved_pending_audit']));

        $this->assertSame(KycStanding::NONE, KycStanding::of($record));
        $this->assertFalse(KycStanding::verifiesToday($record));
    }

    /** `verifiesToday()` is DERIVED from `of()` and is not a second rule that could disagree. */
    public function test_the_yes_no_answer_cannot_disagree_with_the_standing(): void
    {
        [, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);

        foreach (KycVerification::STATUSES as $status) {
            foreach ([null, Carbon::now()->subDay()->toDateString(), Carbon::now()->addDay()->toDateString()] as $expiry) {
                $record->status = $status;
                $record->expires_on = $expiry;
                $record->save();

                $fresh = $record->fresh();

                $this->assertSame(
                    KycStanding::of($fresh) === KycStanding::CURRENT,
                    KycStanding::verifiesToday($fresh),
                    'status ' . $status . ' / expiry ' . var_export($expiry, true)
                );
            }
        }
    }

    /**
     * ONE DECISION POINT, ENFORCED IN THE BLADE.
     *
     * The merchant screen may not reach its own verdict about an expiry. It asks `KycStanding`, and
     * a date comparison written into the view -- which is how the sibling lane's mutation survived
     * -- fails here. Comments are stripped: this docblock's own prose about `now()` would otherwise
     * satisfy, or break, the census that measures it.
     */
    public function test_the_screen_asks_the_standing_rather_than_comparing_dates(): void
    {
        foreach ([self::MERCHANT_SCREEN, self::OPERATOR_SCREEN] as $screen) {
            $blade = $this->bladeWithoutComments($screen);

            $this->assertStringContainsString(
                'KycStanding::',
                $blade,
                $screen . ' does not ask the standing at all'
            );

            foreach (['now()', 'today()', 'isPast(', 'lessThan(', 'greaterThan('] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $blade,
                    $screen . ' reaches its own verdict about an expiry with ' . $forbidden
                );
            }
        }
    }

    /** The standing is a reader. It writes nothing, so no screen can change a record by rendering. */
    public function test_the_standing_class_writes_nothing(): void
    {
        $code = $this->sourceWithoutComments('app/Services/Kyc/KycStanding.php');

        foreach (['->save(', '->update(', '->delete(', 'DB::', 'insert(', 'Log::'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, 'the standing reader writes: ' . $forbidden);
        }
    }

    /**
     * THE OPERATOR'S HALF: the queue now shows a lapse it used to hide entirely.
     *
     * The old list is `submitted` + `in_review`, so a lapsed approval appeared on nobody's screen.
     */
    public function test_the_operator_queue_shows_a_lapse_the_old_list_hid(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->subDay()->toDateString();
        $record->save();

        $html = $this->actingAs($operator)->get('/platform/verification')->assertStatus(200)->getContent();

        $this->assertStringContainsString($store->name, $html, 'the lapsed store is not named');
        $this->assertStringContainsString('Renewals', $html, 'the renewals section is absent');
    }

    /** And one that is about to lapse, so the operator can act before it does. */
    public function test_the_operator_queue_shows_what_is_about_to_lapse(): void
    {
        $operator = $this->makePlatformAdmin();
        [, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->addDays(5)->toDateString();
        $record->save();

        $rows = KycRenewal::lapsingForPlatform();

        $this->assertCount(1, $rows);
        $this->assertSame($record->id, $rows->first()->id);
    }

    /** A live approval far from its expiry is NOT on the operator's renewals list. */
    public function test_a_healthy_approval_is_not_on_the_renewals_list(): void
    {
        [, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->addDays(365)->toDateString();
        $record->save();

        $this->assertCount(0, KycRenewal::lapsingForPlatform());
    }

    /**
     * THE PLATFORM READER HAS NO PARAMETER A REQUEST VALUE COULD GO INTO.
     *
     * `dueForRenewal()` takes a store id and its caller must derive it from the principal.
     * `lapsingForPlatform()` is the operator's reader and takes NO store at all -- the same shape as
     * `SubscriptionInvoices::forPlatform()`, and for the same reason: a method with no store
     * parameter cannot be handed `$request->store_id`, which CLAUDE.md records as four separate
     * defects in this codebase.
     */
    public function test_the_platform_reader_takes_no_store_from_anybody(): void
    {
        $method = new ReflectionMethod(KycRenewal::class, 'lapsingForPlatform');

        foreach ($method->getParameters() as $parameter) {
            $this->assertStringNotContainsString(
                'store',
                strtolower($parameter->getName()),
                'the platform reader accepts a store: ' . $parameter->getName()
            );
        }

        $operator = $this->makePlatformAdmin();
        [, $storeA] = $this->kycMerchantWithStore();
        [, $storeB] = $this->kycMerchantWithStore();

        foreach ([$storeA, $storeB] as $store) {
            $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
            $record->status = KycVerification::APPROVED;
            $record->expires_on = Carbon::now()->subDay()->toDateString();
            $record->save();
        }

        // A store id in the query string narrows nothing: both stores are still named.
        $html = $this->actingAs($operator)
            ->get('/platform/verification?store_id=' . $storeA->id)
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString($storeA->name, $html);
        $this->assertStringContainsString($storeB->name, $html, 'a request value narrowed the operator list');
    }

    /**
     * A MERCHANT CANNOT READ THE PLATFORM RENEWALS LIST, AND THE REFUSAL IS KEYED ON THE REASON.
     *
     * CLAUDE.md: a 302 from a missing row and a 302 from a gate are the same status and opposite
     * facts. This door answers 403 from `KycAccess::permitsAnyStore()`, so the status IS the reason
     * here -- and the second assertion proves the merchant's own screen still works, which is what
     * separates "refused" from "broken".
     */
    public function test_a_merchant_cannot_read_the_platform_renewals_list(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->subDay()->toDateString();
        $record->save();

        $this->actingAs($merchant)->get('/platform/verification')->assertStatus(403);

        $this->actingAs($merchant)->get('/verification')->assertStatus(200);
    }

    /** Both new strings are translated, in both files, so the Arabic screen is not English. */
    public function test_the_new_strings_are_translated_in_both_languages(): void
    {
        foreach (['resources/lang/en.json', 'resources/lang/ar.json'] as $file) {
            $strings = json_decode((string) file_get_contents(base_path($file)), true);

            $this->assertIsArray($strings, $file . ' is not readable JSON');

            foreach (['Expired on :date', 'Renewals', 'Renewal needed'] as $key) {
                $this->assertArrayHasKey($key, $strings, $key . ' is missing from ' . $file);
                $this->assertNotSame('', trim((string) $strings[$key]), $key . ' is empty in ' . $file);
            }
        }

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach (['Expired on :date', 'Renewals', 'Renewal needed'] as $key) {
            $this->assertMatchesRegularExpression(
                '/\p{Arabic}/u',
                (string) $arabic[$key],
                $key . ' is not Arabic in ar.json'
            );
        }
    }

    /** The Arabic merchant screen states the lapse in Arabic and in RTL. */
    public function test_the_lapse_is_stated_in_arabic_and_in_rtl(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $merchant->language = 'ar';
        $merchant->save();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = Carbon::now()->subDay()->toDateString();
        $record->save();

        $html = $this->merchantScreen($merchant->fresh());

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html, 'Arabic must render RTL');
        $this->assertStringContainsString(
            (string) $arabic['Renewal needed'],
            $html,
            'the Arabic screen does not state the lapse in Arabic'
        );
        $this->assertStringNotContainsString('Expired on', $html, 'an English string reached the Arabic screen');
    }

    private function merchantScreen(\App\Models\User $merchant): string
    {
        return $this->actingAs($merchant)->get('/verification')->assertStatus(200)->getContent();
    }

    /**
     * The Store Syria card alone.
     *
     * CLAUDE.md: an assertion over a whole document answers *"does this string exist anywhere"*, and
     * a mutation dropping one component's rule survived because another component carried it. There
     * are three authority cards on this page and two of them are `unsubmitted`, so a tone class
     * asserted over the whole page would be measuring the wrong card.
     */
    private function storeSyriaCard(string $html): string
    {
        $start = strpos($html, 'Store Syria verification');

        $this->assertNotFalse($start, 'the Store Syria card is not on the page');

        $next = strpos($html, 'Payment provider verification', $start);

        return substr($html, $start, $next === false ? 4000 : $next - $start);
    }

    private function bladeWithoutComments(string $relative): string
    {
        $blade = (string) file_get_contents(base_path($relative));

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);
    }
}
