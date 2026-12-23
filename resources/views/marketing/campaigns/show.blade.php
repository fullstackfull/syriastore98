@extends('layouts.app')

@section('page-title')
    {{ $campaign->name }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.campaigns.index') }}">{{ __('Campaigns') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $campaign->name }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P05-09 -- ONE CAMPAIGN: THE MESSAGE, THE AUDIENCE, THE RESULT, AND EVERY RECIPIENT.

        THE RECIPIENT TABLE SHOWS MASKED ADDRESSES BECAUSE IT HOLDS NO OTHERS. The migration's own
        docblock gives the reason: a per-recipient outcome table carrying real addresses would be
        the exported mailing list the guide article calls the commonest way a small shop loses its
        customers' data, readable by every staff member holding `Manage Campaigns`.

        A FAILURE IS LABELLED AS NOT A REFUSAL, in words, on the row. Those are the two things a
        merchant must not confuse, and the sentence is the one the outcome vocabulary carries so
        that the screen and the data cannot disagree about it.
    --}}

    <div class="row mb-4">
        <div class="col-12 col-lg-7">
            <div class="ss-card">
                <div class="ss-card__body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <h2 class="h5 mb-1">{{ $campaign->name }}</h2>
                            <p class="ss-muted mb-0">
                                {{ __('Audience') }}:
                                {{ $campaign->segment_name_at_send ?? __('Everyone who has agreed to receive offers') }}
                            </p>
                        </div>

                        <x-ss.status-badge :tone="$status->tone()" :label="__($status->label())" />
                    </div>

                    <h3 class="h6 mt-3 mb-1">{{ __('Subject') }}</h3>
                    <p class="mb-2">{{ $campaign->subject }}</p>

                    <h3 class="h6 mt-3 mb-1">{{ __('Message') }}</h3>
                    {{--
                        `e()` FIRST AND THEN `nl2br`, written as one expression so the order cannot be
                        edited apart. The reverse order is a stored-XSS sink: `nl2br` on raw input
                        inserts real tags that `e()` would then only escape its own breaks around.
                    --}}
                    <div class="ss-muted">{!! nl2br(e($campaign->body)) !!}</div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('What happened') }}</h2>

                    @if ($status === \App\Support\Marketing\CampaignStatus::Sent)
                        <x-ss.stat
                            :label="__('Sent')"
                            :value="number_format($counts['sent'])"
                            :period="$campaign->finished_at ? \Illuminate\Support\Carbon::parse($campaign->finished_at)->toDayDateTimeString() : __('this campaign')"
                            :hint="__('Messages this shop handed to its mail server. That is not the same as delivered, which no shop can promise.')" />

                        <x-ss.stat
                            :label="__('Excluded')"
                            :value="number_format($counts['excluded'])"
                            :period="__('this campaign')"
                            :hint="__('People deliberately left out. This is the product working correctly, not a failure.')" />

                        <x-ss.stat
                            :label="__('Failed')"
                            :value="number_format($counts['failed'])"
                            :period="__('this campaign')"
                            :hint="__('Messages that could not be sent at all. This is not a consent refusal.')" />

                        @if (count($exclusions) > 0)
                            <h3 class="h6 mt-3 mb-1">{{ __('Who was left out, and why') }}</h3>

                            <ul class="list-unstyled mb-0">
                                @foreach ($exclusions as $reason => $count)
                                    <li>
                                        <span class="ss-num">{{ number_format($count) }}</span>
                                        &mdash; {{ __(\App\Support\Marketing\CampaignOutcome::explain($reason)) }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @else
                        {{-- NO FIGURES AT ALL, rather than zeroes: a campaign that has not run has no
                             result, and three zeroes read as "it ran and reached nobody". --}}
                        <p class="ss-muted mb-0">{{ __('This campaign has not been sent, so there is nothing to report yet.') }}</p>
                    @endif
                </div>
            </div>

            @if ($status->isSendable())
                <div class="ss-card mt-3">
                    <div class="ss-card__body">
                        <h2 class="h5 mb-1">{{ __('Send or schedule') }}</h2>

                        <form method="POST" action="{{ route('marketing.campaigns.send', $campaign->id) }}" class="mt-2">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Send now') }}</button>
                            <p class="ss-field__hint">
                                {{ __('Sends immediately to everyone in the audience who has agreed to receive offers.') }}
                            </p>
                        </form>

                        <form method="POST" action="{{ route('marketing.campaigns.schedule', $campaign->id) }}" class="mt-3">
                            @csrf
                            <label class="ss-field__label" for="scheduled_at">{{ __('Or send it later') }}</label>
                            <input class="form-control" type="datetime-local" id="scheduled_at" aria-describedby="scheduled_at-help" name="scheduled_at"
                                   value="{{ $campaign->scheduled_at ? \Illuminate\Support\Carbon::parse($campaign->scheduled_at)->format('Y-m-d\TH:i') : '' }}">
                            <p class="ss-field__hint" id="scheduled_at-help">
                                {{ __('Times are read in the shop\'s own clock, :zone.', ['zone' => config('app.timezone')]) }}
                            </p>
                            <button type="submit" class="ss-btn ss-btn--secondary mt-2">{{ __('Schedule') }}</button>
                        </form>

                        <form method="POST" action="{{ route('marketing.campaigns.cancel', $campaign->id) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Cancel this campaign') }}</button>
                        </form>
                    </div>
                </div>
            @endif
        </div>
    </div>

    @if ($recipients->total() > 0)
        <div class="row mb-4">
            <div class="col-12">
                <div class="ss-card">
                    <div class="ss-card__body">
                        <h2 class="h5 mb-1">{{ __('Every recipient') }}</h2>
                        <p class="ss-muted">
                            {{ __('Addresses are shown partly hidden. This shop does not keep a second copy of them here.') }}
                        </p>

                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Every recipient') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Contact') }}</th>
                                        <th scope="col">{{ __('Outcome') }}</th>
                                        <th scope="col">{{ __('Why') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($recipients as $recipient)
                                        <tr>
                                            <th scope="row">{{ $recipient->contact_mask ?? __('No email address') }}</th>
                                            <td>
                                                @if ($recipient->outcome === \App\Support\Marketing\CampaignOutcome::SENT)
                                                    <x-ss.status-badge tone="success" :label="__('Sent')" />
                                                @elseif ($recipient->outcome === \App\Support\Marketing\CampaignOutcome::FAILED)
                                                    <x-ss.status-badge tone="danger" :label="__('Failed')" />
                                                @else
                                                    <x-ss.status-badge tone="neutral" :label="__('Excluded')" />
                                                @endif
                                            </td>
                                            <td class="ss-muted">
                                                {{ $recipient->reason ? __(\App\Support\Marketing\CampaignOutcome::explain($recipient->reason)) : '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{ $recipients->links('layouts.global-pagination') }}
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection
