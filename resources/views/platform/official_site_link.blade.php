{{--
    `P03-C-02` — THE LINK FROM THE PLATFORM'S FRONT DOOR TO THE OFFICIAL STORE SYRIA SITE.
    =============================================================================================

    WHY THIS FILE EXISTS, AND WHY IT IS NOT IN THE VENDORED LAYOUT.
    The matrix row's gap is *"seven well-built, well-tested pages that no visitor path reaches …
    an unreferenced island reachable only by typing the URL."* The row names two branches: either
    `/platform` becomes what `/` serves, or the landing page links to it. This file is the second
    branch. The first one is a one-switch operator choice that already exists
    (`platform_front_door`, HomeController::Landing) and is the owner's to take; this one needs no
    decision because it moves nothing -- `/` keeps serving exactly what it served before and
    gains a link.

    HOW IT REACHES A VENDORED PAGE WITHOUT EDITING ONE.
    `App\View\Composers\LandingPageOfficialSiteLink` pushes this view into the
    `campaignsPage` stack that `landing-page::layouts.landingpage` renders in its own content
    flow. `packages/workdo/` is not edited. The Campaigns module reaches the same stack the same
    way from its own provider, so this is the surface's native extension point rather than a
    trick; stacks concatenate, so Campaigns' content is unaffected.

    WHY THE STYLES ARE HERE RATHER THAN IN A STYLESHEET.
    The host has no access to that layout's <head>, so there is no <link> to add. The four
    stylesheets the official site itself uses -- `store-syria-ds.css` and
    `store-syria-platform.css` among them -- are NOT loaded on the landing page, measured, so
    `var(--ss-*)` would resolve to nothing here and every colour would fall back to the browser
    default. The values below are therefore the design system's own measured hex values, copied
    with the contrast figure that was measured for each, and scoped to this component's own
    custom properties so nothing leaks either way.

    EVERY SELECTOR CARRIES `.ss-ofs`, AND NOT ONE STYLES A BARE ELEMENT.
    That is the design system's standing rule and the reason it is safe to load globally. Here it
    is also load-bearing in the other direction: the landing page pulls in the module's
    `style-dark.css` whenever the operator's `cust_darklayout` is on, and that file sets
    `h1,h2,h3,h4,h5,h6,p,span { color: var(--bs-white) !important }` on BARE ELEMENTS. The
    `!important` on the two colour declarations below is what outranks it -- a class selector plus
    `!important` beats a bare element selector plus `!important`.

    WHAT THAT OVERRIDE IS AND IS NOT FOR -- MEASURED IN CHROMIUM, BOTH WAYS, AND THE FIRST VERSION
    OF THIS COMMENT OVER-CLAIMED IT. It said the override answers the 1.00:1 white-on-white failure
    CLAUDE.md records. It does not, and the reason is three lines below this one: the dark block
    redefines `--ss-ofs-surface` as well as the text tokens, so the card goes dark WITH the text
    and the two cannot end up white on white. Removing both flags and re-running
    `tests/Support/bin/measure-landing-front-door-contrast.cjs` paints the title and the lede at
    **14.23:1** each in dark -- `--bs-white` on the dark card -- against **11.81:1** and **6.17:1**
    with them. Every one of those four readings clears the 4.5 floor, so the override is NOT the
    difference between pass and fail.

    IT IS STILL LOAD-BEARING, FOR THE HIERARCHY: without it the vendored rule flattens the heading
    and the deliberately muted lede to the SAME pure white -- 14.23:1 and 14.23:1 is one colour,
    not two -- and the typographic distinction the section is built on is gone in dark mode only.
    That is a real regression and an invisible one to any contrast gate, which is why the
    companion test asserts the two declarations rather than a ratio.

    DARK MODE IS THE OPERATOR'S SETTING, NOT THE READER'S OS.
    Keyed on `body.landing-dark`, which the layout sets from `cust_darklayout`. A
    `prefers-color-scheme` query would darken this one section on an otherwise light page, because
    nothing else on the landing page answers the OS at all.

    RTL COMES FOR FREE. Logical properties only (`padding-block`, `padding-inline`,
    `margin-inline`, `margin-block-end`, `text-align: start`), so the same bytes lay out correctly
    under both `dir` values. `PlatformFrontDoorTest` asserts that, because the landing page takes
    its direction from the `SITE_RTL` setting rather than from the locale and an Arabic reader can
    therefore meet either one.
--}}
<section class="ss-ofs" aria-labelledby="ss-ofs-title">
    <style>
        /* Light: the design system's light ramp. Measured contrast in each comment. */
        .ss-ofs {
            --ss-ofs-bg: #f6f7f8;          /* ds grey-50  */
            --ss-ofs-surface: #ffffff;     /* ds grey-0   */
            --ss-ofs-border: #dddfe3;      /* ds grey-200 — the card's decorative edge */
            --ss-ofs-border-strong: #888c93; /* ds grey-400 — 3.38:1 on the surface, so the
                                               QUIET BUTTON's boundary clears WCAG 1.4.11's 3:1
                                               for identifying a UI component. The card edge
                                               above is decoration and is not held to it. */
            --ss-ofs-fg: #1a1d23;          /* ds grey-900 — 16.88:1 on the surface */
            --ss-ofs-fg-muted: #5b5f66;    /* ds grey-600 —  6.42:1 on the surface */
            --ss-ofs-fill: #335da8;        /* ds blue-600 — 6.42:1 against white   */
            --ss-ofs-fill-hover: #2f4f89;  /* ds blue-700 — 8.08:1 against white   */
            --ss-ofs-on-fill: #ffffff;
            --ss-ofs-link: #2f4f89;        /* ds blue-700 — 8.08:1 on the surface  */

            background: var(--ss-ofs-bg);
            padding-block: 3rem;
            padding-inline: 1rem;
        }

        /* Dark: the design system's dark ramp, keyed on the operator's own body class. */
        .landing-dark .ss-ofs {
            --ss-ofs-bg: #1b1f25;          /* ds dark --ss-bg        */
            --ss-ofs-surface: #262b33;     /* ds dark --ss-surface   */
            --ss-ofs-border: #363b44;      /* ds dark --ss-border        */
            --ss-ofs-border-strong: #7d828a; /* ds dark --ss-border-strong — 3.68:1 on the
                                               dark surface, the same rule as the light pair */
            --ss-ofs-fg: #e8eaed;          /* ds dark --ss-fg — 11.81:1 on the surface */
            --ss-ofs-fg-muted: #a7abb2;    /* ds dark --ss-fg-muted —  6.17:1, the worst
                                              reading in either theme */
            --ss-ofs-fill: #2ac3e5;        /* ds cyan-500 — the dark brand fill */
            --ss-ofs-fill-hover: #2ac3e5;  /* unchanged: see the hover note below */
            --ss-ofs-on-fill: #0b121f;     /* ds grey-950 on the cyan fill — 8.96:1 */
            --ss-ofs-link: #2ac3e5;        /* 6.80:1 on the dark surface */
        }

        .ss-ofs__inner {
            max-width: 56rem;
            margin-inline: auto;
            background: var(--ss-ofs-surface);
            border: 1px solid var(--ss-ofs-border);
            border-radius: 12px;
            padding-block: 2rem;
            padding-inline: 2rem;
            text-align: start;
        }

        .ss-ofs__title {
            margin-block-end: 0.5rem;
            margin-block-start: 0;
            font-size: 1.5rem;
            line-height: 1.3;
            font-weight: 700;
            color: var(--ss-ofs-fg) !important;
        }

        .ss-ofs__lede {
            margin-block-end: 1.5rem;
            margin-block-start: 0;
            font-size: 1rem;
            line-height: 1.7;
            color: var(--ss-ofs-fg-muted) !important;
        }

        .ss-ofs__actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            align-items: center;
        }

        /* 44px minimum target, both controls, both directions. */
        .ss-ofs__cta,
        .ss-ofs__link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding-block: 0.625rem;
            padding-inline: 1.25rem;
            border-radius: 8px;
            font-size: 1rem;
            text-decoration: none;
        }

        .ss-ofs__cta {
            background: var(--ss-ofs-fill);
            border: 1px solid transparent;
            font-weight: 600;
            color: var(--ss-ofs-on-fill) !important;
        }

        .ss-ofs__link {
            background: transparent;
            border: 1px solid var(--ss-ofs-border-strong);
            font-weight: 500;
            color: var(--ss-ofs-link) !important;
        }

        /*
           THE HOVER AFFORDANCE IS AN UNDERLINE AND NOT A SECOND FILL, in both themes.
           The light ramp has two measured blues so the fill can move between them; the dark ramp
           has one measured cyan, and inventing a lighter one would put an unmeasured pair behind
           white-on-fill text. An underline is visible in both themes, costs no colour, and cannot
           change a contrast figure.
        */
        .ss-ofs__cta:hover,
        .ss-ofs__cta:focus-visible,
        .ss-ofs__link:hover,
        .ss-ofs__link:focus-visible {
            text-decoration: underline;
        }

        .ss-ofs__cta:hover,
        .ss-ofs__cta:focus-visible {
            background: var(--ss-ofs-fill-hover);
            color: var(--ss-ofs-on-fill) !important;
        }

        .ss-ofs__link:hover,
        .ss-ofs__link:focus-visible {
            border-color: var(--ss-ofs-link);
        }

        .ss-ofs__cta:focus-visible,
        .ss-ofs__link:focus-visible {
            outline: 3px solid var(--ss-ofs-link);
            outline-offset: 2px;
        }
    </style>

    <div class="ss-ofs__inner">
        <h2 class="ss-ofs__title" id="ss-ofs-title">{{ __('The official Store Syria site') }}</h2>
        <p class="ss-ofs__lede">
            {{ __('What the platform does, what it costs, and how to start — with the documentation centre in Arabic and English.') }}
        </p>
        <div class="ss-ofs__actions">
            <a class="ss-ofs__cta" href="{{ route('platform.home') }}">{{ __('Go to the official site') }}</a>
            <a class="ss-ofs__link" href="{{ route('platform.features') }}">{{ __('What the platform does') }}</a>
            <a class="ss-ofs__link" href="{{ route('platform.pricing') }}">{{ __('Plans and prices') }}</a>
            <a class="ss-ofs__link" href="{{ route('platform.docs.index') }}">{{ __('Documentation centre') }}</a>
        </div>
    </div>
</section>
