<?php

namespace App\Support\Docs;

/**
 * P03-MP-01's SIBLING IN 03-D: WHOSE JOB AN ARTICLE IS ABOUT.  `GAP-105` / `P03-D-02`.
 * =================================================================================================
 *
 * THE OBLIGATION, verbatim from the plan's Phase 03 workstream `03-D`: a documentation centre
 * "with categories, role-based how-tos, onboarding, troubleshooting and merchant/employee
 * workflows". Five content types. The traceability row measured four of them present and two
 * absent: "THERE IS NO TROUBLESHOOTING CATEGORY OR ARTICLE, and there are no role-separated tracks
 * — every article is written for the merchant/owner voice."
 *
 * The troubleshooting half is content (`resources/docs/{en,ar}/06-troubleshooting/`). This class is
 * the other half: the structure that makes a how-to *role-based* rather than merely written in a
 * role's voice. A reader opening the centre can see, in the listing and on the page, whether an
 * article is for the person who owns the shop or for the person who packs its orders — and the
 * corpus can be audited for whether both are covered.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE ROLES ARE THE PRODUCT'S OWN, NOT INVENTED CATEGORIES.
 *
 *   `owner`    — the merchant who holds the shop. `users.type = 'admin'` is the root of a tenant
 *                (`User::creatorId()`), and plan limits, billing, theme publication and staff
 *                creation are all reachable only from there.
 *   `staff`    — a user the owner created and gave a role to. Laratrust permissions decide what
 *                they can reach, so an article about a screen they may not have is actively
 *                misleading; `05-your-account/01-staff-and-what-they-can-do` is the existing
 *                article about that boundary.
 *   `everyone` — the default, and the state of all 32 articles that predate this field.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS IS A LABEL AND NOT A GATE, WHICH IS WHY ITS DEFAULTS LEAN THE OPPOSITE WAY TO
 * `DocumentationStatus`'s.
 *
 * `DocumentationStatus::WHEN_UNRECOGNISED` is `draft` — an unintelligible publication state must
 * withhold the page, because the expensive mistake is publishing something unapproved. Here the
 * expensive mistake is the reverse: audience decides only what BADGE is drawn, and an
 * unintelligible value that HID an article would remove working help from a reader over a typo in
 * a field that was never about access. So both defaults are `everyone`: an undeclared audience and
 * an unreadable one are both "no badge, visible to all", and nothing in the application filters a
 * read by audience.
 *
 * Leniency at runtime is paired with strictness in CI, exactly as the status field is:
 * `DocumentationAudienceTest` requires every shipped file that declares the key to declare a
 * RECOGNISED value, requires the two locales of one article to agree, and requires the
 * troubleshooting category to cover more than one role — so a "role-separated" corpus cannot decay
 * into one voice again without a red gate.
 */
final class DocumentationAudience
{
    /** The merchant who owns the shop. */
    public const OWNER = 'owner';

    /** A user the owner created and gave a role to. */
    public const STAFF = 'staff';

    /** Written for anybody who reads the centre. The default. */
    public const EVERYONE = 'everyone';

    /** @var list<string> */
    public const ALL = [self::OWNER, self::STAFF, self::EVERYONE];

    /** A file with no `audience` key predates this field, and is for everybody. */
    public const WHEN_UNDECLARED = self::EVERYONE;

    /**
     * A value nobody can read is ALSO for everybody — see the class docblock. A label cannot be
     * allowed to hide a page.
     */
    public const WHEN_UNRECOGNISED = self::EVERYONE;

    /**
     * The audience of a parsed front-matter block.
     *
     * @param array<string,string> $meta
     */
    public static function of(array $meta): string
    {
        if (! array_key_exists('audience', $meta)) {
            return self::WHEN_UNDECLARED;
        }

        $value = strtolower(trim((string) $meta['audience']));

        return in_array($value, self::ALL, true) ? $value : self::WHEN_UNRECOGNISED;
    }

    /** True when this audience is worth drawing a badge for. `everyone` is the absence of one. */
    public static function isNamed(string $audience): bool
    {
        return $audience === self::OWNER || $audience === self::STAFF;
    }

    /**
     * The badge text, as a translation KEY that exists in both `en.json` and `ar.json`.
     *
     * Returned as a key rather than a translated string so that the caller translates at render
     * time in the reader's locale: `DocumentationLibrary` is cached (`Cache::remember`, up to an
     * hour) and a string translated inside it would be served to the next reader in the PREVIOUS
     * reader's language. That exact hazard is recorded in `DocumentationLibrary`'s own header for
     * the `status` field.
     */
    public static function labelKeyFor(string $audience): ?string
    {
        return match ($audience) {
            self::OWNER => 'For the shop owner',
            self::STAFF => 'For staff',
            default => null,
        };
    }
}
