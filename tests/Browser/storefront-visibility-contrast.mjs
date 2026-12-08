/**
 * THE SEO-TAB VISIBILITY PANEL IN A REAL ENGINE: text contrast and RTL direction.
 *
 *   php tests/Browser/render-storefront-visibility.php /tmp/sv-shots
 *   SHOT_DIR=/tmp/sv-shots node tests/Browser/storefront-visibility-contrast.mjs
 *
 * Measures every TEXT NODE the panel renders, in English (LTR) and Arabic (RTL), light and dark,
 * on both arms of all three verdicts. Contrast is COMPOSITED: the foreground's alpha is blended
 * over the first opaque ancestor background, and the ancestor chain is walked rather than reading
 * one element's `color` -- a quick colour probe is not the instrument (CLAUDE.md §6).
 *
 * `.phpdebugbar` is excluded BY ANCESTOR. These pages carry no debug bar at all and the renderer
 * forced `app.debug = false`, so the exclusion is belt-and-braces rather than a correction.
 */
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '/opt/node-tools/node_modules/playwright/index.js')
    .then((m) => m.default || m);

const DIR = process.env.SHOT_DIR || (process.env.TMPDIR || '/tmp') + '/storefront-visibility-shots';
let fails = 0;
const check = (label, ok, detail = '') => {
    console.log(`${ok ? '  ok  ' : ' FAIL '} ${label}${detail ? '  -- ' + detail : ''}`);
    if (!ok) fails++;
};

const browser = await chromium.launch({ args: ['--no-sandbox'] });
const page = await browser.newPage({ viewport: { width: 1200, height: 900 } });

const WALK = () => {
    const parse = (c) => {
        const m = c.match(/rgba?\(([^)]+)\)/);
        if (!m) return null;
        const p = m[1].split(',').map((x) => parseFloat(x));
        return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
    };
    const over = (fg, bg) => ({
        r: fg.r * fg.a + bg.r * (1 - fg.a),
        g: fg.g * fg.a + bg.g * (1 - fg.a),
        b: fg.b * fg.a + bg.b * (1 - fg.a),
        a: 1,
    });
    const lum = (c) => {
        const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
        return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
    };
    const ratio = (a, b) => {
        const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
        return (x + 0.05) / (y + 0.05);
    };
    const bgOf = (el) => {
        // Every background from the element up, composited bottom-up onto white/black fallback.
        const stack = [];
        for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
            const c = parse(getComputedStyle(n).backgroundColor);
            if (c && c.a > 0) stack.push(c);
            if (c && c.a === 1) break;
        }
        let base = { r: 255, g: 255, b: 255, a: 1 };
        for (let i = stack.length - 1; i >= 0; i--) base = over(stack[i], base);
        return base;
    };

    const out = [];
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    let node;
    while ((node = walker.nextNode())) {
        const text = node.data.replace(/\s+/g, ' ').trim();
        if (!text) continue;
        const el = node.parentElement;
        if (!el || el.closest('.phpdebugbar')) continue;
        const st = getComputedStyle(el);
        if (st.display === 'none' || st.visibility === 'hidden' || parseFloat(st.opacity) === 0) continue;
        const r = el.getBoundingClientRect();
        if (r.width === 0 || r.height === 0) continue;

        const bg = bgOf(el);
        const fgRaw = parse(st.color);
        const fg = over(fgRaw, bg);
        const px = parseFloat(st.fontSize);
        const bold = parseInt(st.fontWeight, 10) >= 700 || ['bold', 'bolder'].includes(st.fontWeight);
        const large = px >= 24 || (bold && px >= 18.66);
        out.push({
            text: text.slice(0, 60),
            tag: el.tagName.toLowerCase(),
            cls: el.className && typeof el.className === 'string' ? el.className : '',
            ratio: Math.round(ratio(fg, bg) * 100) / 100,
            need: large ? 3 : 4.5,
            px, bold,
        });
    }
    return out;
};

const files = [
    'visibility-en-good-light.html', 'visibility-en-good-dark.html',
    'visibility-en-bad-light.html', 'visibility-en-bad-dark.html',
    'visibility-ar-good-light.html', 'visibility-ar-good-dark.html',
    'visibility-ar-bad-light.html', 'visibility-ar-bad-dark.html',
];

// --------------------------------------------------------------------------------------------
// PREMISE FIRST: the dark pages must really be dark. The first run of this harness wrote
// `data-theme="dark"` where the design system reads `data-ss-theme`, so all four dark pages
// measured BYTE-IDENTICAL to their light twins and every check passed -- clean for the wrong
// reason, and indistinguishable from "both themes pass" in the output. The theme is now asserted
// off <html>'s own resolved tokens before any ratio is believed.
// --------------------------------------------------------------------------------------------
for (const f of files) {
    await page.goto('file://' + DIR + '/' + f);
    const t = await page.evaluate(() => {
        const cs = getComputedStyle(document.documentElement);
        return { bg: cs.getPropertyValue('--ss-bg').trim(), fg: cs.getPropertyValue('--ss-fg').trim() };
    });
    const wantDark = f.includes('-dark');
    check(`${f}: the page is really ${wantDark ? 'DARK' : 'LIGHT'}`,
        wantDark ? t.bg === '#1b1f25' && t.fg === '#e8eaed' : t.bg === '#f6f7f8' && t.fg === '#1a1d23',
        `--ss-bg ${t.bg}, --ss-fg ${t.fg}`);
}

for (const f of files) {
    await page.goto('file://' + DIR + '/' + f);
    const nodes = await page.evaluate(WALK);
    const bad = nodes.filter((n) => n.ratio < n.need);
    check(`${f}: ${nodes.length} text nodes, every one meets WCAG AA`, bad.length === 0,
        bad.length ? bad.map((n) => `${n.ratio}:1 (needs ${n.need}) <${n.tag} class="${n.cls}"> "${n.text}"`).join(' | ')
                   : `worst ${Math.min(...nodes.map((n) => n.ratio))}:1`);

    // Nothing may be invisible: a 1.00:1 reading is the white-on-white defect CLAUDE.md records.
    const invisible = nodes.filter((n) => n.ratio < 1.5);
    check(`${f}: no text is effectively invisible`, invisible.length === 0,
        invisible.map((n) => `${n.ratio}:1 "${n.text}"`).join(' | '));
}

// --------------------------------------------------------------------------------------------
// RTL: on the Arabic pages every URL must still read left to right, and the panel must not
// overflow its own column.
// --------------------------------------------------------------------------------------------
for (const f of ['visibility-ar-good-light.html', 'visibility-ar-bad-light.html']) {
    await page.goto('file://' + DIR + '/' + f);

    const dirs = await page.evaluate(() => {
        const out = [];
        for (const el of document.querySelectorAll('#storefront_visibility [dir]')) {
            out.push({ dir: el.getAttribute('dir'), text: (el.textContent || '').trim().slice(0, 48) });
        }
        return out;
    });
    const ltrCount = dirs.filter((d) => d.dir === 'ltr').length;
    check(`${f}: every address and locale tag is pinned dir="ltr" (${ltrCount} of ${dirs.length})`,
        dirs.length > 0 && dirs.every((d) => d.dir === 'ltr'),
        dirs.filter((d) => d.dir !== 'ltr').map((d) => `${d.dir}: ${d.text}`).join(' | '));

    // A URL laid out right-to-left would put its scheme on the right.
    const reads = await page.evaluate(() => {
        const a = document.querySelector('#storefront_visibility a[dir="ltr"]');
        if (!a) return null;
        const w = document.createTreeWalker(a, NodeFilter.SHOW_TEXT);
        const n = w.nextNode();
        const at = n.data.indexOf('https');
        const slash = n.data.indexOf('sitemap');
        if (at < 0 || slash < 0) return null;
        const box = (i, len) => { const r = document.createRange(); r.setStart(n, i); r.setEnd(n, i + len); return r.getBoundingClientRect(); };
        return { scheme: box(at, 5).left, tail: box(slash, 7).left };
    });
    check(`${f}: the sitemap address reads scheme-first in an RTL page`,
        reads !== null && reads.scheme < reads.tail,
        reads ? `scheme at x=${Math.round(reads.scheme)}, "sitemap" at x=${Math.round(reads.tail)}` : 'probe found no address');

    const overflow = await page.evaluate(() => {
        const r = document.getElementById('storefront_visibility').getBoundingClientRect();
        return { right: r.right, docWidth: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth };
    });
    check(`${f}: the panel does not overflow the page horizontally`,
        overflow.scroll <= overflow.docWidth + 1,
        `scrollWidth ${overflow.scroll} vs clientWidth ${overflow.docWidth}`);
}

await browser.close();
console.log(`\n${fails === 0 ? 'ALL CHECKS PASSED' : fails + ' CHECK(S) FAILED'}  (APP_DEBUG=false, .phpdebugbar excluded by ancestor)`);
process.exit(fails === 0 ? 0 : 1);
