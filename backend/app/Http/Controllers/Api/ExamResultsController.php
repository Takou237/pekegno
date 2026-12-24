<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamChoice;
use App\Models\FormationEnrollment;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Services\ExamGradingService;
use App\Services\ScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use OpenApi\Attributes as OA;

/**
 * Suivi des résultats d'un examen par l'encadrement et les formateurs :
 * inscrits et leur statut, tentatives, statistiques, correction détaillée.
 */
class ExamResultsController extends Controller
{
    public function __construct(
        private readonly ScopeService $scope,
        private readonly ExamGradingService $grading,
    ) {}

    #[OA\Get(
        path: '/api/exams/{exam}/results',
        summary: 'Résultats d\'un examen : inscrits, tentatives et statistiques',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Résultats'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function index(Request $request, Exam $exam): JsonResponse
    {
        $exam->loadMissing(['course', 'questions.choices']);
        $sessionIds = $this->accessibleSessionIds($request, $exam->course);

        $sessions = TrainingSession::where('course_id', $exam->course_id)
            ->when($sessionIds !== null, fn ($q) => $q->whereIn('id', $sessionIds))
            ->with('trainer:id,first_name,last_name')
            ->orderByDesc('start_at')
            ->get(['id', 'course_id', 'trainer_id', 'start_at', 'end_at']);

        $filterSessionId = $request->query('training_session_id');
        if ($filterSessionId !== null && ! $sessions->contains('id', $filterSessionId)) {
            abort(404, 'Session introuvable pour cette formation.');
        }

        // Inscriptions retenues : toutes celles de la formation (encadrement),
        // celles des sessions du formateur, ou celles d'une session choisie.
        $restrictTo = $filterSessionId !== null ? [$filterSessionId] : $sessionIds;
        $participants = SessionParticipant::whereIn('training_session_id', $sessions->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->get(['training_session_id', 'formation_enrollment_id']);

        $enrollments = FormationEnrollment::where('course_id', $exam->course_id)
            ->when($restrictTo !== null, fn ($q) => $q->whereIn(
                'id',
                $participants->whereIn('training_session_id', $restrictTo)->pluck('formation_enrollment_id')
            ))
            ->with('learner:id,first_name,last_name,email')
            ->get();

        $attempts = ExamAttempt::where('exam_id', $exam->id)
            ->whereIn('learner_user_id', $enrollments->pluck('learner_user_id'))
            ->with('answers')
            ->orderBy('attempt_number')
            ->get()
            ->each(fn (ExamAttempt $a) => $a->setRelation('exam', $exam));

        // Une inscription annulée n'apparaît que si l'apprenant a déjà composé.
        $enrollments = $enrollments
            ->filter(fn (FormationEnrollment $e) => in_array($e->status, FormationEnrollment::ACTIVE_STATUSES, true)
                || $attempts->contains('learner_user_id', $e->learner_user_id))
            ->unique('learner_user_id')
            ->values();

        $breakdowns = [];
        foreach ($attempts as $attempt) {
            if ($attempt->submitted_at !== null) {
                $breakdowns[$attempt->id] = $this->grading->breakdown($attempt);
            }
        }

        $sessionLabels = $sessions->mapWithKeys(fn (TrainingSession $s) => [$s->id => $this->sessionLabel($s)]);
        $sessionsByEnrollment = $participants->groupBy('formation_enrollment_id');
        $attemptsByLearner = $attempts->groupBy('learner_user_id');
        $totalPoints = (int) $exam->questions->sum('points');

        $learners = $enrollments->map(function (FormationEnrollment $enrollment) use ($attemptsByLearner, $breakdowns, $exam, $sessionsByEnrollment, $sessionLabels) {
            $own = $attemptsByLearner->get($enrollment->learner_user_id, collect());
            $submitted = $own->filter(fn (ExamAttempt $a) => $a->submitted_at !== null);
            $best = $submitted->sortByDesc(fn (ExamAttempt $a) => (float) $a->score)->first();
            $inProgress = $own->contains(fn (ExamAttempt $a) => $a->submitted_at === null);
            $passed = $submitted->contains(fn (ExamAttempt $a) => $a->passed === true);

            $status = match (true) {
                $passed => 'passed',
                $inProgress => 'in_progress',
                $submitted->isNotEmpty() => 'failed',
                default => 'not_taken',
            };

            $learner = $enrollment->learner;

            return [
                'enrollment_id' => $enrollment->id,
                'enrollment_status' => $enrollment->status,
                'learner' => [
                    'id' => $learner?->id,
                    'name' => trim(($learner?->first_name ?? '').' '.($learner?->last_name ?? '')),
                    'email' => $learner?->email,
                ],
                'sessions' => $sessionsByEnrollment->get($enrollment->id, collect())
                    ->pluck('training_session_id')
                    ->map(fn ($id) => ['id' => $id, 'label' => $sessionLabels->get($id)])
                    ->filter(fn ($s) => $s['label'] !== null)
                    ->values()->all(),
                'status' => $status,
                'attempts_used' => $own->count(),
                'max_attempts' => $exam->max_attempts,
                'best_score' => $best ? (float) $best->score : null,
                'best_points' => $best ? $breakdowns[$best->id]['earned_points'] : null,
                'last_attempt_at' => $own->max(fn (ExamAttempt $a) => $a->submitted_at ?? $a->started_at)?->toIso8601String(),
                'attempts' => $own->map(fn (ExamAttempt $a) => [
                    'id' => $a->id,
                    'attempt_number' => $a->attempt_number,
                    'score' => $a->score === null ? null : (float) $a->score,
                    'earned_points' => isset($breakdowns[$a->id]) ? $breakdowns[$a->id]['earned_points'] : null,
                    'passed' => $a->submitted_at !== null ? (bool) $a->passed : null,
                    'started_at' => $a->started_at?->toIso8601String(),
                    'submitted_at' => $a->submitted_at?->toIso8601String(),
                ])->values()->all(),
            ];
        })->sortBy(fn (array $row) => mb_strtolower($row['learner']['name']))->values();

        return response()->json([
            'exam' => [
                'id' => $exam->id,
                'title' => $exam->title,
                'course_id' => $exam->course_id,
                'course_name' => $exam->course?->name,
                'status' => $exam->status,
                'pass_score' => (float) $exam->pass_score,
                'max_attempts' => $exam->max_attempts,
                'total_points' => $totalPoints,
                'questions_count' => $exam->questions->count(),
            ],
            'sessions' => $sessions->map(fn (TrainingSession $s) => ['id' => $s->id, 'label' => $sessionLabels->get($s->id)])->values(),
            'stats' => $this->stats($learners, $breakdowns),
            'questions' => $this->questionStats($exam, $breakdowns),
            'learners' => $learners,
        ]);
    }

    #[OA\Get(
        path: '/api/exam-attempts/{attempt}/review',
        summary: 'Correction détaillée d\'une tentative (encadrement, formateur)',
        tags: ['Académie — Examens'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Questions, réponses de l\'apprenant et bonnes réponses'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function review(Request $request, ExamAttempt $attempt): JsonResponse
    {
        $attempt->loadMissing(['exam.course', 'exam.questions.choices', 'answers', 'learner:id,first_name,last_name,email']);
        $exam = $attempt->exam;
        $sessionIds = $this->accessibleSessionIds($request, $exam->course);

        if ($sessionIds !== null) {
            $visible = FormationEnrollment::where('course_id', $exam->course_id)
                ->where('learner_user_id', $attempt->learner_user_id)
                ->whereIn('id', SessionParticipant::whereIn('training_session_id', $sessionIds)->select('formation_enrollment_id'))
                ->exists();
            if (! $visible) {
                abort(403, "Cet apprenant n'est pas dans vos sessions.");
            }
        }

        $breakdown = $this->grading->breakdown($attempt);
        $learner = $attempt->learner;

        return response()->json([
            'id' => $attempt->id,
            'exam_id' => $exam->id,
            'title' => $exam->title,
            'learner' => [
                'id' => $learner?->id,
                'name' => trim(($learner?->first_name ?? '').' '.($learner?->last_name ?? '')),
                'email' => $learner?->email,
            ],
            'attempt_number' => $attempt->attempt_number,
            'in_progress' => $attempt->submitted_at === null,
            'score' => $attempt->score === null ? null : (float) $attempt->score,
            'passed' => $attempt->submitted_at !== null ? (bool) $attempt->passed : null,
            'pass_score' => (float) $exam->pass_score,
            'earned_points' => $breakdown['earned_points'],
            'total_points' => $breakdown['total_points'],
            'started_at' => $attempt->started_at?->toIso8601String(),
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

    /**
     * @param  Collection<int, array<string, mixed>>  $learners
     * @param  array<string, array<string, mixed>>  $breakdowns
     * @return array<string, mixed>
     */
    private function stats(Collection $learners, array $breakdowns): array
    {
        $taken = $learners->filter(fn ($row) => $row['best_score'] !== null);
        $passed = $learners->where('status', 'passed')->count();

        return [
            'enrolled' => $learners->count(),
            'taken' => $taken->count(),
            'passed' => $passed,
            'failed' => $learners->where('status', 'failed')->count(),
            'in_progress' => $learners->where('status', 'in_progress')->count(),
            'not_taken' => $learners->where('status', 'not_taken')->count(),
            // Taux de réussite : parmi les apprenants qui ont rendu au moins une copie.
            'pass_rate' => $taken->isEmpty() ? null : round($passed * 100 / $taken->count(), 1),
            // Moyenne des meilleures notes (une par apprenant).
            'average_best_score' => $taken->isEmpty() ? null : round($taken->avg('best_score'), 2),
            'average_best_points' => $taken->isEmpty() ? null : round($taken->avg('best_points'), 2),
            'submitted_attempts' => count($breakdowns),
        ];
    }

    /**
     * Par question, sur toutes les copies rendues : part de copies avec tous
     * les points, et points moyens obtenus.
     *
     * @param  array<string, array<string, mixed>>  $breakdowns
     * @return list<array<string, mixed>>
     */
    private function questionStats(Exam $exam, array $breakdowns): array
    {
        $rows = [];
        foreach ($exam->questions as $question) {
            $earned = [];
            $answered = 0;
            foreach ($breakdowns as $breakdown) {
                foreach ($breakdown['questions'] as $row) {
                    if ($row['question']->id === $question->id) {
                        $earned[] = $row['earned'];
                        if ($row['chosen_ids'] !== []) {
                            $answered++;
                        }
                    }
                }
            }

            $count = count($earned);
            $full = count(array_filter($earned, fn ($e) => $e >= $question->points));

            $rows[] = [
                'id' => $question->id,
                'position' => $question->position,
                'prompt' => $question->prompt,
                'type' => $question->type,
                'points' => $question->points,
                'copies' => $count,
                'answered' => $answered,
                'correct_rate' => $count === 0 ? null : round($full * 100 / $count, 1),
                'average_earned' => $count === 0 ? null : round(array_sum($earned) / $count, 2),
            ];
        }

        return $rows;
    }

    private function sessionLabel(TrainingSession $session): string
    {
        $date = $session->start_at?->format('d/m/Y') ?? '—';
        $trainer = $session->trainer ? trim($session->trainer->first_name.' '.$session->trainer->last_name) : null;

        return $trainer ? "Session du {$date} — {$trainer}" : "Session du {$date}";
    }

    /**
     * Périmètre : la formation doit être dans les agences de l'utilisateur ;
     * un formateur ne voit que les sessions qu'il anime (null = pas de limite).
     *
     * @return list<string>|null
     */
    private function accessibleSessionIds(Request $request, ?Course $course): ?array
    {
        if (! $course) {
            abort(404, 'Formation introuvable.');
        }

        $agencyIds = $this->scope->agencyIds($request->user());
        if ($agencyIds !== null && $course->agency_id !== null && ! in_array($course->agency_id, $agencyIds, true)) {
            abort(403, "Cette formation n'est pas dans votre périmètre.");
        }

        if ($request->user()?->role?->name !== 'formateur') {
            return null;
        }

        $trainer = Trainer::forUser($request->user());
        $ids = $trainer ? TrainingSession::whereIn('id', $trainer->accessibleSessionIds())
            ->where('course_id', $course->id)
            ->pluck('id')
            ->all() : [];

        if ($ids === []) {
            abort(403, "Vous n'animez pas cette formation.");
        }

        return $ids;
    }
}
