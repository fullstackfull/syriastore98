{{--
    ADM-002 / GAP-232 — STORE 360°: ONE STORE.
    =============================================================================================

    THE RECOVERED DECISION, VERBATIM: `مساحة Store 360° لمراجعة حالة كل متجر وإدارته من أنظمته
    الأصلية` — a Store 360° space to review the state of each store AND MANAGE IT FROM ITS OWN
    SYSTEMS. The last clause is why this screen ends in a list of doors rather than in a form: the
    state is read here, and management happens in the merchant's own screens, through the routes
    that already exist with the gates they already have.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape — `layouts/app.blade.php` holds
    zero `$slot` references, so the component shape renders perfect chrome, HTTP 200 and an EMPTY
    content area. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it.

    NOTHING HERE COMPUTES, COUNTS, SUMS OR FORMATS. Every figure comes from
    `App\Support\Operator\StoreThreeSixty::forStore()`.

    THE MONEY ROWS ARE NEVER ADDED TOGETHER, and this file must not be "improved" by totalling
    them: the amounts are in different currencies and converting them would need the exchange rate
    on each order's own date, which this schema does not record. One row per currency, no total,
    exactly as `platform/analytics` does it.

    BILINGUAL BY CONSTRUCTION: every string this file WRITES is `__()`, and direction comes from
    the layout's own `dir` -- there is no hard-coded direction and no directional margin here.
    `StoreThreeSixtyMessagesAreDeclaredTest` asserts every one of those keys is declared in
    `en.json` AND `ar.json` with real Arabic in the value, because `__()` returns its key and an
    undeclared sentence renders in English on the Arabic page.

    THE TWO THINGS THAT ARE NOT `__()` ARE DATA, AND SAYING SO BEATS AN OVERCLAIM. A support
    bucket's label is `support_tickets.status` as the database holds it -- the set is
    `SupportTicket::STATUSES`, which the model declares in English, and inventing Arabic for a free
    string column the vendored modules also write would be guessing at data rather than translating
    an interface. The money cells come from `MoneyText::amount()`, already formatted and already
    wrapped in a bidi isolate by the metric layer, which is what stops a negative rendering as
    "USD 20.00-" on an Arabic page.
--}}
@extends('layouts.app')

@section('page-title')
    {{ $facts['identity']['name'] }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('platform.stores.index') }}">{{ __('Store 360') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ $facts['identity']['name'] }}
    </li>
@endsection

@section('content')
{{-- IDENTITY. What this store is, and who answers for it. --}}
<div class="row mb-4">
    <div class="col-12">
        <x-ss.card :title="__('This store')">
            {{-- `P05-17` -- RESPONSIVE PREMIUM DASHBOARDS. Every figure table on this screen is on the
                 design system's own table vehicle: `.ss-table` for the typography and `.ss-table--stack` so
                 `observeStackedTables()` + `labelTableCells()` turn each row into a labelled card below the
                 breakpoint, instead of a 1,200px grid scrolling sideways inside a 316px wrapper. The wrapper
                 also carries `.ss-table-wrap`, whose `position: relative` is the containing block that
                 `.ss-visually-hidden`'s docblock requires of any new scrolling component holding one (GAP-378;
                 Bootstrap's own `.table-responsive` is deliberately left alone because the 70 vendored
                 modules' action dropdowns rely on escaping it -- there are none on this screen, which is why
                 it is safe here).

                 A LABEL/VALUE TABLE DOES NOT GET `--stack`: `labelTableCells()` reads a cell's label from
                 `thead tr`, and a table whose rows are `<th scope="row">` label + value has no column
                 headings, so stacking it would produce cards of unlabelled values. Pinned in both directions
                 by `tests/Unit/Ui/EveryTableIsOnATableVehicleTest`. --}}
            <div class="table-responsive ss-table-wrap">
                <table class="table ss-table">
                    <caption class="ss-visually-hidden">
                        {{ __('What this store is: its address, theme, language and whether its storefront is live.') }}
                    </caption>
                    <tbody>
                        <tr>
                            <th scope="row">{{ __('Address') }}</th>
                            <td>{{ $facts['identity']['slug'] }}</td>
                        </tr>
                        <tr>
                            <th scope="row">{{ __('Storefront') }}</th>
                            <td>
                                @if ($facts['identity']['is_active'])
                                    <x-ss.status-badge tone="success" :label="__('Active')" />
                                @else
                                    <x-ss.status-badge tone="neutral" :label="__('Inactive')" />
                                @endif
                            </td>
                        </tr>
                        <tr>
                            {{-- `Storefront theme`, not `Theme`: the vendored Arabic for
                                 the bare word is `الموضوع`, which means a topic. --}}
                            <th scope="row">{{ __('Storefront theme') }}</th>
                            <td>
                                {{ $facts['identity']['theme'] !== '' ? $facts['identity']['theme'] : __('Not set') }}
                                @if ($facts['identity']['theme'] === '')
                                    {{-- NOT COSMETIC. `config('theme.active')` is `stylique`, so a
                                         store with an empty `theme_id` renders STYLIQUE's views and
                                         not the fallback's — an operator reading "not set" as "the
                                         default" would be wrong about which four copies of
                                         `front_end/layouts/app.blade.php` are in play. --}}
                                    <span class="ss-field__hint d-block">
                                        {{ __('A store with no theme recorded still renders a theme: the platform default is used.') }}
                                    </span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">{{ __('Language') }}</th>
                            <td>{{ $facts['identity']['language'] !== '' ? $facts['identity']['language'] : __('Not set') }}</td>
                        </tr>
                        <tr>
                            <th scope="row">{{ __('Owner') }}</th>
                            <td>
                                @if ($facts['identity']['owner'] === null)
                                    <x-ss.status-badge tone="danger" :label="__('Owner record missing')" />
                                    <span class="ss-field__hint d-block">
                                        {{ __('This store has no owner account. Nothing on this screen can be managed from the merchant\'s own systems until that is resolved.') }}
                                    </span>
                                @else
                                    {{ $facts['identity']['owner']['name'] }}
                                    <span class="ss-field__hint d-block">{{ $facts['identity']['owner']['email'] }}</span>
                                    @unless ($facts['identity']['owner']['login_enabled'])
                                        <x-ss.status-badge tone="warning" :label="__('Sign-in disabled')" />
                                    @endunless
                                @endif
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-ss.card>
    </div>
</div>

{{-- SUBSCRIPTION. The store's SaaS state, which hangs off the OWNER and not off the store row. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Subscription') }}</h2>
        <p class="ss-muted">
            {{ __('A plan belongs to the merchant, not to one store. A merchant who owns several stores has one subscription covering all of them, so this block can read the same on two different stores.') }}
        </p>

        <x-ss.stats :label="__('Subscription')">
            <x-ss.stat :label="__('Plan')"
                       :value="$facts['subscription']['plan_name'] !== null && $facts['subscription']['plan_name'] !== '' ? $facts['subscription']['plan_name'] : __('None recorded')"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Subscription ends')"
                       :value="$facts['subscription']['expires_on'] ?: __('No end date recorded')"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Plan payments for this store')"
                       :value="$facts['subscription']['plan_orders']"
                       :period="__('All time')"
                       :href="route('plan.index')" />
            <x-ss.stat :label="__('Refunded plan payments')"
                       :value="$facts['subscription']['plan_orders_refunded']"
                       :period="__('All time')" />
            <x-ss.stat :label="__('Plan requests from this owner')"
                       :value="$facts['subscription']['owner_plan_requests']"
                       :period="__('All time')"
                       :href="route('plan-request.index')" />
        </x-ss.stats>

        <p class="ss-stat__hint">
            {{ __('Plan requests are recorded against the merchant and carry no store, so this figure covers every store the owner has.') }}
        </p>

        {{-- WHERE THE SUBSCRIPTION IS IN ITS LIFECYCLE, AND WHETHER THIS STORE CAN SELL.
             =========================================================================================
             The five figures above are the row as it sits in the table. This block is the answer to
             the two questions a support call actually asks -- "what state is this account in" and
             "why will my store not take orders" -- and NOT ONE SENTENCE IN IT IS COMPUTED HERE:
             `SubscriptionLifecycle` supplies the state and the selling consequence, `PlanEntitlements`
             the quota rows (the same authority the doors refuse with, so this screen cannot disagree
             with a live refusal), `SubscriptionCancellations` the stop request.

             THE INVOICE NUMBERS ARE NOT LINKS, ON PURPOSE. `subscription.invoice` is the MERCHANT's
             document door and it refuses a platform operator outright with a stated reason, so a
             link here would be an operator-facing control that answers 403 by design. The operator
             sees that the invoices exist, their numbers and their amounts; the document itself
             belongs to the merchant. --}}
        <x-ss.card :title="__('Subscription state')" class="mt-3">
            <dl class="ss-deflist">
                <dt class="ss-deflist__key">{{ __('State') }}</dt>
                <dd class="ss-deflist__val">
                    <x-ss.status-badge :tone="$facts['subscription']['state_tone']"
                                       :label="$facts['subscription']['state_label']" />
                </dd>

                <dt class="ss-deflist__key">{{ __('New selling') }}</dt>
                <dd class="ss-deflist__val">{{ $facts['subscription']['selling_sentence'] }}</dd>

                <dt class="ss-deflist__key">{{ __('Grace period after the end date') }}</dt>
                <dd class="ss-deflist__val">
                    @if ($facts['subscription']['grace_days'] === null)
                        {{ __('Not configured on this platform') }}
                    @else
                        {{ trans_choice('{1}:count day after the end date|[2,*]:count days after the end date', (int) $facts['subscription']['grace_days'], ['count' => $facts['subscription']['grace_days']]) }}
                    @endif
                </dd>

                @if ($facts['subscription']['stop_requested_at'])
                    <dt class="ss-deflist__key">{{ __('Merchant has asked not to renew') }}</dt>
                    <dd class="ss-deflist__val">
                        <span class="ss-num">{{ \Illuminate\Support\Str::before((string) $facts['subscription']['stop_requested_at'], ' ') }}</span>
                        @if ($facts['subscription']['stop_effective_at'])
                            <span class="d-block ss-muted">
                                {{ __('Takes effect :date', ['date' => \Illuminate\Support\Str::before((string) $facts['subscription']['stop_effective_at'], ' ')]) }}
                            </span>
                        @endif
                    </dd>
                @endif
            </dl>

            @if ($facts['subscription']['new_selling_restricted'] === true)
                <x-ss.attention :title="__('This store cannot take new orders')" severity="danger">
                    <x-ss.attention-item :count="1"
                        :text="__('The subscription ended and the grace period has passed. A renewal, or a new plan on the merchant\'s own plan screen, restores selling — nothing on this screen changes it.')" />
                </x-ss.attention>
            @endif
        </x-ss.card>

        {{-- WHAT THE PLAN ALLOWS AGAINST WHAT THE MERCHANT USES. Every row restates "x of y" as
             text beside the bar: colour and a bar length alone fail WCAG 1.4.1. `-1` is the
             unlimited sentinel and gets no bar, because a bar needs a denominator; a null limit is
             a cap this platform cannot read and says so rather than reading as unlimited. --}}
        @if ($facts['subscription']['quotas'] !== [])
            <x-ss.card :title="__('Plan limits and usage')" class="mt-3">
                <div class="ss-table-wrap">
                    <table class="table ss-table ss-table--stack mb-0">
                        <caption class="visually-hidden">
                            {{ __('What the merchant\'s plan allows and what they are using of it') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Limit') }}</th>
                                <th scope="col">{{ __('Used') }}</th>
                                <th scope="col">{{ __('Allowed') }}</th>
                                <th scope="col">{{ __('State') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($facts['subscription']['quotas'] as $row)
                                <tr>
                                    <th scope="row" data-label="{{ __('Limit') }}">{{ $row['label'] }}</th>
                                    <td data-label="{{ __('Used') }}">
                                        @if ($row['used'] === null)
                                            {{ __('Not recorded') }}
                                        @else
                                            <span class="ss-num">{{ rtrim(rtrim(number_format($row['used'], 2, '.', ''), '0'), '.') }}</span>
                                            @if ($row['unit'])
                                                <span>{{ $row['unit'] }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td data-label="{{ __('Allowed') }}">
                                        @if ($row['unlimited'])
                                            {{ __('Unlimited') }}
                                        @elseif ($row['limit'] === null)
                                            {{ __('Not recorded') }}
                                        @else
                                            <span class="ss-num">{{ rtrim(rtrim(number_format($row['limit'], 2, '.', ''), '0'), '.') }}</span>
                                            @if ($row['unit'])
                                                <span>{{ $row['unit'] }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td data-label="{{ __('State') }}">
                                        @if ($row['limit'] === null || $row['used'] === null)
                                            <x-ss.status-badge tone="neutral" :label="__('Not recorded')" />
                                        @elseif ($row['unlimited'])
                                            <x-ss.status-badge tone="success" :label="__('Unlimited')" />
                                        @elseif ($row['exhausted'])
                                            <x-ss.status-badge tone="danger" :label="__('Full')" />
                                        @else
                                            <x-ss.status-badge tone="success" :label="__('Room left')" />
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-stat__hint mt-2">
                    {{ __('These are the same figures the platform itself checks when the merchant adds a store, a product or a staff account, so a row reading Full is a refusal the merchant is already seeing.') }}
                </p>

                @if ($facts['subscription']['plan_modules'] !== [])
                    <p class="mb-0 mt-2">
                        <span class="ss-muted">{{ __('Features in this plan') }}:</span>
                        @foreach ($facts['subscription']['plan_modules'] as $module)
                            <x-ss.chip :label="$module" />
                        @endforeach
                    </p>
                @endif
            </x-ss.card>
        @endif

        {{-- THE PLATFORM'S OWN INVOICES TO THIS MERCHANT. Nothing is summed across currencies and
             the code is printed beside every amount -- the rule `SAAS-007` set for the revenue
             screen, which applies at least as strongly to a document. --}}
        <x-ss.card :title="__('Subscription invoices')" class="mt-3">
            @if ($facts['subscription']['invoices'] === [])
                <x-ss.empty :title="__('No invoices issued to this merchant')"
                    :body="__('An invoice is issued for each settled plan payment. A merchant who has never completed a paid purchase has none, and opening this screen does not create one.')" />
            @else
                <div class="ss-table-wrap">
                    <table class="table ss-table ss-table--stack mb-0">
                        <caption class="visually-hidden">
                            {{ __('Invoices the platform has issued to this merchant') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Invoice number') }}</th>
                                <th scope="col">{{ __('Issued') }}</th>
                                <th scope="col">{{ __('Plan') }}</th>
                                <th scope="col">{{ __('Total paid') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($facts['subscription']['invoices'] as $invoice)
                                <tr>
                                    <th scope="row" data-label="{{ __('Invoice number') }}">
                                        <span class="ss-num">{{ $invoice['number'] }}</span>
                                    </th>
                                    <td data-label="{{ __('Issued') }}">
                                        <span class="ss-num">{{ \Illuminate\Support\Str::before((string) $invoice['issued_at'], ' ') }}</span>
                                    </td>
                                    <td data-label="{{ __('Plan') }}">{{ $invoice['plan_name'] }}</td>
                                    <td data-label="{{ __('Total paid') }}">
                                        <span class="ss-num">{{ number_format((float) $invoice['net_amount'], 2) }}</span>
                                        <span>{{ $invoice['currency_code'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-stat__hint mt-2">
                    @if ($facts['subscription']['invoice_count'] > count($facts['subscription']['invoices']))
                        {{ __('Showing the :shown most recent of :total invoices. The merchant sees every one on their own subscription page.', ['shown' => count($facts['subscription']['invoices']), 'total' => $facts['subscription']['invoice_count']]) }}
                    @else
                        {{ __('The invoice document itself belongs to the merchant and opens only on their own subscription page.') }}
                    @endif
                </p>
            @endif
        </x-ss.card>
    </div>
</div>

{{-- ORDERS. Lifecycle only; the money question is answered by its own block below. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-3">{{ __('Orders') }}</h2>

        <x-ss.stats :label="__('Orders')">
            <x-ss.stat :label="__('Orders in this store')"
                       :value="$facts['orders']['total']"
                       :period="__('All time')" />
            @foreach ($facts['orders']['by_status'] as $bucket)
                <x-ss.stat :label="$bucket['label']"
                           :value="$bucket['orders']"
                           :period="__('All time')" />
            @endforeach
        </x-ss.stats>

        @if ($facts['orders']['unclassified'] > 0)
            {{-- A NON-ZERO HERE IS A FINDING, NOT PADDING. The buckets above are the nine states
                 `App\Support\Api\OrderStatusContract` declares; anything else is a row whose
                 lifecycle column holds NULL or a value no screen in the product can name. It is
                 rendered rather than folded into a bucket because folding it is how it would
                 never be fixed. --}}
            <x-ss.attention severity="warning" :title="__('Orders in an unrecognised state')">
                <x-ss.attention-item :count="$facts['orders']['unclassified']"
                                     :text="__('orders in this store hold a status the product cannot name. They are counted in the total above and in none of the states.')" />
            </x-ss.attention>
        @endif
    </div>
</div>

{{-- MONEY. One row per currency and no total. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Order value') }}</h2>
        <p class="ss-muted">
            {{ __('What shoppers ordered from this store, one row per currency. The rows are not added together: they are different currencies and this schema records no exchange rate for an order\'s own date.') }}
        </p>

        @if ($facts['money']['rows'] === [])
            <p>{{ __('Not available') }}</p>
        @else
            <div class="table-responsive ss-table-wrap">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Order value in this store, one row per currency. The rows are not added together.') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Currency') }}</th>
                            <th scope="col">{{ __('Ordered') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($facts['money']['rows'] as $row)
                            <tr>
                                <th scope="row">{{ $row['currency'] }}</th>
                                <td>{{ $row['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- THE METRIC'S OWN CAVEATS, never a sentence this screen invented. --}}
        @foreach ($facts['money']['caveats'] as $caveat)
            <p class="ss-stat__hint">{{ $caveat }}</p>
        @endforeach
    </div>
</div>

{{-- CATALOGUE AND SHOPPERS. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-3">{{ __('Catalogue and shoppers') }}</h2>

        <x-ss.stats :label="__('Catalogue and shoppers')">
            <x-ss.stat :label="__('Products')"
                       :value="$facts['catalogue']['products']"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Published products')"
                       :value="$facts['catalogue']['active']"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Out of stock')"
                       :value="$facts['catalogue']['out_of_stock']"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Categories')"
                       :value="$facts['catalogue']['categories']"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Shoppers registered')"
                       :value="$facts['shoppers']['customers']"
                       :period="__('Now')" />
            <x-ss.stat :label="__('Carts left open')"
                       :value="$facts['shoppers']['open_carts']"
                       :period="__('Now')" />
        </x-ss.stats>

        <p class="ss-stat__hint">
            {{ __('Only a product whose stock is tracked can be out of stock. A product that does not track stock is counted in neither figure.') }}
        </p>
    </div>
</div>

{{-- SUPPORT. --}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-3">{{ __('Support') }}</h2>

        <x-ss.stats :label="__('Support')">
            <x-ss.stat :label="__('Tickets in this store')"
                       :value="$facts['support']['tickets']"
                       :period="__('All time')" />
            @foreach ($facts['support']['by_status'] as $bucket)
                <x-ss.stat :label="$bucket['status']"
                           :value="$bucket['tickets']"
                           :period="__('All time')" />
            @endforeach
        </x-ss.stats>

        @if ($facts['support']['unclassified'] > 0)
            <x-ss.attention severity="warning" :title="__('Tickets in an unrecognised state')">
                <x-ss.attention-item :count="$facts['support']['unclassified']"
                                     :text="__('tickets in this store hold a status the product cannot set. They are counted in the total above and in none of the states.')" />
            </x-ss.attention>
        @endif
    </div>
</div>

{{--
    THE DOORS — the `من أنظمته الأصلية` half of ADM-002.

    EVERY ENTRY IS AN EXISTING ROUTE WITH ITS EXISTING GATE. Nothing here is a new capability:
    `login.with.admin` still runs `$this->authorize('impersonate', $user)`, and `plan.upgrade`
    still refuses a non-operator in its own handler. What the 360° adds is that they are all in one
    place, for one store, beside the state that made the operator want them.
--}}
<div class="row mb-4">
    <div class="col-12">
        <h2 class="h5 mb-1">{{ __('Manage this store from its own systems') }}</h2>
        <p class="ss-muted">
            {{ __('These open the merchant\'s own screens. Nothing on this page edits the store itself, so what you change is changed where the merchant would change it.') }}
        </p>

        @if ($facts['doors'] === [])
            <x-ss.empty :title="__('No systems to open')"
                        :body="__('Every door needs an owner account, and this store has none recorded.')"
                        icon="door-off" />
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($facts['doors'] as $door)
                    <li class="mb-3">
                        <a class="ss-link" href="{{ $door['url'] }}">{{ $door['label'] }}</a>
                        <span class="ss-field__hint d-block">{{ $door['hint'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
@endsection
