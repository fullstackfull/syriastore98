{{--
    `P01-LEDGER-SEC-32` (c) — THE MERCHANT'S DNS-CONTROL CHALLENGE. Owner decision `D-07`.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no `public/build`,
    so a utility class written here would simply not paint. (The STOREFRONT is different and loads
    a runtime Tailwind — this is the admin.)

    BILINGUAL BY CONSTRUCTION: every string is `__()`, so it reads in Arabic or English, and
    direction (RTL/LTR) comes from the layout's own `dir` rather than from anything here. The two
    values a merchant must copy — the record NAME and the record VALUE — are deliberately marked
    `dir="ltr"`: a DNS name and a token are not Arabic text, and in an RTL page a bidirectional
    run would reorder the dots and make what they copy wrong. That is a correctness fix, not
    styling.

    COLOUR NEVER CARRIES MEANING ALONE (WCAG 1.4.1): every status badge also states its status in
    words, so the "verified" and "not verified" rows are distinguishable in greyscale, in dark
    mode, and to a reader who cannot see the tone at all.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Domain verification') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Domain verification') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Prove that this domain is yours') }}</h2>

                <p class="ss-muted">
                    {{ __('Before a custom domain can be switched on for your store, add a TXT record to its DNS and verify it here. This is what stops someone else from pointing your domain at their store, and it is also what stops them from reserving yours.') }}
                </p>

                <p class="ss-stat__hint mb-0">
                    {{ __('Your own subdomain on this platform needs no verification: we publish that name ourselves.') }}
                </p>
            </div>
        </div>
    </div>
</div>

@if (session('error'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card" role="alert">
                <div class="ss-card__body">
                    <p class="mb-0">{{ session('error') }}</p>
                </div>
            </div>
        </div>
    </div>
@endif

@if (session('success'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card" role="status">
                <div class="ss-card__body">
                    <p class="mb-0">{{ session('success') }}</p>
                </div>
            </div>
        </div>
    </div>
@endif

<div class="row">
    <div class="col-12">
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-3">{{ __('Your custom domains') }}</h2>

                @if (count($hosts) === 0)
                    {{-- THE EMPTY STATE SAYS WHAT TO DO, because arriving here with nothing saved is the
                         commonest first visit and a blank table would read as a fault. --}}
                    <p class="ss-muted mb-0">
                        {{ __('You have not saved a custom domain yet. Save it on your store settings screen first, then come back here for the DNS record to add.') }}
                    </p>
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table ss-table--stack mb-0">
                            <caption class="ss-visually-hidden">{{ __('Custom domains and their verification state') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Domain') }}</th>
                                    <th scope="col">{{ __('Status') }}</th>
                                    <th scope="col">{{ __('DNS record to add') }}</th>
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($hosts as $host)
                                    <tr>
                                        <th scope="row" dir="ltr">{{ $host['host'] }}</th>
                                        <td>
                                            @if (! $host['required'])
                                                <span class="ss-badge ss-badge--info">
                                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('No verification needed') }}
                                                </span>
                                            @elseif ($host['proven'])
                                                <span class="ss-badge ss-badge--success">
                                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Verified') }}
                                                </span>
                                            @else
                                                <span class="ss-badge ss-badge--warning">
                                                    <span class="ss-badge__dot" aria-hidden="true"></span>{{ __('Not verified yet') }}
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($host['required'])
                                                <div class="ss-field__hint">{{ __('Type') }}: <span dir="ltr">TXT</span></div>
                                                <div class="ss-field__hint">
                                                    {{ __('Name') }}:
                                                    <code dir="ltr">{{ $host['record_name'] }}</code>
                                                </div>
                                                <div class="ss-field__hint">
                                                    {{ __('Value') }}:
                                                    <code dir="ltr">{{ $host['record_value'] }}</code>
                                                </div>
                                            @else
                                                <span class="ss-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="ss-table__actions">
                                            @if ($host['required'])
                                                <form method="POST" action="{{ route('domain.verification.verify') }}">
                                                    @csrf
                                                    <input type="hidden" name="host" value="{{ $host['host'] }}">
                                                    <button type="submit" class="ss-btn ss-btn--primary">
                                                        {{ $host['proven'] ? __('Check again') : __('Verify now') }}
                                                    </button>
                                                </form>
                                            @else
                                                <span class="ss-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <p class="ss-stat__hint mt-3 mb-0">
                        {{ __('DNS changes can take up to an hour to be visible. If the check fails, wait and try again — your record is not lost and the value above does not change.') }}
                    </p>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
