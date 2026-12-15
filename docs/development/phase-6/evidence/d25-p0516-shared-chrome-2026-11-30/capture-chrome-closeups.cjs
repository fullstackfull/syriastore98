/**
 * D-25 + P05-16 -- THE CAPTURES A PERSON ACTUALLY LOOKS AT.
 * =================================================================================================
 *
 * The two measurement harnesses in this slice write a full-page screenshot per surface per
 * combination -- 124 operator cells and 40 merchant cells -- which is the right artefact for
 * "nothing else moved" and the wrong one for "can you read the label". Both changes in this slice
 * are in a 280px sidebar and a 44px-tall breadcrumb row, and on a 1440x4000 full-page PNG at scale
 * 1 the text in question is a few pixels tall.
 *
 * So this crops the two regions that changed and shoots them at `deviceScaleFactor: 2`:
 *
 *   the sidebar     the active item's label (the `D-25` pair), the search field and the rail
 *                   toggle (two of the three `P05-16` targets) in one frame
 *   the page header the breadcrumb trail (the third target) with the page title above it
 *
 * ONE FRAME PER REGION PER COMBINATION PER PRINCIPAL, named so a before and an after sit next to
 * each other in a directory listing. Each frame's own measured numbers are burned into the
 * accompanying `*.txt` rather than into the image: an annotation drawn on a screenshot is a claim
 * the screenshot cannot support, and the numbers belong in the matrix file beside it.
 *
 * THE PREMISE IS ASSERTED HERE TOO, for the reason the measurement harnesses state at length: the
 * admin theme is a SETTING, so a "dark" capture can silently be a light one. A frame whose premise
 * fails is NOT written, and the run says so.
 *
 * usage:
 *   node capture-chrome-closeups.cjs --out <dir> [--email …] [--repo <path>]
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };

const REPO = path.resolve(arg('repo', path.join(__dirname, '../../../../..')));
const STATE_TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const BASE = arg('base', 'http://127.0.0.1:8899');
const OUT = arg('out', null);

if (!OUT) {
  console.error('--out <dir> is required: these captures are evidence, not console output.');
  process.exit(2);
}

/* One surface per principal, chosen because it renders BOTH regions with every element the slice
   touches: an active top-level sidebar item, the search row, and a breadcrumb trail. `/profile`
   is added for the operator because it is the only surface carrying the settings tab rail, the
   second of `D-25`'s two selectors. */
const RUNS = [
  { email: 'merchant@example.test', label: 'merchant', surfaces: ['/dashboard', '/order'] },
  { email: 'operator@example.test', label: 'operator', surfaces: ['/setting', '/profile'] },
];

const COMBOS = ['light-en', 'dark-en', 'light-ar', 'dark-ar'].map(name => {
  const [theme, lang] = name.split('-');
  return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
});

/*
 * THE THIRD REGION IS THE ONE THE FIRST VERSION OF THIS FILE MISSED, and it is half of `D-25`.
 * The settings/profile tab rail is `a.list-group-item.list-group-item-action.active` INSIDE the
 * page body, not in `.page-header` -- so two regions captured the sidebar label and the breadcrumb
 * and silently left out the second of the two selectors the owner's decision names. It is absent on
 * surfaces that have no rail, and an absent region is reported rather than skipped.
 */
const REGIONS = [
  ['sidebar', '.dash-sidebar .navbar-content'],
  ['header', '.dash-content .page-header'],
  ['tabrail', '.dash-content .list-group'],
];

const DARK_BODY_BG = 'rgb(34, 36, 44)';

const phpEnv = {
  ...process.env,
  APP_ENV: 'local',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
  CACHE_STORE: 'file',
};

(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const notes = [];
  let written = 0;
  let refused = 0;

  for (const run of RUNS) {
    for (const combo of COMBOS) {
      execFileSync('php', [STATE_TOOL, '1', combo.theme, combo.dir, combo.lang, run.email],
        { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });

      /* deviceScaleFactor 2: the subject is 13px type and a 30-to-44px control. */
      const ctx = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        deviceScaleFactor: 2,
      });
      const page = await ctx.newPage();
      await page.route('**/*', (route) => {
        const u = route.request().url();
        return (u.startsWith(BASE) || u.startsWith('data:') || u.startsWith('blob:'))
          ? route.continue()
          : route.abort();
      });

      await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
      await page.fill('input[name="email"]', run.email);
      await page.fill('input[name="password"]', 'password');
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle' }).catch(() => null),
        page.click('button[type="submit"]'),
      ]);

      for (const uri of run.surfaces) {
        const resp = await page.goto(BASE + uri, { waitUntil: 'networkidle' }).catch(() => null);
        await page.waitForTimeout(500);

        const state = await page.evaluate(() => {
          const body = getComputedStyle(document.body);
          const link = document.getElementById('main-style-link');
          const box = (sel) => {
            const el = document.querySelector(sel);
            if (!el) return null;
            const r = el.getBoundingClientRect();
            return [Math.round(r.width * 100) / 100, Math.round(r.height * 100) / 100];
          };
          const active = document.querySelector('.dash-navbar > .dash-item.active > .dash-link');
          const label = active ? active.querySelector('.dash-mtext') : null;
          const rail = document.querySelector('.dash-content .list-group-item-action.active');
          return {
            theme: document.documentElement.getAttribute('data-ss-theme'),
            dir: document.documentElement.getAttribute('dir'),
            bodyBg: body.backgroundColor,
            mainStyle: link ? (link.getAttribute('href') || '') : null,
            debugbar: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
            activeLabelInk: label ? getComputedStyle(label).color : null,
            activeFill: active ? getComputedStyle(active).backgroundColor : null,
            tabRailInk: rail ? getComputedStyle(rail).color : null,
            tabRailFill: rail ? getComputedStyle(rail).backgroundColor : null,
            search: box('#sideBarsearch'),
            toggle: box('#vertical-nav-toggle'),
            crumb: box('a.ss-breadcrumb__link'),
          };
        });

        const bad = [];
        if (!resp || resp.status() >= 400) bad.push(`HTTP ${resp ? resp.status() : 'ERR'}`);
        if (new URL(page.url()).pathname !== uri) bad.push(`landed on ${new URL(page.url()).pathname}`);
        if (combo.theme === 'dark') {
          if (state.theme !== 'dark') bad.push(`data-ss-theme=${state.theme}`);
          if (state.bodyBg !== DARK_BODY_BG) bad.push(`bodyBg=${state.bodyBg}`);
        } else if (state.theme === 'dark' || state.bodyBg === DARK_BODY_BG) {
          bad.push('dark state on a light pass');
        }
        if (state.dir !== combo.dir) bad.push(`dir=${state.dir}`);
        if (state.debugbar !== 0) bad.push(`APP_DEBUG is ON (${state.debugbar} debugbar roots)`);

        if (bad.length) {
          refused++;
          notes.push(`REFUSED  ${run.label} ${uri} ${combo.name}: ${bad.join(' | ')}`);
          console.log(`REFUSED  ${run.label} ${uri} ${combo.name}: ${bad.join(' | ')}`);
          continue;
        }

        const slug = uri.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';
        for (const [region, selector] of REGIONS) {
          const el = await page.$(selector);
          if (!el) {
            notes.push(`ABSENT   ${run.label} ${uri} ${combo.name} ${region} (${selector})`);
            continue;
          }
          const file = path.join(OUT, `${run.label}__${slug}__${region}__${combo.name}.png`);
          await el.screenshot({ path: file });
          written++;
        }

        notes.push(
          `${run.label} ${uri} ${combo.name}  theme=${state.theme} dir=${state.dir} `
          + `bodyBg=${state.bodyBg} debugbar=${state.debugbar}\n`
          + `    active nav label  ink ${state.activeLabelInk} on fill ${state.activeFill}\n`
          + `    settings tab rail ink ${state.tabRailInk} on fill ${state.tabRailFill}\n`
          + `    targets           search ${state.search ? state.search.join('x') : '-'}  `
          + `toggle ${state.toggle ? state.toggle.join('x') : '-'}  `
          + `breadcrumb ${state.crumb ? state.crumb.join('x') : '-'}`
        );
        console.log(notes[notes.length - 1]);
      }

      await ctx.close();
    }
  }

  execFileSync('php', [STATE_TOOL, '1', 'light', 'ltr', 'en', 'merchant@example.test'],
    { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });
  execFileSync('php', [STATE_TOOL, '1', 'light', 'ltr', 'en', 'operator@example.test'],
    { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });

  fs.writeFileSync(path.join(OUT, 'READINGS.txt'), notes.join('\n') + '\n');
  console.log(`\nwritten ${written} frames, refused ${refused} cells; readings in READINGS.txt`);

  await browser.close();
  process.exit(refused ? 1 : 0);
})();
