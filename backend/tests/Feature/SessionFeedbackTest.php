<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\LearnerSessionValidation;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    public function test_course_feedback_aggregates_validations_and_missing_ones(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'super-admin')->value('id'),
        ]);
        $this->actingAs($admin, 'sanctum');

        $course = Course::factory()->create(['name' => 'Community Management']);
        $trainer = Trainer::create([
            'first_name' => 'Paul',
            'last_name' => 'Formateur',
            'email' => 'paul@example.com',
            'is_active' => true,
        ]);
        $session = TrainingSession::create([
            'course_id' => $course->id,
            'trainer_id' => $trainer->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        $awa = User::factory()->create(['first_name' => 'Awa', 'last_name' => 'Diop']);
        $jean = User::factory()->create(['first_name' => 'Jean', 'last_name' => 'Mbarga']);

        foreach ([$awa, $jean] as $learner) {
            $enrollment = FormationEnrollment::create([
                'course_id' => $course->id,
                'learner_user_id' => $learner->id,
                'enrolled_at' => now()->subDays(2),
                'status' => FormationEnrollment::STATUS_ENROLLED,
            ]);
            SessionParticipant::create([
                'training_session_id' => $session->id,
                'formation_enrollment_id' => $enrollment->id,
                'status' => 'enrolled',
            ]);
        }

        LearnerSessionValidation::create([
            'learner_user_id' => $awa->id,
            'training_session_id' => $session->id,
            'content' => 'Formation claire et complète.',
            'satisfaction' => 4,
            'validated_at' => now(),
        ]);

        $response = $this->getJson("/api/courses/{$course->id}/session-feedback")->assertOk();
        $data = $response->json();

        $this->assertEquals(4.0, $data['average_satisfaction']);
        $this->assertCount(1, $data['sessions']);

        $row = $data['sessions'][0];
        $this->assertSame($session->id, $row['session_id']);
        $this->assertSame('Paul Formateur', $row['trainer_name']);
        $this->assertSame(1, $row['validations_count']);
        $this->assertSame(2, $row['expected_count']);
        $this->assertEquals(4.0, $row['average_satisfaction']);
        $this->assertCount(1, $row['not_validated']);
        $this->assertSame('Jean Mbarga', $row['not_validated'][0]['learner_name']);

        $this->assertCount(1, $data['observations']);
        $this->assertSame('Awa Diop', $data['observations'][0]['learner_name']);
        $this->assertSame('Formation claire et complète.', $data['observations'][0]['content']);
        $this->assertSame(4, $data['observations'][0]['satisfaction']);
    }

    public function test_course_feedback_requires_presences_permission(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        $course = Course::factory()->create();

        $this->getJson("/api/courses/{$course->id}/session-feedback")->assertStatus(403);
    }
}
