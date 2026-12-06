<?php

namespace Tests\Unit\Marketing;

use App\Models\Utility;
use App\Support\Marketing\MarketingSection;
use Illuminate\Support\Facades\Route;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `MKT-001` (c) — THE OVERVIEW'S CAPABILITY LIST IS HELD AGAINST THE SIDEBAR REGISTRY.
 * =================================================================================================
 *
 * `App\Support\Marketing\MarketingSection::CAPABILITIES` is a SECOND list of something already
 * declared once, in `App\Listeners\CompanyMenuListener`'s `$menu->add([...])` calls. CLAUDE.md's
 * standing rule about that: *"a duplicated figure is only safe if something checks it"* — eleven
 * docblocks carried a stale model-caching figure and nothing read any of them.
 *
 * So this reads BOTH and compares them in BOTH directions:
 *
 *   - a capability on the overview whose name the sidebar does not register fails, because the
 *     overview would then offer a tile for something a merchant cannot find anywhere else;
 *   - a route or permission that DISAGREES with the sidebar's own fails, which is the dangerous
 *     direction: `CompanyMenuListener`'s own note says naming a different permission *"would either
 *     hide the screen from people who may open it or advertise it to people who may not"*, and it
 *     was written after `P1-SEC-09`, where the menu was the ONLY place a report permission was
 *     enforced.
 *
 * THE OTHER DIRECTION IS DELIBERATELY *NOT* TOTAL, and the exemption is declared rather than
 * implied: {@see self::NOT_ON_THE_OVERVIEW}. A marketing sidebar entry may legitimately be absent
 * from the overview, and the overview's own landing tile must not list itself.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PARITY IS KEYED ON `name` AND NOT ON THE SIDEBAR PARENT
 * -------------------------------------------------------------------------------------------------
 *
 * Two of the seven capabilities are NOT children of `marketing`. `customer_segments` (`MKT-004`,
 * order 181) and `recovery_queue` (`MKT-007`, order 182) are registered at `parent => null`, as
 * siblings of `Customers`, and the listener states why: *"every parent in this file that has
 * children has `'route' => ''`, so turning `Customers` into a parent would mean taking its route
 * away and changing navigation every merchant already knows."* `MenuZoneCoverageTest`'s docblock
 * records the same two as `MKT-001`(f) — *"two Phase 05 marketing capabilities are outside the
 * section"* — which is exactly the scattering the overview exists to answer. Keying this test on the
 * parent would therefore have REFUSED the two tiles that matter most.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE SOURCE IS READ RATHER THAN THE MENU BOOTED
 * -------------------------------------------------------------------------------------------------
 *
 * Copied from `MenuZoneCoverageTest`, which measured it: `Menu::add()` applies the
 * module-entitlement and Laratrust checks, and `module_is_active()` resolves its principal from
 * `Auth::check()` first — so from a test body with nobody signed in it answers false while the
 * module row reads true (CLAUDE.md §1). A booted menu is SHORTER than the registry for reasons that
 * have nothing to do with this property, and a shorter registry makes the comparison weaker.
 *
 * COMMENTS ARE STRIPPED WITH PHP'S OWN TOKENIZER, because that listener's docblocks quote
 * `'name' => '…'` and `'permission' => '…'` while explaining each entry — the census-reads-comments
 * trap CLAUDE.md records eight times over, and this is the one file in the repository whose
 * comments most look like the data.
 */
final class MarketingSectionRegistryTest extends TestCase
{
    use StripsSourceComments;

    /**
     * SIDEBAR ENTRIES UNDER `marketing` THAT ARE NOT OVERVIEW TILES, each with its reason.
     *
     * Declared rather than filtered, so that a capability added to the sidebar and forgotten here
     * fails instead of being silently excused.
     *
     * @var array<string, string>
     */
    private const NOT_ON_THE_OVERVIEW = [
        'marketing_overview' => 'the overview itself — a tile linking to the page it is on is noise',
    ];

    /** @return array<string, array{route: string, permission: string}> */
    private function registry(): array
    {
        $stripped = $this->sourceWithoutComments('app/Listeners/CompanyMenuListener.php');

        preg_match_all('/add\(\s*\[(.*?)\]\s*\)\s*;/s', $stripped, $blocks);

        $entries = [];

        foreach ($blocks[1] as $block) {
            if (preg_match('/\'name\'\s*=>\s*\'([^\']*)\'/', $block, $name) !== 1 || $name[1] === '') {
                continue;
            }

            preg_match('/\'route\'\s*=>\s*\'([^\']*)\'/', $block, $route);
            preg_match('/\'permission\'\s*=>\s*\'([^\']*)\'/', $block, $permission);

            $entries[$name[1]] = [
                'route' => $route[1] ?? '',
                'permission' => $permission[1] ?? '',
                'parent' => preg_match('/\'parent\'\s*=>\s*\'([^\']*)\'/', $block, $parent) === 1
                    ? $parent[1]
                    : null,
            ];
        }

        return $entries;
    }

    /**
     * THE PREMISE. Without it every comparison below is satisfied by an empty parse.
     *
     * Three anchors rather than a count: one capability under `marketing`, one of the two that is
     * NOT (which is what makes the name-keyed comparison the right one), and the overview's own
     * entry, whose absence would mean `MKT-001`(c)'s sidebar half had been reverted.
     */
    public function test_the_premise_both_lists_are_really_read(): void
    {
        $registry = $this->registry();

        $this->assertGreaterThan(40, count($registry),
            'the parse of CompanyMenuListener found almost nothing, so every comparison below is '
            . 'vacuous — it is satisfied by two empty arrays');

        $this->assertArrayHasKey('coupon', $registry, 'premise: a marketing child is read');
        $this->assertArrayHasKey('customer_segments', $registry,
            'premise: one of the two capabilities registered OUTSIDE the marketing parent is read '
            . '— `MKT-001`(f). Keying this test on the parent would have dropped it.');
        $this->assertArrayHasKey('marketing_overview', $registry,
            'premise: the overview no longer has a sidebar entry, so `MKT-001`(c) has lost half of '
            . 'itself and a merchant cannot reach the page from the menu');

        // 7 -> 8 with `P05-09`'s campaign composer, 8 -> 9 with `MKT-005`'s referral programme
        // and 9 -> 10 with `MKT-005`'s loyalty rules screen, which is the third reward programme
        // and the only one of the three with a writer of its own, and 10 -> 11 with `MKT-003`'s
        // buy-x-get-y promotion, which is the first of them that changes what a shopper is CHARGED
        // rather than what they are given back.
        // report, which is exactly the "ordinary work" the message below describes: each figure
        // moved WITH a tile, a sidebar entry, a route, a controller and both translations, in one
        // change -- and each with a permission of its own, for the reason
        // `MarketingSection::CAPABILITIES`' own notes record twice.
        $this->assertCount(11, MarketingSection::CAPABILITIES,
            'the capability list changed size. That is ordinary work — update this figure WITH a '
            . 'tile and a translation, rather than letting the comparison below shrink quietly.');
    }

    /** EVERY OVERVIEW TILE IS A REAL SIDEBAR CAPABILITY, with the SAME route and the SAME permission. */
    public function test_every_tile_agrees_with_the_sidebar_registry(): void
    {
        $registry = $this->registry();

        $disagreements = [];

        foreach (MarketingSection::CAPABILITIES as $capability) {
            $name = $capability['name'];

            if (! isset($registry[$name])) {
                $disagreements[] = "[{$name}] is an overview tile that no sidebar entry registers";

                continue;
            }

            if ($registry[$name]['route'] !== $capability['route']) {
                $disagreements[] = "[{$name}] route: the overview says `{$capability['route']}`, the "
                    . "sidebar says `{$registry[$name]['route']}`";
            }

            if ($registry[$name]['permission'] !== $capability['permission']) {
                $disagreements[] = "[{$name}] permission: the overview says "
                    . "`{$capability['permission']}`, the sidebar says "
                    . "`{$registry[$name]['permission']}`";
            }
        }

        $this->assertSame([], $disagreements,
            "The overview and the sidebar disagree about the marketing section:\n  - "
            . implode("\n  - ", $disagreements)
            . "\n\nA DISAGREEING PERMISSION IS THE SERIOUS ONE. `CompanyMenuListener`'s own note: "
            . 'naming a different permission "would either hide the screen from people who may '
            . 'open it or advertise it to people who may not" — written after `P1-SEC-09`, where '
            . 'the menu was the only place a report permission was enforced.');
    }

    /** AND THE OTHER DIRECTION: a marketing child that is not a tile must be declared, not forgotten. */
    public function test_every_marketing_sidebar_child_is_either_a_tile_or_declared(): void
    {
        $tiles = array_column(MarketingSection::CAPABILITIES, 'name');

        $missing = [];

        foreach ($this->registry() as $name => $entry) {
            if ($entry['parent'] !== 'marketing') {
                continue;
            }

            if (in_array($name, $tiles, true) || array_key_exists($name, self::NOT_ON_THE_OVERVIEW)) {
                continue;
            }

            $missing[] = $name;
        }

        $this->assertSame([], $missing,
            "These capabilities are in the marketing sidebar and have no tile on the overview:\n  - "
            . implode("\n  - ", $missing)
            . "\n\nThe overview is `MKT-001`(c)'s answer to a section a merchant has to already "
            . 'know their way around, so a capability missing from it is invisible to anybody who '
            . 'starts at "Marketing". Add a tile, or declare it in NOT_ON_THE_OVERVIEW with the '
            . 'reason.');
    }

    /**
     * EVERY TILE'S ROUTE NAME RESOLVES.
     *
     * `route()` on an unregistered name throws, so a typo in the registry would be a 500 on the
     * overview for the first principal entitled to that capability — and only for them, which is
     * the shape of defect that reaches production. Asserted through `Route::has()` so the failure
     * names the capability rather than arriving as an exception from Blade.
     */
    public function test_every_tile_route_resolves(): void
    {
        foreach (MarketingSection::CAPABILITIES as $capability) {
            $this->assertTrue(Route::has($capability['route']),
                "[{$capability['name']}] names the route `{$capability['route']}`, which is "
                . 'registered nowhere. The tile would throw from the view for exactly the '
                . 'principals entitled to see it.');
        }

        $this->assertTrue(Route::has('marketing.overview'),
            'the overview route itself is gone');
        $this->assertTrue(Route::has('analytics.index'),
            'the analytics route the section links to is gone — `MKT-001`(a)');
    }

    /**
     * EVERY PERMISSION A TILE GATES ON IS SEEDED BY THE PRODUCTION MECHANISM.
     *
     * The project skill states the failure plainly: *"a permission that no row exists for can be
     * held by no role, so gating on it is a permanent 403"* — and it is silent, because a refused
     * tile looks exactly like a tile the principal is not entitled to. `Utility::addNewData()` is
     * what runs on every successful login, so its source is where the names must appear.
     */
    public function test_every_gated_permission_is_seeded(): void
    {
        $seeded = $this->sourceWithoutComments('app/Models/Utility.php');

        $names = array_column(MarketingSection::CAPABILITIES, 'permission');
        $names[] = 'Manage Marketing';

        foreach (array_unique($names) as $permission) {
            /*
             * BOTH QUOTE FORMS. `Utility.php` writes these names with DOUBLE quotes and the
             * listener with single ones, so a single-quoted needle failed here on the first run
             * against a name that is seeded seven times over — a census keyed on one spelling of
             * the thing it looks for, which is the trap CLAUDE.md records as a dangerous-spellings
             * list wearing a safe-set costume. The name itself is the fact; the quote is not.
             */
            $this->assertTrue(
                str_contains($seeded, "'" . $permission . "'")
                    || str_contains($seeded, '"' . $permission . '"'),
                "[{$permission}] is gated on by the marketing section and is seeded by nothing in "
                . 'Utility.php, so no role can hold it and every tile behind it is a permanent '
                . 'refusal that looks like an entitlement decision.'
            );
        }

        /* THE PREMISE OF THAT ASSERTION: the mechanism is the one that really runs. */
        $this->assertTrue(method_exists(Utility::class, 'addNewData'),
            'addNewData() is gone, so the file read above is no longer the seeding mechanism and '
            . 'the assertion proves nothing');
    }

    /**
     * THE TILE DATA IS COMPLETE AND TRANSLATABLE.
     *
     * The view passes `title` and `description` through `__()`, so a missing key renders the raw
     * array value — which in Arabic is an English sentence in an RTL page, the failure mode a
     * language smoke test reads straight past.
     */
    public function test_every_tile_carries_the_keys_the_view_renders(): void
    {
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertIsArray($arabic, 'resources/lang/ar.json did not parse');

        foreach (MarketingSection::CAPABILITIES as $capability) {
            foreach (['name', 'title', 'route', 'permission', 'icon', 'description', 'gate'] as $key) {
                $this->assertArrayHasKey($key, $capability,
                    "a capability is missing [{$key}], which the overview view reads directly");
                $this->assertNotSame('', trim((string) $capability[$key]), "[{$key}] is empty");
            }

            foreach (['title', 'description'] as $key) {
                $this->assertArrayHasKey($capability[$key], $arabic,
                    "[{$capability['name']}] {$key} — \"{$capability[$key]}\" has no Arabic "
                    . 'translation, so the tile renders an English sentence inside an RTL page. '
                    . 'That is the failure an Arabic smoke test reads straight past.');
            }
        }

        foreach ([
            'Marketing',
            'Everything that brings shoppers back. Only the tools you can open are listed.',
            'No marketing tools are available to you',
            'Your role does not include any of the marketing capabilities. Ask the store owner to grant the ones you need.',
        ] as $string) {
            $this->assertArrayHasKey($string, $arabic,
                "the overview renders \"{$string}\" and it has no Arabic translation");
        }
    }

    /**
     * THE GATE KEY IS DECLARED FOR EVERY TILE AND NAMES THE ASYMMETRY HONESTLY.
     *
     * `MarketingSection`'s docblock states that two tiles ask a NARROWER question than their
     * destination answers, and that the error direction of that choice — a hidden tile, never a
     * link to a refusal — is the whole argument for it. That claim is only worth anything if the
     * two are still the two: a tile silently re-labelled `screen_access` would make the docblock
     * describe a codebase that no longer exists.
     */
    public function test_the_declared_gate_asymmetry_is_still_the_two_it_names(): void
    {
        $subset = [];
        $shared = [];

        foreach (MarketingSection::CAPABILITIES as $capability) {
            $this->assertContains($capability['gate'], ['screen_access', 'screen_access_subset'],
                "[{$capability['name']}] declares an unknown gate `{$capability['gate']}`");

            if ($capability['gate'] === 'screen_access_subset') {
                $subset[] = $capability['name'];
            } else {
                $shared[] = $capability['name'];
            }
        }

        sort($subset);

        $this->assertSame(['customer_segments', 'recovery_queue'], $subset,
            'The set of tiles asking the NARROWER question changed. `MarketingSection`\'s docblock '
            . 'argues the choice is safe because its only possible error is a HIDDEN TILE — and '
            . 'that argument rests on which two destinations have a wider predicate of their own '
            . '(`CustomerSegmentController::permits()` and `RecoveryQueueController::permits()`, '
            . 'both operator OR tenant owner OR permission). Re-read both before changing this.');

        // 5 -> 6 with `P05-09`'s campaign composer and 6 -> 7 with `MKT-005`'s referral programme
        // and 7 -> 8 with `MKT-005`'s loyalty rules screen and 8 -> 9 with `MKT-003`'s promotion
        // report, both of whose destinations (`MarketingCampaignController::resolveStore()` and
        // `ReferralProgrammeController::resolveStore()`) literally call
        // `MarketingScreenAccess::refusal()`. The ASYMMETRY this test exists to pin is unchanged:
        // it is still the same TWO tiles that ask a narrower question than their destination, which
        // the assertion above holds by name. This count is the other side of the same set.
        $this->assertCount(9, $shared,
            'nine tiles call the destinations\' own shared predicate; that count moved');
    }

    /**
     * THE TWO NARROWER GATES' DESTINATIONS REALLY DO HAVE A WIDER PREDICATE OF THEIR OWN.
     *
     * This is the premise the asymmetry argument rests on, and it is in two other files. If either
     * controller were refactored onto `MarketingScreenAccess`, the asymmetry would be gone and the
     * docblock above would be describing a distinction that no longer exists — harmless, but a
     * reader would waste their time on it. If instead one grew NARROWER than this tile's gate, the
     * error direction would INVERT and the overview would start showing links to refusals, which is
     * the thing the whole design avoids.
     */
    public function test_the_premise_of_the_asymmetry_the_two_destinations_admit_the_tenant_owner(): void
    {
        foreach ([
            'app/Http/Controllers/CustomerSegmentController.php',
            'app/Http/Controllers/RecoveryQueueController.php',
        ] as $controller) {
            $source = $this->sourceWithoutComments($controller);

            $this->assertStringContainsString('creatorId()', $source,
                "[{$controller}] no longer consults `creatorId()`, so its own predicate may no "
                . 'longer admit the tenant owner. `MarketingSection`\'s `screen_access_subset` gate '
                . 'is argued to be SAFE because it is a SUBSET of what this controller admits — if '
                . 'this controller got narrower, that gate now shows a link to a refusal, which '
                . 'inverts the error direction the whole design rests on.');
        }
    }
}
