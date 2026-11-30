<?php

namespace Tests\Support\Security;

use App\Support\Theme\ThemeFieldCatalog;
use App\Support\Theme\ThemeSettingValidator;
use Tests\Unit\Security\UnescapedOutputCensusTest;

/**
 * `GAP-392`, THE RETRO-VALIDATION LIMB -- WHICH STORED THEME SETTINGS WOULD THE CURRENT RULE REFUSE?
 * =================================================================================================
 *
 * THE QUESTION, AND WHY IT IS STILL OPEN AFTER THE RULE CLOSED. `App\Support\Theme\
 * ThemeSettingValidator` gates WRITES. Its own docblock says so in as many words -- *"Existing
 * stored values are never retro-validated ... This gates WRITES"* -- and records that the legacy
 * corpus already contains markup. So `J43`'s `T` disposition, which 71 raw-print sites rest on, is
 * true of writes made SINCE the validator landed and is an unmeasured claim on any upgraded
 * database. This turns that unbounded claim into a number.
 *
 * WHAT THE OWNER DECIDED. Offered *build a report-only sweep now*, *sweep and remediate in one
 * pass*, and *leave it time-bounded*, the owner chose **report only**. So nothing here writes,
 * nothing here proposes a fix, and there is no `--fix` path, commented out or otherwise:
 * remediation is a separate decision that has not been taken. The handle the sweep is given
 * (`ReadOnlyPdoConnection`) refuses any statement that is not a read, so that is enforced rather
 * than promised.
 *
 * IT INHERITS THE VALIDATOR'S LOGIC; IT DOES NOT RE-IMPLEMENT IT. Every verdict below comes from
 * calling `ThemeSettingValidator::validate()` on one stored row, and the REASON vocabulary is read
 * out of the validator's own `REFUSED_IN_FREE_TEXT` table by reflection. That matters for two
 * reasons, both of them CLAUDE.md §3's:
 *
 *   - A re-implemented pattern list is a second source of truth. The rule changed twice on
 *     2026-11-30 (the separator class, then the tag-internals union); a copy would have gone on
 *     reporting the old rule's answers and UNDER-reported by the eight spellings round 2 closed.
 *   - A list of dangerous spellings is always short by the one nobody thought of. The validator is
 *     the only thing that knows what it refuses, so it is asked rather than imitated.
 *
 * `preg_match()` HAS THREE OUTCOMES AND THE THIRD IS THE ONE THAT MATTERS HERE. It returns
 * **`false`** when PCRE gives up -- measured at about 24.5 KiB of quote-dense text inside one tag,
 * under the 256 KiB value ceiling and therefore reachable by a stored value. A sweep that reads
 * `false` as "clean" would under-report exactly the values most likely to be dangerous. The
 * validator fails closed with its own stated reason (`ENGINE_GAVE_UP`), and this sweep keeps that
 * verdict in a kind of its own: *"the rule could not decide"* is a different fact for the owner
 * from *"this is markup"*, and folding the two together would be the fail-open in a prettier form.
 *
 * TWO AXES, BECAUSE "WOULD BE REFUSED" IS NOT THE SAME QUESTION AS "IS DANGEROUS".
 *
 *   KIND      markup / undecidable / other. A row refused because the theme no longer declares its
 *             name is a housekeeping fact; a row refused because it carries an inline handler is
 *             not. The owner needs those apart, and the breakdown is keyed on the validator's own
 *             reason strings so a limb cannot be silently renamed into another.
 *   REACH     where the value is PRINTED. `GAP-392` is about a raw-print surface, so the sweep maps
 *             each row's setting name onto the `J43` census's own `T` entries -- the 71 sites the
 *             disposition covers -- and says whether the name is printed unescaped on the
 *             STOREFRONT (an anonymous visitor), only in the merchant's own editor, or at no site
 *             this instrument could find.
 *
 * AND IT DECLARES ITS BLIND SPOTS, every run. Two shapes defeat expression-level extraction: a
 * COMPUTED subscript (`$settings[$section . '_' . $field]`, which the editor really uses, printing
 * into a single-quoted `data-json` attribute) and a loop variable whose source could not be traced
 * back to a setting (`$page_json->checkout_page->...`, `$abouts_counter->content`). Both sets are
 * returned and the report prints them by name. CLAUDE.md §7: state what was read **and what was
 * not** -- four completeness claims in this project have missed what they claimed to cover, every
 * one of them by being keyed on a spelling rather than on the thing itself. `REACH_NOT_FOUND`
 * therefore means *no raw-print site was found*, never *not reachable*.
 *
 * WHAT IS NOT IN SCOPE, AND WHY -- measured, not assumed. `theme_versions.payload` (drafts) and the
 * published-version snapshots are NOT swept: `ThemePublishingService::apply()`, which is the single
 * write path behind both `publish()` and `rollback()`, RE-VALIDATES the whole snapshot with this
 * same validator and refuses it entirely if any value fails. So a legacy value cannot reach the
 * live projection through a version. The live projection itself -- `theme_customizes` -- has exactly
 * two writers in `app/` and `packages/`, `ThemeConfigurationService::writeSettings()` and that
 * `apply()`, and both validate. Which is precisely why rows that PREDATE the validator are the whole
 * of the remaining question.
 *
 * A CONSEQUENCE WORTH THE OWNER'S ATTENTION, and it is not about a browser: because `apply()`
 * refuses a snapshot wholesale, a (store, theme) pair holding even one affected row **cannot
 * publish or roll back at all**. `blockedSnapshots` counts those pairs.
 */
final class ThemeSettingRetroSweep
{
    /** The three kinds a refusal can be. Counted separately; see the class docblock. */
    public const KIND_MARKUP = 'markup';
    public const KIND_UNDECIDABLE = 'undecidable';
    public const KIND_OTHER = 'other';

    /**
     * Where the value is printed unescaped, as far as the `J43` census can establish.
     *
     * `REACH_NOT_FOUND` is worded as it is on purpose: it is the absence of a FINDING, not the
     * presence of safety. The computed-subscript sites are the reason.
     */
    public const REACH_STOREFRONT_NAMED = 'storefront-raw: printed unescaped by name';
    public const REACH_STOREFRONT_LEAF = 'storefront-raw: a repeater leaf of it is printed unescaped';
    public const REACH_PANEL_NAMED = 'panel-raw: printed unescaped in the merchant editor only';
    public const REACH_NOT_FOUND = 'no raw-print site found by this instrument';

    /** How `ThemeSettingValidator::checkRepeater()` wraps a leaf's own refusal reason. */
    public const REPEATER_PREFIX = 'contains an entry that ';

    /** The disposition code in the `J43` census whose claim this limb is about. */
    public const CENSUS_DISPOSITION = 'T';

    /** The one view tree that is the merchant's panel rather than a shopper-facing storefront. */
    private const PANEL_PREFIXES = ['resources/views/theme_customize/'];

    private ThemeSettingValidator $validator;

    /** @var array{storefront: array<string, list<string>>, panel: array<string, list<string>>, storefrontLeaf: array<string, list<string>>, panelLeaf: array<string, list<string>>, computedSubscriptSites: list<string>, unresolvedLeafSites: list<string>, sites: int} */
    private array $map;

    /** @var array<int, string> store id => the theme that store actually renders */
    private array $activeThemeByStore;

    /**
     * @param  array<int, string>  $activeThemeByStore  from `stores.theme_id`; a row on any other
     *                                                  theme is stored but never rendered
     */
    public function __construct(
        ?ThemeSettingValidator $validator = null,
        ?array $map = null,
        array $activeThemeByStore = []
    ) {
        $this->validator = $validator ?? new ThemeSettingValidator();
        $this->map = $map ?? self::rawPrintMap(dirname(__DIR__, 3));
        $this->activeThemeByStore = $activeThemeByStore;
    }

    /**
     * The validator's OWN refusal table, `pattern => reason`.
     *
     * Read by reflection because the constant is private -- which is correct of it; the alternative
     * is a copy in this file, and a copy is the drift this instrument exists to avoid.
     *
     * @return array<string, string>
     */
    public static function markupReasons(): array
    {
        $table = (new \ReflectionClass(ThemeSettingValidator::class))->getConstant('REFUSED_IN_FREE_TEXT');

        if (! is_array($table) || $table === []) {
            throw new \RuntimeException(
                'ThemeSettingValidator::REFUSED_IN_FREE_TEXT could not be read, so this sweep cannot '
                . 'tell a markup refusal from a housekeeping one. It must not guess: fix the read '
                . 'rather than falling back to a hard-coded list.');
        }

        return $table;
    }

    /**
     * The raw-print surface of the theme-setting corpus, derived from the `J43` census.
     *
     * The `T` entries of `UnescapedOutputCensusTest::INVENTORY` are the 71 sites the disposition
     * covers, so they are the subject. Read from there rather than re-scanned here: a second list of
     * "settings printed raw" would drift from the census the claim rests on, and the census is
     * already asserted in both directions by its own test.
     *
     * @return array{storefront: array<string, list<string>>, panel: array<string, list<string>>, storefrontLeaf: array<string, list<string>>, panelLeaf: array<string, list<string>>, computedSubscriptSites: list<string>, unresolvedLeafSites: list<string>, sites: int}
     */
    public static function rawPrintMap(string $root): array
    {
        $inventory = (new \ReflectionClass(UnescapedOutputCensusTest::class))->getConstant('INVENTORY');

        if (! is_array($inventory) || $inventory === []) {
            throw new \RuntimeException(
                'the J43 census inventory could not be read, so no reachability can be established. '
                . 'Reporting every row as unreachable would be the worst available answer.');
        }

        $map = [
            'storefront' => [],
            'panel' => [],
            'storefrontLeaf' => [],
            'panelLeaf' => [],
            'computedSubscriptSites' => [],
            'unresolvedLeafSites' => [],
            'sites' => 0,
        ];

        /** @var array<string, array<string, string>> path => var => setting name */
        $loopSources = [];

        foreach ($inventory as $key => $code) {
            if ($code !== self::CENSUS_DISPOSITION) {
                continue;
            }

            [$path, $expr] = array_pad(explode(' :: ', (string) $key, 2), 2, '');
            $map['sites']++;
            $audience = self::isPanel($path) ? 'panel' : 'storefront';

            /*
             * A SUBSCRIPT OF THE SETTINGS BAG. `$themeSettings` is the storefront's merged bag and
             * `$settings` the editor's; both are `name => value` maps of this corpus.
             */
            if (preg_match('/\$(?:themeSettings|settings)\s*\[/', $expr) === 1) {
                if (preg_match_all('/\$(?:themeSettings|settings)\s*\[\s*([\'"])([A-Za-z0-9_\-.]+)\1\s*\]/', $expr, $hits) > 0) {
                    foreach ($hits[2] as $name) {
                        $map[$audience][$name][] = $path;
                    }
                }

                /*
                 * A COMPUTED SUBSCRIPT. The name is assembled at render time, so the expression
                 * cannot say which settings reach this site. Declared, never guessed.
                 */
                if (preg_match('/\$(?:themeSettings|settings)\s*\[\s*(?![\'"])/', $expr) === 1) {
                    $map['computedSubscriptSites'][] = $key;
                }

                continue;
            }

            /*
             * A LEAF OF SOMETHING ELSE -- a loop variable, or an object graph. The only resolvable
             * shape is the repeater loop the themes really use:
             *
             *     @foreach (json_decode($themeSettings['slider_repeater'], true) as $slider_repeater)
             *         {!! $slider_repeater['big_text'] !!}
             *
             * so the loop variable is traced back through the view's own source. Anything else is
             * recorded as unresolved and printed by the report.
             */
            if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)\s*(?:\[|->)/', $expr, $base) !== 1) {
                $map['unresolvedLeafSites'][] = $key;

                continue;
            }

            $loopSources[$path] ??= self::repeaterLoopsIn($root . '/' . $path);
            $setting = $loopSources[$path][$base[1]] ?? null;

            if ($setting === null) {
                $map['unresolvedLeafSites'][] = $key;

                continue;
            }

            $map[$audience . 'Leaf'][$setting][] = $path;
        }

        foreach (['storefront', 'panel', 'storefrontLeaf', 'panelLeaf'] as $bucket) {
            $map[$bucket] = array_map(fn (array $paths) => array_values(array_unique($paths)), $map[$bucket]);
            ksort($map[$bucket]);
        }

        $map['computedSubscriptSites'] = array_values(array_unique($map['computedSubscriptSites']));
        $map['unresolvedLeafSites'] = array_values(array_unique($map['unresolvedLeafSites']));
        sort($map['computedSubscriptSites']);
        sort($map['unresolvedLeafSites']);

        return $map;
    }

    /** @return array<string, string> loop variable => the repeater setting it iterates */
    private static function repeaterLoopsIn(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        /*
         * BLADE COMMENTS ARE STRIPPED FIRST. A census that reads comments can be satisfied -- or
         * broken -- by prose about the thing it measures, which CLAUDE.md §3 records happening eight
         * times here, once with a Blade comment containing the exact literal a ratchet hunted for.
         */
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

        $found = [];

        preg_match_all(
            '/@foreach\s*\(\s*json_decode\s*\(\s*\$(?:themeSettings|settings)\s*\[\s*([\'"])([A-Za-z0-9_\-.]+)\1\s*\]'
            . '[^)]*\)[^)]*\)?\s*as\s+\$([A-Za-z_][A-Za-z0-9_]*)/',
            $source,
            $loops,
            PREG_SET_ORDER
        );

        foreach ($loops as $loop) {
            $found[$loop[3]] = $loop[2];
        }

        return $found;
    }

    private static function isPanel(string $path): bool
    {
        foreach (self::PANEL_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        /*
         * STOREFRONT IS THE DEFAULT, which is the safe direction: an unrecognised path is treated
         * as reachable by an anonymous visitor rather than quietly downgraded to "staff only".
         */
        return false;
    }

    /**
     * One stored row, judged by the live rule.
     *
     * @return array{refused: bool, reason: string|null, kind: string, reach: string, activeTheme: bool}
     */
    public function judge(mixed $storeId, ?string $theme, ?string $name, mixed $value): array
    {
        $theme = (string) $theme;
        $name = (string) $name;

        /*
         * ONE ROW PER CALL. A whole-payload call would stop at the first refusal per field anyway,
         * but it would also let `canonicalise()`'s payload-level rules speak for a row that is not
         * the one being judged -- and the report needs a reason per row, not per save.
         */
        $errors = $this->validator->validate($theme, [$name => $value]);
        $reasons = $this->validator->errors();

        $reason = $reasons === [] ? null : (string) reset($reasons);

        return [
            'refused' => $reason !== null,
            'reason' => $reason,
            'kind' => $reason === null ? '' : $this->kindOf($reason),
            'reach' => $this->reachOf($name),
            'activeTheme' => $theme !== ''
                && ($this->activeThemeByStore[(int) $storeId] ?? null) === $theme,
            'accepted' => $errors,
        ];
    }

    private function kindOf(string $reason): string
    {
        /*
         * A REPEATER'S REASON ARRIVES WRAPPED. `checkRepeater()` returns
         * `'contains an entry that ' . $leafReason`, so without unwrapping it every repeater finding
         * would be counted as `other` and the markup figure -- the one the owner decides on -- would
         * be short by exactly the rows hidden inside JSON.
         */
        $inner = str_starts_with($reason, self::REPEATER_PREFIX)
            ? substr($reason, strlen(self::REPEATER_PREFIX))
            : $reason;

        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::KIND_UNDECIDABLE;
        }

        return in_array($inner, array_values(self::markupReasons()), true)
            ? self::KIND_MARKUP
            : self::KIND_OTHER;
    }

    private function reachOf(string $name): string
    {
        if (isset($this->map['storefront'][$name])) {
            return self::REACH_STOREFRONT_NAMED;
        }

        if (isset($this->map['storefrontLeaf'][$name])) {
            return self::REACH_STOREFRONT_LEAF;
        }

        if (isset($this->map['panel'][$name]) || isset($this->map['panelLeaf'][$name])) {
            return self::REACH_PANEL_NAMED;
        }

        return self::REACH_NOT_FOUND;
    }

    /**
     * The whole corpus, swept.
     *
     * @param  iterable<array<string, mixed>|\ArrayAccess<string, mixed>>  $rows
     * @return array{rows: int, refused: int, byKind: array<string, int>, byReason: array<string, int>, byReach: array<string, int>, onActiveTheme: int, findings: list<array<string, mixed>>, blockedSnapshots: array<string, int>, errors: list<string>, map: array<string, mixed>}
     */
    public function sweep(iterable $rows): array
    {
        $report = [
            'rows' => 0,
            'refused' => 0,
            'byKind' => [self::KIND_MARKUP => 0, self::KIND_UNDECIDABLE => 0, self::KIND_OTHER => 0],
            'byReason' => [],
            'byReach' => [
                self::REACH_STOREFRONT_NAMED => 0,
                self::REACH_STOREFRONT_LEAF => 0,
                self::REACH_PANEL_NAMED => 0,
                self::REACH_NOT_FOUND => 0,
            ],
            'onActiveTheme' => 0,
            'findings' => [],
            'blockedSnapshots' => [],
            'errors' => [],
            'map' => $this->map,
        ];

        foreach ($rows as $row) {
            $report['rows']++;

            /*
             * ONE UNREADABLE ROW MUST NOT END THE RUN AND MUST NOT BE COUNTED AS CLEAN. A sweep that
             * swallows a throwable reports a SMALLER number for the wrong reason, which is the
             * direction that matters when the number is what the decision rests on.
             */
            try {
                $id = $row['id'] ?? null;
                $storeId = $row['store_id'] ?? null;
                $theme = $row['theme_id'] ?? null;
                $name = $row['name'] ?? null;
                $value = $row['value'] ?? null;

                $verdict = $this->judge(
                    $storeId,
                    $theme === null ? null : (string) $theme,
                    $name === null ? null : (string) $name,
                    $value
                );
            } catch (\Throwable $e) {
                $report['errors'][] = sprintf('row %s could not be judged: %s',
                    isset($id) ? (string) $id : '(id unreadable)', $e->getMessage());

                continue;
            }

            if (! $verdict['refused']) {
                continue;
            }

            $report['refused']++;
            $report['byKind'][$verdict['kind']]++;
            $report['byReason'][(string) $verdict['reason']] =
                ($report['byReason'][(string) $verdict['reason']] ?? 0) + 1;
            $report['byReach'][$verdict['reach']]++;

            if ($verdict['activeTheme']) {
                $report['onActiveTheme']++;
            }

            $snapshot = sprintf('%s|%s', (string) $storeId, (string) $theme);
            $report['blockedSnapshots'][$snapshot] = ($report['blockedSnapshots'][$snapshot] ?? 0) + 1;

            $report['findings'][] = [
                'id' => $id,
                'store_id' => $storeId,
                'theme_id' => (string) $theme,
                'name' => (string) $name,
                'bytes' => strlen(is_scalar($value) ? (string) $value : ''),
                'reason' => (string) $verdict['reason'],
                'kind' => $verdict['kind'],
                'reach' => $verdict['reach'],
                'activeTheme' => $verdict['activeTheme'],
                'excerpt' => self::excerpt($value),
            ];
        }

        arsort($report['byReason']);
        ksort($report['blockedSnapshots']);

        return $report;
    }

    /**
     * A short, printable excerpt of a stored value.
     *
     * Control characters are escaped rather than printed: a NUL or an escape sequence written
     * straight to a terminal is both unreadable and, in the escape case, a terminal-control payload
     * in its own right. The length cap is there because a finding can be 256 KiB.
     */
    public static function excerpt(mixed $value, int $limit = 160): string
    {
        if (! is_scalar($value)) {
            return '(' . get_debug_type($value) . ')';
        }

        $text = (string) $value;
        $clipped = substr($text, 0, $limit);

        $escaped = (string) preg_replace_callback(
            '/[^\x20-\x7E]/',
            fn (array $m) => '\\x' . strtoupper(bin2hex($m[0])),
            $clipped
        );

        return $escaped . (strlen($text) > $limit ? ' ... (' . strlen($text) . ' bytes)' : '');
    }
}
