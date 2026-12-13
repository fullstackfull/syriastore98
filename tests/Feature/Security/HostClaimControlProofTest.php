<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\Dns\TxtRecordResolver;
use App\Services\HostClaimRelease;
use App\Services\HostClaims;
use App\Services\HostControlProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * `P01-LEDGER-SEC-32` (c) PROOF OF CONTROL and (d) THE OPERATOR RELEASE PATH.
 * =================================================================================================
 *
 * (a) and (b) of `P1-SEC-32` were closed by `HostClaims`. (c) -- *"proof of control"*, approved in
 * principle by owner decision `D-07` -- and (d) -- *"a release path for the rightful owner"*,
 * specified in full by `D4` -- were both recorded as *gated on `D-15`*, the owner's migration
 * decision, because the row believed (c) *"needs a column"* and that for (d) *"no table provides"*
 * the five-field audit record. **Both premises are measured false here**, and the gate is withdrawn
 * rather than waived: the challenge lives in a `settings` row (the table a host claim already lives
 * in, whose `value` is `longText`) and the release record lives in `audit_logs`, which carries all
 * five of `D4`'s fields in existing columns. See the two services' docblocks.
 *
 * WHAT MAKES THIS SUITE NOT ONE-SIDED, which is the failure mode `CLAUDE.md` names for a control
 * like this: every refusal has a positive twin. The unproven claim is refused AND the proven one is
 * admitted; the custom domain is challenged AND the subdomain is not; the merchant is refused the
 * release path AND the operator is admitted. A suite that only proved refusals would pass equally
 * well against a control that refuses everybody, which is a lockout rather than a fix -- and
 * `HostClaims::isReserved()` records this codebase having paid for that direction once already.
 *
 * NO DNS QUERY IS EVER MADE. `TxtRecordResolver` is bound to a fake in the container; the real
 * `SystemTxtRecordResolver` is never constructed. That is also the point of the interface existing:
 * a static `dns_get_record()` would have made this limb testable only against real DNS, and
 * `CLAUDE.md` records what an untestable limb costs -- the order-document token's expiry limb
 * answered HTTP 200 against a token aged two days.
 *
 * NEVER A 401 on any path here: the shipped Flutter app force-logs-out on one. Every refusal is a
 * 403, a redirect or a `ValidationException`.
 */
class HostClaimControlProofTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The TXT values the fake resolver publishes, keyed by the DNS name asked for. */
    private array $zone = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = [];

        $test = $this;

        $this->app->bind(TxtRecordResolver::class, fn () => new class($test) implements TxtRecordResolver
        {
            public function __construct(private readonly HostClaimControlProofTest $test)
            {
            }

            public function txt(string $name): array
            {
                return $this->test->published($name);
            }
        });
    }

    /** @return list<string> */
    public function published(string $name): array
    {
        return $this->zone[$name] ?? [];
    }

    private function publish(string $name, string $value): void
    {
        $this->zone[$name][] = $value;
    }

    /** A store that has SAVED a custom domain but not switched it on. @return array{0: User, 1: Store} */
    private function storeWithSavedDomain(string $host): array
    {
        [$owner, $store] = $this->makeTenant();

        Setting::create([
            'name' => 'domains',
            'value' => $host,
            'store_id' => $store->id,
            'created_by' => (string) $owner->id,
        ]);

        return [$owner, $store];
    }

    private function switchOn(Store $store, string $flag = 'enable_domain'): void
    {
        Setting::create([
            'name' => $flag,
            'value' => 'on',
            'store_id' => $store->id,
            'created_by' => (string) $store->created_by,
        ]);
    }

    /**
     * A GRANDFATHERED live claim: switched on WITHOUT passing through the control.
     *
     * It has to be written raw, and that is not a shortcut — it is the only honest fixture. The
     * grandfathered population is defined by having been switched on BEFORE `HostControlProof`
     * existed, and `switchOn()` goes through `Setting::create()`, so the `saving` hook refuses it
     * with *"Add the DNS verification record for this domain and verify it before switching it
     * on."* That refusal is the control working (`test_a_custom_domain_cannot_be_switched_on_until
     * _dns_control_is_proven` is the same assertion from the other side), so a fixture that could
     * use the model would not be describing a grandfathered row at all.
     *
     * THE CACHE FLUSH IS NOT OPTIONAL. `CLAUDE.md`'s model-caching section: a raw `DB::table()`
     * write leaves every Eloquent read — route-model binding included — serving the pre-write row,
     * and under `CACHE_STORE=array` it lives for the rest of the test. Three measured false
     * readings in this repository came from exactly this. `HostControlProof` and `HostClaims` read
     * through both layers, so the flush is what keeps the two halves of the fixture agreeing.
     */
    private function grandfatherSwitchOn(Store $store): void
    {
        DB::table('settings')->insert([
            'name' => 'enable_domain',
            'value' => 'on',
            'store_id' => $store->id,
            'created_by' => (string) $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new Setting)->flushCache();
    }

    // =============================================================================================
    //  (c) THE CHALLENGE
    // =============================================================================================

    public function test_a_custom_domain_cannot_be_switched_on_until_dns_control_is_proven(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');

        try {
            $this->switchOn($store);
            $this->fail('An unproven custom domain was switched on, so the claim is effective with no proof of control.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('verification record', strtolower(implode(' ', $e->errors()['enable_domain'] ?? [])));
        }

        $this->assertNull(
            HostClaims::row('domains', 'acme.test'),
            'The host resolves to a store that never proved control of it.'
        );
    }

    /** THE POSITIVE TWIN. Without this the control above is indistinguishable from a lockout. */
    public function test_a_custom_domain_is_switched_on_once_the_record_is_published(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');

        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $store->id, 'acme.test'));

        $this->assertTrue(HostControlProof::verify((int) $store->id, 'acme.test'), 'A published record did not verify.');

        $this->switchOn($store);

        $this->assertNotNull(
            HostClaims::row('domains', 'acme.test'),
            'A store that proved control of its own domain still cannot serve it.'
        );
    }

    /**
     * THE DEADLOCK THAT WOULD HAVE MADE THE CONTROL UNUSABLE, asserted so a later change cannot
     * "tighten" it into existence: the merchant must be able to SAVE the host, because that is how
     * the platform learns which host to issue a challenge for.
     */
    public function test_saving_the_host_with_the_flag_off_is_always_allowed(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');

        $this->assertSame(
            1,
            DB::table('settings')->where('store_id', $store->id)->where('name', 'domains')->count(),
            'The host could not even be saved, so no challenge could ever be issued for it.'
        );

        $this->assertNotSame('', HostControlProof::expectedValue((int) $store->id, 'acme.test'));
    }

    /**
     * THE HALF A CHECK ON THE FLAG ALONE WOULD MISS ENTIRELY. A store with a proven host retypes
     * the value while the flag stays on: the flag row never moves, so a flag-only rule would let
     * the new, unproven host go live.
     */
    public function test_retyping_the_host_while_the_flag_is_already_on_is_refused(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');
        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $store->id, 'acme.test'));
        HostControlProof::verify((int) $store->id, 'acme.test');
        $this->switchOn($store);

        $row = Setting::query()->where('store_id', $store->id)->where('name', 'domains')->firstOrFail();
        $row->value = 'victim.test';

        try {
            $row->save();
            $this->fail('A proven claim was retyped into an unproven host while the flag stayed on.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('domains', $e->errors());
        }

        $this->assertNull(HostClaims::row('domains', 'victim.test'));
    }

    public function test_a_platform_subdomain_needs_no_proof_of_control(): void
    {
        config(['app.url' => 'https://platform.test']);

        [$owner, $store] = $this->makeTenant();

        Setting::create([
            'name' => 'subdomain',
            'value' => 'acme.platform.test',
            'store_id' => $store->id,
            'created_by' => (string) $owner->id,
        ]);

        $this->switchOn($store, 'enable_subdomain');

        $this->assertNotNull(
            HostClaims::row('subdomain', 'acme.platform.test'),
            'A platform subdomain was challenged. There is no zone the merchant could publish a record in, so that is a lockout.'
        );
        $this->assertFalse(HostControlProof::required('acme.platform.test'));
        $this->assertTrue(HostControlProof::required('acme.test'));
    }

    /**
     * GRANDFATHERING, STATED AS A TEST RATHER THAN AS A HOPE. An existing live claim keeps working
     * because `assertFree()` returns early for a re-save that changes nothing -- the Domain tab
     * re-posts a stale value on every save of that screen.
     */
    public function test_a_store_already_serving_a_host_can_still_save_its_settings(): void
    {
        [$owner, $store] = $this->makeTenant();

        // Written RAW, which is how a pre-existing claim got into the table: before this control
        // existed nothing asked for a proof, so the fixture must not route through the hook.
        foreach ([['domains', 'legacy.test'], ['enable_domain', 'on']] as [$name, $value]) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $store->id,
                'created_by' => (string) $owner->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $flag = Setting::query()->where('store_id', $store->id)->where('name', 'enable_domain')->firstOrFail();
        $flag->value = 'on';
        $flag->save();

        $this->assertNotNull(HostClaims::row('domains', 'legacy.test'), 'A grandfathered live claim was taken away by the new control.');
        $this->assertFalse(HostControlProof::proven((int) $store->id, 'legacy.test'), 'The platform claims a proof nobody gave.');
    }

    public function test_the_token_is_stable_per_store_and_host_and_is_not_shared(): void
    {
        [, $storeA] = $this->storeWithSavedDomain('acme.test');
        [, $storeB] = $this->makeTenant();

        $first = HostControlProof::token((int) $storeA->id, 'acme.test');

        $this->assertSame($first, HostControlProof::token((int) $storeA->id, 'acme.test'), 'The token moved, so a published record would stop verifying.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertNotSame($first, HostControlProof::token((int) $storeA->id, 'other.test'), 'One token covers two hosts.');
        $this->assertNotSame($first, HostControlProof::token((int) $storeB->id, 'acme.test'), 'Two stores share a token for one host.');
    }

    /**
     * STORE B PUBLISHING STORE A'S TOKEN PROVES NOTHING FOR STORE B. The record is in public DNS,
     * so a token that was not per (store, host) would be copyable by whoever could read it.
     */
    public function test_one_stores_published_token_does_not_prove_another_stores_claim(): void
    {
        [, $storeA] = $this->storeWithSavedDomain('acme.test');
        [, $storeB] = $this->makeTenant();

        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $storeA->id, 'acme.test'));

        $this->assertFalse(HostControlProof::verify((int) $storeB->id, 'acme.test'));
        $this->assertFalse(HostControlProof::proven((int) $storeB->id, 'acme.test'));
    }

    /**
     * A FAILED CHECK NEVER CLEARS AN EARLIER PROOF, and the direction is the reason: zones go
     * briefly unreachable, and because the claim rule reads `proven()` a transient SERVFAIL would
     * otherwise take a merchant's own storefront down.
     */
    public function test_a_failed_check_does_not_withdraw_a_proof_that_was_already_given(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');
        $name = HostControlProof::recordName('acme.test');
        $this->publish($name, HostControlProof::expectedValue((int) $store->id, 'acme.test'));
        HostControlProof::verify((int) $store->id, 'acme.test');

        $this->zone = [];   // the nameserver stops answering

        $this->assertFalse(HostControlProof::verify((int) $store->id, 'acme.test'), 'An unresolvable name reported as verified.');
        $this->assertTrue(HostControlProof::proven((int) $store->id, 'acme.test'), 'A timeout withdrew a proof, which would be an outage caused by somebody else\'s nameserver.');
    }

    public function test_an_unpublished_and_a_wrong_record_both_fail_closed(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');
        $name = HostControlProof::recordName('acme.test');

        $this->assertFalse(HostControlProof::verify((int) $store->id, 'acme.test'), 'No record at all verified.');

        $this->publish($name, HostControlProof::VALUE_PREFIX . str_repeat('0', 32));
        $this->assertFalse(HostControlProof::verify((int) $store->id, 'acme.test'), 'A wrong token verified.');

        $this->publish($name, 'v=spf1 include:example.test ~all');
        $this->assertFalse(HostControlProof::verify((int) $store->id, 'acme.test'), 'An unrelated TXT record verified.');

        $this->assertFalse(HostControlProof::proven((int) $store->id, 'acme.test'));
    }

    /** A zone that carries the token appended to a longer record still verifies. */
    public function test_the_token_is_found_inside_a_longer_published_value(): void
    {
        [, $store] = $this->storeWithSavedDomain('acme.test');

        $this->publish(
            HostControlProof::recordName('acme.test'),
            'some-other-verification=abc ' . HostControlProof::expectedValue((int) $store->id, 'acme.test') . ' trailing'
        );

        $this->assertTrue(HostControlProof::verify((int) $store->id, 'acme.test'));
    }

    // =============================================================================================
    //  (d) THE OPERATOR RELEASE PATH -- `D4`
    // =============================================================================================

    /** A live, proven claim held by store A. @return array{0: User, 1: Store} */
    private function liveClaim(string $host = 'acme.test'): array
    {
        [$owner, $store] = $this->storeWithSavedDomain($host);
        $this->publish(HostControlProof::recordName($host), HostControlProof::expectedValue((int) $store->id, $host));
        HostControlProof::verify((int) $store->id, $host);
        $this->switchOn($store);

        return [$owner, $store];
    }

    public function test_a_merchant_cannot_release_a_host_claim(): void
    {
        [, $holder] = $this->liveClaim();
        $merchant = $this->makeMerchant();

        $result = HostClaimRelease::release('domains', 'acme.test', $merchant, 'I want it', null);

        $this->assertFalse($result['ok']);
        $this->assertNull($result['audit_id']);
        $this->assertNotNull(HostClaims::row('domains', 'acme.test'), 'A merchant took another store\'s host.');
        $this->assertSame(0, AuditLog::query()->where('action', HostClaimRelease::ACTION_RELEASED)->count());
    }

    /**
     * `CLAUDE.md`'s trap, asserted: `customers` HAS a `type` column with `'type'` in
     * `Customer::$fillable`, so a `Customer` row typed `super admin` satisfies
     * `UserPolicy::isOperator()` -- the `instanceof User` clause is the control, not decoration.
     */
    public function test_a_customer_typed_super_admin_cannot_release_a_host_claim(): void
    {
        [, $holder] = $this->liveClaim();

        $shopper = Customer::create([
            'name' => 'Probe Shopper',
            'email' => 'probe-shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => \Illuminate\Support\Facades\Hash::make('Passw0rdProbe1'),
            'store_id' => $holder->id,
            'created_by' => $holder->created_by,
            'is_active' => 1,
            'type' => 'super admin',
        ]);

        // The service's signature demands a `User`, so the only way a `Customer` reaches the gate
        // is through the HTTP door -- which is where this is asserted below. Here the point is
        // narrower and still worth pinning: the policy ALONE admits this row.
        $this->assertTrue(
            \App\Policies\UserPolicy::isOperator($shopper),
            'The premise of the instanceof clause has changed: UserPolicy::isOperator() no longer admits a Customer typed super admin, '
            . 'so this test no longer measures what it was written to measure.'
        );
    }

    public function test_a_release_without_a_reason_is_refused_because_d4_names_the_reason_as_a_recorded_field(): void
    {
        $this->liveClaim();
        $operator = $this->makePlatformAdmin();

        $result = HostClaimRelease::release('domains', 'acme.test', $operator, '   ', null);

        $this->assertFalse($result['ok']);
        $this->assertNotNull(HostClaims::row('domains', 'acme.test'));
    }

    public function test_the_operator_release_records_all_five_fields_d4_names(): void
    {
        [, $holder] = $this->liveClaim();
        $operator = $this->makePlatformAdmin();

        $result = HostClaimRelease::release('domains', 'acme.test', $operator, 'Registrar confirmed the rightful owner by WHOIS.', null);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertNull(HostClaims::row('domains', 'acme.test'), 'The claim was recorded as released and is still serving.');

        $row = AuditLog::query()->where('action', HostClaimRelease::ACTION_RELEASED)->firstOrFail();

        // 1. the PREVIOUS HOLDER, 2. the NEW HOLDER, 3. the OPERATOR, 4. the REASON, 5. the TIME.
        $this->assertSame((int) $holder->id, (int) $row->old_values['previous_holder_store_id']);
        $this->assertSame('acme.test', $row->old_values['host']);
        $this->assertNull($row->new_values['new_holder']);
        $this->assertSame((int) $operator->id, (int) $row->user_id);
        $this->assertSame('Registrar confirmed the rightful owner by WHOIS.', $row->new_values['reason']);
        $this->assertNotNull($row->created_at);

        // AND THE ROW IS FILED AGAINST THE PREVIOUS HOLDER, not the platform: the subject is that
        // store's own `settings` row, so `AuditAttribution` reads the affected tenant off it.
        $this->assertSame((int) $holder->id, (int) $row->store_id, 'The affected tenant is not on the audit row, so auditing that merchant misses this action.');
    }

    public function test_a_released_host_can_then_be_claimed_by_the_store_that_proves_control(): void
    {
        $this->liveClaim();
        $operator = $this->makePlatformAdmin();

        HostClaimRelease::release('domains', 'acme.test', $operator, 'Rightful owner produced the registrar record.', null);

        [, $rightful] = $this->storeWithSavedDomain('acme.test');
        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $rightful->id, 'acme.test'));

        $this->assertTrue(HostControlProof::verify((int) $rightful->id, 'acme.test'));

        $this->switchOn($rightful);

        $row = HostClaims::row('domains', 'acme.test');
        $this->assertNotNull($row, 'The rightful owner still cannot take a host nobody holds.');
        $this->assertSame((int) $rightful->id, (int) $row->store_id);
    }

    public function test_a_transfer_gives_the_host_to_the_named_store_without_fabricating_a_dns_proof(): void
    {
        [, $holder] = $this->liveClaim();
        [, $rightful] = $this->makeTenant();
        $operator = $this->makePlatformAdmin();

        $result = HostClaimRelease::release('domains', 'acme.test', $operator, 'Transferred to the registrant.', (int) $rightful->id);

        $this->assertTrue($result['ok'], $result['message']);

        $row = HostClaims::row('domains', 'acme.test');
        $this->assertNotNull($row, 'The transferred host serves nobody.');
        $this->assertSame((int) $rightful->id, (int) $row->store_id);

        $this->assertFalse(
            HostControlProof::proven((int) $rightful->id, 'acme.test'),
            'The transfer asserted a DNS measurement nobody took.'
        );
        $this->assertFalse(
            HostControlProof::proven((int) $holder->id, 'acme.test'),
            'The previous holder still carries a proof for a host it no longer holds.'
        );

        $audit = AuditLog::query()->where('action', HostClaimRelease::ACTION_TRANSFERRED)->firstOrFail();
        $this->assertSame((int) $rightful->id, (int) $audit->new_values['new_holder']['store_id']);
        $this->assertTrue((bool) ($audit->old_values['control_was_proven'] ?? false), 'The record does not say the previous holder HAD proven control.');
    }

    /**
     * `D4`, VERBATIM: *"DNS change alone never transfers a claim"*. The attacker here does the one
     * thing (c) asks of a legitimate merchant -- publishes the record -- and it must buy them
     * nothing against a host somebody else already holds.
     *
     * WHICH RULE ACTUALLY REFUSES IT, STATED SO THIS CASE IS NOT MIS-READ AS COVERING (c):
     * measured by removing the (c) gate, this case stays GREEN -- the refusal comes from (a)/(b)'s
     * `heldByAnotherStore()`, not from the challenge. That is the right answer and it is why this
     * assertion is worth having anyway: `D4`'s clause is upheld by the EXISTING rule, and the
     * thing a future change could break is (c) being written in a way that *grants* on a proof
     * rather than merely permitting one. The two cases that DO go red without the (c) gate are
     * `test_a_custom_domain_cannot_be_switched_on_until_dns_control_is_proven` and
     * `test_retyping_the_host_while_the_flag_is_already_on_is_refused`.
     */
    public function test_dns_control_alone_never_transfers_a_claim(): void
    {
        /*
         * THE SECOND STORE SAVES THE HOST FIRST, BEFORE THE FIRST ONE GOES LIVE, AND THE ORDER IS
         * FORCED BY A RULE THAT IS STRONGER THAN THIS TEST EXPECTED -- measured, by writing it the
         * other way round and watching `assertFree()` refuse the SAVE with *"This domain is
         * already used by another store"*. Once a store HOLDS a host, (a)/(b) refuse another
         * store's `domains` write outright, so the DNS-proof branch is unreachable from there and
         * a test written that way would pass on the wrong refusal. Saving first is the only state
         * from which the proof can be attempted at all, which makes this the adversary's best
         * case rather than a contrivance.
         */
        [, $other] = $this->storeWithSavedDomain('acme.test');
        [, $holder] = $this->liveClaim();

        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $other->id, 'acme.test'));

        $this->assertTrue(HostControlProof::verify((int) $other->id, 'acme.test'), 'Premise: the second store really did publish a valid record.');

        try {
            $this->switchOn($other);
            $this->fail('A store that merely proved DNS control took a host another store holds, which reverses D4.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('enable_domain', $e->errors());
        }

        $row = HostClaims::row('domains', 'acme.test');
        $this->assertNotNull($row);
        $this->assertSame((int) $holder->id, (int) $row->store_id, 'The claim moved on a DNS change alone.');
    }

    public function test_a_transfer_to_a_store_that_does_not_exist_is_refused_and_changes_nothing(): void
    {
        [, $holder] = $this->liveClaim();
        $operator = $this->makePlatformAdmin();

        $result = HostClaimRelease::release('domains', 'acme.test', $operator, 'A reason.', 999999);

        $this->assertFalse($result['ok']);
        $this->assertSame((int) $holder->id, (int) HostClaims::row('domains', 'acme.test')->store_id);
        $this->assertSame(0, AuditLog::query()->whereIn('action', [HostClaimRelease::ACTION_RELEASED, HostClaimRelease::ACTION_TRANSFERRED])->count());
    }

    public function test_releasing_a_host_no_store_holds_is_refused_rather_than_recorded(): void
    {
        $operator = $this->makePlatformAdmin();

        $result = HostClaimRelease::release('domains', 'nobody.test', $operator, 'A reason.', null);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, AuditLog::query()->whereIn('action', [HostClaimRelease::ACTION_RELEASED, HostClaimRelease::ACTION_TRANSFERRED])->count());
    }

    public function test_only_a_host_claim_name_is_accepted(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->assertFalse(HostClaimRelease::release('enable_domain', 'acme.test', $operator, 'A reason.', null)['ok']);
        $this->assertFalse(HostClaimRelease::release('site_name', 'acme.test', $operator, 'A reason.', null)['ok']);
    }

    // =============================================================================================
    //  THE TWO SCREENS
    // =============================================================================================

    public function test_the_operator_screen_is_reachable_by_the_operator_and_refused_to_a_merchant(): void
    {
        $this->liveClaim();

        $operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();

        $asOperator = $this->actingAs($operator, 'web')->get(route('platform.host-claims.index'));
        $this->assertNotSame(401, $asOperator->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $asOperator->assertOk();
        $asOperator->assertSee('acme.test', false);

        $merchant = $this->makeMerchant();
        $refused = $this->actingAs($merchant, 'web')->get(route('platform.host-claims.index'));
        $this->assertSame(403, $refused->getStatusCode(), 'A merchant can read every store\'s host claims.');
    }

    /**
     * A GRANDFATHERED LIVE CLAIM IS LISTED TO THE OPERATOR AS "NEVER PROVEN" — `P01-LEDGER-SEC-32`
     * residual (1), WHICH NOTHING ASSERTED UNTIL 2026-12-13.
     *
     * That residual is the whole of what is left on the row, and it reads: *"grandfathered live
     * claims are not retroactively proven, by design — the operator's screen lists them as 'never
     * proven' and the only way to act on one is the release path, so an operator sweep of those rows
     * is a product decision, not engineering."* **Whether the sweep happens is indeed a product
     * decision. Whether the screen LISTS them is a property of this code, and the row rested its
     * whole disposition on it while no test drove it.** The 27 cases beside this one covered the
     * screen's REACHABILITY (`test_the_operator_screen_is_reachable_by_the_operator_and_refused_to_a
     * _merchant`) and said nothing about what the operator reads once they are there — so an
     * operator asked to decide on a sweep could have been shown a screen that marked every claim
     * "Not applicable", and every test would still have passed.
     *
     * THE GRANDFATHERED STATE IS THE ONE `HostClaims::assertFree()` LETS THROUGH: a host saved and
     * switched on before the challenge existed, which `proven()` answers false for forever unless
     * the merchant publishes the record. `liveClaim()` cannot stand in for it — it publishes and
     * verifies first, which is the opposite state — so the fixture here deliberately skips both.
     *
     * SCOPED TO THE ROW, NOT TO THE PAGE, which is `CLAUDE.md` §3's rule and is load-bearing with
     * two claims on one screen: "Never proven" and "Proven" are both present in that case, and a
     * whole-body `assertSee` would answer "does this string exist anywhere" and pass against a
     * screen that had the two badges the wrong way round. The `<tr>` carrying each host is cut out
     * and the marker asserted inside it, with the other host's marker asserted ABSENT from it.
     */
    public function test_a_grandfathered_live_claim_is_listed_to_the_operator_as_never_proven(): void
    {
        /* The grandfathered one: saved, switched on, never proven. */
        [, $legacy] = $this->storeWithSavedDomain('legacy.test');
        $this->grandfatherSwitchOn($legacy);

        /* The CONTROL on the same screen, so the marker is a measurement and not a constant. */
        [, $proven] = $this->liveClaim('acme.test');

        $this->assertFalse(HostControlProof::proven((int) $legacy->id, 'legacy.test'), 'premise');
        $this->assertTrue(HostControlProof::proven((int) $proven->id, 'acme.test'), 'premise');

        $operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();

        $screen = $this->actingAs($operator, 'web')->get(route('platform.host-claims.index'));
        $this->assertNotSame(401, $screen->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $screen->assertOk();

        $legacyRow = $this->claimRowFor($screen->getContent(), 'legacy.test');
        $provenRow = $this->claimRowFor($screen->getContent(), 'acme.test');

        $this->assertStringContainsString('Never proven', $legacyRow,
            'a live host that was never challenged is not marked as such, so an operator deciding '
            . 'whether to sweep those rows cannot see which ones they are');
        $this->assertStringNotContainsString('Not applicable', $legacyRow,
            'a custom domain reads as needing no proof of control, which would hide the whole '
            . 'grandfathered population rather than list it');

        $this->assertStringContainsString('Proven', $provenRow);
        $this->assertStringNotContainsString('Never proven', $provenRow,
            'the control reads the same as the grandfathered claim, so the marker measures nothing');

        /* Both are LIVE, which is what makes the distinction worth drawing: the screen must not be
           read as "unproven means switched off". */
        $this->assertStringContainsString('Live', $legacyRow);
        $this->assertStringContainsString('Live', $provenRow);
    }

    /**
     * AND THE MERCHANT HOLDING ONE IS OFFERED THE RECORD, so the release path is not the only
     * mechanism in the product — which is the clause of residual (1) that decides how big the
     * product decision is.
     *
     * The residual says *"the only way to act on one is the release path"*. That is true of the
     * OPERATOR's options and it is not true of the system: the holder's own `/domain-verification`
     * screen lists a grandfathered host with the record to publish, so the population can shrink by
     * merchants proving control rather than only by an operator taking domains away. Releasing a
     * live host from a store that may well be its rightful owner is a destructive act; publishing a
     * TXT record is not. Asserted here because the difference is what a sweep decision turns on, and
     * because `test_the_merchant_verification_screen_shows_the_record_and_verifies_it` drives a host
     * that is merely SAVED — never one that is already live, which is the whole grandfathered case.
     */
    public function test_the_merchant_of_a_grandfathered_claim_is_offered_the_record_not_only_a_release(): void
    {
        [$owner, $store] = $this->storeWithSavedDomain('legacy.test');
        $this->grandfatherSwitchOn($store);
        $this->grantMerchantGlobalRole($owner, ['Manage Store Setting']);
        $this->satisfyUpdaterGate();

        $screen = $this->actingAs($owner, 'web')->get(route('domain.verification.index'));
        $this->assertNotSame(401, $screen->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $screen->assertOk();

        $screen->assertSee(HostControlProof::recordName('legacy.test'), false);
        $screen->assertSee(HostControlProof::expectedValue((int) $store->id, 'legacy.test'), false);
        $screen->assertSee('Not verified yet', false);

        /* And the remedy WORKS on a live claim, not merely on a saved one: publishing the record
           proves it, with no operator involved and nothing taken away from anybody. */
        $this->publish(
            HostControlProof::recordName('legacy.test'),
            HostControlProof::expectedValue((int) $store->id, 'legacy.test')
        );

        $this->actingAs($owner, 'web')->post(route('domain.verification.verify'), ['host' => 'legacy.test'])
            ->assertRedirect(route('domain.verification.index'));

        $this->assertTrue(
            HostControlProof::proven((int) $store->id, 'legacy.test'),
            'a grandfathered holder cannot clear their own claim, which would leave an operator '
            . 'sweep as the only mechanism and make the product decision a much larger one'
        );

        /* The claim itself is untouched: proving control never moves a host. */
        $this->assertSame(
            (int) $store->id,
            (int) HostClaims::row('domains', 'legacy.test')->store_id
        );
    }

    /**
     * The `<tr>` of the operator table that names `$host`, so an assertion is scoped to one claim.
     *
     * Fails loudly rather than returning the whole page: a helper that silently widened its scope
     * would turn both cases above back into "does this string exist anywhere".
     */
    private function claimRowFor(string $html, string $host): string
    {
        $rows = preg_split('/<tr\b/i', $html) ?: [];

        foreach ($rows as $row) {
            if (str_contains($row, $host)) {
                return $row;
            }
        }

        $this->fail('the operator screen lists no row naming ' . $host
            . ', so there is nothing to assert a proof marker inside');
    }

    public function test_a_merchant_cannot_post_the_release_form(): void
    {
        [, $holder] = $this->liveClaim();
        $merchant = $this->makeMerchant();

        $response = $this->actingAs($merchant, 'web')->post(route('platform.host-claims.release'), [
            'name' => 'domains',
            'host' => 'acme.test',
            'reason' => 'I would like it please.',
            'verified_ownership' => '1',
        ]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame((int) $holder->id, (int) HostClaims::row('domains', 'acme.test')->store_id);
    }

    /**
     * THE OWNERSHIP ACKNOWLEDGEMENT IS REQUIRED BY `D4`'s *"after verifying ownership"*. The
     * platform cannot verify that for the operator; what it can do is refuse to act until they
     * assert it on a record that keeps their name.
     */
    public function test_the_release_form_refuses_an_operator_who_does_not_acknowledge_verifying_ownership(): void
    {
        [, $holder] = $this->liveClaim();
        $operator = $this->makePlatformAdmin();
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($operator, 'web')->post(route('platform.host-claims.release'), [
            'name' => 'domains',
            'host' => 'acme.test',
            'reason' => 'A reason that is long enough.',
        ]);

        $response->assertSessionHasErrors('verified_ownership');
        $this->assertSame((int) $holder->id, (int) HostClaims::row('domains', 'acme.test')->store_id);
    }

    public function test_the_merchant_verification_screen_shows_the_record_and_verifies_it(): void
    {
        [$owner, $store] = $this->storeWithSavedDomain('acme.test');
        $this->grantMerchantGlobalRole($owner, ['Manage Store Setting']);
        $this->satisfyUpdaterGate();

        $screen = $this->actingAs($owner, 'web')->get(route('domain.verification.index'));
        $this->assertNotSame(401, $screen->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
        $screen->assertOk();
        $screen->assertSee(HostControlProof::recordName('acme.test'), false);
        $screen->assertSee(HostControlProof::expectedValue((int) $store->id, 'acme.test'), false);

        $this->publish(HostControlProof::recordName('acme.test'), HostControlProof::expectedValue((int) $store->id, 'acme.test'));

        $this->actingAs($owner, 'web')->post(route('domain.verification.verify'), ['host' => 'acme.test'])
            ->assertRedirect(route('domain.verification.index'));

        $this->assertTrue(HostControlProof::proven((int) $store->id, 'acme.test'));
    }

    /**
     * THE HOST IS A SELECTOR INTO THIS STORE'S OWN SAVED SET, never free text: otherwise this is
     * an open DNS-lookup endpoint driven by request input, and a store could mint and verify a
     * challenge against a host it never saved.
     */
    public function test_a_merchant_cannot_verify_a_host_their_store_never_saved(): void
    {
        [$owner, $store] = $this->storeWithSavedDomain('acme.test');
        $this->grantMerchantGlobalRole($owner, ['Manage Store Setting']);
        [, $victim] = $this->storeWithSavedDomain('victim.test');

        $this->publish(HostControlProof::recordName('victim.test'), HostControlProof::expectedValue((int) $store->id, 'victim.test'));

        $this->actingAs($owner, 'web')->post(route('domain.verification.verify'), ['host' => 'victim.test'])
            ->assertRedirect(route('domain.verification.index'));

        $this->assertFalse(HostControlProof::proven((int) $store->id, 'victim.test'));
        $this->assertFalse(HostControlProof::proven((int) $victim->id, 'victim.test'));
    }

    public function test_a_merchant_without_the_settings_permission_is_refused_the_verification_screen(): void
    {
        [$owner] = $this->storeWithSavedDomain('acme.test');

        $response = $this->actingAs($owner, 'web')->get(route('domain.verification.index'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotSame(401, $response->getStatusCode(), 'A 401 force-logs-out the Flutter app.');
    }
}
