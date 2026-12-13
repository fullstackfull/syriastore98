#!/usr/bin/env node
/**
 * P01-G8 — STOREFRONT TEXT CONTRAST ON RENDERED PAGES, ARABIC (RTL) AND ENGLISH (LTR).
 * =================================================================================================
 *
 * `docs/development/phase-1/14-PHASE-01-ACCEPTANCE-CRITERIA.md` §G step 8 asks for:
 *
 *     "Storefront and theme compatibility, Arabic (RTL) and English (LTR), contrast-checked"
 *
 * The `P01-G8` row records what was missing: *"the token-level contrast gate is in CI; rendered-page
 * checking is not"*, with the criterion left to *"one session with a rendered app and staging"* that
 * never happened. `check-contrast.py` reads the DESIGN SYSTEM'S TOKENS. That is a different question
 * from "what does a shopper's browser actually paint", and this repository has three recorded cases
 * of the token answer and the painted answer disagreeing -- a utility beating the theme sheet on
 * source order, a theme declaring its brand colour twice with the JS copy winning, and a tone class
 * changing the measured ratio not at all because a host rule carried `!important`.
 *
 * SO THIS MEASURES THE PAINTED ANSWER: `getComputedStyle` in Chromium, on the real documents, with
 * the real stylesheets and the runtime Tailwind bundle, in both directions and both appearances.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT REUSES RATHER THAN REIMPLEMENTS, and why that is a correctness decision
 * -------------------------------------------------------------------------------------------------
 *  - THE CAPTURES come from `StorefrontKeyboardMeasurementTest`, which asserts the LANDED PATH, the
 *    THEME and the DIRECTION of every one before writing it. Those three premises are the whole
 *    reason a capture is evidence: this repository found four committed evidence images that were
 *    photographs of the dashboard rather than the screen they were captioned with.
 *  - `contrast()`, `relativeLuminance()` and `rgba()` are REQUIRED from
 *    `check-storefront-keyboard-live.cjs`, not copied. `verify-contrast-harness-settles.cjs` states
 *    the rule: a duplicate is a different thing under test, and this repository records a
 *    standalone Blade compiler misleading a reader for exactly that reason.
 *  - `makeSettler()` is REQUIRED from `measure-superadmin-premium-live.cjs`. A flat sleep measured
 *    `/setting` three different ways in one browser, and the verdict stayed green while the
 *    COVERAGE moved -- "passed having measured LESS, undetectably".
 *
 * -------------------------------------------------------------------------------------------------
 *  THE COMPOSITING WALK, AND WHY THE EXISTING `backdrop()` IS NOT ENOUGH FOR TEXT
 * -------------------------------------------------------------------------------------------------
 * CLAUDE.md records a quick colour probe reporting FAIL twice where the real harness read clean,
 * one cause being "an un-composited 15% tint". The keyboard harness's `backdrop()` walks ancestors
 * and returns the first background whose alpha is above 0.05 -- so a `rgba(0,0,0,0.15)` layer comes
 * back AS ITSELF, and a ratio computed against it is a ratio against a colour nothing paints.
 *
 * This instrument composites instead: every semi-transparent layer is blended over the layer behind
 * it, in order, down to an opaque base, and the TEXT colour's own alpha is then blended over the
 * result. `test_the_compositing_differs_from_the_first_opaque_ancestor` in the companion test is
 * where that difference is asserted rather than asserted here in prose.
 *
 * -------------------------------------------------------------------------------------------------
 *  APP_DEBUG, AND THE ONE THING A HARNESS MUST NOT DO ABOUT IT
 * -------------------------------------------------------------------------------------------------
 * With the debug bar on, a contrast harness reads `span.phpdebugbar-badge` at 3.89:1 and reports
 * findings that are not in the product -- and the COUNT is however many badges the bar happens to
 * show, measured as four on one surface and three on another. So a harness that subtracts a
 * constant is wrong on the next surface. The control is the SETTING.
 *
 * MEASURED HERE, 2026-12-01: the 42 captures contain **zero** occurrences of `phpdebugbar`, under
 * `.env.testing`'s `APP_DEBUG=true` -- the bar is injected by middleware into a real HTTP response
 * and these documents are rendered through the view factory. The exclusion is kept anyway, BY
 * ANCESTOR, because the control is the setting and not this measurement, and the run PRINTS which
 * setting produced the captures so the figure says what it is made of.
 *
 * -------------------------------------------------------------------------------------------------
 *  PRECONDITIONS -- it fails loudly rather than reporting a clean pass without them
 * -------------------------------------------------------------------------------------------------
 *   - node with a resolvable Playwright; `php` on PATH with this application's `vendor/`.
 *   - NO `php artisan test` RUNNING IN THIS WORKTREE: this script starts one to produce the
 *     captures, and CLAUDE.md §3 records that two in one tree collide on a shared `Storage::fake()`
 *     disk and fail like a regression.
 *
 * usage: node tests/Support/bin/measure-storefront-text-contrast-live.cjs
 *        SS_SFTC_SELFTEST=1 node ...   (positive control: MUST report failures)
 *        SS_SFTC_KEEP=1 node ...       (keep the capture directory)
 */

'use strict';

const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_SFTC_PORT || 8994);
const SELFTEST = process.env.SS_SFTC_SELFTEST === '1';

/* REUSED, NOT COPIED -- see the docblock. */
const { contrast, rgba } = require('./check-storefront-keyboard-live.cjs');
const { makeSettler } = require('./measure-superadmin-premium-live.cjs');

function playwright() {
    for (const candidate of [process.env.PLAYWRIGHT, 'playwright']) {
        if (!candidate) continue;
        try { return require(candidate); } catch (e) { /* next */ }
    }
    throw new Error('PRECONDITION: Playwright is not resolvable. Set PLAYWRIGHT=<path>.');
}

/**
 * WCAG 2.1 AA 1.4.3. Large text is 3:1; large is >= 24px, or >= 18.66px at weight 700+.
 * Stated as a function rather than a constant because a single 4.5 floor would invent failures on
 * every heading, and inventing failures is how an instrument loses its reader.
 */
function floorFor(size, weight) {
    const bold = Number(weight) >= 700 || weight === 'bold' || weight === 'bolder';

    return (size >= 24 || (bold && size >= 18.66)) ? 3.0 : 4.5;
}

const MIME = {
    '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript',
    '.mjs': 'text/javascript', '.json': 'application/json', '.png': 'image/png',
    '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.svg': 'image/svg+xml',
    '.webp': 'image/webp', '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2',
    '.ttf': 'font/ttf', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json',
};

/** The same three roots and the same origin rewrite the keyboard harness uses, for its reasons. */
function serve(captureDir) {
    const roots = [
        { prefix: '/__capture/', dir: captureDir },
        { prefix: '/themes/', dir: path.join(REPO, 'themes') },
        { prefix: '/', dir: path.join(REPO, 'public') },
    ];

    const server = http.createServer((req, res) => {
        const url = decodeURIComponent(req.url.split('?')[0]);

        for (const root of roots) {
            if (!url.startsWith(root.prefix)) continue;

            const file = path.resolve(root.dir, url.slice(root.prefix.length));

            if (!file.startsWith(path.resolve(root.dir))) break;

            if (fs.existsSync(file) && fs.statSync(file).isFile()) {
                res.writeHead(200, {
                    'content-type': MIME[path.extname(file).toLowerCase()] || 'application/octet-stream',
                });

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

/** Both appearances. The keyboard harness's own rows, and its reasons, which apply unchanged. */
const APPEARANCES = [
    { name: 'light', colorScheme: 'light', attr: null },
    { name: 'dark', colorScheme: 'dark', attr: 'dark' },
];

/* ============================================================= the in-page instrument =========
   One definition of "is this text", of the composited backdrop and of the composited ink, so the
   three cannot drift apart. */
const INSTRUMENT = String.raw`
window.__sftc = (function () {
    function parse(value) {
        var m = String(value).match(/[\d.]+/g);

        if (!m || m.length < 3) { return null; }

        return {
            r: Number(m[0]), g: Number(m[1]), b: Number(m[2]),
            a: m.length > 3 ? Number(m[3]) : 1,
        };
    }

    /* src OVER dst, both premultiplied-free. The one operation the first-opaque-ancestor walk
       skips, and the reason a 15% tint read as a failure that was not there. */
    function over(src, dst) {
        var a = src.a + dst.a * (1 - src.a);

        if (a === 0) { return { r: 0, g: 0, b: 0, a: 0 }; }

        return {
            r: (src.r * src.a + dst.r * dst.a * (1 - src.a)) / a,
            g: (src.g * src.a + dst.g * dst.a * (1 - src.a)) / a,
            b: (src.b * src.a + dst.b * dst.a * (1 - src.a)) / a,
            a: a,
        };
    }

    /* EVERY layer from the element outwards, composited in paint order (outermost first), down to
       an opaque base. The canvas is the root's background, and white when even that is clear.
       ALSO REPORTS WHY THE READING MIGHT NOT BE DECIDABLE -- see undecidable(). */
    function backdrop(node) {
        var layers = [];
        var imageLayer = null;

        for (var n = node; n && n.nodeType === 1; n = n.parentElement) {
            var cs = getComputedStyle(n);
            var c = parse(cs.backgroundColor);

            if (cs.backgroundImage && cs.backgroundImage !== 'none' && imageLayer === null) {
                imageLayer = n.tagName.toLowerCase() + ' background-image';
            }

            if (c && c.a > 0) { layers.push(c); }

            /* An opaque layer hides everything behind it, so stop: a background-image further out
               cannot reach the text. */
            if (c && c.a >= 1) { break; }
        }

        var base = parse(getComputedStyle(document.documentElement).backgroundColor);

        if (!base || base.a < 1) { base = { r: 255, g: 255, b: 255, a: 1 }; }

        var out = base;

        for (var i = layers.length - 1; i >= 0; i--) { out = over(layers[i], out); }

        out.imageLayer = imageLayer;

        return out;
    }

    /*
     * IS A COLOUR-ONLY READING DECIDABLE FOR THIS TEXT?
     * ---------------------------------------------------------------------------------------------
     * getComputedStyle CANNOT SEE AN IMAGE'S PIXELS, and 22 of this harness's first 50 findings
     * were exactly that mistake: a theme's collection card is
     *
     *     <div class="relative group"> <img src="...placeholder.png"> <div>WHITE CAPTION</div> </div>
     *
     * so the caption's backdrop stack is transparent all the way to the canvas and the reading came
     * back "white on white, 1:1" -- a figure about a photograph the instrument never looked at. In
     * production that caption sits on a merchant's category image, which may be fine or may be
     * illegible, and NEITHER answer is available here.
     *
     * So those readings are reported as UNDECIDABLE with the reason, not as failures. The honest
     * loss is stated in the report; measuring them needs pixel sampling of a rendered screenshot,
     * which is a different instrument.
     *
     * TWO CONDITIONS, because the markup uses both mechanisms:
     *   - a background-image on the element or on any ancestor nearer than the first opaque layer;
     *   - a rendered replaced element (img, video, svg, canvas) whose box CONTAINS the
     *     text's centre and which is not inside the text element -- i.e. it paints behind it.
     */
    function undecidable(el, bg) {
        if (bg.imageLayer) { return 'a ' + bg.imageLayer + ' paints behind this text'; }

        var r = el.getBoundingClientRect();
        var cx = r.left + r.width / 2;
        var cy = r.top + r.height / 2;
        var media = document.querySelectorAll('img, video, svg, canvas');

        for (var i = 0; i < media.length; i++) {
            var m = media[i];

            if (el.contains(m)) { continue; }

            if (!rendered(m)) { continue; }

            var mr = m.getBoundingClientRect();

            if (mr.left <= cx && cx <= mr.right && mr.top <= cy && cy <= mr.bottom) {
                return 'a <' + m.tagName.toLowerCase() + '> covers this text\'s centre';
            }
        }

        return null;
    }

    function rendered(el) {
        var cs = getComputedStyle(el);
        var box = el.getBoundingClientRect();

        return cs.display !== 'none' && cs.visibility !== 'hidden'
            && Number(cs.opacity) !== 0 && box.width >= 1 && box.height >= 1;
    }

    return {
        read: function () {
            var out = [];
            var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            var seen = new Set();

            while (walker.nextNode()) {
                var text = (walker.currentNode.textContent || '').replace(/\s+/g, ' ').trim();

                /* A single character is usually an icon glyph or a separator; two is where real
                   words start. The same floor the cart-and-checkout harness uses. */
                if (text.length < 2) { continue; }

                var el = walker.currentNode.parentElement;

                if (!el || seen.has(el)) { continue; }

                seen.add(el);

                /* BY ANCESTOR. The debug bar's text sits in a span inside the bar, so a class
                   check on the text's own parent misses it. The captures carry none; the
                   exclusion is kept because the control is the setting, not this reading. */
                if (el.closest('.phpdebugbar, script, style, noscript, template')) { continue; }
                if (!rendered(el)) { continue; }

                var cs = getComputedStyle(el);
                var bg = backdrop(el);
                var ink = parse(cs.color);

                if (!ink) { continue; }

                /* THE INK'S OWN ALPHA IS COMPOSITED TOO. A 60%-opacity muted caption is the
                   commonest real finding and the commonest false one, depending on whether this
                   line exists. */
                var painted = over(ink, bg);
                var why = undecidable(el, bg);

                out.push({
                    undecidable: why,
                    text: text.slice(0, 48),
                    tag: el.tagName.toLowerCase(),
                    cls: String(el.className || '').slice(0, 48),
                    fg: [painted.r, painted.g, painted.b],
                    bg: [bg.r, bg.g, bg.b],
                    rawFg: cs.color,
                    rawBg: cs.backgroundColor,
                    size: parseFloat(cs.fontSize),
                    weight: cs.fontWeight,
                });
            }

            return out;
        },

        /*
         * THE SAME COMPOSITING, FOR AN ELEMENT 'read()' IS RIGHT TO SKIP.
         * ---------------------------------------------------------------------------------------
         * ADDITIVE, and 'read()' is untouched: every existing caller measures exactly what it
         * measured before. This exists because 'read()' enumerates TEXT NODES and skips anything
         * under two characters -- an icon glyph or a separator, and that floor is correct for a
         * page sweep. But a dismiss control whose whole label is '&times;' is one character, so a
         * sweep cannot see it, and GAP-481's close button is measured at 2.32:1 by hand for
         * exactly that reason. Addressing it by selector is the only way to measure it, and the
         * alternative -- a second copy of 'backdrop()' and 'over()' in another harness -- is the
         * duplication CLAUDE.md records as having produced a wrong AND passing brace walk.
         *
         * ELEMENT OPACITY IS REPORTED, NOT SILENTLY APPLIED. 'getComputedStyle(el).color' carries
         * the ink's own alpha and knows nothing about 'opacity' on the element or its ancestors,
         * which fades the painted result as well. 'read()''s convention is ink-alpha-only, so
         * 'fg' keeps it; 'fgWithOpacity' is the same ink multiplied by the opacity chain, and a
         * caller states which one its figures are. The plugin's 'opacity:.5' on '.notifier-close'
         * is a 2.32:1 colour painting at 1.48:1, and a report that printed only the first would
         * be describing a colour rather than a pixel.
         *
         * THE BOUND, stated because it is real: a faded ANCESTOR fades its own background too,
         * which 'backdrop()' does not model. Here the only faded element is the control itself and
         * its background is '0 0', so the two agree; a caller measuring a faded container should
         * not trust 'fgWithOpacity'.
         */
        measure: function (selector) {
            var out = [];
            var nodes = document.querySelectorAll(selector);

            for (var i = 0; i < nodes.length; i++) {
                var el = nodes[i];

                if (!rendered(el)) { continue; }

                var cs = getComputedStyle(el);
                var bg = backdrop(el);
                var ink = parse(cs.color);

                if (!ink) { continue; }

                var chain = 1;

                for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
                    var o = Number(getComputedStyle(n).opacity);

                    if (!isNaN(o) && o < 1) { chain *= o; }
                }

                var faded = { r: ink.r, g: ink.g, b: ink.b, a: ink.a * chain };

                out.push({
                    selector: selector,
                    undecidable: undecidable(el, bg),
                    text: (el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 48),
                    tag: el.tagName.toLowerCase(),
                    cls: String(el.className || '').slice(0, 48),
                    fg: (function (c) { return [c.r, c.g, c.b]; })(over(ink, bg)),
                    fgWithOpacity: (function (c) { return [c.r, c.g, c.b]; })(over(faded, bg)),
                    bg: [bg.r, bg.g, bg.b],
                    rawFg: cs.color,
                    rawBg: cs.backgroundColor,
                    opacityChain: chain,
                    size: parseFloat(cs.fontSize),
                    weight: cs.fontWeight,
                });
            }

            return out;
        },

        /* THE POSITIVE CONTROL, injected into the real page so it travels the real instrument:
           enumeration, the rendered test, the ancestor exclusions and the compositing. A control
           that bypassed any of them would prove the arithmetic and not the instrument. */
        plantKnownBad: function () {
            var el = document.createElement('p');

            el.setAttribute('data-sftc-control', '1');
            el.textContent = 'SFTC positive control - this must be reported';
            el.style.cssText = 'color:#8a8a8a;background:#808080;font-size:13px;'
                + 'position:fixed;left:0;top:0;width:320px;height:24px;z-index:2147483647';
            document.body.appendChild(el);

            return true;
        },
    };
})();
`;

function subjectOf(file) {
    const m = file.match(/^storefront-(.+)-(stylique|greentic|techzonix)-(en|ar)\.html$/);

    return m ? { page: m[1], theme: m[2], lang: m[3] } : null;
}

async function main() {
    const { chromium } = playwright();

    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'sftc-'));

    process.stdout.write('producing the captures through StorefrontKeyboardMeasurementTest ...\n');

    execFileSync(
        'php',
        ['artisan', 'test', 'tests/Feature/Storefront/StorefrontKeyboardMeasurementTest.php'],
        { cwd: REPO, stdio: 'pipe', env: Object.assign({}, process.env, { SS_STOREFRONT_HTML_DIR: captureDir }) }
    );

    const files = fs.readdirSync(captureDir).filter((f) => f.endsWith('.html')).sort();

    if (files.length === 0) {
        throw new Error('PRECONDITION: the capture stage produced no documents.');
    }

    /* THE DEBUG-BAR PREMISE, MEASURED RATHER THAN ASSUMED, and printed so the figure says which
       setting it was taken under. */
    const withBar = files.filter((f) => fs.readFileSync(path.join(captureDir, f), 'utf8').includes('phpdebugbar'));

    const server = await serve(captureDir);
    const browser = await chromium.launch();

    const findings = [];
    const undecidableRows = [];
    const bySubject = new Map();
    let examined = 0;
    let controlsSeen = 0;
    let unsettled = 0;

    for (const appearance of APPEARANCES) {
        const context = await browser.newContext({ colorScheme: appearance.colorScheme });

        for (const file of files) {
            const subject = subjectOf(file);

            if (!subject) {
                throw new Error('a capture does not name its page, theme and direction: ' + file);
            }

            const page = await context.newPage();
            const settle = makeSettler(page);

            await page.goto(`http://127.0.0.1:${PORT}/__capture/${file}`, { waitUntil: 'domcontentloaded' });

            if (appearance.attr) {
                await page.evaluate((v) => document.documentElement.setAttribute('data-ss-theme', v), appearance.attr);
            }

            const settled = await settle('body');

            if (!settled || settled.settled === false) {
                unsettled++;
            }

            await page.addScriptTag({ content: INSTRUMENT });

            /* THE DIRECTION IS RE-ASSERTED IN THE BROWSER. The capture stage asserts `dir` in the
               document; a stylesheet or a script could still flip it, and an Arabic page that
               rendered LTR would report the LTR answer twice. */
            const dir = await page.evaluate(() => document.documentElement.getAttribute('dir') || 'ltr');
            const expected = subject.lang === 'ar' ? 'rtl' : 'ltr';

            if (dir !== expected) {
                throw new Error(`${file} rendered dir="${dir}" where ${expected} was expected`);
            }

            if (SELFTEST) {
                await page.evaluate(() => window.__sftc.plantKnownBad());
            }

            const rows = await page.evaluate(() => window.__sftc.read());
            const key = `${subject.theme} ${subject.lang} ${appearance.name}`;
            const bucket = bySubject.get(key) || { examined: 0, failed: 0, undecidable: 0, pages: new Set() };

            for (const row of rows) {
                examined++;
                bucket.examined++;

                /* UNDECIDABLE IS NOT A PASS AND NOT A FAILURE. Counted and named, never folded
                   into either total -- a figure that silently dropped them would overstate the
                   coverage, and one that counted them as failures invented 22 of its first 50. */
                if (row.undecidable) {
                    undecidableRows.push({
                        file, page: subject.page, theme: subject.theme, lang: subject.lang,
                        appearance: appearance.name, why: row.undecidable,
                        text: row.text, tag: row.tag,
                    });
                    bucket.undecidable++;

                    continue;
                }

                const ratio = contrast(row.fg, row.bg);
                const floor = floorFor(row.size, row.weight);

                if (ratio + 1e-9 >= floor) continue;

                if (row.cls.includes('data-sftc-control') || row.text.startsWith('SFTC positive control')) {
                    controlsSeen++;
                }

                bucket.failed++;
                bucket.pages.add(subject.page);

                findings.push({
                    file, page: subject.page, theme: subject.theme, lang: subject.lang,
                    appearance: appearance.name, ratio: Number(ratio.toFixed(2)), floor,
                    text: row.text, tag: row.tag, cls: row.cls,
                    /* THE COMPOSITED VALUES, which are what the ratio was computed from. Printing
                       the element's OWN `background-color` instead -- as the first version did --
                       shows `rgba(0,0,0,0)` for every finding and tells a reader nothing about
                       what the text is actually painted on. It also cost real time: three pinned
                       pairs had to be re-measured because the page background had been GUESSED
                       from the report rather than read from it. */
                    fg: 'rgb(' + row.fg.map(Math.round).join(', ') + ')',
                    bg: 'rgb(' + row.bg.map(Math.round).join(', ') + ')',
                    ownBg: row.rawBg,
                    size: row.size, weight: row.weight,
                });
            }

            bySubject.set(key, bucket);

            await page.close();
        }

        await context.close();
    }

    await browser.close();
    server.close();

    if (!process.env.SS_SFTC_KEEP) {
        fs.rmSync(captureDir, { recursive: true, force: true });
    }

    /* ---------------------------------------------------------------------------- the report */
    process.stdout.write('\n');
    process.stdout.write('P01-G8 - storefront text contrast on rendered pages\n');
    process.stdout.write('='.repeat(96) + '\n');
    process.stdout.write(`captures: ${files.length} (7 pages x 3 themes x 2 directions)\n`);
    process.stdout.write(`appearances: ${APPEARANCES.map((a) => a.name).join(', ')}\n`);
    process.stdout.write(`APP_DEBUG in the capture environment: ${process.env.APP_DEBUG || '(from .env.testing: true)'}`
        + `; captures carrying the debug bar: ${withBar.length}`
        + `${withBar.length ? ' -> ' + withBar.join(', ') : ' (so no badge can enter this figure)'}\n`);
    process.stdout.write(`text runs examined: ${examined}\n`);
    process.stdout.write(`of those, UNDECIDABLE by a colour-only instrument: ${undecidableRows.length}`
        + ` (text painted over an image; see the instrument's own note)\n`);
    process.stdout.write(`decidable readings: ${examined - undecidableRows.length}\n`);
    process.stdout.write(`pages that would not settle: ${unsettled}\n`);
    process.stdout.write(`findings below the WCAG 1.4.3 floor: ${findings.length}\n\n`);

    process.stdout.write('BY SUBJECT - a single total cannot answer "is dark worse" or "is Arabic worse"\n');
    process.stdout.write('-'.repeat(96) + '\n');

    for (const key of [...bySubject.keys()].sort()) {
        const b = bySubject.get(key);

        process.stdout.write(
            `  ${key.padEnd(28)} ${String(b.failed).padStart(5)} fail / ${String(b.examined - b.undecidable).padStart(5)} decidable`
            + ` (+${String(b.undecidable).padStart(3)} undecidable)`
            + (b.pages.size ? '  pages: ' + [...b.pages].sort().join(', ') : '') + '\n'
        );
    }

    if (findings.length) {
        process.stdout.write('\nFINDINGS\n' + '-'.repeat(96) + '\n');

        for (const f of findings.slice(0, 80)) {
            process.stdout.write(
                `  ${f.ratio}:1 (floor ${f.floor}) ${f.theme}/${f.lang}/${f.appearance} ${f.page}`
                + ` <${f.tag}> ${f.size}px/${f.weight}\n`
                + `      fg=${f.fg} on bg=${f.bg}   (the element's own background: ${f.ownBg})\n`
                + `      "${f.text}"\n`
            );
        }

        if (findings.length > 80) {
            process.stdout.write(`  ... and ${findings.length - 80} more\n`);
        }
    }

    if (undecidableRows.length) {
        const byWhy = new Map();

        for (const u of undecidableRows) {
            byWhy.set(u.why, (byWhy.get(u.why) || 0) + 1);
        }

        process.stdout.write('\nUNDECIDABLE, BY CAUSE - stated rather than counted as passes\n'
            + '-'.repeat(96) + '\n');

        for (const [why, n] of [...byWhy.entries()].sort((a, b) => b[1] - a[1])) {
            process.stdout.write(`  ${String(n).padStart(4)}  ${why}\n`);
        }

        process.stdout.write('  measuring these needs pixel sampling of a screenshot, which is a '
            + 'different instrument from getComputedStyle.\n');
    }

    if (SELFTEST) {
        process.stdout.write(`\nSELFTEST: planted controls reported = ${controlsSeen}`
            + ` (expected ${files.length * APPEARANCES.length})\n`);

        if (controlsSeen !== files.length * APPEARANCES.length) {
            process.stdout.write('SELFTEST FAILED: the instrument did not report every planted '
                + 'control, so a clean run proves nothing.\n');
            process.exit(3);
        }

        process.stdout.write('SELFTEST PASSED: the instrument reports a known-bad run it travels '
            + 'end to end.\n');
        process.exit(0);
    }

    if (unsettled > 0) {
        process.stdout.write('\nREFUSED: ' + unsettled + ' page(s) never settled, so their readings '
            + 'describe a moving page and the coverage is unknown.\n');
        process.exit(4);
    }

    process.exit(findings.length === 0 ? 0 : 1);
}

if (require.main === module) {
    main().catch((e) => {
        process.stderr.write('FAILED: ' + (e && e.message ? e.message : String(e)) + '\n');
        process.exit(2);
    });
}

/* `INSTRUMENT` is exported for the same reason `contrast()` is REQUIRED above rather than copied:
   a second copy of the compositing walk would be a different thing under test. The landing-page
   front-door harness (`measure-landing-front-door-contrast.cjs`) injects THIS source, so a change
   to the walk changes that measurement too instead of leaving it quietly on an older instrument. */
module.exports = { floorFor, INSTRUMENT };
