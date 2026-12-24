<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\ExamQuestion;
use App\Models\FormationEnrollment;
use App\Models\User;
use App\Services\CertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Réunion du 23/12 sur les examens : images, correction après la dernière
 * tentative, temps par question (sans retour en arrière), durée facultative,
 * points partiels, examen obligatoire ou non pour le certificat.
 */
class ExamMeetingChangesTest extends TestCase
{
    use RefreshDatabase;

    private User $learner;

    private Course $course;

    private FormationEnrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->learner = User::factory()->create();
        $this->learner->withAccessToken($this->learner->createToken('client-token')->accessToken);
        $this->actingAs($this->learner, 'sanctum');

        $this->course = Course::factory()->create(['name' => 'Community Management']);
        $this->enrollment = FormationEnrollment::create([
            'course_id' => $this->course->id,
            'learner_user_id' => $this->learner->id,
            'enrolled_at' => now()->subDay(),
            'status' => FormationEnrollment::STATUS_ENROLLED,
        ]);
    }

    /**
     * @param  list<int|null>  $timeLimits  temps par question (null = sans limite)
     * @return array{exam: Exam, questions: list<ExamQuestion>, good: list<ExamChoice>, bad: list<ExamChoice>}
     */
    private function makeExam(array $timeLimits = [null, null], ?int $duration = 30, int $maxAttempts = 1): array
    {
        $exam = Exam::create([
            'course_id' => $this->course->id,
            'title' => 'Examen',
            'duration_minutes' => $duration,
            'pass_score' => 50,
            'max_attempts' => $maxAttempts,
            'status' => Exam::STATUS_PUBLISHED,
        ]);

        $questions = $good = $bad = [];
        foreach ($timeLimits as $i => $limit) {
            $question = ExamQuestion::create([
                'exam_id' => $exam->id,
                'position' => $i + 1,
                'prompt' => 'Question '.($i + 1),
                'type' => ExamQuestion::TYPE_SINGLE,
                'points' => 1,
                'time_limit_seconds' => $limit,
                'images' => ['https://exemple.test/q'.($i + 1).'.png'],
            ]);
            $good[] = $question->choices()->create(['position' => 1, 'label' => 'Bonne', 'is_correct' => true, 'images' => ['https://exemple.test/c.png']]);
            $bad[] = $question->choices()->create(['position' => 2, 'label' => 'Mauvaise', 'is_correct' => false]);
            $questions[] = $question;
        }

        return ['exam' => $exam, 'questions' => $questions, 'good' => $good, 'bad' => $bad];
    }

    public function test_exam_without_duration_has_no_deadline(): void
    {
        ['exam' => $exam, 'questions' => $q, 'good' => $good] = $this->makeExam(duration: null);

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        $this->assertNull($attempt['deadline_at']);
        $this->assertFalse($attempt['sequential']);

        $this->travel(3)->days();

        $this->getJson("/api/client/exam-attempts/{$attempt['id']}")->assertOk();
        $result = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", [
            'answers' => [['question_id' => $q[0]->id, 'choice_ids' => [$good[0]->id]]],
        ])->assertOk()->json();

        $this->assertEquals(50, $result['score']);
    }

    public function test_images_are_shown_to_learner_without_correct_answers(): void
    {
        ['exam' => $exam] = $this->makeExam();

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();

        $this->assertSame(['https://exemple.test/q1.png'], $attempt['questions'][0]['images']);
        $this->assertSame(['https://exemple.test/c.png'], $attempt['questions'][0]['choices'][0]['images']);
        $this->assertStringNotContainsString('is_correct', json_encode($attempt));
    }

    public function test_multiple_question_partial_points_never_negative(): void
    {
        ['exam' => $exam] = $this->makeExam([null]);
        $question = ExamQuestion::create([
            'exam_id' => $exam->id, 'position' => 2, 'prompt' => 'Multiple', 'type' => ExamQuestion::TYPE_MULTIPLE, 'points' => 4,
        ]);
        $a = $question->choices()->create(['position' => 1, 'label' => 'A', 'is_correct' => true]);
        $b = $question->choices()->create(['position' => 2, 'label' => 'B', 'is_correct' => true]);
        $c = $question->choices()->create(['position' => 3, 'label' => 'C', 'is_correct' => false]);
        $d = $question->choices()->create(['position' => 4, 'label' => 'D', 'is_correct' => false]);

        $cases = [
            [[$a->id, $b->id], 4.0],          // tout juste
            [[$a->id], 2.0],                  // 1 bonne sur 2
            [[$a->id, $c->id], 0.0],          // 1 bonne − 1 mauvaise
            [[$a->id, $b->id, $c->id], 2.0],  // 2 bonnes − 1 mauvaise
            [[$a->id, $b->id, $c->id, $d->id], 0.0], // tout cocher ne rapporte rien
            [[$c->id, $d->id], 0.0],          // jamais négatif
        ];

        $grading = app(\App\Services\ExamGradingService::class);
        foreach ($cases as $i => [$chosen, $expected]) {
            $attempt = ExamAttempt::create([
                'exam_id' => $exam->id, 'learner_user_id' => $this->learner->id, 'attempt_number' => $i + 1,
                'started_at' => now(), 'deadline_at' => null,
            ]);
            $attempt->answers()->create(['question_id' => $question->id, 'choice_ids' => $chosen]);

            $row = collect($grading->breakdown($attempt)['questions'])->firstWhere('question.id', $question->id);
            $this->assertEquals($expected, $row['earned'], "cas {$i}");
        }
    }

    public function test_sequential_exam_shows_one_question_and_forbids_going_back(): void
    {
        ['exam' => $exam, 'questions' => $q, 'good' => $good, 'bad' => $bad] = $this->makeExam([30, 30, null]);

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        $this->assertTrue($attempt['sequential']);
        $this->assertSame(3, $attempt['questions_count']);
        $this->assertSame(1, $attempt['current_position']);
        $this->assertCount(1, $attempt['questions']);
        $this->assertSame($q[0]->id, $attempt['questions'][0]['id']);
        $this->assertNotNull($attempt['question_deadline_at']);

        $next = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[0]->id, 'choice_ids' => [$good[0]->id],
        ])->assertOk()->json();
        $this->assertFalse($next['finished']);
        $this->assertSame($q[1]->id, $next['attempt']['questions'][0]['id']);

        // Retour en arrière refusé.
        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[0]->id, 'choice_ids' => [$bad[0]->id],
        ])->assertStatus(422);

        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[1]->id, 'choice_ids' => [$bad[1]->id],
        ])->assertOk();

        // Dernière question sans limite de temps : la réponse termine l'examen.
        $done = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[2]->id, 'choice_ids' => [$good[2]->id],
        ])->assertOk()->json();

        $this->assertTrue($done['finished']);
        $this->assertEquals(66.67, $done['result']['score']);
        $this->assertEquals(2, $done['result']['earned_points']);
        $this->assertSame(3, $done['result']['total_points']);
        $saved = \App\Models\ExamAnswer::where('attempt_id', $attempt['id'])->where('question_id', $q[0]->id)->firstOrFail();
        $this->assertSame([$good[0]->id], $saved->choice_ids);
    }

    public function test_sequential_question_expires_and_moves_on(): void
    {
        ['exam' => $exam, 'questions' => $q, 'good' => $good] = $this->makeExam([20, 20, 20], duration: null);

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();

        // 20 s + 10 s de tolérance dépassés sur la question 1 : elle est passée.
        $this->travel(35)->seconds();
        $state = $this->getJson("/api/client/exam-attempts/{$attempt['id']}")->assertOk()->json();
        $this->assertSame(2, $state['current_position']);

        // Réponse tardive à la question 1 refusée.
        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[0]->id, 'choice_ids' => [$good[0]->id],
        ])->assertStatus(422);

        // Réponse arrivant dans la tolérance de la question 2 : acceptée.
        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[1]->id, 'choice_ids' => [$good[1]->id],
        ])->assertOk();

        // L'apprenant ferme la page : la question 3 expire, la tentative est corrigée.
        $this->travel(5)->minutes();
        $this->getJson("/api/client/exam-attempts/{$attempt['id']}")->assertStatus(422);

        $closed = ExamAttempt::findOrFail($attempt['id']);
        $this->assertNotNull($closed->submitted_at);
        $this->assertEquals(33.33, (float) $closed->score);
    }

    public function test_sequential_exam_global_deadline_grades_saved_answers(): void
    {
        ['exam' => $exam, 'questions' => $q, 'good' => $good] = $this->makeExam([null, null], duration: 1);

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        // Questions sans limite : séquentiel seulement si une question a un temps.
        $this->assertFalse($attempt['sequential']);

        ['exam' => $seq, 'questions' => $sq, 'good' => $sgood] = $this->makeExam([600, 600], duration: 1);
        $attempt = $this->postJson("/api/client/exams/{$seq->id}/attempts")->assertStatus(201)->json();
        $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $sq[0]->id, 'choice_ids' => [$sgood[0]->id],
        ])->assertOk();

        $this->travel(2)->minutes();
        $res = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/submit", ['answers' => []])->assertStatus(422)->json();
        $this->assertEquals(50, $res['score']);
    }

    public function test_correction_only_after_last_attempt(): void
    {
        ['exam' => $exam, 'questions' => $q, 'good' => $good, 'bad' => $bad] = $this->makeExam(maxAttempts: 2);

        $first = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        $result = $this->postJson("/api/client/exam-attempts/{$first['id']}/submit", [
            'answers' => [
                ['question_id' => $q[0]->id, 'choice_ids' => [$good[0]->id]],
                ['question_id' => $q[1]->id, 'choice_ids' => [$bad[1]->id]],
            ],
        ])->assertOk()->json();
        $this->assertFalse($result['correction_available']);

        $this->getJson("/api/client/exam-attempts/{$first['id']}/correction")->assertStatus(403);
        $list = $this->getJson('/api/client/exams')->assertOk()->json();
        $this->assertFalse($list[0]['correction_available']);
        $this->assertStringNotContainsString('is_correct', json_encode($list));

        $second = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        $this->getJson("/api/client/exam-attempts/{$first['id']}/correction")->assertStatus(403);
        $result = $this->postJson("/api/client/exam-attempts/{$second['id']}/submit", ['answers' => []])->assertOk()->json();
        $this->assertTrue($result['correction_available']);

        $list = $this->getJson('/api/client/exams')->assertOk()->json();
        $this->assertTrue($list[0]['correction_available']);
        $this->assertCount(2, $list[0]['attempts']);

        $correction = $this->getJson("/api/client/exam-attempts/{$first['id']}/correction")->assertOk()->json();
        $this->assertEquals(50, $correction['score']);
        $this->assertEquals(1, $correction['earned_points']);
        $this->assertSame(2, $correction['total_points']);
        $this->assertEquals(1, $correction['questions'][0]['earned']);
        $this->assertTrue($correction['questions'][0]['choices'][0]['is_correct']);
        $this->assertTrue($correction['questions'][0]['choices'][0]['chosen']);
        $this->assertEquals(0, $correction['questions'][1]['earned']);
        $this->assertTrue($correction['questions'][1]['choices'][1]['chosen']);
        $this->assertFalse($correction['questions'][1]['choices'][1]['is_correct']);
        $this->assertSame(['https://exemple.test/q1.png'], $correction['questions'][0]['images']);

        // Correction d'un autre apprenant : interdite.
        $other = User::factory()->create();
        $other->withAccessToken($other->createToken('client-token')->accessToken);
        $this->actingAs($other, 'sanctum');
        $this->getJson("/api/client/exam-attempts/{$first['id']}/correction")->assertStatus(403);
    }

    public function test_exam_question_time_applies_to_all_questions_and_question_time_wins(): void
    {
        // Q1 sans temps propre (prend celui de l'examen : 60 s), Q2 avec 20 s (prioritaire).
        ['exam' => $exam, 'questions' => $q, 'good' => $good] = $this->makeExam([null, 20], duration: null);
        $exam->update(['default_question_seconds' => 60]);

        $attempt = $this->postJson("/api/client/exams/{$exam->id}/attempts")->assertStatus(201)->json();
        $this->assertTrue($attempt['sequential']);
        $this->assertSame(60, $attempt['questions'][0]['time_limit_seconds']);

        // 35 s : la Q1 (60 s) n'est pas encore expirée.
        $this->travel(35)->seconds();
        $state = $this->getJson("/api/client/exam-attempts/{$attempt['id']}")->assertOk()->json();
        $this->assertSame(1, $state['current_position']);

        $next = $this->postJson("/api/client/exam-attempts/{$attempt['id']}/answer", [
            'question_id' => $q[0]->id, 'choice_ids' => [$good[0]->id],
        ])->assertOk()->json();
        $this->assertSame(20, $next['attempt']['questions'][0]['time_limit_seconds']);

        // 31 s plus tard : la Q2 (20 s + 10 s de tolérance) est expirée, l'examen est corrigé.
        $this->travel(31)->seconds();
        $this->getJson("/api/client/exam-attempts/{$attempt['id']}")->assertStatus(422);
        $this->assertEquals(50, (float) ExamAttempt::findOrFail($attempt['id'])->score);
    }

    public function test_exam_not_required_for_certificate_when_course_box_unchecked(): void
    {
        $this->makeExam();
        $service = app(CertificateService::class);

        $this->assertTrue($this->course->fresh()->exam_required_for_certificate);
        $this->assertSame(['Examen non réussi : Examen'], $service->examBlockers($this->enrollment->fresh()));

        $this->course->update(['exam_required_for_certificate' => false]);

        $service = app()->make(CertificateService::class);
        $this->assertSame([], $service->examBlockers($this->enrollment->fresh()));
        $this->assertTrue($service->examStatus($this->enrollment->fresh())['all_passed']);
    }
}
