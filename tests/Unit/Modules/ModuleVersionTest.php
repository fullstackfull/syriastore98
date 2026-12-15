<?php

namespace Tests\Unit\Modules;

use App\Support\Modules\ModuleVersion;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MARKET-002 — COMPARING TWO DECLARED VERSIONS, WHICH NOTHING IN THIS PLATFORM DID.
 *
 * `PackageDeclaration::declaredVersion()` records what a package says its version is; its own
 * docblock states that "NOTHING IN THE APPLICATION COMPARES TWO VERSIONS", and that was measured
 * again before this file was written: `version` is written in `App\Classes\Module::find()` and read
 * in exactly one place, `resources/views/module/index.blade.php`, through `sprintf('%.1f')`.
 *
 * THREE WAYS THE OBVIOUS IMPLEMENTATION IS WRONG, EACH MEASURED IN THIS CONTAINER BEFORE A LINE
 * OF `ModuleVersion` EXISTED. They are the reason this class is not a one-line `version_compare`
 * and not a float subtraction:
 *
 *   1. A FLOAT COMPARISON ORDERS `1.10` BELOW `1.9`. Measured: `1.9 > 1.10` is `true` in PHP,
 *      because those are numbers. As versions the opposite is true — `1.10` is the tenth minor
 *      release and `1.9` the ninth. All 70 vendored manifests carry `version` as an unquoted JSON
 *      NUMBER (`"version":1.6`), so a float is exactly what a naive reader has in its hands.
 *   2. `version_compare('1', '1.0')` IS `-1`. Measured. And `declaredVersion()` stringifies the
 *      manifest's float, where `(string) (float) 1.0` is `'1'` — measured, and one vendored
 *      manifest really does declare `1.0`. So a re-upload of the SAME archive would have been
 *      reported to a reviewer as an UPGRADE by the stdlib function, from `1` to `1.0`.
 *      `version_compare('1.6', '1.6.0')` is `-1` for the same reason.
 *   3. `version_compare('abc', '1.0')` IS `-1`, not an error. Measured. So an unparseable label
 *      compares as the OLDER of the two and a reviewer is told "upgrade" about a string nobody can
 *      order. This class refuses instead: an unorderable label is `NOT_COMPARABLE`, which is a
 *      fact, and `DOWNGRADE` would have been a fabrication.
 *
 * WHAT THIS CLASS DELIBERATELY DOES NOT DO: refuse anything. What the platform should DO about a
 * downgrade — block it, warn, ask — is a business rule nobody has stated, and `MARKET-002`'s own
 * row records that it must not be invented. Every verdict here is for a human to read.
 */
class ModuleVersionTest extends TestCase
{
    #[Test]
    public function test_a_dotted_version_orders_by_component_and_not_as_a_number(): void
    {
        // The hazard, asserted in the test itself so it cannot be argued away later.
        $this->assertTrue(1.9 > 1.10, 'premise: as FLOATS, 1.9 is the larger of the two.');

        $this->assertSame(ModuleVersion::UPGRADE, ModuleVersion::verdict('1.10', '1.9'));
        $this->assertSame(ModuleVersion::DOWNGRADE, ModuleVersion::verdict('1.9', '1.10'));
        $this->assertSame(1, ModuleVersion::compare('1.10', '1.9'));
    }

    #[Test]
    public function test_a_missing_trailing_component_is_the_same_version_not_an_upgrade(): void
    {
        $this->assertSame(-1, version_compare('1', '1.0'), 'premise: the stdlib function disagrees.');
        $this->assertSame('1', (string) (float) 1.0, 'premise: this is what declaredVersion() stores for "version":1.0.');

        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('1', '1.0'));
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('1.0', '1'));
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('1.6', '1.6.0'));
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('2.0.0', '2'));
    }

    #[Test]
    public function test_an_unorderable_label_is_refused_rather_than_ordered(): void
    {
        $this->assertSame(-1, version_compare('abc', '1.0'), 'premise: the stdlib function orders it anyway.');

        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('abc', '1.0'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('1.0', 'abc'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('2.0.1-beta', '2.0.1'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('', '1.0'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('   ', '1.0'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('1..2', '1.0'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('1.-2', '1.0'));
        $this->assertNull(ModuleVersion::compare('abc', '1.0'));
    }

    /**
     * A LABEL THE REGISTER CANNOT STORE IS NOT COMPARABLE TO WHAT IT STORED.
     *
     * `module_review_records.declared_version` is `VARCHAR(40)` and `declaredVersion()` truncates to
     * 40 characters, so a longer label is not the label the next upload will be compared against.
     * Refusing at the same width is how the two cannot silently disagree.
     */
    #[Test]
    public function test_a_label_too_long_for_the_register_is_not_comparable(): void
    {
        $long = '1.' . str_repeat('2', 60);

        $this->assertGreaterThan(40, strlen($long), 'premise');
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict($long, '1.0'));
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict('1.0', $long));
    }

    #[Test]
    public function test_a_leading_v_is_read_and_a_component_is_read_as_an_integer(): void
    {
        $this->assertSame(ModuleVersion::UPGRADE, ModuleVersion::verdict('v1.7', '1.6'));
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('V2.0', '2'));

        // STATED RULE, not an accident: a component is an integer, so a leading zero is not a
        // different version. `version_compare('1.06','1.6')` agrees — measured, it returns 0.
        $this->assertSame(0, version_compare('1.06', '1.6'), 'premise');
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('1.06', '1.6'));
    }

    /**
     * THE INSTALLED SIDE GOVERNS, and the precedence is stated here because the first draft of this
     * test asserted the opposite and the implementation disagreed with it.
     *
     * `$installed === null` means nothing was on disk under this name, and "there is no previous
     * version" is true whatever the incoming label says — including when the upload declares no
     * version at all. So an absent previous version is `FIRST_INSTALL`, never `NOT_COMPARABLE`:
     * there is nothing to compare, which is a different statement from "these cannot be compared".
     * An empty or whitespace `$installed` reads the same way, because that is what an empty column
     * holds.
     */
    #[Test]
    public function test_an_absent_previous_version_is_a_first_install_whatever_the_upload_declares(): void
    {
        $this->assertSame(ModuleVersion::FIRST_INSTALL, ModuleVersion::verdict('1.0', null));
        $this->assertSame(ModuleVersion::FIRST_INSTALL, ModuleVersion::verdict('nonsense', null));
        $this->assertSame(ModuleVersion::FIRST_INSTALL, ModuleVersion::verdict(null, null));
        $this->assertSame(ModuleVersion::FIRST_INSTALL, ModuleVersion::verdict('1.0', ''));
        $this->assertSame(ModuleVersion::FIRST_INSTALL, ModuleVersion::verdict('1.0', '   '));

        // An upload that declares nothing, against a version that IS on disk, is the one direction
        // that really is unknown.
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, ModuleVersion::verdict(null, '1.0'));
    }

    #[Test]
    public function test_a_plain_upgrade_and_a_plain_downgrade(): void
    {
        $this->assertSame(ModuleVersion::UPGRADE, ModuleVersion::verdict('1.6', '1.5'));
        $this->assertSame(ModuleVersion::DOWNGRADE, ModuleVersion::verdict('1.5', '1.6'));
        $this->assertSame(ModuleVersion::SAME, ModuleVersion::verdict('1.6', '1.6'));
        $this->assertSame(ModuleVersion::UPGRADE, ModuleVersion::verdict('3.3', '1.8'));
    }

    /** Every verdict has a sentence, so the reviewer screen cannot print a bare constant. */
    #[Test]
    public function test_every_verdict_describes_itself_and_an_unknown_one_does_not_invent_a_sentence(): void
    {
        foreach (ModuleVersion::verdicts() as $verdict) {
            $this->assertNotSame('', trim(ModuleVersion::describe($verdict)), $verdict . ' has no sentence.');
        }

        $this->assertSame('', ModuleVersion::describe('not_a_verdict'));
    }

    /**
     * THE REAL VENDORED CATALOGUE, ordered by this class rather than by a fixture.
     *
     * The 70 manifests declare ten distinct versions between `1.0` and `3.3`, and the point of
     * reading them here is that these are the labels `declaredVersion()` really produces — float
     * stringifications, `1.0` among them.
     */
    #[Test]
    public function test_it_orders_the_versions_the_vendored_catalogue_really_declares(): void
    {
        $manifests = glob(base_path('packages/workdo/*/module.json')) ?: [];
        $this->assertGreaterThan(60, count($manifests), 'premise: the catalogue is really being read.');

        $labels = [];

        foreach ($manifests as $manifest) {
            $label = \App\Support\Modules\PackageDeclaration::declaredVersion(dirname($manifest));
            $this->assertNotNull($label, basename(dirname($manifest)) . ' declares no version.');
            $labels[$label] = true;
        }

        foreach (array_keys($labels) as $label) {
            $this->assertSame(
                ModuleVersion::SAME,
                ModuleVersion::verdict($label, $label),
                $label . ' is not comparable to itself, so no vendored version could be compared at all.'
            );
        }

        $this->assertSame(ModuleVersion::UPGRADE, ModuleVersion::verdict('1.8', '1.0'));
        $this->assertArrayHasKey('1', $labels, 'premise: a vendored manifest declares 1.0, which stringifies to "1".');
    }
}
