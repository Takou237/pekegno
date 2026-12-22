<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\ExamQuestion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_exam_relations_and_attempt_uniqueness(): void
    {
        $course = Course::factory()->create();
        $exam = Exam::create([
            'course_id' => $course->id,
            'title' => 'Examen final',
            'duration_minutes' => 30,
        ]);

        $this->assertSame(Exam::STATUS_DRAFT, $exam->status);
        $this->assertSame('50.00', $exam->pass_score);

        $q1 = ExamQuestion::create([
            'exam_id' => $exam->id,
            'position' => 1,
            'prompt' => 'Quelle est la capitale du Cameroun ?',
            'type' => ExamQuestion::TYPE_SINGLE,
            'points' => 2,
        ]);
        $q2 = ExamQuestion::create([
            'exam_id' => $exam->id,
            'position' => 2,
            'prompt' => 'Quels réseaux sociaux sont cités ?',
            'type' => ExamQuestion::TYPE_MULTIPLE,
            'points' => 1,
        ]);

        $q1->choices()->createMany([
            ['position' => 1, 'label' => 'Douala', 'is_correct' => false],
            ['position' => 2, 'label' => 'Yaoundé', 'is_correct' => true],
        ]);
        $q2->choices()->create([
            'position' => 1, 'label' => 'Facebook', 'is_correct' => true,
        ]);

        $exam->refresh();
        $this->assertCount(2, $exam->questions);
        $this->assertSame($course->id, $exam->course->id);
        $this->assertCount(2, $q1->choices);
        $this->assertSame($q2->id, $q2->choices->first()->question->id);
        $this->assertSame(3, ExamChoice::whereIn('question_id', [$q1->id, $q2->id])->count());

        $learner = User::factory()->create();
        ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $learner->id,
            'attempt_number' => 1,
            'started_at' => now(),
            'deadline_at' => now()->addMinutes(30),
        ]);

        $this->expectException(QueryException::class);
        ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $learner->id,
            'attempt_number' => 1,
            'started_at' => now(),
            'deadline_at' => now()->addMinutes(30),
        ]);
    }

    public function test_attempt_has_answers_relation(): void
    {
        $course = Course::factory()->create();
        $exam = Exam::create([
            'course_id' => $course->id,
            'title' => 'Examen',
            'duration_minutes' => 15,
        ]);
        $question = ExamQuestion::create([
            'exam_id' => $exam->id,
            'position' => 1,
            'prompt' => 'Question ?',
        ]);
        $choice = $question->choices()->create([
            'position' => 1,
            'label' => 'Réponse',
            'is_correct' => true,
        ]);
        $learner = User::factory()->create();
        $attempt = ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $learner->id,
            'attempt_number' => 1,
            'started_at' => now(),
            'deadline_at' => now()->addMinutes(15),
        ]);
        $attempt->answers()->create([
            'question_id' => $question->id,
            'choice_ids' => [$choice->id],
        ]);

        $this->assertCount(1, $attempt->fresh()->answers);
        $this->assertSame([$choice->id], $attempt->fresh()->answers->first()->choice_ids);
    }
}
