#!/usr/bin/env node
/**
 * THE COUPON SPEND GUARD, EXECUTED IN A REAL BROWSER, WITH NO SERVER.  `GAP-525` / `J180` / `J181`.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `App\Support\Commerce\CouponSpendRule` is the one expression of the rule, and
 * `resources/views/coupon/partials/spend-rule-guard.blade.php` applies it in the browser. The
 * comparison OPERATORS therefore exist twice -- PHP there, JavaScript here -- because CI installs
 * no Node (`.github/workflows/ci.yml` has no `setup-node`), so nothing in the PHP suite can execute
 * the guard. That residual was recorded as measured by a file named
 * `check-coupon-spend-guard-live.cjs` in FOUR places, and **no such file has ever existed**: the
 * live check was written inside `check-client-server-agreement-live.cjs`. A citation to a tool that
 * is not there reads as evidence and is not. All four citations were corrected on 2026-12-03 and
 * this file was written so that one of them can point at something runnable.
 *
 * HOW IT DIFFERS FROM `check-client-server-agreement-live.cjs`, AND WHY BOTH ARE WANTED. That one
 * drives the real forms inside the real modal against a running application, after a merchant login
 * and a seeded fixture, and it also measures the refusal's CONTRAST and its announcement. It is the
 * better instrument and it needs an environment. This one needs nothing but the repository: it
 * reads the guard's own `<script>` out of the Blade file, asks PHP for the real contract, builds a
 * minimal page around them, and drives the truth table in Chromium. So the operators can be checked
 * from a bare checkout, which is where they were previously checked by nothing at all.
 *
 * **THE SERVER IS THE ORACLE AT RUN TIME.** Nothing about the rule is written in this file. For
 * every row it asks `CouponSpendRule::refusal()` -- the function the controller refuses with -- and
 * then asks the browser, and compares the two ANSWERS and the two REASONS. A row whose expectation
 * was baked in here would be a second statement of the belief rather than a measurement of it,
 * which is the failure `CouponSpendGuardAgreesWithTheServerTest`'s docblock records.
 *
 * PRECONDITIONS, stated so a run that proves nothing is recognisable as one:
 *   - `php` on PATH, and this repository's `vendor/` installed, because the contract comes from the
 *     application (it calls `__()`, so the container must boot);
 *   - `playwright` resolvable, with a Chromium it can launch;
 *   - no database, no web server, no login, no seeded fixture.
 *
 * USAGE
 *     node docs/development/phase-2/tools/check-coupon-spend-guard-offline.cjs
 *
 * EXIT CODE: 0 when every row agrees, 1 on any disagreement or if it could not look. Unlike the
 * read-only census scripts this one IS a gate on an agreement, so a non-zero exit is the point.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '../../../..');
const GUARD = path.join(ROOT, 'resources/views/coupon/partials/spend-rule-guard.blade.php');

/**
 * THE TRUTH TABLE'S INPUTS ONLY -- never its answers.
 *
 * `max: ''` and `min: ''` are what an untouched `Form::number()` posts. On the server
 * `ConvertEmptyStringsToNull` turns them into `null` before the rule sees them, and the PHP probe
 * below reproduces exactly that step; in the browser they are the empty string the guard's own
 * `blank()` tests for. Writing `null` on either side would measure a payload no browser sends.
 */
const ROWS = [
    { label: 'below both', type: 'flat', discount: '5', min: '10', max: '100' },
    { label: 'discount EQUALS the minimum', type: 'flat', discount: '10', min: '10', max: '100' },
    { label: 'discount above the minimum', type: 'flat', discount: '11', min: '10', max: '100' },
    { label: 'discount EQUALS the maximum', type: 'flat', discount: '5', min: '10', max: '5' },
    { label: 'discount above the maximum', type: 'flat', discount: '5', min: '10', max: '3' },
    { label: 'maximum left BLANK', type: 'flat', discount: '5', min: '10', max: '' },
    { label: 'maximum typed as ZERO', type: 'flat', discount: '5', min: '10', max: '0' },
    { label: 'maximum typed as a NEGATIVE', type: 'flat', discount: '5', min: '10', max: '-5' },
    { label: 'minimum left BLANK', type: 'flat', discount: '5', min: '', max: '' },
    { label: 'minimum BLANK and maximum ZERO', type: 'flat', discount: '5', min: '', max: '0' },
    { label: 'fixed product discount, EQUALS the minimum', type: 'fixed product discount', discount: '10', min: '10', max: '100' },
    { label: 'percentage, exempt from the discount/spend comparison', type: 'percentage', discount: '10', min: '10', max: '3' },
    { label: 'percentage, NOT exempt from the zero maximum', type: 'percentage', discount: '10', min: '10', max: '0' },
];

function fail(message) {
    process.stderr.write('COULD NOT LOOK: ' + message + '\n');
    process.exit(1);
}

/** The contract and the server's answer for every row, from the application itself. */
function askTheServer() {
    const probe = `
        require '${ROOT}/vendor/autoload.php';
        $app = require '${ROOT}/bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

        $rule = App\\Support\\Commerce\\CouponSpendRule::class;
        $contract = $rule::clientContract();

        /* The three refusals the rule can give, so a disagreement names WHICH reason moved and not
           merely that something did -- CLAUDE.md: a refusal asserted without its reason. */
        $kinds = [
            $contract['minimumMessage'] => 'minimum',
            $contract['maximumMessage'] => 'maximum',
            $contract['zeroMaximumMessage'] => 'zeroMaximum',
        ];
        $server = [
            __('Discount amount is bigger than Minimum spend') => 'minimum',
            __('Discount amount is bigger than Maximum spend') => 'maximum',
            $contract['zeroMaximumMessage'] => 'zeroMaximum',
        ];

        $rows = json_decode(file_get_contents('php://stdin'), true);
        $out = [];

        foreach ($rows as $row) {
            /* ConvertEmptyStringsToNull, reproduced: this is the middleware's half. */
            $refusal = $rule::refusal(
                $row['type'],
                $row['discount'] === '' ? null : $row['discount'],
                $row['min'] === '' ? null : $row['min'],
                $row['max'] === '' ? null : $row['max'],
            );

            if ($refusal !== null && ! isset($server[$refusal])) {
                fwrite(STDERR, 'the rule gave a refusal this tool cannot classify: ' . $refusal . PHP_EOL);
                exit(2);
            }

            $out[] = [
                'label' => $row['label'],
                'blocked' => $refusal !== null,
                'kind' => $refusal === null ? null : $server[$refusal],
            ];
        }

        echo json_encode(['contract' => $contract, 'rows' => $out, 'kinds' => $kinds]);
    `;

    try {
        return JSON.parse(execFileSync('php', ['-r', probe], {
            input: JSON.stringify(ROWS),
            encoding: 'utf8',
            maxBuffer: 8 * 1024 * 1024,
        }));
    } catch (e) {
        fail('the PHP probe did not answer. ' + (e.stderr || e.message));
    }
}

/** The guard's own `<script>` body and its holder element, taken from the shipped Blade file. */
function readTheGuard() {
    if (!fs.existsSync(GUARD)) {
        fail('the guard partial is not at ' + GUARD);
    }

    /*
     * STRIP THE BLADE COMMENT FIRST, AND THIS IS NOT A PRECAUTION -- IT IS A MEASURED FAILURE OF
     * THE FIRST VERSION OF THIS FILE. The partial's docblock explains what the guard does, so it
     * contains the literal `<script>` as prose; a non-greedy match over the raw file therefore
     * began INSIDE the comment and ran to the real closing tag, handing Chromium a body whose
     * first line was English. CLAUDE.md records this class in exactly this syntax (a Blade comment
     * containing the literal `<a>` while explaining that a call had been moved out of an anchor):
     * a census that reads comments can be broken by prose about the thing it measures.
     *
     * The reachability check below did NOT catch it, which is the part worth carrying: the body
     * still contained `data-ss-coupon-spend-rule`, because the prose sat in FRONT of the real
     * script rather than instead of it. An inclusion check answers "is the right thing in here",
     * never "is anything else in here too".
     */
    const source = fs.readFileSync(GUARD, 'utf8')
        .replace(/\{\{--[\s\S]*?--\}\}/g, '');

    const script = /<script>([\s\S]*?)<\/script>/.exec(source);

    if (!script) {
        fail('the guard partial carries no <script> block, so there is nothing to execute');
    }

    const body = script[1].trim();

    /* REACHABILITY: prove the extracted body is the guard and not a stray block, so a changed
       partial cannot make every row below pass against an empty string. */
    if (!body.includes('data-ss-coupon-spend-rule')) {
        fail('the extracted <script> does not read the contract, so it is not the guard');
    }

    /* And prove nothing is in FRONT of it. The guard is one IIFE; anything else means the match
       started somewhere this tool did not intend, as it once did. */
    if (!body.startsWith('(function')) {
        fail('the extracted <script> does not begin with the guard\'s IIFE, so the match picked up '
            + 'something else: ' + JSON.stringify(body.slice(0, 80)));
    }

    return body;
}

(async () => {
    let chromium;

    try {
        ({ chromium } = require('playwright'));
    } catch (e) {
        fail('playwright is not resolvable. ' + e.message);
    }

    const { contract, rows: expected } = askTheServer();
    const guard = readTheGuard();

    let browser;

    try {
        browser = await chromium.launch();
    } catch (e) {
        fail('chromium would not launch. ' + e.message);
    }

    const page = await browser.newPage();

    /*
     * SURFACE THE PAGE'S OWN ERRORS. When the extraction above was broken, the only symptom was
     * "the guard did not bind" -- true, and useless, because the real event was a SyntaxError in
     * the body. A harness that hides the browser's complaint costs more time than the bug.
     */
    const pageErrors = [];
    page.on('pageerror', (e) => { pageErrors.push(e.message); });
    page.on('console', (m) => {
        if (m.type() === 'error') { pageErrors.push('console: ' + m.text()); }
    });

    /*
     * THE MINIMAL PAGE THE GUARD NEEDS: its own form, the four fields it reads by name, and the
     * holder carrying the real contract. Deliberately NOT a copy of the coupon form -- the markup
     * around the guard is what `check-client-server-agreement-live.cjs` measures, against the real
     * modal. What this page is for is the OPERATORS.
     */
    await page.setContent(`<!doctype html><html><body>
        <form id="f" action="about:blank" method="post">
            <select name="coupon_type"><option value="flat">flat</option>
                <option value="fixed product discount">fixed product discount</option>
                <option value="percentage">percentage</option></select>
            <input name="discount_amount" type="number">
            <input name="minimum_spend" type="number">
            <input name="maximum_spend" type="number">
        </form>
        <div data-ss-coupon-spend-rule='${JSON.stringify(contract).replace(/'/g, '&#39;')}' hidden></div>
        <script>${guard.replace(/<\/script/gi, '<\\/script')}</script>
    </body></html>`);

    /*
     * THE PREMISE. The guard binds to `holder.closest('form')`, and here the holder is OUTSIDE the
     * form, so it would bind to nothing -- the whole run would read as "the browser allows
     * everything" and every accepting row would pass for the wrong reason. Measured on the first
     * version of this file, which is why the holder is moved into the form and the binding is then
     * asserted before any row is driven.
     */
    const bound = await page.evaluate(() => {
        const holder = document.querySelector('[data-ss-coupon-spend-rule]');
        const form = document.getElementById('f');
        form.appendChild(holder);
        holder.removeAttribute('data-ss-bound');
        form.removeAttribute('data-ss-spend-guard');

        /* Re-run the guard now that the holder is inside the form. The IIFE already ran once and
           found no form; re-executing its source is how it gets a second chance. */
        const again = document.createElement('script');
        again.textContent = document.querySelector('script:last-of-type').textContent;
        document.body.appendChild(again);

        return form.getAttribute('data-ss-spend-guard') === 'on';
    });

    if (!bound) {
        await browser.close();
        fail('the guard did not bind to the form, so no row below would mean anything.'
            + (pageErrors.length ? ' The page reported: ' + pageErrors.join(' | ')
                                 : ' The page reported no error at all.'));
    }

    const measured = await page.evaluate((rows) => {
        const form = document.getElementById('f');
        const field = (n) => form.querySelector('[name="' + n + '"]');
        const out = [];

        for (const row of rows) {
            field('coupon_type').value = row.type;
            field('discount_amount').value = row.discount;
            field('minimum_spend').value = row.min;
            field('maximum_spend').value = row.max;

            const proceeded = form.dispatchEvent(
                new Event('submit', { cancelable: true, bubbles: true }));

            const box = form.querySelector('.ss-spend-refusal .ss-alert__body');

            out.push({
                label: row.label,
                blocked: !proceeded,
                message: box ? box.textContent : null,
            });
        }

        return out;
    }, ROWS);

    /*
     * `MKT-002` -- SECTION 2: THE REFUSAL REACHES A FIELD THAT IS BEHIND A CLOSED DISCLOSURE.
     *
     * Both coupon forms now collapse `minimum_spend`, `maximum_spend` and the per-customer cap
     * behind the advanced-fields component, which renders a native `<details>`. Two of the three
     * fields this guard names as the culprit are therefore inside it -- and a control in a CLOSED
     * `<details>` CANNOT TAKE FOCUS. The guard's `try { culprit.focus(); } catch` swallows that by
     * design, so the failure is silent: the merchant reads "a maximum of zero is not a limit" with
     * no maximum-spend field anywhere on the screen.
     *
     * THIS IS THE ONLY INSTRUMENT THAT CAN MEASURE IT. Focus and the UA's own hiding of a closed
     * `<details>` are browser facts; no PHP test in this repository can observe either, and the
     * static assertion in `MarketingProgressiveDisclosureTest` can only say the markup is shaped
     * right. So the section is driven here, on the same page and the same guard source, with the
     * maximum-spend field moved inside a closed `<details>` exactly as the real forms have it.
     *
     * BOTH DIRECTIONS ARE REPORTED: the section must be OPEN afterwards and the field must HOLD
     * FOCUS. Asserting only the first would pass against a guard that opens the section and then
     * focuses nothing, which is the same dead end one step further along.
     */
    const disclosure = await page.evaluate((zeroMaximum) => {
        const form = document.getElementById('f');
        const maximum = form.querySelector('[name="maximum_spend"]');

        const box = document.createElement('details');
        box.className = 'ss-advanced';
        const head = document.createElement('summary');
        head.textContent = 'Who can use it, and limits';
        box.appendChild(head);
        maximum.parentNode.insertBefore(box, maximum);
        box.appendChild(maximum);

        form.querySelector('[name="coupon_type"]').value = 'flat';
        form.querySelector('[name="discount_amount"]').value = '5';
        form.querySelector('[name="minimum_spend"]').value = '10';
        maximum.value = '0';

        /* The previous section left a refusal in the form; the guard clears its own on each
           submit, but the starting state is asserted rather than assumed. */
        const wasClosed = box.open === false;

        const proceeded = form.dispatchEvent(
            new Event('submit', { cancelable: true, bubbles: true }));

        const message = form.querySelector('.ss-spend-refusal .ss-alert__body');

        return {
            wasClosed: wasClosed,
            blocked: !proceeded,
            refusedWithTheZeroMessage: message !== null && message.textContent === zeroMaximum,
            open: box.open === true,
            focused: document.activeElement === maximum,
            invalid: maximum.getAttribute('aria-invalid') === 'true',
        };
    }, contract.zeroMaximumMessage);

    await browser.close();

    const kindOf = (message) => {
        if (message === null) { return null; }
        if (message === contract.minimumMessage) { return 'minimum'; }
        if (message === contract.maximumMessage) { return 'maximum'; }
        if (message === contract.zeroMaximumMessage) { return 'zeroMaximum'; }

        return 'UNKNOWN(' + message + ')';
    };

    let failures = 0;

    process.stdout.write('coupon spend guard -- the browser against the server, row by row\n');
    process.stdout.write('===============================================================\n');

    for (let i = 0; i < ROWS.length; i++) {
        const want = expected[i];
        const got = measured[i];
        const gotKind = kindOf(got.message);
        const ok = want.blocked === got.blocked && want.kind === gotKind;

        if (!ok) { failures++; }

        process.stdout.write(
            (ok ? '  ok   ' : '  FAIL ') + want.label.padEnd(54)
            + ' server=' + (want.kind === null ? 'allow' : 'refuse:' + want.kind).padEnd(20)
            + ' browser=' + (gotKind === null ? (got.blocked ? 'refuse:NO MESSAGE' : 'allow') : 'refuse:' + gotKind)
            + '\n');
    }

    process.stdout.write('\n' + ROWS.length + ' rows, ' + failures + ' disagreement(s)\n');

    /* `MKT-002` -- section 2. */
    process.stdout.write('\nthe refusal against a field behind a closed disclosure\n');
    process.stdout.write('=====================================================\n');

    const checks = [
        ['the section started closed (the premise)', disclosure.wasClosed],
        ['the submit was refused', disclosure.blocked],
        ['the refusal is the zero-maximum one', disclosure.refusedWithTheZeroMessage],
        ['the disclosure was OPENED by the guard', disclosure.open],
        ['the field at fault HOLDS FOCUS', disclosure.focused],
        ['the field at fault is marked aria-invalid', disclosure.invalid],
    ];

    for (const [label, ok] of checks) {
        if (!ok) { failures++; }
        process.stdout.write((ok ? '  ok   ' : '  FAIL ') + label + '\n');
    }

    if (failures > 0) {
        process.stdout.write(
            '\nThe browser guard and the server no longer give the same answer. The rule is\n'
            + '`App\\Support\\Commerce\\CouponSpendRule`; the guard applies its contract and must not\n'
            + 'state a boundary of its own. GAP-525 is exactly this disagreement.\n');
        process.exit(1);
    }

    process.exit(0);
})();
