<?php

namespace Tests\Unit\Navigation;

use PHPUnit\Framework\TestCase;

/**
 * `MKT-001`(f) — EVERY TOP-LEVEL SIDEBAR ENTRY THE HOST REGISTERS IS DRAWN IN A ZONE IT CHOSE.
 * =================================================================================================
 *
 * `config/merchant-navigation.php` groups the sidebar by the merchant's JOB (P2-01-11, Phase 02).
 * Its own docblock says an unmapped name falls into the `other` zone — *"More"* — and *"still
 * renders", which is the right failure mode and is NOT the same as being placed: a capability in
 * "More" is drawn below Administration, away from the work it belongs to.
 *
 * THE CONFIG WAS WRITTEN AGAINST THE ENTRIES THAT EXISTED AND NOTHING TOLD IT WHEN MORE ARRIVED.
 * Measured 2026-12-02: `App\Listeners\CompanyMenuListener` registers **23** top-level entries and
 * the zone map named **21**. The two it did not name are `customer_segments` (`MKT-004`) and
 * `recovery_queue` (`MKT-007`) — both Phase 05 marketing capabilities, both shipped, both drawn
 * under "More". That is `MKT-001`(f) in the traceability matrix: *"two Phase 05 marketing
 * capabilities are outside the section … absent from `config/merchant-navigation.php`'s `grow`
 * items"*.
 *
 * IT IS A CROSS-PHASE GAP AND THAT IS WHY NOBODY SAW IT. The zone map is Phase 02's, the two
 * capabilities are Phase 05's, and each phase's own tests pass: the capabilities are routed,
 * permissioned and tested, and the zone renderer is tested against a registry of its own
 * (`MenuTreeParityTest` deliberately uses unmapped names, so its fixture is the *"both items land
 * in one zone: More"* case). Nothing compared the registry with the map.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS READS THE SOURCE RATHER THAN BOOTING THE MENU
 * -------------------------------------------------------------------------------------------------
 *
 * `Menu::add()` applies the module-entitlement and Laratrust checks, and `module_is_active()`
 * resolves its principal from `Auth::check()` first — so from a test body with nobody signed in it
 * answers false while the module row reads true (CLAUDE.md §1). A booted menu would therefore be
 * SHORTER than the registry for reasons that have nothing to do with this property, and a shorter
 * registry makes this assertion weaker rather than stronger. The registry is read from the
 * listener's own `add([...])` calls with comments stripped, and the reachability case below fails
 * if that parse stops finding entries.
 *
 * WHAT IS READ: `app/Listeners/CompanyMenuListener.php` only. The 70 vendored modules each
 * register their own entry from their own listener, and the config's docblock already states the
 * rule for those — anything the map does not claim renders in `other`. Holding a vendored module
 * to a zone this repository chose would be a decision about somebody else's menu, and the module
 * is not editable here.
 */
class MenuZoneCoverageTest extends TestCase
{
    /**
     * TOP-LEVEL ENTRIES DELIBERATELY LEFT TO THE "More" ZONE.
     *
     * Empty, and that is a statement rather than an omission: every one of the 23 is placed. An
     * entry added here needs a reason beside it, because "it is in More" and "nobody mapped it"
     * look identical to a merchant.
     *
     * @var array<string, string>
     */
    private const DELIBERATELY_UNZONED = [];

    /** A floor, not an exact count: a new capability is ordinary work, a parse that stops is not. */
    private const AT_LEAST_THIS_MANY_TOP_LEVEL_ENTRIES = 20;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The top-level names the host listener registers, read from its `add([...])` calls.
     *
     * COMMENTS ARE STRIPPED WITH PHP'S OWN TOKENIZER. This file's registry is the SUBJECT of the
     * assertion, so a docblock quoting `'name' => 'something'` — and that listener's docblocks
     * quote exactly that shape while explaining each entry — would invent a registration and this
     * test would report a zone gap that does not exist.
     *
     * @return list<string>
     */
    private function registeredTopLevelNames(): array
    {
        $source = (string) file_get_contents($this->root().'/app/Listeners/CompanyMenuListener.php');

        $stripped = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $stripped .= is_array($token) ? $token[1] : $token;
        }

        preg_match_all('/add\(\s*\[(.*?)\]\s*\)\s*;/s', $stripped, $blocks);

        $names = [];

        foreach ($blocks[1] as $block) {
            if (preg_match('/\'parent\'\s*=>\s*null/', $block) !== 1) {
                continue;
            }

            if (preg_match('/\'name\'\s*=>\s*\'([^\']*)\'/', $block, $m) === 1 && $m[1] !== '') {
                $names[$m[1]] = true;
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /** Every name the zone map places, `ungrouped` included. @return array<string, string> */
    private function mappedNames(): array
    {
        $config = require $this->root().'/config/merchant-navigation.php';

        $mapped = [];

        foreach ($config['ungrouped'] ?? [] as $name) {
            $mapped[$name] = 'ungrouped';
        }

        foreach ($config['zones'] ?? [] as $zone => $definition) {
            foreach ($definition['items'] ?? [] as $name) {
                $mapped[$name] = $zone;
            }
        }

        return $mapped;
    }

    public function test_the_registry_is_really_being_read(): void
    {
        $registered = $this->registeredTopLevelNames();

        $this->assertGreaterThanOrEqual(self::AT_LEAST_THIS_MANY_TOP_LEVEL_ENTRIES, count($registered),
            'the parse found almost no top-level entries, so it has stopped reading the listener '
            .'and every assertion below would be vacuous');

        // Two anchors: the oldest entry and one of the two this test was written for.
        $this->assertContains('orders', $registered, 'premise: a long-standing entry is read');
        $this->assertContains('customer_segments', $registered,
            'premise: a Phase 05 capability is read — `MKT-004`, registered at order 181');

        $this->assertNotEmpty($this->mappedNames(), 'premise: the zone map was loaded');
    }

    public function test_every_registered_top_level_entry_is_placed_in_a_zone(): void
    {
        $mapped = $this->mappedNames();

        $unplaced = [];

        foreach ($this->registeredTopLevelNames() as $name) {
            if (isset($mapped[$name]) || array_key_exists($name, self::DELIBERATELY_UNZONED)) {
                continue;
            }

            $unplaced[] = $name;
        }

        $this->assertSame([], $unplaced,
            "These top-level sidebar entries are registered by the host and named by no zone, so "
            ."they are drawn under \"More\", below Administration, away from the work they belong "
            ."to:\n  - ".implode("\n  - ", $unplaced)
            ."\n\nIt is not a missing feature and no error is raised — the config's own docblock "
            .'says an unmapped name still renders. Place each one in the zone whose job it is, or '
            .'declare it in DELIBERATELY_UNZONED with the reason.');
    }

    /**
     * THE OTHER DIRECTION. A name in the map that nothing registers is a typo or a removed entry,
     * and it is silent: the map simply never matches, and the real item (if any) lands in "More".
     */
    public function test_the_zone_map_names_nothing_that_is_not_registered(): void
    {
        $registered = $this->registeredTopLevelNames();

        /*
         * `support_ticket.index` IS REGISTERED UNDER THAT NAME and is included here rather than
         * exempted: the listener really does register the dotted route name as the entry's name.
         * Vendored modules' own entries are not in the registry this test reads, so a map naming
         * one would fail here — which is why the map is expected to hold host names only.
         */
        $strays = array_values(array_diff(array_keys($this->mappedNames()), $registered));

        $this->assertSame([], $strays,
            "The zone map names entries the host listener does not register:\n  - "
            .implode("\n  - ", $strays)
            ."\n\nA stray name never matches, so it places nothing and says nothing. If one of "
            .'these belongs to a vendored module, the map must not claim it — the config docblock '
            .'reserves `other` for exactly that case.');
    }

    /**
     * THE FIGURE IN THE CONFIG'S OWN DOCBLOCK IS CHECKED, because that sentence is how a reader
     * decides whether the map is complete — and it was wrong by two for as long as the two Phase 05
     * capabilities existed. CLAUDE.md: a duplicated figure is only safe if something checks it.
     */
    public function test_the_config_states_how_many_entries_it_covers(): void
    {
        $docblock = (string) file_get_contents($this->root().'/config/merchant-navigation.php');
        $count = count($this->registeredTopLevelNames());

        $this->assertStringContainsString('the '.$count.' that', $docblock,
            'The config says it covers a different number of entries than the listener registers. '
            .'That sentence is a reader\'s only clue that the map might be incomplete, so it is '
            .'asserted rather than trusted.');
    }
}
