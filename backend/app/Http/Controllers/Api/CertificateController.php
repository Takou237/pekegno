<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\FormationEnrollment;
use App\Models\SessionParticipant;
use App\Services\ActivityLogger;
use App\Services\CertificateService;
use App\Services\ScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CertificateController extends Controller
{
    public function __construct(
        private readonly ScopeService $scopeService,
        private readonly CertificateService $certificates,
        private readonly ActivityLogger $logger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Certificate::with([
            'enrollment' => fn ($q) => $q->with([
                'course:id,name',
                'learner:id,first_name,last_name,email',
            ]),
            'creator:id,first_name,last_name',
            'session:id,start_at,end_at',
        ]);

        if ($request->filled('status')) {
            $query->ofStatus($request->input('status'));
        }

        if ($request->filled('agency_id')) {
            $query->whereHas('enrollment.course', fn ($q) => $q->where('agency_id', $request->input('agency_id')));
        }

        if ($request->filled('course_id')) {
            $query->whereHas('enrollment.course', fn ($q) => $q->where('id', $request->input('course_id')));
        }

        if ($request->filled('learner_user_id')) {
            $query->whereHas('enrollment', fn ($q) => $q->where('learner_user_id', $request->input('learner_user_id')));
        }

        if ($request->filled('search')) {
            $s = $request->input('search');
            $query->where(function ($q) use ($s) {
                $q->where('number', 'like', "%{$s}%")
                    ->orWhere('mention', 'like', "%{$s}%")
                    ->orWhereHas('enrollment.learner', function ($lq) use ($s) {
                        $lq->where('first_name', 'like', "%{$s}%")
                            ->orWhere('last_name', 'like', "%{$s}%");
                    });
            });
        }

        $perPage = min((int) $request->input('per_page', 15), 100);
        $certificates = $query->orderByDesc('issued_on')->paginate($perPage);

        return response()->json($certificates);
    }

    public function show(Certificate $certificate): JsonResponse
    {
        $certificate->load([
            'enrollment' => fn ($q) => $q->with([
                'course:id,name',
                'learner:id,first_name,last_name,email',
            ]),
            'creator:id,first_name,last_name',
        ]);

        return response()->json($certificate);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enrollment_id' => ['required', 'uuid', 'exists:formation_enrollments,id'],
            'mention' => ['nullable', 'string', 'max:100'],
        ]);

        $exists = Certificate::where('enrollment_id', $data['enrollment_id'])->exists();
        if ($exists) {
            return response()->json(['message' => 'Un certificat existe déjà pour cette inscription.'], 409);
        }

        // S'inscrire ne suffit pas : l'apprenant doit avoir été admis dans une session.
        $admission = SessionParticipant::where('formation_enrollment_id', $data['enrollment_id'])
            ->whereNotNull('admitted_at')
            ->with('session')
            ->latest('admitted_at')
            ->first();
        if (! $admission) {
            return response()->json([
                'message' => 'Cet apprenant n\'est pas admis : le formateur doit d\'abord l\'admettre dans sa session (Admissions & certificats).',
                'errors' => ['enrollment_id' => ['Apprenant non admis.']],
            ], 422);
        }

        // Procédure (08/12) : formation soldée et parcours « terminée ».
        $enrollment = FormationEnrollment::findOrFail($data['enrollment_id']);
        $blockers = $this->certificates->certificateBlockers($enrollment, true);
        if ($blockers !== []) {
            return response()->json([
                'message' => 'Certificat impossible : '.implode(' ', $blockers),
                'errors' => ['enrollment_id' => $blockers],
            ], 422);
        }

        $certificate = $this->certificates->issue(
            $enrollment,
            $admission->session,
            $request->user(),
            $data['mention'] ?? null,
            $admission->attendance_rate !== null ? (float) $admission->attendance_rate : null,
        );

        $this->logger->log('created', 'certificates', $certificate->id, "Certificat {$certificate->number} délivré");

        return response()->json(
            $certificate->fresh()->load([
                'enrollment' => fn ($q) => $q->with([
                    'course:id,name',
                    'learner:id,first_name,last_name,email',
                ]),
                'creator:id,first_name,last_name',
            ]),
            201
        );
    }

    public function revoke(Request $request, Certificate $certificate): JsonResponse
    {
        // Le front envoie « revoked_reason » ; « reason » reste accepté.
        $request->merge(['reason' => $request->input('reason', $request->input('revoked_reason'))]);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $certificate->update([
            'status' => Certificate::STATUS_REVOKED,
            'revoked_reason' => $data['reason'],
        ]);

        $this->logger->log('updated', 'certificates', $certificate->id, "Certificat {$certificate->number} révoqué : {$data['reason']}");

        return response()->json(
            $certificate->fresh()->load([
                'enrollment' => fn ($q) => $q->with([
                    'course:id,name',
                    'learner:id,first_name,last_name,email',
                ]),
                'creator:id,first_name,last_name',
            ])
        );
    }

    /** Certificat en PDF (A4 paysage, QR code de vérification). */
    public function pdf(Certificate $certificate): Response
    {
        return $this->certificates->pdf([$certificate])->download("certificat-{$certificate->number}.pdf");
    }
}
