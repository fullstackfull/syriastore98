<?php

namespace App\Support\Shipping;

use Illuminate\Support\Facades\Schema;

/**
 * `GAP-262` / `P04-P8-02` — WHAT KIND OF SHIPPING METHOD IS THIS? ASKED ONCE, AND NOT OF THE NAME.
 * =================================================================================================
 *
 * Every shipping handler in this codebase decides what to charge by comparing
 * `shipping_methods.method_name` — **free text the merchant types into their own form** — against
 * hardcoded ENGLISH string literals. `GAP-262` measured the consequence on one row, same `cost`,
 * same zone, same jurisdiction, with the NAME as the only variable:
 *
 *     method_name = 'Local pickup'        ->  shipping_final_price  "$25.00"
 *     method_name = 'استلام من المتجر'     ->  shipping_final_price  "$0.00"
 *
 * …the Arabic for the same thing. On a product whose premise is bilingual operation, naming your
 * own shipping method in your own language is the trigger, and the merchant absorbs the carrier's
 * cost on every such order.
 *
 * This class is the stable, non-display answer. A method's KIND is read from
 * {@see COLUMN} (`shipping_methods.method_type`) — a value the merchant never types and no
 * translation touches — and the display name becomes what a display name should be: free.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LEGACY MAPPING IS A *READ*, AND THAT IS THE WHOLE REASON IT EXISTS.
 *
 * No row is rewritten and no merchant's data is backfilled. A row with no `method_type` — i.e.
 * every row that exists today — is resolved through {@see LEGACY_NAMES}, a deterministic map over
 * the four names **the platform itself has ever written**: the keys of
 * `App\Models\ShippingZone::modules()`, which is the zone form's own option list, plus the
 * `'Delivery Syria'` literal `SettingController` seeds. So an existing row resolves to exactly the
 * arm it reaches today, and every price stays where it is.
 *
 * **THE LEGACY MAP DELIBERATELY CONTAINS NO TRANSLATED NAME, AND THAT IS NOT AN OVERSIGHT.**
 * Adding `'استلام من المتجر' => LOCAL_PICKUP` here would make an existing Arabic-named row start
 * charging its `cost` where it ships free today. That is a live, shopper-visible price change and
 * it is **owner decision I13** (`docs/development/OWNER-DECISION-PACKAGE.md`), unanswered. Guessing
 * a merchant's intent from the words they typed is the defect this class exists to remove, not a
 * smaller version of it — the kind is DECLARED, never inferred from language.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT {@see UNKNOWN} COSTS IS ALSO I13, AND IS NOT DECIDED HERE.
 *
 * This class answers *which kind*. It does not answer *what an unknown kind costs*. The two doors
 * that price shipping disagree about that today and the disagreement is pinned
 * (`ShippingAndTaxReconciliationTest::test_the_two_shipping_doors_disagree_about_an_unrecognised_method_name`):
 *
 *     POST {slug}/shipping-method       (web checkout)    UNKNOWN -> 0
 *     POST api/{slug}/delivery-charge   (storefront API)  UNKNOWN -> the method's own `cost`
 *
 * Both doors keep their own answer, byte for byte. A reader looking for the single switch that
 * I13 flips will find it in each door's default arm, named there — not in this file.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE, so the column's migration can be promoted without being a release gate.
 *
 * {@see available()} asks the LIVE schema, memoised. With the column absent
 * {@see identityForPostedValue()} and {@see identityFor()} each contribute nothing to a `create()`
 * — the pattern `App\Support\Commerce\CartProductSnapshot` established — so no writer can
 * reference a column that is not there, and every read falls to the legacy name map, which is
 * precisely today's behaviour. {@see of()} itself asks the schema NOTHING: an Eloquent model whose
 * table lacks the column simply answers null for it, so the hot path on every shipping quote costs
 * no query at all.
 *
 * -------------------------------------------------------------------------------------------------
 * COMPARISON RULES. THE LEGACY MAP IS **BYTE-EXACT**, AND LENIENCE THERE WOULD BE A PRICE CHANGE.
 *
 * The instinct is to `trim()` and case-fold the legacy name — the column is `varchar(255)` under
 * `utf8mb4_unicode_ci` (verified with `SHOW CREATE TABLE` on MariaDB 10.11, not read off the
 * migration), so the ENGINE folds case and accents while PHP does not, and
 * `OrderShippingMethod::methodForStore()`'s commission gate already folds for exactly that reason.
 *
 * **It is not done here, and a first draft of this class got it wrong.** The two pricing doors
 * compare with PHP's `==` on two strings, which is a BYTE comparison: no trim, no fold. So today a
 * method named `'Local Pickup'` or `' Local pickup'` reaches the default arm and ships FREE on the
 * web door. A folding map would route it to the pickup arm and it would start being CHARGED — a
 * live, shopper-visible price change, on rows nobody looked at, arriving as a side effect of a
 * refactor. The legacy map's whole job is to reproduce today's answer for rows that exist, and
 * today's answer is byte-exact, so the map is byte-exact. Pinned in both directions by
 * `Tests\Unit\Commerce\ShippingMethodKindTest::test_the_legacy_name_is_matched_byte_for_byte`.
 *
 * The DECLARED identity is trimmed and folded, and that is not the same decision: its values are
 * written by this application from a closed vocabulary, never by a merchant's keyboard, so folding
 * can only absorb a storage or import artefact and cannot reinterpret anybody's configuration.
 *
 * Two further rules:
 *
 *   * The attribute is read defensively. These handlers pass a `ShippingMethod`, a `stdClass`
 *     decoded from JSON, and an array, and `$obj->method_type` on a `stdClass` without the
 *     property is a PHP 8 warning rather than a null.
 *   * An explicit `method_type` that names no known kind is treated as {@see UNKNOWN}, not as a
 *     reason to consult the name. A stored identity that the application does not recognise is a
 *     fact about the row, and silently falling back to free text would reintroduce the defect for
 *     exactly the rows that tried to avoid it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT STILL READS THE NAME, STATED SO IT IS NOT MISTAKEN FOR DONE.
 *
 * This class is consulted by the two pricing doors (`CartController::get_shipping_method()`,
 * `Api\ApiController::delivery_charge()`), the merchant's method list
 * (`resources/views/shipping_method/action.blade.php`, which chooses the configuration form) and
 * `PaymentService`'s Delivery Syria dispatch, which accepts a declared identity **in addition to**
 * its own name test rather than instead of it.
 *
 * **ELEVEN SITES IN `app/` STILL COMPARE `method_name` TO A LITERAL (1 + 2 + 8 below), and they are
 * listed because a half-swept family is how this project's defects survive** (P4-F013(b),
 * F-SEC-09: the fix goes to the handler under review and the siblings are not looked at). Counted
 * with a tokenizer over
 * `app/`, comments stripped, so this figure is not satisfiable by the paragraph stating it — and
 * ASSERTED in both directions by
 * `Tests\Unit\Commerce\ShippingMethodKindTest::test_the_residual_name_comparison_census_is_accurate`,
 * because CLAUDE.md's standing rule is that a duplicated figure is only safe if something checks it:
 *
 *   * `PaymentService`'s Delivery Syria dispatch (1) — **handled**, additively: it accepts a
 *     declared identity as well as its own `trim()`-ed name test, so no row that dispatches today
 *     stops and a declared method is not priced as carriage with no parcel created.
 *   * The DRIVER COMMISSION gate (2): `OrderController::order_assign()` and
 *     `Api\DashboardController::assignOrder()`, both folding `=== 'local pickup'`. **Reported, not
 *     converted.** It decides a payment to a delivery boy, carries its own exact-minor-unit pins
 *     (`DeliveryCommissionMethodIsTheOrdersOwnTest`) and sits in files holding live `<file>:<line>`
 *     citations that an inserted line moves. Converting it is byte-neutral for every row that
 *     exists — their identity derives from the same names — but a driver-payment gate deserves its
 *     own slice and its own review.
 *   * `CartController::get_shipping_data()`'s eight `== "Free shipping"` checks (8), which decide
 *     which methods the shopper is OFFERED and whether the free-shipping condition applies.
 *     **Reported, not converted**, and the reason is a measurement rather than a preference: for the
 *     `free_shipping` kind this class introduces NO new reachable state. Declaring it changes
 *     neither the price (the default arm already answers 0) nor the listing, so nothing here is left
 *     incoherent by leaving them. They are the same defect class and a byte-neutral conversion —
 *     the literal is exactly this map's key — for whoever owns that handler, which is the subject of
 *     a separate open finding about zone resolution.
 */
final class ShippingMethodKind
{
    /** The stable identity column on `shipping_methods`. Named in several files; decided in one. */
    public const COLUMN = 'method_type';

    public const DELIVERY_SYRIA = 'delivery_syria';

    public const FLAT_RATE = 'flat_rate';

    public const FREE_SHIPPING = 'free_shipping';

    public const LOCAL_PICKUP = 'local_pickup';

    /** No declared kind and no recognised legacy name. What this COSTS is owner decision I13. */
    public const UNKNOWN = 'unknown';

    /**
     * The four names the PLATFORM has ever written, EXACTLY as it writes them, mapped to their kind.
     *
     * Byte-for-byte the keys of `ShippingZone::modules()` — the zone form's own option list — plus
     * the `'Delivery Syria'` literal `SettingController` seeds. **Not folded and not trimmed: see
     * the class docblock.** This map is the ONLY place a name decides anything, and it is consulted
     * only for a row that carries no `method_type`.
     */
    private const LEGACY_NAMES = [
        'Delivery Syria' => self::DELIVERY_SYRIA,
        'Flat Rate' => self::FLAT_RATE,
        'Free shipping' => self::FREE_SHIPPING,
        'Local pickup' => self::LOCAL_PICKUP,
    ];

    /** The canonical, untranslated display name of each kind — the string the option list offers. */
    private const CANONICAL_NAMES = [
        self::DELIVERY_SYRIA => 'Delivery Syria',
        self::FLAT_RATE => 'Flat Rate',
        self::FREE_SHIPPING => 'Free shipping',
        self::LOCAL_PICKUP => 'Local pickup',
    ];

    private static ?bool $available = null;

    /** Every kind this application understands. {@see UNKNOWN} is not one of them: it is the absence. */
    public static function declaredKinds(): array
    {
        return array_keys(self::CANONICAL_NAMES);
    }

    /**
     * Is the identity column there?
     *
     * Memoised per process: it is asked on every shipping quote. {@see forget()} exists for the one
     * caller that changes the answer mid-process — a test that drops the column to drive the
     * production-before-promotion shape.
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            self::$available = Schema::hasColumn('shipping_methods', self::COLUMN);
        }

        return self::$available;
    }

    /** Drop the memoised answer. For tests that change the schema mid-process. */
    public static function forget(): void
    {
        self::$available = null;
    }

    /**
     * The kind of a shipping method: the declared identity first, the legacy name second,
     * {@see UNKNOWN} last.
     *
     * @param  mixed  $method  a `ShippingMethod`, a `stdClass` or an array carrying `method_type`
     *                         and/or `method_name`. Anything else answers {@see UNKNOWN}.
     */
    public static function of($method): string
    {
        if ($method === null) {
            return self::UNKNOWN;
        }

        $declared = self::fromDeclaredType(self::attribute($method, self::COLUMN));

        if ($declared !== null) {
            return $declared;
        }

        /* A row whose `method_type` is set but unrecognised does NOT fall back to its name: see the
           class docblock. Only an ABSENT identity consults the legacy map. */
        if (self::attribute($method, self::COLUMN) !== null
            && trim((string) self::attribute($method, self::COLUMN)) !== '') {
            return self::UNKNOWN;
        }

        return self::fromLegacyName(self::attribute($method, 'method_name')) ?? self::UNKNOWN;
    }

    /** A stored `method_type`, validated against the known kinds. Null when it names none. */
    public static function fromDeclaredType($value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $kind = mb_strtolower(trim((string) $value));

        return isset(self::CANONICAL_NAMES[$kind]) ? $kind : null;
    }

    /**
     * A legacy `method_name`, mapped to its kind. Null for anything the platform never wrote.
     *
     * **An exact comparison, which is the price-neutrality guarantee.** `'Local Pickup'` and
     * `' Local pickup'` answer null here because they answer the default arm in the two pricing
     * doors today. Widening this is a price change, not a tidy-up.
     *
     * Public because the merchant-side screens and the boundary test ask the same question of a
     * bare name, and a second copy of this map is the hazard `CLAUDE.md` records for duplicated
     * figures.
     */
    public static function fromLegacyName($name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        return self::LEGACY_NAMES[$name] ?? null;
    }

    /**
     * The identity to record for a method being CREATED from the value the zone form posted.
     *
     * `[]` — so it merges harmlessly into an existing `create()` array — when the posted value is
     * not one of the platform's own option keys, or when the column does not exist. **A value the
     * platform did not offer yields NO identity on purpose**: the system does not know what the
     * merchant meant by the words they typed, and guessing is the defect this class removes, not a
     * smaller version of it.
     *
     * @param  mixed  $postedValue  one element of the zone form's `shipping_method[]`.
     */
    public static function identityForPostedValue($postedValue): array
    {
        return self::identity(self::fromLegacyName($postedValue));
    }

    /**
     * The identity to record for a method the PLATFORM itself creates for a known kind.
     *
     * `[]` when the column is absent, so it merges harmlessly into an `updateOrCreate()` against a
     * database that has not run the migration.
     */
    public static function identityFor(?string $kind): array
    {
        return self::identity($kind === null ? null : self::fromDeclaredType($kind));
    }

    /** `[$column => $kind]`, or `[]` when there is nothing to record or nowhere to record it. */
    private static function identity(?string $kind): array
    {
        if ($kind === null || ! self::available()) {
            return [];
        }

        return [self::COLUMN => $kind];
    }

    /**
     * The method's name as a MERCHANT should see it.
     *
     * A canonical English name is translated, so an Arabic-speaking merchant reads
     * `'Flat Rate'` in Arabic where `resources/lang/ar.json` carries it. Anything the merchant typed
     * themselves is returned verbatim — never passed through `__()`, which would translate a name
     * that happened to collide with a translation key.
     *
     * @param  mixed  $method
     */
    public static function displayName($method): string
    {
        $name = (string) (self::attribute($method, 'method_name') ?? '');

        return self::fromLegacyName($name) === null ? $name : (string) __($name);
    }

    /** The canonical untranslated name of a kind, or null. */
    public static function canonicalName(string $kind): ?string
    {
        return self::CANONICAL_NAMES[self::fromDeclaredType($kind) ?? ''] ?? null;
    }

    /**
     * Read one attribute off whichever shape the caller holds.
     *
     * A `stdClass` decoded from a JSON payload may simply not carry the property, and reading an
     * undefined property is a PHP 8 warning — which in a test run with converted notices is a
     * failure inside a money path.
     *
     * @param  mixed  $method
     * @return mixed
     */
    private static function attribute($method, string $key)
    {
        if (is_array($method)) {
            return $method[$key] ?? null;
        }

        if ($method instanceof \Illuminate\Database\Eloquent\Model) {
            return $method->getAttribute($key);
        }

        if (is_object($method)) {
            return isset($method->{$key}) ? $method->{$key} : null;
        }

        return null;
    }
}
