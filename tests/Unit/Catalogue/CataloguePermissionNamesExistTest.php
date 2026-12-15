<?php

namespace Tests\Unit\Catalogue;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * PRD-003 / PRD-006 — EVERY PERMISSION THESE TWO CONTROLLERS GATE ON IS A PERMISSION THAT EXISTS.
 * =================================================================================================
 *
 * THE DEFECT THIS WAS WRITTEN FOR, MEASURED IN THIS SLICE'S OWN CODE. Both controllers' `index`
 * gated on `'Manage Product'`. The permission vocabulary — the two arrays in
 * `Utility::addNewData()` that every installation's `permissions` table is built from — contains
 * `'Manage Products'` and has no `'Manage Product'` at all. `isAbleTo()` resolves a name against
 * rows that exist, so the gate answered FALSE for every merchant in the product and both new
 * screens refused everybody with "Permission denied." They were unreachable on arrival.
 *
 * WHY NEITHER SCREEN TEST COULD SEE IT, which is the whole reason this file exists.
 * `SecurityTestCase::grantPermission()` does `Permission::firstOrCreate(['name' => $permission])`
 * — it CREATES the row for whatever name it is handed. So a test that grants `'Manage Product'`
 * and then asserts the screen renders passes against a misspelling, in both directions: the
 * refusal cases refuse for the right reason and the admitted cases are admitted. Ten green cases
 * per screen, and a feature no merchant could open. CLAUDE.md's §3 names this class — "a test that
 * passes for the wrong reason" — and the fixture is the thing that makes it invisible: it does not
 * read the product's vocabulary, it writes one.
 *
 * WHAT FAILS IT. A gate on a name the product does not define. The remedy is to correct the NAME,
 * never to add the name to `Utility` — that array is the vendored platform's permission set, and
 * inventing a permission for a merchant screen would mean no existing role carries it either.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS THE VOCABULARY, NOT A LIST OF MISSPELLINGS
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: "when a census hunts for something dangerous, enumerate the SAFE set instead" — a
 * list of dangerous spellings is always short by the one nobody thought of, and the one nobody
 * thought of here was the singular of a plural. So this reads the vocabulary and treats every gate
 * string as a member or a failure. There is no spelling to be short by.
 *
 * BOTH ARRAYS ARE READ. `$arrPermissions` is the platform set and `$companyNewPermission` is the
 * merchant set; they overlap but are not equal, and a name defined in only one is still a real
 * permission. Reading one would refuse a correct gate.
 *
 * AND THE GATES ARE FOUND BY READING THE CONTROLLERS, not by listing them here, so a handler added
 * later is covered without an edit — the same reason `CatalogueStringsAreTranslatedTest` calls the
 * vocabularies instead of grepping for their shape. Comments are stripped from both sides: this
 * slice's controllers quote permission names in their docblocks while explaining the gate, which is
 * the census-reads-comments trap CLAUDE.md records eight instances of.
 */
class CataloguePermissionNamesExistTest extends TestCase
{
    use StripsSourceComments;

    private const CONTROLLERS = [
        'app/Http/Controllers/ProductCollectionController.php',
        'app/Http/Controllers/ProductCustomisationController.php',
    ];

    /**
     * THE VIEWS NAME PERMISSIONS TOO, and a misspelling there fails in the OTHER direction.
     *
     * `@permission('Edit Products')` is Laratrust's own directive
     * (`LaratrustServiceProvider::boot()`), so it resolves through `isAbleTo()` exactly as the
     * handler does. A name the product does not define therefore hides the control FOREVER, for
     * every merchant, with no error -- and a render test asserting the page is HTTP 200 sees a
     * perfectly valid page with one button missing. That is quieter than the handler defect this
     * class was written for, where at least the merchant gets a refusal they can report.
     *
     * Checked here rather than in a view test because the question is about a NAME, and the
     * vocabulary is the same one the handlers are judged against.
     */
    private const VIEWS = [
        'resources/views/product_collection/index.blade.php',
        'resources/views/product_collection/create.blade.php',
        'resources/views/product_collection/edit.blade.php',
        'resources/views/product_collection/_form.blade.php',
        'resources/views/product_customisation/index.blade.php',
    ];

    /** The file the product's permission rows are seeded from. */
    private const VOCABULARY = 'app/Models/Utility.php';

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    /**
     * Every permission name the product defines.
     *
     * @return array<string, true>
     */
    private function vocabulary(): array
    {
        $clean = $this->sourceWithoutComments(self::VOCABULARY);

        $names = [];

        foreach (['arrPermissions', 'companyNewPermission'] as $variable) {
            if (preg_match('/\$' . $variable . '\s*=\s*\[(.*?)\];/s', $clean, $block) !== 1) {
                continue;
            }

            preg_match_all('/"([^"]+)"|\'([^\']+)\'/', $block[1], $hits);

            foreach (array_merge($hits[1], $hits[2]) as $name) {
                if (trim($name) !== '') {
                    $names[trim($name)] = true;
                }
            }
        }

        return $names;
    }

    /**
     * Every permission name these controllers gate on.
     *
     * `refuseUnless('X')` is this slice's own shape and `isAbleTo('X')` is the codebase's, so both
     * are read: a handler that stops using the helper is still covered.
     *
     * @return list<string>
     */
    private function gates(): array
    {
        $found = [];

        foreach (self::CONTROLLERS as $relative) {
            $clean = $this->sourceWithoutComments($relative);

            preg_match_all(
                '/(?:refuseUnless|isAbleTo)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
                $clean,
                $matches
            );

            foreach ($matches[1] as $name) {
                $found[str_replace("\\'", "'", $name)] = true;
            }
        }

        foreach (self::VIEWS as $relative) {
            // A Blade comment is not a PHP token, so `token_get_all()` would leave it inside the
            // template's inline HTML -- these views' comments quote permission names while
            // explaining the gate beside them.
            $clean = preg_replace(
                '/\{\{--.*?--\}\}/s',
                '',
                (string) file_get_contents($this->path($relative))
            );

            preg_match_all(
                '/@(?:permission|ability)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/',
                (string) $clean,
                $matches
            );

            foreach ($matches[1] as $name) {
                $found[str_replace("\\'", "'", $name)] = true;
            }
        }

        $names = array_keys($found);
        sort($names);

        return $names;
    }

    /**
     * THE PREMISE, in both directions, because each half can go dark on its own.
     *
     * A vocabulary that read empty would make the assertion below a walk over nothing, and a gate
     * walk that matched nothing would do the same. Both are checked against a known member.
     */
    public function test_the_census_reads_both_sides(): void
    {
        $vocabulary = $this->vocabulary();

        $this->assertGreaterThan(
            150,
            count($vocabulary),
            'the permission vocabulary read almost nothing, so the assertion below is vacuous'
        );

        $this->assertArrayHasKey(
            'Manage Products',
            $vocabulary,
            'the vocabulary walk no longer finds a name the product certainly defines'
        );

        $this->assertArrayNotHasKey(
            'Manage Product',
            $vocabulary,
            'the singular has been ADDED to the vocabulary. That is the wrong remedy: a permission '
            . 'invented for one screen is carried by no existing role, so the gate still refuses '
            . 'every merchant. Correct the gate name instead.'
        );

        $gates = $this->gates();

        $this->assertGreaterThan(
            1,
            count($gates),
            'the gate walk found almost nothing. If the controllers stopped using `refuseUnless()` '
            . "and `isAbleTo()`, this census is blind:\n  " . implode("\n  ", $gates)
        );

        // One from each half, so neither can go dark unnoticed: `Manage Products` is only ever
        // written in a controller and `Delete Products` only ever in a view.
        $this->assertContains('Manage Products', $gates, 'the controller half of the walk');
        $this->assertContains('Delete Products', $gates, 'the Blade `@permission` half of the walk');
    }

    public function test_every_gate_these_screens_use_names_a_permission_that_exists(): void
    {
        $vocabulary = $this->vocabulary();

        $unknown = [];

        foreach ($this->gates() as $name) {
            if (! array_key_exists($name, $vocabulary)) {
                $unknown[] = $name;
            }
        }

        $this->assertSame(
            [],
            $unknown,
            "These permission names are gated on and defined nowhere, so `isAbleTo()` answers\n"
            . "false for EVERY principal and the screen behind each one refuses everybody with\n"
            . "\"Permission denied.\" The screen tests cannot see it: their fixture creates whatever\n"
            . "name it is handed. Correct the name against " . self::VOCABULARY . "'s arrays:\n  "
            . implode("\n  ", $unknown)
        );
    }
}
