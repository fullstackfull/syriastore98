<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Saas\SubscriptionInvoices;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `SAAS-001` — THE MERCHANT'S OWN SUBSCRIPTION INVOICES, ON A PHONE. READ ONLY, AND IT WRITES NONE.
 * =================================================================================================
 *
 * The merchant web billing screen has listed the subscription invoices since `SAAS-001`
 * ({@see \App\Http\Controllers\SubscriptionController::index()} and `invoice()`): the immutable
 * record of every settled plan payment — number, plan, period, the figure charged and what a coupon
 * took off. The admin API had no door and the admin app no screen, so a merchant paying from their
 * phone could not see what they had paid. This is that READ door onto the same immutable repository
 * ({@see SubscriptionInvoices}) the web screen reads, so the two surfaces cannot disagree about a
 * document a merchant may file with an authority.
 *
 * -------------------------------------------------------------------------------------------------
 * A GET WRITES NOTHING — `issueMissing: false`, DELIBERATELY AND NOT THE WEB DEFAULT.
 * -------------------------------------------------------------------------------------------------
 *
 * {@see SubscriptionInvoices::forMerchant()} defaults to `issueMissing: true`: the web billing page
 * BACKFILLS an invoice for any pre-table payment as it renders, which is safe there because a page
 * render is a deliberate visit and issuing is idempotent. A GET on the admin API is NOT the place to
 * mint a financial document — a read must not write, and minting on a phone poll would issue the
 * same backfill from whichever request arrived first. So this door passes **`issueMissing: false`**
 * and reads only invoices already issued. Backfill stays the web page's job; every invoice minted at
 * payment time, and every one a merchant has ever seen on web, is present. This is a documented
 * reduction from the web behaviour, in the safe direction, and `SubscriptionInvoiceApiDoorTest`
 * pins that a GET against a merchant with an uninvoiced payment issues nothing.
 *
 * NO NEW FINANCIAL SEMANTICS. Every figure is read verbatim from {@see SubscriptionInvoices}; this
 * door computes no amount, period or tax and reuses the service's owner predicate unchanged. An
 * invoice intrinsically carries money — that is what it is — so unlike the catalogue/PII doors the
 * money is MEANT to travel; what must not happen is a leak to a principal who is not the owner, and
 * the contract and door suites pin exactly that.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION AND SUBJECT, LIMB FOR LIMB FROM THE WEB TWIN.
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Http\Controllers\SubscriptionController} gates on the OPERATOR first
 * ({@see UserPolicy::isOperator()} — `permissions_as_gates => false`, so `isAbleTo()` alone refuses
 * the operator, who has no super-admin bypass) and then the seeded permission **`Manage Plan`** —
 * NOT a new name, because a name absent from `Utility::addNewData()` evaluates false for everybody,
 * the tenant owner included. `Manage Plan` is seeded into the merchant `admin` role and is already
 * what the plan catalogue requires.
 *
 * THE SUBJECT IS THE TENANT ROOT, through `User::creatorId()`: a staff member holding `Manage Plan`
 * reads their MERCHANT's invoices, not a blank set of their own. `creatorId()` is the actor's own id
 * for a type-`admin`/`super admin` row and `created_by` otherwise. The owner predicate lives inside
 * {@see SubscriptionInvoices::forMerchant()} / `find()` — it is not optional and not defaulted — so
 * one merchant can never read another's invoices even though `plan_invoices` has no global scope.
 *
 * ONE INHERITED PROPERTY OF `tenantRoot()`, RECORDED NOT FIXED HERE. `tenantRoot()` is a verbatim
 * copy of the web twin's. CLAUDE.md §1 records that a merchant can demote their own `type` through
 * the product, after which `creatorId()` returns `created_by` (`1` for every merchant) rather than
 * their own id — the `UserPolicy::sameTenant()` account-takeover shape. For a demoted former-admin
 * who still holds `Manage Plan`, `tenantRoot()` would resolve to `User::find(1)` and read user 1's
 * invoices. This is empty in practice (user 1 is the platform operator and buys no plans) and is NOT
 * introduced here — it mirrors the web billing screen exactly, and the `sameTenant()` hardening does
 * not reach this invoice reader. Closing it belongs on the shared `creatorId()`/`tenantRoot()` path
 * so BOTH surfaces move together, not on this door alone, which would diverge the admin API from the
 * web screen on a tenancy rule.
 *
 * THE SINGLE-INVOICE DOOR REFUSES THE OPERATOR, exactly as the web `invoice()` does: an operator's
 * `creatorId()` resolves to their OWN row, so `find()` would answer an empty set that LOOKS like
 * "no such invoice". Rather than let a null read as a missing document, the operator is told to open
 * the merchant in Store 360 — the refusal says which it is. The LIST door lets the operator read
 * their own (normally empty) set, matching the web index, which never leaks another tenant's rows.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 * The principal is read on the `web` guard and must be a `User`; all three token kinds are driven by
 * `Tests\Feature\Security\SubscriptionInvoiceApiDoorTest`.
 *
 * **NEVER A 401 ON ANY PATH** — the shipped app force-clears its session on one. Every refusal is
 * HTTP 200 + `{status: 0}` keyed on `data.outcome`, the sentence translated via
 * {@see StockHoldPayload::phraseFor()}.
 *
 * THE NUMBER TRAVELS IN THE QUERY STRING, not a path segment. The admin API reads every identifier
 * from the query (`order-detail?order_id=`, `product-price-explanation?id=`), and an invoice number
 * can carry characters a path segment would have to encode — the web note at `routes/web.php`
 * records that a slash in a number changes which route matches. `?number=` sidesteps it.
 *
 * @see \App\Http\Controllers\SubscriptionController::index()    the web list twin
 * @see \App\Http\Controllers\SubscriptionController::invoice()  the web single-invoice twin
 */
class SubscriptionInvoiceApiController extends Controller
{
    use ApiResponser;

    /** The seeded name the web billing screen and the plan catalogue both require. No new name. */
    public const PERMISSION = 'Manage Plan';

    /** A caller who is not an authorised merchant/operator. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** The operator asked for one invoice; a merchant invoice is read from the merchant's account. */
    private const OUTCOME_OPERATOR_STORE_360 = 'operator_use_store_360';

    /** The number is absent, malformed, or names no invoice in this owner's account. */
    private const OUTCOME_NOT_FOUND = 'not_found';

    /** Mirrors the web `invoice()` operator refusal verbatim so both surfaces say the same thing. */
    private const REFUSED_OPERATOR_STORE_360 =
        'A merchant invoice is read from that merchant\'s own account. Open the store in Store 360.';

    /** Mirrors the web `invoice()` not-found sentence verbatim. */
    private const REFUSED_NOT_FOUND = 'That invoice was not found in your account.';

    /**
     * `GET api/admin/subscription-invoices` — this account's issued subscription invoices, newest
     * first.
     *
     *     lang    optional; the language the refusal sentences come back in.
     *
     * READ ONLY. `issueMissing: false` — a GET mints no document.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User || ! $this->permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $owner = $this->tenantRoot($principal);

        $invoices = SubscriptionInvoices::forMerchant($owner->getKey(), issueMissing: false);

        $rows = array_map([$this, 'summaryRow'], $invoices);

        return $this->success([
            'invoices' => $rows,
            'total' => count($rows),
        ], 'subscription_invoices');
    }

    /**
     * `GET api/admin/subscription-invoice?number=SS-2026-000001` — one invoice in full, FOR THIS
     * OWNER ONLY.
     *
     *     number  required; the invoice number. The owner predicate is enforced by the service.
     *     lang    optional.
     *
     * The operator is refused (see the class docblock); a merchant reads only their own.
     */
    public function show(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User || ! $this->permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        if (UserPolicy::isOperator($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_OPERATOR_STORE_360, self::REFUSED_OPERATOR_STORE_360);
        }

        $number = $request->query('number');
        $number = is_scalar($number) ? trim((string) $number) : '';

        $owner = $this->tenantRoot($principal);

        $invoice = $number === '' ? null : SubscriptionInvoices::find($number, $owner->getKey());

        if ($invoice === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_FOUND, self::REFUSED_NOT_FOUND);
        }

        return $this->success(['invoice' => $this->fullRow($invoice)], 'subscription_invoice');
    }

    /**
     * The web twin's gate as a boolean: operator, then the seeded `Manage Plan`. No owner
     * short-circuit, matching {@see \App\Http\Controllers\SubscriptionController} which relies on
     * `Manage Plan` being seeded into the merchant `admin` role.
     */
    private function permits(User $principal): bool
    {
        return UserPolicy::isOperator($principal) || (bool) $principal->isAbleTo(self::PERMISSION);
    }

    /**
     * The account whose subscription this is, exactly as the web twin's `tenantRoot()`: the actor
     * for a type-`admin`/`super admin` row, else the `created_by` root, falling back to the actor
     * when the root row is unreadable so a billing surface always renders.
     */
    private function tenantRoot(User $actor): User
    {
        $rootId = $actor->creatorId();

        if ((int) $rootId === (int) $actor->getKey()) {
            return $actor;
        }

        return User::find($rootId) ?? $actor;
    }

    /**
     * One invoice as a list row: the figures a merchant scans a statement for. Money is formatted to
     * the document's exact two places regardless of the storage driver, so the client renders the
     * statement rather than a reading.
     *
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function summaryRow(array $invoice): array
    {
        return [
            'number' => (string) ($invoice['number'] ?? ''),
            'plan_name' => (string) ($invoice['plan_name'] ?? ''),
            'plan_duration' => $this->nullableString($invoice['plan_duration'] ?? null),
            'currency_code' => (string) ($invoice['currency_code'] ?? ''),
            'gross_amount' => $this->money($invoice['gross_amount'] ?? 0),
            'discount_amount' => $this->money($invoice['discount_amount'] ?? 0),
            'net_amount' => $this->money($invoice['net_amount'] ?? 0),
            'coupon_code' => $this->nullableString($invoice['coupon_code'] ?? null),
            'period_start' => $this->nullableString($invoice['period_start'] ?? null),
            'period_end' => $this->nullableString($invoice['period_end'] ?? null),
            'payment_type' => $this->nullableString($invoice['payment_type'] ?? null),
            'payment_status' => $this->nullableString($invoice['payment_status'] ?? null),
            'issued_at' => $this->nullableString($invoice['issued_at'] ?? null),
        ];
    }

    /**
     * One invoice in full: the summary plus the issuer identity, the merchant snapshot and the tax
     * treatment the document was issued with.
     *
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    private function fullRow(array $invoice): array
    {
        return $this->summaryRow($invoice) + [
            'plan_id' => isset($invoice['plan_id']) && $invoice['plan_id'] !== null ? (int) $invoice['plan_id'] : null,
            'merchant_name' => $this->nullableString($invoice['merchant_name'] ?? null),
            'merchant_email' => $this->nullableString($invoice['merchant_email'] ?? null),
            'issuer_name' => (string) ($invoice['issuer_name'] ?? ''),
            'issuer_detail' => $this->nullableString($invoice['issuer_detail'] ?? null),
            'tax_note' => $this->nullableString($invoice['tax_note'] ?? null),
        ];
    }

    /** A money figure as the document's exact two-place string, driver-independent. */
    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** A nullable column as a string, preserving null rather than coercing it to "". */
    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * A refusal naming its reason in a field as well as a sentence — a client must not branch on
     * translated prose. A non-`User` principal is passed as null so no locale is read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
