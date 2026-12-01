/**
 * D-25, LIGHT MODE -- IS THE RE-POINT ACTUALLY PAINTING, AND DID THE SHIPPED BRAND MOVE?
 * =================================================================================================
 *
 * The arithmetic in `SharedChromeBrandInkContrastTest` answers "what ink does the SHEET resolve for
 * each of eleven brands". It cannot answer "does that declaration win the cascade on the real
 * page", and this project has shipped a declaration that parsed and painted nothing more than once
 * (`min-block-size` on an inline anchor; `display: grid` under the host's `!important` ID rule).
 * So this harness answers the two questions a render can and arithmetic cannot:
 *
 *   1. DID ANYTHING MOVE FOR THE BRAND WE CAN RENDER?  The fixture's merchant is on the platform
 *      default `#335da8`, where white wins, so the correct answer is NO -- the light ink must be
 *      rgb(255,255,255) before and after, at 6.42:1. This is the owner's third condition, and a
 *      capture pair that looks identical is the evidence FOR it, not a failed demonstration.
 *
 *   2. IS THE INK NOW WIRED TO `--ss-onbrand`?  Arithmetic cannot see a cascade loss, and a brand
 *      where white wins cannot show one either: the repaired value and the old value are the same
 *      white. So the probe SETS `--ss-onbrand` to a sentinel on <html> and asks whether each
 *      family's ink follows. A family that follows is re-pointed; one that does not is a repair
 *      that measures clean for the wrong reason. THIS IS WHAT A MERCHANT ON `theme-2` WOULD SEE
 *      and it is the only part of their screen this project can observe rather than compute.
 *
 * THE SENTINEL IS NOT A BRAND AND IS NOT SHIPPED. It is injected into one page in one browser to
 * read the wiring, exactly as a multimeter is not a repair. Nothing is screenshotted while it is
 * set, and it is removed before the readings are written.
 *
 * WHAT THIS DOES NOT DO, said plainly: it does not render the ten `theme-N` presets. The owner was
 * offered that and declined it. Those nine brands' light figures are ARITHMETIC over the values
 * parsed from `public/assets/css/style.css`, and `CAPTURE-MATRIX.md` says so in the same words.
 *
 * THE PROBE'S OWN INSTRUMENT WAS WRONG ONCE, AND THE CORRECTION IS THE INTERESTING PART.
 * The first version mutated `--ss-onbrand` and read `getComputedStyle(el).color` IN THE SAME JS
 * TASK. A custom property recalculates immediately, so `--ss-on-brand` read the sentinel -- but
 * `color` did not, because Bootstrap gives `.btn` a `transition: color .15s` and a transitioned
 * property still reports its CURRENT animated value at the instant the mutation is made. So the
 * probe reported `.btn-primary` as NOT WIRED on four cells where it is, and reads at +120ms caught
 * it mid-flight at rgb(27,28,29) and rgb(203,203,204) -- two more wrong answers, in two directions.
 * The sidebar label has no transition and followed exactly, which is why the error looked like a
 * real finding about one family rather than like a broken instrument.
 *
 * SO: transitions and animations are suppressed for the probe, the mutation and the read are in
 * SEPARATE tasks, and the probe carries its OWN positive control -- the active sidebar label, which
 * both re-points cover in every cell and which must follow or the reading is thrown away. A probe
 * with no control cannot tell "this family is not wired" from "my instrument did not settle".
 *
 * THE PREMISE IS ASSERTED PER CELL, not set once and trusted: the admin theme is a SETTING, so a
 * "light" pass can silently be a dark one, and `APP_DEBUG` on adds `.phpdebugbar` nodes that a
 * contrast harness measures as part of the product. A cell whose premise fails is REFUSED and
 * reported; it is never quietly measured.
 *
 * usage:
 *   node verify-light-repoint.cjs --label before|after [--base http://127.0.0.1:8899]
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
const LABEL = arg('label', null);
const OUT = arg('out', null);

if (!LABEL) {
  console.error('--label before|after is required: a reading with no arm is not evidence.');
  process.exit(2);
}

/* `/profile` carries the settings tab rail, the family Bootstrap inks from its OWN token in light
   and therefore the one the re-point alone could not reach. `/dashboard` and `/order` carry the
   sidebar families and a `.btn-primary`. */
const RUNS = [
  { email: 'merchant@example.test', label: 'merchant', surfaces: ['/dashboard', '/order'] },
  { email: 'operator@example.test', label: 'operator', surfaces: ['/setting', '/profile'] },
];

const COMBOS = ['light-en', 'light-ar', 'dark-en', 'dark-ar'].map(name => {
  const [theme, lang] = name.split('-');
  return { name, theme, lang, dir: lang === 'ar' ? 'rtl' : 'ltr' };
});

/* The six families of the two re-points, as something a page can be asked for. `.dash-mtext` is
   listed beside its link because the finding names the SPAN: the ink reaches it by inheriting the
   custom property from the link that carries the fill, so if inheritance ever stopped working the
   link would read repaired and the label would not. */
const FAMILIES = [
  ['sidebar active link', '.dash-sidebar .dash-navbar > .dash-item.active > .dash-link'],
  ['sidebar active label', '.dash-sidebar .dash-navbar > .dash-item.active > .dash-link .dash-mtext'],
  ['sidebar active icon', '.dash-sidebar .dash-navbar > .dash-item.active > .dash-link i'],
  ['tab rail active', '.dash-content .list-group-item-action.active'],
  ['btn-primary', '.dash-content .btn-primary'],
];

const DARK_BODY_BG = 'rgb(34, 36, 44)';
const SENTINEL = 'rgb(1, 2, 3)';
/* The probe's own positive control; see the report block below. */
const CONTROL = 'sidebar active label';

const phpEnv = {
  ...process.env,
  APP_ENV: 'local',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
  CACHE_STORE: 'file',
};

/* WCAG 2.1, the same arithmetic as the layout script and the PHP test, written out rather than
   imported so a reading can be checked by hand against the numbers in the matrix file. */
const srgb = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
const lum = ([r, g, b]) => 0.2126 * srgb(r) + 0.7152 * srgb(g) + 0.0722 * srgb(b);
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const parse = (css) => { const m = String(css).match(/-?\d+(\.\d+)?/g); return m ? m.slice(0, 3).map(Number) : null; };

(async () => {
  const notes = [];
  let refused = 0;
  let probed = 0;
  let followed = 0;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });

  for (const run of RUNS) {
    for (const combo of COMBOS) {
      execFileSync('php', [STATE_TOOL, '1', combo.theme, combo.dir, combo.lang, run.email],
        { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });

      const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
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
        await page.waitForTimeout(400);

        const state = await page.evaluate(() => ({
          theme: document.documentElement.getAttribute('data-ss-theme'),
          dir: document.documentElement.getAttribute('dir'),
          admin: document.body.hasAttribute('data-ss-admin'),
          bodyBg: getComputedStyle(document.body).backgroundColor,
          themeColor: getComputedStyle(document.body).getPropertyValue('--theme-color').trim(),
          onbrand: document.documentElement.style.getPropertyValue('--ss-onbrand').trim(),
          debugbar: document.querySelectorAll('.phpdebugbar, #phpdebugbar').length,
        }));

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
        if (!state.admin) bad.push('body carries no data-ss-admin, so the light re-point cannot apply');
        if (state.debugbar !== 0) bad.push(`APP_DEBUG is ON (${state.debugbar} debugbar roots)`);

        if (bad.length) {
          refused++;
          notes.push(`REFUSED  ${run.label} ${uri} ${combo.name}: ${bad.join(' | ')}`);
          console.log(notes[notes.length - 1]);
          continue;
        }

        /* (1) the ink as it paints, and the property each family resolves. */
        const readings = await page.evaluate((families) => families.map(([name, sel]) => {
          const el = document.querySelector(sel);
          if (!el) return { name, sel, present: false };
          const cs = getComputedStyle(el);
          /* the FILL is the nearest ancestor with a non-transparent background: the label and the
             icon are transparent and sit on the link's own fill. */
          let fill = null;
          for (let n = el; n && n !== document.documentElement; n = n.parentElement) {
            const bg = getComputedStyle(n).backgroundColor;
            if (bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent') { fill = bg; break; }
          }
          return {
            name, sel, present: true,
            ink: cs.color,
            fill,
            onBrand: cs.getPropertyValue('--ss-on-brand').trim(),
            onbrand: cs.getPropertyValue('--ss-onbrand').trim(),
          };
        }), FAMILIES);

        /* (2) THE WIRING PROBE, in four separate tasks so nothing is read before it settles:
               suppress transitions, mutate, settle, read. */
        await page.evaluate(() => {
          const kill = document.createElement('style');
          kill.id = 'ss-probe-no-motion';
          kill.textContent = '*, *::before, *::after { transition: none !important; animation: none !important; }';
          document.head.appendChild(kill);
        });
        await page.waitForTimeout(80);
        const saved = await page.evaluate((sentinel) => {
          const html = document.documentElement;
          const was = html.style.getPropertyValue('--ss-onbrand');
          html.style.setProperty('--ss-onbrand', sentinel);
          return was;
        }, SENTINEL);
        await page.waitForTimeout(220);
        const follow = await page.evaluate((families) => families.map(([name, sel]) => {
          const el = document.querySelector(sel);
          if (!el) return { name, ink: null, onBrand: null };
          const cs = getComputedStyle(el);
          return { name, ink: cs.color, onBrand: cs.getPropertyValue('--ss-on-brand').trim() };
        }), FAMILIES);
        await page.evaluate((was) => {
          const html = document.documentElement;
          if (was) { html.style.setProperty('--ss-onbrand', was); } else { html.style.removeProperty('--ss-onbrand'); }
          const kill = document.getElementById('ss-probe-no-motion');
          if (kill) { kill.remove(); }
        }, saved);
        await page.waitForTimeout(120);

        const lines = [];
        let control = null;
        for (let i = 0; i < readings.length; i++) {
          const r = readings[i];
          if (!r.present) { lines.push(`    ${r.name.padEnd(21)} ABSENT on this surface`); continue; }
          const ink = parse(r.ink), fill = parse(r.fill);
          const contrast = (ink && fill) ? ratio(ink, fill).toFixed(2) + ':1' : 'n/a';
          const f = follow[i].ink;
          const follows = f === SENTINEL;
          /* WHICH HALF FAILED, said separately, because they are different defects: the re-point
             not reaching the element, or the element's ink not reading the token it re-points. */
          const reached = follow[i].onBrand === SENTINEL;
          probed++;
          if (follows) followed++;
          if (r.name === CONTROL) { control = { follows, reached }; }
          lines.push(
            `    ${r.name.padEnd(21)} ink ${String(r.ink).padEnd(20)} on fill ${String(r.fill).padEnd(20)} `
            + `${contrast.padStart(8)}  --ss-on-brand=${(r.onBrand || '(none)').padEnd(9)} `
            + `probe ${follows ? 'FOLLOWS --ss-onbrand' : 'DOES NOT FOLLOW (ink ' + f + ', '
              + (reached ? 'but the re-point DID reach: the ink does not read --ss-on-brand' : 'and the re-point did NOT reach this element') + ')'}`
          );
        }

        /* THE PROBE'S POSITIVE CONTROL. The active sidebar label is covered by a re-point in every
           cell of the AFTER arm and by the dark one in the dark cells of the BEFORE arm, and it has
           no transition -- so if it does not follow where it must, the instrument did not settle and
           every other reading in this cell is worthless rather than informative. */
        if (control && !control.follows && (LABEL === 'after' || combo.theme === 'dark')) {
          refused++;
          notes.push(`REFUSED  ${run.label} ${uri} ${combo.name}: the probe's own control `
            + `(${CONTROL}) did not follow the sentinel, so this cell's readings are discarded.`);
          console.log(notes[notes.length - 1]);
          continue;
        }

        notes.push(
          `${LABEL}  ${run.label} ${uri} ${combo.name}  theme=${state.theme} dir=${state.dir} `
          + `admin=${state.admin} debugbar=${state.debugbar} --theme-color=${state.themeColor} `
          + `--ss-onbrand(html inline)=${state.onbrand || '(unset)'}\n` + lines.join('\n')
        );
        console.log(notes[notes.length - 1]);

        if (OUT) {
          fs.mkdirSync(OUT, { recursive: true });
          const slug = uri.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';
          for (const [region, selector] of [['sidebar', '.dash-sidebar .navbar-content'], ['tabrail', '.dash-content .list-group']]) {
            const el = await page.$(selector);
            if (!el) continue;
            await el.screenshot({ path: path.join(OUT, `${run.label}__${slug}__${region}__${combo.name}.png`) });
          }
        }
      }

      await ctx.close();
    }
  }

  execFileSync('php', [STATE_TOOL, '1', 'light', 'ltr', 'en', 'merchant@example.test'], { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });
  execFileSync('php', [STATE_TOOL, '1', 'light', 'ltr', 'en', 'operator@example.test'], { env: phpEnv, stdio: ['ignore', 'pipe', 'pipe'] });

  const summary = `\n${LABEL}: ${probed} family readings, ${followed} follow --ss-onbrand, ${refused} cells refused`;
  notes.push(summary);
  console.log(summary);

  fs.writeFileSync(path.join(__dirname, `logs/light-repoint-${LABEL}.txt`), notes.join('\n') + '\n');
  await browser.close();
  process.exit(refused ? 1 : 0);
})();
