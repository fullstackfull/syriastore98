{{--
    THE STOREFRONT FOOTER SLOT THE MODULE VIEWS INCLUDE, AND IT RENDERS NOTHING ON PURPOSE.
    =============================================================================================

    WHAT WAS BROKEN. Five views include `front_end.sections.partision.footer_section` at the
    tail of their content section, outside every conditional, and no file of that name existed
    anywhere in this repository -- no view root had a `front_end/sections/partision/` directory,
    and a bare (non-namespaced) include cannot reach a module's own `loadViewsFrom(..., 'ns')`
    path. So each of those views threw
    `InvalidArgumentException: View [front_end.sections.partision.footer_section] not found`,
    i.e. HTTP 500. Measured 2026-12-04; the three module views are reached by five handlers, and
    FOUR OF THE FIVE RUN AFTER MONEY HAS MOVED:

      Workdo\Donation\...\CustomerDonationController::StoreDonationPayment()  -> donation::theme.payment_success
      Workdo\Donation\...\CustomerDonationController::showSuccessPage()       -> donation::theme.payment_success
      Workdo\LotteryPrizes\...\LotteryPrizesController::StoreLotteryPayment() -> lottery-prizes::theme.payment_success
      Workdo\LotteryPrizes\...\LotteryPrizesController::showSuccessPage()     -> lottery-prizes::theme.payment_success
      Workdo\LotteryPrizes\...\LotteryPrizesController::lottery_product()     -> lottery-prizes::theme.lottery_product_detail

    plus two first-party views that include it and that nothing currently renders:
    `front_end/pages/auction_order_detail.blade.php` and `front_end/sections/order_detail.blade.php`.

    `git log --all --diff-filter=D` finds no history for this path: the view was never in this
    repository and arrived missing at vendor import. It is therefore repaired FIRST-PARTY -- by
    adding this file, not by editing anything under `packages/workdo/`.

    WHY IT IS EMPTY RATHER THAN A FOOTER. All five including views extend `front_end.layouts.app`
    -- verified in each file -- and every copy of that layout (the `resources/views` fallback and
    all three themes) already includes `front_end.partison.footer` after yielding its content.

    THE DIRECTIVE FORM IS NOT WRITTEN OUT ANYWHERE IN THIS COMMENT, deliberately. A file whose
    only content is a comment quoting the very directive it satisfies is the self-satisfying shape
    this repository has been bitten by five times, and it also strips to nothing, which the shared
    comment-stripper rightly refuses to return.
    Rendering a footer here would put a SECOND one inside the content area of a page that already
    has one. The honest repair is the slot the views ask for, carrying nothing.

    WHY NOT A RICHER PARTIAL. What the vendor intended here cannot be recovered from this
    repository, and inventing storefront content would be inventing scope. An empty slot takes
    these pages from HTTP 500 to working pages, which is unambiguously the minimal correct repair;
    whether a module-specific footer block should exist is a product question, and it is recorded
    as one rather than answered here.

    PINNED BY `Tests\Unit\Ui\StorefrontIncludedViewsResolveTest`, which parses the `@include`
    GRAPH rather than the view a controller returns -- the blind spot that let this ship. The
    pre-existing instrument tests `view()->exists()` on the name the handler returns; all five of
    these views EXIST and only what they include did not.
--}}
