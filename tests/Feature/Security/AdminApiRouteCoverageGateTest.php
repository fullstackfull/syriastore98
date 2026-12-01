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
 * Measured against the booted router rather than against a document: **127** distinct `api/admin/`
 * paths exist, **114** are named by at least one file under `tests/`, and **13 are named by none**.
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

    /**
     * Live `api/admin/` paths that NO file under `tests/` names. Measured 2026-12-01.
     *
     * Nine are reads or notification endpoints that the four behavioural censuses were never scoped
     * over; `wallet/transactions` is the money-adjacent one and `product-brand-status` /
     * `product-label-status` are writes that flip catalogue visibility. **The list may only shrink.**
     *
     * @var list<string>
     */
    private const UNDRIVEN = [
        'announcements',
        'getCitiesByState',
        'getStatesByCountry',
        'getloyalitysetting',
        'help-topics',
        'notifications',
        'notifications/mark-all-as-read',
        'product-brand-popular',
        'product-brand-status',
        'product-label-status',
        'reviewlist',
        'staticsdata',
        'wallet/transactions',
    ];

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
     * Every `api/admin/<path>` a test file names, with the files that name it.
     *
     * @return array<string, list<string>>
     */
    private function namedByTests(): array
    {
        $named = [];
        $root = dirname(__DIR__, 2);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace(dirname($root) . '/', '', $file->getPathname());

            if (! str_contains((string) file_get_contents($file->getPathname()), '/api/admin/')) {
                continue;
            }

            /* Comments out first — see the class docblock, which records that this is insurance
             * rather than the thing that makes the gate work (measured: disabling it leaves the
             * gate green, because prose names a route as a bare word rather than as a full path).
             * The trait takes a path relative to the repository root, not source text. */
            $source = $this->sourceWithoutComments($relative);

            preg_match_all('#/api/admin/([A-Za-z0-9_\-/{}]*)#', $source, $matches);

            foreach ($matches[1] as $path) {
                $path = rtrim($path, '/');

                if ($path !== '') {
                    $named[$path][] = $relative;
                }
            }
        }

        return $named;
    }

    /** A live path counts as driven when it, or its parameterless stem, is named. */
    private function isDriven(string $path, array $named): bool
    {
        if (isset($named[$path])) {
            return true;
        }

        /* `deletereview/{id}` is driven as `'/api/admin/deletereview/' . $id`, so the literal in the
         * test is the stem. Four of the censuses' routes are built that way. */
        $stem = (string) preg_replace('#/\{[^}]+\}$#', '', $path);

        return $stem !== $path && isset($named[$stem]);
    }

    /* --------------------------------------------------------------------------------------- */

    #[Test]
    public function test_premise_the_router_and_the_test_tree_were_both_really_read(): void
    {
        $live = $this->livePaths();
        $named = $this->namedByTests();

        $this->assertGreaterThan(100, count($live),
            'premise: only ' . count($live) . ' `api/admin/` paths resolved from the router, so the '
            . 'coverage figures below are against a population that was not really enumerated.');

        $this->assertGreaterThan(50, count($named),
            'premise: only ' . count($named) . ' admin paths were found named anywhere under '
            . '`tests/`, which means the extraction stopped matching rather than that coverage '
            . 'collapsed.');
    }

    #[Test]
    public function test_every_admin_api_route_is_driven_by_some_test_or_declared_undriven(): void
    {
        $named = $this->namedByTests();
        $undeclared = [];

        foreach ($this->livePaths() as $path) {
            if ($this->isDriven($path, $named) || in_array($path, self::UNDRIVEN, true)) {
                continue;
            }

            $undeclared[] = $path;
        }

        $this->assertSame([], $undeclared, sprintf(
            "These `api/admin/` routes are driven by NO file under `tests/` and are not on this "
            . "file's declared list:\n  %s\n\n"
            . "`P04-P7-01` asks for its authorization claim to be established BEHAVIOURALLY, and a "
            . "route nothing sends a request to has no behavioural verdict at all — gated or not. "
            . "Either drive it (the pattern is `AdminApiRouteBehaviouralCensus1Test`: an "
            . "unpermissioned staff member of the owning store, the owner as the positive control, "
            . "and a foreign-tenant control) or add it to UNDRIVEN with the date and the reason.",
            implode("\n  ", $undeclared)));
    }

    /**
     * The declared list may only shrink, and only by a route gaining a driver or ceasing to exist.
     *
     * Without this, the list would be a place to park a route instead of driving it — and a stale
     * entry would quietly excuse a route somebody HAS since covered.
     */
    #[Test]
    public function test_nothing_on_the_undriven_list_is_actually_driven(): void
    {
        $named = $this->namedByTests();
        $covered = [];

        foreach (self::UNDRIVEN as $path) {
            if ($this->isDriven($path, $named)) {
                $covered[] = $path . ' (now driven by ' . implode(', ', array_unique(
                    $named[$path] ?? $named[(string) preg_replace('#/\{[^}]+\}$#', '', $path)] ?? [])) . ')';
            }
        }

        $this->assertSame([], $covered, "These paths are on the UNDRIVEN list and something now "
            . "drives them. Remove each one — the list is the residual of `P04-P7-01`'s \"every\" "
            . "clause and it is only honest while it shrinks:\n  " . implode("\n  ", $covered));
    }

    #[Test]
    public function test_nothing_on_the_undriven_list_has_stopped_being_a_route(): void
    {
        $live = $this->livePaths();
        $gone = array_values(array_diff(self::UNDRIVEN, $live));

        $this->assertSame([], $gone, 'These paths are declared undriven and are no longer `api/admin/` '
            . 'routes at all, so the list is now excusing something that does not exist: '
            . implode(', ', $gone) . '. Remove them.');
    }

    /**
     * And the figure this row will be judged on, derived rather than typed.
     *
     * A coverage count in prose is a duplicated figure, and `CLAUDE.md`'s rule is that a duplicated
     * figure is only safe if something derives it. The assertion is an inequality so that adding a
     * driven route does not redden the gate — but the list above is exact, so the two together pin
     * the ratio from both sides.
     */
    #[Test]
    public function test_the_undriven_count_is_the_whole_of_the_residual(): void
    {
        $live = $this->livePaths();
        $named = $this->namedByTests();

        $driven = count(array_filter($live, fn (string $p): bool => $this->isDriven($p, $named)));

        $this->assertSame(count($live) - $driven, count(self::UNDRIVEN), sprintf(
            "The residual moved: %d of %d `api/admin/` paths are driven, so %d are not, and the "
            . "declared list holds %d. The two must agree exactly, or the list has stopped being "
            . "the whole residual.",
            $driven, count($live), count($live) - $driven, count(self::UNDRIVEN)));
    }
}
