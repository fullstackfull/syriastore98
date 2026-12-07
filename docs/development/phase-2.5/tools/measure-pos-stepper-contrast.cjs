/**
 * `P2.5` — THE POS QUANTITY STEPPER, MEASURED IN THE BROWSER RATHER THAN COMPUTED BY HAND.
 * =================================================================================================
 *
 * WHY A SEPARATE INSTRUMENT, AND IT IS NOT A SECOND COPY OF THE CONTRAST CENSUS.
 * `census-low-contrast-text.cjs` walks TEXT NODES. The POS stepper has none: it is three
 * `<input>` elements, and `<input type="button" value="-">` carries its label in an ATTRIBUTE, so
 * the element has no child text node and a text-node census cannot see it at any threshold. That
 * is a structural blind spot, not a tuning problem — and it is why this surface's figures had been
 * computed by hand, which is exactly what a measurement should replace.
 *
 * AND THE STEPPER DOES NOT EXIST UNTIL THE CART DOES. `pos/index.blade.php` renders the row only
 * for items in the session cart, so a probe that just loads `/pos` measures an empty table and
 * reports nothing wrong with a control that was never on the page. This clicks a product first and
 * refuses if the row did not appear — an empty queue photographing its own empty state is the
 * failure this project has already paid for once.
 *
 * usage: node measure-pos-stepper-contrast.cjs <baseUrl>
 *        (drives all four combinations itself, server-side, via set-admin-preview-state.php)
 */
'use strict';
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.argv[2];
if (!BASE) { console.error('usage: measure-pos-stepper-contrast.cjs <baseUrl>'); process.exit(2); }

const PRODUCT_ID = process.env.POS_PRODUCT_ID || '1';
const STORE_ID = process.env.POS_STORE_ID || '1';
const REPO = path.resolve(process.env.AUDIT_REPO || path.join(__dirname, '../../../..'));
const TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const env = { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'), CACHE_STORE: 'file' };

const SCAN = () => {
    const num = (s) => (s.match(/[\d.]+/g) || []).map(Number);
    const lum = ([r, g, b]) => {
        const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
        return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
    };
    const ratio = (a, b) => {
        const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m);
        return Number(((x + 0.05) / (y + 0.05)).toFixed(2));
    };
    /* The COMPOSITED background: the first ancestor paint that is not fully transparent, blended
       over what is behind it. An un-composited tint is how a quick colour probe reported two FAILs
       the real harness did not see. */
    const painted = (el) => {
        const layers = [];
        for (let e = el; e; e = e.parentElement) {
            const c = num(getComputedStyle(e).backgroundColor);
            if (c.length >= 3 && (c[3] === undefined || c[3] > 0)) {
                layers.push([c[0], c[1], c[2], c[3] === undefined ? 1 : c[3]]);
                if ((c[3] === undefined ? 1 : c[3]) === 1) break;
            }
        }
        if (!layers.length) return [255, 255, 255];
        let out = layers.pop().slice(0, 3);
        while (layers.length) {
            const [r, g, b, a] = layers.pop();
            out = [0, 1, 2].map((i) => Math.round([r, g, b][i] * a + out[i] * (1 - a)));
        }
        return out;
    };
    const look = (sel, label) => [...document.querySelectorAll(sel)].slice(0, 1).map((el) => {
        const cs = getComputedStyle(el);
        const fg = num(cs.color).slice(0, 3);
        const bg = painted(el);
        const own = num(cs.backgroundColor);
        const border = num(cs.borderTopColor).slice(0, 3);
        const r = el.getBoundingClientRect();
        return {
            control: label, selector: sel,
            value: el.getAttribute('value') ?? el.value ?? '',
            ariaLabel: el.getAttribute('aria-label') || '',
            fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
            textRatio: ratio(fg, bg), textFloor: 4.5,
            ownBackground: cs.backgroundColor,
            borderColour: cs.borderTopColor,
            borderWidth: cs.borderTopWidth,
            /* 1.4.11 Non-text Contrast: a control boundary needs 3:1 against what is behind it.
               A border is only a boundary if it is actually drawn, so width is reported too. */
            borderRatio: (own.length >= 3 && (own[3] === undefined || own[3] > 0))
                ? ratio(border, painted(el.parentElement || document.body))
                : ratio(border, bg),
            borderFloor: 3,
            box: { w: Math.round(r.width), h: Math.round(r.height) },
            /* 2.5.8 Target Size (Minimum) is 24x24; 2.5.5 Target Size (Enhanced) is 44x44. */
            meets24: Math.round(r.width) >= 24 && Math.round(r.height) >= 24,
            meets44: Math.round(r.width) >= 44 && Math.round(r.height) >= 44,
        };
    });

    return {
        stylesheets: [...document.querySelectorAll('link[rel="stylesheet"]')]
            .map((l) => l.getAttribute('href') || '').filter((h) => /style|rtl/.test(h))
            .map((h) => h.split('?')[0].split('/').slice(-2).join('/')),
        lang: document.documentElement.getAttribute('lang') || '',
        dir: getComputedStyle(document.body).direction,
        debugBar: !!document.querySelector('.phpdebugbar'),
        cartRows: document.querySelectorAll('span.quantity.buttons_added').length,
        controls: [
            ...look('input.minus', 'decrease'),
            ...look('input.input-number', 'quantity field'),
            ...look('input.plus', 'increase'),
        ],
    };
};

(async () => {
    const b = await chromium.launch({ args: ['--no-sandbox'] });
    let failures = 0;

    for (const [theme, dir, lang] of [['light', 'ltr', 'en'], ['dark', 'ltr', 'en'], ['light', 'rtl', 'ar'], ['dark', 'rtl', 'ar']]) {
        execFileSync('php', [TOOL, '1', theme, dir, lang, 'merchant@example.test'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
        const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
        const p = await ctx.newPage();
        await p.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
        await p.fill('input[name="email"]', 'merchant@example.test');
        await p.fill('input[name="password"]', 'password');
        await Promise.all([p.waitForLoadState('domcontentloaded'), p.click('button[type="submit"]')]);
        await p.goto(`${BASE}/pos`, { waitUntil: 'domcontentloaded' });
        await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});

        /* PUT SOMETHING IN THE CART, THROUGH THE REAL ROUTE, or there is no stepper to measure.
           The cart lives in the SESSION, and this harness logs in afresh for each combination, so
           a cart seeded once outside it is invisible here -- the first version clicked a product
           tile, matched nothing, and all four legs correctly refused with `cartRows=0`. The session
           key is the one `pos/index.blade.php` computes: the request's last segment and the store
           id, i.e. `pos_1`. */
        const add = await p.goto(`${BASE}/addToCart/${PRODUCT_ID}/pos_${STORE_ID}`, { waitUntil: 'domcontentloaded' });
        if (!add || add.status() !== 200) { console.log(`  could not seed the cart: HTTP ${add ? add.status() : 'ERR'}`); }
        await p.goto(`${BASE}/pos`, { waitUntil: 'domcontentloaded' });
        await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
        await p.waitForTimeout(900);

        const o = await p.evaluate(SCAN);
        const leg = `${theme}/${dir}`;
        const premises = [];
        if (o.debugBar) premises.push('the debug bar is present');
        if (o.dir !== dir) premises.push(`rendered dir=${o.dir}`);
        if (o.cartRows === 0) premises.push('NO CART ROW: the stepper is not on the page, so any figure below is about a control that was never rendered');
        if (o.controls.length === 0) premises.push('no stepper control matched');

        console.log(`\n=== ${leg} (lang=${o.lang}) sheets=${o.stylesheets.join(',')} cartRows=${o.cartRows}`);
        if (premises.length) { console.log(`  PREMISE FAILED: ${premises.join('; ')}`); failures++; continue; }

        for (const c of o.controls) {
            const textVerdict = c.textRatio >= c.textFloor ? 'pass' : 'FAIL';
            const borderVerdict = c.borderRatio >= c.borderFloor ? 'pass' : 'FAIL';
            if (textVerdict === 'FAIL' || borderVerdict === 'FAIL' || !c.meets24) failures++;
            console.log(`  ${c.control.padEnd(14)} value="${c.value}" aria="${c.ariaLabel}"`);
            console.log(`      label  ${c.fg} on ${c.bg}  ${c.textRatio}:1 (needs ${c.textFloor}) ${textVerdict}`);
            console.log(`      border ${c.borderColour} @ ${c.borderWidth}  ${c.borderRatio}:1 (needs ${c.borderFloor}) ${borderVerdict}`);
            console.log(`      target ${c.box.w}x${c.box.h}  24px:${c.meets24 ? 'pass' : 'FAIL'}  44px:${c.meets44 ? 'pass' : 'below'}`);
        }
        await ctx.close();
    }

    await b.close();
    console.log(`\n${failures} finding(s) across 4 combinations`);
    process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(3); });
