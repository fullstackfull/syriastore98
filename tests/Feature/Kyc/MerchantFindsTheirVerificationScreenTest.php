<?php

namespace Tests\Feature\Kyc;

use App\Models\Store;
use App\Models\User;
use App\Services\Kyc\KycAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `KYC-001` / `KYC-002` / `GAP-379` — A MERCHANT CAN NOW FIND THEIR OWN VERIFICATION SCREEN.
 * =================================================================================================
 *
 * WHAT WAS WRONG, AND WHY IT WAS LEFT WRONG ON PURPOSE UNTIL NOW. `GET verification` (`kyc.index`)
 * was named by exactly two files — `kyc/queue.blade.php` and `kyc/access-log.blade.php` — **both
 * inside the KYC feature**, which is the self-contained shape `DeliveredScreenReachabilityTest`
 * reports and which its own comment calls *"the KYC shape"*. `NAV-004` paid the OPERATOR half of
 * that debt (`kyc.queue` is in the sidebar and the dashboard panel); the MERCHANT half was recorded
 * as `GAP-379` with the disposition *"DO NOT ADD A MERCHANT NAV ENTRY YET"*, for one stated reason:
 *
 *     `config('kyc.document_kinds')` ships EMPTY, so every upload is refused, and
 *     `Manage Store Verification` is not seeded, so staff fail closed. An entry gated on that
 *     permission is invisible to everyone; an ungated one advertises a feature nobody can use.
 *     **Both halves resolve the moment `J31` is answered.**
 *
 * **`J31` WAS ANSWERED ON 2026-11-30 AND THE REASON LAPSED WITH IT.** The owner ruled *"Store Syria
 * cells only, for now"*, and `config/kyc.php` carries nine document kinds across the two
 * `store_syria` cells — so a merchant can really upload and really submit. The four other cells
 * stay `[]`, which is the other half of the same answer and is asserted by
 * `KycDocumentKindsDecisionTest` in both directions; this file does not restate it.
 *
 * The register row, `DeliveredScreenReachabilityTest`'s comment and `MakesKycFixtures` all still
 * rested on the emptiness three days after it stopped being true. The controller's own docblock had
 * already been corrected — *"(Read 'ships EMPTY' until 2026-12-06; the config was filled a week
 * earlier.)"* — which is why the first case here is a PREMISE on the config: **a reason that has
 * lapsed reads exactly like a reason that holds**, and the only defence is to assert the fact the
 * reason rested on rather than the sentence.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ENTRY POINT IS GATED, AND THE GATE IS THE HANDLER'S OWN PAIR OF CALLS
 * -------------------------------------------------------------------------------------------------
 *
 * `KycVerificationController::index()` resolves `KycAccess::ownStore()` **from the principal** and
 * then asks `KycAccess::permitsOwnDocuments()`, refusing **403** when either says no.
 * `x-ss.verification-link` asks the same two calls in the same order. The two directions are both
 * asserted here, because a conditional link whose condition is wrong fails silently in whichever
 * direction nobody checks — and this gate has THREE outcomes rather than two, which is what makes
 * it worth driving:
 *
 *   - the tenant root is admitted by OWNERSHIP (`stores.created_by`), holding no permission at all,
 *     so a link gated on the permission name would be invisible to the one person the screen is for;
 *   - a staff member is admitted ONLY with `Manage Store Verification`, which is deliberately not
 *     seeded, so a link gated on "is signed in" would be offered to somebody the handler refuses;
 *   - the platform operator is refused, because `ownStore()` answers null for a platform principal
 *     by design — their screen is `kyc.queue`, and the case below asserts they are still offered it.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE ASSERTION IS MADE ON THE DASHBOARD, AND ON THE LANDED MARKUP RATHER THAN A STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * Rendering `kyc.index` and finding a link to itself would prove nothing — that is precisely the
 * self-contained shape the census calls "the KYC shape". The link has to be visible from a screen
 * that is NOT part of this feature, so these cases drive `/dashboard`.
 *
 * And with `add_on_managers` empty every module gate answers `redirect()->route('dashboard')` —
 * **HTTP 200 on the dashboard** — so a 200 here could be a photograph of a redirect rather than of
 * the screen asked for. Every case asserts the header's own markup rendered before it reads
 * anything into the presence or absence of the control.
 *
 * **THE HREF IS MATCHED WITH ITS LEFT BOUNDARY**, never as a suffix: `/platform/verification` (the
 * operator's queue) and `/domain-verification` (a different merchant screen entirely) both end in
 * the merchant path's characters, and the sibling `SupportAccessConsentEntryPointTest` records a
 * case that reddened for exactly that reason when a second screen arrived with a longer path.
 */
class MerchantFindsTheirVerificationScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use MakesKycFixtures;

    private const COMPONENT = 'resources/views/components/ss/verification-link.blade.php';

    /**
     * A type-`admin` tenant root with a store, verified and active so the `verified` middleware on
     * the dashboard group admits them. `MakesKycFixtures::kycMerchantWithStore()` is deliberately
     * NOT reused: it builds rows with no `email_verified_at`, which is correct for the unit suites
     * that never make a request and wrong for every case here.
     *
     * @return array{0: User, 1: Store}
     */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'KYC Entry Merchant ' . bin2hex(random_bytes(4)),
            'email' => 'kyc-entry-merchant-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'KYC Entry Store ' . bin2hex(random_bytes(3)),
            'email' => 'kyc-entry-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'kyc-entry-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function operator(): User
    {
        return $this->makePlatformAdmin([
            'name' => 'KYC Entry Operator ' . bin2hex(random_bytes(4)),
            'email' => 'kyc-entry-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    /** Staff inside the merchant's tenant, verified and pointed at their store. */
    private function staffOf(User $merchant, Store $store): User
    {
        $staff = $this->makeStaff($merchant, [
            'name' => 'KYC Entry Staff ' . bin2hex(random_bytes(4)),
            'email' => 'kyc-entry-staff-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $staff->current_store = $store->id;
        $staff->save();

        return $staff->fresh();
    }

    private function dashboardHtml(User $principal): string
    {
        $html = $this->actingAs($principal)->get('/dashboard')->getContent();

        // PREMISE: the shared header really rendered. Without this a missing link and a missing
        // page are the same observation.
        $this->assertStringContainsString(
            'dash-h-item',
            $html,
            'PREMISE FAILED: the shared header did not render on /dashboard, so this case cannot '
            . 'say anything about whether the control is in it. Fix the premise first.'
        );

        return $html;
    }

    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    // ---------------------------------------------------------------------------------------------
    // the premise that releases GAP-379
    // ---------------------------------------------------------------------------------------------

    /**
     * THE REASON THIS SCREEN HAD NO ENTRY POINT NO LONGER HOLDS, AND THAT IS A FACT ABOUT THE CONFIG.
     *
     * `GAP-379` parked the merchant entry point because an empty `document_kinds` cell refuses every
     * upload, so a link would advertise a feature nobody could use. If a later change empties the
     * `store_syria` cells again, that reason comes BACK and this whole slice should be reconsidered
     * — so the condition is asserted here rather than believed from a sentence.
     */
    public function test_premise_the_owner_answer_filled_the_store_syria_document_kinds(): void
    {
        foreach (['individual', 'company'] as $subjectType) {
            $kinds = config("kyc.document_kinds.{$subjectType}.store_syria");

            $this->assertIsArray($kinds);
            $this->assertNotEmpty(
                $kinds,
                "PREMISE FAILED: config('kyc.document_kinds.{$subjectType}.store_syria') is empty, "
                . 'so every upload for that subject type is refused and a merchant offered this '
                . 'screen can do nothing on it. That is the state GAP-379 was parked in, and it was '
                . "released by J31's answer of 2026-11-30. If the cell has been emptied again, the "
                . 'entry point in resources/views/partision/header.blade.php should be reconsidered '
                . 'rather than this assertion relaxed.'
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the merchant is offered it
    // ---------------------------------------------------------------------------------------------

    /**
     * THE TENANT ROOT WHOSE PAPERS THEY ARE CAN REACH THE SCREEN FROM THE CHROME, IN BOTH DIRECTIONS.
     */
    #[DataProvider('locales')]
    public function test_the_tenant_root_is_offered_their_verification_screen(string $locale): void
    {
        [$merchant] = $this->merchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $html = $this->dashboardHtml($merchant->fresh());

        $this->assertMatchesRegularExpression(
            '#href="(?:https?://[^"/]+)?/verification"#',
            $html,
            'The merchant whose identity documents KYC-001 is about cannot reach their own '
            . 'verification screen from the panel chrome. That is the defect '
            . 'DeliveredScreenReachabilityTest reported as "the KYC shape".'
        );

        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression(
                '/<html[^>]*dir="rtl"/',
                $html,
                'An Arabic merchant must get an RTL document, so the control mirrors with the header.'
            );
        } else {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html);
        }
    }

    /**
     * THE CONTROL CARRIES A TRANSLATED ACCESSIBLE NAME. An icon-only control with an English name on
     * a bilingual admin names itself in one language for every merchant, and a missing `__()` key
     * renders English with no error and no log line.
     */
    public function test_the_control_is_named_in_arabic_for_an_arabic_merchant(): void
    {
        [$merchant] = $this->merchantWithStore();
        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->dashboardHtml($merchant->fresh());

        $english = __('Verification', [], 'en');
        $arabic = __('Verification', [], 'ar');

        $this->assertNotSame(
            $english,
            $arabic,
            'PREMISE FAILED: `Verification` is not actually translated, so this case could pass '
            . 'with an untranslated control.'
        );

        $label = __('Verification documents for your store', [], 'ar');

        $this->assertNotSame(
            'Verification documents for your store',
            $label,
            'PREMISE FAILED: the accessible name has no Arabic entry, so an Arabic merchant hears '
            . 'the English sentence. TranslationFileIntegrityTest fails on a one-sided key; this '
            . 'asserts the value is actually Arabic rather than merely present.'
        );

        $this->assertMatchesRegularExpression(
            '#<a[^>]*href="(?:https?://[^"/]+)?/verification"[^>]*>#',
            $html,
            'The control must be a real anchor to the merchant\'s own verification screen.'
        );
        $this->assertStringContainsString(
            $label,
            $html,
            'The control must name itself in the reader\'s language.'
        );
    }

    /**
     * AND THE SCREEN IT OFFERS REALLY OPENS. The link and the gate agreeing is not the same as the
     * screen rendering; this is the end of the journey the entry point starts.
     */
    public function test_the_screen_the_control_offers_really_opens_for_the_merchant(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $this->assertSame(
            $store->id,
            KycAccess::ownStore($merchant->fresh()),
            'PREMISE: the store this merchant owns is the one the handler resolves from them.'
        );

        $this->actingAs($merchant->fresh())->get('/verification')->assertStatus(200);
    }

    // ---------------------------------------------------------------------------------------------
    // and it is not offered to anybody the handler refuses
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PLATFORM OPERATOR IS NEITHER OFFERED NOR ADMITTED — and is still offered their OWN queue.
     *
     * Keyed on the refusal's REASON (403, the handler's own) rather than on a bare non-200: a 302
     * from a missing row and a 302 from a gate are the same status and opposite facts.
     */
    public function test_the_platform_operator_is_neither_offered_nor_admitted(): void
    {
        $operator = $this->operator();

        $this->assertNull(
            KycAccess::ownStore($operator),
            'PREMISE FAILED: ownStore() resolved a store for a platform principal, so this case is '
            . 'not testing a refused principal at all.'
        );

        $html = $this->dashboardHtml($operator);

        $this->assertDoesNotMatchRegularExpression(
            '#href="(?:https?://[^"/]+)?/verification"#',
            $html,
            'The operator is refused 403 by KycVerificationController::index(), so offering them '
            . 'the merchant control advertises a screen that will refuse them.'
        );

        /*
         * THE CONTROL THAT KEEPS THE NARROWING HONEST: the operator IS offered their own review
         * queue. Without this, an assertion that narrow could hide the regression of nobody being
         * offered either screen — which is the state NAV-004 was written to end.
         */
        $this->assertStringContainsString(
            '/platform/verification',
            $html,
            'The operator\'s own verification queue is not named on their dashboard. It is a work '
            . 'queue that waits for them, and NAV-004 put it in the sidebar for that reason.'
        );

        $this->actingAs($operator)->get('/verification')->assertStatus(403);
    }

    /**
     * A STAFF MEMBER WITHOUT THE PERMISSION IS NEITHER OFFERED NOR ADMITTED. `Manage Store
     * Verification` is deliberately not seeded, so this is the ordinary state of every employee.
     */
    public function test_staff_without_the_permission_are_neither_offered_nor_admitted(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $staff = $this->staffOf($merchant, $store);

        $this->assertFalse(
            KycAccess::permitsOwnDocuments($staff, $store->id),
            'PREMISE FAILED: the staff member already holds the permission, so this case is not '
            . 'testing a refused principal.'
        );

        $html = $this->dashboardHtml($staff);

        $this->assertDoesNotMatchRegularExpression(
            '#href="(?:https?://[^"/]+)?/verification"#',
            $html,
            'Identity papers fail closed for staff by design, so the control must not be offered to '
            . 'an employee the handler refuses.'
        );

        $this->actingAs($staff)->get('/verification')->assertStatus(403);
    }

    /**
     * A STAFF MEMBER **WITH** THE PERMISSION IS OFFERED IT AND ADMITTED.
     *
     * This is the case that makes the gate the handler's and not "the tenant root only": a link
     * condition keyed on `type === 'admin'` would pass every other case in this file and fail this
     * one, which is why it is here.
     */
    public function test_staff_with_the_permission_are_offered_it_and_admitted(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $staff = $this->staffOf($merchant, $store);

        $this->grantKycPermission($staff, KycAccess::PERMISSION, $store->id);
        $staff = $staff->fresh();

        $this->assertTrue(
            KycAccess::permitsOwnDocuments($staff, $store->id),
            'PREMISE FAILED: the grant did not take, so the positive half of this case would pass '
            . 'for the wrong reason.'
        );

        $html = $this->dashboardHtml($staff);

        $this->assertMatchesRegularExpression(
            '#href="(?:https?://[^"/]+)?/verification"#',
            $html,
            'A staff member the merchant has granted `' . KycAccess::PERMISSION . '` is admitted by '
            . 'the handler and must therefore be offered the control.'
        );

        $this->actingAs($staff)->get('/verification')->assertStatus(200);
    }

    /**
     * A MERCHANT WHO HAS DEMOTED THEIR OWN `type` IS NEITHER OFFERED NOR ADMITTED.
     *
     * CLAUDE.md records as measured that a merchant can demote themselves through the product
     * (`PUT /users/{self}` with a role they created), which drops `creatorId()` to 1 — and
     * `created_by = 1` is not a tenant. `UserPolicy::merchantTenantRoot()` answers null for them, so
     * `ownStore()` does too. The screen refuses them; so must the control.
     */
    public function test_a_demoted_merchant_is_neither_offered_nor_admitted(): void
    {
        [$merchant] = $this->merchantWithStore();

        $merchant->type = 'user';
        $merchant->save();
        $merchant = $merchant->fresh();

        $this->assertNull(
            KycAccess::ownStore($merchant),
            'PREMISE FAILED: a demoted merchant still resolves a store, so this case is not testing '
            . 'the principal it names.'
        );

        $html = $this->dashboardHtml($merchant);

        $this->assertDoesNotMatchRegularExpression(
            '#href="(?:https?://[^"/]+)?/verification"#',
            $html,
            'A principal rooted at the platform rather than at a tenant is refused 403 by the '
            . 'handler, so the control must not be offered to them.'
        );

        $this->actingAs($merchant)->get('/verification')->assertStatus(403);
    }

    // ---------------------------------------------------------------------------------------------
    // the census: the control asks the handler's rule and does not restate it
    // ---------------------------------------------------------------------------------------------

    /**
     * THE COMPONENT ASKS `KycAccess`, AND NOTHING ELSE.
     *
     * A second copy of an authorization rule is the hazard this project has met repeatedly: the
     * copy and the original drift, and the drift is invisible because both look reasonable. The
     * component's condition must therefore be the handler's own two calls — not `type == 'admin'`,
     * not `isAbleTo()` (which is ALWAYS false here: `permissions_as_gates => false`), and not a bare
     * `auth('web')->check()` (registration is open, so "signed in" is not a role).
     *
     * Comments are stripped first, because this file's own prose names every spelling it forbids and
     * CLAUDE.md records eight occasions on which a census was satisfied or broken by prose about the
     * thing it measures.
     */
    public function test_the_control_asks_the_handlers_own_predicate_and_restates_no_rule(): void
    {
        $path = base_path(self::COMPONENT);

        $this->assertFileExists($path, 'The entry point this whole file is about is missing.');

        $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

        foreach (['KycAccess::ownStore(', 'KycAccess::permitsOwnDocuments('] as $call) {
            $this->assertStringContainsString(
                $call,
                (string) $source,
                self::COMPONENT . ' no longer asks ' . $call . '. The link gate and the handler gate '
                . 'must be the same calls, or they drift apart and the link starts advertising a '
                . 'screen that refuses the reader (or hiding one that would admit them).'
            );
        }

        foreach ([
            "type == 'admin'" => 'a restated operator/merchant string comparison',
            'isAbleTo(' => 'a Laratrust check, which is ALWAYS false for the tenant root here',
            "guard('web')->check()" => '"is signed in", which is not a role: registration is open',
        ] as $spelling => $why) {
            $this->assertStringNotContainsString(
                $spelling,
                (string) $source,
                self::COMPONENT . ' contains ' . $spelling . ' — ' . $why . '. The condition must be '
                . 'the handler\'s own predicate and not a second expression of it.'
            );
        }
    }

    /**
     * AND THE HEADER REALLY INCLUDES IT. A component nothing renders is the same unreachable screen
     * one directory further in — which is the exact shape this slice closes.
     */
    public function test_the_shared_header_renders_the_control(): void
    {
        $header = base_path('resources/views/partision/header.blade.php');

        $this->assertFileExists($header);

        $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($header));

        $this->assertStringContainsString(
            '<x-ss.verification-link',
            (string) $source,
            'resources/views/partision/header.blade.php does not render x-ss.verification-link, so '
            . 'the component exists and nothing shows it.'
        );
    }
}
