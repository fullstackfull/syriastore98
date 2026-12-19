{{--
    IAM-001 — one operator account's card on the operator-access register.

    `@include`d from `iam/operator-access.blade.php`'s two state sections (limited, full), so the
    card markup is written once and the two loops differ only in which collection they walk. The
    parent's `$restrictions`, `$actorId`, `$areaLabels` and `$grantable` are in scope through the
    include; `$operator` is passed per row.

    Every control is drawn from the same state the gate reads: the restrict form and its checkboxes
    only for an account that is not the viewer's own (nobody limits themselves), and the lift form
    only when a restriction exists. The subject id is the ROUTE parameter, never a form field.
--}}
@php
    $operatorId = (int) $operator->id;
    $restriction = $restrictions[$operatorId] ?? null;
    $isSelf = $operatorId === $actorId;
@endphp

<x-ss.card
    :title="$operator->name ?: __('Operator :id', ['id' => $operatorId])"
    class="mb-4">
    <p>
        <x-ss.status-badge
            :tone="$restriction === null ? 'info' : 'warning'"
            :label="$restriction === null ? __('Full access') : __('Limited access')" />
        @if ($isSelf)
            <x-ss.status-badge tone="neutral" :label="__('This is you')" />
        @endif
    </p>

    <p class="ss-muted">{{ $operator->email }}</p>

    @if ($restriction !== null)
        <p class="ss-muted">
            @if ($restriction === [])
                {{ __('No platform area at all.') }}
            @else
                {{ __('Allowed:') }}
                {{-- THROUGH `$grantable`, so a reserved area that somehow reached the
                     stored row is never shown as allowed: `OperatorAreaAccess` refuses
                     it whatever the row says, and a screen that listed it would be
                     telling the operator the opposite of what the gate does. --}}
                {{ implode(' · ', array_map(fn ($area) => $areaLabels[$area] ?? $area, array_values(array_intersect($restriction, $grantable)))) }}
            @endif
        </p>
    @endif

    @if ($isSelf)
        <p class="ss-muted">{{ __('You cannot limit your own access.') }}</p>
    @else
        <form method="POST" action="{{ route('platform.operator-access.restrict', $operatorId) }}">
            @csrf

            <x-ss.choice-group
                :name="'areas-' . $operatorId"
                :legend="__('Areas this account may open')"
                :hint="__('Tick an area to allow it. Leaving every box clear limits the account to no platform area at all, which is how you suspend a staff member without deleting them.')">

                <div class="row">
                    @foreach ($grantable as $area)
                        <div class="col-lg-4 col-md-6 col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox"
                                       name="areas[]" value="{{ $area }}"
                                       id="area-{{ $operatorId }}-{{ $area }}"
                                       @checked(is_array($restriction) && in_array($area, $restriction, true))>
                                <label class="form-check-label" for="area-{{ $operatorId }}-{{ $area }}">
                                    {{ $areaLabels[$area] ?? $area }}
                                </label>
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-ss.choice-group>

            <div class="mt-3">
                <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">
                    {{ __('Limit this account') }}
                </button>
            </div>
        </form>

        @if ($restriction !== null)
            <form method="POST" action="{{ route('platform.operator-access.lift', $operatorId) }}" class="mt-3">
                @csrf
                <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                    {{ __('Give full access back') }}
                </button>
            </form>
        @endif
    @endif
</x-ss.card>
