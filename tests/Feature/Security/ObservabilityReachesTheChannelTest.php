<?php

namespace Tests\Feature\Security;

use App\Services\GatewayReference;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Tests\TestCase;

/**
 * `P01-F7` — "...AND REACH A CHANNEL AN OPERATOR READS". THE HALF NOTHING MEASURED.
 * =================================================================================================
 *
 * WHAT WAS ALREADY PROVEN AND WHAT WAS NOT. `P01-F7`'s criterion has two limbs: *"the
 * security-relevant log lines are enumerated"* and *"reach a channel an operator reads"*. The
 * enumeration is closed and ratcheted — `docs/security/P01-OBSERVABILITY-INVENTORY.md` holds every
 * line keyed on `(file, message)` and `SecurityLogInventoryTest::test_the_observability_inventory_matches_the_source`
 * compares it with the source in both directions. The channel is DESCRIBED and that description is
 * ratcheted too: `test_the_documented_channel_and_retention_still_describe_the_config` holds the
 * inventory's §2 against `config/logging.php`.
 *
 * **BUT NOTHING ASSERTED THAT A LINE ACTUALLY ARRIVES.** Both existing assertions are about
 * documents: one compares the inventory with the source, the other compares the inventory with the
 * configuration. Neither emits anything. So the chain had a measured first link and a measured
 * third link and an unmeasured middle: a 410-row `warning` inventory, a configured destination, and
 * no evidence that writing one of those lines puts a byte in that file.
 *
 * AND THE GAP IS NOT THEORETICAL — THE WHOLE INVENTORY IS ONE ENVIRONMENT VARIABLE FROM SILENCE.
 * `config/logging.php` gives the `single` channel `'level' => env('LOG_LEVEL', 'debug')`, and
 * **every row in the inventory is `warning` or `critical`** (its own two level headings). A
 * deployment that sets `LOG_LEVEL=error` therefore drops **all 410 `warning` lines** — the gateway
 * refusals, the cross-tenant capture refusals, the COD collection refusals — while every test in
 * this repository stays green, because no test wrote one. `.env` carries no `LOG_*` line today, so
 * the default `debug` applies and the lines land; that is a measurement of this deployment, not a
 * property of the code, which is exactly why it is asserted here with a NEGATIVE CONTROL beside it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS DOES *NOT* CLAIM — AND THE PART THAT IS NOT ENGINEERING'S
 * -------------------------------------------------------------------------------------------------
 *
 * It does not claim anybody is NOTIFIED. Nothing on this platform alerts anyone:
 * `PlatformIncidentPolicy::isAlertingConfigured()` returns **false** and `IncidentStateMachineTest`
 * pins it so it cannot be switched on silently. Thresholds, recipients, response targets, merchant
 * visibility and retention are owner decision **`J42`**, unanswered. So the reader is a human
 * reading the file after the fact, and this class proves exactly that much: **the line is in the
 * file that human opens**. Claiming more would be the claim this requirement exists to prevent.
 *
 * What this DOES close is the part that was engineering's all along: that the enumerated lines
 * reach the recorded destination, that the configured level admits them, and that the second leg of
 * the `stack` cannot swallow the first.
 *
 * THE LARABUG LEG IS WHY THE SECOND-LEG CASE EXISTS. The `stack` is `['single', 'larabug']` and
 * `SecurityLogInventoryTest` already measures that larabug DISCARDS a record carrying no exception
 * — the shape of every line in the inventory. That proves larabug delivers nothing; it does not
 * prove larabug lets `single` deliver. A handler that threw inside a stack with
 * `'ignore_exceptions' => false` would take the whole record down, and the inventory would be
 * describing a destination nothing reached.
 *
 * HOW THE DESTINATION IS OBSERVED. The `single` channel's path is redirected to a throwaway file
 * and the channel is forgotten so the manager rebuilds it. The channel's own DRIVER, FORMATTER and
 * LEVEL are untouched, so what is measured is the configured channel writing a real record — not a
 * `Log::spy()` that proves only that the facade was called, which is the shape that would have
 * passed with the destination broken.
 */
class ObservabilityReachesTheChannelTest extends TestCase
{
    private const INVENTORY = 'docs/security/P01-OBSERVABILITY-INVENTORY.md';

    /** @var list<string> */
    private array $files = [];

    private function redirectTheSingleChannel(?string $level = null): string
    {
        $path = storage_path('logs/f7-reaches-' . bin2hex(random_bytes(6)) . '.log');
        $this->files[] = $path;

        config(['logging.channels.single.path' => $path]);

        if ($level !== null) {
            config(['logging.channels.single.level' => $level]);
        }

        // The manager memoises a resolved channel, so both the `single` channel and the `stack`
        // that contains it have to be forgotten or the old handler keeps the old path.
        Log::forgetChannel('single');
        Log::forgetChannel('stack');

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            @unlink($path);
        }

        $this->files = [];

        Log::forgetChannel('single');
        Log::forgetChannel('stack');

        parent::tearDown();
    }

    public function test_the_inventory_still_declares_only_warning_and_critical(): void
    {
        /*
         * THE PREMISE THE LEVEL ASSERTION IS DERIVED FROM, rather than hardcoded. If the inventory
         * ever gains an `info` or `notice` level heading, the configured channel has to admit THAT
         * level and the assertion below is no longer the right one -- so this fails and says so.
         */
        $document = file_get_contents(base_path(self::INVENTORY));

        preg_match_all('/^### `([a-z]+)` — (\d+) lines/m', $document, $headings);

        $this->assertSame(['critical', 'warning'], $headings[1],
            'The inventory declares levels this test does not account for. The configured channel must admit '
            . 'the LOWEST level the inventory declares, so add it to the comparison below rather than here.');

        $this->assertGreaterThan(100, (int) ($headings[2][1] ?? 0),
            'PREMISE: the `warning` heading claims fewer than a hundred lines, so either the inventory or '
            . 'this matcher has changed shape and the figures below are not about what they say.');
    }

    public function test_the_configured_channel_admits_the_level_every_enumerated_line_uses(): void
    {
        $configured = Level::fromName((string) config('logging.channels.single.level'));

        $this->assertTrue($configured->includes(Level::Warning),
            "THE WHOLE INVENTORY IS `warning` OR `critical`, and the destination channel's level is "
            . config('logging.channels.single.level') . ", which excludes `warning`.\n"
            . "Every one of the 410 enumerated `warning` lines is therefore discarded before it reaches\n"
            . "storage/logs/laravel.log, and `P01-F7`'s second limb is false while both document ratchets\n"
            . "stay green, because neither of them emits anything.\n"
            . 'This is set by `LOG_LEVEL`; `.env` carries no LOG_* line, so the default `debug` is what '
            . 'this deployment runs on.');
    }

    public function test_a_warning_written_through_the_default_channel_lands_in_the_file_section_two_names(): void
    {
        $path = $this->redirectTheSingleChannel();

        Log::warning('F7 reachability probe: an enumerated security line', ['store_id' => 7]);

        $this->assertFileExists($path,
            'Nothing was written at all. The destination the inventory names does not receive a `warning`, '
            . "so the enumeration reaches no channel -- which is `P01-F7`'s second limb.");

        $written = (string) file_get_contents($path);

        $this->assertStringContainsString('F7 reachability probe: an enumerated security line', $written);
        $this->assertStringContainsString('WARNING', $written,
            'The record arrived without its level, so an operator reading the file cannot tell a security '
            . 'warning from a debug line.');
        $this->assertStringContainsString('"store_id":7', $written,
            'The CONTEXT did not arrive. Every row in the inventory carries context -- the store, the gateway, '
            . 'the order -- and a line without it tells an operator that something happened somewhere.');
    }

    public function test_the_larabug_leg_of_the_stack_does_not_swallow_the_record(): void
    {
        // PREMISE: there really is a second leg. If larabug were removed from the stack this case
        // would be measuring a one-handler stack and proving nothing.
        $this->assertContains('larabug', (array) config('logging.channels.stack.channels'),
            'PREMISE: `larabug` is no longer in the stack, so this case no longer measures what it was '
            . 'written for. Section 3 of the inventory needs re-reading too.');
        $this->assertFalse(config('logging.channels.stack.ignore_exceptions'),
            'PREMISE: the stack now ignores handler exceptions, which changes what this case is about -- '
            . 'a throwing second leg would no longer take the record down with it.');

        $path = $this->redirectTheSingleChannel();

        Log::channel('stack')->warning('F7 reachability probe: through the whole stack', ['gateway' => 'khalti']);

        $this->assertStringContainsString('F7 reachability probe: through the whole stack',
            (string) file_get_contents($path),
            'A record written through the STACK did not reach `single`, although it reaches it when `single` '
            . 'is addressed directly. The second leg is taking the record down -- larabug discards these '
            . 'records by design (SecurityLogInventoryTest measures that), and discarding must not mean '
            . 'destroying.');
    }

    public function test_a_real_enumerated_line_from_the_application_arrives(): void
    {
        /*
         * A LINE THE INVENTORY ACTUALLY LISTS, EMITTED BY THE APPLICATION'S OWN CODE -- not a
         * probe string. `GatewayReference::claim()` logs this exact message when
         * `order_gateway_references` is absent, which is the state of every environment where the
         * migration has not been run (production included, by the owner's decision). This test
         * class does not use RefreshDatabase, so the table is absent here too and the real branch
         * is taken rather than simulated.
         */
        $message = 'gateway reference not recorded: the table is absent';

        $this->assertStringContainsString('| `app/Services/GatewayReference.php` | ' . $message . ' |',
            (string) file_get_contents(base_path(self::INVENTORY)),
            'PREMISE: the inventory no longer lists the line this case drives, so arriving would prove '
            . 'nothing about the enumeration. Pick another enumerated line rather than deleting this case.');

        $path = $this->redirectTheSingleChannel();

        GatewayReference::claim(7, 'khalti', 'ref-' . bin2hex(random_bytes(4)));

        $written = (string) file_get_contents($path);

        $this->assertStringContainsString($message, $written,
            'An enumerated security line emitted by the application did not reach the destination the '
            . 'inventory records for it.');
        $this->assertStringContainsString('"gateway":"khalti"', $written,
            'The line arrived without the context that makes it actionable.');
    }

    public function test_the_instrument_can_see_the_failure_it_is_asserting_the_absence_of(): void
    {
        /*
         * THE NEGATIVE CONTROL, and the hazard it documents. Raise the destination's level to
         * `error` -- one `LOG_LEVEL=error` in a deployment's environment -- and the enumerated
         * `warning` lines vanish with no error anywhere. Without this case the four assertions
         * above would read green on a channel that silently discarded everything, because each of
         * them only looks for presence.
         */
        $path = $this->redirectTheSingleChannel('error');

        Log::warning('F7 reachability probe: must not arrive under a raised level');

        $written = is_file($path) ? (string) file_get_contents($path) : '';

        $this->assertStringNotContainsString('must not arrive under a raised level', $written,
            'The channel accepted a `warning` while configured at `error`, so this test cannot tell a '
            . 'working destination from a broken one and the cases above prove nothing.');

        // And the same channel still carries what it is configured to carry, so the control is
        // measuring the LEVEL and not a broken redirect.
        Log::error('F7 reachability probe: an error still arrives');

        $this->assertStringContainsString('an error still arrives', (string) file_get_contents($path),
            'Nothing arrives at this path at all, so the assertion above held for the wrong reason.');
    }
}
