<?php

namespace App\Support\Settings;

/**
 * THE ONE READING OF A STORE'S STOCK-NOTIFICATION SETTINGS.  `GAP-387`, `GAP-388`.
 *
 * FIVE live order writers decide, on every sale that empties a product, whether to raise a stock
 * notification — `PaymentService::getProductStatus()`, `PaymentController::getProductStatus()`,
 * `PaymentController::whatsapp()`, `ApiController::ordersave()` and `ApiController::place_order()`.
 * (`GAP-388` names four; `place_order()` is the fifth and was uncensused.) Each of them used to
 * answer the two questions involved out of its own settings array, in its own spelling — FIVE
 * spellings for two questions — and the two defects this class exists for are what that cost.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-387` — THE GUARD ANSWERED ABSENCE, NOT SHAPE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-380` gave every `$settings['notification']` read a `?? '[]'`, which answers *"is there a
 * row?"*. `SettingController::StockSettings()` stored `json_encode($request->input('notification'))`
 * under a rule that was only `required`, so a `Manage Setting` holder who posted `notification=abc`
 * stored the string `'"abc"'` — a row that IS present, so the guard never fires. The writers then
 * ran, verbatim:
 *
 *     !empty(json_decode($settings['notification'] ?? '[]'))
 *         && in_array('enable_low_stock', json_decode($settings['notification'] ?? '[]'))
 *
 * `json_decode('"abc"')` is the string `'abc'`; `!empty('abc')` passes; and `in_array()` raises a
 * **TypeError**, which is an `Error` and not an `Exception`, so no `catch (\Exception)` on the order
 * path catches it. Measured end state, identical to `GAP-380`'s: **HTTP 500 · 0 `orders` rows ·
 * `product_stock` 1 → 0 · the basket still there** — the decrement has already run and
 * `restoreStockDecrements()` belongs to a transaction that has not opened yet (`GAP-386`).
 * `'{}'` and `'5'` do it too; `''`, `'null'`, `'0'` and malformed JSON were already safe.
 *
 * **THE SHAPE IS NOW VALIDATED WHERE IT IS WRITTEN** — `isStorableNotificationShape()`, which
 * `StockSettings()` asks — **AND TOLERATED WHERE IT IS READ.** Both halves are necessary and
 * neither is sufficient: validation cannot help the stores that already hold `'"abc"'`, and a read
 * guard alone would leave the panel still writing values that only the guard makes survivable.
 * **No merchant's stored setting is rewritten**; a shape this class cannot use simply reads as the
 * platform's own declared default for the key.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-388` — TWO READINGS OF THE NEIGHBOURING KEY, AND WHY BOTH ARE STILL HERE
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * On `out_of_stock_threshold`, `PaymentService::getProductStatus()` asked
 * `isset($settings['out_of_stock_threshold']) && $stock <= $settings['out_of_stock_threshold']`
 * while `PaymentController::getProductStatus()`, `PaymentController::whatsapp()` and
 * `ApiController::ordersave()` asked `$stock <= ($settings['out_of_stock_threshold'] ?? '0')`.
 * `Utility::Setting()` declares that default as `'0'`, so it is `PaymentService` that diverges from
 * the platform's own declaration. Measured on a store that never saved its Stock settings tab, with
 * a product whose `stock_order_status` is `notify_customer`: the relay rail enters the customer
 * "Stock Status" branch and the COD rail does not, **for the same store and the same basket**.
 *
 * **THE DIVERGENCE IS NOT RESOLVED HERE.** `GAP-388`'s remedy column reserves it — *"reconciling
 * them changes notification behaviour on the money path … Needs an owner ruling on which behaviour
 * is intended before either side moves"* — and `CLAUDE.md` §2 puts material changes to stock and
 * business rules in the same place. What this class does instead is make the two readings
 * **NAMED AND FINITE**: `outOfStockThreshold()` is the raw row (`null` when absent, which is what
 * `isset()` tested) and `outOfStockThresholdOrPlatformDefault()` is the declared `'0'`. Every
 * writer now picks one of the two, a sixth cannot invent a third spelling, and the owner's ruling —
 * when it comes — is an edit inside this file rather than a sweep of twenty call sites.
 *
 * The two readings differ **only** when the row is absent, which bounds the population to stores
 * that never saved the tab; `out_of_stock_threshold` is `required` on that panel, so one save
 * leaves the population for good. `Gap388ThresholdReadDivergenceTest` asserts both halves.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NOTES ON FIDELITY, EACH ONE A DECISION RATHER THAN AN ACCIDENT
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 *  - **The thresholds stay STRINGS.** The writers compare `$stock <= $threshold` with an `int` on
 *    the left and the `settings.value` varchar on the right. PHP 8 compares an int to a numeric
 *    string numerically and to a non-numeric string by casting the int to string, so casting to
 *    `int` here would silently change the answer for a merchant who typed a non-numeric threshold.
 *  - **`wants()` compares STRICTLY.** The original `in_array()` was loose, under which a stored
 *    `'[true]'` would have matched *every* token (`'enable_low_stock' == true` is true in PHP 8).
 *    No HTTP post can produce that value — a form submits strings — so no reachable behaviour
 *    changes, and strict is the correct comparison for a set of tokens.
 *  - **The two declared defaults below are COPIES of `Utility::Setting()`'s own**, which is a
 *    duplicated figure, and `CLAUDE.md` §3 says a duplicated figure is only safe if something
 *    checks it. `Gap387StockNotificationShapeTest` and `Gap388ThresholdReadDivergenceTest` each
 *    assert their key's constant against `Utility::Setting(null)`, in both directions. They are
 *    constants rather than a call to that accessor because it reads the database, and this class is
 *    consulted inside the stock loop of every order writer.
 */
final class StockNotificationSettings
{
    public const NOTIFICATION = 'notification';

    public const OUT_OF_STOCK_THRESHOLD = 'out_of_stock_threshold';

    /** `Utility::Setting()`'s own declared default for `notification`. Asserted against it by test. */
    public const NOTIFICATION_DEFAULT = '[]';

    /** `Utility::Setting()`'s own declared default for `out_of_stock_threshold`. Likewise asserted. */
    public const OUT_OF_STOCK_THRESHOLD_DEFAULT = '0';

    /** @param list<mixed> $notifications */
    private function __construct(
        private readonly array $notifications,
        private readonly ?string $outOfStockThreshold,
    ) {
    }

    /**
     * Read a store's settings array — raw `pluck('value', 'name')` or `Utility::Setting()`, either
     * one — without trusting the shape of anything in it.
     *
     * @param array<string, mixed> $settings
     */
    public static function fromStoreSettings(array $settings): self
    {
        return new self(
            self::decodeNotifications($settings[self::NOTIFICATION] ?? null),
            /* `isset()` rather than `array_key_exists()`: the spelling this replaces was
               `isset($settings['out_of_stock_threshold'])`, under which a row holding NULL reads as
               absent, and `?? '0'` behaves the same way. Both call sites keep that reading. */
            isset($settings[self::OUT_OF_STOCK_THRESHOLD])
                ? (string) $settings[self::OUT_OF_STOCK_THRESHOLD]
                : null,
        );
    }

    /**
     * THE LEGACY-SAFE DECODE. Anything that is not a JSON LIST reads as the platform's own declared
     * default, `[]` — *"this store configured no stock notifications"* — which is exactly what the
     * absent row already meant, so a merchant holding a bad shape is treated like one holding none
     * rather than crashing their checkout. Their row is left alone.
     *
     * `json_decode(..., true)` is deliberate: without the associative flag a stored JSON object
     * comes back as a `stdClass`, `!empty()` is true for ANY object -- measured, including an
     * empty `stdClass`, so `'{}'` crashed too -- and the TypeError is back. With it, an object
     * becomes an array and is then refused by the list test instead.
     *
     * @return list<mixed>
     */
    public static function decodeNotifications(mixed $stored): array
    {
        /* Already decoded -- `Utility::Setting()` merges strings, but a caller may hand an array. */
        if (is_array($stored)) {
            return array_is_list($stored) ? $stored : self::declaredDefaultNotifications();
        }

        if (! is_string($stored)) {
            return self::declaredDefaultNotifications();
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) && array_is_list($decoded)
            ? $decoded
            : self::declaredDefaultNotifications();
    }

    /**
     * The platform's declared default for this key, DECODED rather than retyped as `[]`.
     *
     * The constant is a copy of `Utility::Setting()`'s own figure, and `CLAUDE.md` 3 says a
     * duplicated figure is only safe if something checks it. A constant that no code reads is only
     * half-checked: a test can compare it to the platform's table, but nothing would change if it
     * drifted. Decoding it here makes it the value this class actually substitutes, so the test's
     * comparison is load-bearing rather than documentary.
     *
     * The second guard is the safe direction: a constant that stops being a JSON list degrades to
     * "this store configured no stock notifications", never to a crash.
     *
     * @return list<mixed>
     */
    private static function declaredDefaultNotifications(): array
    {
        $default = json_decode(self::NOTIFICATION_DEFAULT, true);

        return is_array($default) && array_is_list($default) ? $default : [];
    }

    /**
     * MAY THIS POSTED VALUE BE STORED? The writer's half of `GAP-387`.
     *
     * A list of strings, which is the only thing `setting/stock_setting.blade.php`'s two
     * `notification[]` checkboxes can post and the only shape `json_encode()` turns into a JSON
     * array. **A SHAPE RULE, NOT A VOCABULARY RULE** — it does not restrict WHICH tokens may be
     * stored, because the readers are correct for any list of strings and narrowing the vocabulary
     * would be a new policy rather than this defect's repair.
     *
     * Two of the refused shapes crash a later checkout and one does not, and the distinction is
     * worth keeping straight: a **non-array** (`'abc'`) and a **non-list array** (`['a' => 'x']`,
     * which `json_encode` emits as `{"a":"x"}`) both decode to a non-array and raise the TypeError.
     * A **nested member** (`[['x']]`) decodes to an array and is harmless at read time; it is
     * refused because the panel's contract is a list of strings, not because it is dangerous.
     */
    public static function isStorableNotificationShape(mixed $posted): bool
    {
        if (! is_array($posted) || ! array_is_list($posted)) {
            return false;
        }

        foreach ($posted as $member) {
            if (! is_string($member)) {
                return false;
            }
        }

        return true;
    }

    /** Does this store want the named stock notification? */
    public function wants(string $notification): bool
    {
        return in_array($notification, $this->notifications, true);
    }

    /** @return list<mixed> */
    public function notifications(): array
    {
        return $this->notifications;
    }

    /**
     * The threshold as the store stored it, or `null` when it has written no row.
     *
     * `GAP-388`: this is `PaymentService::getProductStatus()`'s reading — the one that skips the
     * notification branch entirely for an unconfigured store, and the one that diverges from the
     * platform's own declared default. Callers test it for `null` exactly as they used to test
     * `isset()`. **Do not "simplify" a caller onto the other reading**: that changes which shoppers
     * receive the "Stock Status" e-mail and is reserved to the owner.
     */
    public function outOfStockThreshold(): ?string
    {
        return $this->outOfStockThreshold;
    }

    /**
     * The threshold, falling back to the platform's own declared default of `'0'`.
     *
     * `GAP-388`: this is `PaymentController::getProductStatus()`, `PaymentController::whatsapp()`,
     * `ApiController::ordersave()` and `ApiController::place_order()`'s reading, and it reproduces
     * `Utility::Setting()`'s declaration rather than inventing a policy. `place_order()` reaches it
     * from a bare subscript off a feed that already merges that default, so its behaviour is
     * unchanged by the move. **Do not "simplify" a caller onto the other reading** — same reason,
     * opposite direction.
     */
    public function outOfStockThresholdOrPlatformDefault(): string
    {
        return $this->outOfStockThreshold ?? self::OUT_OF_STOCK_THRESHOLD_DEFAULT;
    }
}
