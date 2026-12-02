<?php

namespace Tests\Feature\Merchant;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-525` — THE COUPON FORM'S OWN SUBMIT GUARD DOES NOT AGREE WITH THE SERVER IT GUARDS.
 * =================================================================================================
 *
 * `CouponController::store()` and `::update()` carry the same block, and it decides three things:
 *
 *     if ($request->coupon_type !== 'percentage' && isset($request->minimum_spend)) {
 *         if ($discountAmount >= $minimumSpend)  -> 'Discount amount is bigger than Minimum spend'
 *         elseif ($maxSpend <= $discountAmount)  -> 'Discount amount is bigger than Maximum spend'
 *     }
 *
 * `coupon/create.blade.php` and `coupon/edit.blade.php` each carried their OWN copy of a guard that
 * agreed with none of it:
 *
 *     if (couponType !== 'percentage' && discountAmount > minimumSpend) { … }
 *
 * THREE DISAGREEMENTS, each of which lets a submission the server will refuse leave the browser:
 *
 *   1. **EQUAL.** `>=` on the server, `>` in the browser. A discount of exactly the minimum spend
 *      passed the client and was refused. This is the one carried into this slice by name.
 *   2. **THE MAXIMUM SPEND IS NOT CHECKED AT ALL** in the browser. The server refuses
 *      `maximum_spend <= discount_amount`.
 *   3. **AND AN EMPTY MAXIMUM SPEND IS A REFUSAL**, which is the worst of the three because nothing
 *      anywhere said so. `ConvertEmptyStringsToNull` is in this application's global middleware
 *      stack (measured), so a blank `maximum_spend` arrives as `null`, and PHP 8.3 evaluates
 *      `null <= '5'` as TRUE. So **a merchant who fills in a minimum spend and leaves the maximum
 *      blank cannot save a flat coupon at all**, and the browser let them try. The guard's gate is
 *      `isset($request->minimum_spend)`, and `Illuminate\Http\Request::__isset()` is
 *      `! is_null($this->__get($key))`, so a blank MINIMUM skips the whole block instead.
 *
 * The cost of each is the merchant's whole form: the refusal is `redirect()->back()
 * ->with('error', …)` with no `withInput()`, and `ModalFormRefusalFeedbackTest` section 3 pins that
 * this AJAX-modal path cannot carry the typed input back even if it were flashed.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE SERVER'S RULE IS NOT CHANGED BY THIS SLICE, AND THAT IS DELIBERATE.** What a coupon may be
 * is a business rule, and three of these boundaries are arguable — a discount equal to the minimum
 * spend reads like it should be allowed, and a mandatory maximum spend reads like an accident. They
 * are raised for the owner as `J180` and `J181`. Until the owner answers, the server's behaviour is
 * the product's behaviour, and the only defect engineering may close is the client **lying about
 * it**.
 *
 * ------------------------------------------------------------------------------------------------
 * **HOW THIS FILE AVOIDS BEING A SECOND STATEMENT OF THE SAME BELIEF.** The truth table below is
 * MEASURED by posting each row at `coupon.store` and reading which refusal comes back — the server
 * is the oracle, not this file's opinion of it. The client half is then asserted against
 * `App\Support\Commerce\CouponSpendRule`, the single first-party expression of the rule that the
 * controller now refuses with AND the view now renders its thresholds from, so a change to either
 * side moves both. The browser's own execution of the guard is measured separately and cannot live
 * in this suite — `docs/development/phase-2/tools/check-coupon-spend-guard-live.cjs`, because CI
 * installs no Node (`.github/workflows/ci.yml` has no `setup-node`), so a test that shelled out to
 * it would be red in CI rather than informative.
 */
final class CouponSpendGuardAgreesWithTheServerTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        foreach (['Manage Coupon', 'Create Coupon', 'Edit Coupon'] as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);
    }

    /**
     * THE TRUTH TABLE. Every row is posted at the real route and the real refusal read back.
     *
     * `maximum_spend => ''` and `minimum_spend => ''` are written as empty strings ON PURPOSE: that
     * is what an untouched `Form::number()` posts, and `ConvertEmptyStringsToNull` is the thing
     * that turns it into the `null` the server's `isset`/`<=` then see. Writing `null` here would
     * skip the middleware's part and measure a payload no browser sends.
     *
     * @return array<string,array{type:string,discount:string,min:string,max:string,refusal:?string}>
     */
    private function rows(): array
    {
        return [
            'flat, discount below both'        => ['type' => 'flat', 'discount' => '5',  'min' => '10', 'max' => '100', 'refusal' => null],
            'flat, discount EQUALS the minimum' => ['type' => 'flat', 'discount' => '10', 'min' => '10', 'max' => '100', 'refusal' => 'Minimum'],
            'flat, discount above the minimum' => ['type' => 'flat', 'discount' => '11', 'min' => '10', 'max' => '100', 'refusal' => 'Minimum'],
            'flat, discount EQUALS the maximum' => ['type' => 'flat', 'discount' => '5',  'min' => '10', 'max' => '5',   'refusal' => 'Maximum'],
            'flat, discount above the maximum' => ['type' => 'flat', 'discount' => '5',  'min' => '10', 'max' => '3',   'refusal' => 'Maximum'],
            'flat, maximum left BLANK'         => ['type' => 'flat', 'discount' => '5',  'min' => '10', 'max' => '',    'refusal' => 'Maximum'],
            'flat, minimum left BLANK'         => ['type' => 'flat', 'discount' => '5',  'min' => '',   'max' => '',    'refusal' => null],
            'fixed product discount, EQUALS the minimum' => ['type' => 'fixed product discount', 'discount' => '10', 'min' => '10', 'max' => '100', 'refusal' => 'Minimum'],
            'percentage is exempt from the whole block' => ['type' => 'percentage', 'discount' => '10', 'min' => '10', 'max' => '3', 'refusal' => null],
        ];
    }

    /** Post one row and return the refusal the SERVER gave: 'Minimum', 'Maximum' or null. */
    private function driveTheServer(array $row): ?string
    {
        $this->seq++;
        $ref = $this->uniqueFixtureRef() . '-' . $this->seq;

        $response = $this->actingAs($this->merchant)
            ->from(route('coupon.index'))
            ->post(route('coupon.store'), [
                'coupon_name' => 'Coupon ' . $ref,
                'coupon_code' => 'CODE' . strtoupper(substr(md5($ref), 0, 10)),
                'coupon_type' => $row['type'],
                'discount_amount' => $row['discount'],
                'minimum_spend' => $row['min'],
                'maximum_spend' => $row['max'],
                'coupon_limit' => '10',
                'coupon_expiry_date' => '2030-01-01',
                /* The three switches' hidden `0` companions. `coupons.sale_items` and
                   `free_shipping_coupon` are NOT NULL, so a payload without them 500s on the
                   insert -- which is a FIXTURE gap, not a defect: the real form ships a
                   `<input type="hidden" name="…" value="0">` beside each switch. Omitting them
                   made every accepting row look like a server error. */
                'status' => '1',
                'sale_items' => '0',
                'free_shipping_coupon' => '0',
            ]);

        $response->assertRedirect(route('coupon.index'));

        $session = $response->getSession();
        $error = (string) $session->get('error');
        $success = (string) $session->get('success');

        /* THE PREMISE. Without these, a permission refusal or a *different* validation failure
           would be scored as the spend refusal and the whole table would be fiction. */
        $this->assertStringNotContainsString('Permission denied', $error,
            'the probe hit the permission branch, not the spend branch');

        if ($error === '') {
            $this->assertStringContainsString('Coupon successfully created.', $success,
                'the row neither refused nor succeeded, so something else in this handler answered '
                . 'and the table below would be measuring it');

            return null;
        }

        if (str_contains($error, 'Discount amount is bigger than Minimum spend')) {
            return 'Minimum';
        }

        if (str_contains($error, 'Discount amount is bigger than Maximum spend')) {
            return 'Maximum';
        }

        $this->fail('the row was refused by something that is not the spend guard: ' . $error);
    }

    // =============================================================================================
    //  1. WHAT THE SERVER REALLY DOES
    // =============================================================================================

    public function test_the_servers_spend_boundary_is_what_this_file_claims_it_is(): void
    {
        $measured = [];
        foreach ($this->rows() as $label => $row) {
            $measured[$label] = $this->driveTheServer($row);
        }

        $expected = [];
        foreach ($this->rows() as $label => $row) {
            $expected[$label] = $row['refusal'];
        }

        $this->assertSame($expected, $measured,
            'the coupon spend rule this slice makes the client agree with is not the rule the '
            . 'server applies any more. Re-read CouponController::store() and the client guard '
            . 'together -- changing one without the other is GAP-525 itself.');
    }

    // =============================================================================================
    //  2. THE ONE EXPRESSION OF THE RULE BOTH SIDES NOW READ
    // =============================================================================================

    public function test_the_shared_rule_reproduces_the_measured_server_boundary_row_for_row(): void
    {
        $rule = \App\Support\Commerce\CouponSpendRule::class;

        foreach ($this->rows() as $label => $row) {
            $server = $this->driveTheServer($row);

            /* The middleware's part, reproduced exactly: '' reaches the handler as null. */
            $refusal = $rule::refusal(
                $row['type'],
                $row['discount'] === '' ? null : $row['discount'],
                $row['min'] === '' ? null : $row['min'],
                $row['max'] === '' ? null : $row['max'],
            );

            $expected = $server === null
                ? null
                : ($server === 'Minimum'
                    ? __('Discount amount is bigger than Minimum spend')
                    : __('Discount amount is bigger than Maximum spend'));

            $this->assertSame($expected, $refusal,
                "CouponSpendRule disagrees with the running handler on: {$label}");
        }
    }

    // =============================================================================================
    //  3. WHAT THE FORM SENDS TO THE BROWSER
    // =============================================================================================

    /** @return array{create:string,edit:string} the two rendered forms */
    private function renderedForms(): array
    {
        /* `Edit Coupon` is granted in setUp with the others, NOT here: Laratrust caches a user's
           permissions in the application cache, so a grant made after the principal has already
           been used answers `false` for the rest of the test and the edit form 302s. Measured. */
        $merchant = User::find($this->merchant->id);

        $coupon = new \App\Models\Coupon();
        /* FORCE-FILLED, NOT `create()`. `Coupon::$fillable` lists eight columns and `store_id`,
           `minimum_spend` and `maximum_spend` are not among them, so a mass-assigned fixture lands
           with `store_id = null` -- and `couponIsOutsideCurrentStore()` reads a null `store_id` as
           ANOTHER STORE'S, so `coupon.edit` answered 302 `Permission denied.` on a coupon the test
           believed it owned. Measured; a weaker premise than `assertOk()` would have scored that
           refusal page as "the form carries no old guard". */
        $coupon->forceFill([
            'coupon_name' => 'Existing ' . $this->uniqueFixtureRef(),
            'coupon_code' => 'EXIST' . strtoupper(substr(md5($this->uniqueFixtureRef()), 0, 8)),
            'coupon_type' => 'flat',
            'discount_amount' => 5,
            'minimum_spend' => 10,
            'maximum_spend' => 100,
            'coupon_limit' => 10,
            'coupon_expiry_date' => '2030-01-01',
            'status' => 1,
            'sale_items' => 0,
            'free_shipping_coupon' => 0,
            'store_id' => $this->store->id,
        ])->save();

        $create = $this->actingAs($merchant)->get(route('coupon.create'));
        $create->assertOk();

        $edit = $this->actingAs($merchant)->get(route('coupon.edit', $coupon->id));
        $edit->assertOk();

        foreach (['create' => $create, 'edit' => $edit] as $which => $response) {
            /* THE PREMISE, and it is the one a weak harness gets wrong: a refusal page is long,
               well-formed and contains none of what is asserted below, so it would make every
               absence look like a passing assertion. */
            $this->assertStringContainsString('name="discount_amount"', $response->getContent(),
                "the {$which} response is not the coupon form -- it has no discount field");
        }

        return ['create' => $create->getContent(), 'edit' => $edit->getContent()];
    }

    public function test_both_forms_carry_the_servers_thresholds_rather_than_their_own(): void
    {
        $contract = \App\Support\Commerce\CouponSpendRule::clientContract();

        foreach ($this->renderedForms() as $which => $html) {
            $this->assertStringContainsString('data-ss-coupon-spend-rule', $html,
                "the {$which} form no longer carries the spend rule the browser guard reads, so "
                . 'that guard is back to stating its own boundary');

            foreach ([$contract['minimumMessage'], $contract['maximumMessage']] as $message) {
                $this->assertStringContainsString(e($message, false), $html,
                    "the {$which} form does not carry the refusal wording the rule declares");
            }

            $this->assertStringNotContainsString('discountAmount > minimumSpend', $html,
                "the {$which} form still carries the OLD guard, which lets a discount equal to "
                . 'the minimum spend through');
        }
    }

    /**
     * A BLANK DISCOUNT IS THE `required` VALIDATOR'S BUSINESS, NOT THE SPEND GUARD'S.
     *
     * This is the row the browser guard SKIPS, and skipping it has to be measured rather than
     * reasoned about: `null >= '10'` is PHP 8's null-versus-string comparison, which is not the
     * numeric one it looks like. If the server DID answer with a spend refusal here, the guard
     * would have to fire too, and a second wrong message would appear above a field the browser is
     * already complaining about.
     */
    public function test_a_blank_discount_is_refused_by_the_validator_not_the_spend_rule(): void
    {
        $this->seq++;
        $ref = $this->uniqueFixtureRef() . '-blank-' . $this->seq;

        $response = $this->actingAs($this->merchant)
            ->from(route('coupon.index'))
            ->post(route('coupon.store'), [
                'coupon_name' => 'Coupon ' . $ref,
                'coupon_code' => 'CODE' . strtoupper(substr(md5($ref), 0, 10)),
                'coupon_type' => 'flat',
                'discount_amount' => '',
                'minimum_spend' => '10',
                'maximum_spend' => '100',
                'coupon_limit' => '10',
                'coupon_expiry_date' => '2030-01-01',
                'status' => '1',
                'sale_items' => '0',
                'free_shipping_coupon' => '0',
            ]);

        $response->assertRedirect(route('coupon.index'));
        $error = (string) $response->getSession()->get('error');

        $this->assertNotSame('', $error, 'a coupon with no discount was accepted');
        $this->assertStringNotContainsString('Discount amount is bigger than', $error,
            'the spend rule answered a blank discount, so the browser guard must stop skipping '
            . 'that row -- see spend-rule-guard.blade.php');
        $this->assertStringContainsString('discount amount', strtolower($error),
            'the refusal does not name the discount field: ' . $error);

        /* And the shared rule agrees, which is what the guard is rendered from. */
        $this->assertNull(
            \App\Support\Commerce\CouponSpendRule::refusal('flat', null, '10', '100'));
    }

    /**
     * THE GUARD'S OWN WORDING IS TRANSLATED. `__()` returns the English key when `ar.json` has no
     * entry, so an Arabic merchant would be refused in English with nothing red anywhere.
     */
    public function test_the_guard_messages_are_declared_in_both_languages(): void
    {
        $root = dirname(__DIR__, 3);
        $en = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true);
        $ar = json_decode((string) file_get_contents($root . '/resources/lang/ar.json'), true);

        foreach ([
            'The discount must be less than the minimum spend. A discount equal to it is refused.',
            'The discount must be less than the maximum spend, and a maximum spend is required once a minimum spend is set.',
        ] as $key) {
            $this->assertArrayHasKey($key, $en, 'en.json is missing: ' . $key);
            $this->assertArrayHasKey($key, $ar, 'ar.json is missing: ' . $key);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', (string) $ar[$key],
                'the ar.json entry is not in Arabic, which reads as translated and is not: ' . $key);
        }

        /* AND THEY ARE THE ONES THE CONTRACT EMITS, so a renamed key cannot leave the pair above
           translated and the guard speaking English. */
        $contract = \App\Support\Commerce\CouponSpendRule::clientContract();
        $this->assertArrayHasKey($contract['minimumMessage'], $en);
        $this->assertArrayHasKey($contract['maximumMessage'], $en);
    }

    public function test_the_guard_is_in_one_place_so_the_two_forms_cannot_drift(): void
    {
        $partial = resource_path('views/coupon/partials/spend-rule-guard.blade.php');

        $this->assertFileExists($partial,
            'the shared guard partial is gone; the two forms are back to a copy each, which is '
            . 'how the create form and the edit form came to disagree in the first place');

        foreach (['create', 'edit'] as $which) {
            $source = (string) file_get_contents(resource_path("views/coupon/{$which}.blade.php"));
            $this->assertStringContainsString('coupon.partials.spend-rule-guard', $source,
                "coupon/{$which}.blade.php no longer includes the shared guard");
        }
    }
}
