@extends('layouts.app')

@section('page-title')
    {{ __('Write a campaign') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.overview') }}">{{ __('Marketing') }}</a></li>
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('marketing.campaigns.index') }}">{{ __('Campaigns') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Write a campaign') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P05-09 -- THE COMPOSER, AND THE PREVIEW THAT TELLS THE TRUTH ABOUT IT.

        ONE FORM WITH TWO BUTTONS. "Preview" re-renders this page with the audience counted and
        nothing saved; "Save as draft" stores it. They post to different routes but carry the same
        fields, so a merchant never loses what they typed -- the trap the recovery-queue form avoids
        by showing raw stored values rather than filtered ones.

        THE PREVIEW FIGURES COME FROM THE SAME OBJECT THE SEND USES. That is the point of having a
        preview at all: a count computed another way is a count that can disagree with what happens.

        THE BODY IS PLAIN TEXT AND THE FIELD SAYS SO. Every character is escaped on the way into the
        email, so there is no markup path from this box to a recipient's mail client. A rich-text
        campaign body means accepting the sanitiser's content model on a new surface and judging it
        in a real browser again, which is a separate decision.
    --}}

    @if (! $available)
        <div class="row mb-4">
            <div class="col-12">
                <div class="ss-card">
                    <div class="ss-card__body">
                        <h2 class="h5 mb-1">{{ __('Campaigns are not available in this installation.') }}</h2>
                        <p class="ss-muted mb-0">{{ __('The tables this feature needs have not been created here.') }}</p>
                    </div>
                </div>
            </div>
        </div>
    @else
        @if (isset($errors) && $errors->any())
            <div class="row mb-3">
                <div class="col-12">
                    <x-ss.error-summary :errors="$errors" />
                </div>
            </div>
        @endif

        <form method="POST" action="{{ route('marketing.campaigns.store') }}" id="ss-campaign-form">
            @csrf

            <div class="row mb-4">
                <div class="col-12 col-lg-7">
                    <div class="ss-card">
                        <div class="ss-card__body">
                            <h2 class="h5 mb-1">{{ __('Your message') }}</h2>

                            <div class="mt-3">
                                <label class="ss-field__label" for="campaign_name">{{ __('Campaign name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="campaign_name" aria-describedby="campaign_name-help" name="name"
                                       maxlength="{{ \App\Support\Marketing\Campaigns::MAX_NAME }}"
                                       value="{{ old('name', $draft['name']) }}"
                                       placeholder="{{ __('e.g. Spring offer') }}" required>
                                <p class="ss-field__hint" id="campaign_name-help">{{ __('Only you see this. It is how you will find the campaign later.') }}</p>
                            </div>

                            <div class="mt-3">
                                <label class="ss-field__label" for="campaign_subject">{{ __('Subject') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" id="campaign_subject" aria-describedby="campaign_subject-help" name="subject"
                                       maxlength="{{ \App\Support\Marketing\Campaigns::MAX_SUBJECT }}"
                                       value="{{ old('subject', $draft['subject']) }}" required>
                                <p class="ss-field__hint" id="campaign_subject-help">{{ __('This is the line your customer sees before they open anything.') }}</p>
                            </div>

                            <div class="mt-3">
                                <label class="ss-field__label" for="campaign_body">{{ __('Message') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <textarea class="form-control" id="campaign_body" aria-describedby="campaign_body-help" name="body" rows="12"
                                          maxlength="{{ \App\Support\Marketing\Campaigns::MAX_BODY }}" required>{{ old('body', $draft['body']) }}</textarea>
                                <p class="ss-field__hint" id="campaign_body-help">
                                    {{ __('Plain text. Leave a blank line between paragraphs. Your shop name and a way to unsubscribe are added for you.') }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-lg-5">
                    <div class="ss-card">
                        <div class="ss-card__body">
                            <h2 class="h5 mb-1">{{ __('Who receives it') }}</h2>

                            <div class="mt-3">
                                <label class="ss-field__label" for="campaign_segment">{{ __('Audience') }}</label>
                                <select class="form-control" id="campaign_segment" aria-describedby="campaign_segment-help" name="segment_id">
                                    @foreach ($segments as $value => $label)
                                        <option value="{{ $value }}" @selected((string) old('segment_id', $draft['segment_id']) === (string) $value)>{{ __($label) }}</option>
                                    @endforeach
                                </select>
                                <p class="ss-field__hint" id="campaign_segment-help">
                                    {{ __('Segments come from the customer segments screen. Whichever you choose, only people who have agreed to receive offers are included.') }}
                                </p>
                            </div>

                            <div class="mt-3 d-flex flex-wrap gap-2">
                                {{--
                                    `formaction` SO ONE FORM CAN POST TO TWO HANDLERS and the typed text
                                    survives either. A second form would duplicate every field and the
                                    two copies would drift, which is the shape this project records for
                                    duplicated figures and duplicated option builders alike.
                                --}}
                                <button type="submit" class="ss-btn ss-btn--secondary"
                                        formaction="{{ route('marketing.campaigns.preview') }}">{{ __('Preview the audience') }}</button>

                                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save as draft') }}</button>
                            </div>

                            <p class="ss-stat__hint mt-2">
                                {{ __('Previewing sends nothing and saves nothing.') }}
                            </p>
                        </div>
                    </div>

                    @if ($preview !== null)
                        <div class="ss-card mt-3">
                            <div class="ss-card__body">
                                <h2 class="h5 mb-1">{{ __('This audience, right now') }}</h2>

                                <x-ss.stat
                                    :label="__('Would receive it')"
                                    :value="number_format($preview['eligible'])"
                                    :period="__('right now')"
                                    :hint="__('People who have agreed to receive offers from you and have a usable email address.')" />

                                @if ($preview['truncated'])
                                    <p class="ss-stat__hint">
                                        {{ __('More than :limit people matched, so these figures count the first :limit only.', ['limit' => number_format($preview['limit'])]) }}
                                    </p>
                                @endif

                                @if (count($preview['reasons']) > 0)
                                    <h3 class="h6 mt-3 mb-1">{{ __('Who is left out, and why') }}</h3>

                                    <ul class="list-unstyled mb-0">
                                        @foreach ($preview['reasons'] as $reason => $count)
                                            <li>
                                                <span class="ss-num">{{ number_format($count) }}</span>
                                                &mdash; {{ __(\App\Support\Marketing\CampaignOutcome::explain($reason)) }}
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif

                                @if ($preview['eligible'] === 0)
                                    {{--
                                        THE HONEST SENTENCE, AND IT IS FIRST-CLASS RATHER THAN AN ERROR.
                                        A shop that has collected no agreement has an audience of zero,
                                        and the only wrong answer here is to imply the product is
                                        broken or to offer to send anyway. It says what would make the
                                        number move.
                                    --}}
                                    <p class="ss-muted mt-2">
                                        {{ __('Nobody would receive this yet. Agreement to receive offers is asked for separately — a customer gives it on their own communication preferences page, and having bought from you is not the same thing.') }}
                                    </p>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </form>
    @endif
@endsection
