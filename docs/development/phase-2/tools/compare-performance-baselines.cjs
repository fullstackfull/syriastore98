/**
 * `P02-XC-01` — THE COMPARISON HALF OF §6, AS A TOOL RATHER THAN A PARAGRAPH.
 * =================================================================================================
 *
 *   node docs/development/phase-2/tools/compare-performance-baselines.cjs <old.json> <new.json> [out.md]
 *        --check   exit 1 and say so instead of writing, so the recorded comparison cannot be hand-edited
 *
 * §6 of the master execution prompt asks to *"compare actual frontend performance against a
 * measured baseline"*. `measure-performance-baseline.cjs` produces the baseline and
 * `render-performance-baseline-readme.cjs` renders one run's figures. **Nothing compared two runs**,
 * so the comparison existed only as a sentence somebody would write by hand — which is precisely
 * how this row's artefacts came to contradict each other: the hand-written README claimed a screen
 * was inside the CLS threshold while its own data file recorded `0.1182`.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE COMPARABILITY GATE RUNS FIRST, AND REFUSING IS THE COMMON CASE
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `P02-XC-01`'s next action says to compare *"checking `environment.debugbarInPage`, `node`, `php`,
 * `cpus` and `method` match first"*. That ordering is the whole design: a per-screen delta between
 * two runs measured differently is not a number about this phase's code, and printing it anyway is
 * worse than printing nothing, because somebody will quote it. So the gate runs before any
 * arithmetic, it reads its field list from `performance-baseline-contract.cjs` (one list, not two),
 * and when it refuses it names every reason rather than the first.
 *
 * **MEASURED ON THE TWO RUNS THAT EXIST, and all three reasons are real:** the 2026-11-01 baseline
 * records neither `debugbarInPage` nor `loadPerCpu`, the 2026-12-01 one records no `loadPerCpu`
 * either, and the two ran on **different Node versions** — `v22.23.4` against `v22.23.5`. That
 * third reason appears in no prose anywhere in this repository; the row's own account named the
 * debugbar and stopped. A tool that enumerates beats a paragraph that remembers, which is the
 * argument for this file in one line.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IT DOES *NOT* DO
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * NO VERDICT ON A DIFFERENCE, and no threshold. Phase 02 has never set an LCP, CLS or TTFB target —
 * checked, because `P03-E-02` does have targets and the two rows are often confused — and §6 asks
 * for a baseline and a comparison, not for a budget. So this prints deltas and their direction and
 * calls nothing a regression. `SaasPlatformOperations`' no-verdicts rule, applied to a different
 * surface for the same reason: a number with a verdict attached gets quoted as policy.
 *
 * IT DOES NOT RE-MEASURE. It reads two JSON files. The run that produces the second of them needs a
 * quiet machine, which is `P02-XC-01`'s remaining condition and not something a comparator can
 * supply.
 */
const fs = require('fs');
const path = require('path');
const { COMPARABILITY_KEYS, comparability, absent } = require('./performance-baseline-contract.cjs');

const CHECK = process.argv.includes('--check');
const args = process.argv.slice(2).filter((a) => a !== '--check');

if (args.length < 2) {
    console.error('usage: compare-performance-baselines.cjs <old.json> <new.json> [out.md] [--check]');
    process.exit(2);
}

const OLD_JSON = args[0];
const NEW_JSON = args[1];
const OUT_MD = args[2] || path.join(__dirname, '..', 'evidence', 'performance-baseline', 'COMPARISON.md');

/** The measurements this comparator differences. Bytes and counts are included; they move too. */
const METRICS = [
    { key: 'ttfb', unit: 'ms' },
    { key: 'fcp', unit: 'ms' },
    { key: 'lcp', unit: 'ms' },
    { key: 'domContentLoaded', unit: 'ms' },
    { key: 'load', unit: 'ms' },
    { key: 'cls', unit: '' },
    { key: 'longTaskMs', unit: 'ms' },
    { key: 'resources', unit: '' },
    { key: 'transferBytes', unit: 'bytes' },
    { key: 'domNodes', unit: '' },
];

function show(value) {
    if (absent(value)) {
        return '**unrecorded**';
    }

    return typeof value === 'number' ? `\`${value.toLocaleString('en-US')}\`` : `\`${String(value)}\``;
}

/** A screen's identity across two runs: the same URL in the same direction, never the array index. */
function identify(screen) {
    return `${screen.url} [${screen.direction}]`;
}

function render(oldRun, newRun) {
    const verdict = comparability(oldRun.environment, newRun.environment);
    const lines = [];

    lines.push('# Phase 02 §6 — performance baseline comparison');
    lines.push('');
    lines.push('**Generated. Do not edit.** `compare-performance-baselines.cjs` writes this file, and');
    lines.push('`--check` plus `PerformanceBaselineComparisonTest` refuse a hand-edited copy — for the');
    lines.push("reason this row's own history gives: the hand-written baseline README asserted a screen was");
    lines.push('inside the CLS threshold while its data file recorded `0.1182` for it.');
    lines.push('');
    lines.push(`- **earlier run:** \`${oldRun.measuredAt}\` at commit \`${oldRun.commit}\``);
    lines.push(`- **later run:** \`${newRun.measuredAt}\` at commit \`${newRun.commit}\``);
    lines.push('');
    lines.push('## Comparability, checked before any arithmetic');
    lines.push('');
    lines.push('Each of these fields moves the figures more than this phase\'s code does, so a per-screen');
    lines.push('difference means nothing until all of them are present in both runs and equal between them.');
    lines.push('');
    lines.push('| field | earlier run | later run | |');
    lines.push('|---|---|---|---|');

    for (const key of COMPARABILITY_KEYS) {
        const left = (oldRun.environment || {})[key];
        const right = (newRun.environment || {})[key];
        let mark = 'same';

        if (absent(left) || absent(right)) {
            mark = '**unrecorded**';
        } else if (JSON.stringify(left) !== JSON.stringify(right)) {
            mark = '**differs**';
        }

        lines.push(`| \`${key}\` | ${show(left)} | ${show(right)} | ${mark} |`);
    }

    lines.push('');

    if (verdict.comparable) {
        lines.push('**COMPARABLE.** Every field the contract names is recorded in both runs and identical,');
        lines.push('so the differences below are about what changed between the two commits.');
    } else {
        lines.push('## NOT COMPARABLE — and this is the result, not a failure of the tool');
        lines.push('');
        lines.push('No per-screen differences are printed below. Printing them would produce numbers that');
        lines.push('look like evidence about this phase and are not, and somebody would quote them.');
        lines.push('');

        for (const side of ['left', 'right']) {
            const which = side === 'left' ? 'earlier' : 'later';

            if (verdict.missing[side].length > 0) {
                lines.push(`- the **${which}** run records no ${verdict.missing[side]
                    .map((k) => `\`${k}\``)
                    .join(' or ')}, so that field cannot be matched at all`);
            }
        }

        for (const d of verdict.differing) {
            lines.push(`- \`${d.key}\` **differs**: ${show(d.left)} against ${show(d.right)}`);
        }

        lines.push('');
        lines.push('What closes this is one more harness run recording every field, on a machine that is not');
        lines.push('oversubscribed — `loadPerCpu` is in the contract precisely because `cpus` counts cores');
        lines.push('that exist rather than cores that are free.');
    }

    lines.push('');
    lines.push('## Screens seen by each run');
    lines.push('');

    const oldScreens = new Map((oldRun.screens || []).map((s) => [identify(s), s]));
    const newScreens = new Map((newRun.screens || []).map((s) => [identify(s), s]));
    const onlyOld = [...oldScreens.keys()].filter((k) => !newScreens.has(k));
    const onlyNew = [...newScreens.keys()].filter((k) => !oldScreens.has(k));
    const shared = [...oldScreens.keys()].filter((k) => newScreens.has(k));

    lines.push(`- measured by both: **${shared.length}**`);
    lines.push(`- only by the earlier run: **${onlyOld.length}**${onlyOld.length ? ` (${onlyOld.join(', ')})` : ''}`);
    lines.push(`- only by the later run: **${onlyNew.length}**${onlyNew.length ? ` (${onlyNew.join(', ')})` : ''}`);
    lines.push('');
    lines.push('Screens are matched on URL and direction, never on position in the array: a harness that');
    lines.push('gains or reorders a screen would otherwise difference one page against another.');
    lines.push('');

    if (verdict.comparable) {
        lines.push('## Differences, per screen');
        lines.push('');
        lines.push('No verdicts and no thresholds. Phase 02 has never set an LCP, CLS or TTFB target — §6 asks');
        lines.push('for a baseline and a comparison, not a budget — so nothing here is called a regression.');
        lines.push('');
        lines.push(`| screen | metric | earlier | later | change |`);
        lines.push('|---|---|---|---|---|');

        for (const id of shared) {
            for (const metric of METRICS) {
                const left = oldScreens.get(id)[metric.key];
                const right = newScreens.get(id)[metric.key];

                if (absent(left) || absent(right) || left === right) {
                    continue;
                }

                const delta = right - left;
                const sign = delta > 0 ? '+' : '';
                lines.push(`| ${id} | \`${metric.key}\` | ${show(left)} | ${show(right)} | ${sign}${
                    Number(delta.toFixed(4)).toLocaleString('en-US')
                }${metric.unit ? ' ' + metric.unit : ''} |`);
            }
        }

        lines.push('');
    }

    return lines.join('\n') + '\n';
}

const oldRun = JSON.parse(fs.readFileSync(OLD_JSON, 'utf8'));
const newRun = JSON.parse(fs.readFileSync(NEW_JSON, 'utf8'));
const rendered = render(oldRun, newRun);

if (CHECK) {
    const current = fs.existsSync(OUT_MD) ? fs.readFileSync(OUT_MD, 'utf8') : '';

    if (current === rendered) {
        console.log(`${path.basename(OUT_MD)} matches the two baselines`);
        process.exit(0);
    }

    console.error(`${path.basename(OUT_MD)} does NOT match the two baselines. Regenerate it.`);
    process.exit(1);
}

fs.writeFileSync(OUT_MD, rendered);
console.log(`wrote: ${OUT_MD} (comparable: ${comparability(oldRun.environment, newRun.environment).comparable})`);
