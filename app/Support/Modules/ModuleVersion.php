<?php

namespace App\Support\Modules;

/**
 * MARKET-002 — ORDERING TWO DECLARED VERSIONS, AND SAYING SO IN WORDS A REVIEWER CAN ACT ON.
 *
 * `PackageDeclaration::declaredVersion()` reads what a package says its version is. Until this
 * class, nothing compared two of them: measured, `version` was written in `App\Classes\Module::find()`
 * and read in exactly one place — `resources/views/module/index.blade.php`, through `sprintf('%.1f')`
 * — so there was no upgrade path, no downgrade notice and no comparison of any kind.
 *
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 * THE THREE WAYS THE OBVIOUS IMPLEMENTATION IS WRONG. All three measured in this container.
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 *  1. NOT A NUMBER. All 70 vendored manifests carry `version` as an unquoted JSON number
 *     (`"version":1.6`), so `json_decode` hands a reader a PHP float and subtraction looks
 *     natural. `1.9 > 1.10` is `true` for floats and `false` for versions. A float also cannot
 *     carry a third component at all, and loses the distinction between `1.1` and `1.10` at decode
 *     time, which is a property of the MANIFEST and not something this class can recover.
 *
 *  2. NOT `version_compare()`. `version_compare('1', '1.0')` is `-1` — and `declaredVersion()`
 *     stores `(string) (float) 1.0`, which is `'1'`, for the one vendored manifest that declares
 *     `1.0`. So the stdlib function reports a re-upload of the identical archive as an upgrade from
 *     `1` to `1.0`. `version_compare('1.6', '1.6.0')` is `-1` for the same reason. Here a missing
 *     trailing component is ZERO: `1` and `1.0` and `1.0.0` are one version.
 *
 *  3. NOT ORDERABLE IS NOT "OLDER". `version_compare('abc', '1.0')` is `-1`, not an error, so an
 *     unparseable label silently becomes the older of the two and a reviewer is told "upgrade".
 *     Anything that is not a dotted run of digits (after one optional leading `v`) is
 *     `NOT_COMPARABLE` here. A pre-release suffix such as `2.0.1-beta` lands there too: ordering it
 *     against `2.0.1` needs a precedence rule this platform has never stated, and inventing one
 *     would be inventing the business rule this class is careful not to invent.
 *
 * A COMPONENT IS AN INTEGER, so `1.06` and `1.6` are the same version. That is the dotted-version
 * convention every package manager uses, PHP's own `version_compare` agrees (measured: it returns
 * 0), and no vendored manifest has a leading-zero component.
 *
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THIS CLASS DOES NOT DO, AND THE LIMIT IS THE DELIVERABLE
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * IT REFUSES NOTHING. Whether the platform should block a downgrade, warn about one, or ask for a
 * confirmation is a business rule nobody has stated; `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s
 * `MARKET-002` row records that it must not be invented, and `J34` (the review standard) is open.
 * So every verdict here is a FACT FOR A HUMAN: the review screen prints it, and the install door
 * continues exactly as it did. The moment an owner states a rule, this class is what it reads.
 */
final class ModuleVersion
{
    /** Nothing was installed under this name before, so there is nothing to compare against. */
    public const FIRST_INSTALL = 'first_install';

    public const UPGRADE = 'upgrade';
    public const DOWNGRADE = 'downgrade';
    public const SAME = 'same';

    /** One of the two labels cannot be ordered. A fact, and deliberately not a direction. */
    public const NOT_COMPARABLE = 'not_comparable';

    /**
     * The widest label this can compare, and it is the register's column width on purpose.
     *
     * `module_review_records.declared_version` is `VARCHAR(40)` and `declaredVersion()` truncates
     * to 40 characters, so a longer label is not the label the next upload will be compared
     * against. Refusing at the same width is how the two cannot silently disagree.
     */
    public const MAX_LABEL = 40;

    /** @return list<string> */
    public static function verdicts(): array
    {
        return [self::FIRST_INSTALL, self::UPGRADE, self::DOWNGRADE, self::SAME, self::NOT_COMPARABLE];
    }

    /**
     * The comparable components of a label, or null when it cannot be ordered.
     *
     * @return list<int>|null
     */
    public static function components(?string $label): ?array
    {
        if ($label === null) {
            return null;
        }

        $label = trim($label);

        if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
            return null;
        }

        if ($label[0] === 'v' || $label[0] === 'V') {
            $label = substr($label, 1);
        }

        // THE SAFE SET, enumerated: a run of digit groups joined by single dots, nothing else.
        // CLAUDE.md's census rule — a list of dangerous spellings is always short by the one nobody
        // thought of, so what is ACCEPTED is what is written out. `1..2`, `1.-2`, `2.0.1-beta`,
        // ` 1.2` with an inner space and an empty string all fall outside it and are refused.
        if (preg_match('/^\d+(\.\d+)*$/', $label) !== 1) {
            return null;
        }

        return array_map(static fn (string $part): int => (int) $part, explode('.', $label));
    }

    /**
     * -1, 0 or 1 as the first label is older, the same, or newer; null when either cannot be
     * ordered. A missing trailing component is zero, so `1` equals `1.0`.
     */
    public static function compare(?string $a, ?string $b): ?int
    {
        $left = self::components($a);
        $right = self::components($b);

        if ($left === null || $right === null) {
            return null;
        }

        $depth = max(count($left), count($right));

        for ($i = 0; $i < $depth; $i++) {
            $l = $left[$i] ?? 0;
            $r = $right[$i] ?? 0;

            if ($l !== $r) {
                return $l > $r ? 1 : -1;
            }
        }

        return 0;
    }

    /**
     * What an upload of `$incoming` is, against the `$installed` label it replaces.
     *
     * `$installed === null` means nothing was there: a first install, whatever the incoming label
     * says, because "there is no previous version" is true even when the new one is unreadable.
     */
    public static function verdict(?string $incoming, ?string $installed): string
    {
        if ($installed === null || trim($installed) === '') {
            return self::FIRST_INSTALL;
        }

        return match (self::compare($incoming, $installed)) {
            1 => self::UPGRADE,
            -1 => self::DOWNGRADE,
            0 => self::SAME,
            default => self::NOT_COMPARABLE,
        };
    }

    /** The reviewer-facing sentence for a verdict, or '' for a string that is not one. */
    public static function describe(string $verdict): string
    {
        return match ($verdict) {
            self::FIRST_INSTALL => __('Nothing was installed under this name before.'),
            self::UPGRADE => __('Newer than the version it replaced.'),
            self::DOWNGRADE => __('OLDER than the version it replaced. Its migrations have already run under the newer one.'),
            self::SAME => __('The same version as the one it replaced.'),
            self::NOT_COMPARABLE => __('These two version labels cannot be ordered, so whether this is newer or older is unknown.'),
            default => '',
        };
    }
}
