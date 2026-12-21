<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\LearnerSessionValidation;
use App\Models\SessionParticipant;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ClientSessionValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $learner;

    private TrainingSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->learner = User::factory()->create([
            'first_name' => 'Awa',
            'last_name' => 'Diop',
        ]);
        $this->actingAsClient($this->learner);

        $course = Course::factory()->create(['name' => 'Community Management']);
        $this->session = TrainingSession::create([
            'course_id' => $course->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        $enrollment = FormationEnrollment::create([
            'course_id' => $course->id,
            'learner_user_id' => $this->learner->id,
            'enrolled_at' => now()->subDays(2),
            'status' => FormationEnrollment::STATUS_ENROLLED,
        ]);

        SessionParticipant::create([
            'training_session_id' => $this->session->id,
            'formation_enrollment_id' => $enrollment->id,
            'status' => 'enrolled',
        ]);
    }

    private function actingAsClient(User $client): void
    {
        $client->withAccessToken($client->createToken('client-token')->accessToken);
        $this->actingAs($client, 'sanctum');
    }

    public function test_participant_can_validate_started_session(): void
    {
        $response = $this->postJson('/api/client/session-validations', [
            'training_session_id' => $this->session->id,
            'content' => 'Formation très utile et bien animée.',
            'satisfaction' => 5,
        ])->assertStatus(201);

        $response->assertJson([
            'training_session_id' => $this->session->id,
            'content' => 'Formation très utile et bien animée.',
            'satisfaction' => 5,
        ]);

        $this->assertDatabaseHas('learner_session_validations', [
            'learner_user_id' => $this->learner->id,
            'training_session_id' => $this->session->id,
            'satisfaction' => 5,
        ]);
    }

    public function test_non_participant_cannot_validate_session(): void
    {
        $other = User::factory()->create();
        $this->actingAsClient($other);

        $this->postJson('/api/client/session-validations', [
            'training_session_id' => $this->session->id,
            'content' => 'Je ne suis pas inscrit à cette session.',
            'satisfaction' => 4,
        ])->assertStatus(403);
    }

    public function test_cannot_validate_session_that_has_not_started(): void
    {
        $future = TrainingSession::create([
            'course_id' => $this->session->course_id,
            'start_at' => now()->addDay(),
            'end_at' => now()->addDays(2),
        ]);
        $enrollment = FormationEnrollment::where('learner_user_id', $this->learner->id)->firstOrFail();
        SessionParticipant::create([
            'training_session_id' => $future->id,
            'formation_enrollment_id' => $enrollment->id,
            'status' => 'enrolled',
        ]);

        $this->postJson('/api/client/session-validations', [
            'training_session_id' => $future->id,
            'content' => 'Session future donc pas encore suivie.',
            'satisfaction' => 4,
        ])->assertStatus(422);
    }

    public function test_cannot_validate_same_session_twice(): void
    {
        LearnerSessionValidation::create([
            'learner_user_id' => $this->learner->id,
            'training_session_id' => $this->session->id,
            'content' => 'Première validation de session.',
            'satisfaction' => 5,
            'validated_at' => now(),
        ]);

        $this->postJson('/api/client/session-validations', [
            'training_session_id' => $this->session->id,
            'content' => 'Deuxième validation de session.',
            'satisfaction' => 4,
        ])->assertStatus(422);
    }

    public function test_observation_too_short_is_rejected(): void
    {
        $this->postJson('/api/client/session-validations', [
            'training_session_id' => $this->session->id,
            'content' => 'Court',
            'satisfaction' => 4,
        ])->assertStatus(422)->assertJsonValidationErrors('content');
    }

    public function test_index_lists_followed_session_and_its_validation(): void
    {
        $before = $this->getJson('/api/client/session-validations')->assertOk()->json();
        $this->assertCount(1, $before);
        $this->assertSame($this->session->id, $before[0]['session_id']);
        $this->assertSame('Community Management', $before[0]['course_name']);
        $this->assertNull($before[0]['validation']);

        $this->postJson('/api/client/session-validations', [
            'training_session_id' => $this->session->id,
            'content' => 'Contenu clair et pratique.',
            'satisfaction' => 4,
        ])->assertStatus(201);

        $after = $this->getJson('/api/client/session-validations')->assertOk()->json();
        $this->assertCount(1, $after);
        $this->assertNotNull($after[0]['validation']);
        $this->assertSame('Contenu clair et pratique.', $after[0]['validation']['content']);
        $this->assertSame(4, $after[0]['validation']['satisfaction']);
    }
}
