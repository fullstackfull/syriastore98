/**
 * Accessibility and responsive assertions for the Store Syria pilot screen,
 * run in Chromium 1194 via Playwright against the real Blade-rendered markup
 * and the real public/ stylesheets.
 *
 * These are assertions against a running page, not a description of intent.
 * Each one prints PASS or FAIL and the measured value.
 */
const { chromium } = require('playwright');
const fs = require('fs');

/*
 * THE BROWSER PATH IS RESOLVED, NOT HARDCODED. 2026-12-06, found while wiring this suite into CI.
 *
 * This file launched with `executablePath: process.env.SS_CHROMIUM || '/opt/pw-browsers/chromium'`.
 * That literal is the SESSION CONTAINER's path; on a GitHub runner, where Playwright installs its
 * own browser under `~/.cache/ms-playwright`, it does not exist — and an empty `SS_CHROMIUM` does
 * not help, because `''` is falsy and `||` falls straight back to the missing path. So the suite
 * could not have launched in CI at all, which is the kind of defect only a wired run finds.
 *
 * Resolution order: an explicit `SS_CHROMIUM`, then the container path IF IT IS THERE, then
 * Playwright's own resolution (no `executablePath` at all). The third arm is what makes this
 * portable; the second keeps every existing local invocation behaving exactly as before.
 */
const SS_BROWSER_PATH = (() => {
  if (process.env.SS_CHROMIUM) return process.env.SS_CHROMIUM;
  if (fs.existsSync('/opt/pw-browsers/chromium')) return '/opt/pw-browsers/chromium';
  return null;
})();

const BASE = process.env.SS_PREVIEW_BASE || 'http://127.0.0.1:8099/preview/';
let pass = 0, fail = 0;

function check(ok, label, detail) {
  (ok ? pass++ : fail++);
  console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}${detail !== undefined ? ` — ${detail}` : ''}`);
}

function luminance(rgb) {
  const [r, g, b] = rgb.map(v => {
    const c = v / 255;
    return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
function parseRGB(s) {
  const m = s.match(/rgba?\(([^)]+)\)/);
  return m ? m[1].split(',').slice(0, 3).map(n => parseFloat(n)) : null;
}
function contrast(a, b) {
  const l1 = luminance(a), l2 = luminance(b);
  return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

(async () => {
  const browser = await chromium.launch(SS_BROWSER_PATH ? { executablePath: SS_BROWSER_PATH } : {});
  console.log(`Chromium ${browser.version()} via Playwright`
    + ` (${SS_BROWSER_PATH || "Playwright's own installed browser"})`);

  // ---------------------------------------------------------------- A. keyboard
  console.log('\nA. KEYBOARD TRAVERSAL AND FOCUS INDICATOR  (new-en-full, 1280x900)');
  {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.goto(BASE + 'new-en-full.html');

    /*
     * THE EXPECTED NUMBER OF FOCUS STOPS IS COUNTED IN THE DOM, NOT TYPED HERE. 2026-12-06.
     *
     * This check used to read `stops.length === 13` with a hand-written breakdown beside it
     * ("2 host breadcrumb links + 1 add button + 5 rows x 2 actions"), and the loop below pressed
     * Tab exactly 16 times. Both were calibrated at the Sprint 01 handover and both were stale:
     * the pilot screen gained a keyboard reorder control per row, so there are **23** focusable
     * controls now, the loop SATURATED at 16, and the check reported `16` against an expected `13`.
     * It had been failing ever since -- unnoticed, because this suite was a documented manual run
     * and nothing ran it (`P01-LEDGER-OWN-05` (c)).
     *
     * A literal count is the line-keyed-citation hazard in a different syntax: it is a promise that
     * every future author will remember to bump it, and it fails in the direction that reads as a
     * regression in the screen. Counting the controls in the page instead makes the assertion say
     * what it always meant -- EVERY interactive control is reachable by Tab -- and makes it
     * strictly stronger: a control added without a tab stop now fails, where `=== 13` would have
     * gone on passing for as long as the totals happened to match.
     *
     * The loop bound is derived too, with a margin, so saturation can never masquerade as a count.
     */
    const focusable = await page.evaluate(() => {
      const sel = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]),'
        + ' select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

      // Rendered only: a control with no box cannot be tabbed to, and `<template>` content is a
      // separate fragment that `document.querySelectorAll` does not reach at all -- which matters
      // here because the preview emits the page's own pushed scripts inside an inert template.
      const all = [...document.querySelectorAll(sel)].filter(el => el.getClientRects().length > 0);

      return {
        count: all.length,
        breakdown: {
          links: all.filter(el => el.tagName === 'A').length,
          buttons: all.filter(el => el.tagName === 'BUTTON').length,
          rows: document.querySelectorAll('li[data-id]').length,
        },
      };
    });

    const stops = [];
    for (let i = 0; i < focusable.count + 3; i++) {
      await page.keyboard.press('Tab');
      const info = await page.evaluate(() => {
        const el = document.activeElement;
        if (!el || el === document.body) return null;
        const cs = getComputedStyle(el);
        const r = el.getBoundingClientRect();
        return {
          tag: el.tagName.toLowerCase(),
          cls: (el.className || '').toString().split(' ').filter(c => c.startsWith('ss-')).join(' '),
          label: (el.innerText || el.getAttribute('title') || '').trim().slice(0, 28),
          outlineStyle: cs.outlineStyle,
          outlineWidth: cs.outlineWidth,
          outlineColor: cs.outlineColor,
          matchesFocusVisible: el.matches(':focus-visible'),
          x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height),
          // top/bottom are what the band test needs: two controls beside each other in
          // the page header overlap vertically, and only their boxes show that.
          top: Math.round(r.top), bottom: Math.round(r.bottom),
          bg: cs.backgroundColor,
        };
      });
      if (!info) break;
      if (stops.some(s => s.x === info.x && s.y === info.y && s.tag === info.tag)) break;
      stops.push(info);
    }

    console.log(`  (${stops.length} focus stops reached by Tab)`);
    check(stops.length === focusable.count, 'every interactive control is reachable by Tab',
      `${stops.length} stops / ${focusable.count} focusable controls in the DOM `
      + `(${focusable.breakdown.links} links, ${focusable.breakdown.buttons} buttons, `
      + `${focusable.breakdown.rows} records)`);

    // Split DS-owned controls from the host's page-header chrome (the "Home"
    // and parent-entity breadcrumb links, emitted by layouts/app.blade.php).
    // The chrome is byte-identical before and after this sprint, so its
    // behaviour is reported but not counted against the design system.
    const owned = stops.filter(s => s.cls);
    const chrome = stops.filter(s => !s.cls);

    const ringed = owned.filter(s => s.matchesFocusVisible &&
      s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) >= 2);
    check(ringed.length === owned.length,
      'every DS-owned control shows a >=2px focus ring (WCAG 2.4.7; size per 2.4.13)',
      `${ringed.length}/${owned.length} ss-* controls`);

    // ------------------------------------------------------------------ tab order
    //
    // [2026-11-02 / F251] THIS RULE REPORTED A FAILURE THAT WAS ITS OWN, and the two
    // things wrong with it were a y-tolerance and a missing direction.
    //
    // (1) IT TREATED SIDE-BY-SIDE AS STACKED. The old rule failed on `b.y < a.y - 5`,
    //     a 5px tolerance. Measured on this very fixture, the page-header band holds
    //     the breadcrumb trail at top=57 bottom=76 and the primary action at top=32
    //     bottom=64 — boxes that OVERLAP VERTICALLY BY 7px, 1202px apart on x. They
    //     are beside each other in one header band, not above and below; the 25px y
    //     difference is the band's own baseline alignment. Reading order for two boxes
    //     on the same line is left-to-right, and that is what the DOM does.
    //
    // (2) IT HAD NO DIRECTION. `b.x < a.x - 5` is the LTR rule applied unconditionally.
    //     Measured on `new-ar-full` (dir=rtl) every correct pair runs the other way —
    //     the row's Edit/Delete pair is dx=-36 — so the old rule would have called a
    //     correct RTL page unordered. It never fired only because the suite ran this
    //     section on the `en` fixture alone.
    //
    // So: consecutive stops whose boxes overlap vertically are ONE BAND and must advance
    // along the reading direction; stops that do not overlap must advance downward. This
    // is stricter than before, not looser — it now also catches an RTL regression, which
    // nothing did.
    const tabOrderViolation = (list, dir) => {
      for (let i = 1; i < list.length; i++) {
        const a = list[i - 1], b = list[i];
        const sameBand = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 0;
        if (sameBand) {
          const advances = dir === 'rtl' ? b.x <= a.x + 5 : b.x >= a.x - 5;
          if (!advances) {
            return `${dir}: same band but x moves against the reading direction — ` +
                   `"${a.label}" x=${a.x} then "${b.label}" x=${b.x}`;
          }
        } else if (b.top < a.top) {
          return `${dir}: focus moved UP the page — "${a.label}" top=${a.top} ` +
                 `then "${b.label}" top=${b.top}`;
        }
      }
      return null;
    };

    const ltrViolation = tabOrderViolation(owned, 'ltr');
    check(!ltrViolation, 'tab order within DS content follows visual reading order (LTR)',
      ltrViolation || `${owned.length} DS-owned stops in order`);

    // AND THE SAME RULE IN ARABIC, which nothing checked before. The owner's F251
    // instruction asks for RTL and LTR compatibility explicitly, and the band rule is
    // the one place direction changes the expected answer, so it is driven rather than
    // reasoned about.
    {
      const rtlPage = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      const resp = await rtlPage.goto(BASE + 'new-ar-full.html');
      if (!resp || !resp.ok()) {
        check(false, 'tab order within DS content follows visual reading order (RTL)',
          `new-ar-full.html did not load (HTTP ${resp ? resp.status() : 'none'})`);
      } else {
        const dir = await rtlPage.evaluate(() =>
          document.documentElement.getAttribute('dir') || getComputedStyle(document.body).direction);
        const rtlStops = [];
        for (let i = 0; i < 24; i++) {
          await rtlPage.keyboard.press('Tab');
          const info = await rtlPage.evaluate(() => {
            const el = document.activeElement;
            if (!el || el === document.body) return null;
            const r = el.getBoundingClientRect();
            return {
              tag: el.tagName.toLowerCase(),
              cls: (el.className || '').toString().split(' ').filter(c => c.startsWith('ss-')).join(' '),
              label: (el.innerText || el.getAttribute('title') || '').trim().slice(0, 28),
              x: Math.round(r.x), y: Math.round(r.y),
              top: Math.round(r.top), bottom: Math.round(r.bottom),
            };
          });
          if (!info) break;
          if (rtlStops.some(s => s.x === info.x && s.y === info.y && s.tag === info.tag)) break;
          rtlStops.push(info);
        }
        const rtlOwned = rtlStops.filter(s => s.cls);
        check(dir === 'rtl', 'the Arabic pilot fixture really renders RTL', `dir=${dir}`);
        const rtlViolation = tabOrderViolation(rtlOwned, 'rtl');
        check(!rtlViolation, 'tab order within DS content follows visual reading order (RTL)',
          rtlViolation || `${rtlOwned.length} DS-owned stops in order`);
      }
      await rtlPage.close();
    }

    const ringColors = [...new Set(owned.map(s => s.outlineColor))];
    for (const c of ringColors) {
      const rgb = parseRGB(c);
      if (!rgb) continue;
      const ratio = contrast(rgb, [255, 255, 255]);
      check(ratio >= 3.0, `DS focus ring ${c} vs white surface >= 3:1`, `${ratio.toFixed(2)}:1`);
    }

    const chromeUnringed = chrome.filter(s => s.outlineStyle === 'none' || parseFloat(s.outlineWidth) < 2);
    console.log(`  NOTE (pre-existing, host chrome, unchanged by this sprint): ` +
      `${chromeUnringed.length}/${chrome.length} breadcrumb links have no focus ring ` +
      `— identical in the original view; see report.`);

    // Icon-only buttons must still carry an accessible name.
    const unnamed = await page.evaluate(() => {
      const out = [];
      document.querySelectorAll('button.ss-btn, a.ss-btn').forEach(el => {
        const text = (el.innerText || '').trim();
        const sr = el.querySelector('.ss-visually-hidden');
        const aria = el.getAttribute('aria-label');
        if (!text && !sr && !aria) out.push(el.outerHTML.slice(0, 80));
      });
      return out;
    });
    check(unnamed.length === 0, 'every icon-only button has an accessible name',
      unnamed.length ? unnamed.join(' | ') : 'all named via .ss-visually-hidden');

    await page.close();
  }

  // ---------------------------------------------------------------- B. responsive
  console.log('\nB. RESPONSIVE — no horizontal overflow at any breakpoint');
  for (const view of ['new-en-full', 'new-ar-full', 'new-en-empty', 'new-ar-empty']) {
    for (const w of [360, 390, 768, 834, 1024, 1280, 1440]) {
      const page = await browser.newPage({ viewport: { width: w, height: 900 } });
      await page.goto(BASE + view + '.html');
      const m = await page.evaluate(() => ({
        vw: document.documentElement.clientWidth,
        sw: document.documentElement.scrollWidth,
      }));
      check(m.sw <= m.vw + 1, `${view} @ ${w}px has no horizontal overflow`,
        `scrollWidth=${m.sw} viewport=${m.vw}`);
      await page.close();
    }
  }

  // ---------------------------------------------------------------- C. RTL
  console.log('\nC. RTL MIRRORING — layout actually flips, not just the text');
  {
    const en = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await en.goto(BASE + 'new-en-full.html');
    const ar = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await ar.goto(BASE + 'new-ar-full.html');

    const probe = p => p.evaluate(() => {
      const row = document.querySelector('.ss-sort-item');
      const handle = row.querySelector('.ss-sort-item__handle').getBoundingClientRect();
      const actions = row.querySelector('.ss-table__actions').getBoundingClientRect();
      return { dir: document.documentElement.getAttribute('dir') || '(empty)',
               handleX: Math.round(handle.x), actionsX: Math.round(actions.x),
               rowW: Math.round(row.getBoundingClientRect().width) };
    });
    const a = await probe(en), b = await probe(ar);
    console.log(`  LTR dir="${a.dir}" handle.x=${a.handleX} actions.x=${a.actionsX}`);
    console.log(`  RTL dir="${b.dir}" handle.x=${b.handleX} actions.x=${b.actionsX}`);

    check(a.handleX < a.actionsX, 'LTR: drag handle sits before the actions');
    check(b.handleX > b.actionsX, 'RTL: drag handle sits after the actions (mirrored)');
    check(b.dir === 'rtl', 'RTL document carries dir="rtl"');

    // The host emits dir="" for LTR, so [dir="ltr"] would never match.
    check(a.dir === '(empty)', 'LTR emits an empty dir attribute (host behaviour)',
      'confirms [dir="ltr"] selectors must not be used');

    await en.close(); await ar.close();
  }

  // ---------------------------------------------------------------- D. preserved contract
  console.log('\nD. PRESERVED FUNCTIONALITY CONTRACT');
  {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.goto(BASE + 'new-en-full.html');
    const c = await page.evaluate(() => ({
      sortableLists: document.querySelectorAll('.sortable').length,
      itemsWithDataId: document.querySelectorAll('.sortable li[data-id]').length,
      ajaxPopups: document.querySelectorAll('[data-ajax-popup="true"]').length,
      deleteForms: document.querySelectorAll('form[method="POST"]').length,
      confirmButtons: document.querySelectorAll('.show_confirm').length,
      liveRegion: !!document.querySelector('[aria-live="polite"]'),
    }));
    check(c.sortableLists === 1, 'exactly one .sortable list (was 5 — nested duplicate loop)', c.sortableLists);
    check(c.itemsWithDataId === 5, 'li[data-id] count equals the record count', `${c.itemsWithDataId} for 5 records`);
    check(c.ajaxPopups === 6, 'ajax-popup contract intact (1 add + 5 edit)', c.ajaxPopups);
    check(c.deleteForms === 5, 'one DELETE form per row preserved', c.deleteForms);
    check(c.confirmButtons === 5, '.show_confirm hook preserved on every delete', c.confirmButtons);
    check(c.liveRegion, 'reorder result is announced via an aria-live region');
    await page.close();
  }

  // ---------------------------------------------------------------- E. permissions
  console.log('\nE. PERMISSION GATING — a view-only merchant gets no create, edit or delete control');
  // This note said the reorder endpoint checked no permission and had been "reported to Backend".
  // It has since been fixed, so the note would now be false: ProductAttributeOptionController
  // ::option() gates on 'Edit Attributes Option' and resolves every posted id within the caller's
  // own store, all-or-nothing. A view-only merchant now gets a JSON 403 from the drag, which this
  // harness cannot see because it drives static previews with no Laravel behind them -- the
  // server-side half is covered by
  // tests/Feature/Security/AttributeOptionAndCustomerBoundaryTest instead. What this section
  // still legitimately proves is the UI half: that no create, edit or delete AFFORDANCE is
  // rendered for a view-only merchant.
  console.log('  NOTE: the drag affordance is still rendered for a view-only merchant, but the '
    + 'reorder endpoint now refuses them (403) -- see AttributeOptionAndCustomerBoundaryTest. '
    + 'Hiding the handle too is an open UX item, not a security gap.');
  {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.goto(BASE + 'new-en-noperm.html');
    const c = await page.evaluate(() => ({
      rows: document.querySelectorAll('.ss-sort-item').length,
      edit: document.querySelectorAll('[data-ajax-popup="true"]').length,
      del: document.querySelectorAll('.show_confirm').length,
    }));
    check(c.rows === 5, 'records still listed without write permissions', c.rows);
    check(c.edit === 0, 'no create/edit affordance rendered', c.edit);
    check(c.del === 0, 'no delete affordance rendered', c.del);
    await page.close();
  }

  // ---------------------------------------------------------------- G. host dark layout
  // The host's dark mode is a stylesheet swap, not a class. Under it the
  // original screen's Bootstrap card turns dark, so the redesigned one must
  // too, or dark-mode merchants get a white card in a dark admin.
  console.log('\nG. HOST DARK LAYOUT — the page follows the host\'s stylesheet swap');
  {
    const probe = async (view) => {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      await page.goto(BASE + view + '.html');
      const r = await page.evaluate(() => {
        const card = document.querySelector('.ss-card') || document.querySelector('.card');
        const label = document.querySelector('.ss-sort-item__label') || document.querySelector('.list-group-item span');
        const cs = getComputedStyle(card);
        return { theme: document.documentElement.getAttribute('data-ss-theme'),
                 bg: cs.backgroundColor, fg: getComputedStyle(label).color };
      });
      await page.close();
      return r;
    };
    const lum = c => { const v = parseRGB(c); return v ? luminance(v) : null; };

    const origDark = await probe('orig-en-full-dark');
    check(lum(origDark.bg) < 0.1, 'baseline: the ORIGINAL card is dark under the host dark layout', origDark.bg);

    for (const view of ['new-en-full-dark', 'new-ar-full-dark']) {
      const d = await probe(view);
      check(d.theme === 'dark', `${view}: <html data-ss-theme="dark"> set from #main-style-link`, String(d.theme));
      check(lum(d.bg) < 0.1, `${view}: card is dark`, d.bg);
      const ratio = contrast(parseRGB(d.fg), parseRGB(d.bg));
      check(ratio >= 4.5, `${view}: record text on the dark card >= 4.5:1`, `${ratio.toFixed(2)}:1`);
    }

    // The original's option names under the dark layout: white text on a
    // list-group-item that style-dark.css leaves white.
    const origRow = await (async () => {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      await page.goto(BASE + 'orig-en-full-dark.html');
      const r = await page.evaluate(() => {
        const li = document.querySelector('.tab-pane.active .list-group-item');
        return { bg: getComputedStyle(li).backgroundColor, fg: getComputedStyle(li.querySelector('span')).color };
      });
      await page.close();
      return r;
    })();
    const origRatio = contrast(parseRGB(origRow.fg), parseRGB(origRow.bg));
    console.log(`  option names under the dark layout:  before ${origRatio.toFixed(2)}:1 ` +
      `(${origRow.fg} on ${origRow.bg})   after: see the 11:1 checks above`);
    check(origRatio < 1.5, 'baseline: the ORIGINAL screen\'s option names are illegible in dark layout',
      `${origRatio.toFixed(2)}:1 — a pre-existing defect the redesign removes`);

    const light = await probe('new-en-full');
    check(light.theme === null, 'light layout leaves data-ss-theme unset', String(light.theme));
    check(lum(light.bg) > 0.9, 'light layout keeps a light card', light.bg);

    // The host's dark sheets force every <p> to #808191 !important; the
    // system's secondary text sits on <p> elements and must still clear 4.5:1.
    for (const [view, sel] of [['new-en-full-dark', '.ss-page-header__subtitle'],
                               ['new-en-full-dark', '.ss-card__footer .ss-field__hint'],
                               ['new-en-empty-dark', '.ss-empty__body']]) {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      await page.goto(BASE + view + '.html');
      const t = await page.evaluate((sel) => {
        const el = document.querySelector(sel);
        return { fg: getComputedStyle(el).color, bg: getComputedStyle(el.closest('.ss-card')).backgroundColor };
      }, sel);
      await page.close();
      const r = contrast(parseRGB(t.fg), parseRGB(t.bg));
      check(r >= 4.5, `${view}: ${sel} survives the host's forced <p> colour`, `${t.fg} on ${t.bg} = ${r.toFixed(2)}:1`);
    }

    // The brand-settings page swaps #main-style-link at runtime.
    {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      await page.goto(BASE + 'new-en-full.html');
      const setHref = h => page.evaluate(h => document.getElementById('main-style-link').setAttribute('href', h), h);
      const theme = () => page.evaluate(() => document.documentElement.getAttribute('data-ss-theme'));
      await setHref('/assets/css/style-dark.css'); await page.waitForTimeout(50);
      const toDark = await theme();
      await setHref('/assets/css/style.css'); await page.waitForTimeout(50);
      const toLight = await theme();
      await page.evaluate(() => document.documentElement.setAttribute('data-ss-theme', 'dark'));
      await setHref('/assets/css/style-rtl.css'); await page.waitForTimeout(50);
      const pageOwned = await theme();
      await page.close();
      check(toDark === 'dark' && toLight === null, 'follows the host dark toggle at runtime, both ways',
        `dark=${toDark} light=${toLight}`);
      check(pageOwned === 'dark', 'never removes a data-ss-theme the page set itself', String(pageOwned));
    }
  }

  // ---------------------------------------------------------------- F. before/after
  console.log('\nF. BEFORE / AFTER — the original screen measured the same way');
  {
    // A focus indicator is measured at rest-vs-focus, in steady state: the host
    // animates button colours over 0.15s, so a style read straight after Tab
    // still shows the resting colour. Whatever changes (outline, fill, border)
    // is the indicator, and it is scored against what it must stand out from:
    // an outline or a fill against the surface behind the control, a border
    // against the control's own fill. WCAG 1.4.11 asks for 3:1.
    const measure = async (view) => {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
      await page.goto(BASE + view + '.html');
      await page.waitForTimeout(400);
      // Size first: the probe below adds a data attribute to every control.
      const dom = await page.evaluate(() => ({
        nodes: document.querySelectorAll('li[data-id]').length,
        html: document.documentElement.outerHTML.length,
        // THE ROW-ACTION CONTROLS, COUNTED IN THE PAGE. See the note on the accessible-name check:
        // that check pinned this number as a literal `10` taken at the Sprint 01 handover, and the
        // screen now carries 20 (five records x move-up / move-down / edit / delete). Counted here
        // so the assertion stays EXACT without being a promise that every future author remembers
        // to bump a number.
        rowActions: document.querySelectorAll('li[data-id] button, li[data-id] a[href]').length,
      }));
      /* THE PROBE COUNT IS THE LOOP BOUND. Same correction as section A and for the same measured
         reason: this loop was a literal 16 while the redesigned screen now carries 23 focusable
         controls, so the before/after tables below were computed over a TRUNCATED walk -- "16/16"
         was saturation, not completeness, and `rows(after)` came back 13 against 20 real row
         actions. Derived here so the walk cannot silently stop short again. */
      const probes = await page.evaluate(() => {
        window.__rest = {};
        const els = document.querySelectorAll('a[href], button');
        els.forEach((el, i) => {
          el.dataset.probe = i;
          const c = getComputedStyle(el);
          window.__rest[i] = { bg: c.backgroundColor, border: c.borderTopColor, outline: c.outlineStyle };
        });
        return els.length;
      });
      const cdp = await page.context().newCDPSession(page);
      await cdp.send('DOM.enable');
      await cdp.send('Accessibility.enable');
      const axName = async () => {
        const { result } = await cdp.send('Runtime.evaluate', { expression: 'document.activeElement' });
        const { node } = await cdp.send('DOM.describeNode', { objectId: result.objectId });
        const ax = await cdp.send('Accessibility.getPartialAXTree', { backendNodeId: node.backendNodeId, fetchRelatives: false });
        const n = ax.nodes.find(x => !x.ignored) || ax.nodes[0];
        return (n && n.name && n.name.value) || '';
      };
      const stops = [];
      for (let i = 0; i < probes + 3; i++) {
        await page.keyboard.press('Tab');
        await page.waitForTimeout(450);
        const s = await page.evaluate(() => {
          const el = document.activeElement;
          if (!el || el === document.body || el.dataset.probe === undefined) return null;
          const rgba = str => { const m = str.match(/rgba?\(([^)]+)\)/); if (!m) return null;
            const v = m[1].split(',').map(Number); return [v[0], v[1], v[2], v.length > 3 ? v[3] : 1]; };
          const lin = c => { c /= 255; return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
          const lum = ([r, g, b]) => 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
          const over = (fg, bg) => fg[3] >= 1 ? fg : [0, 1, 2].map(k => fg[k] * fg[3] + bg[k] * (1 - fg[3])).concat(1);
          const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
          let surface = [255, 255, 255, 1];
          for (let n = el.parentElement; n; n = n.parentElement) {
            const b = rgba(getComputedStyle(n).backgroundColor);
            if (b && b[3] > 0) { surface = b; break; }
          }
          const rest = window.__rest[el.dataset.probe];
          const c = getComputedStyle(el);
          const fill = over(rgba(c.backgroundColor), surface);
          let kind = 'none', r = 1;
          if (c.outlineStyle !== 'none' && parseFloat(c.outlineWidth) >= 1) {
            kind = 'outline'; r = ratio(over(rgba(c.outlineColor), surface), surface);
          } else if (c.backgroundColor !== rest.bg) {
            // Lower of: against what surrounds it, and against its own resting fill.
            kind = 'fill'; r = Math.min(ratio(fill, surface), ratio(fill, over(rgba(rest.bg), surface)));
          } else if (c.borderTopColor !== rest.border) {
            kind = 'border'; r = ratio(over(rgba(c.borderTopColor), fill), fill);
          }
          const box = el.getBoundingClientRect();
          const row = el.closest('li[data-id]');
          const term = row ? ((row.querySelector('.ss-sort-item__label') || row.querySelector('h6 span') || {}).innerText || '').trim() : '';
          return { name: (el.innerText || el.getAttribute('title') || '').trim(), term, kind, ratio: r,
                   look: c.backgroundColor + ' ' + c.color, x: Math.round(box.x), y: Math.round(box.y) };
        });
        if (!s) break;
        if (stops.some(t => t.x === s.x && t.y === s.y)) break;
        s.ax = await axName();
        stops.push(s);
      }
      await page.close();
      return { stops, dom };
    };

    const before = await measure('orig-en-full');
    const after = await measure('new-en-full');

    for (const [label, m] of [['before', before], ['after', after]]) {
      const changed = m.stops.filter(s => s.kind !== 'none').length;
      const ok = m.stops.filter(s => s.kind !== 'none' && s.ratio >= 3).length;
      const kinds = [...new Set(m.stops.filter(s => s.kind !== 'none').map(s => `${s.kind} ${s.ratio.toFixed(2)}:1`))];
      console.log(`  ${label.padEnd(6)} focus changes something on ${changed}/${m.stops.length}; ` +
                  `reaches 3:1 on ${ok}/${m.stops.length}  [${kinds.join(', ')}]`);
    }
    const bOk = before.stops.filter(s => s.kind !== 'none' && s.ratio >= 3).length;
    const aOk = after.stops.filter(s => s.kind !== 'none' && s.ratio >= 3).length;
    const aShort = after.stops.filter(s => !(s.kind !== 'none' && s.ratio >= 3))
      .map(s => `${JSON.stringify(s.name)} ${s.kind} ${s.ratio.toFixed(2)}:1`);
    //
    // [2026-11-02 / F251] THIS ASSERTED A MAGIC NUMBER AND THE NUMBER WENT STALE.
    //
    // It read `aOk === 11`, and the measurement was 12 — so the suite reported a FAILURE
    // because the design system had got BETTER than the figure pinned here. P2-01-14
    // converted the breadcrumb to `x-ss.breadcrumb`, which added a twelfth ringed control,
    // and nobody moved the constant. An equality against a count is a ratchet that breaks
    // on improvement, which is the opposite of what a ratchet is for.
    //
    // Now: EVERY probed control must reach 3:1, and the count is reported rather than
    // asserted. That cannot go stale when a control is added, and unlike `=== 11` it fails
    // when a NEW control arrives without a ring — the case the old form would have passed
    // as long as the total happened to land on eleven. `aOk > bOk` stays, because the
    // before/after improvement is the other half of the claim.
    check(aOk === after.stops.length && aOk > bOk,
      'every control gets a focus indicator at >= 3:1 (WCAG 1.4.11)',
      aShort.length ? `${aOk}/${after.stops.length}; short: ${aShort.join(', ')}`
                    : `${bOk} -> ${aOk} of ${after.stops.length}`);

    const bAdd = before.stops.find(s => /^Add/.test(s.name));
    check(!!bAdd && bAdd.ratio < 1.5,
      'baseline: the ORIGINAL primary action shows no perceptible focus change',
      bAdd ? `${bAdd.kind} ${bAdd.ratio.toFixed(2)}:1` : 'not found');

    const look = (m, re) => (m.stops.find(s => re.test(s.name)) || {}).look;
    const bSame = look(before, /^Edit/) === look(before, /^Delete/);
    const aSame = look(after, /^Edit/) === look(after, /^Delete/);
    check(bSame && !aSame, 'a focused Delete no longer looks identical to a focused Edit',
      `before identical=${bSame}, after identical=${aSame}`);

    // What a screen reader announces: the accessible name from Chromium's
    // accessibility tree, not innerText or title.
    const show = n => [...n].map(ch => ch.codePointAt(0) >= 0xE000 && ch.codePointAt(0) <= 0xF8FF
      ? `U+${ch.codePointAt(0).toString(16).toUpperCase()}` : ch).join('') || '(empty)';
    const rowNamed = m => m.stops.filter(s => s.term).filter(s => s.ax.includes(s.term)).length;
    const rows = m => m.stops.filter(s => s.term).length;
    const add = m => m.stops.find(s => /^Add/.test(s.name)) || { ax: '' };
    console.log(`  accessible name, first row's Edit:  before "${show(before.stops.find(s => s.term).ax)}"   after "${show(after.stops.find(s => s.term).ax)}"`);
    console.log(`  accessible name, add button:        before "${show(add(before).ax)}"   after "${show(add(after).ax)}"`);
    /* `rows(after) === 10` WAS A HANDOVER COUNT AND THE SCREEN NOW CARRIES 20 -- five records with a
       keyboard reorder pair each in addition to edit and delete. The count is now read out of the
       page (`dom.rowActions`), which keeps the assertion EXACT -- every row-action control in the
       DOM must be walked AND must be named -- while removing the literal. Same correction and same
       reason as section A's tab-stop count: a typed count fails in the direction that reads as a
       regression in the screen, and this suite's figures went stale precisely because nothing ran
       it (`P01-LEDGER-OWN-05` (c)). The claim itself is unchanged and is if anything stricter: the
       walk must now reach every row-action control, not merely ten of them. */
    check(rowNamed(before) === 0
          && rows(after) === after.dom.rowActions
          && rowNamed(after) === rows(after),
      'every row action\'s accessible name says which record it acts on',
      `before ${rowNamed(before)}/${rows(before)}, after ${rowNamed(after)}/${rows(after)}`
      + ` (${after.dom.rowActions} row-action controls in the DOM)`);

    console.log(`  li[data-id] nodes:  before ${before.dom.nodes}   after ${after.dom.nodes}  (5 records)`);
    check(after.dom.nodes === 5 && before.dom.nodes === 25,
      'the nested duplicate @foreach is fixed (N^2 -> N)', `${before.dom.nodes} -> ${after.dom.nodes}`);
    console.log(`  DOM size (outerHTML characters):  before ${before.dom.html}   after ${after.dom.html}`);
  }

  await browser.close();
  console.log(`\n================  ${pass} PASSED, ${fail} FAILED  ================`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR:', e); process.exit(2); });
