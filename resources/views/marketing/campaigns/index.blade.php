@extends('layouts.app')

@section('page-title')
    {{ __('Campaigns') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Campaigns') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P05-09 -- THE CAMPAIGN LIST.

        THE FOUR FIGURES PER ROW ARE THE ONES THE SEND RECORDED, not a live count: a campaign's
        result is a fact about a moment, and a figure recomputed later would change as customers
        come and go. A row still sending shows no figures at all rather than partial ones, because a
        partial figure that looks final is the thing the honesty requirement exists to stop.

        "EXCLUDED" AND "FAILED" ARE TWO COLUMNS AND NOT ONE. The first is the product working
        correctly and the second is it not working, and a merchant reading them on one line draws
        the wrong conclusion in both directions.
    --}}

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <h2 class="h5 mb-1">{{ __('Campaigns') }}</h2>
                            <p class="ss-muted mb-0">
                                {{ __('A message you write once and send to a group of your customers. Only people who have agreed to receive offers are ever included.') }}
                            </p>
                        </div>

                        @if ($available)
                            <a href="{{ route('marketing.campaigns.create') }}"
                               class="ss-btn ss-btn--primary">{{ __('Write a campaign') }}</a>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if (! $available)
        <div class="row mb-4">
            <div class="col-12">
                <div class="ss-card">
                    <div class="ss-card__body">
                        <h2 class="h5 mb-1">{{ __('Campaigns are not available in this installation.') }}</h2>
                        <p class="ss-muted mb-0">
                            {{ __('The tables this feature needs have not been created here. Nothing is lost and nothing is sent; the screen will work as soon as they are.') }}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    @elseif ($campaigns->total() === 0)
        <div class="row mb-4">
            <div class="col-12">
                <div class="ss-card">
                    <div class="ss-card__body ss-card__body--flush">
                        <x-ss.empty
                            :title="__('No campaigns yet')"
                            :body="__('Write your first campaign, preview who would receive it, then send it or schedule it for later.')" />
                    </div>
                </div>
            </div>
        </div>
    @else
        <div class="row mb-4">
            <div class="col-12">
                <div class="ss-card">
                    <div class="ss-card__body">
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Campaigns') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Name') }}</th>
                                        <th scope="col">{{ __('Audience') }}</th>
                                        <th scope="col">{{ __('Status') }}</th>
                                        <th scope="col">{{ __('Sent') }}</th>
                                        <th scope="col">{{ __('Excluded') }}</th>
                                        <th scope="col">{{ __('Failed') }}</th>
                                        <th scope="col">{{ __('Action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($campaigns as $row)
                                        @php($rowStatus = \App\Support\Marketing\CampaignStatus::tryFromStored($row->status))
                                        <tr>
                                            <th scope="row">{{ $row->name }}</th>
                                            <td>
                                                {{ $row->segment_name_at_send ?? __('Everyone who has agreed to receive offers') }}
                                            </td>
                                            <td>
                                                <x-ss.status-badge :tone="$rowStatus->tone()" :label="__($rowStatus->label())" />

                                                @if ($rowStatus === \App\Support\Marketing\CampaignStatus::Scheduled && $row->scheduled_at)
                                                    <span class="ss-stat__hint">
                                                        {{ __('Due :when', ['when' => \Illuminate\Support\Carbon::parse($row->scheduled_at)->toDayDateTimeString()]) }}
                                                    </span>
                                                @endif
                                            </td>

                                            @if ($rowStatus === \App\Support\Marketing\CampaignStatus::Sent)
                                                <td><span class="ss-num">{{ number_format($row->sent_count) }}</span></td>
                                                <td><span class="ss-num">{{ number_format($row->excluded_count) }}</span></td>
                                                <td><span class="ss-num">{{ number_format($row->failed_count) }}</span></td>
                                            @else
                                                {{-- NOT ZEROES. A campaign that has not run has no result, and three zeroes
                                                     would read as "it ran and reached nobody". --}}
                                                <td colspan="3" class="ss-muted">{{ __('Not sent yet') }}</td>
                                            @endif

                                            <td>
                                                <a href="{{ route('marketing.campaigns.show', $row->id) }}"
                                                   class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Open') }}</a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{ $campaigns->links('layouts.global-pagination') }}
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection
