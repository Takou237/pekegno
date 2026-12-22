<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Recette du 03/12 : « 656950045 » refusé (« ne doit contenir que des
 * chiffres… ») — le numéro copié contenait des espaces insécables.
 */
class PhoneNormalizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pasted_phone_with_non_breaking_spaces_is_accepted_and_cleaned(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));

        foreach (["656\u{00A0}95\u{00A0}00\u{00A0}45", "\u{200E}+237\u{202F}690\u{202F}11\u{202F}22\u{202F}33"] as $i => $phone) {
            $this->postJson('/api/clients', [
                'first_name' => 'Client',
                'last_name' => 'Copie'.$i,
                'phone' => $phone,
                'country' => 'Cameroun',
            ])->assertCreated();
        }

        $this->assertSame('656 95 00 45', User::where('last_name', 'Copie0')->value('phone'));
        $this->assertSame('+237 690 11 22 33', User::where('last_name', 'Copie1')->value('phone'));
    }
}
