<?php

namespace App\Services;

use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\LearnerSessionValidation;
use App\Models\SessionParticipant;
use App\Models\TrainingSession;
use Illuminate\Support\Collection;

/**
 * Retours des apprenants sur les sessions d'une formation : moyennes, taux de
 * validation et observations. Requêtes en lot : aucune requête par session.
 */
class SessionFeedbackService
{
    /**
     * @return array{
     *     average_satisfaction: float|null,
     *     sessions: list<array<string, mixed>>,
     *     observations: list<array<string, mixed>>
     * }
     */
    public function forCourse(Course $course): array
    {
        $sessions = TrainingSession::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', TrainingSession::STATUS_CANCELLED)
            ->with('trainer:id,first_name,last_name')
            ->orderByDesc('start_at')
            ->get();

        if ($sessions->isEmpty()) {
            return [
                'average_satisfaction' => null,
                'sessions' => [],
                'observations' => [],
            ];
        }

        $sessionIds = $sessions->pluck('id');

        $participantsBySession = SessionParticipant::query()
            ->whereIn('training_session_id', $sessionIds)
            ->where('status', '!=', 'cancelled')
            ->with([
                'formationEnrollment:id,learner_user_id,status',
                'formationEnrollment.learner:id,first_name,last_name',
            ])
            ->get()
            ->filter(fn (SessionParticipant $p) => $p->formationEnrollment !== null
                && ! in_array($p->formationEnrollment->status, [
                    FormationEnrollment::STATUS_CANCELLED,
                    FormationEnrollment::STATUS_PENDING,
                ], true))
            ->groupBy('training_session_id');

        $validationsBySession = LearnerSessionValidation::query()
            ->whereIn('training_session_id', $sessionIds)
            ->with('learner:id,first_name,last_name')
            ->orderByDesc('validated_at')
            ->get()
            ->groupBy('training_session_id');

        $allValidations = $validationsBySession->flatten(1);
        $now = now();

        $sessionsPayload = $sessions->map(function (TrainingSession $session) use ($participantsBySession, $validationsBySession, $now) {
            $validations = $validationsBySession->get($session->id, collect());
            $participants = $participantsBySession->get($session->id, collect());
            $validatedLearnerIds = $validations->pluck('learner_user_id')->flip();

            $notValidated = [];
            if ($session->start_at && $session->start_at->lte($now)) {
                $notValidated = $participants
                    ->filter(fn (SessionParticipant $p) => ! $validatedLearnerIds->has($p->formationEnrollment->learner_user_id))
                    ->map(fn (SessionParticipant $p) => [
                        'learner_name' => $this->learnerName($p->formationEnrollment->learner),
                    ])
                    ->values()
                    ->all();
            }

            return [
                'session_id' => $session->id,
                'start_at' => $session->start_at?->toIso8601String(),
                'trainer_name' => $session->trainer ? $session->trainer->displayName() : null,
                'validations_count' => $validations->count(),
                'expected_count' => $participants->count(),
                'average_satisfaction' => $validations->isEmpty()
                    ? null
                    : round((float) $validations->avg('satisfaction'), 2),
                'not_validated' => $notValidated,
            ];
        })->values()->all();

        $observations = $allValidations
            ->sortByDesc(fn (LearnerSessionValidation $v) => $v->validated_at?->getTimestamp() ?? 0)
            ->map(fn (LearnerSessionValidation $v) => [
                'session_id' => $v->training_session_id,
                'learner_name' => $this->learnerName($v->learner),
                'content' => $v->content,
                'satisfaction' => $v->satisfaction,
                'validated_at' => $v->validated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'average_satisfaction' => $allValidations->isEmpty()
                ? null
                : round((float) $allValidations->avg('satisfaction'), 2),
            'sessions' => $sessionsPayload,
            'observations' => $observations,
        ];
    }

    private function learnerName(?object $learner): string
    {
        return trim(($learner->first_name ?? '').' '.($learner->last_name ?? ''));
    }
}
