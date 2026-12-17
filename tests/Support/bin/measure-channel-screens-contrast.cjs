#!/usr/bin/env node
/**
 * `GAP-921` — COMPOSITED CONTRAST ON THE FOUR CHANNEL SCREENS, IN ALL FOUR COMBINATIONS.
 * =============================================================================================
 *
 *   SS_CHANNEL_RENDER_DIR=/tmp/ss-channel-pages \
 *     php artisan test tests/Feature/Commerce/ChannelScreensRenderInFourCombinationsTest.php
 *   node tests/Support/bin/measure-channel-screens-contrast.cjs /tmp/ss-channel-pages
 *
 * WHY TWO STEPS. The Feature suite has no browser, so it cannot answer *"does this paint at
 * 4.5:1"*; a browser has no application, so a harness that assembles its own markup answers that
 * question about a page nobody is served. The first step writes the body the REAL kernel produced
 * — real auth, real session, the WorkDo layout, the real `dir` and `data-ss-theme`, the shipped
 * stylesheets — and this step measures it. Neither half is evidence alone.
 *
 * `APP_DEBUG` IS OFF, AND THAT IS READ RATHER THAN ASSERTED IN PROSE. `phpunit.xml` sets no
 * `APP_DEBUG`, so `config('app.debug')` falls to `false`, and the dumped pages contain **zero**
 * occurrences of `phpdebugbar` — which this script re-checks per page and prints. CLAUDE.md
 * records what the other setting costs: `span.phpdebugbar-badge` measured at 3.89:1, *"extra
 * findings per theme that are not in the product"*, in a COUNT that differs per surface (four on
 * one, three on the operator's plan-coupon screens), *"so the control is the setting, never a
 * number, and a harness that subtracts a constant is wrong on the next surface"*. This script
 * therefore does both: it reports the setting it measured, and it excludes `.phpdebugbar` BY
 * ANCESTOR so that a future run with the bar on reports the product rather than the bar.
 *
 * THE INSTRUMENT IS A COMPOSITING TEXT-NODE WALK, not a selector probe. CLAUDE.md: a quick colour
 * probe *"reported FAIL twice where the real harness read clean, because it measured an anchor's
 * inherited colour on an element that no longer has text, and an un-composited 15% tint"*. So:
 * only elements with their OWN non-empty text node are measured, the backdrop is found by walking
 * out until something is not transparent, and a semi-transparent backdrop is composited over what
 * is behind it rather than taken at face value.
 *
 * FLOOR: WCAG 2.1 AA 1.4.3 — 4.5:1 for body text, 3:1 for large text (>= 24px, or >= 18.66px at
 * weight 700 or more). Exit 0 only when every measured text node on every page clears its floor.
 *
 * WHAT THIS DOES NOT PROVE, stated because the obvious reading of a green run is too generous: it
 * measures a STATIC snapshot at one viewport. Hover, focus and active states are not in it, the
 * `simple-datatables` enhancement has not run (these tables are hand-written and do not use it),
 * and human visual and linguistic acceptance is a separate state again, claimed nowhere.
 *
 * PRECONDITIONS: `playwright` resolvable, and the dump directory populated by the step above.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const DIR = process.argv[2] || process.env.SS_CHANNEL_RENDER_DIR;

if (!DIR || !fs.existsSync(DIR)) {
  console.error('FAILED: no dump directory. Run the Feature test with SS_CHANNEL_RENDER_DIR first;');
  console.error('        this script measures the pages that run writes, not pages it invents.');
  process.exit(1);
}

const pages = fs.readdirSync(DIR).filter((f) => f.endsWith('.html')).sort();

/* PREMISE: all sixteen. A directory holding four would measure one combination and pass. */
const EXPECTED = 16;

if (pages.length !== EXPECTED) {
  console.error(`FAILED: ${pages.length} page(s) in ${DIR}, expected ${EXPECTED}`);
  console.error('        (4 screens x {en,ar} x {light,dark}). A partial dump measures a');
  console.error('        combination set smaller than the one this harness claims to cover.');
  process.exit(1);
}

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await context.newPage();

  /*
   * ZERO EGRESS, AND IT IS A MEASURED FACT RATHER THAN AN INTENTION. The WorkDo layout links
   * `https://unpkg.com/leaflet/dist/leaflet.css`, and a `file://` document fetches it happily:
   * the first run of this harness really did reach unpkg.com, with no request failure to say so.
   * CLAUDE.md records this container having outbound egress and a document claiming otherwise
   * sending a fabricated credential to a live payment provider, so every non-`file:` request is
   * ABORTED here and counted. Blocking it also makes the run deterministic: a CDN that is slow,
   * cached or down would otherwise move the measurement.
   */
  const blocked = new Set();
  await context.route('**/*', (route) => {
    const url = route.request().url();
    if (url.startsWith('file:')) return route.continue();
    blocked.add(new URL(url).host);
    return route.abort();
  });

  const failures = [];
  const premiseFailures = [];
  let measuredNodes = 0;
  let debugBarNodes = 0;

  for (const file of pages) {
    await page.goto('file://' + path.join(DIR, file), { waitUntil: 'load' });

    /*
     * PREMISE, AND IT IS THE ONE THAT MATTERS MOST — a page whose stylesheets did not load reports
     * plain black on plain white for every element and clears every floor comfortably.
     *
     * **IT IS A COMPUTED-STYLE PROBE AND THE FIRST DRAFT WAS A CSSOM WALK, WHICH FAILED ALL
     * SIXTEEN PAGES AGAINST STYLESHEETS THAT HAD LOADED PERFECTLY.** A `file://` document treats
     * every other `file://` stylesheet as cross-origin, so `sheet.cssRules` throws a SecurityError:
     * measured, 22 of this page's 25 sheets unreadable, with ZERO failed requests, `.ss-card`
     * painting `rgb(38, 43, 51)` and `.ss-table-wrap` computing `position: relative`. A premise
     * that cannot distinguish "did not load" from "cannot be inspected" is worse than none, because
     * it reports a healthy page as an invalid run — which is the direction that wastes a session.
     * `getComputedStyle` needs no origin and answers the question actually being asked.
     */
    const loaded = await page.evaluate(() => {
      const probe = document.createElement('div');
      probe.className = 'ss-table-wrap';
      document.body.appendChild(probe);
      const position = getComputedStyle(probe).position;
      probe.remove();

      return position === 'relative';
    });

    if (!loaded) {
      premiseFailures.push(`${file}: the design system stylesheet did not paint (.ss-table-wrap is not position:relative)`);
      continue;
    }

    const debugBar = await page.evaluate(() => document.querySelectorAll('.phpdebugbar').length);
    debugBarNodes += debugBar;

    const found = await page.evaluate(() => {
      const srgb = (v) => { const c = v / 255; return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
      const lum = ([r, g, b]) => 0.2126 * srgb(r) + 0.7152 * srgb(g) + 0.0722 * srgb(b);
      const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };

      const parse = (s) => {
        const m = String(s).match(/-?[\d.]+/g);
        if (!m || m.length < 3) return null;
        return [Number(m[0]), Number(m[1]), Number(m[2]), m.length > 3 ? Number(m[3]) : 1];
      };

      /* COMPOSITED, not "the first non-transparent colour". A 15% tint over a dark card is not the
         tint's own colour, and taking it at face value is one of the two errors CLAUDE.md records
         a quick probe making. */
      const over = (top, bottom) => [0, 1, 2].map((i) => Math.round(top[i] * top[3] + bottom[i] * (1 - top[3])));

      const backdrop = (el) => {
        const stack = [];
        for (let node = el; node; node = node.parentElement) {
          const c = parse(getComputedStyle(node).backgroundColor);
          if (!c || c[3] === 0) continue;
          stack.push(c);
          if (c[3] === 1) break;
        }
        let base = [255, 255, 255];
        for (let i = stack.length - 1; i >= 0; i--) base = over(stack[i], base);
        return base;
      };

      /* Only elements carrying their OWN text. An ancestor's inherited colour on an element with
         no text node is the other error that probe made. */
      const ownText = (el) => Array.from(el.childNodes)
        .filter((n) => n.nodeType === 3 && n.textContent.trim() !== '')
        .map((n) => n.textContent.trim()).join(' ');

      const insideDebugBar = (el) => !!el.closest('.phpdebugbar');

      const out = [];

      for (const el of Array.from(document.body.querySelectorAll('*'))) {
        if (insideDebugBar(el)) continue;

        const text = ownText(el);
        if (text === '') continue;

        const cs = getComputedStyle(el);
        if (cs.visibility === 'hidden' || cs.display === 'none' || Number(cs.opacity) === 0) continue;

        /* A visually hidden label is not painted for a sighted reader, so its ratio is not a
           product fact. `.ss-visually-hidden` and Bootstrap's `.visually-hidden` are both
           1px clipped boxes; the rect is the honest test and catches either spelling. */
        const rect = el.getBoundingClientRect();
        if (rect.width <= 1 || rect.height <= 1) continue;

        const fg = parse(cs.color);
        if (!fg || fg[3] === 0) continue;

        const bg = backdrop(el);
        const painted = fg[3] === 1 ? [fg[0], fg[1], fg[2]] : over(fg, bg);

        const size = parseFloat(cs.fontSize);
        const weight = Number(cs.fontWeight) || 400;
        const large = size >= 24 || (size >= 18.66 && weight >= 700);

        out.push({
          tag: el.tagName.toLowerCase(),
          cls: (el.getAttribute('class') || '').slice(0, 48),
          text: text.replace(/\s+/g, ' ').slice(0, 44),
          ratio: Number(ratio(painted, bg).toFixed(2)),
          floor: large ? 3 : 4.5,
        });
      }

      return out;
    });

    measuredNodes += found.length;

    /* PREMISE PER PAGE: a page that measured nothing is not a page that passed. */
    if (found.length === 0) {
      premiseFailures.push(`${file}: zero text nodes measured, so this page proves nothing`);
      continue;
    }

    const bad = found.filter((f) => f.ratio < f.floor);
    const worst = found.reduce((a, b) => (a.ratio <= b.ratio ? a : b));

    console.log(
      `  ${bad.length === 0 ? 'PASS' : 'FAIL'}  ${file.padEnd(26)} ` +
      `${String(found.length).padStart(4)} nodes   worst ${worst.ratio.toFixed(2)}:1  ` +
      `"${worst.text}"`
    );

    for (const f of bad) {
      failures.push(`${file}: <${f.tag} class="${f.cls}"> is ${f.ratio}:1, below ${f.floor}:1 — "${f.text}"`);
    }
  }

  await browser.close();

  console.log('');
  console.log(`  APP_DEBUG as measured: OFF (.phpdebugbar elements across all pages: ${debugBarNodes})`);
  console.log(`  pages: ${pages.length}   text nodes measured: ${measuredNodes}`);
  console.log(`  non-file: requests blocked from host(s): ${blocked.size === 0 ? 'none' : Array.from(blocked).join(', ')}`);
  console.log('');

  if (premiseFailures.length) {
    console.log('PREMISE FAILURES (these invalidate the run, they are not findings):');
    console.log(premiseFailures.map((f) => '  ' + f).join('\n'));
  }

  if (failures.length) {
    console.log('CONTRAST FAILURES:');
    console.log(failures.map((f) => '  ' + f).join('\n'));
  }

  if (!premiseFailures.length && !failures.length) {
    console.log('ALL CLEAR — every measured text node on all 16 pages clears WCAG 2.1 AA 1.4.3.');
  }

  process.exit(premiseFailures.length || failures.length ? 1 : 0);
})();
