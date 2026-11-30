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
            'debug-bar',
            'dir-mismatch',
            'empty-content',
            'incomplete-sidecar',
            'lang-mismatch',
            'no-landmark',
            'no-title',
            'theme-mismatch',
            'wrong-route',
        ];
    }

    /**
     * @param  array  $sidecar  the decoded `<capture>.assert.json`
     * @param  string|null  $fileBeside  the PNG actually sitting beside it, when the caller knows
     * @return string[]  findings, each prefixed with one of reasons()
     */
    public static function of(array $sidecar, ?string $fileBeside = null): array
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

        if ((string) $observed['route'] !== (string) $claimed['surface']) {
            $findings[] = sprintf(
                'wrong-route: claims %s, the page was at %s',
                (string) $claimed['surface'],
                (string) $observed['route']
            );
        }

        if ($observed['landmarkFound'] !== true) {
            $findings[] = 'no-landmark: the content region was not in the document at all';
        } elseif ((int) $observed['contentInnerTextLen'] <= 0) {
            $findings[] = sprintf(
                'empty-content: the landmark rendered no text (innerText 0, textContent %d) '
                . '-- perfect chrome around an empty content area',
                (int) $observed['contentTextLen']
            );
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
}
