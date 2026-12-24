<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\ExamQuestion;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Résultats d'un examen côté encadrement / formateur : inscrits, statut,
 * tentatives, statistiques, correction détaillée, périmètre du formateur.
 */
class ExamResultsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $trainerUser;

    private User $otherTrainerUser;

    private TrainingSession $session;

    private TrainingSession $otherSession;

    private Exam $exam;

    private ExamQuestion $q1;

    private ExamQuestion $q2;

    /** @var array<string, ExamChoice> */
    private array $c = [];

    /** @var array<string, User> */
    private array $learners = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]);
        $trainerRole = Role::where('name', 'formateur')->value('id');
        $this->trainerUser = User::factory()->create(['role_id' => $trainerRole]);
        $this->otherTrainerUser = User::factory()->create(['role_id' => $trainerRole]);
        $trainer = Trainer::create(['user_id' => $this->trainerUser->id, 'first_name' => 'Paul', 'last_name' => 'Formateur', 'email' => $this->trainerUser->email, 'is_active' => true]);
        $otherTrainer = Trainer::create(['user_id' => $this->otherTrainerUser->id, 'first_name' => 'Rita', 'last_name' => 'Autre', 'email' => $this->otherTrainerUser->email, 'is_active' => true]);

        $country = \App\Models\Country::create(['name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF', 'exchange_rate' => 1.0, 'phone_code' => '237']);
        $agency = Agency::create(['name' => 'Douala', 'code' => 'DLA', 'country_id' => $country->id, 'country' => 'Cameroun', 'city' => 'Douala']);
        $course = Course::factory()->create(['name' => 'Community Management']);

        $this->session = TrainingSession::create(['course_id' => $course->id, 'agency_id' => $agency->id, 'trainer_id' => $trainer->id, 'start_at' => now()->subDays(10), 'end_at' => now()->addDay()]);
        $this->otherSession = TrainingSession::create(['course_id' => $course->id, 'agency_id' => $agency->id, 'trainer_id' => $otherTrainer->id, 'start_at' => now()->subDays(5), 'end_at' => now()->addDays(2)]);

        // awa, jean, lea : session de Paul ; marc : session de Rita.
        foreach (['awa' => $this->session, 'jean' => $this->session, 'lea' => $this->session, 'marc' => $this->otherSession] as $name => $session) {
            $user = User::factory()->create(['first_name' => ucfirst($name), 'last_name' => 'Test']);
            $enrollment = FormationEnrollment::create(['course_id' => $course->id, 'learner_user_id' => $user->id, 'enrolled_at' => now()->subDays(20), 'status' => FormationEnrollment::STATUS_ENROLLED]);
            SessionParticipant::create(['training_session_id' => $session->id, 'formation_enrollment_id' => $enrollment->id, 'status' => 'enrolled']);
            $this->learners[$name] = $user;
        }

        $this->exam = Exam::create(['course_id' => $course->id, 'title' => 'Examen final', 'duration_minutes' => null, 'pass_score' => 50, 'max_attempts' => 2, 'status' => Exam::STATUS_PUBLISHED]);
        $this->q1 = ExamQuestion::create(['exam_id' => $this->exam->id, 'position' => 1, 'prompt' => 'Capitale ?', 'type' => 'single', 'points' => 2]);
        $this->c['q1_good'] = $this->q1->choices()->create(['position' => 1, 'label' => 'Yaoundé', 'is_correct' => true]);
        $this->c['q1_bad'] = $this->q1->choices()->create(['position' => 2, 'label' => 'Douala', 'is_correct' => false]);
        $this->q2 = ExamQuestion::create(['exam_id' => $this->exam->id, 'position' => 2, 'prompt' => 'Réseaux ?', 'type' => 'multiple', 'points' => 2]);
        $this->c['q2_a'] = $this->q2->choices()->create(['position' => 1, 'label' => 'Facebook', 'is_correct' => true]);
        $this->c['q2_b'] = $this->q2->choices()->create(['position' => 2, 'label' => 'TikTok', 'is_correct' => true]);
        $this->c['q2_c'] = $this->q2->choices()->create(['position' => 3, 'label' => 'Fax', 'is_correct' => false]);

        // awa : 1re tentative 25 % (échec), 2e 100 % (réussite).
        $this->submitted('awa', 1, [$this->q1->id => [$this->c['q1_bad']->id], $this->q2->id => [$this->c['q2_a']->id]], 25.0, false);
        $this->submitted('awa', 2, [$this->q1->id => [$this->c['q1_good']->id], $this->q2->id => [$this->c['q2_a']->id, $this->c['q2_b']->id]], 100.0, true);
        // jean : 50 % → réussi de justesse (q1 juste, q2 sans réponse).
        $this->submitted('jean', 1, [$this->q1->id => [$this->c['q1_good']->id]], 50.0, true);
        // marc (autre session) : tentative en cours.
        ExamAttempt::create(['exam_id' => $this->exam->id, 'learner_user_id' => $this->learners['marc']->id, 'attempt_number' => 1, 'started_at' => now(), 'deadline_at' => null]);
        // lea : rien.
    }

    /** @param  array<string, list<string>>  $answers */
    private function submitted(string $learner, int $number, array $answers, float $score, bool $passed): ExamAttempt
    {
        $attempt = ExamAttempt::create([
            'exam_id' => $this->exam->id, 'learner_user_id' => $this->learners[$learner]->id, 'attempt_number' => $number,
            'started_at' => now()->subHours(3 - $number), 'deadline_at' => null, 'submitted_at' => now()->subHours(3 - $number)->addMinutes(10),
            'score' => $score, 'passed' => $passed,
        ]);
        foreach ($answers as $questionId => $choiceIds) {
            $attempt->answers()->create(['question_id' => $questionId, 'choice_ids' => $choiceIds]);
        }

        return $attempt;
    }

    /** @return array<string, array<string, mixed>> */
    private function byName(array $results): array
    {
        return collect($results['learners'])->keyBy(fn ($row) => strtolower(explode(' ', $row['learner']['name'])[0]))->all();
    }

    public function test_admin_sees_all_learners_status_and_stats(): void
    {
        $results = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/exams/{$this->exam->id}/results")
            ->assertOk()->json();

        $rows = $this->byName($results);
        $this->assertCount(4, $rows);
        $this->assertSame('passed', $rows['awa']['status']);
        $this->assertSame(2, $rows['awa']['attempts_used']);
        $this->assertEquals(100, $rows['awa']['best_score']);
        $this->assertEquals(4, $rows['awa']['best_points']);
        $this->assertSame('passed', $rows['jean']['status']);
        $this->assertEquals(2, $rows['jean']['best_points']);
        $this->assertSame('in_progress', $rows['marc']['status']);
        $this->assertNull($rows['marc']['best_score']);
        $this->assertSame('not_taken', $rows['lea']['status']);
        $this->assertSame(0, $rows['lea']['attempts_used']);

        $stats = $results['stats'];
        $this->assertSame(4, $stats['enrolled']);
        $this->assertSame(2, $stats['taken']);
        $this->assertSame(2, $stats['passed']);
        $this->assertSame(1, $stats['in_progress']);
        $this->assertSame(1, $stats['not_taken']);
        $this->assertEquals(100, $stats['pass_rate']);
        $this->assertEquals(75, $stats['average_best_score']);   // (100 + 50) / 2
        $this->assertEquals(3, $stats['average_best_points']);   // (4 + 2) / 2
        $this->assertSame(3, $stats['submitted_attempts']);
        $this->assertSame(4, $results['exam']['total_points']);
        $this->assertCount(2, $results['sessions']);

        // Par question, sur les 3 copies rendues.
        [$sq1, $sq2] = $results['questions'];
        $this->assertSame(3, $sq1['copies']);
        $this->assertEquals(66.7, $sq1['correct_rate']);   // awa T2 + jean
        $this->assertEquals(1.33, $sq1['average_earned']); // (0 + 2 + 2) / 3
        $this->assertEquals(33.3, $sq2['correct_rate']);   // awa T2 seulement
        $this->assertSame(2, $sq2['answered']);            // jean n'a pas répondu
        $this->assertEquals(1, $sq2['average_earned']);    // (1 + 2 + 0) / 3
    }

    public function test_session_filter_restricts_learners(): void
    {
        $results = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/exams/{$this->exam->id}/results?training_session_id={$this->otherSession->id}")
            ->assertOk()->json();

        $this->assertSame(['marc'], array_keys($this->byName($results)));
    }

    public function test_trainer_sees_only_learners_of_own_sessions(): void
    {
        $results = $this->actingAs($this->trainerUser, 'sanctum')
            ->getJson("/api/exams/{$this->exam->id}/results")
            ->assertOk()->json();

        $this->assertEqualsCanonicalizing(['awa', 'jean', 'lea'], array_keys($this->byName($results)));
        $this->assertCount(1, $results['sessions']);

        // Session d'un autre formateur : introuvable pour lui.
        $this->getJson("/api/exams/{$this->exam->id}/results?training_session_id={$this->otherSession->id}")->assertStatus(404);
    }

    public function test_review_shows_answers_and_respects_trainer_scope(): void
    {
        $attempt = ExamAttempt::where('learner_user_id', $this->learners['awa']->id)->where('attempt_number', 1)->firstOrFail();

        // Le formateur voit la correction sans attendre la dernière tentative.
        $review = $this->actingAs($this->trainerUser, 'sanctum')
            ->getJson("/api/exam-attempts/{$attempt->id}/review")
            ->assertOk()->json();

        $this->assertSame('Awa Test', $review['learner']['name']);
        $this->assertEquals(1, $review['earned_points']);
        $this->assertSame(4, $review['total_points']);
        $this->assertEquals(0, $review['questions'][0]['earned']);
        $this->assertTrue($review['questions'][0]['choices'][1]['chosen']);
        $this->assertFalse($review['questions'][0]['choices'][1]['is_correct']);
        $this->assertEquals(1, $review['questions'][1]['earned']);

        // L'autre formateur n'a pas Awa dans ses sessions.
        $this->actingAs($this->otherTrainerUser, 'sanctum')
            ->getJson("/api/exam-attempts/{$attempt->id}/review")
            ->assertStatus(403);
    }

    public function test_learner_cannot_read_results(): void
    {
        $this->actingAs($this->learners['awa'], 'sanctum')
            ->getJson("/api/exams/{$this->exam->id}/results")
            ->assertStatus(403);
    }
}
