<?php

namespace Tests\Feature\Merchant;

use App\Models\Category;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-524` — THE PARENT-CATEGORY DROPDOWN OFFERS OPTIONS THE SERVER REFUSES.
 * =================================================================================================
 *
 * `CategoryController::resolveParentId()` walks UP the `parent_id` chain from the proposed parent
 * and returns `null` — refusing with `The parent category is not valid.` — as soon as the walk
 * reaches the category being edited. So the server refuses the category ITSELF **and every one of
 * its descendants**, because a descendant's chain passes through it.
 *
 * `resources/views/category/edit.blade.php`'s `<option>` loop disabled only
 * `$cat['id'] == $category->id` — the category itself. **Every descendant was selectable**, looked
 * exactly like a valid choice, and was refused on submit. The merchant then loses the edit
 * entirely: the refusal is `redirect()->back()->with('error', …)` with no `withInput()`, and
 * `Tests\Feature\Merchant\ModalFormRefusalFeedbackTest` pins (section 3) that the AJAX-modal
 * architecture cannot recover the typed input even if it were flashed. So a greyed-out option that
 * should have been greyed out costs a merchant their whole form.
 *
 * ------------------------------------------------------------------------------------------------
 * WHY THE REFUSED SET IS **DRIVEN**, NOT LISTED. The whole failure mode here is a client that
 * believes something about the server which is not true. A test that hard-codes "the self and its
 * descendants" and checks the view against that list would be a second statement of the same
 * belief, and would pass if both it and the view were wrong together. So this file:
 *
 *   1. POSTS each candidate parent at `category.update` and records which ones the SERVER refuses;
 *   2. restores the row after every probe, through Eloquent, so an ACCEPTED probe does not change
 *      the tree the next probe walks (`Category` is `Cachable`, so a raw write would also leave
 *      route-model binding serving the pre-write row — CLAUDE.md, three measured false readings);
 *   3. then asserts the rendered `<option disabled>` set equals the measured refused set exactly.
 *
 * Both directions, so neither over- nor under-disabling passes: an option the server accepts must
 * NOT be disabled either, or the view would be hiding legitimate choices.
 *
 * ------------------------------------------------------------------------------------------------
 * THE FIXTURE IS THREE DEEP ON PURPOSE. With only root→child, "the self and its child" and "the
 * self and its subtree" are the same set, so a fix that disabled only DIRECT children would pass.
 * `C` is a grandchild, and it is refused by the server (C→B→A), so it pins the transitive rule.
 *
 * `D` is an unrelated root. It is the control: the server accepts it, so it must stay selectable.
 */
final class CategoryParentOptionsAgreeWithTheServerTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    /** @var array<string,Category> */
    private array $tree = [];

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        foreach (['Manage Product Category', 'Edit Product Category'] as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);

        // A (root) -> B (child of A) -> C (child of B);  D is an unrelated root.
        $this->tree['A'] = $this->makeCategory('Apparel', 0);
        $this->tree['B'] = $this->makeCategory('Shirts', (int) $this->tree['A']->id);
        $this->tree['C'] = $this->makeCategory('Linen shirts', (int) $this->tree['B']->id);
        $this->tree['D'] = $this->makeCategory('Footwear', 0);
    }

    private function makeCategory(string $name, int $parentId): Category
    {
        return Category::create([
            'name' => $name,
            'slug' => 'collections/' . strtolower(str_replace(' ', '-', $name)) . '-' . $this->uniqueFixtureRef(),
            'parent_id' => $parentId,
            'trending' => 0,
            'status' => 1,
            'store_id' => $this->store->id,
        ]);
    }

    // =============================================================================================
    //  1. WHAT THE SERVER REALLY REFUSES -- measured by driving it
    // =============================================================================================

    /**
     * Drive `category.update` once per candidate parent and return the ids the server REFUSED.
     *
     * @return array<int,int> sorted, re-indexed
     */
    private function parentIdsTheServerRefusesFor(Category $self): array
    {
        $originalParent = $self->parent_id;
        $refused = [];

        foreach ($this->tree as $candidate) {
            $response = $this->actingAs($this->merchant)
                ->from(route('category.index'))
                ->put(route('category.update', $self->id), [
                    'name' => $self->name,
                    'parent_id' => (string) $candidate->id,
                    'trending' => 0,
                    'status' => 1,
                ]);

            /* THE PREMISE. A 403 or a 500 would flash something else entirely and would make every
               candidate look "refused", which is exactly how this measurement could lie. */
            $response->assertRedirect(route('category.index'));

            $flash = (string) $response->getSession()->get('error');

            $this->assertStringNotContainsString('Permission denied', $flash,
                'the probe hit the permission branch, not the parent branch, so the refused set '
                . 'below would be every candidate for the wrong reason');

            if (str_contains($flash, 'The parent category is not valid.')) {
                $refused[] = (int) $candidate->id;
            }

            /* RESTORE THROUGH ELOQUENT. An accepted probe really did write `parent_id`, and the
               next probe walks the tree it leaves behind. Eloquent flushes the model cache; a raw
               `DB::table()` write would not. */
            $row = Category::withoutGlobalScopes()->find($self->id);
            $row->parent_id = $originalParent;
            $row->save();
        }

        sort($refused);

        return $refused;
    }

    public function test_the_server_refuses_the_category_itself_and_every_descendant(): void
    {
        $refused = $this->parentIdsTheServerRefusesFor($this->tree['A']);

        $expected = [(int) $this->tree['A']->id, (int) $this->tree['B']->id, (int) $this->tree['C']->id];
        sort($expected);

        $this->assertSame($expected, $refused,
            'the server no longer refuses exactly {self, child, grandchild}, so the rule this '
            . 'whole file measures the client against has changed and the client must be re-read');
    }

    public function test_the_server_accepts_a_parent_above_the_category(): void
    {
        /* B's own parent A is ABOVE it, so the walk from A never reaches B. This is the control for
           the test above: without it, a handler that refused every parent would satisfy it. */
        $refused = $this->parentIdsTheServerRefusesFor($this->tree['B']);

        $this->assertNotContains((int) $this->tree['A']->id, $refused,
            'the server refused a parent ABOVE the category, which no rule in resolveParentId() '
            . 'asks for');
        $this->assertContains((int) $this->tree['C']->id, $refused);
    }

    // =============================================================================================
    //  2. WHAT THE EDIT FORM OFFERS -- the defect
    // =============================================================================================

    /**
     * The `value`s of the `<option disabled>` elements in the parent select.
     *
     * @return array<int,int> sorted, re-indexed
     */
    private function disabledParentOptions(Category $self): array
    {
        $response = $this->actingAs($this->merchant)->get(route('category.edit', $self->id));
        $response->assertOk();

        $html = $response->getContent();

        /* THE PREMISE, so a refusal page or a JSON "Category Not Found!" cannot satisfy the
           assertions below by containing no disabled options at all. */
        $this->assertStringContainsString('name="parent_id"', $html,
            'the response is not the edit form -- there is no parent select in it, so counting '
            . 'its disabled options measures nothing');

        $select = $this->parentSelectMarkup($html);

        preg_match_all('/<option\b[^>]*>/i', $select, $options);

        $disabled = [];
        foreach ($options[0] as $option) {
            if (! preg_match('/\bdisabled\b/i', $option)) {
                continue;
            }
            if (preg_match('/value="(\d+)"/', $option, $value)) {
                $disabled[] = (int) $value[1];
            }
        }

        sort($disabled);

        return $disabled;
    }

    /** The markup of the `parent_id` select only, so options from other selects cannot be counted. */
    private function parentSelectMarkup(string $html): string
    {
        $start = strpos($html, 'name="parent_id"');
        $this->assertNotFalse($start);

        $end = strpos($html, '</select>', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    public function test_every_parent_the_server_refuses_is_disabled_in_the_dropdown(): void
    {
        $self = $this->tree['A'];

        $refused = $this->parentIdsTheServerRefusesFor($self);
        $disabled = $this->disabledParentOptions($self);

        $this->assertSame($refused, $disabled,
            'the parent dropdown and the server disagree about which parents are allowed. '
            . 'The server refuses ' . json_encode($refused) . ' and the form disables '
            . json_encode($disabled) . ', so the merchant can pick an option that looks valid, '
            . 'and loses the whole form to `The parent category is not valid.`');
    }

    public function test_an_accepted_parent_is_still_selectable(): void
    {
        /* THE OTHER DIRECTION. Disabling the lot would satisfy the test above. */
        $disabled = $this->disabledParentOptions($this->tree['B']);

        $this->assertNotContains((int) $this->tree['A']->id, $disabled,
            'A is above B and the server accepts it, but the form will not let the merchant '
            . 'choose it');
        $this->assertNotContains((int) $this->tree['D']->id, $disabled,
            'D is an unrelated root the server accepts, but the form will not let the merchant '
            . 'choose it');
    }

    public function test_the_create_form_disables_nothing_because_the_server_refuses_nothing(): void
    {
        /* `resolveParentId($value, null)` skips the walk entirely on create, so there is no self to
           reach and no option to disable. Pinned so a fix for the edit form is not copied here,
           where it would grey out valid choices. */
        $this->grantPermission(User::find($this->merchant->id), 'Create Product Category');

        $response = $this->actingAs(User::find($this->merchant->id))->get(route('category.create'));
        $response->assertOk();

        $select = $this->parentSelectMarkup($response->getContent());

        $this->assertDoesNotMatchRegularExpression('/<option\b[^>]*\bdisabled\b/i', $select,
            'the create form disables a parent option, but resolveParentId() refuses nothing on '
            . 'create');
    }
}
