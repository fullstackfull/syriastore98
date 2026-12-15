<?php

namespace Tests\Feature\Analytics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-001` — THE ANALYTICS CENTRE LINKS TO `/finance`.
 * =================================================================================================
 *
 * WHAT WAS WRONG. `ANA-001` asks for "a centre for sales, finance, products, customers and
 * marketing". The analytics centre already COMPUTES the finance half — its money tiles come from
 * `FinanceLedgerFigures`, the same class `/finance` uses, so the two cannot disagree about a number
 * — and it offered no way to get there: `resources/views/analytics/index.blade.php` rendered
 * anchors to `analytics.index` and `analytics.export` and to nothing else. A merchant reading
 * *Payments received* had to know the URL of the screen that explains it.
 *
 * THE GATE IS THE ROUTE'S OWN PREDICATE, AND THAT CHOICE IS THE WHOLE OF THE AUTHORIZATION
 * ARGUMENT. `/finance` carries `finance.permission:View Finance Dashboard`, which is
 * `Gate::allows('finance', …)` — operator FIRST (Laratrust has no super-admin bypass, so
 * `isAbleTo()` alone refuses the one principal who reads every store), then the named permission.
 * Three plausible alternatives are all wrong here and each is tested below:
 *
 *   - `@permission('View Finance Dashboard')` is `isAbleTo()` alone and would hide the link from
 *     the platform operator, who may open the screen.
 *   - `ReportAccess::permits()` — the predicate `_analytics_link.blade.php` uses for the opposite
 *     direction — admits the TENANT OWNER before consulting Laratrust. `/finance` does not. Using
 *     it here would offer a merchant owner a link to a 403.
 *   - no gate at all would do the same for every staff member.
 *
 * SO EVERY CASE HERE IS A PAIR: who is shown the link, and whether the link's own door really
 * admits them. A link test that never follows the link is how a screen comes to advertise a
 * refusal.
 *
 * ASSERT THE LANDED PATH, NEVER THE STATUS. Every analytics gate answers
 * `redirect()->route('dashboard')` and the dashboard is HTTP 200, so a 200 can be the refusal.
 *
 * NO `strip_tags()`. The merchant layout inlines scripts holding bare `<` comparisons, and
 * `strip_tags()` reads each as a tag opening: measured on `/finance`, 80,007 bytes became 18,679,
 * which silently inverts an ABSENCE assertion. The body is matched raw, with whitespace collapsed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORACLE IS SCOPED TO THE CENTRE, AND THE FIRST VERSION OF IT WAS NOT — MEASURED, NOT FEARED
 * -------------------------------------------------------------------------------------------------
 *
 * A plain `href="…/finance"` search over the whole page is already satisfied before this slice:
 * `CompanyMenuListener` adds a sidebar node `['name' => 'finance', 'route' => 'finance.index',
 * 'permission' => null]`, so the layout's chrome renders
 * `<a href="http://localhost/finance" class="dash-link">` for a principal whose sidebar shows it.
 * The first run of this file read that anchor and reported the tenant-owner case as ALREADY DONE
 * and the operator case as a failure — one page-wide search answering "does this string exist
 * anywhere", which is the mistake CLAUDE.md records a stylesheet census making.
 *
 * So the anchor this slice adds carries `ss-analytics-finance-link`, and every assertion below is
 * keyed on that marker AND on the href — the marker alone could be satisfied by a `<span>`, and
 * the href alone is satisfied by the chrome.
 *
 * THAT MEASUREMENT ALSO FOUND SOMETHING THIS SLICE DOES NOT FIX AND MUST NOT HIDE: the sidebar
 * node's `'permission' => null` means the chrome offers `/finance` to a tenant owner whom
 * `/finance` answers 403 — asserted below as the reason this screen's own link is withheld from
 * that principal. Gating the menu node changes who sees a product-wide navigation entry and is
 * reported rather than taken here.
 */
final class AnalyticsLinksToFinanceTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/analytics';

    private const FINANCE = '/finance';

    private const REPORTS = 'Manage Reports';

    private const FINANCE_PERMISSION = 'View Finance Dashboard';

    protected function setUp(): void
    {
        parent::setUp();

        // An APP_DEBUG query log was once nearly mis-filed as a disclosure in this repository, and
        // the debug bar also injects anchors of its own.
        config(['app.debug' => false]);
    }

    /** The rendered page with runs of whitespace collapsed, so markup spanning lines still matches. */
    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) $response->getContent());
    }

    /** The marker the analytics centre's own finance anchor carries, so the chrome's cannot pass for it. */
    private const MARKER = 'ss-analytics-finance-link';

    /**
     * Does the ANALYTICS CENTRE offer its own anchor to the finance screen?
     *
     * Both halves are required in one `<a …>`: the marker (so the sidebar's `dash-link` cannot
     * satisfy it) and `href="…/finance"` with the closing quote (so `/finance/withdrawals`, a
     * different screen behind a different permission, cannot satisfy a claim about this one).
     */
    private function linksToFinance($response): bool
    {
        return $this->anchorWithMarkerPointsAtFinance($this->body($response));
    }

    /** The one anchor carrying the marker, and whether its own href is the finance screen. */
    private function anchorWithMarkerPointsAtFinance(string $body): bool
    {
        if (! preg_match_all('#<a\b[^>]*>#', $body, $anchors)) {
            return false;
        }

        foreach ($anchors[0] as $anchor) {
            if (! str_contains($anchor, self::MARKER)) {
                continue;
            }

            if (preg_match('#href="[^"]*'.preg_quote(self::FINANCE, '#').'"#', $anchor)) {
                return true;
            }
        }

        return false;
    }

    /** The analytics screen really rendered for this principal — not a refusal we are reading. */
    private function assertTheScreenRendered($response, string $who): void
    {
        $this->assertFalse(
            $response->isRedirect(),
            $who.' was redirected away from the analytics screen, so nothing below measures the link'
        );
        $this->assertSame(200, $response->status(), $who.' did not reach the analytics screen');
        $this->assertStringContainsString(
            'ss-stat__value',
            $this->body($response),
            $who.' got a page with no figure tiles on it, so it is not the analytics screen'
        );
    }

    /**
     * THE PREMISE FOR EVERY NEGATIVE CASE BELOW. Without this, "no link" is satisfied by a page
     * that never rendered, by a refusal, and by a 404 — three facts the absence assertion cannot
     * tell apart from the one it is for.
     */
    public function test_premise_the_screen_renders_for_a_report_holder_who_holds_no_finance_permission(): void
    {
        [$merchant] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, self::REPORTS);

        $this->assertFalse(
            $staff->fresh()->isAbleTo(self::FINANCE_PERMISSION),
            'premise: this staff member must NOT hold the finance permission'
        );

        $this->assertTheScreenRendered(
            $this->actingAs($staff->fresh())->get(self::URI),
            'a report holder'
        );
    }

    /**
     * THE ORACLE REALLY SEPARATES THE CENTRE'S LINK FROM THE CHROME'S, and this is the case that
     * proves it rather than asserting it. A page-wide `href="…/finance"` search is TRUE for this
     * principal and the centre's own link is absent — the exact pair that made the first version
     * of this file report the wrong answer twice.
     *
     * It also records the finding: the sidebar node is `'permission' => null`, so the chrome
     * offers a screen that answers 403 to the principal it offers it to.
     */
    public function test_the_chrome_links_to_finance_for_a_principal_the_centre_withholds_it_from(): void
    {
        [$merchant] = $this->makeTenant();

        $response = $this->actingAs($merchant->fresh())->get(self::URI);
        $this->assertTheScreenRendered($response, 'the tenant owner');

        $this->assertMatchesRegularExpression(
            '#<a[^>]+href="[^"]*'.preg_quote(self::FINANCE, '#').'"#',
            $this->body($response),
            'premise: the layout chrome carries an ungated anchor to /finance, which is what the scoped oracle must ignore'
        );

        $this->assertFalse(
            $this->linksToFinance($response),
            'premise: the analytics centre\'s own marked anchor is NOT what the chrome renders'
        );

        $this->assertSame(
            403,
            $this->actingAs($merchant->fresh())->get(self::FINANCE)->status(),
            'premise: and the screen the chrome offers really refuses this principal'
        );
    }

    public function test_a_staff_member_granted_the_finance_permission_is_offered_the_link(): void
    {
        [$merchant] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, self::REPORTS);
        $this->grantPermission($staff, self::FINANCE_PERMISSION);

        $response = $this->actingAs($staff->fresh())->get(self::URI);

        $this->assertTheScreenRendered($response, 'a finance-permission holder');
        $this->assertTrue(
            $this->linksToFinance($response),
            'a merchant who may open /finance was given no way to reach it from the analytics centre'
        );
    }

    /**
     * THE LINK'S OWN DOOR ADMITS THE PERSON IT IS SHOWN TO. A link to a refusal is worse than no
     * link: the merchant blames themselves for the 403.
     */
    public function test_the_principal_who_is_shown_the_link_can_actually_open_finance(): void
    {
        [$merchant] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, self::REPORTS);
        $this->grantPermission($staff, self::FINANCE_PERMISSION);

        $shown = $this->actingAs($staff->fresh())->get(self::URI);
        $this->assertTrue($this->linksToFinance($shown), 'premise: the link is on the page');

        $arrived = $this->actingAs($staff->fresh())->get(self::FINANCE);

        $this->assertNotSame(403, $arrived->status(), 'the analytics centre links to a screen this principal is refused');
        $this->assertNotSame(404, $arrived->status(), 'the finance route does not exist, so the link points at nothing');
    }

    /**
     * AND THE CONVERSE, WHICH IS THE ONE A GATELESS ANCHOR WOULD FAIL. A report holder with no
     * finance permission is refused by `/finance`, so the centre must not offer it.
     */
    public function test_a_report_holder_without_the_finance_permission_is_not_offered_the_link(): void
    {
        [$merchant] = $this->makeTenant();
        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, self::REPORTS);

        $response = $this->actingAs($staff->fresh())->get(self::URI);

        $this->assertTheScreenRendered($response, 'a report holder with no finance permission');
        $this->assertFalse(
            $this->linksToFinance($response),
            'the analytics centre offered a finance link to somebody /finance refuses'
        );

        // The reason the link must be withheld, measured rather than assumed.
        $refused = $this->actingAs($staff->fresh())->get(self::FINANCE);
        $this->assertSame(403, $refused->status(), 'premise: /finance really refuses this principal');
    }

    /**
     * THE OWNER LIMB IS THE ONE `ReportAccess::permits()` WOULD HAVE GOT WRONG. A tenant owner
     * passes the analytics gate on `creatorId() === id` alone and is still refused by `/finance`,
     * whose gate has no owner limb. The link must follow the door, not the screen it sits on.
     */
    public function test_a_tenant_owner_who_holds_no_finance_permission_is_not_offered_the_link(): void
    {
        [$merchant] = $this->makeTenant();

        $this->assertFalse(
            $merchant->fresh()->isAbleTo(self::FINANCE_PERMISSION),
            'premise: the owner holds no finance permission row'
        );

        $response = $this->actingAs($merchant->fresh())->get(self::URI);

        $this->assertTheScreenRendered($response, 'the tenant owner');
        $this->assertFalse(
            $this->linksToFinance($response),
            'the owner limb of the ANALYTICS gate was used to offer a link to the FINANCE screen, which has no owner limb'
        );

        $refused = $this->actingAs($merchant->fresh())->get(self::FINANCE);
        $this->assertSame(403, $refused->status(), 'premise: /finance really refuses the tenant owner');
    }

    /**
     * OPERATOR-FIRST. Laratrust has no super-admin bypass, so a link gated on `isAbleTo()` alone
     * would hide `/finance` from the one principal the `finance` gate admits without any row.
     */
    public function test_the_platform_operator_is_offered_the_link_without_holding_any_permission_row(): void
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        $this->assertFalse(
            $operator->isAbleTo(self::FINANCE_PERMISSION),
            'premise: the operator holds no Laratrust row for the finance permission'
        );

        $response = $this->actingAs($operator)->get(self::URI);

        $this->assertTheScreenRendered($response, 'the platform operator');
        $this->assertTrue(
            $this->linksToFinance($response),
            'the platform operator, who may open /finance, was offered no link to it'
        );

        $arrived = $this->actingAs($operator)->get(self::FINANCE);
        $this->assertNotSame(403, $arrived->status(), 'premise: the operator really may open /finance');
    }

    /** Every user-visible string on the link has a key in BOTH languages. */
    public function test_the_links_words_exist_in_arabic(): void
    {
        $english = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([
            'Open the finance screen',
            'The money tiles above are the same figures as the finance screen. Open it for wallet movements, withdrawals and the full ledger.',
        ] as $key) {
            $this->assertArrayHasKey($key, $english, "the English file has no key for: {$key}");
            $this->assertArrayHasKey($key, $arabic, "an Arabic merchant would be shown English for: {$key}");
            $this->assertNotSame('', trim((string) $arabic[$key]), "the Arabic key is empty for: {$key}");
            $this->assertNotSame($english[$key], $arabic[$key], "the Arabic key is the English string for: {$key}");
        }
    }
}
