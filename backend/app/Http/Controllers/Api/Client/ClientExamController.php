<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\FormationEnrollment;
use App\Services\ExamGradingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use OpenApi\Attributes as OA;

class ClientExamController extends Controller
{
    public function __construct(private readonly ExamGradingService $grading) {}

    #[OA\Get(
        path: '/api/client/exams',
        summary: 'Lister les examens publiés des formations de l\'apprenant',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Liste des examens'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $courseIds = FormationEnrollment::where('learner_user_id', $user->id)
            ->active()
            ->pluck('course_id')
            ->unique()
            ->values();

        $exams = Exam::where('status', Exam::STATUS_PUBLISHED)
            ->whereIn('course_id', $courseIds)
            ->with(['course:id,name', 'questions:id,exam_id,points'])
            ->orderBy('title')
            ->get();

        $attemptsByExam = ExamAttempt::where('learner_user_id', $user->id)
            ->whereIn('exam_id', $exams->pluck('id'))
            ->orderBy('attempt_number')
            ->get()
            ->groupBy('exam_id');

        return response()->json($exams->map(function (Exam $exam) use ($attemptsByExam) {
            $attempts = $attemptsByExam->get($exam->id, collect());
            $openAttempt = $attempts->first(fn (ExamAttempt $a) => $a->submitted_at === null);
            $scores = $attempts->pluck('score')->filter(fn ($score) => $score !== null);

            return [
                'id' => $exam->id,
                'course_id' => $exam->course_id,
                'course_name' => $exam->course?->name,
                'title' => $exam->title,
                'duration_minutes' => $exam->duration_minutes,
                'pass_score' => (float) $exam->pass_score,
                'max_attempts' => $exam->max_attempts,
                'questions_count' => $exam->questions->count(),
                'attempts_used' => $attempts->count(),
                'best_score' => $scores->isEmpty() ? null : (float) $scores->max(),
                'passed' => $attempts->contains(fn (ExamAttempt $a) => $a->passed === true),
                'open_attempt' => $openAttempt ? [
                    'id' => $openAttempt->id,
                    'attempt_number' => $openAttempt->attempt_number,
                    'started_at' => $openAttempt->started_at?->toIso8601String(),
                    'deadline_at' => $openAttempt->deadline_at?->toIso8601String(),
                ] : null,
            ];
        })->values());
    }

    #[OA\Post(
        path: '/api/client/exams/{exam}/attempts',
        summary: 'Démarrer une tentative d\'examen',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Tentative démarrée'),
            new OA\Response(response: 403, description: 'Apprenant non inscrit à la formation'),
            new OA\Response(response: 422, description: 'Tentative ouverte ou nombre de tentatives atteint'),
        ]
    )]
    public function startAttempt(Request $request, Exam $exam): JsonResponse
    {
        if ($exam->status !== Exam::STATUS_PUBLISHED) {
            abort(404, 'Examen introuvable.');
        }

        $user = $request->user();

        $enrolled = FormationEnrollment::where('learner_user_id', $user->id)
            ->where('course_id', $exam->course_id)
            ->active()
            ->exists();

        if (! $enrolled) {
            abort(403, "Vous n'êtes pas inscrit à la formation de cet examen.");
        }

        // Une tentative expirée non soumise est clôturée à 0 %.
        $previous = ExamAttempt::where('exam_id', $exam->id)
            ->where('learner_user_id', $user->id)
            ->whereNull('submitted_at')
            ->get();

        foreach ($previous as $attempt) {
            if ($attempt->deadline_at && now()->greaterThan($attempt->deadline_at)) {
                $attempt->update([
                    'score' => 0,
                    'passed' => false,
                    'submitted_at' => now(),
                ]);
            }
        }

        $attempts = ExamAttempt::where('exam_id', $exam->id)
            ->where('learner_user_id', $user->id)
            ->orderByDesc('attempt_number')
            ->get();

        if ($attempts->contains(fn (ExamAttempt $a) => $a->submitted_at === null)) {
            return response()->json([
                'message' => 'Une tentative est déjà en cours pour cet examen.',
            ], 422);
        }

        if ($attempts->count() >= $exam->max_attempts) {
            return response()->json([
                'message' => 'Vous avez utilisé toutes les tentatives autorisées pour cet examen.',
            ], 422);
        }

        $startedAt = now();
        $attempt = ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $user->id,
            'attempt_number' => ($attempts->max('attempt_number') ?? 0) + 1,
            'started_at' => $startedAt,
            'deadline_at' => $startedAt->copy()->addMinutes($exam->duration_minutes),
        ]);

        return response()->json($this->presentAttempt($attempt, $exam), 201);
    }

    #[OA\Get(
        path: '/api/client/exam-attempts/{attempt}',
        summary: 'Reprendre une tentative d\'examen en cours',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Tentative avec questions (sans bonne réponse)'),
            new OA\Response(response: 403, description: 'Tentative d\'un autre apprenant'),
            new OA\Response(response: 422, description: 'Tentative déjà soumise'),
        ]
    )]
    public function showAttempt(Request $request, ExamAttempt $attempt): JsonResponse
    {
        if ($attempt->learner_user_id !== $request->user()->id) {
            abort(403, "Cette tentative ne vous appartient pas.");
        }

        if ($attempt->submitted_at !== null) {
            return response()->json([
                'message' => 'Cette tentative a déjà été soumise.',
            ], 422);
        }

        $attempt->loadMissing('exam');

        return response()->json($this->presentAttempt($attempt, $attempt->exam));
    }

    /** @return array<string, mixed> */
    private function presentAttempt(ExamAttempt $attempt, Exam $exam): array
    {
        $exam->load(['questions' => fn ($q) => $q->with(['choices' => fn ($c) => $c->select('id', 'question_id', 'position', 'label')])
            ->select('id', 'exam_id', 'position', 'prompt', 'type', 'points')]);

        return [
            'id' => $attempt->id,
            'exam_id' => $exam->id,
            'title' => $exam->title,
            'attempt_number' => $attempt->attempt_number,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'duration_minutes' => $exam->duration_minutes,
            'pass_score' => (float) $exam->pass_score,
            'questions' => $exam->questions->map(fn (ExamQuestion $question) => [
                'id' => $question->id,
                'position' => $question->position,
                'prompt' => $question->prompt,
                'type' => $question->type,
                'points' => $question->points,
                'choices' => $question->choices->map(fn ($choice) => [
                    'id' => $choice->id,
                    'position' => $choice->position,
                    'label' => $choice->label,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    #[OA\Post(
        path: '/api/client/exam-attempts/{attempt}/submit',
        summary: 'Soumettre une tentative d\'examen',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Tentative corrigée : score et verdict'),
            new OA\Response(response: 403, description: 'Tentative d\'un autre apprenant'),
            new OA\Response(response: 422, description: 'Déjà soumise ou hors délai'),
        ]
    )]
    public function submit(Request $request, ExamAttempt $attempt): JsonResponse
    {
        if ($attempt->learner_user_id !== $request->user()->id) {
            abort(403, "Cette tentative ne vous appartient pas.");
        }

        if ($attempt->submitted_at !== null) {
            return response()->json([
                'message' => 'Cette tentative a déjà été soumise.',
            ], 422);
        }

        $validated = $request->validate([
            'answers' => ['sometimes', 'array'],
            'answers.*.question_id' => ['required', 'uuid'],
            'answers.*.choice_ids' => ['sometimes', 'array'],
            'answers.*.choice_ids.*' => ['uuid'],
        ]);

        if ($attempt->deadline_at && now()->greaterThan($attempt->deadline_at)) {
            $attempt->update([
                'score' => 0,
                'passed' => false,
                'submitted_at' => now(),
            ]);

            return response()->json([
                'message' => "Le délai de l'examen est dépassé : la tentative est clôturée avec un score de 0 %.",
                'score' => 0,
                'passed' => false,
            ], 422);
        }

        $attempt->loadMissing('exam.questions.choices');
        $questions = $attempt->exam->questions->keyBy('id');

        foreach ($validated['answers'] ?? [] as $answerData) {
            $question = $questions->get($answerData['question_id']);
            if (! $question) {
                continue;
            }

            $validChoiceIds = $question->choices->pluck('id')->all();
            $choiceIds = collect($answerData['choice_ids'] ?? [])
                ->filter(fn ($id) => in_array($id, $validChoiceIds, true))
                ->unique()
                ->values()
                ->all();

            ExamAnswer::updateOrCreate(
                ['attempt_id' => $attempt->id, 'question_id' => $question->id],
                ['choice_ids' => $choiceIds],
            );
        }

        $graded = $this->grading->grade($attempt->fresh('answers'));

        return response()->json([
            'id' => $graded->id,
            'score' => (float) $graded->score,
            'passed' => (bool) $graded->passed,
            'submitted_at' => $graded->submitted_at?->toIso8601String(),
        ]);
    }
}
