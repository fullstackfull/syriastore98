/**
 * PHASE 03 -- IS THE FOOTER HEADING RANK VISIBLE? MEASURE, DO NOT ASSERT.
 * =================================================================================================
 *
 *   SS_SF_BASE=http://127.0.0.1:8899 \
 *     node docs/development/phase-3/tools/measure-footer-heading-boxes.cjs <out.json>
 *
 * The axe `heading-order` fix changes the storefront footers' column titles from <h4> to <h2>.
 * The claim that goes with it is that NOTHING MOVES: Tailwind's preflight resets every heading to
 * `font-size: inherit` and `font-weight: inherit`, the storefront loads the runtime JIT CDN, and
 * the three theme stylesheets declare no h2 or h4 rule at all -- so the size comes entirely from
 * the utility classes on the tag, which the change does not touch.
 *
 * THAT IS AN ARGUMENT, NOT A MEASUREMENT, and this project has a standing rule about the
 * difference. M2 made the same kind of change (wrapping a header control in <li>) and settled it
 * by comparing 21 bounding boxes across 3 viewports rather than by reasoning about `display:
 * contents`. This is the same instrument for this change.
 *
 * WHAT IT RECORDS per footer heading and for the announcement bar, keyed by the heading's own
 * TEXT rather than by its index --
 * because the rank change does not reorder anything, but a future edit might, and an index-keyed
 * comparison would then report a move that is really a reorder:
 *
 *   x, y, width, height   DOMRect, rounded to 2dp
 *   fontSize, fontWeight, lineHeight, marginTop, marginBottom, color   computed
 *   tag                   so the two runs can be told apart at a glance
 *
 * THREE VIEWPORTS, because the footers are responsive grids (`grid-cols-1 sm:grid-cols-2
 * lg:grid-cols-5`) and a rank that is inert at one width is not thereby inert at another.
 *
 * IT DRIVES THE STORES, NOT THE THEMES. A theme is reachable only through a store that selects it,
 * and `p3fixt-no-theme` is deliberately included even though it renders stylique -- `theme.active`
 * is stylique, so an empty `theme_id` does not reach the resources/views fallback.
 */
const { chromium } = require('playwright');
const fs = require('fs');

const B = process.env.SS_SF_BASE || `http://127.0.0.1:${process.env.SS_P3_PORT || '8899'}`;
const OUT = process.argv[2];

const STORES = [
  ['damascus-textiles', 'stylique'],
  ['p3fixt-homs-tech', 'techzonix'],
  ['p3fixt-latakia-green', 'greentic'],
];
const VIEWPORTS = [[1440, 900], [1024, 800], [390, 844]];

(async () => {
  if (!OUT) {
    console.error('usage: measure-footer-heading-boxes.cjs <out.json>');
    process.exit(2);
  }

  const browser = await chromium.launch();
  const record = {};
  let headings = 0;

  for (const [vw, vh] of VIEWPORTS) {
    const ctx = await browser.newContext({ viewport: { width: vw, height: vh } });
    const page = await ctx.newPage();

    for (const [slug, theme] of STORES) {
      const res = await page.goto(`${B}/${slug}/home`, { waitUntil: 'load', timeout: 30000 })
        .catch(() => null);

      if (!res || res.status() >= 400) {
        console.error(`  !! ${theme} @${vw}: ${res ? 'HTTP ' + res.status() : 'navigation failed'}`);
        process.exitCode = 2;
        continue;
      }
      await page.waitForTimeout(600);

      const rows = await page.evaluate(() => {
        const out = {};

        const read = (el, key) => {
          const r = el.getBoundingClientRect();
          const c = getComputedStyle(el);
          out[key] = {
            tag: el.tagName.toLowerCase(),
            x: Math.round(r.x * 100) / 100, y: Math.round(r.y * 100) / 100,
            w: Math.round(r.width * 100) / 100, h: Math.round(r.height * 100) / 100,
            fontSize: c.fontSize, fontWeight: c.fontWeight, lineHeight: c.lineHeight,
            marginTop: c.marginTop, marginBottom: c.marginBottom, color: c.color,
            display: c.display, position: c.position, backgroundColor: c.backgroundColor,
          };
        };

        const footer = document.querySelector('footer');
        if (footer) {
          for (const h of footer.querySelectorAll('h1,h2,h3,h4,h5,h6')) {
            read(h, (h.textContent || '').trim().slice(0, 40));
          }
        }

        /* THE OTHER ELEMENT THIS SLICE RE-TAGGED. The axe `region` fix changes the announcement
           bar's root from a bare container to a named `section`, and the same question applies:
           does the tag paint? `div` and `section` are both block-level with no default margin,
           and Tailwind's preflight normalises the rest -- but that is the argument, and this is
           the measurement. Its OWN box is recorded, plus `display`, `position` and background,
           because `relative z-20` and the sticky header above it are what a tag change could
           plausibly disturb. */
        const bar = document.querySelector('.announcement-bar');
        if (bar) read(bar, '[announcement-bar]');

        return out;
      });

      const count = Object.keys(rows).length;
      headings += count;
      record[`${theme}@${vw}x${vh}`] = rows;
      console.log(`  ${theme.padEnd(10)} ${String(vw).padStart(4)}px  ${count} footer heading(s)`);
    }
    await ctx.close();
  }
  await browser.close();

  /* THE PREMISE, PRINTED AND ENFORCED. A run that found no heading would write an empty record
     and a later diff of two empty records reports "0 differed" -- the strongest possible reading
     from the weakest possible evidence. */
  if (headings === 0) {
    console.error('\n  PREMISE FAILED: no footer heading was found on any store at any viewport.');
    process.exit(2);
  }

  fs.writeFileSync(OUT, JSON.stringify(record, null, 2));
  console.log(`\n  ${headings} heading measurement(s) over ${STORES.length} stores `
    + `x ${VIEWPORTS.length} viewports -> ${OUT}`);
  console.log(`  base: ${B}`);
})();
