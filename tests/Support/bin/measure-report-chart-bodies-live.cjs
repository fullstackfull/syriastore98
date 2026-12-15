/**
 * `P05-17` — THE REPORT CHART BODIES, MEASURED IN FOUR COMBINATIONS AT LAST.
 * =================================================================================================
 *
 * `P05-17`'s next action read: *"Stand up the MySQL dev fixture so chart bodies can be rendered and
 * captured at all"*, classified as a DEPENDENCY on an environment. Measured 2026-12-01, **both
 * halves of that were wrong**:
 *
 *   THE ENVIRONMENT IS AVAILABLE AND ALWAYS WAS. MariaDB 10.11.14 is installed in this container --
 *   the same version CLAUDE.md records the MySQL verification scripts running against -- and was
 *   merely stopped. `service mariadb start`, one `CREATE DATABASE`, `php artisan migrate` (162
 *   tables, exit 0) and the existing `database/seed-p2dev.php` through a bootstrap wrapper stand
 *   the fixture up in minutes. Then: the three routes answer **500 / 500 / 500 on SQLite and
 *   200 / 200 / 200 on MySQL**, which confirms the row's premise exactly and removes its blocker.
 *
 *   BUT "CAPTURED" NAMES THE WRONG INSTRUMENT, AND A PAGE CAPTURE WOULD HAVE PHOTOGRAPHED JSON.
 *   All three routes return `application/json` carrying a rendered `html` string -- the same shape
 *   `P05-19` records for `product-sales-body`: `$return['html']` comes from `view(...)->render()`
 *   and the page's own JavaScript puts it on screen with `$('.chart_data').html(data.html)`. They
 *   are FRAGMENT PRODUCERS, not navigable surfaces, so no page harness can photograph them and the
 *   three coverage-matrix rows were never going to be closed by a page sweep.
 *
 * SO THIS MEASURES THEM THE WAY THE PRODUCT ASSEMBLES THEM. The parent report screen is served and
 * navigated normally; the fragment is fetched from the MySQL server and written into `.chart_data`,
 * which is the container and the method the view's own script uses. Real page, real stylesheets,
 * real load order, real ancestor chain, only the fragment under test placed there -- the same
 * instrument as the `a.alert-link` cascade and the `x-ss.maintenance-notice` measurement.
 *
 * TWO SERVERS, DELIBERATELY, AND WHICH ONE SERVES WHAT IS THE POINT. The parent shell comes from
 * the ordinary SQLite dev server, because the shells render there and are already verified; only
 * the fragment needs MySQL, and only for its SQL. The fragment is fetched per LANGUAGE, because the
 * markup carries translated labels -- measured, the Arabic fragments hold 260, 1289 and 1257 Arabic
 * characters, so an English fragment on an Arabic pass would measure a page the product never
 * serves.
 *
 * PREMISES, each fatal to the cell and printed: the landed path equals the requested parent;
 * `data-ss-theme`, the body background and `dir` agree with the pass; `.phpdebugbar` roots are
 * ZERO (observed, never assumed -- with the bar on, a harness measures its badges at 3.89:1 and
 * the count varies per surface); `.chart_data` is in the document; and the injected fragment
 * carries text, so a cell cannot read clean by measuring nothing.
 *
 * usage:
 *   node measure-report-chart-bodies-live.cjs --base http://127.0.0.1:8934 --frag-dir <dir>
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };

const REPO = path.resolve(arg('repo', path.join(__dirname, '../../..')));
const BASE = arg('base', 'http://127.0.0.1:8934');
const FRAGS = arg('frag-dir', null);
const EMAIL = arg('email', 'merchant@example.test');
const PASSWORD = arg('password', 'password');
const STORE = arg('store', '1');
const OUT = arg('out', null);

/* Each chart body, its parent screen and the container the page's own script fills. */
const BODIES = [
  { slug: 'reports-chart', parent: '/reports', container: '.chart_data' },
  { slug: 'order-reports-chart', parent: '/order-reports', container: '.chart_data' },
  { slug: 'order-reports-chart-data', parent: '/order-reports-data', container: '.chart_data' },
];

const COMBOS = arg('combos', 'light-en,dark-en,light-ar,dark-ar')
  .split(',').map((s) => s.trim()).filter(Boolean)
  .map((name) => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
  });

const DARK_BODY_BG = 'rgb(34, 36, 44)';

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

/* The compositing text-node walk. Same instrument as the control-views measurement. */
const SCAN = (rootSelector) => {
  const root = document.querySelector(rootSelector);
  if (!root) return { ok: false, why: rootSelector + ' is not in the document' };

  const parse = (s) => (s.match(/[\d.]+/g) || []).map(Number);

  const paintedBg = (el) => {
    const L = [];
    for (let e = el; e; e = e.parentElement) {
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

  const clippedAway = (cs) => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '')
    || (cs.clipPath || '') === 'circle(0px)';

  const indentedAway = (el, cs) => {
    const indent = parseFloat(cs.textIndent);
    if (!Number.isFinite(indent) || indent >= 0) return false;
    return Math.abs(indent) >= Math.max(el.getBoundingClientRect().width, 1);
  };

  const inDebugBar = (el) => !!el.closest('.phpdebugbar, #phpdebugbar, .phpdebugbar-openhandler');

  const visible = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) <= 0.05) return false;
    if (clippedAway(cs) || indentedAway(el, cs)) return false;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) return false;
    if (inDebugBar(el)) return false;
    return true;
  };

  const signature = (el) => {
    const cls = (el.className || '').toString().trim().replace(/\s+/g, '.');
    return el.tagName.toLowerCase() + (cls ? '.' + cls.slice(0, 60) : '');
  };

  const findings = [];
  let textMeasured = 0;
  let worst = null;

  for (const el of root.querySelectorAll('*')) {
    if (inDebugBar(el)) continue;
    const cs = getComputedStyle(el);
    const ownText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim());
    if (!ownText || !visible(el)) continue;

    const fg = parse(cs.color).slice(0, 3);
    if (fg.length !== 3) continue;

    const bg = paintedBg(el);
    const size = parseFloat(cs.fontSize);
    const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
    const n = ratio(fg, bg);
    textMeasured++;

    if (!worst || n / floor < worst.margin) {
      worst = { margin: n / floor, ratio: Number(n.toFixed(3)), floor, sig: signature(el),
        sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 40) };
    }

    if (n < floor) {
      findings.push({
        fg: 'rgb(' + fg.join(',') + ')', bg: 'rgb(' + bg.join(',') + ')',
        ratio: Number(n.toFixed(3)), floor, sig: signature(el),
        sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 44),
      });
    }
  }

  return { ok: true, textMeasured, worst, innerTextLen: (root.innerText || '').trim().length, findings };
};

(async () => {
  if (!FRAGS) {
    console.error('PRECONDITION: --frag-dir must hold frag-<slug>-<lang>.html for each body and '
      + 'language, fetched from a MySQL-backed server. See this file\'s docblock.');
    process.exit(2);
  }

  const markup = {};
  for (const body of BODIES) {
    for (const lang of ['en', 'ar']) {
      const file = path.join(FRAGS, `frag-${body.slug}-${lang}.html`);
      if (!fs.existsSync(file)) {
        console.error(`PRECONDITION: ${file} is missing.`);
        process.exit(2);
      }
      markup[`${body.slug}-${lang}`] = fs.readFileSync(file, 'utf8');
    }
  }

  if (OUT) fs.mkdirSync(OUT, { recursive: true });

  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const cells = [];
  const premiseFailures = [];
  const offOrigin = new Map();

  for (const combo of COMBOS) {
    const written = setState(combo.theme, combo.dir, combo.lang);
    console.log(`\n=== ${combo.name} (theme=${combo.theme} dir=${combo.dir} lang=${combo.lang}) ===`);
    console.log('    state: ' + written);

    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.route('**/*', (route) => {
      const u = route.request().url();
      if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
      try { const h = new URL(u).origin; offOrigin.set(h, (offOrigin.get(h) || 0) + 1); } catch (e) { /* ignore */ }
      return route.abort();
    });

    const page = await ctx.newPage();
    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }).catch(() => null),
      page.click('button[type="submit"]'),
    ]);

    /*
     * THE INSTRUMENT'S OWN NEGATIVE CONTROL, in every combination before any cell. "0 findings
     * over 464 text nodes" and "0 findings because the walk measured nothing it could fail" print
     * identically, and this project has recorded that false reading often enough that an unproven
     * clean run is not evidence. A known-bad 1.6:1 pair is injected into the first parent screen's
     * own container and scanned there; the walk must report it. If it does not, the arm that would
     * have caught a real failure is inert and THE WHOLE RUN IS VOID rather than clean.
     */
    await page.goto(BASE + BODIES[0].parent, { waitUntil: 'load' }).catch(() => null);
    const control = await page.evaluate((sel) => {
      const host = document.querySelector(sel);
      if (!host) return null;
      /*
       * THE CONTROL IS WRAPPED, AND THE FIRST DRAFT WAS NOT -- it reported INERT in all four
       * combinations and the walk was fine. `SCAN` iterates `root.querySelectorAll('*')`, which
       * never includes the root element itself, so scanning a root that IS the offending element
       * measures only its descendants and there were none. The real cells are unaffected because
       * their root is the `.chart_data` CONTAINER and the text sits beneath it -- but a control
       * that cannot fail is worse than no control, and this one said so.
       */
      host.innerHTML = '<div data-ss-chart-control="1"><p style="background:#767676;'
        + 'color:#8a8a8a;font-size:14px;padding:8px">known-bad control text</p></div>';
      return true;
    }, BODIES[0].container);

    if (control) {
      const verdict = await page.evaluate(SCAN, '[data-ss-chart-control]');
      const caught = verdict.ok && verdict.findings.length > 0;
      console.log('    instrument negative control: ' + (caught ? 'CAUGHT' : 'INERT'));
      if (!caught) {
        premiseFailures.push(`${combo.name} INSTRUMENT: the known-bad 1.6:1 control was not caught, `
          + 'so this run proves nothing about the chart bodies');
      }
    } else {
      premiseFailures.push(`${combo.name} INSTRUMENT: the control could not be placed -- `
        + BODIES[0].container + ' was not on ' + BODIES[0].parent);
    }

    for (const body of BODIES) {
      const resp = await page.goto(BASE + body.parent, { waitUntil: 'load' }).catch(() => null);
      await page.waitForTimeout(900);

      const observed = await page.evaluate((sel) => ({
        route: location.pathname,
        dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
        htmlDir: document.documentElement.getAttribute('dir'),
        bodyBg: getComputedStyle(document.body).backgroundColor,
        debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
        containers: document.querySelectorAll(sel).length,
      }), body.container);

      const bad = [];
      const status = resp ? resp.status() : 0;
      if (status !== 200) bad.push('HTTP ' + status);
      if (observed.route !== body.parent) bad.push('landed on ' + observed.route);
      if (combo.theme === 'dark') {
        if (observed.dataSsTheme !== 'dark') bad.push('data-ss-theme=' + observed.dataSsTheme);
        if (observed.bodyBg !== DARK_BODY_BG) bad.push('bodyBg=' + observed.bodyBg);
      } else if (observed.dataSsTheme === 'dark') {
        bad.push('data-ss-theme=dark on a light pass');
      }
      if (observed.htmlDir !== combo.dir) bad.push('dir=' + observed.htmlDir);
      if (observed.debugbarRoots !== 0) bad.push('APP_DEBUG is ON: ' + observed.debugbarRoots + ' root(s)');
      if (observed.containers < 1) bad.push('no ' + body.container + ' on ' + body.parent);

      if (bad.length) {
        premiseFailures.push(`${combo.name} ${body.slug}: ${bad.join(' | ')}`);
        console.log('  ' + body.slug.padEnd(26) + 'PREMISE FAILED: ' + bad.join(' | '));
        continue;
      }

      /* THE PRODUCT'S OWN METHOD: `$('.chart_data').html(data.html)`. */
      const shape = await page.evaluate(([sel, html]) => {
        const host = document.querySelector(sel);
        host.innerHTML = html;
        host.setAttribute('data-ss-chart-probe', '1');
        return { textLen: (host.innerText || '').trim().length, children: host.children.length };
      }, [body.container, markup[`${body.slug}-${combo.lang}`]]);

      if (shape.textLen < 1 || shape.children < 1) {
        premiseFailures.push(`${combo.name} ${body.slug}: the injected fragment rendered no text `
          + `(${shape.textLen} chars, ${shape.children} children) -- a cell that measures nothing `
          + 'reads clean for the wrong reason');
        console.log('  ' + body.slug.padEnd(26) + 'PREMISE FAILED: fragment rendered nothing');
        continue;
      }

      const a = await page.evaluate(SCAN, '[data-ss-chart-probe]');
      if (!a.ok) {
        premiseFailures.push(`${combo.name} ${body.slug}: ${a.why}`);
        continue;
      }

      cells.push({ combo: combo.name, body: body.slug, parent: body.parent, ...a });
      console.log('  ' + body.slug.padEnd(26)
        + 'text=' + String(a.textMeasured).padStart(3)
        + ' | innerText=' + String(a.innerTextLen).padStart(5)
        + ' | worst ' + (a.worst ? a.worst.ratio + ':1/' + a.worst.floor : '-')
        + ' | FINDINGS ' + a.findings.length);
      a.findings.forEach((f) => console.log('        ' + f.ratio + ':1 (needs ' + f.floor + ')  '
        + f.fg + ' on ' + f.bg + '  ' + f.sig + '  "' + f.sample + '"'));
    }

    await ctx.close();
  }

  setState('light', 'ltr', 'en');
  await browser.close();

  const findings = cells.reduce((n, c) => n + c.findings.length, 0);
  const text = cells.reduce((n, c) => n + c.textMeasured, 0);

  console.log('\n================ RESULT ================');
  console.log('APP_DEBUG               off (asserted per cell: phpdebugbar roots must be 0)');
  console.log('instrument              proved per combination against a known-bad 1.6:1 pair');
  console.log('chart bodies            ' + BODIES.length + ' (fragment producers, injected into');
  console.log('                        their parent screen\'s own .chart_data container)');
  console.log('combinations            ' + COMBOS.length + ' (' + COMBOS.map((c) => c.name).join(', ') + ')');
  console.log('cells measured          ' + cells.length + ' of ' + (COMBOS.length * BODIES.length));
  console.log('premise failures        ' + premiseFailures.length);
  premiseFailures.forEach((f) => console.log('   ! ' + f));
  console.log('POPULATION MEASURED     ' + text + ' text nodes  <- "0 findings" means 0 OF THIS');
  console.log('contrast findings       ' + findings);

  const tightest = cells.filter((c) => c.worst).sort((x, y) => x.worst.margin - y.worst.margin)[0];
  if (tightest) {
    console.log('tightest margin         ' + tightest.worst.ratio + ':1 against a '
      + tightest.worst.floor + ' floor, in ' + tightest.combo + ' ' + tightest.body
      + '  (' + tightest.worst.sig + ')');
  }
  for (const [host, n] of offOrigin) {
    console.log('off-origin aborted      ' + host + ' x' + n);
  }

  if (OUT) {
    fs.writeFileSync(path.join(OUT, 'measurements.json'),
      JSON.stringify({ base: BASE, bodies: BODIES, combos: COMBOS.map((c) => c.name),
        premiseFailures, cells, offOrigin: [...offOrigin.entries()] }, null, 2) + '\n');
  }

  const ok = !premiseFailures.length && !findings && cells.length === COMBOS.length * BODIES.length;
  console.log(ok ? 'PASS' : 'FAIL');
  process.exit(ok ? 0 : 1);
})();
