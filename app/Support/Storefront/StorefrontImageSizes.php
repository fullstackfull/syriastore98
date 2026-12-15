<?php

namespace App\Support\Storefront;

/**
 * THE `sizes` ATTRIBUTE OF EACH STOREFRONT IMAGE, AND THE MEASUREMENT IT COMES FROM.  GAP-274.
 * =================================================================================================
 *
 * `srcset` tells a browser what widths EXIST; `sizes` tells it how wide the box WILL BE, which it
 * has to know before layout in order to start the fetch from the preload scanner. Get `sizes`
 * wrong and the whole mechanism misfires in one of two ways: under-declare and the browser picks a
 * candidate narrower than the box and the picture is soft; over-declare and it picks a wider one
 * and the page is heavier than it was before any of this existed.
 *
 * So these are MEASURED, not estimated. Captured through the real storefront routes -- and for the
 * product list through the real `{slug}/product-filter` JSON that the page's own jQuery puts into
 * `.product_filter`, which is how the cards reach the DOM in production -- then read in Chromium
 * with the theme's runtime Tailwind JIT loaded, because CLAUDE.md §6 records that 270-294 rules are
 * injected at runtime and a box measured without them is a box no shopper sees. All three themes,
 * both directions; the figures below are identical in `ar` and `en`, which is itself worth knowing:
 * the storefront's RTL layout is a mirror, not a different grid.
 *
 *   element                         360   414   768  1024  1280  1536  1920   viewport width (CSS px)
 *   ------------------------------------------------------------------------
 *   product detail, main image      294   348   670   446   574   702   702
 *   product detail, thumbnail        87   105   155    99   131   163   163
 *   product card cover              328   382   358   355   288   352   352
 *
 * The non-monotonic columns are real and are the reason a single `vw` figure would be wrong: at
 * 1024 the product page becomes two columns (`lg:grid-cols-2`), so the image gets NARROWER than it
 * was at 768, and the card grid goes to three columns at `xl` (1280), so each card narrows there
 * too. The breakpoints below are Tailwind's own (`md` 768, `lg` 1024, `xl` 1280, `2xl` 1536), which
 * is what the measurement shows the layout changing at.
 *
 * Under the smallest breakpoint a `vw` figure is used rather than a pixel one, because the box is a
 * fraction of a viewport whose width is not known in advance. Each is rounded UP from the measured
 * fraction (main image 294/360 = 81.7% and 348/414 = 84.1% -> 85vw; card 328/360 = 91.1% and
 * 382/414 = 92.3% -> 92vw; thumbnail 87/360 = 24.2% and 105/414 = 25.4% -> 26vw), so the browser
 * is never told the box is smaller than it is.
 *
 * WHY A CONSTANT AND NOT A STRING IN EACH VIEW. The product card exists in FOUR copies -- the
 * `resources/views/components` fallback and one per theme -- and CLAUDE.md records that
 * `FileViewFinder::find()` memoises by view name, so under php-fpm whichever store a worker serves
 * FIRST fixes which copy every later store in that process renders. Four hand-written `sizes`
 * strings would drift, and the drift would only show on whichever copy happened to win.
 */
final class StorefrontImageSizes
{
    /** The product detail page's main gallery image. Its own LCP element. */
    public const PRODUCT_MAIN = '(min-width: 1536px) 702px, (min-width: 1280px) 574px, (min-width: 1024px) 446px, (min-width: 768px) 670px, 85vw';

    /** The product detail page's gallery thumbnails. */
    public const PRODUCT_THUMBNAIL = '(min-width: 1536px) 163px, (min-width: 1280px) 131px, (min-width: 1024px) 99px, (min-width: 768px) 155px, 26vw';

    /** The product card's cover image, on every listing and slider that renders `<x-product-card>`. */
    public const PRODUCT_CARD = '(min-width: 1536px) 352px, (min-width: 1280px) 288px, (min-width: 1024px) 355px, (min-width: 768px) 358px, 92vw';

    /*
     |---------------------------------------------------------------------------------------------
     | THE FIXED-WIDTH THUMBNAILS.   `P03-A-03` / `GAP-274` second half, 2026-12-13
     |---------------------------------------------------------------------------------------------
     |
     | DERIVED FROM THE DECLARED WIDTH, NOT MEASURED IN A BROWSER -- and that is a different claim
     | from the three above, which is why it is said here rather than left to be assumed.
     |
     | `StorefrontPictureSourceTest`'s docblock records why the remaining storefront images were
     | left alone: *"a `sizes` attribute is a claim about a box that has been measured ... an
     | invented one is worse than none"*. That reasoning is about a RESPONSIVE box, whose width is a
     | fraction of a viewport and really is unknowable without loading the page -- the three
     | constants above each carry four breakpoints and a `vw` tail for exactly that reason, and two
     | of their columns are NON-MONOTONIC, which no amount of reading the classes would have
     | predicted.
     |
     | These five boxes are not responsive. Each declares ONE Tailwind width that holds at every
     | breakpoint, so there is no second state to measure and the figure is read off the markup
     | with certainty rather than estimated:
     |
     |     cart-list / checkout-cart-list / wish_list / order_list_filter
     |         `h-20 w-20 ... border`                    -> 5rem box, 5rem - 2px of content
     |     cart-list-sidebar (the slide-out drawer)
     |         `w-20 h-24 ... border p-3`                -> 5rem - 1.5rem of padding = 3.5rem
     |     partials/complement-rail
     |         `h-16 w-16 ... border`                    -> 4rem box
     |
     | STATED IN `rem`, NOT PIXELS, deliberately. Tailwind's `w-20` IS `5rem`, so a rem figure is
     | the same expression the box is built from and cannot drift from it; a `80px` figure would be
     | right only while the root font-size is 16px, which is an assumption about every theme and
     | about any merchant stylesheet. Tailwind's preflight sets `box-sizing: border-box`, so the
     | padding and border come OUT of the declared width -- which is why the drawer's figure is
     | smaller than its `w-20` and not equal to it.
     |
     | ROUNDED UP where a border eats a pixel, never down: an under-declared box makes the browser
     | choose a candidate narrower than the space and the picture is soft, which is a visible defect
     | rather than a weight one.
     |
     | WHY THIS IS WORTH ANYTHING AT ALL, measured rather than argued: `ImageVariants::WIDTHS`
     | starts at 160, so every one of these boxes is served by the SMALLEST rung on every display
     | density -- against today's behaviour, which hands the browser the merchant's original upload,
     | whatever its dimensions, to paint an 80px square on every line of the basket. The variants
     | these read already exist: `ProductImageVariantObserver` generates them for
     | `products.cover_image_path` and `product_images.image_path`, which is exactly what a cart
     | line, a wishlist line, an order line and the complement rail each render. No new generation
     | point, and no new upload path.
     */

    /** A cart, checkout, wishlist or order line's product thumbnail: a `w-20` square. */
    public const LINE_THUMBNAIL = '5rem';

    /** The slide-out cart drawer's thumbnail: `w-20` less its `p-3`, so narrower than the others. */
    public const DRAWER_THUMBNAIL = '3.5rem';

    /** The complement rail's suggestion tile on the product page: a `w-16` square. */
    public const COMPLEMENT_THUMBNAIL = '4rem';

    /*
     |---------------------------------------------------------------------------------------------
     | THE CATEGORY ICONS, BRAND LOGOS AND REVIEWER AVATARS.   `P03-A-03`, 2026-12-13
     |---------------------------------------------------------------------------------------------
     |
     | Read off the markup for the same reason and with the same confidence as the three above: one
     | declared Tailwind width per box, holding at every breakpoint -- or, where the box has a `md:`
     | arm, TWO such widths and a breakpoint Tailwind documents and the three measured constants
     | above already use (`md` = 768px). A two-state fixed box is still not a viewport fraction.
     |
     |     greentic category icon      `md:w-14 md:h-14 h-10 w-10`          -> 3.5rem / 2.5rem
     |     techzonix category icon     `h-16 w-16 ... p-3`                  -> 4rem - 1.5rem = 2.5rem
     |     greentic brand logo         `md:h-20 md:w-20 h-12 w-12 mx-auto`  -> 5rem / 3rem
     |     greentic + stylique avatar  `w-12 h-12`                          -> 3rem
     |     techzonix avatar            `w-16 h-16`                          -> 4rem
     |
     | A BOUND WORTH STATING RATHER THAN LEAVING TO BE DISCOVERED: `ImageVariants::WIDTHS` starts at
     | **160**, so a 2.5rem box is served by a candidate about four times wider than it needs at 1x
     | and twice at 2x. That is still far less than it costs today -- the merchant's original upload,
     | whatever its dimensions -- so the wrap is a large improvement and not the right one. A
     | narrower rung would make it the right one, and that is a change to the LADDER, pinned by
     | `ImageVariantPathTest::test_the_ladder_is_the_measured_one_and_is_ascending` and shared with
     | every other surface, so it is not taken here on this slice's authority.
     |
     | NOT WRAPPED, for the same arithmetic taken one step further: stylique's header category icon
     | declares `width="18" height="18"` and nothing else, so the smallest rung is NINE times its
     | box. A `<source>` there would buy a browser nothing it does not already have, and `18px` is
     | recorded here only so the next reader does not have to measure it again.
     */

    /** greentic's home-page category icon: `w-10`, `w-14` from `md` up. */
    public const CATEGORY_ICON = '(min-width: 768px) 3.5rem, 2.5rem';

    /** techzonix's home-page category icon: a `w-16` circle whose `p-3` comes out of the box. */
    public const CATEGORY_ICON_INSET = '2.5rem';

    /** greentic's brand strip: `w-12`, `w-20` from `md` up. */
    public const BRAND_LOGO = '(min-width: 768px) 5rem, 3rem';

    /** A reviewer's avatar in greentic and stylique: a `w-12` circle. */
    public const REVIEWER_AVATAR = '3rem';

    /** A reviewer's avatar in techzonix: a `w-16` circle. */
    public const REVIEWER_AVATAR_LARGE = '4rem';

    /*
     |---------------------------------------------------------------------------------------------
     | THE VIEWPORT-FRACTION BOXES.   `GAP-274`'s last engineering half, 2026-12-15
     |---------------------------------------------------------------------------------------------
     |
     | MEASURED IN A BROWSER, AND THESE ARE THE ONES THAT HAD TO BE. Every box above is a declared
     | Tailwind width, in one state or two. These are `w-full` inside a grid whose COLUMN COUNT
     | changes at `sm` and `lg`, inside a container whose max-width is the theme's -- three facts the
     | markup never states together. The remaining-action register carried them as *"a bounded next
     | slice, not a defect"* for exactly that reason.
     |
     | THE HARNESS IS COMMITTED, which the first three constants' was not:
     |
     |     php tests/Support/bin/seed-gap274-viewport-boxes.php
     |     ln -sfn ../themes public/themes && php artisan serve --port=8321 &
     |     node tests/Support/bin/measure-gap274-viewport-boxes.cjs
     |
     |   element                      360   414   640   768  1024  1280  1536  1920   (CSS px)
     |   ----------------------------------------------------------------------------
     |   collection feature, greentic 328   382   608   352   480   608   736   736
     |   collection feature, techzonx 328   382   608   336   464   592   652   652
     |   collection feature, stylique 328   382   608   352   480   608   736   736
     |   collection tile,    greentic 326   380   290   350   307   393   478   478
     |   collection tile,    techzonx 326   380   290   334   297   382   422   422
     |   collection tile,    stylique 326   380   290   350   307   393   478   478
     |   blog card,          greentic 326   380   290   354   313   398   483   483
     |   blog card,          techzonx 326   380   290   338   302   387   427   427
     |   blog card,          stylique 328   382   292   356   315   400   485   485
     |
     | THE 768 COLUMN IS WHY A SINGLE `vw` FIGURE WOULD HAVE BEEN WRONG, and it is a far bigger step
     | than anything in the product table above: the feature tile goes from **608px at 640 to 352px at
     | 768** -- it gets NARROWER as the viewport gets WIDER, because `md:container` starts capping the
     | width in the same breakpoint that `md:grid-cols-2` halves it. Declaring `95vw` there would have
     | the browser fetch a 1536-wide candidate for a 352-wide box on every desktop.
     |
     | EACH FIGURE IS THE WIDEST OF THE THREE THEMES, never an average: `sizes` may over-declare and
     | cost bytes, but under-declaring makes the picture soft, and one constant serves all three
     | themes (the collection page is a single shared view; the blog card is three files, and one
     | constant is what stops those three drifting -- the same argument the product card's own entry
     | makes about its four copies).
     |
     | BELOW `md` THE FIGURE IS A `calc()`, NOT A ROUNDED-UP `vw`, AND IT IS EXACT. With no container
     | in play the box is the viewport less the wrapper's `px-4`: measured 328 at 360, 382 at 414 and
     | 608 at 640, which is `100vw - 2rem` at all three to the pixel. The two-column band between 640
     | and 768 is the same arithmetic with the `gap-6` taken out and halved -- `(100vw - 3.5rem) / 2`
     | gives 292 at 640, against a measured 290-292. A fixed `292px` across that band would have
     | under-declared by 20% at 767, which is the trap a breakpoint-shaped ladder invites.
     |
     | THE TWO-PIXEL DISAGREEMENT IS REAL AND IS NOT NOISE: a collection tile measures 326 where the
     | feature tile measures 328, because the tile sits inside an `a.border` and a 1px border each
     | side comes out of the box. It is recorded because a reader re-running this harness will see it
     | and should not go looking for a rounding bug.
     |
     | WHAT THE HARNESS REFUSES TO MEASURE, which is the part worth keeping: it waits for a
     | `grid-cols` element to compute as `display: grid` before reading one width, and on the first
     | run that gate TIMED OUT rather than producing a table. `themes/` lives at the project root, so
     | `artisan serve` served no theme CSS and no runtime Tailwind, and every `w-full` box measured at
     | the full viewport -- a plausible, monotonic, entirely wrong ladder. CLAUDE.md §6 records that
     | 270-294 Tailwind rules are injected at runtime on this storefront; this is what it costs to
     | forget it. `ln -sfn ../themes public/themes` is in the command above for that reason.
     */

    /** The collection page's featured tile: `w-full h-80`, one column, two from `md`. */
    public const COLLECTION_FEATURE_TILE = '(min-width: 1536px) 736px, (min-width: 1280px) 608px, (min-width: 1024px) 480px, (min-width: 768px) 352px, calc(100vw - 2rem)';

    /** The collection page's grid tile: `w-full h-60`, one column, two from `sm`, three from `lg`. */
    public const COLLECTION_TILE = '(min-width: 1536px) 478px, (min-width: 1280px) 393px, (min-width: 1024px) 307px, (min-width: 768px) 350px, (min-width: 640px) calc((100vw - 3.5rem) / 2), calc(100vw - 2rem)';

    /** A blog card's cover in all three themes: one column, two from `sm`, three from `lg`. */
    public const BLOG_CARD = '(min-width: 1536px) 485px, (min-width: 1280px) 400px, (min-width: 1024px) 315px, (min-width: 768px) 356px, (min-width: 640px) calc((100vw - 3.5rem) / 2), calc(100vw - 2rem)';
}
