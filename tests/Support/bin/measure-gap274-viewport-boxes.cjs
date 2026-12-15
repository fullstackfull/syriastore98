/**
 * `GAP-274`: THE RENDERED WIDTH OF EVERY VIEWPORT-FRACTION STOREFRONT IMAGE BOX.
 * =================================================================================================
 *
 *   php tests/Support/bin/seed-gap274-viewport-boxes.php
 *   php artisan serve --port=8321 &
 *   node tests/Support/bin/measure-gap274-viewport-boxes.cjs
 *
 * WHY A BROWSER AND NOT A MARKUP READ. `StorefrontImageSizes` records that the five fixed-width
 * thumbnails had their `sizes` read off the markup, which is sound because each declares ONE Tailwind
 * width that holds at every breakpoint. These boxes do not: every one of them is `w-full` inside a
 * grid whose COLUMN COUNT changes at `sm` and `lg`, inside a container whose max-width is the
 * theme's. The width of the box is therefore a function of three things the markup does not state
 * together, and CLAUDE.md §6 records that the storefront paints with a RUNTIME Tailwind JIT build --
 * 270-294 rules injected after load -- so a box measured without the browser is a box no shopper
 * sees.
 *
 * THE GATE THAT MAKES THE NUMBERS MEAN ANYTHING. Before any width is recorded, the script waits for
 * the grid container's computed `display` to be `grid`. A storefront page whose Tailwind has not yet
 * injected still renders every element, and every `w-full` box then measures at the full viewport --
 * a plausible, monotonic, completely wrong table. That failure mode reads as a result, which is why
 * it is asserted rather than slept through.
 *
 * OWNED BY `StorefrontPictureSourceTest`, which is what makes this harness's manual status
 * acceptable: `test_the_viewport_fraction_sizes_end_in_an_exact_calc_and_are_not_tidied_into_order`
 * asserts in source the shape of the three constants this script produces -- the breakpoint ladder,
 * the exact `calc()` tail, and the two deliberate INVERSIONS (307px at 1024 against 350px at 768;
 * 352px at 768 against 480px at 1024) that are the whole reason a browser was needed. So if the
 * layout moves and these figures go stale, the suite still fails on the inversion rather than
 * letting the evidence here go on looking authoritative. `StorefrontResponsiveImageRendersTest`
 * owns the other half: that the pages really render those constants.
 *
 * 640 IS IN THE LADDER AND IS NOT IN THE ORIGINAL TABLE. The three product figures needed `md`, `lg`,
 * `xl` and `2xl`; these grids go two-column at `sm` (640), so a ladder without it would miss the
 * first column change and under-declare every box between 640 and 768.
 */
const path = require('path');

const BASE = process.env.GAP274_BASE || 'http://127.0.0.1:8321';
const WIDTHS = [360, 414, 640, 768, 1024, 1280, 1536, 1920];
const THEMES = ['greentic', 'techzonix', 'stylique'];

/* Each box is recognised by a class ON THE IMAGE, which survives being wrapped in a `<picture>`:
 * the wrap adds a `<source>` sibling and does not touch the `<img>`'s own attributes. */
const BOXES = [
    { page: 'collections', key: 'collection feature tile', match: 'h-80' },
    { page: 'collections', key: 'collection tile',         match: 'h-60' },
    { page: 'blog',        key: 'blog card',               match: null  },
];

(async () => {
    const { chromium } = require(process.env.PLAYWRIGHT_MODULE || '/opt/node-tools/node_modules/playwright/index.js');

    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    let fails = 0;
    const rows = [];

    for (const theme of THEMES) {
        for (const box of BOXES) {
            const url = `${BASE}/gap274-${theme}/${box.page}`;
            const widths = {};

            /* ONE PAGE PER BOX, RESIZED -- NOT ONE PAGE LOAD PER WIDTH. `setViewportSize` re-runs
             * layout against the same document, which is what a width ladder is a measurement of;
             * reloading eight times measures the same thing eight times and, against the
             * single-threaded `artisan serve`, took about eight minutes per cell. The widths are
             * read in ASCENDING order and the document is never reloaded between them, so a
             * container that failed to re-lay out would show as a flat row rather than hide. */
            const page = await browser.newPage({ viewport: { width: WIDTHS[0], height: 900 }, deviceScaleFactor: 1 });

            try {
                /* `domcontentloaded`, NOT `networkidle`: the box's width comes from `w-full` inside
                 * the grid and its height from a fixed `h-*` class, so not one pixel of it depends on
                 * an image having arrived. Waiting for 54 seeded variants to download through a
                 * one-request-at-a-time server measured nothing extra and cost the whole run. */
                await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 });

                // THE NON-VACUITY GATE: utilities are live only once a grid computes as a grid.
                await page.waitForFunction(() => {
                    const g = document.querySelector('[class*="grid-cols"]');
                    return !!g && getComputedStyle(g).display === 'grid';
                }, { timeout: 30000 });

                for (const vw of WIDTHS) {
                    await page.setViewportSize({ width: vw, height: 900 });

                    const measured = await page.evaluate((cls) => {
                        const imgs = Array.from(document.querySelectorAll('img'))
                            .filter((i) => (i.className || '').includes('w-full'))
                            .filter((i) => (cls === null ? true : (i.className || '').includes(cls)))
                            .filter((i) => i.closest('[class*="grid-cols"]'));

                        if (imgs.length === 0) return null;

                        const r = imgs[0].getBoundingClientRect();
                        return { width: Math.round(r.width), count: imgs.length };
                    }, box.match);

                    if (measured === null || measured.width <= 0) {
                        console.log(` FAIL  ${theme} ${box.key} @${vw}: no box measured`);
                        fails++;
                        widths[vw] = null;
                        continue;
                    }

                    widths[vw] = measured.width;
                }
            } catch (e) {
                console.log(` FAIL  ${theme} ${box.key}: ${String(e.message || e).split('\n')[0]}`);
                fails++;
            }

            await page.close();
            rows.push({ theme, key: box.key, widths });
        }
    }

    await browser.close();

    console.log('');
    console.log('  theme      box                      ' + WIDTHS.map((w) => String(w).padStart(6)).join(''));
    console.log('  ' + '-'.repeat(33 + 6 * WIDTHS.length));
    for (const r of rows) {
        console.log('  ' + r.theme.padEnd(11) + r.key.padEnd(25)
            + WIDTHS.map((w) => String(r.widths[w] === null ? '--' : r.widths[w]).padStart(6)).join(''));
    }

    console.log('');
    console.log(fails === 0 ? '  0 failures' : `  ${fails} FAILURES`);
    process.exit(fails === 0 ? 0 : 1);
})();
