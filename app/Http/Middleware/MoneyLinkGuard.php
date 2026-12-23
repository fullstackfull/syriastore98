<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * P1-SEC-104. Nine links of the panel decide about money, a subscription or a login, and are plain addresses without a
 * token: a page elsewhere, or a picture in a text the operator reads, could open them in the operator's name and
 * approve a bank transfer nobody paid.
 *
 * Whether they become forms is the owner's decision (`StateChangingGetInventoryTest`). Until then they work only when
 * they are opened from the panel itself, as a page. The browser says so in `Sec-Fetch-*`; one that does not send
 * these is judged by the page it came from.
 *
 * What this does not stop: somebody signed in who follows such a link inside the panel itself.
 */
class MoneyLinkGuard
{
    public const ROUTES = [
        'plan.order.refund', 'order.approve', 'order.reject',
        'response.request', 'send.request', 'request.cancel',
        'plan.trial', 'plan.active', 'users.enable.login',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(...self::ROUTES) && ! $this->openedFromThePanel($request)) {
            abort(403, __('Open this from the panel itself.'));
        }

        // Opened by somebody signed out, such a link is kept, and followed from our own page after the login.
        if ($request->hasSession() && $this->isMoneyLink($request->session()->get('url.intended'))) {
            $request->session()->forget('url.intended');
        }

        return $next($request);
    }

    private function isMoneyLink(mixed $address): bool
    {
        if (! is_string($address) || $address === '') {
            return false;
        }

        try {
            return in_array(Route::getRoutes()->match(Request::create($address))->getName(), self::ROUTES, true);
        } catch (HttpExceptionInterface) {
            return false;
        }
    }

    private function openedFromThePanel(Request $request): bool
    {
        $from = $request->headers->get('Sec-Fetch-Site');

        if ($from !== null) {
            // `none` is a typed address or a bookmark; `empty` is a script of the panel.
            return in_array($from, ['same-origin', 'none'], true)
                && in_array($request->headers->get('Sec-Fetch-Dest', 'document'), ['document', 'empty'], true);
        }

        $referer = $request->headers->get('referer');

        return $referer === null || parse_url($referer, PHP_URL_HOST) === $request->getHost();
    }
}
