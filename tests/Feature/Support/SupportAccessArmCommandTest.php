<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessEnforcement;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `php artisan support:access-arm` — THE BOOTSTRAP PATH, AND THE PRECONDITIONS IT MUST NOT GET WRONG.
 * =================================================================================================
 *
 * `SUPPORT-004` (b). The command exists so that switching enforcement on is an informed act rather
 * than a leap: it resolves the mode, checks that the mechanism can be honoured, and prints the two
 * env lines. It ARMS NOTHING — the flip is owner question 1 — so what it must get right is the
 * ADVICE, and advice is exactly the thing a test is usually not written for.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE PRECONDITION LINES ARE ASSERTED INDIVIDUALLY, WITH A MEASURED REASON
 * -------------------------------------------------------------------------------------------------
 *
 * The operator-surface check was first written as `str_starts_with($name, 'support-access.operator')`
 * and matched NOTHING: the merchant's route is `support-access.index` and the operator's is
 * `platform.support_access.*` — a hyphen in one and an underscore in the other, in the same
 * feature. So a plausible-looking prefix reported `[FAIL] operator request/approval surface routed`
 * against a surface that is routed, tested and working.
 *
 * **A PRECONDITION THAT FAILS CLOSED ON ITS OWN TYPO IS WORSE THAN NO PRECONDITION**, because this
 * one's output is a recommendation about a security control: it would have told a reader the
 * mechanism was not ready to enforce, indefinitely, for a reason that was never true. Each line is
 * therefore asserted by name, in both directions where a direction exists.
 */
class SupportAccessArmCommandTest extends SecurityTestCase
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

        config()->set('support_access.enforce', false);
        config()->set('support_access.enforcement_starts_at', null);
        config()->set('support_access.max_duration_minutes', 1440);

        $this->requireTable('support_access_grants');
    }

    /**
     * `Artisan::call()`, NOT `$this->artisan()->run()`.
     *
     * The latter captures into the `PendingCommand`'s own buffer, so `Artisan::output()` answers an
     * EMPTY STRING — and `assertStringNotContainsString('[FAIL]', '')` passes. Measured: all seven
     * cases here failed on their positive assertions while the one negative assertion, the most
     * important in the file, would have passed against no output at all. Every case below asserts
     * something POSITIVE about the text for that reason.
     *
     * @return array{0: int, 1: string}
     */
    private function arm(array $arguments = []): array
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('support:access-arm', $arguments);

        return [$exit, \Illuminate\Support\Facades\Artisan::output()];
    }

    private function armOutput(): string
    {
        return $this->arm()[1];
    }

    /**
     * EVERY PRECONDITION PASSES ON A READY MECHANISM — the case the typo above would have failed.
     *
     * `[FAIL]` must not appear at all. Asserted as the absence of the marker rather than as four
     * `[ ok ]` strings, because a fifth precondition added later is then covered too: a new check
     * that fails on a healthy tree reddens here instead of quietly discouraging the flip.
     */
    public function test_the_preconditions_pass_on_a_ready_mechanism(): void
    {
        $output = $this->armOutput();

        $this->assertStringNotContainsString(
            '[FAIL]',
            $output,
            'a precondition of `support:access-arm` fails on a tree where the migration is applied '
            . 'and both surfaces are routed. Its output is a recommendation about a security '
            . 'control, so a precondition that fails closed on its own mistake tells the reader '
            . 'the mechanism cannot be enforced for a reason that is not true.'
        );
        $this->assertStringContainsString('merchant consent surface routed', $output);
        $this->assertStringContainsString('operator request/approval surface routed', $output);
        $this->assertStringContainsString('READY.', $output);
    }

    /** The recommendation names BOTH keys. One without the other is the lockout or a no-op. */
    public function test_it_recommends_both_env_lines_together(): void
    {
        $output = $this->armOutput();

        $this->assertStringContainsString('SUPPORT_ACCESS_ENFORCE=true', $output);
        $this->assertStringContainsString(
            'SUPPORT_ACCESS_ENFORCEMENT_STARTS_AT=',
            $output,
            'the command recommended switching enforcement on WITHOUT a grace window. That is the '
            . 'immediate-enforcement case, which is precisely the first-deploy lockout SUPPORT-004 '
            . '(b) gives as the reason enforcement ships off.'
        );
    }

    /** The window it prints is a real future instant, not a duration somebody must anchor. */
    public function test_the_recommended_window_is_a_future_instant(): void
    {
        [, $output] = $this->arm(['--grace-days' => 3]);

        preg_match('/SUPPORT_ACCESS_ENFORCEMENT_STARTS_AT=(\S+)/', $output, $m);

        $this->assertNotEmpty($m, 'the command printed no resolvable start instant');

        $instant = \Illuminate\Support\Carbon::parse($m[1]);

        $this->assertTrue(
            $instant->isFuture(),
            'the recommended enforcement start is not in the future, so following the advice '
            . 'enforces immediately and the window buys nothing'
        );
        $this->assertTrue($instant->lessThan(now()->addDays(4)));

        // And the value it prints really produces a GRACE mode, rather than merely parsing.
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', $m[1]);

        $this->assertSame(
            SupportAccessEnforcement::GRACE,
            SupportAccessEnforcement::mode(),
            'the instant the command recommends does not actually produce a grace window when it '
            . 'is set, so the advice is wrong in the one way nobody would check'
        );
    }

    // =============================================================================================
    //  NOT READY -- and the exit code, so a deploy step can gate on it
    // =============================================================================================

    public function test_it_refuses_to_recommend_the_flip_while_the_schema_is_absent(): void
    {
        Schema::drop('support_access_approvals');
        Schema::drop('support_access_grants');

        [$exit, $output] = $this->arm();

        $this->assertSame(1, $exit, 'the command reported success with the mechanism undeployable');
        $this->assertStringContainsString('NOT READY', $output);
        $this->assertStringNotContainsString(
            'SUPPORT_ACCESS_ENFORCE=true',
            $output,
            'the command recommended switching enforcement on while the grant schema was absent -- '
            . 'SUPPORT-004 (c) records that as production\'s state, so this is the advice that '
            . 'would actually have been followed.'
        );
    }

    /**
     * A MISTYPED WINDOW IS REPORTED, NOT PARSED INTO SOMETHING.
     *
     * The command is the place a typo is meant to be caught, because every other consequence of one
     * is quiet: the mechanism goes not-ready, support keeps working, and only an audit row says so.
     */
    public function test_it_names_an_unreadable_window_as_the_reason(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', 'two weeks from Tuesday');

        [$exit, $output] = $this->arm();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('enforcement_starts_at readable', $output);
        $this->assertStringContainsString('unreadable_enforcement_starts_at', $output);
    }

    /**
     * AN EMPTY GRANT TABLE DOES NOT BLOCK ARMING, and this is the case the whole slice is about.
     *
     * Requiring a live grant before enforcement could be armed would restate the circular objection
     * that kept `enforce` off: no grant can be consented to before merchants are asked, and
     * merchants are asked once enforcement makes support request access. The count is REPORTED so
     * the reader knows how many merchants meet the grace window on day one, and it gates nothing.
     */
    public function test_an_empty_grant_table_does_not_block_arming(): void
    {
        [$exit, $output] = $this->arm();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('READY.', $output);
        $this->assertStringContainsString('live consented grants            0', $output);
    }

    /** And a live grant is counted through the gate's own predicate, not a second definition. */
    public function test_a_live_consented_grant_is_counted_and_an_expired_one_is_not(): void
    {
        $live = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'The merchant asked for help with their checkout.',
            60
        );
        SupportAccessGrants::consent($live, $this->merchant);

        // Consented, then run out: live by consent, not live by time.
        $expired = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::ORDERS,
            'An older conversation that has since ended.',
            60
        );
        SupportAccessGrants::consent($expired, $this->merchant);
        $expired->timestamps = false;
        $expired->forceFill(['expires_at' => now()->subHour()])->save();

        $output = $this->armOutput();

        $this->assertStringContainsString(
            'live consented grants            1',
            $output,
            'the live-grant count does not agree with SupportAccessGate::grantIsActive(). A second '
            . 'definition of "active" would drift from the door\'s, and the command would report a '
            . 'readiness its own door disagreed with.'
        );
        $this->assertStringContainsString('grants of any state              2', $output);
    }
}
