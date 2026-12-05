<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use App\Support\Audit\RecordImpersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;

/**
 * `IAM-004` — «سجل تدقيق مركزي واستجابة للحوادث.» *A central audit log and incident response.*
 *
 * THE GAP THIS CLOSES WAS WRITTEN DOWN IN THIS REPOSITORY AND NEVER FIXED.
 * `App\Services\OperatorCatalogueWrite`'s own docblock states it:
 *
 *   > *"That would be acceptable if impersonation were attributable. It is not: no catalogue write
 *   > is audit-logged anywhere in this application. … So a price edited while impersonating is
 *   > indistinguishable in the record from one the merchant made themselves."*
 *
 * and `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §2 records `IAM-004` as done for the
 * operator's own sessions and for approval transitions, with **catalogue writes** as the remainder.
 *
 * WHAT WAS MEASURED, AND WHY IT IS WORSE THAN "NOT LOGGED".
 * `AuditLog::record()` resolves its actor as `auth('web')->user()` — and `lab404`'s
 * `ImpersonateManager::take()` calls `quietLogin($to)`, so during an impersonated session that
 * guard IS THE MERCHANT. Every one of the 38 `AuditLog::record()` call sites therefore filed an
 * operator's action under the merchant's name, with nothing in the row to say an operator was
 * driving. The trail did not merely omit the operator: it positively asserted the merchant, which
 * is the kind of record that gets believed.
 *
 * `RecordImpersonation` logs that an impersonation STARTED and ENDED. That is a bracket, not an
 * attribution: it cannot tell you which of the writes between those two rows were the operator's,
 * and on a shared `audit_logs` table the bracket for one operator interleaves with every other
 * actor's rows.
 *
 * WHY THE OPERATOR GOES IN `new_values` AND NOT IN A NEW COLUMN. Measured, and the answer is not
 * convenience: `audit_logs` is one of GATE F's tables, so its structure is a MEASUREMENT of
 * production held in `App\Support\Database\GateFProductionSchema`, and
 * `GateFSchemaGuard::differences()` reports an EXTRA column as an incompatibility and
 * `assertCompatible()` throws on it. Adding one would redden
 * `tests/Support/Security/bin/verify-gate-f-migrations-on-mysql.php`, which compares a freshly
 * migrated database against that measurement — i.e. the schema change would have to go through
 * GATE F, which exists precisely so that nobody does it in passing. `new_values` is a nullable
 * JSON bag that already carries non-diff context on this table (`ThemeVersionController` writes
 * `['theme' => …, 'reason' => …]` into it), no surface renders it as a before/after diff
 * (measured: zero reads in `app/Http`, `app/DataTables` and `resources/views`), and the key is a
 * single documented constant so the trail has one spelling to query.
 *
 * TWO PROPERTIES THE ROW MUST KEEP, each with a case below: `user_id` still names the EFFECTIVE
 * principal, because every existing reader means "whose session did this" by it and silently
 * changing that would rewrite the meaning of rows already in the table; and an ordinary merchant
 * action must gain NOTHING, or the marker stops meaning anything.
 */
class AuditTrailAttributesAnImpersonatedWriteTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();
        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        (new User)->flushCache();

        /* The grant mechanism is not what this file measures, and an enforced refusal would stop
           the impersonation before any write could happen. `SupportAccessEnforcementTest` owns
           that half. */
        config()->set('support_access.enforce', false);

        $this->assertTrue($this->operator->canImpersonate(),
            'PREMISE: the operator cannot impersonate, so nothing below drives the real door.');
        $this->assertTrue($this->merchant->canBeImpersonated(),
            'PREMISE: the merchant is not impersonable.');
    }

    /** Drive the REAL door, so the session this test reads is the one the product produces. */
    private function impersonate(): void
    {
        $this->actingAs($this->operator)
            ->get(route('login.with.admin', Crypt::encrypt($this->merchant->id)))
            ->assertRedirect('dashboard');

        $this->assertSame((int) $this->merchant->id, (int) auth('web')->id(),
            'PREMISE: the impersonation did not take, so the attribution below is not being '
            . 'measured against an impersonated session at all.');
    }

    private function rowFor(string $action): ?AuditLog
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', $action)->first();
    }

    /**
     * THE DEFECT: A WRITE MADE WHILE IMPERSONATING NAMED ONLY THE MERCHANT.
     *
     * `catalogue.price_changed` is used as a representative action rather than a special case: the
     * marker is added by `AuditLog::record()` itself, so it applies to all 38 call sites at once
     * and a test keyed to one of them would under-state what changed.
     */
    public function test_a_write_made_while_impersonating_names_the_operator_who_was_driving(): void
    {
        $this->impersonate();

        AuditLog::record('catalogue.price_changed', $this->store, ['price' => 10], ['price' => 1]);

        $row = $this->rowFor('catalogue.price_changed');

        $this->assertNotNull($row, 'no audit row was written at all');

        $this->assertSame((int) $this->operator->id, $row->new_values[AuditLog::IMPERSONATED_BY] ?? null,
            'the audit row does not name the operator who was driving the session. Before this '
            . 'marker existed the row said the MERCHANT changed their own price, which is a '
            . 'positively false attribution rather than a missing one -- `OperatorCatalogueWrite`\'s '
            . 'docblock records that this is why impersonation is not the "explicit and specific '
            . 'delegation" the owner\'s decision asks for.');
    }

    /**
     * AND THE VALUES THE ACTION REALLY CHANGED SURVIVE BESIDE IT.
     *
     * The marker shares `new_values` with the payload, so the one way this change could do harm is
     * by displacing it. Driven with a non-empty `$newValues` for exactly that reason.
     */
    public function test_the_marker_does_not_displace_the_values_the_action_changed(): void
    {
        $this->impersonate();

        AuditLog::record('catalogue.price_changed', $this->store, ['price' => 10], ['price' => 1]);

        $row = $this->rowFor('catalogue.price_changed');

        $this->assertSame(1, $row->new_values['price'] ?? null,
            'the recorded new value was lost, so the marker overwrote the payload it travels with');
        $this->assertSame(['price' => 10], $row->old_values,
            'the recorded old value was altered; the marker must not touch old_values at all');
    }

    /**
     * A CALLER CANNOT FORGE OR ERASE THE ATTRIBUTION BY PASSING THE MARKER'S OWN KEY.
     *
     * This is the operand order of `[marker] + $newValues`, and it is the direction a security
     * marker has to fail in. PHP's `+` keeps the LEFT-hand value where a key is in both arrays, so
     * the session-derived id wins over anything the call site supplies. An earlier version of the
     * comment beside that line claimed the opposite — that the caller's key would win — which would
     * have made the marker spoofable by any of the 38 call sites and described it as a feature.
     *
     * Both halves are asserted, because "the marker is present" alone passes while a caller is
     * quietly overwriting it with a different operator's id.
     */
    public function test_a_caller_cannot_overwrite_the_impersonation_marker_with_its_own_payload(): void
    {
        $this->impersonate();

        AuditLog::record('catalogue.price_changed', $this->store, [], [
            AuditLog::IMPERSONATED_BY => 999999,
            'price' => 1,
        ]);

        $row = $this->rowFor('catalogue.price_changed');

        $this->assertSame($this->operator->id, $row->new_values[AuditLog::IMPERSONATED_BY] ?? null,
            'a caller overwrote the impersonation marker with its own value. The marker is derived '
            . 'from the session and must not be forgeable from a payload: a call site could then '
            . 'name somebody else as the operator who was driving, which is a false record rather '
            . 'than a missing one.');

        $this->assertSame(1, $row->new_values['price'] ?? null,
            'the colliding key cost the caller its other values, so the union was not taken');
    }

    /**
     * `user_id` STILL NAMES THE EFFECTIVE PRINCIPAL, WHICH IS THE HALF A REWRITE WOULD BREAK.
     *
     * Setting `user_id` to the operator instead would look more truthful and would silently change
     * what every existing row and every existing reader of this column means. The marker is
     * ADDITIVE: `user_id` answers "whose session", the marker answers "who was driving it", and a
     * reader needs both.
     */
    public function test_the_actor_column_is_not_quietly_repointed_at_the_operator(): void
    {
        $this->impersonate();

        AuditLog::record('catalogue.price_changed', $this->store);

        $row = $this->rowFor('catalogue.price_changed');

        $this->assertSame((int) $this->merchant->id, (int) $row->user_id,
            '`audit_logs.user_id` was repointed at the operator. That changes the meaning of a '
            . 'column every existing row already uses, so the operator is recorded ALONGSIDE the '
            . 'effective principal rather than instead of it.');
    }

    /**
     * AN ORDINARY MERCHANT ACTION GAINS NOTHING — otherwise the marker means nothing.
     *
     * This is the assertion that makes the first one informative. A marker present on every row
     * would satisfy a "names the operator" test while telling a reader of the trail nothing at all.
     *
     * A WRONG-FIX CONTROL, NOT A REVERT DETECTOR: with the marker removed entirely this case still
     * passes, because an unmarked row is what it asserts. It earns its place by failing the
     * OPPOSITE mistake — a marker written unconditionally. The same is true of
     * `test_the_actor_column_is_not_quietly_repointed_at_the_operator`. Named so that a coverage
     * claim does not count either of them among the cases that prove the fix.
     */
    public function test_an_ordinary_merchant_action_carries_no_impersonation_marker(): void
    {
        $this->actingAs($this->merchant);

        AuditLog::record('catalogue.price_changed', $this->store, [], ['price' => 1]);

        $row = $this->rowFor('catalogue.price_changed');

        $this->assertArrayNotHasKey(AuditLog::IMPERSONATED_BY, (array) $row->new_values,
            'a merchant acting as themselves was marked as impersonated. A marker that appears on '
            . 'every row distinguishes nothing, and would make the trail claim an operator was '
            . 'involved in actions no operator took.');

        $this->assertSame((int) $this->merchant->id, (int) $row->user_id);
    }

    /**
     * A ROW WITH NO VALUES AT ALL STILL CARRIES THE MARKER, AND STILL READS AS AN ABSENCE OF
     * VALUES.
     *
     * `AuditLog::record()` stores `$newValues ?: null`, so for the many call sites that pass no
     * values the bag was NULL. The marker has to create the bag in that case — and this pins the
     * consequence a reader needs to know: a marked row's `new_values` is no longer null, so code
     * that treated "null new_values" as "nothing recorded" must ask about the payload keys.
     */
    public function test_a_valueless_action_taken_while_impersonating_is_still_attributed(): void
    {
        $this->impersonate();

        AuditLog::record('user_password_reset', $this->merchant);

        $row = $this->rowFor('user_password_reset');

        $this->assertSame((int) $this->operator->id, $row->new_values[AuditLog::IMPERSONATED_BY] ?? null,
            'a call site that passes no values -- `user_password_reset` is a real one -- lost the '
            . 'attribution, which is precisely the kind of action it matters most for');

        $this->assertNull($row->old_values,
            'old_values must stay null for an action that recorded none');
    }

    /**
     * THE EXPLICIT-ACTOR PATH IS NOT DOUBLE-MARKED.
     *
     * `RecordImpersonation` passes the operator as `$actor` because the guard holds the merchant at
     * listener time. Those two rows ALREADY name the operator in `user_id`, so marking them as
     * "impersonated by" the same person would be noise that reads as a nested impersonation.
     */
    public function test_the_impersonation_bracket_rows_are_not_marked_as_impersonated_writes(): void
    {
        $this->impersonate();

        $started = $this->rowFor(RecordImpersonation::STARTED);

        $this->assertNotNull($started, 'the pre-existing impersonation audit row was lost');
        $this->assertSame((int) $this->operator->id, (int) $started->user_id,
            'PREMISE: the bracket row no longer names the operator in user_id');

        $this->assertArrayNotHasKey(AuditLog::IMPERSONATED_BY, (array) $started->new_values,
            'the impersonation_started row is marked as having been made under impersonation by '
            . 'the very operator it already names, which reads as a nested impersonation that did '
            . 'not happen');
    }

    /**
     * THE TWO KINDS OF EXPLICIT ACTOR, WHICH THE FIRST VERSION OF THIS FIX COULD NOT TELL APART.
     *
     * `record()` used to skip the whole lookup whenever a caller passed `$actor`, on the reasoning
     * that such a caller "already knows who acted". That is true of `RecordImpersonation`, which
     * passes the OPERATOR — and false of a caller that merely re-read the same `web` guard the
     * marker exists to correct, which during impersonation hands it THE MERCHANT.
     *
     * The second kind is not hypothetical. `OrderRefundController::recordCorrection()` does
     * `$actor = auth('web')->user()` and passes it through `RefundRecordCorrection::record()`, and
     * `KycVerificationController`'s handlers do `Auth::guard('web')->user()` and pass it to
     * `KycAccessLog`. A money correction and an identity-document read, both filed under the
     * merchant with no marker — and once most rows carry one, a MISSING marker reads as positive
     * evidence that the merchant acted alone. That is why this case drives the real shape rather
     * than asserting on the condition.
     */
    public function test_a_caller_that_merely_re_read_the_web_guard_does_not_suppress_the_marker(): void
    {
        $this->impersonate();

        /* EXACTLY what `OrderRefundController::recordCorrection()` and the eight KYC handlers do:
           read the guard, pass the result on. During impersonation this IS the merchant. */
        $reReadFromTheGuard = auth('web')->user();

        $this->assertSame((int) $this->merchant->id, (int) $reReadFromTheGuard->id,
            'PREMISE: the web guard does not hold the merchant during impersonation, so this case '
            . 'is not driving the shape it was written for');

        AuditLog::record('refund.record_corrected', $this->merchant, [], ['reason' => 'x'],
            $reReadFromTheGuard);

        $row = $this->rowFor('refund.record_corrected');

        $this->assertSame((int) $this->operator->id, $row->new_values[AuditLog::IMPERSONATED_BY] ?? null,
            'a caller that passed the MERCHANT it had just re-read from the web guard suppressed '
            . 'the marker. That is the money-correction and KYC-read case: the row names the '
            . 'merchant, carries no marker, and therefore asserts the merchant acted alone.');

        $this->assertSame((int) $this->merchant->id, (int) $row->user_id,
            'user_id must still be the effective principal the caller named');
    }

    /**
     * AND THE SUPPRESSION THAT IS CORRECT STILL HAPPENS, driven through a caller rather than
     * through `RecordImpersonation`'s own rows, so the rule is pinned independently of that class.
     */
    public function test_a_caller_that_names_the_impersonator_itself_is_not_marked(): void
    {
        $this->impersonate();

        AuditLog::record('operator.did_something', $this->merchant, [], [], $this->operator);

        $row = $this->rowFor('operator.did_something');

        $this->assertSame((int) $this->operator->id, (int) $row->user_id,
            'PREMISE: the explicitly named actor was not recorded');

        $this->assertArrayNotHasKey(AuditLog::IMPERSONATED_BY, (array) $row->new_values,
            'a caller that named the OPERATOR as the actor had its row marked "impersonated by" '
            . 'that same operator, which reads as a nested impersonation that did not happen. '
            . '`TwoPersonApproval` and `OperatorSessionAudit` are the real callers of this shape.');
    }
}
