/**
 * MASTER PROMPT SECTION 6 — RENDER THE BASELINE'S README **FROM** THE BASELINE.
 *
 * WHY THIS FILE EXISTS, AND IT IS THE DEFECT `P02-XC-01` RECORDED RATHER THAN A TIDY-UP. The
 * baseline shipped as two artefacts: `baseline.json`, written by the harness, and `README.md`,
 * written by hand. They disagreed. The row names the measurement:
 *
 *   > the README's table reports dashboard LTR TTFB 263 ms / LCP 796 ms where baseline.json records
 *   > 823 / 4224, and dashboard RTL CLS 0.0838 where baseline.json records 0.1182 — which breaks
 *   > the README's own conclusion that the dashboard is 'still inside the 0.1 good threshold'.
 *
 * So the prose did not merely lag the data: it reached the OPPOSITE conclusion about whether a
 * screen met a threshold, and nothing anywhere could notice. `CLAUDE.md` has a name for this
 * shape — **a duplicated figure is only safe if something checks it** — and it is the same hazard
 * as the eleven stale docblocks that carried a model-caching figure and the per-phase totals that
 * drifted twice.
 *
 * THE FIX IS NOT "BE MORE CAREFUL". It is that the README has exactly one source, this generator,
 * and that a test asserts the committed file is this generator's output
 * (`tests/Unit/Ci/PerformanceBaselineReadmeIsGeneratedTest`). A hand edit then fails CI instead of
 * sitting there contradicting the data file.
 *
 * WHAT IT DELIBERATELY DOES NOT DO: compare. A comparison needs two baselines measured on the same
 * environment, and this repository holds one at a time. The generator says so in the output, in the
 * words the row asks for, and it says WHICH fields a future comparison must match before it means
 * anything — because the 2026-11-01 run recorded neither `debugbarInPage` nor `branch`, and a run
 * with the debugbar in the page is not comparable with one without it at all.
 *
 * usage: node render-performance-baseline-readme.cjs [baseline.json] [README.md]
 *        --check   exit 1 and print a diff summary instead of writing
 */
const fs = require('fs');
const path = require('path');

const DIR = path.join(__dirname, '..', 'evidence', 'performance-baseline');
const args = process.argv.slice(2).filter((a) => a !== '--check');
const CHECK = process.argv.includes('--check');
const IN_JSON = args[0] || path.join(DIR, 'baseline.json');
const OUT_MD = args[1] || path.join(DIR, 'README.md');

/* The fields that must match before two runs may be compared. Not a style choice: the debugbar
   alone moved every figure on this harness by roughly an order of magnitude.

   `loadPerCpu` joined the list on 2026-12-01 and it is the one the row's own next action was
   missing. The other five can all match while the two runs measure machines under entirely
   different load, because `cpus` counts cores that exist rather than cores that are free: measured
   on this box while the field was added, `nproc` 4 against a 1-minute load of 5.43, with another
   lane's suite running. It is NOT a refusal threshold -- that would be a number invented before a
   measurement -- it is a figure a later comparison can point at. */
/* MOVED to `performance-baseline-contract.cjs` on 2026-12-01, when the COMPARATOR needed the same
   list. Two copies of it is the duplicated-figure trap -- "a duplicated figure is only safe if
   something checks it" -- and this row's history is made of exactly that. The comment above is kept
   because it is the ARGUMENT for the list, which belongs wherever a reader meets the list; the
   values now have one home. `PerformanceBaselineComparisonTest` asserts that neither file
   re-declares them. */
const { COMPARABILITY_KEYS, DISCLOSED_KEYS } = require('./performance-baseline-contract.cjs');

function n(v) {
    return typeof v === 'number' ? v.toLocaleString('en-US') : String(v);
}

function kib(bytes) {
    return Math.round(bytes / 1024).toLocaleString('en-US');
}

function render(baseline) {
    const env = baseline.environment || {};
    const screens = baseline.screens || [];
    const byName = {};

    for (const s of screens) {
        byName[s.screen] = byName[s.screen] || {};
        byName[s.screen][s.direction] = s;
    }

    const names = Object.keys(byName);
    const lines = [];

    lines.push('# Master prompt §6 — the frontend performance baseline');
    lines.push('');
    lines.push('<!-- GENERATED FILE. Do not edit by hand.');
    lines.push('     Source: evidence/performance-baseline/baseline.json');
    lines.push('     Generator: ../../tools/render-performance-baseline-readme.cjs');
    lines.push('     A hand edit fails tests/Unit/Ci/PerformanceBaselineReadmeIsGeneratedTest, which');
    lines.push('     exists because the hand-written version of this file disagreed with the data');
    lines.push('     file about four figures and reached the opposite conclusion on one threshold. -->');
    lines.push('');
    lines.push('Every number below is read from [`baseline.json`](baseline.json) at render time, so the two');
    lines.push('cannot disagree. Regenerate after any run:');
    lines.push('');
    lines.push('```bash');
    lines.push('node docs/development/phase-2/tools/measure-performance-baseline.cjs');
    lines.push('node docs/development/phase-2/tools/render-performance-baseline-readme.cjs');
    lines.push('```');
    lines.push('');
    lines.push('## This run');
    lines.push('');
    lines.push(`- **measured at** ${baseline.measuredAt || 'unrecorded'}`);
    lines.push(`- **commit** \`${baseline.commit || 'unrecorded'}\`${env.branch ? ` on \`${env.branch}\`` : ''}`);
    lines.push(`- **screens** ${screens.length} (${names.length} URLs × ${new Set(screens.map((s) => s.direction)).size} directions)`);
    lines.push(`- **node** ${env.node || '?'} · **php** ${env.php || '?'} · **cpus** ${n(env.cpus || 0)}`);
    lines.push(`- **method** ${env.method || 'unrecorded'}`);
    lines.push(`- **debugbar in the rendered page** ${
        env.debugbarInPage === undefined || env.debugbarInPage === null
            ? '**unrecorded** — this run cannot be compared with one that records it'
            : (env.debugbarInPage ? '**yes**, so these figures include it' : 'no')
    }`);
    lines.push(`- **machine load while measuring** ${
        env.loadPerCpu === undefined || env.loadPerCpu === null
            ? '**unrecorded** — several lanes work this repository at once in separate worktrees, '
              + 'so a run taken under another lane\'s test suite is not comparable with a quiet '
              + 'one, and this run cannot say which it was'
            : `**${env.loadPerCpu}× the core count**${
                Array.isArray(env.loadavg)
                    ? ` (1/5/15-minute averages ${env.loadavg.map((v) => Number(v).toFixed(2)).join(' / ')})`
                    : ''
            }${env.loadPerCpu > 1 ? ' — **above 1.0, so this machine was oversubscribed while measuring**' : ''}`
    }`);
    lines.push('');
    lines.push(`> ${env.note || ''}`);
    lines.push('');
    lines.push('## The comparison §6 asks for');
    lines.push('');
    lines.push('**It cannot happen in this file, and that is a statement of fact rather than a deferral.**');
    lines.push('A comparison needs two baselines measured the same way, and the repository holds one at a');
    lines.push('time: this one. **The first comparison can therefore only happen at the NEXT run** — at');
    lines.push('which point the previous `baseline.json` is the thing to compare against, and it is in git');
    lines.push('history for exactly that purpose.');
    lines.push('');
    lines.push('Before quoting any run-to-run difference, check that these fields are identical in both');
    lines.push('baselines, because each of them moves the numbers more than this phase\'s code does:');
    lines.push('');
    for (const k of COMPARABILITY_KEYS) {
        lines.push(`- \`environment.${k}\` — this run: ${
            env[k] === undefined || env[k] === null ? '**unrecorded**' : `\`${n(env[k])}\``
        }`);
    }
    lines.push('');

    /*
     * GAP-520. The disclosed fields are listed SEPARATELY and said not to gate, because a reader
     * who has just been told "these fields must be identical" will otherwise read the load line
     * above as one of them -- which it was until 2026-12-02, and which refused every comparison,
     * since it is an instantaneous two-decimal load average compared for exact equality.
     */
    if (DISCLOSED_KEYS.length > 0) {
        lines.push(`And ${DISCLOSED_KEYS.map((k) => `\`environment.${k}\``).join(', ')} is recorded and`);
        lines.push('printed for you to weigh, but does **not** have to match: it is a single instant of a');
        lines.push('one-minute load average rather than a property of the run, so comparing it would gate a');
        lines.push('whole-run difference on a one-moment reading (`GAP-520`). Read it as context for how');
        lines.push('much to trust the figures, not as a condition on them.');
        lines.push('');
    }

    /* DERIVED, not typed. This sentence read "the 2026-11-01 run recorded none of the last two"
       until 2026-12-01, when a sixth comparability key was added and "the last two" silently
       became a different pair -- and the sentence then also failed to say that THIS run is
       missing one. A prose claim about which fields are present is a duplicated figure, and
       CLAUDE.md's rule is that a duplicated figure is only safe if something derives or checks
       it. So it is computed from the data file every time. */
    const missing = COMPARABILITY_KEYS.filter((k) => env[k] === undefined || env[k] === null);

    if (missing.length === 0) {
        lines.push('**This run records every field a comparison needs**, so the next run measured the');
        lines.push('same way can be compared with it directly.');
    } else {
        lines.push(`**This run does not record ${missing.map((k) => `\`${k}\``).join(' or ')}**, so a`);
        lines.push('difference between it and another run is not yet evidence of anything on that field.');
    }

    lines.push('The 2026-11-01 run recorded neither `debugbarInPage` nor `branch`, which is why those two');
    lines.push('exist at all. That is the honest state of §6: the baseline exists, the harness is');
    lines.push('repeatable, and the comparison is owed to the next run.');
    lines.push('');
    lines.push('## Timings, in milliseconds');
    lines.push('');
    lines.push('| screen | dir | TTFB | cold TTFB | FCP | LCP | DCL | load | long tasks |');
    lines.push('|---|---|---|---|---|---|---|---|---|');
    for (const name of names) {
        for (const dir of ['ltr', 'rtl']) {
            const s = byName[name][dir];
            if (!s) { continue; }
            lines.push(`| \`${name}\` | ${dir} | ${n(s.ttfb)} | ${n(s.coldTtfb)} | ${n(s.fcp)} | `
                + `${n(s.lcp)} | ${n(s.domContentLoaded)} | ${n(s.load)} | ${n(s.longTasks)} (${n(s.longTaskMs)} ms) |`);
        }
    }
    lines.push('');
    lines.push('## Weight and layout stability');
    lines.push('');
    lines.push('| screen | dir | requests | decoded | transfer | DOM nodes | CLS |');
    lines.push('|---|---|---|---|---|---|---|');
    for (const name of names) {
        for (const dir of ['ltr', 'rtl']) {
            const s = byName[name][dir];
            if (!s) { continue; }
            lines.push(`| \`${name}\` | ${dir} | ${n(s.resources)} | ${kib(s.decodedBytes)} KiB | `
                + `${kib(s.transferBytes)} KiB | ${n(s.domNodes)} | ${s.cls} |`);
        }
    }
    lines.push('');

    /* THE ONE CONCLUSION THIS FILE DRAWS, AND IT IS DERIVED RATHER THAN TYPED. The hand-written
       README asserted that a screen was "still inside the 0.1 good threshold" while the data file
       recorded 0.1182 for it. So the threshold is applied to the data here, every time. */
    const GOOD_CLS = 0.1;
    const over = screens.filter((s) => Number(s.cls) > GOOD_CLS)
        .map((s) => `\`${s.screen}\` ${s.direction} (${s.cls})`);

    lines.push(`### CLS against the ${GOOD_CLS} "good" threshold`);
    lines.push('');
    if (over.length === 0) {
        lines.push(`Every screen in this run is at or under ${GOOD_CLS}. The worst is `
            + `${Math.max(...screens.map((s) => Number(s.cls))).toFixed(4)}.`);
    } else {
        lines.push(`**${over.length} of ${screens.length} screen/direction pairs are OVER ${GOOD_CLS}:** `
            + `${over.join(', ')}.`);
    }
    lines.push('');
    lines.push('This paragraph is computed from `baseline.json` at render time. The hand-written version of');
    lines.push('this file claimed a screen was inside the threshold while the data file recorded `0.1182`');
    lines.push('for it — which is why the claim is now derived and not typed.');
    lines.push('');

    return lines.join('\n') + '\n';
}

const baseline = JSON.parse(fs.readFileSync(IN_JSON, 'utf8'));
const rendered = render(baseline);

if (CHECK) {
    const current = fs.existsSync(OUT_MD) ? fs.readFileSync(OUT_MD, 'utf8') : '';
    if (current === rendered) {
        console.log('README.md matches baseline.json');
        process.exit(0);
    }
    console.error('README.md does NOT match baseline.json. Regenerate it:');
    console.error('  node docs/development/phase-2/tools/render-performance-baseline-readme.cjs');
    process.exit(1);
}

fs.writeFileSync(OUT_MD, rendered);
console.log(`rendered: ${OUT_MD} (${baseline.screens.length} screens from ${path.basename(IN_JSON)})`);
