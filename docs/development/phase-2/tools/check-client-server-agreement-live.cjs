#!/usr/bin/env node
'use strict';
/**
 * `GAP-524` / `GAP-525` — DO THE TWO FORMS NOW AGREE WITH THE SERVER, IN A REAL BROWSER?
 *
 * NO REAL CUSTOMER DATA. The tenant is `database/seed-p2dev.php` plus
 * `seed-gap524-gap525-fixtures.php` (a grandchild category and one flat coupon).
 *
 * WHY THIS CANNOT LIVE IN THE PHP SUITE. Both defects were CLIENTS disagreeing with servers, and
 * one of the two clients is JavaScript. `CouponSpendGuardAgreesWithTheServerTest` can measure the
 * server's truth table, that the shared rule reproduces it and that both forms carry the contract
 * — it cannot execute the guard, and CI installs no Node (`.github/workflows/ci.yml` has no
 * `setup-node`), so a test that shelled out here would be red in CI rather than informative. The
 * guard's three decisions are therefore measured HERE, by typing into the real form and watching
 * whether the real submit leaves the browser.
 *
 * WHAT IS MEASURED
 *
 *   GAP-524 (category) — the parent select in the real edit modal: which options are `disabled`,
 *     against the subtree the server refuses. The seed is three deep (Textiles > Scarves & Shawls
 *     > Silk Scarves), so a fix that disabled only DIRECT children would fail here.
 *
 *   GAP-525 (coupon) — eight rows typed into the real create form and the real edit form. The
 *     request is intercepted, so a submission that SHOULD be blocked is observable as a POST that
 *     did not happen, and one that should pass is observable as a POST that did.
 *
 *   Both — in all four leg combinations, and the refusal block's own contrast on the surface the
 *     host dialog really draws it on.
 *
 * PRECONDITIONS, asserted rather than assumed: the documented preview instance on 8899,
 * `APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`.
 *
 * usage: node check-client-server-agreement-live.cjs [baseUrl]
 */
const { chromium } = require('playwright');
const H = require('./live-harness.cjs');

const BASE = process.argv[2] || 'http://127.0.0.1:8899';
const STORE_ID = 1;
const EMAIL = 'merchant@example.test';
const PASSWORD = 'password';

/* The seeded tree. Measured by the fixture tool, not assumed: root 1 > child 4 > grandchild 5. */
const ROOT = 1;
const CHILD = 4;
const GRANDCHILD = 5;
const SIBLING_ROOTS = [2, 3];

/**
 * THE COUPON TRUTH TABLE, the same rows the Feature test drives at the server, minus the
 * percentage rows (the browser exempts by type, and that is covered separately below).
 *
 * `blocked` is what the SERVER does, measured in
 * `CouponSpendGuardAgreesWithTheServerTest::test_the_servers_spend_boundary_is_what_this_file_claims_it_is`.
 * The browser agreeing with it is the whole question.
 *
 * UPDATED 2026-12-03 FOR THE OWNER'S RULINGS `J180` AND `J181`
 * (`docs/development/OWNER-RULINGS-2026-12-03.md` §3-§4). Three rows changed and one is new:
 * a discount EQUAL to the minimum spend is now allowed, a BLANK maximum now means no maximum, and
 * a maximum typed as ZERO is refused with its own wording -- "zero must never mean unlimited".
 */
const SPEND_ROWS = [
    { label: 'below both', discount: '5', min: '10', max: '100', blocked: false },
    { label: 'discount EQUALS the minimum', discount: '10', min: '10', max: '100', blocked: false },
    { label: 'discount above the minimum', discount: '11', min: '10', max: '100', blocked: true },
    { label: 'discount EQUALS the maximum', discount: '5', min: '10', max: '5', blocked: true },
    { label: 'discount above the maximum', discount: '5', min: '10', max: '3', blocked: true },
    { label: 'maximum left BLANK', discount: '5', min: '10', max: '', blocked: false },
    { label: 'maximum typed as ZERO', discount: '5', min: '10', max: '0', blocked: true },
    { label: 'minimum left BLANK', discount: '5', min: '', max: '', blocked: false },
    { label: 'minimum BLANK and maximum ZERO', discount: '5', min: '', max: '0', blocked: true },
];

(async () => {
    const r = H.reporter();
    const browser = await chromium.launch({ args: ['--no-sandbox'] });

    try {
        /*
         * THE PRINCIPAL REALLY HOLDS THE FOUR RIGHTS THESE FORMS NEED -- asserted, not assumed.
         * `seed-gap524-gap525-fixtures.php` grants two of them to the preview role, and a harness
         * that silently measured a refusal page instead is exactly the F42 shape. This is also why
         * it is a PREMISE and not a conclusion: who may reach these forms is decided by the suite.
         */
        const rights = JSON.parse(require('child_process').execFileSync('php',
            ['artisan', 'tinker', '--execute',
                `$u = App\\Models\\User::where('email','${EMAIL}')->first();`
                + ` echo json_encode(collect(['Manage Coupon','Create Coupon','Edit Coupon',`
                + `'Manage Product Category','Edit Product Category'])`
                + `->mapWithKeys(fn($p) => [$p => (bool) $u->isAbleTo($p)]));`],
            { cwd: H.REPO, encoding: 'utf8' }).trim().split('\n').pop());

        for (const [name, held] of Object.entries(rights)) {
            r.check(`premise · the preview merchant holds ${name}`, held === true,
                'run seed-gap524-gap525-fixtures.php; without it the harness measures refusal pages');
        }

        for (const leg of H.LEGS) {
            H.applyLeg(leg, STORE_ID, EMAIL);

            const context = await browser.newContext({ viewport: { width: 1280, height: 950 } });
            const page = await context.newPage();
            page.on('pageerror', (e) => console.log('  (page error) ' + e.message.slice(0, 140)));

            /*
             * EVERY FORM POST IS ABORTED, AND ABORTED RATHER THAN FULFILLED FOR A MEASURED REASON:
             * fulfilling it with a 200 body is a NAVIGATION, so the first row that was supposed to
             * leave the browser took the modal with it and the next row's `page.evaluate` found
             * `null` -- the run died mid-table. An aborted request is still recorded, nothing is
             * written, and the open dialog survives, so the whole table runs against one form.
             */
            let posts = [];
            const record = (route, name) => {
                if (route.request().method() === 'POST') {
                    posts.push(name);
                    return route.abort('aborted');
                }
                return route.continue();
            };
            await page.route('**/coupon', (route) => record(route, 'coupon.store'));
            await page.route('**/coupon/*', (route) => record(route, 'coupon.update'));

            await H.signIn(page, BASE, EMAIL, PASSWORD);
            await H.verifyLeg(page, leg, r.check);

            // =====================================================================================
            //  GAP-524 -- the parent select in the real edit modal
            // =====================================================================================
            const editable = await H.openModal(page, BASE, {
                index: '/category',
                indexIdentity: '.ss-dt-card-body',
                match: `/category/${ROOT}/edit`,
                identity: '[name="parent_id"]',
                label: `${leg.id} · category ${ROOT} edit`,
            }, r.check);

            if (editable) {
                const options = await page.evaluate(() => {
                    const sel = document.querySelector('#commanModel .modal-content [name="parent_id"]');
                    return Array.prototype.map.call(sel.options, (o) => ({
                        value: o.value, disabled: o.disabled, text: (o.textContent || '').trim().slice(0, 40),
                    }));
                });

                const disabled = options.filter((o) => o.disabled && o.value !== '')
                    .map((o) => Number(o.value)).sort((a, b) => a - b);

                r.check(`${leg.id} · editing the ROOT disables itself, its child AND its grandchild`,
                    JSON.stringify(disabled) === JSON.stringify([ROOT, CHILD, GRANDCHILD]),
                    `disabled=${JSON.stringify(disabled)} expected=${JSON.stringify([ROOT, CHILD, GRANDCHILD])}`,
                    `disabled=${JSON.stringify(disabled)} of ${options.length} options`);

                for (const sibling of SIBLING_ROOTS) {
                    const o = options.find((x) => Number(x.value) === sibling);
                    r.check(`${leg.id} · unrelated root ${sibling} is still selectable`,
                        !!o && !o.disabled, o ? 'it is disabled' : 'the option is missing');
                }

                /* AND THE SELECT A MERCHANT ACTUALLY OPERATES IS select2, which REPLACES the
                   element. A `disabled` attribute the replacement ignores would be a fix that is
                   true in the DOM and false on the screen -- so the rendered list is read too. */
                const s2 = await page.evaluate(() => {
                    const sel = document.querySelector('#commanModel .modal-content [name="parent_id"]');
                    if (!window.jQuery || !jQuery(sel).data('select2')) return { enhanced: false };
                    jQuery(sel).select2('open');
                    const items = Array.prototype.map.call(
                        document.querySelectorAll('.select2-results__option'),
                        (li) => ({
                            text: (li.textContent || '').trim().slice(0, 40),
                            disabled: li.getAttribute('aria-disabled') === 'true',
                        }));
                    jQuery(sel).select2('close');
                    return { enhanced: true, items: items };
                });

                /*
                 * WHICHEVER WIDGET THE MERCHANT ACTUALLY GETS, the refused options must be
                 * unavailable in it. The view puts `select2` on this element, but select2 does not
                 * initialise inside this ajax dialog on this instance (measured: `jQuery(sel)
                 * .data('select2')` is undefined on all four legs), so the control a merchant
                 * operates is the NATIVE select -- where `disabled` is honoured by the browser
                 * itself. Reported as the branch taken rather than asserted as a wish: a case that
                 * demanded select2 would be red for a page that is in fact correct, and a case that
                 * skipped when select2 was absent would stop measuring the moment it appeared.
                 */
                if (s2.enhanced) {
                    const shownDisabled = s2.items.filter((i) => i.disabled).length;
                    r.check(`${leg.id} · select2's own list shows the refused options as unavailable`,
                        shownDisabled === 3,
                        `aria-disabled options in the open list=${shownDisabled}, expected 3 `
                        + `(items: ${JSON.stringify(s2.items).slice(0, 200)})`,
                        `${shownDisabled} of ${s2.items.length} shown unavailable`);
                } else {
                    const native = await page.evaluate(() => {
                        const sel = document.querySelector(
                            '#commanModel .modal-content [name="parent_id"]');
                        return {
                            visible: !!sel.offsetParent,
                            hidden: getComputedStyle(sel).display === 'none',
                            blocked: Array.prototype.filter.call(sel.options, (o) => o.disabled)
                                .map((o) => Number(o.value)),
                        };
                    });

                    r.check(`${leg.id} · the NATIVE select is what the merchant operates, and it blocks the refused options`,
                        native.visible && !native.hidden
                        && JSON.stringify(native.blocked) === JSON.stringify([ROOT, CHILD, GRANDCHILD]),
                        `select2 absent; native select visible=${native.visible} hidden=${native.hidden} `
                        + `blocked=${JSON.stringify(native.blocked)}`,
                        `native select, blocked=${JSON.stringify(native.blocked)}`);

                    /* And a disabled option cannot be chosen -- the browser's own behaviour,
                       driven rather than trusted. */
                    const chosen = await page.evaluate((id) => {
                        const sel = document.querySelector(
                            '#commanModel .modal-content [name="parent_id"]');
                        const before = sel.value;
                        const opt = Array.prototype.find.call(sel.options, (o) => Number(o.value) === id);
                        opt.selected = true;          // the keyboard/mouse path cannot do this at all
                        const forced = sel.value;
                        sel.value = before;
                        return { before: before, forced: forced, disabled: opt.disabled };
                    }, GRANDCHILD);

                    r.check(`${leg.id} · the grandchild option is marked unselectable`,
                        chosen.disabled === true,
                        `the grandchild option's disabled flag is ${chosen.disabled}`,
                        `disabled=true (value stays reachable only by script: ${chosen.forced})`);
                }

                /* The help sentence is the copy half, and it must be in the leg's language. */
                const help = await page.evaluate(() => {
                    const p = document.querySelector('#commanModel .modal-content [data-ss-field-help="parent_id"]');
                    return p ? (p.textContent || '').trim() : null;
                });

                r.check(`${leg.id} · the parent help states the rule in ${leg.lang}`,
                    help !== null && (leg.lang === 'ar') === /[؀-ۿ]/.test(help),
                    help === null ? 'no help element' : `help=${JSON.stringify(help.slice(0, 60))}`,
                    help ? JSON.stringify(help.slice(0, 54)) : '');
            }

            // =====================================================================================
            //  GAP-525 -- the spend guard, typed into both real forms
            // =====================================================================================
            for (const form of [
                { which: 'create', index: '/coupon', match: '/coupon/create', expect: 'coupon.store' },
                { which: 'edit', index: '/coupon', match: '/coupon/1/edit', expect: 'coupon.update' },
            ]) {
                const ready = await H.openModal(page, BASE, {
                    index: form.index,
                    indexIdentity: '.ss-dt-card-body',
                    match: form.match,
                    identity: '[data-ss-coupon-spend-rule]',
                    label: `${leg.id} · coupon ${form.which}`,
                }, r.check);

                if (!ready) { continue; }

                const contract = await page.evaluate(() => JSON.parse(document.querySelector(
                    '#commanModel .modal-content [data-ss-coupon-spend-rule]')
                    .getAttribute('data-ss-coupon-spend-rule')));

                /*
                 * THE FOUR BOOLEANS ARE THE OWNER'S RULINGS IN THE ONLY FORM THE BROWSER READS.
                 * `minimumIsExclusive` and `maximumIsRequired` were both `true` until `J180` and
                 * `J181`; `zeroMaximumIsRefused` is new with `J181`; `maximumIsExclusive` is the
                 * boundary the owner did NOT rule on and is still `true`.
                 */
                r.check(`${leg.id} · coupon ${form.which} · the contract carries the server's boundaries`,
                    contract.exemptType === 'percentage'
                    && contract.minimumIsExclusive === false && contract.maximumIsRequired === false
                    && contract.maximumIsExclusive === true && contract.zeroMaximumIsRefused === true,
                    JSON.stringify(contract),
                    `exempt=${contract.exemptType} minExclusive=${contract.minimumIsExclusive} `
                    + `maxRequired=${contract.maximumIsRequired} maxExclusive=${contract.maximumIsExclusive} `
                    + `zeroMaxRefused=${contract.zeroMaximumIsRefused}`);

                r.check(`${leg.id} · coupon ${form.which} · the refusal wording is in ${leg.lang}`,
                    (leg.lang === 'ar') === /[؀-ۿ]/.test(contract.minimumMessage),
                    `minimumMessage=${JSON.stringify(contract.minimumMessage.slice(0, 60))}`,
                    JSON.stringify(contract.minimumMessage.slice(0, 50)));

                for (const row of SPEND_ROWS) {
                    posts = [];

                    /* The dialog should survive an aborted submit. If it ever does not, re-open it
                       rather than evaluating against `null` and reporting a crash as a finding. */
                    if ((await page.$('#commanModel .modal-content [data-ss-coupon-spend-rule]')) === null) {
                        const reopened = await H.openModal(page, BASE, {
                            index: form.index,
                            indexIdentity: '.ss-dt-card-body',
                            match: form.match,
                            identity: '[data-ss-coupon-spend-rule]',
                            label: `${leg.id} · coupon ${form.which} · re-opened for ${row.label}`,
                        }, r.check);
                        if (!reopened) { continue; }
                    }

                    await page.evaluate((v) => {
                        const q = (n) => document.querySelector(
                            '#commanModel .modal-content [name="' + n + '"]');
                        q('coupon_type').value = 'flat';
                        q('minimum_spend').value = v.min;
                        q('maximum_spend').value = v.max;
                        q('discount_amount').value = v.discount;
                        /* The non-spend fields the server's own validators need, so a row that
                           SHOULD leave the browser is not held back by `required` instead and
                           scored as the guard working. */
                        const name = q('coupon_name'); if (name) name.value = 'Live probe ' + Date.now();
                        const code = q('coupon_code'); if (code) code.value = 'L' + Date.now();
                        const limit = q('coupon_limit'); if (limit) limit.value = '10';
                        const exp = q('coupon_expiry_date'); if (exp) exp.value = '2030-01-01';
                        /* `min`/`max` of 1..100 is the PERCENTAGE constraint and would make the
                           browser's own validity check refuse a flat discount over 100 -- not this
                           guard's doing, and it would be scored as it. */
                        const d = q('discount_amount'); d.removeAttribute('min'); d.removeAttribute('max');
                    }, row);

                    await page.click('#commanModel .modal-content input[type="submit"]');
                    await page.waitForTimeout(450);

                    const got = posts.length > 0;

                    /*
                     * `#loader.loader-wrapper` IS AN ARTEFACT OF ABORTING THE NAVIGATION, not a
                     * product state: `custom.js` shows it when a submit starts and the real
                     * response hides it, so an aborted POST leaves it up for ever and it
                     * `intercepts pointer events` for every later click -- measured, the run died
                     * on the row after the first ALLOWED one. Cleared, and only ever after a
                     * verdict has already been read, so it cannot affect one.
                     */
                    await page.evaluate(() => {
                        const l = document.getElementById('loader');
                        if (l) { l.style.display = 'none'; }
                    });

                    r.check(`${leg.id} · coupon ${form.which} · ${row.label} · the browser ${row.blocked ? 'BLOCKS' : 'allows'} it`,
                        got === !row.blocked,
                        row.blocked
                            ? `the submission left the browser (${JSON.stringify(posts)}) although the server refuses it`
                            : 'the browser blocked a submission the server accepts',
                        row.blocked ? 'blocked' : 'posted ' + JSON.stringify(posts));

                    if (row.blocked) {
                        const refusal = await page.evaluate(() => {
                            const box = document.querySelector('#commanModel .modal-content .ss-spend-refusal');
                            const bad = document.querySelector('#commanModel .modal-content [aria-invalid="true"]');
                            return {
                                text: box ? (box.textContent || '').trim() : null,
                                role: box ? box.getAttribute('role') : null,
                                invalid: bad ? bad.getAttribute('name') : null,
                            };
                        });

                        r.check(`${leg.id} · coupon ${form.which} · ${row.label} · it says why, out loud`,
                            refusal.text !== null && refusal.role === 'alert',
                            `box=${JSON.stringify(refusal)}`,
                            `role=${refusal.role} invalid=${refusal.invalid}`);

                        r.check(`${leg.id} · coupon ${form.which} · ${row.label} · the message is in ${leg.lang}`,
                            refusal.text !== null
                            && (leg.lang === 'ar') === /[؀-ۿ]/.test(refusal.text),
                            `text=${JSON.stringify((refusal.text || '').slice(0, 70))}`);

                        /* The PARAGRAPH, not the wrapper: the text's own computed colour against
                           the composited ancestor chain is what a reader faces. */
                        const c = await page.evaluate(H.CONTRAST_PROBE,
                            '#commanModel .modal-content .ss-spend-refusal .ss-alert__body');

                        r.check(`${leg.id} · coupon ${form.which} · ${row.label} · the refusal is readable (AA 4.5:1)`,
                            !c.missing && c.ratio >= 4.5,
                            c.missing ? 'the refusal block vanished before it could be measured'
                                : `${c.ratio}:1 on ${c.bg}`,
                            `${c.ratio}:1 on ${c.bg}`);
                    }
                }

                /* PERCENTAGE IS EXEMPT, and it has to be checked or a guard that blocked everything
                   would pass every blocked row above. */
                posts = [];
                await page.evaluate(() => {
                    const q = (n) => document.querySelector('#commanModel .modal-content [name="' + n + '"]');
                    q('coupon_type').value = 'percentage';
                    q('minimum_spend').value = '10';
                    q('maximum_spend').value = '3';
                    const d = q('discount_amount');
                    d.removeAttribute('min'); d.removeAttribute('max'); d.value = '50';
                });
                await page.click('#commanModel .modal-content input[type="submit"]');
                await page.waitForTimeout(450);
                await page.evaluate(() => {
                    const l = document.getElementById('loader');
                    if (l) { l.style.display = 'none'; }
                });

                r.check(`${leg.id} · coupon ${form.which} · percentage is exempt from the spend rule`,
                    posts.length > 0,
                    'the guard blocked a percentage coupon, which the server exempts',
                    'posted ' + JSON.stringify(posts));
            }

            await context.close();
        }
    } finally {
        await browser.close();
    }

    console.log('\ncases: ' + r.cases + '   failures: ' + r.failures.length);
    for (const f of r.failures) { console.log('  - ' + f); }
    process.exit(r.failures.length ? 2 : 0);
})().catch((e) => { console.error('HARNESS FAILED', e && e.stack ? e.stack : e); process.exit(1); });
