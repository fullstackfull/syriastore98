/**
 * DOES THE CONTRAST HARNESS'S SETTLE PREMISE ACTUALLY REFUSE A MOVING PAGE?
 * =================================================================================================
 *
 * `measure-superadmin-premium-live.cjs` used to wait a flat `page.waitForTimeout(900)` after
 * `domcontentloaded` and then measure. MEASURED CONSEQUENCE, 2026-12-01: `/setting` reported
 * `control-fail=0/15  .ss-btn--primary=2` twice and `0/13  .ss-btn--primary=1` on the third run of
 * the SAME browser. The page carries eight `ajax`/`.load(`/`setTimeout` sites and
 * `domcontentloaded` waits for none of them.
 *
 * THE VERDICT WAS STABLE AND THE COVERAGE WAS NOT, which is the worse of the two failures: every
 * run reported 0 findings, so a run that examined two fewer controls still printed PASS. Not
 * "passed having measured nothing" but PASSED HAVING MEASURED LESS, UNDETECTABLY. A flaky failure
 * gets investigated; this gets filed as green.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS SCRIPT EXISTS AND FIVE GREEN RUNS DO NOT REPLACE IT
 * -------------------------------------------------------------------------------------------------
 *
 * After the fix, `/setting` reported `0/15 .ss-btn--primary=2` five times running. THAT IS NOT
 * PROOF, and it is important to say why: the OLD code also agreed with itself twice before it
 * disagreed. Repetition cannot distinguish "the wait is now evidence-based" from "the race did not
 * happen to fire today". The only proof is a page that WILL NOT settle, and a premise that REFUSES
 * it.
 *
 * So this script drives the harness's own exported `makeSettler` -- not a copy of it. A duplicate
 * would be a different thing under test; this repository records a standalone Blade compiler
 * misleading a reader for exactly that reason, and the whole claim is about what the REAL harness
 * does when a page keeps moving.
 *
 * -------------------------------------------------------------------------------------------------
 *  FOUR CASES, AND THE FIRST TWO ARE THE SELF-TEST
 * -------------------------------------------------------------------------------------------------
 *
 *  1. A STATIC PAGE SETTLES. Without this, "it refused the moving page" is satisfied by a settler
 *     that refuses everything, which would make the harness measure nothing and fail every cell --
 *     a different disaster that also reads as "the premise works".
 *  2. A PAGE THAT STABILISES LATE SETTLES, AND ON ITS FINAL STATE. The DOM grows for 2,000 ms --
 *     DELIBERATELY LONGER THAN THE 900 ms SLEEP THIS REPLACED -- and the settler must return the
 *     count after it stops, not the count the old sleep would have caught. This is the case that
 *     shows the fix is a fix and not a longer sleep.
 *  3. A PAGE THAT NEVER STOPS IS REFUSED. A `setInterval` adds an element every 120 ms forever.
 *     The settler must come back `settled: false`, and it must do so by TIMING OUT rather than by
 *     crashing.
 *  4. THE REFUSAL CARRIES EVIDENCE. `tail` must show the signature still CHANGING at the deadline,
 *     because a refusal whose diagnostics are empty tells the next reader nothing about whether
 *     the page was moving or the settler was broken.
 *
 * NO DEV SERVER AND NO FIXTURE. Every case runs against a `data:` URL built here, so this is
 * about the settler and nothing else -- it cannot be made green or red by the state of
 * `p2dev.sqlite`, by which surfaces are on the list, or by anything the application renders.
 *
 * PRECONDITIONS, which fail loudly rather than silently:
 *   - `playwright` resolvable (it is container-level here: /opt/node-tools/node_modules)
 *   - a Chromium Playwright can launch -- `PLAYWRIGHT_BROWSERS_PATH=/opt/pw-browsers`, or
 *     `PW_CHANNEL=chrome` to use a system Google Chrome instead
 *
 * usage:
 *   PLAYWRIGHT_BROWSERS_PATH=/opt/pw-browsers \
 *     node tests/Support/bin/verify-contrast-harness-settles.cjs
 *
 * exit 0 only when all four cases hold.
 */
'use strict';

const { chromium } = require('playwright');
const { makeSettler } = require('./measure-superadmin-premium-live.cjs');

/* A page whose body grows `count` times, `everyMs` apart, then stops. `forever` ignores count. */
const growingPage = ({ everyMs, count, forever }) => 'data:text/html,' + encodeURIComponent(`
<!doctype html><html><body>
  <div id="host"><button class="ss-btn">one</button></div>
  <script>
    let n = 0;
    const host = document.getElementById('host');
    const t = setInterval(() => {
      n++;
      const b = document.createElement('button');
      b.className = 'ss-btn';
      b.textContent = 'added ' + n;
      host.appendChild(b);
      if (!${forever ? 'false' : 'true'} === false && n >= ${count}) clearInterval(t);
    }, ${everyMs});
  </script>
</body></html>`);

const staticPage = 'data:text/html,' + encodeURIComponent(
  '<!doctype html><html><body><div id="host"><button class="ss-btn">only</button></div></body></html>');

const failures = [];
const note = (ok, label, detail) => {
  console.log(`  ${ok ? 'ok  ' : 'FAIL'}  ${label}${detail ? '  -- ' + detail : ''}`);
  if (!ok) failures.push(label + (detail ? ': ' + detail : ''));
};

(async () => {
  const browser = await chromium.launch({
    channel: process.env.PW_CHANNEL || undefined,
    args: ['--no-sandbox'],
  });
  const page = await browser.newPage();
  const settle = makeSettler(page);

  /* ---- 1. SELF-TEST: a static page settles, so a refusal below means something ---- */
  await page.goto(staticPage, { waitUntil: 'domcontentloaded' });
  const stStatic = await settle(null);
  note(stStatic.settled === true, 'a static page settles',
    `settled=${stStatic.settled} signature=${stStatic.signature} polls=${stStatic.polls}`);

  /* ---- 2. A page that stabilises LATE settles, and reports its FINAL state ----
     Ten additions 200 ms apart = ~2,000 ms of growth, which is well past the 900 ms sleep this
     replaced. The old code would have measured mid-growth; the settler must not. */
  await page.goto(growingPage({ everyMs: 200, count: 10, forever: false }),
    { waitUntil: 'domcontentloaded' });
  const stLate = await settle(null);
  const finalButtons = await page.evaluate(() => document.querySelectorAll('.ss-btn').length);

  note(stLate.settled === true, 'a page that stabilises after 2s still settles',
    `settled=${stLate.settled} polls=${stLate.polls}`);

  /* THE SIGNATURE'S .ss-btn FIELD IS THE 4TH, and it must equal the page's FINAL count -- 11
     (one in the markup plus ten added), not the 5-or-so the old 900 ms sleep would have seen. */
  const lateSsBtn = Number((stLate.signature || '').split('/')[3]);
  note(lateSsBtn === finalButtons && finalButtons === 11,
    'it settles on the FINAL count, not the count a 900ms sleep would have caught',
    `settler saw ${lateSsBtn}, page really has ${finalButtons}, expected 11`);

  /* ---- 3. A page that never stops is REFUSED ---- */
  await page.goto(growingPage({ everyMs: 120, forever: true }), { waitUntil: 'domcontentloaded' });
  const started = Date.now();
  const stForever = await settle(null);
  const took = Date.now() - started;

  note(stForever.settled === false, 'a page that never stops changing is REFUSED',
    `settled=${stForever.settled} polls=${stForever.polls} signature=${stForever.signature}`);

  note(took >= 10000 && took <= 20000, 'the refusal came from the deadline, not from a crash',
    `took ${took}ms, expected the ~12000ms timeout`);

  /* ---- 4. THE REFUSAL CARRIES EVIDENCE a reader can act on ---- */
  const tail = stForever.tail || [];
  note(tail.length >= 2 && new Set(tail).size > 1,
    'the refusal reports a signature that is still CHANGING',
    `tail=[${tail.join(' -> ')}]`);

  await browser.close();

  console.log('');
  if (failures.length) {
    console.log(`FAIL (${failures.length} of 6 checks)`);
    failures.forEach(f => console.log(`   ! ${f}`));
    process.exit(1);
  }
  console.log('PASS -- 6 checks: the settler settles on a static page, settles LATE on its final');
  console.log('       state, refuses a page that never stops, refuses by deadline not by crash,');
  console.log('       and its refusal carries a still-moving signature.');
  process.exit(0);
})().catch(e => { console.error(e); process.exit(2); });
