/**
 * WHY 16 BECAME 13, AND WHY `p5-r8`'s "ALL SHARED CHROME" WAS WRONG ABOUT 13 OF ITS 16 ON THE DAY
 * IT WAS WRITTEN.
 * =================================================================================================
 *
 * TWO COMMITTED RECORDS DISAGREE ABOUT `/analytics`:
 *
 *   p5-r8-four-combinations-2026-11-24/README.md   16 small targets, and in its own words
 *                                                  "Every small target belongs to the SHARED CHROME,
 *                                                  not to either screen" -- which it then ties to
 *                                                  Phase 2.5's owner visual acceptance and says
 *                                                  "this row must not change".
 *   this directory/audit-analytics-four-combinations.txt
 *                                                  13 small targets, named: nine `.form-control`
 *                                                  inputs/selects at 41px and four
 *                                                  `.ss-btn ... w-100` buttons at 38px, all of them
 *                                                  `/analytics`'s OWN period, saved-period,
 *                                                  scheduled-export and alert-threshold controls.
 *
 * THE FIRST THING TO RULE OUT IS THE INSTRUMENT, because two numbers from two different rules are
 * not a divergence at all. `git diff 5a2709283 d18e743e7 -- docs/development/phase-2.5/tools/
 * audit-merchant-screens.cjs` touches only the `--repo` parameter and the run lock: the small-target
 * predicate is byte-identical between the 2026-11-24 run and the 2026-12-01 one. So the two
 * measurements ARE comparable and the population is what moved.
 *
 * THE SECOND THING IS THE ATTRIBUTION, and that is what this file executes. `p5-r8` accounts for its
 * 16 as three named chrome controls "plus thirteen `<a class="dash-link"> 224x43` sidebar entries".
 * Apply the harness's own predicate to that shape and it is NOT FLAGGED: the rule exempts an `A`
 * element unless a dimension is under 24, and 224x43 clears both. So the thirteen that record
 * attributes to the sidebar cannot have been in its own count.
 *
 * The arithmetic that DOES work is 3 + 13: the three shared-chrome controls, every one flagged, plus
 * thirteen of the screen's own `.form-control`/`.ss-btn` controls, every one flagged. The 2026-12-01
 * run reports exactly those thirteen, because the three chrome ones were raised to 44px by the
 * `D-25`/`P05-16` slice on 2026-11-30 and now pass.
 *
 * SO THE THIRTEEN ARE THE SAME THIRTEEN IN BOTH RECORDS -- the equal numbers are not a coincidence --
 * and `p5-r8`'s sentence was not merely overtaken. It was wrong about 13 of its 16 when it was
 * written, and because it is the sentence that cites owner visual acceptance, it reads as though the
 * owner had accepted this screen's own controls at 38px and 41px. They were never in that scope.
 *
 * Nothing here reads a DOM or launches a browser: it asks only what the instrument's rule can
 * possibly have flagged, which is the whole of what the attribution rests on. Run:
 *
 *     node docs/development/phase-5/evidence/p05-06-app-debug-off-2026-12-01/reconcile-small-target-attribution.cjs
 *
 * It exits non-zero if any shape's verdict changes, so this reconciliation cannot go stale silently.
 */

'use strict';

const fs = require('fs');
const path = require('path');

/* The predicate, copied verbatim from `audit-merchant-screens.cjs`. The copy is checked against the
   live harness below rather than trusted, because a reconciliation built on a drifted copy of the
   rule is exactly the failure this file exists to document. */
const PREDICATE_SOURCE =
  "if ((r.width < 44 || r.height < 44) && el.tagName !== 'A' || (r.width < 24 || r.height < 24))";

const flagged = (tag, width, height) =>
  ((width < 44 || height < 44) && tag !== 'A' || (width < 24 || height < 24));

const HARNESS = path.resolve(__dirname, '../../../phase-2.5/tools/audit-merchant-screens.cjs');

const SHAPES = [
  // record, what, tag, w, h, expected verdict
  ['p5-r8', 'sidebar search `.form-control`',            'INPUT',  188, 39, true],
  ['p5-r8', 'rail toggle `.ss-rail-toggle`',             'BUTTON',  30, 30, true],
  ['p5-r8', 'breadcrumb `a.ss-breadcrumb__link`',        'A',       35, 20, true],
  ['p5-r8', '`a.dash-link` sidebar entry (x13 claimed)', 'A',      224, 43, false],
  ['2026-12-01', '`select.form-control` 376x41',         'SELECT', 376, 41, true],
  ['2026-12-01', '`input.form-control` 280x41',          'INPUT',  280, 41, true],
  ['2026-12-01', '`input.form-control` 568x41',          'INPUT',  568, 41, true],
  ['2026-12-01', '`input.form-control` 472x41',          'INPUT',  472, 41, true],
  ['2026-12-01', '`input.form-control.ss-num` 184x41',   'INPUT',  184, 41, true],
  ['2026-12-01', '`.ss-btn--primary.w-100` 184x38',      'BUTTON', 184, 38, true],
  ['2026-12-01', '`.ss-btn--secondary.w-100` 280x38',    'BUTTON', 280, 38, true],
];

let failures = 0;

/* PREMISE: the rule copied above is still the rule the harness applies. Without this the whole file
   is an assertion about a string. */
const harnessSource = fs.readFileSync(HARNESS, 'utf8');

if (!harnessSource.includes(PREDICATE_SOURCE)) {
  console.log('PREMISE FAILED: audit-merchant-screens.cjs no longer contains the predicate this');
  console.log('                reconciliation copies. Re-read it before trusting anything below.');
  console.log('  looked for: ' + PREDICATE_SOURCE);
  failures += 1;
} else {
  console.log('premise ok   the harness still applies the predicate copied here');
}

console.log('');

for (const [record, what, tag, w, h, expected] of SHAPES) {
  const verdict = flagged(tag, w, h);
  const ok = verdict === expected;

  if (!ok) {
    failures += 1;
  }

  console.log(
    (ok ? '  ' : '!!') +
    (verdict ? ' FLAGGED    ' : ' not flagged') +
    '  ' + record.padEnd(11) +
    ' ' + tag.padEnd(6) +
    ' ' + String(w).padStart(4) + 'x' + h +
    '  ' + what +
    (ok ? '' : '   <-- VERDICT CHANGED, expected ' + (expected ? 'FLAGGED' : 'not flagged'))
  );
}

console.log('');
console.log('CONCLUSION: `a.dash-link` 224x43 is NOT flagged by the harness\'s own rule, so the');
console.log('            thirteen `p5-r8` attributed to the sidebar cannot have been in its 16.');
console.log('            16 = 3 shared chrome + 13 of this screen\'s OWN controls; the three were');
console.log('            raised to 44px on 2026-11-30, leaving exactly the same thirteen.');
console.log('');
console.log(failures === 0 ? 'OK  all verdicts as recorded' : `FAIL  ${failures} verdict(s) changed`);

process.exit(failures === 0 ? 0 : 1);
