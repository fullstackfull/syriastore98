<?php

namespace Tests\Feature\Security;

use App\Services\GatewayReference;
use App\Support\Logging\SecurityLogLevel;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Tests\Support\StripsSourceComments;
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
 * -------------------------------------------------------------------------------------------------
 *  2026-12-06: THE LEVEL IS NO LONGER A HOPE, IT IS A FLOOR — AND THAT CHANGED WHAT THIS TEST ASKS
 * -------------------------------------------------------------------------------------------------
 *
 * The first version of this class asserted that `config('logging.channels.single.level')` admitted
 * `warning`. That is still the same mistake one layer down: a CONFIGURED value read out of a file,
 * compared with an expectation, with nothing emitted. It would have passed on a deployment whose
 * `LOG_LEVEL` was `error` in precisely the way the whole inventory needed it not to, because the
 * value it read would then have BEEN `error` and the test would have been reporting the defect as
 * the configuration rather than failing on it.
 *
 * Two things changed. (a) `App\Support\Logging\SecurityLogLevel::clamped()` now floors every
 * channel a `LOG_CHANNEL` could name at `warning`, so `LOG_LEVEL=error` can no longer silence a
 * documented line — it only ever makes a channel MORE verbose, never less, so an operator who asks
 * for detail still gets exactly what they asked for. (b) This class now asks the RUNTIME logger
 * whether it is handling a warning (`Monolog\Logger::isHandling`), which is the effective level
 * after the config, the clamp, the driver and the handler stack have all had their say — and then
 * drives a record and reads the file, because `isHandling` is still only an answer about a level.
 *
 * THE DESTINATION ALSO CHANGED IN THE SAME SLICE, and this class derives it rather than naming it:
 * the stack was `['single', 'larabug']`, an UNBOUNDED file on a production disk, and is now
 * `['daily', 'larabug']` with a 30-day retention. Every case below finds the file-writing leg from
 * `config('logging.channels.stack.channels')`, so switching the destination again moves the test
 * with it instead of leaving it measuring a channel nothing writes to.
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
    use StripsSourceComments;

    private const INVENTORY = 'docs/security/P01-OBSERVABILITY-INVENTORY.md';

    /** @var list<string> */
    private array $directories = [];

    /**
     * The file-writing leg of the default stack, DERIVED rather than named.
     *
     * The destination has already moved once (`single` -> `daily`, 2026-12-06). A test that named
     * it would have gone on measuring a channel the application no longer writes to, which is the
     * same silent-green shape this class exists to remove.
     */
    private function destinationChannel(): string
    {
        foreach ((array) config('logging.channels.stack.channels') as $channel) {
            $driver = config("logging.channels.{$channel}.driver");

            if (in_array($driver, ['single', 'daily'], true)) {
                return $channel;
            }
        }

        $this->fail('No leg of the default stack writes to a file, so the inventory names a destination '
            . 'that does not exist. Section 2 of ' . self::INVENTORY . ' is describing a deployment that '
            . 'has changed.');
    }

    private function redirectTheDestination(?string $level = null): string
    {
        $channel = $this->destinationChannel();

        // A `daily` handler appends its own date, so the file that appears is not the configured
        // path. The directory is ours either way, and the assertions read whatever landed in it.
        $directory = storage_path('logs/f7-reaches-' . bin2hex(random_bytes(6)));
        @mkdir($directory, 0777, true);
        $this->directories[] = $directory;

        config(["logging.channels.{$channel}.path" => $directory . '/probe.log']);

        if ($level !== null) {
            config(["logging.channels.{$channel}.level" => $level]);
        }

        // The manager memoises a resolved channel, so both the destination channel and the `stack`
        // that contains it have to be forgotten or the old handler keeps the old path.
        Log::forgetChannel($channel);
        Log::forgetChannel('stack');
        Log::forgetChannel(null);

        return $directory;
    }

    /** Everything written into the throwaway directory, whatever the driver named the file. */
    private function whatLanded(string $directory): string
    {
        $text = '';

        foreach (glob($directory . '/*') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }

        return $text;
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($directory);
        }

        $this->directories = [];

        Log::forgetChannel('single');
        Log::forgetChannel('daily');
        Log::forgetChannel('stack');
        Log::forgetChannel(null);

        parent::tearDown();
    }

    /**
     * One channel's own array out of `config/logging.php`, by bracket matching.
     *
     * NOT A REGEX, AND THE FIRST DRAFT OF THIS CASE IS WHY. It asked
     * `/'daily' => \[.*?SecurityLogLevel::clamped\(/s`, and `.*?` is only non-greedy about where it
     * STOPS -- it still crosses the end of the `daily` array happily, so the match was satisfied by
     * the `clamped(` call in `papertrail` eighty lines further down. **Measured: with the clamp
     * removed from the destination channel the whole class still read 9 passed.** That is the same
     * failure mode CLAUDE.md records for the Blade compiler's `storeUncompiledBlocks()` -- a
     * non-greedy pattern run over a whole file pairs an opening in one construct with a closing in
     * another -- and it is worth more than the assertion it broke, because it reads as a
     * tightening while measuring nothing.
     */
    private function channelBlock(string $channel, string $source): string
    {
        $opening = "'" . $channel . "' => [";
        $at = strpos($source, $opening);

        $this->assertNotFalse($at,
            "PREMISE: config/logging.php has no `{$channel}` channel written as a literal array, so this "
            . 'case cannot read its definition. It may have been built dynamically; assert differently '
            . 'rather than dropping the question.');

        $depth = 0;
        $start = $at + strlen($opening) - 1;

        for ($i = $start; $i < strlen($source); $i++) {
            if ($source[$i] === '[') {
                $depth++;
            } elseif ($source[$i] === ']') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $start, $i - $start + 1);
                }
            }
        }

        $this->fail("The `{$channel}` channel's array is unterminated in config/logging.php.");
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

    public function test_the_runtime_logger_is_handling_a_warning(): void
    {
        /*
         * THE EFFECTIVE LEVEL, ASKED OF THE OBJECT THAT DECIDES IT. `Monolog\Logger::isHandling`
         * answers after the configuration, the clamp, the driver and every handler in the stack
         * have had their say -- which is the thing a `config(...)` read cannot tell you. It is
         * still only an answer about a level, which is why the cases below drive a record and read
         * the file; but a false here means the inventory is dark before anything is written, and
         * that is worth its own failure message.
         */
        $logger = Log::channel((string) config('logging.default'))->getLogger();

        $this->assertTrue($logger->isHandling(Level::Warning),
            "THE RUNTIME LOGGER IS NOT HANDLING `warning`, so every one of the enumerated security lines\n"
            . "is discarded before it reaches any file -- the gateway refusals, the cross-tenant capture\n"
            . "refusals, the COD collection refusals. Both document ratchets would stay green through this,\n"
            . "because neither of them emits a record.\n"
            . 'Default channel: ' . config('logging.default') . '. This should be impossible now that '
            . '`SecurityLogLevel::clamped()` floors every destination channel at `warning`, so look there '
            . 'first: a channel added without the clamp is the likely cause.');

        $this->assertTrue($logger->isHandling(Level::Critical),
            'The runtime logger is not handling `critical` either, which is the inventory\'s other level.');
    }

    public function test_the_floor_is_what_makes_that_true_and_the_environment_cannot_lift_it(): void
    {
        // THE FLOOR'S OWN BEHAVIOUR, in both directions. It must make a channel more verbose and
        // must never make one less: an operator who asks for `debug` keeps `debug`.
        $this->assertSame('warning', SecurityLogLevel::clamped('error'),
            'A destination configured at `error` must be floored back to `warning`, or LOG_LEVEL silences '
            . 'the whole inventory.');
        $this->assertSame('warning', SecurityLogLevel::clamped('emergency'));
        $this->assertSame('warning', SecurityLogLevel::clamped('nonsense'),
            'An unparseable LOG_LEVEL must fail SAFE -- to the floor, not to silence and not to an '
            . 'exception that stops the application booting.');
        $this->assertSame('debug', SecurityLogLevel::clamped('debug'),
            'The floor must not make a channel LESS verbose. An operator who asked for debug gets debug.');
        $this->assertSame('info', SecurityLogLevel::clamped('info'));

        // AND THE DESTINATION REALLY GOES THROUGH IT. Without this the floor could be correct and
        // unused -- a class with a green unit test and no caller.
        $channel = $this->destinationChannel();
        $source = $this->sourceWithoutComments('config/logging.php');

        $this->assertStringContainsString('SecurityLogLevel::clamped(', $this->channelBlock($channel, $source),
            "The `{$channel}` channel -- the file-writing leg of the default stack -- does not run its level "
            . 'through SecurityLogLevel::clamped(), so LOG_LEVEL can silence the inventory again. The floor '
            . 'exists; this channel is not using it.');
    }

    public function test_every_channel_a_log_channel_setting_could_name_admits_a_warning(): void
    {
        /*
         * THE SAFE-SET INVERSION (CLAUDE.md §3). The question is not "is the destination floored"
         * -- that is one channel and the next deployment may name another with `LOG_CHANNEL`. So
         * EVERY configured channel carrying a level must admit `warning`, and anything that does
         * not has to be named here with a reason. A channel added at `error` fails by default,
         * which is the direction that cannot be wrong twice.
         */
        $exceptions = [
            // An ALERT channel rather than a destination, and deliberately quiet: flooring it would
            // widen what gets pushed to a webhook, which is a `J42` decision and not this one's.
            // It is also inert in this deployment -- LOG_SLACK_WEBHOOK_URL is unset.
            'slack' => 'a notification channel, deliberately critical-only; J42 owns its volume',
        ];

        $offenders = [];

        foreach ((array) config('logging.channels') as $name => $channel) {
            if (! is_array($channel) || ! array_key_exists('level', $channel)) {
                continue;   // no level of its own: it inherits, or it is a stack/null/handler channel
            }

            if (array_key_exists($name, $exceptions)) {
                continue;
            }

            if (! SecurityLogLevel::admitsTheInventory($channel['level'])) {
                $offenders[$name] = (string) $channel['level'];
            }
        }

        $this->assertSame([], $offenders,
            "A configured log channel would discard a `warning`: " . json_encode($offenders) . ".\n"
            . "`LOG_CHANNEL` can name any channel in this file, and every row of the observability\n"
            . "inventory is `warning` or `critical`, so such a channel silences the security log the day\n"
            . "somebody switches to it -- with both document ratchets still green.\n"
            . 'Run its level through `SecurityLogLevel::clamped()`, or declare it in this case\'s '
            . '$exceptions with the reason it is allowed to be quiet.');

        foreach (array_keys($exceptions) as $name) {
            $this->assertArrayHasKey($name, (array) config('logging.channels'),
                "The exception list names `{$name}`, which no longer exists. A stale exception is how a "
                . 'census stops covering the thing it was written for.');
        }
    }

    public function test_the_destination_rotates_and_keeps_the_declared_retention(): void
    {
        /*
         * THE OTHER HALF OF THE 2026-12-06 CHANGE. The destination was `single` --
         * storage/logs/laravel.log with no `days` -- so the file every enumerated line lands in
         * grew without limit on a production disk, while a correctly configured rotating channel
         * sat unused three lines below it in the same file. Thirty days: the longest window the
         * product itself gives a question about one of these lines (the order-document token's 30
         * days, the return window) so a line outlives the thing it explains by nothing.
         */
        $channel = $this->destinationChannel();

        $this->assertSame('daily', config("logging.channels.{$channel}.driver"),
            'The default stack writes to a channel that does not rotate, so the security log grows '
            . 'without limit again.');

        $this->assertSame(30, (int) config("logging.channels.{$channel}.days"),
            'The retention is no longer the 30 days section 2 of ' . self::INVENTORY . ' records. '
            . 'Change both together, and say why the new number.');
    }

    public function test_a_warning_written_through_the_default_channel_lands_in_the_file_section_two_names(): void
    {
        $directory = $this->redirectTheDestination();

        Log::warning('F7 reachability probe: an enumerated security line', ['store_id' => 7]);

        $written = $this->whatLanded($directory);

        $this->assertNotSame('', $written,
            'Nothing was written at all. The destination the inventory names does not receive a `warning`, '
            . "so the enumeration reaches no channel -- which is `P01-F7`'s second limb.");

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

        $directory = $this->redirectTheDestination();

        Log::channel('stack')->warning('F7 reachability probe: through the whole stack', ['gateway' => 'khalti']);

        $this->assertStringContainsString('F7 reachability probe: through the whole stack',
            $this->whatLanded($directory),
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

        $directory = $this->redirectTheDestination();

        GatewayReference::claim(7, 'khalti', 'ref-' . bin2hex(random_bytes(4)));

        $written = $this->whatLanded($directory);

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
        $directory = $this->redirectTheDestination('error');

        Log::warning('F7 reachability probe: must not arrive under a raised level');

        $written = $this->whatLanded($directory);

        $this->assertStringNotContainsString('must not arrive under a raised level', $written,
            'The channel accepted a `warning` while configured at `error`, so this test cannot tell a '
            . 'working destination from a broken one and the cases above prove nothing.');

        // And the same channel still carries what it is configured to carry, so the control is
        // measuring the LEVEL and not a broken redirect.
        Log::error('F7 reachability probe: an error still arrives');

        $this->assertStringContainsString('an error still arrives', $this->whatLanded($directory),
            'Nothing arrives at this path at all, so the assertion above held for the wrong reason.');
    }
}
