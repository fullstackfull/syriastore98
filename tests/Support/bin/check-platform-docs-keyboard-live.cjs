#!/usr/bin/env node
/**
 * P03-D-07 -- THE DOCUMENTATION CENTRE'S KEYBOARD OPERABILITY, MEASURED IN A REAL BROWSER.
 * =================================================================================================
 *
 * `P03-D-07` asks for the documentation centre to be accessible "verified to the project's
 * standard". What existed was an axe run: 0 WCAG A/AA nodes over four surfaces in four
 * combinations, and the project said plainly what that is worth --
 * `PHASE-03-M7-INTEGRATION.md` §7: *"Zero axe violations is not an accessibility pass. axe
 * automates roughly a third of WCAG."* The row's own `Gap` field named the missing third:
 * *"Keyboard order, focus management and label quality unmeasured, as the project itself states."*
 *
 * This is that measurement. It is the same instrument the storefront is measured with, pointed at
 * the four docs pages, in both languages and both appearances -- 16 pages.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT ONLY A BROWSER CAN ANSWER, AND WHY EACH NEEDS ONE
 * -------------------------------------------------------------------------------------------------
 *
 *   A  TAB ORDER. The sequence is produced by the engine from the DOM, `tabindex`, `display`,
 *      `visibility`, `inert` and the layout -- not readable from Blade. IN RTL IT IS NOT A MIRROR
 *      OF THE LTR ANSWER, and this surface is the shape where that bites: breadcrumb, then an
 *      aside listing fifteen categories, then the article column, laid out in two directions.
 *
 *   B  FOCUS MANAGEMENT. `:focus-visible` matches only for KEYBOARD focus, so `element.focus()`
 *      from script does not test it -- the ring has to be reached by Tab. And the question is not
 *      "is a rule declared" but "does the indicator differ from the unfocused state AND clear 3:1
 *      against the thing it is drawn on" (WCAG 1.4.11). The platform site runs in the design
 *      system's `auto` scheme, so both appearances are real repaints over different backdrops.
 *      THE SKIP LINK IS MEASURED SEPARATELY AND BY ACTIVATION, because a skip link that is first
 *      in the DOM is not a skip link that works: `#ss-ps-main` is a `<main>` with no `tabindex`,
 *      and whether Enter then continues the tab sequence inside it is a question about the
 *      engine's sequential-focus-navigation starting point, not about the markup.
 *
 *   C  LABEL QUALITY. The COMPUTED accessible name, from every mechanism that really supplies one
 *      -- `aria-label`, `aria-labelledby`, a `<label for>`, an `<img alt>` inside a link, the text.
 *      The instrument's own comment records two gaps found here by checking the markup instead of
 *      trusting the reading, each of which would have become a page of invented WCAG findings.
 *
 * -------------------------------------------------------------------------------------------------
 *  NOTHING IS REIMPLEMENTED. EVERY VERDICT COMES FROM THE STOREFRONT HARNESS.
 * -------------------------------------------------------------------------------------------------
 *
 * `check-storefront-keyboard-live.cjs` exports the in-page instrument and the four functions that
 * turn its readings into verdicts, and this file requires them. That is the rule
 * `measure-payment-surface-a11y.cjs` already records about `contrast()` and `rgba()`: a duplicate
 * is a different thing under test.
 *
 * THE SETTLE LOGIC IS THE DECISIVE CASE FOR DOING IT THIS WAY. `indicatorColour()` and
 * `transitionSettleMs()` carry three corrections measured on real pages this month -- an
 * `outline-color` animating from transparent, an `outline-style` flipping discretely while width,
 * colour and offset still animate, and a settle cap that sat BELOW the element's own declared 0.5s
 * transition. Between them those produced, and then withdrew, 32 and then 152 invented findings. A
 * second implementation of that reasoning here would not be a second instrument; it would be the
 * first one's earlier, wrong version, reporting a page of WCAG failures against correct views.
 *
 * WHAT IS DELIBERATELY *NOT* CARRIED OVER, and why, because an unexplained omission reads as an
 * oversight:
 *
 *   - THE TAILWIND PREMISE. The storefront loads `themes/<theme>/assets/js/tailwind.js`, the
 *     runtime JIT CDN, and injects 270-294 rules after load, so a colour read without it is read
 *     against a cascade no shopper sees. The platform site loads NO runtime JIT: two local
 *     stylesheets, asserted present by the capture test. Carrying the premise over would fail
 *     every page for the absence of something this surface correctly does not have.
 *
 *   - THE CAROUSEL CONTROL AND THE OFF-CANVAS CASES. There is no Swiper and no roving radio group
 *     on any docs page; the conformant buckets those exist for would be dead code dressed as rigour.
 *     `replaced-node` and `left-tab-order` ARE kept, because they are the two questions that
 *     separate a real unreachable control from a node that stopped being a stop during the walk,
 *     and the answer must be measured rather than assumed about a page that carries scripts.
 *
 *   - EGRESS IS ASSERTED AT ZERO RATHER THAN COUNTED. The storefront layouts each reference one
 *     off-origin stylesheet (Google Fonts), so that harness counts aborts and reports them. This
 *     layout references no other origin at all and `PlatformSiteAssetsAreLocalTest` fails the build
 *     if that stops being true, so a single abort here is a FAILURE: it means an off-origin
 *     reference arrived and the measurement is of a page the reader would not get.
 *     THE CLASS NAME IN THIS SENTENCE WAS WRONG UNTIL 2026-12-06 -- it read
 *     `PlatformAssetsAreLocalTest`, with `Site` missing -- and the correction is worth a line
 *     because of what the error nearly cost. `BrowserHarnessOwnershipTest` found it by looking for
 *     citations of tests that do not exist, the conclusion drawn was that the safeguard had been
 *     claimed in prose and never built, and a replacement was most of the way written before
 *     `git status` showed `M` rather than `??` on a file that was supposed to be new. The existing
 *     test had been there since M5. A census keyed on "this name is not in the index" cannot tell
 *     a missing test from a misspelled citation and reports the first, so that test now offers
 *     near-matches in its failure message. The real gap it did have -- a protocol-relative
 *     `//cdn` and an `<img srcset>` both passed it -- is closed in the same change.
 *
 * -------------------------------------------------------------------------------------------------
 *  PRECONDITIONS -- it fails loudly rather than reporting a clean pass without them
 * -------------------------------------------------------------------------------------------------
 *
 *   - node with a resolvable Playwright (PLAYWRIGHT env var, a global install, or node_modules);
 *   - php on PATH: the captures come from `PlatformDocsKeyboardMeasurementTest`, which asserts the
 *     landed path, the surface (through the canonical the layout computes from the route), the
 *     direction, the colour scheme and both stylesheets before writing a single file out.
 *
 * -------------------------------------------------------------------------------------------------
 *  KNOBS, all off by default
 * -------------------------------------------------------------------------------------------------
 *
 *   SS_DOCS_PORT=<n>        the local origin's port (default 8994, one above the storefront's, so
 *                           a docs run and a storefront run do not collide)
 *   SS_DOCS_ONLY=<substr>   measure only the captures whose filename contains it. NARROWS the run;
 *                           the figures it prints are not the published set and it says so.
 *   SS_DOCS_SELFTEST=1      POSITIVE CONTROL. Kills every focus ring on the page before the walk.
 *                           A run with this on MUST report findings; a green one means the
 *                           instrument is not reading what it claims to.
 *   SS_DOCS_TRAP=1          POSITIVE CONTROL for the unreached bucket: injects a visible, tabbable,
 *                           self-blurring link, which must be reported as UNREACHED. MEASURED at
 *                           1,372, not 16, and the figure is not a bug: the link blurs itself, so
 *                           focus leaves the document, the walk ends there, and every stop after it
 *                           is unreached too. The control proves the bucket reports; it is not a
 *                           count of pages or of traps.
 *   SS_DOCS_NO_SETTLE=1     read the indicator in the same tick as the press, i.e. the instrument's
 *                           own earlier, wrong behaviour. For reproducing a withdrawn figure.
 *   SS_DOCS_NO_STICKY=1     NEGATIVE CONTROL for the pinned-sticky reclassification: treat a
 *                           sticky column as in flow, which must reproduce the 48 geometric
 *                           inversions the first run reported.
 */
'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const STOREFRONT = require('./check-storefront-keyboard-live.cjs');
const {
    APPEARANCES, INSTRUMENT, MAX_TAB_PRESSES, MIN_INDICATOR_CONTRAST,
    contrast, indicatorColour, indicatorDelta, orderInversions, playwright, rgba, serve, short,
    transitionSettleMs,
} = STOREFRONT;

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_DOCS_PORT || 8994);
const ONLY = process.env.SS_DOCS_ONLY || '';
const SELF_TEST = process.env.SS_DOCS_SELFTEST === '1';
const TRAP = process.env.SS_DOCS_TRAP === '1';
const NO_SETTLE = process.env.SS_DOCS_NO_SETTLE === '1';
const NO_STICKY = process.env.SS_DOCS_NO_STICKY === '1';

/* The storefront's `serve()` binds `PORT` from its own module scope, so a docs run on a different
   port needs its own server rather than that function. It is six lines and it is not a verdict:
   duplicating a static file server is not the hazard this file's docblock is about. */
const http = require('http');

function serveDocs(captureDir) {
    const roots = [
        { prefix: '/__capture/', dir: captureDir },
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
                    'content-type': STOREFRONT.MIME[path.extname(file).toLowerCase()]
                        || 'application/octet-stream',
                });

                /* The capture's asset origin is rewritten at serve time, for the same reason the
                   storefront harness does it: `asset()` builds ABSOLUTE urls from APP_URL
                   (`http://localhost` under .env.testing), so without this the two stylesheets
                   would be fetched from a host that is not this server and aborted as egress --
                   and every colour below would be measured against no stylesheet at all. */
                if (path.extname(file).toLowerCase() === '.html') {
                    res.end(String(fs.readFileSync(file))
                        .split('http://localhost/').join(`http://127.0.0.1:${PORT}/`));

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

/* Kills every focus indicator. The POSITIVE CONTROL: a run with this on must not be green. */
const KILL_RINGS = `(function () {
    var s = document.createElement('style');
    s.textContent = '*, *::before, *::after { outline: 0 none transparent !important;'
        + ' box-shadow: none !important; border-color: inherit !important; }';
    document.head.appendChild(s);
})()`;

async function main() {
    const { chromium } = playwright();
    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'docskb-'));

    console.log('Capturing the four documentation surfaces through the Feature test...');
    execFileSync(
        'php',
        ['artisan', 'test', 'tests/Feature/Documentation/PlatformDocsKeyboardMeasurementTest.php',
            '--filter', 'test_every_captured_docs_surface_is_the_surface_and_the_direction_it_claims'],
        {
            cwd: REPO,
            stdio: 'inherit',
            env: Object.assign({}, process.env, { SS_DOCS_HTML_DIR: captureDir }),
        }
    );

    let captures = fs.readdirSync(captureDir).filter((f) => f.endsWith('.html')).sort();

    if (ONLY !== '') {
        captures = captures.filter((f) => f.includes(ONLY));
        console.log(`SS_DOCS_ONLY="${ONLY}" -- NARROWED RUN. These figures are not the published `
            + 'set; re-run with the variable unset for that.');
    }

    if (captures.length === 0) {
        throw new Error('PRECONDITION: the Feature test wrote no captures, so this run proves nothing.');
    }

    if (SELF_TEST) {
        console.log('SS_DOCS_SELFTEST=1 -- every focus ring is killed before the walk. This run '
            + 'MUST report findings.');
    }

    console.log(`\n${captures.length} captures x ${APPEARANCES.length} appearances = `
        + `${captures.length * APPEARANCES.length} pages.\n`);

    const server = await serveDocs(captureDir);
    const browser = await chromium.launch();

    let checks = 0;
    let failures = 0;
    let externalAborted = 0;
    let settleRescued = 0;
    let settleRecoloured = 0;

    const findings = {
        noIndicator: [], weakIndicator: [], offscreenFocus: [], nameless: [],
        clickOnly: [], order: [], unreached: [], skipLink: [],
        /* CONFORMANT, counted and printed, kept out of the failure sum: a node the walk
           enumerated that had left the document by the end of it. Tab cannot reach what is gone. */
        replacedNodeConformant: [],
        /* CONFORMANT: still in the document at the end of the walk, but no longer a keyboard stop
           by one of the enumeration's OWN tests. */
        leftTabOrderConformant: [],
        /* CONFORMANT, measured twice: a geometric order inversion whose ends sit in a pinned
           `position: sticky` box and are in document order in the scroll-0 frame. */
        stickyPinnedConformant: [],
    };

    const perPage = [];
    const bodyBackgrounds = {};

    try {
        for (const capture of captures) {
            const m = capture.match(/^docs-(index|category|article|search)-(en|ar)\.html$/);

            if (!m) {
                throw new Error(`unparseable capture name: ${capture}`);
            }

            const [, surface, lang] = m;

            for (const appearance of APPEARANCES) {
                const label = `${surface}/${lang}/${appearance.name}`;
                const context = await browser.newContext({
                    viewport: { width: 1440, height: 900 },
                    deviceScaleFactor: 1,
                    colorScheme: appearance.colorScheme,
                });
                const page = await context.newPage();

                /* ZERO EGRESS, ASSERTED. See the docblock: this layout references no other
                   origin, so an abort is a finding rather than a count. */
                await page.route('**/*', (route) => {
                    const url = route.request().url();

                    if (url.startsWith(`http://127.0.0.1:${PORT}`) || url.startsWith('data:')
                        || url.startsWith('blob:') || url.startsWith('about:')) {
                        return route.continue();
                    }

                    externalAborted++;
                    console.log(`  FAIL ${label}: off-origin request ${url} -- the platform site `
                        + 'references no other origin, so this page is not the one a reader gets');

                    return route.abort();
                });

                await page.goto(`http://127.0.0.1:${PORT}/__capture/${capture}`,
                    { waitUntil: 'load' });

                /* `data-ss-theme="auto"` follows prefers-color-scheme, which the context already
                   sets, so the explicit arm the storefront needs is not used here. The repaint is
                   PROVED below rather than assumed, by the body background of the two runs. */
                await page.waitForTimeout(120);
                await page.addScriptTag({ content: INSTRUMENT });

                if (SELF_TEST) {
                    await page.evaluate(KILL_RINGS);
                }

                const bodyBackground = await page.evaluate(
                    'getComputedStyle(document.body).backgroundColor'
                );

                bodyBackgrounds[capture] = bodyBackgrounds[capture] || {};
                bodyBackgrounds[capture][appearance.name] = bodyBackground;

                /* ------------------------------------------------- premises, before any reading */
                const dir = await page.evaluate('window.__sfkb.dir()');

                checks++;

                if (dir !== (lang === 'ar' ? 'rtl' : 'ltr')) {
                    failures++;
                    console.log(`  FAIL ${label}: document dir is "${dir}", so this is not the `
                        + `${lang} reading`);
                }

                /* ------------------------------------------- A/B/C: enumerate, then Tab through */
                if (TRAP) {
                    await page.evaluate('window.__sfkb.injectFocusTrap()');
                    console.log(`  TRAP ${label}: a tabbable, visible, self-blurring link was `
                        + 'injected; it must be reported as UNREACHED');
                }

                const before = await page.evaluate('window.__sfkb.stampTabbables()');
                const byStamp = new Map(before.map((d) => [d.stamp, d]));

                checks++;

                if (before.length < 5) {
                    failures++;
                    console.log(`  FAIL ${label}: only ${before.length} tabbable elements were `
                        + 'found, so the enumeration is broken and every reading below is vacuous');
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
                        break;                      // focus left the document
                    }

                    /* THE SETTLE. A computed style read in the same tick as the press is the START
                       of any transition, not the state the reader sees. Delegated entirely: see
                       the docblock on why a second copy of this reasoning would be the wrong one. */
                    const settleFor = transitionSettleMs(active);
                    const firstRead = indicatorColour(active);

                    if (settleFor > 0 && !NO_SETTLE) {
                        await page.waitForTimeout(settleFor);

                        const settled = await page.evaluate('window.__sfkb.activeDescription()');

                        if (settled && settled.stamp === active.stamp) {
                            const after = indicatorColour(settled);

                            if ((!firstRead || firstRead.invisible) && after && !after.invisible) {
                                settleRescued++;
                            } else if (firstRead && !firstRead.invisible
                                && settled.outline !== active.outline) {
                                settleRecoloured++;
                            }

                            active = settled;
                        }
                    }

                    if (active.stamp !== null && seen.has(active.stamp)) {
                        break;                      // wrapped
                    }

                    if (active.stamp !== null) {
                        seen.add(active.stamp);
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

                /* B -- focus visibility and C -- accessible name, per stop. */
                let pageNoIndicator = 0;
                let pageWeak = 0;
                let pageOffscreen = 0;
                let pageNameless = 0;
                const ratios = [];

                for (const after of sequence) {
                    const unfocused = after.stamp !== null ? byStamp.get(after.stamp) : null;

                    if (!unfocused) {
                        continue;                   // a stop the enumeration never stamped
                    }

                    checks++;

                    if (after.offscreen) {
                        pageOffscreen++;
                        findings.offscreenFocus.push({
                            label,
                            el: short(after),
                            detail: `rect x=${after.left}..${after.right} y=${after.top} is `
                                + `outside the ${after.viewportWidth}px viewport`,
                        });
                    }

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

                    const surfaceColour = colour.drawnOn === 'parent'
                        ? after.parentBackdrop : after.backdrop;
                    const ratio = contrast(colour.colour.slice(0, 3), rgba(surfaceColour).slice(0, 3));

                    ratios.push(ratio);

                    if (ratio < MIN_INDICATOR_CONTRAST) {
                        pageWeak++;
                        findings.weakIndicator.push({
                            label,
                            el: short(after),
                            ratio,
                            detail: `${colour.kind} offset ${colour.offset} drawn on the `
                                + `${colour.drawnOn}: ring ${colour.colour.slice(0, 3).join(',')} `
                                + `on ${surfaceColour} = ${ratio.toFixed(2)}:1`,
                        });
                    }
                }

                /* A -- tab order against reading order, in this document's own direction. */
                const inversions = orderInversions(sequence, dir);

                checks++;

                /* ===========================================================================
                   A PINNED STICKY COLUMN IS NOT A READING-ORDER DEFECT, AND THE FIRST RUN
                   REPORTED 48 OF THEM. MEASURED, NOT REASONED ABOUT.
                   ===========================================================================

                   `.ss-ps-docs__aside` is `position: sticky`, and the shared instrument treats
                   `fixed` ONLY, NEVER `sticky` -- deliberately, with its reason written down: a
                   sticky HEADER is in flow, it scrolls with the document until it pins, and
                   excusing sticky wholesale "would hide a real focus-order defect in exactly the
                   component most likely to have one". That decision is right for a header and it
                   is what makes this surface need one more step rather than an exemption.

                   WHAT A PINNED STICKY COLUMN DOES TO A GEOMETRIC TEST. The order test compares
                   `getBoundingClientRect().top + window.scrollY`. For an element in flow that is
                   its document position. For one inside a sticky box that has PINNED, it is not:
                   the box stops moving with the document, so the sum grows with the scroll. Tab
                   scrolls each stop into view, so a 77-link sticky column is read at a different
                   offset on nearly every press.

                   MEASURED, both frames, `docs-article-en`:

                     ENUMERATION at scrollY=0   "Your account" y=943, then "Staff and what they
                                                can do" y=971 -- and the whole column is monotone
                                                from y=943 to y=2630 across 43 stops.
                     DURING THE WALK            the same two stops read y=1350 and y=959.

                   The DOM order is correct and the pinned frame is what moved. 4 transitions per
                   page x 12 pages = the 48 findings, in exactly the three surfaces that render the
                   column and none on `index`, which does not.

                   SO THE RECLASSIFICATION IS A SECOND MEASUREMENT, NOT AN EXEMPTION, and it has
                   two conditions. An inversion is conformant only when (1) one of its ends is
                   inside a sticky box, AND (2) the SAME two stops are in the correct order in the
                   scroll-0 enumeration, which is one layout and therefore the right frame for a
                   geometric test. A genuine DOM-order inversion inside a sticky column fails (2)
                   and is still reported -- which is the defect the shared instrument's comment is
                   protecting, kept.

                   AND IT HAS A NEGATIVE CONTROL. `SS_DOCS_NO_STICKY=1` turns the step off and must
                   reproduce the 48, so a quiet run can always be shown to be quiet for this reason
                   and not because the order test stopped reading. */
                for (const inv of inversions) {
                    const stickyEnd = inv.from.outOfFlow === 'sticky'
                        || inv.to.outOfFlow === 'sticky';
                    const atRest = inv.from.stamp !== null && inv.to.stamp !== null
                        ? [byStamp.get(inv.from.stamp), byStamp.get(inv.to.stamp)]
                        : [null, null];

                    checks++;

                    if (!NO_STICKY && stickyEnd && atRest[0] && atRest[1]
                        && atRest[1].top + atRest[1].height > atRest[0].top) {
                        findings.stickyPinnedConformant.push({
                            label,
                            from: short(inv.from),
                            to: short(inv.to),
                            detail: `one end is inside a \`position: sticky\` box. During the walk `
                                + `the pinned frame read y=${inv.from.top} then y=${inv.to.top}; at `
                                + `scrollY=0 the same two stops are y=${atRest[0].top} then `
                                + `y=${atRest[1].top}, which is the document order.`,
                        });

                        continue;
                    }

                    if (findings.order.length < 240) {
                        findings.order.push({
                            label,
                            detail: inv.detail
                                + (stickyEnd && atRest[0] && atRest[1]
                                    ? ` AND IT IS INVERTED AT REST TOO: at scrollY=0 these stops `
                                        + `are y=${atRest[0].top} then y=${atRest[1].top}, so the `
                                        + 'sticky frame is not the explanation.'
                                    : ''),
                            from: short(inv.from),
                            to: short(inv.to),
                            kind: inv.kind,
                        });
                    }
                }

                /* Anything enumerated as tabbable that Tab never reached -- classified at the END
                   of the walk, because the whole point is that something may have changed. */
                const unreachedReal = before.filter((d) => !seen.has(d.stamp));
                const presence = unreachedReal.length > 0
                    ? await page.evaluate('window.__sfkb.stampPresence('
                        + JSON.stringify(unreachedReal.map((u) => u.stamp)) + ')')
                    : [];
                const presenceByStamp = new Map(presence.map((pr) => [String(pr.stamp), pr]));

                let pageUnreached = 0;

                for (const u of unreachedReal) {
                    const pr = presenceByStamp.get(String(u.stamp));

                    checks++;

                    if (pr && pr.present === false) {
                        findings.replacedNodeConformant.push({
                            label,
                            el: short(u),
                            detail: `left the document during the walk (${pr.replaced} node(s) now `
                                + 'match its signature)',
                        });
                        continue;
                    }

                    /* STILL THERE, BUT IS IT STILL A STOP? Every attribute the enumeration itself
                       tests is re-read, so a node since hidden, disabled or taken out of the tab
                       order says so instead of being reported as an unexplained defect. */
                    const now = pr && pr.now ? pr.now : null;
                    const leftOrder = now && (now.tabindex === '-1' || now.disabled
                        || now.inert || now.ariaHidden || now.rendered === false);

                    if (leftOrder) {
                        findings.leftTabOrderConformant.push({
                            label,
                            el: short(u),
                            detail: 'stopped being a keyboard stop during the walk: '
                                + JSON.stringify(now),
                        });
                        continue;
                    }

                    pageUnreached++;
                    findings.unreached.push({
                        label,
                        el: short(u),
                        detail: now ? JSON.stringify(now) : 'present, and the enumeration\'s own '
                            + 'tests still call it a stop',
                    });
                }

                /* C -- controls that respond to a click and not to the keyboard. */
                const clickOnly = await page.evaluate('window.__sfkb.clickOnlyControls()');

                checks++;

                for (const c of clickOnly) {
                    findings.clickOnly.push({ label, el: short(c), why: c.why });
                }

                /* ===========================================================================
                   THE SKIP LINK IS PROBED LAST, AFTER A RELOAD, AND THAT ORDER IS A MEASURED
                   CORRECTION RATHER THAN A PREFERENCE.
                   ===========================================================================

                   It was first, which reads as the natural order: the skip link is the first tab
                   stop, so probe it with the first Tab. That produced 176 findings in the
                   "visible, tabbable, never reached" bucket -- 11 on every one of the 16 pages,
                   and the 11 were the skip link itself, the brand mark and the nine header nav
                   links. Every one of them is reachable; the instrument had moved the starting
                   point out from under its own walk.

                   WHY, precisely, because the mechanism is the thing worth carrying: pressing
                   Enter on the skip link sets the document's SEQUENTIAL FOCUS NAVIGATION STARTING
                   POINT to `#ss-ps-main` -- which is the engine behaviour that makes the skip link
                   work at all on a `<main>` with no `tabindex`, i.e. the very fact being measured.
                   The walk's reset is `document.body.focus()`, and `<body>` is not focusable, so
                   it is a no-op: the starting point survived it and the walk began inside `main`.

                   A reset that CANNOT be trusted is the general shape here, so the fix is not a
                   better reset but a fresh document. The probe runs last, after a reload, and the
                   walk sees a page nothing has navigated. */
                await page.reload({ waitUntil: 'load' });
                await page.waitForTimeout(120);
                await page.addScriptTag({ content: INSTRUMENT });

                /* ------------------------------------------------ the skip link, BY ACTIVATION */
                /* FIRST, because it must be the first stop, and separately from the walk because
                   the question is whether Enter MOVES THE SEQUENCE -- which no inventory of
                   markup can answer and which this layout's `<main>` carries no `tabindex` for. */
                await page.evaluate('document.body.focus && document.body.focus()');
                await page.evaluate('window.scrollTo(0, 0)');
                await page.keyboard.press('Tab');

                const first = await page.evaluate('window.__sfkb.activeDescription()');

                checks++;

                if (!first || first.href !== '#ss-ps-main') {
                    failures++;
                    findings.skipLink.push({
                        label,
                        detail: `the first tab stop is ${first ? short(first) : 'nothing'}, not the `
                            + 'skip link. A reader who cannot see the page has to tab the whole '
                            + 'header before reaching the article (WCAG 2.4.1).',
                    });
                } else {
                    await page.keyboard.press('Enter');
                    await page.waitForTimeout(80);
                    await page.keyboard.press('Tab');

                    const afterSkip = await page.evaluate(
                        'window.__sfkb.activeDescription() && (function () {'
                        + ' var a = document.activeElement;'
                        + ' var main = document.getElementById("ss-ps-main");'
                        + ' return { inMain: !!(main && main.contains(a)),'
                        + '          el: a.tagName.toLowerCase() + "." + String(a.className||"").slice(0,40) };'
                        + '})()'
                    );

                    checks++;

                    if (!afterSkip || !afterSkip.inMain) {
                        findings.skipLink.push({
                            label,
                            detail: 'activating the skip link does not move the tab sequence into '
                                + `#ss-ps-main -- the next stop was ${afterSkip ? afterSkip.el : 'nothing'}. `
                                + 'The link scrolls and the keyboard carries on through the header, '
                                + 'so the skip is visual only.',
                        });
                    }
                }


                perPage.push({
                    label,
                    tabbable: before.length,
                    stops: sequence.length,
                    noIndicator: pageNoIndicator,
                    weak: pageWeak,
                    offscreen: pageOffscreen,
                    nameless: pageNameless,
                    unreached: pageUnreached,
                    inversions: inversions.length,
                    minRatio: ratios.length ? Math.min.apply(null, ratios) : null,
                    background: bodyBackground,
                });

                await context.close();
            }
        }

        /* ------------------------------------------------------------- the appearance premise */
        /* A dark run whose body background equals the light one did not re-theme, and every
           reading from it is a light-mode reading wearing a dark label. */
        for (const capture of Object.keys(bodyBackgrounds)) {
            const bg = bodyBackgrounds[capture];

            checks++;

            if (bg.light && bg.dark && bg.light === bg.dark) {
                failures++;
                console.log(`  FAIL ${capture}: light and dark both painted ${bg.light}, so the `
                    + 'dark half of this page never happened');
            }
        }

        /* ------------------------------------------------------------------------ the report */
        console.log('\nPER PAGE');
        console.log('  surface/lang/appearance        tabbable stops  noInd weak offs name unre inv  minRing  background');

        for (const r of perPage) {
            console.log('  ' + r.label.padEnd(30)
                + String(r.tabbable).padStart(8)
                + String(r.stops).padStart(6)
                + String(r.noIndicator).padStart(7)
                + String(r.weak).padStart(5)
                + String(r.offscreen).padStart(5)
                + String(r.nameless).padStart(5)
                + String(r.unreached).padStart(5)
                + String(r.inversions).padStart(4)
                + (r.minRatio === null ? '      -  ' : (r.minRatio.toFixed(2) + ':1').padStart(9))
                + '  ' + r.background);
        }

        const buckets = [
            ['no focus indicator (WCAG 2.4.7)', findings.noIndicator],
            [`focus indicator below ${MIN_INDICATOR_CONTRAST}:1 (WCAG 1.4.11)`, findings.weakIndicator],
            ['focus leaves the visible page (WCAG 2.4.3/2.4.7)', findings.offscreenFocus],
            ['no accessible name (WCAG 4.1.2/2.4.4)', findings.nameless],
            ['tab order against reading order (WCAG 2.4.3)', findings.order],
            ['visible, tabbable, never reached by Tab', findings.unreached],
            ['click-only control (WCAG 2.1.1)', findings.clickOnly],
            ['skip link (WCAG 2.4.1)', findings.skipLink],
        ];

        for (const [name, list] of buckets) {
            console.log(`\n${name.toUpperCase()}: ${list.length}`);

            for (const f of list.slice(0, 12)) {
                console.log(`  ${f.label}  ${f.el || ''}`
                    + (f.ratio !== undefined ? `  ${f.ratio.toFixed(2)}:1` : '')
                    + (f.detail ? `\n      ${f.detail}` : '')
                    + (f.note ? `\n      ${f.note}` : '')
                    + (f.why ? `\n      ${f.why}` : '')
                    + (f.from ? `\n      from ${f.from}\n      to   ${f.to}` : ''));
            }

            if (list.length > 12) {
                console.log(`  ... and ${list.length - 12} more`);
            }
        }

        console.log('\nCONFORMANT, counted and printed, NOT in the failure sum:');
        console.log(`  node left the document during the walk: ${findings.replacedNodeConformant.length}`);
        console.log(`  stopped being a keyboard stop during the walk: ${findings.leftTabOrderConformant.length}`);
        console.log('  geometric order inversion inside a PINNED sticky column, in document order '
            + `at scrollY=0: ${findings.stickyPinnedConformant.length}`
            + (NO_STICKY ? '  (SS_DOCS_NO_STICKY=1 -- the step is OFF, so this is 0 by design)' : ''));

        for (const f of findings.stickyPinnedConformant.slice(0, 3)) {
            console.log(`    ${f.label}  ${f.from} -> ${f.to}\n      ${f.detail}`);
        }

        console.log('\nINSTRUMENT');
        console.log(`  settle: ${NO_SETTLE ? 'OFF (SS_DOCS_NO_SETTLE=1 -- same-tick read)' : 'on'}`);
        console.log(`  stops that looked indicator-LESS first and HAD a ring once settled: ${settleRescued}`);
        console.log(`  stops that looked indicator-ED first and showed a DIFFERENT ring: ${settleRecoloured}`);
        console.log(`  off-origin requests aborted: ${externalAborted} (must be 0)`);
        console.log(`  checks: ${checks}`);

        const total = failures
            + findings.noIndicator.length + findings.weakIndicator.length
            + findings.offscreenFocus.length + findings.nameless.length
            + findings.order.length + findings.unreached.length
            + findings.clickOnly.length + findings.skipLink.length
            + externalAborted;

        if (SELF_TEST) {
            console.log(`\nSELF-TEST: ${total} finding(s) with every ring killed. `
                + (total > 0
                    ? 'The instrument reads what it claims to.'
                    : 'ZERO -- THE INSTRUMENT IS NOT READING FOCUS AT ALL.'));

            process.exit(total > 0 ? 0 : 1);
        }

        console.log(`\n${total === 0 ? 'PASS' : 'FAIL'}: ${total} finding(s) across `
            + `${perPage.length} pages.`);

        process.exit(total === 0 ? 0 : 1);
    } finally {
        browser.close().catch(() => {});
        server.close();
    }
}

if (require.main === module) {
    main().catch((e) => {
        console.error(String(e && e.stack ? e.stack : e));
        process.exit(2);
    });
}
