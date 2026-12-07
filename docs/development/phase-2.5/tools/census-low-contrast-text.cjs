/**
 * A CENSUS OF EVERY LOW-CONTRAST TEXT COLOUR, grouped by the colour itself.
 *
 * audit-merchant-screens.cjs prints the first five findings per screen, which is right for a
 * sweep and wrong for planning a fix: it hides how many distinct COLOURS are involved and how far
 * each one reaches. The dark sheet emits TWO different muted greys -- rgb(108,117,125), which is
 * Bootstrap's default leaking through, and rgb(128,129,145), which is the dark theme's own -- and
 * a fix aimed at one of them would leave the other, while the five-line output looked addressed.
 *
 * Groups by (colour, composited background, theme) and reports every class that paints it, so the
 * override set is chosen from the census rather than from the first few lines of a sweep.
 *
 * usage: node census-low-contrast-text.cjs --paths /a,/b --themes light,dark
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');
const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };
/* THE REPOSITORY ROOT IS A PARAMETER, COPIED FROM `audit-merchant-screens.cjs` RATHER THAN
   INVENTED. This read `const REPO = '/home/user/syriastore98'` -- one checkout's absolute path,
   committed -- so from any worktree it drove `set-admin-preview-state.php` out of a DIFFERENT tree
   against a database that does not exist there. `audit-merchant-screens.cjs` was fixed for the same
   reason under `P05-06` and `tests/Unit/Ci/MerchantScreenAuditIsRunnableFromAWorktreeTest` holds it
   fixed, so this is that harness's resolution order verbatim, not a second design.

   MEASURED, AND LESS DANGEROUS THAN IT LOOKS, WHICH IS WHY ONLY THE HARNESS A RUN NEEDED WAS
   CHANGED: `set-admin-preview-state.php` REFUSES to create a missing database -- *"a missing path
   means the path is wrong, and creating it silently is how a tool reports success having written
   nowhere"* -- and it exits **1**, so `execFileSync` throws and the harness dies rather than
   measuring the light page in every leg. The residual cost is portability, not a wrong figure.

   WHAT THIS FIX DOES *NOT* BRING ACROSS, STATED BECAUSE IT MATTERS: the LOCK.
   `set-admin-preview-state.php` is not a read -- it rewrites the principal's theme, direction and
   language and flushes the cache, once per leg -- so a run mutates a fixture other lanes read, and
   `audit-merchant-screens.cjs` holds a lock beside the fixture for exactly that reason. Those
   helpers are ~45 lines and are not exported, and a second copy of a mechanism is the hazard this
   project records as having shipped wrong AND passing. So the lock is NOT duplicated here. The
   remedy is to extract it into a module both harnesses require; until then, do not run this
   concurrently with another lane against a SHARED fixture. Resolving `--repo` to the calling
   worktree, as it now does, is what makes the fixture this harness touches its own. */
const REPO = path.resolve(arg('repo', process.env.AUDIT_REPO || path.join(__dirname, '../../../..')));
const TOOL = REPO + '/docs/development/phase-2/tools/set-admin-preview-state.php';
const env = { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: REPO + '/database/p2dev.sqlite', CACHE_STORE: 'file' };
const BASE = arg('base', 'http://127.0.0.1:8899');
const PATHS = arg('paths', '/dashboard').split(',').map(s => s.trim()).filter(Boolean);
const THEMES = arg('themes', 'light,dark').split(',').map(s => s.trim());
/* DIRECTION IS A DIMENSION THIS CENSUS DID NOT HAVE, and the gap is not cosmetic: the admin layout
   picks the stylesheet SERVER-SIDE, and the RTL sheets are DIFFERENT FILES -- `style-rtl.css` and
   `rtl-style-dark.css`, plus `rtl-custom.css` and `rtl-loader.css` on top. So a clean census over
   `style-dark.css` says nothing whatever about the dark page an Arabic-speaking merchant sees. The
   call below hardcoded `'ltr', 'en'`, so every run of this instrument has measured half the
   product. Default unchanged, so existing callers get exactly what they got. */
const DIRS = arg('dirs', 'ltr').split(',').map(s => s.trim());
const LANG_FOR = { ltr: 'en', rtl: 'ar' };

const SCAN = () => {
  const parse = s => (s.match(/[\d.]+/g) || []).map(Number);
  const paintedBg = (el) => {
    const L = [];
    for (let e = el; e; e = e.parentElement) {
      const c = parse(getComputedStyle(e).backgroundColor); if (c.length < 3) continue;
      const a = c[3] === undefined ? 1 : c[3]; if (a <= 0) continue;
      L.push([c[0], c[1], c[2], a]); if (a >= 1) break;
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
  const lum = c => { const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };

  // CLIPPED-AWAY TEXT IS NOT ON THE SCREEN, and a size check alone does not find it. The
  // visually-hidden idiom is `position:absolute; width:1px; height:1px; clip:rect(0,0,0,0)` --
  // but a container's own sizing can override the 1px and leave only the CLIP doing the hiding.
  // MEASURED: the pagination's screen-reader labels compute 35x35, because the pager sizes its
  // children, while `clip: rect(0px, 0px, 0px, 0px)` still paints nothing -- confirmed against
  // the rendered pixels, which show chevrons and an active "1" and no stray words. Without this,
  // this tool reported 8 "failures" that are invisible by design, every one of them a label this
  // phase added on purpose. The audit tool has carried the same check from the start.
  const clippedAway = (cs) => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '')
    || (cs.clipPath || '') === 'circle(0px)';

  const out = [];
  for (const el of document.querySelectorAll('*')) {
    if (![...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())) continue;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) continue;
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) continue;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) <= 0.05) continue;
    if (clippedAway(cs)) continue;
    const fg = parse(cs.color).slice(0, 3); if (fg.length < 3) continue;
    const bg = paintedBg(el);
    const size = parseFloat(cs.fontSize);
    const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
    const n = ratio(fg, bg);
    if (n >= floor) continue;
    out.push({
      fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`, ratio: Number(n.toFixed(2)), floor,
      cls: el.tagName.toLowerCase() + ((el.className || '').toString().trim() ? '.' + (el.className || '').toString().trim().slice(0, 34).replace(/ +/g, '.') : ''),
      text: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 24),
    });
  }
  return out;
};

(async () => {
  const b = await chromium.launch({ args: ['--no-sandbox'] });
  const census = new Map();
  let screensMeasured = 0;
  const populationByPath = new Map();
  for (const theme of THEMES) {
   for (const dir of DIRS) {
    execFileSync('php', [TOOL, '1', theme, dir, LANG_FOR[dir] || 'en', 'merchant@example.test'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
    const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
    const p = await ctx.newPage();
    await p.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await p.fill('input[name="email"]', 'merchant@example.test');
    await p.fill('input[name="password"]', 'password');
    await Promise.all([p.waitForLoadState('domcontentloaded'), p.click('button[type="submit"]')]);
    for (const path of PATHS) {
      const resp = await p.goto(BASE + path, { waitUntil: 'domcontentloaded' }).catch(() => null);
      if (!resp || resp.status() !== 200) { console.log(`  ${path} ${theme}/${dir}: HTTP ${resp ? resp.status() : 'ERR'}`); continue; }
      /* SETTLE ON THE NETWORK, NOT ON A CONSTANT, AND THE REASON IS A MEASURED FALSE ZERO.
         This was `domcontentloaded` plus a flat 900ms. On `/pos` the product tiles arrive by AJAX
         -- the server HTML contains no badge at all -- and 900ms was enough in LTR and NOT in RTL:
         the census read 826 elements and 31 badges in `light/ltr`, and **507 elements and zero
         findings** in `light/rtl`. A clean reading of a surface with nothing on it, in the one
         dimension that had just been added. Re-probed with `networkidle`, both legs hold 31 badges
         and 846 elements, so the absence was a race and not an Arabic defect -- which is the
         distinction a flat wait cannot draw and a reader of "0 findings" would never suspect. */
      await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
      await p.waitForTimeout(900);
      /* THE PREMISE, because the headline figure of this tool is a ZERO and a zero is what a
         harness that measured nothing also prints. Recorded per screen: the stylesheet the server
         chose, the direction it rendered in, and whether the debug bar is present -- the bar
         measures `span.phpdebugbar-badge` at 3.89:1 and the badge COUNT varies per surface, so the
         control is `APP_DEBUG`/`DEBUGBAR_ENABLED` and never subtracting a constant. */
      const premise = await p.evaluate(() => ({
        sheet: [...document.querySelectorAll('link[rel="stylesheet"]')].map(l => l.getAttribute('href') || '')
          .filter(h => /style|rtl/.test(h))
          .map(h => h.split('?')[0].split('/').slice(-2).join('/')).join(','),
        dir: getComputedStyle(document.body).direction,
        lang: document.documentElement.getAttribute('lang') || '',
        debugBar: !!document.querySelector('.phpdebugbar'),
        textNodes: document.querySelectorAll('body *').length,
      }));
      if (premise.debugBar) { console.log(`  PREMISE FAILED ${path} ${theme}/${dir}: the debug bar is present`); process.exitCode = 1; }
      if (premise.dir !== dir) { console.log(`  PREMISE FAILED ${path} ${theme}/${dir}: rendered dir=${premise.dir}`); process.exitCode = 1; }
      console.log(`  scanned ${path} ${theme}/${dir}: sheets=${premise.sheet} lang=${premise.lang} dir=${premise.dir} elements=${premise.textNodes}`);
      screensMeasured++;
      if (!populationByPath.has(path)) populationByPath.set(path, []);
      populationByPath.get(path).push([`${theme}/${dir}`, premise.textNodes]);
      for (const h of await p.evaluate(SCAN)) {
        const key = `${theme}|${dir}|${h.fg}|${h.bg}`;
        if (!census.has(key)) census.set(key, { theme: theme + '/' + dir, fg: h.fg, bg: h.bg, ratio: h.ratio, floor: h.floor, n: 0, classes: new Set(), samples: new Set(), screens: new Set() });
        const row = census.get(key);
        row.n++; row.classes.add(h.cls); row.screens.add(path);
        if (row.samples.size < 4) row.samples.add(h.text);
      }
    }
    await ctx.close();
   }
  }
  execFileSync('php', [TOOL, '1', 'light', 'ltr', 'en', 'merchant@example.test'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
  await b.close();

  const rows = [...census.values()].sort((a, b2) => a.theme.localeCompare(b2.theme) || b2.n - a.n);
  let total = 0;
  for (const r of rows) {
    total += r.n;
    console.log(`\n${r.theme.toUpperCase().padEnd(5)} ${r.fg} on ${r.bg}  ${r.ratio}:1 (needs ${r.floor})  x${r.n} on ${r.screens.size} screens`);
    console.log(`      screens: ${[...r.screens].join(' ')}`);
    console.log(`      classes: ${[...r.classes].slice(0, 7).join(' | ')}`);
    console.log(`      e.g.   : ${[...r.samples].map(s => '"' + s + '"').join(' ')}`);
  }
  console.log(`\n${total} failing text nodes in ${rows.length} distinct (colour, background, theme/dir) groups`);
  console.log(`${screensMeasured} screen-legs measured (${PATHS.length} paths x ${THEMES.length} themes x ${DIRS.length} dirs = ${PATHS.length * THEMES.length * DIRS.length} expected)`);

  /* AND THE LEG COUNT IS NOT ENOUGH EITHER: A LEG CAN RENDER AND STILL BE EMPTY.
     `/pos` light/rtl rendered, answered 200, and held 507 elements against its own light/ltr's 826
     -- so it reported zero findings because the thing to measure was not there yet. Compare each
     surface's legs against its own fullest leg: a leg materially shorter than its siblings is
     under-populated, and a zero from it is not a reading. Keyed per surface, because surfaces
     legitimately differ from each other and the legs of ONE surface should not. */
  const shortLegs = [];
  for (const [path, legs] of populationByPath) {
    const fullest = Math.max(...legs.map(([, n]) => n));
    for (const [leg, n] of legs) {
      if (fullest > 0 && n < fullest * 0.9) {
        shortLegs.push(`${path} ${leg}: ${n} elements against this surface's fullest leg at ${fullest}`);
      }
    }
  }
  if (shortLegs.length) {
    console.log('PREMISE FAILED: a leg is under-populated, so a zero from it is not a clean reading:');
    for (const l of shortLegs) console.log('  ' + l);
    process.exitCode = 1;
  }
  if (screensMeasured !== PATHS.length * THEMES.length * DIRS.length) {
    console.log('PREMISE FAILED: a leg did not render, so a zero above is not a clean reading of it');
    process.exitCode = 1;
  }
})();
