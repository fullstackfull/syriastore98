<?php

namespace Tests\Support\Evidence;

/**
 * P2.5-B-02 -- THE PER-CAPTURE ASSERTION'S COMPARATOR.
 * =================================================================================================
 *
 * A capture-time sidecar (`<capture>.assert.json`, written by
 * `docs/development/phase-2.5/tools/capture-assertion.cjs`) carries what the page SAID about
 * itself at the moment the PNG was taken: the landed route, the document title, the rendered text
 * of the content landmark, and the theme, direction, locale and debug-bar state the render was in.
 * This class turns one such sidecar into a list of findings.
 *
 * It is deliberately pure -- no filesystem, no image decoding, no browser -- because the three
 * integrity gates this joins all failed in the same way at least once: by passing while checking
 * nothing. A comparator that needs a running server cannot be driven in the unit suite, and a gate
 * nobody drives is the "silent guard filed as a green release gate" this repository has recorded.
 *
 * WHY EACH RULE EXISTS. Every one is a measured counterexample on this project, not a schema idea:
 *
 *   wrong-route    nine routes the harness principal could not open answered `redirect()->back()`
 *                  with HTTP 200 and were photographed as the DASHBOARD; and four WooCommerce
 *                  captures were pictures of `/webhook/create`.
 *   empty-content  `layouts/app.blade.php` holds ZERO `$slot` references and emits content with
 *                  `@yield('content')`, so a view in the `<x-*-layout>` shape rendered perfect
 *                  chrome around an empty content area at HTTP 200 in all four combinations.
 *                  Two lengths are carried because the variant panel measured 17,186 characters
 *                  of `textContent` against an `innerText` of ZERO -- a check over `textContent`
 *                  alone calls that screen populated.
 *   no-landmark    a 404 page renders no admin chrome at all, which reads as a broken harness
 *                  rather than as an absent route unless the landmark is reported separately.
 *   theme-mismatch the admin theme is a SETTING, not `prefers-color-scheme`, so a "dark" pass can
 *                  silently measure the light theme and read as a pass.
 *   debug-bar      with `APP_DEBUG` on a contrast harness reports phantom findings on
 *                  `span.phpdebugbar-badge`, and the count of them is however many badges the bar
 *                  happens to show -- so the SETTING is the control and the count is observed.
 *
 * `reasons()` is the closed set, and `CaptureAssertionVerdictTest` drives every member of it, so a
 * rule that cannot bite shows up as a test failure rather than as reassuring prose.
 */
final class CaptureAssertionVerdict
{
    /** Every finding this comparator can emit, sorted. A finding outside this set is a bug. */
    public static function reasons(): array
    {
        return [
            'bad-status',
            'capture-name-mismatch',
            'content-shrank',
            'debug-bar',
            'dir-mismatch',
            'empty-content',
            'incomplete-sidecar',
            'lang-mismatch',
            'no-landmark',
            'no-title',
            'theme-mismatch',
            'theme-pair-divergence',
            'wrong-route',
        ];
    }

    /**
     * THE TWO TOLERANCES ARE BOUNDED BY MEASUREMENT, NOT PICKED, AND BOTH BOUNDS ARE RECORDED.
     *
     * A tolerance cannot be *derived* to a unique value from data. What data can do is bound it
     * from both sides, and these are the readings that do (2026-12-01,
     * `evidence/sweep-determinism-2026-12-01/`):
     *
     *   LEGITIMATE VARIATION, the lower bound: **0**. Eight surfaces x three runs of the settled
     *   sweep, same tree, same combination -- `contentInnerTextLen` identical every time, to the
     *   character: 576, 322, 2346, 1567, 1371, 6987, 802, 170. Not "small"; zero. Five further
     *   surfaces re-driven hours later came back identical too (1331, 1052, 474, 113), the fifth
     *   being the contaminated baseline described below.
     *
     *   THE DEFECT, the upper bound: the smallest one actually observed is **8.95% / 210
     *   characters** (`/dashboard`, 2136 against 2346) and the largest **50% / 288 characters**
     *   (`/customer`, 288 against 576). A third, found in the committed evidence itself, is
     *   **82 characters** (`/support_ticket`, 92 against a settled 174).
     *
     * So the gate must sit above 0 and below 8.95% / 82 characters. It is set at **5% AND 16
     * characters** -- both must be exceeded. The percentage keeps it proportionate on a 7,000
     * character kanban board; the absolute floor stops a 5% rule from firing on a 170-character
     * surface where 5% is eight characters and a pluralisation or a changed digit could cross it.
     * 16 is five times more sensitive than the smallest defect observed (82) and larger than any
     * single-token difference this fixture can produce. Both numbers are stated so a later reader
     * can tighten them against new readings rather than re-derive them from nothing.
     *
     * AND IT IS ASYMMETRIC, WHICH IS THE DEFECT'S OWN SHAPE. The failure is content MISSING: a
     * capture photographed before its ajax arrived. Content being ADDED is ordinary work on an
     * operator screen. So a reading above the baseline is never a finding, which removes most of
     * the false-positive surface for free -- and it is why `/support_ticket` growing from a
     * contaminated 92 to a correct 174 passes rather than reddening.
     */
    private const SHRINK_FRACTION = 0.05;

    private const SHRINK_ABSOLUTE = 16;

    /**
     * @param  array  $sidecar  the decoded `<capture>.assert.json`
     * @param  string|null  $fileBeside  the PNG actually sitting beside it, when the caller knows
     * @param  array<string, int>|null  $baseline  capture file name => the `contentInnerTextLen`
     *                                             a SETTLED run of that same cell produced. Keyed
     *                                             by the capture's own name, which already carries
     *                                             surface AND combination -- measured as necessary
     *                                             rather than assumed: the same surface reads 92
     *                                             in `light-en` and 183 in `dark-ar`
     *                                             (`/support_ticket`), and 474 against 358
     *                                             (`/support-access`), so a baseline keyed on the
     *                                             surface alone would refuse every Arabic cell.
     * @return string[]  findings, each prefixed with one of reasons()
     */
    public static function of(array $sidecar, ?string $fileBeside = null, ?array $baseline = null): array
    {
        $claimed = is_array($sidecar['claimed'] ?? null) ? $sidecar['claimed'] : [];
        $observed = is_array($sidecar['observed'] ?? null) ? $sidecar['observed'] : [];

        /*
         * A MISSING FIELD IS A FINDING, NEVER A PASS. Each rule below needs its own field, so an
         * absent one would simply skip the rule -- which is exactly how a gate passes while
         * checking nothing. The required set is named once, here, and judged before anything else.
         */
        $required = [
            'claimed.surface' => $claimed['surface'] ?? null,
            'claimed.theme' => $claimed['theme'] ?? null,
            'claimed.dir' => $claimed['dir'] ?? null,
            'claimed.lang' => $claimed['lang'] ?? null,
            'observed.route' => $observed['route'] ?? null,
            'observed.status' => $observed['status'] ?? null,
            'observed.title' => $observed['title'] ?? null,
            'observed.landmarkFound' => $observed['landmarkFound'] ?? null,
            'observed.contentTextLen' => $observed['contentTextLen'] ?? null,
            'observed.contentInnerTextLen' => $observed['contentInnerTextLen'] ?? null,
            'observed.htmlDir' => $observed['htmlDir'] ?? null,
            'observed.htmlLang' => $observed['htmlLang'] ?? null,
            'observed.debugbarRoots' => $observed['debugbarRoots'] ?? null,
        ];
        /* `dataSsTheme` is legitimately null on a light render, so its KEY must be present rather
           than its value non-null -- the one field where absence and a null reading differ. */
        $missing = array_keys(array_filter($required, fn ($v) => $v === null));
        if (! array_key_exists('dataSsTheme', $observed)) {
            $missing[] = 'observed.dataSsTheme';
        }
        if ($missing) {
            sort($missing);

            return ['incomplete-sidecar: no reading for ' . implode(', ', $missing)];
        }

        $findings = [];

        if ($fileBeside !== null && ($sidecar['capture'] ?? null) !== $fileBeside) {
            $findings[] = sprintf(
                'capture-name-mismatch: the sidecar names "%s" but sits beside "%s"',
                (string) ($sidecar['capture'] ?? ''),
                $fileBeside
            );
        }

        if ((int) $observed['status'] < 200 || (int) $observed['status'] >= 400) {
            $findings[] = 'bad-status: HTTP ' . (int) $observed['status'];
        }

        /*
         * A FRAGMENT'S `surface` IS A SLUG, NOT A ROUTE, so it names its HOST route separately.
         *
         * `measure-merchant-admin-sweep.cjs` photographs whole pages and its `claimed.surface` IS
         * the route. `shoot-fragments.cjs` photographs a clipped container reached by driving a
         * host page, so its surface is `x-datatable` and the page it was taken on is `/product`.
         * MEASURED 2026-12-01, when sidecars were first wired into the fragment harness: all 106
         * captures read `wrong-route: claims x-datatable, the page was at /product`, i.e. the
         * comparator was right to complain and was comparing the wrong two things.
         *
         * `claimed.route` wins when present; `claimed.surface` remains the comparison for a page
         * capture, so no page sidecar changes meaning. The slug is still checked -- against the
         * capture's own filename, above -- so a fragment cannot claim a surface it is not named
         * for.
         */
        $claimedRoute = (string) ($claimed['route'] ?? $claimed['surface']);

        if ((string) $observed['route'] !== $claimedRoute) {
            $findings[] = sprintf(
                'wrong-route: claims %s, the page was at %s',
                $claimedRoute,
                (string) $observed['route']
            );
        }

        /*
         * A FRAGMENT MAY LEGITIMATELY HAVE NO TEXT, AND THE HARNESS ALREADY KNOWS WHY.
         *
         * `shoot-fragments.cjs`'s arrival test states it: "a status cell is a switch and a badge,
         * so counting its characters measures nothing about whether it rendered". MEASURED
         * 2026-12-01: `customer-status-toggle` and `customer-status-toggle-off` capture at
         * `chars=0` in all four combinations -- correctly -- and this rule, written for a PAGE,
         * refused all eight.
         *
         * So a sidecar that carries a `visibleControls` reading gets the SAME widening the harness
         * applies: present means text OR a visible control. A container with NEITHER still fails,
         * which is the whole point. A PAGE sidecar carries no such key and is judged exactly as
         * before -- `layouts/app.blade.php`'s `@yield('content')` emptiness is still refused,
         * because a page with no text and a sidebar full of links is not a fragment.
         */
        $controls = $observed['visibleControls'] ?? null;
        $hasText = (int) $observed['contentInnerTextLen'] > 0;
        $hasControl = is_int($controls) && $controls > 0;

        if ($observed['landmarkFound'] !== true) {
            $findings[] = 'no-landmark: the content region was not in the document at all';
        } elseif (! $hasText && ! ($controls !== null && $hasControl)) {
            $findings[] = sprintf(
                'empty-content: the landmark rendered no text (innerText 0, textContent %d'
                . ($controls === null ? '' : ', visible controls %d')
                . ') -- perfect chrome around an empty content area',
                (int) $observed['contentTextLen'],
                ...($controls === null ? [] : [(int) $controls])
            );
        }

        /*
         * THE RULE `empty-content` CANNOT REACH, AND THE READING THAT PROVED IT.
         *
         * `empty-content` compares `contentInnerTextLen` against ZERO, so it admits any capture
         * with some text on it. Measured: `/customer` was photographed twice in three identical
         * runs with its ajax grid EMPTY -- 16 controls instead of 37 -- and its sidecar read
         * `contentInnerTextLen: 288` against the populated render's 576. Both are greater than
         * zero. The landed route, the title, the theme, the direction and the landmark were all
         * correct. **Every check this comparator made was satisfied by a photograph of an empty
         * grid**, which is why re-capturing an evidence base under the gate as it stood would not
         * have caught this class at all.
         *
         * Zero is the only threshold available without a per-surface expectation. A surface's own
         * previous settled reading is that expectation, and it is the comparison with information
         * in it.
         *
         * NO BASELINE ENTRY IS NOT A PASS AND NOT A FINDING -- IT IS AN ABSENCE, and the caller
         * reports it. A first capture of a new surface has nothing to compare against, and
         * inventing a finding for it would make every new surface red on the day it is added;
         * treating it as a pass silently would let the coverage rot. `verify-capture-assertions.php`
         * counts and prints the unbaselined cells, the same way it already refuses to let
         * unasserted captures pass quietly.
         *
         * THIS RULE CANNOT TELL CAUSE FROM MAGNITUDE, AND THE PATTERN ACROSS A SURFACE'S FOUR
         * CELLS IS WHAT DOES. A capture can be short because it was taken too early, or because
         * the surface has since GAINED content -- and the second stopped being hypothetical within
         * hours of this rule landing. Measured over the committed evidence base: 11 cells refused,
         * and the shape sorts them. A RACE HITS A STRICT SUBSET of a surface's four cells, because
         * it is timing: `order`, `product` and `stock_reports` were short in `dark-en` only, with
         * their other three cells identical to the character; `category` and `menus` in `light-ar`
         * only. A SOURCE CHANGE HITS ALL FOUR IN LOCALE-CONSISTENT PAIRS: `merchant_help` grew by
         * exactly 101 in both English cells and exactly 86 in both Arabic ones, which timing
         * cannot produce -- commit `7661d8ede` had wired four published troubleshooting articles
         * onto that screen. Seven races, four legitimate. The triage rule is in
         * `evidence/capture-baseline/README.md`; do not try to encode it here, because a rule that
         * guessed cause would be wrong in exactly the cases that matter.
         *
         * THE BASELINE MUST COME FROM A SETTLED RUN, AND THE OBVIOUS SOURCE IS CONTAMINATED.
         * Seeding it from the 244 sidecars committed on 2026-12-01 would bake the defect in:
         * `/support_ticket light-en` reads 92 there against a settled 174, so that cell's
         * expectation would be 47% too low and the gate permanently lenient on it. Because the
         * rule is asymmetric that is a failure to CATCH rather than a false alarm -- the safe
         * direction -- but it is still wrong, and it is why the baseline is generated by a
         * documented command from a run taken after the settle fix.
         */
        if (is_array($baseline)) {
            $name = (string) ($sidecar['capture'] ?? '');
            $was = $baseline[$name] ?? null;

            /*
             * NO `$was > 0` GUARD, BECAUSE IT WAS PROVABLY INERT AND A DEAD GUARD IS WORSE THAN
             * NONE. The first draft carried one; the mutant that removed it SURVIVED, and the
             * arithmetic says why: with a baseline of zero or less, `$lost` is `$was - $now` and
             * `$now` is never negative, so `$lost` cannot reach a positive threshold and the rule
             * cannot fire. The property this rule needs -- that a zero baseline is not an
             * expectation -- holds by construction rather than by a check, and
             * `test_a_baseline_of_zero_is_not_treated_as_an_expectation` pins it so that a later
             * change of direction cannot quietly take it away.
             */
            if (is_int($was)) {
                $now = (int) $observed['contentInnerTextLen'];
                $lost = $was - $now;

                if ($lost >= self::SHRINK_ABSOLUTE && $lost >= (int) ceil($was * self::SHRINK_FRACTION)) {
                    $findings[] = sprintf(
                        'content-shrank: the landmark rendered %d characters where a settled run of '
                        . 'this same cell produced %d -- %d fewer, %.1f%% short. Every other rule '
                        . 'here passes on this capture, so it is the shape of a page photographed '
                        . 'before its content arrived rather than a broken one',
                        $now,
                        $was,
                        $lost,
                        $was > 0 ? ($lost / $was) * 100 : 0
                    );
                }
            }
        }

        if (trim((string) $observed['title']) === '') {
            $findings[] = 'no-title: the document carried no title';
        }

        $wantDark = strtolower((string) $claimed['theme']) === 'dark';
        $isDark = ($observed['dataSsTheme'] ?? null) === 'dark';
        if ($wantDark !== $isDark) {
            $findings[] = sprintf(
                'theme-mismatch: claims %s, data-ss-theme read %s',
                strtolower((string) $claimed['theme']),
                $observed['dataSsTheme'] === null ? 'null' : '"' . $observed['dataSsTheme'] . '"'
            );
        }

        if ((string) $observed['htmlDir'] !== (string) $claimed['dir']) {
            $findings[] = sprintf(
                'dir-mismatch: claims %s, the document read %s',
                (string) $claimed['dir'],
                (string) $observed['htmlDir']
            );
        }

        /* The host writes a bare subtag (`ar`, `en`); a regional spelling still has to agree on
           the language, so the comparison is on the subtag rather than the whole tag. */
        $langOf = fn (string $tag) => strtolower(explode('-', trim($tag))[0]);
        if ($langOf((string) $observed['htmlLang']) !== $langOf((string) $claimed['lang'])) {
            $findings[] = sprintf(
                'lang-mismatch: claims %s, the document read %s',
                (string) $claimed['lang'],
                (string) $observed['htmlLang']
            );
        }

        if ((int) $observed['debugbarRoots'] !== 0) {
            $findings[] = sprintf(
                'debug-bar: %d .phpdebugbar root(s) in the document -- APP_DEBUG was on, '
                . 'so this capture is of a page the product does not serve',
                (int) $observed['debugbarRoots']
            );
        }

        return $findings;
    }
    /**
     * THE PER-SURFACE FLOOR THAT NEEDS NO BASELINE -- `P2.5-B-02`'s remaining gap.
     * =============================================================================================
     *
     * `content-shrank` compares a cell against a SETTLED EARLIER RUN, so it covers captures taken
     * from now on and leaves two populations unchecked: the 2,558 captures already in the matrix,
     * which carry no sidecar at all, and the first capture of any new surface. For those, the only
     * available threshold is `empty-content`'s zero -- and the measured defect this whole rule
     * family exists for passed that comfortably: `/customer` was photographed with its ajax grid
     * EMPTY, read `contentInnerTextLen: 288` against the populated 576, and satisfied every check
     * the comparator made. Route, title, theme, direction and landmark were all correct.
     *
     * THE FLOOR IS THE SURFACE'S OWN FOUR CELLS, AND THE PREMISE WAS MEASURED BEFORE THE RULE WAS
     * WRITTEN -- over the 244 committed sidecars of `merchant-admin-sweep-2026-12-01`:
     *
     *     THEME pairs (light vs dark, same locale): 117 of 122 IDENTICAL TO THE CHARACTER
     *     LOCALE pairs (en vs ar, same theme):        4 of 122 identical
     *
     * Theme does not change content length; locale does. So a divergence inside a THEME pair cannot
     * be a locale effect, and -- both cells coming from the same run on the same tree -- cannot be
     * a source change either. That confound is precisely what the baseline rule has to triage by
     * hand, and the docblock above forbids encoding that triage. This rule has no cause to guess:
     * it reports that two renders which should be the same length are not.
     *
     * IT REPRODUCES THE BASELINE RULE'S RACE FINDINGS WITH NO BASELINE. The five divergent theme
     * pairs in that sweep are exactly the five races `content-shrank` names from baseline
     * comparison -- `order`, `product`, `stock_reports` short in `dark-en`; `category` and `menus`
     * in `light-ar`. Five of five.
     *
     * WHY THE LOCALE PAIR IS NOT COMPARED, stated because it looks like a free extra check: only 4
     * of 122 locale pairs are identical and legitimate divergence reaches 73.6% (`stock_reports`,
     * 160 against 606). Comparing them would refuse nearly every surface in the evidence base,
     * which is how a gate gets switched off rather than fixed.
     *
     * THE THRESHOLD IS BOUNDED FROM BOTH SIDES BY THE SAME READINGS. Legitimate variation: **0**
     * (117 of 122 identical). Smallest real defect: **78 characters / 52.3%** (`menus light-ar`, 71
     * against 149). It reuses `content-shrank`'s 5% AND 16 characters, which sits inside that
     * window with room at both ends and is nearly five times more sensitive than the smallest
     * defect observed. Both limbs must be exceeded, so a changed digit on a short surface cannot
     * fire it.
     *
     * NOT ASYMMETRIC, UNLIKE `content-shrank`, AND THE REASON IS THE SHAPE OF THE EVIDENCE. There
     * the baseline is privileged -- it is the settled reading, so only a FALL is a finding and
     * growth is ordinary work. Here neither cell is privileged: both come from the same run, and
     * which of the two is wrong is not knowable from the lengths. So the finding names both
     * readings and says they disagree, leaving the triage to the reader with the information in
     * front of them. Measured consequence: `category` and `menus` are reported with the LIGHT cell
     * short, `order`, `product` and `stock_reports` with the DARK cell short, and an asymmetric
     * rule would have had to choose a direction and missed one group or the other.
     *
     * A HALF PAIR IS AN ABSENCE. A surface captured in one theme only has nothing to compare, and
     * inventing a finding would redden every single-combination fragment -- the same disposition
     * `content-shrank` takes for an unbaselined cell.
     *
     * PURE, like the rest of this class: it takes the lengths, not the files.
     *
     * @param  array<string, int>  $lengths  capture file name => `observed.contentInnerTextLen`,
     *                                       for every cell the caller holds. Names are parsed as
     *                                       `<surface>__<theme>-<lang>.png`; anything that does not
     *                                       match that shape is left alone rather than guessed at.
     * @return string[]  findings, each prefixed with `theme-pair-divergence`
     */
    /**
     * Parse a capture filename into its theme-pair coordinates under EITHER naming scheme this
     * repository writes, or null if it is neither.
     *
     *   `<surface>__<light|dark>-<lang>.png`    the older scheme, e.g. `product_list__dark-ar.png`
     *   `<surface>__<lang>_<dir>_<theme>.png`   the current `__<combo>` scheme, e.g.
     *                                           `x-datatable__en_ltr_dark.png`
     *
     * A capture-name reader keyed on ONE spelling is the hazard CLAUDE.md records for the evidence
     * tree ("the capture naming is not one scheme either"). The theme-pair floor parsed only the
     * first scheme, so it formed ZERO pairs from `frag-unfiltered-2026-12-01`'s 133 current-scheme
     * captures and failed its own premise -- the same directory the census already reads in both
     * schemes (capture-assertion gate, `P2.5-B-02`, 2026-12-07). The locale carries the writing
     * direction (`en_ltr`), so a left-to-right and a right-to-left cell of one language never pair.
     *
     * @return array{surface: string, locale: string, theme: string}|null
     */
    public static function themePairCoordinates(string $capture): ?array
    {
        if (preg_match('/^(.+)__(light|dark)-([a-z]{2})\.png$/', $capture, $m)) {
            return ['surface' => $m[1], 'locale' => $m[3], 'theme' => $m[2]];
        }

        if (preg_match('/^(.+)__([a-z]{2})_(ltr|rtl)_(light|dark)\.png$/', $capture, $m)) {
            return ['surface' => $m[1], 'locale' => $m[2] . '_' . $m[3], 'theme' => $m[4]];
        }

        return null;
    }

    public static function acrossThemePairs(array $lengths): array
    {
        $cells = [];

        foreach ($lengths as $capture => $length) {
            if (! is_int($length)) {
                continue;
            }

            $coord = self::themePairCoordinates((string) $capture);
            if ($coord === null) {
                continue;
            }

            $cells[$coord['surface'] . '|' . $coord['locale']][$coord['theme']] = ['capture' => (string) $capture, 'len' => $length];
        }

        ksort($cells);
        $findings = [];

        foreach ($cells as $key => $pair) {
            if (! isset($pair['light'], $pair['dark'])) {
                continue;   // a half pair is an absence, not a pass and not a finding
            }

            $light = $pair['light']['len'];
            $dark = $pair['dark']['len'];
            $high = max($light, $dark);
            $lost = abs($light - $dark);

            if ($high <= 0 || $lost <= self::SHRINK_ABSOLUTE) {
                continue;
            }

            if ($lost / $high <= self::SHRINK_FRACTION) {
                continue;
            }

            [$surface, $lang] = explode('|', (string) $key, 2);

            $findings[] = sprintf(
                'theme-pair-divergence: %s [%s] renders %d characters light and %d dark '
                . '(%d apart, %.1f%%) -- theme does not change content length, so one of the two '
                . 'cells is under-populated; re-take both and compare',
                $surface,
                $lang,
                $light,
                $dark,
                $lost,
                $lost / $high * 100
            );
        }

        return $findings;
    }

}
