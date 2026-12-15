<?php

namespace Tests\Unit\Security;

use App\Services\StoreSettingsAccess;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P2.5-E-02` / D-42.2 — THE CLOSURE RECORD, AND THE ROW'S GAP WAS STALE.
 * =================================================================================================
 *
 * The owner's decision, verbatim from `PHASE-2.5-DECISION-REGISTER.md` D-42.2:
 *
 *     the ungated settings writer — APPROVED, using the EXISTING merchant settings policy. No new
 *     permission model, no WorkDo behaviour change. Also *investigate and report*
 *     `WebhookController` and `PixelFieldsController` without silently widening authorization.
 *
 * The traceability row read: "Not established from code in this pass. I did not locate a ledger row
 * or report that closes D-42.2 with a measurement… The investigation of WebhookController and
 * PixelFieldsController is not reported anywhere I found."
 *
 * BOTH HALVES WERE ALREADY DELIVERED. What was missing is that nothing ties them to the decision
 * id, which is why a reader looking for "D-42.2" found nothing — `grep -rn "D-42.2"` over `app/`
 * and `docs/development/phase-2.5/` returns ZERO hits outside the register itself. The work is
 * there under its own labels:
 *
 *   - the settings writer is gated by `App\Services\StoreSettingsAccess` (labelled P1-SEC-18 F5 /
 *     P1-SEC-27), the EXISTING policy, used by the named web handlers and their admin-API twins
 *     "so the two doors cannot drift apart";
 *   - the investigation D-42.2 asked for is written in full in
 *     `PixelFieldsController::callerOwnsPixel()`'s docblock (labelled P2.5-PKG-B) — including a
 *     correction the tenant-authz review forced, that a pixel permission DOES exist — and the
 *     `WebhookController` half in that controller's P1-SEC-33 notes.
 *
 * SO THIS FILE DOES NOT RE-DO THE WORK. It asserts the three things D-42.2 can be judged on, so
 * that "already delivered" stops being a claim a reader has to take on trust:
 *
 *   1. the gate is the EXISTING policy and asks the operator FIRST (no new permission model);
 *   2. neither named controller's authorization was WIDENED — measured as zero permission checks
 *      in either, which is also exactly what the report says, so report and code agree;
 *   3. every id-taking method in both is tenant-guarded, which is what the P2.5-PKG-B and
 *      P1-SEC-33 work actually changed, and is the half that WAS a defect.
 *
 * AND ONE CITATION WAS STALE, which is why the convention is to cite a method. `callerOwnsPixel()`
 * said the resource route was at `routes/web.php:685`; it is at 766 — wrong by 81. Corrected to
 * name the declaration. The sibling citation of Marketing's `PermissionTableSeeder:46` was
 * CHECKED and was right, and is still de-lined, because a citation that is right today is the one
 * that goes stale silently.
 */
class D422SettingsWriterAndReportTest extends TestCase
{
    use StripsSourceComments;

    private const WEBHOOK = 'app/Http/Controllers/WebhookController.php';
    private const PIXEL = 'app/Http/Controllers/PixelFieldsController.php';
    private const POLICY = 'app/Services/StoreSettingsAccess.php';

    /**
     * LIMB 1. "using the EXISTING merchant settings policy. No new permission model."
     *
     * The policy's own permission constants are the EXISTING names, and the class asks the
     * operator first because Laratrust here has no super-admin bypass — `isAbleTo()` alone
     * REFUSES the platform operator, so a gate that asked the permission first would lock the
     * operator out of every store's settings.
     */
    public function test_the_settings_gate_is_the_existing_policy_and_asks_the_operator_first(): void
    {
        $this->assertSame(
            'Manage Setting',
            StoreSettingsAccess::PERMISSION,
            'the settings gate no longer asks the EXISTING `Manage Setting` permission. D-42.2 '
            . 'approved the existing policy and forbade a new permission model.'
        );
        $this->assertSame(
            'Manage Store Setting',
            StoreSettingsAccess::STORE_PERMISSION,
            'the separate "Store Setting" permission has moved. The two are deliberately distinct: '
            . 'a role holding only the store-setting one must not be handed the SMTP password.'
        );

        /* SCOPED TO `permits()`, THE METHOD THAT DECIDES. A first draft used `strpos` over the
           whole file and failed: the file holds several methods and the first `isAbleTo(` in it
           belongs to `permitsStoreScreen()`, a line ABOVE `permits()`. An ordering assertion over
           a whole file compares two unrelated occurrences. */
        $source = $this->sourceWithoutComments(self::POLICY);

        $this->assertSame(
            1,
            preg_match('/function permits\(\?User \$user\): bool.*?\n    \}/s', $source, $m),
            self::POLICY . ' has no permits() method, so the ordering below measures nothing'
        );
        $gate = $m[0];

        $operatorAt = strpos($gate, "=== 'super admin'");
        $permissionAt = strpos($gate, 'isAbleTo(');

        $this->assertNotFalse($operatorAt, 'permits() no longer compares the operator type');
        $this->assertNotFalse($permissionAt, 'permits() no longer asks a permission at all');
        $this->assertLessThan(
            $permissionAt,
            $operatorAt,
            'the operator comparison no longer precedes `isAbleTo()`. `permissions_as_gates` is '
            . 'false in this codebase, so `isAbleTo()` REFUSES the platform operator: asking the '
            . 'permission first locks the operator out of every store\'s settings.'
        );
    }

    /**
     * LIMB 2. "without silently widening authorization." Measured as the absence of any permission
     * check in either controller — which is ALSO what the report says, so the report and the code
     * cannot have drifted. If a gate is ever added, this fails and somebody reads the decision
     * before it ships, which is the whole point of "silently".
     */
    public function test_neither_named_controller_had_its_authorization_widened_or_narrowed(): void
    {
        foreach ([self::WEBHOOK, self::PIXEL] as $controller) {
            $source = $this->sourceWithoutComments($controller);

            foreach (['isAbleTo(', 'Gate::', '$this->authorize(', 'can('] as $check) {
                $this->assertStringNotContainsString(
                    $check,
                    $source,
                    $controller . " contains `$check`. D-42.2 asked for these two to be "
                    . 'INVESTIGATED AND REPORTED "without silently widening authorization", and '
                    . 'the report records why no permission gate was added: the shipped UI renders '
                    . 'Add, Edit and Delete with no `@permission` wrapper, and the one candidate '
                    . 'permission is a MODULE permission whose grant is install-dependent, so '
                    . 'gating here would take a capability away from merchants who have it today. '
                    . 'If that judgement has changed, change the decision record too.'
                );
            }
        }
    }

    /**
     * LIMB 3, THE HALF THAT WAS A DEFECT. Every method that takes an id must compare the row's
     * store against the caller's. Neither `Webhook` nor `PixelFields` is in
     * `config/tenancy.php`'s `scoped_models`, so `::find($id)` reaches every tenant's rows for
     * every principal — the measured takeover the P2.5-PKG-B and P1-SEC-33 notes describe.
     */
    public function test_every_id_taking_method_in_both_controllers_compares_the_store(): void
    {
        $cases = [
            self::WEBHOOK => ['show', 'edit', 'update', 'destroy'],
            self::PIXEL => ['show', 'edit', 'update', 'destroy'],
        ];

        foreach ($cases as $controller => $methods) {
            $source = $this->sourceWithoutComments($controller);

            foreach ($methods as $method) {
                $this->assertSame(
                    1,
                    preg_match('/function ' . $method . '\(.*?\n    \}/s', $source, $m),
                    "$controller has no $method() to measure"
                );

                /* A PREDICATE OR A GUARD, NOT THE SUBSTRING `store_id`. A first draft matched
                   `/store_id|callerOwnsPixel/` and a mutation that removed the whole tenant
                   predicate from `WebhookController::update()` SURVIVED it -- because the
                   VALIDATOR string `'unique:webhooks,module,' . $id . ',id,store_id,' . $store->id`
                   contains `store_id`. The assertion was satisfied by a uniqueness rule while the
                   row was being rewritten across tenants, which is the exact defect this limb is
                   about. It now requires one of the three real shapes. */
                $this->assertMatchesRegularExpression(
                    '/->where\(\s*\x27store_id\x27|callerOwnsPixel\(|\$\w+->store_id\s*!==/',
                    $m[0],
                    "$controller::$method() no longer compares a store. Neither model is in "
                    . "`scoped_models`, so `::find(\$id)` resolves ANY tenant's row: without the "
                    . 'comparison this method reads, rewrites or deletes another store\'s '
                    . 'integration settings by bare id, which is what was measured before the '
                    . 'guards were added.'
                );
            }
        }
    }

    /**
     * THE REPORT ITSELF IS STILL THERE TO BE READ, and still says the three things it is cited
     * for. A closure record that points at prose has to assert the prose, or the next edit
     * silently empties it — the same reason the money boundary asserts its own sentence.
     */
    public function test_the_report_d422_asked_for_still_states_its_three_findings(): void
    {
        $pixel = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::PIXEL);

        foreach ([
            'ungated on every one of its seven methods' => 'that the resource route is ungated on all seven methods',
            'AN EARLIER VERSION OF THIS COMMENT SAID NO PIXEL PERMISSION EXISTS' => 'the correction that a pixel permission DOES exist',
            'any principal INSIDE the tenant' => 'the residual gap, named rather than left implicit',
        ] as $pattern => $what) {
            $this->assertSame(
                1,
                preg_match('/' . $pattern . '/s', $pixel),
                'the D-42.2 report no longer states ' . $what . '. It is the investigation the '
                . 'decision asked for, and it lives in `PixelFieldsController::callerOwnsPixel()`\'s '
                . 'docblock; the traceability row could not find it because nothing names the '
                . 'decision id. Do not delete it without moving it.'
            );
        }

        $webhook = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::WEBHOOK);

        /* THE COUNT, NOT THE PRESENCE. Three `P1-SEC-33` notes: the URL-safety check in `store()`,
           the one in `update()` recording that a bare id used to MOVE a row between tenants, and
           the one in `destroy()`. `assertStringContainsString` passes with two of three left, and
           a mutation removing one SURVIVED the first draft -- the same shape as the five-of-six
           `aria-label` case this lane hit the day before. Measured 2026-12-01. */
        $this->assertSame(
            3,
            preg_match_all('/P1-SEC-33/', $webhook),
            'the number of P1-SEC-33 notes in WebhookController has moved from three. They are the '
            . 'WebhookController half of the D-42.2 report: the URL-safety check, the record that '
            . 'a bare id used to MOVE a row between tenants, and the delete guard. Each one that '
            . 'goes missing is a finding nobody can read any more.'
        );
    }

    /**
     * AND THE STALE CITATION DOES NOT COME BACK. `callerOwnsPixel()` cited `routes/web.php:685`
     * for a declaration that is at 766 — wrong by 81, and silent, because nothing read it.
     * CLAUDE.md's convention is to cite the METHOD or the DECLARATION, which a grep finds and
     * which cannot drift.
     */
    public function test_the_report_cites_declarations_rather_than_line_numbers(): void
    {
        $pixel = $this->sourceWithoutComments(self::PIXEL);
        $this->assertStringNotContainsString(
            'routes/web.php:',
            $pixel,
            'a line citation has returned to live code in PixelFieldsController'
        );

        /* In the DOCBLOCK, exactly one `routes/web.php:<n>` is allowed to survive: the note
           recording that the previous citation was stale. Anything beyond that is a new one. */
        $raw = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::PIXEL);

        $this->assertSame(
            1,
            preg_match_all('/routes\/web\.php:\d+/', $raw),
            'the number of `routes/web.php:<n>` citations in PixelFieldsController has moved from '
            . 'one. The single permitted occurrence is the note recording that the old citation '
            . 'was stale by 81 lines; a second is a new citation that will go stale the same way.'
        );
    }
}
