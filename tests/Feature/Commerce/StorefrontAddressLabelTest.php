<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F097 / P4-F098 — THE STOREFRONT ADDRESS BOOK ASKED FOR TWO FIELDS AND THREW BOTH AWAY.
 * =================================================================================================
 *
 * ONE DEFECT WITH TWO FINDING IDS, DRIVEN AS ONE TEST because it is one root cause: the form posts
 * two names that are not in `DeliveryAddress::$fillable`, and `saveAddress()` mass-assigns
 * `$request->all()`, so Eloquent drops them in silence.
 *
 *   `P4-F097`  the address book validates `address_type` as REQUIRED and then discards it
 *   `P4-F098`  `saveAddress` silently discards the delivery-instructions field
 *
 *       posted name       column / fillable key        what happened
 *       address_type      type                         dropped; `type` stayed at the default
 *       instructions      delivery_instructions        dropped; the column stayed null
 *
 * `address_type` is `'required'` in the validator, so the shopper CANNOT submit the form without
 * choosing a label — and the label was thrown away on every create and every update. The
 * instructions field is the one that loses operationally useful data: shipping guidance the shopper
 * typed ("leave it with the guard") that never reached the merchant at all.
 *
 * THE DISPLAY WAS WRONG IN THREE DIFFERENT DIRECTIONS AT ONCE, which is why nobody noticed one of
 * them. `pages/address.blade.php` prints `$address->address_type` as every card's heading — an
 * attribute the model does not have — so a saved card's heading was EMPTY. The same template's
 * optimistic jQuery writes `${formData.get('address_type')}` into that heading, so immediately
 * after saving it showed the raw select VALUE, a bare `0`, `1` or `2`; one reload later the same
 * card went blank. (Those two JS sites are not in either finding. Found by re-reading the template
 * rather than the finding.) And the edit form read `$address->address_type` to pick its selected
 * option — null, and `null == '0'` is FALSE in PHP 8, so NO option carried `selected` and the
 * browser fell back to the first one. Every stored address re-opened as "Home".
 *
 * SO A FIX THAT ONLY MAPPED THE WRITE WOULD STILL SHOW A BLANK HEADING AND STILL RE-OPEN AS HOME.
 * That is the specific trap the reviewer's correction on `P4-F097` names, and it is why this file
 * asserts the round trip (write, card, edit form) rather than the column alone.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY AN EXPLICIT MAP AND NOT A WIDER `$fillable`
 * -------------------------------------------------------------------------------------------------
 *
 * Adding `address_type` and `instructions` to `$fillable` would make them columns' aliases and turn
 * the REQUEST KEY into the authoritative name. The codebase has already standardised the other way
 * — the merchant API writes `'type' => $validated['address_type']` explicitly
 * (`Api\DashboardController::addCustomer()`) — and a second spelling of a column is how
 * `address_type` came to exist in the first place. The premise case below asserts the fillable set
 * in BOTH directions so that a later "fix" of that shape turns this file red instead of green.
 *
 * The label text lives on the model as one accessor, `DeliveryAddress::getTypeLabelAttribute()`,
 * for the reason the same day's `P4-F039` fix records: a map that is written out twice drifts, and
 * this template already needed it in two places. It is deliberately NOT added to `$appends` —
 * `DeliveryAddress` is serialised into API responses and appending a field there would be a
 * contract addition nobody asked for.
 */
final class StorefrontAddressLabelTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Home / Work / Other, as `address-form.blade.php`'s own `<option value>`s number them. */
    private const WORK = 1;
    private const OTHER = 2;

    /** @return array{0: Store, 1: Customer} */
    private function world(): array
    {
        /* delivery_addresses carries foreign keys to these three, and the posted form names id 1. */
        DB::table('countries')->insert(['id' => 1, 'name' => 'Land', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insert(['id' => 1, 'name' => 'State', 'country_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insert(['id' => 1, 'name' => 'City', 'country_id' => 1, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        [, $store] = $this->makeTenant();

        $shopper = Customer::forceCreate([
            'first_name' => 'Mallory',
            'last_name' => 'Shopper',
            'email' => 'mallory' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => \App\Models\User::class,
        ]);

        return [$store, $shopper];
    }

    /**
     * The payload the live form actually posts. `is_default` is NOT sent — it is only the
     * checkbox's HTML `id`, and `saveAddress()` skips validation entirely when the request has a
     * key of that name, which would stop every case here exercising the normal path.
     */
    private function formPost(array $overrides = []): array
    {
        return array_merge([
            'address_type' => (string) self::WORK,
            'instructions' => 'Leave it with the guard at the gate',
            'full_name' => 'Mallory Shopper',
            'phone' => '0000000',
            'address' => '1 Mallory Street',
            'city_id' => 1,
            'state_id' => 1,
            'postcode' => 12345,
            'country_id' => 1,
        ], $overrides);
    }

    /**
     * THE RAW ROW, NEVER AN ELOQUENT READ. `DeliveryAddress` is `Cachable` and carries no global
     * scope, so under `CACHE_STORE=array` an Eloquent read answers a different question than
     * "what is in the table".
     */
    private function row(int $id): object
    {
        return DB::table('delivery_addresses')->where('id', $id)->first();
    }

    /**
     * JUST THE ADDRESS-LABEL `<select>`, because the same form carries country, state and city
     * selects and the fixture's country is id 1 -- so an unscoped search for a selected
     * `value="1"` option is satisfied by geography and proves nothing about the label.
     */
    private function labelSelect(string $html): string
    {
        $this->assertSame(
            1,
            preg_match('#<select name="address_type".*?</select>#s', $html, $m),
            'PREMISE: the address-label `<select name="address_type">` is not in the rendered form, '
            . 'so the assertion below would be reading some other control: ' . substr($html, 0, 400)
        );

        return $m[0];
    }

    private function save(Store $store, Customer $shopper, array $payload)
    {
        $response = $this->actingAs($shopper, 'customers')
            ->postJson("/{$store->slug}/save-address", $payload);

        /* THE PREMISE EVERY OTHER ASSERTION RESTS ON. `saveAddress()` swallows every exception into
           `{status: false, 'Something went wrong!'}`, so a silently refused save would make every
           "the value is not stored" assertion below pass vacuously. */
        $this->assertTrue(
            (bool) $response->json('status'),
            'PREMISE: the save was REFUSED, so nothing below is measuring what it claims: '
            . (string) $response->getContent()
        );

        return $response;
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE COLUMN NAMES ARE THE AUTHORITATIVE ONES, IN BOTH DIRECTIONS. Without this, the cheapest
     * way to turn this whole file green is to widen `$fillable` — which would make the request key
     * authoritative over the column name and reintroduce the second spelling that caused the bug.
     */
    #[Test]
    public function test_premise_the_column_names_are_the_fillable_ones_and_the_posted_names_are_not(): void
    {
        $fillable = (new DeliveryAddress)->getFillable();

        foreach (['type', 'delivery_instructions'] as $column) {
            $this->assertContains($column, $fillable, sprintf(
                'PREMISE: `%s` is no longer fillable, so the explicit map in `saveAddress()` cannot '
                . 'write it and this file is testing something else.',
                $column
            ));
        }

        foreach (['address_type', 'instructions'] as $posted) {
            $this->assertNotContains($posted, $fillable, sprintf(
                '`%s` HAS BEEN ADDED TO `$fillable`. That turns the request key into the '
                . 'authoritative name for a column called something else, which is the shape of '
                . 'the defect P4-F097/P4-F098 record. The fix is the explicit map in '
                . '`saveAddress()`, as `Api\DashboardController::addCustomer()` already does.',
                $posted
            ));
        }
    }

    /**
     * THE FORM REALLY POSTS THESE TWO NAMES. If the template is ever corrected to post `type` and
     * `delivery_instructions` directly, the map in the controller becomes dead and this says so
     * rather than passing on a payload no browser sends.
     */
    #[Test]
    public function test_premise_the_live_form_posts_the_two_names_this_file_sends(): void
    {
        $form = (string) file_get_contents(
            resource_path('views/front_end/pages/address-form.blade.php')
        );

        $this->assertStringContainsString('name="address_type"', $form,
            'PREMISE: the form no longer posts `address_type`.');
        $this->assertStringContainsString('name="instructions"', $form,
            'PREMISE: the form no longer posts `instructions`.');
    }

    // =============================================================================================
    //  THE WRITE — P4-F097 and P4-F098
    // =============================================================================================

    #[Test]
    public function test_the_label_and_the_instructions_a_shopper_chooses_are_stored_on_create(): void
    {
        [$store, $shopper] = $this->world();

        $response = $this->save($store, $shopper, $this->formPost());
        $row = $this->row((int) $response->json('address_id'));

        $this->assertSame(self::WORK, (int) $row->type,
            'P4-F097: the shopper chose "Work" — a field the validator makes REQUIRED — and the '
            . '`type` column did not record it. `saveAddress()` mass-assigns `$request->all()` and '
            . '`address_type` is not fillable, so Eloquent dropped it in silence.');

        $this->assertSame('Leave it with the guard at the gate', (string) $row->delivery_instructions,
            'P4-F098: the shopper\'s delivery instructions were discarded. The form posts '
            . '`instructions`; the column is `delivery_instructions`. This is the half that loses '
            . 'data the merchant needs rather than only a label.');
    }

    #[Test]
    public function test_the_label_and_the_instructions_are_stored_on_update(): void
    {
        [$store, $shopper] = $this->world();

        $created = $this->save($store, $shopper, $this->formPost());
        $id = (int) $created->json('address_id');

        $this->save($store, $shopper, $this->formPost([
            'id' => $id,
            'address_type' => (string) self::OTHER,
            'instructions' => 'Ring twice',
        ]));

        $row = $this->row($id);

        $this->assertSame(self::OTHER, (int) $row->type,
            'the update path drops the label too — `$address->update($data)` mass-assigns the same '
            . 'array as the create path, so both need the one map, not two.');
        $this->assertSame('Ring twice', (string) $row->delivery_instructions,
            'the update path kept the previously stored instructions, so a shopper cannot correct '
            . 'them once saved.');
    }

    /**
     * THE CONTROL: nothing about this fix may let a posted value name the OWNER or the STORE. That
     * is P1-SEC-12's rule for this handler and a field map is exactly the kind of change that
     * erodes it.
     */
    #[Test]
    public function test_the_map_does_not_let_the_post_name_the_owner_or_the_store(): void
    {
        [$store, $shopper] = $this->world();
        [, $otherStore] = $this->makeTenant();

        $response = $this->save($store, $shopper, $this->formPost([
            'customer_id' => 999999,
            'store_id' => $otherStore->id,
            'type' => self::OTHER,
            'delivery_instructions' => 'posted under the column name',
        ]));

        $row = $this->row((int) $response->json('address_id'));

        $this->assertSame($shopper->id, (int) $row->customer_id,
            'the post named the owner and won. P1-SEC-12 requires the owner to come from the '
            . 'session and the store from the route.');
        $this->assertSame($store->id, (int) $row->store_id, 'the post named the store and won.');

        /* The posted column-name spellings must not beat the form's own names either: whichever
           wins, it must be the one the live form sends, or the map is ambiguous. */
        $this->assertSame(self::WORK, (int) $row->type,
            'a request carrying BOTH spellings resolved to the column-name one. The form\'s name '
            . 'is the input the product actually has; the map must be the only way in.');
        $this->assertSame('Leave it with the guard at the gate', (string) $row->delivery_instructions,
            'a request carrying both spellings resolved to the column-name one.');
    }

    // =============================================================================================
    //  THE DISPLAY — the half a write-only fix leaves broken
    // =============================================================================================

    #[Test]
    public function test_the_address_card_shows_the_label_and_not_a_blank_heading(): void
    {
        [$store, $shopper] = $this->world();

        $this->save($store, $shopper, $this->formPost());

        $page = $this->actingAs($shopper, 'customers')->get("/{$store->slug}/address");
        $page->assertOk();

        $html = (string) $page->getContent();

        $this->assertStringContainsString('>Work<', $html,
            'the card heading does not name the label. `pages/address.blade.php` printed '
            . '`$address->address_type` — an attribute the model does not have — so every stored '
            . 'address rendered with an EMPTY heading. A write-only fix leaves this exactly as it '
            . 'was, which is why it is asserted here and not inferred from the column.');

        $this->assertStringNotContainsString('>1<', $html,
            'the heading is printing the raw select VALUE rather than its label. That is what the '
            . 'template\'s optimistic jQuery did immediately after a save, and it must not become '
            . 'what the server renders.');
    }

    #[Test]
    public function test_the_edit_form_reopens_on_the_label_the_shopper_chose(): void
    {
        [$store, $shopper] = $this->world();

        $created = $this->save($store, $shopper, $this->formPost());
        $id = (int) $created->json('address_id');

        $form = $this->actingAs($shopper, 'customers')->getJson("/{$store->slug}/adress-form/{$id}");
        $html = (string) $form->json('html');

        /*
         * SCOPED TO THE LABEL SELECT, AND THE UNSCOPED VERSION OF THIS WAS MEASURED WRONG.
         * The first draft matched `/<option value="1"[^>]*selected/` over the WHOLE form, and the
         * mutation that puts the broken attribute back SURVIVED it -- because the same form carries
         * country, state and city selects, and the fixture's country is id 1, so a `value="1" …
         * selected` was always present somewhere. CLAUDE.md's rule exactly: an assertion over the
         * whole document answers "does this string exist anywhere".
         */
        $select = $this->labelSelect($html);

        $this->assertMatchesRegularExpression('/<option value="1"[^>]*selected/', $select,
            'the edit form does not pre-select the stored label, so every address re-opens as '
            . '"Home" and a shopper who edits their phone number silently relabels their address. '
            . 'The view read `$address->address_type` (null), and `null == \'0\'` is FALSE in PHP 8, '
            . 'so NO option carried `selected` and the browser fell back to the first.');

        $this->assertStringContainsString('Leave it with the guard at the gate', $html,
            'the instructions textarea re-opens EMPTY, so a shopper who edits anything else loses '
            . 'the guidance they had already given. The view read `$address->instructions`.');
    }

    /**
     * THE OPTIMISTIC CARD, asserted in the TEMPLATE rather than in a browser. The jQuery that
     * appends a card without reloading wrote the select's raw value into the heading, so the same
     * address read `1` for one page view and blank for every one after. A Feature test cannot run
     * jQuery; what it can do is refuse the spelling that produced it, next to the three sibling
     * fields in the same template that already read the option's TEXT.
     */
    #[Test]
    public function test_the_optimistic_card_does_not_write_a_raw_select_value_into_the_heading(): void
    {
        $template = (string) file_get_contents(
            resource_path('views/front_end/pages/address.blade.php')
        );

        $this->assertStringNotContainsString("formData.get('address_type')", $template,
            'the optimistic card still writes the raw select value (`0`, `1`, `2`) into the '
            . 'heading. The same template already reads `$(\'#city option:selected\').text()` for '
            . 'the three geography fields; the label should be read the same way.');
    }
}
