<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Prospect;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P22 (retour client du 01/12) : un prospect en double est refusé (même
 * téléphone, même e-mail ou même nom complet), y compris s'il est déjà client.
 */
class ProspectDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $this->agency = Agency::factory()->create();

        $this->postJson('/api/prospects', [
            'agency_id' => $this->agency->id,
            'commercial_id' => auth()->id(),
            'first_name' => 'Awa',
            'last_name' => 'Diop',
            'email' => 'awa.diop@example.test',
            'phone' => '+237 690 12 34 56',
        ])->assertCreated();
    }

    private function create(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/prospects', array_merge(['agency_id' => $this->agency->id, 'commercial_id' => auth()->id()], $data));
    }

    public function test_same_phone_in_another_format_is_refused(): void
    {
        $this->create(['first_name' => 'Jean', 'last_name' => 'Mbarga', 'phone' => '690123456'])
            ->assertStatus(422)
            ->assertJsonPath('duplicate', true)
            ->assertJsonValidationErrors('phone');
    }

    public function test_same_email_with_other_case_is_refused(): void
    {
        $this->create(['first_name' => 'Jean', 'last_name' => 'Mbarga', 'email' => 'AWA.Diop@example.test'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_same_full_name_in_either_order_is_refused(): void
    {
        $this->create(['first_name' => 'diop', 'last_name' => 'AWA'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('first_name');
    }

    public function test_an_existing_client_is_refused_as_prospect(): void
    {
        User::factory()->create([
            'role_id' => Role::where('name', 'client')->value('id'),
            'first_name' => 'Léa',
            'last_name' => 'Ngono',
            'phone' => '+225 07 07 07 07 07',
        ]);

        $this->create(['first_name' => 'Autre', 'last_name' => 'Nom', 'phone' => '0707070707'])
            ->assertStatus(422)
            ->assertJsonFragment(['duplicate' => true]);
    }

    public function test_a_different_person_is_accepted_and_editing_oneself_is_not_a_duplicate(): void
    {
        $this->create(['first_name' => 'Jean', 'last_name' => 'Mbarga', 'phone' => '699000111'])->assertCreated();

        $awa = Prospect::where('first_name', 'Awa')->firstOrFail();
        $this->putJson("/api/prospects/{$awa->id}", ['notes' => 'Rappeler lundi', 'phone' => '+237690123456'])->assertOk();

        // Modifier Awa avec le téléphone de Jean : refusé.
        $this->putJson("/api/prospects/{$awa->id}", ['phone' => '699 000 111'])->assertStatus(422);
        $this->assertSame(2, Prospect::count());
    }
}
