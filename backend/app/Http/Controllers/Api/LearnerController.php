<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class LearnerController extends Controller
{
    public function __construct(
        private readonly ScopeService $scopeService,
        private readonly \App\Services\ActivityLogger $activityLogger,
        private readonly \App\Services\CertificateService $certificates,
    ) {}

    /**
     * Inscriptions de l'apprenant réduites au périmètre organisationnel
     * de l'appelant (une inscription hérite de l'agence de sa session).
     */
    private function scopedSessionParticipants(Request $request, User $learner)
    {
        $query = SessionParticipant::whereHas('formationEnrollment', fn ($q) => $q->where('learner_user_id', $learner->id))
            ->whereHas('session');
        $trainerSessionIds = $this->trainerSessionIds($request);

        if ($trainerSessionIds !== null) {
            // Espace formateur : uniquement les sessions du formateur connecté.
            $query->whereIn('training_session_id', $trainerSessionIds);
        } else {
            $this->applyAgencyScope($query, $this->scopeService->agencyIds($request->user()));
        }

        // Fiche apprenant ouverte depuis une formation précise (onglet Apprenants
        // d'un cours) : ne montrer que ce qui concerne cette formation, pas tout
        // l'historique de l'apprenant.
        if ($request->filled('course_id')) {
            $courseId = $request->input('course_id');
            $query->whereHas('session', fn ($q) => $q->where('course_id', $courseId));
        }

        return $query;
    }

    /**
     * Espace formateur (« as_trainer=1 ») : sessions animées par le profil
     * formateur lié au compte connecté (rôle formateur, ou commercial / community
     * manager lié à un profil formateur). Le formateur voit les apprenants de ses
     * sessions quelle que soit leur agence. null hors espace formateur.
     *
     * @return array<int, string>|null
     */
    private function trainerSessionIds(Request $request): ?array
    {
        if (! $request->boolean('as_trainer')) {
            return null;
        }

        $trainer = Trainer::forUser($request->user());

        // Ses apprenants seulement : ceux des sessions qu'il anime et des
        // sessions des formations dont un module lui est confié.
        return $trainer ? $trainer->accessibleSessionIds() : [];
    }

    /**
     * Sous-requête des inscriptions restreintes au périmètre organisationnel
     * (ou aux sessions du formateur connecté dans son espace).
     */
    private function scopedSessionParticipantQuery(?array $scopeAgencyIds, ?array $trainerSessionIds = null)
    {
        $query = SessionParticipant::query()->whereHas('session');

        if ($trainerSessionIds !== null) {
            $query->whereIn('training_session_id', $trainerSessionIds);
        } else {
            $this->applyAgencyScope($query, $scopeAgencyIds);
        }

        return $query;
    }

    /**
     * Restreint les participants aux sessions des agences autorisées
     * (une session hérite de l'agence de son cours si elle n'en a pas d'explicite).
     */
    private function applyAgencyScope($query, ?array $agencyIds): void
    {
        if ($agencyIds === null) {
            return;
        }

        $query->whereHas('session', function ($sq) use ($agencyIds) {
            $sq->where(function ($w) use ($agencyIds) {
                $w->whereIn('agency_id', $agencyIds)
                    ->orWhereHas('course', fn ($c) => $c->whereIn('agency_id', $agencyIds)->orWhereNull('agency_id'));
            });
        });
    }

    #[OA\Get(
        path: '/api/learners',
        summary: 'Lister les apprenants (clients) d\'une agence avec leur inscription la plus récente',
        tags: ['Académie — Apprenants'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'agency_id', in: 'query', description: 'Filtrer par agence', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'status', in: 'query', description: 'Filtrer par statut d\'inscription', schema: new OA\Schema(type: 'string', enum: ['pending', 'enrolled', 'completed', 'cancelled'])),
            new OA\Parameter(name: 'search', in: 'query', description: 'Recherche par nom/email/numéro client', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', default: 15)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Liste paginée des apprenants'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $scopeAgencyIds = $this->scopeService->agencyIds($request->user());
        $agencyId = $request->input('agency_id');

        if ($agencyId && $scopeAgencyIds !== null) {
            $scopeAgencyIds = array_values(array_intersect($scopeAgencyIds, [$agencyId]));
        } elseif ($agencyId) {
            $scopeAgencyIds = [$agencyId];
        }

        $trainerSessionIds = $this->trainerSessionIds($request);

        if ($trainerSessionIds !== null) {
            $scopeAgencyIds = null;
        }

        $participantQuery = fn () => $this->scopedSessionParticipantQuery($scopeAgencyIds, $trainerSessionIds);
        $formationQuery = fn () => \App\Models\FormationEnrollment::query()
            ->when(
                $scopeAgencyIds !== null,
                fn ($q) => $q->whereHas('course', fn ($cq) => $cq->whereIn('agency_id', $scopeAgencyIds)->orWhereNull('agency_id')),
            )
            ->when(
                $trainerSessionIds !== null,
                fn ($q) => $q->whereIn('id', SessionParticipant::whereIn('training_session_id', $trainerSessionIds)->select('formation_enrollment_id')),
            );

        $query = User::query()
            ->whereHas('role', fn ($q) => $q->where('name', 'client'));

        if ($trainerSessionIds !== null) {
            // Espace formateur : les apprenants inscrits (non annulés) à ses sessions.
            $query->whereIn('id', SessionParticipant::query()
                ->whereIn('session_participants.training_session_id', $trainerSessionIds)
                ->where('session_participants.status', '!=', 'cancelled')
                ->join('formation_enrollments', 'formation_enrollments.id', '=', 'session_participants.formation_enrollment_id')
                ->select('formation_enrollments.learner_user_id'));
        }

        if ($scopeAgencyIds !== null) {
            $learnerIdsFromParticipants = $participantQuery()
                ->join('formation_enrollments', 'formation_enrollments.id', '=', 'session_participants.formation_enrollment_id')
                ->select('formation_enrollments.learner_user_id');

            $query->where(function ($q) use ($learnerIdsFromParticipants, $formationQuery, $scopeAgencyIds) {
                $q->whereIn('registered_agency_id', $scopeAgencyIds)
                    ->orWhereIn('id', $learnerIdsFromParticipants)
                    ->orWhereIn('id', $formationQuery()->select('learner_user_id'));
            });
        }

        if ($request->search) {
            // Recherche multi-termes : « rap bro » doit matcher prénom + nom.
            $terms = preg_split('/\s+/', trim($request->search));
            $query->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->where(function ($inner) use ($term) {
                        $inner->where('first_name', 'like', "%{$term}%")
                            ->orWhere('last_name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%")
                            ->orWhere('client_number', 'like', "%{$term}%");
                    });
                }
            });
        }

        if ($request->filled('status')) {
            $query->whereIn('id', \App\Models\FormationEnrollment::query()
                ->when(
                    $scopeAgencyIds !== null,
                    fn ($q) => $q->whereHas('course', fn ($cq) => $cq->whereIn('agency_id', $scopeAgencyIds)->orWhereNull('agency_id')),
                )
                ->where('status', $request->status)
                ->select('learner_user_id'));
        }

        // Filtre "Apprenants" par formation : inscrit via une inscription directe
        // (formation_enrollments.course_id) ou via une session de ce cours
        // (session_participants -> training_sessions.course_id).
        if ($request->filled('course_id')) {
            $courseId = $request->input('course_id');
            $query->where(function ($q) use ($courseId, $participantQuery) {
                $q->whereIn('id', \App\Models\FormationEnrollment::where('course_id', $courseId)->select('learner_user_id'))
                    ->orWhereIn('id', $participantQuery()
                        ->join('formation_enrollments', 'formation_enrollments.id', '=', 'session_participants.formation_enrollment_id')
                        ->join('training_sessions', 'training_sessions.id', '=', 'session_participants.training_session_id')
                        ->where('training_sessions.course_id', $courseId)
                        ->select('formation_enrollments.learner_user_id'));
            });
        }

        // Filtre par session précise (feuille de présence, rappel de session…).
        if ($request->filled('session_id')) {
            $sessionId = $request->input('session_id');
            $query->whereIn('id', $participantQuery()
                ->join('formation_enrollments', 'formation_enrollments.id', '=', 'session_participants.formation_enrollment_id')
                ->where('session_participants.training_session_id', $sessionId)
                ->select('formation_enrollments.learner_user_id'));
        }

        $learners = $query->orderByDesc('created_at')->paginate(min((int) $request->input('per_page', 15), 100));

        $learnerIds = collect($learners->items())->pluck('id');

        $sessionParticipants = $participantQuery()
            ->with(['session.course', 'formationEnrollment'])
            ->whereHas('formationEnrollment', fn($q) => $q->whereIn('learner_user_id', $learnerIds))
            ->get()
            ->groupBy(fn($p) => $p->formationEnrollment?->learner_user_id ?? $p->id);

        $formationEnrollments = $formationQuery()
            ->with(['course'])
            ->whereIn('learner_user_id', $learnerIds)
            ->get()
            ->groupBy('learner_user_id');

        $rows = collect($learners->items())->map(function (User $learner) use ($sessionParticipants, $formationEnrollments) {
            $sessions = $sessionParticipants->get($learner->id, collect());
            $formations = $formationEnrollments->get($learner->id, collect());

            $primaryFormation = $formations->sortByDesc('enrolled_at')->first();
            $primarySession = $sessions->sortByDesc('created_at')->first();

            if ($primaryFormation) {
                $primaryStatus = $primaryFormation->status;
                $course = $primaryFormation->course;
                $primary = [
                    'source' => 'formation',
                    'course_id' => $course?->id,
                    'course_name' => $course?->name,
                    'course_code' => $course?->code,
                    'status' => $primaryStatus,
                    'date' => $primaryFormation->enrolled_at?->toISOString(),
                ];
            } else {
                $primaryStatus = $primarySession?->status;
                $primary = [
                    'source' => 'session',
                    'course_id' => $primarySession?->session?->course?->id,
                    'course_name' => $primarySession?->session?->course?->name,
                    'course_code' => $primarySession?->session?->course?->code,
                    'status' => $primaryStatus,
                    'date' => $primarySession?->session?->start_at?->toISOString(),
                ];
            }

            return [
                'id' => $learner->id,
                'learner' => [
                    'id' => $learner->id,
                    'first_name' => $learner->first_name,
                    'last_name' => $learner->last_name,
                    'email' => $learner->email,
                    'phone' => $learner->phone,
                    'client_number' => $learner->client_number,
                    'is_active' => $learner->is_active,
                ],
                'primary' => $primary,
                'status' => $primaryStatus,
                'enrollments_count' => $sessionParticipants->get($learner->id, collect())->count()
                    + $formationEnrollments->get($learner->id, collect())->count(),
                'session' => $primarySession?->session ? [
                    'id' => $primarySession->session->id,
                    'start_at' => $primarySession->session->start_at?->toISOString(),
                    'course' => [
                        'id' => $primarySession->session->course?->id,
                        'name' => $primarySession->session->course?->name,
                    ],
                ] : null,
                'formations' => $formations->map(fn ($f) => [
                    'id' => $f->id,
                    'course_id' => $f->course_id,
                    'course_name' => $f->course?->name,
                    'course_code' => $f->course?->code,
                    'status' => $f->status,
                    'enrolled_at' => $f->enrolled_at?->toISOString(),
                ])->values(),
            ];
        });

        return response()->json([
            'data' => $rows->values(),
            'meta' => [
                'current_page' => $learners->currentPage(),
                'last_page' => $learners->lastPage(),
                'per_page' => $learners->perPage(),
                'total' => $learners->total(),
            ],
        ]);
    }

    #[OA\Put(
        path: '/api/learners/{learner}',
        summary: "Modifier les informations d'un apprenant (prénom, nom, contact, coordonnées…)",
        tags: ['Académie — Apprenants'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'learner', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Apprenant mis à jour'),
            new OA\Response(response: 404, description: 'Apprenant non trouvé'),
            new OA\Response(response: 403, description: 'Hors périmètre organisationnel'),
            new OA\Response(response: 422, description: 'Validation échouée'),
        ]
    )]
    public function update(Request $request, User $learner): JsonResponse
    {
        if ($learner->role?->name !== 'client') {
            return response()->json(['message' => "Cet utilisateur n'est pas un apprenant (client)."], 404);
        }

        // Même périmètre que la liste : l'appelant ne peut modifier que les
        // apprenants qu'il peut consulter dans sa portée organisationnelle.
        $scopeAgencyIds = $this->scopeService->agencyIds($request->user());

        if ($scopeAgencyIds !== null) {
            $hasScopedEnrollment = \App\Models\FormationEnrollment::query()
                ->where('learner_user_id', $learner->id)
                ->whereHas('course', fn ($cq) => $cq
                    ->whereIn('agency_id', $scopeAgencyIds)
                    ->orWhereNull('agency_id'))
                ->exists();

            $hasScopedSession = $this->scopedSessionParticipants($request, $learner)->exists();

            $inScope = in_array($learner->registered_agency_id, $scopeAgencyIds, true)
                || $hasScopedEnrollment
                || $hasScopedSession;

            if (! $inScope) {
                return response()->json([
                    'message' => "Cet apprenant n'appartient pas à votre périmètre organisationnel.",
                ], 403);
            }
        }

        $validated = $request->validate([
            // Champs identiques au bloc « nouveau apprenant » de la création :
            // prénom, nom, email, téléphone, pays, ville, nationalité, quartier, occupation.
            // Prénom/nom : jamais vides (on ne peut pas les effacer, seulement corriger).
            'first_name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'last_name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', 'unique:users,email,'.$learner->id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'quartier' => ['sometimes', 'nullable', 'string', 'max:100'],
            'occupation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // Ne toucher qu'aux champs explicitement transmis ; un champ texte laissé
        // vide devient null (effacement volontaire) sauf prénom/nom qui restent.
        $payload = collect($validated)->only([
            'first_name', 'last_name', 'email', 'phone',
            'country', 'city', 'nationality', 'address', 'quartier', 'occupation', 'is_active',
        ])->map(function ($value, string $key) {
            if ($value === '' && in_array($key, ['email', 'phone'], true)) {
                return null;
            }

            return $value;
        })->all();

        if ($validated !== []) {
            $old = [$learner->first_name, $learner->last_name, $learner->email, $learner->phone];
            $learner->fill($payload)->save();
            $this->activityLogger->log(
                action: 'updated',
                entityType: 'client',
                entityId: $learner->id,
                description: 'Apprenant modifié : '.($learner->client_number ?? $learner->id),
                oldValues: ['first_name' => $old[0], 'last_name' => $old[1], 'email' => $old[2], 'phone' => $old[3]],
                newValues: ['first_name' => $learner->first_name, 'last_name' => $learner->last_name, 'email' => $learner->email, 'phone' => $learner->phone],
                request: $request,
            );
        }

        return response()->json(['data' => $learner->fresh()]);
    }

    #[OA\Get(
        path: '/api/learners/{learner}/stats',
        summary: 'Statistiques d\'un apprenant : inscriptions, formations suivies, présences, investissement',
        tags: ['Académie — Apprenants'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'learner', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Détail et statistiques de l\'apprenant'),
            new OA\Response(response: 404, description: 'Apprenant non trouvé'),
            new OA\Response(response: 403, description: 'Non autorisé'),
        ]
    )]
    public function stats(Request $request, User $learner): JsonResponse
    {
        if ($learner->role?->name !== 'client') {
            return response()->json(['message' => 'Cet utilisateur n\'est pas un apprenant (client).'], 404);
        }

        $participants = $this->scopedSessionParticipants($request, $learner)
            ->with(['session.course', 'session.agency', 'session.trainer', 'formationEnrollment'])
            ->get();

        // Inscriptions (une par formation suivie), pas lignes de session : un
        // report de session ne compte pas deux fois.
        $enrollments = $participants->pluck('formationEnrollment')->filter()->unique('id')->values();
        $cancelled = $enrollments->where('status', \App\Models\FormationEnrollment::STATUS_CANCELLED)->count();
        $completed = $enrollments->where('status', \App\Models\FormationEnrollment::STATUS_COMPLETED)->count();
        $enrolled = $enrollments->count() - $cancelled - $completed;
        $activeEnrollments = $enrollments->where('status', '!=', \App\Models\FormationEnrollment::STATUS_CANCELLED);

        // Présences et heures : seulement les sessions visibles par l'appelant
        // (périmètre formateur / agence, filtre de formation), retards compris
        // comme pour la progression et les admissions.
        $visibleSessionIds = $participants->pluck('training_session_id')->unique()->values();
        $presentRows = \App\Models\Attendance::where('learner_user_id', $learner->id)
            ->whereIn('training_session_id', $visibleSessionIds)
            ->whereIn('status', \App\Services\CertificateService::PRESENT_STATUSES)
            ->with(['courseModule:id,duration_hours', 'trainingSession:id,status,course_id', 'trainingSession.course:id,duration_hours'])
            ->get();

        // Une présence = une séance (session, date, module), comptée une fois.
        $attended = $presentRows
            ->unique(fn ($a) => $a->training_session_id.'|'.$a->session_date?->toDateString().'|'.$a->course_module_id)
            ->count();

        // Heures acquises : durée de chaque module suivi, une fois par session ;
        // les anciennes présences sans module valent une fois la durée de la
        // formation, si la session est terminée.
        $hoursCompleted = $presentRows
            ->unique(fn ($a) => $a->training_session_id.'|'.($a->course_module_id ?? 'session'))
            ->sum(function ($attendance) {
                if ($attendance->course_module_id) {
                    return (float) ($attendance->courseModule?->duration_hours ?? 0);
                }

                return $attendance->trainingSession?->status === 'completed'
                    ? (float) ($attendance->trainingSession?->course?->duration_hours ?? 0)
                    : 0.0;
            });

        // Montants réels des factures des inscriptions (une facture comptée
        // une fois) : facturé hors factures annulées, payé sur factures validées.
        $invoices = \App\Models\Invoice::whereIn('id', $activeEnrollments->pluck('invoice_id')->filter()->unique())
            ->whereNull('cancelled_at')
            ->get(['id', 'total_amount', 'amount_paid', 'validation_status', 'cancelled_at']);
        $invoiced = (float) $invoices->sum(fn ($i) => (float) $i->total_amount);
        $paid = (float) $invoices
            ->where('validation_status', \App\Models\Invoice::VALIDATION_VALIDATED)
            ->sum(fn ($i) => (float) $i->amount_paid);

        $sessions = $participants->reject(fn ($p) => $p->status === 'cancelled')
            ->pluck('session')
            ->filter();

        $upcoming = $participants
            ->filter(
                fn ($p) => $p->status !== 'cancelled'
                    && $p->session !== null
                    && in_array($p->session->status, ['planned', 'ongoing'], true)
                    && $p->session->start_at >= now(),
            )
            ->sortBy(fn ($p) => $p->session->start_at)
            ->take(5)
            ->values();

        $recent = $participants
            ->reject(fn ($p) => $p->status === 'cancelled' || $p->session === null)
            ->sortByDesc('created_at')
            ->take(5)
            ->values();

        $coursesProgress = $participants
            ->reject(fn ($p) => $p->status === 'cancelled' || $p->session === null || $p->session->course === null)
            ->groupBy(fn ($p) => $p->session->course_id)
            ->map(function ($group) use ($learner) {
                $course = $group->first()->session->course;
                $sessionIds = $group->pluck('training_session_id');

                // Même règle que le taux des admissions : séances où l'apprenant est
                // présent sur les séances tenues (appels distincts par date et module).
                $modulesCount = \App\Models\CourseModule::where('course_id', $course->id)->count();
                $totalSlots = 0;
                $completedSlots = 0;
                foreach ($group->pluck('session') as $session) {
                    $attendance = $this->certificates->attendanceStats($session);
                    $totalSlots += $attendance['seances'];
                    $completedSlots += $attendance['learners'][$learner->id]['present'] ?? 0;
                }

                return [
                    'course_id' => $course->id,
                    'course_name' => $course->name,
                    'course_code' => $course->code,
                    'total_modules' => $modulesCount,
                    'total_sessions' => $sessionIds->count(),
                    'total_slots' => $totalSlots,
                    'completed_slots' => $completedSlots,
                    'progress_percent' => $totalSlots > 0 ? round($completedSlots / $totalSlots * 100, 1) : 0.0,
                ];
            })
            ->values();

        return response()->json([
            'learner' => [
                'id' => $learner->id,
                'first_name' => $learner->first_name,
                'last_name' => $learner->last_name,
                'email' => $learner->email,
                'phone' => $learner->phone,
                'country' => $learner->country,
                'city' => $learner->city,
                'nationality' => $learner->nationality,
                'address' => $learner->address,
                'quartier' => $learner->quartier,
                'occupation' => $learner->occupation,
                'client_number' => $learner->client_number,
                'is_active' => $learner->is_active,
                'created_at' => $learner->created_at?->toISOString(),
            ],
            'stats' => [
                'enrollments_total' => $enrollments->count(),
                'enrollments_by_status' => [
                    'enrolled' => $enrolled,
                    'completed' => $completed,
                    'cancelled' => $cancelled,
                ],
                'courses_unique' => $activeEnrollments->pluck('course_id')->unique()->count(),
                'trainers_unique' => $sessions->pluck('trainer_id')->filter()->unique()->count(),
                'sessions_upcoming' => $upcoming->count(),
                'attendance_count' => $attended,
                // Terminées sur inscriptions non annulées.
                'completion_rate' => $enrollments->count() - $cancelled > 0
                    ? round($completed / ($enrollments->count() - $cancelled) * 100, 1)
                    : 0.0,
                'total_invoiced' => round($invoiced, 2),
                'total_paid' => round($paid, 2),
                'hours_completed' => round($hoursCompleted, 1),
                'courses_progress' => $coursesProgress,
            ],
            'upcoming_sessions' => $upcoming->map(fn ($p) => $this->formatSession($p))->values(),
            'recent_enrollments' => $recent->map(fn ($p) => $this->formatSession($p))->values(),
        ]);
    }

    private function formatSession(\App\Models\SessionParticipant $participant): array
    {
        $session = $participant->session;
        $enrollment = $participant->formationEnrollment;
        $attended = $session !== null && $enrollment
            ? \App\Models\Attendance::where('training_session_id', $session->id)
                ->where('learner_user_id', $enrollment->learner_user_id)
                ->whereIn('status', \App\Services\CertificateService::PRESENT_STATUSES)
                ->exists()
            : false;

        return [
            'id' => $participant->id,
            'course' => [
                'id' => $session?->course?->id,
                'name' => $session?->course?->name,
                'code' => $session?->course?->code,
            ],
            'trainer' => $session?->trainer
                ? trim(($session->trainer->first_name ?? '').' '.($session->trainer->last_name ?? ''))
                : null,
            'start_at' => $session?->start_at?->toISOString(),
            'enrolled_at' => ($enrollment?->enrolled_at ?? $participant->created_at)?->toISOString(),
            'status' => $enrollment?->status ?? $participant->status,
            'attendance' => $attended,
        ];
    }
}
