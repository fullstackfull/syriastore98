<?php

namespace App\Support\Settings;

use App\Models\Plan;
use App\Models\User;

/**
 * WHICH SWITCHES OF A SETTINGS PANEL IS THIS PRINCIPAL SHOWN, AND THEREFORE WHICH MAY BE WRITTEN FROM THAT PANEL'S SAVE.  GAP-289.
 *
 * THE DEFECT THIS EXISTS FOR, MEASURED THROUGH THE REAL ENDPOINT. `setting/brand_setting.blade.php` renders the Enable Taxes switch
 * only for the tenant owner, while `SettingController::BusinessSettings()` wrote `taxes = 'off'` for every save in which the name was
 * absent -- and an unchecked `<x-ss.switch>` posts NOTHING, there being no hidden companion in that component. So a staff member
 * holding `Manage Setting` who opened Brand to change the footer text and pressed Save SWITCHED TAXES OFF FOR THE WHOLE STORE;
 * `TaxController::index()` then refuses and `CompanyMenuListener` drops the Tax menu. The three operator flags on the same panel
 * (`SIGNUP`, `display_landing`, `email_verification`) and `platform_front_door` share the shape.
 *
 * WHY THE DEFAULT ITSELF IS RIGHT AND MUST NOT SIMPLY BE DELETED. A handler that writes only what it receives can never turn a switch
 * back OFF: the row keeps its last value and the principal's second decision is silently discarded. `platform_front_door`'s own
 * comment in that handler records exactly that reasoning. The default is therefore correct for a switch the principal WAS SHOWN and
 * wrong for one they were not -- which is the whole content of this class: the set of names a panel defaults is a function of the
 * PRINCIPAL, not of the panel.
 *
 * ONE DECISION POINT, NOT TWO AGREEING ONES. The view asks shows(); the handler asks resolve() and withheld(). Both answers come from
 * the one FIELDS table below, so a control cannot be rendered to somebody the handler then refuses, nor hidden from somebody whose
 * save still writes it. The plan is resolved HERE rather than taken as context for the same reason: `settingForm()` has a `$plan` in
 * scope and `BusinessSettings()` has none, so passing it in would have left the handler's copy of the question unanswerable.
 *
 * WHY `withheld()` EXISTS AS WELL AS `resolve()`. Removing the default alone fixes the SILENT rewrite -- the honest staff member
 * saving the footer -- and leaves the DELIBERATE one: `BusinessSettings()` writes `$request->all()`, so a staff member who posts
 * `taxes=off` by hand still writes it. Both panels' saves now drop every declared name the principal was not shown, so the control a
 * screen withholds cannot be reached by hand either. `StoreSettingsAccess::deniesRestrictedWrite()` cannot cover this: it returns
 * early for anyone who holds the Settings permission, which is exactly the principal in question.
 *
 * AUDIENCES, AND WHY THEY ARE NOT THE VIEW'S OWN STRING COMPARISON. The views asked `auth()->user()->type == 'admin'`. This class
 * asks `creatorId() === id`, the application's own definition of the root of a tenant, for the reason
 * `App\Services\StoreSettingsAccess::permits()` gives in its own docblock: `creatorId()` compares the type EXACTLY, so a staff row
 * whose `type` merely NORMALISES to 'admin' (`'Admin'`, `' admin '`) resolves to its employer and is staff here too. The two
 * expressions agree on every row either can see, and this one cannot be widened by a non-canonical spelling.
 */
final class PanelSwitchAuthority
{
    public const BRAND = 'brand_setting';
    public const STOCK = 'stock_setting';

    /** Anyone the panel's own route admits -- `StoreSettingsAccess::permits()`, which every one of these handlers already asks first. */
    private const SAVER = 'saver';

    /** The root of the tenant, and not the platform operator: the merchant whose store this is. */
    private const MERCHANT = 'merchant';

    /** The platform operator (`users.type` normalises to 'super admin'). */
    private const OPERATOR = 'operator';

    /**
     * Every switch whose panel writes a value when the control posts nothing, with the audience that is shown it, the plan
     * entitlement it also needs, and the value written when that audience leaves it unchecked.
     *
     * `off` IS THE VALUE THE HANDLER WROTE BEFORE THIS CLASS EXISTED, name by name -- 'off' for the six flags and 'landing' for
     * `platform_front_door`, whose vocabulary is a pair of tokens rather than on/off. A switch absent from this table is one whose
     * panel does not default it, and `SettingsPanelSwitchCensusTest` fails on a principal-conditioned control that is not here.
     *
     * @var array<string, array<string, array{audience: string, off: string|null, entitlement?: string}>>
     */
    private const FIELDS = [
        self::BRAND => [
            // Rendered to everyone the route admits, so its default is unconditional and stays so.
            'SITE_RTL'            => ['audience' => self::SAVER,    'on' => 'on',       'off' => 'off'],
            'cust_theme_bg'       => ['audience' => self::SAVER,    'on' => 'on',       'off' => 'off'],
            'cust_darklayout'     => ['audience' => self::SAVER,    'on' => 'on',       'off' => 'off'],
            // The store's own tax decision, and the plan must carry the feature or the control is not drawn at all.
            'taxes'               => ['audience' => self::MERCHANT, 'on' => 'on',       'off' => 'off', 'entitlement' => 'enable_tax'],
            // Platform-wide flags. Their READERS read the operator's rows, so a merchant's copy was dead weight as well as unasked for.
            'SIGNUP'              => ['audience' => self::OPERATOR, 'on' => 'on',       'off' => 'off'],
            'display_landing'     => ['audience' => self::OPERATOR, 'on' => 'on',       'off' => 'off'],
            'email_verification'  => ['audience' => self::OPERATOR, 'on' => 'on',       'off' => 'off'],
            'platform_front_door' => ['audience' => self::OPERATOR, 'on' => 'platform', 'off' => 'landing'],
        ],
        self::STOCK => [
            'stock_management'    => ['audience' => self::MERCHANT, 'on' => 'on',       'off' => 'off'],
            // Not a switch: the two `notification[]` checkboxes. Both ends are null because the value is a SET -- see resolve().
            'notification'        => ['audience' => self::MERCHANT, 'on' => null,       'off' => null],
        ],
    ];

    /** @var array<string, bool> */
    private static array $planCache = [];

    /** Is this field declared on this panel at all? */
    public static function declares(string $panel, string $field): bool
    {
        return isset(self::FIELDS[$panel][$field]);
    }

    /** @return list<string> every field this panel declares, shown or not */
    public static function fields(string $panel): array
    {
        return array_keys(self::FIELDS[$panel] ?? []);
    }

    /**
     * The fields this panel draws only for PART of the principals its route admits -- the ones whose control must sit behind an
     * authority condition in the view.  A field absent from this list is drawn to every saver and needs no condition at all, which is
     * why `SettingsPanelSwitchCensusTest` cannot simply require a condition of all of them.
     *
     * @return list<string>
     */
    public static function restrictedFields(string $panel): array
    {
        $out = [];

        foreach (self::FIELDS[$panel] ?? [] as $field => $declared) {
            if ($declared['audience'] !== self::SAVER) {
                $out[] = $field;
            }
        }

        return $out;
    }

    /** @return list<string> the panels this class speaks for */
    public static function panels(): array
    {
        return array_keys(self::FIELDS);
    }

    /**
     * Is this principal shown this panel's control for this field?  The question the VIEW asks, so that the control it draws and the
     * name the save writes are the same decision.  Fails closed: an undeclared field, or no principal, is not shown.
     */
    public static function shows(string $panel, string $field, ?User $user = null): bool
    {
        $declared = self::FIELDS[$panel][$field] ?? null;

        if ($declared === null) {
            return false;
        }

        $user ??= auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        if (! \App\Services\StoreSettingsAccess::permits($user)) {
            return false;
        }

        if (! self::inAudience($declared['audience'], $user)) {
            return false;
        }

        return ! isset($declared['entitlement']) || self::planAllows($user, $declared['entitlement']);
    }

    /**
     * What this panel's save must write for the switches THIS PRINCIPAL WAS SHOWN: the `on` value when the name is present, the `off`
     * value when it is not.  A field whose ends are null is omitted -- `notification` is a SET, and "write the empty set" is not the
     * same decision as "leave the stored set alone", so `StockSettings()` keeps its own rule for it and asks shows() instead.
     *
     * `has()` AND NOT `filled()`, DELIBERATELY: it is the presence test the handler already used, so this changes which VALUE is
     * written and not which posts count as checked. A crafted `taxes=` therefore still reads as present, as it did before -- and it
     * cannot be an escalation, since only a principal who is shown the control reaches this at all and they could tick the box.
     *
     * @return array<string, string>  name => the value to write
     */
    public static function resolve(string $panel, \Illuminate\Http\Request $request, ?User $user = null): array
    {
        $out = [];

        foreach (self::FIELDS[$panel] ?? [] as $field => $declared) {
            if ($declared['on'] === null || $declared['off'] === null) {
                continue;
            }

            if (self::shows($panel, $field, $user)) {
                $out[$field] = $request->has($field) ? $declared['on'] : $declared['off'];
            }
        }

        return $out;
    }

    /**
     * `$post` with every declared name this principal was NOT shown removed.  Only DECLARED names are touched: a panel posts many
     * fields this class says nothing about (the brand text, the logos, the colour) and they are none of its business.
     *
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    public static function withheld(string $panel, array $post, ?User $user = null): array
    {
        foreach (self::FIELDS[$panel] ?? [] as $field => $declared) {
            if (! self::shows($panel, $field, $user)) {
                unset($post[$field]);
            }
        }

        return $post;
    }

    /**
     * Is this principal a saver of the panel who is shown NONE of its owner-only switches?  What the screen asks so it can SAY so,
     * rather than leaving a gap where a control was: a staff member who cannot find Enable Stock Management should be told it is the
     * owner's, not left to conclude the product has lost it, and should be told that saving does not disturb it.
     *
     * DELIBERATELY NOT "does the panel withhold ANYTHING". The platform flags on the Brand panel are withheld from every merchant,
     * and a note about them on every merchant's panel would advertise four controls no merchant will ever hold. The case worth
     * explaining is the one where the principal might reasonably expect the control: staff of the store whose owner has it.
     */
    public static function withholdsOwnerSwitches(string $panel, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user instanceof User || ! \App\Services\StoreSettingsAccess::permits($user)) {
            return false;
        }

        if (self::inAudience(self::OPERATOR, $user) || self::inAudience(self::MERCHANT, $user)) {
            return false;
        }

        foreach (self::FIELDS[$panel] ?? [] as $declared) {
            if ($declared['audience'] === self::MERCHANT) {
                return true;
            }
        }

        return false;
    }

    private static function inAudience(string $audience, User $user): bool
    {
        $isOperator = strtolower(trim((string) $user->type)) === 'super admin';

        return match ($audience) {
            self::OPERATOR => $isOperator,
            self::MERCHANT => ! $isOperator && (int) $user->creatorId() === (int) $user->id,
            default => true,   // SAVER: permits() has already been asked
        };
    }

    /**
     * Does the principal's plan carry this feature?  `Plan::find($user->plan_id)` and `== 'on'`, the same expression
     * `SettingController::settingForm()` hands the view, memoised per user for the request because `Plan` is a cached model and this
     * is asked once per declared field.
     */
    private static function planAllows(User $user, string $entitlement): bool
    {
        $key = $user->id . '|' . $entitlement;

        if (! array_key_exists($key, self::$planCache)) {
            $plan = Plan::find($user->plan_id);
            self::$planCache[$key] = $plan !== null && ($plan->{$entitlement} ?? null) == 'on';
        }

        return self::$planCache[$key];
    }

    /** For tests that change a plan under a resolved principal. */
    public static function forgetPlans(): void
    {
        self::$planCache = [];
    }
}
