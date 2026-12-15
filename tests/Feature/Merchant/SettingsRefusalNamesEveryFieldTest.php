<?php

namespace Tests\Feature\Merchant;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * F-validation-errors-lose-the-modal, THE SETTINGS GROUP (9 refusal sites in one file).
 * =================================================================================================
 *
 * The same one-expression repair `CategoryController`,
 * `ValidationRefusalNamesEveryFieldTest` and the content/commerce groups landed:
 *
 *     -  $messages->first()
 *     +  implode(' ', $messages->all())
 *
 * applied to the nine reachable, in-scope refusal sites on `SettingController`. Same flash key,
 * same 302, same JSON shape for the one AJAX site. No validator rule touched, no `fails()` guard
 * created, no refusal target changed.
 *
 * `SettingController:585` is the highest-value site in the whole 213-site census, and the figure
 * was MEASURED by running its rule set: **a first-time email setup produces EIGHT messages and the
 * merchant was shown ONE**, so seven reasons their SMTP config was rejected were discarded. With a
 * password already stored the conditional `secretRule` relaxes and the bag is seven; either way
 * the merchant saw one.
 *
 * ------------------------------------------------------------------------------------------------
 * THE LINE NUMBERS IN THIS DOCBLOCK ARE HISTORICAL AND KEY NOTHING (2026-12-01). They record where
 * each site sat when its bag was MEASURED, which is the part worth keeping. The assertions below
 * are keyed on the handler's NAME, not on a coordinate: see `REPAIRED`. Do not re-point these.
 *
 * ------------------------------------------------------------------------------------------------
 * EVERY BAG SIZE WAS COUNTED BY RUNNING `Validator::make`, NOT BY COUNTING RULE KEYS -- the
 * distinction that made the original census wrong three times. Seven of the nine are OBSERVABLE:
 *
 *   saveEmailSettings             :585   8   (7 with a password already stored)
 *   testSendMail                  :692   8   -- JSON, not a flash; see below
 *   WoocommerceSettings           :1092  2
 *   StockSettings                 :1319  3
 *   whatsapp_notification_setting :1432  2
 *   testSendwhatsappmassage       :1511  2
 *   TwilioSettings                :1667  2
 *
 *  *   shopifySettings               :1160  2   CORRECTED -- first measured as 1 by a parse that
 *                                            stopped at the P1-SEC-06 comment inside the rule
 *                                            array. Driven, it is 2; see inertSites().
 *
 * and ONE IS INERT, carrying exactly one field, so the bag can never hold a second message and the
 * join is byte-identical to `first()` for every possible request:
 *
 *   WhatsappSettings              :1362  1   one field with two rules -- `required` fires on an
 *                                            absent value and `regex` on a present invalid one,
 *                                            never both, so the bag is at most one
 *
 * The inert site still takes the expression, because it is the one that stays correct the moment a
 * rule is added; but this file does NOT pretend they changed behaviour. Its assertion is the
 * BYTE-FOR-BYTE one -- exactly the validator's own message, no separator, no padding -- which is
 * simultaneously the negative control the repair has to survive.
 *
 * ------------------------------------------------------------------------------------------------
 * `:692` IS A JSON RESPONSE, NOT A FLASH, and it was checked before being touched.
 * `testSendMail` answers `response()->json(['is_success' => false, 'message' => ...])`, so the
 * change is to a response payload rather than to session state. It is included because nothing
 * PARSES that field: `resources/views/setting/index.blade.php:541-544` hands it straight to
 * `show_toastr('Error', data.message, 'error')` as display text. It is not the Flutter contract
 * either -- that lives under `app/Http/Controllers/Api/`, which this change does not touch.
 *
 * ------------------------------------------------------------------------------------------------
 * TWO EXCLUSIONS, BOTH MEASURED RATHER THAN ASSUMED.
 *
 * `CookieSettings` BUILDS A VALIDATOR AND NEVER CONSULTS IT. Measured by pairing every
 * `Validator::make(` with the next `fails()`: 12 built, 11 consulted, and the one at :741 has no
 * `fails()` before :860 -- which belongs to `RecaptchaSetting`'s validator at :859. Giving it a
 * guard would start REFUSING posts that succeed today. It carries no refusal site, so it is
 * naturally out of this change; the test below pins it so that stays true.
 *
 * `customMassage` WAS THE SECOND EXCLUSION AND IS NOW REPAIRED -- UPDATED 2026-11-04 (Phase 2.5,
 * owner decision D2). This file previously recorded it as excluded, and recorded WHY: its only
 * live route is `routes/customer.php:188`, inside a group carrying just
 * `[ActiveTheme::class, 'themelanguage']` -- NO `auth`, NO permission -- while `routes/web.php:1066`
 * holds a commented-out route to `StoreController::customMassage`, a method that does not exist in
 * that class. Every sibling handler here is gated on `StoreSettingsAccess::permits()`; that one was
 * gated on nothing, and it writes `settings` rows. Repairing its refusal message first needed the
 * refusal branch to be reachable only by a caller entitled to the screen, which was an
 * authorization change the earlier slice was not authorised to make. It was escalated, and the
 * owner approved it.
 *
 * WHAT CHANGED, AND WHAT THESE ASSERTIONS NOW SAY. The handler gained the same gate as its nine
 * siblings -- `StoreSettingsAccess::permits(auth()->user())`, ahead of `session()->put()`, refusing
 * with `redirect()->back()->with('error', __('Permission denied.'))` -- and, that done, its refusal
 * site took the joined expression with the rest. So:
 *
 *   - the site is a REPAIRED one now, at :1278, and it is in `REPAIRED` below;
 *   - the survivor list in `test_no_first_call_remains_on_a_repaired_handler` is EMPTY;
 *   - `test_custommassage_is_gated_in_the_handler_not_on_its_route` replaces the old
 *     "is untouched and its route really is ungated" case. Its route-middleware half is KEPT and
 *     still asserts no `Authenticate`, because that is now a deliberate record of where the
 *     protection lives rather than a description of a gap.
 *
 * THE OLD DOCBLOCK'S LINE NUMBER WAS WRONG and is corrected here: the `Auth::user()->id` that threw
 * for an anonymous caller sat at :1287, not :1289 (:1289 was `'updated_at' => now()`). It is :1296
 * after the gate. The anonymous 500 is why "no row was written" was already true on that path for
 * the wrong reason, which is recorded in the new suite rather than here.
 *
 * The behaviour is driven -- anonymous, unpermitted staff, owner, permitted staff, cross-tenant,
 * the platform operator, and the two-message refusal -- by
 * `tests/Feature/Security/CustomMassageAuthorizationTest`, which also carries the reasoning for
 * gating in the handler rather than on the route. This file deliberately does NOT add a row to
 * `observableSites()` for it: the other cases here are left exactly as they were.
 */
class SettingsRefusalNamesEveryFieldTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const SOURCE = 'app/Http/Controllers/SettingController.php';

    /**
     * THE TEN REPAIRED HANDLERS, BY NAME, WITH HOW MANY JOINED REFUSALS EACH MUST CARRY.
     *
     * KEYED ON THE SYMBOL SINCE 2026-12-01. This was `line => handler` -- `585 =>
     * 'saveEmailSettings'` and nine more -- and it had already been re-pointed once by hand (the
     * 2026-11-04 note: `customMassage`'s 9-line gate moved five rows down by exactly 9). It was
     * RED on the integration branch when this conversion started, for the same reason again.
     *
     * NOTHING IS LOST BY DROPPING THE LINE, and that was checked rather than assumed. PHP forbids
     * two methods of one name in one class, so within this file a method name identifies a
     * handler exactly as precisely as a coordinate did. What a line gave for free was WHICH SITE
     * inside the handler, and the COUNT keeps it: each of the ten carries exactly one joined
     * refusal (measured), so a handler that gained a second unrepaired site would read 1 where 2
     * is now expected, and a handler whose site was reverted would read 0.
     *
     * The three assertions together are what the old line list asserted:
     *   - this map, per handler, by count;
     *   - `test_the_file_carries_no_eleventh_joined_site`, so a site in an UNNAMED handler is
     *     caught -- the exhaustiveness the enumerated line list used to supply;
     *   - `test_no_first_call_remains_on_a_repaired_handler`, already whole-file, so a reverted
     *     repair is caught wherever it is.
     */
    private const REPAIRED = [
        'saveEmailSettings' => 1,
        'testSendMail' => 1,
        'WoocommerceSettings' => 1,
        'shopifySettings' => 1,
        'customMassage' => 1,
        'StockSettings' => 1,
        'WhatsappSettings' => 1,
        'whatsapp_notification_setting' => 1,
        'testSendwhatsappmassage' => 1,
        'TwilioSettings' => 1,
    ];

    /** The joined expression the repair installed, in one place so the premise and the total agree. */
    private const JOINED = "implode(' ', \$messages->all())";

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant(['language' => 'en']);
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        // Every repaired handler is gated on StoreSettingsAccess::permits(), so the refusal branch
        // is unreachable without the permission. Granting it is what makes these readings about
        // VALIDATION rather than about authorization.
        foreach (['Manage Setting', 'Manage Store Setting'] as $name) {
            $this->grantPermission(User::find($this->merchant->id), $name);
        }

        $this->merchant = User::find($this->merchant->id);
    }

    private function source(): string
    {
        return (string) file_get_contents(base_path(self::SOURCE));
    }

    /** @return array<string, string> handler name => its body, comments removed, by the tokeniser */
    private function handlerBodies(): array
    {
        $bodies = [];

        foreach ($this->methodsIn(self::SOURCE) as $method) {
            $bodies[$method['name']] = $method['body'];
        }

        return $bodies;
    }

    public function test_premise_every_repaired_handler_carries_the_joined_expression(): void
    {
        $bodies = $this->handlerBodies();

        foreach (self::REPAIRED as $handler => $expected) {
            $this->assertArrayHasKey(
                $handler,
                $bodies,
                "{$handler} is no longer a method on " . self::SOURCE . '. A RENAME is a real '
                . 'change to where this finding lives and has to reach this list -- which is '
                . 'exactly what a line number could not tell you.'
            );

            $this->assertSame(
                $expected,
                substr_count($bodies[$handler], self::JOINED),
                "{$handler} must carry exactly {$expected} joined refusal(s). A count of 0 is a "
                . 'reverted repair; a higher count means a second refusal site appeared in this '
                . 'handler and the expectation above has to be re-measured by running its '
                . 'validator, not by reading its rules.'
            );
        }

        // The bodies come from the TOKENISER, so a docblock quoting the joined expression cannot
        // satisfy any of the above. That is not tidiness: this file's own class docblock quotes it
        // twice, and the controller discusses its refusals at length.
        $this->assertStringNotContainsString(
            self::JOINED,
            implode("\n", array_map(
                fn (array $m) => $m['name'],
                $this->methodsIn(self::SOURCE)
            )),
            'premise: a method NAME cannot contain the joined expression, so the count above is '
            . 'over bodies and nothing else'
        );
    }

    /**
     * The exhaustiveness half. The old enumerated line list gave this for free: ten lines, and an
     * eleventh site anywhere produced an eleventh entry the assertion did not expect.
     */
    public function test_the_file_carries_no_eleventh_joined_site(): void
    {
        $bodies = $this->handlerBodies();
        $total = 0;
        $where = [];

        foreach ($bodies as $handler => $body) {
            $here = substr_count($body, self::JOINED);

            if ($here > 0) {
                $total += $here;
                $where[$handler] = $here;
            }
        }

        $this->assertSame(
            array_sum(self::REPAIRED),
            $total,
            'The number of joined refusal sites in ' . self::SOURCE . ' changed. Found: '
            . json_encode($where)
        );

        $found = array_keys($where);
        $named = array_keys(self::REPAIRED);
        sort($found);
        sort($named);

        // SORTED, because `methodsIn()` answers in FILE order and this list is in the order the
        // old line map had. Comparing them unsorted would make a method MOVE within the file
        // read as a change -- which is the line-keyed failure mode wearing a different hat.
        $this->assertSame(
            $named,
            $found,
            'A joined refusal appeared in a handler this inventory does not name, or vanished '
            . 'from one it does. Either way the list above is the thing to update -- after '
            . 'running the handler\'s validator to count its real bag.'
        );
    }

    public function test_no_first_call_remains_on_a_repaired_handler(): void
    {
        // The whole file, so an eleventh site appearing later is caught rather than ignored.
        $lines = explode("\n", $this->source());
        $survivors = [];

        foreach ($lines as $i => $line) {
            if (str_contains($line, '$messages->first()')) {
                $survivors[] = $i + 1;
            }
        }

        // EMPTY SINCE 2026-11-04, and the reason is recorded rather than the entry simply deleted.
        // The one survivor was `customMassage` at :1269, held back because reaching its refusal
        // branch required the authorization gap described in the class docblock. The owner approved
        // the gate (D2), the handler now refuses an anonymous and an unpermitted caller, and the
        // site took the joined expression with the other nine. There is nothing left to exclude.
        $this->assertSame(
            [],
            $survivors,
            'A `$messages->first()` is back in SettingController. Every refusal site in this file '
            . 'is repaired, so a new one is either a new handler that needs the joined expression '
            . 'or a reverted repair. Found at: ' . implode(', ', $survivors)
        );
    }

    public function test_the_dormant_validator_gained_no_fails_guard(): void
    {
        $source = $this->source();

        // 12 built, 11 consulted -- CookieSettings at :741 is the dormant one. Activating it would
        // refuse posts that succeed today, so the COUNTS are pinned, not just its line.
        $this->assertSame(
            12,
            substr_count($source, 'Validator::make('),
            'A validator was added or removed; re-measure which one is dormant before trusting '
            . 'the fails() count below.'
        );
        $this->assertSame(
            11,
            substr_count($source, 'fails()'),
            'A fails() guard was added or removed. If a dormant validator gained one, posts that '
            . 'succeed today would start being refused.'
        );
    }

    /**
     * REPLACES `test_custommassage_is_untouched_and_its_route_really_is_ungated` (2026-11-04).
     *
     * Both of that case's claims were overtaken by owner decision D2: the site is no longer
     * untouched, and the writer is no longer ungated. What is still true -- and is now a deliberate
     * record rather than a gap -- is that the protection sits in the HANDLER and not on the route.
     * This case asserts that pair, so the arrangement cannot be mistaken for an oversight again:
     * the gate expression is in the handler, and the route still carries no `Authenticate`.
     *
     * The refusal itself is DRIVEN, over the real route, by
     * `tests/Feature/Security/CustomMassageAuthorizationTest`; a source assertion alone would pass
     * for a handler that never runs.
     */
    public function test_custommassage_is_gated_in_the_handler_not_on_its_route(): void
    {
        // THE HANDLER'S OWN BODY, CUT BY THE TOKENISER (2026-12-01). This was
        // `array_slice($lines, 1254, 12)` -- a 12-line window from a hard-coded offset -- and it
        // was RED on the integration branch, the window having drifted onto an array of settings
        // keys. Two things change by cutting the method instead:
        //
        //   - the window cannot drift, and a RENAME of the handler now fails loudly where a
        //     moved line failed confusingly;
        //   - comments are gone, so the gate expression cannot be satisfied by the handler's own
        //     docblock discussing it. The old window INCLUDED the six comment lines above the
        //     gate, and those lines name `StoreSettingsAccess` and `CustomMassageAuthorizationTest`
        //     in prose. That is CLAUDE.md's census-satisfied-by-prose hazard, and the old window
        //     was one line of drift away from passing on it.
        $bodies = $this->handlerBodies();

        $this->assertArrayHasKey(
            'customMassage',
            $bodies,
            'premise: customMassage is still a method on ' . self::SOURCE
        );

        $handler = $bodies['customMassage'];

        $this->assertStringContainsString(
            'StoreSettingsAccess::permits(auth()->user())',
            $handler,
            'customMassage lost its authorization gate. Any authenticated web user -- staff with '
            . 'no Settings permission included -- can then overwrite their store WhatsApp template.'
        );
        $this->assertStringContainsString(
            "__('Permission denied.')",
            $handler,
            'customMassage must refuse the way its nine siblings do: a redirect carrying the '
            . '`Permission denied.` flash, never a 401 (the Flutter app force-logs-out on any 401).'
        );

        /*
         * AND THE GATE IS AHEAD OF THE WRITE -- ASSERTED, NOT IMPLIED.
         *
         * The 12-line window used to imply this: a gate below line 12 of the method would have
         * fallen outside it. That was an accident of the window's length, not a claim, and it
         * disappears with the window. The claim it stood for is real and is worth keeping, so it
         * is written down: a permission check AFTER `session()->put()` would already have let an
         * unpermitted caller change the merchant's settings tab, and after the `updateOrCreate`
         * loop it would be no gate at all.
         */
        $gateAt = strpos($handler, 'StoreSettingsAccess::permits(auth()->user())');
        $writeAt = strpos($handler, 'session()->put(');

        $this->assertNotFalse($writeAt, 'premise: customMassage still writes the settings tab');
        $this->assertLessThan(
            $writeAt,
            $gateAt,
            'customMassage\'s authorization gate must come BEFORE its first write. A gate below '
            . 'the write refuses nothing the write already did.'
        );

        $route = collect(Route::getRoutes())->first(
            fn ($r) => str_contains((string) $r->getActionName(), 'SettingController@customMassage')
        );

        $this->assertNotNull($route, 'premise: customMassage is routed somewhere');

        $middleware = app('router')->gatherRouteMiddleware($route);
        $flat = implode('|', array_map(fn ($m) => is_string($m) ? $m : get_debug_type($m), $middleware));

        $this->assertStringNotContainsString(
            'Authenticate',
            $flat,
            'customMassage has gained route-level auth. That is a TIGHTENING, not a defect -- but '
            . 'it means this record is stale: update it, and check the storefront group in '
            . 'routes/customer.php was not changed for every {storeSlug?} path along with it.'
        );
    }

    /**
     * @dataProvider observableSites
     */
    public function test_an_observable_refusal_names_every_failing_field(
        string $routeName,
        int $atLeast,
        array $payload = []
    ): void {
        $response = $this->actingAs($this->merchant)->post(route($routeName), $payload);

        $flash = (string) (session('error') ?? '');

        if ($flash === '') {
            // The JSON site answers a payload rather than a flash.
            $payload = $response->json();
            $flash = (string) ($payload['message'] ?? '');
            $this->assertNotSame('', $flash, "{$routeName} produced neither a flash nor a JSON message");
        }

        // A joined bag contains more than one sentence. Counting terminal periods is the cheapest
        // honest proxy and it is why `$atLeast` is a floor rather than an equality: the exact bag
        // depends on what is already stored for the conditional secret rules.
        $sentences = preg_match_all('/\.(\s|$)/', $flash);

        $this->assertGreaterThanOrEqual(
            $atLeast,
            $sentences,
            "{$routeName} should name at least {$atLeast} failing fields; it said: {$flash}"
        );
    }

    /**
     * FOUR OF THE NINE VALIDATORS ARE CONDITIONAL, and a payload of `[]` does not reach them --
     * measured, not assumed. `WoocommerceSettings`, `shopifySettings`, `WhatsappSettings` and
     * `TwilioSettings` each wrap their validator in
     * `if (isset($request->X_setting_enabled) && ... == 'on')`, so an empty post skips validation
     * entirely and the handler answers with NO error at all. A test that posted `[]` to those four
     * would fail for the wrong reason -- or, had it asserted the absence of an error, would have
     * passed vacuously, which is the fourth of this project's recorded ways a test lies.
     *
     * So every row below carries exactly the payload that reaches its validator and nothing more.
     */
    public static function observableSites(): array
    {
        return [
            'email settings (the 8-field panel)' => ['email.settings', 2, []],
            'test send mail (JSON)' => ['test.send.mail', 2, []],
            'stock settings' => ['stock.settings', 2, []],
            'whatsapp notification' => ['whatsapp-notification', 2, []],
            'whatsapp send message' => ['whatsapp.send.massage', 2, []],
            'woocommerce settings (conditional)' => [
                'woocommerce.settings', 2, ['woocommerce_setting_enabled' => 'on'],
            ],
            'twilio settings (conditional)' => [
                'twilio.settings', 2, ['twilio_setting_enabled' => 'on'],
            ],
            'shopify settings (conditional)' => [
                'shopify.settings', 2, ['shopify_setting_enabled' => 'on'],
            ],
        ];
    }

    /**
     * @dataProvider inertSites
     */
    public function test_an_inert_refusal_is_byte_for_byte_one_message(
        string $routeName,
        array $payload
    ): void {
        $this->actingAs($this->merchant)->post(route($routeName), $payload);

        $flash = (string) (session('error') ?? '');

        $this->assertNotSame('', $flash, "{$routeName} should still refuse an empty post");

        // ONE sentence, and no separator padding. This is the negative control: a join over a
        // one-message bag must be indistinguishable from first().
        $this->assertSame(
            trim($flash),
            $flash,
            "{$routeName} gained leading or trailing whitespace from the join: '{$flash}'"
        );
        $this->assertSame(
            1,
            preg_match_all('/\.(\s|$)/', $flash),
            "{$routeName} is a one-field validator, so its refusal must stay a single message; "
            . "it said: {$flash}"
        );
    }

    /**
     * ONE INERT SITE, NOT TWO -- AND THIS TEST IS WHAT CORRECTED THAT.
     *
     * `shopifySettings` was classified inert from a scratch measurement that parsed the rule array
     * out of the source between the validator and the refusal line. The P1-SEC-06 comment block
     * sits inside that array, and the parse took only the first rule, so the bag read as 1. Driven
     * for real, it is 2: "The shopify store url field is required. The shopify access token field
     * is required." It is now in `observableSites()` where it belongs.
     *
     * That is the fifth census error this round found by RUNNING the thing rather than reading it,
     * and the only one caught by a test instead of by inspection -- which is the argument for
     * driving every site rather than trusting a classification.
     *
     * `WhatsappSettings` really is inert: one field, `['required', 'regex:...]`, where `required`
     * fires on an absent value and `regex` on a present invalid one, never both.
     */
    public static function inertSites(): array
    {
        return [
            'whatsapp settings' => ['whatsapp.settings', ['whatsapp_setting_enabled' => 'on']],
        ];
    }

    public function test_a_valid_post_still_succeeds_on_a_repaired_screen(): void
    {
        // The positive control: the repair must not change whether a post is ACCEPTED, only which
        // message a refusal carries.
        // The three rules are low_stock_threshold, out_of_stock_threshold and `notification`,
        // read from the validator rather than guessed -- my first attempt invented a third field
        // and the control failed because the POST was genuinely refused.
        //
        // `notification` WAS `'on'` HERE AND THAT WAS NEVER A SHAPE THE PANEL POSTS. GAP-387 gave
        // this key a shape rule -- a list of strings, which is all its two `notification[]`
        // checkboxes can send -- and a bare scalar is now refused, because stored as `'"on"'` it
        // made every later reader of the key raise a TypeError inside the order writers' stock
        // loop: HTTP 500, no order, the unit gone from `product_stock`. So the fixture is corrected
        // to the shape `setting/stock_setting.blade.php` actually submits. The control's CLAIM is
        // unchanged: a valid post is still accepted and still writes its rows.
        $response = $this->actingAs($this->merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '5',
            'out_of_stock_threshold' => '0',
            'notification' => ['enable_low_stock'],
        ]);

        $response->assertRedirect();
        $this->assertNull(
            session('error'),
            'A valid stock-settings post was refused: ' . (string) session('error')
        );
        $this->assertNotNull(
            Setting::withoutGlobalScopes()
                ->where('store_id', $this->store->id)
                ->where('name', 'low_stock_threshold')
                ->first(),
            'The valid post should have written its setting row.'
        );
    }
}
