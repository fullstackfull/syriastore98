<?php

namespace App\Support\Help;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Docs\DocumentationVideo;

/**
 * PHASE 06 `SUPPORT-002` — «مساعدة سياقية» : THE HELP FOR THE SCREEN THE MERCHANT IS ON.
 * =================================================================================================
 *
 * `SUPPORT-002` is *"مساعدة سياقية وإعلانات للويب وFlutter"* — contextual help and announcements,
 * for the web **and** Flutter (`DECISION-ID-REGISTER.md` §2, the SUPPORT table, row 2). This class
 * is the first clause. `MerchantAnnouncements` is the second.
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` recorded the requirement as **NOT IMPLEMENTED** on both
 * clauses and both clients, and its gap (b) says the owner has not settled "what *contextual* is to
 * mean — the recovered text is one line and does not say". So what is built here is the MECHANISM
 * and not the copy: a surface, the help for that surface, the reader's language, and the same answer
 * on both clients. **No help prose is invented anywhere in this class.**
 *
 * -------------------------------------------------------------------------------------------------
 * THERE IS NO SECOND STORE OF HELP TEXT. THAT IS THE DECISION THIS CLASS EXISTS TO MAKE.
 *
 * `App\Support\Docs\DocumentationLibrary` is already the owner's bilingual documentation centre:
 * markdown in `resources/docs/{en,ar}/<category>/<article>.md`, a published/draft state, a locale
 * fallback that is deliberately visible rather than silent, and a cached index. Its own docblock
 * records why the prose is in the repository rather than a table — reviewable in a diff, searchable
 * in an editor, assertable by a test, and a bilingual pair visible as two files side by side.
 *
 * Every one of those reasons applies at least as strongly to contextual help, which is the SAME
 * prose read from a different entry point. A second corpus would be a second thing to keep
 * bilingual, a second thing to review, a second thing to migrate — and `ARCH-002` forbids a
 * parallel engine. So contextual help is a MAP, and the map is the only new content:
 *
 *     surface key  ->  documentation article ids
 *
 * A map can fail in exactly one way — an id that names nothing — and `ContextualHelpTest`'s first
 * case asserts every id resolves **per locale**, because the library's fallback would otherwise
 * serve English to an Arabic reader and a one-locale assertion would photograph that as working.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SURFACE VOCABULARY IS CLIENT-NEUTRAL, AND THAT IS NOT TIDINESS.
 *
 * The web resolves a surface from the Laravel route name. The Flutter app has no Laravel route
 * names and sends the surface key itself over `GET api/admin/help-topics`. If the keys WERE route
 * names, the shipped app's contract would be coupled to this repository's routing table and a route
 * rename — which happens, and which no test on the app side could see — would silently empty the
 * help on that screen. The keys are therefore short lowercase nouns, asserted not to collide with
 * any registered route name.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ROUTE MATCH IS ON THE WHOLE FIRST SEGMENT, NEVER `str_starts_with`.
 *
 * `plan-coupon.index` is the PLATFORM OPERATOR's screen and `str_starts_with($name, 'plan')` is true
 * of it, so a prefix match would hang the merchant's plan-limits help off an operator surface.
 * `product-attribute-option.create` and `order-note.store` are the same shape. The first dot
 * segment is compared whole; `ContextualHelpTest` drives all three.
 *
 * -------------------------------------------------------------------------------------------------
 * A SURFACE KEY IS CALLER-SUPPLIED ON THE FLUTTER PATH AND IS NEVER PART OF A PATH.
 *
 * It is a key lookup in `SURFACES` and nothing else. No concatenation, no `base_path()`, no
 * `file_get_contents`. An unknown key answers `[]`. `DocumentationLibrary::article()` is itself a
 * lookup in a pre-built in-memory index rather than a filesystem read, so even the ids this class
 * passes it cannot reach the disk. The hostile shapes (`../../etc/passwd`, `products/../orders`) are
 * driven in the test rather than argued here.
 *
 * NOTHING THIS CLASS RETURNS IS TENANT DATA. Articles are repository files and the map is a
 * constant, so there is no store, no customer and no order anywhere in the payload — which is the
 * whole answer to "a merchant-facing help panel must not leak another tenant's anything". It is
 * asserted rather than asserted-by-inspection: `MerchantHelpApiTest` reads the same surface as two
 * different merchants and requires byte-identical payloads.
 */
final class ContextualHelp
{
    /**
     * SURFACE KEY => DOCUMENTATION ARTICLE IDS, in the order a merchant should read them.
     *
     * An article id is a `category/slug` key of `DocumentationLibrary::published()`. The slugs have
     * their numeric file prefixes stripped by the library's own parser, so it is
     * `products/add-a-product` and not `03-products/01-add-a-product`.
     *
     * EVERY SURFACE HERE HAS AN ARTICLE IN BOTH LANGUAGES ALREADY, and that rule has not moved —
     * a help affordance that opens on nothing is worse than one that is not offered.
     *
     * WHAT HAS MOVED IS HOW MANY SURFACES THERE ARE. This paragraph used to end *"surfaces the
     * corpus cannot yet answer — customers, coupons, reports, the wallet — are deliberately
     * ABSENT"*, and all four are now present: the 2026-12-05 coverage slice wrote the articles
     * rather than mapping screens at guides that do not answer them. Seven surfaces became
     * seventeen, eight mapped route segments became eighty-five, and the four named above are
     * `customers`, `promotions`, `reports` and `account`.
     */

    /*
     * THE FOUR TROUBLESHOOTING ARTICLES, ADDED 2026-12-01 BECAUSE NO SCREEN POINTED AT THEM.
     * =============================================================================================
     *
     * `SUPPORT-002`. `ContextualHelpTest::every_published_article_is_reachable_from_at_least_one_surface`
     * measured it: 17 of the 21 published articles were on a surface and FOUR were on none -- the
     * whole `troubleshooting` category, written in Arabic and English, published, and reachable
     * only by opening the documentation centre and browsing. That is `ADM-001`'s rule one level
     * down -- *a built screen nobody can find is not delivered* -- applied to content rather than
     * to a screen.
     *
     * THIS IS NOT AN ANSWER TO `SUPPORT-002`'s OPEN COVERAGE QUESTION AND MUST NOT BE READ AS ONE.
     * That question -- *how many of the 334 merchant screens must carry contextual help* -- is the
     * OWNER'S, it is recorded as such in the requirement row, and the row's next action says to put
     * it to them "and nothing else". So NO surface and NO route segment was added here: `SURFACES`
     * still holds seven keys and `routeSegments()` still maps eight segments. Four articles that
     * already existed joined four surfaces that already existed.
     *
     * **THAT PARAGRAPH IS A RECORD OF THE 2026-12-01 CHANGE AND ITS NUMBERS ARE HISTORICAL — do
     * not read "seven keys" or "eight segments" as current.** It is kept because its reasoning is
     * still right: a surface must not be added at a guide that does not answer the screen. The
     * coverage question it declined to answer was answered on 2026-12-05 by writing 27 bilingual
     * articles, and the ANSWER IS STILL NOT THE OWNER'S DECISION — see the coverage section
     * below, which records what was covered, what was declared uncoverable, and what is left.
     *
     * AND THE PLACEMENT IS NOT A JUDGEMENT OF MINE -- IT IS EACH ARTICLE'S OWN `related` FIELD,
     * read out of its front matter:
     *
     *   the-shop-does-not-look-right   related: your-storefront/preview-and-publish,
     *                                  your-storefront/restore-an-earlier-version,
     *                                  products/stock-and-availability        -> `storefront`
     *   a-colleague-cannot-reach-a-screen
     *                                  related: your-account/staff-and-what-they-can-do,
     *                                  your-account/plan-limits               -> `staff`
     *   an-import-or-export-failed     related: products/import-from-a-file,
     *                                  products/add-a-product                 -> `products`
     *   start-here                     related: the other three               -> `overview`
     *
     * `start-here` GOES ON `overview` AND NOWHERE ELSE, deliberately. It is the index of the other
     * three, so putting it on all four surfaces would show a merchant on the product screen a link
     * to a page whose job is to ask which of four areas their problem is in -- when the help panel
     * has already answered that. The dashboard is the one surface where the question is still open.
     */
    public const SURFACES = [
        /* `overview` AND NOT `dashboard`, WHICH IS A REAL FINDING RATHER THAN A PREFERENCE.
           `dashboard` is a registered Laravel route name — with no dot, so it is its own first
           segment — and `surface_keys_are_not_laravel_route_names` reddened on exactly that. The
           key the shipped app compiles in must not be a name this repository's routing table owns,
           because renaming the route would then be a silent change to the app's contract. */
        'overview' => [
            'getting-started/create-your-first-store',
            'getting-started/choose-a-plan',
            'troubleshooting/start-here',
        ],
        'products' => [
            'products/add-a-product',
            'products/variants-and-options',
            'products/stock-and-availability',
            'products/organise-your-catalogue',
            'products/import-from-a-file',
            'troubleshooting/an-import-or-export-failed',
        ],
        'orders' => [
            'orders/how-an-order-moves',
            'orders/payment-and-delivery',
            'orders/refunds-and-returns',
            /* 2026-12-19 — three articles that existed and were reachable only by browsing the
               centre, each answering a question an orders screen raises: the follow-up centre that
               surfaces orders needing attention, the exchange flow beside refunds, and the picking/
               packing/dispatch worklist. Added to this surface rather than $centreOnly because they
               are about the orders screens a merchant is already on. */
            'orders/orders-that-need-attention',
            'orders/exchanges',
            'orders/picking-packing-and-dispatch',
        ],
        'customers' => [
            'customers/your-customer-list',
            'customers/groups-and-segments',
            'customers/carts-left-behind',
            /* 2026-12-19 — the membership-tiers article belongs on the customers surface: tiers are
               a property of the customer list / segments screens a merchant manages here. */
            'customers/membership-tiers',
        ],
        'promotions' => [
            /* `P05-09`. THE CAMPAIGN COMPOSER'S OWN ARTICLE, FIRST, because the campaign screens are
               what a merchant now reaches first under "Marketing" and because the article answers
               the question the screen raises: who receives it, and why is the preview saying nobody.
               `ContextualHelpPanelCoverageTest`'s own message is why this article was WRITTEN rather
               than the mapping reused silently -- *"padding the map with a surface that does not
               answer the screen is worse than either"*. The `marketing` segment already resolved to
               this surface, so no segment was added; what was missing was the answer. */
            'promotions/campaigns',
            'promotions/discount-coupons',
            'promotions/flash-sales',
            'promotions/email-to-your-customers',
            /* `MKT-003` / `MKT-004` / `MKT-005`, 2026-12-06 -- THREE ARTICLES THAT EXISTED AND WERE
               REACHABLE ONLY BY BROWSING THE CENTRE. All three answer a question one of the
               marketing screens raises and nothing else does: which unit a buy-and-get-free offer
               makes free and how it meets a discount code; what a referral pays and when; what a
               point is worth when it is spent. `ContextualHelpTest::every_published_article_is_reachable_from_at_least_one_surface()`
               (an attribute-style case, so there is no `test_` prefix to cite)
               is what found them -- the `marketing` segment already resolved to this surface, so
               the screens had a panel; what they lacked was the writing that answers them. */
            'promotions/buy-and-get-free',
            'promotions/refer-a-friend',
            'promotions/loyalty-points',
        ],
        'reports' => [
            'reports/reading-your-reports',
            'reports/stock-reports',
            'reports/your-analytics-screen',
        ],
        'shipping' => [
            'shipping-and-delivery/zones-classes-and-methods',
            'shipping-and-delivery/your-delivery-staff',
        ],
        /* `inventory` DRAWS ON THREE CATEGORIES AND OWNS NONE OF THEM, which is the map doing its
           job: the stock question is answered by where stock sits, by what the product's own stock
           figure means, and by the three lists that say what to reorder. A fourth article repeating
           any of them would be the second corpus this class exists to avoid. */
        'inventory' => [
            'shipping-and-delivery/where-your-stock-sits',
            'products/stock-and-availability',
            'reports/stock-reports',
        ],
        'settings' => [
            'settings/your-store-settings',
            'settings/taxes-currencies-and-places',
        ],
        'content' => [
            'your-content/pages-and-menus',
            'your-content/your-blog-and-questions',
            'your-content/what-shoppers-send-you',
        ],
        'support' => [
            'support/your-customers-tickets',
            'support/when-support-needs-to-see-your-store',
            'support/announcements-and-what-is-new',
        ],
        'pos' => [
            'selling-in-person/the-point-of-sale-screen',
        ],
        'channels' => [
            'other-sales-channels/shops-you-run-elsewhere',
            'other-sales-channels/keeping-your-channels-in-step',
        ],
        'storefront' => [
            'your-storefront/choose-a-theme',
            'your-storefront/edit-your-theme',
            'your-storefront/preview-and-publish',
            'your-storefront/restore-an-earlier-version',
            'troubleshooting/the-shop-does-not-look-right',
        ],
        'staff' => [
            'your-account/staff-and-what-they-can-do',
            'your-account/keeping-your-account-safe',
            'troubleshooting/a-colleague-cannot-reach-a-screen',
        ],
        'plan' => [
            'your-account/plan-limits',
            'your-account/what-your-plan-includes',
            'getting-started/choose-a-plan',
        ],
        /* `subscription` IS A SEPARATE SURFACE FROM `plan`, and the distinction is the merchant's
           rather than a tidy one: `plan.*` is the CATALOGUE (what could I buy?) and
           `subscription.*` is the merchant's OWN account (what am I on, until when, what have I
           paid?). The first article is written for this screen -- renewal carry-over, the grace
           period, what the free plan switches off, end-of-term cancellation and the invoice
           series -- and the three it sits with are the ones its own `related` field names. */
        'subscription' => [
            'your-account/your-subscription-and-invoices',
            'your-account/plan-limits',
            'your-account/what-your-plan-includes',
            'getting-started/choose-a-plan',
        ],
        'account' => [
            'getting-started/create-your-account',
            'your-account/keeping-your-account-safe',
            'your-account/money-and-payouts',
            'your-account/verify-your-identity',
        ],
        /*
         * `messaging` — THE LAST DEFERRAL IN THIS MAP, CLOSED 2026-12-06 BY DECISION RATHER THAN
         * BY A SECOND MEASUREMENT.
         *
         * `lynomia` was the one entry in `SEGMENTS_WITH_NO_MERCHANT_HELP` that was a DEFERRAL and
         * not a statement — 33 screens, the largest single gap left, declared because *"writing
         * [an article] would mean describing a module this slice has not driven"*. That reason was
         * honest and it was also a reason that never expires on its own, which is exactly the
         * shape the December directive refuses: a conservative choice that leaves an approved
         * requirement permanently unbuilt. So the module was read and four bilingual articles were
         * written from its own screens — the connection states, the shared inbox's assignment
         * model, the audience/template/campaign order of work, and the consent distinction between
         * an order update and an offer.
         *
         * THE KEY IS `messaging` AND NOT `lynomia`, FOR THE SAME REASON `overview` IS NOT
         * `dashboard`: a surface key is compiled into the shipped Flutter app, so it must not be a
         * name this repository's routing table owns, and it must not be a vendor's name either —
         * the module could be replaced without the merchant's question changing.
         *
         * ONE SURFACE FOR ALL 33, INCLUDING THE MODULE'S JSON ENDPOINTS, AND THAT IS NOT
         * SLOPPINESS. `surfaceForRoute()` compares the whole FIRST dot segment and every one of
         * these routes is `lynomia.*`, so the map cannot distinguish the module's screens from its
         * `*.api.*` fragments. Mapping them together is inert rather than wrong: the panel is
         * rendered by a view, and a JSON endpoint renders none. The alternative — teaching the
         * resolver a second segment — would change a deliberately asserted property of this class
         * for no merchant-visible gain.
         */
        'messaging' => [
            'communication-and-marketing/connect-your-store',
            'communication-and-marketing/conversations-and-your-team',
            'communication-and-marketing/campaigns-audiences-and-templates',
            'communication-and-marketing/consent-and-what-you-may-send',
        ],

        /*
         * `PRICE-002` / `PRICE-003`, 2026-12-16. THE ADVANCED-PRICING SURFACE, WRITTEN BECAUSE A
         * GUARD IN THIS PROJECT REFUSED THE ALTERNATIVE.
         *
         * `price-lists` sat in `SEGMENTS_WITH_NO_MERCHANT_HELP` from the day that screen shipped,
         * with the reason *"the merchant documentation corpus has no article covering it"*. The
         * markets screen then arrived and a slice declared it beside its sibling, saying plainly
         * that it was a DEFERRAL -- and `test_no_declared_exclusion_is_a_deferral` refused exactly
         * that word. Reading the refusal honestly, the OLDER entry was the same deferral phrased so
         * the detector missed it, which is why both are gone rather than one.
         *
         * `prices` AND NOT `pricing`, for the reason `overview` is not `dashboard`: `pricing` is
         * already a route name in `routes/web.php` (the platform's own public pricing page) and a
         * surface key is compiled into the shipped Flutter app, so it must not be a name this
         * repository's routing table owns.
         *
         * TWO ARTICLES FOR TWO SCREENS, not one guide covering both, because the screens answer
         * different questions: *who gets this price* and *where do I sell*. Both are mapped to
         * BOTH screens all the same -- a merchant on either screen needs the other's facts, and the
         * worst mistake available on this feature spans them (deleting a market does not delete the
         * prices filed under it, so a regional price quietly becomes the price everywhere).
         */
        'prices' => [
            'prices/price-lists-and-who-gets-them',
            'prices/markets-and-where-you-sell',
        ],
    ];


    // =============================================================================================
    // THE OTHER HALF OF THE COVERAGE ANSWER: SCREENS THAT SHOULD NOT CARRY MERCHANT HELP.
    // =============================================================================================

    /*
     * `SUPPORT-002`'s gap (a) is COVERAGE, and a coverage figure is only honest if the denominator
     * is decided rather than assumed. Measured by driving `surfaceForRoute()` over the booted route
     * table: 537 named GET routes sit behind `web` + `auth` without `PlatformOperatorOnly`, and
     * before this slice 86 of them resolved a surface -- 16.0%.
     *
     * BUT MANY OF THOSE 537 ARE NOT SCREENS, so "cover all of them" is the wrong target and
     * chasing it would mean inventing help prose for a payment provider's callback URL. Each
     * segment below is therefore declared, with the reason it carries no merchant help, and
     * `ContextualHelpPanelCoverageTest` requires every merchant panel route to be EITHER mapped by
     * `routeSegments()` OR declared here. A new merchant screen is a red test until somebody
     * decides which it is; that is the whole mechanism, and it is what stops this requirement
     * drifting back to 16% with a green suite.
     *
     * EVERY ENTRY IS NOW A STATEMENT THAT THE SCREEN SHOULD NOT CARRY MERCHANT CONTEXTUAL HELP,
     * AND NONE IS A DEFERRAL. This paragraph said the opposite until 2026-12-06 — *"ONE ENTRY IS A
     * DEFERRAL AND SAYS SO (`lynomia`, 33 screens)"* — and keeping a deferral in the same list as
     * the statements was the right call at the time, for the reason it gave: a separate "to do
     * later" list is a list nobody reads, while a reason a reader disagrees with is a reason they
     * can act on. A reader did disagree with it, which is the mechanism working. The module's help
     * is written and the segment is mapped; see the `messaging` surface.
     *
     * THE REASONS ARE SHARED CONSTANTS RATHER THAN ONE COPY PER ENTRY of eight sentences (the
     * count was 104 when this was written and is 103 since `lynomia` was mapped; the number is
     * deliberately not restated here, because a figure duplicated in prose is only safe if
     * something checks it) -- the same rule
     * CLAUDE.md states for a duplicated figure, applied to prose: one statement, one place to
     * correct it.
     */

    private const WHY_LANDING_PAGE =
        'The PLATFORM\'s own public website and add-on marketplace, built in the vendored '
        . '`packages/workdo/LandingPage`. A merchant never reaches it: it is where Store Syria edits its '
        . 'own marketing pages. The merchant-facing counterparts are all covered -- `pages`, `blog`, '
        . '`faqs`, `testimonial` and `menus` are on the `content` surface -- and the one-letter traps are '
        . 'measured rather than guessed: `testimonials` and `review` are THIS, while the singular '
        . '`testimonial` is the merchant\'s own.';

    private const WHY_OPERATOR_ONLY =
        'A platform operator\'s screen that carries no `PlatformOperatorOnly` middleware and refuses a '
        . 'merchant in the HANDLER instead. Measured, not assumed: every GET handler on these segments '
        . 'opens with a `type == \'super admin\'` test and sends anyone else back, so a merchant cannot be '
        . 'on the screen to want help with it.';

    private const WHY_GATEWAY_RETURN =
        'A payment provider\'s return or callback URL. Nobody navigates here -- the provider redirects a '
        . 'browser to it and the handler redirects onward -- so there is no page and no header for a help '
        . 'control to sit in. These are not screens, which is a different and simpler fact than CLAUDE.md\'s '
        . 'rule about not driving them from a test.';

    private const WHY_PLAN_PURCHASE_ACTION =
        'A step in buying or requesting a plan, reached from the plan screen and answered with a '
        . 'redirect. The plan screens themselves ARE covered -- `plan` and `plan-request` map to the '
        . '`plan` surface -- so the help is one screen back, where the merchant actually is.';

    private const WHY_DATA_ENDPOINT =
        'A data endpoint rather than a screen: it answers JSON or a bare fragment to a script running on '
        . 'another page. It renders no layout, so the header\'s help control is not on it at all, and a '
        . 'mapping here would be a statement about a screen that does not exist.';

    private const WHY_ACTION_AND_REDIRECT =
        'A GET that performs an action and redirects -- switching language, saving one setting, entering '
        . 'or leaving a store as the operator. There is nothing to read while it happens, and where the '
        . 'action belongs to a screen that screen is covered: language sits under `settings`.';

    private const WHY_SIGN_IN_PLUMBING =
        'Part of signing in and confirming an email address, which happens BEFORE a merchant is in the '
        . 'panel. The help these screens would need is about getting an account at all, which is '
        . '`getting-started/create-your-account` and is readable in the documentation centre without a '
        . 'panel session.';

    /*
     * THE `lynomia` DEFERRAL CONSTANT IS GONE, AND ITS ABSENCE IS THE RECORD.
     *
     * It read: *"DEFERRED, and named as a deferral rather than as a decision: 33 screens, the
     * largest single gap left in this map ... declared, counted, and left for whoever covers that
     * module's help."* That was true when it was written and it was removed on 2026-12-06 by
     * writing the help rather than by relabelling the gap — the `messaging` surface above carries
     * the decision. The sentence is quoted here instead of deleted because a reader who finds the
     * old wording in a document should be able to see what replaced it.
     *
     * SO EVERY REMAINING ENTRY IN `SEGMENTS_WITH_NO_MERCHANT_HELP` IS A STATEMENT AND NONE IS A
     * DEFERRAL, which is a stronger claim than the list made before and is asserted by
     * `ContextualHelpLynomiaCoverageTest`.
     */

    /** @var array<string, string>  route-name first segment => why it carries no merchant help */
    public const SEGMENTS_WITH_NO_MERCHANT_HELP = [
        /* landing page */
        'buildtech' => self::WHY_LANDING_PAGE,
        'buildtech_card_create' => self::WHY_LANDING_PAGE,
        'buildtech_card_delete' => self::WHY_LANDING_PAGE,
        'buildtech_card_edit' => self::WHY_LANDING_PAGE,
        'custom_page' => self::WHY_LANDING_PAGE,
        'dedicated' => self::WHY_LANDING_PAGE,
        'dedicated_card_create' => self::WHY_LANDING_PAGE,
        'dedicated_card_delete' => self::WHY_LANDING_PAGE,
        'dedicated_card_edit' => self::WHY_LANDING_PAGE,
        'dedicated_theme_section_create' => self::WHY_LANDING_PAGE,
        'dedicated_theme_section_delete' => self::WHY_LANDING_PAGE,
        'dedicated_theme_section_edit' => self::WHY_LANDING_PAGE,
        'discover' => self::WHY_LANDING_PAGE,
        'discover_create' => self::WHY_LANDING_PAGE,
        'discover_delete' => self::WHY_LANDING_PAGE,
        'discover_edit' => self::WHY_LANDING_PAGE,
        'faq' => self::WHY_LANDING_PAGE,
        'faq_create' => self::WHY_LANDING_PAGE,
        'faq_delete' => self::WHY_LANDING_PAGE,
        'faq_edit' => self::WHY_LANDING_PAGE,
        'feature_create' => self::WHY_LANDING_PAGE,
        'feature_delete' => self::WHY_LANDING_PAGE,
        'feature_edit' => self::WHY_LANDING_PAGE,
        'features' => self::WHY_LANDING_PAGE,
        'features_create' => self::WHY_LANDING_PAGE,
        'features_delete' => self::WHY_LANDING_PAGE,
        'features_edit' => self::WHY_LANDING_PAGE,
        'footer' => self::WHY_LANDING_PAGE,
        'footer_section_create' => self::WHY_LANDING_PAGE,
        'footer_section_delete' => self::WHY_LANDING_PAGE,
        'footer_section_edit' => self::WHY_LANDING_PAGE,
        'homesection' => self::WHY_LANDING_PAGE,
        'info' => self::WHY_LANDING_PAGE,
        'join_us' => self::WHY_LANDING_PAGE,
        'landingpage' => self::WHY_LANDING_PAGE,
        'marketplace' => self::WHY_LANDING_PAGE,
        'marketplace_addon' => self::WHY_LANDING_PAGE,
        'marketplace_dedicated' => self::WHY_LANDING_PAGE,
        'marketplace_embeded_url' => self::WHY_LANDING_PAGE,
        'marketplace_embeded_url_create' => self::WHY_LANDING_PAGE,
        'marketplace_embeded_url_delete' => self::WHY_LANDING_PAGE,
        'marketplace_embeded_url_edit' => self::WHY_LANDING_PAGE,
        'marketplace_page_url' => self::WHY_LANDING_PAGE,
        'marketplace_page_url_create' => self::WHY_LANDING_PAGE,
        'marketplace_page_url_delete' => self::WHY_LANDING_PAGE,
        'marketplace_page_url_edit' => self::WHY_LANDING_PAGE,
        'marketplace_product' => self::WHY_LANDING_PAGE,
        'marketplace_screenshot' => self::WHY_LANDING_PAGE,
        'marketplace_screenshots_create' => self::WHY_LANDING_PAGE,
        'marketplace_screenshots_delete' => self::WHY_LANDING_PAGE,
        'marketplace_screenshots_edit' => self::WHY_LANDING_PAGE,
        'marketplace_whychoose' => self::WHY_LANDING_PAGE,
        'menu-pages' => self::WHY_LANDING_PAGE,
        'ownermenus' => self::WHY_LANDING_PAGE,
        'packagedetails' => self::WHY_LANDING_PAGE,
        'pricing_plan' => self::WHY_LANDING_PAGE,
        'pricing_plan_create' => self::WHY_LANDING_PAGE,
        'pricing_plan_delete' => self::WHY_LANDING_PAGE,
        'pricing_plan_edit' => self::WHY_LANDING_PAGE,
        'review' => self::WHY_LANDING_PAGE,
        'review_create' => self::WHY_LANDING_PAGE,
        'review_delete' => self::WHY_LANDING_PAGE,
        'review_edit' => self::WHY_LANDING_PAGE,
        'screenshots' => self::WHY_LANDING_PAGE,
        'screenshots_create' => self::WHY_LANDING_PAGE,
        'screenshots_delete' => self::WHY_LANDING_PAGE,
        'screenshots_edit' => self::WHY_LANDING_PAGE,
        'seo' => self::WHY_LANDING_PAGE,
        'testimonials' => self::WHY_LANDING_PAGE,
        'testimonials_create' => self::WHY_LANDING_PAGE,
        'testimonials_delete' => self::WHY_LANDING_PAGE,
        'testimonials_edit' => self::WHY_LANDING_PAGE,
        /* operator only */
        'addon' => self::WHY_OPERATOR_ONLY,
        'platform' => self::WHY_OPERATOR_ONLY,
        'store' => self::WHY_OPERATOR_ONLY,
        'stores' => self::WHY_OPERATOR_ONLY,
        /* gateway return */
        'benefit' => self::WHY_GATEWAY_RETURN,
        'braintree' => self::WHY_GATEWAY_RETURN,
        'cashfreePayment' => self::WHY_GATEWAY_RETURN,
        'coingate' => self::WHY_GATEWAY_RETURN,
        'error' => self::WHY_GATEWAY_RETURN,
        'myfatoorah' => self::WHY_GATEWAY_RETURN,
        'nepalste' => self::WHY_GATEWAY_RETURN,
        'pay' => self::WHY_GATEWAY_RETURN,
        'payfast' => self::WHY_GATEWAY_RETURN,
        'stripe' => self::WHY_GATEWAY_RETURN,
        /* plan purchase action */
        'apply' => self::WHY_PLAN_PURCHASE_ACTION,
        'request' => self::WHY_PLAN_PURCHASE_ACTION,
        'response' => self::WHY_PLAN_PURCHASE_ACTION,
        'send' => self::WHY_PLAN_PURCHASE_ACTION,
        /* data endpoint */
        'generate' => self::WHY_DATA_ENDPOINT,
        'get' => self::WHY_DATA_ENDPOINT,
        'mobilescreen' => self::WHY_DATA_ENDPOINT,
        'products' => self::WHY_DATA_ENDPOINT,
        'search' => self::WHY_DATA_ENDPOINT,
        /* action and redirect */
        'change' => self::WHY_ACTION_AND_REDIRECT,
        'create' => self::WHY_ACTION_AND_REDIRECT,
        'exit' => self::WHY_ACTION_AND_REDIRECT,
        'login' => self::WHY_ACTION_AND_REDIRECT,
        'update' => self::WHY_ACTION_AND_REDIRECT,
        /* sign in plumbing */
        'password' => self::WHY_SIGN_IN_PLUMBING,
        'verification' => self::WHY_SIGN_IN_PLUMBING,
        'verify-email' => self::WHY_SIGN_IN_PLUMBING,
        /*
         * `price-lists` AND `store-markets` WERE BOTH DECLARED HERE AND BOTH ARE NOW MAPPED.
         *
         * Recorded in this comment rather than deleted silently, because the sequence is the useful
         * part. `price-lists` was declared the day that screen shipped, on the reason that no
         * corpus article covered it. `store-markets` arrived with PRICE-002's markets axis and was
         * declared beside it -- found by `ContextualHelpPanelCoverageTest` going red on a slice
         * that did not touch it, PRICE-002 having run a green 11,361-test batch that did not
         * include `tests/Unit/Support`, which is CLAUDE.md §3's standing warning about a census
         * outside a lane's per-slice set arriving exactly as written.
         *
         * That second entry said plainly that it was a DEFERRAL, and
         * `ContextualHelpLynomiaCoverageTest::test_no_declared_exclusion_is_a_deferral` refuses
         * that word by name. Taking the refusal at its word, the FIRST entry was the same deferral
         * in better clothes -- which is why both went rather than one. The guides are written: see
         * the `prices` surface above.
         */
    ];

    /**
     * THE WEB'S HALF: the FIRST DOT SEGMENT of a Laravel route name => a surface key.
     *
     * Compared whole. See the class docblock for the operator screen a prefix match would claim.
     *
     * @return array<string, string>
     */
    public static function routeSegments(): array
    {
        return [
            'dashboard' => 'overview',

            /* THE CATALOGUE. Ten segments reach the product guides, because a merchant naming a
               brand or an attribute option is doing one job -- getting a catalogue in -- and
               splitting it across ten surfaces would be ten surfaces to keep in step. The guide
               that answers them is `organise-your-catalogue`, added with this mapping. */
            'product' => 'products',
            'category' => 'products',
            'tag' => 'products',
            'product-brand' => 'products',
            'product-label' => 'products',
            'product-collection' => 'products',
            'product-attributes' => 'products',
            /* `product-attribute-option` IS ITS OWN SEGMENT AND NOT COVERED BY THE LINE ABOVE.
               The match is on the whole first segment, so `product-attributes` does not claim it --
               which is the same property that stops `plan` claiming `plan-coupon`, met here from
               the other side. */
            'product-attribute-option' => 'products',
            'product-complement' => 'products',
            'product-customisation' => 'products',
            /* `product-bundle` (`J62`) SITS WITH ITS TWO SIBLINGS FOR A CHECKED REASON, not because
               it starts with the same word. `organise-your-catalogue`'s own section *"Two further
               settings you may not need"* names the complementary setting and the customisation
               setting -- the two screens on the lines above -- and a bundle is the same kind of
               thing: a relationship between products that most shops never need. It was read
               before this line was written, and the section gained a paragraph on bundles in BOTH
               languages with it. `ContextualHelpPanelCoverageTest`'s own message is the reason that
               mattered: padding this map with a surface that does not answer the screen is worse
               than declaring the screen unhelped. */
            'product-bundle' => 'products',
            /* `product-template` (`PRD-002`) joins the catalogue group for the same reason the
               bundle did, and the guide was read before this line was written: a template is a set
               of catalogue defaults — category, tags, taxes, brand, label, shipping — so the
               screen's whole subject matter is `organise-your-catalogue`'s. That guide gained a
               section on templates in BOTH languages with this line, rather than this map being
               padded with a surface that does not answer the screen. */
            'product-template' => 'products',
            'product-question' => 'products',

            'order' => 'orders',
            'refund-request' => 'orders',
            /* `P04-COD-01`. `cod.reconciliation` and `cod.collection.store` share this first
               segment, and the guide behind it ANSWERS THE SCREEN rather than merely sitting near
               it: `orders/payment-and-delivery` gained a *"Cash on delivery"* section in both
               languages with this line, describing what a collection record is, what the
               reconciliation screen's four figures mean and why a difference needs checking before
               the money is banked. `ContextualHelpPanelCoverageTest`'s own message is why that
               mattered -- padding this map with a surface that does not answer the screen is worse
               than declaring the screen unhelped. */
            'cod' => 'orders',

            'customer' => 'customers',
            'customer-segments' => 'customers',
            'wishlist' => 'customers',
            /* THE THREE SHAPES OF "NEARLY BOUGHT", all answered by one guide: an abandoned cart
               (`abandon.carts.handled`), the cart behind it (`carts.show`) and the queue the sweep
               builds (`recovery-queue.index`). */
            'abandon' => 'customers',
            'carts' => 'customers',
            'recovery-queue' => 'customers',

            'coupon' => 'promotions',
            'flash-sale' => 'promotions',
            'newsletter' => 'promotions',
            'marketing' => 'promotions',

            'reports' => 'reports',
            'analytics' => 'reports',
            'stockReport' => 'reports',
            'stock' => 'reports',
            /* FOUR SEGMENTS THAT ARE REPORTS DESPITE THEIR NAMES, and each was read off the
               router rather than guessed: `orders.barchart_order_report`, `brand.order.export`,
               `stock.report` and `stockReport.*` are all `ReportController`. `stockReport` is the
               one camel-case segment in the whole map -- that is how the route is named, and a
               tidied-up spelling here would simply never match. */
            'orders' => 'reports',
            'brand' => 'reports',
            'theme_analytic' => 'reports',

            'shipping' => 'shipping',
            'shipping-zone' => 'shipping',
            'shipping-method' => 'shipping',
            'free-shipping' => 'shipping',
            'local-shipping' => 'shipping',
            'shippinglabel' => 'shipping',
            'deliveryboy' => 'shipping',
            'delivery-syria' => 'shipping',

            'warehouses' => 'inventory',
            'inventory' => 'inventory',
            /* `backorder-policy` (`INV-006`) joins the stock group, and the guide was read
               before this line was written: `products/stock-and-availability` is already one
               of this surface's articles and it is where a merchant asks what happens when
               a product runs out. It gained a section on the backorder default and the
               promised date in BOTH languages with this line, rather than this map being
               padded with a surface that does not answer the screen. */
            'backorder-policy' => 'inventory',
            /* `stock-hold` (`INV-002`) joins the same group, and on the same terms: the guide was
               read first, `products/stock-and-availability` is already this surface's article about
               what the stock figures mean, and it gained a section on reserved stock in BOTH
               languages with this line. A merchant whose available figure is lower than their stock
               figure asks exactly the question that article now answers. **AND IT STILL ANSWERS
               THE SCREEN AFTER THE BINDING RULING OF 2026-12-06**, which is the half worth
               re-checking rather than assuming: the screen gained a control over whether a
               reservation refuses a shopper, so the article gained *"Whether a reservation stops a
               sale"* in both languages naming the three choices, the three sentences the screen
               prints and the expiry escape. The route added that day is a POST
               (`stock-hold.binding-policy`), so no new named GET surface exists to map here. */
            'stock-hold' => 'inventory',
            /*
             * `stocktake` (`INV-003`'s arithmetic) joins the same group, on the same terms as the
             * two lines above and with the guide read BEFORE this line was written:
             * `products/stock-and-availability` is already this surface's article about what the
             * stock figures mean and where they come from, and it gained a *"Counting the shelf,
             * and writing off what is gone"* section in BOTH languages with this route -- covering
             * the count/adjust distinction, why a count is refused when the figure has moved, and
             * that a change here is immediate. A fourth article repeating the other three would be
             * the second corpus the note above the surface map exists to avoid.
             */
            'stocktake' => 'inventory',
            /*
             * `INV-003`'s stock history (`inventory/{product}/history`) NEEDS NO ENTRY OF ITS OWN
             * AND HAS NOT BEEN GIVEN A PADDED ONE, and this note exists so the next reader does not
             * think it was forgotten. {@see surfaceForRoute()} compares the route NAME's first
             * dot-segment, and that route is named `inventory.history` -- so it resolves to
             * `inventory` above, which is the right surface: the article a merchant wants there is
             * `products/stock-and-availability`, already one of this surface's articles, and it
             * gained a *"Why is this figure what it is?"* section in BOTH languages with that
             * route. A second key spelling the full path would never match anything.
             */

            'setting' => 'settings',
            'app-setting' => 'settings',
            'cookie-consent' => 'settings',
            'taxes' => 'settings',
            'taxes-method' => 'settings',
            'currency' => 'settings',
            'currency-rates' => 'settings',
            'countries' => 'settings',
            'state' => 'settings',
            'city' => 'settings',
            'webhook' => 'settings',
            'pixel-setting' => 'settings',
            'otp' => 'settings',
            'domain' => 'settings',
            'email_template' => 'settings',
            'manage' => 'settings',

            'pages' => 'content',
            'menus' => 'content',
            'blog' => 'content',
            'blog-category' => 'content',
            'faqs' => 'content',
            /* `testimonial` (SINGULAR) IS THE MERCHANT'S, `testimonials` (PLURAL) IS NOT. The
               first is `App\Http\Controllers\TestimonialController` behind `Manage Testimonial`
               and shows on the merchant's own shop; the second is the vendored LandingPage
               builder for the PLATFORM's public site, and is declared in
               `SEGMENTS_WITH_NO_MERCHANT_HELP`. Measured, because the two names differ by one
               letter and point at different products. */
            'testimonial' => 'content',
            'contacts' => 'content',

            'support_ticket' => 'support',
            /*
             * `SUPPORT-001` — THE TEAM SCREEN, ON THE DESK'S OWN SURFACE RATHER THAN A NEW ONE.
             *
             * A team is how a merchant decides WHO answers a ticket, so the question a reader
             * arrives with is answered where the desk itself is explained. A separate surface
             * would duplicate that explanation and then go stale from the other side — and this
             * test's own message is the reason it was not padded with a new article instead:
             * *"padding this map with a surface that does not answer the screen is worse than
             * declaring the screen unhelped."* `support/your-customers-tickets` does answer it.
             *
             * THE SEGMENT IS THE ROUTE NAME'S, `support_team`, WITH AN UNDERSCORE — while the URI
             * is `support-team` with a hyphen. `surfaceForRoute()` splits the NAME on a dot, so the
             * hyphenated spelling would never match; `support_ticket` above is the same shape
             * (`support_ticket/{id}`), and `stockReport` records the same lesson in camel case.
             */
            'support_team' => 'support',

            /* `SUPPORT-001` — THE QUEUE SCREEN, on the same surface and for the same reason as the
               team screen above it: *"what my desk owes and who owes it"* is the desk's own
               question, and `support/your-customers-tickets` answers it. A fourth support surface
               would restate the desk's explanation and then drift from it. Underscore again, for
               the reason spelled out above — the URI is `support-queue` and the name is
               `support_queue.index`, and this map keys on the NAME. */
            'support_queue' => 'support',

            'support-access' => 'support',

            /* `lynomia` — the first-party chat and campaign module, mapped 2026-12-06 after being
               the one declared DEFERRAL in this file. See the `messaging` surface for the decision
               and for why one segment covers all 33 of its routes. */
            'lynomia' => 'messaging',
            /* `merchant.*` IS THE PLATFORM TALKING TO THE MERCHANT -- help, announcements, release
               notes, notifications and search -- which is what `announcements-and-what-is-new`
               answers. Two of its nine routes are about features and sales channels instead, and
               that guide closes by pointing at both: a segment is the unit this class matches on,
               so a segment carrying two subjects is answered by naming the second rather than by
               splitting the route table. */
            'merchant' => 'support',

            'pos' => 'pos',

            /* BOTH EXTERNAL SHOPS, EIGHT SEGMENTS. The guide is about the decision -- which shop is
               the authority for stock -- because that is what the screens cannot answer for a
               merchant and what an oversell comes from. */
            'shopify_product' => 'channels',
            'shopify_category' => 'channels',
            'shopify_coupon' => 'channels',
            'shopify_customer' => 'channels',
            'woocom_product' => 'channels',
            'woocom_category' => 'channels',
            'woocom_coupon' => 'channels',
            'woocom_customer' => 'channels',

            'theme' => 'storefront',

            'users' => 'staff',
            /* BOTH halves of staff management reach the same two guides: `users.*` is who the staff
               are and `roles.*` is what they may do. The segment is `roles` and not `role` --
               measured against the router, and `every_mapped_route_segment_names_at_least_one_
               registered_route` is what will say so if either is ever renamed. */
            'roles' => 'staff',
            /* `user` (SINGULAR) IS A THIRD STAFF SEGMENT: `user.list` is the staff list behind
               `Manage User`. Not covered by `users` -- the match is on the whole segment. */
            'user' => 'staff',

            /* `PRICE-002` / `PRICE-003`: the two advanced-pricing screens. Both reach BOTH
               guides -- see the `prices` surface for why one guide per screen would be worse. The
               segments are `price-lists` and `store-markets`, the ROUTE names and not the table
               names (`price_lists`, `store_markets`), which is the distinction
               `every_mapped_route_segment_names_at_least_one_registered_route` exists to catch. */
            'price-lists' => 'prices',
            'store-markets' => 'prices',

            'plan' => 'plan',
            'plan-request' => 'plan',
            'module' => 'plan',
            'subscription' => 'subscription',

            'profile' => 'account',
            'finance' => 'account',
            'kyc' => 'account',
        ];
    }

    /**
     * The surface key for a Laravel route name, or null when that screen has no help.
     *
     * Null rather than an empty array, so the caller can tell "this screen has no mapped surface"
     * from "this surface's articles did not resolve" — the second is a defect this class's test
     * would have caught.
     *
     * THIS SENTENCE USED TO END *"the first is expected on most of the 334 merchant screens"*, and
     * that is no longer true and was the whole of `SUPPORT-002`'s gap (a): a null answer on a
     * merchant screen is now a RED TEST unless that screen's segment is declared in
     * `SEGMENTS_WITH_NO_MERCHANT_HELP`. Measured by driving this method over the booted route
     * table: 86 of 537 merchant panel screens resolved a surface before the coverage slice
     * (16.0%) and 336 do after it (62.6%), with the remaining 201 declared segment by segment and
     * `ContextualHelpPanelCoverageTest` asserting that no fourth category exists.
     */
    public static function surfaceForRoute(?string $routeName): ?string
    {
        $routeName = trim((string) $routeName);

        if ($routeName === '') {
            return null;
        }

        $segment = explode('.', $routeName)[0];

        return self::routeSegments()[$segment] ?? null;
    }

    /**
     * The resolved help for a surface, in the reader's language.
     *
     * @return list<array<string, mixed>>  [] for an unknown surface — see the class docblock
     */
    public static function articlesForSurface(string $surface, ?string $locale = null): array
    {
        $ids = self::SURFACES[$surface] ?? null;

        if (! is_array($ids)) {
            return [];
        }

        /*
         * TWO LOCALES, AND THE SECOND ONE IS WHY `is_fallback` MEANS ANYTHING.
         *
         * `$requested` is what the centre can actually be asked for — `ar` or `en`. `$asked` is the
         * language the reader asked for, which can be neither: the panel ships several locales and
         * the Flutter app sends the device's. THE FIRST DRAFT COMPARED `$served` TO `$requested`
         * AND `an_unshipped_locale_falls_back_and_says_so` CAUGHT IT: a French reader was served
         * English with `is_fallback` FALSE, because `normaliseLocale('fr')` had already folded the
         * question away. Two substitutions have to be reported, not one — the centre not shipping
         * the reader's language at all, and this particular article missing in it.
         */
        $requested = self::normaliseLocale($locale);
        $asked     = self::askedLocale($locale);
        $resolved  = [];

        foreach ($ids as $id) {
            [$category, $slug] = array_pad(explode('/', $id, 2), 2, '');

            $article = DocumentationLibrary::article($requested, $category, $slug);

            if ($article === null) {
                /* The id names nothing in ANY language. `ContextualHelpTest` reddens on this, so it
                   cannot reach a merchant — but if it ever does, a missing article must not be a
                   dead link in a help panel. */
                continue;
            }

            $served = (string) ($article['locale'] ?? $requested);

            $resolved[] = [
                'id' => $id,
                'title' => (string) ($article['title'] ?? ''),
                'summary' => (string) ($article['summary'] ?? ''),
                'url' => route('platform.docs.article', [
                    'category' => $category,
                    'article' => $slug,
                ]),
                'locale' => $served,
                /* THE SUBSTITUTION IS REPORTED, NOT SWALLOWED. The library serves the other
                   language when the reader's is missing, which is right; a reader who is not told
                   is the failure. Both the panel and the app print a notice from this flag. */
                'is_fallback' => $served !== $asked,
            ];
        }

        return $resolved;
    }

    /**
     * `SUPPORT-001`'s VIDEO LIMB, ASKED PER ARTICLE — AND DELIBERATELY NOT A NEW KEY IN THE ARRAY
     * ABOVE.
     * =============================================================================================
     *
     * `articlesForSurface()`'s row is the shape the FLUTTER APP reads: `SupportHelpEndpointContract
     * Test` asserts its key list with `assertSame`, and the admin app compiles the names in. Adding
     * `has_video` there would be a change to a shipped API contract for a badge only the web panel
     * can draw today, and this project's rules put a material API-compatibility change to the
     * owner. So the web surfaces ASK, the contract does not move, and the key goes into the
     * endpoint on the day the app has a screen that reads it — a parity item, recorded rather than
     * taken.
     *
     * The id is the corpus id (`category/slug`), which that row already carries, so this adds one
     * library lookup and no second source of truth. The locale question is the same one the row
     * answers: a reader asking for Arabic gets the Arabic article's video, and the English one when
     * Arabic does not exist, because `DocumentationLibrary::article()` already applies the
     * fallback — a badge that disagreed with the page it links to would be worse than no badge.
     */
    public static function hasVideo(string $id, ?string $locale = null): bool
    {
        [$category, $slug] = array_pad(explode('/', $id, 2), 2, '');

        if ($category === '' || $slug === '') {
            return false;
        }

        $article = DocumentationLibrary::article(self::normaliseLocale($locale), $category, $slug);

        return $article !== null && DocumentationVideo::isPresent($article['video'] ?? []);
    }

    /**
     * The resolved help for whatever screen a Laravel route name names.
     *
     * @return list<array<string, mixed>>
     */
    public static function articlesForRoute(?string $routeName, ?string $locale = null): array
    {
        $surface = self::surfaceForRoute($routeName);

        return $surface === null ? [] : self::articlesForSurface($surface, $locale);
    }

    /**
     * THE WHOLE MAP, RESOLVED, in declaration order — one call for the Flutter app to cache.
     *
     * The app asks once and keeps it: help for a screen it is already on must not need a round
     * trip, and the corpus changes on a deploy rather than per request.
     *
     * @return list<array<string, mixed>>
     */
    public static function vocabulary(?string $locale = null): array
    {
        $out = [];

        foreach (array_keys(self::SURFACES) as $surface) {
            $out[] = [
                'surface' => $surface,
                'articles' => self::articlesForSurface($surface, $locale),
            ];
        }

        return $out;
    }

    /**
     * `en` or `ar` — a locale the documentation centre actually ships.
     *
     * The panel's locale can be any of the several in `resources/lang/`, and the Flutter app sends
     * the language the merchant chose on the device. Either can be something the centre does not
     * ship, which `DocumentationLibrary::resolveLocale()` already folds to its first locale; this
     * also accepts a regional tag (`ar-SY`, `ar_SA`, `en-GB`) because a device locale usually
     * carries one, and `DocumentationLibrary` alone would fold `ar-SY` to English.
     */
    public static function normaliseLocale(?string $locale = null): string
    {
        return DocumentationLibrary::resolveLocale(self::askedLocale($locale));
    }

    /**
     * The language the reader ASKED for, stripped of its region but NOT folded to a shipped one.
     *
     * `ar-SY` and `ar_SA` are `ar`; `fr` stays `fr`. The difference between this and
     * `normaliseLocale()` is the whole basis of the `is_fallback` flag — see `articlesForSurface()`.
     */
    private static function askedLocale(?string $locale = null): string
    {
        $locale = strtolower(trim((string) ($locale ?? app()->getLocale())));

        return explode('-', str_replace('_', '-', $locale))[0];
    }
}
