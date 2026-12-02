/**
 * PHASE 03 `P03-A-03` — WCAG 1.4.11 NON-TEXT CONTRAST ON THE PRODUCT TAB STRIP'S STATE INDICATOR.
 * =================================================================================================
 *
 *   NODE_PATH=/opt/node-tools/node_modules SS_AXE_PATH=<unused here> SS_P3_PORT=<port> \
 *     node docs/development/phase-3/tools/verify-non-text-contrast.cjs [--detail]
 *
 * WHY A SEPARATE INSTRUMENT. axe-core's `color-contrast` rule measures TEXT against its background
 * and nothing else. The active product tab is identified by two things: its ink, which that rule
 * does measure (and which was fixed on all three themes on 2026-12-01), and a **2px bottom
 * border**, which no rule in axe measures and which `PHASE-03-BLOCKED-DISPOSITIONS.md` recorded as
 * *"nothing here has measured it either"*. WCAG 2.1 SC 1.4.11 puts a **3:1** floor on the visual
 * information required to identify a component's state, so the border is in scope and was
 * unmeasured. This tool measures it.
 *
 * WHAT IT READS, AND WHY EACH PART IS NECESSARY.
 *
 *   1. THE RENDERED BORDER, NOT THE DECLARATION. All three themes declare
 *      `.tab-button.active { border-color: var(--primary-color) }` WITHOUT `!important`, while the
 *      shared markup (`resources/views/front_end/theme_common_table.blade.php`) carries Tailwind's
 *      `border-transparent` on the same element. The runtime Tailwind JIT injects its utilities
 *      AFTER the theme stylesheet, so at equal specificity the LAST declaration wins on source
 *      order -- which is the exact reason the `color` declaration beside it keeps `!important`.
 *      Whether the border renders as the brand colour or as `transparent` is therefore a browser
 *      question, not a source question, and reading the source would answer it wrongly.
 *
 *   2. THE BACKDROP BEHIND THE BORDER, resolved by walking ancestors until a non-transparent
 *      background is found. A border drawn on a card has the card's colour behind it, not the
 *      page's, and the two differ in dark mode.
 *
 *   3. THE ADJACENT TAB'S BORDER. 1.4.11 is about the information that DISTINGUISHES the state, so
 *      the honest comparison for a state indicator is also against what an INACTIVE tab shows. If
 *      both are transparent there is no indicator at all, which is a different and worse finding
 *      than a weak one.
 *
 *   4. A SETTLE DELAY, because this is the artefact that produced three different figures for the
 *      focus-ring instrument on 2026-12-01. stylique declares `transition: all 0.5s` and techzonix
 *      `transition: border-color 0.3s`, so a computed style read in the same tick as the load is
 *      the START of a transition and reads as the initial value. `SS_SETTLE_MS` defaults to 900.
 *
 * PREMISES, asserted rather than assumed -- a run that fails any of them is not evidence:
 *   - the appearance asked for is the appearance `data-ss-theme` reports;
 *   - the theme's stylesheets parsed to a non-zero rule count (a wrong document root serves every
 *     sheet as text/html, 200, zero rules, and an unstyled page reports no failures);
 *   - `.tab-button.active` exists on the page;
 *   - no `.phpdebugbar` root is present (`APP_DEBUG` must be off).
 */
const { chromium } = require('playwright');

const B = process.env.SS_SF_BASE || `http://127.0.0.1:${process.env.SS_P3_PORT || '8899'}`;
const SETTLE = Number(process.env.SS_SETTLE_MS || 900);
const DETAIL = process.argv.includes('--detail');
const FLOOR = 3.0;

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

        const probe = await page.evaluate(() => {
          const out = {
            theme: document.documentElement.getAttribute('data-ss-theme'),
            dir: document.documentElement.getAttribute('dir'),
            debugbars: document.querySelectorAll('.phpdebugbar').length,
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

          const read = (el) => {
            const cs = getComputedStyle(el);
            return {
              text: (el.textContent || '').trim().slice(0, 28),
              borderColor: cs.borderBottomColor,
              borderWidth: cs.borderBottomWidth,
              borderStyle: cs.borderBottomStyle,
              ink: cs.color,
              backdrop: backdrop(el.parentElement || el),
            };
          };

          const active = document.querySelector('.tab-button.active');
          const inactive = Array.from(document.querySelectorAll('.tab-button'))
            .find(e => !e.classList.contains('active'));

          out.active = active ? read(active) : null;
          out.inactive = inactive ? read(inactive) : null;
          out.tabCount = document.querySelectorAll('.tab-button').length;
          return out;
        }).catch(e => ({ error: String(e) }));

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
        } else if (!probe.active) {
          premiseFailures.push(`${slug} ${locale} ${st.name}: no .tab-button.active on ${url}`);
        } else {
          const bc = parseRgb(probe.active.borderColor);
          const bg = parseRgb(probe.active.backdrop);
          const transparent = !bc || bc.a < 0.01;
          const r = transparent ? null : ratio(over(bc, bg), bg);

          /* WHICH APPEARANCE REALLY RENDERED, derived from the surface rather than believed. */
          const rendered = bg && lum(bg) > 0.4 ? 'light' : 'dark';
          const wanted = st.os === 'dark' && st.stored === null ? 'dark'
            : st.stored === 'dark' ? 'dark' : 'light';

          if (rendered !== wanted) {
            premiseFailures.push(`${slug} ${locale} ${st.name}: backdrop ${probe.active.backdrop} `
              + `is a ${rendered} surface, but this row is the ${wanted} arm -- the appearance `
              + `did not apply, so the ratio below is of the wrong page`);
          }

          rows.push({
            slug, theme, locale, state: st.name, dir: probe.dir, url, rendered,
            tabs: probe.tabCount,
            borderColor: probe.active.borderColor,
            borderWidth: probe.active.borderWidth,
            borderStyle: probe.active.borderStyle,
            backdrop: probe.active.backdrop,
            inactiveBorder: probe.inactive ? probe.inactive.borderColor : '(none)',
            transparent,
            ratio: r,
            pass: transparent ? null : r >= FLOOR,
          });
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
  console.log(pad('store', 22) + pad('theme', 12) + pad('loc', 4) + pad('state', 11)
    + pad('rendered', 9) + pad('border-bottom', 24) + pad('w', 5) + pad('backdrop', 20)
    + pad('ratio', 8) + 'verdict');
  console.log('-'.repeat(127));

  let fails = 0, invisible = 0;

  for (const r of rows) {
    let verdict;
    if (r.transparent) { verdict = 'NO INDICATOR'; invisible++; }
    else if (r.pass) { verdict = 'pass'; }
    else { verdict = 'FAIL < 3:1'; fails++; }

    console.log(pad(r.slug, 22) + pad(r.theme, 12) + pad(r.locale, 4) + pad(r.state, 11)
      + pad(r.rendered, 9) + pad(r.borderColor, 24) + pad(r.borderWidth, 5) + pad(r.backdrop, 20)
      + pad(r.ratio === null ? '-' : r.ratio.toFixed(2), 8) + verdict);
  }

  console.log('');
  console.log(`  rows measured ........ ${rows.length}`);
  console.log(`  below ${FLOOR}:1 ............ ${fails}`);
  console.log(`  no indicator at all .. ${invisible}  (border-bottom-color is transparent)`);
  console.log(`  premise failures ..... ${premiseFailures.length}`);

  if (DETAIL && rows.length) {
    console.log('\nDETAIL — the inactive tab\'s border, for comparison (1.4.11 is about the');
    console.log('information that DISTINGUISHES the state):');
    for (const r of rows) {
      console.log(`  ${pad(r.slug, 22)}${pad(r.state, 11)}active=${pad(r.borderColor, 24)}`
        + `inactive=${r.inactiveBorder}   tabs=${r.tabs}`);
    }
  }

  process.exit(premiseFailures.length || fails || invisible ? 1 : 0);
})();
