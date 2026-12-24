<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreExamRequest;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Services\ActivityLogger;
use App\Services\ScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

class ExamController extends Controller
{
    public function __construct(
        private readonly ScopeService $scope,
        private readonly ActivityLogger $logger,
    ) {}

    #[OA\Get(
        path: '/api/courses/{course}/exams',
        summary: 'Lister les examens d\'une formation',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Liste des examens'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function index(Request $request, Course $course): JsonResponse
    {
        $this->assertCourseInScope($request, $course);

        $exams = Exam::where('course_id', $course->id)
            ->with('questions.choices')
            ->orderByDesc('created_at')
            ->get();

        return response()->json($exams->map(fn (Exam $exam) => $this->present($exam))->values());
    }

    #[OA\Post(
        path: '/api/courses/{course}/exams',
        summary: 'Créer un examen en brouillon',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Examen créé'),
            new OA\Response(response: 422, description: 'Erreur de validation'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function store(StoreExamRequest $request, Course $course): JsonResponse
    {
        $this->assertCourseInScope($request, $course);
        $this->assertTrainerTeaches($request, $course);
        $data = $request->validated();

        $exam = DB::transaction(function () use ($data, $course, $request) {
            $exam = Exam::create([
                'course_id' => $course->id,
                'title' => $data['title'],
                'duration_minutes' => $data['duration_minutes'] ?? null,
                'default_question_seconds' => $data['default_question_seconds'] ?? null,
                'pass_score' => $data['pass_score'] ?? 50,
                'max_attempts' => $data['max_attempts'] ?? 1,
                'status' => Exam::STATUS_DRAFT,
            ]);

            $this->syncQuestions($exam, $data['questions']);

            $this->logger->log(
                action: 'created',
                entityType: 'exam',
                entityId: $exam->id,
                description: "Examen « {$exam->title} » créé pour la formation {$course->name}",
                request: $request,
                agencyId: $course->agency_id,
            );

            return $exam;
        });

        return response()->json($this->present($exam->fresh('questions.choices')), 201);
    }

    #[OA\Put(
        path: '/api/exams/{exam}',
        summary: 'Modifier un examen en brouillon',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Examen mis à jour'),
            new OA\Response(response: 422, description: 'Examen publié ou erreur de validation'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function update(StoreExamRequest $request, Exam $exam): JsonResponse
    {
        $exam->loadMissing('course');
        $this->assertCourseInScope($request, $exam->course);
        $this->assertTrainerTeaches($request, $exam->course);

        if ($exam->status !== Exam::STATUS_DRAFT) {
            return response()->json([
                'message' => 'Seul un examen en brouillon peut être modifié.',
            ], 422);
        }

        $data = $request->validated();

        DB::transaction(function () use ($exam, $data, $request) {
            $exam->update([
                'title' => $data['title'],
                'duration_minutes' => $data['duration_minutes'] ?? null,
                'default_question_seconds' => $data['default_question_seconds'] ?? null,
                'pass_score' => $data['pass_score'] ?? $exam->pass_score,
                'max_attempts' => $data['max_attempts'] ?? $exam->max_attempts,
            ]);

            $questionIds = $exam->questions()->pluck('id');
            if ($questionIds->isNotEmpty()) {
                DB::table('exam_choices')->whereIn('question_id', $questionIds)->delete();
                DB::table('exam_questions')->whereIn('id', $questionIds)->delete();
            }

            $this->syncQuestions($exam, $data['questions']);

            $this->logger->log(
                action: 'updated',
                entityType: 'exam',
                entityId: $exam->id,
                description: "Examen « {$exam->title} » modifié",
                request: $request,
                agencyId: $exam->course?->agency_id,
            );
        });

        return response()->json($this->present($exam->fresh('questions.choices')));
    }

    #[OA\Post(
        path: '/api/exams/{exam}/publish',
        summary: 'Publier un examen',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Examen publié'),
            new OA\Response(response: 422, description: 'Examen incomplet'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function publish(Request $request, Exam $exam): JsonResponse
    {
        $exam->loadMissing('course');
        $this->assertCourseInScope($request, $exam->course);
        $this->assertTrainerTeaches($request, $exam->course);

        $exam->load('questions.choices');

        if ($exam->questions->isEmpty()) {
            return response()->json([
                'message' => "L'examen doit contenir au moins une question.",
            ], 422);
        }

        foreach ($exam->questions as $index => $question) {
            $correctCount = $question->choices->where('is_correct', true)->count();
            $position = $index + 1;

            if ($correctCount === 0) {
                return response()->json([
                    'message' => "Question {$position} : au moins une bonne réponse doit être définie.",
                ], 422);
            }

            if ($question->type === ExamQuestion::TYPE_SINGLE && $correctCount > 1) {
                return response()->json([
                    'message' => "Question {$position} : une question à choix unique ne peut avoir qu'une seule bonne réponse.",
                ], 422);
            }
        }

        $exam->update(['status' => Exam::STATUS_PUBLISHED]);

        $this->logger->log(
            action: 'published',
            entityType: 'exam',
            entityId: $exam->id,
            description: "Examen « {$exam->title} » publié",
            request: $request,
            agencyId: $exam->course?->agency_id,
        );

        return response()->json($this->present($exam->fresh('questions.choices')));
    }

    private function syncQuestions(Exam $exam, array $questions): void
    {
        foreach (array_values($questions) as $qIndex => $questionData) {
            $question = ExamQuestion::create([
                'exam_id' => $exam->id,
                'position' => $qIndex + 1,
                'prompt' => $questionData['prompt'],
                'type' => $questionData['type'],
                'points' => $questionData['points'] ?? 1,
                'time_limit_seconds' => $questionData['time_limit_seconds'] ?? null,
                'images' => array_values($questionData['images'] ?? []) ?: null,
            ]);

            foreach (array_values($questionData['choices']) as $cIndex => $choiceData) {
                $question->choices()->create([
                    'position' => $cIndex + 1,
                    'label' => $choiceData['label'],
                    'is_correct' => (bool) ($choiceData['is_correct'] ?? false),
                    'images' => array_values($choiceData['images'] ?? []) ?: null,
                ]);
            }
        }
    }

    private function assertCourseInScope(Request $request, ?Course $course): void
    {
        if (! $course) {
            abort(404, 'Formation introuvable.');
        }

        $agencyIds = $this->scope->agencyIds($request->user());

        if ($agencyIds !== null && $course->agency_id !== null && ! in_array($course->agency_id, $agencyIds, true)) {
            abort(403, "Cette formation n'est pas dans votre périmètre.");
        }
    }

    /**
     * Le formateur n'écrit que les examens des formations qu'il anime (session
     * ou module confié) ; l'encadrement n'a pas cette limite.
     */
    private function assertTrainerTeaches(Request $request, Course $course): void
    {
        if ($request->user()?->role?->name !== 'formateur') {
            return;
        }

        $trainer = Trainer::forUser($request->user());
        $teaches = $trainer !== null && TrainingSession::whereIn('id', $trainer->accessibleSessionIds())
            ->where('course_id', $course->id)
            ->exists();

        if (! $teaches) {
            abort(403, "Vous n'animez pas cette formation.");
        }
    }

    /** @return array<string, mixed> */
    private function present(Exam $exam): array
    {
        return [
            'id' => $exam->id,
            'course_id' => $exam->course_id,
            'title' => $exam->title,
            'duration_minutes' => $exam->duration_minutes,
            'default_question_seconds' => $exam->default_question_seconds,
            'pass_score' => (float) $exam->pass_score,
            'max_attempts' => $exam->max_attempts,
            'status' => $exam->status,
            'questions' => $exam->questions->map(fn (ExamQuestion $question) => [
                'id' => $question->id,
                'position' => $question->position,
                'prompt' => $question->prompt,
                'type' => $question->type,
                'points' => $question->points,
                'time_limit_seconds' => $question->time_limit_seconds,
                'images' => $question->images ?? [],
                'choices' => $question->choices->map(fn ($choice) => [
                    'id' => $choice->id,
                    'position' => $choice->position,
                    'label' => $choice->label,
                    'images' => $choice->images ?? [],
                    'is_correct' => $choice->is_correct,
                ])->values()->all(),
            ])->values()->all(),
            'created_at' => $exam->created_at?->toIso8601String(),
        ];
    }
}
