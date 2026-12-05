<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-005` — A MERCHANT MAY CORRECT THE WORDING OF A NOTE THEY WROTE.
 * =================================================================================================
 *
 *     ORD-005  السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة.
 *              Allow editing delivery data AND NOTES, within permissions and status
 *
 * The delivery-data half is `Ord005DeliveryDataEditTest`. This is the notes half, and until this
 * slice `Ord004Ord005OrderEditContractTest` pinned it as the one clause of `ORD-005` still
 * unbuilt: `Route::resource('order-note', ...)` was `only(['store', 'destroy'])`, so an
 * `order_notes` row could be added and removed and never corrected.
 *
 * WHY THAT MATTERED. A note whose `note_type` is `to_customer` is rendered on the SHOPPER's own
 * order page. Fixing a typo in one meant deleting it and writing a new note, which moves it to the
 * bottom of the timeline under a new timestamp — so the record stops saying when the thing was
 * said, to repair a word.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR WAYS THIS COULD BE WRONG, and the file is organised around them rather than the methods:
 *
 *   1. IT DOES NOT WORK         -> the journey over the real routes, screen to screen
 *   2. IT WORKS TOO WELL        -> only `notes` moves; `note_type`, `order_id`, `store_id` and
 *                                  `created_by` are not accepted, and `ORD-004` is untouched
 *   3. IT ATTRIBUTES FALSELY    -> the author and nobody else, the platform operator included,
 *                                  and never a generated note
 *   4. IT IGNORES THE BOUNDARY  -> another store's note, and each permission half alone
 *
 * EVERY REFUSAL IS ASSERTED ON THE REASON AND ON THE ROW, never on the status code. This is a web
 * form route, so a refusal is a 302 back — and so is a missing row, and so is the `auth`
 * middleware. A status-code assertion would make opposite facts indistinguishable, which is the
 * trap `CLAUDE.md` records for a gateless handler's own "not found" branch.
 *
 * EVERY READ IS FROM THE RAW TABLE. `OrderNote` is `Cachable` AND it is one of the eleven models
 * that really filter by `store_id`, so a plain `OrderNote::find()` here would answer against
 * whichever tenant happens to be resolved and could serve a pre-write row — the two ways an
 * assertion in this file could pass without the code working.
 */
class Ord005NoteEditTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $author;

    private Store $store;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->author, $this->store] = $this->makeTenant();

        /*
         * THREE PERMISSIONS, AND EACH IS LOAD-BEARING FOR A DIFFERENT THING.
         *
         * `Show Order` gates the SCREEN (`OrderController::mayUseOrderScreen`), so without it the
         * order page is a 302 and every "the form is absent" assertion would pass for free.
         * `Manage Order Note` gates the NOTES CARD -- `order/view.blade.php` wraps the whole list
         * in `@permission('Manage Order Note')` -- so without it the card is absent and the same
         * assertions pass for free a second time, on a 200. Measured: the four cases that read
         * the screen all failed on exactly that before it was granted.
         * `Create Order Note` and `Delete Order Note` are what `OrderNotePolicy::update()`
         * requires, because an edit IS a delete and a rewrite: it destroys the words that were
         * stored, and a holder of `Create` alone cannot do that today in two steps either. The
         * permission cases below remove one at a time, which is the only way to tell "the policy
         * asks for both" from "the policy asks for one and the other happens to be present".
         */
        foreach (['Show Order', 'Manage Order Note', 'Create Order Note', 'Delete Order Note'] as $permission) {
            $this->grantPermission(User::find($this->author->id), $permission);
        }

        $this->author = User::find($this->author->id);

        $this->order = $this->makeOrder($this->store, [
            'product_json' => json_encode([[
                'product_id' => 1,
                'name' => 'Lamp as recorded at checkout',
                'qty' => 1,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
            ]]),
            'product_id' => 1,
        ]);
    }

    // =============================================================================================
    // (1) IT WORKS, OVER THE REAL ROUTES, SCREEN TO SCREEN
    // =============================================================================================

    /**
     * THE WHOLE JOURNEY: the author opens the order, finds the form, corrects the note, and the
     * screen comes back with the new wording and an "edited" marker that was not there before.
     *
     * Driven through the real routes in both directions, because a markup test could pass against
     * a partial no screen includes, and a handler test against a route no form posts to.
     */
    public function test_the_author_corrects_the_note_and_the_screen_shows_it_back(): void
    {
        $note = $this->noteBy($this->author, 'Shipped on Tusday');

        $before = $this->openOrderScreen();

        $this->assertStringContainsString(
            'ss-note-text-' . $note->id,
            $before,
            'ORD-005: the correction form is not on the order screen, so the capability is '
            . 'unreachable however well the handler works.'
        );
        $this->assertStringContainsString(
            'Shipped on Tusday',
            $before,
            'the form must render what is stored, or a merchant correcting a typo retypes the note.'
        );
        $this->assertStringNotContainsString(
            'data-ss-note-edited="' . $note->id . '"',
            $before,
            'the premise: an unedited note must NOT carry the edited marker, or the marker proves '
            . 'nothing when it appears.'
        );

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Shipped on Tuesday',
            ])
            ->assertSessionHas('success');

        $row = DB::table('order_notes')->where('id', $note->id)->first();

        $this->assertSame(
            'Shipped on Tuesday',
            (string) $row->notes,
            'ORD-005: the author could not correct the wording of their own note.'
        );

        $after = $this->openOrderScreen();

        $this->assertStringContainsString('Shipped on Tuesday', $after);
        $this->assertStringContainsString(
            'data-ss-note-edited="' . $note->id . '"',
            $after,
            'A commercial record that can change silently is worse than one that cannot change. '
            . 'Every reader of the timeline must be able to see that these are not the words that '
            . 'were first stored.'
        );
    }

    /**
     * THE MARKER IS FOR EVERYONE, NOT ONLY THE AUTHOR, which is the whole reason it exists: the
     * colleague who cannot edit the note is exactly the reader who needs to know it was edited.
     */
    public function test_a_colleague_who_cannot_edit_still_sees_that_a_note_was_edited(): void
    {
        $note = $this->noteBy($this->author, 'Original wording');

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), ['note' => 'Corrected']);

        $colleague = $this->colleagueWithBothNotePermissions();

        $screen = $this->actingAs($colleague)
            ->get(route('order.view', Crypt::encrypt($this->order->id)));

        $this->assertSame(200, $screen->getStatusCode(), 'the premise: the screen must render.');
        $body = (string) $screen->getContent();

        $this->assertStringContainsString('data-ss-note-edited="' . $note->id . '"', $body);
        $this->assertStringNotContainsString(
            'ss-note-text-' . $note->id,
            $body,
            'the affordance must match the policy: a colleague who cannot edit must not be offered '
            . 'a form whose submission is certain to be refused.'
        );
    }

    /**
     * THE EDIT DOES NOT MOVE THE NOTE IN TIME. `created_at` is what the timeline is ordered by and
     * what says when the thing was said; the delete-and-rewrite workaround changed it, and that is
     * the defect this door removes.
     */
    public function test_the_edit_keeps_the_notes_original_timestamp(): void
    {
        $note = $this->noteBy($this->author, 'As first written');
        $createdAt = (string) DB::table('order_notes')->where('id', $note->id)->value('created_at');

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), ['note' => 'Rewritten']);

        $row = DB::table('order_notes')->where('id', $note->id)->first();

        $this->assertSame($createdAt, (string) $row->created_at, 'ORD-005: the edit moved the note.');
        $this->assertTrue(
            strtotime((string) $row->updated_at) > strtotime($createdAt),
            '`updated_at` must move past `created_at`, because that is the only signal the screen '
            . 'has that a note was edited. Measured before it was relied on: '
            . 'OrderNoteController::update() is the only writer in app/ that touches an existing '
            . 'order_notes row.'
        );
    }

    // =============================================================================================
    // (2) IT DOES NOT WORK TOO WELL — ONE COLUMN MOVES
    // =============================================================================================

    /**
     * A HAND-CRAFTED POST NAMING EVERY OTHER COLUMN CHANGES NONE OF THEM.
     *
     * `note_type` is the one a reader will expect to be editable and it is deliberately not: the
     * two values differ in WHO CAN SEE the note — a `to_customer` note is read back by the
     * storefront and shown to the shopper, a `private_note` by nobody outside the panel — so
     * flipping it is a disclosure, or a retraction of something the shopper may already have read,
     * not a correction of wording.
     */
    public function test_only_the_wording_moves_and_nothing_else_the_post_names(): void
    {
        $note = $this->noteBy($this->author, 'Private and staying private');
        [, $otherStore] = $this->makeTenant();
        $otherOrder = $this->makeOrder($otherStore);

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note'       => 'Still private',
                'note_type'  => 'to_customer',
                'order_id'   => $otherOrder->id,
                'store_id'   => $otherStore->id,
                'created_by' => $this->makePlatformAdmin()->id,
                'id'         => $note->id + 1,
            ])
            ->assertSessionHas('success');

        $row = DB::table('order_notes')->where('id', $note->id)->first();

        $this->assertSame('Still private', (string) $row->notes);
        $this->assertSame(
            'private_note',
            (string) $row->note_type,
            'ORD-005 permits correcting the WORDING. Changing who can see a note is a disclosure, '
            . 'and this door must not be the way it happens.'
        );
        $this->assertSame((int) $this->order->id, (int) $row->order_id);
        $this->assertSame((int) $this->store->id, (int) $row->store_id);
        $this->assertSame((int) $this->author->id, (int) $row->created_by);
    }

    /**
     * `ORD-004` IS UNTOUCHED. The note door is on the order screen, so the thing to prove is that
     * it is not a way to reach the order: the posted product line, quantity, price and status
     * change nothing on `orders`.
     */
    public function test_the_note_door_is_not_a_way_into_the_order(): void
    {
        $note = $this->noteBy($this->author, 'A note');
        $before = DB::table('orders')->where('id', $this->order->id)->first();

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note'             => 'Still a note',
                'product_json'     => json_encode([['product_id' => 99, 'qty' => 500]]),
                'final_price'      => 1,
                'delivered_status' => '5',
                'payment_status'   => 'Paid',
            ]);

        $after = DB::table('orders')->where('id', $this->order->id)->first();

        foreach (['product_json', 'final_price', 'delivered_status', 'payment_status'] as $column) {
            $this->assertSame(
                (string) ($before->{$column} ?? ''),
                (string) ($after->{$column} ?? ''),
                "ORD-004: the note edit changed orders.$column."
            );
        }
    }

    // =============================================================================================
    // (3) IT MUST NOT ATTRIBUTE FALSELY
    // =============================================================================================

    /**
     * A COLLEAGUE IN THE SAME STORE, HOLDING BOTH PERMISSIONS, IS REFUSED.
     *
     * `order_notes` has no column recording WHO edited a note, so a colleague's edit would leave
     * the author line beside it naming the original author — somebody else's words attributed to
     * them, on a commercial record, with nothing in the row to say otherwise. Recording an editor
     * needs a schema change, which is the owner's; until then the honest rule is author-only.
     */
    public function test_a_colleague_with_both_permissions_cannot_rewrite_someone_elses_note(): void
    {
        $note = $this->noteBy($this->author, 'The author wrote this');
        $colleague = $this->colleagueWithBothNotePermissions();

        $this->assertTrue($colleague->isAbleTo('Create Order Note'), 'the premise');
        $this->assertTrue($colleague->isAbleTo('Delete Order Note'), 'the premise');

        $this->actingAs($colleague)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Words put in the authors mouth',
            ])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'The author wrote this',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes')
        );
    }

    /**
     * THE PLATFORM OPERATOR IS REFUSED HERE AND ADMITTED EVERYWHERE ELSE IN THIS POLICY.
     * `create()` and `delete()` each carry an `isPlatformAdmin()` branch; `update()` deliberately
     * carries none, because the cross-store escape hatch exists so platform staff can act on a
     * merchant's records, not so they can put words in a merchant's mouth.
     *
     * THE OPERATOR IS GIVEN BOTH PERMISSIONS FIRST, AND THE BITE TEST IS WHY. A bare
     * `makePlatformAdmin()` holds no role at all, so `isAbleTo()` refuses them at the FIRST
     * condition of the policy and this case passed without ever reaching the one it is about:
     * inserting an operator bypass below that condition changed nothing and the mutation
     * SURVIVED. The premise assertions below make the permission check a non-answer, so the only
     * thing left standing between the operator and the row is the branch that is not there.
     */
    public function test_the_platform_operator_cannot_rewrite_a_merchants_note(): void
    {
        $note = $this->noteBy($this->author, 'The merchants own words');

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();

        foreach (['Create Order Note', 'Delete Order Note'] as $permission) {
            $this->grantPermission(User::find($operator->id), $permission);
        }

        $operator = User::find($operator->id);

        $this->assertSame('super admin', strtolower(trim((string) $operator->type)), 'the premise');
        $this->assertTrue($operator->isAbleTo('Create Order Note'), 'the premise');
        $this->assertTrue($operator->isAbleTo('Delete Order Note'), 'the premise');

        $this->actingAs($operator)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Rewritten by the platform',
            ])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'The merchants own words',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes'),
            'the operator escape hatch must not reach the wording of a merchant note.'
        );
    }

    /**
     * AND THE RULE REALLY IS "THE AUTHOR", NOT "NEVER THE OPERATOR" — the same operator, in the
     * same store, holding the same permissions, MAY correct a note they wrote themselves.
     *
     * Driven because the case above would also pass against a blanket `if (isPlatformAdmin())
     * return false;`, which is a different rule: it would leave platform staff unable to fix
     * their own typo in a note the merchant can read, and it would say that an operator's words
     * are less theirs than a merchant's. The pair pins which of the two is implemented.
     */
    public function test_the_operator_may_correct_a_note_they_wrote_themselves(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $this->store->id;
        $operator->save();

        foreach (['Create Order Note', 'Delete Order Note'] as $permission) {
            $this->grantPermission(User::find($operator->id), $permission);
        }

        $operator = User::find($operator->id);
        $note = $this->noteBy($operator, 'Checked the merchants shipping setup');

        $this->actingAs($operator)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Checked the merchant shipping setup',
            ])
            ->assertSessionHas('success');

        $this->assertSame(
            'Checked the merchant shipping setup',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes')
        );
    }

    /**
     * A GENERATED NOTE HAS NO AUTHOR AND CANNOT BE EDITED BY ANYBODY.
     *
     * `created_by` is NULL for `OrderNote::order_note_data()` and for the "Order created" notes the
     * two manual-order writers emit. Those describe an EVENT; editing one would turn a system
     * statement into a human's words with no trace, and the column is unfillable precisely so an
     * author cannot be invented.
     */
    public function test_a_system_note_with_no_author_cannot_be_edited(): void
    {
        $note = OrderNote::create([
            'order_id'    => $this->order->id,
            // null, not 0: order_notes.customer_id has a foreign key to customers.id.
            'customer_id' => null,
            'notes'       => 'Order status changed to Shipped',
            'note_type'   => 'private_note',
            'store_id'    => $this->store->id,
        ]);

        $this->assertNull(
            DB::table('order_notes')->where('id', $note->id)->value('created_by'),
            'the premise: a generated note carries no author.'
        );

        $this->actingAs($this->author)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Order status changed to Delivered',
            ])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'Order status changed to Shipped',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes')
        );

        $screen = $this->openOrderScreen();
        $this->assertStringNotContainsString('ss-note-text-' . $note->id, $screen);
    }

    // =============================================================================================
    // (4) THE BOUNDARY — TENANCY, AND EACH PERMISSION HALF ALONE
    // =============================================================================================

    /**
     * ANOTHER STORE'S NOTE, REFUSED TWICE AND ASSERTED TWICE, because the two mechanisms fail in
     * different circumstances and either alone would be a weaker claim than it looks.
     *
     * The attacker is made the AUTHOR of the victim's note on purpose, so the only condition left
     * standing between them and the row is the store predicate. A test where they are a stranger
     * would pass on the author check and prove nothing about tenancy.
     *
     * OVER HTTP THE ANSWER IS 404, NOT THE POLICY'S REDIRECT, and that is a measurement rather
     * than an expectation: `OrderNote` IS one of the eleven models in `config/tenancy.php`'s
     * `scoped_models`, so route-model binding resolves nothing for a principal in another tenant
     * and the handler is never reached. Asserting the policy's flash here would have failed
     * against correct, MORE protective code.
     *
     * SO THE POLICY IS ALSO ASKED DIRECTLY. `null_tenant => 'open'` means that scope adds NO
     * predicate whenever no tenant resolves, so a test resting on the 404 alone would be
     * measuring a control that disappears for any principal that resolves no store. The two
     * assertions together say: the scope hides it, AND the gate refuses it.
     */
    public function test_a_merchant_cannot_rewrite_a_note_in_another_store(): void
    {
        [$attacker, $attackerStore] = $this->makeTenant();

        foreach (['Create Order Note', 'Delete Order Note'] as $permission) {
            $this->grantPermission(User::find($attacker->id), $permission);
        }

        $attacker = User::find($attacker->id);
        $this->assertNotSame((int) $attackerStore->id, (int) $this->store->id, 'the premise');

        $note = $this->noteBy($attacker, 'The victims note, authored by the attacker');

        $this->actingAs($attacker)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Rewritten across the tenant boundary',
            ])
            ->assertNotFound();

        $this->assertSame(
            'The victims note, authored by the attacker',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes')
        );

        // THE GATE ITSELF, with the attacker's tenant resolved and the row in hand.
        $this->actingAs($attacker);

        $this->assertFalse(
            $attacker->can('update', OrderNote::withoutGlobalScopes()->findOrFail($note->id)),
            'ORD-005: the policy must refuse a note in another store even when the global scope '
            . 'does not hide it — `null_tenant => \'open\'` means that scope adds no predicate '
            . 'at all for a principal who resolves no tenant.'
        );
    }

    /**
     * EACH PERMISSION HALF ALONE IS REFUSED, driven in both directions so the test cannot pass
     * because the policy asks for one permission that both principals happen to hold.
     *
     */
    #[DataProvider('oneHalfOfThePermissionPair')]
    public function test_one_half_of_the_permission_pair_is_not_enough(string $held): void
    {
        $note = $this->noteBy($this->author, 'Needs both permissions');

        $halfPrivileged = $this->makeStaff($this->author, ['current_store' => $this->store->id]);
        $this->grantPermission(User::find($halfPrivileged->id), $held);
        $halfPrivileged = User::find($halfPrivileged->id);

        // The note is re-authored onto this principal, so the ONLY condition left is the
        // permission pair. Through Eloquent, which flushes the model cache.
        $note->created_by = $halfPrivileged->id;
        $note->timestamps = false;
        $note->save();

        $this->actingAs($halfPrivileged)
            ->put(route('order-note.update', ['order_note' => $note->id]), [
                'note' => 'Edited with only ' . $held,
            ])
            ->assertSessionHas('error', __('Permission denied.'));

        $this->assertSame(
            'Needs both permissions',
            (string) DB::table('order_notes')->where('id', $note->id)->value('notes')
        );
    }

    public static function oneHalfOfThePermissionPair(): array
    {
        return [
            'create only' => ['Create Order Note'],
            'delete only' => ['Delete Order Note'],
        ];
    }

    /**
     * THE HANDLER REFUSES AN EMPTY NOTE AND AN OVER-LONG ONE, and the row is unchanged either way.
     *
     * The rule is `required|string|max:5000`, matched to `store()` so the two writers cannot
     * disagree about what a note is. The textarea carries NO client-side `required`, for the
     * reason the design system's disclosure records: a closed details element hides the control
     * from the browser's constraint UI, so Chrome refuses to submit and logs an error no merchant
     * ever sees. The SERVER is the control, which is what this case proves.
     */
    public function test_the_handler_refuses_an_empty_or_over_long_note(): void
    {
        $note = $this->noteBy($this->author, 'Valid text');

        foreach (['' => 'empty', str_repeat('x', 5001) => 'over long'] as $candidate => $label) {
            $this->actingAs($this->author)
                ->put(route('order-note.update', ['order_note' => $note->id]), ['note' => $candidate])
                ->assertSessionMissing('success');

            $this->assertSame(
                'Valid text',
                (string) DB::table('order_notes')->where('id', $note->id)->value('notes'),
                "an $label note was stored."
            );
        }
    }

    /** The disclosure must not carry a client-side `required`, which would make Save do nothing. */
    public function test_the_edit_textarea_has_no_client_side_required_attribute(): void
    {
        $this->noteBy($this->author, 'Editable');

        $markup = $this->openOrderScreen();
        $form = strstr($markup, 'ss-note-text-');

        $this->assertNotFalse($form, 'the premise: the form must be on the screen.');
        $this->assertStringNotContainsString(
            'required',
            (string) strstr(substr((string) $form, 0, 400), 'textarea'),
            'A `required` control inside a closed <details> is hidden from the browser constraint '
            . 'UI: Chrome then refuses to submit the form with no message on the page and nothing '
            . 'in the server log. The rule is in the DS component\'s own docblock.'
        );
    }

    /**
     * THE PANEL IS BILINGUAL, so the control is rendered for an Arabic merchant and an English one
     * and both are read back.
     *
     * THE DIRECTION IS ASSERTED, not just the strings, because it is the half `app()->setLocale()`
     * cannot reach: the layout takes `dir` from the PRINCIPAL'S `language` column, so a probe that
     * sets only the app locale measures `ltr` for both and passes a screen that does not mirror.
     *
     * NO PHYSICAL-DIRECTION UTILITY IS USED IN THE PARTIAL — `mt-1`/`mt-2` are block-start, and the
     * disclosure's chevron is mirrored by the design system's own `[dir="rtl"]` rule — so what is
     * measured here is that the strings resolve and the document mirrors, which is what a merchant
     * sees.
     */
    public function test_the_control_renders_in_both_languages_and_mirrors(): void
    {
        $note = $this->noteBy($this->author, 'Bilingual note');

        foreach (['en' => 'Edit this note', 'ar' => 'تعديل هذه الملاحظة'] as $language => $expected) {
            $this->author->language = $language;
            $this->author->save();

            $html = $this->openOrderScreen();

            $this->assertSame(
                $language === 'ar',
                (bool) preg_match('~<html[^>]*dir="rtl"~', $html),
                $language . ': the document direction is wrong, so an Arabic merchant would read '
                . 'the note controls in an unmirrored page.'
            );
            $this->assertStringContainsString($expected, $html, $language . ': the disclosure label');
            $this->assertStringContainsString('ss-note-text-' . $note->id, $html);
        }
    }

    // =============================================================================================

    /**
     * A note with a real author and timestamps in the past.
     *
     * THE PAST TIMESTAMPS ARE LOAD-BEARING, not tidiness: a note created and edited inside the
     * same second has `updated_at == created_at`, so the "edited" marker would be absent and the
     * journey case would fail against correct code. `timestamps = false` keeps the explicit values
     * through the save; the controller's own save runs with timestamps ON and moves `updated_at`.
     *
     * `created_by` IS ASSIGNED AS A PROPERTY because it is deliberately absent from
     * `OrderNote::$fillable` — four `OrderNote::create` sites write SYSTEM notes by mass
     * assignment, and an unfillable column is the only reason none of them can invent an author.
     */
    private function noteBy(User $author, string $text): OrderNote
    {
        $note = new OrderNote;
        $note->order_id = $this->order->id;
        $note->customer_id = null;
        $note->notes = $text;
        $note->note_type = 'private_note';
        $note->store_id = $this->store->id;
        $note->created_by = $author->id;
        $note->created_at = now()->subDay();
        $note->updated_at = now()->subDay();
        $note->timestamps = false;
        $note->save();

        return $note;
    }

    private function colleagueWithBothNotePermissions(): User
    {
        $colleague = $this->makeStaff($this->author, ['current_store' => $this->store->id]);

        foreach (['Show Order', 'Manage Order Note', 'Create Order Note', 'Delete Order Note'] as $permission) {
            $this->grantPermission(User::find($colleague->id), $permission);
        }

        return User::find($colleague->id);
    }

    private function openOrderScreen(): string
    {
        $response = $this->actingAs($this->author)
            ->get(route('order.view', Crypt::encrypt($this->order->id)));

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the order screen did not render, so no assertion about its contents means anything.'
        );

        return (string) $response->getContent();
    }
}
