<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 03 — THE FIXTURE'S STORE SET MUST BE REBUILDABLE FROM A CLEAN DATABASE.
 * =================================================================================================
 *
 * WHY THIS EXISTS, measured on 2026-12-01 in this container rather than reasoned about.
 *
 * Every dated Phase 03 capture names its store by slug, and `storefront-matrix.cjs` declares five:
 * `damascus-textiles`, `aleppo-soap`, `p3fixt-no-theme`, `p3fixt-homs-tech`,
 * `p3fixt-latakia-green`. The documented rebuild recipe was three commands:
 *
 *     php artisan migrate:fresh --seed --force
 *     php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
 *     php docs/development/phase-3/tools/seed-storefront-fixture.php
 *
 * Run exactly that way, it produces **two** of the five. `damascus-textiles` and `aleppo-soap` do
 * not exist, and NOTHING SAYS SO:
 *
 *   - There is no `.env` in this repository, so `app()->environment()` is `production`.
 *   - `database/seed-p2dev.php:15` refuses outside `local`/`testing` -- a deliberate safety
 *     control, correctly placed, which creates the operator, the merchant AND both of those two
 *     stores. It threw.
 *   - `php artisan tinker --execute` PRINTS the exception and **exits 0**. Measured: `exit=0` with
 *     `RuntimeException ... refuses to run outside local/testing` on stdout. So a reader chaining
 *     the three commands, or a script with `set -e`, sees success.
 *   - `seed-storefront-fixture.php` then printed `no store with slug damascus-textiles, skipped`
 *     for each absent store and **also exited 0**, because an absent store was treated as a
 *     tolerable condition rather than a broken premise.
 *
 * The cost is not cosmetic. The stylique arm of `P03-A-03`'s axe sweep could not be re-measured in
 * this container, and `PHASE-03-PERFORMANCE-TARGETS.md` recorded T7's residual as unverifiable for
 * that reason -- an evidence base nobody can re-measure, because of one missing environment
 * variable and two tools that exit 0 on failure.
 *
 * SO THIS TEST ASSERTS THE SET RATHER THAN DESCRIBING IT, in four directions. It is a SOURCE test
 * on purpose: the suite runs on `:memory:` and the fixture is a gitignored developer artefact, so
 * what is checkable here is that the declaration, the harness, the refusal and the recipe agree.
 * The measurement itself is a dated run and lives in the evidence directory.
 */
class StorefrontFixtureStoreSetIsReproducibleTest extends TestCase
{
    private const TOOL = 'docs/development/phase-3/tools/seed-storefront-fixture.php';
    private const HARNESS = 'docs/development/phase-3/tools/storefront-matrix.cjs';

    /** The five stores every Phase 03 capture is taken against. */
    private const DECLARED = [
        'damascus-textiles',
        'aleppo-soap',
        'p3fixt-no-theme',
        'p3fixt-homs-tech',
        'p3fixt-latakia-green',
    ];

    private function tool(): string
    {
        return file_get_contents(base_path(self::TOOL));
    }

    /**
     * 1. THE TOOL DECLARES THE SET, in one place, as data.
     *
     * Before this, the five slugs were scattered: two implied by `seed-p2dev.php`, one in
     * `THEMELESS_SLUG`, two in `THEME_STORES`, and the catalogue/media/theme_customizes maps each
     * keyed by a subset. Nothing in the tool knew what a COMPLETE fixture was, which is precisely
     * why it could report success on a fixture missing 40% of it.
     */
    #[Test]
    public function test_the_fixture_tool_declares_the_canonical_store_set(): void
    {
        $tool = $this->tool();

        $this->assertStringContainsString('DECLARED_STORES', $tool,
            'The fixture tool carries no single declaration of the store set it must produce, so '
            . 'no tool and no test can tell a complete fixture from a partial one.');

        $block = $this->declaredStoresBlock($tool);

        foreach (self::DECLARED as $slug) {
            $this->assertStringContainsString("'{$slug}'", $block,
                "DECLARED_STORES omits '{$slug}', which every Phase 03 capture names.");
        }
    }

    /**
     * 2. IT REFUSES AN INCOMPLETE SET. A tool that exits 0 on a fixture it could not build is
     *    worse than one that does nothing, because the next step trusts it.
     */
    #[Test]
    public function test_the_fixture_tool_fails_closed_when_a_declared_store_is_absent(): void
    {
        $tool = $this->tool();

        $this->assertStringContainsString('foreach (DECLARED_STORES as', $tool,
            'Nothing iterates DECLARED_STORES to check the fixture is complete.');

        // The refusal must reach the exit path, not just stdout. `$problems` is the tool's own
        // fail-closed channel: it prints FIXTURE INCOMPLETE and `exit(1)`.
        $this->assertMatchesRegularExpression(
            '/\$problems\[\]\s*=\s*"declared store/',
            $tool,
            'An absent declared store is still only printed, not pushed onto $problems, so the '
            . 'tool exits 0 on a fixture that cannot carry a single Phase 03 capture.'
        );

        // And the diagnosis has to name the cause, because the cause is invisible: the preceding
        // command exited 0.
        $this->assertStringContainsString('APP_ENV=local', $tool,
            'The refusal does not name APP_ENV=local, which is the single reason the two '
            . 'seed-p2dev.php stores are missing and the reason the failure is silent.');
    }

    /**
     * 3. THE HARNESS AND THE TOOL DECLARE THE SAME SET, in both directions.
     *
     * A store the harness can drive but the tool never creates is a capture command that cannot
     * run; a store the tool creates but the harness cannot drive is a fixture row no evidence uses.
     */
    #[Test]
    public function test_the_harness_drives_exactly_the_stores_the_tool_declares(): void
    {
        $harness = file_get_contents(base_path(self::HARNESS));

        $block = substr($harness, strpos($harness, 'const FIXTURE_CUSTOMER'));
        $block = substr($block, 0, strpos($block, '};'));

        preg_match_all("/^\s*'([a-z0-9-]+)':/m", $block, $m);
        $harnessStores = $m[1];

        sort($harnessStores);
        $declared = self::DECLARED;
        sort($declared);

        $this->assertSame($declared, $harnessStores,
            'storefront-matrix.cjs FIXTURE_CUSTOMER and this test\'s declared set disagree, so a '
            . 'capture is either impossible to take or taken against a store nothing seeds.');

        // And the same set must be the one the tool declares, so all three agree.
        $toolBlock = $this->declaredStoresBlock($this->tool());
        foreach ($harnessStores as $slug) {
            $this->assertStringContainsString("'{$slug}'", $toolBlock,
                "The harness drives '{$slug}' but DECLARED_STORES does not name it.");
        }
    }

    /**
     * 4. EVERY DOCUMENT IN `docs/development/` THAT PRINTS THE CHAIN PRINTS THE WORKING CHAIN.
     *
     * This is the ratchet that matters most, because the broken recipe is COPIED.
     *
     * IT WAS SCOPED TO `docs/development/phase-3` WHEN IT WAS WRITTEN, AND THE NARROW SCOPE WAS
     * DELIBERATE: the other occurrences are other lanes' dated evidence, and this lane reported
     * them rather than editing them. **Widened to all of `docs/development/` on 2026-12-02**, once
     * those occurrences were read and fixed, because the argument for keeping it narrow was about
     * who edits a file, not about what is true — and a ratchet that stops at a directory boundary
     * is an exemption with a nicer name.
     *
     * THE FIRST VERSION OF THIS CHECK WAS UNSOUND IN BOTH DIRECTIONS AND REPORTED A FALSE
     * POSITIVE, which is why it is now region-aware. It tested each PHYSICAL line, so:
     *
     *   - a shell line-continuation was a FALSE POSITIVE. `adm-002-store-360-contrast-2026-12-01`
     *     writes `APP_ENV=local DB_CONNECTION=… CACHE_STORE=file \` and then the `php artisan
     *     tinker …` on the next line. That recipe is CORRECT, and the line-based check named it as
     *     an offender in a report to the coordinator. Measured and withdrawn.
     *   - an `export APP_ENV=local` at the head of a block would have been a false positive too,
     *     and an `APP_ENV=production` prefix a false NEGATIVE, since neither is on the invocation's
     *     own line.
     *
     * So the check now (a) joins physical lines ending in `\` into one logical line, and (b) looks
     * for `APP_ENV=local` on that logical line or EARLIER IN THE SAME REGION — the enclosing fenced
     * code block for Markdown, the enclosing docblock for PHP. That models what a shell actually
     * does rather than what a line looks like. It is not an exemption list: no path, no file and no
     * phase is excused, and a region that sets `APP_ENV` to anything else still fails.
     */
    #[Test]
    public function test_every_copy_of_the_rebuild_recipe_sets_app_env(): void
    {
        $root = base_path('docs/development');
        $offenders = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($it as $file) {
            /* EXTENSIONS, AND THE SET WAS WRONG WHEN THIS WAS WIDENED TO `docs/development`.
               It read `['md', 'php', 'sh']`, which widened the DIRECTORY and left the FILE TYPE
               alone -- and `.cjs` is the extension almost every harness in this project uses. An
               independent shell cross-check over all file types found two `.cjs` harnesses
               spawning the invocation with no APP_ENV, which this test could not see. Widening one
               dimension of a scope and not the other is the same shape as the repair that stopped
               at the edge of its measurement.

               `.txt` IS DELIBERATELY NOT HERE, AND THE REASON IS NOT A PATH EXEMPTION. A `.txt`
               under an evidence directory is a TRANSCRIPT -- the recorded output of a run, which
               for `1-ARM-A-recipe-without-app-env.txt` is a run deliberately made WITHOUT
               `APP_ENV` to measure what happens. Forbidding the broken command inside a transcript
               would forbid recording the measurement. A transcript is evidence of what was run; a
               recipe is an instruction to run it, and only the second is in scope. */
            if (! $file->isFile()
                || ! in_array($file->getExtension(), ['md', 'php', 'sh', 'cjs', 'js'], true)) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $file->getPathname());

            foreach ($this->nonCompliantInvocations($file->getPathname()) as $line) {
                $offenders[] = $relative . ':' . $line;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders,
            "These lines invoke seed-p2dev.php without APP_ENV=local in force. With no `.env` the "
            . "guard at seed-p2dev.php:15 throws, `tinker --execute` prints the exception and "
            . "EXITS 0, and the recipe silently produces a fixture with no merchant, no operator "
            . "and no stores:\n  "
            . implode("\n  ", $offenders)
            . "\n\nPrefix the invocation with APP_ENV=local, or set it earlier in the same block. "
            . 'Do NOT add an exemption for a path: that is where the next broken recipe hides.');
    }

    /**
     * The 1-based line numbers in one file whose `seed-p2dev.php` invocation has no `APP_ENV=local`
     * in force.
     *
     * @return list<int>
     */
    private function nonCompliantInvocations(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $bad = [];

        /* Region boundaries: for Markdown a triple-backtick fence opens and closes one, for PHP
           the docblock delimiters do. A line outside any region is its own region, which is the
           conservative reading -- it cannot borrow an APP_ENV from a block it is not in.
           (This comment used to name the PHP delimiters literally, and the closing one TERMINATED
           THE COMMENT, turning the rest of the sentence into code. Left recorded because it is the
           same class of error as the regex that matched the tail of `inactive:`.) */
        $regionStart = 0;
        $inFence = false;
        $inDocblock = false;

        foreach ($lines as $i => $line) {
            $trimmed = trim($line);

            if (str_starts_with($trimmed, '```')) {
                $inFence = ! $inFence;
                $regionStart = $i + 1;
                continue;
            }

            if (! $inFence && str_contains($line, '/**')) {
                $inDocblock = true;
                $regionStart = $i;
            }

            if ($inDocblock && str_contains($line, '*/')) {
                $inDocblock = false;
                $regionStart = $i + 1;
            }

            if (! str_contains($line, "base_path('database/seed-p2dev.php')")) {
                continue;
            }

            /* A `.cjs` harness spawns it with an `env` OBJECT rather than a shell prefix, so the
               region for those is the enclosing `execFileSync(...)` call and not a fenced block.
               Measured on both harnesses: the object sets DB_CONNECTION, DB_DATABASE and
               CACHE_STORE and inherits the rest from `process.env`. The region scan below already
               covers it, because `APP_ENV: 'local'` written into that object sits within the same
               region and a few lines after the invocation -- so for these files the region is
               extended FORWARD to the end of the call, which is why `$lookahead` exists. */

            /* THE LOGICAL LINE: walk BACK over physical lines that were continued into this one. */
            $first = $i;

            while ($first > $regionStart && str_ends_with(rtrim($lines[$first - 1]), '\\')) {
                $first--;
            }

            $logical = implode(' ', array_slice($lines, $first, $i - $first + 1));

            /* And everything from the region's start up to this invocation, which is where an
               `export APP_ENV=local` would sit. */
            $region = implode("\n", array_slice($lines, $regionStart, $i - $regionStart + 1));

            /* FORWARD WINDOW, for the `env: { … }` form only: a JavaScript object literal puts the
               variables AFTER the command, so a backward-only scan reads a correct harness as
               broken. Bounded to 12 lines so it cannot reach an unrelated later call. */
            $lookahead = implode("\n", array_slice($lines, $i, 12));

            /* ONE REGEX FOR EVERY SPELLING, AND str_contains WAS WRONG THREE TIMES.
               It began as `'APP_ENV=local'`, which misses the JS object form; adding
               `"APP_ENV: 'local'"` then missed `APP_ENV:'local'` WITHOUT THE SPACE, which is how
               `check-variant-persistence-live.cjs` actually writes it -- so the ratchet reported a
               harness I had just FIXED. A literal match on code formatting is brittle by nature;
               this matches `APP_ENV` followed by `=` or `:`, optional quotes, and `local`, so the
               shell prefix, the export and both object spellings are one rule. `APP_ENV=production`
               still fails it, because `local` is required and not merely permitted. */
            $sets = '/\bAPP_ENV\s*[:=]\s*[\x27"]?local[\x27"]?/';

            $compliant = preg_match($sets, $logical) === 1
                || preg_match($sets, $region) === 1
                || preg_match($sets, $lookahead) === 1;

            if (! $compliant) {
                $bad[] = $i + 1;
            }
        }

        return $bad;
    }

    private function declaredStoresBlock(string $tool): string
    {
        $at = strpos($tool, 'const DECLARED_STORES');

        if ($at === false) {
            return '';
        }

        $end = strpos($tool, '];', $at);

        return substr($tool, $at, $end === false ? 2000 : $end - $at);
    }
}
