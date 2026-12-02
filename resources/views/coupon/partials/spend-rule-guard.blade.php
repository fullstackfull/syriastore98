{{--
    GAP-525 — THE COUPON SPEND GUARD, ONCE, FOR BOTH FORMS.
    =============================================================================================

    `coupon/create.blade.php` and `coupon/edit.blade.php` each carried their own copy of a submit
    guard, and both copies disagreed with the server they were guarding:

        if (couponType !== 'percentage' && discountAmount > minimumSpend) { … }

    against `CouponController`'s `$discountAmount >= $minimumSpend` / `$maxSpend <= $discountAmount`.
    So a discount EQUAL to the minimum spend left the browser and was refused; the maximum spend was
    not checked at all; and a BLANK maximum spend — which the server refuses, because
    `ConvertEmptyStringsToNull` makes it `null` and `null <= $discount` is TRUE in PHP 8 — looked
    like a perfectly ordinary thing to leave empty.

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
    can execute this file. That residual is measured in a real browser instead:
    `docs/development/phase-2/tools/check-coupon-spend-guard-live.cjs`.

    **THE SERVER'S RULE IS NOT RELAXED TO MEET THIS GUARD.** Whether a discount equal to the
    minimum spend should be allowed, and whether a maximum spend should be mandatory, are business
    rules and therefore the owner's — raised as `J180` and `J181`. This file only stops the browser
    claiming they are something else.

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
                try { culprit.focus(); } catch (e) { /* a hidden field cannot take focus */ }
            }
        };

        form.addEventListener('submit', function (event) {
            clear();

            var type = field('coupon_type');
            if (type && type.value === rule.exemptType) { return; }

            var minimum = field('minimum_spend');
            var maximum = field('maximum_spend');
            var discount = field('discount_amount');

            /* The server's own gate: `isset($request->minimum_spend)`, which is false for a blank
               field because `ConvertEmptyStringsToNull` makes it null. No minimum spend, no rule. */
            if (blank(minimum)) { return; }

            /* A blank discount is the `required` validator's business, not this guard's — measured:
               the server reaches `discount_amount is required`, never the spend refusal. Firing
               here would put a second, wrong message above a field the browser is already
               complaining about. */
            if (blank(discount)) { return; }

            var d = num(discount);
            var min = num(minimum);

            if (!(d < min) || (rule.minimumIsExclusive && d === min)) {
                event.preventDefault();
                refuse(rule.minimumMessage, discount);
                return;
            }

            /* `maximumIsRequired`: with a minimum set, the server compares `null <= $discount`,
               which is TRUE, so a blank maximum is a refusal and not an omission. */
            if (rule.maximumIsRequired && blank(maximum)) {
                event.preventDefault();
                refuse(rule.maximumMessage, maximum);
                return;
            }

            if (!blank(maximum) && !(d < num(maximum))) {
                event.preventDefault();
                refuse(rule.maximumMessage, discount);
            }
        });
    })();
</script>
