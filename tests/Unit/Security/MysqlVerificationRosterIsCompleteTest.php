<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P05-23` POINT 6 — THE ROSTER'S COMPLETENESS GUARD IS SOUND AND WAS UNREACHABLE.
 * =================================================================================================
 *
 * `tests/Support/Security/bin/run-mysql-verifications.sh` ends with a completeness block that is
 * written exactly the way this project asks: it enumerates what it INVOKED, treats anything else
 * on disk as unaccounted, and exits 1 naming each one. Its own comment explains why it has to be a
 * check rather than a convention — *"a script could be written, committed and never run, while this
 * roster went on printing 'every MySQL verification script reported all assertions held' — which is
 * what happened to fourteen of them."*
 *
 * **THAT GUARD FIRED ONLY WHEN THE RUNNER RAN, AND UNTIL 2026-12-04 NO CI JOB RAN THE RUNNER.**
 * Measured at the time: zero references to `run-mysql-verifications` anywhere under `.github/`. So
 * the one protection against an unregistered harness was reachable only by a person who remembered
 * — and `P05-23` says so in its own words: *"its completeness ratchet only fires for whoever runs
 * it by hand"*.
 *
 * **THAT SENTENCE IS NOW OUT OF DATE IN ONE HALF AND STILL TRUE IN THE OTHER, WHICH IS WHY IT IS
 * CORRECTED HERE RATHER THAN DELETED.** The owner authorised a controlled MySQL/MariaDB CI service
 * on 2026-12-04 (`P05-03` / `GAP-151`), and `.github/workflows/ci.yml`'s `mysql-verifications` job
 * now runs the whole roster against a MariaDB 10.11 service container — so the runner's own guard
 * does fire in CI, and `test_a_ci_job_runs_the_mysql_verification_roster` below keeps that true in
 * both directions. What has NOT changed is the reason the invariants in this file belong in the
 * Unit suite: they ask questions about two files and need no database, so they answer on every
 * push, in every environment, including one with no server at all. A ratchet that needs a service
 * container is a weaker ratchet than one that does not, and both are now in place.
 *
 * **THE INVARIANT NEEDS NO DATABASE.** "Is every harness on disk either invoked or exempt with a
 * reason" is a question about two files. So it belongs in the Unit suite, which CI runs and blocks
 * on. This test does not run any harness and does not connect to anything; it reads the roster.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE FIGURE IS NOT ASSERTED HERE, DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 *
 * `P05-23` recorded *"82 harnesses on disk, 80 invoked, 2 exempt by name, 0 unaccounted"* on
 * 2026-11-30. Re-measured **2026-12-03**: 87 on disk, 85 invoked, 2 exempt, 0 unaccounted — every
 * one of the five new harnesses was registered by the lane that added it, so the roster is still
 * complete and the drift is benign. **Re-measured again 2026-12-17: 133 on disk, 131 invoked, 2
 * exempt, 0 unaccounted.** That reading is the paragraph's own thesis arriving on the paragraph:
 * the 2026-12-03 figure said *"at this head"* and was read as current for two weeks while the
 * population grew by 46 harnesses, because nothing asserts it and nothing had to. The wording is
 * now date-anchored rather than corrected, which is the only form in which an unasserted figure
 * is safe to keep — the invariant below is what a reader should believe, and `0 unaccounted` is
 * the same in all three readings. But the row diagnosed this exact disease one sentence earlier,
 * calling the superseded *"fifteen unregistered"* figure *"a duplicated figure that nothing
 * asserted"* — and then put a new unasserted figure in its place, which moved by five inside a day.
 *
 * So this test asserts the **invariant** and not the count. `0 unaccounted` is drift-free: it stays
 * true as harnesses are added and fails the moment one is not registered, which is the actual
 * failure mode. A total would have to be edited by every lane that adds a harness, and the thing
 * being guarded against is precisely a figure nobody maintains.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE
 * -------------------------------------------------------------------------------------------------
 *
 * A harness counts as accounted for in exactly three ways — an explicit `run_one` call, membership
 * of a `for label in` list, or the exemption array. **Anything else on disk is unaccounted BY
 * DEFAULT**, including a registration spelling nobody has written yet. Keyed the other way round —
 * hunting for "unregistered" shapes — the list would be short by the one nobody thought of, which
 * is this project's standing rule and has cost it fifteen dynamic-SQL sites and, today, three
 * spelling-blind censuses of my own.
 *
 * **AND THE RECOGNISER MUST NOT BE KEYED ON A PREFIX EITHER, WHICH THIS TEST GOT WRONG FIRST.**
 * The population was inverted correctly from the start — anything on disk that is not accounted
 * for is unaccounted — but the parser that reads the runner matched `run_one verify-<name>`, keyed
 * on the `verify-` prefix. One harness is called
 * `report-theme-setting-retro-validation-on-mysql`, is invoked by an ordinary `run_one`, and was
 * reported as unregistered on the first run. The stems are matched as `<anything>-on-mysql` now.
 *
 * **THE DIRECTION OF THAT MISTAKE IS THE ARGUMENT FOR THE INVERSION.** A spelling-blind recogniser
 * inside a safe-set census produces a FALSE ALARM — it under-counts the safe set, so a registered
 * script reads as unaccounted and the test goes red on a clean tree. The same blindness in a census
 * that hunted for "unregistered" shapes would have produced a false PASS, and nobody looks at a
 * green test. Failing closed is what let this be found in one run rather than at the next incident.
 *
 * **COMMENT LINES ARE STRIPPED, AND THE TRAP IS LIVE IN THIS VERY FILE.** The runner carries a
 * comment reading *"Still deliberately absent: verify-gate-f-schema-on-mysql (it reads a production
 * dump ...)"*. A text census that did not strip comments would count that script as registered on
 * the strength of prose explaining that it is NOT — the census-reads-comments trap, satisfied by
 * a sentence about the thing it measures. The runner's own guard is immune by construction, because
 * it builds its invoked list at runtime from the calls that actually ran; a test that reads the
 * file is not, so it strips first.
 */
class MysqlVerificationRosterIsCompleteTest extends TestCase
{
    use StripsSourceComments;

    private const RUNNER = 'tests/Support/Security/bin/run-mysql-verifications.sh';
    private const BIN = 'tests/Support/Security/bin';

    /**
     * `?:` FOLLOWED BY A QUOTED LITERAL ENDING IN `.sock` — the one shape that turns an
     * EXPLICITLY EMPTY socket variable into a path. `? '...' :` (the long ternary, which is how
     * the repaired harnesses distinguish unset from empty) does not match, because its colon
     * comes after the string and not against the question mark.
     */
    private const EMPTY_SOCKET_BECOMES_A_PATH = '/\?:\s*([\'"])[^\'"]*\.sock\1/';

    /**
     * A WHOLE script name, and the trailing boundary is the entire point.
     *
     * THIS MATCHED BY SUBSTRING UNTIL 2026-12-01 AND WOULD THEREFORE ACCEPT A REGISTRATION OF A
     * SCRIPT THAT DOES NOT EXIST. The pattern was `"?([\w-]+-on-mysql)"?`, anchored on the SUFFIX,
     * so `run_one verify-sec13-migration-on-mysql-REVERTED` still captured
     * `verify-sec13-migration-on-mysql` — the real harness read as registered while the runner
     * invoked a file that is not there. Found by the support lane, whose first revert of this very
     * test PASSED for exactly that reason: renaming an entry left the harness name inside the new
     * one. A census that cannot be broken by renaming its subject is not measuring the subject.
     *
     * So the token is captured WHOLE — bounded by whitespace, a quote, a backslash continuation or
     * end of line — and then validated against the names actually on disk. Both halves are needed:
     * exact matching alone would still credit `run_one verify-typo-on-mysql`, and the disk check
     * alone would still be fooled by the suffix anchor.
     */
    private const NAME_TOKEN = '"?([A-Za-z0-9._-]+?)"?(?=[\s\\"\x27]|$)';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The runner's lines with comment-only lines removed — see the class docblock.
     *
     * `$content` lets a test feed the parser a MUTATED copy of the runner without touching disk,
     * which is how the substring defect below is proved in both directions. A census whose own
     * recogniser has never been put to a known-bad input is a census nobody has tested.
     */
    private function runnerCodeLines(?string $content = null): array
    {
        if ($content === null) {
            $path = $this->root() . '/' . self::RUNNER;

            $this->assertFileExists($path, 'the MySQL verification runner is gone');

            $content = (string) file_get_contents($path);
        }

        return array_values(array_filter(
            explode("\n", $content),
            static fn ($line) => ! preg_match('/^\s*#/', $line)
        ));
    }

    /**
     * EVERY script in `bin/`, not only the `*-on-mysql.php` ones — this is the SAFE SET the parser
     * validates its tokens against.
     *
     * The roster legitimately invokes two `measure-*` probes, so "the names on disk" is wider than
     * "the harnesses this test requires to be registered". Keeping the two sets apart is what lets
     * the reverse direction (does every invoked name EXIST?) be checked without flagging those two.
     */
    private function scriptsOnDisk(): array
    {
        $found = glob($this->root() . '/' . self::BIN . '/*.php') ?: [];

        return array_map(
            static fn ($path) => preg_replace('/\.php$/', '', basename($path)),
            $found
        );
    }

    /** Harness stems on disk, e.g. `verify-sec13-migration-on-mysql`. */
    private function harnessesOnDisk(): array
    {
        $found = glob($this->root() . '/' . self::BIN . '/*-on-mysql.php') ?: [];

        return array_map(
            static fn ($path) => preg_replace('/\.php$/', '', basename($path)),
            $found
        );
    }

    /**
     * The three ways a harness is accounted for, parsed from the runner's CODE.
     *
     * Returns [invoked, exempt, invokedRaw]. `invoked` covers an explicit `run_one <stem>` and
     * membership of a `for label in ... do` list; `exempt` is the named array whose entries each
     * carry a reason.
     *
     * `invokedRaw` KEEPS THE DUPLICATES, and it is the third element rather than a second parser
     * on purpose: this file's own docblock records a wrong answer produced by a parser that read
     * the runner slightly differently from the runner, and two scanners over one file is how that
     * happens again. Existing callers destructure two elements and are unaffected.
     */
    private function accountedFor(?string $content = null): array
    {
        $lines = $this->runnerCodeLines($content);

        $invoked = [];
        $exempt = [];
        $inLoopList = false;
        $inExemptArray = false;

        foreach ($lines as $line) {
            if (preg_match('/^\s*run_one\s+' . self::NAME_TOKEN . '/', $line, $m)) {
                $invoked[] = $m[1];
            }

            /*
             * TWO `for label in` FORMS, AND READING ONLY THE MULTI-LINE ONE LET SHELL KEYWORDS IN.
             *
             * The runner has a continuation-style list (`for label in \` then one name per line
             * then `do`) and a ONE-LINE form (`for label in a b; do`). The one-line form set the
             * "inside a list" flag and no following `do` line ever cleared it, so every subsequent
             * line's first token was read as a script name — the parser reported `run_one`, `done`,
             * `echo`, `fi`, `declare`, `exit` and four more as registered scripts. That was
             * harmless while the capture was loose and became visible the moment the reverse
             * direction asked whether each name EXISTS, which is the argument for having the
             * reverse direction at all: it caught a defect in its own parser on the first run.
             */
            if (preg_match('/^\s*for\s+label\s+in\b(.*)$/', $line, $forMatch)) {
                $tail = $forMatch[1];

                if (preg_match('/\bdo\b/', $tail)) {
                    // One-line form: the names are on this line, between `in` and `; do`.
                    $names = preg_split('/\s+/', trim(preg_replace('/;?\s*\bdo\b.*$/', '', $tail)) ?? '');
                    foreach ((array) $names as $name) {
                        if ($name !== '' && ! str_contains($name, '$')) {
                            $invoked[] = trim($name, '"\'');
                        }
                    }
                } else {
                    $inLoopList = true;
                }
            } elseif ($inLoopList) {
                if (preg_match('/^\s*do\b/', $line)) {
                    $inLoopList = false;
                } elseif (preg_match('/^\s*' . self::NAME_TOKEN . '/', $line, $m)) {
                    $invoked[] = $m[1];
                }
            }

            if (preg_match('/^\s*declare\s+-a\s+NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE=\(/', $line)) {
                $inExemptArray = true;
                continue;
            }

            if ($inExemptArray) {
                if (preg_match('/^\s*\)/', $line)) {
                    $inExemptArray = false;
                } elseif (preg_match('/^\s*' . self::NAME_TOKEN . '/', $line, $m)) {
                    $exempt[] = $m[1];
                }
            }
        }

        return [
            array_values(array_unique($invoked)),
            array_values(array_unique($exempt)),
            $invoked,
        ];
    }

    /**
     * NO HARNESS IS INVOKED TWICE — AND THIS CASE EXISTS BECAUSE A MERGE DID IT.
     * =============================================================================================
     *
     * MEASURED 2026-12-01. Two lanes independently added the IDENTICAL `run_one` for
     * `verify-gateway-reference-length-on-mysql` — same stem, same throwaway database name — at two
     * different places in the runner. Git merged both cleanly: there is no textual conflict between
     * two insertions in different hunks, so the integrator's own prediction of a conflict was wrong
     * in the direction that hides the problem. The harness was then invoked TWICE per roster run.
     *
     * NOTHING COULD SEE IT. The ratchet above asks SET MEMBERSHIP — "is every harness invoked or
     * exempt" — and a second copy SATISFIES that rather than violating it. The runner's own
     * completeness guard has the same shape. So the roster would have kept double-running a MySQL
     * harness indefinitely, inflating its PASSED count and its runtime, and for a harness whose
     * throwaway database name is shared the second run silently drops and rebuilds the first run's
     * database — which is harmless here only because each script creates its own from scratch.
     *
     * This is the generalisation the project already states for censuses: a count that can only go
     * up is not a measurement of a set. Keyed on the stem, not on the line, so moving an invocation
     * is free and duplicating one is not.
     */
    #[Test]
    public function test_no_harness_is_invoked_more_than_once(): void
    {
        [, , $raw] = $this->accountedFor();

        $counts = array_count_values($raw);
        $duplicated = [];

        foreach ($counts as $stem => $times) {
            if ($times > 1) {
                $duplicated[] = $stem . ' x' . $times;
            }
        }

        sort($duplicated);

        $this->assertSame(
            [],
            $duplicated,
            "A MySQL harness is invoked more than once by run-mysql-verifications.sh:\n"
            . '  ' . implode("\n  ", $duplicated) . "\n"
            . "This is almost always a clean merge of two lanes' identical insertions rather than "
            . "a deliberate second run — it happened on 2026-12-01 and no other check could see "
            . "it, because the completeness ratchets ask set membership and a duplicate satisfies "
            . "them. Keep ONE invocation, next to the sibling it belongs with, and fold both "
            . "lanes' provenance notes into it rather than deleting either. If a harness genuinely "
            . "must run twice — different modes, different databases — give the second call its "
            . "own stem or say so here, because two identical calls cannot be told apart from the "
            . "accident."
        );
    }

    /**
     * THE RATCHET. A harness nobody runs is not evidence, and until now nothing in CI said so.
     */
    #[Test]
    public function test_every_mysql_harness_on_disk_is_invoked_or_exempt_with_a_reason(): void
    {
        $onDisk = $this->harnessesOnDisk();
        [$invoked, $exempt] = $this->accountedFor();

        /* PREMISE, because a census that silently finds nothing passes. If the glob or the parse
           breaks, every assertion below is vacuously true and this file becomes decoration. */
        $this->assertGreaterThan(50, count($onDisk),
            'the harness glob found almost nothing, so this census is measuring the wrong place '
            . 'rather than reporting a clean roster');

        $this->assertGreaterThan(50, count($invoked),
            'the runner parse found almost no invocations, so every script would read as '
            . 'unaccounted and this test would fail for the wrong reason — or, if the lists were '
            . 'empty on both sides, pass for the wrong reason');

        $unaccounted = array_values(array_diff($onDisk, $invoked, $exempt));

        $this->assertSame([], $unaccounted, sprintf(
            "these MySQL verification harnesses exist and the runner never invokes them:\n  %s\n\n"
            . "Add a `run_one` call for each, or name it in "
            . "`NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE` with a reason. A script nobody runs is "
            . "not evidence — fourteen harnesses were once in exactly this state while the roster "
            . "printed that every script had passed. The runner carries this same check, but it "
            . "needs a live MySQL and no CI job runs it, which is why this test exists.",
            implode("\n  ", $unaccounted)
        ));
    }

    /**
     * THE OTHER DIRECTION: an exemption must name a harness that EXISTS.
     *
     * A phantom exemption is the failure nobody looks for. Delete a harness, leave its name in the
     * array, and the roster still reports itself complete while the exemption guards nothing — and
     * the next reader takes the entry as evidence that the measurement was considered and declined,
     * when in fact the subject is gone.
     */
    #[Test]
    public function test_no_exemption_names_a_harness_that_no_longer_exists(): void
    {
        $onDisk = $this->harnessesOnDisk();
        [, $exempt] = $this->accountedFor();

        $this->assertNotSame([], $exempt,
            'the exemption array parsed as empty. Either it was removed — in which case the two '
            . 'production-restore harnesses are now unaccounted and the test above should say so — '
            . 'or this parse has drifted from the runner and is no longer reading it.');

        $phantom = array_values(array_diff($exempt, $onDisk));

        $this->assertSame([], $phantom, sprintf(
            'the runner exempts harnesses that do not exist: %s. Remove the entry, or restore the '
            . 'harness it names.',
            implode(', ', $phantom)
        ));
    }

    /**
     * AND THE RUNNER KEEPS ITS OWN GUARD. This test does not replace it: the runner is what a
     * person executes against a real server, and its check runs against the invocations that
     * actually happened rather than against a parse of its own text. Both halves are wanted, and
     * removing either should be a deliberate act rather than a silent one.
     */
    /**
     * THE REVERSE DIRECTION, WHICH NOTHING CHECKED: does every name the runner invokes EXIST?
     *
     * The original census asked one question — is every harness on disk accounted for — and a
     * census with one direction is half a census. A `run_one` naming a file that is not there was
     * accepted silently, and the only thing that would notice is a human reading a FAIL in a run
     * nobody is obliged to make.
     *
     * THE SAFE SET IS THE NAMES ON DISK, enumerated, and every token in the runner is checked
     * against it — rather than hunting for shapes that look like typos, which would be short by the
     * one nobody thought of. Note the safe set is every `*.php` in `bin/`, not only the
     * `*-on-mysql.php` ones, because the roster legitimately invokes two `measure-*` probes.
     */
    #[Test]
    public function test_every_name_the_runner_invokes_is_a_script_that_exists(): void
    {
        [$invoked, $exempt] = $this->accountedFor();
        $onDisk = $this->scriptsOnDisk();

        $this->assertNotEmpty($invoked, 'the parser found no invocations at all, so it is measuring nothing');

        $phantom = array_values(array_diff(array_merge($invoked, $exempt), $onDisk));

        $this->assertSame(
            [],
            $phantom,
            "The runner names " . count($phantom) . " script(s) that are not on disk: "
            . implode(', ', $phantom) . ". A registration of a file that does not exist is worse "
            . 'than no registration: the roster reports a FAIL that reads like a broken harness, '
            . 'and this census reported the real harness as covered.'
        );

        /*
         * AND THE INSTRUMENT IS PROVED, NOT ASSUMED. An empty-diff assertion passes identically
         * when the parser has gone quiet — which is how this file's other four tests stayed green
         * through the substring defect. So a phantom name is injected in memory and must be
         * reported. This is the storefront lane's lesson borrowed: a positive control that shows
         * the instrument has not merely stopped looking.
         */
        $withPhantom = str_replace(
            'run_one verify-sec13-migration-on-mysql',
            "run_one verify-no-such-harness-on-mysql\nrun_one verify-sec13-migration-on-mysql",
            (string) file_get_contents($this->root() . '/' . self::RUNNER)
        );
        [$injected] = $this->accountedFor($withPhantom);

        $this->assertContains(
            'verify-no-such-harness-on-mysql',
            $injected,
            'the parser did not even see an injected registration, so the empty diff above may '
            . 'mean it is reading nothing rather than finding nothing'
        );
        $this->assertNotContains(
            'verify-no-such-harness-on-mysql',
            $onDisk,
            'PREMISE: the phantom name must not accidentally be a real script'
        );
    }

    /**
     * THE POSITIVE CONTROL FOR THE RECOGNISER ITSELF — the check that would have caught the defect.
     *
     * Every assertion above is of the form "nothing is wrong", and all of them passed while the
     * recogniser was matching by substring. So the recogniser is fed a KNOWN-BAD runner in memory
     * and must report the harness as unaccounted-for. Without this, making the match loose again is
     * a silent change: every other test in this file stays green.
     *
     * The mutation is the real one the support lane hit: rename a `run_one` entry by appending to
     * it. The old suffix-anchored pattern captured the original name out of the longer one.
     */
    #[Test]
    public function test_renaming_a_run_one_entry_makes_its_harness_unaccounted_for(): void
    {
        $runner = (string) file_get_contents($this->root() . '/' . self::RUNNER);
        $victim = 'verify-sec13-migration-on-mysql';

        $this->assertStringContainsString(
            "run_one {$victim}",
            $runner,
            'PREMISE: the entry this control mutates is not in the runner any more, so the control '
            . 'proves nothing. Point it at an entry that is.'
        );

        [$before] = $this->accountedFor($runner);
        $this->assertContains(
            $victim,
            $before,
            'PREMISE: the parser does not credit this harness even unmutated, so a negative result '
            . 'below would mean nothing.'
        );

        $mutated = str_replace("run_one {$victim}", "run_one {$victim}-REVERTED", $runner);
        $this->assertNotSame($runner, $mutated, 'the mutation did not apply');

        [$after] = $this->accountedFor($mutated);

        $this->assertNotContains(
            $victim,
            $after,
            "Renaming `run_one {$victim}` to `{$victim}-REVERTED` left the parser still crediting "
            . "`{$victim}`. That is the substring defect: the harness reads as registered while the "
            . 'runner invokes a file that does not exist. The capture must be a WHOLE token.'
        );

        $this->assertContains(
            $victim . '-REVERTED',
            $after,
            'the parser should read the mutated token as its own name — if it captured nothing at '
            . 'all, the first assertion would pass for the wrong reason.'
        );
    }

    #[Test]
    public function test_the_runner_still_carries_its_own_completeness_guard(): void
    {
        $code = implode("\n", $this->runnerCodeLines());

        /*
         * THREE STRUCTURAL PARTS, NOT ONE TOKEN — and the first version of this case asserted one
         * token and a mutation SURVIVED it. `UNACCOUNTED` appears four times in the runner, so
         * renaming the declaration left the word in place and this case stayed green. The lesson
         * is the one about scoping an assertion to the block rather than the file: a substring
         * search over a 1,100-line script answers "does this word exist anywhere".
         *
         * What makes the guard a guard is that it (a) walks the harnesses on disk, (b) says so,
         * and (c) FAILS THE RUN. A guard that reports and exits 0 is a log line.
         */
        $this->assertStringContainsString('*-on-mysql.php', $code,
            "the runner no longer walks the harnesses on disk, so its own completeness guard "
            . 'cannot see a script that exists. This test reads the roster\'s TEXT; the runner '
            . 'checks what it actually invoked, which is the backstop for a `run_one` spelled in '
            . 'some way this parse does not recognise — a real gap, hit once already by a '
            . '`report-`-prefixed harness.');

        $this->assertStringContainsString('INCOMPLETE ROSTER', $code,
            "the runner's completeness block no longer reports an incomplete roster");

        /*
         * SCOPED TO THE GUARD'S OWN `if` BLOCK, and the first version was not -- it searched a
         * fixed 400-character window after `INCOMPLETE ROSTER`, which reaches past the block's
         * `fi` and into the NEXT `if [ "${#FAILED[@]}" ... ]` branch, whose own `exit 1` satisfied
         * the assertion. A mutation that removed the guard's `exit 1` SURVIVED on that.
         *
         * THE SAME ROOT CAUSE AS THE SURVIVOR BEFORE IT, which is why it is written out: both were
         * an assertion whose window was wider than the thing it measured -- first the whole file,
         * then the block plus its neighbour. CLAUDE.md states the rule for exactly this ("scope
         * the search to the block too"), and a half-scoped window is still the same mistake. The
         * slice now ends at the first `fi`, so only this branch's own statements can satisfy it.
         */
        $block = substr($code, strpos($code, 'INCOMPLETE ROSTER'));
        $endOfBlock = strpos($block, "\nfi");
        $block = $endOfBlock === false ? $block : substr($block, 0, $endOfBlock);

        $this->assertStringContainsString('exit 1', $block,
            'the runner reports an incomplete roster and then carries on. A completeness guard '
            . 'that does not fail the run is a log line, and the roster would go on printing that '
            . 'every script passed — which is the original defect, not a cosmetic one.');

        $this->assertStringContainsString('NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE', $code,
            'the exemption array has been renamed or removed; this test parses it by name');
    }

    /* =============================================================================================
     * THE CONNECTION, NOT THE REGISTRATION. The three cases below are a different invariant from
     * the completeness ones above: not "is every harness registered" but "can the registered set
     * reach a server that is not on this machine". Added 2026-12-04 with the `mysql-verifications`
     * CI job (P05-03 / GAP-151), because the job rests on exactly these two properties and neither
     * was asserted anywhere.
     * ============================================================================================= */

    /**
     * `${MYSQL_SOCK-default}` AND NOT `${MYSQL_SOCK:-default}` — ONE CHARACTER, AND IT IS WHAT KEPT
     * THE ROSTER OUT OF CI FOR THE WHOLE OF ITS EXISTENCE.
     *
     * The runner has always implemented a complete TCP mode: it branches on an empty socket and
     * every harness takes a host and a port as an alternative. None of it was reachable. `:-`
     * substitutes the default for an EMPTY value as well as an unset one, so `MYSQL_SOCK=` — the
     * only way to ask for TCP — still produced `/var/run/mysqld/mysqld.sock`, every harness tried a
     * socket that does not exist on a runner, and the host branch could never be taken.
     *
     * THE SHELL SEMANTICS ARE PROVEN HERE RATHER THAN RESTATED. A test that only asserted the
     * absence of a colon would be asserting a spelling; this one runs both forms and shows that
     * they differ, so the reason the spelling matters is in the evidence and not just in the prose.
     */
    #[Test]
    public function test_the_runner_lets_an_explicitly_empty_socket_select_tcp(): void
    {
        $code = implode("\n", $this->runnerCodeLines());

        $this->assertStringContainsString('SOCK="${MYSQL_SOCK-', $code,
            'run-mysql-verifications.sh no longer reads MYSQL_SOCK with the `-` default form. '
            . 'Without it an explicitly empty MYSQL_SOCK cannot select the TCP branch, and the '
            . 'mysql-verifications CI job — whose service container has no socket to share — '
            . 'cannot connect at all.');

        $this->assertStringNotContainsString('${MYSQL_SOCK:-', $code,
            'run-mysql-verifications.sh is back to `${MYSQL_SOCK:-...}`. That substitutes the '
            . 'default for an EMPTY value as well as an unset one, so `MYSQL_SOCK=` — the only way '
            . 'to ask for TCP — silently becomes a socket path again. This is the exact regression '
            . 'that made the roster unrunnable in CI.');

        /*
         * THE PREMISE, EXECUTED. If bash did not distinguish the two forms the assertions above
         * would be superstition. Run under `env -u` so the variable is genuinely unset for one
         * case and genuinely empty for the other.
         */
        $unsetCase = trim((string) shell_exec(
            'env -u MYSQL_SOCK bash -c \'printf "%s" "${MYSQL_SOCK-DEFAULTED}"\' 2>/dev/null'
        ));
        $emptyDash = trim((string) shell_exec(
            'MYSQL_SOCK= bash -c \'printf "%s" "${MYSQL_SOCK-DEFAULTED}"\' 2>/dev/null'
        ));
        $emptyColon = trim((string) shell_exec(
            'MYSQL_SOCK= bash -c \'printf "%s" "${MYSQL_SOCK:-DEFAULTED}"\' 2>/dev/null'
        ));

        $this->assertSame('DEFAULTED', $unsetCase,
            'an UNSET MYSQL_SOCK must still get the default, or a hand-run on a developer machine '
            . 'would stop finding the local socket');
        $this->assertSame('', $emptyDash,
            'the `-` form must pass an explicitly empty value through, which is how TCP is '
            . 'requested');
        $this->assertSame('DEFAULTED', $emptyColon,
            'the `:-` form must be shown to swallow an explicitly empty value — this is the '
            . 'measurement that makes the two assertions above meaningful rather than stylistic');
    }

    /**
     * NO HARNESS MAY SUBSTITUTE A SOCKET PATH FOR AN EXPLICITLY EMPTY VARIABLE — the same bug one
     * layer down, and it was in TWELVE harnesses.
     *
     * `getenv('X_MYSQL_SOCKET') ?: '/var/run/mysqld/mysqld.sock'` has the identical defect: `?:`
     * treats `''` like unset. Passing `X_MYSQL_SOCKET=` therefore handed PDO a socket path that
     * does not exist on a runner, and the harness answered
     * `SQLSTATE[HY000] [2002] No such file or directory` and measured nothing. Found by running
     * the whole roster in a private mount namespace with the socket hidden — which is what a CI
     * runner looks like — and then confirmed statically against every harness on disk.
     *
     * THE SAFE SHAPE IS ENUMERATED, NOT THE DANGEROUS ONE, so a spelling nobody has written yet is
     * caught too: a harness may resolve its socket to the empty string, to null, or to a path it
     * found with `file_exists`, and it may default an UNSET value to anything it likes. What it may
     * not do is turn an explicitly empty value into a path. The detector keys on `?:` followed by a
     * quoted literal ending in `.sock`, which is that one shape and nothing else.
     *
     * COMMENTS ARE STRIPPED FIRST. The fix's own note quotes `?:` and the socket path while
     * explaining why they were removed, so a census over raw source would be satisfied — or
     * broken — by prose about the thing it measures. That trap has fired eight times in this
     * repository and this is the ninth place it would have.
     */
    #[Test]
    public function test_no_harness_turns_an_explicitly_empty_socket_variable_into_a_path(): void
    {
        $offenders = [];
        $scanned = 0;

        foreach ($this->harnessesOnDisk() as $stem) {
            $relative = self::BIN . '/' . $stem . '.php';

            if (! is_file($this->root() . '/' . $relative)) {
                continue;
            }

            $scanned++;
            $code = $this->sourceWithoutComments($relative);

            if (preg_match_all(self::EMPTY_SOCKET_BECOMES_A_PATH, $code, $m)) {
                foreach ($m[0] as $hit) {
                    $offenders[] = $stem . ': ' . trim($hit);
                }
            }
        }

        /* PREMISE: a census that reads nothing passes. */
        $this->assertGreaterThan(50, $scanned,
            'the harness glob read almost nothing, so a clean result would mean nothing');

        sort($offenders);

        $this->assertSame([], $offenders,
            "A MySQL harness turns an explicitly empty socket variable into a socket path:\n"
            . '  ' . implode("\n  ", $offenders) . "\n"
            . "Use `\$x = getenv('X') === false ? '/var/run/mysqld/mysqld.sock' : getenv('X');` so "
            . "an UNSET value still defaults (a hand-run on a developer machine is unchanged) and "
            . "an EMPTY one selects TCP. With `?:` the harness answers SQLSTATE[HY000] [2002] on "
            . "any runner that has no local mysqld, which is every runner the mysql-verifications "
            . 'job uses.');

        /* THE OTHER DIRECTION: the detector must catch the shape it exists to catch. */
        $this->assertSame(
            1,
            preg_match_all(
                self::EMPTY_SOCKET_BECOMES_A_PATH,
                "<?php\n\$socket = getenv('FIXTURE_MYSQL_SOCKET') ?: '/var/run/mysqld/mysqld.sock';\n",
                $ignored
            ),
            'the detector no longer recognises the shape it exists to catch, so the clean result '
            . 'above proves nothing'
        );

        /* AND IT MUST NOT CATCH THE SAFE SHAPES, or the fix could not be written at all. */
        $this->assertSame(
            0,
            preg_match_all(
                self::EMPTY_SOCKET_BECOMES_A_PATH,
                "<?php\n"
                . "\$a = getenv('A_MYSQL_SOCKET') ?: '';\n"
                . "\$b = getenv('B_MYSQL_SOCKET') ?: null;\n"
                . "\$cEnv = getenv('C_MYSQL_SOCKET');\n"
                . "\$c = \$cEnv === false ? '/var/run/mysqld/mysqld.sock' : \$cEnv;\n"
                . "\$d = getenv('D_MYSQL_SOCKET') ?: (getenv('DB_SOCKET') ?: '');\n",
                $ignoredToo
            ),
            'the detector refuses a safe shape, which would make the invariant impossible to satisfy'
        );
    }

    /**
     * THE SAME DEFECT IN A FOURTH SYNTAX -- a CLI FLAG, which the sibling census above cannot see.
     *
     * The case above enumerates the ENVIRONMENT-VARIABLE spellings of "an explicitly empty socket
     * became a path". It was written alongside the repair of twelve harnesses, and it is keyed on
     * `getenv(...) ?: '<path>.sock'`. Ten scripts in this directory take `--socket=` as a COMMAND
     * LINE FLAG instead, with `null` as the sentinel for absent, and an empty flag value sets the
     * empty STRING -- which is not null. The DSN then reads `mysql:unix_socket=` and PDO answers
     * `SQLSTATE[HY000] [2002] No handler for this scheme`, a message that names neither the socket
     * nor the flag. In five of those scripts an empty string ALSO skips the socket auto-detection,
     * because that is guarded by `=== null`.
     *
     * This is not hypothetical and it is not a tidy-up. `verify-ops-measurements-on-mysql` is
     * registered with `--socket="${SOCK}"` passed UNCONDITIONALLY -- outside the `CLI_CONN` branch
     * that omits the flag in TCP mode -- and it is the ONE failure of the first TCP-mode roster
     * run, on 2026-12-04: 100 passed, 1 failed, and this was the one. The other six carried the
     * same parser latently, reachable the moment anyone registers them the way that one was
     * registered, or runs them by hand with `--socket=`.
     *
     * The lesson is the project's own and it was committed by the change that was teaching it: the
     * repair enumerated the dangerous spellings it had thought of, and the spelling nobody thought
     * of was a different kind of input altogether.
     *
     * WHAT THIS CASE IS, STATED PLAINLY: a SOURCE check. The behavioural proof is a roster run on
     * a machine with no mysqld socket, which is what CI is and what `unshare -m` with a tmpfs over
     * `/run/mysqld` reproduces here; a PHPUnit case cannot do it, because on a developer machine
     * the socket auto-detection finds the real socket and the probe is inconclusive.
     */
    public function test_no_harness_lets_an_empty_socket_FLAG_become_a_socket_path(): void
    {
        $offenders = [];
        $scanned = 0;

        foreach ($this->harnessesOnDisk() as $stem) {
            $relative = self::BIN . '/' . $stem . '.php';

            if (! is_file($this->root() . '/' . $relative)) {
                continue;
            }

            $code = $this->sourceWithoutComments($relative);

            /* Only the scripts this is about: they declare `null` as the absent-socket sentinel
               AND they parse `--flag=value` arguments. A harness that reads only the environment
               is the sibling case's subject, not this one. */
            if (! str_contains($code, "'socket' => null") || ! str_contains($code, '--([a-z]+)=')) {
                continue;
            }

            $scanned++;

            if (! self::emptinessSelectsTcp($code)) {
                $offenders[] = $stem;
            }
        }

        /* PREMISE: a census that reads nothing passes. */
        $this->assertGreaterThan(5, $scanned,
            'no flag-parsing harness was scanned, so a clean result here would mean nothing');

        sort($offenders);

        $this->assertSame([], $offenders,
            "A MySQL harness takes `--socket=` as a flag and does NOT normalise an empty value to "
            . "its null sentinel:\n  " . implode("\n  ", $offenders) . "\n"
            . "Write `\$opt[\$m[1]] = (\$m[1] === 'socket' && \$m[2] === '') ? null : \$m[2];` so an "
            . "absent flag still auto-detects on a developer machine and an EMPTY one selects TCP. "
            . 'Without it the harness builds `mysql:unix_socket=` and answers [2002] No handler for '
            . 'this scheme on every runner the mysql-verifications job uses.');

        /* BOTH DIRECTIONS. The bad fixture must be caught and the good one must not, or the clean
           result above is a statement about the detector rather than about the harnesses. */
        $bad = "<?php\n\$opt = ['socket' => null];\n"
            . "preg_match('/^--([a-z]+)=(.*)\$/', \$a, \$m);\n\$opt[\$m[1]] = \$m[2];\n";
        $good = [
            'normalise at the parse' => "<?php\n\$opt = ['socket' => null];\n"
                . "\$opt[\$m[1]] = (\$m[1] === 'socket' && \$m[2] === '') ? null : \$m[2];\n",
            'guard at the DSN' => "<?php\n\$opt = ['socket' => null];\n"
                . "\$dsn = \$opt['socket'] !== null && \$opt['socket'] !== '' ? 'unix' : 'tcp';\n",
            'truthiness' => "<?php\n\$opt = ['socket' => null];\n"
                . "\$dsn = \$opt['socket'] ? 'unix' : 'tcp';\n",
        ];

        $this->assertFalse(self::emptinessSelectsTcp($bad),
            'the detector no longer recognises the unsafe shape, so the clean result above proves nothing');

        /* EVERY safe spelling that really occurs in this directory, each exercised. The first
           version of this case accepted only the first of the three and condemned TWO CORRECT
           harnesses -- `verify-ord008-migration` (which guards at the DSN) and
           `verify-gate-f-schema` (which relies on an empty string being falsy). That is the
           direction a safe-set census is allowed to fail in: loudly, on a correct subject, rather
           than silently on a defective one. It is recorded here because the fixtures alone would
           not have caught it -- the real population did. */
        foreach ($good as $spelling => $fixture) {
            $this->assertTrue(self::emptinessSelectsTcp($fixture),
                "the detector no longer recognises the safe spelling '{$spelling}', so it would "
                . 'condemn a correct harness');
        }
    }

    /**
     * Does this source make an EMPTY socket value select TCP?
     *
     * Three spellings do it and all three occur in `tests/Support/Security/bin/`. The property is
     * "emptiness selects TCP"; which of the three a file uses is style.
     */
    private static function emptinessSelectsTcp(string $code): bool
    {
        return
            /* 1. Normalise at the parse: an empty `--socket=` becomes the null sentinel, which
                  also re-enables the socket auto-detection those files guard with `=== null`. */
            preg_match("/'socket'.*===\s*''.*\?\s*null/", $code) === 1
            /* 2. Guard at the DSN: `!== null && !== ''` before interpolating `unix_socket=`. */
            || preg_match("/\\\$opt\\['socket'\\]\s*!==?\s*''/", $code) === 1
            /* 3. Truthiness: `$opt['socket'] ? unix_socket : host`. An empty string is falsy, so
                  this is correct; `??` is excluded because it is a null-coalesce, not a test. */
            || preg_match("/\\\$opt\\['socket'\\]\s*\?(?!\?)/", $code) === 1;
    }

    /**
     * A CI JOB RUNS THE ROSTER — and the class docblock above used to say, correctly, that none
     * did. That is now this test's job to keep true.
     *
     * Three properties, each one a thing the job would otherwise be free to lose silently:
     *   1. some job invokes the runner at all;
     *   2. it passes MYSQL_SOCK EMPTY, so the TCP branch is taken — a job that forgot this would
     *      fail with 36 identical socket errors and read as a server problem;
     *   3. it names no `--testsuite`, which is the owner's no-duplication condition
     *      ("avoid unnecessary CI duplication") expressed as a property of the job rather than as
     *      an intention in a comment.
     *
     * KEYED ON THE JOB'S NAME, NOT ON A LINE. Every line-keyed inventory in this repository has
     * gone stale, several of them inside the change that was citing them.
     */
    #[Test]
    public function test_a_ci_job_runs_the_mysql_verification_roster(): void
    {
        $path = $this->root() . '/.github/workflows/ci.yml';
        $this->assertFileExists($path, 'the CI workflow is gone');

        $workflow = (string) file_get_contents($path);

        $this->assertStringContainsString('run-mysql-verifications.sh', $workflow,
            'NO CI JOB RUNS THE MySQL ROSTER ANY MORE. Every engine-specific assertion in it, and '
            . 'its own completeness guard, are then reachable only by whoever remembers to run it '
            . "by hand — which was the state this test was written to end. The job is\n"
            . "  mysql-verifications   in .github/workflows/ci.yml\n"
            . 'and it was authorised by the owner on 2026-12-04 (P05-03 / GAP-151).');

        /* The job's own block, located by its key and ended by the next key at the same indent. */
        $lines = explode("\n", $workflow);
        $block = [];
        $inside = false;

        foreach ($lines as $line) {
            if (preg_match('/^  mysql-verifications:\s*$/', $line)) {
                $inside = true;
                continue;
            }

            if ($inside && preg_match('/^  [A-Za-z0-9_-]+:\s*$/', $line)) {
                break;
            }

            if ($inside) {
                $block[] = $line;
            }
        }

        $job = implode("\n", $block);

        $this->assertNotSame('', trim($job),
            'the `mysql-verifications` job block could not be read, so the properties below would '
            . 'all pass against an empty string');

        $this->assertStringContainsString('run-mysql-verifications.sh', $job,
            'the `mysql-verifications` job no longer runs the roster — some other job in this '
            . 'workflow mentions it, which is not the same thing');

        $this->assertMatchesRegularExpression('/MYSQL_SOCK=\s*\\\\?\s*$/m', $job,
            'the `mysql-verifications` job no longer passes MYSQL_SOCK as EMPTY. A CI service '
            . 'container is reachable only over TCP and has no socket to share, so without an '
            . 'explicitly empty MYSQL_SOCK every harness tries a socket path that does not exist '
            . 'and the whole job fails in a way that reads as a database problem.');

        $this->assertStringNotContainsString('--testsuite', $job,
            'the `mysql-verifications` job now runs a PHPUnit suite as well as the roster. The '
            . 'Unit, Contract and Feature suites belong to the `tests` and `tests-degraded` jobs '
            . 'and run on SQLite :memory:; repeating one here is the duplication the owner ruled '
            . 'out when authorising this service ("avoid unnecessary CI duplication").');
    }
}
