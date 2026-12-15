@extends('layouts.app')

@section('page-title')
    {{ __('Withdrawal Requests') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('finance.index') }}">{{ __('Finance') }}</a>
    </li>

    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Withdrawal Requests') }}
    </li>
@endsection


@section('content')

<div class="card">

    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">

            <h5 class="mb-0">
                {{ __('Withdrawal Requests') }}
            </h5>

            <a href="{{ route('finance.index') }}"
               class="btn btn-sm btn-light">

                <i class="ti ti-arrow-left"></i>
                {{ __('Back to Finance') }}

            </a>

        </div>
    </div>


    <div class="card-body">

        <div class="table-responsive">

            <table class="table ss-table ss-table--stack align-middle">

                <thead>
                    <tr>
                        <th>#</th>
                        <th>{{ __('Store') }}</th>
                        <th>{{ __('Amount') }}</th>
                        <th>{{ __('Payment Method') }}</th>
                        <th>{{ __('Payment Details') }}</th>
                        <th>{{ __('Requested At') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th width="220">{{ __('Action') }}</th>
                    </tr>
                </thead>

                <tbody>

                    @forelse($withdrawals as $withdrawal)

                        <tr>

                            <td>
                                #{{ $withdrawal->id }}
                            </td>


                            <td>
                                Store #{{ $withdrawal->store_id }}
                            </td>


                            <td>
                                <strong>
                                    <span class="ss-money">{{ number_format($withdrawal->amount, 2) }}</span>
                                </strong>
                            </td>


                            <td>
                                {{ ucwords(str_replace('_', ' ', $withdrawal->payment_method)) }}
                            </td>


                            <td style="min-width: 220px;">

                                <div>
                                    {{ $withdrawal->payment_details }}
                                </div>

                                @if($withdrawal->store_note)

                                    <div class="small text-muted mt-1">
                                        <strong>{{ __('Store Note') }}:</strong>
                                        {{ $withdrawal->store_note }}
                                    </div>

                                @endif

                                @if($withdrawal->admin_note)

                                    <div class="small text-danger mt-1">
                                        <strong>{{ __('Admin Note') }}:</strong>
                                        {{ $withdrawal->admin_note }}
                                    </div>

                                @endif

                            </td>


                            <td>
                                @if($withdrawal->requested_at)
                                    {{-- J183. Was `->format('Y-m-d H:i')`; see finance/index. --}}
                                    {{ \App\Models\Utility::dateTimeFormat($withdrawal->requested_at) }}
                                @else
                                    -
                                @endif
                            </td>


                            <td>

                                @if($withdrawal->status === 'pending')

                                    <x-ss.status-badge tone="warning" :label="__('Pending')" />

                                @elseif($withdrawal->status === 'approved')

                                    <x-ss.status-badge tone="info" :label="__('Approved')" />

                                @elseif($withdrawal->status === 'paid')

                                    <x-ss.status-badge tone="success" :label="__('Paid')" />

                                @elseif($withdrawal->status === 'rejected')

                                    <x-ss.status-badge tone="danger" :label="__('Rejected')" />

                                @elseif($withdrawal->status === 'cancelled')

                                    <x-ss.status-badge tone="neutral" :label="__('Cancelled')" />

                                @endif

                            </td>


                            <td>

                                <div class="d-flex flex-wrap gap-2">


                                    {{-- Pending --}}
                                    @if($withdrawal->status === 'pending')

                                        <form method="POST"
                                              action="{{ route('finance.withdrawals.approve', $withdrawal->id) }}">

                                            @csrf

                                            <button type="submit"
                                                    class="btn btn-sm btn-success"
                                                    onclick="return confirm('{{ __('Approve this withdrawal request?') }}')">

                                                <i class="ti ti-check"></i>
                                                {{ __('Approve') }}

                                            </button>

                                        </form>


                                        <button type="button"
                                                class="btn btn-sm btn-danger"
                                                data-bs-toggle="modal"
                                                data-bs-target="#rejectWithdrawalModal{{ $withdrawal->id }}">

                                            <i class="ti ti-x"></i>
                                            {{ __('Reject') }}

                                        </button>

                                    @endif



                                    {{-- Approved --}}
                                    @if($withdrawal->status === 'approved')

                                        <form method="POST"
                                              action="{{ route('finance.withdrawals.pay', $withdrawal->id) }}">

                                            @csrf

                                            <button type="submit"
                                                    class="btn btn-sm btn-primary"
                                                    onclick="return confirm('{{ __('Confirm that this withdrawal has been paid?') }}')">

                                                <i class="ti ti-cash"></i>
                                                {{ __('Mark as Paid') }}

                                            </button>

                                        </form>


                                        <button type="button"
                                                class="btn btn-sm btn-danger"
                                                data-bs-toggle="modal"
                                                data-bs-target="#rejectWithdrawalModal{{ $withdrawal->id }}">

                                            <i class="ti ti-x"></i>
                                            {{ __('Reject') }}

                                        </button>

                                    @endif



                                    {{-- Final statuses --}}
                                    @if(
                                        in_array(
                                            $withdrawal->status,
                                            ['paid', 'rejected', 'cancelled']
                                        )
                                    )

                                        <span class="text-muted">
                                            {{ __('No actions available') }}
                                        </span>

                                    @endif

                                </div>


                                {{-- Reject Modal --}}
                                @if(in_array($withdrawal->status, ['pending', 'approved']))

                                    <div class="modal fade"
                                         id="rejectWithdrawalModal{{ $withdrawal->id }}"
                                         tabindex="-1">

                                        <div class="modal-dialog">

                                            <div class="modal-content">

                                                <form method="POST"
                                                      action="{{ route('finance.withdrawals.reject', $withdrawal->id) }}">

                                                    @csrf

                                                    <div class="modal-header">

                                                        <h5 class="modal-title">
                                                            {{ __('Reject Withdrawal') }}
                                                            #{{ $withdrawal->id }}
                                                        </h5>

                                                        <button type="button"
                                                                aria-label="{{ __('Close') }}"
                                                                class="btn-close"
                                                                data-bs-dismiss="modal">
                                                        </button>

                                                    </div>


                                                    <div class="modal-body">

                                                        <div class="alert alert-warning">

                                                            {{ __('The amount will be returned to the store available balance.') }}

                                                        </div>


                                                        <div class="mb-3">

                                                            <label class="form-label" for="rejectAdminNote{{ $withdrawal->id }}">
                                                                {{ __('Admin Note') }}
                                                            </label>

                                                            <textarea
                                                                name="admin_note"
                                                                id="rejectAdminNote{{ $withdrawal->id }}"
                                                                class="form-control"
                                                                rows="3"
                                                                required
                                                                maxlength="500"
                                                                placeholder="{{ __('Reason for rejection') }}"
                                                            ></textarea>
                                                            {{-- P4-F128: the handler now REQUIRES this note. Rejecting a
                                                                 withdrawal returns money to the merchant's wallet, and it
                                                                 used to be possible to do that with nothing recorded about
                                                                 why. Without this block a server-side refusal is a silent
                                                                 302 back to the list: the browser's `required` catches the
                                                                 ordinary case, the encoding rule does not.

                                                                 The id interpolates $withdrawal->id because this sits in a
                                                                 @forelse loop, and FinanceControlLabellingTest counts ids
                                                                 across two seeded rows and asserts none repeats. --}}
                                                            @error('admin_note')
                                                                <div class="text-danger small mt-1" role="alert">{{ $message }}</div>
                                                            @enderror

                                                        </div>

                                                    </div>


                                                    <div class="modal-footer">

                                                        <button type="button"
                                                                class="btn btn-secondary"
                                                                data-bs-dismiss="modal">

                                                            {{ __('Cancel') }}

                                                        </button>


                                                        {{-- P2.5 -- 1.04:1 IN DARK MODE, MEASURED, which is text you cannot see.
                                                             `.btn-danger` here computed `color: rgb(232, 234, 237)` --
                                                             near-white -- over `background: rgba(255, 174, 189, 0.41)`,
                                                             a pale pink. Its own `--bs-btn-color` is `#d80027`, so the
                                                             red never reached the text: THIS MODAL IS NESTED INSIDE A
                                                             `<td>` (:244), and the dark-mode table cascade
                                                             (`rgb(157, 163, 180)` down the whole ancestor chain) wins
                                                             over it. The sibling `.btn-danger` in `/finance`'s deduct
                                                             modal, outside any table, measured `rgb(26, 29, 35)` on the
                                                             same pink and passes -- same class, same theme, different
                                                             answer, which is what made this worth measuring rather than
                                                             reasoning about.
                                                             `.ss-btn--danger` pairs `--ss-danger` with `--ss-on-danger`
                                                             (store-syria-ds.css:867), so its foreground and background
                                                             flip TOGETHER and no cascade can separate them. Same repair,
                                                             same reason, as faq/edit.blade.php's delete control. --}}
                                                        <button type="submit"
                                                                class="ss-btn ss-btn--danger">

                                                            {{ __('Reject Withdrawal') }}

                                                        </button>

                                                    </div>

                                                </form>

                                            </div>

                                        </div>

                                    </div>

                                @endif

                            </td>

                        </tr>

                    @empty

                        <tr>
                            <td colspan="8"
                                class="text-center py-5">

                                {{ __('No withdrawal requests found.') }}

                            </td>
                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>


        <div class="mt-3">
            {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN HAS NO
                     TAILWIND. Measured 2026-12-01 on /warehouses/stock in dark mode: 1.21:1 and 3.07:1,
                     because Bootstrap shares `bg-white` and `border` with Tailwind so the paginator paints
                     a WHITE background in both themes while its text colour comes from the dark cascade.
                     `layouts.global-pagination` is the paginator five other admin screens already name.
                     `MerchantAdminPaginatorViewTest` is the census. --}}
                {{ $withdrawals->links('layouts.global-pagination') }}
        </div>

    </div>

</div>

@endsection