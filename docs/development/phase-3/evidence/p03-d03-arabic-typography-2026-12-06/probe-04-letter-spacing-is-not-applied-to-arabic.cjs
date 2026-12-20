#!/usr/bin/env node
/* P03-D-03 -- DOES `letter-spacing` DO ANYTHING TO ARABIC AT ALL? THE ISOLATING PROBE.
 *
 * The sweep on the real page reported the same rendered width for «الوثائق» at every tracking
 * value from 0 to 2em, which is either a fact about the engine or a broken measurement. This probe
 * settles it the only way that can: one document, one method, TWO SCRIPTS -- so a width that will
 * not move is read beside one that does.
 *
 * No application, no capture, no stylesheet: a bare page with `font: 12px sans-serif`.
 *
 * MEASURED 2026-12-06 (output in `probe-04-letter-spacing-is-not-applied-to-arabic.txt`):
 *
 *     set      Arabic «الوثائق»   Latin «Documentation»
 *     0                  33.55                   80.72
 *     0.04em             33.55                   86.95
 *     0.5em              33.55                  158.72
 *     2em                33.55                  392.72
 *
 * The computed value is the one that was set in every row, for both elements. Latin moves by a
 * factor of nearly five; the Arabic does not move by a hundredth of a pixel. So Chromium does not
 * apply letter-spacing within this cursive run, and the method is sound because the Latin control
 * in the same call does exactly what letter-spacing is supposed to do.
 *
 * THIS REFUTES THE LEAD THE P03-D-03 CHANGE STARTED FROM. "0.04em tracking breaks Arabic cursive
 * joining" is the well-known complaint and it is what sent me to those three rules; it is not what
 * this engine does with this text. The rules were still changed, on the OTHER half of the
 * measurement -- `text-transform: uppercase` is a no-op in Arabic and real in English -- and the
 * README says which of the two claims survived.
 */
const S = require(require('path').resolve(__dirname, '../../../../../tests/Support/bin/check-storefront-keyboard-live.cjs'));

(async () => {
    const { chromium } = S.playwright();
    const browser = await chromium.launch();
    const page = await (await browser.newContext()).newPage();

    await page.setContent('<body style="font:12px sans-serif">'
        + '<span id="ar">الوثائق</span><br><span id="en">Documentation</span></body>');

    const rows = await page.evaluate(`(function () {
        var out = [];
        ['0', '0.01em', '0.04em', '0.5em', '2em'].forEach(function (v) {
            var row = { set: v };
            ['ar', 'en'].forEach(function (id) {
                var e = document.getElementById(id);
                e.style.letterSpacing = v;
                row[id] = Math.round(e.getBoundingClientRect().width * 100) / 100;
                row[id + 'Computed'] = getComputedStyle(e).letterSpacing;
            });
            out.push(row);
        });
        return out;
    })()`);

    console.log('letter-spacing applied to a cursive Arabic run and to a Latin control,');
    console.log('one document, one method, font: 12px sans-serif\n');
    console.log('  set        computed    Arabic «الوثائق»   Latin «Documentation»');

    for (const r of rows) {
        console.log('  ' + r.set.padEnd(11) + String(r.arComputed).padEnd(12)
            + String(r.ar).padStart(15) + String(r.en).padStart(24)
            + (r.arComputed === r.enComputed ? '' : '   COMPUTED VALUES DIFFER -- premise broken'));
    }

    const arMoved = new Set(rows.map((r) => r.ar)).size > 1;
    const enMoved = new Set(rows.map((r) => r.en)).size > 1;

    console.log('\n  Arabic width moved: ' + arMoved + '    Latin width moved: ' + enMoved);
    console.log('  ' + (!arMoved && enMoved
        ? 'The engine does not apply letter-spacing within this cursive run, and the Latin '
            + 'control proves the method reads what it claims to.'
        : 'THE PREMISE OF THIS PROBE HAS CHANGED -- re-read the numbers before quoting the '
            + 'README, which was written against Arabic NOT moving and Latin moving.'));

    await browser.close();
    process.exit(!arMoved && enMoved ? 0 : 1);
})();
