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
 * `loadPerCpu` IS DISCLOSED AND DOES NOT GATE — `GAP-520`, settled 2026-12-02.
 * -------------------------------------------------------------------------------------------------
 * It USED to be a seventh gating field, for a sound-sounding reason: the other five can all match
 * while the two runs measure machines under entirely different load, because `cpus` counts cores
 * that EXIST rather than cores that are FREE — measured on this box, `nproc` 4 against a 1-minute
 * load of 5.43 with another lane's suite running.
 *
 * **BUT THE GATE WAS UNSATISFIABLE, WHICH IS NOT THE SAME AS STRICT.** The harness records
 * `Number((os.loadavg()[0] / os.cpus().length).toFixed(2))` and `comparability()` compares every
 * field with `JSON.stringify`. Measured: five samples 1.5 s apart gave THREE distinct values (1.9,
 * 1.84, 1.88), and `0.26` against `0.27` — two readings of the same quiet machine — answered NOT
 * COMPARABLE. No two real runs ever agree to one hundredth of a load average, so the field refused
 * every comparison this row asks for, for a reason that is noise.
 *
 * **AND A BAND WOULD NOT FIX IT, IT WOULD RELOCATE IT.** The deciding fact is a property of the
 * instrument rather than a question about policy: this value is ONE INSTANTANEOUS SAMPLE of the
 * one-minute load average, taken at one moment of a twelve-screen run. It is not a property of the
 * run. Gating a whole-run comparison on a one-instant reading attributes to that reading a
 * precision it does not have, whatever width the band is given — the same error as exact equality,
 * made quieter. A band would additionally need a number invented before a measurement, which the
 * paragraph above rejected in terms.
 *
 * **SO THE FIELD IS RECORDED, PRINTED FOR BOTH RUNS, AND JUDGED BY THE READER.** Nothing is lost:
 * `1.84` against `0.26` tells a reader at once that one of those runs was taken on a contended box,
 * which is the field's real evidential use. What goes is a gate no pair of runs could pass.
 *
 * **THIS IS A DEMOTION, NOT A GATE SWITCHED OFF, and the difference is measurable:** the two
 * committed runs are STILL not comparable afterwards, on `node` (`v22.23.4` against `v22.23.5`) and
 * on the earlier run's absent `debugbarInPage`. Nothing became comparable that was not.
 * `Tests\Unit\Ci\PerformanceComparabilityIsReachableTest` pins every clause of this paragraph,
 * including that the five remaining fields each still refuse on their own.
 */

/** The fields that must be present in BOTH runs and equal between them, or the comparison is refused. */
const COMPARABILITY_KEYS = ['node', 'php', 'cpus', 'method', 'debugbarInPage'];

/**
 * Fields recorded and PRINTED for both runs, never gating — `GAP-520`.
 *
 * A separate list rather than an omission, because the field's value is the point: dropping
 * `loadPerCpu` from the contract altogether would leave the harness recording something nothing
 * prints, and a reader with no way to see that one of two runs was measured on a contended box.
 */
const DISCLOSED_KEYS = ['loadPerCpu'];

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
 * `disclosed` carries the non-gating fields with both values and a `state` of `'same'`,
 * `'differs'` or `'unrecorded'`, so a caller renders them without deciding anything.
 *
 * @returns {{comparable: boolean, missing: {left: string[], right: string[]}, differing: Array<{key: string, left: unknown, right: unknown}>, disclosed: Array<{key: string, left: unknown, right: unknown, state: string}>}}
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

    /* GAP-520. Described, never counted towards `comparable`. */
    const disclosed = DISCLOSED_KEYS.map((key) => ({
        key,
        left: left[key],
        right: right[key],
        state: (absent(left[key]) || absent(right[key]))
            ? 'unrecorded'
            : (JSON.stringify(left[key]) !== JSON.stringify(right[key]) ? 'differs' : 'same'),
    }));

    return {
        comparable: missing.left.length === 0 && missing.right.length === 0 && differing.length === 0,
        missing,
        differing,
        disclosed,
    };
}

module.exports = { COMPARABILITY_KEYS, DISCLOSED_KEYS, comparability, absent };
