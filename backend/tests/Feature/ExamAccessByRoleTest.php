<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingSession;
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

    private function examPayload(): array
    {
        return [
            'title' => 'Examen final',
            'duration_minutes' => 30,
            'pass_score' => 60,
            'max_attempts' => 1,
            'questions' => [[
                'prompt' => 'Capitale du Cameroun ?',
                'type' => 'single',
                'points' => 1,
                'choices' => [
                    ['label' => 'Douala', 'is_correct' => false],
                    ['label' => 'Yaoundé', 'is_correct' => true],
                ],
            ]],
        ];
    }

    private function trainerOf(?Course $course): User
    {
        $user = $this->userWithRole('formateur');
        $trainer = Trainer::create([
            'user_id' => $user->id,
            'first_name' => 'Eric',
            'last_name' => 'Formateur',
            'email' => $user->email,
            'is_active' => true,
        ]);
        if ($course) {
            TrainingSession::create([
                'course_id' => $course->id,
                'trainer_id' => $trainer->id,
                'start_at' => now()->addWeek(),
                'end_at' => now()->addWeeks(2),
            ]);
        }

        return $user;
    }

    public function test_trainer_creates_and_publishes_exams_of_his_courses(): void
    {
        $trainer = $this->trainerOf($this->course);

        $examId = $this->actingAs($trainer, 'sanctum')
            ->postJson("/api/courses/{$this->course->id}/exams", $this->examPayload())
            ->assertCreated()
            ->json('id');

        $this->actingAs($trainer, 'sanctum')
            ->putJson("/api/exams/{$examId}", ['title' => 'Examen final modifié'] + $this->examPayload())
            ->assertOk();

        $this->actingAs($trainer, 'sanctum')
            ->postJson("/api/exams/{$examId}/publish")
            ->assertOk()
            ->assertJsonPath('status', 'published');
    }

    public function test_trainer_cannot_write_exams_of_a_course_he_does_not_teach(): void
    {
        $trainer = $this->trainerOf(null);

        $this->actingAs($trainer, 'sanctum')
            ->postJson("/api/courses/{$this->course->id}/exams", $this->examPayload())
            ->assertForbidden();

        $examId = $this->actingAs($this->userWithRole('super-admin'), 'sanctum')
            ->postJson("/api/courses/{$this->course->id}/exams", $this->examPayload())
            ->assertCreated()
            ->json('id');

        $this->actingAs($trainer, 'sanctum')->postJson("/api/exams/{$examId}/publish")->assertForbidden();
        $this->actingAs($trainer, 'sanctum')->putJson("/api/exams/{$examId}", $this->examPayload())->assertForbidden();
    }

    public function test_agency_and_department_chiefs_create_and_publish_exams(): void
    {
        foreach (['responsable-agence', 'responsable-departement'] as $role) {
            $user = $this->userWithRole($role);
            $examId = $this->actingAs($user, 'sanctum')
                ->postJson("/api/courses/{$this->course->id}/exams", $this->examPayload())
                ->assertCreated()
                ->json('id');

            $this->actingAs($user, 'sanctum')
                ->postJson("/api/exams/{$examId}/publish")
                ->assertOk();
        }
    }

    public function test_trainer_reads_certificates(): void
    {
        $this->actingAs($this->trainerOf($this->course), 'sanctum')
            ->getJson('/api/certificates')
            ->assertOk();
    }

    public function test_migration_grants_exam_writing_and_certificate_reading_to_trainers(): void
    {
        $formateur = Role::where('name', 'formateur')->value('id');
        $ids = DB::table('permissions')->whereIn('name', ['examens.creer', 'certificats.consulter'])->pluck('id');
        DB::table('role_permission')->where('role_id', $formateur)->whereIn('permission_id', $ids)->delete();

        $migration = require database_path('migrations/2026_12_22_000002_grant_exam_writing_to_trainers.php');
        $migration->up();

        foreach ($ids as $permissionId) {
            $this->assertDatabaseHas('role_permission', ['role_id' => $formateur, 'permission_id' => $permissionId]);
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
