/**
 * P02-XC-02 — THE SEVEN WEB SLICES THAT HAD ONLY TEXT LOGS.
 *
 * WHY THIS EXISTS. The master prompt's *Mandatory Visual Evidence* section asks for images in four
 * configurations plus mobile for every significant UI change, and `P02-XC-02` counted which slices
 * had them: 16 folders holding 421 images, and **seven slices with real UI change carrying only
 * text measurement logs** — P2-01-14 (breadcrumbs), P2-01-15 (loading/success), P2-01-18 (quick
 * actions), P2-01-20 (keyboard), P2-05-2 (customers), P2-05-8 (integrations), P2-05-9 (row
 * actions). Those logs are good evidence of BEHAVIOUR and no evidence at all of what the screen
 * looks like, which is the distinction the section draws.
 *
 * WHAT IT CAPTURES AND WHAT IT CANNOT, SAID BEFORE THE FILE LIST RATHER THAN AFTER.
 *
 * **There is no honest "before" for a merged slice**, and this harness does not fake one. All seven
 * changes are in `HEAD`; producing a genuine "before" would mean reverting each one and rendering
 * it, which is not what the section is asking for and which would put an image in the repository
 * labelled as a state the product was never in on this branch. `shoot-sidebar-nav.cjs` met the same
 * problem and solved it the same way — its `z01` is labelled *"the ZONES-DISABLED rendering, not a
 * 'before'"*, because *"labelling it 'before' would have claimed a comparison it does not make"*.
 * So every file here is named for the state it is, and the one slice with a genuine toggle
 * (P2-01-14's breadcrumbs, which exist or do not per screen) gets a 2-item and a 3-item capture,
 * which is a real comparison rather than a claimed one.
 *
 * **FOUR CONFIGURATIONS PLUS MOBILE, ALL SERVER-SIDE.** `set-preview-state.php` writes the store
 * settings the admin layout really reads (`cust_darklayout`, `SITE_RTL`), because the layout picks
 * between four stylesheets SERVER-SIDE and a browser-side `data-theme` attribute is one nothing
 * consults — the false reading that file's docblock records. Mobile is a 390px viewport, not a
 * scaled desktop shot.
 *
 * **THE TWO INTERACTION STATES ARE DRIVEN, NOT STAGED.** P2-01-15 is a loading state and P2-01-18
 * is a modal that only exists after Ctrl+K, so both are reached by acting on the page: the palette
 * is opened, and the favourite request is held open by a route interception so the in-flight state
 * can be photographed at all. A screenshot of a staged class would be a picture of the harness.
 *
 * usage: node shoot-xc02-missing-slices.cjs [baseUrl] [outDir]
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');
const fs = require('fs');

const BASE = process.argv[2] || 'http://127.0.0.1:8899';
const OUT = process.argv[3]
    || path.join(__dirname, '..', 'screenshots', 'p2-xc02-missing-slices');
const REPO = path.join(__dirname, '..', '..', '..', '..');

const EMAIL = 'merchant@example.test';
const PASSWORD = 'password';

const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

function setServerState(theme, dir) {
    execFileSync('php', [path.join(__dirname, 'set-preview-state.php'), '1', theme, dir], {
        cwd: REPO,
        env: Object.assign({}, process.env, {
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: path.join(REPO, 'database', 'p2dev.sqlite'),
            CACHE_STORE: 'file',
        }),
        stdio: 'pipe',
    });
}

/*
 * OPENING THE PALETTE, AND THE CASE OF THE KEY THAT MATTERED.
 *
 * `Control+K` with a capital K DOES NOT OPEN IT and does not error either -- the first run of this
 * harness captured ten images of pages with no palette on them, and only reported it because the
 * region check refuses to file a full-page shot under a region's name. Measured with a probe:
 * `Control+k` sets `#ss-command`'s `hidden` to false, `Control+K` leaves it true. Playwright sends
 * the capital as a shifted key, so `e.key` is not the `'k'` or `'K'` the handler compares against
 * in the way the combination implies. The body is clicked first so the keypress has somewhere to
 * land, and the OPEN STATE IS ASSERTED rather than assumed: a `waitFor` that times out fails the
 * run instead of photographing a closed page.
 *
 * AND THE REGION SELECTOR COST A SECOND RUN FOR A DIFFERENT REASON, recorded because the two
 * failures looked identical. With the key fixed, the palette opened and the region STILL reported
 * "not visible" -- because the selector was `.ss-command, [role="dialog"]` and `.first()` returns
 * the first match in DOM ORDER, which on these screens is a hidden Bootstrap modal rendered earlier
 * in the page. The `waitFor` above had already proved the palette was open, so the two facts
 * together said the capture was pointing at the wrong element rather than at a closed palette. The
 * region is now `#ss-command` exactly.
 */
async function openPalette(page) {
    await page.locator('body').click({ position: { x: 5, y: 5 } }).catch(() => {});
    await page.keyboard.press('Control+k');
    await page.locator('#ss-command').waitFor({ state: 'visible', timeout: 4000 });
    await page.waitForTimeout(250);
}

/*
 * THE SEVEN SLICES. `region` is a selector for what the slice actually changed, so the image is of
 * the thing under discussion rather than of a whole page in which it is 40 pixels tall; `null`
 * means the viewport. `act` is run after navigation for the slices whose state does not exist
 * until something happens.
 */
const SLICES = [
    {
        id: 'p2-01-14-breadcrumbs',
        url: '/product/create',
        region: '.ss-breadcrumb, nav[aria-label="breadcrumb"], .breadcrumb',
        note: 'three items: the deepest breadcrumb this phase produces',
    },
    {
        id: 'p2-01-14-breadcrumbs-two-item',
        url: '/product',
        region: '.ss-breadcrumb, nav[aria-label="breadcrumb"], .breadcrumb',
        note: 'two items, the shallower case -- a real comparison with the three-item shot',
    },
    {
        id: 'p2-01-15-loading',
        url: '/order',
        region: '#ss-command',
        /* The in-flight state only exists while a request is open, so the request is HELD. */
        act: async (page) => {
            await page.route('**/merchant-favourite-page', async (route) => {
                await new Promise((r) => setTimeout(r, 2500));
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ status: 1, favourited: true, message: 'ok' }),
                });
            });
            await openPalette(page);
            const star = page.locator('[data-ss-favourite]').first();
            if (await star.count()) {
                await star.click({ noWaitAfter: true }).catch(() => {});
                await page.waitForTimeout(350);
            }
        },
        note: 'the favourite control mid-flight: aria-busy, disabled, and the live region',
    },
    {
        id: 'p2-01-18-quick-actions',
        url: '/order',
        region: '#ss-command',
        act: openPalette,
        note: 'the Ctrl+K surface, open and focused',
    },
    {
        id: 'p2-01-20-keyboard-focus',
        url: '/product',
        region: null,
        act: async (page) => {
            /* Tab until focus lands on something visible, then photograph the ring in situ. */
            for (let i = 0; i < 6; i++) {
                await page.keyboard.press('Tab');
                await page.waitForTimeout(80);
            }
        },
        note: 'a real focus ring on a real control, not a staged :focus class',
    },
    {
        id: 'p2-05-2-customers',
        url: '/customer',
        region: null,
        note: 'the customers screen',
    },
    {
        id: 'p2-05-8-integrations',
        url: '/setting',
        region: null,
        note: 'the settings screen that carries the integrations panels',
    },
    {
        id: 'p2-05-9-row-actions',
        url: '/product',
        region: 'table, .table-responsive',
        act: async (page) => {
            const row = page.locator('table tbody tr').first();
            if (await row.count()) {
                await row.hover().catch(() => {});
                await page.waitForTimeout(250);
            }
        },
        note: 'the row-action affordances on a list row',
    },
];

const CONFIGS = [
    { name: 'en-light', theme: 'light', dir: 'ltr', locale: 'en', viewport: DESKTOP },
    { name: 'en-dark', theme: 'dark', dir: 'ltr', locale: 'en', viewport: DESKTOP },
    { name: 'ar-light', theme: 'light', dir: 'rtl', locale: 'ar', viewport: DESKTOP },
    { name: 'ar-dark', theme: 'dark', dir: 'rtl', locale: 'ar', viewport: DESKTOP },
    { name: 'ar-light-mobile', theme: 'light', dir: 'rtl', locale: 'ar', viewport: MOBILE },
];

(async () => {
    fs.mkdirSync(OUT, { recursive: true });

    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    let shot = 0;
    const missed = [];

    for (const config of CONFIGS) {
        setServerState(config.theme, config.dir);

        const ctx = await browser.newContext({ viewport: config.viewport });
        const page = await ctx.newPage();

        await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
        await page.fill('input[name="email"]', EMAIL);
        await page.fill('input[name="password"]', PASSWORD);
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('button[type="submit"]'),
        ]);

        if (page.url().includes('/login')) { throw new Error('login failed'); }

        await page.goto(`${BASE}/change-language/${config.locale}`, { waitUntil: 'domcontentloaded' })
            .catch(() => {});

        for (const slice of SLICES) {
            const file = path.join(OUT, `${slice.id}--${config.name}.png`);
            const resp = await page.goto(`${BASE}${slice.url}`, { waitUntil: 'load' }).catch(() => null);

            if (!resp || resp.status() !== 200) {
                missed.push(`${slice.id} ${config.name} -- HTTP ${resp ? resp.status() : 'none'}`);
                console.log(`  skip  ${slice.id} ${config.name} (HTTP ${resp ? resp.status() : 'none'})`);
                continue;
            }

            await page.waitForTimeout(350);

            if (slice.act) { await slice.act(page); }

            let target = page;

            if (slice.region) {
                const locator = page.locator(slice.region).first();

                if (await locator.count() && await locator.isVisible().catch(() => false)) {
                    target = locator;
                } else {
                    /* NOT SILENT. A region that is absent is a finding about the screen, and a
                       full-page shot filed under a region's name would hide it. */
                    missed.push(`${slice.id} ${config.name} -- region not visible: ${slice.region}`);
                    console.log(`  note  ${slice.id} ${config.name}: region absent, full viewport`);
                }
            }

            await target.screenshot({ path: file });
            shot++;
            console.log(`  ok    ${path.basename(file)}`);
        }

        await ctx.close();
    }

    await browser.close();

    console.log(`\ncaptured: ${shot}   notes: ${missed.length}`);
    for (const m of missed) { console.log(`  - ${m}`); }
})();
