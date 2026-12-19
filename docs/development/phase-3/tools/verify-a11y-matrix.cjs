/**
 * PHASE 03 M2-E — THE FULL CROSS-STORE ACCESSIBILITY MATRIX.
 *
 *   node docs/development/phase-3/tools/verify-a11y-matrix.cjs [--rule color-contrast] [--detail]
 *
 * WHY THIS EXISTS RATHER THAN REUSING THE OTHER TWO SWEEPS. Each of the earlier ones left a hole,
 * and both holes produced a wrong number that looked right:
 *
 *   1. `auto` WAS NEVER SWEPT, and `auto` is the DEFAULT. A shopper who has never touched the
 *      control is on `auto`, which resolves through `prefers-color-scheme`. A rule written only for
 *      `[data-ss-theme="dark"]` therefore misses most visitors -- the exact mistake the stylique
 *      page-background fix made on its first draft. Driving only the explicit states tests the
 *      state fewest people are in. Here `auto` is driven twice, under an OS that says light and an
 *      OS that says dark, and the rendered appearance is READ BACK and asserted against what was
 *      asked for, so a toggle that silently fails to apply cannot pass as a clean sweep.
 *
 *   2. ARABIC WAS NEVER SWEPT. The storefront ships ar-RTL and en-LTR. RTL changes which logical
 *      side a control sits on and therefore what overlaps what; and a label hard-coded in English
 *      is only visible as a defect when the page is Arabic.
 *
 * A THIRD HOLE, in a tool rather than its coverage, is worth recording because it is the reason
 * this file reads the appearance back. `verify-performance-a11y.cjs` clicked the appearance toggle
 * to time a paint and then ran axe. The control cycles light -> dark -> auto, so every violation
 * was attributed to the state BEFORE the click rather than the one axe actually saw. It reported
 * 59 color-contrast nodes over 19 rows -- greentic light /home at 19 nodes among them -- where a
 * direct sweep of those same combinations found none. Fixed there; guarded against here.
 *
 * WHAT A PASS MEANS, EXACTLY. No violation of the rules axe can automate, which is roughly a third
 * of WCAG. It is not an accessibility pass. Keyboard order, focus management, meaningful alt text
 * and whether a label describes its control still need a person.
 */
const { chromium } = require('playwright');
const fs = require('fs');

/*
 * AXE'S PATH IS AN ENV KNOB for the same reason the port is: this was an absolute path into ANOTHER
 * checkout (`/home/user/syriastore98`), so a worktree without axe installed there aborts with
 * exit 2 even though axe is present on the box. Set `SS_AXE_PATH` to the `axe.min.js` you have.
 */
const AXE_PATH = process.env.SS_AXE_PATH
    || require('path').resolve(__dirname, '../../../../node_modules/axe-core/axe.min.js');
/*
 * THE PORT IS AN ENV KNOB AND THAT IS NOT A STYLE PREFERENCE. This was a hard-coded 8899 and
 * parallel worktrees share a host: a lane measured 8899 and got ANOTHER worktree's dev server, so
 * every figure it produced described a different checkout of this repository. Set `SS_SF_BASE` (or
 * `SS_P3_PORT`) to a port nothing else on the box is using, and the run prints the base it used.
 */
const B = process.env.SS_SF_BASE
    || `http://127.0.0.1:${process.env.SS_P3_PORT || '8899'}`;

/** Every fixture store, with the theme it resolves to. `p3fixt-no-theme` has an EMPTY theme_id. */
const STORES = [
  ['damascus-textiles',    'stylique'],
  ['aleppo-soap',          'stylique-2'],
  ['p3fixt-homs-tech',     'techzonix'],
  ['p3fixt-latakia-green', 'greentic'],
  ['p3fixt-no-theme',      'fallback'],
];
/*
 * A STORE FILTER. IT USED TO EXIST BECAUSE THE FIXTURE WAS NOT REPRODUCIBLE; IT NOW EXISTS ONLY TO
 * NARROW A RUN DELIBERATELY, AND A NARROWED RUN STILL SAYS SO IN ITS FIRST LINE.
 *
 * THE ORIGINAL REASON IS KEPT BECAUSE IT WAS TRUE TWICE AND FIXED TWICE, IN TWO DIFFERENT HALVES.
 *
 *   (1) THE MEDIA HALF, fixed 2026-12-01. It used to read: *"`seed-storefront-fixture.php` refuses
 *       to seed a store whose images are not already at `uploads/<store_id>/p3fixt`, and the
 *       committed folders are ids 2, 5 and 6 -- the ids an EARLIER run happened to assign."* The
 *       committed tree is now keyed by SLUG under `fixtures/media/by-slug/` and staged at
 *       `uploads/<the id that store has in THIS database>/`, so a clean database seeds with no
 *       refusals -- measured, 31 tiles copied, 0 refusals.
 *
 *   (2) THE STORE-SET HALF, fixed 2026-12-01 LATER THE SAME DAY, and it is the one that actually
 *       bit a reader repeating a dated measurement. It used to read: *"the stores created are
 *       `my-store` (1), `stylique` (2), `p3fixt-no-theme` (3), `p3fixt-homs-tech` (4) and
 *       `p3fixt-latakia-green` (5), and the seeder prints 'no store with slug damascus-textiles,
 *       skipped' ... so a five-store run cannot happen in one go here."* **The cause was one
 *       environment variable, not the fixture.** There is no `.env`, so `APP_ENV` defaults to
 *       `production`; `database/seed-p2dev.php:15` refuses outside local/testing and is the only
 *       creator of the first two entries of `STORES` below; and `php artisan tinker --execute`
 *       prints that exception and EXITS 0. With `APP_ENV=local` on the recipe all five stores
 *       exist, and `seed-storefront-fixture.php` now REFUSES an incomplete set rather than
 *       printing "skipped" and exiting 0. The whole sequence is in that tool's usage block;
 *       `evidence/p03-fixture-store-set-2026-12-01/` is the measurement.
 *
 * SO THE FIVE-STORE RUN HAPPENED: 2026-12-02, **232 page loads in one run**, 0 nodes, every load
 * rendering the appearance and direction it was asked for -- `evidence/p03-a03-five-store-axe-2026-12-02/`.
 * `p3fixt-no-theme` still carries no catalogue, so it yields no product route and the run says so
 * under its own heading rather than counting it as a pass.
 */
const STORE_FILTER = (process.env.SS_P3_STORES || '').split(',').map((x) => x.trim()).filter(Boolean);

const LOCALES = ['en', 'ar'];
const ROUTES  = ['/home', '/product-list', '/cart', '/login'];

/*
 * `P03-A-03`'s TWO MISSING SURFACES. The matrix row records this set as *"routes | 4 -- /home,
 * /product-list, /cart, /login"* and names the omission: *"Product detail and checkout -- the two
 * highest-value shopper surfaces -- were never captured, never contrast-checked, never axe-scanned
 * and never UX-validated in Phase 03."*
 *
 * `/checkout` is a fixed path. `/product/{slug}` is NOT: it needs a per-store product slug, which
 * is the reason given for the omission in `PHASE-03-M1-THREE-THEME-BASELINE.md` §5.4. It is
 * DISCOVERED per store from that store's own home page rather than hard-coded, because a
 * hard-coded fixture slug is a line citation by another name -- it goes stale the moment the
 * fixture's catalogue changes, and it would silently measure a 302 as a page. A store whose
 * catalogue yields no product link is REPORTED as such and its product row is skipped; it is not
 * counted as a clean pass.
 */
const CHECKOUT_ROUTE = '/checkout';

async function discoverProductRoute(page, base, slug) {
    const res = await page.goto(`${base}/${slug}/home`, { waitUntil: 'domcontentloaded' })
        .catch(() => null);

    if (!res || res.status() >= 400) return null;

    const href = await page.evaluate(() => {
        const a = document.querySelector('a[href*="/product/"]');
        return a ? a.getAttribute('href') : null;
    }).catch(() => null);

    if (!href) return null;

    const m = String(href).match(/\/product\/([^/?#]+)/);

    return m ? `/product/${m[1]}` : null;
}

/**
 * The appearance states a shopper can be in. `stored` is what goes in localStorage; `os` is what
 * the device reports. `auto` appears twice because its whole point is that the OS decides.
 */
const STATES = [
  { name: 'light',      stored: 'light', os: 'light', expect: 'light' },
  { name: 'dark',       stored: 'dark',  os: 'light', expect: 'dark'  },
  { name: 'auto/os-lt', stored: null,    os: 'light', expect: 'auto'  },
  { name: 'auto/os-dk', stored: null,    os: 'dark',  expect: 'auto'  },
];

/*
 * `--rule` TAKES A COMMA-SEPARATED LIST, not one id, and that is not a convenience.
 *
 * The four open axe findings on the storefront are four SEPARATE rules (`region`, `heading-order`,
 * `landmark-unique`, `landmark-one-main`). Measuring them one rule at a time means four full
 * sweeps of the same matrix to get one before/after reading -- and, worse, four sweeps of a
 * fixture that is rebuilt by hand, so a figure from sweep 1 and a figure from sweep 4 may not
 * describe the same database. axe's `runOnly` already accepts an ARRAY of rule ids; this passes
 * the whole set in one page evaluation, so all four counts come from one render of one page.
 *
 * A single id still works unchanged: 'region'.split(',') is ['region'].
 */
const ONLY_RULE = (() => {
  const i = process.argv.indexOf('--rule');
  if (i < 0) return null;
  const ids = String(process.argv[i + 1] || '').split(',').map((x) => x.trim()).filter(Boolean);
  return ids.length ? ids : null;
})();
const DETAIL = process.argv.includes('--detail');

(async () => {
  if (!fs.existsSync(AXE_PATH)) {
    console.error(`axe-core is not installed at ${AXE_PATH}.\n`
      + '  npm install --no-save axe-core@4.10.2');
    process.exit(2);
  }
  const AXE = fs.readFileSync(AXE_PATH, 'utf8');

  const browser = await chromium.launch();
  const tally   = {};      // rule -> {nodes, rows, where:Set}
  const routeTally = {};   // rule -> route -> nodes. Which PAGE, not just which theme.
  const detail  = [];
  const mismatched = [];   // the appearance did not apply -- the sweep would be meaningless
  const noProductRoute = []; // a store whose catalogue yielded no product link: NOT a clean pass
  let loads = 0, failedLoads = 0;

  const stores = STORE_FILTER.length
    ? STORES.filter(([slug]) => STORE_FILTER.includes(slug))
    : STORES;

  if (STORE_FILTER.length) {
    console.log(`  SS_P3_STORES="${STORE_FILTER.join(',')}" -- NARROWED RUN over ${stores.length} `
      + `of ${STORES.length} stores. These figures are NOT the published five-store matrix.`);
  }

  for (const [slug, theme] of stores) {
    for (const locale of LOCALES) {
      for (const st of STATES) {
        const ctx = await browser.newContext({
          viewport: { width: 1440, height: 900 },
          colorScheme: st.os,
        });
        const page = await ctx.newPage();

        // One visit to learn the per-store storage key, then set the stored preference the way
        // the control does. The key is store-scoped on purpose: one store's choice must not
        // reach another's.
        await page.goto(`${B}/${slug}/home`, { waitUntil: 'domcontentloaded' }).catch(() => {});
        const key = await page.evaluate(
          () => document.documentElement.getAttribute('data-ss-appearance-key')).catch(() => null);

        if (key) {
          await page.evaluate(([k, v]) => {
            try { v === null ? localStorage.removeItem(k) : localStorage.setItem(k, v); } catch (e) {}
          }, [key, st.stored]).catch(() => {});
        }

        await page.goto(`${B}/change-language-store/${locale}`, { waitUntil: 'domcontentloaded' })
          .catch(() => {});

        /* `P03-A-03`: the two surfaces this sweep did not reach, product detail discovered. */
        const productRoute = await discoverProductRoute(page, B, slug);

        if (!productRoute) {
          noProductRoute.push(`${theme}/${locale}/${st.name}`);
        }

        const routes = ROUTES.concat(productRoute ? [productRoute] : [], [CHECKOUT_ROUTE]);

        for (const route of routes) {
          const res = await page.goto(`${B}/${slug}${route}`, { waitUntil: 'load', timeout: 30000 })
            .catch(() => null);

          if (!res || res.status() >= 400) {
            failedLoads++;
            console.log(`  !! ${theme}/${locale}/${st.name}${route}: `
              + (res ? `HTTP ${res.status()}` : 'navigation failed'));
            continue;
          }
          loads++;

          // Let the runtime Tailwind build and late images settle.
          await page.waitForTimeout(600);

          // READ THE APPEARANCE BACK. A sweep of a state that never applied proves nothing.
          const applied = await page.evaluate(() => ({
            attr: document.documentElement.getAttribute('data-ss-theme'),
            lang: document.documentElement.getAttribute('lang'),
            dir:  document.documentElement.getAttribute('dir'),
            bg:   getComputedStyle(document.body).backgroundColor,
          }));

          if (applied.attr !== st.expect) {
            mismatched.push(`${theme}/${locale}/${st.name}${route}: asked for `
              + `${st.expect}, page says ${applied.attr}`);
          }
          if (locale === 'ar' && applied.dir !== 'rtl') {
            mismatched.push(`${theme}/${locale}${route}: Arabic page is dir=${applied.dir}`);
          }

          await page.addScriptTag({ content: AXE });
          const out = await page.evaluate(async (rules) => {
            const opts = rules
              ? { runOnly: rules }
              : { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } };
            opts.resultTypes = ['violations'];
            const r = await window.axe.run(document, opts);
            return r.violations.map((v) => ({
              id: v.id, impact: v.impact, n: v.nodes.length,
              nodes: v.nodes.slice(0, 4).map((n) => ({
                target: n.target.join(' ').slice(0, 110),
                html: n.html.slice(0, 110).replace(/\s+/g, ' '),
                data: n.any && n.any[0] ? n.any[0].data : null,
              })),
            }));
          }, ONLY_RULE).catch((e) => [{ id: 'AXE_FAILED', impact: String(e).slice(0, 80), n: 0, nodes: [] }]);

          for (const v of out) {
            tally[v.id] = tally[v.id] || { nodes: 0, rows: 0, impact: v.impact, where: new Set() };
            tally[v.id].nodes += v.n;
            tally[v.id].rows  += 1;
            tally[v.id].where.add(`${theme}/${locale}/${st.name}`);

            /* THE ROUTE BELONGS IN THE TALLY. Without it the summary says which THEME a violation
               is on and never which PAGE, so it cannot answer the question `P03-A-03` asks: are
               these findings on the two surfaces nobody was scanning? Measured answer, 2026-12-01:
               all of them were. A product-detail route is keyed by its shape rather than its slug,
               because the slug is discovered per store and would otherwise split one finding
               across as many buckets as there are fixture products. */
            const routeKey = route.startsWith('/product/') ? '/product/{slug}' : route;
            routeTally[v.id] = routeTally[v.id] || {};
            routeTally[v.id][routeKey] = (routeTally[v.id][routeKey] || 0) + v.n;
            if (DETAIL) {
              for (const n of v.nodes) {
                detail.push(`    ${v.id} ${theme}/${locale}/${st.name}${route}  ${n.html}`
                  + (n.data ? `  [${n.data.contrastRatio}:1 ${n.data.fgColor} on ${n.data.bgColor}]` : ''));
              }
            }
          }
        }
        await ctx.close();
      }
    }
  }
  await browser.close();

  const combos = stores.length * LOCALES.length * STATES.length;
  console.log(`\n  ${loads} page load(s) over ${combos} store/locale/appearance combinations`
    + `${failedLoads ? `, ${failedLoads} FAILED TO LOAD` : ''}`);
  console.log(`  ${stores.length} stores x ${LOCALES.length} locales x ${STATES.length} appearance `
    + `states x ${ROUTES.length} fixed routes + /product/{discovered} + ${CHECKOUT_ROUTE}`);
  console.log(`  base: ${B}`);

  /* PRINTED EVEN WHEN EMPTY. A product row that was skipped for want of a catalogue is not a
     clean pass, and its absence from a findings table must not read as one. */
  if (noProductRoute.length) {
    console.log(`\n  !! ${noProductRoute.length} combination(s) yielded NO product link from `
      + '/home, so product detail was NOT scanned for them (not a pass, a gap in this run):');
    noProductRoute.slice(0, 12).forEach((m) => console.log(`     ${m}`));
  } else {
    console.log('  every combination yielded a product detail route to scan');
  }

  if (mismatched.length) {
    console.log(`\n  !! ${mismatched.length} load(s) did not render the appearance or direction `
      + 'asked for. Every number below is about the WRONG state and must not be reported as a pass:');
    mismatched.slice(0, 12).forEach((m) => console.log(`     ${m}`));
  } else {
    console.log('  every load rendered the appearance and text direction it was asked for');
  }

  console.log(`\n  AXE-CORE${ONLY_RULE ? `, rules ${ONLY_RULE.join(',')}` : ', tags wcag2a/wcag2aa/wcag21a/wcag21aa'}`);
  /* A RULE THAT FIRED NOWHERE MUST BE PRINTED AS ZERO, not omitted. `tally` is keyed by the rules
     that produced a violation, so a named rule with no findings simply vanishes from the table --
     and an absent row reads identically whether the rule is clean or was never run. */
  if (ONLY_RULE) {
    const silent = ONLY_RULE.filter((r) => !tally[r]);
    console.log(`    asked for ${ONLY_RULE.length} rule(s); ${ONLY_RULE.length - silent.length} `
      + `produced findings, ${silent.length} clean`
      + (silent.length ? `: ${silent.join(' ')}` : ''));
  }
  const ids = Object.keys(tally);
  if (!ids.length) {
    console.log('    no violations of the rules axe can automate.');
  } else {
    console.log(`    ${'rule (impact)'.padEnd(34)} ${'rows'.padStart(5)} ${'nodes'.padStart(6)}  where`);
    for (const id of ids.sort((a, b) => tally[b].nodes - tally[a].nodes)) {
      const t = tally[id];
      console.log(`    ${(id + ' (' + t.impact + ')').padEnd(34)} ${String(t.rows).padStart(5)} `
        + `${String(t.nodes).padStart(6)}  ${[...t.where].slice(0, 4).join(' ')}`
        + (t.where.size > 4 ? ` +${t.where.size - 4}` : ''));
    }
  }
  if (DETAIL && detail.length) {
    console.log('\n  nodes:');
    detail.slice(0, 60).forEach((d) => console.log(d));
  }

  /* BY ROUTE, so a reader can tell a pre-existing finding from one on a newly scanned surface. */
  if (Object.keys(routeTally).length) {
    console.log('\n  BY ROUTE -- nodes per rule per page');
    for (const id of Object.keys(routeTally).sort()) {
      const byRoute = routeTally[id];
      const parts = Object.keys(byRoute).sort().map((r) => `${r}=${byRoute[r]}`);
      console.log(`    ${id.padEnd(20)} ${parts.join('  ')}`);
    }
  }

  console.log('\n  ZERO VIOLATIONS IS NOT AN ACCESSIBILITY PASS: axe automates roughly a third of');
  console.log('  WCAG. Keyboard order, focus management, whether alt text is meaningful and');
  console.log('  whether a label describes its control all still need a person.');

  // A sweep that could not load its pages, or rendered the wrong state, is not evidence.
  process.exit(failedLoads || mismatched.length || ids.length ? 1 : 0);
})();
