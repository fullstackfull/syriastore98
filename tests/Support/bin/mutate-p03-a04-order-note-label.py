#!/usr/bin/env python3
"""
`P03-A-04` -- is the order-note label association load-bearing in BOTH of its halves?

THE FINDING. `tests/Support/bin/check-storefront-keyboard-live.cjs` reported the checkout
order-note `<textarea>` with an EMPTY accessible name on every checkout page -- 12 findings, 3
themes x 2 locales x 2 appearances -- and axe did NOT report it at all, because axe's `label` rule
accepts a `placeholder` as a weak accessible name and this control carries
`placeholder="{{ __('Description') }}"`. So two instruments disagreed about one control and the
STRICTER one was describing the shopper's experience: a screen reader announced the word
"Description" and nothing about the order.

THE FIX IS TWO ATTRIBUTES IN TWO ELEMENTS, and either alone does nothing:

  M1  the `id` removed from the `<textarea>`  -- the label then points at no element.
  M2  the `for` removed from the `<label>`    -- the textarea then has no label pointing at it.

Both are expected to be CAUGHT by
`StorefrontAccessibleNamesTest::test_each_named_field_carries_an_id_a_label_points_at`
(data set "order note textarea, checkout"). A survivor means the corresponding half has no guard
and the next tidy-up can remove it unnoticed -- which is exactly how checkout's OTHER label came
to point at `create-account`, an id that exists nowhere in the repository.

  M3  the `for` re-pointed at a DIFFERENT real id in the same view -- the association is broken
      while every attribute is still present and every id still resolves, which is the shape that
      survived in checkout's OTHER label for an unknown length of time.

M3 WAS FILED AS A DECLARED SURVIVOR AND THE HARNESS REFUSED THAT, WHICH IS THE POINT OF THE
DECLARATION BEING CHECKED IN BOTH DIRECTIONS. The argument was that a per-control census cannot
see a `for` that resolves to the wrong element, and that the whole-view census
`test_every_static_label_for_resolves_to_an_id_in_the_same_view` is what catches that shape. The
argument was wrong: this census asserts a label whose `for` begins `order-notes` EXISTS, so
re-pointing it removes the label the assertion is looking for and the case reddens. The flag is
corrected rather than the reasoning being left in place -- CLAUDE.md's rule is that a declared
survivor which turns out to be caught means the equivalence argument no longer holds.

Blade is CLAUDE.md's third cache: the harness restores mtime and runs `view:clear`.

    python3 tests/Support/bin/mutate-p03-a04-order-note-label.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/front_end/pages/checkout.blade.php'
TEST = 'tests/Unit/Ui/StorefrontAccessibleNamesTest.php'
FILTER = 'test_each_named_field_carries_an_id_a_label_points_at'

MUTATIONS = [
    Mutation(
        name='M1 the id removed from the order-note textarea',
        path=VIEW,
        old='<textarea id="order-notes" class="form-input" name="payment_comment"',
        new='<textarea class="form-input" name="payment_comment"',
        test_file=TEST,
        filter=FILTER,
    ),
    Mutation(
        name='M2 the for removed from the order-note label',
        path=VIEW,
        old='<label for="order-notes" class="block mb-2 font-medium md:text-base text-sm">',
        new='<label class="block mb-2 font-medium md:text-base text-sm">',
        test_file=TEST,
        filter=FILTER,
    ),
    Mutation(
        name='M3 the for re-pointed at another real id in the same view',
        path=VIEW,
        old='<label for="order-notes" class="block mb-2 font-medium md:text-base text-sm">',
        new='<label for="payment-receipt" class="block mb-2 font-medium md:text-base text-sm">',
        test_file=TEST,
        filter=FILTER,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
