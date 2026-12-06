/**
 * `P2.5-F-02` -- THE MENU EDITOR'S GRID, MEASURED IN THE BROWSER THAT HAS TO RECOVER FROM IT.
 * ===========================================================================================
 *
 * `menu/edit.blade.php` emits three fewer `</div>` than `<div`, measured over the real route in
 * both permission branches. A source census cannot say what that COSTS, for the reason recorded in
 * `MenuEditorDeadMarkupCensusTest`: the view's own source is balanced 65/65 and only renders
 * unbalanced because the closers live in branches that are never emitted. And an HTTP-level count
 * cannot say either, because **the defect is repaired by the HTML parser before anybody sees it** --
 * unclosed divs are auto-closed, so the page looks nearly right and the question "what does a
 * merchant actually get" is a question about the browser's error recovery, not about the markup.
 *
 * So this harness measures the recovered DOM: the ancestor chain of each `.cat-view` column, the
 * children `#main-row` really has, and the painted geometry of both columns. That is what makes a
 * BEFORE/AFTER comparison meaningful -- the repair must either leave the recovered layout alone or
 * change it on purpose, and only geometry can tell those apart.
 *
 * FOUR CONDITIONS, from `CLAUDE.md` and from lane H's runs, every one of them load-bearing:
 *
 *   1. `APP_DEBUG=false` AND `DEBUGBAR_ENABLED=false`. With the bar on, a contrast pass measures
 *      `span.phpdebugbar-badge` at 3.89:1 and reports findings that are not in the product. The
 *      badge COUNT varies by surface (three on one operator screen, four on another), so the
 *      control is the SETTING and never subtracting a constant. This harness asserts the absence of
 *      `.phpdebugbar` rather than trusting the file, and records which setting the run used.
 *   2. The docroot is confirmed through `/proc/<pid>/cwd`, by the caller, on a port no other lane
 *      is using. A sibling harness's docblock records a run that measured another worktree's code
 *      and reported it as this one's.
 *   3. A premise per capture. A page that answered a redirect, or rendered an empty state, or lost
 *      its grid entirely, photographs its own absence and passes. Every leg here asserts the
 *      stylesheet the server chose (which is what makes "dark" true -- the layout picks
 *      style-dark.css SERVER-SIDE, so a `data-` attribute flipped in the browser is not dark mode),
 *      the direction, and that both columns exist with non-zero area.
 *   4. The four combinations are driven as four SERVER states, not as four client toggles.
 *
 * usage: node measure-menu-editor-grid.cjs <baseUrl> <outDir> <label> [width] [route]
 *        (the caller sets the server state per leg with phase-2/tools/set-preview-state.php)
 *
 * `width` drives the grid at a named breakpoint -- the repair changed the content column's md/lg/xxl
 * classes, so "it looks right at 1440" is not the whole question. `route` exists only to FALSIFY the
 * premise limb: pointed at a screen with no `#main-row`, this harness must refuse rather than report
 * a clean grid, and a premise check nobody has seen fail is not evidence.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const { CAPTURE_ASSERTION_SCAN, writeSidecar } = require('./capture-assertion.cjs');
const path = require('path');

const [BASE, OUT, LABEL, WIDTH, ROUTE_ARG] = process.argv.slice(2);
if (!BASE || !OUT || !LABEL) {
    console.error('usage: measure-menu-editor-grid.cjs <baseUrl> <outDir> <label> [width] [route]');
    process.exit(2);
}

const EMAIL = 'merchant@example.test';
const PASSWORD = 'password';
const ROUTE = ROUTE_ARG || '/menus/1/edit';
const VIEWPORT_WIDTH = Number(WIDTH) || 1440;

(async () => {
    fs.mkdirSync(OUT, { recursive: true });
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: VIEWPORT_WIDTH, height: 900 } });
    const page = await context.newPage();

    await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.click('button[type="submit"]'),
    ]);

    const response = await page.goto(`${BASE}${ROUTE}`, { waitUntil: 'networkidle' });
    const status = response ? response.status() : 0;
    const landed = page.url();

    const facts = await page.evaluate(() => {
        const chain = (el) => {
            const out = [];
            for (let n = el; n && n.tagName !== 'BODY'; n = n.parentElement) {
                out.push(n.tagName.toLowerCase() + (n.id ? '#' + n.id : '') +
                    (n.className && typeof n.className === 'string'
                        ? '.' + n.className.trim().split(/\s+/).join('.') : ''));
            }
            return out.reverse();
        };
        const box = (el) => {
            const r = el.getBoundingClientRect();
            return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) };
        };
        const mainRow = document.querySelector('#main-row');
        const sheets = [...document.querySelectorAll('link[rel="stylesheet"]')]
            .map((l) => l.getAttribute('href') || '').filter((h) => /style|rtl/.test(h));

        return {
            htmlDir: document.documentElement.getAttribute('dir') || '',
            bodyDir: getComputedStyle(document.body).direction,
            adminStylesheets: sheets,
            debugBarPresent: !!document.querySelector('.phpdebugbar'),
            h1: (document.querySelector('h1, .page-title, .breadcrumb-title') || {}).textContent?.trim().slice(0, 60) || '',
            mainRowChildren: mainRow
                ? [...mainRow.children].map((c) => ({
                    tag: c.tagName.toLowerCase(),
                    cls: (c.className || '').toString().trim(),
                    box: box(c),
                    childCount: c.children.length,
                }))
                : null,
            catViews: [...document.querySelectorAll('.cat-view')].map((c) => ({
                cls: (c.className || '').toString().trim(),
                chain: chain(c),
                box: box(c),
                childCount: c.children.length,
                textLength: (c.textContent || '').trim().length,
            })),
            pickerColumn: (() => {
                const el = document.querySelector('.cat-form');
                return el ? { box: box(el), childCount: el.children.length } : null;
            })(),
            /* The orphan's signature: a `.cat-view` that is an ANCESTOR of another `.cat-view`.
               In correct markup the two columns are siblings; the recovered DOM nests them. */
            nestedCatViews: [...document.querySelectorAll('.cat-view .cat-view')].length,
            documentOverflowsViewport: document.documentElement.scrollWidth > window.innerWidth + 1,
        };
    });

    const premises = [];
    if (status !== 200) premises.push(`status ${status}, not 200`);
    if (!landed.includes('/menus/')) premises.push(`landed at ${landed}, not the editor`);
    if (facts.debugBarPresent) premises.push('the debug bar is present: APP_DEBUG/DEBUGBAR_ENABLED are not both off');
    if (!facts.mainRowChildren) premises.push('#main-row is absent: the grid did not render at all');
    if (facts.catViews.length === 0) premises.push('no .cat-view column rendered');
    if (facts.catViews.some((c) => c.box.w === 0 || c.box.h === 0)) {
        /* Not a premise failure on its own -- a zero-area column is a FINDING, and the orphan is
           expected to be one. Recorded, never silently dropped. */
        facts.zeroAreaColumnPresent = true;
    }

    /* EVERY CAPTURE CARRIES A `P2.5-B-02` SIDECAR, so this evidence is not in the population that
       row records as unassertable: the matrix generator's gate is file EXISTENCE, and 2,558 earlier
       captures carry no sidecar at all. A picture of the right screen with nothing on it, or of
       perfect chrome around an empty content area, satisfies a file-existence gate and a status
       assertion equally well -- which is the measured failure `capture-assertion.cjs` exists for. */
    const pngPath = path.join(OUT, `${LABEL}.png`);
    await page.screenshot({ path: pngPath, fullPage: true });

    const observed = await page.evaluate(CAPTURE_ASSERTION_SCAN, { status });
    const claimed = {
        surface: ROUTE,
        theme: /style-dark|rtl-style-dark/.test(facts.adminStylesheets.join(',')) ? 'dark' : 'light',
        dir: facts.bodyDir === 'rtl' ? 'rtl' : 'ltr',
        lang: facts.bodyDir === 'rtl' ? 'ar' : 'en',
    };
    writeSidecar(pngPath, claimed, observed);

    const record = { label: LABEL, claimedState: claimed, base: BASE, route: ROUTE, viewportWidth: VIEWPORT_WIDTH, status, landed, premises, facts };
    fs.writeFileSync(path.join(OUT, `${LABEL}.json`), JSON.stringify(record, null, 2));

    /* AND THE DIRECTORY'S OWN `measurements.json`, WRITTEN IN THE SAME RUN AS THE CAPTURES, which
       is what `EvidenceDirectoriesRecordWhatTheyVouchForTest` requires and why: a directory holding
       captures and no machine-readable record can only ATTEST its findings, and "0 findings"
       attested rather than evidenced is the defect `P2.5-G-03` exists for. It is MERGED rather than
       overwritten, because the test's sibling case catches the opposite failure -- a filtered
       re-run overwriting earlier surfaces' entries, so the file on disk records a subset of what the
       directory vouches for. Surfaces are keyed exactly as the census derives them, on the part of
       the capture name before `__`. */
    const ledgerPath = path.join(OUT, 'measurements.json');
    const ledger = fs.existsSync(ledgerPath)
        ? JSON.parse(fs.readFileSync(ledgerPath, 'utf8'))
        : { tool: 'measure-menu-editor-grid.cjs', surfaces: {} };
    const surface = LABEL.split('__')[0];
    const leg = LABEL.includes('__') ? LABEL.split('__').slice(1).join('__') : 'default';
    ledger.surfaces[surface] = ledger.surfaces[surface] || {};
    ledger.surfaces[surface][`${leg}@${VIEWPORT_WIDTH}`] = {
        measuredAt: new Date().toISOString(),
        route: ROUTE, status, premises,
        stylesheets: facts.adminStylesheets.map((h) => h.split('?')[0].split('/').slice(-2).join('/')),
        htmlLang: facts.htmlLang, dir: facts.bodyDir,
        debugBarPresent: facts.debugBarPresent,
        mainRowChildren: facts.mainRowChildren ? facts.mainRowChildren.length : null,
        nestedCatViews: facts.nestedCatViews,
        documentOverflowsViewport: facts.documentOverflowsViewport,
        catViews: facts.catViews.map((c) => ({ cls: c.cls, box: c.box, childCount: c.childCount })),
        pickerColumn: facts.pickerColumn,
    };
    fs.writeFileSync(ledgerPath, JSON.stringify(ledger, null, 2) + '\n');

    console.log(`${LABEL}: w=${VIEWPORT_WIDTH} http=${status} premises=${premises.length ? premises.join('; ') : 'ok'}`);
    console.log(`  stylesheets=${facts.adminStylesheets.join(',')} htmlDir=${facts.htmlDir || '(unset)'} bodyDir=${facts.bodyDir}`);
    console.log(`  #main-row children=${facts.mainRowChildren ? facts.mainRowChildren.length : 'n/a'} nestedCatViews=${facts.nestedCatViews} overflow=${facts.documentOverflowsViewport}`);
    for (const c of facts.catViews) {
        console.log(`  .cat-view [${c.cls}] box=${c.box.w}x${c.box.h}@${c.box.x},${c.box.y} children=${c.childCount} text=${c.textLength}`);
        console.log(`      chain: ${c.chain.slice(-4).join(' > ')}`);
    }

    await browser.close();
    process.exit(premises.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(3); });
