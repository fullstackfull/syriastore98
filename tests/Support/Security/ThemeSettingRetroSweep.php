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
 *
 * ## THE ONE SENTENCE THIS LIMB PRODUCES, AND THE HANDOFF FOR IT
 *
 * `J43`'s `T` disposition currently reads **"refused at the writer"**. Nothing in `GAP-392` makes
 * that unqualified form true, because the validator gates writes and never retro-validates, so it
 * should read:
 *
 *     refused at the writer for writes made since the validator landed
 *
 * and 71 raw-print sites rest on the difference. It belongs in **TWO** places, neither of which is
 * this lane's:
 *
 *   - `Tests\Unit\Security\UnescapedOutputCensusTest::DISPOSITIONS`, entry `T` -- the constant the
 *     census asserts in both directions;
 *   - `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md`, which states the disposition to the owner, in
 *     the `T` paragraph AND in the totals line near the top -- BOTH occurrences, or the unqualified
 *     claim is still on the page the owner reads.
 *
 * The edit was made in this branch and then REVERTED on the integrator's instruction: the `J43`
 * disposition-`M` lane is editing both files, and two lanes editing one census is how a
 * contribution is lost at a merge. It is recorded here instead, and
 * `ThemeSettingRetroSweepTest::test_the_time_bound_this_limb_establishes_is_recorded_with_its_handoff`
 * asserts it stays recorded. **It is not applied, and this sweep does not pretend otherwise.**
 *
 * ## WHAT THIS FILE READS THAT IT DOES NOT OWN
 *
 * `rawPrintMap()` reads `UnescapedOutputCensusTest::INVENTORY` by REFLECTION -- a read, never an
 * edit -- because a second list of "settings printed raw" would drift from the census the claim
 * rests on. That couples this sweep to a file another lane is changing: a change to the `T` entries
 * moves `$map['sites']` and the reachability figures, and a change to the `M` entries does not.
 * Reading the census is still right; duplicating it would be a second source of truth, which is the
 * failure this instrument exists to avoid.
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

    /**
     * WHICH OF `GAP-392`'S TWO EXPRESSION SHAPES A HANDLER FINDING IS, because the owner's row
     * records two and one refusal reason covers both.
     *
     * The live rule is a UNION, so every one of these spellings comes back with the same sentence
     * (*"contains an inline event handler attribute"*) and a count by reason cannot separate them.
     * The attribution is therefore made by re-asking the question with the rule as it stood BEFORE
     * each round:
     *
     *   round 0  `~<[a-z][^>]*\son[a-z]+\s*=~i`        -- what the rule was when `GAP-392` opened
     *   round 1  separator `[\s/]`, old `[^>]*` segment -- shape 1 closed, shape 2 still open
     *   live     read from the validator's own constant  -- both closed
     *
     * A value round 0 already refused PRE-DATES the finding. One round 1 refuses but round 0 does
     * not is SHAPE 1, the solidus separator. One only the live rule refuses is SHAPE 2, the
     * tag-internals segment that `[^>]*` could not cross.
     *
     * THE TWO HISTORICAL FORMS ARE HARD-CODED AND THAT IS NOT THE DRIFT THIS FILE AVOIDS ELSEWHERE:
     * they are HISTORY, fixed by `GAP-392`'s row, and cannot go stale. The LIVE rule is still read
     * out of the class, and `ThemeSettingRetroSweepTest` pins the attribution against it from both
     * ends -- a shape-1 and a shape-2 sample the live rule refuses and round 0 admits -- so an edit
     * to the live rule that made the attribution meaningless fails a test rather than quietly
     * relabelling findings.
     */
    public const SHAPE_PRE_EXISTING = 'a handler shape the rule already refused before GAP-392';
    public const SHAPE_SEPARATOR = 'GAP-392 shape 1: the solidus separator (round 1 closed it)';
    public const SHAPE_TAG_INTERNALS = 'GAP-392 shape 2: a quoted `>` inside the tag (round 2 closed it)';
    public const SHAPE_NOT_A_HANDLER = 'not a handler finding, so neither shape applies';
    public const SHAPE_UNATTRIBUTED = 'a handler finding neither historical form explains';

    /**
     * THE ENGINE GAVE UP, SO NO SHAPE CAN BE ATTRIBUTED -- AND THAT IS NOT THE SAME ANSWER AS
     * "not a handler finding". A value `checkFreeText()` failed closed on may well BE a handler;
     * nothing measured which, and the historical expressions cannot decide it either. Reporting it
     * under `SHAPE_NOT_A_HANDLER` would put it in the bucket that reads as reassuring, which is the
     * fail-open this instrument exists to avoid in its other half.
     */
    public const SHAPE_UNDECIDABLE = 'the rule could not decide this value, so no shape is attributed';

    /** The rule as it stood when `GAP-392` was opened. History; see the shape constants. */
    private const ROUND_0_HANDLER = '~<[a-z][^>]*\son[a-z]+\s*=~i';

    /** The rule after round 1 closed the separator and before round 2 closed the segment. */
    private const ROUND_1_HANDLER = '~<[a-z][^>]*[\s/]on[a-z]+\s*=~i';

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
     * @return array{refused: bool, reason: string|null, kind: string, shape: string, reach: string, activeTheme: bool, accepted: array<string, string>}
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
        /*
         * A `try`/`catch` ROUND THIS WAS WRITTEN AND THEN REMOVED, AND THE REASON IS WORTH THE
         * SENTENCE. `validate()` ends by calling `ThemePayload::canonicalise()`, which THROWS over
         * `MAX_VALUE_BYTES`, and the stored column is `longtext` -- so a legacy value larger than
         * the 256 KiB write ceiling is a row this corpus really can hold. Catching that and
         * reporting it as a refusal LOOKED like the fix for a row landing in the unclassified
         * bucket.
         *
         * IT WAS A FIX FOR A DEFECT THAT WAS NOT THERE, and a mutation found that out: with the
         * catch narrowed to a class the exception is not, the over-ceiling test still PASSED. The
         * measured reason is that `checkValue()` tests `strlen($string) > MAX_VALUE_BYTES` and
         * RETURNS a reason of its own, several steps before `canonicalise()` is reached, so an
         * over-ceiling row was always reported as a refusal and the catch never ran. The remaining
         * throw paths in `canonicalise()` -- an empty name, a non-scalar value -- are not reachable
         * from here either: an empty name has no declared type and is refused before it, and a
         * non-scalar from a PDO row is a shape no driver produces.
         *
         * So the catch is gone. An unreached path that would have turned any throwable into a
         * findings row is worse than none: `sweep()` already files a row it cannot judge in the
         * unclassified bucket, under its own reason, which is the honest answer for a shape nobody
         * anticipated. CLAUDE.md §2's rule, applied to a defence rather than to a fix -- a control
         * no test can drive is not a control, and this one was asserting a sentence about itself.
         */
        $errors = $this->validator->validate($theme, [$name => $value]);
        $reasons = $this->validator->errors();
        $reason = $reasons === [] ? null : (string) reset($reasons);

        return [
            'refused' => $reason !== null,
            'reason' => $reason,
            'kind' => $reason === null ? '' : $this->kindOf($reason),
            'shape' => $reason === null ? self::SHAPE_NOT_A_HANDLER : self::shapeOf($reason, $value),
            'reach' => $this->reachOf($name),
            'activeTheme' => $theme !== ''
                && ($this->activeThemeByStore[(int) $storeId] ?? null) === $theme,
            'accepted' => $errors,
        ];
    }

    /**
     * The live event-handler rule's own pattern and reason, read from the validator's table.
     *
     * Found by its REASON rather than by its position: the table is ordered by nothing in
     * particular and an index would be a line citation in another syntax.
     *
     * @return array{0: string, 1: string} pattern, reason
     */
    public static function liveHandlerRule(): array
    {
        foreach (self::markupReasons() as $pattern => $reason) {
            if (str_contains($reason, 'inline event handler')) {
                return [(string) $pattern, (string) $reason];
            }
        }

        throw new \RuntimeException(
            'the inline event-handler rule is no longer in ThemeSettingValidator::REFUSED_IN_FREE_TEXT '
            . 'under a reason naming it, so GAP-392 shape attribution cannot be made. Fix the read '
            . 'rather than reporting every handler finding as unattributed.');
    }

    /**
     * Which of `GAP-392`'s two shapes this value is, or that it is not a handler finding at all.
     *
     * `preg_match()`'s third outcome is respected here too: a value the engine gives up on cannot
     * be attributed, and saying so is the honest answer. It is already counted as undecidable.
     */
    public static function shapeOf(string $reason, mixed $value): string
    {
        [$live, $liveReason] = self::liveHandlerRule();

        $inner = str_starts_with($reason, self::REPEATER_PREFIX)
            ? substr($reason, strlen(self::REPEATER_PREFIX))
            : $reason;

        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::SHAPE_UNDECIDABLE;
        }

        if ($inner !== $liveReason) {
            return self::SHAPE_NOT_A_HANDLER;
        }

        $text = is_scalar($value) ? (string) $value : '';

        $round0 = @preg_match(self::ROUND_0_HANDLER, $text);
        $round1 = @preg_match(self::ROUND_1_HANDLER, $text);

        if ($round0 === 1) {
            return self::SHAPE_PRE_EXISTING;
        }

        if ($round1 === 1) {
            return self::SHAPE_SEPARATOR;
        }

        /* The engine gave up on one of the historical forms, so neither can rule a shape out. */
        if ($round0 === false || $round1 === false) {
            return self::SHAPE_UNATTRIBUTED;
        }

        return @preg_match($live, $text) === 1
            ? self::SHAPE_TAG_INTERNALS
            : self::SHAPE_UNATTRIBUTED;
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
     * @return array{rows: int, refused: int, byKind: array<string, int>, byReason: array<string, int>, byReach: array<string, int>, byShape: array<string, int>, byStore: array<string, int>, bySetting: array<string, int>, onActiveTheme: int, findings: list<array<string, mixed>>, blockedSnapshots: array<string, int>, errors: list<string>, map: array<string, mixed>, latch: string}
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
            'byShape' => [],
            'byStore' => [],
            'bySetting' => [],
            'onActiveTheme' => 0,
            'findings' => [],
            'blockedSnapshots' => [],
            'errors' => [],
            'map' => $this->map,
            'latch' => '(no corpus handle was given to this sweep)',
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
            $report['byShape'][$verdict['shape']] = ($report['byShape'][$verdict['shape']] ?? 0) + 1;
            $report['byStore'][(string) $storeId] = ($report['byStore'][(string) $storeId] ?? 0) + 1;
            $report['bySetting'][(string) $name] = ($report['bySetting'][(string) $name] ?? 0) + 1;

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
                'shape' => $verdict['shape'],
                'reach' => $verdict['reach'],
                'activeTheme' => $verdict['activeTheme'],
                'excerpt' => self::excerpt($value),
            ];
        }

        arsort($report['byReason']);
        arsort($report['byShape']);
        arsort($report['bySetting']);
        ksort($report['byStore']);
        ksort($report['blockedSnapshots']);

        return $report;
    }

    /**
     * The whole corpus, swept through a handle that cannot write.
     *
     * This is the only entry point the instrument uses, and it exists so that the sweep's own report
     * can state WHICH read-only control was holding the connection while it ran, in that control's
     * own words, rather than the script asserting it alongside.
     *
     * @return array<string, mixed>
     */
    public function sweepCorpus(ReadOnlyPdoConnection $corpus, string $table = 'theme_customizes'): array
    {
        /*
         * THE TABLE NAME IS NOT INTERPOLATED FROM ANYTHING A CALLER TYPES AT RUN TIME. It is an
         * identifier, so it cannot be bound -- and `sprintf`, `implode` and a bare variable are
         * each a concatenation shape a census keyed on `'literal' . $var` does not see (CLAUDE.md
         * §1). So it is checked against the one shape an identifier may have before it is used.
         */
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException(
                "'{$table}' is not a bare table identifier, and this sweep will not build a "
                . 'statement out of anything else.');
        }

        $report = $this->sweep($corpus->each(
            'SELECT id, store_id, theme_id, name, value FROM ' . $table . ' ORDER BY id'
        ));

        $report['latch'] = $corpus->latch();

        return $report;
    }

    /**
     * The report, for a person to act on.
     *
     * COUNTS, NEVER PERCENTAGES, and never a sample presented as a total: the findings section says
     * how many of how many it is printing, every time, including when those two numbers are equal.
     * CLAUDE.md §7 -- four completeness claims in this project have described a subset as the whole.
     *
     * THE SECTIONS THE OWNER DECIDES ON ARE THE ONES THAT ARE PRINTED EVEN WHEN THEY ARE EMPTY:
     * the unclassified bucket, the blind spots and the read-only control. A section that disappears
     * when it is zero reads as a clean bill of health, and it is not one.
     *
     * @param  array<string, mixed>  $report  as `sweep()` returns it
     */
    public static function render(array $report, int $findingLimit = 50): string
    {
        $out = [];
        $out[] = 'GAP-392 RETRO-VALIDATION SWEEP -- REPORT ONLY, NOTHING WAS WRITTEN';
        $out[] = str_repeat('=', 97);
        $out[] = '';
        $out[] = 'The question: of the theme settings ALREADY STORED, which would the CURRENT';
        $out[] = 'ThemeSettingValidator refuse? The validator gates WRITES and never retro-validates, so';
        $out[] = 'J43\'s `T` disposition is true of writes made since it landed and is unmeasured on any';
        $out[] = 'database that predates it. This is the measurement, and it is not a remediation: the';
        $out[] = 'owner chose report-only and a migration is a decision they have not taken.';
        $out[] = '';
        $out[] = 'read-only control on the corpus handle : ' . (string) ($report['latch'] ?? '(not stated)');
        $out[] = '';
        $out[] = 'ROWS';
        $out[] = sprintf('  rows read                  %d', (int) $report['rows']);
        $out[] = sprintf('  rows the rule would refuse  %d', (int) $report['refused']);
        $out[] = sprintf('  rows it could not judge     %d   <- not clean and not refused; its own outcome',
            count((array) $report['errors']));
        $out[] = sprintf('  rows on the store\'s ACTIVE theme  %d   (a row on another theme is stored, never rendered)',
            (int) $report['onActiveTheme']);
        $out[] = '';

        $out[] = 'BY KIND -- "would be refused" is not the same question as "is dangerous"';
        foreach ((array) $report['byKind'] as $kind => $count) {
            $out[] = sprintf('  %-14s %d', $kind, (int) $count);
        }
        $out[] = '';

        $out[] = 'BY REASON -- the validator\'s own sentences, not this instrument\'s';
        $out = array_merge($out, self::block((array) $report['byReason'], '(none)'));
        $out[] = '';

        $out[] = 'BY GAP-392 EXPRESSION SHAPE -- one refusal reason covers both, so they are re-asked';
        $out[] = 'of the rule as it stood before each round. See ThemeSettingRetroSweep::shapeOf().';
        $out = array_merge($out, self::block((array) $report['byShape'], '(no handler findings)'));
        $out[] = '';

        $out[] = 'BY REACH -- where the value is PRINTED, per the J43 census\'s own `T` entries';
        $out = array_merge($out, self::block((array) $report['byReach'], '(none)'));
        $out[] = '  "' . self::REACH_NOT_FOUND . '" is the absence of a FINDING, never the presence of';
        $out[] = '  safety: the computed-subscript sites below are why.';
        $out[] = '';

        $out[] = 'BY STORE -- store_id => affected rows';
        $out = array_merge($out, self::block((array) $report['byStore'], '(none)'));
        $out[] = '';

        $out[] = 'BY SETTING KEY -- name => affected rows';
        $out = array_merge($out, self::block((array) $report['bySetting'], '(none)'));
        $out[] = '';

        $out[] = '(store, theme) PAIRS THAT CANNOT PUBLISH OR ROLL BACK AT ALL';
        $out[] = '  ThemePublishingService::apply() re-validates a whole snapshot and refuses it entirely';
        $out[] = '  if any value fails, so one affected row blocks the pair.';
        $out = array_merge($out, self::block((array) $report['blockedSnapshots'], '(none)'));
        $out[] = '';

        $out[] = 'WHAT THIS INSTRUMENT COULD NOT CLASSIFY -- printed even when empty';
        $errors = (array) $report['errors'];
        if ($errors === []) {
            $out[] = '  (no row raised while being judged)';
        } else {
            foreach ($errors as $error) {
                $out[] = '  ' . (string) $error;
            }
        }
        $out[] = '';

        $map = (array) ($report['map'] ?? []);
        $out[] = 'THE REACHABILITY MAP\'S OWN BLIND SPOTS -- printed even when empty';
        $out[] = sprintf('  J43 `T` sites read: %d', (int) ($map['sites'] ?? 0));
        $out[] = '  computed subscripts (the name is assembled at render time, so no setting can be';
        $out[] = '  named for these sites):';
        foreach (((array) ($map['computedSubscriptSites'] ?? [])) ?: ['(none)'] as $site) {
            $out[] = '    ' . (string) $site;
        }
        $out[] = '  loop or object leaves whose source could not be traced to a setting:';
        foreach (((array) ($map['unresolvedLeafSites'] ?? [])) ?: ['(none)'] as $site) {
            $out[] = '    ' . (string) $site;
        }
        $out[] = '';

        $findings = (array) $report['findings'];
        $out[] = sprintf('FINDINGS -- printing %d of %d', min($findingLimit, count($findings)), count($findings));
        if ($findings === []) {
            $out[] = '  (none)';
        }

        foreach (array_slice($findings, 0, $findingLimit) as $finding) {
            $out[] = sprintf('  store %s / theme %s / %s  (%s bytes)%s',
                (string) ($finding['store_id'] ?? '?'),
                (string) ($finding['theme_id'] ?? '?'),
                (string) ($finding['name'] ?? '?'),
                (string) ($finding['bytes'] ?? '?'),
                ($finding['activeTheme'] ?? false) ? '  [ACTIVE THEME]' : '');
            $out[] = '      reason : ' . (string) ($finding['reason'] ?? '');
            $out[] = '      kind   : ' . (string) ($finding['kind'] ?? '');
            $out[] = '      shape  : ' . (string) ($finding['shape'] ?? '');
            $out[] = '      reach  : ' . (string) ($finding['reach'] ?? '');
            $out[] = '      value  : ' . (string) ($finding['excerpt'] ?? '');
        }

        if (count($findings) > $findingLimit) {
            $out[] = sprintf('  ... %d further findings not printed. The COUNTS above are over all %d.',
                count($findings) - $findingLimit, count($findings));
        }

        $out[] = '';
        $out[] = 'WHAT THIS REPORT DOES NOT SAY. It is a statement about the database it was pointed at and';
        $out[] = 'about nothing else. A sweep that has not read a given corpus makes no claim about that';
        $out[] = 'corpus, and a zero here is evidence only about the rows above.';
        $out[] = '';

        return implode("\n", $out) . "\n";
    }

    /**
     * One `label => count` block, or a stated placeholder when it is empty.
     *
     * @param  array<string, int>  $counts
     * @return list<string>
     */
    private static function block(array $counts, string $whenEmpty): array
    {
        if ($counts === []) {
            return ['  ' . $whenEmpty];
        }

        $lines = [];

        foreach ($counts as $label => $count) {
            $lines[] = sprintf('  %6d  %s', (int) $count, (string) $label);
        }

        return $lines;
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
