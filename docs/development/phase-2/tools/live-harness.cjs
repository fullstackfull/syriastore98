'use strict';
/**
 * THE THREE WAYS A LIVE HARNESS IN THIS PROJECT HAS LIED, MADE IMPOSSIBLE BY CONSTRUCTION.
 * =================================================================================================
 *
 * Every one of these was a real false reading, found only because a second run contradicted the
 * first. Remembering them is not a control; this module is.
 *
 *   1. **MARKUP THE HARNESS BUILT ITSELF.** `check-f204-confirmation-gates-submit.cjs` assembles a
 *      page and `page.setContent`s it; the first version of `check-residual-guidance-live.cjs`
 *      injected a modal partial into a `<div class="modal-content">` of its own making. That
 *      reproduced the CLASS and not the ANCESTOR CHAIN, so a hint's background composited against
 *      the dark body instead of the host dialog's permanently white `.modal-content`, and the run
 *      reported `2.41:1` — a figure that was nobody's but the harness's.
 *      **CONSTRUCTED AWAY:** `openModal()` and `openPage()` are the only ways in, they both
 *      `page.goto()` a real URL and click a real trigger, and `setContent` appears nowhere in this
 *      module. There is no function here that takes HTML.
 *
 *   2. **A PREMISE WEAK ENOUGH FOR A REFUSAL PAGE TO SATISFY.** `body.length > 200` passed on a
 *      `Permission denied.` redirect, so three coupon fields read "no control" while the case that
 *      was supposed to prove the page had rendered passed.
 *      **CONSTRUCTED AWAY:** `identity` is a REQUIRED argument. Both openers throw if it is
 *      missing, and fail the case if the selector is not in the live DOM. A page can only be
 *      measured after something only that page has was found on it.
 *
 *   3. **DIRECTION AND LANGUAGE SET FROM TWO PLACES.** `set-preview-state.php` writes `SITE_RTL`,
 *      which picks the RTL STYLESHEET; the language `__()` answers in is the principal's
 *      `users.language`. Setting one and labelling the run by the other measured **RTL layout with
 *      English copy** and printed `ar`.
 *      **CONSTRUCTED AWAY:** a leg is ONE record in `LEGS`. `applyLeg()` writes the stylesheet
 *      direction AND the principal's language from that single record — there is no argument for
 *      either on its own — and `verifyLeg()` then reads the SERVED page back and fails unless the
 *      stylesheet really is the directional one the record names AND a string only that language
 *      renders is present. Layout and copy cannot be reported as agreeing unless they do.
 *
 * usage: require('./live-harness.cjs')
 */
const { execFileSync } = require('child_process');
const path = require('path');

const REPO = path.join(__dirname, '..', '..', '..', '..');
const TOOLS = __dirname;

/**
 * A leg is a single record. Direction, theme and language are not separately settable.
 *
 * `copyProbe` is a string the admin chrome renders in that language and ONLY in that language, so
 * it is evidence about the locale rather than about the stylesheet. For `ar` it is any Arabic-script
 * run; for `en` it is a word `ar.json` translates, so its presence means the English copy is live.
 */
const LEGS = [
    { id: 'en/ltr/light', lang: 'en', dir: 'ltr', theme: 'light' },
    { id: 'en/ltr/dark', lang: 'en', dir: 'ltr', theme: 'dark' },
    { id: 'ar/rtl/light', lang: 'ar', dir: 'rtl', theme: 'light' },
    { id: 'ar/rtl/dark', lang: 'ar', dir: 'rtl', theme: 'dark' },
];

/** Writes the stylesheet direction, the theme and the locale -- from one record, in one call. */
function applyLeg(leg, storeId, merchantEmail) {
    execFileSync('php', [path.join(TOOLS, 'set-preview-state.php'), String(storeId), leg.theme, leg.dir],
        { cwd: REPO, stdio: 'pipe' });

    execFileSync('php', ['artisan', 'tinker', '--execute',
        `DB::table('users')->where('email','${merchantEmail}')->update(['language'=>'${leg.lang}']);`
        + ` (new App\\Models\\User)->flushCache(); Cache::flush();`],
        { cwd: REPO, stdio: 'pipe' });
}

/**
 * Reads the SERVED page back and proves the leg really is what it says.
 *
 * Two independent facts, because one of them alone is how defect 3 happened:
 *   - the directional stylesheet the layout chose server-side (`rtl-style*.css` for rtl), and
 *   - whether the page's copy is in the leg's language.
 */
async function verifyLeg(page, leg, check) {
    const seen = await page.evaluate(() => {
        const sheets = Array.prototype.map.call(
            document.querySelectorAll('link[rel="stylesheet"]'), (l) => l.getAttribute('href') || '');
        return {
            sheets: sheets.join(' '),
            dir: document.documentElement.getAttribute('dir') || document.body.getAttribute('dir') || '',
            arabic: /[؀-ۿ]/.test(document.body.innerText || ''),
        };
    });

    /*
     * `rtl-custom.css` IS THE SIGNAL, and the first version of this got it wrong in the direction
     * that matters: it tested `/rtl-style/`, which the layout emits for RTL+DARK
     * (`rtl-style-dark.css`) but NOT for RTL+LIGHT -- that branch is `style-rtl.css`
     * (layouts/app.blade.php:203). So the ar/rtl/light leg reported the SERVER had chosen the wrong
     * stylesheet when it had chosen the right one: a harness defect that would have been read as an
     * application defect. `rtl-custom.css` is in BOTH RTL branches and in neither LTR branch, so it
     * is the one token that answers the question asked.
     */
    const rtlSheet = /rtl-custom\.css/.test(seen.sheets);
    const darkSheet = /style-dark\.css|rtl-style-dark\.css/.test(seen.sheets);

    check(`${leg.id} · the SERVER chose the ${leg.dir} stylesheet`,
        rtlSheet === (leg.dir === 'rtl'),
        `rtl-style present=${rtlSheet}, expected=${leg.dir === 'rtl'} (sheets: ${seen.sheets.slice(0, 160)})`,
        `dir attr=${seen.dir || '(none)'}`);

    check(`${leg.id} · the SERVER chose the ${leg.theme} stylesheet`,
        darkSheet === (leg.theme === 'dark'),
        `dark sheet present=${darkSheet}, expected=${leg.theme === 'dark'}`);

    /* THE PART THAT CAUGHT THE LIE. An Arabic leg whose copy is English is a run measuring RTL
       layout with the wrong locale, and it used to print `ar` regardless. */
    check(`${leg.id} · the page's COPY is in ${leg.lang}, not only its layout`,
        seen.arabic === (leg.lang === 'ar'),
        `arabic script on the page=${seen.arabic}, expected=${leg.lang === 'ar'}`);

    return seen;
}

/** Signs in through the real login form. */
async function signIn(page, base, email, password) {
    await page.goto(base + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await page.click('button[type="submit"]');
    await page.waitForLoadState('domcontentloaded');
}

/**
 * Goes to a real URL and refuses to measure it until `identity` is on it.
 *
 * @param {string} identity a selector only the intended page has. REQUIRED -- see defect 2.
 * @returns {boolean} whether the page may be measured
 */
async function openPage(page, base, url, identity, label, check) {
    if (!identity) {
        throw new Error('openPage requires an identity selector: a page nobody proved had rendered '
            + 'is how `body.length > 200` passed on a refusal page');
    }

    await page.goto(base + url, { waitUntil: 'domcontentloaded' });

    const present = (await page.$(identity)) !== null;

    check(`${label} · the page really rendered`, present,
        `no ${identity} at ${url} -- a refusal or a redirect, not the page`);

    return present;
}

/**
 * Opens a real AJAX modal the way a merchant does: go to the index, click the VISIBLE trigger whose
 * own `data-url` matches, wait for the host dialog, then prove `identity` is inside THAT dialog.
 *
 * The ancestor chain is the host's, because the host opened it. See defect 1.
 */
async function openModal(page, base, { index, indexIdentity, match, identity, label }, check) {
    if (!identity || !indexIdentity) {
        throw new Error('openModal requires an identity selector inside the dialog AND one for the '
            + 'index page: without the second, "no trigger found" cannot be told apart from "the '
            + 'index was a refusal page", which is how a weak premise lies');
    }

    await page.goto(base + index, { waitUntil: 'domcontentloaded' });

    const indexRendered = (await page.$(indexIdentity)) !== null;

    check(`${label} · the index page really rendered`, indexRendered,
        `no ${indexIdentity} at ${index} -- a refusal or a redirect, not the index`);

    if (!indexRendered) {
        return false;
    }

    /*
     * ROW ACTIONS ARE DRAWN BY DataTables AFTER ITS OWN AJAX, so counting at `domcontentloaded`
     * finds nothing and reports "no trigger" for a page whose trigger simply has not arrived --
     * measured, on all four legs, for both the category and the coupon row action. Waited for.
     */
    const trigger = page.locator(`[data-ajax-popup="true"][data-url*="${match}"]:visible`).first();

    let triggers = 0;
    try {
        await trigger.waitFor({ state: 'visible', timeout: 20000 });
        triggers = 1;
    } catch (e) {
        triggers = 0;
    }

    check(`${label} · the index offers a visible modal trigger`, triggers > 0,
        `no visible [data-ajax-popup][data-url*="${match}"] on ${index} after 20s`);

    if (triggers === 0) {
        return false;
    }

    await trigger.click();

    let opened = true;
    try {
        await page.waitForSelector('#commanModel .modal-content form', { timeout: 20000 });
    } catch (e) {
        opened = false;
    }

    const inDialog = opened
        ? (await page.$(`#commanModel .modal-content ${identity}`)) !== null
        : false;

    check(`${label} · the dialog really holds ${identity}`, inDialog,
        opened ? `the dialog opened without ${identity}` : 'the dialog never opened');

    if (!inDialog) {
        return false;
    }

    /* The debugbar is `position: fixed` with z-index 6000000 and has covered real controls in this
       project. Asserted absent rather than filtered, so a misconfigured instance fails loudly. */
    check(`${label} · the debugbar is not in the page`,
        (await page.$('.phpdebugbar')) === null,
        'APP_DEBUG/DEBUGBAR_ENABLED must be off on the preview instance');

    return true;
}

/** Composites the real ancestor backgrounds and returns a contrast ratio. In-page function. */
const CONTRAST_PROBE = (selector) => {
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
    const l1 = lum(fg); const l2 = lum(bg);

    return {
        ratio: Math.round(((Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05)) * 100) / 100,
        text: (el.textContent || '').trim().slice(0, 70),
        bg: 'rgb(' + Math.round(bg.r) + ', ' + Math.round(bg.g) + ', ' + Math.round(bg.b) + ')',
    };
};

/** `detail` prints only on a FAIL, `measured` only on a PASS -- a passing line that prints the
 *  failure's reason says the opposite of its own verdict, which an earlier harness really did. */
function reporter() {
    const state = { cases: 0, failures: [] };

    state.check = (label, ok, detail, measured) => {
        state.cases++;
        if (ok) {
            console.log('  ok    ' + label + (measured ? '  [' + measured + ']' : ''));
        } else {
            const line = label + (detail ? '  [' + detail + ']' : '');
            state.failures.push(line);
            console.log('  FAIL  ' + line);
        }
    };

    return state;
}

module.exports = { LEGS, applyLeg, verifyLeg, signIn, openPage, openModal, CONTRAST_PROBE, reporter, REPO };
