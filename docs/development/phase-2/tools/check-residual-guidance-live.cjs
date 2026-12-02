#!/usr/bin/env node
'use strict';
/**
 * `P02-D9` / `P02-I2` / `P02-I4` / `P02-I5` — THE GUIDANCE THIS SLICE ADDED, AS A BROWSER RESOLVES
 * AND PAINTS IT.
 *
 * NO REAL CUSTOMER DATA. The tenant is `database/seed-p2dev.php`.
 *
 * WHAT THE PHP TESTS CANNOT SEE, AND WHY THIS FILE IS NOT OPTIONAL FOR THIS SLICE:
 *
 *   1. **THE ACCESSIBLE DESCRIPTION.** `ResidualFormFieldHelpTest` asserts the association in both
 *      directions against the rendered HTML. It cannot tell whether the browser RESOLVES the
 *      description: an `aria-describedby` pointing at an element that is `display:none`, or
 *      duplicated by a second element with the same id, is correct markup that reaches assistive
 *      technology differently. Here the id chain is resolved in the DOM and the text read back.
 *
 *   2. **CONTRAST ON THE SURFACE THE HINT IS ACTUALLY DRAWN ON.** Six of these eight screens are
 *      MODAL partials, and the host's Bootstrap `.modal-content` stays WHITE in dark mode, so the
 *      design system's dark `--ss-fg-muted` (#a7abb2) would render at 2.3:1 on it.
 *      `custom.css`/`rtl-custom.css` already override that to `--ss-grey-600`, and this harness is
 *      what checks the override really wins for the hints THIS slice added rather than only for the
 *      ones the rule was written for. Measured by compositing the real background up the ancestor
 *      chain, not by reading one element's declared colour — `CLAUDE.md`: *"a quick colour probe is
 *      NOT the instrument"*, because it reports an un-composited tint as a failure.
 *
 *   3. **BOTH DIRECTIONS AND BOTH THEMES, SET SERVER-SIDE.** The admin layout picks between four
 *      stylesheets on the server from `cust_darklayout` and `SITE_RTL`, so a browser-side
 *      `data-theme` is an attribute nothing consults. `set-preview-state.php` is used for exactly
 *      that reason.
 *
 * `APP_DEBUG=false` AND `DEBUGBAR_ENABLED=false` ARE PRECONDITIONS, NOT PREFERENCES: with the
 * debugbar in the page a contrast walk measures `span.phpdebugbar-badge` at 3.89:1 and reports
 * findings that are not in the product. The run ASSERTS the bar is absent rather than filtering it
 * out, so a misconfigured instance fails loudly instead of quietly adding findings.
 *
 * usage: node check-residual-guidance-live.cjs [baseUrl]
 *        the instance must be the documented preview (PHASE-02-HANDOFF.md) on port 8899
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.argv[2] || 'http://127.0.0.1:8899';
const REPO = path.join(__dirname, '..', '..', '..', '..');
const STORE_ID = '1';

/** Each screen: the modal-opening URL, and the fields whose help must resolve and pass AA. */
const SCREENS = [
    { label: 'category create', index: '/category', match: '/category/create', fields: ['parent_id'] },
    { label: 'coupon create', index: '/coupon', match: '/coupon/create', fields: ['discount_amount', 'coupon_limit', 'coupon_expiry_date'] },
    { label: 'attribute create', index: '/product-attributes', match: '/product-attributes/create', fields: ['name'] },
    { label: 'attribute option create', index: '/attribute-option/1', match: '/add-attribute-option', fields: ['terms'] },
];

let cases = 0;
const failures = [];

/*
 * `detail` IS THE FAILURE'S REASON AND IS PRINTED ONLY WHEN IT FAILS, which the first version got
 * wrong in a way worth recording: it printed the detail either way, so a passing case read
 * `ok  ... the index offers a visible modal trigger  [no visible a[data-ajax-popup] on /coupon]`
 * -- a line that says the opposite of its own verdict. `measured` is the figure a reader wants on
 * a PASS (a contrast ratio, the resolved text), so the two are separate arguments.
 */
const check = (label, ok, detail, measured) => {
    cases++;
    if (ok) {
        console.log('  ok    ' + label + (measured ? '  [' + measured + ']' : ''));
    } else {
        const line = label + (detail ? '  [' + detail + ']' : '');
        failures.push(line);
        console.log('  FAIL  ' + line);
    }
};

const setState = (theme, dir) => execFileSync('php',
    [path.join(__dirname, 'set-preview-state.php'), STORE_ID, theme, dir],
    { cwd: REPO, stdio: 'pipe' });

/*
 * THE LOCALE IS A SEPARATE SETTING FROM THE DIRECTION, AND THE FIRST RUN OF THIS HARNESS PROVED IT
 * THE HARD WAY. `set-preview-state.php` writes `SITE_RTL`, which chooses the RTL STYLESHEET; the
 * language `__()` answers in comes from the principal's own `users.language`, which `SetLocate`
 * re-resolves inside the request. So the Arabic legs of the first run measured RTL LAYOUT WITH
 * ENGLISH COPY and the output labelled them `ar` -- the harness lying about what it measured, which
 * is exactly the F8 failure `set-preview-state.php`'s own docblock exists to record. The locale is
 * now set per leg, and `SettingsChoiceGroupGuidanceTest::test_the_instructions_render_in_arabic`
 * is the precedent: assert through the principal's `language` column, never `app()->setLocale()`.
 */
const setLocale = (lang) => execFileSync('php',
    ['artisan', 'tinker', '--execute',
        `DB::table('users')->where('email','merchant@example.test')->update(['language'=>'${lang}']);`],
    { cwd: REPO, stdio: 'pipe' });

/*
 * THE CONTRAST WALK, IN THE PAGE. Composites every ancestor's background-color over white until an
 * opaque one is found, then measures the text colour against it. The alpha compositing is the part
 * a naive probe gets wrong: a 15% tint read as an opaque colour gives a figure that is nobody's.
 */
const PROBE = (selector) => {
    const parse = (c) => {
        const m = String(c).match(/rgba?\(([^)]+)\)/);
        if (!m) return null;
        const p = m[1].split(',').map((x) => parseFloat(x.trim()));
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
    const el = document.querySelector(selector);
    if (!el) return { missing: true };

    let bg = { r: 255, g: 255, b: 255, a: 1 };
    const stack = [];
    for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
        const c = parse(getComputedStyle(n).backgroundColor);
        if (c && c.a > 0) stack.unshift(c);
        if (c && c.a === 1) break;
    }
    for (const c of stack) bg = over(c, bg);

    const fg = over(parse(getComputedStyle(el).color) || { r: 0, g: 0, b: 0, a: 1 }, bg);
    const l1 = lum(fg), l2 = lum(bg);
    const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);

    return {
        ratio: Math.round(ratio * 100) / 100,
        text: (el.textContent || '').trim().slice(0, 60),
        fg: getComputedStyle(el).color,
        bg: 'rgb(' + Math.round(bg.r) + ', ' + Math.round(bg.g) + ', ' + Math.round(bg.b) + ')',
    };
};

(async () => {
    const browser = await chromium.launch();

    try {
        for (const [lang, dir, theme] of [['en', 'ltr', 'light'], ['en', 'ltr', 'dark'],
                                          ['ar', 'rtl', 'light'], ['ar', 'rtl', 'dark']]) {
            setState(theme, dir);
            setLocale(lang);

            const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
            const page = await context.newPage();

            await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
            await page.fill('input[name="email"]', 'merchant@example.test');
            await page.fill('input[name="password"]', 'password');
            await page.click('button[type="submit"]');
            await page.waitForLoadState('domcontentloaded');

            const combo = `${lang}/${dir}/${theme}`;

            for (const screen of SCREENS) {
                /*
                 * THE MODAL IS OPENED THE WAY A MERCHANT OPENS IT, AND THE FIRST VERSION OF THIS
                 * HARNESS DID NOT. It fetched the partial and injected it into a `<div
                 * class="modal-content">` of its own making -- which reproduced the CLASS and not
                 * the ANCESTOR CHAIN, so the hint's background composited to the page's dark body
                 * instead of the host dialog's white `.modal-content`, and it reported
                 * `2.41:1 rgb(91, 95, 102) on rgb(34, 36, 44)` in dark mode. That figure was the
                 * harness's own synthetic host: `--ss-grey-600` IS the correct colour there, and it
                 * is correct precisely because the real surface is white. CLAUDE.md's rule, in a
                 * new shape -- "a quick colour probe is NOT the instrument" is not only about
                 * reading one element's declared colour, it is about measuring the surface the
                 * thing is really drawn on.
                 *
                 * The second defect it had was a weak premise: `body.length > 200` is satisfied by
                 * a REFUSAL page, so three coupon fields read "no control" while the render case
                 * passed. The premise now asserts the control itself is in the dialog.
                 */
                await page.goto(BASE + screen.index, { waitUntil: 'domcontentloaded' });

                /* The trigger is matched on its OWN `data-url`, and filtered to the visible ones:
                   the first `a[data-ajax-popup]` on these screens is a row action inside a
                   DataTable that has not drawn yet, and clicking it times out on invisibility --
                   which the first run of this version did, after passing a check that only asked
                   whether SOME trigger existed. A premise that asks the weaker question is how a
                   harness reports the wrong thing confidently. */
                const trigger = page
                    .locator(`a[data-ajax-popup="true"][data-url*="${screen.match}"]:visible`)
                    .first();

                const triggers = await trigger.count();

                check(`${combo} · ${screen.label} · the index offers a visible modal trigger`,
                    triggers > 0, `no visible a[data-ajax-popup][data-url*="${screen.match}"] on ` + screen.index);

                if (triggers === 0) continue;

                await trigger.click();

                let opened = true;
                try {
                    await page.waitForSelector('#commanModel .modal-content form', { timeout: 15000 });
                } catch (e) {
                    opened = false;
                }

                const control = opened
                    ? await page.$(`#commanModel .modal-content [name="${screen.fields[0]}"]`)
                    : null;

                check(`${combo} · ${screen.label} · the dialog really holds its first control`,
                    control !== null,
                    opened ? `no [name="${screen.fields[0]}"] in the open dialog`
                        : 'the dialog never opened');

                if (control === null) continue;

                check(`${combo} · ${screen.label} · the debugbar is not in the page`,
                    (await page.$('.phpdebugbar')) === null,
                    'APP_DEBUG/DEBUGBAR_ENABLED must be off, or this walk measures its badges');

                /* The dialog really is the white surface the override is written for, asserted
                   rather than assumed -- the figure below means nothing without it. */
                const surface = await page.evaluate(() => getComputedStyle(
                    document.querySelector('#commanModel .modal-content')).backgroundColor);

                check(`${combo} · ${screen.label} · the host dialog is opaque`,
                    /rgba?\((\d+), (\d+), (\d+)(, 1)?\)/.test(surface), surface, surface);

                for (const field of screen.fields) {
                    const resolved = await page.evaluate((f) => {
                        const c = document.querySelector(`#commanModel .modal-content [name="${f}"]`);
                        if (!c) return { missing: 'control' };
                        const ref = c.getAttribute('aria-describedby');
                        if (!ref) return { missing: 'aria-describedby' };
                        const ids = ref.split(/\s+/);
                        return {
                            ref,
                            text: ids.map((id) => document.getElementById(id))
                                .filter(Boolean)
                                .map((el) => (el.textContent || '').trim()).join(' '),
                            duplicates: ids.map((id) => document.querySelectorAll('[id="' + id + '"]').length),
                        };
                    }, field);

                    check(`${combo} · ${screen.label} · ${field} · the browser resolves a description`,
                        !resolved.missing && resolved.text && resolved.text.length > 20,
                        resolved.missing ? 'no ' + resolved.missing
                            : JSON.stringify((resolved.text || '').slice(0, 48)),
                        resolved.missing ? '' : JSON.stringify((resolved.text || '').slice(0, 48)));

                    /* AND THE ARABIC LEG IS REALLY ARABIC. An undeclared `ar.json` key makes
                       `__()` return the ENGLISH key, so the Arabic screen reads in English with
                       nothing red anywhere -- the failure this case exists for, and the one the
                       first run of this harness committed by labelling an English string `ar`. */
                    if (lang === 'ar') {
                        check(`${combo} · ${screen.label} · ${field} · the description is in Arabic`,
                            !resolved.missing && /\p{Script=Arabic}/u.test(resolved.text || ''),
                            JSON.stringify((resolved.text || '').slice(0, 48)),
                            JSON.stringify((resolved.text || '').slice(0, 48)));
                    }

                    check(`${combo} · ${screen.label} · ${field} · the id is unique in the document`,
                        Array.isArray(resolved.duplicates)
                            && resolved.duplicates.every((n) => n === 1),
                        JSON.stringify(resolved.duplicates));

                    const probe = await page.evaluate(PROBE,
                        `#commanModel .modal-content #${field}-help`);

                    check(`${combo} · ${screen.label} · ${field} · hint clears AA 4.5:1`,
                        !probe.missing && probe.ratio >= 4.5,
                        probe.missing ? 'element missing'
                            : `${probe.ratio}:1  ${probe.fg} on ${probe.bg}`,
                        probe.missing ? '' : `${probe.ratio}:1  ${probe.fg} on ${probe.bg}`);
                }
            }

            await context.close();
        }
    } finally {
        await browser.close();
        setState('light', 'ltr');
        setLocale('en');
    }

    console.log(`\n${cases} cases, ${failures.length} failed`);

    if (failures.length) {
        console.log('\nFAILURES:\n  ' + failures.join('\n  '));
        process.exit(1);
    }
})();
