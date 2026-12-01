/**
 * `P02-XC-01` — THE ONE PLACE THAT SAYS WHICH FIELDS MAKE TWO PERFORMANCE RUNS COMPARABLE.
 * =================================================================================================
 *
 * §6 of the Phase 02 master execution prompt asks to *"compare actual frontend performance against
 * a measured baseline"*. A comparison is only evidence if the two runs were measured the same way,
 * so the list of fields that must match IS part of the requirement rather than a style choice: the
 * Laravel Debugbar alone moved every figure on this harness by roughly an order of magnitude.
 *
 * WHY THIS FILE EXISTS AT ALL. The list lived inline in `render-performance-baseline-readme.cjs`,
 * and the comparator added on 2026-12-01 needs the SAME list. Two copies of it is the duplicated-
 * figure trap `CLAUDE.md` section 4 names — *"a duplicated figure is only safe if something checks
 * it"* — and this row's own history is made of exactly that: a hand-written README asserted a
 * screen was inside the CLS threshold while the data file recorded `0.1182` for it. One exported
 * constant cannot disagree with itself, and `PerformanceBaselineComparisonTest` asserts that the
 * renderer and the comparator really do read this module rather than re-declaring the list.
 *
 * `loadPerCpu` IS IN THE LIST AND IS NOT A THRESHOLD. The other five can all match while the two
 * runs measure machines under entirely different load, because `cpus` counts cores that EXIST
 * rather than cores that are FREE — measured on this box, `nproc` 4 against a 1-minute load of
 * 5.43 with another lane's suite running. A load above which a run is refused would be a number
 * invented before a measurement, so the field is recorded and compared for EQUALITY like the
 * others; what that buys is that two runs taken under different load are reported as not
 * comparable instead of being differenced.
 */

/** The fields that must be present in BOTH runs and equal between them. */
const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage', 'loadPerCpu'];

/**
 * Is a value absent? `null` and `undefined` only — `false` and `0` are recorded ANSWERS.
 *
 * Written out because it is the mistake this predicate invites: `debugbarInPage: false` is the
 * most informative value that field takes, and a falsy test would have called the run unrecorded.
 */
function absent(value) {
    return value === undefined || value === null;
}

/**
 * Compare two baselines' environments on the contract.
 *
 * Returns the whole picture rather than a boolean, because the REASON is what a reader needs: a
 * run that is not comparable because a field is missing is a different problem from one that is
 * not comparable because the machines differed.
 *
 * @returns {{comparable: boolean, missing: {left: string[], right: string[]}, differing: Array<{key: string, left: unknown, right: unknown}>}}
 */
function comparability(leftEnvironment, rightEnvironment) {
    const left = leftEnvironment || {};
    const right = rightEnvironment || {};

    const missing = {
        left: COMPARABILITY_KEYS.filter((k) => absent(left[k])),
        right: COMPARABILITY_KEYS.filter((k) => absent(right[k])),
    };

    const differing = [];

    for (const key of COMPARABILITY_KEYS) {
        if (absent(left[key]) || absent(right[key])) {
            continue;   // an absent field is reported as missing, not as a difference
        }

        /* JSON-compared rather than `===`, so an array-valued field (`loadavg`, were it ever added
           to the contract) is compared by value and not by identity. */
        if (JSON.stringify(left[key]) !== JSON.stringify(right[key])) {
            differing.push({ key, left: left[key], right: right[key] });
        }
    }

    return {
        comparable: missing.left.length === 0 && missing.right.length === 0 && differing.length === 0,
        missing,
        differing,
    };
}

module.exports = { COMPARABILITY_KEYS, comparability, absent };
