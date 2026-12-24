<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\ExamQuestion;
use App\Models\FormationEnrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ClientExamTest extends TestCase
{
    use RefreshDatabase;

    private User $learner;

    private Exam $exam;

    private ExamQuestion $single;

    private ExamQuestion $multiple;

    /** @var array<string, ExamChoice> */
    private array $choices = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->learner = User::factory()->create();
        $this->actingAsClient($this->learner);

        $course = Course::factory()->create(['name' => 'Community Management']);
        FormationEnrollment::create([
            'course_id' => $course->id,
            'learner_user_id' => $this->learner->id,
            'enrolled_at' => now()->subDay(),
            'status' => FormationEnrollment::STATUS_ENROLLED,
        ]);

        $this->exam = Exam::create([
            'course_id' => $course->id,
            'title' => 'Examen final',
            'duration_minutes' => 30,
            'pass_score' => 50,
            'max_attempts' => 1,
            'status' => Exam::STATUS_PUBLISHED,
        ]);

        $this->single = ExamQuestion::create([
            'exam_id' => $this->exam->id,
            'position' => 1,
            'prompt' => 'Capitale du Cameroun ?',
            'type' => ExamQuestion::TYPE_SINGLE,
            'points' => 2,
        ]);
        $this->choices['single_good'] = $this->single->choices()->create([
            'position' => 1, 'label' => 'Yaoundé', 'is_correct' => true,
        ]);
        $this->choices['single_bad'] = $this->single->choices()->create([
            'position' => 2, 'label' => 'Douala', 'is_correct' => false,
        ]);

        $this->multiple = ExamQuestion::create([
            'exam_id' => $this->exam->id,
            'position' => 2,
            'prompt' => 'Réseaux cités ?',
            'type' => ExamQuestion::TYPE_MULTIPLE,
            'points' => 1,
        ]);
        $this->choices['multi_a'] = $this->multiple->choices()->create([
            'position' => 1, 'label' => 'Facebook', 'is_correct' => true,
        ]);
        $this->choices['multi_b'] = $this->multiple->choices()->create([
            'position' => 2, 'label' => 'TikTok', 'is_correct' => true,
        ]);
        $this->choices['multi_c'] = $this->multiple->choices()->create([
            'position' => 3, 'label' => 'Fax', 'is_correct' => false,
        ]);
    }

    private function actingAsClient(User $client): void
    {
        $client->withAccessToken($client->createToken('client-token')->accessToken);
        $this->actingAs($client, 'sanctum');
    }

    private function startAttempt(): array
    {
        return $this->postJson("/api/client/exams/{$this->exam->id}/attempts")
            ->assertStatus(201)
            ->json();
    }

    public function test_learner_can_start_attempt_and_questions_hide_correctness(): void
    {
        $attempt = $this->startAttempt();

        $this->assertSame($this->exam->id, $attempt['exam_id']);
        $this->assertCount(2, $attempt['questions']);
        $this->assertCount(2, $attempt['questions'][0]['choices']);

        $this->assertStringNotContainsString('is_correct', json_encode($attempt));
        $this->assertDatabaseHas('exam_attempts', [
            'id' => $attempt['id'],
            'learner_user_id' => $this->learner->id,
            'attempt_number' => 1,
        ]);
    }

    public function test_non_enrolled_learner_cannot_start_attempt(): void
    {
        $outsider = User::factory()->create();
        $this->actingAsClient($outsider);

        $this->postJson("/api/client/exams/{$this->exam->id}/attempts")->assertStatus(403);
    }

    public function test_cannot_exceed_max_attempts_or_start_while_attempt_open(): void
    {
        $attempt = $this->startAttempt();

        $this->postJson("/api/client/exams/{$this->exam->id}/attempts")->assertStatus(422);

        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [],
        ])->assertOk();

        $this->postJson("/api/client/exams/{$this->exam->id}/attempts")->assertStatus(422);
    }

    public function test_correct_submission_gives_score_and_pass(): void
    {
        $attempt = $this->startAttempt();

        $result = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [
                ['question_id' => $this->single->id, 'choice_ids' => [$this->choices['single_good']->id]],
                ['question_id' => $this->multiple->id, 'choice_ids' => [
                    $this->choices['multi_a']->id,
                    $this->choices['multi_b']->id,
                ]],
            ],
        ])->assertOk()->json();

        $this->assertEquals(100, $result['score']);
        $this->assertTrue($result['passed']);
    }

    public function test_multiple_question_gives_partial_points(): void
    {
        $attempt = $this->startAttempt();

        $result = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [
                ['question_id' => $this->single->id, 'choice_ids' => [$this->choices['single_good']->id]],
                ['question_id' => $this->multiple->id, 'choice_ids' => [$this->choices['multi_a']->id]],
            ],
        ])->assertOk()->json();

        // Réunion du 23/12 : points partiels. 1 bonne réponse sur 2 → 0,5 point
        // sur la multiple ; 2,5 points sur 3 = 83,33 %.
        $this->assertEquals(83.33, $result['score']);
        $this->assertEquals(2.5, $result['earned_points']);
        $this->assertSame(3, $result['total_points']);
        $this->assertTrue($result['passed']);
    }

    public function test_submission_after_deadline_is_refused_and_attempt_closed_at_zero(): void
    {
        Carbon::setTestNow(now());
        $attempt = $this->startAttempt();

        Carbon::setTestNow(now()->addMinutes(31));

        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [
                ['question_id' => $this->single->id, 'choice_ids' => [$this->choices['single_good']->id]],
            ],
        ])->assertStatus(422);

        $stored = ExamAttempt::findOrFail($attempt['id']);
        $this->assertEquals(0, $stored->score);
        $this->assertFalse($stored->passed);
        $this->assertNotNull($stored->submitted_at);
        $this->assertDatabaseCount('exam_answers', 0);

        Carbon::setTestNow();
    }

    public function test_auto_submission_arriving_just_after_deadline_is_graded(): void
    {
        Carbon::setTestNow(now());
        $attempt = $this->startAttempt();

        Carbon::setTestNow(now()->addMinutes($this->exam->duration_minutes)->addSeconds(10));

        $result = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [
                ['question_id' => $this->single->id, 'choice_ids' => [$this->choices['single_good']->id]],
                ['question_id' => $this->multiple->id, 'choice_ids' => [
                    $this->choices['multi_a']->id,
                    $this->choices['multi_b']->id,
                ]],
            ],
        ])->assertOk()->json();

        $this->assertEquals(100, $result['score']);
        $this->assertTrue($result['passed']);

        Carbon::setTestNow();
    }

    public function test_cannot_resubmit_or_submit_another_learner_attempt(): void
    {
        $attempt = $this->startAttempt();

        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [],
        ])->assertOk();

        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [],
        ])->assertStatus(422);

        $other = User::factory()->create();
        $this->actingAsClient($other);
        $otherAttempt = ExamAttempt::create([
            'exam_id' => $this->exam->id,
            'learner_user_id' => $other->id,
            'attempt_number' => 1,
            'started_at' => now(),
            'deadline_at' => now()->addMinutes(30),
        ]);

        $intruder = User::factory()->create();
        $this->actingAsClient($intruder);
        $this->postJson("/api/client/exam-attempts/{$otherAttempt->id}/submit", [
            'answers' => [],
        ])->assertStatus(403);
    }

    public function test_learner_can_resume_open_attempt_without_is_correct(): void
    {
        $started = $this->startAttempt();

        $resumed = $this->getJson("/api/client/exam-attempts/{$started['id']}")->assertOk()->json();
        $this->assertSame($started['id'], $resumed['id']);
        $this->assertCount(2, $resumed['questions']);
        $this->assertStringNotContainsString('is_correct', json_encode($resumed));

        $other = User::factory()->create();
        $this->actingAsClient($other);
        $this->getJson("/api/client/exam-attempts/{$started['id']}")->assertStatus(403);
    }

    public function test_exam_list_hides_is_correct_and_excludes_drafts(): void
    {
        Exam::create([
            'course_id' => $this->exam->course_id,
            'title' => 'Brouillon',
            'duration_minutes' => 10,
            'status' => Exam::STATUS_DRAFT,
        ]);

        $list = $this->getJson('/api/client/exams')->assertOk()->json();

        $this->assertCount(1, $list);
        $this->assertSame($this->exam->id, $list[0]['id']);
        $this->assertSame(0, $list[0]['attempts_used']);
        $this->assertNull($list[0]['best_score']);
        $this->assertFalse($list[0]['passed']);
        $this->assertStringNotContainsString('is_correct', json_encode($list));

        $draft = Exam::where('title', 'Brouillon')->firstOrFail();
        $this->postJson("/api/client/exams/{$draft->id}/attempts")->assertStatus(404);
    }
}
