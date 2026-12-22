<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Les examens affichent les bonnes réponses : seuls le formateur et
 * l'encadrement les consultent, pas les vendeurs en contact avec les apprenants.
 */
class ExamAccessByRoleTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
        $this->course = Course::factory()->create();
    }

    private function userWithRole(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id')]);
    }

    public function test_sales_roles_cannot_read_exams(): void
    {
        foreach (['commercial', 'community-manager'] as $role) {
            $this->actingAs($this->userWithRole($role), 'sanctum')
                ->getJson("/api/courses/{$this->course->id}/exams")
                ->assertStatus(403);
        }
    }

    public function test_trainer_and_department_chief_can_read_exams(): void
    {
        foreach (['formateur', 'responsable-departement'] as $role) {
            $this->actingAs($this->userWithRole($role), 'sanctum')
                ->getJson("/api/courses/{$this->course->id}/exams")
                ->assertOk();
        }
    }

    public function test_migration_revokes_exam_reading_from_sales_roles_already_granted(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'examens.consulter')->value('id');
        foreach (['commercial', 'community-manager'] as $role) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => Role::where('name', $role)->value('id'),
                'permission_id' => $permissionId,
            ]);
        }

        $migration = require database_path('migrations/2026_12_22_000001_revoke_exam_reading_from_sales_roles.php');
        $migration->up();

        foreach (['commercial', 'community-manager'] as $role) {
            $this->assertDatabaseMissing('role_permission', [
                'role_id' => Role::where('name', $role)->value('id'),
                'permission_id' => $permissionId,
            ]);
        }
        $this->assertDatabaseHas('role_permission', [
            'role_id' => Role::where('name', 'formateur')->value('id'),
            'permission_id' => $permissionId,
        ]);
    }
}
