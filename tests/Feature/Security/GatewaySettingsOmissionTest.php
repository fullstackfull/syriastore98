<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A GATEWAY SAVE MUST NOT BLANK A CREDENTIAL IT WAS NOT GIVEN — the three admin-API payment
 * handlers, driven for real.
 * =================================================================================================
 *
 * THE DEFECT, found by source reading on 2026-12-06.
 * `Api\DashboardController::StripePayment()` wrote both keys as
 * `!empty($request->publishable_key) ? $request->publishable_key : ''`. So a request carrying
 * `is_stripe_enabled` and NOT the credential was not refused — it wrote the empty string over the
 * merchant's live Stripe keys, answered **HTTP 200**, and card payments on that storefront stopped.
 * It is indistinguishable from a legitimate save, and the first evidence a merchant gets is a
 * shopper failing to pay. `CodPayment()` and `BankPayment()` carried the same shape over the
 * merchant's payment instructions and bank account details.
 *
 * THE SECOND DEFECT IN THE SAME HANDLERS: all three REQUIRED `CURRENCY` and `CURRENCY_NAME` and
 * wrote both to `settings` on every save. That is store-wide currency, not gateway configuration;
 * see the note in `CodPayment()` for the three reasons it is gone, including that it was an F206
 * bypass (`updateCurrencyApi` refuses the platform operator by owner decision and these handlers
 * admit them).
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE THIRD DEFECT IS WHY THIS FILE DRIVES HTTP AT ALL, AND IT IS THE INSTRUMENT ONE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **BEFORE THIS CHANGE, NO FEATURE TEST COULD HAVE CAUGHT ANY OF IT.** The write loop was a raw
 * `insert ... ON DUPLICATE KEY UPDATE`, which is MySQL-only: measured on the suite's SQLite,
 * *"SQLSTATE[HY000]: General error: 1 near \"DUPLICATE\": syntax error"*. `AdminApiSettingsSecretsTest`
 * already drives `/api/admin/stripe-payment` and asserts `assertNotContains($status, [401, 403])`
 * — which a 500 satisfies. So the suite photographed the write path as reachable while every call
 * to it threw, and the blanking was invisible. CLAUDE.md §3's *"a test that passes for the wrong
 * reason"*, in the exact shape that section warns about.
 *
 * The loop now goes through `Setting::putForStore()`, the existing house idiom, which is portable,
 * lands on the row readers serve, flushes the `Cachable` model's cache and passes the four
 * `saving` guards. THAT is what makes the assertion below possible, so **every case here asserts
 * the stored bytes and not a status code**, and each asserts a stored CHANGE as well as a stored
 * NON-change — a handler that wrote nothing at all would otherwise satisfy "the secret survived".
 *
 * NO EGRESS. CLAUDE.md §3: this container has outbound egress and a lane has already sent a
 * fabricated credential to a live payment provider. These three handlers contain no outbound call
 * at all — no `curl`, no `Http::`, no provider SDK — measured over their whole range, and the
 * credential values here are fixture strings that are never sent anywhere. The reachability
 * signature is each handler's own success message plus a stored value only it writes, never a bare
 * 200: `['custom.auth', 'AdminApiLog']` and the settings gate both answer with other shapes.
 */
class GatewaySettingsOmissionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SECRET = 'FIXTURE-LIVE-STRIPE-SECRET-d6';
    private const PUBLISHABLE = 'FIXTURE-LIVE-PUBLISHABLE-d6';
    private const COD_INFO = 'FIXTURE-PAY-THE-DRIVER-IN-CASH';
    private const BANK = 'FIXTURE-IBAN-SY00-0000-0000';

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();

        $this->seedSettings([
            'is_stripe_enabled' => 'on',
            'stripe_secret' => self::SECRET,
            'publishable_key' => self::PUBLISHABLE,
            'stripe_unfo' => 'Pay by card',
            'is_cod_enabled' => 'on',
            'cod_info' => self::COD_INFO,
            'is_bank_transfer_enabled' => 'on',
            'bank_transfer' => self::BANK,
            'CURRENCY' => '$',
            'CURRENCY_NAME' => 'USD',
        ]);
    }

    private function seedSettings(array $rows): void
    {
        foreach ($rows as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $this->store->id,
                'created_by' => $this->store->created_by, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * The value a READER would serve.
     *
     * `orderByDesc('id')` because `settings` has no unique index and readers take the newest row —
     * `Setting::putForStore()`'s own docblock records the mismatch. Raw `DB::table()` so no
     * conveniently-resolved tenant or cached model can answer for the table (CLAUDE.md §1).
     */
    private function stored(string $name): ?string
    {
        $value = DB::table('settings')
            ->where('store_id', $this->store->id)
            ->where('name', $name)
            ->orderByDesc('id')
            ->value('value');

        return $value === null ? null : (string) $value;
    }

    private function save(string $uri, array $payload)
    {
        Cache::forget('admin_details');

        return $this->postJson(
            $uri,
            $payload + ['store_id' => $this->store->id],
            [
                'Authorization' => 'Bearer ' . $this->merchant->createToken('t')->plainTextToken,
                'Accept' => 'application/json',
            ]
        );
    }

    // =============================================================================================
    // §A — the omission case. THIS IS THE POINT OF THE SLICE.
    // =============================================================================================

    /**
     * A save carrying the enable flag and NO secret leaves the stored secret byte-identical.
     *
     * The assertion a later refactor will break, so it is `assertSame` on the bytes and the
     * reachability is proved by the handler's own message and by a value the same save DID change.
     */
    public function test_a_stripe_save_without_the_credentials_leaves_them_byte_identical(): void
    {
        $response = $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_unfo' => 'Cards accepted',
        ]);

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'), $response->getContent());
        $this->assertStringContainsString(
            'Stripe payment Setting successfully updated.',
            (string) $response->json('data.message'),
            'REACHABILITY: this message is emitted by StripePayment() and by nothing else on this '
            . 'route. A bare 200 is also what ApiResponser::error() answers with {status: 0}.'
        );

        $this->assertSame(self::SECRET, $this->stored('stripe_secret'),
            'THE DEFECT: a save that never mentioned the secret wrote the empty string over it and '
            . 'card payments on this storefront stopped.');
        $this->assertSame(self::PUBLISHABLE, $this->stored('publishable_key'));

        /* THE SAVE REALLY LANDED, so "the secret survived" is not satisfied by a handler that
           wrote nothing at all -- which is exactly what the MySQL-only statement used to do here. */
        $this->assertSame('Cards accepted', $this->stored('stripe_unfo'));
    }

    /** The same rule for a credential posted EMPTY rather than omitted. */
    public function test_an_empty_posted_secret_does_not_blank_the_stored_one(): void
    {
        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_secret' => '',
            'publishable_key' => '',
            'stripe_unfo' => 'Still cards',
        ])->assertOk();

        $this->assertSame(self::SECRET, $this->stored('stripe_secret'));
        $this->assertSame(self::PUBLISHABLE, $this->stored('publishable_key'));
        $this->assertSame('Still cards', $this->stored('stripe_unfo'));
    }

    /** Cash-on-delivery instructions are the same shape of value and get the same protection. */
    public function test_a_cod_save_without_the_instructions_leaves_them_byte_identical(): void
    {
        $this->save('/api/admin/cod-payment', ['is_cod_enabled' => 'on'])->assertOk();

        $this->assertSame(self::COD_INFO, $this->stored('cod_info'));
        $this->assertSame('on', $this->stored('is_cod_enabled'));
    }

    /** And the merchant's bank account details. */
    public function test_a_bank_save_without_the_account_leaves_it_byte_identical(): void
    {
        $this->save('/api/admin/bank-payment', ['is_bank_transfer_enabled' => 'on'])->assertOk();

        $this->assertSame(self::BANK, $this->stored('bank_transfer'));
        $this->assertSame('on', $this->stored('is_bank_transfer_enabled'));
    }

    // =============================================================================================
    // §B — the two ways a credential IS cleared, both kept and both explicit
    // =============================================================================================

    /** A real value still overwrites. The protection is not a freeze. */
    public function test_a_posted_credential_is_stored(): void
    {
        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_secret' => 'FIXTURE-ROTATED-SECRET',
            'publishable_key' => 'FIXTURE-ROTATED-PUBLISHABLE',
        ])->assertOk();

        $this->assertSame('FIXTURE-ROTATED-SECRET', $this->stored('stripe_secret'));
        $this->assertSame('FIXTURE-ROTATED-PUBLISHABLE', $this->stored('publishable_key'));
    }

    /**
     * THE EXPLICIT CLEAR, per field — a merchant rotating one half of the pair.
     *
     * The flag names the field, so the other credential is untouched by it.
     */
    public function test_the_clear_flag_empties_only_the_field_it_names(): void
    {
        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_secret' => '',
            'clear_stripe_secret' => '1',
        ])->assertOk();

        $this->assertSame('', $this->stored('stripe_secret'),
            'An explicit clear must still work, or the fix would have removed a capability.');
        $this->assertSame(self::PUBLISHABLE, $this->stored('publishable_key'),
            'and it must not reach the other credential.');
    }

    /**
     * DISABLING THE GATEWAY STILL CLEARS BOTH KEYS. The product decision is kept, deliberately.
     *
     * A disabled gateway holding live secrets is worse than one that does not, so this branch was
     * never the defect — the defect was that the ENABLE path reached the same blanking. Pinned
     * here so a later reading of the fix does not "tidy" it away.
     */
    public function test_disabling_stripe_still_clears_both_credentials(): void
    {
        $this->save('/api/admin/stripe-payment', ['is_stripe_enabled' => 'off'])->assertOk();

        $this->assertSame('', $this->stored('stripe_secret'));
        $this->assertSame('', $this->stored('publishable_key'));
        $this->assertSame('off', $this->stored('is_stripe_enabled'));
    }

    /** The same for cash on delivery and for bank transfer. */
    public function test_disabling_the_other_two_still_clears_their_values(): void
    {
        $this->save('/api/admin/cod-payment', ['is_cod_enabled' => 'off'])->assertOk();
        $this->save('/api/admin/bank-payment', ['is_bank_transfer_enabled' => 'off'])->assertOk();

        $this->assertSame('', $this->stored('cod_info'));
        $this->assertSame('', $this->stored('bank_transfer'));
    }

    /**
     * AN ABSENT ENABLE FLAG IS `off`, WHICH MEANS IT CLEARS — pre-existing behaviour, pinned
     * because the presence rule above makes it surprising.
     *
     * `!empty($request->is_stripe_enabled) ? ... : 'off'` has always read a missing flag as "off",
     * so a save that mentions neither the flag nor the credential disables the gateway and clears
     * it. That is NOT the defect this slice fixes and it is not changed here: the flag is the one
     * field whose absence has always carried a meaning, and the two clients that post these
     * handlers both send it. It is pinned so that a reader who finds it does not take it for a
     * residue of the defect, and so that changing it later is a decision somebody makes on purpose.
     */
    public function test_a_save_with_no_enable_flag_at_all_still_disables_and_clears(): void
    {
        $this->save('/api/admin/stripe-payment', ['stripe_unfo' => 'ignored'])->assertOk();

        $this->assertSame('off', $this->stored('is_stripe_enabled'));
        $this->assertSame('', $this->stored('stripe_secret'));
    }

    // =============================================================================================
    // §C — the currency write is gone
    // =============================================================================================

    /**
     * A GATEWAY SAVE DOES NOT TOUCH THE STORE'S CURRENCY, even when the payload carries it.
     *
     * The old handlers wrote whatever the client happened to be holding, with no price conversion
     * and with the platform operator admitted — the F206 hole through a different door.
     */
    public function test_a_gateway_save_does_not_rewrite_the_store_currency(): void
    {
        foreach ([
            ['/api/admin/stripe-payment', ['is_stripe_enabled' => 'on']],
            ['/api/admin/cod-payment', ['is_cod_enabled' => 'on']],
            ['/api/admin/bank-payment', ['is_bank_transfer_enabled' => 'on']],
        ] as [$uri, $payload]) {
            $this->save($uri, $payload + ['CURRENCY' => '€', 'CURRENCY_NAME' => 'EUR'])->assertOk();

            $this->assertSame('$', $this->stored('CURRENCY'), $uri);
            $this->assertSame('USD', $this->stored('CURRENCY_NAME'), $uri);
        }
    }

    /**
     * AND THE `required` RULES ARE GONE, which is a RELAXATION and not a new refusal.
     *
     * A client that posts no currency used to get *"The CURRENCY NAME field is required."* with
     * `{status: 0}`; it now succeeds. Asserted so that nobody restores the rules believing the
     * validation was load-bearing — and so the removal is visible as a contract change rather
     * than discovered by a client.
     */
    public function test_a_save_with_no_currency_in_the_payload_now_succeeds(): void
    {
        foreach ([
            ['/api/admin/stripe-payment', ['is_stripe_enabled' => 'on'], 'Stripe'],
            ['/api/admin/cod-payment', ['is_cod_enabled' => 'on'], 'Cod'],
            ['/api/admin/bank-payment', ['is_bank_transfer_enabled' => 'on'], 'Bank'],
        ] as [$uri, $payload, $label]) {
            $response = $this->save($uri, $payload);

            $response->assertOk();
            $this->assertSame(1, (int) $response->json('status'), $uri . ': ' . $response->getContent());
            $this->assertStringContainsString(
                $label . ' payment Setting successfully updated.',
                (string) $response->json('data.message'),
                $uri
            );
        }
    }

    // =============================================================================================
    // §D — the premise this whole file rests on
    // =============================================================================================

    /**
     * PREMISE: the write really lands in the table on THIS engine.
     *
     * Before 2026-12-06 it did not. The raw `insert ... ON DUPLICATE KEY UPDATE` is MySQL-only and
     * threw on SQLite, so every assertion of the shape "the stored value is X" would have passed
     * because NOTHING was ever written — the strongest form of a test passing for the wrong reason,
     * and the reason the credential-blanking defect survived a suite that drives this very route.
     *
     * Asserted by writing a value and reading it back through raw SQL, and by counting the rows:
     * `putForStore()` must UPDATE the row readers serve rather than append a second one, because
     * `settings` has no unique index and an appending writer is how P1-PLT-07 and P1-OWN-11 came
     * about.
     */
    public function test_premise_the_settings_write_lands_on_this_engine_and_does_not_append(): void
    {
        $before = DB::table('settings')
            ->where('store_id', $this->store->id)
            ->where('name', 'stripe_unfo')
            ->count();

        $this->assertSame(1, $before, 'fixture precondition');

        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_unfo' => 'PREMISE-VALUE',
        ])->assertOk();

        $this->assertSame('PREMISE-VALUE', $this->stored('stripe_unfo'),
            'The write did not reach the table. On SQLite the statement this replaced threw.');

        $this->assertSame(
            1,
            DB::table('settings')
                ->where('store_id', $this->store->id)
                ->where('name', 'stripe_unfo')
                ->count(),
            'The save APPENDED a row instead of updating the one readers serve. `settings` has no '
            . 'unique index, so an appending writer grows the table and leaves two rows '
            . 'disagreeing — which is P1-PLT-07/P1-OWN-11.'
        );
    }

    /**
     * PREMISE: ON A STORE THAT ALREADY CARRIES DUPLICATE ROWS, THE SAVE LANDS ON THE ONE READERS
     * SERVE — which is the whole reason `putForStore()` exists rather than `updateOrCreate()`.
     *
     * ADDED BECAUSE A MUTATION SURVIVED. Swapping `Setting::putForStore()` for
     * `Setting::updateOrCreate()` in all three handlers passed every other case in this file,
     * because each fixture carries ONE row per name and then oldest and newest are the same row.
     * Production is not that population: `settings` has no unique index and the appending writers
     * P1-PLT-07 records produced stores with several rows for one name. There,
     * `updateOrCreate()`'s lookup is `where($attributes)->first()` with no ORDER BY — the OLDEST
     * row — while every reader takes the NEWEST, so the merchant's save is silently lost and the
     * screen still says it saved. `Setting::putForStore()`'s own docblock measures exactly that.
     *
     * So this case seeds the duplicate and asserts through the reader's ordering. Without it the
     * choice of idiom was unasserted, and the cheaper-looking one would have passed review.
     */
    public function test_premise_a_save_lands_on_the_row_readers_serve_when_duplicates_exist(): void
    {
        /* A SECOND, NEWER ROW for the same name — the shape P1-PLT-07's appending writers left
           behind. The reader serves this one; `updateOrCreate` would address the fixture row above. */
        $this->seedSettings(['stripe_unfo' => 'NEWER-DUPLICATE-ROW']);

        $this->assertSame('NEWER-DUPLICATE-ROW', $this->stored('stripe_unfo'), 'fixture precondition');

        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_unfo' => 'DUPLICATE-AWARE-SAVE',
        ])->assertOk();

        $this->assertSame('DUPLICATE-AWARE-SAVE', $this->stored('stripe_unfo'),
            'The save landed on a row no reader serves, so the merchant\'s change is invisible '
            . 'while the handler reported success.');

        $this->assertSame(
            'DUPLICATE-AWARE-SAVE',
            (string) \App\Models\Utility::GetValueByName('stripe_unfo', $this->store->id),
            'and the real reader must agree with the raw ordering, not merely with the table.'
        );
    }

    /**
     * PREMISE: the saved values are the ones a READER serves.
     *
     * `Setting` is `Cachable`, and CLAUDE.md §1 records that a raw write leaves Eloquent reads
     * serving the pre-write row for the rest of the process. The old statement was a raw write, so
     * even on MySQL a save did not change what `Utility::GetValueByName()` answered within the
     * request. Driven through the real reader rather than asserted from the table.
     */
    public function test_premise_the_reader_the_storefront_uses_sees_the_saved_value(): void
    {
        $this->save('/api/admin/stripe-payment', [
            'is_stripe_enabled' => 'on',
            'stripe_unfo' => 'READER-VALUE',
        ])->assertOk();

        $this->assertSame(
            'READER-VALUE',
            (string) \App\Models\Utility::GetValueByName('stripe_unfo', $this->store->id),
            'The gateway settings reader still answers the pre-save value.'
        );
    }
}
