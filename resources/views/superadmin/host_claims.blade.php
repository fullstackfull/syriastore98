{{--
    `P01-LEDGER-SEC-32` (d) — THE OPERATOR'S HOST-CLAIM RELEASE PATH. Owner decision `D4`.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    vendored WorkDo layout and has zero `$slot` references, so the component shape renders perfect
    chrome, HTTP 200 and an EMPTY content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on
    it because the failure is otherwise invisible.

    NOT TAILWIND — Blade plus the vendored Bootstrap 5 theme plus `public/css/store-syria-ds.css`;
    `@vite` is in zero views and there is no `public/build`, so a utility class would not paint.

    THE SCREEN IS DESTRUCTIVE AND SAYS SO BEFORE THE FORM, not after it. Releasing a claim takes a
    merchant's domain away from them, so the form requires a reason and an explicit ownership
    acknowledgement, both of which `D4` names: the platform cannot verify ownership on the
    operator's behalf, so what it can do is make them assert that they did, on a record that keeps
    their name against it.

    COLOUR NEVER CARRIES MEANING ALONE (WCAG 1.4.1): "Live" and "Not verified" are words, and the
    badge's tone only repeats them. Hosts and tokens are `dir="ltr"` so an Arabic page does not
    reorder a DNS name.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-16, AND THE REASON IS A MEASUREMENT
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS FOUR IDENTICAL FULL-WIDTH BOXES AND ITS SECTION HEADINGS WERE PRINTED ON THEIR
    OWN BORDERS. Both halves were measured in Chromium as `operator@example.test`, not judged:

      * `.ss-card` carries NO padding of its own — the padding lives on `.ss-card__body`, which
        `<x-ss.card>` supplies and a hand-written `<div class="ss-card">` does not. Probed here:
        `padding: 0px 0px 0px 0px` on all four cards, first child inset **1px**, which is the
        border. So "What this screen is for" sat ON the rule above it. Thirty-four first-party
        views carry the same shape, 88 elements in all; this screen held the most of any.
      * Across the 47 declared operator surfaces, FOUR carried a summary band and TEN put the
        primary action in the page header. This screen had neither, so the first thing an operator
        saw was the longest paragraph on the page and the state of the register was below it.

    THE STRUCTURE IS THE CONTENT'S, NOT A STYLE. A host claim is a REGISTER: an append-only record
    with a current state, so it is laid out as a ruled ledger — a band of figures at the head with
    no box at all (`components/ss/stats.blade.php`: *"Measures get no card"*), a wide entries
    column, and a narrow margin rail, ruled off by a single hairline, holding the teaching copy
    that used to be the biggest element here. NOTHING IS DELETED: every sentence that was on this
    screen is still on it, demoted rather than removed, because on an expert surface the record
    outranks the explanation of the record. The one card left is the FORM, which is right: a
    bounded surface suits a thing you act on and not a thing you read.

    The figures below are COUNTS OF ROWS ALREADY ON THIS PAGE, not measurements — `$claims` and
    `$trail` come from the controller and nothing here queries, rounds or judges. Each carries an
    explicit period because `<x-ss.stat>` requires one and a count with no period is the commonest
    way a screen misleads.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Domain claims') }}
@endsection

@section('page-subtitle')
    {{ __('One host is held by one store, with no expiry. This screen is the only path that moves a claim.') }}
@endsection

{{-- THE PRIMARY ACTION IN THE PAGE HEADER, where this screen had none. It is an anchor to the form
     rather than a second form: the release has to carry a reason and an acknowledgement, so a
     header button that submitted anything would be the wrong promise. Verb first, and it names what
     happens when it is used. --}}
@section('action-button')
    <a class="ss-btn ss-btn--primary" href="#release-a-claim">{{ __('Release or transfer a claim') }}</a>
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Domain claims') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    /* Counts of the rows the controller already handed this view. No query, no rounding, no
       threshold: `live` and `proven` are the same booleans the table below prints in words. */
    $claimsHeld = count($claims);
    $claimsLive = count(array_filter($claims, fn ($claim) => (bool) $claim['live']));
    $claimsUnproven = count(array_filter(
        $claims,
        fn ($claim) => $claim['challenge_required'] && ! $claim['proven']
    ));
@endphp

<div class="ss-scope ss-op">

    {{-- `.ss-alert`, NOT a bare `<div class="ss-card">`. The card was unpadded (this file's header
         records the measurement) and said nothing about which outcome it was carrying; the alert is
         padded, tinted per outcome and keeps an accent bar on the reading-start edge, which mirrors
         with the page because it is `border-inline-start`. `role` is unchanged, so what a screen
         reader is told is exactly what it was told before. --}}
    @if (session('error'))
        <div class="ss-alert ss-alert--danger" role="alert">
            <div class="ss-alert__content">
                <p class="ss-alert__body">{{ session('error') }}</p>
            </div>
        </div>
    @endif

    @if (session('success'))
        <div class="ss-alert ss-alert--success" role="status">
            <div class="ss-alert__content">
                <p class="ss-alert__body">{{ session('success') }}</p>
            </div>
        </div>
    @endif

    {{-- THE RULED HEAD. Four figures, no box, the state of the register before anything is read. --}}
    <x-ss.stats class="ss-op-band" :label="__('What this register holds')">
        <x-ss.stat :label="__('Hosts claimed')" :value="$claimsHeld" :period="__('right now')"
                   :hint="__('One row per custom domain or subdomain a store has saved.')" />
        <x-ss.stat :label="__('Serving traffic')" :value="$claimsLive" :period="__('right now')"
                   :hint="__('Saved and switched on. The rest are held but not serving.')" />
        <x-ss.stat :label="__('DNS never proven')" :value="$claimsUnproven" :period="__('right now')"
                   :hint="__('Claims that need DNS control and have never demonstrated it. Holding a host does not require proving it.')" />
        <x-ss.stat :label="__('Releases recorded')" :value="$trail->count()" :period="__('the 50 most recent')"
                   :hint="__('Every release and transfer is kept. This screen shows the latest fifty.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            <section class="ss-op-section" aria-labelledby="ss-op-claims">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-claims">{{ __('Every saved host claim') }}</h2>
                    <span class="ss-op-section__count">{{ $claimsHeld }}</span>
                </div>

                @if ($claimsHeld === 0)
                    <x-ss.empty icon="world"
                                :title="__('No store has saved a custom domain or a subdomain.')"
                                :body="__('When a merchant saves one it appears here, with who holds it and whether it is serving.')" />
                @else
                    <div class="ss-op-entries">
                        <div class="ss-table-wrap">
                            <table class="table ss-table ss-table--stack mb-0">
                                <caption class="ss-visually-hidden">{{ __('Host claims, their holders and their verification state') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Host') }}</th>
                                        <th scope="col">{{ __('Kind') }}</th>
                                        <th scope="col">{{ __('Held by') }}</th>
                                        <th scope="col">{{ __('Serving') }}</th>
                                        <th scope="col">{{ __('DNS control') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($claims as $claim)
                                        <tr>
                                            <th scope="row" dir="ltr" class="ss-op-machine">{{ $claim['host'] }}</th>
                                            <td>{{ $claim['name'] === 'domains' ? __('Custom domain') : __('Subdomain') }}</td>
                                            <td>
                                                {{ $claim['store_name'] !== '' ? $claim['store_name'] : __('Unknown store') }}
                                                <span class="ss-field__hint d-block">{{ __('Store') }} #{{ $claim['store_id'] }}</span>
                                            </td>
                                            <td>
                                                @if ($claim['live'])
                                                    <span class="ss-badge ss-badge--success">
                                                        <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Live') }}
                                                    </span>
                                                @else
                                                    <span class="ss-badge ss-badge--info">
                                                        <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Saved, switched off') }}
                                                    </span>
                                                @endif
                                            </td>
                                            <td>
                                                @if (! $claim['challenge_required'])
                                                    <span class="ss-muted">{{ __('Not applicable') }}</span>
                                                @elseif ($claim['proven'])
                                                    <span class="ss-badge ss-badge--success">
                                                        <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Proven') }}
                                                    </span>
                                                @else
                                                    <span class="ss-badge ss-badge--warning">
                                                        <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Never proven') }}
                                                    </span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </section>

            <section class="ss-op-section" id="release-a-claim" aria-labelledby="ss-op-release">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-release">{{ __('Release or transfer a claim') }}</h2>
                </div>

                {{-- THE ONE CARD ON THIS SCREEN, and it is a form. `<x-ss.card>` rather than a
                     hand-written `<div class="ss-card">`, which is what put the old heading on its
                     own border: the component supplies the `.ss-card__body` that carries the
                     padding. --}}
                <x-ss.card>
                    {{-- NO CARD TITLE: the section caption above already names this block, and a
                         second heading saying the same thing in a smaller size is the duplicate
                         `<h2>` that makes a heading outline unreadable. --}}
                    <p class="ss-muted">
                        {{ __('Leave the new holder empty to release the host to nobody. Choosing a store transfers it: that store gets the host and it is switched on immediately, and the store will still be shown as never having proven DNS control until it does.') }}
                    </p>

                    <form method="POST" action="{{ route('platform.host-claims.release') }}" class="row g-3">
                        @csrf

                        <div class="col-md-5">
                            <label class="ss-field__label" for="claim_host">{{ __('Host') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="text" id="claim_host" name="host" dir="ltr"
                                   maxlength="255" required aria-required="true" value="{{ old('host') }}"
                                   placeholder="acme.com">
                        </div>

                        <div class="col-md-3">
                            <label class="ss-field__label" for="claim_name">{{ __('Kind') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="form-control" id="claim_name" name="name" required aria-required="true">
                                <option value="domains" @selected(old('name') !== 'subdomain')>{{ __('Custom domain') }}</option>
                                <option value="subdomain" @selected(old('name') === 'subdomain')>{{ __('Subdomain') }}</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="ss-field__label" for="claim_to_store">{{ __('New holder') }}</label>
                            <select class="form-control" id="claim_to_store" name="to_store_id">
                                <option value="">{{ __('Release to nobody') }}</option>
                                @foreach ($stores as $store)
                                    <option value="{{ $store->id }}" @selected((string) old('to_store_id') === (string) $store->id)>
                                        {{ $store->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-12">
                            <label class="ss-field__label" for="claim_reason">{{ __('Reason') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <textarea class="form-control" id="claim_reason" name="reason" rows="3"
                                      maxlength="500" required aria-required="true">{{ old('reason') }}</textarea>
                            <span class="ss-field__hint d-block">
                                {{ __('This is stored in the audit log exactly as you write it. Say how ownership was established, not just that it was.') }}
                            </span>
                        </div>

                        <div class="col-12">
                            {{-- THE MARKER IS NOT DECORATION AND THIS ONE SHIPPED WITHOUT IT. The field is
                                 `required` -- `D4`'s "after verifying ownership" is what it stands for -- and
                                 `RequiredFieldMarkerTest` caught it carrying no marker. It now carries both:
                                 the asterisk, which is `aria-hidden`, AND `aria-required="true"`, because a
                                 constraint has to be announced as well as drawn. --}}
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" value="1" id="claim_verified"
                                       name="verified_ownership" required aria-required="true">
                                <label class="form-check-label" for="claim_verified">
                                    {{ __('I have verified who owns this host outside this screen.') }}
                                </label><span class="ss-label__required" aria-hidden="true">*</span>
                            </div>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Record and move the claim') }}</button>
                        </div>
                    </form>
                </x-ss.card>
            </section>

        </div>

        {{-- THE MARGIN RAIL. Every sentence here was on the screen before, in the box that used to
             be the first and largest thing on it. Reference material beside the record, not in
             front of it. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('A host — a custom domain or a subdomain — is held by one store, and every other store is refused it. There is no expiry and no way for a merchant to reclaim one, so a host saved by the wrong store would lock its rightful owner out permanently. This is the only path that moves a claim.') }}
                </p>
            </div>

            <div>
                <h2 class="ss-op-note__title">{{ __('What a release records') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('A merchant proving DNS control never takes a host from whoever holds it. Only this screen moves a claim, and every release is recorded with the previous holder, the new holder, your name, your reason and the time.') }}
                </p>
            </div>
        </aside>
    </div>

    {{-- THE TRAIL RUNS FULL WIDTH, OUTSIDE THE SPLIT, AND THAT IS A MEASUREMENT RATHER THAN A
         PREFERENCE. With it inside the entries column the six-column record was clipped at the
         wrapper's edge at 1440px -- captured, then moved. The rail annotates the part of the screen
         an operator ACTS on; the history below it is the page's closing record and wants the page's
         full measure. --}}
        <section class="ss-op-section" aria-labelledby="ss-op-trail">
            <div class="ss-op-section__head">
                <h2 class="ss-op-section__title" id="ss-op-trail">{{ __('What has been released before') }}</h2>
                <span class="ss-op-section__count">{{ $trail->count() }}</span>
            </div>

            @if ($trail->isEmpty())
                <x-ss.empty icon="history"
                            :title="__('No host claim has ever been released or transferred.')"
                            :body="__('Every move made from this screen is recorded here, with who made it and why.')" />
            @else
                <div class="ss-op-entries">
                    <div class="ss-table-wrap">
                        <table class="table ss-table ss-table--stack mb-0">
                            <caption class="ss-visually-hidden">{{ __('Host claim releases and transfers') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('When') }}</th>
                                    <th scope="col">{{ __('What') }}</th>
                                    <th scope="col">{{ __('Host') }}</th>
                                    <th scope="col">{{ __('Previous holder') }}</th>
                                    <th scope="col">{{ __('New holder') }}</th>
                                    <th scope="col">{{ __('Reason') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($trail as $row)
                                    @php
                                        $old = is_array($row->old_values) ? $row->old_values : [];
                                        $new = is_array($row->new_values) ? $row->new_values : [];
                                    @endphp
                                    <tr>
                                        <td class="ss-op-machine">{{ $row->created_at }}</td>
                                        <td>
                                            {{ $row->action === \App\Services\HostClaimRelease::ACTION_TRANSFERRED
                                                ? __('Transferred')
                                                : __('Released') }}
                                        </td>
                                        <td dir="ltr" class="ss-op-machine">{{ $old['host'] ?? '' }}</td>
                                        <td>
                                            {{ $old['previous_holder_store_name'] ?? '' }}
                                            <span class="ss-field__hint d-block">{{ __('Store') }} #{{ $old['previous_holder_store_id'] ?? '' }}</span>
                                        </td>
                                        <td>
                                            @if (is_array($new['new_holder'] ?? null))
                                                {{ $new['new_holder']['store_name'] ?? '' }}
                                                <span class="ss-field__hint d-block">{{ __('Store') }} #{{ $new['new_holder']['store_id'] ?? '' }}</span>
                                            @else
                                                <span class="ss-muted">{{ __('Nobody') }}</span>
                                            @endif
                                        </td>
                                        <td>{{ $new['reason'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </section>
</div>
@endsection
