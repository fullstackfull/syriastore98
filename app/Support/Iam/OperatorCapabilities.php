<?php

namespace App\Support\Iam;

/**
 * `IAM-001` — THE OPERATOR CAPABILITY VOCABULARY. A first-party namespace no tenant can reach.
 *
 * Recovered decision text (plan section **06-G**, the IAM table, row 1):
 * *«صلاحيات دقيقة لموظفي Super Admin.»* — fine-grained permissions for Super Admin **staff**.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THESE NAMES AND NOT `permissions` ROWS
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §3 measured the blocker and `routes/web.php`
 * states it beside the `platform/*` block: a merchant creates their own roles through the product,
 * so a `permissions` name is substantially self-assignable, and `permissions_as_gates => false`
 * means `isAbleTo()` refuses the platform operator anyway. A permission name is wrong in both
 * directions at once. These names live only here, only in `operator_capability_grants`, and are
 * written only by `OperatorDelegations`, which refuses any writer that is not a FULL operator.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHERE THE SET COMES FROM — MEASURED, NOT INVENTED
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * §3 of the family document names "which subsets exist" as a policy question the plan does not
 * state. Inventing an org chart would be inventing product (the refusal `SUPPORT-005` records for
 * its support-lead role). So the subsets are **derived from the operator surface the repository
 * already has**: `PlatformOperatorOnlyPrincipalTest::GROUP_SIZES` partitions that surface into
 * groups for an unrelated reason, `SuperAdminMenuListener` groups the same screens into navigation
 * children, and a capability here is one coherent group of those screens. So the vocabulary is a
 * reading of what the platform *does*, and an owner who wants a different grouping is changing a
 * list rather than commissioning a mechanism.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `PLATFORM_STAFF` IS NOT GRANTABLE, AND THAT ONE RULE IS WHAT STOPS DELEGATION ESCALATING
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A scoped operator who could manage operator staff could grant themselves every other capability
 * in one request, which would make the whole family decorative. So `GRANTABLE` excludes it and
 * `OperatorDelegations::delegate()` refuses it by name: **only a FULL operator manages staff**.
 * This is `config/superadminaccess.php`'s argument one layer up — that config holds the 13 names a
 * merchant may not grant themselves, filtered by `RolePolicy::isGrantableBy()`; this holds the one
 * capability an operator staff member may not hold.
 *
 * Asserted in both directions by `Tests\Unit\Iam\OperatorCapabilityVocabularyTest`: the constant is
 * absent from `GRANTABLE`, and the writer refuses it.
 */
final class OperatorCapabilities
{
    /** Platform-wide analytics and the machine's own resource reporting. Reads only. */
    public const PLATFORM_ANALYTICS = 'platform.analytics';

    /** What merchants pay Store Syria, and the merchant wallet doors that move it. */
    public const PLATFORM_REVENUE = 'platform.revenue';

    /** Store 360 and the merchant-account doors: one tenant's own data, through the operator. */
    public const PLATFORM_STORES = 'platform.stores';

    /** SaaS billing: plans, plan coupons, plan orders, bank transfers, refunds. */
    public const PLATFORM_BILLING = 'platform.billing';

    /** The KYC queue and its decisions — identity documents, which are personal data. */
    public const PLATFORM_VERIFICATION = 'platform.verification';

    /** The support-access desk: asking to reach a merchant, approving, declining, revoking. */
    public const PLATFORM_SUPPORT_ACCESS = 'platform.support_access';

    /** The two-person approval queue (`IAM-003`): approving or rejecting another operator's ask. */
    public const PLATFORM_APPROVALS = 'platform.approvals';

    /** Operations: the health screen, the incident log, and maintenance announcements. */
    public const PLATFORM_OPERATIONS = 'platform.operations';

    /** Feature control: which features reach which stores. */
    public const PLATFORM_FEATURE_CONTROL = 'platform.feature_control';

    /** The platform's own published content: site content, release notes, documentation review. */
    public const PLATFORM_CONTENT = 'platform.content';

    /** External integrations: the Lynomia links and the Zid diagnostics. */
    public const PLATFORM_INTEGRATIONS = 'platform.integrations';

    /** Platform configuration: settings, geography, languages, email templates, modules. */
    public const PLATFORM_CONFIGURATION = 'platform.configuration';

    /**
     * MANAGING OPERATOR STAFF — deliberately NOT in `GRANTABLE`. See the header: a scoped operator
     * who held this could widen their own set, so only a FULL operator (no delegation row) passes
     * the gate on these screens.
     */
    public const PLATFORM_STAFF = 'platform.staff';

    /**
     * Every capability name, including the non-grantable one. Ordered as the operator's own
     * navigation group orders the screens, so the delegation form reads like the sidebar.
     *
     * @var list<string>
     */
    public const ALL = [
        self::PLATFORM_STORES,
        self::PLATFORM_VERIFICATION,
        self::PLATFORM_APPROVALS,
        self::PLATFORM_SUPPORT_ACCESS,
        self::PLATFORM_REVENUE,
        self::PLATFORM_BILLING,
        self::PLATFORM_ANALYTICS,
        self::PLATFORM_OPERATIONS,
        self::PLATFORM_FEATURE_CONTROL,
        self::PLATFORM_CONTENT,
        self::PLATFORM_INTEGRATIONS,
        self::PLATFORM_CONFIGURATION,
        self::PLATFORM_STAFF,
    ];

    /**
     * What a FULL operator may delegate. `ALL` less `PLATFORM_STAFF`.
     *
     * @var list<string>
     */
    public const GRANTABLE = [
        self::PLATFORM_STORES,
        self::PLATFORM_VERIFICATION,
        self::PLATFORM_APPROVALS,
        self::PLATFORM_SUPPORT_ACCESS,
        self::PLATFORM_REVENUE,
        self::PLATFORM_BILLING,
        self::PLATFORM_ANALYTICS,
        self::PLATFORM_OPERATIONS,
        self::PLATFORM_FEATURE_CONTROL,
        self::PLATFORM_CONTENT,
        self::PLATFORM_INTEGRATIONS,
        self::PLATFORM_CONFIGURATION,
    ];

    /**
     * ROLE TEMPLATES — a named bundle an operator picks instead of ticking twelve boxes.
     *
     * A convenience over `GRANTABLE` and nothing more: the form pre-ticks the bundle and the
     * operator may change any box before saving, so a template is never stored and no capability
     * decision hides inside one. Every member of every template is asserted to be in `GRANTABLE`,
     * which is what stops a template smuggling `PLATFORM_STAFF` past the writer.
     *
     * The four are the roles the operator surface itself implies — a desk that answers merchants,
     * a desk that answers money, a desk that publishes, and a desk that keeps the platform up.
     *
     * @var array<string, list<string>>
     */
    public const TEMPLATES = [
        /* WRITTEN IN `GRANTABLE` ORDER, which `OperatorCapabilityVocabularyTest` asserts of
           every template. This one was not, and the test caught it: `sanitise()` re-orders its
           answer so identical sets store identical JSON, so a template written in a different
           order pre-ticks the form in one sequence and stores another — and the audit trail,
           which reports a change by comparing the stored sets, would read that as a change. */
        'support_agent' => [
            self::PLATFORM_STORES,
            self::PLATFORM_VERIFICATION,
            self::PLATFORM_SUPPORT_ACCESS,
        ],
        'finance_reviewer' => [
            self::PLATFORM_REVENUE,
            self::PLATFORM_BILLING,
            self::PLATFORM_ANALYTICS,
        ],
        'content_editor' => [
            self::PLATFORM_CONTENT,
        ],
        'platform_engineer' => [
            self::PLATFORM_OPERATIONS,
            self::PLATFORM_FEATURE_CONTROL,
            self::PLATFORM_INTEGRATIONS,
            self::PLATFORM_CONFIGURATION,
        ],
    ];

    /** @return bool whether the name is one this vocabulary spells */
    public static function exists(string $capability): bool
    {
        return in_array($capability, self::ALL, true);
    }

    /** @return bool whether a FULL operator may hand this capability to a staff member */
    public static function isGrantable(string $capability): bool
    {
        return in_array($capability, self::GRANTABLE, true);
    }

    /**
     * Keep only the names that are real AND grantable, de-duplicated, in `GRANTABLE`'s own order.
     *
     * Ordering the ANSWER rather than the input is deliberate: two delegations holding the same
     * capabilities then store byte-identical JSON, so "did this change anything" is decidable by
     * comparing the stored value, and an audit row's before/after is not noise from a reordered
     * form post.
     *
     * @param  iterable<mixed>  $names
     * @return list<string>
     */
    public static function sanitise(iterable $names): array
    {
        $wanted = [];

        foreach ($names as $name) {
            if (is_string($name)) {
                $wanted[$name] = true;
            }
        }

        $kept = [];

        foreach (self::GRANTABLE as $capability) {
            if (isset($wanted[$capability])) {
                $kept[] = $capability;
            }
        }

        return $kept;
    }

    /**
     * The translation key for a capability's label. A machine name commits the product to no
     * wording — the same argument `config/kyc.php`'s document kinds make for `kyc.kind.<name>`.
     */
    public static function labelKey(string $capability): string
    {
        return 'iam.capability.'.$capability;
    }

    /** The translation key for the one-line explanation of what a capability opens. */
    public static function descriptionKey(string $capability): string
    {
        return 'iam.capability_description.'.$capability;
    }

    /** The translation key for a role template's name. */
    public static function templateLabelKey(string $template): string
    {
        return 'iam.template.'.$template;
    }
}
