<?php

namespace App\Support\Commerce;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`) — THE MEMBER IDS OUT OF A `bundle_products` ROW, DECODED ONCE.
 * =================================================================================================
 *
 * `bundle_products.bundle_products` is a NULLABLE `string` with no shape constraint, and
 * `Workdo\BundleProduct\app\Http\Controllers\BundleProductController` writes it as
 * `json_encode($request->bundle_products)` over a form's `bundle_products[]`. So the column holds
 * whatever a request posted, in whatever shape, from before any host control existed — `null`, an
 * empty string, a bare scalar, a list with junk in it, and ids that are STRINGS rather than
 * integers.
 *
 * TWO HOST READERS NOW DECODE IT, which is the whole reason this is a class and not a private
 * method twice over:
 *
 *   * `App\View\Composers\BundleProductStorefrontScope` — the PUBLIC storefront slider;
 *   * `App\DataTables\TenantScopedBundleProductData` — the MERCHANT's own bundle list.
 *
 * The decoding has two edges that were each got wrong once, and a second copy is how one of them
 * comes back:
 *
 *   1. **A zero-padded id is NOT junk.** `(string) (int) $value === $value` was the first draft and
 *      drops `"07"`, which is a product id the module can store — so a legitimate bundle silently
 *      loses a member. That fails in the SAFE direction, which is exactly why it would never have
 *      shown up as a security defect. `ctype_digit` reads it correctly as 7.
 *      `filter_var(..., FILTER_VALIDATE_INT)` is also wrong here: it REJECTS `"07"`.
 *      ({@see \App\Support\Commerce\ProductBundle::identifier()} uses `filter_var` on purpose —
 *      that class parses a definition the HOST writes, not a historical row a request wrote.)
 *   2. **A value that is not a whole positive number is DROPPED, never coerced.** `(int) 'all'` is
 *      0 and `(int) '7abc'` is 7, and neither is an id anybody stored. MySQL would coerce `'7abc'`
 *      to row 7 in a `WHERE id = ?` comparison, so the coercion has to be refused here.
 *
 * AND ONE READING THAT LOOKS LOOSE AND IS NOT. A stored value that is a JSON **object** rather
 * than a list yields its VALUES — `{"a":"5"}` gives `[5]`. That is a row the form can really
 * produce: PHP parses `bundle_products[a]=5` into `['a' => '5']` and the module stores
 * `json_encode()` of exactly that, so the merchant did select product 5. It is also what the
 * vendored cell did, since `foreach` over the `stdClass` from `json_decode()` iterates its
 * properties. Measured, after the first test of it guessed `[]` and was refuted.
 *
 * **NOTHING HERE IS A TENANT CONTROL.** Every id this returns is still put to a query carrying an
 * explicit `store_id`, in both callers. This class decides what is an id; it does not decide whose.
 */
final class BundleProductMemberIds
{
    /**
     * The whole positive integer ids in a stored member list, de-duplicated, in stored order.
     *
     * Returns `[]` for every state the column can hold that names no id, and NEVER throws: the
     * storefront caller renders a public product page and the merchant caller renders a list, so a
     * throw here would be a 500 on a page a malformed historical row should not be able to break.
     *
     * @return array<int, int>
     */
    public static function fromStored(?string $stored): array
    {
        if ($stored === null || trim($stored) === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        if (! is_array($decoded)) {
            return [];
        }

        $ids = [];

        foreach ($decoded as $value) {
            if (! is_int($value) && ! (is_string($value) && ctype_digit(trim($value)))) {
                continue;
            }

            $id = (int) trim((string) $value);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
