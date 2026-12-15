<?php

namespace Tests\Unit\Iam;

use App\Support\Iam\OperatorCapabilities;
use App\Support\Iam\OperatorCapabilityMap;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * `IAM-001` — the operator capability VOCABULARY, which is the half a Feature test cannot see.
 * =================================================================================================
 *
 * `OperatorCapabilityDelegationTest` drives the gate, the writer and the five handlers. None of
 * that notices a capability with no Arabic label, a template naming a capability that cannot be
 * granted, or a capability no screen requires — each of which is a product defect that renders at
 * HTTP 200.
 *
 * THE QUIETEST OF THEM, AND THE REASON THIS FILE EXISTS. `__()` RETURNS THE KEY when a line is
 * missing. So a capability with no entry in `resources/lang/ar/iam.php` renders the literal string
 * `iam.capability.platform.analytics` on the delegation screen, in the operator's own language,
 * with no error, no log line and no failing test anywhere — and the screen on which it renders is
 * the one where somebody decides what a support assistant may see. A checkbox whose label is a
 * machine name is a checkbox nobody can tick responsibly.
 *
 * AND THE NESTING IS NOT A STYLE CHOICE, which is why the assertion goes through `__()` rather
 * than reading the arrays. Laravel splits a key into group and item and then `Arr::get()`s the
 * item, so `iam.capability.platform.analytics` reads `['capability']['platform']['analytics']` out
 * of the file. A flat `'platform.analytics' => '…'` entry is present in the file, absent to the
 * translator, and invisible to any test that looks at the array instead of resolving the key.
 */
final class OperatorCapabilityVocabularyTest extends TestCase
{
    /* -------------------------------------------------------------------------------------- */
    /*  THE SET ITSELF                                                                         */
    /* -------------------------------------------------------------------------------------- */

    /**
     * `PLATFORM_STAFF` IS IN `ALL` AND NOT IN `GRANTABLE`.
     *
     * The first of the three independent refusals that stop the delegation screen being a
     * self-escalation. It is in `ALL` because the gate must be able to REQUIRE it of a route, and
     * out of `GRANTABLE` because no form may offer it — two different questions that one list
     * cannot answer, which is why there are two.
     */
    #[Test]
    public function test_managing_operator_staff_is_a_capability_that_cannot_be_granted(): void
    {
        $this->assertTrue(OperatorCapabilities::exists(OperatorCapabilities::PLATFORM_STAFF));
        $this->assertFalse(OperatorCapabilities::isGrantable(OperatorCapabilities::PLATFORM_STAFF));

        $this->assertNotContains(OperatorCapabilities::PLATFORM_STAFF, OperatorCapabilities::GRANTABLE,
            'the staff capability is offered on the delegation form, so a scoped operator can be '
            . 'given the power to widen their own access.');

        /* AND THE SETS DIFFER BY EXACTLY THAT ONE. Without this, a `GRANTABLE` that had quietly
           lost half the vocabulary would also satisfy the assertion above. */
        $this->assertSame(
            [OperatorCapabilities::PLATFORM_STAFF],
            array_values(array_diff(OperatorCapabilities::ALL, OperatorCapabilities::GRANTABLE)),
            'exactly one capability is non-grantable; if that is no longer true, the reason belongs '
            . 'in `OperatorCapabilities` beside the constant and in this assertion.'
        );
    }

    /** Every name is unique, and every one is namespaced `platform.` so a tenant permission cannot collide. */
    #[Test]
    public function test_every_capability_is_unique_and_namespaced(): void
    {
        $this->assertSame(
            OperatorCapabilities::ALL,
            array_values(array_unique(OperatorCapabilities::ALL)),
            'a capability is listed twice.'
        );

        foreach (OperatorCapabilities::ALL as $capability) {
            $this->assertStringStartsWith('platform.', $capability,
                $capability.' is not in the `platform.` namespace, so a Laratrust permission a '
                . 'merchant creates could carry the same name.');
        }
    }

    /**
     * SANITISING ORDERS ITS ANSWER, so two operators ticking the same boxes store identical JSON.
     *
     * Not cosmetic: the audit trail compares the stored sets to say what a change CHANGED, and two
     * byte-different encodings of the same set would read as a change that did not happen.
     */
    #[Test]
    public function test_sanitising_drops_what_cannot_be_granted_and_orders_what_can(): void
    {
        $sanitised = OperatorCapabilities::sanitise([
            OperatorCapabilities::PLATFORM_CONFIGURATION,
            'platform.not_a_capability',
            OperatorCapabilities::PLATFORM_STAFF,
            OperatorCapabilities::PLATFORM_ANALYTICS,
            OperatorCapabilities::PLATFORM_ANALYTICS,
            '',
        ]);

        $this->assertSame(
            [OperatorCapabilities::PLATFORM_ANALYTICS, OperatorCapabilities::PLATFORM_CONFIGURATION],
            $sanitised,
            'sanitising kept something it should have dropped, lost something it should have kept, '
            . 'or answered in the order it was asked rather than in `GRANTABLE` order.'
        );

        /* THE ORDER IS `GRANTABLE`'s AND NOT THE CALLER'S, asserted by asking the other way round. */
        $this->assertSame(
            $sanitised,
            OperatorCapabilities::sanitise([
                OperatorCapabilities::PLATFORM_ANALYTICS,
                OperatorCapabilities::PLATFORM_CONFIGURATION,
            ]),
            'the same set submitted in a different order sanitises to different JSON, so an audit '
            . 'row would report a change that nobody made.'
        );
    }

    /** A role template only ticks boxes, so every member must be a box that exists. */
    #[Test]
    public function test_every_role_template_names_only_grantable_capabilities(): void
    {
        $this->assertNotSame([], OperatorCapabilities::TEMPLATES, 'there are no templates to check.');

        foreach (OperatorCapabilities::TEMPLATES as $template => $capabilities) {
            $this->assertNotSame([], $capabilities, $template.' is an empty template.');

            foreach ($capabilities as $capability) {
                $this->assertTrue(OperatorCapabilities::isGrantable($capability),
                    $template.' names '.$capability.', which cannot be granted — so the button '
                    . 'silently ticks fewer boxes than its label promises.');
            }

            $this->assertSame($capabilities, OperatorCapabilities::sanitise($capabilities),
                $template.' is written in an order the writer would re-order, so the screen and the '
                . 'stored row would disagree about what the template is.');
        }
    }

    /* -------------------------------------------------------------------------------------- */
    /*  THE WORDS                                                                              */
    /* -------------------------------------------------------------------------------------- */

    /**
     * EVERY CAPABILITY HAS A REAL LABEL AND A REAL DESCRIPTION IN BOTH LOCALES.
     *
     * Resolved through `__()` with an explicit locale, which is the only check that sees Laravel's
     * dot-splitting. The assertion is that the answer is NOT THE KEY — the single symptom of a
     * missing line, and the one a human reader of the file cannot produce by eye across 13 names,
     * 2 kinds of text and 2 languages (52 lines).
     */
    #[Test]
    public function test_every_capability_reads_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (OperatorCapabilities::ALL as $capability) {
                foreach ([
                    'label' => OperatorCapabilities::labelKey($capability),
                    'description' => OperatorCapabilities::descriptionKey($capability),
                ] as $kind => $key) {
                    $text = __($key, [], $locale);

                    $this->assertIsString($text,
                        $locale.' '.$kind.' for '.$capability.' resolved to an array, which means '
                        . 'the key names a group rather than a line.');

                    $this->assertNotSame($key, $text,
                        'the '.$locale.' '.$kind.' for '.$capability.' is MISSING, so the operator '
                        . 'delegation screen renders the literal `'.$key.'` at HTTP 200 with no '
                        . 'error. Add it to `resources/lang/'.$locale.'/iam.php`.');

                    $this->assertNotSame('', trim($text),
                        'the '.$locale.' '.$kind.' for '.$capability.' is blank.');
                }
            }
        }
    }

    /** And every template name does too. */
    #[Test]
    public function test_every_role_template_reads_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (array_keys(OperatorCapabilities::TEMPLATES) as $template) {
                $key = OperatorCapabilities::templateLabelKey($template);
                $text = __($key, [], $locale);

                $this->assertIsString($text, $locale.' template '.$template.' resolved to an array.');
                $this->assertNotSame($key, $text,
                    'the '.$locale.' name for template '.$template.' is missing, so the button on '
                    . 'the delegation screen is labelled `'.$key.'`.');
            }
        }
    }

    /**
     * THE TWO CATALOGUES CARRY EXACTLY THE SAME KEYS.
     *
     * The case above catches a missing line in either file; this one catches the opposite — a line
     * in one file and not the other once a capability is RENAMED, which leaves orphaned Arabic
     * text that reads as coverage. Both directions, because an orphan is how a reader concludes a
     * capability is translated when the one the code asks for is not.
     */
    #[Test]
    public function test_the_two_catalogues_carry_the_same_keys(): void
    {
        $flatten = function (array $tree, string $prefix = '') use (&$flatten): array {
            $flat = [];

            foreach ($tree as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

                if (is_array($value)) {
                    $flat = array_merge($flat, $flatten($value, $path));

                    continue;
                }

                $flat[] = $path;
            }

            sort($flat);

            return $flat;
        };

        $en = $flatten(require base_path('resources/lang/en/iam.php'));
        $ar = $flatten(require base_path('resources/lang/ar/iam.php'));

        $this->assertNotSame([], $en, 'the English catalogue is empty.');

        $this->assertSame($en, $ar,
            "`resources/lang/en/iam.php` and `resources/lang/ar/iam.php` do not carry the same "
            . "keys:\n  only in en: " . implode(', ', array_diff($en, $ar))
            . "\n  only in ar: " . implode(', ', array_diff($ar, $en)));
    }

    /* -------------------------------------------------------------------------------------- */
    /*  THE VOCABULARY AND THE SURFACE AGREE                                                   */
    /* -------------------------------------------------------------------------------------- */

    /**
     * EVERY CAPABILITY IS REQUIRED BY SOMETHING, AND NOTHING REQUIRES A CAPABILITY THAT IS NOT IN
     * THE VOCABULARY.
     *
     * A capability no screen requires is a checkbox that takes nothing away — an operator ticks it,
     * believes they have narrowed somebody's access, and have not. That failure is INVISIBLE to
     * every other test in this feature, all of which start from a capability and look for a route.
     *
     * This runs without the route table, so it is a Unit case: it reads the three maps directly.
     * `OperatorCapabilityDelegationTest` asserts the other half — that each map entry names a live
     * route — because that question needs the application's routes booted.
     */
    #[Test]
    public function test_the_vocabulary_and_the_classified_surface_name_the_same_capabilities(): void
    {
        $inUse = OperatorCapabilityMap::capabilitiesInUse();

        $this->assertNotSame([], $inUse, 'the surface maps classify nothing at all.');

        $unused = array_values(array_diff(OperatorCapabilities::ALL, $inUse));

        $this->assertSame([], $unused,
            "A capability is in the vocabulary and required by no classified handler, so ticking "
            . "it on the delegation form takes nothing away and un-ticking it withholds nothing:\n  "
            . implode("\n  ", $unused));

        $invented = array_values(array_diff($inUse, OperatorCapabilities::ALL));

        $this->assertSame([], $invented,
            "A handler requires a capability the vocabulary does not carry, so no form can ever "
            . "grant it and every scoped operator is refused that screen for good:\n  "
            . implode("\n  ", $invented));
    }
}
