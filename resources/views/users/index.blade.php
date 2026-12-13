@extends('layouts.app')

@section('page-title')
{{ __('Users') }}
@endsection

@section('breadcrumb')
<li aria-current="page" class="ss-breadcrumb__item">{{ __('Users') }}</li>
@endsection

@section('action-button')
<div class="text-end d-flex gap-1 all-button-box justify-content-md-end justify-content-center">
    {{-- P2-05-5. `data-bs-original-title` is the tooltip plugin's own storage, not an accessible
         name, and there was no `title` here at all -- so this control was unnamed from the
         moment it rendered rather than only after the plugin initialised. --}}
    <a href="{{ route('user.list') }}"
        class="ss-btn ss-btn--secondary ss-btn--sm ss-btn--icon"
        data-bs-placement="top" data-bs-toggle="tooltip" title="{{ __('List View') }}"
        aria-label="{{ __('List View') }}">
        <i class="ti ti-list" aria-hidden="true"></i>
    </a>
    @permission('Create User')
    <a href="#" class="ss-btn ss-btn--primary ss-btn--sm" data-ajax-popup="true" data-size="md"
        data-title="{{ __('Add User') }}"
        data-url="{{ route('users.create') }}"
        data-bs-placement="top" data-bs-toggle="tooltip" title="{{ __('Add User') }}">
        <i class="ti ti-plus" aria-hidden="true"></i>
        <span>{{ __('Add User') }}</span>
    </a>
    @endpermission
</div>
@endsection

@section('content')
@include('layouts.includes.store-syria-ds')

{{--
    P2.5-F-02 -- A COMPOSITION REDESIGN OF THE STAFF ROSTER, NOT A REPAIR OF IT.

    The sibling roster `/deliveryboy` was redesigned first and this screen is its twin: the same
    host `card > card-inner > card-header` shell, the same type-badge-as-heading inversion, the same
    gated tile in an ungated grid column. The owner's bar says "when a layout is weak, redesign its
    composition instead of applying another minor patch", so the two rosters are now composed the
    same way -- `.ss-card` with a header, a body of facts and a footer of actions -- rather than one
    of them being premium and the other being the same screen with better contrast.

    Seven things were wrong with the composition. Each is a structural claim a test can hold.

    1. THE ROSTER DID NOT ANSWER THE QUESTION A STAFF ROSTER IS FOR. It showed the avatar, the name,
       the e-mail and `type` -- and `type` is `staff` for every colleague a merchant invites, so a
       ten-person roster rendered ten identical badges. What decides what a colleague may do is
       their ROLE, which the screen never showed: a merchant could not tell their accountant from
       their warehouse manager without opening each record. The role now appears on the card, read
       from the relation `UserController::index` eager-loads (one query for the page, not one per
       card -- the N+1 this display would otherwise introduce is the reason the `with()` is in the
       controller rather than here).

    2. WHETHER A COLLEAGUE CAN SIGN IN AT ALL WAS ENCODED IN AN ACTION. The only way to learn that
       a staff account was disabled was to open the kebab menu and read which of "Login Enable" /
       "Login Disable" it offered -- the state inferred from the verb that changes it. It is now a
       status badge on the card, beside the name, in the same dot-plus-text shape every other
       status in this admin uses (colour alone must not carry it, WCAG 1.4.1). `is_enable_login` was
       already on the row and already loaded, so this adds no query.

    3. THE CARD'S FIRST ELEMENT WAS THE TYPE BADGE AND THE NAME CAME AFTER THE AVATAR. The name is
       the card's subject, so it is now the card's title, next to a 2.5rem avatar, with the facts
       below it. (The heading LEVEL was already repaired -- see `StaffCardAccessibleNamesTest` --
       but the visual hierarchy still led with a word that is the same on every card.)

    4. THE STAFF MEMBER'S NAME WAS PAINTED IN `text-primary`, i.e. the merchant's own
       `--theme-color`, so the legibility of the one word a merchant scans for depended on a colour
       they chose in Settings -- about 2:1 on a white card for several of the shipped swatches. The
       name is now ordinary card ink. This is the same defect the driver roster carried.

    5. THE ROLE BADGE WAS `bg-primary` WITH THE HOST'S DEFAULT WHITE INK -- white on the merchant's
       brand fill, which fails on 4 of the 10 shipped presets (measured for the support thread's
       "Closed"/"Solved" badges: theme-2 2.19:1, theme-3, the default, 2.59:1, theme-6 3.66:1,
       theme-8 2.49:1). The type is now a neutral `x-ss.status-badge`, which paints from tokens.

    6. "LOGIN ENABLE" WAS 1.80:1 IN THE LIGHT SCHEME. Measured, not inferred: the host theme
       overrides `--bs-success-rgb` to `111, 217, 67` (`public/assets/css/style.css:55`), so
       `.text-success` resolves to that lime over the dropdown's `--bs-dropdown-bg: #ffffff`
       (`:3917`) -- 1.80:1, against 7.48:1 over the dark sheet's `#262f3f`. This is the mirror of
       the P2.5-WAVE-33 finding on `.text-danger` (4.00:1 light, 3.36:1 dark) one menu item above
       it, and it was missed because the light scheme is the one nobody re-measured. There is no
       `.ss-text-success` to swap in, and inventing one to colour a menu item would be a new design
       token for no information: the item's own words say what it does. The class comes off, which
       takes the label to the dropdown's own ink at 12.93:1. `ss-text-danger` STAYS on the disabling
       item -- it is the one that takes access away, and that token reads 9.12:1 / 7.48:1.

    7. TWO OF THE THREE LOGIN BRANCHES WERE BYTE-IDENTICAL. `@elseif ($user->is_enable_login == 0 &&
       $user->password == null)` and `@else` rendered exactly the same markup, so the condition
       decided nothing -- the dead-branch shape `menu/edit`'s census was written for. The two are
       now one branch, which is the same output with one fewer thing to keep in step.

    AND A DEAD INLINE-PHP BLOCK IS GONE: `$logo = asset(Storage::url('uploads/profile/'))` was
    assigned at the top of this file and never read -- the same dead assignment `support/edit`
    carried. (The directive that opened it is deliberately not spelled in this comment:
    `storeUncompiledBlocks()` runs BEFORE `compileComments()`, both non-greedy over the whole
    file, so its NAME inside a comment opens a raw block that runs to the next closing
    directive -- which is a ParseError on the first render, measured here, not a theory.)

    WHAT DID NOT CHANGE, deliberately: every `@permission` gate and the `@can('update', $user)`
    gate are byte-for-byte the ones that were here, in the same order, around the same controls. A
    composition change must not be able to move an authorisation quietly, and
    `StaffRosterCompositionTest` pins the gate set so it cannot.
--}}

<div class="delivery-user-cards ss-scope">
    <div class="row g-3">
        {{-- THE EMPTY STATE IS OUTSIDE EVERY PERMISSION GATE. A merchant who cannot create a user
             is exactly the merchant who cannot make this screen non-empty by acting on it, so
             putting the explanation inside `@permission('Create User')` would leave them with a
             blank page at HTTP 200 -- the defect the driver roster recorded and the reason
             `DeliveryBoyEmptyStateTest` asserts the same two halves. --}}
        @if ($users->isEmpty())
            <div class="col-12">
                <x-ss.empty
                    icon="users"
                    :title="__('No team members yet')"
                    :body="__('Colleagues you add appear here with their role and whether they can sign in.')" />
            </div>
        @endif
        @foreach ($users as $user)
        @php
            /* READ DEFENSIVELY. The roles relation is eager-loaded by the controller; reading it
               through `data_get()` keeps the roster rendering -- rather than answering HTTP 500 --
               on an account whose role rows were removed, and on any future caller of this view
               that does not eager-load. The identity fields are read directly: a user with no name
               or e-mail is a broken record, not a configuration. */
            $ssRoleNames = collect(data_get($user, 'roles', []))->pluck('name')->filter()->values();
            $ssLoginOn = (int) data_get($user, 'is_enable_login') === 1;
        @endphp
        <div class="col-12 col-md-6 col-xl-3">
            <article class="ss-card h-100 d-flex flex-column">
                <div class="ss-card__header">
                    <div class="d-flex align-items-center gap-3 ss-grow">
                        <span class="ss-avatar ss-avatar--lg">
                            {{-- P2.5 staff-card-a11y (b). THIS `<img>` HAD NO `alt` ATTRIBUTE AT
                                 ALL -- not `alt=""`, absent -- and it was the ONLY content of an
                                 `<a target="_blank">`, so the LINK had no accessible name either.
                                 Measured in Chromium over CDP: `name="" len=0 from=` for the image
                                 and for all three links.

                                 `alt=""` WOULD HAVE BEEN THE PLAUSIBLE WRONG REPAIR. It is correct
                                 markup for decoration and was wrong there: it leaves the link
                                 nameless while *looking* deliberate.

                                 THE ANCHOR IS NOW GONE RATHER THAN NAMED, which is the composition
                                 answer to a naming defect. It opened the raw upload in a new tab
                                 with no warning (SC 3.2.5 advisory, reported by this file and left
                                 unrepaired because removing it is a behaviour change -- this
                                 redesign is where that change belongs). Viewing a colleague's photo
                                 full-size is not a task a staff roster exists for; the photo is
                                 changed in Edit, which is one control away. The `alt` stays
                                 descriptive rather than becoming `alt=""`: the image is still
                                 announced in an image list, and there is no longer a link for it to
                                 leave nameless. --}}
                            <img src="{{ !empty($user->profile_image) ? get_file($user->profile_image) : asset('images/avatar-placeholder.svg') }}"
                                alt="{{ __('Profile photo of :name', ['name' => $user->name]) }}">
                        </span>

                        <div class="ss-grow" style="min-width: 0;">
                            {{-- PACKAGE A. h2, not h3: the shared layout emits the page title as the
                                 document's h1 (`layouts/app.blade.php`), so h2 is the only level
                                 that neither skips nor reverses. The type scale comes from
                                 `.ss-card__title` now that this is a design-system card. --}}
                            <h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize">
                                <bdi>{{ $user->name }}</bdi>
                            </h2>
                            <x-ss.status-badge
                                :tone="$ssLoginOn ? 'success' : 'neutral'"
                                :label="$ssLoginOn ? __('Sign-in enabled') : __('Sign-in disabled')" />
                        </div>
                    </div>
                </div>

                <div class="ss-card__body ss-grow">
                    <dl class="ss-deflist">
                        <dt class="ss-deflist__key">{{ __('Email') }}</dt>
                        <dd class="ss-deflist__val"><bdi>{{ $user->email }}</bdi></dd>

                        <dt class="ss-deflist__key">{{ __('Role') }}</dt>
                        <dd class="ss-deflist__val">
                            @if ($ssRoleNames->isNotEmpty())
                                <bdi>{{ $ssRoleNames->join(', ') }}</bdi>
                            @else
                                <span class="ss-muted">{{ __('No role assigned') }}</span>
                            @endif
                        </dd>

                        <dt class="ss-deflist__key">{{ __('Account type') }}</dt>
                        <dd class="ss-deflist__val text-capitalize">{{ ucfirst($user->type) }}</dd>
                    </dl>
                </div>

                <div class="ss-card__footer ss-card__footer--between">
                    {{-- EDIT IS VISIBLE, the rest stay behind the menu. Editing a colleague is the
                         action a merchant takes most on this screen and it was three interactions
                         away: open the kebab, find the item, click it. The credential reset, the
                         deletion and the sign-in switch stay in the menu, each inside the same gate
                         it already had. --}}
                    @permission('Edit User')
                    <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm"
                        data-url="{{ route('users.edit', $user->id) }}" data-size="md"
                        data-ajax-popup="true" data-title="{{ __('Update User') }}">
                        <i class="ti ti-edit" aria-hidden="true"></i>
                        <span>{{ __('Edit') }}</span>
                    </a>
                    @endpermission

                    <div class="ms-auto">
                        <div class="btn-group card-option">
                            {{-- P2.5 staff-card-a11y (a). THE NAME WAS NOT MISSING, IT WAS JUNK,
                                 which is why nothing had caught it. This button carried no
                                 `aria-label`, no `title` and no text node, and its only child was
                                 `<i class="feather icon-more-vertical">` --
                                 `public/assets/fonts/feather.css:278` gives
                                 `.icon-more-vertical:before` the content `"\e89a"`. CSS generated
                                 content is step 2F of the accessible-name computation, so Chromium
                                 computed `name="U+E89A" len=1` on all three cards: one Private-Use
                                 codepoint. Silence on VoiceOver, garbage on a braille display --
                                 and NOT empty, so an "is the name non-empty" check passes while the
                                 control is unusable.

                                 AND IT NAMES THE STAFF MEMBER. Three kebabs all announced "Actions"
                                 satisfy SC 4.1.2 and are still unusable -- the same rule
                                 `ProductGalleryImageActionNamesTest` pins for the gallery tiles.

                                 `aria-hidden` on the `<i>` is the second half: without it the glyph
                                 remains a name source behind the label. P2.5-WAVE-4b made the glyph
                                 `ti ti-dots-vertical`; Tabler draws its glyphs the same way, so both
                                 halves are still load-bearing. --}}
                            <button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown"
                                aria-haspopup="true" aria-expanded="false"
                                aria-label="{{ __('Actions for :name', ['name' => $user->name]) }}">
                                <i class="ti ti-dots-vertical" aria-hidden="true"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-end">
                                @permission('Reset Password')
                                <a href="#" class="dropdown-item"
                                    data-url="{{ route('stores.reset.password', \Crypt::encrypt($user->id)) }}"
                                    data-ajax-popup="true" data-size="md" data-title="{{ __('Change Password') }}">
                                    <i class="ti ti-key" aria-hidden="true"></i>
                                    <span class="ms-2">{{ __('Reset Password') }}</span>
                                </a>
                                @endpermission
                                {{-- P2-05-5. WAS `@permission('Mange User Login')` -- a name that is
                                     SEEDED NOWHERE, in either spelling: "Mange" is a typo for
                                     "Manage", and `grep` finds the string exactly once in the whole
                                     codebase, here. Laratrust answers false for a name nothing holds,
                                     so this control was hidden from EVERY principal, the tenant owner
                                     included, and nothing reported an error. The P2-02-13 shape again.

                                     It is now the SAME CHECK THE HANDLER MAKES.
                                     `UserController::userLoginManage` gates on
                                     `can('update', $user)` -- a POLICY, not a permission name -- and
                                     `UserPolicy::update` requires `Edit User` plus the tenant and
                                     platform-admin rules. Mirroring it means the control appears
                                     exactly when it would work, rather than never.

                                     `@can` with a POLICY is not the `@can('Some Permission')` trap
                                     CLAUDE.md warns about: that one is always false because
                                     `permissions_as_gates => false` disables Laratrust's bridge into
                                     the Gate. A real policy ability is unaffected by that setting. --}}
                                @can('update', $user)
                                @if ($user->is_enable_login == 1)
                                <a href="{{ route('users.enable.login', \Crypt::encrypt($user->id)) }}"
                                    class="dropdown-item">
                                    <i class="ti ti-road-sign" aria-hidden="true"></i>
                                    {{-- P2.5-WAVE-33. WAS `class="text-danger"`, which renders plain `red` -- 4.00:1 in light and
                                         3.36:1 on the dark dropdown, below AA in BOTH themes, on the word that says this
                                         account cannot sign in. The host utility cannot be overridden (see the
                                         .ss-text-danger note in store-syria-ds.css); the class comes off the markup. --}}
                                    <span class="ms-2 ss-text-danger">{{ __('Disable login for :name', ['name' => $user->name]) }}</span>
                                </a>
                                @else
                                <a href="{{ route('users.enable.login', \Crypt::encrypt($user->id)) }}"
                                    class="dropdown-item">
                                    <i class="ti ti-road-sign" aria-hidden="true"></i>
                                    <span class="ms-2">{{ __('Enable login for :name', ['name' => $user->name]) }}</span>
                                </a>
                                @endif
                                @endcan
                                @permission('Delete User')
                                {!! Form::open(['method' => 'DELETE', 'route' => ['users.destroy', $user->id], 'class' => 'd-inline']) !!}
                                <a href="#" class="bs-pass-para dropdown-item show_confirm" data-confirm="{{ __('Are You Sure?') }}"
                                    data-text="{{ __('This action can not be undone. Do you want to continue?') }}" data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}"
                                    data-confirm-yes="delete-form-{{ $user->id }}"><i class="ti ti-trash" aria-hidden="true"></i>
                                    <span class="ms-2">{{ __('Delete') }}</span>
                                </a>
                                {!! Form::close() !!}
                                @endpermission
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        </div>
        @endforeach
        {{-- THE COLUMN IS INSIDE THE GATE. It was not: the tile was wrapped in
             `@permission('Create User')` while its `col-lg-3` wrapper sat outside, so a merchant
             holding `Manage User` but not `Create User` received an empty quarter-width cell at the
             end of the grid. The grid classes also disagreed with the cards' (`col-lg-3 col-sm-6
             col-md-6` against `col-xxl-3 col-lg-4 col-sm-6 col-md-4`), so the tile was a different
             width from every card beside it at two breakpoints. --}}
        @permission('Create User')
        <div class="col-12 col-md-6 col-xl-3">
            <a class="btn-addnew-project h-100" data-url="{{ route('users.create') }}" data-title="{{ __('Add User') }}"
                data-ajax-popup="true" style="cursor: pointer;">
                <div class="ss-btn ss-btn--primary ss-btn--sm ss-btn--icon" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ __('Add User') }}">
                    <i class="ti ti-plus" aria-hidden="true"></i>
                </div>
                {{-- P2.5 staff-card-a11y (c), the half the finding did not mention. Repairing only
                     the staff cards would have left the outline h2, h3, h3, h3, h6 -- the skip
                     SHORTENED from four levels to three rather than removed. This tile is a sibling
                     of the staff cards, so it takes the same level; `class="h6"` keeps its size. --}}
                <h2 class="h6 mt-4 mb-2">{{ __('Create New User') }}</h2>
                <p class="ss-muted text-center mb-0">{{ __('Click here to Create New User') }}</p>
            </a>
        </div>
        @endpermission
    </div>
</div>
{!! $users->links('layouts.global-pagination') !!}
@endsection
