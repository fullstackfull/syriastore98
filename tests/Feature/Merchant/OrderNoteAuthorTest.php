<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P2-04-6 / WS E — `order_notes.created_by`: WHO WROTE THIS NOTE, and who did not.
 * ============================================================================================
 *
 * The owner approved an **optional** author on NEW notes (§1, 2026-10-28) with one condition
 * stated twice: *"old notes must not be attributed to the current employee or to a presumed
 * author"*. That condition, not the feature, is what most of this file tests.
 *
 * THE DEFECT THIS ROW CLOSES WAS THE OPPOSITE OF A MISSING FEATURE. The notes list rendered
 * `{{ __(' by ') }}{{ Auth::user()->name }}` — the name of whoever was LOOKING at the page — so
 * one note read "by Amina" to Amina and "by Khalid" to Khalid. It was removed in the P2-04-6
 * correctness pass and `OrderDetailTest::test_a_note_is_not_attributed_to_the_person_reading_the_page`
 * has guarded its return since. **That test must keep passing after this change**, and it does:
 * naming the AUTHOR is not naming the READER, and the two cases are only distinguishable by a
 * test where the author and the reader are different people. Every positive test below uses two
 * different users for exactly that reason.
 *
 * FOUR KINDS OF ROW MUST SHOW NO AUTHOR, and each is a real case rather than a hypothetical:
 *   1. a note written before the column existed;
 *   2. a SYSTEM note — `OrderNote::order_note_data()` composes "Stock levels reduced…" from
 *      event data at 30+ call sites, most inside payment-gateway callbacks with no
 *      authenticated user at all;
 *   3. the two generated "Order created" notes the manual-order writers emit, whose text is
 *      composed rather than typed;
 *   4. a note whose recorded author can no longer be named — the row is gone, or they are
 *      outside the viewer's tenant.
 */
class OrderNoteAuthorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $author;
    private User $reader;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeMerchant();
        $this->store = $this->makeStore($this->owner, ['default_language' => 'en']);

        // TWO DIFFERENT PEOPLE, always. A test where the author and the reader are the same
        // user cannot tell "the note names its author" from "the note names whoever is
        // looking", which is the defect this row closes.
        $this->author = $this->makeStaff($this->owner, ['name' => 'Amina Author']);
        $this->reader = $this->makeStaff($this->owner, ['name' => 'Zzz Readerson']);

        foreach ([$this->owner, $this->author, $this->reader] as $u) {
            $u->current_store = $this->store->id;
            $u->save();

            foreach (['Show Order', 'Manage Order', 'Manage Order Note', 'Create Order Note'] as $p) {
                $this->grantPermission(User::find($u->id), $p);
            }
        }

        $this->owner = User::find($this->owner->id);
        $this->author = User::find($this->author->id);
        $this->reader = User::find($this->reader->id);
    }

    // =======================================================================================
    //  THE PREMISE
    // =======================================================================================

    public function test_the_column_is_nullable_with_no_default_and_no_cascade(): void
    {
        $this->assertTrue(Schema::hasColumn('order_notes', 'created_by'),
            'premise: the migration has run');

        $column = collect(Schema::getColumns('order_notes'))->firstWhere('name', 'created_by');

        $this->assertNotNull($column);
        $this->assertTrue($column['nullable'], 'a note with no recorded author must be legal');
        $this->assertNull($column['default'],
            'A DEFAULT WOULD ATTRIBUTE EVERY SYSTEM NOTE TO SOMEBODY. `order_note_data()` writes '
            . 'from payment-gateway callbacks where no user is authenticated at all.');

        $authorFk = collect(Schema::getForeignKeys('order_notes'))
            ->first(fn ($fk) => in_array('created_by', $fk['columns'], true));

        $this->assertNull($authorFk,
            'NO FOREIGN KEY, DELIBERATELY. `order_notes` already cascades from `customers` and '
            . '`orders`; a third cascade from `users` would DELETE a merchant\'s order notes when '
            . 'an employee account is removed — destroying commercial records to tidy up a user '
            . 'row. `test_removing_the_author_does_not_remove_the_note` is the behavioural half.');
    }

    // =======================================================================================
    //  WHAT IS ATTRIBUTED
    // =======================================================================================

    public function test_a_typed_note_records_its_author(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-1']);

        $response = $this->actingAs($this->author)->post('order-note', [
            'order_id' => $order->id,
            'note' => 'Customer asked us to hold delivery until Friday',
            'note_type' => 'private_note',
        ]);

        $note = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->first();

        $this->assertNotNull($note,
            'premise: the note was written. Status was ' . $response->status());
        $this->assertSame((int) $this->author->id, (int) $note->created_by);
    }

    public function test_a_typed_note_through_the_admin_app_records_its_author(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-2']);

        $token = $this->author->createToken('t')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/orders/notes/create?store_id=' . $this->store->id, [
                'order_id' => $order->id,
                'note' => 'Rang the customer, no answer',
                'note_type' => 'private_note',
            ]);

        $note = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->first();

        $this->assertNotNull($note,
            'premise: the api wrote a note. ' . $response->status() . ' ' . $response->getContent());
        $this->assertSame((int) $this->author->id, (int) $note->created_by);
    }

    /**
     * THE API RESPONSE IS NOT WIDENED. It lists its keys explicitly, so adding `created_by`
     * would change the payload the shipped app parses. Recorded as parity gap G9 rather than
     * absorbed here.
     */
    public function test_the_admin_app_note_response_is_not_widened(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-3']);
        $token = $this->author->createToken('t')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/admin/orders/notes/create?store_id=' . $this->store->id, [
                'order_id' => $order->id,
                'note' => 'x',
                'note_type' => 'private_note',
            ]);

        $note = $response->json('data.note') ?? $response->json('note') ?? [];

        $this->assertNotEmpty($note, 'premise: the response carries a note object');
        $this->assertArrayNotHasKey('created_by', $note);
        $this->assertSame(
            ['id', 'order_id', 'customer_id', 'note', 'note_type', 'status', 'created_at'],
            array_keys($note),
            'the order-note payload keeps exactly the keys the shipped app parses'
        );
    }

    // =======================================================================================
    //  WHAT IS NOT ATTRIBUTED — the owner's condition
    // =======================================================================================

    /**
     * AN AUTHOR CANNOT BE MASS-ASSIGNED, which is why `created_by` is not in `$fillable`.
     *
     * This property was discovered by a bite test rather than designed: removing the key from
     * `$fillable` left every other test green, because both human writers assign the property
     * directly. That made the key unnecessary -- and once unnecessary, keeping it would have been
     * a pure forgery surface, since four `OrderNote::create` sites write system notes by mass
     * assignment and `order_note_data()` composes more from gateway callbacks.
     */
    public function test_an_author_cannot_be_mass_assigned(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'MASS-1']);

        $note = OrderNote::create([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note whose create() call tried to name an author',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $this->store->id,
            'created_by' => $this->author->id,
        ]);

        $this->assertNotNull(OrderNote::withoutGlobalScopes()->find($note->id),
            'premise: the note itself was written, so the absence below is about the key only');

        $this->assertNull(
            DB::table('order_notes')->where('id', $note->id)->value('created_by'),
            'MASS ASSIGNMENT MUST NOT BE ABLE TO NAME AN AUTHOR. The only way to record one is '
            . 'the explicit property assignment the two human writers make, in handlers that have '
            . 'already established who the caller is.'
        );
    }

    /**
     * A SYSTEM note. `order_note_data()` is the composer used by every gateway callback; it
     * never sees a user, and nothing may supply one on its behalf.
     */
    public function test_a_system_note_has_no_author(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-4']);

        $this->actingAs($this->author);

        OrderNote::order_note_data([
            'order_id' => $order->id,
            'customer_id' => null,
            'status' => 'Stock Manage',
            'variant_product' => 0,
            'product_name' => 'Scarf',
            'product_stock' => 2,
            'store_id' => $this->store->id,
        ]);

        $note = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->first();

        $this->assertNotNull($note, 'premise: the system note was written');
        $this->assertNull($note->created_by,
            'A SYSTEM NOTE HAS NO AUTHOR EVEN WHEN SOMEBODY IS SIGNED IN. This test signs a user '
            . 'in on purpose: the risk is not a missing value, it is a `?? auth()->id()` added '
            . 'later by somebody making the column "complete".');
    }

    /** The generated "Order created" note the merchant web form emits alongside the order. */
    public function test_the_generated_order_created_note_has_no_author(): void
    {
        $this->actingAs($this->author)->post('order', $this->validOrderPayload());

        $notes = OrderNote::withoutGlobalScopes()
            ->where('store_id', $this->store->id)->get();

        $this->assertNotEmpty($notes, 'premise: the order form emitted its note');

        foreach ($notes as $note) {
            $this->assertNull($note->created_by,
                'its text is composed ("Order created manually by admin"), not typed, so it '
                . 'describes an event rather than stating somebody\'s words');
        }
    }

    /**
     * THE OWNER'S CONDITION, ASSERTED ON THE RENDERED PAGE. A note written before the column
     * existed must not acquire a name — and above all not the reader's.
     */
    public function test_an_old_note_is_not_attributed_to_anyone(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-5']);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note nobody named Readerson wrote',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $this->store->id,
        ]);

        DB::table('order_notes')->where('id', $note->id)->update(['created_by' => null]);

        $panel = $this->notesPanel($this->detailHtml($this->reader, $order->id));

        $this->assertStringContainsString('A note nobody named Readerson wrote', $panel,
            'premise: the note is inside the panel this assertion looks at');
        $this->assertStringNotContainsString('Zzz Readerson', $panel,
            'the reader\'s own name is the original defect and must never come back');
        $this->assertStringNotContainsString('Amina Author', $panel);

        /*
         * SCOPED TO THIS NOTE'S OWN CARD. Asserting `' by '` against the whole panel -- 734 lines
         * of it -- matched prose elsewhere on the page and failed. A generic word checked against
         * a whole document answers a question about the document; this file made the same mistake
         * as the Source row did with "older" matching "placeholder", on the same day.
         */
        $card = $this->noteCardFor($panel, 'A note nobody named Readerson wrote');

        $this->assertStringNotContainsString(' by ', $card,
            'and no author line at all on this note: there is nothing to name');
    }

    public function test_the_author_is_named_on_the_detail_page(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-6']);

        $this->actingAs($this->author)->post('order-note', [
            'order_id' => $order->id,
            'note' => 'Held for Friday',
            'note_type' => 'private_note',
        ]);

        $panel = $this->notesPanel($this->detailHtml($this->reader, $order->id));

        $this->assertStringContainsString('Held for Friday', $panel, 'premise: the note rendered');
        $this->assertStringContainsString('Amina Author', $panel,
            'the AUTHOR is named...');
        $this->assertStringNotContainsString('Zzz Readerson', $panel,
            '...and the READER is not, which is the whole distinction');
    }

    /**
     * No foreign key was added, so removing a user cannot remove the note. If a CASCADE were
     * ever added this test fails, and it should: order notes are commercial records.
     */
    public function test_removing_the_author_does_not_remove_the_note(): void
    {
        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-7']);

        $this->actingAs($this->author)->post('order-note', [
            'order_id' => $order->id,
            'note' => 'Written by someone since departed',
            'note_type' => 'private_note',
        ]);

        $noteId = OrderNote::withoutGlobalScopes()->where('order_id', $order->id)->value('id');
        $this->assertNotNull($noteId, 'premise: the note exists');

        User::find($this->author->id)->delete();

        $note = OrderNote::withoutGlobalScopes()->find($noteId);

        $this->assertNotNull($note,
            'THE NOTE SURVIVES ITS AUTHOR. Adding a cascading foreign key to `users` would '
            . 'delete a merchant\'s order notes to tidy up a user row.');

        $panel = $this->notesPanel($this->detailHtml($this->reader, $order->id));

        $this->assertStringContainsString('Written by someone since departed', $panel);
        $this->assertStringNotContainsString('Amina Author', $panel,
            'and an unnameable author is shown as nothing, not guessed at');
    }

    /** A name must not cross a tenant boundary, whatever put the id in the column. */
    public function test_a_foreign_authors_name_is_not_shown(): void
    {
        $otherOwner = $this->makeMerchant(['name' => 'Foreign Person']);
        $this->makeStore($otherOwner);

        $order = $this->makeOrder($this->store, ['product_order_id' => 'N-8']);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note carrying a foreign author id',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $this->store->id,
        ]);

        DB::table('order_notes')->where('id', $note->id)
            ->update(['created_by' => $otherOwner->id]);

        $panel = $this->notesPanel($this->detailHtml($this->reader, $order->id));

        $this->assertStringContainsString('A note carrying a foreign author id', $panel,
            'premise: the note rendered');
        $this->assertStringNotContainsString('Foreign Person', $panel,
            'the author lookup carries its own tenant predicate rather than trusting that a '
            . 'foreign id can never land in the column');
    }

    /**
     * P1-SEC-64b C-03 — AND THE TENANT PREDICATE WAS `creatorId()`, WHICH A SELF-DEMOTION MOVES.
     *
     * `authorNameFor()` compared `$author->creatorId()` with `$viewer->creatorId()`. The product
     * lets a merchant change their own `users.type` to a role name they created — CLAUDE.md
     * records that as a supported action, and the owner has reserved the question of forbidding
     * it — and `User::creatorId()` answers `created_by` for any row whose type is not
     * `admin`/`super admin`. Every merchant's `created_by` is the platform operator, so a demoted
     * merchant's root becomes the operator's id; the operator's OWN `creatorId()` is their own id,
     * because their type is `super admin`. The two therefore AGREE, and the comparison admitted
     * the viewer to a name written by the platform.
     *
     * **IT IS A NAME AND NOTHING ELSE, AND IT IS STILL WORTH CLOSING.** The note body already
     * renders — it is the merchant's own order — so what leaked is which human at the platform
     * wrote it. The reachability is real rather than theoretical: `StoreController::changeStore()`
     * lets a `super admin` switch into any store on the platform (recorded as
     * `operator_store_switched`), and a note written during such a support visit carries the
     * operator's id in a merchant's store.
     *
     * The fix is the shared predicate once more, `UserPolicy::merchantTenantRoot()`, plus an
     * explicit self-authorship limb: a viewer always sees their OWN name, which leaks nothing and
     * keeps a demoted merchant's own notes attributed on their own screen.
     */
    public function test_a_demoted_merchant_is_not_shown_the_operators_name(): void
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator Person']);

        // A merchant in the shape registration really creates: created_by = the operator.
        $merchant = $this->makeMerchant(['name' => 'Demoting Merchant', 'created_by' => $operator->id]);
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();

        foreach (['Show Order', 'Manage Order', 'Manage Order Note'] as $p) {
            $this->grantPermission(User::find($merchant->id), $p);
        }

        $order = $this->makeOrder($store, ['product_order_id' => 'N-9']);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note the platform wrote during a support visit',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $store->id,
        ]);

        DB::table('order_notes')->where('id', $note->id)->update(['created_by' => $operator->id]);

        // The supported self-demotion. `flushCache()` because `User` is a Cachable model and the
        // row is re-read by the request through Eloquent (CLAUDE.md §1).
        $demoted = User::find($merchant->id);
        $demoted->type = 'Shop Manager';
        $demoted->save();
        (new User)->flushCache();

        $this->assertSame((int) $operator->id, (int) User::find($merchant->id)->creatorId(),
            'PREMISE: the demotion must have moved the merchant\'s root onto the operator, or this '
            . 'case measures an ordinary foreign author and `test_a_foreign_authors_name_is_not_'
            . 'shown` above already covers that.');

        $panel = $this->notesPanel($this->detailHtml(User::find($merchant->id), $order->id));

        $this->assertStringContainsString('A note the platform wrote during a support visit', $panel,
            'premise: the note rendered, so the assertion below is about the NAME and not about '
            . 'the note being absent.');
        $this->assertStringNotContainsString('Platform Operator Person', $panel,
            'A MERCHANT WHO DEMOTED THEIR OWN `type` WAS SHOWN THE PLATFORM OPERATOR\'S DISPLAY '
            . 'NAME. `authorNameFor()` compared `creatorId()` on both sides, and a demotion moves '
            . 'the viewer\'s answer onto the operator — whose own answer is the same id.');
    }

    /**
     * THE CONTROL THE NARROWING COULD BREAK: a viewer still sees their OWN name.
     *
     * `merchantTenantRoot()` answers null for a demoted row, so a predicate built from it alone
     * would hide a demoted merchant's name from their own note — a visible regression with no
     * security value, since a viewer learns nothing from being told who they are. The explicit
     * self-authorship limb exists for this case and this case exists for that limb.
     */
    public function test_the_control_a_demoted_merchant_still_sees_their_own_name(): void
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator Person']);
        $merchant = $this->makeMerchant(['name' => 'Selfnaming Merchant', 'created_by' => $operator->id]);
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();

        foreach (['Show Order', 'Manage Order', 'Manage Order Note'] as $p) {
            $this->grantPermission(User::find($merchant->id), $p);
        }

        $order = $this->makeOrder($store, ['product_order_id' => 'N-10']);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note this merchant typed themselves',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $store->id,
        ]);

        DB::table('order_notes')->where('id', $note->id)->update(['created_by' => $merchant->id]);

        $demoted = User::find($merchant->id);
        $demoted->type = 'Shop Manager';
        $demoted->save();
        (new User)->flushCache();

        $panel = $this->notesPanel($this->detailHtml(User::find($merchant->id), $order->id));

        $this->assertStringContainsString('Selfnaming Merchant', $panel,
            'A demoted merchant stopped being named on their own note. The narrowing must not '
            . 'take that away: `merchantTenantRoot()` is null for such a row, so without the '
            . 'self-authorship limb the predicate hides the viewer from themselves.');
    }

    // =======================================================================================
    //  HELPERS
    // =======================================================================================

    /**
     * THE DISPLAY COST OF THE SAME NARROWING, pinned for the same reason as the Lynomia one.
     *
     * `merchantTenantRoot()` is null on BOTH sides for a demoted employer and their staff, and a
     * null root on either side refuses -- deliberately, because `null === null` would have been the
     * C-03 defect again in a new spelling. The consequence is that staff of a self-demoted merchant
     * stop seeing their employer's name on notes the employer wrote. Display only: the note body
     * still renders, and no order field or money is touched.
     *
     * Reported by the independent tenancy review of the C-03 fix. Accepted as the fail-closed side
     * of the same owner fork, and measured here so it is a decision rather than a surprise.
     */
    public function test_the_cost_staff_of_a_self_demoted_merchant_are_not_shown_the_employers_name(): void
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator Person']);
        $merchant = $this->makeMerchant(['name' => 'Employer Merchant Person', 'created_by' => $operator->id]);
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();

        $staff = $this->makeStaff(User::find($merchant->id), ['name' => 'Staff Person']);
        $staff->current_store = $store->id;
        $staff->save();

        foreach (['Show Order', 'Manage Order', 'Manage Order Note'] as $p) {
            $this->grantPermission(User::find($staff->id), $p);
        }

        $order = $this->makeOrder($store, ['product_order_id' => 'N-11']);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'A note the employer typed before demoting themselves',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $store->id,
        ]);

        DB::table('order_notes')->where('id', $note->id)->update(['created_by' => $merchant->id]);

        $employer = User::find($merchant->id);
        $employer->type = 'Shop Manager';
        $employer->save();
        (new User)->flushCache();

        $this->assertSame((int) $merchant->id, (int) User::find($staff->id)->creatorId(),
            'PREMISE: the staff member still resolves to the employer under the OLD rule, so the '
            . 'name below used to be shown.');

        $panel = $this->notesPanel($this->detailHtml(User::find($staff->id), $order->id));

        $this->assertStringContainsString('A note the employer typed before demoting themselves', $panel,
            'premise: the note rendered, so the assertion below is about the NAME.');
        $this->assertStringNotContainsString('Employer Merchant Person', $panel,
            'THE ACCEPTED COST IS NO LONGER WHAT THIS TEST RECORDS. Staff of a self-demoted '
            . 'merchant were shown the employer\'s name again. Not a security regression by '
            . 'itself -- but `authorNameFor()`\'s docblock and this case describe the refusal as '
            . 'the behaviour, so whichever moved must be re-measured.');
    }

    private function detailHtml(User $viewer, int $orderId): string
    {
        $response = $this->actingAs($viewer)->get('/order-view/' . Crypt::encrypt($orderId));

        $this->assertSame(200, $response->status(),
            'premise: the detail page rendered rather than redirecting on a permission or '
            . 'ownership refusal, which would make every assertion below vacuous');

        return $response->getContent();
    }

    /**
     * The notes panel only. NOT the whole page: the layout greets the signed-in user by name in
     * the header, so a body-wide search for the reader's name answers a different question —
     * the mistake `OrderDetailTest` records making first.
     */
    /** One note's card, from its own text to the end of its block. */
    private function noteCardFor(string $panel, string $noteText): string
    {
        $start = strpos($panel, $noteText);

        $this->assertNotFalse($start, 'premise: the note is in the panel');

        // The author line and the timestamp both sit in this note's `cart-time-wrapper`, which
        // closes well inside 900 characters of the note's text.
        return substr($panel, $start, 900);
    }

    private function notesPanel(string $body): string
    {
        $start = strpos($body, 'Order Notes');

        $this->assertNotFalse($start, 'premise: the notes panel heading was found');

        return substr($body, $start);
    }

    private function validOrderPayload(): array
    {
        $product = \App\Models\Product::forceCreate([
            'name' => 'note', 'slug' => 'note-' . uniqid(),
            'price' => 10, 'sale_price' => 10, 'cost_price' => 4,
            'product_stock' => 9, 'track_stock' => 1, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1,
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);

        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Note', 'last_name' => 'Buyer',
            'email' => 'note' . uniqid() . '@example.test',
            'password' => bcrypt('x'), 'store_id' => $this->store->id,
        ]);

        return [
            'customer_id' => $customer->id,
            'products' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 10]],
            'payment_type' => 'cod', 'payment_status' => 'Unpaid', 'final_price' => 10,
            'first_name' => 'Note', 'last_name' => 'Buyer',
            'email' => 'note@example.test', 'telephone' => '1',
            'address' => 'x', 'city' => 'y', 'state' => 'z', 'country' => 'q',
        ];
    }
}
