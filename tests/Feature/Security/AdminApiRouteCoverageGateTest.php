<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-P7-01`'s "EVERY" CLAUSE — WHICH `api/admin/*` ROUTES ARE DRIVEN BY A TEST AT ALL.
 * =================================================================================================
 *
 * The row's live next action asks for the authorization claim to be established *"**BEHAVIOURALLY,
 * not by token matching**, which is the only method that cannot be defeated by a spelling"*, and
 * ends: *"Until that census exists, the honest status is: the nine known families are closed and
 * verified; **the population is unmeasured**."*
 *
 * **THE CENSUS EXISTS AND THAT SENTENCE IS STALE.** `AdminApiRouteBehaviouralCensus{1,2,3,4}Test`
 * drive **31 routes each — 124, the row's own figure** — each with three principals: an
 * unpermissioned staff member of the owning store (the verdict), the store's own owner (the
 * positive control, so "nobody got in" cannot pass for a gate) and a merchant of another tenant
 * (the tenancy control). Measured 2026-12-01: **142 passed, 1,476 assertions**.
 *
 * -------------------------------------------------------------------------------------------------
 * SO WHAT IS ACTUALLY LEFT IS A COVERAGE QUESTION, AND NOTHING ASSERTED IT.
 *
 * Measured against the booted router rather than against a document: **128** distinct `api/admin/` paths exist (127 until 2026-12-03, when the owner's `J270` ruling added `cod-collection-confirm`, the authorized courier confirmation surface) and **every one of them is named by at least one file under `tests/`** — {@see UNDRIVEN} is empty. **THIS PARAGRAPH SAID "114 are named ... and 13 are named by none" UNTIL 2026-12-01, AND THOSE FIGURES WERE WITHDRAWN:** all thirteen were false positives of this file own first extraction, which keyed recognition on one spelling of the path (`/api/admin/<path>` literals) while two harnesses write the path bare or pass it relative to a helper. The constant own docblock records the withdrawal; this one went on asserting the retired figures, so the file contradicted itself in the paragraph a reader opens first.
 * The four censuses were written over the population as it was; three routes have been added since,
 * and the read-only and notification endpoints were never in their scope.
 *
 * **This file does not claim the 13 are ungated.** It claims only that nothing drives them, which is
 * a different and checkable fact — the distinction the row itself insists on, since a source reading
 * cannot tell a gate that fires from a gate that is merely present. Converting one of the 13 into a
 * verdict means sending it a request, which is what the censuses do and what this gate counts.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE.
 *
 * `CLAUDE.md` §3: a census hunting for something dangerous is always short by the spelling nobody
 * thought of. So the safe set here is "a live admin path NAMED by some test file", and every other
 * live path is a residual **by default** — including one added by a future route declaration in a
 * spelling nothing here anticipates. {@see UNDRIVEN} is therefore a shrinking list with a date on
 * it, asserted in **both** directions: a path that gains a driver must leave the list, and a path
 * that stops existing must leave it too.
 *
 * Comments are stripped from every test file before the match, because a docblock naming a route it
 * explains rather than drives would count as coverage — `CLAUDE.md` records eight instances of that
 * trap.
 *
 * **THE STRIPPING IS DEFENSIVE HERE AND NOT LOAD-BEARING, AND THE DISTINCTION IS RECORDED BECAUSE
 * THE FIRST VERSION OF THIS NOTE CLAIMED THE STRONGER THING.** It said this file's own docblock
 * names three of the 13 and would therefore satisfy its own gate. Measured by disabling the
 * stripping and re-running: **still green.** The reason is that the extraction matches
 * `/api/admin/<path>` and prose names a route as a bare word (`reviewlist`), so a comment has to
 * spell the full path to collide. The stripping is kept as insurance against the comment that does
 * — this project has hit that trap eight times in three syntaxes — but it is not what makes this
 * gate work, and claiming it was would be the same overstatement the trap itself produces.
 */
class AdminApiRouteCoverageGateTest extends TestCase
{
    use StripsSourceComments;

    /** Distinct paths under `api/admin/`, from the booted router rather than from `routes/api.php` as text. */
    private function livePaths(): array
    {
        $paths = [];

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/')) {
                $paths[substr($route->uri(), strlen('api/admin/'))] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * Test sources, by relative path, with comments stripped.
     *
     * @return array<string,string>
     */
    private function testSources(): array
    {
        $sources = [];
        $root = dirname(__DIR__, 2);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace(dirname($root) . '/', '', $file->getPathname());

            /* This file must not count as a driver of the routes it DISCUSSES. Excluded by name
             * rather than by comment-stripping, because the names below are in code (a declared
             * list), not in prose — stripping cannot reach them and an exclusion must. */
            if (str_contains($relative, 'AdminApiRouteCoverageGateTest')) {
                continue;
            }

            $sources[$relative] = $this->sourceWithoutComments($relative);
        }

        return $sources;
    }

    /**
     * Which test file names this admin path, if any.
     *
     * **THE MATCH IS ON A STRING-LITERAL BOUNDARY, NOT ON THE `/api/admin/` PREFIX, AND THE FIRST
     * VERSION OF THIS FILE GOT THAT WRONG IN A WAY THAT PRODUCED A FALSE RESIDUAL OF THIRTEEN
     * ROUTES.** It extracted `/api/admin/<path>` literals — and `AdminApiRouteBehaviouralCensus2Test`
     * names its whole data table WITHOUT the prefix (`'notifications' => ['GET', 'notifications']`,
     * `['staticsdata', 'GATED', 403, …]`), while `AdminApiWithinTenantPermissionTest` passes bare
     * relative paths to a `read()` helper (`'product-label-status?store_id=' . …`). So an entire
     * census's coverage was invisible, and this gate reported thirteen routes as driven by nothing
     * when every one of them is driven.
     *
     * That was the SAFE-SET rule applied to the wrong axis: enumerating "a path written with the
     * `/api/admin/` prefix" as the safe spelling is a dangerous-spellings list wearing a safe-set
     * costume, and it was short by exactly the spellings nobody thought of. The boundary match below
     * accepts any quoted or path-separated occurrence, so a new harness's style cannot hide coverage.
     */
    private function driverOf(string $path, array $sources): ?string
    {
        $stem = (string) preg_replace('#/\{[^}]+\}$#', '', $path);

        foreach ([$path, $stem] as $candidate) {
            $pattern = '#[\'"/]' . preg_quote($candidate, '#') . '(?:[\'"?]|/\'|\\\')#';

            foreach ($sources as $name => $source) {
                if (preg_match($pattern, $source) === 1) {
                    return $name;
                }
            }
        }

        return null;
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * Live `api/admin/` paths that NO file under `tests/` names. Measured 2026-12-01: **none**.
     *
     * The list exists so that a route added later with nothing driving it is a red build rather than
     * a silent gap. **It began life with thirteen entries, every one of them a false positive of
     * this file's own first extraction** — see {@see driverOf()}. An entry here must carry the date
     * and the reason, and {@see test_nothing_on_the_undriven_list_is_actually_driven()} removes it
     * again the moment something drives the route.
     *
     * @var list<string>
     */
    private const UNDRIVEN = [];

    #[Test]
    public function test_premise_the_router_and_the_test_tree_were_both_really_read(): void
    {
        $live = $this->livePaths();
        $sources = $this->testSources();

        $this->assertGreaterThan(100, count($live),
            'premise: only ' . count($live) . ' `api/admin/` paths resolved from the router, so the '
            . 'coverage figures below are against a population that was not really enumerated.');

        $this->assertGreaterThan(500, count($sources),
            'premise: only ' . count($sources) . ' test files were read, so "nothing names this '
            . 'route" would be a statement about the walk rather than about coverage.');
    }

    #[Test]
    public function test_every_admin_api_route_is_named_by_some_test_or_declared_undriven(): void
    {
        $sources = $this->testSources();
        $undeclared = [];

        foreach ($this->livePaths() as $path) {
            if ($this->driverOf($path, $sources) !== null || in_array($path, self::UNDRIVEN, true)) {
                continue;
            }

            $undeclared[] = $path;
        }

        $this->assertSame([], $undeclared, sprintf(
            "These `api/admin/` routes are named by NO file under `tests/`:\n  %s\n\n"
            . "`P04-P7-01` asks for its authorization claim to be established BEHAVIOURALLY, and a "
            . "route nothing sends a request to has no behavioural verdict at all — gated or not. "
            . "Drive it (the pattern is `AdminApiRouteBehaviouralCensus1Test`: an unpermissioned "
            . "staff member of the owning store, the owner as the positive control, and a "
            . "foreign-tenant control) or add it to UNDRIVEN with the date and the reason.",
            implode("\n  ", $undeclared)));
    }

    #[Test]
    public function test_nothing_on_the_undriven_list_is_actually_driven(): void
    {
        $sources = $this->testSources();
        $covered = [];

        foreach (self::UNDRIVEN as $path) {
            $driver = $this->driverOf($path, $sources);

            if ($driver !== null) {
                $covered[] = $path . ' (named by ' . $driver . ')';
            }
        }

        $this->assertSame([], $covered, "These paths are declared undriven and something names "
            . "them. Remove each one — the list is only honest while it shrinks:\n  "
            . implode("\n  ", $covered));
    }

    #[Test]
    public function test_nothing_on_the_undriven_list_has_stopped_being_a_route(): void
    {
        $gone = array_values(array_diff(self::UNDRIVEN, $this->livePaths()));

        $this->assertSame([], $gone, 'These paths are declared undriven and are no longer '
            . '`api/admin/` routes at all, so the list is excusing something that does not exist: '
            . implode(', ', $gone) . '. Remove them.');
    }

    /**
     * And the coverage figure itself, derived rather than typed.
     *
     * `assertSame` on both halves, so the declared list is exactly the residual: a route that stops
     * being named without being declared reddens the case above, and a stale declaration reddens
     * the two before it.
     */
    #[Test]
    public function test_the_coverage_figure_is_derived(): void
    {
        $live = $this->livePaths();
        $sources = $this->testSources();

        $named = count(array_filter($live, fn (string $p): bool => $this->driverOf($p, $sources) !== null));

        $this->assertSame(count($live) - $named, count(self::UNDRIVEN), sprintf(
            'Coverage moved: %d of %d `api/admin/` paths are named by a test, so %d are not, and '
            . 'the declared list holds %d. The two must agree exactly.',
            $named, count($live), count($live) - $named, count(self::UNDRIVEN)));
    }
}
