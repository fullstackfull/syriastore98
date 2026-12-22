<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Utility;
use App\Support\Money\CurrencyDecimals;
use App\Support\Money\CurrencySymbol;
use App\Support\Money\OrderCurrencyStamp;
use Illuminate\Http\Request;

/**
 * api/v1 bootstrap: the store configuration a freshly-launched customer app
 * needs, and a session probe for the authenticated shopper.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream A, A0/A1.
 *
 * `config` is PUBLIC (a guest shopper must boot the app before signing in). It is
 * SECRET-FREE by construction: it reads only the store's public identity and the
 * display currency ({@see OrderCurrencyStamp}) — never a payment gateway key or any
 * other credential. `session` is behind v1.customer and echoes the resolved
 * shopper so a client can confirm its token.
 */
class BootstrapController extends V1Controller
{
    public const API_VERSION = 1;

    public function config(Request $request)
    {
        $store = $this->store($request);

        $imgBase = explode('themes', get_file('themes'))[0] ?? url('/');
        $currency = OrderCurrencyStamp::codeFor($store->id) ?: OrderCurrencyStamp::DEFAULT_CODE;

        $data = [
            'api_version'   => self::API_VERSION,
            'store' => [
                'id'    => (int) $store->id,
                'name'  => $store->name ?? '',
                'slug'  => $store->slug,
            ],
            // The same authority an order is stamped with, so the app shows a price in the currency
            // the shopper is charged. Prices on this API are already in it: nothing is converted.
            'currency' => [
                'code'     => $currency,
                'name'     => $currency,
                'symbol'   => CurrencySymbol::clean(OrderCurrencyStamp::symbolFor($store->id)) ?: $currency,
                'decimals' => CurrencyDecimals::of(Utility::GetValueByName(CurrencyDecimals::SETTING, $store->id)),
                'symbol_position' => Utility::GetValueByName('site_currency_symbol_position', $store->id) === 'post' ? 'after' : 'before',
            ],
            'base_url'  => url('/api/v1/' . $store->slug),
            'image_url' => $imgBase,
            'payment_url' => url('/'),
        ];

        return $this->success($data, __('Configuration loaded successfully.'));
    }

    public function session(Request $request)
    {
        $customer = $this->customer($request);
        $store = $this->store($request);

        return $this->success([
            'authenticated' => true,
            'customer' => [
                'id'    => (int) $customer->id,
                'name'  => $customer->name ?? '',
                'email' => $customer->email ?? '',
            ],
            'store_id' => (int) $store->id,
        ], __('Session is active.'));
    }
}
