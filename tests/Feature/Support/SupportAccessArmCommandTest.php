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
        // KEYED ON THE FIELD NAME, NOT THE VERDICT WORD. This read `'... readable'` until
        // 2026-12-05, when the label became `usable` because "readable" was the wrong question --
        // a relative expression reads perfectly and is still unusable. The config key is the
        // stable part of the line; the adjective is not.
        $this->assertStringContainsString('enforcement_starts_at usable', $output);
        $this->assertStringContainsString('[FAIL] enforcement_starts_at', $output);
        $this->assertStringContainsString('cannot be parsed', $output,
            'the line reports the fault without saying the value could not be parsed, so a reader '
            . 'cannot tell an unreadable value from the relative one next door -- which is the '
            . 'distinction `notReadyReason()` exists to make.');
        $this->assertStringContainsString('unreadable_enforcement_starts_at', $output);
    }

    /**
     * A RELATIVE WINDOW IS REFUSED AND NAMED FOR WHAT IT IS, NOT FOR A TYPO.
     *
     * `+14 days` reads perfectly and is the natural thing to write for "a fortnight's grace". It
     * used to be accepted: `Carbon::parse()` resolved it against the moment of each call, so the
     * window never closed, the mode read GRACE for ever and this command printed a plausible ISO
     * instant for a start that would never arrive. It is now NOT READY with its own reason, so the
     * operator is told to write the date it falls on rather than sent hunting for a typo.
     *
     * The fixture above (`two weeks from Tuesday`) is the OTHER case, measured: `strtotime()`
     * reads it from neither base, so it is unreadable rather than relative, and the two reasons
     * stay apart.
     */
    public function test_it_names_a_relative_window_as_relative_rather_than_unreadable(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', '+14 days');

        [$exit, $output] = $this->arm();

        $this->assertSame(1, $exit,
            'the command recommended the flip with a start instant that moves forward on every '
            . 'request, so enforcement would never have begun.');

        $this->assertStringContainsString('relative_enforcement_starts_at', $output,
            'the reason did not name the value as relative, so whoever reads it looks for a typo '
            . 'in a value that has none.');

        // THE PRECONDITION LINE AND THE WINDOW BLOCK ARE TWO PLACES AND BOTH WERE WRONG.
        // `configuredStartIsUnreadable()` is TRUE for a relative value as well, so the precondition
        // printed `cannot be parsed: '+14 days'`; and `parseConfiguredStart()` answers null, so the
        // window block fell through to "none" and said enforcement would be IMMEDIATE -- the
        // opposite of the truth, since a relative value leaves the mechanism NOT READY and nothing
        // refused. Found by an independent review AFTER the predicate had been fixed, which is the
        // lesson: fixing the reason code does not fix the report that asks a different question.
        $this->assertStringContainsString('is RELATIVE', $output,
            'the precondition line does not say the value is relative, so it sends the operator '
            . 'to hunt a typo in a value that parses perfectly well.');

        $this->assertStringNotContainsString('cannot be parsed', $output,
            'the precondition line still reports a relative value as unparseable.');

        $this->assertStringContainsString('CONFIGURED WINDOW                  unusable', $output);

        $this->assertStringNotContainsString('enforcement is IMMEDIATE', $output,
            'the window block told the operator enforcement would be immediate from a value that '
            . 'makes the mechanism NOT READY, so nothing would have been refused at all.');

        $this->assertStringNotContainsString('READY.', $output);
    }

    /**
     * THE REPORT SAYS WHICH DOOR THE FLIP DOES NOT COVER, AND HOW FAR THAT DOOR REACHES.
     *
     * `StoreController::changeStore()` consults no grant, so the flip governs the impersonation
     * door alone. The config file's own heading claimed both until 2026-12-05, and an operator
     * reading a READY report would otherwise reasonably believe the flip closes every route into a
     * merchant's data.
     *
     * AND THE FIRST VERSION OF THIS DOCBLOCK AND OF THE REPORT BOTH SAID THE DOOR IS *"constrained
     * to stores the caller owns"*, WHICH IS FALSE FOR THE READER. An independent review of this
     * slice caught it the same day: the `where('created_by', $root)` limb in `changeStore()` sits
     * inside `if ($user->type !== 'super admin')`, so for the platform operator — the only
     * principal a support-access report is written for — it is skipped by design and any store on
     * the platform resolves. `POST change-store/{id}` is an ordinary authenticated panel route, so
     * it needs no impersonation to reach, and it writes `users.current_store`: the discriminator
     * every `where('store_id', getCurrentStore())` read uses. Understating it is how a reader comes
     * to believe the ungated door does not matter, which is the same failure as overstating the
     * flip's reach, in the opposite direction.
     *
     * The assertions therefore pin BOTH halves — that the door is named, and that the report says
     * the operator is not constrained there — and they are keyed on the ROUTE rather than on the
     * method name, because the wording of the paragraph changed once already and the path did not.
     */
    public function test_the_ready_report_names_the_door_the_flip_does_not_cover(): void
    {
        $output = $this->armOutput();

        $this->assertStringContainsString('WHAT THIS FLIP DOES NOT COVER', $output);

        $this->assertStringContainsString('change-store', $output,
            'the report does not name the ungated door. Whoever takes this decision needs to know '
            . 'that store-switching is not governed by it, in the place the decision is taken.');

        $this->assertStringContainsString('any', $output);
        $this->assertStringContainsString('super admin', $output,
            'the report names the ungated door but not the fact that the created_by predicate is '
            . 'skipped for the operator reading it, so it reads as a door they could only open '
            . 'onto their own stores. That is the understatement the review refused.');

        $this->assertStringContainsString('users.current_store', $output,
            'the report does not say what the switch WRITES, which is the tenant discriminator — '
            . 'without it "switch stores" sounds like a view filter rather than a way into '
            . 'another merchant\'s data.');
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
