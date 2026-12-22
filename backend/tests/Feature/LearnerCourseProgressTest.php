<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Progression par formation de la fiche apprenant : séances où l'apprenant est
 * présent sur les séances tenues (même règle que le taux des admissions).
 */
class LearnerCourseProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private TrainingSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);
        $course = Course::factory()->create();
        $this->session = TrainingSession::create([
            'course_id' => $course->id,
            'start_at' => '2026-12-18 09:00:00',
            'end_at' => '2026-12-21 17:00:00',
        ]);
    }

    private function learnerPresentOn(array $statuses): User
    {
        $learner = User::factory()->create(['role_id' => Role::where('name', 'client')->value('id')]);
        $enrollment = FormationEnrollment::create([
            'course_id' => $this->session->course_id,
            'learner_user_id' => $learner->id,
            'enrolled_at' => now(),
            'status' => FormationEnrollment::STATUS_COMPLETED,
        ]);
        SessionParticipant::create([
            'training_session_id' => $this->session->id,
            'formation_enrollment_id' => $enrollment->id,
            'status' => 'enrolled',
        ]);
        foreach ($statuses as $date => $status) {
            Attendance::create([
                'training_session_id' => $this->session->id,
                'learner_user_id' => $learner->id,
                'session_date' => $date,
                'status' => $status,
                'recorded_by' => $this->admin->id,
                'recorded_at' => now(),
            ]);
        }

        return $learner;
    }

    private function progress(User $learner): array
    {
        return $this->actingAs($this->admin)
            ->getJson("/api/learners/{$learner->id}/stats")
            ->assertOk()
            ->json('stats.courses_progress.0');
    }

    public function test_full_attendance_on_a_course_without_modules_is_100_percent(): void
    {
        $learner = $this->learnerPresentOn(['2026-12-18' => 'present', '2026-12-19' => 'present']);

        $progress = $this->progress($learner);

        $this->assertEquals(100, $progress['progress_percent']);
        $this->assertSame(2, $progress['completed_slots']);
        $this->assertSame(2, $progress['total_slots']);
    }

    public function test_progress_counts_seances_held_for_the_whole_session(): void
    {
        $this->learnerPresentOn(['2026-12-18' => 'present', '2026-12-19' => 'present']);
        $learner = $this->learnerPresentOn(['2026-12-18' => 'present', '2026-12-19' => 'absent']);

        $progress = $this->progress($learner);

        $this->assertEquals(50, $progress['progress_percent']);
        $this->assertSame(1, $progress['completed_slots']);
        $this->assertSame(2, $progress['total_slots']);
    }
}
