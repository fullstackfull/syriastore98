/**
 * `CTRL-001` / `CTRL-002` / `CTRL-003` — THE THREE CONTROL VIEWS, MEASURED, WITH THEIR POPULATIONS.
 * =================================================================================================
 *
 * `CTRL-001`'s next action: *"Run the compositing contrast harness over the three control views
 * with `APP_DEBUG` off, in all four combinations, because the colour claim behind them is a source
 * census and not a measurement."* The three, from
 * `tests/Unit/Control/FeatureControlMessagesAreDeclaredTest`'s own list:
 *
 *     resources/views/platform/feature_control.blade.php          GET /platform/feature-control
 *     resources/views/platform/maintenance.blade.php              GET /platform/maintenance
 *     resources/views/components/ss/maintenance-notice.blade.php  a COMPONENT on all 334 screens
 *
 * `measure-superadmin-premium-live.cjs` measures the first two. This file exists for two reasons
 * that one cannot cover.
 *
 * ONE: IT REPORTS THE POPULATION, so "0 findings" means "0 OF N". The operator harness prints
 * failures and not totals, so a clean run and a run that measured nothing print the same thing —
 * which is this project's most repeated false reading, and on these two screens it is a live risk
 * rather than a theoretical one: the acceptance claim rests on a run whose own output cannot
 * distinguish them.
 *
 * TWO: THE THIRD VIEW RENDERS NOTHING, CORRECTLY, AND SO CANNOT BE NAVIGATED TO. Its docblock:
 * *"RENDERS ABSOLUTELY NOTHING WHEN THERE IS NOTHING LIVE, and that is the first requirement
 * rather than a nicety"* — it is included from `layouts/app.blade.php` on all 334 merchant
 * screens, so an empty wrapper would be a layout change to every one of them. The dev fixture
 * holds ZERO announcements, so on every screen in every combination it contributes no element at
 * all, and a contrast run over it reports "0 findings" having measured nothing.
 *
 * AND SEEDING THE FIXTURE IS NOT AVAILABLE. `database/p2dev.sqlite` here is this worktree's own
 * file and `prem-before`'s is a SYMLINK TO IT (measured 2026-12-01, same inode 3506218), so a
 * published announcement would put a banner on all 334 merchant screens in both of this lane's
 * trees — the read-only historical checkout that is the before/after baseline included. It does
 * NOT reach other lanes: `comm`, `store` and `supp` each hold an independent copy. The first draft
 * of this comment said it did, which overstated the hazard; the reason not to seed it stands
 * without that. So `render-maintenance-notice-markup.php` renders the component's REAL output against a
 * THROWAWAY COPY of the database, and this file injects that markup into the real `.dash-content`
 * of a real admin page: real page, real stylesheets, real load order, real ancestor chain, only
 * the element under test placed there. The same instrument as the `a.alert-link` cascade
 * measurement, and the same reason.
 *
 * PREMISES, every one fatal to the cell and printed:
 *   - the landed path equals the requested one (an operator without the role gets
 *     `redirect()->back()` at HTTP 200, and the run then measures the PREVIOUS page);
 *   - `data-ss-theme`, the body background and `dir` all agree with the pass, because the admin
 *     theme is a SETTING and Playwright's `colorScheme` emulation changes nothing;
 *   - `.phpdebugbar` roots are ZERO. Observed, never assumed: with the bar on, a harness measures
 *     `span.phpdebugbar-badge` at 3.89:1 and the number of phantom findings is however many badges
 *     the bar happens to show;
 *   - for the injected component, both severities are present, so a measurement of one tone is not
 *     reported as a measurement of both.
 *   - THE WALK ITSELF CATCHES SOMETHING. A known-bad pair is injected and scanned in every
 *     combination before any cell, because "0 findings" and "the arm is inert" print the same
 *     thing; an uncaught control voids the run rather than warning about it.
 *
 * NEITHER FLOOR MAY BE RELAXED TO MAKE A RUN PASS: 4.5:1 for body text, 3:1 for large text
 * (>=24px, or >=18.66px at weight >=700) and for non-text contrast.
 *
 * usage:
 *   node measure-control-views-live.cjs --base http://127.0.0.1:8931 \
 *        [--combos light-en,dark-en,light-ar,dark-ar] [--notice-en <file>] [--notice-ar <file>]
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };

const REPO = path.resolve(arg('repo', path.join(__dirname, '../../..')));
const BASE = arg('base', 'http://127.0.0.1:8931');
const EMAIL = arg('email', 'operator@example.test');
const PASSWORD = arg('password', 'password');
const STORE = arg('store', '1');
const OUT = arg('out', null);

/* The dev database the preview-state tool writes to. An argument so a run can be pointed at a
   THROWAWAY COPY: this worktree's `database/p2dev.sqlite` is shared with the read-only historical
   baseline by symlink (same inode, measured 2026-12-01), so seeding a fixture into it changes what
   that baseline renders. Default unchanged. */
const DB_PATH = path.resolve(arg('db', path.join(REPO, 'database/p2dev.sqlite')));

const NOTICE = {
  en: arg('notice-en', null),
  ar: arg('notice-ar', null),
};

/*
 * THE ROUTES ARE AN ARGUMENT, AND THE DEFAULT IS THE TWO THIS FILE WAS WRITTEN FOR.
 *
 * Added 2026-12-02 by the J45/J46/J47 lane so that `platform/release-notes`,
 * `merchant-release-notes` and `my-features` are measured by THIS instrument rather than by a
 * second copy of its 200-line compositing walk. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` records
 * why that matters and is not tidiness: a harness that duplicated `contrast()` and a settler
 * "measured one of those surfaces three different ways in one browser while the verdict stayed
 * green -- passed having measured LESS, undetectably". A duplicated helper is a different thing
 * under test, and the thing most worth keeping here is the per-combination NEGATIVE CONTROL below,
 * which a copy would have to re-earn.
 *
 * EVERY EXISTING INVOCATION IS UNCHANGED: with no `--routes`, this is the list it always had, and
 * with no `--with-notice 0`, the injected component cell and its two preconditions still run.
 */
const ROUTES = arg('routes', '/platform/feature-control,/platform/maintenance')
  .split(',').map((s) => s.trim()).filter(Boolean);

/* The injected `x-ss.maintenance-notice` cell, and therefore its two file preconditions. A run
   measuring other routes has no component to inject and must not be refused for lacking one. */
const WITH_NOTICE = arg('with-notice', '1') !== '0';

/* The component is injected on a surface the operator can always open and which carries
   `.dash-content`: its own maintenance screen, so one navigation serves both measurements. With
   `--routes` naming other screens and `--with-notice 0`, nothing is injected and the instrument's
   own negative control is hosted on the FIRST requested route instead -- it needs only a page with
   a `.dash-content`, and hosting it on a screen the run is not measuring would leave the control
   proving the walk works somewhere the cells are not. */
const NOTICE_HOST = WITH_NOTICE ? '/platform/maintenance' : ROUTES[0];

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
        DB_DATABASE: DB_PATH,
        CACHE_STORE: 'file',
      },
      encoding: 'utf8',
    }
  ).trim();
}

/* ------------------------------------------------------------------------------------------------
 * The compositing walk, over one root, REPORTING ITS POPULATION as well as its failures.
 * ---------------------------------------------------------------------------------------------- */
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

  /* `text-indent` that clears the element's own box is image replacement, not painted text --
     measured on `button.choices__button`, which reported 1.48:1 for a word laid out 9999px away. */
  const indentedAway = (el, cs) => {
    const indent = parseFloat(cs.textIndent);
    if (!Number.isFinite(indent) || indent >= 0) return false;
    return Math.abs(indent) >= Math.max(el.getBoundingClientRect().width, 1);
  };

  /* BY ANCESTOR, not by the element's own class: the badge is a descendant of the bar. */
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
  let controlMeasured = 0;
  let iconMeasured = 0;

  /* THE MARGIN, not only the failures. A harness that prints nothing when it is clean cannot tell
     a surface that passes comfortably from one sitting a hundredth above the floor, and the second
     is a regression waiting for the next token change. The worst reading in each cell is recorded
     with the floor it was judged against. */
  let worstText = null;
  let worstIcon = null;

  for (const el of root.querySelectorAll('*')) {
    if (inDebugBar(el)) continue;
    const cs = getComputedStyle(el);

    const isControl = (/^(button|a|input|select|textarea)$/i.test(el.tagName) || el.getAttribute('role') === 'button')
      && /(^|\s)(btn|ss-btn|form-control|ss-select|ss-input)(\s|-|$)/.test((el.className || '').toString());

    const ownText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim());

    if (ownText && visible(el)) {
      const fg = parse(cs.color).slice(0, 3);
      if (fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        if (isControl) { controlMeasured++; } else { textMeasured++; }
        const margin = n / floor;
        if (!worstText || margin < worstText.margin) {
          worstText = { margin, ratio: Number(n.toFixed(3)), floor, sig: signature(el),
            sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 44) };
        }
        if (n < floor) {
          findings.push({
            kind: isControl ? 'control' : 'text',
            fg: 'rgb(' + fg.join(',') + ')', bg: 'rgb(' + bg.join(',') + ')',
            ratio: Number(n.toFixed(3)), floor, sig: signature(el),
            sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 44),
          });
        }
      }
    }

    /* Non-text: the badge DOT, which the status-badge docblock records as carrying meaning
       alongside the word rather than instead of it -- so WCAG 1.4.11's 3:1 applies to it. */
    if (/ss-badge__dot|ss-status-dot/.test((el.className || '').toString()) && visible(el)) {
      const own = parse(cs.backgroundColor).slice(0, 3);
      if (own.length === 3) {
        const bg = paintedBg(el.parentElement || el);
        const n = ratio(own, bg);
        iconMeasured++;
        if (!worstIcon || n < worstIcon.ratio) {
          worstIcon = { ratio: Number(n.toFixed(3)), floor: 3, sig: signature(el) };
        }
        if (n < 3) {
          findings.push({
            kind: 'nontext', fg: 'rgb(' + own.join(',') + ')', bg: 'rgb(' + bg.join(',') + ')',
            ratio: Number(n.toFixed(3)), floor: 3, sig: signature(el), sample: '(badge dot)',
          });
        }
      }
    }
  }

  return {
    ok: true,
    textMeasured,
    controlMeasured,
    iconMeasured,
    worstText,
    worstIcon,
    innerTextLen: (root.innerText || '').trim().length,
    findings,
  };
};

(async () => {
  for (const locale of WITH_NOTICE ? ['en', 'ar'] : []) {
    if (!NOTICE[locale] || !fs.existsSync(NOTICE[locale])) {
      console.error('PRECONDITION: --notice-' + locale + ' must name a file holding the component\'s'
        + ' rendered markup. Produce it with:\n'
        + '  cp database/p2dev.sqlite /tmp/throwaway.sqlite\n'
        + '  php tests/Support/bin/render-maintenance-notice-markup.php /tmp/throwaway.sqlite '
        + locale + ' > notice-' + locale + '.html');
      process.exit(2);
    }
  }

  const markup = WITH_NOTICE
    ? { en: fs.readFileSync(NOTICE.en, 'utf8'), ar: fs.readFileSync(NOTICE.ar, 'utf8') }
    : { en: '', ar: '' };
  if (OUT) fs.mkdirSync(OUT, { recursive: true });

  const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  const cells = [];
  const premiseFailures = [];
  const offOrigin = [];

  for (const combo of COMBOS) {
    const written = setState(combo.theme, combo.dir, combo.lang);
    console.log('\n=== ' + combo.name + '  (theme=' + combo.theme + ' dir=' + combo.dir
      + ' lang=' + combo.lang + ') ===');
    console.log('    state: ' + written);

    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const blocked = new Map();
    const blockedUrls = new Map();
    await ctx.route('**/*', (route) => {
      const u = route.request().url();
      if (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:')) return route.continue();
      try { const h = new URL(u).origin; blocked.set(h, (blocked.get(h) || 0) + 1); } catch (e) { /* ignore */ }
      blockedUrls.set(u, (blockedUrls.get(u) || 0) + 1);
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

    /* ------------------------------------------------------------------------------------------
     * THE INSTRUMENT'S OWN NEGATIVE CONTROL, RUN IN EVERY COMBINATION BEFORE ANY CELL.
     *
     * "0 findings over 240 measurements" and "0 findings because the walk measured nothing it
     * could fail" print identically, and this project has recorded that false reading often
     * enough that an unproven clean run is not evidence. So before each combination's cells, two
     * elements with KNOWN-BAD pairs are injected into the real `.dash-content` and scanned in
     * their own root: a 1.6:1 body text pair that must trip the 4.5 floor, and a 1.2:1 badge dot
     * that must trip the non-text 3 floor. The walk must return exactly those two. If it returns
     * fewer, the arm that would have caught a real regression is inert and THE WHOLE RUN IS VOID
     * rather than clean -- so this is a premise failure, not a warning.
     *
     * The probe lives in its own root and is removed before any cell, so it contributes nothing
     * to the population the result reports.
     * -------------------------------------------------------------------------------------- */
    await page.goto(BASE + NOTICE_HOST, { waitUntil: 'load' }).catch(() => null);
    await page.evaluate(() => {
      const host = document.querySelector('.dash-content');
      if (!host) return;
      const probe = document.createElement('div');
      probe.id = 'ss-instrument-probe';
      probe.innerHTML = '<p style="background:#767676;color:#8a8a8a;font-size:14px;padding:8px">'
        + 'known-bad body text</p>'
        + '<span class="ss-badge"><span class="ss-badge__dot" '
        + 'style="background:#d9d9d9;width:8px;height:8px;display:inline-block"></span>probe</span>';
      probe.querySelector('.ss-badge').style.background = '#ffffff';
      host.insertBefore(probe, host.firstChild);
    });

    const control = await page.evaluate(SCAN, '#ss-instrument-probe');
    const caughtText = control.ok && control.findings.some((f) => f.kind === 'text');
    const caughtDot = control.ok && control.findings.some((f) => f.kind === 'nontext');
    console.log('    instrument negative control: text arm '
      + (caughtText ? 'CAUGHT' : 'INERT') + ', non-text arm '
      + (caughtDot ? 'CAUGHT' : 'INERT'));

    if (!caughtText || !caughtDot) {
      premiseFailures.push(combo.name + ' INSTRUMENT: the negative control was not caught ('
        + (caughtText ? '' : 'text arm inert; ') + (caughtDot ? '' : 'non-text arm inert; ')
        + 'this run proves nothing about the surfaces)');
    }

    await page.evaluate(() => {
      const probe = document.getElementById('ss-instrument-probe');
      if (probe) probe.remove();
    });

    for (const uri of WITH_NOTICE ? [...ROUTES, '(injected) x-ss.maintenance-notice'] : ROUTES) {
      const injected = uri.startsWith('(injected)');
      const target = injected ? NOTICE_HOST : uri;

      const resp = await page.goto(BASE + target, { waitUntil: 'load' }).catch(() => null);
      await page.waitForTimeout(700);

      const observed = await page.evaluate(() => ({
        route: location.pathname,
        dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
        htmlDir: document.documentElement.getAttribute('dir'),
        bodyBg: getComputedStyle(document.body).backgroundColor,
        debugbarRoots: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
        dashContent: document.querySelectorAll('.dash-content').length,
        leafletEls: document.querySelectorAll('[class*="leaflet"]').length,
      }));

      const bad = [];
      const status = resp ? resp.status() : 0;
      if (status !== 200) bad.push('HTTP ' + status);
      if (observed.route !== target) bad.push('landed on ' + observed.route);
      if (combo.theme === 'dark') {
        if (observed.dataSsTheme !== 'dark') bad.push('data-ss-theme=' + observed.dataSsTheme);
        if (observed.bodyBg !== DARK_BODY_BG) bad.push('bodyBg=' + observed.bodyBg);
      } else if (observed.dataSsTheme === 'dark') {
        bad.push('data-ss-theme=dark on a light pass');
      }
      if (observed.htmlDir !== combo.dir) bad.push('dir=' + observed.htmlDir);
      if (observed.debugbarRoots !== 0) {
        bad.push('APP_DEBUG is ON: ' + observed.debugbarRoots + ' phpdebugbar root(s)');
      }
      if (observed.dashContent < 1) bad.push('no .dash-content');
      /* The only off-origin STYLESHEET the chrome pulls is leaflet's, and every rule in it is
         scoped to a `.leaflet-*` class. With zero such elements on the page, the abort cannot
         have changed a colour the walk reads -- measured rather than carried forward, because the
         harness's own docblock says an off-origin abort invalidates a baseline. The other two
         aborted assets are JavaScript (pickadate), so they carry no CSS at all. */
      if (observed.leafletEls !== 0) {
        bad.push(observed.leafletEls + ' .leaflet-* element(s): the aborted leaflet.css could have'
          + ' painted them, so this cell is not sound');
      }

      let rootSelector = '.dash-content';

      if (injected && !bad.length) {
        /* THE REAL INSERTION POINT, not merely inside the right parent. `layouts/app.blade.php`
           puts `<x-ss.maintenance-notice />` inside `.dash-content` AFTER the page-header block
           and immediately before `@yield('content')` -- so injecting it as `.dash-content`'s first
           child would measure a position the product does not use. The ancestor chain that decides
           the painted background is the same either way, but the row also owes the banner's
           PLACEMENT, and a probe in the wrong place cannot speak to it. Which path was taken is
           reported, because the fallback measures contrast soundly and placement not at all. */
        const placement = await page.evaluate((html) => {
          const host = document.querySelector('.dash-content');
          const holder = document.createElement('div');
          holder.id = 'ss-notice-probe';
          holder.innerHTML = html;
          const header = host.querySelector(':scope > .page-header');
          if (header) { header.after(holder); return 'after .page-header (the layout\'s own point)'; }
          host.insertBefore(holder, host.firstChild);
          return 'first child of .dash-content (FALLBACK: no :scope > .page-header)';
        }, markup[combo.lang]);
        console.log('    notice injected ' + placement);

        const shape = await page.evaluate(() => {
          const probe = document.getElementById('ss-notice-probe');
          return {
            tones: [...probe.querySelectorAll('[class*="ss-badge--"]')]
              .map((n) => (n.className.match(/ss-badge--[a-z]+/) || [''])[0]).sort(),
            dots: probe.querySelectorAll('.ss-badge__dot').length,
          };
        });

        /* BOTH SEVERITIES, because the component's docblock records that the urgent and the quiet
           announcement differ by a hue as well as a word -- so one tone measured is not two. */
        if (shape.tones.join(',') !== 'ss-badge--info,ss-badge--warning') {
          bad.push('injected markup carries tones [' + shape.tones.join(' ') + '], not both severities');
        }
        if (shape.dots !== 2) bad.push('injected markup carries ' + shape.dots + ' badge dots, not 2');
        rootSelector = '#ss-notice-probe';
      }

      if (bad.length) {
        premiseFailures.push(combo.name + ' ' + uri + ': ' + bad.join(' | '));
        console.log('  ' + uri.padEnd(42) + 'PREMISE FAILED: ' + bad.join(' | '));
        continue;
      }

      const a = await page.evaluate(SCAN, rootSelector);
      if (!a.ok) {
        premiseFailures.push(combo.name + ' ' + uri + ': ' + a.why);
        console.log('  ' + uri.padEnd(42) + 'PREMISE FAILED: ' + a.why);
        continue;
      }

      cells.push({ combo: combo.name, surface: uri, ...a });
      console.log('  ' + uri.padEnd(42)
        + 'measured text=' + String(a.textMeasured).padStart(3)
        + ' controls=' + String(a.controlMeasured).padStart(2)
        + ' dots=' + String(a.iconMeasured).padStart(2)
        + ' | worst ' + (a.worstText ? a.worstText.ratio + ':1/' + a.worstText.floor : '-')
        + (a.worstIcon ? ' dot ' + a.worstIcon.ratio + ':1/3' : '')
        + ' | FINDINGS ' + a.findings.length);
      if (a.worstText) {
        console.log('        margin: ' + a.worstText.ratio + ':1 against ' + a.worstText.floor
          + '  ' + a.worstText.sig + '  "' + a.worstText.sample + '"');
      }
      a.findings.forEach((f) => console.log('        ' + f.kind.toUpperCase().padEnd(8)
        + f.ratio + ':1 (needs ' + f.floor + ')  ' + f.fg + ' on ' + f.bg + '  ' + f.sig
        + '  "' + f.sample + '"'));

      if (injected) {
        await page.evaluate(() => document.getElementById('ss-notice-probe').remove());
      }
    }

    offOrigin.push([combo.name, blocked, blockedUrls]);
    await ctx.close();
  }

  setState('light', 'ltr', 'en');
  await browser.close();

  const findings = cells.reduce((n, c) => n + c.findings.length, 0);
  const text = cells.reduce((n, c) => n + c.textMeasured, 0);
  const controls = cells.reduce((n, c) => n + c.controlMeasured, 0);
  const dots = cells.reduce((n, c) => n + c.iconMeasured, 0);

  console.log('\n================ RESULT ================');
  console.log('APP_DEBUG                off (asserted per cell: phpdebugbar roots must be 0)');
  console.log('instrument                proved per combination against a known-bad 1.6:1 text\n                          pair and a 1.2:1 badge dot -- both arms must report CAUGHT');
  console.log('principal               ' + EMAIL);
  console.log('combinations            ' + COMBOS.length + ' (' + COMBOS.map((c) => c.name).join(', ') + ')');
  /* THE EXPECTED CELL COUNT HAS TO KNOW ABOUT `--with-notice 0`, and it did not when that flag was
     added: the `+1` is the INJECTED component cell, which the flag deliberately does not produce,
     so a run of five routes measured 20 cells and was compared against 24 and printed FAIL with
     zero findings and zero premise failures. Caught by running it. It failed in the safe direction
     -- a clean run reported as a failure rather than the reverse -- which is exactly why it would
     have survived: the next reader would have taken 20-of-24 for four missing measurements. */
  const expectedCells = COMBOS.length * (ROUTES.length + (WITH_NOTICE ? 1 : 0));

  console.log('cells measured          ' + cells.length + ' of ' + expectedCells);
  console.log('premise failures        ' + premiseFailures.length);
  premiseFailures.forEach((f) => console.log('   ! ' + f));
  console.log('POPULATION MEASURED     ' + text + ' text, ' + controls + ' control labels, '
    + dots + ' badge dots  <- "0 findings" means 0 OF THIS');
  console.log('contrast findings       ' + findings);
  const tightest = cells.filter((c) => c.worstText)
    .sort((x, y) => x.worstText.margin - y.worstText.margin)[0];
  if (tightest) {
    console.log('tightest text margin    ' + tightest.worstText.ratio + ':1 against a '
      + tightest.worstText.floor + ' floor, in ' + tightest.combo + ' ' + tightest.surface
      + '  (' + tightest.worstText.sig + ')');
  }
  const tightestDot = cells.filter((c) => c.worstIcon)
    .sort((x, y) => x.worstIcon.ratio - y.worstIcon.ratio)[0];
  if (tightestDot) {
    console.log('tightest badge dot      ' + tightestDot.worstIcon.ratio + ':1 against a 3 floor, in '
      + tightestDot.combo + ' ' + tightestDot.surface);
  }

  let offTotal = 0;
  for (const [combo, m] of offOrigin) {
    for (const [host, n] of m) {
      offTotal += n;
      console.log('off-origin aborted      ' + combo + '  ' + host + ' x' + n);
    }
  }
  console.log('off-origin aborted      ' + offTotal + ' in total -- vendored CDN references the '
    + 'WorkDo chrome loads on every admin page');
  for (const [u, n] of offOrigin[0][2]) {
    console.log('                        ' + u + '  x' + n + ' (in ' + offOrigin[0][0] + ')');
  }

  if (OUT) {
    fs.writeFileSync(path.join(OUT, 'measurements.json'),
      JSON.stringify({ base: BASE, principal: EMAIL, combos: COMBOS.map((c) => c.name),
        premiseFailures, cells,
        offOrigin: offOrigin.map(([c, m, u]) => [c, [...m.entries()], [...u.entries()]]) }, null, 2) + '\n');
  }

  const ok = !premiseFailures.length && !findings && cells.length === expectedCells;
  console.log(ok ? 'PASS' : 'FAIL');
  process.exit(ok ? 0 : 1);
})();
