/**
 * `P2.5-F-03` — EVERY `.ss-card` ON A SCREEN, AND WHETHER ITS CONTENT IS ACTUALLY PADDED.
 * =================================================================================================
 *
 * THE DEFECT THIS MEASURES. `store-syria-ds.css` splits the premium card in two: `.ss-card` is the
 * frame (surface, border, radius, `overflow: hidden`, column flex) and `.ss-card__body` carries the
 * padding, with `.ss-card__body--flush` as the declared zero-padding opt-out. `<x-ss.card>` always
 * emits a body; a hand-written `<div class="ss-card">` does not. So hand-written card content with
 * no body and no padding utility renders FLUSH AGAINST THE BORDER — a heading printed across the
 * rule above it, a `<select>` touching the frame.
 *
 * WHY A BROWSER AND NOT A SOURCE CENSUS. Three of the answers this harness gives cannot be read off
 * the markup, and each of them was wrong in a draft of the source census beside it:
 *
 *   - `.card-body` — Bootstrap's own body, which the vendored theme ships — declares
 *     `padding: var(--bs-card-spacer-y) var(--bs-card-spacer-x)`, and those two custom properties
 *     are declared ON `.card`, not on `:root`. Inside an `.ss-card` with no `.card` ancestor they
 *     resolve to nothing, the declaration is INVALID, and the computed padding is `0px`. A census
 *     reading the class name alone credits a body that is not there.
 *   - the three standalone marketing pages (`unsubscribe`, `membership`,
 *     `communication-preferences`) render their own `<html>` and declare their OWN `.ss-card` rule,
 *     with `padding: 28px 24px`, in `marketing/partials/page-styles.blade.php`. They never load
 *     `store-syria-ds.css`, so the design system's split does not apply to them at all.
 *   - a card whose content is a full-bleed row list (`.ss-sort-item`) or a `.ss-table` carries the
 *     card's own inline inset on its ROWS. Those are the legitimate `--flush` cases, and only the
 *     rendered box tells you the inset is really there.
 *
 * THE OWNING TEST IS `tests/Unit/Ui/CardBodyPaddingCensusTest.php`, and the two halves are
 * deliberately different instruments over the same claim. `CardBodyPaddingCensusTest` holds the
 * SOURCE census at zero in both directions -- every hand-written `.ss-card` in `resources/views/`
 * and `themes/` is either followed by a padded body, declared deliberately flush, or declared as a
 * page that brings its own card rule -- and it proves the detector by driving a fixture carrying
 * all five unsafe shapes and all six safe ones. What it CANNOT do is tell you whether a credited
 * body actually pads anything, which is the whole of the `.card-body` finding above: the class is
 * present, the declaration is invalid, the computed padding is `0px`. This harness answers that
 * half, in a browser, in four configurations. So the test is the ratchet and the harness is the
 * measurement the ratchet's premise rests on; when the census moves, run this.
 *
 * WHAT IS REPORTED PER CARD: the computed padding of the card, whether it holds a
 * `.ss-card__body` element, and the inset of its first visible element child's border box from the
 * card's own border box. An unpadded card reads `padding 0px` with an inset of 1px — the border —
 * which is the signature the operator-register slice measured on `/platform/host-claims`.
 *
 * PREMISES, each fatal and printed rather than assumed: the landed path equals the requested one
 * (an operator or permission refusal is `redirect()->back()` — HTTP 200 on the PREVIOUS screen);
 * `dir` and `data-ss-theme` agree with the pass; `.phpdebugbar` roots are ZERO, because with the
 * bar on a harness measures its badges and the count varies per surface, so the control is
 * `APP_DEBUG=false` + `DEBUGBAR_ENABLED=false` and never subtracting a constant; and at least one
 * `.ss-card` is on the page, so a surface cannot read clean by holding no cards.
 *
 * usage:
 *   node measure-card-body-padding-live.cjs --base http://127.0.0.1:8951 --out <dir> [--shots]
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };
const has = (k) => argv.includes('--' + k);

const REPO = path.resolve(arg('repo', path.join(__dirname, '../../..')));
const BASE = arg('base', 'http://127.0.0.1:8951');
const OUT = arg('out', null);
const STORE = arg('store', '1');
const MERCHANT = 'merchant@example.test';
const OPERATOR = 'operator@example.test';
const PASSWORD = 'password';

/* The screens, each named by the view whose hand-written cards it renders. */
const SURFACES = [
  { path: '/support-queue', as: MERCHANT, view: 'support_queue/index' },
  { path: '/support-team', as: MERCHANT, view: 'support_team/index' },
  { path: '/domain-verification', as: MERCHANT, view: 'domain_verification/index' },
  { path: '/store-markets', as: MERCHANT, view: 'store_markets/index' },
  { path: '/price-lists', as: MERCHANT, view: 'price_lists/index' },
  { path: '/customer-segments', as: MERCHANT, view: 'customer_segments/index' },
  { path: '/marketing/campaigns', as: MERCHANT, view: 'marketing/campaigns/index' },
  { path: '/marketing/loyalty', as: MERCHANT, view: 'marketing/loyalty/index' },
  { path: '/marketing/referrals', as: MERCHANT, view: 'marketing/referrals/index' },
  { path: '/marketing/promotions', as: MERCHANT, view: 'marketing/promotions/index' },
  { path: '/recovery-queue', as: MERCHANT, view: 'recovery_queue/index' },
  { path: '/analytics', as: MERCHANT, view: 'analytics/index' },
  { path: '/analytics/reports', as: MERCHANT, view: 'analytics/custom-reports' },
  /* The route parameter is an ATTRIBUTE id, not an option id, and `show()` refuses a request
     with none: bare `/attribute-option` answers `back()`, i.e. HTTP 200 on the PREVIOUS screen. */
  { path: '/attribute-option/1', as: MERCHANT, view: 'attribute_option/index' },
  { path: '/reports', as: MERCHANT, view: 'reports/index' },
  { path: '/stock-reports', as: MERCHANT, view: 'reports/stock_report' },
  { path: '/platform/operations', as: OPERATOR, view: 'superadmin/platform_operations' },
  { path: '/platform/incidents/1', as: OPERATOR, view: 'superadmin/platform_incidents/show' },
];

const COMBOS = arg('combos', 'light-en,dark-en,light-ar,dark-ar')
  .split(',').map((s) => s.trim()).filter(Boolean)
  .map((name) => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
  });

function setState(theme, dir, lang, email) {
  return execFileSync(
    'php',
    [path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php'), STORE, theme, dir, lang, email],
    {
      env: {
        ...process.env,
        APP_ENV: 'local',
        APP_DEBUG: 'false',
        DEBUGBAR_ENABLED: 'false',
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
        CACHE_STORE: 'file',
      },
      encoding: 'utf8',
    }
  ).trim();
}

/*
 * THE CARD WALK. `.ss-card` elements only, because the component's own cards are the control:
 * they always carry a body and must read as padded in the same run that reports the bare ones.
 */
const CARDS = () => {
  const out = [];
  const px = (v) => Math.round(parseFloat(v) || 0);
  for (const card of document.querySelectorAll('.ss-card')) {
    const cs = getComputedStyle(card);
    const box = card.getBoundingClientRect();
    const body = card.querySelector(':scope > .ss-card__body, :scope > * > .ss-card__body');
    const children = [...card.children].filter((el) => {
      const r = el.getBoundingClientRect();
      return r.width >= 2 && r.height >= 2;
    });
    const first = children[0] || null;
    let inset = null;
    if (first) {
      const f = first.getBoundingClientRect();
      inset = {
        top: Math.round(f.top - box.top),
        start: Math.round(getComputedStyle(document.documentElement).direction === 'rtl'
          ? box.right - f.right
          : f.left - box.left),
      };
    }
    out.push({
      sig: (card.className || '').toString().trim().replace(/\s+/g, '.').slice(0, 70),
      padding: [cs.paddingTop, cs.paddingRight, cs.paddingBottom, cs.paddingLeft].map(px).join(' '),
      hasBody: !!body,
      bodyPadding: body ? [getComputedStyle(body).paddingTop, getComputedStyle(body).paddingLeft].map(px).join(' ') : null,
      firstChild: first ? (first.tagName.toLowerCase() + '.' + (first.className || '').toString().trim().replace(/\s+/g, '.').slice(0, 40)) : null,
      inset,
      text: (card.innerText || '').trim().replace(/\s+/g, ' ').slice(0, 48),
    });
  }
  return {
    cards: out,
    debugBars: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
    dir: document.documentElement.getAttribute('dir'),
    theme: document.documentElement.getAttribute('data-ss-theme'),
  };
};

(async () => {
  if (OUT) fs.mkdirSync(OUT, { recursive: true });

  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const rows = [];
  const premiseFailures = [];
  const offOrigin = new Map();

  for (const combo of COMBOS) {
    for (const who of [MERCHANT, OPERATOR]) {
      if (!SURFACES.some((s) => s.as === who)) continue;
      const written = setState(combo.theme, combo.dir, combo.lang, who);
      console.log(`\n=== ${combo.name} as ${who} ===\n    state: ${written}`);

      const ctx = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        deviceScaleFactor: 2,
      });
      await ctx.route('**/*', (route) => {
        const u = route.request().url();
        if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
        try { const h = new URL(u).origin; offOrigin.set(h, (offOrigin.get(h) || 0) + 1); } catch (e) { /* ignore */ }
        return route.abort();
      });

      const page = await ctx.newPage();
      await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
      await page.fill('input[name="email"]', who);
      await page.fill('input[name="password"]', PASSWORD);
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'load' }).catch(() => null),
        page.click('button[type="submit"]'),
      ]);

      for (const surface of SURFACES.filter((s) => s.as === who)) {
        const res = await page.goto(BASE + surface.path, { waitUntil: 'load' }).catch(() => null);
        await page.waitForTimeout(250);
        const landed = new URL(page.url()).pathname;
        const status = res ? res.status() : 0;
        const probe = await page.evaluate(CARDS);

        const why = [];
        if (landed !== surface.path) why.push(`landed ${landed}, not ${surface.path}`);
        if (status !== 200) why.push(`HTTP ${status}`);
        if (probe.debugBars !== 0) why.push(`${probe.debugBars} debug-bar roots`);
        if (probe.dir !== combo.dir) why.push(`dir=${probe.dir}, expected ${combo.dir}`);
        if (probe.cards.length === 0) why.push('no .ss-card on the page');
        if (why.length) {
          premiseFailures.push(`${combo.name} ${surface.path}: ${why.join('; ')}`);
          console.log(`  !! ${surface.path}  PREMISE: ${why.join('; ')}`);
          continue;
        }

        const flush = probe.cards.filter((c) => !c.hasBody && c.padding === '0 0 0 0');
        console.log(`  ${surface.path}  (${surface.view})  cards=${probe.cards.length}  `
          + `unpadded=${flush.length}`);
        for (const c of probe.cards) {
          const verdict = c.hasBody
            ? `body padding ${c.bodyPadding}`
            : (c.padding === '0 0 0 0' ? 'NO BODY, padding 0' : `padding ${c.padding}`);
          console.log(`      .${c.sig}  ${verdict}  inset=${c.inset ? c.inset.top + '/' + c.inset.start : 'n/a'}`
            + `  first=${c.firstChild}  "${c.text}"`);
          rows.push({ combo: combo.name, path: surface.path, view: surface.view, ...c });
        }

        if (has('shots') && OUT) {
          const name = surface.path.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '');
          await page.screenshot({
            path: path.join(OUT, `${name}-${combo.name}.png`),
            fullPage: false,
          });
        }
      }

      await ctx.close();
    }
  }

  await browser.close();

  if (OUT) fs.writeFileSync(path.join(OUT, 'cards.json'), JSON.stringify(rows, null, 1));

  const unpadded = rows.filter((r) => !r.hasBody && r.padding === '0 0 0 0');
  const byView = new Map();
  for (const r of unpadded) byView.set(r.view, (byView.get(r.view) || 0) + 1);

  console.log('\n================ SUMMARY ================');
  console.log(`cards measured      : ${rows.length} (${COMBOS.length} combinations)`);
  console.log(`unpadded, no body   : ${unpadded.length}`);
  console.log(`per view (one pass) : ${[...byView].map(([v, n]) => `${v}=${n / COMBOS.length}`).join(', ') || 'none'}`);
  if (offOrigin.size) console.log(`off-origin requests blocked: ${[...offOrigin].map(([h, n]) => h + '×' + n).join(', ')}`);
  if (premiseFailures.length) {
    console.log(`\nPREMISE FAILURES (${premiseFailures.length}):`);
    for (const f of premiseFailures) console.log('  - ' + f);
    process.exit(1);
  }
  process.exit(0);
})();
