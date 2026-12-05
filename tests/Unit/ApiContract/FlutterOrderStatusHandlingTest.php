<?php

namespace Tests\Unit\ApiContract;

use App\Support\Api\OrderStatusContract;
use App\Support\Orders\FulfilmentStage;
use PHPUnit\Framework\TestCase;

/**
 * `ORD-008` — THE SERVER MAY NOT EMIT AN ORDER STATUS THE SHIPPED APP CANNOT NAME.
 * =================================================================================================
 *
 * The owner's `ORD-008` decision of 2026-11-29, verbatim:
 *
 *     Prove compatibility with existing Flutter clients. Do not assume unknown values are safely
 *     ignored.
 *
 * THEY ARE NOT SAFELY IGNORED, AND THE DIFFERENCE IS THE WHOLE POINT. The shipped app has a
 * `default:` on every status switch, so an unknown integer does not crash it and does not log
 * anyone out — it RENDERS something, and the artifact below records exactly what: the literal
 * `'status_unrecognised'.tr`, a neutral grey `Icons.info_outline` badge, and `'Unknown'` from the
 * server-spelling helper. So a merchant whose order sat in a new state would read **"status
 * unrecognised"** on their own order, in both languages. "Degrades gracefully" and "degrades
 * usefully" are different claims and only the first is true.
 *
 * That is why `ORD-008`'s picked and packed stages are NOT values 9 and 10 of
 * `orders.delivered_status`, and this file is the ratchet that keeps it that way: it fails if the
 * server's own status vocabulary ever grows past what the client can name, and the failure says why.
 *
 * -------------------------------------------------------------------------------------------------
 * A COMMITTED ARTIFACT, FOR `FlutterEndpointManifestTest`'s REASON AND WITH ITS WARNING
 * -------------------------------------------------------------------------------------------------
 *
 * CI has no Flutter checkout. The sibling manifest went stale by three endpoints — all three order
 * endpoints that had just moved — so this one carries its source file and the commit it was taken
 * from, and its generator is re-runnable:
 *
 *     php tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php /path/to/StoreSyria_app98
 *
 * A stale artifact fails in the SAFE direction here: it records what the client handles, so if the
 * client has since learned more values this test is merely stricter than it needs to be.
 */
class FlutterOrderStatusHandlingTest extends TestCase
{
    private const ARTIFACT = __DIR__ . '/../../Support/ApiContract/manifests/flutter-order-status-handling.json';

    /** @return array<string, mixed> */
    private function artifact(): array
    {
        $this->assertFileExists(
            self::ARTIFACT,
            'the committed snapshot of the shipped client\'s status handling is missing, so '
            . 'nothing in CI can answer the owner\'s "do not assume unknown values are safely '
            . 'ignored" condition'
        );

        $decoded = json_decode((string) file_get_contents(self::ARTIFACT), true);

        $this->assertIsArray($decoded, 'the artifact did not decode');

        return $decoded;
    }

    public function test_every_status_the_server_can_emit_is_one_the_shipped_app_names(): void
    {
        $server = array_keys(OrderStatusContract::allKeys());
        $handling = $this->artifact()['handled'] ?? [];

        $this->assertNotEmpty($handling, 'the artifact lists no handled values, so this asserts nothing');

        foreach ($handling as $method => $handled) {
            $this->assertNotEmpty($handled, $method . ' lists no handled values');

            /*
             * BOTH DIRECTIONS, which is this project's standing discipline for a declared set —
             * `.github/known-test-outcomes.json` fails on an undeclared failure AND on an
             * unexpectedly-passing declared one, and the scoped-model and model-caching censuses
             * were each wrong in the direction nobody was asserting.
             *
             * MEASURED: a subset assertion let a mutant ADD a bogus value `99` to the artifact and
             * survive, because `server ⊆ client` says nothing about what the client claims beyond
             * the server. On its own a client case the server cannot reach is harmless dead code —
             * but an artifact that has drifted in that direction is an artifact somebody edited by
             * hand or generated against a different checkout, and the whole gate rests on it being
             * neither.
             */
            $unhandled = array_values(array_diff($server, $handled));
            $unreachable = array_values(array_diff($handled, $server));

            $this->assertSame(
                [],
                $unreachable,
                "The artifact says the shipped client handles " . implode(', ', $unreachable)
                . ", which `orders.delivered_status` cannot hold (its whole vocabulary is "
                . implode(', ', $server) . ").\n\n"
                . "That is not dangerous by itself, but it means this snapshot and this server do "
                . "not describe the same system — and every other assertion here trusts the "
                . "snapshot. Regenerate it against the checkout the server is shipped with:\n"
                . '  php tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php /path/to/StoreSyria_app98'
            );

            $this->assertSame(
                [],
                $unhandled,
                "`orders.delivered_status` can hold " . implode(', ', $unhandled) . ", and the "
                . "shipped Flutter admin app's {$method} has no case for "
                . (count($unhandled) === 1 ? 'it' : 'them') . ".\n\n"
                . "A merchant would read "
                . var_export($this->artifact()['what_an_unknown_value_shows'][$method] ?? 'the default branch', true)
                . " on a real order.\n\n"
                . "This is the owner's ORD-008 condition: *Prove compatibility with existing "
                . "Flutter clients. Do not assume unknown values are safely ignored.* A new "
                . "fulfilment state belongs in the additive representation "
                . FulfilmentStage::class . " keeps, not in that integer column -- and if a new "
                . "value there is genuinely intended, it is a public-API compatibility change and "
                . "therefore an owner escalation (CLAUDE.md section 2).\n\n"
                . "If the app has since learned these values, regenerate the artifact:\n"
                . '  php tests/Support/ApiContract/bin/generate-flutter-order-status-handling.php /path/to/StoreSyria_app98'
            );
        }
    }

    public function test_the_artifact_records_what_an_unknown_value_actually_shows(): void
    {
        /*
         * THE MEASUREMENT ITSELF IS PINNED, because the whole argument for the additive design
         * rests on it. If a later regeneration finds the client has started THROWING, or has
         * started falling back to a real status, the right design may be different — and this
         * failing is how somebody gets told rather than the argument quietly going stale.
         */
        $shows = $this->artifact()['what_an_unknown_value_shows'] ?? [];

        $this->assertSame(
            "'status_unrecognised'.tr",
            $shows['getOrderLabel'] ?? null,
            'the shipped client\'s label fallback has changed, so the reasoning in '
            . FulfilmentStage::class . '\'s header needs re-reading'
        );
        $this->assertSame("'Unknown'", $shows['getOrderName'] ?? null);
    }

    public function test_the_client_still_does_not_read_the_additive_status_key(): void
    {
        /*
         * MEASURED AND RECORDED RATHER THAN HOPED FOR. `order_status_key` was added by `F154` as
         * the field a consumer *should* branch on, and the client branches on the INTEGER instead —
         * a grep of the whole app for that key returns zero hits. So "the client will be fine, it
         * reads the stable key" is false, and anyone reasoning from `OrderStatusContract`'s
         * existence to client safety is reasoning from a field nobody reads.
         *
         * When the Flutter side adopts it, this flips, and the flip is a fact worth a failing test
         * rather than a silent improvement: the compatibility argument changes shape.
         */
        $this->assertFalse(
            (bool) ($this->artifact()['reads_order_status_key'] ?? false),
            'the shipped client now reads `order_status_key`. That is an improvement, and it '
            . 'changes the compatibility argument in ' . FulfilmentStage::class . '\'s header: '
            . 'update both, then invert this case.'
        );
    }

    public function test_the_status_picker_in_the_app_offers_fewer_values_than_the_column_holds(): void
    {
        /*
         * A FACT ABOUT THE *WRITE* SIDE, recorded because it is the other half of compatibility and
         * it is easy to get backwards. The app's picker is `[0, 1, 2, 3, 4, 5, 6]`, so the client
         * cannot SET 7 or 8 — which is why `FulfilmentStateMachine`'s own docblock could say that
         * no client produces the values whose behaviour its normalisation moved. It also means the
         * app has no control that could ever post a fulfilment STAGE, which is exactly why the
         * stage needs its own field and its own door rather than a widened status picker.
         */
        $picker = $this->artifact()['status_picker']['ids'] ?? [];

        $this->assertSame([0, 1, 2, 3, 4, 5, 6], $picker);

        $this->assertNotEmpty(
            array_diff(array_keys(OrderStatusContract::allKeys()), $picker),
            'the picker now offers every value the column holds, which it did not when '
            . 'FulfilmentStateMachine recorded that no client can produce them'
        );
    }

    public function test_no_fulfilment_stage_name_is_an_integer_the_app_switches_on(): void
    {
        /*
         * THE SEPARATION, FROM THE CLIENT'S SIDE. The stages are strings in their own field; the
         * client switches on an integer. The two vocabularies cannot collide, and this says so in
         * the one place a reader would look to check.
         */
        foreach (FulfilmentStage::SEQUENCE as $stage) {
            $this->assertFalse(
                is_numeric($stage),
                'a fulfilment stage is numeric, so it could be mistaken for a delivered_status: '
                . $stage
            );
        }
    }
}
