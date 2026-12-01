/* THE PREMISE audit-merchant-screens.cjs DOES NOT ASSERT: did the theme and direction really
   change between combinations? Its own state tool's docblock records a run where every "dark"
   capture silently rendered LIGHT. Four identical readings are the symptom. */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');
const REPO = path.resolve(process.argv[2]);
const BASE = process.argv[3];
const TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const env = { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'), CACHE_STORE: 'file' };
const COMBOS = [
  { theme: 'light', dir: 'ltr', lang: 'en' }, { theme: 'light', dir: 'rtl', lang: 'ar' },
  { theme: 'dark', dir: 'ltr', lang: 'en' }, { theme: 'dark', dir: 'rtl', lang: 'ar' },
];
(async () => {
  const b = await chromium.launch({ args: ['--no-sandbox'] });
  for (const c of COMBOS) {
    const wrote = execFileSync('php', [TOOL, '1', c.theme, c.dir, c.lang, 'merchant@example.test'],
      { env, encoding: 'utf8' }).trim();
    const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
    const p = await ctx.newPage();
    await p.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await p.fill('input[name="email"]', 'merchant@example.test');
    await p.fill('input[name="password"]', 'password');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle' }), p.click('button[type="submit"]')]);
    const r = await p.goto(BASE + '/analytics', { waitUntil: 'networkidle' });
    await p.waitForTimeout(500);
    const m = await p.evaluate(() => ({
      status: null,
      ssTheme: document.documentElement.getAttribute('data-ss-theme'),
      dir: document.documentElement.getAttribute('dir'),
      lang: document.documentElement.getAttribute('lang'),
      mainStyle: (document.querySelector('#main-style-link') || {}).getAttribute
        ? document.querySelector('#main-style-link').getAttribute('href') : null,
      sheets: [...document.querySelectorAll('link[rel=stylesheet]')]
        .map(l => l.getAttribute('href').split('/').pop().split('?')[0]).filter(h => /style|rtl|dark/i.test(h)),
      bodyBg: getComputedStyle(document.body).backgroundColor,
      debugbars: document.querySelectorAll('.phpdebugbar').length,
      h1: (document.querySelector('h1') || {}).textContent ? document.querySelector('h1').textContent.trim() : null,
    }));
    console.log(`${c.lang}/${c.dir}/${c.theme}  HTTP ${r.status()}  data-ss-theme=${m.ssTheme}  dir=${m.dir}  lang=${m.lang}  bodyBg=${m.bodyBg}  debugbars=${m.debugbars}`);
    console.log(`    sheets: ${m.sheets.join(', ')}`);
    console.log(`    h1: ${JSON.stringify(m.h1)}`);
    console.log(`    state tool: ${wrote}`);
    await ctx.close();
  }
  execFileSync('php', [TOOL, '1', 'light', 'ltr', 'en', 'merchant@example.test'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
  await b.close();
})();
