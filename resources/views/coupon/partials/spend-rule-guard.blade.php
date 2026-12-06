{{--
    GAP-525 — THE COUPON SPEND GUARD, ONCE, FOR BOTH FORMS.
    =============================================================================================

    `coupon/create.blade.php` and `coupon/edit.blade.php` each carried their own copy of a submit
    guard, and both copies disagreed with the server they were guarding:

        if (couponType !== 'percentage' && discountAmount > minimumSpend) { … }

    against `CouponController`'s `$discountAmount >= $minimumSpend` / `$maxSpend <= $discountAmount`.
    So a discount EQUAL to the minimum spend left the browser and was refused; the maximum spend was
    not checked at all; and a BLANK maximum spend — which the server then refused, because
    `ConvertEmptyStringsToNull` makes it `null` and `null <= $discount` is TRUE in PHP 8 — looked
    like a perfectly ordinary thing to leave empty.

    **TWO OF THOSE THREE BOUNDARIES WERE RULED ON BY THE OWNER ON 2026-12-03** and the server moved:
    `J180` allows a discount EQUAL to the minimum spend, and `J181` makes a blank maximum mean NO
    maximum while refusing a maximum of **zero**, which may never be read as unlimited. This guard
    did not have to be rewritten to follow, because it applies the contract rather than remembering
    the rule — which is the whole reason the contract exists. What it gained is the zero-maximum
    arm, and the two booleans it reads now arrive `false`.

    Losing that argument costs the merchant the whole form: the refusal is
    `redirect()->back()->with('error', …)` with no `withInput()`, and
    `Tests\Feature\Merchant\ModalFormRefusalFeedbackTest` section 3 pins that this AJAX-modal path
    cannot carry the typed input back even if it were flashed.

    ---------------------------------------------------------------------------------------------
    **THE RULE IS NOT SPELLED HERE.** `App\Support\Commerce\CouponSpendRule::clientContract()` is
    rendered into `data-ss-coupon-spend-rule` and this script applies it. The exempt type and both
    messages therefore come from the same class the controller refuses with, and cannot name a type
    or a reason the server does not. The comparison OPERATORS are the one thing that still exists
    twice — PHP there, JavaScript here — because CI installs no Node, so nothing in the PHP suite
    can execute this file. That residual is measured in a real browser instead, by two tools:

      - `docs/development/phase-2/tools/check-coupon-spend-guard-offline.cjs` needs nothing but the
        repository. It reads this `<script>` out of this file, asks PHP for the real contract and
        for `CouponSpendRule::refusal()`'s answer to every row, and compares the two in Chromium.
        **It found a real disagreement on its first run** -- see the submit handler's own note.
      - `check-client-server-agreement-live.cjs` is the better instrument and needs an environment:
        a running application, a merchant login and a seeded fixture. It drives the real forms in
        the real modal and also measures the refusal's contrast and its announcement.

    A third name, `check-coupon-spend-guard-live.cjs`, was cited in four places as the file that
    measured this, and **no such file has ever existed** -- the live check lives inside the
    agreement tool above. A citation to a tool that is not there reads as evidence and is not; all
    four were corrected on 2026-12-03, which is why the offline tool was written.

    **THE SERVER'S RULE WAS NEVER RELAXED TO MEET THIS GUARD.** Whether a discount equal to the
    minimum spend should be allowed, and whether a maximum spend should be mandatory, are business
    rules and therefore the owner's — raised as `J180` and `J181`, and ruled on 2026-12-03. This
    file only stops the browser claiming the rule is something else.

    ---------------------------------------------------------------------------------------------
    THREE THINGS THIS SCRIPT DOES THAT THE TWO COPIES DID NOT:

      1. **IT BINDS TO ITS OWN FORM.** `$('form').on('submit', …)` bound to EVERY form in the
         document — the host page's included, since this fragment is injected into an open modal.
         Scoped to the form this element sits in.
      2. **IT BINDS ONCE.** Re-opening the modal re-injects the fragment and re-ran the binding, so
         a form could end up with several handlers.
      3. **IT SAYS IT OUT LOUD AND MOVES TO THE PROBLEM.** `role="alert"` so the refusal is
         announced rather than only drawn, `aria-invalid` on the field at fault, and focus moved to
         it. A `preventDefault()` with a silent message above the fold is a dead end for anyone not
         looking at that part of the screen.

    `alert alert-danger` is kept rather than the design system's `ss-errorsummary`: these two forms
    are Bootstrap throughout, and a DS component dropped into the host's modal resolves its DARK
    tokens against the dialog's permanently WHITE `.modal-content` — the trap
    `category/edit.blade.php`'s docblock records at 2.18:1. The live check measures this block's
    contrast in all four combinations instead of assuming either way.
--}}
<div data-ss-coupon-spend-rule="{{ json_encode(\App\Support\Commerce\CouponSpendRule::clientContract()) }}"
     hidden></div>
<script>
    (function () {
        'use strict';

        var holder = document.querySelector('[data-ss-coupon-spend-rule]:not([data-ss-bound])');
        if (!holder) { return; }

        var form = holder.closest('form');
        if (!form || form.getAttribute('data-ss-spend-guard') === 'on') { return; }

        var rule;
        try {
            rule = JSON.parse(holder.getAttribute('data-ss-coupon-spend-rule'));
        } catch (e) {
            /* No silent degradation to "allow everything": without the rule this guard cannot
               speak for the server, and saying so is more use than passing quietly. */
            if (window.console) { console.error('coupon spend rule did not parse', e); }
            return;
        }

        holder.setAttribute('data-ss-bound', 'on');
        form.setAttribute('data-ss-spend-guard', 'on');

        var field = function (name) { return form.querySelector('[name="' + name + '"]'); };
        var blank = function (el) { return !el || String(el.value).trim() === ''; };
        var num = function (el) { return parseFloat(String(el.value).trim()); };

        var clear = function () {
            Array.prototype.forEach.call(form.querySelectorAll('.ss-spend-refusal'), function (n) {
                n.parentNode.removeChild(n);
            });
            Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid="true"]'), function (n) {
                n.removeAttribute('aria-invalid');
            });
        };

        var refuse = function (message, culprit) {
            /*
             * THE DESIGN SYSTEM'S ALERT, LIGHT-SCOPED, AND BOTH HALVES ARE MEASURED RATHER THAN
             * PREFERRED. The two old guards built `class="alert alert-danger error-message"`, which
             * is the HOST theme's alert, and the live check measured its text at **2.66:1 on
             * rgb(255, 216, 226)** -- below the 4.5:1 this work is accepted on -- in all four
             * leg combinations, light and dark alike, on both forms. So the refusal a merchant was
             * sent to read was the least readable thing on the dialog.
             *
             * `data-ss-theme="light"` is not a preference either: it NAMES the surface. The host's
             * Bootstrap modal keeps a WHITE `.modal-content` even in dark mode (measured
             * `rgb(255, 255, 255)` with `data-ss-theme="dark"` on <html>), so without it the DS
             * would resolve its DARK danger tokens against white -- the same trap
             * `category/edit.blade.php`'s docblock records at 2.18:1.
             */
            var box = document.createElement('div');
            box.className = 'ss-scope ss-alert ss-alert--danger ss-spend-refusal';
            box.setAttribute('data-ss-theme', 'light');
            box.setAttribute('role', 'alert');

            var body = document.createElement('p');
            body.className = 'ss-alert__body';
            body.textContent = message;
            box.appendChild(body);

            form.insertBefore(box, form.firstChild);

            if (culprit) {
                culprit.setAttribute('aria-invalid', 'true');

                /*
                 * `MKT-002` -- OPEN THE DISCLOSURE BEFORE MOVING FOCUS INTO IT, AND THE REASON IS A
                 * DEFECT THIS WOULD OTHERWISE HAVE SHIPPED. Both forms now collapse the two spend
                 * fields and the per-customer cap behind the `ss.advanced-fields` component, and
                 * `minimum_spend` and `maximum_spend` are TWO OF THE THREE fields it names. A
                 * control inside a CLOSED <details> cannot take focus -- the `catch` below swallows
                 * it, by design, so there is no error anywhere -- and the merchant would have been
                 * shown a refusal about a maximum spend with no maximum spend on the screen.
                 *
                 * `details.open = true` RATHER THAN A CLASS OR A SCROLL: it is the element's own
                 * state, so `<summary>` reports "expanded" to the accessibility tree without this
                 * script touching ARIA, and a merchant who then closes the section closes it for
                 * real. Walking ANCESTORS, not a known id, because the guard does not know which
                 * section a field will live in tomorrow.                 *
                 * THE COMPONENT'S NAME IS WRITTEN WITHOUT ITS ANGLE BRACKETS ON PURPOSE, and the
                 * first draft of this comment was a 500. A Blade COMPONENT TAG compiles wherever it
                 * appears -- inside a JavaScript block comment inside `<script>` included -- so
                 * naming the component in its tag form opened a real component in the middle of
                 * this function and the compiled file ended mid-`if`: *"unexpected end of file,
                 * expecting elseif or else or endif"*, reported against THIS partial, which carries
                 * no Blade directive of any kind. CLAUDE.md records four forms of this trap; this
                 * is a fifth, and the only tell is that the error names a file whose directives you
                 * cannot find. `MarketingProgressiveDisclosureTest` now compiles every view this
                 * slice touched, which is the cheap guard for the whole class.
                 */
                for (var box = culprit.closest('details'); box; box = box.parentElement && box.parentElement.closest('details')) {
                    box.open = true;
                }

                try { culprit.focus(); } catch (e) { /* a hidden field cannot take focus */ }
            }
        };

        form.addEventListener('submit', function (event) {
            clear();

            var type = field('coupon_type');
            var minimum = field('minimum_spend');
            var maximum = field('maximum_spend');
            var discount = field('discount_amount');

            /*
             * THE ZERO-CEILING REFUSAL COMES FIRST, ABOVE THE EXEMPT TYPE AND ABOVE THE BLANK
             * MINIMUM, BECAUSE THAT IS WHERE THE SERVER PUTS IT -- and because of WHY the server
             * puts it there. `J181` says a stored zero may never be read as unlimited, so the
             * ruling is worth very little if a door can still CREATE such a row: both of the gates
             * below return `null` from `CouponSpendRule::refusal()` without looking at the maximum
             * at all, so a `percentage` coupon, or any coupon with no minimum spend, would have
             * saved a fresh ambiguous row the day after the ruling. The refusal was hoisted in
             * `CouponSpendRule::refusal()` for that reason and is hoisted here for the same one.
             *
             * **THIS ORDERING WAS WRONG IN THIS FILE AND RIGHT IN THE PHP FOR ABOUT AN HOUR, AND
             * NO PHP TEST COULD SEE IT.** `CouponSpendGuardAgreesWithTheServerTest` drives the
             * SERVER for every row of the truth table and reads the contract's booleans, which is
             * why it stayed green: the contract was correct and the server was correct, and only
             * the order of three `return`s in this script disagreed. It was found on the first run
             * of `check-coupon-spend-guard-offline.cjs`, which executes this script in Chromium and
             * compares each answer with `CouponSpendRule::refusal()`'s -- the two rows
             * `minimum BLANK and maximum ZERO` and `percentage, NOT exempt from the zero maximum`.
             * That is the residual the two `.cjs` tools exist for, arriving on the day the rule
             * moved, so do not reorder these returns without re-running one of them.
             */
            if (!blank(maximum) && rule.zeroMaximumIsRefused && !(num(maximum) > 0)) {
                event.preventDefault();
                refuse(rule.zeroMaximumMessage, maximum);
                return;
            }

            if (type && type.value === rule.exemptType) { return; }

            /* The server's own gate: `isset($request->minimum_spend)`, which is false for a blank
               field because `ConvertEmptyStringsToNull` makes it null. No minimum spend, no rule
               -- beyond the one above, which every coupon type is subject to. */
            if (blank(minimum)) { return; }

            /* A blank discount is the `required` validator's business, not this guard's — measured:
               the server reaches `discount_amount is required`, never the spend refusal. Firing
               here would put a second, wrong message above a field the browser is already
               complaining about. */
            if (blank(discount)) { return; }

            var d = num(discount);
            var min = num(minimum);

            /*
             * NON-NUMERIC TEXT IS REFUSED, BECAUSE THE SERVER REFUSES IT.
             *
             * The comparisons on the server are LOOSE, so `'abc' > '10'` is a STRING comparison and
             * is TRUE -- the minimum-spend refusal. Both fields are `Form::number()`, so a browser
             * normally hands back `''` for unparseable input and `blank()` above has already
             * returned; this arm exists so that the one browser that does not cannot make the guard
             * disagree with the server in the permissive direction.
             */
            if (isNaN(d) || isNaN(min)) {
                event.preventDefault();
                refuse(rule.minimumMessage, discount);
                return;
            }

            /* `minimumIsExclusive`: owner ruling `J180` made it FALSE, so a discount equal to the
               minimum spend is allowed and only one that EXCEEDS it is refused. Written as the two
               conditions the contract states rather than as `!(d < min)`, which cannot express
               "equal is allowed". */
            if (d > min || (rule.minimumIsExclusive && d === min)) {
                event.preventDefault();
                refuse(rule.minimumMessage, discount);
                return;
            }

            /* `maximumIsRequired`: owner ruling `J181` made it FALSE -- a blank maximum spend means
               NO maximum, so there is nothing further to compare and the submit proceeds. */
            if (blank(maximum)) {
                if (rule.maximumIsRequired) {
                    event.preventDefault();
                    refuse(rule.maximumMessage, maximum);
                }

                return;
            }

            /* Reached only with a maximum that IS a ceiling: non-blank and above zero, because
               the hoisted arm has already refused everything else. One statement of that rule, in
               the place the server states it, rather than a second copy here. */
            var max = num(maximum);

            if (max < d || (rule.maximumIsExclusive && max === d)) {
                event.preventDefault();
                refuse(rule.maximumMessage, discount);
            }
        });
    })();
</script>
