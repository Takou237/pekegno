<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\SessionParticipant;
use App\Models\Trainer;
use App\Models\TrainingSession;
use App\Services\ActivityLogger;
use App\Services\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admission et certificats d'une session (retour client du 01/12) :
 * s'inscrire ne suffit pas, l'apprenant doit être ADMIS pour avoir droit au
 * certificat. Le formateur admet lui-même les apprenants, ou applique un
 * critère de présence (ex. 70 % des séances et plus = admis).
 */
class SessionAdmissionController extends Controller
{
    public function __construct(
        private readonly CertificateService $certificates,
        private readonly ActivityLogger $logger,
    ) {}

    /** Liste des inscrits : présences, taux, admission, certificat. */
    public function index(Request $request, TrainingSession $session): JsonResponse
    {
        $this->assertCanRead($request, $session);

        return response()->json($this->payload($request, $session));
    }

    /**
     * Enregistre les admis.
     * - mode « attendance » : admis = taux de présence >= seuil (%) ;
     * - mode « manual » : admis = liste cochée par le formateur.
     * Un apprenant qui a déjà son certificat reste admis.
     */
    public function update(Request $request, TrainingSession $session): JsonResponse
    {
        $this->assertCanAdmit($request, $session);

        $data = $request->validate([
            'mode' => ['required', Rule::in([SessionParticipant::ADMISSION_MANUAL, SessionParticipant::ADMISSION_ATTENDANCE])],
            'threshold' => ['required_if:mode,attendance', 'nullable', 'numeric', 'min:1', 'max:100'],
            'admitted' => ['required_if:mode,manual', 'nullable', 'array'],
            'admitted.*' => ['uuid'],
        ]);

        $stats = $this->certificates->attendanceStats($session);
        $participants = $this->certificates->participants($session);
        $certified = Certificate::whereIn('enrollment_id', $participants->pluck('formation_enrollment_id'))
            ->pluck('enrollment_id')
            ->all();

        if ($data['mode'] === SessionParticipant::ADMISSION_ATTENDANCE && $stats['seances'] === 0) {
            return response()->json([
                'message' => 'Aucun appel n\'a encore été fait pour cette session : le critère de présence ne peut pas s\'appliquer.',
            ], 422);
        }

        $threshold = isset($data['threshold']) ? (float) $data['threshold'] : null;
        $chosen = array_flip($data['admitted'] ?? []);
        $user = $request->user();
        $admittedCount = 0;

        // Procédure : pas d'admission sans présence (aucun appel, ou 0 %).
        if ($data['mode'] === SessionParticipant::ADMISSION_MANUAL) {
            $refused = [];
            foreach ($participants as $participant) {
                $enrollmentId = $participant->formation_enrollment_id;
                if (! isset($chosen[$enrollmentId]) || in_array($enrollmentId, $certified, true) || $participant->isAdmitted()) {
                    continue;
                }
                $rate = $stats['learners'][$participant->formationEnrollment->learner_user_id]['rate'] ?? ($stats['seances'] > 0 ? 0.0 : null);
                $blockers = array_merge(
                    $this->certificates->admissionBlockers($stats['seances'], $rate),
                    $this->certificates->examBlockers($participant->formationEnrollment),
                );
                if ($blockers !== []) {
                    $learner = $participant->formationEnrollment->learner;
                    $refused[] = trim(($learner?->first_name ?? '').' '.($learner?->last_name ?? '')).' : '.$blockers[0];
                }
            }
            if ($refused !== []) {
                return response()->json([
                    'message' => "Admission refusée :\n".implode("\n", $refused),
                    'errors' => ['admitted' => $refused],
                ], 422);
            }
        }

        DB::transaction(function () use ($participants, $stats, $certified, $data, $threshold, $chosen, $user, &$admittedCount) {
            foreach ($participants as $participant) {
                $enrollmentId = $participant->formation_enrollment_id;
                $rate = $stats['learners'][$participant->formationEnrollment->learner_user_id]['rate'] ?? ($stats['seances'] > 0 ? 0.0 : null);

                $meetsCriterion = $threshold !== null && $rate !== null && $rate >= $threshold;
                $examPassed = $this->certificates->examStatus($participant->formationEnrollment)['all_passed'];
                $admit = $data['mode'] === SessionParticipant::ADMISSION_ATTENDANCE
                    ? $meetsCriterion && $examPassed
                    : isset($chosen[$enrollmentId]);
                // Sélection mixte : le critère présélectionne, le formateur ajuste.
                // Admis conforme au critère = « attendance », sinon choix du formateur.
                $mode = ($meetsCriterion && $examPassed) ? SessionParticipant::ADMISSION_ATTENDANCE : SessionParticipant::ADMISSION_MANUAL;

                // Certificat déjà délivré : l'admission ne se retire pas.
                if (in_array($enrollmentId, $certified, true)) {
                    $admit = true;
                }

                if ($admit) {
                    $admittedCount++;
                    if (! $participant->isAdmitted()) {
                        $participant->update([
                            'admitted_at' => now(),
                            'admitted_by' => $user->id,
                            'admission_mode' => $mode,
                            'attendance_rate' => $rate,
                        ]);
                    } else {
                        $participant->update(['attendance_rate' => $rate]);
                    }
                } elseif ($participant->isAdmitted()) {
                    $participant->update([
                        'admitted_at' => null,
                        'admitted_by' => null,
                        'admission_mode' => null,
                        'attendance_rate' => $rate,
                    ]);
                }
            }
        });

        $this->logger->log(
            'updated',
            'session_admissions',
            $session->id,
            match (true) {
                $data['mode'] === SessionParticipant::ADMISSION_ATTENDANCE => "Admissions de la session : critère de présence {$threshold} % ({$admittedCount} admis)",
                $threshold !== null => "Admissions de la session : critère {$threshold} % ajusté par le formateur ({$admittedCount} admis)",
                default => "Admissions de la session : choix du formateur ({$admittedCount} admis)",
            },
            newValues: ['mode' => $data['mode'], 'threshold' => $threshold, 'admitted' => $admittedCount],
            agencyId: $session->agency_id,
        );

        return response()->json($this->payload($request, $session));
    }

    /** Délivre les certificats de tous les admis qui n'en ont pas encore. */
    public function issue(Request $request, TrainingSession $session): JsonResponse
    {
        $data = $request->validate([
            'enrollment_ids' => ['nullable', 'array'],
            'enrollment_ids.*' => ['uuid'],
        ]);

        $only = isset($data['enrollment_ids']) ? array_flip($data['enrollment_ids']) : null;
        $created = 0;
        $skipped = [];

        foreach ($this->certificates->participants($session) as $participant) {
            if (! $participant->isAdmitted()) {
                continue;
            }
            if ($only !== null && ! isset($only[$participant->formation_enrollment_id])) {
                continue;
            }
            if (Certificate::where('enrollment_id', $participant->formation_enrollment_id)->exists()) {
                continue;
            }
            // Procédure : formation soldée et terminée.
            $blockers = $this->certificates->certificateBlockers($participant->formationEnrollment, true);
            if ($blockers !== []) {
                $learner = $participant->formationEnrollment->learner;
                $skipped[] = ['name' => trim(($learner?->first_name ?? '').' '.($learner?->last_name ?? '')), 'reasons' => $blockers];

                continue;
            }

            $this->certificates->issue(
                $participant->formationEnrollment,
                $session,
                $request->user(),
                attendanceRate: $participant->attendance_rate !== null ? (float) $participant->attendance_rate : null,
            );
            $created++;
        }

        if ($created > 0) {
            $this->logger->log(
                'created',
                'certificates',
                $session->id,
                "{$created} certificat(s) délivré(s) pour la session",
                newValues: ['count' => $created],
                agencyId: $session->agency_id,
            );
        }

        return response()->json(array_merge(
            $this->payload($request, $session),
            ['created' => $created, 'skipped' => $skipped],
        ));
    }

    /** Tous les certificats (non révoqués) de la session dans un seul PDF, un par page. */
    public function pdf(TrainingSession $session): Response|JsonResponse
    {
        $enrollmentIds = $this->certificates->participants($session)->pluck('formation_enrollment_id');

        $list = Certificate::whereIn('enrollment_id', $enrollmentIds)
            ->where('status', Certificate::STATUS_ISSUED)
            ->get()
            ->sortBy(fn (Certificate $c) => $c->number)
            ->values();

        if ($list->isEmpty()) {
            return response()->json(['message' => 'Aucun certificat délivré pour cette session.'], 404);
        }

        $session->loadMissing('course:id,name');
        $slug = \Illuminate\Support\Str::slug($session->course?->name ?? 'session');

        return $this->certificates->pdf($list)->download("certificats-{$slug}.pdf");
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, TrainingSession $session): array
    {
        $session->loadMissing(['course:id,name,code', 'trainer:id,first_name,last_name', 'agency:id,name']);

        $stats = $this->certificates->attendanceStats($session);
        $participants = $this->certificates->participants($session);
        $certificates = Certificate::whereIn('enrollment_id', $participants->pluck('formation_enrollment_id'))
            ->get()
            ->keyBy('enrollment_id');

        $rows = $participants->map(function (SessionParticipant $p) use ($stats, $certificates) {
            $learner = $p->formationEnrollment->learner;
            $learnerStats = $stats['learners'][$learner?->id] ?? null;
            $certificate = $certificates->get($p->formation_enrollment_id);

            return [
                'session_participant_id' => $p->id,
                'formation_enrollment_id' => $p->formation_enrollment_id,
                'learner' => [
                    'id' => $learner?->id,
                    'first_name' => $learner?->first_name,
                    'last_name' => $learner?->last_name,
                    'email' => $learner?->email,
                ],
                'present' => $learnerStats['present'] ?? 0,
                'seances' => $stats['seances'],
                'rate' => $learnerStats['rate'] ?? ($stats['seances'] > 0 ? 0.0 : null),
                'admitted' => $p->isAdmitted(),
                'admission_blockers' => array_merge(
                    $this->certificates->admissionBlockers(
                        $stats['seances'],
                        $learnerStats['rate'] ?? ($stats['seances'] > 0 ? 0.0 : null),
                    ),
                    $this->certificates->examBlockers($p->formationEnrollment),
                ),
                'exam_status' => $this->certificates->examStatus($p->formationEnrollment),
                'certificate_blockers' => $certificate ? [] : $this->certificates->certificateBlockers($p->formationEnrollment, $p->isAdmitted()),
                'admitted_at' => $p->admitted_at?->toISOString(),
                'admitted_by' => $p->admittedBy ? trim($p->admittedBy->first_name.' '.$p->admittedBy->last_name) : null,
                'admission_mode' => $p->admission_mode,
                'certificate' => $certificate ? [
                    'id' => $certificate->id,
                    'number' => $certificate->number,
                    'status' => $certificate->status,
                    'validity_status' => $certificate->validity_status,
                    'issued_on' => $certificate->issued_on?->toDateString(),
                    'expires_on' => $certificate->expires_on?->toDateString(),
                ] : null,
            ];
        })->values();

        $user = $request->user();

        return [
            'session' => [
                'id' => $session->id,
                'course' => $session->course ? ['id' => $session->course->id, 'name' => $session->course->name, 'code' => $session->course->code] : null,
                'trainer' => $session->trainer ? trim($session->trainer->first_name.' '.$session->trainer->last_name) : null,
                'agency' => $session->agency?->name,
                'start_at' => $session->start_at?->toISOString(),
                'end_at' => $session->end_at?->toISOString(),
                'status' => $session->status,
            ],
            'seances' => $stats['seances'],
            'participants' => $rows,
            'summary' => [
                'total' => $rows->count(),
                'admitted' => $rows->where('admitted', true)->count(),
                'certified' => $rows->whereNotNull('certificate')->count(),
            ],
            'can' => [
                'admit' => $this->canAdmit($request, $session),
                'issue' => $user?->hasPermission('certificats.creer') ?? false,
            ],
        ];
    }

    /** Formateur : seulement les sessions qu'il anime ou dont il a un module. */
    private function assertCanRead(Request $request, TrainingSession $session): void
    {
        $user = $request->user();
        if ($user?->role?->name !== 'formateur') {
            return;
        }

        $trainer = Trainer::forUser($user);
        abort_unless(
            $trainer && ($trainer->isMainTrainerOf($session) || $trainer->moduleIdsForSession($session) !== []),
            403,
            'Cette session ne fait pas partie de vos formations.'
        );
    }

    private function canAdmit(Request $request, TrainingSession $session): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        if ($user->role?->name !== 'formateur'
            && ($user->hasPermission('certificats.creer') || $user->hasPermission('presences.modifier'))) {
            return true;
        }

        // Le formateur principal de la session décide des admis.
        return Trainer::forUser($user)?->isMainTrainerOf($session) ?? false;
    }

    private function assertCanAdmit(Request $request, TrainingSession $session): void
    {
        abort_unless(
            $this->canAdmit($request, $session),
            403,
            'Seul le formateur de la session ou un responsable peut décider des admis.'
        );
    }
}
