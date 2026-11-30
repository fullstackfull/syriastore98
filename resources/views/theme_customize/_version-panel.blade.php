{{--
    PHASE 03 M4-7 — THE VERSION PANEL: draft state, preview, publish, history, rollback.

    THIS IS WHERE THE M3 ENGINE BECOMES VISIBLE. `ThemePublishingService` carried publish, rollback,
    preview, history and optimistic concurrency from M3-D with no caller at all; M4-6 gave it HTTP
    endpoints and this gives those endpoints a merchant-facing surface.

    WHAT IT DELIBERATELY DOES NOT DO. It shows no control the merchant cannot actually use: if no
    draft exists, there is nothing to preview or publish and the panel says so rather than offering
    a disabled button whose meaning has to be guessed. The directive's own rule -- do not expose
    unsupported controls or imaginary functionality -- is easier to keep by rendering less.

    THE EXPECTED LIVE VERSION IS CARRIED IN A HIDDEN FIELD, and that is the whole optimistic-
    concurrency story: the service compares it to what is live at the moment of publishing, so two
    merchants with the editor open cannot silently overwrite each other. A form that omitted it
    would get the UNCHECKED behaviour, which is correct for a first publish and wrong here.
--}}
<div class="ss-card mb-3" data-ss-version-panel>
    <div class="ss-card__header">
        <div class="ss-row align-items-center">
            <h3 class="ss-card__title">{{ __('Version') }}</h3>

            {{-- GAP-098/GAP-113. THE THREE BADGES MOVE AS ONE SET, KEEPING THE DISTINCTION.
                 Measured as the merchant in all four combinations: only the amber chip FAILED --
                 `span.badge.bg-warning.text-dark` painted rgb(244,180,26) on rgb(253,244,221) =
                 1.68:1 against 4.5:1, in LIGHT, and passed in dark, which is the asymmetry that
                 let it survive. `bg-success` and `bg-secondary` passed.

                 CONVERTING ONE OF THREE WOULD BE A WORSE SCREEN than the one with the defect:
                 two host badges beside one design-system badge in the same row. Same decision
                 GAP-179 took for the Yes/No rows on the LynomiaChat operator page, where the
                 identical chip measured the identical 1.68:1.

                 THE HOST UTILITIES ARE REMOVED, NOT JOINED. `bg-warning` carries `!important`, so
                 a design-system class beside it changes nothing on screen while reading as a
                 finished repair. `text-dark` goes with it rather than staying behind: it existed
                 to make the amber chip legible, and `.ss-badge--warning` sets ink and surface
                 together from `--ss-warning-fg` / `--ss-warning-bg`, which answer in both themes. --}}
            @if ($liveVersion)
                <span class="ss-badge ss-badge--success" data-ss-live-badge>
                    {{ __('Live') }}: #{{ $liveVersion->version_no }}
                </span>
            @else
                <span class="ss-badge">{{ __('Nothing published yet') }}</span>
            @endif

            @if ($latestDraft)
                <span class="ss-badge ss-badge--warning" data-ss-draft-badge>
                    {{ __('Unpublished draft') }}: #{{ $latestDraft->version_no }}
                </span>
            @endif
        </div>

        <div class="ss-row align-items-center">
            {{-- SAVE AS DRAFT posts the SAME form as Save, to a different route.

                 THE CONTRAST SLICE DELIBERATELY LEFT THIS ONE ON THE HOST and said so in a test
                 whose own message asked for the exclusion to be "re-read rather than deleted".
                 Re-read here: that slice's rule was "convert what a run measured as failing", and
                 `btn-sm btn-outline-primary` measured 6.42:1 light / 4.65:1 dark -- a pass in
                 both. THIS slice's rule is different, because `P03-B-02` is about visual language
                 rather than one ratio, and leaving a single host button between two design-system
                 ones in the same row is the worse screen the badge decision already rejected. The
                 0.15 dark margin that exclusion flagged goes with it. --}}
            <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm"
                    form="setting-form"
                    formaction="{{ route('theme.version.draft', [$theme]) }}"
                    data-ss-save-draft>
                {{ __('Save as draft') }}
            </button>

            {{-- Measured at 3.04:1 in dark (rgb(108,117,125) on rgb(41,42,51)) -- the host's
                 muted outline ink on the dark card. `.ss-btn--secondary` takes `--ss-fg` on
                 `--ss-surface`, which is solved for both themes. --}}
            @if ($latestDraft && $storeSlug)
                <a class="ss-btn ss-btn--secondary ss-btn--sm"
                   href="{{ route('theme.draft.preview', [$storeSlug, $latestDraft->id]) }}"
                   target="_blank" rel="noopener"
                   data-ss-preview-draft>
                    {{ __('Preview draft') }}
                </a>
            @endif
        </div>
    </div>

    <div class="ss-card__body">
        @if ($latestDraft)
            <form method="POST" action="{{ route('theme.version.publish', [$theme]) }}"
                  class="ss-row align-items-center mb-3" data-ss-publish-form>
                @csrf
                <input type="hidden" name="version_id" value="{{ $latestDraft->id }}">
                {{-- The optimistic check: what the merchant SAW as live when this page rendered. --}}
                <input type="hidden" name="expected_live_version_id"
                       value="{{ $liveVersion->id ?? '' }}">
                {{-- GAP-098. The host primary fill measured 2.58:1 in dark (rgb(4,34,42) on
                     rgb(51,93,168)); `.ss-btn--primary` reads 7.92:1 dark / 6.42:1 light, measured
                     on the same instrument. Following platform/content/edit.blade.php:124-128. --}}
                <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm" data-ss-publish>
                    {{ __('Publish draft') }} #{{ $latestDraft->version_no }}
                </button>
                <span class="ss-field__hint">
                    {{ __('Your shoppers see the live version until you publish.') }}
                </span>
            </form>
        @else
            <x-ss.empty
                :title="__('No draft yet')"
                :body="__('Change a setting and choose Save as draft. Your storefront will not change until you publish.')" />
        @endif

        @if (!empty($history))
            <h4 class="ss-section__title mt-2">{{ __('Publication history') }}</h4>
            <div class="ss-table-wrap">
                <table class="ss-table" data-ss-history>
                    <caption class="ss-visually-hidden">{{ __('Publication history for this theme') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Action') }}</th>
                            <th scope="col">{{ __('Version') }}</th>
                            <th scope="col">{{ __('When') }}</th>
                            <th scope="col"><span class="ss-visually-hidden">{{ __('Restore') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $event)
                            <tr>
                                <td>
                                    @switch($event->action)
                                        @case('publish')   {{ __('Published') }} @break
                                        @case('rollback')  {{ __('Rolled back') }} @break
                                        @case('baseline')  {{ __('Starting point') }} @break
                                        @default {{ $event->action }}
                                    @endswitch
                                </td>
                                <td>#{{ $event->version_id }}</td>
                                <td>{{ optional($event->created_at)->diffForHumans() }}</td>
                                {{-- `.ss-table__actions` is `display: flex`, so it goes on a child and
                                     NOT on the `<td>`: a flex container in cell position is pulled out
                                     of the table box and wrapped in an anonymous cell by the browser,
                                     which is a layout the stylesheet never agreed to. The sibling
                                     sortable at `order.blade.php` puts it on a `<span>` for the same
                                     reason. --}}
                                <td>
                                  <span class="ss-table__actions">
                                    @if (!$liveVersion || $event->version_id !== $liveVersion->id)
                                        <form method="POST"
                                              action="{{ route('theme.version.rollback', [$theme]) }}"
                                              class="d-inline-block" data-ss-rollback-form>
                                            @csrf
                                            <input type="hidden" name="version_id" value="{{ $event->version_id }}">
                                            <input type="hidden" name="expected_live_version_id"
                                                   value="{{ $liveVersion->id ?? '' }}">
                                            {{-- GAP-098, A FINDING THE FIRST CAPTURE OF THIS SURFACE COULD NOT
                                                 SEE. The earlier 16-cell run had a draft but NO publication
                                                 history with a restorable version, so this control was never
                                                 built and measured as nothing. With a published version and a
                                                 history row in the fixture it renders, and the host outline
                                                 danger button reads rgb(255,58,110) on rgb(255,255,255) =
                                                 3.45:1 LIGHT and on rgb(41,42,51) = 4.13:1 DARK against a
                                                 4.5:1 floor -- a failure in BOTH themes, which none of the
                                                 earlier findings on this surface was.

                                                 `.ss-btn--danger-quiet` is the design system's own quiet
                                                 destructive control: `--ss-danger` at rest and
                                                 `--ss-danger-fg` on `--ss-danger-bg` on hover, both solved
                                                 against the light and the dark card. Measured on the same
                                                 instrument after the change: NOT BELOW the 4.5:1 floor in
                                                 any of the 20 cells, which is what the walk reports -- an
                                                 exact ratio is not claimed here, because the harness prints
                                                 one only for a finding. --}}
                                            <button type="submit" class="ss-btn ss-btn--danger-quiet ss-btn--sm"
                                                    data-ss-rollback>
                                                {{ __('Restore this version') }}
                                                <span class="ss-visually-hidden">#{{ $event->version_id }}</span>
                                            </button>
                                        </form>
                                    @else
                                        <span class="ss-field__hint">{{ __('Currently live') }}</span>
                                    @endif
                                  </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
