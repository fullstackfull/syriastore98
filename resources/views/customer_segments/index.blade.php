@extends('layouts.app')

@section('page-title')
    {{ __('Customer Segments') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Customer Segments') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-004 -- ONE SCREEN FOR BOTH KINDS OF SEGMENT.

        A segment is a named set of this store's customers. A STATIC one is a list the merchant
        curates; a DYNAMIC one is a rule evaluated when it is read. They are listed together on
        purpose: they are one concept, and a second screen for "audiences" is how a product ends up
        with two half-features that disagree about what a segment is.

        THE COUNT IS COMPUTED, NEVER STORED, and for a dynamic segment it cannot be. A cached
        `member_count` column would be the thing that drifts, and a merchant reading a stale count
        against the list they can open is the defect.

        NOTHING HERE SENDS ANYTHING. Who may be messaged, how often and on what consent is MKT-007
        and the D8 consent work, whose enforcement is off by owner decision. A "send to segment"
        button here would route around that, so there is not one.
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('Your segments') }}</h2>

                    <p class="ss-muted">
                        {{ __('A segment is a named group of your customers. You can curate a list by hand, or describe a rule and let the group follow it.') }}
                    </p>

                    @if (count($segments) > 0)
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Your segments') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Name') }}</th>
                                        <th scope="col">{{ __('Kind') }}</th>
                                        <th scope="col">{{ __('Customers') }}</th>
                                        {{-- MKT-005: WHICH SEGMENTS SHOPPERS CAN SEE, on the list rather
                                             than one click in. A merchant must be able to tell at a glance
                                             which of their own labels is being shown to customers and
                                             under what name, because the two names are deliberately
                                             different and only one of them is public. --}}
                                        <th scope="col">{{ __('Shown to shoppers as') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($segments as $segment)
                                        <tr>
                                            <th scope="row">{{ $segment->name }}</th>
                                            <td>{{ __($kinds[$segment->kind] ?? $segment->kind) }}</td>
                                            <td>
                                                {{-- `ss-num` so the figure stays left-to-right on an Arabic page. --}}
                                                <span class="ss-num">{{ number_format($counts[$segment->id] ?? 0) }}</span>

                                                @if (in_array($segment->id, $staleRules, true))
                                                    {{-- A DYNAMIC SEGMENT WHOSE RULE NO LONGER PARSES matches nothing, and
                                                         a bare 0 would read as "no such customers" rather than "no rule".
                                                         The stored rule is re-sanitised on read against the vocabulary this
                                                         version knows, so a row written by a later version, restored from a
                                                         dump or edited by hand can arrive with nothing left. --}}
                                                    <span class="ss-stat__hint">{{ __('No rule is set, so this segment is empty.') }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($segment->tier_published && trim((string) $segment->tier_public_name) !== '')
                                                    <span class="ss-badge ss-badge--success">{{ $segment->tier_public_name }}</span>
                                                @else
                                                    {{-- NOT PUBLISHED IS THE DEFAULT AND IS SAID PLAINLY.
                                                         An empty cell would read as "not configured yet"
                                                         on a screen where the honest answer is that this
                                                         segment is private, which is the safe state. --}}
                                                    <span class="ss-stat__hint">{{ __('Not shown to shoppers') }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                <a href="{{ route('customer-segments.show', $segment->id) }}"
                                                   class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Open') }}</a>

                                                <form method="POST" action="{{ route('customer-segments.destroy', $segment->id) }}"
                                                      style="display:inline">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Delete') }}</button>
                                                </form>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p>{{ __('You have no segments yet.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{--
        THE TWO KINDS SHARE ONE FORM, and the rules are disclosed rather than hidden behind the
        choice: a merchant deciding which kind to make should be able to see what a rule can say.

        NO RULE SHIPS A NUMBER. Every value is one the merchant types -- "at least how many orders"
        is a marketing judgement, and this project does not invent those.
    --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('New segment') }}</h2>

                    <form method="POST" action="{{ route('customer-segments.store') }}" class="mt-2">
                        @csrf

                        <div class="row g-2 align-items-end">
                            <div class="col-sm-5">
                                {{-- The design system's required marker, `aria-hidden` because what
                                     announces the constraint to assistive technology is the control's
                                     own `required` attribute (`RequiredFieldMarkerTest`). --}}
                                <label class="ss-field__label" for="segment_name">{{ __('Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="segment_name" name="name" maxlength="60"
                                       placeholder="{{ __('e.g. Regular buyers') }}" required>
                            </div>

                            <div class="col-sm-4">
                                <label class="ss-field__label" for="segment_kind">{{ __('Kind') }}</label>
                                <select class="form-control" id="segment_kind" name="kind">
                                    @foreach ($kinds as $value => $words)
                                        <option value="{{ $value }}">{{ __($words) }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="col-sm-3">
                                <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Create') }}</button>
                            </div>
                        </div>

                        <fieldset class="mt-3">
                            <legend class="ss-field__label">{{ __('Rules (only used by a rule-based segment)') }}</legend>

                            <div class="row g-2">
                                @foreach ($rules as $ruleKey => $ruleSpec)
                                    <div class="col-sm-6">
                                        @if ($ruleSpec['value'] === null)
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" value="1"
                                                       id="rule_{{ $ruleKey }}" name="rules[{{ $ruleKey }}]">
                                                <label class="form-check-label" for="rule_{{ $ruleKey }}">
                                                    {{ __($ruleSpec['label']) }}
                                                </label>
                                            </div>
                                        @elseif ($ruleSpec['value'] === 'money')
                                            {{-- MKT-005. A spend threshold is an amount AND the currency it is in: a
                                                 number alone cannot say "500 what", so the two sit together and the
                                                 help names the single-currency limitation. `rules[min_spend][amount]`
                                                 and `[currency]` post as one nested array, which `SegmentDefinition`
                                                 reads back as the `{amount, currency}` pair it sanitises. --}}
                                            <label class="ss-field__label" for="rule_{{ $ruleKey }}_amount">
                                                {{ __($ruleSpec['label']) }}
                                            </label>
                                            <div class="d-flex gap-2">
                                                <input class="form-control ss-num" type="number" min="1" step="1"
                                                       id="rule_{{ $ruleKey }}_amount" name="rules[{{ $ruleKey }}][amount]"
                                                       placeholder="{{ __('Not used') }}"
                                                       aria-describedby="rule_{{ $ruleKey }}_help">
                                                <input class="form-control ss-cur-code" type="text" maxlength="3"
                                                       pattern="[A-Za-z]{3}" style="max-width: 7rem;"
                                                       id="rule_{{ $ruleKey }}_currency" name="rules[{{ $ruleKey }}][currency]"
                                                       placeholder="{{ __('e.g. USD') }}"
                                                       aria-label="{{ __('Currency code for the spend rule') }}"
                                                       aria-describedby="rule_{{ $ruleKey }}_help">
                                            </div>
                                            <span id="rule_{{ $ruleKey }}_help" class="ss-stat__hint">
                                                {{ __('Counts only spend in the one currency you name; spend in any other currency is not added in.') }}
                                            </span>
                                        @else
                                            <label class="ss-field__label" for="rule_{{ $ruleKey }}">
                                                {{ __($ruleSpec['label']) }}
                                            </label>
                                            <input class="form-control {{ $ruleSpec['value'] === 'int' ? 'ss-num' : '' }}"
                                                   type="{{ $ruleSpec['value'] === 'int' ? 'number' : 'date' }}"
                                                   @if ($ruleSpec['value'] === 'int') min="0" step="1" @endif
                                                   id="rule_{{ $ruleKey }}" name="rules[{{ $ruleKey }}]"
                                                   placeholder="{{ __('Not used') }}">
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>

                        <p class="ss-stat__hint mt-2">
                            {{ __('Rules you fill in all have to be true at once. A rule you leave blank is not used, and a rule-based segment needs at least one.') }}
                        </p>

                        <p class="ss-stat__hint">
                            {{ __('Orders are counted in this store only, and baskets bought as a guest are not counted towards a customer.') }}
                        </p>

                        {{--
                            MKT-005 / GAP-191 — THE MEMBERSHIP TIER. A segment becomes a tier a shopper can
                            see only when the merchant deliberately writes a name FOR SHOPPERS and switches
                            it on; the name above is the merchant's own and is never published, because the
                            owner has ruled that a shopper-facing surface must not disclose segment
                            definitions. The benefit sentence is the merchant's own words and is never
                            derived from a price list, which would disclose the pricing arrangement and,
                            on a shared screen, another customer's price.
                        --}}
                        <fieldset class="mt-3">
                            <legend class="ss-field__label">{{ __('Membership tier (optional)') }}</legend>

                            <div class="row g-2">
                                <div class="col-sm-4">
                                    <label class="ss-field__label" for="tier_public_name">{{ __('Name shoppers see') }}</label>
                                    <input class="form-control" type="text" id="tier_public_name" aria-describedby="tier_public_name-help" name="tier_public_name"
                                           maxlength="60" placeholder="{{ __('e.g. Gold members') }}">
                                    <x-ss.field-help for="tier_public_name">{{ __('Your own name for this group stays private. This is the one its members read.') }}</x-ss.field-help>
                                </div>

                                <div class="col-sm-5">
                                    <label class="ss-field__label" for="tier_benefit">{{ __('What this tier gives') }}</label>
                                    <input class="form-control" type="text" id="tier_benefit" aria-describedby="tier_benefit-help" name="tier_benefit"
                                           maxlength="255" placeholder="{{ __('e.g. Free delivery on every order.') }}">
                                    <x-ss.field-help for="tier_benefit">{{ __('Shown to members as you write it. It is a description only and does not change any price.') }}</x-ss.field-help>
                                </div>

                                <div class="col-sm-3">
                                    <label class="ss-field__label" for="tier_rank">{{ __('Order in the ladder') }}</label>
                                    <input class="form-control ss-num" type="number" id="tier_rank" aria-describedby="tier_rank-help" name="tier_rank"
                                           min="0" step="1" placeholder="{{ __('Higher wins') }}">
                                    <x-ss.field-help for="tier_rank">{{ __('A shopper who belongs to more than one tier is shown the one with the highest number.') }}</x-ss.field-help>
                                </div>
                            </div>

                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" value="1" name="tier_published" id="tier_published">
                                <label class="form-check-label" for="tier_published">
                                    {{ __('Show this tier to the shoppers in it') }}
                                </label>
                            </div>

                            <p class="ss-stat__hint">
                                {{ __('Shoppers never see the segment name you typed above, its kind or its rules — only the name and sentence you write here.') }}
                            </p>

                            {{-- SAYS WHERE THE TIER IS CHANGED LATER. This form is an upsert on the
                                 segment NAME, and it no longer writes the tier columns for a segment
                                 that already exists -- its fields are always blank, so doing so
                                 un-published tiers nobody meant to touch. A merchant who cannot find
                                 where to edit a published tier would reasonably retype the name here,
                                 which is exactly the path that used to clear it. --}}
                            <p class="ss-stat__hint">
                                {{ __('These apply when the segment is created. Open the segment to change or hide its tier later.') }}
                            </p>
                        </fieldset>

                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
