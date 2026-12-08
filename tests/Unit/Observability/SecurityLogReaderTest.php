<?php

namespace Tests\Unit\Observability;

use App\Services\Observability\SecurityLogReader;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P01-F7` — WHAT THE READER DOES, AND THE THREE THINGS IT MUST REFUSE TO DO.
 * =================================================================================================
 *
 * `SecurityLogReader` is the reader half of `P01-F7`: the lines are enumerated, the level is floored
 * so they cannot be configured into silence, a record provably arrives — and this is what lets an
 * operator see them. The parsing cases below matter because a log viewer that mis-parses is worse
 * than none: it shows a confident, wrong list.
 *
 * THE THREE REFUSALS, each a measured hazard rather than a hypothetical:
 *
 *   A PATH FROM A CALLER. `CLAUDE.md` records request-supplied identifiers as the single most
 *   productive defect shape in this codebase, and the payload here is file contents. The contract
 *   is that a file argument is a SELECTOR matched against names the reader itself produced, so
 *   `../../.env`, an absolute path and a plausible-but-absent name all select NOTHING. Asserted in
 *   both directions: the traversal reads nothing AND a real name reads something, because "returns
 *   empty" is also what a reader that simply does not work returns.
 *
 *   A WHOLE FILE INTO MEMORY. One day of `debug` logging on a busy store is hundreds of megabytes
 *   and `file_get_contents` on it inside a web request is an out-of-memory 500 on the operator's own
 *   screen. The tail case writes past `TAIL_BYTES` and asserts the oldest record is NOT returned
 *   while the newest is — which is also the assertion that the backwards read starts on a line
 *   boundary, since half a Monolog line parses as a continuation.
 *
 *   A SILENT TRUNCATION. A reader who cannot tell a short trace from a cut one draws conclusions
 *   from the cut. `trace_truncated` is asserted true on a long trace and false on a short one.
 *
 * AND THE LEVEL FILTER IS ASSERTED TO EXCLUDE, not merely to include: an `info` line in the file
 * must not appear, because the screen's whole claim is that what it lists is security-relevant.
 */
class SecurityLogReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/security-log-reader-' . bin2hex(random_bytes(6)));
        mkdir($this->directory, 0755, true);

        /*
         * The reader derives its files from the DESTINATION CHANNEL rather than from a hard-coded
         * name, so the fixture is built by pointing that channel's path into a throwaway directory
         * — the same shape `ObservabilityReachesTheChannelTest` uses. Pointing the channel is also
         * what proves the derivation: a reader that hard-coded `storage/logs/laravel.log` would
         * read the real file and these assertions would be about the wrong document.
         */
        config()->set('logging.default', 'stack');
        config()->set('logging.channels.stack.channels', ['daily']);
        config()->set('logging.channels.daily.driver', 'daily');
        config()->set('logging.channels.daily.path', $this->directory . '/laravel.log');
        config()->set('logging.channels.daily.days', 30);
        config()->set('logging.channels.daily.level', 'warning');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->directory . '/' . $name, $contents);
    }

    private function reader(): SecurityLogReader
    {
        return new SecurityLogReader();
    }

    // =============================================================================================
    //  THE PREMISE
    // =============================================================================================

    #[Test]
    public function test_the_reader_finds_the_destination_channel_rather_than_a_hard_coded_file(): void
    {
        $this->write('laravel-2026-12-05.log', "[2026-12-05 10:00:00] production.WARNING: a\n");

        $reader = $this->reader();

        $this->assertSame('daily', $reader->destinationChannel());
        $this->assertSame($this->directory . '/laravel.log', $reader->destinationPath());
        $this->assertSame(30, $reader->retentionDays());
        $this->assertTrue($reader->destinationAdmitsTheInventory());

        $this->assertSame(
            ['laravel-2026-12-05.log'],
            array_column($reader->files(), 'name'),
            'The reader did not find the rotating file beside the configured path. A `daily` '
            . 'handler appends its own date, so looking only for the literal configured name finds '
            . 'nothing on a rotating channel — an empty screen that reads as a quiet week.'
        );
    }

    #[Test]
    public function test_a_level_above_warning_is_reported_as_a_misconfiguration(): void
    {
        /* The companion to the case above: the screen tells the operator whether the list it is
           showing them can be complete at all, so that field has to be able to say NO. */
        config()->set('logging.channels.daily.level', 'error');

        $this->assertFalse($this->reader()->destinationAdmitsTheInventory());
    }

    // =============================================================================================
    //  PARSING
    // =============================================================================================

    #[Test]
    public function test_it_returns_the_warning_and_critical_records_newest_first_with_their_context(): void
    {
        $this->write('laravel-2026-12-05.log', implode("\n", [
            '[2026-12-05 08:00:00] production.WARNING: Gateway reference refused {"store_id":7,"gateway":"khalti"}',
            '[2026-12-05 09:30:00] production.CRITICAL: Settlement reconciler failed {"leg":3}',
            '[2026-12-05 10:00:00] production.INFO: Cache warmed',
            '',
        ]));

        $result = $this->reader()->records();

        $this->assertSame(['laravel-2026-12-05.log'], $result['scanned']);
        $this->assertFalse($result['truncated']);

        $this->assertSame(
            ['Settlement reconciler failed', 'Gateway reference refused'],
            array_column($result['records'], 'message'),
            'Records must come back newest first, and the `INFO` line must not come back at all: '
            . "the screen's claim is that what it lists is security-relevant."
        );

        $this->assertSame(['critical', 'warning'], array_column($result['records'], 'level'));
        $this->assertSame('2026-12-05 09:30:00', $result['records'][0]['at']);
        $this->assertSame('production', $result['records'][0]['environment']);

        /* The context is pretty-printed JSON, not the raw tail of the line: an operator reading a
           40-key context on one line is reading nothing. */
        $this->assertStringContainsString('"gateway": "khalti"', $result['records'][1]['context']);
        $this->assertStringContainsString('"store_id": 7', $result['records'][1]['context']);
    }

    #[Test]
    public function test_a_message_containing_a_brace_keeps_its_whole_message(): void
    {
        /* A regex splitting on the first `{` would cut this message in half and print the rest as
           "context". The split tries JSON-decoding the candidate instead, so a brace that is not a
           JSON document stays in the message where it belongs. */
        $this->write('laravel-2026-12-05.log',
            '[2026-12-05 08:00:00] production.WARNING: Route {store} rejected for tenant mismatch' . "\n");

        $records = $this->reader()->records()['records'];

        $this->assertCount(1, $records);
        $this->assertSame('Route {store} rejected for tenant mismatch', $records[0]['message']);
        $this->assertSame('', $records[0]['context']);
    }

    #[Test]
    public function test_a_stack_trace_is_attached_to_its_record_and_a_long_one_says_it_was_cut(): void
    {
        $short = "#0 /app/one.php(1)\n#1 /app/two.php(2)";
        $long = implode("\n", array_map(
            fn (int $i): string => '#' . $i . ' /app/frame' . $i . '.php(' . $i . ')',
            range(0, SecurityLogReader::TRACE_LINES + 5)
        ));

        $this->write('laravel-2026-12-05.log', implode("\n", [
            '[2026-12-05 08:00:00] production.WARNING: short one',
            $short,
            '[2026-12-05 09:00:00] production.CRITICAL: long one',
            $long,
            '',
        ]));

        $records = $this->reader()->records()['records'];

        $this->assertSame('long one', $records[0]['message']);
        $this->assertCount(SecurityLogReader::TRACE_LINES, $records[0]['trace']);
        $this->assertTrue(
            $records[0]['trace_truncated'],
            'A trace longer than the cap must SAY it was cut. A reader who cannot tell a short '
            . 'trace from a cut one draws conclusions from the cut.'
        );

        $this->assertSame('short one', $records[1]['message']);
        $this->assertSame(['#0 /app/one.php(1)', '#1 /app/two.php(2)'], $records[1]['trace']);
        $this->assertFalse($records[1]['trace_truncated']);
    }

    #[Test]
    public function test_a_line_that_is_not_a_record_before_any_record_is_dropped_rather_than_crashing(): void
    {
        $this->write('laravel-2026-12-05.log', implode("\n", [
            'a continuation with no record above it',
            '[2026-12-05 08:00:00] production.WARNING: the only record',
            '',
        ]));

        $records = $this->reader()->records()['records'];

        $this->assertCount(1, $records);
        $this->assertSame([], $records[0]['trace']);
    }

    // =============================================================================================
    //  THE REFUSALS
    // =============================================================================================

    #[Test]
    public function test_a_file_argument_is_a_selector_and_a_traversal_selects_nothing(): void
    {
        $this->write('laravel-2026-12-05.log', "[2026-12-05 08:00:00] production.WARNING: real line\n");

        /* Written OUTSIDE the log directory, the way a secret would be: if the argument were ever
           joined to a path, this is the file that would come back. */
        $outside = dirname($this->directory) . '/security-log-reader-secret-' . bin2hex(random_bytes(4)) . '.log';
        file_put_contents($outside, "[2026-12-05 08:00:00] production.WARNING: SECRET-NOT-FOR-DISCLOSURE\n");

        try {
            $reader = $this->reader();

            foreach ([
                '../' . basename($outside),
                '../../../../etc/passwd',
                $outside,
                'laravel-2026-12-04.log',   // plausible, absent
            ] as $probe) {
                $result = $reader->records($probe);

                $this->assertSame([], $result['scanned'], 'Probe read a file: ' . $probe);
                $this->assertSame([], $result['records'], 'Probe returned records: ' . $probe);
            }

            /* BOTH DIRECTIONS. "Returns nothing" is also what a reader that does not work returns,
               so the real name must return something or the four assertions above prove nothing. */
            $real = $reader->records('laravel-2026-12-05.log');

            $this->assertSame(['laravel-2026-12-05.log'], $real['scanned']);
            $this->assertSame('real line', $real['records'][0]['message']);
        } finally {
            @unlink($outside);
        }
    }

    #[Test]
    public function test_only_the_tail_of_a_large_file_is_read(): void
    {
        $filler = str_repeat(
            "[2026-12-05 09:00:00] production.WARNING: filler line with enough bytes to add up\n",
            (int) ceil(SecurityLogReader::TAIL_BYTES / 80) + 200
        );

        $this->write('laravel-2026-12-05.log',
            "[2026-12-05 08:00:00] production.CRITICAL: OLDEST-LINE\n"
            . $filler
            . "[2026-12-05 23:59:59] production.CRITICAL: NEWEST-LINE\n"
        );

        $this->assertGreaterThan(
            SecurityLogReader::TAIL_BYTES,
            filesize($this->directory . '/laravel-2026-12-05.log'),
            'premise: the fixture must be bigger than the tail, or this case measures nothing.'
        );

        $messages = array_column($this->reader()->records(null, 'critical')['records'], 'message');

        $this->assertContains('NEWEST-LINE', $messages);
        $this->assertNotContains(
            'OLDEST-LINE',
            $messages,
            'The reader read past its own tail limit. On a real multi-hundred-megabyte daily log '
            . "that is an out-of-memory 500 on the operator's own screen."
        );
    }

    #[Test]
    public function test_the_record_count_is_capped_and_the_screen_is_told(): void
    {
        $lines = [];

        for ($i = 0; $i < SecurityLogReader::MAX_RECORDS + 25; $i++) {
            $lines[] = sprintf('[2026-12-05 %02d:%02d:00] production.WARNING: line %d',
                (int) ($i / 60) % 24, $i % 60, $i);
        }

        $this->write('laravel-2026-12-05.log', implode("\n", $lines) . "\n");

        $result = $this->reader()->records();

        $this->assertCount(SecurityLogReader::MAX_RECORDS, $result['records']);
        $this->assertTrue(
            $result['truncated'],
            'A capped list must say it was capped, or an operator reads a partial list as the '
            . 'whole of it — which is the same failure as a silently truncated trace.'
        );
    }

    #[Test]
    public function test_the_search_matches_the_context_as_well_as_the_message(): void
    {
        $this->write('laravel-2026-12-05.log', implode("\n", [
            '[2026-12-05 08:00:00] production.WARNING: Refused {"store_id":7}',
            '[2026-12-05 09:00:00] production.WARNING: Refused {"store_id":9}',
            '',
        ]));

        /* The operator's real question is almost always "what happened to store 7", and the store
           id is in the context, not the message. A search over the message alone would answer
           "nothing" to the question the screen exists for. */
        /* BOTH SPELLINGS, and the first one is why this case exists. The displayed context is
           pretty-printed, so `{"store_id":7}` renders as `"store_id": 7` — and the first version of
           this reader searched only the displayed form, which meant a fragment copied VERBATIM OUT
           OF THE LOG FILE matched nothing. Answering "no such event" to a string that is in the
           file is worse than having no search. */
        foreach (['store_id":7', 'store_id": 7'] as $probe) {
            $records = $this->reader()->records(null, null, $probe)['records'];

            $this->assertCount(1, $records, 'Search found nothing for: ' . $probe);
            $this->assertStringContainsString('"store_id": 7', $records[0]['context']);
        }

        /* And it must still EXCLUDE: a search matching everything is not a filter. */
        $this->assertCount(1, $this->reader()->records(null, null, 'store_id":9')['records']);
        $this->assertCount(0, $this->reader()->records(null, null, 'store_id":8')['records']);
    }

    #[Test]
    public function test_a_missing_log_directory_is_an_empty_list_rather_than_an_error(): void
    {
        config()->set('logging.channels.daily.path', $this->directory . '/not-created/laravel.log');

        $reader = $this->reader();

        $this->assertSame([], $reader->files());
        $this->assertSame(
            ['records' => [], 'scanned' => [], 'truncated' => false],
            $reader->records(),
            'A fresh deployment that has logged nothing must render an empty screen, not a 500. '
            . 'An observability tool falling over is the one failure that hides every other one.'
        );
    }
}
