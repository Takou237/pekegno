<?php

namespace Tests\Feature;

use App\Models\AccountingCategory;
use App\Models\Agency;
use App\Models\Country;
use App\Models\Income;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Entrées d'argent hors facture : mêmes droits que les sorties (la caissière
 * saisit et encaisse, les chefs valident).
 */
class IncomePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id')]);
    }

    public function test_cashier_records_and_receives_but_does_not_approve(): void
    {
        $cashier = $this->userWithRole('caissier');

        $this->assertTrue($cashier->hasPermission('entrees.creer'));
        $this->assertTrue($cashier->hasPermission('entrees.encaisser'));
        $this->assertFalse($cashier->hasPermission('entrees.valider'));
    }

    public function test_agency_chief_approves_incomes(): void
    {
        $this->assertTrue($this->userWithRole('responsable-agence')->hasPermission('entrees.valider'));
    }

    public function test_migration_grants_income_rights_to_roles_holding_the_expense_equivalent(): void
    {
        DB::table('role_permission')
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'like', 'entrees.%')->pluck('id'))
            ->delete();

        $migration = require database_path('migrations/2026_12_22_000004_add_income_permissions.php');
        $migration->up();

        foreach (Role::pluck('id', 'name') as $roleName => $roleId) {
            foreach (self::ACTIONS as $action) {
                $has = fn (string $permission) => DB::table('role_permission')
                    ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                    ->where('role_permission.role_id', $roleId)
                    ->where('permissions.name', $permission)
                    ->exists();

                $this->assertSame($has("depenses.$action"), $has("entrees.$action"), "$roleName / $action");
            }
        }
    }

    public function test_numbers_follow_ENT_00001_even_after_deletion(): void
    {
        $country = Country::create(['name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF', 'exchange_rate' => 1.0, 'phone_code' => '237']);
        $agency = Agency::create(['name' => 'Douala', 'code' => 'DLA', 'country_id' => $country->id, 'country' => 'Cameroun', 'city' => 'Douala']);
        $category = AccountingCategory::create(['name' => 'Apport', 'type' => 'income']);
        $cashier = $this->userWithRole('caissier');

        $make = fn () => Income::create([
            'number' => Income::generateNextNumber(),
            'agency_id' => $agency->id,
            'category_id' => $category->id,
            'amount' => 1000,
            'income_date' => '2026-12-22',
            'requested_by' => $cashier->id,
        ]);

        $this->assertSame('ENT-00001', $make()->number);
        $make()->delete();
        $this->assertSame('ENT-00003', $make()->number);
    }
}
