#!/usr/bin/env node
'use strict';
/**
 * `GAP-521` — THE READ-ONLY PRODUCT SCREEN'S TWO STOCK GROUPS, AS A BROWSER RESOLVES AND PAINTS
 * THEM.
 *
 * NO REAL CUSTOMER DATA. The tenant is `database/seed-p2dev.php`.
 *
 * WHAT THE PHP TEST CANNOT SEE, which is the whole reason this file exists:
 *
 *   1. **THE ACCESSIBLE NAME THE BROWSER REALLY COMPUTES.** `ProductShowStockGroupNamingTest`
 *      asserts `<label for="in_stock">` is in the markup. It cannot tell whether the browser
 *      RESOLVES that to a name — a duplicated id elsewhere on an 867-line page resolves `for` to
 *      the FIRST match, which is correct markup reaching assistive technology wrongly. Here the id
 *      is checked for uniqueness in the live document and the label's own target read back.
 *
 *   2. **CONTRAST ON A FULL PAGE IN DARK MODE, WHICH IS NOT THE MODAL CASE.** Every other group
 *      this project has described lives in a dialog whose `.modal-content` stays WHITE, so the
 *      design system's dark tokens are deliberately overridden there. This screen is a PAGE: the
 *      dark tokens apply, and the host's dark stylesheet forces every `<p>` to #808191 with
 *      `!important`, which is exactly the rule `.ss-field__hint` is in the override list for. So
 *      this is the surface where that defence either holds or does not, and nothing measured it.
 *
 *   3. **THE RADIOS REALLY BEING DISABLED**, which is the premise the COPY rests on: the hints say
 *      what the value MEANS rather than telling the merchant to decide, and that is only right
 *      because the controls are inert. A PHP test reads the lock's source; this runs it.
 *
 * **AND THE TWO GROUPS NEVER APPEAR TOGETHER, which this harness learned the hard way and now
 * MEASURES rather than assumes.** `show.blade.php`'s `type()` (:762) hides `.stock_div_status` when
 * `#enable_product_stock` is checked and shows it when it is not, while `#options` — which holds
 * the backorder group — does the opposite. So on a product that tracks stock the merchant sees the
 * quantity and the backorder choice; on one that does not, they see the stock-status choice. They
 * are MUTUALLY EXCLUSIVE by design, and the first version of this file asserted both visible at
 * once and reported `stock_status`'s description as "resolves but is not rendered" on all four
 * legs. Each group is therefore driven in the product state that reveals it — `track_stock` is
 * flipped on one product and restored — and the OTHER group is asserted HIDDEN in each state, so
 * the exclusivity is a recorded fact rather than the next reader's surprise.
 *
 * usage: node check-product-show-stock-groups-live.cjs [baseUrl]
 *        the instance must be the documented preview (PHASE-02-HANDOFF.md) on port 8899
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');
const H = require('./live-harness.cjs');

const BASE = process.argv[2] || 'http://127.0.0.1:8899';
const STORE_ID = 1;
const EMAIL = 'merchant@example.test';
const PASSWORD = 'password';

const setStock = (value) => execFileSync('php',
    [path.join(__dirname, 'set-stock-management.php'), String(STORE_ID), value],
    { cwd: H.REPO, stdio: 'pipe' });

/* THROUGH ELOQUENT, never `DB::table()`: `Product` is `Cachable`, and CLAUDE.md records three
   measured false readings from a raw write leaving route-model binding on the pre-write row. */
const setTrackStock = (productId, value) => execFileSync('php',
    ['artisan', 'tinker', '--execute',
        `$p = App\\Models\\Product::withoutGlobalScopes()->find(${productId});`
        + ` $p->track_stock = ${value}; $p->save();`
        + ` (new App\\Models\\Product)->flushCache(); Cache::flush();`],
    { cwd: H.REPO, stdio: 'pipe' });

/** Which group each product state reveals, and which it hides. The exclusivity IS the contract. */
const STATES = [
    { trackStock: 0, shows: 'stock_status', hides: 'stock_order_status',
      why: 'the product does not track stock, so the merchant states the status directly' },
    { trackStock: 1, shows: 'stock_order_status', hides: 'stock_status',
      why: 'the product tracks stock, so the status follows the quantity and the choice is what '
           + 'happens when it runs out' },
];

(async () => {
    const r = H.reporter();

    /* `stock_order_status` lives inside `@if ($stock_management == 'on')`, so without this the
       backorder group is ABSENT rather than unnamed and every case about it would be measuring
       nothing. Turned back off at the end, because `inventory-product-fields.cjs` diffs this
       screen's rendered field set as its preservation gate. */
    setStock('on');

    /*
     * A NON-VARIANT PRODUCT WITH STOCK TRACKING ON, AND BOTH HALVES ARE LOAD-BEARING. The first
     * version of this harness opened the lowest product id and reported the two descriptions as
     * "resolves but is not rendered" on all four legs. That was TRUE and it was not a defect: seed
     * product 1 is the one `variant_product` row, and `show.blade.php:901` hides the whole
     * `.product-stock-div` when `#enable_product_variant` is checked, because a variant product's
     * stock lives per variant. Measured by walking the ancestor chain: `DIV.product-stock-div
     * display=none`, with the fieldset, its legend and its radios all `offsetParent === null`.
     *
     * A harness that picked the wrong row and blamed the screen is the shape this project keeps
     * recording, so the premise is explicit: the row is chosen by `variant_product` and
     * `track_stock` in SQL, and if no such row exists the premise FAILS rather than the run quietly
     * measuring a collapsed panel.
     */
    const product = JSON.parse(execFileSync('php',
        ['artisan', 'tinker', '--execute',
            "echo json_encode(['id' => (int) DB::table('products')->where('store_id', 1)"
            + "->where('track_stock', 1)->where(function ($q) { $q->where('variant_product', '!=', 1)"
            + "->orWhereNull('variant_product'); })->orderBy('id')->value('id')]);"],
        { cwd: H.REPO, encoding: 'utf8' }).trim().split('\n').pop());

    r.check('premise · the seed has a NON-VARIANT product with stock tracking on store 1',
        Number(product.id) > 0,
        'no such product, so the stock panel would be display:none and every case below would be '
        + 'measuring a collapsed section rather than this slice',
        'product ' + product.id);

    const originalTrackStock = Number(product.id) > 0
        ? JSON.parse(execFileSync('php', ['artisan', 'tinker', '--execute',
            `echo json_encode(['v' => (int) DB::table('products')->where('id', ${product.id})->value('track_stock')]);`],
            { cwd: H.REPO, encoding: 'utf8' }).trim().split('\n').pop()).v
        : null;

    const browser = await chromium.launch({ args: ['--no-sandbox'] });

    try {
        for (const leg of H.LEGS) {
            H.applyLeg(leg, STORE_ID, EMAIL);

            const context = await browser.newContext({ viewport: { width: 1280, height: 950 } });
            const page = await context.newPage();
            page.on('pageerror', (e) => console.log('  (page error) ' + e.message.slice(0, 140)));

            await H.signIn(page, BASE, EMAIL, PASSWORD);
            await H.verifyLeg(page, leg, r.check);

            const open = await H.openPage(page, BASE, '/product/' + product.id,
                '#ss-product-show', `${leg.id} · product show`, r.check);

            if (!open) { await context.close(); continue; }

            /* The lock runs in a ready callback; give it the tick it needs before asking. */
            await page.waitForTimeout(900);

            r.check(`${leg.id} · the debugbar is not in the page`,
                (await page.$('.phpdebugbar')) === null,
                'APP_DEBUG/DEBUGBAR_ENABLED must be off, or the contrast walk measures its badges');

            /* THE PANEL IS REALLY OPEN. Without this, `display:none` on an ancestor makes every
               element below `offsetParent === null` and the contrast walk still returns a figure,
               because `getComputedStyle` answers for hidden elements too -- so a collapsed panel
               produces a full page of plausible readings about nothing. That is exactly what the
               first run of this file did. */
            const panel = await page.evaluate(() => {
                const el = document.querySelector('.product-stock-div');
                return el ? { display: getComputedStyle(el).display, shown: !!el.offsetParent } : null;
            });

            r.check(`${leg.id} · the stock panel is actually open`,
                panel !== null && panel.display !== 'none' && panel.shown,
                panel === null ? 'no .product-stock-div on the page'
                    : `display=${panel.display} rendered=${panel.shown} -- a variant product hides `
                      + 'this whole panel (show.blade.php:901)',
                panel ? `display=${panel.display}` : '');

            for (const state of STATES) {
              setTrackStock(product.id, state.trackStock);
              await page.goto(BASE + '/product/' + product.id, { waitUntil: 'domcontentloaded' });
              await page.waitForTimeout(900);

              /* The group that must be HIDDEN in this state. Asserted first, because if BOTH were
                 visible the positive cases below would pass while the screen showed a merchant two
                 contradictory stock controls. */
              const hidden = await page.evaluate((n) => {
                  const fs = document.querySelector('[data-ss-choicegroup="' + n + '"]');
                  if (!fs) return { absent: true };
                  return { absent: false, shown: !!fs.offsetParent };
              }, state.hides);

              r.check(`${leg.id} · track_stock=${state.trackStock} · ${state.hides} is correctly hidden`,
                  hidden.absent || hidden.shown === false,
                  `${state.hides} is visible at the same time as ${state.shows}, so the screen `
                  + 'offers two contradictory stock controls at once',
                  hidden.absent ? 'not rendered at all' : 'present and hidden');

              for (const name of [state.shows]) {
                const g = await page.evaluate((n) => {
                    const fs = document.querySelector('[data-ss-choicegroup="' + n + '"]');
                    if (!fs) return { missing: true };

                    const radios = Array.prototype.map.call(
                        fs.querySelectorAll('input[type="radio"][name="' + n + '"]'), (i) => ({
                            id: i.id,
                            disabled: i.disabled,
                            /* THE NAME THE BROWSER COMPUTES, via the label that really points here --
                               and the id's uniqueness in the whole document, because `for` resolves
                               to the FIRST match and a duplicate elsewhere would silently win. */
                            idCount: document.querySelectorAll('[id="' + i.id + '"]').length,
                            labelled: Array.prototype.filter.call(
                                document.querySelectorAll('label[for="' + i.id + '"]'),
                                (l) => (l.textContent || '').trim() !== '').length,
                        }));

                    const legend = fs.querySelector('legend');
                    const describedBy = fs.getAttribute('aria-describedby');
                    const hint = describedBy ? document.getElementById(describedBy) : null;

                    return {
                        legend: legend ? (legend.textContent || '').trim() : null,
                        describedBy: describedBy,
                        hintResolves: !!hint,
                        hintText: hint ? (hint.textContent || '').trim() : null,
                        hintIdCount: describedBy
                            ? document.querySelectorAll('[id="' + describedBy + '"]').length : 0,
                        hintVisible: hint ? !!hint.offsetParent : false,
                        radios: radios,
                        isFieldset: fs.tagName === 'FIELDSET',
                    };
                }, name);

                r.check(`${leg.id} · ${name} (${state.why}) · the group is in the DOM as a fieldset`,
                    !g.missing && g.isFieldset === true,
                    g.missing ? 'no [data-ss-choicegroup] for this group' : 'it is a ' + g.isFieldset);

                if (g.missing) { continue; }

                r.check(`${leg.id} · ${name} · it has a legend in ${leg.lang}`,
                    g.legend !== null && g.legend !== ''
                    && (leg.lang === 'ar') === /[؀-ۿ]/.test(g.legend),
                    `legend=${JSON.stringify(g.legend)}`, JSON.stringify(g.legend));

                r.check(`${leg.id} · ${name} · the description RESOLVES and is unique`,
                    g.hintResolves && g.hintIdCount === 1,
                    `describedby=${g.describedBy} resolves=${g.hintResolves} ids=${g.hintIdCount}`);

                r.check(`${leg.id} · ${name} · the description is visible, not display:none`,
                    g.hintVisible, 'the hint element resolves but is not rendered');

                r.check(`${leg.id} · ${name} · the description is in ${leg.lang}`,
                    g.hintText !== null
                    && (leg.lang === 'ar') === /[؀-ۿ]/.test(g.hintText),
                    `hint=${JSON.stringify((g.hintText || '').slice(0, 70))}`,
                    JSON.stringify((g.hintText || '').slice(0, 46)));

                r.check(`${leg.id} · ${name} · all three radios are DISABLED, which the copy rests on`,
                    g.radios.length === 3 && g.radios.every((x) => x.disabled === true),
                    JSON.stringify(g.radios));

                /* DEFECT 3 OF GAP-521, as the browser computes it rather than as markup. */
                for (const radio of g.radios) {
                    r.check(`${leg.id} · ${name} · \`${radio.id}\` has exactly one label naming it`,
                        radio.labelled === 1 && radio.idCount === 1,
                        `labels=${radio.labelled} duplicate ids=${radio.idCount}`);
                }

                for (const [what, selector] of [
                    ['legend', `[data-ss-choicegroup="${name}"] legend`],
                    ['description', `#${name}-group-help`],
                ]) {
                    const c = await page.evaluate(H.CONTRAST_PROBE, selector);

                    r.check(`${leg.id} · ${name} · the ${what} is readable (AA 4.5:1)`,
                        !c.missing && c.ratio >= 4.5,
                        c.missing ? 'not in the page' : `${c.ratio}:1 on ${c.bg}`,
                        `${c.ratio}:1 on ${c.bg}`);
                }
              }
            }

            await context.close();
        }
    } finally {
        await browser.close();
        /* BOTH fixture changes undone. `inventory-product-fields.cjs` diffs this screen's rendered
           field set as its preservation gate, so a harness that left `stock_management` on, or a
           product's `track_stock` flipped, would move that baseline for reasons unrelated to it. */
        if (Number(product.id) > 0 && originalTrackStock !== null) {
            setTrackStock(product.id, originalTrackStock);
        }
        setStock('off');
    }

    console.log('\ncases: ' + r.cases + '   failures: ' + r.failures.length);
    for (const f of r.failures) { console.log('  - ' + f); }
    process.exit(r.failures.length ? 2 : 0);
})().catch((e) => { console.error('HARNESS FAILED', e && e.stack ? e.stack : e); process.exit(1); });
