<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\SupportAccessConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-004` / `J30` — THE CONSENT SCREEN NEEDS A WAY IN, AND THE WAY IN MUST BE GATED.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS. `tests/Feature/Ui/DeliveredScreenReachabilityTest` reported
 * `support-access.index` as a DELIVERED SCREEN THAT NO FILE IN THE APPLICATION NAMED: the handler,
 * the view, the consent mechanism and their tests were all written and all passing, and the only
 * way to open it was to type the uri. Measured on the integration base, so it is not another
 * workstream's in-flight state: the commit that introduced the route, `998fa4a71`, is an ancestor
 * of it.
 *
 * **THIS IS THE THIRD TIME THIS EXACT SHAPE HAS SHIPPED HERE**, which is why it is fixed with an
 * entry point rather than with an allowance:
 *
 *   - `merchant.announcements` (`SUPPORT-002`) — handler, view, feed service and tests all green,
 *     reachable only by typing the uri. Fixed with `x-ss.announcements-link` in the header.
 *   - "the KYC shape" — every screen of the feature named only from inside the feature itself.
 *   - this.
 *
 * `DeliveredScreenReachabilityTest`'s own standard is quoted in it: *"Backend code, an unreachable
 * screen, or a passing isolated test is not complete product delivery."*
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ENTRY POINT IS GATED, AND THE GATE IS NOT A SECOND COPY OF THE AUTHORIZATION
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessConsentController::index()` refuses with **403** anybody for whom
 * `SupportAccessConsent::permits()` is false — the platform operator, a staff member, a demoted
 * merchant. A link rendered for those principals would be a control that answers 403 when used,
 * which is a worse experience than no link and tells them a screen exists that is not theirs.
 *
 * So `x-ss.support-access-link` asks **the same predicate the handler asks**,
 * `SupportAccessConsent::permits()`, rather than restating the rule. That matters in both
 * directions: the link cannot drift away from the gate, and the link is NOT the security control —
 * the handler's `abort(403)` is, and it is unchanged. This test asserts both halves, because a
 * conditional link whose condition is wrong fails silently in whichever direction nobody checks.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE ASSERTION IS MADE ON THE DASHBOARD AND NOT ON THE CONSENT SCREEN
 * -------------------------------------------------------------------------------------------------
 *
 * Rendering the consent screen and finding a link to itself would prove nothing: that is precisely
 * the self-contained shape the census calls "the KYC shape". The link has to be visible from a
 * screen that is NOT part of this feature, so these cases drive `/dashboard`.
 *
 * AND THE LANDED PATH IS ASSERTED, NOT THE STATUS CODE. With `add_on_managers` empty every module
 * gate answers `redirect()->route('dashboard')` — **HTTP 200 on the dashboard** — so a 200 here
 * could be a photograph of a redirect rather than of the screen asked for. These cases assert the
 * header really rendered by looking for the header's own markup, not for a status.
 */
class SupportAccessConsentEntryPointTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store} a type-`admin` tenant root and a store they own */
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

    private function operator(): User
    {
        return $this->makePlatformAdmin([
            'name' => 'Entry Operator ' . bin2hex(random_bytes(4)),
            'email' => 'entry-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    /**
     * THE MERCHANT WHOSE CONSENT IT IS CAN REACH THE SCREEN FROM THE CHROME, IN BOTH DIRECTIONS.
     */
    #[DataProvider('locales')]
    public function test_the_tenant_root_is_offered_the_consent_screen_from_the_dashboard(string $locale): void
    {
        [$merchant] = $this->merchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get('/dashboard');

        $html = $response->getContent();

        // PREMISE: the shared header really rendered. Without this a missing link and a missing
        // page are the same observation.
        $this->assertStringContainsString('dash-h-item', $html,
            'PREMISE FAILED: the shared header did not render on /dashboard, so this case cannot '
            . 'say anything about whether the link is in it. Fix the premise before reading the '
            . 'assertion below.');

        /* ANCHORED TO THE MERCHANT SCREEN'S OWN PATH, like the two assertions below and above.
           A bare substring is also satisfied by `/platform/support-access`, the operator's
           support-access queue, which reads correctly today ONLY because a merchant never receives
           the operator menu -- a fact asserted in a different file. A positive assertion that
           leans on a fact asserted elsewhere is the shape that goes quietly wrong. */
        $this->assertMatchesRegularExpression(
            '#href="(?:https?://[^"/]+)?/support-access"#',
            $html,
            'The merchant whose consent SUPPORT-004 is about cannot reach the consent screen from '
            . 'the panel chrome. That is the defect DeliveredScreenReachabilityTest reported, and '
            . 'it has now shipped three times in this project.'
        );

        if ($locale === 'ar') {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="rtl"/', $html,
                'An Arabic merchant must get an RTL document, so the control mirrors with the header.');
        } else {
            $this->assertMatchesRegularExpression('/<html[^>]*dir="ltr"/', $html);
        }
    }

    /**
     * THE CONTROL CARRIES A TRANSLATED ACCESSIBLE NAME. An icon-only control with an English name
     * on a bilingual admin names itself in one language for every merchant.
     */
    public function test_the_control_is_named_in_arabic_for_an_arabic_merchant(): void
    {
        [$merchant] = $this->merchantWithStore();
        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->actingAs($merchant->fresh())->get('/dashboard')->getContent();

        $this->assertStringContainsString('/support-access', $html, 'PREMISE: the link must be present.');

        $english = __('Support access', [], 'en');
        $arabic = __('Support access', [], 'ar');

        $this->assertNotSame($english, $arabic,
            'PREMISE FAILED: `Support access` is not actually translated, so this case could pass '
            . 'with an untranslated control. Translate the key before trusting the assertion below.');

        // The anchor's own attributes, scoped to the control rather than to the whole page: another
        // feature elsewhere on the dashboard could carry the English word and satisfy a page-wide
        // search.
        /*
         * THE HREF IS MATCHED TO ITS OWN PATH AND NOT BY A SUFFIX, and that is a correction rather
         * than tidying: the old pattern ended in an any-characters run before the path, so it also
         * matched `/platform/support-access`, the
         * OPERATOR's support-access queue (`SUPPORT-004` (b) / `SUPPORT-005`, added 2026-12-01),
         * which is a different screen the operator may certainly open. A merchant is never offered
         * that one -- `SuperAdminMenuEvent` fires only for type `super admin` -- so this case was
         * passing for the right reason, but the operator case below was not, and a pair of
         * assertions where only one is precise is the shape that drifts.
         */
        $this->assertMatchesRegularExpression(
            '#<a[^>]*href="(?:https?://[^"/]+)?/support-access"[^>]*>#',
            $html,
            'The control must be a real anchor to the merchant\'s own consent screen.'
        );
        $this->assertStringContainsString($arabic, $html,
            'The control must name itself in the reader\'s language.');
    }

    /**
     * AND IT IS NOT OFFERED TO A PRINCIPAL THE HANDLER WOULD REFUSE — the half that makes this a
     * gated entry point rather than a hole. Asserted together with the refusal itself, keyed on the
     * REASON (403, the handler's own refusal) rather than on a bare non-200: a 302 from a missing
     * row and a 302 from a gate are the same status and opposite facts.
     */
    public function test_the_platform_operator_is_neither_offered_nor_admitted(): void
    {
        $operator = $this->operator();

        // The predicate the link asks, and the handler asks, says no.
        $this->assertFalse(SupportAccessConsent::permits($operator),
            'PREMISE FAILED: the operator is permitted by SupportAccessConsent::permits(), so this '
            . 'case is not testing a refused principal at all.');

        $html = $this->actingAs($operator)->get('/dashboard')->getContent();

        /*
         * KEYED ON THE MERCHANT SCREEN'S OWN PATH, NOT ON THE SUBSTRING `/support-access`.
         *
         * THIS ASSERTION WAS A BARE `assertStringNotContainsString('/support-access', ...)` AND IT
         * WENT OFF FOR THE WRONG REASON on 2026-12-01, when `SUPPORT-004` (b) / `SUPPORT-005`'s
         * OPERATOR-FACING queue arrived at `/platform/support-access` -- a different screen, which
         * the operator may certainly open and which their own sidebar is supposed to name. The
         * substring is a suffix of that path, so the case reddened on the delivery of a screen it
         * has no opinion about.
         *
         * The property this case was written for is narrower and is unchanged: *the operator is not
         * offered the MERCHANT's consent screen, because that screen refuses them 403.* So the
         * assertion names that path with its left boundary -- the start of the uri or the host --
         * which `/platform/support-access` cannot satisfy.
         */
        $this->assertDoesNotMatchRegularExpression(
            '#href="(?:https?://[^"/]+)?/support-access"#',
            $html,
            'The operator is refused 403 by SupportAccessConsentController::index(), so offering '
            . 'them the link advertises a screen that will refuse them.'
        );

        /*
         * AND THE CONTROL THAT KEEPS THE NARROWING HONEST: the operator IS offered their OWN
         * support-access queue. Without this, narrowing the assertion above could hide the
         * regression of nobody offering either screen -- and the previous bare-substring form could
         * not state this at all, because the two paths were indistinguishable to it.
         */
        $this->assertStringContainsString('/platform/support-access', $html,
            'The operator\'s own support-access queue is not named on their dashboard. It is a work '
            . 'queue that waits for them; a screen nothing links to is a screen only somebody who '
            . 'already knows the uri can reach.');

        // The refusal itself, so the link\'s absence is matched by the gate and not merely by the
        // chrome happening not to render it.
        $this->actingAs($operator)->get('/support-access')->assertStatus(403);
    }

    /**
     * THE SAME FOR A STAFF MEMBER — a `User` of the tenant who is not its root. This is the case a
     * link gate keyed on "is signed in" would get wrong, and registration is open, so "signed in"
     * is not a role (P1-SEC-73).
     */
    public function test_a_staff_member_is_neither_offered_nor_admitted(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $staff = $this->makeMerchant([
            'name' => 'Entry Staff ' . bin2hex(random_bytes(4)),
            'email' => 'entry-staff-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
        $staff->type = 'user';
        $staff->created_by = $merchant->id;
        $staff->current_store = $store->id;
        $staff->save();
        $staff = $staff->fresh();

        $this->assertFalse(SupportAccessConsent::permits($staff),
            'PREMISE FAILED: a non-root staff member is permitted, so this case is not testing a '
            . 'refused principal. SUPPORT-004 is the TENANT ROOT\'s consent.');

        $html = $this->actingAs($staff)->get('/dashboard')->getContent();

        $this->assertStringNotContainsString('/support-access', $html,
            'A staff member is refused 403 by the handler, so the chrome must not offer them the screen.');

        $this->actingAs($staff)->get('/support-access')->assertStatus(403);
    }

    /**
     * THE CENSUS ITSELF, run here so this file fails for the reason it was written for rather than
     * only as a side effect somewhere else. `DeliveredScreenReachabilityTest` is the gate that
     * found the defect; if it stops covering this screen, that is worth knowing here.
     */
    public function test_the_entry_point_is_outside_the_feature_so_the_census_is_satisfied(): void
    {
        $component = resource_path('views/components/ss/support-access-link.blade.php');

        $this->assertFileExists($component,
            'The entry point must be its own component outside the feature\'s own views — a link '
            . 'added inside support_access/ would be the self-contained shape the census calls '
            . '"the KYC shape".');

        $header = (string) file_get_contents(resource_path('views/partision/header.blade.php'));

        $this->assertStringContainsString('x-ss.support-access-link', $header,
            'The component must actually be rendered by the shared header. A component nobody '
            . 'includes is the same unreachable screen one file further out.');
    }
}
