@extends('layouts.app')

{{--
    D4 / D-29.4 — the review surface for a collected payment that has no order.

    IT SHOWS AND IT DOES NOT ACT, and that is the design. The owner's decision forbids declaring a
    capture successful, creating an order, releasing the replay claim or moving stock without
    gateway evidence, and states that a merchant's own statement is not evidence. So there is no
    form, no button and no action column on this page — an empty action column would invite
    somebody to fill it in.

    Every string goes through __() so Arabic and English both read correctly, and the layout
    inherits the shared RTL/LTR direction rather than setting its own.
--}}

@section('page-title')
    {{ __('Payments Awaiting Review') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('finance.index') }}">{{ __('Finance') }}</a>
    </li>

    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Payments Awaiting Review') }}
    </li>
@endsection

@section('content')

<div class="card">

    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">

            <h5 class="mb-0">
                {{ __('Payments Awaiting Review') }}
            </h5>

            <a href="{{ route('finance.index') }}" class="btn btn-sm btn-light">
                {{ __('Back to Finance') }}
            </a>

        </div>
    </div>

    <div class="card-body">

        <p class="ss-muted">
            {{ __('These payments were collected but no order was recorded against them. They need to be checked with the payment provider before anything is settled.') }}
        </p>

        @if (! $tableIsAvailable)
            {{-- The honest empty state. An absent table is not "nothing to review". --}}
            <div class="alert alert-warning" role="status">
                {{ __('The payment reference record is not installed on this environment, so this list cannot be complete. An empty list here is not evidence that nothing needs review.') }}
            </div>
        @endif

        @if ($captures->isEmpty())
            <div class="ss-empty-state" role="status">
                <p class="mb-0">{{ __('No payments are awaiting review.') }}</p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table ss-table">
                    <caption class="visually-hidden">
                        {{ __('Payments collected with no order recorded against them') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Payment Provider') }}</th>
                            {{--
                                `F8` of the third independent financial review: this read
                                "Provider Reference", and since `P01-D2`'s durable replay claim
                                that is FALSE for two of the three shapes that reach this column.
                                A gateway that sends no reference of its own is keyed on the
                                server's own checkout id (`checkout:<uuid>`), and a reference too
                                long for the column is keyed on a digest (`sha1:<...>`). Calling
                                all three "Provider Reference" tells the merchant to look for a
                                value on the gateway's dashboard that is not there.

                                "Payment reference" is true of all three and still says what the
                                column is FOR -- the thing you quote when chasing a capture. The
                                shapes are self-describing in the value, which is why the prefix
                                exists.
                            --}}
                            <th scope="col">{{ __('Payment reference') }}</th>
                            <th scope="col">{{ __('Amount') }}</th>
                            <th scope="col">{{ __('Status') }}</th>
                            <th scope="col">{{ __('First Seen') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($captures as $capture)
                            <tr>
                                <td>{{ $capture['gateway'] }}</td>
                                <td><code>{{ $capture['reference'] }}</code></td>
                                <td><span class="ss-money">{{ $capture['amount'] }}</span></td>
                                <td>
                                    {{-- "Needs follow-up", which D-29.4 asks for by name. Never "paid". --}}
                                    {{-- The removed `text-dark` was the A-05 interaction, not decoration: `.text-dark` (style.css:9420) and `.bg-warning` (:9504) are equal specificity and both !important, so the later `.bg-warning` won in light mode at 1.68:1, while the shipped A-05 rule beat it in dark. Do not reinstate it on the DS badge. --}}
                                    <x-ss.status-badge tone="warning" :label="__('Needs follow-up')" />
                                </td>
                                <td>{{ $capture['seen_at'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <p class="ss-muted mt-3 mb-0">
                {{ __('Nothing on this page changes an order, a payment status or stock. Settling one of these requires confirmation from the payment provider.') }}
            </p>
        @endif

    </div>

</div>

@endsection
