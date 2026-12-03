<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Recette F0 (03/12) : enregistrer « Signature & cachet » avec un RCCM vide
 * provoquait « null value in column value of relation settings ».
 */
class GroupIdentitySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_fields_are_saved_without_error_and_removed(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));

        // Premier enregistrement avec des champs vides (cas de la recette).
        $this->putJson('/api/settings', [
            'group_rccm' => null,
            'certificate_signatory_name' => null,
            'certificate_signatory_title' => 'Directeur de certification',
            'group_signature_url' => null,
            'group_stamp_url' => null,
        ])->assertOk();

        $this->putJson('/api/settings', ['group_rccm' => 'CI-ABJ-03-2025-B12-03762'])->assertOk();
        $this->assertSame('CI-ABJ-03-2025-B12-03762', Setting::get('group_rccm'));

        // Vider le champ supprime le réglage.
        $this->putJson('/api/settings', ['group_rccm' => ''])->assertOk();
        $this->assertNull(Setting::get('group_rccm'));
    }
}
