{{--
    IAM-001 — FINE-GRAINED AREAS FOR SUPER ADMIN STAFF.

    «صلاحيات دقيقة لموظفي Super Admin.» Operator access in this product was BINARY: every
    operator-gated route's only test is `UserPolicy::isOperator()`, a string comparison on
    `users.type`, so an account that could read platform revenue could also decommission a
    Lynomia link. This screen is where an UNRESTRICTED operator scopes a staff account.

    ONLY AN UNRESTRICTED OPERATOR SEES THIS PAGE, and the area it belongs to is the one area
    `OperatorAreas` refuses to make grantable — so a scoped account cannot widen itself, and
    there is no form field here that names a subject: the id is a route parameter.

    FAIL OPEN IS THE DEFAULT AND THE SCREEN SAYS SO. An account with no restriction reaches
    everything, exactly as today, so the page's own copy states what the default is rather
    than leaving an operator to infer it from an empty column.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    vendored WorkDo layout and holds zero `$slot` references, so a view in the component shape
    renders perfect chrome, HTTP 200 and an EMPTY content area.

    NOT TAILWIND. Bootstrap 5 plus `public/css/store-syria-ds.css`. Every string `__()`, no
    hard-coded direction and no directional margin, so the page mirrors with the locale.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-18, AND NOTHING IS DELETED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS THREE EXPLANATORY PARAGRAPHS AND THEN A FLAT LIST OF EQUAL-WEIGHT CARDS. It now
    follows the same register composition as the other operator surfaces
    (`tests/Unit/Ui/OperatorRegisterCompositionTest`): the design-system layer first and the premium
    operator layer second (order decides at equal specificity), a page subtitle, a ruled stats band
    whose three counts (accounts / limited / full) come straight from the rows the controller already
    handed this view and carry an explicit period, a work column beside a "What this screen is for"
    margin rail that holds the three teaching paragraphs DEMOTED from the top of the page — not
    deleted, which a diff that moves a hundred lines cannot tell from a deletion — and section
    captions outside the surfaces they introduce.

    THE LIST IS NOW GROUPED BY STATE, LIMITED FIRST. The accounts an operator opens this screen to
    act on are the limited ones; a flat list led with whichever account sorted first. The grouping
    reads off the same `$restrictions` map the per-card badge does, so a card is in exactly one group
    and the group it is in is the badge it already shows.

    THE `$areaLabels` MAP IS UNCHANGED AND STILL CLOSES AT `    ];`.
    `OperatorAreaCensusTest::test_every_grantable_area_is_labelled_on_this_screen()` extracts it with
    a regex anchored on that shape, so moving the block must not reindent its closing bracket.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Operator access') }}
@endsection

@section('page-subtitle')
    {{ __('Scope a Super Admin staff account to the platform areas it may open. An account with no limit set reaches everything.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Operator access') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    $areaLabels = [
        'analytics' => __('Platform analytics'),
        'revenue' => __('Platform revenue'),
        'resources' => __('Platform resources'),
        'operations' => __('Operations'),
        'stores' => __('Stores'),
        'decisions' => __('Decision queue'),
        'approvals' => __('Two-person approvals'),
        'verification' => __('Verification queue'),
        'support-access' => __('Support access'),
        'support-console' => __('Support console'),
        'incidents' => __('Incidents'),
        'maintenance' => __('Maintenance'),
        'feature-control' => __('Feature control'),
        'release-notes' => __('Release notes'),
        'site-content' => __('Official website content'),
        'documentation' => __('Documentation'),
        /* The three below were MISSING until 2026-12-13, and the fallback at the render
           site is `$areaLabels[$area] ?? $area`, so this screen printed the raw path
           segments `host-claims`, `security-log` and `staff` as checkbox labels and in
           the "Allowed:" line -- in BOTH languages, because a raw segment is not a
           translation key and never reaches the translator at all. Each label is the
           screen's OWN title, so the word on the box is the word on the screen it opens;
           all three keys already carried Arabic.
           A PHP comment and not a Blade one: this block is inside `@php`, where a Blade
           comment is a PHP syntax error. The delimiters are deliberately not written out
           here either -- CLAUDE.md records that Blade's comment pass is non-greedy over
           the whole file, so prose naming a delimiter is the census-reads-comments trap
           in its compiler form.
           `OperatorAreaCensusTest::test_every_grantable_area_is_labelled_on_this_screen()`
           asserts the set in both directions and asserts the Arabic. */
        'host-claims' => __('Domain claims'),
        'security-log' => __('Security log'),
        'staff' => __('Operator staff'),
        'plans' => __('Plans and plan coupons'),
        'payments' => __('Subscription payments and refunds'),
        $selfGoverning => __('Operator access'),
    ];

    /* Counts and the two groups, read off the rows the controller already handed this view.
       No query, no threshold: a null restriction is full access, anything else is limited. */
    $limitedOperators = [];
    $fullOperators = [];

    foreach ($operators as $operatorRow) {
        if (($restrictions[(int) $operatorRow->getKey()] ?? null) !== null) {
            $limitedOperators[] = $operatorRow;
        } else {
            $fullOperators[] = $operatorRow;
        }
    }

    $operatorCount = count($limitedOperators) + count($fullOperators);
    $limitedCount = count($limitedOperators);
    $fullCount = count($fullOperators);
@endphp

<div class="ss-scope ss-op">

    @if (session('error'))
        <div class="ss-alert ss-alert--danger" role="alert">{{ session('error') }}</div>
    @endif

    @if (session('success'))
        <div class="ss-alert ss-alert--success" role="status">{{ session('success') }}</div>
    @endif

    {{-- THE RULED HEAD. Three counts, no box, the shape of the operator roster before anything is
         read. Fail-open is the default, so "Full access" is normally the largest. --}}
    <x-ss.stats class="ss-op-band" :label="__('Operator staff access')">
        <x-ss.stat :label="__('Operator accounts')" :value="$operatorCount" :period="__('right now')"
                   :hint="__('Every Super Admin staff account. This screen can scope any of them except your own.')" />
        <x-ss.stat :label="__('Limited')" :value="$limitedCount" :period="__('right now')"
                   :hint="__('Accounts scoped to a set of areas — or to none, which is how a staff member is suspended without being deleted.')" />
        <x-ss.stat :label="__('Full access')" :value="$fullCount" :period="__('right now')"
                   :hint="__('Accounts with no limit set. The default: a new operator reaches the whole platform until scoped here.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{-- TWO EXPLICIT SECTIONS, LIMITED FIRST. Each is a real `<section>` with its own caption
                 so the composition census sees two heads and the page reads as a ruled document; the
                 per-account card is the one `@include`d partial so the markup is written once and the
                 two loops differ only in which collection they walk. --}}
            <section class="ss-op-section" aria-labelledby="ss-op-operator-access-limited">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-operator-access-limited">{{ __('Limited accounts') }}</h2>
                    <span class="ss-op-section__count">{{ count($limitedOperators) }}</span>
                </div>

                @forelse ($limitedOperators as $operator)
                    @include('iam.partials.operator-access-card', ['operator' => $operator])
                @empty
                    <x-ss.empty :title="__('Limited accounts')" :body="__('No account is limited. Every operator reaches the whole platform, which is the default.')" icon="users" />
                @endforelse
            </section>

            <section class="ss-op-section" aria-labelledby="ss-op-operator-access-full">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-operator-access-full">{{ __('Full-access accounts') }}</h2>
                    <span class="ss-op-section__count">{{ count($fullOperators) }}</span>
                </div>

                @forelse ($fullOperators as $operator)
                    @include('iam.partials.operator-access-card', ['operator' => $operator])
                @empty
                    <x-ss.empty :title="__('Full-access accounts')" :body="__('No account has full access right now.')" icon="users" />
                @endforelse
            </section>

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and the three rules that govern it. All three
             paragraphs were the first and widest thing on the page before this recompose; they are
             demoted, not deleted. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('An operator account with no limit set reaches every part of the platform. Choose the areas a staff account may open, and everything else is refused.') }}
                </p>
                <p class="ss-op-note__body">
                    {{ __('Only an operator with full access can change these limits, and nobody can change their own. The Operator access area itself can never be granted, so a limited account cannot widen itself.') }}
                </p>
                <p class="ss-op-note__body">
                    {{ __('These limits cover the platform screens. They do not cover the Lynomia integration or the Zid channel screens, which a limited account can still open.') }}
                </p>
            </div>
        </aside>
    </div>
</div>
@endsection
