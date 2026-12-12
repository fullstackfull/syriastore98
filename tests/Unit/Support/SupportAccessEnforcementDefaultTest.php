<?php

namespace Tests\Unit\Support;

use App\Support\SupportAccess\SupportAccessEnforcement;
use App\Support\SupportAccess\SupportAccessGate;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE `J30` ENFORCEMENT FLIP — DEV ENFORCES, PRODUCTION STAYS INERT.
 * =================================================================================================
 *
 * Owner delegated decision, 2026-12-12 (`SUPPORT-004`). The shipped default for
 * `support_access.enforce`, when `SUPPORT_ACCESS_ENFORCE` is unset, is no longer a flat `false`; it
 * is `SupportAccessEnforcement::enforcedByDefaultIn()`, which is ON in `local` and OFF everywhere
 * else. This file pins BOTH halves of that decision so neither can silently regress:
 *
 *   • the POLARITY of the helper — a flip to "always true" would enforce in production, a flip to
 *     "always false" would make the mechanism dormant in dev again, and a widening to `testing`
 *     would break the whole impersonation suite and the two tests that pin the owner's 2026-11-30
 *     measure-first decision;
 *   • the WIRING — that `config/support_access.php` actually uses the helper as the default, so a
 *     reversion to a flat literal there would be caught here rather than only in production.
 *
 * WHY A SOURCE ASSERTION FOR THE WIRING, AND WHY IT IS COMMENT-STRIPPED. The config file is read
 * once per process, and the suite runs in `APP_ENV=testing`, so `config('support_access.enforce')`
 * cannot be re-resolved under `local` or `production` without re-`require`ing the file, which PHP
 * refuses to re-evaluate. So the environment-dependent resolution is proved two ways instead: the
 * helper's own polarity is asserted directly below (it takes an explicit environment), and the
 * config is asserted — over its comment-stripped source, per CLAUDE.md's census-reads-comments
 * rule — to pass that helper as the default of `env('SUPPORT_ACCESS_ENFORCE', …)`.
 */
final class SupportAccessEnforcementDefaultTest extends TestCase
{
    use StripsSourceComments;

    /**
     * DEV ENFORCES. The `local` environment is a developer or a dev/test deployment, where the
     * support-access migrations run, so the mechanism must be live rather than dormant code.
     */
    public function test_the_default_enforces_in_local(): void
    {
        $this->assertTrue(SupportAccessEnforcement::enforcedByDefaultIn('local'),
            'enforcement is not on by default in the local environment, so the built mechanism is '
            . 'dormant in development -- the half of the 2026-12-12 decision that is not production');

        // Case and surrounding whitespace must not change the answer: `users.type` taught this
        // codebase that a trailing space folds under the engine's collation, and an env value is no
        // more trustworthy. The helper lowercases and trims.
        $this->assertTrue(SupportAccessEnforcement::enforcedByDefaultIn(' LOCAL '),
            'a padded or upper-case APP_ENV=local was not recognised as local');
    }

    /**
     * PRODUCTION STAYS INERT. This is the owner's 2026-11-30 "measure first, then enforce" as it
     * reaches this default: a production host with no env var must resolve `false`, so support is
     * never locked out on the first deploy with an empty grant table.
     */
    public function test_the_default_is_inert_in_production(): void
    {
        $this->assertFalse(SupportAccessEnforcement::enforcedByDefaultIn('production'),
            'enforcement is ON by default in production, which reopens question 1 the owner answered '
            . '"measure first, then enforce" and would refuse every ungranted support login on the '
            . 'first deploy');
    }

    /**
     * THE AUTOMATED SUITE STAYS INERT, AND THAT IS LOAD-BEARING. A `testing` default of `true` would
     * break `SupportAccessConsentScreenTest` and `SupportAccessOwnerQuestionsTest` (both pin the
     * measure-first decision in this env) and the whole impersonation suite, which relies on the
     * shipped-off default to admit an ungranted support login. The enforced door is driven directly
     * by `SupportAccessEnforcementTest` instead, with the key set to `true` explicitly.
     */
    public function test_the_default_is_inert_in_testing_and_every_other_environment(): void
    {
        $this->assertFalse(SupportAccessEnforcement::enforcedByDefaultIn('testing'),
            'the automated test suite enforces by default, which breaks the measure-first pins and '
            . 'the impersonation suite');
        $this->assertFalse(SupportAccessEnforcement::enforcedByDefaultIn('staging'),
            'staging enforces by default, which was not decided and is not local');
        $this->assertFalse(SupportAccessEnforcement::enforcedByDefaultIn(''),
            'an empty APP_ENV enforces by default, which fails CLOSED to refusing support rather '
            . 'than OPEN to admitting-and-measuring');
        $this->assertFalse(SupportAccessEnforcement::enforcedByDefaultIn('development'),
            'the enforcement-on set is "local" alone; "development" is not local and was not decided');
    }

    /**
     * THE SHIPPED CONFIG IS INERT IN THIS SUITE, both through `config()` and through the gate's own
     * reader. This is the same fact `SupportAccessConsentScreenTest` pins; it is restated here
     * because this file owns the default, and a regression in the wiring would show here first.
     */
    public function test_the_resolved_config_is_off_in_the_test_suite(): void
    {
        $this->assertFalse((bool) config('support_access.enforce'),
            'config/support_access.php resolves enforce => true in the testing env; the measure-first '
            . 'pins and the impersonation suite both depend on it being false here');
        $this->assertFalse(SupportAccessGate::isEnforced(),
            'SupportAccessGate::isEnforced() is true in the testing env');

        // The helper and the resolved config agree in this env (both false) -- a crude but real
        // premise that the config is reading the helper and not a divergent literal.
        $this->assertSame(
            SupportAccessEnforcement::enforcedByDefaultIn('testing'),
            (bool) config('support_access.enforce'),
            'the resolved config disagrees with the helper in the testing env'
        );
    }

    /**
     * THE CONFIG IS WIRED TO THE HELPER. Asserted over the comment-stripped source so the long
     * docblock above the key -- which spells `enforcedByDefaultIn` and `SUPPORT_ACCESS_ENFORCE`
     * while explaining them -- cannot satisfy this on prose alone (CLAUDE.md: a census that reads
     * comments can be satisfied by prose about the thing it measures).
     */
    public function test_the_config_default_is_the_environment_aware_helper_not_a_flat_literal(): void
    {
        $code = $this->sourceWithoutComments('config/support_access.php');

        $this->assertMatchesRegularExpression(
            "/'enforce'\\s*=>\\s*env\\(\\s*'SUPPORT_ACCESS_ENFORCE'\\s*,"
            . '\\s*\\\\?App\\\\Support\\\\SupportAccess\\\\SupportAccessEnforcement::enforcedByDefaultIn\\(\\)/',
            $code,
            "config/support_access.php no longer wires `enforce` to the environment-aware default. "
            . 'If it was reverted to a flat env(..., false) the mechanism is dormant in dev; if to '
            . 'env(..., true) it enforces in production. The default must be the helper so both '
            . 'halves of the 2026-12-12 decision hold.'
        );
    }
}
