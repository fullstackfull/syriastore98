@extends('layouts.app')

@section('page-title')
    {{ __('Sales channels') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Sales channels') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P04-CH-01 / CHAN-001..CHAN-004 -- THE MERCHANT'S VIEW OF SECTION 04-G.

        Four of the five obligations are legible on this one page, and the fifth deliberately is
        not:

          OBLIGATION 1 is a link per row, because visibility, publication and price are PER PRODUCT
            and belong on the catalogue screen rather than squeezed into a channel row.
          OBLIGATION 2 is the authority select: who owns this store's data when the channel writes
            back.
          OBLIGATION 4 is the import ledger at the foot: which external orders have been claimed,
            so a duplicate is visible rather than inferred.
          OBLIGATION 5 is the Ready switch: the one control that takes a broken integration out of
            publication without deleting the work behind it.
          OBLIGATION 3, conflict detection, IS NOT HERE AND MUST NOT BE. `ChannelOrderConflicts`
            reads `zid_orders`, whose `store_id` is ZID's identifier and not a tenant's; there is no
            column to write an ownership predicate against, so that surface is operator-only until
            one exists (owner decision J294). The controller's docblock carries the prohibition.

        TWO SWITCHES AND THEY ARE NOT THE SAME SWITCH, which is why both are on the row with their
        own labels. `is_enabled` is the merchant's own on/off. `is_ready` is the INTEGRATION's: a
        half-finished connection must not start publishing a catalogue by being merely present. The
        engine publishes nothing when either is false and keeps the typed rules in both cases.

        COLOUR CARRIES NOTHING ALONE. Every state is an `x-ss.status-badge`, whose contract is that
        the dot is not decoration (WCAG 1.4.1): a not-ready channel differs from a ready one by a
        WORD, not only by a hue.

        NO DIRECTION IS PINNED: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir`. The layout
        already forces `dir="rtl"` for an Arabic principal and this mirrors with it. `mb-*` is block
        direction and is safe.

        EVERYTHING THIS VIEW SAYS ITSELF IS `__()` AND DECLARED IN BOTH LANGUAGE FILES. The channel
        NAME and CODE are the merchant's own text and print through Blade `{{ }}`, which is the
        control rather than a convenience -- a merchant's staff member types them.
    --}}

    @php
        $publicationLabels = [
            'published' => __('Published'),
            'withheld' => __('Withheld'),
        ];

        $authorityLabels = [
            'platform' => __('This store owns the data'),
            'channel' => __('The channel owns the data'),
        ];
    @endphp

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ __('Sales channels') }}</h2>

                <p class="ss-muted mb-0">
                    {{ __('A channel is a place you sell besides your own storefront. Your catalogue stays here and a channel can only ever show less of it, never more.') }}
                </p>
            </x-ss.card>
        </div>
    </div>

    @if (session('error'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--danger mb-3" role="alert">{{ session('error') }}</div>
            </div>
        </div>
    @endif

    @if (session('success'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--success mb-3" role="status">{{ session('success') }}</div>
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Add a sales channel') }}</h3>

                <form method="POST" action="{{ route('merchant.channels.store') }}" class="row g-2">
                    @csrf

                    <div class="col-md-4">
                        <label class="form-label" for="ss-channel-code">{{ __('Channel code') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control" id="ss-channel-code" name="code" required
                               maxlength="64" aria-describedby="ss-channel-code-help">
                        <x-ss.field-help for="ss-channel-code">
                            {{ __('The identifier your integration uses. It cannot be changed afterwards, because the rules you set are stored against it.') }}
                        </x-ss.field-help>
                    </div>

                    <div class="col-md-5">
                        <label class="form-label" for="ss-channel-name">{{ __('Channel name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control" id="ss-channel-name" name="name" required maxlength="191">
                    </div>

                    <div class="col-md-3 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary">{{ __('Add channel') }}</button>
                    </div>
                </form>
            </x-ss.card>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Your channels') }}</h3>

                @if (empty($channels))
                    <x-ss.empty :title="__('No sales channels yet')"
                                :body="__('Add one above. Nothing is published to a channel until you mark it ready.')" />
                @else
                    @foreach ($channels as $channel)
                        {{--
                        THE CARD'S OWN CLASS, AND THIS WAS `ss-panel` UNTIL 2026-12-06 -- A REAL
                        LAYOUT DEFECT, NOT A COSMETIC ONE.

                        `.ss-panel` IS THE DESIGN SYSTEM'S SLIDE-OVER DRAWER: `position: fixed`,
                        `inset-block: 0`, `inset-inline-end: 0`, `width: min(480px, 100%)`
                        (`public/css/store-syria-ds.css`, beside `.ss-panel-backdrop` and
                        `.ss-panel__header`). So every one of these blocks was a full-height fixed
                        drawer pinned to the inline-end edge, and they stacked on top of each other
                        over the viewport instead of flowing down the page.

                        MEASURED, NOT INFERRED: `grep -rn 'class="ss-panel' resources/views` returns
                        the drawer component itself and these channel views, and NOTHING ELSE in the
                        whole tree uses it as a plain block -- every other surface in the admin is an
                        `x-ss.card` or `.ss-card`. A one-word name collision with a real component.

                        `.ss-card` with Bootstrap's own padding utility, because `.ss-card`'s padding
                        lives on `.ss-card__body` and this block has no header or footer to justify
                        the full component. No new CSS: the fix must not add a rule to a shared
                        stylesheet that three contrast harnesses measure.
                    --}}
                    <div class="ss-card p-3 mb-3">
                            <div class="mb-2">
                                <span class="fw-semibold">{{ $channel['name'] }}</span>
                                <span class="ss-muted">{{ $channel['code'] }}</span>
                            </div>

                            <div class="mb-2">
                                <x-ss.status-badge :tone="$channel['is_enabled'] ? 'success' : 'neutral'"
                                                   :label="$channel['is_enabled'] ? __('Enabled') : __('Disabled')" />

                                <x-ss.status-badge :tone="$channel['is_ready'] ? 'success' : 'warning'"
                                                   :label="$channel['is_ready'] ? __('Ready') : __('Not ready')" />

                                <x-ss.status-badge tone="info"
                                                   :label="$authorityLabels[$channel['catalogue_authority']] ?? $channel['catalogue_authority']" />

                                <x-ss.status-badge tone="neutral"
                                                   :label="__('Rules set: :count', ['count' => $channel['rule_count']])" />
                            </div>

                            {{--
                                P04-CH-01 OBLIGATION 2 -- «مزامنة ثنائية محكومة», THE STATE.

                                THREE FIGURES, AND THE ZEROES ARE PRINTED. A single "healthy" badge
                                would have to choose which of "40 sent, 2 failed" and "0 sent, 42
                                failed" to misrepresent, and a failure count that disappears when it
                                is zero is indistinguishable from a platform that does not count
                                failures at all.

                                "Nothing sent yet" IS A SEPARATE SENTENCE and not a row of zeroes,
                                because ChannelSyncLedger stores no state for "never attempted" --
                                the absence of a row is that state, deliberately, and a screen that
                                rendered it as three zeroes would be asserting a measurement nobody
                                took.

                                WHAT IS NOT HERE: the per-product detail and the send buttons. They
                                are on the rules screen, beside the publication switch that decides
                                whether a product is pushed at all, because a merchant fixing a
                                refusal needs the switch and the reason on one screen.
                            --}}
                            @if ($syncAvailable)
                                @php
                                    $ssSyncTotal = array_sum($channel['sync']);
                                @endphp

                                <div class="mb-2">
                                    @if ($ssSyncTotal === 0)
                                        <x-ss.status-badge tone="neutral"
                                                           :label="__('Nothing sent to this channel yet')" />
                                    @else
                                        <x-ss.status-badge tone="success"
                                                           :label="__('In step: :count', ['count' => $channel['sync']['synced']])" />
                                        <x-ss.status-badge :tone="$channel['sync']['failed'] > 0 ? 'danger' : 'neutral'"
                                                           :label="__('Failed: :count', ['count' => $channel['sync']['failed']])" />
                                        <x-ss.status-badge :tone="$channel['sync']['refused'] > 0 ? 'warning' : 'neutral'"
                                                           :label="__('Held back: :count', ['count' => $channel['sync']['refused']])" />
                                    @endif
                                </div>
                            @endif

                            <form method="POST" action="{{ route('merchant.channels.update', $channel['id']) }}"
                                  class="row g-2">
                                @csrf
                                @method('PUT')

                                <div class="col-md-4">
                                    <label class="form-label"
                                           for="ss-name-{{ $channel['id'] }}">{{ __('Channel name') }}</label>
                                    <input class="form-control" id="ss-name-{{ $channel['id'] }}" name="name"
                                           value="{{ $channel['name'] }}" maxlength="191">
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-default-{{ $channel['id'] }}">
                                        {{ __('Default for products with no rule') }}
                                    </label>
                                    <select class="form-control" id="ss-default-{{ $channel['id'] }}"
                                            name="default_publication">
                                        @foreach ($publicationStates as $state)
                                            <option value="{{ $state }}"
                                                @selected($channel['default_publication'] === $state)>
                                                {{ $publicationLabels[$state] ?? $state }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-authority-{{ $channel['id'] }}">
                                        {{ __('Who owns this store\'s data on this channel') }}
                                    </label>
                                    <select class="form-control" id="ss-authority-{{ $channel['id'] }}"
                                            name="catalogue_authority"
                                            aria-describedby="ss-authority-{{ $channel['id'] }}-help">
                                        @foreach ($authorities as $authority)
                                            <option value="{{ $authority }}"
                                                @selected($channel['catalogue_authority'] === $authority)>
                                                {{ $authorityLabels[$authority] ?? $authority }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <x-ss.field-help for="ss-authority-{{ $channel['id'] }}">
                                        {{ __('When this store owns the data, the channel may not overwrite your price, your stock or whether a product is on sale.') }}
                                    </x-ss.field-help>
                                </div>

                                <div class="col-md-6">
                                    {{-- A HIDDEN ZERO BEFORE EACH CHECKBOX. An unchecked box sends
                                         nothing at all, and `$request->boolean()` reads a missing
                                         key as false -- which is right here, but only by accident:
                                         the pair makes "off" an explicit submitted value, so the
                                         form says what it means whichever way the handler reads it. --}}
                                    <input type="hidden" name="is_enabled" value="0">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" value="1" name="is_enabled"
                                               id="ss-enabled-{{ $channel['id'] }}" @checked($channel['is_enabled'])>
                                        <label class="form-check-label" for="ss-enabled-{{ $channel['id'] }}">
                                            {{ __('Channel is enabled') }}
                                        </label>
                                    </div>

                                    <input type="hidden" name="is_ready" value="0">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" value="1" name="is_ready"
                                               id="ss-ready-{{ $channel['id'] }}" @checked($channel['is_ready'])
                                               aria-describedby="ss-ready-{{ $channel['id'] }}-help">
                                        <label class="form-check-label" for="ss-ready-{{ $channel['id'] }}">
                                            {{ __('Integration is ready to publish') }}
                                        </label>
                                    </div>
                                    <x-ss.field-help for="ss-ready-{{ $channel['id'] }}">
                                        {{ __('Clear this to stop publishing to a channel that is misbehaving. Your per-product rules are kept.') }}
                                    </x-ss.field-help>
                                </div>

                                <div class="col-md-6 d-flex align-items-end justify-content-between">
                                    <button type="submit" class="btn btn-primary">{{ __('Save channel') }}</button>

                                    <a class="btn btn-secondary"
                                       href="{{ route('merchant.channels.rules', $channel['id']) }}">
                                        {{ __('Set products, publication and prices') }}
                                    </a>
                                </div>
                            </form>

                            {{--
                                OBLIGATION 4's DOOR. Separate from the form above because it is a
                                NAVIGATION and not a submit: putting an anchor inside a form's
                                button row reads as a third action on the same save, and a merchant
                                who presses it loses whatever they had typed. Its own block, below
                                the form, which is also the reading order a screen reader gets.
                            --}}
                            <div class="mt-2">
                                <a class="btn btn-secondary"
                                   href="{{ route('merchant.channels.imports', $channel['id']) }}">
                                    {{ __('See orders from this channel') }}
                                </a>
                            </div>
                        </div>
                    @endforeach
                @endif

                {{-- A SENTINEL, so a test can tell "the list rendered and held nothing" from "the
                     page rendered nothing at all". CLAUDE.md: absence asserted by a COUNT passes
                     against a screen that renders no rows whatsoever. --}}
                <span class="d-none" data-ss-marker="ss-channel-list-end">ss-channel-list-end</span>
            </x-ss.card>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('External orders claimed from a channel') }}</h3>

                <p class="ss-muted mb-2">
                    {{ __('Every order a channel sends is claimed once. A second arrival of the same order is recognised and not imported again.') }}
                </p>

                @if (empty($imports))
                    <x-ss.empty :title="__('No external orders yet')"
                                :body="__('When a connected channel sends an order, it is listed here with the reference the channel used.')" />
                @else
                    <div class="table-responsive ss-table-wrap">
                        <table class="table ss-table">
                            <caption class="ss-muted">
                                {{ __('External orders this store has claimed, oldest first.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Channel') }}</th>
                                    <th scope="col">{{ __('Channel shop') }}</th>
                                    <th scope="col">{{ __('Order reference at the channel') }}</th>
                                    <th scope="col">{{ __('First claimed') }}</th>
                                    <th scope="col">{{ __('Last seen') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($imports as $import)
                                    <tr>
                                        <th scope="row">{{ $import['channel_code'] }}</th>
                                        <td>{{ $import['channel_store_id'] }}</td>
                                        <td>{{ $import['external_order_id'] }}</td>
                                        <td>{{ $import['first_seen_at'] ?? '' }}</td>
                                        <td>{{ $import['last_seen_at'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <span class="d-none" data-ss-marker="ss-channel-imports-end">ss-channel-imports-end</span>
            </x-ss.card>
        </div>
    </div>
@endsection
