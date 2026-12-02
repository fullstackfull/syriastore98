<?php

namespace App\Support\Appearance;

use App\Models\Utility;
use Illuminate\Support\Facades\Auth;

/**
 * THE TWO APPEARANCE SETTINGS A PANEL PAGE PICKS ITS STYLESHEET FROM, FOR A PAGE THAT HAS NO
 * LAYOUT TO GET THEM FROM.
 * =================================================================================================
 *
 * WHY THIS EXISTS. `resources/views/layouts/app.blade.php` resolves these keys in its own `@php`
 * block and every merchant screen inherits them by extending it. A GATEWAY HAND-OFF PAGE EXTENDS
 * NOTHING — it is returned as a bare fragment so the gateway's own markup and scripts are not
 * wrapped in the panel chrome — so its controller is the only thing that can hand it the pair. One
 * such view read `$setting['cust_darklayout']` and `$setting['SITE_RTL']` while its handler passed
 * neither, and because every read was `isset`-guarded the page silently rendered the light,
 * left-to-right branch for every merchant on every render (`GAP-663`).
 *
 * THE LAYOUT IS THE REFERENCE IMPLEMENTATION AND THIS IS DELIBERATELY A COPY OF ITS DERIVATION,
 * NOT A SECOND OPINION ABOUT IT. Three facts, each taken from that block rather than invented:
 *
 *   1. The bag is the merchant's OWN settings (`getAdminAllSetting()`) for a type-`admin`
 *      principal, and the platform's (`getSuperAdminAllSetting()`) for anyone else. The layout's
 *      condition is a string comparison on `users.type`, because this codebase has no
 *      super-admin gate (`CLAUDE.md` §1).
 *   2. Each key falls back to `'off'` when `Utility::GetValueByName()` reads empty — the layout
 *      asks the host's own per-store setting reader, not the bag, for that question.
 *   3. RIGHT-TO-LEFT IS FORCED FOR `ar` AND `he` WHATEVER THE SETTING SAYS. The merchant's own
 *      `language` column is the stronger signal, and this is the half a `SITE_RTL` row cannot
 *      express: an Arabic merchant who has never opened Brand Settings still gets an RTL panel.
 *
 * `Tests\Feature\Ui\PaymentHandoffAppearanceTest` asserts that the layout still states all three,
 * keyed on the expressions rather than on line numbers, so this copy cannot drift silently. If the
 * layout's derivation changes, that test fails and names which of the three moved.
 *
 * THIS CLASS STILL DECIDES NOTHING ABOUT DIRECTION DECLARATION, and now there is somewhere else
 * that does. It does not answer `dir`, and a caller must not infer one from `SITE_RTL`:
 * `App\Support\Html\DocumentDirection::dirFromSetting()` reads this class's own bag and is the
 * one place the question is answered. The owner ruled on the question this note was waiting for
 * (`J197`, 2026-12-02): *"Correct document direction and standards-mode HTML."* The four payment
 * documents that had no `<html>` element at all (`GAP-662`) have one now, with a doctype, and
 * `plans/Powertranz-planpayment` -- the one view this class serves -- takes its `lang` and `dir`
 * from `dirFromSetting()`/`langFromSetting()` so that its DIRECTION and its STYLESHEET, both
 * picked from this bag, cannot disagree.
 */
final class PanelAppearance
{
    /**
     * The appearance keys for the signed-in principal, in the shape a view that was severed from
     * the panel layout already expects to read.
     *
     * @return array{cust_darklayout: string, SITE_RTL: string, currantLang: string}
     */
    public static function forHandoffPage(): array
    {
        $user = Auth::user();

        /* The layout's own condition, verbatim: a string comparison on `type`. */
        $bag = ($user && (string) $user->type === 'admin')
            ? getAdminAllSetting()
            : getSuperAdminAllSetting();

        $bag = is_array($bag) ? $bag : [];

        $dark = (string) ($bag['cust_darklayout'] ?? '');
        $rtl = (string) ($bag['SITE_RTL'] ?? '');

        if ((string) Utility::GetValueByName('cust_darklayout') === '') {
            $dark = 'off';
        }

        if ((string) Utility::GetValueByName('SITE_RTL') === '') {
            $rtl = 'off';
        }

        $language = ($user && $user->language) ? (string) $user->language : 'en';

        if ($language === 'ar' || $language === 'he') {
            $rtl = 'on';
        }

        return [
            'cust_darklayout' => $dark === 'on' ? 'on' : 'off',
            'SITE_RTL' => $rtl === 'on' ? 'on' : 'off',
            'currantLang' => $language,
        ];
    }
}
