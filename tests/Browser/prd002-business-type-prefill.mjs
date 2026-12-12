/**
 * PRD-002 (owner decision 2026-12-12) -- BEHAVIOURAL PROOF that choosing a business-type template
 * SEEDS the product form's custom-attribute fields, client-side and additively.
 *
 *   node tests/Browser/prd002-business-type-prefill.mjs
 *
 * WHY A BROWSER HARNESS. The pre-fill is client-side jQuery; a PHP HTTP test can only assert the
 * wiring is PRESENT (BusinessTypeTemplatePrefillTest does). This drives the REAL shipped script in a
 * real browser and asserts the rows actually fill.
 *
 * IT EXTRACTS THE LIVE SCRIPT rather than carrying a copy. The partial brackets its handler with
 * `/* ss-template-prefill:start *\/` ... `:end`, and this reads that slice out of the partial and
 * injects it, so the thing proved here is the thing that ships and the two cannot drift. The DOM
 * below is the post-repeater-init shape of the create/edit form's custom-field block (indexed input
 * names, the `#business_type_template` select with `data-ss-template-fields`, the
 * `#enable_custom_field` toggle), and jQuery is the dashboard's own local copy.
 *
 * WHAT IT PROVES:
 *   - choosing a template fills the custom-field NAME inputs with the template's attribute names and
 *     leaves the value inputs blank;
 *   - "No template" changes nothing (non-destructive);
 *   - a name the merchant already typed is preserved and never duplicated (additive).
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '/opt/node-tools/node_modules/playwright/index.js')
    .then((m) => m.default || m);

let fails = 0;
const check = (n, ok, d = '') => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${n}${d ? '  -- ' + d : ''}`); if (!ok) fails++; };

// --- extract the real shipped script out of the partial ----------------------------------------
const partial = readFileSync(
    join(root, 'resources/views/product/partials/business-type-template.blade.php'),
    'utf8',
);
const START = '/* ss-template-prefill:start */';
const END = '/* ss-template-prefill:end */';
const a = partial.indexOf(START);
const b = partial.indexOf(END);
if (a < 0 || b < 0 || b <= a) {
    console.log('FAIL  the prefill script markers were not found in the partial');
    process.exit(1);
}
const shippedScript = partial.slice(a + START.length, b);

const jquery = readFileSync(join(root, 'public/js/jquery.min.js'), 'utf8');

// --- the post-init custom-field block, as the create/edit form renders it -----------------------
const page = (prefilledName = '') => `<!doctype html><html><head><meta charset="utf-8"></head><body>
  <select id="business_type_template">
    <option value="">No template</option>
    <option value="example_template" data-ss-template-fields="Example Field One,Example Field Two">Example template</option>
  </select>
  <input type="checkbox" id="enable_custom_field">
  <div id="custom_value" style="display:none">
    <div id="custom_field_repeater_basic">
      <div data-repeater-list="custom_field_repeater_basic">
        <div data-repeater-item>
          <input type="text" name="custom_field_repeater_basic[0][custom_field]" class="cf" value="${prefilledName}">
          <input type="text" name="custom_field_repeater_basic[0][custom_value]" class="cv" value="">
        </div>
      </div>
    </div>
  </div>
  <script>${jquery}</script>
  <script>${shippedScript}</script>
</body></html>`;

const names = (frame) => frame.$$eval('input.cf', (els) => els.map((e) => e.value));
const values = (frame) => frame.$$eval('input.cv', (els) => els.map((e) => e.value));

const browser = await chromium.launch();
const errors = [];

try {
    // ---- A: choosing a template seeds the attribute names, values left blank ----
    {
        const p = await browser.newPage();
        p.on('pageerror', (e) => errors.push(String(e)));
        await p.setContent(page(), { waitUntil: 'load' });
        await p.selectOption('#business_type_template', 'example_template');
        const n = await names(p);
        const v = await values(p);
        check('A1 both attribute names are seeded', JSON.stringify(n) === JSON.stringify(['Example Field One', 'Example Field Two']), JSON.stringify(n));
        check('A2 the value inputs are left blank for the merchant', v.every((x) => x === ''), JSON.stringify(v));
        check('A3 the custom-field section was enabled', await p.$eval('#enable_custom_field', (el) => el.checked));
        await p.close();
    }

    // ---- B: "No template" changes nothing ----
    {
        const p = await browser.newPage();
        p.on('pageerror', (e) => errors.push(String(e)));
        await p.setContent(page(), { waitUntil: 'load' });
        await p.selectOption('#business_type_template', '');
        const n = await names(p);
        check('B1 "No template" leaves the one empty row untouched', JSON.stringify(n) === JSON.stringify(['']), JSON.stringify(n));
        check('B2 "No template" does not enable the section', await p.$eval('#enable_custom_field', (el) => !el.checked));
        await p.close();
    }

    // ---- C: additive -- a typed name is preserved and never duplicated ----
    {
        const p = await browser.newPage();
        p.on('pageerror', (e) => errors.push(String(e)));
        await p.setContent(page('My Own Field'), { waitUntil: 'load' });
        await p.selectOption('#business_type_template', 'example_template');
        // select again: a second change must not duplicate anything
        await p.selectOption('#business_type_template', '');
        await p.selectOption('#business_type_template', 'example_template');
        const n = await names(p);
        check('C1 the typed name is preserved', n.includes('My Own Field'), JSON.stringify(n));
        check('C2 both template names were added', n.includes('Example Field One') && n.includes('Example Field Two'), JSON.stringify(n));
        const dupes = n.filter((x, i) => x !== '' && n.indexOf(x) !== i);
        check('C3 nothing is duplicated after selecting twice', dupes.length === 0, 'dupes=' + JSON.stringify(dupes));
        await p.close();
    }
} finally {
    await browser.close();
}

check('no uncaught page errors', errors.length === 0, errors.join(' | '));

console.log(fails === 0 ? '\nALL PASS' : `\n${fails} FAILED`);
process.exit(fails === 0 ? 0 : 1);
