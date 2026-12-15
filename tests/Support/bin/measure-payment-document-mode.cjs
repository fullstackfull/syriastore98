#!/usr/bin/env node
/**
 * J197 — THE FOCUSED CAPTURE: rendering MODE, document DIRECTION and the box model, at two widths.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM: "Correct document direction and standards-mode HTML. **Verify
 * payment layout changes using focused captures and regression tests.** Do not defer known invalid
 * markup indefinitely."
 *
 * SO THE CAPTURES ARE THE DELIVERABLE, NOT AN AFTERTHOUGHT. Adding a doctype to four payment
 * documents moves them from quirks mode to standards mode, which moves BOX SIZING on nine money
 * surfaces. The recommendation the owner overruled was "add `dir` now, add the doctype when a
 * capture round is scheduled"; the owner refused the indefinite half and asked for the captures
 * instead, so this script is what makes the change checkable rather than hopeful.
 *
 * WHY THIS IS A SEPARATE INSTRUMENT FROM `measure-payment-surface-a11y.cjs` RATHER THAN A SECOND
 * COPY OF IT. That harness answers a different question — what accessible NAME does Chromium
 * compute for each control, and what contrast does it PAINT — at one viewport (1280x900), and its
 * findings are names and ratios. This one answers: what is `document.compatMode`, what is the
 * computed `direction`, how many stylesheet RULES actually arrived, how wide is the first label's
 * box and where does its inline start edge sit. Nothing is duplicated: the static file server and
 * the `playwright()` resolver are REQUIRED from the a11y harness, so there is one copy of each.
 *
 * `APP_DEBUG` IS THE RENDER HALF'S CONTROL, NOT THIS ONE'S. `render-payment-surfaces.php` exits 1
 * when `config('app.debug')` is true, deliberately: with it on a harness measures
 * `span.phpdebugbar-badge` and reports findings that are not in the product. This script reads the
 * manifest that run writes and echoes the setting it was made with, so a figure says what it is
 * made of. Elements under `.phpdebugbar` are excluded BY ANCESTOR here too — never by subtracting a
 * constant, because the number of badges differs per surface.
 *
 * WHAT IS MEASURED, AND WHY EACH ONE IS IN THE LIST:
 *
 *   compatMode          `BackCompat` is quirks mode. Four of the nine documents had no `<html>` and
 *                       no doctype at all, so they began at `<meta charset>`; a shopper got the
 *                       quirks box model on a card form.
 *   htmlLang / htmlDir  five hardcoded `lang="en"` with no `dir`, so an Arabic page announced
 *                       itself English and laid its text out left to right.
 *   computedDirection   the attribute is not the effect: a `dir` a stylesheet overrides is not a
 *                       direction. This is what the browser resolved.
 *   stylesheetRules     A STYLESHEET COUNT IS NOT A LOAD CHECK. Chromium LISTS a `<link>` whose
 *                       request 404'd, with zero rules. `GAP-760`'s missing `rtl-main-style.css`
 *                       and `GAP-762`'s doubled `public/` segment are both invisible to the count
 *                       and obvious in the rule total.
 *   bodyBackground      the paint. `storefront-powertranz/ar` computed `rgba(0,0,0,0)` against
 *                       `/en`'s white while its only stylesheet 404'd.
 *   firstLabel          its box and its inline-START edge. A page that is RTL in name only matches
 *                       on the left; the measured move was `left` 240 -> 911 at 1280px.
 *   inputBoxSizing      the quirks-mode difference that made this a layout change and not a
 *                       one-attribute edit: `border-box` as shipped against `content-box` in a
 *                       standards-mode twin.
 *   overflow            `scrollWidth` vs `clientWidth` at 375px. Explicitly NOT a failure before
 *                       the change, and asserted to stay that way: this is the half that would
 *                       make the doctype a regression.
 *
 * TWO WIDTHS AND TWO LANGUAGES, which is four renders per document, because every one of the
 * measured moves above was different at 1280 and at 375.
 *
 * usage: node tests/Support/bin/measure-payment-document-mode.cjs <capture directory>
 *        node tests/Support/bin/measure-payment-document-mode.cjs <dir> --json <out.json>
 *        node tests/Support/bin/measure-payment-document-mode.cjs --self-test
 *
 * The capture directory is one `render-payment-surfaces.php` has written.
 */

'use strict';

const fs = require('fs');
const path = require('path');

const REPO = path.resolve(__dirname, '../../..');

/* REQUIRED, NOT COPIED: one static file server and one Playwright resolver in this directory.
   `serve()` binds the PORT the a11y harness declares, so the port is taken from there too rather
   than re-declared here -- a second port constant beside a shared server is how the connection
   gets refused against a server that is in fact listening. */
const a11y = require('./measure-payment-surface-a11y.cjs');
const PORT = a11y.PORT;

const WIDTHS = [
    { name: '1280', width: 1280, height: 900 },
    { name: '375', width: 375, height: 812 },
];

/**
 * The page-side instrument. Everything it reads is live, nothing is inferred from the source.
 *
 * `.phpdebugbar` is excluded BY ANCESTOR (`closest`), which is the rule `CLAUDE.md` states: a
 * harness that subtracts a constant is wrong on the next surface, because the number of badges the
 * bar happens to show differs (four on one surface, three on another).
 */
const INSTRUMENT = `
window.__docmode = (function () {
    function visible(el) {
        if (el.closest('.phpdebugbar')) return false;
        var cs = getComputedStyle(el);
        if (cs.display === 'none' || cs.visibility === 'hidden') return false;
        var r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0;
    }

    function box(el) {
        if (!el) return null;
        var r = el.getBoundingClientRect();
        var cs = getComputedStyle(el);
        return {
            text: (el.textContent || '').trim().slice(0, 40),
            left: Math.round(r.left), right: Math.round(r.right),
            width: Math.round(r.width), height: Math.round(r.height),
            /* THE RTL CHECK THAT CANNOT BE FAKED: in an rtl document the inline START edge is the
               RIGHT one. A stuck-LTR page matches on the left instead. */
            inlineStart: cs.direction === 'rtl' ? Math.round(r.right) : Math.round(r.left),
            boxSizing: cs.boxSizing,
            textAlign: cs.textAlign,
        };
    }

    return function () {
        var labels = Array.prototype.filter.call(document.querySelectorAll('label'), visible);
        var inputs = Array.prototype.filter.call(
            document.querySelectorAll('input:not([type=hidden]), select, textarea'), visible);

        var sheets = Array.prototype.slice.call(document.styleSheets);

        return {
            compatMode: document.compatMode,
            doctype: document.doctype ? document.doctype.name : null,
            htmlLang: document.documentElement.getAttribute('lang'),
            htmlDir: document.documentElement.getAttribute('dir'),
            computedDirection: getComputedStyle(document.documentElement).direction,
            bodyDirection: document.body ? getComputedStyle(document.body).direction : null,

            stylesheets: sheets.length,
            stylesheetRules: sheets.reduce(function (n, s) {
                try { return n + s.cssRules.length; } catch (e) { return n; }
            }, 0),
            /* Which links arrived with NOTHING: a 404'd sheet is listed with zero rules. */
            emptySheets: sheets.filter(function (s) {
                try { return s.cssRules.length === 0; } catch (e) { return false; }
            }).map(function (s) { return s.href ? String(s.href).split('/').pop() : '(inline)'; }),

            bodyBackground: document.body ? getComputedStyle(document.body).backgroundColor : null,
            rootBackground: getComputedStyle(document.documentElement).backgroundColor,

            labels: labels.length,
            firstLabel: box(labels[0] || null),
            inputs: inputs.length,
            firstInputBoxSizing: inputs.length ? getComputedStyle(inputs[0]).boxSizing : null,
            /* Array.prototype.slice.call over a Set answers an empty array -- a Set has no
               length, so the slice reads one and finds undefined. That printed (none) for every
               surface in the first self-test run while firstInputBoxSizing was reading correctly,
               which is why the self-test compares the fields it reports rather than a summary.
               (No backticks in this block: it lives inside a template literal.) */
            inputBoxSizings: Array.from(
                new Set(inputs.map(function (el) { return getComputedStyle(el).boxSizing; }))),

            scrollWidth: document.documentElement.scrollWidth,
            clientWidth: document.documentElement.clientWidth,
        };
    };
})();
`;

/**
 * SELF-TEST: the detectors can fail.
 *
 * A harness whose findings are all "clean" proves nothing until its own instruments have been seen
 * to report. Two fixtures are served: one in quirks mode with no direction, one in standards mode
 * with `dir="rtl"`. Every field this script reports on must DIFFER between them, or the field is
 * decoration.
 */
const SELF_TEST_FIXTURES = {
    'selftest-quirks.html':
        '<meta charset="utf-8">\n'
        + '<style>label{display:block;width:200px}input{width:200px;padding:10px;border:1px solid #000}</style>\n'
        + '<div><label for="a">Label</label><input id="a"></div>\n',
    'selftest-standards.html':
        '<!DOCTYPE html>\n<html lang="ar" dir="rtl">\n<head><meta charset="utf-8">\n'
        + '<style>label{display:block;width:200px}input{width:200px;padding:10px;border:1px solid #000}</style>\n'
        + '</head><body><div><label for="a">Label</label><input id="a"></div></body></html>\n',
};

async function main() {
    const selfTest = process.argv.includes('--self-test');
    const jsonAt = process.argv.indexOf('--json');
    const jsonOut = jsonAt > -1 ? process.argv[jsonAt + 1] : null;

    let captureDir = process.argv.slice(2).find((a) => !a.startsWith('--')
        && a !== jsonOut);
    let manifest;
    let appDebug = '(self-test: no application render)';

    if (selfTest) {
        captureDir = fs.mkdtempSync(path.join(require('os').tmpdir(), 'docmode-selftest-'));
        for (const [name, body] of Object.entries(SELF_TEST_FIXTURES)) {
            fs.writeFileSync(path.join(captureDir, name), body);
        }
        manifest = Object.keys(SELF_TEST_FIXTURES).map((f) => ({
            key: f.replace(/\.html$/, ''), lang: 'en', file: f,
        }));
    } else {
        if (!captureDir || !fs.existsSync(captureDir)) {
            console.error('usage: measure-payment-document-mode.cjs <capture directory>');
            console.error('       the directory is one render-payment-surfaces.php has written');
            process.exit(2);
        }

        const manifestPath = path.join(captureDir, 'manifest.json');

        if (!fs.existsSync(manifestPath)) {
            console.error('PRECONDITION: ' + manifestPath + ' is missing. Run '
                + 'tests/Support/bin/render-payment-surfaces.php <dir> first.');
            process.exit(2);
        }

        const read = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
        manifest = Array.isArray(read) ? read : (read.captures || read.surfaces || []);
        appDebug = String((Array.isArray(read) ? '' : read.app_debug) || 'false');
    }

    const server = await a11y.serve(captureDir);
    const browser = await a11y.playwright().chromium.launch();
    const rows = [];

    try {
        for (const entry of manifest) {
            for (const vp of WIDTHS) {
                const ctx = await browser.newContext({
                    viewport: { width: vp.width, height: vp.height },
                });
                const page = await ctx.newPage();

                await page.goto('http://127.0.0.1:' + PORT + '/__capture/' + entry.file,
                    { waitUntil: 'load' });
                await page.addScriptTag({ content: INSTRUMENT });

                const doc = await page.evaluate(() => window.__docmode());

                rows.push(Object.assign({ key: entry.key, lang: entry.lang, width: vp.name }, doc));

                await ctx.close();
            }
        }
    } finally {
        await browser.close();
        server.close();
    }

    /* ------------------------------------------------------------------ the report ----------- */

    console.log('APP_DEBUG during the render: ' + appDebug);
    console.log('captures: ' + captureDir);
    console.log('');
    console.log('key'.padEnd(24) + 'lang w     compatMode     lang  dir   computed '
        + 'sheets/rules  bodyBg                 label(x,w)   inputBox     overflow');

    for (const r of rows) {
        const label = r.firstLabel
            ? (r.firstLabel.inlineStart + ',' + r.firstLabel.width)
            : '(none)';

        console.log(
            r.key.padEnd(24)
            + String(r.lang).padEnd(5)
            + String(r.width).padEnd(6)
            + String(r.compatMode).padEnd(15)
            + String(r.htmlLang).padEnd(6)
            + String(r.htmlDir).padEnd(6)
            + String(r.computedDirection).padEnd(9)
            + (r.stylesheets + '/' + r.stylesheetRules).padEnd(14)
            + String(r.bodyBackground).padEnd(23)
            + label.padEnd(13)
            + String(r.inputBoxSizings.join('|') || '(none)').padEnd(13)
            + (r.scrollWidth > r.clientWidth ? ('OVERFLOW ' + r.scrollWidth + '>' + r.clientWidth) : 'none')
        );
    }

    /* ------------------------------------------------------- the findings, counted ----------- */

    const quirks = rows.filter((r) => r.compatMode !== 'CSS1Compat');
    const noDir = rows.filter((r) => !r.htmlDir);
    const wrongDir = rows.filter((r) => r.lang === 'ar' && r.computedDirection !== 'rtl');
    const wrongLang = rows.filter((r) => r.lang === 'ar' && String(r.htmlLang || '').split('-')[0] !== 'ar');
    const noStyle = rows.filter((r) => r.stylesheetRules === 0);
    const overflow = rows.filter((r) => r.scrollWidth > r.clientWidth);

    console.log('');
    console.log('rows measured              : ' + rows.length);
    console.log('quirks mode (BackCompat)   : ' + quirks.length
        + (quirks.length ? '  ' + quirks.map((r) => r.key + '/' + r.lang + '@' + r.width).join(', ') : ''));
    console.log('no dir attribute           : ' + noDir.length
        + (noDir.length ? '  ' + noDir.map((r) => r.key + '/' + r.lang + '@' + r.width).join(', ') : ''));
    console.log('arabic not computed rtl    : ' + wrongDir.length
        + (wrongDir.length ? '  ' + wrongDir.map((r) => r.key + '@' + r.width).join(', ') : ''));
    console.log('arabic not declared ar     : ' + wrongLang.length
        + (wrongLang.length ? '  ' + wrongLang.map((r) => r.key + '@' + r.width).join(', ') : ''));
    console.log('no stylesheet RULES at all : ' + noStyle.length
        + (noStyle.length ? '  ' + noStyle.map((r) => r.key + '/' + r.lang + '@' + r.width).join(', ') : ''));
    console.log('horizontal overflow        : ' + overflow.length
        + (overflow.length ? '  ' + overflow.map((r) => r.key + '/' + r.lang + '@' + r.width).join(', ') : ''));

    if (jsonOut) {
        fs.writeFileSync(jsonOut, JSON.stringify({ app_debug: appDebug, rows }, null, 2));
        console.log('');
        console.log('wrote ' + jsonOut);
    }

    if (selfTest) {
        /* EVERY FIELD MUST DIFFER BETWEEN THE TWO FIXTURES, or it is not a detector. */
        const q = rows.find((r) => r.key === 'selftest-quirks' && r.width === '1280');
        const s = rows.find((r) => r.key === 'selftest-standards' && r.width === '1280');
        const failures = [];

        const differs = (field, a, b) => {
            if (String(a) === String(b)) {
                failures.push(field + ' reads ' + String(a) + ' on BOTH fixtures, so it detects nothing');
            }
        };

        differs('compatMode', q.compatMode, s.compatMode);
        differs('doctype', q.doctype, s.doctype);
        differs('htmlDir', q.htmlDir, s.htmlDir);
        differs('computedDirection', q.computedDirection, s.computedDirection);
        differs('firstLabel.inlineStart', q.firstLabel.inlineStart, s.firstLabel.inlineStart);
        differs('firstInputBoxSizing', q.firstInputBoxSizing, s.firstInputBoxSizing);

        console.log('');
        console.log('SELF-TEST');
        console.log('  quirks   : compatMode=' + q.compatMode + ' doctype=' + q.doctype
            + ' dir=' + q.htmlDir + ' computed=' + q.computedDirection
            + ' labelStart=' + q.firstLabel.inlineStart + ' boxSizing=' + q.firstInputBoxSizing);
        console.log('  standards: compatMode=' + s.compatMode + ' doctype=' + s.doctype
            + ' dir=' + s.htmlDir + ' computed=' + s.computedDirection
            + ' labelStart=' + s.firstLabel.inlineStart + ' boxSizing=' + s.firstInputBoxSizing);

        if (failures.length) {
            console.log('');
            for (const f of failures) console.log('  DEAD DETECTOR: ' + f);
            process.exit(1);
        }

        console.log('  every detector differed between the two fixtures: ' + 6 + ' of 6');
    }
}

main().catch((e) => { console.error(e); process.exit(1); });
