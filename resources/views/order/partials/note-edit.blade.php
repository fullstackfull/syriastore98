{{--
    `ORD-005` — THE MERCHANT CORRECTS THE WORDING OF A NOTE THEY WROTE.
    =============================================================================================

    «السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة» — *allow editing delivery data
    and notes, within permissions and status*. The delivery-data half is the card from
    `order/partials/delivery-detail-edit.blade.php`; this is the notes half, and until it landed a
    note could be added and removed and never corrected.

    WHY THAT MATTERED RATHER THAN BEING A CONVENIENCE. A note whose `note_type` is `to_customer`
    is rendered on the SHOPPER's own order page. Deleting and re-writing one was the only way to
    fix a typo in it, and that moves the note to the bottom of the timeline under a new timestamp,
    so the record stops saying when the thing was said.

    =============================================================================================
    TWO THINGS ARE RENDERED HERE AND THEY HAVE DIFFERENT AUDIENCES.

    THE "EDITED" MARKER IS FOR EVERYONE, and it is the reason the edit door can exist at all. A
    commercial record that can change silently is worse than one that cannot change: a colleague
    reading the timeline has to be able to see that these are not the words that were first
    stored. `updated_at > created_at` is an honest signal here and was measured before it was
    relied on: `OrderNoteController::update()` is the ONLY writer in `app/` that touches an
    existing `order_notes` row. Every other site creates one or deletes one.

    THE FORM IS FOR THE AUTHOR, and only when `OrderController::order_view()` put this note's id
    in `$ssEditableNoteIds` by asking `OrderNotePolicy::update()`. The default when that variable
    is absent is the empty array, so a surface that renders this list without computing it (the
    vendored auction and lottery order screens re-use the same shape) offers no edit control
    rather than an unguarded one. `OrderNoteController::update()` re-checks the policy on the
    POST; nothing below is a control.

    =============================================================================================
    THE DISCLOSURE IS THE DESIGN SYSTEM'S `x-ss.advanced-fields`, NOT A NEW WIDGET. It is a native
    details element whose summary, chevron, focus ring and RTL mirroring are already measured in
    both themes, so a note edit adds no new contrast surface and no JavaScript. Its own docblock
    carries the rule this form has to obey, and obeys:

        NEVER PUT A CLIENT-SIDE `required` CONTROL INSIDE ONE.

    A closed details element hides the control from the browser's constraint UI, so Chrome refuses
    to submit and logs *"An invalid form control with name='note' is not focusable"* — a Save
    button that does nothing, with no message on the page and nothing in the server log. The
    textarea below therefore carries NO `required` attribute. Emptiness is refused by the handler,
    whose rule is `required|string|max:5000`, and the merchant is told by the page's flash.

    `maxlength="5000"` MATCHES THAT RULE AND IS NOT THE COLUMN. Measured and reported rather than
    worked around: `order_notes.notes` is `$table->string('notes')`, VARCHAR(255), while both
    writers validate `max:5000`. The mismatch predates this form and is identical on the create
    path beneath it; widening the column is a persistent schema change and the owner's.

    NO PHYSICAL-DIRECTION UTILITY ANYWHERE BELOW, because the panel mirrors under `dir="rtl"` and
    a `ms-`/`me-` pair chosen for English is wrong in Arabic only.
--}}
@php
    $ssNoteEdited = $note->updated_at !== null
        && $note->created_at !== null
        && $note->updated_at->gt($note->created_at);

    $ssNoteEditable = in_array((int) $note->id, $ssEditableNoteIds ?? [], true);
@endphp

@if ($ssNoteEdited)
    {{-- NO CLASS THAT CARRIES A COLOUR OR A BACKGROUND, deliberately. The host gives a bare
         `.time` span `background: rgb(248,248,248)` and the dark theme then paints light ink
         on it, so a `.time` used OUTSIDE `.cart-time-wrapper` is a dark-mode contrast failure
         waiting to happen. A plain element inherits the ink the dark rule already sets on
         `.card-header.note-bg-color` itself, which is correct in both themes and needs no new
         CSS at all. --}}
    <small class="d-block mt-1" data-ss-note-edited="{{ $note->id }}">
        {{ __('Edited') }} {{ $note->updated_at->format('d M Y h:i A') }}
    </small>
@endif

@if ($ssNoteEditable)
    <x-ss.advanced-fields :title="__('Edit this note')" class="mt-2">
        <form method="POST" action="{{ route('order-note.update', ['order_note' => $note->id]) }}">
            @csrf
            @method('PUT')
            <label class="form-label" for="ss-note-text-{{ $note->id }}">{{ __('Note') }}</label>
            <textarea class="form-control ss-input" id="ss-note-text-{{ $note->id }}" aria-describedby="ss-note-text-{{ $note->id }}-help"
                      name="note" rows="3" maxlength="5000">{{ $note->notes }}</textarea>
            {{-- The scope of the correction, stated, because the control that is NOT here is the
                 one a merchant will look for. Who can see a note is `note_type`, and this form
                 does not accept it: flipping a note between private and customer-visible is a
                 disclosure or a retraction of something the shopper may already have read, not a
                 correction of wording. `OrderNoteController::update()` writes one column. --}}
            <small class="text-muted d-block mt-1" id="ss-note-text-{{ $note->id }}-help">
                {{ __('Only the wording changes. To change who can see a note, delete it and write a new one.') }}
            </small>
            {{-- `ss-btn--primary` and not `ss-btn` alone: the design system declares
                 `background: transparent` on the base class, so a button with no colour variant
                 renders unpainted. --}}
            <button type="submit" class="ss-btn ss-btn--primary mt-2">{{ __('Save Note') }}</button>
        </form>
    </x-ss.advanced-fields>
@endif
