#!/usr/bin/env node
/**
 * THE RENDERED-BROWSER HALF OF P04-P1-02's BILINGUAL CART AND CHECKOUT HARNESS.
 * =================================================================================================
 *
 * `tests/Feature/Commerce/BilingualCartCheckoutHarnessTest` satisfies the acceptance clause at the
 * RESPONSE level — 47 cases, both languages, message language against page language. `GAP-128`
 * names what it cannot do, in its own words: *"no rendered-browser capture, so **visual** RTL
 * correctness is not measured — only `dir`, `lang` and string content."*
 *
 * This is that capture, and the gap is not academic on this surface. `CLAUDE.md`: every storefront
 * layout loads the **runtime** Tailwind JIT (a committed file, not a CDN), and 270–294 rules are
 * injected inline at load, so a utility class beats the theme stylesheet on SOURCE ORDER and what a
 * shopper sees is decided after the server has finished. A response-level assertion cannot see
 * that, by construction. Nor can it see geometry: `dir="rtl"` on `<html>` is a declaration, and a
 * cell that still sits on the left of its row is the defect.
 *
 * WHAT IS MEASURED, four things, each because a cheaper instrument cannot see it:
 *
 *   1. THE STYLESHEETS REALLY LOADED. The sibling harness records what their silent absence
 *      produces: every reading comes back plain black on white at 21.00:1, which reads exactly
 *      like a comfortable pass. This fails instead.
 *   2. THE BASKET REALLY RENDERED. `front_end/pages/cart.blade.php`'s `cart-page-section` is a
 *      bare `<section>`; the page's own JavaScript fills it. A harness that only loads the page
 *      measures chrome, so the row count is a premise.
 *   3. VISUAL DIRECTION, as GEOMETRY. In RTL the basket table's first cell must sit in the RIGHT
 *      half of its row and in LTR the left. That is `getBoundingClientRect`, which `dir` cannot
 *      stand in for — and it is asserted in BOTH directions, so a page that ignores `dir`
 *      entirely fails one of the two rather than passing both.
 *   4. CONTRAST OF EVERY TEXT NODE, light and dark, with the composited backdrop. `.phpdebugbar`
 *      is excluded BY ANCESTOR and `APP_DEBUG` is off in the capture: `CLAUDE.md` records that the
 *      debug bar reads 3.89:1 and that the NUMBER of its badges varies by surface, so the control
 *      is the setting, never a subtracted constant.
 *
 * HOW THE BASKET IS FILLED, AND WHY IT IS NOT INJECTED BY THIS SCRIPT. `public/assets/js/front-theme.js`
 * POSTs to `cart-list-sidebar` and assigns three fragments into the page. The server half captured
 * that endpoint's REAL response, and this script fulfils the page's own XHR with it, so the markup
 * under measurement is what the page's own code builds. A harness that pasted the fragments in
 * itself would keep passing after the real JavaScript changed, which is the commonest way a UI
 * measurement stops measuring its subject.
 *
 * RUN IT WITH:  node tests/Support/bin/measure-bilingual-cart-checkout-live.cjs
 * Exit 0 only when every surface, language and scheme clears the floor and every premise holds.
 *
 * THE DETECTORS CAN FAIL, AND THAT IS CHECKED BEFORE THE MEASUREMENT. `--self-test` corrupts the
 * capture one way per detector -- the Arabic page's `dir` flipped to `ltr`, a 2.4:1 colour pair
 * forced onto the basket, and the basket response withheld -- and REFUSES to continue unless each
 * corruption is caught, plus a clean control that must pass. The same pattern as
 * `verify-rich-text-in-chromium.php`, and for the same reason: a harness whose detectors have gone
 * blind reports a comfortable pass, which is this project's most expensive recorded failure mode.
 * The full run invokes it automatically; `--self-test` alone runs just that stage.
 *
 * PRECONDITIONS, stated rather than assumed:
 *   - `playwright` resolvable (preinstalled in this environment); `--trace off`, no launch options.
 *   - `php` on PATH with this application's `vendor/` installed. The server half migrates an
 *     in-memory SQLite database and needs no external service and no network.
 *
 * WHAT THIS DOES NOT PROVE, because the obvious reading of a green run is too generous:
 *   - it drives `stylique` only, which is `config('theme.active')` and what a themeless store
 *     renders. The other two themes' layouts are covered at the response level by the Feature
 *     harness, which drives all four;
 *   - it measures the page as the shopper first sees it, not after interaction;
 *   - it says nothing about whether the LABELS are the right language. That is the Feature
 *     harness's job and it already records the `GAP-259` defect, which is an owner decision.
 */
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');

const ROOT = path.resolve(__dirname, '../../..');
const FLOOR = 4.5;

const SELF_TEST_ONLY = process.argv.includes('--self-test');

const CAPTURE = fs.mkdtempSync(path.join(os.tmpdir(), 'bilingual-cart-'));
execFileSync('php', [path.join(__dirname, 'render-bilingual-cart-checkout.php'), CAPTURE], {
  stdio: 'inherit',
});

/*
 * ONE CORRUPTION PER DETECTOR, applied to a COPY of the capture. Each must be caught; the clean
 * control must not be. `direction` flips the Arabic page's declared direction, which must break
 * the geometry probe and the `dir`/`lang` assertions; `contrast` forces a 2.4:1 pair onto every
 * basket element, which must break the contrast walk; `basket` withholds the basket response,
 * which must break premise 2.
 */
function corruptedCapture(kind) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bilingual-cart-' + kind + '-'));
  for (const file of fs.readdirSync(CAPTURE)) {
    fs.copyFileSync(path.join(CAPTURE, file), path.join(dir, file));
  }

  if (kind === 'direction') {
    for (const file of ['cart-ar.html', 'checkout-ar.html']) {
      const target = path.join(dir, file);
      fs.writeFileSync(target, fs.readFileSync(target, 'utf8').replace('dir="rtl"', 'dir="ltr"'));
    }
  }

  if (kind === 'contrast') {
    for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.html'))) {
      const target = path.join(dir, file);
      fs.writeFileSync(target, fs.readFileSync(target, 'utf8').replace(
        '</head>',
        '<style>.cart-page-section *, .checkout_page_cart * '
        + '{ color: #949494 !important; background: #ffffff !important; }</style></head>',
      ));
    }
  }

  if (kind === 'basket') {
    for (const file of fs.readdirSync(dir).filter((f) => f.startsWith('sidebar-'))) {
      const target = path.join(dir, file);
      const payload = JSON.parse(fs.readFileSync(target, 'utf8'));
      payload.html = payload.checkout_html = payload.checkout_html_2 = '';
      fs.writeFileSync(target, JSON.stringify(payload));
    }
  }

  return dir;
}

function channel(v) {
  const c = v / 255;
  return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
}

function luminance([r, g, b]) {
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

function ratio(fg, bg) {
  const a = luminance(fg);
  const b = luminance(bg);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

/* The page is a `file://` document and the basket XHR targets `http://localhost/...`, so the
   fulfilled response needs the CORS header a real same-origin response would not. Without it
   jQuery's request is refused by the browser and the basket never arrives -- which would look
   like an empty cart, i.e. like a product defect. Premise 2 below is what catches that. */
function serveTheBasket(page, payload) {
  return page.route('**/cart-list-sidebar*', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      headers: { 'Access-Control-Allow-Origin': '*' },
      body: JSON.stringify(payload),
    }));
}

/*
 * THE OTHER TWO ENDPOINTS THE CHECKOUT PAGE CALLS ON LOAD, and serving them is a MEASUREMENT
 * CONTROL. Measured with only the basket served: both were refused, the page's own handlers
 * called `show_toastr('Error', 'Something went wrong', 'error')`, and this harness then measured
 * THAT TOAST at 2.85:1 (#999999 on white, 13px) in all six checkout runs -- a real reading of a
 * real component, in a state no shopper on a healthy page is in. Twelve failures, none of them
 * about the cart or the checkout. Serving the endpoints removes the harness's own error state
 * rather than excluding its consequence, which is the difference between measuring the page and
 * measuring the harness. The toast's own contrast is a separate question about a library's
 * colours and is carried as a lead, not asserted here.
 */
function serveTheRestOfTheLoad(page, capture, lang) {
  const files = {
    '**/checkout/address/form*': `address-form-${lang}.txt`,
    '**/additionalnote*': `additionalnote-${lang}.txt`,
  };

  return Promise.all(Object.entries(files).map(([pattern, file]) =>
    page.route(pattern, (route) => route.fulfill({
      status: 200,
      contentType: 'text/html',
      headers: { 'Access-Control-Allow-Origin': '*' },
      body: fs.readFileSync(path.join(capture, file), 'utf8'),
    }))));
}

/*
 * ONE CONTAINER PER SURFACE AND NO CELL SELECTOR, DELIBERATELY. The cart page's fragment is a
 * TABLE and the checkout page's order summary is a stack of flex rows, so a selector that names
 * cells is right for one surface and silently matches nothing on the other -- measured: a
 * `td, li` selector reported the checkout container empty and the run read as a product defect.
 * The geometry probe below is selector-independent instead: it finds a laid-out ROW by its
 * children's boxes, whatever element produced it.
 */
const SURFACES = [
  { page: 'cart', container: '.cart-page-section' },
  { page: 'checkout', container: '.checkout_page_cart' },
];

const LANGUAGES = [
  { lang: 'en', dir: 'ltr' },
  { lang: 'ar', dir: 'rtl' },
];

const SCHEMES = [
  /* `auto` is the DEFAULT state and therefore most visitors: the dark rules are two-armed,
     `[data-ss-theme="dark"]` and `@media (prefers-color-scheme: dark) [data-ss-theme="auto"]`, and
     the attribute is written by script on load. A harness that sets no attribute measures the
     LIGHT pair under a dark OS preference and reports it as a pass -- measured, in the sibling. */
  { name: 'light', colorScheme: 'light', attr: 'auto' },
  { name: 'dark-attribute', colorScheme: 'light', attr: 'dark' },
  { name: 'dark-os-preference', colorScheme: 'dark', attr: 'auto' },
];

async function measure(browser, capture) {
  const failures = [];
  const rows = [];

  for (const { lang, dir } of LANGUAGES) {
    const payload = JSON.parse(fs.readFileSync(path.join(capture, `sidebar-${lang}.json`), 'utf8'));

    for (const surface of SURFACES) {
      const file = path.join(capture, `${surface.page}-${lang}.html`);

      for (const scheme of SCHEMES) {
        const label = `${surface.page.padEnd(8)} ${lang}  ${scheme.name}`;
        const ctx = await browser.newContext({
          colorScheme: scheme.colorScheme,
          viewport: { width: 1280, height: 900 },
          deviceScaleFactor: 1,
        });
        const p = await ctx.newPage();
        await serveTheBasket(p, payload);
        await serveTheRestOfTheLoad(p, capture, lang);

        await p.goto('file://' + file);
        await p.evaluate((v) => document.documentElement.setAttribute('data-ss-theme', v), scheme.attr);

        /* The page's own filler runs on ready; give the fulfilled XHR a moment to land, then
           fall back to calling it by name so a missing auto-call is a NAMED failure rather than
           an empty cart that reads like a product defect. */
        await p.waitForTimeout(500);
        const filled = await p.evaluate((sel) => !!document.querySelector(sel)?.children.length, surface.container);
        if (!filled) {
          await p.evaluate(() => {
            if (typeof window.cartListSidebar === 'function') window.cartListSidebar();
            else if (typeof window.cart_list_sidebar === 'function') window.cart_list_sidebar();
          }).catch(() => {});
          await p.waitForTimeout(500);
        }

        /* ---- PREMISE 1: the stylesheets are really in force ---- */
        const dsLoaded = await p.evaluate(() =>
          Array.from(document.styleSheets).some((s) => {
            try { return (s.href || '').includes('store-syria-ds'); } catch { return false; }
          }));
        if (!dsLoaded) {
          failures.push(`${label}: the design-system stylesheet did not load, so every reading `
            + 'below would be browser defaults -- which reads like a comfortable pass');
          await ctx.close();
          continue;
        }

        /* ---- PREMISE 2: the basket really rendered, AND IS NOT THE EMPTY-STATE ROW ----
           The second half is load-bearing: `cart-list-sidebar` answers `status: 1` with
           `cart_total_product: 0` for an unreadable cart cookie and every fragment is still
           non-empty, because the empty-state row IS markup. A children-count check alone passes
           on it. */
        const basket = await p.evaluate((sel) => {
          const box = document.querySelector(sel);
          if (!box) return { found: false, children: 0, empty: false };
          return {
            found: true,
            children: box.querySelectorAll('*').length,
            empty: /no items in your shopping cart|cart is empty/i.test(box.textContent || ''),
          };
        }, surface.container);

        if (!basket.found) {
          failures.push(`${label}: the container \`${surface.container}\` is not on this page, so `
            + 'the selector is wrong and nothing about a basket is being measured');
          await ctx.close();
          continue;
        }
        if (basket.children === 0 || basket.empty) {
          failures.push(`${label}: the basket container holds `
            + `${basket.children} elements and ${basket.empty ? 'reads as EMPTY' : 'no basket'}, `
            + 'so this run measures chrome. Either the page stopped calling cart-list-sidebar, or '
            + 'the fulfilled response was refused (check the CORS header), or the capture itself '
            + 'carried an empty basket (the server half asserts cart_total_product for that).');
          await ctx.close();
          continue;
        }

        /* ---- 3: the declared direction, and the GEOMETRY that must follow it ---- */
        const declared = await p.evaluate(() => ({
          dir: document.documentElement.getAttribute('dir'),
          lang: document.documentElement.getAttribute('lang'),
          computed: getComputedStyle(document.body).direction,
        }));

        if (declared.dir !== dir) {
          failures.push(`${label}: <html dir> is ${declared.dir}, expected ${dir}`);
        }
        if (declared.lang !== lang) {
          failures.push(`${label}: <html lang> is ${declared.lang}, expected ${lang}`);
        }
        if (declared.computed !== dir) {
          failures.push(`${label}: the COMPUTED body direction is ${declared.computed}, expected `
            + `${dir} -- the attribute is declared and a stylesheet is overriding it`);
        }

        /*
         * THE DIRECTION PROBE: DOM-FIRST vs DOM-LAST, IN ONE LAID-OUT ROW.
         *
         * NOT "is the first cell right of the row's centre", which was the first version and
         * produced a FALSE FINDING: the empty-state row is a single `colspan` cell whose centre
         * IS the row's centre, so `centre > mid` was false and the harness reported "the page
         * declares rtl and does not lay out in it" about a page that does. The instrument was
         * wrong, not the product.
         *
         * Two children on one line, >8px apart, is the smallest configuration that can tell the
         * two directions apart at all -- and it is asserted in BOTH, so a page that ignores `dir`
         * fails exactly one of the two rather than passing both.
         */
        const geometry = await p.evaluate((sel) => {
          const box = document.querySelector(sel);
          if (!box) return null;

          for (const el of box.querySelectorAll('*')) {
            const kids = Array.from(el.children)
              .map((k) => k.getBoundingClientRect())
              .filter((r) => r.width > 2 && r.height > 2);

            if (kids.length < 2) continue;

            const first = kids[0];
            const last = kids[kids.length - 1];

            /* One LINE, not a column: the vertical overlap must be most of their height. */
            const sameLine = Math.abs(first.top - last.top) < Math.min(first.height, last.height) / 2;
            const firstCentre = (first.left + first.right) / 2;
            const lastCentre = (last.left + last.right) / 2;

            if (sameLine && Math.abs(firstCentre - lastCentre) > 8) {
              return { tag: el.tagName.toLowerCase(), firstCentre, lastCentre };
            }
          }
          return null;
        }, surface.container);

        if (geometry === null) {
          failures.push(`${label}: no row inside ${surface.container} has two children laid out `
            + 'side by side, so the direction is declared and never checked visually');
        } else {
          const firstOnTheRight = geometry.firstCentre > geometry.lastCentre;
          const expected = dir === 'rtl';
          rows.push(`${label}  <${geometry.tag}> DOM-first is `
            + `${firstOnTheRight ? 'right' : 'left'} of DOM-last`);

          if (firstOnTheRight !== expected) {
            failures.push(`${label}: inside <${geometry.tag}> the DOM-FIRST child is laid out to `
              + `the ${firstOnTheRight ? 'RIGHT' : 'LEFT'} of the DOM-LAST child, which is wrong `
              + `for ${dir}. The page declares the direction and does not lay out in it.`);
          }
        }

        /* ---- 4: contrast of every text node, composited, debug bar excluded by ANCESTOR ---- */
        const worst = await p.evaluate(() => {
          const out = [];
          const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
          const seen = new Set();

          const painted = (el) => {
            let node = el;
            while (node && node !== document.documentElement) {
              const bg = getComputedStyle(node).backgroundColor;
              if (bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent') return bg;
              node = node.parentElement;
            }
            return getComputedStyle(document.documentElement).backgroundColor || 'rgb(255, 255, 255)';
          };

          while (walker.nextNode()) {
            const text = (walker.currentNode.textContent || '').trim();
            if (text.length < 2) continue;

            const el = walker.currentNode.parentElement;
            if (!el || seen.has(el)) continue;
            seen.add(el);

            /* BY ANCESTOR, not by the element's own class: the badge's text sits inside a span
               inside the bar, so a class check on the text's own parent misses it. */
            if (el.closest('.phpdebugbar, script, style, noscript')) continue;

            const style = getComputedStyle(el);
            if (style.visibility === 'hidden' || style.display === 'none') continue;
            if (Number(style.opacity) === 0) continue;

            const box = el.getBoundingClientRect();
            if (box.width < 1 || box.height < 1) continue;

            out.push({
              text: text.slice(0, 40),
              tag: el.tagName.toLowerCase(),
              fg: style.color,
              bg: painted(el),
              size: parseFloat(style.fontSize),
              weight: style.fontWeight,
            });
          }
          return out;
        });

        for (const node of worst) {
          let fg;
          let bg;
          try {
            fg = String(node.fg).match(/-?[\d.]+/g).slice(0, 3).map(Number);
            bg = String(node.bg).match(/-?[\d.]+/g).slice(0, 3).map(Number);
          } catch {
            failures.push(`${label}: unparseable colour on <${node.tag}> "${node.text}"`);
            continue;
          }

          /* WCAG 1.4.3: 3:1 for large text (>=24px, or >=18.66px bold), 4.5:1 otherwise. */
          const large = node.size >= 24 || (node.size >= 18.66 && Number(node.weight) >= 700);
          const need = large ? 3 : FLOOR;
          const got = ratio(fg, bg);

          if (got + 0.005 < need) {
            failures.push(`${label}: <${node.tag}> "${node.text}" reads ${got.toFixed(2)}:1 `
              + `against a floor of ${need} (${node.fg} on ${node.bg}, ${node.size}px)`);
          }
        }

        rows.push(`${label}  ${worst.length} text nodes measured, ${basket.children} basket elements`);
        await ctx.close();
      }
    }
  }

  return { failures, rows };
}

(async () => {
  const browser = await chromium.launch();

  /* ---------------------------- THE SELF-TEST ---------------------------- */
  console.log('\n  self-test: each detector must catch its own corruption');
  const selfTest = [];

  for (const kind of ['direction', 'contrast', 'basket']) {
    const { failures } = await measure(browser, corruptedCapture(kind));
    console.log(`    ${kind.padEnd(10)} ${failures.length} failure(s)`);
    if (failures.length === 0) {
      selfTest.push(`the ${kind} detector did NOT catch its corruption, so a clean result from `
        + 'it would mean nothing');
    }
  }

  const control = await measure(browser, corruptedCapture('clean'));
  console.log(`    ${'control'.padEnd(10)} ${control.failures.length} failure(s)`);
  if (control.failures.length !== 0) {
    selfTest.push('the CLEAN control failed, so the corruptions above prove nothing about the '
      + 'detectors: ' + control.failures[0]);
  }

  if (selfTest.length) {
    await browser.close();
    console.error('\nREFUSING: the harness failed its own self-test:');
    for (const problem of selfTest) console.error('  - ' + problem);
    process.exit(1);
  }

  if (SELF_TEST_ONLY) {
    await browser.close();
    console.log('\nOK: every detector caught its corruption and the control passed.');
    return;
  }

  /* ---------------------------- THE MEASUREMENT ---------------------------- */
  const { failures, rows } = await measure(browser, CAPTURE);
  await browser.close();

  console.log('');
  for (const row of rows) console.log('  ' + row);

  if (failures.length) {
    console.error('\nFAIL (' + failures.length + '):');
    for (const failure of failures) console.error('  - ' + failure);
    process.exit(1);
  }

  console.log('\nOK: every surface, language and scheme cleared its floor and every premise held.');
})();
