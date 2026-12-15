#!/usr/bin/env python3
"""
P4-F040 -- is `OrderStatusToastTellsTheTruthTest` load-bearing, in the fix AND in the refutation?

Four of seven cases were red against unmodified source. Three PASSED, and those three are the
refutation: the offered-and-always-refused "Cancel Order" controls the finding names were already
gone, closed by P4-F033. A refutation that rests on a green test is only worth what the test would
catch, so M4 and M5 attack the refutation itself.

  M1  the success toast put back into `complete:`. The original defect.
  M2  the toast deleted instead of moved. Passes M1's case and leaves the merchant with no answer.
  M3  the translator wrapper removed.
  M4  the menu's cancel row widened back to the hand-written list the finding describes
      (`0, 4, 5, 7, 8`) -- but LEFT inside the `permits()` intersection, so this is the honest
      question: does the intersection still refuse it? Expected CAUGHT by nothing, i.e. SURVIVED,
      because the machine is the gate. That is the refutation's whole mechanism, and the mutation
      exists to show it holds rather than to be caught.
  M5  the `permits()` call removed from the loop, with the widened row. This is the only way the
      finding comes back, and it must be CAUGHT.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/order/view.blade.php'
TEST = 'tests/Feature/Merchant/OrderStatusToastTellsTheTruthTest.php'

TOAST = "                        show_toastr('{{ __('Success') }}', '{{ __('Order status changed.') }}', 'success');"

WIDE = "            $ssCancel    => [$ssFsm::PENDING, $ssFsm::STATE_CONFIRMED, $ssFsm::STATE_PICKED_UP, $ssFsm::STATE_PARTIALLY_PAID, $ssFsm::STATE_PRE_ORDER],"

MUTATIONS = [
    Mutation(
        name='M1 the success toast back in the complete callback -- the original defect',
        path=VIEW,
        old=TOAST + """
                    }
                },
                error: function(xhr, status, error) {
                    $('#loader').fadeOut();
                    show_toastr('{{ __('Error') }}', error, 'error');
                },
                complete: function() {
                    $('#loader').fadeOut();
                }""",
        new="""                    }
                },
                error: function(xhr, status, error) {
                    $('#loader').fadeOut();
                    show_toastr('{{ __('Error') }}', error, 'error');
                },
                complete: function() {
                    $('#loader').fadeOut();
                   show_toastr('{{ __('Success') }}', '{{ __('Order status changed.') }}', 'success');
                }""",
        test_file=TEST,
        filter='test_a_refused_status_change_is_not_also_announced_as_a_success',
    ),
    Mutation(
        name='M2 the toast deleted rather than moved',
        path=VIEW,
        old=TOAST,
        new='',
        test_file=TEST,
        filter='test_a_real_status_change_is_still_announced',
    ),
    Mutation(
        name='M3 the translator wrapper removed from the toast',
        path=VIEW,
        old=TOAST,
        new="                        show_toastr('{{ __('Success') }}', 'Order status changed.', 'success');",
        test_file=TEST,
        filter='test_the_toast_string_goes_through_the_translator',
    ),
    Mutation(
        name="M4 the screen's cancel row widened INSIDE the permits() intersection (EXPECTED TO SURVIVE)",
        path=VIEW,
        old=WIDE,
        new=WIDE.replace('$ssFsm::PENDING, ', '$ssFsm::PENDING, $ssFsm::STATE_SHIPPED, '),
        test_file=TEST,
        filter='test_the_cancel_control_is_not_offered_where_the_writer_refuses_it',
    ),
    Mutation(
        name='M5 the permits() gate removed from the menu loop',
        path=VIEW,
        old="""            if (! $ssFsm::permits($ssRawStatus, $ssWord)) {
                continue;
            }""",
        new="""            if (false) {
                continue;
            }""",
        test_file=TEST,
        filter='test_the_cancel_control_is_not_offered_where_the_writer_refuses_it',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
