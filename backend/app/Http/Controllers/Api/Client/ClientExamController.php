<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\ExamQuestion;
use App\Models\FormationEnrollment;
use App\Services\ExamGradingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
            ->with(['course:id,name', 'questions:id,exam_id,points,time_limit_seconds'])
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
                'sequential' => $exam->isSequential(),
                'pass_score' => (float) $exam->pass_score,
                'max_attempts' => $exam->max_attempts,
                'questions_count' => $exam->questions->count(),
                'attempts_used' => $attempts->count(),
                'best_score' => $scores->isEmpty() ? null : (float) $scores->max(),
                'passed' => $attempts->contains(fn (ExamAttempt $a) => $a->passed === true),
                'correction_available' => $this->correctionAvailable($exam, $attempts),
                'attempts' => $attempts
                    ->filter(fn (ExamAttempt $a) => $a->submitted_at !== null)
                    ->map(fn (ExamAttempt $a) => [
                        'id' => $a->id,
                        'attempt_number' => $a->attempt_number,
                        'score' => $a->score === null ? null : (float) $a->score,
                        'passed' => (bool) $a->passed,
                        'submitted_at' => $a->submitted_at?->toIso8601String(),
                    ])->values()->all(),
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

        // Une tentative expirée non soumise est clôturée.
        $previous = ExamAttempt::where('exam_id', $exam->id)
            ->where('learner_user_id', $user->id)
            ->whereNull('submitted_at')
            ->get();

        foreach ($previous as $attempt) {
            $this->closeIfExpired($attempt);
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
        $sequential = $exam->isSequential();
        $attempt = ExamAttempt::create([
            'exam_id' => $exam->id,
            'learner_user_id' => $user->id,
            'attempt_number' => ($attempts->max('attempt_number') ?? 0) + 1,
            'started_at' => $startedAt,
            'deadline_at' => $exam->duration_minutes ? $startedAt->copy()->addMinutes($exam->duration_minutes) : null,
            'current_position' => $sequential ? 1 : null,
            'question_started_at' => $sequential ? $startedAt : null,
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
        $this->assertOwner($request, $attempt);

        if ($attempt->submitted_at === null) {
            $this->closeIfExpired($attempt);
        }

        if ($attempt->submitted_at !== null) {
            return response()->json([
                'message' => 'Cette tentative a déjà été soumise.',
            ], 422);
        }

        $attempt->loadMissing('exam');

        return response()->json($this->presentAttempt($attempt, $attempt->exam));
    }

    #[OA\Post(
        path: '/api/client/exam-attempts/{attempt}/answer',
        summary: 'Répondre à la question en cours (examen question par question)',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Question suivante, ou résultat après la dernière question'),
            new OA\Response(response: 403, description: 'Tentative d\'un autre apprenant'),
            new OA\Response(response: 422, description: 'Déjà soumise, question déjà passée ou examen non séquentiel'),
        ]
    )]
    public function answer(Request $request, ExamAttempt $attempt): JsonResponse
    {
        $this->assertOwner($request, $attempt);

        $validated = $request->validate([
            'question_id' => ['required', 'uuid'],
            'choice_ids' => ['sometimes', 'array'],
            'choice_ids.*' => ['uuid'],
        ]);

        if ($attempt->submitted_at !== null) {
            return response()->json(['message' => 'Cette tentative a déjà été soumise.'], 422);
        }

        if ($attempt->current_position === null) {
            return response()->json(['message' => "Cet examen ne se passe pas question par question."], 422);
        }

        if ($this->closeIfExpired($attempt)) {
            return response()->json([
                'finished' => true,
                'message' => "Le temps est écoulé : vos réponses enregistrées ont été corrigées.",
                'result' => $this->presentResult($attempt),
            ]);
        }

        $questions = $this->orderedQuestions($attempt);
        $current = $questions->get($attempt->current_position - 1);

        if (! $current || $current->id !== $validated['question_id']) {
            return response()->json([
                'message' => 'Cette question est déjà passée : on ne revient pas en arrière.',
                'attempt' => $this->presentAttempt($attempt, $attempt->exam),
            ], 422);
        }

        $this->saveAnswer($attempt, $current, $validated['choice_ids'] ?? []);

        if ($attempt->current_position >= $questions->count()) {
            $this->grading->grade($attempt->fresh('answers'));

            return response()->json([
                'finished' => true,
                'result' => $this->presentResult($attempt->refresh()),
            ]);
        }

        $attempt->update([
            'current_position' => $attempt->current_position + 1,
            'question_started_at' => now(),
        ]);

        return response()->json([
            'finished' => false,
            'attempt' => $this->presentAttempt($attempt, $attempt->exam),
        ]);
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
        $this->assertOwner($request, $attempt);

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

        $sequential = $attempt->current_position !== null;

        if ($attempt->isPastSubmissionWindow()) {
            if ($sequential) {
                // Question par question : les réponses déjà données sont en base.
                $this->grading->grade($attempt->fresh('answers'));

                return response()->json([
                    'message' => "Le délai de l'examen est dépassé : vos réponses enregistrées ont été corrigées.",
                    ...$this->presentResult($attempt->refresh()),
                ], 422);
            }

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

        if ($sequential) {
            // Seule la question en cours peut encore recevoir une réponse.
            $this->advanceExpiredQuestions($attempt);
        }

        $questions = $this->orderedQuestions($attempt);
        $allowed = $sequential
            ? $questions->slice(($attempt->current_position ?? 1) - 1, 1)->keyBy('id')
            : $questions->keyBy('id');

        if ($attempt->submitted_at === null) {
            foreach ($validated['answers'] ?? [] as $answerData) {
                $question = $allowed->get($answerData['question_id']);
                if ($question) {
                    $this->saveAnswer($attempt, $question, $answerData['choice_ids'] ?? []);
                }
            }

            $this->grading->grade($attempt->fresh('answers'));
        }

        return response()->json($this->presentResult($attempt->refresh()));
    }

    #[OA\Get(
        path: '/api/client/exam-attempts/{attempt}/correction',
        summary: 'Correction détaillée d\'une tentative (après la dernière tentative)',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Questions, réponses de l\'apprenant et bonnes réponses'),
            new OA\Response(response: 403, description: 'Tentative d\'un autre apprenant ou tentatives restantes'),
            new OA\Response(response: 422, description: 'Tentative non soumise'),
        ]
    )]
    public function correction(Request $request, ExamAttempt $attempt): JsonResponse
    {
        $this->assertOwner($request, $attempt);

        if ($attempt->submitted_at === null) {
            return response()->json(['message' => "Cette tentative n'est pas encore terminée."], 422);
        }

        $exam = $attempt->exam;
        $attempts = ExamAttempt::where('exam_id', $exam->id)
            ->where('learner_user_id', $attempt->learner_user_id)
            ->get();

        if (! $this->correctionAvailable($exam, $attempts)) {
            abort(403, 'La correction sera disponible après votre dernière tentative.');
        }

        $breakdown = $this->grading->breakdown($attempt);

        return response()->json([
            'id' => $attempt->id,
            'exam_id' => $exam->id,
            'title' => $exam->title,
            'attempt_number' => $attempt->attempt_number,
            'score' => (float) $attempt->score,
            'passed' => (bool) $attempt->passed,
            'pass_score' => (float) $exam->pass_score,
            'earned_points' => $breakdown['earned_points'],
            'total_points' => $breakdown['total_points'],
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'questions' => array_map(fn (array $row) => [
                'id' => $row['question']->id,
                'position' => $row['question']->position,
                'prompt' => $row['question']->prompt,
                'type' => $row['question']->type,
                'points' => $row['question']->points,
                'images' => $row['question']->images ?? [],
                'earned' => $row['earned'],
                'answered' => $row['chosen_ids'] !== [],
                'choices' => $row['question']->choices->map(fn (ExamChoice $choice) => [
                    'id' => $choice->id,
                    'position' => $choice->position,
                    'label' => $choice->label,
                    'images' => $choice->images ?? [],
                    'is_correct' => (bool) $choice->is_correct,
                    'chosen' => in_array($choice->id, $row['chosen_ids'], true),
                ])->values()->all(),
            ], $breakdown['questions']),
        ]);
    }

    private function assertOwner(Request $request, ExamAttempt $attempt): void
    {
        if ($attempt->learner_user_id !== $request->user()->id) {
            abort(403, 'Cette tentative ne vous appartient pas.');
        }
    }

    /**
     * Correction visible seulement quand il ne reste plus de tentative (sinon
     * les bonnes réponses serviraient à l'essai suivant).
     *
     * @param  Collection<int, ExamAttempt>  $attempts
     */
    private function correctionAvailable(Exam $exam, Collection $attempts): bool
    {
        return $attempts->count() >= $exam->max_attempts
            && $attempts->every(fn (ExamAttempt $a) => $a->submitted_at !== null);
    }

    /**
     * Clôture une tentative ouverte dont le temps est écoulé. Renvoie true si
     * elle est désormais soumise.
     */
    private function closeIfExpired(ExamAttempt $attempt): bool
    {
        if ($attempt->submitted_at !== null) {
            return true;
        }

        if ($attempt->isPastSubmissionWindow()) {
            if ($attempt->current_position !== null) {
                $this->grading->grade($attempt->fresh('answers'));
            } else {
                $attempt->update(['score' => 0, 'passed' => false, 'submitted_at' => now()]);
            }
            $attempt->refresh();

            return true;
        }

        if ($attempt->current_position !== null) {
            $this->advanceExpiredQuestions($attempt);
        }

        return $attempt->submitted_at !== null;
    }

    /**
     * Question par question : chaque question dont le temps est écoulé est
     * passée sans réponse ; après la dernière, la tentative est corrigée.
     */
    private function advanceExpiredQuestions(ExamAttempt $attempt): void
    {
        $questions = $this->orderedQuestions($attempt);
        $position = (int) $attempt->current_position;
        $startedAt = $attempt->question_started_at ?? now();
        $moved = false;

        while ($position <= $questions->count()) {
            $question = $questions->get($position - 1);
            $limit = $attempt->exam->questionTimeLimit($question);
            if ($limit === null) {
                break;
            }

            $endsAt = $startedAt->copy()->addSeconds($limit);
            if (now()->lessThanOrEqualTo($endsAt->copy()->addSeconds(ExamAttempt::QUESTION_GRACE_SECONDS))) {
                break;
            }

            $position++;
            $startedAt = $endsAt;
            $moved = true;
        }

        if (! $moved) {
            return;
        }

        if ($position > $questions->count()) {
            $this->grading->grade($attempt->fresh('answers'));
            $attempt->refresh();

            return;
        }

        $attempt->update([
            'current_position' => $position,
            'question_started_at' => $startedAt,
        ]);
    }

    /** @return Collection<int, ExamQuestion> */
    private function orderedQuestions(ExamAttempt $attempt): Collection
    {
        $attempt->loadMissing('exam.questions.choices');

        return $attempt->exam->questions->values();
    }

    /** @param  list<string>  $choiceIds */
    private function saveAnswer(ExamAttempt $attempt, ExamQuestion $question, array $choiceIds): void
    {
        $validChoiceIds = $question->choices->pluck('id')->all();
        $choiceIds = collect($choiceIds)
            ->filter(fn ($id) => in_array($id, $validChoiceIds, true))
            ->unique()
            ->values()
            ->all();

        ExamAnswer::updateOrCreate(
            ['attempt_id' => $attempt->id, 'question_id' => $question->id],
            ['choice_ids' => $choiceIds],
        );
    }

    /** @return array<string, mixed> */
    private function presentResult(ExamAttempt $attempt): array
    {
        $attempt->loadMissing('exam');
        $breakdown = $this->grading->breakdown($attempt);
        $attempts = ExamAttempt::where('exam_id', $attempt->exam_id)
            ->where('learner_user_id', $attempt->learner_user_id)
            ->get();

        return [
            'id' => $attempt->id,
            'score' => (float) $attempt->score,
            'passed' => (bool) $attempt->passed,
            'earned_points' => $breakdown['earned_points'],
            'total_points' => $breakdown['total_points'],
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'correction_available' => $this->correctionAvailable($attempt->exam, $attempts),
        ];
    }

    /** @return array<string, mixed> */
    private function presentQuestion(ExamQuestion $question, Exam $exam): array
    {
        return [
            'id' => $question->id,
            'position' => $question->position,
            'prompt' => $question->prompt,
            'type' => $question->type,
            'points' => $question->points,
            'time_limit_seconds' => $exam->questionTimeLimit($question),
            'images' => $question->images ?? [],
            'choices' => $question->choices->map(fn (ExamChoice $choice) => [
                'id' => $choice->id,
                'position' => $choice->position,
                'label' => $choice->label,
                'images' => $choice->images ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * Questions sans les bonnes réponses. Question par question : seule la
     * question en cours est envoyée (pas d'aperçu des suivantes).
     *
     * @return array<string, mixed>
     */
    private function presentAttempt(ExamAttempt $attempt, Exam $exam): array
    {
        $exam->load('questions.choices');
        $questions = $exam->questions->values();
        $sequential = $attempt->current_position !== null;

        $base = [
            'id' => $attempt->id,
            'exam_id' => $exam->id,
            'title' => $exam->title,
            'attempt_number' => $attempt->attempt_number,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'deadline_at' => $attempt->deadline_at?->toIso8601String(),
            'duration_minutes' => $exam->duration_minutes,
            'pass_score' => (float) $exam->pass_score,
            'sequential' => $sequential,
            'questions_count' => $questions->count(),
        ];

        if (! $sequential) {
            return $base + [
                'questions' => $questions->map(fn (ExamQuestion $q) => $this->presentQuestion($q, $exam))->all(),
            ];
        }

        $current = $questions->get($attempt->current_position - 1);
        $limit = $current ? $exam->questionTimeLimit($current) : null;
        $questionDeadline = $limit !== null && $attempt->question_started_at
            ? $attempt->question_started_at->copy()->addSeconds($limit)->toIso8601String()
            : null;

        return $base + [
            'current_position' => $attempt->current_position,
            'question_deadline_at' => $questionDeadline,
            'questions' => $current ? [$this->presentQuestion($current, $exam)] : [],
        ];
    }
}
