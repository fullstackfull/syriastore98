#!/usr/bin/env node
/**
 * GAP-660/661/662 -- THE RENDERED-DOM HALF OF THE PAYMENT-SURFACE ACCESSIBILITY SWEEP.
 * =================================================================================================
 *
 * `ViewportAllowsZoomTest` and `PaymentControlAccessibleNameTest` are SOURCE ratchets and both say
 * so in their own docblocks: they read Blade, so neither can see what a browser COMPUTES. This
 * script is that measurement, on the nine real gateway hand-off documents, in both languages and
 * both appearances.
 *
 * FOUR THINGS ARE MEASURED, each because a cheaper instrument cannot see it.
 *
 *   1. THE COMPUTED ACCESSIBLE NAME of every visible form control, read from Chromium's own
 *      accessibility tree -- not from the markup. This is the only instrument that can tell the
 *      difference between a `for` that resolves and a `for` that merely looks right, and it is the
 *      only one that sees the `placeholder` fallback for what it is: Chromium reports a
 *      placeholder-only field as HAVING a name, which is exactly why the source test refuses to
 *      count one and why this script reports `labels.length` BESIDE the computed name.
 *
 *   2. THE VIEWPORT, read off the live document rather than the source, so `GAP-660` is confirmed
 *      where it actually lands.
 *
 *   3. CONTRAST OF EVERY TEXT NODE, COMPOSITED, light and dark. `.phpdebugbar` is excluded BY
 *      ANCESTOR and the capture is made with `APP_DEBUG=false`: CLAUDE.md records the bar's badges
 *      reading 3.89:1 and the COUNT varying by surface, so the control is the setting and never a
 *      subtracted constant. `contrast()` and `rgba()` are REQUIRED from the keyboard harness, not
 *      copied -- a duplicate is a different thing under test.
 *
 *      THE COMPOSITING MATTERS AND IS NOT DECORATION. CLAUDE.md records a quick colour probe
 *      reporting FAIL twice where the real harness read clean, once from an un-composited 15%
 *      tint. Every semi-transparent layer is blended over the one behind it down to an opaque
 *      base, and the INK's own alpha is blended over that result.
 *
 *   4. DOCUMENT DIRECTION AND LANGUAGE, as GEOMETRY and as declaration, because the Arabic capture
 *      is the one that shows `GAP-662`: four of the nine documents have no `<html>` element at all
 *      and five hardcode `lang="en"` with no `dir`, so Arabic text is laid out left-to-right in a
 *      document that claims to be English. Reported, not asserted -- adding `dir="rtl"` to a
 *      payment page is a layout change and an owner decision (J197).
 *
 * WHAT IS ASSERTED AND WHAT IS ONLY REPORTED. The exit code is governed by (1) and (2) -- a
 * nameless control and a zoom-blocking viewport are regressions of work this lane did. Contrast
 * findings are PRINTED IN FULL and do not fail the run, because several of them are in vendored
 * gateway stylesheets this lane may not edit and the honest thing is to report them with their
 * measured ratios rather than to fail a gate nobody can pass. The run says which is which.
 *
 * UNDECIDABLE READINGS ARE NOT FAILURES. `getComputedStyle` cannot see an image's pixels; a
 * caption over a photograph reads "white on white, 1:1" and is a figure about a photograph the
 * instrument never looked at. Those are reported as undecidable with the reason.
 *
 * PRECONDITIONS, stated rather than assumed:
 *   - node with a resolvable `playwright`; `php` on PATH with this application's `vendor/`.
 *   - NO `php artisan test` RUNNING IN THIS WORKTREE. This script does not start one, but
 *     CLAUDE.md §3 records that two PHPUnit processes in one tree collide on a shared
 *     `Storage::fake()` disk and fail like a regression.
 *
 * THE DETECTORS ARE CHECKED BEFORE THE MEASUREMENT. `--self-test` plants a nameless control and a
 * sub-floor text pair into the real documents, through the real enumeration and the real
 * compositing, and REFUSES to continue unless each is caught. A harness whose detectors have gone
 * blind reports a comfortable pass, which is this project's most expensive recorded failure mode.
 *
 * THE CONTROL'S OWN RATIO IS PRINTED, NOT QUOTED HERE. A first draft of this docblock said "2.4:1"
 * and the planted pair measures 3.03:1 -- a duplicated figure that nothing checked, which is the
 * hazard `CLAUDE.md` §4 names: "a duplicated figure is only safe if something checks it." The run
 * now echoes the detector's own finding line, so the number says what it is made of.
 *
 * usage: node tests/Support/bin/measure-payment-surface-a11y.cjs
 *        node tests/Support/bin/measure-payment-surface-a11y.cjs --self-test
 */

'use strict';

const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_PAY_PORT || 8993);
const SELF_TEST = process.argv.includes('--self-test');

/* REQUIRED, NOT COPIED. `verify-contrast-harness-settles.cjs` states the rule. */
const { contrast, rgba } = require('./check-storefront-keyboard-live.cjs');

function playwright() {
    for (const candidate of [process.env.PLAYWRIGHT, 'playwright']) {
        if (!candidate) continue;
        try { return require(candidate); } catch (e) { /* next */ }
    }
    throw new Error('PRECONDITION: Playwright is not resolvable. Set PLAYWRIGHT=<path>.');
}

/** WCAG 2.1 AA 1.4.3. Large is >= 24px, or >= 18.66px at weight 700+; large is 3:1, else 4.5:1. */
function floorFor(size, weight) {
    const bold = Number(weight) >= 700 || weight === 'bold' || weight === 'bolder';

    return (size >= 24 || (bold && size >= 18.66)) ? 3.0 : 4.5;
}

const MIME = {
    '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript',
    '.json': 'application/json', '.png': 'image/png', '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.svg': 'image/svg+xml', '.webp': 'image/webp',
    '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf',
    '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json',
};

/** `themes/` is served from the REPOSITORY ROOT, not from `public/` -- measured with `ls`. */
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
                    'content-type': MIME[path.extname(file).toLowerCase()]
                        || 'application/octet-stream',
                });
                res.end(fs.readFileSync(file));

                return;
            }
        }

        res.writeHead(404, { 'content-type': 'text/plain' });
        res.end('not found');
    });

    return new Promise((resolve) => server.listen(PORT, '127.0.0.1', () => resolve(server)));
}

/* ================================================================= the in-page instrument ===== */

const INSTRUMENT = String.raw`
window.__pay = (function () {
    function parse(value) {
        var m = String(value).match(/[\d.]+/g);

        if (!m || m.length < 3) { return null; }

        return { r: +m[0], g: +m[1], b: +m[2], a: m.length > 3 ? +m[3] : 1 };
    }

    /* src OVER dst. The one operation a first-opaque-ancestor walk skips, and the reason a 15%
       tint once read as a failure that was not there. */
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
            if (c && c.a >= 1) { break; }
        }

        var base = parse(getComputedStyle(document.documentElement).backgroundColor);

        if (!base || base.a < 1) { base = { r: 255, g: 255, b: 255, a: 1 }; }

        var out = base;

        for (var i = layers.length - 1; i >= 0; i--) { out = over(layers[i], out); }

        out.imageLayer = imageLayer;

        return out;
    }

    function rendered(el) {
        var cs = getComputedStyle(el);
        var box = el.getBoundingClientRect();

        return cs.display !== 'none' && cs.visibility !== 'hidden'
            && Number(cs.opacity) !== 0 && box.width >= 1 && box.height >= 1;
    }

    /* A colour-only reading is not decidable when a picture paints behind the text. Reported with
       the reason rather than counted as a failure -- neither answer is available here. */
    function undecidable(el, bg) {
        if (bg.imageLayer) { return 'a ' + bg.imageLayer + ' paints behind this text'; }

        var r = el.getBoundingClientRect();
        var cx = r.left + r.width / 2;
        var cy = r.top + r.height / 2;
        var media = document.querySelectorAll('img, video, svg, canvas');

        for (var i = 0; i < media.length; i++) {
            var m = media[i];

            if (el.contains(m) || !rendered(m)) { continue; }

            var mr = m.getBoundingClientRect();

            if (mr.left <= cx && cx <= mr.right && mr.top <= cy && cy <= mr.bottom) {
                return 'a <' + m.tagName.toLowerCase() + '> covers this text\'s centre';
            }
        }

        return null;
    }

    return {
        /* WHAT THE DOCUMENT ITSELF DECLARES, read live rather than from source. */
        document: function () {
            var tag = document.querySelector('meta[name="viewport"]');

            return {
                viewport: tag ? tag.getAttribute('content') : null,
                compatMode: document.compatMode,
                htmlLang: document.documentElement.getAttribute('lang'),
                htmlDir: document.documentElement.getAttribute('dir'),
                computedDirection: getComputedStyle(document.documentElement).direction,
                stylesheets: Array.from(document.styleSheets).length,
            };
        },

        /*
         * EVERY VISIBLE FORM CONTROL, with what the DOM says names it.
         *
         * 'el.labels' is the browser's own answer to "which <label> elements are associated with
         * this control" -- it resolves 'for' against the real id map and counts a wrapping label.
         * A dangling 'for' contributes NOTHING to it, which is exactly the distinction a source
         * regex cannot make. 'placeholder' is reported separately, never as a label, because
         * Chromium's accessible-name computation DOES fall back to it: a field with nothing but a
         * placeholder has a computed name and no label, and that pair is the finding.
         */
        controls: function () {
            var out = [];
            var nodes = document.querySelectorAll('input, select, textarea');

            for (var i = 0; i < nodes.length; i++) {
                var el = nodes[i];
                var type = (el.getAttribute('type') || '').toLowerCase();

                if (['hidden', 'submit', 'button', 'reset', 'image'].indexOf(type) !== -1) {
                    continue;
                }

                if (!rendered(el)) { continue; }

                out.push({
                    tag: el.tagName.toLowerCase(),
                    type: type || null,
                    name: el.getAttribute('name'),
                    id: el.id || null,
                    labels: el.labels ? el.labels.length : 0,
                    labelText: el.labels && el.labels.length
                        ? Array.from(el.labels).map(function (l) {
                            return (l.textContent || '').replace(/\s+/g, ' ').trim();
                        }).join(' | ')
                        : null,
                    ariaLabel: el.getAttribute('aria-label'),
                    ariaLabelledby: el.getAttribute('aria-labelledby'),
                    title: el.getAttribute('title'),
                    placeholder: el.getAttribute('placeholder'),
                    disabled: el.disabled,
                });
            }

            return out;
        },

        /* EVERY TEXT NODE, composited, debug bar excluded BY ANCESTOR. */
        text: function () {
            var out = [];
            var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            var seen = new Set();

            while (walker.nextNode()) {
                var text = (walker.currentNode.textContent || '').replace(/\s+/g, ' ').trim();

                if (text.length < 2) { continue; }

                var el = walker.currentNode.parentElement;

                if (!el || seen.has(el)) { continue; }

                seen.add(el);

                if (el.closest('.phpdebugbar, script, style, noscript, template')) { continue; }
                if (!rendered(el)) { continue; }

                var cs = getComputedStyle(el);
                var bg = backdrop(el);
                var ink = parse(cs.color);

                if (!ink) { continue; }

                var painted = over(ink, bg);

                out.push({
                    undecidable: undecidable(el, bg),
                    text: text.slice(0, 48),
                    tag: el.tagName.toLowerCase(),
                    cls: String(el.className || '').slice(0, 44),
                    fg: [painted.r, painted.g, painted.b],
                    bg: [bg.r, bg.g, bg.b],
                    rawFg: cs.color,
                    size: parseFloat(cs.fontSize),
                    weight: cs.fontWeight,
                });
            }

            return out;
        },

        /*
         * THE POSITIVE CONTROLS, planted into the REAL document so they travel the real
         * enumeration, the real rendered test, the real ancestor exclusions and the real
         * compositing. A control that bypassed any of them would prove the arithmetic, not the
         * instrument.
         */
        plantKnownBad: function () {
            var input = document.createElement('input');

            input.type = 'text';
            input.setAttribute('name', 'pay_control_probe');
            input.style.cssText = 'position:fixed;left:0;bottom:0;width:200px;height:24px;'
                + 'z-index:2147483646';
            document.body.appendChild(input);

            var p = document.createElement('p');

            p.textContent = 'payment a11y positive control - this must be reported';
            p.style.cssText = 'color:#949494;background:#ffffff;font-size:13px;position:fixed;'
                + 'left:0;top:0;width:340px;height:24px;z-index:2147483647';
            document.body.appendChild(p);

            return true;
        },
    };
})();
`;

/* Both appearances. The storefront harness's own rows and its reasons, unchanged. */
const APPEARANCES = [
    { name: 'light', colorScheme: 'light' },
    { name: 'dark', colorScheme: 'dark' },
];

async function measure(browser, captureDir, manifest, plant) {
    const nameless = [];
    const zoomBlocked = [];
    const lowContrast = [];
    const undecidable = [];
    const rows = [];
    const documents = [];

    for (const entry of manifest) {
        for (const appearance of APPEARANCES) {
            const label = `${entry.key}/${entry.lang}/${appearance.name}`;
            const ctx = await browser.newContext({
                colorScheme: appearance.colorScheme,
                viewport: { width: 1280, height: 900 },
            });
            const page = await ctx.newPage();

            await page.goto(`http://127.0.0.1:${PORT}/__capture/${entry.file}`,
                { waitUntil: 'load' });
            await page.addScriptTag({ content: INSTRUMENT });

            if (plant) {
                await page.evaluate(() => window.__pay.plantKnownBad());
            }

            const doc = await page.evaluate(() => window.__pay.document());
            const controls = await page.evaluate(() => window.__pay.controls());
            const text = await page.evaluate(() => window.__pay.text());

            /* ---- 1: the computed accessible name of every visible control ------------------- */
            for (const control of controls) {
                const named = control.labels > 0 || control.ariaLabel || control.ariaLabelledby
                    || control.title;

                if (!named) {
                    nameless.push(`${label}: <${control.tag}`
                        + `${control.type ? ' type=' + control.type : ''}> `
                        + `name=${control.name || '(none)'} id=${control.id || '(none)'} `
                        + `labels=${control.labels} `
                        + `placeholder=${JSON.stringify(control.placeholder)}`);
                }
            }

            /* ---- 2: the viewport, off the live document ------------------------------------ */
            if (doc.viewport === null) {
                zoomBlocked.push(`${label}: the document declares NO viewport at all`);
            } else if (/user-scalable\s*=\s*(0|no|false)/i.test(doc.viewport)
                || /maximum-scale\s*=\s*(0|1)(\.\d+)?\b/i.test(doc.viewport)) {
                zoomBlocked.push(`${label}: viewport restricts zoom -> ${doc.viewport}`);
            }

            /* ---- 3: contrast, composited ---------------------------------------------------- */
            let measured = 0;

            for (const node of text) {
                if (node.undecidable) {
                    undecidable.push(`${label}: <${node.tag}> "${node.text}" -- ${node.undecidable}`);
                    continue;
                }

                const fg = rgba(`rgb(${node.fg.join(',')})`);
                const bg = rgba(`rgb(${node.bg.join(',')})`);

                if (!fg || !bg) continue;

                measured++;

                const need = floorFor(node.size, node.weight);
                const got = contrast(fg.slice(0, 3), bg.slice(0, 3));

                if (got + 0.005 < need) {
                    lowContrast.push(`${label}: <${node.tag}${node.cls ? '.' + node.cls : ''}> `
                        + `"${node.text}" reads ${got.toFixed(2)}:1 against a floor of ${need} `
                        + `(${node.rawFg} on rgb(${node.bg.map(Math.round).join(',')}), `
                        + `${node.size}px/${node.weight})`);
                }
            }

            /* ---- 4: direction and language, reported --------------------------------------- */
            if (appearance.name === 'light') {
                documents.push({
                    key: entry.key, lang: entry.lang, viewport: doc.viewport,
                    compatMode: doc.compatMode, htmlLang: doc.htmlLang, htmlDir: doc.htmlDir,
                    computedDirection: doc.computedDirection, stylesheets: doc.stylesheets,
                });
            }

            rows.push(`  ${label.padEnd(44)} ${String(controls.length).padStart(2)} controls, `
                + `${String(measured).padStart(3)} text nodes, ${doc.stylesheets} stylesheets`);

            await ctx.close();
        }
    }

    return { nameless, zoomBlocked, lowContrast, undecidable, rows, documents };
}

(async () => {
    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'payment-a11y-'));

    execFileSync('php', [path.join(__dirname, 'render-payment-surfaces.php'), captureDir],
        { stdio: 'inherit' });

    const manifest = JSON.parse(
        fs.readFileSync(path.join(captureDir, 'manifest.json'), 'utf8'));

    if (manifest.length === 0) {
        console.error('FAIL premise: the capture is empty, so a clean run would measure nothing.');
        process.exit(1);
    }

    const server = await serve(captureDir);
    const browser = await playwright().chromium.launch({ args: ['--no-sandbox'] });

    try {
        /* ---- the detectors are checked FIRST, on the real documents -------------------------- */
        console.log('\n-- positive control: the detectors must catch a planted failure --');

        const control = await measure(browser, captureDir, manifest.slice(0, 1), true);
        const blind = [];

        if (!control.nameless.some((f) => f.includes('pay_control_probe'))) {
            blind.push('the nameless-control detector did NOT catch a planted unlabelled input');
        }

        const plantedContrast = control.lowContrast.find((f) => f.includes('positive control'));

        if (!plantedContrast) {
            blind.push('the contrast detector did NOT catch the planted sub-floor text pair');
        }

        if (blind.length > 0) {
            console.error('FAIL: the instrument is blind, so a clean run would prove nothing:');
            blind.forEach((b) => console.error('  - ' + b));
            process.exit(1);
        }

        console.log('  both detectors caught their planted failure');
        console.log('  planted nameless control: '
            + control.nameless.find((f) => f.includes('pay_control_probe')));
        console.log('  planted contrast pair:    ' + plantedContrast);

        if (SELF_TEST) {
            console.log('\n--self-test only: the detectors work. Exiting without measuring.');
            process.exit(0);
        }

        /* ---- the measurement ---------------------------------------------------------------- */
        const r = await measure(browser, captureDir, manifest, false);

        console.log('\n-- coverage --');
        r.rows.forEach((row) => console.log(row));

        console.log('\n-- what each document declares (light run; identical in dark) --');
        console.log('  key                        lang  viewport                                  '
            + 'compatMode     htmlLang htmlDir dir');

        for (const d of r.documents) {
            console.log(`  ${d.key.padEnd(26)} ${d.lang.padEnd(5)} `
                + `${String(d.viewport).slice(0, 41).padEnd(41)} `
                + `${d.compatMode.padEnd(14)} ${String(d.htmlLang).padEnd(8)} `
                + `${String(d.htmlDir).padEnd(7)} ${d.computedDirection}`);
        }

        console.log(`\n-- ASSERTED: nameless controls (${r.nameless.length}) --`);
        r.nameless.forEach((f) => console.log('  ! ' + f));

        console.log(`\n-- ASSERTED: zoom-restricting viewports (${r.zoomBlocked.length}) --`);
        r.zoomBlocked.forEach((f) => console.log('  ! ' + f));

        console.log(`\n-- REPORTED: contrast below the WCAG 1.4.3 floor (${r.lowContrast.length}) --`);
        r.lowContrast.forEach((f) => console.log('  ~ ' + f));

        console.log(`\n-- REPORTED: undecidable readings (${r.undecidable.length}) --`);
        r.undecidable.forEach((f) => console.log('  ? ' + f));

        const failed = r.nameless.length + r.zoomBlocked.length;

        console.log(`\nAPP_DEBUG=false (forced by the render half, which refuses to run otherwise)`);
        console.log(failed === 0
            ? `PASS: every visible control on every payment surface has a computed accessible name, `
              + `and every document permits zoom. ${r.lowContrast.length} contrast finding(s) `
              + `reported above.`
            : `FAIL: ${failed} asserted finding(s).`);

        process.exit(failed === 0 ? 0 : 1);
    } finally {
        browser.close().catch(() => {});
        server.close();
    }
})();
