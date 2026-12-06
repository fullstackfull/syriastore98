<?php

namespace App\Support\Logging;

use Monolog\Level;

/**
 * THE FLOOR UNDER THE SECURITY LOG. `P01-F7`.
 * =================================================================================================
 *
 * WHAT THIS EXISTS TO PREVENT, MEASURED BEFORE IT WAS WRITTEN. `docs/security/P01-OBSERVABILITY-INVENTORY.md`
 * enumerates every security-relevant log line in this application, and **every row in it is
 * `warning` or `critical`** — those are the document's own two level headings. The destination
 * channel took `'level' => env('LOG_LEVEL', 'debug')`, so a single environment variable,
 * `LOG_LEVEL=error`, discarded **all 410 `warning` lines** — the gateway refusals, the cross-tenant
 * capture refusals, the COD collection refusals — before they reached any file.
 *
 * AND NOTHING WOULD HAVE SAID SO. The two ratchets that guard this area both compare DOCUMENTS: one
 * holds the inventory against the source, the other holds the inventory against `config/logging.php`.
 * Neither emits a record, so both stay green while the application logs nothing. Two instruments
 * agreeing with each other about a thing that is silent is the failure this floor removes.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT DOES, AND THE ONE THING IT DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * `clamped()` returns the MORE VERBOSE of the configured level and `warning`. So:
 *
 *   * `LOG_LEVEL=debug`   (the shipped default) -> `debug`   — unchanged, more verbose than the floor
 *   * `LOG_LEVEL=info`                          -> `info`     — unchanged
 *   * `LOG_LEVEL=error`                         -> `warning`  — RAISED BACK DOWN to the floor
 *   * `LOG_LEVEL=emergency`                     -> `warning`  — the same
 *   * `LOG_LEVEL=nonsense`                      -> `warning`  — fail SAFE, see below
 *
 * IT ONLY EVER MAKES A CHANNEL MORE VERBOSE, NEVER LESS. An operator who wants more detail still
 * gets exactly what they asked for; an operator who asks for less gets the security lines anyway.
 * That asymmetry is the whole design: this is a floor, not an override, and it cannot silence a
 * line that was going to be written.
 *
 * IT DOES NOT TOUCH VOLUME POLICY. How long the files are kept is the channel's `days`, decided
 * separately and recorded in the inventory's §2; what goes in them below `warning` is still
 * `LOG_LEVEL`'s business. The floor is about one property only: a documented security line cannot
 * be dropped by configuration.
 *
 * AN UNPARSEABLE LEVEL RETURNS THE FLOOR RATHER THAN THROWING, and that choice is deliberate.
 * Laravel's own behaviour for an unknown level is an exception while the logger is being built,
 * which on a production box means the application does not boot. A typo in `LOG_LEVEL` is a
 * plausible operator error, and the safe outcome of it is "you get the security lines", not "the
 * site is down" and not "you get nothing".
 *
 * WHY A CLASS AND NOT AN EXPRESSION IN THE CONFIG FILE. A `min()` over two `Level` cases written
 * inline would be four lines of Monolog internals repeated at every channel that needs the floor,
 * and the repetition is the hazard: whichever copy was subtly wrong would keep passing. Composer's
 * autoloader is registered before the configuration files are loaded, so a class reference here is
 * no different from the `Monolog\Handler\StreamHandler::class` references the same file already
 * makes.
 */
final class SecurityLogLevel
{
    /**
     * The least verbose level a destination channel may resolve to.
     *
     * `warning`, because that is the LOWER of the two levels the observability inventory uses, and
     * the floor has to admit the lowest one or it admits nothing useful.
     * `ObservabilityReachesTheChannelTest` re-derives this from the inventory's own level headings,
     * so a future `info` row in that document fails rather than being quietly dropped here.
     */
    public const FLOOR = 'warning';

    /** The level the floor is expressed in, resolved once. */
    public static function floor(): Level
    {
        return Level::Warning;
    }

    /**
     * The more verbose of `$configured` and the floor.
     *
     * @param  string|int|Level|null  $configured  whatever `env('LOG_LEVEL')` produced
     * @return string  a level name Monolog and Laravel both accept
     */
    public static function clamped($configured): string
    {
        $level = self::parse($configured);

        if ($level === null) {
            return self::FLOOR;
        }

        /*
         * Monolog's severities run the OPPOSITE way to verbosity: Debug is 100 and Emergency 600,
         * and a handler logs everything AT OR ABOVE its own value. So "more verbose" is the LOWER
         * number, and the floor is a maximum on that number. Writing it as `includes()` rather than
         * as an arithmetic comparison keeps the direction honest: `$level->includes(Warning)` asks
         * exactly the question that matters -- would a warning get through?
         */
        // Lower-cased to match the spelling the rest of this configuration file uses. Laravel's
        // LogManager lower-cases a level name before resolving it, so either spelling works -- but a
        // config file that reads `DEBUG` in one channel and `debug` in the next invites the next
        // reader to wonder which one is meaningful.
        return $level->includes(self::floor()) ? strtolower($level->getName()) : self::FLOOR;
    }

    /** True when a channel configured at this level would let an enumerated line through. */
    public static function admitsTheInventory($configured): bool
    {
        $level = self::parse($configured);

        return $level !== null && $level->includes(self::floor());
    }

    /** @param  string|int|Level|null  $configured */
    private static function parse($configured): ?Level
    {
        if ($configured instanceof Level) {
            return $configured;
        }

        if (is_int($configured)) {
            return Level::tryFrom($configured);
        }

        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        try {
            return Level::fromName(trim($configured));
        } catch (\Throwable) {
            // An unknown name. The caller turns this into the floor; see the class docblock.
            return null;
        }
    }
}
