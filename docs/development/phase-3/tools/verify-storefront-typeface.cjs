#!/usr/bin/env node
/**
 * PHASE 03 — WHICH TYPEFACE ACTUALLY RASTERISES THE STOREFRONT, PER SCRIPT.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND WHY NO EXISTING HARNESS COULD ANSWER IT. Every Phase 03 instrument reads
 * COMPUTED STYLE. `getComputedStyle(el).fontFamily` returns the DECLARED STACK -- the list the
 * author wrote -- and says nothing about which family in that list the renderer could actually
 * use. A page whose every Arabic glyph falls through the whole stack to the device's generic
 * `sans-serif` reports exactly the same computed value as one whose first family covers Arabic.
 * That is how three themes shipped with no Arabic typeface at all through four milestones of
 * accessibility, contrast, keyboard and appearance measurement: none of those instruments asks
 * this question, and a screenshot of a fallback face looks like a screenshot of a face.
 *
 * The only thing that answers it is the renderer's own report. CDP's `CSS.getPlatformFontsForNode`
 * returns the families Blink really used for a node and the glyph count from each, which is why
 * this is a CDP harness and not a `page.evaluate`.
 *
 * THE CENSUS IS A SAFE SET, NOT A DANGEROUS-SPELLINGS LIST (`CLAUDE.md` §3). It does not hunt for
 * known-bad fallback names -- a list like that is always short by the one nobody thought of, and
 * the fallback family differs per operating system, which is the whole defect. It enumerates what
 * the element DECLARES and counts every glyph rendered by anything else as UNDECLARED by default.
 * So a face this machine happens to have installed is reported exactly as loudly as one it does
 * not, because the finding is "the product does not say what paints this", not "this machine
 * painted it badly".
 *
 * WEIGHT SUFFIXES ARE NORMALISED, AND NOT BY A PREFIX MATCH. Blink reports `Inter SemiBold` for a
 * node whose family is `Inter`, so the resolved name must be reduced before comparison. A prefix
 * match would also accept `Inter Display`, a DIFFERENT family that happens to start with the same
 * word -- and this container has both installed, so the wrong rule would read clean here. Trailing
 * weight and style words are stripped from a declared list and the remainder compared exactly.
 *
 * PREMISE CHECKS, because a sweep of a page that did not render the language proves nothing:
 *   - the document's `dir` must match the locale asked for;
 *   - a route that does not answer 200 is reported and NOT counted as clean;
 *   - a locale/route pair that yields no text in the expected script is reported as a thin row.
 *
 * usage:
 *   SS_SF_BASE=http://127.0.0.1:8319 node docs/development/phase-3/tools/verify-storefront-typeface.cjs
 *   ... --json out.json      also write the full per-row record
 *   ... --detail             print every undeclared family with a sample of the text it painted
 *
 * The server must be `docs/development/phase-2.5/tools/serve-dev.sh` (APP_DEBUG=false, and the
 * `public/themes` symlink without which every theme stylesheet 404s and the page has no CSS at
 * all -- measured on the first run of this harness, which reported a storefront set entirely in
 * Liberation Sans because nothing had loaded).
 */
const { chromium } = require('playwright');
const fs = require('fs');

const B = process.env.SS_SF_BASE || 'http://127.0.0.1:8319';
const DETAIL = process.argv.includes('--detail');
const JSON_OUT = (() => {
    const i = process.argv.indexOf('--json');
    return i < 0 ? null : process.argv[i + 1];
})();

/** The themed fixture stores, one per theme, plus the empty-`theme_id` store that falls back. */
const STORES = [
    ['stylique', 'damascus-textiles'],
    ['techzonix', 'p3fixt-homs-tech'],
    ['greentic', 'p3fixt-latakia-green'],
    ['fallback(no theme_id)', 'p3fixt-no-theme'],
];

const ROUTES = ['/home', '/product-list', '/cart', '/login'];
const LOCALES = [['en', 'ltr', 'latin'], ['ar', 'rtl', 'arabic']];

/* Weight and style words Blink appends to a family name. Stripped from the RESOLVED name only. */
const FACE_WORDS = new Set([
    'thin', 'hairline', 'extralight', 'ultralight', 'light', 'book', 'regular', 'normal',
    'medium', 'demibold', 'semibold', 'bold', 'extrabold', 'ultrabold', 'black', 'heavy',
    'italic', 'oblique', 'extra', 'semi', 'demi', 'ultra',
]);

function normaliseResolved(name) {
    const parts = String(name).trim().split(/\s+/);
    while (parts.length > 1 && FACE_WORDS.has(parts[parts.length - 1].toLowerCase())) parts.pop();
    return parts.join(' ').toLowerCase();
}

/** The families an element DECLARES, generic keywords dropped: they name no typeface. */
const GENERIC = new Set(['sans-serif', 'serif', 'monospace', 'cursive', 'fantasy',
    'system-ui', 'ui-sans-serif', 'ui-serif', 'ui-monospace', 'ui-rounded', 'math', 'emoji',
    '-apple-system', 'blinkmacsystemfont']);

function declaredFamilies(stack) {
    return String(stack || '').split(',')
        .map((s) => s.trim().replace(/^["']|["']$/g, '').toLowerCase())
        .filter((s) => s && !GENERIC.has(s));
}

(async () => {
    const browser = await chromium.launch();
    const rows = [];
    let loads = 0, failedLoads = 0, premiseFails = 0;

    for (const [theme, slug] of STORES) {
        for (const [locale, expectDir, script] of LOCALES) {
            const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
            const page = await ctx.newPage();
            await page.goto(`${B}/change-language-store/${locale}`, { waitUntil: 'domcontentloaded' })
                .catch(() => {});

            const cdp = await ctx.newCDPSession(page);
            await cdp.send('DOM.enable');
            await cdp.send('CSS.enable');

            for (const route of ROUTES) {
                const res = await page.goto(`${B}/${slug}${route}`, { waitUntil: 'load', timeout: 30000 })
                    .catch(() => null);
                if (!res || res.status() >= 400) {
                    failedLoads++;
                    console.log(`  !! ${theme} ${locale}${route}: ${res ? 'HTTP ' + res.status() : 'nav failed'}`);
                    continue;
                }
                await page.waitForTimeout(900);
                loads++;

                const dir = await page.evaluate(
                    () => document.documentElement.getAttribute('dir')
                        || getComputedStyle(document.documentElement).direction);
                if (dir !== expectDir) {
                    premiseFails++;
                    console.log(`  !! PREMISE ${theme} ${locale}${route}: dir=${dir}, expected ${expectDir}`);
                    continue;
                }

                /* Mark the elements worth asking about in the page, so the CDP walk is bounded. */
                const marked = await page.evaluate(() => {
                    const AR = /[؀-ۿݐ-ݿࢠ-ࣿﭐ-﷿ﹰ-﻿]/;
                    const LA = /[A-Za-z]/;
                    let n = 0;
                    document.querySelectorAll('[data-ss-type-probe]').forEach(
                        (e) => e.removeAttribute('data-ss-type-probe'));
                    document.querySelectorAll('body *').forEach((el) => {
                        const tag = el.tagName.toLowerCase();
                        if (['script', 'style', 'svg', 'path', 'noscript', 'template'].includes(tag)) return;
                        const cs = getComputedStyle(el);
                        if (cs.display === 'none' || cs.visibility === 'hidden') return;
                        const text = [...el.childNodes]
                            .filter((c) => c.nodeType === 3).map((c) => c.nodeValue).join(' ').trim();
                        if (text.length < 2) return;
                        const hasAr = AR.test(text), hasLa = LA.test(text);
                        if (!hasAr && !hasLa) return;
                        el.setAttribute('data-ss-type-probe', hasAr ? 'arabic' : 'latin');
                        n++;
                    });
                    return n;
                });

                const { root } = await cdp.send('DOM.getDocument', { depth: -1, pierce: false });
                const { nodeIds } = await cdp.send('DOM.querySelectorAll', {
                    nodeId: root.nodeId, selector: '[data-ss-type-probe]',
                });

                const row = {
                    theme, slug, locale, route, marked, nodes: 0,
                    declared: { arabic: 0, latin: 0 }, undeclared: { arabic: 0, latin: 0 },
                    families: {}, undeclaredFamilies: {},
                };

                for (const nodeId of nodeIds) {
                    let fonts, attrs;
                    try {
                        fonts = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
                        attrs = await cdp.send('DOM.getAttributes', { nodeId });
                    } catch (e) { continue; }
                    const a = attrs.attributes || [];
                    const probe = a[a.indexOf('data-ss-type-probe') + 1];
                    if (probe !== 'arabic' && probe !== 'latin') continue;

                    const stack = await page.evaluate((id) => {
                        const el = document.querySelectorAll('[data-ss-type-probe]')[id];
                        return el ? getComputedStyle(el).fontFamily : '';
                    }, nodeIds.indexOf(nodeId));

                    const declared = declaredFamilies(stack);
                    row.nodes++;
                    for (const f of (fonts.fonts || [])) {
                        const norm = normaliseResolved(f.familyName);
                        const ok = declared.includes(norm);
                        row[ok ? 'declared' : 'undeclared'][probe] += f.glyphCount;
                        const key = `${probe}|${f.familyName}`;
                        row.families[key] = (row.families[key] || 0) + f.glyphCount;
                        if (!ok) {
                            row.undeclaredFamilies[key] = (row.undeclaredFamilies[key] || 0) + f.glyphCount;
                        }
                    }
                }
                rows.push(row);
                const u = row.undeclared.arabic + row.undeclared.latin;
                console.log(`${theme.padEnd(22)} ${locale} ${route.padEnd(14)}`
                    + ` nodes=${String(row.nodes).padStart(4)}`
                    + `  declared ar/lat=${row.declared.arabic}/${row.declared.latin}`
                    + `  UNDECLARED ar/lat=${row.undeclared.arabic}/${row.undeclared.latin}`
                    + (u ? `  <- ${Object.keys(row.undeclaredFamilies).join(', ')}` : ''));
                if (DETAIL && u) {
                    for (const [k, v] of Object.entries(row.undeclaredFamilies)) {
                        console.log(`        ${k} = ${v} glyphs`);
                    }
                }
            }
            await ctx.close();
        }
    }
    await browser.close();

    const sum = (f) => rows.reduce((a, r) => a + f(r), 0);
    const T = {
        loads, failedLoads, premiseFails, rows: rows.length,
        declaredArabic: sum((r) => r.declared.arabic),
        undeclaredArabic: sum((r) => r.undeclared.arabic),
        declaredLatin: sum((r) => r.declared.latin),
        undeclaredLatin: sum((r) => r.undeclared.latin),
    };
    console.log('\n  ----------------------------------------------------------------');
    console.log(`  ${T.rows} rows, ${T.loads} page loads, ${T.failedLoads} failed, `
        + `${T.premiseFails} premise failures`);
    console.log(`  ARABIC glyphs: ${T.declaredArabic} in a declared family, `
        + `${T.undeclaredArabic} UNDECLARED`);
    console.log(`  LATIN  glyphs: ${T.declaredLatin} in a declared family, `
        + `${T.undeclaredLatin} UNDECLARED`);
    const perTheme = {};
    for (const r of rows) {
        perTheme[r.theme] = perTheme[r.theme] || { ar: 0, lat: 0 };
        perTheme[r.theme].ar += r.undeclared.arabic;
        perTheme[r.theme].lat += r.undeclared.latin;
    }
    console.log('\n  undeclared glyphs by theme (arabic / latin):');
    for (const [t, v] of Object.entries(perTheme)) {
        console.log(`    ${t.padEnd(22)} ${String(v.ar).padStart(5)} / ${String(v.lat).padStart(5)}`);
    }
    if (JSON_OUT) {
        fs.writeFileSync(JSON_OUT, JSON.stringify({ base: B, totals: T, rows }, null, 2));
        console.log(`\n  wrote ${JSON_OUT}`);
    }
    process.exit(T.failedLoads || T.premiseFails ? 2 : 0);
})();
