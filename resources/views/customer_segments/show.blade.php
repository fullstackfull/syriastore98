@extends('layouts.app')

@section('page-title')
    {{ $segment->name }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('customer-segments.index') }}">{{ __('Customer Segments') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $segment->name }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-004 -- ONE SEGMENT, ITS MEMBERS AND HOW THEY GOT THERE.

        THE SCREEN SAYS WHICH KIND IT IS AND WHAT THAT MEANS. A merchant who cannot tell a curated
        list from a rule cannot tell why somebody is in it, and for a rule-based segment the answer
        changes under them as customers order: that is correct behaviour and it has to be stated, or
        it reads as a bug.
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ $segment->name }}</h2>

                    <p class="ss-muted">{{ __($kinds[$segment->kind] ?? $segment->kind) }}</p>

                    {{--
                        MKT-005 / GAP-191 — WHAT THE SHOPPERS IN THIS SEGMENT ARE TOLD, on the screen that
                        shows what the segment IS. The two names are deliberately different: the heading
                        above is the merchant's own and never leaves the panel, and the one below is the
                        only thing a shopper reads. Printing them side by side is how a merchant can check
                        that, rather than having to remember which is which.
                    --}}
                    @if ($segment->tier_published && trim((string) $segment->tier_public_name) !== '')
                        <p>
                            <span class="ss-badge ss-badge--success">{{ __('Shown to shoppers as') }}: {{ $segment->tier_public_name }}</span>
                        </p>

                        @if (trim((string) $segment->tier_benefit) !== '')
                            <p class="ss-stat__hint">{{ __('They are told') }}: {{ $segment->tier_benefit }}</p>
                        @else
                            <p class="ss-stat__hint">{{ __('No benefit sentence is set, so shoppers see the tier name alone.') }}</p>
                        @endif
                    @else
                        <p class="ss-stat__hint">{{ __('Not shown to shoppers') }}</p>
                    @endif

                    {{--
                        MKT-005 / GAP-191 — THE TIER IS EDITED WHERE IT IS SHOWN, and this form is the
                        only way a published tier comes back OFF a storefront. Before it existed the only
                        way to stop showing a tier was to delete the segment, which also destroys its
                        members and its rule: "publishing is reversible" cannot be left to a delete
                        button. The create form's upsert deliberately no longer writes these columns,
                        because its inputs are always blank and re-saving a rule silently cleared them.

                        THE FIELDS ARE PREFILLED FROM THE ROW, which is what makes a blank field mean
                        "clear this" here and not "I was not asked". That is the whole difference between
                        this form and the one on the create screen.
                    --}}
                    <form method="POST" action="{{ route('customer-segments.tier.update', $segment->id) }}"
                          class="mt-3">
                        @csrf

                        <fieldset>
                            <legend class="ss-field__label">{{ __('Membership tier (optional)') }}</legend>

                            <div class="row g-2">
                                <div class="col-sm-4">
                                    <label class="ss-field__label" for="tier_public_name">{{ __('Name shoppers see') }}</label>
                                    <input class="form-control" type="text" id="tier_public_name" aria-describedby="tier_public_name-help" name="tier_public_name"
                                           maxlength="60" placeholder="{{ __('e.g. Gold members') }}"
                                           value="{{ old('tier_public_name', $segment->tier_public_name) }}">
                                    <x-ss.field-help for="tier_public_name">{{ __('Your own name for this group stays private. This is the one its members read.') }}</x-ss.field-help>
                                </div>

                                <div class="col-sm-5">
                                    <label class="ss-field__label" for="tier_benefit">{{ __('What this tier gives') }}</label>
                                    <input class="form-control" type="text" id="tier_benefit" aria-describedby="tier_benefit-help" name="tier_benefit"
                                           maxlength="255" placeholder="{{ __('e.g. Free delivery on every order.') }}"
                                           value="{{ old('tier_benefit', $segment->tier_benefit) }}">
                                    <x-ss.field-help for="tier_benefit">{{ __('Shown to members as you write it. It is a description only and does not change any price.') }}</x-ss.field-help>
                                </div>

                                <div class="col-sm-3">
                                    <label class="ss-field__label" for="tier_rank">{{ __('Order in the ladder') }}</label>
                                    <input class="form-control ss-num" type="number" id="tier_rank" aria-describedby="tier_rank-help" name="tier_rank"
                                           min="0" step="1" placeholder="{{ __('Higher wins') }}"
                                           value="{{ old('tier_rank', (int) $segment->tier_rank) }}">
                                    <x-ss.field-help for="tier_rank">{{ __('A shopper who belongs to more than one tier is shown the one with the highest number.') }}</x-ss.field-help>
                                </div>
                            </div>

                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" value="1" name="tier_published"
                                       id="tier_published" @checked(old('tier_published', $segment->tier_published))>
                                <label class="form-check-label" for="tier_published">
                                    {{ __('Show this tier to the shoppers in it') }}
                                </label>
                            </div>

                            <p class="ss-stat__hint">
                                {{ __('Clear the box and save to stop showing this tier. The wording you wrote is kept.') }}
                            </p>

                            <button type="submit" class="ss-btn ss-btn--secondary mt-2">{{ __('Save tier') }}</button>
                        </fieldset>
                    </form>

                    @if ($segment->isDynamic())
                        {{-- `rule()`, NOT `definition()`. There is no `definition()` method: the model
                             declares `rule()`, and the column is `definition`. Eloquent forwards an
                             unknown method to the query builder, so this line was
                             `BadMethodCallException: Call to undefined method
                             App\Models\CustomerSegment::definition()` -- measured, HTTP 500, on a
                             merchant's OWN dynamic segment with APP_DEBUG off. The screen was therefore
                             unreachable for every segment the dynamic-rule engine exists to produce.

                             `CustomerSegment::rule()`'s own docblock predicted exactly this ("would have
                             been a 500 on a merchant screen") and renamed the model; this call site kept
                             the old name. The screen's own test drove the show route only at ANOTHER
                             store's id, which the handler refuses before rendering, so nothing opened the
                             view. Pinned by
                             `VipTierSegmentRuleTest::test_a_merchant_can_open_their_own_dynamic_segment`. --}}
                        @php($active = $segment->rule()->rules())

                        @if (count($active) > 0)
                            <ul>
                                @foreach ($active as $ruleKey => $ruleValue)
                                    <li>
                                        {{ __($rules[$ruleKey]['label'] ?? $ruleKey) }}@if ($ruleValue !== true):
                                            {{-- MKT-005. The `min_spend` rule's value is a `{amount, currency}`
                                                 pair, not a scalar, so it is printed as "500 USD" rather than fed
                                                 to `{{ }}` as an array (which is an "Array to string" error on the
                                                 one screen a merchant opens to read their tier). Every other rule's
                                                 value is a scalar and prints unchanged. --}}
                                            <span class="ss-num">@if (is_array($ruleValue)){{ $ruleValue['amount'] ?? '' }} {{ $ruleValue['currency'] ?? '' }}@else{{ $ruleValue }}@endif</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>

                            <p class="ss-stat__hint">
                                {{ __('This list is worked out when you open it, so it changes as your customers order.') }}
                            </p>
                        @else
                            <p class="ss-stat__hint">
                                {{ __('No rule is set, so this segment is empty. Create it again with at least one rule.') }}
                            </p>
                        @endif
                    @else
                        <p class="ss-stat__hint">
                            {{ __('This is a list you curate. Add or remove a customer and nothing else changes it.') }}
                        </p>

                        <form method="POST" action="{{ route('customer-segments.members.add', $segment->id) }}"
                              class="row g-2 align-items-end mt-2">
                            @csrf

                            <div class="col-sm-5">
                                <label class="ss-field__label" for="member_customer_id">{{ __('Customer ID') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                {{-- An ID and not a name, for now: a customer picker over a real store's
                                     customer list is its own surface, and a free-text name search that
                                     matched two people would add the wrong one silently. The id is
                                     re-resolved inside this store, so one that names another store's
                                     customer does not resolve. --}}
                                <input class="form-control ss-num" type="number" min="1" step="1"
                                       id="member_customer_id" name="customer_id" required>
                            </div>

                            <div class="col-sm-3">
                                <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Add') }}</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        {{ __('Customers') }}
                        (<span class="ss-num">{{ number_format($customers->total()) }}</span>)
                    </h2>

                    @if ($customers->total() > 0)
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Customers in this segment') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Name') }}</th>
                                        <th scope="col">{{ __('Email') }}</th>
                                        @unless ($segment->isDynamic())
                                            <th scope="col">{{ __('Action') }}</th>
                                        @endunless
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($customers as $customer)
                                        <tr>
                                            <th scope="row">{{ trim($customer->first_name.' '.$customer->last_name) }}</th>
                                            <td>{{ $customer->email }}</td>
                                            @unless ($segment->isDynamic())
                                                <td>
                                                    <form method="POST"
                                                          action="{{ route('customer-segments.members.remove', $segment->id) }}">
                                                        @csrf
                                                        @method('DELETE')
                                                        <input type="hidden" name="customer_id" value="{{ $customer->id }}">
                                                        <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Remove') }}</button>
                                                    </form>
                                                </td>
                                            @endunless
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN HAS NO
                         TAILWIND. Measured 2026-12-01 on /warehouses/stock in dark mode: 1.21:1 and 3.07:1,
                         because Bootstrap shares `bg-white` and `border` with Tailwind so the paginator paints
                         a WHITE background in both themes while its text colour comes from the dark cascade.
                         `layouts.global-pagination` is the paginator five other admin screens already name.
                         `MerchantAdminPaginatorViewTest` is the census. --}}
                    {{ $customers->links('layouts.global-pagination') }}
                    @else
                        <p>{{ __('No customer is in this segment.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
