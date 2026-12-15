#!/usr/bin/env node
/**
 * GAP-095 / P03-A-04 — STOREFRONT KEYBOARD OPERABILITY, MEASURED IN A REAL BROWSER.
 * =================================================================================================
 *
 * The row's first clause is "measure keyboard operability of the storefront (tab order, focus
 * visibility, operable controls) and record it". `StorefrontKeyboardOperabilityTest` closed three
 * WCAG failures in the markup; none of the three is this. A skip link that is first in the DOM is
 * not a measured TAB ORDER, a focus ring that is declared in a stylesheet is not a ring that is
 * VISIBLE against the thing it is drawn on, and no source assertion can see a <div> that responds
 * to a click and not to Enter.
 *
 * WHAT ONLY A BROWSER CAN ANSWER HERE, and why each needs a real one:
 *
 *   A  TAB ORDER. The sequence is produced by the engine from the DOM, `tabindex`, `display`,
 *      `visibility`, `inert` and the shape of the layout. It is not readable from markup, and in
 *      RTL IT IS NOT A MIRROR OF THE LTR ANSWER — a row that reads correctly left-to-right can tab
 *      in a sequence that makes no sense right-to-left. Measured by pressing Tab, not by listing
 *      selectors.
 *
 *   B  FOCUS VISIBILITY. `:focus-visible` only matches for KEYBOARD focus, so `element.focus()`
 *      from script does not test it — the ring has to be reached by Tab. And the test is not "is a
 *      rule declared" but "does the indicator differ from the unfocused state AND clear 3:1
 *      against what it is drawn on" (WCAG 1.4.11). Tailwind's own `outline-none` is
 *      `outline: 2px solid transparent`: present, inherited, and invisible.
 *
 *   C  OPERABLE CONTROLS. An element that responds to a click but cannot be reached or activated
 *      from the keyboard is only visible as such once the handlers and the computed cursor are in
 *      the live DOM.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE SCRIPTS ARE KEPT. THIS IS THE OPPOSITE DECISION FROM THE MERCHANT-PANEL HARNESS.
 * ------------------------------------------------------------------------------------------------
 *
 * `check-settings-guidance-live.cjs` strips `<script>` because the settings page's own AJAX deletes
 * the panel on failure. Doing that here would destroy the measurement rather than enable it: every
 * storefront layout loads `themes/<theme>/assets/js/tailwind.js`, the runtime JIT CDN, and
 * CLAUDE.md §6 records 270-294 rules injected INLINE AT RUNTIME on a rendered page. A utility beats
 * the theme stylesheet on source order at equal specificity, so a ring colour read without Tailwind
 * is read against a cascade no shopper ever sees. So scripts run, `themes/` and `public/` are both
 * served locally, and INJECTED TAILWIND RULES ARE A PREMISE — asserted per page before a single
 * colour is read.
 *
 * NO EGRESS. The only external reference in any of the four layouts is the Google Fonts stylesheet
 * (`fonts.googleapis.com`, one `<link>` in each). Every request to a host other than the local
 * origin is ABORTED, which makes the run deterministic and keeps it offline; a substituted font
 * changes glyph metrics, not colour, tab order or operability, so nothing measured here depends on
 * it. The abort count is reported so a silent change of that fact is visible.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS — it fails loudly rather than reporting a clean pass without them
 * ------------------------------------------------------------------------------------------------
 *
 *   - node with a resolvable Playwright (PLAYWRIGHT env var, a global install, or node_modules);
 *   - php on PATH: the captures come from `StorefrontKeyboardMeasurementTest`, which asserts the
 *     landed path, the theme and the direction of every one of them before writing it out.
 *
 * BOTH APPEARANCES, SINCE 2026-11-30. The first version measured one -- see `APPEARANCES`, which
 * records why that made `GAP-300`'s figure a light-mode figure that did not say so, and what the
 * dark row sets. Every finding is attributed to an appearance in the per-page table and totalled
 * per appearance at the end, because one combined number cannot answer "is dark worse".
 *
 * ------------------------------------------------------------------------------------------------
 *  A RADIO GROUP HAS ONE TAB STOP, AND THE EXCUSE FOR THAT IS MEASURED RATHER THAN ASSERTED.
 * ------------------------------------------------------------------------------------------------
 *
 * Added 2026-12-01. 12 of the then-16 UNREACHED findings were `input#bank_transfer`, a radio in
 * checkout's `payment_setting_id` group, on all 12 checkout pages. The engine gives a radio group
 * ONE tab stop -- the checked member, or the first when none is checked -- and moves between
 * members with the arrow keys. WCAG 2.1.1 is satisfied by that, so Tab skipping a non-tab-stop
 * member is the engine being RIGHT, exactly as it was right about the closed language dropdown's
 * `display:none` links (which "invented 180 findings" and are excluded for the same reason).
 *
 * THE DANGER IS OBVIOUS AND IS GUARDED: an exclusion keyed on `type="radio"` would make the
 * FIGURE smaller rather than the INSTRUMENT truer, and it would hide a real keyboard trap -- a
 * group whose arrow keys do nothing is reachable in exactly one of its options. So for every
 * group with a skipped member the group's own tab stop is focused and a REAL ArrowDown is pressed
 * through the browser; the stop is excused only when focus lands on a DIFFERENT member of the SAME
 * group. Unproven groups keep their findings in UNREACHED.
 *
 * MEASURED IN BOTH DIRECTIONS on the 12 checkout pages (`SS_SF_ONLY=checkout`): with `ArrowDown`,
 * unreached 0 and roving-radio 12; with the press changed to `PageDown` -- a key no radio group
 * answers -- unreached 12 and roving-radio 0. So the classification follows the measurement and
 * not the markup.
 *
 * The conformant stops are counted and PRINTED under their own heading, never folded into the
 * FINDINGS line and never added to the exit-code sum. Over the full run this isolated the four
 * findings the radios had been hiding: greentic's home `div "Next slide"`, a Swiper control with a
 * tabindex that Tab never reaches, on all four of that theme's home pages.
 *
 * ------------------------------------------------------------------------------------------------
 *  A COMPUTED STYLE READ IN THE SAME TICK AS THE TAB PRESS IS THE START OF A TRANSITION.
 * ------------------------------------------------------------------------------------------------
 *
 * Added 2026-12-01, and it RE-BASES EVERY FOCUS-VISIBILITY FIGURE THIS HARNESS HAS PUBLISHED.
 *
 * The product-detail tab strip carries Tailwind's `transition-all duration-300`, so `outline-color`
 * is ANIMATED from `outline-none`'s transparent to the focus layer's ring. Measured on
 * `storefront-product-stylique-en`, same page, same press:
 *
 *   immediately after Tab   outline: solid 2px rgba(0, 0, 0, 0)     <- transparent
 *   600 ms later            outline: solid 2px rgb(79, 119, 192)    <- the ring, as declared
 *
 * So the ring IS painted and `storefront-keyboard.css` IS winning the cascade. This harness was
 * reporting `no-indicator` for controls whose markup is correct, evenly across all four
 * appearance/locale combinations -- which is why the figure looked systematic rather than like an
 * artefact, and why a lane sent to "fix 48 missing focus indicators" would have edited correct
 * views. 16 of the 48 were a close control, 32 were that tab strip.
 *
 * THE SETTLE IS ONE-SIDED, BOUNDED AND COUNTED. It re-reads only when the first read shows no
 * VISIBLE indicator, so it can remove an artefact and can never invent or soften a finding; it
 * waits that element's own `transition-duration` plus a frame, capped at 400 ms, rather than
 * sleeping on every press; and `settleRescued` is printed on its own line, because a silent
 * correction to an instrument is indistinguishable from the instrument getting quieter.
 *
 * BOTH WAYS THE ARTEFACT PRESENTS, AND THE FIRST VERSION CAUGHT ONE: an element whose `outline`
 * property is absent mid-transition reads as NO colour, while one animating from transparent reads
 * as a colour with alpha 0, which parses. Keying the settle on `!indicatorColour(...)` rescued the
 * first group and left the second untouched -- a half-fix that read as a result until the
 * by-subject tally showed which group had moved.
 *
 * usage: node tests/Support/bin/check-storefront-keyboard-live.cjs
 *        SS_SF_SELFTEST=1 node ...   (positive control: must report failures)
 */

'use strict';

const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_SF_PORT || 8993);

/** WCAG 1.4.11 non-text contrast: a focus indicator is a UI component boundary. */
const MIN_INDICATOR_CONTRAST = 3.0;

/** Enough presses to leave any storefront header and reach content; pages here use 120-260. */
const MAX_TAB_PRESSES = Number(process.env.SS_SF_MAX_TABS || 420);

/**
 * BOTH APPEARANCES, AND THE SECOND ONE WAS MISSING UNTIL 2026-11-30.
 *
 * The first run of this harness measured ONE appearance -- the default. `front_end/partials/
 * appearance.blade.php` writes `data-ss-theme="auto"` when a shopper has chosen nothing, `auto`
 * means "follow `prefers-color-scheme`", and Playwright's default context is LIGHT. So
 * `GAP-300`'s "32 of 534 focus stops below 3:1" is a LIGHT-MODE figure, and the gap's own
 * reusable finding is that a contrast figure taken on one surface and recorded as a property of
 * the ring is how 32 failures sat behind a documented pass. Measuring one of two appearances and
 * reporting the number without the word "light" is the same mistake one level up.
 *
 * The dark row sets BOTH knobs, deliberately:
 *   - `colorScheme: 'dark'` -- the real `prefers-color-scheme` signal, which is what the design
 *     system's `auto` arm and Tailwind's own media-based `dark:` utilities respond to. The runtime
 *     JIT injects those utilities, so a context left light would keep painting the light ones.
 *   - `data-ss-theme="dark"` on the root after load -- the EXPLICIT arm, the one a shopper who
 *     used the appearance toggle gets. `public/css/storefront-appearance.css` and
 *     `store-syria-ds.css` each declare the two arms separately (`[data-ss-theme="dark"]` and
 *     `prefers-color-scheme` scoped to `[data-ss-theme="auto"]`), so setting both measures the
 *     state a dark-OS shopper who also chose dark is in, and leaves no arm unexercised between
 *     the two rows.
 *
 * THE PREMISE IS THAT THE PAGE REALLY RE-THEMED. `darkDidNotApply` compares the composited body
 * background of the two rows for the same capture and reports a FAILURE when they are equal --
 * because a dark run that silently rendered light would report the light answer twice and read as
 * "dark is clean", which is precisely the shape CLAUDE.md records for `GAP-272`'s "dark passes
 * throughout".
 */
/**
 * TWO OPT-IN KNOBS, ADDED TO SETTLE `GAP-302` AND LEFT IN PLACE AS CONTROLS.
 *
 * `SS_SF_ONLY=<substring>` measures only the captures whose filename contains it, so a single
 * surface can be re-measured in seconds instead of re-running all 60 pages. It narrows the run,
 * so a figure produced with it set is NOT the published figure -- the run prints the filter it
 * used for exactly that reason.
 *
 * `SS_SF_FREEZE_CAROUSEL=1` stops every Swiper instance's autoplay after load. It is OFF by
 * default, deliberately: the published measurement must be of the page as a shopper gets it. It
 * exists because `GAP-302`'s residual is on greentic's home page, where a ROTATING CAROUSEL
 * re-creates its slide DOM while the Tab walk is in progress -- so a stamped element can cease to
 * exist between the enumeration and the press that would have reached it, which is an instrument
 * artefact that looks exactly like a keyboard defect. Running the same captures with the knob on
 * and off is what tells the two apart.
 */
const ONLY = process.env.SS_SF_ONLY || '';
const FREEZE_CAROUSEL = process.env.SS_SF_FREEZE_CAROUSEL === '1';
/* DIAGNOSTIC ONLY. Adds the element's own `color`, the raw `outline` shorthand and the class list
   to every weak-indicator finding, so a reader can tell a ring that took a TOKEN from a ring that
   fell through to `currentColor`. It changes no classification and no total -- it only lengthens
   the `detail` string of findings that are already being reported. */
const EXPLAIN = process.env.SS_SF_EXPLAIN === '1' || process.env.SS_SF_EXPLAIN === '2';
const EXPLAIN_CASCADE = process.env.SS_SF_EXPLAIN === '2';
/* NEGATIVE CONTROL for the settle: with this set the harness reads the computed style in the same
   tick as the Tab press, which is what every figure published before 2026-12-01 did. It must
   reproduce the old numbers; if it does not, the settle is not what changed them. */
const NO_SETTLE = process.env.SS_SF_NO_SETTLE === '1';
/* NEGATIVE CONTROL for the column rule: the vertical-only test every figure before 2026-12-01
   used. It must reproduce the old order-inversion total exactly. */
const NO_COLUMNS = process.env.SS_SF_NO_COLUMNS === '1';
/* POSITIVE CONTROL for the column rule: injects a reversal INSIDE one column, which the rule must
   still report. A rule that only ever removes findings is indistinguishable from an exclusion. */
const ORDER_SELFTEST = process.env.SS_SF_ORDER_SELFTEST === '1';
/* POSITIVE CONTROL for the replaced-node split: makes one enumerated, visible, STILL-PRESENT
   control unreachable by Tab after stamping. It must stay in UNREACHED and must not be excused. */
const TRAP = process.env.SS_SF_TRAP === '1';
/* NEGATIVE CONTROL for the viewport-fixed rule: treats a fixed overlay as an in-flow element, which
   is what every figure before 2026-12-01 did. It must reproduce the 6 Arabic-only findings. */
const NO_FIXED = process.env.SS_SF_NO_FIXED === '1';
/* NEGATIVE CONTROL for the end-state re-test: reports an unreached stop as a finding without asking
   whether it was still a keyboard stop when the walk ended. EVERY RULE IN THIS INSTRUMENT GETS ONE,
   and this one was added because the full negative control read `unreached=0` on a run where the
   other three rules were off -- so the figure could not be attributed, and a rule with no negative
   control is indistinguishable from the instrument getting quieter. */
const NO_ENDSTATE = process.env.SS_SF_NO_ENDSTATE === '1';
const SETTLE_CAP_MS = Number(process.env.SS_SF_SETTLE_CAP || 1200);

const APPEARANCES = [
    { name: 'light', colorScheme: 'light', attr: null },
    { name: 'dark', colorScheme: 'dark', attr: 'dark' },
];

function playwright() {
    const candidates = [
        process.env.PLAYWRIGHT,
        'playwright',
        '/opt/node-tools/node_modules/playwright',
        path.join(REPO, 'node_modules/playwright'),
    ].filter(Boolean);

    for (const c of candidates) {
        try {
            return require(c);
        } catch (e) { /* next */ }
    }

    throw new Error('PRECONDITION: Playwright is not resolvable. Set PLAYWRIGHT=<path>.');
}

const MIME = {
    '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript',
    '.mjs': 'text/javascript', '.json': 'application/json', '.png': 'image/png',
    '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.svg': 'image/svg+xml',
    '.webp': 'image/webp', '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2',
    '.ttf': 'font/ttf', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json',
};

/**
 * `public/`, `themes/` and the capture directory.
 *
 * `themes/` IS SERVED FROM THE REPOSITORY ROOT, NOT FROM `public/`: the layouts build every theme
 * asset as `asset('themes/<theme>/assets/...')` while the files live at `themes/` beside `app/`,
 * and `public/themes` does not exist. Without this root the 477KB runtime Tailwind bundle 404s, the
 * page renders with the theme sheet alone, and every colour reading is against the wrong cascade.
 */
function serve(captureDir) {
    const roots = [
        { prefix: '/__capture/', dir: captureDir },
        { prefix: '/themes/', dir: path.join(REPO, 'themes') },
        { prefix: '/', dir: path.join(REPO, 'public') },
    ];

    const server = http.createServer((req, res) => {
        const url = decodeURIComponent(req.url.split('?')[0]);

        for (const root of roots) {
            if (!url.startsWith(root.prefix)) {
                continue;
            }
            const file = path.resolve(root.dir, url.slice(root.prefix.length));

            if (!file.startsWith(path.resolve(root.dir))) {
                break;
            }
            if (fs.existsSync(file) && fs.statSync(file).isFile()) {
                res.writeHead(200, {
                    'content-type': MIME[path.extname(file).toLowerCase()] || 'application/octet-stream',
                });

                /* The capture's asset origin is rewritten at serve time. `asset()` builds ABSOLUTE
                   urls from APP_URL (`http://localhost` under .env.testing), so without this every
                   stylesheet and the Tailwind bundle request port 80 and fail — which does not look
                   like a 404, it looks like a wall of contrast failures the capture invented. The
                   merchant-panel harness learned this the expensive way: 264 of 420 checks "failed"
                   with every colour rgb(0,0,0) on rgba(0,0,0,0). SCRIPTS ARE NOT STRIPPED HERE. */
                if (file.endsWith('.html')) {
                    res.end(
                        fs.readFileSync(file, 'utf8')
                            .split('http://localhost').join(`http://127.0.0.1:${PORT}`)
                            .split('https://localhost').join(`http://127.0.0.1:${PORT}`)
                    );

                    return;
                }

                res.end(fs.readFileSync(file));

                return;
            }
        }

        res.writeHead(404, { 'content-type': 'text/plain' });
        res.end('not found');
    });

    return new Promise((resolve) => server.listen(PORT, '127.0.0.1', () => resolve(server)));
}

function relativeLuminance([r, g, b]) {
    const f = (c) => {
        const s = c / 255;

        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
    };

    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
}

function contrast(a, b) {
    const [l1, l2] = [relativeLuminance(a), relativeLuminance(b)].sort((x, y) => y - x);

    return (l1 + 0.05) / (l2 + 0.05);
}

/** `[r,g,b,a]`, or null when the string names no colour. Alpha matters: transparent is a failure. */
function rgba(value) {
    const m = String(value).match(/(\d+(?:\.\d+)?)/g);

    if (!m || m.length < 3) {
        return null;
    }

    return [Number(m[0]), Number(m[1]), Number(m[2]), m.length > 3 ? Number(m[3]) : 1];
}

/* EXPORTED SO THE BAND READING CAN BE EXERCISED WITHOUT A BROWSER. The arithmetic half of this
   harness is pure: hand it the computed-style strings Chromium produces and it answers. The
   browser half needs Playwright, a built fixture and ten minutes, and this file is manual by
   design (`J78` asks the owner whether the Phase 03 harnesses become CI gates) -- so the half that
   CAN be asserted in the suite is, by `StorefrontKeyboardMeasurementTest`. That is the difference
   between a harness whose two-tone reading was written and one that has been seen to work. */
module.exports = {
    relativeLuminance, contrast, rgba, splitTopLevelCommas, shadowBands, indicatorBands,
    adjacentBandPairs,
};

/* ================================================================== the in-page instrument =====
   Injected once per page, so the enumeration, the "is it focusable" rule and the composited
   backdrop are one definition rather than three. */
const INSTRUMENT = String.raw`
window.__sfkb = (function () {
    var STAMP = 'data-ss-kb';

    function backdrop(node) {
        for (var n = node; n && n.nodeType === 1; n = n.parentElement) {
            var bg = getComputedStyle(n).backgroundColor;
            var m = String(bg).match(/[\d.]+/g);

            if (m && (m.length < 4 || Number(m[3]) > 0.05)) {
                return bg;
            }
        }

        return getComputedStyle(document.body).backgroundColor;
    }

    function rendered(e) {
        var cs = getComputedStyle(e);
        var r = e.getBoundingClientRect();

        return cs.display !== 'none' && cs.visibility !== 'hidden'
            && cs.opacity !== '0' && r.width > 0 && r.height > 0;
    }

    function describe(e) {
        var r = e.getBoundingClientRect();
        var cs = getComputedStyle(e);

        return {
            stamp: e.getAttribute(STAMP),
            tag: e.tagName.toLowerCase(),
            type: e.getAttribute('type') || null,
            id: e.id || null,
            cls: String(e.className || '').slice(0, 60),
            role: e.getAttribute('role') || null,
            tabindex: e.getAttribute('tabindex'),
            href: (e.getAttribute('href') || '').slice(0, 40) || null,
            /* AN ACCESSIBLE NAME, AND EVERY MECHANISM THAT REALLY SUPPLIES ONE. Two instrument
               gaps were found here by checking the markup instead of trusting the reading, and
               each would have become a page of invented WCAG findings:

                 - a logo link is named by its <img alt>, so textContent alone called three named
                   anchors per page nameless;
                 - A FORM CONTROL IS NAMED BY ITS <label for>, which is the PRIMARY mechanism and
                   was missing entirely. That produced 18 "nameless" findings -- #email, #password
                   and #remember on the login page of all three themes in both languages -- and
                   login.blade.php:35, :42 and :53 each carry a correct label-for. Tab,
                   the markup and the screen reader were all fine; the instrument was not. */
            name: (function () {
                var labelled = e.getAttribute('aria-labelledby');
                var byId = '';

                if (labelled) {
                    labelled.split(/\s+/).forEach(function (id) {
                        var t = id && document.getElementById(id);
                        byId += t ? ' ' + (t.textContent || '') : '';
                    });
                }

                var byLabel = '';

                if (e.id) {
                    var lbl = document.querySelector('label[for="' + CSS.escape(e.id) + '"]');
                    byLabel = lbl ? (lbl.textContent || '') : '';
                }

                if (!byLabel.trim() && e.closest) {
                    var wrap = e.closest('label');
                    byLabel = wrap ? (wrap.textContent || '') : '';
                }

                var img = e.querySelector ? e.querySelector('img[alt]') : null;
                var svgTitle = e.querySelector ? e.querySelector('svg title') : null;

                return (e.getAttribute('aria-label')
                    || byId.trim()
                    || byLabel.trim()
                    || (e.textContent || '').trim().replace(/\s+/g, ' ')
                    || (img ? img.getAttribute('alt') : '')
                    || (svgTitle ? svgTitle.textContent : '')
                    || e.getAttribute('title')
                    || (e.tagName === 'INPUT' ? (e.getAttribute('placeholder') || '') : '')
                    || '').trim().replace(/\s+/g, ' ').slice(0, 40);
            })(),
            /* A RADIO GROUP HAS ONE TAB STOP, NOT ONE PER MEMBER -- and the enumeration above
               counts members. The engine gives Tab the CHECKED member, or the first member when
               none is checked, and the arrow keys move inside the group; WCAG 2.1.1 is satisfied
               by that, and aria-activedescendant-style roving focus is the expected pattern. So
               a non-tab-stop member that Tab never reaches is CONFORMANT, not a defect -- but only
               if the arrow path really works, which is measured per group before any stop is
               excused (see provenRovingGroups in the Node half). These two fields only CLASSIFY; they excuse
               nothing on their own. */
            radioGroup: (function () {
                if (e.tagName !== 'INPUT' || String(e.getAttribute('type') || '').toLowerCase() !== 'radio') {
                    return null;
                }

                var gname = e.getAttribute('name');

                if (!gname) {
                    return null;        // a nameless radio is its own group of one
                }

                var scope = e.form || document;
                var members = Array.prototype.slice.call(
                    scope.querySelectorAll('input[type="radio"][name="' + CSS.escape(gname) + '"]')
                ).filter(function (mem) { return !mem.disabled && rendered(mem); });

                if (members.length < 2) {
                    return null;
                }

                var checked = members.filter(function (mem) { return mem.checked; });
                var stop = checked.length ? checked[0] : members[0];

                return { name: gname, isTabStop: stop === e, members: members.length };
            })(),
            top: Math.round(r.top + window.scrollY),
            left: Math.round(r.left),
            right: Math.round(r.right),
            width: Math.round(r.width),
            height: Math.round(r.height),
            /* OFF-SCREEN BUT STILL TABBABLE -- the finding the first run mis-described as a
               vertical inversion. A closed off-canvas panel translated past the viewport edge is
               RENDERED, so the engine keeps it in the tab order: focus leaves the visible page and
               a sighted keyboard user has no idea where it went (WCAG 2.4.3 and 2.4.7). Measured
               against the LAYOUT viewport, not the scroll position, because horizontal placement
               off the right edge is how every one of these is hidden. */
            offscreen: (r.right <= 0 || r.left >= window.innerWidth
                || r.bottom <= -window.scrollY),
            viewportWidth: window.innerWidth,
            outline: cs.outlineStyle + '|' + cs.outlineWidth + '|' + cs.outlineColor
                + '|' + cs.outlineOffset,
            /* HOW LONG THE PAINT TAKES TO ARRIVE. Read because a computed style taken in the
               same tick as the Tab press is the START of any transition, not the state the
               shopper sees -- see the settle step in the Node half. */
            transition: cs.transitionProperty + '|' + cs.transitionDuration
                + '|' + cs.transitionDelay,
            boxShadow: cs.boxShadow,
            borderColor: cs.borderTopColor + ' ' + cs.borderRightColor + ' '
                + cs.borderBottomColor + ' ' + cs.borderLeftColor,
            borderWidth: cs.borderTopWidth + ' ' + cs.borderRightWidth + ' '
                + cs.borderBottomWidth + ' ' + cs.borderLeftWidth,
            background: cs.backgroundColor,
            color: cs.color,
            backdrop: backdrop(e),
            /* THE SURFACE AN OFFSET OUTLINE IS ACTUALLY DRAWN ON. An outline is painted OUTSIDE
               the border box, so with a positive outline-offset the ring sits on the PARENT's
               background with a gap of that background between it and the element. Measuring it
               against the element's own fill is the same class of error as measuring a modal's
               label against the page instead of the modal: it reads a real colour off the wrong
               surface. public/css/storefront-keyboard.css:117 sets +2px for the general rule and
               :91 a NEGATIVE offset for the inset one, so the sign decides which surface counts. */
            parentBackdrop: e.parentElement ? backdrop(e.parentElement)
                : getComputedStyle(document.body).backgroundColor,
            textDecoration: cs.textDecorationLine + ' ' + cs.textDecorationThickness,
            /* IS THIS ELEMENT IN THE PAGE'S FLOW AT ALL? A fixed or sticky overlay -- the floating
               WhatsApp panel is the live case -- is positioned against the VIEWPORT, so its y has
               no relation to the reading order of the document around it, and comparing the two is
               a category error rather than a finding. Read from the element AND its ancestors,
               because the control is a child of the positioned wrapper, not the wrapper itself. */
            outOfFlow: (function () {
                for (var n = e; n && n !== document.documentElement; n = n.parentElement) {
                    var pos = getComputedStyle(n).position;

                    if (pos === 'fixed' || pos === 'sticky') {
                        return pos;
                    }
                }

                return null;
            })(),
        };
    }

    /* Every element the engine could stop on, stamped so identity across two passes is exact
       rather than matched on a selector that may not be unique. */
    /* The NODES behind the stamps, so the caller can later ask whether a stop it never reached is
       still in the document. See stampPresence(). */
    var STAMPED = [];

    function stampTabbables() {
        STAMPED = [];

        var selector = 'a[href], area[href], button, input, select, textarea, summary,'
            + ' iframe, object, embed, audio[controls], video[controls],'
            + ' [contenteditable], [tabindex]';
        var all = Array.prototype.slice.call(document.querySelectorAll(selector));
        var n = 0;
        var out = [];

        all.forEach(function (e) {
            if (e.disabled) {
                return;
            }
            if (e.getAttribute('tabindex') === '-1' && !e.hasAttribute('data-ss-kb-force')) {
                return;
            }
            if (e.closest('[inert]') || e.closest('[aria-hidden="true"]')) {
                return;
            }
            if (e.type === 'hidden') {
                return;
            }
            /* NOT RENDERED MEANS NOT TABBABLE, AND LEAVING THESE IN INVENTED 180 FINDINGS.
               The first run enumerated the closed language dropdown's six links on every page --
               Arabic, Danish, German, English, Spanish, French -- and then reported all of them as
               "tabbable but never reached". Tab was right and the enumeration was wrong: an element
               in a display:none dropdown is correctly skipped by the engine. Excluding them is what
               makes UNREACHED mean something, namely a VISIBLE control the keyboard cannot get to. */
            if (!rendered(e)) {
                return;
            }

            e.setAttribute(STAMP, String(n));
            STAMPED[n] = e;
            out.push(describe(e));
            n++;
        });

        return out;
    }

    /* The injected-rule premise: how many CSS rules exist in stylesheets with NO href, which is
       what the runtime JIT writes into the document. */
    function injectedRuleCount() {
        var total = 0;

        Array.prototype.slice.call(document.styleSheets).forEach(function (sheet) {
            if (sheet.href) {
                return;
            }
            try {
                total += sheet.cssRules ? sheet.cssRules.length : 0;
            } catch (e) { /* cross-origin; cannot be ours */ }
        });

        return total;
    }

    function activeDescription() {
        var e = document.activeElement;

        if (!e || e === document.body || e === document.documentElement) {
            return null;
        }

        var d = describe(e);

        d.matchesFocusVisible = (function () {
            try {
                return e.matches(':focus-visible');
            } catch (err) {
                return null;
            }
        })();
        d.rendered = rendered(e);

        return d;
    }

    /* C — anything that behaves like a control without being one.
       A pointer cursor alone is not evidence (a decorative element may carry one), so an element
       counts only when it has a real click affordance: an inline handler. (No backticks anywhere
       in this instrument: it is a template literal, and one inside it terminates the string --
       which is how this file first refused to parse, for the second time in two harnesses.) */
    function clickOnlyControls() {
        var out = [];
        var focusable = 'a[href],area[href],button,input,select,textarea,summary,iframe,object,'
            + 'embed,audio[controls],video[controls],[contenteditable]';

        Array.prototype.slice.call(document.querySelectorAll('[onclick]')).forEach(function (e) {
            if (e.matches(focusable) || e.hasAttribute('tabindex')) {
                return;
            }
            if (!rendered(e)) {
                return;
            }

            var d = describe(e);
            d.why = 'inline onclick, not focusable';
            d.hasKeyHandler = !!(e.getAttribute('onkeydown') || e.getAttribute('onkeypress')
                || e.getAttribute('onkeyup'));
            out.push(d);
        });

        return out;
    }

    /* FOCUS A RADIO GROUP'S TAB STOP, so the caller can then press a real arrow key and see
       whether focus moves to another member. focus() is correct here and :focus-visible is not
       in question: this measures ARROW NAVIGATION, not whether a ring paints. */
    function focusRadioTabStop(gname) {
        var members = Array.prototype.slice.call(
            document.querySelectorAll('input[type="radio"][name="' + CSS.escape(gname) + '"]')
        ).filter(function (mem) { return !mem.disabled && rendered(mem); });

        if (members.length < 2) {
            return null;
        }

        var checked = members.filter(function (mem) { return mem.checked; });
        var stop = checked.length ? checked[0] : members[0];

        stop.focus();

        return document.activeElement === stop ? (stop.getAttribute(STAMP) || stop.id || '?') : null;
    }

    /* DIAGNOSTIC ONLY (SS_SF_EXPLAIN=2). Every author rule in the document that MATCHES the
       focused element and declares an outline longhand, in sheet order, with the sheet it came
       from. This answers "which rule painted this ring", which a computed style cannot: the
       computed value is the winner with no provenance, and the three times this instrument has
       been wrong it was because a value was attributed to the rule somebody expected rather than
       the rule that set it. Walks document.styleSheets, so a cross-origin sheet (there are none:
       every off-origin request is aborted) is skipped and SAID to be skipped. Classifies nothing
       and counts nothing. */
    function explainOutline() {
        var el = document.activeElement;

        if (!el) {
            return null;
        }

        var hits = [];
        var skipped = [];
        var seenWithOutline = [];
        var rawOutlineText = [];

        function walk(rules, where) {
            if (!rules) {
                return;
            }
            Array.prototype.slice.call(rules).forEach(function (rule) {
                /* NO EARLY RETURN AFTER RECURSING, AND A LENGTH CHECK RATHER THAN A TRUTHINESS
                   ONE. Chromium gives EVERY CSSStyleRule a cssRules list (CSS nesting), empty for
                   a flat rule but TRUTHY -- so recursing on truthiness and returning recursed
                   into nothing and skipped the rule's own declarations for all 3,200 rules in the
                   document. The probe reported "0 outline rules" on a page that loads a five-rule
                   focus stylesheet, which is why this function has a positive control. */
                if (rule.cssRules && rule.cssRules.length) {
                    walk(rule.cssRules, where + ' @' + String(rule.conditionText || rule.media || rule.name || ''));
                }
                if (!rule.selectorText || !rule.style) {
                    return;
                }

                /* READ cssText, NOT getPropertyValue. A shorthand whose value contains var() is
                   stored as a pending-substitution value: Chromium returns the empty string for
                   BOTH the shorthand and its longhands, so a getPropertyValue probe reported
                   "0 of 17 stops matched an author outline rule" on a page whose focus layer is
                   five rules of exactly that shape. cssText always carries the declared text. */
                var body = String(rule.cssText || '');

                if (body.indexOf('outline') !== -1) {
                    rawOutlineText.push(where + ' >>> ' + body.slice(0, 160));
                }
                var decls = body.slice(body.indexOf('{') + 1).split(';')
                    .map(function (d) { return d.trim(); })
                    .filter(function (d) { return /^outline(-|\s*:)/.test(d); });

                if (decls.length === 0) {
                    return;
                }

                var declared = decls;

                seenWithOutline.push(where + ' {' + rule.selectorText.slice(0, 80) + '}');

                var matched = false;
                try {
                    matched = el.matches(rule.selectorText);
                } catch (e) {
                    /* :focus-visible inside a selector list is fine; an unsupported pseudo is not.
                       Try each comma part so one bad part does not discard a matching one. */
                    matched = rule.selectorText.split(',').some(function (part) {
                        try {
                            return el.matches(part.trim());
                        } catch (e2) {
                            return false;
                        }
                    });
                }

                if (matched) {
                    hits.push(where + '  {' + rule.selectorText + '}  ' + declared.join('; '));
                }
            });
        }

        Array.prototype.slice.call(document.styleSheets).forEach(function (sheet) {
            try {
                walk(sheet.cssRules, (sheet.href || 'inline <style>').replace(/^https?:\/\/[^/]+/, ''));
            } catch (e) {
                skipped.push((sheet.href || 'inline <style>') + ' -- ' + String(e && e.name));
            }
        });

        var inventory = Array.prototype.slice.call(document.styleSheets).map(function (sheet) {
            var n = '?';
            try {
                n = sheet.cssRules ? sheet.cssRules.length : 0;
            } catch (e) {
                n = 'THREW';
            }

            return (sheet.href || 'inline <style>').replace(/^https?:\/\/[^/]+/, '') + '=' + n;
        });

        return { hits: hits, seenWithOutline: seenWithOutline, rawOutlineText: rawOutlineText,
                 skippedSheets: skipped, inventory: inventory,
                 adopted: (document.adoptedStyleSheets || []).length,
                 /* The three non-stylesheet places an outline can come from, so "no author rule"
                    cannot be mistaken for "nothing set it". */
                 inlineStyle: el.getAttribute('style') || '',
                 focusVisible: (function () {
                     try { return el.matches(':focus-visible'); } catch (e) { return 'THREW'; }
                 })(),
                 focus: (function () {
                     try { return el.matches(':focus'); } catch (e) { return 'THREW'; }
                 })(),
                 /* WHAT THE DECLARATION ACTUALLY SUBSTITUTES. A custom property that is DEFINED
                    but resolves to the guaranteed-invalid value does NOT take the var() fallback:
                    the whole shorthand becomes invalid at computed-value time. So the three token
                    values, read on the element, are the only way to tell a token that is missing
                    from one that is present and broken. */
                 tokens: ['--ss-focus-width', '--ss-focus-ring', '--ss-focus-offset',
                     '--ss-cyan-400', '--ss-blue-500'].map(function (t) {
                         return t + '=[' + getComputedStyle(el).getPropertyValue(t) + ']';
                     }).join(' '),
                 forcedColors: window.matchMedia('(forced-colors: active)').matches,
                 prefersDark: window.matchMedia('(prefers-color-scheme: dark)').matches,
                 ssTheme: document.documentElement.getAttribute('data-ss-theme') };
    }

    /*
     * IS A STOP THAT TAB NEVER REACHED STILL IN THE DOCUMENT?
     * =============================================================================================
     *
     * UNREACHED means "enumerated as a visible keyboard stop and never focused", and that is TWO
     * different facts wearing one label. Measured on greentic home, every run and both appearances:
     * exactly one stamp is never reached AND exactly one stop lands on an element the enumeration
     * never stamped. One lost stamp plus one unstamped stop is not a keyboard trap -- it is a
     * REPLACED NODE. Swiper loop mode duplicates slides and its observer re-renders on init and on
     * resize, so the node carrying the stamp attribute ceases to exist and a fresh one takes its
     * place in the tab order.
     *
     * The previous pass sized the remedy ("an identity scheme that survives re-creation") and did
     * not build it, on the grounds that it was 1 finding of 646. It is built here, and NOT as a
     * WeakMap keyed on the node -- which would not have worked, because a re-created node is a
     * DIFFERENT node and a map keyed on identity cannot follow it. What distinguishes the two facts
     * is whether the ORIGINAL node is still in the document:
     *
     *   still in the document, never focused  ->  a real keyboard defect. Stays in UNREACHED.
     *   gone from the document                ->  it was removed while the walk was running, so
     *                                             Tab could not reach what no longer exists.
     *                                             Counted and printed separately, never as zero.
     *
     * This cannot swallow a trap: a control that is present and unreachable is exactly the case
     * that keeps its finding, and SS_SF_TRAP=1 injects one to prove it.
     */
    function stampPresence(stamps) {
        return stamps.map(function (stamp) {
            var node = STAMPED[Number(stamp)];

            if (!node) {
                return { stamp: stamp, known: false, present: null, replaced: null };
            }

            var present = document.contains(node);
            /* If it is gone, is something LIKE it there now? Same tag, same class list, same
               accessible-name attribute -- the signature of a re-render rather than a removal.
               Reported, not used to excuse anything: either way the node the walk enumerated is
               not in the document. */
            var replaced = null;

            if (!present) {
                var sel = node.tagName.toLowerCase()
                    + (node.className && typeof node.className === 'string'
                        ? '.' + node.className.trim().split(/\s+/).filter(Boolean)
                            .map(function (c) { return CSS.escape(c); }).join('.')
                        : '');

                try {
                    replaced = document.querySelectorAll(sel).length;
                } catch (e) {
                    replaced = null;
                }
            }

            /* AND IF IT IS STILL THERE, WHY DID TAB NOT REACH IT? Read NOW, at the end of the
               walk, not at enumeration time -- the whole point is that something changed in
               between. Every attribute the enumeration itself tests is re-read, so a node that
               has since been hidden, disabled, taken out of the tab order or put inside an
               aria-hidden subtree says so instead of being reported as an unexplained defect. */
            var now = null;

            if (present) {
                var cs = getComputedStyle(node);
                var r = node.getBoundingClientRect();

                now = {
                    display: cs.display,
                    visibility: cs.visibility,
                    tabindex: node.getAttribute('tabindex'),
                    ariaHidden: node.closest('[aria-hidden="true"]') ? 'in an aria-hidden subtree' : null,
                    inert: node.closest('[inert]') ? 'in an inert subtree' : null,
                    disabled: !!node.disabled,
                    size: Math.round(r.width) + 'x' + Math.round(r.height),
                    classesNow: String(node.className || '').slice(0, 80),
                };
            }

            return {
                stamp: stamp,
                known: true,
                present: present,
                replaced: replaced,
                now: now,
                tag: node.tagName.toLowerCase(),
                cls: String(node.className || '').slice(0, 60),
            };
        });
    }

    /*
     * POSITIVE CONTROL for the unreached split, and the FIRST version of it was wrong in a way
     * worth keeping in the record: it set tabindex="-1" on a stamped link. That is not a keyboard
     * trap -- it is a control LEAVING the tab order, which is the very thing the end-state test
     * below is meant to excuse, so the control and the rule tested the same case from opposite
     * sides and one of them had to be wrong.
     *
     * What this injects instead is a control that stays VISIBLE, stays in the tab order, passes
     * every test the enumeration applies, and still cannot be focused: it blurs itself on focus.
     * Tab reaches it and focus bounces straight off, so the walk never records it. That is a real
     * defect shape, and if the end-state excuse ever grows wide enough to swallow it, this control
     * says so.
     */
    function injectFocusTrap() {
        var a = document.createElement('a');
        a.href = '#ss-unreached-selftest';
        a.setAttribute('tabindex', '0');
        a.textContent = 'unreached self-test: tabbable, visible, and blurs itself on focus';
        a.addEventListener('focus', function () { a.blur(); });
        (document.querySelector('main') || document.body).prepend(a);

        return 'injected';
    }

    /* Which radio group, if any, holds focus right now, and which member. */
    function activeRadioMember() {
        var el = document.activeElement;

        if (!el || el.tagName !== 'INPUT' || String(el.getAttribute('type') || '').toLowerCase() !== 'radio') {
            return null;
        }

        return { name: el.getAttribute('name'), key: el.getAttribute(STAMP) || el.id || '?' };
    }

    return {
        focusRadioTabStop: focusRadioTabStop,
        activeRadioMember: activeRadioMember,
        stampTabbables: stampTabbables,
        activeDescription: activeDescription,
        explainOutline: explainOutline,
        stampPresence: stampPresence,
        injectFocusTrap: injectFocusTrap,
        injectedRuleCount: injectedRuleCount,
        clickOnlyControls: clickOnlyControls,
        dir: function () {
            return document.documentElement.getAttribute('dir') || 'ltr';
        },
        tailwindPresent: function () {
            return typeof window.tailwind !== 'undefined';
        },
        countTabbables: function () {
            return document.querySelectorAll('[' + STAMP + ']').length;
        },
        describeStamp: function (n) {
            var e = document.querySelector('[' + STAMP + '="' + n + '"]');

            return e ? describe(e) : null;
        },
    };
})();
`;

/**
 * Does the focused snapshot differ from the unfocused one in a way a sighted keyboard user sees?
 *
 * FOUR PROPERTIES, because the three themes use three different mechanisms and a check that only
 * looked at `outline` would report the box-shadow ones as having no indicator at all.
 */
function indicatorDelta(before, after) {
    const changed = [];

    if (before.outline !== after.outline) {
        changed.push('outline');
    }
    if (before.boxShadow !== after.boxShadow) {
        changed.push('box-shadow');
    }
    if (before.borderColor !== after.borderColor || before.borderWidth !== after.borderWidth) {
        changed.push('border');
    }
    if (before.background !== after.background) {
        changed.push('background');
    }
    if (before.textDecoration !== after.textDecoration) {
        changed.push('text-decoration');
    }

    return changed;
}

/**
 * The indicator's own colour, whether it can be seen at all, AND WHICH SURFACE IT IS DRAWN ON.
 *
 * THE SURFACE IS THE PART THE FIRST RUN GOT WRONG, and it is the same class of error the
 * merchant-panel harness made with a modal: it read a real colour against the wrong thing. An
 * outline is painted OUTSIDE the border box, so with `outline-offset: 2px`
 * (`public/css/storefront-keyboard.css:117`, the general rule) the ring sits on the PARENT's
 * background, separated from the element by 2px of that same parent background. Only a NEGATIVE
 * offset (`:91`) draws it inside, on the element's own fill.
 *
 * Measuring 66 brand-coloured buttons against their own fill reported 1.02:1 to 1.68:1 — a real
 * ratio between two real colours that are never adjacent on screen.
 */
/**
 * HOW LONG TO WAIT FOR THIS ELEMENT'S OWN TRANSITION TO LAND, in ms, or 0 for "nothing to wait for".
 *
 * `transition-property` is a comma list and `transition-duration`/`-delay` are parallel comma
 * lists, so the pairing is positional. Only the properties that can CARRY an indicator are worth
 * waiting on -- `all`, `outline`, `outline-color`, `box-shadow`, a border or a background -- and a
 * `transition-property: color` is correctly ignored, because a text-colour fade cannot turn an
 * absent ring into a present one.
 *
 * CAPPED AT 400 ms. A longer declared transition means the shopper waits longer than a focus
 * indicator should take, which is a finding in its own right rather than something to wait out; and
 * an uncapped wait multiplied by ~250 presses x 84 pages is a run nobody will re-run.
 */
function transitionSettleMs(desc) {
    const parts = String(desc.transition || '').split('|');
    const props = (parts[0] || '').split(',').map((p) => p.trim());
    const durations = (parts[1] || '').split(',').map((p) => p.trim());
    const delays = (parts[2] || '').split(',').map((p) => p.trim());

    const CARRIES_AN_INDICATOR = /^(all|outline|outline-color|outline-style|outline-width|box-shadow|border|border-color|border-bottom-color|background|background-color)$/;

    let worst = 0;

    props.forEach((prop, i) => {
        if (!CARRIES_AN_INDICATOR.test(prop)) {
            return;
        }

        const seconds = parseFloat(durations[i % durations.length] || '0') || 0;
        const delay = parseFloat(delays[i % delays.length] || '0') || 0;

        worst = Math.max(worst, (seconds + Math.max(delay, 0)) * 1000);
    });

    /* THE CAP MUST NOT SIT BELOW WHAT THE PAGE DECLARES. It was 400ms, and stylique's
       `.btn-primary` declares `transition: all 0.5s`, so every ring on that control was read
       mid-flight no matter how good the condition above it was. 1200ms is above every duration
       in the three themes (the longest measured is 0.5s) and still bounds a page whose CSS
       declares a pathological one; `SS_SF_SETTLE_CAP` moves it for a one-off re-measurement. */
    return worst > 0 ? Math.min(Math.ceil(worst) + 32, SETTLE_CAP_MS) : 0;
}

function indicatorColour(after) {
    const parts = String(after.outline).split('|');
    const style = parts[0];
    const width = parseFloat(parts[1] || '0');
    const colour = rgba(parts[2] || '');
    const offset = parseFloat(parts[3] || '0');

    if (style !== 'none' && width > 0 && colour) {
        /* `outline: 2px solid transparent` — Tailwind's own `outline-none` — is present,
           inherited and INVISIBLE. Alpha is the whole question. */
        return {
            kind: 'outline',
            colour,
            invisible: colour[3] < 0.1,
            /* >= 0 draws outside the element, so the parent's background is what it is on. */
            drawnOn: offset >= 0 ? 'parent' : 'self',
            offset,
        };
    }

    /* THIS BRANCH USED TO CALL EVERY OPAQUE BOX-SHADOW RING INVISIBLE, and nothing said so.
       It read `rgba(String(after.boxShadow))`, and that helper is a bare digit scan over whatever
       it is handed: a computed `rgb(11, 18, 31) 0px 0px 0px 6px` gives it SEVEN numbers, so it
       took `11,18,31` as the colour and the FOURTH number -- the `0px` x-offset -- as the alpha,
       and `invisible: shadow[3] < 0.1` was then true of a fully opaque ring. A stop whose only
       indicator is a box-shadow would have been reported as having NO indicator. It never bit,
       because every measured stop also carries an outline and the branch above returns first --
       which is exactly the kind of latent instrument defect that waits for the day the CSS
       changes. The colour token is now cut out before it is parsed, by the one parser all of
       this file's shadow reading goes through. */
    const bands = shadowBands(String(after.boxShadow));

    if (bands.length) {
        return bands[0];
    }

    return null;
}

/**
 * EVERY BAND OF THE INDICATOR, ORDERED OUTWARD -- and why one band stopped being enough.
 *
 * `indicatorColour()` above answers "is there a visible indicator at all", and it answers with the
 * FIRST mechanism it finds: the outline if there is one, a box-shadow otherwise. That was the whole
 * truth while every storefront focus ring was a single band. It is not any more.
 * `public/css/storefront-keyboard.css` now draws a TWO-TONE indicator -- a white inner band, the
 * `--ss-focus-ring` token between, and a near-black outer band -- on the owner's ruling of
 * 2026-12-06 (`J15` / `GAP-300`), because no single colour can clear 3:1 against greentic's green,
 * stylique's coral AND techzonix's purple at once: 1.04:1, 2.64:1 and 1.02:1 were measured by this
 * harness, and those three numbers are the whole case for the ruling.
 *
 * SO AN INSTRUMENT THAT READS ONLY THE OUTLINE WOULD REPORT THE REMEDY AS THE DEFECT. It would find
 * the token ring at 1.02:1 on techzonix's purple bar, never look at the white band 2px inside it or
 * the near-black band 2px outside it, and print the same 104 it printed before the remedy existed.
 * A measurement that cannot see the fix is worse than no measurement, because it is believed.
 *
 * ORDERED BY REACH, SO THE PAIRING BELOW COMPARES BANDS THAT REALLY TOUCH. Reach is the OUTER edge
 * of the band, measured from the element's border box: for a shadow, `spread + blur + max(|dx|,
 * |dy|)`; for an outline, `outline-offset + outline-width`, because an outline is drawn starting AT
 * the offset and growing outward. The inner edge would tie the live case -- the white band fills
 * 0..2px and the token outline 2..4px, so both have an inner edge of 2 -- and a tie leaves the
 * order to the sort's stability rather than to the geometry. An `inset` shadow is drawn INWARD, so
 * its reach is negative and it sorts inside the element's own edge.
 *
 * INVISIBLE BANDS ARE KEPT HERE AND DROPPED BY `indicatorBands()`. A transparent band is a real
 * reading for `indicatorColour()` -- `outline: 2px solid transparent` is the live case -- and a
 * non-reading for the contrast arithmetic, which must not pair a colour nobody can see.
 */
function splitTopLevelCommas(spec) {
    const out = [];
    let depth = 0;
    let cur = '';

    for (const ch of String(spec)) {
        if (ch === '(') {
            depth++;
        } else if (ch === ')') {
            depth--;
        }

        if (ch === ',' && depth === 0) {
            out.push(cur);
            cur = '';
            continue;
        }

        cur += ch;
    }

    out.push(cur);

    return out.map((part) => part.trim()).filter(Boolean);
}

function shadowBands(spec) {
    const text = String(spec);

    if (!text || text === 'none') {
        return [];
    }

    /* SPLIT AT TOP LEVEL, NOT ON EVERY COMMA. `rgb(255, 255, 255)` carries two commas of its own,
       so a naive `split(',')` turns a two-layer shadow into eight fragments and parses none. */
    return splitTopLevelCommas(text).map((layer) => {
        const token = (layer.match(/rgba?\([^)]*\)/) || [''])[0];
        const colour = rgba(token);

        if (!colour) {
            return null;
        }

        const lengths = layer
            .replace(/rgba?\([^)]*\)/, ' ')
            .replace(/\binset\b/, ' ')
            .trim()
            .split(/\s+/)
            .map(parseFloat)
            .filter((n) => !Number.isNaN(n));

        const dx = lengths[0] || 0;
        const dy = lengths[1] || 0;
        const blur = lengths[2] || 0;
        const spread = lengths[3] || 0;
        const inset = /\binset\b/.test(layer);

        return {
            kind: 'box-shadow',
            colour,
            invisible: colour[3] < 0.1,
            /* A box-shadow ring is painted outside the border box too, unless it is `inset`. */
            drawnOn: inset ? 'self' : 'parent',
            offset: null,
            spread,
            reach: inset
                ? -(spread + blur)
                : spread + blur + Math.max(Math.abs(dx), Math.abs(dy)),
            raw: layer,
        };
    }).filter(Boolean);
}

function indicatorBands(after) {
    const bands = [];
    const parts = String(after.outline).split('|');
    const style = parts[0];
    const width = parseFloat(parts[1] || '0');
    const colour = rgba(parts[2] || '');
    const offset = parseFloat(parts[3] || '0');

    if (style !== 'none' && width > 0 && colour && colour[3] >= 0.1) {
        bands.push({
            kind: 'outline',
            colour,
            invisible: false,
            drawnOn: offset >= 0 ? 'parent' : 'self',
            offset,
            spread: width,
            reach: offset + width,
            raw: String(after.outline),
        });
    }

    for (const band of shadowBands(String(after.boxShadow))) {
        if (!band.invisible) {
            bands.push(band);
        }
    }

    bands.sort((a, b) => a.reach - b.reach);

    return bands;
}

/**
 * CONSECUTIVE bands only, because adjacency is the whole of the two-tone argument.
 *
 * WCAG 2.2's Focus Appearance understanding is explicit about the mechanism: where an indicator is
 * drawn in two colours that contrast 3:1 with EACH OTHER, at least one of them contrasts with
 * whatever is behind it, so the indicator is visible on any background. That holds for bands that
 * touch. Comparing band 1 with band 3 across a band 2 that matches the background would "rescue" a
 * stop whose visible edge is the one that vanished -- the same class of error as reading a ring's
 * contrast off the element's own fill when the ring is painted on the parent.
 */
function adjacentBandPairs(bands) {
    const pairs = [];

    for (let i = 1; i < bands.length; i++) {
        pairs.push({
            inner: bands[i - 1],
            outer: bands[i],
            ratio: contrast(bands[i - 1].colour.slice(0, 3), bands[i].colour.slice(0, 3)),
        });
    }

    return pairs;
}

/**
 * Is the tab sequence in reading order?
 *
 * ROWS FIRST, THEN THE INLINE AXIS, AND THE INLINE AXIS DEPENDS ON DIRECTION — which is the whole
 * reason this is measured per direction rather than once. In LTR reading order runs left to right,
 * so a later stop should not be to the LEFT of an earlier one on the same row. In RTL it runs right
 * to left, so the comparison inverts. A check that sorted by `left` in both would report every
 * correct Arabic page as broken and every broken one as correct.
 *
 * ROW BANDING IS NECESSARY, NOT COSMETIC. Controls in one visual row have slightly different `top`
 * values (a 40px button beside a 24px icon), so an exact comparison would call every row an
 * inversion. The band is the taller of the two elements, which is the smallest honest tolerance.
 */
function orderInversions(sequence, direction) {
    const inversions = [];
    /* Conformant, counted and printed separately -- never folded into the findings line. The same
       discipline as the roving radio groups: a stop excused by a measurement is still shown. */
    const columnAdvances = [];
    /* Transitions where one end is viewport-fixed, so the geometric test does not apply. */
    const outOfFlowStops = [];

    for (let i = 1; i < sequence.length; i++) {
        const prev = sequence[i - 1];
        const cur = sequence[i];

        /* An element that is off-screen has no meaningful place in reading order, and counting it
           here would report the same defect twice under two names. It is reported on its own. */
        if (prev.offscreen || cur.offscreen) {
            continue;
        }

        /* SAME ROW MEANS THE RECTS GENUINELY OVERLAP VERTICALLY -- not "their tops are within the
           taller one's height", which the first version used and which MERGED ADJACENT ROWS. It
           reported the stylique header's cart toggle (y=27, h=20, so 27-47) and the category bar's
           first button (y=75, h=48, so 75-123) as one row with a 48px band, and called the
           transition between two genuinely different rows a reading-order inversion -- in both
           directions, on every page. The two rects do not overlap by a single pixel. */
        const overlap = Math.min(prev.top + prev.height, cur.top + cur.height)
            - Math.max(prev.top, cur.top);
        const sameRow = overlap > 0.5 * Math.min(prev.height, cur.height);

        if (!sameRow) {
            if (cur.top + cur.height <= prev.top) {
                /*
                 * =========================================================================
                 *  A MOVE UP THE PAGE IS ONLY AN INVERSION WITHIN ONE COLUMN, AND THIS
                 *  INSTRUMENT HAD NO NOTION OF A COLUMN. 56 OF 80 FINDINGS WERE ONE GRID.
                 * =========================================================================
                 *
                 * The footer of greentic and techzonix is
                 * `grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4`, and at the 1440px
                 * viewport this harness drives, it is FOUR COLUMNS. The social links are
                 * the last stop in column 1; the phone link is near the top of column 4.
                 * Tab therefore goes from y=701 to y=648 -- up the page by 53px -- and that
                 * is CORRECT reading order for a multi-column grid: you finish a column and
                 * start the next one at its top. A checker with only a vertical axis calls
                 * every multi-column layout broken, and this one did, on every page with a
                 * footer, in both directions. It then dispositioned the result as "a layout
                 * decision: the footer column order", which would have sent somebody to
                 * re-order a correct footer.
                 *
                 * SO THE TEST IS NOW "SAME COLUMN, OR A BACKWARD COLUMN", AND IT IS A
                 * MEASUREMENT RATHER THAN AN EXCLUSION. Two rects are in one column when
                 * their horizontal extents OVERLAP; the next column is the one further
                 * along the reading axis, which inverts with direction -- rightward in LTR,
                 * leftward in RTL. A move up INSIDE a column is still reported. A move up
                 * into a column that is BEHIND the current one is still reported, which is
                 * the genuine defect this rule must not swallow: that is focus going
                 * backwards, and it reads identically to the footer case on the vertical
                 * axis alone.
                 *
                 * `SS_SF_NO_COLUMNS=1` restores the vertical-only rule, which must
                 * reproduce the old figure exactly, and `SS_SF_ORDER_SELFTEST=1` injects a
                 * same-column reversal that must still be caught.
                 */
                const horizontalOverlap = Math.min(prev.right, cur.right)
                    - Math.max(prev.left, cur.left);
                const forwardColumn = direction === 'rtl'
                    ? cur.right <= prev.left + 2
                    : cur.left + 2 >= prev.right;
                const where = `from y=${prev.top} to y=${cur.top}`
                    + ` (x ${prev.left}..${prev.right} -> ${cur.left}..${cur.right})`;

                /*
                 * A `position: fixed` ELEMENT IS NOT IN THE DOCUMENT'S READING ORDER AT ALL, AND
                 * THAT IS THE LAST 6 OF THE 80.
                 *
                 * Measured: all six are the floating WhatsApp panel's close control at
                 * `x 1412..1428` on a 1440px viewport -- pinned to the viewport's right edge by the
                 * widget's own inline `position: fixed`. It is the last thing in the body, so it is
                 * the last tab stop, which is correct. Its x and y are relative to the VIEWPORT, so
                 * comparing them with an in-flow footer link measures nothing: the same jump reads
                 * as a column ADVANCE on the 6 English pages and as an inversion on the 6 Arabic
                 * ones, purely because the reading axis flips while the widget does not move. A
                 * figure that changes sign with the page direction while the markup is identical is
                 * the instrument, not the page.
                 *
                 * `fixed` ONLY, NEVER `sticky`. A sticky header IS in flow -- it scrolls with the
                 * content until it pins -- and its controls are part of reading order, so excusing
                 * sticky would hide a real focus-order defect in exactly the component most likely
                 * to have one. `SS_SF_NO_FIXED=1` restores the old behaviour and must reproduce 6.
                 *
                 * WHAT THIS DOES NOT SETTLE, and it is named rather than quietly fixed: the widget
                 * sits on the RIGHT in a right-to-left page, where the leading edge is the right
                 * and a floating action button conventionally sits on the leading side. That is a
                 * visual-design question about a vendored third-party widget, not a keyboard one,
                 * and nothing here changes it.
                 */
                const fixedEnd = !NO_FIXED && (prev.outOfFlow === 'fixed' || cur.outOfFlow === 'fixed')
                    ? (cur.outOfFlow === 'fixed' ? 'the TARGET' : 'the SOURCE')
                    : null;

                if (fixedEnd !== null) {
                    outOfFlowStops.push({
                        from: prev,
                        to: cur,
                        detail: `${fixedEnd} of this transition is \`position: fixed\`, so its box is`
                            + ' placed against the VIEWPORT and has no position in the document\'s'
                            + ` reading order — ${where}`,
                    });
                } else if (NO_COLUMNS || horizontalOverlap > 0 || !forwardColumn) {
                    inversions.push({
                        kind: 'row',
                        from: prev,
                        to: cur,
                        detail: `tab moved UP the page, ${where}`
                            + (NO_COLUMNS ? '' : horizontalOverlap > 0
                                ? ' — SAME COLUMN (the two boxes overlap horizontally), so this is'
                                    + ' focus going backwards up one column'
                                : ' — and into a column BEHIND the current one on the reading axis,'
                                    + ' so it is not a column advance'),
                    });
                } else {
                    columnAdvances.push({
                        from: prev,
                        to: cur,
                        detail: `column advance, ${where} — the boxes do not overlap`
                            + ' horizontally and the move is forward on the reading axis, which is'
                            + ' what finishing one grid column and starting the next looks like',
                    });
                }
            }

            continue;   // a genuine move to a later row
        }

        /* Same row: the inline axis must follow the reading direction. */
        if (direction === 'rtl') {
            if (cur.right > prev.right + 2) {
                inversions.push({
                    kind: 'inline-rtl',
                    from: prev,
                    to: cur,
                    detail: `on one row, tab moved RIGHTWARD (x-right ${prev.right} -> ${cur.right}) `
                        + 'on a right-to-left page, so focus travels against the reading direction',
                });
            }
        } else if (cur.left < prev.left - 2) {
            inversions.push({
                kind: 'inline-ltr',
                from: prev,
                to: cur,
                detail: `on one row, tab moved LEFTWARD (x-left ${prev.left} -> ${cur.left}) on a `
                    + 'left-to-right page, so focus travels against the reading direction',
            });
        }
    }

    inversions.columnAdvances = columnAdvances;
    inversions.outOfFlowStops = outOfFlowStops;

    return inversions;
}

function short(d) {
    const name = d.name ? ` "${d.name}"` : '';
    const id = d.id ? `#${d.id}` : '';

    return `${d.tag}${id}${name}`.slice(0, 64);
}

async function main() {
    const { chromium } = playwright();
    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'sfkb-'));
    const selfTest = process.env.SS_SF_SELFTEST === '1';

    console.log('Capturing the storefront surfaces through the Feature test...');
    execFileSync(
        'php',
        ['artisan', 'test', 'tests/Feature/Storefront/StorefrontKeyboardMeasurementTest.php',
            '--filter', 'test_every_measured_surface_is_the_surface_the_theme_and_the_direction_it_claims'],
        {
            cwd: REPO,
            stdio: 'inherit',
            env: Object.assign({}, process.env, { SS_STOREFRONT_HTML_DIR: captureDir }),
        }
    );

    let captures = fs.readdirSync(captureDir).filter((f) => f.endsWith('.html')).sort();

    if (ONLY !== '') {
        captures = captures.filter((f) => f.includes(ONLY));
        console.log(`SS_SF_ONLY="${ONLY}" -- NARROWED RUN. These figures are not the published `
            + 'set; re-run with the variable unset for that.');
    }

    if (FREEZE_CAROUSEL) {
        console.log('SS_SF_FREEZE_CAROUSEL=1 -- Swiper autoplay is stopped after load. This is a '
            + 'CONTROL for the dynamic-DOM question, not the shopper\'s page.');
    }

    if (captures.length === 0) {
        throw new Error('PRECONDITION: the Feature test wrote no captures, so this run proves nothing.');
    }

    console.log(`\n${captures.length} captures. Self-test: ${selfTest ? 'ON' : 'off'}\n`);

    const server = await serve(captureDir);
    const browser = await chromium.launch();

    let checks = 0;
    let failures = 0;
    let externalAborted = 0;
    /* How many focus stops looked indicator-less on the first read and had a visible ring once
       their own transition had landed. Printed, never hidden: see the settle step's comment. */
    let settleRescued = 0;
    /* How many stops ALREADY showed a visible indicator on the first read and showed a DIFFERENT
       one once their own transition had landed. This is the category the first correction could
       not see, and it is counted separately from `settleRescued` so neither figure can absorb the
       other. */
    let settleRecoloured = 0;
    const findings = {
        noIndicator: [], weakIndicator: [], offscreenFocus: [], nameless: [],
        clickOnly: [], order: [], unreached: [],
        /* CONFORMANT, and counted separately so neither half is lost: a radio-group member Tab
           skips BECAUSE the group has one tab stop, where the arrow path has been PROVED on that
           group. Not added to the failure sum, and printed with its own heading so the figure
           cannot be mistaken for zero defects. */
        rovingRadioConformant: [],
        /* CONFORMANT, same discipline: a move UP the page that is a grid COLUMN ADVANCE. Counted
           and printed with its own heading, kept out of the FINDINGS line and the exit sum. */
        columnAdvanceConformant: [],
        /* CONFORMANT: an enumerated stop whose node had left the document by the end of the walk.
           Tab cannot reach what no longer exists. Counted and printed, never silently dropped. */
        replacedNodeConformant: [],
        /* CONFORMANT: an enumerated stop that was still in the document but had stopped being a
           keyboard stop by the end of the walk, by one of the enumeration's OWN tests. */
        leftTabOrderConformant: [],
        /* CONFORMANT: a transition with a viewport-fixed end, where the geometric reading-order
           test does not apply because the box is not placed against the document. */
        viewportFixedConformant: [],
        /* CONFORMANT: a focus stop whose indicator clears 3:1 not against its background but
           between its own two ADJACENT BANDS -- the two-tone mechanism the owner authorised on
           2026-12-06 for `J15` / `GAP-300`. Counted and printed with its own heading, kept out of
           the FINDINGS line and the exit sum. If the two-tone layer is ever dropped this bucket
           empties and `weak-indicator` grows in the same run, which is the point of printing it. */
        twoToneConformant: [],
    };
    const perPage = [];

    /** capture -> appearance -> composited body background, for the re-theming premise. */
    const bodyBackgrounds = {};

    try {
        for (const capture of captures) {
            const m = capture.match(/^storefront-(.+)-(stylique|greentic|techzonix)-(en|ar)\.html$/);

            if (!m) {
                throw new Error(`unparseable capture name: ${capture}`);
            }

            const [, surface, theme, lang] = m;

            for (const appearance of APPEARANCES) {
            const label = `${surface} ${theme}/${lang}/${appearance.name}`;
            const context = await browser.newContext({
                viewport: { width: 1440, height: 900 },
                deviceScaleFactor: 1,
                colorScheme: appearance.colorScheme,
            });
            const page = await context.newPage();

            /* NO EGRESS. The only off-origin reference in any layout is the Google Fonts
               stylesheet; a substituted font changes glyph metrics, not colour, order or
               operability. The count is reported so a new external host cannot appear silently. */
            await page.route('**/*', (route) => {
                const url = route.request().url();

                if (url.startsWith(`http://127.0.0.1:${PORT}`) || url.startsWith('data:')
                    || url.startsWith('blob:') || url.startsWith('about:')) {
                    return route.continue();
                }

                externalAborted++;

                return route.abort();
            });

            await page.goto(`http://127.0.0.1:${PORT}/__capture/${capture}`, { waitUntil: 'load' });

            /* The EXPLICIT appearance arm, set after the inline pre-paint script has run. CSS
               attribute selectors respond immediately, so nothing needs to be re-fetched. */
            if (appearance.attr !== null) {
                await page.evaluate(
                    `document.documentElement.setAttribute('data-ss-theme', ${JSON.stringify(appearance.attr)})`
                );
            }

            await page.waitForTimeout(400);     // the runtime JIT writes its sheet after load

            /* THE CONTROL, OFF BY DEFAULT. See `FREEZE_CAROUSEL`. Swiper's own instance handle is
               on the element, so this needs no bundled API beyond what the page already loaded. */
            if (FREEZE_CAROUSEL) {
                await page.evaluate(`(function () {
                    document.querySelectorAll('.swiper, .swiper-container').forEach(function (el) {
                        var s = el.swiper;
                        if (s && s.autoplay && typeof s.autoplay.stop === 'function') {
                            s.autoplay.stop();
                        }
                    });
                })()`);
                await page.waitForTimeout(200);
            }

            await page.addScriptTag({ content: INSTRUMENT });

            /* THE APPEARANCE PREMISE. Recorded per capture, compared across the two rows below:
               a dark run whose body background equals the light one did not re-theme, and every
               contrast reading from it is a light-mode reading wearing a dark label. */
            const bodyBackground = await page.evaluate(
                'getComputedStyle(document.body).backgroundColor'
            );

            bodyBackgrounds[capture] = bodyBackgrounds[capture] || {};
            bodyBackgrounds[capture][appearance.name] = bodyBackground;

            /* ---------------------------------------------------- premises, before any reading */
            const dir = await page.evaluate('window.__sfkb.dir()');
            const tailwind = await page.evaluate('window.__sfkb.tailwindPresent()');
            const injected = await page.evaluate('window.__sfkb.injectedRuleCount()');

            checks += 3;

            if (dir !== (lang === 'ar' ? 'rtl' : 'ltr')) {
                failures++;
                console.log(`  FAIL ${label}: document dir is "${dir}", so this is not the ${lang} reading`);
            }

            if (!tailwind) {
                failures++;
                console.log(`  FAIL ${label}: window.tailwind is undefined — the runtime JIT did not `
                    + 'run, so every colour below is against the theme sheet alone');
            }

            if (injected < 50) {
                failures++;
                console.log(`  FAIL ${label}: only ${injected} rules were injected at runtime. `
                    + 'CLAUDE.md §6 measures 270-294 on a rendered storefront page; a reading taken '
                    + 'without them is against a cascade no shopper sees.');
            }

            /* THE POSITIVE CONTROL. Two injections, one per category, so a silent-zero run cannot
               read as clean: a transparent outline everywhere (Tailwind's own `outline-none`, which
               is a 2.4.7 failure that LOOKS like a declared ring), and a div that responds to a
               click and to nothing else. */
            /* POSITIVE CONTROL FOR THE COLUMN RULE, injected before the walk. Two links stacked
               in ONE column with their DOM order reversed against their visual order: the second
               in the DOM is painted ABOVE the first, so Tab must move up the page inside a single
               column. The column rule must still report it. Without this control, "the column rule
               removed 56 findings" and "the column rule stopped reporting row inversions" are the
               same output. */
            if (ORDER_SELFTEST) {
                await page.evaluate(`(function () {
                    var box = document.createElement('div');
                    box.style.cssText = 'display:flex;flex-direction:column-reverse;width:200px';
                    var a = document.createElement('a');
                    a.href = '#ss-order-selftest-first';
                    a.textContent = 'order self-test FIRST in DOM, painted BELOW';
                    var b = document.createElement('a');
                    b.href = '#ss-order-selftest-second';
                    b.textContent = 'order self-test SECOND in DOM, painted ABOVE';
                    box.appendChild(a);
                    box.appendChild(b);
                    (document.querySelector('main') || document.body).prepend(box);
                })()`);
            }

            if (selfTest) {
                /* THE CONTROL HAS TO BEAT THE FOCUS LAYER, AND THE FIRST VERSION DID NOT.
                   It used `*:focus-visible` with `!important` — specificity (0,1,0) — against
                   `public/css/storefront-keyboard.css`'s `a:focus-visible` and its siblings, which
                   are (0,1,1) and ALSO `!important`. Two important declarations are settled by
                   specificity, so the control lost: the run reported click-only 0 -> 30 while
                   no-indicator stayed at 0 and weak-indicator did not move. It exercised one
                   detector of three and read as validating all three, which is worse than having
                   no control at all.
                   That is precisely the inert-repair failure this project has measured three times
                   in product CSS, reproduced here in the instrument. `html body` lifts each
                   selector to (0,1,3) and the control bites. */
                const kill = ['a', 'button', 'input', 'select', 'textarea', 'summary',
                    '[tabindex]', '[role="button"]', '[role="link"]']
                    .map((sel) => `html body ${sel}:focus-visible, html body ${sel}:focus`)
                    .join(', ');

                await page.addStyleTag({
                    content: `${kill} { outline: 2px solid transparent !important;`
                        + ' box-shadow: none !important; }',
                });
                await page.evaluate(`(function () {
                    var d = document.createElement('div');
                    d.setAttribute('onclick', 'void 0');
                    d.textContent = 'self-test pseudo control';
                    d.style.cssText = 'width:120px;height:40px;cursor:pointer';
                    (document.querySelector('main') || document.body).prepend(d);
                })()`);
            }

            /* ------------------------------------------------- A/B: enumerate, then Tab through */
            /* POSITIVE CONTROL, injected BEFORE the enumeration so it is stamped like any other
               stop: a visible, tabbable link that blurs itself on focus. It must be reported as
               UNREACHED and must not be excused by either of the two measurements below. */
            if (TRAP) {
                await page.evaluate('window.__sfkb.injectFocusTrap()');
                console.log(`  TRAP ${label}: a tabbable, visible, self-blurring link was injected; `
                    + 'it must be reported as UNREACHED');
            }

            const before = await page.evaluate('window.__sfkb.stampTabbables()');
            const byStamp = new Map(before.map((d) => [d.stamp, d]));



            checks++;

            if (before.length < 5) {
                failures++;
                console.log(`  FAIL ${label}: only ${before.length} tabbable elements were found, `
                    + 'so the enumeration is broken and every reading below would be vacuous');
                await context.close();
                continue;
            }

            await page.evaluate('document.body.focus && document.body.focus()');
            await page.evaluate('window.scrollTo(0, 0)');

            const sequence = [];
            const seen = new Set();

            for (let i = 0; i < MAX_TAB_PRESSES; i++) {
                await page.keyboard.press('Tab');

                let active = await page.evaluate('window.__sfkb.activeDescription()');

                if (!active) {
                    break;              // focus left the document
                }

                /*
                 * ================================================================================
                 *  A COMPUTED STYLE READ IN THE SAME TICK AS THE PRESS IS THE START OF THE
                 *  TRANSITION, NOT WHAT THE SHOPPER SEES. THIS COST 32 INVENTED FINDINGS.
                 * ================================================================================
                 *
                 * Measured 2026-12-01 on `storefront-product-stylique-en`. The product-detail tab
                 * strip carries Tailwind's `transition-all duration-300`, so `outline-color` is
                 * ANIMATED from `outline-none`'s transparent to the focus layer's ring:
                 *
                 *   immediately after Tab   outline: solid 2px rgba(0, 0, 0, 0)     <- transparent
                 *   600 ms later            outline: solid 2px rgb(79, 119, 192)    <- the ring
                 *
                 * So the ring IS painted, `storefront-keyboard.css` IS winning the cascade, and
                 * this harness was reporting `no-indicator` for 32 controls whose markup is
                 * correct -- a quarter of them in each of the four appearance/locale combinations,
                 * which is why the figure looked systematic rather than like an artefact. A lane
                 * sent to "fix 48 missing focus indicators" would have edited correct views.
                 *
                 * THE SETTLE IS DELIBERATELY ONE-SIDED AND BOUNDED. It re-reads ONLY when the
                 * first read shows no visible indicator, so it can REMOVE an artefact and can
                 * never invent or soften a finding: a control that already paints a ring is never
                 * re-read, and a control that paints nothing after its own declared transition
                 * still counts. It waits that element's OWN `transition-duration` plus a frame,
                 * capped, rather than a blanket sleep, so a run of 84 pages does not grow by
                 * minutes. Every re-read is counted and printed, because a silent correction to an
                 * instrument is indistinguishable from the instrument getting quieter.
                 */
                const settleFor = transitionSettleMs(active);
                const firstRead = indicatorColour(active);

                /* BOTH WAYS A MID-TRANSITION READ LOOKS LIKE NO INDICATOR, and the first version
                   of this step only handled one of them -- measured, not reasoned about. An
                   `outline-color` animating from `outline-none`'s transparent computes as
                   `rgba(0, 0, 0, 0)`, which PARSES, so `indicatorColour` returns an object with
                   `invisible: true` rather than null. A condition of `!indicatorColour(...)`
                   therefore rescued the 16 findings on one control (whose outline property is
                   absent mid-transition) and left the 32 on another (whose outline is present and
                   transparent) exactly where they were -- a half-fix that read as a result. */
                /*
                 * ================================================================================
                 *  AND THE CONDITION WAS STILL WRONG: A VISIBLE MID-TRANSITION COLOUR IS STILL A
                 *  MID-TRANSITION COLOUR. CORRECTED 2026-12-01, SECOND PASS.
                 * ================================================================================
                 *
                 * The version above re-read only when the first read showed NO visible indicator,
                 * because the artefact it was chasing animated from `outline-none`'s transparent.
                 * That is one of three ways the artefact presents, and the third one reads as a
                 * perfectly ordinary opaque colour -- so the settle never fired and the figure it
                 * produced (`weak-indicator = 152`) was a census of RING START COLOURS.
                 *
                 * MEASURED on `storefront-cart-stylique-en`, dark, button "Search", one press,
                 * three reads of the same element:
                 *
                 *   unfocused              outline: none   3px  rgb(11, 18, 31)    offset 0
                 *   immediately after Tab  outline: solid  3px  rgb(11, 18, 31)    offset 0
                 *   600 ms later           outline: solid  2px  rgb(104, 203, 225) offset 2px
                 *
                 * `outline-style` is a DISCRETE property, so it flips to `solid` in the same tick;
                 * `outline-width`, `outline-color` and `outline-offset` are animatable, and
                 * stylique's `.btn-primary` carries `transition: all 0.5s`. The same-tick read
                 * therefore sees the style of the focused state with the WIDTH, COLOUR AND OFFSET
                 * of the unfocused one -- `outline-width: medium` (3px), `outline-color:
                 * currentcolor` and `outline-offset: 0`, the initial values, which is why the ring
                 * read as the element's own text colour and measured 1.32:1 against the page.
                 * rgb(104, 203, 225) is --ss-cyan-400, 8.27:1 on that surface: the design system's
                 * dark ring, landing exactly as declared.
                 *
                 * TWO CHANGES, AND THE SECOND ONE IS WHY THE FIRST WAS NOT ENOUGH ON ITS OWN:
                 *
                 *   - the re-read now fires for ANY stop whose own transition can carry an
                 *     indicator, not only one that looks blank;
                 *   - the bound was `min(duration + 32ms, 400)`, and stylique DECLARES 0.5s, so
                 *     the cap sat BELOW the element's own transition. A cap that truncates the
                 *     thing it is waiting for cannot be rescued by a better condition.
                 *
                 * THIS IS NO LONGER STRICTLY ONE-SIDED AND THE COMMENT SAYS SO RATHER THAN
                 * IMPLYING OTHERWISE. The earlier settle could only ever remove a finding. This
                 * one replaces the measured colour, so it can move a ratio in either direction --
                 * which is correct, because the landed colour is the one the shopper sees and the
                 * same-tick colour is an artefact of the instrument. A ring that is visible at
                 * t=0 and GONE once the transition lands is a real defect, and this re-read is
                 * what would catch it; the old condition would have skipped that stop entirely.
                 * Both halves are counted and printed on their own lines, and the controls are
                 * `SS_SF_SELFTEST=1` (rings really killed -- must still report) and
                 * `SS_SF_NO_SETTLE=1` (the old same-tick read -- must reproduce the old figures).
                 */
                if (settleFor > 0 && !NO_SETTLE) {
                    await page.waitForTimeout(settleFor);

                    const settled = await page.evaluate('window.__sfkb.activeDescription()');

                    if (settled && settled.stamp === active.stamp) {
                        const after = indicatorColour(settled);

                        if ((!firstRead || firstRead.invisible) && after && !after.invisible) {
                            settleRescued++;
                        } else if (firstRead && !firstRead.invisible && settled.outline !== active.outline) {
                            settleRecoloured++;
                        }

                        active = settled;
                    }
                }
                if (active.stamp !== null && seen.has(active.stamp)) {
                    break;              // wrapped
                }
                if (active.stamp !== null) {
                    seen.add(active.stamp);
                }

                /* DIAGNOSTIC ONLY. Provenance for the ring, attached while this element still
                   holds focus -- the B block below reads recorded states, by which time it does
                   not. Costs one evaluate per stop, so it is behind the knob. */
                if (EXPLAIN_CASCADE) {
                    active.cascade = await page.evaluate('window.__sfkb.explainOutline()');
                }

                sequence.push(active);
            }

            checks++;

            if (sequence.length < 5) {
                failures++;
                console.log(`  FAIL ${label}: Tab produced only ${sequence.length} stops from `
                    + `${before.length} tabbable elements, so the walk is broken`);
                await context.close();
                continue;
            }

            /* DIAGNOSTIC POSITIVE CONTROL for the cascade probe. A probe that reports "no author
               rule paints this ring" is indistinguishable from a probe that cannot read rules at
               all, and that is the exact shape of error this lane has already paid for once. So
               when the knob is on, say how many of THIS page's stops had at least one matching
               outline rule, and show one of them. A zero here means the probe is broken, not that
               the page has no focus CSS. */
            if (EXPLAIN_CASCADE) {
                const withRules = sequence.filter((d) => d.cascade && d.cascade.hits.length > 0);
                const sample = withRules.length ? withRules[0] : null;

                console.log(`  PROBE CONTROL ${label}: ${withRules.length} of ${sequence.length} `
                    + 'stops matched >= 1 author outline rule'
                    + (sample ? `\n    e.g. ${short(sample)} -> ${sample.cascade.hits[0]}` : ''));
            }

            /* B — focus visibility, per stop, against its own composited backdrop. */
            let pageNoIndicator = 0;
            let pageWeak = 0;
            let pageTwoTone = 0;
            const ratios = [];
            /* The best BAND's contrast per stop, where `ratios` holds the token ring's. Both are
               printed: `minRing` is the figure the owner ruled on, `minBand` is what a shopper's
               eye actually has to find. Before the two-tone layer existed they were the same
               number on every stop. */
            const bandFloors = [];

            let pageOffscreen = 0;
            let pageNameless = 0;

            for (const after of sequence) {
                const unfocused = after.stamp !== null ? byStamp.get(after.stamp) : null;

                if (!unfocused) {
                    continue;           // a stop on something the enumeration never stamped
                }

                checks++;

                /* FOCUS THAT LEAVES THE VISIBLE PAGE. No ring, however well it contrasts, helps a
                   user whose focus is 300px past the right edge of the window. */
                if (after.offscreen) {
                    pageOffscreen++;
                    findings.offscreenFocus.push({
                        label,
                        el: short(after),
                        detail: `rect x=${after.left}..${after.right} y=${after.top} is outside the `
                            + `${after.viewportWidth}px viewport, so focus moves somewhere the `
                            + 'user cannot see',
                    });
                }

                /* A control with no accessible name is unusable to a screen-reader user even when
                   the keyboard reaches it perfectly (WCAG 4.1.2 / 2.4.4). */
                if (after.name === '') {
                    pageNameless++;
                    findings.nameless.push({
                        label,
                        el: short(after),
                        detail: `href=${after.href || '-'} cls="${after.cls}"`,
                    });
                }

                const delta = indicatorDelta(unfocused, after);
                const colour = indicatorColour(after);

                if (delta.length === 0) {
                    pageNoIndicator++;
                    findings.noIndicator.push({ label, el: short(after) });
                    continue;
                }

                if (!colour || colour.invisible) {
                    pageNoIndicator++;
                    findings.noIndicator.push({
                        label,
                        el: short(after),
                        note: colour
                            ? `indicator present but ${colour.kind} alpha ${colour.colour[3]}`
                            : `changed ${delta.join('+')} with no measurable indicator colour`,
                    });
                    continue;
                }

                const surface = colour.drawnOn === 'parent' ? after.parentBackdrop : after.backdrop;
                const ratio = contrast(colour.colour.slice(0, 3), rgba(surface).slice(0, 3));
                const otherSurface = colour.drawnOn === 'parent' ? after.backdrop : after.parentBackdrop;
                const otherRatio = contrast(colour.colour.slice(0, 3), rgba(otherSurface).slice(0, 3));

                ratios.push(ratio);

                /* ------------------------------------------------ the two-tone reading, 2026-12-06
                   THE RING ALONE IS NO LONGER THE INDICATOR, so it can no longer be the verdict.
                   `ratios` above still carries the RING's contrast and the `minRing` column still
                   prints it -- that figure is what made the owner's case and it is not being
                   retired -- but a stop passes if EITHER of two things holds, in this order:

                     1. some band of the indicator clears 3:1 against the surface it is painted on
                        (the single-band rule, unchanged: this is what every pre-2026-12-06 stop
                        was judged by, and a one-band indicator still gets exactly that test); or
                     2. two ADJACENT bands clear 3:1 against each other, which is the two-tone
                        mechanism the owner authorised -- see `adjacentBandPairs()`.

                   A stop rescued by (2) is COUNTED AND PRINTED under its own heading, never folded
                   into a silent pass. Same discipline as the roving radio groups and the grid
                   column advances: a stop excused by a measurement is still shown, because if the
                   two-tone layer is ever dropped from the CSS that bucket empties and the
                   weak-indicator figure grows in the same run. */
                const bands = indicatorBands(after);
                const bandSurface = (band) => (band.drawnOn === 'parent'
                    ? after.parentBackdrop
                    : after.backdrop);
                const bandRatios = bands.map((band) => ({
                    band,
                    ratio: contrast(band.colour.slice(0, 3), rgba(bandSurface(band)).slice(0, 3)),
                }));
                const bestBand = bandRatios.reduce(
                    (best, b) => (best === null || b.ratio > best.ratio ? b : best),
                    null
                );
                const pairs = adjacentBandPairs(bands);
                const bestPair = pairs.reduce(
                    (best, pr) => (best === null || pr.ratio > best.ratio ? pr : best),
                    null
                );
                const bandFloor = bestBand ? bestBand.ratio : ratio;

                bandFloors.push(bandFloor);

                const describeBands = () => bandRatios
                    .map((b) => `${b.band.kind}@reach${b.band.reach} `
                        + `${b.band.colour.slice(0, 3).join(',')} on ${bandSurface(b.band)} `
                        + `= ${b.ratio.toFixed(2)}:1`)
                    .join('; ');

                if (bandFloor >= MIN_INDICATOR_CONTRAST) {
                    continue;
                }

                if (bestPair && bestPair.ratio >= MIN_INDICATOR_CONTRAST) {
                    pageTwoTone++;
                    findings.twoToneConformant.push({
                        label,
                        el: short(after),
                        detail: `no single band clears ${MIN_INDICATOR_CONTRAST}:1 on its surface `
                            + `(best ${bandFloor.toFixed(2)}:1), but the adjacent pair `
                            + `${bestPair.inner.colour.slice(0, 3).join(',')} / `
                            + `${bestPair.outer.colour.slice(0, 3).join(',')} is `
                            + `${bestPair.ratio.toFixed(2)}:1 apart, so one of the two is visible `
                            + `against this background. Bands: ${describeBands()}`,
                    });
                    continue;
                }

                if (bandFloor < MIN_INDICATOR_CONTRAST) {
                    pageWeak++;
                    findings.weakIndicator.push({
                        label,
                        el: short(after),
                        ratio,
                        /* Both surfaces are reported, with the decisive one named, so a reader can
                           see which comparison the verdict rests on rather than taking it on
                           trust — the first run's figures were the OTHER one. */
                        detail: `${colour.kind} offset ${colour.offset} drawn on the ${colour.drawnOn}: `
                            + `ring ${colour.colour.slice(0, 3).join(',')} on ${surface} = ${ratio.toFixed(2)}:1`
                            + ` (against the ${colour.drawnOn === 'parent' ? 'element' : 'parent'}`
                            + ` it would read ${otherRatio.toFixed(2)}:1)`
                            /* EVERY BAND, AND THE BEST ADJACENT PAIR, ON THE FAILING LINE ITSELF.
                               A reader must be able to see WHY the two-tone rule did not rescue
                               this stop -- one band only, or a second band too close in tone --
                               without re-running the harness with EXPLAIN on. */
                            + `\n        BANDS (${bands.length}) ${describeBands() || 'none'}`
                            + `\n        BEST ADJACENT PAIR ` + (bestPair
                                ? `${bestPair.inner.colour.slice(0, 3).join(',')} / `
                                    + `${bestPair.outer.colour.slice(0, 3).join(',')} = `
                                    + `${bestPair.ratio.toFixed(2)}:1 (needs `
                                    + `${MIN_INDICATOR_CONTRAST}:1)`
                                : 'none -- the indicator is a single band, so the two-tone rule '
                                    + 'cannot apply')
                            + (EXPLAIN
                                ? `\n        EXPLAIN outline="${after.outline}" color=${after.color}`
                                    + ` bg=${after.background} cls="${after.cls}"`
                                : '')
                            + (EXPLAIN_CASCADE && after.cascade
                                ? after.cascade.hits.map((h) => `\n          RULE ${h}`).join('')
                                    + `\n          UNREADABLE ${after.cascade.skippedSheets.join(' | ') || 'none'}`
                                    + `\n          RAW cssText CONTAINING "outline" (${after.cascade.rawOutlineText.length}): `
                                    + after.cascade.rawOutlineText.slice(0, 6).join('\n            ')
                                    + `\n          OUTLINE RULES IN DOCUMENT (${after.cascade.seenWithOutline.length}): `
                                    + after.cascade.seenWithOutline.slice(0, 8).join(' ~ ')
                                    + `\n          UNFOCUSED outline="${unfocused ? unfocused.outline : '?'}"`
                                    + ` transition="${after.transition}"`
                                    + `\n          TOKENS ${after.cascade.tokens}`
                                    + `\n          ENV forced-colors=${after.cascade.forcedColors}`
                                    + ` prefers-dark=${after.cascade.prefersDark}`
                                    + ` data-ss-theme=${after.cascade.ssTheme}`
                                    + `\n          STATE :focus=${after.cascade.focus}`
                                    + ` :focus-visible=${after.cascade.focusVisible}`
                                    + ` inline="${after.cascade.inlineStyle}"`
                                    + ` adopted=${after.cascade.adopted}`
                                : ''),
                    });
                }
            }

            /* A — tab order against reading order. */
            const inversions = orderInversions(sequence, dir);

            checks++;

            /* THE PER-PAGE CAP IS SAID OUT LOUD WHEN IT BITES. It has never bitten -- the
               per-page column sums to exactly the reported total, so no page has more than 6 --
               but a silent cap is a censored figure waiting to happen, and this harness has
               already produced one misreading from a cap nobody mentioned. */
            if (inversions.length > 6) {
                console.log(`  NOTE ${label}: ${inversions.length} inversions, only the first 6 `
                    + 'are listed; the per-page table carries the real count');
            }

            for (const oof of (inversions.outOfFlowStops || []).slice(0, 4)) {
                findings.viewportFixedConformant.push({
                    label,
                    detail: oof.detail,
                    from: short(oof.from),
                    to: short(oof.to),
                });
            }

            for (const adv of (inversions.columnAdvances || []).slice(0, 4)) {
                findings.columnAdvanceConformant.push({
                    label,
                    detail: adv.detail,
                    from: short(adv.from),
                    to: short(adv.to),
                });
            }

            for (const inv of inversions.slice(0, 6)) {
                findings.order.push({
                    label,
                    detail: inv.detail,
                    from: short(inv.from),
                    to: short(inv.to),
                    kind: inv.kind,
                });
            }

            /* Anything enumerated as tabbable that Tab never reached. */
            const unreached = before.filter((d) => !seen.has(d.stamp));

            checks++;

            /* C — click-only controls. */
            const clickOnly = await page.evaluate('window.__sfkb.clickOnlyControls()');

            checks++;

            for (const c of clickOnly) {
                findings.clickOnly.push({ label, el: short(c), why: c.why, keys: c.hasKeyHandler });
            }

            /*
             * RADIO GROUPS: ONE TAB STOP, AND THE EXCUSE HAS TO BE EARNED.
             *
             * 12 of the first run's 16 UNREACHED findings were `input#bank_transfer`, a radio in
             * checkout's `payment_setting_id` group, on every checkout page. A browser gives a
             * radio group ONE tab stop -- the checked member, or the first when none is checked --
             * and moves between members with the arrow keys. So Tab skipping a non-tab-stop member
             * is the engine being right, exactly as it was right about the closed language
             * dropdown's `display:none` links, which "invented 180 findings".
             *
             * BUT A CLASSIFICATION IS NOT A PROOF, and excusing a stop on the strength of a
             * `type="radio"` attribute would make the figure smaller rather than the instrument
             * truer. So for every group with a skipped member, the group's tab stop is focused and
             * a REAL ArrowDown is pressed through the browser; the stop is excused only if focus
             * actually lands on a different member of the SAME group. A group whose arrows do
             * nothing keeps its findings in UNREACHED, where it belongs -- that is a keyboard trap
             * for every option but one.
             */
            const rovingGroups = new Set(
                unreached.filter((d) => d.radioGroup && !d.radioGroup.isTabStop)
                    .map((d) => d.radioGroup.name)
            );
            const provenRovingGroups = new Set();

            for (const gname of rovingGroups) {
                const from = await page.evaluate(
                    'window.__sfkb.focusRadioTabStop(' + JSON.stringify(gname) + ')');

                if (from === null) {
                    continue;           // the group's own tab stop would not take focus
                }

                await page.keyboard.press('ArrowDown');

                const landed = await page.evaluate('window.__sfkb.activeRadioMember()');

                checks++;

                if (landed && landed.name === gname && landed.key !== from) {
                    provenRovingGroups.add(gname);
                }
            }

            const unreachedReal = [];
            const unreachedRoving = [];

            for (const u of unreached) {
                const conformant = u.radioGroup
                    && !u.radioGroup.isTabStop
                    && provenRovingGroups.has(u.radioGroup.name);

                (conformant ? unreachedRoving : unreachedReal).push(u);
            }

            /*
             * AND BEFORE ANY OF THESE IS CALLED A DEFECT: IS THE ELEMENT STILL IN THE DOCUMENT?
             *
             * "Enumerated as a visible stop and never focused" is two facts wearing one label. A
             * node that was REPLACED while the walk ran -- Swiper's loop mode duplicates slides and
             * its observer re-renders on init and resize -- cannot be reached by Tab because it no
             * longer exists, and reporting that as a keyboard defect is the same class of error as
             * reporting a radio-group member Tab correctly skips. The previous pass measured the
             * arithmetic that says so (one lost stamp AND one unstamped stop, on greentic home,
             * every run) and named the remedy without building it. It is built here.
             *
             * NOT A WEAKMAP, which is what "identity that survives re-creation" first suggests and
             * which cannot work: a re-created node is a different node. The question that separates
             * the two facts is `document.contains(originalNode)`, and an element that is PRESENT and
             * unreachable keeps its finding -- `SS_SF_TRAP=1` injects exactly that case.
             */
            const presence = unreachedReal.length > 0
                ? await page.evaluate('window.__sfkb.stampPresence('
                    + JSON.stringify(unreachedReal.map((u) => u.stamp)) + ')')
                : [];
            const presenceByStamp = new Map(presence.map((pr) => [String(pr.stamp), pr]));
            const unreachedPresent = [];
            const unreachedGone = [];
            const unreachedLeftTabOrder = [];

            /* AND A SECOND MEASUREMENT, FOR THE SAME REASON AS THE FIRST. A node can still be in
               the document and still not be a keyboard stop: `stampTabbables()` refuses
               `tabindex="-1"`, a disabled control, an `aria-hidden` or `inert` subtree and anything
               not rendered -- and it applies those tests BEFORE the walk. A rotating or
               self-updating widget can fail one of them DURING it.
               MEASURED on greentic home, both appearances, and with the autoplay control both
               ways: the unreached `div "Next slide"` ends the walk as
               `class="swiper-button-next swiper-button-disabled" tabindex="-1"`. Swiper's
               `updateNavigation()` takes the arrow out of the tab order when the slider has no next
               slide, and the enumeration ran before that pass. So Tab was right and the enumeration
               was early -- the same shape as the closed language dropdown and the roving radios.
               THIS ALSO REFUTES THE PREVIOUS PASS'S HYPOTHESIS rather than confirming it: it had
               reasoned, from one lost stamp plus one unstamped stop, that the node was being
               RE-CREATED, and sized a WeakMap identity scheme as the remedy. `replaced-nodes` is
               **0** -- the node is right where it was. The same end-state read settles it. */
            const ENUMERATION_TESTS = (now) => {
                if (now.tabindex === '-1') {
                    return 'tabindex="-1" at the end of the walk';
                }
                if (now.display === 'none' || now.visibility === 'hidden') {
                    return `${now.display === 'none' ? 'display:none' : 'visibility:hidden'} at the end of the walk`;
                }
                if (now.disabled) {
                    return 'disabled at the end of the walk';
                }
                if (now.ariaHidden) {
                    return now.ariaHidden + ' at the end of the walk';
                }
                if (now.inert) {
                    return now.inert + ' at the end of the walk';
                }

                return null;
            };

            for (const u of unreachedReal) {
                const pr = presenceByStamp.get(String(u.stamp));

                if (pr && pr.known && pr.present === false) {
                    unreachedGone.push(u);

                    continue;
                }

                const why = !NO_ENDSTATE && pr && pr.now ? ENUMERATION_TESTS(pr.now) : null;

                if (why !== null) {
                    unreachedLeftTabOrder.push({ u, why });

                    continue;
                }

                unreachedPresent.push(u);
            }

            for (const { u, why } of unreachedLeftTabOrder.slice(0, 6)) {
                const pr = presenceByStamp.get(String(u.stamp));

                findings.leftTabOrderConformant.push({
                    label,
                    el: short(u),
                    detail: `it was a keyboard stop when the page was enumerated and is ${why}`
                        + ` — class="${pr.now.classesNow}" — so Tab did not skip a control, the`
                        + ' control left the tab order while the walk was running. The enumeration'
                        + ' applies exactly these tests; it just applies them earlier.',
                });
            }

            for (const u of unreachedPresent.slice(0, 6)) {
                const pr = presenceByStamp.get(String(u.stamp));
                const now = pr && pr.now;

                findings.unreached.push({
                    label,
                    el: short(u),
                    note: 'still in the document after the walk, and Tab never focused it'
                        + (now
                            ? `; at the END of the walk: display=${now.display}`
                                + ` visibility=${now.visibility} tabindex=${now.tabindex}`
                                + ` size=${now.size}`
                                + (now.ariaHidden ? ' ' + now.ariaHidden : '')
                                + (now.inert ? ' ' + now.inert : '')
                                + (now.disabled ? ' disabled' : '')
                                + ` class="${now.classesNow}"`
                            : ''),
                });
            }

            for (const u of unreachedGone.slice(0, 6)) {
                const pr = presenceByStamp.get(String(u.stamp));

                findings.replacedNodeConformant.push({
                    label,
                    el: short(u),
                    detail: 'the enumerated node is NO LONGER IN THE DOCUMENT after the walk'
                        + (pr && pr.replaced !== null
                            ? ', and ' + pr.replaced + ' element(s) matching its tag and classes '
                                + 'are there now'
                            : '')
                        + ' — so Tab did not skip a control, the control was replaced while the '
                        + 'walk was running',
                });
            }

            for (const u of unreachedRoving.slice(0, 6)) {
                findings.rovingRadioConformant.push({
                    label,
                    el: short(u),
                    detail: 'radio group "' + u.radioGroup.name + '" ('
                        + u.radioGroup.members + ' members): Tab reaches the group once and '
                        + 'ArrowDown was MEASURED to move inside it, so skipping this member is '
                        + 'conformant',
                });
            }

            perPage.push({
                label,
                appearance: appearance.name,
                dir,
                injected,
                tabbable: before.length,
                stops: sequence.length,
                noIndicator: pageNoIndicator,
                weak: pageWeak,
                offscreen: pageOffscreen,
                nameless: pageNameless,
                inversions: inversions.length,
                unreached: unreachedReal.length,
                rovingRadio: unreachedRoving.length,
                clickOnly: clickOnly.length,
                twoTone: pageTwoTone,
                minRatio: ratios.length ? Math.min(...ratios) : null,
                minBand: bandFloors.length ? Math.min(...bandFloors) : null,
            });

            await context.close();
            }
        }
    } finally {
        await browser.close();
        server.close();
        fs.rmSync(captureDir, { recursive: true, force: true });
    }

    /* ------------------------------------------------------------- the appearance premise, first */
    let darkDidNotApply = 0;

    for (const [capture, byAppearance] of Object.entries(bodyBackgrounds)) {
        if (byAppearance.light === undefined || byAppearance.dark === undefined) {
            continue;
        }

        checks++;

        if (byAppearance.light === byAppearance.dark) {
            darkDidNotApply++;
            failures++;
            console.log(`  FAIL ${capture}: the dark row's body background is ${byAppearance.dark}, `
                + 'identical to the light row\'s, so the page did not re-theme and every dark '
                + 'reading from it is a light reading wearing a dark label.');
        }
    }

    /* ------------------------------------------------------------------------------- the report */
    console.log('\nPER PAGE');
    console.log('surface/theme/lang/appearance            dir  inj  tabbable stops  noInd weak 2ton offsc namel inver unre rrad click  minRing  minBand');

    for (const p of perPage) {
        console.log(
            p.label.padEnd(40)
            + p.dir.padEnd(5)
            + String(p.injected).padEnd(5)
            + String(p.tabbable).padEnd(9)
            + String(p.stops).padEnd(7)
            + String(p.noIndicator).padEnd(6)
            + String(p.weak).padEnd(5)
            + String(p.twoTone).padEnd(5)
            + String(p.offscreen).padEnd(6)
            + String(p.nameless).padEnd(6)
            + String(p.inversions).padEnd(6)
            + String(p.unreached).padEnd(5)
            + String(p.rovingRadio).padEnd(5)
            + String(p.clickOnly).padEnd(7)
            + (p.minRatio === null ? 'n/a      ' : (p.minRatio.toFixed(2) + ':1').padEnd(9))
            + (p.minBand === null ? 'n/a' : p.minBand.toFixed(2) + ':1')
        );
    }

    const totals = {
        noIndicator: findings.noIndicator.length,
        weak: findings.weakIndicator.length,
        offscreenFocus: findings.offscreenFocus.length,
        nameless: findings.nameless.length,
        order: findings.order.length,
        clickOnly: findings.clickOnly.length,
        unreached: findings.unreached.length,
        rovingRadio: findings.rovingRadioConformant.length,
        columnAdvance: findings.columnAdvanceConformant.length,
        replacedNode: findings.replacedNodeConformant.length,
        leftTabOrder: findings.leftTabOrderConformant.length,
        viewportFixed: findings.viewportFixedConformant.length,
        twoTone: findings.twoToneConformant.length,
    };

    for (const [name, list] of Object.entries(findings)) {
        if (list.length === 0) {
            continue;
        }

        /* The conformant bucket is NOT a finding list and must not read as one: the word
           "finding" in a heading is how a conformant reading becomes a defect in somebody's
           summary two documents later. */
        const CONFORMANT_HEADINGS = {
            rovingRadioConformant: 'ROVING RADIO GROUP MEMBERS (CONFORMANT, arrow path measured)',
            columnAdvanceConformant: 'GRID COLUMN ADVANCES (CONFORMANT, geometry measured)',
            replacedNodeConformant: 'REPLACED NODES (CONFORMANT, document presence measured)',
            leftTabOrderConformant: 'LEFT THE TAB ORDER DURING THE WALK (CONFORMANT, end state measured)',
            viewportFixedConformant: 'VIEWPORT-FIXED ENDS (CONFORMANT, computed position measured)',
            twoToneConformant: 'TWO-TONE INDICATORS (CONFORMANT, adjacent band pair measured)',
        };

        console.log(CONFORMANT_HEADINGS[name]
            ? `\n${CONFORMANT_HEADINGS[name]} — ${list.length}, first 12:`
            : `\n${name.toUpperCase()} — ${list.length} finding(s), first 12:`);

        for (const f of list.slice(0, 12)) {
            const extra = f.ratio !== undefined ? ` ${f.ratio.toFixed(2)}:1` : '';
            const note = f.note || f.detail || f.why || '';
            /* ORDER findings name BOTH ends. The first run printed an empty subject for all 72 of
               them, which made them uncountable as defects: "tab moved UP the page" is not
               actionable without knowing from what to what. */
            const ends = f.from ? ` [${f.from} -> ${f.to}]` : '';
            console.log(`  ${f.label}: ${f.el || ''}${extra}${note ? ' — ' + note : ''}${ends}`);
        }

        /*
         * AND THEN THE WHOLE CATEGORY BY SUBJECT, BECAUSE THE 12-LINE CAP HIDES ENTIRE SURFACES.
         *
         * Added 2026-12-01 after a real misreading of this harness's own output. `no-indicator`
         * read 48; the printed 12 were all `button "x"` on checkout, so checkout is what got
         * investigated -- and the per-page table showed the other 32 were on PRODUCT DETAIL, on
         * two themes, a different element nobody had looked at. The cap is sorted by capture name,
         * so whichever surface sorts first takes the whole list.
         *
         * A tally by subject cannot be truncated into a wrong conclusion the same way: every
         * distinct element in the category appears with its count, so "48" stops being one
         * element's problem by default. The detail list above is kept as well -- it carries the
         * label, the ratio and the note, which a tally cannot.
         */
        const bySubject = new Map();

        for (const f of list) {
            /* AN ORDER FINDING HAS NO SINGLE SUBJECT, AND KEYING ON ONE REPORTED "80 (no subject)".
               That is a tally that cannot be truncated into a wrong conclusion and also cannot be
               read at all -- which is the same failure as the 12-line cap, reached from the other
               side. An inversion IS the PAIR, so the pair is the subject. */
            const key = f.el || (f.from ? `${f.from} -> ${f.to}` : '(no subject)');
            bySubject.set(key, (bySubject.get(key) || 0) + 1);
        }

        if (bySubject.size > 1 || list.length > 12) {
            console.log(`  -- every one of the ${list.length}, by subject (the list above is capped at 12 and a cap sorts by capture name, so one surface can take the whole list):`);

            for (const [key, n] of [...bySubject.entries()].sort((a, b) => b[1] - a[1])) {
                console.log(`     ${String(n).padStart(4)}  ${key}`);
            }
        }
    }

    /* PER APPEARANCE, because one total cannot answer "is dark worse than light". The whole
       reason this dimension was added is that the recorded figure was light-only and did not say
       so; a combined total would repeat that mistake with a bigger number. */
    console.log('\nPER APPEARANCE');

    for (const appearance of APPEARANCES) {
        const rows = perPage.filter((p) => p.appearance === appearance.name);
        const sum = (key) => rows.reduce((t, r) => t + r[key], 0);
        const ringFloors = rows.map((r) => r.minRatio).filter((r) => r !== null);
        const bandFloorsHere = rows.map((r) => r.minBand).filter((r) => r !== null);

        console.log(`  ${appearance.name.padEnd(6)} pages=${String(rows.length).padEnd(3)}`
            + ` stops=${String(sum('stops')).padEnd(5)}`
            + ` no-indicator=${String(sum('noIndicator')).padEnd(4)}`
            + ` weak-indicator=${String(sum('weak')).padEnd(4)}`
            + ` offscreen=${String(sum('offscreen')).padEnd(4)}`
            + ` nameless=${String(sum('nameless')).padEnd(4)}`
            + ` order-inversions=${String(sum('inversions')).padEnd(4)}`
            + ` click-only=${String(sum('clickOnly')).padEnd(4)}`
            + ` unreached=${String(sum('unreached')).padEnd(4)}`
            + ` roving-radio=${String(sum('rovingRadio')).padEnd(4)}`
            + ` two-tone-conformant=${String(sum('twoTone')).padEnd(4)}`
            + ` worst-ring=${ringFloors.length ? Math.min(...ringFloors).toFixed(2) + ':1' : 'n/a'}`
            /* BOTH FLOORS, NEVER ONE. `worst-ring` is the token ring's contrast, the figure the
               owner ruled on; `worst-band` is the best band of the indicator at the stop where
               even that is lowest. Printing only the first would hide the remedy; printing only
               the second would erase the evidence for it. */
            + ` worst-band=${bandFloorsHere.length ? Math.min(...bandFloorsHere).toFixed(2) + ':1' : 'n/a'}`);
    }

    console.log(`\n${checks} checks on ${perPage.length} pages `
        + `(${APPEARANCES.length} appearances x ${perPage.length / APPEARANCES.length} captures). `
        + `${failures} premise/structural failure(s), of which ${darkDidNotApply} are captures that `
        + `did not re-theme. ${externalAborted} off-origin request(s) aborted.`);
    console.log('FINDINGS  no-indicator=' + totals.noIndicator
        + '  weak-indicator=' + totals.weak
        + '  offscreen-focus=' + totals.offscreenFocus
        + '  nameless=' + totals.nameless
        + '  order-inversions=' + totals.order
        + '  click-only=' + totals.clickOnly
        + '  unreached=' + totals.unreached);
    /* PRINTED ON ITS OWN LINE, NOT FOLDED INTO THE FIGURE ABOVE. These stops are conformant and
       are not defects, and they are also not nothing: if the arrow path ever stops working they
       move back into `unreached` and the line above grows. Both halves stay visible. */
    console.log('CONFORMANT (not counted above)  roving-radio-group-members=' + totals.rovingRadio
        + '  grid-column-advances=' + totals.columnAdvance
        + '  replaced-nodes=' + totals.replacedNode
        + '  left-the-tab-order=' + totals.leftTabOrder
        + '  viewport-fixed-ends=' + totals.viewportFixed
        + '  two-tone-indicators=' + totals.twoTone);
    console.log('INSTRUMENT  settle: ' + (NO_SETTLE ? 'OFF (SS_SF_NO_SETTLE=1 -- same-tick read, '
            + 'the pre-2026-12-01 instrument)' : 'on, cap ' + SETTLE_CAP_MS + 'ms'));
    console.log('INSTRUMENT  focus stops that looked indicator-LESS on the first read and HAD a '
        + 'ring once their own transition landed: ' + settleRescued
        + '  (these would have been reported as no-indicator by a same-tick read)');
    console.log('INSTRUMENT  focus stops that already looked indicator-ED on the first read and '
        + 'showed a DIFFERENT ring once it landed: ' + settleRecoloured
        + '  (these were measured at their START colour by a same-tick read)');

    const total = failures + totals.noIndicator + totals.weak + totals.offscreenFocus
        + totals.nameless + totals.clickOnly + totals.unreached + totals.order;

    if (selfTest) {
        console.log('\nSELF-TEST: the run must NOT be clean. '
            + (total > 0 ? 'OK — it reported findings.' : 'BROKEN — it reported nothing.'));
        process.exit(total > 0 ? 0 : 1);
    }

    process.exit(total === 0 ? 0 : 1);
}

/* ================================================================================================
   EXPORTED FOR THE DOCUMENTATION-CENTRE HARNESS, AND DELIBERATELY NOT COPIED INTO IT.
   ================================================================================================

   `check-platform-docs-keyboard-live.cjs` measures the same three things (tab order, focus
   visibility, accessible name) on the four pages of the platform documentation centre. It requires
   these rather than holding its own copies, for the reason `measure-payment-surface-a11y.cjs`
   already records about `contrast()` and `rgba()`: a duplicate is a different thing under test.

   THE SETTLE LOGIC IS THE DECISIVE CASE. `indicatorColour()` and `transitionSettleMs()` carry three
   corrections measured on real pages this month -- an `outline-color` animating from transparent, an
   `outline-style` flipping discretely while width, colour and offset still animate, and a cap that
   sat BELOW the element's own declared 0.5s transition. Between them those produced, and then
   withdrew, 32 and then 152 invented findings. A second implementation of that reasoning would not
   be a second instrument; it would be the first one's earlier, wrong version, and it would report
   a page of WCAG failures against correct views.

   Additive only: nothing above this line reads `module.exports`, so the storefront run is
   byte-for-byte the run it was before these names left the file. */
Object.assign(module.exports, {
    APPEARANCES,
    INSTRUMENT,
    MAX_TAB_PRESSES,
    MIME,
    MIN_INDICATOR_CONTRAST,
    SETTLE_CAP_MS,
    indicatorColour,
    indicatorDelta,
    orderInversions,
    playwright,
    serve,
    short,
    transitionSettleMs,
});

if (require.main === module) {
    main().catch((e) => {
        console.error(String(e && e.stack ? e.stack : e));
        process.exit(2);
    });
}
