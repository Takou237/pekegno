<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Commercial;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\CommercialProfileService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeCommissionAndGeneralSellerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::where('name', $role)->value('id'),
        ], $attributes));
    }

    public function test_non_commercial_staff_receives_default_employee_commission_10_percent(): void
    {
        $agency = Agency::factory()->create();
        $trainer = $this->user('formateur', [
            'first_name' => 'Ibrahima',
            'last_name' => 'Ba',
            'email' => 'ibrahima@example.com',
        ]);

        $profile = app(CommercialProfileService::class)->ensureForAny($trainer, $agency->id);

        $this->assertSame('employe', $profile->kind);
        $this->assertSame('percent', $profile->commission_type);
        $this->assertSame('10.00', $profile->commission_value);
        $this->assertSame(10, (int) Setting::get('default_employee_commission_value'));
    }

    public function test_store_commercial_accepts_any_staff_role_and_rejects_client(): void
    {
        $agency = Agency::factory()->create();
        $superAdmin = $this->user('super-admin');
        $formateur = $this->user('formateur', ['email' => 'formateur.link@example.com']);
        $client = $this->user('client', ['email' => 'client.link@example.com']);

        Sanctum::actingAs($superAdmin);

        $this->postJson('/api/commercials', [
            'user_id' => $formateur->id,
            'agency_id' => $agency->id,
            'kind' => 'employe',
            'first_name' => 'Formateur',
            'last_name' => 'Test',
            'email' => 'formateur.link@example.com',
        ])->assertCreated()
            ->assertJsonPath('commission_type', 'percent');

        $this->postJson('/api/commercials', [
            'user_id' => $client->id,
            'agency_id' => $agency->id,
            'kind' => 'employe',
            'first_name' => 'Client',
            'last_name' => 'Test',
            'email' => 'client.link@example.com',
        ])->assertStatus(422);
    }

    public function test_general_seller_pekegno_migration_is_idempotent_and_appears_in_sellers(): void
    {
        $migration = require database_path('migrations/2026_12_02_000005_create_general_seller_pekegno.php');
        $migration->up();
        $migration->up();

        $user = User::where('email', 'vendeur@pekegno.local')->first();
        $this->assertNotNull($user);
        $this->assertSame('Vendeur', $user->first_name);
        $this->assertSame('PEKEGNO', $user->last_name);
        $this->assertTrue($user->is_active);
        $this->assertSame(1, User::where('email', 'vendeur@pekegno.local')->count());

        $commercial = Commercial::where('user_id', $user->id)->first();
        $this->assertNotNull($commercial);
        $this->assertSame('none', $commercial->commission_type);
        $this->assertNull($commercial->agency_id);

        $superAdmin = $this->user('super-admin');
        Sanctum::actingAs($superAdmin);

        $sellers = collect($this->getJson('/api/users/sellers?search=PEKEGNO')->assertOk()->json('data'));
        $this->assertTrue($sellers->contains('id', $user->id));
    }
}
