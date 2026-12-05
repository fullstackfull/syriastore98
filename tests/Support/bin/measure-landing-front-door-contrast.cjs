#!/usr/bin/env node
/**
 * P03-C-02 — WHAT CHROMIUM ACTUALLY PAINTS ON THE PLATFORM FRONT DOOR, ALL FOUR COMBINATIONS.
 * =================================================================================================
 *
 * The second branch of `P03-C-02` injects an official-site section into the vendored landing page
 * that `/` serves. `PlatformFrontDoorTest` asserts it is present, translated, and that its
 * stylesheet is scoped and uses logical properties. Those are SOURCE-level assertions and they say
 * so. This is the rendered-DOM half: the ratio a visitor's browser really paints, in Arabic (RTL)
 * and English (LTR), light and dark.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT REUSES RATHER THAN REIMPLEMENTS, and why that is a correctness decision
 * -------------------------------------------------------------------------------------------------
 *  - `INSTRUMENT` -- the whole in-page compositing walk -- is REQUIRED from
 *    `measure-storefront-text-contrast-live.cjs`. Not copied. That file's own docblock states the
 *    rule and the reason: a duplicate is a different thing under test, and this repository records
 *    a standalone Blade compiler misleading a reader for exactly that. A change to the walk
 *    therefore changes THIS measurement too, instead of leaving it on a quietly older instrument.
 *    It brings its own `.phpdebugbar` exclusion BY ANCESTOR, its own `rendered()` test, its own
 *    undecidable() reasons and its own positive control, all of which this harness drives.
 *  - `floorFor()` from the same file: WCAG 1.4.3's large-text exception is a function of computed
 *    size and weight, and getting it wrong in either direction invents or hides findings.
 *  - `contrast()` and `rgba()` from `check-storefront-keyboard-live.cjs`.
 *  - `makeSettler()` from `measure-superadmin-premium-live.cjs`. A flat sleep measured one screen
 *    three different ways in one browser while the verdict stayed green -- "passed having measured
 *    LESS, undetectably".
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FOUR COMBINATIONS ARE SETTINGS, SO THEY ARE CAPTURES AND NOT AN EMULATION
 * -------------------------------------------------------------------------------------------------
 * The landing page's direction and appearance come from two platform settings (`SITE_RTL`,
 * `cust_darklayout`) and its language from the operator's `language` column -- NOT from
 * `prefers-color-scheme` and not from a request header. `emulateMedia` would measure a page the
 * product never serves. `render-landing-front-door.php` produces the four real documents and
 * asserts every premise of each one -- landed path, language in both directions, direction,
 * appearance, the RTL stylesheet, and the absence of the debug bar -- before writing it.
 *
 * `APP_DEBUG` is off in the captures and that is re-checked here on the files themselves, because
 * the control is the SETTING and never a subtracted constant.
 *
 * -------------------------------------------------------------------------------------------------
 *  PRECONDITIONS -- it fails loudly rather than reporting a clean pass without them
 * -------------------------------------------------------------------------------------------------
 *   - node with a resolvable Playwright; `php` on PATH with this application's `vendor/`.
 *   - NO `php artisan test` RUNNING IN THIS WORKTREE: this script starts a PHP process of its own,
 *     and CLAUDE.md §3 records that two runs in one tree collide on a shared `Storage::fake()`
 *     disk and fail like a regression.
 *
 * usage: node tests/Support/bin/measure-landing-front-door-contrast.cjs
 *        SS_LFD_SELFTEST=1 node ...   (positive control: MUST report findings)
 *        SS_LFD_KEEP=1 node ...       (keep the capture directory)
 */

'use strict';

const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const REPO = path.resolve(__dirname, '../../..');
const PORT = Number(process.env.SS_LFD_PORT || 8995);
const SELFTEST = process.env.SS_LFD_SELFTEST === '1';

/* REUSED, NOT COPIED -- see the docblock. */
const { contrast, rgba } = require('./check-storefront-keyboard-live.cjs');
const { makeSettler } = require('./measure-superadmin-premium-live.cjs');
const { floorFor, INSTRUMENT } = require('./measure-storefront-text-contrast-live.cjs');

/** The section under test. Every text-bearing element it renders carries one of these classes. */
const SECTION_CLASS = 'ss-ofs';

const MIME = {
    '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript',
    '.json': 'application/json', '.svg': 'image/svg+xml', '.png': 'image/png',
    '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.ico': 'image/x-icon',
    '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf', '.eot': 'application/vnd.ms-fontobject',
    '.mp4': 'video/mp4', '.webp': 'image/webp',
};

function playwright() {
    for (const candidate of [process.env.PLAYWRIGHT, 'playwright']) {
        if (!candidate) continue;
        try { return require(candidate); } catch (e) { /* next */ }
    }

    throw new Error('Playwright does not resolve. CLAUDE.md records that the global install '
        + 'resolves from this repository with no local node_modules; if it no longer does, say so '
        + 'rather than reporting a clean pass.');
}

/**
 * The capture dir, plus the repo roots the landing layout's assets really live under.
 *
 * `/packages/` IS THE ONE THE STOREFRONT HARNESS DOES NOT NEED. The landing layout references its
 * stylesheets as `url('packages/workdo/LandingPage/src/Resources/assets/css/...')`, i.e. from the
 * REPOSITORY root rather than from `public/`. Without this root every stylesheet 404s and the page
 * is measured unstyled -- which would read as a clean pass, because unstyled black on white is
 * 21:1. The run therefore counts the stylesheets that actually loaded and refuses on zero.
 */
function serve(captureDir) {
    const roots = [
        { prefix: '/__capture/', dir: captureDir },
        { prefix: '/packages/', dir: path.join(REPO, 'packages') },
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

async function main() {
    const { chromium } = playwright();

    const captureDir = fs.mkdtempSync(path.join(os.tmpdir(), 'ss-lfd-'));

    process.stdout.write('rendering the four combinations...\n');
    process.stdout.write(execFileSync('php', [
        path.join(REPO, 'tests/Support/bin/render-landing-front-door.php'), captureDir,
    ], { cwd: REPO, encoding: 'utf8' }));

    const manifest = JSON.parse(fs.readFileSync(path.join(captureDir, 'manifest.json'), 'utf8'));
    const keys = Object.keys(manifest);

    if (keys.length !== 4) {
        throw new Error(`expected 4 captures, got ${keys.length} -- the combinations are not all there`);
    }

    /* THE CONTROL, re-checked on the files. A finding could otherwise be the debug bar. */
    const withBar = keys.filter((k) =>
        fs.readFileSync(path.join(captureDir, k + '.html'), 'utf8').includes('phpdebugbar'));

    if (withBar.length > 0) {
        throw new Error('the debug bar is in ' + withBar.length + ' capture(s), so a finding could '
            + 'be the bar rather than the product: ' + withBar.join(', '));
    }

    const server = await serve(captureDir);
    const browser = await chromium.launch({ args: ['--no-sandbox'] });

    const findings = [];
    const undecidable = [];
    let sectionRuns = 0;
    let totalRuns = 0;
    let unsettled = 0;
    let controlsReported = 0;
    const perCapture = [];

    for (const key of keys) {
        const row = manifest[key];
        const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        const page = await context.newPage();

        const sheets = [];
        page.on('response', (r) => {
            if (r.url().endsWith('.css')) { sheets.push([r.status(), r.url()]); }
        });

        await page.addInitScript(INSTRUMENT);
        await page.goto(`http://127.0.0.1:${PORT}/__capture/${key}.html`, { waitUntil: 'load' });

        const settle = makeSettler(page);
        const settled = await settle('body');

        if (!settled || settled.settled === false) { unsettled++; }

        /* THE DIRECTION, RE-ASSERTED IN THE BROWSER. A stylesheet or a script could still flip it,
           which is why the storefront harness re-reads it here rather than trusting the capture. */
        const liveDir = await page.evaluate(() =>
            getComputedStyle(document.body).direction || document.documentElement.getAttribute('dir') || 'ltr');

        if (liveDir !== row.dir) {
            throw new Error(`${key}: the browser computes dir=${liveDir} where the capture is `
                + `named ${row.dir}, so this reading is not the combination it claims`);
        }

        /* THE SECTION IS REALLY IN THE DOM, and its stylesheet really loaded. An unstyled page
           measures 21:1 and would read as a clean pass. */
        const present = await page.evaluate((cls) => !!document.querySelector('.' + cls), SECTION_CLASS);

        if (!present) {
            throw new Error(`${key}: the injected section is not in the rendered DOM`);
        }

        const loaded = sheets.filter(([status]) => status === 200).length;

        if (loaded === 0) {
            throw new Error(`${key}: no stylesheet loaded (${sheets.length} requested), so this `
                + 'would be a measurement of an unstyled document');
        }

        if (SELFTEST) {
            await page.evaluate(() => window.__sftc.plantKnownBad());
        }

        const rows = await page.evaluate(() => window.__sftc.read());
        let capSection = 0;
        let capFindings = 0;

        for (const r of rows) {
            totalRuns++;

            const isControl = String(r.cls).includes('sftc-control') || r.text.includes('SFTC positive control');
            const inSection = String(r.cls).includes(SECTION_CLASS);

            if (!inSection && !isControl) { continue; }

            if (inSection) { sectionRuns++; capSection++; }

            if (r.undecidable) {
                undecidable.push({ key, ...r });
                continue;
            }

            const ratio = contrast(rgba(`rgb(${r.fg.join(',')})`), rgba(`rgb(${r.bg.join(',')})`));
            const floor = floorFor(r.size, r.weight);

            if (ratio + 0.005 < floor) {
                if (isControl) { controlsReported++; continue; }

                capFindings++;
                findings.push({
                    key, dir: row.dir, appearance: row.appearance, lang: row.lang,
                    tag: r.tag, cls: r.cls, text: r.text,
                    ratio: Number(ratio.toFixed(2)), floor,
                    fg: `rgb(${r.fg.join(',')})`, bg: `rgb(${r.bg.join(',')})`,
                    size: r.size, weight: r.weight,
                });

                continue;
            }

            if (isControl) { continue; }

            perCapture.push({
                key, dir: row.dir, appearance: row.appearance, lang: row.lang,
                tag: r.tag, cls: String(r.cls).slice(0, 28), text: r.text.slice(0, 34),
                ratio: Number(ratio.toFixed(2)), floor, size: r.size, weight: r.weight,
            });
        }

        process.stdout.write(`  ${key.padEnd(38)} dir=${row.dir} ${String(row.appearance).padEnd(5)} `
            + `lang=${row.lang}  sheets=${loaded}  section text runs=${capSection}  `
            + `page text runs=${rows.length}  findings=${capFindings}\n`);

        await context.close();
    }

    await browser.close();
    server.close();

    if (!process.env.SS_LFD_KEEP) { fs.rmSync(captureDir, { recursive: true, force: true }); }

    process.stdout.write('\n---------------------------------------------- every measured run\n');

    for (const r of perCapture) {
        process.stdout.write(`  ${r.ratio.toFixed(2).padStart(6)}:1  floor ${r.floor.toFixed(1)}  `
            + `${r.dir}/${r.appearance}  <${r.tag}> ${r.cls.padEnd(28)} ${r.size}px/${r.weight}  ${r.text}\n`);
    }

    process.stdout.write('\n----------------------------------------------------------- totals\n');
    process.stdout.write(`captures: ${keys.length} (2 directions x 2 appearances, Arabic on RTL, English on LTR)\n`);
    process.stdout.write(`text runs enumerated on the whole page: ${totalRuns}\n`);
    process.stdout.write(`text runs inside .${SECTION_CLASS}: ${sectionRuns}\n`);
    process.stdout.write(`undecidable readings: ${undecidable.length}\n`);
    process.stdout.write(`pages that would not settle: ${unsettled}\n`);
    process.stdout.write(`findings below the WCAG 1.4.3 floor: ${findings.length}\n`);

    for (const f of findings) {
        process.stdout.write(`  FINDING ${f.ratio}:1 < ${f.floor}  ${f.dir}/${f.appearance}/${f.lang}  `
            + `<${f.tag} class="${f.cls}">  ${f.fg} on ${f.bg}  ${f.size}px/${f.weight}  "${f.text}"\n`);
    }

    for (const u of undecidable) {
        process.stdout.write(`  UNDECIDABLE ${u.key} <${u.tag} class="${u.cls}">: ${u.undecidable}\n`);
    }

    if (SELFTEST) {
        process.stdout.write(`\npositive controls reported: ${controlsReported} of ${keys.length}\n`);

        if (controlsReported !== keys.length) {
            process.stdout.write('REFUSED: the instrument did not report a planted failure on every '
                + 'capture, so a clean pass from it would mean nothing.\n');
            process.exit(3);
        }

        process.stdout.write('SELFTEST PASSED: the instrument reports a planted failure.\n');
        process.exit(0);
    }

    if (unsettled > 0) {
        process.stdout.write('\nREFUSED: a page never settled, so its readings describe a moving '
            + 'page and the coverage is unknown.\n');
        process.exit(4);
    }

    if (sectionRuns === 0) {
        process.stdout.write('\nREFUSED: no text run inside the section was measured, so a clean '
            + 'result would say nothing about it.\n');
        process.exit(5);
    }

    process.exit(findings.length === 0 ? 0 : 1);
}

if (require.main === module) {
    main().catch((e) => {
        process.stderr.write('FAILED: ' + (e && e.message ? e.message : String(e)) + '\n');
        process.exit(2);
    });
}

module.exports = { SECTION_CLASS };
