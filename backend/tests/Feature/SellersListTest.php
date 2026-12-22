<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P15 (retour client du 01/12) : tout le monde peut vendre. Le sélecteur
 * « Vendeur » liste tous les comptes du staff, toutes agences, sauf le
 * super-admin (et les clients), y compris pour un chef d'agence.
 */
class SellersListTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role_id' => Role::where('name', $role)->value('id'), 'is_active' => true], $attrs));
    }

    public function test_every_staff_member_is_listed_except_super_admin_and_clients(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $douala = Agency::factory()->create();
        $yaounde = Agency::factory()->create();

        $chief = $this->user('responsable-agence');
        $chief->assignments()->sync([$douala->id => ['is_primary' => true]]);

        $cashierElsewhere = $this->user('caissier', ['first_name' => 'Carine']);
        $cashierElsewhere->assignments()->sync([$yaounde->id => ['is_primary' => true]]);
        $trainer = $this->user('formateur', ['first_name' => 'Fabrice']);
        $cm = $this->user('community-manager', ['first_name' => 'Cécile']);
        $boss = $this->user('super-admin', ['first_name' => 'Boss']);
        $client = $this->user('client', ['first_name' => 'Client']);
        $inactive = $this->user('commercial', ['first_name' => 'Ancien', 'is_active' => false]);

        Sanctum::actingAs($chief);
        $ids = collect($this->getJson('/api/users/sellers?per_page=100')->assertOk()->json('data'))->pluck('id');

        foreach ([$chief, $cashierElsewhere, $trainer, $cm] as $seller) {
            $this->assertTrue($ids->contains($seller->id), "{$seller->first_name} devrait être proposé");
        }
        foreach ([$boss, $client, $inactive] as $excluded) {
            $this->assertFalse($ids->contains($excluded->id), "{$excluded->first_name} ne doit pas être proposé");
        }

        $this->getJson('/api/users/sellers?search=carine')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.agency', $yaounde->name);
    }
}
