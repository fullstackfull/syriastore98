/**
 * D-25 + P05-16 -- THE SHARED ADMIN CHROME, MEASURED ON MERCHANT SCREENS IN FOUR COMBINATIONS.
 * =================================================================================================
 *
 * `tests/Support/bin/measure-superadmin-premium-live.cjs` is the committed instrument for this
 * project and it is what produced the 22-finding inventory the owner decided on. It signs in as
 * the PLATFORM OPERATOR and walks 27 operator surfaces. Both fixes in this slice are in chrome
 * that `resources/views/layouts/app.blade.php` renders on EVERY merchant screen as well, so the
 * operator run measures one side of the blast radius and says nothing about the other.
 *
 * THIS IS THE SAME INSTRUMENT POINTED AT THE MERCHANT. It is not a new algorithm: the compositing
 * `paintedBg` walk, the WCAG `lum`/`ratio` pair, the `visible` predicate including the
 * BY-ANCESTOR `.phpdebugbar` exclusion, the text/control/icon split and the `isControlElement`
 * yield rule are reused in substance from that file, so a number here is the same KIND of number
 * as one there. Three things are ADDED, each because this slice needs it:
 *
 *  1. THE PRINCIPAL IS A FLAG. The operator harness hard-codes `operator@example.test`; the
 *     merchant's chrome takes a different branch (`layouts/app.blade.php` reads
 *     `getAdminAllSetting()` for type `admin` and `getSuperAdminAllSetting()` otherwise), so an
 *     operator run cannot stand in for a merchant one.
 *
 *  2. A TARGET-SIZE CENSUS, SCOPED TO THE SHARED CHROME AND REPORTED PER NAMED CONTROL.
 *     P05-16's three controls are the sidebar search, the rail toggle and the breadcrumb link.
 *     CLAUDE.md records a measured failure that this is written against: "a mutation dropping one
 *     component's 44px target survived because another component had the same rule". So this does
 *     NOT report an aggregate "n small targets" -- it reports EACH of the three named controls by
 *     its own selector, with its own box, on every surface, and a general census of the rest of
 *     the chrome beside them. A number that moves can be attributed to a control.
 *
 *  3. THE REPOSITORY ROOT IS A FLAG, AND THAT IS NOT A CONVENIENCE.
 *     `docs/development/phase-2.5/tools/audit-merchant-screens.cjs` hard-codes
 *     `REPO = '/home/user/syriastore98'`, so running it from a git worktree writes the preview
 *     state into ANOTHER checkout's fixture -- or, where that fixture does not exist, fails while
 *     looking like a harness problem. Every path here derives from `--repo`, default: this file's
 *     own repository, resolved from __dirname.
 *
 * PREMISES, every one of which fails loudly rather than silently:
 *   - `data-ss-theme`, the host dark sheet in `#main-style-link` and a body background of exactly
 *     rgb(34,36,44) for a dark pass; none of the three for a light pass. The admin theme is a
 *     SETTING, not `prefers-color-scheme`, so Playwright's `colorScheme` emulation changes nothing
 *     and would produce two identical "light" captures.
 *   - the landed URL equals the requested one. A screen the principal cannot open answers HTTP 200
 *     with the PREVIOUS page fully rendered (`redirect()->back()`), which a status assertion
 *     photographs as the screen.
 *   - `APP_DEBUG` is observed, not assumed: the number of `.phpdebugbar` roots in the document is
 *     reported per surface and a non-zero count is a PREMISE FAILURE, because with the bar on the
 *     harness files phantom findings on `span.phpdebugbar-badge` at 3.89:1 and the count of them
 *     is however many badges the bar happens to show.
 *
 * NEITHER THE 4.5:1 FLOOR NOR THE 44px FLOOR MAY BE RELAXED TO MAKE A RUN PASS.
 *
 * usage:
 *   node measure-shared-chrome.cjs [--email merchant@example.test] [--out <dir>]
 *        [--combos light-en,dark-en,light-ar,dark-ar] [--surfaces /a,/b] [--repo <path>]
 *
 * exit 0 only when every premise held, no contrast floor was breached and no named chrome control
 * is under the 44px floor.
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };
const has = (k) => argv.includes('--' + k);

/* Five directories up from docs/development/phase-6/evidence/<slice>/ is the repository root. */
const REPO = path.resolve(arg('repo', path.join(__dirname, '../../../../..')));
const STATE_TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const BASE = arg('base', 'http://127.0.0.1:8899');
const EMAIL = arg('email', 'merchant@example.test');
const PASSWORD = arg('password', 'password');
const OUT = arg('out', null);
const SHOTS = has('shots') || !!OUT;
const SKIP_STATE = has('skip-state');

/*
 * THE SURFACE LIST. Merchant screens that between them render every shape of the shared chrome:
 * an ACTIVE top-level sidebar item (the `D-25` pair's own carrier), a sidebar item with no active
 * ancestor, a breadcrumb with one link and a breadcrumb with three, a `.btn-primary` on the page
 * (the same `D-25` pair a third time, measured on the merchant side and absent from the operator's
 * 27), a design-system `.ss-btn--primary` on the CYAN fill that must NOT move, and the settings
 * hub whose tab rail is the second of the two `D-25` selectors.
 *
 * `/profile` carries `a.list-group-item.list-group-item-action.active` -- the "settings tab rail"
 * of the owner's decision text, which is the exact selector the operator run's grouped census
 * names beside `span.dash-mtext`.
 */
const SURFACES = (arg('surfaces', [
  '/dashboard',
  '/order',
  '/product-list',
  '/product',
  '/customer',
  '/finance',
  '/product-brand',
  '/profile',
  '/setting',
  '/stock-reports',
].join(','))).split(',').map(s => s.trim()).filter(Boolean);

/*
 * `/coupons` AND `/support-ticket` WERE ON THIS LIST AND ARE NOT, AND THE REASON IS MEASURED
 * RATHER THAN A JUDGEMENT. Both answer **HTTP 404** on this fixture -- the modules behind them do
 * not register their routes without an `add_on_managers` row, which CLAUDE.md records -- and a 404
 * page renders NO admin chrome at all: `dir` null, `data-ss-theme` null, body background
 * rgba(0,0,0,0), `#main-style-link` absent. On the first run they therefore produced 8 premise
 * failures out of 40 cells, which is the CORRECT outcome for a navigation and the wrong QUESTION.
 * They are UNMEASURABLE here, not clean, and they are replaced by two surfaces that render the
 * chrome (`/finance`, `/product-brand`) rather than quietly dropped to make a count look whole.
 */

const COMBOS = arg('combos', 'light-en,dark-en,light-ar,dark-ar')
  .split(',').map(s => s.trim()).filter(Boolean)
  .map(name => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
  });

/* MEASURED, not chosen: the host's dark sheet sets this on <body>. Asserting it is what separates
   a dark capture from a light one wearing a dark label. */
const DARK_BODY_BG = 'rgb(34, 36, 44)';

/* WCAG 2.5.5 / the project's own floor, recorded in `audit-merchant-screens.cjs` and in the
   owner's decision text. NOT a variable a run may lower. */
const TARGET_FLOOR = 44;

/* The three controls P05-16 names, each by its own selector so one cannot mask another. */
const NAMED_TARGETS = [
  ['sidebar search', '#sideBarsearch'],
  ['rail toggle', '#vertical-nav-toggle'],
  ['breadcrumb link', 'a.ss-breadcrumb__link'],
];

const phpEnv = {
  ...process.env,
  APP_ENV: 'local',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
  CACHE_STORE: 'file',
};

function setState(combo) {
  if (SKIP_STATE) {
    return '(--skip-state: NOTHING WAS WRITTEN; this run is deliberately mislabelled)';
  }
  return execFileSync('php', [STATE_TOOL, '1', combo.theme, combo.dir, combo.lang, EMAIL],
    { env: phpEnv, encoding: 'utf8' }).trim();
}

/* ------------------------------------------------------------------------------------------------
 * The in-page walk. Compositing and WCAG parts reused in substance from
 * tests/Support/bin/measure-superadmin-premium-live.cjs, which took them from
 * docs/development/phase-2.5/tools/census-low-contrast-text.cjs.
 * ---------------------------------------------------------------------------------------------- */
const SCAN = (cfg) => {
  const parse = s => (s.match(/[\d.]+/g) || []).map(Number);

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

  const lum = c => {
    const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  };
  const ratio = (a, b) => {
    const x = lum(a), y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  };

  const clippedAway = cs => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '')
    || (cs.clipPath || '') === 'circle(0px)';

  const signature = (el) => {
    const cls = (el.className || '').toString().trim().replace(/\s+/g, '.');
    return el.tagName.toLowerCase() + (cls ? '.' + cls.slice(0, 60) : '');
  };

  const visible = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) <= 0.05) return false;
    if (clippedAway(cs)) return false;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) return false;
    /* BY ANCESTOR, not by the element's own class: the badge is a descendant of the bar and the
       bar's own panels carry neither class. The control is APP_DEBUG=false; this is the second
       line of defence so a debug-on instance cannot quietly inflate the inventory. */
    if (el.closest('.phpdebugbar, #phpdebugbar, .phpdebugbar-openhandler')) return false;
    return true;
  };

  const findings = [];
  const controls = [];
  const icons = [];

  for (const el of document.querySelectorAll('*')) {
    const cs = getComputedStyle(el);

    /* A button with a bare text label qualifies for both walks; counting it twice inflates every
       total. The control walk is the better reading of a control, so the text walk yields it. */
    const isControlElement = (/^(button|a|input)$/i.test(el.tagName) || el.getAttribute('role') === 'button')
      && /(^|\s)(btn|ss-btn)(\s|-|$)/.test((el.className || '').toString());

    const ownText = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
    if (ownText && !isControlElement && visible(el)) {
      const fg = parse(cs.color).slice(0, 3);
      if (fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        if (n < floor) {
          findings.push({
            kind: 'text',
            fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor,
            sig: signature(el),
            sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 40),
          });
        }
      }
    }

    if (isControlElement && visible(el)) {
      const label = (el.tagName.toLowerCase() === 'input' ? (el.value || '') : (el.innerText || ''))
        .trim().replace(/\s+/g, ' ');
      const fg = parse(cs.color).slice(0, 3);

      if (label && fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        controls.push({
          sig: signature(el), fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
          ratio: Number(n.toFixed(2)), floor, label: label.slice(0, 40), pass: n >= floor,
        });
      }

      /* An icon-only control has no text node in either walk; the glyph inherits the button's ink
         against the button's fill. Floor 3:1 -- WCAG 1.4.11 non-text, a WEAKER test than the one
         applied to labels, and 2.58:1 fails it too. */
      if (!label && fg.length === 3) {
        const glyph = el.querySelector('i[class], svg, span[class*="icon"]');
        if (glyph) {
          const gfg = parse(getComputedStyle(glyph).color).slice(0, 3);
          const use = gfg.length === 3 ? gfg : fg;
          const bg = paintedBg(el);
          const n = ratio(use, bg);
          icons.push({
            sig: signature(el), fg: `rgb(${use.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor: 3,
            label: (el.getAttribute('aria-label') || el.getAttribute('title')
              || el.getAttribute('data-bs-original-title') || '(unnamed)').trim().slice(0, 40),
            pass: n >= 3,
          });
        }
      }
    }
  }

  /* ---------------- the target census, per named control ----------------
     Reported one row PER MATCHING ELEMENT with its own selector, never as an aggregate: a count
     of "n small targets" cannot say which control moved, and this project has a measured case of
     a target-size mutation surviving because a different component carried the same rule. */
  const targets = [];
  for (const [name, selector] of cfg.namedTargets) {
    const list = [...document.querySelectorAll(selector)].filter(visible);
    if (!list.length) { targets.push({ name, selector, absent: true }); continue; }
    list.forEach((el, i) => {
      const r = el.getBoundingClientRect();
      const cs = getComputedStyle(el);
      targets.push({
        name, selector, index: i,
        w: Math.round(r.width * 100) / 100,
        h: Math.round(r.height * 100) / 100,
        minW: cs.minWidth, minH: cs.minHeight,
        pad: cs.padding, display: cs.display,
        label: (el.getAttribute('aria-label') || el.getAttribute('title')
          || (el.innerText || '').trim()).replace(/\s+/g, ' ').slice(0, 28),
        pass: r.width >= cfg.floor - 0.5 && r.height >= cfg.floor - 0.5,
      });
    });
  }

  /* The rest of the shared chrome beside them, so a repair cannot be claimed on three controls
     while the chrome around them is worse. Scoped to the two shared regions the layout renders
     (`.dash-sidebar`, the page header), never the page body: a merchant screen's own grid is not
     this slice's subject and counting it would bury the three controls in noise. */
  const chromeSmall = [];
  for (const region of ['.dash-sidebar', '.dash-content .page-header']) {
    const root = document.querySelector(region);
    if (!root) continue;
    for (const el of root.querySelectorAll('a[href], button, input:not([type=hidden]), select, [role=button]')) {
      if (!visible(el)) continue;
      const r = el.getBoundingClientRect();
      if (r.width >= cfg.floor - 0.5 && r.height >= cfg.floor - 0.5) continue;
      chromeSmall.push({
        region, sig: signature(el),
        w: Math.round(r.width), h: Math.round(r.height),
        label: (el.getAttribute('aria-label') || el.getAttribute('title')
          || (el.innerText || '').trim()).replace(/\s+/g, ' ').slice(0, 28),
      });
    }
  }

  const bodyCs = getComputedStyle(document.body);
  const mainStyle = document.getElementById('main-style-link');

  return {
    premise: {
      dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
      htmlDir: document.documentElement.getAttribute('dir'),
      htmlLang: document.documentElement.getAttribute('lang'),
      bodyBg: bodyCs.backgroundColor,
      mainStyleHref: mainStyle ? (mainStyle.getAttribute('href') || '') : null,
      debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
    },
    tokens: {
      themeColor: (bodyCs.getPropertyValue('--theme-color') || '').trim(),
      onBrand: (getComputedStyle(document.documentElement).getPropertyValue('--ss-on-brand') || '').trim(),
      onbrand: (getComputedStyle(document.documentElement).getPropertyValue('--ss-onbrand') || '').trim(),
      ssBrand: (getComputedStyle(document.documentElement).getPropertyValue('--ss-brand') || '').trim(),
    },
    findings, controls, icons, targets, chromeSmall,
    counts: {
      btnPrimary: document.querySelectorAll('.btn-primary').length,
      ssBtnPrimary: document.querySelectorAll('.ss-btn--primary').length,
      activeNavItems: document.querySelectorAll('.dash-navbar > .dash-item.active > .dash-link').length,
      activeTabRail: document.querySelectorAll('.dash-content .list-group-item-action.active').length,
    },
  };
};

/* ---------------------------------------------------------------------------------------------- */

(async () => {
  if (OUT) fs.mkdirSync(OUT, { recursive: true });

  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const premiseFailures = [];
  const reachFailures = [];
  const contrast = [];
  const targetFailures = [];
  const shots = [];
  let measured = 0;
  const perSurface = new Map();

  for (const combo of COMBOS) {
    const written = setState(combo);
    console.log(`\n=== ${combo.name}  (theme=${combo.theme} dir=${combo.dir} lang=${combo.lang}) ===`);
    console.log(`    state: ${written}`);

    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await ctx.newPage();
    /* Off-origin assets are blocked, not merely unused: a CDN font or script that half-loads
       changes metrics, and a measurement that depended on it is not safe. */
    const offOrigin = new Map();
    await page.route('**/*', (route) => {
      const u = route.request().url();
      if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
      try {
        const host = new URL(u).origin;
        offOrigin.set(host, (offOrigin.get(host) || 0) + 1);
      } catch (e) { /* not a URL we can name */ }
      return route.abort();
    });

    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', EMAIL);
    await page.fill('input[name="password"]', PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'networkidle' }).catch(() => null),
      page.click('button[type="submit"]'),
    ]);

    for (const uri of SURFACES) {
      const resp = await page.goto(BASE + uri, { waitUntil: 'networkidle' }).catch(() => null);
      await page.waitForTimeout(500);

      const landed = new URL(page.url()).pathname;
      const status = resp ? resp.status() : 0;
      /* A 404 renders no admin chrome at all, so every premise about the chrome fails -- which
         reads as a broken harness rather than as an absent route. The STATUS is the honest
         reading, and it is checked before the premises so the two cannot be confused. */
      if (landed !== uri || status >= 400 || status === 0) {
        reachFailures.push(`${combo.name} ${uri} -> HTTP ${status || 'ERR'} landed on ${landed}`);
        console.log(`  ${uri.padEnd(34)} UNREACHABLE: HTTP ${status || 'ERR'}, landed on ${landed}`);
        continue;
      }

      const a = await page.evaluate(SCAN, { namedTargets: NAMED_TARGETS, floor: TARGET_FLOOR });

      /* --- premises --- */
      const want = combo.theme === 'dark';
      const p = a.premise;
      const bad = [];
      if (want) {
        if (p.dataSsTheme !== 'dark') bad.push(`data-ss-theme=${p.dataSsTheme}`);
        if (p.bodyBg !== DARK_BODY_BG) bad.push(`bodyBg=${p.bodyBg}`);
        if (!/style-dark\.css/.test(p.mainStyleHref || '')) bad.push(`mainStyle=${p.mainStyleHref}`);
      } else {
        if (p.dataSsTheme === 'dark') bad.push(`data-ss-theme=dark on a light pass`);
        if (p.bodyBg === DARK_BODY_BG) bad.push(`dark bodyBg on a light pass`);
        if (/style-dark\.css/.test(p.mainStyleHref || '')) bad.push(`dark sheet on a light pass`);
      }
      if (p.htmlDir !== combo.dir) bad.push(`dir=${p.htmlDir}`);
      if (p.debugbarRoots !== 0) bad.push(`APP_DEBUG is ON: ${p.debugbarRoots} phpdebugbar root(s)`);
      if (bad.length) {
        premiseFailures.push(`${combo.name} ${uri}: ${bad.join(' | ')}`);
        console.log(`  ${uri.padEnd(34)} PREMISE FAILED: ${bad.join(' | ')}`);
        continue;
      }
      measured++;

      const textFail = a.findings.length;
      const ctlFail = a.controls.filter(c => !c.pass).length;
      const iconFail = a.icons.filter(c => !c.pass).length;
      const tgtFail = a.targets.filter(t => !t.absent && !t.pass);

      a.findings.forEach(f => contrast.push({ combo: combo.name, uri, ...f }));
      a.controls.filter(c => !c.pass).forEach(f => contrast.push({ combo: combo.name, uri, kind: 'control', ...f }));
      a.icons.filter(c => !c.pass).forEach(f => contrast.push({ combo: combo.name, uri, kind: 'icon', ...f }));
      tgtFail.forEach(t => targetFailures.push({ combo: combo.name, uri, ...t }));

      perSurface.set(`${uri}|${combo.name}`, { textFail, ctlFail, iconFail, tgt: a.targets });

      console.log(`  ${uri.padEnd(34)} theme=${p.dataSsTheme} dir=${p.htmlDir} | text-fail=${textFail} control-fail=${ctlFail}/${a.controls.length} icon-fail=${iconFail}/${a.icons.length} | target-fail=${tgtFail.length} | .btn-primary=${a.counts.btnPrimary} .ss-btn--primary=${a.counts.ssBtnPrimary} nav-active=${a.counts.activeNavItems} tab-rail-active=${a.counts.activeTabRail}`);
      if (a.tokens.themeColor) {
        console.log(`        tokens  --theme-color=${a.tokens.themeColor}  --ss-on-brand=${a.tokens.onBrand}  --ss-onbrand=${a.tokens.onbrand}  --ss-brand=${a.tokens.ssBrand}`);
      }
      a.findings.forEach(f => console.log(`        TEXT  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.sample}"`));
      a.controls.filter(c => !c.pass).forEach(f => console.log(`        CTRL  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.label}"`));
      a.icons.filter(c => !c.pass).forEach(f => console.log(`        ICON  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.label}"`));
      a.targets.forEach(t => {
        if (t.absent) { console.log(`        TGT   ${t.name.padEnd(16)} ABSENT on this surface (${t.selector})`); return; }
        console.log(`        TGT   ${t.name.padEnd(16)} ${String(t.w)}x${String(t.h)} ${t.pass ? 'ok' : `UNDER ${TARGET_FLOOR}px`}  ${t.selector}  "${t.label}"`);
      });
      a.chromeSmall.slice(0, 8).forEach(s => console.log(`        chrome-small  ${s.region} ${s.sig} ${s.w}x${s.h} "${s.label}"`));

      if (SHOTS && OUT) {
        const safe = uri.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';
        const file = path.join(OUT, `${safe}__${combo.name}.png`);
        await page.screenshot({ path: file, fullPage: true });
        const sha = crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex').slice(0, 16);
        shots.push({ uri, combo: combo.name, file: path.basename(file), sha });
      }
    }

    if (offOrigin.size) {
      console.log('    off-origin aborted: ' + [...offOrigin.entries()].map(([h, n]) => `${h} x${n}`).join(', '));
    }
    await ctx.close();
  }

  /* Restore the fixture to a known state for whatever runs next, for the principal driven here. */
  if (!SKIP_STATE) setState({ theme: 'light', dir: 'ltr', lang: 'en', name: 'restore' });

  console.log('\n================ GROUPED CENSUS (colour, background, theme) ================\n');
  const groups = new Map();
  for (const f of contrast) {
    const theme = f.combo.startsWith('dark') ? 'DARK ' : 'LIGHT';
    const key = `${theme}|${(f.kind || 'text').toUpperCase()}|${f.fg} on ${f.bg}|${f.ratio}|${f.floor}`;
    if (!groups.has(key)) groups.set(key, { n: 0, surfaces: new Set(), sigs: new Set(), samples: new Set() });
    const g = groups.get(key);
    g.n++; g.surfaces.add(f.uri); g.sigs.add(f.sig);
    if (f.sample || f.label) g.samples.add(f.sample || f.label);
  }
  if (!groups.size) console.log('(none)');
  for (const [key, g] of groups) {
    const [theme, kind, pair, ratio, floor] = key.split('|');
    console.log(`${theme} ${kind.padEnd(7)} ${pair}  ${ratio}:1 (needs ${floor})  x${g.n} on ${g.surfaces.size} surfaces`);
    console.log(`      surfaces: ${[...g.surfaces].join(' ')}`);
    console.log(`      selectors: ${[...g.sigs].join(' | ')}`);
    console.log(`      e.g.: ${[...g.samples].slice(0, 4).map(s => `"${s}"`).join(' ')}`);
    console.log('');
  }

  console.log('================ NAMED CHROME TARGETS (per control, never aggregated) ================\n');
  const tgtGroups = new Map();
  for (const [key, row] of perSurface) {
    const [uri, combo] = key.split('|');
    for (const t of row.tgt) {
      if (t.absent) continue;
      const k = `${t.name}|${t.w}x${t.h}|${t.pass ? 'ok' : 'UNDER'}`;
      if (!tgtGroups.has(k)) tgtGroups.set(k, { n: 0, surfaces: new Set(), combos: new Set(), selector: t.selector });
      const g = tgtGroups.get(k);
      g.n++; g.surfaces.add(uri); g.combos.add(combo);
    }
  }
  for (const [k, g] of [...tgtGroups.entries()].sort()) {
    const [name, box, verdict] = k.split('|');
    console.log(`${name.padEnd(17)} ${box.padEnd(14)} ${verdict.padEnd(6)} x${g.n} on ${g.surfaces.size} surfaces, ${g.combos.size} combos   ${g.selector}`);
  }

  if (shots.length) {
    console.log('\n================ CAPTURES (sha256 prefix) ================');
    shots.forEach(s => console.log(`  ${s.sha}  ${s.file}`));
    const bySurface = new Map();
    shots.forEach(s => {
      if (!bySurface.has(s.uri)) bySurface.set(s.uri, new Set());
      bySurface.get(s.uri).add(s.sha);
    });
    for (const [uri, set] of bySurface) {
      if (set.size !== COMBOS.length) {
        console.log(`  ! ${uri}: ${set.size} distinct captures for ${COMBOS.length} combinations -- two combinations rendered identically, which is evidence of a broken harness`);
      }
    }
  }

  console.log('\n================ RESULT ================');
  console.log(`principal               ${EMAIL}`);
  console.log(`surfaces requested      ${SURFACES.length}`);
  console.log(`combinations            ${COMBOS.length} (${COMBOS.map(c => c.name).join(', ')})`);
  console.log(`measured (surface x combo) ${measured} of ${SURFACES.length * COMBOS.length}`);
  console.log(`premise failures        ${premiseFailures.length}`);
  premiseFailures.forEach(f => console.log(`   ! ${f}`));
  console.log(`unreachable             ${reachFailures.length}`);
  reachFailures.forEach(f => console.log(`   ! ${f}`));
  console.log(`contrast findings       ${contrast.length} in ${groups.size} groups`);
  console.log(`target findings         ${targetFailures.length}`);

  const ok = !premiseFailures.length && !reachFailures.length && !contrast.length && !targetFailures.length;
  console.log(ok ? 'PASS' : `FAIL (${premiseFailures.length} premise, ${reachFailures.length} unreachable, ${contrast.length} contrast, ${targetFailures.length} target)`);

  await browser.close();
  process.exit(ok ? 0 : 1);
})();
