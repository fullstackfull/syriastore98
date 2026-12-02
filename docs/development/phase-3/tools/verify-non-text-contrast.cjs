/**
 * PHASE 03 `P03-A-03` — WCAG 1.4.11 NON-TEXT CONTRAST ON THE PRODUCT PAGE'S STATE INDICATORS.
 * =================================================================================================
 *
 *   NODE_PATH=/opt/node-tools/node_modules SS_P3_PORT=<port> \
 *     node docs/development/phase-3/tools/verify-non-text-contrast.cjs [--detail]
 *
 * Knobs: `SS_SF_BASE` or `SS_P3_PORT` (the port is a knob because parallel worktrees share a host
 * and a lane once measured another checkout's dev server), `SS_P3_STORES` to narrow the run (a
 * narrowed run prints that it is one), `SS_SETTLE_MS` (see 4 below).
 *
 * WHY A SEPARATE INSTRUMENT. axe-core's `color-contrast` rule measures TEXT against its background
 * and nothing else, so no axe run — including the 232-load five-store sweep that reported **0**
 * nodes — has ever looked at a border. WCAG 2.1 SC 1.4.11 puts a **3:1** floor on the visual
 * information required to identify a component's STATE, and this page identifies two states with a
 * brand-coloured border. `PHASE-03-BLOCKED-DISPOSITIONS.md` recorded one of them as *"nothing here
 * has measured it either"*. This tool measures both; see `INDICATORS` below for the set and for why
 * it is a set rather than a selector.
 *
 * WHAT IT READS, AND WHY EACH PART IS NECESSARY.
 *
 *   1. THE RENDERED BORDER, NOT THE DECLARATION. The themes declare `border-color` WITHOUT
 *      `!important` while the markup carries Tailwind's `border-transparent` on the same element.
 *      The runtime Tailwind JIT injects its utilities AFTER the theme stylesheet, so at equal
 *      specificity the LAST declaration wins on source order — the exact reason the `color`
 *      declaration beside the tab strip's border keeps `!important`. Whether a border renders as
 *      the brand colour or as `transparent` is a browser question, not a source question, and
 *      reading the source would answer it wrongly. (Measured: the theme wins, on all 64 rows.)
 *
 *   2. THE BACKDROP BEHIND THE BORDER, resolved by walking ancestors until a non-transparent
 *      background is found. A border drawn on a card has the card's colour behind it, not the
 *      page's, and the two differ in dark mode.
 *
 *   3. THE INACTIVE SIBLING'S BORDER. 1.4.11 is about the information that DISTINGUISHES the state,
 *      so the honest comparison is also against what an inactive element shows. Measured:
 *      `rgba(0, 0, 0, 0)` for both indicators, which is what puts the border in scope at all — if
 *      both were coloured the state would be conveyed some other way, and if both were transparent
 *      there would be no indicator at all, a different and worse finding than a weak one.
 *
 *   4. A SETTLE DELAY, because this is the artefact that produced three different figures for the
 *      focus-ring instrument on 2026-12-01 (144 → 152 → 104). stylique declares
 *      `transition: all 0.5s` and techzonix `transition: border-color 0.3s`, so a computed style
 *      read in the same tick as the load is the START of a transition. `SS_SETTLE_MS` defaults
 *      to 900.
 *
 * PREMISES, asserted rather than assumed — a run that fails any of them is not evidence:
 *   - a product route was DISCOVERED from the store's own `/home` (the catalogue decides which
 *     product, and the sibling axe harness discovers it the same way so the two measure one page);
 *   - `data-ss-theme` reports the appearance that was asked for — which for the two `auto` states
 *     is the literal string `auto`, BY DESIGN, since `prefers-color-scheme` resolves it in CSS and
 *     the attribute cannot report it;
 *   - and therefore the appearance that actually RENDERED is derived from the body background's
 *     luminance and checked against the arm the row claims. That is the only way an `auto` row
 *     proves it drove the OS arm it says it did;
 *   - the stylesheets parsed to a non-zero rule count (with a wrong document root every sheet
 *     returns 200 as `text/html`, parses to zero rules, and a completely unstyled page reports no
 *     contrast failures);
 *   - no `.phpdebugbar` root is present, i.e. `APP_DEBUG` is off — with the bar on, a contrast
 *     harness measures `span.phpdebugbar-badge` at 3.89:1 and the phantom count varies by surface.
 *
 * AN ABSENT SELECTOR IS NOT A PASS AND NOT A PREMISE FAILURE. It is counted and printed under its
 * own heading. The gallery thumbnail's active class is applied by Swiper at runtime and a
 * single-image product has no thumbnail strip at all, so an absent selector is a fact about the
 * page — but a selector that matches nothing is also exactly how a sweep reports a clean page it
 * never looked at (the vacuous-loop failure `P03-C-04` carries), so it must never be silent.
 */
const { chromium } = require('playwright');

const B = process.env.SS_SF_BASE || `http://127.0.0.1:${process.env.SS_P3_PORT || '8899'}`;
const SETTLE = Number(process.env.SS_SETTLE_MS || 900);
const DETAIL = process.argv.includes('--detail');
const FLOOR = 3.0;

/**
 * THE NON-TEXT STATE INDICATORS THIS TOOL MEASURES, DECLARED AS DATA.
 *
 * It began as one selector, and the `P03-A-03` evidence then had to NAME a second one as "not
 * measured by this instrument" -- which is the shape of the defect this component already
 * produced: a repair that stopped at the edge of its measurement. So the set is a list, and adding
 * a brand-coloured state indicator to a theme means adding a row here.
 *
 *   tab-strip      `.tab-button.active` -- the product tab strip's 2px bottom border. Measured and
 *                  repaired 2026-12-02 (8 of 32 rows failed on stylique at 2.64:1).
 *   gallery-thumb  `.thumbnail-slider .swiper-slide-thumb-active .thumb-image` -- the 1px border
 *                  marking WHICH gallery image is showing. **1.4.11 sets no minimum thickness**, so
 *                  1px is in scope. Its active class is applied by **Swiper at runtime** and a
 *                  single-image product has no thumbnail strip at all, so a row reporting it absent
 *                  is a fact about the page rather than a defect -- counted under `absent`, never
 *                  as a pass.
 *
 * `side` is the border edge that carries the colour: the tab strip underlines (`bottom`), the
 * thumbnail is boxed (`top`, and all four edges are the same declaration).
 */
const INDICATORS = [
  {
    name: 'tab-strip',
    active: '.tab-button.active',
    inactive: '.tab-button:not(.active)',
    side: 'bottom',
  },
  {
    name: 'gallery-thumb',
    active: '.thumbnail-slider .swiper-slide-thumb-active .thumb-image',
    inactive: '.thumbnail-slider .swiper-slide:not(.swiper-slide-thumb-active) .thumb-image',
    side: 'top',
  },
];

const STORES = [
  ['damascus-textiles',    'stylique'],
  ['aleppo-soap',          'stylique-2'],
  ['p3fixt-homs-tech',     'techzonix'],
  ['p3fixt-latakia-green', 'greentic'],
];
const FILTER = (process.env.SS_P3_STORES || '').split(',').map(s => s.trim()).filter(Boolean);
const LOCALES = ['en', 'ar'];
const STATES = [
  { name: 'light',      stored: 'light', os: 'light', expect: 'light' },
  { name: 'dark',       stored: 'dark',  os: 'light', expect: 'dark'  },
  { name: 'auto/os-lt', stored: null,    os: 'light', expect: 'auto'  },
  { name: 'auto/os-dk', stored: null,    os: 'dark',  expect: 'auto'  },
];

/* --- WCAG arithmetic, the same formula the sibling instruments use ------------------------- */
function parseRgb(s) {
  const m = String(s).match(/rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,/\s]+([\d.]+))?/i);
  if (!m) return null;
  return { r: +m[1], g: +m[2], b: +m[3], a: m[4] === undefined ? 1 : +m[4] };
}
function lum({ r, g, b }) {
  const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
  return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
}
function ratio(a, b) {
  const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
  return (x + 0.05) / (y + 0.05);
}
function over(fg, bg) {   // composite a translucent colour onto an opaque one
  const a = fg.a;
  return { r: fg.r * a + bg.r * (1 - a), g: fg.g * a + bg.g * (1 - a), b: fg.b * a + bg.b * (1 - a), a: 1 };
}

(async () => {
  const browser = await chromium.launch();
  const rows = [];
  const premiseFailures = [];
  const absent = [];
  let loads = 0;

  const stores = FILTER.length ? STORES.filter(([s]) => FILTER.includes(s)) : STORES;

  if (FILTER.length) {
    console.log(`  SS_P3_STORES="${FILTER.join(',')}" -- NARROWED RUN over ${stores.length} of `
      + `${STORES.length} stores. Not the published figure.`);
  }
  console.log(`  base ${B}   settle ${SETTLE}ms   floor ${FLOOR}:1 (WCAG 1.4.11)\n`);

  for (const [slug, theme] of stores) {
    for (const locale of LOCALES) {
      for (const st of STATES) {
        const ctx = await browser.newContext({
          viewport: { width: 1440, height: 900 }, colorScheme: st.os,
        });
        const page = await ctx.newPage();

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

        /* DISCOVER THE PRODUCT ROUTE THE WAY `verify-a11y-matrix.cjs` DOES, deliberately: the
         * catalogue decides which product, and the two instruments must agree on the surface or
         * their figures are about different pages. `/home` carries the product links; a first
         * draft read `/product-list` with a stricter selector and found none on any of 8 rows,
         * which is a premise failure of the TOOL and is why this reuses the sibling's form. */
        const href = await (async () => {
          const res = await page.goto(`${B}/${slug}/home`, { waitUntil: 'domcontentloaded' })
            .catch(() => null);
          if (!res || res.status() >= 400) return null;
          const h = await page.evaluate(() => {
            const a = document.querySelector('a[href*="/product/"]');
            return a ? a.getAttribute('href') : null;
          }).catch(() => null);
          const m = String(h).match(/\/product\/([^/?#]+)/);
          return m ? `/${slug}/product/${m[1]}` : null;
        })();

        if (!href) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: no product route discovered`);
          await ctx.close();
          continue;
        }

        const url = `${B}${href}`;
        await page.goto(url, { waitUntil: 'load' }).catch(() => {});
        loads++;

        await page.waitForTimeout(SETTLE);

        const probe = await page.evaluate((inds) => {
          const out = {
            theme: document.documentElement.getAttribute('data-ss-theme'),
            dir: document.documentElement.getAttribute('dir'),
            debugbars: document.querySelectorAll('.phpdebugbar').length,
            bodyBackground: getComputedStyle(document.body).backgroundColor,
            rules: 0,
          };
          for (const sh of Array.from(document.styleSheets)) {
            try { out.rules += (sh.cssRules || []).length; } catch (e) { /* cross-origin */ }
          }

          const backdrop = (el) => {
            let n = el;
            while (n) {
              const bg = getComputedStyle(n).backgroundColor;
              const m = String(bg).match(/rgba?\([^)]*\)/);
              if (m) {
                const a = bg.match(/,\s*([\d.]+)\s*\)$/);
                if (!a || Number(a[1]) > 0.999) return bg;
              }
              n = n.parentElement;
            }
            return 'rgb(255, 255, 255)';
          };

          const cap = (w) => w.charAt(0).toUpperCase() + w.slice(1);

          const read = (el, side) => {
            const cs = getComputedStyle(el);
            const S = cap(side);
            return {
              borderColor: cs['border' + S + 'Color'],
              borderWidth: cs['border' + S + 'Width'],
              borderStyle: cs['border' + S + 'Style'],
              backdrop: backdrop(el.parentElement || el),
            };
          };

          out.indicators = {};

          for (const ind of inds) {
            const active = document.querySelector(ind.active);
            const inactive = document.querySelector(ind.inactive);

            out.indicators[ind.name] = {
              present: active !== null,
              active: active ? read(active, ind.side) : null,
              inactive: inactive ? read(inactive, ind.side) : null,
            };
          }

          return out;
        }, INDICATORS).catch(e => ({ error: String(e) }));

        /* THE `auto` PREMISE IS NOT "data-ss-theme SAYS light/dark", AND A FIRST DRAFT GOT IT
         * WRONG AND CALLED FOUR GOOD ROWS PREMISE FAILURES. On `auto` the attribute stays the
         * literal string `auto` BY DESIGN -- the appearance is then resolved by
         * `prefers-color-scheme` in CSS, so the attribute cannot report it. So the attribute is
         * checked against what was asked for (`st.expect`, which is `auto` for those two), and
         * the appearance that was actually RENDERED is derived from the measured backdrop's
         * luminance and asserted separately below. That is the only way an `auto` row proves it
         * drove the OS arm it claims. */
        if (probe.error) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: probe threw ${probe.error}`);
        } else if (probe.theme !== st.expect) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: data-ss-theme=${probe.theme}, asked ${st.expect}`);
        } else if (probe.rules === 0) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: 0 CSS rules parsed -- unstyled page`);
        } else if (probe.debugbars > 0) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: ${probe.debugbars} .phpdebugbar root(s) -- APP_DEBUG is ON`);
        } else {
          /* WHICH APPEARANCE REALLY RENDERED, derived from the page's own body surface rather than
             believed, and asserted ONCE per cell rather than per indicator -- an indicator that is
             absent must not take the appearance premise down with it. */
          const bodyBg = parseRgb(probe.bodyBackground);
          const rendered = bodyBg && lum(bodyBg) > 0.4 ? 'light' : 'dark';
          const wanted = st.stored === 'dark' || (st.stored === null && st.os === 'dark')
            ? 'dark' : 'light';

          if (rendered !== wanted) {
            premiseFailures.push(`${slug} ${locale} ${st.name}: body background `
              + `${probe.bodyBackground} is a ${rendered} surface, but this row is the ${wanted} `
              + `arm -- the appearance did not apply, so every ratio in this cell is of the wrong page`);
          }

          for (const ind of INDICATORS) {
            const got = probe.indicators[ind.name];

            /* AN ABSENT INDICATOR IS RECORDED, NOT SKIPPED. A selector that matches nothing is the
               way a non-text-contrast sweep reports a clean page it never looked at -- the same
               vacuous-loop failure `P03-C-04` carries. It is counted separately from a pass. */
            if (!got || !got.present) {
              absent.push(`${slug}/${locale}/${st.name}: ${ind.name} (${ind.active})`);
              continue;
            }

            const bc = parseRgb(got.active.borderColor);
            const bg = parseRgb(got.active.backdrop);
            const transparent = !bc || bc.a < 0.01;
            const r = transparent ? null : ratio(over(bc, bg), bg);

            rows.push({
              slug, theme, locale, state: st.name, dir: probe.dir, url, rendered,
              indicator: ind.name,
              borderColor: got.active.borderColor,
              borderWidth: got.active.borderWidth,
              borderStyle: got.active.borderStyle,
              backdrop: got.active.backdrop,
              inactiveBorder: got.inactive ? got.inactive.borderColor : '(none)',
              transparent,
              ratio: r,
              pass: transparent ? null : r >= FLOOR,
            });
          }
        }

        await ctx.close();
      }
    }
  }

  await browser.close();

  /* --- report ---------------------------------------------------------------------------- */
  console.log(`  ${loads} product page load(s), ${rows.length} measured row(s), `
    + `${premiseFailures.length} premise failure(s)\n`);

  if (premiseFailures.length) {
    console.log('PREMISE FAILURES — these rows are NOT evidence:');
    premiseFailures.forEach(f => console.log(`  ${f}`));
    console.log('');
  }

  const pad = (s, n) => String(s === null ? '-' : s).padEnd(n);
  if (absent.length) {
    console.log(`ABSENT -- selector matched nothing (${absent.length}); counted separately from a`);
    console.log('pass, because a selector that matches nothing is how a sweep reports a clean page');
    console.log('it never looked at:');
    const byInd = {};
    absent.forEach((a) => { const k = a.split(': ')[1]; byInd[k] = (byInd[k] || 0) + 1; });
    Object.entries(byInd).forEach(([k, n]) => console.log(`  ${n} x ${k}`));
    console.log('');
  }

  console.log(pad('store', 22) + pad('theme', 11) + pad('loc', 4) + pad('state', 11)
    + pad('indicator', 15) + pad('rendered', 9) + pad('border', 22) + pad('w', 5)
    + pad('backdrop', 20) + pad('ratio', 8) + 'verdict');
  console.log('-'.repeat(140));

  let fails = 0, invisible = 0;

  for (const r of rows) {
    let verdict;
    if (r.transparent) { verdict = 'NO INDICATOR'; invisible++; }
    else if (r.pass) { verdict = 'pass'; }
    else { verdict = 'FAIL < 3:1'; fails++; }

    console.log(pad(r.slug, 22) + pad(r.theme, 11) + pad(r.locale, 4) + pad(r.state, 11)
      + pad(r.indicator, 15) + pad(r.rendered, 9) + pad(r.borderColor, 22)
      + pad(r.borderWidth, 5) + pad(r.backdrop, 20)
      + pad(r.ratio === null ? '-' : r.ratio.toFixed(2), 8) + verdict);
  }

  console.log('');
  console.log(`  rows measured ........ ${rows.length}`);
  console.log(`  below ${FLOOR}:1 ............ ${fails}`);
  console.log(`  transparent border ... ${invisible}  (declared, but painted as transparent)`);
  console.log(`  selector absent ...... ${absent.length}  (NOT a pass)`);
  console.log(`  premise failures ..... ${premiseFailures.length}`);
  console.log('');

  for (const ind of INDICATORS) {
    const mine = rows.filter((r) => r.indicator === ind.name);
    const bad = mine.filter((r) => r.pass === false).length;
    console.log(`  ${pad(ind.name, 16)} ${pad(mine.length + ' row(s)', 12)} ${bad} below ${FLOOR}:1`);
  }

  if (DETAIL && rows.length) {
    console.log('\nDETAIL — the inactive tab\'s border, for comparison (1.4.11 is about the');
    console.log('information that DISTINGUISHES the state):');
    for (const r of rows) {
      console.log(`  ${pad(r.slug, 22)}${pad(r.state, 11)}active=${pad(r.borderColor, 24)}`
        + `inactive=${r.inactiveBorder}   tabs=${r.tabs}`);
    }
  }

  /* `absent` does NOT fail the run: the gallery thumbnail's active class is applied by Swiper at
     runtime and a product with one image has no thumbnail strip at all, so an absent selector is a
     fact about the page rather than a defect. It is printed, counted and excluded from the pass
     count, which is the honest treatment -- silence would make it look measured. */
  process.exit(premiseFailures.length || fails || invisible ? 1 : 0);
})();
