#!/usr/bin/env node
/**
 * GAP-481 — THE STOREFRONT TOAST, MEASURED ON A REAL PAGE WITH THE REAL PLUGIN.
 * =================================================================================================
 *
 * `StorefrontTextContrastFindingsTest` pins FINDING A by reading `notifier.css` and recomputing
 * `#999` on `#fff` in PHP. That is the right instrument for a claim about a stylesheet and the
 * wrong one for a claim about a repair: the repair is an override in a sheet that loads EARLIER
 * than the plugin, so whether it wins is a question about specificity, the cascade, a runtime
 * Tailwind bundle and a token that resolves differently in two appearances. The gap register asks
 * for the painted answer, in both directions and both appearances, and this is that instrument.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE EXISTING SWEEP CANNOT ANSWER IT, which is the reason this file exists at all
 * -------------------------------------------------------------------------------------------------
 * `measure-storefront-text-contrast-live.cjs` measures 42 captured documents. A toast is in NONE of
 * them: `notifier.js` builds `.notifier-container` at run time, on a user action, so a capture taken
 * through the view factory contains no toast element however many pages it covers. A sweep over
 * those captures reports a clean storefront and says nothing whatever about this surface -- which
 * is how a 2.85:1 message survived a rendered-page contrast gate.
 *
 * So this harness RAISES A REAL TOAST: the capture is a real storefront document, served with the
 * real `public/` and `themes/` trees, and `public/assets/js/plugins/notifier.js` -- the shipped
 * plugin, not a stand-in -- is loaded into it and asked for a notification.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT REUSES RATHER THAN REIMPLEMENTS
 * -------------------------------------------------------------------------------------------------
 *  - `serve()` and `playwright()` come from `check-storefront-keyboard-live.cjs`: the same three
 *    roots and the same resolution order every storefront harness uses.
 *  - `contrast()` likewise, and `floorFor()` and the in-page `INSTRUMENT` come from
 *    `measure-storefront-text-contrast-live.cjs`. The compositing walk, the "is it rendered" rule
 *    and the undecidability test are therefore ONE definition shared with the sweep. CLAUDE.md
 *    records a duplicated brace walk that was wrong and passing; a second copy of `backdrop()`
 *    would be the same mistake with colours.
 *  - THE CAPTURES come from `StorefrontKeyboardMeasurementTest`, which asserts the landed path,
 *    the theme and the direction of each document before writing it. Those three premises are why
 *    a capture is evidence.
 *
 * `INSTRUMENT.measure(selector)` was ADDED for this harness, additively -- see its docblock. The
 * dismiss control's entire label is `&times;`, one character, and the sweep skips anything under
 * two: correct for a page sweep, fatal for this subject.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SUBJECTS, AND WHY ONE PAGE PER THEME AND DIRECTION IS ENOUGH
 * -------------------------------------------------------------------------------------------------
 * Three rows, matching the three in the defect table: the title, the body, and the dismiss control.
 * The toast is appended to `<body>` by the plugin and its panel is OPAQUE, so the page behind it
 * cannot reach the text -- the compositing walk stops at the first opaque layer by construction.
 * That makes the reading a property of the layout and the stylesheets, not of the page, so one
 * document per theme and direction covers it. The harness ASSERTS that opacity rather than
 * assuming it: a panel that composited down to the page would show up as a backdrop that does not
 * match the surface token, and is reported.
 *
 * ELEMENT OPACITY IS IN THE FIGURE. The plugin paints the dismiss control `#aaa` at `opacity:.5`,
 * which is `#d4d4d4` against white -- 1.48:1, not the 2.32:1 the colour alone suggests. Every
 * ratio here is computed from `fgWithOpacity`, and the report says so.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE POSITIVE CONTROL -- and it is the whole proof, not a formality
 * -------------------------------------------------------------------------------------------------
 * `SS_TOAST_SELFTEST=1` serves `store-syria-ds.css` with the GAP-481 section cut off and requires
 * the run to FAIL. That single switch proves four things no assertion here could prove alone: the
 * plugin stylesheet really is loaded in these documents, the instrument really can see the
 * element, the numbers really do come from the cascade, and the override really is what moved
 * them. A green run without it would be consistent with measuring nothing.
 *
 * -------------------------------------------------------------------------------------------------
 *  PRECONDITIONS -- it fails loudly rather than reporting a clean pass without them
 * -------------------------------------------------------------------------------------------------
 *   - node with a resolvable Playwright; `php` on PATH with this application's `vendor/`.
 *   - NO `php artisan test` RUNNING IN THIS WORKTREE: this script starts one to produce the
 *     captures, and CLAUDE.md §3 records that two in one tree collide on a shared `Storage::fake()`
 *     disk and fail like a regression.
 *
 * usage: node tests/Support/bin/measure-storefront-toast-contrast.cjs
 *        SS_TOAST_SELFTEST=1 node ...   (positive control: MUST report failures)
 *        SS_TOAST_KEEP=1 node ...       (keep the capture directory)
 */

'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_SF_PORT || 8993);
const SELFTEST = process.env.SS_TOAST_SELFTEST === '1';

/* REUSED, NOT COPIED -- see the docblock. */
const { contrast, playwright, serve } = require('./check-storefront-keyboard-live.cjs');
const { floorFor, INSTRUMENT } = require('./measure-storefront-text-contrast-live.cjs');

const DS_SHEET = path.join(REPO, 'public/css/store-syria-ds.css');
const PLUGIN_JS = path.join(REPO, 'public/assets/js/plugins/notifier.js');

/** The marker the repair's section opens with; the self-test cuts the sheet here. */
const GAP481_BANNER = 'GAP-481 — THE STOREFRONT TOAST A SHOPPER CANNOT READ';

/** Both appearances, exactly as the storefront sweep declares them. */
const APPEARANCES = [
    { name: 'light', colorScheme: 'light', attr: null },
    { name: 'dark', colorScheme: 'dark', attr: 'dark' },
];

/**
 * The two notifications the storefront layouts actually raise, with the icon argument each passes.
 * The icon matters to the READING, not to the colours: the plugin appends a 48x48 `<img>` whenever
 * `icon.length > 0`, and a replaced element behind the text is what the instrument calls
 * undecidable. Both forms are measured so that claim is checked rather than asserted.
 */
const TOASTS = [
    { type: 'danger', title: 'Error', icon: '', label: 'danger, no icon' },
    {
        type: 'danger', title: 'Error', label: 'danger, with the shipped icon',
        icon: '/assets/images/notification/high_priority-48.png',
    },
    { type: 'success', title: 'Success', icon: '', label: 'success, no icon' },
    {
        type: 'success', title: 'Success', label: 'success, with the shipped icon',
        icon: '/assets/images/notification/ok-48.png',
    },
];

const BODY_TEXT = 'Your payment could not be completed. Check the card number and try again.';

/** The three painted pairs this row is about. */
const SUBJECTS = [
    { selector: '.notifier-title', what: 'title' },
    { selector: '.notifier-body', what: 'body' },
    { selector: '.notifier-close', what: 'dismiss control' },
];

function subjectOf(file) {
    const m = file.match(/^storefront-(.+)-(stylique|greentic|techzonix)-(en|ar)\.html$/);

    return m ? { page: m[1], theme: m[2], lang: m[3] } : null;
}

/** The stylesheet with the repair cut off, for the positive control. */
function sheetWithoutTheRepair() {
    const css = fs.readFileSync(DS_SHEET, 'utf8');
    const at = css.indexOf(GAP481_BANNER);

    if (at === -1) {
        throw new Error(
            'PRECONDITION: the self-test cannot find the GAP-481 banner in store-syria-ds.css, so '
            + 'it would serve the repaired sheet and report a false pass.'
        );
    }

    /* Back up to the comment that opens the section, so the cut leaves valid CSS. */
    const open = css.lastIndexOf('/*', at);

    return css.slice(0, open === -1 ? at : open);
}

async function main() {
    const { chromium } = playwright();

    if (!fs.existsSync(PLUGIN_JS)) {
        throw new Error('PRECONDITION: the notifier plugin is missing at ' + PLUGIN_JS);
    }

    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'toast-'));

    process.stdout.write('producing the captures through StorefrontKeyboardMeasurementTest ...\n');

    execFileSync(
        'php',
        ['artisan', 'test', 'tests/Feature/Storefront/StorefrontKeyboardMeasurementTest.php'],
        { cwd: REPO, stdio: 'pipe', env: Object.assign({}, process.env, { SS_STOREFRONT_HTML_DIR: captureDir }) }
    );

    const all = fs.readdirSync(captureDir).filter((f) => f.endsWith('.html')).sort();

    if (all.length === 0) {
        throw new Error('PRECONDITION: the capture stage produced no documents.');
    }

    /* One document per theme and direction -- the first, deterministically, after sorting. */
    const chosen = new Map();

    for (const file of all) {
        const s = subjectOf(file);

        if (!s) continue;

        const key = `${s.theme} ${s.lang}`;

        if (!chosen.has(key)) chosen.set(key, { file, subject: s });
    }

    if (chosen.size !== 6) {
        throw new Error(`PRECONDITION: expected 3 themes x 2 directions, chose ${chosen.size}`);
    }

    const stripped = SELFTEST ? sheetWithoutTheRepair() : null;
    const server = await serve(captureDir);
    const browser = await chromium.launch();

    const rows = [];
    const problems = [];
    let measured = 0;

    for (const appearance of APPEARANCES) {
        const context = await browser.newContext({ colorScheme: appearance.colorScheme });

        for (const { file, subject } of chosen.values()) {
            for (const toast of TOASTS) {
                const page = await context.newPage();

                if (SELFTEST) {
                    await page.route('**/css/store-syria-ds.css*', (route) => route.fulfill({
                        status: 200, contentType: 'text/css', body: stripped,
                    }));
                }

                await page.goto(`http://127.0.0.1:${PORT}/__capture/${file}`, { waitUntil: 'domcontentloaded' });

                /* PREMISE 1: the confinement attribute. Without it the override cannot apply and a
                   clean reading would be a reading of the plugin's own colours by accident. */
                const key = await page.evaluate(
                    () => document.documentElement.getAttribute('data-ss-appearance-key')
                );

                if (!key) {
                    throw new Error(
                        `PRECONDITION: ${file} carries no data-ss-appearance-key, so the GAP-481 `
                        + 'rules cannot match and this run would measure nothing.'
                    );
                }

                /* PREMISE 2: the direction really rendered, re-asserted in the browser for the
                   sweep's reason -- an Arabic page that rendered LTR reports the LTR answer twice. */
                const dir = await page.evaluate(() => document.documentElement.getAttribute('dir') || 'ltr');
                const expectedDir = subject.lang === 'ar' ? 'rtl' : 'ltr';

                if (dir !== expectedDir) {
                    throw new Error(`${file} rendered dir="${dir}" where ${expectedDir} was expected`);
                }

                if (appearance.attr) {
                    await page.evaluate((v) => document.documentElement.setAttribute('data-ss-theme', v), appearance.attr);
                }

                /* THE REAL PLUGIN, raising a real notification that does not time out. */
                await page.addScriptTag({ path: PLUGIN_JS });

                await page.evaluate(
                    (t) => window.notifier.show(t.title, t.body, t.type, t.icon, 0),
                    { title: toast.title, body: BODY_TEXT, type: toast.type, icon: toast.icon }
                );

                await page.waitForSelector('.notifier.shown', { timeout: 10000 });

                /* The panel enters on a 0.6s transform+opacity transition. Measuring mid-flight
                   reads a translated box, which breaks the "what covers this text" geometry. */
                await page.waitForFunction(() => {
                    const n = document.querySelector('.notifier');

                    if (!n) return false;

                    const cs = getComputedStyle(n);
                    const t = cs.transform;

                    return Number(cs.opacity) === 1
                        && (t === 'none' || t === 'matrix(1, 0, 0, 1, 0, 0)');
                }, { timeout: 10000 });

                await page.addScriptTag({ content: INSTRUMENT });

                /* PREMISE 3: the panel is opaque, which is what makes one page per theme enough. */
                const panel = await page.evaluate(() => {
                    const cs = getComputedStyle(document.querySelector('.notifier'));

                    return { bg: cs.backgroundColor, shadow: cs.boxShadow, borderLeft: cs.borderLeftColor };
                });

                if (/rgba\([^)]*,\s*0(\.\d+)?\)\s*$/.test(panel.bg)) {
                    problems.push(`${file} ${appearance.name} ${toast.label}: the toast panel is not `
                        + `opaque (${panel.bg}), so these readings depend on the page behind it`);
                }

                for (const s of SUBJECTS) {
                    const found = await page.evaluate((sel) => window.__sftc.measure(sel), s.selector);

                    if (found.length === 0) {
                        problems.push(`${file} ${appearance.name} ${toast.label}: no ${s.selector} rendered`);

                        continue;
                    }

                    for (const r of found) {
                        measured++;

                        const ratio = contrast(r.fgWithOpacity, r.bg);
                        const floor = floorFor(r.size, r.weight);

                        rows.push({
                            theme: subject.theme, lang: subject.lang, page: subject.page,
                            appearance: appearance.name, toast: toast.label, what: s.what,
                            ratio: Number(ratio.toFixed(2)), floor,
                            pass: ratio + 1e-9 >= floor,
                            undecidable: r.undecidable,
                            fg: 'rgb(' + r.fgWithOpacity.map(Math.round).join(', ') + ')',
                            bg: 'rgb(' + r.bg.map(Math.round).join(', ') + ')',
                            rawFg: r.rawFg, opacityChain: r.opacityChain,
                            size: r.size, weight: r.weight,
                            typeBar: panel.borderLeft,
                        });
                    }
                }

                await page.close();
            }
        }

        await context.close();
    }

    await browser.close();
    server.close();

    if (!process.env.SS_TOAST_KEEP) {
        fs.rmSync(captureDir, { recursive: true, force: true });
    }

    /* ---------------------------------------------------------------------------- the report */
    const decidable = rows.filter((r) => !r.undecidable);
    const undecidable = rows.filter((r) => r.undecidable);
    const failed = decidable.filter((r) => !r.pass);

    const out = [];

    out.push('');
    out.push('GAP-481 - storefront toast contrast, real plugin on rendered pages');
    out.push('='.repeat(98));
    out.push(`mode: ${SELFTEST ? 'SELF-TEST (the repair is cut from the served stylesheet)' : 'measurement'}`);
    out.push(`documents: ${chosen.size} (3 themes x 2 directions), from ${all.length} captures`);
    out.push(`appearances: ${APPEARANCES.map((a) => a.name).join(', ')}`);
    out.push(`notifications raised per document: ${TOASTS.length} (${TOASTS.map((t) => t.label).join('; ')})`);
    out.push(`painted pairs measured: ${measured}  (ratios use fgWithOpacity: the ink after element opacity)`);
    out.push(`UNDECIDABLE by a colour-only instrument: ${undecidable.length}`);
    out.push(`FAILING WCAG 2.1 AA 1.4.3: ${failed.length}`);
    out.push('');

    const width = { what: 16, theme: 10 };
    const grouped = new Map();

    for (const r of decidable) {
        const k = `${r.what}|${r.appearance}`;
        const g = grouped.get(k) || { what: r.what, appearance: r.appearance, ratios: new Set(), pairs: new Set(), floor: r.floor, pass: true };

        g.ratios.add(r.ratio);
        g.pairs.add(`${r.fg} on ${r.bg}`);
        g.pass = g.pass && r.pass;
        grouped.set(k, g);
    }

    out.push('  subject          appearance  ratio            floor  verdict  painted pair');
    out.push('  ' + '-'.repeat(96));

    for (const g of grouped.values()) {
        const ratios = [...g.ratios].sort((a, b) => a - b);
        const shown = ratios.length === 1 ? `${ratios[0].toFixed(2)}:1` : `${ratios[0].toFixed(2)}-${ratios[ratios.length - 1].toFixed(2)}:1`;

        out.push(
            '  ' + g.what.padEnd(width.what)
            + g.appearance.padEnd(12)
            + shown.padEnd(17)
            + String(g.floor).padEnd(7)
            + (g.pass ? 'PASS   ' : 'FAIL   ').padEnd(9)
            + [...g.pairs].join(' / ')
        );
    }

    out.push('');

    if (undecidable.length) {
        out.push('UNDECIDABLE readings (reported, never counted as pass or fail):');

        for (const r of undecidable) {
            out.push(`  ${r.theme} ${r.lang} ${r.appearance} ${r.toast} ${r.what}: ${r.undecidable}`);
        }

        out.push('');
    }

    if (failed.length) {
        out.push('FAILURES:');

        for (const r of failed) {
            out.push(
                `  ${r.theme} ${r.lang} ${r.appearance} [${r.toast}] ${r.what}: `
                + `${r.ratio}:1 < ${r.floor} -- ${r.fg} on ${r.bg} `
                + `(declared ${r.rawFg}, opacity chain ${r.opacityChain}, ${r.size}px/${r.weight})`
            );
        }

        out.push('');
    }

    /* The type bar is the one thing the repair must NOT have taken: a status colour on the
       physical left edge, which an override that touched a border property would flatten. */
    const bars = [...new Set(rows.map((r) => r.typeBar))].sort();
    out.push(`type-bar colours still painted by the plugin: ${bars.join(', ')}`);
    out.push('');

    if (problems.length) {
        out.push('PREMISE PROBLEMS:');
        problems.forEach((p) => out.push('  ' + p));
        out.push('');
    }

    process.stdout.write(out.join('\n') + '\n');

    if (SELFTEST) {
        if (failed.length === 0) {
            process.stdout.write(
                'SELF-TEST FAILED: with the GAP-481 section cut from the stylesheet the toast must\n'
                + 'be reported as failing. It was not, so this harness is measuring something other\n'
                + 'than the cascade it claims to measure.\n'
            );
            process.exit(1);
        }

        process.stdout.write(
            `SELF-TEST PASSED: ${failed.length} failures with the repair removed, so the instrument\n`
            + 'reaches the element, the plugin stylesheet is loaded, and the override is what moves\n'
            + 'the numbers.\n'
        );
        process.exit(0);
    }

    if (problems.length || failed.length) {
        process.exit(1);
    }

    process.stdout.write('Every painted pair on the storefront toast meets WCAG 2.1 AA 1.4.3.\n');
}

main().catch((e) => {
    process.stderr.write(String(e && e.stack ? e.stack : e) + '\n');
    process.exit(1);
});
