<?php

namespace Tests\Feature\Kyc;

use App\Models\KycVerification;
use App\Models\StoreWallet;
use App\Models\StoreWithdrawal;
use App\Models\User;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycWithdrawalRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\AssertsKycScreens;

/**
 * `D-29` — A LAPSED VERIFICATION PAUSES WITHDRAWALS, AND NOTHING ELSE.
 * =================================================================================================
 *
 * THE RULING, 2026-12-06: *a lapsed or expired KYC verification restricts WITHDRAWALS, not selling.
 * Per-authority, configurable, with notice and a grace period.* Before it, the answer was **nothing
 * happens** — measured, asserted, and written into `KycRenewal`'s own docblock — which made the
 * operator's roster a figure nobody could act on.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TWO HALVES THAT HAVE TO BE DRIVEN TOGETHER, OR THE FEATURE IS A LOCKOUT
 * -------------------------------------------------------------------------------------------------
 *
 * The ruled default is RESTRICT for all three authorities. **Four of the six
 * `config('kyc.document_kinds')` cells are deliberately EMPTY**, so no store can ever be verified
 * for `payment_provider` or `government_licence` — and if "not verified" counted as a lapse, that
 * default would have paused **every withdrawal on the platform** the day it shipped, for a
 * verification nobody has decided to collect.
 *
 * So the rule is: **a lapse is a verification that WAS valid and stopped being; an ABSENCE is not a
 * lapse.** Both halves are driven below, and neither is sufficient alone — a service that restricted
 * nothing would pass the absence cases, and one that restricted everything would pass the lapse
 * cases.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE DOOR AND NOT THE SCREEN
 * -------------------------------------------------------------------------------------------------
 *
 * The ruling says *refuse at the withdrawal door, never only in the UI*. The finance screen hides
 * the form; a hidden form is not a control, so the cases that matter POST to
 * `finance.withdrawal.request` and to `finance.withdrawals.{id}.pay` and then read the TABLE.
 *
 * **AND THE REFUSAL IS ASSERTED ON ITS REASON, NEVER ON ITS STATUS.** Every refusal on this
 * controller is a 302 with a flash, and so is every SUCCESS — the handler redirects to
 * `finance.index` either way — so a status assertion cannot tell a paused withdrawal from a
 * completed one. The signature is the flash sentence plus the unchanged money: no new
 * `store_withdrawals` row, and `available_balance` untouched. CLAUDE.md records this rule arriving
 * in three other places; here the two 302s are the same handler's own two outcomes.
 *
 * **`payWithdrawal` IS DRIVEN SEPARATELY AND IS THE HALF THAT MAKES THE CONTROL REAL.** Blocking
 * only the request is bypassed by timing — a request made the day before an expiry pays out the day
 * after it — and `payWithdrawal` is where money actually leaves. `rejectWithdrawal` is asserted to
 * STILL WORK, because rejection returns the held amount to the merchant's own balance and
 * restricting it would strand their money inside a control meant to protect it.
 *
 * -------------------------------------------------------------------------------------------------
 *  ONE DATE ARITHMETIC
 * -------------------------------------------------------------------------------------------------
 *
 * `KycWithdrawalRestriction` asks `KycVerification::isCurrent()` — the gate — so the restriction,
 * the operator's roster and the renewal sweep cannot disagree about which day a verification stopped
 * counting. The grace window is driven at 0 and at 2, and the sweep is run in one case to assert the
 * refusal does NOT depend on it: a missed cron run must not be able to GRANT a withdrawal.
 */
class WithdrawalIsRefusedAfterAVerificationLapsesTest extends SecurityTestCase
{
    use AssertsKycScreens;
    use RefreshDatabase;

    private const PERMISSIONS = [
        'View Finance Dashboard',
        'Request Finance Withdrawal',
        'View Finance Withdrawal Requests',
        'Edit Finance Payment Status',
    ];

    private User $merchant;

    private $store;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        foreach (['store_wallets', 'store_wallet_transactions', 'store_withdrawals'] as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "`{$table}` is missing from a database built by this repository's migrations. Do "
                . 'NOT answer this by creating the table here: a Schema::create() in a test is not '
                . 'a discoverable migration and would make this suite green against a fabricated '
                . 'money schema.'
            );
        }

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        foreach (self::PERMISSIONS as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);

        StoreWallet::create([
            'store_id' => $this->store->id,
            'currency_code' => 'USD',
            'available_balance' => 500,
            'withdrawal_pending_balance' => 0,
        ]);
    }

    // =============================================================================================
    // 1. the premise: with nothing lapsed, a withdrawal goes through
    // =============================================================================================

    #[Test]
    public function test_premise_a_store_with_no_lapse_can_still_withdraw(): void
    {
        $this->assertFalse(KycWithdrawalRestriction::blocks((int) $this->store->id));

        $response = $this->requestWithdrawal();

        $response->assertSessionMissing('error');

        $this->assertSame(
            1,
            DB::table('store_withdrawals')->where('store_id', $this->store->id)->count(),
            'the premise for every refusal below: this door works when nothing has lapsed. Without '
            . 'it a service that refused everything would pass every other case in this file.'
        );

        $this->assertSame(
            400.0,
            (float) DB::table('store_wallets')->where('store_id', $this->store->id)->value('available_balance'),
            'the held amount really left the available balance'
        );
    }

    // =============================================================================================
    // 2. A LAPSE IS NOT AN ABSENCE — the half that stops the ruled default being a platform lockout
    // =============================================================================================

    /**
     * @param  string|null  $status  null means "no record at all"
     */
    #[DataProvider('statusesThatAreNotALapse')]
    #[Test]
    public function test_a_store_that_was_never_verified_is_not_restricted(?string $status): void
    {
        if ($status !== null) {
            $record = $this->record(KycAuthority::STORE_SYRIA);
            $record->status = $status;
            $record->save();
        }

        $this->assertFalse(
            KycWithdrawalRestriction::blocks((int) $this->store->id),
            sprintf(
                'a store whose verification status is `%s` is NOT lapsed — the platform never told '
                . 'it that document was required. Four of the six document-kind cells are '
                . 'deliberately empty, so treating an absence as a lapse would pause every '
                . 'withdrawal on the platform for a verification nobody has decided to collect.',
                $status ?? 'no record'
            )
        );

        $this->requestWithdrawal()->assertSessionMissing('error');

        $this->assertSame(1, DB::table('store_withdrawals')->where('store_id', $this->store->id)->count());
    }

    /** @return array<string, array{0: string|null}> */
    public static function statusesThatAreNotALapse(): array
    {
        return [
            'no record at all' => [null],
            'unsubmitted' => [KycVerification::UNSUBMITTED],
            'submitted' => [KycVerification::SUBMITTED],
            'in review' => [KycVerification::IN_REVIEW],
            'rejected' => [KycVerification::REJECTED],
        ];
    }

    // =============================================================================================
    // 3. THE CENTRAL CASE: an approved verification past its expiry pauses the withdrawal door
    // =============================================================================================

    /**
     * @param  int  $grace  the configured grace window, driven at both ends
     */
    #[DataProvider('graceWindows')]
    #[Test]
    public function test_an_expired_verification_pauses_the_withdrawal_door(int $grace): void
    {
        config(['kyc.expiry_grace_days' => $grace]);

        $record = $this->record(KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-06-15';
        $record->save();

        /* INSIDE the grace window: still current, so still allowed. The positive control for the
           refusal below, and the reason the grace setting is a real setting rather than a word. */
        $this->travelTo(Carbon::parse('2026-06-15')->addDays($grace)->setTime(10, 0));

        $this->assertFalse(
            KycWithdrawalRestriction::blocks((int) $this->store->id),
            'the last day of the grace window must still allow a withdrawal'
        );
        $this->requestWithdrawal()->assertSessionMissing('error');

        /* One day past it. */
        $this->travelTo(Carbon::parse('2026-06-15')->addDays($grace + 1)->setTime(10, 0));

        $this->assertTrue(KycWithdrawalRestriction::blocks((int) $this->store->id));

        $before = $this->storedState();

        $response = $this->requestWithdrawal();

        $this->assertRefusedForALapse($response);
        $this->assertSame(
            $before,
            $this->storedState(),
            'the refusal must move no money and write no row. This handler redirects to '
            . 'finance.index on SUCCESS too, so the table is the only honest witness.'
        );
    }

    /** @return array<string, array{0: int}> */
    public static function graceWindows(): array
    {
        return ['no grace' => [0], 'two days of grace' => [2]];
    }

    #[Test]
    public function test_a_record_the_sweep_has_marked_expired_pauses_it_too_and_the_sweep_is_not_needed(): void
    {
        $record = $this->record(KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-06-15';
        $record->save();

        $this->travelTo(Carbon::parse('2026-07-01 10:00'));

        /* BEFORE the sweep: the table still says `approved`, and the door must already refuse. A
           restriction that waited for a cron run would mean a missed run GRANTS a withdrawal. */
        $this->assertSame(
            KycVerification::APPROVED,
            (string) DB::table('kyc_verifications')->where('id', $record->id)->value('status'),
            'premise: the sweep has not run, so the stored status is still the pre-lapse one'
        );
        $this->assertRefusedForALapse($this->requestWithdrawal());

        \App\Services\Kyc\KycRenewal::sweep(now());

        $this->assertSame(
            KycVerification::EXPIRED,
            (string) DB::table('kyc_verifications')->where('id', $record->id)->value('status'),
            'premise: the sweep moved the row'
        );

        /* AFTER it: an `expired` row restricts on its own, whatever the dates say. */
        $this->assertRefusedForALapse($this->requestWithdrawal());
    }

    // =============================================================================================
    // 4. per authority, and configurable — both directions
    // =============================================================================================

    #[Test]
    public function test_the_restriction_is_per_authority_and_can_be_switched_off(): void
    {
        $record = $this->record(KycAuthority::PAYMENT_PROVIDER);
        $record->status = KycVerification::EXPIRED;
        $record->save();

        $this->assertTrue(
            KycWithdrawalRestriction::blocks((int) $this->store->id),
            'the ruled default is RESTRICT for every authority, so a lapsed payment-provider '
            . 'verification pauses withdrawals exactly as a Store Syria one does'
        );
        $this->assertStringContainsString(
            __('Payment provider verification'),
            KycWithdrawalRestriction::refusalMessage((int) $this->store->id),
            'the refusal must NAME which verification lapsed: KYC-003 keeps the three apart, and a '
            . 'merchant told only that "a verification" expired cannot act on it'
        );

        config(['kyc.restrictions.withdrawals.payment_provider' => false]);

        $this->assertFalse(
            KycWithdrawalRestriction::blocks((int) $this->store->id),
            'the ruling says per-authority and CONFIGURABLE, so this switch has to be real'
        );
        $this->requestWithdrawal()->assertSessionMissing('error');

        /* The other authority is unaffected by the switch, which is what "per authority" means. */
        $this->assertTrue(KycWithdrawalRestriction::enabledFor(KycAuthority::STORE_SYRIA));
    }

    #[Test]
    public function test_an_authority_missing_from_the_configuration_still_restricts(): void
    {
        config(['kyc.restrictions.withdrawals' => []]);

        $this->assertTrue(
            KycWithdrawalRestriction::enabledFor(KycAuthority::STORE_SYRIA),
            'the ruled default is the RESTRICTING one, so an authority with no config entry must '
            . 'not silently cost nothing. A default of "a lapse costs nothing" is the state this '
            . 'feature was found in.'
        );
    }

    // =============================================================================================
    // 5. the money door the merchant does not drive: paying out
    // =============================================================================================

    #[Test]
    public function test_paying_an_approved_withdrawal_is_refused_after_a_lapse_but_rejecting_it_is_not(): void
    {
        /* A request made while everything was current. */
        $this->requestWithdrawal()->assertSessionMissing('error');

        $withdrawal = StoreWithdrawal::where('store_id', $this->store->id)->firstOrFail();
        $withdrawal->status = 'approved';
        $withdrawal->save();

        /* Then the verification lapses. */
        $record = $this->record(KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::EXPIRED;
        $record->save();

        $before = $this->storedState();

        $pay = $this->actingAs(User::find($this->merchant->id))
            ->from(route('finance.withdrawals'))
            ->post(route('finance.withdrawals.pay', $withdrawal->id));

        $this->assertRefusedForALapse($pay);
        $this->assertSame(
            $before,
            $this->storedState(),
            'blocking only the REQUEST is bypassed by timing — a request made the day before an '
            . 'expiry would pay out the day after it — and this handler is where money actually '
            . 'leaves the platform.'
        );

        /* REJECTION MUST STILL WORK. It returns the held amount to the merchant's own available
           balance, so restricting it would strand their money inside a control meant to protect
           it, which is the opposite of what D-29 is for. */
        $reject = $this->actingAs(User::find($this->merchant->id))
            ->from(route('finance.withdrawals'))
            ->post(route('finance.withdrawals.reject', $withdrawal->id), ['admin_note' => 'returned']);

        $reject->assertSessionMissing('error');

        $this->assertSame(
            500.0,
            (float) DB::table('store_wallets')->where('store_id', $this->store->id)->value('available_balance'),
            'the held amount must return to the merchant. A lapse pauses withdrawals; it does not '
            . 'confiscate a balance, and a merchant who cannot unwind a pending request is worse '
            . 'off than one who was simply refused.'
        );
    }

    // =============================================================================================
    // 6. the screens — the refusal and the notice, in both languages
    // =============================================================================================

    #[DataProvider('locales')]
    #[Test]
    public function test_the_finance_screen_hides_the_form_and_says_why(string $locale): void
    {
        $record = $this->record(KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::EXPIRED;
        $record->save();

        $merchant = User::find($this->merchant->id);
        $merchant->language = $locale;
        $merchant->save();

        $html = $this->actingAs(User::find($merchant->id))->get(route('finance.index'))->getContent();

        $this->assertDirection($locale, $html);
        $this->assertNoRawTranslationKeys($html);

        $this->assertStringNotContainsString(
            'data-bs-target="#withdrawalModal"',
            $html,
            'the withdrawal form must not be offered while it would be refused. This is NOT the '
            . 'control — the door refuses an arriving POST either way, which the cases above drive '
            . '— it is the courtesy of not asking for a form that cannot be accepted.'
        );

        $this->assertStringContainsString(
            $locale === 'ar' ? 'عمليات السحب موقوفة مؤقتًا' : 'Withdrawals are paused',
            $html
        );

        $this->assertStringContainsString(
            $locale === 'ar' ? 'لا يتأثر البيع' : 'Selling, orders and payments into your balance are unaffected',
            $html,
            'the message must say what is NOT affected. A merchant told their withdrawals are '
            . 'paused and nothing else will assume the worst about the balance itself.'
        );
    }

    #[DataProvider('locales')]
    #[Test]
    public function test_the_merchant_is_warned_before_the_cliff_and_not_at_it(string $locale): void
    {
        config(['kyc.renewal_notice_days' => 30, 'kyc.expiry_grace_days' => 0]);

        $record = $this->record(KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-07-10';
        $record->save();

        $merchant = User::find($this->merchant->id);
        $merchant->language = $locale;
        $merchant->save();

        $this->travelTo(Carbon::parse('2026-07-01 10:00'));

        $this->assertFalse(
            KycWithdrawalRestriction::blocks((int) $this->store->id),
            'the premise: the warning is given while the verification is STILL VALID. A merchant '
            . 'warned on the day it stops working is not warned.'
        );

        $this->assertCount(1, KycWithdrawalRestriction::lapsingSoonFor((int) $this->store->id));

        $html = $this->actingAs(User::find($merchant->id))->get(route('finance.index'))->getContent();

        $this->assertStringContainsString('2026-07-10', $html, 'the notice must carry the date');
        $this->assertStringContainsString(
            $locale === 'ar' ? 'ستُوقف عمليات السحب' : 'Withdrawals will be paused',
            $html,
            'the notice must say what WILL stop working, which is the whole of its content'
        );
        $this->assertStringContainsString(
            'data-bs-target="#withdrawalModal"',
            $html,
            'and the form must still be there: this is a warning, not the restriction'
        );

        /* Outside the window there is no notice, which is what makes the window a window. */
        $this->travelTo(Carbon::parse('2026-05-01 10:00'));
        $this->assertCount(0, KycWithdrawalRestriction::lapsingSoonFor((int) $this->store->id));
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    // =============================================================================================
    // helpers
    // =============================================================================================

    private function record(string $authority): KycVerification
    {
        $record = new KycVerification();
        $record->store_id = $this->store->id;
        $record->authority = $authority;
        $record->subject_type = KycVerification::COMPANY;
        $record->status = KycVerification::UNSUBMITTED;
        $record->save();

        return $record;
    }

    private function requestWithdrawal()
    {
        return $this->actingAs(User::find($this->merchant->id))
            ->from(route('finance.index'))
            ->post(route('finance.withdrawal.request'), [
                'amount' => 100,
                'payment_method' => 'bank',
                'payment_details' => 'an account number',
            ]);
    }

    /**
     * THE MONEY, READ FROM THE TABLES AND NOT THROUGH ELOQUENT.
     *
     * `StoreWallet` is `Cachable`, and "the balance did not move" is exactly the assertion that
     * photographs a cache instead of a table — CLAUDE.md records three measured false readings of
     * that shape.
     *
     * @return array{balance: float, pending: float, withdrawals: int}
     */
    private function storedState(): array
    {
        $wallet = DB::table('store_wallets')->where('store_id', $this->store->id)->first();

        return [
            'balance' => (float) ($wallet->available_balance ?? 0),
            'pending' => (float) ($wallet->withdrawal_pending_balance ?? 0),
            'withdrawals' => DB::table('store_withdrawals')->where('store_id', $this->store->id)->count(),
        ];
    }

    /**
     * THE REFUSAL, KEYED ON ITS REASON.
     *
     * Every outcome of these handlers is a 302 with a flash — success included — so the status says
     * nothing. The sentence is the signature, and it is read from the service rather than retyped,
     * because a test holding its own copy of a money message would pass while the screen said
     * something else.
     */
    private function assertRefusedForALapse($response): void
    {
        $response->assertSessionHas(
            'error',
            KycWithdrawalRestriction::refusalMessage((int) $this->store->id)
        );
    }
}
