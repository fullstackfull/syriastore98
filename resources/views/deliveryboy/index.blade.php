@extends('layouts.app')

@section('page-title')
    {{ __('DeliveryBoy') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('DeliveryBoy') }}</li>
@endsection

@section('action-button')
    <div class="text-end d-flex all-button-box justify-content-md-end justify-content-center">
        <a href="{{ route('deliveryboy.list') }}" data-bs-toggle="tooltip" data-bs-original-title="{{ __('List View') }}" class="btn btn-sm btn-primary btn-icon " aria-label="{{ __('List View') }}">
                <i class="ti ti-list"></i>
            </a>
        @permission('Create DeliveryBoy')
        <a href="#" class="btn btn-sm btn-primary btn-badge mx-1" data-ajax-popup="true" data-size="md" data-title="{{__('Create DeliveryBoy')}}"
            data-url="{{ route('deliveryboy.create') }}" data-bs-toggle="tooltip" title="{{ __('Add DeliveryBoy') }}" aria-label="{{__('Create DeliveryBoy')}}">
            <i class="ti ti-plus"></i>
        </a>
        @endpermission
    </div>
@endsection
@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P2.5-F-02 -- A COMPOSITION REDESIGN OF THE DRIVER ROSTER, NOT A REPAIR OF IT.

        This screen is one of the thinnest in the aiming list (2 controls), and the owner's bar says
        a thin screen is where composition has the most to change: "layout, information hierarchy,
        iconography, spacing and responsiveness are the work ... when a layout is weak, redesign its
        composition instead of applying another minor patch". Six things were wrong with the
        composition, and each is a structural claim a test can hold rather than a matter of taste.

        1. THE HEADING OF EACH CARD WAS THE DRIVER'S TYPE AND NOT THEIR NAME. The first element was
           `<h6>` wrapping a `<div class="badge">` of `type`, and the name came later as `<h4>`. So a
           twelve-driver roster read h6,h4,h6,h4 ... -- an outline that both skips levels and puts
           the one word a merchant scans for (who) below a label that is the same on almost every
           card. The name is now the card's heading and the type is a badge, which is what a badge
           is for.

        2. THE ROSTER DID NOT ANSWER THE QUESTION A ROSTER IS FOR. It showed avatar, name, e-mail
           and type -- not the phone number, and not what the driver costs. A merchant looking at
           this screen is deciding who to put on an order. `contact`, `commission_percentage` and
           `is_commission_enabled` were already on the record and already loaded; showing them adds
           NO query. Nothing here changes the stored commission or how it is calculated; the screen
           only reports what the record holds, and says so plainly when a field is empty rather than
           leaving a gap a merchant has to interpret.

        3. THE ONLY WAY TO ACT ON A DRIVER WAS A DOTS MENU. Edit -- the action a merchant takes most
           -- is now a visible control in the card's footer, with the credential and destructive
           actions kept behind the menu. The permission gates are UNCHANGED, each action still sits
           inside the same `@permission`, and no principal gains anything.

        4. A MERCHANT WITHOUT `Create DeliveryBoy` GOT AN EMPTY GRID CELL. The "create" tile was
           gated but its `col-lg-3` wrapper was not, so the permission-less merchant received an
           empty quarter-width column at the end of the grid -- the residue of the empty-PAGE defect
           the note below records, in the tail of the same file. The column is now inside the gate.

        5. THE DRIVER'S NAME WAS PAINTED IN THE MERCHANT'S OWN COLOUR. `text-primary` resolves to
           `--theme-color`, which a merchant chooses, so the legibility of every name on the screen
           depended on that choice; measured on the host's own swatches it can reach 2:1 on a white
           card. Names now take the design system's ink.

        6. THE AVATAR WAS A LINK TO THE RAW IMAGE FILE, WRAPPING AN `<img>` WITH NO `alt`. Every
           card therefore contained an unnamed link whose destination was an upload. The avatar is
           decoration beside a name that is already there, so it is `aria-hidden` -- and where there
           is no image the initial shows, which is the design system's own `.ss-avatar` behaviour
           rather than a placeholder file.

        `<bdi>` AROUND THE NAME AND E-MAIL, for the reason `customer/grid.blade.php` records: a
        Latin run inside an Arabic block otherwise lands at the opposite edge from the label above
        it. RESPONSIVENESS: one card per row on a phone instead of two at `col-sm-6`, which put an
        avatar, a name, a badge and three labelled values into 160px.

        WHAT IS PRESERVED DELIBERATELY: the empty state is still UNGATED and still carries the same
        icon, title and body, for the reason below; the AJAX popup attributes, the delete form and
        its confirm dialog are unchanged; `deliveryboy.list` is still the alternative view.

        NOT CLAIMED: no capture was taken and nobody has looked at this screen. The redesign's
        composition is asserted structurally by `DeliveryBoyRosterCompositionTest`; its appearance
        belongs to the held capture stage.
    --}}

    {{-- An empty collection used to render an empty PAGE, and it was invisible for the usual
         reason: HTTP 200, the right title, the right breadcrumb, perfect chrome, and nothing
         between them. The only column outside the loop is the "create" card, and that card is
         inside `@permission('Create DeliveryBoy')` -- so a merchant holding `Manage Deliveryboy`
         alone, on a store with no drivers, which is every store on its first day, was shown four
         nested empty divs: measured at 190 characters of markup and ZERO characters of visible
         text.

         The empty state is therefore UNGATED. It is the one thing that must render for the
         merchant who cannot create a driver, because they are the merchant who cannot make the
         screen non-empty by acting on it; the create affordance stays inside the permission.
         `DeliveryBoyEmptyStateTest` asserts both halves, and asserts the state is not inside a
         `@permission` span, because putting it there is the mistake that made this screen blank. --}}
    <div class="delivery-user-cards ss-scope">
        <div class="row g-3">
            @if ($deliveryboys->isEmpty())
                <div class="col-12">
                    <x-ss.empty
                        icon="truck-delivery"
                        :title="__('No delivery drivers yet')"
                        :body="__('Drivers you add appear here, ready to be assigned to orders.')" />
                </div>
            @endif
            @foreach ($deliveryboys as $deliveryboy)
                @php
                    /* READ DEFENSIVELY, AND NOT TO SATISFY A TEST FIXTURE. `delivery_boys`'
                       commission columns are exactly the pair this project once recorded as
                       ABSENT before a dump refuted it, and GATE F exists because a column can be
                       missing on an environment that has not run every migration. A roster that
                       answers HTTP 500 because one column is not there is worse than a roster that
                       says "not enabled", so every optional field is read through `data_get()`.
                       The identity fields above are not: a driver with no name or e-mail is a
                       broken record, not a configuration. */
                    $ssContact = data_get($deliveryboy, 'contact');
                    $ssCommissionOn = (bool) data_get($deliveryboy, 'is_commission_enabled');
                    $ssCommission = data_get($deliveryboy, 'commission_percentage');
                @endphp
                <div class="col-12 col-md-6 col-xl-3">
                    <article class="ss-card h-100 d-flex flex-column">
                        <div class="ss-card__header">
                            <div class="d-flex align-items-center gap-3 ss-grow">
                                <span class="ss-avatar ss-avatar--lg" aria-hidden="true">
                                    {{-- Owner visual review: the committed placeholder, the same as /profile and
                                         the users DataTable (users/index.blade.php) -- never a /storage/ path, which
                                         404s on a fresh checkout. VisualAcceptanceCorrectionsTest pins all five surfaces. --}}
                                    <img src="{{ !empty($deliveryboy->profile_image) ? asset($deliveryboy->profile_image) : asset('images/avatar-placeholder.svg') }}" alt="">
                                </span>

                                <div class="ss-grow" style="min-width: 0;">
                                    <h2 class="ss-card__title h6 mb-1 text-truncate text-capitalize">
                                        <bdi>{{ $deliveryboy->name }}</bdi>
                                    </h2>
                                    <x-ss.status-badge
                                        :tone="strtolower((string) $deliveryboy->type) === 'deliveryboy' ? 'info' : 'neutral'"
                                        :label="ucfirst((string) $deliveryboy->type)" />
                                </div>
                            </div>
                        </div>

                        <div class="ss-card__body ss-grow">
                            <dl class="ss-deflist">
                                <dt class="ss-deflist__key">{{ __('Email') }}</dt>
                                <dd class="ss-deflist__val"><bdi>{{ $deliveryboy->email }}</bdi></dd>

                                <dt class="ss-deflist__key">{{ __('Phone') }}</dt>
                                <dd class="ss-deflist__val">
                                    @if (filled($ssContact))
                                        <bdi>{{ $ssContact }}</bdi>
                                    @else
                                        <span class="ss-muted">{{ __('Not provided') }}</span>
                                    @endif
                                </dd>

                                <dt class="ss-deflist__key">{{ __('Commission') }}</dt>
                                <dd class="ss-deflist__val">
                                    @if ($ssCommissionOn && filled($ssCommission))
                                        {{ $ssCommission }}%
                                    @else
                                        <span class="ss-muted">{{ __('Not enabled') }}</span>
                                    @endif
                                </dd>
                            </dl>
                        </div>

                        <div class="ss-card__footer ss-card__footer--between">
                            @permission('Edit Deliveryboy')
                                <a href="#" class="ss-btn ss-btn--secondary ss-btn--sm"
                                    data-url="{{ route('deliveryboy.edit', $deliveryboy->id) }}" data-size="md"
                                    data-ajax-popup="true" data-title="{{ __('Update DeliveryBoy') }}">
                                    <i class="ti ti-edit" aria-hidden="true"></i>
                                    <span>{{ __('Edit') }}</span>
                                </a>
                            @endpermission

                            <div class="btn-group card-option ms-auto">
                                <button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown"
                                    aria-haspopup="true" aria-expanded="false"
                                    aria-label="{{ __('More actions') }}: {{ $deliveryboy->name }}">
                                    <i class="ti ti-dots-vertical" aria-hidden="true"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    @permission('Reset password Deliveryboy')
                                        <a href="#" class="dropdown-item"
                                            data-url="{{ route('deliveryboy.reset', \Crypt::encrypt($deliveryboy->id)) }}"
                                            data-ajax-popup="true" data-size="md" data-title="{{ __('Change Password') }}">
                                            <i class="ti ti-key" aria-hidden="true"></i>
                                            <span class="ms-2">{{ __('Reset Password') }}</span>
                                        </a>
                                    @endpermission
                                    @permission('Delete Deliveryboy')
                                        {!! Form::open(['method' => 'DELETE', 'route' => ['deliveryboy.destroy', $deliveryboy->id], 'class' => 'd-inline']) !!}
                                        <a href="#" class="bs-pass-para dropdown-item show_confirm" data-confirm="{{ __('Are You Sure?') }}"
                                            data-text="{{ __('This action can not be undone. Do you want to continue?') }}" data-text-yes="{{ __('Yes') }}" data-text-no="{{ __('No') }}"
                                            data-confirm-yes="delete-form-{{ $deliveryboy->id }}"><i class="ti ti-trash" aria-hidden="true"></i>
                                            <span class="ms-2">{{ __('Delete') }}</span>
                                        </a>
                                        {!! Form::close() !!}
                                    @endpermission
                                </div>
                            </div>
                        </div>
                    </article>
                </div>
            @endforeach
            @permission('Create DeliveryBoy')
                <div class="col-12 col-md-6 col-xl-3">
                    <a class="btn-addnew-project h-100" data-url="{{ route('deliveryboy.create') }}" data-title="{{ __('Create DeliveryBoy') }}"
                        data-ajax-popup="true" style="cursor: pointer; ">
                        <div class="btn btn-sm btn-primary btn-badge" data-bs-toggle="tooltip" data-bs-placement="top" title="{{ __('Add DeliveryBoy') }}">
                            <i class="ti ti-plus" aria-hidden="true"></i>
                        </div>
                        <h2 class="h6 mt-4 mb-2">{{ __('Create New DeliveryBoy') }}</h2>
                        <p class="ss-muted text-center mb-0">{{ __('Click here to Create New DeliveryBoy') }}</p>
                    </a>
                </div>
            @endpermission
        </div>
    </div>

@endsection
