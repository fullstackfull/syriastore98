<?php

namespace Tests\Feature\Merchant;

use App\Models\Setting;
use App\Models\User;
use App\Models\Utility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-530 / J182 — THE STORAGE TAB IS THE PLATFORM'S, AND A MERCHANT'S COPY OF IT DID NOTHING.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (`J182`): "Storage infrastructure is platform-managed under the
 * currently approved architecture. Remove misleading merchant-facing infrastructure controls that
 * have no actual effect. Preserve existing stored files and platform storage settings. Do not
 * expose operator cloud credentials."
 *
 * WHY THE CONTROLS HAD NO EFFECT, MEASURED AND NOT INFERRED. `Utility::upload_file()` resolves the
 * driver from `Setting::where('created_by', 1)` — the PLATFORM OPERATOR's rows, with **no store
 * predicate** — and so do `jsonUpload_file()` and `helper.php`'s `getAdminAllSetting()`-fed twin.
 * A merchant's own `storage_setting` row is stamped with their own tenant root
 * (`App\Services\SettingOwnership::keep()`, P1-SEC-67c, which exists precisely so a merchant's row
 * CANNOT enter that pool), so it is read by nothing. A merchant selecting "AWS S3" and typing a
 * bucket name changed where exactly zero files went.
 *
 * SO THE FIX IS A REMOVAL, NOT A REWIRING, and the shape is the one P1-SEC-19 already used for
 * `chat_gpt_setting`: `settingForm()` refuses the panel to anyone whose `users.type` is not
 * `super admin`, and the writer refuses the same principal. The operator keeps every control,
 * because for the operator they are the real thing.
 *
 * WHAT IS *NOT* DONE, BECAUSE THE RULING FORBIDS IT:
 *
 *   - no stored file is moved, deleted or re-pathed. `test_no_stored_upload_moves_and_the_disk_is_
 *     unchanged` drives a real upload through `Utility::upload_file()` with a merchant's `s3` row
 *     in place and asserts it still lands on the local `theme` disk — the same answer as before
 *     the change, because the resolution was never reading that row;
 *   - no `settings` row is deleted. A merchant who already saved the tab keeps their rows; they
 *     are simply no longer writable or displayable from the merchant panel. Deleting data is the
 *     owner's call and this is not it;
 *   - the operator's `storage_setting`, `s3_*` and `wasabi_*` rows are untouched;
 *   - no credential reaches a non-operator. The refusal body is asserted to carry none.
 *
 * THE FOLLOW-UP THE BRIEF NAMED, SETTLED HERE RATHER THAN CARRIED. `Utility::upload_file()`'s first
 * statement is `$store_id = getCurrentStore() ?? 1`, and `getCurrentStore()` reads the DEFAULT
 * (`web`) guard, so it is null for a shopper. The open question was whether a shopper-reachable
 * caller is therefore priced into the wrong store. It is not, and the reason is cheaper than any
 * reachability census: **`$store_id` is assigned and never read again anywhere in the method.** The
 * variable is dead, so no principal's answer to `getCurrentStore()` can reach anything. Pinned by
 * `test_the_dead_store_id_in_upload_file_is_still_dead` so that a future change which starts USING
 * it has to think about the shopper case instead of inheriting a silent `?? 1`. The line itself is
 * deliberately NOT deleted: `app/Models/Utility.php` is cited by three line-keyed inventories
 * (`CLAUDE.md` §6b) and a tidy-up there is a cascade, not a cleanup.
 */
class StorageSettingsArePlatformManagedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** Every setting name the storage tab writes. The removal must write none of them for a merchant. */
    private const STORAGE_NAMES = [
        'storage_setting',
        'local_storage_validation', 'local_storage_max_upload_size',
        's3_key', 's3_secret', 's3_region', 's3_bucket', 's3_url', 's3_endpoint',
        's3_max_upload_size', 's3_storage_validation',
        'wasabi_key', 'wasabi_secret', 'wasabi_region', 'wasabi_bucket', 'wasabi_url',
        'wasabi_root', 'wasabi_max_upload_size', 'wasabi_storage_validation',
    ];

    /**
     * The credential VALUES planted on the operator's rows. Each is distinctive, so a leak into any
     * merchant-facing byte is found by searching for the value rather than for the field name — a
     * field name appears in the markup legitimately, a secret value never does.
     */
    private const OPERATOR_CREDENTIALS = [
        's3_key' => 'AKIA-OPERATOR-KEY-J182',
        's3_secret' => 'operator-s3-secret-J182',
        'wasabi_key' => 'WASABI-OPERATOR-KEY-J182',
        'wasabi_secret' => 'operator-wasabi-secret-J182',
    ];

    private User $merchant;

    private ?User $operator = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        /*
         * THE OPERATOR POOL IS LITERALLY `created_by = 1`, SO THE MERCHANT MUST NOT BE USER 1.
         *
         * MEASURED, and it cost this file a false reading before it was fixed: with `makeTenant()`
         * called first the merchant IS user 1 under `RefreshDatabase`, and `makeMerchant()` also
         * sets `created_by => 1` — so the merchant's own `storage_setting` row landed in the pool
         * `Utility::upload_file()` reads, the probe upload resolved `s3` from it and failed on an
         * "Undefined array key s3_region". Four numbers that are different in production ("the
         * pool", "user 1", "the merchant", "the merchant's creator") had collapsed into one.
         * `CLAUDE.md` §3 trap 15 is this exact shape. The operator is created FIRST so that it
         * holds id 1, which is what production has.
         */
        $this->operator = User::factory()->create([
            'type' => 'super admin',
            'created_by' => null,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);

        [$merchant] = $this->makeTenant();
        $this->merchant = $this->grantSettingsPermission($merchant);

        $this->operator->current_store = $this->merchant->current_store;
        $this->operator->save();

        Cache::flush();
    }

    /**
     * PREMISE: the four ids this file depends on are four different numbers.
     *
     * Without this the upload probe and the "platform rows untouched" cases can pass because the
     * merchant IS the pool rather than because the resolution ignores them.
     */
    public function test_premise_the_merchant_is_not_the_operator_and_not_user_one(): void
    {
        $this->assertSame(1, (int) $this->operatorUser()->id,
            'the fixture operator is not user 1, so planting rows at `created_by = 1` is not '
            . 'planting the platform pool that Utility::upload_file() reads.');
        $this->assertNotSame(1, (int) $this->merchant->id,
            'the fixture merchant is user 1, so their own settings rows land in the operator pool '
            . 'and every "the merchant cannot steer the disk" assertion here is vacuous.');
        $this->assertNotSame((int) $this->operatorUser()->id, (int) $this->merchant->id);
    }

    /* =============================================================== premises ================= */

    /**
     * PREMISE: the merchant really does hold the screen's own permission.
     *
     * Without this the refusals below could be the P1-SEC-18 permission gate answering first, and
     * every assertion in this file would be about a principal the panel was never open to —
     * `CLAUDE.md` §3 trap 3, and the exact reason a 403 has to be keyed on its REASON.
     */
    public function test_premise_the_merchant_holds_the_settings_permission(): void
    {
        $merchant = User::find($this->merchant->id);

        $this->assertTrue($merchant->isAbleTo(\App\Services\StoreSettingsAccess::PERMISSION),
            'the fixture merchant does not hold `Manage Setting`, so a refusal below would be the '
            . 'permission gate rather than the platform-managed rule.');

        $this->assertTrue(\App\Services\StoreSettingsAccess::permits($merchant),
            'StoreSettingsAccess::permits() refuses the fixture merchant, so settingForm() would '
            . 'refuse them before reaching the storage branch at all.');
    }

    /**
     * PREMISE: the panel still renders, for the principal it is now for.
     *
     * A removal that broke the tab for EVERYBODY would satisfy every merchant-side refusal here and
     * would be a regression, not a fix. The ruling says "Preserve ... platform storage settings".
     */
    public function test_premise_the_operator_still_gets_the_whole_storage_panel(): void
    {
        $html = $this->panelAsOperator();

        foreach (['storage_setting_local', 'storage_setting_s3', 'storage_setting_wasabi',
            'local_storage_validation', 's3_storage_validation', 'wasabi_storage_validation',
            's3_key', 's3_bucket', 'wasabi_key', 'wasabi_bucket'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html,
                'the storage panel no longer renders ' . $id . ' for the platform operator, so '
                . 'the removal took the control away from the principal it belongs to.');
        }
    }

    /**
     * PREMISE: the NAV already agrees, so the nav and the handler cannot drift apart.
     *
     * `setting/index.blade.php` renders the Storage tab button inside
     * `@if (auth()->user()->type == 'super admin')`. That was already true before this change and
     * is exactly why the panel was "misleading" rather than "offered": a merchant never saw the
     * button and could still POST the tab name. Asserted so that un-hiding the button — which
     * would make the panel merchant-facing again — fails here.
     */
    public function test_premise_the_storage_tab_button_is_operator_only_in_the_nav(): void
    {
        $source = $this->sourceWithoutComments('resources/views/setting/index.blade.php');

        $at = strpos($source, "data-tab=\"storage_setting\"");
        $this->assertNotFalse($at, 'the settings nav no longer declares a storage_setting tab at '
            . 'all, so this premise measures nothing.');

        $before = substr($source, 0, $at);
        $guard = strrpos($before, "auth()->user()->type == 'super admin'");
        $closing = strrpos($before, '@endif');

        $this->assertNotFalse($guard,
            'the Storage tab button is no longer inside an operator-only @if, so a merchant is '
            . 'shown a tab the handler refuses.');
        $this->assertTrue($closing === false || $closing < $guard,
            'the operator-only @if that used to contain the Storage tab button closes before it, '
            . 'so the button is rendered for every merchant.');
    }

    /**
     * `PlatformManagedSettings::TABS` IS A CLAIM, SO SOMETHING HAS TO CHECK IT.
     *
     * The constant names the settings tabs whose values are platform infrastructure, and nothing in
     * `app/` reads it: `settingForm()`'s dispatch is a chain of `elseif ($tabType == '...')` limbs
     * and the refusal is placed in the storage limb by hand. A constant that describes a security
     * boundary and is consulted by no code is exactly the shape `CLAUDE.md` §4 names -- "a
     * duplicated figure is only safe if something checks it" -- so this is the consumer.
     *
     * ASSERTED IN BOTH DIRECTIONS, because only one of them is loud on its own: a tab wrongly IN
     * the constant is a tab a reader believes is closed and is not, and nothing else would say so.
     * `email_setting` is the control, because it is a settings tab that must stay open to a
     * merchant -- without it this case would pass against a constant naming every tab.
     */
    public function test_the_platform_managed_tab_list_is_exactly_the_tabs_that_refuse(): void
    {
        $merchant = User::find($this->merchant->id);

        foreach (\App\Services\PlatformManagedSettings::TABS as $tab) {
            $response = $this->actingAs($merchant)->post('/setting-form', ['tab_type' => $tab]);

            $this->assertSame(403, $response->getStatusCode(), sprintf(
                '`%s` is named in PlatformManagedSettings::TABS and a merchant can still open it. '
                . 'The constant is the only place a reader learns which tabs are the platform\'s, '
                . 'so a name in it that is not refused is a false statement about a boundary.', $tab
            ));
            $this->assertSame(
                \App\Services\PlatformManagedSettings::reason(),
                (string) (json_decode($response->getContent(), true)['msg'] ?? ''),
                sprintf('`%s` is refused for some other reason than being platform-managed.', $tab)
            );
        }

        /* THE CONTROL: a settings tab that is NOT in the constant must be open, or the constant
           could name everything and this case would still pass. */
        $this->assertNotContains('email_setting', \App\Services\PlatformManagedSettings::TABS);

        $open = $this->actingAs($merchant)->post('/setting-form', ['tab_type' => 'email_setting']);

        $this->assertSame(200, $open->getStatusCode(),
            'a settings tab outside PlatformManagedSettings::TABS is refused, so this case cannot '
            . 'tell a narrow boundary from a closed screen.');
    }

    /* ================================================== the removal, merchant side ============ */

    /**
     * THE PANEL IS GONE FOR A MERCHANT, AND THE REFUSAL SAYS WHY.
     *
     * 403 with `is_success: false`, the shape `chat_gpt_setting` already answers, and NEVER 401 —
     * the shipped Flutter app forces a logout on any 401 (`CLAUDE.md` §1).
     *
     * THE REASON IS ASSERTED, NOT JUST THE STATUS. `settingForm()` already answers 403 with
     * `Permission denied.` for a principal who lacks `Manage Setting`, so a status-only assertion
     * would pass identically whether this rule exists or the permission gate fired — two opposite
     * facts behind one number (`CLAUDE.md` §1, and §3 trap 14).
     */
    public function test_a_merchant_is_refused_the_storage_panel_with_its_own_reason(): void
    {
        $response = $this->actingAs(User::find($this->merchant->id))
            ->post('/setting-form', ['tab_type' => 'storage_setting']);

        $this->assertSame(403, $response->getStatusCode(),
            'the storage panel still renders for a merchant. Its controls change nothing for a '
            . 'merchant (Utility::upload_file() reads the operator pool), so offering them is the '
            . 'misleading control J182 removes.');

        $json = json_decode($response->getContent(), true);

        $this->assertFalse((bool) ($json['is_success'] ?? true));

        /* `?? ` CANNOT ASK THIS QUESTION: the key IS present and holds null, so `$x['content'] ??
           'sentinel'` answers the sentinel and the assertion fails against a correct response.
           The key's presence and its value are two assertions. */
        $this->assertIsArray($json['data'] ?? null);
        $this->assertArrayHasKey('content', $json['data'],
            'the refusal does not carry the `data.content` key every other settingForm() refusal '
            . 'carries, so the caller\'s JavaScript reads `undefined`.');
        $this->assertSame('', (string) $json['data']['content'],
            'the refusal still carries panel content, so the markup reached a merchant anyway.');

        $this->assertSame(
            __('Storage is managed by the platform.'),
            (string) ($json['msg'] ?? ''),
            'the refusal does not name its own reason. `Permission denied.` is what the permission '
            . 'gate above it says, so sharing that message makes a merchant who HOLDS the '
            . 'permission indistinguishable from one who does not — and makes this test pass if '
            . 'the rule is deleted and the permission revoked instead.'
        );
    }

    /** A merchant's STAFF is refused for the same reason, not for the permission. */
    public function test_a_merchants_staff_is_refused_the_storage_panel_too(): void
    {
        $staff = $this->grantSettingsPermission(
            $this->makeStaff(User::find($this->merchant->id))
        );

        $response = $this->actingAs(User::find($staff->id))
            ->post('/setting-form', ['tab_type' => 'storage_setting']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(__('Storage is managed by the platform.'),
            (string) (json_decode($response->getContent(), true)['msg'] ?? ''));
    }

    /**
     * NO OPERATOR CLOUD CREDENTIAL REACHES A MERCHANT, asserted on the VALUE.
     *
     * Searching for the field NAME would be satisfied by prose; searching for the planted value is
     * the question. Both the refused panel body and the refused write's redirect are read.
     *
     * **THIS CASE PASSES WITH THE REMOVAL REVERTED, AND SAYING SO IS THE POINT.** Measured: with
     * both one-line refusals taken back out, the merchant's storage panel renders in full and
     * still carries none of the planted values, because `settingForm()` feeds a non-operator from
     * `getAdminAllSetting()` — `created_by = <the viewer's tenant root> AND store_id = <their
     * store>` — so the operator's rows were never in the array the view reads. J182's third
     * sentence ("Do not expose operator cloud credentials") is therefore a CONSTRAINT ON THE
     * REMOVAL rather than a defect the removal repairs: the obvious way to make a
     * platform-managed tab "work" is to feed it `getSuperAdminAllSetting()` for everybody, and
     * that is the change this case refuses. Three of the other cases in this file DO go red when
     * the refusals are reverted, which is where the removal's own evidence lives.
     */
    public function test_no_operator_cloud_credential_appears_in_anything_a_merchant_receives(): void
    {
        $this->plantOperatorStorageRows();

        $bodies = [];

        $bodies['panel'] = (string) $this->actingAs(User::find($this->merchant->id))
            ->post('/setting-form', ['tab_type' => 'storage_setting'])->getContent();

        $bodies['write'] = (string) $this->actingAs(User::find($this->merchant->id))
            ->from('/setting')
            ->post(route('storage.settings'), ['storage_setting' => 's3'])
            ->getContent();

        foreach ($bodies as $where => $body) {
            foreach (self::OPERATOR_CREDENTIALS as $name => $value) {
                $this->assertStringNotContainsString($value, $body, sprintf(
                    'the operator\'s %s reached a merchant through the %s response. J182: "Do not '
                    . 'expose operator cloud credentials."', $name, $where
                ));
            }
        }
    }

    /**
     * THE WRITE IS GONE TOO, AND NOTHING WAS WRITTEN.
     *
     * A panel that no longer renders is not a closed door: the route took the POST directly. The
     * row assertion is made through `DB::table()` — `Setting` is `Cachable` and an Eloquent read
     * can serve a value the table does not hold (`CLAUDE.md` §1).
     */
    public function test_a_merchant_cannot_write_any_storage_setting(): void
    {
        $before = $this->storageRowsFor($this->merchant->current_store);

        $response = $this->actingAs(User::find($this->merchant->id))
            ->from('/setting')
            ->post(route('storage.settings'), [
                'storage_setting' => 's3',
                's3_key' => 'merchant-key',
                's3_secret' => 'merchant-secret',
                's3_region' => 'eu-west-1',
                's3_bucket' => 'merchant-bucket',
                's3_url' => 'https://merchant.example.test',
                's3_endpoint' => 'https://merchant.example.test',
                's3_max_upload_size' => '4096',
                's3_storage_validation' => ['jpg'],
            ]);

        $this->assertNotSame(404, $response->getStatusCode(),
            'the storage.settings route does not exist, so the row assertion below is satisfied '
            . 'by a 404 (CLAUDE.md §3 trap 2).');
        $this->assertSame(302, $response->getStatusCode());
        $response->assertSessionHas('error', __('Storage is managed by the platform.'));

        $this->assertSame($before, $this->storageRowsFor($this->merchant->current_store),
            'a merchant\'s POST still wrote storage rows. Those rows are read by nothing — '
            . 'SettingOwnership::keep() keeps them out of the operator pool on purpose — so the '
            . 'write was a stored lie.');
    }

    /** And the operator can still save the tab, so the removal did not close the real door. */
    public function test_the_operator_can_still_save_the_storage_tab(): void
    {
        $operator = $this->operatorUser();

        $response = $this->actingAs(User::find($operator->id))
            ->from('/setting')
            ->post(route('storage.settings'), [
                'storage_setting' => 'local',
                'local_storage_validation' => ['jpg', 'png'],
                'local_storage_max_upload_size' => '2048',
            ]);

        $this->assertSame(302, $response->getStatusCode());
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        $rows = $this->storageRowsFor($operator->current_store);

        $this->assertSame('local', $rows['storage_setting'] ?? null,
            'the operator\'s own save no longer reaches the table, so J182 removed the platform '
            . 'control it was told to preserve.');
        $this->assertSame('jpg,png', $rows['local_storage_validation'] ?? null);
    }

    /* ======================================= preserve files, preserve the disk ================= */

    /**
     * NO STORED FILE MOVES AND THE DISK DOES NOT CHANGE.
     *
     * The ruling's second sentence, driven rather than argued. A merchant's `s3` row is planted in
     * their own store — the exact row the merchant panel used to write — and a real upload is then
     * pushed through `Utility::upload_file()`. It must still land on the LOCAL `theme` disk,
     * because the resolution reads the operator pool and always did. This is the measurement that
     * says the removal is a removal: the behaviour on either side of it is identical.
     *
     * `Storage::fake('theme')` is deliberately NOT used: the uploader calls
     * `createAndSetPermissionsRecursively()` and `Storage::disk('theme')`, and faking the disk
     * would measure the fake's answer rather than the application's resolution. The disk's root is
     * read from the container instead and the written file is removed afterwards.
     */
    public function test_no_stored_upload_moves_and_the_disk_is_unchanged(): void
    {
        $this->plantOperatorStorageRows('local');

        /* The row the merchant panel used to write, planted directly so the measurement does not
           depend on a door this change has just closed. */
        $this->plantRow('storage_setting', 's3', $this->merchant->current_store, $this->merchant->id);
        $this->plantRow('s3_bucket', 'merchant-bucket', $this->merchant->current_store, $this->merchant->id);

        $disk = \Storage::disk('theme');
        $path = 'j182-probe';
        $name = 'j182-' . bin2hex(random_bytes(6)) . '.png';

        $this->actingAs(User::find($this->merchant->id));

        $result = Utility::upload_file(
            ['probe' => UploadedFile::fake()->create($name, 1, 'image/png')],
            'probe',
            $name,
            $path,
            ['probe' => 'mimes:png']
        );

        $this->assertSame(1, $result['flag'] ?? 0,
            'the probe upload was refused, so this test measures a refusal rather than a disk: '
            . ($result['msg'] ?? ''));

        /* THE DISK IS THE ANSWER. A local write is reported as a repository-relative path and the
           bytes are on the `theme` disk; an S3 write would have been reported as an S3 url. */
        $this->assertStringStartsWith($path . '/', (string) ($result['url'] ?? ''),
            'upload_file() no longer answers with the local path shape, so the merchant\'s `s3` '
            . 'row has started to steer the disk — which is the behaviour change J182 forbids.');
        $this->assertTrue($disk->exists((string) $result['url']),
            'the file is not on the local `theme` disk.');

        $disk->delete((string) $result['url']);
    }

    /** A merchant's already-stored rows are left exactly where they are. No data is deleted. */
    public function test_rows_a_merchant_saved_before_the_removal_are_preserved(): void
    {
        $this->plantRow('storage_setting', 'wasabi', $this->merchant->current_store, $this->merchant->id);
        $this->plantRow('wasabi_bucket', 'kept-bucket', $this->merchant->current_store, $this->merchant->id);

        $this->actingAs(User::find($this->merchant->id))
            ->post('/setting-form', ['tab_type' => 'storage_setting']);
        $this->actingAs(User::find($this->merchant->id))
            ->from('/setting')->post(route('storage.settings'), ['storage_setting' => 'local']);

        $rows = $this->storageRowsFor($this->merchant->current_store);

        $this->assertSame('wasabi', $rows['storage_setting'] ?? null,
            'a merchant\'s pre-existing storage row was changed or deleted. J182: "Preserve '
            . 'existing stored files and platform storage settings."');
        $this->assertSame('kept-bucket', $rows['wasabi_bucket'] ?? null);
    }

    /** And the operator's rows are untouched by a merchant's refused attempt. */
    public function test_a_refused_merchant_write_leaves_the_platform_rows_alone(): void
    {
        $this->plantOperatorStorageRows('wasabi');

        $operatorStore = $this->operatorUser()->current_store;
        $before = $this->storageRowsFor($operatorStore);

        $this->actingAs(User::find($this->merchant->id))
            ->from('/setting')
            ->post(route('storage.settings'), ['storage_setting' => 'local', 's3_key' => 'x']);

        $this->assertSame($before, $this->storageRowsFor($operatorStore),
            'a merchant\'s refused write moved the platform\'s own storage rows.');
    }

    /**
     * THE ONE EFFECT THE CONTROL DID HAVE, AND THE REMOVAL NARROWS A DISAGREEMENT RATHER THAN
     * WIDENING ONE.
     * =============================================================================================
     *
     * FOUND BY WORKING THROUGH THE `tenant-authz-reviewer` CHECKLIST OVER THIS CHANGE, item 6
     * (upload and money paths), rather than by the removal itself — and it is worth recording
     * because a later reader could otherwise call J182's premise wrong. "No actual effect" is true
     * of the SERVER: `Utility::upload_file()` resolves the driver, the extension list and the size
     * ceiling from `Setting::where('created_by', 1)`, the operator pool. But the PICKER is a
     * different reader: `resources/views/product/{create,edit}.blade.php` call
     * `App\Services\UploadLimits::forStore()`, which reads `Utility::Setting()` — and that is
     * `['created_by' => creatorId(), 'store_id' => $storeId]`, the merchant's OWN rows.
     *
     * SO THE CONTROL'S ONLY EFFECT WAS TO MAKE THE FILE PICKER LIE. A merchant who set
     * `local_storage_validation` to `pdf` got a product editor offering only pdf while the server
     * went on validating against the operator's list — the picker and the validator disagreeing,
     * which is the precise defect `App\Support\UploadRules` exists to remove ("so the picker and
     * the validator cannot disagree"). Removing the control removes the disagreement: with no
     * merchant row the picker falls back to `PlatformUploadPolicy`'s own list, which is what every
     * store that never opened the tab already got.
     *
     * ASSERTED, NOT ARGUED: the extension list the picker offers must be the same before and after
     * a merchant's refused attempt to change it. That is the property; the fact that the attempt is
     * refused is `test_a_merchant_cannot_write_any_storage_setting`.
     */
    public function test_the_product_pickers_extension_list_is_no_longer_steerable_by_a_merchant(): void
    {
        $this->actingAs(User::find($this->merchant->id));

        $before = \App\Services\UploadLimits::forStore();

        $this->assertArrayHasKey('accept', $before,
            'UploadLimits::forStore() no longer answers with an `accept` list, so this case is '
            . 'measuring something other than the picker.');
        $this->assertNotSame('', (string) $before['accept'],
            'the picker offers nothing at all, so "the list did not change" would hold either way.');

        $this->actingAs(User::find($this->merchant->id))
            ->from('/setting')
            ->post(route('storage.settings'), [
                'storage_setting' => 'local',
                'local_storage_validation' => ['pdf'],
                'local_storage_max_upload_size' => '7',
            ]);

        Cache::flush();
        (new Setting)->flushCache();
        $this->actingAs(User::find($this->merchant->id));

        $after = \App\Services\UploadLimits::forStore();

        $this->assertSame($before['accept'], $after['accept'],
            'a merchant steered the product editor\'s file picker through the storage tab. The '
            . 'server validates against the OPERATOR pool, so a merchant-set list makes the picker '
            . 'disagree with the validator -- the defect App\Support\UploadRules exists to remove.');
        $this->assertSame($before['max_kb'] ?? null, $after['max_kb'] ?? null,
            'a merchant steered the picker\'s size ceiling the same way.');
    }

    /* ============================================== the follow-up, settled ==================== */

    /**
     * `$store_id` IN `Utility::upload_file()` IS DEAD, AND THAT IS THE WHOLE ANSWER.
     *
     * The carried question was: `getCurrentStore()` reads the default `web` guard, so it is null
     * for a shopper and `?? 1` substitutes store 1 — does a shopper-reachable caller therefore
     * write into the wrong store? No reachability census is needed, because the value is never
     * read. Asserted on the METHOD's own body (`CLAUDE.md` §3: cite the method, not the line) with
     * comments stripped, so a docblock sentence about `$store_id` cannot satisfy or break it
     * (`CLAUDE.md` §3, the census-reads-comments trap).
     *
     * This is a PIN, not a fix: if a future change starts using the variable, this fails and the
     * shopper case has to be decided rather than inherited.
     */
    public function test_the_dead_store_id_in_upload_file_is_still_dead(): void
    {
        $body = $this->methodBody('app/Models/Utility.php', 'upload_file');

        $occurrences = preg_match_all('/\$store_id\b/', $body);

        $this->assertSame(1, $occurrences, sprintf(
            '`$store_id` occurs %d times in Utility::upload_file() rather than once. The single '
            . 'occurrence is the assignment `$store_id = getCurrentStore() ?? 1`, which is why '
            . 'the shopper-guard question about that line is answered: nothing reads it. A second '
            . 'occurrence means something now does, and `getCurrentStore()` is null for a shopper '
            . '(it reads the default `web` guard), so the `?? 1` would be steering a real write '
            . 'into store 1.', $occurrences
        ));

        $this->assertStringContainsString('getCurrentStore() ?? 1', $body,
            'the assignment this pin is about is no longer in upload_file(), so the count above '
            . 'is measuring something else.');
    }

    /**
     * PREMISE FOR THE PIN: the body extractor really found the method.
     *
     * A brace walk that returned '' would make the count 0, not 1 — so this would fail rather than
     * pass vacuously — but a walk that returned the WHOLE FILE would also contain the assignment
     * exactly once and would be measuring the file. The marker is a statement unique to the tail
     * of this method.
     */
    public function test_premise_the_upload_file_body_extractor_finds_that_method(): void
    {
        $body = $this->methodBody('app/Models/Utility.php', 'upload_file');

        $this->assertStringContainsString("PlatformUploadPolicy::refusal(", $body,
            'the extracted body is not upload_file(): it does not contain that method\'s own '
            . 'refusal call.');
        $this->assertStringNotContainsString('public static function languages', $body,
            'the extracted body ran past the end of upload_file() into the next method, so the '
            . 'occurrence count above is a count over more than one method.');
    }

    /* ================================================================= helpers ================= */

    private function operatorUser(): User
    {
        $this->operator ??= User::factory()->create([
            'type' => 'super admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
            'current_store' => $this->merchant->current_store,
        ]);

        return User::find($this->operator->id);
    }

    private function panelAsOperator(): string
    {
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $response = $this->actingAs($this->operatorUser())
            ->post('/setting-form', ['tab_type' => 'storage_setting']);

        $this->assertSame(200, $response->getStatusCode(),
            'the storage panel did not render for the platform operator, so every assertion about '
            . 'it would be vacuous.');

        $json = json_decode($response->getContent(), true);

        $this->assertTrue((bool) ($json['is_success'] ?? false),
            'the storage panel came back as a refusal for the operator: ' . ($json['msg'] ?? ''));

        $content = (string) ($json['data']['content'] ?? '');
        $this->assertNotSame('', $content, 'the storage panel rendered empty for the operator.');

        return $content;
    }

    private function grantSettingsPermission(User $user): User
    {
        $this->grantPermission($user, \App\Services\StoreSettingsAccess::PERMISSION);

        return User::find($user->id);
    }

    /** @return array<string,string> the storage rows of a store, read from the TABLE */
    private function storageRowsFor($storeId): array
    {
        $rows = DB::table('settings')
            ->where('store_id', $storeId)
            ->whereIn('name', self::STORAGE_NAMES)
            ->orderBy('id')
            ->get(['name', 'value']);

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->name] = (string) $row->value;
        }

        ksort($out);

        return $out;
    }

    /** The operator's own storage configuration, in the pool `upload_file()` really reads. */
    private function plantOperatorStorageRows(string $driver = 'local'): void
    {
        $operator = $this->operatorUser();

        $this->plantRow('storage_setting', $driver, $operator->current_store, 1);

        foreach (self::OPERATOR_CREDENTIALS as $name => $value) {
            $this->plantRow($name, $value, $operator->current_store, 1);
        }
    }

    private function plantRow(string $name, string $value, $storeId, $createdBy): void
    {
        DB::table('settings')->insert([
            'name' => $name,
            'value' => $value,
            'store_id' => $storeId,
            'created_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /* A raw write leaves every Eloquent read serving the pre-write row for the rest of the
           test (`CLAUDE.md` §1: three measured false readings). */
        (new Setting)->flushCache();
    }

    /**
     * One method's body, by brace walk over the PHP tokens.
     *
     * `Tests\Support\ScansPhpMethods` is the shared scanner and is used where it fits; this file
     * needs only one method of one file, and the `"a{$x}b"` hazard that scanner exists for
     * (`T_CURLY_OPEN` is an array token whose text is `{`) is handled the same way here: only a
     * literal string token `{` opens and `}` closes.
     */
    private function methodBody(string $relative, string $method): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        $this->assertNotFalse($source, $relative . ' could not be read.');

        $tokens = token_get_all($source);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $name = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                    break;
                }
                if ($tokens[$j] === '(') {
                    break;
                }
            }

            if ($name !== $method) {
                continue;
            }

            $depth = 0;
            $body = '';

            for ($k = $i; $k < $count; $k++) {
                $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];

                /* Only a bare `{` / `}` moves the depth. An interpolated string's opening brace is
                   T_CURLY_OPEN, an ARRAY token, and never matches `$tokens[$k] === '{'`. */
                if ($tokens[$k] === '{') {
                    $depth++;
                } elseif ($tokens[$k] === '}') {
                    $depth--;
                }

                /* Comments are dropped here rather than by a regex over the result: a `//` line
                   mentioning `$store_id` would otherwise be counted as an occurrence. */
                if (! is_array($tokens[$k])
                    || ! in_array($tokens[$k][0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $body .= $text;
                }

                if ($depth === 0 && $k > $i && str_contains($body, '{')) {
                    return $body;
                }
            }
        }

        $this->fail($relative . ' has no method named ' . $method . '().');
    }
}
