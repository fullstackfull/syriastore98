<?php

namespace App\Services\Orders;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * MAKES AN EMAILED ORDER LINK WORK AGAIN, INCLUDING ONE A VENDORED MODULE BUILT.
 * =================================================================================================
 *
 * `P01-LEDGER-ORD-09`'s remaining item, in its own words: *"the OTHER emailed consumers of the
 * credential are still the vendored modules' own links, which `packages/workdo/` cannot be edited
 * to mint — `ReviewReminder`'s review link and `AuctionProduct`'s order link both still carry a
 * bare ciphertext, so a guest following one needs the order-tracking page to get a working document
 * link; a host-side rewrite of a module's outbound mail is a separate piece of work."*
 *
 * This is that rewrite. `OrderDocumentAccessGuard` refuses `{storeSlug}/order/{id}`,
 * `{storeSlug}/customerpayment/{id}` and `{storeSlug}/auction-order/{id}` to every anonymous
 * caller — correctly, because `APP_KEY` is in this repository's git history, so the `Crypt` id in
 * those URLs is an encoding and not a control. A GUEST order has `customer_id = 0`, so no principal
 * owns it and the buyer's own emailed link is refused. `OrderDocumentToken` is the credential that
 * answers that, and `HomeController::order_track()` already appends it — but only after the buyer
 * has gone to the tracking page and typed their order number and e-mail. **The link in their inbox
 * still did not work.**
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A MAIL LISTENER AND NOT AN EDIT AT THE PLACE THE LINK IS BUILT
 * -------------------------------------------------------------------------------------------------
 *
 * Because some of those places are not editable. `{order_url}` is built by
 * `Utility::replaceVariables()`, which IS host code — but `ReviewReminder` builds its own
 * `review_url` inside `packages/workdo/`, `PreOrder` carries its own copy of `sendEmailTemplate`,
 * and a module added later will build its own. `MessageSending` is dispatched in front of the only
 * `transport->send` in `Illuminate\Mail`, so it sees every message the product sends whoever built
 * it — the same seam, and the same argument, as `StampUnsubscribeLinkOnMail`, which this class
 * follows deliberately rather than inventing a second mechanism.
 *
 * IT LIVES IN `app/Services/Orders/` AND NOT `app/Listeners/`, for the measured reason
 * `EnforceMarketingConsentOnMail` records: Laravel 11's `Application::configure()` calls
 * `->withEvents()` and the framework provider it registers has DISCOVERY ON over `app/Listeners`,
 * so a class there is registered twice and runs twice. Running twice here would append a second
 * `doc=` to a URL that already has one.
 *
 * IT RETURNS `null`, ALWAYS. The event is dispatched with `until()`, which halts on the first
 * non-null response, and a non-null here would stop `StampUnsubscribeLinkOnMail` from ever seeing
 * a message. It is registered AFTER `EnforceMarketingConsentOnMail` so that a message the consent
 * gate has HELD never has a credential minted for it.
 *
 * -------------------------------------------------------------------------------------------------
 * IT MINTS ONLY FOR A ROW THAT EXISTS AND BELONGS TO THE STORE THE URL ALREADY NAMES
 * -------------------------------------------------------------------------------------------------
 *
 * This is the half that must be got right, because the failure mode is not a broken link, it is a
 * credential for SOMEBODY ELSE'S ORDER. The guard's own target table maps the path segment to the
 * orders table — `order` and `customerpayment` to `orders`, `auction-order` to
 * `auction_product_orders` — and the two tables have independent id spaces. The hazard is concrete
 * and was found by reading the module: `AuctionProduct`'s two mails pass an auction order's id into
 * the shared funnel, whose `{order_url}` renders `/{slug}/order/<id>` — the CORE order route. So a
 * naive "decrypt the id and sign it" would have minted an `orders` credential for an auction
 * order's id, i.e. for a different buyer's order with the same primary key. (That the module mails
 * the wrong route at all is its own pre-existing confusion and is not repaired here; the row this
 * class serves is about the credential.)
 *
 * So each candidate URL must satisfy ALL of:
 *
 *   1. the slug segment names a real `stores` row;
 *   2. the id resolves — `Crypt::decrypt` of the ciphertext, or a bare positive integer, which is
 *      how `OrderDocumentAccessGuard::resolveOrderId()` reads the same parameter, so the guard and
 *      this class cannot disagree about which order a URL names;
 *   3. a row with that id EXISTS in the table that path segment maps to;
 *   4. and that row's `store_id` equals the slug store's id.
 *
 * Any failure appends nothing and leaves the URL byte-identical to today. That is the whole
 * fail-safe design: this class can only ever make a link that was already in the body work for the
 * order it already named, and when it cannot prove that it does nothing at all.
 *
 * WHAT IT DOES NOT DO, STATED BECAUSE IT IS THE RESIDUAL TRUST. It does not choose recipients and
 * it never adds a link where there was none — it rewrites a link the sending handler already put in
 * the body and addressed. So it inherits that handler's judgement about who should receive it (in
 * the funnel: the order's own delivery e-mail, or the store's own address when the recipient is the
 * owner). That is the same trust the product rested on BEFORE the guard existed, when the bare
 * ciphertext in that link worked for anyone who received it; the credential is strictly narrower,
 * being bound to one order and expiring in `config('order_documents.days')` days.
 *
 * `Throwable` IS SWALLOWED, like the stamper's. A failure to decorate a link must never stop an
 * order confirmation being delivered.
 */
final class StampOrderDocumentCredentialOnMail
{
    /**
     * The path segment of each guarded storefront document, and the orders table it reads.
     *
     * Keyed by the segment as it appears in a URL and kept in step with
     * `OrderDocumentAccessGuard`'s own `TARGETS` — the three storefront entries there that carry a
     * `{storeSlug}` and are reachable from an e-mail. The merchant-side targets
     * (`shippinglabel/...`, `auction-order-view/...`) are deliberately absent: they are not in
     * customer mail, and a credential is not how a merchant reaches their own screens.
     */
    private const DOCUMENTS = [
        'order' => 'orders',
        'customerpayment' => 'orders',
        'auction-order' => 'auction_product_orders',
    ];

    public function handle(MessageSending $event): ?bool
    {
        try {
            $this->stamp($event->message);
        } catch (Throwable) {
            // Deliberately silent: see the class docblock. A decoration failure must not hold mail.
        }

        return null;
    }

    private function stamp(Email $message): void
    {
        foreach (['html', 'text'] as $part) {
            $body = $part === 'html' ? $message->getHtmlBody() : $message->getTextBody();

            if (! is_string($body) || $body === '') {
                continue;
            }

            $rewritten = $this->rewrite($body);

            if ($rewritten === $body) {
                continue;
            }

            // A null part stays null; only a part that exists is replaced. Growing a text part on
            // an HTML-only message would change how every client renders it.
            $part === 'html' ? $message->html($rewritten) : $message->text($rewritten);
        }
    }

    /**
     * Append the credential to every guarded document URL in one body.
     *
     * THE CIPHERTEXT CLASS INCLUDES `/`, WHICH LOOKS WRONG AND IS NOT. `Crypt::encrypt` is base64,
     * whose alphabet contains `/` and `+`, and these URLs are built by string concatenation with no
     * escaping, so a real ciphertext can contain a slash. The cost is that the capture can run past
     * the end of a short URL into a following path segment — and that costs nothing, because the
     * decrypt then fails and the match is left untouched. Over-matching is safe here; under-matching
     * would silently leave a buyer's link broken.
     */
    private function rewrite(string $body): string
    {
        $segments = implode('|', array_map('preg_quote', array_keys(self::DOCUMENTS)));

        $pattern = '#/(?<slug>[A-Za-z0-9][A-Za-z0-9._-]*)'
            . '/(?<document>' . $segments . ')'
            . '/(?<id>[A-Za-z0-9+/=%._-]+)'
            . '(?<query>\?[^\s"\'<>]*)?#';

        return (string) preg_replace_callback($pattern, function (array $match): string {
            $whole = $match[0];
            $query = $match['query'] ?? '';

            // Already carries one -- a second run of this listener, or a handler that minted its
            // own (`HomeController::order_track()` does). Appending again would produce two
            // parameters and the later one would win silently.
            if ($query !== '' && str_contains($query, OrderDocumentToken::PARAMETER . '=')) {
                return $whole;
            }

            $table = self::DOCUMENTS[$match['document']] ?? null;
            $orderId = $this->orderIdFrom(rawurldecode($match['id']));

            if ($table === null || $orderId === null) {
                return $whole;
            }

            if (! $this->storeOwnsOrder($match['slug'], $table, $orderId)) {
                return $whole;
            }

            return OrderDocumentToken::appendTo($whole, $table, $orderId);
        }, $body);
    }

    /**
     * The order id a URL parameter names, read the way the guard reads it.
     *
     * Both forms, for `OrderDocumentAccessGuard::resolveOrderId()`'s reason: the encryption is not
     * a control (`APP_KEY` is published), so accepting a bare id as well means this class and the
     * guard agree about which order a URL names. `Crypt::decrypt` is wrapped because a non-token
     * capture is the normal case here, not an error.
     */
    private function orderIdFrom(string $raw): ?int
    {
        if (ctype_digit($raw)) {
            return (int) $raw > 0 ? (int) $raw : null;
        }

        try {
            $decrypted = \Illuminate\Support\Facades\Crypt::decrypt($raw);
        } catch (Throwable) {
            return null;
        }

        if (is_int($decrypted) || (is_string($decrypted) && ctype_digit($decrypted))) {
            return (int) $decrypted > 0 ? (int) $decrypted : null;
        }

        return null;
    }

    /**
     * Does the store this URL names really own this order?
     *
     * Asked as a scoped `exists()` rather than "read the `store_id` and compare it in PHP", for the
     * reason `ModuleStorefrontInputGuard::orderReview()` records: `RawQueryTenancyInventoryTest`
     * decides "scoped" by whether the statement contains `store_id`, so the read form would be
     * counted as scoped while carrying no predicate. A NULL `store_id` then fails closed for free,
     * which matters because `Order` is in no global scope and `P01-LEDGER-PLT-02` records writers
     * that produced store-less rows.
     *
     * `Schema::hasTable` because `auction_product_orders` belongs to a module that need not be
     * installed, and `hasColumn` because a table without `store_id` cannot answer the question at
     * all — in either case no credential is minted.
     */
    private function storeOwnsOrder(string $slug, string $table, int $orderId): bool
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'store_id')) {
            return false;
        }

        $storeId = DB::table('stores')->where('slug', $slug)->value('id');

        if ($storeId === null) {
            return false;
        }

        return DB::table($table)
            ->where('id', $orderId)
            ->where('store_id', (int) $storeId)
            ->exists();
    }
}
