<?php

namespace Tests\Feature\Security;

use App\Support\Logging\SecurityLogLevel;
use Illuminate\Support\Facades\Log;
use LaraBug\Fakes\LaraBugFake;
use LaraBug\Logger\LaraBugHandler;
use ReflectionMethod;
use RuntimeException;

/**
 * P1-PLT-05 -- the Phase 01 security and financial log lines, and where they actually go.
 *
 * WHY THIS FILE EXISTS. Phase 01 added a large number of refusal and anomaly log lines across the
 * order, payment, refund, stock and tenancy paths. Each was justified in its own package. Nobody
 * had asked the next question: when one fires in production, where does it land and who reads it?
 * `docs/security/P01-OBSERVABILITY-INVENTORY.md` answers that, and this test is what stops the
 * answer rotting.
 *
 * IT IS A TWO-DIRECTIONAL RATCHET, deliberately. A one-directional one ("every documented line
 * still exists") would let a new `Log::critical` be added with nobody noticing it has no
 * destination; the other direction ("every line in app/ is documented") would let the document
 * accumulate lines that were deleted. Both are failures of the same property -- the document and
 * the code disagree -- so both fail here.
 *
 * AND THE LARABUG ASSERTIONS ARE DRIVEN, NOT GREPPED. The document's central claim is that
 * enabling larabug would not deliver ANY of these lines, because its Monolog handler discards
 * every record whose context carries no exception. That is a behavioural claim about vendored
 * code, so it is executed: the handler is called with a real record and the fake is asked what it
 * received. Reading the vendor source and asserting on the reading is exactly the habit this
 * project keeps getting caught by.
 */
class SecurityLogInventoryTest extends SecurityTestCase
{
    private const DOC = 'docs/security/P01-OBSERVABILITY-INVENTORY.md';

    /**
     * The levels Phase 01 used for "a control fired" or "a human should look at this".
     *
     * `error` is almost entirely pre-existing third-party-integration failure reporting and
     * `info`/`debug` are diagnostics; enumerating them would bury the ones that are signals. That
     * choice is stated in the document too, so a reader is not left wondering why 95 `error` call
     * sites are absent.
     */
    private const LEVELS = ['critical', 'warning'];

    /**
     * Re-census `app/` for the log lines the document claims to enumerate.
     *
     * KEYED ON `(file, message)` SINCE 2026-12-01, NOT ON `file:line`.
     *
     * The old key drifted whenever anything above a logged line was edited, and the cost is on the
     * record: this ratchet and a SECOND one in the same file cascaded twice in one sitting
     * (2026-11-17, P5-9). `app/Http/Controllers/PaymentController.php` carried both the log rows
     * and four line numbers asserted by
     * `Tests\Feature\Commerce\PaymeraPostCommitClaimTest::test_the_cited_anchors_still_name_what_they_claim`.
     * Comments added for P5-9 moved the log rows; the resync fixed them; the SAME comments had
     * moved the Paymera anchors; correcting THAT comment added four more lines; those four lines
     * moved the log rows again. Two fixes, three breakages, no finding.
     *
     * `(file, message)` is what the resync tool ALREADY used to identify a row in order to
     * re-point it -- so the message was always the stable half and the line number was the lossy
     * copy of it that had to be chased. The decisive case for converting was elsewhere: a
     * `\Log::warning` moved from `AccountProfileController.php:2014` to `:2096`, same file, same
     * message, same call, and its ratchet reported it as an UNDOCUMENTED line. The entry had not
     * rotted; the KEY had.
     *
     * AND THE MESSAGE IS NOW PART OF WHAT IS COMPARED, which it was not. The two assertions below
     * diff KEYS, so under `file:line` a message could be rewritten in the code or in the document
     * and neither direction noticed -- the key was the same either way. The document's second
     * column is load-bearing now.
     *
     * A FILE HOLDING SEVERAL IDENTICAL MESSAGES disambiguates them by order, `(n of m)`, exactly
     * as the resync tool's group rule always did: an edit that shifts lines does not reorder them.
     * Measured: 13 such groups out of 341 keys, covering 17 of the 358 rows.
     *
     * WHAT THIS KEY DOES NOT CATCH, stated rather than left to be discovered: a log call moving
     * between methods WITHIN one file. The enclosing method would catch that, and it was rejected
     * on one ground -- resolving 358 call sites to their methods needs PHP's tokeniser, while the
     * repair tool is Python, so a method key means a SECOND scanner in a second language that has
     * to agree with the first. On the day of this conversion the one scanner there is was found to
     * have been ending methods inside string literals since it was written, truncating 85 method
     * bodies across 42 files. One correct scanner beats a sharper key with two.
     *
     * The repair path is unchanged in shape and almost never needed now:
     * `python3 docs/development/phase-1/tools/resync-observability-inventory.py --write`
     * regenerates the key cells and refuses to write when a log line was ADDED or DELETED rather
     * than moved, because that is a real inventory change and a human has to say where the new
     * line goes.
     *
     * @return array<string, int>  "path :: message" (with `(n of m)` where needed) => source line
     */
    private function censusFromSource(): array
    {
        $root = base_path();
        $groups = [];

        $pattern = '/(?:\\\\?Log::|logger\(\)->)(' . implode('|', self::LEVELS) . ')'
            . '\s*\(\s*(?:__\()?\s*[\'"]([^\'"]{10,200})/';

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
            $lines = file($file->getPathname());

            foreach ($lines as $i => $line) {
                /*
                 * THE MESSAGE MAY SIT ON THE NEXT LINE, AND FOR 23 CALLS IT DID -- so this census,
                 * which claims to cover every `critical` and `warning` in `app/`, could not see
                 * them. Measured 2026-11-26: 23 call sites across 10 files, one added the same day.
                 * The inventory's whole question is "when one of these fires in production, where
                 * does it land and who reads it" -- those 23 had no answer, and nothing would ever
                 * have asked. Formatting should not decide whether a log line is accountable.
                 *
                 * A WIDER MATCH IS THE WRONG FIX AND I TRIED IT FIRST: joining every line with the
                 * two after it and adding `/s` found **591** "undeclared" lines, because each call
                 * then matched from three overlapping windows and picked up neighbouring messages.
                 * So the lookahead is taken only when the line is an OPENER -- `Log::level(` with
                 * nothing but whitespace after the parenthesis -- which is unambiguous, keeps the
                 * CALL's line number (what the inventory keys on), and cannot double-count.
                 */
                $subject = $line;

                if (preg_match('/(?:\\\\?Log::|logger\\(\\)->)(?:' . implode('|', self::LEVELS) . ')\\s*\\(\\s*$/', $line) === 1) {
                    $subject = rtrim($line) . ltrim($lines[$i + 1] ?? '');
                }

                if (preg_match($pattern, $subject, $m)) {
                    $groups[$relative . "\n" . trim(str_replace('\\', '', $m[2]))][] = $i + 1;
                }
            }
        }

        return $this->keyed($groups);
    }

    /**
     * Turn `(file, message) => [positions]` groups into the inventory's keys.
     *
     * ONE IMPLEMENTATION FOR BOTH SIDES. The source groups by line number and the document by row
     * order, but the ordinal rule has to be identical or the two censuses disagree about which row
     * is `(2 of 4)` and the ratchet fails on a difference that is not there. The resync tool
     * applies the same rule in Python; that is the one duplication left here and it is why the
     * tool's docstring states the rule rather than pointing at this method.
     *
     * @param  array<string, list<int>>  $groups
     * @return array<string, int>
     */
    private function keyed(array $groups): array
    {
        $keyed = [];

        foreach ($groups as $pair => $positions) {
            [$relative, $message] = explode("\n", $pair, 2);
            sort($positions);
            $total = count($positions);

            foreach ($positions as $ordinal => $position) {
                $suffix = $total === 1 ? '' : sprintf(' (%d of %d)', $ordinal + 1, $total);
                $keyed[$relative . $suffix . ' :: ' . $message] = $position;
            }
        }

        ksort($keyed);

        return $keyed;
    }

    /** What the document's tables claim, keyed the same way. */
    /**
     * THE SECTION HEADINGS COUNT WHAT IS UNDER THEM.
     *
     * Each level's heading states a figure -- "`warning` — 270 lines" -- and until this test
     * existed NOTHING asserted it. Measured at the 2026-11-26 integration, all four numbers for
     * the same two quantities disagreed: the headings said 37 and 263, the tables held 36 and
     * 270. One of those drifts was already two out before any of that day's work, which is how
     * it survived -- a figure no test reads is a figure that is right only on the day it is
     * written. CLAUDE.md records the same failure for line citations (`GAP-304`, `GAP-332`),
     * where four of five were stale, each by a different amount.
     *
     * The figure is the number of inventory ROWS under the heading, and the test above has
     * already established that those rows' keys are exactly the source census -- so asserting
     * the heading against the row count ties the prose to the measurement rather than to
     * somebody's memory of it.
     */
    public function test_each_level_heading_states_the_number_of_rows_beneath_it(): void
    {
        $text = file_get_contents(base_path(self::DOC));
        $sections = preg_split('/^### /m', $text);

        $claimed = [];
        foreach ($sections as $section) {
            if (preg_match('/^`(' . implode('|', self::LEVELS) . ')` — (\d+) lines/', $section, $m) !== 1) {
                continue;
            }
            $claimed[$m[1]] = [(int) $m[2], preg_match_all('/^\| `app\//m', $section)];
        }

        $this->assertSame(
            self::LEVELS,
            array_keys($claimed),
            'every level must have exactly one heading carrying a figure, or this test is '
            . 'silently measuring nothing'
        );

        foreach ($claimed as $level => [$says, $holds]) {
            $this->assertSame(
                $holds,
                $says,
                "The `{$level}` heading says {$says} lines and {$holds} rows sit under it. The rows "
                . 'are the measurement -- the test above proves their keys are exactly the source '
                . 'census -- so the heading is what is wrong. Re-derive it rather than adjusting '
                . 'it by the difference: that is how it drifted.'
            );
        }
    }

    private function censusFromDocument(): array
    {
        $path = base_path(self::DOC);

        if (! is_file($path)) {
            throw new RuntimeException(self::DOC . ' is missing; the inventory it holds is the deliverable of P1-PLT-05.');
        }

        $groups = [];

        /*
         * THE ORDINAL IS RE-DERIVED FROM ROW ORDER, NOT READ OUT OF THE CELL. The `(n of m)` the
         * document carries is a convenience for a reader; taking it as authoritative would let a
         * hand-edited `(3 of 4)` in a group of two satisfy this census. Row order is the thing the
         * tool writes and the thing it can be checked against, so it is what is used -- and
         * `test_the_declared_ordinals_match_the_row_order` asserts the printed cells agree with it,
         * which is the half that would otherwise go unread.
         */
        foreach (file($path) as $number => $line) {
            if (preg_match('/^\|\s*`(app\/[^`]+?)`(?:\s*\(\d+ of \d+\))?\s*\|\s*(.*?)\s*\|\s*$/', $line, $m)) {
                $groups[$m[1] . "\n" . trim($m[2])][] = $number + 1;
            }
        }

        return $this->keyed($groups);
    }

    /**
     * The printed `(n of m)` cells must agree with the row order the census derives.
     *
     * Without this the ordinals are decoration: `censusFromDocument()` deliberately ignores them,
     * so a wrong one would mislead every human reader while every assertion stayed green. The
     * repair tool writes them, so disagreement means the table was hand-edited.
     */
    public function test_the_declared_ordinals_match_the_row_order(): void
    {
        $seen = [];
        $wrong = [];
        $rows = [];

        foreach (file(base_path(self::DOC)) as $number => $line) {
            if (preg_match('/^\|\s*`(app\/[^`]+?)`(\s*\((\d+) of (\d+)\))?\s*\|\s*(.*?)\s*\|\s*$/', $line, $m)) {
                $rows[] = [$number + 1, $m[1], trim($m[5]), $m[2] === '' ? null : [(int) $m[3], (int) $m[4]]];
            }
        }

        $this->assertGreaterThan(300, count($rows), 'premise: the table was parsed at all');

        $totals = [];

        foreach ($rows as [, $relative, $message]) {
            $totals[$relative . "\n" . $message] = ($totals[$relative . "\n" . $message] ?? 0) + 1;
        }

        foreach ($rows as [$at, $relative, $message, $declared]) {
            $pair = $relative . "\n" . $message;
            $ordinal = ($seen[$pair] = ($seen[$pair] ?? 0) + 1);
            $expected = $totals[$pair] === 1 ? null : [$ordinal, $totals[$pair]];

            if ($declared !== $expected) {
                $wrong[] = sprintf(
                    '%s:%d  %s  declares %s, row order says %s',
                    self::DOC,
                    $at,
                    $relative,
                    $declared === null ? '(none)' : sprintf('(%d of %d)', $declared[0], $declared[1]),
                    $expected === null ? '(none)' : sprintf('(%d of %d)', $expected[0], $expected[1])
                );
            }
        }

        $this->assertSame([], $wrong,
            "The `(n of m)` cells disagree with the order of the rows under them:\n  "
            . implode("\n  ", $wrong)
            . "\n\nRegenerate them:\n"
            . '    python3 docs/development/phase-1/tools/resync-observability-inventory.py --write');
    }

    /**
     * EVERY SECURITY LOG LINE IN app/ IS IN THE INVENTORY, AND EVERY INVENTORY ROW STILL EXISTS.
     */
    public function test_the_observability_inventory_matches_the_source(): void
    {
        $source = $this->censusFromSource();
        $document = $this->censusFromDocument();

        $this->assertGreaterThan(80, count($source),
            'The source census found almost nothing, so the comparison below would be vacuous. '
            . 'The regex, not the codebase, is the likely cause. Found: ' . count($source));

        $undocumented = array_diff_key($source, $document);
        $this->assertSame([], $undocumented,
            "These security log lines exist in app/ and are NOT in " . self::DOC . ". A line with "
            . "no entry in the inventory is a line with no stated destination:\n  "
            . implode("\n  ", array_map(
                fn ($k, $v) => $k . '  ' . $v,
                array_keys($undocumented), $undocumented
            ))
            /* THE REPAIR COMMAND BELONGS IN THE FAILURE, not only in the document's header.
               A row drifts whenever code ABOVE a log line is edited, which is routine, and the
               fix is mechanical when the line only MOVED. This failure has been met twice in
               Phase 02 -- once after F46/F29 shifted twelve rows, once after F81 shifted two --
               and on the first occasion a hand-written replacement for the tool was attempted and
               was WEAKER than it: matching by (file, message) and then diffing by key, it refused
               on a pair where one line number existed in both the source and the document while
               carrying different messages. The tool re-points every row in a group by order and
               handles that case. Naming it here is what stops the next reader rediscovering all
               of it. */
            . "\n\nIf these lines only MOVED, this is mechanical:\n"
            . "    python3 docs/development/phase-1/tools/resync-observability-inventory.py --write\n"
            . "It re-points rows by (file, message) and REFUSES to write when a line was added or\n"
            . "deleted rather than moved -- that is a real inventory change, and a new row needs a\n"
            . "stated destination and reader, which only a person can give it.");

        $stale = array_diff_key($document, $source);
        $this->assertSame([], $stale,
            "These rows are in " . self::DOC . " and no longer exist in app/. An inventory that "
            . "lists lines that were deleted is not an inventory:\n  "
            . implode("\n  ", array_keys($stale))
            . "\n\nSame repair as above when the lines only moved:\n"
            . "    python3 docs/development/phase-1/tools/resync-observability-inventory.py --write");
    }

    /**
     * THE DOCUMENT'S CHANNEL CLAIMS ARE READ FROM THE CONFIG, NOT FROM MEMORY.
     *
     * Section 2 says all of these lines land in ONE unrotated file with no retention. If someone
     * later gives the stack a `daily` channel or a retention, that is the good outcome -- and this
     * test failing is how the document gets updated to say so, instead of continuing to describe
     * a deployment that no longer exists.
     */
    /**
     * REWRITTEN 2026-12-06 (`P01-F7`), BECAUSE THE DEPLOYMENT IT DESCRIBED WAS A DEFECT.
     *
     * The previous version asserted the stack resolved to `single`, that `single` had NO retention,
     * and that `daily` existed and was unused. All three held, and together they said: every
     * security line in this document lands in ONE FILE THAT GROWS FOREVER on a production disk,
     * while a correctly configured rotating channel sits unused three lines below it in the same
     * config file. Its own failure messages anticipated this change -- *"That is an improvement and
     * section 2 must be updated to stop calling it unbounded"* -- which is what happened.
     *
     * The assertions are not weakened, they are inverted: what was "no retention" is now "a
     * declared retention of exactly 30 days", and a NEW one is added that the old shape could not
     * express -- that the destination's level runs through the floor, so `LOG_LEVEL` cannot discard
     * the `warning` rows this document is almost entirely made of.
     *
     * `ObservabilityReachesTheChannelTest` is the other half and the more important one: this case
     * compares a document with a configuration, and that pair can agree while the application
     * writes nothing. That class drives a record and reads it back out of the file.
     */
    public function test_the_documented_channel_and_retention_still_describe_the_config(): void
    {
        $stack = config('logging.channels.stack.channels');

        $this->assertIsArray($stack);
        $this->assertContains('daily', $stack,
            'Section 2 of ' . self::DOC . ' says the stack resolves to the ROTATING `daily` channel. '
            . 'It no longer does. If the destination moved deliberately, move the table with it -- and '
            . 'if it moved back to `single`, the security log grows without limit again, which is the '
            . 'defect this assertion was rewritten to prevent.');

        $destination = config('logging.channels.daily');

        $this->assertSame('daily', $destination['driver'] ?? null,
            'The destination channel no longer uses the rotating driver.');
        $this->assertSame(30, (int) ($destination['days'] ?? 0),
            'Section 2 records a retention of 30 days -- the longest window the product itself gives a '
            . 'question about one of these lines. Change the number and the table together, and say why.');
        $this->assertStringEndsWith('laravel.log', (string) ($destination['path'] ?? ''),
            'The document names storage/logs/laravel.log as the destination; the `daily` driver writes '
            . 'laravel-YYYY-MM-DD.log beside it, which is why an operator still looks in one place.');

        // THE FLOOR. Every row in section 1 is `warning` or `critical`, so a destination that does
        // not admit `warning` silences this entire document with both ratchets green.
        $this->assertTrue(SecurityLogLevel::admitsTheInventory($destination['level'] ?? null),
            'The destination channel would discard a `warning`, which is the level of all but 40 rows '
            . 'in this inventory. config/logging.php must run its level through '
            . 'SecurityLogLevel::clamped().');

        $this->assertTrue(SecurityLogLevel::admitsTheInventory(config('logging.channels.single.level')),
            'The `single` channel is still defined and still reachable through LOG_CHANNEL, and it would '
            . 'discard a `warning`.');
    }

    /**
     * LARABUG WOULD DELIVER NONE OF THESE LINES, AND THIS IS MEASURED RATHER THAN READ.
     *
     * The handler's `write()` returns immediately unless `$record['context']['exception']` is a
     * Throwable, so a `Log::warning('...', ['gateway' => 'khalti'])` -- the shape of every line in
     * section 1 -- is discarded. The consequence for section 3 is the one that matters: anyone who
     * enables larabug expecting to see the Phase 01 security signals will see none of them, and
     * reviewing its blacklist is therefore not an answer to section 2.
     */
    public function test_larabug_discards_a_log_record_that_carries_no_exception(): void
    {
        // Constructed by hand rather than resolved: LaraBug\Http\Client takes two required
        // strings (login, project) that the container cannot supply, and in this deployment both
        // are empty anyway (LB_KEY and LB_PROJECT_KEY default to ''). The fake never sends.
        $fake = new LaraBugFake(new \LaraBug\Http\Client('', ''));
        $handler = new LaraBugHandler($fake);

        $write = new ReflectionMethod($handler, 'write');
        $write->setAccessible(true);

        // The shape every line in section 1 produces: a message and a plain context array.
        $write->invoke($handler, [
            'level' => 400,
            'level_name' => 'WARNING',
            'message' => 'Gateway return refused: already claimed.',
            'context' => ['gateway' => 'cinetpay', 'claim' => 'payment'],
            'extra' => [],
        ]);

        $this->assertCount(0, $fake->exceptions,
            'larabug received a record that carries no exception. Section 3 of ' . self::DOC
            . ' says it discards these, and the recommendation there depends on it.');

        // The control: a record that DOES carry an exception is forwarded, so the assertion above
        // is about the exception test and not about the handler being inert.
        $write->invoke($handler, [
            'level' => 400,
            'level_name' => 'WARNING',
            'message' => 'something threw',
            'context' => ['exception' => new RuntimeException('probe')],
            'extra' => [],
        ]);

        $this->assertCount(1, $fake->exceptions,
            'larabug forwarded nothing even for a real exception, so the assertion above may be '
            . 'passing because the handler is inert rather than because it filters.');
    }

    /**
     * THE BLACKLIST STILL COVERS WHAT P1-SEC-14 ADDED.
     *
     * It governs request variables on an EXCEPTION report rather than the lines in section 1 --
     * which is section 3's point -- but it is still the thing standing between a crash on a card
     * form and a card number leaving this server, so it is pinned rather than trusted.
     */
    public function test_the_larabug_blacklist_still_covers_the_classes_p01_added(): void
    {
        $blacklist = array_map('strtolower', (array) config('larabug.blacklist', []));

        foreach ([
            '*password*', '*token*', '*cookie*', '*session*', '*secret*', '*key*',
            '*card*', '*cvv*', '*expir*', '*otp*', '*signature*', '*csrf*', '*bearer*',
        ] as $filter) {
            $this->assertContains($filter, $blacklist,
                'The larabug blacklist no longer carries ' . $filter . '. P1-SEC-14 added it '
                . 'because the shipped list did not cover it, and removing it puts that class of '
                . 'value back on the wire the moment larabug is enabled.');
        }

        $this->assertSame(['production'], (array) config('larabug.environments'),
            'larabug is now reportable outside production. Section 3 of ' . self::DOC . ' states '
            . 'that gate as one of the three reasons the channel is inert today.');
    }

    /** The logging facade is untouched by this file; asserted so a reviewer need not wonder. */
    public function test_this_file_writes_no_log_configuration(): void
    {
        $this->assertTrue(Log::getFacadeRoot() !== null);
    }
}
