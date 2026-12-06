{{--
    OWNER RULING J45 — WHO AN ANNOUNCEMENT IS FOR, CHOSEN ONCE AND USED TWICE.

    A COMPONENT RATHER THAN THE SAME MARKUP IN TWO FORMS, and that is a measured hazard rather than
    tidiness. `platform/maintenance.blade.php` carries a prefilled edit form PER ANNOUNCEMENT plus a
    "write a new one" form, so this picker would be written twice in one file. CLAUDE.md records
    exactly what that costs: a mutation applied to one of several identical prints "was reported as
    killed" while the others stayed open, and five uncovered copies were found that way. One source,
    two call sites, one thing to change.

    NOT TAILWIND: `.ss-` classes plus the vendored Bootstrap 5 layout utilities. `@vite` appears in
    zero views here and there is no `public/build`, so a utility class written here would not paint.

    NO DIRECTION IS PINNED: no `ml-`/`mr-`/`ps-`/`pe-`, no `text-left`, no `dir`. The layout forces
    `dir="rtl"` for an Arabic principal and this mirrors with it. `mb-*` is block direction and safe.

    EVERY STRING IS A SINGLE `__()` LITERAL. CLAUDE.md records that a key split across concatenation
    "is satisfied by the English fallback while the real key stays untranslated and the Arabic
    merchant reads English" — so no label here is assembled from parts, and the count in the pilot
    hint goes through `:count` rather than through `.`.

    THE AUDIENCE IS SHOWN WITH ITS COST, AND THE PILOT WARNING IS J47 SPEAKING.

    > J47 — Keep internal pilot membership details private unless explicitly intended for merchant
    > disclosure.

    A merchant who receives a notice their neighbour did not can infer that SOME audience applied to
    them. That inference is inherent in targeting and no implementation removes it; what IS removed
    is learning the axis, the group name or the membership list — `MaintenanceAnnouncements::live()`
    hands the banner the title, body, severity and window and nothing else, and
    `MaintenanceAnnouncementAudienceTest` drives a real banner to prove the slug never reaches it.
    The person who should be told about the residual inference is the person CHOOSING the audience,
    so the hint says it here, on the operator's own screen, rather than in a document.
--}}
@props([
    'id',                      // unique per form, so two pickers on one page keep distinct labels
    'audiences',               // AnnouncementAudience::ALL
    'labels',                  // the translated label per audience
    'pilotGroups' => [],       // slug => member count, from FeatureControl::pilotGroups()
    'selectedType' => 'everyone',
    'selectedKey' => '',
    'frozen' => false,        // J45: this announcement has already been sent; the audience is history
])

<div class="ss-field">
    <label class="ss-label" for="aud-type-{{ $id }}">{{ __('Who it is for') }}</label>

    <select class="ss-select" id="aud-type-{{ $id }}" name="audience_type" @disabled($frozen)
            aria-describedby="aud-type-{{ $id }}-help">
        @foreach ($audiences as $audience)
            <option value="{{ $audience }}" @selected($audience === $selectedType)>
                {{ $labels[$audience] ?? $audience }}
            </option>
        @endforeach
    </select>

    @if ($frozen)
        {{-- THE FORM STILL POSTS THE AUDIENCE IT IS SHOWING, and that is not belt-and-braces.

             A disabled control posts NOTHING, so without these the save would arrive carrying no
             audience at all -- and a handler that read an absent field as "everyone" would then
             widen a targeted announcement on a save that only fixed a typo. The handler is written
             not to (`refuseARetargetOfSomethingAlreadySent()` tests the field's presence, and
             `MaintenanceAnnouncements::save()` keeps the stored audience regardless), so this is
             the third of three independent reasons the widening cannot happen -- stated here
             because a reader of this form should not have to go and check the other two. --}}
        <input type="hidden" name="audience_type" value="{{ $selectedType }}">
        <input type="hidden" name="audience_key" value="{{ $selectedKey }}">
    @endif

    <x-ss.field-help :for="'aud-type-' . $id">
        @if ($frozen)
            {{-- ONE LITERAL, NOT A SENTENCE ASSEMBLED FROM PARTS: the operator reading Arabic
                 reads Arabic, and the whole sentence is one key a translator can find. --}}
            {{ __('This announcement has already been sent, so who it reaches can no longer be changed. Its wording, its urgency and its dates are still editable; to reach a different audience, write a new one.') }}
        @else
            {{ __('Every merchant sees a platform-wide announcement. A targeted one reaches only the merchants it names, and they are never told that it was targeted or how.') }}
        @endif
    </x-ss.field-help>
</div>

<div class="ss-field">
    <label class="ss-label" for="aud-key-{{ $id }}">{{ __('Plan, store or group') }}</label>

    {{-- ONE TEXT INPUT FOR THREE AXES, NOT THREE CONTROLS. Which axis is chosen decides what the
         value means, and three inputs would let an operator fill two of them — a form that can
         express a contradiction. The handler refuses a store or plan id no row carries and names
         the reason, so a mistyped digit is caught at the form rather than discovered as a notice
         nobody saw. --}}
    <input class="ss-input" id="aud-key-{{ $id }}" type="text" name="audience_key" maxlength="191"
           value="{{ $selectedKey }}" aria-describedby="aud-key-{{ $id }}-help"
           list="aud-groups-{{ $id }}" @disabled($frozen)>

    @if ($pilotGroups !== [])
        {{-- A `datalist` RATHER THAN A SELECT, because the field also takes a plan or store number
             and because a group an operator is ABOUT to populate has no row to list yet. The
             handler allows an empty group deliberately; see its docblock. --}}
        <datalist id="aud-groups-{{ $id }}">
            @foreach ($pilotGroups as $slug => $members)
                <option value="{{ $slug }}">
                    {{ __('Internal group with :count stores', ['count' => $members]) }}
                </option>
            @endforeach
        </datalist>
    @endif

    <x-ss.field-help :for="'aud-key-' . $id">
        {{ __('Leave this empty for every merchant. For one plan or one store, give its number. For an internal group, give its name — a group with no stores in it yet is allowed, and the announcement will reach whoever is added later.') }}
    </x-ss.field-help>
</div>
