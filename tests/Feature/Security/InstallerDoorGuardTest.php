<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** P1-SEC-103: {@see \App\Http\Middleware\InstallerDoorGuard}. */
class InstallerDoorGuardTest extends SecurityTestCase
{
    use RefreshDatabase;

    private bool $marker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = is_file(storage_path('installed'));
        touch(storage_path('installed'));
        // One more migration than there are files, as on every server where a module has migrated.
        DB::table('migrations')->insert(['migration' => 'a_modules_own_migration', 'batch' => 1]);
        // Nothing here may really migrate or seed.
        Artisan::shouldReceive('call')->never()->byDefault();
    }

    protected function tearDown(): void
    {
        $this->marker ? touch(storage_path('installed')) : @unlink(storage_path('installed'));

        parent::tearDown();
    }

    public static function updaterPages(): array
    {
        return [['/update'], ['/update/overview'], ['/update/database'], ['/update/final']];
    }

    #[DataProvider('updaterPages')]
    public function test_a_visitor_a_merchant_and_a_shopper_have_no_updater(string $page): void
    {
        $this->get($page)->assertNotFound();

        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant)->get($page)->assertNotFound();
        $this->app['auth']->forgetGuards();

        $shopper = (new Customer)->forceFill(['store_id' => $store->id, 'first_name' => 'A', 'last_name' => 'B', 'email' => $this->uniqueFixtureRef() . '@example.test', 'password' => 'x', 'status' => 0, 'created_by' => $merchant->id]);
        $shopper->save();
        $this->actingAs($shopper, 'customers')->get($page)->assertNotFound();
    }

    public function test_the_operator_updates_from_the_button_and_not_from_a_link_elsewhere(): void
    {
        $operator = $this->makePlatformAdmin();

        $this->actingAs($operator)->get('/update/database')->assertStatus(419);
        $this->actingAs($operator)->get('/update/database?_token=guess')->assertStatus(419);

        $page = $this->actingAs($operator)->get('/update/overview')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#href="([^"]+/update/database\?_token=[^"]+)"#', $page, $button));

        Artisan::shouldReceive('call')->twice()->andReturn(0);
        // The package makes the SQLite file when it is missing and connects again, which would lose this database.
        touch(':memory:');
        try {
            $this->actingAs($operator)->get(html_entity_decode($button[1]))->assertRedirect(route('LaravelUpdater::final'));
        } finally {
            unlink(':memory:');
        }
    }

    #[TestWith(['/install'])]
    #[TestWith(['/install/environment/wizard'])]
    #[TestWith(['/install/database'])]
    #[TestWith(['/install/final'])]
    public function test_a_server_with_accounts_has_no_installer_even_without_its_marker(string $page): void
    {
        unlink(storage_path('installed'));
        [$merchant] = $this->makeTenant();
        DB::table('users')->where('id', $merchant->id)->update(['created_at' => now()->subDay()]);

        $this->get($page)->assertNotFound();
        $this->post('/install/environment/saveClassic', ['envConfig' => 'APP_DEBUG=true'])->assertNotFound();
    }

    public function test_a_new_server_can_be_installed_to_the_last_step(): void
    {
        unlink(storage_path('installed'));
        DB::table('users')->delete();
        $this->get('/install')->assertOk();

        // The step before the last one has just made the operator.
        User::factory()->create();
        $this->get('/install/environment')->assertOk();
    }
}
