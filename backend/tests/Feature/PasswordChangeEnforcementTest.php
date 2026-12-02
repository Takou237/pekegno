<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordChangeEnforcementTest extends TestCase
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

    public function test_created_staff_user_requires_password_change(): void
    {
        Mail::fake();
        $superAdmin = $this->user('super-admin');
        $commercialRoleId = Role::where('name', 'commercial')->value('id');

        Sanctum::actingAs($superAdmin);

        $response = $this->postJson('/api/users', [
            'first_name' => 'Jean',
            'last_name' => 'Dupont',
            'username' => 'jdupont',
            'email' => 'jdupont@example.com',
            'role_id' => $commercialRoleId,
        ])->assertCreated();

        $created = User::findOrFail($response->json('id'));
        $this->assertTrue($created->is_password_change_required);
    }

    public function test_user_requiring_password_change_is_blocked_until_password_updated(): void
    {
        $user = $this->user('commercial', [
            'password' => Hash::make('TempPass123!'),
            'is_password_change_required' => true,
        ]);

        Sanctum::actingAs($user);

        // Route métier bloquée avec code PASSWORD_CHANGE_REQUIRED.
        $this->getJson('/api/agencies')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        // /api/user reste accessible pour que le front connaisse l'état du drapeau.
        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('is_password_change_required', true);

        // Changement de mot de passe : remet le drapeau à false et débloque l'accès.
        $this->putJson('/api/auth/change-password', [
            'current_password' => 'TempPass123!',
            'password' => 'NewSecret123!',
            'password_confirmation' => 'NewSecret123!',
        ])->assertOk();

        $this->assertFalse($user->fresh()->is_password_change_required);

        $this->getJson('/api/agencies')->assertOk();
    }

    public function test_force_password_change_command_targets_staff_and_excludes_clients(): void
    {
        $admin = $this->user('super-admin', ['is_password_change_required' => false]);
        $commercial = $this->user('commercial', ['is_password_change_required' => false]);
        $client = $this->user('client', ['is_password_change_required' => false]);

        $this->artisan('users:force-password-change')
            ->assertExitCode(0);

        $this->assertTrue($admin->fresh()->is_password_change_required);
        $this->assertTrue($commercial->fresh()->is_password_change_required);
        $this->assertFalse($client->fresh()->is_password_change_required);
    }

    public function test_force_password_change_command_can_target_single_role(): void
    {
        $admin = $this->user('super-admin', ['is_password_change_required' => false]);
        $commercial = $this->user('commercial', ['is_password_change_required' => false]);

        $this->artisan('users:force-password-change', ['--role' => 'commercial'])
            ->assertExitCode(0);

        $this->assertFalse($admin->fresh()->is_password_change_required);
        $this->assertTrue($commercial->fresh()->is_password_change_required);
    }
}
