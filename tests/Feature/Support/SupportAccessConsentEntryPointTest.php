<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SUPPORT-004` / `J30` — THE CONSENT SCREEN'S NAVIGATION ENTRY POINT, AND WHOSE CHROME IT BELONGS
 * IN.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED ON THE INTEGRATION BASE. `routes/web.php` registers `support-access.index`
 * onto `SupportAccessConsentController@index`, and **no file in the application named it**: a grep
 * of `app/Listeners/` and `resources/views/superadmin/` for `support-access` returned zero, so the
 * only way to open the screen was to type its uri.
 * `tests/Feature/Ui/DeliveredScreenReachabilityTest` failed one case naming exactly that
 * controller, as an undeclared Feature failure on the base — the commit that introduced the screen
 * (`998cccd`-era `Wire the owner's J31 document list and J30's consent screen, and nothing more`)
 * is an ancestor of it.
 *
 * **THIS IS THE THIRD INSTANCE OF ONE SHAPE IN THIS PROJECT**, which is why it is fixed and not
 * declared. `merchant.announcements` (SUPPORT-002) had handler, view, feed service and passing
 * tests and no way in; "the KYC shape" was the same feature naming only itself. Both were closed
 * with a real entry point, never an allowance, and this follows their pattern rather than inventing
 * a third.
 *
 * -------------------------------------------------------------------------------------------------
 *  IT BELONGS IN THE MERCHANT CHROME, AND THAT IS READ OFF THE HANDLER RATHER THAN CHOSEN
 * -------------------------------------------------------------------------------------------------
 *
 * Getting this wrong puts a merchant's consent control in the operator's sidebar, so the answer is
 * taken from the predicate the screen itself enforces. `SupportAccessConsent::permits()` is
 *
 *     $root = UserPolicy::merchantTenantRoot($user);
 *     return $root !== null && $root === (int) $user->id;
 *
 * — so the **only** principal the screen admits is a merchant who is the root of their own tenant.
 * The platform operator is refused, and the controller's docblock states why in one line that
 * settles the chrome question: *"an operator who could consent would be self-authorising, which is
 * the state this requirement exists to end."* A staff member of the tenant is refused too, and a
 * merchant who has demoted their own `type` resolves no tenant at all.
 *
 * So: the **merchant panel header**, beside SUPPORT-002's two links, and **gated on the screen's
 * own predicate** rather than on a fresh one. That last part is the difference from the
 * announcements link, which needs no gate because its screen admits every merchant principal. Here
 * a staff member who saw the control would get a 403 from it, so the link and the screen are keyed
 * on one function and cannot disagree.
 *
 * `Auth::guard('web')`, NEVER `auth()->user()`, for the reason the controller gives: the default
 * guard is what `CustomAuth` can leave set to `customers` or `deliveryboy`, and `permits()` refuses
 * a non-`User` principal — but reading the right guard is what makes the refusal about the right
 * person rather than about a null.
 *
 * ENFORCEMENT IS NOT TOUCHED. `config('support_access.enforce')` stays `false`; the component never
 * reads it and neither does this file. Wiring a screen into the chrome is not a decision about
 * whether support access is refused at the door, which is `J30`'s remaining question.
 */
final class SupportAccessConsentEntryPointTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('admin_details');
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'Entry Merchant ' . bin2hex(random_bytes(4)),
            'email' => 'entry-merchant-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'Entry Store ' . bin2hex(random_bytes(3)),
            'email' => 'entry-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'entry-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    /**
     * The rendered panel chrome for this principal, whitespace collapsed.
     *
     * NOT `strip_tags()`. CLAUDE.md records it taking **80,007 bytes to 18,679** on `/finance`,
     * because the merchant layout inlines scripts containing bare `<` comparisons and `strip_tags()`
     * reads each as a tag opening — which silently inverts an ABSENCE assertion, and three of the
     * five cases below are absence assertions.
     */
    private function chromeFor(User $user): string
    {
        $response = $this->actingAs($user)->get(route('dashboard'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'premise: the merchant dashboard route exists');
        $this->assertNotSame(500, $response->getStatusCode(),
            'premise: the dashboard rendered. A 500 satisfies every absence assertion below.');

        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE PREMISE: the landed path, not the status code
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_merchant_really_lands_on_their_dashboard(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->get(route('dashboard'));

        /*
         * ASSERT THE LANDED PATH. CLAUDE.md: with `add_on_managers` empty every module gate answers
         * `redirect()->route('dashboard')` -- HTTP 200 on the dashboard -- "which a status-code
         * assertion photographs as the screen". Here the request IS the dashboard, so the premise
         * is that nothing redirected it somewhere that happens to render a header too.
         */
        $response->assertOk();

        $this->assertStringContainsString(
            'dash-h-item',
            $this->chromeFor($merchant),
            'premise: the panel HEADER rendered. Every case below asserts about a control inside '
            . 'it, and a page with no header satisfies the absence cases for free.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The entry point exists for the principal whose screen it is
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_tenant_root_has_a_navigation_entry_point_to_their_consent_screen(): void
    {
        [$merchant] = $this->merchantWithStore();

        $this->assertStringContainsString(
            route('support-access.index'),
            $this->chromeFor($merchant),
            'THE CONSENT SCREEN HAS NO WAY IN. `SUPPORT-004`\'s consent clause is the merchant\'s '
            . 'control over who reaches their store, and a screen reachable only by typing its uri '
            . 'is not delivered -- the owner\'s standard, quoted by '
            . 'DeliveredScreenReachabilityTest: "Backend code, an unreachable screen, or a passing '
            . 'isolated test is not complete product delivery." This is the THIRD instance of that '
            . 'shape here, after merchant.announcements and the KYC screens.'
        );
    }

    /**
     * THE ACCESSIBLE NAME, ASSERTED ON THE `aria-label` AND NOT ON THE WORDS.
     *
     * THE FIRST VERSION OF THIS CASE LOOKED FOR `Support access` / `وصول الدعم` anywhere in the
     * chrome, AND A MUTATION THAT DELETED THE `aria-label` ENTIRELY SURVIVED IT -- because the
     * `title` attribute carries those same words in both languages, so the fixture could not tell
     * "has an accessible name" from "has a tooltip". That is CLAUDE.md's ninth way a test passes
     * for the wrong reason, and the remedy it prescribes is not to weaken the mutation but to ask
     * what input separates the two readings: the accessible name is DELIBERATELY longer than the
     * tooltip, because a screen reader announces it out of context, so the longer string is the
     * one only the `aria-label` can carry.
     */
    public function test_the_entry_point_carries_an_accessible_name_in_both_languages(): void
    {
        $names = ['en' => 'Support access to your store', 'ar' => 'وصول الدعم إلى متجرك'];

        foreach ($names as $locale => $label) {
            [$merchant] = $this->merchantWithStore();
            /*
             * `language`, NOT `lang`. There is no `users.lang` column -- measured, by the engine
             * refusing the write -- and `SetLocate` reads `language`, which is what the sibling
             * `SupportAccessConsentScreenTest` sets for the same purpose. `setLocale()` alone
             * would also have worked for the string, but then the case would not be driving the
             * merchant's own stored preference, which is what a real Arabic merchant has.
             */
            $merchant->language = $locale;
            $merchant->save();

            $chrome = $this->chromeFor($merchant->fresh());

            $this->assertStringContainsString(
                'aria-label="' . $label . '"',
                $chrome,
                "THE ENTRY POINT HAS NO `{$locale}` ACCESSIBLE NAME. A header control whose only "
                . 'name is an icon has none at all, and the Store Link control in the same partial '
                . 'carries the measurement that `title` alone is not a reliable accessible name '
                . 'here. Asserted as the whole attribute, because the words alone also appear in '
                . 'the `title` and a mutation deleting the aria-label survived the version that '
                . 'looked for them loose.'
            );

            /*
             * AND THE DOCUMENT DIRECTION, so this is a bilingual check and not two copies of an
             * LTR one. CLAUDE.md: any UI change is checked in both directions. The control pins
             * no direction itself -- no `ml-`/`mr-`/`ps-`/`pe-` -- so it mirrors with the header
             * rather than against it, and this is what proves the page really mirrored.
             */
            $this->assertStringContainsString(
                $locale === 'ar' ? 'dir="rtl"' : 'dir="ltr"',
                $chrome,
                "the `{$locale}` panel did not render in the expected direction, so this case is "
                . 'not measuring the bilingual rendering it claims to'
            );

            // And the tooltip, which is a DIFFERENT string and a different control. Driven so the
            // assertion above cannot be satisfied by the two being collapsed into one.
            $this->assertStringContainsString(
                'title="' . ($locale === 'ar' ? 'وصول الدعم' : 'Support access') . '"',
                $chrome,
                "the entry point lost its `{$locale}` tooltip"
            );
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * And NOT for the principals the screen itself refuses
     * ---------------------------------------------------------------------------------------------
     */

    public function test_staff_of_the_tenant_are_not_offered_a_control_that_would_refuse_them(): void
    {
        [$merchant] = $this->merchantWithStore();

        $staff = $this->makeStaff($merchant, [
            'name' => 'Entry Staff ' . bin2hex(random_bytes(4)),
            'email' => 'entry-staff-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $this->assertStringNotContainsString(
            route('support-access.index'),
            $this->chromeFor($staff),
            'A STAFF MEMBER IS OFFERED THE CONSENT CONTROL AND THE SCREEN REFUSES THEM. '
            . '`SupportAccessConsent::permits()` admits only the tenant ROOT -- that is the narrow '
            . 'reading of SUPPORT-004 §5b and the reversible one -- so a link here leads to a 403. '
            . 'The link and the screen must be keyed on ONE predicate.'
        );

        // The control, which proves the absence above is about the gate and not about the fixture.
        $this->assertStringContainsString(
            route('support-access.index'),
            $this->chromeFor($merchant),
            'control: the tenant root of the SAME tenant is offered it, so the absence above is '
            . 'the predicate refusing staff rather than the header failing to render'
        );
    }

    public function test_the_platform_operator_is_not_offered_the_merchants_consent_control(): void
    {
        $operator = $this->makePlatformAdmin([
            'name' => 'Entry Operator ' . bin2hex(random_bytes(4)),
            'email' => 'entry-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $this->assertStringNotContainsString(
            route('support-access.index'),
            $this->chromeFor($operator),
            'THE OPERATOR IS OFFERED THE MERCHANT\'S CONSENT CONTROL. The controller\'s own reason '
            . 'is the one that settles which chrome this belongs in: "an operator who could '
            . 'consent would be self-authorising, which is the state this requirement exists to '
            . 'end". A control in the operator chrome is the wrong half of the product.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The gate is the screen's own predicate, and enforcement is untouched
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_entry_point_is_gated_on_the_screens_own_predicate_and_reads_the_web_guard(): void
    {
        $source = $this->sourceWithoutComments(
            'resources/views/components/ss/support-access-link.blade.php'
        );

        $this->assertStringContainsString(
            'SupportAccessConsent::permits',
            $source,
            'THE ENTRY POINT HAS ITS OWN GATE. A second predicate drifts from the handler\'s: the '
            . 'whole point of keying it on `permits()` is that a change to who may consent moves '
            . 'the link in the same commit.'
        );

        $this->assertStringContainsString(
            "Auth::guard('web')",
            $source,
            'THE COMPONENT READS THE DEFAULT GUARD. `CustomAuth` logs a token\'s owner into '
            . 'whichever guard matches its tokenable class, so `auth()->user()` can be a `Customer` '
            . 'or a `DeliveryBoy`. `permits()` refuses a non-User, but reading the right guard is '
            . 'what makes the refusal about the right person rather than about a null.'
        );

        $this->assertStringNotContainsString(
            'support_access.enforce',
            $source,
            'THE ENTRY POINT READS THE ENFORCEMENT FLAG. `J30`\'s enforcement question is the '
            . 'owner\'s and still open on its remaining values; a navigation control that behaved '
            . 'differently depending on it would be pre-empting the answer.'
        );
    }

    /**
     * THE CONTROL DECLARES NO COLOUR, WHICH IS WHAT MAKES THE EXISTING CONTRAST MEASUREMENT APPLY
     * TO IT.
     *
     * STATED AS AN ASSERTION RATHER THAN AS A CLAIM, because the real instrument could not be run
     * here and saying so is better than a run I cannot trust: the compositing text-node harness
     * (`tests/Support/bin/measure-lynomia-merchant-live.cjs`) needs `database/p2dev.sqlite`, a
     * server on :8899 and Playwright's Chromium, and in this container neither the dev database nor
     * `node_modules/playwright` exists and only ~650 MB of RAM was free -- the condition the
     * integrator warned had already OOM-killed a whole MySQL roster. A browser launch there is the
     * instrument lying, not measuring.
     *
     * SO WHAT IS ASSERTED IS THE PROPERTY THAT CARRIES THE INHERITED RESULT: this control adds no
     * `style`, no colour literal, no custom property and no `!important`, and uses exactly the
     * classes of the two sibling controls two lines above it in the same header
     * (`li.dash-h-item` + `a.dash-head-link h-100`). `SUPPORT-004`'s row records that header
     * measured at **0 contrast findings** in all four combinations with `APP_DEBUG` off and
     * `.phpdebugbar` excluded by ancestor. A control that declares a colour of its own would be
     * outside that result; one that inherits the chrome's is inside it.
     *
     * `public/css/store-syria-ds.css` IS NOT TOUCHED, which the design system requires of a change
     * at this altitude and which the two prior slices of this family also managed.
     */
    public function test_the_entry_point_declares_no_colour_of_its_own(): void
    {
        $source = $this->sourceWithoutComments(
            'resources/views/components/ss/support-access-link.blade.php'
        );

        foreach (['style=', '!important', 'rgb(', 'background', '--ss-'] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $source,
                "the entry point now declares `{$needle}`, so it is OUTSIDE the header's measured "
                . 'contrast result and needs its own four-combination run -- which this container '
                . 'cannot perform (no dev database, no Playwright, ~650MB free).'
            );
        }

        $this->assertMatchesRegularExpression(
            '/class="dash-h-item"/',
            $source,
            'the control left the header\'s own item shape, so it no longer inherits the '
            . 'chrome\'s colours in either theme'
        );

        $this->assertMatchesRegularExpression(
            '/class="dash-head-link h-100"/',
            $source,
            'the control left the header\'s own link shape, which is what its two measured '
            . 'siblings use'
        );
    }

    public function test_the_entry_point_changes_no_enforcement_default(): void
    {
        $this->assertFalse(
            (bool) config('support_access.enforce'),
            'ENFORCEMENT HAS BEEN SWITCHED ON. Wiring the consent screen into the chrome is not a '
            . 'decision about whether support access is refused at the door. This case is here '
            . 'because the two changes are adjacent enough that one could ride in with the other.'
        );
    }
}
