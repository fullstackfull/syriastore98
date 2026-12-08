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
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Domain claims') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Domain claims') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-1">{{ __('What this screen is for') }}</h2>

            <p class="ss-muted">
                {{ __('A host — a custom domain or a subdomain — is held by one store, and every other store is refused it. There is no expiry and no way for a merchant to reclaim one, so a host saved by the wrong store would lock its rightful owner out permanently. This is the only path that moves a claim.') }}
            </p>

            <p class="ss-stat__hint mb-0">
                {{ __('A merchant proving DNS control never takes a host from whoever holds it. Only this screen moves a claim, and every release is recorded with the previous holder, the new holder, your name, your reason and the time.') }}
            </p>
        </div>
    </div>
</div>

@if (session('error'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card" role="alert">
                <p class="mb-0">{{ session('error') }}</p>
            </div>
        </div>
    </div>
@endif

@if (session('success'))
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card" role="status">
                <p class="mb-0">{{ session('success') }}</p>
            </div>
        </div>
    </div>
@endif

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-3">{{ __('Every saved host claim') }}</h2>

            @if (count($claims) === 0)
                <p class="ss-muted mb-0">{{ __('No store has saved a custom domain or a subdomain.') }}</p>
            @else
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
                                    <th scope="row" dir="ltr">{{ $claim['host'] }}</th>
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
            @endif
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-1">{{ __('Release or transfer a claim') }}</h2>

            <p class="ss-muted">
                {{ __('Leave the new holder empty to release the host to nobody. Choosing a store transfers it: that store gets the host and it is switched on immediately, and the store will still be shown as never having proven DNS control until it does.') }}
            </p>

            <form method="POST" action="{{ route('platform.host-claims.release') }}" class="row g-3 mt-2">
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
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="ss-card">
            <h2 class="h5 mb-3">{{ __('What has been released before') }}</h2>

            @if ($trail->isEmpty())
                <p class="ss-muted mb-0">{{ __('No host claim has ever been released or transferred.') }}</p>
            @else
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
                                    <td>{{ $row->created_at }}</td>
                                    <td>
                                        {{ $row->action === \App\Services\HostClaimRelease::ACTION_TRANSFERRED
                                            ? __('Transferred')
                                            : __('Released') }}
                                    </td>
                                    <td dir="ltr">{{ $old['host'] ?? '' }}</td>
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
            @endif
        </div>
    </div>
</div>
@endsection
