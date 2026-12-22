<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Country;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rôles (14/11) :
 * - directeur général : tout ce que fait le super-admin, sans voir le
 *   super-admin ni ses actions dans l'audit, et sans pouvoir créer de super-admin ;
 * - directeur : l'ancien « directeur général rattaché à un pays », limité à son pays.
 */
class RoleRestructureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function user(string $role, array $extra = []): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id')] + $extra);
    }

    public function test_general_director_does_not_see_super_admin_in_audit(): void
    {
        $super = $this->user('super-admin');
        $dg = $this->user('direction-generale');
        $other = $this->user('commercial');

        ActivityLog::create(['user_id' => $super->id, 'action' => 'login', 'entity_type' => 'user', 'entity_id' => $super->id, 'description' => 'Connexion super-admin']);
        ActivityLog::create(['user_id' => $dg->id, 'action' => 'updated', 'entity_type' => 'user', 'entity_id' => $super->id, 'description' => 'Action sur le compte super-admin']);
        ActivityLog::create(['user_id' => $other->id, 'action' => 'login', 'entity_type' => 'user', 'entity_id' => $other->id, 'description' => 'Connexion commercial']);

        Sanctum::actingAs($dg);
        $seen = collect($this->getJson('/api/activity-logs?per_page=100')->assertOk()->json('data'))->pluck('description');
        $this->assertSame(['Connexion commercial'], $seen->values()->all());

        Sanctum::actingAs($super);
        $this->assertCount(3, $this->getJson('/api/activity-logs?per_page=100')->assertOk()->json('data'));

        // Ni dans les utilisateurs (Réglages → Utilisateurs, filtre du journal), ni sur sa fiche.
        Sanctum::actingAs($dg);
        $ids = collect($this->getJson('/api/users?per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($super->id, $ids->all());
        $this->assertContains($other->id, $ids->all());
        $this->getJson("/api/users/{$super->id}")->assertNotFound();

        Sanctum::actingAs($super);
        $this->assertContains($super->id, collect($this->getJson('/api/users?per_page=100')->json('data'))->pluck('id')->all());
    }

    public function test_general_director_creates_general_directors_and_directors_but_not_super_admins(): void
    {
        $country = Country::create(['name' => 'Cameroun', 'code' => 'CMR', 'currency_code' => 'XAF']);
        Sanctum::actingAs($this->user('direction-generale'));

        $payload = fn (string $role, string $login, array $extra = []) => [
            'username' => $login, 'email' => "{$login}@example.com", 'first_name' => 'X', 'last_name' => 'Y',
            'role_id' => Role::where('name', $role)->value('id'),
        ] + $extra;

        $this->postJson('/api/users', $payload('super-admin', 'sa2'))->assertStatus(422);
        $this->postJson('/api/users', $payload('direction-generale', 'dg2'))->assertCreated();
        $this->postJson('/api/users', $payload('directeur', 'dir1', ['country_id' => $country->id]))->assertCreated();
    }

    public function test_director_is_limited_to_his_country_and_general_director_sees_everything(): void
    {
        $cmr = Country::create(['name' => 'Cameroun', 'code' => 'CMR', 'currency_code' => 'XAF']);
        $civ = Country::create(['name' => "Côte d'Ivoire", 'code' => 'CIV', 'currency_code' => 'XOF']);
        $douala = Agency::factory()->create(['country_id' => $cmr->id]);
        $abidjan = Agency::factory()->create(['country_id' => $civ->id]);

        $scope = app(\App\Services\ScopeService::class);

        $director = $this->user('directeur', ['country_id' => $cmr->id]);
        $this->assertSame([$douala->id], $scope->agencyIds($director));

        // Un directeur sans pays ne voit rien (jamais tout le groupe).
        $this->assertSame([], $scope->agencyIds($this->user('directeur')));

        // Le directeur général voit tout, même avec un pays renseigné.
        $this->assertNull($scope->agencyIds($this->user('direction-generale', ['country_id' => $cmr->id])));
        $this->assertTrue($this->user('direction-generale')->hasPermission('n-importe.quoi'));
        $this->assertFalse($director->hasFullAccess());
    }

    public function test_general_director_and_super_admin_can_assign_chief_and_cm_roles_and_dg_cannot_assign_super_admin(): void
    {
        $agency = Agency::factory()->create();
        $department = Department::factory()->create(['agency_id' => $agency->id]);

        Sanctum::actingAs($this->user('direction-generale'));

        $payload = fn (string $role, string $login, array $extra = []) => [
            'username' => $login, 'email' => "{$login}@example.com", 'first_name' => 'X', 'last_name' => 'Y',
            'role_id' => Role::where('name', $role)->value('id'),
        ] + $extra;

        // Chef d'agence sans agence -> 422 ; avec agence -> 201 + is_primary=true
        $this->postJson('/api/users', $payload('responsable-agence', 'chief_missing'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('agency_id');

        $chiefRes = $this->postJson('/api/users', $payload('responsable-agence', 'chief1', ['agency_id' => $agency->id]))
            ->assertCreated();
        $chiefId = $chiefRes->json('id') ?? $chiefRes->json('data.id');
        $this->assertNotNull($chiefId);
        $this->assertTrue((bool) DB::table('user_assignments')->where('user_id', $chiefId)->where('agency_id', $agency->id)->value('is_primary'));

        // Chef de département sans département -> 422 ; avec département -> 201 + department_chiefs
        $this->postJson('/api/users', $payload('responsable-departement', 'dchief_missing', ['agency_id' => $agency->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $dchiefRes = $this->postJson('/api/users', $payload('responsable-departement', 'dchief1', [
            'agency_id' => $agency->id,
            'department_id' => $department->id,
        ]))->assertCreated();
        $dchiefId = $dchiefRes->json('id') ?? $dchiefRes->json('data.id');
        $this->assertNotNull($dchiefId);
        $this->assertTrue(DB::table('department_chiefs')->where('user_id', $dchiefId)->where('department_id', $department->id)->exists());

        // Community manager
        $cmRes = $this->postJson('/api/users', $payload('community-manager', 'cm1', ['agency_id' => $agency->id]))
            ->assertCreated();
        $cmId = $cmRes->json('id') ?? $cmRes->json('data.id');
        $this->assertNotNull($cmId);

        // Le DG ne peut pas promouvoir quelqu'un en super-admin (ni par update ni par /roles)
        $superAdminRoleId = Role::where('name', 'super-admin')->value('id');
        $this->putJson("/api/users/{$cmId}", ['role_id' => $superAdminRoleId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');
        $this->putJson("/api/users/{$cmId}/role", ['role_id' => $superAdminRoleId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role_id');
    }
}
