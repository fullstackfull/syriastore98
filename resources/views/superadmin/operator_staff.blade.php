{{--
    IAM-001 — OPERATOR STAFF AND THEIR DELEGATED CAPABILITIES.

    Recovered decision text (plan section 06-G, the IAM table, row 1): «صلاحيات دقيقة لموظفي Super
    Admin.» — fine-grained permissions for Super Admin staff.

    WHAT THIS SCREEN SAYS, AND WHY IT SAYS IT IN THOSE WORDS. Operator access was all-or-nothing
    until this family: a user holding every permission row in the database who is not type
    `super admin` is refused every operator route, and a `super admin` holding no role and no
    permission at all is admitted to all of them — PHASE-06-IAM-FAMILY.md §3 asserts both
    directions. So the first thing a reader needs is that "full" is the DEFAULT and a delegation is
    a NARROWING, which is the opposite of how a permission screen usually reads.

    `@extends` + `@section`, NEVER the component-slot shape. `layouts/app.blade.php` is the vendored
    WorkDo layout and holds zero slot references, so a view in that shape renders perfect chrome,
    HTTP 200 and an EMPTY content area — measured in all four language/theme combinations.
    `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it because the failure is otherwise invisible.

    NOT TAILWIND on this side. The merchant and operator admin is Blade plus the vendored Bootstrap
    5 theme plus `public/css/store-syria-ds.css`; there is no build, so a utility class written here
    would simply not paint.

    THE BUTTONS ARE `ss-btn`, NOT the host theme's `btn btn-primary`: the real contrast harness read
    the host primary control at 2.58:1 against a 4.5 floor in BOTH dark combinations, because the
    design system carries host overrides for info/warning/success/danger/secondary and none for
    primary in dark. `ss-btn--primary` takes the brand tokens the design system's own ratchets check
    in both themes.

    LOGICAL SPACING ONLY (`ms-`/`me-`, never `ml-`/`mr-`) and no `text-left`/`text-right`, because
    this screen renders right-to-left for an Arabic operator and a physical margin puts the gap on
    the wrong side there. `OperatorPlatformScreensAreBilingualTest::test_the_four_views_use_logical_
    and_not_physical_spacing` is the rule this follows.

    NO FLASH BLOCK, and that is not an omission: the layout already renders session success and
    error as toasts, so an inline alert here would show the operator the same sentence twice.

    EVERY CONTROL IS DRAWN FROM THE PREDICATE THE DOOR CHECKS. The controller only reaches this view
    for a FULL operator (`OperatorStaffController::refuseAnyoneButAFullOperator()`), so there is no
    per-row "may I" question to ask — but the two controls that change what somebody holds are still
    separated by what they DO rather than by which row they sit on: withdrawing leaves the member
    with nothing, and promoting hands them everything. A single toggle would have conflated them.

    THE DATA HANDLES are what the door tests key on. A status code photographs the dashboard when a
    gate redirects, so the assertions name something only on THIS page:
    `data-ss-operator-staff` for the screen and one handle per member and per control.

    THE TEMPLATE BUTTONS' SCRIPT READS A `data-` ATTRIBUTE AND BUILDS NOTHING FROM A STRING.
    CLAUDE.md: Blade `{{ }}` inside a script's template literal escapes HTML, not JavaScript — a
    backtick and `${` run. So the capability names travel as a space-separated attribute value of
    first-party constants and the handler only ever compares them to checkbox values; no markup is
    assembled and no value is interpolated into script source.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-18, AND NOTHING IS DELETED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS THREE EXPLANATORY PARAGRAPHS, THEN THE ADD FORM, THEN A FLAT LIST OF CARDS. It
    now follows the same register composition as the other operator surfaces
    (`tests/Unit/Ui/OperatorRegisterCompositionTest`): the design-system layer first and the premium
    operator layer second (order decides at equal specificity), a page subtitle, a ruled stats band
    whose four counts (accounts / full / scoped / withdrawn) come straight from the `$rows` the
    controller already ordered, every tile carrying an explicit period, a work column (the add form
    and the "who holds what" register) beside a "What this screen is for" margin rail that holds the
    three teaching paragraphs DEMOTED from the top of the page — not deleted — and section captions
    outside the surfaces they introduce.

    THE ONE HAND-WRITTEN `.ss-card` (the add form, which rendered unpadded because the padding lives
    on `.ss-card__body`) is now `<x-ss.card>`; the member cards were already the component. The
    install-notice stays a page-level `<x-ss.empty>` because it changes what the whole screen can
    save, and the role-template `<script>` is unchanged.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Operator staff') }}
@endsection

@section('page-subtitle')
    {{ __('Platform access is full by default. Create a staff account and delegate a named part of the platform to it, and nothing else.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Operator staff') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    /* Counts of the rows the controller already ordered, read off their own state. No query and no
       threshold: a full row holds everything, a revoked delegation holds nothing, the rest are
       scoped to a named set. */
    $fullCount = 0;
    $scopedCount = 0;
    $withdrawnCount = 0;

    foreach ($rows as $staffRow) {
        if ($staffRow['is_full']) {
            $fullCount++;
        } elseif ($staffRow['delegation'] !== null && $staffRow['delegation']->isRevoked()) {
            $withdrawnCount++;
        } else {
            $scopedCount++;
        }
    }

    $totalStaff = count($rows);
@endphp

<div class="ss-scope ss-op" data-ss-operator-staff>

    @if (! $installed)
        <x-ss.empty
            :title="__('Delegation is not installed here')"
            :body="__('This environment has no operator capability table yet, so every platform operator holds full access and nothing on this screen can be saved.')"
            icon="database-off" />
    @endif

    {{-- THE RULED HEAD. Four counts, no box, the shape of operator access before anything is read.
         Full is normally the largest, because full is the default. --}}
    <x-ss.stats class="ss-op-band" :label="__('Who holds platform access')">
        <x-ss.stat :label="__('Operator accounts')" :value="$totalStaff" :period="__('right now')"
                   :hint="__('Every platform operator account. Delegation narrows one; with none, an account holds everything.')" />
        <x-ss.stat :label="__('Full access')" :value="$fullCount" :period="__('right now')"
                   :hint="__('Accounts with no delegation. They hold the whole platform, which is why it can never lock itself out.')" />
        <x-ss.stat :label="__('Scoped')" :value="$scopedCount" :period="__('right now')"
                   :hint="__('Accounts narrowed to a named set of capabilities and nothing else, including screens added later.')" />
        <x-ss.stat :label="__('Withdrawn')" :value="$withdrawnCount" :period="__('right now')"
                   :hint="__('Accounts whose delegation was withdrawn. They hold no platform access until it is restored.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{-- ADD A STAFF MEMBER. A new account, never a promoted merchant: promoting one would make
                 `creatorId()` return their own id and orphan their tenant's rows. --}}
            <section class="ss-op-section" aria-labelledby="ss-op-operator-staff-add">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-operator-staff-add">{{ __('Add an operator staff member') }}</h2>
                </div>

                <x-ss.card>
                    <p class="ss-muted">
                        {{ __('This creates a new platform account. It never changes an existing merchant into an operator, because a merchant\'s own records are tied to their account.') }}
                    </p>

                    <x-ss.error-summary :errors="$errors" :fieldIds="[
                        'name' => 'operator_staff_name',
                        'email' => 'operator_staff_email',
                        'password' => 'operator_staff_password',
                        'note' => 'operator_staff_note',
                        'capabilities' => 'operator_staff_capability_' . ($grantable[0] ?? 'none'),
                    ]" />

                    <form method="POST" action="{{ route('platform.staff.store') }}" class="row g-3 mt-2">
                        @csrf

                        <div class="col-md-6">
                            <label class="ss-field__label" for="operator_staff_name">{{ __('Name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="text" maxlength="120"
                                   id="operator_staff_name" name="name" required
                                   value="{{ old('name') }}"
                                   aria-describedby="operator_staff_name_hint">
                            <span class="ss-field__hint d-block" id="operator_staff_name_hint">
                                {{ __('How this person appears in the audit trail of everything they do.') }}
                            </span>
                        </div>

                        <div class="col-md-6">
                            <label class="ss-field__label" for="operator_staff_email">{{ __('Email address') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="email" maxlength="191"
                                   id="operator_staff_email" name="email" required
                                   value="{{ old('email') }}"
                                   aria-describedby="operator_staff_email_hint">
                            <span class="ss-field__hint d-block" id="operator_staff_email_hint">
                                {{ __('They sign in with this. It must not already belong to any account, merchant or operator.') }}
                            </span>
                        </div>

                        <div class="col-md-6">
                            <label class="ss-field__label" for="operator_staff_password">{{ __('First password') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="password" minlength="8" maxlength="191"
                                   id="operator_staff_password" name="password" required
                                   autocomplete="new-password"
                                   aria-describedby="operator_staff_password_hint">
                            <span class="ss-field__hint d-block" id="operator_staff_password_hint">
                                {{ __('At least eight characters. Give it to them in person or by a channel you trust — it is never shown again on this screen and it is never emailed.') }}
                            </span>
                        </div>

                        <div class="col-md-6">
                            <label class="ss-field__label" for="operator_staff_password_confirmation">{{ __('First password again') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="password" minlength="8" maxlength="191"
                                   id="operator_staff_password_confirmation" name="password_confirmation" required
                                   autocomplete="new-password"
                                   aria-describedby="operator_staff_password_confirmation_hint">
                            <span class="ss-field__hint d-block" id="operator_staff_password_confirmation_hint">
                                {{ __('Typed twice, because a password nobody can read back cannot be corrected later.') }}
                            </span>
                        </div>

                        <div class="col-12">
                            <label class="ss-field__label" for="operator_staff_note">{{ __('Why this person has this access') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <textarea class="form-control" id="operator_staff_note" name="note" rows="2"
                                      maxlength="255" required
                                      aria-describedby="operator_staff_note_hint">{{ old('note') }}</textarea>
                            <span class="ss-field__hint d-block" id="operator_staff_note_hint">
                                {{ __('In your own words. A delegation nobody wrote a reason for is one nobody can review later, so this is required.') }}
                            </span>
                        </div>

                        <div class="col-12">
                            <fieldset>
                                <legend class="ss-field__label">
                                    {{ __('What they may do') }}<span class="ss-label__required" aria-hidden="true">*</span>
                                </legend>

                                <span class="ss-field__hint d-block mb-2" id="operator_staff_capability_hint">
                                    {{ __('Pick the narrowest set that lets them do their job. Anything not ticked is refused, including screens added to the platform later.') }}
                                </span>

                                @if (! empty($templates))
                                    <div class="mb-3" data-ss-operator-staff-templates>
                                        <span class="ss-muted d-block mb-1">{{ __('Or start from a role:') }}</span>
                                        @foreach ($templates as $template => $members)
                                            <button type="button"
                                                    class="ss-btn ss-btn--secondary me-2 mb-2"
                                                    data-ss-operator-staff-template="{{ $template }}"
                                                    data-ss-capabilities="{{ implode(' ', $members) }}">
                                                {{ __(\App\Support\Iam\OperatorCapabilities::templateLabelKey($template)) }}
                                            </button>
                                        @endforeach
                                        <span class="ss-field__hint d-block">
                                            {{ __('A role only ticks the boxes for you. Change any of them before saving; nothing remembers which role you started from.') }}
                                        </span>
                                    </div>
                                @endif

                                <div class="row g-2">
                                    @foreach ($grantable as $capability)
                                        <div class="col-md-6">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox"
                                                       id="operator_staff_capability_{{ $capability }}"
                                                       name="capabilities[]"
                                                       value="{{ $capability }}"
                                                       data-ss-operator-staff-capability="{{ $capability }}"
                                                       @checked(in_array($capability, (array) old('capabilities', []), true))
                                                       aria-describedby="operator_staff_capability_desc_{{ $capability }}">
                                                <label class="form-check-label" for="operator_staff_capability_{{ $capability }}">
                                                    {{ __(\App\Support\Iam\OperatorCapabilities::labelKey($capability)) }}
                                                </label>
                                                <span class="ss-field__hint d-block" id="operator_staff_capability_desc_{{ $capability }}">
                                                    {{ __(\App\Support\Iam\OperatorCapabilities::descriptionKey($capability)) }}
                                                </span>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </fieldset>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="ss-btn ss-btn--primary" data-ss-operator-staff-create>
                                {{ __('Create this staff account') }}
                            </button>
                        </div>
                    </form>
                </x-ss.card>
            </section>

            {{-- WHO HOLDS WHAT. Full operators first, then scoped members, then withdrawn ones — the
                 controller orders the rows, because "who can do what" is the question this screen is
                 opened with and history belongs at the bottom. --}}
            <section class="ss-op-section" aria-labelledby="ss-op-operator-staff-register">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-operator-staff-register">{{ __('Who holds what') }}</h2>
                    <span class="ss-op-section__count">{{ $totalStaff }}</span>
                </div>

                @if (empty($rows))
                    <x-ss.empty
                        :title="__('No platform operators')"
                        :body="__('No account on this platform is a platform operator, which should not be possible on an installed system.')"
                        icon="user-off" />
                @endif

                @foreach ($rows as $row)
                    @php
                        $member = $row['user'];
                        $delegation = $row['delegation'];
                        $isSelf = (int) $member->id === (int) ($actor->id ?? 0);

                        if ($row['is_full']) {
                            $stateTone = 'warning';
                            $stateLabel = __('Full platform access');
                        } elseif ($delegation->isRevoked()) {
                            $stateTone = 'neutral';
                            $stateLabel = __('Withdrawn — holds nothing');
                        } else {
                            $stateTone = 'success';
                            $stateLabel = __(':count of :total capabilities', [
                                'count' => count($delegation->effectiveCapabilities()),
                                'total' => count($grantable),
                            ]);
                        }
                    @endphp

                    <x-ss.card
                        :title="$member->name"
                        class="mb-4"
                        data-ss-operator-staff-member="{{ $member->id }}">

                        <p>
                            <x-ss.status-badge :tone="$stateTone" :label="$stateLabel"
                                               data-ss-operator-staff-state="{{ $member->id }}" />
                        </p>

                        <dl class="row">
                            <dt class="col-sm-4">{{ __('Email address') }}</dt>
                            <dd class="col-sm-8">{{ $member->email }}</dd>

                            <dt class="col-sm-4">{{ __('What they may do') }}</dt>
                            <dd class="col-sm-8" data-ss-operator-staff-capabilities="{{ $member->id }}">
                                @if ($row['is_full'])
                                    {{ __('Everything on the platform, including managing operator staff.') }}
                                @elseif (empty($row['capabilities']))
                                    {{ __('Nothing. Every platform screen is refused.') }}
                                @else
                                    <ul class="mb-0">
                                        @foreach ($row['capabilities'] as $capability)
                                            <li>{{ __(\App\Support\Iam\OperatorCapabilities::labelKey($capability)) }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </dd>

                            @if ($delegation !== null)
                                <dt class="col-sm-4">{{ __('Why') }}</dt>
                                <dd class="col-sm-8">{{ $delegation->note }}</dd>

                                <dt class="col-sm-4">{{ __('Delegated by') }}</dt>
                                <dd class="col-sm-8">
                                    {{ __('Operator :id', ['id' => $delegation->grantedBy]) }}
                                    @if ($delegation->createdAt)
                                        &mdash; {{ $delegation->createdAt }}
                                    @endif
                                </dd>

                                @if ($delegation->isRevoked())
                                    <dt class="col-sm-4">{{ __('Withdrawn') }}</dt>
                                    <dd class="col-sm-8">{{ $delegation->revokedAt }}</dd>
                                @endif
                            @endif
                        </dl>

                        @if ($isSelf)
                            <x-ss.help>
                                {{ __('This is your own account. You cannot delegate your own access away from this screen — an operator who narrowed themselves could not widen themselves back, and with one operator account that would lock the platform out.') }}
                            </x-ss.help>
                        @elseif (! $installed)
                            <x-ss.help>
                                {{ __('Nothing can be changed until delegation is installed in this environment.') }}
                            </x-ss.help>
                        @else
                            <form method="POST" action="{{ route('platform.staff.capabilities', $member->id) }}" class="mt-3">
                                @csrf

                                <fieldset>
                                    <legend class="ss-field__label">{{ __('Change what they may do') }}</legend>

                                    <div class="row g-2">
                                        @foreach ($grantable as $capability)
                                            <div class="col-md-6">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox"
                                                           id="operator_staff_{{ $member->id }}_{{ $capability }}"
                                                           name="capabilities[]"
                                                           value="{{ $capability }}"
                                                           @checked(in_array($capability, $row['is_full'] ? [] : $row['capabilities'], true))>
                                                    <label class="form-check-label" for="operator_staff_{{ $member->id }}_{{ $capability }}">
                                                        {{ __(\App\Support\Iam\OperatorCapabilities::labelKey($capability)) }}
                                                    </label>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>

                                    <div class="mt-2">
                                        <label class="ss-field__label" for="operator_staff_{{ $member->id }}_note">{{ __('Why this change') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                        <input class="form-control" type="text" maxlength="255" required
                                               id="operator_staff_{{ $member->id }}_note" name="note"
                                               aria-describedby="operator_staff_{{ $member->id }}_note_hint">
                                        <span class="ss-field__hint d-block" id="operator_staff_{{ $member->id }}_note_hint">
                                            @if ($row['is_full'])
                                                {{ __('Saving this narrows a full operator down to the boxes you ticked. Ticking none leaves them with no platform access.') }}
                                            @else
                                                {{ __('Saving this replaces what they hold with the boxes you ticked. Ticking none leaves them with no platform access.') }}
                                            @endif
                                        </span>
                                    </div>

                                    <button type="submit" class="ss-btn ss-btn--primary mt-2"
                                            data-ss-operator-staff-save="{{ $member->id }}">
                                        {{ __('Save what they may do') }}
                                    </button>
                                </fieldset>
                            </form>

                            @if ($delegation !== null && ! $delegation->isRevoked())
                                <form method="POST" action="{{ route('platform.staff.revoke', $member->id) }}" class="d-inline mt-3">
                                    @csrf
                                    <button type="submit" class="ss-btn ss-btn--secondary"
                                            data-ss-operator-staff-revoke="{{ $member->id }}">
                                        {{ __('Withdraw all platform access') }}
                                    </button>
                                </form>
                            @endif

                            @if ($delegation !== null)
                                <form method="POST" action="{{ route('platform.staff.restore', $member->id) }}" class="d-inline mt-3">
                                    @csrf
                                    <button type="submit" class="ss-btn ss-btn--secondary show_confirm"
                                            data-confirm="{{ __('Give this member every platform capability again?') }}"
                                            data-ss-operator-staff-restore="{{ $member->id }}">
                                        {{ __('Give them full platform access') }}
                                    </button>
                                </form>
                            @endif
                        @endif
                    </x-ss.card>
                @endforeach
            </section>

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and the three rules that govern it. All three
             paragraphs were the first and widest thing on the page before this recompose; they are
             demoted, not deleted. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('Platform access is all or nothing by default: anybody who signs in as a platform operator can open every platform screen. Delegating gives one person a named part of it instead, and nothing else.') }}
                </p>
                <p class="ss-op-note__body">
                    {{ __('An operator with no delegation holds everything, so the platform can never be locked out of itself. Withdrawing a delegation leaves that person with no platform access at all — it does not hand them everything back.') }}
                </p>
                <p class="ss-op-note__body">
                    {{ __('Managing operator staff cannot be delegated. Only an operator who holds full access can open this screen, so nobody can widen their own access from here.') }}
                </p>
            </div>
        </aside>
    </div>
</div>

<script>
    /*
     * The role-template buttons. They tick checkboxes and nothing else: no markup is built from a
     * string and no value is interpolated into script source, which is CLAUDE.md's rule about Blade
     * inside script (a Blade echo escapes HTML, not JavaScript — a backtick and a dollar-brace
     * run). The capability names arrive as a space-separated `data-` attribute of first-party
     * constants and are only ever compared to a checkbox's own `value`.
     *
     * AND THIS SENTENCE USED TO SPELL THE ECHO OUT, WHICH BROKE THE PAGE. A JavaScript comment is
     * not a Blade comment: an empty double-brace echo written here as PROSE compiled to a bare
     * `e()` call and the whole screen answered HTTP 500 — *"Too few arguments to function e(), 0
     * passed"*, a message naming neither Blade nor a comment. It is CLAUDE.md's
     * census-reads-comments hazard arriving in the sentence that was describing it, and it was
     * caught by `OperatorPlatformNavigationTest` driving the route rather than by anything in this
     * slice's own files, because asserting a handler's returned VIEW NAME never renders it.
     * `OperatorCapabilityDelegationTest` now renders the screen for that reason.
     */
    document.addEventListener('DOMContentLoaded', function () {
        var buttons = document.querySelectorAll('[data-ss-operator-staff-template]');

        Array.prototype.forEach.call(buttons, function (button) {
            button.addEventListener('click', function () {
                var wanted = (button.getAttribute('data-ss-capabilities') || '').split(' ');
                var boxes = document.querySelectorAll('[data-ss-operator-staff-capability]');

                Array.prototype.forEach.call(boxes, function (box) {
                    box.checked = wanted.indexOf(box.value) !== -1;
                });
            });
        });
    });
</script>
@endsection
