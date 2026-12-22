<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Country;
use App\Models\Course;
use App\Models\LearnerSessionValidation;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearnerSessionValidationModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_validation_per_learner_and_session(): void
    {
        $country = Country::create([
            'name' => 'Cameroun',
            'code' => 'CM',
            'currency_code' => 'XAF',
            'exchange_rate' => 1.0,
            'phone_code' => '237',
        ]);

        $agency = Agency::create([
            'name' => 'Douala',
            'code' => 'DLA',
            'country_id' => $country->id,
            'country' => 'Cameroun',
            'city' => 'Douala',
        ]);

        $course = Course::factory()->create(['agency_id' => $agency->id]);
        $session = TrainingSession::create([
            'course_id' => $course->id,
            'agency_id' => $agency->id,
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
            'status' => TrainingSession::STATUS_ONGOING,
        ]);

        $learner = User::factory()->create();

        $validation = LearnerSessionValidation::create([
            'learner_user_id' => $learner->id,
            'training_session_id' => $session->id,
            'content' => 'Très bonne séance, formateur clair.',
            'satisfaction' => 5,
            'validated_at' => now(),
        ]);

        $this->assertEquals($learner->id, $validation->learner->id);
        $this->assertEquals($session->id, $validation->session->id);

        $this->expectException(QueryException::class);

        LearnerSessionValidation::create([
            'learner_user_id' => $learner->id,
            'training_session_id' => $session->id,
            'content' => 'Deuxième tentative sur la même session.',
            'satisfaction' => 4,
            'validated_at' => now(),
        ]);
    }
}
