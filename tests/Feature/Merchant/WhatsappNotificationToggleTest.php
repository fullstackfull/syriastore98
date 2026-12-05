<?php

namespace Tests\Feature\Merchant;

use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-526` — THE WHATSAPP NOTIFICATION SWITCHES ANSWERED 500 AND SAVED NOTHING, AND THE CAUSE IS
 * THE SAME SHAPE AS `GAP-524` AND `GAP-525`: A CLIENT SENDING THE SERVER SOMETHING IT CANNOT READ.
 * =================================================================================================
 *
 * `setting/whatsapp_notify_setting.blade.php` draws one switch per `WhatsappMessage` row, and
 * `setting/index.blade.php:559` toggles it with
 *
 *     var notification_id = $(this).attr('id');
 *
 * The view renders `:id="'whatsapp-notify-' . $notification->id"` — a PREFIXED id, which it has
 * because a bare numeric id is not a usable `for` target and would not be unique on a panel that
 * also carries two text inputs. So the browser sends `notification_id=whatsapp-notify-5`, and
 * `SettingController::whatsapp_notification()` reads it as a row id:
 *
 *     $WhatsappMessage = WhatsappMessage::where('user_id', $usr->id)
 *         ->where('id', $request->notification_id)->first();
 *     $WhatsappMessage->is_active = $request->status;    // ← null, every single time
 *
 * **THREE DEFECTS, AND ONLY ONE OF THEM IS THE MISMATCH.**
 *
 *   1. **THE CLIENT SENDS A DOM ID WHERE THE SERVER WANTS A ROW ID.** Every toggle, for every
 *      merchant, on a panel whose switches are the whole point of the tab.
 *
 *   2. **THE HANDLER DEREFERENCES NULL ON CALLER-SUPPLIED INPUT**, so it answers **HTTP 500** for
 *      any `notification_id` that does not match — a missing one, a garbage one, another store's
 *      row. Fixing only the client would leave that reachable by anyone who can call the route, and
 *      it is a GET. The `success` branch of the page's own `$.ajax` then shows
 *      *"Something went wrong"*, so a merchant saw a red toast and no explanation of what for.
 *
 *   3. **THERE IS NO STORE PREDICATE.** `WhatsappMessage` uses `HasFactory, Cachable` and NOTHING
 *      ELSE — no `BelongsToStore` — and it is absent from `config/tenancy.php`'s `scoped_models`,
 *      so it adds **no** predicate for any principal; `CLAUDE.md` insists on both halves of that
 *      check for exactly this reason. `where('user_id', $usr->id)` is the only narrowing, and a
 *      merchant who owns rows in two of their own stores could therefore flip the OTHER store's
 *      notification from the panel of the one they are in. The `store_id` column exists and the
 *      rows carry it; nothing read it.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY THIS IS A GUIDANCE SLICE'S WORK AND NOT A DETOUR.** `DeferredChoiceGuidanceTest` declares
 * `Send a WhatsApp message when` OPEN with the reason *"the switches answer HTTP 500 and save
 * nothing; an instruction for a control that does not work is a false statement"* — the same
 * disposition `storage_setting` and `display_tax_option` carry. The item cannot be closed by
 * writing a sentence, because the sentence would be false. It is closed by making the control
 * work, and only then instructing it. That ordering is the whole method: the previous pass's own
 * false sentence was caught by its own test, which is why the reasons are now properties of the
 * code rather than of the time available.
 *
 * **WHAT IS NOT CHANGED:** the default stays OFF. These switches never saved, so every row's
 * `is_active` is 0 for every merchant; after this, turning one on takes a deliberate toggle and
 * configured credentials. No merchant's messaging behaviour changes by itself.
 */
final class WhatsappNotificationToggleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const VIEW = 'resources/views/setting/whatsapp_notify_setting.blade.php';

    private const DRIVER = 'resources/views/setting/index.blade.php';

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        Cache::flush();
    }

    private function notification(string $name = 'Order Placed', ?int $storeId = null, ?int $userId = null): WhatsappMessage
    {
        return WhatsappMessage::create([
            'name' => $name,
            'from' => 'order',
            'user_id' => $userId ?? $this->merchant->id,
            'is_active' => 0,
            'store_id' => $storeId ?? $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
    }

    /** The WhatsApp panel as the settings screen fetches it. */
    private function panel(): string
    {
        $response = $this->actingAs(User::find($this->merchant->id))
            ->post('/setting-form', ['tab_type' => 'whatsapp_notify_setting']);

        $this->assertSame(200, $response->getStatusCode(),
            'the WhatsApp panel did not render, so every assertion about it would be vacuous');

        $json = json_decode($response->getContent(), true);

        $this->assertTrue((bool) ($json['is_success'] ?? false),
            'the panel came back as a refusal: ' . ($json['msg'] ?? ''));

        return (string) ($json['data']['content'] ?? '');
    }

    private function toggle(string $notificationId, int $status = 1)
    {
        return $this->actingAs(User::find($this->merchant->id))
            ->get('/update-whatsapp-notification?status=' . $status
                . '&notification_id=' . urlencode($notificationId));
    }

    private function storedState(int $id): ?int
    {
        $row = WhatsappMessage::withoutGlobalScopes()->find($id);

        return $row === null ? null : (int) $row->is_active;
    }

    // =============================================================================================
    //  1. THE DEFECT, DRIVEN THROUGH THE ID THE PAGE REALLY RENDERS
    // =============================================================================================

    public function test_the_switch_the_page_renders_actually_saves(): void
    {
        $row = $this->notification();
        $html = $this->panel();

        preg_match_all('/id="(whatsapp-notify-[^"]+)"/', $html, $ids);

        /* THE PREMISE. Without a rendered switch this whole file would be measuring nothing, and a
           panel that rendered none would make every assertion below vacuously true. */
        $this->assertNotEmpty($ids[1], 'the WhatsApp panel rendered no switch at all');

        $domId = $ids[1][0];

        $this->assertNotSame((string) $row->id, $domId,
            'the rendered id is the bare row id now. That removes the mismatch by removing the '
            . 'accessible id, which is the wrong direction: a numeric `for` target is not unique on '
            . 'this panel. Re-read the view before relaxing this.');

        /* WHAT THE BROWSER SENDS, exactly: the page's own handler reads `$(this).attr('id')` — so
           the request below is the one a merchant's click really makes, not a tidied version. */
        $sent = $this->notificationIdTheBrowserSends($html, $domId);

        $response = $this->toggle($sent);

        $this->assertNotSame(500, $response->getStatusCode(),
            'toggling a WhatsApp notification still answers HTTP 500 for the value the page sends');

        $this->assertSame(1, $this->storedState((int) $row->id),
            'the toggle did not save. The switch is the whole point of this tab, and until it saves '
            . 'its group cannot carry an instruction without the instruction being false.');

        /* AND BACK OFF AGAIN, so "it writes 1 unconditionally" cannot satisfy the case above. */
        $this->toggle($sent, 0);

        $this->assertSame(0, $this->storedState((int) $row->id),
            'the switch turns on and will not turn off');
    }

    /**
     * The value the page's own JavaScript puts in `notification_id`, derived from the rendered
     * markup rather than assumed.
     *
     * Reading it out of the page is the point: if the view and the driver are ever made to agree by
     * changing WHICH attribute is sent, this helper follows them, and the case above keeps
     * measuring the real request instead of a historical one.
     */
    private function notificationIdTheBrowserSends(string $html, string $domId): string
    {
        $driver = $this->sourceWithoutComments(self::DRIVER);

        $this->assertStringContainsString(".on('change', '.whatsapp-notification'", $driver,
            'the WhatsApp toggle is no longer driven from setting/index.blade.php, so this file is '
            . 'reading the wrong client');

        if (preg_match('/notification_id\s*=\s*\$\(this\)\.attr\(\'([a-z-]+)\'\)/', $driver, $m)) {
            $attribute = $m[1];
        } else {
            $this->fail('the toggle no longer reads a single attribute for `notification_id`; read '
                . "the driver and update this helper.\n" . $this->whatsappHandlerSnippet($driver));
        }

        if ($attribute === 'id') {
            return $domId;
        }

        /* Any other attribute: read it off the switch the panel rendered. */
        $this->assertSame(1, preg_match(
            '/<input[^>]*id="' . preg_quote($domId, '/') . '"[^>]*>/', $html, $tag),
            'the rendered switch tag could not be found');

        $this->assertSame(1, preg_match(
            '/\b' . preg_quote($attribute, '/') . '="([^"]*)"/', $tag[0], $value),
            "the driver sends the `{$attribute}` attribute and the rendered switch has none:\n"
            . $tag[0]);

        return $value[1];
    }

    private function whatsappHandlerSnippet(string $driver): string
    {
        $at = strpos($driver, ".on('change', '.whatsapp-notification'");

        return $at === false ? '' : substr($driver, $at, 420);
    }

    // =============================================================================================
    //  2. THE HANDLER DOES NOT 500 ON ANYTHING A CALLER CAN SEND
    // =============================================================================================

    /**
     * @dataProvider unmatchableIdProvider
     */
    public function test_an_unmatchable_notification_id_is_refused_rather_than_crashing(string $label, string $value): void
    {
        $row = $this->notification();

        $response = $this->toggle($value);

        $this->assertNotSame(500, $response->getStatusCode(), sprintf(
            '%s produced HTTP 500. The handler assigns to the result of `->first()` without '
            . 'checking it, so any value that matches no row is an unhandled error on a GET route.',
            $label));

        $this->assertSame(0, $this->storedState((int) $row->id),
            $label . ' changed a row it does not name');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unmatchableIdProvider(): array
    {
        return [
            'the prefixed DOM id' => ['the prefixed DOM id', 'whatsapp-notify-1'],
            'a non-numeric string' => ['a non-numeric string', 'not-an-id'],
            'an id no row has' => ['an id no row has', '99999999'],
            'an empty value' => ['an empty value', ''],
        ];
    }

    public function test_a_missing_notification_id_is_refused_rather_than_crashing(): void
    {
        $row = $this->notification();

        $response = $this->actingAs(User::find($this->merchant->id))
            ->get('/update-whatsapp-notification?status=1');

        $this->assertNotSame(500, $response->getStatusCode(),
            'omitting `notification_id` altogether is an unhandled error');
        $this->assertSame(0, $this->storedState((int) $row->id));
    }

    // =============================================================================================
    //  3. THE STORE PREDICATE
    // =============================================================================================

    /**
     * A ROW OF THE CALLER'S OWN, IN A STORE THEY ARE NOT IN, IS NOT TOGGLED.
     *
     * `WhatsappMessage` carries no `BelongsToStore` and is absent from `scoped_models`, so nothing
     * narrows this but the predicate in the handler. The row is the SAME `user_id` on purpose: a
     * test that used a different user would pass on the `user_id` clause that was already there and
     * would prove nothing about the store.
     */
    public function test_a_row_in_another_of_the_callers_own_stores_is_not_toggled(): void
    {
        $other = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $foreign = $this->notification('Order Shipped', (int) $other->id);

        $response = $this->toggle((string) $foreign->id);

        $this->assertNotSame(500, $response->getStatusCode(),
            'refusing a foreign row must be a refusal, not a crash');

        $this->assertSame(0, $this->storedState((int) $foreign->id),
            'a notification belonging to another of the merchant\'s stores was toggled from this '
            . "store's panel. `WhatsappMessage` adds no global predicate, so the handler's own "
            . 'predicate is the only thing standing here.');
    }

    public function test_the_handler_names_the_store_in_its_lookup(): void
    {
        /* COMMENTS STRIPPED: the fix's own docblock quotes the unscoped query while explaining why
           it was wrong, and CLAUDE.md records eight censuses satisfied — or broken — by prose about
           the thing they measure. */
        $source = $this->sourceWithoutComments('app/Http/Controllers/SettingController.php');

        $at = strpos($source, 'public function whatsapp_notification(');
        $this->assertNotFalse($at, 'the handler is gone or renamed');

        $body = substr($source, $at, 1200);

        $this->assertStringContainsString('getCurrentStore()', $body,
            'the WhatsApp toggle handler does not mention the current store, so its lookup is not '
            . 'store-scoped and the row it finds is whichever one matches the id');
    }

    // =============================================================================================
    //  4. AND THE OTHER PRINCIPALS ARE UNCHANGED
    // =============================================================================================

    public function test_a_staff_user_is_still_refused(): void
    {
        /* The handler's `type` test is the authorization here, and this change must not widen it.
           A staff user's `type` is their role name, so neither branch of the operator/owner test
           matches and the redirect is the shipped behaviour. */
        $row = $this->notification();

        $staff = $this->makeMerchant(['type' => 'staff', 'created_by' => $this->merchant->id]);
        $staff->current_store = $this->store->id;
        $staff->save();

        $response = $this->actingAs(User::find($staff->id))
            ->get('/update-whatsapp-notification?status=1&notification_id=' . $row->id);

        $this->assertNotSame(200, $response->getStatusCode(),
            'a staff user now reaches the WhatsApp toggle, which widens who may change a store\'s '
            . 'messaging — not this slice\'s call');
        $this->assertSame(0, $this->storedState((int) $row->id));
    }

    public function test_a_guest_is_refused(): void
    {
        $row = $this->notification();

        $response = $this->get('/update-whatsapp-notification?status=1&notification_id=' . $row->id);

        $this->assertNotSame(200, $response->getStatusCode(), 'a guest reached the toggle');
        $this->assertSame(0, $this->storedState((int) $row->id));
    }

    // =============================================================================================
    //  5. STATUS IS A FLAG, NOT WHATEVER ARRIVES
    // =============================================================================================

    /**
     * @dataProvider nonFlagStatusProvider
     */
    public function test_the_stored_state_is_a_flag_whatever_the_request_says(string $status): void
    {
        $row = $this->notification();
        $html = $this->panel();

        preg_match_all('/id="(whatsapp-notify-[^"]+)"/', $html, $ids);
        $sent = $this->notificationIdTheBrowserSends($html, $ids[1][0]);

        $this->actingAs(User::find($this->merchant->id))
            ->get('/update-whatsapp-notification?status=' . urlencode($status)
                . '&notification_id=' . urlencode($sent));

        $stored = $this->storedState((int) $row->id);

        $this->assertContains($stored, [0, 1], sprintf(
            '`is_active` is %s after `status=%s`. The column is a flag and the value is the '
            . "caller's, so the handler must normalise it rather than write it through.",
            var_export($stored, true), $status));
    }

    /**
     * `7` IS THE ONE THAT BITES, AND IT IS IN THIS LIST BECAUSE A MUTATION SURVIVED WITHOUT IT.
     *
     * Removing the normalisation and driving only `status=banana` left this case GREEN: SQLite
     * stores the text and `(int) 'banana'` is 0, which is in range by accident. `status=7` is
     * stored as 7 on either engine, so it is the value that distinguishes a normalised flag from a
     * written-through request. `CLAUDE.md`'s rule about SQLite affinity hiding real defects, met
     * inside a mutation check rather than in production.
     *
     * @return array<string, array{0: string}>
     */
    public static function nonFlagStatusProvider(): array
    {
        return [
            'a number outside the flag' => ['7'],
            'a non-numeric string' => ['banana'],
            'a negative number' => ['-1'],
        ];
    }

    // =============================================================================================
    //  6. THE ONE CLAIM THIS ENGINE CANNOT DRIVE
    // =============================================================================================

    /**
     * THE ID IS VALIDATED AS DIGITS, AND THIS IS A SOURCE ASSERTION ON PURPOSE BECAUSE **SQLITE
     * CANNOT SHOW THE DEFECT IT PREVENTS.**
     *
     * `where('id', $value)` compares a string with an INTEGER column. SQLite's type affinity
     * returns nothing for `'5abc'`; **MySQL casts the string and matches row 5** — so the handler
     * would act on a row the caller did not name. The suite runs on SQLite `:memory:`
     * (`phpunit.xml`), so removing the `ctype_digit()` guard leaves every case in this file green:
     * MEASURED, as a surviving mutant, which is why this case exists at all rather than being
     * assumed unnecessary.
     *
     * `CLAUDE.md` §3 asks for evidence that cannot live in the suite to go in
     * `tests/Support/Security/bin/` as an executable script stating its own preconditions. **NO
     * MYSQL IS AVAILABLE IN THIS CONTAINER**, so nothing is claimed to have been run against one:
     * the guard is pinned structurally here, the residual is stated, and it is raised as
     * `GAP-527` rather than quietly dropped. A source census is the weaker instrument and saying so
     * is the point; it is still better than a mutant nothing catches.
     */
    public function test_the_id_is_validated_as_digits_because_mysql_would_coerce_it(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/SettingController.php');

        $at = strpos($source, 'public function whatsapp_notification(');
        $this->assertNotFalse($at, 'the handler is gone or renamed');

        $body = substr($source, $at, 1600);

        $this->assertStringContainsString('ctype_digit', $body,
            'the WhatsApp toggle no longer refuses a non-digit `notification_id`. On MySQL '
            . "`where('id', '5abc')` CASTS the string and matches row 5, so the handler would act "
            . 'on a row the caller did not name. SQLite cannot show this, so nothing else in this '
            . 'file will fail when the guard goes -- measured as a surviving mutant.');

        /* AND THE LOOKUP TAKES THE CAST VALUE, so the guard is not decorative: a validated string
           passed through as a string would still be an engine-dependent comparison. */
        $this->assertMatchesRegularExpression("~->where\('id',\s*\(int\)~", $body,
            'the id is validated and then passed to the query as a string anyway, which leaves the '
            . 'comparison engine-dependent for the value it just checked');
    }
}
