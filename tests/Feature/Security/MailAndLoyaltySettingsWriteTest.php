<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * THE LAST TWO RAW SETTINGS WRITES IN THE ADMIN API — the SMTP password and the loyalty points
 * rate, driven for real over the engine the suite actually runs.
 * =================================================================================================
 *
 * WHY A SECOND FILE BESIDE {@see GatewaySettingsOmissionTest}. That one covers the three PAYMENT
 * handlers of `Api\DashboardController`. `EmailSetting()` and `LoyalitySetting()` carried the
 * identical raw `insert ... ON DUPLICATE KEY UPDATE` loop and were the two that remained after it;
 * the values they write are a different kind — a mail credential and a rate applied to money — so
 * the cases are different even though the write defect was the same one.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE WRITE DEFECT, AND WHY NO TEST COULD HAVE SEEN ANY OF THIS BEFORE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Both handlers ended in
 *
 *     \DB::insert('insert into settings (`value`, `name`,`store_id`,`created_by`) values (?, ?, ?, ?)
 *                  ON DUPLICATE KEY UPDATE `value` = VALUES(`value`) ', [...]);
 *
 * which is **MySQL-only and therefore THREW on the suite's SQLite** — so no Feature test could
 * reach either write at all, and anything wrong on the far side of it was structurally invisible.
 * Three further things were wrong with it in production too: `settings` has NO unique index
 * (P1-PLT-07 / P1-OWN-11) so `ON DUPLICATE KEY UPDATE` had no key to conflict on and every save
 * APPENDED a row; `Setting` is `Cachable`, so a raw write left Eloquent reads serving the pre-write
 * row; and it bypassed the four `saving` guards the model applies to every Eloquent writer of
 * `settings`. The loop now goes through `Setting::putForStore()`, which is portable, lands on the
 * row readers serve, flushes the cache and passes the guards — and that is what makes every
 * assertion in this file possible.
 *
 * SO EVERY CASE HERE ASSERTS THE STORED BYTES, not a status code, and each asserts a stored CHANGE
 * alongside each stored NON-change: "the password survived" is also satisfied by a handler that
 * wrote nothing whatsoever, which is precisely what the MySQL-only statement used to do here.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO VALUE DEFECTS THIS FILE PINS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * 1. **`mail_password` WAS `required`.** Not a blanking defect — the opposite compromise, and it
 *    cost more. Because the client HAD to send the password on every save, the client has to HOLD
 *    it, and `GetEmailSetting()` therefore serves the store's SMTP password back in plain text so
 *    the screen can pre-fill the box. It is now `sometimes` and routed through
 *    {@see \App\Support\Payments\GatewayCredentialWrite::writes()}, the same idiom the gateway
 *    handlers use: an omitted password keeps the stored one byte for byte, and `clear_mail_password`
 *    is the only way to empty it. A client that still sends the password behaves exactly as before,
 *    so nothing breaks for the shipped app — and the password no longer HAS to travel, which is the
 *    precondition for `GetEmailSetting()` to stop serving it. That removal would break the shipped
 *    client today and is recorded as a finding, not made here; `test_finding_...` below pins the
 *    present behaviour so the day it changes is a deliberate one.
 *
 * 2. **AN OMITTED `reward_point` ZEROED THE STORED RATE.** `LoyalitySetting()` wrote
 *    `!empty($request->reward_point) ? $request->reward_point : 0`, and `loyality_program_enabled`
 *    is the only field its rules REQUIRE. So a save that toggled the programme on and said nothing
 *    about the rate wrote `0` over it, answered HTTP 200 with a success message, and silently
 *    stopped every order on that storefront from earning points —
 *    `Utility::reward_point_count()` computes `$price * $reward_point / 1000`. The rate also had NO
 *    VALIDATION AT ALL, so `-50` was stored verbatim and every order earned negative points. Both
 *    are fixed; an explicit `0` is still honoured, because that is a real instruction.
 *
 * NO EGRESS. CLAUDE.md §3: this container has outbound egress and a lane has already sent a
 * fabricated credential to a live payment provider. Neither handler makes any outbound call —
 * measured over both ranges, no `curl`, no `Http::`, no mailer send — and `EmailSetting()` only
 * STORES the SMTP values, it never connects with them. The fixture credentials here are never sent
 * anywhere. The reachability signature is each handler's own success message plus a stored value
 * only it writes, never a bare 200: `['custom.auth', 'AdminApiLog']` and the settings gate both
 * answer with other shapes.
 */
class MailAndLoyaltySettingsWriteTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private const PASSWORD = 'FIXTURE-SMTP-PASSWORD-d6-not-a-real-credential';
    private const RATE = '25';

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeTenant();

        $this->seedSettings([
            'MAIL_DRIVER' => 'smtp',
            'MAIL_HOST' => 'smtp.example.test',
            'MAIL_PORT' => '587',
            'MAIL_USERNAME' => 'postmaster@example.test',
            'MAIL_PASSWORD' => self::PASSWORD,
            'MAIL_ENCRYPTION' => 'tls',
            'MAIL_FROM_NAME' => 'Example Store',
            'MAIL_FROM_ADDRESS' => 'shop@example.test',
            'loyality_program_enabled' => 'on',
            'reward_point' => self::RATE,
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
     * `Setting::putForStore()`'s own docblock records the mismatch with `updateOrCreate`, which
     * takes the oldest. Raw `DB::table()` so no conveniently-resolved tenant and no cached model
     * can answer for the table (CLAUDE.md §1: a raw write leaves Eloquent reads stale, and the
     * mirror of that hazard is an Eloquent READ answering for a table it has not seen).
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

    private function rowsFor(string $name): int
    {
        return DB::table('settings')
            ->where('store_id', $this->store->id)
            ->where('name', $name)
            ->count();
    }

    /** Every mail field the rules require, so a case can vary exactly one thing. */
    private function mailPayload(array $overrides = []): array
    {
        return $overrides + [
            'mail_driver' => 'smtp',
            'mail_host' => 'smtp.example.test',
            'mail_port' => '587',
            'mail_username' => 'postmaster@example.test',
            'mail_encryption' => 'tls',
            'mail_from_name' => 'Example Store',
            'mail_from_address' => 'shop@example.test',
        ];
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

    private function read(string $uri)
    {
        Cache::forget('admin_details');

        return $this->getJson(
            $uri . '?store_id=' . $this->store->id,
            [
                'Authorization' => 'Bearer ' . $this->merchant->createToken('t')->plainTextToken,
                'Accept' => 'application/json',
            ]
        );
    }

    // =============================================================================================
    // §A — the mail password. THE KEYSTONE CASE IS THE FIRST ONE.
    // =============================================================================================

    /**
     * A mail save carrying every other field and NO password leaves the stored password identical.
     *
     * The whole point of making `mail_password` `sometimes`. Before it, this save was REFUSED
     * ("The mail password field is required"), which is what forced the credential to round-trip.
     */
    public function test_a_mail_save_without_the_password_leaves_it_byte_identical(): void
    {
        $response = $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_from_name' => 'Renamed Store',
        ]));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'), $response->getContent());
        $this->assertStringContainsString(
            'Email Setting successfully updated.',
            (string) $response->json('data.message'),
            'REACHABILITY: this message is emitted by EmailSetting() and by nothing else on this '
            . 'route. A bare 200 is also what ApiResponser::error() answers with {status: 0}, and '
            . 'a validation refusal is a 200 too.'
        );

        $this->assertSame(self::PASSWORD, $this->stored('MAIL_PASSWORD'),
            'THE DEFECT THIS CASE EXISTS FOR: a save that said nothing about the password must not '
            . 'touch it. Before the fix this save could not happen at all, because the field was '
            . 'required -- which is why the password had to be held by every client.');

        /* THE SAVE REALLY LANDED, so "the password survived" is not satisfied by a handler that
           wrote nothing at all -- which is exactly what the MySQL-only statement used to do. */
        $this->assertSame('Renamed Store', $this->stored('MAIL_FROM_NAME'));
    }

    /** Present-and-empty is the same input as absent, unless the clear flag says otherwise. */
    public function test_an_empty_posted_mail_password_does_not_blank_the_stored_one(): void
    {
        $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_password' => '',
            'mail_host' => 'smtp2.example.test',
        ]))->assertOk();

        $this->assertSame(self::PASSWORD, $this->stored('MAIL_PASSWORD'));
        $this->assertSame('smtp2.example.test', $this->stored('MAIL_HOST'));
    }

    /** A posted password IS stored — the ordinary save, and the other half of the pair. */
    public function test_a_posted_mail_password_is_stored(): void
    {
        $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_password' => 'FIXTURE-ROTATED-SMTP-d6',
        ]))->assertOk();

        $this->assertSame('FIXTURE-ROTATED-SMTP-d6', $this->stored('MAIL_PASSWORD'));
    }

    /** And the deliberate clear still works, by the flag and only by the flag. */
    public function test_the_clear_flag_empties_the_mail_password(): void
    {
        $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_password' => '',
            'clear_mail_password' => 'on',
        ]))->assertOk();

        $this->assertSame('', $this->stored('MAIL_PASSWORD'),
            'A merchant who means to empty the box must be able to, which is why the omission rule '
            . 'above is safe rather than merely conservative.');
    }

    /**
     * The clear flag names the REQUEST key, not the setting name.
     *
     * `GatewayCredentialWrite` takes `['MAIL_PASSWORD' => 'mail_password']` here, and the flag it
     * looks for is `clear_mail_password` — the word the caller writes. `clear_MAIL_PASSWORD` is
     * not that word and must not clear anything, or the contract is two contracts.
     */
    public function test_the_clear_flag_keyed_on_the_setting_name_does_not_clear(): void
    {
        $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_password' => '',
            'clear_MAIL_PASSWORD' => 'on',
        ]))->assertOk();

        $this->assertSame(self::PASSWORD, $this->stored('MAIL_PASSWORD'));
    }

    /** A password over the length limit is refused, and refusing writes nothing at all. */
    public function test_an_overlong_password_is_refused_and_changes_no_mail_setting(): void
    {
        $response = $this->save('/api/admin/emailsetting', $this->mailPayload([
            'mail_password' => str_repeat('x', 51),
            'mail_from_name' => 'Should Not Land',
        ]));

        $this->assertSame(0, (int) $response->json('status'), $response->getContent());
        $this->assertSame(self::PASSWORD, $this->stored('MAIL_PASSWORD'));
        $this->assertSame('Example Store', $this->stored('MAIL_FROM_NAME'),
            'A refusal must be a refusal of the WHOLE save: the handler validates before it writes '
            . 'anything, and a partial write would leave the merchant with a mail configuration '
            . 'they never asked for.');
    }

    // =============================================================================================
    // §B — the loyalty points rate. THE SAME OMISSION RULE OVER A RATE APPLIED TO MONEY.
    // =============================================================================================

    /**
     * Toggling the programme without naming a rate no longer zeroes the rate.
     *
     * `loyality_program_enabled` is the ONLY required field, so this is the minimum save the
     * handler accepts — and before the fix it was enough to stop every order earning points.
     */
    public function test_a_loyalty_save_without_the_rate_leaves_it_byte_identical(): void
    {
        $response = $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'off',
        ]);

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'), $response->getContent());
        $this->assertStringContainsString(
            'Loyality Setting successfully updated.',
            (string) $response->json('data.message'),
            'REACHABILITY: LoyalitySetting() alone emits this message on this route.'
        );

        $this->assertSame(self::RATE, $this->stored('reward_point'),
            'THE DEFECT: `!empty($request->reward_point) ? ... : 0` wrote 0 over the merchant rate '
            . 'on a save that never mentioned it, with a success message. Utility::reward_point_count() '
            . 'computes $price * $reward_point / 1000, so the storefront stopped awarding points.');

        /* The save really landed. */
        $this->assertSame('off', $this->stored('loyality_program_enabled'));
    }

    /** An EXPLICIT zero is a real instruction and is written. This is why the rule is not `!empty`. */
    public function test_an_explicit_zero_rate_is_stored(): void
    {
        $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '0',
        ])->assertOk();

        $this->assertSame('0', $this->stored('reward_point'),
            'A merchant who means to award nothing while leaving the programme on must be able to '
            . 'say so, or "omission keeps the rate" would make zero unreachable.');
    }

    /** A posted rate is stored, and is the value a reader serves. */
    public function test_a_posted_rate_is_stored_and_is_what_the_reader_serves(): void
    {
        $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '40',
        ])->assertOk();

        $this->assertSame('40', $this->stored('reward_point'));

        $read = $this->read('/api/admin/getloyalitysetting');
        $read->assertOk();
        $this->assertSame('40', (string) $read->json('data.reward_point'),
            'THE ROW THE READER SERVES IS THE ROW THE WRITER WROTE. `settings` has no unique index, '
            . 'so this is not a tautology: a writer that appended while a reader took the newest, '
            . 'or vice versa, would disagree here.');
    }

    /** A NEGATIVE rate is refused. It had no validation at all, and it is applied to money. */
    public function test_a_negative_rate_is_refused_and_leaves_the_stored_rate_alone(): void
    {
        $response = $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '-50',
        ]);

        $this->assertSame(0, (int) $response->json('status'), $response->getContent());
        $this->assertSame(self::RATE, $this->stored('reward_point'),
            'A rate of -50 made every order on the storefront earn NEGATIVE points, because '
            . '`reward_point` carried no rule whatsoever.');
    }

    /** And a non-numeric rate, which used to be stored as a string a reader then multiplied. */
    public function test_a_non_numeric_rate_is_refused(): void
    {
        $response = $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => 'twenty',
        ]);

        $this->assertSame(0, (int) $response->json('status'), $response->getContent());
        $this->assertSame(self::RATE, $this->stored('reward_point'));
    }

    /**
     * An EMPTY posted rate is an omission, not a zero.
     *
     * Laravel's global `ConvertEmptyStringsToNull` turns `''` into null before any rule runs, so
     * `nullable` is what keeps a client that sends an empty box working at all — and the write then
     * treats it exactly as it treats an absent key.
     */
    public function test_an_empty_posted_rate_leaves_the_stored_rate_alone(): void
    {
        $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '',
        ])->assertOk();

        $this->assertSame(self::RATE, $this->stored('reward_point'));
    }

    // =============================================================================================
    // §C — the write itself. THESE ARE PREMISES: they fail if the raw statement comes back.
    // =============================================================================================

    /**
     * PREMISE — the write runs on THIS engine and does not append a row.
     *
     * Both halves matter and they are different claims. The raw `ON DUPLICATE KEY UPDATE` threw on
     * SQLite (*"General error: 1 near \"DUPLICATE\": syntax error"*), so every case above would be
     * a 500 rather than a false pass; and on MySQL it appended, because `settings` has no unique
     * index for it to conflict on.
     */
    public function test_premise_the_mail_write_runs_on_this_engine_and_does_not_append(): void
    {
        $before = $this->rowsFor('MAIL_HOST');

        $this->save('/api/admin/emailsetting', $this->mailPayload(['mail_host' => 'a.example.test']))->assertOk();
        $this->save('/api/admin/emailsetting', $this->mailPayload(['mail_host' => 'b.example.test']))->assertOk();

        $this->assertSame(1, $before);
        $this->assertSame(1, $this->rowsFor('MAIL_HOST'),
            'TWO SAVES, ONE ROW. `settings` has no unique index (P1-PLT-07 / P1-OWN-11), so the raw '
            . 'ON DUPLICATE KEY UPDATE had no key to conflict on and appended on every save.');
        $this->assertSame('b.example.test', $this->stored('MAIL_HOST'));
    }

    /** The same premise for the loyalty handler, which carried the identical statement. */
    public function test_premise_the_loyalty_write_runs_on_this_engine_and_does_not_append(): void
    {
        $this->save('/api/admin/loyalitysetting', ['loyality_program_enabled' => 'on', 'reward_point' => '11'])->assertOk();
        $this->save('/api/admin/loyalitysetting', ['loyality_program_enabled' => 'on', 'reward_point' => '12'])->assertOk();

        $this->assertSame(1, $this->rowsFor('reward_point'));
        $this->assertSame('12', $this->stored('reward_point'));
    }

    /**
     * PREMISE — where duplicate rows ALREADY exist, the save lands on the one readers serve.
     *
     * The state the raw statement left behind on real installations. A writer that updated the
     * OLDEST row (which `updateOrCreate` does) would report success while the storefront went on
     * reading the stale newest row — and the value here is a money rate.
     */
    public function test_premise_a_loyalty_save_lands_on_the_row_readers_serve_when_duplicates_exist(): void
    {
        $this->seedSettings(['reward_point' => '99']);
        $this->assertSame(2, $this->rowsFor('reward_point'));

        $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '7',
        ])->assertOk();

        $this->assertSame('7', $this->stored('reward_point'),
            'THE NEWEST ROW IS THE ONE READERS SERVE. Setting::putForStore() resolves it; '
            . 'updateOrCreate() would have written the oldest and left this reading 99.');
    }

    /**
     * PREMISE — the tenant comes from the RESOLVED store, not from the payload.
     *
     * `resolveOwnedStore()` has already decided which store this caller may administer; the raw
     * statement then wrote `$request->store_id` anyway. CLAUDE.md §1 records a predicate built
     * from caller-supplied input as the cause of four separate defects.
     *
     * HONESTLY STATED: the two agree TODAY, because `resolveOwnedStore()` is itself keyed on the
     * same `$request->store_id`, so a mutation putting the payload value back **SURVIVES this
     * harness** — measured, and recorded rather than papered over with a case that would only
     * look like evidence. The change is defence in depth against the resolution ever gaining a
     * fallback (a session store, `current_store`), at which point the two values diverge and the
     * raw shape would write the caller's. What this case does prove is that the write is keyed on
     * a store at all and does not touch a second one; the instrument that holds the SOURCE shape is
     * the raw-query tenancy census, not a behaviour test.
     */
    public function test_premise_the_write_is_keyed_on_the_resolved_store(): void
    {
        $other = $this->makeStore($this->merchant);

        $this->save('/api/admin/loyalitysetting', [
            'loyality_program_enabled' => 'on',
            'reward_point' => '31',
        ])->assertOk();

        $this->assertSame('31', $this->stored('reward_point'));
        $this->assertSame(0, DB::table('settings')
            ->where('store_id', $other->id)->where('name', 'reward_point')->count(),
            'ONE STORE\'S SAVE IS ONE STORE\'S ROW.');
    }

    // =============================================================================================
    // §D — the finding. PINNED, NOT FIXED, AND THE DISTINCTION IS DELIBERATE.
    // =============================================================================================

    /**
     * FINDING — `GetEmailSetting()` serves the store's SMTP password in plain text.
     *
     * Recorded rather than changed, and this case is the record. Removing `MAIL_PASSWORD` from the
     * response would break the shipped admin app, whose mail screen pre-fills the box from it; and
     * before this slice the password had to be posted on every save anyway, so withholding it from
     * the read would have made the screen unusable. `mail_password` being `sometimes` removes that
     * dependency and is the precondition for the removal — which is a client-coordinated change,
     * not a quiet one.
     *
     * So the case asserts the CURRENT behaviour. The day it changes, this test says so and whoever
     * changes it reads the paragraph above instead of discovering the Flutter screen is empty.
     */
    public function test_finding_the_mail_read_still_serves_the_password_in_plain_text(): void
    {
        $read = $this->read('/api/admin/getemailsetting');

        $read->assertOk();
        $this->assertSame(1, (int) $read->json('status'), $read->getContent());
        $this->assertSame(self::PASSWORD, (string) $read->json('data.MAIL_PASSWORD'),
            'FINDING, not a defect fixed here: the admin API serves the stored SMTP password so the '
            . 'merchant screen can pre-fill it. See this method\'s docblock for why the removal is '
            . 'a coordinated change and what had to happen first.');
    }

    // =============================================================================================
    // §E — no outbound call. ASSERTED FROM SOURCE, because the container really has egress.
    // =============================================================================================

    /**
     * Neither handler, nor the write beneath them, can reach the network.
     *
     * CLAUDE.md §3: a lane acting on a document that said otherwise sent a fabricated bearer token
     * to a live payment provider. `EmailSetting()` stores SMTP credentials and a reader might
     * reasonably expect it to TEST them; it does not, and this says so from the source rather than
     * from a belief about the container.
     */
    public function test_neither_handler_makes_an_outbound_call(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/Api/DashboardController.php');

        $start = strpos($source, 'public function EmailSetting');
        $end = strpos($source, 'public function GetLoyalitySetting');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertGreaterThan($start, $end);

        $range = substr($source, $start, $end - $start);

        foreach (['curl_exec', 'curl_init', 'Http::', 'file_get_contents', 'Mail::', '->send('] as $call) {
            $this->assertStringNotContainsString($call, $range,
                'These handlers store mail and loyalty settings. Nothing in their range may reach '
                . 'the network: ' . $call . ' appeared.');
        }
    }
}
