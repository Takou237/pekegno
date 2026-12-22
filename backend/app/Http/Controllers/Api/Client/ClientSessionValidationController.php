<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\LearnerSessionValidation;
use App\Models\SessionParticipant;
use App\Models\TrainingSession;
use App\Services\ActivityLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class ClientSessionValidationController extends Controller
{
    public function __construct(private readonly ActivityLogger $logger) {}

    #[OA\Get(
        path: '/api/client/session-validations',
        summary: 'Lister les sessions suivies par l\'apprenant et leur validation',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Sessions suivies'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $sessions = TrainingSession::query()
            ->where('status', '!=', TrainingSession::STATUS_CANCELLED)
            ->whereHas('participants', function ($query) use ($user) {
                $query->where('status', '!=', 'cancelled')
                    ->whereHas('formationEnrollment', fn ($q) => $q->where('learner_user_id', $user->id));
            })
            ->with('course:id,name')
            ->orderByDesc('start_at')
            ->get();

        $validations = LearnerSessionValidation::query()
            ->where('learner_user_id', $user->id)
            ->whereIn('training_session_id', $sessions->pluck('id'))
            ->get()
            ->keyBy('training_session_id');

        return response()->json($sessions->map(function (TrainingSession $session) use ($validations) {
            $validation = $validations->get($session->id);

            return [
                'session_id' => $session->id,
                'course_name' => $session->course?->name,
                'start_at' => $session->start_at?->toIso8601String(),
                'end_at' => $session->end_at?->toIso8601String(),
                'validation' => $validation ? [
                    'id' => $validation->id,
                    'content' => $validation->content,
                    'satisfaction' => $validation->satisfaction,
                    'validated_at' => $validation->validated_at?->toIso8601String(),
                ] : null,
            ];
        })->values());
    }

    #[OA\Post(
        path: '/api/client/session-validations',
        summary: 'Valider une session suivie avec une observation et une note de satisfaction',
        tags: ['Espace client'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Validation enregistrée'),
            new OA\Response(response: 403, description: 'Apprenant non inscrit à cette session'),
            new OA\Response(response: 422, description: 'Session non commencée, déjà validée ou données invalides'),
        ]
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'training_session_id' => [
                'required',
                'uuid',
                Rule::exists('training_sessions', 'id')->whereNull('deleted_at'),
            ],
            'content' => ['required', 'string', 'min:10'],
            'satisfaction' => ['required', 'integer', 'between:1,5'],
        ]);

        $user = $request->user();

        $isParticipant = SessionParticipant::query()
            ->where('training_session_id', $validated['training_session_id'])
            ->where('status', '!=', 'cancelled')
            ->whereHas('formationEnrollment', fn ($query) => $query->where('learner_user_id', $user->id))
            ->exists();

        if (! $isParticipant) {
            abort(403, "Vous n'êtes pas inscrit à cette session.");
        }

        $session = TrainingSession::findOrFail($validated['training_session_id']);

        if (! $session->start_at || $session->start_at->isFuture()) {
            abort(422, "La session n'a pas encore commencé.");
        }

        $alreadyValidated = LearnerSessionValidation::withTrashed()
            ->where('learner_user_id', $user->id)
            ->where('training_session_id', $session->id)
            ->exists();

        if ($alreadyValidated) {
            abort(422, 'Vous avez déjà validé cette session.');
        }

        try {
            $validation = LearnerSessionValidation::create([
                'learner_user_id' => $user->id,
                'training_session_id' => $session->id,
                'content' => $validated['content'],
                'satisfaction' => $validated['satisfaction'],
                'validated_at' => now(),
            ]);
        } catch (QueryException) {
            abort(422, 'Vous avez déjà validé cette session.');
        }

        $this->logger->log(
            action: 'created',
            entityType: 'learner_session_validation',
            entityId: $validation->id,
            description: 'Validation de session ajoutée par l\'apprenant',
            request: $request,
        );

        return response()->json([
            'id' => $validation->id,
            'training_session_id' => $validation->training_session_id,
            'content' => $validation->content,
            'satisfaction' => $validation->satisfaction,
            'validated_at' => $validation->validated_at?->toIso8601String(),
        ], 201);
    }
}
