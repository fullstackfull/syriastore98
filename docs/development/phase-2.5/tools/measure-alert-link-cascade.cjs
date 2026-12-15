/**
 * `a.alert-link` IN DARK MODE: WHICH RULE WINS, AND IS AN UNDO ARM INERT? (finding (b) of the D-25 shared-chrome run, 2026-11-30)
 * =================================================================================================
 *
 * Another lane diagnosed this fully and could not judge it. `/modules/add` renders
 * `alert alert-info` with an `a.alert-link`, and in dark mode `public/css/custom.css`'s
 *
 *     html[data-ss-theme="dark"] body .dash-content
 *       a:not(.btn):not(.ss-btn):not(.nav-link):not(.page-link):not(.list-group-item.active)
 *       { color: var(--ss-brand-ontext-dark, var(--theme-color)) !important; }
 *
 * repaints it the host blue, while `.alert-info`'s `--bs-alert-bg: #d8f4f7` stays LIGHT in dark.
 * The handover recorded `#7894c6` on `#d8f4f7` = 2.657:1, reproducing 2.66:1 exactly, and that the
 * vendored light ink is 6.156:1 on the same ground — so light needs nothing and this is dark-only.
 *
 * WHAT COULD NOT BE JUDGED WITHOUT A BROWSER, and is the whole reason this file exists: the obvious
 * repair is a fourth undo arm beside the existing ones, but an undo arm that names the element
 * honestly is LESS SPECIFIC than that host rule and the host rule carries `!important`. An inert
 * class reads as a finished repair, and this project has shipped that twice.
 *
 * HOW IT MEASURES WITHOUT CHANGING THE SHARED FIXTURE. `/modules/add` answers **HTTP 403** for the
 * dev merchant, and the dev fixture database is a SYMLINK shared with the historical checkout and
 * every other lane's harness — granting a permission to reach one screen would move the baseline
 * another lane is measuring against right now. So the anchor is injected into the REAL
 * `.alert.alert-info` that `/setting` already renders inside `.dash-content`, with the markup
 * copied from `module/add.blade.php`. Real page, real stylesheets, real load order, real ancestor
 * chain; the only synthetic thing is the element under test, which is the element the question is
 * about.
 *
 * THE INSTRUMENT IS THE COMPOSITING TEXT-NODE WALK, reused in substance from
 * `measure-merchant-admin-sweep.cjs`. CLAUDE.md records why a quick colour probe is not: one
 * reported FAIL twice where the real harness read clean, because it measured an anchor's inherited
 * colour on an element that no longer has text, and an un-composited 15% tint. Here the ground IS
 * a tint over a dark page, so compositing is not optional.
 *
 * AND IT READS THE WINNING RULE FROM THE CASCADE, not from specificity arithmetic:
 * `CSS.getMatchedStylesForNode` over CDP, in order, with `!important` flagged. Specificity is easy
 * to count wrong — the handover says (0,5,3) and `:not(.list-group-item.active)` contributes TWO
 * classes, so it is (0,8,3) — and the answer the product gives does not depend on anyone's count.
 *
 * usage:
 *   node measure-alert-link-cascade.cjs [--base http://127.0.0.1:8931] [--combos dark-en,light-en]
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };

const REPO = path.resolve(arg('repo', path.join(__dirname, '../../../..')));
const BASE = arg('base', 'http://127.0.0.1:8931');
const EMAIL = arg('email', 'merchant@example.test');
const PASSWORD = arg('password', 'password');
const STORE = arg('store', '1');
const HOST_SURFACE = arg('surface', '/setting');

const COMBOS = arg('combos', 'dark-en,light-en').split(',').map((s) => s.trim()).filter(Boolean)
  .map((name) => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
  });

/*
 * THE WHOLE ALERT BLOCK `module/add.blade.php` RENDERS, copied rather than approximated — the
 * `role="status"`, the `alert alert-info` classes, the sentence and the anchor in that order.
 *
 * WHY THE ALERT IS INJECTED TOO, AND NOT JUST THE ANCHOR. The first draft of this file injected
 * only the anchor into an alert the host surface already rendered, and both passes failed their
 * premise with "no .dash-content .alert.alert-info on /setting": the one in
 * `setting/otp_setting.blade.php` is inside a tab pane that is not in the DOM unless that tab is
 * the active one. Hunting for a surface that happens to render an alert makes the measurement
 * depend on fixture state that has nothing to do with the question.
 *
 * The question is purely a CASCADE question about
 * `html[data-ss-theme] body[data-ss-admin] .dash-content .alert.alert-info > a.alert-link`, and
 * every ancestor in it is real on any admin page. So the block goes into the real `.dash-content`,
 * on a real page, with the real stylesheets in their real order. The premise below asserts that
 * the vendored alert rules really are applying to the injected node — `--bs-alert-bg` must resolve
 * to the `#d8f4f7` the handover names — so an injection that landed somewhere the theme does not
 * reach fails loudly instead of reading clean.
 */
const ALERT_HTML = '<div class="alert alert-info" role="status" id="ss-alert-probe">'
  + 'An uploaded add-on or theme does not run until it has been reviewed. '
  + '<a class="alert-link" href="#ss-alert-link-probe" id="ss-alert-link-probe">'
  + 'Open the review register</a></div>';

function setState(theme, dir, lang) {
  return execFileSync(
    'php',
    [path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php'), STORE, theme, dir, lang, EMAIL],
    {
      env: {
        ...process.env,
        APP_ENV: 'local',
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
        CACHE_STORE: 'file',
      },
      encoding: 'utf8',
    }
  ).trim();
}

/* The compositing walk, scoped to one element. Same arithmetic as the sweep's. */
const MEASURE = (selector) => {
  const el = document.querySelector(selector);
  if (!el) return { ok: false, why: selector + ' is not in the document' };

  const parse = (s) => (s.match(/[\d.]+/g) || []).map(Number);

  const paintedBg = (node) => {
    const L = [];
    for (let e = node; e; e = e.parentElement) {
      const c = parse(getComputedStyle(e).backgroundColor);
      if (c.length < 3) continue;
      const a = c[3] === undefined ? 1 : c[3];
      if (a <= 0) continue;
      L.push([c[0], c[1], c[2], a]);
      if (a >= 1) break;
    }
    if (!L.length) return [255, 255, 255];
    let out = L[L.length - 1][3] >= 1 ? L[L.length - 1].slice(0, 3) : [255, 255, 255];
    for (let i = L.length - 1; i >= 0; i--) {
      const [r, g, b, a] = L[i];
      if (a >= 1) { out = [r, g, b]; continue; }
      out = [r * a + out[0] * (1 - a), g * a + out[1] * (1 - a), b * a + out[2] * (1 - a)];
    }
    return out.map(Math.round);
  };

  const lum = (c) => {
    const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  };
  const ratio = (a, b) => {
    const x = lum(a); const y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  };

  const cs = getComputedStyle(el);
  const fg = parse(cs.color).slice(0, 3);
  const bg = paintedBg(el);
  const hex = (c) => '#' + c.map((v) => Math.round(v).toString(16).padStart(2, '0')).join('');

  return {
    ok: true,
    text: (el.innerText || '').trim().slice(0, 40),
    fg: hex(fg),
    fgRgb: 'rgb(' + fg.join(',') + ')',
    bg: hex(bg),
    bgRgb: 'rgb(' + bg.join(',') + ')',
    ratio: Number(ratio(fg, bg).toFixed(3)),
    floor: 4.5,
    textDecoration: cs.textDecorationLine,
    fontWeight: cs.fontWeight,
    /* WCAG 1.4.1 — "use of colour". A link inside a block of text needs a cue that is not
       colour. `.alert-link`'s vendored rule sets `font-weight: 700`; whether that distinguishes
       it depends on what the text AROUND it weighs, which is a reading and not an assumption. */
    surroundingWeight: getComputedStyle(el.closest('.alert')).fontWeight,
    alertColorVar: getComputedStyle(el.closest('.alert')).getPropertyValue('--bs-alert-color').trim(),
    alertBgVar: getComputedStyle(el.closest('.alert')).getPropertyValue('--bs-alert-bg').trim(),
  };
};

(async () => {
  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const results = [];

  for (const combo of COMBOS) {
    const written = setState(combo.theme, combo.dir, combo.lang);
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await ctx.newPage();
    const cdp = await ctx.newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');

    /* Off-origin assets blocked: a CDN font that half-loads changes metrics. */
    await page.route('**/*', (route) => {
      const u = route.request().url();
      if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
      return route.abort();
    });

    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }).catch(() => null),
      page.click('button[type="submit"]'),
    ]);

    await page.goto(BASE + HOST_SURFACE, { waitUntil: 'load' });
    await page.waitForTimeout(1500);

    /* PREMISES, each fatal and each printed, because every one of them has been the cause of a
       wrong reading on this project: the theme is a SETTING and must be observed in the document;
       `.dash-content` is the confinement the host rule names; APP_DEBUG must be off. */
    const premise = await page.evaluate(() => ({
      dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
      htmlDir: document.documentElement.getAttribute('dir'),
      debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
      dashContent: document.querySelectorAll('.dash-content').length,
      bodyHasAdminHook: document.body.hasAttribute('data-ss-admin'),
    }));

    const bad = [];
    if (combo.theme === 'dark' && premise.dataSsTheme !== 'dark') bad.push('data-ss-theme=' + premise.dataSsTheme);
    if (combo.theme === 'light' && premise.dataSsTheme === 'dark') bad.push('dark theme on a light pass');
    if (premise.htmlDir !== combo.dir) bad.push('dir=' + premise.htmlDir);
    if (premise.debugbarRoots !== 0) bad.push('APP_DEBUG is ON: ' + premise.debugbarRoots + ' phpdebugbar root(s)');
    if (premise.dashContent < 1) bad.push('no .dash-content on ' + HOST_SURFACE);
    if (!premise.bodyHasAdminHook) bad.push('<body> carries no data-ss-admin');

    console.log('=== ' + combo.name + '  (' + HOST_SURFACE + ')');
    console.log('    state:   ' + written);
    console.log('    premise: ' + (bad.length ? 'FAILED -- ' + bad.join(' | ') : 'ok ('
      + 'data-ss-theme=' + premise.dataSsTheme + ', dir=' + premise.htmlDir
      + ', debugbar roots=' + premise.debugbarRoots
      + ', .dash-content=' + premise.dashContent + ')'));

    if (bad.length) { await ctx.close(); results.push({ combo: combo.name, premiseFailed: bad }); continue; }

    /* Inject the alert block `module/add.blade.php` renders, into the real `.dash-content`. */
    await page.evaluate((html) => {
      document.querySelector('.dash-content').insertAdjacentHTML('afterbegin', html);
    }, ALERT_HTML);

    /* THE INJECTION'S OWN PREMISE: the vendored alert rules must be reaching the node, or the
       measurement below is of an element the theme never styled. */
    const alertBg = await page.evaluate(() =>
      getComputedStyle(document.getElementById('ss-alert-probe')).getPropertyValue('--bs-alert-bg').trim());

    if (alertBg !== '#d8f4f7') {
      console.log('    INJECTION PREMISE FAILED: --bs-alert-bg resolved to "' + alertBg
        + '", not the #d8f4f7 the vendored .alert-info sets. The alert rules are not reaching the '
        + 'injected node, so nothing below measures the product.');
      await ctx.close();
      results.push({ combo: combo.name, premiseFailed: ['--bs-alert-bg=' + alertBg] });
      continue;
    }

    const reading = await page.evaluate(MEASURE, '#ss-alert-link-probe');

    /*
     * ==========================================================================================
     * THE CANDIDATE REPAIRS, EACH MEASURED RATHER THAN REASONED ABOUT.
     *
     * This is the half the handing-over lane could not do, and the reason it matters: an UNDO ARM
     * THAT NAMES THE ELEMENT HONESTLY IS LESS SPECIFIC THAN THE HOST RULE, and the host rule
     * carries `!important`. An inert class reads as a finished repair, and this project has
     * shipped that twice. So each candidate is injected and the ratio re-read; a candidate that
     * changes nothing is reported as INERT, which is a result and not a failure.
     *
     * The candidates are injected as a <style> at the end of <head>, which is where a rule added
     * to `store-syria-ds.css` would sit in the cascade. Source order decides only between
     * declarations of EQUAL specificity and equal importance; none of these is equal to the host
     * arm, so the injection is faithful for what it is asked.
     * ========================================================================================== */
    const CANDIDATES = [
      {
        name: 'A  undo arm, no !important            (0,4,3)',
        css: 'html[data-ss-theme="dark"] body .dash-content .alert a.alert-link'
          + ' { color: var(--bs-alert-color); }',
      },
      {
        name: 'B  undo arm, WITH !important          (0,4,3)',
        css: 'html[data-ss-theme="dark"] body .dash-content .alert a.alert-link'
          + ' { color: var(--bs-alert-color) !important; }',
      },
      {
        name: 'C  undo arm matching the exclusions   (0,10,3)',
        css: 'html[data-ss-theme="dark"] body .dash-content .alert a.alert-link'
          + ':not(.btn):not(.ss-btn):not(.nav-link):not(.page-link):not(.list-group-item.active)'
          + ' { color: var(--bs-alert-color) !important; }',
      },
    ];

    const candidateReadings = [];
    for (const candidate of CANDIDATES) {
      await page.evaluate((css) => {
        const el = document.createElement('style');
        el.id = 'ss-candidate-style';
        el.textContent = css;
        document.head.appendChild(el);
      }, candidate.css);

      const after = await page.evaluate(MEASURE, '#ss-alert-link-probe');
      const inert = after.fg === reading.fg;
      candidateReadings.push({ name: candidate.name, fg: after.fg, ratio: after.ratio, inert });
      console.log('    ' + candidate.name + '  ->  ' + after.fg + '  ' + String(after.ratio).padStart(6)
        + ':1  ' + (inert ? 'INERT (unchanged)' : (after.ratio >= 4.5 ? 'WINS, PASS' : 'WINS, still FAIL')));

      await page.evaluate(() => document.getElementById('ss-candidate-style').remove());
    }
    console.log('');

    /* THE WINNING RULE, FROM THE CASCADE, not from specificity arithmetic. */
    const doc = await cdp.send('DOM.getDocument', { depth: -1 });
    const found = await cdp.send('DOM.querySelector', { nodeId: doc.root.nodeId, selector: '#ss-alert-link-probe' });
    const styles = await cdp.send('CSS.getMatchedStylesForNode', { nodeId: found.nodeId });

    const colourRules = [];
    for (const m of styles.matchedCSSRules || []) {
      const props = (m.rule.style.cssProperties || []).filter((p) => p.name === 'color');
      if (!props.length) continue;
      colourRules.push({
        origin: m.rule.origin,
        selector: (m.rule.selectorList.text || '').slice(0, 150),
        value: props.map((p) => p.value + (p.important ? ' !important' : '')).join('; '),
      });
    }

    console.log('    reading: ' + reading.fg + ' on ' + reading.bg + '  = ' + reading.ratio
      + ':1 (needs ' + reading.floor + ')  ' + (reading.ratio >= reading.floor ? 'PASS' : 'FAIL'));
    console.log('             --bs-alert-color=' + reading.alertColorVar + '  --bs-alert-bg=' + reading.alertBgVar
      + '  decoration=' + reading.textDecoration + '  weight=' + reading.fontWeight
      + ' (text around it: ' + reading.surroundingWeight + ')');
    console.log('    colour rules matched, in cascade order (LAST WINS):');
    colourRules.forEach((r) => {
      console.log('       [' + r.origin + '] ' + r.selector);
      console.log('              color: ' + r.value);
    });
    console.log('');

    results.push({ combo: combo.name, reading, colourRules, candidateReadings });
    await ctx.close();
  }

  setState('light', 'ltr', 'en');
  await browser.close();

  console.log('================ SUMMARY ================');
  for (const r of results) {
    if (r.premiseFailed) { console.log(r.combo.padEnd(10) + ' PREMISE FAILED: ' + r.premiseFailed.join(' | ')); continue; }
    const winner = r.colourRules.length ? r.colourRules[r.colourRules.length - 1] : null;
    console.log(r.combo.padEnd(10) + r.reading.fg + ' on ' + r.reading.bg + '  '
      + String(r.reading.ratio).padStart(6) + ':1  '
      + (r.reading.ratio >= 4.5 ? 'PASS' : 'FAIL')
      + '   winner: ' + (winner ? winner.value + '   <- ' + winner.selector.slice(0, 70) : '(none)'));
  }

  const failing = results.filter((r) => r.reading && r.reading.ratio < 4.5);
  process.exit(failing.length ? 1 : 0);
})();
