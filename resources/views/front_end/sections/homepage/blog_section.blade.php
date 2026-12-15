{{--
    A HOMEPAGE SECTION SLOT `lottery_product_detail` INCLUDES, AND IT RENDERS NOTHING ON PURPOSE.
    =============================================================================================

    `packages/workdo/LotteryPrizes/src/resources/views/theme/lottery_product_detail.blade.php`
    includes `front_end.sections.homepage.product_category_section`, `...review_section` and
    `...blog_section` on consecutive lines at the tail of its `@section('content')`, and no file
    of any of those names existed in any view root. A bare include cannot reach a module's own
    namespace, so the lottery product page -- `LotteryPrizesController::lottery_product()` -- was
    an uncaught `InvalidArgumentException`, HTTP 500, before a shopper could buy a ticket.

    THE NAMES ARE THE VENDOR'S HOMEPAGE SECTIONS, which this storefront builds from the theme
    customiser instead: a real homepage section here would need the customiser's own data, which
    this view is not given, and guessing at it would be inventing scope. See the companion note in
    `front_end/sections/partision/footer_section.blade.php` for the full account of the class --
    deliberately written once rather than four times.

    PINNED BY `Tests\Unit\Ui\StorefrontIncludedViewsResolveTest`.
--}}
