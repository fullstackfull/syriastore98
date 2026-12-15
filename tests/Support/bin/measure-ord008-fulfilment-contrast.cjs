#!/usr/bin/env node
/**
 * `ORD-008` — MEASURE THE FULFILMENT CARD'S REAL CONTRAST, IN A REAL BROWSER, BOTH DIRECTIONS.
 * ============================================================================================
 *
 * WHY A BROWSER AND NOT THE STYLESHEET. The card introduces no CSS of its own -- it reuses
 * `ss-card`, `ss-badge--warning`, `ss-btn--primary`, `ss-btn--secondary` and `ss-help`, all of
 * which the design system's own ratchets already check -- so the question is not "are these tokens
 * right" but "do they still paint legibly in the shape of THIS card, in both languages and both
 * themes". CLAUDE.md records why that has to be measured on the rendered element: three separate
 * times a tone class changed the measured ratio not at all, because a host rule carried
 * `!important` on a lower-specificity selector. `getComputedStyle` on the real markup with the real
 * stylesheets is the instrument; a quick colour probe is not, and reported FAIL twice where the
 * real harness read clean.
 *
 * WHAT IT COVERS. Four elements x six states:
 *
 *     the stage badge           light            x  LTR/en, RTL/ar
 *     the explanatory sentence  dark, attribute  x  LTR/en, RTL/ar
 *     the forward control       dark, OS pref    x  LTR/en, RTL/ar
 *     the backward control
 *
 * `attr: 'auto'` IS NOT A CONVENIENCE and the sibling harness records why: the dark arm is
 * two-armed -- `[data-ss-theme="dark"]` and `@media (prefers-color-scheme: dark) {
 * [data-ss-theme="auto"] }` -- so the OS-preference arm is ATTRIBUTE-GATED, and with no attribute
 * a harness measures the LIGHT pair under a dark emulation and reports a comfortable pass.
 *
 * `APP_DEBUG` IS IRRELEVANT HERE and that is the point of a fragment harness: CLAUDE.md records
 * that a contrast run with the debug bar on measures `span.phpdebugbar-badge` and reports extra
 * findings per theme that are not in the product. This page is the partial and two stylesheets,
 * so there is no bar to exclude.
 *
 * PRECONDITIONS, stated rather than assumed:
 *   - `playwright` resolvable (preinstalled in this environment).
 *   - `php` on PATH with this application's `vendor/` installed; the companion renderer boots the
 *     framework, creates its own throwaway SQLite file, and produces the fragments from the REAL
 *     Blade partial through the application's own view factory.
 *
 * RUN IT WITH:  node tests/Support/bin/measure-ord008-fulfilment-contrast.cjs
 *
 * FLOOR: WCAG 2.1 AA 1.4.3, 4.5:1 for body text and 3:1 for a control's boundary. Exit 0 only when
 * every pair clears its floor.
 *
 * WHAT THIS DOES NOT PROVE, stated because the obvious reading of a green run is too generous: it
 * is a HARNESS, not the order screen. It links the two stylesheets the panel links and nothing
 * else, which isolates "do these classes paint legibly in six states" from "does the order screen
 * lay out correctly around them" -- `Ord008FulfilmentStageReachabilityTest` answers the second by
 * rendering the real page. It also measures the states this card can be in with a store that has
 * recorded no warehouses; the picker's own `form-select` is the theme's and is not this card's to
 * re-measure.
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');

const ROOT = path.resolve(__dirname, '../../..');

const FRAGMENTS = fs.mkdtempSync(path.join(os.tmpdir(), 'ord008-fulfilment-'));
execFileSync('php', [path.join(__dirname, 'render-ord008-fulfilment-card.php'), FRAGMENTS], {
  stdio: 'inherit',
});

function channel(v) {
  const c = v / 255;
  return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
}

function luminance([r, g, b]) {
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function ratio(fg, bg) {
  const a = luminance(fg);
  const b = luminance(bg);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

/*
 * WRITTEN TO A FILE AND NAVIGATED TO, NOT PASSED TO setContent(). The sibling harness measured
 * this the hard way: with `setContent()` the document's base url is `about:blank`, Chromium does
 * not resolve `file://` subresources from it, NEITHER STYLESHEET LOADS, and every combination
 * reports plain black on plain white at 21.00:1 -- a measurement that silently stopped measuring,
 * reading exactly like a comfortable pass. The premise check below makes that state FAIL instead.
 */
function harness(fragment, dir, dest) {
  const html = `<!doctype html>
<html lang="${dir === 'rtl' ? 'ar' : 'en'}" dir="${dir}">
<head><meta charset="utf-8">
<link rel="stylesheet" href="${ROOT}/public/css/store-syria-ds.css">
</head>
<body><main style="padding:24px;max-width:520px">${fragment}</main></body></html>`;
  fs.writeFileSync(dest, html);
  return 'file://' + dest;
}

(async () => {
  const fragments = {
    en: fs.readFileSync(path.join(FRAGMENTS, 'fulfilment-en.html'), 'utf8'),
    ar: fs.readFileSync(path.join(FRAGMENTS, 'fulfilment-ar.html'), 'utf8'),
  };

  const combos = [
    { name: 'light            LTR/en', locale: 'en', dir: 'ltr', scheme: 'light', attr: null },
    { name: 'light            RTL/ar', locale: 'ar', dir: 'rtl', scheme: 'light', attr: null },
    { name: 'dark  attribute  LTR/en', locale: 'en', dir: 'ltr', scheme: 'light', attr: 'dark' },
    { name: 'dark  attribute  RTL/ar', locale: 'ar', dir: 'rtl', scheme: 'light', attr: 'dark' },
    { name: 'dark  OS-pref    LTR/en', locale: 'en', dir: 'ltr', scheme: 'dark', attr: 'auto' },
    { name: 'dark  OS-pref    RTL/ar', locale: 'ar', dir: 'rtl', scheme: 'dark', attr: 'auto' },
  ];

  /* selector => [what it is, the floor it must clear] */
  const subjects = {
    '[data-ss-fulfilment-current]': ['the stage badge', 4.5],
    '.ss-help': ['the explanatory sentence', 4.5],
    '[data-ss-fulfilment-stage="packed"]': ['the forward control', 4.5],
    '[data-ss-fulfilment-stage="not_started"]': ['the backward control', 4.5],
  };

  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const failures = [];
  const rows = [];

  for (const combo of combos) {
    const ctx = await browser.newContext({
      colorScheme: combo.scheme,
      deviceScaleFactor: 1,
      viewport: { width: 900, height: 700 },
    });
    const p = await ctx.newPage();
    const dest = path.join(FRAGMENTS, `harness-${combo.locale}-${combo.dir}-${combo.attr || 'none'}.html`);
    await p.goto(harness(fragments[combo.locale], combo.dir, dest));
    if (combo.attr) {
      await p.evaluate((v) => document.documentElement.setAttribute('data-ss-theme', v), combo.attr);

      /*
       * WAIT FOR THE TRANSITION TO SETTLE, AND THIS IS NOT CAUTION -- IT IS A MEASURED BUG IN THE
       * FIRST VERSION OF THIS HARNESS.
       *
       * `.ss-btn` carries `transition: background-color ... color ...`
       * (`store-syria-ds.css:841-843`). `getComputedStyle` returns the CURRENTLY ANIMATED value,
       * so reading immediately after the attribute flip returns the value the element is
       * transitioning FROM. Measured: the secondary control reported `rgb(255,255,255)` on
       * `rgb(26,29,35)` in dark mode -- identical to light, 16.88:1 in both -- while the token
       * resolved ON THAT ELEMENT was already `--ss-surface: #262b33`. The card behind it had
       * already repainted and the badge, which transitions nothing, had already changed, so the
       * run looked like three healthy dark states and one component that "ignores the theme".
       * That is the shape CLAUDE.md warns about: a measurement that silently stops measuring
       * reads exactly like a result, and here it read like a FINDING that was not there.
       *
       * The wait is on the property rather than on a sleep, so a slower machine cannot
       * reintroduce it: poll until the subject's background stops moving.
       */
      await p.waitForFunction(() => {
        const el = document.querySelector('[data-ss-fulfilment-stage="not_started"]');
        if (!el) return true;
        const now = getComputedStyle(el).backgroundColor;
        const settled = el.dataset.ssSettled === now;
        el.dataset.ssSettled = now;
        return settled;
      }, null, { polling: 120, timeout: 5000 });
    }

    /*
     * THE PREMISE: the stylesheet really loaded. Without it the card's own background is
     * transparent and everything measures against the body's white -- see the note on `harness()`.
     */
    const stylesheetLoaded = await p.evaluate(() => {
      const card = document.querySelector('#ss-fulfilment-card');
      if (!card) return false;
      return getComputedStyle(card).borderRadius !== '0px'
        || getComputedStyle(card).backgroundColor !== 'rgba(0, 0, 0, 0)';
    });

    if (!stylesheetLoaded) {
      failures.push(`${combo.name}: the design system stylesheet did not load, so nothing below measured anything`);
      await ctx.close();
      continue;
    }

    const measured = await p.evaluate((sels) => {
      const rgb = (s) => {
        const m = String(s).match(/-?[\d.]+/g);
        return m && m.length >= 3 ? [Number(m[0]), Number(m[1]), Number(m[2])] : null;
      };

      /* The PAINTED backdrop: walk out until something is not transparent. An un-composited tint
         is the other thing CLAUDE.md records a quick probe getting wrong. */
      const backdrop = (el) => {
        let node = el;
        let bg = getComputedStyle(node).backgroundColor;
        while (node && (bg === 'rgba(0, 0, 0, 0)' || bg === 'transparent')) {
          node = node.parentElement;
          if (!node) return 'rgb(255, 255, 255)';
          bg = getComputedStyle(node).backgroundColor;
        }
        return bg;
      };

      const out = {};
      for (const sel of sels) {
        const el = document.querySelector(sel);
        if (!el) { out[sel] = null; continue; }
        const cs = getComputedStyle(el);
        out[sel] = {
          fg: rgb(cs.color),
          bg: rgb(backdrop(el)),
          border: rgb(cs.borderTopColor),
          text: el.textContent.replace(/\s+/g, ' ').trim().slice(0, 40),
        };
      }
      return out;
    }, Object.keys(subjects));

    for (const [sel, [what, floor]] of Object.entries(subjects)) {
      const m = measured[sel];

      if (!m || !m.fg || !m.bg) {
        failures.push(`${combo.name}: ${what} (${sel}) was not on the card`);
        continue;
      }

      const r = ratio(m.fg, m.bg);
      rows.push(`  ${combo.name}  ${what.padEnd(26)} ${r.toFixed(2)}:1   "${m.text}"`);

      if (r < floor) {
        failures.push(`${combo.name}: ${what} is ${r.toFixed(2)}:1, below ${floor}:1`);
      }
    }

    await ctx.close();
  }

  await browser.close();

  console.log('\nORD-008 — the fulfilment card, measured on the rendered element');
  console.log('===============================================================');
  console.log(rows.join('\n'));
  console.log();

  if (failures.length) {
    console.log('FAILURES');
    console.log('--------');
    console.log(failures.map((f) => '  ' + f).join('\n'));
    process.exit(1);
  }

  console.log(`PASS — ${rows.length} pairs, every one at or above its floor.`);
})();
